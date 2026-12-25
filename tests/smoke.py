#!/usr/bin/env python3
"""API smoke test for an installed QoS Manager. Use a TEST firewall only.

Copyright (c) 2026 os-qos-manager contributors
SPDX-License-Identifier: BSD-2-Clause

Environment:
  QOS_URL       base URL, e.g. https://192.0.2.1 (required)
  QOS_KEYS      JSON file {"key": "...", "secret": "..."} of a user with the
                full plugin ACL (required)
  QOS_RO_KEYS   optional JSON file of a user with only the read-only ACL
  QOS_TEST_IP   optional device address for the device-route test
                (default: the first discovered device on a local network)
  QOS_INSECURE  set to 1 to accept a self-signed certificate

The test changes the firewall: it adds and removes a line, a device route,
a policy rule and a port policy, and writes configuration backups. Keys are
never printed.
"""
import base64
import json
import os
import ssl
import sys
import urllib.error
import urllib.request

RESULTS = {'pass': 0, 'fail': 0}


def load_keys(path):
    with open(path) as fh:
        data = json.load(fh)
    return base64.b64encode(('%s:%s' % (data['key'], data['secret'])).encode()).decode()


class Api:
    def __init__(self, base, auth):
        self.base = base.rstrip('/') + '/api/qos/'
        self.auth = auth
        self.ctx = ssl._create_unverified_context() if os.environ.get('QOS_INSECURE') == '1' else None

    def call(self, path, body=None):
        data = json.dumps(body).encode() if body is not None else None
        req = urllib.request.Request(self.base + path, data=data, method='POST' if body is not None else 'GET')
        req.add_header('Authorization', 'Basic ' + self.auth)
        if body is not None:
            req.add_header('Content-Type', 'application/json')
        try:
            with urllib.request.urlopen(req, context=self.ctx, timeout=300) as resp:
                raw = resp.read()
                code = resp.status
        except urllib.error.HTTPError as exc:
            raw, code = exc.read(), exc.code
        try:
            return code, json.loads(raw.decode() or 'null')
        except ValueError:
            return code, raw[:200]


def check(name, cond, detail=''):
    if cond:
        RESULTS['pass'] += 1
        print('PASS', name)
    else:
        RESULTS['fail'] += 1
        print('FAIL', name, detail)


def ok(resp):
    return resp[0] == 200 and isinstance(resp[1], dict) and resp[1].get('status') == 'ok'


def short(resp):
    return str(resp)[:300]


