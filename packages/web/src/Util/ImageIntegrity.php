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

use FOG\Base\FOGBase;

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
     * ivRequested: an administrator asked for a verify. Every file is hashed
     * again, and the row shows Pending.
     *
     * @var int
     */
    const REQUESTED = 1;
    /**
     * ivRequested: the replicator recopied a file of the image on the node.
     * The pass hashes only what changed, and the row keeps its state.
     *
     * @var int
     */
    const DUE = 2;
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
        self::STALE => 'warning'
    ];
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
        }
        return _('Not Verified');
    }
    /**
     * The state to show for one node.
     *
     * @param string|null $state        ivState, null when the node has no row.
     * @param int         $generation   ivGeneration of the row.
     * @param int         $imageGeneration The image's current generation.
     *
     * @return string One of the keys of STATES.
     */
    public static function derive($state, $generation, $imageGeneration)
    {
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
        return $state;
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
        $rows = self::$DB->query(
            'SELECT `nfsGroups`.`ngID` AS `gid`, `nfsGroups`.`ngName` AS `gname`, '
            . '`imageGroupAssoc`.`igaPrimary` AS `isprimary`, '
            . '`nfsGroupMembers`.`ngmID` AS `nid`, '
            . '`nfsGroupMembers`.`ngmMemberName` AS `nname`, '
            . '`nfsGroupMembers`.`ngmIsMasterNode` AS `master`, '
            . '`nfsGroupMembers`.`ngmIsEnabled` AS `enabled`, '
            . '`images`.`imageGeneration` AS `imggen`, '
            . '`imageVerifications`.`ivID` AS `ivid`, '
            . '`imageVerifications`.`ivState` AS `state`, '
            . '`imageVerifications`.`ivGeneration` AS `gen`, '
            . '`imageVerifications`.`ivRequested` AS `requested`, '
            . '`imageVerifications`.`ivLastAttempt` AS `attempt`, '
            . '`imageVerifications`.`ivLastSuccess` AS `success`, '
            . '`imageVerifications`.`ivLastSuccessGeneration` AS `successgen`, '
            . '`imageVerifications`.`ivDuration` AS `duration`, '
            . '`imageVerifications`.`ivFailures` AS `failures`, '
            . '`imageVerifications`.`ivMessage` AS `message` '
            . 'FROM `imageGroupAssoc` '
            . 'JOIN `images` ON `images`.`imageID` = '
            . '`imageGroupAssoc`.`igaImageID` '
            . 'JOIN `nfsGroups` ON `nfsGroups`.`ngID` = '
            . '`imageGroupAssoc`.`igaStorageGroupID` '
            . 'JOIN `nfsGroupMembers` ON '
            . '`nfsGroupMembers`.`ngmGroupID` = `nfsGroups`.`ngID` '
            . 'LEFT OUTER JOIN `imageVerifications` ON '
            . '`imageVerifications`.`ivImageID` = `images`.`imageID` '
            . 'AND `imageVerifications`.`ivNodeID` = '
            . '`nfsGroupMembers`.`ngmID` '
            . 'WHERE `imageGroupAssoc`.`igaImageID` = :image '
            . 'ORDER BY `imageGroupAssoc`.`igaPrimary` DESC, '
            . '`nfsGroups`.`ngName` ASC, `nfsGroupMembers`.`ngmIsMasterNode` DESC, '
            . '`nfsGroupMembers`.`ngmMemberName` ASC',
            [],
            [':image' => (int)$imageID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false.
        $rows = is_array($rows) ? $rows : [];
        $out = [];
        foreach ($rows as $row) {
            $hasRow = null !== $row['ivid'];
            $state = self::derive(
                $hasRow ? $row['state'] : null,
                (int)$row['gen'],
                (int)$row['imggen']
            );
            $failures = [];
            $failureCount = 0;
            if ($hasRow) {
                list($failureCount, $failures) = self::decodeFailures(
                    (string)$row['failures']
                );
            }
            $out[] = [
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
                'duration' => $hasRow ? (int)$row['duration'] : 0,
                'failureCount' => $failureCount,
                'failures' => $failures,
                'message' => $hasRow ? (string)$row['message'] : ''
            ];
        }
        return $out;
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
            ]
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
    private static function _time($value)
    {
        // validDate() owns what an empty date means (NULL, '' or a zero date).
        if (null === $value || !self::validDate((string)$value)) {
            return '';
        }
        return self::formatTime($value, 'Y-m-d H:i:s');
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
            // The message and the failure list belong to the last result. A
            // Pending row that kept them showed an old note or an old file
            // list under Pending. lastAttempt and duration stay: they are
            // facts about the last run, which Last Attempt still names.
            . 'ON DUPLICATE KEY UPDATE `ivState` = :pendingagain, '
            . '`ivRequested` = ' . self::REQUESTED
            . ', `ivRequestedAt` = NOW(), `ivMessage` = \'\', '
            . '`ivFailures` = NULL',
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
