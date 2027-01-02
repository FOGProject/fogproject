# Architecture decision records

One decision per file, numbered in the order they were taken. A record is
written when a decision is **hard to reverse**, **surprising without context**,
and **the result of a real trade-off** — if any of the three is missing, the
reasoning belongs in a comment beside the code instead.

This index exists because forty-two records with no way in is forty-two records
nobody reads. GH-1684 asked a question ADR 0040 had already answered and
rejected by name; that is the failure mode a list of titles prevents.

**Amendments are part of the record.** Several ADRs here carry a
`## Amended <date>` section that narrows or reverses something in the body
below it — 0036 and 0040 both do. Read the amendments first; the body is what
was decided originally, not necessarily what stands.

Status is summarized here and stated in full in each file.

| # | Decision | Status |
|---|---|---|
| 0001 | [Group association state is a derived tri-state; modules count only *enabled* hosts](0001-group-association-state.md) | superseded |
| 0002 | [DHCP engine: detect-and-prefer Kea, fall back to ISC, never auto-switch an existing install](0002-kea-dhcp-engine-selection.md) | accepted |
| 0003 | [The settings-cache flush dir is sticky world-writable, not owned by one web user](0003-settings-cache-flush-dir-perms.md) | accepted |
| 0004 | [Server-rendered chrome is refreshed via a second fragment request, not rebuilt in-place](0004-ajax-refresh-server-chrome.md) | accepted |
| 0005 | [Role-based permissions are native; the accesscontrol plugin is retired](0005-native-rbac-retires-accesscontrol-plugin.md) | accepted |
| 0006 | [Per-object scoping is a plugin boundary layered on native RBAC](0006-site-object-scope-boundary.md) | accepted |
| 0007 | [External identity is provenance; authority comes from roles, mapped per directory group](0007-external-identity-provenance-and-directory-group-mapping.md) | accepted |
| 0008 | [The Secure Boot enrollment task type, and the narrow case it is actually for](0008-secure-boot-enrolment-task-type.md) | accepted |
| 0009 | [Plugins become installable artifacts with a lifecycle of their own](0009-plugins-become-installable-artifacts.md) | accepted |
| 0010 | [A single core daemon runs plugin-declared background work](0010-plugin-background-work.md) | accepted |
| 0011 | [Route hands results back as values, and raises instead of exiting](0011-route-result-wrappers.md) | accepted |
| 0012 | [A self-rescheduling poll guards on its own widget](0012-self-rescheduling-polls-guard-on-their-own-widget.md) | accepted |
| 0013 | [A flat `FOG\` namespace, and the reverse alias as the 1.6 plugin ABI](0013-flat-fog-namespace-and-the-reverse-alias-abi.md) | accepted |
| 0014 | [Authentication seams live in core; identity providers are plugins](0014-authentication-seams-in-core-identity-providers-as-plugins.md) | accepted |
| 0015 | [The install settings are independent keys, not one compound value](0015-install-settings-are-independent-keys.md) | accepted |
| 0016 | [iPXE enforces X.509 name constraints, rather than FOG weakening them](0016-ipxe-enforces-x509-name-constraints.md) | accepted |
| 0017 | [The hook dispatch contract](0017-hook-dispatch-contract.md) | accepted |
| 0018 | [Netboot addresses this server by the name in its certificate](0018-netboot-addresses-this-server-by-its-certificate-name.md) | accepted |
| 0019 | [Object scope is a property of the request, and it lives in the query](0019-object-scope-is-a-property-of-the-request-and-lives-in-the-query.md) | accepted |
| 0020 | [Event logs share a record shape, not a table](0020-event-logs-share-a-record-shape-not-a-table.md) | accepted, implemented |
| 0021 | [The audit trail: a header at the authorization seam, changes beside it](0021-the-audit-trail.md) | accepted, implemented |
| 0022 | [Spans and work items are different things; only one of these tables is a span](0022-spans-and-work-items.md) | accepted |
| 0023 | [Activity is a filtered view of one log; retention is a registry, not a page](0023-activity-is-a-view-and-retention-is-a-registry.md) | accepted |
| 0024 | [`.fogsettings` keys are namespaced by the subsystem that owns them](0024-fogsettings-unified-key-model.md) | accepted |
| 0025 | [One boolean encoding in `.fogsettings`, normalized on load](0025-one-boolean-encoding-normalised-on-load.md) | accepted |
| 0026 | [Retention runs in a daemon named for retention](0026-retention-runs-in-a-daemon-named-for-retention.md) | accepted |
| 0027 | [API tokens are a separate, hashed credential](0027-api-tokens-are-a-separate-hashed-credential.md) | proposed |
| 0028 | [A boolean column is `TINYINT(1)`, not `enum('0','1')`](0028-booleans-are-tinyint-not-enum.md) | accepted |
| 0029 | [The Secure Boot ledger is one observed half and one asserted half, and neither is a security control](0029-the-secure-boot-ledger-is-observed-and-asserted-and-neither-is-a-control.md) | accepted |
| 0030 | [A report is an aggregation over a window, not a grid over a table](0030-a-report-is-an-aggregation-over-a-window.md) | accepted |
| 0031 | [Referential integrity is declared in the database, not remembered in PHP](0031-referential-integrity-is-declared-in-the-database.md) | accepted, implemented |
| 0032 | [A saved filter is shared by grant, and a grant is a row per target kind](0032-a-saved-filter-is-shared-by-grant-not-by-visibility.md) | accepted, implemented |
| 0033 | [Impersonation is a second identity, not a replaced one](0033-impersonation-is-a-second-identity-not-a-replaced-one.md) | accepted, implemented |
| 0034 | [One authority decides whether a node exists](0034-one-authority-decides-whether-a-node-exists.md) | accepted, implemented |
| 0035 | [A plugin is laid out like core](0035-a-plugin-is-laid-out-like-core.md) | accepted, implemented |
| 0036 | [The web tier changes PKI through a fixed verb set, never through a path](0036-the-web-tier-changes-pki-through-a-fixed-verb-set.md) | accepted, implemented |
| 0037 | [The PKI tree lives in /etc/fog/pki, reached at its old name by a symlink](0037-the-pki-tree-lives-in-etc.md) | accepted, implemented |
| 0038 | [A group grants snapins and printers; it copies nothing](0038-a-group-grants-it-does-not-copy.md) | accepted, implemented |
| 0039 | [A booting machine is identified by its MAC first and its firmware second, and the firmware ships in log mode](0039-a-booting-machine-is-identified-by-firmware-second.md) | accepted |
| 0040 | [Certificates you bring live in /etc/fog/customizations/pki](0040-certificates-you-bring-live-in-a-customizations-tree.md) | accepted, implemented |
| 0041 | [A boot file is what its bytes say, not what its name says](0041-a-boot-file-is-what-its-bytes-say-not-what-its-name-says.md) | accepted |
| 0042 | [The filesystem is the inventory; the database records judgments about it](0042-the-filesystem-is-the-inventory-the-database-records-judgments.md) | accepted |
| 0043 | [A class is named at the call site, not fetched by string](0043-a-class-is-named-at-the-call-site-not-fetched-by-string.md) | accepted |
| 0044 | [A hostless task is authorized by a boot token](0044-a-hostless-task-is-authorized-by-a-boot-token.md) | accepted |
| 0045 | [A refused statement is always logged, and throws only inside a transaction](0045-a-refused-statement-is-always-logged-and-throws-only-in-a-transaction.md) | accepted |
| 0046 | [Content is served over HTTPS by the node that holds it](0046-content-is-served-over-https-by-the-node-that-holds-it.md) | accepted |
| 0047 | [The scripts FOS runs as root live on the FOG server](0047-the-scripts-fos-runs-as-root-live-on-the-fog-server.md) | accepted |
| 0049 | [An API error is a problem document that keeps the legacy keys](0049-an-api-error-is-a-problem-document-that-keeps-the-legacy-keys.md) | proposed |
| 0050 | [The REST API is versioned by path, and the unversioned routes are frozen](0050-the-rest-api-is-versioned-by-path-and-the-unversioned-routes-are-frozen.md) | proposed |
| 0051 | [Events are a catalog, and webhooks are a 2.0 contract](0051-events-are-a-catalog-and-webhooks-are-a-2-0-contract.md) | proposed |
| 0052 | [A token carries a subset of its owner's permissions](0052-a-token-carries-a-subset-of-its-owners-permissions.md) | proposed |
| 0053 | [FOG reports on its own job and does not manage other systems](0053-fog-reports-on-its-own-job-and-does-not-manage-other-systems.md) | accepted |
| 0054 | [Machine clients exchange a secret for a short-lived token](0054-machine-clients-exchange-a-secret-for-a-short-lived-token.md) | accepted |
| 0055 | [An independent FOG server pulls images with a scoped token](0055-an-independent-server-pulls-images-with-a-scoped-token.md) | accepted |
| 0056 | [A host gets a hardware model from rules over its inventory strings](0056-hardware-models.md) | accepted |
| 0057 | [A hardware model's firmware policy only tightens](0057-a-hardware-models-firmware-policy-only-tightens.md) | accepted |
| 0058 | [Boot files come from a site node only when the master proved its bytes](0058-boot-files-come-from-a-site-node-only-when-the-master-proved-its-bytes.md) | accepted |
| 0059 | [A storage node reports archive results with its own key](0059-a-storage-node-reports-archive-results-with-its-own-key.md) | accepted |
| 0060 | [The newest copy is the replication source](0060-the-newest-copy-is-the-replication-source.md) | accepted |
| 0061 | [A storage node changes its record only through the master](0061-a-storage-node-changes-its-record-only-through-the-master.md) | accepted |
| 0062 | [A storage node writes nothing to the database](0062-a-storage-node-writes-nothing-to-the-database.md) | accepted |
| 0063 | [A storage node reads the database through views without secrets](0063-a-storage-node-reads-the-database-through-views-without-secrets.md) | accepted |
| 0064 | [A schema step after 570 is named, and the database records each ID](0064-a-schema-step-after-570-is-named-and-the-database-records-each-id.md) | accepted |
| 0065 | [Stored credentials are sealed under a key file that the database does not hold](0065-stored-credentials-are-sealed-under-a-key-file-that-the-database-does-not-hold.md) | accepted |
| 0066 | [The API router is split into classes by concern](0066-the-api-router-is-split-into-classes-by-concern.md) | accepted |
| 0067 | [Metrics are counted at scrape time and carry no unbounded label](0067-metrics-are-counted-at-scrape-time-and-carry-no-unbounded-label.md) | accepted |
| 0068 | [The main server asks a node to switch a share that root marked](0068-the-main-server-asks-a-node-to-switch-a-share-that-root-marked.md) | accepted |
| 0069 | [The services that run as root run a copy of the code that only root can change](0069-the-services-of-root-run-a-copy-of-the-code.md) | accepted |
| 0070 | [The main server reads the storage folders of a node with a key that can only read](0070-the-main-server-reads-storage-folders-with-a-key-that-can-only-read.md) | accepted |
| 0071 | [Each image store has an ID in a file that FOG owns](0071-each-image-store-has-an-id-in-a-file-that-fog-owns.md) | accepted |
| 0072 | [A storage node copies an image that moves between its pools](0072-a-storage-node-copies-an-image-that-moves-between-its-pools.md) | accepted |
| 0073 | [Client certificates are an assignment with a right of its own](0073-client-certificates-are-an-assignment-with-a-right-of-its-own.md) | proposed |
| 0074 | [A plugin takes part in a FOS run through named points](0074-a-plugin-takes-part-in-a-fos-run-through-named-points.md) | proposed |
| 0076 | [An image store is an object, and storage nodes are attached to it](0076-an-image-store-is-an-object-and-nodes-are-attached-to-it.md) | accepted |
| 0083 | [Native notification channels reuse the FOG event outbox](0083-native-notification-channels-reuse-the-fog-event-outbox.md) ([#4058](https://github.com/FOGProject/fogproject/issues/4058)) | proposed |
