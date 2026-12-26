<?php

/*
 * Copyright (c) 2026 os-qos-manager contributors
 * SPDX-License-Identifier: BSD-2-Clause
 */

namespace OPNsense\Qos;

use OPNsense\Core\Config;

/**
 * Helpers shared by the QoS Manager controllers and backend scripts.
 *
 * Nothing in here knows about a particular network: lines, gateways,
 * groups and interfaces all come from the firewall's own configuration.
 */
class QosCommon
{
    /** Fallback when the package version file is missing (development copy). */
    public const VERSION = '2.0.1';
    /** Bumped only on a breaking API change; additions keep the number. */
    public const API_VERSION = 1;
    public const PACKAGE_NAME = 'qos-manager';

    public const BACKUP_DIR = '/conf/qos-backups';
    public const BACKUP_PATTERN = '/^config-before-qos-([a-z0-9-]{1,64})-(\d{8}-\d{6})\.xml$/';
    public const STATE_DIR = '/var/db/qos';
    public const RUNTIME_FILE = '/var/db/qos/runtime.json';
    public const OVERFLOW_TABLE = 'QOS_OVERFLOW_DEVICES';
    public const OVERFLOW_RULE = 'QOS GUI: device overflow';
    public const DEVICE_RULE_PREFIX = 'QOS GUI device route: ';
    public const PORT_POLICY_PREFIX = 'QOS GUI port policy: ';
    public const POLICY_RULE_PREFIX = 'QOS GUI policy: ';
    public const LOCAL_NETWORKS = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', '169.254.0.0/16'];

    private static ?Qos $model = null;

    public static function model(bool $fresh = false): Qos
    {
        if (self::$model === null || $fresh) {
            self::$model = new Qos();
        }
        return self::$model;
    }

    /* ------------------------------------------------------------------ */
    /* version                                                             */
    /* ------------------------------------------------------------------ */

    public static function pluginVersion(): string
    {
        $file = '/usr/local/opnsense/version/' . self::PACKAGE_NAME;
        if (is_readable($file)) {
            $info = json_decode((string)file_get_contents($file), true);
            if (is_array($info) && !empty($info['product_version'])) {
                return (string)$info['product_version'];
            }
        }
        return self::VERSION;
    }

    /* ------------------------------------------------------------------ */
    /* audit log (syslog, shown under the plugin's log tab)                */
    /* ------------------------------------------------------------------ */

    public static function logChange(string $action, string $detail): void
    {
        $action = preg_replace('/[^a-z0-9_]/', '', strtolower($action));
        // one line, printable only: request values end up in here
        $detail = preg_replace('/[^\x20-\x7e]/', '?', $detail);
        $user = !empty($_SESSION['Username']) ? (string)$_SESSION['Username'] : 'api';
        $user = preg_replace('/[^A-Za-z0-9_.@-]/', '?', $user);
        openlog('qos_gui', LOG_ODELAY, LOG_USER);
        syslog(LOG_NOTICE, sprintf('[%s] %s (by %s)', $action, substr($detail, 0, 900), $user));
        closelog();
    }

    /* ------------------------------------------------------------------ */
    /* configuration backups                                               */
    /* ------------------------------------------------------------------ */

