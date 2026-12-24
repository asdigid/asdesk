"""Manage forwarding and vacation replies in one per-mailbox delivery script."""
import base64
import binascii
import json
import os
import re
from pathlib import Path
import stat
import subprocess
import tempfile

SCRIPTS = Path('/var/lib/asdesk-mail/autoresponders')
MARKER = '# asdig-autoresponder-v1 '


def read_rules(manager, name):
    path = SCRIPTS / (manager.r.email(name) + '.sieve')
    if not path.exists() and not path.is_symlink():
        return {}
    manager.a.trusted_chain(path)
    if not path.is_file() or path.stat().st_size > 40000:
        raise ValueError('Mailbox delivery script requires review.')
    with path.open() as script:
        marker = script.readline(40000)
    if not marker.startswith(MARKER):
        raise ValueError('Mailbox delivery script requires review.')
    encoded = marker[len(MARKER):].rstrip('\r\n')
    try:
        rules = json.loads(base64.b64decode(encoded, validate=True))
    except (binascii.Error, ValueError) as error:
        raise ValueError(f'Mailbox delivery settings for {name} require review.') from error
    if not isinstance(rules, dict):
        raise ValueError('Mailbox delivery settings require review.')
    if 'subject' in rules:
        return {'vacation': rules}
    return rules


def forwarding_addresses(rules):
    destinations = rules.get('forward') or []
    return [destinations] if isinstance(destinations, str) else destinations


def dovecot_redirect_limit(command=None):
    args = ['/usr/bin/doveconf', '-f', 'protocol=lmtp', '-h', 'plugin/sieve_max_redirects']
    if command is None:
        result = subprocess.run(args, capture_output=True, text=True, timeout=5, check=True)
        value = result.stdout.strip()
    else:
        value = command(args, 5).strip()
    if not value:
        return 4
    if not re.fullmatch(r'[0-9]{1,9}', value):
        raise ValueError('Invalid Dovecot redirect limit.')
    return int(value)


def configure_redirect_limit(manager, configuration, limit):
    if type(limit) is not int or not 1 <= limit <= 20:
        raise ValueError('Use a forwarding limit between 1 and 20.')
    for name in manager.registry['mailboxes']:
        if len(forwarding_addresses(read_rules(manager, name))) > limit:
            raise ValueError(f'Update the forwarding rule for {name} before lowering the limit.')

    start = '# BEGIN ASDesk Auto Forward limit'
    end = '# END ASDesk Auto Forward limit'
    block = f'{start}\nplugin {{\n  sieve_max_redirects = {limit}\n}}\n{end}'
    if start not in configuration and end not in configuration:
        return configuration.rstrip() + '\n\n' + block + '\n'
    section = re.compile(r'^' + re.escape(start) + r'\n.*?^' + re.escape(end) + r'$', re.MULTILINE | re.DOTALL)
    if configuration.count(start) != 1 or configuration.count(end) != 1 or not section.search(configuration):
        raise ValueError('The managed Dovecot forwarding limit requires administrator review.')
    return section.sub(block, configuration, count=1)


def validate_destinations(manager, name, destinations):
    limit = min(20, dovecot_redirect_limit())
    if limit == 0:
        raise ValueError('Automatic forwarding is disabled by Dovecot.')
    if not isinstance(destinations, list) or not 1 <= len(destinations) <= limit:
        raise ValueError(f'Use at most {limit} forwarding addresses.')
    destinations = [manager.r.email(address) for address in destinations]
    if len(set(destinations)) != len(destinations):
        raise ValueError('Forwarding addresses must be unique.')

    pending = {name}
    checked = set()

    def visit(target):
        target = manager.r.email(target)
        if target in pending:
            raise ValueError('Forwarding loop detected.')
        if target in checked:
            return
        if len(pending) + len(checked) >= 100:
            raise ValueError('Forwarding chain is too long.')
        pending.add(target)
        alias = manager.registry['aliases'].get(target)
        next_addresses = [alias['destination']] if alias and alias['enabled'] else forwarding_addresses(read_rules(manager, target))
        for address in next_addresses:
            visit(address)
        pending.remove(target)
        checked.add(target)

    for address in destinations:
        visit(address)
    return destinations


def render_script(manager, name, rules, vacation_script):
    marker = base64.b64encode(json.dumps(rules).encode()).decode()
    vacation = rules.get('vacation')
    destinations = forwarding_addresses(rules)
    keep_copy = rules.get('keep_copy', True)
    source = MARKER + marker + '\n'
    if destinations and keep_copy:
        source += 'require "copy";\n'
    if vacation:
        source += vacation_script(name, vacation).split('\n', 1)[1]
    modifier = ' :copy' if keep_copy else ''
    for destination in destinations:
        source += f'redirect{modifier} "{manager.r.email(destination)}";\n'
    return source


