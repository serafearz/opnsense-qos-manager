<?php

/*
 * Copyright (c) 2026 os-qos-manager contributors
 * SPDX-License-Identifier: BSD-2-Clause
 */

/**
 * Services shown in the dashboard and System > Diagnostics > Services.
 */
function qos_services()
{
    $services = [];
    $mdl = new \OPNsense\Qos\Qos();

    if ((string)$mdl->general->adaptive_enabled == '1') {
        $services[] = [
            'description' => gettext('QoS Manager adaptive shaper'),
            'configd' => [
                'restart' => ['qos adaptive restart'],
                'start' => ['qos adaptive start'],
                'stop' => ['qos adaptive stop'],
            ],
            'name' => 'qos_adaptive',
            'pidfile' => '/var/run/qos_adaptive.pid',
        ];
    }

    if ((string)$mdl->overflow->enabled == '1') {
        $services[] = [
            'description' => gettext('QoS Manager overflow monitor'),
            'configd' => [
                'restart' => ['qos overflow restart'],
                'start' => ['qos overflow start'],
                'stop' => ['qos overflow stop'],
            ],
            'name' => 'qos_overflow',
            'pidfile' => '/var/run/qos_overflow.pid',
        ];
    }

    return $services;
}

/**
 * Daily provider database refresh (when enabled in the settings).
 */
function qos_cron()
{
    $jobs = [];
    $mdl = new \OPNsense\Qos\Qos();

    if ((string)$mdl->providerdb->schedule == '1') {
        $jobs[]['autocron'] = [
            '/usr/local/sbin/configctl -d qos update',
            (string)(int)(string)$mdl->providerdb->minute,
            (string)(int)(string)$mdl->providerdb->hour,
        ];
    }

    return $jobs;
}

/**
 * Log files under /var/log/qos, shown on the plugin's Logs tab and in
 * System > Log Files, rotated like every other OPNsense log.
 */
function qos_syslog()
{
    return [
        'qos' => ['facility' => ['qos_gui', 'qos_adaptive', 'qos_overflow', 'qos_providerdb', 'qos_nettest']],
    ];
}

/**
 * High availability: System > High Availability > Settings lists
 * "QoS Manager" so the backup firewall receives these settings.
 */
function qos_xmlrpc_sync()
{
    return [[
        'description' => gettext('QoS Manager'),
        'section' => 'OPNsense.Qos',
        'id' => 'qos',
        'services' => ['qos_adaptive', 'qos_overflow'],
    ]];
}
