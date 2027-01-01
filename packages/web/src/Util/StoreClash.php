<?php
/**
 * Refuses one image store in two storage groups (#4177).
 *
 * PHP version 7.4+
 *
 * @category StoreClash
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Db\DatabaseManager;
use FOG\Items\StorageNode;
use FOG\Items\User;
use FOG\Net\FOGSSH;
use FOG\Service\NodeWrites;

/**
 * Two storage groups that use one image store lose images: a delete in one
 * group removes the images of the other. So a change that makes such a pair is
 * refused. It needs positive proof: the two folders show one ID, and a file
 * written through one is seen through the other (StoreId::sharedWith()). With
 * any doubt the change goes on, and the Storage Pools tab shows the state.
 *
 * This is a guard against a mistake, not an access rule. The installer and the
 * services have no user and get no refusal.
 *
 * Each check signs in to nodes, so never call it while rows are locked. A caller
 * that opens a transaction asks before it. The answer is kept for this request,
 * and the save inside the transaction reads it.
 *
 * How long a check can take: it starts no new folder and no new node after 30
 * seconds. What it started then can take about 40 more: 10 for the greeting of
 * a node, and 10 for the one call that hangs on each of the two sessions, with
 * 10 for a slow sign-in. With ext-ssh2 before 1.5.0 a sign-in or a file call has
 * no limit of its own. The greeting and FOGSSH::checkAnswers() come first there,
 * so only a node that starts to hang after both can make it longer.
 *
 * @category StoreClash
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class StoreClash extends FOGBase
{
    /**
     * The fields of a storage node that refusal() reads.
     *
     * @var string[]
     */
    const FIELDS = ['ip', 'sshport', 'storagegroupID', 'path', 'ftppath', 'user', 'pass'];
    /**
     * Seconds that one call can wait for a node here. A person waits for the
     * page.
     *
     * @var int
     */
    const LIMIT = 10;
    /**
     * Seconds before a check starts no new folder and no new node. Only a test
     * changes it.
     *
     * @var int
     */
    private static $_seconds = 30;
    /**
     * The answers of this request, by the exact values that were asked.
     *
     * @var array<string, string|null>
     */
    private static $_answers = [];

    /**
     * Why a storage node cannot be saved with these settings.
     *
     * For a user without full access who changes the sign-in or its target, FOG
     * connects to nothing: the stored password must not go to a server that such
     * a user chose. The save goes on.
     *
     * @param int   $nodeID   the node, 0 for a new one
     * @param array $settings the values that will be saved, of FIELDS. One that
     *                        is not there keeps the stored value
     * @param int[] $together the nodes that move to the storage group of this one
     *                        in the same request. The groups are compared as they
     *                        are after the whole move. The kept answer does not
     *                        name them, so the save of each node finds it
     *
     * @return string|null the text for the user, null for no refusal
     */
    public static function refusal(int $nodeID, array $settings, array $together = []): ?string
    {
        if (!self::_isOn()) {
            return null;
        }
        $Node = new StorageNode($nodeID);
        $before = [];
        // canOpen(): the repair of a node that is not valid is checked too (#4571).
        if ($nodeID > 0 && $Node->canOpen()) {
            foreach (self::FIELDS as $field) {
                $before[$field] = $Node->get($field);
            }
        }
        $after = self::_plain($settings + $before);
        $before = [] === $before ? null : self::_plain($before);
        $isSame = static function (string ...$fields) use ($before, $after): bool {
            $fields = array_flip($fields);
            return null !== $before && array_intersect_key($before, $fields) === array_intersect_key($after, $fields);
        };
        if ($isSame('ip', 'sshport', 'storagegroupID', 'path', 'ftppath')
            || (!$isSame('ip', 'sshport', 'user', 'pass') && !Authorization::can('*'))
        ) {
            return null;
        }
        return self::_kept(['node', $nodeID, $after], static function () use ($nodeID, $before, $after, $together): ?string {
            $roots = StoreNodes::roots()[$nodeID] ?? [];
            // StoragePaths::syncLegacyDefault() moves the record of the old
            // folder with the node.
            unset($roots[$before['ftppath'] ?? '']);
            if ('' !== $after['ftppath']) {
                $roots = [$after['ftppath'] => $after['ftppath']] + $roots;
            }
            $changes = array_fill_keys(array_merge([$nodeID], $together), $after['storagegroupID']);
            return self::_find($nodeID, $roots, $changes, self::_sessions($after));
        });
    }

    /**
     * Why these storage nodes cannot move to a storage group. The groups are
     * compared as they are after the whole move.
     *
     * @param int   $groupID the group
     * @param array $nodeIDs the nodes as posted, also those that are in it now
     *
     * @return string|null as refusal()
     */
    public static function moveRefusal(int $groupID, array $nodeIDs): ?string
    {
        $nodeIDs = self::positiveIntIds($nodeIDs);
        sort($nodeIDs);
        if ([] === $nodeIDs || !self::_isOn()) {
            return null;
        }
        return self::_kept(['move', $groupID, $nodeIDs], static function () use ($groupID, $nodeIDs): ?string {
            $moved = array_keys(array_diff(array_intersect_key(self::_groups(), array_flip($nodeIDs)), [$groupID]));
            $end = hrtime(true) + self::$_seconds * 1e9;
            $roots = StoreNodes::roots();
            foreach ($moved as $nodeID) {
                $refusal = self::_find($nodeID, $roots[$nodeID] ?? [], array_fill_keys($moved, $groupID), self::_sessionsOf($nodeID), $end);
                if (null !== $refusal) {
                    return $refusal;
                }
            }
            return null;
        });
    }

    /**
     * Why a folder cannot be a new storage pool of a node.
     *
     * @param int    $nodeID the node
     * @param string $folder the folder
     *
     * @return string|null as refusal()
     */
    public static function poolRefusal(int $nodeID, string $folder): ?string
    {
        if (!self::_isOn()) {
            return null;
        }
        return self::_kept(['pool', $nodeID, $folder], static function () use ($nodeID, $folder): ?string {
            return self::_find($nodeID, [$folder], [], self::_sessionsOf($nodeID));
        });
    }

    /** Whether a check is possible: a user on the main server, after the schema step. */
    private static function _isOn(): bool
    {
        return self::$FOGUser instanceof User && self::$FOGUser->isValid() && !NodeWrites::active()
            && [] !== DatabaseManager::tableColumns('imageStorePlaces');
    }

    /** One spelling for each of FIELDS. */
    private static function _plain(array $settings): array
    {
        $text = static function (string $field) use ($settings): string {
            return is_scalar($settings[$field] ?? null) ? (string)$settings[$field] : '';
        };
        return [
            'ip' => trim($text('ip')),
            'sshport' => StorageNode::resolveSshPort((int)$text('sshport')),
            'storagegroupID' => (int)$text('storagegroupID'),
            'path' => rtrim(trim($text('path')), '/'),
            'ftppath' => rtrim(trim($text('ftppath')), '/'),
            'user' => $text('user'),
            'pass' => $text('pass')
        ];
    }

    /**
     * The answer of this request for the same question. In an open transaction
     * nothing is asked: rows can be locked. An error is no proof, so the change
     * goes on.
     */
    private static function _kept(array $question, callable $ask): ?string
    {
        $key = hash('sha256', serialize($question));
        if (!array_key_exists($key, self::$_answers)) {
            if (self::$DB->hasActiveTransaction()) {
                return null;
            }
            self::$_answers[$key] = null;
            try {
                StoreNodes::refresh();
                self::$_answers[$key] = $ask();
            } catch (\Throwable $e) {
                self::logFault(sprintf(_('FOG could not check whether two storage groups use one image store: %s'), $e->getMessage()));
            }
        }
        return self::$_answers[$key];
    }

    /** The storage group of each node: node ID => group ID. */
    private static function _groups(): array
    {
        return array_map('intval', self::$DB->link()->query('SELECT `ngmID`, `ngmGroupID` FROM `nfsGroupMembers`')->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    /**
     * Looks for a store of another storage group in the folders of a node.
     *
     * @param int      $nodeID  the node, 0 for a new one
     * @param string[] $roots   its folders
     * @param int[]    $changes node ID => the group that it will have
     * @param callable $session gets a folder of the node, and gives a session or
     *                          null. It sets its second argument to true when the
     *                          node did not answer in time
     * @param float|null $end   when to stop, on the clock of hrtime()
     *
     * @return string|null as refusal()
     */
    private static function _find(int $nodeID, array $roots, array $changes, callable $session, ?float $end = null): ?string
    {
        $end = $end ?? hrtime(true) + self::$_seconds * 1e9;
        $before = self::_groups();
        $after = $changes + $before;
        $apart = array_diff($after, [$after[$nodeID] ?? 0]);
        // With no store on record in another group there is nothing to ask.
        if ([] === array_intersect_key(StorePlaces::recorded(), $apart)) {
            return null;
        }
        $isLate = false;
        foreach ($roots as $root) {
            $root = '' === $root ? '/' : $root;
            $isLate = $isLate || hrtime(true) >= $end;
            $ssh = hrtime(true) < $end ? $session($root, $isLate) : null;
            $id = null === $ssh ? null : StoreId::look($ssh, $root);
            if (null === $ssh || !StoreId::isId($id)) {
                $isLate = $isLate || (null !== $ssh && $ssh->isStuck());
                continue;
            }
            $places = StorePlaces::places((string)$id);
            $hadIt = in_array($nodeID, array_column($places, 'node'), true);
            foreach ($places as $place) {
                $other = $place['node'];
                // A pair that shared this store before is no result of this
                // change, and it must not block a new address.
                if (!isset($apart[$other]) || ($hadIt && $before[$other] !== ($before[$nodeID] ?? null))) {
                    continue;
                }
                // The other node does not use this folder any more.
                if (!StoreNodes::isRoot($other, $place['path'])) {
                    continue;
                }
                if (hrtime(true) >= $end) {
                    $isLate = true;
                    break;
                }
                $why = null;
                $there = StoreNodes::session($other, $place['path'], $why, self::LIMIT);
                if (null !== $there && true === StoreId::isShared($ssh, $root, $there, $place['path'])) {
                    return self::_text($nodeID, $other, $apart[$other]);
                }
                $isLate = $isLate || StoreNodes::HUNG === $why || $ssh->isStuck() || (null !== $there && $there->isStuck());
            }
        }
        if ($isLate) {
            self::logFault(_('A storage node did not answer in time, so FOG could not check whether two storage groups use one image store, and it did not refuse the change. The Storage Pools tab of a storage node shows the state of its image stores.'));
        }
        return null;
    }

    /**
     * Sessions with the settings that will be saved, never with the stored ones.
     *
     * @param array $node as _plain()
     *
     * @return callable as $session of _find()
     */
    private static function _sessions(array $node): callable
    {
        $ssh = null;
        $isOff = '' === $node['ip'];
        return static function (string $folder, bool &$isLate) use ($node, &$ssh, &$isOff): ?FOGSSH {
            if (null !== $ssh && $ssh->isStuck()) {
                // Only that folder hung. The others get a new session.
                $ssh = null;
            }
            if (null === $ssh && !$isOff) {
                $greets = StoreId::greets($node['ip'], $node['sshport']);
                $isRefused = false === $greets;
                $ssh = true === $greets ? StoreId::connect((object)$node, $isRefused, self::LIMIT) : null;
                $isOff = null === $ssh;
                $isLate = $isLate || ($isOff && !$isRefused);
            }
            if (null === $ssh) {
                return null;
            }
            $ssh->checkAnswers($folder);
            $isLate = $isLate || $ssh->isStuck();
            return $ssh->isStuck() ? null : $ssh;
        };
    }

    /**
     * Sessions of a node with its stored settings.
     *
     * @return callable as $session of _find()
     */
    private static function _sessionsOf(int $nodeID): callable
    {
        return static function (string $folder, bool &$isLate) use ($nodeID): ?FOGSSH {
            $why = null;
            $ssh = StoreNodes::session($nodeID, $folder, $why, self::LIMIT);
            $isLate = $isLate || StoreNodes::HUNG === $why;
            return $ssh;
        };
    }

    /** What the user reads. It names the other node only when the user can see both. */
    private static function _text(int $nodeID, int $other, int $groupID): string
    {
        if (!StoragePaths::canName(...array_filter([$nodeID, $other]))) {
            return _('This folder is the image store of another storage node, in another storage group. Two storage groups must not use one image store: a delete in one group removes the images of the other. Put both nodes in one storage group, or use another folder. To move both nodes, open the page of the storage group and add both at one time. If the other storage node is gone, delete it first.');
        }
        $name = self::$DB->link()->prepare('SELECT `ngName` FROM `nfsGroups` WHERE `ngID` = ?');
        $name->execute([$groupID]);
        return sprintf(
            _('This folder is the image store of the storage node %1$s, in the storage group %2$s. Two storage groups must not use one image store: a delete in one group removes the images of the other. Put both nodes in one storage group, or use another folder. To move both nodes, open the page of the storage group and add both at one time. If the storage node %1$s is gone, delete it first.'),
            StoreNodes::name($other),
            (string)$name->fetchColumn()
        );
    }
}
