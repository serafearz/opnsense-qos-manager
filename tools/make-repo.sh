#!/bin/sh
#
# Copyright (c) 2026 os-qos-manager contributors
# SPDX-License-Identifier: BSD-2-Clause
#
# Build (or update) a signed pkg(8) repository from os-qos-manager packages,
# ready to be served over HTTPS (for example from a gh-pages branch).
# Runs on OPNsense or FreeBSD (needs pkg(8) and openssl).
#
# usage: tools/make-repo.sh -k <private key | -> [-o <repo dir>] [-a <ABI>]... <pkg>...
#
#   -k  RSA private key (PEM) used to sign the repository. Keep it off the
#       repository and off the web server. "-k -" reads the key from stdin
#       into a private temporary file that is removed on exit, so the key
#       never has to be stored on the build machine:
#         ssh root@buildbox "cd qos && sh tools/make-repo.sh -k - work/pkg/*.pkg" < repo.key
#   -o  repository directory (default ./work/repo). Packages already in it
#       are kept, so older versions stay installable; run again with the
#       new package to add a release.
#   -a  ABI directory to publish (repeatable). Default: FreeBSD:15:amd64
#       (OPNsense 26.7). The plugin contains no binaries and is built with
#       abi "FreeBSD:*:*", so the same file can be published for several
#       ABIs, e.g. -a FreeBSD:15:amd64 -a FreeBSD:15:aarch64.
#
# Clients use signature_type "pubkey" with repo/qosmanager.pub, which must
# match the key; the script checks this and verifies the signed catalogue
# with that public key before it finishes.
#
# Result:
#   <repo dir>/<ABI>/All/os-qos-manager-<version>.pkg
#   <repo dir>/<ABI>/{meta.conf,meta,packagesite.pkg,data.pkg,...}
#   <repo dir>/qosmanager.conf, qosmanager.pub, .nojekyll, index.html

set -eu

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PUB="${ROOT}/repo/qosmanager.pub"
KEY=""
OUT="${ROOT}/work/repo"
ABIS=""

usage() {
	sed -n 's/^# usage: //p' "$0" >&2
	exit 1
}

while getopts "k:o:a:" opt; do
	case "${opt}" in
	k) KEY="${OPTARG}" ;;
	o) OUT="${OPTARG}" ;;
	a) ABIS="${ABIS} ${OPTARG}" ;;
	*) usage ;;
	esac
done
shift $((OPTIND - 1))
[ -n "${KEY}" ] && [ $# -gt 0 ] || usage
[ -n "${ABIS}" ] || ABIS="FreeBSD:15:amd64"

command -v pkg > /dev/null 2>&1 || { echo "pkg(8) not found: run this on OPNsense or FreeBSD" >&2; exit 1; }
[ -f "${PUB}" ] || { echo "error: ${PUB} missing (openssl rsa -in <key> -pubout -out ${PUB})" >&2; exit 1; }

TMP="$(mktemp -d)"
chmod 700 "${TMP}"
trap 'rm -rf "${TMP}"' EXIT INT TERM
if [ "${KEY}" = "-" ]; then
	(umask 077 && cat > "${TMP}/repo.key")
	KEY="${TMP}/repo.key"
fi
[ -r "${KEY}" ] || { echo "cannot read key ${KEY}" >&2; exit 1; }
case "$(stat -f %Lp "${KEY}" 2> /dev/null || stat -c %a "${KEY}")" in
*00) ;;
*) echo "warning: ${KEY} is readable by others; chmod 600 it" >&2 ;;
esac
# The public key users get must match the signing key.
if ! openssl rsa -in "${KEY}" -pubout 2> /dev/null | cmp -s - "${PUB}"; then
	echo "error: the signing key does not match ${PUB}" >&2
	exit 1
fi

# Check every package before touching the repository.
for p in "$@"; do
	[ -f "${p}" ] || { echo "no such file: ${p}" >&2; exit 1; }
	name="$(pkg query -F "${p}" %n)"
	abi="$(pkg query -F "${p}" %q)"
	case "${name}" in
	os-*) ;;
	*) echo "error: ${p}: ${name} does not start with os- (OPNsense would not list it as a plugin)" >&2; exit 1 ;;
	esac
	for a in ${ABIS}; do
		case "${abi}" in
		"FreeBSD:*:*" | "${a}") ;;
		*) echo "error: ${p} is built for ${abi}, not ${a}" >&2; exit 1 ;;
		esac
	done
	echo "${p}: ${name} $(pkg query -F "${p}" %v) abi ${abi}"
done

# Prove the catalogue verifies with repo/qosmanager.pub: a throwaway pkg
# configuration pointing at the directory, "pkg update", then a query.
# "pkg update" exits 0 even when it rejects the signature (it then drops
# the catalogue), so the query is the real check.
verify_repo() {
	v="${TMP}/verify"
	rm -rf "${v}"
	mkdir -p "${v}/repos" "${v}/db" "${v}/cache"
	cat > "${v}/repos/verify.conf" <<EOT
verify: { url: "file://$(cd "$1" && pwd)", signature_type: "pubkey", pubkey: "${PUB}", enabled: yes }
EOT
	set -- -o REPOS_DIR="${v}/repos" -o PKG_DBDIR="${v}/db" -o PKG_CACHEDIR="${v}/cache" \
		-o ABI="$(basename "$1")"
	pkg "$@" update -f -r verify > "${v}/log" 2>&1 || true
	pkg "$@" rquery -r verify '%n %v' > "${v}/list" 2>> "${v}/log" || true
	if [ ! -s "${v}/list" ]; then
		cat "${v}/log" >&2
		echo "error: the catalogue does not verify with ${PUB}" >&2
		exit 1
	fi
	sed 's/^/  /' "${v}/list"
	echo "  signature verified with ${PUB}"
}

mkdir -p "${OUT}"
for a in ${ABIS}; do
	dir="${OUT}/${a}"
	mkdir -p "${dir}/All"
	for p in "$@"; do
		cp -p "${p}" "${dir}/All/"
	done
	# remove the previous catalogue; pkg repo writes a new one from All/
	rm -f "${dir}"/meta "${dir}"/meta.* "${dir}"/packagesite.* \
		"${dir}"/data.* "${dir}"/filesite.* "${dir}"/digests.*
	pkg repo -q "${dir}" "rsa:${KEY}"
	# pkg repo adds symlinks (packagesite.tzst -> packagesite.pkg); static
	# hosts such as GitHub Pages may not serve them, so use copies.
	for l in "${dir}"/*; do
		if [ -L "${l}" ]; then
			t="$(readlink "${l}")"
			rm -f "${l}"
			cp -p "${dir}/${t}" "${l}"
		fi
	done
	echo "== ${dir}"
	verify_repo "${dir}"
done

cp "${ROOT}/repo/qosmanager.conf" "${PUB}" "${OUT}/"
: > "${OUT}/.nojekyll"
{
	echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>os-qos-manager package repository</title></head><body>'
	echo '<h1>os-qos-manager package repository</h1>'
	echo '<p>pkg(8) repository for OPNsense. Files: <a href="qosmanager.conf">qosmanager.conf</a>, <a href="qosmanager.pub">qosmanager.pub</a>. Installation: see the project README.</p>'
	echo '<ul>'
	for a in ${ABIS}; do
		for f in "${OUT}/${a}"/All/*.pkg; do
			echo "<li>${a}/All/$(basename "${f}")</li>"
		done
	done
	echo '</ul></body></html>'
} > "${OUT}/index.html"
echo "repository ready in ${OUT}"
