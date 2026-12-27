# Additional native storage pools over NFSv4

[Maintainer decision](https://github.com/FOGProject/fogproject/issues/3322#issuecomment-8078267755)

Keep the configured legacy NFSv4 pseudoroot and NFSv3 export paths and IDs. A native pool validated by the installer appears at `/.fog-pools-<pool-id>` within the NFSv4 namespace. Export exactly the bound pool root read-only and its `dev` read-write, with the same squashing and service identity as the pool's NFSv3 exports. FOS continues to mount with NFSv3.

An alternate pseudoroot would change existing client paths. A recursive bind or a parent export with `crossmnt` would expose filesystems beyond the approved plan. Each alias is an immediate child of the pseudoroot, so NFSv4 can reach it without exporting a container. Separate non-recursive root and `dev` binds give the kernel distinct boundaries for the two access modes. Use the existing native path and filesystem UUID checks before activation and apply the same UUID rule at startup. An absent or different filesystem leaves the alias unavailable and the server can start.

Reserve the namespace from image paths and all walks that start at the legacy image store. Check replication, sizing, chunk sweep, deletion, and installer metadata changes. Extend #3881's owned resource handling. Stop restore and unmount first, then read the mount table again before any image deletion. Treat a remaining mount as fatal even if it is on the same filesystem as the default store.

The persistent `fog-pools-v4.exports` link refers to a fragment in `/run`. Boot starts with an empty runtime directory. The restore helper publishes only UUID-validated, mounted pairs. The regular `fog-pools.exports` file remains the source of the original path pairs and the existing export check.

An alias exists only for a pool with a live row in `fog-pools.exports`. A pool that this file leaves out, or whose file is withdrawn, loses its alias. The saved alias exports in `/etc/fog/storage-pool-aliases/exports` hold the export IDs. Both renderers reserve the live and the reserved IDs of the other file, so an ID of an alias never goes to another pool. A pool that fails does not stop the others: the good ones are exported, and the installer and the boot service still report the failure. A plan change unmounts only an alias that is gone or that has another source or UUID.

The boot service has `After=` on the mount unit of each pool, and no `Requires=`. A `nofail` mount is not ordered before `local-fs.target`, so without it the service can run before the disk is there. A missing disk delays the service until the mount job fails, and then the other pools are set up. OpenRC's `localmount` runs `mount -a` and waits for it, `nofail` mounts included. It does not mount `noauto` or `_netdev` entries.

Manual NFS configuration preserves existing managed exports and binds. The installer reports the managed paths. To retire them, coordinate with clients, disable the `fog-pool-aliases` init service, remove the verified managed link and runtime fragment, and reload the exports. Unmount each `dev` bind before its root and verify the mount table before removing empty placeholders. The uninstaller removes owned resources and preserves administrator exports.

Validation includes both installer roles, stable IDs on a repeated install, renamed and removed pools, wrong UUID and reboot without the source disk, a source on the same filesystem as the default, live v3/v4 clients, administrator export preservation, and an uninstall blocked by a busy bind. Phase 4 consumer conversions remain in #3814.
