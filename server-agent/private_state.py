"""Root-private JSON state helpers shared by optional server-agent modules."""
import json
import os
from pathlib import Path
import tempfile

import agent


def private_directory(path: Path) -> None:
    agent.trusted_chain(path.parent)
    path.mkdir(mode=0o700, exist_ok=True)
    agent.root_owned(path, True)
    if not path.is_dir():
        raise ValueError('The private agent state directory is unavailable.')


def write_json(path: Path, value: object) -> None:
    with tempfile.NamedTemporaryFile(mode='w', dir=path.parent, delete=False) as stream:
        temporary = Path(stream.name)
        try:
            json.dump(value, stream)
            stream.flush()
            os.fsync(stream.fileno())
            os.replace(temporary, path)
            descriptor = os.open(path.parent, os.O_DIRECTORY)
            try:
                os.fsync(descriptor)
            finally:
                os.close(descriptor)
        finally:
            temporary.unlink(missing_ok=True)


def read_json(path: Path) -> object:
    agent.root_owned(path, True)
    return json.loads(path.read_text())
