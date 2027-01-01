# FOG Project

FOG is a free, open-source system to image, deploy and manage computers over the
network. Clients boot from the network with PXE and iPXE, and FOS (FOG's own Linux)
captures or deploys the disk image with Partclone. A web UI and a REST API control
everything.

- Capture and deploy Windows and Linux images, by unicast or multicast.
- Register hosts from the boot menu, and keep a hardware inventory.
- Manage enrolled computers with the [FOG Agent](https://github.com/FOGProject/fog-agent):
  install software through Chocolatey or winget on Windows, and flatpak or snap on
  Linux, run snapins (one-off scripts and
  installers), add printers, rename hosts and join them to Active Directory.
- Schedule tasks, wipe disks, and run memory and disk tests.
- Spread images over storage nodes and sites.

Documentation: <https://docs.fogproject.org>

## Compatibility

Nightly results across supported PHP and database versions. Pull requests gate on PHP 7.4 and MariaDB 10.5. The rest run nightly.

| | dev-branch | ![](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/FOGProject/fogproject/ci-badges/beta/branch.json) |
|---|---|---|
| PHP 7.4 | ![](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/FOGProject/fogproject/ci-badges/dev-branch/php-7.4.json) | ![](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/FOGProject/fogproject/ci-badges/beta/php-7.4.json) |
| PHP 8.3 | ![](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/FOGProject/fogproject/ci-badges/dev-branch/php-8.3.json) | ![](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/FOGProject/fogproject/ci-badges/beta/php-8.3.json) |
| PHP 8.4 | ![](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/FOGProject/fogproject/ci-badges/dev-branch/php-8.4.json) | ![](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/FOGProject/fogproject/ci-badges/beta/php-8.4.json) |
| PHP 8.5 | ![](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/FOGProject/fogproject/ci-badges/dev-branch/php-8.5.json) | ![](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/FOGProject/fogproject/ci-badges/beta/php-8.5.json) |
| MariaDB 10.5 | ![](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/FOGProject/fogproject/ci-badges/dev-branch/mariadb-10.5.json) | ![](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/FOGProject/fogproject/ci-badges/beta/mariadb-10.5.json) |
| MariaDB 11.8 | ![](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/FOGProject/fogproject/ci-badges/dev-branch/mariadb-11.8.json) | ![](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/FOGProject/fogproject/ci-badges/beta/mariadb-11.8.json) |
| MySQL 8.0 | ![](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/FOGProject/fogproject/ci-badges/dev-branch/mysql-8.0.json) | ![](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/FOGProject/fogproject/ci-badges/beta/mysql-8.0.json) |
| MySQL 8.0.13 | ![](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/FOGProject/fogproject/ci-badges/dev-branch/mysql-8.0.13.json) | ![](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/FOGProject/fogproject/ci-badges/beta/mysql-8.0.13.json) |
| MySQL 9 | ![](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/FOGProject/fogproject/ci-badges/dev-branch/mysql-9.json) | ![](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/FOGProject/fogproject/ci-badges/beta/mysql-9.json) |

## Support FOG

FOG is free. If it saves your school or company time, please
[sponsor Tom Elliott](https://github.com/sponsors/mastacontrola), FOG's lead developer.
Sponsorships go to Tom personally and help pay for development tools.

To help with project hosting instead, [donate to FOG Project](https://fogproject.org/donate).

## Install

Install and update your Linux server first.

### One command

As root, run:

```
curl -fsSL https://raw.githubusercontent.com/FOGProject/fogproject/stable/bin/bootstrap.sh | bash
```

The script installs git, clones FOG to `/root/fogproject`, and starts the installer.
Pass options after `bash -s --`:

| Option | What it does |
|---|---|
| `--channel stable\|patches\|beta\|rc` | The line to install. The default is `stable` |
| `--branch <name>` | Check out a branch or a tag, for example to test a pull request |
| `--git-path <dir>` | Clone to another folder |
| `-y` | Run the installer unattended |

For example, to install the latest patches:
`curl -fsSL https://raw.githubusercontent.com/FOGProject/fogproject/stable/bin/bootstrap.sh | bash -s -- --channel patches`

### From a clone

Download FOG and run the installer as root.

```
git clone https://github.com/FOGProject/fogproject.git
cd fogproject/bin
sudo ./installfog.sh
```

The clone checks out `stable`, the latest release. Most sites want this.

To install the latest patches before the next release, check out `dev-branch` before
you run the installer:

```
git clone https://github.com/FOGProject/fogproject.git
cd fogproject
git checkout dev-branch
cd bin
sudo ./installfog.sh
```

A ZIP or a tar archive works too:
`https://github.com/FOGProject/fogproject/archive/stable.zip` or
`https://github.com/FOGProject/fogproject/archive/stable.tar.gz`.

Installation guide: <https://docs.fogproject.org/en/latest/installation/server/>

## Branches and update channels

| Channel | Branch | What it holds |
|---|---|---|
| `stable` | [`stable`](https://github.com/FOGProject/fogproject/tree/stable) | The latest release. `master` holds the same release, without the patches that follow it |
| `patches` | [`dev-branch`](https://github.com/FOGProject/fogproject/tree/dev-branch) | Bug fixes, security fixes and small features for the current release. They go to `stable` with the next release. While a release candidate is out, only severe fixes |
| `beta` | [`working-1.9`](https://github.com/FOGProject/fogproject/tree/working-1.9) | The next release, in development. The updater picks the newest `working-*` branch |
| `rc` | [`rc-*`](https://github.com/FOGProject/fogproject/branches/all?query=rc-) | The release candidate, when one is out. The updater picks the newest `rc-*` branch |

The channel is the value of `FOG_update_channel` in `.fogsettings`, or the value of
`bin/updatefog.sh --channel`. Your server reports the same word in `FOG_CHANNEL`. The
older names `staging` and `dev` still work, and mean `patches` and `beta`.

| Channel | Version |
|---|---|
| Stable | [![stable version](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/FOGProject/fog-workflows/main/badges/stable.json)](https://github.com/FOGProject/fogproject/tree/stable) |
| Patches | [![dev-branch version](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/FOGProject/fog-workflows/main/badges/dev-branch.json)](https://github.com/FOGProject/fogproject/tree/dev-branch) |
| Beta | [![beta version](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/FOGProject/fog-workflows/main/badges/beta.json)](https://github.com/FOGProject/fogproject/branches/all?query=working-) |

### Version numbers

| Version | Example | Where |
|---|---|---|
| `Major.Minor.Patch` | `1.7.2` | A release, on `stable` and `master` |
| `Major.Minor.Patch.N` | `1.7.2.14` | `dev-branch`: the release plus N commits |
| `Major.Minor.0-beta.N` | `1.8.0-beta.120` | A `working-*` branch |
| `Major.Minor.0-RC-N` | `1.6.0-RC-21` | A release candidate, on an `rc-*` branch |

## Install tests

The installer is tested on each supported distribution in
[fog-workflows](https://github.com/FOGProject/fog-workflows).

| Workflow | Status |
|---|---|
| Release | [![Stable Release](https://github.com/FOGProject/fog-workflows/actions/workflows/stable-releases.yml/badge.svg)](https://github.com/FOGProject/fog-workflows/actions/workflows/stable-releases.yml) |
| All distributions | [![All distros](https://github.com/FOGProject/fog-workflows/actions/workflows/run_all_distros.yml/badge.svg)](https://github.com/FOGProject/fog-workflows/actions/workflows/run_all_distros.yml) |
| AlmaLinux | [![AlmaLinux 10](https://github.com/FOGProject/fog-workflows/actions/workflows/distro_alma_10.yml/badge.svg)](https://github.com/FOGProject/fog-workflows/actions/workflows/distro_alma_10.yml) [![AlmaLinux 9](https://github.com/FOGProject/fog-workflows/actions/workflows/distro_alma_9.yml/badge.svg)](https://github.com/FOGProject/fog-workflows/actions/workflows/distro_alma_9.yml) |
| Debian | [![Debian 13](https://github.com/FOGProject/fog-workflows/actions/workflows/distro_debian_13.yml/badge.svg)](https://github.com/FOGProject/fog-workflows/actions/workflows/distro_debian_13.yml) [![Debian 12](https://github.com/FOGProject/fog-workflows/actions/workflows/distro_debian_12.yml/badge.svg)](https://github.com/FOGProject/fog-workflows/actions/workflows/distro_debian_12.yml) |
| Ubuntu | [![Ubuntu 24.04](https://github.com/FOGProject/fog-workflows/actions/workflows/extra_distro_ubuntu_24_04.yml/badge.svg)](https://github.com/FOGProject/fog-workflows/actions/workflows/extra_distro_ubuntu_24_04.yml) |

## Help

- Documentation: <https://docs.fogproject.org>
- Forum: <https://forums.fogproject.org>
- Bugs and feature requests: [GitHub issues](https://github.com/FOGProject/fogproject/issues)
- The old wiki (<https://wiki.fogproject.org>) is kept for reference. It describes
  older releases.

Reference files in this repository:

- [docs/CSV_IMPORT_EXPORT.md](docs/CSV_IMPORT_EXPORT.md): the file format of the
  mass import and export, per object type.
- [docs/GROUP_SHARED_STATE.md](docs/GROUP_SHARED_STATE.md): how the group edit page
  shows what the member hosts share.

## Translate

FOG uses [Weblate](https://weblate.org/) for its translations. To help with your
language, sign in at <https://hosted.weblate.org/projects/fogproject/>. You need no
Git and no code.

## Development

The base of your pull request depends on your change, and on whether a release candidate
is out. See the table in [CONTRIBUTING.md](CONTRIBUTING.md#versions-and-branches).
