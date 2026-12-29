<?php
/**
 * What the storage node page shows of the image stores of a node (#4177).
 *
 * PHP version 7.4+
 *
 * @category StoreStates
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Items\StorageNode;
use FOG\Net\FOGSSH;
use FOG\Router\HTTPResponseCodes;

/**
 * StoreIdPass never replaces a record, because a folder with another ID can be
 * the local folder below a share that is not mounted. Here a person sees such a
 * folder, and says that its disk is new (renew()).
 *
 * listing() writes nothing but the probe file of StoreId::sharedWith().
 *
 * How long a person can wait for listing(): it starts no new folder and no new
 * node after 30 seconds. What it started then can take about 40 more, as in
 * StoreClash. For a store that lost its ID, each more node that has the store and
 * hangs at that moment adds 10. A node that hangs as a whole takes 10 seconds,
 * for all of its folders.
 *
 * @category StoreStates
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class StoreStates extends FOGBase
{
    /**
     * The keys of _keyOf() that a person can solve with renew().
     *
     * @var string[]
     */
    const RENEWABLE = ['another', 'lost', 'copy'];
    /**
     * Seconds before listing() starts no new folder and no new node. Only a test
     * changes it.
     *
     * @var int
     */
    private static $_seconds = 30;

    /**
     * The state of each image store of a node, now.
     *
     * @param int $nodeID the node
     *
     * @throws \Exception code 403 with no storagenode.edit, 404 for a hidden node
     *
     * @return array[] each `folder`, `record` and `live` (an ID, or '' for none),
     *                 `color` and `label` of the badge, `texts` with the
     *                 sentences, and `canRenew`
     */
    public static function listing(int $nodeID): array
    {
        $Node = self::_node($nodeID);
        $end = hrtime(true) + self::$_seconds * 1e9;
        $isNas = (bool)(int)$Node->get('isExternal');
        $isEnabled = in_array($nodeID, StoreNodes::enabled(), true);
        $records = StorePlaces::recorded()[$nodeID] ?? [];
        $rows = [];
        foreach (self::_foldersOf($nodeID) as $folder) {
            $row = ['folder' => $folder, 'record' => $records[StorePlaces::spelled($folder)] ?? '', 'live' => '', 'canRenew' => false];
            if (!$isEnabled) {
                $rows[] = $row + self::_badge('secondary', _('Disabled'), _('This storage node is disabled. FOG does not check its image stores.'));
                continue;
            }
            try {
                $rows[] = self::_row($nodeID, $row, $isNas, $end);
            } catch (\Throwable $e) {
                self::logFault(sprintf(_('FOG could not read the state of an image store: %s'), $e->getMessage()));
                $rows[] = $row + self::_notChecked(StoreNodes::UNREADABLE);
            }
        }
        return $rows;
    }

    /**
     * Takes a folder as a new image store, because a person says that its disk
     * is new. Only two IDs can get into the record: the one that the page showed
     * in the folder, or one that this call makes.
     *
     * The share of the old store can come back at any moment, and then the path
     * shows another folder. A record with the ID of the local folder below it
     * would make a later delete take that folder for a mounted store. So the
     * folder is read once more after the record is written, and the old record
     * comes back when it does not show the same ID.
     *
     * @param int    $nodeID the node
     * @param string $folder the folder, as listing() gave it
     * @param string $record the ID on record that the page showed, '' for none
     * @param string $live   the ID in the folder that the page showed, '' for none
     *
     * @throws \Exception code 403 without full access, 404 for a hidden node, 409
     *                    when the folder is not as the page showed it, or changes
     *
     * @return void
     */
    public static function renew(int $nodeID, string $folder, string $record, string $live): void
    {
        Authorization::assertPermission('*', _('Only a user with full access can use a folder as a new image store.'));
        $Node = self::_node($nodeID);
        $why = null;
        $ssh = null;
        // The record first: a pass can write one for a new store meanwhile.
        $isSame = $record === (StorePlaces::recorded()[$nodeID][StorePlaces::spelled($folder)] ?? '')
            && in_array($folder, self::_foldersOf($nodeID), true) && in_array($nodeID, StoreNodes::enabled(), true);
        if ($isSame) {
            $ssh = StoreNodes::session($nodeID, $folder, $why, StoreClash::LIMIT);
        }
        $now = null === $ssh ? null : StoreId::look($ssh, $folder);
        $isUnread = false;
        $copy = null === $ssh ? null : StoreId::copied($ssh, $folder, $isUnread);
        if (null === $ssh || $live !== (StoreId::isId($now) ? $now : '')
            || !in_array(self::_keyOf($ssh, $folder, $record, $now), self::RENEWABLE, true)
        ) {
            throw self::_conflict(_('The folder changed since the page loaded. Refresh the list.'));
        }
        $id = '' !== $live ? $live : StoreId::make($ssh, $folder, static function () use ($ssh, $folder, $copy, $isUnread): bool {
            // The second copy of the old store is there again when its share is.
            $isUnreadNow = false;
            return !$isUnread && $copy === StoreId::copied($ssh, $folder, $isUnreadNow) && !$isUnreadNow;
        });
        if (null === $id) {
            throw self::_conflict(_('FOG could not write a new ID in this folder, so it keeps the old record. Check that the right disk is mounted, and that the user of the storage node can write in this folder. Then refresh the list.'));
        }
        try {
            StorePlaces::store($nodeID, $folder, $id);
            usleep(StoreId::$waitMicroseconds);
            if ($id !== StoreId::look($ssh, $folder)) {
                throw self::_conflict(_('The disk of this folder changed. Nothing was changed. Refresh the list.'));
            }
            $audit = Audit::recordAside(
                [
                    'type' => Audit::STORAGENODE_STORE_RENEWED,
                    'subjectType' => 'storagenode',
                    'subjectID' => $nodeID,
                    'subjectLabel' => (string)$Node->get('name'),
                    'permission' => '*',
                    'outcome' => Audit::ALLOWED,
                    'renderable' => 1,
                    'text' => sprintf('%s: old ID %s, new ID %s', $folder, '' === $record ? 'none' : $record, $id)
                ]
            );
            if (!$audit) {
                throw new \RuntimeException(_('The audit log could not be written. Nothing was changed.'));
            }
        } catch (\Throwable $e) {
            if ('' === $record) {
                StorePlaces::remove($nodeID, $folder);
            } else {
                StorePlaces::store($nodeID, $folder, $record);
            }
            throw $e;
        }
        // Without it the list says so, and the next pass writes it.
        StoreId::copy($ssh, $folder, $id);
    }

    /**
     * The node, when the user may edit it and can see it. It reads the settings
     * of the nodes again.
     */
    private static function _node(int $nodeID): StorageNode
    {
        Authorization::assertPermission('storagenode.edit');
        $Node = new StorageNode($nodeID);
        if ($nodeID < 1 || !Authorization::objectInScope('storagenode', $nodeID) || !$Node->isValid()) {
            throw new \RuntimeException(_('This storage node was not found.'), HTTPResponseCodes::HTTP_NOT_FOUND);
        }
        StoreNodes::refresh();
        return $Node;
    }

    /** The image folders of a node, one spelling of each. */
    private static function _foldersOf(int $nodeID): array
    {
        $folders = [];
        foreach (StoreNodes::roots()[$nodeID] ?? [] as $root) {
            $folders[StorePlaces::spelled($root)] = '' === $root ? '/' : $root;
        }
        return array_values($folders);
    }

    /**
     * What the folder of an enabled node is. The first match wins.
     *
     * @param FOGSSH      $ssh    a session of the node
     * @param string      $folder the folder
     * @param string      $record the ID on record, '' for none
     * @param string|null $live   the answer of StoreId::look()
     *
     * @return string|null null when nobody can tell
     */
    private static function _keyOf(FOGSSH $ssh, string $folder, string $record, ?string $live): ?string
    {
        $hasMountFile = null === $live ? null : StoreId::hasMountFile($ssh, $folder);
        $isBlocked = true !== $hasMountFile ? null : StoreId::isBlocked($ssh, $folder);
        if (false === $hasMountFile) {
            return 'unmounted';
        }
        if (null === $isBlocked) {
            return null;
        }
        if ($isBlocked) {
            return 'blocked';
        }
        if (StoreId::isId($live)) {
            return '' === $record ? 'unrecorded' : ($live === $record ? 'ok' : 'another');
        }
        // look() gives it for the dev folder of a store too, with its .mntcheck.
        if (StoreId::NO_STORE === $live) {
            return 'dev';
        }
        if ('' !== $record) {
            return 'lost';
        }
        $isUnread = false;
        $copy = StoreId::copied($ssh, $folder, $isUnread);
        if ($isUnread) {
            return $ssh->isStuck() ? null : 'unreadcopy';
        }
        if (null !== $copy && [] !== StorePlaces::places($copy)) {
            return 'copy';
        }
        // A folder that takes no file never gets an ID. Only a file shows it:
        // the mode says nothing about a share or a disk that is read-only.
        if (null === StoreId::clock($ssh, $folder)) {
            return $ssh->isStuck() ? null : 'blocked';
        }
        return 'new';
    }

    /** Reads one store. $row has the folder and the record. */
    private static function _row(int $nodeID, array $row, bool $isNas, float $end): array
    {
        $folder = $row['folder'];
        if (hrtime(true) >= $end) {
            return $row + self::_notChecked('late');
        }
        $why = null;
        $ssh = StoreNodes::session($nodeID, $folder, $why, StoreClash::LIMIT);
        $live = null === $ssh ? null : StoreId::look($ssh, $folder);
        $key = null === $ssh ? null : self::_keyOf($ssh, $folder, $row['record'], $live);
        if (null === $ssh || null === $key) {
            $why = null !== $ssh && $ssh->isStuck() ? StoreNodes::HUNG : $why ?? StoreNodes::UNREADABLE;
            $state = self::_notChecked($why);
        } else {
            $row['live'] = StoreId::isId($live) ? (string)$live : '';
            $state = self::_state($ssh, $nodeID, $row, $key, $isNas, $end);
        }
        $row['canRenew'] = in_array($key, self::RENEWABLE, true);
        $isUsedTwice = false;
        $state['texts'] = array_merge($state['texts'], self::_sameID($ssh, $nodeID, $row, $end, $isUsedTwice));
        // The badge must not say OK beside that line. A warning stays as it is.
        if ($isUsedTwice && 'success' === $state['color']) {
            $state = self::_badge('warning', _('Shared by two groups'), ...$state['texts']);
        }
        return $row + $state;
    }

    /** The badge of a key of _keyOf(). */
    private static function _state(FOGSSH $ssh, int $nodeID, array $row, string $key, bool $isNas, float $end): array
    {
        switch ($key) {
            case 'unmounted':
                return self::_badge(
                    'danger',
                    _('No .mntcheck file'),
                    $isNas
                        ? _('This folder has no .mntcheck file. Check that its disk is mounted. If this is a new disk, make an empty file .mntcheck in this folder. Then refresh.')
                        : _('This folder has no .mntcheck file. Check that its disk is mounted. If this is a new disk, run the FOG installer on the node, or make an empty file .mntcheck in this folder. Then refresh.')
                );
            case 'blocked':
                return self::_badge('danger', _('No ID'), _('FOG cannot write .fog-store-id. Check the rights, and that it is no folder.'));
            case 'dev':
                return self::_badge('secondary', _('Not checked'), _('This is the dev folder of another image store, so it has no ID of its own.'));
            case 'ok':
                return $row['record'] === StoreId::copied($ssh, $row['folder'])
                    ? self::_badge('success', _('OK'))
                    : self::_badge(
                        'warning',
                        _('No second copy'),
                        _('FOG cannot write the second copy of the ID. Without it, FOG cannot write the ID again when the .fog-store-id file is lost. Check that the user of the storage node can write in this folder, and that .fog-store-id.copy is no folder.')
                    );
            case 'another':
                return self::_badge('warning', _('Another ID'), _('This folder had another ID. The share may not be mounted.'));
            case 'lost':
                return self::_badge(
                    'warning',
                    _('ID lost'),
                    _('This folder lost its ID. The share may not be mounted.'),
                    self::_whyNoRepair($ssh, $nodeID, $row, $end)
                );
            case 'unrecorded':
                return self::_badge('secondary', _('New'), _('FOG records its ID in the next pass.'));
            case 'unreadcopy':
                return self::_badge('warning', _('No ID'), StoreIdPass::unreadCopyText($nodeID, $row['folder']));
            case 'copy':
                return self::_badge('warning', _('Copy'), _('This looks like a copy of another image store.'));
            default:
                return self::_badge('secondary', _('New'), _('FOG gives it an ID in the next pass.'));
        }
    }

    /**
     * Why the pass does not write the lost ID again, when another place on
     * record is the reason. '' for no such reason.
     */
    private static function _whyNoRepair(FOGSSH $ssh, int $nodeID, array $row, float $end): string
    {
        if ($row['record'] !== StoreId::copied($ssh, $row['folder'])) {
            return '';
        }
        $places = StorePlaces::places($row['record']);
        // canRepair() uses the sessions that are open. So open them here, with
        // the limit for a person who waits.
        foreach ($places as $place) {
            if (hrtime(true) >= $end) {
                return '';
            }
            $why = null;
            StoreNodes::session($place['node'], $place['path'], $why, StoreClash::LIMIT);
        }
        $refusal = null;
        if (hrtime(true) >= $end || StoreIdPass::canRepair($ssh, $nodeID, $row['folder'], $row['record'], $refusal) || null === $refusal) {
            return '';
        }
        return StoragePaths::canName(...array_column($places, 'node'))
            ? $refusal
            : _('FOG cannot prove that this is still the same image store, so it does not write the ID again. Check that the disk is mounted, also on the other storage nodes that use this store.');
    }

    /**
     * What a person reads when a node of another storage group has a store with
     * the same ID on record. Two storage groups must not use one image store
     * (StoreClash), and a refusal at a save needs an answer of both nodes.
     *
     * @param bool $isUsedTwice is set to true when both groups use one folder
     *
     * @return string[] one text for each such store
     */
    private static function _sameID(?FOGSSH $ssh, int $nodeID, array $row, float $end, bool &$isUsedTwice): array
    {
        $id = '' !== $row['live'] ? $row['live'] : $row['record'];
        if ('' === $id) {
            return [];
        }
        // Node ID => the ID and the name of its storage group.
        $groups = array_map('current', self::$DB->link()->query(
            'SELECT `ngmID`, `ngmGroupID` AS `id`, `ngName` AS `name` FROM `nfsGroupMembers` LEFT JOIN `nfsGroups` ON `ngID` = `ngmGroupID`'
        )->fetchAll(\PDO::FETCH_GROUP | \PDO::FETCH_ASSOC));
        $texts = [];
        foreach (StorePlaces::places($id) as $place) {
            $group = $groups[$place['node']] ?? null;
            if (null === $group || (int)$group['id'] === (int)($groups[$nodeID]['id'] ?? 0)) {
                continue;
            }
            // The other node does not use this folder any more.
            if (!StoreNodes::isRoot($place['node'], $place['path'])) {
                continue;
            }
            $isShared = null;
            $isLive = false;
            if (null !== $ssh && hrtime(true) < $end) {
                $why = null;
                $other = StoreNodes::session($place['node'], $place['path'], $why, StoreClash::LIMIT);
                $isShared = null === $other ? null : StoreId::isShared($ssh, $row['folder'], $other, $place['path']);
                // Two copies only when both show the ID at this moment. Else one
                // of the two can be the local folder below a share.
                $isLive = null !== $other && false === $isShared
                    && $id === StoreId::look($other, $place['path']) && $id === StoreId::look($ssh, $row['folder']);
            }
            $texts[] = StoragePaths::canName($nodeID, $place['node'])
                ? sprintf(
                    _('The image store %1$s of the storage node %2$s in the storage group %3$s has the same ID.'),
                    $place['path'],
                    StoreNodes::name($place['node']),
                    (string)$group['name']
                )
                : _('An image store in another storage group has the same ID.');
            if ($isShared) {
                $isUsedTwice = true;
                $texts[] = _('Both groups use one folder, and a delete in one removes the images of the other.');
            } elseif ($isLive) {
                $texts[] = _('It is a copy. To make it a store of its own, delete .fog-store-id and .fog-store-id.copy in this folder. Then refresh the list, select this folder, and click "Use as a new image store".');
            } else {
                $texts[] = _('FOG cannot tell whether this is one folder or a copy. Check that both disks are mounted.');
            }
        }
        return $texts;
    }

    /** Why a store was not checked. */
    private static function _notChecked(string $why): array
    {
        $texts = [
            StoreNodes::OFF => _('The storage node does not answer, or FOG cannot sign in to it.'),
            StoreNodes::HUNG => _('This folder or its storage node does not answer in time. Check its disk, its network share and the SSH server of the node.'),
            StoreNodes::UNREADABLE => _('FOG cannot read this folder. Check that the user of the storage node can read it.'),
            'late' => _('The other folders took too long, so FOG did not read this one. Refresh the list to read it.')
        ];
        return self::_badge('secondary', _('Not checked'), $texts[$why]);
    }

    /** A badge and its sentences. */
    private static function _badge(string $color, string $label, string ...$texts): array
    {
        return ['color' => $color, 'label' => $label, 'texts' => array_values(array_filter($texts))];
    }

    /** A refusal that asks for a new look at the list. */
    private static function _conflict(string $text): \RuntimeException
    {
        return new \RuntimeException($text, HTTPResponseCodes::HTTP_CONFLICT);
    }
}
