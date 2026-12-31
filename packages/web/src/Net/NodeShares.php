<?php
/**
 * The marked shares of the storage nodes, and what was asked for each (#3818).
 *
 * PHP version 7.4+
 *
 * @category NodeShares
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Net;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Boot\FosTlsPin;

/**
 * The main server's store of the shares that root marked on a node with
 * bin/fog-share --web (table `nodeShares`, ADR 0068).
 *
 * A node sends the full list of its marked shares, and the answer holds the
 * wishes: turn this share on, or off. The storage node page writes a wish,
 * and the root service of the node acts on it. Nothing here runs a command.
 *
 * One machine can have several node records. Its shares are stored once,
 * under the lowest record ID of the machine (the home record).
 *
 * A wish ends when the reported rev is not the one that the page showed, when
 * the share has the state that was asked for, or when the node reports that
 * it could not do it. A wish for "on" also ends after WISH_HOURS.
 *
 * Each row has the records that were the machine at its last report. Nobody
 * can switch a share, and no wish is handed out, when they are others now.
 * Without that, a user could move the address of a record away, ask, and move
 * it back.
 *
 * @category NodeShares
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class NodeShares extends FOGBase
{
    /**
     * The most marked shares of one machine.
     *
     * @var int
     */
    const MAX_SHARES = 100;
    /**
     * The most characters of a message.
     *
     * @var int
     */
    const MAX_MESSAGE = 255;
    /**
     * The most bytes of the users and networks of a share: the size of the
     * nshWho column.
     *
     * @var int
     */
    const MAX_WHO = 65535;
    /**
     * The hours after which a wish for "on" ends. A wish for "off" stays.
     *
     * @var int
     */
    const WISH_HOURS = 24;
    /**
     * The seconds without a report after which the page says so.
     *
     * @var int
     */
    const STALE_SECONDS = 600;
    /**
     * Why a user cannot switch the shares of a machine, see refusal(): a
     * record of it is outside the scope, its records changed, or the database
     * could not say.
     */
    const OUT_OF_SCOPE = 'scope';
    const CHANGED = 'changed';
    const UNREADABLE = 'unreadable';
    /**
     * What an administrator can ask for. Each is also the state that ends
     * the wish.
     *
     * @var string[]
     */
    const WANTS = ['on', 'off'];
    /**
     * The states that bin/fog-share knows.
     *
     * @var string[]
     */
    const STATES = ['on', 'not active', 'off', 'still shared'];
    /**
     * The fields that describe a share. The names are those of
     * "fog-share list --json".
     *
     * @var string[]
     */
    const FIELDS = ['name', 'kind', 'access', 'path', 'who', 'state', 'rev'];
    /**
     * The forms of a name, a path and a rev, as bin/fog-share checks them.
     */
    const NAME_FORM = '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/';
    const PATH_FORM = '~\A/[A-Za-z0-9._ /-]{0,4095}\z~';
    const REV_FORM = '/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/';
    /**
     * One line of plain text that the utf8mb3 columns can hold.
     */
    const TEXT_FORM = '/\A[^\p{C}\x{10000}-\x{10FFFF}]{1,255}\z/u';

    /**
     * Checks a list of marked shares. One wrong share refuses the whole list,
     * because a list with a share left out would remove its row.
     *
     * Each share has the FIELDS. After a failed command it also has `failed`,
     * which is what the node was asked to do, and `message`, a short reason.
     *
     * @param mixed $list The list as sent.
     *
     * @return array[]|null The shares by the lower case name, or null
     */
    public static function parse($list): ?array
    {
        if (!is_array($list) || count($list) > self::MAX_SHARES || array_values($list) !== $list) {
            return null;
        }
        $shares = [];
        foreach ($list as $share) {
            if (!is_array($share) || !self::_isShare($share)) {
                return null;
            }
            $key = strtolower($share['name']);
            if (isset($shares[$key])) {
                return null;
            }
            $shares[$key] = $share;
        }
        return $shares;
    }

    /**
     * Has a share the form that parse() describes?
     *
     * @param array $share The share as sent.
     *
     * @return bool
     */
    private static function _isShare(array $share): bool
    {
        $failure = array_key_exists('failed', $share) || array_key_exists('message', $share)
            ? ['failed', 'message']
            : [];
        $keys = array_merge(self::FIELDS, $failure);
        if (count($share) !== count($keys) || count(array_diff($keys, array_keys($share))) > 0) {
            return false;
        }
        foreach (array_diff($keys, ['who']) as $key) {
            if (!is_string($share[$key])) {
                return false;
            }
        }
        if (count($failure) > 0
            && (!in_array($share['failed'], self::WANTS, true) || !self::isText($share['message']))
        ) {
            return false;
        }
        return 1 === preg_match(self::NAME_FORM, $share['name'])
            && in_array($share['kind'], ['smb', 'nfs'], true)
            && in_array($share['access'], ['read-only', 'writable'], true)
            && 1 === preg_match(self::PATH_FORM, $share['path'])
            && self::_isWho($share['who'])
            && in_array($share['state'], self::STATES, true)
            && 1 === preg_match(self::REV_FORM, $share['rev']);
    }

    /**
     * Is a value the `who` of a share: a list of users, the guest flag and a
     * list of networks?
     *
     * @param mixed $who The value as sent.
     *
     * @return bool
     */
    private static function _isWho($who): bool
    {
        if (!is_array($who) || count($who) !== 3
            || !is_bool($who['guest'] ?? null)
            || !is_array($who['users'] ?? null)
            || !is_array($who['networks'] ?? null)
        ) {
            return false;
        }
        foreach ([$who['users'], $who['networks']] as $list) {
            if (array_values($list) !== $list) {
                return false;
            }
            foreach ($list as $value) {
                if (!self::isText($value)) {
                    return false;
                }
            }
        }
        return strlen(self::_whoText($who)) <= self::MAX_WHO;
    }

    /**
     * The `who` of a share as the column holds it.
     *
     * @param array $who The checked value.
     *
     * @return string
     */
    private static function _whoText(array $who): string
    {
        return (string)json_encode($who, JSON_UNESCAPED_SLASHES);
    }

    /**
     * Is a value one short line of plain text?
     *
     * @param mixed $value The value.
     *
     * @return bool
     */
    public static function isText($value): bool
    {
        return is_string($value) && 1 === preg_match(self::TEXT_FORM, $value);
    }

    /**
     * Stores the full list of one machine, and answers its wishes.
     *
     * All or nothing: a statement that fails rolls back and throws, so the
     * caller has no wish to act on.
     *
     * @param int[] $nodes  The node records of the machine. The lowest one is
     *                      the home record.
     * @param mixed $list   The list as sent (see parse()).
     * @param int[] $others Records of the machine that cannot be the home
     *                      record: the disabled ones of the main server.
     * @param bool  $here   Does this server report its own shares?
     *
     * @return array[]|null The wishes, each with name, want and rev; null
     *                      when the list is refused or no record exists
     */
    public static function store(array $nodes, $list, array $others = [], bool $here = false): ?array
    {
        $shares = self::parse($list);
        if (null === $shares || count($nodes) < 1) {
            return null;
        }
        // Before the transaction, because it can wait for a name. An empty
        // list stores no row, so it needs no machine.
        $machine = count($shares) < 1 ? [] : self::machineOf(array_merge($nodes, $others), $here);
        return self::$DB->transaction(
            static function () use ($nodes, $shares, $others, $machine): ?array {
                // The lock on the records makes two reports of one machine
                // run one after the other.
                $marks = implode(',', array_fill(0, count($nodes), '?'));
                $found = self::_rows(
                    'SELECT `ngmID` FROM `nfsGroupMembers` WHERE `ngmID` IN (' . $marks . ')'
                    . ' ORDER BY `ngmID` FOR UPDATE',
                    array_values($nodes)
                );
                if (count($found) < 1) {
                    return null;
                }
                $nodes = array_map('intval', array_column($found, 'ngmID'));
                return self::_replace(
                    $nodes[0],
                    array_merge($nodes, array_values($others)),
                    $shares,
                    implode(',', $machine)
                );
            }
        );
    }

    /**
     * Replaces the rows of one machine. The caller holds the transaction.
     *
     * The home record can change: a lower record is added, enabled or
     * disabled. The machine then has rows under more than one record. The one
     * that was reported last counts, so an old wish under a record that comes
     * back does not win over what was asked since.
     *
     * @param int     $home    The home record.
     * @param int[]   $nodes   The records that can have rows of the machine.
     * @param array[] $shares  The checked shares, by the lower case name.
     * @param string  $machine All records of the machine now, as stored.
     *
     * @return array[] The wishes
     */
    private static function _replace(int $home, array $nodes, array $shares, string $machine): array
    {
        $old = [];
        $marks = implode(',', array_fill(0, count($nodes), '?'));
        $rows = self::_rows(
            'SELECT *, ' . self::_lateSql() . ' AS `late` FROM `nodeShares`'
            . ' WHERE `nshNodeID` IN (' . $marks . ') ORDER BY `nshReported` DESC, `nshID` DESC FOR UPDATE',
            $nodes
        );
        foreach ($rows as $row) {
            $key = strtolower((string)$row['nshName']);
            $rev = $shares[$key]['rev'] ?? null;
            // A record can come from another machine, with a row of the same
            // name. The rev tells the two shares apart.
            if (null !== $rev
                && (!isset($old[$key]) || ($old[$key]['nshRev'] !== $rev && $row['nshRev'] === $rev))
            ) {
                $old[$key] = $row;
            }
        }
        $gone = array_values(array_diff(array_column($rows, 'nshID'), array_column($old, 'nshID')));
        if (count($gone) > 0) {
            self::_run(
                'DELETE FROM `nodeShares` WHERE `nshID` IN (' . implode(',', array_fill(0, count($gone), '?')) . ')',
                $gone
            );
        }
        $wishes = [];
        foreach ($shares as $key => $share) {
            $row = $old[$key] ?? null;
            list($wanted, $message) = null === $row ? [null, null] : self::_wishAfter($row, $share, $machine);
            $values = [
                $share['name'], $share['kind'], $share['access'], $share['path'],
                self::_whoText($share['who']), $share['state'], $share['rev'], $message, $home, $machine,
            ];
            if (null === $row) {
                self::_run(
                    'INSERT INTO `nodeShares` (`nshName`, `nshKind`, `nshAccess`, `nshPath`, `nshWho`,'
                    . ' `nshState`, `nshRev`, `nshMessage`, `nshNodeID`, `nshMachine`, `nshReported`)'
                    . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())',
                    $values
                );
                continue;
            }
            self::_run(
                'UPDATE `nodeShares` SET `nshName` = ?, `nshKind` = ?, `nshAccess` = ?, `nshPath` = ?,'
                . ' `nshWho` = ?, `nshState` = ?, `nshRev` = ?, `nshMessage` = ?, `nshNodeID` = ?, `nshMachine` = ?,'
                . ' `nshReported` = NOW()'
                . (null === $wanted
                    ? ', `nshWanted` = NULL, `nshWantedRev` = NULL, `nshWantedBy` = NULL, `nshWantedTime` = NULL'
                    : '')
                . ' WHERE `nshID` = ?',
                array_merge($values, [(int)$row['nshID']])
            );
            if (null !== $wanted) {
                $wishes[] = ['name' => $share['name'], 'want' => $wanted, 'rev' => $share['rev']];
            }
        }
        return $wishes;
    }

    /**
     * What is left of a wish, and of the last message, after a report.
     *
     * A failure ends only the wish that it names. An administrator can ask
     * for "off" while the node still works on "on".
     *
     * A wish is recorded only while the machine is as in the row, so the
     * machine of the row is the one at the time of the wish.
     *
     * @param array  $row     The stored row, with `late`.
     * @param array  $share   The reported share.
     * @param string $machine All records of the machine now, as stored.
     *
     * @return array [the wish or null, the message or null]
     */
    private static function _wishAfter(array $row, array $share, string $machine): array
    {
        $message = $row['nshRev'] === $share['rev'] && $row['nshState'] === $share['state']
            ? $row['nshMessage']
            : null;
        $wanted = $row['nshWanted'];
        if (null === $wanted) {
            return [null, $message];
        }
        if ($row['nshWantedRev'] !== $share['rev'] || (int)$row['late'] > 0 || $row['nshMachine'] !== $machine) {
            return [null, $message];
        }
        // Before the state: "on" can fail and leave the share on.
        if (($share['failed'] ?? null) === $wanted) {
            return [null, $share['message']];
        }
        return [$share['state'] === $wanted ? null : $wanted, $message];
    }

    /**
     * Records what an administrator asked for. It replaces the wish that
     * waits, so "off" wins over an "on" that the node has not started.
     *
     * @param int    $node    The home record.
     * @param string $name    The share.
     * @param string $rev     The rev that the page showed.
     * @param string $want    on or off.
     * @param string $user    The name of the user.
     * @param int[]  $machine The records that refusal() checked.
     *
     * @return string|null The name of the share as the node reported it; null
     *                     when that share does not have that rev or that
     *                     machine now
     */
    public static function wish(int $node, string $name, string $rev, string $want, string $user, array $machine): ?string
    {
        if (!in_array($want, self::WANTS, true)) {
            return null;
        }
        return self::$DB->transaction(
            static function () use ($node, $name, $rev, $want, $user, $machine): ?string {
                $rows = self::_rows(
                    'SELECT `nshID`, `nshName`, `nshRev`, `nshMachine` FROM `nodeShares`'
                    . ' WHERE `nshNodeID` = ? AND `nshName` = ? FOR UPDATE',
                    [$node, $name]
                );
                if (count($rows) < 1 || $rows[0]['nshRev'] !== $rev
                    || $rows[0]['nshMachine'] !== implode(',', $machine)
                ) {
                    return null;
                }
                self::_run(
                    'UPDATE `nodeShares` SET `nshWanted` = ?, `nshWantedRev` = ?, `nshWantedBy` = ?,'
                    . ' `nshWantedTime` = NOW(), `nshMessage` = NULL WHERE `nshID` = ?',
                    [$want, $rev, $user, (int)$rows[0]['nshID']]
                );
                return (string)$rows[0]['nshName'];
            }
        );
    }

    /**
     * The node records that have shares now.
     *
     * @return int[]
     */
    public static function homes(): array
    {
        return array_map('intval', array_column(self::_rows('SELECT DISTINCT `nshNodeID` FROM `nodeShares`', []), 'nshNodeID'));
    }

    /**
     * The shares of a home record, for the page. A wish for "on" that is too
     * old is not in the answer.
     *
     * @param int $node The home record.
     *
     * @return array[] Each: name, kind, access, path, who (users, guest and
     *                 networks), state, rev, wanted, wantedBy, wantedAt,
     *                 message, reportedAt (unix times) and age (seconds)
     */
    public static function rows(int $node): array
    {
        $out = [];
        $rows = self::_rows(
            'SELECT *, ' . self::_lateSql() . ' AS `late`, UNIX_TIMESTAMP(`nshWantedTime`) AS `wantedAt`,'
            . ' UNIX_TIMESTAMP(`nshReported`) AS `reportedAt`,'
            . ' TIMESTAMPDIFF(SECOND, `nshReported`, NOW()) AS `age`'
            . ' FROM `nodeShares` WHERE `nshNodeID` = ? ORDER BY `nshName`',
            [$node]
        );
        foreach ($rows as $row) {
            $who = json_decode((string)$row['nshWho'], true);
            $out[] = [
                'name' => (string)$row['nshName'],
                'kind' => (string)$row['nshKind'],
                'access' => (string)$row['nshAccess'],
                'path' => (string)$row['nshPath'],
                'who' => (is_array($who) ? $who : []) + ['users' => [], 'guest' => false, 'networks' => []],
                'state' => (string)$row['nshState'],
                'rev' => (string)$row['nshRev'],
                'wanted' => (int)$row['late'] > 0 ? null : $row['nshWanted'],
                'wantedBy' => (string)$row['nshWantedBy'],
                'wantedAt' => (int)$row['wantedAt'],
                'message' => (string)$row['nshMessage'],
                'reportedAt' => (int)$row['reportedAt'],
                'age' => (int)$row['age'],
            ];
        }
        return $out;
    }

    /**
     * The home record of the machine that a node record belongs to.
     *
     * Two records are one machine when they are bound to the same node key, or
     * when the addresses of both are on this server. The main server can have
     * a key for one of its records and none for another one.
     *
     * @param int $node The node record.
     *
     * @return int The record that holds the shares, 0 when none does
     */
    public static function homeOf(int $node): int
    {
        $homes = [];
        $rows = self::_rows(
            'SELECT DISTINCT `ngmID`, `ngmHostname` FROM `nodeShares`'
            . ' JOIN `nfsGroupMembers` ON `ngmID` = `nshNodeID` ORDER BY `ngmID`',
            []
        );
        foreach ($rows as $row) {
            $homes[(int)$row['ngmID']] = (string)$row['ngmHostname'];
        }
        if (count($homes) < 1 || isset($homes[$node])) {
            return count($homes) < 1 ? 0 : $node;
        }
        foreach (NodeIdentity::sameKey([$node]) as $other) {
            if (isset($homes[$other])) {
                return $other;
            }
        }
        // The address of the opened record first. So the page of another
        // machine looks up one name, and not the name of every home record. A
        // record of this server without shares looks up more than one, until
        // it finds the home record. An IP address costs nothing.
        $own = self::_rows('SELECT `ngmHostname` FROM `nfsGroupMembers` WHERE `ngmID` = ?', [$node]);
        if (count($own) < 1 || !self::_isHere((string)$own[0]['ngmHostname'])) {
            return 0;
        }
        foreach ($homes as $home => $address) {
            if (self::_isHere($address)) {
                return $home;
            }
        }
        return 0;
    }

    /**
     * Why the user cannot switch the shares under this record, and the
     * records of its machine.
     *
     * Every record of the machine must be in the scope of the user. The home
     * record follows the address of a record. So a user who can edit one
     * record could give it the address of another machine, and get the shares
     * of that machine under it. The records must also be the ones of the last
     * report, so that a record that was moved away for a moment does not hide
     * the others.
     *
     * A failed query refuses too. It has its own reason, so that nobody reads
     * a fault as a missing permission (#4504).
     *
     * @param int $node The node record.
     *
     * @return array [OUT_OF_SCOPE, CHANGED, UNREADABLE or '', the records for wish()]
     */
    public static function refusal(int $node): array
    {
        try {
            $machine = self::machineOf([$node]);
            foreach ($machine as $id) {
                if (!Authorization::objectInScope('storagenode', $id)) {
                    return [self::OUT_OF_SCOPE, $machine];
                }
            }
            $rows = self::_rows('SELECT DISTINCT `nshMachine` FROM `nodeShares` WHERE `nshNodeID` = ?', [$node]);
            $changed = count(array_diff(array_column($rows, 'nshMachine'), [implode(',', $machine)])) > 0;
            return [$changed ? self::CHANGED : '', $machine];
        } catch (\Throwable $error) {
            self::logFault("The machine of storage node $node could not be read: " . $error->getMessage());
            return [self::UNREADABLE, []];
        }
    }

    /**
     * All node records of one machine, the disabled ones too: those with the
     * same key or the same address as one that is found already.
     *
     * @param int[] $nodes Records of the machine.
     * @param bool  $here  Are these known to be records of this server? Then
     *                     their names are not looked up again: another answer
     *                     would leave the other records out.
     *
     * @return int[] The lowest first
     */
    public static function machineOf(array $nodes, bool $here = false): array
    {
        $machine = array_map('intval', array_values($nodes));
        // Every address of this server is one place, as in homeOf().
        $places = [];
        foreach (self::_rows('SELECT `ngmID`, `ngmHostname` FROM `nfsGroupMembers`', []) as $row) {
            $id = (int)$row['ngmID'];
            if ($here && in_array($id, $machine, true)) {
                $places[$id] = 'here';
                continue;
            }
            $address = (string)self::resolveHostname((string)$row['ngmHostname'], 60);
            $places[$id] = FosTlsPin::ownsAddress($address) ? 'here' : strtolower($address);
        }
        do {
            $known = count($machine);
            $machine = array_unique(array_merge($machine, NodeIdentity::sameKey($machine)));
            $here = array_intersect_key($places, array_flip($machine));
            $machine = array_unique(array_merge($machine, array_keys(array_intersect($places, $here))));
        } while (count($machine) > $known);
        sort($machine);
        return $machine;
    }

    /**
     * Is the address of a node record on this server?
     *
     * @param string $address The address or the host name of the record.
     *
     * @return bool
     */
    private static function _isHere(string $address): bool
    {
        return FosTlsPin::ownsAddress((string)self::resolveHostname($address, 60));
    }

    /**
     * The SQL that is 1 for a wish for "on" that is too old.
     *
     * @return string
     */
    private static function _lateSql(): string
    {
        return "COALESCE(`nshWanted` = 'on' AND `nshWantedTime` < NOW() - INTERVAL " . self::WISH_HOURS . ' HOUR, 0)';
    }

    /**
     * All rows of a query. They are read to the end, because the link is
     * unbuffered.
     *
     * @param string $sql    The query.
     * @param array  $values The values of its marks.
     *
     * @return array[]
     */
    private static function _rows(string $sql, array $values): array
    {
        $st = self::$DB->link()->prepare($sql);
        $st->execute($values);
        $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
        $st->closeCursor();
        return $rows;
    }

    /**
     * Runs one write.
     *
     * @param string $sql    The statement.
     * @param array  $values The values of its marks.
     *
     * @return void
     */
    private static function _run(string $sql, array $values): void
    {
        self::$DB->link()->prepare($sql)->execute($values);
    }
}
