<?php
/**
 * Boot PIN manager.
 *
 * PHP version 7.4+
 *
 * @category BootPinManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;
use FOG\Items\BootPin;
use FOG\Items\User;
use FOG\Router\Route;

/**
 * Boot PIN manager.
 *
 * @category BootPinManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class BootPinManager extends FOGManagerController
{
    /**
     * The table name.
     *
     * @var string
     */
    public $tablename = 'bootPins';

    /**
     * The sessions the acting user may see.
     *
     * Asked of Route::getIds(), which applies site scope, rather than read
     * from the table: a scoped administrator must not learn the names of the
     * sessions, or who requested a PIN for them, outside their scope. Direct
     * SQL for the PIN rows themselves, because BootPin is not a REST class
     * (see its docblock), so Route::getList() would refuse it.
     *
     * @return array Session ids.
     */
    public function visibleSessionIDs()
    {
        return array_map(
            'intval',
            (array)Route::getIds('multicastsession', false)
        );
    }

    /**
     * The images the acting user may see. See visibleSessionIDs().
     *
     * @return array Image ids.
     */
    public function visibleImageIDs()
    {
        return array_map(
            'intval',
            (array)Route::getIds('image', false)
        );
    }

    /**
     * Every PIN whose target the acting user may see, and their own, newest
     * first.
     *
     * Plain rows rather than model objects: a read-only list, with the
     * requester's name and the session's name from joins no model carries.
     * The PIN is not in them: only its hash is stored, and the optional
     * Reveal PIN copy is read by BootPin::reveal() alone.
     *
     * @param string $now The current storage-zone datetime. Only a test
     *                    passes it.
     *
     * @return array id, scope, targetID, targetName, requestedBy,
     *               createdTime, expires, state ('active', 'expired' or
     *               'revoked'), hasSecret (a Reveal PIN copy exists),
     *               unattended (an image PIN that skips the confirm menu).
     */
    public function listing($now = null)
    {
        $now = null === $now ? self::storageNow() : (string)$now;
        $sessions = array_flip($this->visibleSessionIDs());
        $images = array_flip($this->visibleImageIDs());
        $rows = self::$DB
            ->query(
                'SELECT `p`.`bpID`,`p`.`bpScope`,`p`.`bpTargetID`,`p`.`bpCreatedBy`,'
                . '`p`.`bpCreatedTime`,`p`.`bpExpires`,`p`.`bpRevoked`,'
                . '`p`.`bpUnattended`,'
                // Whether a Reveal PIN copy exists. The ciphertext itself
                // never leaves BootPin::reveal().
                . '(`p`.`bpSecret` IS NOT NULL) AS `bpHasSecret`,'
                . '`u`.`uName`,`m`.`msName`,`i`.`imageName`'
                . ' FROM `bootPins` `p`'
                . ' LEFT JOIN `users` `u` ON `u`.`uId` = `p`.`bpCreatedBy`'
                . ' LEFT JOIN `multicastSessions` `m`'
                . ' ON `p`.`bpScope` = \'session\''
                . ' AND `m`.`msID` = `p`.`bpTargetID`'
                . ' LEFT JOIN `images` `i`'
                . ' ON `p`.`bpScope` = \'image\''
                . ' AND `i`.`imageID` = `p`.`bpTargetID`'
                . ' ORDER BY `p`.`bpCreatedTime` DESC, `p`.`bpID` DESC'
                . ' LIMIT 500'
            )
            ->fetch('', 'fetch_all')
            ->get();
        $out = [];
        $seen = [];
        foreach ((array)$rows as $row) {
            if (BootPin::SCOPE_SESSION === (string)$row['bpScope']) {
                $target = (int)$row['bpTargetID'];
                if (!isset($sessions[$target])) {
                    continue;
                }
                // The site and the hosts of the session (#3535), once each.
                if (!self::_isOwn($row)
                    && !($seen[$target] ?? ($seen[$target] = $this->sessionVisible($target)))
                ) {
                    continue;
                }
            }
            if (BootPin::SCOPE_IMAGE === (string)$row['bpScope']
                && !isset($images[(int)$row['bpTargetID']])
            ) {
                continue;
            }
            if ((int)$row['bpRevoked'] > 0) {
                $state = 'revoked';
            } elseif ((string)$row['bpExpires'] <= $now) {
                $state = 'expired';
            } else {
                $state = 'active';
            }
            $out[] = [
                'id' => (int)$row['bpID'],
                'scope' => (string)$row['bpScope'],
                'targetID' => (int)$row['bpTargetID'],
                // A canceled or finished session has its name blanked. The
                // image name is the image's own, and a deleted image has none.
                'targetName' => BootPin::SCOPE_IMAGE === (string)$row['bpScope']
                    ? (string)($row['imageName'] ?? '')
                    : (string)($row['msName'] ?? ''),
                'requestedBy' => (string)($row['uName'] ?? '') !== ''
                    ? (string)$row['uName']
                    : _('(deleted user)'),
                'createdTime' => (string)$row['bpCreatedTime'],
                'expires' => (string)$row['bpExpires'],
                'state' => $state,
                'hasSecret' => (int)($row['bpHasSecret'] ?? 0) > 0,
                'unattended' => (int)($row['bpUnattended'] ?? 0) > 0
            ];
        }
        return $out;
    }

    /**
     * Revokes the posted PINs, for the ones the acting user may see.
     *
     * Visibility is checked per id (canSee()), not against listing(): the
     * list is capped, and a PIN beyond the cap must still be revocable.
     *
     * @param array $ids Posted PIN ids, an untrusted list.
     *
     * @return int How many were revoked.
     */
    public function revokeMany(array $ids)
    {
        $done = 0;
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            if ($this->canSee($id) && BootPin::revoke($id)) {
                $done++;
            }
        }
        return $done;
    }

    /**
     * May the acting user see this PIN?
     *
     * Asked of the PIN's own row and its own session, one id at a time, so
     * a PIN outside the newest rows listing() returns is still reachable.
     *
     * @param int $id The PIN row.
     *
     * @return bool
     */
    public function canSee($id)
    {
        $row = self::$DB
            ->query(
                'SELECT `bpScope`,`bpTargetID`,`bpCreatedBy` FROM `bootPins`'
                . ' WHERE `bpID` = :id',
                [],
                [':id' => (int)$id]
            )
            ->fetch()
            ->get();
        if (!is_array($row) || !isset($row['bpScope'])) {
            return false;
        }
        if (BootPin::SCOPE_IMAGE === (string)$row['bpScope']) {
            return $this->imageVisible((int)$row['bpTargetID']);
        }
        if (BootPin::SCOPE_SESSION !== (string)$row['bpScope']) {
            // A scope this code does not know is not one it can vouch for.
            return false;
        }
        // A plugin that hides the session hides the own PIN too, as in listing().
        return $this->sessionVisible((int)$row['bpTargetID'])
            || (self::_isOwn($row) && BootPin::sessionInScope((int)$row['bpTargetID']));
    }

    /**
     * Did the acting user request this session PIN?
     *
     * They keep it when a host of another site joins the session later, so
     * they can still revoke it (#3535).
     *
     * @param array $row The PIN row, with bpCreatedBy.
     *
     * @return bool
     */
    private static function _isOwn(array $row)
    {
        return self::$FOGUser instanceof User
            && self::$FOGUser->isValid()
            && (int)($row['bpCreatedBy'] ?? 0) === (int)self::$FOGUser->get('id');
    }

    /**
     * May the acting user see this image (site scope)?
     *
     * Its own method so a test can answer it without a router behind it.
     *
     * @param int $imageID The image.
     *
     * @return bool
     */
    protected function imageVisible($imageID)
    {
        return BootPin::imageInScope($imageID);
    }

    /**
     * May the acting user act on this multicast session (its site and hosts)?
     *
     * Its own method so a test can answer it without a router behind it.
     *
     * @param int $sessionID The session.
     *
     * @return bool
     */
    protected function sessionVisible($sessionID)
    {
        return BootPin::mayUseSession($sessionID);
    }
}
