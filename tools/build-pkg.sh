#!/bin/sh
#
# Copyright (c) 2026 os-qos-manager contributors
# SPDX-License-Identifier: BSD-2-Clause
#
# Build the plugin package without an opnsense/plugins checkout and without
# network access. Runs on OPNsense or FreeBSD (needs pkg(8)); produces the
# same layout, scripts and metadata as "make package" in opnsense/plugins.
#
# usage: tools/build-pkg.sh [output directory]   (default: ./work/pkg)

set -eu

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
OUT="${1:-${ROOT}/work/pkg}"
WRK="${ROOT}/work/stage"
LOCALBASE=/usr/local

mkvar() {
	sed -n "s/^$1=[[:space:]]*//p" "${ROOT}/Makefile" | head -n 1
}

NAME="$(mkvar PLUGIN_NAME)"
VERSION="$(mkvar PLUGIN_VERSION)"
REVISION="$(mkvar PLUGIN_REVISION)"
COMMENT="$(mkvar PLUGIN_COMMENT)"
MAINTAINER="$(mkvar PLUGIN_MAINTAINER)"
WWW="$(mkvar PLUGIN_WWW)"
LICENSE="$(mkvar PLUGIN_LICENSE)"
if [ -z "${NAME}" ] || [ -z "${VERSION}" ] || [ -z "${COMMENT}" ]; then
	echo "PLUGIN_NAME, PLUGIN_VERSION and PLUGIN_COMMENT must be set in the Makefile" >&2
	exit 1
fi
PKGNAME="os-${NAME}"
PKGVERSION="${VERSION}"
if [ -n "${REVISION}" ] && [ "${REVISION}" != "0" ]; then
	PKGVERSION="${VERSION}_${REVISION}"
fi
HASH="$(git -C "${ROOT}" rev-parse --short HEAD 2> /dev/null || echo unknown)"

rm -rf "${WRK}"
mkdir -p "${WRK}/root${LOCALBASE}" "${WRK}/meta" "${OUT}"

# stage the files exactly as plugins.mk "install" does
(cd "${ROOT}/src" && find . -type f | sed 's|^\./||' | sort) > "${WRK}/files"
while IFS= read -r f; do
	mkdir -p "$(dirname "${WRK}/root${LOCALBASE}/${f}")"
	cp -p "${ROOT}/src/${f}" "${WRK}/root${LOCALBASE}/${f}"
done < "${WRK}/files"
mkdir -p "${WRK}/root${LOCALBASE}/opnsense/version"
cat > "${WRK}/root${LOCALBASE}/opnsense/version/${NAME}" <<EOT
{
    "product_abi": "",
    "product_arch": "",
    "product_conflicts": "",
    "product_email": "${MAINTAINER}",
    "product_fingerprint": "${HASH}:local",
    "product_hash": "${HASH}",
    "product_id": "${PKGNAME}",
    "product_name": "${NAME}",
    "product_tier": "4",
    "product_tree": "local",
    "product_version": "${PKGVERSION}",
    "product_website": "${WWW}"
}
EOT

# package scripts: .pre, automatic hooks, .post (same order as plugins.mk)
for s in +PRE_INSTALL +POST_INSTALL +PRE_DEINSTALL +POST_DEINSTALL; do
	: > "${WRK}/meta/${s}"
	if [ -f "${ROOT}/${s}.pre" ]; then
		cat "${ROOT}/${s}.pre" >> "${WRK}/meta/${s}"
	fi
done
if [ -d "${ROOT}/src/opnsense/service/conf/actions.d" ]; then
	echo 'if [ -f /usr/local/etc/rc.d/configd ]; then /usr/local/etc/rc.d/configd restart; fi' >> "${WRK}/meta/+POST_INSTALL"
fi
if [ -d "${ROOT}/src/opnsense/mvc/app/models" ]; then
	for m in $(cd "${ROOT}/src/opnsense/mvc/app/models" && find . -mindepth 2 -maxdepth 2 -type d | sed 's|^\./||' | sort); do
		echo "if [ -f /usr/local/opnsense/mvc/script/run_migrations.php ]; then /usr/local/opnsense/mvc/script/run_migrations.php ${m}; fi" >> "${WRK}/meta/+POST_INSTALL"
	done
	for s in POST_INSTALL POST_DEINSTALL; do
		echo "if [ -f /usr/local/etc/rc.configure_plugins ]; then echo \"Reloading plugin configuration\"; /usr/local/etc/rc.configure_plugins ${s}; fi" >> "${WRK}/meta/+${s}"
	done
fi
if [ -d "${ROOT}/src/opnsense/service/templates" ]; then
	for t in $(cd "${ROOT}/src/opnsense/service/templates" && find . -mindepth 2 -maxdepth 2 -type d | sed 's|^\./||' | sort); do
		echo "if [ -f /usr/local/sbin/configctl ]; then echo -n \"Reloading template ${t}: \"; /usr/local/sbin/configctl template reload ${t}; fi" >> "${WRK}/meta/+POST_INSTALL"
	done
fi
for s in +PRE_INSTALL +POST_INSTALL +PRE_DEINSTALL +POST_DEINSTALL; do
	if [ -f "${ROOT}/${s}.post" ]; then
		cat "${ROOT}/${s}.post" >> "${WRK}/meta/${s}"
	fi
	[ -s "${WRK}/meta/${s}" ] || rm -f "${WRK}/meta/${s}"
done

# manifest, description, packing list
{
	echo "name: ${PKGNAME}"
	echo "version: \"${PKGVERSION}\""
	echo "origin: opnsense/${PKGNAME}"
	echo "comment: \"${COMMENT}\""
	echo "maintainer: \"${MAINTAINER}\""
	echo "categories: [ \"net-mgmt\" ]"
	echo "www: \"${WWW}\""
	echo "prefix: \"${LOCALBASE}\""
	echo "licenselogic: \"single\""
	echo "licenses: [ \"${LICENSE}\" ]"
	echo "arch: \"freebsd:*:*\""
	echo "abi: \"FreeBSD:*:*\""
} > "${WRK}/meta/+MANIFEST"
cp "${ROOT}/pkg-descr" "${WRK}/meta/+DESC"
{
	sed "s|^|${LOCALBASE}/|" "${WRK}/files"
	echo "${LOCALBASE}/opnsense/version/${NAME}"
} | sort > "${WRK}/meta/plist"

pkg create -m "${WRK}/meta" -r "${WRK}/root" -p "${WRK}/meta/plist" -o "${OUT}"
ls -l "${OUT}/${PKGNAME}-${PKGVERSION}.pkg"
