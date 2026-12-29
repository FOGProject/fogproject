# Recycle bin plugin contract

Phase 2 wires the shared engine into host, printer, and iPXE-menu deletion. Phase 3 (#3158) adds a generic engine for every other type. Each unit of Phase 3 turns on more types.

## Types

`FOG\Items\RecyclePolicy::registry()` derives the types. A type is a class in `Route::$validClasses` or in the `API_VALID_CLASSES` hook, whose permission node has a `delete` action. The registry leaves out the excluded classes (each with its reason), the child classes, and the runtime classes. A plugin class joins the registry while the plugin is installed. Every registered type is on: unit 6 of Phase 3 removed the activation gate.

A plugin cannot add its classes to `RecyclePolicy::CHILD`, so the registry derives them. These plugin classes are not types of their own:

- A link: its table is the child of two or more enabled `junction` declarations, such as `ldapGroupRoleAssoc`.
- A credential: its table is in `RecyclePolicy::CREDENTIAL_TABLES`, such as `apiTokens`. An identity link is one too: its table is in `RecyclePolicy::IDENTITY_LINKS`.

A `satellite` child stays a type, such as `LDAPGroups` under `LDAPServers`. You can delete it on its own, and its parent's copy keeps it too. A named object with one `junction` key stays a type too, such as `subnetgroup`. A plugin type gets its class name as its label. A restore needs `<node>.create`. A copy that holds a row of a `junction` table into `roles` or `userGroups` needs `*` instead (Tom 2026-12-22). An example is an LDAP group's role mapping. Such a row gives a role or a user group to the people the plugin signs in. `RecyclePolicy::restorePermission()` reads the copy and the declarations, so core names no plugin. The list turns Restore off for each such entry.

`FOGController::destroy()` by id deletes a plugin type through `Route::deletemass()`, as it does for the core types. Leave the cleanup of the plugin's own rows to the `DELETEMASS_API` listener. A `destroy()` override that deletes rows before `parent::destroy()` deletes them before Recently Deleted copies them. An older core has no `FOGController::destroysThroughDeleteMass()`. A plugin that also runs on an older core calls `destroysThroughDeleteMass('<class>')` when it exists. It keeps its own cleanup when the method is missing or returns false.

## Declared rows

Use the enabled foreign keys in `commons/schema-constraints.php`. A plugin uses its identifier as the string `group`. When an object is deleted, the engine copies these rows into the snapshot:

- the rows of the final cascade map, after the `DELETEMASS_API` listeners have changed it;
- the rows of every installed `CASCADE` key declared as `junction` or `satellite`, recursively, from core and plugins.

The engine locks each row while it copies it, and keeps each row once by table and primary key. It counts the rows of `work` keys and of the runtime classes in `omitted` and does not restore them. It never copies a credential table, and it strips credential columns. When the installed keys or a table cannot be read, the delete is refused and nothing is deleted.

A row of the cascade map needs an owner: a filter term whose values are the deleted ids. A plugin row also needs a declared key to the deleted object, or a resolver in `RecyclePolicy::OWNERS` that names it. With a resolver, the row is kept only when its type column names the deleted type. A row without them is counted in `unrestorable` and reported on restore. In a bulk delete, a row that no one deleted object owns is counted on each of them. A plugin that must keep such a row uses the side-effect events below. Core resolves the polymorphic `bundleItems.biItemID` by `biType`, `ldapUserGrant.lugTargetID` by `lugTargetType`, and `oidcUserGrant.ougTargetID` by `ougTargetType` (`RecyclePolicy::OWNERS`). A row of any other table with a `poly` declaration names a target that a restore cannot check, so it is counted in `unrestorable` too (`RecyclePolicy::unresolvedPoly()`). An example is `syncStates`.

Use `SET NULL` for a surviving reference. The engine records the surviving rows that such a key clears. A restore points a row back only when the row is still clear and the caller can see it, and reports the others. Use `RESTRICT` for a deletion guard. Neither declares a dependent row for recreation.

## Restore

The engine checks the saved copy against the installed declarations again before it writes. A table, key or link that a declaration does not allow refuses the restore. The object comes back with its original id. Each unique key must be free: a live holder that the caller can see is named. A missing `SET NULL` parent of the object is cleared and reported. A missing `RESTRICT` parent refuses the restore. A dependent row needs a restored owner and live parents that the caller can see. Otherwise the engine skips the row and reports the reason. A plugin table that is gone refuses the restore. The exception is a table in `RecyclePolicy::PLUGIN_RECORDS` (`ldapUserGrant` and `oidcUserGrant`): the engine skips its rows and the notes count them, because an uninstall drops the records of live users too. A row of these tables comes back with a new id. When a live row already records the same, the engine adds no second row. The declaration alone cannot establish that a scoped caller may reattach a separate owner. A duplicate key refuses the whole restore.

The scope check reads the object's saved site membership from the snapshot. It never tests a live row that reuses the id.

A type whose plugin was removed stays in the bin. Only a holder of `*` sees it or purges it. A restore is refused, and the message names the plugin.

Each delete, restore and purge writes a `<type>.deleted`, `<type>.restored` or `<type>.purged` audit row and a History row. A restore of a type that has webhooks sends `<type>.created` with `restored: true`.

## Side-effect events

Register both events on the existing HookManager when a `DELETEMASS_API` handler has related state outside the declared keys.

- `RECYCLEBIN_CAPTURE` runs before destructive work on the locked root. It receives the route `type`, original `id`, and `extra` by reference. Set `extra[$pluginName]` to JSON-compatible data owned by that plugin. Throw to refuse the operation.
- `RECYCLEBIN_RESTORE` receives the same `type` and `id`, the archived `extra` data, and `handled` by reference. It runs after declared rows are restored and before the archive is removed. Apply the plugin's current scope checks, restore the saved state using the same transaction connection, and append the plugin name to `handled`. Throw on refusal. Do nothing outside that transaction: when the restore loses a deadlock, it rolls back and runs once more, and the hook with it. An archive with an unhandled entry stays in the bin.

A listener joins the current database transaction. Use transactional writes on that connection and throw on error. Keep external effects such as filesystem and network operations out of these events. Payloads are stored server-side. Keep credentials and executable work out of ordinary plugin payloads.

## Trust-bearing types

Unit 5b turns on users, user groups, roles, sites and storage nodes.

- Restoring a user, role, user group, site or storage node needs `*` (`RecyclePolicy::restoreNeedsAll()`).
- A restored user is turned off, with no password and no API token (`RecyclePolicy::RESTORE_AS`). An administrator sets a new password and turns the account on.
- A restored image or snapin is not shared with other FOG servers (`RecyclePolicy::RESTORE_AS`). When the deleted one was shared, the restore note says so.
- A snapshot never keeps a row of `RecyclePolicy::CREDENTIAL_TABLES`: API tokens, OAuth clients, remember-me logins, boot PINs, webhook endpoints, and image and snapin transfer grants. The restore notes count them, except the transfer grants: a grant lives one hour at most, and the other server asks for a new one.
- A copy of a user, and of an OIDC provider or an LDAP server, keeps the identity links (`RecyclePolicy::IDENTITY_LINKS`: `oidcIdentity` and `ldapIdentity`), and a restore writes them back. The restore leaves a link out, and the notes say so, when:
  - the provider or its table is gone;
  - the provider with that id has another issuer or client ID now, or the LDAP server has another address;
  - the account is gone, or the account with that ID has another name, sign-in source or creation date now;
  - the account has a link to that provider or server now;
  - the identity is linked to another account now.
- When the user and the provider are both deleted, a link waits in the entry that is still there. It comes back with the second restore, in either order.
- A copy that holds identity links needs full access to restore.
- A copy keeps no links, and the notes count them, when the provider has more than `RecyclePolicy::MAX_KEPT_LINKS` accounts, or when the copy would be larger than `RecyclePolicy::MAX_LINK_COPY_BYTES` or the server's `max_allowed_packet`. The two limits keep the request inside the PHP memory limit of 128 MB. A link with bytes that are not UTF-8 text is not kept either. The delete works. A copy from before this rule holds no link.
- A storage node comes back as it was: its sealed password and key are the same ciphertext, and its approved node key comes back. A node whose storage group has another master now comes back as a normal node (`RecyclePolicy::YIELDS`). A site whose catch-all flag another site holds now comes back without it.

Unit 6 turns on the plugin root types. A plugin's sealed secrets restore as they were (D4). The snapshot strips only the core columns in `RecyclePolicy::CREDENTIAL_COLUMNS`. So a sealed column of a plugin table comes back as the same ciphertext. The core manifest holds no keys of a plugin table. So a live row can hold the same plugin unique key. Then the server refuses the restore with a duplicate key error. The message does not name the live row.
