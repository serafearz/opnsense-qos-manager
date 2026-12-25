#!/usr/local/bin/php
<?php

/*
 * Copyright (c) 2026 os-qos-manager contributors
 * SPDX-License-Identifier: BSD-2-Clause
 *
 * Run by the package before it is removed (not on upgrade). Stops the
 * daemons, returns moved devices, puts the shaper pipes back at their
 * configured rates and, when "Clean up on uninstall" is set (default),
 * removes everything this plugin created in the firewall configuration:
 * rules whose description starts with "QOS GUI", its outbound NAT entries
 * and its aliases. A final backup is written to /conf/qos-backups first.
 * The plugin's own settings (//OPNsense/Qos) stay, so a reinstall keeps them.
 */

require_once('config.inc');

use OPNsense\Core\Backend;
use OPNsense\Core\Config;
use OPNsense\Qos\QosCommon;

$report = [];
foreach (['qos_adaptive', 'qos_overflow'] as $svc) {
    if (is_executable("/usr/local/etc/rc.d/$svc")) {
        exec("/usr/local/etc/rc.d/$svc onestop > /dev/null 2>&1");
    }
}
exec('/sbin/pfctl -t ' . escapeshellarg(QosCommon::OVERFLOW_TABLE) . ' -T flush > /dev/null 2>&1');
$report[] = 'daemons stopped, overflow table flushed';

$mdl = QosCommon::model();
$backend = new Backend();
if ((string)$mdl->general->cleanup_on_uninstall === '1') {
    $backup = QosCommon::backupConfig('uninstall');
    if ($backup === null) {
        fwrite(STDERR, "qos-manager: could not write a backup; leaving the firewall configuration untouched\n");
    } else {
        $report[] = 'backup ' . $backup;
        $cfg = Config::getInstance()->object();
        $removeNodes = [];
        if (isset($cfg->OPNsense->Firewall->Filter->rules->rule)) {
            foreach ($cfg->OPNsense->Firewall->Filter->rules->rule as $r) {
                if (str_starts_with((string)$r->description, 'QOS GUI')) {
                    $removeNodes[] = $r;
                }
            }
        }
        $rules = count($removeNodes);
        $nat = 0;
        if (isset($cfg->nat->outbound->rule)) {
            foreach ($cfg->nat->outbound->rule as $r) {
                if (str_starts_with((string)$r->descr, 'QOS GUI')) {
                    $removeNodes[] = $r;
                    $nat++;
                }
            }
        }
        foreach ($removeNodes as $node) {
            $dom = dom_import_simplexml($node);
            $dom->parentNode->removeChild($dom);
        }
        $report[] = "removed $rules firewall rules and $nat outbound NAT rules";

        // aliases created by this plugin, unless something else still uses them
        // references outside the plugin's own settings section
        $xml = preg_replace('#<Qos( [^>]*)?>.*?</Qos>#s', '', Config::getInstance()->object()->asXML());
        $aliases = new \OPNsense\Firewall\Alias();
        $removed = [];
        foreach (iterator_to_array($aliases->aliases->alias->iterateItems()) as $uuid => $alias) {
            $name = (string)$alias->name;
            $ours = str_starts_with((string)$alias->description, 'QOS GUI');
            if (!$ours) {
                continue;
            }
            $uses = preg_match_all('/>' . preg_quote($name, '/') . '</', $xml);
            if ($uses <= 1) { // only its own <name>
                $aliases->aliases->alias->del($uuid);
                $removed[] = $name;
            }
        }
        if ($removed) {
            $aliases->serializeToConfig(false, true);
        }
        $report[] = 'removed aliases: ' . ($removed ? implode(', ', $removed) : 'none');
        Config::getInstance()->save();
        $backend->configdRun('filter reload');
    }
} else {
    $report[] = 'cleanup on uninstall is off: rules and aliases kept';
}
$backend->configdRun('template reload OPNsense/IPFW');
$backend->configdRun('ipfw reload');
$report[] = 'shaper reloaded (pipes back at their configured rates)';
echo 'qos-manager: ' . implode('; ', $report) . "\n";
