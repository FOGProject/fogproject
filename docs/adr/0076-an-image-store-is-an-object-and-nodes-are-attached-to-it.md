# An image store is an object, and storage nodes are attached to it

## Status

accepted, 2027-01-01 (#4248), for 1.10. All steps are built. It builds on ADR 0071 (the ID of a store), ADR 0060
(the newest copy is the source) and the storage pools of #3128. Images between independent
FOG servers are #4485, not this record.

## Context

FOG knows an image store only as a folder of a storage node. Two nodes on one NAS are two
stores for FOG. So a job that belongs to the files (a delete, a copy, a check) is planned for
each node, and each rule must first prove that two folders are different. Since ADR 0071, FOG
reads an ID in each folder and keeps it in `imageStorePlaces`. That says which folders are
possibly one store. Nothing in FOG is the store itself.

## Decision

### The model

| Thing | What it is | Where |
|---|---|---|
| Image store | One set of image files: a name and the ID of ADR 0071 | `imageStores`, new |
| Attachment | One folder of one node that leads to a store | a row of `imageStorePlaces`, with the new column `ispAttachedStoreID` |
| Storage pool | The setting of a node: this path, on or off, the default | `storageNodePaths`, as today |
| Storage group | Who gets an image: membership, placement and access | as today |

- **The attachment is on `imageStorePlaces`, not on the pool.** A node that was made in the web
  UI can have no pool record, and a NAS is often such a node. `imageStorePlaces` has a row for
  every image folder that FOG could read, with a pool record or without one.
- **A store does not hold pools, and a pool does not become a store.** A pool stays the setting
  of one node. Its folder leads to a store.
- **FOG attaches a folder by itself only with proof.** The first folder with an ID makes the
  store. Another folder with the same ID joins it only when a file that FOG makes through one
  folder is seen through the other. An equal ID is not enough: a copied disk has it too.
- **The proof is true at the moment of the attachment.** A disk can change later behind the same
  path, with a copy of the ID file. So before FOG skips a copy or a job because of an attachment,
  it proves it again with a live file. Without that proof it does what 1.9 does.
- **For a copy, the live file is in the folder of the image, not at the top of the store.** On one of
  the nodes, the folder of one image can be a link, or a mount of its own. Then the two stores are
  one and the two images are not. A link or a mount deeper inside that folder is not seen: FOG makes
  no such folders. Each image needs its own proof, and FOG keeps no answer.
- **A node that pulls asks its master for the live file.** The node makes the file, and asks with
  `op=probe` of `service/content.php`. The request is signed with the key of the node, as the pull is.
  The old shared secret never counts there, and the question finds no file but a probe file.
- **Without a clear answer from the master, a pull changes nothing in the folder of the image.** A
  pull deletes files, and a folder that FOG did not attach yet can be a shared one too. So the node
  asks for each folder, attached or not, before it changes files. With nothing to change, it does not
  ask. Only for two folders that are attached to one store it also asks first, before it makes its list.
  "Seen" ends the pull. "Not seen" lets it go on. With no usable answer, or when the pool of the master
  cannot be used, the pull fails with a reason and the next pass asks again. A master says "not seen"
  only from a folder that it can read. When the master refuses the question, or the node cannot write
  the live file, the pull goes on only if the two folders are attached to two different stores.
- **A pull removes no link before that answer.** A file behind a link is fetched into the temporary
  folder. Such a file is needed also when it is right, so the node asks once before it fetches too.
  A link above the image folder is a name in the folder that holds it. So the node makes the
  live file there and asks a second time, and the master looks in each folder from the pool down to the
  image. When the master uses the link too, the pull fails with that reason.
- **The temporary folder of a pull has the ID of the node in its name** (`.fog-pull/<image>.<node>`).
  Two machines can have staged files of one image on one NAS. A node removes only its own, and
  those of a node that has no record any more. It removes one with no node ID only when its folder is
  the only one that is attached to its store.
- **The answer of the master does not cover these cases:** the folder is also used by the master of
  another group or by another FOG server; a link or a mount is deeper in the folder of the image; the
  master has an empty local folder below a lost mount, and that folder has the folder of the image too.
- **With the proof, a node that pulls takes over the verified mark of its master.** They are the same
  files, so the mark keeps the time at which the master read them. A node on which a check found
  problems keeps them. The limit above applies to the mark too: a link or a mount deeper inside the
  folder is not seen. Image Verify on the node finds such a copy later.
- **A folder without an attachment follows the rules of 1.9.** This is the whole upgrade. An
  admin does nothing, and a folder that FOG cannot prove today is treated as today. The one exception
  is the pull over HTTPS: it needs the answer of the master, as above.
- **An attachment that is there can only add a reason to keep files.** ADR 0071 stays as it is.
  No delete is allowed because of a store record. The one exception is a pull when the master cannot
  answer: two different stores on record are enough then, as above.
- **A storage group still has its own stores.** FOG keeps refusing a change that puts one store in
  two groups (`StoreClash`). An older setup can have such a pair, and a check without an answer
  refuses nothing. So step 3 and step 4 must be right for a store in two groups too.

### Limits

- **Max Clients and the replication bandwidth stay on the node.** They protect the network card
  and the processor of a machine, and each node has its own.
- **A store has one minimum of free space.** It is a fact about the disk. The value stays on the
  storage pools, so nothing that reads it changes: FOG gives each pool of the store the same one.
  The largest one wins when a folder is attached, and in the first pass after an update. A folder
  with no pool record keeps no minimum, as in 1.9.
- **A user changes that minimum only when they can see every node of the store.** It needs
  `storagenode.edit`, and the value goes to each node. The refusal says that the store is used by
  nodes that the user cannot see, and names none.
- **A limit for the whole store is not built.** It can come later as an optional field.

### The master node

The master stays. v1 and v2 show it, plugins read it, and it is the sender between groups. What
changes is its reason:

- Between two stores, one node sends. In the source group this is the master. A node that pulls
  over HTTPS still copies for itself, and step 3 covers that path too.
- Two nodes that are attached to one store do not copy to each other while a live file proves it.
- A job on the files of a store runs once. How, for each job:
  - **Delete.** The queue has a target for each node. The first node that answers deletes the files,
    and the others find nothing to do. The target of a node that is off stays, as in 1.9. A node that
    **hangs** is not off (ADR 0071), so FOG waits for it. Each target asks again who uses the files,
    so a late one deletes nothing that is new.
  - **Size.** The master is measured. When it does not answer, FOG measures each image through
    the enabled node of the group with the lowest ID that has it on the same store and answers. This needs no
    live file: nothing is skipped or deleted, and a folder that cannot be read keeps the last size.
  - **Check.** The master reads the files. Another node takes its Verified result and its read time,
    after a live file proves the folder of the image. The proof counts for the version and the folder
    from before the question only. Without the proof, the node reads the files itself. So does a node
    on which a check found problems, and one for which a person asks for a check.
  - **Chunk index.** It is in the store. A node whose folder is proven in this pass leaves the index,
    and the sweep of that root, to the master.
- **A node waits for a check that the master still has to do:** 6 hours after a capture or a repair,
  and 24 hours for the schedule, which reads every image. Then it reads the files itself.
- **The result of a master counts only while its service checks.** Each pass writes the time of its
  check of each image. When that is older than a day and one pass, the node reads the files itself.
  This also ends a wait that a daily schedule would renew for ever.
- **Only the master is asked.** Two nodes that share a store which their master does not use both
  read the files, as in 1.9.
- **A node that pulls nothing may ask for the live file too** (`op=probe`), for an image that it has
  on the store of the master by the records. It signs with its own key. It gets no manifest, file or
  index. The master must serve over HTTPS, else the node reads the files itself.

### What still works when a part is down

| Down | Deploy | Capture | Copy and delete |
|---|---|---|---|
| One of several nodes of a store | Unicast: yes, from another node of the store. Multicast: not when that node is the master, as today | Yes, if another node of the store may take it | Yes, through another node. The job of the node that is off stays in the queue, as today |
| The only node of a store | Yes, if the group has the image in another store | As today: only to the site master of the host, if it has one. Else it waits or fails | Waits |
| A store | Yes, if the group has the image in another store | To another store only if the image is placed there | Waits. Nothing is deleted |
| The link between two sites | Yes, from the stores of the site | Yes, to the store of the site (ADR 0060) | Waits, then goes on |
| The main server | No new task, as today. #4485 is for sites that need this | As for a deploy | Nodes finish what runs |

The store adds no service and no lock that a task needs. When the store tables cannot be read, a
deploy and a capture do what 1.9 does, and a delete keeps the files.

### The API

- v1 and v2 keep every field of the storage node and of its pools.
- Stores are a new, separate resource. Reading needs `storagenode.view` and changing needs
  `storagenode.edit`. There is no new permission. A user sees only the attachments of the nodes
  that they can see.
- The routes are `GET /imagestore`, `GET /imagestore/{id}` and `PATCH /imagestore/{id}`. A user
  cannot create or delete a store: FOG finds them.

### A network for replication

- **A node has one optional replication address,** its own address on that network. It is empty by
  default, and then the operating system chooses, as today. The address is on the node and not on a
  pair of stores: an address belongs to a machine, and so this needs no store record.
- The first version covers the pull over HTTPS in a storage group only. The pull uses the network
  when both nodes have an address of the same family: it connects to the address of the master, from
  the address of the node that pulls.
- A fallback to the normal network is a setting of the node that pulls, off by default. It covers only
  a connection that fails. A refused sign-in, a wrong certificate or a failed check never falls back.
  When FOG cannot read these settings from the database, the pull fails and uses no network.
  The same setting decides when the master has no replication address, or one of the other IP family:
  with the fallback off, the pull stops and says why.
- **The master must accept the second address of a node.** In 1.9 it refuses a pull that does not come
  from the registered address (ADR 0046). The address in the record of that same node counts too, only
  for a pull that the node signed with its own key. The old shared secret never counts there. The
  maintainer approved this change of a trust check on 2027-01-01.

## Steps

Each step ships alone, and leaves a server that works.

| Step | What changes for a user | Needs |
|---|---|---|
| 1. The store records and the proven attachments | Nothing | this record |
| 2. The Image Stores page: names, and which nodes reach a store. The API resource | A new page | 1 |
| 3. Copies skip a node that is attached to the store of the source. Done: the send from the main server and from a storage node, and the pull over HTTPS | Less work on a shared NAS | 1 |
| 4. Deletes, sizes, checks and chunk indexes run once for each store, also when one of its nodes is off. Done: see "The master node" | Less work, and the files of a store are handled while one of its nodes is off | 1 |
| 5. One minimum of free space for each store. A storage pool that is added on the folder of a store is attached at once, with the same proof | One setting for each disk | 2 |
| 6. The network for replication | One optional address for each node, and the fallback | none of them |

A storage node reads `imageStorePlaces` through a view without the store IDs (ADR 0063): it compares
the attachments only. It cannot read `imageStores`.

## Rejected

- **A column on `storageNodePaths`.** It misses each node without a pool record. To make those
  records for every node in the upgrade changes which rules of #3128 apply to it.
- **A pool that becomes the store.** Two nodes can have different paths, a different default and
  a different on or off for one store.
- **Attach by the ID alone.** A disk that was copied with its ID file would join the store of
  the original. Later steps would then skip a copy that is needed.
- **A store record in the schema step.** The step cannot reach the nodes, so it has no proof.
- **No master.** Too many readers depend on it, and groups still need one sender.

## Consequences

- After an update, stores appear when FOGFileDeleter has read the folders. A node that is off
  gets its attachment when it is back.
- A store that loses its last folder is removed, and its name goes with it. A node that is off
  keeps its folder on record, so it keeps the store and the name.
- There are two records of a folder: the setting (pool) and what FOG proved (attachment). Only
  the second one may say that two folders are one store.
