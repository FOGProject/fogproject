# Peer-backed agent enrollment

Independent FOG servers can use a directed Remote FOG Servers pairing to accept a source server's current approval of a device key. Each server keeps its own database, Agent CA, device certificate, host mapping and seat. The feature starts disabled on existing and new pairings.

## Configure one direction

1. Establish the native HTTPS pairing and verify the peer's web key pin. Configure the receiving server's Remote FOG Servers entry for the source using the native encrypted credential store.
2. On the source, issue a dedicated API bearer with the explicit `agentpeer.read` permission. Give its owner access only to the hosts that this recipient should be able to enroll. Enter that token's ID in **Local API token ID issued to this server for agent approval checks** on the recipient's entry in Remote FOG Servers. An unrestricted token scope alone does not grant this ability.
3. Use that bearer for the receiver's connection to the source. Enable **Use this server for agent enrollment approval** on the receiver's entry for the source. The source does not need to enable pulling in the reverse direction.
4. Ensure the receiving server already has a locally registered, non-pending host for the device. Windows enrollment still uses native Directory Identity checks. Approve an initial request on the source through a native local enrollment procedure.

Repeat the configuration for each authorized source. The receiver checks the enabled pairs in pairing-ID order and stops at the first positive live approval. Each source independently approves the same device key and platform. An unavailable source or a source with no approval leaves the next configured source eligible. The audit identifies the single source whose evidence B used. Re-evaluate the configuration when replacing a URL, pin or token. Disable pulling or clear the source's incoming token binding to stop future transfers. To invalidate a certificate already issued by the receiving server, remove its local Agent seat.

## Decisions and audit

The receiver verifies proof of possession in the CSR. It sends its paired peer a fresh nonce, key fingerprint and platform. The source exposes approval only when the exact key still has an active, unexpired seat and a locally issued enrollment in the token owner's site scope. A peer-issued enrollment cannot be used as evidence for another server. The source matches the answer by device key and platform (OS). The receiver maps the key to a host with its own host identity resolution, not the source's. A source approval made by an administrator, an enrollment token or a deploy counts. A peer-backed approval never counts, so approvals do not chain between servers. Each positive answer writes one audit row on the source. It names the pairing, the token's user, the enrollment and the host. A failed audit write does not change the answer. The design decision is in DECISIONS 2026-12-18 and in issue #3089 (comments 7847756185 and 7849367227). The receiver checks the response against the current request, applies local identity and seat rules, signs with its own Agent CA, and records the configured source name and pairing ID in its enrollment audit.

Local deny and seat removal take precedence for peer-backed enrollment. A request remains in native Pending when there is no usable positive approval. Each HTTPS attempt has a two-second cap within a four-second lookup budget. DNS resolution uses the ordinary system resolver. Peers do not exchange certificates, private keys or seats. An unavailable source has no effect on existing local seats.

## Revocation boundary

A source revocation committed before lookup prevents approval. A source revocation committed after lookup can overlap local issuance. The receiver binds the evidence to one live request, limits the network request and local evidence lifetime, and rechecks local state inside its issuance transaction. Independent databases have no shared commit. Revoke a seat on the server that issued it when immediate local withdrawal is required.

## Migration and rollback

The named schema step `gh3089-peer-enrollment-approval` adds a disabled-by-default pull flag and an optional unique inbound bearer binding to each Remote FOG Servers row. Deleting the bound token clears that binding and preserves the pairing. The native schema upgrader applies the step. No existing approvals, keys or tokens are migrated. Disable pulling and clear the inbound bindings before reverting the code. Review peer-issued seats locally and revoke them where required.
