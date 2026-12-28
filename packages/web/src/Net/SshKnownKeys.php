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
 * A key that the node reported itself wins (NodeSshHostKeys). A server that
 * reports none, such as a NAS, has the key of the first sign-in that worked, in
 * the table nodeSshKnownKeys. These write a key there:
 *  - remember(), the first contact;
 *  - _giveToAll(), a copy for a second record of the same address;
 *  - check(), a key that FOG refused, and holdReport(), a first report that has
 *    none of the remembered keys. Both only offer the key: it does not count;
 *  - accept(), a user with full access who takes an offered key.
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
     * @return array{host: string, port: int, address: string, nodes: int[], reported: ?array, known: array}|null
     *         null when no storage node has the address, or when it is the own
     *         address of a storage node that runs this. `address` is written as
     *         in known_hosts. `nodes` is empty only on a storage node.
     *         `reported` is null when no node reported a key, and empty when no
     *         line of it is a key.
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
                'reported' => self::_parsed(NodeSshHostKeys::ofThisMachine()), 'known' => []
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
            foreach ($found['port'] ?? $found['other'] ?? [] as $record) {
                $nodes[(int)$record['id']] = (int)$record['id'];
                $text = trim((string)$record['hostKeys']);
                if ('' === $text) {
                    continue;
                }
                $reported = array_merge($reported ?? [], self::_parsed(array_map('trim', explode("\n", $text))));
            }
            if (!$nodes) {
                return null;
            }
            // The order decides which of two first contacts wins: see remember().
            sort($nodes);
            $known = self::_rows(
                'SELECT *, UNIX_TIMESTAMP(`nskTime`) AS `since`, UNIX_TIMESTAMP(`nskNewTime`) AS `newSince`'
                . ' FROM `nodeSshKnownKeys` WHERE `nskAddress` = ? AND `nskNodeID` IN ('
                . implode(',', array_fill(0, count($nodes), '?')) . ') ORDER BY `nskID`',
                array_merge([$address], $nodes)
            );
        } catch (\Throwable $e) {
            throw new \RuntimeException(self::_unchecked($address, $e->getMessage()), 0, $e);
        }
        return [
            'host' => $host, 'port' => $port, 'address' => $address,
            'nodes' => $nodes, 'reported' => $reported, 'known' => $known
        ];
    }

    /**
     * The key types to ask the server for: the saved ones first. A server has
     * more than one key, and an update can prefer another one. That is no
     * impostor.
     *
     * @param array $saved The answer of at().
     *
     * @return string For ssh2_connect(), empty when no key is saved
     */
    public static function methods(array $saved): string
    {
        $types = null === $saved['reported']
            ? array_column($saved['known'], 'nskType')
            : array_column($saved['reported'], 'type');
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
        if ([] === $saved['reported']) {
            return self::_unchecked($saved['address'], 'no line of niSshHostKeys is a key');
        }
        if (null !== $saved['reported']) {
            foreach ($saved['reported'] as $key) {
                if (hash_equals(hash($hash, $key['key']), $shown)) {
                    // The right server answers again, so the other key is no offer now.
                    if (array_filter(array_column($saved['known'], 'nskNewFingerprint'))) {
                        self::_logged(self::_write(
                            'DELETE FROM `nodeSshKnownKeys` WHERE `nskNewFingerprint` IS NOT NULL'
                            . ' AND `nskAddress` = ? AND `nskNodeID` IN ('
                            . implode(',', array_fill(0, count($saved['nodes']), '?')) . ')',
                            array_merge([$saved['address']], $saved['nodes'])
                        ));
                    }
                    return '';
                }
            }
            // The offer: a server that cannot report can have this address now.
            // The row does not count while the node has reported keys: see at().
            $old = $saved['reported'][0];
            foreach ($saved['nodes'] as $node) {
                self::_logged(self::_write(
                    'INSERT INTO `nodeSshKnownKeys` (`nskNodeID`, `nskAddress`, `nskType`, `nskAlgo`,'
                    . ' `nskFingerprint`, `nskTime`, `nskNewType`, `nskNewAlgo`, `nskNewFingerprint`, `nskNewTime`)'
                    . ' VALUES (?, ?, ?, ?, ?, NOW(), ?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE'
                    . ' `nskNewType` = VALUES(`nskNewType`), `nskNewAlgo` = VALUES(`nskNewAlgo`),'
                    . ' `nskNewFingerprint` = VALUES(`nskNewFingerprint`), `nskNewTime` = VALUES(`nskNewTime`)',
                    [$node, $saved['address'], $old['type'], $hash, hash($hash, $old['key']), $type, $hash, $shown]
                ));
            }
            return sprintf(
                _('The SSH host key of %s is not the one that this node reported. FOG did not sign in. If you installed the node again, run the FOG installer on it and approve its new key on its storage node page. If another server has this address now, accept the key of that server there.'),
                $saved['address']
            );
        }
        if (!$saved['known']) {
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
        self::_giveToAll($saved, $same[0] ?? $saved['known'][0]);
        if ($same) {
            // The right server answers again, so the other key is no offer now.
            foreach ($same as $row) {
                if (null !== $row['nskNewFingerprint']) {
                    self::_logged(self::_write(
                        'UPDATE `nodeSshKnownKeys` SET `nskNewType` = NULL, `nskNewAlgo` = NULL,'
                        . ' `nskNewFingerprint` = NULL, `nskNewTime` = NULL WHERE `nskID` = ?',
                        [(int)$row['nskID']]
                    ));
                }
            }
            return '';
        }
        self::_logged(self::_write(
            'UPDATE `nodeSshKnownKeys` SET `nskNewType` = ?, `nskNewAlgo` = ?, `nskNewFingerprint` = ?,'
            . ' `nskNewTime` = NOW() WHERE `nskAddress` = ? AND `nskNodeID` IN ('
            . implode(',', array_fill(0, count($saved['nodes']), '?')) . ')',
            array_merge([$type, $hash, $shown, $saved['address']], $saved['nodes'])
        ));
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
        foreach ($saved['reported'] as $key) {
            if (hash_equals(hash($hash, $key['key']), $shown)) {
                return '';
            }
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
     * compares its server with it.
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
        foreach ($saved['nodes'] as $node) {
            $fault = self::_write(
                'INSERT INTO `nodeSshKnownKeys` (`nskNodeID`, `nskAddress`, `nskType`, `nskAlgo`,'
                . ' `nskFingerprint`, `nskTime`) VALUES (?, ?, ?, ?, ?, NOW())',
                [$node, $saved['address'], $type, $hash, $fingerprint($hash)]
            );
            if (null !== $fault && 1062 === (int)($fault->errorInfo[1] ?? 0)) {
                // Stop here: a row for the next record would make the key of
                // this server count too.
                $saved = self::at($saved['host'], $saved['port']);
                if (null === $saved) {
                    return '';
                }
                return null === $saved['reported'] && !$saved['known']
                    ? self::_unchecked($saved['address'], 'the key that another sign-in saved cannot be read')
                    : self::check($saved, $type, $fingerprint);
            }
            self::_logged($fault);
        }
        return '';
    }

    /**
     * Deletes the remembered keys of nodes that reported their own.
     *
     * @param int[] $nodes The node records.
     *
     * @return void
     */
    public static function forget(array $nodes): void
    {
        self::_logged(self::_write(
            'DELETE FROM `nodeSshKnownKeys` WHERE `nskNodeID` IN ('
            . implode(',', array_fill(0, count($nodes), '?')) . ')',
            array_values($nodes)
        ));
    }

    /**
     * Deletes the offers of a node whose waiting node key is about to be
     * approved. The approval empties its reported keys, and the offers would
     * refuse the new keys then. Without reported keys the rows stay: they are
     * remembered keys, and they still count.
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
     * Keeps the remembered keys when a first report has none of them. Who holds
     * the storage password can enroll a node key, and must not replace the key
     * of a server with that. The first reported key becomes the offer.
     *
     * A node that has reported keys can change them: its rows are offers only.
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
        $keys = [];
        foreach ($lines as $line) {
            $keys[] = (string)base64_decode(explode(' ', $line)[1], true);
        }
        $rows = self::_rows(
            'SELECT `nskID`, `nskNodeID`, `nskAddress`, `nskAlgo`, `nskFingerprint` FROM `nodeSshKnownKeys`'
            . ' JOIN `nodeIdentities` ON `niNodeID` = `nskNodeID` WHERE `nskNodeID` IN ('
            . implode(',', array_fill(0, count($nodes), '?')) . ')'
            . " AND `niFingerprint` = ? AND COALESCE(`niSshHostKeys`, '') = ''",
            array_merge(array_values($nodes), [$fingerprint])
        );
        // A row of an address or a port that the node has no more stops nothing.
        $places = [];
        foreach ($rows ? self::_records() : [] as $record) {
            $places[(int)$record['id']][self::_spelled(
                self::_plain((string)$record['address']),
                StorageNode::resolveSshPort($record['sshPort'])
            )] = true;
        }
        $isHeld = false;
        foreach ($rows as $row) {
            if (!isset($places[(int)$row['nskNodeID']][$row['nskAddress']])) {
                continue;
            }
            $reported = array_map(static function (string $key) use ($row): string {
                return hash((string)$row['nskAlgo'], $key);
            }, $keys);
            if (in_array((string)$row['nskFingerprint'], $reported, true)) {
                continue;
            }
            $isHeld = true;
            self::_logged(self::_write(
                'UPDATE `nodeSshKnownKeys` SET `nskNewType` = ?, `nskNewAlgo` = ?, `nskNewFingerprint` = ?,'
                . ' `nskNewTime` = NOW() WHERE `nskID` = ?',
                [explode(' ', $lines[0])[0], self::_hash(), hash(self::_hash(), $keys[0]), (int)$row['nskID']]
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
     * @return array{state: string, since: int, key: string, offers: array}
     *         state is reported, known or none, for the main address and the SSH
     *         port of the node. offers has each key that waits for accept(), for
     *         every address and port: each one stops something.
     */
    public static function ofNode(int $nodeID): array
    {
        $answer = ['state' => 'none', 'since' => 0, 'key' => '', 'offers' => []];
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
        foreach ($offers as $row) {
            $answer['offers'][] = [
                'address' => (string)$row['nskAddress'],
                'type' => (string)$row['nskType'],
                'key' => self::shown((string)$row['nskAlgo'], (string)$row['nskFingerprint']),
                'since' => (int)$row['since'],
                'newType' => (string)$row['nskNewType'],
                'newKey' => self::shown((string)$row['nskNewAlgo'], (string)$row['nskNewFingerprint']),
                'newSince' => (int)$row['newSince'],
            ];
        }
        return $answer;
    }

    /**
     * Accepts the key that a node showed, in place of the remembered one, for
     * every record of the address that has the same offer. Reported keys of
     * these records go: they would still win over the accepted key.
     *
     * Only a key that FOG refused can be accepted, and only the one that the
     * page showed: the server can show another one by now. Call it in a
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
        $nodes = [];
        $rows = self::_rows(
            'SELECT * FROM `nodeSshKnownKeys` WHERE `nskNodeID` = ? AND `nskNewFingerprint` IS NOT NULL FOR UPDATE',
            [$nodeID]
        );
        foreach ($rows as $row) {
            $new = self::shown((string)$row['nskNewAlgo'], (string)$row['nskNewFingerprint']);
            if (!hash_equals($new, $posted)) {
                continue;
            }
            $same = self::_rows(
                'SELECT `nskID`, `nskNodeID` FROM `nodeSshKnownKeys` WHERE `nskAddress` = ? AND `nskNewAlgo` = ?'
                . ' AND `nskNewFingerprint` = ? FOR UPDATE',
                [$row['nskAddress'], $row['nskNewAlgo'], $row['nskNewFingerprint']]
            );
            // MySQL sets the columns from left to right.
            self::$DB->link()->prepare(
                'UPDATE `nodeSshKnownKeys` SET `nskType` = `nskNewType`, `nskAlgo` = `nskNewAlgo`,'
                . ' `nskFingerprint` = `nskNewFingerprint`, `nskTime` = NOW(), `nskNewType` = NULL,'
                . ' `nskNewAlgo` = NULL, `nskNewFingerprint` = NULL, `nskNewTime` = NULL WHERE `nskID` IN ('
                . implode(',', array_fill(0, count($same), '?')) . ')'
            )->execute(array_map('intval', array_column($same, 'nskID')));
            $nodes = array_merge($nodes, array_map('intval', array_column($same, 'nskNodeID')));
            $changes[] = sprintf(
                'SSH host key of %s: %s in place of %s',
                $row['nskAddress'],
                $new,
                self::shown((string)$row['nskAlgo'], (string)$row['nskFingerprint'])
            );
        }
        if (!$changes) {
            return null;
        }
        $reported = self::$DB->link()->prepare(
            'UPDATE `nodeIdentities` SET `niSshHostKeys` = NULL WHERE `niSshHostKeys` IS NOT NULL AND `niNodeID` IN ('
            . implode(',', array_fill(0, count($nodes), '?')) . ')'
        );
        $reported->execute($nodes);
        if ($reported->rowCount() > 0) {
            $changes[] = 'the SSH host keys that the node reported do not count any more';
        }
        return implode('; ', $changes);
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
