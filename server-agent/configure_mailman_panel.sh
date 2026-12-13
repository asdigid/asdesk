#!/usr/bin/env bash
set -Eeuo pipefail
[[ $EUID == 0 && $# == 0 && $(hostname -f) == jkt.asdesk.web.id ]]
domain=lists.asdesk.web.id
panel=/opt/asdesk/panel
php=/opt/remi/php84/root/usr/bin/php
map=/etc/postfix/asdesk-mailman-transport
systemctl is-active --quiet asdesk-mailman
systemctl is-active --quiet postfix
backup=$(mktemp -d /root/asdesk-mailman-panel.XXXXXXXX)
cp -p /etc/postfix/main.cf "$backup/postfix-main.cf"
cp -p "$panel/.env" "$backup/panel.env"
rollback() {
    trap - ERR
    cp -p "$backup/postfix-main.cf" /etc/postfix/main.cf
    cp -p "$backup/panel.env" "$panel/.env"
    systemctl reload postfix || true
    (cd "$panel" && runuser -u asdesk -- "$php" artisan config:cache --no-interaction) || true
}
trap rollback ERR
python3 -I - "$domain" "$panel/.env" <<'PY'
import base64, configparser, os, pathlib, re, stat, sys, tempfile, urllib.error, urllib.parse, urllib.request
domain, filename = sys.argv[1:]
config=configparser.ConfigParser(interpolation=None)
config.read('/etc/asdesk-mailman/mailman.cfg')
user=config['webservice']['admin_user']; password=config['webservice']['admin_pass']
if not re.fullmatch(r'[a-zA-Z0-9_-]+',user) or not re.fullmatch(r'[a-f0-9]{64}',password):
    raise SystemExit('Unexpected Mailman REST credential format.')
headers={'Authorization':'Basic '+base64.b64encode(f'{user}:{password}'.encode()).decode()}
opener=urllib.request.build_opener(urllib.request.ProxyHandler({}))
base='http://127.0.0.1:8001/3.1/domains'
try:
    with opener.open(urllib.request.Request(base+'/'+domain,headers=headers),timeout=5):
        pass
except urllib.error.HTTPError as error:
    if error.code!=404:
        raise
    data=urllib.parse.urlencode({'mail_host':domain}).encode()
    with opener.open(urllib.request.Request(base,data=data,headers=headers),timeout=5):
        pass
path=pathlib.Path(filename)
info=path.lstat()
if not stat.S_ISREG(info.st_mode) or info.st_uid!=0 or info.st_mode&0o027:
    raise SystemExit('Unsafe panel environment file.')
values={'ASDIG_MAILMAN_DOMAIN':domain,'ASDIG_MAILMAN_REST_USER':user,'ASDIG_MAILMAN_REST_PASSWORD':password}
lines=path.read_text().splitlines()
for key,value in values.items():
    matches=[line for line in lines if line.startswith(key+'=')]
    if matches and any(line.split('=',1)[1].strip('"\x27') not in ('',value) for line in matches):
        raise SystemExit(f'Existing panel setting needs review: {key}')
    lines=[line for line in lines if not line.startswith(key+'=')]
    lines.append(f'{key}={value}')
fd,temp=tempfile.mkstemp(prefix='.mailman-env.',dir=path.parent)
try:
    with os.fdopen(fd,'w') as stream:
        stream.write('\n'.join(lines)+'\n')
        stream.flush()
        os.fchown(stream.fileno(),info.st_uid,info.st_gid)
        os.fchmod(stream.fileno(),stat.S_IMODE(info.st_mode))
    os.replace(temp,path)
finally:
    pathlib.Path(temp).unlink(missing_ok=True)
PY
printf '%s %s\n' "$domain" 'lmtp:[127.0.0.1]:8024' | install -m 0644 /dev/stdin "$map"
postmap "$map"
append_setting() {
    local key=$1 value=$2 current
    current=$(postconf -h "$key")
    if ! tr ', ' '\n\n' <<<"$current" | grep -Fxq "$value"; then
        postconf -e "$key = ${current:+$current, }$value"
    fi
}
append_setting transport_maps "hash:$map"
append_setting relay_domains "$domain"
postfix check
systemctl reload postfix
(cd "$panel" && runuser -u asdesk -- "$php" artisan config:cache --no-interaction)
trap - ERR
