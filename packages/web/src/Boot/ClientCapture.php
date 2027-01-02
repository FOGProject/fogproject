<?php

namespace FOG\Boot;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Items\BootPin;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\NodeAddress;
use FOG\Items\OS;
use FOG\Items\StorageGroup;
use FOG\Items\TaskType;
use FOG\Items\User;
use FOG\Router\Route;
use FOG\Util\ImagingEngine;

/** A boot menu confirmation and the native capture task it admits. */
final class ClientCapture extends FOGBase
{
    public static function compatibleInit(string $file): bool
    {
        $digest = strtolower(trim((string)self::getSetting('FOG_CLIENT_CAPTURE_INIT_SHA256')));
        if (!preg_match('/\A[0-9a-f]{64}\z/', $digest)
            || !preg_match('/\A[a-zA-Z0-9_.-]+[.]xz\z/', $file)
        ) {
            return false;
        }
        $path = FOG_WEB_DIR . '/service/ipxe/' . $file;
        return is_file($path) && @hash_file('sha256', $path) === $digest;
    }

    public static function mayCapture(Host $host, User $user): bool
    {
        return $host->isValid() && !$host->get('pending') && !$host->isMaintenanceOnly()
            && !$host->get('mac')->isImageIgnored()
            && $user->can('host.task')
            && Authorization::canTaskType(TaskType::CAPTURE, (int)$user->get('id'))
            && Authorization::objectInScope('host', (int)$host->get('id'), (int)$user->get('id'));
    }

    /**
     * Whether a person may capture a host into an image. The web page captures
     * only into the image of the host, and to change that one takes host.edit.
     * So an image of another computer takes it here too. An image that waits
     * for its first data has nothing to lose.
     */
    public static function mayUseImage(Image $image, User $user, Host $host): bool
    {
        return $image->isValid() && (bool)$image->get('isEnabled') && !$image->get('protected')
            && in_array((string)$image->get('engine'), ['', 'partclone'], true)
            // FOS finds the operating system on one source disk.
            && 'mpa' !== $image->getImageType()->get('type')
            && BootPin::imageInScope((int)$image->get('id'), (int)$user->get('id'))
            && ((int)$host->get('imageID') === (int)$image->get('id')
                || ImagingEngine::DATA_AWAITING === (int)$image->get('dataState')
                || $user->can('host.edit'));
    }

    public static function draftImage(string $name, string $description, int $osID, int $groupID, User $user): Image
    {
        $name = trim($name);
        $description = trim($description);
        if (!$user->can('image.create')
            || !Authorization::objectInScope('storagegroup', $groupID, (int)$user->get('id'))
        ) {
            throw new \RuntimeException(_('You may not create an image in this storage group.'));
        }
        // Generate one directory component and let Image::save() check
        // native folder ownership, reserved paths and database uniqueness.
        $path = trim((string)preg_replace('/[^a-zA-Z0-9_-]+/', '-', $name), '-_');
        if ('' === $path || !preg_match('/\A[^\p{C}]{1,40}\z/u', $name)
            || !preg_match('/\A[^\p{C}]{0,255}\z/u', $description)
            || ($osID !== 0 && !(new OS($osID))->isValid()) || !(new StorageGroup($groupID))->isValid()
        ) {
            throw new \RuntimeException(_('Enter a valid image name, description, operating system and storage group.'));
        }
        return (new Image())
            ->set('name', $name)
            ->set('description', $description)
            ->set('path', $path)
            ->set('createdBy', $user->get('name'))
            ->set('osID', $osID ?: null)
            ->set('detectOS', $osID === 0 ? 1 : 0)
            ->set('imageTypeID', 1)
            ->set('imagePartitionTypeID', 1)
            ->set('isEnabled', 1)
            ->set('engine', 'partclone')
            ->set('format', 5)
            ->set('compress', 6)
            ->addGroup($groupID);
    }

