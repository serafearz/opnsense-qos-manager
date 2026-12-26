# QoS Manager API

Base path: `https://<firewall>/api/qos/`. Authenticate with an OPNsense API
key and secret (HTTP basic auth), like every OPNsense API.

* **Version:** API version `1` (see `status/version`). Additions (new
  endpoints, new response keys, new optional parameters) keep the number.
  Removing or renaming anything, or changing a key's type, bumps it.
* **Requests:** read endpoints are `GET`. Write endpoints need `POST`; send
  parameters as a JSON object (`Content-Type: application/json`) or as form
  fields. A write sent as `GET` answers
  `{"status":"failed","message":"This endpoint needs a POST request"}`.
* **Responses:** JSON. Every plugin endpoint returns `status`: `"ok"` or
  `"failed"` (plus `message` on failure). `update_database` can also return
  `"completed"` (finished, some categories kept their last good list).
* **Safety:** every write validates all input, backs up `config.xml` to
  `/conf/qos-backups/` first (the path is returned as `backup`), and rolls
  back when the reload that applies it fails.
* **Rights:** two ACL entries. *Firewall: Shaper: QoS Manager*
  (`page-firewall-qos`) covers the page and every `GET` endpoint below
  (status, `control/priorities`, `control/devices`,
  `control/adaptive_status`, `control/scheduler_status`, settings reads,
  `service/status`). *Firewall: Shaper: QoS Manager: changes*
  (`page-firewall-qos-edit`) covers every endpoint, writes included. The
  plugin writes its files itself, so *Deny config write* does not stop the
  second one.

Terms used below:

* **line:** an internet line configured under Settings > Lines: a name
  (`[a-z][a-z0-9_]{0,15}`, for example `wan`), a gateway and optionally a
  download and an upload shaper pipe.
* **gateway choice:** a key for a gateway or gateway group. Without entries
  under Settings > Gateway choices, every IPv4 gateway and group is offered
  under its lower-cased name (`WAN_DHCP` -> `wan_dhcp`). Wherever a
  `gateway_choice` is accepted, the exact gateway or group name works too.

---

## status (read only)

### GET status/version
Cheap discovery call, no backend work.

```json
{"status":"ok","plugin":"os-qos-manager","version":"2.0.1","api_version":1,
 "opnsense_version":"26.7","capabilities":["priorities","policy_rules","device_routing",
 "bulk_device_routing","port_policies","adaptive","manual_rates","scheduler","overflow",
 "nettest","provider_db","backups","restore","logs","settings","lines","gateway_choices",
 "wan_policy","cake"]}
```
`wan_policy` only when a WAN policy group is set; `cake` only when os-cake is installed.

### GET status/overview
```json
{"status":"ok","adaptive_running":true,"overflow_running":false,"ha_role":"master|backup|standalone",
 "lines":[{"name":"wan","label":"Fiber","gateway":"WAN_DHCP","adaptive":true,"down_kbit":90000,"up_kbit":9000,"baseline_ms":12}],
 "wan":{"down_kbit":0,"up_kbit":0,"baseline_ms":0},
 "wewan":{"down_kbit":0,"up_kbit":0,"baseline_ms":0},
 "last_database_success":"2026-12-25T04:17:03Z|never",
 "database_counts":{"streaming":120,"gaming":0,"...":0},
 "category_status":{"dns_ack":"active|queue_ready|not_installed","...":"..."},
 "queues":[{"uuid":"…","number":"20100","weight":"150","description":"…","enabled":true}],
 "shaper_rules":[{"uuid":"…","sequence":1,"interface":"wan","interface_display":"WAN","direction":"in",
   "protocol":"ip","source":"any","destination":"any","source_display":"any","destination_display":"any",
   "src_port":"","dst_port":"","target":"20100","description":"…","enabled":true}],
 "policy_rules":[{"uuid":"…","interface":"lan","interface_display":"LAN","protocol":"any","action":"pass",
   "source":"192.168.1.20","source_not":false,"source_port":"","destination":"any","destination_not":false,
   "destination_port":"","gateway":"WAN2_GW","sequence":"4","description":"QOS GUI policy: …",
   "enabled":true,"managed":true}],
 "interface_options":[{"name":"lan","label":"LAN"}],
 "mode":"Live controls enabled: …"}
```
Compatibility: `wan` and `wewan` are always present (1.x clients read them);
they hold that line's state, or zeros when no line has that name. Each
configured line additionally appears as a top-level key with the same shape
(unless the name collides with another key). `lines` is the new, complete list.
`policy_rules` lists rules created by the plugin plus rules whose description
matches Settings > "Show other rules matching".

