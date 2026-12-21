# Recycle bin plugin contract

Phase 2 wires the shared engine into host, printer, and iPXE-menu deletion. Production plugin root types will be enabled in a later phase.

## Declared rows

Use the enabled foreign keys in `commons/schema-constraints.php` with the plugin identifier as the string `group`. The engine follows installed `CASCADE` keys declared as `junction` or `satellite`, locks the rows during capture, and restores them in parent-first order. An ordinary plugin needs no recycle bin listener for those rows. The engine validates declarations again on restore, skips a row whose other owner is gone, and refuses links to a removed or changed schema. A scoped caller needs sufficient live authorization to reattach a separate owner. The declaration alone cannot establish that authorization. Use `SET NULL` for surviving references and `RESTRICT` for deletion guards. Neither declares a dependent row for recreation.

## Side-effect events

Register both events on the existing HookManager when a `DELETEMASS_API` handler has related state outside the declared keys.

- `RECYCLEBIN_CAPTURE` runs before destructive work on the locked root. It receives the route `type`, original `id`, and `extra` by reference. Set `extra[$pluginName]` to JSON-compatible data owned by that plugin. Throw to refuse the operation.
- `RECYCLEBIN_RESTORE` receives the same `type` and `id`, the archived `extra` data, and `handled` by reference. It runs after declared rows are restored and before the archive is removed. Apply the plugin's current scope checks, restore the saved state using the same transaction connection, and append the plugin name to `handled`. Throw on refusal. An archive with an unhandled entry stays in the bin.

A listener joins the current database transaction. Use transactional writes on that connection and throw on error. Keep external effects such as filesystem and network operations out of these events. Payloads are stored server-side. Keep credentials and executable work out of ordinary plugin payloads.

## Deferred work

Trust-bearing activation keeps the existing decision. A restored user starts disabled with the API token cleared. Storage nodes and LDAP servers restore their prior values. These types remain outside Phase 2.

Track held physical file deletion separately. Image and snapin file-delete requests will need a hold tied to the archive, released on manual purge or retention expiry, with restore canceling the held deletion. The follow-up PR must describe the delayed reclaim of storage space.
