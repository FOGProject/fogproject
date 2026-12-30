<?php
/**
 * Write-only administration of the registered host's BIOS supervisor password.
 *
 * PHP version 7.4+
 */

namespace FOG\Util;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Items\Host;
use FOG\Router\HttpsOnly;
use FOG\Service\NodeWrites;

final class BiosCredential extends FOGBase
{
    const MANAGE = 'bioscredential.manage';
    const USE = 'bioscredential.use';
    const MAX_BYTES = 255;

    public static function canManage(Host $host): bool
    {
        return !NodeWrites::active()
            && $host->isValid()
            && !$host->get('pending')
            && !$host->isMaintenanceOnly()
            && Authorization::can('host.edit')
            && Authorization::can(self::MANAGE)
            && Authorization::objectInScope('host', (int)$host->get('id'));
    }

    public static function secureRequest(): bool
    {
        return !NodeWrites::active() && HttpsOnly::requestIsHttps(
            $_SERVER,
            (string)self::getSetting('FOG_API_TRUSTED_PROXIES')
        );
    }

    /** Return presence only. The admin path never opens an existing value. */
    public static function configured(Host $host): bool
    {
        self::_requireManage($host);
        $stmt = self::$DB->link()->prepare(
            'SELECT 1 FROM `hostBiosCredentials` WHERE `hbcHostID` = ?'
        );
        if (false === $stmt || !$stmt->execute([(int)$host->get('id')])) {
            throw new \RuntimeException(_('BIOS credential status is unavailable.'), 503);
        }
        $configured = false !== $stmt->fetchColumn();
        $stmt->closeCursor();
        return $configured;
    }

    /** Null removes the value. An empty password is invalid. */
    public static function set(Host $host, ?string $password): bool
    {
        self::_requireManage($host);
        $sealed = null;
        if ($password !== null) {
            if ('' === $password || strlen($password) > self::MAX_BYTES
                || preg_match('/[\x00-\x1f\x7f]/', $password)
            ) {
                throw new \InvalidArgumentException(_('Enter a valid BIOS supervisor password.'), 400);
            }
            $sealed = StoredSecret::sealRequired($password);
            if ($sealed === null) {
                throw new \RuntimeException(_('The stored-credential key is unavailable. The password was not saved.'), 503);
            }
        }
        $id = (int)$host->get('id');
        try {
            self::$DB->retryTransaction(static function () use ($id, $sealed): void {
                $pdo = self::$DB->link();
                $parent = $pdo->prepare(
                    'SELECT `hostID` FROM `hosts` WHERE `hostID` = ? '
                    . 'AND `hostPending` = 0 AND `hostMaintenanceOnly` = 0 FOR UPDATE'
                );
                if (false === $parent || !$parent->execute([$id])) {
                    throw new \RuntimeException('Host lookup failed');
                }
                $found = $parent->fetchColumn();
                $parent->closeCursor();
                if (false === $found || !Authorization::objectInScope('host', $id)) {
                    throw new \DomainException(_('The registered host is unavailable.'), 404);
                }
                if ($sealed === null) {
                    $stmt = $pdo->prepare('DELETE FROM `hostBiosCredentials` WHERE `hbcHostID` = ?');
                    $binds = [$id];
                } else {
                    $stmt = $pdo->prepare(
                        'INSERT INTO `hostBiosCredentials` (`hbcHostID`, `hbcSealed`) VALUES (?, ?) '
                        . 'ON DUPLICATE KEY UPDATE `hbcSealed` = VALUES(`hbcSealed`)'
                    );
                    $binds = [$id, $sealed];
                }
                if (false === $stmt || !$stmt->execute($binds)) {
                    throw new \RuntimeException('Credential write failed');
                }
                if ($stmt->rowCount() > 0 && !Audit::recordAside([
                    'type' => $sealed === null ? 'host.bioscredential.remove' : 'host.bioscredential.set',
                    'subjectType' => 'host',
                    'subjectID' => $id,
                    'permission' => 'host.edit,' . self::MANAGE,
                    'affectedCount' => 1,
                    'renderable' => 1,
                ])) {
                    throw new \RuntimeException('Credential audit failed');
                }
            });
        } catch (\DomainException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // SQL and exception details may contain bound values.
            throw new \RuntimeException(_('Could not update the BIOS credential.'), 503);
        }
        return $sealed !== null;
    }

    private static function _requireManage(Host $host): void
    {
        if (!self::secureRequest()) {
            throw new \RuntimeException(_('BIOS credential management requires HTTPS.'), 403);
        }
        if (!self::canManage($host)) {
            throw new \RuntimeException(_('BIOS credential management is not allowed for this host.'), 403);
        }
    }
}
