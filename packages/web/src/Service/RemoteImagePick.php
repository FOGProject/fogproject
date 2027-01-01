<?php

namespace FOG\Service;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Base\FOGPage;
use FOG\Exception\DuplicateKey;
use FOG\Items\Image;
use FOG\Items\RemoteImage;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Util\ImagingEngine;
use FOG\Util\StoragePools;

/**
 * Makes a local image from an image of a remote FOG server, and links the two.
 *
 * Two callers use it: Pick on the Remote FOG Servers page, and the pull pass
 * when a server has "Pull all images that this server offers" on (#3089). The
 * caller checks the permissions. Each refusal here is an exception whose text
 * is for the user and whose code is the HTTP status.
 *
 * @category RemoteImagePick
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class RemoteImagePick extends FOGBase
{
    /**
     * The longest image name, in characters (images.imageName is varchar(40)).
     *
     * @var int
     */
    const NAME_MAX = 40;

    /**
     * RemotePull::localMaster() for the user. A group that the user cannot see,
     * or whose master node the user cannot see, reads as a missing one (#4165).
     *
     * @param int         $groupID The storage group.
     * @param string|null $why     as RemotePull::localMaster(). It names a node,
     *                             so it is null when the user cannot see each
     *                             master node of the group (#4571).
     *
     * @return object|null
     */
    public static function seenMaster(int $groupID, ?string &$why = null)
    {
        $why = null;
        if (null !== StoragePools::hiddenGroup([$groupID])) {
            return null;
        }
        $master = RemotePull::localMaster($groupID, $why);
        if (null !== $why) {
            // hiddenGroup() looks at the first master node only.
            foreach ((array)Route::getIds('storagenode', ['storagegroupID' => $groupID, 'isEnabled' => 1, 'isMaster' => 1]) as $id) {
                if (!Authorization::objectInScope('storagenode', (int)$id)) {
                    $why = null;
                }
            }
        }
        return $master;
    }

    /**
     * The refusal of a storage group that seenMaster() did not give.
     *
     * @param string|null $why What seenMaster() set, if anything.
     *
     * @return \Exception
     */
    public static function noMaster(?string $why = null): \Exception
    {
        return new \Exception(
            $why ?? _('The master node of the storage group is not on this machine.'),
            HTTPResponseCodes::HTTP_CONFLICT
        );
    }

    /**
     * Whether a local image has this name.
     *
     * @param string $name The image name.
     *
     * @return bool
     */
    public static function nameTaken(string $name): bool
    {
        return [] !== RemotePull::rows('SELECT `imageID` FROM `images` WHERE `imageName` = :n', [':n' => $name]);
    }

    /**
     * A local image path that is allowed: the source name made safe, then
     * with a number.
     *
     * @param string $name The source name.
     * @param string $root The target storage root.
     *
     * @return string
     */
    public static function freePath(string $name, string $root): string
    {
        $safe = trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '_', $name), '._');
        if ('' === $safe) {
            $safe = 'image';
        }
        $try = $safe;
        for ($i = 2; $i < 1000; $i++) {
            // 0: a proposal does not look in Recently Deleted. When that read
            // fails it refuses every name, and assertFree() asks it anyway.
            if (null === RemotePull::localPathAllowed($try, $root, 0)) {
                return $try;
            }
            $try = $safe . '-' . $i;
        }
        return $try;
    }

    /**
     * Whether an image of a server has a link.
     *
     * @param int $serverID The server.
     * @param int $remoteID The image on the source.
     *
     * @return bool
     */
    public static function linked(int $serverID, int $remoteID): bool
    {
        return [] !== RemotePull::rows(
            'SELECT `riID` FROM `remoteImages` WHERE `riRemoteServerID` = :s AND `riRemoteImageID` = :r',
            [':s' => $serverID, ':r' => $remoteID]
        );
    }

    /**
     * The refusal of an image that has a link.
     *
     * @return \Exception
     */
    public static function pickedAlready(): \Exception
    {
        return new \Exception(_('This image is picked already.'), HTTPResponseCodes::HTTP_CONFLICT);
    }

    /**
     * The checks on this server, which need no answer of the source: the name,
     * the path and the link.
     *
     * @param array  $row      The remoteServers row.
     * @param int    $remoteID The image on the source.
     * @param string $name     The name of the new image.
     * @param string $path     Its path.
     * @param string $root     The target storage root.
     *
     * @throws \Exception The refusal.
     *
     * @return void
     */
    public static function assertFree(array $row, int $remoteID, string $name, string $path, string $root): void
    {
        if ('' === $name || mb_strlen($name) > self::NAME_MAX) {
            throw new \Exception(
                sprintf(_('The image name must be 1 to %d characters.'), self::NAME_MAX),
                '' === $name ? HTTPResponseCodes::HTTP_BAD_REQUEST : HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        if ($name !== RemotePull::storable($name)) {
            throw new \Exception(
                _('FOG cannot store a character of the image name, such as an emoji. Use another name.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        if (self::nameTaken($name)) {
            throw new \Exception(
                sprintf(_('An image named %s exists already.'), $name),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        $reason = RemotePull::localPathAllowed($path, $root, (int)$row['rsStorageGroupID']);
        if (null !== $reason) {
            throw new \Exception($reason, HTTPResponseCodes::HTTP_CONFLICT);
        }
        if (self::linked((int)$row['rsID'], $remoteID)) {
            throw self::pickedAlready();
        }
    }

    /**
     * Checks the definition that the source sent, and finds what it names here.
     *
     * @param array $definition The image row of the grant.
     *
     * @throws \Exception The refusal.
     *
     * @return array osID, imageTypeID and imagePartitionTypeID of this server
     */
    public static function references(array $definition): array
    {
        $reason = RemotePull::imageRefusal($definition, null);
        if (null !== $reason) {
            throw new \Exception($reason, HTTPResponseCodes::HTTP_CONFLICT);
        }
        $ids = [];
        foreach ([
            'osID' => ['OS', _('This server has no operating system named %s.')],
            'imageTypeID' => ['ImageType', _('This server has no image type named %s.')],
            'imagePartitionTypeID' => ['ImagePartitionType', _('This server has no partition type named %s.')]
        ] as $key => $meta) {
            $unresolved = [];
            $found = FOGPage::resolveAssociationIds($meta[0], 'name', [(string)($definition[$key] ?? '')], $unresolved);
            if ([] === $found) {
                throw new \Exception(
                    sprintf(
                        $meta[1],
                        (string)($definition[$key] ?? '')
                    ),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            $ids[$key] = $found[0];
        }
        return $ids;
    }

    /**
     * Creates the image, its primary group and its link, inside the
     * transaction of the caller. The image is disabled, with Allow remote pull
     * off, and riWasEnabled keeps the source's flag; the first successful pull
     * restores it.
     *
     * @param array  $row        The remoteServers row.
     * @param int    $remoteID   The image on the source.
     * @param string $remoteName Its name there.
     * @param string $name       The name of the new image.
     * @param string $path       Its path.
     * @param int    $auto       1 to follow each new generation.
     * @param array  $definition The image row of the grant.
     * @param array  $ids        What references() found for it.
     *
     * @throws DuplicateKey When the image got a link meanwhile.
     * @throws \Exception   When a save fails.
     *
     * @return int The new image.
     */
    public static function create(
        array $row,
        int $remoteID,
        string $remoteName,
        string $name,
        string $path,
        int $auto,
        array $definition,
        array $ids
    ): int {
        $format = (int)($definition['format'] ?? 0);
        $compress = (int)($definition['compress'] ?? 6);
        $groupID = (int)$row['rsStorageGroupID'];
        $Image = (new Image())
            ->set('name', $name)
            ->set('description', RemotePull::storable((string)($definition['description'] ?? '')))
            ->set('osID', $ids['osID'])
            ->set('path', $path)
            ->set('imageTypeID', $ids['imageTypeID'])
            ->set('imagePartitionTypeID', $ids['imagePartitionTypeID'])
            ->set('format', $format >= Image::FORMAT_MIN && $format <= Image::FORMAT_MAX ? $format : 0)
            ->set('compress', $compress >= 0 && $compress <= 22 ? $compress : 6)
            ->set('isEnabled', 0)
            ->set('allowRemotePull', 0)
            // Fixed from here on: no later pull changes it (#3577).
            ->set('engine', RemotePull::imageEngine($definition))
            ->addGroup([$groupID]);
        // The architecture, sector size, size and capture time of
        // the source image (#3050), and the three values of a WIM
        // image (#3577). A key the source did not send stays unset.
        foreach (RemotePull::imageMetadata($definition) as $key => $value) {
            $Image->set($key, $value);
        }
        // The recovery partition option (#3578) and the Fast
        // Startup option (#3790) are copied here only. What a
        // deploy does is a choice of the server that deploys, so
        // no later pull changes them. Only a WIM image has a
        // recovery partition; both engines have the other (#4014).
        $options = ImagingEngine::WIM === $Image->get('engine')
            ? ['wimRecovery', 'wimFastStartupOff']
            : ['wimFastStartupOff'];
        foreach ($options as $key) {
            if (1 === (int)($definition[$key] ?? 0)) {
                $Image->set($key, 1);
            }
        }
        // The boot entry cleanup (#3989) too. A WIM deploy has
        // none. Any other value than 1 or 2 stays off here.
        if (ImagingEngine::PARTCLONE === $Image->get('engine')
            && in_array($definition['cleanBootEntries'] ?? 0, [1, '1', 2, '2'], true)
        ) {
            $Image->set('cleanBootEntries', (int)$definition['cleanBootEntries']);
        }
        $failed = _('Add image failed!');
        try {
            $saved = $Image->plainInsert()->save();
        } catch (DuplicateKey $e) {
            throw new \Exception($failed . ' ' . $e->sentence());
        }
        if (!$saved) {
            throw new \Exception($failed, HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR);
        }
        Image::setPrimaryGroup($groupID, $Image->get('id'));
        // A plain insert: a second link of the same source image must not
        // move the first one to this image.
        $Link = (new RemoteImage())
            ->plainInsert()
            ->set('remoteServerID', (int)$row['rsID'])
            ->set('remoteImageID', $remoteID)
            ->set('remoteName', RemotePull::storable($remoteName, 255))
            ->set('localImageID', (int)$Image->get('id'))
            ->set('auto', $auto)
            ->set('pullRequested', 1)
            ->set('wasEnabled', (int)(1 === (int)($definition['isEnabled'] ?? 1)))
            ->set('state', RemoteImage::STATE_NEW)
            ->set('message', '');
        if (!$Link->save()) {
            throw new \Exception(_('The link could not be saved.'), HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR);
        }
        // Handled: when the link goes, the pull pass does not add the image
        // again (#3089).
        RemotePull::write(
            'INSERT INTO `remoteImageOffers` (`rioRemoteServerID`, `rioRemoteImageID`) VALUES (:s, :r) '
            . "ON DUPLICATE KEY UPDATE `rioReason` = ''",
            [':s' => (int)$row['rsID'], ':r' => $remoteID]
        );
        return (int)$Image->get('id');
    }
}