    /** Read raw values for a summary. The renderer encodes each displayed field. */
    public static function selection(Image $image, int $newGroup = 0): array
    {
        return [
            'image' => (int)$image->get('id'),
            'name' => (string)$image->get('name'),
            'description' => (string)$image->get('description'),
            'path' => (string)$image->get('path'),
            'os' => (int)$image->get('osID'),
            'detectOS' => $image->detectsOS(),
            'type' => (int)$image->get('imageTypeID'),
            'partitionType' => (int)$image->get('imagePartitionTypeID'),
            'format' => (int)$image->get('format'),
            'compression' => (int)$image->get('compress'),
            'architecture' => (int)$image->get('archID'),
            'generation' => (int)$image->get('generation'),
            'group' => $newGroup ?: (int)$image->getStorageGroup()->get('id'),
        ];
    }

    /**
     * What a waiting capture would replace, and how. Not the name, the
     * description or the operating system: an edit of those does not stop a
     * capture that waits (CaptureOSAdmission::authorize()).
     */
    public static function fingerprint(Image $image): string
    {
        $target = array_intersect_key(
            self::selection($image),
            array_flip(['image', 'path', 'type', 'partitionType', 'format', 'generation', 'group'])
        );
        return hash('sha256', json_encode($target, JSON_THROW_ON_ERROR));
    }

    public static function prepare(Host $host, User $user, array $selection): string
    {
        if (!self::mayCapture($host, $user) || $host->get('task')->isValid()) {
            throw new \RuntimeException(_('This host cannot start a capture now.'));
        }
        $token = bin2hex(random_bytes(32));
        $db = self::$DB->link();
        $db->exec('DELETE FROM clientCaptureRequests WHERE ccTask IS NULL AND ccExpires < UTC_TIMESTAMP()');
        $db->prepare(
            'INSERT INTO clientCaptureRequests (ccToken,ccHost,ccUser,ccSelection,ccExpires)'
            . ' VALUES (?, ?, ?, ?, UTC_TIMESTAMP() + INTERVAL 10 MINUTE)'
        )->execute([
            $token, (int)$host->get('id'), (int)$user->get('id'),
            json_encode($selection, JSON_THROW_ON_ERROR),
        ]);
        return $token;
    }

