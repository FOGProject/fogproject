<?php
/**
 * Decides whether FOGSSH may sign in to the server that answers (ADR 0070).
 *
 * PHP version 7.4+
 *
 * @category SshKnownKeys
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Net;

use FOG\Base\FOGBase;
use FOG\Boot\FosTlsPin;
use FOG\Db\PDODB;
use FOG\Items\StorageNode;
use FOG\Service\NodeWrites;

/**
 * The SSH host keys that FOG saved for the address of a storage node.
 *
 * A server is right when it has a key that the node reported (NodeSshHostKeys),
 * or a key that the table nodeSshKnownKeys has for this address and port. A
 * server that reports none, such as a NAS, has only the second. These write a
 * key there:
 *  - remember(), the first contact;
 *  - _giveToAll(), a copy for a second record of the same address;
 *  - check(), a key that FOG refused, and holdReport(), a first report that
 *    lacks a remembered key. Both only offer the key: it does not count;
 *  - accept(), a user with full access who takes an offered key.
 *
 * A row with an empty nskFingerprint is only an offer, for a node that reported
 * its keys. It never counts as a key.
 *
 * Two node records can have one address. The keys of both count, because the
 * address does not say which one is meant.
 *
 * @category SshKnownKeys
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class SshKnownKeys extends FOGBase
{
    /**
     * The names that ssh2_connect() takes for a type of key, where one type has
     * more than one signature.
     *
     * @var string[]
     */
    const RSA_METHODS = ['rsa-sha2-512', 'rsa-sha2-256', 'ssh-rsa'];
    /**
     * Every method, in the order of libssh2. libssh2 skips one that it does
     * not have.
     *
     * @var string[]
     */
    const METHODS = [
        'ecdsa-sha2-nistp256',
        'ecdsa-sha2-nistp384',
        'ecdsa-sha2-nistp521',
        'ssh-ed25519',
        'rsa-sha2-512',
        'rsa-sha2-256',
        'ssh-rsa',
        'ssh-dss',
    ];
    /**
     * The columns of an offer: its type, its hash and its fingerprint.
     *
     * @var string
     */
    private const SET_OFFER = '`nskNewType` = ?, `nskNewAlgo` = ?, `nskNewFingerprint` = ?, `nskNewTime` = NOW()';

    /**
     * The saved keys for an address, for the other methods of this class.
     *
     * Two SSH servers can share one address, each on its own port. So the
     * records with this port count alone. When none has it, every record of the
     * address counts: the reported keys are the keys of the whole machine.
     *
     * A storage node cannot read the saved keys, and signs in only to itself. So
     * its own address needs no check: the connection stays on the machine. At
     * another address (NAT) only the keys of this machine are right.
     *
     * @param string $host The address or the name that FOG connects to.
     * @param int    $port The SSH port that FOG connects to.
     *
     * @throws \RuntimeException when they cannot be read: then nobody can tell
     *                           if the key is right, and FOG must not sign in
     *
     * @return array{host: string, port: int, address: string, nodes: int[], reported: ?array, reporters: int[], known: array, offers: array}|null
     *         null when no storage node has the address, or when it is the own
     *         address of a storage node that runs this. `address` is written as
     *         in known_hosts. `nodes` is empty only on a storage node.
     *         `reported` is null when no node reported a key, and empty when no
     *         line of it is a key. `reporters` are the nodes that it comes from.
     *         `known` has the rows with a key, `offers` the rows without one.
     */
    public static function at(string $host, int $port): ?array
    {
        $plain = self::_plain($host);
        $address = self::_spelled($plain, $port);
        if (NodeWrites::active()) {
            // Not isLocalHost(): it says yes to every address when the kernel
            // may bind an address that it does not own. Never for a name: ssh2
            // looks it up again, and can get the address of another machine.
            $isOwn = false !== filter_var($plain, FILTER_VALIDATE_IP) && FosTlsPin::ownsHost($plain);
            return $isOwn ? null : [
                'host' => $host, 'port' => $port, 'address' => $address, 'nodes' => [],
                'reported' => self::_parsed(NodeSshHostKeys::ofThisMachine()), 'reporters' => [],
                'known' => [], 'offers' => []
            ];
        }
        try {
            $found = [];
            foreach (self::_records() as $record) {
                if (self::_plain((string)$record['address']) === $plain) {
                    $found[StorageNode::resolveSshPort($record['sshPort']) === $port ? 'port' : 'other'][] = $record;
                }
            }
            $nodes = [];
            $reported = null;
            $reporters = [];
            foreach ($found['port'] ?? $found['other'] ?? [] as $record) {
                $nodes[(int)$record['id']] = (int)$record['id'];
                $text = trim((string)$record['hostKeys']);
                if ('' === $text) {
                    continue;
                }
                $keys = self::_parsed(array_map('trim', explode("\n", $text)));
                $reported = array_merge($reported ?? [], $keys);
                if ($keys) {
                    $reporters[(int)$record['id']] = (int)$record['id'];
                }
            }
            if (!$nodes) {
                return null;
            }
            // The order decides which of two first contacts wins: see remember().
            sort($nodes);
            $rows = ['known' => [], 'offers' => []];
            foreach (self::_rows(
                'SELECT *, UNIX_TIMESTAMP(`nskTime`) AS `since`, UNIX_TIMESTAMP(`nskNewTime`) AS `newSince`'
                . ' FROM `nodeSshKnownKeys` WHERE `nskAddress` = ? AND `nskNodeID` IN ('
                . self::_marks($nodes) . ') ORDER BY `nskID`',
                array_merge([$address], $nodes)
            ) as $row) {
                $rows['' === (string)$row['nskFingerprint'] ? 'offers' : 'known'][] = $row;
            }
        } catch (\Throwable $e) {
            throw new \RuntimeException(self::_unchecked($address, $e->getMessage()), 0, $e);
        }
        return [
            'host' => $host, 'port' => $port, 'address' => $address, 'nodes' => $nodes,
            'reported' => $reported, 'reporters' => array_values($reporters),
            'known' => $rows['known'], 'offers' => $rows['offers']
        ];
    }

    /**
     * The key types to ask the server for: those of the rows first, then the
     * reported ones. A server has more than one key, and an update can prefer
     * another one. That is no impostor. A node reports every key that it has, so
     * it is right with each type. A row has one key of its server, and another
     * type would show another key.
     *
     * @param array $saved The answer of at().
     *
     * @return string For ssh2_connect(), empty when no key is saved
     */
    public static function methods(array $saved): string
    {
        $types = array_merge(
            array_column($saved['known'], 'nskType'),
            array_column($saved['reported'] ?? [], 'type')
        );
        $first = [];
        foreach (array_filter($types) as $type) {
            $first = array_merge($first, 'ssh-rsa' === $type ? self::RSA_METHODS : [$type]);
        }
        return $first ? implode(',', array_unique(array_merge($first, self::METHODS))) : '';
    }

    /**
     * Compares the key of the server with the saved keys.
     *
     * @param array    $saved       The answer of at().
     * @param string   $type        The key type that the server used.
     * @param callable $fingerprint fn(string $hash): string, the fingerprint of
     *                              the server as lowercase hex, '' when it
     *                              cannot be made. $hash is sha256 or sha1.
     *
     * @return string Why FOG must not sign in, or ''
     */
    public static function check(array $saved, string $type, callable $fingerprint): string
    {
        $hash = self::_hash();
        $shown = $fingerprint($hash);
        if ('' === $shown) {
            return self::_unchecked($saved['address'], "ssh2 gives no $hash fingerprint");
        }
        if (!$saved['nodes']) {
            return self::_onNode($saved, $hash, $shown);
        }
        if (self::_isReported($saved['reported'] ?? [], $hash, $shown)) {
            self::_dropOffers($saved);
            return '';
        }
        if (null === $saved['reported'] && !$saved['known']) {
            // The first contact. remember() saves the key when the sign-in worked.
            return '';
        }
        $same = [];
        foreach ($saved['known'] as $row) {
            // The hash of the row: a server that has SHA-256 now can have a
            // SHA-1 from before.
            $now = $fingerprint((string)$row['nskAlgo']);
            if ('' === $now) {
                return self::_unchecked($saved['address'], "ssh2 gives no {$row['nskAlgo']} fingerprint");
            }
            if (hash_equals((string)$row['nskFingerprint'], $now)) {
                $same[] = $row;
            }
        }
        if (null === $saved['reported']) {
            self::_giveToAll($saved, $same[0] ?? $saved['known'][0]);
        }
        if ($same) {
            self::_dropOffers($saved);
            return '';
        }
        if ([] === $saved['reported']) {
            return self::_unchecked($saved['address'], 'no line of niSshHostKeys is a key');
        }
        self::_logged(self::_write(
            'UPDATE `nodeSshKnownKeys` SET ' . self::SET_OFFER . ' WHERE `nskAddress` = ? AND `nskNodeID` IN ('
            . self::_marks($saved['nodes']) . ')',
            array_merge([$type, $hash, $shown, $saved['address']], $saved['nodes'])
        ));
        if (null !== $saved['reported']) {
            // A server that cannot report can have this address now, or share it.
            // The empty columns say that the row is only an offer.
            $rows = array_map('intval', array_column(array_merge($saved['known'], $saved['offers']), 'nskNodeID'));
            foreach (array_diff($saved['reporters'], $rows) as $node) {
                self::_logged(self::_write(
                    'INSERT INTO `nodeSshKnownKeys` (`nskNodeID`, `nskAddress`, `nskType`, `nskAlgo`,'
                    . ' `nskFingerprint`, `nskTime`, `nskNewType`, `nskNewAlgo`, `nskNewFingerprint`, `nskNewTime`)'
                    . " VALUES (?, ?, '', '', '', NOW(), ?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE"
                    . ' `nskNewType` = VALUES(`nskNewType`), `nskNewAlgo` = VALUES(`nskNewAlgo`),'
                    . ' `nskNewFingerprint` = VALUES(`nskNewFingerprint`), `nskNewTime` = VALUES(`nskNewTime`)',
                    [$node, $saved['address'], $type, $hash, $shown]
                ));
            }
            return sprintf(
                _('The SSH host key of %s is not one that this node reported. FOG did not sign in. If the node was installed again, run the FOG installer on it, then approve its new key. If it is another server, accept its key. Both are on the storage node page.'),
                $saved['address']
            );
        }
        return sprintf(
            _('The SSH host key of %s has changed. FOG did not sign in. If you replaced or reset this server, accept the new key on its storage node page.'),
            $saved['address']
        );
    }

    /**
     * check() on a storage node, for an address that this machine does not own.
     * It writes nothing: no page of this node could show an offer.
     *
     * @param array  $saved The answer of at().
     * @param string $hash  The name of the hash.
     * @param string $shown The fingerprint of the server.
     *
     * @return string Why FOG must not sign in, or ''
     */
    private static function _onNode(array $saved, string $hash, string $shown): string
    {
        if (self::_isReported($saved['reported'], $hash, $shown)) {
            return '';
        }
        if (!$saved['reported']) {
            self::logFault("SSH host key of {$saved['address']}: this node has no readable SSH host key to compare with");
        }
        return sprintf(
            _('FOG did not sign in to %s: it is another machine, and a storage node signs in only to itself.'),
            $saved['address']
        );
    }

    /**
     * Saves the key of a server after the first sign-in that worked. Does
     * nothing when a key is saved already.
     *
     * Two first contacts can run at once. The first row wins, and the other one
     * compares its server with it. A node can also report its keys since at():
     * then nothing is saved, and the server is compared with these. store() of
     * NodeSshHostKeys takes the same locks, so only one of the two is first.
     *
     * @param array    $saved       The answer of at() before the sign-in.
     * @param string   $type        As for check().
     * @param callable $fingerprint As for check().
     *
     * @throws \RuntimeException as at()
     *
     * @return string Why FOG must not use the session, or ''
     */
    public static function remember(array $saved, string $type, callable $fingerprint): string
    {
        if (null !== $saved['reported'] || $saved['known']) {
            return '';
        }
        $hash = self::_hash();
        try {
            $isFirst = self::atomic(static function () use ($saved, $type, $hash, $fingerprint): bool {
                if (self::lockReports($saved['nodes'])) {
                    return false;
                }
                // An offer without a key has the place of the first row in the table.
                self::_dropOffers($saved);
                foreach ($saved['nodes'] as $node) {
                    $fault = self::_write(
                        'INSERT INTO `nodeSshKnownKeys` (`nskNodeID`, `nskAddress`, `nskType`, `nskAlgo`,'
                        . ' `nskFingerprint`, `nskTime`) VALUES (?, ?, ?, ?, ?, NOW())',
                        [$node, $saved['address'], $type, $hash, $fingerprint($hash)]
                    );
                    if (null !== $fault && 1062 === (int)($fault->errorInfo[1] ?? 0)) {
                        // Stop here: a row for the next record would make the key of
                        // this server count too.
                        return false;
                    }
                    self::_logged($fault);
                }
                return true;
            });
        } catch (\Throwable $e) {
            return self::_unchecked($saved['address'], $e->getMessage());
        }
        if ($isFirst) {
            return '';
        }
        $saved = self::at($saved['host'], $saved['port']);
        if (null === $saved) {
            return '';
        }
        // Still nothing there: the transaction of a caller sees the old rows.
        return null === $saved['reported'] && !$saved['known']
            ? self::_unchecked($saved['address'], 'the key that another request saved cannot be read')
            : self::check($saved, $type, $fingerprint);
    }

    /**
     * Runs work in one transaction, again after a deadlock. Inside a
     * transaction of the caller it is a part of that one.
     *
     * @param callable $work The work. It must be safe to run again.
     *
     * @throws \Throwable what $work or the server threw
     *
     * @return mixed What $work returned
     */
    public static function atomic(callable $work)
    {
        return self::$DB->hasActiveTransaction() ? $work() : self::$DB->retryTransaction($work);
    }

    /**
     * Locks the identity rows of node records until the transaction ends. Until
     * then no report and no approval changes their reported keys.
     *
     * @param int[] $nodes The node records.
     *
     * @throws \PDOException when they cannot be locked or read
     *
     * @return bool true when one of them has reported keys now, also when the
     *              transaction read the table before
     */
    public static function lockReports(array $nodes): bool
    {
        $rows = self::_rows(
            'SELECT `niSshHostKeys` FROM `nodeIdentities` WHERE `niNodeID` IN ('
            . self::_marks($nodes) . ') ORDER BY `niNodeID` FOR UPDATE',
            array_values($nodes)
        );
        return '' !== trim(implode('', array_column($rows, 'niSshHostKeys')));
    }

    /**
     * Deletes what a stored report makes needless: the offers without a key, the
     * keys that the report has, and each row of an address that its node has no
     * more. Another accepted key stays: it is the key of a server that shares
     * the address.
     *
     * @param int[]    $nodes The node records of the report.
     * @param string[] $lines The reported keys (NodeSshHostKeys::isKey()).
     *
     * @throws \PDOException when the rows cannot be read
     *
     * @return void
     */
    public static function forget(array $nodes, array $lines): void
    {
        $gone = [''];
        foreach (self::_parsed($lines) as $key) {
            // A row can have either hash. They differ in length.
            array_push($gone, hash('sha256', $key['key']), hash('sha1', $key['key']));
        }
        self::_logged(self::_write(
            'DELETE FROM `nodeSshKnownKeys` WHERE `nskNodeID` IN ('
            . self::_marks($nodes) . ') AND `nskFingerprint` IN (' . self::_marks($gone) . ')',
            array_merge(array_values($nodes), $gone)
        ));
        $rows = self::_rows(
            'SELECT `nskID`, `nskNodeID`, `nskAddress` FROM `nodeSshKnownKeys` WHERE `nskNodeID` IN ('
            . self::_marks($nodes) . ')',
            array_values($nodes)
        );
        $left = array_values(array_diff(array_column($rows, 'nskID'), array_column(self::_current($rows), 'nskID')));
        if ($left) {
            self::_logged(self::_write(
                'DELETE FROM `nodeSshKnownKeys` WHERE `nskID` IN (' . self::_marks($left) . ')',
                $left
            ));
        }
    }

    /**
     * Deletes the rows of a node whose waiting node key is about to be approved,
     * when it has reported keys. The approval empties these, and a row with an
     * accepted key would refuse the new keys then. Without reported keys the
     * rows stay: they are remembered keys, and they still count.
     *
     * @param int    $nodeID      The node record.
     * @param string $fingerprint The fingerprint of the waiting node key.
     *
     * @return void
     */
    public static function forgetForApproval(int $nodeID, string $fingerprint): void
    {
        self::_logged(self::_write(
            'DELETE FROM `nodeSshKnownKeys` WHERE `nskNodeID` IN (SELECT `niNodeID` FROM `nodeIdentities`'
            . " WHERE `niNodeID` = ? AND `niSshHostKeys` <> '' AND `niPendingKey` IS NOT NULL"
            . ' AND `niPendingFingerprint` = ?)',
            [$nodeID, $fingerprint]
        ));
    }

    /**
     * Keeps the remembered keys when a first report lacks one of them. Who holds
     * the storage password can enroll a node key, and must not replace the key
     * of a server with that. The first reported key becomes the offer.
     *
     * The remembered keys of every record at the same address and port count: the
     * reported keys would open the address for all of them. A node that has
     * reported keys can change them, and a saved key beside reported ones is no
     * remembered key. A row without a key is only an offer. Both hold nothing.
     * Call it with the locks of lockReports().
     *
     * @param int[]    $nodes       The node records of the report.
     * @param string   $fingerprint The node key that signed it.
     * @param string[] $lines       The reported keys (NodeSshHostKeys::isKey()).
     *
     * @throws \PDOException when the rows cannot be read
     *
     * @return bool true when the report must not be stored
     */
    public static function holdReport(array $nodes, string $fingerprint, array $lines): bool
    {
        $keys = self::_parsed($lines);
        $first = array_column(self::_rows(
            'SELECT `niNodeID` FROM `nodeIdentities` WHERE `niNodeID` IN (' . self::_marks($nodes) . ')'
            . " AND `niFingerprint` = ? AND COALESCE(`niSshHostKeys`, '') = '' FOR UPDATE",
            array_merge(array_values($nodes), [$fingerprint])
        ), 'niNodeID');
        // Where each record without reported keys is now. A row of an address or
        // a port that its node has no more stops nothing.
        $places = [];
        foreach ($first ? self::_records() : [] as $record) {
            if ('' === trim((string)$record['hostKeys'])) {
                $places[(int)$record['id']][self::_spelled(
                    self::_plain((string)$record['address']),
                    StorageNode::resolveSshPort($record['sshPort'])
                )] = true;
            }
        }
        $mine = [];
        foreach ($first as $node) {
            $mine += $places[(int)$node] ?? [];
        }
        $rows = $mine ? self::_rows(
            'SELECT `nskID`, `nskNodeID`, `nskAddress`, `nskAlgo`, `nskFingerprint` FROM `nodeSshKnownKeys`'
            . " WHERE `nskFingerprint` <> '' AND `nskAddress` IN (" . self::_marks($mine) . ') FOR UPDATE',
            array_keys($mine)
        ) : [];
        $isHeld = false;
        foreach ($rows as $row) {
            if (!isset($places[(int)$row['nskNodeID']][$row['nskAddress']])
                || self::_isReported($keys, (string)$row['nskAlgo'], (string)$row['nskFingerprint'])
            ) {
                continue;
            }
            $isHeld = true;
            self::_logged(self::_write(
                'UPDATE `nodeSshKnownKeys` SET ' . self::SET_OFFER . ' WHERE `nskID` = ?',
                [$keys[0]['type'], self::_hash(), hash(self::_hash(), $keys[0]['key']), (int)$row['nskID']]
            ));
        }
        return $isHeld;
    }

    /**
     * What the storage node page shows.
     *
     * @param int $nodeID The node record.
     *
     * @throws \RuntimeException when the keys cannot be read
     *
     * @return array{state: string, since: int, key: string, accepted: array, offers: array}
     *         state is reported, known or none, for the main address and the SSH
     *         port of the node. key is the remembered one there. accepted has
     *         the saved keys that the page lists: see _accepted().
     *         offers has each key that waits for accept(), for every address
     *         that the node has now and for any port: each one stops something.
     *         The key of an offer is empty when its row has none.
     */
    public static function ofNode(int $nodeID): array
    {
        $answer = ['state' => 'none', 'since' => 0, 'key' => '', 'accepted' => [], 'offers' => []];
        $saved = null;
        foreach (self::_records() as $record) {
            if ((int)$record['id'] === $nodeID) {
                // The main address is the first one.
                $saved = self::at((string)$record['address'], StorageNode::resolveSshPort($record['sshPort']));
                break;
            }
        }
        if (null !== ($saved['reported'] ?? null)) {
            $answer['state'] = 'reported';
            $answer['accepted'] = self::_accepted($nodeID);
        } else {
            foreach ($saved['known'] ?? [] as $row) {
                if ('none' === $answer['state'] || (int)$row['nskNodeID'] === $nodeID) {
                    $answer['state'] = 'known';
                    $answer['since'] = (int)$row['since'];
                    $answer['key'] = self::shown((string)$row['nskAlgo'], (string)$row['nskFingerprint']);
                }
            }
        }
        $offers = self::_rows(
            'SELECT *, UNIX_TIMESTAMP(`nskTime`) AS `since`, UNIX_TIMESTAMP(`nskNewTime`) AS `newSince`'
            . ' FROM `nodeSshKnownKeys` WHERE `nskNodeID` = ? AND `nskNewFingerprint` IS NOT NULL ORDER BY `nskID`',
            [$nodeID]
        );
        foreach (self::_current($offers) as $row) {
            $answer['offers'][] = [
                'address' => (string)$row['nskAddress'],
                'type' => (string)$row['nskType'],
                'key' => '' === (string)$row['nskFingerprint']
                    ? '' : self::shown((string)$row['nskAlgo'], (string)$row['nskFingerprint']),
                'since' => (int)$row['since'],
                'newType' => (string)$row['nskNewType'],
                'newKey' => self::shown((string)$row['nskNewAlgo'], (string)$row['nskNewFingerprint']),
                'newSince' => (int)$row['newSince'],
            ];
        }
        return $answer;
    }

    /**
     * Accepts an offered key for its address and port, for every record that has
     * the same offer there. It replaces the remembered or accepted key of these
     * rows. Keys that a node reported still count beside it.
     *
     * Only a key that FOG refused or that a report offered can be accepted, and
     * only the one that the page showed: the server can show another one by now.
     * An offer for an address that its node left stays as it is. Call it in a
     * transaction with the audit row.
     *
     * @param int    $nodeID The node record.
     * @param string $posted The new key as shown() wrote it.
     *
     * @return string|null The change for the audit log, null when no such key
     *                     waits
     */
    public static function accept(int $nodeID, string $posted): ?string
    {
        $changes = [];
        $rows = self::_rows(
            'SELECT * FROM `nodeSshKnownKeys` WHERE `nskNodeID` = ? AND `nskNewFingerprint` IS NOT NULL FOR UPDATE',
            [$nodeID]
        );
        foreach (self::_current($rows) as $row) {
            $new = self::shown((string)$row['nskNewAlgo'], (string)$row['nskNewFingerprint']);
            if (!hash_equals($new, $posted)) {
                continue;
            }
            $same = self::_current(self::_rows(
                'SELECT `nskID`, `nskNodeID`, `nskAddress` FROM `nodeSshKnownKeys` WHERE `nskAddress` = ? AND `nskNewAlgo` = ?'
                . ' AND `nskNewFingerprint` = ? FOR UPDATE',
                [$row['nskAddress'], $row['nskNewAlgo'], $row['nskNewFingerprint']]
            ));
            // MySQL sets the columns from left to right.
            self::$DB->link()->prepare(
                'UPDATE `nodeSshKnownKeys` SET `nskType` = `nskNewType`, `nskAlgo` = `nskNewAlgo`,'
                . ' `nskFingerprint` = `nskNewFingerprint`, `nskTime` = NOW(), `nskNewType` = NULL,'
                . ' `nskNewAlgo` = NULL, `nskNewFingerprint` = NULL, `nskNewTime` = NULL WHERE `nskID` IN ('
                . self::_marks($same) . ')'
            )->execute(array_map('intval', array_column($same, 'nskID')));
            $changes[] = '' === (string)$row['nskFingerprint']
                ? sprintf('SSH host key of %s: %s accepted beside the reported keys', $row['nskAddress'], $new)
                : sprintf(
                    'SSH host key of %s: %s in place of %s',
                    $row['nskAddress'],
                    $new,
                    self::shown((string)$row['nskAlgo'], (string)$row['nskFingerprint'])
                );
        }
        return $changes ? implode('; ', $changes) : null;
    }

    /**
     * Removes a saved key for its address and port, from every record that
     * has it there. Only for a node whose own reported keys count there: the
     * address stays checked then. Call it in a transaction with the audit row.
     *
     * @param int    $nodeID The node record.
     * @param int    $rowID  The id of the key in ofNode().
     * @param string $posted The key as shown() wrote it.
     *
     * @throws \RuntimeException when the keys cannot be read
     *
     * @return string|null The change for the audit log, null when that key is
     *                     not saved any more or must stay
     */
    public static function remove(int $nodeID, int $rowID, string $posted): ?string
    {
        // An approval that empties the reported keys waits until the end.
        self::lockReports([$nodeID]);
        foreach (self::_accepted($nodeID) as $key) {
            if ($rowID !== $key['id'] || !$key['removable'] || !hash_equals($key['key'], $posted)) {
                continue;
            }
            $st = self::$DB->link()->prepare(
                'DELETE FROM `nodeSshKnownKeys` WHERE `nskAddress` = ? AND `nskFingerprint` = ?'
            );
            $st->execute([$key['address'], $key['fingerprint']]);
            return $st->rowCount() > 0
                ? sprintf('SSH host key of %s: saved key %s removed', $key['address'], $posted) : null;
        }
        return null;
    }

    /**
     * A fingerprint as "ssh-keygen -l" writes it, so that a person can compare.
     *
     * @param string $hash The name of the hash.
     * @param string $hex  The fingerprint in hex.
     *
     * @return string
     */
    public static function shown(string $hash, string $hex): string
    {
        return strtoupper($hash) . ':' . rtrim(base64_encode((string)@hex2bin($hex)), '=');
    }

    /**
     * The best hash that this server can make of a host key. ext-ssh2 has
     * SHA-256 only in newer versions.
     */
    private static function _hash(): string
    {
        return defined('SSH2_FINGERPRINT_SHA256') ? 'sha256' : 'sha1';
    }

    /** One spelling of an address: a name can have other letter case. */
    private static function _plain(string $host): string
    {
        return strtolower((string)self::canonicalIP($host));
    }

    /** An address of _plain() and its port, as known_hosts writes them. */
    private static function _spelled(string $plain, int $port): string
    {
        return 22 === $port ? $plain : "[$plain]:$port";
    }

    /** The address and the port that _spelled() got. */
    private static function _split(string $address): array
    {
        return 1 === preg_match('/^\[(.*)\]:(\d+)$/', $address, $m) ? [$m[1], (int)$m[2]] : [$address, 22];
    }

    /** The type and the binary key of each line that is a key. */
    private static function _parsed(array $lines): array
    {
        $keys = [];
        foreach (array_filter($lines, [NodeSshHostKeys::class, 'isKey']) as $line) {
            list($type, $key) = explode(' ', $line);
            $keys[] = ['type' => $type, 'key' => (string)base64_decode($key, true)];
        }
        return $keys;
    }

    /** Is this the fingerprint of one of the keys of _parsed()? */
    private static function _isReported(array $keys, string $hash, string $fingerprint): bool
    {
        foreach ($keys as $key) {
            if (hash_equals(hash($hash, $key['key']), $fingerprint)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Takes away every offer for the address and port of at(), because the right
     * server answers there. Without an offer it writes nothing.
     */
    private static function _dropOffers(array $saved): void
    {
        $where = ' AND `nskAddress` = ? AND `nskNodeID` IN (' . self::_marks($saved['nodes']) . ')';
        $binds = array_merge([$saved['address']], $saved['nodes']);
        if ($saved['offers']) {
            self::_logged(self::_write("DELETE FROM `nodeSshKnownKeys` WHERE `nskFingerprint` = ''" . $where, $binds));
        }
        if (array_filter(array_column($saved['known'], 'nskNewFingerprint'))) {
            self::_logged(self::_write(
                'UPDATE `nodeSshKnownKeys` SET `nskNewType` = NULL, `nskNewAlgo` = NULL,'
                . " `nskNewFingerprint` = NULL, `nskNewTime` = NULL WHERE `nskFingerprint` <> ''" . $where,
                $binds
            ));
        }
    }

    /** The rows whose node still has their address, at any port. */
    private static function _current(array $rows): array
    {
        $has = [];
        foreach ($rows ? self::_records() : [] as $record) {
            $has[(int)$record['id']][self::_plain((string)$record['address'])] = true;
        }
        return array_values(array_filter($rows, static function (array $row) use ($has): bool {
            return isset($has[(int)$row['nskNodeID']][self::_split((string)$row['nskAddress'])[0]]);
        }));
    }

    /**
     * The saved keys that ofNode() lists and remove() takes: each key of this
     * node for an address that it still has, and each key of another record that
     * counts there. A key that two records have is there once.
     *
     * removable is true only when this node reported keys that count at the
     * place. Without them the next server there would be a first contact, which
     * nobody checks.
     */
    private static function _accepted(int $nodeID): array
    {
        $places = [];
        $keys = [];
        $rows = self::_rows(
            'SELECT `nodeSshKnownKeys`.*, `ngmMemberName` FROM `nodeSshKnownKeys`'
            . ' JOIN `nfsGroupMembers` ON `ngmID` = `nskNodeID`'
            . " WHERE `nskFingerprint` <> '' ORDER BY `nskNodeID` <> ?, `nskID`",
            [$nodeID]
        );
        foreach (self::_current($rows) as $row) {
            $address = (string)$row['nskAddress'];
            $places[$address] = $places[$address] ?? self::at(...self::_split($address));
            $nodes = $places[$address]['nodes'] ?? [];
            $isOwn = (int)$row['nskNodeID'] === $nodeID;
            if (!$isOwn && array_diff([$nodeID, (int)$row['nskNodeID']], $nodes)) {
                continue;
            }
            $key = self::shown((string)$row['nskAlgo'], (string)$row['nskFingerprint']);
            $keys["$address $key"] = $keys["$address $key"] ?? [
                'id' => (int)$row['nskID'],
                'address' => $address,
                'key' => $key,
                'fingerprint' => (string)$row['nskFingerprint'],
                'node' => $isOwn ? '' : (string)$row['ngmMemberName'],
                'removable' => in_array($nodeID, $places[$address]['reporters'] ?? [], true),
            ];
        }
        return array_values($keys);
    }

    /** The text for a check that could not be made. The cause goes to the log. */
    private static function _unchecked(string $address, string $cause): string
    {
        self::logFault("SSH host key of $address: $cause");
        return sprintf(
            _('FOG could not check the SSH host key of %s, so it did not sign in. This does not say that the key is wrong. The FOG error log has the cause.'),
            $address
        );
    }

    /**
     * Every address of every node record, the main address first, with the
     * SSH port of the record and the keys that the node reported.
     *
     * The addresses are compared in PHP: an IPv6 address has many spellings.
     */
    private static function _records(): array
    {
        $reported = ' LEFT JOIN `nodeIdentities` ON `niNodeID` = `ngmID`';
        return array_merge(
            self::_rows(
                'SELECT `ngmID` AS `id`, `ngmHostname` AS `address`, `ngmSshPort` AS `sshPort`,'
                . ' `niSshHostKeys` AS `hostKeys` FROM `nfsGroupMembers`' . $reported,
                []
            ),
            self::_rows(
                'SELECT `ngmID` AS `id`, `naAddress` AS `address`, `ngmSshPort` AS `sshPort`,'
                . ' `niSshHostKeys` AS `hostKeys` FROM `nodeAddresses` JOIN `nfsGroupMembers` ON `ngmID` = `naStorageNodeID`' . $reported,
                []
            )
        );
    }

    /**
     * Gives a record that joined the address later the key of another record.
     * The key then stays known when that one goes, and the page of each record
     * can accept a new key.
     */
    private static function _giveToAll(array $saved, array $row): void
    {
        foreach (array_diff($saved['nodes'], array_map('intval', array_column($saved['known'], 'nskNodeID'))) as $node) {
            self::_logged(self::_write(
                'INSERT IGNORE INTO `nodeSshKnownKeys` (`nskNodeID`, `nskAddress`, `nskType`, `nskAlgo`,'
                . ' `nskFingerprint`, `nskTime`) SELECT ?, `nskAddress`, `nskType`, `nskAlgo`,'
                . ' `nskFingerprint`, `nskTime` FROM `nodeSshKnownKeys` WHERE `nskID` = ?',
                [$node, (int)$row['nskID']]
            ));
        }
    }

    /** One placeholder for each value of a list. */
    private static function _marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    /** The rows of a SELECT. */
    private static function _rows(string $sql, array $binds): array
    {
        $statement = self::$DB->link()->prepare($sql);
        $statement->execute($binds);
        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Runs a write that must not decide about the sign-in.
     *
     * @throws \PDOException when the error ended the transaction of a caller,
     *                       whose own work is gone then
     *
     * @return \PDOException|null The error, null when it worked
     */
    private static function _write(string $sql, array $binds): ?\PDOException
    {
        try {
            self::$DB->link()->prepare($sql)->execute($binds);
        } catch (\PDOException $e) {
            if (PDODB::askedToRestart($e) && self::$DB->hasActiveTransaction()) {
                throw $e;
            }
            return $e;
        }
        return null;
    }

    /** Writes the error of _write() to the log. */
    private static function _logged(?\PDOException $fault): void
    {
        if (null !== $fault) {
            self::logFault('SSH host keys: ' . $fault->getMessage());
        }
    }
}
