#!/usr/local/bin/python3
"""Adaptive shaper: tune each line's download/upload pipe from live latency.

Copyright (c) 2026 os-qos-manager contributors
SPDX-License-Identifier: BSD-2-Clause

Every interval, for every enabled line with "adaptive" set:
  * read the interface byte counters to see whether a direction is loaded,
  * ping the line's ping target from the line's own address (median of 3),
  * compare with the idle baseline (lowest RTT seen while the line was idle),
  * cut a loaded direction when latency rises, climb back slowly while it
    stays low, always within the line's minimum and maximum.

When the kernel pipe rate differs from what this daemon last set (reboot,
shaper reload, manual change), the live rate is adopted, or corrected when
it is outside the line's limits. On a CARP backup node the daemon idles.

usage: adaptive_shaper.py run | once | status
"""
import os
import sys
import time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import qoslib  # noqa: E402

IDENT = 'qos_adaptive'
STATE_DIR = qoslib.STATE_DIR + '/adaptive'


def probe_rtt(src, dst):
    """Median of up to three single pings from src to dst, in ms (None when all fail)."""
    if not qoslib.is_ipv4(src) or not qoslib.is_ipv4(dst):
        return None
    samples = []
    for _ in range(3):
        out = qoslib.run('/sbin/ping', '-S', src, '-c', '1', '-W', '1000', dst, timeout=3)
        for part in out.split():
            if part.startswith('time='):
                try:
                    samples.append(float(part[5:]))
                except ValueError:
                    pass
    if not samples:
        return None
    samples.sort()
    return samples[(len(samples) - 1) // 2]


def clamp(value, low, high):
    return max(low, min(high, value))


class Line:
    def __init__(self, cfg):
        self.cfg = cfg
        self.name = cfg['name']
        self.path = os.path.join(STATE_DIR, self.name + '.json')

    def limits(self):
        c = self.cfg
        return (qoslib.as_int(c.get('min_down'), 1000), qoslib.as_int(c.get('max_down'), 10000),
                qoslib.as_int(c.get('min_up'), 500), qoslib.as_int(c.get('max_up'), 2000))

    def load_state(self):
        s = qoslib.read_json(self.path, None)
        if not isinstance(s, dict) or 'down' not in s:
            min_down, max_down, min_up, max_up = self.limits()
            down = qoslib.pipe_kbit(self.cfg['pipe_down']) or max_down
            up = qoslib.pipe_kbit(self.cfg['pipe_up']) or max_up
            counters = qoslib.iface_bytes(self.cfg.get('if')) or (0, 0)
            rtt = probe_rtt(qoslib.source_address(self.cfg), self.cfg.get('ping_target'))
            s = {'down': clamp(down, min_down, max_down), 'up': clamp(up, min_up, max_up),
                 'base': rtt if rtt is not None else 50.0, 'good_down': 0, 'good_up': 0,
                 'prev_in': counters[0], 'prev_out': counters[1], 'hold_down': 0, 'hold_up': 0}
        return s

    def save_state(self, s):
        qoslib.write_json_atomic(self.path, s)


def reconcile(line, s, key, pipe, low, high):
    """Adopt the live pipe rate when it changed behind our back, correcting it when out of range."""
    live = qoslib.pipe_kbit(pipe)
    if not live or live == s[key]:
        return
    fixed = clamp(live, low, high)
    direction = 'download' if key == 'down' else 'upload'
    if fixed != live:
        qoslib.log(IDENT, '%s RECONCILE %s: live=%dKbit/s outside [%d,%d], correcting to %dKbit/s'
                   % (line.name, direction, live, low, high, fixed))
        qoslib.set_pipe(pipe, fixed)
    else:
        qoslib.log(IDENT, '%s RECONCILE %s: live=%dKbit/s saved=%dKbit/s, adopting live value'
                   % (line.name, direction, live, s[key]))
    s[key] = fixed


def tune(line, g, interval):
    c = line.cfg
    min_down, max_down, min_up, max_up = line.limits()
    s = line.load_state()
    reconcile(line, s, 'down', c['pipe_down'], min_down, max_down)
    reconcile(line, s, 'up', c['pipe_up'], min_up, max_up)

    counters = qoslib.iface_bytes(c.get('if'))
    now_in, now_out = counters if counters else (s['prev_in'], s['prev_out'])
    rx = max(0, (now_in - s['prev_in']) * 8 // (interval * 1000))
    tx = max(0, (now_out - s['prev_out']) * 8 // (interval * 1000))
    load_pct = qoslib.as_int(g.get('adaptive_load_pct'), 55)
    rx_loaded = rx >= s['down'] * load_pct // 100
    tx_loaded = tx >= s['up'] * load_pct // 100

    old_down, old_up = s['down'], s['up']
    down, up = old_down, old_up
    rtt = probe_rtt(qoslib.source_address(c), c.get('ping_target'))
    severe = qoslib.as_int(g.get('adaptive_severe_ms'), 25)
    moderate = qoslib.as_int(g.get('adaptive_moderate_ms'), 10)
    up_moderate = qoslib.as_int(g.get('adaptive_upload_moderate_ms'), 10)
    recover = qoslib.as_int(g.get('adaptive_recover_ms'), 8)
    hold = qoslib.as_int(g.get('adaptive_hold_cycles'), 3)
    good_cycles = qoslib.as_int(g.get('adaptive_good_cycles'), 10)

    if rtt is None:
        # probe lost: back off a loaded direction
        if rx_loaded:
            down = down * 80 // 100
        if tx_loaded:
            up = up * 80 // 100
        s['good_down'] = s['good_up'] = 0
        reason = 'probe-loss'
    else:
        if not rx_loaded and not tx_loaded and rtt < s['base']:
            s['base'] = rtt
        delta = int(round(rtt - s['base']))
        reason = 'delta=%dms rx=%dk tx=%dk' % (delta, rx, tx)
        if delta >= severe:
            if rx_loaded:
                down = down * 80 // 100
            if tx_loaded:
                up = up * 80 // 100
            s['good_down'] = s['good_up'] = 0
        elif delta >= moderate:
            # after a moderate cut the queue behind the modem needs a few
            # seconds to drain: cut a direction at most once per hold period
            if rx_loaded and s['hold_down'] == 0:
                down = down * 90 // 100
                s['hold_down'] = hold
            if delta >= up_moderate and tx_loaded and s['hold_up'] == 0:
                up = up * 90 // 100
                s['hold_up'] = hold
            s['good_down'] = s['good_up'] = 0
        elif delta <= recover:
            # climbing while quiet is safe: nothing fills the extra room yet
            s['good_down'] += 1
            if s['good_down'] >= good_cycles:
                down += qoslib.as_int(g.get('adaptive_step_down_kbit'), 2000)
                s['good_down'] = 0
            s['good_up'] += 1
            if s['good_up'] >= good_cycles:
                up += qoslib.as_int(g.get('adaptive_step_up_kbit'), 200)
                s['good_up'] = 0
        else:
            s['good_down'] = s['good_up'] = 0

    if s['hold_down'] > 0 and down == old_down:
        s['hold_down'] -= 1
    if s['hold_up'] > 0 and up == old_up:
        s['hold_up'] -= 1
    down = clamp(down, min_down, max_down)
    up = clamp(up, min_up, max_up)
    if down != old_down:
        qoslib.set_pipe(c['pipe_down'], down)
        qoslib.log(IDENT, '%s download %d->%d Kbit/s %s' % (line.name, old_down, down, reason))
    if up != old_up:
        qoslib.set_pipe(c['pipe_up'], up)
        qoslib.log(IDENT, '%s upload %d->%d Kbit/s %s' % (line.name, old_up, up, reason))
    s.update(down=down, up=up, prev_in=now_in, prev_out=now_out)
    line.save_state(s)


def adaptive_lines(rt):
    out = []
    for cfg in rt['lines']:
        if not cfg.get('adaptive') or not cfg.get('enabled', True):
            continue
        if not cfg.get('pipe_down') or not cfg.get('pipe_up'):
            continue
        out.append(Line(cfg))
    return out


def main(mode):
    os.makedirs(STATE_DIR, exist_ok=True)
    if mode == 'status':
        for name in sorted(os.listdir(STATE_DIR)):
            if name.endswith('.json'):
                s = qoslib.read_json(os.path.join(STATE_DIR, name), {}) or {}
                print('%s: down=%s up=%s base=%s' % (name[:-5], s.get('down'), s.get('up'), s.get('base')))
        return 0
    rt = qoslib.load_runtime()
    mtime = os.path.getmtime(qoslib.RUNTIME_FILE) if os.path.exists(qoslib.RUNTIME_FILE) else 0
    lines = adaptive_lines(rt)
    interval = max(1, qoslib.as_int(rt['general'].get('adaptive_interval'), 1))
    if mode == 'once':
        time.sleep(interval)
        for line in lines:
            tune(line, rt['general'], interval)
        return 0
    qoslib.log(IDENT, 'controller started for: %s' % (', '.join(ln.name for ln in lines) or 'no adaptive lines'))
    role, role_checked = qoslib.carp_role(), time.time()
    while True:
        time.sleep(interval)
        now = time.time()
        if now - role_checked >= 10:
            new_role = qoslib.carp_role()
            if new_role != role:
                qoslib.log(IDENT, 'CARP role %s -> %s' % (role, new_role))
                role = new_role
                for line in lines:  # counters are stale after idling
                    try:
                        os.unlink(line.path)
                    except OSError:
                        pass
            role_checked = now
            new_mtime = os.path.getmtime(qoslib.RUNTIME_FILE) if os.path.exists(qoslib.RUNTIME_FILE) else 0
            if new_mtime != mtime:
                mtime = new_mtime
                rt = qoslib.load_runtime(regenerate=False)
                lines = adaptive_lines(rt)
                interval = max(1, qoslib.as_int(rt['general'].get('adaptive_interval'), 1))
                qoslib.log(IDENT, 'settings reloaded: %s' % (', '.join(ln.name for ln in lines) or 'no adaptive lines'))
        if role == 'backup':
            continue
        for line in lines:
            try:
                tune(line, rt['general'], interval)
            except (OSError, ValueError, KeyError) as exc:
                qoslib.log(IDENT, '%s: cycle failed: %s' % (line.name, exc))


if __name__ == '__main__':
    arg = sys.argv[1] if len(sys.argv) > 1 else 'run'
    if arg not in ('run', 'once', 'status'):
        sys.stderr.write('usage: adaptive_shaper.py run|once|status\n')
        sys.exit(2)
    try:
        sys.exit(main(arg))
    except KeyboardInterrupt:
        sys.exit(0)
