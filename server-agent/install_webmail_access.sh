#!/usr/bin/env bash
set -Eeuo pipefail
[[ $EUID == 0 && $# == 0 && $(hostname -f) == jkt.asdesk.web.id ]]
backup=$(mktemp -d /root/asdesk-webmail-access.XXXXXXXX)
rollback() {
    trap - ERR
    for file in "$backup"/*.conf; do
        [[ -e $file ]] || continue
        cp -a "$file" "/etc/nginx/conf.d/${file##*/}"
    done
    nginx -t && systemctl reload nginx || true
}
trap rollback ERR
configure() {
    local provider=$1 host=$2 site=$3
    local vhost=/etc/nginx/conf.d/$site.conf
    local include=/etc/nginx/asdesk-webmail-access-$provider.locations
    [[ -f $vhost && ! -L $vhost && ! -L $include ]]
    cp -a "$vhost" "$backup/$site.conf"
    cat > "$backup/$provider.locations" <<CONF
auth_request /_asdesk_webmail_access;
location = /_asdesk_webmail_access {
    internal;
    auth_request off;
    fastcgi_pass unix:/var/opt/remi/php84/run/php-fpm/asdesk-panel.sock;
    fastcgi_pass_request_body off;
    fastcgi_pass_request_headers off;
    fastcgi_param CONTENT_LENGTH "";
    fastcgi_param SCRIPT_FILENAME /opt/asdesk/panel/public/index.php;
    fastcgi_param SCRIPT_NAME /index.php;
    fastcgi_param REQUEST_URI /api/internal/webmail/$provider;
    fastcgi_param REQUEST_METHOD GET;
    fastcgi_param REMOTE_ADDR 127.0.0.1;
    fastcgi_param SERVER_PROTOCOL HTTP/1.1;
    fastcgi_param SERVER_NAME manage.asdesk.web.id;
    fastcgi_param SERVER_PORT 443;
    fastcgi_param HTTPS on;
    fastcgi_param REDIRECT_STATUS 200;
}
CONF
    if [[ -e $include ]]; then cmp -s "$backup/$provider.locations" "$include"; else
        install -o root -g root -m 0644 "$backup/$provider.locations" "$include"
    fi
    python3 -I - "$vhost" "$host" "$include" <<'PY'
from pathlib import Path
import re, sys
file, host, include = sys.argv[1:]
path=Path(file)
source=path.read_text()
server_starts = list(re.finditer(r'(?m)^[ \t]*server[ \t]*\{', source))
server_blocks = []
for start in server_starts:
    depth = 0
    quote = None
    escaped = False
    comment = False
    end = None
    for index in range(start.start(), len(source)):
        char = source[index]
        if comment:
            if char == '\n':
                comment = False
            continue
        if quote:
            if escaped:
                escaped = False
            elif char == '\\':
                escaped = True
            elif char == quote:
                quote = None
            continue
        if char == '#':
            comment = True
        elif char in ('"', "'"):
            quote = char
        elif char == '{':
            depth += 1
        elif char == '}':
            depth -= 1
            if depth == 0:
                end = index + 1
                break
    if end is not None:
        server_blocks.append((start.start(), end, source[start.start():end]))

matches = []
for start, end, block in server_blocks:
    listeners = re.findall(r'(?m)^\s*listen\s+([^;]+);', block)
    server_names = list(re.finditer(r'(?m)^([ \t]*)server_name[ \t]+([^;]+);', block))
    if not any(re.search(r'\b443\b', listener) and re.search(r'\bssl\b', listener) for listener in listeners):
        continue
    for server_name in server_names:
        if host in server_name.group(2).split():
            matches.append((start, end, server_name))

if len(matches) != 1:
    raise SystemExit('Unexpected webmail HTTPS virtual host.')
start, end, server_name = matches[0]
line=f'{server_name.group(1)}include {include};\n'
offset = start + server_name.end()
if line.strip() not in source[start:end]:
    path.write_text(source[:offset] + '\n' + line + source[offset:])
PY
}
configure sogo sogo.asdesk.web.id asdesk-sogo
configure webmail_lite webmail.asdesk.web.id asdesk-webmail-lite
configure snappymail snappy.asdesk.web.id asdesk-snappy
nginx -t
systemctl reload nginx
trap - ERR
