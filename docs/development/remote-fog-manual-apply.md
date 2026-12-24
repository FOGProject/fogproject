# Manual Remote FOG apply

The receiver reads the scoped v2 export through its confirmed Remote FOG pairing. It records the source server ID on the first successful apply and stops on a different ID. Each source object has a stable local binding. An existing host with a matching name or MAC stays unbound for review. Explicit adoption belongs to a later change.

Apply uses the existing Remote FOG edit permission and the destination create, edit, and site checks. A failed check rejects the full operation. The receiver keeps local settings and manual group memberships. When both sides changed a managed value, it preserves the local value and reports a conflict.

The membership export identifies the owning server and carries stable references for both endpoints. It includes a row only when the token can see both endpoints. The receiver keeps an unresolved edge pending.

A complete read may mark a bound object **No longer in the export of this server**. An incomplete read leaves those marks alone. The receiver keeps local objects and links. Scheduling is a separate change.

Open the confirmed pairing on **Remote FOG Servers**, choose the destination site for new records when applicable, and select **Apply source export**. The report lists source IDs for conflicts, pending memberships, and records outside the latest complete export. Existing bound records keep their destination sites. An older source can continue to serve the separate **Pull group** action.
