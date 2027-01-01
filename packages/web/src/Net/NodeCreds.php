<?php
/**
 * The credentials the main server hands to one storage node (#2998).
 *
 * PHP version 7.4+
 *
 * @category NodeCreds
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

use FOG\Agent\Snapins;
use FOG\Base\FOGBase;
use FOG\Util\StoredSecret;

/**
 * The signed operation nodeCreds of NodeReportEndpoint (ADR 0063). A storage
 * node reads the database through views that hold no secret, so the few
 * secrets it needs come from the main server, one signed request at a time,
 * and only the ones that belong to it:
 *
 *  - for each record of N (the records its key is bound to): its own signing
 *    key (ngmKey; the main server makes one when the column is empty) and its
 *    own snapin content key (Snapins::nodeContentKey()). Never the key of
 *    another record.
 *  - the FTP user and password of its push targets: the enabled nodes of the
 *    groups a node of N is the master of, and the enabled masters of the
 *    groups that share an image, a snapin or a sync path with those groups.
 *    The rule is the target rule of NodeReportOps for a row that has no item.
 *
 * @category NodeCreds
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NodeCreds extends FOGBase
{
    /**
     * Runs the operation.
     *
     * @param array $op    The operation: only "op" is allowed.
     * @param int[] $nodes N.
     *
     * @return array The result: ok, changed and creds
     */
    public static function run(array $op, array $nodes): array
    {
        if (count(array_diff(array_keys($op), ['op'])) > 0 || count($nodes) < 1) {
            return ['ok' => false, 'changed' => false, 'error' => 'refused'];
        }
        $root = Snapins::contentSecret(true);
        $own = [];
        foreach (array_values(array_unique($nodes)) as $id) {
            $key = self::_ownKey((int)$id);
            if ('' === $key) {
                continue;
            }
            $own[(string)(int)$id] = [
                'key' => $key,
                'contentKey' => '' === $root ? '' : Snapins::nodeContentKey((int)$id, $root)
            ];
        }
        return [
            'ok' => true,
            'changed' => false,
            'creds' => ['nodes' => $own, 'targets' => self::_targets($nodes)]
        ];
    }

    /**
     * The signing key of one record; the main server makes it when empty.
     *
     * @param int $id The record.
     *
     * @return string '' when the record is gone or no key can be made
     */
    private static function _ownKey(int $id): string
    {
        $db = self::$DB->link();
        $read = function () use ($db, $id) {
            $st = $db->prepare('SELECT `ngmKey` FROM `nfsGroupMembers` WHERE `ngmID` = ?');
            $st->execute([$id]);
            $row = $st->fetch(\PDO::FETCH_ASSOC);
            $st->closeCursor();
            // The stored key is sealed (#3156): the node gets the plain one.
            return false === $row
                ? null
                : trim((string)StoredSecret::open((string)$row['ngmKey']));
        };
        $key = $read();
        // A key that is stored but does not open reads '' and is never
        // replaced: the UPDATE below only writes an empty column.
        if (null === $key || '' !== $key) {
            return (string)$key;
        }
        try {
            $candidate = bin2hex(random_bytes(32));
        } catch (\Exception $e) {
            return '';
        }
        // Only an empty column: two first requests agree on one value.
        $db->prepare(
            "UPDATE `nfsGroupMembers` SET `ngmKey` = ? WHERE `ngmID` = ? AND (`ngmKey` IS NULL OR `ngmKey` = '')"
        )->execute([StoredSecret::seal($candidate, 'nfsGroupMembers.ngmKey'), $id]);
        return (string)$read();
    }

    /**
     * The FTP user and password of the push targets of N.
     *
     * @param int[] $nodes N.
     *
     * @return array record id => ['user', 'pass']
     */
    private static function _targets(array $nodes): array
    {
        $db = self::$DB->link();
        // The groups a node of N is the enabled master of: one query, shared
        // with the target rule of NodeReportOps.
        $groups = NodeReportOps::masteredGroups($nodes);
        if (count($groups) < 1) {
            return [];
        }
        $gm = implode(',', array_fill(0, count($groups), '?'));
        $nm = implode(',', array_fill(0, count($nodes), '?'));
        $sql = [
            // The enabled nodes of a group a node of N is the master of.
            'SELECT `ngmID`, `ngmUser`, `ngmPass` FROM `nfsGroupMembers`'
            . ' WHERE `ngmGroupID` IN (' . $gm . ") AND `ngmIsEnabled` = '1' AND `ngmID` NOT IN (" . $nm . ')'
        ];
        $binds = [array_merge($groups, array_values($nodes))];
        foreach (NodeReportOps::ITEMS as $item) {
            list($table, $itemCol, $groupCol) = $item;
            // The enabled masters of a group that shares an item with one of
            // those groups.
            $sql[] = 'SELECT m.`ngmID`, m.`ngmUser`, m.`ngmPass` FROM `nfsGroupMembers` m'
                . ' JOIN `' . $table . '` a ON a.`' . $groupCol . '` = m.`ngmGroupID`'
                . " WHERE m.`ngmIsMasterNode` = '1' AND m.`ngmIsEnabled` = '1'"
                . ' AND m.`ngmID` NOT IN (' . $nm . ')'
                . ' AND a.`' . $itemCol . '` IN (SELECT b.`' . $itemCol . '` FROM `' . $table . '` b'
                . ' WHERE b.`' . $groupCol . '` IN (' . $gm . '))';
            $binds[] = array_merge(array_values($nodes), $groups);
        }
        $out = [];
        foreach ($sql as $i => $query) {
            $st = $db->prepare($query);
            $st->execute($binds[$i]);
            foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $out[(string)(int)$row['ngmID']] = [
                    'user' => (string)$row['ngmUser'],
                    'pass' => (string)StoredSecret::open((string)$row['ngmPass'])
                ];
            }
            $st->closeCursor();
        }
        return $out;
    }
}