def publish_rules(manager, name, rules, vacation_script):
    path = SCRIPTS / (manager.r.email(name) + '.sieve')
    binary = path.with_suffix('.svbin')
    if not rules:
        path.unlink(missing_ok=True)
        binary.unlink(missing_ok=True)
        return
    source = render_script(manager, name, rules, vacation_script)
    with tempfile.TemporaryDirectory(dir=SCRIPTS) as temp:
        staged = Path(temp) / path.name
        compiled = staged.with_suffix('.svbin')
        staged.write_text(source, encoding='utf-8')
        subprocess.run(['/usr/bin/sievec', str(staged), str(compiled)], check=True, capture_output=True, timeout=15)
        os.chown(staged, 0, manager.options['gid'])
        staged.chmod(0o640)
        previous = Path(temp) / 'previous.sieve'
        if path.exists():
            os.link(path, previous, follow_symlinks=False)
        os.replace(staged, path)
        try:
            compiled.unlink()
            subprocess.run(['/usr/bin/sievec', str(path), str(compiled)], check=True, capture_output=True, timeout=15)
            os.chown(compiled, 0, manager.options['gid'])
            compiled.chmod(0o640)
            os.replace(compiled, binary)
        except (OSError, subprocess.SubprocessError):
            if previous.exists():
                os.replace(previous, path)
            else:
                path.unlink(missing_ok=True)
            raise


def apply(manager, op, data, journal, vacation_script):
    name = manager.r.email(data['name'])
    owner = manager.owner(op['hosting_account_id'])
    meta, row = manager.trusted('mailbox', name, owner)
    if manager.revision(row) != data['revision']:
        raise ValueError('Mailbox changed since review. Refresh and retry.')
    if type(data['enabled']) is not bool:
        raise ValueError('Invalid delivery rule state.')
    keep_copy = data.get('keep_copy', True)
    if type(keep_copy) is not bool:
        raise ValueError('Invalid keep-copy setting.')
    if data['enabled']:
        parent, _ = manager.trusted('domain', meta['domain'], owner)
        if not row['enabled'] or not parent['actual_enabled']:
            raise ValueError('Enable local delivery for this mailbox first.')
    manager.a.trusted_chain(SCRIPTS)
    if not stat.S_ISDIR(SCRIPTS.stat().st_mode):
        raise ValueError('The mailbox delivery script directory requires review.')
    previous = read_rules(manager, name)
    rules = previous.copy()
    forwarding = op['action'] == 'mailbox_auto_forward'
    key = 'forward' if forwarding else 'vacation'
    if data['enabled']:
        if forwarding:
            destinations = data['destinations'] if 'destinations' in data else [data['destination']]
            rules[key] = validate_destinations(manager, name, destinations)
        else:
            rules[key] = {field: data[field] for field in ('subject', 'message', 'start', 'end')}
    else:
        rules.pop(key, None)
    if forwarding:
        if data['enabled']:
            rules['keep_copy'] = keep_copy
        else:
            rules.pop('keep_copy', None)
    manager.a.create_file(journal / 'delivery-rules-before.json', json.dumps(previous), 0o600)
    manager.stage(op, 'apply', 'Updating mailbox delivery rules.')
    if rules != previous:
        publish_rules(manager, name, rules, vacation_script)
    manager.a.sql(
        "UPDATE mail_resources SET details=JSON_SET(COALESCE(details,JSON_OBJECT()),"
        "'$.auto_forward',JSON_EXTRACT(" + manager.quote(json.dumps(rules.get('forward'))) + ",'$'),"
        "'$.auto_forward_keep_copy',JSON_EXTRACT(" + manager.quote(json.dumps(rules.get('keep_copy', True))) + ",'$'),"
        "'$.autoresponder',JSON_EXTRACT(" + manager.quote(json.dumps(rules.get('vacation'))) + ",'$')),"
        "updated_at=UTC_TIMESTAMP() WHERE kind='mailbox' AND " + manager.condition('name', name)
    )
    manager.stage(op, 'complete', 'Mailbox forwarding saved.' if forwarding else 'Mailbox autoresponder saved.', 'completed')


