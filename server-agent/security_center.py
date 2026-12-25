"""Admin-only security inventory and constrained operations for the panel."""
import fcntl
import json
import os
from pathlib import Path
import pwd
import re
import shutil
import stat
import subprocess
import tempfile
import time

import agent
import security_firewall as firewall
import security_ssh as ssh

MODULES = Path('/usr/local/libexec/asdesk-agent')
SYSTEMCTL = '/usr/bin/systemctl'
NGINX = '/usr/sbin/nginx'
SSHD = '/usr/sbin/sshd'
SYSTEMD_RUN = '/usr/bin/systemd-run'
JOURNAL = '/usr/bin/journalctl'
MODSEC = agent.MODSEC_SHARED
ENGINE = agent.MODSEC_ENGINE
SCANS = {
    'malware-scanner': ('clamscan', ['--recursive', '--infected', '--follow-dir-symlinks=0', '--follow-file-symlinks=0']),
    'rkhunter': ('rkhunter', ['--check', '--skip-keypress', '--nocolors', '--nolog']),
    'lynis': ('lynis', ['audit', 'system', '--quick', '--no-colors']),
    'symlink-scanner': ('python3', ['-I', str(MODULES / 'security_symlinks.py')]),
}


def command(*args, codes=(0,), timeout=5):
    result = subprocess.run(args, capture_output=True, timeout=timeout, env={**agent.ENV, 'LANG': 'C', 'LC_ALL': 'C'})
    if result.returncode not in codes:
        raise ValueError('The operating system refused the security request. Check the related service.')
    return result.stdout.decode('utf-8', errors='replace').strip()


def output(text):
    return re.sub(r'[\x00-\x08\x0b-\x1f\x7f]', '', text)[-40000:]


def optional(*args):
    try:
        return command(*args)
    except (ValueError, OSError, subprocess.SubprocessError):
        return 'Unavailable'


def enabled_accounts():
    rows = agent.sql("SELECT JSON_OBJECT('id',id,'username',username,'status',status,'ssh',ssh_enabled,"
                     "'workers',php_max_children,'timeout',request_timeout,'files',open_files)"
                     ' FROM hosting_accounts ORDER BY id DESC LIMIT 200')
    return [json.loads(row) for row in rows.splitlines()]


def hosting_user(account):
    if type(account) is not int or not 1 <= account < 10**18:
        raise ValueError('Choose an active hosting account.')
    name = agent.sql(f"SELECT username FROM hosting_accounts WHERE id={account} AND status IN ('active','ssl_pending')")
    if not re.fullmatch(r'[a-z][a-z0-9_]{2,15}', name) or name in agent.RESERVED:
        raise ValueError('Choose an active hosting account.')
    user = pwd.getpwnam(name)
    home = Path('/home') / name
    if user.pw_uid < 1000 or user.pw_gid < 1000 or user.pw_dir != str(home):
        raise ValueError('The hosting account identity could not be verified.')
    info = home.lstat()
    if not stat.S_ISDIR(info.st_mode) or info.st_uid != user.pw_uid:
        raise ValueError('The hosting home could not be verified.')
    return name, home


def service_state(unit):
    result = command(SYSTEMCTL, 'show', '--property=LoadState,ActiveState,SubState,Result,ExecMainStatus,InvocationID,Description',
                     unit, codes=(0, 1))
    values = dict(line.split('=', 1) for line in result.splitlines() if '=' in line)
    return values or {'ActiveState': 'inactive'}


