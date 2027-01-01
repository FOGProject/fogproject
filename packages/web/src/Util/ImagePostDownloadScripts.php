<?php

namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Exception\DeployRefused;
use FOG\Items\Image;
use FOG\Items\RowSnapshot;
use FOG\Router\HTTPResponseCodes;
use FOG\Service\NodeWrites;
use FOG\Items\Task;

/**
 * Ordered image references into the native post-download store.
 */
final class ImagePostDownloadScripts extends FOGBase
{
    /**
     * The assignment metadata, ordered independently for each script owner.
     *
     * @return array[]
     */
    public static function assignments(int $imageID): array
    {
        return RowSnapshot::rows(
            'SELECT `ownerGroupID`, `scriptName`, `position`, `enabled` '
            . 'FROM `imagePostDownloadScripts` WHERE `imageID` = :id '
            . 'ORDER BY `ownerGroupID`, `position`',
            [':id' => $imageID]
        );
    }

    /**
     * A placement change can widen where an active root script runs.
     *
     * @return void
     */
    public static function assertPlacementChange(int $imageID, array $groups): void
    {
        if ($imageID < 1 || !self::hasEnabled($imageID)) {
            return;
        }
        Authorization::assertPermission('image.edit');
        Authorization::assertPermission('postdownload.edit');
        Authorization::assertApiObjectScope('image', $imageID);
        foreach (array_map('intval', $groups) as $group) {
            Authorization::assertApiObjectScope('storagegroup', $group);
            Authorization::assertApiObjectScope('storagegroup', FosScriptStore::effectiveGroup($group, 'postdownload'));
        }
    }

    /**
     * Whether an image currently has an enabled script assignment.
     *
     * @return bool
     */
    public static function hasEnabled(int $imageID): bool
    {
        return (bool)RowSnapshot::rows(
            'SELECT 1 FROM `imagePostDownloadScripts` WHERE `imageID` = :id AND `enabled` = 1 LIMIT 1',
            [':id' => $imageID]
        );
    }

    /**
     * Return the effective script owners indexed by eligible deployment group.
     *
     * @return int[]
     */
    public static function owners(Image $image): array
    {
        $owners = [];
        foreach (array_map('intval', (array)$image->get('storagegroups')) as $group) {
            $owners[$group] = FosScriptStore::effectiveGroup($group, 'postdownload');
        }
        ksort($owners, SORT_NUMERIC);
        return $owners;
    }

    /**
     * The same scoped view for the tab and the API.
     *
     * @return array
     */
    public static function view(Image $image): array
    {
        Authorization::assertPermission('image.edit');
        Authorization::assertApiObjectScope('image', (int)$image->get('id'));
        $rows = self::assignments((int)$image->get('id'));
        $placement = self::owners($image);
        $rowOwners = array_values(array_unique(array_map('intval', array_column($rows, 'ownerGroupID'))));
        $owners = array_values(array_unique(array_merge($placement, $rowOwners)));
        sort($owners, SORT_NUMERIC);
        // An owner that now uses another group's copy is stale. Its rows
        // stay on the image, so an editor must still see and remove them.
        $stale = array_values(array_filter($rowOwners, static function (int $owner): bool {
            return self::isStale($owner);
        }));
        // An owner that serves no group of the image now, and is not stale.
        $unused = array_values(array_diff($rowOwners, $placement, $stale));
        $visible = array_filter(
            array_intersect($owners, array_merge(StorageScripts::picker('postdownload')['allowed'], $stale)),
            static function (int $owner): bool {
                return Authorization::objectInScope('storagegroup', $owner);
            }
        );
        $canEdit = Authorization::can('postdownload.edit')
            && self::canChangeSharedAssignments()
            && count($visible) === count($owners);
        foreach (array_keys($placement) as $group) {
            $canEdit = $canEdit && Authorization::objectInScope('storagegroup', (int)$group);
        }
        $groups = [];
        foreach ($visible as $owner) {
            $group = new \FOG\Items\StorageGroup($owner);
            $groups[$owner] = [
                'id' => $owner,
                'name' => (string)$group->get('name'),
                'scripts' => $canEdit && !in_array($owner, $stale, true) && !in_array($owner, $unused, true)
                    && StorageScripts::isImported($owner)
                    ? array_values(array_diff(FosScriptStore::topNames($owner, 'postdownload'), ['fog.postdownload']))
                    : [],
                'stale' => in_array($owner, $stale, true),
                'unused' => in_array($owner, $unused, true),
            ];
        }
        $rows = array_values(array_filter($rows, static function (array $row) use ($groups): bool {
            return isset($groups[$row['ownerGroupID']]);
        }));
        return [
            'groups' => array_values($groups),
            'assignments' => array_map(static function (array $row): array {
                return [
                    'ownerGroupId' => (int)$row['ownerGroupID'],
                    'scriptName' => (string)$row['scriptName'],
                    'position' => (int)$row['position'],
                    'enabled' => (bool)$row['enabled'],
                ];
            }, $rows),
            'editable' => $canEdit,
            'ownersByGroup' => (object)($canEdit ? $placement : []),
        ];
    }

