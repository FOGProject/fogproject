<?php
/**
 * Handles the session in db.
 *
 * PHP version 7.4+
 *
 * @category MulticastSession
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGController;
use FOG\Boot\BootMenuBase;
use FOG\Boot\FosTlsPin;
use FOG\Boot\UbootTftpSync;
use FOG\Exception\ArchivePreparing;
use FOG\Exception\DeployRefused;
use FOG\Exception\DuplicateKey;
use FOG\Exception\ServerFault;
use FOG\Managers\ImageArchiveManager;
use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\MulticastSessionAssociationManager;
use FOG\Managers\MulticastSessionManager;
use FOG\Managers\TaskManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Util\DeployPolicy;
use FOG\Util\FirmwareApproval;
use FOG\Util\ImageArchiveStore;
use FOG\Util\ImageChunker;
use FOG\Util\ImagingEngine;
use FOG\Util\StoragePaths;

/**
 * Handles the session in db.
 *
 * @category MulticastSession
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class MulticastSession extends FOGController
{
    /**
     * The multicast sessions table.
     *
     * @var string
     */
    protected $databaseTable = 'multicastSessions';
    /**
     * The multicast sessions common and column names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'msID',
        'name' => 'msName',
        'port' => 'msBasePort',
        'logpath' => 'msLogPath',
        'image' => 'msImage',
        'clients' => 'msClients',
        'sessclients' => 'msSessClients',
        'interface' => 'msInterface',
        'starttime' => 'msStartDateTime',
        'percent' => 'msPercent',
        'stateID' => 'msState',
        'completetime' => 'msCompleteDateTime',
        'isDD' => 'msIsDD',
        'storagegroupID' => 'msNFSGroupID',
        'shutdown' => 'msShutdown',
        'maxwait' => 'msMaxwait',
        'senderpid' => 'msSenderPID',
        'sendernode' => 'msSenderNode',
        'senderstart' => 'msSenderStart',
        'anon5' => 'msAnon5',
        'transferstart' => 'msTransferStart',
        // 0 Auto, 4 IPv4, 6 IPv6 (#2152).
        'family' => 'msFamily',
        // The predicted time of the session in seconds, from
        // HostImagingRate::predictSeconds() when a group deploy created it
        // (#2469). NULL otherwise.
        'predictedSecs' => 'msPredictedSecs',
        // The site node that sends the session, and the session it was split
        // from. NULL for an ordinary session (#2892). Last, so the grid
        // column positions of the fields above do not move.
        'nodeID' => 'msNodeID',
        'parentID' => 'msParentID',
        'archiveGeneration' => 'msArchiveGeneration',
        // The site the session belongs to, NULL for all sites (#3535). Last,
        // as above.
        'siteID' => 'msSiteID'
    ];
    /**
     * A session keeps its archived generation and the site it was made for.
     *
     * @var array
     */
    protected $databaseFieldsInsertOnly = ['archiveGeneration', 'siteID'];
    /**
     * Additional Fields
     *
     * @var array
     */
    protected $additionalFields = [
        'imagename',
        'state'
    ];
    /**
     * Database -> Class field relationships
     *
     * @var array
     */
    protected $databaseFieldClassRelationships = [
        'Image' => [
            'id',
            'image',
            'imagename'
        ],
        'TaskState' => [
            'id',
            'stateID',
            'state'
        ]
    ];
    /**
     * Get's the session's associated image object.
     *
     * @return object
     */
    public function getImage()
    {
        return new Image($this->get('image'));
    }

    /**
     * Validate the image before creating or retargeting a session.
     *
     * @return bool|object
     */
    public function save()
    {
        if ((int)$this->get('image') > 0
            && ((int)$this->get('id') < 1 || isset($this->dirty['image']))
        ) {
            ImagingEngine::assertAllowed($this->getImage(), true);
            // Not the session of a site: its parent passed this.
            if ((int)$this->get('parentID') < 1) {
                // With no group of its own it is in the one of the image.
                StoragePaths::assertMulticast(
                    $this->getImage(),
                    (int)$this->get('storagegroupID') ?: (int)$this->getImage()->getStorageGroup()->get('id')
                );
            }
        }
        return parent::save();
    }
    /**
     * Get's the session's task state.
     *
     * @return object
     */
    public function getTaskState()
    {
        return new TaskState($this->get('stateID'));
    }
    /**
     * The host of every task a session ever had.
     *
     * Read with plain SQL. A scoped read would leave out another site's
     * task, and the callers decide by the hosts they are given.
     *
     * @param int $sessionID The session.
     *
     * @return int[]|null The host ids, or null when the read failed.
     */
    public static function taskHostIDs(int $sessionID): ?array
    {
        $res = self::$DB->query(
            'SELECT DISTINCT `taskHostID` AS `hid` FROM `tasks` '
            . 'WHERE `taskMulticastSessionID` = :ms OR `taskID` IN ('
            . 'SELECT `tID` FROM `multicastSessionsAssoc` WHERE `msID` = :ms2)',
            [],
            ['ms' => $sessionID, 'ms2' => $sessionID]
        );
        $rows = false === $res->error
            ? $res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get()
            : false;
        if (!is_array($rows)) {
            return null;
        }
        return array_values(array_filter(array_map('intval', array_column($rows, 'hid'))));
    }
    /**
     * The sessions a host may join without being asked to.
     *
     * A multicast task joins a waiting session of its image by itself
     * (Host::reuseSessionFilter()). A user who is limited to sites manages a
     * session only when every host in it is in their sites
     * (BootPin::requireSession()). So a host of another site would take the
     * session away from the users who started it, whoever added the host.
     *
     * When sites are in use, every host of the session must be in the same
     * sites as this one. The hosts decide, not the acting user: the scheduler
     * has none. A session with no host was made to be joined by name or by
     * PIN, and nothing says whose it is, so no host joins it by itself.
     *
     * @param array $sessions The sessions, as Route::getList() answers them.
     * @param int   $hostID   The host that needs one.
     *
     * @return array
     */
    public static function joinableBySite(array $sessions, int $hostID): array
    {
        $sessions = array_filter($sessions);
        if (!$sessions || !SiteScope::sitesInUse()) {
            return $sessions;
        }
        return array_filter(
            $sessions,
            static function ($session) use ($hostID) {
                // The session's own site refuses first (#3535).
                if (!self::acceptsHost((int)$session->id, $hostID)) {
                    return false;
                }
                $hosts = self::taskHostIDs((int)$session->id);
                // No host, or a read that failed: not joined. A session of
                // its own is always correct.
                $sites = $hosts
                    ? SiteScope::sitesOfHosts(array_merge($hosts, [$hostID]))
                    : null;
                return null !== $sites
                    && 1 === count(array_unique(array_map('json_encode', $sites)));
            }
        );
    }
    /**
     * The site of a session (#3535). The catch-all is every site, so it is
     * not a session's site.
     *
     * @param int $sessionID The session.
     *
     * @return int|null The site id, 0 for all sites, null when the read
     *                  failed.
     */
    public static function siteOf(int $sessionID): ?int
    {
        $res = self::$DB->query(
            'SELECT `msSiteID` AS `site` FROM `multicastSessions` '
            . 'WHERE `msID` = :ms',
            [],
            ['ms' => $sessionID]
        );
        $rows = false === $res->error
            ? $res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get()
            : false;
        if (!is_array($rows)) {
            return null;
        }
        $site = (int)($rows[0]['site'] ?? 0);
        return $site === SiteScope::catchAllID() ? 0 : $site;
    }
    /**
     * May a host join this session (#3535)? A session with a site takes only
     * a host of that site, or of no site. A read that fails answers no.
     *
     * @param int $sessionID The session.
     * @param int $hostID    The host, 0 for a machine that is not registered.
     *
     * @return bool
     */
    public static function acceptsHost(int $sessionID, $hostID): bool
    {
        if (!SiteScope::sitesInUse()) {
            return true;
        }
        $site = self::siteOf($sessionID);
        if (!$site) {
            return 0 === $site;
        }
        $sites = SiteScope::sitesOfHosts([(int)$hostID]);
        if (null === $sites) {
            return false;
        }
        $own = $sites[(int)$hostID] ?? [];
        return !$own || in_array($site, $own, true);
    }
    /**
     * The sites of the hosts a new session is made for (#3535). A caller that
     * cancels anything reads this first, so a failed read cancels nothing.
     *
     * @param array $hostIDs The hosts.
     *
     * @throws \Exception when the sites cannot be read
     *
     * @return array host id => int[] site ids
     */
    public static function hostSites(array $hostIDs): array
    {
        if (!SiteScope::sitesInUse()) {
            return [];
        }
        // siteForHosts() may ask for the user's sites too: read them now.
        self::writerSites();
        $byHost = SiteScope::sitesOfHosts($hostIDs);
        if (null === $byHost) {
            // Null here would open the session to every site.
            throw new \Exception(_('The sites of the hosts could not be read. Try again.'));
        }
        return $byHost;
    }
    /**
     * The site of a new session made for these hosts (#3535): the one site
     * that every host with a site is in. When they share several, a user who
     * is limited to sites gets the one of those that is theirs.
     *
     * @param array      $hostIDs The hosts.
     * @param array|null $byHost  What hostSites() answered for these hosts, or
     *                            for more. Null reads it.
     *
     * @throws \Exception when the sites cannot be read
     *
     * @return int|null Null for all sites: no host has a site, or they share
     *                  none or more than one.
     */
    public static function siteForHosts(array $hostIDs, ?array $byHost = null): ?int
    {
        if (!SiteScope::sitesInUse()) {
            return null;
        }
        $byHost = null === $byHost
            ? self::hostSites($hostIDs)
            : array_intersect_key($byHost, array_flip($hostIDs));
        $shared = null;
        foreach ($byHost as $sites) {
            if ($sites) {
                $shared = null === $shared
                    ? $sites
                    : array_values(array_intersect($shared, $sites));
            }
        }
        if (count((array)$shared) > 1) {
            $mine = self::writerSites();
            if (null !== $mine) {
                $shared = array_values(array_intersect($shared, $mine));
            }
        }
        return 1 === count((array)$shared) ? (int)$shared[0] : null;
    }
    /**
     * limitedSites() for a write that depends on them: a failed read refuses,
     * instead of reading as no site.
     *
     * @throws \Exception when the user's sites cannot be read
     *
     * @return int[]|null
     */
    public static function writerSites(): ?array
    {
        $mine = self::limitedSites();
        if (null !== $mine
            && SiteScope::sitesUnreadable((int)self::$FOGUser->get('id'))
        ) {
            // Not a 5xx: the API hides the text of one.
            throw new \Exception(_('Your sites could not be read. Try again.'));
        }
        return $mine;
    }
    /**
     * The site of a session whose creator names none (#3535). A user who is
     * limited to sites never makes a session of all sites this way.
     *
     * @throws \Exception 400 when they have no site or several; with no code
     *                    when their sites cannot be read
     *
     * @return int|null Null for all sites: no site limit applies.
     */
    public static function unnamedSite(): ?int
    {
        $mine = self::writerSites();
        if (null === $mine) {
            return null;
        }
        if (1 === count($mine)) {
            return (int)$mine[0];
        }
        throw new \Exception(
            $mine
                ? _('Choose a site for the session.')
                : _('Your account has no site, so it cannot make a multicast session.'),
            HTTPResponseCodes::HTTP_BAD_REQUEST
        );
    }
    /**
     * The sites the acting user is limited to.
     *
     * @return int[]|null Null when no site limit applies to this user.
     */
    public static function limitedSites(): ?array
    {
        if (!SiteScope::sitesInUse() || Authorization::isUnrestricted()) {
            return null;
        }
        $userID = self::$FOGUser->isValid() ? (int)self::$FOGUser->get('id') : 0;
        if (SiteScope::isUnscoped($userID)) {
            return null;
        }
        return SiteScope::userSiteIDs($userID);
    }
    /**
     * The sites a session can be made for, by id. The catch-all is left out.
     *
     * @return array id => name
     */
    public static function siteNames(): array
    {
        $res = self::$DB->query(
            'SELECT `siteID`, `siteName` FROM `sites` '
            . 'WHERE `siteCatchAll` IS NULL ORDER BY `siteName`'
        );
        $rows = false === $res->error
            ? $res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get()
            : false;
        $names = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $names[(int)$row['siteID']] = (string)$row['siteName'];
        }
        return $names;
    }
    /**
     * Does a plugin also limit which hosts a user may see?
     *
     * @return bool
     */
    public static function pluginLimitsHosts(): bool
    {
        return self::$HookManager->hasListeners('API_SCOPE_WHERE')
            || self::$HookManager->hasListeners('API_SCOPE_IDS')
            || self::$HookManager->hasListeners('OBJECT_SCOPE_CHECK');
    }
    /**
     * The hosts that the site check must judge, for a session of one of the
     * acting user's sites (#3535). Such a user manages the session, so a host
     * that is in no site does not refuse them. A host of another site still
     * does: it can move after it joined. A plugin may refuse a host with no
     * site, so then none is left out.
     *
     * @param int   $sessionID The session.
     * @param int[] $hostIDs   The hosts of its tasks.
     *
     * @return int[]|null The hosts to judge. Null when this is not such a
     *                    session, or a read failed: the hosts decide.
     */
    public static function userSiteHosts(int $sessionID, array $hostIDs): ?array
    {
        $mine = self::limitedSites();
        if (!$mine) {
            return null;
        }
        $site = self::siteOf($sessionID);
        if (!$site || !in_array($site, $mine, true)) {
            return null;
        }
        if (self::pluginLimitsHosts()) {
            return $hostIDs;
        }
        $sites = SiteScope::sitesOfHosts($hostIDs);
        if (null === $sites) {
            return null;
        }
        return array_values(
            array_filter(
                $hostIDs,
                static function ($hostID) use ($sites) {
                    return !empty($sites[(int)$hostID]);
                }
            )
        );
    }
    /**
     * The sessions a person may see, as SQL on `multicastSessions` (#3414).
     *
     * The list form of BootPin::mayUseSession(): the session has a host that
     * the user may see, and none that the user may not see. A session of one
     * of the user's sites also shows with no host, and a host in no site does
     * not hide it (#3535, userSiteHosts()). Both links are read, as
     * RouteTasking::_sessionHostIDs() does: a canceled task keeps only the first.
     *
     * @param bool $open True to include a session with no host that is for
     *                   every site. A user may join one, but not cancel it.
     *
     * @return string|null The fragment in parentheses, or null for no limit.
     */
    public static function scopeWhere(bool $open = true): ?string
    {
        $hostScope = Authorization::scopedObjectWhere('host', '`tasks`.`taskHostID`');
        if (!$hostScope) {
            return null;
        }
        $seen = [];
        $ownBad = "NOT ($hostScope)";
        // A plugin may refuse a host with no site, so it then counts.
        if (!self::pluginLimitsHosts()) {
            $ownBad .= ' AND EXISTS (SELECT 1 FROM `siteHostMembers` AS `msm`'
                . ' INNER JOIN `sites` AS `mss` ON `mss`.`siteID` = `msm`.`shmSiteID`'
                . ' WHERE `mss`.`siteCatchAll` IS NULL'
                . ' AND `msm`.`shmHostID` = `tasks`.`taskHostID`)';
        }
        $own = [];
        $others = [];
        foreach ([
            'SELECT 1 FROM `tasks`'
            . ' WHERE `tasks`.`taskMulticastSessionID` = `multicastSessions`.`msID`',
            'SELECT 1 FROM `multicastSessionsAssoc`'
            . ' INNER JOIN `tasks` ON `tasks`.`taskID` = `multicastSessionsAssoc`.`tID`'
            . ' WHERE `multicastSessionsAssoc`.`msID` = `multicastSessions`.`msID`'
        ] as $link) {
            $others[] = "NOT EXISTS ($link AND `tasks`.`taskHostID` > 0"
                . " AND NOT ($hostScope))";
            $seen[] = "EXISTS ($link AND ($hostScope))";
            $own[] = "NOT EXISTS ($link AND `tasks`.`taskHostID` > 0 AND $ownBad)";
        }
        $mine = self::limitedSites();
        if ($open) {
            // No hidden host and no visible host is no host. When only a
            // plugin limits the user, the site of the session does not count.
            $seen[] = null === $mine
                ? '1=1'
                : 'COALESCE(`multicastSessions`.`msSiteID`, 0) IN (0, '
                    . (int)SiteScope::catchAllID() . ')';
        }
        $others = implode(' AND ', $others) . ' AND (' . implode(' OR ', $seen) . ')';
        if ($mine) {
            $others = '(' . $others . ') OR (`multicastSessions`.`msSiteID` IN ('
                . implode(',', array_map('intval', $mine)) . ') AND '
                . implode(' AND ', $own) . ')';
        }
        return "($others)";
    }
    /**
     * The states in which a session is considered to be occupying capacity.
     *
     * @return array
     */
    public static function activeStates()
    {
        return self::fastmerge(
            self::getQueuedStates(),
            (array)self::getProgressState()
        );
    }
    /**
     * How many sessions are currently active, server wide.
     *
     * @return int
     */
    public static function activeCount()
    {
        return (int)Route::getCount(
            'multicastsession',
            ['stateID' => self::activeStates()]
        );
    }
    /**
     * The base ports currently held by active sessions.
     *
     * @return array
     */
    public static function activePorts()
    {
        return array_map(
            'intval',
            (array)Route::getIds(
                'multicastsession',
                ['stateID' => self::activeStates()],
                'port'
            )
        );
    }
    /**
     * The configured pool of multicast base ports.
     *
     * FOG_MULTICAST_PORT_OVERRIDE accepts a comma separated list, one entry
     * per concurrently runnable session. Entries that udp-sender could not
     * use are dropped rather than allowed to fail at spawn time: it takes
     * the base port and base+1, so the value has to be even and leave room
     * above it. An empty or entirely unusable setting yields an empty pool,
     * which callers treat as "not configured".
     *
     * @return array
     */
    public static function portPool()
    {
        $raw = (string)self::getSetting('FOG_MULTICAST_PORT_OVERRIDE');
        $ports = [];
        foreach (preg_split('#[\s,]+#', $raw, -1, PREG_SPLIT_NO_EMPTY) as $p) {
            if (!ctype_digit($p)) {
                continue;
            }
            $p = (int)$p;
            if ($p < 1024 || $p > 65534 || $p % 2 !== 0) {
                continue;
            }
            $ports[$p] = $p;
        }
        return array_values($ports);
    }
    /**
     * Throws when the server is already running its configured maximum.
     *
     * FOG_MULTICAST_MAX_SESSIONS was only ever checked when a session was
     * created from Image Management, so sessions created from a host, a
     * group or a booting machine walked straight past it and the setting
     * never meant what it said.
     *
     * @param int $sessions How many new sessions the caller is about to
     *                      create. A group deploy split by storage group
     *                      (#2313) asks for all of them at once, so a full
     *                      server refuses before the first is created.
     *
     * @throws Exception
     * @return void
     */
    public static function assertCapacity($sessions = 1)
    {
        $max = (int)self::getSetting('FOG_MULTICAST_MAX_SESSIONS');
        if ($max > 0 && self::activeCount() + max(1, (int)$sessions) > $max) {
            throw new DeployRefused(
                sprintf(
                    // FOG_MULTICAST_MAX_SESSIONS of 1 is a normal setting on
                    // a small server, and it is the one value this sentence
                    // used to get wrong: "run 1 multicast tasks".
                    ngettext(
                        /* translators: %d is a number of concurrent sessions */
                        'Server is only configured to run %d multicast task',
                        'Server is only configured to run %d multicast tasks',
                        $max
                    ),
                    $max
                )
            );
        }
    }
    /**
     * The implicit pool used when FOG_MULTICAST_PORT_OVERRIDE is not set.
     *
     * FOG_UDPCAST_STARTINGPORT is the base and each concurrent session takes
     * two ports (udp-sender uses base and base+1), so the window is
     * base .. base + 2 * FOG_MULTICAST_MAX_SESSIONS. That is exactly the
     * range the installer opens in the firewall, and the two are meant to be
     * read together -- see _firewallPortList() in lib/common/functions.sh.
     *
     * @return array
     */
    public static function defaultPortPool()
    {
        $base = (int)self::getSetting('FOG_UDPCAST_STARTINGPORT');
        // Falls back to the installer's UDPCAST_STARTINGPORT default rather
        // than to something arbitrary, so an unusable setting still lands
        // inside the firewalled window.
        if ($base < 1024 || $base > 65534 || $base % 2 !== 0) {
            $base = 63100;
        }
        $sessions = (int)self::getSetting('FOG_MULTICAST_MAX_SESSIONS');
        // 0 means "no cap" to assertCapacity(), but a pool has to be finite.
        // 64 matches the installer default and the window it firewalls.
        if ($sessions < 1) {
            $sessions = 64;
        }
        $ports = [];
        for ($p = $base; $p <= $base + (2 * $sessions) && $p <= 65534; $p += 2) {
            $ports[] = $p;
        }
        return $ports;
    }
    /**
     * Picks a base port for a new session.
     *
     * The first port no active session is holding is taken, which is what
     * makes the pool a concurrency limit rather than one shared port every
     * session collided on. Without an explicit pool the same rule is applied
     * to the implicit window above, so both paths behave identically.
     *
     * This used to rotate FOG_UDPCAST_STARTINGPORT through
     * mt_rand(24576, 32766) * 2 after every allocation, which was wrong three
     * times over:
     *
     *   - it spanned the whole upper port space, so only ~0.8% of sessions
     *     landed in the range the installer firewalls. A firewalled server
     *     multicast once and then failed silently -- the task starts and no
     *     client ever receives data.
     *   - 49152-60999 overlaps Linux's default ephemeral range, so udp-sender
     *     could be handed a port the kernel had already issued to something.
     *   - FOG_UDPCAST_STARTINGPORT is an admin-editable setting. Overwriting
     *     it after every session meant a value set in the UI never survived
     *     to be used twice.
     *
     * Nothing rotates now. The setting means what its own description says:
     * the starting port. Deliberately kept as lowest-free rather than random
     * -- a bounded window plus random selection collides constantly, which is
     * the bug the rotation was papering over in the first place.
     *
     * @param array $taken Ports the caller already picked for sessions it
     *                     has not saved yet. A group deploy split by storage
     *                     group (#2313) picks every port before it saves the
     *                     first session, and the saved sessions are the only
     *                     thing activePorts() can see.
     *
     * @throws Exception
     * @return int
     */
    public static function allocatePort(array $taken = [])
    {
        $pool = self::portPool();
        if (!count($pool)) {
            $pool = self::defaultPortPool();
        }
        $inUse = array_merge(self::activePorts(), array_map('intval', $taken));
        foreach ($pool as $port) {
            if (!in_array($port, $inUse, true)) {
                return $port;
            }
        }
        throw new DeployRefused(
            _('Every configured multicast port is already in use')
        );
    }
    /**
     * Creates one multicast session and its tasks for a list of hosts.
     *
     * The multicast arm of Group::createImagePackage(), extracted so that
     * Retry incomplete hosts (#2259) builds a session the same way a group
     * deploy does. It saves a Queued session, then inserts
     * the task rows and the multicastSessionsAssoc rows in two batches. Each
     * task row carries the session id in taskMulticastSessionID, the lasting
     * link that survives the assoc row being deleted on cancel.
     *
     * The caller does every check on the hosts, image and nodes, passes
     * assertCapacity() and allocatePort(), and only then cancels whatever
     * the new tasks replace. This method runs last.
     *
     * @param array  $hostIDs     The hosts to task. Never empty.
     * @param object $TaskType    The task type, as Route::getItem('tasktype')
     *                            returns it: it needs ->id.
     * @param Image  $Image       The image to send.
     * @param object $StorageGroup The image's storage group.
     * @param object $StorageNode The storage node that serves the session.
     * @param string $taskName    The session and task name.
     * @param string $username    The user creating the tasks.
     * @param mixed  $shutdown    Shut the hosts down after the deploy.
     * @param mixed  $debug       Is the tasking debug.
     * @param mixed  $wol         Wake the hosts on LAN.
     * @param string $passreset   The account to reset, if any.
     * @param int    $family      The IP family: 0 Auto, 4 or 6 (#2152).
     * @param int    $port        The base port, from allocatePort(). The
     *                            caller allocates it, after assertCapacity()
     *                            and before it cancels anything, so a refusal
     *                            cancels nothing.
     * @param int|null $predictedSecs The predicted time of the session, in
     *                            seconds (#2469). Group deploys pass
     *                            HostImagingRate::predictSeconds(); null,
     *                            the default (Retry incomplete hosts),
     *                            stores NULL.
     * @param int|null|false $siteID The session's site, null for all sites,
     *                               when the caller read the sites before it
     *                               canceled anything. False reads it here.
     * @param int|null $archiveGeneration The archived generation to send, or
     *                            null for Current. $StorageNode must hold it,
     *                            and the caller holds a transaction.
     *
     * @throws \Exception When the session cannot be saved, or the sites of the
     *                    hosts cannot be read.
     *
     * @return array sessionID and taskIDs.
     */
    public static function createForHosts(
        array $hostIDs,
        $TaskType,
        $Image,
        $StorageGroup,
        $StorageNode,
        $taskName,
        $username,
        $shutdown,
        $debug,
        $wol,
        $passreset,
        $family,
        $port,
        $predictedSecs = null,
        $siteID = false,
        ?int $archiveGeneration = null
    ) {
        if (null === $archiveGeneration) {
            ImagingEngine::assertAllowed($Image, true);
        }
        $hostIDs = array_values($hostIDs);
        $hostCount = count($hostIDs);
        if ($hostCount < 1) {
            throw new \Exception(_('No hosts to task'));
        }
        $MulticastSession = (new MulticastSession())
            ->set('name', $taskName)
            ->set('port', (int)$port)
            ->set('logpath', $Image->get('path'))
            ->set('image', $Image->get('id'))
            ->set('interface', $StorageNode->get('interface'))
            // QUEUED, and never NULL or 0. FOGMulticastManager selects
            // sessions with `stateID IN getQueuedStates()`, which is
            // range(0, 2) -- so the 0 this used to write was matched by that
            // list and the session was picked up. Schema step 386 read the
            // 0 as the "no reference" sentinel it is everywhere else and made
            // it NULL, and a NULL matches no IN list: the session was
            // created, its tasks were queued, the machines booted and
            // waited, and no udp-sender was ever started. The Active
            // Multicast Tasks grid could not show it either -- it joins
            // msState to taskStates -- so there was no way to cancel it from
            // the UI. Reported in forum topic 18238.
            //
            // 1 is a real taskStates row, which is what the column's foreign
            // key wants, and "queued" is what an unstarted session actually
            // IS. The daemon moves it to In-Progress when it starts the
            // sender.
            ->set('stateID', self::getQueuedState())
            ->set('starttime', self::niceDate()->format('Y-m-d H:i:s'))
            ->set('percent', 0)
            ->set('isDD', $Image->get('imageTypeID'))
            ->set('maxwait', self::getSetting('FOG_UDPCAST_MAXWAIT') * 60)
            ->set('storagegroupID', $StorageGroup->get('id'))
            // The session records its shutdown flag (#2259). A group deploy
            // wrote it on the task rows only, so the session page showed
            // "No" and a retry lost the flag.
            ->set('shutdown', (int)(bool)$shutdown)
            ->set('family', (int)$family)
            ->set('siteID', false === $siteID ? self::siteForHosts($hostIDs) : $siteID)
            ->set(
                'predictedSecs',
                null === $predictedSecs ? null : (int)$predictedSecs
            );
        // A deletemass() of multicastsessionassociation by 'hostID' used to
        // hang off this save(). That table has only ever had
        // msaID/msID/tID -- there is no hostID -- so _buildSql mapped the
        // unknown key to an empty identifier and MariaDB rejected the
        // statement outright (ER_BAD_FIELD_ERROR). deletemass() never checks
        // its return and PDODB::$throwOnQueryError is off, so it failed
        // silently and had done since it was added (222c247a8 merely
        // converted an equally wrong ->destroy()). Nothing depended on it:
        // assoc rows are cleared by taskID in TaskManager::cancel() and by
        // msID in cancel()/complete(). Removed rather than repaired -- a
        // taskID rewrite would duplicate that cleanup and start deleting rows
        // this path has never deleted.
        //
        // A failed save() is refused here. Left alone, the task rows below
        // were written with an empty session id (#2259).
        if (null !== $archiveGeneration) {
            $MulticastSession->set('nodeID', $StorageNode->get('id'));
            $MulticastSession->saveArchived($StorageNode, $archiveGeneration);
        } elseif (!$MulticastSession->save()) {
            throw new ServerFault(_('Failed to create multicast task'));
        }
        $sessionID = (int)$MulticastSession->get('id');
        $batchFields = [
            'name',
            'createdBy',
            'hostID',
            'isForced',
            'stateID',
            'typeID',
            'storagenodeID',
            'wol',
            'imageID',
            'shutdown',
            'isDebug',
            'passreset',
            // The lasting link to the session (#2259).
            'multicastSessionID',
            'firmwareFirst',
            'firmwareBySetting',
        ];
        // #3147: the global setting can put firmware updates first.
        $flags = FirmwareApproval::flagsFor(
            false,
            (int)$TaskType->id,
            (int)$Image->get('id'),
            (bool)$debug
        );
        $batchTask = [];
        for ($i = 0; $i < $hostCount; ++$i) {
            $batchTask[] = [
                $taskName,
                $username,
                $hostIDs[$i],
                0,
                self::getQueuedState(),
                $TaskType->id,
                $StorageNode->get('id'),
                $wol,
                $Image->get('id'),
                $shutdown,
                $debug,
                $passreset,
                $sessionID,
                $flags['firmwareFirst'],
                $flags['firmwareBySetting'],
            ];
        }
        $ids = [];
        try {
            // The exact id of every task row, not range(first, first + rows -
            // 1): that is wrong across insert chunks and when
            // auto_increment_increment is above 1.
            $ids = (new TaskManager())
                ->insertBatch($batchFields, $batchTask)['ids'];
            if (count($ids) !== count($batchTask)) {
                throw new ServerFault(_('Failed to create multicast task'));
            }
            $multicastsessionassocs = [];
            foreach ($batchTask as $index => $val) {
                $multicastsessionassocs[] = [
                    $sessionID,
                    $ids[$index],
                ];
            }
            (new MulticastSessionAssociationManager())
                ->insertBatch(
                    [
                        'msID',
                        'taskID',
                    ],
                    $multicastsessionassocs
                );
        } catch (\Throwable $e) {
            self::_undoCreateForHosts($MulticastSession, $hostIDs, $ids);
            throw $e;
        }
        return [
            'sessionID' => $sessionID,
            'taskIDs' => $ids
        ];
    }
    /**
     * Ends what a failed createForHosts() made: its tasks are canceled and
     * its session goes, as Host::createImagePackage() does it (#3458).
     *
     * Another host can have joined the new session in the meantime. Its task
     * is not touched, and the session then stays for it.
     *
     * Plain SQL, not Route: that would add the caller's site scope, and
     * could miss that other host. Nothing here throws, so the
     * caller's own error is the one that is reported.
     *
     * @param MulticastSession $Session The session the call saved.
     * @param array            $hostIDs The hosts the call tasked.
     * @param array            $taskIDs Its task ids; empty when the insert
     *                                  failed or did not give them all.
     *
     * @return void
     */
    private static function _undoCreateForHosts($Session, array $hostIDs, array $taskIDs)
    {
        $sessionID = (int)$Session->get('id');
        // The hosts of the tasks that the cancel below ends.
        $canceledHosts = [];
        try {
            if (count($taskIDs) < 1) {
                // A part of the rows can be in. They have the link and no
                // association row yet; a host that joined has both.
                $rows = self::$DB->query(
                    'SELECT `taskID` FROM `tasks`'
                    . ' WHERE `taskMulticastSessionID` = ' . $sessionID
                    . ' AND `taskHostID` IN (' . implode(',', array_map('intval', $hostIDs)) . ')'
                    . ' AND NOT EXISTS (SELECT 1 FROM `multicastSessionsAssoc`'
                    . ' WHERE `tID` = `taskID`)'
                )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
                $taskIDs = self::positiveIntIds(array_column((array)$rows, 'taskID'));
            }
            // The rows only. TaskManager::cancel() would also cancel the
            // snapin jobs of these hosts, and this call made none.
            if (!(new TaskManager())->cancelTaskRows($taskIDs, $canceledHosts)) {
                self::logFault(
                    sprintf('The tasks of multicast session %d were not canceled after a failed create', $sessionID)
                );
            }
            if (count($taskIDs) > 0) {
                self::$DB->query(
                    'DELETE FROM `multicastSessionsAssoc`'
                    . ' WHERE `msID` = ' . $sessionID
                    . ' AND `tID` IN (' . implode(',', array_map('intval', $taskIDs)) . ')'
                );
            }
            $joined = self::$DB->query(
                'SELECT COUNT(*) AS `joined` FROM `multicastSessionsAssoc`'
                . ' WHERE `msID` = ' . $sessionID
            )->fetch()->get('joined');
            if (self::$DB->error || ((int)$joined < 1 && !$Session->destroy())) {
                throw new \Exception('the database refused it');
            }
        } catch (\Throwable $e) {
            self::logFault(
                sprintf('Multicast session %d was not removed after a failed create: %s', $sessionID, $e->getMessage())
            );
        }
        (new TaskManager())->resetHostTokens($canceledHosts);
        UbootTftpSync::removeMany($canceledHosts);
    }
    /**
     * Returns the task ids associated with this session.
     *
     * @return array
     */
    public function getAssociatedTaskIDs()
    {
        return (array)Route::getIds(
            'multicastsessionassociation',
            ['msID' => $this->get('id')],
            'taskID'
        );
    }
    /**
     * Can a client still join this session?
     *
     * A row in multicastSessionsAssoc is not a seat on the wire. udp-sender
     * transmits once --min-receivers have connected or --max-wait elapses,
     * whichever comes first, and anything joining after that receives a
     * partial image while still being reported as part of the session. The
     * window is therefore open only until the sender actually begins
     * sending: before it is spawned at all, or while it is still holding
     * for stragglers that have not arrived.
     *
     * @return bool
     */
    public function isJoinable()
    {
        if (!$this->isValid()) {
            return false;
        }
        if (null === $this->archiveGeneration()
            && (int)$this->get('image') > 0 && '' !== ImagingEngine::refusal($this->getImage(), true)
        ) {
            return false;
        }
        // No sender yet, so nothing has been transmitted.
        if ((int)$this->get('senderpid') < 1) {
            return true;
        }
        // The manager records the moment udp-sender's log says the
        // transfer started. That is the one signal that counts every
        // receiver. A machine that joined by name before forum 18086 had no
        // task, so the association count below never saw it; one that joins
        // now has a hostless task and an association row, and this stays the
        // signal for any join that is not counted there. Issue #1922.
        if ($this->get('transferstart')) {
            return false;
        }
        // An unsized session was started with --min-receivers set to
        // whatever had already joined, so it can begin transmitting at any
        // moment and there is no window left to reason about.
        $expected = (int)$this->get('sessclients');
        if ($expected < 1) {
            return false;
        }
        $start = $this->get('senderstart');
        if (!$start) {
            return false;
        }
        // Everyone expected has arrived, so the hold has been satisfied and
        // transmission has begun.
        if (count($this->getAssociatedTaskIDs()) >= $expected) {
            return false;
        }
        $startAt = self::_storedTime($start);
        return null !== $startAt
            && self::niceDate()->getTimestamp()
            < ($startAt + (int)$this->get('maxwait'));
    }
    /**
     * Has the sender of this session started its transfer?
     *
     * A session keeps the transfer time of its last sender until the next one
     * starts, so the time counts only while there is a sender. The manager
     * writes it once per pass. The age of the sender tells nothing: its max
     * wait starts when the first receiver connects.
     *
     * @return bool
     */
    public function isTransferring(): bool
    {
        return (int)$this->get('senderpid') > 0 && !empty($this->get('transferstart'));
    }
    /**
     * Can a host still join, so its firmware step has a point (#3147)?
     *
     * Not isWaiting(): a session that starts again keeps the transfer time of
     * its last sender until the next one starts.
     *
     * @return bool
     */
    public function takesHosts(): bool
    {
        return self::isActive($this->get('stateID')) && !$this->isTransferring();
    }
    /**
     * The sender's first wait for this session, in whole minutes.
     *
     * FOS reads this as mcastMaxWait and derives udp-receiver's
     * --start-timeout from it, so a host that boots after its sender has
     * started, or has given up, fails instead of waiting forever. The
     * kernel argument is in minutes because the 1.5 line already sends
     * FOG_UDPCAST_MAXWAIT under that name and FOS serves both. maxwait is
     * stored in seconds; 0 means the session took the global setting.
     *
     * @return int
     */
    public function maxwaitMinutes()
    {
        $seconds = (int)$this->get('maxwait');
        if ($seconds > 0) {
            return (int)ceil($seconds / 60);
        }
        return max(1, (int)self::getSetting('FOG_UDPCAST_MAXWAIT'));
    }
    /**
     * Claims a session for one node to send, once (#2892).
     *
     * One conditional UPDATE: the claim lands only while no other node holds
     * the session (msSenderNode is NULL, 0 or this node) and the session is
     * not pinned to another site node (msNodeID is NULL or this node). Two
     * nodes in the same tick cannot both win, because the database settles
     * the UPDATE. The answer is read back, not taken from the affected-row
     * count: MariaDB reports 0 rows when the value did not change, which is
     * the case of a node that already holds the claim.
     *
     * @param int $sessionID The session.
     * @param int $nodeID    The node that asks to send it.
     *
     * @return bool True when the node holds the claim now.
     */
    public static function claimSender(int $sessionID, int $nodeID): bool
    {
        if ($sessionID < 1 || $nodeID < 1) {
            return false;
        }
        self::$DB->query(
            'UPDATE `multicastSessions` SET `msSenderNode` = :node '
            . 'WHERE `msID` = :id '
            . 'AND (`msSenderNode` IS NULL OR `msSenderNode` = 0 '
            . 'OR `msSenderNode` = :held) '
            . 'AND (`msNodeID` IS NULL OR `msNodeID` = :pinned)',
            [],
            [
                ':node' => $nodeID,
                ':id' => $sessionID,
                ':held' => $nodeID,
                ':pinned' => $nodeID
            ]
        );
        $owner = self::$DB->query(
            'SELECT `msSenderNode` AS `owner` FROM `multicastSessions` '
            . 'WHERE `msID` = :id',
            [],
            [':id' => $sessionID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();

        return is_array($owner)
            && isset($owner[0]['owner'])
            && (int)$owner[0]['owner'] === $nodeID;
    }
    /**
     * The moment this session's window closes, as a Unix time (#2892).
     *
     * The session's start plus its max wait. Past it, udp-sender no longer
     * holds for stragglers, so PXE boot moves no more hosts into a site child
     * of this session, and a child no longer waits for a host that has not
     * booted. Both rules read this one value, so they cannot disagree. A
     * session with no start time has no window: 0, which is already past.
     *
     * @return int
     */
    public function windowEnd(): int
    {
        $start = self::_storedTime($this->get('starttime'));
        if (null === $start) {
            return 0;
        }
        $seconds = (int)$this->get('maxwait');
        if ($seconds < 1) {
            $seconds = max(1, (int)self::getSetting('FOG_UDPCAST_MAXWAIT')) * 60;
        }
        return $start + $seconds;
    }
    /**
     * Is this session's window still open (#2892)?
     *
     * @return bool
     */
    public function windowIsOpen(): bool
    {
        return self::niceDate()->getTimestamp() < $this->windowEnd();
    }
    /**
     * Has this session waited longer than its max wait?
     *
     * For a session whose image path is missing. One with no readable start
     * time has no age, so it is never over.
     *
     * @return bool
     */
    public function waitIsOver(): bool
    {
        return null !== self::startAge($this->get('starttime'), time())
            && !$this->windowIsOpen();
    }
    /**
     * May this node end the session because its image path is missing?
     *
     * Only the node the session is pinned to, or the stored master of its
     * group. The Location plugin makes a node a master in its own process
     * only, so two nodes can list one session. A path that is missing on such
     * a node can be a replication that has not finished, while the other node
     * has the image and waits for a verification or for bandwidth.
     *
     * A group with no enabled stored master has nobody else to end it. A node
     * that lists the session may then do so, unless another node holds it.
     *
     * @param int $nodeID The node that found no image path.
     *
     * @return bool
     */
    public function mayEndWithoutImage(int $nodeID): bool
    {
        if (!$this->waitIsOver()) {
            return false;
        }
        if ($this->isPinned()) {
            return $nodeID === (int)$this->get('nodeID');
        }
        $masters = array_map(
            'intval',
            (array)Route::getIds(
                'storagenode',
                [
                    'storagegroupID' => (int)$this->get('storagegroupID'),
                    'isMaster' => 1,
                    'isEnabled' => 1
                ]
            )
        );
        return $masters
            ? in_array($nodeID, $masters, true)
            : in_array((int)$this->get('sendernode'), [0, $nodeID], true);
    }
    /**
     * Did this task check in before the session last completed?
     *
     * A completed session starts again when a host joins it once more. Its
     * client count then holds the hosts of the new stream only, and a host of
     * the earlier stream can still have to check out.
     *
     * @param Task $Task The task of a host in this session.
     *
     * @return bool
     */
    public function isFromEarlierStream(Task $Task): bool
    {
        $completed = trim((string)$this->get('completetime'));
        $checkedIn = trim((string)$Task->get('checkInTime'));
        return self::validDate($completed)
            && self::validDate($checkedIn)
            && self::niceDate($checkedIn) < self::niceDate($completed);
    }
    /**
     * The nodes that already hold an active child of a session (#2892).
     *
     * @param int $parentID The parent session.
     *
     * @return array The node ids.
     */
    public static function childNodeIDs(int $parentID): array
    {
        if ($parentID < 1) {
            return [];
        }
        return array_map(
            'intval',
            (array)Route::getIds(
                'multicastsession',
                ['parentID' => $parentID, 'stateID' => self::activeStates()],
                'nodeID'
            )
        );
    }
    /**
     * The task ids of a parent session and of all its children (#2892).
     *
     * A child sends once for the whole family, so its sender is sized by this
     * and not by the hosts that sit in the child itself.
     *
     * @param int $parentID The parent session.
     *
     * @return array
     */
    public static function familyTaskIDs(int $parentID): array
    {
        $ids = (array)Route::getIds(
            'multicastsession',
            ['parentID' => $parentID]
        );
        $ids[] = $parentID;
        return array_values(
            array_unique(
                array_map(
                    'intval',
                    (array)Route::getIds(
                        'multicastsessionassociation',
                        ['msID' => array_map('intval', $ids)],
                        'taskID'
                    )
                )
            )
        );
    }
    /**
     * The tasks still in this session whose host has not booted (#2892).
     *
     * A host that PXE boot has not reached has no boot address on its task
     * yet. A task that checked in has booted, whatever its address, and a
     * hostless token task never boots through PXE, so neither counts.
     *
     * @return array The task ids.
     */
    public function unbootedTaskIDs(): array
    {
        $ids = $this->getAssociatedTaskIDs();
        if (!count($ids)) {
            return [];
        }
        $unbooted = [];
        foreach ((array)Route::getIds(
            'task',
            ['id' => $ids],
            ['id', 'bootIP', 'stateID', 'hostID']
        ) as $row) {
            if ((int)$row['stateID'] === (int)self::getQueuedState()
                && '' === trim((string)($row['bootIP'] ?? ''))
                && (int)($row['hostID'] ?? 0) > 0
            ) {
                $unbooted[] = (int)$row['id'];
            }
        }
        return $unbooted;
    }
    /**
     * May a child of this parent be told to start now (#2892)?
     *
     * A child's sender holds for the whole family, but it cannot see a host
     * that has not booted: that host may still move into it. So the child
     * waits until every task still on the parent has booted, or until the
     * parent's window has closed (windowEnd(), the same value that stops PXE
     * boot moving hosts). A parent that is gone or empty holds nobody back.
     *
     * @param int $parentID The parent session.
     *
     * @return bool
     */
    public static function parentLetsChildStart(int $parentID): bool
    {
        $Parent = new MulticastSession($parentID);
        if (!$Parent->isValid() || !$Parent->windowIsOpen()) {
            return true;
        }
        return [] === $Parent->unbootedTaskIDs();
    }
    /**
     * Is a site child still waiting for a node to send it (#2892)?
     *
     * A child is sent by its site node's own FOGMulticastManager. When that
     * daemon is down, or the node was deleted, nothing sends the session and
     * nothing says so. A child is unclaimed when it is active, has a parent,
     * has no recorded sender, and has waited more than two daemon cycles
     * (MULTICASTSLEEPTIME) since it started: one cycle is the longest a
     * running daemon takes to see it, and the second is the margin. Pure, so
     * the daemon and the task list share the one rule.
     *
     * @param array $row       The session's stateID, parentID, sendernode and
     *                         stored starttime, under those names.
     * @param int   $now       The time now, as a Unix time.
     * @param int   $sleepSecs MULTICASTSLEEPTIME, in seconds.
     *
     * @return bool
     */
    public static function isUnclaimed(array $row, int $now, int $sleepSecs): bool
    {
        if ((int)($row['parentID'] ?? 0) < 1
            || (int)($row['sendernode'] ?? 0) > 0
            || !in_array(
                (int)($row['stateID'] ?? 0),
                array_map('intval', self::activeStates()),
                true
            )
        ) {
            return false;
        }
        $age = self::startAge($row['starttime'] ?? null, $now);
        return null !== $age && $age > 2 * $sleepSecs;
    }
    /**
     * Age in seconds of a stored session start, or null without a valid date.
     *
     * Only a DATETIME written in the storage zone can establish an age.
     * Round-trip the value to reject zero dates and PHP date rollovers.
     *
     * @param mixed $value The stored start.
     * @param int   $now   The current Unix time.
     *
     * @return int|null
     */
    public static function startAge($value, int $now): ?int
    {
        if (!is_string($value) || false !== strpos($value, "\0")) {
            return null;
        }
        $value = trim($value);
        $start = \DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            $value,
            self::storageTimeZone()
        );
        if (false === $start
            || $value !== $start->format('Y-m-d H:i:s')
            || '0000' === $start->format('Y')
        ) {
            return null;
        }
        return $now - $start->getTimestamp();
    }
    /**
     * A stored session time as a Unix time.
     *
     * starttime and senderstart are written by niceDate() in the storage
     * time zone (UTC after the storage epoch, FOG_TZ_INFO before it), so they
     * are read back the same way. strtotime() used PHP's date.timezone, which
     * put every window off by the zone's offset on a box not set to it.
     *
     * @param mixed $value The stored 'Y-m-d H:i:s' value.
     *
     * @return int|null Null when empty or unreadable.
     */
    private static function _storedTime($value): ?int
    {
        $value = trim((string)$value);
        if ('' === $value) {
            return null;
        }
        try {
            return self::niceDate($value)->getTimestamp();
        } catch (\Exception $e) {
            return null;
        }
    }
    /**
     * The words that say why a child is not being sent (#2892).
     *
     * Plain text: the daemon logs it and the task list escapes it when it
     * draws it.
     *
     * @param string $nodeName The site node's name, '' when its node is gone.
     *
     * @return string
     */
    public static function unclaimedNotice(string $nodeName): string
    {
        if ('' === $nodeName) {
            return _('Its site node was deleted, so no node will send this session.');
        }
        return sprintf(
            _('Site node %s has not started this session. Either FOGMulticastManager is not running on it, or the image is missing on it. Check its log.'),
            $nodeName
        );
    }
    /**
     * Is this session pinned to one sending node (#2892)?
     *
     * A site child is pinned to its site node. An archived session is pinned
     * to the node that holds its generation, which can be the group's master.
     *
     * @return bool
     */
    public function isPinned(): bool
    {
        return (int)$this->get('nodeID') > 0;
    }
    /**
     * Does this session run without the rendezvous address?
     *
     * The one copy of the rule for the sender and both boot paths, so they
     * agree. FOG_MULTICAST_RENDEZVOUS is the group master's address (#2892):
     * a site child drops it, and so does an archived session that another
     * node sends. The node's own master flag decides, not
     * getMasterStorageNode(), which probes the node and can answer another.
     *
     * @return bool
     */
    public function skipsRendezvous(): bool
    {
        if (!$this->isPinned()) {
            return false;
        }
        if ((int)$this->get('parentID') > 0) {
            return true;
        }
        $Node = new StorageNode((int)$this->get('nodeID'));
        return 1 !== (int)$Node->get('isMaster')
            || (int)$Node->get('storagegroupID') !== (int)$this->get('storagegroupID');
    }
    /**
     * The node that sends an archived generation, when it is not the master.
     *
     * Only a node that holds the generation can send it. A site node a
     * scheduled client would reach through the native multicast scope and
     * IP-family rules comes first. The master of the host's group is next, as
     * for Current. Without either, the node that holds the generation sends
     * it, in its own group, when that is one of the image's groups.
     *
     * @param Image       $image   The image.
     * @param Host        $host    The host to serve.
     * @param StorageNode $master  The master of the group the host resolves to.
     * @param int         $family  The IP family: 0 Auto, 4 or 6.
     * @param int[]       $holders The nodes that hold the generation.
     *
     * @return array|null [StorageGroup, StorageNode], or null for the master.
     */
    public static function archiveSiteTarget(Image $image, Host $host, StorageNode $master, int $family, array $holders): ?array
    {
        $masterID = (int)$master->get('id');
        $site = BootMenuBase::scopeNode(
            $image,
            (string)$host->get('ip'),
            [],
            static function (StorageGroup $group, StorageNode $node) use ($masterID, $family, $holders): bool {
                $nodeID = (int)$node->get('id');
                if ($nodeID === $masterID || !in_array($nodeID, $holders, true)) {
                    return false;
                }
                try {
                    self::sessionNodeAddress($node->get('id'), trim($node->get('ip')), $family);
                    return true;
                } catch (\Exception $error) {
                    // No known address in the family of the session, so this
                    // node cannot send it. The choice goes on without it.
                    return false;
                }
            },
            $host,
            true
        );
        return $site ?? self::archiveHolderTarget($image, $master, $holders);
    }

    /**
     * The holder of an archived generation, when the master does not hold it.
     *
     * @param Image       $image   The image.
     * @param StorageNode $master  The master Current would be sent from.
     * @param int[]       $holders The nodes that hold the generation.
     *
     * @return array|null [StorageGroup, StorageNode], or null for the master:
     *                    it holds the generation, or no usable node does and
     *                    saveArchived() refuses it.
     */
    public static function archiveHolderTarget(Image $image, StorageNode $master, array $holders): ?array
    {
        if (in_array((int)$master->get('id'), $holders, true)) {
            return null;
        }
        $groups = array_map('intval', (array)$image->get('storagegroups'));
        foreach ($holders as $nodeID) {
            $node = new StorageNode($nodeID);
            $group = new StorageGroup($node->get('storagegroupID'));
            if (in_array((int)$group->get('id'), $groups, true) && $group->hasEnabledNode($nodeID)) {
                return [$group, $node];
            }
        }
        return null;
    }

    /**
     * The archived sessions of this name that have not finished, oldest first.
     *
     * In every storage group: the node that holds the generation sends it,
     * and that node can be in another group than the host's.
     *
     * @param string $name The session name.
     *
     * @return MulticastSession[]
     */
    public static function liveArchivedByName(string $name): array
    {
        // Not getList(): it reads a % in the name as a wildcard.
        $states = self::fastmerge(
            self::getQueuedStates(),
            (array)self::getProgressState()
        );
        $query = self::$DB->link()->prepare(
            'SELECT `msID` FROM `multicastSessions` WHERE `msName` = ?'
            . ' AND `msArchiveGeneration` IS NOT NULL'
            . ' AND `msState` IN (' . implode(',', array_map('intval', $states)) . ') ORDER BY `msID`'
        );
        $query->execute([$name]);
        return self::openFirst(array_map(static function ($id) {
            return new MulticastSession((int)$id);
        }, $query->fetchAll(\PDO::FETCH_COLUMN)));
    }

    /**
     * Puts the sessions a host can still join before the started ones, so a
     * join by name is refused only when no session is open (#3431).
     *
     * @param MulticastSession[] $sessions the sessions, oldest first
     *
     * @return MulticastSession[]
     */
    public static function openFirst(array $sessions): array
    {
        $open = $started = [];
        foreach ($sessions as $session) {
            if ($session->isJoinable()) {
                $open[] = $session;
            } else {
                $started[] = $session;
            }
        }
        return array_merge($open, $started);
    }

    /** Returns the explicit generation, including zero, or null for Current. */
    public function archiveGeneration(): ?int
    {
        $generation = $this->get('archiveGeneration');
        return is_numeric($generation) ? (int)$generation : null;
    }

    /**
     * Save the session and its one Preparing source in the same transaction.
     *
     * @param StorageNode $node       The node that sends the session.
     * @param int         $generation The archived generation.
     *
     * @return void
     */
    public function saveArchived(StorageNode $node, int $generation): void
    {
        $image = $this->getImage();
        $imageID = (int)$this->get('image');
        $nodeID = (int)$node->get('id');
        if (!$node->isValid() || 1 !== (int)$node->get('isEnabled')
            || $nodeID !== (int)$this->get('nodeID')
        ) {
            throw new DeployRefused(_('Archived deployment source is unavailable on the multicast sender'));
        }
        self::$DB->transaction(function () use ($image, $imageID, $nodeID, $generation): void {
            $archives = new ImageArchiveManager();
            $archive = $archives->lockDeploymentArchive($imageID, $generation, $nodeID);
            $legacy = ImageArchiveManager::captureSettings($image);
            $settings = ImageArchiveManager::partcloneSettings($archive['iaCaptureSettings'], $legacy);
            if (null === $settings
                || !(new ImageManifestFileManager())->forGeneration($imageID, $generation)
            ) {
                throw new DeployRefused(_('The archived generation is unavailable for native multicast'));
            }
            $this->set('archiveGeneration', $generation);
            // The snapshot has passed the native engine check. The image's
            // Current engine can have changed since that generation.
            if (!parent::save()) {
                throw new \RuntimeException(
                    _('Failed to create multicast task'),
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                );
            }
            $archives->holdForDeployment(
                $imageID,
                $generation,
                $nodeID,
                'session',
                (int)$this->get('id'),
                null,
                $legacy
            );
        });
    }

    /**
     * Refuse a session whose image cannot be sent by multicast.
     *
     * An archived session is judged by the engine recorded with its
     * generation. The image's Current engine can have changed since.
     *
     * @throws DeployRefused             The archived generation cannot run.
     * @throws \InvalidArgumentException The Current image cannot run.
     */
    public function assertEngineAllowed(): void
    {
        if (null === $this->archiveGeneration()) {
            ImagingEngine::assertAllowed($this->getImage(), true);
            return;
        }
        $settings = (new ImageArchiveManager())->deploymentSettings('session', (int)$this->get('id'));
        if (null === $settings
            || ImagingEngine::PARTCLONE !== ($settings['engine'] ?? $this->getImage()->get('engine'))
        ) {
            throw new DeployRefused(
                _('The archived generation is unavailable for native multicast'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
    }

    /**
     * The architecture name pinned with an archived session; empty is unknown.
     *
     * @throws DeployRefused When the source or the architecture is not readable.
     *
     * @return string
     */
    public function archivedArchName(): string
    {
        $settings = (new ImageArchiveManager())->deploymentSettings('session', (int)$this->get('id'));
        if (null === $settings) {
            throw new DeployRefused(_('Archived deployment source is unavailable'));
        }
        return ImageArchiveManager::settingsArchName($this->getImage(), $settings);
    }

    /**
     * Resolve the Ready source against the recorded archive store.
     *
     * The session must be active. The one exception is a client that is still
     * finishing after udp-sender's exit completed the session: hostinfo.php
     * names its task. No sender starts and no host checks in that way.
     *
     * @param int|null $senderID If supplied, the node starting udp-sender.
     * @param int      $taskID   The task that asks, or 0 for a session read.
     * @param bool     $checkLocalMount The caller runs on the storage node. A
     *                                  node of this machine is always checked.
     * @return array The verified folder and its captured settings.
     */
    public function archivedSource(?int $senderID = null, int $taskID = 0, bool $checkLocalMount = false): array
    {
        try {
            $generation = $this->archiveGeneration();
            $node = $this->siteNode();
            if (null === $generation || null === $node
                || (null !== $senderID && $senderID !== (int)$node->get('id'))
                || (!self::isActive($this->get('stateID')) && !$this->_taskIsFinishing($taskID))
            ) {
                throw new DeployRefused(_('Archived deployment source is unavailable on the multicast sender'));
            }
            $image = $this->getImage();
            $imageID = (int)$this->get('image');
            if ($imageID < 1 || $imageID !== (int)$image->get('id')) {
                throw new DeployRefused(_('Archived deployment source is unavailable'));
            }
            $nodeID = (int)$node->get('id');
            $sessionID = (int)$this->get('id');
            $checkLocalMount = $checkLocalMount || FosTlsPin::ownsHost((string)$node->get('ip'));
            $archives = new ImageArchiveManager();
            $source = $archives->readyDeployment('session', $sessionID, $nodeID, null, $imageID, $checkLocalMount);
            $server = ImageArchiveStore::serverDir((string)self::getSetting('FOG_UUID'));
            if (null !== $source && $source['generation'] === $generation && '' !== $server
                && ImagingEngine::PARTCLONE === ($source['settings']['engine'] ?? $image->get('engine'))
            ) {
                return $source + [
                    'path' => ImageChunker::CHUNK_DIR . '/' . $server . '/' . ImageArchiveStore::DEPLOY_DIR . '/' . $source['id'],
                ];
            }
            if ($archives->deploymentPreparing($sessionID, $imageID, $nodeID, $generation, null, 'session', $checkLocalMount)) {
                throw new ArchivePreparing(sprintf(_('Preparing archived generation %d'), $generation));
            }
        } catch (DeployRefused $error) {
            throw $error;
        } catch (\Exception $error) {
            throw new DeployRefused(_('Archived deployment source is unavailable'), 0, $error);
        }
        throw new DeployRefused(_('Archived deployment source is unavailable'));
    }

    /**
     * Did this completed session leave the task for its own checkout?
     *
     * The tasks complete(true) leaves: linked to this session, and checked in
     * or in progress.
     *
     * @param int $taskID The task.
     *
     * @return bool
     */
    private function _taskIsFinishing(int $taskID): bool
    {
        if ($taskID < 1 || (int)$this->get('stateID') !== (int)self::getCompleteState()) {
            return false;
        }
        $Task = new Task($taskID);
        return (int)$Task->get('multicastSessionID') === (int)$this->get('id')
            && in_array(
                (int)$Task->get('stateID'),
                [(int)self::getCheckedInState(), (int)self::getProgressState()],
                true
            );
    }

    /**
     * The storage node that sends this session, when it is a site node's.
     *
     * @return StorageNode|null Null when the session is sent by its group's
     *                          master, or when the node is gone or disabled.
     */
    public function siteNode(): ?StorageNode
    {
        $nodeID = (int)$this->get('nodeID');
        if ($nodeID < 1) {
            return null;
        }
        $Node = new StorageNode($nodeID);
        return $Node->isValid() && 1 === (int)$Node->get('isEnabled')
            ? $Node
            : null;
    }
    /**
     * The site child of a parent session for one site node (#2892).
     *
     * Returns the child the node already holds, or makes it: a copy of the
     * parent that the site node sends. It runs under one GET_LOCK, so two
     * clients of one site that boot together reach one child, and the unique
     * key on (msParentID, msNodeID) is the second guard if a lock is lost.
     * One lock only, because MySQL before 5.7.5 and MariaDB before 10.0.2
     * release the first lock when a connection takes a second. The port
     * allocation runs inside it, so two children never take one port.
     *
     * Null means the client stays in the parent: no lock in time, a refusal
     * on capacity or ports, a child that is finished or already sending, or
     * a save that failed. One line is logged for a refusal.
     *
     * @param MulticastSession $parent The parent session.
     * @param StorageNode      $node   The site node.
     * @param StorageGroup     $group  The group the node is reached through.
     * @param int              $taskID A task to move from the parent into the
     *                                 child before the lock is released, so a
     *                                 new child is never visible with no
     *                                 task. 0 moves none.
     *
     * @return MulticastSession|null
     */
    public static function childFor(
        MulticastSession $parent,
        StorageNode $node,
        StorageGroup $group,
        int $taskID = 0
    ): ?MulticastSession {
        $parentID = (int)$parent->get('id');
        $nodeID = (int)$node->get('id');
        // Past the parent's window no host moves: its sender goes without
        // stragglers, and so would the child.
        if ($parentID < 1 || $nodeID < 1 || !$parent->windowIsOpen()
            || null !== $parent->archiveGeneration()
            || '' !== ImagingEngine::refusal($parent->getImage(), true)
        ) {
            return null;
        }
        try {
            return self::withPortLock(
                static function () use ($parent, $node, $group, $taskID) {
                    return self::_childUnderLock($parent, $node, $group, $taskID);
                }
            );
        } catch (\Exception $e) {
            if (self::PORT_LOCK_BUSY !== $e->getCode()) {
                throw $e;
            }
            self::info(
                sprintf(
                    _('Multicast session %d: the site child for node %d is busy; the host stays in the session'),
                    $parentID,
                    $nodeID
                )
            );
            return null;
        }
    }
    /**
     * The exception code withPortLock() throws when it gets no lock in time.
     * 503 because the router passes a 4xx/5xx code through as the status:
     * the server is briefly busy, and the same request can succeed later.
     *
     * @var int
     */
    const PORT_LOCK_BUSY = 503;
    /**
     * The status a web form answers when the port lock stayed busy, with the
     * Retry-After header the API sends too. Nothing was created.
     *
     * @return int
     */
    public static function busyStatus(): int
    {
        header('Retry-After: 1');
        return HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE;
    }
    /**
     * Runs a callable under the multicast port lock.
     *
     * A port is free only until the next session is saved, so choosing one
     * and saving the session that holds it is one critical section: a site
     * child, a retry and an admin-created session must not take one port.
     * Every caller that allocates a port and saves the session runs here.
     * It is re-entrant: when this connection already holds the lock, the
     * callable runs and the lock is left to its owner. It never takes a
     * second GET_LOCK() on the connection, because MySQL before 5.7.5 and
     * MariaDB before 10.0.2 release the first lock when it does.
     *
     * The U-Boot boot files that $fn changes are written after the lock is
     * released, also when $fn throws. A slow TFTP server would otherwise keep
     * the lock, and the next session create would answer 503 (#3413).
     *
     * @param callable $fn The work. Its return value is returned.
     *
     * @throws \Exception With code PORT_LOCK_BUSY when no lock came in time.
     * @return mixed
     */
    public static function withPortLock(callable $fn)
    {
        // A lock name counts for the whole database server, so it carries the
        // database: two FOG servers on one of them do not wait for each other.
        $lockName = 'fog_mc_port_' . md5(self::$DB->dbName());
        $link = self::$DB->link();
        try {
            $held = $link->prepare(
                'SELECT IS_USED_LOCK(:name) = CONNECTION_ID()'
            );
            $held->execute([':name' => $lockName]);
            $mine = $held->fetchColumn();
            $held->closeCursor();
        } catch (\Throwable $e) {
            // GET_LOCK() below asks on the same connection. When it fails too,
            // the call is refused and logged. When it works, a second lock of
            // one connection is safe on every server that FOG supports.
            $mine = null;
        }
        if ('1' === (string)$mine) {
            return $fn();
        }
        $got = null;
        try {
            $lock = $link->prepare('SELECT GET_LOCK(:name, :wait)');
            $lock->execute([':name' => $lockName, ':wait' => 5]);
            $got = $lock->fetchColumn();
            $lock->closeCursor();
        } catch (\Throwable $e) {
            $got = null;
            // The exception below says that the lock is busy, so the real
            // cause is only here.
            self::logFault('Multicast port lock: ' . $e->getMessage());
        }
        if ('1' !== (string)$got) {
            throw new \Exception(
                _('Another multicast session is being created. Try again.'),
                self::PORT_LOCK_BUSY
            );
        }
        UbootTftpSync::hold();
        try {
            return $fn();
        } finally {
            try {
                $free = $link->prepare('SELECT RELEASE_LOCK(:name)');
                $free->execute([':name' => $lockName]);
                $free->closeCursor();
            } catch (\Throwable $e) {
                // The lock goes with the connection.
                unset($e);
            }
            UbootTftpSync::release();
        }
    }
    /**
     * The child of one (parent, node) pair, made if none exists.
     *
     * @param MulticastSession $parent The parent session.
     * @param StorageNode      $node   The site node.
     * @param StorageGroup     $group  The group of the node.
     * @param int              $taskID The task to move in, 0 for none.
     *
     * @return MulticastSession|null
     */
    private static function _childUnderLock(
        MulticastSession $parent,
        StorageNode $node,
        StorageGroup $group,
        int $taskID = 0
    ): ?MulticastSession {
        $Child = self::_childMade($parent, $node, $group);
        if (!$Child || $taskID < 1) {
            return $Child;
        }
        // Still under the lock: no other request sees the child with no task.
        if (!self::moveTask($taskID, (int)$parent->get('id'), (int)$Child->get('id'))) {
            // A child made for this client alone and left empty is canceled.
            if (!count($Child->getAssociatedTaskIDs())) {
                $Child->cancel();
            }
            return null;
        }
        return $Child;
    }
    /**
     * The child of one (parent, node) pair, made if none exists.
     *
     * @param MulticastSession $parent The parent session.
     * @param StorageNode      $node   The site node.
     * @param StorageGroup     $group  The group of the node.
     *
     * @return MulticastSession|null
     */
    private static function _childMade(
        MulticastSession $parent,
        StorageNode $node,
        StorageGroup $group
    ): ?MulticastSession {
        $parentID = (int)$parent->get('id');
        $nodeID = (int)$node->get('id');
        $found = self::_childRow($parentID, $nodeID);
        if ($found) {
            return self::_childTakes($found) ? $found : null;
        }
        try {
            self::assertCapacity();
            $port = self::allocatePort();
        } catch (\Exception $e) {
            self::info(
                sprintf(
                    _('Multicast session %d: no site child for node %d (%s); the host stays in the session'),
                    $parentID,
                    $nodeID,
                    $e->getMessage()
                )
            );
            return null;
        }
        return self::_childInsert($parent, $node, $group, (int)$port);
    }
    /**
     * Inserts the child of one (parent, node) pair on a port.
     *
     * The unique key on (msParentID, msNodeID) is the second guard if the
     * port lock is lost: the insert is a plain one, so a duplicate leaves the
     * first child untouched, and that first child is returned.
     *
     * @param MulticastSession $parent The parent session.
     * @param StorageNode      $node   The site node.
     * @param StorageGroup     $group  The group of the node.
     * @param int              $port   The port from allocatePort().
     *
     * @return MulticastSession|null
     */
    private static function _childInsert(
        MulticastSession $parent,
        StorageNode $node,
        StorageGroup $group,
        int $port
    ): ?MulticastSession {
        $parentID = (int)$parent->get('id');
        $nodeID = (int)$node->get('id');
        $Child = (new MulticastSession())
            ->set('name', sprintf('%s - %s', $parent->get('name'), $node->get('name')))
            ->set('port', $port)
            ->set('logpath', $parent->get('logpath'))
            ->set('image', $parent->get('image'))
            ->set('interface', $node->get('interface'))
            ->set('stateID', self::getQueuedState())
            ->set('starttime', self::niceDate()->format('Y-m-d H:i:s'))
            ->set('percent', 0)
            ->set('isDD', $parent->get('isDD'))
            ->set('maxwait', $parent->get('maxwait'))
            ->set('storagegroupID', $group->get('id'))
            ->set('shutdown', $parent->get('shutdown'))
            ->set('family', $parent->get('family'))
            ->set('predictedSecs', $parent->get('predictedSecs'))
            ->set('nodeID', $nodeID)
            ->set('parentID', $parentID)
            ->set('siteID', $parent->get('siteID'));
        try {
            // A plain INSERT: the upsert would overwrite the child another
            // request made first, and the re-select below would never run.
            $saved = $Child->plainInsert()->save();
        } catch (DuplicateKey $e) {
            $saved = false;
        }
        if (!$saved) {
            // The unique key refused: another request made it first.
            $found = self::_childRow($parentID, $nodeID);
            return $found && self::_childTakes($found) ? $found : null;
        }
        return $Child;
    }
    /**
     * Does a child still take hosts?
     *
     * Not isJoinable(): that treats a session with no sessclients as "may
     * transmit at any moment", and a child is always in that case, yet its
     * sender holds for the whole family (--min-receivers) until CMD_GO. A
     * child takes hosts while it is active and has not begun to transmit.
     *
     * @param MulticastSession $Child The child.
     *
     * @return bool
     */
    private static function _childTakes(MulticastSession $Child): bool
    {
        return in_array(
            (int)$Child->get('stateID'),
            array_map('intval', self::activeStates()),
            true
        ) && !$Child->get('transferstart');
    }
    /**
     * The child row of a (parent, node) pair, in any state, or null.
     *
     * @param int $parentID The parent session.
     * @param int $nodeID   The site node.
     *
     * @return MulticastSession|null
     */
    private static function _childRow(int $parentID, int $nodeID): ?MulticastSession
    {
        $ids = (array)Route::getIds(
            'multicastsession',
            ['parentID' => $parentID, 'nodeID' => $nodeID]
        );
        $id = (int)reset($ids);
        if ($id < 1) {
            return null;
        }
        $Found = new MulticastSession($id);
        return $Found->isValid() ? $Found : null;
    }
    /**
     * Moves one task from a parent session into its child (#2892).
     *
     * The association row moves with one conditional UPDATE (it moves only
     * while it is still in the parent, so a retried boot changes nothing),
     * and the task's lasting link is written directly, because save() fills
     * an empty link only. Returns true when the task is in the child now.
     *
     * @param int $taskID   The task.
     * @param int $parentID The session the task is in now.
     * @param int $childID  The child to move it to.
     *
     * @return bool
     */
    public static function moveTask(int $taskID, int $parentID, int $childID): bool
    {
        if ($taskID < 1 || $parentID < 1 || $childID < 1) {
            return false;
        }
        // The task moves only into a child that is still active: a child
        // canceled or finished before the move takes no one.
        $states = array_values(array_unique(array_map('intval', self::activeStates())));
        if (!count($states)) {
            return false;
        }
        $marks = [];
        $args = [':child' => $childID, ':task' => $taskID, ':parent' => $parentID];
        foreach ($states as $i => $state) {
            $marks[] = ':state' . $i;
            $args[':state' . $i] = $state;
        }
        self::$DB->query(
            'UPDATE `multicastSessionsAssoc` AS a '
            . 'INNER JOIN `multicastSessions` AS c ON c.`msID` = :child '
            . 'SET a.`msID` = c.`msID` '
            . 'WHERE a.`tID` = :task AND a.`msID` = :parent '
            . 'AND c.`msState` IN (' . implode(',', $marks) . ')',
            [],
            $args
        );
        $now = self::$DB->query(
            'SELECT `msID` FROM `multicastSessionsAssoc` WHERE `tID` = :task',
            [],
            [':task' => $taskID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!is_array($now) || 1 !== count($now)
            || (int)$now[0]['msID'] !== $childID
        ) {
            return false;
        }
        self::$DB->query(
            'UPDATE `tasks` SET `taskMulticastSessionID` = :child '
            . 'WHERE `taskID` = :task',
            [],
            [':child' => $childID, ':task' => $taskID]
        );
        $failed = (bool)self::$DB->error;
        // 0 rows is a retried move (the link already names the child) or a
        // task row that is gone: read it to tell which.
        if (!$failed && 0 === self::$DB->affectedRows()) {
            $link = self::$DB->query(
                'SELECT `taskMulticastSessionID` FROM `tasks` WHERE `taskID` = :task',
                [],
                [':task' => $taskID]
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
            $failed = !is_array($link) || 1 !== count($link)
                || (int)$link[0]['taskMulticastSessionID'] !== $childID;
        }
        if ($failed) {
            // Undo, so the task stays in the parent and the caller sees it.
            self::$DB->query(
                'UPDATE `multicastSessionsAssoc` SET `msID` = :parent '
                . 'WHERE `tID` = :task AND `msID` = :child',
                [],
                [':child' => $childID, ':task' => $taskID, ':parent' => $parentID]
            );
            return false;
        }
        return true;
    }
    /**
     * Lowers the number of hosts this session waits for.
     *
     * Called when one host is canceled out of a session that keeps running.
     * sessclients is the size a session was created for, and
     * MulticastTask::getAllMulticastTasks() holds udp-sender for
     * max(associated, sessclients) receivers. Left alone, a session sized for N would still wait for the
     * host just removed. A session created without a size (sessclients 0)
     * is sized by its associations, and the caller has already deleted
     * this host's row, so there is nothing to lower.
     *
     * The column is written directly, not through save(): this object may
     * be stale, and save() writes every field it holds. The object takes
     * the new value too, so a cancel() that follows does not write the old
     * one back.
     *
     * @param int $removed How many hosts left the session.
     *
     * @return int How many machines the session still expects by name.
     */
    public function removeExpectedClients($removed = 1)
    {
        $expected = (int)$this->get('sessclients');
        $removed = (int)$removed;
        if ($expected < 1 || $removed < 1) {
            return max(0, $expected);
        }
        $left = self::$DB->retryTransaction(function () use ($removed): int {
            $id = (int)$this->get('id');
            // Two refused hosts can leave together. Decrement the stored
            // count instead of replacing it with a stale object's count.
            $row = self::$DB->query(
                'SELECT `msSessClients` FROM `multicastSessions` WHERE `msID` = :id FOR UPDATE',
                [],
                [':id' => $id]
            )->fetch()->get();
            $remaining = (int)($row['msSessClients'] ?? 0);
            $left = max(0, $remaining - $removed);
            if ($left !== $remaining) {
                (new MulticastSessionManager())->update(['id' => $id], '', ['sessclients' => $left]);
            }
            return $left;
        });
        $this->set('sessclients', $left);
        return $left;
    }
    /**
     * Is a session in one of the active states?
     *
     * The one copy of the test: isWaiting(), startNow() and the session
     * page's payload all read it, so they cannot drift apart (#2258).
     *
     * @param mixed $stateID The session's state id.
     *
     * @return bool
     */
    public static function isActive($stateID): bool
    {
        return in_array(
            (int)$stateID,
            array_map('intval', self::activeStates()),
            true
        );
    }
    /**
     * Is a session still waiting for hosts, so Start Now means something?
     *
     * True when the session is in an active state and the sender's log has
     * not yet shown the transfer start. The Start Now button's state and the
     * server's refusal must agree, so both read this one test (#2258).
     *
     * @param mixed $stateID       The session's state id.
     * @param mixed $transferstart The session's transfer start time.
     *
     * @return bool
     */
    public static function isWaiting($stateID, $transferstart): bool
    {
        return self::isActive($stateID) && empty($transferstart);
    }
    /**
     * The tasks whose host updates its firmware before it joins (#3147).
     *
     * @param array $taskIDs The task ids to look in. An empty list finds none.
     *
     * @return int[]
     */
    public static function updatingTaskIDs(array $taskIDs): array
    {
        return count($taskIDs) < 1 ? [] : array_map(
            'intval',
            (array)Route::getIds(
                'task',
                [
                    'id' => $taskIDs,
                    'stateID' => self::getProgressState(),
                    'firmwareStage' => FirmwareApproval::STAGE_RUNNING
                ]
            )
        );
    }
    /**
     * The tasks whose host has arrived at its session.
     *
     * The one copy of the rule for startNow() and
     * MulticastTask::startIfAllConnected(). A task is checked in when its host
     * arrives, and TaskQueue::checkIn() then moves it to in progress. A host
     * that still updates its firmware is in progress too, and has not arrived.
     *
     * @param array $taskIDs The task ids to look in. An empty list finds none.
     *
     * @return int[]
     */
    public static function arrivedTaskIDs(array $taskIDs): array
    {
        return count($taskIDs) < 1 ? [] : array_values(array_diff(
            array_map(
                'intval',
                (array)Route::getIds(
                    'task',
                    [
                        'id' => $taskIDs,
                        'stateID' => [
                            self::getCheckedInState(),
                            self::getProgressState()
                        ]
                    ]
                )
            ),
            self::updatingTaskIDs($taskIDs)
        ));
    }
    /**
     * Starts the transfer now, with the hosts that have joined.
     *
     * udp-sender holds for the number of receivers the session was sized
     * for, until --max-wait. This does not talk to udp-sender. It cancels
     * the tasks that have not arrived and lowers sessclients to the hosts
     * left, and MulticastTask::startIfAllConnected() then sends the start
     * message on its next tick: the session expects fewer hosts than
     * udp-sender was launched with, and every remaining task has arrived.
     * Issue #2258.
     *
     * The limit: a host that checked in but whose receiver never connects
     * still holds the start, up to --max-wait.
     *
     * @throws \Exception 404 for no such session, 409 when the session has
     *                    started, is not active, or no host has joined, 500
     *                    when a task could not be canceled.
     *
     * @return int How many tasks were canceled.
     */
    public function startNow()
    {
        if (!$this->isValid()) {
            throw new \Exception(
                _('No such multicast session.'),
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
        $this->assertEngineAllowed();
        // Two messages, one predicate: isWaiting() is what the button reads,
        // so this refusal can never disagree with it.
        if (!self::isWaiting($this->get('stateID'), $this->get('transferstart'))) {
            throw new \Exception(
                self::isActive($this->get('stateID'))
                    ? _('This multicast session has already started.')
                    : _('This multicast session is no longer active.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        $ids = $this->getAssociatedTaskIDs();
        // With no task the query is not needed.
        $arrived = [];
        if (count($ids)) {
            $arrived = self::arrivedTaskIDs($ids);
        }
        // With nobody here there is nothing to start, and canceling the
        // rest would empty the session.
        if (!count($arrived)) {
            throw new \Exception(
                _('No host has joined this session yet.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        $unarrived = [];
        // $ids cannot be empty here: an arrived task came from it, and an
        // empty list already threw 409 above.
        // A host that still updates its firmware has not joined either
        // (#3147). FOS ends the update before it asks for its task again.
        $queued = array_merge(
            (array)Route::getIds(
                'task',
                [
                    'id' => $ids,
                    'stateID' => [self::getQueuedState()]
                ]
            ),
            self::updatingTaskIDs($ids)
        );
        foreach ($queued as $queuedID) {
            // A hostless token task from an old FOS never checks in but
            // may already be connected, so it is kept. Same rule as
            // MulticastTask::startIfAllConnected().
            if ((new Task($queuedID))->isHostless()) {
                continue;
            }
            $unarrived[] = $queuedID;
        }
        // Before sessclients is lowered, so the session does not start with a
        // task that is still active.
        if (count($unarrived) && !(new TaskManager())->cancel($unarrived)) {
            throw new \Exception(
                _('The cancel did not finish. Try again.'),
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
            );
        }
        // A session joined by name expects machines that have no task, so
        // the cancel above did not lower sessclients far enough. Written
        // directly, not through save(): see removeExpectedClients().
        $left = count($this->getAssociatedTaskIDs());
        if ((int)$this->get('sessclients') > $left) {
            (new MulticastSessionManager())->update(
                ['id' => $this->get('id')],
                '',
                ['sessclients' => $left]
            );
            $this->set('sessclients', $left);
        }
        return count($unarrived);
    }
    /**
     * The hosts of this session that can be retried (#2259).
     *
     * A host qualifies when its latest task in this session is Failed or
     * Canceled. The tasks of the session are found by the lasting link
     * taskMulticastSessionID and by the association rows, so a task from
     * before schema 491, and a task canceled by hand, are both found. A
     * canceled task has lost its association row, which is why the column
     * exists. The latest task of a host is its highest task id: a host whose
     * latest task is Complete or still active is not a candidate.
     * A hostless task and a host that no longer exists are left out.
     *
     * @return array A list of rows: hostID, hostName, taskID, stateName.
     */
    public function retryCandidates(): array
    {
        if (!$this->isValid()) {
            return [];
        }
        $tasks = $this->_sessionTasks(['id', 'hostID', 'stateID']);
        // The latest task of each host wins.
        ksort($tasks);
        $latest = [];
        foreach ($tasks as $taskID => $task) {
            $hostID = (int)$task['hostID'];
            if ($hostID > 0) {
                $latest[$hostID] = $task;
            }
        }
        $failed = (int)self::getFailedState();
        $canceled = (int)self::getCancelledState();
        $incomplete = [];
        foreach ($latest as $hostID => $task) {
            $stateID = (int)$task['stateID'];
            if ($stateID === $failed || $stateID === $canceled) {
                $incomplete[$hostID] = $task;
            }
        }
        if (count($incomplete) < 1) {
            return [];
        }
        // A host that a later deploy already completed is done, whichever
        // session that deploy was in: a retry's own session is a new one, so
        // the latest task above never sees it. Every deploy type counts,
        // custom types included (#3809). A newer ACTIVE task is not
        // dropped here, retryPlan() leaves that host out as busy.
        foreach ((array)Route::getIds(
            'task',
            [
                'hostID' => array_keys($incomplete),
                'stateID' => [(int)self::getCompleteState()],
                'typeID' => TaskType::deployIDs()
            ],
            ['id', 'hostID']
        ) as $done) {
            $hostID = (int)$done['hostID'];
            if (isset($incomplete[$hostID])
                && (int)$done['id'] > (int)$incomplete[$hostID]['id']
            ) {
                unset($incomplete[$hostID]);
            }
        }
        if (count($incomplete) < 1) {
            return [];
        }
        $hostNames = [];
        foreach ((array)Route::getIds(
            'host',
            ['id' => array_keys($incomplete)],
            ['id', 'name']
        ) as $host) {
            $hostNames[(int)$host['id']] = (string)$host['name'];
        }
        $stateNames = [];
        foreach ((array)Route::getIds(
            'taskstate',
            ['id' => [$failed, $canceled]],
            ['id', 'name']
        ) as $state) {
            $stateNames[(int)$state['id']] = (string)$state['name'];
        }
        $rows = [];
        foreach ($incomplete as $hostID => $task) {
            // A host that no longer exists has no name row.
            if (!isset($hostNames[$hostID])) {
                continue;
            }
            $rows[] = [
                'hostID' => $hostID,
                'hostName' => $hostNames[$hostID],
                'taskID' => (int)$task['id'],
                'stateName' => $stateNames[(int)$task['stateID']] ?? ''
            ];
        }
        usort(
            $rows,
            function ($a, $b) {
                return strnatcasecmp($a['hostName'], $b['hostName']);
            }
        );
        return $rows;
    }
    /**
     * Decides which of the selected hosts a retry would task, and how.
     *
     * Reads only. The selected ids are cut to retryCandidates(), so an id
     * that is not a candidate is ignored, not an error. A host that holds an
     * active imaging task is left out, by the same filter a group task uses
     * (Group::activeTaskFilter()). Two or more hosts left means one new
     * multicast session; one host left means a unicast deploy (#2259).
     *
     * @param array $hostIDs The hosts the admin selected.
     *
     * @throws \Exception 409 when no selected host is a candidate, or every
     *                    one of them already has a task.
     *
     * @return array mode ('multicast' or 'unicast'), hostIDs (to task),
     *               names (their names, by host id) and leftOut (the names
     *               of the hosts left out).
     */
    public function retryPlan(array $hostIDs): array
    {
        $candidates = [];
        foreach ($this->retryCandidates() as $row) {
            $candidates[(int)$row['hostID']] = $row['hostName'];
        }
        $selected = array_values(
            array_intersect(
                array_unique(array_map('intval', $hostIDs)),
                array_keys($candidates)
            )
        );
        if (count($selected) < 1) {
            throw new \Exception(
                _('None of the selected hosts can be retried.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        // Every imaging type shares one init list, so the multicast type's
        // is the one a group multicast task checks against too. The filter
        // adds the custom imaging types.
        $busy = [];
        foreach ((array)Route::getIds(
            'task',
            Group::activeTaskFilter(
                $selected,
                (new TaskType())->isInitNeededTasking(true)
            ),
            ['id', 'hostID']
        ) as $active) {
            $busy[(int)$active['hostID']] = true;
        }
        $leftOut = [];
        $tasking = [];
        foreach ($selected as $hostID) {
            if (isset($busy[$hostID])) {
                $leftOut[] = $candidates[$hostID];
                continue;
            }
            $tasking[$hostID] = $candidates[$hostID];
        }
        if (count($tasking) < 1) {
            throw new \Exception(
                _('Every selected host already has a task.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        return [
            'mode' => count($tasking) > 1 ? 'multicast' : 'unicast',
            'hostIDs' => array_keys($tasking),
            'names' => $tasking,
            'leftOut' => $leftOut
        ];
    }
    /**
     * Does any task of this session carry the shutdown flag?
     *
     * The tasks are found by the lasting link and by the association rows,
     * as retryCandidates() finds them (#2259).
     *
     * @return bool
     */
    private function _anyTaskShutdown(): bool
    {
        foreach ($this->_sessionTasks(['id', 'shutdown']) as $task) {
            if (!empty($task['shutdown'])) {
                return true;
            }
        }
        return false;
    }
    /**
     * The acting user's change of Shutdown after deploy for a session.
     *
     * The checks of startnowPost(), kept with the work so a test can drive
     * them: a session with a host outside the user's sites is not found,
     * and the user must be allowed to start multicast tasks (#2286).
     *
     * @param int  $sessionID The session.
     * @param bool $shutdown  Shut the hosts down after the deploy.
     *
     * @throws \Exception 404 for a session out of scope, 403 for the type.
     *
     * @return int How many tasks changed.
     */
    public static function changeShutdown(int $sessionID, bool $shutdown): int
    {
        BootPin::requireSession($sessionID);
        Authorization::assertTaskType(
            TaskType::MULTICAST,
            'multicastsession',
            $sessionID
        );
        return (new self($sessionID))->setShutdown($shutdown);
    }
    /**
     * Sets the shutdown flag of the session and of its unfinished tasks.
     *
     * FOS reads the task flag from the completion reply, so a change made
     * while the session runs reaches every host that has not finished
     * (#2286). Only a live task changes: Queued, Checked In or In Progress.
     * A task in any other state keeps its flag.
     * The tasks are found as _sessionTasks() finds them.
     *
     * @param bool $shutdown Shut the hosts down after the deploy.
     *
     * @throws \Exception 404 for no such session.
     *
     * @return int How many tasks changed.
     */
    public function setShutdown(bool $shutdown): int
    {
        if (!$this->isValid()) {
            throw new \Exception(
                _('No such multicast session.'),
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
        $flag = $shutdown ? 1 : 0;
        // Written directly, not through save(), as startNow() does.
        (new MulticastSessionManager())->update(
            ['id' => $this->get('id')],
            '',
            ['shutdown' => $flag]
        );
        $this->set('shutdown', $flag);
        $live = self::getLiveStates();
        $unfinished = [];
        foreach ($this->_sessionTasks(['id', 'stateID']) as $taskID => $task) {
            if (in_array((int)$task['stateID'], $live, true)) {
                $unfinished[] = $taskID;
            }
        }
        // With no unfinished task the update is not needed.
        if (count($unfinished) > 0) {
            (new TaskManager())->update(
                ['id' => $unfinished],
                '',
                ['shutdown' => $flag]
            );
        }
        return count($unfinished);
    }
    /**
     * Deletes association rows and stores the end state, in one transaction,
     * for cancel() and complete().
     *
     * A stop or a failed save between the two left a live session with no
     * association row. The manager then canceled it as empty, although every
     * host had finished.
     *
     * The row is locked and loaded again first. The multicast manager loads
     * the session once, when it first sees it, and save() writes a set column
     * only when it differs from that copy:
     *
     * - The shutdown flag: an admin can have changed it with setShutdown()
     *   (#2286), and the retry that reads this object must carry the stored
     *   one.
     * - The client count: the first copy holds 0, and check-ins count up in
     *   the database. The 0 of an ended session was "no change" and never
     *   written, so a host that rebooted stayed refused (#3464).
     *
     * @param int        $stateID The end state.
     * @param array|null $links   The filter of the association rows to delete,
     *                            null for none.
     *
     * @throws \Exception when a transaction the caller opened must roll back
     *
     * @return bool|object This session, or false when nothing was changed.
     */
    private function _end($stateID, ?array $links)
    {
        $run = function () use ($stateID, $links) {
            self::$DB->query(
                'SELECT `msID` FROM `multicastSessions` WHERE `msID` = :id FOR UPDATE',
                [],
                [':id' => (int)$this->get('id')]
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
            // Every run starts from the row, not from what a run that was
            // rolled back had set.
            $this->dirty = [];
            if (!$this->load()->wasFound()) {
                throw new \PDOException('the session could not be read');
            }
            if (null !== $links) {
                // As a value: a refused delete throws here. It would end the
                // daemon otherwise.
                Route::asValue(
                    static function () use ($links) {
                        Route::deletemass('multicastsessionassociation', $links);
                    }
                );
            }
            if ((int)self::getCompleteState() === (int)$stateID) {
                $this->set('percent', 100);
            }
            $saved = $this
                ->set('stateID', $stateID)
                ->set('name', '')
                ->set('clients', 0)
                ->set('completetime', self::niceDate()->format('Y-m-d H:i:s'))
                ->save();
            if (!$saved) {
                // Thrown, so that the delete is not committed.
                throw new \PDOException('the save was refused');
            }
            return $saved;
        };
        try {
            return self::$DB->retryTransaction($run);
        } catch (\Exception $e) {
            if (self::$DB->hasActiveTransaction()) {
                throw $e;
            }
            self::logFault(
                sprintf(
                    'Multicast session %d was not ended: %s',
                    (int)$this->get('id'),
                    $e->getMessage()
                )
            );
            return false;
        }
    }
    /**
     * The tasks this session ever had, keyed by task id (#2259).
     *
     * A task is found by its lasting link (taskMulticastSessionID) and by
     * its association row, for a task made before the link column existed.
     * This is the one copy of that rule.
     *
     * @param array $fields The task fields to read; must include 'id'.
     *
     * @return array
     */
    private function _sessionTasks(array $fields): array
    {
        $tasks = [];
        foreach ((array)Route::getIds(
            'task',
            ['multicastSessionID' => (int)$this->get('id')],
            $fields
        ) as $task) {
            $tasks[(int)$task['id']] = $task;
        }
        // A task that has an association row and no link yet. With none the
        // second query is not needed.
        $assocIDs = array_diff(
            array_map('intval', $this->getAssociatedTaskIDs()),
            array_keys($tasks)
        );
        if (count($assocIDs) > 0) {
            foreach ((array)Route::getIds(
                'task',
                ['id' => array_values($assocIDs)],
                $fields
            ) as $task) {
                $tasks[(int)$task['id']] = $task;
            }
        }
        return $tasks;
    }
    /**
     * Retries the selected hosts of this session (#2259).
     *
     * Two or more hosts become one new multicast session, and one host
     * becomes a unicast Deploy task, both of this session's image. The
     * session's own shutdown flag and IP family carry over. The original
     * hosts are not touched: their old tasks stay Failed or Canceled.
     *
     * This does not check permissions. The caller must hold task.task, must
     * have checked the site scope of the session and of every host, and must
     * have checked the task type permission (TaskManagement::retryhostsPost()
     * does all three).
     *
     * @param array       $hostIDs    The hosts the admin selected.
     * @param string      $username   The user creating the tasks.
     * @param string|null $expectMode The mode the caller checked the task
     *                                type permission for: 'multicast' or
     *                                'unicast'. A host can get a task between
     *                                the caller's check and this plan, which
     *                                would change the mode; the retry then
     *                                refuses rather than create a task type
     *                                nobody checked. Null skips the check.
     *
     * @throws \Exception 409 for no candidate, every host busy, a changed
     *                    mode, or an image that is not valid or not enabled.
     *
     * @return array mode, sessionID (null for unicast), taskIDs, retried
     *               (host names) and leftOut (host names).
     */
    public function retryHosts(
        array $hostIDs,
        string $username,
        ?string $expectMode = null
    ): array {
        if (null !== $this->archiveGeneration()) {
            throw new DeployRefused(_('Create a new archived multicast session to retry this deployment'));
        }
        ImagingEngine::assertAllowed($this->getImage(), true);
        $plan = $this->retryPlan($hostIDs);
        if (null !== $expectMode && $plan['mode'] !== $expectMode) {
            throw new \Exception(
                _('The hosts changed. Reload the page and try again.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        $Image = new Image($this->get('image'));
        if (!$Image->isValid()) {
            throw new \Exception(
                _('Image is not valid'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        if (!$Image->get('isEnabled')) {
            throw new \Exception(
                _('Image is not enabled'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        // The session's name is cleared when it is canceled, so fall back to
        // its number. A whole phrase with one %s, so a translation can move
        // the name.
        $name = '' !== trim((string)$this->get('name'))
            ? (string)$this->get('name')
            : sprintf(_('Session %d'), (int)$this->get('id'));
        $taskName = sprintf(_('%s retry'), $name);
        // A boolean, as every tasking caller passes it. The session's own
        // flag, or a flag on any of its tasks: a group deploy made before
        // #2259 wrote taskShutdown only, and its retry must keep it.
        $shutdown = (bool)$this->get('shutdown')
            || $this->_anyTaskShutdown();
        $family = (int)$this->get('family');
        $hostIDs = $plan['hostIDs'];
        if ('unicast' === $plan['mode']) {
            // One host: a unicast Deploy of this session's image. The task
            // row names the image and the host's assigned image is not
            // touched (Host::createImagePackage() $taskImageID).
            $Deploy = Route::getItem('tasktype', TaskType::DEPLOY);
            if (!$Deploy) {
                throw new \Exception(
                    _('Unable to find the Deploy task type'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            $Host = new Host($hostIDs[0]);
            $Host->createImagePackage(
                $Deploy,
                $taskName,
                $shutdown,
                false,
                false,
                false,
                $username,
                '',
                false,
                false,
                false,
                false,
                0,
                0,
                false,
                $family,
                0,
                (int)$Image->get('id')
            );
            return [
                'mode' => 'unicast',
                'sessionID' => null,
                'taskIDs' => [(int)$Host->get('task')->get('id')],
                'retried' => array_values($plan['names']),
                'leftOut' => $plan['leftOut']
            ];
        }
        // This session's own group and its master, not the image's: a group
        // deploy split by storage group (#2313) made this session in one of
        // several groups, and the retried hosts belong with its sender. A
        // session saved with no valid group falls back to the image's, where
        // every session used to be made.
        $StorageGroup = new StorageGroup($this->get('storagegroupID'));
        if (!$StorageGroup->isValid()) {
            $StorageGroup = $Image->getStorageGroup();
        }
        if (!$StorageGroup->isValid()) {
            throw new \Exception(
                _('The image storage group assigned is not valid'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        $StorageNode = $StorageGroup->getMasterStorageNode();
        if (!$StorageNode->isValid()) {
            throw new \Exception(
                _('Unable to find master Storage Node'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        // Under Require Verified the master needs a verified copy (#2429),
        // refused before anything is canceled.
        DeployPolicy::assertSessionVerified($Image, $StorageNode);
        StoragePaths::assertMulticast($Image, (int)$StorageGroup->get('id'));
        // Read before anything is canceled too (#3535).
        $siteID = $this->_retrySite($hostIDs);
        // Past every check: a Deploy starts clean, so cancel the snapins an
        // earlier task left queued, as a group deploy does (forum 18325).
        // Capacity first, so a full server cancels nothing.
        // The port too, before any cancel, as Group does: a refusal for
        // either cancels nothing.
        // The port is picked and its session saved under one lock, so a site
        // child or an admin-made session cannot take the same port between.
        $made = self::withPortLock(
            static function () use (
                $hostIDs,
                $Image,
                $StorageGroup,
                $StorageNode,
                $taskName,
                $username,
                $shutdown,
                $family,
                $siteID
            ) {
                self::assertCapacity();
                $port = self::allocatePort();
                Host::cancelQueuedSnapins($hostIDs);
                return self::createForHosts(
                    $hostIDs,
                    Route::getItem('tasktype', TaskType::MULTICAST),
                    $Image,
                    $StorageGroup,
                    $StorageNode,
                    $taskName,
                    $username,
                    $shutdown,
                    false,
                    false,
                    '',
                    $family,
                    $port,
                    null,
                    $siteID
                );
            }
        );
        // A wget-less U-Boot board finds its task over TFTP only. Best
        // effort, as Group::createImagePackage() does it.
        UbootTftpSync::materializeMany($hostIDs);
        return [
            'mode' => 'multicast',
            'sessionID' => $made['sessionID'],
            'taskIDs' => array_map('intval', $made['taskIDs']),
            'retried' => array_values($plan['names']),
            'leftOut' => $plan['leftOut']
        ];
    }
    /**
     * The site of the session that retries hosts of this one (#3535): this
     * session's, when it has one and every retried host may join it. If not,
     * the site the hosts share.
     *
     * @param int[] $hostIDs The retried hosts.
     *
     * @throws \Exception when the sites cannot be read
     *
     * @return int|null
     */
    private function _retrySite(array $hostIDs): ?int
    {
        if (!SiteScope::sitesInUse()) {
            return null;
        }
        $site = self::siteOf((int)$this->get('id'));
        if (null === $site) {
            throw new \Exception(_('The sites of the hosts could not be read. Try again.'));
        }
        $byHost = self::hostSites($hostIDs);
        foreach ($byHost as $sites) {
            if ($sites && !in_array($site, $sites, true)) {
                return self::siteForHosts($hostIDs, $byHost);
            }
        }
        return $site ?: null;
    }
    /**
     * Cancels this particular session.
     *
     * @return bool|object What save() returns: false on a failed save. False
     *                     too when a task could not be ended: the session is
     *                     then left open.
     */
    public function cancel()
    {
        $find = ['msID' => $this->get('id')];
        $taskIDs = Route::getIds(
            'multicastsessionassociation',
            $find,
            'taskID'
        );
        // A session whose tasks could not be canceled stays open (#3409).
        $fileHosts = [];
        if (!(new TaskManager())->cancelTaskRows($taskIDs, $fileHosts)) {
            return false;
        }
        $saved = $this->_end(self::getCancelledState(), $find);
        // The hosts of the tasks this call ended, after the locks (#4701).
        (new TaskManager())->resetHostTokens($fileHosts);
        UbootTftpSync::removeMany($fileHosts);
        return $saved;
    }
    /**
     * Completes this particular session.
     *
     * The multicast manager calls this with $awaitCheckout = true when
     * udp-sender exits on its own. At that moment the clients have only
     * received the last partition. They still run their post-download
     * steps and then check out through Post_Stage2, which is what closes
     * each task and its imaging log. Completing their tasks here took
     * the task away before that call arrived, so every client got "No
     * Active Task found for Host" and the imaging log was never closed
     * (forum topic 18254). In that mode the session is still closed, so
     * it does not block the group, but the tasks of hosts that received
     * the image are left for their own checkout, and so are their
     * association rows, which is how checkout finds the session.
     *
     * @param bool $awaitCheckout leave received tasks for the client.
     *
     * @return bool|object What save() returns: false on a failed save. False
     *                     too when a task could not be ended: the session is
     *                     then left open.
     */
    public function complete($awaitCheckout = false)
    {
        $taskIDs = $this->getAssociatedTaskIDs();
        $awaiting = [];
        $ended = true;
        $fileHosts = [];
        // Of those, the hosts of the tasks that are canceled, not completed.
        $canceledHosts = [];
        // An association row is not proof the host ever received anything.
        // A task that never even checked in was never on the wire, so
        // completing it reports a deployment that did not happen.
        //
        // The predicate is deliberately narrow. A host that arrived is at
        // checked-in or, once TaskQueue::checkIn() has run, in progress, and
        // checked-in (2) is itself inside getQueuedStates() (0..2), so
        // testing against that whole set would cancel every task in every
        // session. Only the states below checked-in mean "never arrived".
        // Percent is avoided for the same reason: a task reporting 99 at the
        // final flush is a success and must never be turned into a failure.
        if (count($taskIDs)) {
            $neverStarted = (array)Route::getIds(
                'task',
                [
                    'id' => $taskIDs,
                    'stateID' => array_values(
                        array_diff(
                            self::getQueuedStates(),
                            [self::getCheckedInState()]
                        )
                    )
                ]
            );
            // A host in the firmware step has not joined (#3147), so its
            // task is not complete. It is not canceled either: the updates
            // run. The host is told at its check-in that it is late.
            $updating = (array)Route::getIds(
                'task',
                [
                    'id' => $taskIDs,
                    'stateID' => self::getProgressState(),
                    'firmwareStage' => FirmwareApproval::STAGE_RUNNING
                ]
            );
            $received = array_values(
                array_diff($taskIDs, $neverStarted, $updating)
            );
            if ($awaitCheckout && count($received)) {
                $awaiting = (array)Route::getIds(
                    'task',
                    [
                        'id' => $received,
                        'stateID' => [
                            self::getCheckedInState(),
                            self::getProgressState()
                        ]
                    ]
                );
            } elseif (count($received)) {
                // Only a live task moves: one that already ended keeps its
                // state (#3409).
                $ended = (new TaskManager())->completeTaskRows(
                    $received,
                    $fileHosts
                );
            }
            $awaiting = array_merge($awaiting, $updating);
            $ended = (new TaskManager())->cancelTaskRows(
                $neverStarted,
                $canceledHosts
            ) && $ended;
            $fileHosts = self::fastmerge($fileHosts, $canceledHosts);
        }
        if (!$ended) {
            (new TaskManager())->resetHostTokens($canceledHosts);
            UbootTftpSync::removeMany($fileHosts);
            return false;
        }
        $find = ['msID' => $this->get('id')];
        if (count($awaiting)) {
            $find['taskID'] = array_values(array_diff($taskIDs, $awaiting));
        }
        $saved = $this->_end(
            self::getCompleteState(),
            !isset($find['taskID']) || count($find['taskID']) ? $find : null
        );
        (new TaskManager())->resetHostTokens($canceledHosts);
        UbootTftpSync::removeMany($fileHosts);
        return $saved;
    }
}
