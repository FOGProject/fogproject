<?php

namespace FOG\Agent;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Items\User;
use FOG\Auth\TokenScope;
use FOG\Service\ImagePull;
use FOG\Service\RemotePull;
use FOG\Util\RemoteSecret;

/**
 * An online, read-only approval check over the existing directed pairing.
 *
 * The remote evidence is scoped to one request and is never persisted.
 */
class PeerApproval
{
    const PERMISSION = 'agentpeer.read';
    const TIMEOUT = 4;
    const PEER_TIMEOUT_MS = 2000;

    /**
     * Checks the exact inbound API-token row, permission and current seat.
     *
     * @param int   $tokenID The token authenticated by the API router.
     * @param array $request The peer query.
     *
     * @return bool
     */
    public static function approved(int $tokenID, array $request): bool
    {
        return self::lookup($tokenID, $request) !== null;
    }

    /**
     * The same check as approved(), returning what it matched.
     *
     * @param int   $tokenID The token authenticated by the API router.
     * @param array $request The peer query.
     *
     * @return array|null The pairing (rsID, rsName), enrollment (aeID) and
     *                    host (hostID, hostName) of the one match, or null.
     */
    public static function lookup(int $tokenID, array $request): ?array
    {
        if ($tokenID < 1
            || !self::validRequest($request)
            || !in_array(self::PERMISSION, TokenScope::boundScopes() ?? [], true)
            || !Authorization::can(self::PERMISSION)
        ) {
            return null;
        }
        $owner = TokenScope::boundOwner();
        $scope = Authorization::scopedObjectWhere('host', '`h`.`hostID`', $owner);
        $rows = RemotePull::rows(
            'SELECT p.rsID, p.rsName, e.aeID, h.hostID, h.hostName FROM remoteServers p'
            . ' JOIN apiTokens t ON t.atID = p.rsPeerApprovalTokenID AND t.atEnabled = 1 AND t.atUserID = :owner'
            . ' AND (t.atExpires IS NULL OR t.atExpires > UTC_TIMESTAMP())'
            . ' JOIN agentEnrollment e ON e.aeFingerprint = :key AND e.aeOS = :os'
            . ' JOIN hosts h ON h.hostID = e.aeHostID AND h.hostPending = 0'
            . ' JOIN hostAgents s ON s.haHostID = e.aeHostID'
            . ' AND s.haFingerprint = e.aeFingerprint AND s.haOS = e.aeOS'
            . ' WHERE p.rsPeerApprovalTokenID = :token AND p.rsEnabled = 1'
            . " AND p.rsPin <> '' AND (p.rsPendingPin = '' OR p.rsPendingPin = p.rsPin)"
            . " AND e.aeState = 'issued' AND e.aeDecidedVia IN ('admin', 'token', 'deploy')"
            . ' AND s.haNotAfter > UTC_TIMESTAMP()'
            . ($scope ? ' AND (' . $scope . ')' : ''),
            ['key' => $request['key'], 'os' => $request['os'], 'token' => $tokenID, 'owner' => $owner]
        );
        return count($rows) === 1 ? $rows[0] : null;
    }

    /**
     * The source's answer to a peer: the match, audited, or null.
     *
     * Only a positive answer is audited. A failed audit write never turns
     * a positive answer into a refusal.
     *
     * @param int   $tokenID The token authenticated by the API router.
     * @param array $request The peer query.
     *
     * @return array|null The result of lookup(), or null for a refusal.
     */
    public static function answer(int $tokenID, array $request): ?array
    {
        $match = self::lookup($tokenID, $request);
        if ($match === null) {
            return null;
        }
        self::auditAnswer($match);
        return $match;
    }

    /**
     * Writes one audit row for a positive answer on the source server.
     *
     * A failed write never changes the answer.
     *
     * @param array $match The result of lookup().
     *
     * @return void
     */
    public static function auditAnswer(array $match): void
    {
        try {
            $owner = TokenScope::boundOwner();
            Audit::record(
                [
                    'type' => 'agent.enroll',
                    'subjectType' => 'host',
                    'subjectID' => (int)$match['hostID'],
                    'subjectLabel' => (string)$match['hostName'],
                    'renderable' => 1,
                    'text' => sprintf(
                        'approval answered for peer %s (remote server %d, token user %s, enrollment %d, host %s)',
                        $match['rsName'],
                        $match['rsID'],
                        (string)(new User((int)$owner))->get('name'),
                        $match['aeID'],
                        $match['hostName']
                    )
                ]
            );
        } catch (\Throwable $e) {
            // The answer to the peer does not depend on the audit write.
            unset($e);
        }
    }

