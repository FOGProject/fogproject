# Apply direct host printer assignments from a peer

1. Verify the pairing and run **Apply source export** to establish host bindings.
2. Select **Show source printers** and map each required source printer to a local printer. Review the local printer's settings when you confirm the mapping.
3. Select **Apply host printer assignments** on the peer card. Choose a bound host and select **Preview assignments**.
4. Review the local printers that would be added. If a source printer is pending, check its catalog visibility and confirm a local mapping, then open a fresh preview.
5. Select **Apply host printer assignments** in the dialog. If an association or mapping changed after preview, open a new preview before applying.

Apply adds direct non-default associations. Existing local assignments, the default printer, printer level, and client status remain intact. Applying the same selection again adds no duplicates. Removing a source assignment or unlinking a mapping does not remove a local association. Group assignments and scheduled printer Apply are outside this workflow.

## Permission and data contract

The source token needs `host.view` and the explicit `printercatalog.export` scope. The token owner also needs the catalog permission and native printer read permission. The HTTPS host export advertises `printerAssignments: 1` after the named schema step is installed. With `printerAssignments=1`, it returns in-scope direct local printer IDs and canonical host references. The assignment section carries no printer paths, configuration, defaults, or credentials. Received assignments are marked in `printerAssoc.paRemoteApplied` and excluded from subsequent exports. The new column defaults to zero for existing local rows.

The operator needs `remoteserver.edit`, `host.edit`, and `printer.view` with scope on both objects. Preview and Apply resolve the current confirmed peer, canonical host, live source catalog, and explicit local mapping. Apply checks the review token and makes the additions and audit entry in one transaction on the main server. An older peer without the capability leaves the local assignments intact.
