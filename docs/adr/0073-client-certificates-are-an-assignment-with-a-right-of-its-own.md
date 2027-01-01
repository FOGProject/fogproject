# Client certificates are an assignment with a right of its own

## Status

proposed, 2026-12-30 (#4440), for FOG 1.10. The maintainer chose a certificate store
like printers and software. The agent side is fog-agent design 0023.

## Context

An admin wants the computers to trust the CA of the organization. A snapin does that
once, without a check and without an end date. A trusted root is also a power: its
owner can read the encrypted traffic of each computer that trusts it.

## Decision

- **A certificate is an item like a printer.** A host, a group or a bundle grants it, and
  `Resolver` makes the list of a host. The agent holds the host to that list.
- **Four tables:** the certificates, the grants of hosts, the grants of groups, and one
  result for each host, system and certificate. The result has its own table, because a grant
  from a group has no host row to carry it (`PrinterSet::report()` keeps such a result only in
  the audit log). A computer with two systems has two results.
- **`bundleItems.biType` gets wider,** from `varchar(10)` to `varchar(16)`: `certificate` has 11
  characters.
- **FOG reads the kind, the names, the fingerprint and the dates from the certificate.**
  The admin gives only a name and a description. The certificate of an entry never changes.
- **An upload with a private key is refused and not stored,** also not in a log or an audit
  record.
- **The right is its own: `certificate.view`, `create`, `edit`, `delete`.** No saved role gets
  it by itself. Only full access has it at the start.
- **To change what is granted needs that right.** It is `certificate.edit`, beside the right of
  the page: to grant a certificate to a host or a group, to put one into a bundle, and to grant
  a bundle that holds one to a host, a group or a hardware model. Otherwise `bundle.edit` would
  be a way around it. To take a grant away needs the same right, because a removed CA can cut
  computers off.
- **Membership does not need it.** A computer that joins a group or matches a hardware model gets
  what that group or model grants, as with software and printers. The person with
  `certificate.edit` decided that every member gets it. The page of the certificate says so.
  Registration has no signed-in user, so another rule would stop it.
- **Only a new or a removed grant is checked.** A save that keeps or sorts grants passes. The page
  shows a bundle that the user cannot grant, with the reason. The dialog that puts a certificate
  into a bundle says that the bundle then needs this right.
- **To delete a whole host, group, bundle or hardware model needs only its own delete right,** and
  to delete a certificate only `certificate.delete`. The dialog names the certificates that go.
- **One method makes the check,** `Certificate::assertGrantable()`. Every writer calls it: the
  pages, both API versions, the association rows, the bundle items, the hardware model grants
  and the CSV import. The generic host and group bodies refuse a `certificates` list. A test
  walks each writer with a user who has every right but this one.
- **A restore from Recently Deleted is a grant too.** Without `certificate.edit`, FOG leaves out
  the certificate grants of a host or a group, their grants of a bundle that holds a certificate,
  the certificates in a bundle, and the grants of such a bundle to a hardware model. It says
  which it left out. To restore a certificate needs `certificate.create` and `certificate.edit`.
  `RecyclePolicy` learns the new item type and the new tables.
- **The site limits of printers and software apply** to the hosts and groups in a grant.
- **An error never becomes an empty or a shorter list.** When one granted certificate cannot be
  read, the server sends no block and logs why. `State` catches this for the certificates block
  only, so the tasks of the host still arrive. An empty list removes certificates.
- **A report names the ID and the SHA-256 of the certificate.** It is stored for a certificate in
  the list of the host, and for one that has a result row for that host, when both values fit.
  `removed` deletes the row. Any other `removed` or `held` report answers ok and writes only an
  audit line on the host, with the reported fingerprint. Any other status is refused with 404.
- **A delete goes to the recycle bin** and says first how many hosts lose the certificate. It is
  refused when a host or a group outside the sites of the user has it, as for printers.
- **The audit log** has each upload, grant, removal and delete, with the fingerprint.
- **It stays apart from the certificates of FOG itself.** No page or table mixes the two,
  and the menu names it "Client Certificates".

## Consequences

- The API gets a new class, also in version 1 and without a version, and a new bundle item type.
  The captured API documents and fog-sdk change in the same work.
- The Roles page says what the right allows. fog-docs gets a page, and the release notes a line.
- `Resolver::_rows()` must report a failed read of the rows first (#4457). That fix goes to
  `dev-branch` on its own, and this work starts after its merge-up. A test here makes the read
  fail and expects no block.
- FogApi keeps its own list of classes, so it needs the new class by hand.
- The renewal of a CA is a second entry. The list shows which certificates end within 60 days.

## Rejected

- **Use the right for software or printers.** A role that may add a printer must not be
  able to read encrypted traffic.
- **Store the result on the grant.** See "Four tables".
- **A `.pfx` upload.** Fog-agent design 0023, section 10.
