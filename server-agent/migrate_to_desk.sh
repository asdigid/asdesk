#!/bin/bash
set -euo pipefail
[[ $(id -u) == 0 ]] || { echo 'Run this migration as root.' >&2; exit 1; }
source_dir=$(cd -- "$(dirname -- "$0")" && pwd)
exec /usr/bin/python3 -I "$source_dir/migrate_installation.py" "$@"
