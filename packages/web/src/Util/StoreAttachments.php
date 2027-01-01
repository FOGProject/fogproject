<?php
/**
 * The records of the image stores, and the folders that lead to them (#4248).
 *
 * PHP version 7.4+
 *
 * @category StoreAttachments
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Db\DatabaseManager;
use FOG\Service\NodeWrites;

/**
 * An image store has one row in imageStores. A folder of a node is attached to
 * it by imageStorePlaces.ispAttachedStoreID (ADR 0076).
 *
 * The first folder with an ID makes the store. An equal ID is no proof for
 * another one: a copied disk has the same ID file. So another folder is attached
 * only when a file that FOG makes through one folder is seen through the other.
 *
 * An attachment says that the two folders were one store at the moment of the
 * attachment. A disk can change later behind the same path and the same ID. So
 * a reader must prove it again with a live probe file before it skips a copy or
 * a job because of an attachment.
 *
 * An attachment stays while its node is off, disabled or hangs, and while the
 * folder does not show its ID. Only another ID on record clears it
 * (StorePlaces::store()).
 *
 * @category StoreAttachments
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class StoreAttachments extends FOGBase
{
    /**
     * How many characters of a name fit in istName.
     *
     * @var int
     */
    const NAME_LENGTH = 250;
    /**
     * What is true for a store that nothing leads to: no folder is attached to
     * it, and no folder has its ID on record.
     *
     * @var string
     */
    const UNUSED = 'NOT EXISTS (SELECT 1 FROM `imageStorePlaces`'
        . ' WHERE `ispAttachedStoreID` = `istID` OR `ispStoreID` = `istStoreID`)';

    /**
     * Attaches the folders of the enabled nodes that have no store. StoreIdPass
     * calls it at its end, after StoreNodes::refresh(). It throws nothing: the
     * delete queue runs next.
     *
     * @return void
     */
    public static function run(): void
    {
        if (NodeWrites::active()) {
            return;
        }
        try {
            // Never from tableColumns(), which keeps its answer: this service can
            // be older than the schema step.
            if (DatabaseManager::getColumns('imageStores', 'istStoreID') < 1
                || DatabaseManager::getColumns('imageStorePlaces', 'ispAttachedStoreID') < 1
            ) {
                return;
            }
            self::_clearOld();
            foreach (self::_unattached() as $place) {
                try {
                    self::_attach($place);
                } catch (\Throwable $e) {
                    self::_logError($e);
                }
            }
            self::_removeUnused();
        } catch (\Throwable $e) {
            self::_logError($e);
        }
    }

    /**
     * Clears each attachment to a store with another ID than the folder has on
     * record. StorePlaces::store() does it too, but a service from before the
     * update does not.
     *
     * @return void
     */
    private static function _clearOld(): void
    {
        $old = '`imageStorePlaces` JOIN `imageStores` ON `istID` = `ispAttachedStoreID`';
        $isOld = '`istStoreID` <> `ispStoreID`';
        if ([] !== self::_rows("SELECT `ispID` FROM $old WHERE $isOld")) {
            self::$DB->link()->exec("UPDATE $old SET `ispAttachedStoreID` = NULL WHERE $isOld");
        }
    }

    /**
     * The folders of enabled nodes with no attachment.
     *
     * @return array<int, array{ispID: int|string, node: int, path: string, id: string}>
     */
    private static function _unattached(): array
    {
        return self::_places('`ispAttachedStoreID` IS NULL ORDER BY `ispNodeID`, `ispID`');
    }

    /**
     * The folders of enabled nodes that are attached to the store with an ID.
     *
     * @param string $id the ID
     *
     * @return array<int, array{ispID: int|string, node: int, path: string, id: string}>
     */
    private static function _attached(string $id): array
    {
        return self::_places(
            '`ispAttachedStoreID` = (SELECT `istID` FROM `imageStores` WHERE `istStoreID` = ?) ORDER BY `ispID`',
            $id
        );
    }

    /** The folders of enabled nodes for the end of a statement. */
    private static function _places(string $where, string ...$values): array
    {
        $enabled = StoreNodes::enabled();
        $places = [];
        foreach (self::_rows("SELECT `ispID`, `ispNodeID`, `ispPath`, `ispStoreID` FROM `imageStorePlaces` WHERE $where", ...$values) as $row) {
            if (in_array((int)$row['ispNodeID'], $enabled, true)) {
                $places[] = [
                    'ispID' => $row['ispID'], 'node' => (int)$row['ispNodeID'],
                    'path' => (string)$row['ispPath'], 'id' => (string)$row['ispStoreID']
                ];
            }
        }
        return $places;
    }

    /**
     * Attaches one folder, when it shows its ID now and the store is new or the
     * proof is there.
     *
     * @param array $place one of _unattached()
     *
     * @return void
     */
    private static function _attach(array $place): void
    {
        if (!self::_isLive($place, $place['id']) || self::_attachFirst($place)) {
            return;
        }
        $others = array_filter(self::_attached($place['id']), static function (array $other) use ($place): bool {
            return self::_isLive($other, $place['id']);
        });
        $seen = [] === $others ? [] : self::_ask($place, $others);
        $proof = null;
        foreach ($others as $key => $other) {
            if (false === ($seen[$key] ?? null)) {
                self::_logDifferent($place, $other);
                return;
            }
            if (null === $proof && true === ($seen[$key] ?? null)) {
                $proof = $other;
            }
        }
        if (null !== $proof) {
            self::_attachBeside($place, $proof);
        }
    }

    /** Whether a folder shows an ID at this moment. */
    private static function _isLive(array $place, string $id): bool
    {
        return $id === StoreNodes::look($place['node'], $place['path'], true);
    }

    /**
     * Attaches a folder to the store with its ID when no folder is attached to
     * it, and makes the store when there is none. Another pass can do the same
     * now, so the row of the store is locked.
     *
     * @param array $place as _attach()
     *
     * @return bool false when a folder is attached to the store, so this one
     *              needs the proof
     */
    private static function _attachFirst(array $place): bool
    {
        $isUsed = 'SELECT 1 FROM `imageStorePlaces` JOIN `imageStores` ON `istID` = `ispAttachedStoreID` WHERE `istStoreID` = ? LIMIT 1';
        // A copy of a store comes here in each pass. It must not write then.
        if ([] !== self::_rows($isUsed, $place['id'])) {
            return false;
        }
        return self::$DB->retryTransaction(static function () use ($place, $isUsed): bool {
            // Not INSERT IGNORE: for a row that is there, that takes a shared
            // lock, and two passes with one would block each other below.
            self::_write(
                'INSERT INTO `imageStores` (`istName`, `istStoreID`, `istCreatedTime`) VALUES (?, ?, NOW())'
                . ' ON DUPLICATE KEY UPDATE `istStoreID` = `istStoreID`',
                mb_substr(StoreNodes::name($place['node']) . ': ' . $place['path'], 0, self::NAME_LENGTH),
                $place['id']
            );
            $store = self::_rows('SELECT `istID` FROM `imageStores` WHERE `istStoreID` = ? FOR UPDATE', $place['id'])[0]['istID'];
            if ([] !== self::_rows($isUsed, $place['id'])) {
                return false;
            }
            self::_write(
                'UPDATE `imageStorePlaces` SET `ispAttachedStoreID` = ?'
                . ' WHERE `ispID` = ? AND `ispStoreID` = ? AND `ispAttachedStoreID` IS NULL',
                $store,
                $place['ispID'],
                $place['id']
            );
            return true;
        });
    }

    /**
     * Attaches a folder to the store of another folder that is proven to be the
     * same one. It writes nothing when one of the two records changed since the
     * proof.
     *
     * @param array $place as _attach()
     * @param array $proof the attached folder
     *
     * @return void
     */
    private static function _attachBeside(array $place, array $proof): void
    {
        self::_write(
            'UPDATE `imageStorePlaces` AS `new` JOIN `imageStorePlaces` AS `proof` ON `proof`.`ispID` = ?'
            . ' JOIN `imageStores` ON `istID` = `proof`.`ispAttachedStoreID`'
            . ' SET `new`.`ispAttachedStoreID` = `istID`'
            . ' WHERE `new`.`ispID` = ? AND `new`.`ispStoreID` = ? AND `new`.`ispAttachedStoreID` IS NULL'
            . ' AND `istStoreID` = `new`.`ispStoreID`',
            $proof['ispID'],
            $place['ispID'],
            $place['id']
        );
    }

    /**
     * Asks with a probe file whether a folder and others are one folder. The new
     * folder gets the file. When it takes none, each other folder gets one.
     *
     * @param array                         $place  the new folder
     * @param non-empty-array<int, array>   $others the attached folders
     *
     * @return array<int|string, bool|null> by the key of $others. An answer
     *         counts only when both folders still show the ID after the probe:
     *         else one can be the local folder below a share. Null for no answer
     */
    private static function _ask(array $place, array $others): array
    {
        $sessions = [];
        foreach ($others as $key => $other) {
            $session = StoreNodes::session($other['node'], $other['path']);
            if (null !== $session) {
                $sessions[$key] = [$session, $other['path']];
            }
        }
        $ssh = StoreNodes::session($place['node'], $place['path']);
        if (null === $ssh || [] === $sessions) {
            return [];
        }
        $isRefused = false;
        $seen = StoreId::sharedWith($ssh, $place['path'], $sessions, $isRefused);
        foreach ($isRefused ? $sessions : [] as $key => list($session, $path)) {
            $seen[$key] = StoreId::sharedWith($session, $path, [[$ssh, $place['path']]])[0];
        }
        $isLive = self::_isLive($place, $place['id']);
        foreach ($seen as $key => $isShared) {
            if (null !== $isShared && (!$isLive || !self::_isLive($others[$key], $place['id']))) {
                $seen[$key] = null;
            }
        }
        return $seen;
    }

    /**
     * Removes each store that nothing leads to.
     *
     * @return void
     */
    private static function _removeUnused(): void
    {
        foreach (self::_rows('SELECT `istID` FROM `imageStores` WHERE ' . self::UNUSED) as $row) {
            // Another pass can attach a folder to it now.
            self::_write('DELETE FROM `imageStores` WHERE `istID` = ? AND ' . self::UNUSED, $row['istID']);
        }
    }

    /**
     * The rows of a statement.
     *
     * @param string     $sql       the statement
     * @param int|string ...$values its values
     *
     * @return array[]
     */
    private static function _rows(string $sql, ...$values): array
    {
        $statement = self::$DB->link()->prepare($sql);
        $statement->execute($values);
        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Runs a statement that gives no rows.
     *
     * @param string     $sql       the statement
     * @param int|string ...$values its values
     *
     * @return void
     */
    private static function _write(string $sql, ...$values): void
    {
        self::$DB->link()->prepare($sql)->execute($values);
    }

    /** Logs once a day that two folders with one ID are not one folder. */
    private static function _logDifferent(array $place, array $other): void
    {
        self::logFaultOnce(
            sprintf(
                _('The folder %1$s of the storage node %2$s and the folder %3$s of the storage node %4$s have the same image store ID, but they are different folders. One of them is possibly a copy of the other. To make the copy a store of its own, delete .fog-store-id and .fog-store-id.copy in it. Then open its storage node in the web UI, and click "Use as a new image store" for this folder.'),
                $place['path'],
                StoreNodes::name($place['node']),
                $other['path'],
                StoreNodes::name($other['node'])
            ),
            StoreIdPass::DAY
        );
    }

    /** Logs an error that stopped the work on one folder, or all of it. */
    private static function _logError(\Throwable $e): void
    {
        self::logFaultOnce(sprintf(_('FOG cannot record which folders lead to an image store: %s'), $e->getMessage()), StoreIdPass::DAY);
    }
}
