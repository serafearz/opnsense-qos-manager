<?php

/*
 * Copyright (c) 2026 os-qos-manager contributors
 * SPDX-License-Identifier: BSD-2-Clause
 */

namespace OPNsense\Qos\Api;

use OPNsense\Base\ApiControllerBase;
use OPNsense\Core\Backend;
use OPNsense\Core\Config;
use OPNsense\Qos\Qos;
use OPNsense\Qos\QosCommon as Q;

/**
 * Read-only API. Nothing here changes the firewall.
 */
class StatusController extends ApiControllerBase
{
    private const LOG_SOURCES = [
        'qos_gui' => 'gui', 'qos_providerdb' => 'database', 'qos_overflow' => 'overflow',
        'qos_adaptive' => 'adaptive', 'qos_nettest' => 'nettest',
    ];
    private const QUEUE_MARKERS = [
        'dns_ack' => 'PRIORITY', 'gaming' => 'GAMING', 'voip' => 'VOIP', 'streaming' => 'STREAMING',
        'browsing' => 'BROWSING', 'video_calls' => 'VIDEO_CALLS', 'social' => 'SOCIAL',
        'downloads' => 'DOWNLOADS', 'cloud_backup' => 'CLOUD_BACKUP', 'bulk_p2p' => 'BULK_P2P',
    ];

    /**
     * Cheap discovery endpoint for API clients: plugin and API version and
     * what this firewall supports. No backend calls.
     */
    public function versionAction()
    {
        $mdl = Q::model();
        $caps = [
            'priorities', 'policy_rules', 'device_routing', 'bulk_device_routing', 'port_policies',
            'adaptive', 'manual_rates', 'scheduler', 'overflow', 'nettest', 'provider_db',
            'backups', 'restore', 'logs', 'settings', 'lines', 'gateway_choices',
        ];
        if ((string)$mdl->wanpolicy->group !== '') {
            $caps[] = 'wan_policy';
        }
        if (class_exists('OPNsense\Cake\Cake')) {
            $caps[] = 'cake';
        }
        $product = '';
        $core = '/usr/local/opnsense/version/core';
        if (is_readable($core)) {
            $info = json_decode((string)file_get_contents($core), true);
            $product = is_array($info) ? (string)($info['product_version'] ?? '') : '';
        }
        return [
            'status' => 'ok',
            'plugin' => 'os-' . Q::PACKAGE_NAME,
            'version' => Q::pluginVersion(),
            'api_version' => Q::API_VERSION,
            'opnsense_version' => $product,
            'capabilities' => $caps,
        ];
    }

    public function backupsAction()
    {
        return ['status' => 'ok', 'backups' => Q::listBackups()];
    }

    private function compactEndpoint(string $value): string
    {
        if ($value === '' || $value === 'any') {
            return 'any';
        }
        $items = array_filter(array_map('trim', explode(',', $value)));
        if (count($items) > 1 && preg_match('/^[0-9a-fA-F.:\/]+$/', reset($items))) {
            return 'Addresses (' . count($items) . ')';
        }
        return strlen($value) > 42 ? substr($value, 0, 39) . '…' : $value;
    }

    private function interfaceDisplay(string $value, array $labels): string
    {
        if ($value === '') {
            return '—';
        }
        return implode(', ', array_map(fn($n) => $labels[trim($n)] ?? trim($n), explode(',', $value)));
    }

    private function adaptiveState(string $name): array
    {
        $path = Q::STATE_DIR . '/adaptive/' . basename($name) . '.json';
        $s = is_readable($path) ? json_decode((string)file_get_contents($path), true) : null;
        return [
            'down_kbit' => (int)($s['down'] ?? 0),
            'up_kbit' => (int)($s['up'] ?? 0),
            'baseline_ms' => (int)round((float)($s['base'] ?? 0)),
        ];
    }

    private function serviceStatus(): array
    {
        $out = json_decode(trim((new Backend())->configdRun('qos status')), true);
        return is_array($out) ? $out : [];
    }

