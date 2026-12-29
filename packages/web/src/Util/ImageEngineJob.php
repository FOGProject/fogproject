<?php
/**
 * Deletes the files of an image and then changes its imaging engine (#3643).
 *
 * PHP version 7.4+
 *
 * @category ImageEngineJob
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Audit\Audit;
use FOG\Base\FOGBase;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Managers\ImageArchiveManager;
use FOG\Router\Route;
use FOG\Service\FileDeleter;
use FOG\Service\ImageVerify;

/**
 * Switches an image that has files between Partclone and WIM.
 *
 * request() stores a job, and the FOGFileDeleter service works on it in
 * passes (runAll()): it deletes the files and the archived generations of the
 * image, and changes the engine only after every storage node says that
 * nothing is left. ImageEngineChange has the rules, and it changes an image
 * that has no files.
 *
 * A row of imageEngineJobs exists exactly while images.imageDataState is
 * ImagingEngine::DATA_CHANGING, which refuses every other writer. Both change
 * in one transaction. iejStarted is stored before the first delete and is
 * never cleared: from then on files can be missing, so cancel() gives an
 * image that waits for data.
 *
 * A pass asks the storage nodes, and writes in steps. Each step takes
 * StorageNode::lockImageFiles() and reads the job again first, so an admin can
 * cancel between two of them. A step can take long: it holds the lock while it
 * deletes the files on one storage node.
 *
 * The lock goes with the database connection, and a delete goes on without
 * one. So iejBusy is stored before each delete of files, and cleared with its
 * result. request(), cancel() and retry() refuse while it is set. A step that
 * gets the lock and finds it set follows a pass that ended in the middle: it
 * clears it and goes on. clearLeft() does the same when no step runs.
 *
 * A refusal is an \Exception with code 404, 409 or 400 and a text for the
 * admin, as in ImageEngineChange. No method checks a permission: its docblock
 * says what the caller must check.
 *
 * @category ImageEngineJob
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageEngineJob extends FOGBase
{
    /**
     * What the log names this work.
     *
     * @var string
     */
    const LABEL = 'Imaging engine change job';
    /**
     * How long every place must stay clean before the engine changes. A push
     * or a pull that began before the job can still write in that time.
     *
     * @var int
     */
    const SETTLE_SECONDS = 120;
    /**
     * How long after the start of a delete the refusal says to look at the
     * service. A delete on a slow disk can take longer.
     *
     * @var int
     */
    const BUSY_SECONDS = 600;
    /**
     * The states of a job, iejState. Only an admin gets a job out of FAILED.
     *
     * @var string
     */
    const QUEUED = 'queued';
    const FILES = 'files';
    const ARCHIVES = 'archives';
    const SETTLING = 'settling';
    const FAILED = 'failed';
    /**
     * The states of a place in iejPlaces. DELETE: the admin confirmed that
     * its files go. CLEAN: they are gone. NONE: it had no files when the
     * admin confirmed, so files that come there are not deleted.
     *
     * @var string
     */
    const PLACE_DELETE = 'delete';
    const PLACE_CLEAN = 'clean';
    const PLACE_NONE = 'empty';

    /**
     * Stores the job that deletes the files of an image and then changes its
     * engine. The image cannot be used from here on.
     *
     * The caller checks image.edit, image.delete, the object scope of the
     * image and Image::assertDeleteInScope().
     *
     * @param int    $imageID The image.
     * @param string $engine  The new engine.
     * @param string $token   The 'token' of ImageEngineChange::preview() with
     *                        $withData. It names all that the job deletes.
     *
     * @throws \Exception
     *
     * @return array as view()
     */
    public static function request(int $imageID, string $engine, string $token): array
    {
        return WimImport::guard(static function () use ($imageID, $engine, $token) {
            // Before the lock too: a job that runs holds it for long.
            self::_assertNotBusy(self::_jobOf($imageID));
            return ImageEngineChange::locked($imageID, $engine, $token, static function (Image $Image) use ($imageID, $token): array {
                self::_assertNotBusy(self::_jobOf($imageID));
                $look = ImageEngineChange::look($Image, true);
                if (!$look['preview']['allowed']) {
                    throw ImageEngineChange::refuseAll($look['preview']['refusals']);
                }
                // Before the token, which differs too when the files went.
                if (!$look['preview']['hasData']) {
                    throw ImageEngineChange::refuse(_('This image has no data now. Open the preview again.'));
                }
                if (!hash_equals($look['preview']['token'], $token)) {
                    throw ImageEngineChange::changed();
                }
                return self::$DB->retryTransaction(static function () use ($imageID, $Image, $look, $token): array {
                    self::_insert($Image, $look['folders'], $token);
                    // Here, because another user can cancel right after it.
                    return self::_view($imageID);
                });
            });
        }, self::LABEL);
    }
    /**
     * Tells what the job of an image does now.
     *
     * The caller checks image.view and the object scope. The message names a
     * storage node and a folder only to a user who may see the node.
     *
     * @param int $imageID The image.
     *
     * @throws \Exception
     *
     * @return array|null null for an image whose engine is not being changed.
     *                    Else ['from', 'to', 'state' (one of the constants),
     *                    'started' (bool: files can be gone), 'message',
     *                    'needsHelp' (bool), 'createdBy', 'created' and
     *                    'updated' (as stored, '' for none), 'canRetry',
     *                    'canCancel']
     */
    public static function view(int $imageID): ?array
    {
        return WimImport::guard(static function () use ($imageID) {
            return self::_view($imageID);
        }, self::LABEL);
    }
    /**
     * Starts a stopped job again. It is the consent to delete files that came
     * back in a place that the admin confirmed before, and not in another
     * place. A clean place that nobody asks any more stays clean: its node can
     * have another address, and the job would wait for the old one for ever.
     *
     * As in the start, a user cannot delete on a node that they may not see.
     *
     * The caller makes the four checks of request().
     *
     * @param int $imageID The image.
     *
     * @throws \Exception
     *
     * @return array as view()
     */
    public static function retry(int $imageID): array
    {
        return WimImport::guard(static function () use ($imageID) {
            $Image = WimImport::stored($imageID);
            // Before the lock too: a job that runs holds it for long.
            $free = self::_lock(self::_stopped($imageID), $Image, WimImport::LOCK_WAIT);
            if (null === $free) {
                throw ImageEngineChange::refuse(_('Another process writes the files of this image. Try again.'));
            }
            try {
                return self::$DB->retryTransaction(static function () use ($imageID, $Image): array {
                    $job = self::_stopped($imageID, ' FOR UPDATE');
                    $places = $job['iejPlaces'];
                    // It reads the database only.
                    $survey = ImageEngineChange::survey($Image);
                    foreach ($places as $key => $place) {
                        if (self::PLACE_CLEAN === $place['state'] && in_array($key, $survey['keys'], true)) {
                            $places[$key]['state'] = self::PLACE_DELETE;
                        }
                    }
                    self::_assertSeesData($imageID, $places, $survey['nodeIDs']);
                    self::_run(
                        'UPDATE `imageEngineJobs` SET `iejPlaces` = ?, `iejCleaned` = NULL, `iejReason` = NULL,'
                        . ' `iejState` = ?, `iejUpdated` = ? WHERE `iejID` = ?',
                        [self::_encode($places), self::QUEUED, self::storageNow(), $job['iejID']]
                    );
                    // Here, because another user can cancel right after it.
                    return self::_view($imageID);
                });
            } finally {
                $free();
            }
        }, self::LABEL);
    }
    /**
     * Ends the job and keeps the engine.
     *
     * Before the first delete the image is as it was, but its boot PINs stay
     * revoked. After it, files can be gone, so the image waits for data.
     *
     * The caller checks image.edit and the object scope of the image.
     *
     * @param int $imageID The image.
     *
     * @throws \Exception
     *
     * @return array ['state' (the new imageDataState), 'deleted' (bool: files
     *               can be gone)]
     */
    public static function cancel(int $imageID): array
    {
        return WimImport::guard(static function () use ($imageID) {
            $Image = WimImport::stored($imageID);
            $free = self::_lock(self::_jobOf($imageID), $Image, WimImport::LOCK_WAIT);
            if (null === $free) {
                throw ImageEngineChange::refuse(self::_busyText(self::_jobOf($imageID)));
            }
            try {
                return self::$DB->retryTransaction(static function () use ($imageID) {
                    return self::_cancel($imageID);
                });
            } finally {
                $free();
            }
        }, self::LABEL);
    }
    /**
     * Runs one pass for each job that is not stopped. An error of one job
     * never stops the next one.
     *
     * Only the FOGFileDeleter service calls it, on the main server.
     *
     * @throws \Exception when the jobs cannot be read
     *
     * @return void
     */
    public static function runAll(): void
    {
        WimImport::guard(static function (): void {
            $jobs = self::_rows(
                'SELECT * FROM `imageEngineJobs` WHERE `iejState` <> ? ORDER BY `iejID`',
                [self::FAILED]
            );
            if ([] === $jobs) {
                return;
            }
            // What the last look read about the image stores can be old.
            StoreUser::clear();
            foreach (array_map([self::class, '_decode'], $jobs) as $job) {
                try {
                    self::_pass($job);
                } catch (\Throwable $e) {
                    self::_crashed($job, $e);
                }
            }
            // The next look can be long away, so leave no session open.
            StoreUser::clear();
        }, self::LABEL);
    }
    /**
     * Clears iejBusy when no worker deletes: the last pass ended in the middle
     * of a delete, and an admin could not cancel or retry its job. No pass runs
     * while the delete queue is turned off, so this does not wait for one.
     *
     * A worker holds the lock of the image while it deletes. So a job whose
     * lock is busy stays as it is, and the next look asks again.
     *
     * Only the FOGFileDeleter service calls it, on the main server.
     *
     * @throws \Exception when the jobs cannot be read
     *
     * @return void
     */
    public static function clearLeft(): void
    {
        WimImport::guard(static function (): void {
            $jobs = self::_rows('SELECT * FROM `imageEngineJobs` WHERE `iejBusy` IS NOT NULL ORDER BY `iejID`');
            foreach (array_map([self::class, '_decode'], $jobs) as $job) {
                $free = self::_lock($job, new Image($job['iejImageID']), 0);
                if (null === $free) {
                    continue;
                }
                try {
                    self::_write($job, '`iejBusy` = NULL', []);
                } finally {
                    $free();
                }
            }
        }, self::LABEL);
    }
    /**
     * The audit row of a job, one shape for each caller.
     *
     * The callers of request(), retry() and cancel() write their own row. The
     * service writes IMAGE_ENGINE_DELETE_STOPPED and IMAGE_ENGINE_CHANGED as
     * the system, and the text names the user who asked.
     *
     * @param string $type        One of Audit::IMAGE_ENGINE_*.
     * @param int    $imageID     The image.
     * @param string $name        The name of the image.
     * @param string $from        The old engine.
     * @param string $to          The new engine.
     * @param bool   $deleted     Did the job start to delete?
     * @param string $requestedBy The user who asked, for a row of the
     *                            service. '' for a row of that user.
     *
     * @return array
     */
    public static function auditRow(
        string $type,
        int $imageID,
        string $name,
        string $from,
        string $to,
        bool $deleted = false,
        string $requestedBy = ''
    ): array {
        $row = ['type' => $type] + ImageEngineChange::auditRow($imageID, $name, $from, $to);
        $row['text'] .= ($deleted ? ', files deleted' : '')
            . ('' === $requestedBy ? '' : ', requested by ' . $requestedBy);
        if (in_array($type, [Audit::IMAGE_ENGINE_DELETE_REQUESTED, Audit::IMAGE_ENGINE_DELETE_RETRIED], true)) {
            $row['permission'] = 'image.delete';
        }
        if (in_array($type, [Audit::IMAGE_ENGINE_DELETE_STOPPED, Audit::IMAGE_ENGINE_CHANGED], true)) {
            $row['permission'] = '';
            $row['createdBy'] = Audit::MACHINE_ACTOR;
            $row['authSource'] = Audit::SOURCE_FILE_DELETER;
        }
        if (Audit::IMAGE_ENGINE_DELETE_STOPPED === $type) {
            $row['outcome'] = Audit::FAILED;
        }
        return $row;
    }
    /**
     * The writes of request(), in its transaction. Every check that needs no
     * storage node is made again, under the lock on the row of the image.
     *
     * @param Image   $Image   The image, as the checks read it.
     * @param array[] $folders The 'folders' of ImageEngineChange::look(), as
     *                         the checks found them.
     * @param string  $token   The token of those checks.
     *
     * @throws \Throwable
     *
     * @return void
     */
    private static function _insert(Image $Image, array $folders, string $token): void
    {
        $imageID = (int)$Image->get('id');
        ImageEngineChange::lockUnchanged($Image);
        $archives = new ImageArchiveManager();
        if (null !== $archives->openDeploymentForDelete([$imageID], false)) {
            throw ImageEngineChange::refuse(ImageEngineChange::archiveDeployText());
        }
        $refusals = ImageEngineChange::databaseRefusals($Image, true, 'request');
        if ([] !== $refusals) {
            throw ImageEngineChange::refuseAll($refusals);
        }
        $survey = ImageEngineChange::survey($Image);
        // A node that was enabled since the checks was not asked.
        if (!hash_equals(ImageEngineChange::token($Image, $survey, $folders, $archives->forImage($imageID)), $token)) {
            throw ImageEngineChange::changed();
        }
        $stored = [];
        foreach ($survey['nodeIDs'] as $key => $nodeIDs) {
            $stored[$key] = ['nodeIDs' => $nodeIDs, 'state' => isset($folders[$key]) ? self::PLACE_DELETE : self::PLACE_NONE];
        }
        $now = self::storageNow();
        self::_run(
            'INSERT INTO `imageEngineJobs` (`iejImageID`, `iejFrom`, `iejTo`, `iejPriorState`, `iejPath`,'
            . ' `iejPlaces`, `iejState`, `iejCreatedBy`, `iejCreated`, `iejUpdated`)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $imageID,
                (string)$Image->get('engine'),
                ImageEngineChange::other((string)$Image->get('engine')),
                (int)$Image->get('dataState'),
                (string)$Image->get('path'),
                self::_encode($stored),
                self::QUEUED,
                Audit::actor(),
                $now,
                $now
            ]
        );
        $changed = self::_run(
            'UPDATE `images` SET `imageDataState` = ? WHERE `imageID` = ? AND `imageDataState` IN (?, ?)',
            [ImagingEngine::DATA_CHANGING, $imageID, ImagingEngine::DATA_READY, ImagingEngine::DATA_AWAITING]
        );
        if (1 !== $changed->rowCount()) {
            throw ImageEngineChange::changed();
        }
        ImageEngineChange::endAccess($imageID);
    }
    /**
     * The writes of cancel(), in its transaction.
     *
     * @param int $imageID The image.
     *
     * @throws \Throwable
     *
     * @return array as cancel()
     */
    private static function _cancel(int $imageID): array
    {
        $image = self::_rows(
            'SELECT `imageDataState`, `imageGeneration` FROM `images` WHERE `imageID` = ? FOR UPDATE',
            [$imageID]
        )[0] ?? null;
        $job = self::_jobOf($imageID, ' FOR UPDATE');
        if (null === $image || (null === $job && !self::_isChanging($image['imageDataState']))) {
            throw ImageEngineChange::refuse(_('The imaging engine of this image is not being changed.'));
        }
        self::_assertNotBusy($job);
        // With no job nobody knows what is gone, so it counts as started.
        $deleted = null === $job || null !== $job['iejStarted'];
        $state = $deleted ? ImagingEngine::DATA_AWAITING : (int)$job['iejPriorState'];
        // Not through Image::save(): an old value that it refuses must not
        // keep the image in this state.
        if ($deleted) {
            $generation = (int)$image['imageGeneration'] + 1;
            self::_run(
                'UPDATE `images` SET `imageDataState` = ?, `imageGeneration` = ?, `imageWimIndex` = 1,'
                . " `imageWimAppliedBytes` = 0, `imageSize` = '', `imageServerSize` = 0 WHERE `imageID` = ?",
                [$state, $generation, $imageID]
            );
            ImageEngineChange::forgetCopies($imageID, $generation);
        } else {
            self::_run('UPDATE `images` SET `imageDataState` = ? WHERE `imageID` = ?', [$state, $imageID]);
        }
        self::_run('DELETE FROM `imageEngineJobs` WHERE `iejImageID` = ?', [$imageID]);
        return ['state' => $state, 'deleted' => $deleted];
    }
    /**
     * The body of view().
     *
     * @param int $imageID The image.
     *
     * @throws \Exception
     *
     * @return array|null
     */
    private static function _view(int $imageID): ?array
    {
        $Image = WimImport::stored($imageID);
        // One read of both, so a job that ends now is not seen in part.
        $row = self::_rows(
            'SELECT `images`.`imageDataState`, `imageEngineJobs`.* FROM `images`'
            . ' LEFT JOIN `imageEngineJobs` ON `iejImageID` = `imageID` WHERE `imageID` = ?',
            [$imageID]
        )[0] ?? null;
        if (null === $row || (null === $row['iejID'] && !self::_isChanging($row['imageDataState']))) {
            return null;
        }
        if (null === $row['iejID']) {
            $engine = (string)$Image->get('engine');
            return [
                'from' => $engine,
                'to' => ImageEngineChange::other($engine),
                'state' => self::FAILED,
                'started' => true,
                'message' => _('FOG has no record of this change. Cancel it, then capture the image again.'),
                'needsHelp' => true,
                'createdBy' => '',
                'created' => '',
                'updated' => '',
                'canRetry' => false,
                'canCancel' => true
            ];
        }
        $job = self::_decode($row);
        $isBusy = null !== $job['iejBusy'];
        // Why the admin cannot cancel now.
        $message = $isBusy ? self::_busyText($job) : self::_message($job['iejState'], $job['iejReason']);
        if ((int)self::getSetting('FILEDELETEQUEUEGLOBALENABLED') < 1) {
            $message .= ' ' . _('The file delete queue is turned off, so nothing happens now.');
        }
        return [
            'from' => $job['iejFrom'],
            'to' => $job['iejTo'],
            'state' => $job['iejState'],
            'started' => null !== $job['iejStarted'],
            'message' => $message,
            'needsHelp' => self::FAILED === $job['iejState'],
            'createdBy' => $job['iejCreatedBy'],
            'created' => $job['iejCreated'],
            'updated' => $job['iejUpdated'],
            'canRetry' => self::FAILED === $job['iejState'],
            'canCancel' => !$isBusy
        ];
    }
    /**
     * What the admin reads. It is made at each read, because the next reader
     * may not see the storage node that this one sees.
     *
     * @param string     $state  The state of the job.
     * @param array|null $reason iejReason
     *
     * @return string
     */
    private static function _message(string $state, ?array $reason): string
    {
        list($node, $what) = self::_shownNames((int)($reason['nodeID'] ?? 0), (string)($reason['what'] ?? ''));
        switch ($reason['code'] ?? '') {
            case 'unknown':
                return sprintf(
                    _('FOG cannot check %1$s for data. Start the node and look at its disk, or disable the node in FOG if it is retired. FOG tries again each minute.'),
                    $node
                );
            case 'delete_failed':
                return sprintf(
                    _('FOG could not delete %1$s on %2$s. The log of the file delete queue says why. FOG tries again each minute.'),
                    $what,
                    $node
                );
            case 'archives':
                return sprintf(
                    _('FOG waits until the storage nodes delete these archived generations: %s. FOGImageVerify does this in its next pass, which can take an hour or more.'),
                    $what
                );
            case 'busy':
                return _('Another process holds the files of this image. FOG tries again each minute.');
            case 'changed':
                return _('The image changed while FOG deleted its files. Cancel this change.');
            case 'new_data':
                return sprintf(
                    _('FOG found files in %1$s on %2$s. They were not there when the change was confirmed, so FOG did not delete them. Remove them and retry, or cancel this change.'),
                    $what,
                    $node
                );
            case 'data_back':
                return sprintf(
                    _('Files came back in %1$s on %2$s after FOG deleted them. Find what writes them. A retry deletes them too.'),
                    $what,
                    $node
                );
            case 'left':
                return sprintf(
                    _('Files are left in %1$s on %2$s after the delete. Look at the folder on the node, then retry.'),
                    $what,
                    $node
                );
            case 'used':
                return sprintf(
                    _('Another image, or an image in Recently Deleted, needs %1$s on %2$s, so FOG did not delete it. FOG also counts a path of another storage node, because two storage nodes can use the same folder. Correct that, then retry.'),
                    $what,
                    $node
                );
            case 'other_copy':
                return sprintf(
                    _('FOG found an old copy of another image, %1$s on %2$s. The delete would take it too, so FOG did not delete the files there. Move or delete that copy on the node, then retry.'),
                    $what,
                    $node
                );
            case 'copy_inside':
                return sprintf(
                    _('%1$s on %2$s holds a kept copy of another image, so FOG did not delete it. Move that copy out, then retry.'),
                    $what,
                    $node
                );
            case 'node_changed':
                return sprintf(
                    _('FOG cannot delete %1$s on %2$s, because the address, the SSH port or the FTP path of that node changed. Set the old values and retry, or cancel this change.'),
                    $what,
                    $node
                );
            case 'refused':
                return (string)($reason['text'] ?? '');
            case 'internal':
                return _('An error stopped the last try. The log of the file delete queue says why. FOG tries again each minute.');
        }
        switch ($state) {
            case self::QUEUED:
                return _('FOG starts to delete the files of this image within a few minutes.');
            case self::SETTLING:
                return _('All files are deleted. FOG checks the storage nodes once more, then it changes the engine.');
            case self::FAILED:
                // A reason that this version does not know.
                return _('This change stopped. The log of the file delete queue says why. Retry it, or cancel this change.');
        }
        return _('FOG deletes the files of this image now.');
    }
    /**
     * Names a storage node and a folder on it, as far as the reader may see
     * them.
     *
     * @param int    $nodeID The node, 0 for none.
     * @param string $what   The folder.
     *
     * @return string[] the node and the folder
     */
    private static function _shownNames(int $nodeID, string $what): array
    {
        if ($nodeID < 1) {
            return [_('any storage node'), $what];
        }
        $name = ImageEngineChange::mayNameNode($nodeID)
            ? (string)(new StorageNode($nodeID))->get('name')
            : '';
        return '' === $name
            ? [_('a storage node that you cannot see'), _('a folder')]
            : [$name, $what];
    }
    /**
     * One pass of one job. A step that returns null ended it.
     *
     * @param array $job The job.
     *
     * @throws \Throwable
     *
     * @return void
     */
    private static function _pass(array $job): void
    {
        // Again: the pass of the job before it can take hours.
        $job = self::_active($job['iejID']);
        if (null === $job) {
            return;
        }
        $stop = self::_databaseStop($job);
        if (null !== $stop) {
            self::_locked($job, static function (array $job) use ($stop) {
                return self::_stop($job, $stop);
            });
            return;
        }
        $seen = self::_look($job);
        $job = self::_locked($job, static function (array $job) use ($seen) {
            return self::_note($job, $seen);
        });
        if (null === $job || !self::_deleteFiles($job, $seen)) {
            return;
        }
        if (!self::_deleteArchives($job, $seen['survey'])) {
            return;
        }
        self::_locked($job, static function (array $job) {
            return self::_settle($job) ? self::_change($job) : null;
        });
    }
    /**
     * Why the job cannot go on, as far as the database knows.
     *
     * @param array $job  The job.
     * @param bool  $hold as Image::hasActiveTask()
     *
     * @return array|null the reason, null when nothing stops it
     */
    private static function _databaseStop(array $job, bool $hold = false): ?array
    {
        $Image = new Image($job['iejImageID']);
        if (ImagingEngine::DATA_CHANGING !== (int)$Image->get('dataState')
            || $job['iejFrom'] !== $Image->get('engine')
            || $job['iejPath'] !== $Image->get('path')
        ) {
            return self::_reason('changed');
        }
        $refusals = ImageEngineChange::databaseRefusals($Image, $hold, 'job');
        return [] === $refusals
            ? null
            : self::_reason('refused', 0, '', implode(' ', array_column($refusals, 'text')));
    }
    /**
     * Asks every storage node, and compares the answers with what the admin
     * confirmed. It writes nothing.
     *
     * @param array $job The job.
     *
     * @return array ['survey' => ImageEngineChange::survey(),
     *               'places' => iejPlaces after it,
     *               'delete' => key => folder, for the places with data that
     *               may go,
     *               'stop' => the first reason to stop, or null,
     *               'wait' => the first place that cannot be checked, or null]
     */
    private static function _look(array $job): array
    {
        $Image = new Image($job['iejImageID']);
        $survey = ImageEngineChange::survey($Image);
        $seen = [
            'survey' => $survey,
            'places' => $job['iejPlaces'],
            'delete' => [],
            'stop' => self::_lostPlace($job, $survey),
            'wait' => [] === $survey['nodes'] ? self::_reason('unknown') : null
        ];
        $binNeeds = [];
        foreach ($survey['nodes'] as $nodeID => $asked) {
            foreach (ImageEngineChange::askNode($Image, $asked, true) as $key => $findings) {
                $store = $asked['places'][$key];
                // A place of the list that is not asked any more stays there
                // as it is, so the consent for it is still known when its
                // node is enabled again.
                $was = $job['iejPlaces'][$key]['state'] ?? self::PLACE_NONE;
                // Each node that had the place since the request, for
                // _lostPlace().
                $nodeIDs = array_values(
                    array_unique(array_merge($job['iejPlaces'][$key]['nodeIDs'] ?? [], $survey['nodeIDs'][$key]))
                );
                $seen['places'][$key] = ['nodeIDs' => $nodeIDs, 'state' => $was];
                $folder = self::_dataIn($findings);
                if (null !== $folder && self::PLACE_DELETE !== $was) {
                    $code = 'data_back';
                    if (self::PLACE_CLEAN !== $was) {
                        // The text for 'new_data' has the admin remove them.
                        try {
                            $isNeeded = '' !== ImageEngineChange::userOf($Image, $asked['node'], $store, $folder, $binNeeds);
                        } catch (\Exception $e) {
                            // Nobody can tell, so nobody may remove them.
                            self::logFault(sprintf('Engine change of image %d: %s', $job['iejImageID'], $e->getMessage()));
                            $isNeeded = true;
                        }
                        $code = $isNeeded ? 'used' : 'new_data';
                    }
                    $seen['stop'] = $seen['stop'] ?? self::_reason($code, $nodeID, $folder);
                } elseif (null !== ($copy = self::_otherCopyIn($findings, $nodeID))) {
                    $seen['stop'] = $seen['stop'] ?? $copy;
                } elseif (false !== ($at = array_search('unknown', array_column($findings, 'code'), true))) {
                    // The node to look at can be another one than the asked one.
                    $silentID = (int)(array_values($findings)[$at]['nodeID'] ?? 0);
                    $seen['wait'] = $seen['wait'] ?? self::_reason('unknown', $silentID ?: $nodeID);
                } elseif (null !== $folder && $key !== self::_ftpPlace($asked['node'])) {
                    // It is another storage pool of the node now, and
                    // deleteOnNode() would delete below the new FTP path.
                    $seen['stop'] = $seen['stop'] ?? self::_reason('node_changed', $nodeID, $folder);
                } elseif (null !== $folder) {
                    $seen['delete'][$key] = $folder;
                } elseif (self::PLACE_NONE !== $was) {
                    $seen['places'][$key]['state'] = self::PLACE_CLEAN;
                }
            }
        }
        return $seen;
    }
    /**
     * The reason to stop for a place that nobody asks any more, but a storage
     * node that had it is still in use: an admin changed the address, the SSH
     * port or the FTP path of that node. The confirmed files can still be
     * there. A place is left out when each node that had it was disabled or
     * removed. A disabled node is in use when a place that is asked is its
     * own, also when another node is asked for that place.
     *
     * @param array $job    The job.
     * @param array $survey The answer of ImageEngineChange::survey().
     *
     * @return array|null null for no such place
     */
    private static function _lostPlace(array $job, array $survey): ?array
    {
        $used = array_merge($survey['enabled'], ...array_values($survey['nodeIDs']));
        foreach (array_diff_key($job['iejPlaces'], array_flip($survey['keys'])) as $key => $place) {
            $inUse = array_intersect($place['nodeIDs'], $used);
            if (self::PLACE_DELETE === $place['state'] && [] !== $inUse) {
                $root = ImageEngineChange::placeOf($key)[1];
                return self::_reason(
                    'node_changed',
                    (int)reset($inUse),
                    ImageVerify::imageFolder($root, $job['iejPath']) ?? $root
                );
            }
        }
        return null;
    }
    /**
     * The first path with data in the findings for one place.
     *
     * @param array[] $findings as ImageEngineChange::askNode() gives them
     *
     * @return string|null null for no data that was seen
     */
    private static function _dataIn(array $findings): ?string
    {
        foreach ($findings as $found) {
            if ('data' === $found['code']) {
                return $found['what'];
            }
        }
        return null;
    }
    /**
     * The reason not to delete the data in one place: a kept copy of another
     * image, which the preview refuses too.
     *
     * @param array[] $findings as ImageEngineChange::askNode() gives them
     *                          with $copies
     * @param int     $nodeID   The node.
     *
     * @return array|null null for no such copy
     */
    private static function _otherCopyIn(array $findings, int $nodeID): ?array
    {
        $codes = ['copy_inside' => 'copy_inside', 'needed' => 'used', 'copy_beside' => 'other_copy'];
        foreach ($findings as $found) {
            if (isset($codes[$found['code']])) {
                return self::_reason($codes[$found['code']], $nodeID, $found['what']);
            }
        }
        return null;
    }
    /**
     * The key of the only place on a node where FileDeleter::deleteOnNode()
     * deletes images.
     *
     * @param StorageNode $Node The node.
     *
     * @return string as ImageEngineChange::placeKey()
     */
    private static function _ftpPlace(StorageNode $Node): string
    {
        return ImageEngineChange::placeKey(
            (int)$Node->get('id'),
            (string)$Node->get('ip'),
            $Node->sshPort(),
            (string)$Node->get('ftppath')
        );
    }
    /**
     * Stores what _look() found.
     *
     * @param array $job  The job.
     * @param array $seen The answer of _look().
     *
     * @return array|null the job, null when the pass ends here: a place
     *                    stops it, or one cannot be checked and nothing was
     *                    deleted yet
     */
    private static function _note(array $job, array $seen): ?array
    {
        if (null !== $seen['stop']) {
            return self::_stop($job, $seen['stop']);
        }
        $isClean = [] === $seen['delete'] && null === $seen['wait'];
        $job = self::_write(
            $job,
            '`iejPlaces` = ?' . ($isClean ? '' : ', `iejCleaned` = NULL'),
            [self::_encode($seen['places'])]
        );
        if (null !== $job && null !== $seen['wait'] && null === $job['iejStarted']) {
            return self::_wait($job, $seen['wait']);
        }
        return $job;
    }
    /**
     * Deletes the files in each place that has some.
     *
     * @param array $job  The job.
     * @param array $seen The answer of _look().
     *
     * @throws \Throwable
     *
     * @return bool true when every place is clean, false when the pass ends
     */
    private static function _deleteFiles(array $job, array $seen): bool
    {
        $wait = $seen['wait'];
        // What the items in Recently Deleted need, read once for each pass.
        $binNeeds = [];
        foreach (self::_deleteOrder($job['iejImageID'], $seen) as $key => $asked) {
            $folder = $seen['delete'][$key];
            $done = self::_locked(
                $job,
                static function (array $job) use ($key, $asked, $folder, &$binNeeds) {
                    return self::_deletePlace($job, $key, $asked, $folder, $binNeeds);
                },
                (string)$asked['node']->get('ip'),
                $folder
            );
            if (null === $done) {
                return false;
            }
            $wait = $wait ?? $done['wait'];
        }
        if (null === $wait) {
            return true;
        }
        self::_locked($job, static function (array $job) use ($wait) {
            return self::_wait($job, $wait);
        });
        return false;
    }
    /**
     * Puts the places to delete in order: the master node that replication
     * copies the image from, the other master nodes, then the rest. A push
     * then loses its source first.
     *
     * @param int   $imageID The image.
     * @param array $seen    The answer of _look().
     *
     * @return array[] key => one row of the 'nodes' of the survey
     */
    private static function _deleteOrder(int $imageID, array $seen): array
    {
        $source = ImageSource::sourceGroupID($imageID);
        $order = [];
        $rank = [];
        foreach ($seen['survey']['nodes'] as $nodeID => $asked) {
            $isMaster = 1 === (int)$asked['node']->get('isMaster');
            $isSource = $source === (int)$asked['node']->get('storagegroupID');
            foreach (array_keys(array_intersect_key($asked['places'], $seen['delete'])) as $key) {
                $order[$key] = $asked;
                $rank[$key] = [$isMaster ? ($isSource ? 0 : 1) : 2, $nodeID];
            }
        }
        uksort($order, static function (string $a, string $b) use ($rank): int {
            return $rank[$a] <=> $rank[$b];
        });
        return $order;
    }
    /**
     * Deletes the files of the image in one place, under its lock.
     *
     * @param array  $job      The job, read under the lock.
     * @param string $key      The place.
     * @param array  $asked    The node, as in the 'nodes' of the survey.
     * @param string $folder   The full path of the data, for the reason.
     * @param array  $binNeeds as FileDeleter::deleteOnNode()
     *
     * @throws \Throwable
     *
     * @return array|null ['wait' => a reason, null when the place is clean].
     *                    null when the pass ends
     */
    private static function _deletePlace(
        array $job,
        string $key,
        array $asked,
        string $folder,
        array &$binNeeds
    ): ?array {
        $stop = self::_databaseStop($job);
        if (null !== $stop) {
            return self::_stop($job, $stop);
        }
        $nodeID = (int)$asked['node']->get('id');
        // An edit of the node since it was asked: the next pass asks again.
        $row = Route::getList('storagenode', ['id' => $nodeID])[0] ?? null;
        if (null === $row || $key !== self::_ftpPlace(new StorageNode($nodeID))) {
            return null;
        }
        $link = self::$DB->link();
        $job = self::_start($job, self::FILES);
        if (null === $job) {
            return null;
        }
        // The path as ImageVerify::imageFolder() reads it, so this deletes
        // the folder that was asked. The preview refuses a path that
        // deleteOnNode() reads in another way.
        $result = FileDeleter::deleteOnNode(
            'Image',
            trim($job['iejPath'], '/'),
            (int)$row->storagegroupID,
            $row,
            $binNeeds,
            $job['iejImageID']
        )['result'];
        $isDone = in_array($result, [FileDeleter::DELETED, FileDeleter::GONE], true);
        // Also after GONE, which can be wrong on a disk that is not mounted.
        // Only this question makes a place clean.
        $findings = $isDone ? ImageEngineChange::askNode(new Image($job['iejImageID']), $asked)[$key] : [];
        // The locks were on the old connection. The next pass takes them, asks
        // the node again and goes on. iejBusy stays set until then. A lost
        // connection that nobody replaced throws at the next statement.
        if ($link !== self::$DB->link()) {
            return null;
        }
        if (FileDeleter::USED === $result) {
            return self::_stop($job, self::_reason('used', $nodeID, $folder));
        }
        $left = self::_dataIn($findings);
        if (null !== $left) {
            return self::_stop($job, self::_reason('left', $nodeID, $left));
        }
        $wait = null;
        $places = $job['iejPlaces'];
        if (!$isDone) {
            $wait = self::_reason('delete_failed', $nodeID, $folder);
        } elseif ([] !== $findings) {
            $wait = self::_reason('unknown', $nodeID);
        } else {
            $places[$key]['state'] = self::PLACE_CLEAN;
        }
        $job = self::_write($job, '`iejPlaces` = ?, `iejBusy` = NULL', [self::_encode($places)]);
        return null === $job ? null : ['wait' => $wait];
    }
    /**
     * Has FOGImageVerify delete the archived generations. A disabled node has
     * no FOGImageVerify that works, so _change() removes its rows.
     *
     * @param array $job    The job.
     * @param array $survey The answer of ImageEngineChange::survey().
     *
     * @throws \Throwable
     *
     * @return bool true when none is left, false when the pass ends
     */
    private static function _deleteArchives(array $job, array $survey): bool
    {
        $archives = new ImageArchiveManager();
        foreach ($archives->forImage($job['iejImageID']) as $row) {
            if (!self::_isKept($row) || !in_array($row['nodeID'], $survey['enabled'], true)) {
                continue;
            }
            $job = self::_locked($job, static function (array $job) use ($archives, $row) {
                $job = self::_start($job, self::ARCHIVES);
                if (null === $job || $archives->markDeleting($job['iejImageID'], $row['generation'])) {
                    return $job;
                }
                foreach ($archives->forImage($job['iejImageID']) as $now) {
                    if ($now['id'] === $row['id'] && self::_isKept($now)) {
                        // It is protected, or a restore or a deploy holds it.
                        return self::_stop(
                            $job,
                            self::_databaseStop($job)
                                ?? self::_reason('refused', 0, '', ImageEngineChange::archiveDeployText())
                        );
                    }
                }
                return $job;
            });
            if (null === $job) {
                return false;
            }
        }
        $wait = self::_archivesLeft($job, $survey);
        if (null === $wait) {
            return true;
        }
        self::_locked($job, static function (array $job) use ($wait) {
            return self::_wait($job, $wait, self::ARCHIVES);
        });
        return false;
    }
    /**
     * Does no one delete this generation yet?
     *
     * @param array $row One row of ImageArchiveManager::forImage().
     *
     * @return bool
     */
    private static function _isKept(array $row): bool
    {
        return in_array($row['state'], ['archived', 'broken'], true);
    }
    /**
     * The reason to wait while a storage node that FOG uses has an archived
     * generation.
     *
     * @param array $job    The job.
     * @param array $survey The answer of ImageEngineChange::survey().
     *
     * @return array|null null when there is none
     */
    private static function _archivesLeft(array $job, array $survey): ?array
    {
        $numbers = [];
        foreach ((new ImageArchiveManager())->forImage($job['iejImageID']) as $row) {
            if (!isset($survey['skipped'][$row['nodeID']])) {
                $numbers[] = $row['generation'];
            }
        }
        return [] === $numbers ? null : self::_reason('archives', 0, implode(', ', $numbers));
    }
    /**
     * Stores that every place is clean, and since when, by the clock of the
     * database. The time stays until a place is not clean.
     *
     * @param array $job The job.
     *
     * @return bool true when that is long enough
     */
    private static function _settle(array $job): bool
    {
        $job = self::_write(
            $job,
            '`iejState` = ?, `iejReason` = NULL, `iejCleaned` = COALESCE(`iejCleaned`, NOW())',
            [self::SETTLING]
        );
        return null !== $job && self::SETTLE_SECONDS <= (int)self::_rows(
            'SELECT TIMESTAMPDIFF(SECOND, `iejCleaned`, NOW()) AS `age` FROM `imageEngineJobs` WHERE `iejID` = ?',
            [$job['iejID']]
        )[0]['age'];
    }
    /**
     * Asks every storage node once more, changes the engine and ends the job.
     *
     * @param array $job The job, read under the lock.
     *
     * @throws \Throwable
     *
     * @return null the pass is over in each case
     */
    private static function _change(array $job)
    {
        $seen = self::_look($job);
        $job = self::_note($job, $seen);
        if (null === $job || [] !== $seen['delete']) {
            return null;
        }
        if (null !== $seen['wait']) {
            return self::_wait($job, $seen['wait']);
        }
        $done = self::$DB->retryTransaction(static function () use ($job, $seen) {
            return self::_finish($job, $seen['survey']['keys']);
        });
        if (isset($done['stop'])) {
            return self::_stop($job, $done['stop']);
        }
        if (isset($done['wait'])) {
            return self::_wait($job, $done['wait'], self::ARCHIVES);
        }
        if (isset($done['name'])) {
            self::_record(Audit::IMAGE_ENGINE_CHANGED, $job, $done['name']);
        }
        return null;
    }
    /**
     * The writes of _change(), in its transaction.
     *
     * @param array    $job   The job.
     * @param string[] $asked The keys of the places that have no data.
     *
     * @throws \Throwable
     *
     * @return array ['name' => the name of the image] when the engine
     *               changed. Else nothing was written: ['stop' => a reason],
     *               ['wait' => a reason], or [] when the next pass must look
     *               again
     */
    private static function _finish(array $job, array $asked): array
    {
        $imageID = $job['iejImageID'];
        self::_rows('SELECT 1 FROM `images` WHERE `imageID` = ? FOR UPDATE', [$imageID]);
        $job = self::_active($job['iejID'], ' FOR UPDATE');
        if (null === $job) {
            return [];
        }
        $stop = self::_databaseStop($job, true);
        if (null !== $stop) {
            return ['stop' => $stop];
        }
        $Image = new Image($imageID);
        $survey = ImageEngineChange::survey($Image);
        if ([] !== array_diff($survey['keys'], $asked) || [] !== array_diff($asked, $survey['keys'])) {
            return [];
        }
        $wait = self::_archivesLeft($job, $survey);
        if (null !== $wait) {
            return ['wait' => $wait];
        }
        // These are on disabled nodes. When such a node is enabled again,
        // FOGImageVerify deletes their files, because no row keeps them.
        $archives = new ImageArchiveManager();
        foreach ($archives->forImage($imageID) as $row) {
            self::_run("UPDATE `imageArchive` SET `iaState` = 'deleting' WHERE `iaID` = ?", [$row['id']]);
            $archives->dropGeneration(['imageID' => $imageID] + $row);
        }
        ImageEngineChange::applySwitch($Image, $job['iejTo']);
        self::_run('DELETE FROM `imageEngineJobs` WHERE `iejID` = ?', [$job['iejID']]);
        return ['name' => (string)$Image->get('name')];
    }
    /**
     * Runs one step of a pass under the lock of the image and a folder.
     *
     * Only this service deletes, one step after the other. So an iejBusy that
     * is set when the step has the lock is of a pass that ended in a delete.
     *
     * @param array    $job     The job, as an earlier step read it.
     * @param callable $work    Gets the job, read again under the lock.
     * @param string   $address The address of the node, '' for the first
     *                          place of the job.
     * @param string   $folder  The full path of the folder there.
     *
     * @throws \Throwable
     *
     * @return array|null what the work returns; null when the pass is over:
     *                    the lock is busy, or the job was canceled or stopped
     */
    private static function _locked(array $job, callable $work, string $address = '', string $folder = ''): ?array
    {
        $free = '' === $address
            ? self::_lock($job, new Image($job['iejImageID']), 0)
            : StorageNode::lockImageFiles($job['iejImageID'], $address, $folder, 0);
        if (null === $free) {
            return self::_wait($job, self::_reason('busy'));
        }
        try {
            $job = self::_active($job['iejID']);
            if (null !== $job && null !== $job['iejBusy']) {
                $job = self::_write($job, '`iejBusy` = NULL', []);
            }
            return null === $job ? null : $work($job);
        } finally {
            $free();
        }
    }
    /**
     * Takes the locks of the image and of its folder in the first place of a
     * job. Every step of a pass and each method for an admin wants the lock
     * of the image, so two of them never run at once.
     *
     * @param array|null $job   The job, null for none.
     * @param Image      $Image The image.
     * @param int        $wait  Seconds to wait.
     *
     * @return callable|null as StorageNode::lockImageFiles()
     */
    private static function _lock(?array $job, Image $Image, int $wait): ?callable
    {
        list($address, $root) = ImageEngineChange::placeOf((string)array_key_first($job['iejPlaces'] ?? []));
        $root = '' === $root ? '/' : $root;
        return StorageNode::lockImageFiles(
            (int)$Image->get('id'),
            $address,
            ImageVerify::imageFolder($root, $job['iejPath'] ?? $Image->get('path')) ?? $root,
            $wait
        );
    }
    /**
     * Stores that the job deletes from now on. No delete may run before this
     * is stored: cancel() reads it to tell whether files can be gone. The
     * reason of an earlier wait goes, because the job does not wait now. With
     * FILES it stores too that a delete runs now (iejBusy).
     *
     * @param array  $job   The job.
     * @param string $state FILES or ARCHIVES.
     *
     * @throws \Throwable when it is not stored
     *
     * @return array|null the job, null when it is over
     */
    private static function _start(array $job, string $state): ?array
    {
        $job = self::_write(
            $job,
            '`iejState` = ?, `iejStarted` = COALESCE(`iejStarted`, NOW()), `iejCleaned` = NULL, `iejReason` = NULL'
            . (self::FILES === $state ? ', `iejBusy` = NOW()' : ''),
            [$state]
        );
        if (null !== $job && (null === $job['iejStarted'] || (self::FILES === $state && null === $job['iejBusy']))) {
            throw new \RuntimeException('the start of the delete was not stored');
        }
        return $job;
    }
    /**
     * Stores why the job waits. The next pass tries again.
     *
     * @param array  $job    The job.
     * @param array  $reason The reason, as _reason() makes it.
     * @param string $state  The new state, '' to keep it.
     *
     * @return null the pass is over
     */
    private static function _wait(array $job, array $reason, string $state = '')
    {
        // A pass runs each minute, so a reason that stays gives one line. A
        // delete that fails gives one each time, as deleteOnNode() does.
        if ($reason !== $job['iejReason']) {
            self::_log(_('Change of the imaging engine of image %1$d waits: %2$s'), $job, self::_logText($reason));
        }
        self::_write(
            $job,
            '`iejReason` = ?' . ('' === $state ? '' : ', `iejState` = ?'),
            array_merge([self::_encode($reason)], '' === $state ? [] : [$state])
        );
        return null;
    }
    /**
     * Stops the job until an admin retries or cancels it.
     *
     * @param array $job    The job.
     * @param array $reason The reason, as _reason() makes it.
     *
     * @return null the pass is over
     */
    private static function _stop(array $job, array $reason)
    {
        $stopped = self::_run(
            'UPDATE `imageEngineJobs` SET `iejState` = ?, `iejReason` = ?, `iejCleaned` = NULL, `iejBusy` = NULL,'
            . ' `iejUpdated` = ? WHERE `iejID` = ? AND `iejState` <> ?',
            [self::FAILED, self::_encode($reason), self::storageNow(), $job['iejID'], self::FAILED]
        );
        if (1 === $stopped->rowCount()) {
            self::_log(_('Change of the imaging engine of image %1$d stopped: %2$s'), $job, self::_logText($reason));
            self::_record(
                Audit::IMAGE_ENGINE_DELETE_STOPPED,
                $job,
                (string)(new Image($job['iejImageID']))->get('name')
            );
        }
        return null;
    }
    /**
     * Notes the error that ended a pass. The next pass tries again.
     *
     * @param array      $job The job.
     * @param \Throwable $e   The error.
     *
     * @return void
     */
    private static function _crashed(array $job, \Throwable $e): void
    {
        $why = self::shortName($e) . ': ' . $e->getMessage();
        try {
            // The error can be a lost connection. This lets the next
            // statement, and the next job, open a new one.
            self::$DB->ping();
            self::_log(_('An error stopped this try to change the imaging engine of image %1$d: %2$s'), $job, $why);
            self::_wait($job, self::_reason('internal'));
        } catch (\Throwable $again) {
            self::logFault(self::LABEL . ': ' . $why . '; ' . $again->getMessage());
        }
    }
    /**
     * Changes the row of a job that is not stopped.
     *
     * @param array  $job   The job.
     * @param string $set   The columns, as SQL with a ? for each value.
     * @param array  $binds The values.
     *
     * @return array|null the job as it is stored now, null when it was
     *                    canceled or stopped
     */
    private static function _write(array $job, string $set, array $binds): ?array
    {
        self::_run(
            'UPDATE `imageEngineJobs` SET ' . $set . ', `iejUpdated` = ? WHERE `iejID` = ? AND `iejState` <> ?',
            array_merge($binds, [self::storageNow(), $job['iejID'], self::FAILED])
        );
        return self::_active($job['iejID']);
    }
    /**
     * Reads a job again. A new job of the same image has another ID.
     *
     * @param int    $jobID The job.
     * @param string $lock  '' or ' FOR UPDATE'
     *
     * @return array|null null when it was canceled, stopped or done
     */
    private static function _active(int $jobID, string $lock = ''): ?array
    {
        $row = self::_rows(
            'SELECT * FROM `imageEngineJobs` WHERE `iejID` = ? AND `iejState` <> ?' . $lock,
            [$jobID, self::FAILED]
        )[0] ?? null;
        return null === $row ? null : self::_decode($row);
    }
    /**
     * Reads the job of an image, in any state.
     *
     * @param int    $imageID The image.
     * @param string $lock    '' or ' FOR UPDATE'
     *
     * @return array|null null for none
     */
    private static function _jobOf(int $imageID, string $lock = ''): ?array
    {
        $row = self::_rows('SELECT * FROM `imageEngineJobs` WHERE `iejImageID` = ?' . $lock, [$imageID])[0] ?? null;
        return null === $row ? null : self::_decode($row);
    }
    /**
     * Refuses while a delete of a job runs, or ran when a pass ended. The lock
     * alone does not tell: it goes with the database connection of the pass.
     *
     * @param array|null $job The job, null for none.
     *
     * @throws \Exception 409
     *
     * @return void
     */
    private static function _assertNotBusy(?array $job): void
    {
        if (null !== $job && null !== $job['iejBusy']) {
            throw ImageEngineChange::refuse(self::_busyText($job));
        }
    }
    /**
     * Why an admin must wait while FOG deletes files of the image. The clock
     * is that of the database, which stored the start.
     *
     * @param array|null $job The job, null for none.
     *
     * @return string
     */
    private static function _busyText(?array $job): string
    {
        $row = self::_rows(
            'SELECT TIMESTAMPDIFF(SECOND, `iejBusy`, NOW()) AS `age` FROM `imageEngineJobs` WHERE `iejID` = ?',
            [$job['iejID'] ?? 0]
        )[0] ?? null;
        return (int)($row['age'] ?? 0) > self::BUSY_SECONDS
            ? _('FOG was deleting files of this image and has not finished. If the FOGFileDeleter service is stopped, start it.')
            : _('FOG deletes files of this image now. Try again in a minute.');
    }
    /**
     * Refuses when the job would delete on a storage node that the user may
     * not see. Two nodes can be one place, and then one of them is enough.
     *
     * The nodes that have the place now count: a node can have moved since the
     * start. When none has it, the nodes of the start that still exist count.
     *
     * @param int     $imageID The image.
     * @param array[] $places  The places of the job.
     * @param array[] $now     The key of a place => the IDs of its nodes now.
     *
     * @throws \Exception 409
     *
     * @return void
     */
    private static function _assertSeesData(int $imageID, array $places, array $now): void
    {
        $known = array_map('intval', array_column(self::_rows('SELECT `ngmID` FROM `nfsGroupMembers`'), 'ngmID'));
        $nodes = [];
        foreach ($places as $key => $place) {
            $nodeIDs = $now[$key] ?? array_intersect($place['nodeIDs'], $known);
            if (self::PLACE_DELETE === $place['state'] && [] !== $nodeIDs) {
                $nodes[] = $nodeIDs;
            }
        }
        foreach ((new ImageArchiveManager())->forImage($imageID) as $row) {
            $nodes[] = [$row['nodeID']];
        }
        foreach ($nodes as $nodeIDs) {
            if ([] === array_filter($nodeIDs, [ImageEngineChange::class, 'mayNameNode'])) {
                throw ImageEngineChange::refuse(ImageEngineChange::hiddenDataText());
            }
        }
    }
    /**
     * Reads the job of an image, when it is stopped.
     *
     * @param int    $imageID The image.
     * @param string $lock    '' or ' FOR UPDATE'
     *
     * @throws \Exception 409 when it is not, or there is none, or a delete runs
     *
     * @return array
     */
    private static function _stopped(int $imageID, string $lock = ''): array
    {
        $job = self::_jobOf($imageID, $lock);
        self::_assertNotBusy($job);
        if (null === $job || self::FAILED !== $job['iejState']) {
            throw ImageEngineChange::refuse(_('This change is not stopped.'));
        }
        return $job;
    }
    /**
     * A row with its IDs and its JSON decoded. JSON that cannot be read gives
     * no places, so no files in one count as confirmed.
     *
     * @param array $row The row.
     *
     * @return array
     */
    private static function _decode(array $row): array
    {
        $places = json_decode((string)$row['iejPlaces'], true);
        $reason = json_decode((string)$row['iejReason'], true);
        $row['iejID'] = (int)$row['iejID'];
        $row['iejImageID'] = (int)$row['iejImageID'];
        $row['iejPlaces'] = is_array($places) ? $places : [];
        $row['iejReason'] = is_array($reason) ? $reason : null;
        return $row;
    }
    /**
     * Makes the JSON of a row.
     *
     * @param array $value The places or the reason.
     *
     * @return string
     */
    private static function _encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    /**
     * Why a job waits or stopped. It has no text with a node in it: view()
     * makes that for each reader.
     *
     * @param string $code   See _message().
     * @param int    $nodeID The storage node, 0 for none.
     * @param string $what   The full path, or the generation numbers.
     * @param string $text   The texts of ImageEngineChange::databaseRefusals()
     *
     * @return array
     */
    private static function _reason(string $code, int $nodeID = 0, string $what = '', string $text = ''): array
    {
        return ['code' => $code, 'nodeID' => $nodeID, 'what' => $what, 'text' => $text];
    }
    /**
     * Does this data state need a job? As ImagingEngine::dataRefusal(), a
     * value that this version does not know is no normal one.
     *
     * @param mixed $state The value of images.imageDataState
     *
     * @return bool
     */
    private static function _isChanging($state): bool
    {
        return '' !== ImagingEngine::stateRefusal($state);
    }
    /**
     * Writes an audit row as the service. A row that fails is not a failure
     * of the job.
     *
     * @param string $type One of Audit::IMAGE_ENGINE_*.
     * @param array  $job  The job.
     * @param string $name The name of the image.
     *
     * @return void
     */
    private static function _record(string $type, array $job, string $name): void
    {
        try {
            Audit::record(
                self::auditRow(
                    $type,
                    $job['iejImageID'],
                    $name,
                    $job['iejFrom'],
                    $job['iejTo'],
                    null !== $job['iejStarted'],
                    $job['iejCreatedBy']
                )
            );
        } catch (\Throwable $e) {
            self::_log(
                _('The audit row for the change of the imaging engine of image %1$d was not stored: %2$s'),
                $job,
                $e->getMessage()
            );
        }
    }
    /**
     * Writes one line to the log of the file delete queue.
     *
     * @param string $text What happened, with %1$d for the image and %2$s for
     *                     the detail.
     * @param array  $job  The job.
     * @param string $why  The detail.
     *
     * @return void
     */
    private static function _log(string $text, array $job, string $why): void
    {
        FileDeleter::outall(' * ' . sprintf($text, $job['iejImageID'], $why));
    }
    /**
     * A reason for the log, which only an admin of the server reads. It has
     * the code, not a text for a page.
     *
     * @param array $reason The reason.
     *
     * @return string
     */
    private static function _logText(array $reason): string
    {
        $node = $reason['nodeID'] > 0 ? 'storage node ' . $reason['nodeID'] : '';
        return implode(', ', array_diff([$reason['code'], $node, $reason['what'], $reason['text']], ['']));
    }
    /**
     * Runs one statement.
     *
     * @param string $sql   The statement.
     * @param array  $binds Its values, in order.
     *
     * @return \PDOStatement
     */
    private static function _run(string $sql, array $binds = []): \PDOStatement
    {
        $statement = self::$DB->link()->prepare($sql);
        $statement->execute($binds);
        return $statement;
    }
    /**
     * Every row of one plain read, no scope.
     *
     * @param string $sql   The statement.
     * @param array  $binds Its values, in order.
     *
     * @return array[] each column => value
     */
    private static function _rows(string $sql, array $binds = []): array
    {
        return self::_run($sql, $binds)->fetchAll(\PDO::FETCH_ASSOC);
    }
}
