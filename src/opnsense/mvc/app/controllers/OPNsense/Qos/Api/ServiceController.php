<?php

/*
 * Copyright (c) 2026 os-qos-manager contributors
 * SPDX-License-Identifier: BSD-2-Clause
 */

namespace OPNsense\Qos\Api;

use OPNsense\Base\ApiControllerBase;
use OPNsense\Core\Backend;
use OPNsense\Qos\QosCommon as Q;

/**
 * Apply saved settings to the running system and report daemon state.
 */
class ServiceController extends ApiControllerBase
{
    public function statusAction()
    {
        $status = json_decode(trim((new Backend())->configdRun('qos status')), true);
        $status = is_array($status) ? $status : [];
        $mdl = Q::model();
        return [
            'status' => 'ok',
            'adaptive' => [
                'enabled' => (string)$mdl->general->adaptive_enabled === '1',
                'running' => !empty($status['adaptive_running']),
            ],
            'overflow' => [
                'enabled' => (string)$mdl->overflow->enabled === '1',
                'running' => !empty($status['overflow_running']),
            ],
            'ha_role' => Q::carpRole(),
        ];
    }

    /** Regenerate runtime files and rc.conf.d entries, restart the daemons as configured. */
    public function reconfigureAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed', 'message' => 'This endpoint needs a POST request'];
        }
        if (!Q::writeRuntime()) {
            return ['status' => 'failed', 'message' => 'Could not write ' . Q::RUNTIME_FILE];
        }
        $backend = new Backend();
        $backend->configdRun('template reload OPNsense/Qos');
        $out = trim($backend->configdRun('qos restart'));
        Q::logChange('settings', 'Applied settings');
        return ['status' => 'ok', 'output' => $out];
    }
}
