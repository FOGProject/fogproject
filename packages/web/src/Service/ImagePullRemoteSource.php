<?php
/**
 * An independent FOG server as the source of an image pull.
 *
 * PHP version 7.4+
 *
 * @category ImagePullRemoteSource
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Service;

use FOG\Base\FOGBase;
use FOG\Items\Image;
use FOG\Items\RemoteImage;
use FOG\Items\StorageNode;
use FOG\Managers\ImageArchiveManager;
use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\ImageVerificationManager;
use FOG\Net\ContentEndpoint;
use FOG\Net\ContentToken;
use FOG\Util\ImageIntegrity;
use FOG\Util\ImageSource;
use FOG\Util\ImagingEngine;
use FOG\Util\StoragePaths;
use FOG\Util\WimImport;

/**
 * The source of ADR 0055, slice 3b: one grant from another FOG server's
 * imagetransfer route. Every request carries the transfer token as the Bearer
 * token and goes to the pin the grant names. The results are the remoteImages
 * row, the local image and the local master's verification row.
 *
 * The grant lives about an hour. A request renews it when it is within
 * RemotePull::REGRANT_MARGIN seconds of its end, and once when content.php
 * answers 401 or 404. A renewed grant for another generation or manifest
 * ends the image as a cut: the staged files stay and the next pass starts
 * from them.
 *
 * @category ImagePullRemoteSource
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImagePullRemoteSource extends FOGBase implements ImagePullSource
{
    /**
     * The pass, for the renewal of a grant and the clock.
     *
     * @var RemotePull
     */
    private $_pull;
    /**
     * The server context: id, name, url, pin, token, checked, rateLimit.
     *
     * @var array
     */
    private $_srv;
    /**
     * The remoteImages row as the pass read it.
     *
     * @var array
     */
    private $_link;
    /**
     * The grant: generation, manifest, url, pin, token, expires, checked.
     *
     * @var array
     */
    private $_grant;
    /**
     * The local master node that holds the image.
     *
     * @var object
     */
    private $_target;

    private ?string $_receiverFolder = null;
    private string $_receiverRoot;

    /** @var callable|null */
    private $_receiverIsCurrent = null;

    /** Bind the lock and the final placement check to the file worker's destination. */
    public function setReceiverFolder(string $folder, callable $isCurrent, string $root): void
    {
        $this->_receiverFolder = $folder;
        $this->_receiverRoot = $root;
        $this->_receiverIsCurrent = $isCurrent;
    }
    /**
     * Whether the move phase had a staged file to move or an extra file to
     * delete (beforeMove()). True until beforeMove() says otherwise.
     *
     * @var bool
     */
    private $_changed = true;
    /**
     * Releases the locks of the image files; null when they are not held.
     *
     * @var callable|null
     */
    private $_unlock = null;
    /**
     * The local generation that beforeMove() saw.
     *
     * @var int|null
     */
    private $_generation = null;
    /**
     * Builds the source of one pull.
     *
     * @param RemotePull $pull   The pass.
     * @param array      $srv    The server context.
     * @param array      $link   The remoteImages row.
     * @param array      $grant  The grant.
     * @param object     $target The local master node.
     *
     * @return void
     */
    public function __construct(RemotePull $pull, array $srv, array $link, array $grant, $target)
    {
        $this->_pull = $pull;
        $this->_srv = $srv;
        $this->_link = $link;
        $this->_grant = $grant;
        $this->_target = $target;
    }
    /**
     * One request to the source's content.php.
     *
     * @param string   $op     manifest, file or index.
     * @param string   $path   The file path; '' for the manifest.
     * @param callable $onBody fn(string $chunk, int $status): bool.
     * @param array    $extra  More curl options, such as CURLOPT_RANGE.
     *
     * @return array status, error, errno, headers
     */
    public function request(string $op, string $path, callable $onBody, array $extra = []): array
    {
        // A grant near its end is renewed before the request.
        if ($this->_pull->clock() >= $this->_grant['expires'] - RemotePull::REGRANT_MARGIN) {
            $problem = $this->_regrant();
            if (null !== $problem) {
                return $problem;
            }
        }
        for ($attempt = 0;; $attempt++) {
            $answer = $this->_send($op, $path, $onBody, $extra);
            // The token may have been revoked or the grant dropped: ask once.
            // The second answer stands, so a second 401 fails the image.
            if (0 === $attempt && in_array($answer['status'], [401, 404], true)) {
                $problem = $this->_regrant();
                if (null !== $problem) {
                    return $problem;
                }
                continue;
            }
            return $answer;
        }
    }
    /**
     * One request with the grant as it is.
     *
     * @param string   $op     manifest, file or index.
     * @param string   $path   The file path; '' for the manifest.
     * @param callable $onBody fn(string $chunk, int $status): bool.
     * @param array    $extra  More curl options.
     *
     * @return array status, error, errno, headers
     */
    private function _send(string $op, string $path, callable $onBody, array $extra): array
    {
        $query = ['op' => $op, 'imageid' => (string)(int)$this->_link['riRemoteImageID']];
        if ('manifest' !== $op) {
            $query['path'] = $path;
        }
        $url = $this->_grant['url'] . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $answer = ImagePull::fetch(
            $url,
            RemotePull::curlOptions($this->_grant['pin'], $this->_grant['checked'], $this->_grant['token']) + $extra,
            $onBody,
            'manifest' === $op ? null : ($this->_srv['rateLimit'] ?? null)
        );
        return [
            'status' => (int)($answer['status'] ?? 0),
            'error' => (string)($answer['error'] ?? ''),
            'errno' => (int)($answer['errno'] ?? 0),
            'headers' => (array)($answer['headers'] ?? [])
        ];
    }
    /**
     * Asks the source for a new grant and takes it.
     *
     * @return array|null null when the grant is replaced; otherwise the
     *                    answer the request returns instead
     */
    private function _regrant(): ?array
    {
        $result = $this->_pull->requestGrant($this->_srv, (int)$this->_link['riRemoteImageID']);
        if (201 !== $result['status'] || 0 !== $result['errno'] || '' !== $result['error']) {
            // A network error is a cut (status 0 or errno); a refusal is
            // not, and fails the image.
            return [
                'status' => $result['status'],
                'error' => $result['error'],
                'errno' => $result['errno'],
                'headers' => []
            ];
        }
        $grant = $result['grant'];
        if (null === $grant) {
            return [
                'status' => 400,
                'error' => 'the source sent a grant that cannot be used',
                'errno' => 0,
                'headers' => []
            ];
        }
        if ($grant['generation'] !== $this->_grant['generation']
            || !hash_equals($this->_grant['manifest'], $grant['manifest'])
        ) {
            // The source moved on while this pull ran. Its staged files are
            // for the old copy; the next pass lists them against the new one.
            return [
                'status' => 0,
                'error' => sprintf(
                    'the source changed to generation %d while the pull ran',
                    $grant['generation']
                ),
                'errno' => 0,
                'headers' => []
            ];
        }
        // RemotePull::imageRefusal() checked the image row of the first
        // grant, so a renewal must not replace it (#3577).
        $grant['image'] = $this->_grant['image'];
        $this->_grant = $grant;
        return null;
    }
    /**
     * The manifest must hash to what the grant promised.
     *
     * @param string $body The manifest body, as received.
     *
     * @return string|null why it is refused; null when it matches
     */
    public function checkManifest(string $body): ?string
    {
        if (!hash_equals($this->_grant['manifest'], hash('sha256', $body))) {
            return _('The manifest does not match the grant');
        }
        return null;
    }
    /**
     * The link still exists and its server is still enabled.
     *
     * @return bool
     */
    public function eligible(): bool
    {
        $rows = RemotePull::rows(
            'SELECT `riID` FROM `remoteImages` JOIN `remoteServers` ON `rsID` = `riRemoteServerID` '
            . 'WHERE `riID` = :id AND `rsEnabled` = 1',
            [':id' => (int)$this->_link['riID']]
        );
        return [] !== $rows;
    }
    /**
     * Only a link that may replace the local files goes over them (#3647).
     *
     * @return bool
     */
    public function keepsLocalFiles(): bool
    {
        return !RemotePull::mayReplace($this->_link);
    }
    /**
     * Files were put in the folder before the first pull: a Conflict.
     *
     * @return void
     */
    public function foundLocalFiles(): void
    {
        RemotePull::set(
            'remoteImages',
            'riID',
            (int)$this->_link['riID'],
            [
                'riState' => RemoteImage::STATE_CONFLICT,
                'riMessage' => RemotePull::occupiedReason()
            ]
        );
    }
    /**
     * The link stays pulling (or moving) and shows the reason.
     *
     * @param string $message Why, one line.
     *
     * @return void
     */
    public function waiting(string $message): void
    {
        RemotePull::set(
            'remoteImages',
            'riID',
            (int)$this->_link['riID'],
            ['riMessage' => mb_substr($message, 0, 1000)]
        );
    }
    /**
     * The index and the applied size of the grant's image row, for a WIM
     * image (#3577). The source says them, so the pulled file is checked for
     * them.
     *
     * @return array|null null for a Partclone image
     */
    public function wimEdition(): ?array
    {
        $image = (array)($this->_grant['image'] ?? []);
        if (ImagingEngine::WIM !== RemotePull::imageEngine($image)) {
            return null;
        }
        $values = RemotePull::imageMetadata($image);
        return [
            'index' => (int)($values['wimIndex'] ?? 0),
            'appliedBytes' => (int)($values['wimAppliedBytes'] ?? 0)
        ];
    }
    /**
     * The gate of the move: lock the files, disable the image, then look for
     * a task and for a local capture.
     *
     * The order matters. A capture completes its task before its files land,
     * and holds the locks for both, so the locks come first. A task that
     * starts after the check but before the disable would read files while
     * they move, so the image is disabled before the check (a deploy of a
     * disabled image is refused). The state is moving only after every check,
     * because a pull that is moving is never asked for a conflict.
     *
     * A pull that was not moving yet puts the image back. One that already
     * was moving stays disabled (its folder holds files of two generations)
     * and waits.
     *
     * The path of the image can be that of an image in Recently Deleted since
     * the last pull (#3781). A move would replace the files that a restore
     * needs, so it waits: _otherImage().
     *
     * @param bool $changes True when the move changes the image folder.
     *
     * @return bool false when a task uses the image, a local capture is newer,
     *              FOG changes the engine of the image (#3643), or the
     *              folder has the files of another image
     */
    public function beforeMove(bool $changes): bool
    {
        $this->_changed = $changes;
        $imageID = (int)$this->_link['riLocalImageID'];
        $linkID = (int)$this->_link['riID'];
        $row = RemotePull::rows('SELECT * FROM `remoteImages` WHERE `riID` = :id', [':id' => $linkID])[0] ?? null;
        $image = RemotePull::rows(
            'SELECT `imageEnabled`, `imagePath` FROM `images` WHERE `imageID` = :id',
            [':id' => $imageID]
        )[0] ?? null;
        if (null === $row || null === $image || null === $this->_receiverFolder) {
            return false;
        }
        $this->_unlock = StorageNode::lockImageFiles(
            $imageID,
            (string)$this->_target->ip,
            $this->_receiverFolder,
            0
        );
        if (null === $this->_unlock) {
            RemotePull::set(
                'remoteImages',
                'riID',
                $linkID,
                ['riMessage' => _('Waiting: a capture, a WIM import or a remote pull is writing the files of this image')]
            );
            return false;
        }
        // Before anything of the image is written: FOG deletes the files of
        // this image, and no file may come in (#3643). A failed read throws,
        // and release() frees the locks.
        $refusal = Image::changingRefusal($imageID);
        if ('' === $refusal && !($this->_receiverIsCurrent)()) {
            $refusal = _('Waiting: the image storage placement changed');
        }
        if ('' === $refusal && $changes) {
            $refusal = (string)$this->_otherImage($imageID, (string)$image['imagePath'], (string)$row['riLastAttempt']);
        }
        if ('' !== $refusal) {
            RemotePull::set('remoteImages', 'riID', $linkID, ['riMessage' => $refusal]);
            return false;
        }
        $resume = RemoteImage::STATE_MOVING === (string)$row['riState'];
        $stop = null;
        $passed = false;
        try {
            if ($changes) {
                RemotePull::set('images', 'imageID', $imageID, ['imageEnabled' => 0]);
                $stop = $this->taskActive($imageID)
                    ? ['riMessage' => _('Waiting: a task uses this image')]
                    : null;
            }
            $this->_generation = RemotePull::imageGeneration($imageID);
            if (null === $stop && !$resume) {
                $reason = RemotePull::conflict(
                    $row,
                    $this->_generation,
                    $this->_pull->localManifest($imageID, $this->_generation)
                );
                $stop = null === $reason ? null : ['riState' => RemoteImage::STATE_CONFLICT, 'riMessage' => $reason];
            }
            $passed = null === $stop;
        } finally {
            // The image goes back to what it was at entry. A first pull
            // created it disabled: riWasEnabled is the source's value and
            // must not enable an image with no files yet.
            if (!$passed && $changes && !$resume) {
                RemotePull::set('images', 'imageID', $imageID, ['imageEnabled' => (int)$image['imageEnabled']]);
            }
        }
        if (null !== $stop) {
            RemotePull::set('remoteImages', 'riID', $linkID, $stop);
            return false;
        }
        // Nothing to move and nothing to delete: the image is not touched.
        if (!$changes) {
            return true;
        }
        $set = ['riState' => RemoteImage::STATE_MOVING];
        // A resume never overwrites riWasEnabled. Neither does the first pull
        // of a picked image: it was created disabled, and riWasEnabled holds
        // what the source had (ADR 0055, decision 6).
        if (!$resume && null !== $row['riLastSuccess']) {
            $set['riWasEnabled'] = (int)$image['imageEnabled'];
        }
        RemotePull::set('remoteImages', 'riID', $linkID, $set);
        (new ImageVerificationManager())->record(
            $imageID,
            (int)$this->_target->id,
            ['state' => ImageIntegrity::PULLING, 'lastAttempt' => self::storageNow()]
        );
        return true;
    }
    /**
     * Says why the move would replace the files of another image (#3781).
     *
     * An image inside the folder is left out of the pull (#3549). One that
     * came back from Recently Deleted after this pull read those folders is
     * not, so it stops this pull, and the next one leaves it out.
     *
     * A live image with the same folder always stops it: that image came back
     * from Recently Deleted, or shares the folder since before #3629. Each
     * pull would replace its files.
     *
     * @param int    $imageID The local image.
     * @param string $path    Its path.
     * @param string $began   When this pull began, as stored.
     *
     * @throws \PDOException when the live images cannot be read
     *
     * @return string|null null when the folder is free. Stored for every
     *                     viewer of the link, so it names no image
     */
    private function _otherImage(int $imageID, string $path, string $began): ?string
    {
        $place = [(int)$this->_target->storagegroupID, (string)$this->_target->ip, $this->_receiverRoot];
        $live = function () use ($path, $imageID): array {
            return StoragePaths::imagesAtRoot($this->_target, $this->_receiverRoot, $path, $imageID);
        };
        $refusal = Image::deletedImageRefusal($path, [$place], $path, $imageID, $began, false, $live);
        if (null !== $refusal) {
            return $refusal;
        }
        foreach ($live() as $other) {
            if ($other['id'] !== $imageID && $other['path'] === StorageNode::plainPath($path)) {
                return sprintf(
                    _('Another image now has its files in the folder %s. Change the path of this image. Nothing was moved or deleted.'),
                    $path
                );
            }
        }
        return null;
    }
    /**
     * Releases the locks of beforeMove(). RemotePull calls it when the
     * pull has ended, in every way.
     *
     * @return void
     */
    public function release(): void
    {
        if (null !== $this->_unlock) {
            ($this->_unlock)();
            $this->_unlock = null;
        }
    }
    /**
     * Whether a unicast task or a multicast session uses the image. A test
     * replaces it.
     *
     * @param int $imageID The local image.
     *
     * @return bool
     */
    protected function taskActive(int $imageID): bool
    {
        $states = array_merge(self::getQueuedStates(), [self::getProgressState()]);
        $binds = [':image' => $imageID];
        $marks = [];
        foreach (array_values($states) as $i => $state) {
            $marks[] = ':s' . $i;
            $binds[':s' . $i] = (int)$state;
        }
        $list = implode(',', $marks);
        return [] !== RemotePull::rows(
            'SELECT `taskID` FROM `tasks` WHERE `taskImageID` = :image '
            . 'AND `taskStateID` IN (' . $list . ') LIMIT 1',
            $binds
        ) || [] !== RemotePull::rows(
            'SELECT `msID` FROM `multicastSessions` WHERE `msImage` = :image '
            . 'AND `msState` IN (' . $list . ') LIMIT 1',
            $binds
        );
    }
    /**
     * Records a finished pull in one transaction.
     *
     * The local generation goes up by one, the manifest of the pulled files
     * is recorded for it and the older ones go, the local master's row is
     * Verified at it, the image is enabled as it was, and the link is idle at
     * the source's generation. Only a pull that moved no file and removed no
     * file, at the generation the link already records (a re-run after a
     * crash that came after the commit) can only fill a missing capture time.
     *
     * A WIM file that was neither captured nor imported is not Verified
     * (WimImport::isUnknown()): the row is what a verification writes for it.
     *
     * @param int   $generation The source's generation.
     * @param array $files      path => ['size', 'sha256'].
     * @param array $stats      started, readAt, capture (the text of the
     *                          pulled image.json, for a WIM image).
     *
     * @return string done, or stopped when the link is gone, a capture ended
     *                meanwhile, or FOG changes the engine of the image (#3643)
     */
    public function done(int $generation, array $files, array $stats): string
    {
        if (!$this->eligible()) {
            return 'stopped';
        }
        $imageID = (int)$this->_link['riLocalImageID'];
        $linkID = (int)$this->_link['riID'];
        $done = true;
        self::$DB->transaction(function () use ($generation, $files, $stats, $imageID, $linkID, &$done) {
            // First, and with the lock of the row: the change of the engine
            // can start after beforeMove(), and then the state must stay as
            // it is (#3643).
            $changing = '' !== Image::changingRefusal($imageID, ' FOR UPDATE');
            $row = RemotePull::rows('SELECT * FROM `remoteImages` WHERE `riID` = :id', [':id' => $linkID])[0];
            // The lock went with a lost database connection, or a writer does
            // not take it. The generation and the file list of that copy stay.
            $done = !$changing
                && (null === $this->_generation || RemotePull::imageGeneration($imageID) === $this->_generation)
                && null !== $this->_receiverIsCurrent && ($this->_receiverIsCurrent)();
            if (!$done) {
                if (RemoteImage::STATE_MOVING === (string)$row['riState']) {
                    RemotePull::set('images', 'imageID', $imageID, ['imageEnabled' => (int)$row['riWasEnabled']]);
                }
                RemotePull::set(
                    'remoteImages',
                    'riID',
                    $linkID,
                    [
                        'riState' => RemoteImage::STATE_CONFLICT,
                        'riMessage' => RemotePull::changedReason()
                    ]
                );
                return;
            }
            $now = self::storageNow();
            $values = [
                'riRemoteGeneration' => $generation,
                'riPullGeneration' => null,
                'riState' => RemoteImage::STATE_IDLE,
                'riPullRequested' => 0,
                'riMessage' => ''
            ];
            $recorded = null !== $row['riRemoteGeneration'] && $generation === (int)$row['riRemoteGeneration'];
            $moved = $this->_changed || RemoteImage::STATE_MOVING === (string)$row['riState'];
            $local = (int)$row['riLocalGeneration'];
            if ($moved || !$recorded) {
                $local = RemotePull::imageGeneration($imageID) + 1;
                $manifests = new ImageManifestFileManager();
                $manifests->replace($imageID, $local, $files, null, true);
                $manifests->purgeOlder($imageID, $local);
                // The pull is complete, so the image has data again (#3690).
                RemotePull::set(
                    'images',
                    'imageID',
                    $imageID,
                    ['imageGeneration' => $local, 'imageDataState' => ImagingEngine::DATA_READY]
                );
                // The source's own architecture, sector size, size and
                // capture time follow its new generation (#3050), and so do
                // the compression, the index and the applied size of a WIM
                // image (#3577).
                $meta = [];
                foreach (RemotePull::imageMetadata((array)($this->_grant['image'] ?? [])) as $key => $value) {
                    $meta[RemotePull::IMAGE_METADATA[$key]] = $value;
                }
                if ($recorded) {
                    unset($meta['imageDateTime']);
                }
                if ([] !== $meta) {
                    RemotePull::set('images', 'imageID', $imageID, $meta);
                }
                // A capture that replaces this generation archives it with
                // these settings. Without them, a restore gets index 1 and
                // applied size 0 (#3577).
                (new ImageArchiveManager())->recordCaptureSettings(new Image($imageID));
                // The files landed on the master of the group the server is
                // set to pull into. When that is not the image's primary
                // group, it holds the newest copy, and replication copies
                // from there (#2961). A group the image is not in changes
                // nothing. It is in this transaction, so a failure leaves
                // no flag behind.
                // The files and the generation are already in place, so the
                // flag is landed at once, not landing.
                $pullGroup = (int)$this->_target->storagegroupID;
                ImageSource::promote($imageID, $pullGroup);
                ImageSource::landed($imageID, $pullGroup);
                (new ImageVerificationManager())->record(
                    $imageID,
                    (int)$this->_target->id,
                    $this->_verificationValues($local, $files, $stats)
                );
                // The image is enabled as it was only when this pull moved or
                // removed a file, resumed a move, or is the first pull. A pull
                // that touched nothing leaves the admin's choice as it is.
                if ($moved || null === $row['riLastSuccess']) {
                    RemotePull::set('images', 'imageID', $imageID, ['imageEnabled' => (int)$row['riWasEnabled']]);
                }
                // The same body the manifest route serves for the local copy
                // (decision 14): the conflict check compares this value.
                $body = ContentEndpoint::manifestBody(
                    $imageID,
                    $local,
                    ['rows' => [ContentToken::class, 'rows']]
                );
                $values += [
                    'riLocalGeneration' => $local,
                    'riManifestSha256' => null === $body ? '' : hash('sha256', $body),
                    'riLastSuccess' => $now
                ];
            }
            if ($recorded && null !== $row['riLastSuccess']) {
                RemotePull::backfillGrantedCaptureTime($imageID, $local, $this->_grant['image']['createdTime'] ?? null);
            }
            RemotePull::set('remoteImages', 'riID', $linkID, $values);
        });
        return $done ? 'done' : 'stopped';
    }
    /**
     * The verification row of a finished pull: Verified, or what
     * ImageVerify writes for a WIM file that was not captured or imported.
     *
     * @param int   $generation The local generation.
     * @param array $files      path => ['size', 'sha256'].
     * @param array $stats      started, readAt, capture.
     *
     * @return array the fields of ImageVerificationManager::record()
     */
    private function _verificationValues(int $generation, array $files, array $stats): array
    {
        $image = (array)($this->_grant['image'] ?? []);
        $values = ImagePull::verifiedValues(
            $generation,
            (int)$stats['started'],
            $this->_pull->clock(),
            $stats['readAt'] ?? null
        );
        if (!WimImport::isUnknown(
            (string)RemotePull::imageEngine($image),
            (int)(RemotePull::imageMetadata($image)['wimAppliedBytes'] ?? 0),
            $files,
            $stats['capture'] ?? null
        )) {
            return $values;
        }
        // No read of a good copy: lastSuccess and readAt stay as they were.
        unset($values['lastSuccess'], $values['lastSuccessGeneration'], $values['readAt']);
        return [
            'state' => ImageIntegrity::NOT_VERIFIED,
            'message' => WimImport::unknownText()
        ] + $values;
    }
    /**
     * Records a pull that failed for good. A pull that was moving stays
     * moving, so the next pass finishes it: the image is disabled and its
     * folder holds files of two generations. Any other pull is failed, with
     * the grant's generation in riPullGeneration. An auto link in state
     * failed does not run again at that listed generation; it runs when the
     * source's generation changes, and Pull now (riPullRequested) runs it at
     * any time.
     *
     * @param string $message    Why, one line.
     * @param int    $generation The generation.
     * @param int    $started    When the image started.
     *
     * @return string failed, or stopped when the link is gone
     */
    public function failed(string $message, int $generation, int $started): string
    {
        return $this->_record('failed', $message);
    }
    /**
     * Records a pull the network cut: the state stays pulling (or moving) and
     * the message says it is paused. The staged files stay.
     *
     * @param string $message    Why, one line.
     * @param int    $generation The generation.
     * @param int    $started    When the image started.
     *
     * @return string cut, or stopped when the link is gone
     */
    public function cut(string $message, int $generation, int $started): string
    {
        return $this->_record('cut', $message);
    }
    /**
     * A remote link shows a cut as a pause.
     *
     * @return bool true
     */
    public function pausesOnCut(): bool
    {
        return true;
    }
    /**
     * The one write of failed() and cut(). The message is the whole sentence
     * the pull made; the link's state says whether it is paused or failed.
     *
     * @param string $result failed or cut.
     * @param string $why    The reason.
     *
     * @return string $result, or stopped
     */
    private function _record(string $result, string $why): string
    {
        if (!$this->eligible()) {
            return 'stopped';
        }
        $linkID = (int)$this->_link['riID'];
        $row = RemotePull::rows('SELECT `riState` FROM `remoteImages` WHERE `riID` = :id', [':id' => $linkID])[0] ?? null;
        $state = null === $row ? RemoteImage::STATE_PULLING : (string)$row['riState'];
        $values = [
            'riMessage' => mb_substr($why, 0, 1000),
            'riLastAttempt' => self::storageNow()
        ];
        if (RemoteImage::STATE_MOVING !== $state) {
            $values['riState'] = 'cut' === $result ? RemoteImage::STATE_PULLING : RemoteImage::STATE_FAILED;
            if ('failed' === $result) {
                $values['riPullRequested'] = 0;
                // The listed generation this failure is for (the grant's, not
                // the pull's local one): the pass skips an auto link at it.
                $values['riPullGeneration'] = (int)$this->_grant['generation'];
            }
        }
        RemotePull::set('remoteImages', 'riID', $linkID, $values);
        return $result;
    }
}