def patch_worker(source):
    """Wire the shared Sieve helper into the installed mail worker."""
    helper = "load('asdig_mail_auto_forward',ROOT/'mail_auto_forward.py')"
    payload_fields = "  fields['mailbox_auto_forward']={'name','revision','enabled','destination'}\n"
    snapshot_details = "     details.update(autoresponder=rules.get('vacation'),auto_forward=rules.get('forward'))"
    keep_copy_fields = (
        "  if action=='mailbox_auto_forward' and isinstance(data,dict) and 'keep_copy' in data:\n"
        "   fields['mailbox_auto_forward'].add('keep_copy')\n"
    )
    if helper not in source:
        replacements = {
            "  fields['mailbox_autoresponder']=": (
                payload_fields +
                "  fields['mailbox_autoresponder']="
            ),
            "    if kind=='mailbox' and managed:details['autoresponder']=self.read_vacation(name)": (
                "    if kind=='mailbox' and managed:\n"
                f"     rules={helper}.read_rules(self,name)\n"
                + snapshot_details
            ),
            "  if action=='mailbox_autoresponder':self.apply_vacation(op,data,journal);return": (
                "  if action in ('mailbox_autoresponder','mailbox_auto_forward'):\n"
                f"   {helper}.apply(self,op,data,journal,vacation_script);return"
            ),
            "('rdns_check','mailbox_autoresponder','mailbox_explore')": (
                "('rdns_check','mailbox_autoresponder','mailbox_auto_forward','mailbox_explore')"
            ),
            "     self.remove_vacation(name)": "     self.remove_delivery_rules(name)",
            "self.quarantine(home,journal);del self.registry['mailboxes'][name]": (
                "self.quarantine(home,journal);self.remove_delivery_rules(name);del self.registry['mailboxes'][name]"
            ),
        }
        start = source.index(' def read_vacation(self,name):')
        end = source.index(' def restore_settings(self,journal):', start)
        source = source[:start] + (
            " def remove_delivery_rules(self,name):\n"
            f"  module={helper}\n"
            "  if module.read_rules(self,name):module.publish_rules(self,name,{},vacation_script)\n"
        ) + source[end:]
        for previous, updated in replacements.items():
            if source.count(previous) != 1:
                raise ValueError('Installed mail worker differs from the expected delivery code.')
            source = source.replace(previous, updated, 1)

    multiple_fields = (
        "  if action=='mailbox_auto_forward' and isinstance(data,dict) and 'destinations' in data:\n"
        "   fields['mailbox_auto_forward'].remove('destination')\n"
        "   fields['mailbox_auto_forward'].add('destinations')\n"
    )
    fields_anchor = payload_fields
    if keep_copy_fields in source:
        fields_anchor += keep_copy_fields
    replacements = {
        fields_anchor: payload_fields + keep_copy_fields + multiple_fields,
        snapshot_details: snapshot_details[:-1] + ",auto_forward_keep_copy=rules.get('keep_copy',True))",
    }
    for previous, updated in replacements.items():
        if updated in source and previous != updated:
            continue
        if source.count(previous) != 1:
            raise ValueError('Installed mail worker differs from the expected delivery code.')
        source = source.replace(previous, updated, 1)
    config_payload = "  fields['configuration_update']={'revision','confirmation','message_size_mb','imap_connection_limit'}\n"
    configuration_report = "  report[service]=values\n return report\n"
    expected_limits = "   expected={'postfix':{'message_size_limit':str(size*1048576)},'dovecot':{'mail_max_userip_connections':str(connections)}}\n"
    unchanged_settings = "  if not changes:\n   self.stage(op,'complete','Mail settings already match the requested values.','completed');return"
    settings_changes = {
        config_payload: config_payload + (
            "  if action=='configuration_update' and isinstance(data,dict) and 'forward_recipient_limit' in data:\n"
            "   fields['configuration_update'].add('forward_recipient_limit')\n"
        ),
        configuration_report: configuration_report.replace(
            " return report\n",
            " if report.get('dovecot'):\n"
            f"  report['dovecot']['sieve_max_redirects']=str({helper}.dovecot_redirect_limit(command))\n"
            " return report\n",
        ),
        expected_limits: expected_limits + (
            "   if 'forward_recipient_limit' in data:\n"
            "    limit=data['forward_recipient_limit']\n"
            f"    proposed[dovecot]={helper}.configure_redirect_limit(self,proposed[dovecot],limit)\n"
            "    expected['dovecot']['sieve_max_redirects']=str(limit)\n"
        ),
        unchanged_settings: unchanged_settings.replace(
            "  if not changes:\n",
            "  if not changes:\n"
            "   if 'forward_recipient_limit' in data:\n"
            f"    if {helper}.dovecot_redirect_limit(run)!=data['forward_recipient_limit']:\n"
            "     raise ValueError('The effective Dovecot forwarding limit differs from the reviewed value.')\n",
        ),
    }
    for previous, updated in settings_changes.items():
        if updated in source:
            continue
        if source.count(previous) != 1:
            raise ValueError('Installed mail worker differs from the expected configuration code.')
        source = source.replace(previous, updated, 1)
    return source
