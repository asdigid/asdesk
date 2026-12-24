"""Read-only public DNS and actual signing-key verification for queued mail checks."""
import base64
import hashlib
import ipaddress
from pathlib import Path
import re
import shlex
import time

RESOLVERS = ('1.1.1.1', '8.8.8.8')


def txt_records(text):
    return [''.join(shlex.split(line)) for line in text.splitlines() if line.startswith('"')]


def tags(value):
    result = {}
    for entry in value.split(';'):
        if '=' in entry:
            name, data = entry.strip().split('=', 1)
            if name.lower() in result:
                raise ValueError('Duplicate authentication tag.')
            result[name.lower()] = data.strip()
    return result


def evaluate(records, ip, public_key):
    spf = [value for value in records['spf'] if re.match(r'^v=spf1(?:\s|$)', value, re.I)]
    spf_status = 'fail'
    if len(spf) == 1:
        tokens = spf[0].split()[1:]
        if any(token.lower() in ('all', '+all') for token in tokens):
            spf_status = 'review'
        else:
            for token in tokens:
                term = token.lstrip('+-~?')
                qualifier = token[0] if token and token[0] in '+-~?' else '+'
                if term.lower() == 'all':
                    break
                if term.startswith('ip4:'):
                    try:
                        if ipaddress.IPv4Address(ip) in ipaddress.IPv4Network(term[4:], strict=False):
                            spf_status = 'pass' if qualifier == '+' else 'fail'
                            break
                    except ValueError:
                        spf_status = 'review'
                        break
                elif term.lower().startswith(('include:', 'a', 'mx', 'redirect=')):
                    spf_status = 'review'
                    break
    dmarc = [value for value in records['dmarc'] if re.match(r'^v=DMARC1(?:;|\s|$)', value, re.I)]
    dmarc_status = 'fail'
    if len(dmarc) == 1:
        try:
            data = tags(dmarc[0])
            if data.get('v', '').upper() == 'DMARC1' and data.get('p') in ('none', 'quarantine', 'reject'):
                dmarc_status = 'pass'
        except ValueError:
            pass
    dkim_status = 'unavailable' if public_key is None else 'fail'
    if public_key is not None and len(records['dkim']) == 1:
        try:
            data = tags(records['dkim'][0])
            if data.get('v', 'DKIM1') == 'DKIM1' and data.get('k', 'rsa') == 'rsa' and data.get('p'):
                actual = base64.b64decode(''.join(data['p'].split()), validate=True)
                if actual == public_key:
                    dkim_status = 'pass'
        except ValueError:
            pass
    return {'spf': spf_status, 'dmarc': dmarc_status, 'dkim': dkim_status}


