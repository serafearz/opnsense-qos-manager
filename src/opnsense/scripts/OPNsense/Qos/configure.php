#!/usr/local/bin/php
<?php

/*
 * Copyright (c) 2026 os-qos-manager contributors
 * SPDX-License-Identifier: BSD-2-Clause
 *
 * Write /var/db/qos/runtime.json from the settings and the firewall's
 * gateways. Run by the rc.d scripts before a daemon starts and by configd.
 */

require_once('config.inc');

echo \OPNsense\Qos\QosCommon::writeRuntime() ? "OK\n" : "FAILED\n";