def scan(page, request):
    executable, args = SCANS[page]
    path = shutil.which(executable, path=agent.ENV['PATH'])
    unavailable = None
    if not path or (page == 'symlink-scanner' and not (MODULES / 'security_symlinks.py').is_file()):
        unavailable = 'Scanner executable or helper is missing.'
    elif page == 'malware-scanner':
        database = Path('/var/lib/clamav')
        if not any(file.is_file() for pattern in ('*.cvd', '*.cld') for file in database.glob(pattern)):
            unavailable = 'ClamAV signatures are missing. Update the signature database on the server.'

    unit = 'asdig-security-' + page + '.service'
    state = service_state(unit)
    busy = state.get('ActiveState') in {'activating', 'deactivating'} or state.get('SubState') == 'running'
    action = request['operation']
    scoped = page in {'malware-scanner', 'symlink-scanner'}
    if action == 'read':
        invocation = state.get('InvocationID', '')
        lines = ''
        current = bool(re.fullmatch(r'[a-f0-9]{32}', invocation) and invocation != '0' * 32)
        journal_filter = ('_SYSTEMD_INVOCATION_ID=' + invocation,) if current else ('-u', unit)
        lines = optional(JOURNAL, '--no-pager', '-o', 'cat' if current else 'short-iso', '-n', '150', *journal_filter)
        if lines == '-- No entries --':
            lines = ''
        description = state.get('Description', '')
        return {'available': unavailable is None, 'unavailable_reason': unavailable, 'running': busy,
                'state': state.get('ActiveState'), 'result': state.get('Result') if current else None,
                'exit': state.get('ExecMainStatus') if current else None,
                'journal_available': lines != 'Unavailable', 'historical_output': not current,
                'output': output(lines) if lines != 'Unavailable' else '',
                'scan_scope': description if description.startswith('ASDIG scanner: ') else '',
                'scanner': executable}
    if action == 'scan-cancel':
        if busy:
            command(SYSTEMCTL, 'stop', '--no-block', unit)
        return {'message': 'Scan cancellation requested.'}
    if action != 'scan-start' or busy:
        raise ValueError('Unknown scan action or scanner already running.')
    if unavailable is not None:
        raise ValueError(unavailable)
    target = []
    description = 'ASDIG scanner: ' + page + ' (server)'
    if scoped:
        name, home = hosting_user(request.get('account'))
        description = 'ASDIG scanner: ' + page + ' (account ' + name + ')'
        target = ['--property=User=' + name, '--property=WorkingDirectory=' + str(home)]
        args = [*args, str(home)]
    if state.get('LoadState') == 'loaded':
        command(SYSTEMCTL, 'stop', unit)
        command(SYSTEMCTL, 'reset-failed', unit, codes=(0, 1))
    result_codes = ['--property=SuccessExitStatus=1'] if page == 'malware-scanner' else []
    command(SYSTEMD_RUN, '--unit=' + unit, '--description=' + description, '--no-block', '--remain-after-exit',
            '--property=RuntimeMaxSec=900', '--property=MemoryMax=1G', '--property=Nice=10',
            '--property=NoNewPrivileges=yes', '--property=UMask=0077', *target, *result_codes, '--', path, *args)
    return {'message': 'Scan queued. Refresh this page for results.'}


def host_keys():
    fingerprints = []
    for path in sorted(Path('/etc/ssh').glob('ssh_host_*_key.pub'))[:20]:
        try:
            agent.trusted_chain(path)
            if stat.S_ISREG(path.lstat().st_mode):
                fingerprints.append(command('/usr/bin/ssh-keygen', '-lf', str(path)))
        except (ValueError, OSError, agent.Refused):
            continue
    return '\n'.join(fingerprints) or 'No readable host public keys were found.'