    public function overviewAction()
    {
        $cfg = Config::getInstance()->object();
        $labels = Q::interfaceLabels();
        $interfaceOptions = [];
        foreach ($labels as $name => $label) {
            $interfaceOptions[] = ['name' => $name, 'label' => $label];
        }
        $queues = [];
        $queueUuid = [];
        if (isset($cfg->OPNsense->TrafficShaper->queues->queue)) {
            foreach ($cfg->OPNsense->TrafficShaper->queues->queue as $q) {
                $row = [
                    'uuid' => (string)$q->attributes()->uuid,
                    'number' => (string)$q->number,
                    'weight' => (string)$q->weight,
                    'description' => (string)$q->description,
                    'enabled' => (string)$q->enabled === '1',
                ];
                $queues[] = $row;
                $queueUuid[$row['uuid']] = $row['number'];
            }
        }
        $pipeUuid = [];
        foreach (Q::pipeNumbers() as $uuid => $number) {
            $pipeUuid[$uuid] = (string)$number;
        }
        $shaperRules = [];
        if (isset($cfg->OPNsense->TrafficShaper->rules->rule)) {
            foreach ($cfg->OPNsense->TrafficShaper->rules->rule as $r) {
                $target = (string)$r->target;
                $shaperRules[] = [
                    'uuid' => (string)$r->attributes()->uuid,
                    'sequence' => (int)(string)$r->sequence,
                    'interface' => (string)$r->interface,
                    'interface_display' => $this->interfaceDisplay((string)$r->interface, $labels),
                    'direction' => (string)$r->direction,
                    'protocol' => (string)$r->proto,
                    'source' => (string)$r->source,
                    'destination' => (string)$r->destination,
                    'source_display' => $this->compactEndpoint((string)$r->source),
                    'destination_display' => $this->compactEndpoint((string)$r->destination),
                    'src_port' => (string)$r->{'src-port'},
                    'dst_port' => (string)$r->{'dst-port'},
                    'target' => $queueUuid[$target] ?? $pipeUuid[$target] ?? $target,
                    'description' => (string)$r->description,
                    'enabled' => (string)$r->enabled === '1',
                ];
            }
        }
        usort($shaperRules, fn($a, $b) => $a['sequence'] <=> $b['sequence']);

        $policyRules = [];
        if (isset($cfg->OPNsense->Firewall->Filter->rules->rule)) {
            foreach ($cfg->OPNsense->Firewall->Filter->rules->rule as $r) {
                $descr = (string)$r->description;
                if (!ControlController::inPolicyView($descr)) {
                    continue;
                }
                $policyRules[] = [
                    'uuid' => (string)$r->attributes()->uuid,
                    'interface' => (string)$r->interface,
                    'interface_display' => $this->interfaceDisplay((string)$r->interface, $labels),
                    'protocol' => strtolower((string)$r->protocol) ?: 'any',
                    'action' => (string)$r->action ?: 'pass',
                    'source' => (string)$r->source_net !== '' ? (string)$r->source_net : 'any',
                    'source_not' => (string)$r->source_not === '1',
                    'source_port' => (string)$r->source_port,
                    'destination' => (string)$r->destination_net !== '' ? (string)$r->destination_net : 'any',
                    'destination_not' => (string)$r->destination_not === '1',
                    'destination_port' => (string)$r->destination_port,
                    'gateway' => (string)$r->gateway,
                    'sequence' => (string)$r->sequence ?: '1',
                    'description' => $descr,
                    'enabled' => (string)$r->enabled === '1',
                    'managed' => str_starts_with($descr, 'QOS GUI'),
                ];
            }
        }
        $counts = [];
        foreach (Qos::PROVIDER_CATEGORIES as $category) {
            $path = Q::STATE_DIR . '/current/' . $category . '.txt';
            $counts[$category] = is_readable($path) ? count(file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : 0;
        }
        $categoryStatus = [];
        foreach (self::QUEUE_MARKERS as $key => $needle) {
            $hasQueue = false;
            $hasRule = false;
            foreach ($queues as $q) {
                $hasQueue = $hasQueue || str_contains($q['description'], 'QOS_' . $needle . '_');
            }
            foreach ($shaperRules as $r) {
                $hasRule = $hasRule || str_contains($r['description'], $needle)
                    || ($needle === 'PRIORITY' && preg_match('/^QoS: (DNS|ACK-priority)/i', $r['description']));
            }
            $categoryStatus[$key] = $hasRule ? 'active' : ($hasQueue ? 'queue_ready' : 'not_installed');
        }
        $status = $this->serviceStatus();
        $lines = [];
        foreach (Q::lines() as $name => $line) {
            $state = $this->adaptiveState($name);
            $lines[] = ['name' => $name, 'label' => $line['label'], 'gateway' => $line['gateway'], 'adaptive' => $line['adaptive']] + $state;
        }
        $lastSuccess = is_readable(Q::STATE_DIR . '/last_success') ? trim((string)file_get_contents(Q::STATE_DIR . '/last_success')) : '';
        $result = [
            'status' => 'ok',
            'adaptive_running' => !empty($status['adaptive_running']),
            'overflow_running' => !empty($status['overflow_running']),
            'ha_role' => Q::carpRole(),
            'lines' => $lines,
            // 1.x clients read these two keys; they are zero when no line has that name
            'wan' => $this->adaptiveState('wan'),
            'wewan' => $this->adaptiveState('wewan'),
            'last_database_success' => $lastSuccess !== '' ? $lastSuccess : 'never',
            'database_counts' => $counts,
            'category_status' => $categoryStatus,
            'queues' => $queues,
            'shaper_rules' => $shaperRules,
            'policy_rules' => $policyRules,
            'interface_options' => $interfaceOptions,
            'mode' => 'Live controls enabled: changes are backed up and verified before they remain active.',
        ];
        foreach ($lines as $l) {
            if (!isset($result[$l['name']])) {
                $result[$l['name']] = ['down_kbit' => $l['down_kbit'], 'up_kbit' => $l['up_kbit'], 'baseline_ms' => $l['baseline_ms']];
            }
        }
        return $result;
    }

    public function portsAction()
    {
        $cfg = Config::getInstance()->object();
        $labels = Q::interfaceLabels();
        $filterRules = [];
        if (isset($cfg->OPNsense->Firewall->Filter->rules->rule)) {
            foreach ($cfg->OPNsense->Firewall->Filter->rules->rule as $r) {
                $filterRules[] = [
                    'interface' => (string)$r->interface,
                    'protocol' => strtolower((string)$r->protocol),
                    'dst_port' => (string)$r->destination_port,
                    'enabled' => (string)$r->enabled === '1',
                ];
            }
        }
        $forwards = [];
        if (isset($cfg->nat->rule)) {
            foreach ($cfg->nat->rule as $r) {
                $proto = strtolower((string)$r->protocol);
                $iface = (string)$r->interface;
                $destPort = (string)$r->destination->port;
                $validated = isset($r->associated_rule_id) && (string)$r->associated_rule_id === 'pass';
                foreach ($validated ? [] : $filterRules as $fr) {
                    if (!$fr['enabled'] || !in_array($iface, explode(',', $fr['interface']), true)) {
                        continue;
                    }
                    $protoMatch = in_array($fr['protocol'], ['any', ''], true) || $fr['protocol'] === $proto
                        || str_contains($proto, $fr['protocol']) || str_contains($fr['protocol'], $proto);
                    $portMatch = $fr['dst_port'] === '' || $fr['dst_port'] === 'any' || $fr['dst_port'] === $destPort
                        || ($destPort !== '' && str_contains($fr['dst_port'], $destPort));
                    if ($protoMatch && $portMatch) {
                        $validated = true;
                        break;
                    }
                }
                $forwards[] = [
                    'uuid' => (string)$r->attributes()->uuid,
                    'interface' => $iface,
                    'interface_display' => $this->interfaceDisplay($iface, $labels),
                    'protocol' => $proto,
                    'external_port' => $destPort,
                    'target' => (string)$r->target,
                    'internal_port' => (string)$r->{'local-port'},
                    'description' => (string)$r->descr,
                    'enabled' => (string)$r->disabled !== '1',
                    'validated' => $validated,
                ];
            }
        }
        $portPolicies = [];
        if (isset($cfg->OPNsense->Firewall->Filter->rules->rule)) {
            foreach ($cfg->OPNsense->Firewall->Filter->rules->rule as $r) {
                $descr = (string)$r->description;
                if (str_starts_with($descr, Q::PORT_POLICY_PREFIX)) {
                    $portPolicies[] = [
                        'uuid' => (string)$r->attributes()->uuid,
                        'interface' => (string)$r->interface,
                        'interface_display' => $this->interfaceDisplay((string)$r->interface, $labels),
                        'protocol' => strtolower((string)$r->protocol),
                        'dst_port' => (string)$r->destination_port,
                        'gateway' => (string)$r->gateway,
                        'enabled' => (string)$r->enabled === '1',
                        'description' => $descr,
                    ];
                }
            }
        }
        return ['status' => 'ok', 'forwards' => $forwards, 'port_policies' => $portPolicies];
    }

    public function interfacesAction()
    {
        $labels = Q::interfaceLabels();
        $list = [];
        foreach (Q::interfaceMap() as $name => $net) {
            $list[] = ['name' => $name, 'label' => $labels[$name] ?? $name];
        }
        return ['status' => 'ok', 'interfaces' => $list];
    }

    /** gateways and groups found on this firewall, plus the offered choices */
    public function gatewaysAction()
    {
        return [
            'status' => 'ok',
            'gateways' => array_values(Q::gateways()),
            'groups' => array_values(Q::gatewayGroups()),
            'choices' => array_values(Q::gatewayChoices()),
        ];
    }

    /** configured lines with resolved gateway, interface and pipe numbers */
    public function linesAction()
    {
        $lines = [];
        foreach (Q::lines(true) as $line) {
            unset($line['pipe_down_uuid'], $line['pipe_up_uuid']);
            $lines[] = $line;
        }
        return ['status' => 'ok', 'lines' => $lines, 'nettest_targets' => ControlController::nettestTargets()];
    }

    /** category => domains, as the provider database refresh uses them */
    public static function domainLists(): array
    {
        $mdl = Q::model();
        $builtin = (string)$mdl->providerdb->builtin === '1';
        $result = [];
        foreach (Qos::PROVIDER_CATEGORIES as $category) {
            $domains = [];
            $path = "/usr/local/opnsense/scripts/OPNsense/Qos/domains/{$category}.domains";
            if ($builtin && is_readable($path)) {
                foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                    $line = trim(preg_replace('/#.*$/', '', $line));
                    if ($line !== '') {
                        $domains[] = $line;
                    }
                }
            }
            $field = $category . '_domains';
            foreach (array_filter(explode(',', (string)$mdl->providerdb->$field)) as $d) {
                $domains[] = strtolower(trim($d));
            }
            $result[$category] = array_values(array_unique($domains));
        }
        return $result;
    }

