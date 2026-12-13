#!/bin/bash
set -euo pipefail

[[ $(id -u) -eq 0 ]] || { echo 'Run as root.' >&2; exit 1; }
source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
agent_dir=/usr/local/libexec/asdesk-agent
wp_cli=/usr/local/bin/wp

for file in "$wp_cli" "$agent_dir"/{management,agent,sql_manager,sql_rules,database_scope}.py; do
    [[ -f "$file" && ! -L "$file" && $(stat -c '%u' -- "$file") -eq 0 ]] || {
        echo "Required root-owned file is missing or untrusted: $file" >&2
        exit 1
    }
    mode=$(stat -c '%a' -- "$file")
    (( (8#$mode & 022) == 0 )) || { echo "Untrusted file permissions: $file" >&2; exit 1; }
done

backup=$(mktemp -d /root/asdesk-wordpress-worker.XXXXXXXX)
cp -a -- "$agent_dir/management.py" "$backup/"
if [[ -e "$agent_dir/wordpress_installer.py" ]]; then
    cp -a -- "$agent_dir/wordpress_installer.py" "$backup/"
fi
stage=$(mktemp -d "$agent_dir/.wordpress-worker.XXXXXXXX")
trap 'rm -rf -- "$stage"' EXIT
for module in management wordpress_installer; do
    install -m 0644 -- "$source_dir/$module.py" "$stage/$module.py"
done
python3 -m py_compile "$stage"/{management,wordpress_installer}.py
mv -T -- "$stage/wordpress_installer.py" "$agent_dir/wordpress_installer.py"
mv -T -- "$stage/management.py" "$agent_dir/management.py"
printf 'WordPress worker installed. Previous files saved at %s\n' "$backup"
