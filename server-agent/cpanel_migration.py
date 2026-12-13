#!/usr/bin/env python3
"""Plan and run an archive-based cPanel migration into an existing ASDIG account."""
import argparse
from functools import partial
import json
import os
from pathlib import Path, PurePosixPath
import re
import sys
import tarfile
from types import SimpleNamespace

sys.path.insert(0, str(Path(__file__).resolve().parent))
import account_recovery as recovery
import agent
import cwp_workflow as workflow

RUN_PREFIX = 'cpanel-run-'
SECTIONS = {'homedir', 'mysql', 'dnszones'}
ZONE = re.compile(r'[a-z0-9][a-z0-9.-]{1,251}[a-z0-9]\.db', re.I)
DATABASE = re.compile(r'[a-z0-9_]{1,64}\.sql(?:\.gz)?', re.I)


def archive_parts(path):
    parts = path.parts
    if parts and parts[0] in SECTIONS:
        return (), parts
    if len(parts) > 1 and parts[1] in SECTIONS:
        return parts[:1], parts[1:]
    return None, ()


def mailbox_path(path):
    root, parts = archive_parts(path)
    if parts[:2] != ('homedir', 'mail'):
        return None
    for length in (4, 2):
        rest = parts[length:]
        if rest[:1] == ('Maildir',):
            length += 1
            rest = rest[1:]
        if len(rest) == 2 or (len(rest) == 3 and rest[0].startswith('.')):
            if rest[-2] in ('cur', 'new'):
                return PurePosixPath(*root, *parts[:length])
    return None


def inventory(source, website_prefix=None):
    selected = recovery.member_path(website_prefix) if website_prefix else None
    if selected is not None:
        _, parts = archive_parts(selected)
        if parts[:1] != ('homedir',) or len(parts) < 2 or parts[1] in ('mail', 'etc', 'ssl'):
            raise ValueError('Select a website directory under homedir.')
    roots, websites, databases, zones, mailboxes = set(), {}, [], [], {}
    account = {}
    php_versions = set()
    manual = set()
    metadata_count = 0
    with tarfile.open(fileobj=source, mode='r|*') as archive:
        for item, path in recovery.members(archive):
            raw_parts = path.parts
            metadata_parts = raw_parts[1:] if len(raw_parts) > 1 and raw_parts[1] in ('cp', 'userdata', 'cron', 'va', 'vad', 'ssl', 'sslkeys', 'sslcerts', 'mysql') else raw_parts
            if metadata_parts and metadata_parts[0] in ('cron', 'va', 'vad', 'ssl', 'sslkeys', 'sslcerts'):
                manual.add({'cron': 'Scheduled jobs', 'va': 'Mail aliases and autoresponders',
                            'vad': 'Domain aliases', 'ssl': 'Certificates', 'sslkeys': 'Certificates',
                            'sslcerts': 'Certificates'}[metadata_parts[0]])
            if item.isfile() and metadata_parts and metadata_parts[0] in ('cp', 'userdata'):
                metadata_count += 1
                if item.size > 262144 or metadata_count > 256:
                    raise ValueError('Account metadata exceeds the inspection limit.')
                with archive.extractfile(item) as metadata:
                    text = metadata.read(262145).decode('utf-8', errors='replace')
                if metadata_parts[0] == 'cp':
                    fields = dict(re.findall(r'^(USER|DNS|CONTACTEMAIL)=(.*)$', text, re.M))
                    for field, pattern in [('USER', r'[a-z][a-z0-9_]{2,15}'),
                                           ('DNS', r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]'),
                                           ('CONTACTEMAIL', r'[A-Za-z0-9._+%-]+@[A-Za-z0-9.-]+')]:
                        value = fields.get(field, '').strip()
                        if re.fullmatch(pattern, value) and len(value) <= 254:
                            account[{'USER': 'username', 'DNS': 'domain', 'CONTACTEMAIL': 'email'}[field]] = value
                else:
                    for major, minor in re.findall(r'^phpversion:\s*(?:ea-|alt-)?php([0-9])([0-9])\s*$', text, re.M):
                        php_versions.add(major + '.' + minor)
            root, parts = archive_parts(path)
            if root is None:
                continue
            roots.add(root)
            if len(roots) > 1:
                raise ValueError('Use a backup containing one cPanel account.')
            if selected is not None:
                prefix = selected if path.is_relative_to(selected) else None
            else:
                prefix = PurePosixPath(*root, 'homedir', 'public_html') if parts[:2] == ('homedir', 'public_html') else None
            if prefix is not None:
                stats = websites.setdefault(str(prefix), {'files': 0, 'bytes': 0, 'links': 0})
                if item.isfile() and path != prefix:
                    stats['files'] += 1
                    stats['bytes'] += item.size
                elif item.issym() or item.islnk():
                    stats['links'] += 1
                continue
            if not item.isfile():
                continue
            entry = {'path': str(path), 'bytes': item.size}
            if len(parts) == 2 and parts[0] == 'mysql' and DATABASE.fullmatch(path.name):
                databases.append({**entry, 'source_database': path.name.split('.')[0]})
            if len(parts) == 2 and parts[0] == 'dnszones' and ZONE.fullmatch(path.name):
                zones.append({**entry, 'zone': path.name[:-3].lower()})
            mailbox = mailbox_path(path)
            if mailbox is not None:
                stats = mailboxes.setdefault(str(mailbox), {'messages': 0, 'bytes': 0})
                stats['messages'] += 1
                stats['bytes'] += item.size
    websites = {name: stats for name, stats in websites.items() if stats['files']}
    if not websites:
        raise ValueError('No website files found. Select the document root under homedir with --website-prefix.')
    website, stats = next(iter(websites.items()))
    if stats['links']:
        raise ValueError('The selected website contains symbolic or hard links. Review and remove them from the migration copy.')
    return {
        'account_metadata': account,
        'php_versions': sorted(php_versions),
        'manual_components': sorted(manual),
        'selected_website_prefix': website,
        'website_candidates': [{'path': website, **stats}],
        'database_candidates': sorted(databases, key=lambda item: item['path']),
        'maildir_candidates': [{'path': name, **mailboxes[name]} for name in sorted(mailboxes)],
        'dns_candidates': sorted(zones, key=lambda item: item['path']),
    }


