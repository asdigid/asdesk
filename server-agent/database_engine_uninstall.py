"""Preview and apply the exact, engine-only removal transaction."""
import hashlib
import hmac
import json
import logging
import subprocess
import sys

import dnf
from dnf.yum.rpmtrans import TransactionDisplay


ENGINES = {
    'postgresql': ('postgresql.service', {'postgresql-server'}),
    'mongodb': ('mongod.service', {
        'mongodb-org', 'mongodb-org-database', 'mongodb-org-server', 'mongodb-org-mongos',
        'mongodb-org-tools', 'mongodb-org-database-tools-extra',
    }),
}


class RemoveProgress(TransactionDisplay):
    def __init__(self):
        super().__init__()
        self.last_step = None

    def progress(self, package, action, done, total, step, steps):
        if not package:
            return
        current = (str(package), step, steps)
        if current != self.last_step:
            print(f'Erasing : {package} {step}/{steps}', flush=True)
            self.last_step = current


def assert_service_stopped(unit):
    status = subprocess.run(
        ['/usr/bin/systemctl', 'show', '--property=ActiveState', '--value', unit],
        capture_output=True, text=True, timeout=5, check=True,
    ).stdout.strip()
    if status not in {'inactive', 'failed'}:
        raise ValueError(f'Stop {unit} before uninstalling the database engine.')


def remove_engine(engine, fingerprint=None):
    unit, allowed = ENGINES[engine]
    assert_service_stopped(unit)
    with dnf.Base() as base:
        base.conf.read()
        base.conf.clean_requirements_on_remove = False
        base.fill_sack(load_system_repo=True, load_available_repos=False)
        for package in base.sack.query().installed().filter(name=list(allowed)):
            base.package_remove(package)
        if not base.resolve():
            raise ValueError('No database engine packages are installed.')
        removals = base.transaction.remove_set
        unexpected = sorted({package.name for package in removals} - allowed)
        if unexpected or base.transaction.install_set:
            detail = f" Additional removals: {', '.join(unexpected)}." if unexpected else ''
            raise ValueError('DNF proposed changes outside the selected engine.' + detail)
        packages = sorted(str(package) for package in removals)
        digest = hashlib.sha256(json.dumps([engine, packages]).encode()).hexdigest()
        if fingerprint is None:
            print(json.dumps({'packages': packages, 'preview': digest}))
            return
        if not hmac.compare_digest(digest, fingerprint):
            raise ValueError('Installed packages changed. Preview the uninstall again.')
        assert_service_stopped(unit)
        logging.basicConfig(level=logging.INFO, format='%(message)s')
        print('Removing database engine packages…', flush=True)
        base.do_transaction(display=RemoveProgress())
        print('Database engine package removal completed.', flush=True)


if __name__ == '__main__':
    try:
        remove_engine(*sys.argv[1:])
    except (ValueError, dnf.exceptions.Error, OSError, subprocess.SubprocessError) as error:
        sys.exit(str(error))