### GET status/lines *(new in 2.0)*
```json
{"status":"ok","nettest_targets":["wan","wan2"],
 "lines":[{"uuid":"…","name":"wan","label":"Fiber","enabled":true,"gateway":"WAN_DHCP","gateway_exists":true,
   "interface":"wan","if":"igb0","gateway_address":"203.0.113.1","pipe_down":10000,"pipe_up":10001,
   "adaptive":true,"min_down":40000,"max_down":90000,"min_up":4000,"max_up":9000,
   "ping_target":"1.1.1.1","nettest":true}]}
```

### GET status/gateways *(new in 2.0)*
```json
{"status":"ok",
 "gateways":[{"name":"WAN_DHCP","type":"gateway","interface":"wan","if":"igb0","address":"203.0.113.1","label":"…"}],
 "groups":[{"name":"WANGRP","type":"group","label":"…","tiers":[["WAN_DHCP"],["WAN2_GW"]],"poolopts":""}],
 "choices":[{"key":"wan_dhcp","gateway":"WAN_DHCP","label":"…","type":"gateway|group|missing","exists":true}]}
```

### GET status/ports
`{"status":"ok","forwards":[{"uuid","interface","interface_display","protocol","external_port","target","internal_port","description","enabled","validated"}],"port_policies":[{"uuid","interface","interface_display","protocol","dst_port","gateway","enabled","description"}]}`

### GET status/interfaces
Static IPv4 interfaces: `{"status":"ok","interfaces":[{"name":"lan","label":"LAN"}]}`

### GET status/aliases
`{"status":"ok","aliases":[{"name","description","type"}]}`

### GET status/provider_domains
`{"status":"ok","domains":{"streaming":["netflix.com","…"],"…":[]}}` (built-in lists plus extra domains from the settings)

### GET status/nettest_history?mode=bufferbloat|speedtest|upload
Newest first, at most 20: `{"status":"ok","mode":"bufferbloat","history":[<run>, …]}` where a run is the object `control/run_nettest` returned (without `status`).

### GET status/overflow_status
`{"status":"ok","monitor_enabled":false,"overflow_active":false,"moved_devices":["192.168.1.50"],"recent":["2026-12-25T10:00:00Z pct=91 rx_kbps=… tx_kbps=… wewan_pct=40 cap_kbps=0 throttled=0 moved=192.168.1.50"]}`

In `recent`, `pct` is the watched line's load and `wewan_pct` the overflow
line's load (key name kept from 1.x).

### GET status/logs?limit=10..1000
`{"status":"ok","entries":[{"timestamp":"2026-12-25T10:00:00+00:00","source":"gui|adaptive|overflow|database|nettest","message":"…"}]}` newest first.

### GET status/backups
`{"status":"ok","backups":[{"filename":"config-before-qos-device-route-20261225-100000.xml","action":"device route","timestamp":"20261225-100000","mtime":1798192800,"size_bytes":61234}]}` newest first.

---

## control

### GET control/priorities
```json
{"status":"ok","limits":{"min":1,"max":200},
 "groups":{"dns_ack":{"label":"DNS & TCP ACK","weight":150,"consistent":true,"queues":["20100","20101"],"configured":true},"…":{}},
 "preferences":{"dns_ack":150,"…":60,"default_traffic":60}}
```
Categories: `dns_ack gaming voip streaming browsing video_calls social downloads cloud_backup bulk_p2p` (+ `default_traffic` in preferences only). `configured` *(new)* is false when no queue belongs to the category.

### POST control/preview_priorities, POST control/apply_priorities
Parameters: one integer 1..200 per category (missing ones keep their current value), optional `default_traffic`.
Preview: `{"status":"ok","changes":[{"category","from","to","queues"}],"pending_profile_changes":["default_traffic"],"reload_required":true}`.
Apply: `{"status":"ok","before":{…groups},"after":{…groups},"backup":"/conf/qos-backups/…"}`.

### POST control/update_database
`{"status":"ok|completed","output":"refresh complete; failed_categories=0"}`

