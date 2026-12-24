"""Trial network settings on an active NetworkManager profile before saving them."""
import ipaddress
import json
import os
from pathlib import Path
import re
import secrets
import shlex
import subprocess
import tempfile
import time

NM = '/usr/bin/nmcli'
BUS = '/usr/bin/busctl'
NAME = 'org.freedesktop.NetworkManager'
OBJECT = '/org/freedesktop/NetworkManager'
STATE = Path('/run/asdig-network-trial.json')
TIMEOUT = 180
UUID = re.compile(r'[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}')
DEVICE = re.compile(r'[a-zA-Z0-9_.-]{1,15}')
CHECKPOINT = re.compile(OBJECT + r'/Checkpoint/[0-9]+')


def call(run, method, signature, *args):
    return run(BUS, '--system', 'call', NAME, OBJECT, NAME, method, signature, *args).decode().strip()


def checkpoint_identity(run, path):
    result = run(BUS, '--system', 'get-property', NAME, path, NAME + '.Checkpoint', 'Created').decode().strip()
    if not re.fullmatch(r'x -?[0-9]+', result):
        raise ValueError('NetworkManager returned an invalid checkpoint.')
    return result


def profiles(run):
    output = run(NM, '-t', '--escape', 'no', '-f', 'UUID,TYPE,DEVICE', 'connection', 'show', '--active')
    result = []
    for line in output.decode().splitlines():
        fields = line.split(':')
        if len(fields) != 3:
            continue
        uuid, kind, device = fields
        if UUID.fullmatch(uuid) and DEVICE.fullmatch(device) and not device.startswith('-') and kind in {'802-3-ethernet', 'ethernet'}:
            result.append({'uuid': uuid, 'device': device})
    return result


def profile_fields(run, uuid):
    fields = ('ipv4.method', 'ipv4.addresses', 'ipv4.gateway', 'ipv4.dns', 'ipv4.ignore-auto-dns',
              'ipv6.dns', 'ipv6.ignore-auto-dns')
    values = run(NM, '-t', '--escape', 'no', '-f', ','.join(fields), 'connection', 'show', 'uuid', uuid)
    result = dict(line.split(':', 1) for line in values.decode().splitlines() if ':' in line)
    if not all(key in result for key in fields):
        raise ValueError('NetworkManager did not return the requested profile settings.')
    return result


def pending(run):
    try:
        state = json.loads(STATE.read_text())
    except FileNotFoundError:
        return None
    if state['expires'] <= time.monotonic():
        STATE.unlink(missing_ok=True)
        return None
    # Verify the checkpoint identity, including across NetworkManager restarts.
    identity = checkpoint_identity(run, state['checkpoint'])
    if identity != state['identity']:
        STATE.unlink(missing_ok=True)
        return None
    return state


def record(state):
    descriptor, temporary = tempfile.mkstemp(prefix='.asdig-network-', dir=STATE.parent)
    try:
        with os.fdopen(descriptor, 'w') as stream:
            json.dump(state, stream)
        os.replace(temporary, STATE)
    finally:
        Path(temporary).unlink(missing_ok=True)


def settings(request, previous):
    result = {}
    for version in (4, 6):
        key = f'ipv{version}'
        dns = request.get(f'dns{version}') or ''
        mode = request.get(f'dns_mode{version}', 'keep')
        if mode not in {'keep', 'automatic', 'override'}:
            raise ValueError('Choose a valid DNS mode.')
        if mode == 'keep':
            continue
        if not isinstance(dns, str) or len(dns) > 200:
            raise ValueError('Enter valid DNS addresses.')
        addresses = [ipaddress.ip_address(item) for item in dns.replace(',', ' ').split()]
        if len(addresses) > 4 or any(item.version != version or item.is_unspecified or item.is_multicast
                                     or '%' in str(item) for item in addresses):
            raise ValueError(f'Enter up to four usable IPv{version} DNS addresses.')
        if mode == 'override' and not addresses:
            raise ValueError(f'Enter an IPv{version} DNS address for the override.')
        result[key + '.dns'] = ','.join(map(str, addresses)) if mode == 'override' else ''
        result[key + '.ignore-auto-dns'] = 'yes' if mode == 'override' else 'no'

    address = request.get('address4') or ''
    gateway = request.get('gateway4') or ''
    if address or gateway:
        if previous['ipv4.method'] != 'manual' or len(previous['ipv4.addresses'].split(',')) != 1:
            raise ValueError('Address edits require an existing static IPv4 profile with one address.')
        if '/' not in address:
            raise ValueError('Enter the replacement IPv4 address with its prefix length.')
        host = ipaddress.IPv4Interface(address)
        if host.ip.is_unspecified or host.ip.is_multicast or host.ip.is_loopback:
            raise ValueError('Enter a usable static IPv4 address.')
        router = ipaddress.IPv4Address(gateway) if gateway else None
        if router and (router not in host.network or router == host.ip or router.is_multicast):
            raise ValueError('The IPv4 gateway must be a different address on the selected subnet.')
        result.update({'ipv4.addresses': str(host), 'ipv4.gateway': str(router) if router else ''})
    return result


