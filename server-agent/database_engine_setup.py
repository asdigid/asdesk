"""Complete setup of the distribution-managed PostgreSQL service."""
from pathlib import Path
import pwd
import shlex
import subprocess
import sys

SYSTEMCTL = '/usr/bin/systemctl'
UNIT = 'postgresql.service'
PGDATA = Path('/var/lib/pgsql/data')


def service_property(name):
    return subprocess.check_output(
        [SYSTEMCTL, 'show', '--property=' + name, '--value', UNIT],
        text=True, timeout=8,
    ).strip()


def setup_postgresql():
    if service_property('LoadState') != 'loaded':
        raise ValueError('Install the AppStream PostgreSQL server package first.')
    active = service_property('ActiveState')
    if active not in {'active', 'inactive', 'failed'}:
        raise ValueError('PostgreSQL is changing state. Wait and try again.')

    if active != 'active':
        environment = shlex.split(service_property('Environment'))
        if [value for value in environment if value.startswith('PGDATA=')] != ['PGDATA=' + str(PGDATA)]:
            raise ValueError('PostgreSQL uses a custom data directory. Review the service configuration before starting it.')
        if service_property('EnvironmentFiles'):
            raise ValueError('PostgreSQL uses a service environment file. Review the configured data directory before starting it.')

        version = PGDATA / 'PG_VERSION'
        if PGDATA.is_symlink() or PGDATA.resolve() != PGDATA or version.is_symlink():
            raise ValueError('Review the PostgreSQL data directory on the server before continuing.')
        if not version.is_file():
            if PGDATA.exists() and (not PGDATA.is_dir() or any(PGDATA.iterdir())
                                   or PGDATA.stat().st_uid != pwd.getpwnam('postgres').pw_uid):
                raise ValueError('The PostgreSQL data directory is uninitialized and not an empty package directory. Review it on the server.')
            print('Initializing the PostgreSQL data directory…', flush=True)
            subprocess.run(['/usr/bin/postgresql-setup', '--initdb'], check=True, timeout=120)
        else:
            print('Using the existing PostgreSQL cluster.', flush=True)
        print('Starting PostgreSQL…', flush=True)
        subprocess.run([SYSTEMCTL, 'start', UNIT], check=True, timeout=120)

    subprocess.run([SYSTEMCTL, 'is-active', '--quiet', UNIT], check=True, timeout=8)
    print('Enabling PostgreSQL at boot…', flush=True)
    subprocess.run([SYSTEMCTL, 'enable', UNIT], check=True, timeout=15)
    print('PostgreSQL is running and enabled at boot.', flush=True)


if __name__ == '__main__':
    try:
        setup_postgresql()
    except (ValueError, OSError, subprocess.SubprocessError) as error:
        sys.exit(str(error))
