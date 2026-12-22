# Recycle bin plugin contract

Phase 2 wires the shared engine into host, printer, and iPXE-menu deletion. Phase 3 (#3158) adds a generic engine for every other type. Each unit of Phase 3 turns on more types.

## Types

`FOG\Items\RecyclePolicy::registry()` derives the types. A type is a class in `Route::$validClasses` or in the `API_VALID_CLASSES` hook, whose permission node has a `delete` action. The registry leaves out the excluded classes (each with its reason), the child classes, and the runtime classes. A plugin class joins the registry while the plugin is installed. `RecyclePolicy::ACTIVATED` is the gate that turns a registered type on. The gate goes away at the end of Phase 3.

Plugin root types are not turned on yet. Unit 6 of Phase 3 turns them on.

## Declared rows

Use the enabled foreign keys in `commons/schema-constraints.php`. A plugin uses its identifier as the string `group`. When an object is deleted, the engine copies these rows into the snapshot:

- the rows of the final cascade map, after the `DELETEMASS_API` listeners have changed it;
- the rows of every installed `CASCADE` key declared as `junction` or `satellite`, recursively, from core and plugins.

The engine locks each row while it copies it, and keeps each row once by table and primary key. It counts the rows of `work` keys and of the runtime classes in `omitted` and does not restore them. It never copies a credential table, and it strips credential columns. When the installed keys or a table cannot be read, the delete is refused and nothing is deleted.

A row of the cascade map needs an owner: a filter term whose values are the deleted ids. A plugin row also needs a declared key to the deleted object. A row without them is counted in `unrestorable` and reported on restore. In a bulk delete, a row that no one deleted object owns is counted on each of them. A plugin that must keep such a row uses the side-effect events below. Core resolves the polymorphic `bundleItems.biItemID` by `biType`. A row of any other table with a `poly` declaration names a target that a restore cannot check, so it is counted in `unrestorable` too (`RecyclePolicy::unresolvedPoly()`). Examples are `ldapUserGrant`, `oidcUserGrant` and `syncStates`.

Use `SET NULL` for a surviving reference. The engine records the surviving rows that such a key clears. A restore points a row back only when the row is still clear and the caller can see it, and reports the others. Use `RESTRICT` for a deletion guard. Neither declares a dependent row for recreation.

## Restore

The engine checks the saved copy against the installed declarations again before it writes. A table, key or link that a declaration does not allow refuses the restore. The object comes back with its original id. Each unique key must be free: a live holder that the caller can see is named. A missing `SET NULL` parent of the object is cleared and reported. A missing `RESTRICT` parent refuses the restore. A dependent row needs a restored owner and live parents that the caller can see. Otherwise the engine skips the row and reports the reason. The declaration alone cannot establish that a scoped caller may reattach a separate owner. A duplicate key refuses the whole restore.

The scope check reads the object's saved site membership from the snapshot. It never tests a live row that reuses the id.

A type whose plugin was removed stays in the bin. Only a holder of `*` sees it or purges it. A restore is refused, and the message names the plugin.

Each delete, restore and purge writes a `<type>.deleted`, `<type>.restored` or `<type>.purged` audit row and a History row. A restore of a type that has webhooks sends `<type>.created` with `restored: true`.

## Side-effect events

Register both events on the existing HookManager when a `DELETEMASS_API` handler has related state outside the declared keys.

- `RECYCLEBIN_CAPTURE` runs before destructive work on the locked root. It receives the route `type`, original `id`, and `extra` by reference. Set `extra[$pluginName]` to JSON-compatible data owned by that plugin. Throw to refuse the operation.
- `RECYCLEBIN_RESTORE` receives the same `type` and `id`, the archived `extra` data, and `handled` by reference. It runs after declared rows are restored and before the archive is removed. Apply the plugin's current scope checks, restore the saved state using the same transaction connection, and append the plugin name to `handled`. Throw on refusal. An archive with an unhandled entry stays in the bin.

A listener joins the current database transaction. Use transactional writes on that connection and throw on error. Keep external effects such as filesystem and network operations out of these events. Payloads are stored server-side. Keep credentials and executable work out of ordinary plugin payloads.

## Trust-bearing types

Unit 5b turns on users, user groups, roles, sites and storage nodes.

- Restoring a user, role, user group or site needs `*` (`RecyclePolicy::restoreNeedsAll()`).
- A restored user is turned off, with no password and no API token (`RecyclePolicy::RESTORE_AS`). An administrator sets a new password and turns the account on.
- A snapshot never keeps a row of `RecyclePolicy::CREDENTIAL_TABLES`: API tokens, OAuth clients, remember-me logins, boot PINs, OIDC identity links and webhook endpoints. The restore notes count them.
- A storage node comes back as it was: its sealed password and key are the same ciphertext, and its approved node key comes back. A node whose storage group has another master now comes back as a normal node (`RecyclePolicy::YIELDS`). A site whose catch-all flag another site holds now comes back without it.

Unit 6 turns on the plugin root types. A plugin's sealed secrets restore as they were.
