#!/usr/bin/python3
"""Install the verified OWASP CRS release into the ASDesk shared NGINX policy."""

import argparse
import hashlib
import io
import os
from pathlib import Path
import re
import shutil
import stat
import subprocess
import tarfile
import tempfile

import agent
from security_center import CRS_BLOCK, CRS_ROOT, ENGINE, MODSEC, NGINX, SYSTEMCTL, crs_ready

RELEASE = 'coreruleset-4.25.2'
SHA256 = 'a2d4b2a5bb4f397f7e40d4e22d0346350706a5f17c1cfefc09e8b9740e00d87e'
BASE_RULES = Path('/etc/nginx/modsecurity.conf')
RESTORECON = '/usr/sbin/restorecon'


def stage_release(archive, staging):
    with archive.open('rb') as stream:
        payload = stream.read(4 * 1024 * 1024)
    if hashlib.sha256(payload).hexdigest() != SHA256:
        raise ValueError(f'Expected the verified {RELEASE}.tar.gz release.')
    (staging / 'rules').mkdir(parents=True)
    with tarfile.open(fileobj=io.BytesIO(payload), mode='r:gz') as release:
        for member in release:
            path = Path(member.name)
            if path.parts == (RELEASE, 'crs-setup.conf.example'):
                target = staging / 'crs-setup.conf'
            elif path.parts[:2] == (RELEASE, 'rules') and len(path.parts) == 3 and member.isfile():
                target = staging / 'rules' / path.name
            else:
                continue
            if not member.isfile():
                raise ValueError(f'Expected a regular file in the CRS archive: {member.name}')
            with release.extractfile(member) as source, target.open('xb') as destination:
                shutil.copyfileobj(source, destination)
    if not (staging / 'crs-setup.conf').is_file() or not any((staging / 'rules').glob('*.conf')):
        raise ValueError('The CRS archive is missing its setup file or rules.')


def shared_policy(current):
    if len(list(ENGINE.finditer(current))) != 1:
        raise ValueError('Expected exactly one ModSecurity rules engine directive.')
    base = current.replace(CRS_BLOCK, '')
    if re.search(r'(?mi)^\s*Include\s+.*(?:crs|coreruleset)', base):
        raise ValueError('Review the existing CRS includes before applying the shared policy.')
    base = ENGINE.sub(lambda match: match[1] + 'DetectionOnly' + match[3], base)
    base = re.sub(r'(?mi)^([ \t]*SecUnicodeMapFile[ \t]+)unicode\.mapping(?=[ \t])',
                  r'\g<1>/etc/nginx/unicode.mapping', base)
    return base.rstrip() + '\n\n' + CRS_BLOCK


def run(*command):
    subprocess.run(command, check=True, timeout=30, env=agent.ENV)


def install(archive):
    for path in (MODSEC, CRS_ROOT):
        agent.trusted_chain(path)
    run(SYSTEMCTL, 'is-active', '--quiet', 'nginx')
    run(NGINX, '-t')
    MODSEC.parent.mkdir(mode=0o755, exist_ok=True)
    source = MODSEC if MODSEC.exists() else BASE_RULES
    agent.trusted_chain(source)
    policy = shared_policy(source.read_text())
    permissions = stat.S_IMODE(source.stat().st_mode)

    with tempfile.TemporaryDirectory(prefix='.asdesk-crs-', dir=MODSEC.parent) as directory:
        work = Path(directory)
        staging = work / 'crs'
        stage_release(archive, staging)
        has_crs = CRS_ROOT.exists()
        if has_crs:
            for path in staging.rglob('*'):
                installed = CRS_ROOT / path.relative_to(staging)
                agent.trusted_chain(installed)
                if path.is_file() and (not installed.is_file() or path.read_bytes() != installed.read_bytes()):
                    raise ValueError(f'Existing CRS differs from the verified release: {installed}')
            if {path.name for path in (CRS_ROOT / 'rules').glob('*.conf')} != {
                    path.name for path in (staging / 'rules').glob('*.conf')}:
                raise ValueError('Existing CRS has a different set of active rule files.')

        candidate = work / 'modsecurity.conf'
        candidate.write_text(policy)
        candidate.chmod(permissions)
        backup = work / 'previous.conf'
        if MODSEC.exists():
            os.link(MODSEC, backup)
        reload_started = False
        published_crs = False
        published_policy = False
        try:
            if not has_crs:
                staging.rename(CRS_ROOT)
                published_crs = True
                run(RESTORECON, '-R', str(CRS_ROOT))
            if not crs_ready():
                raise ValueError('ASDesk could not detect the staged CRS rules.')
            probe = work / 'nginx.conf'
            probe.write_text(
                'include /usr/share/nginx/modules/*.conf;\n'
                f'pid {work}/nginx.pid;\n'
                'events {}\n'
                'http { modsecurity on; '
                f'modsecurity_rules_file {candidate}; }}\n'
            )
            run(NGINX, '-t', '-c', str(probe))
            candidate.replace(MODSEC)
            published_policy = True
            run(RESTORECON, str(MODSEC))
            run(NGINX, '-t')
            reload_started = True
            run(SYSTEMCTL, 'reload', 'nginx')
            run(SYSTEMCTL, 'is-active', '--quiet', 'nginx')
        except BaseException:
            if published_policy:
                if backup.exists():
                    backup.replace(MODSEC)
                else:
                    MODSEC.unlink()
            if published_crs:
                CRS_ROOT.rename(staging)
            if reload_started:
                run(NGINX, '-t')
                run(SYSTEMCTL, 'reload', 'nginx')
            raise


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('archive', type=Path, help=f'Path to the upstream {RELEASE}.tar.gz release')
    parser.add_argument('--apply', action='store_true', required=True, help='Install CRS and reload NGINX')
    args = parser.parse_args()
    if os.geteuid() != 0:
        parser.error('Run this installer as root.')
    try:
        with agent.queue_lock('OWASP CRS installation') as acquired:
            if not acquired:
                raise ValueError('An ASDesk operation is running. Retry shortly.')
            install(args.archive)
    except (ValueError, OSError, agent.Refused, tarfile.TarError, subprocess.SubprocessError) as error:
        parser.exit(1, f'OWASP CRS installation failed: {error}\n')
    print(f'{RELEASE} is ready in Detection only for websites using the shared policy.')


if __name__ == '__main__':
    main()
