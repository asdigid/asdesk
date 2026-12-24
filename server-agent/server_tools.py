"""Privileged operations for the Server Settings maintenance pages."""
import fcntl
import hashlib
import ipaddress
import json
import os
from pathlib import Path
import pwd
import re
import subprocess
import tempfile
import uuid

import agent
import mongodb_manager
import network_settings
import postgresql_manager
from sql_manager import ADMIN as MARIADB_ADMIN

SYSTEMCTL = '/usr/bin/systemctl'
SYSTEMD_RUN = '/usr/bin/systemd-run'
CRONTAB = '/usr/bin/crontab'
DNF = '/usr/bin/dnf'
DNF_UNIT = 'asdig-dnf-maintenance.service'
DNF_TIMERS = {
    'notify': 'dnf-automatic-notifyonly.timer',
    'download': 'dnf-automatic-download.timer',
    'install': 'dnf-automatic-install.timer',
    'configured': 'dnf-automatic.timer',
}
REBOOT_TIMER = 'asdig-reboot.timer'
MAX_CRON = 65536


def run(*args, input_data=None):
    return subprocess.run(args, input=input_data, capture_output=True, timeout=8,
                          env={**agent.ENV, 'LANG': 'C', 'LC_ALL': 'C'})


def require(*args, input_data=None):
    result = run(*args, input_data=input_data)
    if result.returncode != 0:
        raise ValueError('The operating system refused the request. Review the service journal.')
    return result.stdout


def cron_user(page, value):
    if page == 'root-crontab':
        return 'root'
    if type(value) is not int or not 1 <= value < 10**18:
        raise ValueError('Choose a hosting account.')
    name = agent.sql("SELECT username FROM hosting_accounts WHERE id=" + str(value)
                     + " AND status IN ('active','ssl_pending')")
    if not re.fullmatch(r'[a-z][a-z0-9_]{2,15}', name) or name in agent.RESERVED:
        raise ValueError('Choose an active hosting account.')
    user = pwd.getpwnam(name)
    if user.pw_uid < 1000 or user.pw_gid < 1000 or user.pw_dir != '/home/' + name:
        raise ValueError('The Linux hosting account could not be verified.')
    return name


def read_cron(name):
    result = run(CRONTAB, '-u', name, '-l')
    if result.returncode != 0:
        if result.returncode == 1 and result.stderr.strip() == ('no crontab for ' + name).encode():
            return b''
        raise ValueError('The current crontab could not be read.')
    if len(result.stdout) > MAX_CRON:
        raise ValueError('This crontab is larger than 64 KiB.')
    return result.stdout


def revision(data):
    return hashlib.sha256(data).hexdigest()


def crontab(page, request):
    name = cron_user(page, request.get('account'))
    current = read_cron(name)
    if request['operation'] == 'read':
        return {'crontab': current.decode('utf-8'), 'revision': revision(current)}
    if request['operation'] != 'save':
        raise ValueError('Unknown crontab operation.')
    if request.get('revision') != revision(current):
        raise ValueError('The crontab changed. Reload before saving.')
    value = request.get('crontab')
    if value is None:
        value = ''
    if not isinstance(value, str) or '\0' in value:
        raise ValueError('The crontab must contain text.')
    data = value.replace('\r\n', '\n').encode('utf-8')
    if b'\r' in data or len(data) > MAX_CRON:
        raise ValueError('Enter a valid crontab of at most 64 KiB.')
    if data and not data.endswith(b'\n'):
        data += b'\n'
    if data == current:
        return {'message': 'The crontab is unchanged.'}
    with tempfile.NamedTemporaryFile(prefix='asdig-crontab-', dir='/run') as source:
        source.write(data)
        source.flush()
        if run(CRONTAB, '-u', name, '-T', source.name).returncode != 0:
            raise ValueError('Cronie rejected the syntax. Review the schedules and commands.')
        if read_cron(name) != current:
            raise ValueError('The crontab changed. Reload before saving.')
        require(CRONTAB, '-u', name, source.name)
    return {'message': 'Crontab saved.'}