    /**
     * Replace the scoped image's assignment list atomically.
     *
     * @param mixed[] $rows Input entries
     *
     * @return array
     */
    public static function replace(Image $image, array $rows, string $revision): array
    {
        self::assertMainServer();
        Authorization::assertPermission('postdownload.edit');
        self::assertSharedAssignmentScope();
        $imageID = (int)$image->get('id');
        return self::$DB->transaction(static function () use ($imageID, $rows, $revision): array {
            if (!RowSnapshot::rows('SELECT `imageID` FROM `images` WHERE `imageID` = :id FOR UPDATE', [':id' => $imageID])) {
                throw new \RuntimeException(_('The image no longer exists.'), 404);
            }
            $image = new Image($imageID);
            $view = self::view($image);
            if (!$view['editable']) {
                throw new \RuntimeException(_('You cannot change scripts for all of this image’s storage groups.'), 403);
            }
            if ($revision !== self::revision($view)) {
                throw new \RuntimeException(_('The image script assignments changed. Reload them and try again.'), 412);
            }
            if (ImagingEngine::WIM === $image->get('engine') && $rows) {
                throw new \RuntimeException(_('Image post-download scripts require a FOS deployment.'), 409);
            }
            $owners = array_values(self::owners($image));
            $oldOwners = array_column($view['assignments'], 'ownerGroupId');
            self::lockOwners(array_merge($owners, $oldOwners));
            // A stale owner's rows can be removed, or stay disabled.
            $stale = array_column(array_filter($view['groups'], static function (array $group): bool {
                return $group['stale'];
            }), 'id');
            // The rows of an owner that the image no longer uses can only be removed.
            $unused = array_column(array_filter($view['groups'], static function (array $group): bool {
                return $group['unused'];
            }), 'id');
            $groupNames = array_column($view['groups'], 'name', 'id');
            $held = [];
            foreach ($view['assignments'] as $entry) {
                if (in_array($entry['ownerGroupId'], $stale, true)) {
                    $held[$entry['ownerGroupId']][$entry['scriptName']] = true;
                }
            }
            $normalized = [];
            $locations = [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    throw new \RuntimeException(_('Invalid image post-download assignment.'), 422);
                }
                $owner = $row['ownerGroupId'] ?? null;
                $name = $row['scriptName'] ?? null;
                $position = $row['position'] ?? null;
                $enabled = $row['enabled'] ?? null;
                if (in_array($owner, $unused, true)) {
                    throw new \RuntimeException(
                        sprintf(_('This image does not use the storage group %s. Remove its assignments.'), $groupNames[$owner]),
                        422
                    );
                }
                if (!is_int($owner) || (!in_array($owner, $owners, true) && !in_array($owner, $stale, true))
                    || !is_string($name) || !StorageScripts::validName($name) || 'fog.postdownload' === $name
                    || !is_int($position) || $position < 1 || $position > 1000 || !is_bool($enabled)
                    || isset($normalized[$owner][$name]) || isset($locations[$owner][$position])
                ) {
                    throw new \RuntimeException(_('Invalid or duplicate image post-download assignment.'), 422);
                }
                if (in_array($owner, $stale, true) && ($enabled || !isset($held[$owner][$name]))) {
                    throw new \RuntimeException(
                        sprintf(_('The storage group %s now uses the scripts of another storage group. Remove its assignments or leave them disabled.'), $groupNames[$owner]),
                        409
                    );
                }
                self::assertAvailable($owner, $owner, [$name]);
                $locations[$owner][$position] = true;
                $normalized[$owner][$name] = [$position, $enabled];
            }
            self::$DB->query('DELETE FROM `imagePostDownloadScripts` WHERE `imageID` = :id', [], [':id' => $imageID]);
            foreach ($normalized as $owner => $scripts) {
                foreach ($scripts as $name => [$position, $enabled]) {
                    self::insert($imageID, (int)$owner, (string)$name, $position, $enabled);
                }
            }
            self::snapshot($image);
            $recorded = Audit::record([
                'type' => 'image.post-download-scripts',
                'outcome' => Audit::ALLOWED,
                'permission' => 'postdownload.edit',
                'subjectType' => 'image',
                'subjectID' => $imageID,
                'subjectLabel' => (string)$image->get('name'),
                'text' => json_encode(
                    ['before' => $view['assignments'], 'after' => self::assignments($imageID)],
                    JSON_THROW_ON_ERROR
                ),
                'renderable' => 1,
            ]);
            if (!$recorded) {
                throw new \RuntimeException(_('The image script assignments were not saved because the audit entry failed.'));
            }
            return self::view($image);
        });
    }

    /**
     * Strong tag for an assignment list and its visible owner set.
     *
     * @return string
     */
    public static function revision(array $view): string
    {
        return '"' . hash('sha256', json_encode(
            [$view['ownersByGroup'], $view['assignments']],
            JSON_THROW_ON_ERROR
        )) . '"';
    }

    /**
     * Serialize changes to the references with native script deletion.
     *
     * @param int[] $owners Script owners
     *
     * @return void
     */
    public static function lockOwners(array $owners): void
    {
        $owners = array_unique(array_map('intval', $owners));
        sort($owners, SORT_NUMERIC);
        foreach ($owners as $owner) {
            RowSnapshot::rows('SELECT `ngID` FROM `nfsGroups` WHERE `ngID` = :id FOR UPDATE', [':id' => $owner]);
        }
    }

    /**
     * Refuse deleting a file while live or archived references exist.
     *
     * @return void
     */
    public static function assertRemovable(int $owner, string $name): void
    {
        $bind = [':owner' => $owner, ':name' => $name];
        $live = RowSnapshot::rows(
            'SELECT `images`.`imageID` AS `id`, `imageName` AS `name` FROM `imagePostDownloadScripts` '
            . 'INNER JOIN `images` ON `images`.`imageID` = `imagePostDownloadScripts`.`imageID` '
            . 'WHERE `ownerGroupID` = :owner AND `scriptName` = :name ORDER BY `imageName`',
            $bind
        );
        $deleted = RowSnapshot::rows(
            'SELECT `doObjectID` AS `id`, `doName` AS `name` FROM `deletedImagePostDownloadScriptRefs` '
            . 'INNER JOIN `deletedObjects` ON `doID` = `deletedObjectID` '
            . 'WHERE `ownerGroupID` = :owner AND `scriptName` = :name ORDER BY `doName`',
            $bind
        );
        if (!$live && !$deleted) {
            return;
        }
        // Only an image in the caller's scope is named, and only to a caller
        // who may see images.
        $names = [];
        if (Authorization::can('image.view')) {
            foreach ($live as $row) {
                if (Authorization::objectInScope('image', (int)$row['id'])) {
                    $names[] = (string)$row['name'];
                }
            }
            foreach ($deleted as $row) {
                if (Authorization::archivedObjectInScope('image', (int)$row['id'], [])) {
                    $names[] = sprintf(_('%s (in Recently Deleted)'), $row['name']);
                }
            }
        }
        if (!$names) {
            $message = _('This script is assigned to an image, including images in Recently Deleted.');
        } else {
            $message = sprintf(_('This script is assigned to these images: %s.'), implode(', ', $names));
            if (count($names) < count($live) + count($deleted)) {
                $message .= ' ' . _('It is also assigned to images that you cannot see.');
            }
        }
        throw new \RuntimeException($message, 409);
    }

    /**
     * Run a native file deletion while excluding concurrent assignments.
     *
     * @return void
     */
    public static function deleteFile(int $owner, string $name, callable $delete): void
    {
        self::$DB->transaction(static function () use ($owner, $name, $delete): void {
            self::lockOwners([$owner]);
            self::assertRemovable($owner, $name);
            $delete();
        });
    }

    /**
     * Keep an indexed deletion guard for the references in a recycle entry.
     *
     * @param array[] $rows Assignment rows
     *
     * @return void
     */
    public static function archiveReferences(int $entryID, array $rows): void
    {
        self::assertMainServer();
        foreach ($rows as $row) {
            self::$DB->query(
                'INSERT INTO `deletedImagePostDownloadScriptRefs` '
                . '(`deletedObjectID`, `ownerGroupID`, `scriptName`) VALUES (:id, :owner, :name)',
                [],
                [':id' => $entryID, ':owner' => (int)$row['ownerGroupID'], ':name' => (string)$row['scriptName']]
            );
        }
    }

    /**
     * Restore the native assignment records for a restored image.
     *
     * @param array[] $rows Assignment rows
     *
     * @return void
     */
    public static function restore(int $imageID, array $rows): void
    {
        self::assertMainServer();
        Authorization::assertPermission('image.edit');
        Authorization::assertPermission('postdownload.edit');
        self::assertSharedAssignmentScope();
        $owners = array_map('intval', array_column($rows, 'ownerGroupID'));
        self::lockOwners($owners);
        foreach ($rows as $row) {
            $owner = (int)$row['ownerGroupID'];
            $name = (string)$row['scriptName'];
            // A stale row comes back as it was: these checks cannot pass for
            // it. A deploy stays refused until someone removes it.
            if (!self::isStale($owner)) {
                StorageScripts::requireGroup('postdownload', $owner);
                self::assertAvailable($owner, $owner, [$name]);
            }
            self::insert($imageID, $owner, $name, (int)$row['position'], (bool)$row['enabled']);
        }
        self::snapshot(new Image($imageID), true);
    }

    /**
     * Whether a script owner now uses the scripts of another storage group.
     *
     * @return bool
     */
    private static function isStale(int $owner): bool
    {
        return FosScriptStore::effectiveGroup($owner, 'postdownload') !== $owner;
    }

    /**
     * Restrict assignment and recycle writes to the main database.
     *
     * @return void
     */
    private static function assertMainServer(): void
    {
        if (NodeWrites::active()) {
            throw new \RuntimeException(_('Image script assignments can only be changed on the main FOG server.'), 403);
        }
    }

    /**
     * Images and storage groups are shared across Core's Sites. Any Site
     * can deploy an image, so editing its root-run scripts requires global
     * Site access when the installation uses Sites.
     *
     * @return bool
     */
    private static function canChangeSharedAssignments(): bool
    {
        return null === Authorization::scopedSiteWhere('sites.siteID');
    }

    /**
     * Prevent a site-bound user from making shared assignments executable.
     *
     * @return void
     */
    private static function assertSharedAssignmentScope(): void
    {
        if (!self::canChangeSharedAssignments()) {
            throw new \RuntimeException(_('Editing scripts for a shared image requires access to all sites.'), 403);
        }
    }

    /**
     * Insert one validated assignment in the caller's transaction.
     *
     * @return void
     */
    private static function insert(int $imageID, int $owner, string $name, int $position, bool $enabled): void
    {
        self::$DB->query(
            'INSERT INTO `imagePostDownloadScripts` '
            . '(`imageID`, `ownerGroupID`, `scriptName`, `position`, `enabled`) VALUES '
            . '(:id, :owner, :name, :position, :enabled)',
            [],
            [':id' => $imageID, ':owner' => $owner, ':name' => $name, ':position' => $position, ':enabled' => (int)$enabled]
        );
    }

    /**
     * Freeze references without reading their content or recording a hash.
     *
     * @param bool $skipStale leave stale rows out instead of refusing them
     *
     * @throws DeployRefused when the assigned scripts cannot run
     *
     * @return string|null
     */
    public static function snapshot(Image $image, bool $skipStale = false): ?string
    {
        $rows = self::assignments((int)$image->get('id'));
        if ($skipStale) {
            $rows = array_values(array_filter($rows, static function (array $row): bool {
                return !self::isStale((int)$row['ownerGroupID']);
            }));
        }
        if (!array_filter($rows, static function (array $row): bool {
            return (bool)$row['enabled'];
        })) {
            return null;
        }
        $lists = [];
        foreach ($rows as $row) {
            $owner = (int)$row['ownerGroupID'];
            $lists[$owner] = $lists[$owner] ?? [];
            if ($row['enabled']) {
                $lists[$owner][] = (string)$row['scriptName'];
            }
        }
        // A group that now uses another group's copy would leave its enabled
        // scripts out of every list, and the deploy would run nothing.
        foreach ($lists as $owner => $names) {
            if ($names && self::isStale($owner)) {
                throw new DeployRefused(
                    sprintf(
                        _('The image has enabled post-download scripts for storage group %d, which now uses the scripts of another storage group. Remove them on the Scripts tab of the image.'),
                        $owner
                    ),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
        }
        $groups = self::owners($image);
        if (!$groups) {
            throw new DeployRefused(
                _('The image with post-download scripts has no deployment storage group.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        foreach ($groups as $group => $owner) {
            // An independent owner can have no assignments. Keep that empty
            // list with the task so a later remap cannot turn it into a script run.
            $lists[$owner] = $lists[$owner] ?? [];
            if ($lists[$owner]) {
                try {
                    self::assertAvailable($owner, $group, $lists[$owner]);
                } catch (\RuntimeException $error) {
                    // The task paths answer a DeployRefused as a refusal.
                    throw new DeployRefused($error->getMessage(), HTTPResponseCodes::HTTP_CONFLICT, $error);
                }
            }
        }
        return json_encode(
            ['imageId' => (int)$image->get('id'), 'groups' => $groups, 'lists' => $lists],
            JSON_THROW_ON_ERROR
        );
    }

    /**
     * The ordered names for the actual node's group at this boot.
     *
     * @return string[]
     */
    public static function names(Task $task, int $group, ?int &$ownerOut = null): array
    {
        $raw = $task->get('imageScriptPlan');
        if (null === $raw || '' === $raw) {
            return [];
        }
        $plan = json_decode((string)$raw, true, 512, JSON_THROW_ON_ERROR);
        if (($plan['imageId'] ?? null) !== (int)$task->get('imageID')) {
            throw new DeployRefused(_('The image changed after the script list was queued. Create a new deploy task.'));
        }
        $owner = $plan['groups'][$group] ?? null;
        if (!$owner || FosScriptStore::effectiveGroup($group, 'postdownload') !== $owner
            || !isset($plan['lists'][$owner])
        ) {
            throw new DeployRefused(
                sprintf(_('The image script owner changed for storage group %d. Create a new deploy task.'), $group)
            );
        }
        $ownerOut = $owner;
        return $plan['lists'][$owner];
    }

    /**
     * Validate the file identity using the same store as file delivery.
     *
     * @param string[] $names Required names
     *
     * @return void
     */
    private static function assertAvailable(int $owner, int $group, array $names): void
    {
        foreach ($names as $name) {
            $file = !FosScriptStore::awaitsImport($owner) && StorageScripts::validName($name)
                ? FosScriptStore::open($owner, 'postdownload', $name) : null;
            if (null === $file) {
                throw new \RuntimeException(
                    sprintf(_('Required image script %s is unavailable for storage group %d (script owner %d).'), $name, $group, $owner),
                    409
                );
            }
            fclose($file['handle']);
        }
    }
}