def arguments(values):
    return [item for pair in values.items() for item in pair]


def view(run):
    try:
        return {'profiles': profiles(run), 'trial': public_trial(pending(run))}
    except (OSError, ValueError, subprocess.SubprocessError):
        return {'profiles': [], 'trial': None}


def public_trial(state):
    if not state:
        return None
    return {'device': state['device'], 'token': state['token'], 'ready': state['ready'],
            'seconds': max(0, int(state['expires'] - time.monotonic()))}


def rollback(run, state):
    response = shlex.split(call(run, 'CheckpointRollback', 'o', state['checkpoint']))
    if response[:2] != ['a{su}', '1'] or response[2:] != [state['object'], '0']:
        raise ValueError('NetworkManager did not confirm the rollback. Check the interface from the server console.')
    STATE.unlink(missing_ok=True)


def change(run, request):
    operation = request['operation']
    current = pending(run)
    if operation in {'network-confirm', 'network-rollback'}:
        if not current or request.get('trial_token') != current['token']:
            raise ValueError('That network trial is no longer active. Reload this page.')
        if operation == 'network-rollback':
            rollback(run, current)
            return 'NetworkManager restored the previous connection.'
        if not current['ready'] or current['expires'] - time.monotonic() < 30:
            raise ValueError('Too little time remains to save the trial. Let it roll back and try again.')
        if {'uuid': current['uuid'], 'device': current['device']} not in profiles(run):
            raise ValueError('The active network profile changed during the trial.')
        if profile_fields(run, current['uuid']) != current['original']:
            raise ValueError('The saved network profile changed during the trial.')
        try:
            run(NM, '--wait', '5', 'connection', 'modify', 'uuid', current['uuid'], *arguments(current['changes']))
            call(run, 'CheckpointDestroy', 'o', current['checkpoint'])
        except (OSError, ValueError, subprocess.SubprocessError):
            rollback(run, current)
            raise
        STATE.unlink(missing_ok=True)
        return 'Network settings saved to the connection profile.'

    if operation != 'network-trial':
        raise ValueError('Unknown network operation.')
    if current:
        raise ValueError('Finish the active network trial first.')
    profile = next((item for item in profiles(run) if item['uuid'] == request.get('profile')), None)
    if profile is None:
        raise ValueError('Choose an active Ethernet profile.')
    original = profile_fields(run, profile['uuid'])
    changes = settings(request, original)
    if not changes:
        raise ValueError('Choose at least one network setting to change.')
    target = shlex.split(call(run, 'GetDeviceByIpIface', 's', profile['device']))
    if len(target) != 2 or target[0] != 'o' or not re.fullmatch(OBJECT + r'/Devices/[0-9]+', target[1]):
        raise ValueError('NetworkManager did not identify the selected device.')
    expires = time.monotonic() + TIMEOUT
    checkpoint = shlex.split(call(run, 'CheckpointCreate', 'aouu', '1', target[1], str(TIMEOUT), '0'))
    if len(checkpoint) != 2 or checkpoint[0] != 'o' or not CHECKPOINT.fullmatch(checkpoint[1]):
        raise ValueError('NetworkManager did not return a rollback checkpoint.')
    state = {**profile, 'object': target[1], 'checkpoint': checkpoint[1],
             'identity': checkpoint_identity(run, checkpoint[1]), 'expires': expires,
             'token': secrets.token_hex(16), 'changes': changes, 'original': original, 'ready': False}
    record(state)
    try:
        run(NM, '--wait', '5', 'device', 'modify', profile['device'], *arguments(changes))
    except (OSError, ValueError, subprocess.SubprocessError):
        rollback(run, state)
        raise
    record({**state, 'ready': True})
    return 'Network trial started. Confirm it within three minutes to save it.'