def network():
    addresses = json.loads(require('/usr/bin/ip', '-j', 'address', 'show'))
    routes = json.loads(require('/usr/bin/ip', '-j', 'route', 'show', 'default'))
    routes += json.loads(require('/usr/bin/ip', '-j', '-6', 'route', 'show', 'default'))
    nameservers = []
    for line in Path('/etc/resolv.conf').read_text().splitlines():
        fields = line.split()
        if len(fields) >= 2 and fields[0] == 'nameserver':
            nameservers.append(str(ipaddress.ip_address(fields[1])))
    return {
        'interfaces': [{
            'name': entry['ifname'], 'state': entry['operstate'],
            'addresses': [f"{item['local']}/{item['prefixlen']}" for item in entry.get('addr_info', [])][:64],
        } for entry in addresses[:128]],
        'routes': [{
            'interface': route.get('dev', ''), 'gateway': route.get('gateway', ''),
            'metric': route.get('metric'),
        } for route in routes[:64]],
        'nameservers': nameservers[:16],
        **network_settings.view(require),
    }


def unit_status(unit):
    properties = ('LoadState', 'ActiveState', 'SubState', 'UnitFileState', 'NextElapseUSecRealtime',
                  'Result', 'ExecMainStatus', 'InvocationID', 'Description')
    result = run(SYSTEMCTL, 'show', unit, *(f'--property={item}' for item in properties))
    status = dict(line.split('=', 1) for line in result.stdout.decode().splitlines() if '=' in line)
    if result.returncode != 0 and status.get('LoadState') != 'not-found':
        if result.stderr.strip() == ('Unit ' + unit + ' could not be found.').encode():
            return {'LoadState': 'not-found', 'ActiveState': 'inactive'}
        raise ValueError('The systemd maintenance status is unavailable.')
    return status


def reboot_pending():
    return unit_status(REBOOT_TIMER).get('ActiveState') in {'active', 'activating', 'reloading'}


def dnf_busy(status):
    return status.get('ActiveState') in {'activating', 'deactivating', 'reloading'} or status.get('SubState') == 'running'


def dnf_update_rows(output):
    rows = []
    for line in output.splitlines():
        if line.strip() == 'Obsoleting Packages':
            break
        match = re.fullmatch(r'\s*([A-Za-z0-9][A-Za-z0-9+_.-]*)\.([a-z0-9_]+)\s+([0-9][^\s]*)\s+([^\s]+)\s*', line)
        if match:
            rows.append(dict(zip(('name', 'arch', 'version', 'repository'), match.groups())))
    return rows


def dnf_read_view(result, request):
    view = request.get('view')
    if view == 'installed':
        listing = require('/usr/bin/rpm', '-qa', '--queryformat', '%{NAME}\t%{ARCH}\t%{VERSION}\t%{RELEASE}\n')
        lines = listing.decode('utf-8', errors='replace').splitlines()
        result['installed'] = [dict(zip(('name', 'arch', 'version', 'release'), row))
                               for line in sorted(lines) if len(row := line.split('\t')) == 4][:4000]
        result['installed_limited'] = len(lines) > 4000
    elif view == 'repositories':
        output = require(DNF, '-C', '-q', 'repolist', '--all').decode('utf-8', errors='replace')
        result['repositories'] = [
            {'id': match[1], 'name': match[2], 'status': match[3]}
            for line in output.splitlines()
            if (match := re.fullmatch(r'(\S+)\s+(.+?)\s+(enabled|disabled)', line.strip()))
        ][:1000]
    elif view == 'history':
        if type(history_id := request.get('history_id')) is int and 1 <= history_id <= 2147483647:
            result['history_detail'] = require(DNF, '-C', 'history', 'info', str(history_id))[-32768:].decode('utf-8', errors='replace')
        output = require(DNF, '-C', 'history', 'list').decode('utf-8', errors='replace')
        result['history'] = []
        for line in output.splitlines():
            fields = line.split('|', 1)
            if len(fields) != 2 or not re.fullmatch(r'\d+', fields[0].strip()):
                continue
            columns = fields[1].rsplit('|', 3)
            if len(columns) == 4:
                result['history'].append([fields[0].strip(), *(field.strip() for field in columns)])
            if len(result['history']) == 100:
                break
    elif view == 'log':
        path = Path('/var/log/dnf.log')
        if path.is_file():
            agent.trusted_chain(path)
            result['dnf_log'] = require('/usr/bin/tail', '-c', '32768', '--', str(path)).decode('utf-8', errors='replace')
    elif view == 'automatic':
        result['timers'] = {key: unit_status(unit) for key, unit in DNF_TIMERS.items()}