def site_modsecurity(account, mode=None):
    if type(account) is not int or not 1 <= account < 10**18:
        raise ValueError('Select a valid hosting account.')

    row = agent.fetch(account)
    agent.root_owned(agent.CONFIG, True)
    spec = agent.validate_spec(row, json.loads(agent.CONFIG.read_text()))
    journal_path = agent.STATE / f'{account}.json'
    agent.root_owned(journal_path, True)
    journal_text = journal_path.read_text()
    journal = json.loads(journal_text)
    if (row['status'] != 'active' or journal.get('stage') != 'active'
            or not agent.spec_matches(journal.get('spec'), spec)
            or not spec.ssl_requested):
        raise ValueError('This operation requires an active managed account with HTTPS.')

    site = spec.site_file
    rules = agent.modsecurity_site_rules(spec)
    agent.trusted_chain(site)
    agent.trusted_chain(rules)
    current = site.read_text()
    saved = rules.read_text() if rules.exists() else None
    legacy = f'    modsecurity on;\n    modsecurity_rules_file {MODSEC};\n'
    shared = journal.get('modsecurity_shared', False)
    manual = not shared and saved is None and current == agent.render_nginx(spec, True, waf=legacy)
    if not manual and current != agent.render_nginx(spec, True):
        raise ValueError('The website configuration differs from the ASDIG template.')
    source = saved
    if manual or shared:
        agent.trusted_chain(MODSEC)
        source = MODSEC.read_text()
    engines = list(ENGINE.finditer(source or ''))
    if source is not None and len(engines) != 1:
        raise ValueError('Expected exactly one ModSecurity rules engine directive.')
    current_mode = engines[0][2] if engines else 'Off'
    if mode is None:
        return {'site_mode': current_mode, 'site_manual': manual, 'site_policy': 'Shared' if shared else current_mode}
    if mode not in {'Off', 'DetectionOnly', 'On', 'Shared'}:
        raise ValueError('Unknown ModSecurity mode.')

    def status():
        return command('/usr/bin/curl', '--noproxy', '*', '--max-time', '2',
                       '--resolve', f'{spec.domain}:443:127.0.0.1', '-sS', '-o', '/dev/null',
                       '-w', '%{http_code}', f'https://{spec.domain}/', timeout=3)

    baseline = status()
    if not re.fullmatch(r'[23][0-9]{2}', baseline):
        raise ValueError('The site must pass its local HTTPS check before applying changes.')
    if mode == 'Shared':
        agent.trusted_chain(MODSEC)
        if not MODSEC.is_file() or len(list(ENGINE.finditer(MODSEC.read_text()))) != 1:
            raise ValueError('Configure the shared rules engine before selecting shared policy.')
    if mode in {'DetectionOnly', 'On'}:
        if source is None:
            template = MODSEC if MODSEC.exists() else Path('/etc/nginx/modsecurity.conf')
            agent.trusted_chain(template)
            source = template.read_text()
        if len(list(ENGINE.finditer(source))) != 1:
            raise ValueError('Expected exactly one ModSecurity rules engine directive.')
        source = ENGINE.sub(lambda match: match[1] + mode + match[3], source.replace(CRS_BLOCK, ''))
        map_pattern = r'(?mi)^([ \t]*SecUnicodeMapFile[ \t]+)unicode\.mapping(?=[ \t])'
        if re.search(map_pattern, source):
            unicode_map = Path('/etc/nginx/unicode.mapping')
            agent.trusted_chain(unicode_map)
            if not unicode_map.is_file():
                raise ValueError('The packaged Unicode map is missing.')
            source = re.sub(map_pattern, r'\g<1>/etc/nginx/unicode.mapping', source)
        rules.parent.mkdir(mode=0o755, exist_ok=True)

    def publish(path, content, permissions):
        fd, temporary = tempfile.mkstemp(prefix='.asdig-waf-', dir=path.parent)
        try:
            with os.fdopen(fd, 'w') as stream:
                stream.write(content)
                os.fchmod(stream.fileno(), permissions)
            os.replace(temporary, path)
            command('/usr/sbin/restorecon', str(path))
        finally:
            Path(temporary).unlink(missing_ok=True)

    permissions = stat.S_IMODE(site.stat().st_mode)
    try:
        if mode in {'Off', 'Shared'}:
            rules.unlink(missing_ok=True)
        else:
            publish(rules, source, 0o640)
        journal['modsecurity_shared'] = mode == 'Shared'
        publish(journal_path, json.dumps(journal, indent=2) + '\n', 0o600)
        publish(site, agent.render_nginx(spec, True), permissions)
        command(NGINX, '-t')
        command(SYSTEMCTL, 'reload', 'nginx')
        for attempt in range(3):
            try:
                if status() == baseline:
                    break
            except (ValueError, subprocess.TimeoutExpired):
                pass
            if attempt < 2:
                time.sleep(0.25)
        else:
            raise ValueError('HTTPS response changed after the reload.')
    except Exception as error:
        try:
            if saved is None:
                rules.unlink(missing_ok=True)
            else:
                publish(rules, saved, 0o640)
            publish(journal_path, journal_text, 0o600)
            publish(site, current, permissions)
            command(NGINX, '-t')
            command(SYSTEMCTL, 'reload', 'nginx')
        except Exception:
            raise ValueError('ModSecurity rollback could not be verified. Check NGINX immediately.') from error
        raise ValueError(f'ModSecurity change rolled back. {error}') from error
    return {'message': f'{spec.domain}: {mode} applied. HTTPS returned {baseline}.'}


