"""Shared helpers for the QoS Manager backend scripts.

Copyright (c) 2026 os-qos-manager contributors
SPDX-License-Identifier: BSD-2-Clause

Configuration comes from /var/db/qos/runtime.json, written by the web UI
(QosCommon::writeRuntime) from the plugin settings and the firewall's own
gateways. It is plain JSON: nothing is ever sourced or evaluated. Every
external command is run with an argument list, never through a shell.
"""
import ipaddress
import json
import os
import re
import subprocess
import syslog

STATE_DIR = '/var/db/qos'
RUNTIME_FILE = STATE_DIR + '/runtime.json'
CONFIGURE = '/usr/local/opnsense/scripts/OPNsense/Qos/configure.php'
NAME_RE = re.compile(r'^[a-z][a-z0-9_]{0,15}$')
DEV_RE = re.compile(r'^[a-zA-Z0-9_.]{1,32}$')


def log(ident, msg, priority=syslog.LOG_NOTICE):
    """One line to syslog under the given program name (shown on the Logs tab)."""
    syslog.openlog(ident, syslog.LOG_PID, syslog.LOG_USER)
    syslog.syslog(priority, re.sub(r'[^\x20-\x7e]', '?', str(msg))[:900])
    syslog.closelog()


def run(*cmd, timeout=30):
    """Run a command (argument list, no shell) and return stdout ('' on error)."""
    try:
        return subprocess.run(list(cmd), capture_output=True, text=True, timeout=timeout).stdout
    except (OSError, subprocess.SubprocessError):
        return ''


def load_runtime(regenerate=True):
    """Settings snapshot; regenerated through configure.php when missing."""
    if regenerate and not os.path.exists(RUNTIME_FILE) and os.path.exists(CONFIGURE):
        run('/usr/local/bin/php', CONFIGURE, timeout=60)
    try:
        with open(RUNTIME_FILE) as fh:
            data = json.load(fh)
    except (OSError, ValueError):
        data = {}
    data.setdefault('general', {})
    data.setdefault('lines', [])
    data.setdefault('overflow', {})
    data.setdefault('nettest', {})
    data.setdefault('providerdb', {})
    # defensive: only well-formed lines reach the scripts
    lines = []
    for line in data['lines']:
        if not isinstance(line, dict) or not NAME_RE.match(str(line.get('name', ''))):
            continue
        if line.get('if') and not DEV_RE.match(str(line['if'])):
            line['if'] = ''
        lines.append(line)
    data['lines'] = lines
    return data


def as_int(value, default=0):
    try:
        return int(str(value).strip())
    except (TypeError, ValueError):
        return default


def is_ipv4(value):
    try:
        ipaddress.IPv4Address(str(value))
        return True
    except ValueError:
        return False


def carp_role():
    """'master', 'backup' or 'standalone'."""
    out = run('/sbin/ifconfig', '-a')
    if 'carp:' not in out:
        return 'standalone'
    return 'backup' if 'carp: BACKUP' in out else 'master'


def iface_addrs(dev):
    if not dev or not DEV_RE.match(dev):
        return set()
    return set(re.findall(r'inet ([0-9.]+)', run('/sbin/ifconfig', dev)))


def iface_bytes(dev):
    """(rx_bytes, tx_bytes) of an interface from netstat, or None."""
    if not dev or not DEV_RE.match(dev):
        return None
    for line in run('/usr/bin/netstat', '-I', dev, '-b', '-n', '-W').splitlines()[1:]:
        f = line.split()
        if len(f) > 10 and f[0] == dev and '<Link' in line:
            try:
                return int(f[7]), int(f[10])
            except ValueError:
                return None
    return None


def pipe_kbit(num):
    """Bandwidth the kernel enforces on a dummynet pipe, in Kbit/s (0 when unknown)."""
    if not str(num).isdigit():
        return 0
    m = re.search(r'^0*%s:\s+([0-9.]+) ([KMG]?)bit/s' % int(num), run('/sbin/dnctl', 'pipe', str(int(num)), 'show'), re.M)
    if not m:
        return 0
    mult = {'': 0.001, 'K': 1, 'M': 1000, 'G': 1000000}[m.group(2)]
    return int(float(m.group(1)) * mult)


def set_pipe(num, kbit):
    """Change only the bandwidth of a pipe, keeping its scheduler attached."""
    num, kbit = int(num), int(kbit)
    if not (1 <= num <= 65535 and 1 <= kbit <= 100000000):
        raise ValueError('pipe or rate out of range')
    # naming the pipe's own sched keeps FQ-CoDel/CAKE attached (a bare
    # "config bw" can fall back to FIFO)
    out = subprocess.run(['/sbin/dnctl', 'pipe', str(num), 'config', 'bw', '%dKbit/s' % kbit, 'sched', str(num)],
                         capture_output=True, text=True, timeout=10)
    return out.returncode == 0


def gateway_address(line):
    """Next hop of a line's gateway; dynamic gateways are read from /tmp/<if>_router."""
    addr = str(line.get('gateway_address') or '')
    if is_ipv4(addr):
        return addr
    dev = str(line.get('if') or '')
    if DEV_RE.match(dev):
        try:
            with open('/tmp/%s_router' % dev) as fh:
                addr = fh.read().strip()
            if is_ipv4(addr):
                return addr
        except OSError:
            pass
    return ''


def source_address(line):
    """An IPv4 address of the line's own interface (to bind tests and pings)."""
    addrs = sorted(iface_addrs(str(line.get('if') or '')))
    return addrs[0] if addrs else ''


def write_json_atomic(path, data, mode=0o644):
    tmp = path + '.tmp'
    with open(tmp, 'w') as fh:
        json.dump(data, fh)
    os.chmod(tmp, mode)
    os.replace(tmp, path)


def read_json(path, default=None):
    try:
        with open(path) as fh:
            return json.load(fh)
    except (OSError, ValueError):
        return default