def dnf_automatic(request):
    action = request['operation']
    enable = action == 'automatic-enable'
    mode = request.get('timer')
    if not isinstance(mode, str) or mode not in DNF_TIMERS or request.get('confirmation') != ('ENABLE' if enable else 'DISABLE'):
        raise ValueError('Confirm the selected automatic update timer change.')
    unit = DNF_TIMERS[mode]
    current = unit_status(unit)
    if current.get('LoadState') != 'loaded':
        raise ValueError('This DNF Automatic timer is unavailable on the server.')
    if enable:
        for other in DNF_TIMERS.values():
            if other == unit:
                continue
            state = unit_status(other)
            if state.get('ActiveState') in {'active', 'activating', 'reloading'} or state.get('UnitFileState') in {'enabled', 'enabled-runtime'}:
                raise ValueError('Disable the other enabled DNF Automatic timer before switching modes.')
    require(SYSTEMCTL, 'enable' if enable else 'disable', '--now', unit)
    return {'message': 'Automatic update timer enabled.' if enable else 'Automatic update timer disabled.'}


def kernel_status():
    running = os.uname().release
    default = None
    try:
        result = run('/usr/sbin/grubby', '--default-kernel')
        match = re.fullmatch(rb'/boot/vmlinuz-([A-Za-z0-9._+-]+)', result.stdout.strip())
        if result.returncode == 0 and match:
            default = match[1].decode('ascii')
    except (OSError, subprocess.TimeoutExpired):
        pass

    installed = None
    try:
        result = run('/usr/bin/rpm', '-q', '--last', 'kernel-core')
        first = result.stdout.splitlines()[:1]
        match = re.match(rb'kernel-core-([A-Za-z0-9._+~-]+)\s', first[0]) if first else None
        if result.returncode == 0 and match:
            installed = match[1].decode('ascii')
    except (OSError, subprocess.TimeoutExpired):
        pass

    return {'running': running, 'installed': installed, 'default': default}


def database_inventory(request):
    engine = request.get('engine')
    modules = {'postgresql': postgresql_manager, 'mongodb': mongodb_manager}
    module = modules.get(engine)
    if module is None or not module.installed():
        raise ValueError('Choose an installed database engine.')
    return module.database_inventory(request)


