#!/bin/sh
#
# Copyright (c) 2026 os-qos-manager contributors
# SPDX-License-Identifier: BSD-2-Clause
#
# Run ON a test firewall, as root, after installing or removing the package.
#   tests/firewall-check.sh installed
#   tests/firewall-check.sh removed
# Prints PASS/FAIL lines; exits non-zero on any failure.

set -u
mode="${1:-}"
fail=0
pass() { echo "PASS $*"; }
bad() { echo "FAIL $*"; fail=1; }
check() { if eval "$2"; then pass "$1"; else bad "$1"; fi; }

case "${mode}" in
installed)
	check "package registered" 'pkg info -e os-qos-manager'
	check "controllers installed" '[ -f /usr/local/opnsense/mvc/app/controllers/OPNsense/Qos/Api/StatusController.php ]'
	check "configd knows the qos actions" 'configctl qos status | grep -q adaptive_running'
	check "runtime file written" '[ -f /var/db/qos/runtime.json ]'
	check "ACL registered" 'grep -q page-firewall-qos /usr/local/opnsense/mvc/app/models/OPNsense/Qos/ACL/ACL.xml'
	check "menu entry present" '[ -f /usr/local/opnsense/mvc/app/models/OPNsense/Qos/Menu/Menu.xml ]'
	check "version file present" 'grep -q product_version /usr/local/opnsense/version/qos-manager'
	;;
removed)
	check "package gone" '! pkg info -e os-qos-manager'
	check "no plugin files left" '[ ! -e /usr/local/opnsense/mvc/app/controllers/OPNsense/Qos ] && [ ! -e /usr/local/opnsense/scripts/OPNsense/Qos ]'
	check "no rc.d scripts" '[ ! -e /usr/local/etc/rc.d/qos_adaptive ] && [ ! -e /usr/local/etc/rc.d/qos_overflow ]'
	check "no rc.conf.d entries" '[ ! -e /etc/rc.conf.d/qos_adaptive ] && [ ! -e /etc/rc.conf.d/qos_overflow ]'
	check "no daemons running" '! ps -axww -o command= | grep -Eq "^(daemon: )?/usr/local/(bin/python3 /usr/local/)?opnsense/scripts/OPNsense/Qos/"'
	check "no cron job" '! grep -q "qos update" /var/cron/tabs/root 2> /dev/null'
	check "no plugin rules, NAT entries or aliases" '! grep -Eq "<(description|descr)>QOS GUI" /conf/config.xml'
	check "no pf rules referencing the plugin" '! pfctl -sr 2> /dev/null | grep -q QOS_OVERFLOW_DEVICES'
	# shellcheck disable=SC2016
	check "overflow table empty or gone" '[ -z "$(pfctl -t QOS_OVERFLOW_DEVICES -T show 2> /dev/null)" ]'
	check "no state dir" '[ ! -e /var/db/qos ]'
	check "configd actions gone" '[ ! -e /usr/local/opnsense/service/conf/actions.d/actions_qos.conf ]'
	;;
*)
	echo "usage: $0 installed|removed" >&2
	exit 2
	;;
esac
exit "${fail}"
