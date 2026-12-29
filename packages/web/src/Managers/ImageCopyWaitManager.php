<?php
/**
 * Image copy wait manager class
 *
 * PHP version 7.4+
 *
 * @category ImageCopyWaitManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Items\Image;
use FOG\Service\NodeWrites;

/**
 * Image copy wait manager class
 *
 * Reads and writes the imageCopyWaits rows (gh4190-image-copy-waits, #4190):
 * the images whose newest copy waits, because an extra storage pool of
 * another storage node did not confirm its files. The unique key is
 * (icwImageID, icwNodeID): one row for each image and node.
 *
 * A row can also hold why FOG refuses the copy, when the row of the check
 * must keep the problems it found (#4338). Its reason is then a code of
 * Image::refusalText(). The two sets of codes have no code in common. What
 * the replicator reported last is in the row.
 *
 * The table has no model, so this is not an FOGManagerController.
 *
 * @category ImageCopyWaitManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageCopyWaitManager extends FOGBase
{
    /**
     * Seconds between two reports of the same wait.
     *
     * @var int
     */
    const REPORT_EVERY = 3600;
    /**
     * Seconds a wait lasts before the banner shows it.
     *
     * @var int
     */
    const BANNER_AFTER = 14400;
    /**
     * Seconds after its last report from which a wait is not shown any more.
     *
     * @var int
     */
    const REPORT_ENDS = 86400;

    /**
     * What a reason code says to a person.
     *
     * @param string $code The code.
     *
     * @return string|null The text; null when there is no such code.
     */
    public static function reasonText(string $code): ?string
    {
        switch ($code) {
            case 'pin':
                return _('the target has no TLS pin');
            case 'address':
                return _('this node is not registered by an IP address');
            case 'name':
                return _('the name of a file has a character that cannot be sent');
            case 'key':
                return _('this server has no node key');
            case 'older':
                return _('the target runs an older FOG version');
            case 'refused':
                return _('the target refused the request, or runs an older FOG version');
            case 'unable':
                return _('the target could not answer');
            case 'silent':
                return _('the target did not answer');
            case 'reading':
                return _('the target is still reading its files');
            case 'source':
                return _('a file on this node cannot be read, or changed less than a minute ago');
        }
        return null;
    }
    /**
     * Stores that the newest copy of an image waits for a node, or that FOG
     * refuses the copy (ImageVerificationManager::markRefused()).
     *
     * The time the wait began stays while the row stays. The reason and the
     * time of the last report change at most once an hour. A wait that
     * replaces a refusal, and the reverse, is written at once and begins now.
     * So is another reason of a refusal, but its time stays.
     *
     * @param int      $imageID The image.
     * @param int      $nodeID  The storage node.
     * @param string   $reason  A code of reasonText() or Image::refusalText().
     * @param int|null $now     The time now, Unix seconds; null reads the clock.
     *
     * @throws \InvalidArgumentException for an unknown code
     *
     * @return int|false The rows the write changed; false when it failed.
     *                   0 on a storage node, which hands the write to the
     *                   main server (ADR 0062).
     */
    public function store(int $imageID, int $nodeID, string $reason, ?int $now = null)
    {
        $isRefusal = in_array($reason, Image::refusalCodes(), true);
        if (!$isRefusal && null === self::reasonText($reason)) {
            throw new \InvalidArgumentException('Unknown reason for a copy that waits');
        }
        $now = $now ?? time();
        $row = self::_row($imageID, $nodeID);
        if (null !== $row
            && ($isRefusal ? $reason === $row['icwReason'] : null !== self::reasonText($row['icwReason']))
        ) {
            // A time in the future comes from a clock that was set back.
            $age = $now - self::niceDate($row['icwLastReport'])->getTimestamp();
            if ($age >= 0 && $age < self::REPORT_EVERY) {
                return 0;
            }
        }
        // For a refusal the main server runs markRefused(), which decides
        // again where the reason goes.
        $kind = $isRefusal ? 'refused' : 'waiting';
        $op = ['op' => 'verify', 'kind' => $kind, 'image' => $imageID, 'node' => $nodeID, 'reason' => $reason];
        if (!NodeWrites::route($op, $result)) {
            return NodeWrites::accepted($result) ? 0 : false;
        }
        $time = self::_storageTime($now);
        // The server assigns from left to right, so the time comes before the
        // reason that it reads.
        $st = self::$DB->link()->prepare(
            'INSERT INTO `imageCopyWaits` (`icwImageID`, `icwNodeID`, `icwReason`, `icwSince`, `icwLastReport`)'
            . ' VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE'
            . ' `icwSince` = IF(' . self::refusalSql() . ' = ' . (int)$isRefusal . ', `icwSince`, VALUES(`icwSince`)),'
            . ' `icwReason` = VALUES(`icwReason`), `icwLastReport` = VALUES(`icwLastReport`)'
        );
        return $st->execute([$imageID, $nodeID, $reason, $time, $time]) ? $st->rowCount() : false;
    }
    /**
     * The test of a row that holds a refusal and no wait.
     *
     * @return string SQL, in parentheses
     */
    public static function refusalSql(): string
    {
        // The codes are constants of the source, so they are safe inline.
        return "(`icwReason` IN ('" . implode("', '", Image::refusalCodes()) . "'))";
    }
    /**
     * Does the row of an image and a node hold a refusal?
     *
     * @param int $imageID The image.
     * @param int $nodeID  The storage node.
     *
     * @return bool
     */
    public function hasRefusal(int $imageID, int $nodeID): bool
    {
        $row = self::_row($imageID, $nodeID);
        return null !== $row && in_array($row['icwReason'], Image::refusalCodes(), true);
    }
    /**
     * Removes the wait of an image for a node, or the refusal in its place.
     *
     * @param int $imageID The image.
     * @param int $nodeID  The storage node.
     *
     * @return int|false As store().
     */
    public function clear(int $imageID, int $nodeID)
    {
        // Read first, as ImageVerificationManager::clearRefused() does: the
        // replicator asks this for every image and node of a pass.
        if (null === self::_row($imageID, $nodeID)) {
            return 0;
        }
        $op = ['op' => 'verify', 'kind' => 'unwaiting', 'image' => $imageID, 'node' => $nodeID];
        if (!NodeWrites::route($op, $result)) {
            return NodeWrites::accepted($result) ? 0 : false;
        }
        $st = self::$DB->link()->prepare(
            'DELETE FROM `imageCopyWaits` WHERE `icwImageID` = ? AND `icwNodeID` = ?'
        );
        return $st->execute([$imageID, $nodeID]) ? $st->rowCount() : false;
    }
    /**
     * Removes the refusals of an image whose path changed. Their text names
     * the folder of the image, and nobody has asked about the new one yet.
     *
     * @param int $imageID The image.
     *
     * @return void
     */
    public function dropRefusals(int $imageID): void
    {
        $st = self::$DB->link()->prepare('DELETE FROM `imageCopyWaits` WHERE `icwImageID` = ? AND ' . self::refusalSql());
        $st->execute([$imageID]);
    }
    /**
     * The waits and refusals of an image that the replicator still reports.
     *
     * A refusal shows only beside the problems that it belongs to. So a check
     * that passes and a new capture hide it at once, before the next pass.
     *
     * @param int      $imageID The image.
     * @param int|null $now     The time now, Unix seconds; null reads the clock.
     *
     * @return array node ID => ['since' => string, 'reason' => code,
     *               'refusal' => the text of a refusal, null for a wait]
     */
    public function forImage(int $imageID, ?int $now = null): array
    {
        $rows = self::_select(
            'SELECT `icwNodeID`, `icwSince`, `icwReason`, `imagePath` FROM `imageCopyWaits`'
            . ' JOIN `images` ON `imageID` = `icwImageID`'
            . ' LEFT JOIN `imageVerifications` ON `ivImageID` = `icwImageID` AND `ivNodeID` = `icwNodeID`'
            . ' WHERE `icwImageID` = ? AND `icwLastReport` > ?'
            . ' AND (NOT ' . self::refusalSql() . ' OR ' . ImageVerificationManager::problemsSql('`imageGeneration`') . ')',
            [$imageID, self::reportedAfter($now)]
        );
        $waits = [];
        foreach ($rows as $row) {
            $waits[(int)$row['icwNodeID']] = [
                'since' => (string)$row['icwSince'],
                'reason' => (string)$row['icwReason'],
                'refusal' => Image::refusalText((string)$row['icwReason'], (string)$row['imagePath'])
            ];
        }
        return $waits;
    }
    /**
     * The time that the last report of a row must be after, to be shown.
     *
     * @param int|null $now The time now, Unix seconds; null reads the clock.
     *
     * @return string
     */
    public static function reportedAfter(?int $now = null): string
    {
        return self::_storageTime(($now ?? time()) - self::REPORT_ENDS);
    }
    /**
     * The waits that are due for the banner and that the signed-in user may
     * see, the longest first.
     *
     * The scope is in the query, so a name that the user may not see is
     * never read. A refusal is no wait of a storage pool: the image page and
     * the overview show it.
     *
     * @param int $now The time now, Unix seconds.
     *
     * @return array|null image, node, reason, imageName and nodeName of each;
     *                    [] when no wait is due; null when waits are due but
     *                    the user may see none of them
     */
    public function due(int $now): ?array
    {
        $due = '`icwSince` <= ? AND `icwLastReport` > ? AND NOT ' . self::refusalSql();
        $times = [
            self::_storageTime($now - self::BANNER_AFTER),
            self::reportedAfter($now)
        ];
        if ([] === self::_select('SELECT 1 FROM `imageCopyWaits` WHERE ' . $due . ' LIMIT 1', $times)) {
            return [];
        }
        $where = [$due];
        $objects = [
            'image' => '`images`.`imageID`',
            'storagegroup' => '`nfsGroupMembers`.`ngmGroupID`',
            'storagenode' => '`nfsGroupMembers`.`ngmID`'
        ];
        foreach ($objects as $node => $id) {
            $scope = Authorization::scopedObjectWhere($node, $id);
            if (null !== $scope) {
                $where[] = '(' . $scope . ')';
            }
        }
        $rows = self::_select(
            'SELECT `icwImageID` AS `image`, `icwNodeID` AS `node`, `icwReason` AS `reason`,'
            . ' `images`.`imageName` AS `imageName`, `nfsGroupMembers`.`ngmMemberName` AS `nodeName`'
            . ' FROM `imageCopyWaits`'
            . ' JOIN `images` ON `images`.`imageID` = `icwImageID`'
            . ' JOIN `nfsGroupMembers` ON `nfsGroupMembers`.`ngmID` = `icwNodeID`'
            . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY `icwSince` ASC, `icwID` ASC',
            $times
        );
        return [] === $rows ? null : $rows;
    }
    /**
     * The row of an image and a node.
     *
     * A read that fails counts as no row: then a wait is reported again, and
     * a removal waits for the next pass.
     *
     * @param int $imageID The image.
     * @param int $nodeID  The storage node.
     *
     * @return array|null
     */
    private static function _row(int $imageID, int $nodeID): ?array
    {
        try {
            $rows = self::_select(
                'SELECT `icwLastReport`, `icwReason` FROM `imageCopyWaits` WHERE `icwImageID` = ? AND `icwNodeID` = ?',
                [$imageID, $nodeID]
            );
        } catch (\Throwable $e) {
            // The replicator asks for every image and node of a pass.
            self::logFaultOnce('The waits of image copies did not read: ' . $e->getMessage());
            return null;
        }
        return $rows[0] ?? null;
    }
    /**
     * Runs a SELECT. The link has no buffer, so every row is read here.
     *
     * @param string $sql    The query.
     * @param array  $params Its values.
     *
     * @return array
     */
    private static function _select(string $sql, array $params): array
    {
        $st = self::$DB->link()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(\PDO::FETCH_ASSOC);
    }
    /**
     * A time as the database keeps it (storageNow()).
     *
     * @param int $time Unix seconds.
     *
     * @return string
     */
    private static function _storageTime(int $time): string
    {
        return self::niceDate('@' . $time)->setTimezone(self::storageTimeZone())->format('Y-m-d H:i:s');
    }
}
