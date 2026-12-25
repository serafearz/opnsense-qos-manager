#!/usr/local/bin/python3
"""Device-level overflow for QoS Manager.

Copyright (c) 2026 os-qos-manager contributors
SPDX-License-Identifier: BSD-2-Clause

When the watched line stays saturated, the heaviest device on it is moved
to the overflow gateway as a whole:

  * its address goes into the pf table QOS_OVERFLOW_DEVICES (an "external"
    alias used by one floating rule that routes the table's members out the
    overflow gateway), then
  * that device's internet states are killed, so all of its connections
    reconnect through the overflow gateway together. A short rebuffer, never
    one device on two public addresses at once (signed-URL video CDNs drop
    quality when that happens).

A moved device returns once it has been idle long enough, never mid-stream.
Only the CARP master (or a standalone firewall) acts; a backup node idles.

Optional throttle awareness: with a probe URL set, the monitor now and then
downloads from it through the watched line to learn what the line really
delivers; when that is far below the shaper pipe, saturation is judged
against the measured capacity instead.

usage: overflow_monitor.py [run] | release-all | move <ip> | release <ip>
"""
import ipaddress
import json
import os
import re
import subprocess
import sys
import time
import xml.etree.ElementTree as ET

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import qoslib  # noqa: E402

IDENT = 'qos_overflow'
STATE_DIR = qoslib.STATE_DIR
MEMBERS_FILE = STATE_DIR + '/overflow_members.json'
STATUS_LOG = STATE_DIR + '/overflow_state.log'
TABLE = 'QOS_OVERFLOW_DEVICES'
INTERVAL = 5
PROBE_STREAMS = 2
PROBE_MAXTIME = 8

STATE_RE = re.compile(r'^\S+\s+\S+\s+([0-9.]+):\d+\s+\(([0-9.]+):\d+\)\s+->')
BYTES_RE = re.compile(r'(\d+):(\d+) bytes')


def log(msg):
    qoslib.log(IDENT, msg)


def pfctl(*args):
    return qoslib.run('/sbin/pfctl', *args)


def table_members():
    return {ln.strip() for ln in pfctl('-t', TABLE, '-T', 'show').splitlines() if qoslib.is_ipv4(ln.strip())}


def load_members():
    data = qoslib.read_json(MEMBERS_FILE, {})
    return data if isinstance(data, dict) else {}


def save_members(members):
    qoslib.write_json_atomic(MEMBERS_FILE, members, 0o600)


def status_line(text):
    lines = []
    try:
        with open(STATUS_LOG) as fh:
            lines = fh.read().splitlines()[-199:]
    except OSError:
        pass
    lines.append('%s %s' % (time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime()), text))
    tmp = STATUS_LOG + '.tmp'
    with open(tmp, 'w') as fh:
        fh.write('\n'.join(lines) + '\n')
    os.replace(tmp, STATUS_LOG)


def kill_wan_states(ip):
    """Drop only this device's internet connections; LAN sessions survive."""
    if not qoslib.is_ipv4(ip):
        return 0
    dests = set()
    for line in pfctl('-s', 'state').splitlines():
        if '(%s:' % ip not in line and ' %s:' % ip not in line:
            continue
        for addr in re.findall(r'([0-9]+\.[0-9]+\.[0-9]+\.[0-9]+):\d+', line):
            try:
                if ipaddress.IPv4Address(addr).is_global:
                    dests.add(addr)
            except ValueError:
                continue
    for d in dests:
        pfctl('-k', ip, '-k', d)
    return len(dests)


def per_device_bytes(line_addrs):
    """Bytes per LAN source over the states translated to the watched line's addresses."""
    totals = {}
    lines = pfctl('-s', 'state', '-v').splitlines()
    for i, text in enumerate(lines):
        m = STATE_RE.match(text)
        if m and m.group(1) in line_addrs:
            for j in range(i + 1, min(i + 3, len(lines))):
                b = BYTES_RE.search(lines[j])
                if b:
                    totals[m.group(2)] = totals.get(m.group(2), 0) + int(b.group(1)) + int(b.group(2))
                    break
    return totals


def device_bytes_any(ip):
    total = 0
    lines = pfctl('-s', 'state', '-v').splitlines()
    for idx, text in enumerate(lines):
        if '(%s:' % ip in text or ' %s:' % ip in text:
            for j in range(idx + 1, min(idx + 3, len(lines))):
                b = BYTES_RE.search(lines[j])
                if b:
                    total += int(b.group(1)) + int(b.group(2))
                    break
    return total