def verify(mail, name, meta):
    mail.r.domain(name)
    ip = str(ipaddress.IPv4Address(mail.options['server_ip']))
    root = Path('/var/lib/asdesk-mail/dkim')
    key = root / (name + '.asdig.key')
    config = Path('/etc/rspamd/local.d/dkim_signing.conf')
    result = {'version': 1, 'checked': int(time.time()), 'ip': ip, 'selector': 'asdig',
              'key_status': 'unavailable', 'signing_configured': False, 'resolvers': [], 'verified': False}
    public_key = None
    try:
        mail.a.trusted_chain(root)
        mail.a.root_owned(key)
        if not meta.get('key_hash') or hashlib.sha256(key.read_bytes()).hexdigest() != meta['key_hash']:
            result['key_status'] = 'changed'
        else:
            pem = mail.a.run(['/usr/bin/openssl', 'pkey', '-in', str(key), '-pubout'], 15)
            public_key = base64.b64decode(''.join(line for line in pem.splitlines() if not line.startswith('-----')), validate=True)
            result['key_status'] = 'pass'
    except Exception:
        result['key_status'] = 'unavailable'
    try:
        mail.a.trusted_chain(config)
        text = config.read_text()
        block = re.search(r'"' + re.escape(name) + r'"\s*\{([^}]*)\}', text)
        result['signing_configured'] = bool(re.search(r'^enabled\s*=\s*true\s*;', text, re.M) and block and re.search(r'\bselector\s*=\s*"asdig"\s*;', block[1]) and re.search(r'\bpath\s*=\s*"' + re.escape(str(key)) + r'"\s*;', block[1]))
    except Exception:
        pass
    raw = {}
    for resolver in RESOLVERS:
        records = {}
        try:
            for kind, owner, record_type in (('mx', name, 'MX'), ('spf', name, 'TXT'), ('dkim', 'asdig._domainkey.' + name, 'TXT'), ('dmarc', '_dmarc.' + name, 'TXT')):
                answer = mail.a.run(['/usr/bin/dig', '@' + resolver, '+time=2', '+tries=1', '+short', '+comments', owner, record_type], 6)
                status = re.search(r'status:\s*([A-Z]+)', answer)
                if status and status[1] not in ('NOERROR', 'NXDOMAIN'):
                    raise ValueError('Public DNS lookup unavailable.')
                if len(answer) > 65536:
                    raise ValueError('DNS response is too large.')
                answer = '\n'.join(line for line in answer.splitlines() if line and not line.startswith(';'))
                records[kind] = answer.splitlines() if kind == 'mx' else txt_records(answer)
                if resolver == RESOLVERS[0]:
                    raw[kind] = answer
            result['resolvers'].append({'resolver': resolver, **evaluate(records, ip, public_key), 'records': records})
        except Exception:
            result['resolvers'].append({'resolver': resolver, 'spf': 'unavailable', 'dmarc': 'unavailable', 'dkim': 'unavailable', 'records': records})
    result['verified'] = result['key_status'] == 'pass' and result['signing_configured'] and all(row[key] == 'pass' for row in result['resolvers'] for key in ('spf', 'dmarc', 'dkim'))
    if result['key_status'] != 'pass' or any(row['dkim'] == 'fail' for row in result['resolvers']):
        meta['dkim_verified'] = False
    elif all(row['dkim'] == 'pass' for row in result['resolvers']):
        meta['dkim_verified'] = True
    else:
        meta['dkim_verified'] = bool(meta.get('dkim_verified', False))
    # An unavailable resolver does not revoke a previously verified, unchanged key.
    meta['dns'] = {'mx': raw.get('mx', ''), 'spf': raw.get('spf', ''), 'dkim': raw.get('dkim', ''), 'dmarc': raw.get('dmarc', ''), 'checked': result['checked'], 'verification': result}
    mail.save()
    return result


def refresh_signing_state(mail):
    """Reflect the active signing configuration after the worker reconciles it."""
    config = Path('/etc/rspamd/local.d/dkim_signing.conf')
    mail.a.trusted_chain(config)
    text = config.read_text()
    changed = False
    for name, meta in mail.registry['domains'].items():
        result = meta.get('dns', {}).get('verification')
        if not isinstance(result, dict) or result.get('version') != 1:
            continue
        path = str(Path('/var/lib/asdesk-mail/dkim') / (name + '.asdig.key'))
        block = re.search(r'"' + re.escape(name) + r'"\s*\{([^}]*)\}', text)
        configured = bool(re.search(r'^enabled\s*=\s*true\s*;', text, re.M) and block and re.search(r'\bselector\s*=\s*"asdig"\s*;', block[1]) and re.search(r'\bpath\s*=\s*"' + re.escape(path) + r'"\s*;', block[1]))
        verified = bool(result.get('key_status') == 'pass' and configured and len(result.get('resolvers', [])) == 2 and all(row.get(key) == 'pass' for row in result['resolvers'] for key in ('spf', 'dkim', 'dmarc')))
        if (result.get('signing_configured'), result.get('verified')) != (configured, verified):
            result.update(signing_configured=configured, verified=verified)
            changed = True
    if changed:
        mail.save()
