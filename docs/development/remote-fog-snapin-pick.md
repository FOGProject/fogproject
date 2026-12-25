# Pick a Snapin from a Remote FOG server

The local Pick consumes the catalog and verified content grant from ADR 0055.
The operator chooses a shared Snapin from a confirmed pairing and supplies the
local name, file name, storage group and execution settings. Source arguments
stay on the source. When the source has arguments, the Pick asks for local
values or explicit confirmation that none are needed.

The local operator needs `remoteserver.edit`, `snapin.create` and access to
the chosen storage group. A one-time FOGSyncReplicator job runs on its local
master. The worker checks the operator's current permissions immediately before
publication. It stages the HTTPS download beside the snapin directory when
both are on the same filesystem. A separately mounted snapin directory uses
a private `0700` staging directory inside the mount. File listings, content
delivery and replication exclude the staging directory. The worker verifies
the size and SHA-512, sets the owner and group to those of the snapin directory,
and publishes the file without replacing an existing path.

A link records the pairing, source Snapin ID, source name, verified hash and
local Snapin ID. An unchanged repeat shows the existing link. A source change
or destination conflict needs operator review. Removing the pairing removes
the link, leaving the local Snapin available for separate administration.

The imported Snapin starts disabled and unshared. Local replication defaults
to on, as on Create Snapin, and can copy the file to storage nodes in the
chosen group while the Snapin is disabled. Assignments, recurring pulls,
execution and replacing a previous import are outside this workflow.

The job status records a failure or interruption. The next worker pass
cleans up a staging file from a stopped worker. Worker failure logs include
the exception class without logging argument values, credentials or request
data.

See [ADR 0055](../adr/0055-an-independent-server-pulls-images-with-a-scoped-token.md)
and the [maintainer decision](https://github.com/FOGProject/fogproject/issues/3089#issuecomment-8076112516).
