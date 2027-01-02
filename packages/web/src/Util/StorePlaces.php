<?php
/**
 * The records of the image store IDs (#4177).
 *
 * PHP version 7.4+
 *
 * @category StorePlaces
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Db\DatabaseManager;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Service\NodeWrites;

/**
 * The imageStorePlaces table: which ID FOG read in which folder of which node.
 * A record is the evidence that a store was there, also while its disk is not
 * mounted. Only the main server writes the table. A storage node reads it
 * without the IDs (NodeReadSchema), so it can ask isAttachedTogether() only.
 *
 * @category StorePlaces
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class StorePlaces extends FOGBase
{
    /**
     * Whether the column of the attachments was there. Only a "yes" stays: a
     * service that started before the schema step must see the column without a
     * restart.
     *
     * @var bool
     */
    private static $_hasAttachments = false;

    /**
     * Stores the ID that a folder of a node has now. Another ID than before
     * clears the attachment (StoreAttachments): it was for the old store.
     *
     * @param int    $nodeID the node
     * @param string $folder the FTP path of the folder
     * @param string $id     the ID
     *
     * @return void
     */
    public static function store(int $nodeID, string $folder, string $id): void
    {
        if (NodeWrites::active() || !StoreId::isId($id)) {
            return;
        }
        self::$_hasAttachments = self::$_hasAttachments
            || DatabaseManager::getColumns('imageStorePlaces', 'ispAttachedStoreID') > 0;
        self::$DB->link()->prepare(
            'INSERT INTO `imageStorePlaces` (`ispNodeID`, `ispPath`, `ispPathDigest`, `ispStoreID`, `ispCheckedTime`)'
            . ' VALUES (?, ?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE `ispPath` = VALUES(`ispPath`),'
            // Before ispStoreID: MySQL assigns from left to right, and this one
            // compares with the old ID.
            . (self::$_hasAttachments
                ? ' `ispAttachedStoreID` = IF(`ispStoreID` = VALUES(`ispStoreID`), `ispAttachedStoreID`, NULL),'
                : '')
            . ' `ispStoreID` = VALUES(`ispStoreID`), `ispCheckedTime` = NOW()'
        )->execute([$nodeID, $folder, self::_hash($folder), $id]);
    }

    /**
     * The folders that have an ID, of disabled nodes too.
     *
     * @param string $id the ID
     *
     * @throws \LogicException on a storage node, which cannot read the IDs: an
     *                         empty answer would read as "nobody has it"
     *
     * @return array[] each ['node' => int, 'path' => string]
     */
    public static function places(string $id): array
    {
        if (NodeWrites::active()) {
            throw new \LogicException('Only the main server reads the places of a store');
        }
        $statement = self::$DB->link()->prepare(
            'SELECT `ispNodeID`, `ispPath` FROM `imageStorePlaces` WHERE `ispStoreID` = ? ORDER BY `ispNodeID`, `ispID`'
        );
        $statement->execute([$id]);
        $places = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $places[] = ['node' => (int)$row['ispNodeID'], 'path' => (string)$row['ispPath']];
        }
        return $places;
    }

    /**
     * Removes the record of a folder of a node.
     *
     * @param int    $nodeID the node
     * @param string $folder the FTP path of the folder
     *
     * @return void
     */
    public static function remove(int $nodeID, string $folder): void
    {
        if (NodeWrites::active()) {
            return;
        }
        self::$DB->link()->prepare(
            'DELETE FROM `imageStorePlaces` WHERE `ispNodeID` = ? AND `ispPathDigest` = ?'
        )->execute([$nodeID, self::_hash($folder)]);
    }

    /**
     * Whether two folders are attached to one store (StoreAttachments). It is no
     * proof for now: see StoreProof.
     *
     * @param int    $nodeA   the first node
     * @param string $folderA the FTP path of its folder
     * @param int    $nodeB   the second node
     * @param string $folderB the FTP path of its folder
     *
     * @return bool false when the database gives no answer, such as before the
     *              schema step, or on a storage node that has no view of the
     *              table yet
     */
    public static function isAttachedTogether(int $nodeA, string $folderA, int $nodeB, string $folderB): bool
    {
        return self::_isAttached('=', $nodeA, $folderA, $nodeB, $folderB);
    }

    /**
     * Whether two folders are attached to two different stores. A folder with no
     * attachment is a no: nothing is known about it. The parameters are those of
     * isAttachedTogether().
     *
     * @return bool false when the database gives no answer
     */
    public static function isAttachedApart(int $nodeA, string $folderA, int $nodeB, string $folderB): bool
    {
        return self::_isAttached('<>', $nodeA, $folderA, $nodeB, $folderB);
    }

    /**
     * Whether a folder is attached to a store that no other node is attached to.
     *
     * @return bool false when it is not attached, or the database gives no answer
     */
    public static function isAlone(int $nodeID, string $folder): bool
    {
        try {
            $statement = self::$DB->link()->prepare(
                'SELECT COUNT(DISTINCT `b`.`ispNodeID`) FROM `imageStorePlaces` AS `a` JOIN `imageStorePlaces` AS `b`'
                . ' ON `b`.`ispAttachedStoreID` = `a`.`ispAttachedStoreID` WHERE `a`.`ispNodeID` = ? AND `a`.`ispPathDigest` = ?'
            );
            $statement->execute([$nodeID, self::_hash($folder)]);
            // The folder itself is the one.
            return 1 === (int)$statement->fetchColumn();
        } catch (\PDOException $e) {
            return false;
        }
    }

    /**
     * Whether two nodes have a store in common, in any of their folders.
     *
     * @return bool false when the database gives no answer
     */
    public static function isOnStoreOf(int $nodeA, int $nodeB): bool
    {
        try {
            $statement = self::$DB->link()->prepare(
                'SELECT 1 FROM `imageStorePlaces` AS `a` JOIN `imageStorePlaces` AS `b`'
                . ' ON `b`.`ispAttachedStoreID` = `a`.`ispAttachedStoreID` WHERE `a`.`ispNodeID` = ? AND `b`.`ispNodeID` = ?'
            );
            $statement->execute([$nodeA, $nodeB]);
            return [] !== $statement->fetchAll(\PDO::FETCH_NUM);
        } catch (\PDOException $e) {
            return false;
        }
    }

    /**
     * Whether two nodes have an image in folders that are attached to one
     * store, each in the storage pool that it uses for the image. It is no
     * proof for now: see StoreProof.
     *
     * @return bool false when FOG cannot tell
     */
    public static function isImageShared(int $imageID, int $nodeA, int $nodeB): bool
    {
        try {
            $image = new Image($imageID);
            $folders = [];
            foreach ([$nodeA, $nodeB] as $nodeID) {
                // One machine cannot check a mount of the other.
                $folders[] = StoragePaths::placement($image, new StorageNode($nodeID), false)['ftppath'];
            }
            return self::isAttachedTogether($nodeA, $folders[0], $nodeB, $folders[1]);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Whether the two attachments are there and compare so ('=' or '<>'). */
    private static function _isAttached(string $compare, int $nodeA, string $folderA, int $nodeB, string $folderB): bool
    {
        try {
            $statement = self::$DB->link()->prepare(
                'SELECT 1 FROM `imageStorePlaces` AS `a` JOIN `imageStorePlaces` AS `b`'
                . " ON `b`.`ispAttachedStoreID` $compare `a`.`ispAttachedStoreID`"
                . ' WHERE `a`.`ispNodeID` = ? AND `a`.`ispPathDigest` = ? AND `b`.`ispNodeID` = ? AND `b`.`ispPathDigest` = ?'
            );
            $statement->execute([$nodeA, self::_hash($folderA), $nodeB, self::_hash($folderB)]);
            return [] !== $statement->fetchAll(\PDO::FETCH_NUM);
        } catch (\PDOException $e) {
            return false;
        }
    }

    /**
     * The IDs that FOG read before.
     *
     * @throws \LogicException on a storage node, as places()
     *
     * @return array<int, array<string, string>> node ID => spelled() => ID
     */
    public static function recorded(): array
    {
        if (NodeWrites::active()) {
            throw new \LogicException('Only the main server reads the IDs of the image stores');
        }
        $recorded = [];
        $rows = self::$DB->link()->query('SELECT `ispNodeID`, `ispPath`, `ispStoreID` FROM `imageStorePlaces`');
        foreach ($rows->fetchAll(\PDO::FETCH_NUM) as list($nodeID, $folder, $id)) {
            $recorded[(int)$nodeID][self::spelled((string)$folder)] = (string)$id;
        }
        return $recorded;
    }

    /** One spelling for each folder, with its letter case. */
    public static function spelled(string $folder): string
    {
        return implode('/', StorageNode::pathParts($folder));
    }

    /**
     * One hash for each spelling of a folder, with its letter case.
     */
    private static function _hash(string $folder): string
    {
        return hash('sha256', self::spelled($folder));
    }
}
