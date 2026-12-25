#!/usr/local/bin/php
<?php

/*
 * Copyright (c) 2026 os-qos-manager contributors
 * SPDX-License-Identifier: BSD-2-Clause
 *
 * Copy the resolved provider addresses into the literal source/destination
 * of shaper rules whose description starts with
 *   "QOS GUI: <CATEGORY> provider download"  (source = provider addresses)
 *   "QOS GUI: <CATEGORY> provider upload"    (destination = provider addresses)
 * Literal addresses are needed: the shaper does not resolve alias names.
 * Backed up first; rolled back when the shaper reload fails.
 */

require_once('config.inc');

use OPNsense\Core\Backend;
use OPNsense\Core\Config;
use OPNsense\Qos\QosCommon;

$categories = [
    'streaming' => 'STREAMING', 'gaming' => 'GAMING', 'voip' => 'VOIP', 'browsing' => 'BROWSING',
    'social' => 'SOCIAL', 'downloads' => 'DOWNLOADS', 'cloud_backup' => 'CLOUD_BACKUP', 'video_calls' => 'VIDEO_CALLS',
];

function loadResolved(string $category): string
{
    $path = QosCommon::STATE_DIR . "/current/$category.txt";
    if (!is_readable($path)) {
        return '';
    }
    $items = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if (QosCommon::isValidCidr($line)) {
            $items[] = $line;
        }
    }
    return implode(',', $items);
}

$cfg = Config::getInstance()->object();
$changed = 0;
if (isset($cfg->OPNsense->TrafficShaper->rules->rule)) {
    foreach ($cfg->OPNsense->TrafficShaper->rules->rule as $r) {
        $descr = (string)$r->description;
        foreach ($categories as $cat => $label) {
            if (str_starts_with($descr, "QOS GUI: $label provider download")) {
                $fresh = loadResolved($cat);
                if ($fresh !== '' && $fresh !== (string)$r->source) {
                    $r->source = $fresh;
                    $changed++;
                }
            } elseif (str_starts_with($descr, "QOS GUI: $label provider upload")) {
                $fresh = loadResolved($cat);
                if ($fresh !== '' && $fresh !== (string)$r->destination) {
                    $r->destination = $fresh;
                    $changed++;
                }
            }
        }
    }
}
if ($changed === 0) {
    echo "no_changes\n";
    exit(0);
}
$backup = QosCommon::backupConfig('provider-refresh');
if ($backup === null) {
    echo "backup_failed\n";
    exit(1);
}
Config::getInstance()->save();
$backend = new Backend();
$backend->configdRun('template reload OPNsense/IPFW');
$out = trim($backend->configdRun('ipfw reload'));
if ($out !== '' && !str_contains($out, 'OK')) {
    QosCommon::restoreConfig($backup);
    $backend->configdRun('template reload OPNsense/IPFW');
    $backend->configdRun('ipfw reload');
    echo "reload_failed; rolled back\n";
    exit(1);
}
echo "changed=$changed backup=" . basename($backup) . "\n";
