#!/usr/bin/env bash
set -euo pipefail
umask 022

image=localhost/asdesk-mongonaut:1.3.1-asdesk.1
revision=ad21ee9155ed728f06dc62bb4dec40a492059a80
if podman image exists "$image"; then
    [[ $(podman image inspect --format '{{ index .Labels "org.opencontainers.image.revision" }}' "$image") == "$revision" ]]
    exit
fi

build=$(mktemp -d /var/tmp/asdesk-mongonaut-build.XXXXXXXX)
trap 'rm -rf -- "$build"' EXIT
git clone --quiet --depth 1 --branch v1.3.1 https://github.com/withzu/mongonaut.git "$build"
[[ $(git -C "$build" rev-parse HEAD) == "$revision" ]]
python3 - "$build/next.config.ts" <<'PY'
from pathlib import Path
import sys

path = Path(sys.argv[1])
text = path.read_text()
marker = "output: 'standalone',"
if text.count(marker) != 1:
    raise SystemExit('The pinned Mongonaut source has an unexpected Next.js configuration.')
path.write_text(text.replace(marker, marker + "\n\tbasePath: '/mongoadmin',"))
PY
python3 - "$build/src" <<'PYIMAGES'
from pathlib import Path
import sys

for path in Path(sys.argv[1]).rglob('*.tsx'):
    source = path.read_text()
    updated = source.replace('src="/images/', 'src="/mongoadmin/images/')
    if updated != source:
        path.write_text(updated)
PYIMAGES
podman build --label "org.opencontainers.image.revision=$revision" --tag "$image" "$build"
