"""Read sysstat archives and the local Netdata Agent API."""
import csv
from datetime import date, timedelta
import http.client
import json
import math
from pathlib import Path
import socket
import stat
import subprocess

FIELDS = (
    (('-u',), {'%idle': 'cpu'}, 'CPU'),
    (('-r',), {'%memused': 'memory'}, None),
    (('-n', 'DEV'), {'rxkB/s': 'rx', 'txkB/s': 'tx'}, 'IFACE'),
)


def activity(output, fields, dimension, day, samples):
    header = []
    for line in output.splitlines():
        if line.startswith('# hostname;'):
            header = line[2:].split(';')
            continue
        values = next(csv.reader([line], delimiter=';'), [])
        if not header or len(values) != len(header):
            continue
        row = dict(zip(header, values))
        stamp = row.get('timestamp', '')
        if not stamp.startswith(day + ' ') or (dimension == 'CPU' and row.get('CPU') not in ('all', '-1')):
            continue
        if dimension == 'IFACE' and (not row.get('IFACE') or row['IFACE'] == 'lo'):
            continue
        for column, metric in fields.items():
            try:
                value = float(row[column])
            except (KeyError, ValueError):
                continue
            if not math.isfinite(value) or value < 0 or (metric in ('cpu', 'memory') and value > 100):
                continue
            sample = samples.setdefault(stamp[:19], {})
            if metric in ('rx', 'tx'):
                sample[metric] = round(sample.get(metric, 0) + value, 3)
            else:
                sample[metric] = round(100 - value if metric == 'cpu' else value, 2)


def history(agent, yesterday=False):
    day = date.today() - timedelta(days=int(yesterday))
    label = day.isoformat()
    if not Path('/usr/bin/sadf').is_file():
        return {'date': label, 'samples': [], 'notice': 'Install sysstat and enable its collection timers to populate SAR history.'}
    directory = Path('/var/log/sa')
    agent.trusted_chain(directory)
    for name in (day.strftime('sa%Y%m%d'), day.strftime('sa%d')):
        path = directory / name
        try:
            info = path.lstat()
        except FileNotFoundError:
            continue
        agent.trusted_chain(path)
        if not stat.S_ISREG(info.st_mode) or info.st_size > 64 * 1024 * 1024:
            raise ValueError('The sysstat archive is not a supported regular file.')
        samples = {}
        for options, fields, dimension in FIELDS:
            result = subprocess.run(['/usr/bin/sadf', '-d', '-t', str(path), '--', *options],
                                    capture_output=True, text=True, timeout=8,
                                    env={'PATH': '/usr/bin:/usr/sbin', 'LC_ALL': 'C'})
            if result.returncode == 0:
                activity(result.stdout, fields, dimension, label, samples)
        if samples:
            return {'date': label, 'samples': [{'time': stamp, **row} for stamp, row in sorted(samples.items())][-1440:]}
    return {'date': label, 'samples': [], 'notice': 'No readable sysstat samples were found for this server date.'}


def netdata_request(path):
    connection = http.client.HTTPConnection('127.0.0.1', 19999, timeout=4)
    try:
        connection.request('GET', path, headers={'Accept': 'application/json'})
        response = connection.getresponse()
        if response.status != 200:
            raise ValueError('Netdata API returned HTTP ' + str(response.status))
        body = response.read(1024 * 1024 + 1)
        if len(body) > 1024 * 1024:
            raise ValueError('Response too large')
        data = json.loads(body)
        if not isinstance(data, dict):
            raise ValueError('Unexpected Netdata response')
        return data
    finally:
        connection.close()


def netdata():
    try:
        info = netdata_request('/api/v1/info')
        if not isinstance(info.get('version'), str):
            raise ValueError('Unexpected Netdata version')
    except (OSError, http.client.HTTPException, ValueError):
        return {'available': False, 'notice': 'Netdata could not be read at 127.0.0.1:19999. Check that the local agent is installed and running.'}

    report = {'available': True, 'version': info['version'][:80],
              'hostname': str(info.get('hostname') or socket.gethostname())[:253], 'cpu': []}
    try:
        data = netdata_request('/api/v1/data?chart=system.cpu&after=-900&points=30&group=average&format=json')
        labels = data['labels']
        if not isinstance(labels, list) or not labels or labels[0] != 'time':
            raise ValueError('Unexpected Netdata chart columns')
        for row in data['data'][:30]:
            if not isinstance(row, list) or len(row) != len(labels) or type(row[0]) is not int:
                continue
            values = [value for label, value in zip(labels[1:], row[1:])
                      if label != 'idle' and type(value) in (int, float) and 0 <= value <= 100]
            if values:
                report['cpu'].append({'timestamp': row[0], 'value': round(sum(values), 2)})
        report['cpu'].sort(key=lambda sample: sample['timestamp'])
    except (OSError, http.client.HTTPException, ValueError, KeyError, TypeError):
        report['notice'] = 'Connected to Netdata. Its CPU chart is unavailable.'
    return report
