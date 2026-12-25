# Moving from a 1.x installation to 2.0

1.x was never packaged: its files were copied by hand onto a firewall and
the names of that firewall's gateways, pipes, queues and interfaces were
written into the code. 2.0 is a package and reads all of that from the
firewall's configuration and its own settings.

## Before installing the package

1. Take a configuration backup (System > Configuration > Backups).
2. Remove the hand-copied 1.x files, otherwise they duplicate the packaged
   ones:
   ```
   service adaptive_shaper onestop; service qos_overflow_monitor onestop
   rm -f /usr/local/etc/rc.d/adaptive_shaper /usr/local/etc/rc.d/qos_overflow_monitor
   rm -f /etc/rc.conf.d/adaptive_shaper /etc/rc.conf.d/qos_overflow_monitor
   sed -i '' '/^adaptive_shaper_enable=/d' /etc/rc.conf
   rm -f /usr/local/sbin/adaptive_shaper /usr/local/sbin/qos_*
   rm -f /usr/local/opnsense/service/conf/actions.d/actions_qos_policy.conf
   rm -rf /usr/local/opnsense/mvc/app/controllers/OPNsense/Qos \
          /usr/local/opnsense/mvc/app/views/OPNsense/Qos \
          /usr/local/opnsense/mvc/app/models/OPNsense/Qos
   service configd restart
   ```
   Remove any System > Settings > Cron job that runs `qos_policy update` or
   `qos_policy overflow_check`: the package schedules the provider refresh
   itself, and the overflow check has done nothing since 1.3.
3. Install the package (see the README). Existing firewall rules, NAT
   rules, aliases, gateway groups and shaper pipes and queues are left as
   they are.

## Reproducing a 1.x setup with settings

| 1.x | 2.0 |
|---|---|
| Two fixed lines `wan` and `wewan`, with their interface, source address and next hop in the scripts | Settings > Lines: one entry per line, named as before, pointing at its gateway. Interface, source address and next hop are read from the gateway. |
| Pipe numbers in the scripts | Each line's download and upload pipe. |
| Adaptive minimum/maximum and ping target per line in `adaptive_shaper` | The same fields on each line; tick "Adaptive". |
| Adaptive thresholds in `adaptive_shaper` | Settings > Adaptive shaping (the defaults are the 1.6 values). |
| `adaptive_shaper_enable` in `/etc/rc.conf` | Settings > "Enable adaptive shaping" (or the Enable button). |
| Fixed gateway keys (`wan`, `wewan`, `loadbalance`, `failover`, …) mapped to gateway names in `ControlController.php` | Settings > Gateway choices: one entry per key with the same gateway or group and a label. API clients keep using the same keys. |
| Local destinations excluded from device routes through a fixed alias name | Settings > "Local networks alias" = that alias (otherwise the plugin creates `QOS_LOCAL_NETWORKS`). Existing device rules are recognised only when this matches. |
| Fixed pattern deciding which other rules appear in the policy view | Settings > "Show other rules matching". |
| Priority queue numbers in `ControlController.php` | Settings > Priority queues (or leave them empty when the queue descriptions contain `QOS_<CATEGORY>_`). |
| Overflow line, overflow gateway and interfaces in the scripts | Settings > Device-level overflow: watched line, overflow gateway, overflow line, internal interfaces. |
| Fixed list of addresses never moved by overflow | The firewall's own addresses and every gateway next hop are excluded automatically; add anything else under "Never move". |
| Fixed list of groups whose devices may still overflow | Settings > "Movable assignments" (the WAN policy group is always included). |
| Overflow rule "QOS GUI: device overflow to WEWAN" | Recognised and updated in place; new installs use "QOS GUI: device overflow". |
| Capacity probe always on | Settings > "Capacity probe URL" (empty, the default, means off). |
| WAN policy on a fixed group | Settings > "WAN policy group". |
| Network test servers and speed test limit in the scripts | Settings > Network test. |
| Domain lists in `/usr/local/etc/qos_policy/*.domains` | Built-in lists ship with the package; add yours under Settings > Provider database. |
| Daily refresh from a cron job | Settings > "Refresh daily". |

## Removed

* Network test integrations that only fit one particular network (a
  bonded router tested over SSH, a fixed VPS as ping target). Any line,
  including one whose gateway is a router on a LAN, is tested through host
  routes to its gateway.
* `qos_bufferbloat_test` (superseded by the network test) and the
  `qos_overflow_check` stub.
* ipfw queues created at runtime by `adaptive_shaper` (unused since 1.5.1).
* Logging the caller's process tree for every speed test.

## Where things live now

| What | 1.x | 2.0 |
|---|---|---|
| Change log | `/var/log/qos_gui_changes.log` | syslog program `qos_gui`, files in `/var/log/qos/` |
| Daemon logs | `/var/log/adaptive_shaper.log`, `/var/log/qos_overflow_monitor.log`, `/var/log/qos_policy.log` | `/var/log/qos/` (programs `qos_adaptive`, `qos_overflow`, `qos_providerdb`, `qos_nettest`) |
| State | `/var/db/adaptive_shaper/`, `/var/db/qos_policy/` | `/var/db/qos/` |
| Backups | `/conf/qos-backups/` | same (now mode 0600, pruned to "Backups to keep") |
| Priority preferences | `/conf/qos-priority-profile.json` | same |
| Services | `adaptive_shaper`, `qos_overflow_monitor` | `qos_adaptive`, `qos_overflow` |
| configd actions | `qos_policy …` | `qos …` |