    public function providerDomainsAction()
    {
        return ['status' => 'ok', 'domains' => self::domainLists()];
    }

    public function nettestHistoryAction()
    {
        $mode = (string)$this->request->get('mode');
        if (!in_array($mode, ['bufferbloat', 'speedtest', 'upload'], true)) {
            $mode = 'bufferbloat';
        }
        $path = Q::STATE_DIR . "/{$mode}_history.jsonl";
        $history = [];
        if (is_readable($path)) {
            foreach (array_filter(array_map('trim', file($path))) as $line) {
                $row = json_decode($line, true);
                if (is_array($row) && isset($row['target'])) {
                    $history[] = $row;
                }
            }
        }
        return ['status' => 'ok', 'mode' => $mode, 'history' => array_slice(array_reverse($history), 0, 20)];
    }

    public function overflowStatusAction()
    {
        $enabled = (string)Q::model()->overflow->enabled === '1';
        $members = [];
        exec('/sbin/pfctl -t ' . escapeshellarg(Q::OVERFLOW_TABLE) . ' -T show 2>/dev/null', $members);
        $members = array_values(array_filter(array_map('trim', $members), fn($ip) => filter_var($ip, FILTER_VALIDATE_IP)));
        $recent = [];
        $logPath = Q::STATE_DIR . '/overflow_state.log';
        if (is_readable($logPath)) {
            $recent = array_slice(array_reverse(array_filter(array_map('trim', file($logPath)))), 0, 20);
        }
        return [
            'status' => 'ok',
            'monitor_enabled' => $enabled,
            'overflow_active' => count($members) > 0,
            'moved_devices' => $members,
            'recent' => array_values($recent),
        ];
    }