def pinned_elsewhere(follow):
    """Devices with an explicit gateway rule to something that does not follow the default."""
    pinned = set()
    try:
        root = ET.parse('/conf/config.xml').getroot()
    except (OSError, ET.ParseError):
        return pinned
    for r in root.iter('rule'):
        src, gw = (r.findtext('source_net') or ''), (r.findtext('gateway') or '')
        if gw and r.findtext('enabled') == '1' and gw not in follow and qoslib.is_ipv4(src):
            pinned.add(src)
    return pinned


def probe_capacity(line, url):
    """Download from url over the line for a few seconds; Kbit/s the interface received."""
    src = qoslib.source_address(line)
    dev = line.get('if')
    b0, t0 = qoslib.iface_bytes(dev), time.time()
    if not src or not b0 or not re.match(r'^https?://', url or ''):
        return None
    procs = [subprocess.Popen(['/usr/local/bin/curl', '-s', '-o', '/dev/null', '-m', str(PROBE_MAXTIME),
                               '--interface', src, '--url', url],
                              stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL) for _ in range(PROBE_STREAMS)]
    for p in procs:
        try:
            p.wait(timeout=PROBE_MAXTIME + 5)
        except subprocess.TimeoutExpired:
            p.kill()
    b1, dt = qoslib.iface_bytes(dev), time.time() - t0
    if not b1 or dt < 1:
        return None
    return (b1[0] - b0[0]) * 8 / dt / 1000


def find_line(rt, name):
    for line in rt['lines']:
        if line.get('name') == name:
            return line
    return None


def release_all():
    for ip in table_members():
        pfctl('-t', TABLE, '-T', 'delete', ip)
        n = kill_wan_states(ip)
        log('%s returned to its normal path as a whole (%d internet destinations reconnected; monitor disabled)' % (ip, n))
    try:
        os.unlink(MEMBERS_FILE)
    except OSError:
        pass


