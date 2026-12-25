<?php

/*
 * Copyright (c) 2026 os-qos-manager contributors
 * SPDX-License-Identifier: BSD-2-Clause
 */

namespace OPNsense\Qos\Api;

use OPNsense\Base\ApiMutableModelControllerBase;

/**
 * Settings: /api/qos/settings/get|set plus the lines and gateway choice grids.
 * Saving does not touch the running system; call /api/qos/service/reconfigure.
 */
class SettingsController extends ApiMutableModelControllerBase
{
    protected static $internalModelName = 'qos';
    protected static $internalModelClass = '\OPNsense\Qos\Qos';

    public function searchLineAction()
    {
        return $this->searchBase('lines.line', ['enabled', 'name', 'description', 'gateway', 'adaptive', 'min_down', 'max_down', 'min_up', 'max_up'], 'name');
    }

    public function getLineAction($uuid = null)
    {
        return $this->getBase('line', 'lines.line', $uuid);
    }

    public function addLineAction()
    {
        return $this->addBase('line', 'lines.line');
    }

    public function setLineAction($uuid)
    {
        return $this->setBase('line', 'lines.line', $uuid);
    }

    public function delLineAction($uuid)
    {
        return $this->delBase('lines.line', $uuid);
    }

    public function toggleLineAction($uuid, $enabled = null)
    {
        return $this->toggleBase('lines.line', $uuid, $enabled);
    }

    public function searchChoiceAction()
    {
        return $this->searchBase('gateway_choices.choice', ['key', 'gateway', 'label'], 'key');
    }

    public function getChoiceAction($uuid = null)
    {
        return $this->getBase('choice', 'gateway_choices.choice', $uuid);
    }

    public function addChoiceAction()
    {
        return $this->addBase('choice', 'gateway_choices.choice');
    }

    public function setChoiceAction($uuid)
    {
        return $this->setBase('choice', 'gateway_choices.choice', $uuid);
    }

    public function delChoiceAction($uuid)
    {
        return $this->delBase('gateway_choices.choice', $uuid);
    }
}