    /** last $bytes of a file, split in lines (the first partial line dropped) */
    private function tail(string $path, int $bytes): array
    {
        $size = @filesize($path);
        $fh = @fopen($path, 'r');
        if ($fh === false || $size === false) {
            return [];
        }
        $start = max(0, $size - $bytes);
        fseek($fh, $start);
        $data = (string)stream_get_contents($fh);
        fclose($fh);
        $lines = explode("\n", $data);
        if ($start > 0) {
            array_shift($lines);
        }
        return array_values(array_filter(array_map('trim', $lines), 'strlen'));
    }

    public function logsAction()
    {
        $limit = max(10, min(1000, (int)($this->request->get('limit') ?: 200)));
        $entries = [];
        $files = glob('/var/log/qos/qos_*.log') ?: [];
        rsort($files);
        $budget = $limit;
        foreach ($files as $file) {
            $chunk = [];
            foreach (array_reverse($this->tail($file, 400 * $limit)) as $line) {
                // RFC 5424 as written by syslog-ng: <pri>1 time host app pid msgid [sd] msg
                if (!preg_match('/^<\d+>1 (\S+) \S+ (\S+) \S+ \S+ (?:\[(?:[^\]\\\\]|\\\\.)*\]|-)\s?(.*)$/', $line, $m)) {
                    continue;
                }
                $chunk[] = ['timestamp' => $m[1], 'source' => self::LOG_SOURCES[$m[2]] ?? $m[2], 'message' => $m[3]];
                if (--$budget <= 0) {
                    break;
                }
            }
            $entries = array_merge($entries, $chunk);
            if ($budget <= 0) {
                break;
            }
        }
        usort($entries, fn($a, $b) => strcmp($b['timestamp'], $a['timestamp']));
        return ['status' => 'ok', 'entries' => array_slice($entries, 0, $limit)];
    }

    public function aliasesAction()
    {
        $list = [];
        try {
            foreach ((new \OPNsense\Firewall\Alias())->aliases->alias->iterateItems() as $a) {
                $list[] = ['name' => (string)$a->name, 'description' => (string)$a->description, 'type' => (string)$a->type];
            }
        } catch (\Throwable $e) {
            $list = [];
        }
        usort($list, fn($x, $y) => strcasecmp($x['name'], $y['name']));
        return ['status' => 'ok', 'aliases' => $list];
    }
}
