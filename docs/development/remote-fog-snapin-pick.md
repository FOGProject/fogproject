# Pick a Snapin from a Remote FOG server

The local Pick consumes the catalog and verified content grant from ADR 0055.
The operator chooses a shared Snapin from a confirmed pairing and supplies the
local name, file name, storage group and execution settings. Source arguments
stay on the source. When the source has arguments, the Pick asks for local
values or explicit confirmation that none are needed.

The local operator needs `remoteserver.edit`, `snapin.create` and access to
the chosen storage group. A one-time FOGSyncReplicator job runs on its local
master. The worker checks the operator's current permissions immediately before
publication. It stages the HTTPS download outside the served directory and
verifies its size and SHA-512 before publishing without replacing a file.

A link records the pairing, source Snapin ID, source name, verified hash and
local Snapin ID. An unchanged repeat shows the existing link. A source change
or destination conflict needs operator review. Removing the pairing removes
the link, leaving the local Snapin available for separate administration.

The imported Snapin starts disabled and unshared. Assignments, recurring
pulls, execution and replacing a previous import are outside this workflow.

See [ADR 0055](../adr/0055-an-independent-server-pulls-images-with-a-scoped-token.md)
and the [maintainer decision](https://github.com/FOGProject/fogproject/issues/3089#issuecomment-8076112516).
