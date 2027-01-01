# Remote FOG printer catalog

A source lists its printers for an independent FOG server. An administrator there links each source printer to a local printer by hand. Nothing is assigned to a host, and no print job or file moves between the servers. ADR 0055 has the design, in the part "Amended 2026-12-29".

## The permission

The scope of the API token must hold `printercatalog.export` by name. A token whose scope is `*`, and an old token with no scope, do not include it, so no existing token gains anything. The owner of the token must hold `printercatalog.export` and `printer.view`.

The pairing token also needs `imagetransfer.pull` in its scope, because **Save token and test** tests the image list. Do not add the permission to the role **Remote Image Replication**: the replication token card makes a token only when that role holds exactly its own three permissions.

Core printers have no site membership. The `API_SCOPE_*` hooks of a plugin can limit the printers that the owner sees, and the list follows them.

## The request

`GET /api/v1/printercatalog`, over HTTPS, with the token as a Bearer token. The route is on `/api/v1` only, and `FOG_API_ALLOW_HTTP` does not open it.

| Query | Meaning |
|---|---|
| `limit` | The number of printers on one page, from 1 to 100. |
| `after` | The `next` cursor of the page before. |
| `printer` | One source printer ID. Not together with `after`. |

The answer has the ID of the source server, `data` and `next`. A row has the ID, the name, the type, and whether a driver file and a settings file are set. The address, the port, the URI, the model, the description and both paths are never sent.

| Answer | When |
|---|---|
| 400 | A bad number, or `printer` with `after`. |
| 401 `auth.bearer_required` | No Bearer token. |
| 403 `auth.tls_required` | The request came over HTTP. |
| 403 `auth.forbidden` | The scope does not name the permission, or the owner does not hold both permissions. |
| 404 | The unversioned prefix. |
| 503 `server.unavailable` | The source has no server ID yet. |

`RouteAuth::peerToken()` holds the checks that this route and the snapin routes share.

A row whose type is not in `Printer::TYPES` is left out at the source. A receiver that gets a type it does not know lists the printer, and refuses to map it or to create a printer from it.

## The link

`remotePrinters` holds one row for the pairing, the server ID of the source and the source printer ID, with the local printer ID. A name never makes a link. Two source printers can link to one local printer.

| Page request | Needs |
|---|---|
| `getRemotePrinters` | `remoteserver.edit` and `printer.view` |
| `mapRemotePrinter` | The same, and `printer.create` with `create=1` |
| `unlinkRemotePrinter` | The same as the list |

A map posts what the list showed: the server ID, the name, the type and the linked local printer. The page reads the printer from the source again, and a difference answers 409. An unlink does not ask the source, so it works while the source is away. It never changes the local printer.

The write runs under the lock of the pairing (`RemoteApplySchedule::withPeer()`), in one transaction. Inside it, `RemotePrinterCatalog` checks again the pairing, the permissions, the current link and both local printers. The linked printer is checked first: a user who may not see it gets the 404 of a missing printer for each `expected` value. A printer that this map creates is not checked, because a plugin that lists the allowed printers does not know it yet. A storage node refuses all three requests.

`getRemotePrinters` adds a row with `gone: true` for each link whose source printer the source does not list any more, when the user may see the local printer. The source printer can be deleted, or hidden from the owner of the token. A page marks only the IDs that it covers. The last page also adds the links to an earlier server ID of the source. A failed request gives no rows. Such a row can only be unlinked.

A link goes away in four ways: an unlink, a new address of the pairing, a deleted pairing, and a deleted local printer. A local printer that is restored from Recently Deleted comes back with no link.

## Create a local printer

The dialog uses the form of the printer page (`?node=printer&sub=addModal`), so the labels, the fields of each type and the fields of a plugin are the same. It posts the field names of that form to `mapRemotePrinter`. The page runs the hooks `PRINTER_ADD_POST` and `PRINTER_ADD_SUCCESS`, as the printer page does.

## The audit

Each change writes a row in the same transaction, `remote.printer.map` or `remote.printer.unlink`: the source server, the source printer ID, and the local printer ID before and after. A new address writes one row with the number of links. When the row is not stored, the change is not made. The link rows hold no path. A printer that the dialog creates has its own row, with its driver path and its settings path, as on the printer page. The row of the request names the source server, also when the request is refused. A map to the printer that is already linked changes nothing and writes no row.