CRS_ROOT = Path('/etc/nginx/modsec/crs')
CRS_SETUP = CRS_ROOT / 'crs-setup.conf'
CRS_RULES = CRS_ROOT / 'rules'
CRS_BLOCK = f'# BEGIN ASDIG OWASP CRS\nInclude {CRS_SETUP}\nInclude {CRS_RULES}/*.conf\n# END ASDIG OWASP CRS\n'


def crs_ready():
    agent.trusted_chain(CRS_SETUP)
    agent.trusted_chain(CRS_RULES)
    rules = list(CRS_RULES.glob('*.conf'))
    for path in rules:
        agent.trusted_chain(path)
    return CRS_SETUP.is_file() and bool(rules) and all(path.is_file() for path in rules)


def modsecurity_sites():
    sites = json.loads(agent.sql(
        "SELECT COALESCE(JSON_ARRAYAGG(JSON_OBJECT('id',id,'domain',primary_domain)),JSON_ARRAY()) "
        "FROM hosting_accounts"
    ))
    return sorted(sites, key=lambda site: site['domain'])


def modsecurity_events(account):
    sites = modsecurity_sites()
    domains = {site['domain'] for site in sites if not account or site['id'] == account}
    if account and not domains:
        raise ValueError('Select a valid hosting account.')
    recent = command(JOURNAL, '--no-pager', '-q', '-u', 'nginx.service', '-n', '500', '-o', 'short-iso')
    path = Path('/var/log/nginx/error.log')
    file_text = ''
    if path.exists():
        agent.trusted_chain(path.parent)
        descriptor = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_CLOEXEC)
        with os.fdopen(descriptor, 'rb') as stream:
            info = os.fstat(stream.fileno())
            nginx_uid = pwd.getpwnam('nginx').pw_uid
            if (not stat.S_ISREG(info.st_mode) or info.st_uid not in {0, nginx_uid}
                    or info.st_mode & 0o022):
                raise agent.Refused('NGINX error log is not a trusted regular file.')
            stream.seek(max(0, info.st_size - 512 * 1024))
            file_text = stream.read(512 * 1024).decode(errors='replace')
    events = []
    seen = set()
    for line in reversed((recent + '\n' + file_text).splitlines()):
        if 'ModSecurity:' not in line:
            continue
        server = re.search(r'(?:^|, )server: ([^, ]+)', line)
        rule = re.search(r'\[id "([0-9]{1,12})"\]', line)
        if not server or server[1] not in domains or not rule:
            continue
        uri = re.search(r'\[uri "([^"]*)"\]', line)
        stamp = re.search(r'\d{4}[-/]\d{2}[-/]\d{2}[T ]\d{2}:\d{2}:\d{2}', line)
        event = {
            'site': server[1], 'rule': rule[1],
            'time': stamp[0].replace('/', '-').replace('T', ' ') if stamp else '',
            'path': output(uri[1].partition('?')[0][:240]) if uri else '',
            'action': 'Blocked' if re.search(r'ModSecurity: Access denied', line, re.I) else 'Matched',
        }
        key = tuple(event.values())
        if key not in seen:
            events.append(event)
            seen.add(key)
    events.sort(key=lambda event: event['time'], reverse=True)
    return {'events': events[:100], 'sites': sites, 'selected': account}