    /**
     * Checks the wire shape before looking at any local approval.
     *
     * @param array $input The peer query.
     *
     * @return bool
     */
    public static function validRequest(array $input): bool
    {
        return is_string($input['key'] ?? null)
            && preg_match('/\A[0-9a-f]{64}\z/', $input['key'])
            && is_string($input['nonce'] ?? null)
            && preg_match('/\A[0-9a-f]{32}\z/', $input['nonce'])
            && in_array($input['os'] ?? '', ['windows', 'linux', 'darwin'], true);
    }

    /**
     * Looks up a fresh approval from the first eligible pair that confirms it.
     *
     * @param string $key Fingerprint already verified against the signed CSR.
     * @param string $os  The enrollment platform.
     *
     * @return array|null The local pairing row, or null on any refusal.
     */
    public static function request(string $key, string $os): ?array
    {
        $peers = RemotePull::rows(
            'SELECT * FROM remoteServers WHERE rsEnabled = 1 AND rsPeerApprovalPull = 1 ORDER BY rsID'
        );
        $deadline = hrtime(true) + self::TIMEOUT * 1000000000;
        foreach ($peers as $peer) {
            if (hrtime(true) >= $deadline) {
                break;
            }
            $request = ['key' => $key, 'os' => $os, 'nonce' => bin2hex(random_bytes(16))];
            if (self::outboundReady($peer) && self::validRequest($request) && self::query($peer, $request, $deadline)) {
                $peer['receivedAt'] = hrtime(true);
                return $peer;
            }
        }
        return null;
    }

    private static function query(array $peer, array $request, $deadline): bool
    {
        $checked = RemotePull::urlAllowed($peer['rsURL']);
        $bearer = RemoteSecret::decrypt($peer['rsTokenCipher']);
        $timeout = min(self::PEER_TIMEOUT_MS, (int)floor(($deadline - hrtime(true)) / 1000000));
        if ($checked === null || !$bearer || $timeout < 1) {
            return false;
        }
        $body = '';
        $started = hrtime(true);
        $result = ImagePull::fetch(
            $peer['rsURL'] . '/api/v1/agent-peer-approval',
            [
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_POSTFIELDS => json_encode($request),
                CURLOPT_TIMEOUT_MS => $timeout,
                CURLOPT_CONNECTTIMEOUT_MS => $timeout,
                CURLOPT_NOPROXY => '*'
            ] + RemotePull::curlOptions(
                $peer['rsPin'],
                $checked,
                $bearer,
                ['Accept: application/json', 'Content-Type: application/json', 'Cache-Control: no-store']
            ),
            static function ($chunk, $status) use (&$body) {
                if ($status !== 200 || strlen($body) + strlen($chunk) > 1024) {
                    return false;
                }
                $body .= $chunk;
                return true;
            }
        );
        $response = json_decode($body, true);
        $now = hrtime(true);
        return $now <= $deadline
            && ($result['status'] ?? 0) === 200
            && ($result['error'] ?? '') === ''
            && self::matches($request, $response, ($now - $started) / 1000000000);
    }

    /**
     * Checks that an answer is fresh and for this exact query.
     *
     * @param array $request The original query.
     * @param mixed $answer  The decoded response.
     * @param float $elapsed Seconds consumed by the exchange.
     *
     * @return bool
     */
    public static function matches(array $request, $answer, float $elapsed): bool
    {
        return $elapsed >= 0 && $elapsed <= self::TIMEOUT
            && is_array($answer) && ($answer['approved'] ?? false) === true
            && ($answer['nonce'] ?? null) === $request['nonce']
            && ($answer['key'] ?? null) === $request['key']
            && ($answer['os'] ?? null) === $request['os'];
    }

    /**
     * Rechecks the local pairing inside the issuance transaction.
     *
     * @param array $peer The pairing used to fetch the approval.
     *
     * @return bool
     */
    public static function stillEnabled(array $peer): bool
    {
        $rows = RemotePull::rows(
            'SELECT * FROM remoteServers WHERE rsID = :id AND rsEnabled = 1 AND rsPeerApprovalPull = 1 FOR UPDATE',
            ['id' => $peer['rsID']]
        );
        if (count($rows) !== 1 || !self::outboundReady($rows[0])) {
            return false;
        }
        foreach (['rsID', 'rsURL', 'rsName', 'rsPin', 'rsTokenCipher'] as $field) {
            if ($rows[0][$field] !== $peer[$field]) {
                return false;
            }
        }
        return self::isFresh($peer);
    }

    public static function isFresh(array $peer): bool
    {
        return hrtime(true) - $peer['receivedAt'] <= self::TIMEOUT * 1000000000;
    }

    private static function outboundReady(array $peer): bool
    {
        $pin = (string)$peer['rsPin'];
        return $pin !== '' && !empty($peer['rsTokenCipher'])
            && ($peer['rsPendingPin'] === '' || $peer['rsPendingPin'] === $pin);
    }
}
