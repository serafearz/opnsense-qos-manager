# QoS Manager for OPNsense

A plugin for [OPNsense](https://opnsense.org/) 26.7 that puts traffic
priorities, adaptive bufferbloat control and per-device gateway routing on
one page (**Firewall > Shaper > QoS Manager**), on top of OPNsense's own
traffic shaper and firewall rules.

> This is a third-party plugin. It is **not made or endorsed by the
> OPNsense project**. "OPNsense" is a trademark of Deciso B.V.; it is used
> here only to say which software the plugin works with.

![Priorities tab](docs/screenshots/priorities.png)

## What it does

* **Priorities.** Set how much of a congested line each traffic category
  gets (DNS/ACK, browsing, streaming, gaming, VoIP, video calls, social,
  downloads, cloud backup, P2P). It changes the weights of your shaper
  queues, with a preview, and rolls back if the shaper fails to reload.
* **Adaptive shaping.** A small daemon pings through each internet line
  and moves the line's download and upload pipe up and down between limits
  you set, so latency stays low under load without a fixed, conservative
  cap. Choose FQ-CoDel or CAKE (with the os-cake plugin) per line.
* **Device routing and policies.** Send all internet traffic of a device,
  one port, or one destination out a chosen gateway or gateway group, in a
  few clicks, single or in bulk. Local networks stay local. It checks
  whether outbound NAT is needed for a gateway behind an internal network.
* **Device-level overflow.** When one line stays saturated, the heaviest
  device moves to another gateway as a whole (all its connections at once,
  so streaming services never see one device on two addresses), and moves
  back when it has been idle.
* **Network tests.** Bufferbloat grade, speed and upload tests per line,
  pinned to that line, with history.
* **Provider database.** Address lists of well-known streaming, gaming,
  calling, social, update and backup services, refreshed daily from your
  own resolver, for shaper rules.
* **Safety net.** Every change backs up the whole configuration first; one
  click restores any backup (and backs up the current state before doing
  so). Every change is logged.
* **API.** Everything the page does is available through a documented,
  versioned API ([docs/API.md](docs/API.md)), with a read-only ACL for
  monitoring tools and apps.

![Adaptive tab](docs/screenshots/adaptive.png)

## Requirements

* OPNsense 26.7 (the package contains no binaries).
* For shaping: pipes and queues under Firewall > Shaper (the plugin tunes
  them, it does not create them). For CAKE: the os-cake plugin.
* For the provider database: Unbound or another local resolver.
* For network tests: the test servers set in the settings must be
  reachable from the firewall.

## Install

The plugin is not in the official OPNsense plugin repository. It comes
from its own signed package repository, which OPNsense then treats like
any community repository: the plugin shows up under System > Firmware >
Plugins and its updates under System > Firmware > Updates.

1. Add the repository (console shell or SSH, as root):
   ```
   fetch -o /usr/local/etc/pkg/repos/qosmanager.conf https://serafearz.github.io/opnsense-qos-manager/qosmanager.conf
   fetch -o /usr/local/etc/pkg/repos/qosmanager.pub  https://serafearz.github.io/opnsense-qos-manager/qosmanager.pub
   pkg update -f
   ```
2. Check the key (optional, recommended):
   ```
   sha256 /usr/local/etc/pkg/repos/qosmanager.pub
   ```
   must print
   `83fbe20c4c364730ab4550d9a1c35cb67d7c9090341ee9e2af26e77479ea43f4`.
   Every catalogue is checked against this key: `pkg update` prints
   `Invalid signature, removing repository` and offers nothing from it if
   the repository was not signed with the matching private key.
   `pkg search os-qos-manager` should list the plugin.
3. In the web interface: **System > Firmware > Plugins**. Community
   plugins are hidden at first: click *Click to view the community
   plugins.* at the bottom of the list, find **os-qos-manager** (tier 4,
   repository QoSManager) and press **+** to install. Or from the shell:
   `pkg install os-qos-manager`.
4. Reload the web interface and open **Firewall > Shaper > QoS Manager**.

Updates arrive with the normal firmware updates (System > Firmware >
Updates, or `pkg upgrade os-qos-manager`); settings, rules and backups are
kept. Coming from a hand-copied 1.x installation? Read
[docs/UPGRADING.md](docs/UPGRADING.md) **before** installing.

To remove the repository again: uninstall the plugin first if you want,
then `rm /usr/local/etc/pkg/repos/qosmanager.conf
/usr/local/etc/pkg/repos/qosmanager.pub && pkg update -f`.

Without the repository, a package file can also be installed directly with
`pkg add ./os-qos-manager-<version>.pkg`. To build the package yourself,
see [Building](#building); to publish a repository, see
[docs/RELEASING.md](docs/RELEASING.md).

### High availability

Install the package on **both** firewalls (packages are not synced), then
tick **QoS Manager** under System > High Availability > Settings so the
backup receives the settings. The daemons only act on the CARP master.

### API user

For a monitoring tool or phone app, create a user with only the privilege
*Firewall: Shaper: QoS Manager* (`page-firewall-qos`, look only), add
*Firewall: Shaper: QoS Manager: changes* (`page-firewall-qos-edit`) to allow
changes, and give it an API key. Never give the second one to a read-only
user: the plugin writes its files itself, so *Deny config write* does not
stop it.

## First steps

1. **Settings > Lines:** add one entry per internet line: a short name
   (`wan`, `wan2`), its gateway and, for shaping, its download and upload
   pipe. For adaptive shaping, tick *Adaptive* and set the minimum and
   maximum (start with about 90% of what the line really delivers).
2. **Settings > Priority queues:** pick the shaper queues each category
   controls, or name your queues `QOS_<CATEGORY>_...` (for example
   `QOS_STREAMING_DOWN`) and they are found automatically.
3. Press **Save and apply**, then **Enable** adaptive mode on the
   *Adaptive & tests* tab and run a bufferbloat test.
4. Optional: **Settings > Gateway choices** to offer only some gateways
   under short names, and **Device-level overflow** to spread load.

![Device routing tab](docs/screenshots/devices.png)

## Uninstall

System > Firmware > Plugins, os-qos-manager, the remove button; or

```
pkg delete os-qos-manager
```

Removing the package stops its daemons, returns moved devices, puts the
shaper pipes back at their configured rates and removes its cron job and
services. With *Clean up on uninstall* (off by default) it also removes the
firewall rules (including every device route), outbound NAT entries and
aliases it created, after writing a final backup to `/conf/qos-backups/`.
Your own rules, pipes and queues are left alone. The plugin's settings (`OPNsense/Qos` in the
configuration) and the backups directory stay, so a reinstall picks up
where you left off; delete `/conf/qos-backups/` by hand when you no longer
need it.

## Building

On any OPNsense or FreeBSD machine, no network needed:

```
git clone <this repository> qos-manager && cd qos-manager
sh tools/build-pkg.sh            # writes work/pkg/os-qos-manager-<version>.pkg
```

Or with the official tooling: copy the directory to
`net-mgmt/qos-manager` in an [opnsense/plugins](https://github.com/opnsense/plugins)
checkout and run `make package`.

## Tests

* `tests/lint.sh`: PHP lint, shellcheck, Python compile and pyflakes, XML.
* `tests/smoke.sh`: exercises the API of an installed plugin on a test
  firewall (read endpoints, settings, a device route and its removal,
  backups). Never point it at a production firewall.

## Documentation

* [docs/API.md](docs/API.md): every endpoint, parameters and responses.
* [docs/UPGRADING.md](docs/UPGRADING.md): moving from a 1.x installation.
* [docs/RELEASING.md](docs/RELEASING.md): building and publishing the
  signed package repository.
* [CHANGELOG.md](CHANGELOG.md), [SECURITY.md](SECURITY.md),
  [CONTRIBUTING.md](CONTRIBUTING.md).

## License

BSD 2-Clause, see [LICENSE](LICENSE).