def modsecurity(request):
    if request['operation'] == 'waf-logs':
        return modsecurity_events(request.get('account'))
    if request['operation'] == 'waf-site-mode':
        if request.get('mode') not in {'Off', 'DetectionOnly', 'On', 'Shared'}:
            raise ValueError('Unknown ModSecurity mode.')
        with agent.queue_lock('ModSecurity site update') as acquired:
            if not acquired:
                raise ValueError('An account operation is running. Try again shortly.')
            return site_modsecurity(request.get('account'), request['mode'])
    config = command(NGINX, '-T')
    integrated = bool(re.search(r'(?m)^\s*modsecurity\s+on\s*;', config))
    current = ''
    if MODSEC.exists():
        agent.trusted_chain(MODSEC)
        current = MODSEC.read_text()
    matches = list(ENGINE.finditer(current))
    if request['operation'] == 'read':
        sites = json.loads(agent.sql(
            "SELECT COALESCE(JSON_ARRAYAGG(JSON_OBJECT('id',id,'domain',primary_domain)),JSON_ARRAY()) "
            "FROM hosting_accounts WHERE status='active' AND ssl_requested=1"
        ))
        selected = request.get('account')
        result = {'integrated': integrated, 'editable': len(matches) == 1,
                  'mode': matches[0][2] if len(matches) == 1 else 'Unavailable',
                  'connector': bool(optional('/usr/bin/rpm', '-q', 'nginx-mod-modsecurity')),
                  'shared_ready': len(matches) == 1,
                  'crs_enabled': CRS_BLOCK in current,
                  'crs_ready': crs_ready(),
                  'sites': sorted(sites, key=lambda site: site['domain']), 'selected': selected}
        if selected:
            try:
                result.update(site_modsecurity(selected))
            except (ValueError, OSError, agent.Refused) as error:
                result['site_error'] = str(error)
        return result
    if request['operation'] in {'waf-crs-enable', 'waf-crs-disable'}:
        if len(matches) != 1:
            raise ValueError('Configure the shared rules engine first.')
        enabling = request['operation'] == 'waf-crs-enable'
        if enabling and (matches[0][2].lower() != 'detectiononly' or not crs_ready()):
            raise ValueError('Stage OWASP CRS and set the shared engine to Detection only first.')
        if CRS_BLOCK not in current and re.search(r'(?mi)^\s*Include\s+.*(?:crs|coreruleset)', current):
            raise ValueError('Review existing CRS includes before managing CRS from ASDIG.')
        updated = current.replace(CRS_BLOCK, '')
        if enabling:
            updated = updated.rstrip() + '\n\n' + CRS_BLOCK
        return apply_shared_mode(current, updated, 'Shared OWASP CRS ' + ('enabled.' if enabling else 'disabled.'))
    mode = request.get('mode')
    if request['operation'] != 'waf-mode' or len(matches) != 1 or mode not in {'On', 'DetectionOnly', 'Off'}:
        raise ValueError('A supported active ModSecurity configuration is required.')
    updated = ENGINE.sub(lambda match: match[1] + mode + match[3], current, count=1)
    return apply_shared_mode(current, updated, 'ModSecurity mode updated.')


def apply_shared_mode(current, updated, message):
    with agent.queue_lock('ModSecurity shared policy update') as acquired:
        if not acquired:
            raise ValueError('An account operation is running. Try again shortly.')
        if MODSEC.read_text() != current:
            raise ValueError('The shared rules file changed. Refresh and retry.')
        return update_shared_rules(current, updated, message)


def update_shared_rules(current, updated, message):
    info = MODSEC.stat()

    def publish(text):
        fd, temporary = tempfile.mkstemp(prefix='.asdig-modsec-', dir=MODSEC.parent)
        try:
            with os.fdopen(fd, 'w') as stream:
                stream.write(text)
                os.fchown(stream.fileno(), info.st_uid, info.st_gid)
                os.fchmod(stream.fileno(), stat.S_IMODE(info.st_mode))
            os.replace(temporary, MODSEC)
            command('/usr/sbin/restorecon', str(MODSEC))
        finally:
            Path(temporary).unlink(missing_ok=True)

    try:
        publish(updated)
        command(NGINX, '-t')
        command(SYSTEMCTL, 'reload', 'nginx')
    except Exception:
        publish(current)
        command(NGINX, '-t')
        command(SYSTEMCTL, 'reload', 'nginx')
        raise
    return {'message': message + ' NGINX reloaded.'}


def certificates():
    root = Path('/etc/letsencrypt')
    result = []
    paths = sorted((root / 'live').glob('asdig-*'))[:50]
    for path in paths:
        try:
            agent.trusted_chain(path)
            certificate = (path / 'fullchain.pem').resolve(strict=True)
            if not certificate.is_relative_to(root / 'archive' / path.name) or not re.fullmatch(r'fullchain[0-9]+\.pem', certificate.name):
                continue
            agent.trusted_chain(certificate)
            details = command('/usr/bin/openssl', 'x509', '-in', str(certificate), '-noout',
                              '-subject', '-issuer', '-dates', '-fingerprint', '-sha256')
        except (ValueError, OSError, agent.Refused):
            details = 'Certificate metadata unavailable.'
        result.append({'name': path.name, 'details': output(details)})
    return result


