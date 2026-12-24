#!/usr/bin/env python3
"""Optional bridge to the private ASDesk migration stage runner."""
import os
from pathlib import Path
import sys

import agent

IMPLEMENTATION = Path(__file__).with_name('extensions') / 'stage_asdesk_units.py'


def main():
    agent.trusted_chain(IMPLEMENTATION)
    agent.root_owned(IMPLEMENTATION)
    if not IMPLEMENTATION.is_file():
        raise SystemExit('The private ASDesk migration tools are not installed.')
    environment = {**os.environ, 'ASDESK_STAGE_SOURCE_DIR': str(Path(__file__).resolve().parent)}
    os.execve('/usr/bin/python3', ['/usr/bin/python3', str(IMPLEMENTATION), *sys.argv[1:]], environment)


if __name__ == '__main__':
    main()