def stage_component(source, destination, kind, selected):
    result = recovery.stage_cwp_component(source, destination, kind, selected, mailbox_path, require_maildir=False)
    if kind == 'mail':
        for directory, _, _ in os.walk(destination / 'Maildir'):
            Path(directory).chmod(0o700)
    return result


def dns_operation(mode, stage, zone, administrator, review):
    report = json.loads((stage / '.asdig-component-receipt.json').read_text())
    name = PurePosixPath(report['component']['archive_path']).name
    if name[:-3].lower() != zone:
        raise ValueError('The destination zone must match the name of the archived zone.')
    return recovery.cwp_dns_operation(mode, stage, zone, administrator, review)


def validate_workflow_step(state, step):
    if state.get('cancel_requested') and step not in ('rollback', 'status'):
        raise ValueError('Migration cancellation was requested. Retry rollback or create a new workflow.')
    if step in ('finish', 'after') or step.startswith('dns-apply:'):
        if state['steps'].get('rollback', {}).get('status') == 'complete':
            raise ValueError('This website has been rolled back.')
        before = state['steps'].get('before', {})
        if before.get('status') != 'complete' or before.get('result', {}).get('web_status') != 'checks_passed':
            raise ValueError('Pass the before-cutover website checks first.')


def publish_preserving_website(archive, account, website_prefix, checksum):
    """Keep the complete previous directory in the existing atomic-exchange journal."""
    with agent.queue_lock('cPanel website publishing', foreground=True) as acquired:
        if not acquired:
            raise ValueError('The agent is busy. No website replacement was started.')
        return recovery.publish_suspended_website(
            archive, account, website_prefix, checksum, replace_existing=True)


def execute_workflow_step(recovery_adapter, state, step, path, publish, run):
    module_path = Path(__file__).with_name('cpanel_lifecycle.py')
    agent.trusted_chain(module_path)
    agent.root_owned(module_path)
    import cpanel_lifecycle
    return cpanel_lifecycle.execute(recovery_adapter, state, step, path, publish, run)


ADAPTER = SimpleNamespace(
    execute_workflow_step=execute_workflow_step,
    validate_workflow_step=validate_workflow_step,
    archive_source=recovery.archive_source,
    digest=recovery.digest,
    cwp_target=recovery.cwp_target,
    cwp_inventory=inventory,
    stage_cwp_component=stage_component,
    import_cwp_database=recovery.import_cwp_database,
    import_cwp_mailbox=partial(recovery.import_cwp_mailbox, preserve_folders=True),
    cwp_dns_operation=dns_operation,
    publish_cwp_website=publish_preserving_website,
    rollback_cwp_website=recovery.rollback_cwp_website,
    cwp_readiness=recovery.cwp_readiness,
)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest='command', required=True)
    plan = commands.add_parser('plan', help='Inventory a private cPanel or cpmove backup')
    plan.add_argument('archive', type=Path)
    plan.add_argument('--account', type=int, required=True)
    plan.add_argument('--website-prefix')
    init = commands.add_parser('init', help='Start a run from a reviewed JSON mapping')
    init.add_argument('mapping', type=Path)
    step = commands.add_parser('run', help='Read status or execute one checkpoint')
    step.add_argument('directory', type=Path)
    step.add_argument('--step', default='status')
    step.add_argument('--confirm')
    step.add_argument('--probe-path', default='/')
    step.add_argument('--retry', action='store_true')
    args = parser.parse_args()
    if os.geteuid():
        parser.error('Run as root.')
    os.umask(0o077)
    agent.trusted_chain(agent.STATE)
    agent.root_owned(agent.STATE, True)
    if args.command == 'plan':
        target = recovery.cwp_target(args.account)
        with recovery.archive_source(args.archive) as source:
            checksum = recovery.digest(source)
            report = inventory(source, args.website_prefix)
        result = {
            'target': target,
            **report,
            'mapping': {
                'archive': str(args.archive), 'sha256': checksum, 'account': args.account,
                'website_prefix': report['selected_website_prefix'], 'database': [], 'mail': [], 'dns': [],
            },
        }
    elif args.command == 'init':
        result = workflow.initialize(ADAPTER, args.mapping, RUN_PREFIX)
    else:
        result = workflow.run_step(ADAPTER, args.directory, args.step, args.confirm, args.probe_path, args.retry, RUN_PREFIX)
    print(json.dumps(result, indent=2))


if __name__ == '__main__':
    try:
        main()
    except (ValueError, OSError, EOFError, KeyError, TypeError, OverflowError, tarfile.TarError, agent.Refused) as error:
        sys.exit(str(error))