def read(page):
    if page in {'shell-access', 'user-limits'}:
        return {'accounts': enabled_accounts()}
    if page == 'user-monitoring':
        return {'output': output(optional('/usr/bin/who', '-u') or 'No interactive users reported.')}
    if page == 'selinux':
        return {'output': output(optional('/usr/sbin/sestatus'))}
    if page == 'process-security':
        processes = command('/usr/bin/ps', '-eo', 'pid,user,comm,%cpu,%mem', '--sort=-%cpu')
        return {'output': output('\n'.join(processes.splitlines()[:101]))}
    if page == 'resource-limits':
        return {'output': output(optional(SYSTEMCTL, 'show', '--property=Id,ControlGroup,TasksCurrent,TasksMax,MemoryCurrent,MemoryMax,CPUQuotaPerSecUSec',
                                          'nginx.service', 'mariadb.service', 'php84-php-fpm.service', 'sshd.service'))}
    if page == 'ssh-configuration':
        return {'output': output(ssh.config(command)), 'ports': ssh.active_ports(command),
                'sshd_config': ssh.read_main_config()}
    if page == 'ssh-keys':
        return {'output': output(host_keys())}
    if page == 'ssh-login-manager':
        return {'output': output(optional(JOURNAL, '--no-pager', '-o', 'short-iso', '-n', '100',
                                          '-u', 'sshd.service', '-u', 'asdig-sftp.service', '-u', 'asdesk-sftp.service'))}
    if page == 'ssl-certificates':
        return {'certificates': certificates(), 'renewal': service_state('asdesk-service-ssl-renew.service').get('ActiveState')}
    raise ValueError('Unknown security page.')


def dispatch(request):
    actor = request.get('actor')
    if (type(actor) is not int or not 1 <= actor < 10**18
            or agent.sql(f'SELECT COUNT(*) FROM users WHERE id={actor} AND is_admin=1 AND is_active=1') != '1'):
        raise ValueError('Security Center requires an active administrator.')
    page = request.get('page')
    operation = request.get('operation')
    if page == 'csf-firewall' and operation == 'control-status':
        import security_csf
        return security_csf.control_status(command, request)
    try:
        if page in SCANS and operation == 'read':
            return scan(page, request)
        fd = os.open('/run/asdesk-security-center.lock', os.O_CREAT | os.O_NOFOLLOW | os.O_RDWR, 0o600)
        with os.fdopen(fd, 'r+') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            if page == 'csf-firewall' and operation in {'install-status', 'install-csf'}:
                import csf_install
                return csf_install.status(command) if operation == 'install-status' else csf_install.queue(command, request)
            if page == 'csf-firewall':
                import security_csf
                if request.get('job') is not None:
                    return security_csf.queue_control(command, request)
                return security_csf.dispatch(command, request)
            if page in SCANS:
                return scan(page, request)
            if page in {'firewall-rules', 'access-rules'}:
                if operation == 'read':
                    return firewall.view(command, page == 'access-rules')
                return {'message': firewall.change(command, request, page == 'access-rules')}
            if page == 'modsecurity':
                return modsecurity(request)
            if page == 'ssh-configuration':
                if operation == 'ssh-hardening':
                    return ssh.hardening(command, request)
                if operation == 'ssh-port-add':
                    return ssh.add_port(command, request)
                if operation == 'ssh-port-remove':
                    return ssh.remove_port(command, request)
                if operation == 'ssh-config-save':
                    return ssh.save_main_config(command, request)
            if page == 'ssh-keys' and request.get('account'):
                name, home = hosting_user(request['account'])
                if operation == 'read':
                    fingerprints = output(host_keys())
                    return {'output': fingerprints, **ssh.edit_keys(command, name, home, request)}
                return ssh.edit_keys(command, name, home, request)
            if page == 'ssl-certificates' and operation == 'ssl-renew':
                if service_state('asdesk-service-ssl-renew.service').get('LoadState') != 'loaded':
                    raise ValueError('The managed service renewal unit is unavailable.')
                command(SYSTEMCTL, 'start', '--no-block', 'asdesk-service-ssl-renew.service')
                return {'message': 'Managed service certificate renewal check queued.'}
            if operation == 'read':
                return read(page)
    except BlockingIOError:
        raise ValueError('Another Security Center request is running. Try again.') from None
    except (OSError, KeyError, subprocess.SubprocessError, agent.Refused):
        raise ValueError('The security service could not complete this request.') from None
    raise ValueError('Unknown Security Center operation.')