### POST control/run_nettest
Parameters: `target` = a line name with network tests on, `all`, or `wangrp`
(1.x name, same as `all`); `mode` = `bufferbloat`, `speedtest` or `upload`.

Single line: `{"status":"ok","timestamp":"…","target":"wan","result":{…}}`.
`all`/`wangrp`: `{"status":"ok","timestamp":"…","target":"all","members":{"wan":{…},"wan2":{…}}}`.

Result objects: bufferbloat `{"name","baseline_ms","loaded_ms","delta_ms","speed_mbps","grade":"A+|A|B|C|D|F"}`;
speedtest `{"name","download_mbps","upload_mbps","ping_ms"}`;
upload `{"name","upload_mbps","streams","baseline_ms","loaded_ms","delta_ms","shaper_max_up_kbit","clamp_to_line_ratio","recommended_max_up_kbit","verdict":"ok|clamp-above-line|clamp-wasting-upload|no-shaper-clamp|test-failed"}`.
A failed measurement has `"error"` instead. Speed tests are refused (status
`failed`) when the same target ran within Settings > "Minimum seconds between speed tests".

Changed in 2.0: targets are your line names. The special 1.x target that
ran a speed test on a bonded router over SSH no longer exists; any line,
including one whose gateway is a router on a LAN, is tested with host routes
through its gateway.

### GET control/devices
```json
{"status":"ok",
 "discovered":[{"ip":"192.168.1.20","hostname":"laptop","mac":"aa:bb:…","interface":"lan"}],
 "assigned":[{"uuid","ip","hostname","gateway_choice":"wan2","gateway":"WAN2_GW","enabled":true,"managed":true,"description":"QOS GUI device route: 192.168.1.20"}],
 "gateway_choices":["wan_dhcp","wan2_gw","wangrp"],
 "gateways":[{"key","gateway","label","type","exists"}]}
```
`gateways` is new; `gateway_choices` keeps the 1.x shape (list of keys).
Host names come from ISC DHCP, Kea or dnsmasq leases.

### POST control/assign_device
`ip` (IPv4 on a local network), `gateway_choice`.
`{"status":"ok","ip","interface","gateway","backup"}` plus `nat_warning` *(new)* when the gateway's next hop is on an internal interface and outbound NAT is in automatic mode.

### POST control/bulk_assign_device
`ips` (comma separated, at most 256), `gateway_choice`.
`{"status":"ok","backup","results":[{"ok":true,"ip","interface","gateway"},{"ok":false,"ip","message"}]}`

### POST control/remove_device
`ip`. `{"status":"ok","ip","backup","reload_output","disabled_not_deleted":false}` (rules not created by the plugin are disabled, not deleted).

### GET control/scheduler_status
`{"status":"ok","cake_installed":false,"kern_hz":1000,"links":[{"id":"wan","label":"Fiber","selected":"fq_codel|cake","running_down":"FQ_CODEL","running_up":"FQ_CODEL"}]}` (one link per line with both pipes).

### POST control/set_scheduler
`link` (line name), `scheduler` (`cake` or `fq_codel`). Needs os-cake. `{"status","message","backup"}`

### POST control/restore_backup
`filename` (as listed by `status/backups`).
`{"status":"ok","restored_from","pre_restore_backup","filter_reload","shaper_reload","interface_reload":"skipped","wireguard_reload":"skipped"}`
(`interface_reload`/`wireguard_reload` are kept for 1.x clients; the plugin no longer touches those subsystems.)

### POST control/add_port_policy
`interface`, `protocol` (`tcp`, `udp`, `tcp/udp`), `port` (`443`, `6881-6999`, comma list), `gateway_choice`.
`{"status":"ok","interface","protocol","port","gateway","backup"}`

### POST control/remove_port_policy
`uuid`. `{"status":"ok","backup","reload_output"}`

### POST control/add_policy_rule
`ip` (device IPv4, or `any`/`all` for every LAN-side device, which needs a specific destination),
`destination` (`any`, IPv4/IPv6 address or CIDR list, an alias, an interface network such as `lan`),
`protocol` (`any`, `tcp`, `udp`, `tcp/udp`), `gateway_choice` (`default` = no override),
`action` (`pass`, `block`, `reject`), optional `destination_port` (needs tcp/udp), `sequence` (0..99999).
`{"status":"ok","uuid","ip","action","destination","protocol","destination_port","sequence","gateway","interfaces","backup"}` (`uuid` new).