def main():
    os.makedirs(STATE_DIR, exist_ok=True)
    rt = qoslib.load_runtime()
    mtime = os.path.getmtime(qoslib.RUNTIME_FILE) if os.path.exists(qoslib.RUNTIME_FILE) else 0
    high = low = 0
    last_move = last_status = last_probe = 0
    prev_line = prev_target = None
    cap_kbit, throttled = None, False
    members = load_members()
    log('overflow monitor started')

    while True:
        if os.path.exists(qoslib.RUNTIME_FILE) and os.path.getmtime(qoslib.RUNTIME_FILE) != mtime:
            mtime = os.path.getmtime(qoslib.RUNTIME_FILE)
            rt = qoslib.load_runtime(regenerate=False)
        o = rt['overflow']
        line = find_line(rt, o.get('line', ''))
        target = find_line(rt, o.get('target_line', ''))
        if str(o.get('enabled')) != '1' or line is None or qoslib.carp_role() == 'backup':
            prev_line = prev_target = None
            time.sleep(INTERVAL)
            continue

        g = lambda k, d: qoslib.as_int(o.get(k), d)  # noqa: E731
        need_ticks = max(1, g('sustain_seconds', 30) // INTERVAL)
        now = time.time()
        dcap = qoslib.pipe_kbit(line.get('pipe_down')) if line.get('pipe_down') else 0
        probe_url = o.get('probe_url') or ''
        every = g('probe_every_throttled', 600) if throttled else g('probe_every', 1800)
        if probe_url and dcap and now - last_probe >= every:
            measured = probe_capacity(line, probe_url)
            last_probe = time.time()
            if measured:
                was, cap_kbit = throttled, measured
                throttled = measured < dcap * g('throttle_ratio_pct', 50) / 100
                if throttled != was:
                    log('%s %s: measured %.1f Mbit/s (shaper pipe %.0f Mbit/s)'
                        % (line['name'], 'THROTTLED' if throttled else 'recovered', measured / 1000, dcap / 1000))
            prev_line = prev_target = None  # the probe's own bytes are not load
            time.sleep(INTERVAL)
            continue

        cur_line = qoslib.iface_bytes(line.get('if'))
        cur_target = qoslib.iface_bytes(target.get('if')) if target else None
        ucap = qoslib.pipe_kbit(line.get('pipe_up')) if line.get('pipe_up') else 0
        tcap = qoslib.pipe_kbit(target.get('pipe_down')) if target and target.get('pipe_down') else 0
        eff_dcap = min(dcap, cap_kbit) if (throttled and cap_kbit and dcap) else dcap
        high_pct = g('high_pct_throttled', 70) if throttled else g('high_pct', 85)
        if prev_line and cur_line and eff_dcap:
            rx = (cur_line[0] - prev_line[0]) * 8 / INTERVAL / 1000
            tx = (cur_line[1] - prev_line[1]) * 8 / INTERVAL / 1000
            pct = max(rx * 100 / eff_dcap, (tx * 100 / ucap) if ucap else 0)
            if target and prev_target and cur_target and tcap:
                target_pct = (cur_target[0] - prev_target[0]) * 8 / INTERVAL / 1000 * 100 / tcap
            else:
                target_pct = 0  # no overflow line configured: no headroom check

            if pct >= high_pct:
                high, low = high + 1, 0
            elif pct <= g('low_pct', 60):
                low, high = low + 1, 0
            else:
                high = low = 0

            if high >= need_ticks and now - last_move >= g('cooldown_seconds', 60) and target_pct < g('target_max_pct', 70):
                addrs = qoslib.iface_addrs(line.get('if'))
                first = per_device_bytes(addrs)
                time.sleep(INTERVAL)
                second = per_device_bytes(addrs)
                rates = {ip: (second.get(ip, 0) - first.get(ip, 0)) * 8 / INTERVAL / 1000 for ip in second}
                exclude = set(o.get('infrastructure') or []) | set(o.get('exclude') or []) \
                    | pinned_elsewhere(set(o.get('follow_gateways') or [])) | table_members()
                candidates = sorted(((r, ip) for ip, r in rates.items()
                                     if ip not in exclude and r >= g('min_device_kbps', 3000)
                                     and qoslib.is_ipv4(ip) and ipaddress.IPv4Address(ip).is_private), reverse=True)
                if candidates:
                    rate, ip = candidates[0]
                    pfctl('-t', TABLE, '-T', 'add', ip)
                    kill_wan_states(ip)
                    members[ip] = {'moved_at': now, 'idle_since': None, 'bytes': 0}
                    save_members(members)
                    log('%s at %.0f%% for %ds -- moved %s (%.1f Mbit/s) to the overflow gateway as a whole (overflow line at %.0f%%)'
                        % (line['name'], pct, need_ticks * INTERVAL, ip, rate / 1000, target_pct))
                    last_move = now
                high = 0

            if members and now - last_status >= 60:
                current = table_members()
                for ip in list(members):
                    if ip not in current:
                        members.pop(ip)
                        continue
                    b = device_bytes_any(ip)
                    m = members[ip]
                    rate = max(0, b - m.get('bytes', 0)) * 8 / max(1, now - m.get('checked', now - 60)) / 1000
                    m.update(bytes=b, checked=now)
                    if rate < g('idle_kbps', 200):
                        m['idle_since'] = m.get('idle_since') or now
                        if now - m['idle_since'] >= g('idle_seconds', 600):
                            pfctl('-t', TABLE, '-T', 'delete', ip)
                            kill_wan_states(ip)
                            members.pop(ip)
                            log('%s idle for %d min -- returned to its normal path as a whole' % (ip, g('idle_seconds', 600) // 60))
                    else:
                        m['idle_since'] = None
                save_members(members)

            if now - last_status >= 60:
                # key names kept from 1.x: wewan_pct is the overflow line's load
                status_line('pct=%.0f rx_kbps=%.0f tx_kbps=%.0f wewan_pct=%.0f cap_kbps=%.0f throttled=%d moved=%s'
                            % (pct, rx, tx, target_pct, cap_kbit or 0, int(throttled), ','.join(sorted(members)) or '-'))
                last_status = now

        prev_line, prev_target = cur_line, cur_target
        time.sleep(INTERVAL)


if __name__ == '__main__':
    args = sys.argv[1:]
    if args == ['release-all']:
        release_all()
        print('OK')
        sys.exit(0)
    if len(args) == 2 and args[0] in ('move', 'release'):
        if not qoslib.is_ipv4(args[1]):
            print(json.dumps({'error': 'not an IPv4 address'}))
            sys.exit(2)
        ip = str(ipaddress.IPv4Address(args[1]))
        members = load_members()
        if args[0] == 'move':
            pfctl('-t', TABLE, '-T', 'add', ip)
            members[ip] = {'moved_at': time.time(), 'idle_since': None, 'bytes': 0}
        else:
            pfctl('-t', TABLE, '-T', 'delete', ip)
            members.pop(ip, None)
        save_members(members)
        n = kill_wan_states(ip)
        log('manual %s %s (%d internet destinations reconnected)' % (args[0], ip, n))
        print('%s %s: %d internet destinations reconnected' % (args[0], ip, n))
        sys.exit(0)
    if args not in ([], ['run']):
        sys.stderr.write('usage: overflow_monitor.py [run] | release-all | move <ip> | release <ip>\n')
        sys.exit(2)
    try:
        main()
    except KeyboardInterrupt:
        sys.exit(0)
