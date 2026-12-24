"""Compatibility bridge to the PostgreSQL module's pgAdmin account support."""
import importlib.util
from pathlib import Path

import agent

_IMPLEMENTATION = Path(__file__).with_name('extensions') / 'pgadmin_account_sso.py'
_MODULE = None


def installed() -> bool:
    return _IMPLEMENTATION.is_file() and not _IMPLEMENTATION.is_symlink()


def _implementation():
    global _MODULE
    if _MODULE is not None:
        return _MODULE
    if not installed():
        raise ValueError('The PostgreSQL module is not installed on this server.')
    agent.trusted_chain(_IMPLEMENTATION)
    agent.root_owned(_IMPLEMENTATION)
    specification = importlib.util.spec_from_file_location('asdesk_paid_pgadmin_account_sso', _IMPLEMENTATION)
    if specification is None or specification.loader is None:
        raise ValueError('The PostgreSQL account integration could not be loaded.')
    module = importlib.util.module_from_spec(specification)
    specification.loader.exec_module(module)
    _MODULE = module
    return module


def __getattr__(name: str):
    return getattr(_implementation(), name)