### POST control/update_policy_rule
`uuid`, `interfaces` (comma list), `action`, `protocol` (`any tcp udp tcp/udp icmp icmp6`),
`source`, `source_not` (`0`/`1`), `source_port`, `destination`, `destination_not`, `destination_port`,
`gateway` (empty = default; a gateway choice, a gateway name, or the rule's current gateway), `sequence`, `enabled` (`0`/`1`).
Only rules shown in the policy view can be edited. `{"status":"ok","uuid","backup","reload_output"}`

### POST control/remove_policy_rule
`uuid`. Only rules in the policy view. `{"status":"ok","backup","reload_output","disabled_not_deleted"}`

### GET control/adaptive_status
`{"status":"ok","enabled":true,"running":true,"rates":{"wan_down":90000,"wan_up":9000},"lines":[{"name","label","adaptive","down_kbit","up_kbit","min_down","max_down","min_up","max_up"}]}`
`rates` keeps the 1.x shape (`<line>_down`, `<line>_up`, live pipe rate in Kbit/s); `lines` is new.

### POST control/set_adaptive_mode
`enabled` (`1`/`0`). Stored in the settings (HA-synced). `{"status":"ok","enabled":true,"output":["…"]}`

### POST control/set_manual_rates
Only while adaptive mode is off. `<line>_down`, `<line>_up` in Kbit/s (100..100000000).
`{"status":"ok","applied":{"wan_down":80000}}`

### POST control/set_overflow_monitor
`enabled` (`1`/`0`). Enabling needs Settings > overflow line and gateway; it creates the
`QOS_OVERFLOW_DEVICES` alias and one floating rule. Disabling returns every moved device first.
`{"status":"ok","enabled":true}`

### POST control/set_wan_policy
Needs Settings > WAN policy group. `mode` (`failover` or `roundrobin`), `primary` (line name,
gateway choice or gateway name), optional `secondary` (default: the group's other members).
`{"status":"ok","mode","primary","secondary","backup"}`

Changed in 2.0: 1.x hard-wired the group `WANGRP` and `primary` = `wan`/`wewan`. With lines named
`wan` and `wewan` and the group set to `WANGRP`, 1.x calls work unchanged.

---

## settings *(new in 2.0)*

Standard OPNsense model endpoints for `//OPNsense/Qos`. Saving does not touch
the running system; call `service/reconfigure` afterwards.

* `GET settings/get`, `POST settings/set` (`{"qos":{…}}`)
* lines: `GET|POST settings/search_line`, `GET settings/get_line/<uuid>`, `POST settings/add_line`, `POST settings/set_line/<uuid>`, `POST settings/del_line/<uuid>`, `POST settings/toggle_line/<uuid>`
* gateway choices: `settings/search_choice`, `get_choice/<uuid>`, `add_choice`, `set_choice/<uuid>`, `del_choice/<uuid>`

## service *(new in 2.0)*

* `GET service/status`: `{"status":"ok","adaptive":{"enabled","running"},"overflow":{"enabled","running"},"ha_role"}`
* `POST service/reconfigure`: writes the runtime file and rc.conf.d entries, (re)starts or stops the daemons. `{"status":"ok","output":"OK"}`

---

## Changes from 1.x (summary)

| 1.x | 2.0 |
|---|---|
| fixed gateway keys (`wan`, `wewan`, `loadbalance`, `failover`, …) | keys from Settings > Gateway choices (or every gateway/group by name); define the old keys there to keep old clients working |
| fixed nettest targets (`wan`, `wewan`, `wangrp`, and one special bonded-router target) | line names and `all`; `wangrp` kept as an alias of `all`; the special target is gone |
| overview `wan`/`wewan` only | plus `lines` and one key per line |
| adaptive mode in `/etc/rc.conf` | in the settings (`general.adaptive_enabled`), HA-synced |
| overflow on/off in `/var/db/qos_policy/overflow_monitor.conf` | in the settings (`overflow.enabled`) |
| logs from flat files in `/var/log` | syslog, `/var/log/qos/` |
| restore reloaded interfaces and WireGuard | reloads filter and shaper only (`interface_reload`/`wireguard_reload` return `skipped`) |
| `remove_policy_rule` could disable any rule by uuid | only rules in the policy view |
