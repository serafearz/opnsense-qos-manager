#!/bin/sh
#
# Copyright (c) 2026 os-qos-manager contributors
# SPDX-License-Identifier: BSD-2-Clause
#
# Start, stop or restart the QoS Manager daemons according to the current
# settings. The runtime file is regenerated first, so this also does the
# right thing on an HA backup right after a configuration sync.
# /etc/rc.conf.d/qos_* (generated from the same settings) only matters at boot.
#
# usage: service.sh <adaptive|overflow|all> <start|stop|restart>

set -u

DIR=/usr/local/opnsense/scripts/OPNsense/Qos
usage() { echo "usage: $0 <adaptive|overflow|all> <start|stop|restart>" >&2; exit 2; }

case "${1:-}" in
adaptive) services="adaptive" ;;
overflow) services="overflow" ;;
all) services="adaptive overflow" ;;
*) usage ;;
esac

case "${2:-}" in
start|stop|restart) action="$2" ;;
*) usage ;;
esac

"${DIR}/configure.php" > /dev/null 2>&1 || true

for service in ${services}; do
	rc="/usr/local/etc/rc.d/qos_${service}"
	[ -x "${rc}" ] || continue
	enabled="$("${DIR}/status.py" enabled "${service}" 2> /dev/null)"
	if [ "${action}" = "stop" ] || [ "${enabled}" != "YES" ]; then
		"${rc}" onestop > /dev/null 2>&1 || true
		continue
	fi
	if [ "${action}" = "restart" ]; then
		"${rc}" onestop > /dev/null 2>&1 || true
	fi
	if ! "${rc}" onestatus > /dev/null 2>&1; then
		"${rc}" onestart > /dev/null 2>&1 || true
	fi
done
echo "OK"
