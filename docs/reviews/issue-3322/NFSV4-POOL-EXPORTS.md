# Additional native storage pools over NFSv4

[Maintainer decision](https://github.com/FOGProject/fogproject/issues/3322#issuecomment-8078267755)

Keep the configured legacy NFSv4 pseudoroot and NFSv3 export paths and IDs. A native pool validated by the installer can appear at `/.fog-pools/<pool-id>` within the NFSv4 namespace. Export exactly the bound pool root read-only and its `dev` read-write, with the same squashing and service identity as the pool's NFSv3 exports. FOS continues to mount with NFSv3.

An alternate pseudoroot would change existing client paths. A recursive bind or a parent export with `crossmnt` would expose filesystems beyond the approved plan. Use a non-recursive bind and explicit child exports. Use the existing native path and filesystem UUID checks before activation and apply the same UUID rule at startup. An absent or different filesystem leaves the alias unavailable and the server can start.

Reserve the namespace from image paths and all walks that start at the legacy image store. Check replication, sizing, chunk sweep, deletion, and installer metadata changes. Extend #3881's owned resource handling. Stop restore and unmount first, then read the mount table again before any image deletion. Treat a remaining mount as fatal even if it is on the same filesystem as the default store.

Manual NFS configuration preserves existing managed exports and binds. Document how to recognize and retire FOG's aliases manually. The uninstaller removes owned resources and preserves administrator exports.

Validation includes both installer roles, stable IDs on a repeated install, renamed and removed pools, wrong UUID and reboot without the source disk, a source on the same filesystem as the default, live v3/v4 clients, administrator export preservation, and an uninstall blocked by a busy bind. Phase 4 consumer conversions remain in #3814.
