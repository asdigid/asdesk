#!/bin/bash
set -euo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
unset CDPATH PYTHONPATH PYTHONHOME
if [[ $# != 1 || ! ${1:-} =~ ^(--check|--apply|--verify|--rollback|--help)$ ]]; then
    printf 'Usage: %s {--check|--apply|--verify|--rollback}\n' "$0" >&2
    exit 2
fi
if [[ $1 == --help ]]; then
    printf 'Usage: %s {--check|--apply|--verify|--rollback}\n' "$0"
    exit
fi
[[ $EUID == 0 ]] || { echo 'Run from a root session using the reviewed root-controlled copy.' >&2; exit 1; }
[[ $0 == /* ]] || { echo 'Invoke the staged script using its absolute path.' >&2; exit 1; }
for path in "$0" "${0%/*}/migrate_service_account.py"; do
    while [[ -n $path ]]; do
        [[ ! -L $path && -e $path && $(stat -c %u -- "$path") == 0 ]] || exit 1
        mode=$(stat -c %a -- "$path")
        (( (8#$mode & 022) == 0 )) || exit 1
        path=${path%/*}
    done
done
cd /
umask 077
exec /usr/bin/python3 -IB "${0%/*}/migrate_service_account.py" "$1"
