#!/usr/local/bin/python3
"""Provider database refresh: resolve each category's domains to addresses.

Copyright (c) 2026 os-qos-manager contributors
SPDX-License-Identifier: BSD-2-Clause

For every category the built-in domain list (unless switched off) plus the
extra domains from the settings are resolved through the firewall's own
resolver. Hostnames below those domains that clients already looked up are
taken from the Unbound cache as well (CDNs such as googlevideo.com use
rapidly changing hostnames). New addresses are merged with the known ones
and capped, so quiet periods never shrink coverage. A category that
resolves to fewer than two addresses keeps its last known good list.

Afterwards refresh_provider_fields.php copies the lists into shaper rules
whose description starts with "QOS GUI: <CATEGORY> provider download" or
"... provider upload" (only on the CARP master or a standalone firewall).
"""
import concurrent.futures
import ipaddress
import json
import os
import re
import socket
import sys
import time
import urllib.request

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import qoslib  # noqa: E402

IDENT = 'qos_providerdb'
HERE = os.path.dirname(os.path.abspath(__file__))
BASE = qoslib.STATE_DIR
CATEGORIES = ['streaming', 'gaming', 'voip', 'browsing', 'social', 'downloads', 'cloud_backup', 'video_calls']
DOMAIN_RE = re.compile(r'^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$')
UNBOUND_CONF = '/var/unbound/unbound.conf'
RESOLVE_BUDGET = 120  # seconds for all lookups together (a dead resolver must not hang the refresh)
GOOGLE_RANGES = 'https://www.gstatic.com/ipranges/goog.json'


def domains_for(category, pdb):
    found = []
    if str(pdb.get('builtin', '1')) == '1':
        try:
            with open(os.path.join(HERE, 'domains', category + '.domains')) as fh:
                for line in fh:
                    line = line.split('#', 1)[0].strip().lower()
                    if line:
                        found.append(line)
        except OSError:
            pass
    for d in str(pdb.get(category + '_domains', '')).split(','):
        d = d.strip().lower()
        if d:
            found.append(d)
    return [d for d in dict.fromkeys(found) if DOMAIN_RE.match(d)]


def resolve(domain):
    out = set()
    try:
        for info in socket.getaddrinfo(domain, None, 0, socket.SOCK_STREAM):
            out.add(info[4][0])
    except (socket.gaierror, UnicodeError, OSError):
        pass
    return out


def unbound_cache():
    """(name, address) pairs from the Unbound cache, or [] when Unbound is not in use."""
    if not os.path.exists(UNBOUND_CONF):
        return []
    pairs = []
    for line in qoslib.run('/usr/local/sbin/unbound-control', '-c', UNBOUND_CONF, 'dump_cache', timeout=60).splitlines():
        f = line.split()
        if len(f) >= 5 and f[3] in ('A', 'AAAA'):
            pairs.append((f[0].rstrip('.').lower(), f[4]))
    return pairs


def google_prefixes():
    try:
        with urllib.request.urlopen(GOOGLE_RANGES, timeout=15) as resp:
            data = json.loads(resp.read().decode())
        return [p['ipv4Prefix'] for p in data.get('prefixes', []) if p.get('ipv4Prefix')]
    except (OSError, ValueError):
        return []


def valid_entry(value):
    try:
        ipaddress.ip_network(value, strict=False)
        return True
    except ValueError:
        return False


def main():
    rt = qoslib.load_runtime()
    pdb = rt['providerdb']
    cap = max(10, qoslib.as_int(pdb.get('max_entries'), 1500))
    os.makedirs(os.path.join(BASE, 'current'), exist_ok=True)
    cache = unbound_cache()
    wanted = {c: domains_for(c, pdb) for c in CATEGORIES}
    resolved = {}
    pool = concurrent.futures.ThreadPoolExecutor(max_workers=16)
    futures = {pool.submit(resolve, d): d for d in {d for ds in wanted.values() for d in ds}}
    done, pending = concurrent.futures.wait(futures, timeout=RESOLVE_BUDGET)
    for f in done:
        resolved[futures[f]] = f.result()
    if pending:
        qoslib.log(IDENT, '%d lookups did not finish within %ds; is the resolver reachable?' % (len(pending), RESOLVE_BUDGET))
    pool.shutdown(wait=False, cancel_futures=True)
    failed = 0
    for category in CATEGORIES:
        domains = wanted[category]
        fresh = set()
        for d in domains:
            fresh |= resolved.get(d, set())
            suffix = '.' + d
            fresh |= {addr for name, addr in cache if name == d or name.endswith(suffix)}
        if category == 'streaming' and str(pdb.get('google_ranges', '0')) == '1':
            fresh |= set(google_prefixes())
        fresh = {a for a in fresh if valid_entry(a)}
        current = os.path.join(BASE, 'current', category + '.txt')
        if not domains:
            if os.path.exists(current):
                os.unlink(current)
            continue
        if len(fresh) < 2:
            qoslib.log(IDENT, '%s rejected (%d addresses this run); kept last known good' % (category, len(fresh)))
            failed += 1
            continue
        known = set()
        try:
            with open(current) as fh:
                known = {ln.strip() for ln in fh if valid_entry(ln.strip())}
        except OSError:
            pass
        merged = sorted(fresh) + sorted(known - fresh)
        merged = merged[:cap]
        with open(current + '.tmp', 'w') as fh:
            fh.write('\n'.join(sorted(merged)) + '\n')
        os.replace(current + '.tmp', current)
        qoslib.log(IDENT, '%s accepted (%d fresh, %d total after merge)' % (category, len(fresh), len(merged)))

    if qoslib.carp_role() != 'backup':
        out = qoslib.run('/usr/local/bin/php', os.path.join(HERE, 'refresh_provider_fields.php'), timeout=300).strip()
        if out:
            qoslib.log(IDENT, 'shaper rules: %s' % out)
    stamp = time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime())
    with open(os.path.join(BASE, 'last_attempt'), 'w') as fh:
        fh.write(stamp + '\n')
    if failed == 0:
        with open(os.path.join(BASE, 'last_success'), 'w') as fh:
            fh.write(stamp + '\n')
    qoslib.log(IDENT, 'refresh complete; failed_categories=%d' % failed)
    print('refresh complete; failed_categories=%d' % failed)
    return 0


if __name__ == '__main__':
    code = main()
    sys.stdout.flush()
    os._exit(code)  # do not wait for lookups still hanging in the pool
