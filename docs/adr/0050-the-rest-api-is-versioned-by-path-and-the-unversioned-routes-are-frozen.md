# The REST API is versioned by path, and the unversioned routes are frozen

Amended 2026-12-29 (#4409): `/api/v2` refuses a request body of more than
8,388,608 bytes with 413 `request.too_large`. An upload of snapin files keeps the
limits of php.ini, and a form over `post_max_size` answers 413 in place of a 422
that said no file was sent. No other route changes. The fixture was captured again
with `--capture --approved=v2`. Approved by the maintainer on 2026-12-29.

Amended 2026-12-29 (#4216): a write of a task type needs `tasktype.*` beside the
`task` permission, on the unversioned routes, v1 and v2. Without it the answer is
403. This is a security fix: a caller who may start one task type could change
what that type does. The operations document a 403 already. Approved by the
maintainer on 2026-12-29, for v2 too.

Amended 2026-12-29 (#4323): both documents drop the 413 answer of
`POST /agent/v1/poll`. A report with too many entries no longer fails the poll,
so the route has no such answer, and a frozen document that kept it would be
false. The fixture was captured again with `--capture`. It also takes in the
keys that were added since the last capture; the 413 is the only key removed.

## Status

proposed, 2026-12-10. Implemented on `feat/api-versioning`. The decisions
marked **provisional** wait for review.

Amended 2026-12-12 (section 9): v1 also carries the data-layer corrections,
in 1.7.2. v1 is frozen from 1.7.2 on.

Amended 2026-12-14: v1 also types the values of names, ids, unisearch and
saved filters (scorecard row 13). See the amendment below.

Amended 2026-12-18 (#3043): the documented `default` of `serveHttps` on
`Storagenode` and `StoragenodeUpdate` changes from 0 to 1 in both documents.
The named step `gh3043-serve-https-default` moved the column default, so a
create that omits `serveHttps` now gets 1 on every route. The document states
what the route does; keeping 0 would make the frozen document false. No key,
type, status code or required field changed. Existing nodes keep their value.
The fixture was captured again with `--capture`.

Amended 2026-12-21 (#3216): the alias spellings of a route are deprecated,
and so is the unversioned prefix on every scheme. See the amendments below.

Amended 2026-12-22: `/api/v2` is a version of the PHP API. It ships in a 1.x
release, as a preview from 1.9. This replaces section 8 and the v2 parts of
section 6. See the next section.

Amended 2026-12-23 (#3089): v2 has a read-only export for Remote FOG peers.
See "The Remote FOG export" below.

Amended 2026-12-24, v2: `If-Match` compares strongly and each
body holds its `etag`; a POST that answers a secret takes an
`Idempotency-Key`; every text and enum field sorts, and the cursor is signed;
the document names the OAuth scopes. v1 and v2: every 401 has a
`WWW-Authenticate` header, and the rate limit counts a user or an OAuth
client, not a token. Each is described where the rule stands.

Amended 2026-12-24 (#3584): the hardware model rule changes in the
unversioned document and in the v1 document. The `source` list gains
`sysserial` and `caseasset`, so a rule can answer either on both prefixes.
The list is open: a client must accept a value it does not know.
`manufacturerID` can answer null, which means any manufacturer. A cursor sort
on `manufacturerID` is refused, because a cursor needs a column that is never
null. The named step `gh3584-rule-any-manufacturer` made the column nullable.
This follows the #3043 precedent: the document states what the route does,
and the old list would make the frozen document false. No documented key,
status code or required field changed. An existing rule keeps its values. The
frozen document test now fails when a captured schema gains `nullable`. The
fixture was captured again with `--capture`.

Amended 2026-12-25 (#3829): the hardware model rule gains `order` in every
document: the place of the rule in the one list of all rules. A client that
does not send it keeps working: a new rule goes to the end, and an edit keeps
the place. The meaning of `mode` changes: the first rule that matches wins, and
an exact match does not beat the other modes any more. The old sentence would
make the frozen document false. A cursor sort on `order` is refused, because
the column can be null.

Amended 2026-12-27: **v2 is frozen.** See the next section.

Amended 2026-12-27 (#4049): `dataState` of an image changes from boolean to
integer in the v1 document and answer. It has three values. This breaks the
rule of section 5 for v1, and the maintainer approved it on 2026-12-27: the
column is new in 1.9, so no release has sent the field.

Amended 2027-01-02 (#4440): `type` of a bundle item takes the new value
`certificate`, so its `maxLength` goes from 10 to 16 in every document (ADR 0073).
Every older value stays valid.

Amended 2026-12-27: v2 lists the kernels and initrds of the FOS releases and the
log files of a storage node. See "Three live lists".

Amended 2026-12-28 (#4164): `POST /api/v2/images` refuses input that v2 accepted.
The answer is a 422 on `storageGroupIds` when a plugin hides from the caller a
storage group of the image, or the master node of its primary group. The same
rule holds for the default group, when the body names none. This is a security
fix: a caller could place an image on a storage node that the caller may not see.
v1 and the unversioned route refuse it too. #4165 below gives their answers. The
operation documents a 422 already, so the document does not change. The answer
does not name the node. Approved by the maintainer on 2026-12-28.

Amended 2026-12-28 (#4165): v1 and v2 refuse more writes that they accepted. Each
one matters only when a plugin hides a record from the caller. It is a security
correction that only refuses more. Approved by the maintainer on 2026-12-28, for
v2 too, for exactly these writes:

- move, add or import an image or a snapin into a hidden storage group;
- remove one from a storage group when it would fall to a hidden default group;
- restore one to a hidden default group;
- delete a storage group when its images or snapins would fall to a hidden
  default group.

The rules:

- A write that puts an image or a snapin in a storage group, or makes a group its
  primary one, is refused when the caller cannot see that group or its master
  node. It covers a create, an edit, the associations, the v1 bulk update, the
  upload of a snapin, the restore of a copy, and an import. A create checks every
  group that it names.
- An item that loses its last group goes to the default group, so the rule covers
  that too. It covers the delete of an association. The delete of a storage group
  is refused with a 409 when it would move an item to a hidden default group. The
  item can be hidden too, so the text names no item and gives no count.
- A node that is disabled or deleted can make a hidden node the master of a group.
  That is failover and not a choice of the user, so nothing is refused. A hidden
  master node that is disabled refuses nothing either.
- An image or a snapin that comes back from Recently Deleted to the groups it had
  is not refused, also when a master node is hidden: that is no new place. It is
  refused when none of its groups came back and the default group is hidden.
- v1 answers a hidden group that the body names as a group that does not exist:
  a 422 on `storagegroups` or `storagegroupID`. The unversioned routes answer their
  400. When only the master node is hidden, or the body does not name the group,
  both answer a 404 with the code `storage_pool.not_found`. A named group is
  checked with the other lists of the body, before the write. So a second error
  in the request does not tell a hidden group from a missing one. A bulk update
  answers a hidden item as a missing one too.
- v2 answers a 422 on `storageGroupIds`, or on `sourceImageId` of an image restore.
- A v2 `PUT` can write twice, when another user changes the object at the same
  time. The second write does not refuse a storage group: a hidden group that the
  other user took away stays away. Another reference, such as the image of a host,
  is still checked there, and can answer a 404 as before.

Two more changes on v2 are not in the approval above. Approved by the maintainer
on 2026-12-28.

- An association cannot make a hidden group the primary one when the item is in
  that group already. The answer is a 422 on `primary`. v2 accepted this.
- A plugin can hide an object through `OBJECT_SCOPE_CHECK` alone. v2 refused such a
  host, group, user, user group, task or image in a field already, with a 404. Only
  the answer changes: it is the 422 of an ID that does not exist. v2 still accepts
  such an object of another class, for example a snapin of a host.

A write that does not change the groups still works. The user can still remove a
visible group. When it was the primary one, another group of the item takes its
place, also a hidden one. In the documents, only the text of some answers changes.

Amended 2026-12-28 (#4143): a stored `Idempotency-Key` answer goes only to a
caller with the same access. See the amendment below.

Amended 2026-12-28 (#4158): after a committed change, a repeat with the same
`Idempotency-Key` never runs the change again. See the next section.

## Amended 2026-12-28 — a key stays after a change (#4158)

A request can fail after its change was committed. The 5xx deleted the key, and
a repeat ran the change again. These rules hold for the unversioned routes, v1
and v2:

- **After a committed change the answer is stored, whatever its status.** That
  includes a 5xx, a 401, a 403 and a 404. The repeat gets it with
  `Idempotent-Replayed: true`. The client reads the object, then uses a new key.
- **A request that changed something and ended without an answer keeps its
  key.** The repeat gets the 409 `idempotency.in_progress` for 24 hours. Its
  text says that the first request still runs, or ended without an answer.
- **When nothing was committed, the key is deleted, as before.** The client can
  repeat the request with the same key.
- **The database layer records the change.** `PDODB::sawStatement()` sees each
  statement of a request that owns a key. A call in each handler was tried
  first. It needed about 35 calls, and some were wrong.
- **Rows that a refusal also writes do not count.**
  `PDODB::UNWATCHED_TABLES` lists their tables. The names of events that FOG
  records by itself do not count either. A request that creates such a name does.
  A statement whose table is not clear counts as a change. A stored 5xx is safer
  than a second run.
- **Work that a failure undid still counts.** Examples are the session of a
  failed multicast and a failed plugin install. The undo is more than one
  statement and can be incomplete. A rollback of the database is complete, and
  does not count.
- **A lost connection during a write counts as a change.** So does a COMMIT that
  fails. The server may have done the work.

Changes outside the database (a file, a TFTP copy, a message to a host) are not
recorded. No documented key or status code is removed.

## Amended 2026-12-28 — a stored answer needs the same access (#4143)

The key is read before the handler runs, so a check inside a handler did not
guard a replay. A caller who lost a permission still got the stored answer.
These rules hold for the unversioned routes, v1 and v2:

- **The request hash covers the access of the caller.** That is the scope list
  of the token, the permissions and the sites. After a change of one of them the key
  answers 422 `idempotency.key_reused`, and nothing runs. When the access is
  back, so is the answer. If the access cannot be read, the answer is a 503.
- **The object of the path is checked again.** If the caller may not see it now,
  the replay is the refusal of a new request.
- **Three v2 creates also check the new object.** They are a boot PIN, an image
  restore and a webhook. The replay is a 422 when the caller may not see the
  object, and also when it was deleted. If it cannot be read, the answer is a
  503.
- **A row whose hash has no access answers 422.** The release that adds this rule
  finds such rows for up to 24 hours. Their requests do not run again.
- **A 401, a 403 or a 404 of a request that changed nothing is not stored.** The
  caller can get the access later.

This is a security fix. No documented key or status code is removed.

## Amended 2026-12-27 — v2 is frozen

The maintainer approved the freeze on 2026-12-27. Both conditions of the freeze
rule are met: `tests/openapi-contract-v2.test.php` walks every operation of the
v2 document, so every group that `V2Routes` names, and the maintainer approves.
v2 is frozen from the commit that adds this section.

Every v2 answer sends `FOG-API-Stability: stable`. `x-fog-stability` in the v2
document and `apiVersions` in `system/status` say `stable` too. v1 stays
supported beside it.

### The change policy of a frozen v2

For v2 this replaces the table of section 5.

**Allowed without an approval:**

- a new route;
- a new optional request field or query parameter;
- a new response field. The document leaves the schemas of answers open for it;
- a new problem `code`, and a new optional header;
- a new enum value. Every enum of v2 is open, and `info.description` says so. A
  client, and each SDK, must accept a value it does not know;
- a looser validation rule;
- a server fix that makes v2 do what its document says;
- a 5xx that becomes the documented 4xx.

**Allowed as a document fix.** The document is wrong, and the server has always
sent something else. An example is a field documented as a string that the
server always sends as an integer. Correct the document to match the server,
generate the SDKs again, and put it in the release notes. The wire does not
change, so no client that reads the wire breaks.

**Needs the approval of the maintainer.** It is recorded here as an amendment
with the reason, and it gets a release note:

- a change on the wire to fix a bug: the type of a field, the meaning of a
  field, or a status code that a client may rely on. A status code that the
  operation did not document is one too. Prefer a new field, and
  deprecate the old one, when that fixes the bug;
- a security fix that must refuse input v2 accepted, or hide a value it
  answered. It cannot wait for a new version.

**Needs a v3:**

- removing a route or a field;
- renaming a field;
- a new required request field;
- a stricter validation rule on existing input, but not the security fix above.

### What holds the policy

- `tests/openapi-versioned-frozen.test.php` compares the v1 and the v2 document
  with a captured copy, and fails on a change that is not an addition. The
  unversioned document had such a test, and v1 had none. A captured copy changes
  only for an addition, or for a change this policy allows.
- **An addition is frozen from the pull request that adds it.** The test also
  fails while the captured copy does not hold it, so the capture is a part of the
  addition and no step of a release. The copy is text with a line for each
  operation and each field, so git merges the additions of two pull requests.
- The test reads the document. A change on the wire that the document does not
  show is for the contract walk and the review.
- **A new writable field needs an entry in `V2Entity::ADDED`.** `PUT` names every
  writable field, so a new one would break every client that sends a `PUT`. A
  field with an entry can be left out and keeps its value. It does not help a
  create: a new field that a `POST` must hold needs a v3. A plugin lists its
  own fields as `v2Added` in `API_CLASS_POLICY`.

### Plugins

A plugin adds its routes only on a server where it is on, so the captured
document of core has none. The freeze covers them in three parts:

- **Core owns how `/ext/` works:** the paths, lists, errors, `PUT` and `ETag`.
  The freeze of core covers it.
- **fog-plugins owns the fields of the plugins in it.** They follow this policy. A
  test there turns every plugin on, builds the document and compares the `/ext/`
  part with a captured copy. The fields are frozen when that test merges, before
  FOG 1.9 is released (FOGProject/fog-plugins#102).
- **The author of another plugin owns its fields.** FOG cannot hold them.

To capture the plugins in core was rejected: a plugin has its own releases, so
each change of one would need a pull request here too.

### Changed after the freeze, before the release

FOG 1.9 is the first release with v2, so no released client used these. The
maintainer approved each one:

- **A client module is not made, renamed or deleted** (2026-12-27, #4044). The
  modules are a fixed list in the code of FOG and of the client. A new row does
  nothing, a rename breaks the settings of the module, and a delete drops its host
  links. `/modules` keeps `GET`, `PUT` and `PATCH`, and only `isDefault` can
  change. `/module-associations` and v1 do not change.
- **`dataState` of an image and `diskSelect` of a task are a number** (2026-12-27,
  #4049). They have the values 0, 1 and 2, and the document said boolean, so the
  server answered a number for 2 that the document did not allow, and a client
  could not write a 2 to `diskSelect`. `dataState` is a number in v1 too: its column is new in
  1.9. `diskselect` of v1 is in FOG 1.8, so its type stays.

A third field of that kind, `newest` of an image association, is on for 1 and 2.
It is a boolean in v2, and the server now answers `true` for both. That makes v2
do what its document says, so it needed no approval.

**A `tinyint(1)` column is a boolean in v1 and v2. A column with more than two
values must not be one.** `taskDiskSelect` is the one exception, because v1 has it
in a release: `V2Entity::NUMBERS` makes it a number in v2.
`tests/openapi-v2-names.test.php` stops a boolean field
whose name says that it is a state, a mode or a choice.

### Changed on the day of the freeze

The review before the freeze found three breaks of the rules, which could not
be corrected later:

- Seven on or off fields were numbers or text, against "A flag is a boolean": `protected`
  of an image and of a snapin, `isDefault` of a module, `isDebug` of a task and
  `default` of a boot menu item, `success` and `failure` of an iPXE entry. They
  are booleans now. `isDd` of a multicast
  session is no flag: it holds the id of the image type.
- The schema of each answer was closed, so a new field broke a client that checks
  an answer. Only a request is closed now. A schema that both used has a copy
  for the request, `<Name>Input`.
- The Remote FOG puller refused an export with a field it did not know. It leaves
  such a field out now.

## Amended 2027-01-01 — the API of the notification plugins moves into core in 1.10

Approved by the maintainer on 2027-01-01, before 1.9.0 is on `stable`.

Notifications become a part of core in FOG 1.10 (#4058), and the plugins `slack`,
`ntfy` and `pushbullet` are retired. Their API is not removed. Core presents it at
`/notification-channels` of v2, and no plugin does. So these addresses stop in 1.10:

- `/ext/slack-accounts`, `/ext/ntfy-topics` and `/ext/pushbullet-accounts` of v2;
- the classes `slack`, `ntfy` and `pushbullet` of v1 and of the unversioned routes.

The change policy sends the removal of a route to a v3. This is an exception for
these three plugins only. The documentation of 1.9 announces it, so a script has one
release to prepare.

Rejected: routes at the old addresses that read and write the new channels. They
would stay for the life of v2, for a resource that a script seldom changes.

## Amended 2026-12-29 — v2 can be corrected until 1.9.0 is on `stable`, and a list of ids has a limit

Approved by the maintainer on 2026-12-29.

**The freeze is complete when 1.9.0 is on `stable`.** Until then the maintainer can
approve a correction that the change policy would send to a v3, because no release has
v2 yet. The test `tests/openapi-versioned-frozen.test.php` still stops each one, and the
release notes still name it. After that, the policy has no exception for 1.9.

**A list of ids in a request body takes at most `Route::EXPAND_MAX_ITEMS` (2500) ids.** This is
a break on the unversioned routes and on v1 too, which are frozen. The maintainer
approved it for all three in 1.9, because one request could ask for work with no bound.

| Prefix | Before | Now |
|---|---|---|
| unversioned | accepted | 400 |
| `/api/v1` and `/api/v2` | accepted | 422 |

- The limit is the largest
  page that a list with `expand` answers, so a client can send back every id of a page.
- `errors[]` names the field and the limit. Nothing is written.
- The documents say it as `maxItems`. The link lists of a v1 object have no type in the
  v1 document, so they have no `maxItems` there.
- The lists of an answer have no limit, and no `maxItems`.
- **An edit of the hosts or the users of an object counts only the ids that it adds.** A
  write replaces the whole list, so a limit on its length would stop each change of a
  group with more hosts than that, also the removal of one. The maintainer asked for
  this exception. It is `hosts` on v1 and the unversioned routes, and `hostIds` and
  `userIds` on v2. The document gives them no `maxItems` on an edit, because no keyword
  says it: the text of the operation does.
- An upload with more files than PHP takes is refused too, 413, or 422 on v2. PHP
  dropped the rest and FOG answered 204. That was a false success.

**Every other list of a request has a limit too**, with the same answer. The maintainer
approved it for 1.9 on the same day. Each limit is far above real use:

| List | Limit | Over it |
|---|---|---|
| `macs` of a host | 2500 | refused |
| `names` of `POST /group/join`, and a list in any field of a body filter | 2500 | refused |
| `events` of a webhook | 100 | refused |
| `fields` of the query | 100 | refused |
| The rows of `POST /{class}/import` | 100000 | refused |
| What an agent reports: `features` and `identity.warnings` 256, `identity.macs` of an enrollment 3000 | | the first ones are kept, and the server logs a line |

- **A report of a computer is never refused by these new limits.** A refusal would stop
  the computer from checking in.
- An import of 20000 hosts works, so a limit of 10000 rows was too low.

**The v2 document says what the server already does.** It has a `format` for every
integer, a `maxLength` where the server refuses a longer text, `maxItems` for `sort`,
a description for every operation, and a contact. The freeze
rule reads a new limit as a break, and these are the case "the document was wrong".
`tests/openapi-v2-limits.test.php` holds each text limit to the check of the server.

## Amended 2026-12-28 — a deploy that no storage node can serve is refused (#4172)

Approved by the maintainer on 2026-12-28: version 2 refuses a deploy or a multicast
(tasks and sessions) that no storage node can serve, because the pool is off or its
disk is not mounted. The change policy of a frozen v2 needs the approval, because a
status code changes that a client may rely on.

| Request on `/api/v2` | Before | Now |
|---|---|---|
| `POST /hosts/{id}/tasks` and `POST /groups/{id}/tasks`, a deploy or a multicast deploy | 201 | 422 |
| `POST /multicast-sessions`, and `PUT` or `PATCH` of one that changes its image | 201, 200 | 422 |

- A node can serve only when this task may use it. For a multicast that is the master
  of the storage group, because it sends. With a location it is a node inside the
  limits of that location.
- **Reason:** the task could never run. The computer started, and its boot refused the
  task. The refusal now comes before a task is made or replaced.
- Each of these operations documented a 422 already. The document does not change.
- The unversioned routes and `/api/v1` answer 400 for the same refusal. It follows the
  state of the server and not the input, and the status is documented already. Storage
  pools are new in 1.9, so no request that works on a released version changes.

**`DELETE /storagenode/{id}/pools/{poolID}` can answer 409 for one more reason:** the
pool has the whole upload of a failed capture. Before, the pool was removed and the
upload stayed on the disk, where nothing deleted it. The operation documented a 409
already. Storage pools have no route on `/api/v2`. Nothing is deleted when it refuses.
The approval above is not about this route.

## Amended 2026-12-30 — a capture that no master node can take is refused (#4429)

Approved by the maintainer on 2026-12-30: version 2 refuses a capture when no storage
group of the image has an enabled master node. The change policy of a frozen v2 needs
the approval, because a status code changes that a client may rely on.

| Request on `/api/v2` | Before | Now |
|---|---|---|
| `POST /hosts/{id}/tasks` and `POST /groups/{id}/tasks`, a capture | 201 | 422 |
| Create a scheduled task that captures | 201 | 400 |
| `PUT` or `PATCH` of a scheduled task that captures | 200 | 400 |

- **Reason:** the capture has no place to go. The computer started and uploaded the
  whole image, and only then the task failed.
- With a plugin that chooses the storage group of a task, nothing is refused at the
  start: the plugin can choose another group. The check-in asks again.
- The document lists both answers for these operations already, so it does not change.
- The unversioned routes and `/api/v1` answer 400 for the same refusal.

## Amended 2026-12-27 — Three live lists

The maintainer asked for them. They are new routes and new problem codes, which
the change policy of a frozen v2 allows. v1 does not change.

- `GET /available-kernels` and `GET /available-initrds` list the files of the
  newest 100 FOS releases. FOG reads them from GitHub and keeps them for 15
  minutes. v1 reads its own list, as before.
- `GET /storage-nodes/{id}/log-files` lists the log files of a node. It answers
  their names and never their content. The node reports names only, so another
  folder in a log directory can be in the list. An external node keeps no FOG
  logs, so its list is empty.
- **A live list has no table.** It takes `limit`, `cursor`, `filter`, `sort`
  and `fields` as every list does, and the server applies them in memory. It has
  no `GET` of one object and no `etag`.
- **The key of a log file is `path`, not `id`.** A node gives no id, and the
  path is what names the file.
- **A source that does not answer gives a 503, never an empty list.** The codes
  are `upstream.unavailable` and `storagenode.unavailable`.
- Text sorts and compares without case. An accent counts, which it does not in a
  list of a table. Two paths that differ only in case are two rows, and case
  decides which one is first.
- A filter with an unknown value of `architecture` or `type` is a 422. The other
  fields whose values FOG names do the same.
- The three lists need `settings.view`, as their v1 routes do. A node that the
  caller cannot see answers 404.

## Amended 2026-12-22 — the gaps before the v2 freeze

This closes the open points of the v2 preview, amended below on the same day.
It does not freeze v2. A preview may change, so this section removes routes
and writes from v2. v1 does not change.

One rule decides each doubtful case: **narrow now, widen later.** After a
freeze a new route or a new writable field is additive. The removal of one is
a break.

### Every v1 route has a decision

A v1 route is one of: a v2 resource, an action with its reason in
`V2Routes::ACTIONS`, covered by a v2 rule, or v1 only. The test
`tests/api-v2-routes.test.php` holds the list by route name and fails on a v1
route that is not in it.

**New in v2**

| v1 route | v2 |
|---|---|
| `GET /webhook`, `/webhook/{id}` | `GET /webhooks`, `/webhooks/{id}` |
| `POST /webhook` | `POST /webhooks`, which answers the signing secret once. `apiVersion` is `v2` when the body has none (ADR 0051) |
| `POST /webhook/{id}/rotate` | `POST /webhooks/{id}/actions/rotate-secret` |
| `POST /image/{id}/pin`, `POST /multicastsession/{id}/pin` | `POST /boot-pins` with one of `imageId` and `multicastSessionId`. v1 has no read of a PIN, so v2 has none |
| `DELETE /bootpin/{id}` | `DELETE /boot-pins/{id}` |
| `GET /agent/tokens`, `POST /agent/token`, `DELETE /agent/token/{id}` | `GET`, `POST /agent-tokens`, `DELETE /agent-tokens/{id}` |
| `GET /agent/enrollments` | `GET /agent-enrollments`: the pending ones |
| `POST /agent/enrollment/{id}/{action}` | `POST /agent-enrollments/{id}/actions/approve` and `/actions/deny` |
| `POST /host/{id}/seat/remove` | `POST /hosts/{id}/actions/remove-agent-seat` |
| `PUT`, `PATCH`, `DELETE /webhook/{id}` | The same on `/webhooks/{id}` |
| `POST /webhook/{id}/test` | `POST /webhooks/{id}/actions/test` |
| `GET /webhook/{id}/deliveries` | `/webhook-deliveries?filter[endpointId]=`, `/webhook-attempts?filter[deliveryId]=` and `/webhook-events` |
| `POST /webhook/delivery/{id}/redeliver` | `POST /webhook-deliveries/{id}/actions/redeliver` |
| `GET /image/{id}/generations` | `/image-generations?filter[imageId]=` and `/image-restores?filter[sourceImageId]=` |
| `PATCH`, `DELETE /image/{id}/generations/{gen}` | `PUT`, `PATCH`, `DELETE /image-generations/{id}` |
| `POST /image/{id}/generations/{gen}/restore` | `POST /image-restores` with `sourceImageId` and `generation`. A restore is a row, so it is a resource and not an action |
| `GET /image/{id}/integrity` | `/image-verifications?filter[imageId]=`. A node with no row was never verified |
| `POST /image/{id}/verify` | `POST /images/{id}/actions/verify` |
| `GET /image/{id}/wim` | `POST /images/{id}/actions/read-wim`. It reads a file on a storage node, and the server stores no answer, so it is an action and not a resource |
| `POST /image/{id}/wim` | `POST /images/{id}/actions/import-wim` |
| `POST /image/{id}/wim/editions` | `POST /images/{id}/actions/create-wim-edition` |
| `GET /image/{id}/engine` | `POST /images/{id}/actions/preview-engine`. It asks the storage nodes if they hold data of the image, and the server stores no answer, so it is an action and not a resource |
| `POST /image/{id}/engine` | `POST /images/{id}/actions/change-engine` |
| `POST /image/{id}/engine/retry` | `POST /images/{id}/actions/retry-engine-change` |
| `POST /image/{id}/engine/cancel` | `POST /images/{id}/actions/cancel-engine-change` |
| `GET /image/{id}/pools` | `GET /images/{id}/pools`. The server reads it from its database, so it is a resource and not an action |
| `POST /image/{id}/pools/move` | `POST /images/{id}/actions/move-to-pool` with `nodeId` and `poolId` |
| `POST /image/{id}/pools/retry` | `POST /images/{id}/actions/retry-pool-move` |
| `POST /image/{id}/pools/cancel` | `POST /images/{id}/actions/cancel-pool-move` |
| `POST /storagegroup/{id}/uploadsnapinfiles` | `POST /storage-groups/{id}/snapin-files`, multipart |
| `POST /plugin/{id}/install` | `POST /plugins/{id}/actions/install` |
| `GET /whoami`, `/system/status`, `/system/info` | `GET /server-information`: the version and the facts of the server that answers: `version`, `ip`, `hostname`, `osName`, `installType`. The list limits of `/system/status` are in the v2 document, and they are part of the contract. `apiVersions` stays on the public v1 route, because a client asks before it picks a version |
| `/logfiles/{id}` | `GET /storage-nodes/{id}/log-files`. Added 2026-12-27 |
| `/availablekernels`, `/availableinitrds` | `GET /available-kernels`, `GET /available-initrds`. They answer data and a GitHub URL, not HTML and links into the web interface. Added 2026-12-27 |

**Covered by a v2 rule**

| v1 route | v2 |
|---|---|
| `/{class}/count` | `page.total` of a list with `limit=1` |
| `/{class}/names`, `/{class}/ids` | `fields=id,name`, `fields=id` |
| `/{class}/search/{item}` | `filter[name][like]=*x*`. v1 also matches the id, and the MAC addresses of a host: `/hosts/{id}` and `/mac-address-associations?filter[mac]=`. It also matches the value and category of a setting and the host name of a storage node, which are filters of `/settings` and `/storage-nodes` |
| `/{class}/current`, `/{class}/active` | A filter on the field that says it: `stateId`, `isActive`, or `action` with `onDemand` |
| `DELETE /scheduledtask/{id}/cancel` | `DELETE /scheduled-tasks/{id}`. Both remove the row. v1 has the two paths with two permissions, and v2 keeps the one of the delete |
| `/pendingmacs` | `/mac-address-associations?filter[pending]=true` |
| `POST /snapin/createwithfile` | The upload, then `POST /snapins` |
| `/{class}/join` | The list of ids on the parent, and `/module-associations` for the modules of a host. A bulk change of many parents is one request for each. The image of a group is not a value of the group: it is `imageId` of each host |
| `/swagger.json`, `/system/openapi` | `/openapi` |

**Not in v2**

| v1 route | Why it stays on v1 |
|---|---|
| `/system/export` | A dump of the database, credentials included. It streams to the client |
| `/agent/v1/*`, `/fos/v1/*` | They carry their own version and their own sign-in |
| `/imagetransfer`, `/peerversioninformation`, `/imagetransfer/settings`, the agent peer approval | Two servers pair on v1 (ADR 0055) |
| `/system/metrics` | A scrape format with its own token rule (ADR 0067) |
| `/oauth/token` | v2 takes the tokens it issues. A second endpoint is a new way to get a credential |
| `/system/userprefs`, `/system/userpref/{key}`, `/system/savedfilters`, `/system/savedfilter/{id}`, `/system/savedfiltertargets` | The state of the grids of the web interface. Another client has no use for it |
| `/unisearch` | One search box over many classes. The answer holds translated labels, and plugins shape it for the page. A client filters the resource it wants |
| `/settings/cache`, `/flush`, `/refresh` | A cache inside this PHP server. The contract is for any server, so it cannot name one |
| `/bandwidth/{dev}` | A 0.2 second sample of one node's network card, for the dashboard. It is public on v1; v2 has no open route |
| `/network/leases/import` | A push from a script on a DHCP server, with a size limit before the parse. No API route reads the rows back |
| `/{class}/export`, `/{class}/import` | The CSV format of the web interface. v2 reads and writes the same objects as JSON |
| `/storagenode/{id}/pools`, `/storagenode/{id}/pools/state`, `/storagenode/{id}/pools/{poolID}` | The storage pools are new (#3995), and their first step is v1 only (#4095) |
| `/system/openapi/ui` | The v1 document in the form its page draws |
| `/ext/*` routes a plugin registers | The plugin owns their format |

### The Remote FOG export

Added 2026-12-23 (#3089). Another FOG server reads the records that belong to
this one (ADR 0055, D10). v1 has no such route. The pairing and the image
transfer stay on v1.

| Path | Records |
|---|---|
| `GET /remote-export/hosts` | Hosts |
| `GET /remote-export/groups` | Groups |
| `GET /remote-export/mac-address-associations` | The MAC addresses of the hosts |
| `GET /remote-export/inventories` | The inventory of the hosts |
| `GET /remote-export/group-memberships` | Which host is in which group |

- **No version in the path.** Section 1 puts only the major version of the API
  in a path. The body has `version`, the version of the export contract, so a
  puller can refuse a contract it does not know.
- **The names are the v2 names.** Each path ends in the path of the v2
  resource, and each field has the name of the v2 resource. `V2Routes` and
  `V2Name` make both, so there is no second list. `collectedAt` is the one
  field that the inventory resource does not have.
- **The fields are a closed list** (`V2PeerExport::KEYS`). A new column of a
  model is not in the export until someone adds it there.
- **The gates are those of the list of the class**: the token scope, the
  permission and the site scope.
- **A membership passes two scopes.** Its path needs `group.view` and
  `host.view`, in the token scope and in the permissions. A row is sent, and
  counted, only when the group and the host are both in the sites of the user.
  A row has `ownerServerId`, and the server ID, type and ID of the group and of
  the host. Its path does not end in the path of a v2 resource: v2 has none for
  a membership. A membership that an apply made here is not sent.
- It takes `limit` and `cursor`. It takes no filter, no sort and no `fields`.

### Routes that give or end a credential

The maintainer approved three groups for v2 on 2026-12-22, with the v1
permissions: the create and the rotation of a webhook, the boot PINs, and the
sign-up of agents (tokens, enrollments and the removal of a seat). The page
that shows a stored PIN again and `/oauth/token` are not in that decision.

- **No new access.** Each operation has the route permission, the token scope
  and the site scope of its v1 route, and calls the same service. The checks
  inside the v1 service (the task type of a PIN, the image or session behind
  it, the host of an enrollment) run there. A test sends each v2 route and its
  v1 route with the same callers and compares the outcomes.
- **A secret is in one answer, once.** The schema of that answer is
  `<Noun>Issued`. The schema of the object never has the secret. The answer has
  `Cache-Control: no-store`.
- **An `Idempotency-Key` works, and the stored answer is sealed.** Amended
  2026-12-24. Before, the router refused the key with a 422, so a lost answer
  had no safe retry. `V2Routes` marks the four operations. The store keeps
  their answer encrypted by `SecretBox`, whose key file is not in the
  database, for the same 24 hours.
  - The same secret goes only to the same caller: the request hash also covers
    the OAuth client id or the user id. Another client of the same user gets the
    422 `idempotency.key_reused`.
  - Amended 2026-12-28 (#4143): the request hash of every `POST` covers the
    access of the caller, on every version. For example, the preview of an
    engine change shows more to a caller with `image.delete`. A caller without
    it does not get the stored answer. See the amendment of #4143 above.
  - A server with no key file answers 503 before the operation runs. An answer
    that cannot be sealed is not stored.
  - v1 still ignores the header on its routes that answer a secret.
- **A secret has the `password` format in the document**, in the answer that
  gives it and in the request that takes it. A client knows to hide it.
- **No `If-Match` where no `GET` gives the tag.** A boot PIN and an agent
  token have a `DELETE` and no `GET` of one object. The server refuses the
  header with a 422 `request.if_match_refused` and deletes nothing. The
  document does not list the header or a 412. To ignore the header would let a
  delete look checked.
- **An answer that is lost** can be asked for again with the same
  `Idempotency-Key`. A request that had no key cannot:

  | Operation | What to do |
  |---|---|
  | `POST /webhooks` | Find the webhook by its `url`, delete it, make it again |
  | `POST /agent-tokens` | Find the token by its `name`, delete it, make it again |
  | `POST /boot-pins` | Revoke the PIN on the web page, or let it end. No list has it |
  | `rotate-secret` | Do not send it again without a check. A second rotation drops the secret that the receiver holds, and ends the 24 hours in which the old one works |

- **The bodies differ from v1 in three points.** `expires` is `expiresTime`, with a zone in
  both directions. `uses` of a token is null for no limit, and the -1 of v1 is
  refused. A field of a body that is wrong is a 422 with its name.
- **`GET /agent-enrollments` shows what v1 shows.** A request whose host is
  outside the sites of the caller is not shown and not counted. One with no
  host is shown when a host in those sites, and no host outside them, has one of
  its MAC addresses (#4519). `conflictHosts` leaves out a host the caller may
  not see.
- An id in a body that the caller may not see is the 422 of an id that is not
  there. The text is the same.

### Classes that v1 serves by fixed routes

Webhooks, image generations, boot PINs, agent tokens and agent enrollments have
a model and a table, but v1 has no generic routes for them. v2 describes them
from the same field table as every other class, and gives each one only the
operations it needs: a boot PIN has no list and no read, and an agent token and
an agent enrollment have a list but no read of one. A **service class** is in
`V2Routes::SERVICES`, with the v1 route name of each operation, so its
permission is the v1 permission. Its writes go through the service v1 uses.
They do not go through the generic edit.

- **Who sees a webhook** is the owner rule of `FOG\Webhook\Endpoints`: a holder
  of `*` sees all, another caller sees their own. `V2Scope` applies it to the
  endpoints, the deliveries, the attempts and the events.
- **A webhook with `apiVersion: v2` gets event bodies with the v2 names**
  (ADR 0051). The `webhooks` section of the v2 document describes only those.
- **An image generation, restore or verification** is as visible as its image.
- **Each service class lists the fields v2 shows.** A column that is not in
  that list is not in the document, so a new or internal column stays inside:
  a stored secret, the payload of an event, the path of a pending capture.
- The `response` and `error` of an attempt are null without `webhook.edit`. No
  caller can filter or sort by them, because the count of the rows would then
  show the text.
- The `state` of a verification is the one v1 computes. A row whose image has a
  newer generation is `stale`, and an old one is `expired`. The stored text is
  not that value, so a filter or a sort by `state` is refused.
- `events` of a webhook is an array. `failures` of a verification is an object:
  `items` has the first 200 files and `count` has the number of all of them, so
  the cut is not silent.
- `taskId` of a test event is null. The stored number is random and names no
  task, so no filter or sort can use the field.
- **`DELETE /image-generations/{id}` answers 202**, not 204. The image service
  removes the files later, and the row stays with the state `deleting` until
  then. A 204 would say it is gone.

### One way to write a relation

v2 had two writers for one relation: a list of ids on the parent, and the join
table as a resource. Now each relation has one.

**A join row that holds only its two ids is not a resource.** The list on one
parent writes it.

| Join table | Data of its own | Where v2 writes it |
|---|---|---|
| `groupassociation` | none | `hostIds` of a group |
| `usergroupmember` | none: `name` is empty in every row | `userIds` of a user group |
| `roleusergroupassociation` | none: the same | `roleIds` of a user group |
| `roleuserassociation` | none: the same | `userIds` of a role |
| `multicastsessionassociation` | none | Nowhere. A task start makes the row. `taskIds` of a session shows it |

- The snapins, printers and modules a group grants are `snapinIds`, `printerIds`
  and `moduleIds` of the group. v1 writes them and never shows them. Their join
  tables have no v1 route, so they are no v2 resource. The run order and the
  default printer of a group stay in the web interface, as on v1.
- `groupIds` of a host is read-only. It is the other side of `hostIds`.
- **A user, group or role list has the rules of the v1 join routes.** Each added
  id is a create of the join row and each removed id is a delete of it, through
  the v1 services. So an added id also needs `create` on the node, and a removed
  one needs `delete`. The site scope, the audit row and the guard of the last
  administrator are the v1 ones. The whole write is one transaction. The new
  members go in first, so one administrator can replace another.
- A member the caller may not see is not shown, and a write keeps it. This is
  true of every id list, and of a boundary that a plugin gives only as SQL
  (`API_SCOPE_WHERE`), which is the form the plugin guide prefers.
- v1 keeps its refusal of `users` on a role.

**A join row with data of its own stays a resource.**

| Join table | Its data | Writer of the link |
|---|---|---|
| `macaddressassociation` | description, pending, ignore flags | `macs` of a host. The first one is the primary, so `primary` of the row is read-only |
| `snapinassociation` | sequence | `snapinIds` of a host |
| `printerassociation` | default, applied time, error | `printerIds` of a host. `isDefault` of a row sets the default printer, and clears it on the other rows |
| `imageassociation` | primary, newest | `storageGroupIds` of an image. `primary` of a row works as `isDefault` above |
| `snapingroupassociation` | primary | `storageGroupIds` of a snapin. The same for `primary` |
| `moduleassociation` | state | The resource. A row can say off, and a list cannot, so `moduleIds` of a host is read-only |
| `softwareassociation`, `groupsoftwareassociation` | sequence, state | The resource: no parent has a list |
| `bundleitem`, `bundleassociation`, `groupbundleassociation` | sequence or type | The resource |
| `hardwaremodelbundleassociation` | operating system | The resource |
| `hardwaremodelimageassociation` | none; the parent has no list | The resource |
| `syncpathassociation` | primary | Read-only, as on v1 |
| `rolepermission` | The permission is text and not an id | The resource |

Where the list of the parent writes the link, the resource has no `POST` and no
`DELETE`, and its two ids are read-only. `PUT` and `PATCH` write only its own
data. The create of a host, an image or a snapin then stays one request.

### Plugin paths and names

- A plugin class is at `/ext/` and the plural of its name in kebab-case. The
  words come from the class itself, not from its lowercased route name:
  `LocationAssociation` is `/ext/location-associations`.
- A plugin can declare the segment when the default reads badly. It adds
  `v2Path` to its entry in `API_CLASS_POLICY`.
- A segment is kebab-case and unique. A declared segment that is not kebab-case,
  or that another class has, is logged and the default is used. A default is
  never lost to a declaration. If two defaults are equal, the first class by name
  keeps it, and the other gets its lowercased class name.
- A field of a plugin follows `V2Name`. A run-together name has no word breaks to
  find, so a plugin can declare `v2Fields`: the model's key and its v2 name. It is also
  for a key that is spelled wrong (`userNamAttr` is `userNameAttr`), because the
  freeze holds a wrong name until v3. A declaration that is not camelCase, or that
  another field has, is logged and not used.

### The values of a field

The column of some fields holds a text that a client cannot read without the
source. v2 answers a value that says what it is. The stored values do not
change, and v1 answers them as before.

- **A flag is a boolean.** `V2Entity::FLAGS` lists the columns that hold on or
  off and are no `tinyint(1)`. The empty text, `0` and `NULL` are `false`, and any other text is
  `true`. A write stores `1` or `0`, as the web form does. A filter finds every
  stored spelling of a value.
- **A code has a name.** `V2Entity::NAMED` lists the fields. A plugin declares its
  own with `v2Values` in `API_CLASS_POLICY`.

  | Field | Stored | v2 |
  |---|---|---|
  | `format` of an image | `NULL`, empty or `0` | `partclone-gzip` |
  | | `1` | `partimage` |
  | | `2` | `partclone-gzip-split` |
  | | `3` | `partclone-uncompressed` |
  | | `4` | `partclone-uncompressed-split` |
  | | `5` | `partclone-zstd` |
  | | `6` | `partclone-zstd-split` |
  | `firmwarePolicy` of a hardware model | empty | `inherit` |

- **A column that no code reads is not in v2** (`V2Entity::HIDDEN`): `pAnon5` of
  a plugin and the `NFSFailures` column of a task.
- **A value set is closed for a write and open for a read.** A value that is not
  in the set of the document is a 422 `validation.invalid` that names the field.
  A stored value outside the set is answered as it is, and a `PUT` can send it
  back.
- **A filter takes the operators that have a meaning for its type.** A boolean
  and a named value take the equal test and `ne`. A field that holds a day takes
  `YYYY-MM-DD` and has a `DayFilter`.
- **A not-found code has the noun of the path**, in snake_case:
  `/image-generations` answers `image_generation.not_found`. A plugin class
  starts with `ext_`. A `plugin.<name>.` code that a plugin declares does not
  change.
- **An upload takes `snapinFiles[]` for several files, or `snapinFiles` for
  one.** PHP keeps only the last part of a repeated name with no brackets, and
  the server cannot see that there were more. The document says so.

### Route matching

The table is built once for each request and is compiled with FastRoute, as on
v1. FastRoute groups its patterns, so the number of classes adds little to a
match. The table is built again when a plugin hook is registered later in the
request.

## Amended 2026-12-22 — v2 ships in the PHP server, as a preview from 1.9

The maintainer directed this change on 2026-12-22.

**v2 no longer waits for a rewrite.** Section 8 gave `/api/v2` to a 2.0 server
in another language. Now `/api/v2` is a version of the PHP API, beside v1, in a
1.x release. The API version is independent of the FOG version. Any future
server, in any language, implements the v2 contract.

**v1 stays frozen and supported.** Sections 5 and 9 still govern it. No sunset
date is decided. v2 adds no `Deprecation` header to a v1 answer.

### Stability

Superseded 2026-12-27: v2 is frozen, see above. This was the state before.

- v2 is a **preview**. Every v2 answer sends `FOG-API-Stability: preview`, and
  the v2 document sets `x-fog-stability: preview` in `info`.
- A preview can change with no deprecation period. Section 5 does not apply to
  it.
- **The freeze rule.** v2 is frozen only when its contract walk covers every
  resource group, and the maintainer approves the freeze. Both are needed. The
  groups are the ones `V2Routes` names. The walk fails on a route it does not
  walk.
- If 1.9 ships before the freeze, 1.9 ships v2 as a preview.

### The rules of v2

Each rule breaks a v1 client, so none of them can go into v1.

| Subject | v2 |
|---|---|
| Lists | Cursor pages only. `limit` is 100 by default and 1000 at most. A larger `limit` is a 422, not a silent cut. `start` and `length` do not exist |
| List body | `{"data": [...], "page": {"limit", "returned", "total", "nextCursor", "prevCursor"}, "links": {"next", "prev"}}` |
| Order | By `id`, unless `sort` says otherwise. A cursor needs a value that is never null, so a number or a date that can be null cannot be sorted. Amended 2026-12-24: every text and enum field can. A null one sorts as an empty text, a long text by its first 100 characters, so the cursor stays small, and an enum by its text and not by its position |
| Cursor | Opaque, and signed with a key of the server (amended 2026-12-24). It belongs to one class, filter, sort and `fields`: another query answers 422, because the old one skipped rows without a word. The limit can change between pages. The v1 cursor is frozen and not signed |
| Credentials | A `fog_` API token, or a token from OAuth client credentials, as `Authorization: Bearer`. No password, no `fog-api-token` pair, no session cookie |
| Paths | One path for each operation. Plural nouns in kebab-case (`/storage-groups`). Filter, sort and fields are in the query, never in the path |
| Methods | `PUT` replaces the whole object. `PATCH` changes the named fields. `DELETE` answers 204, or 202 when a service does the work later |
| Unknown input | An unknown body field, query parameter, filter, sort or `fields` name is a 422. A read-only field in a body is a 422, unless a `PUT` or `PATCH` sends the value the object already has |
| `Idempotency-Key` | Read on every POST that changes state. The replay store keeps the answer for 24 hours. An answer that holds a secret is stored encrypted, and only the same caller gets it again. v1 ignores the header there |
| `ETag` | On a single `GET`, and on the answer of `PUT` and `PATCH`. `If-None-Match` works as on v1. The v2 tag also covers the lists of related ids, because they are in the body. For a service class it covers the computed values too. `If-Match` compares strongly, see **The entity tag in the body** |
| 401 | Has `WWW-Authenticate: Bearer`, with `error="invalid_token"` when a token was sent and refused (RFC 6750 section 3). Amended 2026-12-24: v1 sends it too, because a new header is additive. The unversioned routes send it for an expired token only, as before. `/oauth/token` keeps the `Basic` challenge of RFC 6749 |
| Rate limit | One limit for each caller, not for each token: an OAuth client by its client id, and a user for all its personal tokens, the legacy headers and basic auth. Amended 2026-12-24, for every prefix. Before, each Bearer token had its own limit, so one client with 100 live tokens had 100 times the limit |
| Errors | RFC 9457 with `code` and `errors[]`. The legacy `error` key does not exist |
| Request id | `FOG-Request-Id` on every answer. An inbound `traceparent` or `X-Request-Id` is echoed as on v1 |

**`PUT` names every field it replaces.** Each field of a v2 schema is writable,
read-only or write-only.

- A `PUT` body must hold every writable field, the lists of related ids
  included. A missing one is a 422 `validation.required` that names it. The
  other reading of "full replace" resets a missing field to its default. That
  turns a forgotten `macs` into a host with no MAC address.
- A write-only field (a password, a product key) can be left out and is then
  kept, because no client can read it back.
- A read-only field is accepted when it holds the value the object has, so a
  client can send back what it read. Any other value is a 422.
- A field whose value did not change is not written.
- A related object outside the caller's sites is not shown, and a replace keeps
  it, as on v1.
- After the freeze, a new writable field is optional in `PUT`, and a `PUT` that
  leaves it out keeps its value. Without that rule each new field would break
  every client.

**References.** An id of an object that does not exist is a 422 that names the
field. v1 answers 500 there. An id of an object outside the caller's sites gets the
same answer, so it does not show that the object exists. A row that records
what happened (a task log, a node failure) can name an object that is gone, so
its ids are not checked.

**Rows that name no host.** A site, a multicast session and a history row have
no owner in a column. v2 shows a caller who is limited
to sites only these:

- A site the caller reaches.
- A session as v1 shows it (`MulticastSession::scopeWhere()`, #3414): every host
  in it is in the caller's sites, or it has no host and is for the caller's site
  or for every site.
- A history row about a host, group, user, user group, task or site the caller
  may see. A row about anything else, or about an object that is gone, is not
  shown.

`V2Scope` holds the rule. The list, its total, a single read and a write use it,
and a hidden row reads as one that does not exist.

**Explicit `null`.** `null` clears a nullable field. v1 ignores it. On any other
field, a password or a list included, `null` is a 422 before any other check.

### The entity tag in the body

Decided by the maintainer on 2026-12-24. It replaces, for v2 only, the
2026-12-21 rule (#3238) that `If-Match` takes a tag a web server altered.

| | v1 and the unversioned routes | v2 |
|---|---|---|
| `If-Match` | `W/"x"`, `"x-gzip"` and `"x-br"` match `"x"`. Frozen | Strong comparison (RFC 9110 section 13.1.1): only `"x"` matches |
| `If-None-Match` | Weak comparison | Weak comparison, as the RFC says |
| `etag` in the body | None | On every object that has a `GET`, list rows included |

The installer turns compression on for JSON. nginx then makes the ETag header
weak (`W/"x"`), and Apache's `mod_deflate` puts `-gzip` inside the quotes.
Neither passes a strong comparison. So the body holds the same strong tag in
`etag` (Google AIP-154), and a client sends that value in `If-Match`. No web
server changes a body.

- Compression stays on. The body field works through it, and to turn it off
  would make every large list slower for a problem that is solved.
- `etag` in the body of a `PUT` or a `PATCH` works as an `If-Match`: an old
  one is a 412. So a client that sends back what it read is safe with no
  header.
- A boot PIN, an agent token and an agent enrollment have no `etag`, because no `GET` gives their
  tag.
- The tag is read before the row it is shown with. A change between the two
  gives an old tag, and a write with it is refused. The other order would hide
  the change.

### Names

- A JSON field is camelCase. An acronym is a word: `imageId`, `adDomain`,
  `nfsLastMemberId`, `computerDn`.
- A run-together v1 name is split at its words: `storagegroupID` is
  `storageGroupId`, `lastcheckin` is `lastCheckin`.
- The name of a core field changes in case and word breaks only. It is not a
  translation of the v1 name, so a reader can map one to the other. A plugin can
  declare a corrected name ("Plugin paths and names").
- A list of ids of a related resource ends in `Ids`: `snapinIds`.
- A path segment is the plural noun in kebab-case.
- An enum value keeps its spelling, except in the two fields that "The values of
  a field" names.
- `FOG\Router\V2Name` holds the rule and the exceptions. A test pins every name
  and fails on a new model field until its v2 name is added to the pinned list.

**Plugin classes** follow the same rule and are under `/ext/`. A plugin class
gets a typed schema from its model and its table. v2 has no untyped
`pluginItems` object: a client reads the plugin's own resource and filters it
(`/ext/location-associations?filter[hostId]=1`).

### An action sub-resource

A path under `/actions/` exists only where no resource fits. Each one is listed
in `V2Routes::ACTIONS` with its reason, and a test compares that list with the
route table.

### How it is built

- v2 is a handler layer over the services of ADR 0066. It has its own route
  table, dispatcher, list envelope and document.
- **The v2 path is never rewritten to a v1 path.** v1 strips its prefix, then
  tests the rest against the public routes and the agent gate. A v2 path keeps
  its prefix, so no v1 path test can match it. v2 has no open route.
- **v2 has its own opener.** `RouteAuth::_openV2()` runs before any v1 path
  test. It refuses a credential over plain HTTP, applies the rate limits, tests
  the Bearer token and applies the role's network restriction. It calls the v1
  methods for each. A request with no Bearer token is a 401.
- **A session cookie is dropped, not only ignored.** On v1 a valid session skips
  the token test, so a narrow token sent with a cookie runs with the rights of
  the user. v2 discards the session identity before it reads the token.
- **The API switch.** When the API is off, v1 redirects to the web interface. v2
  answers 503 `server.unavailable`.
- **The gates are the v1 gates.** A v2 route names the v1 route it replaces. The
  v2 dispatcher passes that name, the class and the id to
  `Authorization::requireApiPermission()` and then to
  `requireApiObjectScope()`, in the order `Route::runMatches()` uses. The token
  scopes follow from the permission. A v2 route cannot hold a weaker rule than
  its v1 route.
- **The class rules are the v1 rules.** The write routes come from
  `Route::createEditClasses()` and `Route::writableClasses()`. A class that v1
  does not create (`task`, `hostdirectory`) has no v2 create.
- **An explicit mode.** `FOG\Router\ApiVersion` holds the version of the
  request. `Problem::$strict` keeps its meaning: v1. A rule for every versioned
  prefix asks `ApiVersion::typed()`, which is true on v1 and on v2:

  | Reader | Rule |
  |---|---|
  | `Problem::build()` | 406 is a 422, `validation.*` is a 422, and an object out of scope is a 404 |
  | `Problem::contentType()` | Always `application/problem+json` |
  | `RouteProblem::caught()` | A database or PHP error is a 500, not a 406 |

  The other readers of `Problem::$strict` stay v1-only. v2 does not reach them,
  or converts the value before it calls the service:

  | Reader | What v2 does |
  |---|---|
  | `RoutePrefixShim` (`_armV1`, `_v1Shape`, `_v1NormalizeBody`) | `V2Entity` types and names each value, in and out |
  | `RouteQuery` (three date filter rules) | `V2Handler` converts each filter value first |
  | `RouteFieldPolicy::_refuseServerOwned()` | `V2Entity` refuses a read-only field first |
  | `RouteEntityWrite::_idempotencyBegin()`, `assertCreatable()` | The v2 dispatcher begins the key; the route table leaves the creates out |
  | `RouteWebhooks`, `RoutePreferences`, `RouteImages`, `RouteRead::getter()` | Read by fixed resources. A v2 route that needs one names it when it is added |
  | `Route` (four handlers), `OpenAPI::document()` | v2 has its own handlers and document |

  A test lists every reader and fails on a new one.
- **Refusals.** Sign-in, rate limit, idempotency and permission refusals leave
  through `RouteResponse::sendResponse()`. It asks for the v2 problem body on a
  v2 request, so no refusal has a second format. `RouteAuth::_openV2()` sets
  `FOG-API-Stability` first, before any gate can answer. A model that prints
  its own refusal on v1 (`Host::createImagePackage()`) throws on v2.
- **Writes.** A `PUT` or `PATCH` holds the lock of the object from the check to
  the answer. Only a changed field is written. A `PUT` then compares the stored
  object with its body and writes what another writer changed in between.
- **Metrics.** The route label of a v2 request is `v2.` and the route name, so
  its counts are apart from v1.
- **Read scope.** The v2 handler makes its own `ReadScope` with
  `ReadScope::forRoute()` and the v1 route name. Only that call arms the
  row-owner boundary (#2719), so a scope made any other way would show rows of
  another site's hosts.
- **Nested reads.** A service that calls `Route::getIds()`, `getList()`,
  `getItem()` or `getCount()` uses the `ReadScope` that `Route` holds. On v2 that
  scope never begins a route, so it holds no owner class, no expansion and no v1
  shape. That is correct for v2: a nested read has no row-owner boundary on v1
  either. The site boundary of a site class still applies, because it comes from
  the acting user.
- **The document names the scopes.** Added 2026-12-24. The `oauth2` scheme lists
  every scope a client can hold, and each operation names the ones it needs in
  its `security`. An operation that needs a permission no client can hold
  (ADR 0054 D3) names the personal token only. A boot PIN, a task
  start and a write of a task or a scheduled task also need the scope of the
  task type. It depends on the body, so the text of the operation says it, and
  not its `security`.
- **The document is generated.** `V2OpenAPI` builds it from the route table,
  the models and the column types. No v2 path or entity schema is written by
  hand. The one exception is a computed value whose column does not say its
  type: `V2Service::computed()` holds that field's schema. It is OpenAPI 3.1 and is served at `/api/v2/openapi`.

### Operation and schema names

SDK generators build their types and methods from these names, so they are part
of the contract.

- Each resource has a noun, made from its path segment: the last word made
  singular, every word capitalized. `/mac-address-associations` is
  `MacAddressAssociation`. A plugin class starts with `Ext`
  (`/ext/location-associations` is `ExtLocationAssociation`), so it never takes
  a core noun.
- The v1 class names are not used. They have no word breaks
  (`Macaddressassociation`), and a generator cannot find them again.
- A schema is the noun, or the noun and `List`, `Create`, `Replace`, `Patch` or
  `TaskStart`.
- An `operationId` is `<Noun>_<Action>`, as in the v1 document. A generator
  splits it at the underscore: the noun names the group of commands and the
  action names the command. The action of an `/actions/` path is its last
  segment (`Host_CancelTask`).
- Every body and every enum is a named component. A field enum is
  `<Noun><Field>`. `ProblemCode` holds the codes of `ProblemCode::all()`. The
  list is open: a client accepts a code it does not know.
- The document has no extension of one generator. Every `x-` key is `x-fog-`.
- `tests/fixtures/api-v2-operations.txt` pins the core operations, so a rename
  shows in a diff.

### Not in v2

See the list in the amendment above.

## Amended 2026-12-21 — `Idempotency-Key` on every state-changing POST (#3216)

Section 9 gave `Idempotency-Key` to the generic create and the task create.
The dispatcher now reads it on every core POST that changes state, on both
prefixes. `Route::IDEMPOTENT_POST_ROUTES` lists them: join, import,
createwithfile, uploadsnapinfiles, plugin install, image restore and verify,
the lease import, webhook test and redeliver, the enrollment decision, the
seat removal, saved filters, user preferences and the two settings-cache
routes.

`Route::IDEMPOTENT_POST_EXCLUDED` lists the rest, each with its reason. Some
routes answer a secret: a token, a PIN, a transfer credential or a webhook
signing secret. These never read the key, because the replay store keeps the
answer body. The agent and FOS channels keep their own protocol. A test fails
a new core POST route that is in neither list. A plugin registers its routes
under its own names, so core cannot list them. A plugin POST route does not
read the key. A way for a plugin to opt in is left for later.

A multipart body gives `php://input` no bytes, so its fingerprint is the form
fields plus each file's field, name, size and SHA-256. One key sent with
another file is a 422 mismatch, not a replay. The files are hashed only when
the request sends a key.

The v1 document names the header, and its 400, 409, 422 and 503, on each POST
operation of these routes. The unversioned document is frozen and does not.

## Amended 2026-12-21 — the unversioned prefix is deprecated over HTTPS too (#3216)

The maintainer directed this change on 2026-12-21. It reverses the
provisional call in section 2 ("not marked deprecated in 1.x") and the first
open question. The answers do not change: the routes stay frozen.

- Every unversioned answer carries `Deprecation`, a
  `Link: <<webroot>api/v1/<same path>>; rel="successor-version"` and a
  `Link` rel="deprecation" to the versioning page. Before, only plain HTTP
  carried a Deprecation header.
- The date is `@1797811200` (2026-12-21). Over plain HTTP the earlier
  plain-HTTP date (`@1797206400`) stands.
- No `Sunset`: no removal date is decided.
- No log line, unlike section 4. The web interface calls these routes on
  every page, so a line per call would bury the lines that find a script.
- Not the agent or FOS channels: they carry their own version.

**One date per answer.** A response can deprecate several things at once: the
prefix, plain HTTP, a legacy credential, a column key, an alias path. RFC 9745
allows one `Deprecation` value. `Deprecation::signal()` and the prefix both
keep the earliest date queued on the answer, whatever order they run in. Each
item keeps its own `Link` rel="deprecation".

The unversioned document says so in its description and in `servers[]`
("Unversioned (frozen, deprecated) contract").

## Amended 2026-12-21 — one canonical path per operation (#3216)

The maintainer directed this change on 2026-12-21. No path is removed, and no
answer changes. Every alias answers as before, on both prefixes, plus three
signals from section 4: `Deprecation: @1797811200`, a `Link` rel="deprecation"
to `api-versioning#duplicate-paths`, and one `FOG API deprecated` log line. A
fourth header names the replacement: `Link: <canonical>; rel="successor-version"`
(RFC 5829). The canonical path is always under `/api/v1`, on either prefix.
A response has one successor Link. On the unversioned prefix the alias Link
replaces the prefix's same-path Link, which would name the alias again. No
`Sunset`: no date is decided.

| Operation | Canonical | Deprecated spellings |
|---|---|---|
| Create | `POST /{class}` | `/create`, `/new` |
| Update | `PUT` or `PATCH /{class}/{id}` | `/update`, `/edit` |
| Delete | `DELETE /{class}/{id}` | `/delete`, `/remove` |
| List | `GET /{class}` | `/list`, `/all` |
| Filter | `?filter=` | the trailing `{whereItems}` segment of list, count and names |
| Active tasks | `GET /{class}/current` | `/active` |
| Search everything | `/unisearch?q=` | `/search`, `/unisearch/{item}/{limit}` |

The signal is sent after the permission and scope gates, so a refused caller
learns nothing about the route table. It is sent before the handler, so the
answer does not depend on it.

`/{class}/ids/{whereItems}/{getField}` is not deprecated. Its field name has
no query spelling, so it has no canonical form yet. That is a v2 input.

**The document.** Section 7 collapses aliases into one described path, and
that does not change. A described path per alias adds eight operations per
class. A code generator emits each one. So each canonical operation lists
its aliases in a new extension, `x-fog-deprecated-aliases`, and its
description says they are deprecated. The one alias that is a described path,
`/unisearch/{item}`, carries `deprecated: true`. Both are new keys, so the
frozen unversioned document allows them.

## Amended 2026-12-14 — two more unversioned status changes, and a v1 405

Tom approved both status changes on 2026-12-14. They extend the exception in
section 9 for a duplicate create. They are scorecard gaps 19 and 43. Tom
also approved gaps 63 and 66 on 2026-12-14: a storage node edit that moves the
node with no new password answers 400 (422 on v1), and the bulk join is atomic.

An update onto a unique value that another row holds used to answer 500
`server.internal`. `FOGController::save()` swallowed MySQL error 1062 on an
UPDATE and returned false. It now throws the same `DuplicateKey` as a create.
`PUT` or `PATCH /{class}/{id}` and `PUT /{class}/join` answer 409
`resource.duplicate` on both prefixes. A clash on the name keeps 409
`request.conflict`. Another database error keeps 500. The update path also
logged and recorded the value the caller sent, for example a token hash. It is
now as quiet as the create path. Bulk `PUT /{class}/join` runs in one
transaction: a clash or a refusal rolls back every object (scorecard gap 66).
The web edit pages answer 409 with the exception's sentence.

`POST /group/join` with a `hosts` that is not a list used to throw a
`TypeError` after the first group was created, and answered 500. A list is
required. A non-empty string, a non-zero number, `true` or an object now
answers 400 `validation.invalid` before any write. On v1 it answers 422, as
every `validation.*` code does. `PUT /group/join` is unchanged.

`POST /api/v1/task` answers 405 with `Allow: GET, HEAD`. The generic create of a
task could never succeed. This is a v1 change and needs no exception. The
unversioned route keeps its answer.

`POST /api/v1/hostdirectory` joins task: it answers 405 with `Allow: GET, HEAD`
for the same reason, and the unversioned route stays at 400 (scorecard gap 29).
`Route::$serverOwnedFields` lists `hostID` for hostdirectory
(`Route.php:949`), and `HostDirectory::$databaseFieldsRequired` requires it.

**Scope of the v1 data layer (P3-1), widened.** From 2026-12-14 (scorecard row
13), names, ids, unisearch and `system/savedfilters` type their stored values
as a list does. Their keys and envelopes do not change. This replaces the sentence
in section 9 that says these routes "keep the 1.x bodies". Only `count`,
`system/status`, `system/info` and the rest of `system/*` keep the unversioned
bodies. `count` already answers an integer. The rest hold no stored values.

- `names`: `id` is an integer. `name` is typed by its column.
  `Route::names()` arms the shaping after the rows are built.
- `ids`: each scalar is typed by the column that `getField` selects.
  `Route::ids()` arms the shaping as its last statement. It runs after the
  setting-value drop and after both refusals, so a refused request is never
  shaped. A call that selects several fields is internal and is not shaped.
- `unisearch`: each bucket row is typed by the class that bucket queried, so
  the `ipxe` bucket uses `pxemenuoptions`. `_query`, `_lang` and `_results`
  stay as they are. `Route::unisearch()` arms the shaping only when the
  dispatched route is `unisearch`, because `FOGPage::unisearch()` calls it in
  process.
- `savedfilters`: `modified` is an RFC 3339 instant in UTC, or null.
  `sharedBy` stays an empty string.

The arms are the `_armV1()` calls in `Route::names()`, `Route::ids()`,
`Route::unisearch()` and `Route::savedfilters()` (GET and POST).

`getIds()` and `getNames()` run inside other reads. They never arm, so the arm
of the outer read survives. `Route::_v1Shape()` hands these four kinds to
`Route::_v1ValuesOnly()`, which changes values and adds or drops no key.
`V1Shape` is unchanged. The v1 document adds `NamedId`, `NamedIdList` and
`UnisearchResult`, and types `savedFilter.modified`. The unversioned routes and
the unversioned document do not move. `tests/api-v1-golden.test.php` and
`tests/openapi-unversioned-frozen.test.php` pin both.

## Context

The REST API has no version (`docs/reviews/api-review-2026-12-10.md`,
claim 2). Requests go to `<webroot>/<class>/<action>`. The installer sends
every path that is not a real file or directory to `api/index.php`
(`lib/common/functions.sh:17080-17082` Apache, `:16487` nginx). No response
carries `Deprecation` or `Sunset`. `info.version` in the OpenAPI document
is the FOG release (`src/Router/OpenAPI.php:271`).

The fog-agent channel already has a version: `/agent/v1/`
(`src/Router/Route.php:148`). That precedent is a path prefix.

Five facts about FOG decide which mechanism works:

| Fact | What it means |
|---|---|
| Self-hosted | No central operator. Each install serves exactly the contract its release carries |
| Many installs never upgrade | A 1.6 server can run for years. Its contract must stay true for that long |
| Plugins add classes | `API_VALID_CLASSES` (`Route.php:1327`) adds classes to the generic routes. A version scheme must cover them with no plugin work |
| fog-agent and FOS ship separately | They do not use the REST routes (review, claim 3 table). The REST version does not govern them |
| Four-part release numbers | `1.6.1.4620`: the fourth part is a commit count that differs per branch. A release number is not a contract version |

## Decision

### 1. Mechanism: a path prefix, `<webroot>api/v<N>/`

`/fog/api/v1/host/list` is the versioned spelling of `/fog/host/list`.
Only the major version is in the path. An additive change gets no number.

| | Path prefix | `FOG-API-Version` header | Date versions (Stripe) |
|---|---|---|---|
| Visible in a log line, a browser, a `curl` command | yes | no | no |
| A reverse proxy can send v1 to PHP and v2 to the 2.0 server | yes, by prefix | needs header routing | needs header routing |
| A request with no version | is the unversioned path: explicit | silently gets a default | silently gets a pinned date |
| Server must keep a transform per past version | no | no | **yes**, one per date |
| Plugin classes covered with no plugin work | yes | yes | yes |
| Means something on a server that never upgrades | yes | yes | no: the server knows one date |

**Path prefix wins.** Date versions work for Stripe because one operator
runs one deployment and pins each account. FOG has thousands of
deployments, each frozen at its own release, so a date only restates the
release. A header is invisible in logs and needs proxy work to route.

`api/` is a real directory in the webroot. `api/v1/...` is not, so the
existing rewrite rule already sends it to `api/index.php`. **No installer
change is needed.** The router strips `api/v1/` after the webroot and
dispatches the remainder through the same route table.

`/fog/api/v1/agent/v1/...` answers 404. The agent channel has its own
version and does not nest.

### 2. How the unversioned routes behave

- They are **frozen**. They keep today's status codes and today's body
  keys. They can gain additive keys, as they always could.
- They get the ADR 0049 body (a superset of today's) and
  `application/json`.
- They are **not** marked deprecated in 1.x. A Deprecation header on every
  call would be noise to every existing script. **Provisional.**
- They are documented as the second entry in `servers[]`.
- A fix that narrows access, and answers with a status the route already
  documents (403, 404, 409), is not a contract break. It needs a row in the
  release notes' status-code table. Examples: the duplicate create answers
  409 (#2756), and the catch-all and site management gate answers 403 (#2748).
- Approved for 1.8 (scorecard row 62, #2927): Tom approved it as he did row
  63. `POST /storagegroup/{id}/uploadsnapinfiles` answers 409
  `resource.duplicate`, field `snapinfiles`, for a file that a snapin names in
  the same place, and writes no file of the request. The route used to
  overwrite that file and answer 204. It now uses the rule
  `POST /snapin/createwithfile` uses (row 22,
  `Snapin::fileNamedAtLocation()`).
- Approved for 1.8: Tom approved on 2026-12-16 that `PUT /{class}/join`
  answers 404 (a `<class>.not_found` body, as `edit()` sends) when a matched
  row is deleted before the join loads it. The whole request rolls back and
  nothing is written. Before, the join re-created the row, or overwrote
  another row that held the body's unique value, and answered 202 (#2929,
  scorecard row 77).
- Approved for 1.8: Tom approved on 2026-12-22 that a create, edit or bulk
  edit answers 400 `validation.invalid` (422 on v1) when the body names a list
  of links the generic routes do not write, an empty or null list included
  (#3365). Before, the routes answered 200 and wrote no link. The lists are in
  `RouteEntityWrite::$_unwrittenLists`.

### 3. What `v1` adds over the unversioned routes

| | `api/v1` | unversioned |
|---|---|---|
| Error body | ADR 0049 problem document | the same body |
| Error media type | `application/problem+json` (except `oauth/token`, which answers RFC 6749 errors; ADR 0054 D1) | `application/json` unless `Accept` asks |
| Status codes | ADR 0049 rule 7 (422, 404 for out-of-scope, no 406) | today's |
| Everything else | identical | identical |

The difference is deliberately small. v1 is the 1.x contract with its
error semantics corrected. It is not a redesign.

This table describes v1 as 1.7.1 shipped it. Section 9 (amended
2026-12-12) widens the "Everything else" row for 1.7.2.

### 4. Signaling

A reusable helper, `FOG\Router\Deprecation`, sets three headers on a
response:

- `Deprecation: @<unix-time>` (RFC 9745), the moment the item was
  deprecated;
- `Sunset: <HTTP-date>` (RFC 8594), only when a removal date is decided;
- `Link: <docs-url>; rel="deprecation"` (RFC 9745), the migration page.

The helper logs each use: the request id, the user or token name, the
remote address, the path and the deprecated item. A lab run shows which
clients still use a deprecated item with `grep 'FOG API deprecated'` on
the PHP error log.

The OpenAPI document marks a deprecated operation, parameter or property
with `deprecated: true`, and names its replacement in the description.

**There is no `/api/latest`** (amended 2026-12-26, #4020). A script on such a
path would get another contract on the day a new version is released, with no
change of its own. A client asks instead: the public `system/status` and
`system/info` answers list the versions in `apiVersions`, each with its
stability (`stable` or `preview`; other values can be added).
`ApiVersion::available()` is the list. It needs no login, but both routes
redirect instead while the API is off or a schema update waits.

### 5. Breaking versus additive

This is the table of v1. A frozen v2 has its own policy, see "The change policy
of a frozen v2".

| Additive (any 1.x release, no new version) | Breaking (needs `v2`) |
|---|---|
| A new route, class or operation | Removing or renaming a route, class or property |
| A new optional request field or query parameter | A new required request field |
| A new response key | Removing a response key, or changing its type |
| A new problem `code` | Changing an existing `code` or its status |
| A new enum value **only** where the document says the list is open | A new value in a closed enum |
| A looser validation rule | A stricter validation rule |
| A new optional header (`If-Match`, `Idempotency-Key`) | Making an optional header required |

A plugin class is covered by the same table. A plugin that renames its
own class breaks its own clients; core cannot prevent that.

### 6. Column-spelled request keys (retiring `x-fog-column`)

The review found that the REST layer never accepted a raw column name
(claim 3). A body key spelled as a column is silently dropped today. The
OpenAPI text claiming otherwise (`OpenAPI.php:289-292`) is wrong.

- **1.x, both prefixes:** a request body key that is a column name of the
  route's class, and not a property name, gets the Deprecation headers and
  a log line. The field is still ignored, as today. This finds the scripts
  that think they are writing a field.
- **1.x document:** the false sentence is corrected. `x-fog-column` stays
  as an annotation, because fog-sdk reads it to build PowerShell parameter
  aliases (fog-sdk `spec/tools/Build-FogApiSpec.ps1:242`). Its description
  says it is informational.
- **v2** (amended 2026-12-22, above)**:** `x-fog-column` is absent. A body key that is not a property
  answers 422 `validation.unknown_field`.
- **The PHP model layer keeps both spellings.** Plugins call
  `$host->get('hostName')` in-process. That is the plugin ABI, not the
  REST contract, and v2 does not change it.

### 7. The OpenAPI document

- `info.version` is the contract version, `1.0.0`. It changes in the
  minor part on an additive change, and in the major part only with a new
  prefix.
- `info.x-fog-version` carries the FOG release, which used to be in
  `info.version`.
- `servers[0]` is `<webroot>api/v1`. `servers[1]` is the bare webroot,
  described as the frozen unversioned contract. A generator uses
  `servers[0]`, so a newly generated client targets v1.
- Amended 2026-12-14 (1.7.2): the v1 document is OpenAPI 3.1.0. A dialect
  change is allowed here because section 9 leaves v1 unfrozen until
  1.7.2. The unversioned document stays 3.0.3, because it is frozen. One pass,
  `OpenAPI::_to31()`, respells the generator's 3.0 output for v1 only. The
  v1 `info.version` is `1.1.0`: the additions are the 3.1 dialect, a
  top-level `webhooks` (ADR 0051 Decision 6) and request examples. The
  API Documentation page keeps rendering the unversioned document.

- Amended for #3224: the API Documentation page offers both API versions
  through Swagger UI's definition selector and defaults to API v1. The
  selector switches contracts and the server URL used by Try it out.
  The page renders v1 using an OpenAPI 3.0.3 representation at
  `<webroot>api/v1/system/openapi/ui` from the same generator to avoid
  the 3.1 resolver cost. The UI links the
  canonical OpenAPI 3.1.0 document, which includes webhook definitions.
  The canonical v1 document and the frozen unversioned document retain
  their formats and URLs. See [API Documentation](../development/api-documentation.md)
  for browser integration and verification.

### 8. The 2.0 stance

Superseded 2026-12-22. See "v2 ships in the PHP server" above. The text below
is the record of the first decision.

The 2.0 server (Node.js) serves `/api/v2` natively. **It also serves
`/api/v1` for the generic class routes and task create and cancel.** It
does not serve the unversioned routes.

| Option | Integrator cost | 2.0 cost |
|---|---|---|
| **2.0 serves v1 (subset)** | One client works against 1.x and 2.0 during the move | A translation layer: the v1 page envelope, `expand`, `pluginItems`, ADR 0049 bodies, property names |
| v1 is the 1.x contract only | Every integrator ships two clients at the moment of upgrade | None |

The translation layer is the price of an upgrade that does not break
every integration on the same day. It is tested by replaying the 1.x
OpenAPI document's operations against 2.0 (a conformance suite like
`tests/openapi-conformance-checker.test.php`). Plugin classes and the
`system/*` internals are excluded. **Provisional;** the cost of the layer
must be sized against the 2.0 model before it is accepted.

### 9. v1 also carries the data-layer corrections, then freezes (amended 2026-12-12)

**Decision.** 1.7.2 changes the v1 response and request shapes listed
below. The unversioned routes do not change. From 1.7.2 on, v1 is frozen
under the section 5 rules, the same as the unversioned routes.

| Item | v1 from 1.7.2 | Unversioned |
|---|---|---|
| Timestamp out | RFC 3339 in UTC with `Z`, for example `2026-12-12T14:03:00Z` | `Y-m-d H:i:s`, no zone |
| Timestamp stored before the UTC boundary | Converted from the install zone through `StorageEpoch`. A value whose zone is not known is never guessed | unchanged |
| Timestamp in | Must carry a zone (`Z` or `+hh:mm`). A naive value is 422, with the field named in `errors[]` | unchanged |
| Boolean | JSON `true` or `false`, chosen by the column type: `tinyint(1)` and `enum('0','1')` | `"0"`, `"1"`, `0` or `1`, as today |
| Absent value | `null` for a missing date, id or optional string. Never `""` and never `0000-00-00 00:00:00` | unchanged |
| Integer column | A JSON number, on every PHP version and driver. A value past `PHP_INT_MAX` stays text | The driver decides: PHP 7.4 sends text, and a zerofill column (`task.pct`) is `"0000000050"` |
| `GET /system/userprefs`, no preference | `"prefs": {}` | `"prefs": []` |
| Multicast session, single GET, no image or a missing image | `"image": ""`, as the list sends | An Image object with every field null |
| List envelope | `{"data": [...], "page": {"start", "length", "returned"}, "links": {"next", "prev"}}` | unchanged, with `DT_RowId`, `_lang` and `recordsTotal` |
| Create | `201 Created` with `Location: <webroot>api/v1/<class>/<id>` | `200`, no `Location` |
| Task create handle (`POST /{class}/{id}/task`) | `201` with `{"tasks": [{"id", "url"}]}` and `Location: <webroot>api/v1/task/<id>` when it made one task. No task made: `200` and `{"tasks": []}` | `200` and the placeholder body, as before. A client reads the ids from the task list |
| PATCH (`/{class}/{id}`, `/update`, `/edit`) | The same route as PUT: one handler, one route name, one permission | The same. It is an addition, so no existing request changes |
| OpenAPI | Its own v1 schemas for these shapes | Its current schemas, plus the `patch` operation and the task note below |

**Why now, and why on v1.**

- Each item is a breaking change under the section 5 table: a value
  changes type, or a key is removed. The only other home for it is `v2`.
- v1 shipped in 1.7.1 on 2026-12-11. No consumer is known.
  fog-sdk was last generated on 2026-08-29, before v1 existed. FogApi
  calls the unversioned routes. The cost of the change grows with each
  consumer, and the count is zero today.
- Without this change, a client written against v1 in 1.x must convert
  every timestamp, boolean and empty string itself, and must strip the
  DataTables keys. A generated client fails first: the document declares
  `format: date-time`, and a value with no zone is not valid RFC 3339.
- Section 8 committed 2.0 to serve v1 (superseded 2026-12-22). The corrected shapes are the ones a
  new server emits with no extra work. The translation layer then maps
  less. (Judgment, not measured: the 2.0 model is not sized yet.)

**The cost.** A client that a person wrote against v1 between 1.7.1 and
1.7.2 breaks. The 1.7.2 release notes carry a table of every changed
shape. This is the only time v1 changes in a breaking way.

**What does not change.**

- The unversioned routes keep every status code, value type and key
  (section 2).
- `/agent/v1/*` is not part of this. It has its own contract.
- The web UI does not call v1. A UI change is not part of this.
- `info.version` stays `1.0.0`. v1 had no consumer to signal to. From
  1.7.2 on, an additive change moves the minor part, as section 7 says.

**Decisions taken in the build (2026-12-12).** The table above fixes the
shapes. The build fixed these points.

- **Scope (P3-1).** Only entity lists and entity bodies are shaped. The
  entity body is a single GET and the body after a create or an update. An
  entity list is `list`, `/{class}/search/{item}`, `/{class}/current` and
  `/pendingmacs`. The last three get the shape but not `sort`, `fields` or
  `cursor`. The `count`, `names`, `ids` and `unisearch` routes and
  `system/*` keep the 1.x bodies. (Amended 2026-12-14: names, ids, unisearch
  and `system/savedfilters` now type their values. See the amendment at the top.)
  One choke point, `Route::printer()`, shapes a body.
  It shapes only a v1 request, a status below 400, and a route that armed
  it.
- **Time zones (P3-3).** A TIMESTAMP is UTC once the UTC boundary exists.
  Until then the server reads it in the storage zone. A DATETIME before the
  boundary is in the prior install zone. A DATETIME at or after
  `boundary + max(0, prior offset)` is UTC. The window
  `[boundary, boundary + max(0, prior offset))` is unknowable, because both
  readings are possible. The prior offset is the larger of the offset at the
  boundary and the offset one day before it. A zone at or west of UTC has no
  window. v1 answers `null` for a value in the window. A broken
  `storageEpoch` row, with no boundary or no prior zone, also answers `null`
  for every DATETIME.
- **Nested objects (P3-4).** An `expand` object is shaped by its own class.
  `pluginItems` is not shaped. It keeps the raw 1.x values.
- **Cursor mode (P3-5).** `page.start` is `null`. `links` carry the cursor
  URLs.
- **Inbound values (P3-7).** A datetime in a create or update body must carry
  a zone. The server stores it in the storage zone. A naive value is 422. A
  JSON boolean in a boolean column is stored as 1 or 0.
- **Filter operands (P3-8).** A v1 filter operand on a datetime column needs
  a zone, for `=` and `IN` as well as for the operators. A naive operand is
  422. An empty datetime operand is 422. A `date` column takes `YYYY-MM-DD`.
- **Idempotency.** On v1 and v2 the request fingerprint carries the version. A key
  reused across the unversioned prefix and v1 is 422
  `idempotency.key_reused`. An unversioned fingerprint carries no version. Every
  fingerprint covers the access of the caller (amended 2026-12-28, #4143). A
  replay of a create rebuilds `Location`.
- **OpenAPI (P3-9).** The server serves two documents. The one under
  `/api/v1` has the v1 server only and the v1 schemas. It types a boolean
  column as `boolean`, and a datetime column as a nullable `date-time`. It
  documents the page as `{data, page, links}`, and a create as 201 with
  `Location`. The unversioned document has the bare base as its only server.
  Its paths and schemas do not change. One generator builds both, with one
  v1 flag.
- **Integer cast (contract walk).** Every v1 integer column is a JSON number.
  `V1Shape::value()` casts a string of digits to an int when the value
  round-trips, and leaves a value past `PHP_INT_MAX` as text. Evidence: the
  contract walk (`tests/openapi-contract-v1.test.php`) found the divergence in
  CI. PHP 7.4 and PHP 8.3 differ in what the driver returns for an integer
  column, and a zerofill column such as `task.pct` is padded text
  (`"0000000050"`) on one of them. A document that says `integer` could not be
  true on both. The unversioned routes are frozen, so their document says `pct` is a
  padded string or a number (`oneOf`), and the route is unchanged.
- **`GET /system/userprefs` (contract walk).** v1 sends `"prefs": {}` for a user
  with no preference. PHP encodes an empty map as `[]`, and the document says
  the key is an object. Unversioned keeps `[]`, and its document lists both.
- **Multicast session `image` (contract walk).** v1 sends `""` on a single GET
  when the session has no image, or when the image row does not exist. The test
  is whether the embedded image exists (its id), not what the session's image id
  says. The list already sent `""`. Unversioned keeps the embedded Image with
  every field null, and its document lists that arm.

**Decisions taken in the build, phase 4 (2026-12-12).**

- **PATCH (P4-1, P4-2).** PATCH is registered on the same paths as PUT, with
  the same handler (`Route::edit()`) and the same route name (`update`).
  Authorization keys on the route name, so PATCH needs the `edit` permission
  and the token scope that PUT needs. One check covers both verbs. A class
  that is read-and-delete-only answers 405 to PATCH, as to PUT. `Allow` lists
  PATCH where it lists PUT. `If-Match`, `412` and the object lock are the same
  code path. PUT does not read `Idempotency-Key`, so PATCH does not either.
  The impersonation gate keys on the route name, so a span refuses PATCH where
  it refuses PUT. PATCH is not added to `/join`.
- **PUT stays partial (P4-3).** On 1.x a PUT is also a partial update. That is
  a known deviation from RFC 9110. PATCH is the verb to use for it. PUT keeps
  its behavior, because a change would break every client that sends one.
  The OpenAPI document says so on both operations.
- **Task create handle (P4-5).** On v1 the answer is `201` and
  `{"tasks": [{"id": N, "url": "<webroot>api/v1/task/N"}, ...]}`, one entry
  for each task made. `Location` names the task only when exactly one was made.
  A group deploy lists every task. A multicast lists the task of every host in
  every session. A request that makes no task still succeeds, as it does
  unversioned. A group Wake-up is the case. The answer is `200` and an empty
  `tasks`, because no other status exists for it today. A snapin task on a
  host that already holds a task converts that task and makes none. The
  server reads the host's task id before the call. When the id after the call
  is the same, the answer is `200` with that task in `tasks` and no
  `Location`: the handle stays useful, but nothing was created. A new id is a
  `201`. The ids come from `Host`'s `task` relation, the `sessions` of a
  multicast group deploy, or the exact `ids` of the batch insert.
- **Exact batch ids (P4-5).** `insertBatch()` returns an `ids` key beside the
  first id and the row count, so `list($first, $rows)` callers still work.
  Each chunk's rows are one multi-row INSERT, which InnoDB numbers
  `first + k * auto_increment_increment`. The step is read once from the same
  connection, and every chunk's ids are kept. `Group::_createSnapinTasking()`
  and `MulticastSession::createForHosts()` used `range(first, first + rows)`.
  That was wrong across chunks and with a step above 1, so they use `ids`
  now. This fixes a released bug: a snapin job id or a multicast task id could
  point at the wrong row.
- **Task create, unversioned (P4-4).** The answer stays `200` and the
  placeholder body. Ids in that body change its type from a placeholder to an
  object. That is a breaking change under section 5, so it needs v2. A client
  on the unversioned prefix reads the id from the task list, as before.
- **Replay (P4-6).** A replay of a v1 task create with the same
  `Idempotency-Key` sends the stored body and rebuilds `Location` when the body
  holds exactly one task.
- **Polling (P4-7).** `GET /task/{id}` returns `stateID`, `state` (with its
  name), `pct`, `percent`, `bpm`, `timeElapsed`, `timeRemaining`,
  `dataCopied` and `dataTotal`, on both prefixes. No field was missing, so none
  was added.

**A status-change exception on the unversioned prefix: a duplicate create
(2026-12-12, #2756).** Section 2 freezes the unversioned status codes. One
response changes in 1.7.2, with Tom's approval of 2026-12-12: a create that
hits a unique key. Before, `Route::create()` ran INSERT ... ON DUPLICATE KEY
UPDATE, so the create replaced the stored row and answered 200 (an image type
sent with a taken `type`), or the update changed nothing and the save answered
a bare 500. Both are data loss or a wrong answer, not a contract worth
keeping. Both prefixes now answer 409 with the problem code `resource.duplicate`,
the clashing fields in `errors[]`, and nothing written. The name check keeps
its own answer, 409 `request.conflict`. Evidence: `tests/api-duplicate-create-409-db.test.php`
runs the imagetype case through the real router on both prefixes, and
`tests/duplicate-key-model-db.test.php` covers every unique key of every REST
class. Updates keep their path: an update onto a taken unique value still
answers 500 (scorecard gap 19). Two outcomes change with it, with no status,
key, type or envelope change: an import row that hits a non-name unique key is
now a per-row failure in the 202 warning (it overwrote the row and counted as a
success), and the web UI Add pages show their own failure message ('Add X
failed!', or 'Database Update Failed' on the storage group and sync path pages)
with the field names as a 400 (they overwrote the row). The update sentence
above is amended: see "Amended 2026-12-14" at the top of this record.

**A second status change on the same code: a host write with a MAC another host
owns (2026-12-13, #2763).** Tom approved it on 2026-12-13. `POST /host`, `PUT` or
`PATCH /host/{id}` and `PUT /host/join` treated a MAC that another host owned in
two ways. A MAC in an extra `macs` entry moved to the host being written (an
upsert on the unique `hmMAC`) with a 200. A MAC in `mac`, `primac` or the first
`macs` entry was refused with a 406 whose text named the MAC and the owning host.
Both prefixes now answer 409 `resource.duplicate` for all of them, with the field
that carried the MAC in `errors[]` (`mac`, `primac` or `macs` on a create;
`primac` or `macs` on an edit, which takes no body `mac`; only `macs` on the
join), and nothing written. A MAC the host already owns is not refused. A MAC
belongs to one host, so `PUT /host/join` with `macs` for more than one id also
answers 409. The non-REST writers (agent enrollment, client registration, boot
registration, CSV import, `addPendMAC`) still move an owned additional MAC. Their
primary MAC already goes through `Host::addPriMAC`, which refuses it (scorecard
gap 45). Tom approved a second behavior change on 2026-12-14: `PUT`/`PATCH
/host/{id}` with `primac` set to one of the host's own additional MACs now swaps
the primary and answers 200, on both prefixes. It used to answer 406 after the
writes and leave the host with no primary MAC. A narrow race between two concurrent writes remains:
the unique index is the last guard and its upsert is unchanged.

**Frozen from 1.7.2.** After 1.7.2 ships, a breaking change to v1 needs
`v2`. The section 5 table governs both prefixes from that release.

### 10. Additive query features (1.7.2)

Four query features reach both prefixes: `sort`, `fields`, filter operators
and `cursor`. They are additive under section 5.

- Each feature adds only new query parameters, new error codes, or new envelope
  keys.
- The envelope keys `nextCursor` and `prevCursor` appear only when the request
  sends `cursor`. An offset response keeps its keys.
- The new error codes are `validation.unknown_field` and `validation.invalid`.
- The unversioned routes answer 400 for a `validation.*` error. `/api/v1`
  answers 422, by ADR 0049 rule 7.

**One result changes.** A filter `k[op]=v` used to mean `k IN (v)`. PHP's
`parse_str` read the bracket as an array key by accident. The server now reads
`op` as an operator. A client that sent such a key now gets a different result
or a 400 `validation.invalid`.

**Masked values are not queryable.** None of the four features can sort,
filter, count or page on a masked value. A client cannot sort on a setting
`value`. A filter or a search on `value` never matches a masked value. These
are the fixes of #2740 and #2741.

## Consequences

- An integrator can target `api/v1` now and get stable error semantics.
- Existing scripts see no change of status or key.
- The router carries one prefix strip. The route table is not duplicated.
- The pagination links (`nextUrl` and the rest) keep the prefix the
  request arrived on.
- fog-sdk regenerated from the new document targets `api/v1` by default.
  Its error model gains `code`, `instance` and `errors`.

## Alternatives rejected

- **A version header.** Invisible in logs; needs proxy configuration to
  route to 2.0.
- **Date versions.** Need one operator who keeps every past transform.
  FOG has no such operator.
- **`/fog/v1/` with no `api/` segment.** Shorter, but `api/` names the
  surface, and one prefix is easy to proxy.
- **Deprecate the unversioned routes now.** Every existing call would
  carry a warning that its author cannot act on until v1 has been out for
  a release.

## Open questions

| Question | Provisional call |
|---|---|
| When do the unversioned routes get a `Deprecation` header? | ~~With the first 2.0 beta, never in 1.x~~ Answered 2026-12-21 (#3216): now, on every scheme, with no Sunset |
| Does 2.0 serve v1? | ~~Yes, the generic classes and task create and cancel; size it first~~ Withdrawn 2026-12-22: v2 is a PHP API version, and v1 stays beside it |
| `info.version` 1.0.0, or start at the FOG minor (1.6.0)? | 1.0.0: the contract and the release move independently |
| Should `servers[0]` be v1, which moves regenerated fog-sdk clients to the new status codes? | Yes. fog-sdk is for new integrations |
| Does v2 reject unknown body keys, or only column-spelled ones? | All unknown keys, 422 |
