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
 * Write API (and a few reads that belong with their writes).
 *
 * Every write: POST only (CSRF is enforced by ApiControllerBase for
 * session users), validates all input, snapshots config.xml first, and
 * rolls back when the reload that applies it fails.
 */
class ControlController extends ApiControllerBase
{
    private const PREFS = '/conf/qos-priority-profile.json';
    private const LEGACY_OVERFLOW_RULES = ['QOS GUI: device overflow to WEWAN'];
    private const RETIRED_OVERFLOW_RULE = 'QOS GUI: WAN overflow protection';
    private const DEFAULTS = [
        'dns_ack' => 150, 'browsing' => 100, 'streaming' => 100,
        'gaming' => 60, 'voip' => 40, 'video_calls' => 100,
        'social' => 60, 'downloads' => 40, 'cloud_backup' => 40,
        'bulk_p2p' => 20, 'default_traffic' => 60,
    ];
    /** queue description marker used for automatic discovery: QOS_<MARKER>_ */
    private const QUEUE_MARKERS = [
        'dns_ack' => 'PRIORITY', 'gaming' => 'GAMING', 'voip' => 'VOIP', 'streaming' => 'STREAMING',
        'browsing' => 'BROWSING', 'video_calls' => 'VIDEO_CALLS', 'social' => 'SOCIAL',
        'downloads' => 'DOWNLOADS', 'cloud_backup' => 'CLOUD_BACKUP', 'bulk_p2p' => 'BULK_P2P',
    ];
    private const CAKE_DNCTL = '/usr/local/libexec/cake/dnctl';

    private function failed(string $message, array $extra = []): array
    {
        return ['status' => 'failed', 'message' => $message] + $extra;
    }

    private function notPost(): ?array
    {
        return $this->request->isPost() ? null : $this->failed('This endpoint needs a POST request');
    }

    private function post(string $key, string $default = ''): string
    {
        $value = $this->request->getPost($key, 'string', $default);
        return is_string($value) ? trim($value) : $default;
    }

    /* ================================================================== */
    /* priorities                                                          */
    /* ================================================================== */

    /** category => [queue numbers]; settings first, else QOS_<MARKER>_ descriptions */
    private function categoryQueues(): array
    {
        $mdl = Q::model();
        $cfg = Config::getInstance()->object();
        $result = [];
        foreach (Qos::CATEGORIES as $key => $label) {
            $field = $key . '_queues';
            $explicit = array_values(array_filter(explode(',', (string)$mdl->priorities->$field), 'strlen'));
            if ($explicit) {
                $result[$key] = $explicit;
                continue;
            }
            $found = [];
            if (isset($cfg->OPNsense->TrafficShaper->queues->queue)) {
                foreach ($cfg->OPNsense->TrafficShaper->queues->queue as $q) {
                    if (str_contains((string)$q->description, 'QOS_' . self::QUEUE_MARKERS[$key] . '_')) {
                        $found[] = (string)$q->number;
                    }
                }
            }
            $result[$key] = $found;
        }
        return $result;
    }

    private function currentWeights(): array
    {
        $groups = $this->categoryQueues();
        $found = [];
        $cfg = Config::getInstance()->object();
        if (isset($cfg->OPNsense->TrafficShaper->queues->queue)) {
            foreach ($cfg->OPNsense->TrafficShaper->queues->queue as $q) {
                foreach ($groups as $key => $numbers) {
                    if (in_array((string)$q->number, $numbers, true)) {
                        $found[$key][] = (int)(string)$q->weight;
                    }
                }
            }
        }
        $result = [];
        foreach (Qos::CATEGORIES as $key => $label) {
            $values = array_values(array_unique($found[$key] ?? []));
            $result[$key] = [
                'label' => $label,
                'weight' => $values[0] ?? 0,
                'consistent' => count($values) === 1,
                'queues' => $groups[$key],
                'configured' => count($groups[$key]) > 0,
            ];
        }
        return $result;
    }

    private function preferences(): array
    {
        $saved = is_readable(self::PREFS) ? json_decode((string)file_get_contents(self::PREFS), true) : [];
        $prefs = self::DEFAULTS;
        foreach (is_array($saved) ? $saved : [] as $key => $value) {
            if (isset(self::DEFAULTS[$key]) && is_numeric($value)) {
                $prefs[$key] = max(1, min(200, (int)$value));
            }
        }
        return $prefs;
    }

    /** Read weights from the request; returns [requested, prefs] or an error string. */
    private function requestedWeights()
    {
        $requested = [];
        $groups = $this->currentWeights();
        $saved = $this->preferences();
        foreach (Qos::CATEGORIES as $key => $label) {
            $raw = $this->request->getPost($key, 'int', null);
            if ($raw === null || $raw === '') {
                $raw = $groups[$key]['weight'] ?: $saved[$key];
            }
            $requested[$key] = (int)$raw;
            if ($requested[$key] < 1 || $requested[$key] > 200) {
                return "$key must be between 1 and 200";
            }
        }
        $prefs = [];
        foreach (self::DEFAULTS as $key => $old) {
            $prefs[$key] = $requested[$key] ?? (int)$this->request->getPost($key, 'int', $saved[$key]);
            if ($prefs[$key] < 1 || $prefs[$key] > 200) {
                return "$key has an invalid priority";
            }
        }
        return [$requested, $prefs];
    }

    public function prioritiesAction()
    {
        return [
            'status' => 'ok',
            'groups' => $this->currentWeights(),
            'preferences' => $this->preferences(),
            'limits' => ['min' => 1, 'max' => 200],
        ];
    }

    public function previewPrioritiesAction()
    {
        if ($err = $this->notPost()) {
            return $err;
        }
        $req = $this->requestedWeights();
        if (is_string($req)) {
            return $this->failed($req);
        }
        [$requested, $prefs] = $req;
        $current = $this->currentWeights();
        $changes = [];
        foreach ($current as $key => $group) {
            if ($group['configured'] && $requested[$key] !== $group['weight']) {
                $changes[] = ['category' => $group['label'], 'from' => $group['weight'], 'to' => $requested[$key], 'queues' => $group['queues']];
            }
        }
        $pending = [];
        $saved = $this->preferences();
        foreach ($prefs as $key => $value) {
            if (!(isset($current[$key]) && $current[$key]['configured']) && $value !== (int)$saved[$key]) {
                $pending[] = $key;
            }
        }
        return ['status' => 'ok', 'changes' => $changes, 'pending_profile_changes' => $pending, 'reload_required' => count($changes) > 0];
    }

    private function reloadShaper(): bool
    {
        $backend = new Backend();
        $backend->configdRun('template reload OPNsense/IPFW');
        $out = trim($backend->configdRun('ipfw reload'));
        return $out === '' || str_contains($out, 'OK');
    }