def database_server(request):
    operation = request['operation']
    for module in (mongodb_manager, postgresql_manager):
        if module.installed() and module.handles_server_operation(operation):
            if module is mongodb_manager:
                return module.server_operation(request, lambda account: cron_user('user-crontabs', account))
            return module.server_operation(request)
    if operation != 'read':
        raise ValueError('Unknown database server operation.')

    view = request.get('view', 'processes')
    if view == 'inventory':
        return database_inventory(request)
    result = {'mariadb_status': unit_status('mariadb.service').get('ActiveState')}
    if view == 'engines':
        result['engines'] = {}
        for module in (postgresql_manager, mongodb_manager):
            if not module.installed():
                continue
            installed = run('/usr/bin/rpm', '-q', '--qf', '%{VERSION}-%{RELEASE}.%{ARCH}', module.INSTALL_PACKAGE)
            service = unit_status(module.INSTALL_UNIT)
            result['engines'][module.INSTALL_OPERATION] = {
                'version': installed.stdout.decode(errors='replace') if installed.returncode == 0 else None,
                'status': service.get('ActiveState'),
                'enabled': service.get('UnitFileState') == 'enabled',
            }
        job = package_operation({'operation': 'read'})
        transaction = job.get('transaction', '')
        database_job = any(
            re.fullmatch(r'ASDIG DNF (?:install|uninstall)-' + re.escape(module.INSTALL_OPERATION.removeprefix('install-'))
                         + r'(?: [0-9a-f]{32})?', transaction)
            or re.fullmatch(r'ASDIG database setup-' + re.escape(module.INSTALL_OPERATION.removeprefix('install-'))
                            + r' [0-9a-f]{32}', transaction)
            for module in (postgresql_manager, mongodb_manager) if module.installed()
        )
        if database_job:
            result['job'] = job
        result['package_busy'] = job['running']
        return result

    queries = {
        'processes': """SELECT JSON_OBJECT('id', ID, 'user', USER, 'host', HOST, 'database', DB,
            'command', COMMAND, 'seconds', TIME, 'state', STATE)
            FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID()
            ORDER BY (COMMAND = 'Sleep'), TIME DESC, ID LIMIT 100""",
        'configuration': """SELECT JSON_OBJECT('name', VARIABLE_NAME, 'value', GLOBAL_VALUE)
            FROM information_schema.SYSTEM_VARIABLES WHERE VARIABLE_NAME IN
            ('VERSION', 'MAX_CONNECTIONS', 'INNODB_BUFFER_POOL_SIZE', 'WAIT_TIMEOUT',
             'SLOW_QUERY_LOG', 'LONG_QUERY_TIME', 'MAX_ALLOWED_PACKET', 'THREAD_CACHE_SIZE')
            ORDER BY VARIABLE_NAME""",
        'remote': """SELECT JSON_OBJECT('name', VARIABLE_NAME, 'value', GLOBAL_VALUE)
            FROM information_schema.SYSTEM_VARIABLES WHERE VARIABLE_NAME IN
            ('BIND_ADDRESS', 'PORT', 'SKIP_NETWORKING', 'HAVE_SSL', 'REQUIRE_SECURE_TRANSPORT')
            ORDER BY VARIABLE_NAME""",
    }
    if not isinstance(view, str) or view not in queries:
        raise ValueError('Unknown database server view.')
    try:
        raw = require(*MARIADB_ADMIN, input_data=(queries[view] + ';\n').encode())
        result['rows'] = [json.loads(line) for line in raw.splitlines()]
    except (OSError, ValueError, subprocess.SubprocessError):
        result['read_error'] = 'MariaDB diagnostics are unavailable. Check the local MariaDB service.'
    return result


def queue_database_uninstall(request, engine, preview):
    status = unit_status(DNF_UNIT)
    if dnf_busy(status) or reboot_pending() or network_settings.pending(require):
        raise ValueError('Wait for pending server maintenance before uninstalling.')
    helper = Path(__file__).with_name('extensions') / f'{engine}_uninstall.py'
    agent.trusted_chain(helper)
    command = ['/usr/bin/python3', str(helper), engine]
    if preview:
        result = run(*command)
        if result.returncode != 0:
            raise ValueError(result.stderr.decode(errors='replace').strip()[-1000:]
                             or 'The uninstall preview could not be prepared.')
        return json.loads(result.stdout)

    fingerprint = request.get('uninstall_preview')
    if (request.get('confirmation') != 'UNINSTALL' or not isinstance(fingerprint, str)
            or not re.fullmatch(r'[0-9a-f]{64}', fingerprint)):
        raise ValueError('Review the package list and type UNINSTALL to confirm.')
    if status.get('LoadState') == 'loaded':
        require(SYSTEMCTL, 'stop', DNF_UNIT)
        run(SYSTEMCTL, 'reset-failed', DNF_UNIT)
    description = 'ASDIG DNF uninstall-' + engine + ' ' + uuid.uuid4().hex
    require(SYSTEMD_RUN, '--unit=' + DNF_UNIT, '--remain-after-exit', '--no-block',
            '--setenv=LC_ALL=C', '--setenv=PYTHONUNBUFFERED=1', '--description=' + description,
            '--', *command, fingerprint)
    return {'message': 'Database engine uninstall queued.', 'transaction': description}


