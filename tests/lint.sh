#!/bin/sh
#
# Copyright (c) 2026 os-qos-manager contributors
# SPDX-License-Identifier: BSD-2-Clause
#
# Static checks: PHP lint, shellcheck, Python compile + pyflakes, XML.
# Tools that are not installed are reported as skipped.

set -u
cd "$(dirname "$0")/.." || exit 1
fail=0

echo "== PHP lint"
if command -v php > /dev/null 2>&1; then
	for f in $(find src -type f \( -name '*.php' -o -name '*.inc' \) | sort); do
		php -l "$f" > /dev/null 2>&1 || { php -l "$f"; fail=1; }
	done
else
	echo "php not found: skipped"
fi

echo "== shellcheck"
SHFILES="src/etc/rc.d/qos_adaptive src/etc/rc.d/qos_overflow src/opnsense/scripts/OPNsense/Qos/service.sh tools/build-pkg.sh tools/make-repo.sh tests/lint.sh tests/firewall-check.sh +POST_INSTALL.post +PRE_DEINSTALL.pre +POST_DEINSTALL.post"
if command -v shellcheck > /dev/null 2>&1; then
	# shellcheck disable=SC2086
	shellcheck -s sh $SHFILES || fail=1
else
	echo "shellcheck not found: skipped"
fi

echo "== Python"
for f in src/opnsense/scripts/OPNsense/Qos/*.py tests/*.py; do
	python3 -m py_compile "$f" || fail=1
done
find src tests -name __pycache__ -type d -exec rm -rf {} + 2> /dev/null
if command -v pyflakes > /dev/null 2>&1; then
	pyflakes src/opnsense/scripts/OPNsense/Qos/*.py tests/*.py || fail=1
else
	echo "pyflakes not found: skipped"
fi

echo "== XML"
for f in $(find src -name '*.xml' | sort); do
	python3 -c 'import sys, xml.dom.minidom; xml.dom.minidom.parse(sys.argv[1])' "$f" || { echo "bad XML: $f"; fail=1; }
done

echo "== executable bits"
for f in src/etc/rc.d/* src/opnsense/scripts/OPNsense/Qos/*.py src/opnsense/scripts/OPNsense/Qos/*.php src/opnsense/scripts/OPNsense/Qos/service.sh; do
	case "$f" in */qoslib.py) continue ;; esac
	[ -x "$f" ] || { echo "not executable: $f"; fail=1; }
done

if [ "$fail" -eq 0 ]; then echo "lint: OK"; else echo "lint: FAILED"; fi
exit "$fail"