    /**
     * A consumed confirmation always names its original task. No retry of
     * this request can create another image or task, even after checkout.
     *
     * @return array{overwrite: string}|array{task: int}|array{canceled: true}|array{alreadyStarted: true}
     */
    public static function confirm(Host $host, User $user, string $token, string $action): array
    {
        if (!preg_match('/\A[0-9a-f]{64}\z/', $token) || !self::mayCapture($host, $user)) {
            throw new \RuntimeException(_('This capture confirmation is unavailable.'));
        }
        $hostID = (int)$host->get('id');
        return self::$DB->retryTransaction(static function () use ($hostID, $user, $token, $action): array {
            $db = self::$DB->link();
            $request = $db->prepare(
                'SELECT *, (ccExpires >= UTC_TIMESTAMP()) AS isValid FROM clientCaptureRequests'
                . ' WHERE ccToken = ? AND ccHost = ? AND ccUser = ? FOR UPDATE'
            );
            $request->execute([$token, $hostID, (int)$user->get('id')]);
            $row = $request->fetch(\PDO::FETCH_ASSOC);
            $request->closeCursor();
            if (!$row) {
                throw new \RuntimeException(_('This capture confirmation is unavailable.'));
            }
            if (null !== $row['ccTask']) {
                if ($action === 'cancel') {
                    return ['alreadyStarted' => true];
                }
                return ['task' => (int)$row['ccTask']];
            }
            if ($action === 'cancel') {
                $db->prepare('DELETE FROM clientCaptureRequests WHERE ccToken = ?')->execute([$token]);
                return ['canceled' => true];
            }
            if (!(bool)$row['isValid']) {
                throw new \RuntimeException(_('This capture confirmation has expired.'));
            }

            $selection = json_decode($row['ccSelection'], true, 512, JSON_THROW_ON_ERROR);
            $imageID = (int)$selection['image'];
            Host::lockRows([$hostID]);
            if ($imageID > 0) {
                $lock = $db->prepare('SELECT imageID FROM images WHERE imageID = ? FOR UPDATE');
                $lock->execute([$imageID]);
                $lock->closeCursor();
            }
            // Take both row locks before the transaction's first consistent
            // read. Waiting for another confirmation must see its task.
            $host = new Host($hostID);
            if (!self::mayCapture($host, $user) || $host->get('task')->isValid()) {
                throw new \RuntimeException(_('This host cannot start a capture now.'));
            }
            if ($imageID > 0) {
                $image = new Image($imageID);
                if (!self::mayUseImage($image, $user, $host) || self::selection($image) !== $selection) {
                    throw new \RuntimeException(_('The image changed or is no longer available. Select it again.'));
                }
                if ($action === 'confirm') {
                    $db->prepare('UPDATE clientCaptureRequests SET ccStage = 1 WHERE ccToken = ?')
                        ->execute([$token]);
                    return ['overwrite' => (string)$image->get('name')];
                }
                if ($action !== 'overwrite' || (int)$row['ccStage'] !== 1) {
                    throw new \RuntimeException(_('Confirm replacement of the selected image first.'));
                }
                $refusal = Image::changingRefusal($imageID);
                if ('' !== $refusal) {
                    throw new \RuntimeException($refusal);
                }
                Image::assertNoneMoving([$imageID]);
            } else {
                if ($action !== 'confirm') {
                    throw new \RuntimeException(_('Confirm creation of the selected image first.'));
                }
                $image = self::draftImage(
                    $selection['name'],
                    $selection['description'],
                    $selection['os'],
                    $selection['group'],
                    $user
                );
                $image->plainInsert();
                if (!$image->save()) {
                    throw new \RuntimeException(_('Could not create the image.'));
                }
                $imageID = (int)$image->get('id');
                Image::setPrimaryGroup($selection['group'], $imageID);
                if (!self::mayUseImage(new Image($imageID), $user, $host)) {
                    throw new \RuntimeException(_('The new image is outside your site scope.'));
                }
            }
            $type = Route::getItem('tasktype', TaskType::CAPTURE);
            if (!$type || !Authorization::objectInScope('storagegroup', $selection['group'], (int)$user->get('id'))) {
                throw new \RuntimeException(_('The capture task type or storage group is unavailable.'));
            }
            $host->createImagePackage(
                $type,
                _('Capture Image'),
                false,
                false,
                false,
                false,
                $user->get('name'),
                '',
                false,
                false,
                false,
                false,
                0,
                0,
                false,
                NodeAddress::FAMILY_AUTO,
                0,
                0,
                false,
                false,
                null,
                null,
                $imageID
            );
            $task = $host->get('task');
            $taskID = (int)$task->get('id');
            if (!$taskID || !Authorization::objectInScope(
                'storagenode',
                (int)$task->get('storagenodeID'),
                (int)$user->get('id')
            )) {
                throw new \RuntimeException(_('The capture storage node is outside your site scope.'));
            }
            $db->prepare('UPDATE clientCaptureRequests SET ccTask = ?, ccSelection = ? WHERE ccToken = ?')
                ->execute([$taskID, self::fingerprint($task->getImage()), $token]);
            return ['task' => $taskID];
        });
    }

    /** @return array{user: int, fingerprint: string} */
    public static function taskReceipt(int $taskID): array
    {
        $row = self::$DB->query(
            'SELECT ccUser, ccSelection FROM clientCaptureRequests WHERE ccTask = :task',
            [],
            [':task' => $taskID]
        )->fetch();
        return [
            'user' => (int)$row->get('ccUser'),
            'fingerprint' => (string)$row->get('ccSelection'),
        ];
    }
}