    public function applyPrioritiesAction()
    {
        if ($err = $this->notPost()) {
            return $err;
        }
        $req = $this->requestedWeights();
        if (is_string($req)) {
            return $this->failed($req);
        }
        [$requested, $prefs] = $req;
        $before = $this->currentWeights();
        $groups = $this->categoryQueues();
        $backup = Q::backupConfig('priority');
        if ($backup === null) {
            return $this->failed('Could not create configuration backup');
        }
        file_put_contents(self::PREFS, json_encode($prefs, JSON_PRETTY_PRINT) . "\n", LOCK_EX);

        $changed = 0;
        $cfg = Config::getInstance()->object();
        if (isset($cfg->OPNsense->TrafficShaper->queues->queue)) {
            foreach ($cfg->OPNsense->TrafficShaper->queues->queue as $q) {
                foreach ($groups as $key => $numbers) {
                    if (in_array((string)$q->number, $numbers, true) && (string)$q->weight !== (string)$requested[$key]) {
                        $q->weight = (string)$requested[$key];
                        $changed++;
                    }
                }
            }
        }
        if ($changed > 0) {
            Config::getInstance()->save();
            if (!$this->reloadShaper()) {
                Q::restoreConfig($backup);
                $this->reloadShaper();
                return $this->failed('Reload failed; configuration was rolled back', ['backup' => $backup]);
            }
        }
        Q::logChange('priorities', 'Applied priority weights: ' . json_encode($prefs));
        return ['status' => 'ok', 'before' => $before, 'after' => $this->currentWeights(), 'backup' => $backup];
    }

    /* ================================================================== */
    /* provider database and network tests                                 */
    /* ================================================================== */

    public function updateDatabaseAction()
    {
        if ($err = $this->notPost()) {
            return $err;
        }
        Q::writeRuntime();
        $output = trim((new Backend())->configdRun('qos update'));
        Q::logChange('provider_db', 'Manually triggered provider database refresh');
        return ['status' => str_contains($output, 'failed_categories=0') ? 'ok' : 'completed', 'output' => $output];
    }

    /** Lines that may be tested (enabled, network test on). "all" and "wangrp" test them all. */
    public static function nettestTargets(): array
    {
        $targets = [];
        foreach (Q::lines() as $name => $line) {
            if ($line['nettest']) {
                $targets[] = $name;
            }
        }
        return $targets;
    }

    public function runNetTestAction()
    {
        if ($err = $this->notPost()) {
            return $err;
        }
        $target = $this->post('target');
        $mode = $this->post('mode');
        $valid = array_merge(self::nettestTargets(), ['all', 'wangrp']);
        if (!in_array($target, $valid, true)) {
            return $this->failed('Invalid target', ['targets' => $valid]);
        }
        if (!in_array($mode, ['bufferbloat', 'speedtest', 'upload'], true)) {
            return $this->failed('Invalid mode');
        }
        Q::writeRuntime();
        $output = trim((new Backend())->configdpRun('qos nettest', [$target, $mode]));
        $decoded = json_decode($output, true);
        if (!is_array($decoded)) {
            return $this->failed('Test did not return a valid result', ['raw' => substr($output, 0, 500)]);
        }
        if (isset($decoded['error'])) {
            return $this->failed((string)$decoded['error']);
        }
        Q::logChange('nettest', "Ran $mode test on $target");
        return ['status' => 'ok'] + $decoded;
    }

    /* ================================================================== */
    /* device routing                                                      */
    /* ================================================================== */

    private function localAlias(): string
    {
        return (string)Q::model()->general->local_alias;
    }

    /**
     * A device rule routes "everything not local": destination any, or the
     * local-networks alias inverted. Keep in sync with the fields written in
     * applyDeviceGateway().
     */
    private function isDeviceRuleDestination(\SimpleXMLElement $r): bool
    {
        $dest = (string)$r->destination_net;
        return $dest === 'any' || $dest === '' || ($dest === $this->localAlias() && (string)$r->destination_not === '1');
    }

    private function isWholeDeviceRule(\SimpleXMLElement $r, ?string $ip = null): bool
    {
        $src = (string)$r->source_net;
        return ($ip === null ? filter_var($src, FILTER_VALIDATE_IP) !== false : $src === $ip)
            && (string)$r->gateway !== ''
            && $this->isDeviceRuleDestination($r)
            && in_array(strtolower((string)$r->protocol), ['any', 'ip', ''], true);
    }

