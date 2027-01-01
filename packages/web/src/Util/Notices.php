<?php
/**
 * The notices above every page.
 *
 * PHP version 7.4+
 *
 * @category Notices
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Auth\Authorization;
use FOG\Auth\Identity;
use FOG\Base\FOGBase;
use FOG\Db\PDODB;
use FOG\Items\UserPref;
use FOG\Managers\ImageCopyWaitManager;
use FOG\Managers\PluginManager;
use FOG\Managers\UserPrefManager;
use FOG\Net\CertExpiry;
use FOG\Net\NetworkServices;
use FOG\Router\Route;

/**
 * The notices above every page (#3974).
 *
 * Each check answers one of three things: a fact (the problem is there),
 * false (nothing is wrong), or null (it cannot tell). Only a fact shows a
 * notice. Only false, from a check that ran now, deletes the choice of the
 * user to hide it, so a problem that is solved and comes back shows again.
 *
 * The answers stay in the session for CACHE_TTL, under the ID of the
 * effective user. The session holds facts, never the translated text, and
 * the permission and the preference are read on every request. The fact of
 * pool-copy-wait names an image, and that of two-masters names storage groups,
 * so these two do not stay: a user who loses the right to one of them sees its
 * name on no other page (#4190, #4639).
 *
 * A user hides a notice with the preference PREF_PREFIX and its key. The
 * value is {"stamp": "...", "until": <unix time or null>}. It decides only
 * what shows, never access.
 *
 * @category Notices
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Notices extends FOGBase
{
    /**
     * How long the session keeps the answer of a check, in seconds.
     *
     * @var int
     */
    const CACHE_TTL = 300;
    /**
     * The session key of the answers: user ID => notice key => ts and fact.
     *
     * @var string
     */
    const SESSION_KEY = 'FOG_NOTICES';
    /**
     * What the preference that hides a notice starts with.
     *
     * @var string
     */
    const PREF_PREFIX = 'notice.';
    /**
     * The levels, the most serious first.
     *
     * @var array
     */
    const LEVELS = ['danger', 'warning'];
    /**
     * The stamp of a notice that has only one state.
     *
     * @var string
     */
    const STAMP_FIXED = '1';
    /**
     * How many storage groups the notice two-masters names at most.
     *
     * @var int
     */
    const GROUPS_NAMED = 5;
    /**
     * The keys of the core notices, in the order they show.
     *
     * @var array
     */
    const KEYS = [
        'plugin-update',
        'login-retention',
        'stored-key',
        'https-certificate',
        'pool-copy-wait',
        'two-masters'
    ];

    /**
     * The notices the signed-in user sees now, the most serious first.
     *
     * @param bool  $fresh   true runs each check again
     * @param int   $now     the time now, Unix seconds
     * @param array $session the session, which keeps the answers
     *
     * @return array one array per notice: key, stamp, level, title, names (a
     *               list of text and url), more (the text after the names, or
     *               ''), text and link (url and text, or null)
     */
    public static function visible(bool $fresh, int $now, array &$session): array
    {
        $userID = (int)self::$FOGUser->get('id');
        if ($userID < 1) {
            return [];
        }
        $prefs = self::_prefs($userID);
        $notices = [];
        foreach (self::KEYS as $key) {
            if (!self::_permitted($key)) {
                continue;
            }
            $stays = !in_array($key, ['pool-copy-wait', 'two-masters'], true);
            $kept = $stays ? $session[self::SESSION_KEY][$userID][$key] ?? null : null;
            if ($fresh || !self::_keeps($kept, $now)) {
                $kept = ['ts' => $now, 'fact' => self::_run($key, $now, $session)];
                if ($stays) {
                    $session[self::SESSION_KEY][$userID][$key] = $kept;
                }
                if (false === $kept['fact']) {
                    self::_forget($userID, $key, $prefs);
                }
            }
            if (is_array($kept['fact'])) {
                $notices[] = ['key' => $key] + self::_describe($key, $kept['fact']);
            }
        }
        $notices = array_merge($notices, self::_fromPlugins());

        return self::_rank(
            array_filter(
                $notices,
                static function (array $notice) use ($prefs, $now): bool {
                    return !self::_hidden(
                        $prefs[self::PREF_PREFIX . $notice['key']] ?? '',
                        $notice['stamp'],
                        $now
                    );
                }
            )
        );
    }
    /**
     * Drops what is kept about the served certificate. Called after a new one
     * is in use, so the next page load reads it.
     *
     * @param array $session the session
     *
     * @return void
     */
    public static function forgetCertificate(array &$session): void
    {
        foreach (array_keys((array)($session[self::SESSION_KEY] ?? [])) as $userID) {
            unset($session[self::SESSION_KEY][$userID]['https-certificate']);
        }
        unset($session[CertExpiry::SESSION_KEY]);
        $file = self::_certificateFile();
        if (is_file($file)) {
            @unlink($file);
        }
    }
    /**
     * The file that keeps the end time of the served certificate.
     *
     * @return string
     */
    private static function _certificateFile(): string
    {
        return FOG_CACHE_DIR . DS . 'cert-expiry.cache.json';
    }
    /**
     * The names of notices, for the list of the hidden ones (#3975): the core
     * notices, and those that plugins raise now.
     *
     * @return array notice key => name
     */
    public static function names(): array
    {
        return self::_coreNames() + array_column(self::_fromPlugins(), 'title', 'key');
    }
    /**
     * The fixed names of the core notices. A title can hold a number that is
     * known only while the notice is raised.
     *
     * @return array notice key => name
     */
    private static function _coreNames(): array
    {
        return [
            'plugin-update' => _('Plugins need a database update'),
            'login-retention' => _('Host login records are kept forever'),
            'stored-key' => _('Stored secret key missing or wrong'),
            'https-certificate' => _('HTTPS certificate'),
            'pool-copy-wait' => _('An image has no newest copy in a storage pool'),
            'two-masters' => _('A storage group has more than one master node')
        ];
    }
    /**
     * Whether the user may see a notice.
     *
     * The stored key and the certificate show to every signed-in user, as
     * they did on the Dashboard.
     *
     * @param string $key the notice key
     *
     * @return bool
     */
    private static function _permitted(string $key): bool
    {
        switch ($key) {
            case 'plugin-update':
                // The permission that the post of the update needs.
                return Authorization::can(
                    Authorization::resolvePagePermission('plugin', 'upgrade', true)
                );
            case 'login-retention':
                // The permission that the retention settings need (ADR 0021
                // Decision 9): no one else can act on the notice.
                return Authorization::can('audit.manage');
            case 'stored-key':
            case 'https-certificate':
                return true;
            case 'pool-copy-wait':
                return Authorization::can('image.view');
            case 'two-masters':
                // The permission that the page of the storage group needs.
                return Authorization::can(
                    Authorization::resolvePagePermission('storagegroup', 'edit', false)
                );
        }
        return false;
    }
    /**
     * Runs one check, with every failed read as an exception.
     *
     * getSetting() and getCount() answer a failed read with an empty value
     * or end the request. Here a failed read must be "cannot tell", never
     * "nothing is wrong".
     *
     * @param string $key     the notice key
     * @param int    $now     the time now, Unix seconds
     * @param array  $session the session, the second cache of CertExpiry
     *
     * @return array|false|null the fact, false for nothing wrong, or null
     */
    private static function _run(string $key, int $now, array &$session)
    {
        $throwing = PDODB::$throwOnQueryError;
        PDODB::$throwOnQueryError = true;
        Route::$_rethrowDepth++;
        try {
            switch ($key) {
                case 'plugin-update':
                    return self::_checkPluginUpdate();
                case 'login-retention':
                    return self::_checkLoginRetention();
                case 'stored-key':
                    return self::_checkStoredKey();
                case 'https-certificate':
                    return self::_checkHttpsCertificate($session);
                case 'pool-copy-wait':
                    return self::_checkPoolCopyWait($now);
                case 'two-masters':
                    return self::_checkTwoMasters();
            }
            return null;
        } catch (\Throwable $e) {
            self::logFault('Notice ' . $key . ': ' . $e->getMessage());
            return null;
        } finally {
            Route::$_rethrowDepth--;
            PDODB::$throwOnQueryError = $throwing;
        }
    }
    /**
     * Whether installed plugins wait for a database update.
     *
     * @return array|false
     */
    private static function _checkPluginUpdate()
    {
        $waiting = [];
        foreach ((new PluginManager())->getPluginsNeedingUpdate() as $plugin) {
            $waiting[] = [
                (string)$plugin->get('name'),
                (string)$plugin->get('version')
            ];
        }
        if (!count($waiting)) {
            return false;
        }
        sort($waiting);
        return [
            'stamp' => hash('sha256', (string)json_encode($waiting)),
            'level' => 'warning',
            'count' => count($waiting)
        ];
    }
    /**
     * Whether host login records are kept forever.
     *
     * ADR 0023 Decision 7. A new install gets a bounded window from the
     * installer. An upgrade does not, because some administrators must keep
     * the records by law, so this notice asks for the choice instead.
     *
     * Nothing is wrong once a window is set, or while the table is empty: a
     * server that never recorded a login has no question to answer yet.
     *
     * @return array|false
     */
    private static function _checkLoginRetention()
    {
        if ((int)self::getSetting('FOG_USERTRACKING_RETENTION_DAYS') > 0
            || Route::getCount('usertracking') < 1
        ) {
            return false;
        }
        return ['stamp' => self::STAMP_FIXED, 'level' => 'warning'];
    }
    /**
     * Whether stored.key is missing, or is another server's key, while
     * sealed values exist (#3156).
     *
     * @return array|false
     */
    private static function _checkStoredKey()
    {
        // hasCanary() reads a failed query as "no canary", which is "nothing
        // is wrong" here. This read throws instead, and fills the cache that
        // hasCanary() reads.
        self::getSetting(StoredSecret::CANARY_SETTING);
        // The canary row exists once the sweep sealed anything, in the core
        // or in a plugin. No scan of the columns that hold sealed values.
        if (!StoredSecret::hasCanary() || StoredSecret::usable()) {
            return false;
        }
        return ['stamp' => self::STAMP_FIXED, 'level' => 'danger'];
    }
    /**
     * Whether the served HTTPS certificate is near its end or past it (#2590).
     *
     * CertExpiry keeps the end time for an hour, or for a minute while it
     * shows this notice, so most checks open no connection to this server. With no HTTPS listener, or a certificate
     * that cannot be read, the check cannot tell.
     *
     * @param array $session the session, the second cache of CertExpiry
     *
     * @return array|false|null
     */
    private static function _checkHttpsCertificate(array &$session)
    {
        $validTo = CertExpiry::cached(
            static function () {
                return CertExpiry::servedExpiry(new NetworkServices());
            },
            self::_certificateFile(),
            time(),
            $session
        );
        if (null === $validTo) {
            return null;
        }
        $banner = CertExpiry::banner(CertExpiry::daysLeft($validTo, time()));
        if (null === $banner) {
            return false;
        }
        return [
            'stamp' => $banner['level'] . ':' . $validTo,
            'level' => $banner['level'],
            'days' => $banner['days']
        ];
    }
    /**
     * Whether the newest copy of an image waits for a storage node (#4190).
     *
     * It covers only what the signed-in user may see. When only other waits
     * are due, it cannot tell: "nothing is wrong" would delete the choice to
     * hide the notice.
     *
     * @param int $now the time now, Unix seconds
     *
     * @return array|false|null
     */
    private static function _checkPoolCopyWait(int $now)
    {
        $waits = (new ImageCopyWaitManager())->due($now);
        if (!$waits) {
            return null === $waits ? null : false;
        }
        $copies = [];
        foreach ($waits as $wait) {
            $copies[] = [(int)$wait['image'], (int)$wait['node']];
        }
        sort($copies);
        return [
            'stamp' => hash('sha256', (string)json_encode($copies)),
            'level' => 'warning',
            'count' => count(array_unique(array_column($copies, 0))),
            'longest' => $waits[0]
        ];
    }
    /**
     * Whether a storage group has two or more enabled master nodes (#4639).
     *
     * The rule is that of StorageGroupManagement::_twoMastersWarning(). It
     * covers only the groups that the signed-in user may see. When there are
     * only others, it cannot tell: "nothing is wrong" would delete the choice
     * to hide the notice.
     *
     * objectInScope() is what the page of a storage group asks. It also fires
     * OBJECT_SCOPE_CHECK, which a WHERE of scopedObjectWhere() does not.
     *
     * @return array|false|null
     */
    private static function _checkTwoMasters()
    {
        $st = self::$DB->link()->prepare(
            'SELECT `ngID`, `ngName` FROM `nfsGroups`'
            . ' JOIN `nfsGroupMembers` ON `ngmGroupID` = `ngID`'
            . " WHERE `ngmIsMasterNode` = '1' AND `ngmIsEnabled` = '1'"
            . ' GROUP BY `ngID`, `ngName` HAVING COUNT(*) > 1'
            . ' ORDER BY `ngName` ASC, `ngID` ASC'
        );
        $st->execute();
        $groups = $st->fetchAll(\PDO::FETCH_ASSOC);
        if (!$groups) {
            return false;
        }
        $seen = [];
        foreach ($groups as $group) {
            if (Authorization::objectInScope('storagegroup', (int)$group['ngID'])) {
                $seen[] = ['id' => (int)$group['ngID'], 'name' => (string)$group['ngName']];
            }
        }
        if (!$seen) {
            return null;
        }
        $ids = array_column($seen, 'id');
        // Sorted, so that a new name does not change the stamp.
        sort($ids);
        return [
            'stamp' => hash('sha256', (string)json_encode($ids)),
            'level' => 'warning',
            'count' => count($ids),
            'groups' => array_slice($seen, 0, self::GROUPS_NAMED)
        ];
    }
    /**
     * The notice of a fact, in the language of this request.
     *
     * @param string $key  the notice key
     * @param array  $fact stamp, level and the numbers of the check
     *
     * @return array stamp, level, title, names, more, text and link, all plain
     *               text
     */
    private static function _describe(string $key, array $fact): array
    {
        $title = $more = $text = '';
        $names = [];
        $link = null;
        switch ($key) {
            case 'plugin-update':
                $title = sprintf(
                    ngettext(
                        '%d plugin needs a database update',
                        '%d plugins need a database update',
                        $fact['count']
                    ),
                    $fact['count']
                );
                $text = _('Apply the update on the Plugins page.');
                $link = ['url' => '?node=plugin', 'text' => _('Open Plugins')];
                break;
            case 'login-retention':
                $title = self::_coreNames()[$key];
                $text = _('This server records which person signed in to which '
                    . 'machine, and when, and no retention window is set.');
                $link = [
                    'url' => '?node=about&sub=settings&search=FOG_USERTRACKING_RETENTION_DAYS',
                    'text' => _('Choose a window')
                ];
                break;
            case 'stored-key':
                $title = self::_coreNames()[$key];
                $text = _('AD joins, LDAP binds, storage-node logins fail. Restore /etc/fog/pki/secrets/stored.key.');
                break;
            case 'https-certificate':
                $title = 'danger' === $fact['level']
                    ? _('The HTTPS certificate has expired')
                    : sprintf(
                        ngettext(
                            'The HTTPS certificate expires in %d day',
                            'The HTTPS certificate expires in %d days',
                            $fact['days']
                        ),
                        $fact['days']
                    );
                $text = _('Run the FOG installer, or run /opt/fog/pki/renewal-helper --zone web');
                break;
            case 'pool-copy-wait':
                $title = sprintf(
                    ngettext(
                        '%d image has no newest copy in a storage pool',
                        '%d images have no newest copy in a storage pool',
                        $fact['count']
                    ),
                    $fact['count']
                );
                $wait = $fact['longest'];
                $url = '?node=image&sub=edit&id=' . (int)$wait['image'];
                $names[] = ['text' => $wait['imageName'], 'url' => $url];
                $text = sprintf(
                    _('On storage node %1$s: %2$s. Computers can still get the older copy from there.'),
                    $wait['nodeName'],
                    ImageCopyWaitManager::reasonText($wait['reason']) ?? $wait['reason']
                );
                if ('reading' === $wait['reason']) {
                    $text .= ' ' . _('Check that the FOGImageVerify service runs on that storage node.');
                }
                $link = ['url' => $url, 'text' => _('Open the image')];
                break;
            case 'two-masters':
                foreach ($fact['groups'] as $group) {
                    $names[] = [
                        'text' => $group['name'],
                        'url' => '?node=storagegroup&sub=edit&id=' . $group['id']
                    ];
                }
                if (1 === $fact['count']) {
                    $title = self::_coreNames()[$key];
                    $text = _('New captures do not replace older copies in this storage group, so a computer can get an old image. With Require Verified, FOG refuses to deploy a new capture. The storage group needs one master node. Its page says what to check first.');
                    break;
                }
                $title = sprintf(
                    ngettext(
                        '%d storage group has more than one master node',
                        '%d storage groups have more than one master node',
                        $fact['count']
                    ),
                    $fact['count']
                );
                $others = $fact['count'] - count($names);
                if ($others > 0) {
                    $more = sprintf(
                        ngettext(
                            /* translators: this comes after a list of names.
                               %d is how many more storage groups there are.
                               Both forms are the same in English. */
                            'and %d more',
                            'and %d more',
                            $others
                        ),
                        $others
                    );
                }
                $text = _('New captures do not replace older copies in these storage groups, so a computer can get an old image. With Require Verified, FOG refuses to deploy a new capture. Each storage group needs one master node. The page of each one says what to check first.');
                $link = [
                    'url' => '?node=storagegroup&sub=list',
                    'text' => _('Open Storage Groups')
                ];
                break;
        }
        return [
            'stamp' => $fact['stamp'],
            'level' => $fact['level'],
            'title' => $title,
            'names' => $names,
            'more' => $more,
            'text' => $text,
            'link' => $link
        ];
    }
    /**
     * The notices that plugins add with the event NOTICES_DATA.
     *
     * A listener adds a list of notices under the name of its plugin:
     *
     *     $arguments['notices'][$this->node][] = [
     *         'key' => 'expired', 'stamp' => '2026-12', 'level' => 'warning',
     *         'title' => _('...'), 'text' => _('...'),
     *         'link' => ['url' => '?node=...', 'text' => _('...')]
     *     ];
     *
     * The event fires on each request, and nothing here is kept in the
     * session: the listener tests the permission and keeps its own cost low.
     *
     * @return array
     */
    private static function _fromPlugins(): array
    {
        /** @var array $added */
        $added = [];
        try {
            self::$HookManager->processEvent('NOTICES_DATA', ['notices' => &$added]);
        } catch (\Throwable $e) {
            self::logFault('NOTICES_DATA: ' . $e->getMessage());
        }
        $notices = [];
        foreach ((array)$added as $plugin => $list) {
            foreach ((array)$list as $notice) {
                $clean = self::_clean((string)$plugin, $notice);
                if (null === $clean) {
                    self::logFault('NOTICES_DATA: a notice of "' . $plugin . '" has a bad field');
                    continue;
                }
                $notices[] = $clean;
            }
        }
        return $notices;
    }
    /**
     * The notice of a plugin with its prefixed key, or null for a bad field.
     *
     * A link that leaves this server is dropped and logged, and the notice
     * shows without it: the warning still reaches the user. Any other field,
     * such as names or more, is ignored.
     *
     * @param string $plugin the name of the plugin
     * @param mixed  $notice what the listener added
     *
     * @return array|null
     */
    private static function _clean(string $plugin, $notice): ?array
    {
        if (!is_array($notice)
            || !preg_match('/\A[a-z0-9][a-z0-9_-]*\z/', $plugin)
            || !in_array($notice['level'] ?? null, self::LEVELS, true)
        ) {
            return null;
        }
        foreach (['key', 'stamp', 'title', 'text'] as $field) {
            if (!is_string($notice[$field] ?? null) || '' === trim($notice[$field])) {
                return null;
            }
        }
        // JSON replaces a bad byte, so the browser would store another stamp
        // and the notice would never hide.
        if (!preg_match('//u', $notice['stamp'])) {
            return null;
        }
        // Lowercase, because the column of the preference key ignores case.
        $key = 'plugin.' . $plugin . '.' . $notice['key'];
        if (!preg_match('/\A[a-z0-9][a-z0-9._-]*\z/', $notice['key'])
            || strlen(self::PREF_PREFIX . $key) > UserPref::MAX_KEY_BYTES
        ) {
            return null;
        }
        $link = $notice['link'] ?? null;
        if (null !== $link) {
            if (!is_array($link)
                || !is_string($link['url'] ?? null)
                || !is_string($link['text'] ?? null)
                || '' === trim($link['text'])
            ) {
                return null;
            }
            if (self::_onThisServer($link['url'])) {
                $link = ['url' => $link['url'], 'text' => $link['text']];
            } else {
                self::logFault('NOTICES_DATA: the link of "' . $key . '" is not a path on this server');
                $link = null;
            }
        }
        return [
            'key' => $key,
            'stamp' => $notice['stamp'],
            'level' => $notice['level'],
            'title' => $notice['title'],
            'names' => [],
            'more' => '',
            'text' => $notice['text'],
            'link' => $link
        ];
    }
    /**
     * Whether a link is a path on this server.
     *
     * A query, an absolute path or a relative one that starts with a dot. A
     * second slash or a backslash after the first starts a host name in a
     * browser, and a browser drops a tab or a line break inside a URL, so no
     * backslash, white space or control character passes.
     *
     * @param string $url the link
     *
     * @return bool
     */
    private static function _onThisServer(string $url): bool
    {
        return 1 === preg_match('#\A(?:\?|/(?!/)|\.\.?/)[^\x00-\x20\x7f\\\\]*\z#', $url);
    }
    /**
     * The notices with the most serious level first. The order inside a
     * level stays.
     *
     * @param array $notices the notices
     *
     * @return array
     */
    private static function _rank(array $notices): array
    {
        $ranked = [];
        foreach (self::LEVELS as $level) {
            foreach ($notices as $notice) {
                if ($level === $notice['level']) {
                    $ranked[] = $notice;
                }
            }
        }
        return $ranked;
    }
    /**
     * Whether the session still keeps an answer.
     *
     * @param mixed $kept ts and fact
     * @param int   $now  the time now, Unix seconds
     *
     * @return bool
     */
    private static function _keeps($kept, int $now): bool
    {
        return is_array($kept)
            && $kept['ts'] <= $now
            && $now - $kept['ts'] < self::CACHE_TTL;
    }
    /**
     * The hide choices of a user. A read that fails answers none, so every
     * notice shows.
     *
     * @param int $userID the user
     *
     * @return array preference key => value
     */
    private static function _prefs(int $userID): array
    {
        try {
            return (new UserPrefManager())->fetchPrefix($userID, self::PREF_PREFIX);
        } catch (\Throwable $e) {
            self::logFault('Notice preferences: ' . $e->getMessage());
            return [];
        }
    }
    /**
     * Deletes the hide choice for a problem that is solved.
     *
     * Not during an impersonation: that is a view of the user's account, and
     * the user did not see that the problem was solved.
     *
     * @param int    $userID the user
     * @param string $key    the notice key
     * @param array  $prefs  the hide choices of the user
     *
     * @return void
     */
    private static function _forget(int $userID, string $key, array $prefs): void
    {
        if (isset($prefs[self::PREF_PREFIX . $key]) && !Identity::isImpersonating()) {
            (new UserPrefManager())->clear($userID, self::PREF_PREFIX . $key);
        }
    }
    /**
     * Whether a stored choice hides a notice now.
     *
     * Anything but the same stamp with an "until" of null or a future time
     * does not hide it: a value that is not valid JSON, a text, a negative
     * number.
     *
     * @param string $value the stored preference, '' for none
     * @param string $stamp the stamp of the notice
     * @param int    $now   the time now, Unix seconds
     *
     * @return bool
     */
    private static function _hidden(string $value, string $stamp, int $now): bool
    {
        $choice = self::choice($value);
        return null !== $choice
            && $choice['stamp'] === $stamp
            && (null === $choice['until'] || $choice['until'] > $now);
    }
    /**
     * Reads a stored choice to hide a notice.
     *
     * @param string $value the stored preference, '' for none
     *
     * @return array|null stamp and until (Unix seconds, null for permanently);
     *                    null for a value that hides nothing
     */
    public static function choice(string $value): ?array
    {
        $choice = json_decode($value, true);
        if (!is_array($choice)
            || !array_key_exists('until', $choice)
            || (null !== $choice['until'] && !is_int($choice['until']))
        ) {
            return null;
        }
        return ['stamp' => $choice['stamp'] ?? null, 'until' => $choice['until']];
    }
}
