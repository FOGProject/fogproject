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
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Base\FOGCore;
use FOG\Base\SmbiosIdentity;
use FOG\Db\PDODB;
use FOG\Exception\DuplicateKey;
use FOG\Exception\MacTie;
use FOG\Items\AgentEnrollment;
use FOG\Items\AgentEnrollToken;
use FOG\Items\Host;
use FOG\Items\HostDiskHealth;
use FOG\Items\Inventory;
use FOG\Managers\HostManager;
use FOG\Net\NodeCertIssuer;
use FOG\Router\Route;
use FOG\Router\RouteQuery;
use FOG\Router\RouteRead;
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
    /**
     * The failure of a server that cannot sign. It names nothing private, so
     * a page may show it (#4543).
     * HostManagement::_agentFailText() repeats the text in _() to translate it.
     */
    const NOT_CONFIGURED = 'agent certificate issuance is not configured';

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
    const VIA_REOPENED = 'reopened';

    // What selectable() can offer an admin for a request with no host, and why
    // it offers none (#4510).
    const OFFER_TIE = 'tie';
    const OFFER_ONE = 'one';
    const OFFER_BLOCKED = 'blocked';
    const OFFER_NONE = 'none';
    // More MACs than MachineIdentity::MAX_MACS.
    const CAUSE_MACS = 'macs';
    // The hardware fits several hosts, or another host than the MACs.
    const CAUSE_HARDWARE = 'hardware';
    // Pending hosts, pending MACs or the pending MAC filter hold every MAC.
    const CAUSE_HELD = 'held';
    // Nothing names the computer. Its next request makes a pending host.
    const CAUSE_NEW = 'new';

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
     * Seconds a first contact waits for another one with the same key.
     */
    const KEY_LOCK_SECONDS = 1;

    /**
     * Body field => width of its agentEnrollment column. A longer value is
     * cut: a row that does not store makes each repeat a first contact.
     *
     * @var array
     */
    const WIDTHS = [
        'hostname' => 191,
        'os' => 20,
        'arch' => 20,
        'agent_version' => 50
    ];

    /**
     * Bytes in a TEXT column, which holds the CSR and the identity.
     */
    const MAX_TEXT = 65535;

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
        return self::_handle($body, $remoteIP, false);
    }

    /**
     * handle(), which runs this a second time under the lock of the key when
     * no row holds the key yet.
     *
     * @param array  $body     the decoded JSON body
     * @param string $remoteIP the caller's address, for the row and the log
     * @param bool   $locked   whether this request holds the lock of its key
     *
     * @return array [int HTTP code, array JSON payload]
     */
    private static function _handle(array $body, $remoteIP, $locked)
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
        $body['agent_version'] = $locked ? $body['agent_version'] : Update::normalize($body['agent_version'] ?? '');
        foreach (self::WIDTHS as $field => $width) {
            $body[$field] = HostDiskHealth::cleanText($body[$field] ?? '', $width);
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
        if (!$Row && !$locked) {
            // A cut CSR or identity is of no use, so one that cannot be
            // stored is refused before the lock and before a host is made.
            // PEM is ASCII. OpenSSL skips text around the block, and the
            // column refuses a four-byte character there.
            if (strlen($csr) > self::MAX_TEXT || preg_match('/[^\x00-\x7F]/', $csr)) {
                return [400, ['status' => 'error', 'reason' => 'csr']];
            }
            $stored = self::_storedIdentity($identity, $directoryIdentityRequired);
            if (!is_string($stored) || strlen($stored) > self::MAX_TEXT) {
                throw new \RuntimeException('identity_request_invalid', 400);
            }
            // First contact. Two at once with one key would each make a host
            // and a decision (#4507), so the row is read again under a lock.
            return self::_withKeyLock($fingerprint, static function () use ($body, $remoteIP) {
                return self::_handle($body, $remoteIP, true);
            });
        }
        if ($Row
            && $locked
            && AgentEnrollment::STATE_ISSUED === $Row->get('state')
            && '' === (string)$Row->get('cert')
        ) {
            // The other request got the certificate a moment ago. That is
            // not an agent that lost it, so the row must not go back to
            // pending as a reissue. If the agent did lose it, it asks again.
            throw new \RuntimeException('enrollment_host_save_failed', 409);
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
                ->set('agentVersion', $body['agent_version']);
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
                    $Row->save();
                    // Only while the row is still issued. An admin may have
                    // removed the seat since it was read, and a reissue on
                    // top of that would let a token approve it.
                    self::$DB->query(
                        'UPDATE `agentEnrollment` SET `aeState` = :pending, `aeReason` = :reason'
                        . ' WHERE `aeID` = :id AND `aeState` = :issued',
                        [],
                        [
                            'pending' => AgentEnrollment::STATE_PENDING,
                            'reason' => self::REASON_REISSUE,
                            'id' => (int)$Row->get('id'),
                            'issued' => AgentEnrollment::STATE_ISSUED
                        ]
                    );
                    if (self::$DB->error || 1 !== self::$DB->affectedRows()) {
                        return [202, self::_pendingPayload(new AgentEnrollment((int)$Row->get('id')))];
                    }
                    $Row->set('reason', self::REASON_REISSUE);
                    self::_audit($Row, 'waiting: ' . self::REASON_REISSUE);
                    return [202, self::_pendingPayload($Row)];
                default:
                    // Still pending. The automatic paths are re-checked: a token
                    // may be valid now, or the deploy that vouches for this host
                    // may have finished since the agent first asked.
                    self::_bindFromStoredIdentity($Row);
                    self::_conflictOnPendingHost($Row);
                    self::_conflictInRegisterMode($Row);
                    $Row->save();
                    $tokenID = 0;
                    $via = self::_autoApproval($Row, $token, $tokenID);
                    if ($via) {
                        return self::_issueNow($Row, $via, $remoteIP, $tokenID);
                    }
                    return self::_issueFromPeer($Row, $fingerprint, $body['os'])
                        ?? [202, self::_pendingPayload($Row)];
            }
        }

        // First contact for this key. Resolve the host the way boot does.
        if ($directoryIdentityRequired) {
            // This resolver never lets the votes of the MACs decide alone.
            $resolved = MachineIdentity::resolve($identity, true);
            $hostID = $resolved['host_id'];
            if ('conflict' === $resolved['status']) {
                $reason = self::REASON_CONFLICT;
            } elseif ($hostID < 1) {
                $reason = self::REASON_UNKNOWN;
            } elseif (self::_registerModeRefuses($identity, $hostID)) {
                $reason = self::REASON_CONFLICT;
            } else {
                $reason = self::_seatReason($hostID, $body['os']);
            }
        } else {
            list($hostID, $reason) = self::_resolve(
                $identity,
                $macs,
                $body['os']
            );
        }

        $Row = (new AgentEnrollment())
            ->set('fingerprint', $fingerprint)
            ->set('csr', $csr)
            ->set('identity', self::_storedIdentity($identity, $directoryIdentityRequired))
            ->set('hostname', $body['hostname'])
            ->set('os', $body['os'])
            ->set('arch', $body['arch'])
            ->set('agentVersion', $body['agent_version'])
            ->set('remoteIP', (string)$remoteIP)
            ->set('hostID', $hostID)
            ->set('reason', $reason)
            ->set('state', AgentEnrollment::STATE_PENDING)
            ->set('cert', '')
            ->set('created', $now)
            ->set('updated', $now)
            ->plainInsert();

        $Created = null;
        if (0 === $hostID && self::REASON_UNKNOWN === $reason) {
            // Nobody has seen this machine. It becomes a pending host, the
            // same thing the current client's auto-registration produces,
            // so the admin sees it in the one place they already look.
            // Needs a MAC: a host without a primary MAC is not a host FOG
            // can address.
            if (empty($macs)) {
                $Row->set('reason', self::REASON_NO_MAC);
                self::_saveFirstContact($Row, null);
                self::_audit($Row, 'waiting: no MAC address reported');
                return [202, self::_pendingPayload($Row)];
            }
            $Created = self::_createPendingHost($Row, $identity, $macs);
            $hostID = $Created ? (int)$Created->get('id') : 0;
            $Row->set('hostID', $hostID);
            if ($hostID < 1) {
                // No MAC is free: another host holds it, or the pending MAC
                // filter refuses it (#4507). Only an admin can say which host
                // this machine is, so it waits as a conflict with no host,
                // which no automatic path approves.
                $Row->set('reason', self::REASON_CONFLICT);
                self::_logKeptMacs($Row, $macs, 'another host or the pending MAC filter holds each one back');
            }
        }
        self::_saveFirstContact($Row, $Created);

        $tokenID = 0;
        $via = self::_autoApproval($Row, $token, $tokenID);
        if ($via) {
            return self::_issueNow($Row, $via, $remoteIP, $tokenID);
        }
        $peer = self::_issueFromPeer($Row, $fingerprint, $body['os']);
        if ($peer !== null) {
            return $peer;
        }
        self::_audit($Row, 'waiting: ' . $Row->get('reason'));
        return [202, self::_pendingPayload($Row)];
    }

    /**
     * Runs the work while this request holds the lock of an agent key.
     *
     * GET_LOCK names are server-wide, so the name carries the database. The
     * lock belongs to the connection: MySQL frees it if the request dies.
     *
     * @param string   $fingerprint the key fingerprint
     * @param callable $fn          the work; its return value is returned
     *
     * @throws \RuntimeException 409 when no lock came in time, or the
     *                           database cannot lock: the agent asks again
     *
     * @return mixed
     */
    private static function _withKeyLock($fingerprint, callable $fn)
    {
        $name = '';
        $got = null;
        try {
            $link = self::$DB->link();
            $name = self::_keyLockName(
                (string)$link->query('SELECT DATABASE()')->fetchColumn(),
                $fingerprint
            );
            $lock = $link->prepare('SELECT GET_LOCK(:name, :wait)');
            $lock->execute([':name' => $name, ':wait' => self::KEY_LOCK_SECONDS]);
            $got = $lock->fetchColumn();
            $lock->closeCursor();
        } catch (\Throwable $e) {
            self::error('Agent enroll lock: ' . $e->getMessage());
        }
        if ('1' !== (string)$got) {
            throw new \RuntimeException('enrollment_host_save_failed', 409);
        }
        try {
            return $fn();
        } finally {
            try {
                $free = self::$DB->link()->prepare('SELECT RELEASE_LOCK(:name)');
                $free->execute([':name' => $name]);
                $free->closeCursor();
            } catch (\Throwable $e) {
                // The lock goes with the connection.
                unset($e);
            }
        }
    }

    /**
     * The lock name of an agent key. MySQL limits a name to 64 characters.
     *
     * @param string $database    the name of the database
     * @param string $fingerprint the key fingerprint
     *
     * @return string
     */
    private static function _keyLockName($database, $fingerprint)
    {
        return 'fog_enroll_' . md5($database . '.' . $fingerprint);
    }

    /**
     * Stores the first row of a key, and never writes over another one.
     *
     * The key lock keeps a second request out. A lock that was lost with its
     * connection does not, so the plain INSERT is the backstop.
     *
     * @param AgentEnrollment $Row     the row, set to a plain INSERT
     * @param Host|null       $Created the host this request made, null for none
     *
     * @throws \RuntimeException 409 when it did not store: the agent asks
     *                           again and is answered from the stored row
     *
     * @return void
     */
    private static function _saveFirstContact(AgentEnrollment $Row, ?Host $Created)
    {
        try {
            $saved = $Row->save();
        } catch (DuplicateKey $e) {
            $saved = false;
        }
        if ($saved) {
            return;
        }
        if ($Created) {
            // Not when another request resolved to it by then (#4507).
            $Created->removeHalfMade();
        }
        throw new \RuntimeException('enrollment_host_save_failed', 409);
    }

    /**
     * An admin approves a pending request: the CSR is signed and the host
     * bound. The agent collects the certificate on its next poll.
     *
     * @param int      $id    the enrollment row
     * @param string   $by    the approving user's name, for the row and the audit
     * @param int|null $shown the host the admin saw on the request, 0 for none.
     *                        A poll can bind a waiting request to a host, and
     *                        the admin must not approve one they did not see
     *                        (#4507). Null checks nothing: the caller showed none.
     * @param int|null $select the host the admin selected for a request that
     *                        has none (#4510). Null when they selected none.
     * @param array|null $compared the hosts the admin selected from. Null
     *                        checks nothing: the caller showed none.
     * @param string|null $version The decision version reviewed by the caller.
     *
     * @throws \RuntimeException with an HTTP code when it cannot be done
     *
     * @return AgentEnrollment
     */
    public static function approve($id, $by, $shown = null, $select = null, ?array $compared = null, ?string $version = null)
    {
        $Row = self::read($id);
        $version = $version ?? self::decisionVersion((int)$id, (string)$Row->get('decisionVersion'));
        if (null !== $select) {
            $select = (int)$select;
            $bound = $Row->isValid() ? (int)$Row->get('hostID') : 0;
            if ($bound < 1) {
                return self::_approveSelected($Row, (int)$id, (string)$by, $select, $compared, $version);
            }
            // A selection never moves a request to another host. A host out of
            // reach gets the same answer as a wrong one.
            if ($bound !== $select || !self::_mayReach($select)) {
                throw new \RuntimeException(self::_otherHostText(), 409);
            }
            $shown = $select;
        }
        return self::_decidePending((int)$id, static function (AgentEnrollment $Row) use ($by, $shown) {
            if ((int)$Row->get('hostID') < 1) {
                throw new \RuntimeException('enrollment is not bound to a host', 409);
            }
            // The host of the locked row. A poll can bind a host after the
            // caller's site check. The same answer as that check gives.
            if (!self::_mayReach((int)$Row->get('hostID'))) {
                throw new \RuntimeException('no such enrollment', 404);
            }
            // On the locked row: a poll cannot bind it to another host now.
            if (null !== $shown && (int)$Row->get('hostID') !== (int)$shown) {
                throw new \RuntimeException(self::_otherHostText(), 409);
            }
            $cert = self::_issue($Row, self::VIA_ADMIN, (string)$by);
            if (!$Row->set('cert', $cert)->save()) {
                throw new \RuntimeException('could not store the certificate', 500);
            }
            return $Row;
        }, true, $version);
    }

    /**
     * One request. A failed read is no missing row: most failed reads do not
     * throw, and leave an empty object.
     *
     * @param int $id the enrollment row
     *
     * @throws \RuntimeException 500 when the read failed
     *
     * @return AgentEnrollment not valid when there is no such row
     */
    public static function read($id)
    {
        $failed = PDODB::$failedQueries;
        $Row = new AgentEnrollment((int)$id);
        if ($failed !== PDODB::$failedQueries) {
            throw self::_unread();
        }
        return $Row;
    }

    /**
     * The hosts an admin may select for a waiting request with no host.
     *
     * Worked out from the stored identity at each call, and stored nowhere.
     * The resolvers that a poll uses find the hosts, so there is no second
     * rule for what a tie is. The hosts are of every site: the caller applies
     * the site rule. The hosts that a limited admin sees can differ when a
     * hidden host wins. This is accepted: an offer that the approval then
     * refuses would tell the same.
     *
     * offer:
     * - OFFER_TIE: the MACs tie between these hosts.
     * - OFFER_ONE: the tie is gone, and a poll would bind this host now.
     * - OFFER_BLOCKED: an agent with the directory feature. These hosts make
     *   the conflict, and guardDirectoryIdentity() refuses each of them until
     *   the MACs name one host.
     * - OFFER_NONE: no host can be offered, and `cause` says why:
     *   CAUSE_MACS, CAUSE_HARDWARE, CAUSE_HELD, CAUSE_NEW, or '' for a
     *   request that is no identity conflict.
     *
     * @param AgentEnrollment $Row the request
     *
     * @throws \RuntimeException 500 when a read failed: that is no answer
     *
     * @return array [offer => string, hosts => int[], cause => string]
     */
    public static function selectable(AgentEnrollment $Row)
    {
        if ((int)$Row->get('hostID') > 0 || self::REASON_CONFLICT !== $Row->get('reason')) {
            return self::_offer(self::OFFER_NONE);
        }
        $identity = json_decode((string)$Row->get('identity'), true) ?: [];
        // The lookup sets the host of the web request, which is not ours.
        $current = self::$Host;
        $failed = PDODB::$failedQueries;
        try {
            $answer = self::needsDirectory($Row)
                ? self::_selectableDirectory($identity)
                : self::_selectablePlain($identity, (string)$Row->get('os'));
        } catch (\Exception $e) {
            throw self::_unread($e);
        } finally {
            self::$Host = $current;
        }
        // Most failed reads do not throw. They look like a missing row.
        if ($failed !== PDODB::$failedQueries) {
            throw self::_unread();
        }
        return $answer;
    }

    /**
     * Whether the agent of a request has the directory feature.
     *
     * @param AgentEnrollment $Row the request
     *
     * @return bool
     */
    public static function needsDirectory(AgentEnrollment $Row)
    {
        $identity = json_decode((string)$Row->get('identity'), true) ?: [];
        return !empty($identity['_directoryIdentity']['required']);
    }

    /**
     * selectable() for an agent without the directory feature.
     *
     * @param array  $identity the stored identity
     * @param string $os       the OS the agent sent
     *
     * @return array as selectable()
     */
    private static function _selectablePlain(array $identity, $os)
    {
        $macs = self::_macs($identity['macs'] ?? []);
        $tie = null;
        list($hostID, $reason) = self::_resolveHost($identity, $macs, $os, $tie);
        if ($hostID > 0) {
            return self::_offer(self::OFFER_ONE, [$hostID]);
        }
        if ($tie) {
            if ($tie->unread) {
                throw new \RuntimeException('enrollment_identity_unread', 500);
            }
            return self::_offer(self::OFFER_TIE, $tie->hostIDs);
        }
        // With no tie, this resolver gives a conflict for a long list only.
        return self::_offer(
            self::OFFER_NONE,
            [],
            self::REASON_CONFLICT === $reason ? self::CAUSE_MACS : self::_noHostCause($macs)
        );
    }

    /**
     * selectable() for an agent with the directory feature.
     *
     * @param array $identity the stored identity
     *
     * @return array as selectable()
     */
    private static function _selectableDirectory(array $identity)
    {
        $resolved = MachineIdentity::resolve($identity, true);
        if ('resolved' === $resolved['status']) {
            return self::_offer(self::OFFER_ONE, [(int)$resolved['host_id']]);
        }
        $macs = $identity['macs'] ?? [];
        if ('conflict' !== $resolved['status']) {
            return self::_offer(self::OFFER_NONE, [], self::_noHostCause(self::_macs($macs)));
        }
        if (null === MachineIdentity::sentMacs($macs)) {
            return self::_offer(self::OFFER_NONE, [], self::CAUSE_MACS);
        }
        $hosts = (array)MachineIdentity::macHostIDs($macs);
        if (count($hosts) > 1) {
            return self::_offer(self::OFFER_BLOCKED, $hosts);
        }
        // Only a MAC names a pending host (#4509): the admin decides about
        // that host first, as for an agent without the feature.
        $hostID = (int)reset($hosts);
        $held = $hostID > 0 && $hostID === MachineIdentity::resolve($identity, true, $hostID)['host_id'];
        return self::_offer(self::OFFER_NONE, [], $held ? self::CAUSE_HELD : self::CAUSE_HARDWARE);
    }

    /**
     * Why no host matches, when nothing contradicts anything.
     *
     * @param array $macs validated MACs
     *
     * @return string CAUSE_HELD when no MAC is free, so the next request of
     *                the agent makes no host either, else CAUSE_NEW. A
     *                reservation ends without an admin, so it is CAUSE_NEW.
     */
    private static function _noHostCause(array $macs)
    {
        $found = self::_freeMacs($macs);
        return $found['reserved'] || $found['free'] ? self::CAUSE_NEW : self::CAUSE_HELD;
    }

    /**
     * The MACs of a request that a new host can get, in one spelling and
     * without the ones the pending MAC filter refuses, as addMAC() and
     * addPriMAC() store them.
     *
     * @param array $macs validated MACs
     *
     * @throws \RuntimeException 409 when the agent has to try again: a read
     *                           failed
     *
     * @return array [free => string[], held => the MACs another host holds,
     *               reserved => whether a temporary maintenance host holds one]
     */
    private static function _freeMacs(array $macs)
    {
        $macs = array_values(array_unique(array_map('strval', self::parseMacList($macs))));
        try {
            $held = (new Host())->macsOwnedElsewhere($macs);
        } catch (\RuntimeException $e) {
            // The owners could not be read (#4508): the agent tries again.
            throw new \RuntimeException('enrollment_host_save_failed', 409);
        }
        return [
            'free' => array_values(array_diff($macs, $held)),
            'held' => $held,
            'reserved' => Host::hasReservedMacs($macs)
        ];
    }

    /**
     * One answer of selectable(). The hosts are in ascending order, so two
     * answers compare and the locks are taken in one order.
     *
     * @param string $offer one of the OFFER_ constants
     * @param array  $hosts the host IDs
     * @param string $cause one of the CAUSE_ constants, or ''
     *
     * @return array
     */
    private static function _offer($offer, array $hosts = [], $cause = '')
    {
        $hosts = array_values(array_unique(array_map('intval', $hosts)));
        sort($hosts);
        return ['offer' => $offer, 'hosts' => $hosts, 'cause' => $cause];
    }

    /**
     * Approves a request with no host for the host the admin selected.
     *
     * The locks are in the order of _issueFromPeer(): the hosts, their seats,
     * then the request. The MAC rows come before the request. The hosts are
     * worked out once without a lock, to know what to lock, and again under
     * the locks. A difference is refused: a lock is missing then. Nothing runs
     * a second time here, because the certificate can be signed by then.
     *
     * @param AgentEnrollment $Row    the request, read without a lock
     * @param int             $id     its ID
     * @param string          $by     the approving user's name
     * @param int             $hostID the selected host
     * @param array|null      $compared the hosts the admin selected from
     *
     * @throws \RuntimeException 409 when the host cannot be selected, 500
     *                           when a read failed
     *
     * @return AgentEnrollment
     */
    private static function _approveSelected(AgentEnrollment $Row, $id, $by, $hostID, ?array $compared, ?string $version)
    {
        $seen = self::selectable($Row);
        $identity = json_decode((string)$Row->get('identity'), true) ?: [];
        if (null !== $compared) {
            $compared = array_values(array_unique(array_map('intval', $compared)));
            sort($compared);
        }
        try {
            // Before the transaction, as in _decidePending().
            $seats = $seen['hosts']
                ? RemotePull::rows(
                    'SELECT haHostID, haOS FROM hostAgents WHERE haHostID IN (' . implode(',', $seen['hosts'])
                    . ') ORDER BY haHostID, haID'
                )
                : [];
            return self::$DB->transaction(static function () use ($seen, $seats, $identity, $id, $by, $hostID, $compared, $version) {
                // No consistent read before these: InnoDB would answer the
                // reads below from a view older than the locks.
                self::_lockHosts($seen['hosts'], $seats, self::_macs($identity['macs'] ?? []));
                return self::_decidePending($id, static function (AgentEnrollment $Row) use ($seen, $identity, $by, $hostID, $compared) {
                    // A poll can store other MACs, which are not locked. A
                    // host that joined the tie was not compared: the admin
                    // looks again. Only the hosts they can reach count, so a
                    // hidden one does not show here either.
                    if ($identity !== (json_decode((string)$Row->get('identity'), true) ?: [])
                        || $seen !== self::selectable($Row)
                        || !in_array($hostID, $seen['hosts'], true)
                        || !self::_mayReach($hostID)
                        || (null !== $compared && $compared !== self::reachable($seen['hosts']))
                    ) {
                        // One text for all, so that it does not tell that a
                        // host exists in another site.
                        throw new \RuntimeException(self::_notSelectableText(), 409);
                    }
                    $Row->set('hostID', $hostID);
                    try {
                        self::guardDirectoryIdentity($Row);
                    } catch (\RuntimeException $e) {
                        if ('identity_unread' === $e->getMessage()) {
                            throw self::_unread($e);
                        }
                        throw 'enrollment_identity_unresolved' === $e->getMessage()
                            ? new \RuntimeException(self::directoryText(), 409, $e)
                            : $e;
                    }
                    $cert = self::_issue($Row, self::VIA_ADMIN, $by);
                    if (!$Row->set('cert', $cert)->save()) {
                        throw new \RuntimeException('could not store the certificate', 500);
                    }
                    self::_audit(
                        $Row,
                        sprintf(
                            'host %d selected by %s, %s',
                            $hostID,
                            $by,
                            self::OFFER_TIE === $seen['offer']
                                ? 'tied hosts: ' . implode(', ', $seen['hosts'])
                                : 'the one host that matched, no tie any more'
                        ),
                        $by
                    );
                    return $Row;
                }, false, $version);
            });
        } catch (\PDOException $e) {
            // A deadlock is another write to the same hosts, not a bad read.
            throw PDODB::askedToRestart($e)
                ? new \RuntimeException(self::_notSelectableText(), 409, $e)
                : self::_unread($e);
        }
    }

    /**
     * Locks what decides a selection: the hosts, their seats, their MAC rows,
     * and each MAC of the request. A MAC that no host has is locked too, as a
     * gap.
     *
     * @param array $hosts host IDs, ascending
     * @param array $seats the seats they have, as rows of haHostID and haOS
     * @param array $macs  validated MACs
     *
     * @return void
     */
    private static function _lockHosts(array $hosts, array $seats, array $macs)
    {
        if (!$hosts) {
            return;
        }
        $in = implode(',', array_map('intval', $hosts));
        RemotePull::rows("SELECT hostID FROM hosts WHERE hostID IN ($in) ORDER BY hostID FOR UPDATE");
        self::_lockSeats($seats);
        RemotePull::rows("SELECT hmID FROM hostMAC WHERE hmHostID IN ($in) ORDER BY hmID FOR UPDATE");
        $binds = [];
        foreach ($macs as $i => $mac) {
            $binds['m' . $i] = str_replace('-', ':', $mac);
        }
        if ($binds) {
            RemotePull::rows(
                'SELECT hmID FROM hostMAC WHERE hmMAC IN (:' . implode(',:', array_keys($binds)) . ') ORDER BY hmMAC FOR UPDATE',
                $binds
            );
        }
    }

    /**
     * Locks seats that exist, by their (host, OS) key. A search that finds
     * none locks a gap that other hosts insert into, and deadlocks them.
     *
     * @param array $seats rows of haHostID and haOS
     *
     * @return void
     */
    private static function _lockSeats(array $seats)
    {
        foreach ($seats as $seat) {
            RemotePull::rows(
                'SELECT haID FROM hostAgents WHERE haHostID = :host AND haOS = :os FOR UPDATE',
                ['host' => $seat['haHostID'], 'os' => $seat['haOS']]
            );
        }
    }

    /**
     * Whether the signed-in admin may reach a host: the site rule and the
     * object checks of plugins, as RouteAgent::agentEnrollmentDecide() asks
     * them.
     *
     * @param int $hostID the host
     *
     * @throws \RuntimeException 500 when a read failed. The check itself
     *                           answers "no" for that.
     *
     * @return bool
     */
    private static function _mayReach($hostID)
    {
        $failed = PDODB::$failedQueries;
        $may = $hostID > 0 && Authorization::objectInScope('host', $hostID);
        if ($failed !== PDODB::$failedQueries) {
            throw self::_unread();
        }
        return $may;
    }

    /**
     * The hosts of an answer of selectable() that the signed-in admin may
     * reach.
     *
     * @param array $hosts host IDs
     *
     * @throws \RuntimeException 500 when a read failed
     *
     * @return int[]
     */
    public static function reachable(array $hosts)
    {
        return array_values(array_filter($hosts, [self::class, '_mayReach']));
    }

    /**
     * The error for a read that failed while an admin decides. The page and
     * the API log it and show the generic text.
     *
     * @param \Throwable|null $e the cause, when one was thrown
     *
     * @return \RuntimeException 500
     */
    private static function _unread(?\Throwable $e = null)
    {
        return new \RuntimeException(
            'an enrollment or its hosts could not be read' . ($e ? ': ' . $e->getMessage() : ''),
            500,
            $e
        );
    }

    /**
     * @return string the refusal when the request names another host by now
     */
    private static function _otherHostText()
    {
        return _('This request names another host now. Load the page again and check it.');
    }

    /**
     * @return string the refusal of a host that cannot be selected
     */
    private static function _notSelectableText()
    {
        return _('This host cannot be selected for the request. The hosts or their MAC addresses can have changed. Open "Select host" again.');
    }

    /**
     * Why no host can be selected for an agent with the directory feature.
     *
     * @return string
     */
    public static function directoryText()
    {
        return _('This agent can join the computer to a directory, so its MAC addresses must name one host first. Correct the MAC addresses of the hosts. FOG then finds the host when the agent asks again.');
    }

    /**
     * An admin denies a pending request. The key stays denied: repeats of
     * the same request are answered from the row without re-deciding.
     *
     * @param int    $id the enrollment row
     * @param string $by the denying user's name
     * @param string|null $version The decision version reviewed by the caller.
     *
     * @throws \RuntimeException with an HTTP code when it cannot be done
     *
     * @return AgentEnrollment
     */
    public static function deny($id, $by, ?string $version = null)
    {
        $version = $version ?? self::decisionVersion((int)$id, (string)self::read($id)->get('decisionVersion'));
        return self::_decidePending((int)$id, static function (AgentEnrollment $Row) use ($by) {
            // As in approve(). A request with no host has no host to check.
            $hostID = (int)$Row->get('hostID');
            if ($hostID > 0 && !self::_mayReach($hostID)) {
                throw new \RuntimeException('no such enrollment', 404);
            }
            $saved = $Row->set('state', AgentEnrollment::STATE_DENIED)
                ->set('decided', self::niceDate()->format('Y-m-d H:i:s'))
                ->set('decidedBy', (string)$by)
                ->set('decidedVia', self::VIA_ADMIN)
                ->set('decisionVersion', bin2hex(random_bytes(16)))
                ->set('cert', '')
                ->save();
            // Before the audit line: the request still waits (#4545).
            if (!$saved) {
                throw new \RuntimeException('could not store the denial', 500);
            }
            self::_audit($Row, 'denied by ' . $by, (string)$by);
            return $Row;
        }, false, $version);
    }

    /**
     * Return a reviewed denial to the manual approval queue.
     *
     * @param int    $id      The enrollment ID.
     * @param string $by      The administrator.
     * @param string $version The version shown before confirmation.
     *
     * @return AgentEnrollment
     */
    public static function allowAgain(int $id, string $by, string $version): AgentEnrollment
    {
        return self::_decidePending($id, static function (AgentEnrollment $Row) use ($id, $by) {
            $saved = $Row->set('state', AgentEnrollment::STATE_PENDING)
                ->set('decided', null)
                ->set('decidedBy', '')
                ->set('decidedVia', self::VIA_REOPENED)
                ->set('decisionVersion', bin2hex(random_bytes(16)))
                ->set('cert', '')
                ->save();
            if (!$saved || !self::_audit($Row, sprintf('enrollment %d returned from denied to pending by %s', $id, $by), $by)) {
                throw new \RuntimeException('could not record the reopened enrollment', 500);
            }
            return $Row;
        }, false, $version, AgentEnrollment::STATE_DENIED);
    }

    /**
     * The version of one row's decision as shown in the admin list.
     *
     * @param int    $id      The enrollment ID.
     * @param string $version The stored decision version.
     *
     * @return string
     */
    public static function decisionVersion(int $id, string $version): string
    {
        return $id . ':' . $version;
    }

    /**
     * Whether an admin action carries a well-formed decision version.
     *
     * @param mixed $version The request value.
     *
     * @return bool
     */
    public static function validDecisionVersion($version): bool
    {
        return is_string($version) && 1 === preg_match('/^[1-9][0-9]{0,9}:(?:[a-f0-9]{32})?$/D', $version);
    }

    /**
     * Runs one decision on an enrollment, in one transaction and with its
     * row locked. A step that throws rolls every write back, so nothing is
     * left half done and the request can be decided again (#4545). The peer
     * decision takes the same lock: a manual denial committed first is never
     * overwritten by a peer response.
     *
     * A decision that issues also locks the host and its seats, before the
     * request, and holds them while the signer runs. Seat::remove() takes the
     * same order: hosts, hostAgents, agentEnrollment.
     *
     * @param int      $id     the pending enrollment
     * @param callable $work   the decision; its return value is returned
     * @param bool     $issues whether the decision binds a seat to the host
     * @param string|null $version The decision version reviewed by the caller
     * @param string   $state The state this action may decide
     *
     * @throws \RuntimeException with an HTTP code when it cannot be done
     *
     * @return mixed
     */
    private static function _decidePending(
        int $id,
        callable $work,
        bool $issues = false,
        ?string $version = null,
        string $state = AgentEnrollment::STATE_PENDING
    )
    {
        // Read before the transaction. A plain read inside it starts the
        // snapshot, and MariaDB 11.6.2 and later then refuse to write a row
        // that changed since (error 1020), so every lock comes first.
        $hostID = 0;
        $seats = [];
        if ($issues) {
            $seen = RemotePull::rows('SELECT aeHostID, aeOS FROM agentEnrollment WHERE aeID = :id', ['id' => $id]);
            $hostID = (int)($seen[0]['aeHostID'] ?? 0);
            $seats = RemotePull::rows(
                "SELECT haHostID, haOS FROM hostAgents WHERE haHostID = :host AND haOS IN ('', :os)",
                ['host' => $hostID, 'os' => (string)($seen[0]['aeOS'] ?? '')]
            );
        }
        return self::$DB->transaction(static function () use ($id, $work, $issues, $hostID, $seats, $version, $state) {
            if ($issues) {
                RemotePull::rows('SELECT hostID FROM hosts WHERE hostID = :id FOR UPDATE', ['id' => $hostID]);
                self::_lockSeats($seats);
            }
            RemotePull::rows('SELECT aeID FROM agentEnrollment WHERE aeID = :id FOR UPDATE', ['id' => $id]);
            $row = self::read($id);
            if (!$row->isValid()) {
                throw new \RuntimeException('no such enrollment', 404);
            }
            if (AgentEnrollment::STATE_DENIED === $state) {
                $bound = (int)$row->get('hostID');
                if (!Authorization::objectInScope('agentenrollment', $id) || ($bound > 0 && !self::_mayReach($bound))) {
                    throw new \RuntimeException('no such enrollment', 404);
                }
                RouteQuery::_assertReadRowInScope($row, 'agentenrollment', RouteRead::_classVars('agentenrollment'), true);
            }
            if ($row->get('state') !== $state) {
                throw new \RuntimeException('enrollment is not ' . $state, 409);
            }
            if (null !== $version && $version !== self::decisionVersion($id, (string)$row->get('decisionVersion'))) {
                throw new \RuntimeException('enrollment decision has changed', 409);
            }
            // The host lock above is for the host the request named then.
            if ($issues && (int)$row->get('hostID') !== $hostID) {
                throw new \RuntimeException(self::_otherHostText(), 409);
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
     * not a conflict: its MAC is on a shared adapter. A list of more than
     * MachineIdentity::MAX_MACS MACs is a conflict with no host.
     *
     * MACs that tie: HostManager::settleMacTie() and ADR 0039, decision 8.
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
     * @param MacTie|null $tie set to the tie of the MACs, when there is one
     *
     * @return array [int hostID, string reason]
     */
    private static function _resolveHost(array $identity, array $macs, $os, ?MacTie &$tie = null)
    {
        if (null === MachineIdentity::sentMacs($identity['macs'] ?? [])) {
            return [0, self::REASON_CONFLICT];
        }
        $ids = [];
        $mode = SmbiosIdentity::mode(FOGCore::getSetting('FOG_HOST_IDENTIFY_SMBIOS'));
        if ('off' !== $mode) {
            $ids = self::_reportedIds($identity);
        }
        $macID = 0;
        if (!empty($macs)) {
            try {
                (new HostManager())->getHostByMacAddresses($macs, true);
                if (self::$Host->isValid() && !self::$Host->get('pending')) {
                    $macID = (int)self::$Host->get('id');
                }
            } catch (MacTie $tie) {
                $hostID = (int)HostManager::settleMacTie($tie, $ids, 'agent');
                return $hostID > 0
                    ? [$hostID, self::_seatReason($hostID, $os)]
                    : [0, self::REASON_CONFLICT];
            }
        }
        $smbiosID = HostManager::resolveHostBySmbios($ids, $macs);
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
        // laptop (forum 18319, and #4642 in register mode). Bound as a
        // conflict, which the deploy window never approves; an admin still
        // can, for a real board swap.
        if (!$smbiosID
            && null !== MachineIdentity::hardwareClash($hostID, SmbiosIdentity::usable($ids), $mode)
        ) {
            return [$hostID, self::REASON_CONFLICT];
        }
        return [$hostID, self::_seatReason($hostID, $os)];
    }

    /**
     * The identity block as inventory field => value.
     *
     * @param array $identity the identity block from the request
     *
     * @return array
     */
    private static function _reportedIds(array $identity)
    {
        $ids = [];
        foreach (self::IDENTITY_MAP as $key => $field) {
            $ids[$field] = MachineIdentity::reportedValue($identity, $key, $field);
        }
        return $ids;
    }

    /**
     * Whether register mode refuses to take a request for its host (#4642):
     * the answer the boot menu gives the same machine. The firmware names
     * another host, or it names none and the hardware contradicts the host.
     * The live resolver asks only for serials, which covers no UUID.
     *
     * @param array $identity the identity block from the request
     * @param int   $hostID   the host of the request
     *
     * @throws \RuntimeException 409 when a read failed, as _resolve()
     *
     * @return bool
     */
    private static function _registerModeRefuses(array $identity, $hostID)
    {
        // A failed read does not throw. It looks like nothing that refuses.
        $failed = PDODB::$failedQueries;
        $mode = SmbiosIdentity::mode(FOGCore::getSetting('FOG_HOST_IDENTIFY_SMBIOS'));
        if ('register' !== $mode) {
            return false;
        }
        $ids = self::_reportedIds($identity);
        $smbiosID = (int)HostManager::resolveHostBySmbios($ids, self::_macs($identity['macs'] ?? []));
        $refuses = $smbiosID
            ? $smbiosID !== (int)$hostID
            : null !== MachineIdentity::hardwareClash($hostID, SmbiosIdentity::usable($ids), $mode);
        if ($failed !== PDODB::$failedQueries) {
            throw new \RuntimeException('enrollment_identity_unread', 409);
        }
        return $refuses;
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
     * A MAC alone may name the pending host the row is bound to when an admin
     * approves it, or when the row made that host (#4509).
     *
     * @param AgentEnrollment $row  the request
     * @param bool            $auto whether no admin decides
     *
     * @throws \RuntimeException 409 when the identity no longer resolves to the row's host
     *
     * @return void
     */
    public static function guardDirectoryIdentity(AgentEnrollment $row, $auto = false)
    {
        $identity = json_decode((string)$row->get('identity'), true) ?: [];
        $meta = $identity['_directoryIdentity'] ?? [];
        if (empty($meta['required'])) {
            return;
        }
        $macMayNameBoundHost = !$auto || self::REASON_UNKNOWN === $row->get('reason');
        $resolved = MachineIdentity::resolve($identity, true, $macMayNameBoundHost ? (int)$row->get('hostID') : 0);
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
     * @return string|false false when it does not encode
     */
    private static function _storedIdentity(array $identity, $required)
    {
        if ($required) {
            $identity['_directoryIdentity'] = ['required' => true];
        }
        return json_encode($identity);
    }

    /**
     * Binds a pending identity conflict that has no host yet, when its
     * stored identity now resolves to one. When nothing names the machine
     * any more, it becomes a pending host, as on first contact.
     *
     * Each request is resolved the way its first contact was: by the live
     * directory identity when the agent asked for it, else by _resolve().
     *
     * A conflict with no host cannot be approved unless the admin selects a
     * host (_approveSelected()). A conflict that has a host is left alone
     * here. The admin removes the cause, for example a stray MAC on another
     * host. Then the next poll binds the request here, and the admin can
     * approve it. Only the stored identity
     * is resolved, the same one guardDirectoryIdentity() checks at
     * issuance, never the identity in the poll. The reason stays
     * identity-conflict, so only an admin's click approves the request.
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
        $macs = self::_macs($identity['macs'] ?? []);
        if (empty($identity['_directoryIdentity']['required'])) {
            // Without the feature, a conflict has no host when the MACs tie
            // (#4506), when no MAC was free at first contact (#4507), or when
            // the list is too long, which _resolve() answers the same way
            // each time.
            list($hostID, $reason) = self::_resolve($identity, $macs, (string)$Row->get('os'));
            if ($hostID < 1 && self::REASON_CONFLICT === $reason) {
                return;
            }
        } else {
            $resolved = MachineIdentity::resolve($identity, true);
            if ('conflict' === $resolved['status']) {
                return;
            }
            $hostID = (int)$resolved['host_id'];
        }
        if ($hostID < 1 && !empty($macs)) {
            // Nothing names this machine now, for example after the admin
            // removed a shared adapter's MAC from another host. It becomes
            // a pending host, as on first contact.
            $Created = self::_createPendingHost($Row, $identity, $macs);
            $hostID = $Created ? (int)$Created->get('id') : 0;
        }
        if ($hostID < 1) {
            return;
        }
        $Row->set('hostID', $hostID);
        // The reason stays identity-conflict, so _autoApproval() never
        // approves this request: an admin always clicks Approve.
        self::_audit($Row, 'waiting: identity-conflict, now bound to host ' . (int)$Row->get('hostID'));
    }

    /**
     * Makes a waiting request an identity conflict when only a MAC ties it to
     * a pending host that it did not make (#4509).
     *
     * First contact binds no request that way. This is for a row an older
     * version bound, and for a host whose hardware no longer matches. The
     * host stays on the row, so an admin can still approve it.
     *
     * @param AgentEnrollment $Row the pending request
     *
     * @return void
     */
    private static function _conflictOnPendingHost(AgentEnrollment $Row)
    {
        $hostID = (int)$Row->get('hostID');
        // An unknown-host row made its host. The other two wait for an admin.
        $skip = [self::REASON_UNKNOWN, self::REASON_CONFLICT, self::REASON_REMOVED];
        if ($hostID < 1
            || in_array($Row->get('reason'), $skip, true)
            || !(new Host($hostID))->get('pending')
        ) {
            return;
        }
        $identity = json_decode((string)$Row->get('identity'), true) ?: [];
        if (empty($identity['_directoryIdentity']['required'])
            || 'conflict' !== MachineIdentity::resolve($identity, true)['status']
            || $hostID !== MachineIdentity::resolve($identity, true, $hostID)['host_id']
        ) {
            return;
        }
        $Row->set('reason', self::REASON_CONFLICT);
        self::_audit($Row, 'waiting: identity-conflict, only a MAC address names the pending host ' . $hostID);
    }

    /**
     * Makes a waiting request an identity conflict when register mode now
     * refuses its host (#4642). The request can be older than the mode, and a
     * token or a recent deploy must not approve it then. The host stays on the
     * row, so an admin can still approve it.
     *
     * @param AgentEnrollment $Row the pending request
     *
     * @return void
     */
    private static function _conflictInRegisterMode(AgentEnrollment $Row)
    {
        $hostID = (int)$Row->get('hostID');
        // An unknown-host row made its host. The other two wait for an admin.
        $skip = [self::REASON_UNKNOWN, self::REASON_CONFLICT, self::REASON_REMOVED];
        if ($hostID < 1 || in_array($Row->get('reason'), $skip, true)) {
            return;
        }
        $identity = json_decode((string)$Row->get('identity'), true) ?: [];
        if (!self::_registerModeRefuses($identity, $hostID)) {
            return;
        }
        $Row->set('reason', self::REASON_CONFLICT);
        self::_audit($Row, 'waiting: identity-conflict, register mode does not take this machine for host ' . $hostID);
    }

    /**
     * The two approvals that need no click. Returns the via, or '' when
     * the request has to wait for an admin.
     *
     * @param AgentEnrollment $Row     the request
     * @param string          $token   the token presented, if any
     * @param int             $tokenID set to the ID of the token, for _issueNow()
     *
     * @return string
     */
    private static function _autoApproval(AgentEnrollment $Row, $token, &$tokenID = 0)
    {
        // A request bound to no host has nothing to approve. It waits as
        // pending, so the agent gets a 202 and the admin sees the row
        // (forum 18319), not a 409 from the guard below on each poll.
        if ((int)$Row->get('hostID') < 1 || self::VIA_REOPENED === $Row->get('decidedVia')) {
            return '';
        }
        // Only an admin's click approves an identity conflict. A token or a
        // recent deploy never does. The legacy resolver binds a conflict at
        // first contact. _bindFromStoredIdentity() binds a conflict that
        // had no host on a later poll.
        // The same holds for a removed seat: the agent still holds its key
        // and maybe a valid token, so only an admin's click binds it again.
        if (in_array(
            $Row->get('reason'),
            [self::REASON_CONFLICT, self::REASON_REMOVED],
            true
        )) {
            return '';
        }
        self::guardDirectoryIdentity($Row, true);
        if ('' !== $token && self::_consumeToken($token, $tokenID)) {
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
     * @param string $token   the token as presented
     * @param int    $tokenID set to the ID of the token, for _returnToken()
     *
     * @return bool
     */
    private static function _consumeToken($token, &$tokenID = 0)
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
        $tokenID = (int)$Token->get('id');
        $expires = (string)$Token->get('expires');
        if (self::validDate($expires) && self::niceDate($expires) < self::niceDate()) {
            return false;
        }
        $uses = (int)$Token->get('uses');
        if (0 === $uses) {
            return false;
        }
        if ($uses < 0) {
            return true;
        }
        // One statement takes the use, so two requests cannot both take the
        // last one, and a failed write takes none (#4545).
        self::$DB->query(
            'UPDATE `agentEnrollToken` SET `atUses` = `atUses` - 1 WHERE `atID` = :id AND `atUses` > 0',
            [],
            ['id' => (int)$Token->get('id')]
        );
        return !self::$DB->error && 1 === self::$DB->affectedRows();
    }

    /**
     * Gives back the use _consumeToken() took for a request that was not
     * issued after all. An unlimited token has none to give back, and a revoked
     * one has no row.
     *
     * Call it after the transaction: in it, a rollback takes the use again. It
     * never throws, and it takes the ID because the text of a refused
     * statement holds the bound values, which must not be the hash.
     *
     * @param int             $tokenID the token
     * @param AgentEnrollment $Row     the request
     *
     * @return void
     */
    private static function _returnToken($tokenID, AgentEnrollment $Row)
    {
        try {
            self::$DB->query(
                'UPDATE `agentEnrollToken` SET `atUses` = `atUses` + 1 WHERE `atID` = :id AND `atUses` >= 0',
                [],
                ['id' => (int)$tokenID]
            );
            $failed = self::$DB->error ? 'database error ' . (int)self::$DB->errorCode : '';
        } catch (\Throwable $e) {
            $failed = self::shortName($e);
        }
        if ('' !== $failed) {
            error_log(
                sprintf(
                    'FOG agent enroll: enrollment %d got no certificate, and the use of its token could not be given back: %s',
                    (int)$Row->get('id'),
                    $failed
                )
            );
        }
    }

    /**
     * Creates the pending host an unknown machine becomes, with an
     * inventory row carrying the firmware identity so the next boot or
     * request resolves to it.
     *
     * The caller of this public route proves nothing about a MAC, so the new
     * host gets only the MACs that no host holds, pending or approved. It
     * never moves one (#4507).
     *
     * @param AgentEnrollment $Row      the request
     * @param array           $identity the identity block
     * @param array           $macs     validated MACs, at least one
     *
     * @throws \RuntimeException 409 when the agent has to try again
     *
     * @return Host|null the new host, or null when no MAC is free
     */
    private static function _createPendingHost(AgentEnrollment $Row, array $identity, array $macs)
    {
        $found = self::_freeMacs($macs);
        if ($found['reserved']) {
            // A temporary maintenance host reserved one after the check in
            // handle() (#3146). It is not a taken MAC: the reservation ends,
            // so nothing is stored and the agent asks again.
            throw new \RuntimeException('enrollment_host_save_failed', 409);
        }
        $kept = $found['held'];
        $macs = $found['free'];
        if (empty($macs)) {
            return null;
        }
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
            // No addPriMAC() either: Host::save() writes the primary with an
            // upsert, which moves a MAC another request just stored.
            ->plainInsert();
        try {
            $hostSaved = $Host->save();
        } catch (DuplicateKey $e) {
            // A host took the name after the loop above (#2928). Nothing is
            // written yet, so the agent's next poll picks a free name.
            throw new \RuntimeException('enrollment_host_name_taken', 409);
        } catch (\RuntimeException $e) {
            // The save refused before it wrote the host row (#3146).
            if (409 !== $e->getCode()) {
                throw $e;
            }
            throw new \RuntimeException('enrollment_host_save_failed', 409, $e);
        }
        // After save, not before: a hostMAC row needs the host's id.
        $primary = false;
        try {
            foreach ($hostSaved ? $macs : [] as $mac) {
                $stored = self::_storeFreeMac($Host, $mac, !$primary);
                if (null === $stored) {
                    $kept[] = $mac;
                    continue;
                }
                if (!$stored) {
                    $hostSaved = false;
                    break;
                }
                $primary = true;
            }
        } catch (\Throwable $e) {
            // It goes with the error, unless another request uses it.
            $Host->removeHalfMade();
            if ($e instanceof \RuntimeException && 409 === $e->getCode()) {
                // The MAC is being assigned just now: the agent asks again.
                throw new \RuntimeException('enrollment_host_save_failed', 409, $e);
            }
            throw $e;
        }
        if (!$hostSaved || !$primary) {
            // The host or one of its MACs did not store (#2968), or other
            // hosts took every MAC: do not bind the enrollment to a host
            // the agent cannot be found by. 409, as for a taken name: the
            // route answers only 400/403/409, and the agent's next poll tries
            // again. The host row this call wrote is removed first: nothing
            // can find it by MAC, so each retry would otherwise leave one
            // more pending host behind. One that another request uses stays.
            $Host->removeHalfMade();
            throw new \RuntimeException('enrollment_host_save_failed', 409);
        }
        if (!empty($kept)) {
            self::_logKeptMacs($Row, $kept, 'another host holds them');
        }

        $ids = [];
        foreach (self::IDENTITY_MAP as $key => $field) {
            $ids[$field] = MachineIdentity::reportedValue($identity, $key, $field);
        }
        $usable = SmbiosIdentity::usable($ids);
        if (!empty($usable)) {
            $Inventory = (new Inventory())->set('hostID', $Host->get('id'));
            foreach ($usable as $field => $value) {
                $Inventory->set($field, $value);
            }
            $Inventory->save();
            $Host->noteOwnRow('inventory', $Inventory->get('id'));
        }
        return $Host;
    }

    /**
     * Stores one MAC of a new pending host, unless another host holds it.
     *
     * A plain INSERT, never addMAC(): its upsert moves a MAC that another
     * request stored after the read of the owners (#4507). A MAC that a
     * temporary maintenance host reserved after that read (#3146) counts as
     * held too, but not as the primary: the request is then refused, and the
     * agent asks again when the reservation has ended.
     *
     * @param Host   $Host    the new host
     * @param string $mac     the MAC
     * @param bool   $primary whether it is the primary MAC
     *
     * @throws \RuntimeException when the MAC lock or a read fails, or the
     *                           primary MAC is reserved (409)
     *
     * @return bool|null true when stored, null when another host holds it,
     *                   false when the write failed
     */
    private static function _storeFreeMac(Host $Host, $mac, $primary)
    {
        try {
            return $Host->storeMac($mac, $primary);
        } catch (DuplicateKey $e) {
            return null;
        } catch (\RuntimeException $e) {
            // 409 is also the answer of a MAC lock that did not come free.
            if ($primary || 409 !== $e->getCode() || !Host::hasReservedMacs([$mac])) {
                throw $e;
            }
            return null;
        }
    }

    /**
     * One log line for the MACs an enroll request did not get.
     *
     * For the server's log only: the agent is never told that a MAC it
     * reported belongs to a host.
     *
     * @param AgentEnrollment $Row  the request
     * @param array           $macs the MACs it did not get
     * @param string          $why  the reason, without a host name
     *
     * @return void
     */
    private static function _logKeptMacs(AgentEnrollment $Row, array $macs, $why)
    {
        error_log(
            sprintf(
                'FOG agent enroll: key %s from %s did not get these MACs, %s: %s',
                substr((string)$Row->get('fingerprint'), 0, 16),
                (string)$Row->get('remoteIP'),
                $why,
                implode(', ', $macs)
            )
        );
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
     * @param int             $tokenID  the token that _autoApproval() used
     *
     * @return array [int, array]
     */
    private static function _issueNow(AgentEnrollment $Row, $via, $remoteIP, $tokenID)
    {
        // What _autoApproval() decided on. It read it without the lock.
        $reason = $Row->get('reason');
        $began = $changed = false;
        $work = static function (AgentEnrollment $row) use ($via, $reason, &$began, &$changed) {
            $began = true;
            // Changed since, for example to a removed seat: it waits for an
            // admin, and the token keeps its use.
            $changed = $row->get('reason') !== $reason || self::VIA_REOPENED === $row->get('decidedVia');
            if ($changed) {
                return [202, self::_pendingPayload($row)];
            }
            $cert = self::_issue($row, $via, '');
            // Collected in this response; nothing left in the row to hand out.
            $row->set('cert', '')->save();
            return [200, self::_issuedPayload($row, $cert)];
        };
        try {
            $answer = self::_decidePending((int)$Row->get('id'), $work, true);
            if ($changed && self::VIA_TOKEN === $via) {
                self::_returnToken($tokenID, $Row);
            }
            return $answer;
        } catch (\Throwable $e) {
            // No certificate went out, and the seat was rolled back, so the
            // token keeps its use (#4569). Not when the COMMIT itself failed:
            // the server may have stored the seat, and then the use is spent.
            // It stored none when it answered that it rolled back, nor for a
            // request whose reason changed. An \Error is a fault in the code,
            // and it too left no certificate.
            $noSeat = $changed || !$began || !PDODB::commitSent() || PDODB::askedToRestart($e);
            if (self::VIA_TOKEN === $via && $noSeat) {
                self::_returnToken($tokenID, $Row);
            }
            if (!$e instanceof \RuntimeException) {
                throw $e;
            }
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
                $id = (int)$candidate->get('id');
                $denials = RemotePull::rows(
                    "SELECT aeID FROM agentEnrollment WHERE aeHostID = :host AND aeOS IN ('', :os)"
                    . ' AND (aeState = :denied OR aeReason = :removed OR aeDecidedVia = :reopened) FOR UPDATE',
                    [
                        'host' => $hostID, 'os' => $candidate->get('os'),
                        'denied' => AgentEnrollment::STATE_DENIED,
                        'removed' => self::REASON_REMOVED,
                        'reopened' => self::VIA_REOPENED
                    ]
                );
                RemotePull::rows('SELECT aeID FROM agentEnrollment WHERE aeID = :id FOR UPDATE', ['id' => $id]);
                // Read after the locks, and not locked: any seat refuses, and
                // the lock of the host keeps a new one out. For the gap that
                // a locked search takes, see _lockSeats().
                $seats = RemotePull::rows(
                    "SELECT haID FROM hostAgents WHERE haHostID = :id AND haOS IN ('', :os)",
                    ['id' => $hostID, 'os' => $candidate->get('os')]
                );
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
            || self::VIA_REOPENED === $row->get('decidedVia')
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
        if (self::VIA_ADMIN !== $via && self::VIA_REOPENED === $Row->get('decidedVia')) {
            throw new \RuntimeException('reopened enrollment requires manual approval', 409);
        }
        if (Seat::MARKER_CSR === $Row->get('csr')) {
            throw new \RuntimeException('the agent must check in before approval', 409);
        }
        // The automatic paths keep their strict rule on the locked row too.
        self::guardDirectoryIdentity($Row, self::VIA_ADMIN !== $via);
        $hostID = (int)$Row->get('hostID');
        $failed = PDODB::$failedQueries;
        $Host = new Host($hostID);
        $usable = $Host->isValid() && !$Host->isMaintenanceOnly();
        // A failed read looks like a host that is gone, or a regular one.
        if ($failed !== PDODB::$failedQueries) {
            throw self::_unread();
        }
        if (!$usable) {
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
            ->set('decisionVersion', bin2hex(random_bytes(16)))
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
        if (!$saved) {
            throw new \RuntimeException('could not store the enrollment', 500);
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
            throw new \RuntimeException(self::NOT_CONFIGURED, 503);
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
        exec($cmd, $lines, $status);
        $output = implode("\n", $lines);
        $leaf = file_exists($outfile) ? file_get_contents($outfile) : '';
        $chain = file_exists($chainfile) ? file_get_contents($chainfile) : '';
        foreach ([$csrfile, $hostfile, $outfile, $chainfile] as $tmp) {
            if (file_exists($tmp)) {
                unlink($tmp);
            }
        }
        if (!$leaf) {
            // The helper's own time limit: 124, or 137 when it had to kill.
            if (124 === $status || 137 === $status) {
                throw new \RuntimeException('signing passed the time limit of 20 seconds', 503);
            }
            throw new \RuntimeException(NodeCertIssuer::reason($output) ?: 'signing failed', 503);
        }
        return [$leaf, $chain];
    }

    /**
     * Validated, lower-cased, de-duplicated MACs from the request.
     *
     * Each keeps its separators: a MAC with dashes finds no approved host in
     * _resolve(), and must not start to.
     *
     * @param mixed $macs whatever the agent sent
     *
     * @return array
     */
    private static function _macs($macs)
    {
        $out = [];
        foreach ((array)$macs as $mac) {
            if (null !== MachineIdentity::normalMac($mac)) {
                $mac = strtolower(trim($mac));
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
