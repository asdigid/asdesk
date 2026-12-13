#!/usr/bin/env bash
set -Eeuo pipefail
[[ $# == 1 && $1 == --apply && $EUID == 0 && $(hostname -f) == medina.xkar.web.id ]] || {
    echo 'Run on Medina as root with --apply.' >&2
    exit 2
}
exec 9<>/var/lib/asdesk-agent/agent.lock
flock -x -w 30 9
/usr/bin/python3 -I - <<'PY'
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile

verifier = Path('/usr/local/libexec/asdesk-mail/verify_mail.py')
manifest = Path('/usr/local/libexec/asdesk-agent/mail-foundation-hashes.json')
for path in (verifier, manifest):
    for part in (path, *path.parents):
        info = part.lstat()
        if part.is_symlink() or info.st_uid != 0 or info.st_mode & 0o022:
            raise SystemExit(f'Untrusted path: {part}')

original = verifier.read_bytes()
expected = json.loads(manifest.read_bytes())
if expected.get(verifier.name) != hashlib.sha256(original).hexdigest():
    raise SystemExit('Installed verifier does not match its integrity manifest.')

updated = original.replace(b'/run/asdig-rspamd/milter.sock', b'/run/asdesk-rspamd/milter.sock')
updated = updated.replace(b"'asdig-mail-redis'", b"'asdesk-mail-redis'")
updated = updated.replace(b'/private/asdig-lmtp', b'/private/asdesk-lmtp')
compile(updated, str(verifier), 'exec')
if updated == original:
    subprocess.run(['/usr/local/sbin/asdesk-mail-health'], check=True)
    raise SystemExit(0)

backup = Path(tempfile.mkdtemp(prefix='asdesk-mail-health.', dir='/root'))
for path in (verifier, manifest):
    shutil.copy2(path, backup / path.name)

def replace(path, content):
    fd, name = tempfile.mkstemp(prefix='.mail-health-', dir=path.parent)
    candidate = Path(name)
    try:
        with os.fdopen(fd, 'wb') as output:
            output.write(content)
        info = path.stat()
        os.chown(candidate, info.st_uid, info.st_gid)
        shutil.copystat(path, candidate)
        candidate.replace(path)
    finally:
        candidate.unlink(missing_ok=True)

try:
    replace(verifier, updated)
    expected[verifier.name] = hashlib.sha256(updated).hexdigest()
    replace(manifest, (json.dumps(expected, indent=2) + '\n').encode())
    subprocess.run(['/usr/local/sbin/asdesk-mail-health'], check=True, timeout=100)
except (Exception, KeyboardInterrupt):
    for path in (verifier, manifest):
        replace(path, (backup / path.name).read_bytes())
    raise
print(f'Verifier and integrity manifest backed up in {backup}')
PY