    private function resolveHostname(string $ip): string
    {
        static $leaseMap = null;
        if ($leaseMap === null) {
            $leaseMap = [];
            $isc = '/var/dhcpd/var/db/dhcpd.leases';
            $content = is_readable($isc) ? @file_get_contents($isc) : false;
            if ($content !== false && preg_match_all('/lease ([0-9.]+) \{(.*?)\n\}/s', $content, $blocks, PREG_SET_ORDER)) {
                foreach ($blocks as $block) {
                    if (str_contains($block[2], 'binding state active')
                        && preg_match('/client-hostname "([^"]*)"/', $block[2], $hm) && $hm[1] !== '') {
                        $leaseMap[$block[1]] = $hm[1];
                    }
                }
            }
            foreach (glob('/var/db/kea/kea-leases4.csv*') ?: [] as $path) {
                foreach (@file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                    $f = str_getcsv($line, ',', '"', '\\');
                    if (count($f) > 8 && filter_var($f[0], FILTER_VALIDATE_IP) && $f[8] !== '') {
                        $leaseMap[$f[0]] = rtrim($f[8], '.');
                    }
                }
            }
            $dnsmasq = '/var/db/dnsmasq.leases';
            foreach (is_readable($dnsmasq) ? (@file($dnsmasq, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
                $f = preg_split('/\s+/', $line);
                if (count($f) >= 4 && filter_var($f[2], FILTER_VALIDATE_IP) && $f[3] !== '*') {
                    $leaseMap[$f[2]] = $f[3];
                }
            }
        }
        return (string)($leaseMap[$ip] ?? '');
    }

    private function outboundNatMode(): string
    {
        $cfg = Config::getInstance()->object();
        return isset($cfg->nat->outbound->mode) ? (string)$cfg->nat->outbound->mode : 'automatic';
    }

    /**
     * A device routed to a gateway whose next hop sits on another internal
     * interface (a router on a LAN, for example) must be NATed there. Only
     * manual outbound NAT in hybrid/advanced mode is touched; otherwise a
     * note is returned for the response.
     */
    private function ensureOutboundNat(string $iface, string $gatewayName): ?string
    {
        if (Q::isGatewayGroup($gatewayName)) {
            return null; // spans several interfaces; automatic NAT covers WAN egress
        }
        $gw = Q::gateways()[$gatewayName] ?? null;
        $natIface = $gw['interface'] ?? '';
        if ($natIface === '' || $natIface === $iface) {
            return null; // same network: the next hop answers the device directly
        }
        $cfg = Config::getInstance()->object();
        $ifNode = $cfg->interfaces->$natIface;
        $wanLike = $ifNode !== null && (trim((string)$ifNode->gateway) !== ''
            || in_array((string)$ifNode->ipaddr, ['dhcp', 'pppoe'], true)
            || !in_array($natIface, Q::internalInterfaces(), true));
        if ($wanLike) {
            return null; // automatic outbound NAT handles WAN-type interfaces
        }
        if (!in_array($this->outboundNatMode(), ['hybrid', 'advanced'], true)) {
            return "Gateway $gatewayName is on internal interface $natIface: outbound NAT for $iface via $natIface is needed. "
                . 'Switch Firewall > NAT > Outbound to hybrid mode to let this plugin add it.';
        }
        if (isset($cfg->nat->outbound->rule)) {
            foreach ($cfg->nat->outbound->rule as $r) {
                if ((string)$r->source->network === $iface && (string)$r->interface === $natIface) {
                    return null;
                }
            }
        }
        $rule = $cfg->nat->outbound->addChild('rule');
        $rule->addChild('source')->addChild('network', $iface);
        $rule->addChild('destination')->addChild('any', '1');
        $rule->addChild('descr', htmlspecialchars("QOS GUI: outbound NAT for $iface via $natIface (gateway $gatewayName)", ENT_XML1 | ENT_COMPAT, 'UTF-8'));
        $rule->addChild('interface', $natIface);
        $rule->addChild('ipprotocol', 'inet');
        $rule->addChild('targetip_subnet', '0');
        $rule->addChild('log', '0');
        Q::logChange('device', "Added outbound NAT for $iface via $natIface (gateway $gatewayName)");
        return null;
    }

    /** Create the local-networks alias the device rules exclude, when missing. */
    private function ensureLocalAlias(): void
    {
        $name = $this->localAlias();
        if (in_array($name, Q::aliasNames(), true)) {
            return;
        }
        $mdl = new \OPNsense\Firewall\Alias();
        $node = $mdl->aliases->alias->Add();
        $node->enabled = '1';
        $node->name = $name;
        $node->type = 'network';
        $node->content = implode("\n", Q::LOCAL_NETWORKS);
        $node->description = 'QOS GUI: local networks, never routed out a gateway by device rules';
        $mdl->serializeToConfig(false, true);
        Q::logChange('device', "Created alias $name for local networks");
    }

    private function newUuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /** Add a rule node built from $fields; $first = before every other rule. */
    private function addRule(array $fields, bool $first): string
    {
        $cfg = Config::getInstance()->object();
        $rulesDom = dom_import_simplexml($cfg->OPNsense->Firewall->Filter->rules);
        $doc = $rulesDom->ownerDocument;
        $ruleDom = $doc->createElement('rule');
        $uuid = $this->newUuid();
        $ruleDom->setAttribute('uuid', $uuid);
        foreach ($fields as $field => $value) {
            $el = $doc->createElement($field);
            $el->appendChild($doc->createTextNode((string)$value));
            $ruleDom->appendChild($el);
        }
        if ($first && $rulesDom->firstChild !== null) {
            $rulesDom->insertBefore($ruleDom, $rulesDom->firstChild);
        } else {
            $rulesDom->appendChild($ruleDom);
        }
        return $uuid;
    }

    private function filterRules(): array
    {
        $cfg = Config::getInstance()->object();
        $rules = [];
        if (isset($cfg->OPNsense->Firewall->Filter->rules->rule)) {
            foreach ($cfg->OPNsense->Firewall->Filter->rules->rule as $r) {
                $rules[] = $r;
            }
        }
        return $rules;
    }

    private function removeNode(\SimpleXMLElement $node): void
    {
        $dom = dom_import_simplexml($node);
        $dom->parentNode->removeChild($dom);
    }

    public function devicesAction()
    {
        $seen = [];
        $discovered = [];
        $output = [];
        exec('/usr/sbin/arp -an 2>/dev/null', $output);
        foreach ($output as $line) {
            if (!preg_match('/^\S+ \(([0-9.]+)\) at ([0-9a-f:]{17})/i', $line, $m)) {
                continue;
            }
            [, $ip, $mac] = $m;
            if (isset($seen[$ip])) {
                continue;
            }
            $seen[$ip] = true;
            $discovered[] = [
                'ip' => $ip,
                'hostname' => $this->resolveHostname($ip),
                'mac' => strtolower($mac),
                'interface' => Q::resolveInterface($ip),
            ];
        }
        usort($discovered, fn($a, $b) => ip2long($a['ip']) <=> ip2long($b['ip']));

        $byIp = [];
        foreach ($this->filterRules() as $r) {
            $src = (string)$r->source_net;
            $descr = (string)$r->description;
            $isManaged = str_starts_with($descr, Q::DEVICE_RULE_PREFIX);
            if (!$isManaged && !$this->isWholeDeviceRule($r)) {
                continue;
            }
            $enabled = (string)$r->enabled === '1';
            if (isset($byIp[$src]) && $byIp[$src]['enabled'] && !$enabled) {
                continue;
            }
            $gwName = (string)$r->gateway;
            $byIp[$src] = [
                'uuid' => (string)$r->attributes()->uuid,
                'ip' => $src,
                'hostname' => $this->resolveHostname($src),
                'gateway_choice' => Q::choiceForGateway($gwName),
                'gateway' => $gwName,
                'enabled' => $enabled,
                'managed' => $isManaged,
                'description' => $descr,
            ];
        }
        $choices = Q::gatewayChoices();
        return [
            'status' => 'ok',
            'discovered' => $discovered,
            'assigned' => array_values($byIp),
            'gateway_choices' => array_keys($choices),
            'gateways' => array_values($choices),
        ];
    }

    /**
     * Write one device's gateway assignment into the in-memory config. Does
     * not save or reload, so a bulk caller pays for one reload only.
     */
    private function applyDeviceGateway(string $ip, string $choice): array
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return ['ok' => false, 'ip' => $ip, 'message' => 'Invalid device IP'];
        }
        $gateway = Q::resolveChoice($choice);
        if ($gateway === null) {
            return ['ok' => false, 'ip' => $ip, 'message' => 'Invalid gateway choice'];
        }
        $iface = Q::resolveInterface($ip);
        if ($iface === null) {
            return ['ok' => false, 'ip' => $ip, 'message' => 'Could not determine which interface this device is on'];
        }
        $note = $this->ensureOutboundNat($iface, $gateway);
        $node = null;
        foreach ($this->filterRules() as $r) {
            if ($this->isWholeDeviceRule($r, $ip)) {
                if ($node === null || (string)$r->enabled === '1') {
                    $node = $r;
                }
                if ((string)$r->enabled === '1') {
                    break;
                }
            }
        }
        if ($node === null) {
            $this->ensureLocalAlias();
            // first in file order: pf evaluates rules in order, not by "sequence"
            $this->addRule([
                'enabled' => '1', 'statetype' => 'keep', 'sequence' => '5', 'action' => 'pass', 'quick' => '1',
                'interfacenot' => '0', 'interface' => $iface, 'direction' => 'in', 'ipprotocol' => 'inet', 'protocol' => 'any',
                'source_net' => $ip, 'source_not' => '0', 'destination_net' => $this->localAlias(), 'destination_not' => '1',
                'gateway' => $gateway, 'disablereplyto' => '1', 'log' => '0', 'description' => Q::DEVICE_RULE_PREFIX . $ip,
            ], true);
        } else {
            // existing rule (managed or not): edited in place, description kept
            $node->interface = $iface;
            $node->gateway = $gateway;
            $node->enabled = '1';
        }
        $res = ['ok' => true, 'ip' => $ip, 'interface' => $iface, 'gateway' => $gateway];
        if ($note !== null) {
            $res['nat_warning'] = $note;
        }
        return $res;
    }

    private function filterReloadOk(string $out): bool
    {
        return str_contains($out, 'OK') || str_contains($out, 'done');
    }

    /** save, reload the filter, roll back on failure; null on success, else an error response */
    private function saveAndReloadFilter(string $backup, array $extra = []): ?array
    {
        Config::getInstance()->save();
        $backend = new Backend();
        $out = trim($backend->configdRun('filter reload'));
        if ($out !== '' && !$this->filterReloadOk($out)) {
            Q::restoreConfig($backup);
            $backend->configdRun('filter reload');
            return $this->failed('Filter reload failed; configuration was rolled back', ['backup' => $backup, 'reload_output' => $out] + $extra);
        }
        return null;
    }

