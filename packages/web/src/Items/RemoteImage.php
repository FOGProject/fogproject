<?php
/**
 * The link between one remote image and the local image it became.
 *
 * PHP version 7.4+
 *
 * @category RemoteImage
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Router\HTTPResponseCodes;
use FOG\Util\WimEdition;

/**
 * The link between one remote image and the local image it became.
 *
 * ADR 0055, slice 3b. One row per picked image: the remote server and image
 * ids, the local image id, the generations on each side, and the pull state
 * (new, pulling, moving, idle, conflict, gone or failed). message holds the
 * last result in words, never a response body.
 *
 * @category RemoteImage
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class RemoteImage extends FOGController
{
    /**
     * The state of a link that no pull has started.
     *
     * @var string
     */
    const STATE_NEW = 'new';
    /**
     * The state of a link whose files are being fetched and staged.
     *
     * @var string
     */
    const STATE_PULLING = 'pulling';
    /**
     * The state of a link whose staged files are moving into the image folder.
     *
     * @var string
     */
    const STATE_MOVING = 'moving';
    /**
     * The state of a link whose last pull finished.
     *
     * @var string
     */
    const STATE_IDLE = 'idle';
    /**
     * The state of a link whose local copy changed since the last pull.
     *
     * @var string
     */
    const STATE_CONFLICT = 'conflict';
    /**
     * The state of a link whose source no longer offers the image.
     *
     * @var string
     */
    const STATE_GONE = 'gone';
    /**
     * The state of a link whose last pull failed.
     *
     * @var string
     */
    const STATE_FAILED = 'failed';

    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'remoteImages';

    /**
     * Friendly names to column names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'riID',
        'remoteServerID' => 'riRemoteServerID',
        'remoteImageID' => 'riRemoteImageID',
        'remoteName' => 'riRemoteName',
        'localImageID' => 'riLocalImageID',
        'remoteGeneration' => 'riRemoteGeneration',
        'localGeneration' => 'riLocalGeneration',
        'pullGeneration' => 'riPullGeneration',
        'manifestSha256' => 'riManifestSha256',
        'auto' => 'riAuto',
        'pullRequested' => 'riPullRequested',
        'wasEnabled' => 'riWasEnabled',
        'state' => 'riState',
        'message' => 'riMessage',
        'lastAttempt' => 'riLastAttempt',
        'lastSuccess' => 'riLastSuccess',
        'createdTime' => 'riCreated'
    ];

    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'remoteServerID',
        'remoteImageID',
        'localImageID'
    ];

    /**
     * Saves the link.
     *
     * @throws \InvalidArgumentException code 400 for an edition of a WIM file,
     *                                   which has no files of its own (#3571)
     * @throws \Exception                code 409 for an image whose engine FOG
     *                                   changes (#3643)
     *
     * @return bool|object
     */
    public function save()
    {
        if ($this->isDirty('localImageID')) {
            $imageID = (int)$this->get('localImageID');
            WimEdition::assertNotPulled($imageID);
            $refusal = Image::changingRefusal($imageID);
            if ('' !== $refusal) {
                throw new \Exception($refusal, HTTPResponseCodes::HTTP_CONFLICT);
            }
        }
        return parent::save();
    }
}