def package_operation(request, database_engine=None, before_install=None):
    status = unit_status(DNF_UNIT)
    operation = request['operation']
    if operation == 'read':
        invocation = status.get('InvocationID', '')
        output = b''
        has_updates = status.get('ExecMainStatus') == '100' and not dnf_busy(status)
        if re.fullmatch(r'[0-9a-f]{32}', invocation) and invocation != '0' * 32:
            output = require('/usr/bin/journalctl', '--no-pager', '--output=cat', '--lines=4000' if has_updates else '--lines=80',
                             '_SYSTEMD_INVOCATION_ID=' + invocation)
        updates = dnf_update_rows(output[-262144:].decode('utf-8', errors='replace')) if has_updates else []
        result = {'status': status.get('ActiveState'), 'running': dnf_busy(status),
                'result': status.get('Result'), 'exit_code': status.get('ExecMainStatus'),
                'output': output[-32768:].decode('utf-8', errors='replace'),
                'checked': status.get('Description') == 'ASDIG DNF check' or has_updates,
                'updates': updates[:2000], 'updates_limited': len(updates) > 2000 or len(output) > 262144
                    or (has_updates and output.count(b'\n') >= 4000),
                'transaction': status.get('Description', '')}
        if request.get('include_kernel') is True:
            result['kernel'] = kernel_status()
        try:
            dnf_read_view(result, request)
        except (OSError, ValueError, subprocess.TimeoutExpired, agent.Refused):
            result['view_error'] = 'Could not load this DNF view. Refresh status to try again.'
        return result
    allowed = {operation} if database_engine is not None else {
        'check', 'upgrade', 'lookup', 'preview-install', 'preview-remove', 'install', 'remove',
        'automatic-enable', 'automatic-disable',
    }
    if operation not in allowed:
        raise ValueError('Unknown DNF operation.')
    if dnf_busy(status) or reboot_pending() or network_settings.pending(require):
        raise ValueError('Wait for the running package operation or cancel the scheduled reboot.')
    if operation in {'automatic-enable', 'automatic-disable'}:
        return dnf_automatic(request)
    if not os.access(DNF, os.X_OK):
        raise ValueError('DNF is unavailable on this server.')
    package = database_engine[0] if database_engine is not None else request.get('package')
    if operation not in {'check', 'upgrade'} and (
        not isinstance(package, str) or not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9+_.-]{0,127}', package)
        or package.lower().endswith('.rpm')
    ):
        raise ValueError('Enter one package name from the configured repositories.')
    if operation in {'upgrade', 'install', 'remove'} and request.get('confirmation') != operation.upper():
        raise ValueError(f'Type {operation.upper()} to confirm the package transaction.')
    if database_engine is not None and request.get('confirmation') != 'INSTALL':
        raise ValueError('Type INSTALL to confirm the database engine installation.')
    if before_install is not None:
        before_install()
    transaction = request.get('transaction')
    if transaction is not None:
        if (not isinstance(transaction, str) or not re.fullmatch(r'[0-9a-f-]{36}', transaction)
                or package != 'nginx-mod-modsecurity' or operation not in {'preview-install', 'install'}):
            raise ValueError('Invalid ModSecurity package transaction.')
        if operation == 'install':
            if status.get('Description') != 'ASDIG ModSecurity preview-install ' + transaction:
                raise ValueError('The package preview changed. Run Preview install again.')
            preview = package_operation({'operation': 'read'})
            if 'Transaction Summary' not in preview['output'] or 'Operation aborted.' not in preview['output']:
                raise ValueError('DNF did not return a reviewable install preview.')
    if status.get('LoadState') == 'loaded':
        require(SYSTEMCTL, 'stop', DNF_UNIT)
        run(SYSTEMCTL, 'reset-failed', DNF_UNIT)
    if database_engine is not None:
        repository = database_engine[2]
        dnf_args = ['-y', '--setopt=gpgcheck=1', f'--setopt={repository}.gpgcheck=1',
                    'repository-packages', repository, 'install', package]
    elif operation == 'check':
        dnf_args = ['--refresh', 'check-update']
    elif operation == 'upgrade':
        dnf_args = ['--refresh', '-y', 'upgrade']
    elif operation == 'lookup':
        dnf_args = ['list', '--', package]
    else:
        action = operation.removeprefix('preview-')
        dnf_args = ['--assumeno' if operation.startswith('preview-') else '-y']
        if action == 'remove':
            dnf_args.append('--setopt=clean_requirements_on_remove=False')
        dnf_args.extend([action, '--', package])
    args = ['--property=SuccessExitStatus=100'] if operation == 'check' else []
    description = 'ASDIG DNF ' + operation
    if transaction is not None:
        description = 'ASDIG ModSecurity ' + operation + ' ' + transaction
    if database_engine is not None:
        description += ' ' + uuid.uuid4().hex
    require(SYSTEMD_RUN, '--unit=' + DNF_UNIT, '--remain-after-exit', '--no-block', '--setenv=LC_ALL=C',
            '--setenv=PYTHONUNBUFFERED=1', *args, '--description=' + description, '--', DNF, *dnf_args)
    return {'message': 'DNF operation queued. Refresh this page for the result.', 'transaction': description}


