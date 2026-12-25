#!/usr/local/bin/python3
"""Bufferbloat, speed and upload tests per line.

Copyright (c) 2026 os-qos-manager contributors
SPDX-License-Identifier: BSD-2-Clause

Firewall-originated test traffic is pinned to the tested line: temporary
host routes through the line's gateway for every host the test contacts
(only routes this run added are removed again), curl --resolve so curl uses
exactly those addresses, and the line's own address as source when it has
one. Note: these host routes apply to the whole firewall for the few
seconds of the test.

usage: nettest.py <line name|all|wangrp> <bufferbloat|speedtest|upload>
Prints one JSON object and appends it to /var/db/qos/<mode>_history.jsonl.
"""
import json
import os
import signal
import socket
import subprocess
import sys
import tempfile
import threading
import time
from urllib.parse import urlparse

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import qoslib  # noqa: E402

IDENT = 'qos_nettest'
CURL = '/usr/local/bin/curl'
MODES = ('bufferbloat', 'speedtest', 'upload')
UPLOAD_STREAMS = 3
UPLOAD_STREAM_MB = 12
UPLOAD_SECONDS = 10
SPEED_UPLOAD_MB = 5

_pinned = []


def unpin_all(*_args):
    while _pinned:
        qoslib.run('/sbin/route', '-n', 'delete', '-host', _pinned.pop())
    if _args:
        sys.exit(1)


def resolve4(host):
    if qoslib.is_ipv4(host):
        return host
    try:
        for info in socket.getaddrinfo(host, None, socket.AF_INET, socket.SOCK_STREAM):
            return info[4][0]
    except (socket.gaierror, UnicodeError):
        return None
    return None


def host_route_gateway(ip):
    """Gateway of an existing host route to ip, or None when there is none."""
    out = qoslib.run('/sbin/route', '-n', 'get', ip)
    dest = gw = None
    for row in out.splitlines():
        row = row.strip()
        if row.startswith('destination:'):
            dest = row.split(':', 1)[1].strip()
        elif row.startswith('gateway:'):
            gw = row.split(':', 1)[1].strip()
    return gw if dest == ip else None


class Pin:
    """Route the test's hosts through the line's gateway for the duration of a test."""

    def __init__(self, line, hosts):
        self.resolve = []
        self.warnings = []
        gw = qoslib.gateway_address(line)
        for host, ports in hosts:
            if not host:
                continue
            ip = resolve4(host)
            if not ip:
                self.warnings.append('could not resolve %s' % host)
                continue
            if not qoslib.is_ipv4(host):
                for port in ports:
                    self.resolve += ['--resolve', '%s:%d:%s' % (host, port, ip)]
            if not gw:
                continue
            existing = host_route_gateway(ip)
            if existing is not None:
                if existing != gw:
                    self.warnings.append('%s already routed via %s' % (ip, existing))
                continue
            out = subprocess.run(['/sbin/route', '-n', 'add', '-host', ip, gw], capture_output=True, text=True)
            if out.returncode == 0:
                _pinned.append(ip)

    def __enter__(self):
        return self

    def __exit__(self, *exc):
        unpin_all()


