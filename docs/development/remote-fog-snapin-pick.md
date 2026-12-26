# Pick a Snapin from a Remote FOG server

The local Pick consumes the catalog and verified content grant from ADR 0055.
The operator chooses a shared Snapin from a confirmed pairing and supplies the
local name, file name, storage group and execution settings. Source arguments
stay on the source. When the source has arguments, the Pick asks for local
values or explicit confirmation that none are needed.

The local operator needs `remoteserver.edit`, `snapin.create` and access to
the chosen storage group. A one-time FOGSyncReplicator job runs on its local
master. The worker checks the operator's current permissions immediately before
publication, and that the pairing is still on.

The worker runs as root, and the storage account owns the snapin directory.
So root writes nothing there. The child of the image pull
(`FOGSyncReplicator/imagepull.php`) does it as the storage account, through
`setpriv`. It stages the HTTPS download in `.fog-snapin-pick`, a private `0700`
directory inside the snapin directory. The storage account cannot write to the
parent of the default snapin directory, and a link needs one filesystem. File
listings, content delivery and replication exclude the staging directory, and
the installer leaves it alone. It goes when it is empty after a job.

The child refuses a file that does not fit in the free space. It verifies the
size and SHA-512, and links the file at its final name without replacing an
existing path. Then it compares that name with the file it verified. When they
differ, the pick fails. The child removes the name only when it is the staged
file: a file that another upload put there stays. The file belongs to the
storage account.

A file name that a Snapin in Recently Deleted needs is refused, also when its
file is gone from the master (#3910). The request names that Snapin to an
operator who may see it. The message of a job never names it, because other
operators can read that message.

A link records the pairing, source Snapin ID, source name, verified hash and
local Snapin ID. The list names the local Snapin of a pick, to an operator with
`snapin.view` only, and offers no second pick. When the name or the file changed
on the remote server, the list says so: delete the local Snapin to pick it
again. A destination conflict needs operator review. Removing the pairing removes
the link, leaving the local Snapin available for separate administration.

The imported Snapin starts disabled and unshared. Local replication defaults
to on, as on Create Snapin, and can copy the file to storage nodes in the
chosen group while the Snapin is disabled. Assignments, recurring pulls,
execution and replacing a previous import are outside this workflow.

The job status records a failure or interruption. The next worker pass
cleans up a staging file from a stopped worker, also when the pairing was
deleted in between. Worker failure logs include
the exception class without logging argument values, credentials or request
data.

See [ADR 0055](../adr/0055-an-independent-server-pulls-images-with-a-scoped-token.md)
and the [maintainer decision](https://github.com/FOGProject/fogproject/issues/3089#issuecomment-8076112516).