def main():
    base = os.environ.get('QOS_URL')
    keys = os.environ.get('QOS_KEYS')
    if not base or not keys:
        print(__doc__)
        return 2
    api = Api(base, load_keys(keys))

    # discovery
    r = api.call('status/version')
    check('status/version', ok(r) and r[1].get('api_version') == 1 and 'device_routing' in r[1].get('capabilities', []), short(r))

    reads = ['status/overview', 'status/lines', 'status/gateways', 'status/ports', 'status/interfaces',
             'status/aliases', 'status/provider_domains', 'status/nettest_history?mode=bufferbloat',
             'status/overflow_status', 'status/logs?limit=20', 'status/backups', 'control/priorities',
             'control/devices', 'control/adaptive_status', 'control/scheduler_status', 'service/status']
    for path in reads:
        r = api.call(path)
        check('GET ' + path, ok(r), short(r))
    r = api.call('settings/get')
    check('GET settings/get', r[0] == 200 and isinstance(r[1], dict) and 'qos' in r[1], short(r))

    # 1.x response shapes still present
    r = api.call('status/overview')
    check('overview keeps wan/wewan keys', ok(r) and 'wan' in r[1] and 'wewan' in r[1] and 'lines' in r[1], short(r))
    r = api.call('control/devices')
    check('devices keeps gateway_choices list', ok(r) and isinstance(r[1].get('gateway_choices'), list), short(r))

    # writes refuse GET
    r = api.call('control/assign_device')
    check('write endpoint refuses GET', r[0] == 200 and r[1].get('status') == 'failed', short(r))

    # input validation
    bad = [
        ('control/assign_device', {'ip': '1.2.3.4;id', 'gateway_choice': 'x'}),
        ('control/assign_device', {'ip': '192.168.1.50', 'gateway_choice': '$(reboot)'}),
        ('control/add_policy_rule', {'ip': '192.168.1.50', 'destination': '`id`', 'protocol': 'any'}),
        ('control/add_policy_rule', {'ip': 'any', 'destination': 'any'}),
        ('control/add_port_policy', {'interface': 'lan', 'protocol': 'tcp', 'port': '80;id', 'gateway_choice': 'x'}),
        ('control/run_nettest', {'target': '../../etc', 'mode': 'speedtest'}),
        ('control/run_nettest', {'target': 'all', 'mode': 'rm -rf'}),
        ('control/restore_backup', {'filename': '../../conf/config.xml'}),
        ('control/remove_policy_rule', {'uuid': '1 OR 1=1'}),
        ('control/set_scheduler', {'link': 'nope', 'scheduler': 'cake'}),
        ('control/update_policy_rule', {'uuid': '00000000-0000-4000-8000-000000000000', 'interfaces': 'lan'}),
    ]
    for path, body in bad:
        r = api.call(path, body)
        check('rejects bad input: %s %s' % (path, list(body.values())[:2]), r[0] == 200 and r[1].get('status') == 'failed', short(r))

    # settings: a line on the first gateway, then apply
    gws = api.call('status/gateways')[1].get('gateways', [])
    line_uuid = None
    if gws:
        r = api.call('settings/add_line', {'line': {'enabled': '1', 'name': 'smoketest', 'description': 'smoke test',
                                                    'gateway': gws[0]['name'], 'adaptive': '0', 'nettest': '0'}})
        line_uuid = r[1].get('uuid') if isinstance(r[1], dict) else None
        check('settings/add_line', r[0] == 200 and line_uuid is not None, short(r))
        r = api.call('settings/add_line', {'line': {'name': 'Bad Name!', 'gateway': gws[0]['name']}})
        check('settings/add_line validates', isinstance(r[1], dict) and r[1].get('result') == 'failed', short(r))
        r = api.call('service/reconfigure', {})
        check('service/reconfigure', ok(r), short(r))
        r = api.call('status/lines')
        check('line visible in status/lines', ok(r) and any(ln['name'] == 'smoketest' for ln in r[1]['lines']), short(r))
    else:
        print('SKIP settings line test: no IPv4 gateway on this firewall')

    # device route round trip
    devs = api.call('control/devices')[1]
    choices = [g for g in devs.get('gateways', []) if g.get('exists')]
    ip = os.environ.get('QOS_TEST_IP') or next((d['ip'] for d in devs.get('discovered', []) if d.get('interface')), None)
    if choices and ip:
        key = choices[0]['key']
        r = api.call('control/assign_device', {'ip': ip, 'gateway_choice': key})
        check('assign_device %s -> %s' % (ip, key), ok(r) and r[1].get('backup', '').startswith('/conf/qos-backups/'), short(r))
        backup = os.path.basename(r[1].get('backup', '')) if ok(r) else ''
        r = api.call('control/devices')
        check('device listed as assigned', ok(r) and any(a['ip'] == ip and a['managed'] for a in r[1]['assigned']), short(r))
        # restoring the backup taken before the assignment must undo it
        r = api.call('control/restore_backup', {'filename': backup})
        check('restore_backup', ok(r) and r[1].get('pre_restore_backup', '').startswith('/conf/qos-backups/'), short(r))
        r = api.call('control/devices')
        check('restore undid the device route', ok(r) and not any(a['ip'] == ip and a['managed'] for a in r[1]['assigned']), short(r))
        r = api.call('control/assign_device', {'ip': ip, 'gateway_choice': key})
        check('assign_device again', ok(r), short(r))
        r = api.call('control/remove_device', {'ip': ip})
        check('remove_device', ok(r) and r[1].get('disabled_not_deleted') is False, short(r))
        r = api.call('control/devices')
        check('device route gone', ok(r) and not any(a['ip'] == ip and a['managed'] for a in r[1]['assigned']), short(r))

        r = api.call('control/add_policy_rule', {'ip': ip, 'destination': '198.51.100.0/24', 'protocol': 'tcp',
                                                 'destination_port': '443', 'gateway_choice': key, 'action': 'pass'})
        pol = r[1].get('uuid') if ok(r) else None
        check('add_policy_rule', pol is not None, short(r))
        if pol:
            r = api.call('control/update_policy_rule', {'uuid': pol, 'interfaces': r[1]['interfaces'], 'action': 'block',
                                                        'protocol': 'tcp', 'source': ip, 'destination': '198.51.100.0/24',
                                                        'destination_port': '443', 'sequence': '4', 'enabled': '1'})
            check('update_policy_rule', ok(r), short(r))
            r = api.call('control/remove_policy_rule', {'uuid': pol})
            check('remove_policy_rule deletes own rule', ok(r) and r[1].get('disabled_not_deleted') is False, short(r))

        ifaces = api.call('status/interfaces')[1].get('interfaces', [])
        if ifaces:
            r = api.call('control/add_port_policy', {'interface': ifaces[0]['name'], 'protocol': 'udp', 'port': '40000-40010',
                                                     'gateway_choice': key})
            check('add_port_policy', ok(r), short(r))
            pp = [p for p in api.call('status/ports')[1].get('port_policies', []) if p['dst_port'] == '40000-40010']
            if pp:
                r = api.call('control/remove_port_policy', {'uuid': pp[0]['uuid']})
                check('remove_port_policy', ok(r), short(r))
            else:
                check('port policy listed', False)
    else:
        print('SKIP device route test: no gateway choice or no device')

    r = api.call('status/backups')
    check('backups listed', ok(r) and len(r[1].get('backups', [])) > 0, short(r))

    # read-only user
    ro = os.environ.get('QOS_RO_KEYS')
    if ro:
        roapi = Api(base, load_keys(ro))
        r = roapi.call('status/version')
        check('read-only user can read', ok(r), short(r))
        r = roapi.call('control/priorities')
        check('read-only user can read control/priorities', ok(r), short(r))
        r = roapi.call('control/assign_device', {'ip': '192.0.2.10', 'gateway_choice': 'x'})
        check('read-only user cannot write', r[0] in (401, 403), short(r))

    # remove the test line again
    if line_uuid:
        r = api.call('settings/del_line/' + line_uuid, {})
        check('settings/del_line', r[0] == 200 and r[1].get('result') == 'deleted', short(r))
        api.call('service/reconfigure', {})

    r = api.call('status/logs?limit=50')
    check('changes were logged', ok(r) and any(e['source'] == 'gui' for e in r[1]['entries']), short(r))

    print('\n%d passed, %d failed' % (RESULTS['pass'], RESULTS['fail']))
    return 1 if RESULTS['fail'] else 0


if __name__ == '__main__':
    sys.exit(main())
