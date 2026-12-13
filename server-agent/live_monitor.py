"""Read-only Linux metrics for the ASDIG monitoring workspace."""
from collections import Counter
from datetime import datetime, timezone
import json
from pathlib import Path
import subprocess
import time


def counters():
    cpu = list(map(int, Path('/proc/stat').read_text().splitlines()[0].split()[1:9]))
    network = {}
    for line in Path('/proc/net/dev').read_text().splitlines()[2:]:
        name, values = line.rsplit(':', 1)
        fields = values.split()
        network[name.strip()] = (int(fields[0]), int(fields[8]))
    return cpu, network


def run(args):
    return subprocess.run(args, capture_output=True, text=True, check=True, timeout=8,
                          env={'PATH': '/usr/bin:/usr/sbin', 'LC_ALL': 'C'}).stdout


def collect(worker):
    start = time.monotonic()
    previous_cpu, previous_network = counters()
    time.sleep(0.5)
    cpu, network = counters()
    interval = time.monotonic() - start
    ticks = [current - previous for current, previous in zip(cpu, previous_cpu)]
    total = sum(ticks)
    memory = {}
    for line in Path('/proc/meminfo').read_text().splitlines():
        key, value = line.split(':', 1)
        if key in ('MemTotal', 'MemAvailable', 'SwapTotal', 'SwapFree'):
            memory[key] = int(value.split()[0]) * 1024

    result = {
        'checked_at': datetime.now(timezone.utc).isoformat(timespec='seconds'),
        'uptime': int(float(Path('/proc/uptime').read_text().split()[0])),
        'load': Path('/proc/loadavg').read_text().split()[:3],
        'cpu': round(100 * (total - ticks[3] - ticks[4]) / total, 1) if total > 0 else None,
        'memory': memory,
        'interfaces': [
            {'name': name, 'rx': rx, 'tx': tx,
             'rx_rate': round((rx - previous_network[name][0]) / interval)
             if name in previous_network and rx >= previous_network[name][0] else None,
             'tx_rate': round((tx - previous_network[name][1]) / interval)
             if name in previous_network and tx >= previous_network[name][1] else None}
            for name, (rx, tx) in sorted(network.items())
        ],
    }

    try:
        listeners = [line.split() for line in run(['/usr/bin/ss', '-H', '-lntu']).splitlines()]
        result['listeners'] = [{'protocol': row[0], 'state': row[1], 'address': row[4]} for row in listeners[:200]]
        result['listener_count'] = len(listeners)
        states = (line.split()[0] for line in run(['/usr/bin/ss', '-H', '-tan']).splitlines() if line.strip())
        result['connections'] = dict(sorted(Counter(state for state in states if state != 'LISTEN').items()))
    except (OSError, subprocess.SubprocessError, IndexError):
        result['network_error'] = 'Socket data is unavailable.'

    try:
        rows = run(['/usr/bin/ps', '-eo', 'pid=,user:32=,pcpu=,pmem=,rss=,comm=']).splitlines()
        processes = []
        for line in rows:
            pid, user, cpu, memory, rss, name = line.split(None, 5)
            processes.append({'pid': int(pid), 'user': user, 'cpu': float(cpu),
                              'memory': float(memory), 'rss': int(rss) * 1024, 'name': name})
        top_cpu = sorted(processes, key=lambda row: row['cpu'], reverse=True)[:50]
        top_memory = sorted(processes, key=lambda row: row['rss'], reverse=True)[:50]
        result['processes'] = list({row['pid']: row for row in top_cpu + top_memory}.values())
        result['process_count'] = len(processes)
    except (OSError, subprocess.SubprocessError, ValueError):
        result['process_error'] = 'Process data is unavailable.'

    try:
        result['services'] = worker.service_monitor().inventory()['services']
    except (OSError, subprocess.SubprocessError, ValueError):
        result['service_error'] = 'Systemd service status is unavailable.'
    return result


def publish(worker):
    snapshot = worker.a.sql_text(json.dumps(collect(worker)))
    worker.a.sql("UPDATE server_settings_states SET facts=JSON_SET(facts,'$.live_monitor',JSON_EXTRACT("
                 + snapshot + ",'$')) WHERE id=1")
