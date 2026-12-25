#!/usr/local/bin/python3
"""Daemon state and live pipe rates as JSON (configd: qos status).

Copyright (c) 2026 os-qos-manager contributors
SPDX-License-Identifier: BSD-2-Clause
"""
import json
import os
import re
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import qoslib  # noqa: E402


def running(pidfile):
    try:
        with open(pidfile) as fh:
            pid = int(fh.read().strip())
        os.kill(pid, 0)
        return True
    except (OSError, ValueError):
        return False


def pipes():
    rates = {}
    for m in re.finditer(r'^0*(\d+):\s+([0-9.]+) ([KMG]?)bit/s', qoslib.run('/sbin/dnctl', 'pipe', 'show'), re.M):
        mult = {'': 0.001, 'K': 1, 'M': 1000, 'G': 1000000}[m.group(3)]
        rates[m.group(1)] = int(float(m.group(2)) * mult)
    return rates


if len(sys.argv) == 3 and sys.argv[1] == 'enabled':
    # used by service.sh: is this daemon switched on in the settings?
    rt = qoslib.load_runtime(regenerate=False)
    if sys.argv[2] == 'adaptive':
        on = str(rt['general'].get('adaptive_enabled')) == '1' and any(ln.get('adaptive') for ln in rt['lines'])
    elif sys.argv[2] == 'overflow':
        on = str(rt['overflow'].get('enabled')) == '1'
    else:
        on = False
    print('YES' if on else 'NO')
    sys.exit(0)

print(json.dumps({
    'adaptive_running': running('/var/run/qos_adaptive.pid'),
    'overflow_running': running('/var/run/qos_overflow.pid'),
    'pipes': pipes(),
    'last_attempt': (open(qoslib.STATE_DIR + '/last_attempt').read().strip()
                     if os.path.exists(qoslib.STATE_DIR + '/last_attempt') else 'never'),
}))
