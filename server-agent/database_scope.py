"""Database request authorization adapter."""
import importlib.util
import sys
from pathlib import Path


_WORKSPACE_SCOPE = None


def _workspace_scope(agent):
    global _WORKSPACE_SCOPE
    if _WORKSPACE_SCOPE is not None:
        return _WORKSPACE_SCOPE

    path = Path(__file__).with_name('workspace_scope.py')
    agent.trusted_chain(path)
    agent.root_owned(path)
    specification = importlib.util.spec_from_file_location('asdesk_database_workspace_scope', path)
    if specification is None or specification.loader is None:
        raise ValueError('Database authorization is unavailable.')
    module = importlib.util.module_from_spec(specification)
    sys.modules[specification.name] = module
    specification.loader.exec_module(module)
    _WORKSPACE_SCOPE = module

    return module


def authorized_actor(agent, actor, account_id, *, client_only=False):
    return _workspace_scope(agent).authorized_actor(agent, actor, account_id, client_only=client_only)
