# Contributing

Thanks for helping. This is a third-party plugin; it is not made or
endorsed by the OPNsense project, so please do not report its problems to
OPNsense.

## Getting started

* Layout follows [opnsense/plugins](https://github.com/opnsense/plugins):
  everything under `src/` installs below `/usr/local/`.
* PHP: MVC controllers in `src/opnsense/mvc/app/controllers/OPNsense/Qos/`,
  shared code in `src/opnsense/mvc/app/library/OPNsense/Qos/QosCommon.php`,
  the settings model in `src/opnsense/mvc/app/models/OPNsense/Qos/`.
* Backend: Python 3 scripts in `src/opnsense/scripts/OPNsense/Qos/`,
  started through configd (`src/opnsense/service/conf/actions.d/actions_qos.conf`).
* Never hard-code a gateway, interface, pipe or address. Read it from the
  configuration or add a setting with a sane default.

## Before sending a change

1. `tests/lint.sh` must pass (PHP lint, shellcheck, Python compile and
   pyflakes, XML well-formedness).
2. Build and install the package on a test firewall (never your production
   firewall): `tools/build-pkg.sh` on the firewall, then
   `pkg add ./work/pkg/os-qos-manager-*.pkg`.
3. Run `tests/smoke.sh` against that firewall.
4. Keep the API compatible (see docs/API.md). New response keys and new
   optional parameters are fine; renaming or removing needs an API version
   bump and a note in the changelog.
5. Update `CHANGELOG.md` and, for API changes, `docs/API.md`.

## Style

* PHP: PSR-12, like OPNsense core.
* Shell: POSIX sh, quote every expansion, shellcheck clean.
* Python: standard library only, `subprocess` with argument lists.
* Commit messages: a short summary line, then what and why.

By contributing you agree that your contribution is licensed under the
BSD 2-Clause license in `LICENSE`.
