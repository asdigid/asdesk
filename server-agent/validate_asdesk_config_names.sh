#!/bin/bash
set -euo pipefail

review=${1:?Supply the config-review directory printed by the staging script}
case "$review" in
    /root/asdesk-cutover.VviEbl/config-review-*) ;;
    *) printf 'Expected a Medina config-review directory\n' >&2; exit 1 ;;
esac

umask 077
scratch=$(mktemp -d "$review/validation.XXXXXX")
trap 'rm -rf -- "$scratch"' EXIT
roots=(/etc/nginx /etc/opt/remi /etc/postfix /etc/dovecot /var/log/nginx)
for root in "${roots[@]}"; do
    mkdir -p "$scratch$(dirname "$root")"
    cp -aT -- "$root" "$scratch$root"
done

python3 - "$review" "$scratch" <<'PY'
import json
from pathlib import Path
import subprocess
import sys

review, scratch = map(Path, sys.argv[1:])
plan = json.loads((review / 'replacement-review.json').read_text())
roots = tuple(map(Path, ('/etc/nginx', '/etc/opt/remi', '/etc/postfix', '/etc/dovecot')))
for item in plan['replace']:
    target = Path(item['target'])
    if not any(root in target.parents for root in roots) or '..' in target.parts:
        raise ValueError(f'Unexpected target: {target}')
    copy = scratch / target.relative_to('/')
    if not copy.parent.resolve().is_relative_to(scratch):
        raise ValueError(f'Mirror path escaped scratch directory: {target}')
    if item['source'] is None:
        copy.unlink()
    else:
        subprocess.run(['cp', '-aT', '--', item['source'], str(copy)], check=True)
PY

unshare --mount --propagation private -- /bin/bash -c '
    set -euo pipefail
    scratch=$1
    shift
    for root; do
        mount --bind "$scratch$root" "$root"
    done
    /usr/sbin/nginx -t
    /opt/remi/php84/root/usr/sbin/php-fpm -t
    if [[ -x /opt/remi/php85/root/usr/sbin/php-fpm ]]; then
        /opt/remi/php85/root/usr/sbin/php-fpm -t
    fi
    /usr/sbin/postconf -h mail_version
    limit=$(/usr/bin/doveconf -f protocol=lmtp -h plugin/sieve_max_redirects)
    printf "Dovecot LMTP forwarding limit: %s\n" "$limit"
    [[ $limit == 4 ]]
' bash "$scratch" "${roots[@]}"
