<?php
/**
 * What a capture stored for each disk and partition.
 *
 * PHP version 7.4+
 *
 * @category CaptureFacts
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Base\FOGBase;

/**
 * What a capture stored for each disk and partition (#4025).
 *
 * FOS sends the facts with the end of a capture. The document in
 * images.imageCaptureFacts holds the generation and the image path that it
 * describes. When one of them differs from the row, nothing is known.
 *
 * DISPLAY ONLY. A computer on the network can forge the report of its own
 * task, so no deploy, resize or access decision may read the facts.
 *
 * @category CaptureFacts
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class CaptureFacts extends FOGBase
{
    /**
     * The longest post that is read, in base64 characters.
     *
     * @var int
     */
    const MAX_POST = 65536;
    /**
     * The longest result that is kept, in bytes. The column holds 65535, and
     * the generation and the path go in it too.
     *
     * @var int
     */
    const MAX_STORED = 60000;
    /**
     * The most disks, partitions of one disk, and partitions in all.
     *
     * @var int
     */
    const MAX_DISKS = 64;
    const MAX_DISK_PARTITIONS = 128;
    const MAX_PARTITIONS = 512;
    /**
     * The largest size: the largest whole number that JavaScript holds.
     *
     * @var int
     */
    const MAX_SIZE = 9007199254740991;
    /**
     * The words for the encryption. Any other one is "unknown".
     *
     * @var array
     */
    const ENCRYPTION = ['bitlocker', 'luks', 'none', 'unknown'];
    /**
     * The words for the method: used blocks, raw, LVM with some volumes copied
     * raw, and swap, of which only the UUID is kept.
     *
     * @var array
     */
    const METHODS = ['used', 'raw', 'mixed', 'uuid'];

    /**
     * Checks the text that FOS posted.
     *
     * Bad structure drops the whole document. A word that is not known makes
     * only that value "not known". It never throws and never logs: a bad
     * report must not stop a capture or fill a log.
     *
     * @param string $raw the posted text: base64 of JSON
     *
     * @return array|null ['disks' => [...]], or null when it is dropped
     */
    public static function parse(string $raw): ?array
    {
        if (strlen($raw) > self::MAX_POST) {
            return null;
        }
        $doc = json_decode((string)base64_decode($raw, true), true, 6);
        if (!is_array($doc) || 1 !== ($doc['v'] ?? null)) {
            return null;
        }
        $disks = self::_rows($doc['disks'] ?? null, self::MAX_DISKS);
        if (!$disks) {
            return null;
        }
        $total = 0;
        foreach ($disks as $at => $disk) {
            $partitions = self::_rows($disk['partitions'] ?? null, self::MAX_DISK_PARTITIONS);
            if (null === $partitions) {
                return null;
            }
            $total += count($partitions);
            $disks[$at] = [
                'number' => $disk['number'],
                'size' => $disk['size'],
                'partitions' => array_map([self::class, '_partition'], $partitions)
            ];
        }
        $facts = ['disks' => $disks];
        if ($total > self::MAX_PARTITIONS || strlen((string)json_encode($facts)) > self::MAX_STORED) {
            return null;
        }
        return $facts;
    }
    /**
     * Stores the facts of a capture.
     *
     * Not with query(), which does not throw: the caller must see a failure.
     *
     * @param int    $imageID    the image
     * @param int    $generation the generation that the capture made
     * @param string $path       the path of the image
     * @param array  $facts      what parse() gave
     *
     * @throws \Throwable when the facts cannot be stored
     *
     * @return void
     */
    public static function record(int $imageID, int $generation, string $path, array $facts): void
    {
        self::$DB->link()->prepare(
            'UPDATE `images` SET `imageCaptureFacts` = ?'
            . ' WHERE `imageID` = ? AND `imageGeneration` = ?'
        )->execute([
            json_encode(
                ['generation' => $generation, 'path' => $path, 'disks' => $facts['disks']],
                JSON_THROW_ON_ERROR
            ),
            $imageID,
            $generation
        ]);
    }
    /**
     * The disks of some images: id => disks. An image whose facts are not
     * known, or are those of other files, is not in it.
     *
     * @param array $ids the image ids
     *
     * @return array
     */
    public static function forImages(array $ids): array
    {
        $ids = array_unique(array_map('intval', $ids));
        if (!count($ids)) {
            return [];
        }
        $rows = (array)self::$DB->query(
            'SELECT `imageID`, `imagePath`, `imageGeneration`, `imageCaptureFacts` FROM `images`'
            . ' WHERE `imageCaptureFacts` IS NOT NULL AND `imageID` IN (' . implode(',', $ids) . ')'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $found = [];
        foreach ($rows as $row) {
            $doc = json_decode((string)$row['imageCaptureFacts'], true);
            if (is_array($doc)
                && isset($doc['generation'], $doc['path'], $doc['disks'])
                && (int)$row['imageGeneration'] === $doc['generation']
                && trim((string)$row['imagePath'], '/') === trim((string)$doc['path'], '/')
            ) {
                $found[(int)$row['imageID']] = $doc['disks'];
            }
        }
        return $found;
    }
    /**
     * A list of disks or partitions, when each one has a good number and size.
     *
     * @param mixed $rows the list, as sent
     * @param int   $most the most rows
     *
     * @return array|null null when the list is bad
     */
    private static function _rows($rows, int $most): ?array
    {
        if (!is_array($rows) || array_values($rows) !== $rows || count($rows) > $most) {
            return null;
        }
        $numbers = [];
        foreach ($rows as $row) {
            // A size that is not known is sent as null. One that is not sent
            // is bad structure.
            if (!is_array($row) || !array_key_exists('size', $row)) {
                return null;
            }
            $number = $row['number'] ?? null;
            $size = $row['size'];
            if (!is_int($number) || $number < 1 || $number > 999 || isset($numbers[$number])
                || (null !== $size && (!is_int($size) || $size < 1 || $size > self::MAX_SIZE))
            ) {
                return null;
            }
            $numbers[$number] = true;
        }
        return $rows;
    }
    /**
     * What is kept of one partition.
     *
     * @param array $row the partition, from _rows()
     *
     * @return array
     */
    private static function _partition(array $row): array
    {
        $fs = $row['fs'] ?? null;
        $encryption = $row['encryption'] ?? null;
        $method = $row['method'] ?? null;
        $reason = $row['reason'] ?? null;
        $resize = $row['resize'] ?? null;
        $encrypted = $row['encrypted'] ?? null;
        return [
            'number' => $row['number'],
            'size' => $row['size'],
            'fs' => is_string($fs) && 1 === preg_match('/\A[A-Za-z0-9_]{1,32}\z/', $fs) ? $fs : null,
            'encryption' => in_array($encryption, self::ENCRYPTION, true) ? $encryption : 'unknown',
            'method' => in_array($method, self::METHODS, true) ? $method : null,
            'reason' => is_string($reason)
                ? mb_substr((string)preg_replace('/[\p{Cc}\p{Cf}]/u', ' ', $reason), 0, 300, 'UTF-8')
                : '',
            'resize' => is_bool($resize) ? $resize : null,
            'encrypted' => is_bool($encrypted) ? $encrypted : null
        ];
    }
}
