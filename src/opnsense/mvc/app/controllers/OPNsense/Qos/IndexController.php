<?php

/*
 * Copyright (c) 2026 os-qos-manager contributors
 * SPDX-License-Identifier: BSD-2-Clause
 */

namespace OPNsense\Qos;

class IndexController extends \OPNsense\Base\IndexController
{
    public function indexAction()
    {
        $this->view->generalForm = $this->getForm('general');
        $this->view->lineForm = $this->getForm('dialogLine');
        $this->view->choiceForm = $this->getForm('dialogChoice');
        $this->view->pick('OPNsense/Qos/index');
    }
}
