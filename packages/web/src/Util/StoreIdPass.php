<?php
/**
 * Gives each image store its ID, and keeps the records of the IDs (#4177).
 *
 * PHP version 7.4+
 *
 * @category StoreIdPass
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Net\FOGSSH;
use FOG\Service\NodeWrites;

/**
 * FOG owns the ID file, so this pass writes it again when a person changed it.
 * But a folder that does not show its ID can also be the local folder below a
 * share that is not mounted. With the ID of the share in it, a delete would
 * read "another folder, and its disk is there", and remove files that this
 * node needs. So the ID is written again only when the second copy of it is in
 * the folder, and each other place on record shows this folder (canRepair()).
 *
 * A record is never replaced: a folder with another ID can be that local folder
 * too. A person confirms a new disk.
 *
 * @category StoreIdPass
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class StoreIdPass extends FOGBase
{
    /**
     * How many old probe files one pass removes.
     *
     * @var int
     */
    const PROBES = 10;
    /**
     * Seconds in a day: how old a probe file must be, and how long the same
     * warning is left out of the log.
     *
     * @var int
     */
    const DAY = 86400;

    /**
     * Looks at the image folder and the pools of each enabled node. The main
     * server only. An error at one node or store does not stop the others.
     *
     * @throws \Exception when the database cannot be read
     *
     * @return void
     */
    public static function run(): void
    {
        if (NodeWrites::active()) {
            return;
        }
        try {
            // The records before the settings: a record that another pass makes
            // for a new path in between must not look like one of an old path.
            $records = StorePlaces::recorded();
            StoreNodes::refresh();
            $roots = StoreNodes::roots();
            foreach ($records as $nodeID => $folders) {
                $known = array_map([StorePlaces::class, 'spelled'], $roots[$nodeID] ?? []);
                foreach (array_diff(array_map('strval', array_keys($folders)), $known) as $folder) {
                    StorePlaces::remove($nodeID, $folder);
                }
            }
            $new = [];
            $left = self::PROBES;
            foreach (StoreNodes::enabled() as $nodeID) {
                $places = [];
                foreach ($roots[$nodeID] ?? [] as $root) {
                    $places[StorePlaces::spelled($root)] = '' === $root ? '/' : $root;
                }
                foreach ($places as $spelled => $folder) {
                    try {
                        if (self::_check($nodeID, $folder, $records[$nodeID][$spelled] ?? null)) {
                            $new[] = [$nodeID, $folder];
                        }
                        self::_removeProbes($nodeID, $folder, $left);
                    } catch (\Throwable $e) {
                        self::_warnError($nodeID, $folder, $e);
                    }
                }
            }
            self::_readAgain($new);
            StoreAttachments::run();
        } finally {
            // The queue runs next. A store that got its ID can be a folder of
            // another node too, and that answer is an old one.
            StoreNodes::forget();
        }
    }

    /**
     * Checks one store.
     *
     * @param int         $nodeID the node
     * @param string      $folder the folder on the node
     * @param string|null $record the ID that FOG read there before
     *
     * @return bool true when the store must be read once more (_readAgain())
     */
    private static function _check(int $nodeID, string $folder, ?string $record): bool
    {
        $live = StoreNodes::look($nodeID, $folder, true);
        $ssh = StoreNodes::session($nodeID, $folder, $why);
        if (null === $ssh) {
            // StoreNodes logs a folder that hangs.
            if (StoreNodes::OFF === $why) {
                self::_warn(_('The storage node %2$s does not answer, or FOG cannot sign in to it, so FOG cannot read the ID of its image stores.'), $nodeID, '');
            }
            return false;
        }
        $id = $record;
        $canWrite = in_array($live, [StoreId::NO_ID, StoreId::OTHER], true);
        if (null === $id) {
            if (null !== $live && StoreId::isId($live)) {
                StorePlaces::store($nodeID, $folder, $live);
                return true;
            }
            $isUnread = false;
            $copy = $canWrite ? StoreId::copied($ssh, $folder, $isUnread) : null;
            if ($isUnread) {
                self::logFaultOnce(self::unreadCopyText($nodeID, $folder), self::DAY);
                return false;
            }
            // A new ID in a damaged store of another place would make it another
            // store for that place, and a delete there would read it so.
            if (null !== $copy && [] !== StorePlaces::places($copy)) {
                $id = $copy;
            }
        }
        if (null === $id) {
            if ($canWrite) {
                StoreId::ensure($ssh, $nodeID, $folder, null, static function () use ($ssh, $folder, $copy): bool {
                    // The share can be back since the look at the copy.
                    $isUnread = false;
                    return $copy === StoreId::copied($ssh, $folder, $isUnread) && !$isUnread;
                });
                $live = StoreNodes::look($nodeID, $folder, true);
                if (null !== $live && (StoreId::NO_ID === $live || StoreId::isId($live))) {
                    return true;
                }
            }
            self::_warnNoID($nodeID, $folder, $live);
            return false;
        }
        $refusal = null;
        $isProven = static function () use ($ssh, $nodeID, $folder, $id, &$refusal): bool {
            return self::canRepair($ssh, $nodeID, $folder, $id, $refusal);
        };
        // Once before the file is opened, so that a refusal writes nothing there,
        // and once more while it is open.
        if ($canWrite && $isProven()) {
            StoreId::ensure($ssh, $nodeID, $folder, $id, $isProven);
            $live = StoreNodes::look($nodeID, $folder, true);
        }
        if ($live === $id) {
            if (null === $record) {
                StorePlaces::store($nodeID, $folder, $id);
            }
            self::_keepCopy($nodeID, $folder, $id);
            return false;
        }
        if (null !== $refusal) {
            self::logFaultOnce($refusal, self::DAY);
            return false;
        }
        if (null === $record) {
            self::_warn(
                _('The image store %1$s on the storage node %2$s has no ID, and its .fog-store-id.copy file has the ID of a store on record. FOG cannot tell that the two are one store, so it writes no ID there now. Check that the disk is mounted.'),
                $nodeID,
                $folder
            );
            return false;
        }
        self::_warn(
            _('The image store %1$s on the storage node %2$s does not show the ID that it had, so its disk is possibly not mounted. FOG keeps the old ID, and a delete can wait for this store. Check that the disk is mounted. If this is a new disk, open the storage node in the web UI and click "Use as a new image store" for this folder.'),
            $nodeID,
            $folder
        );
        return false;
    }

    /**
     * Writes the second copy of the ID when it is missing or wrong.
     *
     * @param int    $nodeID the node
     * @param string $folder a store that shows its ID on record
     * @param string $id     that ID
     *
     * @return void
     */
    private static function _keepCopy(int $nodeID, string $folder, string $id): void
    {
        $ssh = StoreNodes::session($nodeID, $folder);
        if (null === $ssh || $id === StoreId::copied($ssh, $folder) || StoreId::copy($ssh, $folder, $id)) {
            return;
        }
        self::_warn(
            _('FOG cannot write the .fog-store-id.copy file in the image store %1$s on the storage node %2$s. Without it, FOG cannot write the ID again when the .fog-store-id file is lost. Check that the user of the storage node can write in that folder, and that .fog-store-id.copy is no folder.'),
            $nodeID,
            $folder
        );
    }

    /**
     * Logs why a store has no ID.
     *
     * @param int         $nodeID the node
     * @param string      $folder the folder on the node
     * @param string|null $live   the answer of StoreId::look()
     *
     * @return void
     */
    private static function _warnNoID(int $nodeID, string $folder, ?string $live): void
    {
        $ssh = StoreNodes::session($nodeID, $folder);
        self::_warn(
            StoreId::NO_STORE === $live || (null !== $ssh && false === StoreId::hasMountFile($ssh, $folder))
                ? _('The image store %1$s on the storage node %2$s has no .mntcheck file, or a link or a folder has that name, so FOG gives the store no ID. Check that its disk is mounted.')
                : _('FOG cannot read or write the .fog-store-id file of the image store %1$s on the storage node %2$s, so the store has no ID. Check that the user of the storage node can write in that folder, and that .fog-store-id is no folder.'),
            $nodeID,
            $folder
        );
    }

    /**
     * What a person reads about a store whose second copy cannot be read.
     *
     * @param int    $nodeID the node
     * @param string $folder the store
     *
     * @return string
     */
    public static function unreadCopyText(int $nodeID, string $folder): string
    {
        return sprintf(
            _('FOG cannot read the .fog-store-id.copy file of the image store %1$s on the storage node %2$s. It can have the ID of this store, so FOG gives the store no new ID now. Check that the user of the storage node can read that file.'),
            $folder,
            StoreNodes::name($nodeID)
        );
    }

    /**
     * Whether the ID can be written again in a folder that shows none. It needs
     * the second copy of the ID. But a copy of the whole store has that file
     * too, for example the old local folder below the share, where a person
     * deleted only .fog-store-id. Another node that still has the share finds
     * it: that place shows the ID, and does not see a file of this folder.
     *
     * So each other place on record must see the file. Any other answer can come
     * from the local folder below a share that is off, also the ID of another
     * store, and then the repair waits. Two mount points that lead to one local
     * folder look like one damaged store, and FOG repairs that.
     *
     * It writes only the probe file of StoreId::sharedWith(). The storage node
     * page asks it too, to say why the pass does not repair a store.
     *
     * @param FOGSSH      $ssh     a session of the node
     * @param int         $nodeID  the node
     * @param string      $folder  the folder on the node
     * @param string      $id      the ID on record
     * @param string|null $refusal is set to the text for the log when the usual
     *                             one of _check() does not name the reason
     *
     * @return bool
     */
    public static function canRepair(FOGSSH $ssh, int $nodeID, string $folder, string $id, ?string &$refusal = null): bool
    {
        if ($id !== StoreId::copied($ssh, $folder)) {
            return false;
        }
        $places = $others = [];
        foreach (StorePlaces::places($id) as $place) {
            if ($place['node'] === $nodeID && StorePlaces::spelled($place['path']) === StorePlaces::spelled($folder)) {
                continue;
            }
            $session = StoreNodes::session($place['node'], $place['path']);
            if (null === $session) {
                $refusal = self::_unproven($nodeID, $folder, $place);
                return false;
            }
            $places[] = $place;
            $others[] = [$session, $place['path']];
        }
        if ([] === $others) {
            return true;
        }
        $isRefused = false;
        $seen = StoreId::sharedWith($ssh, $folder, $others, $isRefused);
        if ($isRefused) {
            $refusal = sprintf(
                _('The image store %1$s on the storage node %2$s does not show the ID that it had, and FOG cannot write a file there, so it cannot write the ID again. FOG keeps the old ID, and a delete can wait for this store. Check that the disk is mounted and not full, and that the user of the storage node can write in that folder.'),
                $folder,
                StoreNodes::name($nodeID)
            );
            return false;
        }
        foreach ($seen as $key => $isShared) {
            if (true === $isShared) {
                continue;
            }
            $live = false === $isShared ? StoreNodes::look($places[$key]['node'], $places[$key]['path'], true) : null;
            if ($id === $live) {
                return false;
            }
            $refusal = self::_unproven($nodeID, $folder, $places[$key], null !== $live && StoreId::isId($live));
            return false;
        }
        return true;
    }

    /** The text for the log when another place on record does not show this folder. */
    private static function _unproven(int $nodeID, string $folder, array $place, bool $isOther = false): string
    {
        return sprintf(
            $isOther
                ? _('The image store %1$s on the storage node %2$s does not show the ID that it had, and FOG does not write it again now: the image store %3$s on the storage node %4$s had the same ID, and it shows another image store now. FOG keeps the old ID, and a delete can wait for this store. Check that both disks are mounted.')
                : _('The image store %1$s on the storage node %2$s does not show the ID that it had, and FOG does not write it again now: the image store %3$s on the storage node %4$s had the same ID, and FOG cannot tell which store is there now. FOG keeps the old ID, and a delete can wait for this store. Check that both disks are mounted. If the storage node %4$s is off, switch it on. If it is gone, delete it in FOG.'),
            $folder,
            StoreNodes::name($nodeID),
            $place['path'],
            StoreNodes::name($place['node'])
        );
    }

    /**
     * Reads the stores with a new ID once more. Two passes can write one file at
     * the same time, and the last one wins. The wait lets the other one end its
     * write.
     *
     * @param array[] $new each [the node ID, the folder]
     *
     * @return void
     */
    private static function _readAgain(array $new): void
    {
        if ([] === $new) {
            return;
        }
        usleep(StoreId::$waitMicroseconds);
        foreach ($new as list($nodeID, $folder)) {
            try {
                $live = StoreNodes::look($nodeID, $folder, true);
                if (null !== $live && StoreId::isId($live)) {
                    StorePlaces::store($nodeID, $folder, $live);
                    self::_keepCopy($nodeID, $folder, $live);
                } else {
                    self::_warnNoID($nodeID, $folder, $live);
                }
            } catch (\Throwable $e) {
                self::_warnError($nodeID, $folder, $e);
            }
        }
    }

    /**
     * Removes old probe files of StoreId::sharedWith(): a service that stops
     * in the middle leaves one. Only a file with exactly such a name.
     *
     * @param int    $nodeID the node
     * @param string $folder the store
     * @param int    $left   how many this pass can still remove
     *
     * @return void
     */
    private static function _removeProbes(int $nodeID, string $folder, int &$left): void
    {
        $ssh = StoreNodes::session($nodeID, $folder);
        if (null === $ssh || $left < 1) {
            return;
        }
        $names = array_filter($ssh->listDir($folder) ?? [], [StoreId::class, 'isProbeName']);
        $now = [] === $names ? null : StoreId::clock($ssh, $folder);
        if (null === $now) {
            return;
        }
        $folder = rtrim($folder, '/');
        // A client can make many such names, so not all of them in one pass.
        foreach (array_slice($names, 0, self::PROBES * 10) as $name) {
            $stat = @$ssh->sftp_lstat("$folder/$name");
            $isFile = is_array($stat) && 0100000 === ((int)($stat['mode'] ?? 0) & 0170000);
            if ($left > 0 && $isFile && (int)($stat['mtime'] ?? $now) < $now - self::DAY && $ssh->unlinkFile("$folder/$name")) {
                $left--;
            }
        }
    }

    /** Logs an error that stopped the check of one store. */
    private static function _warnError(int $nodeID, string $folder, \Throwable $e): void
    {
        self::_warn(_('FOG cannot check the ID of the image store %1$s on the storage node %2$s: %3$s'), $nodeID, $folder, $e->getMessage());
    }

    /**
     * Logs a warning about a store once a day.
     *
     * @param string $text   with %1$s for the folder, %2$s for the node and
     *                       %3$s for $why
     * @param int    $nodeID the node
     * @param string $folder the folder
     * @param string $why    the text of an error
     *
     * @return void
     */
    private static function _warn(string $text, int $nodeID, string $folder, string $why = ''): void
    {
        self::logFaultOnce(sprintf($text, $folder, StoreNodes::name($nodeID), $why), self::DAY);
    }
}
