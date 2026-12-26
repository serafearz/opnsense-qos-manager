# Changelog

All notable changes are listed here. The project uses semantic versioning;
the API has its own version number (see docs/API.md).

## 2.0.1 - unreleased

### Changed
- Safer defaults, so an upgrade or uninstall never deletes backups or
  device routes by surprise:
  - "Backups to keep" now defaults to 0, which keeps every backup in
    `/conf/qos-backups/` (any other value, at least 5, still prunes).
  - "Clean up on uninstall" is now off by default.
  Installations that already saved these settings keep their values.
- docs/UPGRADING.md: release the devices 1.x moved before removing it,
  the 1.x settings that are not migrated, disabling scripts that re-copy
  1.x files, the 1.x cron jobs, and rolling back without `pkg delete`.

### Added
- Signed package repository: `tools/make-repo.sh`, `repo/qosmanager.conf`
  and the repository public key, so the plugin can be installed and
  updated from System > Firmware > Plugins.

## 2.0.0 - not published

First public release.

### Added
- Installable package (`os-qos-manager`) built like the official
  opnsense/plugins packages, plus `tools/build-pkg.sh` for offline builds.
- Settings model: lines (gateway, download/upload pipe, adaptive limits,
  ping target), gateway choice keys, priority queues per category,
  device-level overflow, WAN policy group, network test servers, provider
  database options, backup retention, cleanup on uninstall.
- Settings tab with lines and gateway choice grids.
- ACL entries: `page-firewall-qos` (look) and `page-firewall-qos-edit`
  (changes).
- API: `status/version`, `status/lines`, `status/gateways`,
  `settings/*`, `service/status`, `service/reconfigure`.
- High availability: settings are part of the HA configuration sync;
  daemons idle on a CARP backup.
- Logs through syslog in `/var/log/qos/`, rotated by OPNsense.
- Daily provider database refresh scheduled by the plugin.
- Built-in provider domain lists.
- Uninstall cleanup: stops the daemons, returns moved devices, resets the
  shaper pipes and removes the rules, NAT entries and aliases the plugin
  created (after a final backup).

### Changed
- Nothing is tied to one network any more: lines, gateways, groups,
  interfaces and pipes are discovered from the configuration or chosen in
  the settings. See docs/UPGRADING.md.
- Backend scripts rewritten in Python: JSON settings, no shell
  interpolation, validated arguments.
- Rollbacks use OPNsense's own configuration restore.
- Configuration backups are created with mode 0600 and pruned.
- Policy edits and removals are limited to rules shown in the policy view.
- Network tests work for any line (including a gateway on a LAN) through
  temporary host routes; results are keyed by line name.

### Removed
- Integrations that only fit one network (a bonded-router speed test over
  SSH, fixed VPS ping target), the standalone bufferbloat test and the
  retired overflow check stub.

## 1.x

Unpublished versions that were installed by copying files onto one
firewall. Their history is not part of this release.
