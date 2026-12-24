"""Verify and apply ext4 and XFS user disk limits for managed ASDIG accounts."""
import argparse
import ctypes
import datetime
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import pwd
import re
import secrets
import stat
import sys

ROOT = Path('/usr/local/libexec/asdesk-agent')
TOOL = '/usr/sbin/xfs_quota'


Q_GETQUOTA = 0x800007
Q_SETQUOTA = 0x800008
Q_XGETQSTATV = (ord('X') << 8) | 8
USER_ACCOUNTING_AND_ENFORCEMENT = 0b11
QIF_BLIMITS = 1
QIF_SPACE = 2


class QuotaBlocks(ctypes.Structure):
    _fields_ = [(name, ctypes.c_uint64) for name in (
        'hard', 'soft', 'bytes_used', 'inode_hard', 'inode_soft', 'inodes', 'block_time', 'inode_time'
    )] + [('valid', ctypes.c_uint32)]


class QuotaFileState(ctypes.Structure):
    _fields_ = [('inode', ctypes.c_uint64), ('blocks', ctypes.c_uint64),
                ('extents', ctypes.c_uint32), ('padding', ctypes.c_uint32)]


class QuotaState(ctypes.Structure):
    _fields_ = [('version', ctypes.c_int8), ('pad1', ctypes.c_uint8), ('flags', ctypes.c_uint16),
                ('cached', ctypes.c_uint32), ('files', QuotaFileState * 3),
                ('timers', ctypes.c_int32 * 3), ('warnings', ctypes.c_uint16 * 3),
                ('pad3', ctypes.c_uint16), ('pad4', ctypes.c_uint32), ('padding', ctypes.c_uint64 * 7)]


def ext4_call(action, device, uid, value):
    if not stat.S_ISBLK(os.stat(device).st_mode):
        raise ValueError('The ext4 quota source is not an accessible block device.')
    call = ctypes.CDLL(None, use_errno=True).quotactl
    call.argtypes = (ctypes.c_int, ctypes.c_char_p, ctypes.c_int, ctypes.c_void_p)
    call.restype = ctypes.c_int
    # QCMD(action, USRQUOTA), where USRQUOTA is 0.
    if call(ctypes.c_int(action << 8), os.fsencode(device), uid, ctypes.byref(value)) != 0:
        reason = ctypes.get_errno()
        raise OSError(reason, os.strerror(reason), device)
    return value


def ext4_is_enforcing(device):
    state = ext4_call(Q_XGETQSTATV, device, 0, QuotaState(version=1))
    return state.version == 1 and state.flags & USER_ACCOUNTING_AND_ENFORCEMENT == USER_ACCOUNTING_AND_ENFORCEMENT


def provisioning_marker(agent):
    return agent.STATE / 'disk-quota-provisioning.json'


def module(agent, filename):
    path = ROOT / filename
    agent.trusted_chain(path)
    spec = importlib.util.spec_from_file_location('asdig_quota_' + path.stem, path)
    loaded = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(loaded)
    return loaded


def state_is_enforcing(output):
    return (len(re.findall(r'^User quota state on ', output, re.M)) == 1
            and re.search(r'^\s*Accounting:\s+ON\s*$', output, re.M) is not None
            and re.search(r'^\s*Enforcement:\s+ON\s*$', output, re.M) is not None)


def report_values(output, uid):
    matches = re.findall(r'^\s*#?' + str(uid) + r'\s+(\d+)\s+(\d+)\s+(\d+)(?:\s|$)', output, re.M)
    if len(matches) != 1:
        raise ValueError('XFS did not return an unambiguous quota record for this UID.')
    used, soft, hard = map(int, matches[0])
    return {'used_kib': used, 'soft_kib': soft, 'hard_kib': hard}


def command(agent, mount, operation):
    return agent.run([TOOL, '-x', '-c', operation, mount], timeout=15)


