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
use FOG\Db\PDODB;

/**
 * The SSH host keys that FOG saved for the address of a storage node.
 *
 * A key that the node reported itself wins (NodeSshHostKeys). A server that
 * reports none, such as a NAS, has the key of the first sign-in that worked, in
 * the table nodeSshKnownKeys. Only that sign-in and accept() write a key there.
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
     * @param string $host The address or the name that FOG connects to.
     *
     * @throws \RuntimeException when they cannot be read: then nobody can tell
     *                           if the key is right, and FOG must not sign in
     *
     * @return array{address: string, nodes: int[], reported: ?array, known: array}|null
     *         null when no storage node has the address. `reported` is null when
     *         no node reported a key, and empty when no line of it is a key.
     */
    public static function at(string $host): ?array
    {
        $address = self::_plain($host);
        try {
            $nodes = [];
            $reported = null;
            foreach (self::_records() as $record) {
                if (self::_plain((string)$record['address']) !== $address) {
                    continue;
                }
                $nodes[(int)$record['id']] = (int)$record['id'];
                $text = trim((string)$record['hostKeys']);
                if ('' === $text) {
                    continue;
                }
                $reported = $reported ?? [];
                foreach (array_map('trim', explode("\n", $text)) as $line) {
                    if (NodeSshHostKeys::isKey($line)) {
                        list($type, $key) = explode(' ', $line);
                        $reported[] = ['type' => $type, 'key' => (string)base64_decode($key, true)];
                    }
                }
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
        return ['address' => $address, 'nodes' => $nodes, 'reported' => $reported, 'known' => $known];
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
        if ([] === $saved['reported']) {
            return self::_unchecked($saved['address'], 'no line of niSshHostKeys is a key');
        }
        if (null !== $saved['reported']) {
            foreach ($saved['reported'] as $key) {
                if (hash_equals(hash($hash, $key['key']), $shown)) {
                    return '';
                }
            }
            return sprintf(
                _('The SSH host key of %s is not the one that this node reported. FOG did not sign in. If you changed the keys of the node, run the FOG installer on it.'),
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
                $saved = self::at($saved['address']);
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
     * What the storage node page shows.
     *
     * @param int $nodeID The node record.
     *
     * @throws \RuntimeException as at()
     *
     * @return array{state: string, since: int, key: string, offers: array}
     *         state is reported, known or none, for the main address. offers has
     *         each key that FOG refused, for every address of the node.
     */
    public static function ofNode(int $nodeID): array
    {
        $answer = ['state' => 'none', 'since' => 0, 'key' => '', 'offers' => []];
        $addresses = [];
        foreach (self::_records() as $record) {
            if ((int)$record['id'] === $nodeID) {
                // The main address is the first one.
                $addresses[] = self::_plain((string)$record['address']);
            }
        }
        foreach (array_unique($addresses) as $n => $address) {
            $saved = self::at($address);
            if (null === $saved) {
                continue;
            }
            if (null !== $saved['reported']) {
                $answer['state'] = 0 === $n ? 'reported' : $answer['state'];
                continue;
            }
            foreach ($saved['known'] as $row) {
                $isOwn = (int)$row['nskNodeID'] === $nodeID;
                if (0 === $n && ($isOwn || 'none' === $answer['state'])) {
                    $answer['state'] = 'known';
                    $answer['since'] = (int)$row['since'];
                    $answer['key'] = self::shown((string)$row['nskAlgo'], (string)$row['nskFingerprint']);
                }
                if ($isOwn && null !== $row['nskNewFingerprint']) {
                    $answer['offers'][] = [
                        'address' => $address,
                        'type' => (string)$row['nskType'],
                        'key' => self::shown((string)$row['nskAlgo'], (string)$row['nskFingerprint']),
                        'since' => (int)$row['since'],
                        'newType' => (string)$row['nskNewType'],
                        'newKey' => self::shown((string)$row['nskNewAlgo'], (string)$row['nskNewFingerprint']),
                        'newSince' => (int)$row['newSince'],
                    ];
                }
            }
        }
        return $answer;
    }

    /**
     * Accepts the key that a node showed, in place of the remembered one.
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
        $rows = self::_rows(
            'SELECT * FROM `nodeSshKnownKeys` WHERE `nskNodeID` = ? AND `nskNewFingerprint` IS NOT NULL FOR UPDATE',
            [$nodeID]
        );
        foreach ($rows as $row) {
            $new = self::shown((string)$row['nskNewAlgo'], (string)$row['nskNewFingerprint']);
            if (!hash_equals($new, $posted)) {
                continue;
            }
            // MySQL sets the columns from left to right.
            self::$DB->link()->prepare(
                'UPDATE `nodeSshKnownKeys` SET `nskType` = `nskNewType`, `nskAlgo` = `nskNewAlgo`,'
                . ' `nskFingerprint` = `nskNewFingerprint`, `nskTime` = NOW(), `nskNewType` = NULL,'
                . ' `nskNewAlgo` = NULL, `nskNewFingerprint` = NULL, `nskNewTime` = NULL WHERE `nskID` = ?'
            )->execute([(int)$row['nskID']]);
            $changes[] = sprintf(
                'SSH host key of %s: %s in place of %s',
                $row['nskAddress'],
                $new,
                self::shown((string)$row['nskAlgo'], (string)$row['nskFingerprint'])
            );
        }
        return $changes ? implode('; ', $changes) : null;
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

    /** The text for a check that could not be made. The cause goes to the log. */
    private static function _unchecked(string $address, string $cause): string
    {
        self::logFault("SSH host key of $address: $cause");
        return sprintf(
            _('FOG could not check the SSH host key of %s, so it did not sign in. This does not say that the key is wrong. The FOG log has the cause.'),
            $address
        );
    }

    /**
     * Every address of every node record, the main address first, with the
     * keys that the node reported.
     *
     * The addresses are compared in PHP: an IPv6 address has many spellings.
     */
    private static function _records(): array
    {
        $reported = ' LEFT JOIN `nodeIdentities` ON `niNodeID` = `ngmID`';
        return array_merge(
            self::_rows(
                'SELECT `ngmID` AS `id`, `ngmHostname` AS `address`, `niSshHostKeys` AS `hostKeys`'
                . ' FROM `nfsGroupMembers`' . $reported,
                []
            ),
            self::_rows(
                'SELECT `ngmID` AS `id`, `naAddress` AS `address`, `niSshHostKeys` AS `hostKeys`'
                . ' FROM `nodeAddresses` JOIN `nfsGroupMembers` ON `ngmID` = `naStorageNodeID`' . $reported,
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