    public function assignDeviceAction()
    {
        if ($err = $this->notPost()) {
            return $err;
        }
        $ip = $this->post('ip');
        $choice = $this->post('gateway_choice');
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $this->failed('Invalid device IP');
        }
        if (Q::resolveChoice($choice) === null) {
            return $this->failed('Invalid gateway choice');
        }
        $backup = Q::backupConfig('device-route');
        if ($backup === null) {
            return $this->failed('Could not create configuration backup');
        }
        $result = $this->applyDeviceGateway($ip, $choice);
        if (!$result['ok']) {
            return $this->failed($result['message']);
        }
        if ($err = $this->saveAndReloadFilter($backup)) {
            return $err;
        }
        Q::killStates($ip);
        Q::logChange('device', "Assigned {$result['ip']} -> {$result['gateway']}");
        $resp = ['status' => 'ok', 'ip' => $result['ip'], 'interface' => $result['interface'], 'gateway' => $result['gateway'], 'backup' => $backup];
        if (isset($result['nat_warning'])) {
            $resp['nat_warning'] = $result['nat_warning'];
        }
        return $resp;
    }

    public function bulkAssignDeviceAction()
    {
        if ($err = $this->notPost()) {
            return $err;
        }
        $ips = array_values(array_unique(array_filter(array_map('trim', explode(',', $this->post('ips'))), 'strlen')));
        $choice = $this->post('gateway_choice');
        if (empty($ips)) {
            return $this->failed('No devices selected');
        }
        if (count($ips) > 256) {
            return $this->failed('At most 256 devices at once');
        }
        if (Q::resolveChoice($choice) === null) {
            return $this->failed('Invalid gateway choice');
        }
        $backup = Q::backupConfig('bulk-device-route');
        if ($backup === null) {
            return $this->failed('Could not create configuration backup');
        }
        $results = [];
        foreach ($ips as $ip) {
            $results[] = $this->applyDeviceGateway($ip, $choice);
        }
        $ok = array_values(array_filter($results, fn($r) => $r['ok']));
        if (!$ok) {
            return $this->failed('No valid devices to update', ['results' => $results]);
        }
        if ($err = $this->saveAndReloadFilter($backup, ['results' => $results])) {
            return $err;
        }
        foreach ($ok as $r) {
            Q::killStates($r['ip']);
        }
        Q::logChange('device', 'Bulk-assigned [' . implode(', ', array_column($ok, 'ip')) . '] -> ' . $ok[0]['gateway']);
        return ['status' => 'ok', 'backup' => $backup, 'results' => $results];
    }

    public function removeDeviceAction()
    {
        if ($err = $this->notPost()) {
            return $err;
        }
        $ip = $this->post('ip');
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $this->failed('Invalid device IP');
        }
        $descr = Q::DEVICE_RULE_PREFIX . $ip;
        $managed = [];
        $foreign = [];
        foreach ($this->filterRules() as $r) {
            if ((string)$r->description === $descr) {
                $managed[] = $r;
            } elseif ($this->isWholeDeviceRule($r, $ip) && (string)$r->enabled === '1') {
                $foreign[] = $r;
            }
        }
        if (!$managed && !$foreign) {
            return $this->failed('No device routing rule found for that IP');
        }
        $backup = Q::backupConfig('device-route-remove');
        if ($backup === null) {
            return $this->failed('Could not create configuration backup');
        }
        foreach ($managed as $r) {
            $this->removeNode($r); // created by this plugin: delete
        }
        foreach ($foreign as $r) {
            $r->enabled = '0'; // someone else's rule: disable, keep its history
        }
        if ($err = $this->saveAndReloadFilter($backup)) {
            return $err;
        }
        $disabled = count($foreign) > 0;
        Q::killStates($ip);
        Q::logChange('device', ($disabled ? 'Disabled' : 'Removed') . " device route for $ip");
        return ['status' => 'ok', 'ip' => $ip, 'backup' => $backup, 'reload_output' => 'OK', 'disabled_not_deleted' => $disabled];
    }

    /* ================================================================== */
    /* scheduler per line (FQ-CoDel, or CAKE from the os-cake package)     */
    /* ================================================================== */

    private function shapedLines(): array
    {
        return array_filter(Q::lines(), fn($l) => $l['pipe_down'] !== null && $l['pipe_up'] !== null);
    }

    private function cakeInstalled(): bool
    {
        return class_exists('OPNsense\Cake\Cake') && is_file('/boot/modules/dn_cake.ko') && is_executable(self::CAKE_DNCTL);
    }

    private function runningSchedulers(): array
    {
        $bin = is_executable(self::CAKE_DNCTL) ? self::CAKE_DNCTL : '/sbin/dnctl';
        $out = [];
        exec(escapeshellarg($bin) . ' sched show 2>/dev/null', $out);
        $types = [];
        foreach ($out as $line) {
            if (preg_match('/^\s*sched\s+(\d+)\s+type\s+(\S+)/', $line, $m)) {
                $types[$m[1]] = strtoupper($m[2]);
            }
        }
        return $types;
    }

    public function schedulerStatusAction()
    {
        $installed = $this->cakeInstalled();
        $running = $this->runningSchedulers();
        $configured = [];
        if ($installed) {
            $cake = new \OPNsense\Cake\Cake();
            foreach ($cake->pipes->pipe->iterateItems() as $entry) {
                if ((string)$entry->enabled === '1') {
                    $configured[(string)$entry->pipe] = true;
                }
            }
        }
        $links = [];
        foreach ($this->shapedLines() as $name => $line) {
            $wanted = isset($configured[$line['pipe_down_uuid']]) && isset($configured[$line['pipe_up_uuid']]) ? 'cake' : 'fq_codel';
            $links[] = [
                'id' => $name,
                'label' => $line['label'],
                'selected' => $wanted,
                'running_down' => $running[(string)$line['pipe_down']] ?? 'unknown',
                'running_up' => $running[(string)$line['pipe_up']] ?? 'unknown',
            ];
        }
        $hz = [];
        exec('/sbin/sysctl -n kern.hz 2>/dev/null', $hz);
        return ['status' => 'ok', 'cake_installed' => $installed, 'kern_hz' => (int)($hz[0] ?? 0), 'links' => $links];
    }

    public function setSchedulerAction()
    {
        if ($err = $this->notPost()) {
            return $err;
        }
        $id = $this->post('link');
        $choice = $this->post('scheduler');
        $lines = $this->shapedLines();
        if (!isset($lines[$id]) || !in_array($choice, ['cake', 'fq_codel'], true)) {
            return $this->failed('Unknown line or scheduler');
        }
        if (!$this->cakeInstalled()) {
            return $this->failed('CAKE (os-cake) is not installed on this firewall');
        }
        $line = $lines[$id];
        $backup = Q::backupConfig('scheduler-' . $id . '-' . $choice);
        if ($backup === null) {
            return $this->failed('Could not create configuration backup');
        }
        $cake = new \OPNsense\Cake\Cake();
        $shaper = new \OPNsense\TrafficShaper\TrafficShaper();
        // CAKE refuses pipes with a mask and does per-host fairness itself; FQ-CoDel needs the masks back
        $roles = [
            $line['pipe_down_uuid'] => ['mask' => 'dst-ip', 'ingress' => '1'],
            $line['pipe_up_uuid'] => ['mask' => 'src-ip', 'ingress' => '0'],
        ];
        $found = 0;
        foreach ($shaper->pipes->pipe->iterateItems() as $uuid => $pipe) {
            if (!isset($roles[(string)$uuid])) {
                continue;
            }
            $found++;
            foreach (iterator_to_array($cake->pipes->pipe->iterateItems()) as $entryId => $entry) {
                if ((string)$entry->pipe === (string)$uuid) {
                    $cake->pipes->pipe->del($entryId);
                }
            }
            if ($choice === 'cake') {
                $pipe->mask = 'none';
                $entry = $cake->pipes->pipe->add();
                $entry->enabled = '1';
                $entry->pipe = (string)$uuid;
                $entry->diffserv = 'besteffort';
                $entry->ingress = $roles[(string)$uuid]['ingress'];
                $entry->description = 'QOS GUI: ' . $line['label'];
            } else {
                $pipe->mask = $roles[(string)$uuid]['mask'];
            }
        }
        if ($found !== 2) {
            return $this->failed('The shaper pipes for this line were not found');
        }
        foreach ($cake->performValidation() as $message) {
            return $this->failed((string)$message->getMessage());
        }
        $cake->serializeToConfig();
        $shaper->serializeToConfig();
        Config::getInstance()->save();
        $this->reloadShaper();

        $running = $this->runningSchedulers();
        $expected = $choice === 'cake' ? 'CAKE' : 'FQ_CODEL';
        $ok = ($running[(string)$line['pipe_down']] ?? '') === $expected && ($running[(string)$line['pipe_up']] ?? '') === $expected;
        Q::logChange('scheduler', $line['label'] . ' -> ' . $expected . ($ok ? '' : ' (not active)'));
        return [
            'status' => $ok ? 'ok' : 'failed',
            'message' => $ok ? $line['label'] . ' now uses ' . $expected
                : $line['label'] . ' did not switch to ' . $expected . '. See Firewall > Shaper for the reason.',
            'backup' => $backup,
        ];
    }

    /* ================================================================== */
    /* backups                                                             */
    /* ================================================================== */

    public function restoreBackupAction()
    {
        if ($err = $this->notPost()) {
            return $err;
        }
        $filename = basename($this->post('filename'));
        if (!preg_match(Q::BACKUP_PATTERN, $filename)) {
            return $this->failed('Not a recognized QOS backup filename');
        }
        $target = Q::BACKUP_DIR . '/' . $filename;
        if (!is_file($target)) {
            return $this->failed('Backup file not found');
        }
        $pre = Q::backupConfig('restore');
        if ($pre === null) {
            return $this->failed('Could not back up current configuration before restoring');
        }
        if (!Q::restoreConfig($target)) {
            return $this->failed('The backup could not be loaded; nothing was changed');
        }
        // the plugin only touches filter rules, NAT, aliases, gateway groups and the shaper
        $backend = new Backend();
        $filter = trim($backend->configdRun('filter reload'));
        $backend->configdRun('template reload OPNsense/IPFW');
        $shaper = trim($backend->configdRun('ipfw reload'));
        Q::writeRuntime();
        $backend->configdRun('template reload OPNsense/Qos');
        $backend->configdRun('qos restart');
        Q::logChange('restore', "Restored from $filename (pre-restore backup: " . basename($pre) . ')');
        return [
            'status' => 'ok',
            'restored_from' => $filename,
            'pre_restore_backup' => $pre,
            'filter_reload' => $filter,
            'shaper_reload' => $shaper,
            // 1.x response keys; the plugin no longer reloads these subsystems
            'interface_reload' => 'skipped',
            'wireguard_reload' => 'skipped',
        ];
    }

    /* ================================================================== */
    /* port policies                                                       */
    /* ================================================================== */

    public function addPortPolicyAction()
    {
        if ($err = $this->notPost()) {
            return $err;
        }
        $iface = $this->post('interface');
        $proto = strtolower($this->post('protocol'));
        $port = $this->post('port');
        $choice = $this->post('gateway_choice');

        if (!array_key_exists($iface, Q::interfaceMap())) {
            return $this->failed('Unknown interface');
        }
        if (!in_array($proto, ['tcp', 'udp', 'tcp/udp'], true)) {
            return $this->failed('Invalid protocol');
        }
        if (!preg_match('/^\d{1,5}(-\d{1,5})?(,\d{1,5}(-\d{1,5})?){0,31}$/', $port) || !Q::isValidPort($port)) {
            return $this->failed('Invalid port/port-range/list');
        }
        $gateway = Q::resolveChoice($choice);
        if ($gateway === null) {
            return $this->failed('Invalid gateway choice');
        }
        $descr = Q::PORT_POLICY_PREFIX . "$proto/$port on $iface";
        $backup = Q::backupConfig('port-policy');
        if ($backup === null) {
            return $this->failed('Could not create configuration backup');
        }
        $node = null;
        foreach ($this->filterRules() as $r) {
            if ((string)$r->description === $descr) {
                $node = $r;
                break;
            }
        }
        if ($node === null) {
            $this->addRule([
                'enabled' => '1', 'statetype' => 'keep', 'sequence' => '6', 'action' => 'pass', 'quick' => '1',
                'interfacenot' => '0', 'interface' => $iface, 'direction' => 'in', 'ipprotocol' => 'inet', 'protocol' => strtoupper($proto),
                'source_net' => 'any', 'source_not' => '0', 'destination_net' => 'any', 'destination_not' => '0',
                'destination_port' => $port, 'gateway' => $gateway, 'disablereplyto' => '1', 'log' => '0', 'description' => $descr,
            ], false);
        } else {
            $node->destination_port = $port;
            $node->gateway = $gateway;
            $node->enabled = '1';
        }
        if ($err = $this->saveAndReloadFilter($backup)) {
            return $err;
        }
        Q::logChange('port_policy', "Added $proto/$port on $iface -> $gateway");
        return ['status' => 'ok', 'interface' => $iface, 'protocol' => $proto, 'port' => $port, 'gateway' => $gateway, 'backup' => $backup];
    }

    public function removePortPolicyAction()
    {
        if ($err = $this->notPost()) {
            return $err;
        }
        $uuid = $this->post('uuid');
        if (!preg_match('/^[0-9a-fA-F-]{32,36}$/', $uuid)) {
            return $this->failed('Missing or invalid uuid');
        }
        $target = null;
        foreach ($this->filterRules() as $r) {
            if ((string)$r->attributes()->uuid === $uuid && str_starts_with((string)$r->description, Q::PORT_POLICY_PREFIX)) {
                $target = $r;
                break;
            }
        }
        if ($target === null) {
            return $this->failed('No matching port policy rule found');
        }
        $backup = Q::backupConfig('port-policy-remove');
        if ($backup === null) {
            return $this->failed('Could not create configuration backup');
        }
        $this->removeNode($target);
        if ($err = $this->saveAndReloadFilter($backup)) {
            return $err;
        }
        Q::logChange('port_policy', "Removed port policy rule uuid=$uuid");
        return ['status' => 'ok', 'backup' => $backup, 'reload_output' => 'OK'];
    }

    /* ================================================================== */
    /* policy rules                                                        */
    /* ================================================================== */

    /** Is this rule shown (and editable) in the policy view? */
    public static function inPolicyView(string $description): bool
    {
        if (str_starts_with($description, 'QOS GUI')) {
            return true;
        }
        $pattern = (string)Q::model()->general->policy_view_pattern;
        return Qos::isValidPattern($pattern) && preg_match(Qos::patternToRegex($pattern), $description) === 1;
    }

    private function setRuleField(\SimpleXMLElement $rule, string $field, string $value): void
    {
        if (isset($rule->$field)) {
            $rule->$field = $value;
        } else {
            $rule->addChild($field, htmlspecialchars($value, ENT_XML1 | ENT_COMPAT, 'UTF-8'));
        }
    }

    private function findRule(string $uuid): ?\SimpleXMLElement
    {
        foreach ($this->filterRules() as $r) {
            if ((string)$r->attributes()->uuid === $uuid) {
                return $r;
            }
        }
        return null;
    }

    private function policyDescription(string $action, string $src, string $dst, string $proto, string $port, string $gateway): string
    {
        return Q::POLICY_RULE_PREFIX . strtoupper($action) . " $src -> $dst ($proto"
            . ($port !== '' ? " port $port" : '') . ')' . ($gateway !== '' ? " via $gateway" : '');
    }

    public function updatePolicyRuleAction()
    {
        if ($err = $this->notPost()) {
            return $err;
        }
        $uuid = $this->post('uuid');
        $interfaces = $this->post('interfaces');
        $action = strtolower($this->post('action', 'pass'));
        $proto = strtolower($this->post('protocol', 'any'));
        $source = $this->post('source', 'any') ?: 'any';
        $sourceNot = $this->post('source_not', '0') === '1';
        $sourcePort = $this->post('source_port');
        $destination = $this->post('destination', 'any') ?: 'any';
        $destinationNot = $this->post('destination_not', '0') === '1';
        $destinationPort = $this->post('destination_port');
        $gatewayIn = $this->post('gateway');
        $sequence = $this->post('sequence', '1');
        $enabled = $this->post('enabled', '0') === '1';

        if (!preg_match('/^[0-9a-fA-F-]{32,36}$/', $uuid)) {
            return $this->failed('Missing rule UUID');
        }
        if (!in_array($action, ['pass', 'block', 'reject'], true)) {
            return $this->failed('Invalid action');
        }
        if (!in_array($proto, ['tcp', 'udp', 'tcp/udp', 'icmp', 'icmp6', 'any'], true)) {
            return $this->failed('Invalid protocol');
        }
        if (!Q::isValidEndpoint($source)) {
            return $this->failed('Invalid source');
        }
        if (!Q::isValidEndpoint($destination)) {
            return $this->failed('Invalid destination');
        }
        if (!Q::isValidPort($sourcePort) || !Q::isValidPort($destinationPort)) {
            return $this->failed('Invalid port or port alias');
        }
        if (!preg_match('/^\d{1,5}$/', $sequence) || (int)$sequence > 99999) {
            return $this->failed('Sequence must be between 0 and 99999');
        }
        $valid = array_keys(Q::interfaceLabels());
        $requested = array_values(array_unique(array_filter(array_map('trim', explode(',', $interfaces)), 'strlen')));
        if (!$requested || array_diff($requested, $valid)) {
            return $this->failed('Select at least one valid interface');
        }
        $rule = $this->findRule($uuid);
        if ($rule === null) {
            return $this->failed('Rule not found');
        }
        $description = (string)$rule->description;
        if (!self::inPolicyView($description)) {
            return $this->failed('This rule is outside the QoS policy view');
        }
        $oldSource = (string)$rule->source_net;
        $oldGateway = (string)$rule->gateway;
        $gateway = '';
        if ($gatewayIn !== '') {
            $gateway = $gatewayIn === $oldGateway ? $oldGateway : (Q::resolveChoice($gatewayIn) ?? '');
            if ($gateway === '') {
                return $this->failed('Invalid gateway');
            }
        }
        if ($action !== 'pass') {
            $gateway = '';
        }
        $backup = Q::backupConfig('policy-rule-edit');
        if ($backup === null) {
            return $this->failed('Could not create configuration backup');
        }
        $this->setRuleField($rule, 'enabled', $enabled ? '1' : '0');
        $this->setRuleField($rule, 'interface', implode(',', $requested));
        $this->setRuleField($rule, 'action', $action);
        $this->setRuleField($rule, 'protocol', $proto === 'any' ? 'any' : strtoupper($proto));
        $this->setRuleField($rule, 'source_net', $source);
        $this->setRuleField($rule, 'source_not', $sourceNot ? '1' : '0');
        $this->setRuleField($rule, 'source_port', $sourcePort);
        $this->setRuleField($rule, 'destination_net', $destination);
        $this->setRuleField($rule, 'destination_not', $destinationNot ? '1' : '0');
        $this->setRuleField($rule, 'destination_port', $destinationPort);
        $this->setRuleField($rule, 'gateway', $gateway);
        $this->setRuleField($rule, 'disablereplyto', $gateway !== '' ? '1' : '0');
        $this->setRuleField($rule, 'sequence', $sequence);
        if (str_starts_with($description, Q::POLICY_RULE_PREFIX)) {
            $this->setRuleField($rule, 'description', $this->policyDescription($action, $source, $destination, $proto, $destinationPort, $gateway));
        }
        if ($err = $this->saveAndReloadFilter($backup)) {
            return $err;
        }
        foreach (array_unique([$oldSource, $source]) as $stateSource) {
            if (filter_var($stateSource, FILTER_VALIDATE_IP)) {
                Q::killStates($stateSource);
            }
        }
        Q::logChange('policy_rule', "Updated policy rule uuid=$uuid: $action $source -> $destination ($proto)" . ($gateway !== '' ? " via $gateway" : ''));
        return ['status' => 'ok', 'uuid' => $uuid, 'backup' => $backup, 'reload_output' => 'OK'];
    }

    public function addPolicyRuleAction()
    {
        if ($err = $this->notPost()) {
            return $err;
        }
        $ip = $this->post('ip');
        $destination = $this->post('destination', 'any') ?: 'any';
        $proto = strtolower($this->post('protocol', 'any'));
        $choice = $this->post('gateway_choice', 'default') ?: 'default';
        $action = strtolower($this->post('action', 'pass'));
        $dstPort = $this->post('destination_port');
        $sequence = $this->post('sequence', '4');

        $anySource = in_array(strtolower($ip), ['any', 'all'], true);
        if ($anySource) {
            $ip = 'any';
        } elseif (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $this->failed('Invalid device IP (or "any" for every LAN-side device)');
        }
        if ($anySource && $destination === 'any') {
            return $this->failed('An "any device" rule needs a specific destination');
        }
        if (!Q::isValidEndpoint($destination)) {
            return $this->failed('Invalid destination (use "any", an alias name, or a CIDR list)');
        }
        if (!in_array($proto, ['tcp', 'udp', 'tcp/udp', 'any'], true)) {
            return $this->failed('Invalid protocol');
        }
        if (!in_array($action, ['pass', 'block', 'reject'], true)) {
            return $this->failed('Invalid action (pass, block or reject)');
        }
        if ($dstPort !== '' && ($proto === 'any' || !Q::isValidPort($dstPort))) {
            return $this->failed('Invalid destination port (it needs protocol tcp, udp or tcp/udp)');
        }
        if (!preg_match('/^\d{1,5}$/', $sequence) || (int)$sequence > 99999) {
            return $this->failed('Invalid sequence');
        }
        $gateway = '';
        if ($choice !== 'default') {
            $gateway = Q::resolveChoice($choice) ?? '';
            if ($gateway === '') {
                return $this->failed('Invalid gateway choice');
            }
        }
        if ($action !== 'pass') {
            $gateway = '';
        }
        if ($anySource) {
            $ifs = Q::internalInterfaces();
            if (!$ifs) {
                return $this->failed('No LAN-side interfaces found');
            }
            $iface = implode(',', $ifs);
        } else {
            $iface = Q::resolveInterface($ip);
            if ($iface === null) {
                return $this->failed('Could not determine which interface this device is on');
            }
        }
        $backup = Q::backupConfig('policy-rule');
        if ($backup === null) {
            return $this->failed('Could not create configuration backup');
        }
        $fields = [
            'enabled' => '1', 'statetype' => 'keep', 'sequence' => $sequence, 'action' => $action, 'quick' => '1',
            'interfacenot' => '0', 'interface' => $iface, 'direction' => 'in', 'ipprotocol' => 'inet',
            'protocol' => $proto === 'any' ? 'any' : strtoupper($proto),
            'source_net' => $ip, 'source_not' => '0', 'destination_net' => $destination, 'destination_not' => '0',
            'gateway' => $gateway, 'disablereplyto' => $gateway !== '' ? '1' : '0', 'log' => '0',
            'description' => $this->policyDescription($action, $ip, $destination, $proto, $dstPort, $gateway),
        ];
        if ($dstPort !== '') {
            $fields['destination_port'] = $dstPort;
        }
        $uuid = $this->addRule($fields, false);
        if ($err = $this->saveAndReloadFilter($backup)) {
            return $err;
        }
        if ($anySource) {
            foreach (explode(',', $destination) as $d) {
                if (Q::isValidCidr(trim($d))) {
                    Q::killStates('0.0.0.0/0', trim($d));
                }
            }
        } else {
            Q::killStates($ip);
        }
        Q::logChange('policy_rule', 'Added ' . $fields['description']);
        return ['status' => 'ok', 'uuid' => $uuid, 'ip' => $ip, 'action' => $action, 'destination' => $destination,
            'protocol' => $proto, 'destination_port' => $dstPort, 'sequence' => $sequence,
            'gateway' => $gateway ?: 'default', 'interfaces' => $iface, 'backup' => $backup];
    }

    public function removePolicyRuleAction()
    {
        if ($err = $this->notPost()) {
            return $err;
        }
        $uuid = $this->post('uuid');
        if (!preg_match('/^[0-9a-fA-F-]{32,36}$/', $uuid)) {
            return $this->failed('Missing uuid');
        }
        $rule = $this->findRule($uuid);
        if ($rule === null) {
            return $this->failed('Rule not found');
        }
        $descr = (string)$rule->description;
        if (!self::inPolicyView($descr)) {
            return $this->failed('This rule is outside the QoS policy view');
        }
        $backup = Q::backupConfig('policy-rule-remove');
        if ($backup === null) {
            return $this->failed('Could not create configuration backup');
        }
        $disabled = !str_starts_with($descr, Q::POLICY_RULE_PREFIX);
        if ($disabled) {
            $rule->enabled = '0'; // not created here: disable, keep history
        } else {
            $this->removeNode($rule);
        }
        if ($err = $this->saveAndReloadFilter($backup)) {
            return $err;
        }
        Q::logChange('policy_rule', ($disabled ? 'Disabled' : 'Removed') . " policy rule uuid=$uuid");
        return ['status' => 'ok', 'backup' => $backup, 'reload_output' => 'OK', 'disabled_not_deleted' => $disabled];
    }

    /* ================================================================== */
    /* adaptive shaping                                                    */
    /* ================================================================== */

    private function serviceStatus(): array
    {
        $out = json_decode(trim((new Backend())->configdRun('qos status')), true);
        return is_array($out) ? $out : [];
    }

    public function adaptiveStatusAction()
    {
        $status = $this->serviceStatus();
        $rates = [];
        $lines = [];
        foreach ($this->shapedLines() as $name => $line) {
            $down = (int)($status['pipes'][(string)$line['pipe_down']] ?? 0);
            $up = (int)($status['pipes'][(string)$line['pipe_up']] ?? 0);
            $rates["{$name}_down"] = $down;
            $rates["{$name}_up"] = $up;
            $lines[] = ['name' => $name, 'label' => $line['label'], 'adaptive' => $line['adaptive'],
                'down_kbit' => $down, 'up_kbit' => $up,
                'min_down' => $line['min_down'], 'max_down' => $line['max_down'],
                'min_up' => $line['min_up'], 'max_up' => $line['max_up']];
        }
        return [
            'status' => 'ok',
            'enabled' => (string)Q::model()->general->adaptive_enabled === '1',
            'running' => !empty($status['adaptive_running']),
            'rates' => $rates,
            'lines' => $lines,
        ];
    }

    public function setAdaptiveModeAction()
    {
        if ($err = $this->notPost()) {
            return $err;
        }
        $enable = $this->post('enabled') === '1';
        $mdl = Q::model();
        $mdl->general->adaptive_enabled = $enable ? '1' : '0';
        $messages = $mdl->performValidation();
        if (count($messages)) {
            foreach ($messages as $msg) {
                return $this->failed('Settings are not valid: ' . (string)$msg->getMessage());
            }
        }
        $mdl->serializeToConfig();
        Config::getInstance()->save();
        Q::writeRuntime();
        $backend = new Backend();
        $output = [];
        $output[] = trim($backend->configdRun('template reload OPNsense/Qos'));
        $output[] = trim($backend->configdRun($enable ? 'qos adaptive restart' : 'qos adaptive stop'));
        Q::logChange('adaptive_mode', $enable ? 'Enabled adaptive shaping' : 'Disabled adaptive shaping');
        return ['status' => 'ok', 'enabled' => $enable, 'output' => array_values(array_filter($output, 'strlen'))];
    }

    public function setManualRatesAction()
    {
        if ($err = $this->notPost()) {
            return $err;
        }
        if ((string)Q::model()->general->adaptive_enabled === '1') {
            return $this->failed('Disable adaptive mode first -- manual rates would be overwritten by the next automatic adjustment');
        }
        $applied = [];
        $backend = new Backend();
        foreach ($this->shapedLines() as $name => $line) {
            foreach (['down' => $line['pipe_down'], 'up' => $line['pipe_up']] as $dir => $pipe) {
                $val = $this->request->getPost("{$name}_{$dir}", 'int', null);
                if ($val === null || $val === '') {
                    continue;
                }
                $val = max(100, min(100000000, (int)$val));
                $out = trim($backend->configdpRun('qos pipe', [(string)$pipe, (string)$val, $name, $dir]));
                if ($out !== 'OK') {
                    return $this->failed("Could not set $name $dir", ['applied' => $applied, 'output' => substr($out, 0, 300)]);
                }
                $applied["{$name}_{$dir}"] = $val;
            }
        }
        if (empty($applied)) {
            return $this->failed('No rates provided');
        }
        Q::logChange('manual_rates', 'Applied manual rates: ' . json_encode($applied));
        return ['status' => 'ok', 'applied' => $applied];
    }

    /* ================================================================== */
    /* device-level overflow                                               */
    /* ================================================================== */

    /** Create or update the overflow alias and floating rule. Returns true if config changed. */
    private function ensureOverflowPlumbing(string $gateway, array $interfaces): bool
    {
        $changed = false;
        if (!in_array(Q::OVERFLOW_TABLE, Q::aliasNames(), true)) {
            $mdl = new \OPNsense\Firewall\Alias();
            $node = $mdl->aliases->alias->Add();
            $node->enabled = '1';
            $node->name = Q::OVERFLOW_TABLE;
            $node->type = 'external';
            $node->description = 'QOS GUI: devices currently moved by overflow (managed by the overflow monitor)';
            $mdl->serializeToConfig(false, true);
            $changed = true;
        }
        $this->ensureLocalAlias();
        $names = array_merge([Q::OVERFLOW_RULE], self::LEGACY_OVERFLOW_RULES);
        $have = false;
        foreach ($this->filterRules() as $r) {
            $d = (string)$r->description;
            if (in_array($d, $names, true)) {
                if ($have) {
                    $this->removeNode($r); // duplicate
                    $changed = true;
                    continue;
                }
                $have = true;
                foreach (['enabled' => '1', 'gateway' => $gateway, 'interface' => implode(',', $interfaces)] as $k => $v) {
                    if ((string)$r->$k !== $v) {
                        $r->$k = $v;
                        $changed = true;
                    }
                }
            } elseif ($d === self::RETIRED_OVERFLOW_RULE && (string)$r->enabled === '1') {
                $r->enabled = '0'; // the 1.2 subnet-wide rule must never run alongside
                $changed = true;
            }
        }
        if (!$have) {
            // multi-interface rules render as floating, ahead of per-interface rules
            $this->addRule([
                'enabled' => '1', 'statetype' => 'keep', 'sequence' => '1', 'action' => 'pass', 'quick' => '1',
                'interfacenot' => '0', 'interface' => implode(',', $interfaces), 'direction' => 'in',
                'ipprotocol' => 'inet', 'protocol' => 'any',
                'source_net' => Q::OVERFLOW_TABLE, 'source_not' => '0',
                'destination_net' => $this->localAlias(), 'destination_not' => '1',
                'gateway' => $gateway, 'disablereplyto' => '1', 'log' => '0',
                'description' => Q::OVERFLOW_RULE,
            ], true);
            $changed = true;
        }
        return $changed;
    }

    /** filter reload; an empty configd reply is checked against the live ruleset */
    private function reloadFilterApplied(string $expectInRuleset): bool
    {
        $out = trim((new Backend())->configdRun('filter reload'));
        if ($this->filterReloadOk($out)) {
            return true;
        }
        if ($out !== '') {
            return false;
        }
        for ($i = 0; $i < 24; $i++) {
            $rules = [];
            exec('/sbin/pfctl -sr 2>/dev/null', $rules);
            if (str_contains(implode("\n", $rules), $expectInRuleset)) {
                return true;
            }
            sleep(5);
        }
        return false;
    }

    public function setOverflowMonitorAction()
    {
        if ($err = $this->notPost()) {
            return $err;
        }
        $enable = $this->post('enabled') === '1';
        $mdl = Q::model();
        $backend = new Backend();
        if ($enable) {
            $target = Q::resolveChoice((string)$mdl->overflow->target_gateway);
            if ((string)$mdl->overflow->line === '' || $target === null) {
                return $this->failed('Set the watched line and an existing overflow gateway under Settings first');
            }
            $interfaces = (string)$mdl->overflow->interfaces !== ''
                ? explode(',', (string)$mdl->overflow->interfaces) : Q::internalInterfaces();
            if (!$interfaces) {
                return $this->failed('No internal interfaces found for the overflow rule');
            }
            $backup = Q::backupConfig('overflow');
            if ($backup === null) {
                return $this->failed('Could not create configuration backup');
            }
            $mdl->overflow->enabled = '1';
            foreach ($mdl->performValidation() as $msg) {
                return $this->failed('Settings are not valid: ' . (string)$msg->getMessage());
            }
            $mdl->serializeToConfig();
            $this->ensureOverflowPlumbing($target, $interfaces);
            Config::getInstance()->save();
            if (!$this->reloadFilterApplied('<' . Q::OVERFLOW_TABLE . '>')) {
                Q::restoreConfig($backup);
                $backend->configdRun('filter reload');
                return $this->failed('Filter reload failed; configuration was rolled back');
            }
            Q::writeRuntime();
            $backend->configdRun('template reload OPNsense/Qos');
            $backend->configdRun('qos overflow restart');
        } else {
            // every moved device returns to its normal path as a whole
            $backend->configdRun('qos overflow release-all');
            $mdl->overflow->enabled = '0';
            $mdl->serializeToConfig();
            Config::getInstance()->save();
            Q::writeRuntime();
            $backend->configdRun('template reload OPNsense/Qos');
            $backend->configdRun('qos overflow stop');
        }
        Q::logChange('overflow_monitor', $enable ? 'Enabled device-level overflow' : 'Disabled device-level overflow; moved devices returned');
        return ['status' => 'ok', 'enabled' => $enable];
    }

    /* ================================================================== */
    /* WAN policy of the configured gateway group                          */
    /* ================================================================== */

    /** primary/secondary: a line name, a choice key or a gateway name (no groups) */
    private function resolveGatewayParam(string $value): ?string
    {
        $lines = Q::lines();
        if (isset($lines[$value])) {
            return $lines[$value]['gateway'];
        }
        $gw = Q::resolveChoice($value);
        return ($gw !== null && !Q::isGatewayGroup($gw)) ? $gw : null;
    }

    public function setWanPolicyAction()
    {
        if ($err = $this->notPost()) {
            return $err;
        }
        $groupName = (string)Q::model()->wanpolicy->group;
        if ($groupName === '') {
            return $this->failed('No gateway group is set for the WAN policy (Settings > WAN policy group)');
        }
        $mode = $this->post('mode', 'failover');
        if (!in_array($mode, ['failover', 'roundrobin'], true)) {
            return $this->failed('mode must be failover or roundrobin');
        }
        $first = $this->resolveGatewayParam($this->post('primary'));
        if ($first === null) {
            return $this->failed('primary must be a line name or a gateway');
        }
        $groups = new \OPNsense\Routing\GatewayGroups();
        $group = null;
        foreach ($groups->gateway_group->iterateItems() as $g) {
            if ((string)$g->name === $groupName) {
                $group = $g;
                break;
            }
        }
        if ($group === null) {
            return $this->failed("Gateway group $groupName not found");
        }
        $members = [];
        foreach (['item', 'item2', 'item3', 'item4', 'item5'] as $prop) {
            foreach (array_filter(explode(',', (string)$group->$prop)) as $m) {
                $members[] = $m;
            }
        }
        $secondParam = $this->post('secondary');
        if ($secondParam !== '') {
            $second = $this->resolveGatewayParam($secondParam);
            if ($second === null) {
                return $this->failed('secondary must be a line name or a gateway');
            }
            $others = [$second];
        } else {
            $others = array_values(array_diff(array_unique($members), [$first]));
        }
        if (!$others || in_array($first, $others, true)) {
            return $this->failed('The group needs a second gateway besides the primary');
        }
        $backup = Q::backupConfig('wan-policy');
        if ($backup === null) {
            return $this->failed('Could not create configuration backup');
        }
        foreach (['item3', 'item4', 'item5'] as $prop) {
            $group->$prop = '';
        }
        if ($mode === 'failover') {
            $group->item = $first;
            $group->item2 = implode(',', $others);
            $group->poolopts = '';
        } else {
            $group->item = implode(',', array_merge([$first], $others));
            $group->item2 = '';
            $group->poolopts = 'round-robin sticky-address';
        }
        foreach ($groups->performValidation() as $msg) {
            return $this->failed('Gateway group is not valid: ' . (string)$msg->getMessage());
        }
        $groups->serializeToConfig(false, true);
        Config::getInstance()->save();
        if (!$this->reloadFilterApplied($mode === 'failover' ? 'route-to' : 'round-robin')) {
            Q::restoreConfig($backup);
            (new Backend())->configdRun('filter reload');
            return $this->failed('Filter reload failed; configuration was rolled back');
        }
        // old round-robin source nodes would keep pinning devices to the old pool
        exec('/sbin/pfctl -K 0.0.0.0/0 > /dev/null 2>&1');
        Q::logChange('wan_policy', "$groupName set to $mode, primary $first, secondary " . implode(',', $others));
        return ['status' => 'ok', 'mode' => $mode, 'primary' => $first, 'secondary' => implode(',', $others), 'backup' => $backup];
    }
}
