# Boot reports are local first and uploads require a verified device

## Status

Proposed, 2027-01-02 (#4664), for FOG 1.10. The maintainer assigned ADR 0088 and approved the scope below. The artifact contract and the pre-task device proof are open for review. Core targets `working-1.10`. FOS targets `master`. [Maintainer decision](https://github.com/FOGProject/fogproject/issues/4664#issuecomment-8306826457)

## Context

A client can lose its network during FOS startup, before registration or any task. FOS #404 already supplies `mode=bootdiag`, an in-memory report, local text display, and an operator-selected USB export. FOS #403 supplies a separate experimental x64 diagnostic kernel and a panic QR code on supported graphics paths. A panic or hang before userspace may leave only screen or QR evidence. The experimental diagnostic kernel is outside the normal release and promotion path. Core has native menu, kernel and init management, boot-file distribution, authorization, audit, and retention. The report can be useful before Core can identify the originating device. [FOS #402](https://github.com/FOGProject/fos/issues/402) · [FOS #403](https://github.com/FOGProject/fos/pull/403) · [FOS #404](https://github.com/FOGProject/fos/pull/404)

## Decision

### One native boot entry

Add one “Boot report” entry for registered and unregistered clients through native iPXE Menu Management. Preserve menu visibility and task precedence. Administrators select a diagnostic default kernel, with an optional diagnostic-only host override, using the existing Kernel Management catalog and selectors. Resolve the associated init through the qualified pair record. The entry is available only when the installed pair is positively eligible for the architecture, local boot source, and trust policy. Missing or invalid selections get an explicit diagnostic in management. Normal and debug boots retain their existing files, arguments, and access rules. Never fall back to an unsigned kernel under Secure Boot.

Emit a diagnosis-specific command line, including `mode=bootdiag` and verbose output. Exclude inherited host, model, and global free-form arguments and all task credentials or SSH keys. Reuse the existing FOS collector, view, and safe restart path. A loaded FOS can display the report and export it safely without a network or verified identity. Downloading the initial PXE boot files still requires a working boot path. Panic QR is local evidence and may contain private data. Qualify runtime options such as SysRq for the unattended diagnostic profile.

### Proposed artifact contract

Use the existing release, verification, installation, and site boot-file records. Publish a machine-readable bootdiag capability for the exact kernel and init pair, with architecture, artifact identities and digests, and supported diagnostic capabilities. Bind that declaration to existing verified release metadata or to an explicit administrator qualification of exact locally installed bytes through the same catalog. A local re-signing step changes the installed artifact identity and must preserve a verified link to the original bytes and record the signed output that is actually served. Prefer authoring the capability in the FOS build that proves it, then consuming it in Core's normal channel/import path. Experimental artifacts require explicit selection. Presence of files, a filename suffix, a kernel signature alone, or a release version alone cannot establish compatibility.

When rendering the entry, resolve the selected catalog pair and check native architecture, availability, served-byte status, and applicable Secure Boot eligibility. Invalidate the qualification when either installed artifact changes or the source can no longer prove its bytes. ADR 0058 supplies the site mirror boundary. Check kernel signature and init/boot-context provenance separately. Decide with the maintainer which release metadata can carry the capability and which signed or locally qualified pairs the first version can offer.

### USB stays independent of upload

Keep the existing collector and narrowly harden its USB save path. A USB transport label or a model string is insufficient evidence that a drive is external. Refuse ambiguous destinations, including internal drives behind USB bridges. Recheck drive and partition identity, relationship, and eligibility immediately before opening or mounting the selected device. If the selected object cannot be bound to the object opened, refuse. Keep the screen report available. No writes or mounts with write side effects on internal media, RAID assembly, formatting, repair, overwrite, firmware persistence, shell access, or task continuation. Qualify this gate before enabling USB save through the native entry.

### Upload requires proof

Provide an explicit “Send to FOG” action, off by default. Accept only a verified device over server-authenticated HTTPS to the authorized local FOG origin. Missing, invalid, expired, or out-of-scope proof causes refusal. HTTP-only installations and clients without a pre-task credential keep local diagnostics and have no report upload. Use the native `fog.curl --strict` path for server verification. Its strict switch rejects insecure TLS fallback but does not enforce the URL scheme. Require HTTPS and the authorized origin before requests, prohibit redirects for this operation, and do not treat the wrapper's redirect-following compatibility probe as evidence of the final origin. A pin received in boot parameters is usable only with trusted provenance for the origin and boot context. Secure Boot verifies eligible boot components and does not by itself authenticate the client or every boot parameter.

The current tree establishes no generally available device credential that is both usable by transient FOS before a task and authorized for this report. Native agent client certificates show how possession and host mapping can work, but the installed agent's private key is not available in a clean FOS boot. Do not copy it or mount the installed OS to obtain it. The maintenance boot proof and FOS report tokens show how Core binds and consumes grants, but depend on an already authorized maintenance or regular task. An iPXE sign-in authenticates an operator. Waiting Room admission, MAC and SMBIOS facts, and shared-adapter rules do not prove device possession. Keep upload unavailable until a native pre-task credential path is approved and qualified. This decision adds no PKI.

If an existing FOS-accessible, per-device credential is identified, prefer its native possession check and host mapping. Require fresh server-side submission state scoped to this diagnostic operation, canonical host, authorized receiving site, server origin and boot session. Bind it to the report contract and exact submitted payload and expire it promptly. At acceptance revalidate credential status, host/site membership, and proof binding. Consume submission state and reserve quota atomically with the report write. An authenticated retry of the same accepted submission can recover the same opaque receipt within a bounded window. A changed body, wrong scope, revoked credential, or reuse after expiry is refused. Hold no reusable secret in the kernel command line, report, receipt, URLs, or logs. Review the exact issuer, trust provenance, boot availability, renewal and revocation behavior, and replay boundary before enabling upload.

### Inbox, limits, and lifecycle

Use one report operation on the existing FOG web service and the native router by concern. Use separate read and delete permissions through the native registry, with settings restricted separately. Apply receiving-site scope and current host visibility consistently to lists, filters, counts, detail, download, and deletion, including direct IDs. A move must not make old reports visible to the destination site. Restrict detached records to full administrators or purge them according to an explicit foreign key policy. Never derive attribution or scope from the submitted text or headers.

Use a dedicated site-local record with server-generated ID, proof-derived host and site, receipt and expiry times, contract version, byte count and accepted content. Do not put reports in inventory, host exports, replication, task outputs, or public paths. Initial limits are 64 KiB per upload, seven days of retention, and 64 MiB or 1,000 reports per server, whichever fills first. Bound request bytes, time, concurrency and rate, including per-device and aggregate limits. Reuse native limiter primitives where they cover the route. Apply count and byte quotas atomically, refuse at capacity, and keep existing reports. Use the existing retention runner for bounded cleanup. Hide expired reports immediately and release quota exactly once on deletion. Preserve bounded retry metadata without retaining deleted report contents. Qualify concurrent writes, retries, expiry, and failure recovery.

Use a versioned, bounded, privacy-reviewed profile of diagnostics derived from the existing collector. Strip credentials, addresses and unique identifiers, reject unknown or excessive fields, and keep raw boot command lines and console dumps out of the initial upload. Treat the body as untrusted even after device verification. Render escaped text, make downloads plain-text attachments with generated filenames, and prevent shared caching and MIME sniffing. Audit admission, bounded refusals, access, deletion, sweeps and configuration without logging report contents or credentials. FOG never forwards reports to third parties.

## Alternatives considered

- **Unverified HTTP uploads.** Rejected for the first version. A smaller report and quotas cannot establish device identity or authenticated transport.
- **Use a task, live console buffer, or debug SSH.** #4012 and #4685 address running tasks. A Boot report precedes any such task. #4589, #4635, and #4574 keep their own argument, admission, and matching rules.
- **Identify an artifact by name or introduce a second catalog.** A name cannot qualify a pair and an additional catalog can diverge from the bytes that native boot serves.
- **Netconsole, firmware persistence, or a dedicated report listener.** A network-failure report must work offline. Firmware writes and another listener add risk without solving pre-task identity.

## Compatibility and delivery

Older FOS remains supported for its existing tasks. Core cannot offer an init that lacks positive bootdiag capability. FOS with #404 can use a qualified pair for local reporting before any sender exists. New FOS on an older server or a server with upload disabled stays local. A site can operate independently of other sites and internet access after staging its artifacts. The diagnostic default does not replace the default for normal boots.

1. Review ADR 0088.
2. Add the native entry and compatible artifact selection. Gate USB save on the next phase.
3. Harden the existing FOS USB save path and qualify offline display and export.
4. Build the Core inbox, policy, disabled ingest, and retention using the agreed report contract.
5. Add authenticated FOS upload only after the native-device proof gap and strict transport are resolved.
6. Qualify both components together and complete a separate Access Review before merging upload. Keep physical qualification in its own plan.
