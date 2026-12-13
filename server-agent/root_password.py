"""Verify and rotate the local Linux root password through the ASDIG broker."""
from contextlib import contextmanager
import ctypes
import fcntl
import hmac
import json
import os
from pathlib import Path
import pwd
import re
import stat
import subprocess
import time

LOCK = Path('/run/asdig-root-password.lock')
SHADOW = Path('/etc/shadow')
HASH = re.compile(r'\$6\$rounds=100000\$[A-Za-z0-9./]{16}\$[A-Za-z0-9./]{86}')
ENV = {'PATH': '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG': 'C.UTF-8'}
LIMIT = 5
WINDOW = 300


def load_crypt():
    for name in ('libcrypt.so.2', 'libcrypt.so.1'):
        try:
            library = ctypes.CDLL(name)
            crypt = library.crypt
            crypt.argtypes = (ctypes.c_char_p, ctypes.c_char_p)
            crypt.restype = ctypes.c_char_p
            return crypt
        except (AttributeError, OSError):
            continue
    raise ValueError('Linux password verification is unavailable.')


@contextmanager
def attempts():
    with os.fdopen(os.open(LOCK, os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW | os.O_NONBLOCK, 0o600), 'r+') as handle:
        info = os.fstat(handle.fileno())
        if not stat.S_ISREG(info.st_mode) or info.st_uid != os.geteuid() or info.st_mode & 0o077:
            raise ValueError('Root password attempt tracking is unavailable.')
        fcntl.flock(handle, fcntl.LOCK_EX | fcntl.LOCK_NB)
        now = int(time.monotonic())
        try:
            raw = handle.read(512)
            history = json.loads(raw) if raw else []
            if not isinstance(history, list) or len(history) > LIMIT or any(type(item) is not int for item in history):
                raise ValueError
            recent = [item for item in history if 0 <= now - item < WINDOW]
        except ValueError:
            raise ValueError('Root password attempt tracking is unavailable.') from None

        def save(items):
            handle.seek(0)
            handle.write(json.dumps(items))
            handle.truncate()
            handle.flush()
            os.fsync(handle.fileno())

        if len(recent) >= LIMIT:
            raise ValueError('Too many root password attempts. Try again in five minutes.')
        save(recent + [now])
        yield
        save([])


def root_hash():
    if pwd.getpwnam('root').pw_uid != 0:
        raise ValueError('The root account has no usable password to rotate.')
    with os.fdopen(os.open(SHADOW, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), 'r') as handle:
        info = os.fstat(handle.fileno())
        if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o027:
            raise ValueError('Root password storage requires administrator review.')
        for line in handle:
            if line.startswith('root:'):
                value = line.split(':', 2)[1]
                if value.startswith('$'):
                    return value
                break
    raise ValueError('The root account has no usable password to rotate.')


def verify(current, expected):
    actual = load_crypt()(current.encode(), expected.encode())
    return actual is not None and hmac.compare_digest(actual, expected.encode())


def replace_password(value, previous):
    if not hmac.compare_digest(root_hash(), previous):
        raise ValueError('The root password changed during verification.')
    try:
        result = subprocess.run(['/usr/sbin/chpasswd', '--encrypted'], input='root:' + value + '\n',
                                text=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                                timeout=15, env=ENV)
    except (OSError, subprocess.TimeoutExpired):
        raise ValueError('Root password change could not be confirmed.') from None
    if result.returncode != 0 or not hmac.compare_digest(root_hash(), value):
        raise ValueError('Root password change could not be confirmed.')


def dispatch(request):
    if (not isinstance(request, dict) or set(request) != {'action', 'current_password', 'hash'}
            or request['action'] != 'root_password'
            or not isinstance(request['current_password'], str) or not 1 <= len(request['current_password'].encode()) <= 512
            or '\0' in request['current_password']
            or not isinstance(request['hash'], str) or not HASH.fullmatch(request['hash'])):
        raise ValueError('Invalid root password request.')

    with attempts():
        current = request['current_password']
        previous = root_hash()
        if not verify(current, previous):
            raise ValueError('The current Linux root password is incorrect.')
        if verify(current, request['hash']):
            raise ValueError('Choose a different root password.')
        replace_password(request['hash'], previous)
    return {'changed': True}
