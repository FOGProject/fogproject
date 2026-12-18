<?php
/**
 * Read-only projection of the remote image puller's stored state.
 *
 * PHP version 7.4+
 */

namespace FOG\Managers;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Items\RemoteImage;

/**
 * Supplies the remote image section of Storage Sync Overview.
 *
 * The pull service owns the records. Reading the overview never contacts
 * the source and cannot establish whether a pull worker is still alive.
 */
class RemoteSyncOverview extends FOGBase
{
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
     * @return array|null Safe display rows, or null when the read fails.
     */
    public static function rows(): ?array
    {
        if (!self::allowed()) {
            return [];
        }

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
        $sql = 'SELECT `rsID`, `rsName`, `rsStorageGroupID`, `rsEnabled`, `rsUnreachableSince`, '
            . '`rsLastError`, `ngName`, `riID`, `imageID`, `imageName`, `imageGeneration`, '
            . '`riRemoteGeneration`, `riPullGeneration`, `riAuto`, `riPullRequested`, '
            . '`riState`, `riMessage`, `riLastAttempt`, `riLastSuccess` '
            . 'FROM `remoteServers` LEFT JOIN `remoteImages` ON `riRemoteServerID` = `rsID` '
            . 'LEFT JOIN `images` ON `imageID` = `riLocalImageID` '
            . 'LEFT JOIN `nfsGroups` ON `ngID` = `rsStorageGroupID` '
            . 'WHERE (`riID` IS NULL OR `imageID` IS NOT NULL)'
            . ($where ? ' AND ' . implode(' AND ', $where) : '')
            . ' ORDER BY `rsName`, `imageName`, `rsID`, `riID`';
        $rows = self::$DB->query($sql)->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (self::$DB->error) {
            return null;
        }
        $out = [];
        $scopeCache = [];
        foreach ((array)$rows as $row) {
            foreach ($objects as $node => [, $column]) {
                $id = (int)$row[$column];
                $scopeCache[$node][$id] = $scopeCache[$node][$id]
                    ?? Authorization::objectInScope($node, $id);
                if (!$scopeCache[$node][$id]) {
                    continue 2;
                }
            }
            $out[] = self::_displayRow($row);
        }
        return $out;
    }

    /**
     * Translate recorded phases and project safe diagnostics. Stored messages
     * can contain curl errors or exception details, so only fixed text leaves
     * this projection.
     *
     * @param array $row The joined local database row.
     *
     * @return array
     */
    private static function _displayRow(array $row): array
    {
        $hasImage = null !== $row['riID'];
        $requested = $hasImage && 1 === (int)$row['riPullRequested'];
        $state = (string)$row['riState'];
        $message = (string)$row['riMessage'];
        $waiting = 'Waiting: a task uses this image';
        $status = isset(self::states()[$state]) ? $state : 'unknown';
        if (!$hasImage) {
            $status = 'unlinked';
        } elseif (RemoteImage::STATE_PULLING === $state
            && in_array($message, [$waiting, _('Waiting: a task uses this image')], true)
        ) {
            $status = 'waiting';
        } elseif (RemoteImage::STATE_PULLING === $state && 0 === strpos($message, 'Paused:')) {
            $status = 'paused';
        } elseif ($requested && in_array($state, [RemoteImage::STATE_NEW, RemoteImage::STATE_IDLE], true)) {
            $status = 'queued';
        }

        $details = [
            'waiting' => _('An active task uses this image.'),
            'paused' => _('The pull service recorded an interruption.'),
            RemoteImage::STATE_CONFLICT => _('The local copy changed since the last successful pull.'),
            RemoteImage::STATE_FAILED => _('The last pull failed. See the Sync Replicator log for details.'),
            RemoteImage::STATE_GONE => _('The source no longer offers the image or refused a transfer grant.')
        ];
        $sourceErrors = [
            'pin_mismatch' => _('The source server key changed.'),
            'remote_key_unusable' => _('The stored source credential could not be opened.'),
            'url_not_allowed' => _('The source address was refused.'),
            'http_401' => _('The source refused authentication (HTTP 401).'),
            'http_403' => _('The source denied access (HTTP 403).')
        ];
        $error = (string)$row['rsLastError'];

        return [
            'source' => (string)$row['rsName'],
            'group' => (string)$row['ngName'],
            'image' => (string)$row['imageName'],
            'sourceGeneration' => $row['riPullGeneration'] ?? $row['riRemoteGeneration'],
            'targetGeneration' => $row['imageGeneration'],
            'status' => $status,
            'requested' => $hasImage ? $requested : null,
            'automatic' => $hasImage ? 1 === (int)$row['riAuto'] : null,
            'lastAttempt' => (string)$row['riLastAttempt'],
            'lastSuccess' => (string)$row['riLastSuccess'],
            'enabled' => 1 === (int)$row['rsEnabled'],
            'unreachableSince' => (string)$row['rsUnreachableSince'],
            'sourceError' => '' === $error ? '' : ($sourceErrors[$error] ?? _('The last source check failed.')),
            'detail' => $details[$status] ?? ('' === $message ? '' : _('The pull service recorded a problem. See the Sync Replicator log for details.'))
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
            'waiting' => _('Waiting for an image task'),
            'paused' => _('Interruption recorded'),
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
