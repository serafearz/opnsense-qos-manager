# Security policy

## Supported versions

Only the latest release receives fixes. The plugin targets the OPNsense
release named in the README (currently 26.7).

## Reporting a vulnerability

Please do **not** open a public issue for security problems. Report them
privately to the maintainer address in the `Makefile` (`PLUGIN_MAINTAINER`)
or through the hosting platform's private vulnerability reporting, with:

* the plugin version (`/api/qos/status/version`) and OPNsense version,
* what an attacker needs (API key with which ACL, network position, ...),
* steps to reproduce and the impact.

You will get an answer within a week. Please allow time for a fix before
publishing details.

## Design notes

* Every endpoint requires an authenticated OPNsense user or API key with
  one of the plugin's ACL entries. Session (browser) requests are protected
  against CSRF by OPNsense's `ApiControllerBase`.
* Write endpoints accept POST only, validate every parameter (allow-lists,
  ranges, IP/CIDR parsing, existing alias and interface names) and back up
  the configuration before changing it.
* Backend scripts receive their settings as JSON and run external commands
  with argument lists, never through a shell with interpolated values.
  The PHP side only runs fixed commands; the few variable arguments are
  validated addresses passed through `escapeshellarg`.
* Configuration backups in `/conf/qos-backups/` contain the full
  configuration (including secrets) and are created with mode 0600.
* Logs never contain API keys, passwords or request bodies; changes are
  logged with the acting user name and the validated values.
* The network test and the optional overflow capacity probe contact the
  URLs set in the settings; nothing else talks to the internet except the
  optional Google address range download for the provider database.
