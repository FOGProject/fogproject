# Remote FOG snapin catalog and transfer

A source operator opens the snapin's General tab and enables **Allow remote snapin pull**. The box starts clear. The source administrator grants the peer API token the explicit snapintransfer.pull scope and adds that permission to its owner. The stock pairing role and existing tokens keep their original permissions. A separate snapin.view grant is unnecessary. The existing Snapin and storage-node object-scope checks apply throughout. Core snapins and storage nodes are shared resources without site membership. On installations with scope hooks, those hooks can restrict them for site-limited users.

A receiver uses the confirmed source over HTTPS.

1. GET /api/v1/snapintransfer returns data and a next cursor. Pass next as after, and choose a limit between 1 and 100. Rows contain the source ID, name, byte count, stored SHA-512 and an argument-presence flag.
2. POST /api/v1/snapintransfer/{id} returns the same description, a pinned HTTPS content URL, a short-lived peer grant and its expiry. Use the grant as the Bearer token for the returned URL.
3. Before accepting a completed file, compare its full length and SHA-512 with the grant. Incomplete downloads may be retried with a valid grant. A newer hash, removed permission, expired token or withdrawn share requires the receiver to request a new grant when the source again permits it.

The serving node validates the current grant and hashes a private temporary copy before sending it. This adds temporary disk use proportional to the file size. The native agent path and peer path use different credentials. A storage node asks the main server to verify the peer grant on the existing authenticated node channel.

The receiver workflow for storing a local snapin and entering its arguments is a later phase.