def target(agent):
    raw = agent.sql("SELECT JSON_OBJECT('id',id,'mount',mount_point,'device',device,'filesystem',filesystem) FROM disk_quota_revisions ORDER BY id DESC LIMIT 1")
    if not raw:
        return None
    saved = json.loads(raw)
    if saved['filesystem'] not in ('ext4', 'xfs'):
        raise ValueError('Save an ext4 or XFS quota target in ASDIG.')
    mount = saved['mount']
    if not re.fullmatch(r'/(?:[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*)?', mount) or any(part in ('.', '..') for part in mount.split('/')):
        raise ValueError('Unsupported quota mount path.')
    rows = module(agent, 'disk_usage.py').mounts(Path('/proc/self/mountinfo').read_text())
    matches = [row for row in rows if row['mount_point'] == mount]
    if len(matches) != 1 or matches[0]['device'] != saved['device'] or matches[0]['filesystem'] != saved['filesystem'] or matches[0]['read_only']:
        raise ValueError('The saved target does not match the active writable mount.')
    if any(path.is_symlink() for path in (Path(mount), *Path(mount).parents)):
        raise ValueError('The selected quota mount has a symlink in its path.')
    if saved['filesystem'] == 'ext4':
        device = saved['device']
        if not device.startswith('/dev/') or os.stat(device).st_rdev != os.stat(mount).st_dev:
            raise ValueError('The saved ext4 device does not match the active mount.')
        try:
            enabled = ext4_is_enforcing(device)
        except OSError as error:
            raise ValueError('Could not verify ext4 user quotas on the selected mount: '+str(error)) from None
        if not enabled:
            raise ValueError('ext4 user quota accounting and enforcement must both be ON on the selected mount.')
    else:
        if not Path(TOOL).is_file():
            raise ValueError('xfs_quota is missing. Install the host XFS administration tools.')
        if not state_is_enforcing(command(agent, mount, 'state -u')):
            raise ValueError('XFS user quota accounting and enforcement must both be ON on the selected mount.')
    return saved, rows


def account_plan(agent, spec, user):
    if user.pw_uid < 1000 or user.pw_name != spec.username or user.pw_dir != str(spec.home) or pwd.getpwuid(user.pw_uid).pw_name != spec.username:
        raise ValueError('The Linux UID and home do not match the managed account.')
    raw = agent.sql("SELECT JSON_EXTRACT(package_snapshot,'$.disk_space_mb') FROM hosting_accounts WHERE id=" + str(spec.account_id))
    if raw in ('', 'NULL', 'null', '0'):
        return None
    allowance = json.loads(raw)
    if type(allowance) is not int or not 1 <= allowance <= 2147483647:
        raise ValueError('The account package disk allowance is invalid.')
    selected = target(agent)
    if selected is None:
        return None
    saved, rows = selected
    for path in {spec.home, spec.scope, Path(spec.document_root)}:
        if any(part.is_symlink() for part in (path, *path.parents)) or not path.is_dir() or path.stat().st_uid != user.pw_uid:
            raise ValueError('An account storage path is missing, symlinked, or owned by a different UID.')
        candidates = [row for row in rows if path == Path(row['mount_point']) or Path(row['mount_point']) in path.parents]
        longest = max((len(row['mount_point']) for row in candidates), default=0)
        effective = [row for row in candidates if len(row['mount_point']) == longest]
        if len(effective) != 1 or effective[0]['mount_point'] != saved['mount']:
            raise ValueError('The account home and website must use the selected quota mount.')
    uid = user.pw_uid
    before = read_quota(agent, saved, uid)
    plan = {'account_id': spec.account_id, 'username': spec.username, 'uid': uid, 'target': saved,
            'proposed_kib': allowance * 1024, **before}
    stable = {key: value for key, value in plan.items() if key != 'used_kib'}
    plan['review'] = hashlib.sha256(json.dumps(stable, sort_keys=True).encode()).hexdigest()
    plan['eligible'] = before['used_kib'] < plan['proposed_kib'] and before['soft_kib'] <= plan['proposed_kib']
    return plan


