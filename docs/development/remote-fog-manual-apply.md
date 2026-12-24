# Manual Remote FOG apply

The receiver reads the scoped v2 export through its confirmed Remote FOG pairing. It records the source server ID on the first successful apply and stops on a different ID. Each source object has a stable local binding. An existing host with a matching name or MAC stays unbound for review. Explicit adoption belongs to a later change.

Deleting the pairing deletes the recorded server ID. The bindings stay, because they belong to the server ID and not to the pairing. When the same server is paired again, apply finds its objects again. Two pairings cannot use one server ID at the same time.

Apply uses the existing Remote FOG edit permission and the destination create, edit, and site checks. A failed check rejects the full operation. A new record goes to the chosen site. With no choice, the rule of **Pull group** applies: a user with one site gets that site, a user of the catch-all site or with full access gets no site, and a user with several sites must choose. An existing record needs to be in the sites of the user. A missing record outside those sites is skipped and is not in the report.

The receiver keeps local settings and manual group memberships. When both sides changed a managed value, it preserves the local value and reports a conflict. A newer inventory report replaces the stored one as a whole. The exception is a field that a person changed since the last apply: it is a conflict, and the inventory stays as it is.

A record that this server cannot store is a conflict with the names of its fields, and the other records are applied. This covers a name with outer whitespace, a text that is too long or outside the character set of the database, a wrong MAC address, and a time that is wrong or more than one day ahead. A wrong page, a wrong owner, or a different server ID stops everything. A read of the whole export that takes longer than ten minutes stops too, and nothing is applied.

The membership export identifies the owning server and carries stable references for both endpoints. It includes a row only when the token can see both endpoints. The receiver applies a membership only when both references have the server ID of the source. Any other membership stays pending, and so does one whose host or group is not here yet. The report shows both references.

A complete read may mark a bound object **No longer in the export of this server**. An incomplete read leaves those marks alone. The receiver keeps local objects and links. Scheduling is a separate change.

Open the confirmed and enabled pairing on **Remote FOG Servers**, choose the destination site for new records when applicable, and select **Apply source export**. The report lists source IDs for conflicts, pending memberships, and records outside the latest complete export. Existing bound records keep their destination sites. An older source can continue to serve the separate **Pull group** action.
