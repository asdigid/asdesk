#!/usr/bin/env python3
"""Read-only mail DNS/key comparison. Never display private key material."""
import base64
import ipaddress
import json
import os
from pathlib import Path
import re
import shlex
import subprocess
import sys


def command(args):
    result = subprocess.run(args, capture_output=True, text=True, timeout=15)
    if result.returncode:
        raise ValueError('Check failed: ' + args[0] + ' ' + result.stderr.strip()[-300:])
    return result.stdout.strip()


def txt(resolver, name):
    text = command(['/usr/bin/dig', '@' + resolver, '+time=3', '+tries=1', '+short', name, 'TXT'])
    return [''.join(shlex.split(line)) for line in text.splitlines() if line.startswith('"')]


def dkim_public(records):
    if len(records) != 1:
        raise ValueError('Expected exactly one DKIM TXT record.')
    tags = {}
    for entry in records[0].split(';'):
        if '=' in entry:
            key, value = entry.strip().split('=', 1)
            if key in tags:
                raise ValueError('Duplicate DKIM tag.')
            tags[key] = value.strip()
    if tags.get('k', 'rsa') != 'rsa' or not tags.get('p'):
        raise ValueError('RSA DKIM key is absent or revoked.')
    return base64.b64decode(''.join(tags['p'].split()), validate=True)


def main():
    if os.geteuid() != 0:
        raise SystemExit('Run this read-only checker as root.')
    domain = sys.argv[1] if len(sys.argv) == 2 else ''
    if not re.fullmatch(r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}', domain):
        raise SystemExit('Usage: sudo python3 verify_mail_auth_dns.py kerja.site')
    config = json.loads(Path('/etc/asdesk-agent/config.json').read_text())
    ip = str(ipaddress.IPv4Address(config['server_ip']))
    expected_path = Path('/var/lib/asdesk-mail/dkim') / (domain + '.asdig.key')
    signing = Path('/etc/rspamd/local.d/dkim_signing.conf').read_text()
    block = re.search(r'"' + re.escape(domain) + r'"\s*\{([^}]*)\}', signing)
    configured = bool(block and re.search(r'\bselector\s*=\s*"asdig"\s*;', block[1]) and re.search(r'\bpath\s*=\s*"' + re.escape(str(expected_path)) + r'"\s*;', block[1]))
    print('Domain:', domain)
    print('Rspamd uses the expected asdig signing key:', 'YES' if configured else 'NO — signing is not enabled for this domain, or configuration differs')
    local_public = None
    if expected_path.is_file() and not expected_path.is_symlink():
        pem = command(['/usr/bin/openssl', 'pkey', '-in', str(expected_path), '-pubout'])
        local_public = base64.b64decode(''.join(line for line in pem.splitlines() if not line.startswith('-----')), validate=True)
    else:
        print('Signing key: missing or requires administrator review')
    passed = configured and local_public is not None
    for resolver in ('1.1.1.1', '8.8.8.8'):
        print('\nPublic resolver:', resolver)
        try:
            spf = [value for value in txt(resolver, domain) if value.lower().startswith('v=spf1')]
            dmarc = [value for value in txt(resolver, '_dmarc.' + domain) if value.lower().startswith('v=dmarc1')]
            print('SPF:', spf or 'MISSING')
            authorized = len(spf) == 1 and 'ip4:' + ip in spf[0].split()
            print('SPF explicitly authorizes configured IPv4:', 'YES' if authorized else 'NO — inspect existing mechanisms/includes')
            print('DMARC:', dmarc or 'MISSING')
            dmarc_ok = len(dmarc) == 1 and re.search(r'(?:^|;)\s*p\s*=\s*(?:none|quarantine|reject)\s*(?:;|$)', dmarc[0], re.I)
            try:
                matches = local_public is not None and dkim_public(txt(resolver, 'asdig._domainkey.' + domain)) == local_public
                print('Public DKIM matches actual private signing key:', 'YES' if matches else 'NO')
            except ValueError as error:
                matches = False
                print('DKIM:', str(error))
            passed = passed and authorized and bool(dmarc_ok) and matches
        except (ValueError, subprocess.TimeoutExpired) as error:
            passed = False
            print('Unable to verify:', str(error))
    print('\nResult:', 'ALL CHECKS PASSED' if passed else 'NOT FULLY VERIFIED — review results above')
    return 0 if passed else 1


if __name__ == '__main__':
    raise SystemExit(main())
