#!/usr/bin/env python3
import importlib.util,sys
from pathlib import Path
ROOT=Path('/usr/local/libexec/asdesk-agent')
def load(name):
    path=ROOT/(name+'.py')
    for part in (path,*path.parents):
        info=part.lstat()
        if part.is_symlink() or info.st_uid!=0 or info.st_mode&0o022:raise ValueError('Untrusted inventory module.')
    spec=importlib.util.spec_from_file_location('asdig_inventory_'+name,path);module=importlib.util.module_from_spec(spec);sys.modules[spec.name]=module;spec.loader.exec_module(module);return module
if __name__=='__main__':
    agent=load('agent');agent.root_owned(agent.STATE,True);agent.root_owned(agent.DB_CONFIG,True)
    with agent.queue_lock('Certificate metadata refresh',foreground=True,timeout=120) as acquired:
        if not acquired:raise SystemExit(75)
        worker=load('server_settings').Worker(agent)
        worker.ssl_workspace().inventory(worker,worker.ssl_manager(),probe_mail=False)
        print('Certificate inventory refreshed. No certificates were issued or renewed.')
