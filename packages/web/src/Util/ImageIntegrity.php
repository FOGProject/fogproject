<?php
/**
 * What the image integrity check found, per image and storage node.
 *
 * PHP version 7.4+
 *
 * @category ImageIntegrity
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Managers\ImageVerificationManager;
use FOG\Router\Route;
use FOG\Service\ImageVerify;

/**
 * The read side and the request side of image integrity verification (#2429).
 *
 * The FOGImageVerify service writes one `imageVerifications` row for each
 * image and storage node. This class lists those rows for the Integrity tab,
 * the Images Overview and the REST route, and it asks the service for a new
 * run. It never hashes a file.
 *
 * "Stale" is not stored. A row in the state verified or failed is stale when
 * its generation differs from `images.imageGeneration`: the image was
 * captured again after that check. A node with no row is Not Verified.
 *
 * @category ImageIntegrity
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageIntegrity extends FOGBase
{
    /**
     * The most failures one row returns. A broken image can list every file,
     * and the page needs a sample, not the whole list.
     *
     * @var int
     */
    const MAX_FAILURES = 200;
    /**
     * What ImageVerify finds wrong with one file.
     */
    const PROBLEMS = ['missing', 'size', 'checksum', 'extra'];
    /**
     * The state of a node that has no row, and of a row the service has not
     * judged yet.
     *
     * @var string
     */
    const NOT_VERIFIED = 'notverified';
    /**
     * A verify was requested and the service has not answered yet.
     *
     * @var string
     */
    const PENDING = 'pending';
    /**
     * Every file of the node matches the manifest of the current generation.
     *
     * @var string
     */
    const VERIFIED = 'verified';
    /**
     * The node holds a file that differs from the manifest, lacks one, or
     * holds one the manifest does not list.
     *
     * @var string
     */
    const FAILED = 'failed';
    /**
     * The service could not judge: the folder is unreadable or outside the
     * storage path, or a file could not be hashed.
     *
     * @var string
     */
    const UNAVAILABLE = 'unavailable';
    /**
     * The derived state of a verified or failed row from an older generation.
     *
     * @var string
     */
    const STALE = 'stale';
    /**
     * The derived state of a copy that would be Verified, when the validity
     * period is on and the files were last read before the cutoff, or the
     * read time is unknown. Not stored, like Stale.
     *
     * @var string
     */
    const EXPIRED = 'expired';
    /**
     * A pull is moving the checked files of a new generation into the image
     * folder on this node (ADR 0055). The REST API shows it as Not Verified,
     * so its enum stays the seven states of API_STATES.
     *
     * @var string
     */
    const PULLING = 'pulling';
    /**
     * ivRequested: an administrator asked for a verify. Every file is hashed
     * again, and the row shows Pending.
     *
     * @var int
     */
    const REQUESTED = 1;
    /**
     * ivRequested: a capture landed on the node, or the replicator recopies a
     * file of the image there. The pass hashes only what changed. The flag
     * itself does not change the state; the replicator's mark also sets
     * Pending (ImageVerificationManager::markRepairing()).
     *
     * @var int
     */
    const DUE = 2;
    /**
     * ivRequested: the schedule (IMAGEVERIFYSCHEDULE) came due. Every file is
     * hashed again, as for REQUESTED, but ivState is not touched: the row
     * keeps its state, so Require Verified still allows a deploy during the
     * check. An administrator's REQUESTED is served first and is never
     * lowered to this.
     *
     * @var int
     */
    const SCHEDULED = 3;
    /**
     * Every state a row can show, with the Bootstrap color of its badge.
     *
     * @var array
     */
    const STATES = [
        self::NOT_VERIFIED => 'secondary',
        self::PENDING => 'info',
        self::VERIFIED => 'success',
        self::FAILED => 'danger',
        self::UNAVAILABLE => 'warning',
        self::STALE => 'warning',
        self::EXPIRED => 'warning',
        self::PULLING => 'info'
    ];
    /**
     * The states the REST API names: STATES without PULLING. The OpenAPI enum
     * is these, and apiRows() maps a Pulling row to Not Verified.
     *
     * @var array
     */
    const API_STATES = [
        self::NOT_VERIFIED => 'secondary',
        self::PENDING => 'info',
        self::VERIFIED => 'success',
        self::FAILED => 'danger',
        self::UNAVAILABLE => 'warning',
        self::STALE => 'warning',
        self::EXPIRED => 'warning'
    ];
    /**
     * The FROM of every copy an image has: each storage node of each storage
     * group of the image, with its verification row, if any.
     *
     * @var string
     */
    const COPIES = 'FROM `imageGroupAssoc` '
        . 'JOIN `images` ON `images`.`imageID` = '
        . '`imageGroupAssoc`.`igaImageID` '
        . 'JOIN `nfsGroups` ON `nfsGroups`.`ngID` = '
        . '`imageGroupAssoc`.`igaStorageGroupID` '
        . 'JOIN `nfsGroupMembers` ON '
        . '`nfsGroupMembers`.`ngmGroupID` = `nfsGroups`.`ngID` '
        . 'LEFT OUTER JOIN `imageVerifications` ON '
        . '`imageVerifications`.`ivImageID` = `images`.`imageID` '
        . 'AND `imageVerifications`.`ivNodeID` = '
        . '`nfsGroupMembers`.`ngmID` ';
    /**
     * The name a state shows, translated.
     *
     * @param string $state One of the keys of STATES.
     *
     * @return string
     */
    public static function label($state)
    {
        switch ($state) {
            case self::PENDING:
                return _('Pending');
            case self::VERIFIED:
                return _('Verified');
            case self::FAILED:
                return _('Failed');
            case self::UNAVAILABLE:
                return _('Unavailable');
            case self::STALE:
                return _('Stale');
            case self::EXPIRED:
                return _('Expired');
            case self::PULLING:
                return _('Pulling');
        }
        return _('Not Verified');
    }
    /**
     * The rows of rows() for the REST API: a Pulling row shows as Not
     * Verified, so the API's state enum does not change.
     *
     * @param array $rows The rows of rows().
     *
     * @return array
     */
    public static function apiRows(array $rows)
    {
        foreach ($rows as &$row) {
            if (self::PULLING === ($row['state'] ?? null)) {
                $row['state'] = self::NOT_VERIFIED;
                $row['label'] = self::label(self::NOT_VERIFIED);
            }
        }
        unset($row);
        return $rows;
    }
    /**
     * Checks the IMAGEVERIFYSCHEDULE value and returns it in one form.
     *
     * One check for the two readers: the settings page refuses a bad value on
     * save, and the service refuses the same value before it marks a copy.
     * An empty value is valid and means the schedule is off.
     *
     * @param string $value The cron text: five fields, or empty.
     *
     * @throws \Exception naming what is wrong
     *
     * @return string The value with single spaces between the fields; '' if off.
     */
    public static function normalizeSchedule($value)
    {
        $value = trim((string)preg_replace('/\s+/', ' ', trim((string)$value)));
        if ('' === $value) {
            return '';
        }
        $fields = explode(' ', $value);
        if (count($fields) !== 5) {
            throw new \Exception(
                _('The schedule needs five fields: minute, hour, day of month, month and day of week')
            );
        }
        // Only digits, *, /, - and commas. validate() checks the ranges.
        foreach ($fields as $field) {
            FOGCron::_sanitizeCronField($field);
        }
        FOGCron::validate(...$fields);
        return $value;
    }
    /**
     * The datetime before which a read is too old, from the validity period.
     *
     * Computed in PHP from the storage-zone clock, the one ivReadAt is
     * written with. The database NOW() may be in another zone than the
     * writer, so it is never used here.
     *
     * @return string|null Y-m-d H:i:s; null when IMAGEVERIFYVALIDDAYS is 0
     *                     (the period is off).
     */
    public static function validCutoff()
    {
        $days = (int)self::getSetting('IMAGEVERIFYVALIDDAYS');
        if ($days < 1) {
            return null;
        }
        return self::niceDate('now')
            ->modify('-' . $days . ' days')
            ->format('Y-m-d H:i:s');
    }
    /**
     * The state to show for one node.
     *
     * @param string|null $state        ivState, null when the node has no row.
     * @param int         $generation   ivGeneration of the row.
     * @param int         $imageGeneration The image's current generation.
     * @param string|null $readAt       ivReadAt, the storage-zone datetime the
     *                                  oldest file was read; null if unknown.
     * @param string|null $cutoff       The storage-zone datetime before which
     *                                  a read is too old; null when the
     *                                  validity period is off.
     *
     * @return string One of the keys of STATES.
     */
    public static function derive(
        $state,
        $generation,
        $imageGeneration,
        $readAt = null,
        $cutoff = null
    ) {
        if (null === $state || !isset(self::STATES[(string)$state])) {
            return self::NOT_VERIFIED;
        }
        $state = (string)$state;
        if (
            in_array($state, [self::VERIFIED, self::FAILED], true)
            && (int)$generation !== (int)$imageGeneration
        ) {
            return self::STALE;
        }
        // The validity period. A Verified copy whose files were last read
        // before the cutoff, or at a time nobody recorded, is Expired. The
        // datetimes are Y-m-d H:i:s, so a string compare orders them. A
        // Failed copy stays Failed.
        if (self::VERIFIED === $state
            && null !== $cutoff
            && (null === $readAt || '' === (string)$readAt
                || (string)$readAt < (string)$cutoff)
        ) {
            return self::EXPIRED;
        }
        return $state;
    }
    /**
     * The state to show for one verification row, or for none.
     *
     * The one place a row's columns meet derive(): the Integrity tab, the
     * storage node image list and the storage group summary each read the
     * same three aliases (`state`, `gen`, `readat`) and the image's current
     * generation, so they cannot drift apart. Compute $cutoff once for the
     * whole list (validCutoff()), not for each row.
     *
     * @param array|null  $row             ['state', 'gen', 'readat'], or null
     *                                     when the node has no row.
     * @param int         $imageGeneration The image's current generation.
     * @param string|null $cutoff          validCutoff().
     *
     * @return string One of the keys of STATES.
     */
    public static function deriveRow($row, $imageGeneration, $cutoff)
    {
        if (!is_array($row)) {
            return self::NOT_VERIFIED;
        }
        return self::derive(
            $row['state'] ?? null,
            (int)($row['gen'] ?? 0),
            (int)$imageGeneration,
            $row['readat'] ?? null,
            $cutoff
        );
    }
    /**
     * One row for each storage node of each storage group of the image.
     *
     * Named columns only: `nfsGroupMembers` carries the node's credentials
     * in the same row.
     *
     * @param int $imageID The image.
     *
     * @return array List of the row shape documented on the REST route.
     */
    public static function rows($imageID)
    {
        $rows = self::_select(
            '`imageGroupAssoc`.`igaImageID` = :image',
            [':image' => (int)$imageID],
            '`imageGroupAssoc`.`igaPrimary` DESC, '
        ) ?? [];
        $out = [];
        // Once for the whole list: one setting read, one clock read.
        $cutoff = self::validCutoff();
        foreach ($rows as $row) {
            $out[] = self::_shape($row, $cutoff);
        }
        return $out;
    }
    /**
     * One row for each storage node of each image the user may see, for the
     * Image Integrity report (#2429).
     *
     * The row shape of rows(), plus imageID, image (its name) and
     * repairAttempts. Ordered by image name, then as rows() orders one
     * image.
     *
     * Bounded as the image list is (Authorization::scopedObjectWhere(),
     * which for images is a plugin's boundary only). The boundary is
     * computed here, so no caller hands this method SQL.
     *
     * @param int $limit The most rows to return.
     *
     * @return array ['rows' => list, 'truncated' => bool]
     */
    public static function reportRows($limit)
    {
        // A fragment built on the server, or null when no site boundary
        // applies. A deny-all is '1=0', never '' (SiteScope).
        $scopeWhere = Authorization::scopedObjectWhere(
            'image',
            '`images`.`imageID`'
        );
        // One more than the cap is read, so a cut list says so.
        $rows = self::_select(
            null === $scopeWhere ? '1=1' : (string)$scopeWhere,
            [],
            '`images`.`imageName` ASC, `images`.`imageID` ASC, '
            . '`imageGroupAssoc`.`igaPrimary` DESC, ',
            (int)$limit + 1
        ) ?? [];
        $out = [];
        $cutoff = self::validCutoff();
        foreach (array_slice($rows, 0, (int)$limit) as $row) {
            $out[] = self::_shape($row, $cutoff) + [
                'imageID' => (int)$row['iid'],
                'image' => (string)$row['iname'],
                'repairAttempts' => null !== $row['ivid']
                    ? (int)$row['attempts']
                    : 0
            ];
        }
        return [
            'rows' => $out,
            'truncated' => count($rows) > (int)$limit
        ];
    }

    /**
     * Read a bounded verification overview within all three object scopes.
     * File-level failures stay on the existing Image Integrity page.
     *
     * @param int $limit Maximum rows to return.
     *
     * @return array|null Rows and a truncation flag, or null on query failure.
     */
    public static function overviewRows(int $limit): ?array
    {
        $objects = [
            ['image', '`images`.`imageID`'],
            ['storagegroup', '`nfsGroups`.`ngID`'],
            ['storagenode', '`nfsGroupMembers`.`ngmID`'],
        ];
        $scope = BackgroundOperationOverview::scope($objects, self::COPIES);
        if (null === $scope) {
            return null;
        }
        $where = $scope ? implode(' AND ', $scope) : '1=1';
        $cutoff = self::validCutoff();
        $enabled = (int)self::getSetting('IMAGEVERIFYGLOBALENABLED') > 0;
        $eligible = "`images`.`imageEnabled` = 1 AND `nfsGroupMembers`.`ngmIsEnabled` = 1 "
            . "AND `nfsGroupMembers`.`ngmIsExternal` = 0";
        $dueSeconds = (int)self::getSetting(ImageVerify::$sleeptime) ?: ImageVerify::$sleepdefault;
        $pending = $enabled ? "($eligible) AND " . ImageVerificationManager::openFlagSql($dueSeconds) : '1=0';
        $params = [':verified' => self::VERIFIED, ':failed' => self::FAILED, ':refused' => ImageVerificationManager::REFUSED];
        $valid = '';
        if (null !== $cutoff) {
            $params[':cutoff'] = $cutoff;
            $valid = ' AND `ivReadAt` >= :cutoff';
        }
        $counts = BackgroundOperationOverview::counts(
            self::COPIES . 'WHERE ' . $where,
            "CONCAT(`images`.`imageID`, ':', `nfsGroupMembers`.`ngmID`)",
            "CASE WHEN $pending THEN 'queued' "
                . 'WHEN `ivGeneration` <> `images`.`imageGeneration` THEN NULL '
                . "WHEN CAST(`ivState` AS BINARY) = :verified$valid THEN 'completed' "
                . "WHEN CAST(`ivState` AS BINARY) = :failed AND NOT (`ivFailures` <=> :refused) THEN 'failed' END",
            ['queued', 'completed', 'failed'],
            $params
        );
        if (null === $counts) {
            return null;
        }
        $next = null;
        $schedule = $enabled ? (string)self::getSetting('IMAGEVERIFYSCHEDULE') : '';
        if ('' !== trim($schedule)) {
            // A scheduled check can create the first verification row.
            $target = self::$DB->query(
                'SELECT 1 AS eligible ' . self::COPIES . "WHERE ($where) AND $eligible LIMIT 1"
            )->fetch()->get('eligible');
            if (self::$DB->error) {
                return null;
            }
            if ($target) {
                $next = self::nextPlannedCheck($schedule);
            }
        }
        $rows = self::_select(
            $where,
            [],
            '`images`.`imageName` ASC, `images`.`imageID` ASC, ',
            $limit + 1,
            false
        );
        if (null === $rows) {
            return null;
        }
        $out = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $hasRecord = null !== $row['ivid'];
            $out[] = [
                'destination' => (string)$row['nname'],
                'group' => (string)$row['gname'],
                'image' => (string)$row['iname'],
                'sourceGeneration' => $hasRecord ? (int)$row['gen'] : null,
                'targetGeneration' => (int)$row['imggen'],
                'status' => self::deriveRow($hasRecord ? $row : null, (int)$row['imggen'], $cutoff),
                // Only an admin's request (REQUESTED) is a request. DUE and
                // SCHEDULED rows are automatic, as in _shape().
                'requested' => $hasRecord ? self::REQUESTED === (int)$row['requested'] : null,
                'enabled' => 1 === (int)$row['enabled'],
                'lastAttempt' => $hasRecord ? self::_time($row['attempt']) : null,
                'lastAttempt__display' => $hasRecord ? self::timeDisplay($row['attempt']) : null,
                'lastSuccess' => $hasRecord ? self::_time($row['success']) : null,
                'lastSuccess__display' => $hasRecord ? self::timeDisplay($row['success']) : null,
            ];
        }
        return [
            'rows' => $out,
            'truncated' => count($rows) > $limit,
            'counts' => $counts,
            'nextPlannedCheck' => $next,
        ];
    }

    /**
     * The next cron tick, expressed in the viewer's time zone.
     * The daemon still decides whether it can do the work.
     */
    private static function nextPlannedCheck(string $value): ?string
    {
        try {
            $cron = self::normalizeSchedule($value);
            if ('' === $cron) {
                return null;
            }
            $next = FOGCron::parse($cron, false, time());
        } catch (\Exception $e) {
            return null;
        }
        return self::formatTime(new \DateTime('@' . $next), self::displayFormat());
    }

    /**
     * How many images have a copy that derive() calls Failed or Unavailable,
     * on an enabled storage node, counted in SQL (#4370).
     *
     * A failed copy of an older generation is Stale, so it does not count.
     *
     * @param string $and The Route::visibleSql('image') fragment, or ''.
     *
     * @return int|null null when the query failed
     */
    public static function damagedCount(string $and): ?int
    {
        $total = self::$DB->query(
            'SELECT COUNT(DISTINCT `images`.`imageID`) AS `total` '
            . self::COPIES
            . "WHERE `nfsGroupMembers`.`ngmIsEnabled` = '1' "
            . 'AND (`imageVerifications`.`ivState` = :unavailable '
            . 'OR (`imageVerifications`.`ivState` = :failed '
            . 'AND `imageVerifications`.`ivGeneration` = `images`.`imageGeneration`))'
            . $and,
            [],
            [':unavailable' => self::UNAVAILABLE, ':failed' => self::FAILED]
        )->fetch()->get('total');

        return self::$DB->error ? null : (int)$total;
    }
    /**
     * The verification of each storage node of each matching image.
     *
     * Named columns only: `nfsGroupMembers` carries the node's credentials
     * in the same row.
     *
     * @param string   $where  The SQL condition. A caller's values go in
     *                         $params, never into this text.
     * @param array    $params The bound values of $where.
     * @param string   $order  The leading ORDER BY terms, each followed by
     *                         a comma.
     * @param int|null $limit   The most rows; null for all.
     * @param bool     $details Include file-level failure details.
     *
     * @return array|null The raw rows, or null on query failure.
     */
    private static function _select($where, array $params, $order, $limit = null, $details = true)
    {
        $rows = self::$DB->query(
            'SELECT `nfsGroups`.`ngID` AS `gid`, `nfsGroups`.`ngName` AS `gname`, '
            . '`imageGroupAssoc`.`igaPrimary` AS `isprimary`, '
            . '`nfsGroupMembers`.`ngmID` AS `nid`, '
            . '`nfsGroupMembers`.`ngmMemberName` AS `nname`, '
            . '`nfsGroupMembers`.`ngmIsMasterNode` AS `master`, '
            . '`nfsGroupMembers`.`ngmIsEnabled` AS `enabled`, '
            . '`images`.`imageGeneration` AS `imggen`, '
            . '`images`.`imageID` AS `iid`, '
            . '`images`.`imageName` AS `iname`, '
            . '`imageVerifications`.`ivID` AS `ivid`, '
            . '`imageVerifications`.`ivRepairAttempts` AS `attempts`, '
            . '`imageVerifications`.`ivState` AS `state`, '
            . '`imageVerifications`.`ivGeneration` AS `gen`, '
            . '`imageVerifications`.`ivRequested` AS `requested`, '
            . '`imageVerifications`.`ivLastAttempt` AS `attempt`, '
            . '`imageVerifications`.`ivLastSuccess` AS `success`, '
            . '`imageVerifications`.`ivLastSuccessGeneration` AS `successgen`, '
            . '`imageVerifications`.`ivReadAt` AS `readat`, '
            . '`imageVerifications`.`ivDuration` AS `duration` '
            . ($details
                ? ', `imageVerifications`.`ivFailures` AS `failures`, '
                    . '`imageVerifications`.`ivMessage` AS `message` '
                : '')
            . self::COPIES
            . 'WHERE ' . $where . ' '
            . 'ORDER BY ' . $order
            . '`nfsGroups`.`ngName` ASC, `nfsGroupMembers`.`ngmIsMasterNode` DESC, '
            . '`nfsGroupMembers`.`ngmMemberName` ASC'
            . (null === $limit ? '' : ' LIMIT ' . (int)$limit),
            [],
            $params
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (self::$DB->error) {
            return null;
        }
        // PDODB answers no rows with false.
        return is_array($rows) ? $rows : [];
    }
    /**
     * One raw row of _select() in the row shape of rows().
     *
     * @param array       $row    A raw row.
     * @param string|null $cutoff validCutoff(), read once for the list.
     *
     * @return array
     */
    private static function _shape(array $row, $cutoff)
    {
        $hasRow = null !== $row['ivid'];
        $state = self::deriveRow(
            $hasRow ? $row : null,
            (int)$row['imggen'],
            $cutoff
        );
        $failures = [];
        $failureCount = 0;
        // Under another state than Failed the list is of an earlier check: it
        // is kept for ImageVerificationManager::sourceFailed().
        if ($hasRow && self::FAILED === (string)$row['state']) {
            list($failureCount, $failures) = self::decodeFailures(
                (string)$row['failures']
            );
        }
        $shaped = [
            'nodeID' => (int)$row['nid'],
            'node' => (string)$row['nname'],
            'groupID' => (int)$row['gid'],
            'group' => (string)$row['gname'],
            'primary' => 1 === (int)$row['isprimary'],
            'master' => '1' === (string)$row['master'],
            'enabled' => '1' === (string)$row['enabled'],
            'state' => $state,
            'label' => self::label($state),
            'requested' => $hasRow && self::REQUESTED === (int)$row['requested'],
            'generation' => $hasRow ? (int)$row['gen'] : 0,
            'imageGeneration' => (int)$row['imggen'],
            'lastAttempt' => $hasRow ? self::_time($row['attempt']) : '',
            'lastSuccess' => $hasRow ? self::_time($row['success']) : '',
            'lastSuccessGeneration' => $hasRow
                ? (int)$row['successgen']
                : 0,
            // null, not '', when unknown: the OpenAPI type is nullable.
            'readAt' => $hasRow && '' !== self::_time($row['readat'])
                ? self::_time($row['readat'])
                : null,
            'duration' => $hasRow ? (int)$row['duration'] : 0,
            'failureCount' => $failureCount,
            'failures' => $failures,
            'message' => $hasRow && self::PENDING !== $state ? (string)$row['message'] : ''
        ];
        // The viewer's date and time format (#3154), for the page and the
        // report. The values above stay 'Y-m-d H:i:s'; REST carries only
        // those, as the OpenAPI document says.
        if (!\FOG\Router\Route::$apiRequest) {
            $shaped['lastAttempt__display'] = $hasRow
                ? self::timeDisplay($row['attempt'])
                : '';
            $shaped['lastSuccess__display'] = $hasRow
                ? self::timeDisplay($row['success'])
                : '';
            $shaped['readAt__display'] = $hasRow
                ? self::timeDisplay($row['readat'])
                : '';
        }
        return $shaped;
    }
    /**
     * The text stored in ivFailures: the true count, and the first
     * MAX_FAILURES problems. The one place the list is capped.
     *
     * @param array $failures Each ['path' => string, 'problem' => string].
     *
     * @return string|null JSON {"count": N, "items": [...]}; null for none
     */
    public static function encodeFailures(array $failures)
    {
        if (count($failures) < 1) {
            return null;
        }
        return (string)json_encode(
            [
                'count' => count($failures),
                'items' => array_slice(array_values($failures), 0, self::MAX_FAILURES)
            ],
            // One file name that is not UTF-8 must not empty the list (#3469).
            JSON_INVALID_UTF8_SUBSTITUTE
        );
    }
    /**
     * Reads what encodeFailures() stored.
     *
     * @param string $json The ivFailures column.
     *
     * @return array [the true count, the stored items]
     */
    public static function decodeFailures($json)
    {
        $decoded = '' === (string)$json ? null : json_decode((string)$json, true);
        if (!is_array($decoded) || !isset($decoded['items'])
            || !is_array($decoded['items'])
        ) {
            return [0, []];
        }
        $items = [];
        foreach ($decoded['items'] as $f) {
            $items[] = [
                'path' => (string)($f['path'] ?? ''),
                'problem' => (string)($f['problem'] ?? '')
            ];
        }
        return [max((int)($decoded['count'] ?? 0), count($items)), $items];
    }
    /**
     * A stored time as the viewer reads it, or '' when there is none.
     *
     * @param mixed $value A DATETIME column value.
     *
     * @return string
     */
    public static function _time($value)
    {
        // validDate() owns what an empty date means (NULL, '' or a zero date).
        if (null === $value || !self::validDate((string)$value)) {
            return '';
        }
        return self::formatTime($value, 'Y-m-d H:i:s');
    }
    /**
     * _time() in the viewer's date and time format, for the page and the
     * report. REST never carries it (see rows()).
     *
     * @param mixed $value A DATETIME column value.
     *
     * @return string
     */
    public static function timeDisplay($value)
    {
        if (null === $value || !self::validDate((string)$value)) {
            return '';
        }
        return self::formatTime($value, self::displayFormat('datetime'));
    }
    /**
     * Does an image have a capture queued or running?
     *
     * The one answer for both FOGImageVerify (it does not hash a folder that
     * a capture is writing) and the replicator under IMAGEVERIFYREPAIR (it
     * does not copy a folder that a capture is writing), so the two cannot
     * disagree (#2429).
     *
     * @param int $imageID The image.
     *
     * @return bool
     */
    public static function isBeingCaptured($imageID)
    {
        $states = self::fastmerge(
            TaskState::getQueuedStates(),
            [TaskState::getProgressState()]
        );
        return count(
            (array)Route::getIds(
                'task',
                [
                    'imageID' => $imageID,
                    'typeID' => TaskType::captureIDs(),
                    'stateID' => $states
                ]
            )
        ) > 0;
    }
    /**
     * Is a deploy of an image in progress with one node as its storage node?
     *
     * The replicator under IMAGEVERIFYREPAIR does not delete or copy a file
     * on a node a client is imaging from (#2429). A task that is checked in
     * or in progress counts: a checked-in client reads the image within
     * seconds. A queued task has not read a file yet, and a node that is not
     * verified by then is refused by the deploy policy.
     *
     * @param int $imageID The image.
     * @param int $nodeID  The storage node a task names.
     *
     * @return bool
     */
    public static function isBeingDeployedTo($imageID, $nodeID)
    {
        return count(
            (array)Route::getIds(
                'task',
                [
                    'imageID' => $imageID,
                    'storagenodeID' => $nodeID,
                    'typeID' => TaskType::deployIDs(),
                    'stateID' => [
                        TaskState::getCheckedInState(),
                        TaskState::getProgressState()
                    ]
                ]
            )
        ) > 0;
    }
    /**
     * The audit row of a verify request (#2429, ADR 0021), for
     * Audit::record(). The web page and the API route both write it, next to
     * request(), so the two cannot differ. It has no createdBy: the actor is
     * the signed-in user, which record() fills in.
     *
     * @param int    $imageID The image.
     * @param string $name    The image's name, for the label.
     *
     * @return array
     */
    public static function requestAuditRow($imageID, $name)
    {
        return [
            'type' => Audit::IMAGE_VERIFY_REQUESTED,
            'subjectType' => 'image',
            'subjectID' => (int)$imageID,
            'subjectLabel' => (string)$name,
            'permission' => 'image.edit',
            'outcome' => Audit::ALLOWED,
            'renderable' => 1
        ];
    }
    /**
     * Ask the service to verify the image on every enabled node of every
     * storage group of the image.
     *
     * Creates the row a node does not have. The service reads ivRequested,
     * forces a new hash of every file and clears the flag. A disabled node
     * gets no row: no service runs for it, so the row would stay Pending.
     *
     * @param int $imageID The image.
     *
     * @return void
     */
    public static function request($imageID)
    {
        self::$DB->query(
            'INSERT INTO `imageVerifications` '
            . '(`ivImageID`, `ivNodeID`, `ivState`, `ivRequested`, '
            . '`ivRequestedAt`) '
            . 'SELECT :image, `nfsGroupMembers`.`ngmID`, :pending, '
            . self::REQUESTED . ', NOW() '
            . 'FROM `nfsGroupMembers` '
            . 'JOIN `imageGroupAssoc` ON `imageGroupAssoc`.`igaStorageGroupID` '
            . '= `nfsGroupMembers`.`ngmGroupID` '
            . 'WHERE `imageGroupAssoc`.`igaImageID` = :imagematch '
            . 'AND `nfsGroupMembers`.`ngmIsEnabled` = 1 '
            . 'GROUP BY `nfsGroupMembers`.`ngmID` '
            // The message belongs to the last result: a Pending row that
            // kept it showed an old note. The failure list stays, because a
            // copy that failed is no source for the replicator until a check
            // passes (ImageVerificationManager::sourceFailed()). _shape()
            // shows it under Failed only. lastAttempt and duration stay:
            // they are facts about the last run, which Last Attempt still
            // names.
            . 'ON DUPLICATE KEY UPDATE `ivState` = :pendingagain, '
            . '`ivRequested` = ' . self::REQUESTED
            . ', `ivRequestedAt` = NOW(), `ivMessage` = \'\'',
            [],
            [
                ':image' => (int)$imageID,
                ':imagematch' => (int)$imageID,
                ':pending' => self::PENDING,
                ':pendingagain' => self::PENDING
            ]
        );
    }
}
