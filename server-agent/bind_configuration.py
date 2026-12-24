"""Review and apply bounded edits to the main BIND configuration."""
import base64
import difflib
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import tempfile

TARGET = Path('/etc/named.conf')
LIMIT = 65536
TOKEN = re.compile(r'\s+|//[^\n]*|\#[^\n]*|/\*[\s\S]*?\*/|"(?:[^"\\]|\\[\s\S])*"|[{};]|[^\s"{};#]+')
TUNABLES = {
    'max-cache-ttl': (0, 604800),
    'max-ncache-ttl': (0, 604800),
    'min-cache-ttl': (0, 90),
    'min-ncache-ttl': (0, 90),
    'recursive-clients': (100, 10000),
    'tcp-clients': (10, 10000),
}


def digest(raw):
    return hashlib.sha256(raw).hexdigest()


def tokens(text):
    result = []
    position = 0
    while position < len(text):
        match = TOKEN.match(text, position)
        if not match:
            raise ValueError('Unsupported BIND configuration syntax.')
        token = match[0]
        position = match.end()
        if token.isspace() or token.startswith(('#', '//')) or (token.startswith('/*') and token.endswith('*/')):
            continue
        # Refuse ambiguous comment boundaries or bare escaped tokens.
        if not token.startswith('"') and any(part in token for part in ('\\', '//', '/*', '*/')):
            raise ValueError('Unsupported BIND configuration syntax.')
        result.append(token)
    return result


def validate_edit(old, new):
    previous, proposed = tokens(old), tokens(new)
    if len(previous) != len(proposed):
        raise ValueError('Only comments, formatting and supported existing numeric settings can change.')
    depth = 0
    options_depth = None
    for index, (before, after) in enumerate(zip(previous, proposed)):
        if before != after:
            key = previous[index - 1].lower() if index else ''
            bounds = TUNABLES.get(key)
            if (depth != options_depth or options_depth is None or not bounds
                    or index < 2 or previous[index - 2] not in ('{', ';')
                    or previous[index + 1:index + 2] != [';']
                    or not re.fullmatch(r'[0-9]{1,9}', before)
                    or not re.fullmatch(r'[0-9]{1,9}', after)
                    or not bounds[0] <= int(after) <= bounds[1]):
                raise ValueError('Protected BIND directives must remain unchanged. Review the supported numeric settings.')
        if before == '{':
            if depth == 0 and index and previous[index - 1].lower() == 'options':
                options_depth = 1
            depth += 1
        elif before == '}':
            if depth == options_depth:
                options_depth = None
            depth -= 1


def read_file(worker):
    worker.a.trusted_chain(TARGET)
    with os.fdopen(os.open(TARGET, os.O_RDONLY | os.O_NOFOLLOW), 'rb') as handle:
        info = os.fstat(handle.fileno())
        if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022 or info.st_nlink != 1:
            raise ValueError('BIND configuration ownership or permissions are unsupported.')
        raw = handle.read(LIMIT + 1)
    if len(raw) > LIMIT or b'\0' in raw:
        raise ValueError('BIND configuration exceeds the editor limit or contains invalid bytes.')
    text = raw.decode('utf-8')
    if any(token.lower() == 'secret' for token in tokens(text)):
        raise ValueError('This configuration contains inline key material. Edit it over SSH.')
    return raw, info


def run(args, failure):
    try:
        result = subprocess.run(args, capture_output=True, timeout=25, check=False)
    except (OSError, subprocess.TimeoutExpired):
        raise ValueError(failure) from None
    if result.returncode:
        raise ValueError(failure)


def check_candidate(raw):
    with tempfile.NamedTemporaryFile(prefix='.asdig-bind-review-', dir=TARGET.parent) as candidate:
        candidate.write(raw)
        candidate.flush()
        run(['/usr/sbin/named-checkconf', '-z', candidate.name],
            'BIND rejected the draft configuration or a primary zone. Check the numeric values and run Check DNS Server.')


def health(worker):
    report = worker.dns_health()
    if not report['configuration'] or not report['control_channel']:
        raise ValueError('BIND configuration or control channel verification failed.')
    if report['sample_zone'] and not report['soa_authoritative']:
        raise ValueError('BIND did not return an authoritative local SOA for the sampled zone.')


