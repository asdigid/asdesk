"""Run fixed, read-only diagnostics for the Services workspace."""

from pathlib import Path
import subprocess


COMMANDS = {
    'monit_summary': ('/usr/bin/monit', 'summary'),
    'screen_list': ('/usr/bin/screen', '-c', '/dev/null', '-ls'),
    'shell_uptime': ('/usr/bin/uptime',),
    'shell_disk': ('/usr/bin/df', '-h', '-l'),
    'shell_memory': ('/usr/bin/free', '-h'),
    'shell_vmstat': ('/usr/bin/vmstat',),
    'shell_memory_mib': ('/usr/bin/free', '-m'),
    'shell_interfaces': ('/usr/sbin/ip', 'address', 'show'),
    'shell_ports': ('/usr/bin/ss', '-tulnp'),
    'shell_failed_units': ('/usr/bin/systemctl', '--failed', '--no-pager', '--plain'),
}
OUTPUT_LIMIT = 16 * 1024


def read(action):
    command = COMMANDS[action]
    if not Path(command[0]).is_file():
        return {'notice': f'{Path(command[0]).name} is not installed.', 'output': ''}

    try:
        result = subprocess.run(
            command, capture_output=True, timeout=10, cwd='/',
            env={'PATH': '/usr/sbin:/usr/bin', 'LANG': 'C.UTF-8', 'HOME': '/root', 'USER': 'root'},
        )
    except (OSError, subprocess.TimeoutExpired):
        return {'notice': 'The command could not finish. Check the server and try again.', 'output': ''}

    output = result.stdout + result.stderr
    if action == 'screen_list' and result.returncode == 1 and result.stdout.startswith(b'No Sockets found'):
        notice = 'No root-owned Screen sessions found.'
    elif result.returncode == 0:
        notice = 'Result refreshed.'
    else:
        notice = f'Command exited with code {result.returncode}.'
        if action == 'monit_summary':
            notice += ' Check that Monit is running and its local control interface is enabled.'
    if len(output) > OUTPUT_LIMIT:
        notice += ' Showing the first 16 KiB of output.'

    return {'notice': notice, 'output': output[:OUTPUT_LIMIT].decode('utf-8', errors='replace').strip()}