    /**
     * Snapshot config.xml before a write. Returns the backup path, or null
     * when no restore point could be made; callers must then abort.
     */
    public static function backupConfig(string $action): ?string
    {
        $action = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($action)), '-');
        $action = substr($action !== '' ? $action : 'change', 0, 64);
        if (!is_dir(self::BACKUP_DIR) && !@mkdir(self::BACKUP_DIR, 0700, true) && !is_dir(self::BACKUP_DIR)) {
            return null;
        }
        @chmod(self::BACKUP_DIR, 0700);
        $path = sprintf('%s/config-before-qos-%s-%s.xml', self::BACKUP_DIR, $action, date('Ymd-His'));
        $n = 1;
        while (file_exists($path)) {
            // two writes within one second: keep both
            $path = sprintf('%s/config-before-qos-%s%d-%s.xml', self::BACKUP_DIR, $action, ++$n, date('Ymd-His'));
        }
        if (!@copy('/conf/config.xml', $path)) {
            return null;
        }
        @chmod($path, 0600);
        self::pruneBackups();
        return $path;
    }

    public static function listBackups(): array
    {
        $entries = [];
        foreach (glob(self::BACKUP_DIR . '/config-before-qos-*.xml') ?: [] as $path) {
            $filename = basename($path);
            if (!preg_match(self::BACKUP_PATTERN, $filename, $m)) {
                continue;
            }
            $entries[] = [
                'filename' => $filename,
                'action' => str_replace('-', ' ', $m[1]),
                'timestamp' => $m[2],
                'mtime' => filemtime($path),
                'size_bytes' => filesize($path),
            ];
        }
        usort($entries, fn($a, $b) => $b['mtime'] <=> $a['mtime'] ?: strcmp($b['filename'], $a['filename']));
        return $entries;
    }

    private static function pruneBackups(): void
    {
        $keep = (int)(string)self::model()->general->backup_keep;
        if ($keep <= 0) {
            return; /* 0 = keep every backup */
        }
        $keep = max(5, $keep);
        foreach (array_slice(self::listBackups(), $keep) as $old) {
            @unlink(self::BACKUP_DIR . '/' . $old['filename']);
        }
    }

    /** Put a backup (full path) back in place and reload the in-memory config. */
    public static function restoreConfig(string $path): bool
    {
        if (!is_file($path)) {
            return false;
        }
        $ok = Config::getInstance()->restoreBackup($path);
        self::$model = null;
        return (bool)$ok;
    }

    /* ------------------------------------------------------------------ */
    /* gateways, groups and the gateway choices offered to the user        */
    /* ------------------------------------------------------------------ */

    /** name => [name, interface, if, address, label, type=gateway] (IPv4 only) */
    public static function gateways(): array
    {
        $out = [];
        try {
            $all = (new \OPNsense\Routing\Gateways())->gatewaysIndexedByName(false, false, true);
        } catch (\Throwable $e) {
            $all = [];
        }
        foreach ($all as $name => $gw) {
            if (($gw['ipprotocol'] ?? 'inet') !== 'inet') {
                continue;
            }
            $out[(string)$name] = [
                'name' => (string)$name,
                'type' => 'gateway',
                'interface' => (string)($gw['interface'] ?? ''),
                'if' => (string)($gw['if'] ?? ''),
                'address' => (string)($gw['gateway'] ?? ''),
                'label' => (string)($gw['descr'] ?? $name),
            ];
        }
        return $out;
    }

    /** name => [name, label, tiers => [[gw,...], ...], poolopts, type=group] */
    public static function gatewayGroups(): array
    {
        $out = [];
        try {
            $mdl = new \OPNsense\Routing\GatewayGroups();
            foreach ($mdl->gateway_group->iterateItems() as $grp) {
                $tiers = [];
                foreach (['item', 'item2', 'item3', 'item4', 'item5'] as $prop) {
                    $members = array_values(array_filter(explode(',', (string)$grp->$prop)));
                    if ($members) {
                        $tiers[] = $members;
                    }
                }
                $name = (string)$grp->name;
                $out[$name] = [
                    'name' => $name,
                    'type' => 'group',
                    'label' => (string)$grp->descr !== '' ? (string)$grp->descr : $name,
                    'tiers' => $tiers,
                    'poolopts' => (string)$grp->poolopts,
                ];
            }
        } catch (\Throwable $e) {
            // older layouts: no groups offered
        }
        return $out;
    }

    public static function isGatewayGroup(string $name): bool
    {
        return isset(self::gatewayGroups()[$name]);
    }

    /**
     * The gateway choices offered for device routing and policies.
     * key => [key, gateway, label, type, exists]
     *
     * When Settings > Gateway choices has entries, exactly those are used
     * (this keeps short stable keys such as "wan" for API clients). Without
     * entries every IPv4 gateway and every gateway group is offered, keyed
     * by its lower-cased name.
     */
    public static function gatewayChoices(): array
    {
        $gateways = self::gateways();
        $groups = self::gatewayGroups();
        $choices = [];
        foreach (self::model()->gateway_choices->choice->iterateItems() as $c) {
            $gw = (string)$c->gateway;
            $known = $gateways[$gw] ?? $groups[$gw] ?? null;
            $choices[(string)$c->key] = [
                'key' => (string)$c->key,
                'gateway' => $gw,
                'label' => (string)$c->label !== '' ? (string)$c->label : ($known['label'] ?? $gw),
                'type' => $known['type'] ?? 'missing',
                'exists' => $known !== null,
            ];
        }
        if ($choices) {
            return $choices;
        }
        foreach (array_merge($gateways, $groups) as $name => $info) {
            $key = strtolower(preg_replace('/[^A-Za-z0-9_]/', '_', $name));
            if (!preg_match('/^[a-z]/', $key)) {
                $key = 'gw_' . $key;
            }
            $key = substr($key, 0, 32);
            $base = $key;
            $i = 2;
            while (isset($choices[$key])) {
                $key = substr($base, 0, 28) . '_' . $i++;
            }
            $choices[$key] = [
                'key' => $key,
                'gateway' => $name,
                'label' => $info['type'] === 'group' ? sprintf('%s (group)', $info['label']) : $info['label'],
                'type' => $info['type'],
                'exists' => true,
            ];
        }
        return $choices;
    }

    /**
     * Resolve a gateway_choice from a request: a choice key, or the exact
     * name of an existing gateway or group. Returns the gateway name or null.
     */
    public static function resolveChoice(string $choice): ?string
    {
        $choices = self::gatewayChoices();
        if (isset($choices[$choice]) && $choices[$choice]['exists']) {
            return $choices[$choice]['gateway'];
        }
        if (isset(self::gateways()[$choice]) || isset(self::gatewayGroups()[$choice])) {
            return $choice;
        }
        return null;
    }

    /** Reverse lookup used for listing: gateway name => choice key (or the name). */
    public static function choiceForGateway(string $gateway): string
    {
        foreach (self::gatewayChoices() as $key => $c) {
            if ($c['gateway'] === $gateway) {
                return $key;
            }
        }
        return $gateway;
    }

    /* ------------------------------------------------------------------ */
    /* lines                                                               */
    /* ------------------------------------------------------------------ */

    /** pipe uuid => number */
    public static function pipeNumbers(): array
    {
        $map = [];
        try {
            $shaper = new \OPNsense\TrafficShaper\TrafficShaper();
            foreach ($shaper->pipes->pipe->iterateItems() as $uuid => $pipe) {
                $map[(string)$uuid] = (int)(string)$pipe->number;
            }
        } catch (\Throwable $e) {
            // shaper model unavailable
        }
        return $map;
    }

    /** Enabled lines, keyed by name, with resolved pipe numbers and interface. */
    public static function lines(bool $includeDisabled = false): array
    {
        $pipes = self::pipeNumbers();
        $gateways = self::gateways();
        $out = [];
        foreach (self::model()->lines->line->iterateItems() as $uuid => $line) {
            if (!$includeDisabled && (string)$line->enabled !== '1') {
                continue;
            }
            $name = (string)$line->name;
            $gw = (string)$line->gateway;
            $out[$name] = [
                'uuid' => (string)$uuid,
                'name' => $name,
                'label' => (string)$line->description !== '' ? (string)$line->description : strtoupper($name),
                'enabled' => (string)$line->enabled === '1',
                'gateway' => $gw,
                'gateway_exists' => isset($gateways[$gw]),
                'interface' => $gateways[$gw]['interface'] ?? '',
                'if' => $gateways[$gw]['if'] ?? '',
                'gateway_address' => $gateways[$gw]['address'] ?? '',
                'pipe_down' => $pipes[(string)$line->pipe_down] ?? null,
                'pipe_up' => $pipes[(string)$line->pipe_up] ?? null,
                'pipe_down_uuid' => (string)$line->pipe_down,
                'pipe_up_uuid' => (string)$line->pipe_up,
                'adaptive' => (string)$line->adaptive === '1',
                'min_down' => (int)(string)$line->min_down,
                'max_down' => (int)(string)$line->max_down,
                'min_up' => (int)(string)$line->min_up,
                'max_up' => (int)(string)$line->max_up,
                'ping_target' => (string)$line->ping_target,
                'nettest' => (string)$line->nettest === '1',
            ];
        }
        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* interfaces                                                          */
    /* ------------------------------------------------------------------ */

    /** Static IPv4 interfaces: name => [ip, subnet] */
    public static function interfaceMap(): array
    {
        $cfg = Config::getInstance()->object();
        $map = [];
        foreach ($cfg->interfaces->children() as $name => $if) {
            if ((string)$if->if === 'lo0' || $name === 'lo0') {
                continue;
            }
            $ip = (string)$if->ipaddr;
            $subnet = (string)$if->subnet;
            if ($subnet !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $map[(string)$name] = ['ip' => $ip, 'subnet' => (int)$subnet];
            }
        }
        return $map;
    }

    /** name => label for every configured interface except loopback */
    public static function interfaceLabels(): array
    {
        $labels = [];
        foreach (Config::getInstance()->object()->interfaces->children() as $name => $if) {
            if ((string)$if->if === 'lo0' || $name === 'lo0') {
                continue;
            }
            $d = trim((string)$if->descr);
            $labels[(string)$name] = $d !== '' ? $d : strtoupper((string)$name);
        }
        return $labels;
    }

    /**
     * LAN-side interfaces: static IPv4, no gateway of their own, not the
     * HA sync link, not loopback.
     */
    public static function internalInterfaces(): array
    {
        $cfg = Config::getInstance()->object();
        $pfsync = isset($cfg->hasync->pfsyncinterface) ? (string)$cfg->hasync->pfsyncinterface : '';
        $out = [];
        foreach (self::interfaceMap() as $name => $net) {
            $if = $cfg->interfaces->$name;
            if ((string)$if->if === 'lo0' || $name === $pfsync) {
                continue;
            }
            if (trim((string)$if->gateway) !== '') {
                continue;
            }
            $out[] = (string)$name;
        }
        return $out;
    }

    public static function resolveInterface(string $ip): ?string
    {
        $long = ip2long($ip);
        if ($long === false) {
            return null;
        }
        foreach (self::interfaceMap() as $name => $net) {
            if ($net['subnet'] < 1 || $net['subnet'] > 32) {
                continue;
            }
            $mask = $net['subnet'] === 32 ? -1 : ~((1 << (32 - $net['subnet'])) - 1);
            if (($long & $mask) === (ip2long($net['ip']) & $mask)) {
                return $name;
            }
        }
        return null;
    }

    /* ------------------------------------------------------------------ */
    /* validation helpers                                                  */
    /* ------------------------------------------------------------------ */

    public static function aliasNames(): array
    {
        $names = [];
        try {
            foreach ((new \OPNsense\Firewall\Alias())->aliases->alias->iterateItems() as $a) {
                $names[] = (string)$a->name;
            }
        } catch (\Throwable $e) {
            // no alias model
        }
        return $names;
    }

    /**
     * A source/destination value: "any", an IPv4/IPv6 address or CIDR, an
     * existing alias name, or a comma list of addresses/CIDRs.
     */
    public static function isValidEndpoint(string $value): bool
    {
        if ($value === 'any' || $value === '(self)') {
            return true;
        }
        $ifaces = array_keys(self::interfaceLabels());
        if (in_array($value, $ifaces, true) || in_array(preg_replace('/ip$/', '', $value), $ifaces, true)) {
            return true; // interface network ("lan") or interface address ("lanip")
        }
        if (strlen($value) > 1024) {
            return false;
        }
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,31}$/', $value)) {
            return in_array($value, self::aliasNames(), true);
        }
        foreach (explode(',', $value) as $item) {
            if (!self::isValidCidr(trim($item))) {
                return false;
            }
        }
        return true;
    }

    public static function isValidCidr(string $item): bool
    {
        $parts = explode('/', $item, 2);
        if (!filter_var($parts[0], FILTER_VALIDATE_IP)) {
            return false;
        }
        if (count($parts) === 2) {
            $max = str_contains($parts[0], ':') ? 128 : 32;
            return ctype_digit($parts[1]) && (int)$parts[1] <= $max;
        }
        return true;
    }

    /** port, low-high or low:high range, comma list of those, or an alias name */
    public static function isValidPort(string $value): bool
    {
        if ($value === '') {
            return true;
        }
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,31}$/', $value)) {
            return in_array($value, self::aliasNames(), true);
        }
        if (!preg_match('/^\d{1,5}([:-]\d{1,5})?(,\d{1,5}([:-]\d{1,5})?)*$/', $value) || strlen($value) > 255) {
            return false;
        }
        foreach (preg_split('/[,:-]/', $value) as $p) {
            if ((int)$p < 1 || (int)$p > 65535) {
                return false;
            }
        }
        return true;
    }

    /* ------------------------------------------------------------------ */
    /* runtime helpers                                                     */
    /* ------------------------------------------------------------------ */

    /** Drop pf states; every argument is validated as an address or CIDR first. */
    public static function killStates(string $src, ?string $dst = null): void
    {
        if (!self::isValidCidr($src) || ($dst !== null && !self::isValidCidr($dst))) {
            return;
        }
        $cmd = '/sbin/pfctl -k ' . escapeshellarg($src);
        if ($dst !== null) {
            $cmd .= ' -k ' . escapeshellarg($dst);
        }
        exec($cmd . ' > /dev/null 2>&1');
    }

    /** master, backup or standalone */
    public static function carpRole(): string
    {
        $out = [];
        exec('/sbin/ifconfig -a 2>/dev/null', $out);
        $text = implode("\n", $out);
        if (!str_contains($text, 'carp:')) {
            return 'standalone';
        }
        return str_contains($text, 'carp: BACKUP') ? 'backup' : 'master';
    }

    /**
     * Write the runtime file the backend scripts read (no shell sourcing:
     * plain JSON). Called on every apply and before the daemons start.
     */
    public static function writeRuntime(): bool
    {
        $mdl = self::model(true);
        $gateways = self::gateways();
        $groups = self::gatewayGroups();
        $general = [];
        foreach ($mdl->general->iterateItems() as $key => $node) {
            $general[$key] = (string)$node;
        }
        $section = function ($node) {
            $out = [];
            foreach ($node->iterateItems() as $key => $item) {
                $out[$key] = (string)$item;
            }
            return $out;
        };
        $overflow = $section($mdl->overflow);
        $follow = array_values(array_filter(explode(',', $overflow['follow_gateways'])));
        $group = (string)$mdl->wanpolicy->group;
        if ($group !== '') {
            $follow[] = $group;
        }
        $overflow['follow_gateways'] = array_values(array_unique($follow));
        $overflow['exclude'] = array_values(array_filter(explode(',', $overflow['exclude'])));
        $overflow['interfaces'] = $overflow['interfaces'] !== ''
            ? explode(',', $overflow['interfaces']) : self::internalInterfaces();
        // never move the firewall itself or a next hop on a LAN
        $infra = [];
        foreach (self::interfaceMap() as $net) {
            $infra[] = $net['ip'];
        }
        foreach ($gateways as $gw) {
            if (filter_var($gw['address'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $infra[] = $gw['address'];
            }
        }
        $cfg = Config::getInstance()->object();
        if (isset($cfg->virtualip->vip)) {
            foreach ($cfg->virtualip->vip as $vip) {
                if (filter_var((string)$vip->subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $infra[] = (string)$vip->subnet;
                }
            }
        }
        $overflow['infrastructure'] = array_values(array_unique($infra));
        $overflow['table'] = self::OVERFLOW_TABLE;

        $data = [
            'version' => self::pluginVersion(),
            'generated' => date('c'),
            'general' => $general,
            'lines' => array_values(self::lines()),
            'overflow' => $overflow,
            'nettest' => $section($mdl->nettest),
            'providerdb' => $section($mdl->providerdb),
            'gateways' => $gateways,
            'groups' => $groups,
        ];
        if (!is_dir(self::STATE_DIR)) {
            @mkdir(self::STATE_DIR, 0755, true);
        }
        $tmp = self::RUNTIME_FILE . '.tmp';
        if (@file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") === false) {
            return false;
        }
        @chmod($tmp, 0644);
        return @rename($tmp, self::RUNTIME_FILE);
    }
}
