<?php
/**
 * Read-only projection of the remote image puller's stored state.
 *
 * PHP version 7.4+
 */

namespace FOG\Util;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Items\RemoteImage;

/**
 * Supplies the remote image section of Storage Sync Overview.
 *
 * The pull service owns the records. Reading the overview never contacts
 * the source and cannot establish whether a pull worker is still alive.
 */
class RemoteSyncOverview extends FOGBase implements BackgroundOperationProvider
{
    /**
     * Translated name of the operation.
     *
     * @return string
     */
    public static function label(): string
    {
        return _('Remote Image Synchronization');
    }

    /**
     * Bound the overview read while preserving the original row projection.
     *
     * @return array|null
     */
    public static function snapshot(): ?array
    {
        $limit = BackgroundOperationOverview::ROW_LIMIT;
        $counts = null;
        $rows = self::read($limit + 1, true, $counts);
        if (null === $rows) {
            return null;
        }
        $visible = array_slice($rows, 0, $limit);
        foreach ($visible as &$row) {
            $row['destination'] = $row['group'];
            foreach (['sourceGeneration', 'targetGeneration'] as $generation) {
                if (null !== $row[$generation]) {
                    $row[$generation] = (int)$row[$generation];
                }
            }
        }
        unset($row);
        return [
            'rows' => $visible,
            'truncated' => count($rows) > $limit,
            'counts' => $counts,
        ];
    }

    /**
     * Whether the current user may see this section and its data.
     *
     * @return bool
     */
    public static function allowed(): bool
    {
        return Authorization::can('syncpath.view')
            && Authorization::can('remoteserver.view')
            && Authorization::can('image.view')
            && Authorization::can('storagegroup.view');
    }

    /**
     * Read a local snapshot with the same object boundaries as the UI and API.
     *
     * @param int|null $limit An optional bound for the overview.
     *
     * @return array|null Safe display rows, or null when the read fails.
     */
    public static function rows(?int $limit = null): ?array
    {
        $counts = null;
        return self::read($limit, false, $counts);
    }

    private static function read(?int $limit, bool $overview, ?array &$counts): ?array
    {
        if (!self::allowed()) {
            return [];
        }

        $from = 'FROM `remoteServers` LEFT JOIN `remoteImages` ON `riRemoteServerID` = `rsID` '
            . 'LEFT JOIN `images` ON `imageID` = `riLocalImageID` '
            . 'LEFT JOIN `nfsGroups` ON `ngID` = `rsStorageGroupID` ';
        $where = $overview ? self::overviewScope($from) : self::remoteServerScope();
        if (null === $where) {
            return null;
        }
        $from .= $where ? 'WHERE ' . implode(' AND ', $where) : '';
        if ($overview) {
            $state = 'CAST(`riState` AS BINARY)';
            $counts = BackgroundOperationOverview::counts(
                $from,
                '`riID`',
                "CASE WHEN `imageID` IS NULL OR `ngID` IS NULL OR target.nodeID IS NULL THEN NULL "
                    . "WHEN `rsEnabled` = 1 AND `riPullRequested` = 1 AND $state IN ('new', 'idle') THEN 'queued' "
                    . "WHEN `rsEnabled` = 1 AND ($state = 'moving' OR "
                    . "($state = 'pulling' AND CHAR_LENGTH(COALESCE(`riMessage`, '')) = 0)) THEN 'running' "
                    . "WHEN $state = 'idle' AND `riPullRequested` = 0 AND `riLastSuccess` > '1000-01-01' THEN 'completed' "
                    . "WHEN $state = 'failed' THEN 'failed' END",
                ['queued', 'running', 'completed', 'failed']
            );
            if (null === $counts) {
                return null;
            }
        }
        $sql = 'SELECT `rsID`, `rsName`, `rsStorageGroupID`, `rsEnabled`, `rsUnreachableSince`, '
            . '`rsLastError`, `rsPullAllError`, `ngName`, `riID`, `imageID`, `imageName`, `imageGeneration`, '
            . '`riRemoteGeneration`, `riPullGeneration`, `riAuto`, `riPullRequested`, '
            . '`riState`, `riMessage`, `riLastAttempt`, `riLastSuccess` '
            . $from . ' ORDER BY `rsName`, `imageName`, `rsID`, `riID`'
            . (null === $limit ? '' : ' LIMIT ' . (int)$limit);
        $rows = self::$DB->query($sql)->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (self::$DB->error) {
            return null;
        }
        $hidden = [];
        return array_map(static function (array $row) use (&$hidden, $overview): array {
            $id = (int)$row['rsStorageGroupID'];
            $hidden[$id] = $hidden[$id] ?? (!$overview && null !== StoragePools::hiddenGroup([$id]));
            return self::_displayRow($row, $hidden[$id]);
        }, (array)$rows);
    }

    /**
     * The remote peer is represented by the local pairing. The aggregate
     * requires a resolved local image and one unambiguous enabled master.
     */
    private static function overviewScope(string &$from): ?array
    {
        $from .= 'LEFT JOIN (SELECT `ngmGroupID`, MIN(`ngmID`) AS nodeID FROM `nfsGroupMembers` '
            . 'WHERE `ngmIsMasterNode` = 1 AND `ngmIsEnabled` = 1 GROUP BY `ngmGroupID` '
            . 'HAVING COUNT(*) = 1) target ON target.`ngmGroupID` = `ngID` ';
        return BackgroundOperationOverview::scope([
            ['remoteserver', '`rsID`'],
            ['remoteimage', '`riID`', '`riID` IS NULL'],
            ['image', '`imageID`', '`riID` IS NULL'],
            ['storagegroup', '`ngID`', '`rsStorageGroupID` IS NULL AND `riID` IS NULL'],
            ['storagenode', 'target.nodeID', '`rsStorageGroupID` IS NULL AND `riID` IS NULL'],
        ], $from);
    }