def ping_rtt(src, target, count=5):
    samples = []
    for _ in range(count):
        cmd = ['/sbin/ping', '-c', '1', '-W', '1000']
        if src:
            cmd += ['-S', src]
        out = qoslib.run(*(cmd + [target]), timeout=3)
        for part in out.split():
            if part.startswith('time='):
                try:
                    samples.append(float(part[5:]))
                except ValueError:
                    pass
    if not samples:
        return None
    samples.sort()
    return round(samples[(len(samples) - 1) // 2], 3)


def grade_for_delta(d):
    for limit, grade in ((5, 'A+'), (30, 'A'), (60, 'B'), (200, 'C'), (400, 'D')):
        if d < limit:
            return grade
    return 'F'


def curl_base(src, pin):
    cmd = [CURL, '-s', '-L', '-o', '/dev/null']
    if src:
        cmd += ['--interface', src]
    return cmd + pin.resolve


def curl_rate(cmd, var):
    out = qoslib.run(*(cmd + ['-w', '%%{%s}' % var]), timeout=120).strip()
    try:
        return float(out)
    except ValueError:
        return 0.0


def mbps(bytes_per_second, digits=1):
    return round(bytes_per_second * 8 / 1000000, digits)


def random_file(megabytes):
    fd, path = tempfile.mkstemp(prefix='qos_nettest_')
    with os.fdopen(fd, 'wb') as fh:
        for _ in range(megabytes):
            fh.write(os.urandom(1024 * 1024))
    return path


def test_hosts(nt, line):
    hosts = []
    for url in (nt.get('download_url'), nt.get('upload_url')):
        u = urlparse(url or '')
        if u.hostname:
            hosts.append((u.hostname, [u.port] if u.port else [80, 443]))
    hosts.append((line.get('ping_target') or '1.1.1.1', []))
    return hosts


def bufferbloat(line, nt):
    name, target = line['name'], line.get('ping_target') or '1.1.1.1'
    secs = qoslib.as_int(nt.get('load_seconds'), 8)
    with Pin(line, test_hosts(nt, line)) as pin:
        src = qoslib.source_address(line)
        baseline = ping_rtt(src, target)
        if baseline is None:
            return {'name': name, 'error': 'baseline ping failed'}
        result = {}
        cmd = curl_base(src, pin) + ['--max-time', str(secs), '--url', nt.get('download_url', '')]
        worker = threading.Thread(target=lambda: result.update(speed=curl_rate(cmd, 'speed_download')))
        worker.start()
        time.sleep(1)
        loaded = ping_rtt(src, target)
        worker.join()
        speed = mbps(result.get('speed', 0.0))
        if loaded is None:
            return {'name': name, 'error': 'loaded ping failed', 'baseline_ms': baseline, 'speed_mbps': speed}
        delta = round(max(0.0, loaded - baseline), 1)
        out = {'name': name, 'baseline_ms': baseline, 'loaded_ms': loaded, 'delta_ms': delta,
               'speed_mbps': speed, 'grade': grade_for_delta(delta)}
        if pin.warnings:
            out['warnings'] = pin.warnings
        return out


def speedtest(line, nt):
    name, target = line['name'], line.get('ping_target') or '1.1.1.1'
    secs = qoslib.as_int(nt.get('load_seconds'), 8)
    with Pin(line, test_hosts(nt, line)) as pin:
        src = qoslib.source_address(line)
        down = curl_rate(curl_base(src, pin) + ['--max-time', str(secs), '--url', nt.get('download_url', '')], 'speed_download')
        path = random_file(SPEED_UPLOAD_MB)
        try:
            up = curl_rate(curl_base(src, pin) + ['-H', 'Expect:', '--max-time', '15', '-X', 'POST', '-T', path,
                                                  '--url', nt.get('upload_url', '')], 'speed_upload')
        finally:
            os.unlink(path)
        ping = ping_rtt(src, target)
        return {'name': name, 'download_mbps': mbps(down), 'upload_mbps': mbps(up), 'ping_ms': ping}


def upload(line, nt):
    """Raw upload of the line (firewall traffic bypasses the shaper) compared with the line's upload maximum."""
    name, target = line['name'], line.get('ping_target') or '1.1.1.1'
    with Pin(line, test_hosts(nt, line)) as pin:
        src = qoslib.source_address(line)
        baseline = ping_rtt(src, target)
        path = random_file(UPLOAD_STREAM_MB)
        rates = [0.0] * UPLOAD_STREAMS
        try:
            def one(i):
                rates[i] = curl_rate(curl_base(src, pin) + ['-H', 'Expect:', '--max-time', str(UPLOAD_SECONDS), '-X', 'POST',
                                                            '-T', path, '--url', nt.get('upload_url', '')], 'speed_upload')
            workers = [threading.Thread(target=one, args=(i,)) for i in range(UPLOAD_STREAMS)]
            for w in workers:
                w.start()
            time.sleep(2)
            loaded = ping_rtt(src, target)
            for w in workers:
                w.join()
        finally:
            os.unlink(path)
    up_mbps = mbps(sum(rates), 2)
    delta = round(max(0.0, loaded - baseline), 1) if (baseline is not None and loaded is not None) else None
    max_up = qoslib.as_int(line.get('max_up'), 0) if line.get('adaptive') else 0
    if up_mbps < 0.5:
        verdict, rec, ratio = 'test-failed', None, None
    elif not max_up:
        verdict, rec, ratio = 'no-shaper-clamp', int(up_mbps * 1000 * 0.92), None
    else:
        ratio = round(max_up / (up_mbps * 1000), 2)
        rec = int(up_mbps * 1000 * 0.92)
        verdict = 'clamp-above-line' if ratio > 0.97 else ('clamp-wasting-upload' if ratio < 0.75 else 'ok')
    return {'name': name, 'upload_mbps': up_mbps, 'streams': UPLOAD_STREAMS, 'baseline_ms': baseline,
            'loaded_ms': loaded, 'delta_ms': delta, 'shaper_max_up_kbit': max_up or None,
            'clamp_to_line_ratio': ratio, 'recommended_max_up_kbit': rec, 'verdict': verdict}


def rate_limited(target, nt):
    """Speed tests use real data: at most one per target per configured interval."""
    gap = qoslib.as_int(nt.get('speedtest_min_interval'), 3600)
    stamp = os.path.join(qoslib.STATE_DIR, 'last_speedtest_' + target)
    now = int(time.time())
    try:
        with open(stamp) as fh:
            last = int(fh.read().strip() or 0)
    except (OSError, ValueError):
        last = 0
    if gap > 0 and os.environ.get('QOS_NETTEST_FORCE') != '1' and now - last < gap:
        ago = (now - last) // 60
        qoslib.log(IDENT, 'refused %s speedtest, last run %d min ago' % (target, ago))
        return 'speedtest for %s refused: last run %d min ago; the limit is one per %d min' % (target, ago, gap // 60)
    with open(stamp, 'w') as fh:
        fh.write(str(now))
    return None


def main(argv):
    if len(argv) != 2 or argv[1] not in MODES:
        print(json.dumps({'error': 'usage: nettest.py <line|all|wangrp> <%s>' % '|'.join(MODES)}))
        return 0
    target, mode = argv
    rt = qoslib.load_runtime()
    nt = rt['nettest']
    lines = {ln['name']: ln for ln in rt['lines'] if ln.get('nettest') and ln.get('enabled', True)}
    if target in ('all', 'wangrp'):
        chosen = list(lines.values())
    elif target in lines:
        chosen = [lines[target]]
    else:
        print(json.dumps({'error': 'unknown target: %s' % target if qoslib.NAME_RE.match(target) else 'unknown target'}))
        return 0
    if not chosen:
        print(json.dumps({'error': 'no line has network tests enabled'}))
        return 0
    os.makedirs(qoslib.STATE_DIR, exist_ok=True)
    if mode == 'speedtest':
        refused = rate_limited(target, nt)
        if refused:
            print(json.dumps({'error': refused}))
            return 0  # configd drops the output of a failing command
    fn = {'bufferbloat': bufferbloat, 'speedtest': speedtest, 'upload': upload}[mode]
    qoslib.log(IDENT, 'RUN %s %s' % (mode, target))
    stamp = time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime())
    if len(chosen) == 1 and target not in ('all', 'wangrp'):
        out = {'timestamp': stamp, 'target': target, 'result': fn(chosen[0], nt)}
    else:
        members = {}
        for i, line in enumerate(chosen):
            if i:
                time.sleep(4)
            members[line['name']] = fn(line, nt)
        out = {'timestamp': stamp, 'target': target, 'members': members}
    history = os.path.join(qoslib.STATE_DIR, '%s_history.jsonl' % mode)
    try:
        with open(history) as fh:
            rows = fh.read().splitlines()[-49:]
    except OSError:
        rows = []
    rows.append(json.dumps(out))
    with open(history + '.tmp', 'w') as fh:
        fh.write('\n'.join(rows) + '\n')
    os.replace(history + '.tmp', history)
    print(json.dumps(out))
    return 0


if __name__ == '__main__':
    for sig in (signal.SIGINT, signal.SIGTERM, signal.SIGHUP):
        signal.signal(sig, unpin_all)
    try:
        sys.exit(main(sys.argv[1:]))
    finally:
        unpin_all()
