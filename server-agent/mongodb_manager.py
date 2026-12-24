"""Compatibility bridge to the separately installed MongoDB paid module."""
import importlib.util
from pathlib import Path

import agent

_IMPLEMENTATION = Path(__file__).with_name('extensions') / 'mongodb_manager.py'
_MODULE = None


class MongoDBModuleUnavailable(ValueError):
    """Raised when a MongoDB operation is requested without its paid module."""


def installed() -> bool:
    return _IMPLEMENTATION.is_file() and not _IMPLEMENTATION.is_symlink()


def _implementation():
    global _MODULE
    if _MODULE is not None:
        return _MODULE
    if not installed():
        raise MongoDBModuleUnavailable('The MongoDB module is not installed on this server.')
    agent.trusted_chain(_IMPLEMENTATION)
    agent.root_owned(_IMPLEMENTATION)
    specification = importlib.util.spec_from_file_location('asdesk_paid_mongodb_manager', _IMPLEMENTATION)
    if specification is None or specification.loader is None:
        raise MongoDBModuleUnavailable('The MongoDB module could not be loaded.')
    module = importlib.util.module_from_spec(specification)
    specification.loader.exec_module(module)
    _MODULE = module
    return module


def __getattr__(name: str):
    return getattr(_implementation(), name)
