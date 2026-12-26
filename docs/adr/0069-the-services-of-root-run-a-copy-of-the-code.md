# The services that run as root run a copy of the code that only root can change

## Status

accepted, 2026-12-25, on the maintainer's approval of the plan for #3929. It is
the last step of #3819. It builds on #3924 (the logs), #3925 (`FOG_WEB_DIR` is
not `BASEPATH`) and #3928 (approved plugins).

## Context

Nine FOG services run as root: FileDeleter, ImageSize, ImageVerify,
MulticastManager, NetworkServices, PingHosts, Scheduler, SnapinHash and
SyncReplicator. `/opt/fog/service/etc/config.php` named the web folder, and each
service loaded `commons/base.inc.php` and every class from there.

The installer gives the web folder to the web server user. So any bug in a page
that writes a file was a way to run code as root: put a class in the web folder
and wait until a service starts.

## Decision

- **D1. The installer builds a copy in `/opt/fog/lib/web`.** It holds `commons`,
  `src`, `vendor` and `lib`, with the plugins that come with FOG, and the two
  scripts of `maintenance/` that the installer runs as root: `node_creds.php` on
  a storage node, and `main_node_key.php` on the main server (#3930). The
  installer runs them only from a copy that it installed in the same run. The
  source is the installer's own `packages/web` and never the web folder, where
  `--oldcopy` can leave the files of an older release. A link to a plugin in the
  source is left out, and any other link stops the build.
  `bin/fog-node-key.php`, which an admin runs as root, loads its classes from
  the source folder that holds it and reads the web folder only as text.
- **D2. All of it belongs to root**, mode 0755 and 0644. The installer writes
  `config.class.php` and `fogpaths.php` in it. `config.class.php` is 0600, so
  there are now two files with the database password. The programs that a service
  starts as another user (`chunk-index.php`, `imagepull.php`, `lftp`) do not
  read it.
- **D3. `etc/config.php` picks the folder by the effective user ID.** Root gets
  the copy. The four services that run as the web server user (AgentReleaseSync,
  PluginRunner, RetentionRunner, WebhookSender) get the web folder, as before. A
  user ID that cannot be read gets the copy. No unit file changes.
- **D4. A service of root checks the copy at its start, and refuses it**, when a
  file, a folder or a folder above it does not belong to root, can be written by
  the group or by others, or is a link, or when a part is gone. The installer
  writes the number of files and folders last, into `.fog-root-code`. The service
  then writes one line that names the installer and ends. It never uses the web
  folder in place of the copy. The check is in `service_lib.php`, because the
  class with the same rule for plugins is a part of the copy.
- **D5. The copy is built beside the old one and swapped by a rename**, with the
  services stopped. The build comes before the web folder changes. A failure of
  either is an error of the installer, and the old copy stays.
- **D6. `bin/fog-service-code.sh` builds the copy again** from a checkout,
  without a full install. It is for developers: a change in `packages/web`
  reaches the services of root only through the copy.
- **D7. `bin/revertfog.sh` removes the copy** and leaves the daemons stopped. The
  copy is 1.6 code and must not run on a 1.5 database, and the daemon scripts of
  1.6 cannot load a 1.5 web tree. The 1.5 installer starts its own.

## Consequences

- PHP files that an admin puts in the web folder no longer run in the services
  of root. That includes a plugin in `lib/plugins` of the web folder that did not
  come with FOG. A service names such a plugin in its log at its start. The place
  for it is `/opt/fog/plugins`, with an approval (#3928).
- A database password that is changed by hand must be changed in both files, or
  by a new run of the installer.
- `/opt/fog`, `/opt/fog/lib` and every folder above them must belong to root and
  be closed for writes by the group and by others. The installer sets the first
  two. For one above them it stops and names the folder, because that one is the
  admin's.
- The copy holds no catalogs of the web pages. The services have always used the
  English texts.
- An older installer replaces `service_lib.php` and `etc/config.php` together, so
  its services load the web folder, as they did.

## What this does not protect

- **The web server user still controls the page and the database.** It can create
  a task, change a setting and read what FOG stores. The services of root act on
  rows of that database. What they do with a value is a matter for each service.
- **An old break-in is not cleaned.** Code that already ran as root can have
  changed anything, also the copy and the checks. The answer to that is a new
  installation of the server.
- The source folder of the installer is trusted. Whoever can change the checkout
  that root installs from can change what root runs.
- PHP's own configuration is trusted: `php.ini`, `auto_prepend_file` and
  `opcache.file_cache`. FOG sets none of them for a service. An admin who turns on
  a file cache for the command line must keep that folder closed for others.

## Rejected

- **A web folder that belongs to root.** One tree and no second password file.
  But the web server user writes below it, for example the asset links of
  plugins, and admins put files there. Each place would need an exception, and
  one that is missed is the old hole again, with no sign of it.
- **One account for each service.** It limits a service better than any check of
  its code. But the services start programs as other users, read keys that only
  root can read, and one of them changes the network settings of the server.
  Splitting that into accounts is a change of each service, of each
  distribution's units and of every existing server. It stays possible after this
  step.
- **The web folder with a check of each file.** A list of hashes in a root-only
  file would find a changed file, but only until the check ends: the web server
  user can change the file between the check and the load.