    private static function remoteServerScope(): ?array
    {
        $objects = [
            'remoteserver' => ['remoteServers', 'rsID'],
            'image' => ['images', 'imageID'],
            'storagegroup' => ['remoteServers', 'rsStorageGroupID'],
            'remoteimage' => ['remoteImages', 'riID']
        ];
        $where = [];
        foreach ($objects as $node => [$table, $column]) {
            $idExpr = "`$table`.`$column`";
            $scope = Authorization::scopedObjectWhere($node, $idExpr);
            if (null !== $scope) {
                $where[] = "($idExpr IS NULL OR ($scope))";
            }
        }
        // A plugin can hide one group and give no list of them (#4174).
        if (Authorization::mayRefuseObject('storagegroup')) {
            $groups = self::$DB->query('SELECT DISTINCT `rsStorageGroupID` FROM `remoteServers` WHERE `rsStorageGroupID` > 0')
                ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
            if (self::$DB->error) {
                return null;
            }
            $hidden = array_filter(
                array_map('intval', array_column((array)$groups, 'rsStorageGroupID')),
                static function (int $id): bool {
                    return !Authorization::objectInScope('storagegroup', $id);
                }
            );
            if ($hidden) {
                $where[] = '(`rsStorageGroupID` IS NULL OR `rsStorageGroupID` NOT IN (' . implode(',', $hidden) . '))';
            }
        }
        return $where;
    }

    /**
     * Translate recorded phases. The stored message and source error leave
     * as recorded: the Remote FOG Servers page shows them to the same
     * remoteserver.view holders, and the client renders them as text.
     *
     * @param array $row      The joined local database row.
     * @param bool  $isHidden The user cannot see the storage group or its master
     *                        node. The message can name its folder, so it is left
     *                        out (#4174).
     *
     * @return array
     */
    private static function _displayRow(array $row, bool $isHidden): array
    {
        $hasImage = null !== $row['riID'];
        $requested = $hasImage && 1 === (int)$row['riPullRequested'];
        $state = (string)$row['riState'];
        $message = (string)$row['riMessage'];
        $status = isset(self::states()[$state]) ? $state : 'unknown';
        if (!$hasImage) {
            $status = 'unlinked';
        } elseif (RemoteImage::STATE_PULLING === $state && '' !== $message) {
            // Same rule as imageRow() in fog.remoteserver.list.js: a pulling
            // link with a message is paused, a cut or a wait. The daemon stores
            // the message translated, so its text cannot be matched.
            $status = 'paused';
        } elseif ($requested && in_array($state, [RemoteImage::STATE_NEW, RemoteImage::STATE_IDLE], true)) {
            $status = 'queued';
        }

        // A link whose local image was deleted still shows, marked as such.
        $image = $hasImage && null === $row['imageID']
            ? _('Image deleted')
            : (string)$row['imageName'];

        return [
            'source' => (string)$row['rsName'],
            'group' => (string)$row['ngName'],
            'image' => $image,
            'sourceGeneration' => $row['riPullGeneration'] ?? $row['riRemoteGeneration'],
            'targetGeneration' => $row['imageGeneration'],
            'status' => $status,
            'requested' => $hasImage ? $requested : null,
            'automatic' => $hasImage ? 1 === (int)$row['riAuto'] : null,
            'lastAttempt' => ImageIntegrity::_time($row['riLastAttempt']),
            'lastAttempt__display' => ImageIntegrity::timeDisplay($row['riLastAttempt']),
            'lastSuccess' => ImageIntegrity::_time($row['riLastSuccess']),
            'lastSuccess__display' => ImageIntegrity::timeDisplay($row['riLastSuccess']),
            'enabled' => 1 === (int)$row['rsEnabled'],
            'unreachableSince' => ImageIntegrity::timeDisplay($row['rsUnreachableSince']),
            // An error of the source first: with it, no image is added either.
            'sourceError' => (string)$row['rsLastError'] ?: (string)$row['rsPullAllError'],
            'message' => $isHidden ? '' : $message
        ];
    }

    /**
     * Status labels shared by the table and the status filter.
     *
     * @return array
     */
    public static function states(): array
    {
        return [
            'queued' => _('Requested, awaiting a pull'),
            'paused' => _('Interruption or wait recorded'),
            RemoteImage::STATE_NEW => _('New link'),
            RemoteImage::STATE_PULLING => _('Pull recorded, activity unconfirmed'),
            RemoteImage::STATE_MOVING => _('Move recorded, activity unconfirmed'),
            RemoteImage::STATE_IDLE => _('Last pull completed'),
            RemoteImage::STATE_FAILED => _('Failed'),
            RemoteImage::STATE_CONFLICT => _('Conflict'),
            RemoteImage::STATE_GONE => _('Unavailable at source'),
            'unlinked' => _('No linked images'),
            'unknown' => _('Unknown')
        ];
    }
}
