"""Manage exact firewalld allow rules, with timed runtime trials."""
import ipaddress
import json
import os
from pathlib import Path
import re
import secrets
import subprocess
import tempfile
import time

import agent

FIREWALL = '/usr/bin/firewall-cmd'
STATE = Path('/var/lib/asdesk-agent/security-firewall.json')
SECONDS = 180
ZONE = re.compile(r'[a-zA-Z0-9][a-zA-Z0-9_-]{0,31}')


def run(execute, *args, permanent=False, codes=(0,)):
    return execute(FIREWALL, *(['--permanent'] if permanent else []), *args, codes=codes)


def active_zones(execute):
    result = run(execute, '--get-active-zones')
    return [line for line in result.splitlines() if ZONE.fullmatch(line)]


def load():
    agent.trusted_chain(STATE.parent)
    try:
        agent.root_owned(STATE, True)
        return json.loads(STATE.read_text())
    except FileNotFoundError:
        return {}


def save(state):
    fd, temporary = tempfile.mkstemp(prefix='.asdig-firewall-', dir=STATE.parent)
    try:
        with os.fdopen(fd, 'w') as stream:
            json.dump(state, stream)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(temporary, STATE)
    finally:
        Path(temporary).unlink(missing_ok=True)


def rule_for(request):
    port = request.get('port')
    protocol = request.get('protocol')
    if type(port) is not int or not 1 <= port <= 65535 or protocol not in {'tcp', 'udp'}:
        raise ValueError('Choose a port from 1 to 65535 and TCP or UDP.')
    source = request.get('source') or ''
    if source:
        if not isinstance(source, str) or len(source) > 64 or '%' in source:
            raise ValueError('Enter a valid source address or CIDR.')
        network = ipaddress.ip_network(source, strict=True)
        if network.prefixlen == 0:
            raise ValueError('Use Firewall Rules for a port open to all sources.')
        family = 'ipv4' if network.version == 4 else 'ipv6'
        prefix = f' family="{family}" source address="{network}"'
    else:
        prefix = ''
    return f'rule{prefix} port port="{port}" protocol="{protocol}" accept'


def query(execute, item, permanent=False):
    output = run(execute, '--zone=' + item['zone'], '--query-rich-rule=' + item['rule'], permanent=permanent, codes=(0, 1))
    if output not in {'yes', 'no'}:
        raise ValueError('Firewalld could not confirm the rule state.')
    return output == 'yes'


def mutate(execute, item, operation, permanent=False, timeout=False):
    options = ['--timeout=' + str(SECONDS)] if timeout else []
    run(execute, '--zone=' + item['zone'], f'--{operation}-rich-rule=' + item['rule'], *options, permanent=permanent)


def csf_rules_loaded(execute):
    """Recognize CSF's rules even after its loader service has exited."""
    try:
        rules = execute('/usr/sbin/iptables', '-S').splitlines()
    except (OSError, ValueError, subprocess.SubprocessError):
        return False
    chains = {'-N ALLOWIN', '-N DENYIN', '-N LOCALINPUT', '-N LOCALOUTPUT'}
    return (chains.issubset(rules)
            and any(rule.startswith('-A INPUT ') and rule.endswith(' -j LOCALINPUT') for rule in rules)
            and any(rule.startswith('-A OUTPUT ') and rule.endswith(' -j LOCALOUTPUT') for rule in rules))


def backend(execute):
    import security_csf

    csf_active = security_csf.CSF.is_file() and (
        security_csf.firewall_state(execute, 'csf.service') == 'active' or csf_rules_loaded(execute)
    )
    firewalld_active = security_csf.firewall_state(execute, 'firewalld.service') == 'active'
    if csf_active and firewalld_active:
        raise ValueError('CSF and firewalld are both active. Resolve the firewall conflict from the server console.')
    if csf_active:
        return 'csf'
    if firewalld_active:
        return 'firewalld'
    raise ValueError('No active supported firewall was detected. Check CSF or firewalld on the server.')


def view(execute, scoped):
    if backend(execute) == 'csf':
        import security_csf

        return {'backend': 'csf', 'zones': [], 'rules': [],
                'output': execute(str(security_csf.trusted_file(security_csf.CSF.resolve(strict=True))), '-l', timeout=15)[-32000:]}
    zones = active_zones(execute)
    listing = run(execute, '--list-all-zones')
    saved = [{'id': key, **item} for key, item in load().items()
             if bool(item['scoped']) == scoped and (item['saved'] or item.get('saving') or item['expires'] > time.time())]
    return {'zones': zones, 'output': listing[-32000:], 'rules': saved}


def change(execute, request, scoped):
    if backend(execute) == 'csf':
        raise ValueError('CSF manages this server. Use CSF Firewall to change ports and IP access rules.')
    state = load()
    action = request['operation']
    if action == 'firewall-trial':
        zone = request.get('zone')
        if zone not in active_zones(execute):
            raise ValueError('Choose an active firewall zone.')
        if scoped != bool(request.get('source')):
            raise ValueError('A source address is required only for Access Rules.')
        rule = rule_for(request)
        item = {'zone': zone, 'rule': rule, 'port': request['port'], 'protocol': request['protocol'],
                'scoped': scoped, 'saved': False, 'expires': int(time.time()) + SECONDS}
        if query(execute, item) or query(execute, item, True):
            raise ValueError('That rule already exists in firewalld.')
        state = {key: value for key, value in state.items() if value['saved'] or value.get('saving') or value['expires'] > time.time()}
        state[secrets.token_hex(16)] = item
        save(state)
        mutate(execute, item, 'add', timeout=True)
        return 'Allow rule enabled for three minutes. Save it to keep it.'
    key = request.get('rule_id')
    item = state.get(key)
    if not item or bool(item['scoped']) != scoped:
        raise ValueError('That Security Center rule was not found.')
    if action == 'firewall-save':
        if item['saved']:
            return 'The rule is already saved.'
        permanent = query(execute, item, True)
        if permanent and not item.get('saving'):
            raise ValueError('The rule already exists in the permanent configuration.')
        if not permanent and (item['expires'] <= time.time() + 10 or not query(execute, item)):
            raise ValueError('The trial is ending or has expired. Start it again before saving.')
        item['saving'] = True
        save(state)
        try:
            if not permanent:
                mutate(execute, item, 'add', permanent=True)
            if query(execute, item):
                mutate(execute, item, 'remove')
            mutate(execute, item, 'add')
            item['saved'] = True
            item.pop('saving', None)
            save(state)
        except Exception:
            if query(execute, item, True):
                mutate(execute, item, 'remove', permanent=True)
            if query(execute, item):
                mutate(execute, item, 'remove')
            raise
        return 'Allow rule saved to runtime and permanent configuration.'
    if action != 'firewall-remove':
        raise ValueError('Unknown firewall operation.')
    if (item['saved'] or item.get('saving')) and item['protocol'] == 'tcp':
        config = execute('/usr/sbin/sshd', '-T')
        ports = {int(match) for match in re.findall(r'^port ([0-9]+)$', config, re.M | re.I)}
        if not ports or item['port'] in ports | {22, 443, 2087, 2248}:
            raise ValueError('Remove this management-port rule from the server console.')
    permanent = (item['saved'] or item.get('saving')) and query(execute, item, True)
    if permanent:
        mutate(execute, item, 'remove', permanent=True)
    try:
        if query(execute, item):
            mutate(execute, item, 'remove')
    except Exception:
        if permanent:
            mutate(execute, item, 'add', permanent=True)
        raise
    del state[key]
    save(state)
    return 'Security Center allow rule removed.'
