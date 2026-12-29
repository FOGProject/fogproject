# Scheduled selective Remote FOG Apply

A receiver can schedule one host and group Apply per Remote FOG pairing after a successful manual Apply from that pairing. The schedule starts off and runs under the current FOG permissions and site scope of the user who enabled or last edited it.

## Configure a receiver

1. Pair the source in **Remote Servers** and complete a manual **Apply**.
2. Open **Scheduled Apply** on that pairing. Choose the destination site, the resources to apply, and an interval from 5 to 1440 minutes. The default is 15 minutes.
3. Leave source group IDs empty to use all records visible to the pairing token. Enter comma-separated source group IDs to narrow the selection. For example, with groups `17, 24` and both resources selected, the receiver applies those groups and their visible source hosts, including eligible MACs, inventory, and memberships. Applying only groups or only hosts leaves memberships alone.
4. Choose **Enable scheduled Apply** and save. The card shows the executing user, last attempt, last success, next due time, and permitted result counts.

The worker checks the user's current permissions and sites on each run and again before writing. FOG uses the directory memberships recorded at the user's most recent login. If the user loses access or the pairing or export requires review, a qualified operator can address the cause and save an enabled schedule. Pairing changes require a fresh successful manual Apply. Transient source failures retry with backoff.

## Operation

`FOGSyncReplicator` checks for due schedules on the main server during its normal cycle when the service is globally enabled. The service looks once a minute between its passes. While a pass is busy, for example with an image pull, a due run starts after that pass. A receiver starts at most one scheduled data worker at a time, and that worker runs every due schedule in turn. Manual Apply and the scheduled worker share a lock covering the complete export read and destination transaction for each pairing.

The shared Apply rules preserve local conflicts, ownership, and membership links. A filtered run does not infer that objects outside its selection disappeared from the export. An unchanged run updates status without a data-change audit entry. The audit log attributes changes to the schedule trigger, local operator, and Remote FOG source.

## Pauses and retries

| What failed | What happens |
|---|---|
| The user is disabled, deleted or lost a permission or the site | Paused at once |
| The pairing or the source server ID changed | Paused at once |
| The source refused the request (HTTP 400, 401, 403, 404 or 409), or its token cannot be read | Paused at once |
| A selected group is no longer in the export | Paused at once |
| The source, its name server or the database did not answer | Retried without end, at most one hour apart |
| Any other failure, such as an export that changed during the read | Retried, and paused after 7 failures in a row |

A pause writes one audit row, `remote.schedule.pause`, with the reason. A run that changes data writes one `remote.schedule.apply` row, and the changed fields of each record attach to it. The message of each failed run is in `fogsyncreplicator.log`.

## Host deployment settings

Select **Apply host deployment settings** for a manual run or in a schedule that includes hosts. It is off by default. A source must advertise `hostSettings` support. The source can change what these computers boot.

Apply takes these settings of each host that the source owns: `kernel`, `kernelArgs`, `kernelDevice` (primary disk), `init`, `biosExit`, `efiExit`, `adDomain`, and `adOu`. It never takes the Active Directory join switch, user, or password, or the product key. The source does not send them, and the receiver does not read them.

Each field is compared on its own:

| Case | Result |
|---|---|
| The local value is the value that Apply last set | The source value applies |
| Apply never set the field, and the local value is empty | The source value applies |
| The local value equals the source value | Apply takes it over, and a later source value applies |
| The local value was set or changed here | It stays, and the run reports a conflict that names the field |
| `kernelArgs` or `kernelDevice` has a word that is `&&`, `\|\|` or `;`, or that starts with `#` or ends in `\`. The characters that the boot menu removes (`&`, `\|`, `$`, `{`, `}`) do not hide such a word | It stays, with a conflict for that field only. iPXE would read a new command or a comment, or join the next line |
| The host joins an AD domain here, and `adDomain` would change, also to or from an empty value | It stays, with a reason. The join account of this server would go to another domain. Change the domain by hand. `adOu` still applies. Letter case does not count. With the join off here, the domain applies: check it before you turn the join on |
| A kernel or init name that is not in this server's kernel folder | It stays, with a reason. A folder that cannot be read refuses every name. An empty value is valid and means the default |
| A control character, a value too long for the column, an unknown exit type, or a missing field | It stays, with a conflict for that field only |

A pending host and a firmware maintenance host get no settings. A host with a task in the queue or in progress keeps its settings until that task ends. The current operator or schedule user needs permission to edit the host in its site. A conflict in one field does not stop the other fields, the name, or the MAC addresses.

## Host image assignments

Select **Apply host image assignments** for a manual run or in a schedule that includes hosts. A source must advertise image assignment support. Its Bearer token needs host visibility, including the host's site, and permission to pull the source image. When the source does not share the image of a host, Apply changes nothing for it. It counts these hosts, and does not list them or mark the run for review. Manual Apply shows the count in one line, and a schedule shows it with its other counts.

Apply looks up the source image ID in the existing **Pick** links of the confirmed pairing. The pair's current source generation must have an enabled, verified local copy. Pick and pull an image to resolve a missing link, or let a queued pull finish before the next Apply. A local assignment and an explicit clearing at the source are retained for review. A host in tasking keeps its current assignment until that task ends.

The current operator or schedule user needs permission to edit the host in its site and see the destination image. Older sources continue to synchronize their supported data. Older receivers use the standard host export. The current storage and tasking paths continue to choose the files and generation at deployment time.