def read_quota(agent, selected, uid):
    if selected['filesystem'] == 'ext4':
        blocks = ext4_call(Q_GETQUOTA, selected['device'], uid, QuotaBlocks())
        if blocks.valid & (QIF_BLIMITS | QIF_SPACE) != (QIF_BLIMITS | QIF_SPACE):
            raise ValueError('The kernel did not return valid ext4 block limits and usage.')
        return {'used_kib': (blocks.bytes_used + 1023) // 1024, 'soft_kib': blocks.soft, 'hard_kib': blocks.hard}
    return report_values(command(agent, selected['mount'], f'report -u -b -n -N -L {uid} -U {uid}'), uid)


def set_hard_limit(agent, selected, uid, hard, soft):
    if selected['filesystem'] == 'ext4':
        ext4_call(Q_SETQUOTA, selected['device'], uid, QuotaBlocks(hard=hard, soft=soft, valid=QIF_BLIMITS))
    else:
        command(agent, selected['mount'], f'limit -u bhard={hard}k {uid}')


def apply_plan(agent, plan):
    selected, uid = plan['target'], plan['uid']
    proposed, previous = plan['proposed_kib'], plan['hard_kib']
    if not plan['eligible'] and previous != proposed:
        raise ValueError('Usage has reached the proposed limit, or the existing soft limit is higher.')
    if previous != proposed:
        try:
            set_hard_limit(agent, selected, uid, proposed, plan['soft_kib'])
            if read_quota(agent, selected, uid)['hard_kib'] != proposed:
                raise ValueError('Filesystem hard-limit readback did not match.')
        except Exception:
            try:
                set_hard_limit(agent, selected, uid, previous, plan['soft_kib'])
                if read_quota(agent, selected, uid)['hard_kib'] != previous:
                    raise ValueError('Previous limit did not verify.')
            except Exception as error:
                raise ValueError('Quota change could not be verified and the previous limit could not be restored. Inspect the filesystem before retrying.') from error
            raise ValueError('Quota change could not be verified. The previous limit was restored.') from None
    record = {'mount': selected['mount'], 'filesystem': selected['filesystem'], 'hard_kib': proposed, 'uid': uid,
              'verified_at': datetime.datetime.now(datetime.timezone.utc).isoformat()}
    agent.sql('UPDATE hosting_accounts SET disk_quota_verification='+agent.sql_text(json.dumps(record))+' WHERE id='+str(plan['account_id']))
    return record


def provision(agent, spec, user):
    marker = provisioning_marker(agent)
    if not marker.exists() and not marker.is_symlink():
        return
    agent.root_owned(marker, True)
    plan = account_plan(agent, spec, user)
    if plan is None:
        return
    if json.loads(marker.read_text()) != plan['target']:
        raise ValueError('The saved quota target changed. Recheck it and enable provisioning quotas again.')
    if plan['hard_kib'] not in (0, plan['proposed_kib']):
        raise ValueError('The new account UID already has a different hard limit. Review it before retrying.')
    apply_plan(agent, plan)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    target_arg = parser.add_mutually_exclusive_group(required=True)
    target_arg.add_argument('--check', action='store_true')
    target_arg.add_argument('--account', type=int)
    target_arg.add_argument('--enable-provisioning', action='store_true')
    target_arg.add_argument('--disable-provisioning', action='store_true')
    parser.add_argument('--apply', metavar='REVIEW_HASH')
    args = parser.parse_args()
    if os.geteuid() != 0 or args.apply and args.account is None or args.account is not None and args.account < 1:
        parser.error('Run as root with --check, --enable-provisioning, --disable-provisioning, or a positive --account ID.')
    path = ROOT / 'agent.py'
    for part in (path, *path.parents):
        info = part.lstat()
        if part.is_symlink() or info.st_uid != 0 or info.st_mode & 0o022:
            raise ValueError('Untrusted agent path.')
    loader = importlib.util.spec_from_file_location('asdig_disk_quota_agent', path)
    agent = importlib.util.module_from_spec(loader)
    sys.modules[loader.name] = agent
    loader.loader.exec_module(agent)
    agent.root_owned(agent.DB_CONFIG, True)
    agent.root_owned(agent.CONFIG, True)
    with agent.queue_lock('disk quota review', foreground=True, timeout=60) as acquired:
        if not acquired:
            raise ValueError('Another ASDIG operation is busy. Retry after it finishes.')
        marker = provisioning_marker(agent)
        if args.disable_provisioning:
            if marker.exists() or marker.is_symlink():
                agent.root_owned(marker, True)
                marker.unlink()
            print('Automatic provisioning quotas disabled.')
            return
        if args.check or args.enable_provisioning:
            selected = target(agent)
            if selected is None:
                raise ValueError('Save an ext4 or XFS quota target in ASDIG first.')
            if args.enable_provisioning:
                if marker.exists() or marker.is_symlink():
                    agent.root_owned(marker, True)
                temporary = marker.with_name('.disk-quota-'+secrets.token_hex(8))
                agent.create_file(temporary, json.dumps(selected[0])+'\n', 0o600)
                try:
                    os.replace(temporary, marker)
                finally:
                    temporary.unlink(missing_ok=True)
            if marker.exists() or marker.is_symlink():
                agent.root_owned(marker, True)
            enabled = marker.exists() and json.loads(marker.read_text()) == selected[0]
            print(json.dumps({'enforcement': 'ON', 'automatic_provisioning': enabled, 'target': selected[0]}, indent=2))
            return
        row = agent.fetch(args.account)
        if row['status'] not in ('active', 'ssl_pending', 'suspended'):
            raise ValueError('Existing-account rollout requires a provisioned ASDIG account.')
        spec = agent.validate_spec(row, json.loads(agent.CONFIG.read_text()))
        journal = agent.STATE / (str(spec.account_id)+'.json')
        agent.root_owned(journal, True)
        saved_spec = json.loads(journal.read_text()).get('spec', {})
        if saved_spec.get('username') != spec.username or saved_spec.get('account_id') != spec.account_id:
            raise ValueError('The root-owned provisioning journal does not match the account.')
        plan = account_plan(agent, spec, pwd.getpwnam(spec.username))
        if plan is None:
            raise ValueError('A saved quota target and a positive package allowance are required.')
        if args.apply:
            if args.apply != plan['review']:
                raise ValueError('The reviewed quota inputs changed. Generate a fresh preview.')
            print(json.dumps(apply_plan(agent, plan), indent=2))
        else:
            print(json.dumps(plan, indent=2))


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        raise SystemExit('STOP: '+str(error)) from None
