<?php
/**
 * One boot PIN: a short numeric credential for one multicast session.
 *
 * PHP version 7.4+
 *
 * @category BootPin
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGController;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Idempotency;
use FOG\Router\Route;
use FOG\Util\ImagingEngine;
use FOG\Util\PkiSecret;
use FOG\Util\WimEdition;

/**
 * One boot PIN: a short numeric credential for one multicast session.
 *
 * An administrator requests a PIN for ONE session. At the iPXE menu a
 * technician types only the PIN and joins that session, with no username and
 * no password. A PIN of the image scope does the same for Deploy Image: it
 * deploys ONE image to any host that uses it, and no host's own image
 * changes. The PIN is generated here, expires after
 * FOG_BOOT_PIN_MINUTES, and is stored as a SHA-256 hash: the plaintext is
 * returned once by issue() and exists nowhere else.
 *
 * WHY AN UNSALTED HASH OF A SHORT SECRET IS ACCEPTABLE, which is the opposite
 * of the reasoning in APIToken::hashToken(). A PIN has at most eight digits,
 * so anyone who reads the table can brute-force it in a moment, whatever the
 * hash. The hash is not what protects a PIN. What protects it is that it
 * expires, that it opens one session only, and the lockout below, which
 * makes guessing it at the menu impractical. The hash exists so that a
 * backup or a SQL dump does not hold a working PIN in the clear.
 *
 * LOCKOUT. Wrong PINs are counted per client address, per client MAC and
 * server-wide, in bootPinFailures. LOCK_LIMIT wrong PINs within LOCK_WINDOW
 * seconds lock that key for LOCK_SECONDS. GLOBAL_LIMIT wrong PINs from
 * anyone in the same window pause PIN entry for everyone. Only a wrong PIN is
 * counted; a right one is not. The MAC is posted by the client, so it is a
 * convenience and not a control: the address key and the server-wide key are
 * the ones a hostile client cannot choose.
 *
 * DELIBERATELY ABSENT FROM Route::$validClasses, as APIToken is. A generic
 * CRUD surface would let a caller write a hash. The two routes that exist
 * are POST /multicastsession/{id}/pin, POST /image/{id}/pin and
 * DELETE /bootpin/{id}.
 *
 * @category BootPin
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class BootPin extends FOGController
{
    /**
     * The scope of a PIN that opens one multicast session.
     *
     * @var string
     */
    const SCOPE_SESSION = 'session';

    /**
     * The scope of a PIN that deploys one image to any host that uses it.
     *
     * bpTargetID is the image id. The host keeps its own assigned image: the
     * task that the PIN makes carries this one.
     *
     * @var string
     */
    const SCOPE_IMAGE = 'image';

    /**
     * The shortest lifetime, in minutes, a PIN may have.
     *
     * @var int
     */
    const MIN_MINUTES = 1;

    /**
     * The longest lifetime, in minutes, when FOG_BOOT_PIN_MAX_MINUTES is
     * missing, not a number, or below 1. This is a default and not a cap:
     * the administrator's setting is the policy, and maxMinutes() has no
     * upper bound. Lowering the setting does not shorten a PIN that was
     * already issued: its expiry is stored.
     *
     * @var int
     */
    const DEFAULT_MAX_MINUTES = 1440;

    /**
     * The last second a bpExpires DATETIME column can hold.
     *
     * @var string
     */
    const LAST_STORABLE = '9999-12-31 23:59:59';

    /**
     * Wrong PINs one client address or MAC may send before it is locked.
     *
     * @var int
     */
    const LOCK_LIMIT = 5;

    /**
     * Wrong PINs from everyone, in one window, before PIN entry pauses.
     *
     * @var int
     */
    const GLOBAL_LIMIT = 50;

    /**
     * The length, in seconds, of the window the wrong PINs are counted in.
     *
     * @var int
     */
    const LOCK_WINDOW = 300;

    /**
     * How long, in seconds, a key stays locked once it reaches its limit.
     *
     * @var int
     */
    const LOCK_SECONDS = 300;

    /**
     * The key that counts wrong PINs from every client.
     *
     * @var string
     */
    const GLOBAL_KEY = 'all';

    /**
     * How many new PINs issue() draws before it gives up on a clash.
     *
     * @var int
     */
    const MAX_DRAWS = 20;

    /**
     * How long, in seconds, an expired PIN row is kept before issue() sweeps it.
     *
     * @var int
     */
    const KEEP_SECONDS = 86400;

    /**
     * The cipher the Reveal PIN copy uses. A 256-bit key, 32 bytes.
     *
     * @var string
     */
    const REVEAL_CIPHER = PkiSecret::CIPHER;

    /**
     * The Reveal PIN key file under secrets/. FosSecret seals under it too.
     *
     * @var string
     */
    const KEY_FILE = 'bootpin.key';

    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'bootPins';

    /**
     * Friendly names to column names.
     *
     * The requester is 'userID', not 'createdBy': FOGController::save() fills
     * a field named createdBy with a user NAME, and bpCreatedBy is the id.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'bpID',
        'hash' => 'bpHash',
        'scope' => 'bpScope',
        'targetID' => 'bpTargetID',
        'userID' => 'bpCreatedBy',
        'createdTime' => 'bpCreatedTime',
        'expires' => 'bpExpires',
        'revoked' => 'bpRevoked',
        'unattended' => 'bpUnattended'
    ];

    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'hash',
        'scope',
        'targetID',
        'userID',
        'expires'
    ];

    /**
     * Hashes a presented PIN into what the table stores.
     *
     * @param string $pin The PIN, exactly as typed.
     *
     * @return string 64 hex characters.
     */
    public static function hashPin($pin)
    {
        return hash('sha256', (string)$pin);
    }

    /**
     * The Reveal PIN key: 64 hex characters from the installer's key file.
     *
     * The installer creates secrets/bootpin.key under the PKI root and never
     * overwrites it. The text is checked here because aesencrypt() throws on a
     * bad key (#2830, it used to exit()), which a request must not hit.
     *
     * @return string|null The key, or null when the file is missing,
     *                     unreadable or not 64 hex characters.
     */
    public static function revealKey()
    {
        return PkiSecret::read(self::KEY_FILE);
    }

    /**
     * Encrypts a new PIN for the Reveal PIN copy.
     *
     * @param string $pin The PIN, as issue() drew it.
     *
     * @return string|null The ciphertext, or null when there is no key or
     *                     the encrypt failed.
     */
    public static function sealPin($pin)
    {
        return PkiSecret::seal(self::KEY_FILE, (string)$pin);
    }

    /**
     * Decrypts a stored Reveal PIN copy, and proves it is this row's PIN.
     *
     * PkiSecret::open() checks the ciphertext's shape before it decrypts.
     * The result is then compared with the
     * stored hash: CBC with no padding returns garbage under a wrong key
     * rather than failing, and garbage must never be shown as a PIN.
     *
     * @param string|null $secret The bpSecret column.
     * @param string      $hash   The bpHash column.
     *
     * @return string|null The PIN, or null when it is not recoverable.
     */
    public static function openPin($secret, $hash)
    {
        $pin = PkiSecret::open(self::KEY_FILE, $secret);
        if (null === $pin) {
            return null;
        }
        return hash_equals((string)$hash, self::hashPin($pin)) ? $pin : null;
    }

    /**
     * How many digits a new PIN has, FOG_BOOT_PIN_LENGTH clamped to 4..8.
     *
     * @return int
     */
    public static function pinLength()
    {
        return max(4, min(8, (int)self::getSetting('FOG_BOOT_PIN_LENGTH') ?: 6));
    }

    /**
     * The longest lifetime, in minutes, a requester may choose:
     * FOG_BOOT_PIN_MAX_MINUTES, or DEFAULT_MAX_MINUTES when it is missing,
     * not a number, or below 1. The administrator decides the value; there
     * is no ceiling here.
     *
     * @return int
     */
    public static function maxMinutes()
    {
        $max = (int)self::getSetting('FOG_BOOT_PIN_MAX_MINUTES');
        return $max < self::MIN_MINUTES ? self::DEFAULT_MAX_MINUTES : $max;
    }

    /**
     * How many minutes a PIN works when the request gives no lifetime:
     * FOG_BOOT_PIN_MINUTES (60 when unset), clamped to 1..maxMinutes(), so a
     * lowered maximum also lowers the default.
     *
     * @return int
     */
    public static function pinMinutes()
    {
        return max(
            self::MIN_MINUTES,
            min(
                self::maxMinutes(),
                (int)self::getSetting('FOG_BOOT_PIN_MINUTES') ?: 60
            )
        );
    }

    /**
     * A lifetime in the largest unit that divides it exactly, for the help
     * lines on the PIN forms (#2638): 60 is "1 hour", 90 is "90 minutes",
     * 2880 is "2 days", 20160 is "2 weeks". Months and years are not used:
     * they have no fixed length in minutes.
     *
     * @param int $minutes The lifetime in minutes.
     *
     * @return string
     */
    public static function humanMinutes(int $minutes): string
    {
        if (0 !== $minutes && 0 === $minutes % 10080) {
            $n = intdiv($minutes, 10080);
            return sprintf(ngettext('%d week', '%d weeks', $n), $n);
        }
        if (0 !== $minutes && 0 === $minutes % 1440) {
            $n = intdiv($minutes, 1440);
            return sprintf(ngettext('%d day', '%d days', $n), $n);
        }
        if (0 !== $minutes && 0 === $minutes % 60) {
            $n = intdiv($minutes, 60);
            return sprintf(ngettext('%d hour', '%d hours', $n), $n);
        }
        return sprintf(ngettext('%d minute', '%d minutes', $minutes), $minutes);
    }

    /**
     * Checks a lifetime a caller chose for one PIN.
     *
     * Null means the caller chose none, so pinMinutes() applies. Anything
     * else must be an int in MIN_MINUTES..maxMinutes(). A bad value is
     * refused and never replaced by the default, so a typo cannot issue a
     * PIN with a lifetime the caller did not ask for. A lifetime that ends
     * after LAST_STORABLE is refused too: the DATETIME column cannot hold it.
     * That is a limit of the column, not a policy.
     *
     * @param mixed  $minutes The requested lifetime, or null.
     * @param string $now     The current storage-zone datetime. Only a test
     *                        passes it.
     *
     * @throws \Exception With code 400 if the value is not allowed.
     *
     * @return int The lifetime in minutes.
     */
    public static function lifetimeMinutes($minutes = null, $now = null)
    {
        $max = self::maxMinutes();
        if (null === $minutes) {
            $minutes = self::pinMinutes();
        } elseif (!is_int($minutes)
            || $minutes < self::MIN_MINUTES
            || $minutes > $max
        ) {
            throw new \Exception(
                sprintf(
                    ngettext(
                        'A PIN lifetime must be %1$d to %2$d minute.',
                        'A PIN lifetime must be %1$d to %2$d minutes.',
                        $max
                    ),
                    self::MIN_MINUTES,
                    $max
                ),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        // Whole minutes left until the column's last second, so the sum
        // never overflows an int.
        $start = self::niceDate(null === $now ? self::storageNow() : (string)$now);
        $last = new \DateTime(self::LAST_STORABLE, $start->getTimezone());
        if ($minutes > intdiv($last->getTimestamp() - $start->getTimestamp(), 60)) {
            throw new \Exception(
                _('That PIN lifetime is too long to store.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        return $minutes;
    }

    /**
     * Adds seconds to a storage-zone datetime string.
     *
     * Every datetime here is a 'Y-m-d H:i:s' string in the storage zone, so
     * the SQL compares them as strings and the PHP compares them the same
     * way, with no zone conversion between the two.
     *
     * @param string $base    The datetime.
     * @param int    $seconds Seconds to add, may be negative.
     *
     * @return string
     */
    private static function _shift($base, $seconds)
    {
        return self::niceDate($base)
            ->modify(sprintf('%+d seconds', (int)$seconds))
            ->format('Y-m-d H:i:s');
    }

    /**
     * Is an active PIN already using this hash?
     *
     * Any scope: two live PINs with the same digits would be ambiguous the
     * day a second scope exists, so the digits are unique among all of them.
     *
     * @param string $hash The hash.
     * @param string $now  The current storage-zone datetime.
     *
     * @return bool
     */
    private static function _activeHashExists($hash, $now)
    {
        $row = self::$DB
            ->query(
                'SELECT COUNT(*) AS `cnt` FROM `bootPins`'
                . ' WHERE `bpHash` = :hash AND `bpRevoked` = 0'
                . ' AND `bpExpires` > :now',
                [],
                [':hash' => $hash, ':now' => $now]
            )
            ->fetch()
            ->get();
        return is_array($row) && (int)($row['cnt'] ?? 0) > 0;
    }

    /**
     * Issues a PIN for one target and stores its hash.
     *
     * Returns the plaintext. For a session PIN that is the ONLY time it
     * exists anywhere, and the caller shows it once. An image PIN also keeps
     * an encrypted copy (bpSecret) when the Reveal PIN key is readable, so a
     * holder of bootpin.reveal can show it again; with no key it is as a
     * session PIN.
     *
     * @param string $scope    A SCOPE_* constant.
     * @param int    $targetID The session or the image the PIN opens.
     * @param int    $userID   The administrator requesting it. A task that
     *                         uses the PIN runs as this user.
     * @param string $now      The current storage-zone datetime. Only a test
     *                         passes it.
     * @param int    $minutes  How long this PIN works, MIN_MINUTES to
     *                         maxMinutes(). Null uses pinMinutes().
     * @param bool   $unattended An image PIN that deploys with no confirm
     *                         screen at the iPXE menu. Ignored for a
     *                         session PIN, which is never unattended.
     *
     * @throws \Exception With code 400 if $minutes is not allowed.
     *
     * @return array|false id, pin, expires; false if nothing was stored.
     */
    public static function issue(
        $scope,
        $targetID,
        $userID,
        $now = null,
        $minutes = null,
        $unattended = false
    ) {
        // First, so a bad lifetime never reaches the database.
        $minutes = self::lifetimeMinutes($minutes, $now);
        $targetID = (int)$targetID;
        $userID = (int)$userID;
        if (!in_array($scope, [self::SCOPE_SESSION, self::SCOPE_IMAGE], true)
            || $targetID < 1
            || $userID < 1
        ) {
            return false;
        }
        $now = null === $now ? self::storageNow() : (string)$now;
        // Housekeeping on the write path, which is rare, so no read pays for
        // it: PINs that expired more than a day ago, and counters that have
        // sat idle as long and are not locked.
        $old = self::_shift($now, -self::KEEP_SECONDS);
        self::$DB->query(
            'DELETE FROM `bootPins` WHERE `bpExpires` < :old',
            [],
            [':old' => $old]
        );
        self::$DB->query(
            'DELETE FROM `bootPinFailures` WHERE `bpfWindowStart` < :old'
            . ' AND (`bpfLockedUntil` IS NULL OR `bpfLockedUntil` < :now)',
            [],
            [':old' => $old, ':now' => $now]
        );
        $length = self::pinLength();
        $expires = self::_shift($now, $minutes * 60);
        // Image PINs only: a session PIN always keeps its join screen.
        $unattendedFlag = self::SCOPE_IMAGE === $scope && true === $unattended
            ? 1
            : 0;
        for ($draw = 0; $draw < self::MAX_DRAWS; $draw++) {
            $pin = str_pad(
                (string)random_int(0, (10 ** $length) - 1),
                $length,
                '0',
                STR_PAD_LEFT
            );
            $hash = self::hashPin($pin);
            // Not UNIQUE in the schema, so this is the whole check. A clash
            // with a live PIN is drawn again; the race between this read and
            // the insert is one in 10^length per concurrent request.
            if (self::_activeHashExists($hash, $now)) {
                continue;
            }
            $result = self::$DB->query(
                'INSERT INTO `bootPins`'
                . ' (`bpHash`,`bpScope`,`bpTargetID`,`bpCreatedBy`,'
                . '`bpCreatedTime`,`bpExpires`,`bpRevoked`,`bpSecret`,'
                . '`bpUnattended`)'
                . ' VALUES (:hash,:scope,:target,:user,:created,:expires,0,'
                . ':secret,:unattended)',
                [],
                [
                    ':hash' => $hash,
                    ':scope' => $scope,
                    ':target' => $targetID,
                    ':user' => $userID,
                    ':created' => $now,
                    ':expires' => $expires,
                    // Image PINs only, and only with a usable key. NULL
                    // otherwise: the PIN works, it is not recoverable.
                    ':secret' => self::SCOPE_IMAGE === $scope
                        ? self::sealPin($pin)
                        : null,
                    ':unattended' => $unattendedFlag
                ]
            );
            // A failed insert must not hand back a PIN that opens nothing.
            if (false !== $result->error) {
                return false;
            }
            $id = (int)self::$DB->insertId();
            Idempotency::changed();
            self::audit(
                Audit::BOOTPIN_ISSUED,
                $scope,
                $targetID,
                sprintf('pin=%d expires=%s', $id, $expires)
                // The audit shows who issued a PIN that skips the screen.
                . ($unattendedFlag ? ' unattended=1' : '')
            );
            return ['id' => $id, 'pin' => $pin, 'expires' => $expires];
        }
        return false;
    }

    /**
     * Can a host still join this session?
     *
     * Checked at USE, so no hook has to kill a PIN when its session goes:
     * cancel() and complete() blank msName and move the state out of queued
     * and in-progress, and either one ends the PIN. isJoinable() adds the
     * rule the name join already uses, that a session whose transfer has
     * started takes no one else.
     *
     * @param MulticastSession $session The session.
     *
     * @return bool
     */
    public static function sessionOpen(MulticastSession $session)
    {
        if (!$session->isValid() || '' === trim((string)$session->get('name'))) {
            return false;
        }
        $states = self::fastmerge(
            self::getQueuedStates(),
            (array)self::getProgressState()
        );
        return in_array((int)$session->get('stateID'), array_map('intval', $states), true)
            && $session->isJoinable();
    }

    /**
     * May the acting user see this multicast session (site scope)?
     *
     * Only the first half of the answer: a session has no site in the API's
     * own scope, so mayUseSession() also asks its site and its hosts.
     *
     * @param int $sessionID The session.
     *
     * @return bool
     */
    public static function sessionInScope($sessionID)
    {
        return (int)$sessionID > 0
            && count(
                Route::getIds('multicastsession', ['id' => (int)$sessionID], 'id')
            ) > 0;
    }

    /**
     * May the acting user act on this multicast session?
     *
     * The one copy of the test: requireSession() and BootPinManager (the PIN
     * list, reveal and revoke) both ask it.
     *
     * A PIN, Start Now, a retry and Shutdown after deploy act on the whole
     * session, so every host in it must be in the user's sites, as for its
     * edit and its cancel over the API. For a session of one of the user's
     * sites, a host in no site does not refuse (#3535,
     * MulticastSession::userSiteHosts()). A session with no site and no host
     * passes: a PIN is how hosts join it. A session of another site with no
     * host refuses a user who is limited to sites. A read that fails refuses.
     *
     * @param int $sessionID The session.
     *
     * @return bool
     */
    public static function mayUseSession($sessionID)
    {
        $sessionID = (int)$sessionID;
        $allowed = self::sessionInScope($sessionID);
        if ($allowed) {
            $hosts = MulticastSession::taskHostIDs($sessionID);
            $allowed = null !== $hosts;
            $own = $allowed
                ? MulticastSession::userSiteHosts($sessionID, $hosts)
                : null;
            if (null !== $own) {
                $hosts = $own;
            } elseif ($allowed && !$hosts
                && null !== MulticastSession::limitedSites()
            ) {
                $allowed = 0 === MulticastSession::siteOf($sessionID);
            }
            foreach ($hosts ?: [] as $host) {
                $allowed = $allowed && Authorization::objectInScope('host', $host);
            }
        }
        return $allowed;
    }

    /**
     * Refuses an action on a multicast session that is not the acting user's.
     *
     * @param int $sessionID The session.
     *
     * @throws \Exception 404, the same for a session that does not exist.
     *
     * @return void
     */
    public static function requireSession($sessionID)
    {
        if (!self::mayUseSession($sessionID)) {
            throw new \Exception(
                _('No such multicast session, or it has hosts outside your sites.'),
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
    }

    /**
     * May this user see this image (site scope)?
     *
     * The one copy of the test, as sessionInScope() is for a session:
     * issueForImage() and BootPinManager::imageVisible() both call it. With no
     * user it asks the router as the acting user, which is the request path.
     * With a user it asks Authorization as that user, which is the use path at
     * the iPXE menu: nobody is signed in there, and the PIN runs as the
     * administrator who requested it.
     *
     * An image that uses the WIM file of another image (#3571) needs both
     * images in scope.
     *
     * @param int      $imageID The image.
     * @param int|null $userID  The user to ask as. Null is the acting user.
     *
     * @return bool
     */
    public static function imageInScope($imageID, $userID = null)
    {
        if ((int)$imageID < 1) {
            return false;
        }
        if (null === $userID) {
            return count(
                Route::getIds('image', ['id' => (int)$imageID], 'id')
            ) > 0 && WimEdition::mayGive((int)$imageID);
        }
        return Authorization::objectInScope(
            'image',
            (int)$imageID,
            (int)$userID
        ) && WimEdition::mayGive((int)$imageID, (int)$userID);
    }

    /**
     * Issues a PIN for an image on behalf of the signed-in user.
     *
     * The image-scope twin of issueForSession(): the UI and the REST route both
     * come through here. The route-level permission (task.task) is checked
     * before this runs; the Deploy task type is checked here, because a PIN is
     * the Deploy Image menu item without its password.
     *
     * @param int  $imageID    The image.
     * @param int  $userID     The requesting user.
     * @param int  $minutes    How long the PIN works. Null uses pinMinutes().
     * @param bool $unattended True deploys with no confirm screen at the
     *                         iPXE menu. The same permission covers it: the
     *                         screen is a convenience, not an authorization.
     *
     * @throws \Exception With an HTTP status as its code.
     *
     * @return array id, pin, expires.
     */
    public static function issueForImage(
        $imageID,
        $userID,
        $minutes = null,
        $unattended = false
    ) {
        // Before any lookup, so a bad lifetime never reaches the database.
        $minutes = self::lifetimeMinutes($minutes);
        // The refusal writes a DENIED audit row (#2559).
        Authorization::assertPermission(
            'task.task',
            _('You do not have permission to request a PIN.')
        );
        // An image this caller cannot see (site scope) is not one they can
        // open a PIN for.
        if (!self::imageInScope((int)$imageID)) {
            throw new \Exception(
                _('No such image.'),
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
        Authorization::assertTaskType(
            TaskType::DEPLOY,
            'image',
            (int)$imageID
        );
        $image = new Image((int)$imageID);
        if (!$image->isValid()) {
            throw new \Exception(
                _('No such image.'),
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
        if (!$image->get('isEnabled')) {
            throw new \Exception(
                _('That image is not enabled.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        // The rule that the boot asks for a computer with no host (#3029 U5,
        // #3576), so a PIN that could deploy nothing is refused now. For an
        // edition the image that holds its file is judged. The PIN names the
        // image that the person picked.
        $taskImage = WimEdition::forTask($image)['image'];
        ImagingEngine::assertTaskAllowed(
            $taskImage,
            TaskType::DEPLOY,
            false,
            false,
            false,
            null,
            true
        );
        ImagingEngine::assertWimMedia($taskImage);
        $issued = self::issue(
            self::SCOPE_IMAGE,
            (int)$imageID,
            (int)$userID,
            null,
            $minutes,
            true === $unattended
        );
        if (false === $issued) {
            throw new \Exception(
                _('Could not issue the PIN.'),
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
            );
        }
        return $issued;
    }

    /**
     * Issues a PIN for a session on behalf of the signed-in user.
     *
     * The one place the UI and the REST route both come through, so the two
     * cannot disagree on what may be requested. The route-level permission
     * (task.task) is checked before this runs; the task type is checked
     * here, because it is the same gate the username and password join
     * applies, and a PIN is that join without the password.
     *
     * @param int $sessionID The multicast session.
     * @param int $userID    The requesting user.
     * @param int $minutes   How long the PIN works. Null uses pinMinutes().
     *
     * @throws \Exception With an HTTP status as its code.
     *
     * @return array id, pin, expires.
     */
    public static function issueForSession($sessionID, $userID, $minutes = null)
    {
        // Before any lookup, so a bad lifetime never reaches the database.
        $minutes = self::lifetimeMinutes($minutes);
        // The refusal writes a DENIED audit row (#2559).
        Authorization::assertPermission(
            'task.task',
            _('You do not have permission to request a PIN.')
        );
        // A session with a host outside this caller's sites is not one they
        // can open a PIN for. The one place for it: the UI and the REST route
        // both come through here.
        self::requireSession((int)$sessionID);
        Authorization::assertTaskType(
            TaskType::MULTICAST,
            'multicastsession',
            (int)$sessionID
        );
        $session = new MulticastSession((int)$sessionID);
        if (!$session->isValid()) {
            throw new \Exception(
                _('No such multicast session.'),
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
        if (!self::sessionOpen($session)) {
            throw new \Exception(
                _('That multicast session can no longer be joined.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        $issued = self::issue(
            self::SCOPE_SESSION,
            (int)$sessionID,
            (int)$userID,
            null,
            $minutes
        );
        if (false === $issued) {
            throw new \Exception(
                _('Could not issue the PIN.'),
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
            );
        }
        return $issued;
    }

    /**
     * Revokes a PIN. Revoking one that is already revoked is not an error.
     *
     * @param int    $id     The PIN row.
     * @param string $reason Why, appended to the audit text. Empty for a
     *                       manual revoke, which keeps the text as it was.
     *
     * @return bool False when there is no such PIN, or the server refused
     *              the write.
     */
    public static function revoke($id, $reason = '')
    {
        $id = (int)$id;
        $row = self::$DB
            ->query(
                'SELECT `bpScope`,`bpTargetID`,`bpRevoked` FROM `bootPins`'
                . ' WHERE `bpID` = :id',
                [],
                [':id' => $id]
            )
            ->fetch()
            ->get();
        if (!is_array($row) || !isset($row['bpScope'])) {
            return false;
        }
        if ((int)$row['bpRevoked'] > 0) {
            return true;
        }
        // bpSecret goes with the PIN: a revoked PIN can never be revealed.
        // A refused write leaves the PIN working, so it must not be reported
        // or audited as revoked.
        $res = self::$DB->query(
            'UPDATE `bootPins` SET `bpRevoked` = 1, `bpSecret` = NULL'
            . ' WHERE `bpID` = :id',
            [],
            [':id' => $id]
        );
        if (false !== $res->error) {
            return false;
        }
        self::audit(
            Audit::BOOTPIN_REVOKED,
            (string)$row['bpScope'],
            (int)$row['bpTargetID'],
            sprintf('pin=%d', $id) . ('' === (string)$reason ? '' : '; ' . $reason)
        );
        return true;
    }

    /**
     * Shows an image PIN again (Reveal PIN).
     *
     * The caller has already checked bootpin.reveal, CSRF and site scope
     * (canSee()). This refuses a row that is gone, revoked, expired, not an
     * image PIN, or with no usable bpSecret, and each refusal is the same
     * "not recoverable" to the user. A success writes BOOTPIN_REVEALED, with
     * the PIN's id and never the PIN.
     *
     * @param int    $id  The PIN row.
     * @param string $now The current storage-zone datetime. Only a test
     *                    passes it.
     *
     * @throws \Exception With code 404 when the PIN cannot be shown.
     *
     * @return string The PIN.
     */
    public static function reveal($id, $now = null)
    {
        $id = (int)$id;
        $now = null === $now ? self::storageNow() : (string)$now;
        $row = self::$DB
            ->query(
                'SELECT `bpHash`,`bpScope`,`bpTargetID`,`bpExpires`,'
                . '`bpRevoked`,`bpSecret` FROM `bootPins` WHERE `bpID` = :id',
                [],
                [':id' => $id]
            )
            ->fetch()
            ->get();
        $pin = null;
        if (is_array($row)
            && self::SCOPE_IMAGE === (string)($row['bpScope'] ?? '')
            && 0 === (int)($row['bpRevoked'] ?? 1)
            && (string)($row['bpExpires'] ?? '') > $now
        ) {
            $pin = self::openPin(
                $row['bpSecret'] ?? null,
                (string)($row['bpHash'] ?? '')
            );
        }
        if (null === $pin) {
            throw new \Exception(
                _('That PIN cannot be shown.'),
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
        self::audit(
            Audit::BOOTPIN_REVEALED,
            self::SCOPE_IMAGE,
            (int)$row['bpTargetID'],
            sprintf('pin=%d', $id),
            ['permission' => 'bootpin.reveal']
        );
        return $pin;
    }
    /**
     * Revokes every active image-scope PIN of the given images.
     *
     * Called as the images are deleted. Redemption already refuses a deleted
     * image, but the row would stay active-looking on the Boot PINs list, and
     * a reused image id would let the old PIN deploy a different image. A
     * change of the imaging engine calls it too (#3690). It goes through
     * revoke(), so each PIN writes a bootpin.revoked audit row, with the
     * reason in its text. Session-scope PINs are not touched.
     *
     * @param array  $imageIDs The images.
     * @param string $reason   Why, for the audit text. Untranslated.
     *
     * @return int How many PINs were revoked.
     */
    public static function revokeForImages(array $imageIDs, string $reason = 'image deleted')
    {
        $done = 0;
        foreach (array_unique(array_map('intval', $imageIDs)) as $imageID) {
            // Built by hand like every query in this static class.
            $rows = self::$DB
                ->query(
                    'SELECT `bpID` FROM `bootPins`'
                    . ' WHERE `bpScope` = :scope AND `bpTargetID` = :target'
                    . ' AND `bpRevoked` = 0',
                    [],
                    [':scope' => self::SCOPE_IMAGE, ':target' => $imageID]
                )
                ->fetch('', 'fetch_all')
                ->get();
            foreach ((array)$rows as $row) {
                if (is_array($row) && isset($row['bpID'])
                    && self::revoke((int)$row['bpID'], $reason)
                ) {
                    $done++;
                }
            }
        }
        return $done;
    }

    /**
     * Writes one audit row about a PIN. The PIN itself is never recorded.
     *
     * @param string $type     An Audit BOOTPIN_* constant.
     * @param string $scope    The PIN's scope.
     * @param int    $targetID The target the PIN opens.
     * @param string $text     What happened, without the PIN.
     * @param array  $extra    Further Audit::record() fields.
     *
     * @return void
     */
    public static function audit($type, $scope, $targetID, $text, array $extra = [])
    {
        $label = '';
        if (self::SCOPE_SESSION === $scope && (int)$targetID > 0) {
            $session = new MulticastSession((int)$targetID);
            $label = $session->isValid() ? (string)$session->get('name') : '';
        } elseif (self::SCOPE_IMAGE === $scope && (int)$targetID > 0) {
            $image = new Image((int)$targetID);
            $label = $image->isValid() ? (string)$image->get('name') : '';
        }
        Audit::record(
            $extra + [
                'type' => $type,
                'subjectType' => self::SCOPE_SESSION === $scope
                    ? 'multicastsession'
                    : (string)$scope,
                'subjectID' => (int)$targetID,
                'subjectLabel' => $label,
                'permission' => 'task.task',
                'outcome' => Audit::ALLOWED,
                'text' => $text,
                'affectedCount' => 1,
                'renderable' => 1
            ]
        );
    }

    /**
     * The lockout keys for one request.
     *
     * @param string $ip  The client address.
     * @param string $mac The MAC the client posted, may be empty.
     *
     * @return array key => limit, the server-wide key last.
     */
    public static function lockKeys($ip, $mac)
    {
        $keys = [];
        $ip = substr(preg_replace('/[^0-9a-fA-F:.]/', '', (string)$ip), 0, 45);
        if ('' !== $ip) {
            $keys['ip:' . $ip] = self::LOCK_LIMIT;
        }
        $mac = strtolower(substr(preg_replace('/[^0-9a-fA-F:]/', '', (string)$mac), 0, 17));
        if ('' !== $mac) {
            $keys['mac:' . $mac] = self::LOCK_LIMIT;
        }
        $keys[self::GLOBAL_KEY] = self::GLOBAL_LIMIT;
        return $keys;
    }

    /**
     * Is this key locked right now?
     *
     * @param string $key The lockout key.
     * @param string $now The current storage-zone datetime.
     *
     * @return bool
     */
    public static function isLocked($key, $now)
    {
        $res = self::$DB
            ->query(
                'SELECT `bpfKey` FROM `bootPinFailures`'
                . ' WHERE `bpfKey` = :key AND `bpfLockedUntil` IS NOT NULL'
                . ' AND `bpfLockedUntil` > :now',
                [],
                [':key' => $key, ':now' => $now]
            )
            ->fetch();
        // Closed when the read fails, as an unreadable password list is
        // WRONG in PxeMenuPassword::verify(): read as "not locked", a table
        // the server cannot read would be unlimited guesses.
        if (false !== $res->error) {
            return true;
        }
        $row = $res->get();
        return is_array($row) && isset($row['bpfKey']);
    }

    /**
     * Counts one wrong PIN against a key, and locks the key at its limit.
     *
     * One INSERT ... ON DUPLICATE KEY UPDATE, so two wrong PINs that arrive
     * together are both counted. A window that ended, on a key that is not
     * locked, starts again from one.
     *
     * @param string $key   The lockout key.
     * @param int    $limit Wrong PINs in the window that lock the key.
     * @param string $now   The current storage-zone datetime.
     *
     * @return void
     */
    public static function recordFailure($key, $limit, $now)
    {
        // One statement, so the read of the count and the write of the new
        // one cannot be split by a second wrong PIN. MySQL and MariaDB
        // evaluate the ON DUPLICATE KEY UPDATE assignments left to right, and
        // a later one sees the columns an earlier one set. The order is
        // therefore load-bearing:
        //   1. bpfCount: start again at 1 when the window ended on a key
        //      that is not locked, else add one.
        //   2. bpfLockedUntil: clear it when the window ended, else lock the
        //      key when the new count reaches the limit.
        //   3. bpfWindowStart LAST: 1 and 2 read the old window start.
        // A named parameter cannot repeat in one statement, hence the
        // numbered copies.
        $cutoff = self::_shift($now, -self::LOCK_WINDOW);
        self::$DB->query(
            'INSERT INTO `bootPinFailures`'
            . ' (`bpfKey`,`bpfCount`,`bpfWindowStart`,`bpfLockedUntil`)'
            . ' VALUES (:key, 1, :now, NULL)'
            . ' ON DUPLICATE KEY UPDATE'
            . ' `bpfCount` = IF(`bpfWindowStart` <= :cutoff1'
            . ' AND (`bpfLockedUntil` IS NULL OR `bpfLockedUntil` <= :now1),'
            . ' 1, `bpfCount` + 1),'
            . ' `bpfLockedUntil` = IF(`bpfWindowStart` <= :cutoff2'
            . ' AND (`bpfLockedUntil` IS NULL OR `bpfLockedUntil` <= :now2),'
            . ' NULL,'
            . ' IF(`bpfCount` >= :limit'
            . ' AND (`bpfLockedUntil` IS NULL OR `bpfLockedUntil` <= :now3),'
            . ' :until, `bpfLockedUntil`)),'
            . ' `bpfWindowStart` = IF(`bpfWindowStart` <= :cutoff3'
            . ' AND (`bpfLockedUntil` IS NULL OR `bpfLockedUntil` <= :now4),'
            . ' :now5, `bpfWindowStart`)',
            [],
            [
                ':key' => $key,
                ':now' => $now,
                ':cutoff1' => $cutoff,
                ':now1' => $now,
                ':cutoff2' => $cutoff,
                ':now2' => $now,
                ':limit' => (int)$limit,
                ':now3' => $now,
                ':until' => self::_shift($now, self::LOCK_SECONDS),
                ':cutoff3' => $cutoff,
                ':now4' => $now,
                ':now5' => $now
            ]
        );
    }

    /**
     * Resolves a typed PIN to the row it opens.
     *
     * 'locked' is answered BEFORE the PIN is looked at, so a locked key
     * learns nothing about whether its guess was right, and a locked key does
     * not count further. 'wrong' is counted against the address, the MAC and
     * the server-wide key. 'ok' is not counted.
     *
     * @param string $pin   The PIN as typed.
     * @param string $scope A SCOPE_* constant.
     * @param string $ip    The client address.
     * @param string $mac   The MAC the client posted, may be empty.
     * @param string $now   The current storage-zone datetime. Only a test
     *                      passes it.
     *
     * @return array result ('ok', 'wrong' or 'locked'), key (the locked key
     *               for 'locked', else ''), and pin (id, scope, targetID,
     *               userID, expires, unattended 0 or 1 for 'ok', else
     *               null). unattended comes from the stored row only.
     */
    public static function resolve($pin, $scope, $ip, $mac, $now = null)
    {
        $now = null === $now ? self::storageNow() : (string)$now;
        $keys = self::lockKeys($ip, $mac);
        foreach (array_keys($keys) as $key) {
            if (self::isLocked($key, $now)) {
                return ['result' => 'locked', 'key' => $key, 'pin' => null];
            }
        }
        $pin = (string)$pin;
        $row = null;
        if (1 === preg_match('/^[0-9]{4,8}$/', $pin)) {
            $found = self::$DB
                ->query(
                    'SELECT `bpID`,`bpScope`,`bpTargetID`,`bpCreatedBy`,'
                    . '`bpExpires`,`bpUnattended` FROM `bootPins`'
                    . ' WHERE `bpHash` = :hash AND `bpScope` = :scope'
                    . ' AND `bpRevoked` = 0 AND `bpExpires` > :now'
                    . ' ORDER BY `bpID` DESC LIMIT 1',
                    [],
                    [
                        ':hash' => self::hashPin($pin),
                        ':scope' => $scope,
                        ':now' => $now
                    ]
                )
                ->fetch()
                ->get();
            if (is_array($found) && isset($found['bpID'])) {
                $row = $found;
            }
        }
        if (null === $row) {
            foreach ($keys as $key => $limit) {
                self::recordFailure($key, $limit, $now);
            }
            return ['result' => 'wrong', 'key' => '', 'pin' => null];
        }
        return [
            'result' => 'ok',
            'key' => '',
            'pin' => [
                'id' => (int)$row['bpID'],
                'scope' => (string)$row['bpScope'],
                'targetID' => (int)$row['bpTargetID'],
                'userID' => (int)$row['bpCreatedBy'],
                'expires' => (string)$row['bpExpires'],
                'unattended' => 1 === (int)($row['bpUnattended'] ?? 0) ? 1 : 0
            ]
        ];
    }
}