def replace(worker, raw, expected):
    current, info = read_file(worker)
    if digest(current) != expected:
        raise ValueError('BIND configuration changed externally. Reopen the file before retrying.')
    attrs = {key: os.getxattr(TARGET, key) for key in os.listxattr(TARGET)}
    descriptor, name = tempfile.mkstemp(prefix='.asdig-bind-install-', dir=TARGET.parent)
    candidate = Path(name)
    try:
        with os.fdopen(descriptor, 'wb') as handle:
            handle.write(raw)
            handle.flush()
            os.fchown(handle.fileno(), info.st_uid, info.st_gid)
            os.fchmod(handle.fileno(), stat.S_IMODE(info.st_mode))
            for key, value in attrs.items():
                os.setxattr(candidate, key, value)
            os.fsync(handle.fileno())
        latest, latest_info = read_file(worker)
        if latest != current or latest_info.st_ino != info.st_ino:
            raise ValueError('BIND configuration changed during the operation.')
        os.replace(candidate, TARGET)
    finally:
        candidate.unlink(missing_ok=True)
    directory = os.open(TARGET.parent, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(directory)
    finally:
        os.close(directory)


def rollback(worker, before):
    old = base64.b64decode(before['previous'], validate=True)
    current, _ = read_file(worker)
    if current != old:
        replace(worker, old, before['proposed'])
    run(['/usr/sbin/rndc', 'reload'], 'BIND rollback reload failed. Inspect the private recovery journal.')
    health(worker)


def execute(worker, action, payload):
    expected = set() if action == 'bind_conf_read' else {'content', 'revision'}
    if not isinstance(payload, dict) or set(payload) != expected:
        raise ValueError('Invalid BIND configuration operation.')
    old, _ = read_file(worker)
    if action == 'bind_conf_read':
        worker.progress('verification', 'Reading the main BIND configuration.')
        return {'message': 'BIND configuration loaded.', 'file': {'content': old.decode(), 'revision': digest(old)}}
    content = payload.get('content')
    if not isinstance(content, str) or not content.strip() or '\0' in content:
        raise ValueError('Provide a nonempty UTF-8 BIND configuration.')
    raw = content.encode()
    if len(raw) > LIMIT or digest(old) != payload.get('revision') or old == raw:
        raise ValueError('The draft is unchanged, too large, or based on an older file. Reopen the configuration.')
    validate_edit(old.decode(), content)
    worker.progress('verification', 'Validating the draft and primary zones.')
    check_candidate(raw)
    if action == 'bind_conf_review':
        diff = ''.join(difflib.unified_diff(old.decode().splitlines(True), content.splitlines(True),
                                            fromfile='Current', tofile='Draft', n=3))
        return {'message': 'Draft validated. Review the diff before applying.',
                'diff': diff, 'draft': digest(raw)}

    health(worker)
    journal = worker.root / str(worker.operation['id']) / 'bind-conf-before.json'
    before = {'previous': base64.b64encode(old).decode(), 'proposed': digest(raw), 'phase': 'prepared'}
    worker.save(journal, before)
    worker.progress('backup', 'Saved a private recovery copy.')
    try:
        replace(worker, raw, digest(old))
        worker.progress('verification', 'Reloading BIND and checking local DNS.')
        run(['/usr/sbin/rndc', 'reload'], 'BIND could not reload the edited configuration.')
        health(worker)
        current, _ = read_file(worker)
        if current != raw:
            raise ValueError('BIND configuration changed during verification.')
        before['phase'] = 'committed'
        worker.save(journal, before)
    except Exception as error:
        worker.save(journal.with_name('bind-conf-error.json'), {'error': str(error)})
        try:
            rollback(worker, before)
        except Exception as recovery_error:
            worker.save(journal.with_name('bind-conf-rollback-error.json'), {'error': str(recovery_error)})
            raise ValueError('BIND update failed and rollback could not be verified. Inspect the private operation journal.') from None
        before['phase'] = 'rolled_back'
        worker.save(journal, before)
        raise ValueError('BIND update failed. The previous configuration was restored and verified.') from None
    return {'message': 'BIND configuration saved, reloaded and verified locally.'}


def recover(worker, identifier):
    journal = worker.root / str(identifier) / 'bind-conf-before.json'
    if not journal.exists():
        return False, 'BIND update interrupted before changes were written.'
    worker.a.trusted_chain(journal)
    before = json.loads(journal.read_text())
    if before['phase'] == 'committed':
        return True, 'BIND update was already verified and committed.'
    if before['phase'] != 'rolled_back':
        rollback(worker, before)
        before['phase'] = 'rolled_back'
        worker.save(journal, before)
    return False, 'Interrupted BIND update rolled back and verified.'
