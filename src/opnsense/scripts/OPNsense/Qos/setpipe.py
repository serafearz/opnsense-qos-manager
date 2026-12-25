#!/usr/local/bin/python3
"""Set one pipe's bandwidth by hand (configd: qos pipe <pipe> <kbit> <line> <down|up>).

Copyright (c) 2026 os-qos-manager contributors
SPDX-License-Identifier: BSD-2-Clause

Also stores the rate in the adaptive state of that line, so turning
adaptive mode back on continues from the manual value.
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import qoslib  # noqa: E402

if len(sys.argv) != 5 or not sys.argv[1].isdigit() or not sys.argv[2].isdigit() \
        or not qoslib.NAME_RE.match(sys.argv[3]) or sys.argv[4] not in ('down', 'up'):
    print('usage: setpipe.py <pipe> <kbit> <line> <down|up>')
    sys.exit(2)
pipe, kbit, line, direction = int(sys.argv[1]), int(sys.argv[2]), sys.argv[3], sys.argv[4]
known = {str(ln.get('pipe_down')) for ln in qoslib.load_runtime()['lines']} | \
    {str(ln.get('pipe_up')) for ln in qoslib.load_runtime()['lines']}
if str(pipe) not in known:
    print('pipe %d does not belong to a configured line' % pipe)
    sys.exit(1)
try:
    ok = qoslib.set_pipe(pipe, kbit)
except ValueError as exc:
    print(str(exc))
    sys.exit(1)
if not ok:
    print('dnctl failed')
    sys.exit(1)
state_dir = qoslib.STATE_DIR + '/adaptive'
os.makedirs(state_dir, exist_ok=True)
path = os.path.join(state_dir, line + '.json')
state = qoslib.read_json(path, {}) or {}
if 'down' in state:
    state[direction] = kbit
    qoslib.write_json_atomic(path, state)
qoslib.log('qos_adaptive', 'manual rate %s %s = %d Kbit/s (pipe %d)' % (line, direction, kbit, pipe))
print('OK')
