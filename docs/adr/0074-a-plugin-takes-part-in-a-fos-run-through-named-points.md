# A plugin takes part in a FOS run through named points

## Status

proposed, for 1.10 (#4462)

## Context

A plugin needs two things from a FOS run that FOG cannot give it today:

- **To decide.** A plugin wants to refuse an imaging task before a disk is
  written, or ask the person at the computer for a value first. The hooks at
  the check-in can change the storage node, but they cannot refuse or ask.
- **To run its own script.** A plugin wants a script of its own to run in FOS,
  at a known moment and in a known order.

What exists:

- A task boot checks in with the FOG server before it images. FOS waits for the
  answer `##@GO`. On a text that it does not know, it shows the text and asks
  again, with no limit.
- Some boots go on without that answer. Capone has no task and no check-in. A
  firmware-verification deploy goes on after `##@VERIFY`. A multicast deploy
  with `fwfirst=mc` gets `##@GO` for its firmware step before it joins. A
  hostless boot with no token does not check in.
- The registration does not wait. Any answer ends its loop.
- `processEvent()` gives all listeners the same data, so a later listener can
  overwrite what an earlier one said. It catches no error.
- The script store holds two trees for each storage group (ADR 0047). FOS
  fetches them from the FOG server and checks each file. `fog.postinit` runs at
  the start of a boot, and `fog.postdownload` runs after a deploy. The order of
  the scripts is the text of these two files, which the admin writes.
- Neither moment is right for a decision. At the start, FOS has not checked in.
  After a deploy, the disk is already written.
- The Location plugin shows the cost of the old way. FOS (`fog.man.reg`) and
  core (`service/locationcheck.php`) each carry fixed code for it, also on a
  server without the plugin.

## Decision

### 1. The decision is made on the server, not in a script

A plugin declares in its manifest that it takes part in the check. At the
check-in, FOG asks each of these plugins on its own, with the host, its
inventory, the task, the image and the answers. Each returns one result:

| Result | What FOS does |
|---|---|
| allow | goes on |
| refuse, with a text | shows the text and asks again. Nothing is written |
| ask, with a question | shows the question and sends the answer with the next check-in |

- FOG does not use `processEvent()` for this. No plugin can read or change the
  result of another one. A refusal wins over a question, and a question wins
  over allow.
- A plugin that throws any `Throwable`, returns no result, or did not load
  refuses. The text names the plugin.
- Only a plugin that takes part can stop imaging, and only with its check. An
  error in another plugin, or in a page or a report of this one, stops nothing.
- Without a plugin that takes part, nothing changes.
- The check runs before every success answer of the check-in: `##@GO`,
  `##@VERIFY`, the answer for the firmware step, and the repeat of a lost
  answer. It runs before the check-in starts the task, takes a slot or joins a
  session. A refusal or a question does not change the state of the task.
- It covers capture, deploy and multicast tasks. A wipe and a password reset
  are not covered, because nobody asked for it. They do not wait at a refusal:
  FOS stops them after about one minute, and changes nothing.
- While a plugin takes part, FOG refuses the boots that never check in: Capone,
  and a hostless deploy with no token.
- A script that FOS runs can never give the `##@GO`. A script can be missing,
  old or changed, and the server cannot see that.

**What a refusal protects against.** It stops FOS as FOG boots it, so it
prevents a mistake. It is not a control against a person with a debug shell, a
changed FOS or changed kernel arguments, or against direct access to the share.

### 2. FOS has one question step, and it knows no plugin

The answer `##@ASK` holds an id, a text, and whether the person types the value
twice. FOS draws it and sends the answer back. A plugin needs no code in FOS for
this. Other kinds of questions wait for a plugin that needs one.

- One question at a time. FOG asks the plugins in an order that an admin can
  change.
- FOS keeps every answer of this boot, by plugin and question id, and sends all
  of them at each check-in. So a second question does not bring back the first.
- FOS reads a question and a refusal in three places: the check-in, the firmware
  step and the registration. At the registration, it waits and asks again.
- FOS sends `ask=1` when it can draw a question. Without it, FOG sends a refusal
  that says to update FOS. At the check-in, an older FOS shows that text and
  waits. At the firmware step, an older FOS tries 10 times, leaves the firmware
  out, and then gets the refusal at the check-in. A WinPE check-in gets the same
  refusal.
- Registration, full, quick and automatic, asks the same plugins with no task,
  before any write. A refusal saves no host. After the save, `HOST_REGISTER`
  gives the plugin the host and the accepted answers, and the plugin stores
  them. The check of a deploy that follows reads what the plugin stored.
- An older FOS takes any answer at the registration as the end. FOG saves no
  host, and the computer restarts.

The person at the computer is not signed in, so an answer is a claim:

- At a check-in, FOG takes an answer only with the report token or the boot
  token of the task. A registration has no token, so its answers are anonymous,
  as the registration is today.
- A plugin checks every answer at every check-in. FOG keeps no "accepted" mark
  that comes from the client.
- FOS URL-encodes an answer. FOG limits its length and how often a computer can
  answer, removes control characters, and records it in the audit log.
- FOG removes control characters and backslashes from the text of a question
  and of a refusal. It sends a question in base64, and a refusal as plain text,
  so an older FOS and WinPE can show it. The text must not name another host:
  anyone who knows a MAC address and a system UUID can read it.

### 3. A multicast session waits for all its computers

- While a plugin takes part, the sender has no `--max-wait` for the first
  stream. Today that limit starts the session without the computers that are
  missing.
- A computer that waits stays in the list with its reason.
- When all computers passed, FOG asks the plugins once more for each of them,
  directly before the sender starts. An answer can be out of date by then: a
  plugin can move an inventory number to another computer. One refusal holds the
  session, and the list shows that computer with its reason. It has to start
  again from the network, or an administrator removes it.
- An administrator can remove a computer. That cancels its task and lowers the
  count, and the sender starts again with the new count. No computer is removed
  by itself.
- A session that is joined from the boot menu has no list of computers. It waits
  for its client count.

### 4. Scripts get an ordered list with named points

| Point | When it runs | Today |
|---|---|---|
| `start` | at the start of a boot, before the check-in | `fog.postinit` |
| `ready` | after the first success answer of the check-in, before the first write (the firmware step included) and before the multicast connect | nothing |
| `deployed` | after a deploy, before the computer restarts | `fog.postdownload` |

- **The files stay on the disk of the FOG server.** The files of the admin stay
  in the script store. The files of a plugin stay in the folder of the plugin,
  and `fosscripts.php` adds the enabled ones to its listing. FOG never writes
  into `fog.postinit`, so two plugins cannot damage each other's lines, and an
  uninstall leaves nothing behind.
- **The database holds the list:** the point, the order, the owner, on or off,
  and what happens when a script fails (stop or go on). This is ADR 0042: the
  filesystem is the inventory, and the database records judgments.
- **`fog.postinit` and `fog.postdownload` are the first entries.** FOS sources
  them as before, with their secrets. An existing server runs exactly what it
  ran before.
- The order is a number that the plugin suggests and an admin can change. The
  name decides between equal numbers.
- **A script of a plugin is off until an admin with `postdownload.edit` turns it
  on.** It runs as root on every computer. FOG records its sha256 then. A plugin
  update that changes the file turns it off until an admin turns it on again.
- A script of a plugin runs as a child process. FOS gives it the host, the task,
  the point, and a command that calls `service/plugin.php` with the token. It
  gets no `FOGSECRET_*` variable. That is not a barrier: it runs as root and can
  read the files of FOS, so the approval of an admin is the control. The listing
  needs no login, so the script holds no secret.
- `ready` has its own listing, for captures and deploys. A firmware deploy that
  restarts runs it again. A multicast computer has joined its session when
  `ready` runs, so a slow or failed script delays the others. Where the sender
  still has a `--max-wait`, the session can start without that computer, and its
  disk is not written.
- An older FOS runs only the two old files.

### 5. A script calls back through one address

`service/plugin.php` takes the name of a plugin and an action, by POST only.
Core checks the token, finds the host and the task, and then calls the handler
that the plugin registered. A plugin adds no file to `service/`, and it does not
check the identity of the computer itself.

- The token is the report token of a registered host, or the boot token of a
  hostless task. A hostless task gives the handler no host.
- It works at `start` and `ready` of a boot with a task. A registration and
  Capone have no token.
- **It does not work at `deployed`.** FOS removes the report token before the
  post-download scripts on purpose (#2549), and this design keeps that. A plugin
  that needs it is a decision of its own.
- A refused token gets one answer for every cause. Only after the token check, a
  plugin that is unknown or off gets 404.
- Core limits the size of the body. A handler has no user, and it treats every
  field as a claim.
- The `/ext/` routes of ADR 0014 are not used. They know a signed-in user or
  nobody, and not a computer in a task.

## Order of the work

| Step | What it gives |
|---|---|
| 1 | the check with allow and refuse, and the reason in the task list and the API |
| 2 | `##@ASK`, in FOS and at the registration |
| 3 | the multicast session that waits, proved in a run with virtual machines |
| 4 | the script list with its page, and the point `ready` |
| 5 | `service/plugin.php` |

Steps 1 to 3 do what #4462 asks. Steps 4 and 5 are for plugins that need a
script of their own. The reason of a refusal is a new field of a task, so step 1
also changes fog-sdk.

## Alternatives rejected

| Alternative | Why rejected |
|---|---|
| A plugin writes its line into `fog.postinit` | An admin edits the same file. An uninstall must find and remove the line, and two plugins depend on each other's text. |
| The check is an ordinary hook event | A later listener can overwrite a refusal, and a listener that did not load allows the task. |
| Imaging goes on when the check of a plugin is broken | Computers that nobody checked get imaged, and nobody sees it. |
| The check is a script in FOS | The server cannot know that it ran. A changed or older FOS would skip it. |
| The scripts are rows in the database | ADR 0047 rejected it: a tree can hold files of 16 MiB, and admins add them by hand. |
| Each plugin adds its own file to `service/` | Each plugin would check the computer itself, and one mistake opens an address without a login. |

## Consequences

- A plugin that takes part and whose check is broken stops all imaging, until its
  author fixes it or someone turns it off. This is expected: the plugin is what needs the fix, and FOG does not
  work around it. The text at the computer and in the task list names it.
- A computer with nobody in front of it waits at a question. The task list says
  so.
- Capone does not work on a server where a plugin takes part in the check.
- FOS and FOG each need a release for steps 2 and 4.
