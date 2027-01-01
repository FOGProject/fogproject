# Remote FOG snapin catalog and transfer

A source operator opens the snapin's General tab and enables **Allow remote snapin pull**. The box starts clear, and only a user with `snapin.edit` can change it. A create through the API cannot share a snapin: `allowRemotePull` that is on answers 400, and the snapin is shared in an edit. A CSV or JSON import of a shared snapin works, but the new snapin is not shared, and the import warns about that row. A restore from Recently Deleted brings a shared snapin back not shared, and the restore note says so. A shared image is restored in the same way. An import of an image keeps its **Allow remote pull** value.

## The permission

The routes need the permission `snapintransfer.pull`, and it is enough on its own. A separate `snapin.view` grant is unnecessary. The scope of the API token must hold it by name. A token whose scope is `*`, and an old token with no scope, do not include it, so no existing token gains anything.

Make a separate role with only `snapintransfer.pull`, give it to an API-only user, and make a separate API token with that one scope. Do not add the permission to the role **Remote Image Replication**. The pairing card makes a token only when that role holds exactly its own three permissions. With a fourth one the card answers 409, and it makes no token until the permission is removed.

The Snapin and storage node object scope checks apply to each request. Core snapins and storage nodes are shared resources without site membership. On installations with scope hooks, those hooks can restrict them for site-limited users.

## The requests

A receiver uses the confirmed source over HTTPS, with the token as a Bearer token. `FOG_API_ALLOW_HTTP` does not open these routes.

1. `GET /api/v1/snapintransfer` returns `data` and a `next` cursor. Pass `next` as `after`, and choose a `limit` from 1 to 100. Both must be positive whole numbers. Rows contain the source ID, name, byte count, stored SHA-512, an argument-presence flag, and `transferable`. `transferable` is false when no node can serve the file over HTTPS now.
2. `POST /api/v1/snapintransfer/{id}` returns the same description without `transferable`, a pinned HTTPS content URL, a peer grant and its expiry. The grant lives for 300 seconds. When no node can serve the file, the answer is 409 `snapintransfer.no_serving_node`.
3. `GET` the content URL with the grant as the Bearer token. Before accepting a completed file, compare its full length and SHA-512 with the grant.

| Answer of the content URL | What the receiver does |
|---|---|
| 200 | Check the length and the SHA-512. Delete a file that does not match, and start again. |
| 401 | The grant expired, or the share, the permission, the token, the recorded hash or the node changed. Ask for a new grant. |
| 409 | The file on the node does not have the recorded SHA-512. Try again after the source hashed the file again. |
| 429 | Another download uses this grant, or the API token already runs two downloads. Wait for the seconds in `Retry-After`. |

## How the node sends the file

The node opens the file once, hashes that open file, and sends the same open file. It makes no copy. It refuses the file when its inode, size or times changed during the hash. A write into the file after the hash is found only by the receiver's own SHA-512 check.

The locks are in the database of the main server, so the limits hold across nodes. A grant runs one download at a time. An API token runs two.

The content URL is the node's own HTTPS address. A proxy that ends the TLS in front of `service/content.php` is not supported: the node must see the TLS itself.

A storage node asks the main server to verify the peer grant on the existing authenticated node channel. The native agent path and the peer path use different credentials.

## The size limit

The node reads the whole file for the hash before it sends the first byte. The web server waits 600 seconds for that byte (nginx `fastcgi_read_timeout`, Apache `Timeout` and `ProxyTimeout`). So the largest file is what the node can read and hash in 600 seconds:

| The node reads and hashes | Largest file |
|---|---|
| 20 MB/s | about 12 GB |
| 100 MB/s | about 60 GB |
| 300 MB/s | about 180 GB |

After the first byte, the 600 seconds count for each wait and not for the whole download. The receiver's own timeout for the first byte must be as long.

There is no resume. A download that stops starts again at the first byte, and the node hashes the file again. Use the same grant while it is valid. Ask for a new one after that. A grant is checked at the start of a download, so a download that runs longer than the grant is not stopped.

## Not here yet

The receiver workflow for storing a local snapin and entering its arguments is a later phase.
