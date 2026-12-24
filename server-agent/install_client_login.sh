#!/usr/bin/env bash
set -Eeuo pipefail

[[ $# == 1 && $1 == --apply && $EUID == 0 ]] ||
    { echo "Run as root: bash $0 --apply" >&2; exit 1; }
source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
helper=/usr/local/libexec/asdesk-agent/client-pam-auth
profile=/etc/pam.d/asdesk-client
policy=/etc/sudoers.d/asdesk-client-login
id asdesk >/dev/null
visudo -c -q

for directory in /usr/local/libexec/asdesk-agent /etc/pam.d /etc/sudoers.d; do
    [[ -d $directory && ! -L $directory && $(stat -c %u "$directory") == 0 ]]
    mode=$(stat -c %a "$directory")
    (( (8#$mode & 022) == 0 ))
done

work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
printf '#%%PAM-1.0\nauth required pam_unix.so\naccount required pam_unix.so\n' > "$work/profile"
printf 'asdesk ALL=(root) NOPASSWD: %s ""\n' "$helper" > "$work/policy"
visudo -c -q -f "$work/policy"
python3 -I -c 'import sys; compile(open(sys.argv[1], "rb").read(), sys.argv[1], "exec")' "$source_dir/client-pam-auth"

for target in "$helper" "$profile" "$policy"; do
    [[ ! -L $target ]] || { echo "Unexpected symlink: $target" >&2; exit 1; }
done
for pair in "client-pam-auth:$helper" "profile:$profile" "policy:$policy"; do
    source=${pair%%:*}
    target=${pair#*:}
    [[ $source != client-pam-auth ]] || source="$source_dir/$source"
    [[ $source == /* ]] || source="$work/$source"
    if [[ -e $target ]] &&
        { [[ ! -f $target || $(stat -c %u "$target") != 0 ]] || ! cmp -s "$source" "$target"; }; then
        echo "Existing client login configuration differs: $target" >&2
        exit 1
    fi
done
install -o root -g root -m 0755 "$source_dir/client-pam-auth" "$helper"
install -o root -g root -m 0644 "$work/profile" "$profile"
install -o root -g root -m 0440 "$work/policy" "$policy"
if command -v restorecon >/dev/null; then restorecon "$helper" "$profile" "$policy"; fi
visudo -c -q
sudo -n -l -U asdesk -- "$helper" >/dev/null
echo 'Linux client sign-in helper installed.'