def reboot(request):
    pending = reboot_pending()
    operation = request['operation']
    if operation == 'read':
        return {'pending': pending}
    if operation == 'cancel':
        if pending:
            require(SYSTEMCTL, 'stop', REBOOT_TIMER)
        return {'message': 'No ASDIG reboot is scheduled.'}
    if operation != 'schedule' or request.get('confirmation') != 'REBOOT':
        raise ValueError('Type REBOOT to schedule a reboot.')
    if pending or dnf_busy(unit_status(DNF_UNIT)) or network_settings.pending(require):
        raise ValueError('A reboot or package operation is already in progress.')
    require(SYSTEMD_RUN, '--unit=asdig-reboot', '--on-active=1min', '--timer-property=AccuracySec=1s',
            '--timer-property=RemainAfterElapse=no', '--', SYSTEMCTL, 'reboot')
    return {'message': 'Reboot scheduled in one minute.'}


def dispatch(request):
    actor = request.get('actor')
    if (type(actor) is not int or not 1 <= actor < 10**18
            or agent.sql('SELECT COUNT(*) FROM users WHERE id=' + str(actor)
                         + ' AND is_admin=1 AND is_active=1') != '1'):
        raise ValueError('Server maintenance requires an active administrator.')
    page = request.get('page')
    operation = request.get('operation')
    if not isinstance(operation, str):
        raise ValueError('Invalid maintenance operation.')
    try:
        if page == 'native-account-recovery':
            import native_account_recovery
            if operation == 'status':
                return native_account_recovery.status(request)
            return native_account_recovery.queue(request)
        if page == 'cpanel-migration':
            import cpanel_migration_panel
            if operation == 'status':
                return cpanel_migration_panel.status(request)
            if operation == 'run':
                return {'run': cpanel_migration_panel.run_status(request.get('run'), request.get('diff'))}
            return cpanel_migration_panel.queue(request)
        if page == 'asdig-server-migration' and operation in ('preflight', 'stage', 'status'):
            import asdesk_server_migration
            if operation == 'status':
                return asdesk_server_migration.status(request)
            return asdesk_server_migration.queue(request, operation)
        if page == 'database-server' and operation in ('database-restore-list', 'database-restore-queue', 'database-restore-status'):
            import database_restore
            if operation == 'database-restore-list':
                return database_restore.choices(request.get('engine'))
            if operation == 'database-restore-status':
                return database_restore.status(request)
            return database_restore.queue(request)
        if page == 'database-server' and operation == 'read':
            return database_server(request)
        if page == 'database-server' and operation == 'mongodb-job':
            return mongodb_manager.job_status(request.get('job'))
        fd = os.open('/run/asdesk-server-tools.lock', os.O_CREAT | os.O_NOFOLLOW | os.O_RDWR, 0o600)
        with os.fdopen(fd, 'r+') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            if page == 'network-configuration':
                if operation == 'read':
                    return network()
                if operation == 'network-trial' and (reboot_pending() or dnf_busy(unit_status(DNF_UNIT))):
                    raise ValueError('Wait for server maintenance to finish before starting a network trial.')
                return {'message': network_settings.change(require, request)}
            if page in {'root-crontab', 'user-crontabs'}:
                return crontab(page, request)
            if page == 'dnf-packages':
                return package_operation(request)
            if page == 'database-server':
                return database_server(request)
            if page == 'reboot-server':
                return reboot(request)
    except BlockingIOError:
        raise ValueError('Another maintenance request is being processed. Try again.') from None
    except (OSError, KeyError, UnicodeError, subprocess.SubprocessError):
        raise ValueError('The maintenance service could not complete the request.') from None
    raise ValueError('Unknown maintenance operation.')
