<?php
/**
 * System routes: server status, the OpenAPI document, the settings cache, kernels and init files, logs, bandwidth and plugin install.
 *
 * Split out of Route (ADR 0066). Route keeps the public entry points
 * and the per-request state; this class holds the code.
 *
 * PHP version 7.4+
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Auth\Authorization;
use FOG\Auth\TokenScope;
use FOG\Base\FOGBase;
use FOG\Base\FOGPage;
use FOG\Db\DatabaseManager;
use FOG\Items\Plugin;
use FOG\Items\StorageNode;
use FOG\Util\StoredSecret;
use FOG\Util\UpdateInformation;

/**
 * System routes: server status, the OpenAPI document, the settings cache, kernels and init files, logs, bandwidth and plugin install.
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class RouteSystem extends FOGBase
{
    /**
     * Where bandwidth() looks for interfaces. A test points it at a fixture.
     *
     * @var string
     */
    private static $_sysClassNet = '/sys/class/net';
    /**
     * The newest 100 releases. GitHub answers 30 without per_page, and 100 at
     * most.
     */
    const FOS_NEWEST = 'https://api.github.com/repos/FOGProject/fos/releases?per_page=100';
    /**
     * Presents status to show up or down state.
     *
     * @return array
     */
    public static function status()
    {
        return [
            'version' => FOG_VERSION,
            // Public, so a client can check for its version before it signs
            // in: without a login every unknown path answers 401 (#4020).
            'apiVersions' => ApiVersion::available(),
            // The paging bounds ride along here as well as in the OpenAPI
            // document, because this is the endpoint a client can afford to
            // call. The document is several hundred kilobytes and a client
            // that wants to know how large a page it may ask for should not
            // have to fetch all of it. Same source either way, so the two
            // cannot disagree.
            'paging' => OpenAPI::pagingLimits(),
            'msg' => _('success')
        ];
    }
    /**
     * Serves an OpenAPI description of this server's API.
     *
     * Needs a login. It carries no data, but it names this server's
     * installed plugins, its build and its address, so it is not served to
     * an anonymous caller. Any signed-in caller may read it.
     *
     * Built per request rather than read from a shipped file, because
     * $validClasses and the sensitive-field lists are both mutated at
     * runtime by plugin hooks; a static file would describe the classes FOG
     * ships with rather than the ones this server actually exposes. See
     * OpenAPI for what the generator can and cannot derive.
     *
     * @return array
     */
    public static function openapi()
    {
        return OpenAPI::document();
    }
    /**
     * Serves the OpenAPI 3.0.3 display document under the v1 prefix.
     *
     * @return array
     */
    public static function openapiForUi()
    {
        return OpenAPI::document(true, true);
    }
    /**
     * The Prometheus metrics, for a token made for them (ADR 0067 D2).
     *
     * The dispatcher has checked that the owner holds the permission. Here
     * the request must be signed in by a Bearer token on /api/v1, and the
     * token's own scope list must name the permission: '*', 'system.*' and a
     * token with no scope list do not name it. So no token that was made for
     * something else can read the metrics.
     *
     * @throws RouteProblem 404, 401 or 403.
     *
     * @return array [string $contentType, string $body]
     */
    public static function metrics()
    {
        RouteImages::_requireImageTransfer('metrics');
        if (!in_array(Metrics::SCOPE, TokenScope::boundScopes() ?? [], true)) {
            Authorization::recordInlineDenied(Metrics::SCOPE, 'metrics');
            throw RouteProblem::coded(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                'auth.forbidden',
                _('You do not have permission to perform this action.')
            )->withMissedScope(Metrics::SCOPE);
        }
        $open = Metrics::wantsOpenMetrics(RouteRequest::requestHeader('HTTP_ACCEPT'));
        return [
            $open ? Metrics::TYPE_OPENMETRICS : Metrics::TYPE_TEXT,
            Metrics::render(Metrics::collect(), $open)
        ];
    }
    /**
     * Flushes the per-process settings cache and raises the cross-process
     * flush signal. Auth is enforced by the constructor.
     *
     * @return array
     */
    public static function settingsCacheFlush()
    {
        FOGBase::clearSettingsCache();
        return ['status' => 'flushed'];
    }
    /**
     * Read-only view of the settings cache (counters + cached key names and
     * ages, never values). Auth is enforced by the constructor.
     *
     * @return array
     */
    public static function settingsCacheView()
    {
        return FOGBase::getSettingsCacheStats();
    }
    /**
     * Reloads every global setting into the cache in a single query and
     * raises the cross-process flush signal. Auth is enforced by the
     * constructor.
     *
     * @return array
     */
    public static function settingsCacheRefresh()
    {
        return [
            'status' => 'refreshed',
            'count' => FOGBase::refreshSettingsCache(),
        ];
    }
    /**
     * Installs a plugin: activate, create its tables, then record it.
     *
     * POST /plugin/{id}/install.
     *
     * The same three steps PluginManagementPage::installPost() performs,
     * in the same order, because the order is the contract: state first,
     * then Plugin::installdb() to apply the plugin's schema migrations,
     * and installed=1 LAST so the column only ever claims an install that
     * actually happened.
     *
     * installdb() is called without the install-state filter the web
     * Install button applies. Migration steps are append-only and
     * idempotent by contract (docs/PLUGIN_SCHEMA_MIGRATIONS.md) and
     * Schema::applyUpdates() resumes from the stored count, so calling it
     * on an installed plugin applies only steps it has not seen -- which
     * is what the Upgrade action does. One route therefore installs, and
     * brings a plugin whose code ships newer schema() steps up to date,
     * without a drop and recreate.
     *
     * That contract holds only for a plugin that adopted schema(). One
     * that did not is refused a SECOND install, because installdb() would
     * fall back to its legacy install() and drop its tables; see the
     * guard below.
     *
     * That also makes it the repair for a row whose installed flag was set
     * without the tables ever being created. The web Install action cannot
     * do it: installPost() filters on installed IN ('', 0, '0'), so it
     * skips a plugin that already claims to be installed.
     *
     * @param int $id The plugin id.
     *
     * @return void
     */
    public static function pluginInstall($id)
    {
        try {
            $Plugin = new Plugin((int)$id);
            if (RouteEntityWrite::_refuseHidden('plugin', $id) || !$Plugin->isValid()) {
                // message(), not a bare string: every error this route can
                // answer with is documented as the Error schema. A generated
                // client parses the body, and a bare string labeled
                // application/json is a syntax error instead of the reason.
                throw RouteProblem::message(
                    _('Plugin not found'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            // Same gate the page applies. A blocked plugin is one the
            // server has a reason to refuse -- a conflict with a core
            // feature that replaced it, for instance -- and the API must
            // not be the way around it. The generic edit route carries
            // the other half of this, on `state`; see Route::edit().
            $blockers = Plugin::activationBlockers([$Plugin->get('id')]);
            if (count($blockers)) {
                throw RouteProblem::message(
                    RouteRead::_blockerReasons($blockers),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
            // installdb() is idempotent only for a manager that adopted
            // the schema() contract. Without one it falls back to the
            // legacy install(), whose 1.5 shape opens with uninstall() --
            // a DROP -- and rebuilds; wolbroadcast destroyed its own
            // table on every install that way until fog-plugins#24. The
            // web Install button never met that because it filters on
            // installed IN ('', 0, '0'), and this route deliberately does
            // not filter, so the protection has to be restored here or
            // "install an installed plugin" silently means "empty it".
            //
            // A FIRST install of such a plugin is still allowed: there is
            // nothing to lose, and it is how a legacy plugin has always
            // been installed. A plugin with no manager at all (hooks
            // only) has neither method and re-installs as a no-op, which
            // is correct and must not be refused.
            $manager = $Plugin->getManager();
            if ($Plugin->get('installed')
                && !method_exists($manager, 'schema')
                && method_exists($manager, 'install')
            ) {
                throw RouteProblem::message(
                    sprintf(
                        // translators: %s is the plugin name.
                        _('%s does not declare schema() migrations, so '
                            . 're-installing it would drop and recreate its '
                            . 'tables. Uninstall it first if that is what '
                            . 'you want.'),
                        $Plugin->get('name')
                    ),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
            $Plugin->set('state', 1)->save();
            if (!$Plugin->installdb()) {
                throw RouteProblem::message(
                    sprintf(
                        // translators: %s is the plugin name.
                        _('Failed to install %s'),
                        $Plugin->get('name')
                    ),
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                );
            }
            // Written here, by the server, having done the work. The
            // generic edit route refuses this column for exactly that
            // reason -- see Route::$serverOwnedFields.
            $Plugin->set('installed', 1)->save();
            // The sweep inside installdb() ran while installed was still 0,
            // and it only reads installed plugins, so it skipped this one.
            // Run it again now that the plugin counts as installed (#3156).
            StoredSecret::sweepQuietly(DatabaseManager::getLink());
        } catch (RouteProblem $e) {
            // An answer already: not for the arm below.
            throw $e;
        } catch (\Exception $e) {
            Problem::logInternal($e, 'plugin install');
            throw RouteProblem::message(
                $e->getMessage(),
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }
    /**
     * Returns the current bandwidth.
     *
     * @param string $dev The device to get bandwidth from.
     *
     * @return mixed
     */
    public static function bandwidth($dev)
    {
        // Only a name /sys/class/net lists as an interface. The old pattern
        // check let '.' and '..' through (#2685), and any unknown name read
        // files that do not exist. status/bandwidth.php allow-lists the same
        // way.
        $interfaces = array_diff(
            (array)@scandir(self::$_sysClassNet),
            ['.', '..']
        );
        if (!in_array((string)$dev, $interfaces, true)) {
            return [
                'dev' => _('Unknown'),
                'rx' => 0,
                'tx' => 0
            ];
        }
        $stats = self::$_sysClassNet . "/$dev/statistics";
        $txlast = (int)@file_get_contents("$stats/tx_bytes");
        $rxlast = (int)@file_get_contents("$stats/rx_bytes");
        usleep(200000);
        $txcurr = (int)@file_get_contents("$stats/tx_bytes");
        $rxcurr = (int)@file_get_contents("$stats/rx_bytes");
        $tx = round(ceil(($txcurr - $txlast)) / 1024 * 8 / 200, 2);
        $rx = round(ceil(($rxcurr - $rxlast)) / 1024 * 8 / 200, 2);
        return [
            'dev' => $dev,
            'rx' => $rx,
            'tx' => $tx
        ];
    }
    /**
     * Presents pending mac addresses.
     *
     * @param ReadScope $scope The scope of the read.
     *
     * @return array
     */
    public static function pendingmacs(ReadScope $scope)
    {
        return RouteRead::listem(
            $scope,
            'macaddressassociation',
            ['pending' => [1]]
        );
    }
    /**
     * Presents the kernel or initrd listing from github
     * @param array  $data   The releases from GitHub
     * @param string $type   Kernel or initrd
     * @param bool   $pinned Require a download URL bound to its FOS release tag
     *
     * @return array The parsed data to present in the frontend
     */
    public static function kernelOrInitJson($data, $type, $pinned = false)
    {
        if ($type != 'kernel' && $type != 'initrd') {
            return [];
        }
        $jsonData = [];
        foreach (self::_fosAssets($data, $type, $pinned) as list($release, $asset, $k_i_ver, $arch_short)) {
            $rel_ver = $release->tag_name;
            $arch = [
                'arm64' => _('ARM 64 Bit'),
                '64' => _('Intel 64 Bit'),
                '32' => _('Intel 32 Bit'),
            ][$arch_short];
            $download_url = base64_encode($asset->browser_download_url);
            // Lowercased before matching. The feed carries a release
            // named "EXPERIMENTAL test kernels for issue #108 (do not
            // use in production)", and a case-sensitive 'Exp' test
            // drops it into default -- so the one build that says in
            // its own title not to use it is the one whose Type column
            // comes out blank.
            switch (strtolower(substr($release->name, 0, 3))) {
                case 'fog':
                    $_fogParts = explode(' ', $release->name);
                    $k_hint = ' (FOG ' . ($_fogParts[1] ?? '?') . ')';
                    break;
                case 'lat':
                    $k_hint = ' (devel)';
                    break;
                case 'exp':
                    $k_hint = ' (experimental)';
                    break;
                default:
                    $k_hint = '';
                    break;

            }
            $id = ucfirst($type)
                . '_'
                . str_replace(
                    '.',
                    '_',
                    $k_i_ver
                )
                . '_'
                . $arch_short;
            // `date` is display text ("December 3, 2026") and sorts
            // alphabetically. `created` is the same instant as a Unix
            // timestamp, so the grid can sort by it chronologically.
            $created = (int)strtotime((string)($asset->created_at ?? ''));
            $date = date('F j, Y', $created);
            $version = $k_i_ver;
            // $k_hint carries a leading space and parentheses from its
            // old use as an inline label appended to a title; in a
            // column of its own that is just noise.
            $k_i_type = trim($k_hint, ' ()');
            if ($k_i_type === '') {
                // The default arm of the switch above means "prefix not
                // recognized", which is an unknown, not a promise of
                // stability -- so show the release's own name rather
                // than an empty cell. It filters and sorts usefully too.
                $k_i_type = $release->name;
            }
            // Escaped because this is text straight out of the GitHub
            // feed and DataTables renders cell data as HTML.
            $k_i_type = \Initiator::e($k_i_type);
            if ($k_hint === ' (experimental)') {
                // The badge replaces the plain text rather than sitting
                // next to it -- appending one leaves the cell reading
                // "experimental experimental". Plain type text is easy
                // to skim past on a page whose whole purpose is picking
                // the build every client will boot from.
                $k_i_type = '<span class="badge text-bg-warning">'
                    . $k_i_type
                    . '</span>';
            }
            $download = "../management/index.php?node=kernels&sub=$type"
                . '&file=' . ($pinned ? rawurlencode($download_url) : $download_url)
                . "&arch=$arch_short";
            $jsonData[] = [
                'id' => $id,
                'date' => $date,
                'created' => $created,
                'version' => $version,
                'type' => $k_i_type,
                'arch' => $arch,
                'download' => $download,
                'tag_name' => $rel_ver
            ];
        }

        return $jsonData;
    }
    /**
     * The kernel or initrd files of the releases, for v1 and v2.
     *
     * @param mixed  $data   The releases from GitHub.
     * @param string $type   `kernel` or `initrd`.
     * @param bool   $pinned Require a download URL bound to its FOS release tag.
     *
     * @return \Generator Each is [release, asset, version, FOS_FILES arch].
     */
    private static function _fosAssets($data, $type, $pinned)
    {
        $architectures = FOGPage::FOS_FILES[$type === 'kernel' ? FOGPage::BOOT_ROLE_KERNEL : FOGPage::BOOT_ROLE_INIT];
        foreach ((array)$data as $release) {
            if (!is_object($release)
                || !is_string($release->body ?? null)
                || !is_string($release->tag_name ?? null)
                || !is_string($release->name ?? null)
                || !is_array($release->assets ?? null)
            ) {
                continue;
            }
            $patt = $type === 'kernel' ? '/Linux kernel (.*)?/' : '/Buildroot (.*)?/';
            $found_match = preg_match(
                $patt,
                $release->body,
                $release_version,
                PREG_OFFSET_CAPTURE
            );
            if (!$found_match || !isset($release_version[1][0])) {
                continue;
            }
            $rel_ver = $release->tag_name;
            foreach ($release->assets as $asset) {
                if (!is_object($asset) || !is_string($asset->name ?? null)
                    || !is_string($asset->browser_download_url ?? null)
                ) {
                    continue;
                }
                $arch_short = $architectures[$asset->name] ?? null;
                if ($arch_short === null) {
                    continue;
                }
                if ($pinned && (!preg_match('/\A[0-9A-Za-z._-]{1,64}\z/', $rel_ver)
                    || $asset->browser_download_url !== 'https://github.com/FOGProject/fos/releases/download/'
                        . $rel_ver . '/' . $asset->name)
                ) {
                    continue;
                }
                yield [$release, $asset, $release_version[1][0], $arch_short];
            }
        }
    }
    /**
     * The kernels or initrds of the newest 100 FOS releases, as /api/v2
     * answers them: every one with a pinned download URL, an id, a size and a
     * date. `createdTime` is a Unix time (V2LiveList).
     *
     * The answer of GitHub is kept for 15 minutes, so paging does not use up
     * the requests it allows an hour. A failed one is never kept.
     *
     * @param string $type `kernel` or `initrd`.
     *
     * @throws RouteProblem 503 when GitHub does not give the releases.
     *
     * @return array
     */
    public static function fosFiles($type)
    {
        $listed = static function ($result) {
            return is_array($result)
                && ($result['status'] ?? null) === 200
                && is_string($result['body'] ?? null)
                && is_array(json_decode($result['body']));
        };
        $fetched = self::_fetchReleases(self::FOS_NEWEST, $listed);
        if (!$listed($fetched)) {
            throw RouteProblem::coded(
                HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE,
                'upstream.unavailable',
                _('GitHub did not give the list of the FOS releases.')
            );
        }
        $rows = [];
        foreach (self::_fosAssets(json_decode($fetched['body']), $type, true) as list($release, $asset, $version, $arch)) {
            $created = is_string($asset->created_at ?? null) ? strtotime($asset->created_at) : false;
            if (!is_int($asset->id ?? null) || !is_int($asset->size ?? null) || false === $created) {
                continue;
            }
            $rows[] = [
                'id' => $asset->id,
                'name' => $asset->name,
                'version' => trim($version),
                'architecture' => V2LiveList::ARCHITECTURES[$arch],
                'type' => V2LiveList::TYPES[strtolower(substr($release->name, 0, 3))] ?? 'other',
                'releaseName' => $release->name,
                'tagName' => $release->tag_name,
                'createdTime' => $created,
                'size' => $asset->size,
                'downloadUrl' => $asset->browser_download_url,
            ];
        }

        return $rows;
    }
    /**
     * The answer of GitHub for one URL of the FOS releases, kept while usable.
     *
     * @param string   $url  The URL.
     * @param callable $good Whether an answer is worth keeping.
     *
     * @return mixed ['status' => int, 'body' => string]
     */
    private static function _fetchReleases($url, callable $good)
    {
        // The unauthenticated GitHub API allows 60 requests an hour per
        // address. Keep a good body for a short time, never a failed one.
        return UpdateInformation::cached(
            'fos-releases|' . $url,
            static function () use ($url) {
                $status = 0;
                $response = self::$FOGURLRequests->process(
                    $url,
                    'GET',
                    null,
                    false,
                    false,
                    function ($output, $info) use (&$status) {
                        $status = (int)$info;
                    },
                    false,
                    10
                );
                return ['status' => $status, 'body' => (string)($response[0] ?? '')];
            },
            $good
        );
    }
    /**
     * Presents the kernel listing from the FOS releases.
     *
     * @param mixed $channel Optional web catalog selection
     *
     * @return array
     */
    public static function availablekernels($channel = null)
    {
        return self::_availableFosFiles('kernel', $channel);
    }
    /**
     * Presents the initrd listing from the FOS releases.
     *
     * @param mixed $channel Optional web catalog selection
     *
     * @return array
     */
    public static function availableinitrds($channel = null)
    {
        return self::_availableFosFiles('initrd', $channel);
    }
    /**
     * Load both sides of the web catalog from the same upstream response.
     *
     * REST routes keep their historical list shape. The existing management
     * subs opt into a channel and receive its status and both file roles.
     *
     * @param string $role    Kernel or initrd
     * @param mixed  $channel Web catalog selection, or null for the REST list
     *
     * @return array
     */
    private static function _availableFosFiles($role, $channel)
    {
        $url = 'https://api.github.com/repos/FOGProject/fos/releases';
        if ($channel === null) {
            $response = self::$FOGURLRequests->process(self::FOS_NEWEST);
            return ['data' => self::kernelOrInitJson(json_decode((string)($response[0] ?? '')), $role)];
        }
        return self::_fosCatalog($url, $role, $channel);
    }
    /**
     * Resolve the web response before publishing it to the router.
     *
     * @param string $url     FOS GitHub releases endpoint
     * @param string $role    Kernel or initrd
     * @param mixed  $channel Web catalog selection
     *
     * @return array
     */
    private static function _fosCatalog($url, $role, $channel)
    {
        // The HTTP client's settings reads also use Route::getData().
        $catalog = ['data' => [], 'companions' => [], 'tag' => '', 'status' => 'unavailable'];
        if (!in_array($channel, ['release', 'latest', 'all'], true)) {
            return $catalog;
        }
        $tag = '';
        if ($channel === 'release') {
            $tag = UpdateInformation::fosReleaseTag(FOG_VERSION);
            if ($tag === '') {
                return $catalog;
            }
            $url .= '/tags/' . rawurlencode($tag);
        } elseif ($channel === 'latest') {
            $url .= '/latest';
        } else {
            $url = self::FOS_NEWEST;
        }
        $fetched = self::_fetchReleases($url, static function ($result) {
            return is_array($result)
                && ($result['status'] ?? null) === 200
                && is_string($result['body'] ?? null)
                && json_decode($result['body']) !== null;
        });
        $status = (int)($fetched['status'] ?? 0);
        if ($status === 404 && $channel !== 'all') {
            $catalog['status'] = 'missing';
            return $catalog;
        }
        $releases = json_decode((string)($fetched['body'] ?? ''));
        if ($status !== 200) {
            return $catalog;
        }
        if ($channel !== 'all') {
            $releasedTag = $releases->tag_name ?? '';
            if (!is_string($releasedTag)
                || !preg_match('/\A[0-9A-Za-z._-]{1,64}\z/', $releasedTag)
                || ($tag !== '' && $releasedTag !== $tag)
                || !is_array($releases->assets ?? null)
            ) {
                return $catalog;
            }
            $catalog['tag'] = $releasedTag;
            $releases = [$releases];
        } elseif (!is_array($releases)) {
            return $catalog;
        }
        $catalog['data'] = self::kernelOrInitJson($releases, $role, true);
        $catalog['companions'] = self::kernelOrInitJson($releases, $role === 'kernel' ? 'initrd' : 'kernel', true);
        $catalog['status'] = $catalog['data'] ? 'ready' : 'empty';
        return $catalog;
    }
    /**
     * Return node's log files.
     *
     * @return mixed The log files.
     */
    public static function logfiles($id)
    {
        $node = new StorageNode($id);
        // A missing node read as 200 with an empty body. GH-1952.
        if (RouteEntityWrite::_refuseHidden('storagenode', $id) || !$node->isValid()) {
            throw RouteProblem::message(
                _('Not found'),
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
        return $node->get('logfiles');
    }
    /**
     * Return node's image files.
     *
     * @return mixed The image files.
     */
    public static function imagefiles($id)
    {
        return (new StorageNode($id))->get('images');
    }
    /**
     * Return node's snapin files.
     *
     * @return mixed The snapin files.
     */
    public static function snapinfiles($id)
    {
        return (new StorageNode($id))->get('snapinfiles');
    }
    /**
     * Returns this server's own identity facts.
     *
     * Reads .fogsettings.pub, NOT .fogsettings. The latter holds the
     * $SVC_password and $DB_password cleartext credentials and is now 0600
     * root:root; this route reading it directly was the reason it had to be
     * world-readable, which meant every local account on the server could
     * read the database password and the fleet-wide replication FTP one.
     * The installer publishes just these five keys separately so the route
     * keeps working with the secrets shut away.
     *
     * Per server, deliberately, rather than from globalSettings: a storage
     * node serves this route too and its database is the MASTER's, so a
     * table-backed answer would have every node reporting the master's
     * hostname, IP and install type.
     *
     * @return array
     */
    public static function whoami()
    {
        $base = FOG_BASE_DIR . DS;
        $data = false;
        // .fogsettings is still tried, second, for the window where the web
        // tree has been updated but the installer has not been re-run --
        // copybacktrunk.sh and any other web-only deploy produce exactly
        // that. It is unreadable once the installer has run, so this costs
        // nothing on a fully updated server and stops the route going blank
        // on a partially updated one.
        //
        // GH-1120 narrows that safety net once: a server whose web tree is new
        // but whose installer has not re-run still has PRE-rename keys in
        // .fogsettings, which these names no longer match, so the route answers
        // with empty strings until the installer runs. Deliberate -- reading
        // both spellings would mean carrying the retired names in code that
        // exists only to cover a deploy ordering the installer fixes anyway.
        foreach (['.fogsettings.pub', '.fogsettings'] as $file) {
            if (!is_readable($base . $file)) {
                continue;
            }
            $parsed = @parse_ini_file($base . $file);
            if (is_array($parsed)) {
                $data = $parsed;
                break;
            }
        }
        // Answer with empty strings rather than dying when neither file can
        // be read. The old code extract()ed the parse result unchecked, so a
        // missing or unparsable file raised undefined-variable warnings and,
        // on a false return, a TypeError -- a 500 on a route whose whole job
        // is to let a client find out what it is talking to.
        $facts = [];
        foreach (Route::WHOAMI_KEYS as $key) {
            $facts[$key] = is_array($data) && isset($data[$key])
                ? $data[$key]
                : '';
        }

        return $facts;
    }
}
