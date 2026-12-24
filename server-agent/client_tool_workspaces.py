"""Optional bridge to the separately installed paid database-tools package."""
import importlib.util
from pathlib import Path
import sys

import agent

_IMPLEMENTATION = Path(__file__).with_name('extensions') / 'client_tool_workspaces.py'
_MODULE = None


class DatabaseToolsUnavailable(ValueError):
    """Raised when paid database client tools are not installed."""


def installed():
    return _IMPLEMENTATION.is_file() and not _IMPLEMENTATION.is_symlink()


def _implementation():
    global _MODULE
    if _MODULE is not None:
        return _MODULE
    if not installed():
        raise DatabaseToolsUnavailable('Paid database client tools are not installed on this server.')
    agent.trusted_chain(_IMPLEMENTATION)
    agent.root_owned(_IMPLEMENTATION)
    specification = importlib.util.spec_from_file_location('asdesk_paid_client_tool_workspaces', _IMPLEMENTATION)
    if specification is None or specification.loader is None:
        raise DatabaseToolsUnavailable('The database client-tools module could not be loaded.')
    module = importlib.util.module_from_spec(specification)
    specification.loader.exec_module(module)
    _MODULE = module
    return module


def __getattr__(name):
    return getattr(_implementation(), name)


if __name__ == '__main__':
    if len(sys.argv) != 2:
        sys.exit(2)
    _implementation().main(sys.argv[1])
