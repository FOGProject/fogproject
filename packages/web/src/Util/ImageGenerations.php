<?php
/**
 * List, delete and restore the archived generations of an image.
 *
 * PHP version 7.4+
 *
 * @category ImageGenerations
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
use FOG\Exception\DuplicateKey;
use FOG\Items\Image;
use FOG\Items\ImageRestore;
use FOG\Items\StorageNode;
use FOG\Managers\ImageArchiveManager;
use FOG\Managers\ImageManager;
use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\ImageRestoreManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Util\ImagingEngine;

/**
 * The request side of the archive tier (#2331, S3).
 *
 * The REST routes (Route::imagegenerations() and its two siblings) and the
 * page subs (ImageManagement::generationsPost() and its two siblings) both
 * call this class, so the two surfaces cannot answer differently. The
 * caller has checked the permission and the scope of the image, and passes
 * a loaded Image. A refusal is an \Exception whose code is the HTTP status
 * (404 or 409). Nothing here touches an archive file: the service does the
 * work on its next pass (S2 deletes a `deleting` generation, S3's rebuild
 * works a `queued` restore).
 *
 * @category ImageGenerations
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageGenerations extends FOGBase
{
    /**
     * The widest an image name is: images.imageName is varchar(40).
     *
     * @var int
     */
    const NAME_MAX = 40;
    /**
     * The widest a generation label is: imageArchive.iaLabel is varchar(255).
     *
     * @var int
     */
    const LABEL_MAX = 255;
    /**
     * How many older generations this image keeps (S5).
     *
     * The image's own number when it has one, else the global
     * IMAGEARCHIVEGENERATIONS setting. 0 means history is off for the image.
     *
     * @param Image|int $image The image, or its id.
     *
     * @return int
     */
    public static function keepFor($image)
    {
        if (!is_object($image)) {
            $image = new Image((int)$image);
        }
        if (!self::inherits($image)) {
            return (int)$image->get('archiveKeep');
        }
        return (int)self::getSetting('IMAGEARCHIVEGENERATIONS');
    }
    /**
     * Does this image take the global keep number?
     *
     * True when its own archiveKeep is NULL or blank. A 0 is a value, not
     * blank.
     *
     * @param Image $image The image.
     *
     * @return bool
     */
    public static function inherits($image)
    {
        $own = $image->get('archiveKeep');
        return null === $own || '' === trim((string)$own);
    }
    /**
     * The audit row of a restore request.
     *
     * @param int    $imageID    The source image.
     * @param string $name       The name of the image.
     * @param int    $generation The generation.
     *
     * @return array
     */
    public static function restoreAuditRow($imageID, $name, $generation)
    {
        return [
            'type' => Audit::IMAGE_GENERATION_RESTORE_REQUESTED,
            'subjectType' => 'image',
            'subjectID' => (int)$imageID,
            'subjectLabel' => (string)$name,
            'permission' => 'image.create',
            'outcome' => Audit::ALLOWED,
            'renderable' => 1,
            'text' => sprintf('generation %d', (int)$generation)
        ];
    }
    /**
     * The audit row of a delete request.
     *
     * @param int    $imageID    The image.
     * @param string $name       The name of the image.
     * @param int    $generation The generation.
     *
     * @return array
     */
    public static function deleteAuditRow($imageID, $name, $generation)
    {
        return [
            'type' => Audit::IMAGE_GENERATION_DELETE_REQUESTED,
            'subjectType' => 'image',
            'subjectID' => (int)$imageID,
            'subjectLabel' => (string)$name,
            'permission' => 'image.delete',
            'outcome' => Audit::ALLOWED,
            'renderable' => 1,
            'text' => sprintf('generation %d', (int)$generation)
        ];
    }
    /**
     * The audit row of a protect or label request.
     *
     * @param int    $imageID    The image.
     * @param string $name       The name of the image.
     * @param int    $generation The generation.
     *
     * @return array
     */
    public static function updateAuditRow($imageID, $name, $generation)
    {
        return [
            'type' => Audit::IMAGE_GENERATION_UPDATE_REQUESTED,
            'subjectType' => 'image',
            'subjectID' => (int)$imageID,
            'subjectLabel' => (string)$name,
            'permission' => 'image.edit',
            'outcome' => Audit::ALLOWED,
            'renderable' => 1,
            'text' => sprintf('generation %d', (int)$generation)
        ];
    }
    /**
     * The generations and the restore requests of one image.
     *
     * `checked` on a generation is `manifest` when it has imageManifestFiles
     * rows, else `ingest` (a database read only). On the main server the node
     * service writes the missing rows from the archive (#3525), so `ingest`
     * stays only where it cannot. `restoreSize` is the free
     * space a restore needs on the storage node (S6): the manifest's sizes
     * plus the margin the rebuild checks (ImageArchiveStore::withMargin()),
     * formatted; '' when there is no manifest, so no size is known here.
     *
     * @param int $imageID The image.
     *
     * @return array ['generations' => [...], 'restores' => [...]]
     */
    public static function listFor($imageID)
    {
        $manifests = new ImageManifestFileManager();
        $generations = [];
        foreach ((new ImageArchiveManager())->forImage((int)$imageID) as $row) {
            $size = $manifests->generationSize((int)$imageID, $row['generation']);
            $generations[] = [
                'generation' => $row['generation'],
                'state' => $row['state'],
                'bytes' => $row['bytes'],
                'size' => self::formatByteSize($row['bytes']),
                'created' => $row['created'],
                'protected' => $row['protected'],
                'label' => $row['label'],
                'checked' => null === $size ? 'ingest' : 'manifest',
                'restoreSize' => null === $size
                    ? ''
                    : self::formatByteSize(ImageArchiveStore::withMargin($size))
            ];
        }
        return [
            'generations' => $generations,
            'restores' => (new ImageRestoreManager())->forImage((int)$imageID)
        ];
    }
    /**
     * Asks S2 to delete one generation.
     *
     * 404 when the generation has no row. 409 while it is `pending`, or a
     * restore of it is `queued`, `running` or `placing`. A generation that is
     * `deleting` already answers the same as a new request. Otherwise it is
     * set to `deleting`.
     *
     * @param int $imageID    The image.
     * @param int $generation The generation.
     *
     * @throws \Exception 404 or 409
     *
     * @return array ['title' => .., 'msg' => ..] for the 202
     */
    public static function requestDelete($imageID, $generation)
    {
        $archives = new ImageArchiveManager();
        $row = self::_archiveRow($archives, $imageID, $generation);
        $answer = [
            'title' => _('Delete Generation'),
            'msg' => sprintf(
                _('Deletion of generation %d requested.'),
                (int)$generation
            )
        ];
        if ('deleting' === $row['state']) {
            return $answer;
        }
        if ('pending' === $row['state']) {
            throw new \Exception(
                _('This generation is still being archived.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        // The statement re-checks the state and the restores, so a rival
        // between the reads above and this write still cannot win.
        if (!$archives->markDeleting((int)$imageID, (int)$generation)) {
            // Read the row again: a protect may have landed first.
            $now = self::_findArchiveRow($archives, $imageID, $generation);
            if (null !== $now && $now['protected']) {
                throw new \Exception(
                    _('Protected: remove the protection first'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            throw new \Exception(
                _('A restore of this generation is queued or running.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        return $answer;
    }
    /**
     * Protects or unprotects a generation, or names it (S5).
     *
     * 400 when neither key is given, `protected` is not a boolean, or the
     * label has a control character or is over 255 characters. 404 when the
     * generation has no row. 409 when it is `pending` or `deleting`. The
     * write is one statement on the state, so a trim that marked the row
     * `deleting` first wins and this answers 409.
     *
     * @param int   $imageID    The image.
     * @param int   $generation The generation.
     * @param array $body       ['protected' => bool?, 'label' => string?]
     *
     * @throws \Exception 400, 404 or 409
     *
     * @return array the updated generation row, as forImage() lists it
     */
    public static function requestUpdate($imageID, $generation, array $body)
    {
        $protected = null;
        $label = null;
        if (array_key_exists('protected', $body)) {
            // Only a JSON boolean, or the form strings the page posts. A
            // null or "" is refused, not read as false: it would unprotect.
            $raw = $body['protected'];
            if (is_bool($raw)) {
                $protected = $raw;
            } elseif (in_array($raw, ['1', 'true'], true)) {
                $protected = true;
            } elseif (in_array($raw, ['0', 'false'], true)) {
                $protected = false;
            } else {
                throw new \Exception(
                    _('protected must be true or false.'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
        }
        if (array_key_exists('label', $body)) {
            if (!is_string($body['label'])) {
                throw new \Exception(
                    _('The label must be text.'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
            $label = trim($body['label']);
            if (preg_match('/[\x00-\x1f\x7f]/', $label)
                || mb_strlen($label) > self::LABEL_MAX
            ) {
                throw new \Exception(
                    sprintf(
                        _('The label has a control character or is over %d characters.'),
                        self::LABEL_MAX
                    ),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
        }
        if (null === $protected && null === $label) {
            throw new \Exception(
                _('Give protected, label, or both.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        $archives = new ImageArchiveManager();
        self::_archiveRow($archives, $imageID, $generation);
        if (!$archives->setPolicy((int)$imageID, (int)$generation, $protected, $label)) {
            // Nothing changed: the row went to `pending`/`deleting` first, or
            // it already held these values.
            $now = self::_archiveRow($archives, $imageID, $generation);
            if (!in_array($now['state'], ['archived', 'broken'], true)) {
                throw new \Exception(
                    _('This generation is being archived or deleted.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
        }
        return self::_archiveRow($archives, $imageID, $generation);
    }
    /**
     * Asks the service to restore one archived generation as a new image.
     *
     * The new image is disabled. The rebuild enables it only when every file
     * checks out. The archive must be on an enabled master node of one of the
     * image's storage groups. The new image keeps the primary group, and when
     * the archive is in another group that group holds the newest copy.
     *
     * @param Image $Image      The source image, loaded and valid.
     * @param int   $generation The generation.
     *
     * @throws \Exception 400, 404, 409 or 500
     *
     * @return array ['title', 'msg', 'restoreID', 'imageID'] for the 202
     */
    public static function requestRestore(Image $Image, $generation)
    {
        $imageID = (int)$Image->get('id');
        $row = self::_archiveRow(
            new ImageArchiveManager(),
            $imageID,
            $generation
        );
        if ('archived' !== $row['state']) {
            throw new \Exception(
                _('This generation is not archived.'),
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
        // Replication copies from the master of the group that holds the
        // newest copy, so the archive must be on an enabled master node of
        // one of the image's storage groups (#2961). The restored image
        // keeps the primary group; when the archive is in another group,
        // that group is flagged as the newest copy below.
        $primary = $Image->getPrimaryStorageGroup();
        $imageGroups = array_values(
            array_map('intval', (array)$Image->get('storagegroups'))
        );
        // The new image goes to the groups of this one (#4165). Checked before
        // the text below names a node.
        StoragePools::assertGroupsSeen(StoragePools::groupsAndMaster($imageID)[0]);
        $Node = new StorageNode($row['nodeID']);
        if (!$Node->isValid()
            || '1' !== (string)$Node->get('isMaster')
            || 1 !== (int)$Node->get('isEnabled')
            || !in_array((int)$Node->get('storagegroupID'), $imageGroups, true)
        ) {
            throw new \Exception(
                Authorization::objectInScope('storagenode', (int)$row['nodeID'])
                    ? sprintf(
                        _('The archive is on %s, which is not the master node of '
                        . 'one of this image\'s storage groups.'),
                        (string)$Node->get('name')
                    )
                    : _('The archive is not on the master node of one of this image\'s storage groups.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        $nodeGroupID = (int)$Node->get('storagegroupID');
        $suffix = sprintf(' (generation %d)', (int)$generation);
        $name = mb_substr(
            (string)$Image->get('name'),
            0,
            max(0, self::NAME_MAX - mb_strlen($suffix))
        ) . $suffix;
        // No trailing slash on the source path: `win10/` + `_gen3` would
        // name a folder inside the source image, not a sibling of it.
        $path = rtrim((string)$Image->get('path'), '/')
            . sprintf('_gen%d', (int)$generation);
        $manager = new ImageManager();
        if ($manager->exists($name)) {
            throw new \Exception(
                _('An image already exists with this name!'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        if (Image::pathInUse($path)) {
            throw new \Exception(
                _('The path requested is already in use by another image!'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        $groups = array_values(array_map('intval', (array)$Image->get('storagegroups')));
        // The rebuild and the replication write into that folder (#3781).
        $refusal = Image::deletedImageRefusal($path, Image::masterPlaces($groups), $path);
        if (null !== $refusal) {
            throw new \Exception($refusal, HTTPResponseCodes::HTTP_CONFLICT);
        }
        list($wimIndex, $wimAppliedBytes) = (new ImageArchiveManager())
            ->generationWim($imageID, (int)$generation, (int)$row['nodeID']);
        $New = (new Image())
            ->set('name', $name)
            ->set('description', $Image->get('description'))
            ->set('osID', $Image->get('osID'))
            ->set('path', $path)
            ->set('imageTypeID', $Image->get('imageTypeID'))
            ->set('engine', $Image->get('engine') ?: ImagingEngine::PARTCLONE)
            ->set('wimCompress', $Image->get('wimCompress') ?: ImagingEngine::WIM_COMPRESS_DEFAULT)
            ->set('cleanBootEntries', (int)$Image->get('cleanBootEntries'))
            ->set('wimRecovery', (int)$Image->get('wimRecovery'))
            ->set('wimFastStartupOff', (int)$Image->get('wimFastStartupOff'))
            ->set('wimIndex', $wimIndex)
            ->set('wimAppliedBytes', $wimAppliedBytes)
            ->set('imagePartitionTypeID', $Image->get('imagePartitionTypeID'))
            ->set('compress', $Image->get('compress'))
            ->set('format', $Image->get('format'))
            ->set('isEnabled', 0)
            ->addGroup($groups);
        // A plain INSERT: a duplicate name or path writes nothing and
        // throws, where the default would overwrite the row that has it.
        $New->plainInsert();
        $Restore = null;
        $changed = _('The image or the generation changed while the '
            . 'request ran. Nothing was restored.');
        // Every step from the image insert to the second read of the
        // generation runs in one rollback scope: any failure, a false return
        // or a throw (the storage group link, the primary group, the request
        // row's foreign key, the read), removes what this request wrote, so
        // no disabled image is left that nothing will ever fill.
        try {
            try {
                $saved = $New->save();
            } catch (DuplicateKey $e) {
                throw new \Exception(
                    _('Add image failed!') . ' ' . $e->sentence(),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            if (!$saved) {
                throw new \Exception(
                    _('Add image failed!'),
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                );
            }
            $newID = (int)$New->get('id');
            // A capture over this image archives its import, and needs the
            // index of it (#3619). Only an import: the architecture of the
            // restored image is not known here, and a recorded null lets
            // every host deploy the archive.
            if ($wimAppliedBytes > 0) {
                (new ImageArchiveManager())->recordCaptureSettings($New);
            }
            Image::setPrimaryGroup((int)$primary->get('id'), $newID);
            // The archive is in a group that is not the primary group: the
            // restored files are there, so that group holds the newest copy.
            // A failure rolls the image back with the rest.
            if ($nodeGroupID !== (int)$primary->get('id')
                && null === ImageSource::promote($newID, $nodeGroupID)
            ) {
                throw new \Exception(
                    _('Add image failed!'),
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                );
            }
            // The archive's files are already on the node: landed at once.
            if ($nodeGroupID !== (int)$primary->get('id')) {
                ImageSource::landed($newID, $nodeGroupID);
            }
            $Restore = (new ImageRestore())
                ->set('sourceImageID', $imageID)
                ->set('generation', (int)$generation)
                ->set('newImageID', $newID)
                ->set('state', 'queued')
                ->set('created', self::storageNow());
            if (!$Restore->save()) {
                throw new \Exception(
                    _('Add image failed!'),
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                );
            }
            // Read the generation again, now that the row exists. A delete
            // either sees the row (markDeleting() refuses while a restore is
            // queued) or this read sees `deleting`.
            $again = self::_findArchiveRow(
                new ImageArchiveManager(),
                $imageID,
                $generation
            );
            if (null === $again || 'archived' !== $again['state']) {
                throw new \Exception($changed, HTTPResponseCodes::HTTP_CONFLICT);
            }
            // After the save too (#3643): a request to change the engine
            // locks the image and then looks for an open restore, so one of
            // the two always sees the other.
            $refusal = Image::changingRefusal($imageID);
            if ('' !== $refusal) {
                throw new \Exception($refusal, HTTPResponseCodes::HTTP_CONFLICT);
            }
        } catch (\Throwable $e) {
            // \Throwable, not \Exception: a TypeError from a hook inside the
            // save must not skip the rollback. Each removal runs on its own,
            // so a failure in the first cannot skip the second.
            if (null !== $Restore && (int)$Restore->get('id') > 0) {
                try {
                    $Restore->destroy();
                } catch (\Throwable $ignored) {
                    // The image removal below still runs.
                }
            }
            if ((int)$New->get('id') > 0) {
                try {
                    $New->destroy();
                } catch (\Throwable $ignored) {
                    // Nothing more can be removed; the answer below stands.
                }
            }
            // A 400 (Image::save() refused the path) and a 409 keep their
            // own answer. Anything else is a 409 when the source image went
            // away meanwhile, else a 500.
            $code = (int)$e->getCode();
            if (HTTPResponseCodes::HTTP_BAD_REQUEST === $code
                || HTTPResponseCodes::HTTP_CONFLICT === $code
            ) {
                throw $e;
            }
            if (!(new Image($imageID))->isValid()) {
                throw new \Exception($changed, HTTPResponseCodes::HTTP_CONFLICT);
            }
            throw new \Exception(
                _('Add image failed!'),
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
            );
        }
        return [
            'title' => _('Restore Generation'),
            'msg' => sprintf(
                _('Restore of generation %d requested.'),
                (int)$generation
            ),
            'restoreID' => (int)$Restore->get('id'),
            'imageID' => $newID
        ];
    }
    /**
     * The archive row of one generation.
     *
     * @param ImageArchiveManager $archives   The manager.
     * @param int                 $imageID    The image.
     * @param int                 $generation The generation.
     *
     * @throws \Exception 404 when the generation has no row
     *
     * @return array a forImage() row
     */
    private static function _archiveRow(
        ImageArchiveManager $archives,
        $imageID,
        $generation
    ) {
        $row = self::_findArchiveRow($archives, $imageID, $generation);
        if (null === $row) {
            throw new \Exception(
                _('No such generation.'),
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
        return $row;
    }
    /**
     * The archive row of one generation, or null when it has none.
     *
     * @param ImageArchiveManager $archives   The manager.
     * @param int                 $imageID    The image.
     * @param int                 $generation The generation.
     *
     * @return array|null a forImage() row
     */
    private static function _findArchiveRow(
        ImageArchiveManager $archives,
        $imageID,
        $generation
    ) {
        foreach ($archives->forImage((int)$imageID) as $row) {
            if ($row['generation'] === (int)$generation) {
                return $row;
            }
        }
        return null;
    }
}
