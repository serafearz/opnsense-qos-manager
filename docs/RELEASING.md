# Releasing: building and publishing the package repository

Users install the plugin from a signed pkg(8) repository (see "Install" in
the README). A release adds the new package to that repository. The
packages cannot be built by a hosted CI runner: `pkg create` and `pkg repo`
need FreeBSD, so every step below runs on an OPNsense box (a throwaway
test VM is ideal) except the publishing.

## One-time setup

1. Create the signing key on a machine you trust, never on the web server
   and never in this repository:
   ```
   mkdir -m 700 ~/qos-repo-keys && cd ~/qos-repo-keys
   (umask 077; openssl genrsa -out repo.key 4096)
   openssl rsa -in repo.key -pubout -out repo.pub
   ```
   Commit `repo.pub` as `repo/qosmanager.pub` and put its SHA-256 in the
   README. Back up `repo.key` offline: losing it means every user has to
   fetch a new public key; leaking it means anyone can sign packages for
   their firewalls.
2. Choose where the repository is served (any static HTTPS host). With
   GitHub Pages: an orphan branch `gh-pages` in this repository, Pages
   enabled for that branch, URL `https://<OWNER>.github.io/<REPO>/`. Set
   that URL in `repo/qosmanager.conf` and in the README install commands
   (replace `<OWNER>/<REPO>`).

## Each release

1. Bump `PLUGIN_VERSION` in the Makefile (and `VERSION` in
   `QosCommon.php`, `<version>` in the model when it changed), add a
   CHANGELOG entry, run `sh tests/lint.sh`, commit and tag `v<version>`.
2. Build on an OPNsense box of the oldest supported version (26.7):
   ```
   git archive --prefix=qos/ v<version> | ssh root@buildbox 'rm -rf qos && tar xf -'
   ssh root@buildbox 'cd qos && sh tools/build-pkg.sh work/pkg'
   ```
   The package is architecture independent (`abi: FreeBSD:*:*`), so one
   build serves every ABI. The repository directory for OPNsense 26.7 is
   `FreeBSD:15:amd64` (`pkg config abi` on the box prints it; 26.1 would
   be `FreeBSD:14:amd64`).
3. Copy the current repository to the build box, add the package and sign
   (the key is streamed in and only kept in a private temporary file while
   the script runs):
   ```
   git clone --branch gh-pages <this repository> site     # on your machine
   tar cf - -C site . | ssh root@buildbox 'rm -rf site && mkdir site && tar xf - -C site'
   ssh root@buildbox 'cd qos && sh tools/make-repo.sh -k - -o ../site work/pkg/os-qos-manager-<version>.pkg' < ~/qos-repo-keys/repo.key
   ```
   `make-repo.sh` refuses to run if the key does not match
   `repo/qosmanager.pub`, keeps the older packages in `All/` so users can
   still reinstall them, and finishes by verifying the signed catalogue
   with the public key. Add `-a <ABI>` once per extra ABI directory.
4. Copy the result back and publish:
   ```
   ssh root@buildbox 'tar cf - -C site .' | tar xf - -C site
   cd site && git add -A && git commit -m "os-qos-manager <version>" && git push origin gh-pages
   ```
5. Check from a firewall that already has the repository:
   `pkg update -f && pkg search -e os-qos-manager-<version>`, then
   System > Firmware > Updates shows the new version.

## Repository layout

```
qosmanager.conf            the file users copy to /usr/local/etc/pkg/repos/
qosmanager.pub             public key (same as repo/qosmanager.pub)
index.html, .nojekyll      landing page; .nojekyll stops Pages from filtering files
FreeBSD:15:amd64/
  meta.conf, meta          repository format description
  packagesite.pkg          signed catalogue (packagesite.tzst is a copy)
  data.pkg                 signed catalogue data (data.tzst is a copy)
  All/os-qos-manager-<version>.pkg
```

## Withdrawing a release

Delete the package from `All/`, run `make-repo.sh` again with any package
still listed (for example the previous version) and publish. Firewalls
that already installed it keep it until the next update.
