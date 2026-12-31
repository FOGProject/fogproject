<?php
/**
 * fog-agent enrollment: decides whether a key may act as a host.
 *
 * PHP version 7.4+
 *
 * @category Enrollment
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Agent;

use FOG\Audit\Audit;
use FOG\Base\FOGBase;
use FOG\Base\FOGCore;
use FOG\Base\SmbiosIdentity;
use FOG\Db\PDODB;
use FOG\Exception\DuplicateKey;
use FOG\Exception\MacTie;
use FOG\Items\AgentEnrollment;
use FOG\Items\AgentEnrollToken;
use FOG\Items\Host;
use FOG\Items\Inventory;
use FOG\Managers\HostManager;
use FOG\Net\NodeCertIssuer;
use FOG\Router\Route;
use FOG\Service\RemotePull;

/**
 * fog-agent enrollment: decides whether a key may act as a host.
 *
 * The wire contract is the agent's docs/design/protocol-v1.md. In one
 * sentence: a stranger presents a firmware identity, a MAC list and a CSR,
 * and nothing is issued until an admin clicks Approve, a valid enrollment
 * token was presented, or this server itself imaged that host recently
 * enough that the deploy counts as the approval.
 *
 * Two questions are kept apart on purpose. WHICH host is this is answered by
 * the SMBIOS tuple and the MACs, the same evidence PXE boot uses, through the
 * same resolver. IS it that host is answered by the certificate this class
 * issues, and only after one of the three approvals. The identity is
 * discoverable by anyone on the network, so it may resolve but never
 * authenticate; that is why a known host with no agent still waits for a
 * click unless a token or a deploy vouches for it -- otherwise anyone able
 * to spoof its firmware values could collect its desired state, which may
 * carry a directory-join credential.
 *
 * Signing follows nodecert.php exactly: the CSR is staged to disk and a
 * root-owned helper signs it through sudo. This class never reads a CA key
 * (ADR 0036).
 *
 * @category Enrollment
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Enrollment extends FOGBase
{
    const PROTOCOL = 1;

    const REASON_UNKNOWN = 'unknown-host';
    const REASON_KNOWN = 'known-host-no-agent';
    // The host has a seat for the request's OS: a new key for that seat.
    const REASON_REBIND = 'rebind';
    // The host has a seat, but none for the request's OS (a dual-boot
    // machine's second OS). Approving it adds a seat and keeps the others.
    const REASON_NEW_SEAT = 'new-seat';
    const REASON_CONFLICT = 'identity-conflict';
    const REASON_REISSUE = 'reissue';
    // An admin removed this key's seat (Seat::remove()). The agent still holds
    // its key and token, so its next enroll must wait for an admin's click.
    const REASON_REMOVED = 'seat-removed';
    const REASON_NO_MAC = 'no-mac';

    const VIA_TOKEN = 'token';
    const VIA_DEPLOY = 'deploy';
    const VIA_ADMIN = 'admin';

    /**
     * Seconds the agent is told to wait before repeating a pending request.
     */
    const RETRY_AFTER = 300;

    /**
     * Agent JSON key => inventory field, in SmbiosIdentity::FIELDS terms.
     *
     * @var array
     */
    const IDENTITY_MAP = [
        'system_uuid' => 'sysuuid',
        'system_serial' => 'sysserial',
        'board_serial' => 'mbserial',
        'chassis_asset' => 'caseasset',
        // A list of the raw type 17 serials, not a string (#2329). Every
        // read of this map goes through MachineIdentity::reportedValue().
        'memory_serials' => 'memserials'
    ];

    /**
     * Handles one enroll request.
     *
     * @param array  $body     the decoded JSON body
     * @param string $remoteIP the caller's address, for the row and the log
     *
     * @return array [int HTTP code, array JSON payload]
     */
    public static function handle(array $body, $remoteIP)
    {
        if ((int)($body['protocol'] ?? 0) !== self::PROTOCOL) {
            return [426, ['status' => 'unsupported', 'reason' => 'protocol']];
        }
        $csr = (string)($body['csr_pem'] ?? '');
        $fingerprint = self::fingerprint($csr);
        if (null === $fingerprint) {
            return [400, ['status' => 'error', 'reason' => 'csr']];
        }
        $identity = is_array($body['identity'] ?? null) ? $body['identity'] : [];
        // The server owns this marker; a caller never supplies it.
        unset($identity['_directoryIdentity']);
        $directoryIdentityRequired = MachineIdentity::requested($body);
        // Keep the first entries of the memory list, which is all the server
        // reads. A malformed list stays as sent on the directory path, where
        // resolve() refuses it. On the legacy path, which has no shape check,
        // it becomes no serials, so no read below sees a nested array.
        if (isset($identity['memory_serials'])) {
            $list = MachineIdentity::memoryList($identity['memory_serials']);
            if (null !== $list) {
                $identity['memory_serials'] = $list;
            } elseif (!$directoryIdentityRequired) {
                $identity['memory_serials'] = [];
            }
        }
        $macs = self::_macs($identity['macs'] ?? []);
        if (Host::hasReservedMacs($macs)) {
            return [409, ['status' => 'conflict', 'reason' => 'firmware-maintenance']];
        }
        $token = trim((string)($body['token'] ?? ''));

        $ids = Route::getIds('agentenrollment', ['fingerprint' => $fingerprint], 'id');
        $Row = count($ids) ? new AgentEnrollment((int)array_shift($ids)) : null;
        if ($Row && !$Row->isValid()) {
            $Row = null;
        }
        // A row Seat::remove() made for a seat that had no enrollment row
        // (a schema 466 migration), still holding the marker, not a CSR. The
        // agent's own request is the first real one, so it is adopted below.
        // Without that, the key is locked out for good: the stored
        // identity is empty, so the gate refuses it, and an admin cannot
        // sign a marker. Admin Approve stays the only way back in.
        $adopt = $Row
            && AgentEnrollment::STATE_PENDING === $Row->get('state')
            && self::REASON_REMOVED === $Row->get('reason')
            && Seat::MARKER_CSR === $Row->get('csr');
        if ($Row && !$adopt) {
            // This route is public. A refusal here must not write the row:
            // anyone who knows a fingerprint could otherwise block its agent.
            $savedIdentity = json_decode((string)$Row->get('identity'), true) ?: [];
            $gate = MachineIdentity::enrollmentGate($savedIdentity, $identity, $directoryIdentityRequired);
            if ('feature_required' === $gate) {
                throw new \RuntimeException('enrollment_directory_target_feature_required', 409);
            }
            if ('upgrade_blocked' === $gate) {
                throw new \RuntimeException('enrollment_upgrade_requires_new_key', 409);
            }
        }
        $now = self::niceDate()->format('Y-m-d H:i:s');

        // A repeat while the answer already exists. The agent polls the same
        // request every few minutes; the row is the memory of what was
        // decided about that key, so the decision is answered from it and
        // never re-derived from the identity, which the caller controls.
        if ($Row) {
            $Row->set('updated', $now)
                ->set('remoteIP', (string)$remoteIP)
                ->set('agentVersion', Update::normalize($body['agent_version'] ?? ''));
            if ($adopt) {
                // The row was found by this CSR's key fingerprint, so the
                // two match by construction. Checked anyway before the
                // write. State, reason, host and OS stay as they are, and
                // no automatic approval runs: only an admin's click binds.
                if (!hash_equals((string)$Row->get('fingerprint'), (string)$fingerprint)) {
                    throw new \RuntimeException('enrollment_fingerprint_mismatch', 409);
                }
                // The identity is stored as first contact stores it, so the
                // next poll's gate matches and does not refuse the key.
                $Row->set('csr', $csr)
                    ->set('identity', self::_storedIdentity($identity, $directoryIdentityRequired))
                    ->save();
                return [202, self::_pendingPayload($Row)];
            }
            switch ($Row->get('state')) {
                case AgentEnrollment::STATE_DENIED:
                    $Row->save();
                    return [403, ['status' => 'denied', 'reason' => 'admin']];
                case AgentEnrollment::STATE_ISSUED:
                    $cert = (string)$Row->get('cert');
                    if ($cert !== '') {
                        // Approved since the last poll. Hand it over once.
                        $Row->set('cert', '')->save();
                        return [200, self::_issuedPayload($Row, $cert)];
                    }
                    // Same key, certificate already collected: the agent lost
                    // its certificate but kept its key. Not automatic -- an
                    // admin looks at it, the same as a rebind.
                    $Row->set('state', AgentEnrollment::STATE_PENDING)
                        ->set('reason', self::REASON_REISSUE)
                        ->save();
                    self::_audit($Row, 'waiting: ' . self::REASON_REISSUE);
                    return [202, self::_pendingPayload($Row)];
                default:
                    // Still pending. The automatic paths are re-checked: a token
                    // may be valid now, or the deploy that vouches for this host
                    // may have finished since the agent first asked.
                    self::_bindFromStoredIdentity($Row);
                    $Row->save();
                    $via = self::_autoApproval($Row, $token);
                    if ($via) {
                        return self::_issueNow($Row, $via, $remoteIP);
                    }
                    return self::_issueFromPeer($Row, $fingerprint, (string)($body['os'] ?? ''))
                        ?? [202, self::_pendingPayload($Row)];
            }
        }

        // First contact for this key. Resolve the host the way boot does.
        if ($directoryIdentityRequired) {
            // The live identity resolver never votes between hosts, so the
            // legacy resolver is not consulted at all.
            $resolved = MachineIdentity::resolve($identity, true);
            $hostID = $resolved['host_id'];
            if ('conflict' === $resolved['status']) {
                $reason = self::REASON_CONFLICT;
            } elseif ($hostID < 1) {
                $reason = self::REASON_UNKNOWN;
            } else {
                $reason = self::_seatReason($hostID, (string)($body['os'] ?? ''));
            }
        } else {
            list($hostID, $reason) = self::_resolve(
                $identity,
                $macs,
                (string)($body['os'] ?? '')
            );
        }

        $Row = (new AgentEnrollment())
            ->set('fingerprint', $fingerprint)
            ->set('csr', $csr)
            ->set('identity', self::_storedIdentity($identity, $directoryIdentityRequired))
            ->set('hostname', (string)($body['hostname'] ?? ''))
            ->set('os', (string)($body['os'] ?? ''))
            ->set('arch', (string)($body['arch'] ?? ''))
            ->set('agentVersion', Update::normalize($body['agent_version'] ?? ''))
            ->set('remoteIP', (string)$remoteIP)
            ->set('hostID', $hostID)
            ->set('reason', $reason)
            ->set('state', AgentEnrollment::STATE_PENDING)
            ->set('cert', '')
            ->set('created', $now)
            ->set('updated', $now);

        if (0 === $hostID && self::REASON_UNKNOWN === $reason) {
            // Nobody has seen this machine. It becomes a pending host, the
            // same thing the current client's auto-registration produces,
            // so the admin sees it in the one place they already look.
            // Needs a MAC: a host without a primary MAC is not a host FOG
            // can address.
            if (empty($macs)) {
                $Row->set('reason', self::REASON_NO_MAC)->save();
                self::_audit($Row, 'waiting: no MAC address reported');
                return [202, self::_pendingPayload($Row)];
            }
            $hostID = self::_createPendingHost($Row, $identity, $macs);
            $Row->set('hostID', $hostID);
        }
        $Row->save();

        $via = self::_autoApproval($Row, $token);
        if ($via) {
            return self::_issueNow($Row, $via, $remoteIP);
        }
        $peer = self::_issueFromPeer($Row, $fingerprint, (string)($body['os'] ?? ''));
        if ($peer !== null) {
            return $peer;
        }
        self::_audit($Row, 'waiting: ' . $Row->get('reason'));
        return [202, self::_pendingPayload($Row)];
    }

    /**
     * An admin approves a pending request: the CSR is signed and the host
     * bound. The agent collects the certificate on its next poll.
     *
     * @param int    $id the enrollment row
     * @param string $by the approving user's name, for the row and the audit
     *
     * @throws \RuntimeException with an HTTP code when it cannot be done
     *
     * @return AgentEnrollment
     */
    public static function approve($id, $by)
    {
        return self::_decidePending((int)$id, static function (AgentEnrollment $Row) use ($by) {
            if ((int)$Row->get('hostID') < 1) {
                throw new \RuntimeException('enrollment is not bound to a host', 409);
            }
            $cert = self::_issue($Row, self::VIA_ADMIN, (string)$by);
            $Row->set('cert', $cert)->save();
            return $Row;
        });
    }

    /**
     * An admin denies a pending request. The key stays denied: repeats of
     * the same request are answered from the row without re-deciding.
     *
     * @param int    $id the enrollment row
     * @param string $by the denying user's name
     *
     * @throws \RuntimeException with an HTTP code when it cannot be done
     *
     * @return AgentEnrollment
     */
    public static function deny($id, $by)
    {
        return self::_decidePending((int)$id, static function (AgentEnrollment $Row) use ($by) {
            $Row->set('state', AgentEnrollment::STATE_DENIED)
                ->set('decided', self::niceDate()->format('Y-m-d H:i:s'))
                ->set('decidedBy', (string)$by)
                ->set('decidedVia', self::VIA_ADMIN)
                ->set('cert', '')
                ->save();
            self::_audit($Row, 'denied by ' . $by, (string)$by);
            return $Row;
        });
    }

    /**
     * Shares the enrollment row lock with the peer decision. A manual
     * denial committed first is never overwritten by a peer response.
     *
     * @param int      $id   The pending enrollment.
     * @param callable $work The local enrollment procedure.
     *
     * @return mixed
     */
    private static function _decidePending(int $id, callable $work)
    {
        return self::$DB->transaction(static function () use ($id, $work) {
            RemotePull::rows('SELECT aeID FROM agentEnrollment WHERE aeID = :id FOR UPDATE', ['id' => $id]);
            $row = new AgentEnrollment($id);
            if (!$row->isValid()) {
                throw new \RuntimeException('no such enrollment', 404);
            }
            if ($row->get('state') !== AgentEnrollment::STATE_PENDING) {
                throw new \RuntimeException('enrollment is not pending', 409);
            }
            return $work($row);
        });
    }

    /**
     * The sha256 of the CSR's SubjectPublicKeyInfo, hex. Null when the CSR
     * does not parse, carries no usable key, or its self-signature does not
     * verify.
     *
     * The public key, not the CSR bytes: the same key in two differently
     * encoded requests must land on the same row, and the certificate a
     * client later presents is matched to the host by this same value.
     *
     * @param string $csrPEM the request
     *
     * @return string|null
     */
    public static function fingerprint($csrPEM)
    {
        if (strpos($csrPEM, '-----BEGIN CERTIFICATE REQUEST-----') === false) {
            return null;
        }
        // Parsing the key proves only that the caller KNOWS the public key,
        // which leaks (an old client certificate carries it). The
        // self-signature proves the caller HOLDS the private key. Without
        // it, anyone with a public key could write a forged request onto
        // that key's row, e.g. the one-time adopt of a seat-removed row,
        // and lock the real agent out. PHP has no direct X509_REQ_verify:
        // openssl_csr_sign() runs it, so sign once with a throwaway key and
        // discard the result. An EC key costs well under a millisecond.
        $probe = @openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        if (false === $probe) {
            // Fail closed, but say why: without this line a server whose
            // OpenSSL cannot load its config refuses every enroll and renew
            // as "bad CSR", and the operator has nothing to go on.
            error_log('FOG agent enroll: cannot verify CSR signatures: OpenSSL could not make a key');
            return null;
        }
        if (false === @openssl_csr_sign($csrPEM, null, $probe, 1, ['digest_alg' => 'sha256'])) {
            return null;
        }
        // Same bytes Principal::verify() hashes out of the issued
        // certificate, so the binding survives from CSR to client cert.
        return Principal::spkiFingerprint(@openssl_csr_get_public_key($csrPEM));
    }

    /**
     * Resolves the host the request is about.
     *
     * Firmware first, under the same setting boot uses (FOG_HOST_IDENTIFY_SMBIOS
     * off means MAC only), then the MAC list. Both answering with different
     * hosts is reported, not guessed at: the firmware's answer is kept, as
     * enforce mode would, and the admin sees the conflict as the reason.
     * A MAC host whose stored serial proves it is a different machine is
     * not a conflict: its MAC is on a shared adapter.
     *
     * MACs that tie between hosts name none of them. A firmware match on a
     * tied host is the answer, in every mode but off
     * (HostManager::settleMacTie(), #4506). Everything else is a conflict:
     * bound to the firmware's host when that is outside the tie, as for one
     * MAC host, and to no host when nothing matches or the serial
     * contradicts the match. The one exception, also in log mode: when the
     * serials prove that every tied host is another machine, the firmware's
     * host outside the tie is the answer (sharedAdapter()).
     *
     * @param array  $identity the identity block from the request
     * @param array  $macs     validated MACs
     * @param string $os       the OS the agent sent
     *
     * @throws \RuntimeException 409 when a read failed: that is no answer, so
     *                           nothing is stored and the agent asks again
     *
     * @return array [int hostID, string reason]
     */
    private static function _resolve(array $identity, array $macs, $os)
    {
        // A failed read does not throw. It looks like a host that is not there.
        $failed = PDODB::$failedQueries;
        $answer = self::_resolveHost($identity, $macs, $os);
        if ($failed !== PDODB::$failedQueries) {
            throw new \RuntimeException('enrollment_identity_unread', 409);
        }
        return $answer;
    }

    /**
     * The answer of _resolve(), before it knows whether every read worked.
     *
     * @param array  $identity the identity block from the request
     * @param array  $macs     validated MACs
     * @param string $os       the OS the agent sent
     *
     * @return array [int hostID, string reason]
     */
    private static function _resolveHost(array $identity, array $macs, $os)
    {
        $smbiosID = null;
        $ids = [];
        if ('off' !== FOGCore::getSetting('FOG_HOST_IDENTIFY_SMBIOS')) {
            foreach (self::IDENTITY_MAP as $key => $field) {
                $ids[$field] = MachineIdentity::reportedValue($identity, $key, $field);
            }
            $smbiosID = HostManager::resolveHostBySmbios($ids);
        }
        $macID = 0;
        if (!empty($macs)) {
            try {
                (new HostManager())->getHostByMacAddresses($macs, true);
                if (self::$Host->isValid() && !self::$Host->get('pending')) {
                    $macID = (int)self::$Host->get('id');
                }
            } catch (MacTie $tie) {
                // A match outside the tie counts only when every tied host is
                // provably another machine: the shared adapter rule below.
                $shared = array_filter(
                    $tie->hostIDs,
                    function ($hostID) use ($smbiosID, $ids) {
                        return MachineIdentity::sharedAdapter((int)$smbiosID, $hostID, SmbiosIdentity::usable($ids));
                    }
                );
                $hostID = HostManager::settleMacTie($tie, $ids, 'agent', count($shared) === count($tie->hostIDs));
                if ($hostID > 0) {
                    return [$hostID, self::_seatReason($hostID, $os)];
                }
                // A copied UUID names a host that this machine is not. The
                // request must not wait one click away from that host.
                $clash = MachineIdentity::serialClash((int)$smbiosID, SmbiosIdentity::usable($ids));
                return [null === $clash ? (int)$smbiosID : 0, self::REASON_CONFLICT];
            }
        }
        $hostID = (int)($smbiosID ?: $macID);
        if ($hostID < 1) {
            return [0, self::REASON_UNKNOWN];
        }
        // The firmware and the MAC name different hosts. It is a conflict,
        // unless the MAC is on a shared adapter: then the firmware's host
        // is the answer (forum 18319, MachineIdentity::sharedAdapter()).
        if ($smbiosID && $macID && (int)$smbiosID !== $macID
            && !MachineIdentity::sharedAdapter((int)$smbiosID, $macID, SmbiosIdentity::usable($ids))
        ) {
            return [(int)$smbiosID, self::REASON_CONFLICT];
        }
        // Only the MAC found the host, and the firmware says this is a
        // different machine: a shared USB adapter moved to an unregistered
        // laptop (forum 18319). Bound as a conflict, which the deploy
        // window never approves; an admin still can, for a real board swap.
        if (!$smbiosID
            && null !== MachineIdentity::serialClash($hostID, SmbiosIdentity::usable($ids))
        ) {
            return [$hostID, self::REASON_CONFLICT];
        }
        return [$hostID, self::_seatReason($hostID, $os)];
    }

    /**
     * The reason for a request that resolved to a host, from the host's seats.
     *
     * @param int    $hostID the resolved host
     * @param string $os     the OS the agent sent
     *
     * @return string known-host-no-agent, rebind or new-seat
     */
    private static function _seatReason($hostID, $os)
    {
        // A seat with a blank OS is one migration could not name. A request
        // for any OS replaces it, so it is a rebind, not a new seat.
        if (Seat::exists($hostID, $os) || Seat::exists($hostID, '')) {
            return self::REASON_REBIND;
        }
        if (Seat::exists($hostID)) {
            return self::REASON_NEW_SEAT;
        }
        return self::REASON_KNOWN;
    }

    /**
     * Revalidate a feature-bound request before issuance.
     *
     * @param AgentEnrollment $row the request
     *
     * @throws \RuntimeException 409 when the identity no longer resolves to the row's host
     *
     * @return void
     */
    public static function guardDirectoryIdentity(AgentEnrollment $row)
    {
        $identity = json_decode((string)$row->get('identity'), true) ?: [];
        $meta = $identity['_directoryIdentity'] ?? [];
        if (empty($meta['required'])) {
            return;
        }
        $resolved = MachineIdentity::resolve($identity, true);
        if ('resolved' !== $resolved['status'] || $resolved['host_id'] !== (int)$row->get('hostID')) {
            throw new \RuntimeException('enrollment_identity_unresolved', 409);
        }
        Seat::refuseBoundElsewhere((string)$row->get('fingerprint'), (int)$row->get('hostID'));
    }

    /**
     * The identity as an enrollment row stores it: JSON, with the directory
     * identity marker when the agent asked for it. First contact and the
     * adoption of a seat-removed row both use this one encoding.
     *
     * @param array $identity the identity the agent sent
     * @param bool  $required whether the agent asked for directory identity
     *
     * @return string
     */
    private static function _storedIdentity(array $identity, $required)
    {
        if ($required) {
            $identity['_directoryIdentity'] = ['required' => true];
        }
        return json_encode($identity);
    }

    /**
     * Binds a pending identity conflict that has no host yet, when its stored
     * identity now resolves to one. When nothing names the machine any more,
     * it becomes a pending host, as on first contact.
     *
     * An identity conflict leaves the request with no host, and approve()
     * refuses a request with no host. The admin removes the cause, for
     * example a stray MAC on another host. Then the next poll binds the
     * request here, and the admin can approve it. Only the stored identity
     * is resolved, the same one guardDirectoryIdentity() checks at
     * issuance, never the identity in the poll. The reason stays
     * identity-conflict, so only an admin's click approves the request.
     *
     * An agent without the directory feature gets such a row from MACs that
     * tie (#4506). Its identity goes through _resolve() again.
     *
     * @param AgentEnrollment $Row the pending request
     *
     * @return void
     */
    private static function _bindFromStoredIdentity(AgentEnrollment $Row)
    {
        if ((int)$Row->get('hostID') > 0
            || self::REASON_CONFLICT !== $Row->get('reason')
        ) {
            return;
        }
        $identity = json_decode((string)$Row->get('identity'), true) ?: [];
        if (empty($identity['_directoryIdentity']['required'])) {
            list($hostID, $reason) = self::_resolve(
                $identity,
                self::_macs($identity['macs'] ?? []),
                (string)$Row->get('os')
            );
            if ($hostID > 0) {
                $resolved = ['status' => 'resolved', 'host_id' => $hostID];
            } else {
                $resolved = ['status' => self::REASON_CONFLICT === $reason ? 'conflict' : 'unresolved'];
            }
        } else {
            $resolved = MachineIdentity::resolve($identity, true);
        }
        if ('unresolved' === $resolved['status']) {
            // Nothing names this machine now, for example after the admin
            // removed a shared adapter's MAC from another host. It becomes
            // a pending host, as on first contact.
            $macs = self::_macs($identity['macs'] ?? []);
            if (empty($macs)) {
                return;
            }
            $Row->set('hostID', self::_createPendingHost($Row, $identity, $macs));
        } elseif ('resolved' === $resolved['status']) {
            $Row->set('hostID', (int)$resolved['host_id']);
        } else {
            return;
        }
        // The reason stays identity-conflict, so _autoApproval() never
        // approves this request: an admin always clicks Approve.
        self::_audit($Row, 'waiting: identity-conflict, now bound to host ' . (int)$Row->get('hostID'));
    }

    /**
     * The two approvals that need no click. Returns the via, or '' when
     * the request has to wait for an admin.
     *
     * @param AgentEnrollment $Row   the request
     * @param string          $token the token presented, if any
     *
     * @return string
     */
    private static function _autoApproval(AgentEnrollment $Row, $token)
    {
        // A request bound to no host has nothing to approve. It waits as
        // pending, so the agent gets a 202 and the admin sees the row
        // (forum 18319), not a 409 from the guard below on each poll.
        if ((int)$Row->get('hostID') < 1) {
            return '';
        }
        // Only an admin's click approves an identity conflict. A token or a
        // recent deploy never does. The legacy resolver binds a conflict at
        // first contact when the firmware or the MAC names a host. One with
        // no host is bound on a later poll, by _bindFromStoredIdentity().
        // The same holds for a removed seat: the agent still holds its key
        // and maybe a valid token, so only an admin's click binds it again.
        if (in_array(
            $Row->get('reason'),
            [self::REASON_CONFLICT, self::REASON_REMOVED],
            true
        )) {
            return '';
        }
        self::guardDirectoryIdentity($Row);
        if ('' !== $token && self::_consumeToken($token)) {
            return self::VIA_TOKEN;
        }
        // A deploy vouches only for the host it imaged, and only for a
        // request that is a first binding, a rebind or a new OS seat of that
        // host. It never resolves a conflict and never creates a host.
        $hostID = (int)$Row->get('hostID');
        if ($hostID > 0
            && in_array(
                $Row->get('reason'),
                [self::REASON_KNOWN, self::REASON_REBIND, self::REASON_NEW_SEAT],
                true
            )
            && self::recentDeploy(new Host($hostID))
        ) {
            return self::VIA_DEPLOY;
        }
        return '';
    }

    /**
     * Did this server complete a deploy to the host recently enough?
     *
     * hostLastDeploy is written when an imaging task completes, so it is
     * exactly "this server put an operating system on that machine". The
     * window is FOG_AGENT_ENROLL_DEPLOY_WINDOW hours; 0 turns the path off.
     *
     * Public because the legacy client's first handshake uses the same rule
     * to decide whether its key is vouched for (FOGPage::authorize()).
     *
     * @param Host $Host the host
     *
     * @return bool
     */
    public static function recentDeploy(Host $Host)
    {
        $hours = (int)FOGCore::getSetting('FOG_AGENT_ENROLL_DEPLOY_WINDOW');
        $deployed = (string)$Host->get('deployed');
        if ($hours < 1 || !self::validDate($deployed)) {
            return false;
        }
        return time() - self::niceDate($deployed)->getTimestamp() <= $hours * 3600;
    }

    /**
     * Validates a token and consumes one use. Only the hash is stored.
     *
     * @param string $token the token as presented
     *
     * @return bool
     */
    private static function _consumeToken($token)
    {
        $hash = hash('sha256', $token);
        $ids = Route::getIds('agentenrolltoken', ['hash' => $hash], 'id');
        if (!count($ids)) {
            return false;
        }
        $Token = new AgentEnrollToken((int)array_shift($ids));
        if (!$Token->isValid()) {
            return false;
        }
        $expires = (string)$Token->get('expires');
        if (self::validDate($expires) && self::niceDate($expires) < self::niceDate()) {
            return false;
        }
        $uses = (int)$Token->get('uses');
        if (0 === $uses) {
            return false;
        }
        if ($uses > 0) {
            $Token->set('uses', $uses - 1)->save();
        }
        return true;
    }

    /**
     * Creates the pending host an unknown machine becomes, with an
     * inventory row carrying the firmware identity so the next boot or
     * request resolves to it.
     *
     * @param AgentEnrollment $Row      the request
     * @param array           $identity the identity block
     * @param array           $macs     validated MACs, at least one
     *
     * @return int the new host id
     */
    private static function _createPendingHost(AgentEnrollment $Row, array $identity, array $macs)
    {
        $name = (string)$Row->get('hostname');
        $Probe = new Host();
        if ('' === $name || !$Probe->isHostnameSafe($name)) {
            // Fifteen characters, the NetBIOS bound isHostnameSafe enforces.
            $name = 'agent-' . substr((string)$Row->get('fingerprint'), 0, 8);
        }
        $base = $name;
        $n = 1;
        while ((new HostManager())->exists($name)) {
            $suffix = '-' . $n++;
            $name = substr($base, 0, 15 - strlen($suffix)) . $suffix;
        }
        $Host = (new Host())
            ->set('name', $name)
            ->set('description', _('Pending Registration created by FOG_AGENT'))
            ->set('imageID', null)
            ->set('pending', '1')
            // No AD join here, so no enforcement -- what a full
            // registration without AD stores. Unset, it would now take
            // hostEnforce's DEFAULT 1 (GH-1946).
            ->set('enforce', 0)
            // No module rows: Resolver::resolveModules() follows
            // `modules`.`default` for a host with none (GH-1972).
            ->addPriMAC(array_shift($macs))
            ->plainInsert();
        try {
            $hostSaved = $Host->save();
        } catch (DuplicateKey $e) {
            // A host took the name after the loop above (#2928). Nothing is
            // written yet, so the agent's next poll picks a free name.
            throw new \RuntimeException('enrollment_host_name_taken', 409);
        } catch (\RuntimeException $e) {
            // A temporary maintenance host reserved the primary MAC after the
            // check in handle() (#3146). No host row is written.
            if (409 !== $e->getCode()) {
                throw $e;
            }
            throw new \RuntimeException('enrollment_host_save_failed', 409, $e);
        }
        if (!$hostSaved) {
            // The host or its primary MAC did not store (#2968): do not bind
            // the enrollment to a host the agent cannot be found by. 409, as
            // for a taken name: the route answers only 400/403/409, and the
            // agent's next poll tries again. The host row this call wrote is
            // removed first: nothing can find it by MAC, so each retry would
            // otherwise leave one more pending host behind.
            if ($Host->get('id')) {
                Route::deletemass('host', ['id' => (int)$Host->get('id')], 'AND', 'id', false);
            }
            throw new \RuntimeException('enrollment_host_save_failed', 409);
        }
        $hostID = (int)$Host->get('id');
        // After save, not before: addMAC() writes the hostMAC rows
        // immediately with whatever id the object holds, and an unsaved
        // host holds none -- the batch guard in FOGManagerController then
        // rejects the empty hostID and the whole enroll dies with a 500.
        // addPriMAC() is different: it only stages the primary, and
        // Host::save() writes that row itself once the id exists.
        if (!empty($macs)) {
            $Host->addUnreservedMacs($macs);
        }

        $ids = [];
        foreach (self::IDENTITY_MAP as $key => $field) {
            $ids[$field] = MachineIdentity::reportedValue($identity, $key, $field);
        }
        $usable = SmbiosIdentity::usable($ids);
        if (!empty($usable)) {
            $Inventory = (new Inventory())->set('hostID', $hostID);
            foreach ($usable as $field => $value) {
                $Inventory->set($field, $value);
            }
            $Inventory->save();
        }
        return $hostID;
    }

    /**
     * An enrolled agent renews its certificate over its own mTLS session.
     *
     * Same key only. The presented certificate proved the caller holds the
     * key bound to this host, and the request is signed for that same key,
     * so nothing an admin decided changes: the binding, the host, the
     * subject. A different key is a new claim on the machine and goes
     * through enroll, where it pends as a rebind for an admin. The old
     * certificate is not revoked -- it binds to the same key and expires on
     * its own -- and there is nothing to revoke it with; the binding is the
     * only thing the server checks.
     *
     * @param Host   $Host   the principal the gate bound
     * @param string $csrPEM the request, for the bound key
     *
     * @throws \RuntimeException with an HTTP code when refused
     *
     * @return string the leaf followed by the issuing chain, PEM
     */
    public static function renew(Host $Host, $csrPEM)
    {
        $fingerprint = self::fingerprint((string)$csrPEM);
        if (null === $fingerprint) {
            throw new \RuntimeException('csr_pem is not a certificate request', 400);
        }
        // The authenticated seat's key, not the host's mirror: the mirror
        // holds whichever seat wrote last.
        if ('' === Seat::currentFingerprint()
            || !hash_equals(Seat::currentFingerprint(), $fingerprint)
        ) {
            throw new \RuntimeException('the request is not for the key this certificate proved', 400);
        }
        list($leaf, $chain) = self::_sign((string)$csrPEM, (int)$Host->get('id'));
        $parsed = openssl_x509_parse($leaf);
        $notAfter = is_array($parsed) && isset($parsed['validTo_time_t'])
            ? gmdate('Y-m-d H:i:s', (int)$parsed['validTo_time_t'])
            : null;
        // Through the seat, which uses the manager rather than Host::save(),
        // as agentPoll does: a save rewrites the MAC association, and
        // renewal is a routine call.
        Seat::record(
            $Host,
            [
                'agentNotAfter' => $notAfter,
                'agentCheckin' => self::niceDate()->format('Y-m-d H:i:s')
            ]
        );
        Audit::record(
            [
                'type' => 'agent.enroll',
                'subjectType' => 'host',
                'subjectID' => (int)$Host->get('id'),
                'subjectLabel' => (string)$Host->get('name'),
                'renderable' => 1,
                'text' => sprintf(
                    'certificate renewed to %s, key %s',
                    (string)$notAfter,
                    substr($fingerprint, 0, 16)
                ),
                'authSource' => Principal::AUTH_SOURCE
            ]
        );
        return $leaf . $chain;
    }

    /**
     * Issues on an automatic path and answers the agent in the same
     * request.
     *
     * @param AgentEnrollment $Row      the request
     * @param string          $via      token or deploy
     * @param string          $remoteIP the caller
     *
     * @return array [int, array]
     */
    private static function _issueNow(AgentEnrollment $Row, $via, $remoteIP)
    {
        try {
            return self::_decidePending((int)$Row->get('id'), static function (AgentEnrollment $row) use ($via) {
                $cert = self::_issue($row, $via, '');
                $row->set('cert', '')->save();
                return [200, self::_issuedPayload($row, $cert)];
            });
        } catch (\RuntimeException $e) {
            error_log(
                sprintf(
                    'FOG agent enroll: signing for host %d from %s failed: %s',
                    (int)$Row->get('hostID'),
                    $remoteIP,
                    $e->getMessage()
                )
            );
            return [503, ['status' => 'error', 'reason' => 'signing']];
        }
    }

    /**
     * Issues once from an online approval. Network I/O is outside the
     * local transaction. No authorization survives a local refusal.
     *
     * @param AgentEnrollment $candidate The native pending enrollment.
     * @param string          $key       The verified request fingerprint.
     * @param string          $os       The platform in this request.
     *
     * @return array|null
     */
    private static function _issueFromPeer(AgentEnrollment $candidate, string $key, string $os): ?array
    {
        if ($candidate->get('os') !== $os || !self::_peerEligible($candidate, $key)) {
            return null;
        }
        try {
            $peer = PeerApproval::request($key, (string)$candidate->get('os'));
            if ($peer === null) {
                return null;
            }
            if (self::$DB->link()->inTransaction()) {
                return null;
            }
            return self::$DB->transaction(static function () use ($candidate, $key, $peer) {
                $hostID = (int)$candidate->get('hostID');
                $hosts = RemotePull::rows(
                    'SELECT hostPending FROM hosts WHERE hostID = :id FOR UPDATE',
                    ['id' => $hostID]
                );
                $seats = RemotePull::rows(
                    "SELECT haID FROM hostAgents WHERE haHostID = :id AND haOS IN ('', :os) FOR UPDATE",
                    ['id' => $hostID, 'os' => $candidate->get('os')]
                );
                $id = (int)$candidate->get('id');
                $denials = RemotePull::rows(
                    "SELECT aeID FROM agentEnrollment WHERE aeHostID = :host AND aeOS IN ('', :os)"
                    . ' AND (aeState = :denied OR aeReason = :removed) FOR UPDATE',
                    [
                        'host' => $hostID, 'os' => $candidate->get('os'),
                        'denied' => AgentEnrollment::STATE_DENIED, 'removed' => self::REASON_REMOVED
                    ]
                );
                RemotePull::rows('SELECT aeID FROM agentEnrollment WHERE aeID = :id FOR UPDATE', ['id' => $id]);
                $row = new AgentEnrollment($id);
                if (!$hosts || (int)$hosts[0]['hostPending'] !== 0 || $seats || $denials
                    || !self::_peerEligible($row, $key)
                    || (int)$row->get('hostID') !== $hostID
                    || (string)$row->get('os') !== (string)$candidate->get('os')
                    || !PeerApproval::stillEnabled($peer)
                ) {
                    return null;
                }
                $identity = json_decode((string)$row->get('identity'), true) ?: [];
                if (empty($identity['_directoryIdentity']['required'])) {
                    [$resolved, $reason] = self::_resolve($identity, self::_macs($identity['macs'] ?? []), $row->get('os'));
                    if ($resolved !== $hostID || !in_array($reason, [self::REASON_KNOWN, self::REASON_NEW_SEAT], true)) {
                        return null;
                    }
                }
                $cert = self::_issue($row, 'peer', '', $peer);
                if (!PeerApproval::isFresh($peer)) {
                    throw new \RuntimeException('peer approval expired during issuance', 409);
                }
                return [200, self::_issuedPayload($row, $cert)];
            });
        } catch (\Exception $e) {
            // An unavailable or incompatible peer is not a local refusal.
            // Never disclose the peer address, token or response to the agent.
            return null;
        }
    }

    private static function _peerEligible(AgentEnrollment $row, string $key): bool
    {
        if (!$row->isValid()
            || $row->get('state') !== AgentEnrollment::STATE_PENDING
            || !in_array($row->get('reason'), [self::REASON_KNOWN, self::REASON_NEW_SEAT], true)
            || (int)$row->get('hostID') < 1
            || !hash_equals((string)$row->get('fingerprint'), $key)
        ) {
            return false;
        }
        $identity = json_decode((string)$row->get('identity'), true) ?: [];
        return $row->get('os') !== 'windows' || !empty($identity['_directoryIdentity']['required']);
    }

    /**
     * Signs the stored CSR for the bound host, binds the fingerprint to the
     * host, marks the row issued and audits it. Returns the PEM the agent
     * gets: the leaf followed by the issuing chain.
     *
     * A pending host approved this way stops being pending: approving the
     * agent is approving the machine.
     *
     * @param AgentEnrollment $Row the request
     * @param string          $via token, deploy or admin
     * @param string          $by  the admin, or '' on an automatic path
     *
     * @throws \RuntimeException when the helper refuses
     *
     * @return string
     */
    private static function _issue(AgentEnrollment $Row, $via, $by, ?array $peer = null)
    {
        self::guardDirectoryIdentity($Row);
        $hostID = (int)$Row->get('hostID');
        $Host = new Host($hostID);
        if (!$Host->isValid() || $Host->isMaintenanceOnly()) {
            throw new \RuntimeException('host no longer exists', 409);
        }
        // Before signing, so no signing call is wasted: a key that is
        // already another host's seat cannot be bound here.
        Seat::refuseBoundElsewhere((string)$Row->get('fingerprint'), $hostID);
        list($leaf, $chain) = self::_sign((string)$Row->get('csr'), $hostID);
        $parsed = openssl_x509_parse($leaf);
        $notAfter = is_array($parsed) && isset($parsed['validTo_time_t'])
            ? gmdate('Y-m-d H:i:s', (int)$parsed['validTo_time_t'])
            : null;
        $now = self::niceDate()->format('Y-m-d H:i:s');

        // The seat for this request's OS. A new OS adds a seat and leaves
        // the host's other seats alone; a new key for an OS replaces only
        // that OS's seat.
        Seat::bind(
            $hostID,
            (string)$Row->get('os'),
            (string)$Row->get('fingerprint'),
            $notAfter,
            Update::normalize($Row->get('agentVersion')),
            $now
        );
        // Un-pend after the bind, so a failed bind never leaves a live host
        // with no seat. Through the manager, not Host::save(): a save would
        // write back the stale agent values this object loaded.
        if ($Host->get('pending')) {
            (new HostManager())->update(
                ['id' => $hostID],
                '',
                ['pending' => '0']
            );
        }

        $saved = $Row->set('state', AgentEnrollment::STATE_ISSUED)
            ->set('decided', $now)
            ->set('decidedBy', (string)$by)
            ->set('decidedVia', $via)
            ->save();
        if ($peer !== null) {
            if (!$saved || !self::_audit(
                $Row,
                sprintf('issued via peer %s (remote server %d, enrollment %d)', $peer['rsName'], $peer['rsID'], $Row->get('id'))
            )) {
                throw new \RuntimeException('peer approval could not be recorded', 503);
            }
            return $leaf . $chain;
        }
        self::_audit(
            $Row,
            sprintf('issued via %s, key %s', $via, substr((string)$Row->get('fingerprint'), 0, 16)),
            (string)$by
        );
        return $leaf . $chain;
    }

    /**
     * The staging-and-sudo handshake nodecert.php uses, for the agent type.
     * The helper builds the subject from the host id it reads out of the
     * staged file; nothing in the CSR's subject is used.
     *
     * @param string $csr    the request, PEM
     * @param int    $hostID the host to name in the certificate
     *
     * @throws \RuntimeException when the helper refuses
     *
     * @return array [leaf PEM, chain PEM]
     */
    private static function _sign($csr, $hostID)
    {
        $staging = FOG_BASE_DIR . DS . 'nodecert-staging';
        if (!is_dir($staging) || !is_writable($staging)) {
            throw new \RuntimeException('agent certificate issuance is not configured', 503);
        }
        $reqid = bin2hex(openssl_random_pseudo_bytes(16));
        $csrfile = $staging . DS . $reqid . '.csr';
        $hostfile = $staging . DS . $reqid . '.agent';
        $outfile = $staging . DS . $reqid . '.pem';
        $chainfile = $staging . DS . $reqid . '.chain';
        file_put_contents($csrfile, $csr);
        file_put_contents($hostfile, (int)$hostID . "\n");
        $cmd = 'sudo -n '
            . escapeshellarg(rtrim(FOG_BASE_DIR, DS) . '/bin/fog-sign-node-cert')
            . ' agent ' . escapeshellarg($reqid) . ' 2>&1';
        $output = shell_exec($cmd);
        $leaf = file_exists($outfile) ? file_get_contents($outfile) : '';
        $chain = file_exists($chainfile) ? file_get_contents($chainfile) : '';
        foreach ([$csrfile, $hostfile, $outfile, $chainfile] as $tmp) {
            if (file_exists($tmp)) {
                unlink($tmp);
            }
        }
        if (!$leaf) {
            throw new \RuntimeException(NodeCertIssuer::reason($output) ?: 'signing failed', 503);
        }
        return [$leaf, $chain];
    }

    /**
     * Validated, lower-cased, de-duplicated MACs from the request.
     *
     * @param mixed $macs whatever the agent sent
     *
     * @return array
     */
    private static function _macs($macs)
    {
        $out = [];
        foreach ((array)$macs as $mac) {
            $mac = strtolower(trim((string)$mac));
            if (filter_var($mac, FILTER_VALIDATE_MAC)) {
                $out[$mac] = $mac;
            }
        }
        return array_values($out);
    }

    /**
     * The 202 body.
     *
     * @param AgentEnrollment $Row the request
     *
     * @return array
     */
    private static function _pendingPayload(AgentEnrollment $Row)
    {
        return [
            'status' => 'pending',
            'reason' => (string)$Row->get('reason'),
            'retry_after' => self::RETRY_AFTER
        ];
    }

    /**
     * The 200 body.
     *
     * @param AgentEnrollment $Row  the request
     * @param string          $cert leaf plus chain, PEM
     *
     * @return array
     */
    private static function _issuedPayload(AgentEnrollment $Row, $cert)
    {
        // The expiry of the seat this row bound, not the hosts mirror: the
        // mirror holds whichever seat wrote last.
        $notAfter = Seat::notAfter((int)$Row->get('hostID'), (string)$Row->get('os'));
        return [
            'status' => 'issued',
            'host_id' => (int)$Row->get('hostID'),
            'certificate_pem' => $cert,
            'not_after' => $notAfter
        ];
    }

    /**
     * Every decision leaves a row. An agent that was let in without a
     * trail is the thing an admin cannot answer questions about later.
     *
     * @param AgentEnrollment $Row  the request
     * @param string          $text what happened
     * @param string          $by   the admin, or '' for the agent itself
     *
     * @return object|false
     */
    private static function _audit(AgentEnrollment $Row, $text, $by = '')
    {
        $hostID = (int)$Row->get('hostID');
        $label = $hostID > 0 ? (string)(new Host($hostID))->get('name') : (string)$Row->get('hostname');
        $row = [
            'type' => 'agent.enroll',
            'subjectType' => 'host',
            'subjectID' => $hostID,
            'subjectLabel' => $label,
            'renderable' => 1,
            'text' => $text
        ];
        if ('' === $by) {
            $row['authSource'] = Audit::SOURCE_ANONYMOUS;
        }
        return Audit::record($row);
    }
}
