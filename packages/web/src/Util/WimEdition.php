<?php
/**
 * Several images from the one WIM file of another image (#3571).
 *
 * PHP version 7.4+
 *
 * @category WimEdition
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Exception\DeployRefused;
use FOG\Exception\DuplicateKey;
use FOG\Items\Architecture;
use FOG\Items\Image;
use FOG\Items\TaskType;
use FOG\Managers\ImageManager;
use FOG\Managers\ImageManifestFileManager;
use FOG\Router\HTTPResponseCodes;

/**
 * An edition is an image with a name, an owner and an index, and no files.
 *
 * The owner is the image with the folder of `image.wim`. It keeps everything
 * that belongs to the folder. An edition has no storage group, and its path is
 * a folder that never exists: code that misses the edition rule then finds no
 * files, and never the files of another image.
 *
 * An edition is current while its generation is that of its owner. A new file
 * can have another Windows edition at the same number, so an admin must choose
 * the index again.
 *
 * A task of an edition names the owner in `imageID`, and keeps the index, its
 * size and the generation of the file (forTask()). What a person sees of that
 * task is the edition (shownImage()).
 *
 * A refusal is an \Exception with code 404, 409 or 400, as in WimImport. A
 * refusal of a task is a DeployRefused with code 400.
 *
 * @category WimEdition
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class WimEdition extends FOGBase
{
    /**
     * The start of the path of an edition. 16 random hex digits follow.
     *
     * @var string
     */
    const PATH = 'wim-edition-';
    /**
     * What a new edition copies from its owner.
     *
     * @var string[]
     */
    const COPIED = [
        'osID',
        'imageTypeID',
        'imagePartitionTypeID',
        'archID',
        'format',
        'compress',
        'wimCompress',
        'wimRecovery',
        'wimFastStartupOff',
        'engine'
    ];
    /**
     * What an edit of an edition cannot change. `engine` has its own refusal.
     *
     * @var string[]
     */
    const FIXED = [
        'path',
        'osID',
        'imageTypeID',
        'imagePartitionTypeID',
        'archID',
        'format',
        'compress',
        'wimCompress',
        'wimRecovery',
        'wimFastStartupOff',
        'toReplicate',
        'allowRemotePull',
        'archiveKeep'
    ];
    /**
     * The fields of a task that keep its edition, and what they hold on every
     * other task.
     *
     * @var array
     */
    const TASK_FIELDS = [
        'wimIndex' => 0,
        'wimAppliedBytes' => 0,
        'wimGeneration' => 0,
        'wimEditionID' => null
    ];
    /**
     * shownImageID() for a query on `tasks`.
     *
     * @var string
     */
    const SHOWN_IMAGE_SQL = 'IF(`tasks`.`taskWimIndex` > 0, `tasks`.`taskWimEditionID`, `tasks`.`taskImageID`)';

    /**
     * The name of the edition that stands in for the image that holds its
     * file: image ID => [name, ID of the edition]. A service handles many tasks
     * in one process, so a task that is not of an edition removes it again.
     *
     * @var array<int, array{0: string, 1: int}>
     */
    private static $_shown = [];

    /**
     * Does this image use the WIM file of another image?
     *
     * @param object $Image The image.
     *
     * @return bool
     */
    public static function isEdition($Image): bool
    {
        return (int)$Image->get('wimSourceID') > 0;
    }
    /**
     * Why an edition cannot be used where FOG needs an image with files.
     *
     * @param object $Image The edition.
     *
     * @return string
     */
    public static function filesRefusal($Image): string
    {
        return DeployPolicy::scopedText(
            sprintf(
                _('Image %s uses the WIM file of another image, so only a unicast deploy can use it.'),
                (string)$Image->get('name')
            ),
            _('The image uses the WIM file of another image, so only a unicast deploy can use it.'),
            ['image' => (int)$Image->get('id')]
        );
    }
    /**
     * What a unicast deploy of an image puts in its task.
     *
     * The task names the image that holds the files, so the readers of the
     * path, the generation, the storage groups and the verification need no
     * edition rule. A text for a person names the edition: shownImage() and
     * shownName().
     *
     * @param Image $Image The image that a person picked.
     *
     * @throws DeployRefused code 400, when an edition cannot be deployed
     *
     * @return array 'image', the image that holds the files, and TASK_FIELDS
     */
    public static function forTask(Image $Image): array
    {
        if (!self::isEdition($Image)) {
            unset(self::$_shown[(int)$Image->get('id')]);
            return ['image' => $Image] + self::TASK_FIELDS;
        }
        $name = (string)$Image->get('name');
        if (!$Image->get('isEnabled')) {
            throw self::_refuseTask(_('Image is not enabled'));
        }
        $Owner = new Image((int)$Image->get('wimSourceID'));
        if (!$Owner->isValid() || !$Owner->get('isEnabled')) {
            throw self::_refuseTask(
                sprintf(_('The image that holds the WIM file of %s is missing or not enabled.'), $name)
            );
        }
        if (!self::_hasFile($Owner)) {
            throw self::_refuseTask(
                sprintf(_('The image that holds the WIM file of %s has no imported file.'), $name)
            );
        }
        // An index of 0 would make a task of the owner.
        if ((int)$Image->get('wimIndex') < 1
            || (int)$Image->get('generation') !== (int)$Owner->get('generation')
        ) {
            throw self::_refuseTask(
                sprintf(
                    _('The WIM file changed after %s chose its edition. Choose the edition again on the WIM File tab of this image.'),
                    $name
                )
            );
        }
        self::$_shown[(int)$Owner->get('id')] = [$name, (int)$Image->get('id')];
        return [
            'image' => $Owner,
            'wimIndex' => (int)$Image->get('wimIndex'),
            'wimAppliedBytes' => (int)$Image->get('wimAppliedBytes'),
            'wimGeneration' => (int)$Owner->get('generation'),
            'wimEditionID' => (int)$Image->get('id')
        ];
    }
    /**
     * Why a stored task of an edition cannot run.
     *
     * @param object $Task  The task.
     * @param object $Image The image of the task, which holds the file.
     *
     * @return string empty when it can, and for every other task
     */
    public static function taskRefusal($Task, $Image): string
    {
        if (!self::isTask($Task)) {
            return '';
        }
        // The texts after this one name the edition.
        $Edition = self::shownImage($Task);
        // As for every image: one that is disabled after the task was made.
        if ($Edition->isValid() && !$Edition->get('isEnabled')) {
            return _('Image is not enabled');
        }
        if (self::_hasFile($Image)
            && (int)$Image->get('generation') === (int)$Task->get('wimGeneration')
        ) {
            return '';
        }
        return _('The WIM file changed after this task was created. Create the task again.');
    }
    /**
     * Is this a task of an edition?
     *
     * Not wimEditionID: the foreign key clears that one when the edition is
     * deleted.
     *
     * @param object $Task The task.
     *
     * @return bool
     */
    public static function isTask($Task): bool
    {
        return (int)$Task->get('wimIndex') > 0;
    }
    /**
     * Refuses a type that a task of an edition cannot have.
     *
     * Its imageID names the image that holds the file, so a capture would
     * overwrite that file.
     *
     * @param object   $Task     The task.
     * @param TaskType $TaskType The type that it would get.
     *
     * @throws DeployRefused code 400
     *
     * @return void
     */
    public static function assertTaskType($Task, TaskType $TaskType): void
    {
        if (self::isTask($Task) && !self::isUnicastDeploy($TaskType)) {
            throw self::_refuseTask(
                sprintf(
                    _('This task deploys one edition of a WIM file. Its type cannot change to %s.'),
                    (string)$TaskType->get('name')
                )
            );
        }
    }
    /**
     * Can a task of this type apply an edition?
     *
     * @param TaskType $TaskType The type.
     *
     * @return bool
     */
    public static function isUnicastDeploy(TaskType $TaskType): bool
    {
        return $TaskType->isDeploy() && !$TaskType->isMulticast();
    }
    /**
     * The image that a person sees for a task.
     *
     * Never the image that holds the file: the user may not be allowed to see
     * it. It is not valid when the edition is deleted.
     *
     * @param object $Task The task.
     *
     * @return object an Image
     */
    public static function shownImage($Task)
    {
        $imageID = (int)$Task->get('imageID');
        if (!self::isTask($Task)) {
            unset(self::$_shown[$imageID]);
            return $Task->getImage();
        }
        $Image = new Image((int)$Task->get('wimEditionID'));
        self::$_shown[$imageID] = [(string)$Image->get('name'), (int)$Image->get('id')];
        return $Image;
    }
    /**
     * The ID of shownImage(), as the task holds it.
     *
     * @param object $Task The task.
     *
     * @return mixed NULL when the edition is deleted
     */
    public static function shownImageID($Task)
    {
        return $Task->get(self::isTask($Task) ? 'wimEditionID' : 'imageID');
    }
    /**
     * The name of an image for a text that a person reads.
     *
     * The deploy policy and the storage rules know only the image that holds
     * the files. This gives the name that forTask() or shownImage() put in its
     * place, empty when the edition is deleted.
     *
     * @param int         $imageID The image that holds the files.
     * @param string|null $name    Its own name, when the caller has it.
     *
     * @return string
     */
    public static function shownName(int $imageID, ?string $name = null): string
    {
        return self::$_shown[$imageID][0] ?? $name ?? (string)(new Image($imageID))->get('name');
    }
    /**
     * The ID of the image that shownName() names, to ask whether the user may
     * see it.
     *
     * @param int $imageID The image that holds the files.
     *
     * @return int 0 when the edition is deleted
     */
    public static function shownID(int $imageID): int
    {
        return self::$_shown[$imageID][1] ?? $imageID;
    }
    /**
     * Does this image hold an imported WIM file?
     *
     * @param object $Image The image.
     *
     * @return bool
     */
    private static function _hasFile($Image): bool
    {
        return ImagingEngine::WIM === $Image->get('engine')
            && (int)$Image->get('wimAppliedBytes') > 0;
    }
    /**
     * Is the index of this edition chosen from the file that the owner has now?
     *
     * @param Image $Edition The edition.
     *
     * @return bool
     */
    public static function isCurrent(Image $Edition): bool
    {
        $owner = self::$DB->link()->prepare(
            'SELECT `imageGeneration` FROM `images` WHERE `imageID` = ?'
        );
        $owner->execute([(int)$Edition->get('wimSourceID')]);
        $generation = $owner->fetchColumn();
        $owner->closeCursor();
        return false !== $generation && (int)$generation === (int)$Edition->get('generation');
    }
    /**
     * The owner of an edition, when the user may see it.
     *
     * @param Image $Edition The edition.
     *
     * @return int 0 when the owner is out of scope
     */
    public static function visibleOwnerID(Image $Edition): int
    {
        $ownerID = (int)$Edition->get('wimSourceID');
        return $ownerID > 0 && Authorization::objectInScope('image', $ownerID) ? $ownerID : 0;
    }
    /**
     * The owner of an edition, for work with its file.
     *
     * @param Image $Edition The edition.
     *
     * @throws \Exception as for a missing image, when the user may not see it
     *
     * @return int
     */
    public static function requireOwnerID(Image $Edition): int
    {
        $ownerID = self::visibleOwnerID($Edition);
        if ($ownerID < 1) {
            throw self::_missing();
        }
        return $ownerID;
    }
    /**
     * The editions of an owner, also those that the user may not see.
     *
     * @param Image $Owner The owner.
     *
     * @return array[] rows of 'id', 'name', 'index' and 'current'
     */
    public static function editionsOf(Image $Owner): array
    {
        $query = self::$DB->link()->prepare(
            'SELECT `imageID`, `imageName`, `imageWimIndex`, `imageGeneration` FROM `images`'
            . ' WHERE `imageWimSourceID` = ? ORDER BY `imageName`'
        );
        $query->execute([(int)$Owner->get('id')]);
        $rows = [];
        foreach ($query->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => (int)$row['imageID'],
                'name' => (string)$row['imageName'],
                'index' => (int)$row['imageWimIndex'],
                'current' => (int)$row['imageGeneration'] === (int)$Owner->get('generation')
            ];
        }
        return $rows;
    }
    /**
     * The images that a user must see to give one of these to a host.
     *
     * One plain statement, not through Route, so that a scope hides no row.
     *
     * @param array $imageIDs The images.
     *
     * @return int[] the editions in the list and their owners; empty when
     *               there is no edition
     */
    public static function scopeImageIDs(array $imageIDs): array
    {
        $rows = self::_rowsOf(
            'SELECT `imageID`, `imageWimSourceID` FROM `images`'
            . ' WHERE `imageWimSourceID` IS NOT NULL AND `imageID` IN (%s)',
            $imageIDs
        );
        $ids = [];
        foreach ($rows as list($editionID, $ownerID)) {
            $ids[] = (int)$editionID;
            $ids[] = (int)$ownerID;
        }
        return array_values(array_unique($ids));
    }
    /**
     * Runs one plain statement about a list of images.
     *
     * @param string $sql      The statement, with %s for the list.
     * @param array  $imageIDs The images.
     *
     * @return array[] numbered rows; empty for an empty list
     */
    private static function _rowsOf(string $sql, array $imageIDs): array
    {
        $imageIDs = array_values(array_unique(self::positiveIntIds($imageIDs)));
        if (count($imageIDs) < 1) {
            return [];
        }
        $query = self::$DB->link()->prepare(
            sprintf($sql, implode(',', array_fill(0, count($imageIDs), '?')))
        );
        $query->execute($imageIDs);
        return $query->fetchAll(\PDO::FETCH_NUM);
    }
    /**
     * Ends a page request that would give a host an image out of scope.
     *
     * The page check of a form that posts an image for a host: the image
     * itself, and the owner of an edition.
     *
     * @param int $imageID The image.
     *
     * @return void
     */
    public static function requirePageMayGive(int $imageID): void
    {
        Authorization::requirePageObjectScope('image', $imageID);
        self::requirePageMayDeploy([$imageID]);
    }
    /**
     * Ends a page request that would deploy an edition out of scope.
     *
     * An edition and its owner must both be in scope. An image that is not an
     * edition is not checked here.
     *
     * @param int[] $imageIDs The images of the hosts, or the picked one.
     *
     * @return void
     */
    public static function requirePageMayDeploy(array $imageIDs): void
    {
        Authorization::requirePageObjectScopeMass('image', self::scopeImageIDs($imageIDs));
    }
    /**
     * May the user give this image to a host, or deploy it?
     *
     * Only the rule for an edition: its owner must be in scope too. An image
     * that is not an edition gives true, so the caller keeps its own check.
     *
     * @param int      $imageID The image.
     * @param int|null $userID  The user to ask as. Null is the acting user.
     *
     * @return bool
     */
    public static function mayGive(int $imageID, ?int $userID = null): bool
    {
        foreach (self::scopeImageIDs([$imageID]) as $id) {
            if (!Authorization::objectInScope('image', $id, $userID)) {
                return false;
            }
        }
        return true;
    }
    /**
     * Refuses to delete an image that holds the WIM file of others.
     *
     * An edition that the same request deletes does not count (#3730). One
     * that the user may not see still counts, because the user could not
     * delete it alone. One plain statement, not through Route, so that a scope
     * hides no edition. The text names the image that holds the file, and
     * only counts the editions.
     *
     * @param array $imageIDs The images about to be deleted.
     *
     * @throws \Exception code 409
     *
     * @return void
     */
    public static function assertNoEditions(array $imageIDs): void
    {
        $rows = self::_rowsOf(
            'SELECT `e`.`imageID`, `o`.`imageID`, `o`.`imageName` FROM `images` `e`'
            . ' INNER JOIN `images` `o` ON `o`.`imageID` = `e`.`imageWimSourceID`'
            . ' WHERE `e`.`imageWimSourceID` IN (%s) ORDER BY `o`.`imageID`',
            $imageIDs
        );
        $deleted = self::positiveIntIds($imageIDs);
        $rows = array_values(array_filter($rows, static function (array $row) use ($deleted) {
            return !in_array((int)$row[0], $deleted, true)
                || !Authorization::objectInScope('image', (int)$row[0]);
        }));
        if (count($rows) < 1) {
            return;
        }
        // The text is about the first image that cannot go.
        list(, $ownerID, $name) = $rows[0];
        $count = count(array_keys(array_column($rows, 1), $ownerID));
        throw self::_refuse(
            sprintf(
                ngettext(
                    '%1$d image uses the WIM file of image %2$s. Delete it first.',
                    '%1$d images use the WIM file of image %2$s. Delete them first.',
                    $count
                ),
                $count,
                (string)$name
            )
        );
    }
    /**
     * The editions in these rows whose owner is in them too.
     *
     * @param array[] $rows Rows of the images table.
     *
     * @return int[] their IDs
     */
    public static function editionRows(array $rows): array
    {
        $ownerIDs = array_column($rows, 'imageWimSourceID', 'imageID');
        return array_keys(array_filter($ownerIDs, static function ($ownerID) use ($ownerIDs) {
            return null !== $ownerID && array_key_exists((int)$ownerID, $ownerIDs);
        }));
    }
    /**
     * Refuses a storage group for an edition.
     *
     * @param array $imageIDs The images that would get one.
     *
     * @throws \InvalidArgumentException code 400
     *
     * @return void
     */
    public static function assertNoStorageGroup(array $imageIDs): void
    {
        $rows = self::_rowsOf(
            'SELECT `imageName` FROM `images`'
            . ' WHERE `imageWimSourceID` IS NOT NULL AND `imageID` IN (%s) ORDER BY `imageID` LIMIT 1',
            $imageIDs
        );
        if (count($rows) < 1) {
            return;
        }
        throw new \InvalidArgumentException(
            sprintf(
                _('Image %s uses the WIM file of another image, so it cannot have a storage group.'),
                (string)$rows[0][0]
            ),
            HTTPResponseCodes::HTTP_BAD_REQUEST
        );
    }
    /**
     * Refuses an edition as the local image of a remote pull link.
     *
     * A pull writes files to the folder of its image, and an edition has none.
     *
     * @param int $imageID The image that would get the link.
     *
     * @throws \InvalidArgumentException code 400
     *
     * @return void
     */
    public static function assertNotPulled(int $imageID): void
    {
        $Image = new Image($imageID);
        if (self::isEdition($Image)) {
            throw new \InvalidArgumentException(
                sprintf(
                    _('Image %s uses the WIM file of another image, so it cannot be pulled from another FOG server.'),
                    (string)$Image->get('name')
                ),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
    }
    /**
     * Why an image cannot have this name. A used name is not checked here.
     *
     * @param string $name The name.
     *
     * @return string empty when it can
     */
    public static function nameRefusal(string $name): string
    {
        $name = trim($name);
        if ('' === $name) {
            return _('An image name is required');
        }
        // The column cuts a longer name without an error.
        if (mb_strlen($name) > ImageGenerations::NAME_MAX) {
            return sprintf(_('The image name must be 1 to %d characters.'), ImageGenerations::NAME_MAX);
        }
        // As in Image::save().
        if (SyncPathRules::hasControlChar($name)) {
            return sprintf(_('The image name %s has a control character.'), addcslashes($name, "\0..\37\177"));
        }
        return '';
    }
    /**
     * Makes a new image of one index of the WIM file of an owner.
     *
     * The caller checks the permissions and the object scope of the owner.
     *
     * @param int         $ownerID The image that holds the file.
     * @param string      $name    The name of the new image.
     * @param int         $index   The index in the file.
     * @param string|null $fileId  As WimImport::import().
     *
     * @throws \Exception
     *
     * @return int the ID of the new image
     */
    public static function create(int $ownerID, string $name, int $index, ?string $fileId = null): int
    {
        return WimImport::guard(static function () use ($ownerID, $name, $index, $fileId) {
            return self::_create($ownerID, trim($name), $index, $fileId);
        });
    }
    /**
     * The body of create().
     *
     * @param int         $ownerID The image that holds the file.
     * @param string      $name    The name of the new image.
     * @param int         $index   The index in the file.
     * @param string|null $fileId  As create().
     *
     * @throws \Exception
     *
     * @return int as create()
     */
    private static function _create(int $ownerID, string $name, int $index, ?string $fileId): int
    {
        $refusal = self::nameRefusal($name);
        if ('' !== $refusal) {
            throw new \Exception($refusal, HTTPResponseCodes::HTTP_BAD_REQUEST);
        }
        $used = _('An image already exists with this name!');
        if ((new ImageManager())->exists($name)) {
            throw self::_refuse($used);
        }
        list($Owner, $picked) = self::_pick($ownerID, $name, $index, $fileId);
        $Image = (new Image())
            ->set('name', $name)
            ->set('path', self::PATH . bin2hex(random_bytes(8)))
            ->set('isEnabled', 1)
            ->set('toReplicate', 0)
            ->set('allowRemotePull', 0)
            ->set('wimSourceID', $ownerID)
            ->set('wimIndex', $picked['index'])
            ->set('wimAppliedBytes', $picked['appliedBytes'])
            ->set('generation', (int)$Owner->get('generation'))
            ->plainInsert();
        foreach (self::COPIED as $field) {
            $Image->set($field, $Owner->get($field));
        }
        return self::$DB->transaction(static function () use ($Owner, $Image, $used) {
            self::_lockUnchanged($Owner);
            try {
                $saved = $Image->save();
            } catch (DuplicateKey $e) {
                // Another request took the name after the check above.
                throw self::_refuse($used);
            }
            if (!$saved) {
                throw new \RuntimeException('WIM edition: the image was not saved');
            }
            return (int)$Image->get('id');
        });
    }
    /**
     * Stores another index for an edition, and makes it current.
     *
     * The caller checks the permission and the object scope of the edition.
     *
     * @param int         $editionID The edition.
     * @param int         $index     The index in the file of the owner.
     * @param string|null $fileId    As WimImport::import().
     *
     * @throws \Exception
     *
     * @return array ['index', 'name', 'appliedBytes', 'generation']
     */
    public static function choose(int $editionID, int $index, ?string $fileId = null): array
    {
        return WimImport::guard(static function () use ($editionID, $index, $fileId) {
            $Edition = new Image($editionID);
            list($Owner, $picked) = self::_pick(
                self::requireOwnerID($Edition),
                (string)$Edition->get('name'),
                $index,
                $fileId
            );
            $generation = (int)$Owner->get('generation');
            self::$DB->transaction(static function () use ($Owner, $editionID, $picked, $generation) {
                self::_lockUnchanged($Owner, $editionID);
                // Read under the lock: save() writes only what differs from
                // the row that was read, and two choices must not mix.
                $Edition = new Image($editionID);
                if (!$Edition->isValid()) {
                    throw self::_missing();
                }
                $saved = $Edition
                    ->set('wimIndex', $picked['index'])
                    ->set('wimAppliedBytes', $picked['appliedBytes'])
                    ->set('generation', $generation)
                    ->save();
                if (!$saved) {
                    throw new \RuntimeException('WIM edition: the image was not saved');
                }
            });
            return [
                'index' => $picked['index'],
                'name' => $picked['name'],
                'appliedBytes' => $picked['appliedBytes'],
                'generation' => $generation
            ];
        });
    }
    /**
     * The audit row of a new edition, one shape for the page and the API.
     *
     * @param int    $imageID The new image.
     * @param string $name    Its name.
     * @param int    $index   Its index.
     *
     * @return array
     */
    public static function auditRow(int $imageID, string $name, int $index): array
    {
        return [
            'type' => Audit::IMAGE_WIM_EDITION_CREATED,
            'subjectType' => 'image',
            'subjectID' => $imageID,
            'subjectLabel' => $name,
            'permission' => 'image.create',
            'outcome' => Audit::ALLOWED,
            'renderable' => 1,
            'text' => sprintf('index %d', $index)
        ];
    }
    /**
     * The owner and one index of its file, when an edition can use both.
     *
     * @param int         $ownerID The image that holds the file.
     * @param string      $name    The name of the edition, for a text. The
     *                             user may not be allowed to see the owner.
     * @param int         $index   The index in the file.
     * @param string|null $fileId  As WimImport::import().
     *
     * @throws \Exception
     *
     * @return array [Image, a row of WimFile::parse()]
     */
    private static function _pick(int $ownerID, string $name, int $index, ?string $fileId): array
    {
        $Owner = WimImport::image($ownerID);
        if (self::isEdition($Owner)) {
            throw self::_refuse(
                _('This image uses the WIM file of another image. Create the edition from that image.')
            );
        }
        $imported = (int)$Owner->get('wimAppliedBytes');
        if ($imported < 1) {
            throw self::_refuse(
                sprintf(_('The image that holds the WIM file of %s has no imported file.'), $name)
            );
        }
        $file = WimImport::read($ownerID);
        // $Owner was read before the file, and _lockUnchanged() compares its
        // generation again.
        $manifest = (new ImageManifestFileManager())->forGeneration($ownerID, (int)$Owner->get('generation'));
        $sizes = array_column($file['editions'], 'appliedBytes', 'index');
        $sameEdition = $imported === ($sizes[(int)$Owner->get('wimIndex')] ?? null);
        // The normal state of the first minutes after an import (#3730).
        if ([] === $manifest && $sameEdition && WimImport::isImportedFile($Owner, $file['fileId'])) {
            throw self::_refuse(_('FOG has not verified the imported file yet. Try again in a few minutes.'));
        }
        if (!$sameEdition || $file['fileBytes'] !== ($manifest[WimImport::FILE]['size'] ?? null)) {
            throw self::_refuse(
                _('image.wim is not the file that was imported and verified. Import it and wait for the verification.')
            );
        }
        // After the check above: a file that is not imported needs an import,
        // and a new Read file would not help.
        WimImport::assertSameFile($fileId, $file['fileId']);
        $picked = WimImport::edition($file['editions'], $index);
        if ((int)Architecture::idFromName($picked['arch']) !== (int)$Owner->get('archID')) {
            throw self::_refuse(
                sprintf(_('Index %d is for another processor architecture than this image.'), $index)
            );
        }
        return [$Owner, $picked];
    }
    /**
     * Locks the owner, and refuses when its file changed since it was read.
     *
     * Call it in a transaction, before any other read. The edition is locked
     * in the same statement, so that all writers lock in one order.
     *
     * It refuses an owner whose engine FOG changes too: its file goes (#3643).
     *
     * @param Image $Owner     The owner, read before its file.
     * @param int   $editionID An edition that this transaction changes.
     *
     * @throws \Exception
     *
     * @return void
     */
    private static function _lockUnchanged(Image $Owner, int $editionID = 0): void
    {
        $ownerID = (int)$Owner->get('id');
        $ids = $editionID > 0 ? [$ownerID, $editionID] : [$ownerID];
        // Not on link(): fetch() sees an error after the first row (#4671).
        $rows = self::$DB->query(
            'SELECT `imageID`, `imageGeneration`, `imageDataState` FROM `images` WHERE `imageID` IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY `imageID` FOR UPDATE',
            [],
            array_combine(range(1, count($ids)), $ids)
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $stored = array_column((array)$rows, null, 'imageID')[$ownerID] ?? null;
        $refusal = null === $stored ? '' : ImagingEngine::stateRefusal($stored['imageDataState']);
        if ('' !== $refusal) {
            throw self::_refuse($refusal);
        }
        if (null === $stored || (int)$Owner->get('generation') !== (int)$stored['imageGeneration']) {
            throw self::_refuse(_('The WIM file changed while FOG read it. Try again.'));
        }
    }
    /**
     * The answer for an image that is not there, or that the user may not see.
     *
     * @return \Exception
     */
    private static function _missing(): \Exception
    {
        return new \Exception(_('No such image.'), HTTPResponseCodes::HTTP_NOT_FOUND);
    }
    /**
     * A refusal of a task.
     *
     * @param string $text The text for the user.
     *
     * @return DeployRefused
     */
    private static function _refuseTask(string $text): DeployRefused
    {
        return new DeployRefused($text, HTTPResponseCodes::HTTP_BAD_REQUEST);
    }
    /**
     * A refusal: the images or the file are not ready.
     *
     * @param string $text The text for the admin.
     *
     * @return \Exception
     */
    private static function _refuse(string $text): \Exception
    {
        return new \Exception($text, HTTPResponseCodes::HTTP_CONFLICT);
    }
}
