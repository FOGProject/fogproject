<?php
/**
 * Host management page
 *
 * PHP version 7.4+
 *
 * The host represented to the GUI
 *
 * @category HostManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Router\RouteProblem;
use FOG\TaskHandling\TaskConflicts;
use FOG\Agent\DirectoryPlacementIntent;
use FOG\Agent\DirectoryRejoin;
use FOG\Agent\CertificateSet;
use FOG\Agent\Enrollment;
use FOG\Agent\MachineIdentity;
use FOG\Agent\Seat;
use FOG\Agent\SoftwareSet;
use FOG\Assign\InstalledSoftwareRemoval;
use FOG\Assign\Resolver;
use FOG\Assign\SoftwareGrid;
use FOG\Audit\Audit;
use FOG\Audit\PerformanceStats;
use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGManagerController;
use FOG\Base\FOGPage;
use FOG\Boot\SecureBootState;
use FOG\Db\PDODB;
use FOG\Exception\DuplicateKey;
use FOG\Exception\MulticastSpeedSplitSuggested;
use FOG\Exception\MulticastSplitRequired;
use FOG\Exception\ServerFault;
use FOG\Items\AgentEnrollment;
use FOG\Items\Architecture;
use FOG\Items\Bundle;
use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Items\HostAutoLogout;
use FOG\Items\HostDiskHealth;
use FOG\Items\HostFirmware;
use FOG\Items\HostImagingRate;
use FOG\Items\HostNetworkNeighbor;
use FOG\Items\HostPerfTest;
use FOG\Items\Image;
use FOG\Items\Inventory;
use FOG\Items\MACAddress;
use FOG\Items\MulticastSession;
use FOG\Items\PowerManagement;
use FOG\Items\ScheduledTask;
use FOG\Items\Setting;
use FOG\Items\Site;
use FOG\Items\Software;
use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\Managers\ArchitectureManager;
use FOG\Managers\HostAutoLogoutManager;
use FOG\Managers\HostDiskHealthManager;
use FOG\Managers\HostManager;
use FOG\Managers\HostNetworkNeighborManager;
use FOG\Managers\ImageArchiveManager;
use FOG\Managers\ImageManager;
use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\MACAddressAssociationManager;
use FOG\Managers\NetworkScopeManager;
use FOG\Managers\PowerManagementManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Problem;
use FOG\Router\Route;
use FOG\Router\RouteAgent;
use FOG\Router\RouteQuery;
use FOG\Util\FOGCron;
use FOG\Util\HardwareCatalogJson;
use FOG\Util\FirmwareApproval;
use FOG\Util\HardwareModelAssignment;
use FOG\Util\HardwareModelMatcher;
use FOG\Util\MassEdit;
use FOG\Util\PeerExportOrigin;
use FOG\Util\SharedHostValues;
use FOG\Util\WimEdition;
use FOG\Util\WimReadiness;
use FOG\Webhook\EntityEvents;

/**
 * Host management page
 *
 * The host represented to the GUI
 *
 * @category HostManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HostManagement extends FOGPage
{
    /**
     * The node that uses this class.
     *
     * @var string
     */
    public $node = 'host';
    /**
     * The words `hostSbEnrollVia` may hold.
     *
     * The same five words fog.enrollsb and the host form document. A free-text
     * provenance column is a column that ends up holding 'usb', 'USB stick'
     * and 'Dave did it', none of which anything can read back.
     *
     * 'trusted' is its own value rather than a synonym for 'db' because it
     * records something FOG did NOT do: the machine already trusted this
     * certificate when the task ran, and nothing here observed how it got
     * there -- db, a MOK confirmed months ago, or an image that shipped with
     * it. Folding it into 'db' would assert a mechanism nobody watched happen,
     * which is the same mistake as recording a staged MOK as an enrollment,
     * just quieter.
     *
     * One list for the host form's save, the mass edit's save and the mass
     * edit's picker, so the picker cannot offer a word the save refuses.
     * tests/secureboot-enrolvia-vocabulary.test.php reads it to check that
     * every word the server itself writes is here.
     *
     * @var string[]
     */
    const SB_ENROLL_VIA = [
        'db',
        'trusted',
        'mok',
        'mok-pending',
        'registration',
        'manual',
    ];
    /**
     * Initializes the host page
     *
     * @param string $name the name to construct with
     *
     * @return void
     */
    public function __construct($name = '')
    {
        $this->name = _('Host Management');
        parent::__construct($this->name);
        if ($this->obj instanceof Host && $this->obj->isMaintenanceOnly()) {
            $this->obj = new Host();
        }
        if (!($this->obj instanceof Host && $this->obj->isValid())) {
            $this->exitNorm = filter_input(INPUT_POST, 'bootTypeExit');
            $this->exitEfi = filter_input(INPUT_POST, 'efiBootTypeExit');
        } else {
            // If the host doesn't have a token
            // or the tasking has completed and the token
            // was already checked out but not used and cleared
            // clear it.
            if (
                !$this->obj->get('token')
                || (
                    $this->obj->get('tokenlock')
                    && !$this->obj->get('task')->isValid()
                )
            ) {
                (new HostManager())->update(
                    ['id' => $this->obj->get('id')],
                    '',
                    [
                        'token' => self::createSecToken(),
                        'tokenlock' => false,
                        'tokenlocktime' => 0
                    ]
                );
            }
            $this->exitNorm = (
                filter_input(INPUT_POST, 'bootTypeExit') ?:
                ($this->obj->get('biosexit') ?: '')
            );
            $this->exitEfi = (
                filter_input(INPUT_POST, 'efiBootTypeExit') ?:
                ($this->obj->get('efiexit') ?: '')
            );
        }
        $this->exitNorm = Setting::buildExitSelector(
            'bootTypeExit',
            $this->exitNorm,
            true,
            'bootTypeExit',
            self::fogField('biosexit')
        );
        $this->exitEfi = Setting::buildExitSelector(
            'efiBootTypeExit',
            $this->exitEfi,
            true,
            'efiBootTypeExit',
            self::fogField('efiexit')
        );
        // Every header carries the DataTables `data` key of the column
        // behind it. fog.host.list.js builds its column list from these
        // rather than hardcoding one, because Ping Status below is
        // conditional on FOG_HOST_LOOKUP: with that setting off the table
        // had one fewer <th> than the JS had columns, and DataTables raises
        // "Incorrect column count" and never draws the grid. Deriving the
        // list from the header row means a conditional column takes its
        // entry with it and the two cannot fall out of step.
        $this->headerData = [
            _('Host'),
            _('Primary MAC'),
            // Beside the two columns that say WHICH machine this is, because
            // that is what a group is now: a label on the host, not a place
            // its settings were copied from (ADR 0038). Rendered as chips by
            // fog.host.list.js and filterable from either search box -- see
            // the groups column in Route::_gridColumns().
            _('Groups')
        ];
        $this->attributes = [
            ['data-col' => 'mainlink'],
            ['data-col' => 'primac'],
            ['data-col' => 'groups']
        ];
        if (self::$fogpingactive) {
            $this->headerData[] = _('Ping Status');
            $this->attributes[] = ['data-col' => 'pingstatus'];
        }
        array_push(
            $this->headerData,
            // The two halves of "when was this host last seen" (schema step
            // 353). Neither is gated on FOG_HOST_LOOKUP above: that setting
            // governs the live ping status cell, while these are the record
            // of when the host was last actually reached -- and a check-in
            // is the FOG client talking to us, which has nothing to do with
            // host lookup at all.
            //
            // Two check-in columns, because the two clients write two
            // columns: hostLastCheckin by the legacy FOG Client,
            // hostAgentCheckin by fog-agent's poll. With only the legacy one
            // listed, every agent host read blank here, and a host that ran
            // the legacy client before its agent showed that client's last
            // date -- which looked like the only host checking in. Both are
            // named for the client, as the host edit form already does.
            _('Last Ping'),
            _('Last Client Check-In'),
            _('Last Agent Check-In'),
            _('Imaged'),
            _('Assigned Image'),
            // Next to the assigned image on purpose: those two cells together
            // are the thing worth checking. The full comparison, including
            // the image's own architecture, is the Architectures page under
            // Image Management. See schema step 369.
            _('Architecture'),
            // The network scope the host is pinned to (#2959). Blank for a
            // host whose site comes from its address.
            _('Site scope'),
            // The observed half of the Secure Boot ledger (schema step 376),
            // and the record of an enrollment having been performed (377).
            // Beside Architecture because they answer the same shape of
            // question -- what is this machine, and can the thing I am about
            // to schedule actually run on it.
            //
            // Both default to hidden in the column picker's sense of the
            // word only in that most fleets will not look at them daily;
            // they are emitted always, because the one time they matter is
            // when someone is picking enrollment targets and needs to sort or
            // filter by them. Both are searchable on the STORED word
            // ('disabled', 'setup') rather than the rendered label -- that is
            // what the free-text box and the Column search header box match,
            // and what the Filter panel offers as conditions.
            _('Secure Boot'),
            _('SB Enrolled'),
            // fog-agent self-update (schema step 434). agentVersion is what
            // the fleet is actually running; agentDesiredVersion is what the
            // server has told it to become, and is empty on a host that just
            // follows the global setting. Together because the only question
            // worth asking is whether the two agree.
            _('Agent Version'),
            _('Desired Agent Version'),
            // Whether the two above are converging (schema 435). The stored
            // word IS the displayed word -- 'ok', 'pending', 'refused',
            // 'cannot' -- for the reason the Secure Boot comment above
            // gives: the free-text box, the column search header and the
            // Filter panel all match what is stored, so a rendered label
            // would be a second vocabulary nobody could search on. Blank
            // means no version has been asked of this host at all, which is
            // the shipped default and is not the same as healthy.
            _('Agent Update State'),
            // The host's update ring for Latest mode (schema 438). Blank is
            // the last ring, which is the stored value, so a filter on blank
            // finds the hosts nobody has placed.
            _('Agent Update Ring'),
            _('Description')
        );
        array_push(
            $this->attributes,
            ['data-col' => 'lastping'],
            ['data-col' => 'lastcheckin'],
            ['data-col' => 'agentCheckin'],
            ['data-col' => 'deployed'],
            ['data-col' => 'imageLink'],
            ['data-col' => 'arch'],
            ['data-col' => 'sitescope'],
            ['data-col' => 'sbstate'],
            ['data-col' => 'sbenrolled'],
            ['data-col' => 'agentVersion'],
            ['data-col' => 'agentDesiredVersion'],
            ['data-col' => 'agentUpdateState'],
            ['data-col' => 'agentUpdateRing'],
            ['data-col' => 'description']
        );
        $this->appendHostAssetHeaders();
    }
    /**
     * How many offline hosts the Overview lists by name.
     *
     * @var int
     */
    const OVERVIEW_OFFLINE_ROWS = 25;
    /**
     * The fleet Overview (#2375): tiles, the offline list, agent versions.
     *
     * The markup ships with placeholders. fog.host.overview.js fills them
     * from getOverview() and refreshes them while the page is open. The
     * page needs host.view, the permission of List All Hosts:
     * Authorization::_subToAction() maps the GET of 'overview' and every
     * 'get*' sub to view, so neither is in SUB_OVERRIDES.
     *
     * @return void
     */
    public function overview()
    {
        if (false === self::$showhtml) {
            return;
        }
        $this->title = _('Hosts Overview');
        /** @var \FOG\Items\User|null $user */
        $user = self::$FOGUser;
        if ($user && Host::maintenanceReservations($user, 1)) {
            echo '<p><a href="?node=host&amp;sub=firmwareMaintenance">'
                . \Initiator::e(_('Temporary Firmware Maintenance')) . '</a></p>';
        }
        // Text for the script, so it is translated here and not in JS.
        $i18n = [
            'never' => _('Never'),
            'noOffline' => _('No host is offline.'),
            'onTarget' => _('%1$d of %2$d agents on %3$s'),
            'noAgents' => _('No agent has reported a version yet.'),
            'unknown' => _('unknown')
        ];
        echo '<div id="host-overview" data-i18n="'
            . \Initiator::e((string)json_encode($i18n))
            . '">';
        // A dash until the script fills them. Cards, as the group Overview.
        // key => [label, link]. The key names the tile's element,
        // host-overview-tile-<key>, which fog.host.overview.js fills.
        $tiles = [
            'hosts' => [_('Hosts'), '?node=host&sub=list'],
            'online' => [_('Online'), ''],
            'offline' => [_('Offline'), ''],
            // Hosts whose current disk health is failing or hot (#2354).
            // The Disk Health report needs host.view, as this page does.
            'disk' => [
                _('Disk issues'),
                '?node=report&sub=file&f='
                . urlencode(base64_encode('disk health'))
            ],
            'pending' => [_('Pending Approval'), '?node=host&sub=pending'],
            'tasks' => [_('Active Tasks'), '?node=task&sub=active'],
            'agents' => [_('Agents Enrolled'), '']
        ];
        $render = [];
        $links = '';
        foreach ($tiles as $key => list($label, $link)) {
            $render[] = [
                'id' => 'host-overview-tile-' . $key,
                'value' => '—',
                'label' => $label
            ];
            if ('' !== $link) {
                $links .= ' data-' . $key . '="' . \Initiator::e($link) . '"';
            }
        }
        echo self::renderStatTiles($render, 2);
        // The links the script puts on a tile's number. Kept here so every
        // URL is written once, by the server.
        echo '<div id="host-overview-links" class="d-none"' . $links . '></div>';
        echo '<p id="host-overview-ping-off" class="form-text d-none">';
        echo _(
            'Host lookup is off (FOG_HOST_LOOKUP), so online state is unknown.'
        );
        echo '</p>';
        // A card's Refresh: the same icon and label as a grid's toolbar
        // Refresh. The cards are filled by script, not by an ajax grid, so
        // fog.host.overview.js wires the click.
        $refreshButton = function ($id) {
            return '<div class="card-tools float-end">'
                . self::makeButton(
                    $id,
                    '<i class="fas fa-arrows-rotate"></i> ' . _('Refresh'),
                    'btn btn-secondary btn-sm',
                    'type="button"'
                )
                . '</div>';
        };
        echo '<div class="row row-gap-3">';
        // Offline hosts.
        echo '<div class="col-md-6">';
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . _('Offline Hosts') . '</h4>';
        echo $refreshButton('host-overview-offline-refresh');
        echo '</div>';
        echo '<div class="card-body">';
        echo '<table class="table table-sm mb-2" id="host-overview-offline">';
        echo '<thead><tr>';
        echo '<th>' . _('Host') . '</th>';
        echo '<th>' . _('IP') . '</th>';
        echo '<th>' . _('Last Seen') . '</th>';
        self::renderOverviewAssetHeaders();
        echo '</tr></thead><tbody></tbody></table>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
        // Agent versions, moved here from the Dashboard.
        echo '<div class="col-md-6">';
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . _('Agent Versions') . '</h4>';
        echo $refreshButton('host-overview-agents-refresh');
        echo '</div>';
        echo '<div class="card-body">';
        echo '<p class="mb-2" id="host-overview-agent-headline"></p>';
        // One row per enrolled host (#2385): the name opens the host, the
        // version opens the host list filtered to it. Filled from
        // getOverviewAgentHosts when the page opens and on the card's
        // Refresh, not on the poll: it is the whole fleet.
        echo '<table class="table table-sm w-100" id="host-overview-agent-hosts">';
        echo '<thead><tr>';
        echo '<th>' . _('Host') . '</th>';
        echo '<th>' . _('Version') . '</th>';
        echo '<th>' . _('Update State') . '</th>';
        self::renderOverviewAssetHeaders();
        echo '</tr></thead><tbody></tbody></table>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
        // The list the Online, Offline and Agents Enrolled counts open.
        echo self::overviewListModal(['host']);
    }
    /**
     * The temporary firmware maintenance hosts, with their read-only report
     * and a button that releases the selected ones (#3146). For administrators
     * only.
     *
     * @return void
     */
    public function firmwareMaintenance()
    {
        $this->title = _('Temporary Firmware Maintenance');
        if (!Authorization::can('*')) {
            http_response_code(403);
            return;
        }
        $rows = Host::maintenanceReservations(self::$FOGUser);
        // fog.host.firmwareMaintenance.js replaces what is in this element
        // after a release.
        echo '<div id="maintenanceHosts">';
        if (!$rows) {
            echo '<p>' . \Initiator::e(_('There are no temporary firmware maintenance hosts.')) . '</p></div>';
            return;
        }
        echo '<p>' . \Initiator::e(
            _('FOG removes a temporary host, its report and its MAC reservation no later than 24 hours after its task ends.')
        ) . '</p>';
        $ids = array_map('intval', array_column($rows, 'hostID'));
        $firmware = [];
        foreach (['hostfirmware' => _('Installed'), 'firmwareoffer' => _('Available')] as $class => $label) {
            foreach (Route::getList($class, ['hostID' => $ids]) as $item) {
                $firmware[(int)$item->hostID][] = sprintf('%s · %s %s', $label, $item->name, $item->version);
            }
        }
        $statusLabels = [
            'firmware.maintenance.inventory-reported' => _('Inventory reported'),
            'firmware.maintenance.metadata-verified' => _('Signed metadata verified'),
            'firmware.maintenance.metadata-unavailable' => _('Firmware metadata unavailable'),
        ];
        $list = '';
        foreach ($rows as $row) {
            $report = $firmware[(int)$row['hostID']] ?? [];
            array_unshift($report, $statusLabels[$row['reportStatus'] ?? ''] ?? _('Waiting for a firmware report'));
            $list .= '<tr' . self::dataAttributes(['id' => (int)$row['hostID'], 'mac' => (string)$row['hmMAC']]) . '>'
                . sprintf('<td data-order="%1$d">%1$d</td><td>', $row['hostID'])
                . \Initiator::e((string)$row['hmMAC'])
                . '</td><td data-order="' . (int)($row['hostMaintenanceSiteID'] ?? -1) . '">'
                . \Initiator::e((string)($row['hostMaintenanceSiteID'] ?? ''))
                . '</td><td>' . implode('<br>', array_map([\Initiator::class, 'e'], $report))
                . '</td></tr>';
        }
        echo self::listTable(
            'maintenanceHostsTable',
            [_('Host ID'), _('Boot MAC'), _('Site ID'), _('Firmware Report')],
            $list,
            true
        );
        echo self::actionBox(self::makeActionGroup([[
            'id' => 'maintenanceRelease',
            'text' => \Initiator::e(_('Release Reservation')),
            'props' => 'disabled="disabled"'
        ]], 'left', 'danger'));
        echo '</div>';
        echo self::makeModal(
            'maintenanceReleaseModal',
            _('Release Reservation'),
            '<p>' . \Initiator::e(_('FOG removes these temporary hosts, their reports and their MAC reservations.'))
            . '</p><ul class="mb-0" id="maintenanceReleaseMacs"></ul>',
            self::makeButton(
                'closeMaintenanceReleaseModal',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'confirmMaintenanceRelease',
                _('Release Reservation'),
                'btn btn-outline-secondary float-end',
                'type="button"' . self::runTexts(_('Release Reservation'), _('%d released'))
            ),
            '',
            'danger',
            'modal-dialog-scrollable'
        );
    }
    /**
     * Releases one temporary host. The dialog of firmwareMaintenance() posts
     * once for each host. A missing CSRF token, a live task and a host in
     * another site are refused. The answer is JSON, for the page's script.
     *
     * @return void
     */
    public function firmwareMaintenancePost()
    {
        self::requirePostMethod();
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $id = (int)filter_input(INPUT_POST, 'maintenanceHostID', FILTER_VALIDATE_INT);
            if (!Host::releaseMaintenance(self::$FOGUser, $id)) {
                throw new \RuntimeException(
                    _('Firmware maintenance reservation not found.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
        } catch (\RuntimeException $error) {
            // 403, 404 and 409 keep their code, any other fault is a 500.
            self::sendFail($error, _('Release Reservation Fail'));
        }
        self::jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            (string)json_encode([
                'msg' => _('The reservation is released.'),
                'title' => _('Release Reservation Success'),
            ])
        );
    }
    /**
     * The hosts behind the Online or Offline tile, as JSON.
     *
     * The get prefix maps to host.view in Authorization, the permission of
     * this page. A state that is not online or offline is a 400.
     *
     * @return void
     */
    public function getOverviewPingHosts()
    {
        header('Content-type: application/json');
        $state = (string)self::requestParam('state', '');
        if (!in_array($state, ['online', 'offline'], true)) {
            // jsonSend() exits.
            $this->jsonSend(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(['error' => _('Invalid request.')])
            );
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'data' => self::overviewPingHosts(
                        $state,
                        RouteQuery::_requestScopeWhere('host', '`hosts`.`hostID`')
                    )
                ]
            )
        );
    }
    /**
     * The hosts the Online or Offline tile counts: the non-pending hosts
     * whose ping code GroupManagement::overviewPingState() classifies as
     * $state, the rule overviewCounts() counts them by.
     *
     * Every host, no LIMIT: the popup lists what the tile counts.
     *
     * @param string      $state 'online' or 'offline'.
     * @param string|null $where The host scope fragment, or null for none.
     *
     * @return array[] id, name, by name
     */
    public static function overviewPingHosts($state, $where)
    {
        $rows = self::$DB->query(
            'SELECT `hostID` AS `id`, `hostName` AS `name`, '
            . '`hostPingCode` AS `code` FROM `hosts` '
            . 'WHERE `hostPending` = 0'
            . (null === $where ? '' : ' AND (' . $where . ')')
            . ' ORDER BY `hostName` ASC'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false, and (array)false is [false].
        $rows = is_array($rows) ? $rows : [];
        $out = [];
        foreach ($rows as $row) {
            if ($state !== GroupManagement::overviewPingState($row['code'], true)) {
                continue;
            }
            $out[] = [
                'id' => (int)$row['id'],
                'name' => (string)$row['name']
            ];
        }
        return $out;
    }
    /**
     * Server-side Agent Versions table. The count opens the existing list.
     *
     * @return void
     */
    public function getOverviewAgentGrid()
    {
        $scope = RouteQuery::_requestScopeWhere('host', '`hosts`.`hostID`');
        // Numeric sorting of dot-delimited versions, as in the Overview's
        // original client-side sort. Non-numeric suffixes sort after the head.
        $version = '`hostAgentVersion`';
        $parts = [];
        for ($i = 1; $i <= 4; ++$i) {
            $part = "SUBSTRING_INDEX(SUBSTRING_INDEX($version, '.', $i), '.', -1)";
            $parts[] = "IF(LENGTH($version) - LENGTH(REPLACE($version, '.', '')) >= " . ($i - 1)
                . ", LPAD(REGEXP_SUBSTR($part, '^[0-9]+'), 10, '0'), '')";
        }
        $this->sendOverviewAssetGrid(
            [
                'id' => '`hostID`',
                'name' => '`hostName`',
                'version' => $version,
                'versionOrder' => 'CONCAT_WS(\'.\', ' . implode(', ', $parts) . ", $version)",
                'state' => '`hostAgentUpdateState`'
            ],
            '`hosts`',
            "`hostAgentFingerprint` <> ''" . ($scope === null ? '' : ' AND (' . $scope . ')'),
            [],
            ['version' => 'versionOrder']
        );
    }

    /**
     * Server-side Offline Hosts table.
     *
     * @return void
     */
    public function getOverviewOfflineGrid()
    {
        $scope = RouteQuery::_requestScopeWhere('host', '`hosts`.`hostID`');
        $refused = defined('SOCKET_ECONNREFUSED') ? (int)constant('SOCKET_ECONNREFUSED') : 111;
        $where = self::$fogpingactive
            ? "`hostPending` = 0 AND `hostPingCode` NOT IN (0, $refused)"
            : '1 = 0';
        $this->sendOverviewAssetGrid(
            [
                'id' => '`hostID`',
                'name' => '`hostName`',
                'ip' => '`hostIP`',
                'lastseen' => self::overviewLastSeenSql()
            ],
            '`hosts`',
            $where . ($scope === null ? '' : ' AND (' . $scope . ')'),
            [
                'lastseen' => static function ($value) {
                    return self::validDate($value)
                        ? self::toDisplayStored($value)->format(self::displayFormat('datetime'))
                        : '';
                }
            ]
        );
    }

    /**
     * SQL for the latest ping or agent/client check-in.
     *
     * @return string
     */
    private static function overviewLastSeenSql(): string
    {
        $columns = [];
        foreach (['hostLastPing', 'hostLastCheckin', 'hostAgentCheckin'] as $column) {
            $columns[] = 'IF(' . self::noDateSql("`$column`") . ", '', `$column`)";
        }
        return 'NULLIF(GREATEST(' . implode(', ', $columns) . "), '')";
    }

    /**
     * The enrolled agent hosts for the Agent Versions table, as JSON
     * (#2385). Bounded by the user's site scope, as getOverview() is. One
     * query of four columns, not a Host object per row.
     *
     * @return void
     */
    public function getOverviewAgentHosts()
    {
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'data' => self::overviewAgentHosts(
                        RouteQuery::_requestScopeWhere('host', '`hosts`.`hostID`')
                    )
                ]
            )
        );
    }
    /**
     * Every enrolled agent host the user's sites reach, for the Agent
     * Versions table on Hosts -> Overview (#2385).
     *
     * Enrolled means a fingerprint, the same test the census and the Agents
     * Enrolled tile use, so the table and the headline count the same hosts.
     *
     * @param string|null $where The host scope fragment, or null for none.
     *
     * @return array[] id, name, version, state
     */
    public static function overviewAgentHosts($where)
    {
        $rows = self::$DB->query(
            'SELECT `hostID` AS `id`, `hostName` AS `name`, '
            . '`hostAgentVersion` AS `version`, '
            . '`hostAgentUpdateState` AS `state` FROM `hosts` '
            . 'WHERE `hostAgentFingerprint` <> \'\''
            . (null === $where ? '' : ' AND (' . $where . ')')
            . ' ORDER BY `hostName` ASC'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false, and (array)false is [false].
        $rows = is_array($rows) ? $rows : [];
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'version' => (string)$row['version'],
                'state' => (string)$row['state']
            ];
        }
        return $out;
    }
    /**
     * The numbers behind the Overview, as JSON.
     *
     * EVERY QUERY IS BOUNDED BY THE USER'S SITE SCOPE. A count of hosts the
     * user cannot list tells them how much exists outside their sites, which
     * is the disclosure ADR 0019 was written against. The Dashboard's
     * Agent Versions card had exactly that gap; it lives here now.
     *
     * Aggregates only. A fleet has thousands of hosts, and loading one
     * object per host is the grid out-of-memory bug class.
     *
     * @return void
     */
    public function getOverview()
    {
        header('Content-type: application/json');
        $data = self::overviewData(
            Authorization::scopedObjectWhere('host', '`hosts`.`hostID`'),
            (bool)self::$fogpingactive,
            array_merge(self::getQueuedStates(), [self::getProgressState()]),
            Host::regularHostWhere('`hosts`.`hostID`'),
            !self::requestParam('overviewGrid')
        );
        $data['agents']['desired'] = self::agentTarget();
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode($data)
        );
    }
    /**
     * Runs the Overview's queries inside a site-scope fragment.
     *
     * Split from getOverview() so a test can pass the fragment in and see
     * that every query carries it. The fragment is
     * Authorization::scopedObjectWhere()'s: null for no boundary, '1=0' for
     * a user who reaches nothing, else an IN () on `hosts`.`hostID`.
     *
     * @param string|null $where        The scope fragment, or null.
     * @param bool        $pingActive   Whether host lookup (ping) is on.
     * @param array       $activeStates The task state ids that are active.
     * @param string|null $regular      The fragment that hides temporary
     *                                  firmware hosts (#3146), or null. The
     *                                  active tasks do not use it: the Active
     *                                  Tasks page shows the tasks of those
     *                                  hosts too.
     *
     * @return array the getOverview() JSON, less the agent target
     */
    public static function overviewData(
        $where,
        bool $pingActive,
        array $activeStates,
        ?string $regular = null,
        bool $withOffline = true
    ) {
        $taskScope = (null === $where) ? '' : ' AND (' . $where . ')';
        $scope = $taskScope . (null === $regular ? '' : ' AND (' . $regular . ')');

        // One row per distinct ping code, classified in PHP by the group
        // Overview's own rule, so the two pages cannot count differently.
        $codeRows = self::$DB->query(
            "SELECT `hostPingCode` AS `code`, COUNT(*) AS `n` FROM `hosts` "
            . "WHERE `hostPending` = 0" . $scope
            . " GROUP BY `hostPingCode`"
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false, and (array)false is [false].
        $counts = self::overviewCounts(
            is_array($codeRows) ? $codeRows : [],
            $pingActive
        );

        $pending = (int)self::$DB->query(
            "SELECT COUNT(*) AS `n` FROM `hosts` "
            . "WHERE `hostPending` = 1" . $scope
        )->fetch()->get('n');

        // Active = queued or running, as the Active Tasks page counts them.
        // Cast to int, so the list is safe to write into the SQL.
        $stateList = implode(',', array_map('intval', $activeStates) ?: [0]);
        // Unscoped, every active task counts, hostless ones included. Scoped,
        // only the tasks of hosts in scope: a hostless task has no site.
        $tasks = (int)self::$DB->query(
            null === $where
                ? "SELECT COUNT(*) AS `n` FROM `tasks` "
                    . "WHERE `taskStateID` IN ($stateList)"
                : "SELECT COUNT(*) AS `n` FROM `tasks` "
                    . "JOIN `hosts` ON `hosts`.`hostID` = `tasks`.`taskHostID` "
                    . "WHERE `tasks`.`taskStateID` IN ($stateList)" . $taskScope
        )->fetch()->get('n');

        $offline = [];
        $offlineMore = 0;
        if ($withOffline && $counts['offlineCodes']) {
            $binds = [];
            $holders = [];
            foreach ($counts['offlineCodes'] as $i => $code) {
                $holders[] = ':c' . $i;
                $binds[':c' . $i] = (string)$code;
            }
            // "Last seen" is the newest of the three check columns: the
            // pinger's (hostLastPing), the legacy client's (hostLastCheckin)
            // and the fog-agent's (hostAgentCheckin). GREATEST() answers NULL
            // when any argument is NULL, so a column with no date (NULL or
            // the zero date, see noDateSql()) is replaced by '' first, which
            // sorts below every date, and an all-empty result is turned back
            // into NULL.
            $lastSeen = self::overviewLastSeenSql();
            $rows = self::$DB->query(
                "SELECT `hostID` AS `id`, `hostName` AS `name`, "
                . "`hostIP` AS `ip`, $lastSeen AS `lastseen` "
                . "FROM `hosts` WHERE `hostPending` = 0" . $scope
                . " AND `hostPingCode` IN (" . implode(',', $holders) . ")"
                . " ORDER BY $lastSeen IS NULL, $lastSeen DESC,"
                . " `hostName` ASC LIMIT " . (self::OVERVIEW_OFFLINE_ROWS + 1),
                [],
                $binds
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
            $rows = is_array($rows) ? $rows : [];
            foreach (array_slice($rows, 0, self::OVERVIEW_OFFLINE_ROWS) as $row) {
                $offline[] = [
                    'id' => (int)$row['id'],
                    'name' => (string)$row['name'],
                    'ip' => (string)$row['ip'],
                    // The host list's own formatter for this column.
                    'lastseen' => self::validDate($row['lastseen'])
                        ? self::toDisplayStored($row['lastseen'])->format(
                            self::displayFormat('datetime')
                        )
                        : ''
                ];
            }
            $offlineMore = max(0, $counts['offline'] - count($offline));
        }

        // Hosts in scope whose current disk health is failing or hot
        // (#2354). The scope narrows the id list before the health query.
        $diskIssues = count(
            HostDiskHealthManager::issues(
                HostDiskHealthManager::currentWorst(
                    HostDiskHealthManager::reportedHostIds(RouteQuery::_andWhere($where, $regular))
                )
            )
        );

        return [
            'pingActive' => $pingActive,
            'hosts' => $counts['hosts'],
            'online' => $counts['online'],
            'offline' => $counts['offline'],
            'unknown' => $counts['unknown'],
            'diskIssues' => $diskIssues,
            'pending' => $pending,
            'tasks' => $tasks,
            'offlineHosts' => $offline,
            'offlineMore' => $offlineMore,
            'agents' => self::agentCensus($scope)
        ];
    }
    /**
     * Online, offline and unknown counts from rows grouped by ping code.
     *
     * Each distinct code is classified once by
     * GroupManagement::overviewPingState(), the rule the group Overview's
     * tiles and host table use. With lookup off, nothing is online or
     * offline and no code is listed as offline.
     *
     * @param array $codeRows   Rows of ['code' => hostPingCode, 'n' => count].
     * @param bool  $pingActive Whether host lookup (ping) is on.
     *
     * @return array hosts, online, offline, unknown, offlineCodes
     */
    public static function overviewCounts(array $codeRows, bool $pingActive)
    {
        $out = [
            'hosts' => 0,
            'online' => 0,
            'offline' => 0,
            'unknown' => 0,
            'offlineCodes' => []
        ];
        foreach ($codeRows as $row) {
            $n = (int)($row['n'] ?? 0);
            $code = $row['code'] ?? null;
            $out['hosts'] += $n;
            $state = GroupManagement::overviewPingState($code, $pingActive);
            if ('online' === $state) {
                $out['online'] += $n;
            } elseif ('offline' === $state) {
                $out['offline'] += $n;
                $out['offlineCodes'][] = (string)$code;
            } elseif ('unknown' === $state) {
                $out['unknown'] += $n;
            }
        }
        return $out;
    }
    /**
     * The agent version census, bounded by the caller's scope.
     *
     * Moved from DashboardPage::agentversions(), which counted every
     * enrolled host whatever the user's sites. Same shape as before: the
     * versions highest first, the update states, the total and the target.
     * Public: the Groups Overview passes a fragment for one group's members.
     *
     * @param string $scope '' or ' AND (<scope fragment>)'.
     *
     * @return array total, desired, versions, states
     */
    public static function agentCensus($scope)
    {
        $rows = self::$DB->query(
            'SELECT `hostAgentVersion` AS `version`, '
            . '`hostAgentUpdateState` AS `state`, COUNT(*) AS `total` '
            . 'FROM `hosts` '
            . 'WHERE `hostAgentFingerprint` <> \'\'' . $scope
            . ' GROUP BY `hostAgentVersion`, `hostAgentUpdateState`'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $rows = is_array($rows) ? $rows : [];
        $versions = [];
        $states = [];
        $total = 0;
        foreach ($rows as $row) {
            $count = (int)($row['total'] ?? 0);
            $version = (string)($row['version'] ?? '');
            $state = (string)($row['state'] ?? '');
            $total += $count;
            $versions[$version] = ($versions[$version] ?? 0) + $count;
            // An empty state is "nothing has been asked of this host", the
            // shipped default, and is not a problem. It is reported as
            // 'unmanaged' so the numbers still add up to the fleet.
            $key = '' === $state ? 'unmanaged' : $state;
            $states[$key] = ($states[$key] ?? 0) + $count;
        }
        // Highest version first, unknown last. version_compare, because a
        // string sort puts 0.4.10 below 0.4.9.
        uksort(
            $versions,
            function ($a, $b) {
                if ('' === $a || '' === $b) {
                    return '' === $a ? 1 : -1;
                }
                return version_compare($b, $a);
            }
        );
        $out = [];
        foreach ($versions as $version => $count) {
            $out[] = ['version' => (string)$version, 'count' => $count];
        }
        return [
            'total' => $total,
            // getOverview() sets it. It reads settings, not hosts.
            'desired' => '',
            'versions' => $out,
            'states' => $states
        ];
    }
    /**
     * The version the fleet is being moved to (schema 438).
     *
     * Pinned: the pinned version. Latest: the newest release, which ring 0
     * gets first. Off: none. FOG_AGENT_MIN_VERSION raises each, and in Off
     * mode it is the target itself, because hosts below it are raised to it.
     * Moved from DashboardPage with the Agent Versions card. Public for the
     * Groups Overview.
     *
     * @return string
     */
    public static function agentTarget()
    {
        $fleet = \FOG\Agent\Update::fleet();
        $target = '';
        if (\FOG\Agent\Update::MODE_PINNED === $fleet['mode']) {
            $target = $fleet['pinned'];
        } elseif (\FOG\Agent\Update::MODE_LATEST === $fleet['mode']) {
            $target = \FOG\Agent\Releases::latest($fleet['firstSeen'], 0, '', $fleet['now']);
        }
        if ('' === $target || \FOG\Agent\Update::belowMinimum($target, $fleet['min'])) {
            $target = \FOG\Agent\Releases::isVersion($fleet['min']) ? $fleet['min'] : $target;
        }
        return $target;
    }
    /**
     * Lists the pending hosts
     *
     * @return false
     */
    public function pending()
    {
        if (false === self::$showhtml) {
            return;
        }
        $this->title = _('All Pending Hosts');

        // The pending grid is its own three-column table (see
        // fog.host.pending.js), so state it rather than deriving it from the
        // main list by index. It used to unset positions 2, 3 and 4 -- which
        // silently assumed FOG_HOST_LOOKUP was on, because with it off those
        // positions are Imaged/Assigned Image/Description and the wrong three
        // headers were dropped. Adding any column to index() moved them
        // again. DataTables raises "Incorrect column count" for a header with
        // no column behind it, so this has to agree with the JS exactly.
        $this->headerData = [
            _('Host'),
            _('Primary MAC'),
            _('Description')
        ];
        $this->attributes = [
            [],
            [],
            []
        ];

        $this->appendHostAssetHeaders();

        // Approve posts to sub=pending, Delete selected to sub=deletemulti.
        $buttons = '';
        if (Authorization::can(
            Authorization::resolvePagePermission('host', 'deletemulti', true)
        )) {
            $buttons .= self::makeButton(
                'delete',
                _('Delete selected'),
                'btn btn-danger float-start'
            );
        }
        if (Authorization::can(
            Authorization::resolvePagePermission('host', 'pending', true)
        )) {
            $buttons .= self::makeButton(
                'approve',
                _('Approve selected'),
                'btn btn-secondary float-start'
            );
        }

        $modalApprovalBtns = self::makeButton(
            'confirmApproveModal',
            _('Approve'),
            'btn btn-outline-secondary float-end'
        );
        $modalApprovalBtns .= self::makeButton(
            'cancelApprovalModal',
            _('Cancel'),
            'btn btn-outline-secondary float-start',
            'data-bs-dismiss="modal"'
        );
        $approvalModal = self::makeModal(
            'approveModal',
            _('Approve Pending Hosts'),
            _('Approving the selected pending hosts.'),
            $modalApprovalBtns,
            '',
            'info'
        );

        $modalDeleteBtns = self::makeButton(
            'confirmDeleteModal',
            _('Delete'),
            'btn btn-outline-secondary float-end'
        );
        $modalDeleteBtns .= self::makeButton(
            'closeDeleteModal',
            _('Cancel'),
            'btn btn-outline-secondary float-start',
            'data-bs-dismiss="modal"'
        );
        $deleteModal = self::makeModal(
            'deleteModal',
            _('Confirm delete'),
            // A pending host is archived to Recently Deleted (#3158), so the
            // wording matches the shared modal in FOGPage (#3296, #3298).
            '<p>' . _('The selected items go to Recently Deleted. You can restore them from there.') . '</p>',
            $modalDeleteBtns,
            '',
            'danger'
        );

        echo self::makeFormTag(
            '',
            'host-pending-form',
            $this->formAction,
            'post',
            'application/x-www-form-urlencoded',
            true
        );
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo $this->title;
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        $this->render(12, 'dataTable', $buttons);
        echo '</div>';
        echo '<div class="card-footer">';
        echo $approvalModal;
        echo $deleteModal;
        echo '</div>';
        echo '</div>';
        echo '</form>';
    }
    /**
     * Actually performs the update/delete actions
     *
     * @return void
     */
    public function pendingAjax()
    {
        header('Content-type: application/json');

        $flags = ['flags' => FILTER_REQUIRE_ARRAY];
        $items = filter_input_array(
            INPUT_POST,
            [
                'remitems' => $flags,
                'pending' => $flags
            ]
        );
        $remitems = $items['remitems'];
        $pending = $items['pending'];
        // Check every posted id before any write (site scope): one
        // host out of scope refuses the whole request. These checks are
        // separate blocks, ahead of the delete and the approve below, so that
        // a delete cannot run before the approve ids are judged.
        if (isset($_POST['confirmdel'])) {
            // The route needs host.edit. A delete needs host.delete too.
            try {
                Authorization::assertPermission(
                    'host.delete',
                    _('You do not have permission to delete hosts. Nothing was deleted.')
                );
            } catch (\Exception $e) {
                self::sendFail($e, _('Delete Host Fail'), HTTPResponseCodes::HTTP_FORBIDDEN, Audit::DENIED);
            }
            Route::assertRowsVisible('host', (array)$remitems);
        }
        if (isset($_POST['approvepending'])) {
            Route::assertRowsVisible('host', (array)$pending);
        }
        if (isset($_POST['confirmdel'])) {
            Route::deletemass(
                'host',
                [
                    'id' => $remitems,
                    'pending' => 1
                ]
            );
        }
        if (isset($_POST['approvepending'])) {
            (new HostManager())->update(
                [
                    'id' => $pending,
                    'pending' => 1
                ],
                '',
                ['pending' => 0]
            );
            $this->jsonSend(HTTPResponseCodes::HTTP_ACCEPTED, json_encode(
                [
                    'msg' => _('Approved selected hosts!'),
                    'title' => _('Host Approval Success')
                ]
            ));
        }
    }
    /**
     * Lists the pending macs
     *
     * @return false
     */
    public function pendingMacs()
    {
        if (false === self::$showhtml) {
            return;
        }
        $this->title = _('All Pending MACs');

        $this->headerData = [
            _('Host Name'),
            _('MAC Address')
        ];
        $this->attributes = [
            [],
            []
        ];

        self::$HookManager->processEvent(
            'HOST_PENDING_MAC_DATA',
            [
                'attributes' => &$this->attributes,
                'headerData' => &$this->headerData
            ]
        );
        self::$HookManager->processEvent(
            'HOST_PENDING_MAC_HEADER_DATA',
            ['headerData' => &$this->headerData]
        );

        // All three post to sub=pendingMacs.
        $buttons = '';
        if (Authorization::can(
            Authorization::resolvePagePermission('host', 'pendingMacs', true)
        )) {
            $buttons .= self::makeButton(
                'delete',
                _('Delete selected'),
                'btn btn-danger float-start'
            );
            // Select All can only select the page the browser holds;
            // approveAll approves every row matching the grid's filter, on
            // the server, so it needs no ticked row.
            $buttons .= self::makeActionGroup([
                ['id' => 'approve', 'text' => _('Approve selected')],
                ['id' => 'approveAll', 'text' => _('Approve all matching')]
            ], 'left');
        }

        $modalApprovalBtns = self::makeButton(
            'confirmApproveModal',
            _('Approve'),
            'btn btn-outline-secondary float-end'
        );
        $modalApprovalBtns .= self::makeButton(
            'cancelApprovalModal',
            _('Cancel'),
            'btn btn-outline-secondary float-start',
            'data-bs-dismiss="modal"'
        );
        $approvalModal = self::makeModal(
            'approveModal',
            _('Approve Pending MACs'),
            _('Approving the selected pending MACs.'),
            $modalApprovalBtns,
            '',
            'success'
        );

        $modalDeleteBtns = self::makeButton(
            'confirmDeleteModal',
            _('Delete'),
            'btn btn-outline-secondary float-end'
        );
        $modalDeleteBtns .= self::makeButton(
            'closeDeleteModal',
            _('Cancel'),
            'btn btn-outline-secondary float-start',
            'data-bs-dismiss="modal"'
        );
        $deleteModal = self::makeModal(
            'deleteModal',
            _('Confirm delete'),
            '<p>' . _('This cannot be undone.') . '</p>',
            $modalDeleteBtns,
            '',
            'danger'
        );

        echo self::makeFormTag(
            '',
            'mac-pending-form',
            $this->formAction,
            'post',
            'application/x-www-form-urlencoded',
            true
        );
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo $this->title;
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        $this->render(12, 'dataTable', $buttons);
        echo '</div>';
        echo '<div class="card-footer">';
        //echo $buttons;
        echo $approvalModal;
        echo $deleteModal;
        echo '</div>';
        echo '</div>';
        echo '</form>';
    }
    /**
     * Actually performs the update/delete actions
     *
     * @return void
     */
    public function pendingMacsAjax()
    {
        header('Content-type: application/json');

        $flags = ['flags' => FILTER_REQUIRE_ARRAY];
        $items = filter_input_array(
            INPUT_POST,
            [
                'remitems' => $flags,
                'pending' => $flags
            ]
        );
        $remitems = $items['remitems'];
        $pending = $items['pending'];
        $serverFault = false;
        // Set before the try: both branches assign it, but a throw from
        // anywhere else reaches the catch with it undefined and puts null
        // in the response title.
        $errt = _('MAC Update Fail');
        try {
            if (isset($_POST['confirmdel'])) {
                $errt = _('Delete MAC Fail');
                self::$HookManager->processEvent(
                    'MULTI_REMOVE',
                    ['removing' => &$remitems]
                );
                // A MAC is judged by its host, one id out of scope refuses all.
                Route::assertRowsVisible('macaddressassociation', (array)$remitems);
                Route::deletemass(
                    'macaddressassociation',
                    [
                        'id' => $remitems,
                        'pending' => 1
                    ]
                );
                $msg = json_encode(
                    [
                        'msg' => _('Successfully deleted'),
                        'title' => _('Delete Success')
                    ]
                );
                $code = HTTPResponseCodes::HTTP_SUCCESS;
            }
            if (isset($_POST['approvepending'])) {
                $errt = _('Approve MAC Fail');
                Route::assertRowsVisible('macaddressassociation', (array)$pending);
                (new MACAddressAssociationManager())->update(
                    [
                        'id' => $pending,
                        'pending' => 1
                    ],
                    '',
                    ['pending' => 0]
                );
                $msg = json_encode(
                    [
                        'msg' => _('Approved selected macs!'),
                        'title' => _('MAC Approval Success')
                    ]
                );
                $code = HTTPResponseCodes::HTTP_ACCEPTED;
            }
            if (isset($_POST['approveall'])) {
                $errt = _('Approve MAC Fail');
                // The body carries the grid's own DataTables request
                // (search, column filters, SearchBuilder) with start=0 and
                // length=-1, so listem() resolves exactly the rows the grid
                // matches, under the same site scope, across every page.
                // "All rows" is capped at FOGManagerController::MAX_ROWS;
                // anything past the cap stays pending for the next click.
                Route::listem('macaddressassociation', ['pending' => 1]);
                $listed = json_decode(Route::getData(), true);
                // A plugin can refuse a host that the list shows, as for a
                // selected MAC. That MAC stays pending (#3414).
                $ids = [];
                foreach ($listed['data'] ?? [] as $row) {
                    if (Authorization::objectInScope('host', $row['hostID'] ?? 0)) {
                        $ids[] = $row['id'];
                    }
                }
                if (count($ids) > 0) {
                    (new MACAddressAssociationManager())->update(
                        [
                            'id' => $ids,
                            'pending' => 1
                        ],
                        '',
                        ['pending' => 0]
                    );
                }
                $msg = json_encode(
                    [
                        'msg' => sprintf(
                            _('Approved %d matching macs!'),
                            count($ids)
                        ),
                        'title' => _('MAC Approval Success')
                    ]
                );
                $code = HTTPResponseCodes::HTTP_ACCEPTED;
            }
        } catch (\Exception $e) {
            $code = (
                $serverFault ?
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR :
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => $errt
                ]
            );
        }
        $this->jsonSend($code, $msg);
    }
    /**
     * The fog-agent installs waiting for an admin: Pending Agents.
     *
     * Sibling of Pending Hosts and Pending MACs, and the reason the
     * enrollment flow pends anything at all -- an admin looks at who is
     * asking before a machine gets a credential (fog-agent design decision:
     * admins should know who is doing what). The grid shows the identity
     * the machine reported and where the request came from; the CSR and
     * the certificate never reach the page.
     *
     * @return void
     */
    public function pendingAgents()
    {
        if (false === self::$showhtml) {
            return;
        }
        $denied = 'denied' === ($_GET['state'] ?? '');
        $this->title = $denied ? _('Denied Agents') : _('All Pending Agents');

        $this->headerData = [
            _('Host'),
            _('Reason'),
            _('Platform'),
            _('Agent'),
            _('From'),
            _('Identity'),
            _('Requested')
        ];
        $this->attributes = [
            [],
            [],
            [],
            [],
            [],
            [],
            []
        ];

        $buttons = '';
        if ($denied && self::mayPost('host', 'pendingAgents')) {
            $buttons .= self::makeButton('allowAgain', _('Allow Again'), 'btn btn-secondary float-start', 'type="button" disabled="disabled"');
        } elseif (self::mayPost('host', 'pendingAgents')) {
            $buttons .= self::makeButton(
                'deny',
                _('Deny selected'),
                'btn btn-danger float-start'
            );
            $buttons .= self::makeActionGroup(
                [
                    ['id' => 'approve', 'text' => _('Approve selected')],
                    // For the one request whose MAC addresses name no host
                    // (#4510). The script picks the hint for the ticked rows.
                    [
                        'id' => 'selectHost',
                        'text' => _('Select host'),
                        'props' => 'disabled="disabled"' . self::dataAttributes([
                            'hint-one' => _('Select one request only'),
                            'hint-bound' => _('This request has a host already'),
                            'hint-reason' => _('Only a request with the reason identity-conflict can get a host here')
                        ])
                    ]
                ],
                'left'
            );
        }

        $selectModal = self::makeModal(
            'selectHostModal',
            '<h4 class="modal-title">' . _('Select host') . '</h4>',
            '<div id="selectHostBody"></div>',
            self::makeButton(
                'confirmSelectHost',
                _('Approve for this host'),
                'btn btn-primary float-end',
                'type="button" disabled="disabled"'
            ) . self::makeButton(
                'cancelSelectHost',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            ),
            '',
            'default',
            'modal-lg modal-dialog-scrollable'
        );

        $modalApprovalBtns = self::makeButton(
            'confirmApproveModal',
            _('Approve'),
            'btn btn-outline-secondary float-end'
        );
        $modalApprovalBtns .= self::makeButton(
            'cancelApprovalModal',
            _('Cancel'),
            'btn btn-outline-secondary float-start',
            'data-bs-dismiss="modal"'
        );
        $approvalModal = self::makeModal(
            'approveModal',
            _('Approve Pending Agents'),
            _('Each selected agent is issued a certificate and collects it on its next check-in.'),
            $modalApprovalBtns,
            '',
            'success'
        );

        $modalDenyBtns = self::makeButton(
            'confirmDenyModal',
            _('Deny'),
            'btn btn-outline-secondary float-end'
        );
        $modalDenyBtns .= self::makeButton(
            'cancelDenyModal',
            _('Cancel'),
            'btn btn-outline-secondary float-start',
            'data-bs-dismiss="modal"'
        );
        $denyModal = self::makeModal(
            'denyModal',
            _('Deny Pending Agents'),
            _('A denied agent keeps asking and is refused until an administrator returns its request to Pending.'),
            $modalDenyBtns,
            '',
            'danger'
        );
        $allowModal = self::makeModal(
            'allowAgainModal',
            '<h4 class="modal-title">' . _('Allow Again') . '</h4>',
            '<p>' . _('Return these enrollments to Pending? Each agent will need approval before FOG issues a certificate.')
                . '</p><ul id="allowAgainRequests"></ul>',
            self::makeButton('confirmAllowAgain', _('Allow Again'), 'btn btn-primary float-end', 'type="button"')
                . self::makeButton('cancelAllowAgain', _('Cancel'), 'btn btn-outline-secondary float-start', 'type="button" data-bs-dismiss="modal"'),
            '',
            'default'
        );

        echo self::makeFormTag(
            '',
            'agent-pending-form',
            $this->formAction,
            'post',
            'application/x-www-form-urlencoded',
            true,
            self::dataAttributes([
                'state' => $denied ? 'denied' : 'pending',
                'pending-status' => _('Pending'),
                'denied-status' => _('Denied'),
                'host-in-fog' => _('Host in FOG:'),
                'no-host' => _('No host is chosen yet'),
                'mac-also-on' => _('MAC also on:'),
                'new-seat' => _('New OS on a host that already has an agent'),
                'seat-removed' => _('Agent seat removed by an admin'),
                'loading' => _('Loading...'),
                'no-answer' => _('The server gave no answer.'),
                'field' => _('Value'),
                'computer' => _('This computer'),
                'host' => _('Host in FOG'),
                'result' => _('Result'),
                'pending-host' => _('This host is pending. An approval for this host accepts the host too.'),
                'not-known' => _('Not known'),
                'match' => _('Matches'),
                'differs' => _('Differs')
            ])
        );
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo $this->title;
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<nav class="nav nav-tabs mb-3" aria-label="' . \Initiator::e(_('Enrollment status')) . '">';
        foreach (['pending' => _('Pending'), 'denied' => _('Denied')] as $value => $label) {
            $active = $denied === ('denied' === $value);
            echo '<a class="nav-link' . ($active ? ' active' : '')
                . '" href="?node=host&amp;sub=pendingAgents&amp;state=' . $value . '"'
                . ($active ? ' aria-current="page"' : '') . '>' . \Initiator::e($label) . '</a>';
        }
        echo '</nav>';
        // The list stops at MAX_ROWS (#4534). The count follows the site rule
        // of the list, so it says nothing about the requests of other sites.
        if (Route::getVisibleCount('agentenrollment', ['state' => $denied ? 'denied' : 'pending']) > FOGManagerController::MAX_ROWS) {
            echo '<div class="alert alert-warning">';
            echo \Initiator::e(
                sprintf(
                    $denied
                        ? _('Only the oldest %s requests in this view are shown.')
                        : _('Only the oldest %s requests are shown. Deny the ones that you do not know to see the rest.'),
                    number_format(FOGManagerController::MAX_ROWS)
                )
            );
            echo '</div>';
        }
        $this->render(12, 'dataTable', $buttons);
        echo '</div>';
        echo '<div class="card-footer">';
        echo $approvalModal;
        echo $denyModal;
        echo $selectModal;
        if ($denied && $buttons !== '') {
            echo $allowModal;
        }
        echo '</div>';
        echo '</div>';
        echo '</form>';
    }
    /**
     * The hosts that an admin can select for one waiting request with no
     * host, worked out now (#4510). The Select host dialog reads it.
     *
     * It is no list of the page: nothing here is stored, and the approval
     * works the hosts out again.
     *
     * @return void
     */
    public function getPendingAgentHosts()
    {
        header('Content-type: application/json');
        // Not `id`: the page takes that one for a host.
        $id = (int)filter_input(INPUT_GET, 'enrollment');
        Route::assertRowsVisible('agentenrollment', [$id]);
        $refuse = function ($code, $text) {
            $this->jsonSend($code, json_encode(['error' => $text, 'title' => _('Select host')]));
        };
        $failed = PDODB::$failedQueries;
        try {
            $Row = Enrollment::read($id);
            if (!$Row->isValid() || AgentEnrollment::STATE_PENDING !== $Row->get('state')) {
                $refuse(HTTPResponseCodes::HTTP_NOT_FOUND, _('This request no longer waits. Load the page again.'));
            }
            if ((int)$Row->get('hostID') > 0) {
                $refuse(HTTPResponseCodes::HTTP_CONFLICT, _('This request has a host now. Load the page again and check it.'));
            }
            $answer = Enrollment::selectable($Row);
            $reachable = Enrollment::reachable($answer['hosts']);
            $hosts = $this->_comparedHosts($Row, $reachable);
            if ($failed !== PDODB::$failedQueries) {
                throw new \RuntimeException('the hosts of an enrollment could not be read', 500);
            }
        } catch (\RuntimeException $e) {
            $faults = 0;
            $error = self::_agentFailText($e, $faults);
            // The dialog shows the text itself, not through $.notifyFromAPI(),
            // so the reference is in the text, in the same form.
            $refuse(
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                $error . ($faults ? "\nReference: " . Problem::requestId() : '')
            );
        }
        $offer = $answer['offer'];
        $text = self::_selectHostText($offer, $answer['cause']);
        $selectable = in_array($offer, [Enrollment::OFFER_TIE, Enrollment::OFFER_ONE], true);
        if (Authorization::mayRefuseObject('host')) {
            // The offer and the cause come from the hosts of every site, so
            // they tell a person of some sites that a hidden host is in the
            // tie. This person gets only what the request and the shown hosts
            // say.
            $directory = Enrollment::needsDirectory($Row);
            $text = self::_limitedHostText($directory);
            $selectable = !$directory && count($hosts) > 0;
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'computer' => (string)$Row->get('hostname'),
                    'text' => $text,
                    'selectable' => $selectable,
                    'hosts' => $hosts
                ],
                JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
            )
        );
    }
    /**
     * The hosts of the Select host dialog: the name, and each value of the
     * computer beside the one of the host.
     *
     * @param AgentEnrollment $Row the request
     * @param array           $ids the hosts to show
     *
     * @return array
     */
    private function _comparedHosts(AgentEnrollment $Row, array $ids)
    {
        $labels = [
            'mac' => _('MAC Address'),
            'system_uuid' => _('System UUID'),
            'system_serial' => _('System Serial'),
            'board_serial' => _('Motherboard Serial Number'),
            'chassis_asset' => _('Chassis Asset Tag'),
            'memory_serials' => _('Fingerprint of the memory modules')
        ];
        $identity = json_decode((string)$Row->get('identity'), true) ?: [];
        $hosts = [];
        foreach ($ids as $id) {
            $values = [];
            foreach (MachineIdentity::compare($identity, $id) as $value) {
                $values[] = ['label' => $labels[$value['field']]] + $value;
            }
            $Host = new Host($id);
            $hosts[] = [
                'id' => $id,
                'name' => (string)$Host->get('name'),
                // An agent can make a pending host with no login, and the
                // approval accepts it.
                'pending' => (int)$Host->get('pending') > 0,
                'values' => $values
            ];
        }
        return $hosts;
    }
    /**
     * What the Select host dialog says to a person whose sites or plugins
     * limit the hosts they reach. The same with and without a hidden host.
     *
     * @param bool $directory whether the agent has the directory feature
     *
     * @return string
     */
    private static function _limitedHostText($directory)
    {
        return $directory
            ? Enrollment::directoryText() . ' ' . _('FOG shows only the hosts that you can reach.')
            : _('Compare the values, and select the host only if it is the right one. FOG shows only the hosts that you can reach. If the right host is not here, ask a person who can reach all hosts.');
    }
    /**
     * What the Select host dialog says above the hosts.
     *
     * @param string $offer one of the OFFER_ constants of Enrollment
     * @param string $cause one of its CAUSE_ constants, or '' for unknown
     *
     * @return string
     */
    private static function _selectHostText($offer, $cause)
    {
        switch ($offer) {
            case Enrollment::OFFER_TIE:
                return _('FOG cannot tell which host this computer is. Compare the values, and select the host.');
            case Enrollment::OFFER_ONE:
                return _('One host matches this computer now. Compare the values, and select the host if it is the right one.');
            case Enrollment::OFFER_BLOCKED:
                return Enrollment::directoryText();
        }
        switch ($cause) {
            case Enrollment::CAUSE_MACS:
                return sprintf(
                    _('No host can be offered: this computer reported more than %d MAC addresses. Remove the network adapters that it does not need, and enroll the agent again with a new key.'),
                    MachineIdentity::MAX_MACS
                );
            case Enrollment::CAUSE_HARDWARE:
                return _('No host can be offered: the serial numbers and the UUID of this computer fit several hosts, or another host than its MAC address. Correct the inventory or the MAC address of these hosts. FOG then finds the host when the agent asks again.');
            case Enrollment::CAUSE_HELD:
                return _('No host can be offered: no approved host matches, and each MAC address of this computer is pending, belongs to a pending host, or is in the pending MAC filter. Approve or delete the pending host or the pending MAC address. FOG then finds the host when the agent asks again.');
            case Enrollment::CAUSE_NEW:
                return _('No host matches this computer now. FOG makes a pending host for it when the agent asks again. Then approve this request.');
        }
        return _('No host can be offered for this computer. Correct the MAC addresses of its host, or register the computer. FOG then finds the host when the agent asks again.');
    }
    /**
     * The name that a computer reported, for a message about its request.
     *
     * @param int $id the enrollment row
     *
     * @return string
     */
    private static function _agentName($id)
    {
        $name = (string)(new AgentEnrollment($id))->get('hostname');
        return '' === $name ? sprintf(_('Request %d'), $id) : $name;
    }
    /**
     * The refusal of an approval or a denial, for a person: what is wrong,
     * and what to do. The API sends the short codes.
     *
     * @param int               $id     the enrollment row
     * @param \RuntimeException $e      the refusal
     * @param int               $faults counts the failures that were logged
     *
     * @return string
     */
    private static function _agentRefusal($id, \RuntimeException $e, &$faults)
    {
        if ('identity_unread' === $e->getMessage()) {
            // A failed read with the code of a refusal, for the agent.
            $e = new \RuntimeException('identity_unread', HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR, $e);
        }
        $noHost = [
            Enrollment::REASON_CONFLICT => _('No host is chosen yet. Use "Select host" to choose one.'),
            Enrollment::REASON_NO_MAC => _('The computer reported no MAC address, so FOG has no host for it. Check its network adapter, and enroll the agent again with a new key.')
        ];
        $texts = [
            'enrollment is not bound to a host' => $noHost[(string)(new AgentEnrollment($id))->get('reason')]
                ?? _('FOG has no host for this computer. Correct the MAC addresses of its host, or register the computer.'),
            'enrollment_identity_unresolved' => _('The MAC addresses, the serial numbers and the UUID of this computer do not name this host alone. Correct them on the hosts, and approve the request again.'),
            'enrollment_key_bound_elsewhere' => _('The key of this agent belongs to another host. Remove the agent from that host first.'),
            'host no longer exists' => _('The host of this request no longer exists. Load the page again.'),
            'enrollment is not pending' => _('This request no longer waits. Load the page again.'),
            'enrollment is not denied' => _('This request is no longer denied. Load the page again.'),
            'enrollment decision has changed' => _('This request changed. Load the page again.'),
            'the agent must check in before approval' => _('The agent must check in before approval.'),
            'no such enrollment' => _('This request no longer waits. Load the page again.')
        ];
        return $texts[$e->getMessage()] ?? self::_agentFailText($e, $faults);
    }
    /**
     * Approves or denies the selected pending agents.
     *
     * One decision per row through FOG\Agent\Enrollment, the same code the
     * JSON route agentEnrollmentDecide runs, so a row approved here and a
     * row approved over the API are indistinguishable afterward. A row
     * that can no longer be decided -- already decided from elsewhere,
     * deleted, unbound -- is reported and the rest still go through.
     *
     * @return void
     */
    public function pendingAgentsAjax()
    {
        header('Content-type: application/json');

        $flags = ['flags' => FILTER_REQUIRE_ARRAY];
        $items = filter_input_array(
            INPUT_POST,
            ['pending' => $flags, 'hosts' => $flags, 'select' => $flags, 'compared' => $flags, 'versions' => $flags]
        );
        $ids = (array)($items['pending'] ?? []);
        $pending = array_unique(array_map('intval', $ids));
        $versions = (array)($items['versions'] ?? []);
        // The host each row showed, by enrollment id. One that is missing
        // counts as "no host", so its approval is refused, not guessed.
        $shown = (array)($items['hosts'] ?? []);
        // The host the admin selected for a request that has none, by
        // enrollment ID. They saw that host in the dialog, not in the row.
        $selected = (array)($items['select'] ?? []);
        // The hosts that the dialog showed, by enrollment ID. A list that is
        // missing counts as "none", so the approval is refused.
        $compared = (array)($items['compared'] ?? []);
        // An enrollment is bound to a host. Every row first: one host out of
        // scope refuses the request, before any approve or deny.
        Route::assertRowsVisible('agentenrollment', $pending);
        $by = (string)self::$FOGUser->get('name');
        $approve = isset($_POST['approvepending']);
        $reopen = isset($_POST['allowagain']);
        $errt = $reopen ? _('Allow Again Failed') : ($approve ? _('Approve Agent Fail') : _('Deny Agent Fail'));
        if ($reopen && (
            !$pending || count($ids) > FOGManagerController::MAX_ROWS
            || count(array_filter($ids, [\FOG\Router\RouteJoining::class, '_isWholeId'])) !== count($ids)
            || count(array_filter($pending, static function ($id) use ($versions) {
                return $id > 0 && Enrollment::validDecisionVersion($versions[$id] ?? null);
            })) !== count($pending)
        )) {
            $this->jsonSend(400, json_encode(['error' => _('Select denied enrollments and load their current decisions.'), 'title' => $errt]));
        }
        $failed = [];
        $faults = 0;
        $done = 0;
        foreach ($pending as $id) {
            try {
                $version = $versions[$id] ?? null;
                if (null !== $version && !Enrollment::validDecisionVersion($version)) {
                    throw new \RuntimeException(_('Invalid enrollment decision version.'), 400);
                }
                if ($reopen) {
                    Enrollment::allowAgain($id, $by, (string)$version);
                } elseif ($approve && isset($selected[$id])) {
                    Enrollment::approve($id, $by, null, (int)$selected[$id], (array)($compared[$id] ?? []), $version);
                } elseif ($approve) {
                    Enrollment::approve($id, $by, (int)($shown[$id] ?? 0), null, null, $version);
                } else {
                    Enrollment::deny($id, $by, $version);
                }
                $done++;
            } catch (\RuntimeException $e) {
                $failed[] = $reopen && 404 === $e->getCode()
                    ? _('An enrollment was not found.')
                    : sprintf('%s: %s', self::_agentName($id), self::_agentRefusal($id, $e, $faults));
            }
        }
        if (count($failed)) {
            $error = sprintf(
                _('%d decided, %d not: %s'),
                $done,
                count($failed),
                implode('; ', $failed)
            );
            $msg = json_encode(
                [
                    'error' => $error,
                    'title' => $errt
                ] + ($faults ? ['code' => 'server.internal', 'instance' => Problem::instance()] : [])
            );
            $code = $done > 0
                ? HTTPResponseCodes::HTTP_ACCEPTED
                : (
                    count($failed) === $faults
                    ? HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                    : HTTPResponseCodes::HTTP_BAD_REQUEST
                );
        } else {
            $msg = json_encode(
                [
                    'msg' => $reopen ? _('Selected enrollments returned to Pending.') : ($approve
                        ? _('Approved selected agents!')
                        : _('Denied selected agents!')),
                    'title' => $reopen ? _('Allow Again') : ($approve
                        ? _('Agent Approval Success')
                        : _('Agent Denial Success'))
                ]
            );
            $code = HTTPResponseCodes::HTTP_ACCEPTED;
        }
        $this->jsonSend($code, $msg);
    }
    /**
     * The text that an agent action shows for a failure. A refusal (4xx)
     * keeps its own. Any other failure can carry database or helper text, so
     * it goes to the log and the user gets a generic text (#4543). Not the one
     * of the API, which names a field of its answer: the page shows the
     * reference below this text ($.apiErrorText()).
     *
     * @param \RuntimeException $e      what stopped the action
     * @param int               $faults counts the failures that were logged
     *
     * @return string
     */
    private static function _agentFailText(\RuntimeException $e, &$faults)
    {
        $code = (int)$e->getCode();
        if (!$e instanceof \PDOException && $code >= 400 && $code < 500) {
            return $e->getMessage();
        }
        $faults++;
        Problem::logInternal($e, 'agent page');

        // The one server fault whose text the admin needs and may see.
        return \FOG\Agent\Enrollment::NOT_CONFIGURED === $e->getMessage()
            ? _('agent certificate issuance is not configured')
            : Problem::genericText();
    }
    /**
     * The bare half of removeAgentSeatAjax(). FOGPageManager appends the
     * Ajax suffix only after method_exists() passes for the bare name. A
     * request that is not the Ajax call removes nothing and gets a 405.
     *
     * @return void
     */
    public function removeAgentSeat()
    {
        self::methodNotAllowed();
    }
    /**
     * Removes one agent seat of a host. The permission is host.edit: a POST
     * to this sub resolves to it through Authorization::_subToAction().
     *
     * @return void
     */
    public function removeAgentSeatAjax()
    {
        // FOGPageManager::render() runs checkAuthAndCSRF() for every
        // suffixed method, so it is not repeated here.
        header('Content-type: application/json');
        // A GET resolves to host.view, and a seat removal needs host.edit.
        // Only a POST, which the CSRF gate also covers, may remove.
        if (!self::$post) {
            self::methodNotAllowed();
        }
        $hostID = (int)filter_input(INPUT_GET, 'id');
        Route::assertRowsVisible('host', [$hostID]);
        // The OS must be sent, as a string. An empty string names the seat a
        // migration left blank. A missing key, or an array, is refused.
        $os = filter_input(INPUT_POST, 'os');
        if (!is_string($os)) {
            $this->jsonSend(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(['error' => _('os is required'), 'title' => _('Agent Seat Remove Fail')])
            );
        }
        try {
            Seat::remove(
                $hostID,
                $os,
                (string)self::$FOGUser->get('name')
            );
            $code = HTTPResponseCodes::HTTP_SUCCESS;
            $msg = json_encode(
                [
                    'msg' => _('Agent seat removed'),
                    'title' => _('Agent Seat Remove Success')
                ]
            );
        } catch (\RuntimeException $e) {
            $found = 404 === (int)$e->getCode();
            $code = $found
                ? HTTPResponseCodes::HTTP_NOT_FOUND
                : HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
            $msg = json_encode(
                [
                    'error' => $found
                        ? _('That agent seat no longer exists.')
                        : _('The agent seat could not be removed.'),
                    'title' => _('Agent Seat Remove Fail')
                ]
            );
        }
        $this->jsonSend($code, $msg);
    }
    /**
     * Agent enrollment tokens: mint, list, revoke.
     *
     * A token lets a machine enroll without an admin clicking (design 0001
     * agent-based registration: the token goes onto the disk before first
     * boot). It is shown exactly once, in the modal that answers the mint;
     * the list only ever shows name, uses left and expiry.
     *
     * @return void
     */
    public function agentTokens()
    {
        if (false === self::$showhtml) {
            return;
        }
        $this->title = _('Agent Enrollment Tokens');

        $this->headerData = [
            _('Name'),
            _('State'),
            _('Uses left'),
            _('Expires'),
            _('Created by'),
            _('Created')
        ];
        $this->attributes = [
            [],
            [],
            [],
            [],
            [],
            []
        ];

        $buttons = '';
        if (self::mayPost('host', 'deleteAgentTokens')) {
            $buttons .= self::makeButton(
                'revoke',
                _('Revoke selected'),
                'btn btn-danger float-start'
            );
        }
        if (self::mayPost('host', 'createAgentToken')) {
            $buttons .= self::makeButton(
                'mint',
                _('Create token'),
                'btn btn-primary float-end'
            );
        }

        $labelClass = 'col-sm-3 col-form-label';
        $default = self::toDisplay()->modify('+7 days')->format('Y-m-d\\TH:i');
        $fields = [
            self::makeLabel($labelClass, 'tokenName', _('Name'))
            => self::makeInput('form-control', 'tokenName', _('What this token is for'), 'text', 'tokenName', '', true, false, -1, 191),
            self::makeLabel($labelClass, 'tokenUses', _('Uses'))
            => '<div class="input-group">'
            . self::makeInput('form-control', 'tokenUses', '', 'number', 'tokenUses', '1', true, false, -1, -1, 'min="1"' . self::fieldWhen([], [], ['tokenUnlimited' => 'unchecked']))
            . '<div class="input-group-text">'
            . self::makeInput('form-check-input mt-0', 'tokenUnlimited', '', 'checkbox', 'tokenUnlimited', '1')
            . ' <label for="tokenUnlimited" class="ms-1">' . _('Unlimited') . '</label>'
            . '</div></div>',
            self::makeLabel($labelClass, 'tokenExpires', _('Expires'))
            => self::makeInput('form-control', 'tokenExpires', '', 'datetime-local', 'tokenExpires', $default, true)
        ];
        $mintBody = '';
        foreach ($fields as $label => $input) {
            $mintBody .= '<div class="row mb-3">' . $label . '<div class="col-sm-9">' . $input . '</div></div>';
        }
        $mintBody .= '<p class="text-muted mb-0">'
            . _('An expiry is required. The token approves enrollments until it is spent or expires; revoke it here at any time.')
            . '</p>';
        $modalMintBtns = self::makeButton(
            'confirmMintModal',
            _('Create'),
            'btn btn-outline-secondary float-end'
        );
        $modalMintBtns .= self::makeButton(
            'cancelMintModal',
            _('Cancel'),
            'btn btn-outline-secondary float-start',
            'data-bs-dismiss="modal"'
        );
        $mintModal = self::makeModal(
            'mintModal',
            _('Create Enrollment Token'),
            $mintBody,
            $modalMintBtns,
            '',
            'primary'
        );

        // The one time the token is on screen. Nothing on the server can
        // show it again, and the modal says so.
        $showBody = '<p>' . _('Copy it now. It is not stored and cannot be shown again.') . '</p>'
            . '<div class="input-group">'
            . self::makeInput('form-control font-monospace', 'mintedToken', '', 'text', 'mintedToken', '', false, false, -1, -1, 'readonly')
            . self::makeButton('copyMintedToken', _('Copy'), 'btn btn-outline-secondary')
            . '</div>'
            . '<p class="mt-3 mb-0"><code>fog-agent enroll --server &lt;url&gt; --ca &lt;bundle&gt; --token &lt;token&gt;</code></p>'
            // The command above is useless without the agent, and a signed-in
            // admin has no other path to it. The client page has the MSI form.
            . '<p class="mt-2 mb-0"><a href="https://github.com/FOGProject/fog-agent/releases/latest"'
            . ' target="_blank" rel="noopener noreferrer">' . _('Download the FOG Agent') . '</a>'
            . ' &middot; <a href="../management/index.php?node=client">' . _('More install examples') . '</a></p>';
        $showModal = self::makeModal(
            'showTokenModal',
            _('Enrollment Token'),
            $showBody,
            self::makeButton('closeShowTokenModal', _('Done'), 'btn btn-outline-secondary float-end', 'data-bs-dismiss="modal"'),
            '',
            'success'
        );

        $modalRevokeBtns = self::makeButton(
            'confirmRevokeModal',
            _('Revoke'),
            'btn btn-outline-secondary float-end'
        );
        $modalRevokeBtns .= self::makeButton(
            'cancelRevokeModal',
            _('Cancel'),
            'btn btn-outline-secondary float-start',
            'data-bs-dismiss="modal"'
        );
        $revokeModal = self::makeModal(
            'revokeModal',
            _('Revoke Enrollment Tokens'),
            _('A revoked token can never approve an enrollment again.'),
            $modalRevokeBtns,
            '',
            'danger'
        );

        echo self::makeFormTag(
            '',
            'agent-token-form',
            $this->formAction,
            'post',
            'application/x-www-form-urlencoded',
            true
        );
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo $this->title;
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        $this->render(12, 'dataTable', $buttons);
        echo '</div>';
        echo '<div class="card-footer">';
        echo $mintModal;
        echo $showModal;
        echo $revokeModal;
        echo '</div>';
        echo '</div>';
        echo '</form>';
    }
    /**
     * The bare halves of the two ajax handlers below. FOGPageManager
     * appends the Ajax suffix only after method_exists() passes for the
     * bare name, so without these the posts fell through to index() and
     * answered with the host list (found by the first browser run). A
     * plain GET of either sub lands back on the tokens page.
     *
     * @return void
     */
    public function createAgentToken()
    {
        self::redirect('?node=host&sub=agentTokens');
    }
    /**
     * See createAgentToken().
     *
     * @return void
     */
    public function deleteAgentTokens()
    {
        self::redirect('?node=host&sub=agentTokens');
    }
    /**
     * Mints a token from the modal. Named create* so the permission is
     * host.create: a token creates hosts.
     *
     * @return void
     */
    public function createAgentTokenAjax()
    {
        header('Content-type: application/json');
        $uses = filter_input(INPUT_POST, 'tokenUnlimited')
            ? \FOG\Agent\Token::UNLIMITED
            : (int)filter_input(INPUT_POST, 'tokenUses');
        // datetime-local sends 'Y-m-d\TH:i' in the viewer's time zone; mint()
        // wants a space and the storage time zone.
        $expires = trim(str_replace('T', ' ', (string)filter_input(INPUT_POST, 'tokenExpires')));
        if ('' !== $expires) {
            $expires = self::displayToStorage($expires);
        }
        try {
            $minted = \FOG\Agent\Token::mint(
                (string)filter_input(INPUT_POST, 'tokenName'),
                $uses,
                $expires,
                (string)self::$FOGUser->get('name')
            );
            $code = HTTPResponseCodes::HTTP_SUCCESS;
            $msg = json_encode(
                [
                    'msg' => _('Token created. Copy it now.'),
                    'title' => _('Token Create Success'),
                    'token' => $minted['token'],
                    'name' => (string)$minted['row']->get('name')
                ]
            );
        } catch (\RuntimeException $e) {
            $faults = 0;
            $error = self::_agentFailText($e, $faults);
            $code = $faults
                ? HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                : HTTPResponseCodes::HTTP_BAD_REQUEST;
            $msg = json_encode(
                [
                    'error' => $error,
                    'title' => _('Token Create Fail')
                ] + ($faults ? ['code' => 'server.internal', 'instance' => Problem::instance()] : [])
            );
        }
        $this->jsonSend($code, $msg);
    }
    /**
     * Revokes the selected tokens. Named delete* so the permission is
     * host.delete.
     *
     * @return void
     */
    public function deleteAgentTokensAjax()
    {
        header('Content-type: application/json');
        $flags = ['flags' => FILTER_REQUIRE_ARRAY];
        $items = filter_input_array(INPUT_POST, ['tokens' => $flags]);
        $by = (string)self::$FOGUser->get('name');
        $failed = [];
        $faults = 0;
        $done = 0;
        foreach (array_map('intval', (array)($items['tokens'] ?? [])) as $id) {
            try {
                \FOG\Agent\Token::revoke($id, $by);
                $done++;
            } catch (\RuntimeException $e) {
                $failed[] = sprintf('%d: %s', $id, self::_agentFailText($e, $faults));
            }
        }
        if (count($failed)) {
            $code = 0 === $done && count($failed) === $faults
                ? HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                : HTTPResponseCodes::HTTP_BAD_REQUEST;
            $msg = json_encode(
                [
                    'error' => implode('; ', $failed),
                    'title' => _('Token Revoke Fail')
                ] + ($faults ? ['code' => 'server.internal', 'instance' => Problem::instance()] : [])
            );
        } else {
            $code = HTTPResponseCodes::HTTP_SUCCESS;
            $msg = json_encode(['msg' => _('Revoked selected tokens.'), 'title' => _('Token Revoke Success')]);
        }
        $this->jsonSend($code, $msg);
    }
    /**
     * Builds the enforce checkbox together with its explanatory help text.
     *
     * The group page states what this setting actually does in the header of
     * its own "Enforce Hostname | AD Join Reboots" card (groupModules()). The
     * host used to carry the same card on its Service Settings tab, but when
     * the control moved onto the General/Add field lists (9f0e1a3, to line Add
     * and Edit up) the card went with it -- and the description was the only
     * place either page explained the setting. A flat field row has no header
     * to hang that on, so the text rides under the checkbox instead. Keep the
     * wording byte-identical to groupModules() so the two pages say the same
     * thing and share one gettext msgid.
     *
     * @param mixed $enforce Truthy if the box should render checked.
     *
     * @return string
     */
    private function _enforceControl($enforce)
    {
        return self::makeInput(
            '',
            'enforce',
            '',
            'checkbox',
            'enforce',
            '',
            false,
            false,
            -1,
            -1,
            ($enforce ? 'checked' : '') . self::fogField('enforce')
        )
        . '<p class="form-text help-block-tight">'
        . _(
            'This tells the client to force reboots for host name '
            . 'changing and AD Joining.'
        )
        . '</p>'
        . '<p class="form-text help-block-tight">'
        . _(
            'If disabled, the client will not make changes until all users '
            . 'are logged off'
        )
        . '</p>';
    }
    /**
     * Creates a new host.
     *
     * @return void
     */
    public function add()
    {
        $this->title = _('Create New Host');
        // Check all the post fields if they've already been set.
        $host = filter_input(INPUT_POST, 'host');
        $mac = filter_input(INPUT_POST, 'mac');
        // The Create host button of the DHCP Leases page opens this page with
        // host and mac in the URL. Used only when the POST value is empty.
        // Passed on raw: makeInput() escapes it, so escaping here would do it
        // twice.
        $givenHost = self::requestParam('host');
        if (empty($host) && is_string($givenHost)) {
            $host = $givenHost;
        }
        $givenMac = self::requestParam('mac');
        if (empty($mac) && is_string($givenMac)) {
            $mac = $givenMac;
        }
        $description = filter_input(INPUT_POST, 'description');
        $key = filter_input(INPUT_POST, 'key');
        $image = filter_input(INPUT_POST, 'image');
        $kernel = filter_input(INPUT_POST, 'kernel');
        $args = filter_input(INPUT_POST, 'args');
        $init = filter_input(INPUT_POST, 'init');
        $dev = filter_input(INPUT_POST, 'dev');
        $domain = filter_input(INPUT_POST, 'domain');
        $domainname = filter_input(INPUT_POST, 'domainname');
        $ou = filter_input(INPUT_POST, 'ou');
        $domainuser = filter_input(INPUT_POST, 'domainuser');
        $domainpassword = filter_input(INPUT_POST, 'domainpassword');
        $enforce = isset($_POST['enforce']) ?: self::getSetting(
            'FOG_ENFORCE_HOST_CHANGES'
        );
        $imageSelector = (new ImageManager())
            ->buildSelectBox($image, '', 'id');

        $labelClass = 'col-sm-3 col-form-label';

        $fields = [
            self::makeLabel(
                $labelClass,
                'host',
                _('Host Name')
            ) => self::makeInput(
                'form-control hostname-input',
                'host',
                _('Host Name'),
                'text',
                'host',
                $host,
                true,
                false,
                -1,
                15
            ),
            self::makeLabel(
                $labelClass,
                'mac',
                _('MAC Address')
            ) => self::makeInput(
                'form-control hostmac-input',
                'mac',
                '00:00:00:00:00:00',
                'text',
                'mac',
                $mac,
                true,
                false,
                -1,
                17,
                'exactlength="12"'
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Host Description')
            ) => self::makeTextarea(
                'form-control hostdescription-input',
                'description',
                _('Host Description'),
                'description',
                $description
            ),
            self::makeLabel(
                $labelClass,
                'key',
                _('Host Product Key')
            ) => self::makeInput(
                'form-control hostkey-input',
                'key',
                'ABCDE-FGHIJ-KLMNO-PQRST-UVWXY',
                'text',
                'key',
                $key,
                false,
                false,
                -1,
                29,
                'exactlength="25"'
            ),
            self::makeLabel(
                $labelClass,
                'image',
                _('Host Image')
            ) => $imageSelector,
            self::makeLabel(
                $labelClass,
                'sitescope',
                _('Site scope')
            ) => self::_siteScopeSelect(filter_input(INPUT_POST, 'sitescope')),
            self::makeLabel(
                $labelClass,
                'kernel',
                _('Host Kernel')
            ) => self::kernelFileSelect(
                'kernel',
                $kernel,
                'kernel',
                'form-control hostkernel-input',
                '',
                _('Use the default kernel')
            ),
            self::makeLabel(
                $labelClass,
                'args',
                _('Host Kernel Arguments')
            ) => self::makeInput(
                'form-control hostargs-input',
                'args',
                'debug acpi=off',
                'text',
                'args',
                $args
            ),
            self::makeLabel(
                $labelClass,
                'init',
                _('Host Init')
            ) => self::kernelFileSelect(
                'init',
                $init,
                'init',
                'form-control hostinit-input',
                '',
                _('Use the default init')
            ),
            self::makeLabel(
                $labelClass,
                'dev',
                _('Host Primary Disk')
            ) => self::makeInput(
                'form-control hostdev-input',
                'dev',
                '/dev/md0',
                'text',
                'dev',
                $dev
            ),
            self::makeLabel(
                $labelClass,
                'enforce',
                _('Enforce Hostname | AD Join Reboots')
            ) => $this->_enforceControl($enforce),
            self::makeLabel(
                $labelClass,
                'bootTypeExit',
                _('Host BIOS Exit Type')
            ) => $this->exitNorm,
            self::makeLabel(
                $labelClass,
                'efiBootTypeExit',
                _('Host EFI Exit Type')
            ) => $this->exitEfi
        ] + $this->_createInventoryFields();
        $fields = self::fastmerge($fields, self::_hostSiteField($labelClass));

        $buttons = self::makeButton(
            'send',
            _('Create'),
            'btn btn-primary float-end'
        );

        self::$HookManager->processEvent(
            'HOST_ADD_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'Host' => new Host()
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);

        $fieldads = $this->adFieldsToDisplay(
            $domain,
            $domainname,
            $ou,
            $domainuser,
            $domainpassword,
            false,
            true
        );

        self::$HookManager->processEvent(
            'HOST_ADD_AD_FIELDS',
            [
                'fields' => &$fieldads,
                'Host' => new Host()
            ]
        );
        $renderedad = self::formFields($fieldads);
        unset($fieldads);

        $this->renderCreateForm(
            'host',
            [
                [_('Create New Host'), $rendered],
                [_('Active Directory'), $renderedad]
            ],
            $buttons
        );
    }
    /**
     * Creates a new host.
     *
     * @return void
     */
    public function addModal()
    {
        $this->renderAddModalForm(
            'host',
            'HOST_ADD_FIELDS',
            'Host',
            null,
            'application/x-www-form-urlencoded',
            function () {
                $domain = filter_input(INPUT_POST, 'domain');
                $domainname = filter_input(INPUT_POST, 'domainname');
                $ou = filter_input(INPUT_POST, 'ou');
                $domainuser = filter_input(INPUT_POST, 'domainuser');
                $domainpassword = filter_input(INPUT_POST, 'domainpassword');

                $fieldads = $this->adFieldsToDisplay(
                    $domain,
                    $domainname,
                    $ou,
                    $domainuser,
                    $domainpassword,
                    false,
                    true
                );
                self::$HookManager->processEvent(
                    'HOST_ADD_AD_FIELDS',
                    [
                        'fields' => &$fieldads,
                        'Host' => new Host()
                    ]
                );
                $renderedad = self::formFields($fieldads);
                unset($fieldads);

                return '<hr/>'
                    . '<h4 class="mt-2 mb-3">'
                    . _('Active Directory')
                    . '</h4>'
                    . $renderedad;
            }
        );
    }
    /**
     * Builds the create-host form fields (main section, sans AD).
     *
     * @return array
     */
    protected function _addFields()
    {
        // Check all the post fields if they've already been set.
        $host = filter_input(INPUT_POST, 'host');
        $mac = filter_input(INPUT_POST, 'mac');
        $description = filter_input(INPUT_POST, 'description');
        $key = filter_input(INPUT_POST, 'key');
        $image = filter_input(INPUT_POST, 'image');
        $kernel = filter_input(INPUT_POST, 'kernel');
        $args = filter_input(INPUT_POST, 'args');
        $init = filter_input(INPUT_POST, 'init');
        $dev = filter_input(INPUT_POST, 'dev');
        $enforce = isset($_POST['enforce']) ?: self::getSetting(
            'FOG_ENFORCE_HOST_CHANGES'
        );
        $imageSelector = (new ImageManager())
            ->buildSelectBox($image, '', 'id');

        $labelClass = 'col-sm-3 col-form-label';

        $fields = [
            self::makeLabel(
                $labelClass,
                'host',
                _('Host Name')
            ) => self::makeInput(
                'form-control hostname-input',
                'host',
                _('Host Name'),
                'text',
                'host',
                $host,
                true,
                false,
                -1,
                15
            ),
            self::makeLabel(
                $labelClass,
                'mac',
                _('MAC Address')
            ) => self::makeInput(
                'form-control hostmac-input',
                'mac',
                '00:00:00:00:00:00',
                'text',
                'mac',
                $mac,
                true,
                false,
                -1,
                17,
                'exactlength="12"'
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Host Description')
            ) => self::makeTextarea(
                'form-control hostdescription-input',
                'description',
                _('Host Description'),
                'description',
                $description
            ),
            self::makeLabel(
                $labelClass,
                'key',
                _('Host Product Key')
            ) => self::makeInput(
                'form-control hostkey-input',
                'key',
                'ABCDE-FGHIJ-KLMNO-PQRST-UVWXY',
                'text',
                'key',
                $key,
                false,
                false,
                -1,
                29,
                'exactlength="25"'
            ),
            self::makeLabel(
                $labelClass,
                'image',
                _('Host Image')
            ) => $imageSelector,
            self::makeLabel(
                $labelClass,
                'sitescope',
                _('Site scope')
            ) => self::_siteScopeSelect(filter_input(INPUT_POST, 'sitescope')),
            self::makeLabel(
                $labelClass,
                'kernel',
                _('Host Kernel')
            ) => self::kernelFileSelect(
                'kernel',
                $kernel,
                'kernel',
                'form-control hostkernel-input',
                '',
                _('Use the default kernel')
            ),
            self::makeLabel(
                $labelClass,
                'args',
                _('Host Kernel Arguments')
            ) => self::makeInput(
                'form-control hostargs-input',
                'args',
                'debug acpi=off',
                'text',
                'args',
                $args
            ),
            self::makeLabel(
                $labelClass,
                'init',
                _('Host Init')
            ) => self::kernelFileSelect(
                'init',
                $init,
                'init',
                'form-control hostinit-input',
                '',
                _('Use the default init')
            ),
            self::makeLabel(
                $labelClass,
                'dev',
                _('Host Primary Disk')
            ) => self::makeInput(
                'form-control hostdev-input',
                'dev',
                '/dev/md0',
                'text',
                'dev',
                $dev
            ),
            self::makeLabel(
                $labelClass,
                'enforce',
                _('Enforce Hostname | AD Join Reboots')
            ) => $this->_enforceControl($enforce),
            self::makeLabel(
                $labelClass,
                'bootTypeExit',
                _('Host BIOS Exit Type')
            ) => $this->exitNorm,
            self::makeLabel(
                $labelClass,
                'efiBootTypeExit',
                _('Host EFI Exit Type')
            ) => $this->exitEfi
        ] + $this->_createInventoryFields();

        return self::fastmerge($fields, self::_hostSiteField($labelClass));
    }
    /**
     * The Site field of the two create forms (#3414). Nothing on a server
     * with no sites: siteAddField() selects the catch-all there, and a new
     * host was in no site.
     *
     * @param string $labelClass the form's label class
     *
     * @return array fields fragment to merge onto the create form
     */
    private static function _hostSiteField($labelClass)
    {
        return SiteScope::sitesInUse() ? self::siteAddField($labelClass) : [];
    }
    /**
     * Handles the forum submission process.
     *
     * @return void
     */
    public function addPost()
    {
        $this->handleAddPost(
            'Host',
            'HOST_ADD',
            _('Host added!'),
            _('Host Create Success'),
            _('Host Create Fail'),
            function (&$serverFault) {
                $host = trim(
                    (string)filter_input(INPUT_POST, 'host')
                );
                $mac = trim(
                    (string)filter_input(INPUT_POST, 'mac')
                );
                $description = trim(
                    (string)filter_input(INPUT_POST, 'description')
                );
                $password = trim(
                    (string)filter_input(INPUT_POST, 'domainpassword')
                );
                $useAD = (int)isset($_POST['domain']);
                $domain = trim(
                    (string)filter_input(INPUT_POST, 'domainname')
                );
                $ou = trim(
                    (string)filter_input(INPUT_POST, 'ou')
                );
                $user = trim(
                    (string)filter_input(INPUT_POST, 'domainuser')
                );
                $pass = $password;
                $key = trim(
                    (string)filter_input(INPUT_POST, 'key')
                );
                $productKey = self::productKeyResolve($key, '');
                $enforce = filter_has_var(INPUT_POST, 'enforce') ? 1 : 0;
                $image = (int)filter_input(INPUT_POST, 'image');
                // The id comes from the browser: checked like the image page.
                WimEdition::requirePageMayGive($image);
                $kernel = trim(
                    (string)filter_input(INPUT_POST, 'kernel')
                );
                $kernelArgs = trim(
                    (string)filter_input(INPUT_POST, 'args')
                );
                $kernelDevice = trim(
                    (string)filter_input(INPUT_POST, 'dev')
                );
                $init = trim(
                    (string)filter_input(INPUT_POST, 'init')
                );
                $bootTypeExit = trim(
                    (string)filter_input(INPUT_POST, 'bootTypeExit')
                );
                $efiBootTypeExit = trim(
                    (string)filter_input(INPUT_POST, 'efiBootTypeExit')
                );

                $exists = (new HostManager())
                    ->exists($host);
                if ($exists) {
                    throw new \Exception(
                        _('A host already exists with this name!')
                    );
                }
                $MAC = new MACAddress($mac);
                if (!$MAC->isValid()) {
                    throw new \Exception(_('MAC Format is invalid'));
                }
                (new HostManager())->getHostByMacAddresses(
                    $MAC->__toString()
                );
                if (self::$Host->isMaintenanceOnly()) {
                    // The text of the PXE registration. It names no host.
                    throw new \Exception(
                        _('This computer is reserved for firmware maintenance. Register it when the reservation ends.')
                    );
                }
                if (self::$Host->isValid()) {
                    throw new \Exception(
                        sprintf(
                            '%s: %s',
                            _('A host with this mac already exists with name'),
                            self::$Host->get('name')
                        )
                    );
                }
                // Before the insert, so a refused post creates nothing.
                $this->assertPostedSiteAllowed('host');
                try {
                    self::$Host->addPriMAC($MAC);
                } catch (DuplicateKey $e) {
                    // The lookup above does not see a MAC that waits for
                    // approval on another host. The text is the one that
                    // savePlainInsert() gives for a taken value.
                    throw new \Exception(_('Add host failed!') . ' ' . $e->sentence());
                }
                // The hardware model and Other Tags of the form (#3205).
                // A model chosen here is a manual choice. Nothing is set when
                // the fields are empty or Automatic.
                list($other1, $other2) = $this->_applyCreateInventory(
                    self::$Host
                );
                self::$Host
                    ->set('name', $host)
                    ->set('description', $description)
                    ->set('imageID', $image)
                    ->set('kernel', $kernel)
                    ->set('kernelArgs', $kernelArgs)
                    ->set('kernelDevice', $kernelDevice)
                    ->set('init', $init)
                    ->set('biosexit', $bootTypeExit)
                    ->set('efiexit', $efiBootTypeExit)
                    ->set('productKey', $productKey)
                    ->set('enforce', $enforce)
                    // save() refuses a scope that does not exist.
                    ->set('siteScopeID', trim((string)filter_input(INPUT_POST, 'sitescope')))
                    // A MAC that another request stores first stays with its
                    // host (#4508).
                    ->keepMacOwners()
                    ->setAD(
                        $useAD,
                        $domain,
                        $ou,
                        $user,
                        $pass,
                        true,
                        true,
                        $productKey
                    );
                $this->saveNewWithSite('host', self::$Host, _('Add host failed!'));
                $this->_saveCreateTags(self::$Host, $other1, $other2);
                return self::$Host;
            }
        );
    }
    /**
     * Displays the host general tab.
     *
     * @return void
     */
    public function hostGeneral()
    {
        $image = (
            filter_input(INPUT_POST, 'image') ?:
            ($this->obj->get('imageID') ?: '')
        );
        $imageSelector = (new ImageManager())
            ->buildSelectBox(
                $image,
                '',
                'name',
                '',
                false,
                'id',
                '',
                self::fogField('imageID')
            );
        $archID = (
            filter_input(INPUT_POST, 'archID') ?:
            ($this->obj->get('archID') ?: '')
        );
        $archSelector = self::hostArchSelector(
            $archID,
            'archID',
            '',
            self::fogField('archID')
        );
        // The site scope pin (#2959). Not named `site`: the host page has
        // its own Sites tab for access control.
        $siteScope = (
            filter_input(INPUT_POST, 'sitescope') ?:
            ($this->obj->get('siteScopeID') ?: '')
        );
        $siteScopeSelector = self::_siteScopeSelect(
            $siteScope,
            'sitescope',
            'sitescope',
            self::fogField('siteScopeID')
        );
        // Either use the passed in or get the objects info.
        $host = (
            filter_input(INPUT_POST, 'host') ?:
            ($this->obj->get('name') ?: '')
        );
        $description = (
            filter_input(INPUT_POST, 'description') ?:
            ($this->obj->get('description') ?: '')
        );
        $productKey = (
            filter_input(INPUT_POST, 'key') ?:
            ($this->obj->get('productKey') ?: '')
        );
        // One decoder for every stored shape (#2831).
        $productKey = self::decodeStoredText($productKey);
        $key = self::productKeyMask($productKey);
        $kernel = (
            filter_input(INPUT_POST, 'kernel') ?:
            ($this->obj->get('kernel') ?: '')
        );
        $args = (
            filter_input(INPUT_POST, 'args') ?:
            ($this->obj->get('kernelArgs') ?: '')
        );
        $init = (
            filter_input(INPUT_POST, 'init') ?:
            ($this->obj->get('init') ?: '')
        );
        $dev = (
            filter_input(INPUT_POST, 'dev') ?:
            ($this->obj->get('kernelDevice') ?: '')
        );
        // The per-host override from schema step 434; empty follows the
        // global setting. Read the same way as every other editable field
        // on this form -- a rejected POST is echoed back, not lost.
        $agentDesiredVersion = (
            filter_input(INPUT_POST, 'agentdesiredversion') ?:
            ($this->obj->get('agentDesiredVersion') ?: '')
        );
        // The update ring from schema 438. Not read with ?: like the field
        // above, because ring 0 is the string '0', and ?: would show ring 0
        // as blank, which means the last ring.
        $agentUpdateRing = (
            filter_has_var(INPUT_POST, 'agentupdatering') ?
            (string)filter_input(INPUT_POST, 'agentupdatering') :
            (string)$this->obj->get('agentUpdateRing')
        );
        $enforce = (int)filter_input(INPUT_POST, 'enforce')
            ?: $this->obj->get('enforce');
        // Server-owned, never posted back -- see the disabled inputs below.
        // Deliberately NOT read from INPUT_POST like every other value here:
        // these two are written by the ping service and by the client
        // check-in, so the object is the only source that can be right.
        $lastPing = self::dateOrNever(
            $this->obj->get('lastping'),
            'hosts',
            'hostLastPing'
        );
        // Say WHICH probe reached it, when the row knows. A timestamp with
        // no method answers "was it up" and leaves "is the service on
        // PINGHOSTPORT running" unanswered, which is the next question
        // anyone asks. Rows written before schema 356 have no method and
        // show the bare timestamp, which is all that is known about them.
        $pingMethod = strtolower((string)$this->obj->get('pingmethod'));
        if (_('Never') !== $lastPing && $pingMethod) {
            $lastPing = sprintf(
                '%s (%s)',
                $lastPing,
                // Protocol name, not translated.
                strtoupper($pingMethod)
            );
        }
        // The fog-agent's poll heartbeat, written by Route::agentPoll() on
        // every poll.
        //
        // This REPLACED "Last Client Check-In" (hostLastCheckin), which the
        // legacy FOG Client wrote and which this form showed instead. On a
        // host running the agent that field read "Never" -- or, worse, a
        // real date from months ago -- for a machine that had checked in a
        // minute earlier, because the two clients write different columns
        // and the page only ever rendered the old one. The agent replaces
        // the legacy client, so the form shows the agent's clock.
        // hostLastCheckin itself is untouched: the legacy client still
        // writes it, and the host list still has a column for it.
        $agentCheckin = self::dateOrNever(
            $this->obj->get('agentCheckin'),
            'hosts',
            'hostAgentCheckin'
        );
        // One line per agent seat (fog-agent#53). The fields above are the
        // mirror of the seat that wrote last; a dual-boot host has one seat
        // per OS and each has its own version, check-in and certificate.
        $agentSeats = [];
        $hostSeats = Seat::forHost((int)$this->obj->get('id'));
        foreach ($hostSeats as $seat) {
            $agentSeats[] = sprintf(
                '%s | %s: %s | %s: %s | %s: %s',
                ('' !== $seat['os'] ? $seat['os'] : _('unknown')),
                _('Version'),
                ('' !== $seat['version'] ? $seat['version'] : _('Never')),
                _('Last Check-In'),
                self::dateOrNever($seat['checkin'], 'hostAgents', 'haCheckin'),
                _('Certificate Expires'),
                self::dateOrNever($seat['notAfter'], 'hostAgents', 'haNotAfter')
            );
        }
        // One Remove button per seat, for a user who may edit the host. The
        // click opens a confirm modal (built below); the JS posts the OS to
        // removeAgentSeat. Only the REST route and that sub remove a seat,
        // and both require host.edit.
        $seatRemove = '';
        if (Authorization::can('host.edit') && count($hostSeats)) {
            $seatRemove = '<ul class="list-unstyled mt-2 mb-0" id="agent-seat-list">';
            foreach ($hostSeats as $seat) {
                $seatName = '' !== $seat['os'] ? $seat['os'] : _('unknown OS');
                $seatRemove .= '<li class="mb-1 clearfix">'
                    . '<button type="button" '
                    . 'class="btn btn-danger btn-sm float-start agent-seat-remove" '
                    . 'data-os="' . \Initiator::e($seat['os']) . '" '
                    . 'data-name="' . \Initiator::e($seatName) . '">'
                    . \Initiator::e(sprintf(_('Remove %s seat'), $seatName))
                    . '</button></li>';
            }
            $seatRemove .= '</ul>';
        }
        // Two or more seats and none on Windows: no seat owns the directory,
        // so the host gets no join, rename or rejoin. Say so on the page.
        // Only worth saying when the host wants directory membership.
        if ($this->obj->get('useAD')
            && count($hostSeats) > 1
            && null === Seat::directorySeatOf($hostSeats)
        ) {
            $agentSeats[] = _('More than one non-Windows agent seat; no seat owns the directory.');
        }
        // The Secure Boot ledger's two halves, prepared very differently on
        // purpose (schema steps 376 and 377).
        //
        // The reported state is server-owned in the same sense lastping is:
        // it is what the machine said on its last PXE boot, so the object is
        // the only source that can be right and INPUT_POST is never consulted.
        // Rendered with its "as of" stamp beside it, because an unqualified
        // "Secure Boot ON" invites the reader to treat a report from eight
        // months ago as current.
        $sbState = SecureBootState::label($this->obj->get('sbstate'));
        $sbStateTime = self::dateOrNever(
            $this->obj->get('sbstatetime'),
            'hosts',
            'hostSbStateTime'
        );
        if (_('Never') !== $sbStateTime) {
            $sbState = sprintf(
                /* translators: 1: a Secure Boot state, 2: a date and time */
                _('%1$s (as of %2$s)'),
                $sbState,
                $sbStateTime
            );
        }
        // The enrollment record IS posted back -- a technician who enrolled
        // from a USB stick is the only source for it and has to be able to
        // type it. filter_input first, object second, exactly like every
        // other editable value on this form.
        $sbEnrolled = (string)filter_input(INPUT_POST, 'sbenrolled');
        if ('' === $sbEnrolled && $this->obj->get('sbenrolled')) {
            $sbEnrolled = self::toDisplayStored($this->obj->get('sbenrolled'))
                ->format('Y-m-d H:i:s');
        }
        // Not through dateOrNever(), because this one round-trips: whatever
        // is shown is what posts back and is written to a DATETIME column, and
        // "Never" is not a date. An empty box is how "not enrolled" is both
        // displayed and cleared.
        //
        // But in the VIEWER's zone, through the same toDisplayStored()
        // dateOrNever() uses, because the save reads what comes back in the
        // viewer's zone (sbEnrolledResolve()). It was shown raw -- the storage
        // zone -- so every Update by a viewer with a zone preference moved the
        // date by the difference between the two zones.
        //
        // Deliberately carrying no zero-date guard. hostSbEnrolled is
        // NULL-able from birth (schema step 377), so the zero date is not a
        // value it can hold -- that guard belongs to columns that predate the
        // NULL convention, and writing one here would put a 0000-00-00
        // literal back into the page layer that
        // tests/date-columns-nullable.test.php exists to keep out. NULL
        // arrives as '' and skips the conversion.
        //
        // A value straight off a rejected POST is echoed back unchanged and
        // deliberately: the administrator needs to see what they typed in
        // order to fix it. makeInput() escapes it.
        $sbEnrollVia = (
            filter_input(INPUT_POST, 'sbenrollvia') ?:
            ($this->obj->get('sbenrollvia') ?: '')
        );
        $sbEnrollCert = (
            filter_input(INPUT_POST, 'sbenrollcert') ?:
            ($this->obj->get('sbenrollcert') ?: '')
        );
        // The comparison this column exists for, made rather than left to
        // the reader. Storing a fingerprint and rendering it next to nothing
        // asks an administrator to check 95 hex characters against a
        // different page by eye, which is not an answer -- it is the raw
        // material for one, and ADR 0029 decision 5 says the question is
        // "does this machine trust what I serve today".
        //
        // Computed from the STORED value, never from INPUT_POST: a rejected
        // post re-renders whatever was typed, and running the comparison on
        // that would report the freshness of a value the database does not
        // hold. Empty when there is nothing to compare -- see
        // enrollmentFreshness() for why that is not the same as stale.
        $sbEnrollFresh = SecureBootState::freshnessLabel(
            SecureBootState::enrollmentFreshness(
                $this->obj->get('sbenrollcert')
            )
        );
        // mok-pending is a started enrollment that nothing confirmed: the PXE
        // menu item writes it before it chains MokManager (#1869). Say how to
        // confirm it, from the stored value for the same reason as above.
        if ('mok-pending' === (string)$this->obj->get('sbenrollvia')) {
            $sbEnrollFresh = trim(
                _(
                    'Not confirmed. MokManager was opened for this '
                    . 'certificate, and nothing reported the result. Run the '
                    . 'Enroll Secure Boot task to verify it, or set Enrolled '
                    . 'Via to mok after you confirm it.'
                ) . ' ' . $sbEnrollFresh
            );
        }

        $labelClass = 'col-sm-3 col-form-label';

        $fields = [
            self::makeLabel(
                $labelClass,
                'host',
                _('Host Name')
            ) => self::makeInput(
                'form-control hostname-input',
                'host',
                _('Host Name'),
                'text',
                'host',
                $host,
                true,
                false,
                -1,
                15,
                self::fogField('name')
            ),
            self::makeLabel(
                $labelClass,
                'description',
                _('Host Description')
            ) => self::makeTextarea(
                'form-control hostdescription-input',
                'description',
                _('Host Description'),
                'description',
                $description,
                false,
                false,
                self::fogField('description')
            ),
            // Architecture. Normally OBSERVED, not chosen:
            // IpxeBootMenu::_recordHostArch() writes it from what the machine
            // itself reported on its last PXE boot, and will overwrite
            // anything set here on the next one. That precedence is right --
            // the machine is a better witness than a person -- but it leaves
            // a gap this picker fills: a host registered through the client,
            // or imaged from USB, may never PXE boot into a FOG menu at all,
            // and until it does the deploy refusal has nothing to work with.
            //
            // Edit page only. A host being created has neither booted nor got
            // anything worth guessing, so the add form and its modal leave it
            // out rather than inviting a guess at creation time.
            self::makeLabel(
                $labelClass,
                'archID',
                _('Architecture')
            ) => $archSelector,
            self::makeLabel(
                $labelClass,
                'key',
                _('Host Product Key')
            ) => self::makeInput(
                'form-control hostkey-input',
                'key',
                'ABCDE-FGHIJ-KLMNO-PQRST-UVWXY',
                'text',
                'key',
                $key,
                false,
                false,
                -1,
                29,
                'exactlength="25"' . self::fogNoField()
            ),
            self::makeLabel(
                $labelClass,
                'image',
                _('Host Image')
            ) => $imageSelector,
            self::makeLabel(
                $labelClass,
                'sitescope',
                _('Site scope')
            ) => $siteScopeSelector,
            self::makeLabel(
                $labelClass,
                'kernel',
                _('Host Kernel')
            ) => self::kernelFileSelect(
                'kernel',
                $kernel,
                'kernel',
                'form-control hostkernel-input',
                '',
                _('Use the default kernel'),
                self::fogField('kernel')
            ),
            self::makeLabel(
                $labelClass,
                'args',
                _('Host Kernel Arguments')
            ) => self::makeInput(
                'form-control hostargs-input',
                'args',
                'debug acpi=off',
                'text',
                'args',
                $args,
                false,
                false,
                -1,
                -1,
                self::fogField('kernelArgs')
            ),
            self::makeLabel(
                $labelClass,
                'init',
                _('Host Init')
            ) => self::kernelFileSelect(
                'init',
                $init,
                'init',
                'form-control hostinit-input',
                '',
                _('Use the default init'),
                self::fogField('init')
            ),
            self::makeLabel(
                $labelClass,
                'dev',
                _('Host Primary Disk')
            ) => self::makeInput(
                'form-control hostdev-input',
                'dev',
                '/dev/md0',
                'text',
                'dev',
                $dev,
                false,
                false,
                -1,
                -1,
                self::fogField('kernelDevice')
            ),
            self::makeLabel(
                $labelClass,
                'enforce',
                _('Enforce Hostname | AD Join Reboots')
            ) => $this->_enforceControl($enforce),
            self::makeLabel(
                $labelClass,
                'bootTypeExit',
                _('Host BIOS Exit Type')
            ) => $this->exitNorm,
            self::makeLabel(
                $labelClass,
                'efiBootTypeExit',
                _('Host EFI Exit Type')
            ) => $this->exitEfi,
            // The two halves of "when was this host last seen" (schema step
            // 353). Both are disabled rather than merely readonly: a disabled
            // input is not submitted at all, so nothing server-owned can ride
            // back in on this form's POST even if a future hook were to start
            // mass-assigning it. A readonly input still posts its value.
            self::makeLabel(
                $labelClass,
                'lastping',
                _('Last Successful Ping')
            ) => self::makeInput(
                'form-control hostlastping-input',
                'lastping',
                '',
                'text',
                'lastping',
                $lastPing,
                false,
                false,
                -1,
                -1,
                self::fogNoField(),
                true,
                true
            ),
            // OBSERVED, and disabled for the same reason as the rest of this
            // group: it is a record of when a machine spoke, not a claim
            // anyone may make on its behalf.
            self::makeLabel(
                $labelClass,
                'agentcheckin',
                _('Last Agent Check-In')
            ) => self::makeInput(
                'form-control hostagentcheckin-input',
                'agentcheckin',
                '',
                'text',
                'agentcheckin',
                $agentCheckin,
                false,
                false,
                -1,
                -1,
                self::fogNoField(),
                true,
                true
            ),
            // EDITABLE, unlike the OBSERVED fields around it -- this is the
            // per-host override from schema step 434, and it sits next to
            // Last Agent Check-In because that is where an admin will look
            // to see whether the fleet's actual agentVersion has caught up
            // with what was set here. Empty means "follow the global
            // setting" rather than "pin to nothing".
            self::makeLabel(
                $labelClass,
                'agentdesiredversion',
                _('Desired Agent Version')
            ) => self::makeInput(
                'form-control hostagentdesiredversion-input',
                'agentdesiredversion',
                '0.2.0',
                'text',
                'agentdesiredversion',
                $agentDesiredVersion,
                false,
                false,
                -1,
                -1,
                self::fogField('agentDesiredVersion')
            ),
            // OBSERVED -- disabled, and deliberately the field directly
            // under the one it answers. Whoever has just typed a version
            // into Desired Agent Version is asking exactly one question
            // afterward -- did it take -- and this is the answer, without
            // a trip back to the host list (schema 435, design 0015
            // section 12). Blank means nothing has been asked of this host.
            self::makeLabel(
                $labelClass,
                'agentupdatestate',
                _('Agent Update State')
            ) => self::makeInput(
                'form-control hostagentupdatestate-input',
                'agentupdatestate',
                '',
                'text',
                'agentupdatestate',
                (string)$this->obj->get('agentUpdateState'),
                false,
                false,
                -1,
                -1,
                self::fogNoField(),
                true,
                true
            ),
            // OBSERVED, disabled like the fields around it: the host's
            // agent seats, one per OS (schema 466).
            self::makeLabel(
                $labelClass,
                'agentseats',
                _('Agent Seats')
            ) => self::makeTextarea(
                'form-control hostagentseats-input',
                'agentseats',
                _('No agent'),
                'agentseats',
                implode("\n", $agentSeats),
                false,
                false,
                self::fogNoField(),
                true,
                true
            ) . $seatRemove,
            // EDITABLE. The host's ring for FOG_AGENT_UPDATE_MODE Latest
            // (schema 438): 0 updates first, blank is the last ring. After
            // the state field, not between it and Desired Agent Version,
            // which it answers.
            self::makeLabel(
                $labelClass,
                'agentupdatering',
                _('Agent Update Ring')
            ) => self::makeInput(
                'form-control hostagentupdatering-input',
                'agentupdatering',
                _('Last ring'),
                'text',
                'agentupdatering',
                $agentUpdateRing,
                false,
                false,
                -1,
                -1,
                self::fogField('agentUpdateRing')
            ),
            // OBSERVED -- disabled, for the same reason and in the same way
            // as the two above. This is the field ADR 0029's hard constraint
            // is about: it is a report of what a machine said, not a claim
            // anyone is entitled to make, so there is no editable rendering
            // of it anywhere. Route::$serverOwnedFields refuses it over the
            // API too, because a rule enforced by one form is a rule that
            // holds until someone adds a second writer.
            self::makeLabel(
                $labelClass,
                'sbstate',
                _('Secure Boot (reported)')
            ) => self::makeInput(
                'form-control hostsbstate-input',
                'sbstate',
                '',
                'text',
                'sbstate',
                $sbState,
                false,
                false,
                -1,
                -1,
                self::fogNoField(),
                true,
                true
            ),
            // ASSERTED -- editable, and the three below are one record.
            //
            // The enrollment task and registration can write these fields.
            // A technician can also record a manual enrollment here. Keep
            // this record separate from the boot observation above.
            self::makeLabel(
                $labelClass,
                'sbenrolled',
                _('Secure Boot Enrolled')
            ) => self::makeInput(
                'form-control hostsbenrolled-input',
                'sbenrolled',
                'YYYY-MM-DD HH:MM:SS',
                'text',
                'sbenrolled',
                $sbEnrolled,
                false,
                false,
                -1,
                -1,
                self::fogField('sbenrolled')
            ),
            self::makeLabel(
                $labelClass,
                'sbenrollvia',
                _('Enrolled Via')
            ) => self::makeInput(
                'form-control hostsbenrollvia-input',
                'sbenrollvia',
                'db, trusted, mok, mok-pending, registration, manual',
                'text',
                'sbenrollvia',
                $sbEnrollVia,
                false,
                false,
                -1,
                -1,
                self::fogField('sbenrollvia')
            ),
            // The certificate that was enrolled, not merely the date. This
            // is the field that answers the question an admin actually has:
            // an enrollment date alone says nothing once the certificate has
            // rotated, and FOG has PKI zones, a multi-server CA and certs
            // that expire. Compare it against the SHA-256 on the Secure Boot
            // configuration page -- the two are computed identically, so the
            // check is string equality.
            self::makeLabel(
                $labelClass,
                'sbenrollcert',
                _('Enrolled Certificate (SHA-256)')
            ) => self::makeInput(
                'form-control hostsbenrollcert-input',
                'sbenrollcert',
                _('unrecorded'),
                'text',
                'sbenrollcert',
                $sbEnrollCert,
                false,
                false,
                -1,
                -1,
                self::fogField('sbenrollcert')
            )
        ];
        // Appended rather than written into the literal above, because it is
        // only rendered when it has something to say. A disabled, empty
        // "Certificate Status" box on every host in a fleet that has never
        // enrolled anything is noise, and a field that is blank almost
        // everywhere trains people to skip the one place it is not.
        //
        // Disabled AND read-only, the same pair the reported state uses: a
        // disabled input is not submitted at all, so this cannot become a
        // second writer for a value that is derived rather than stored.
        if ('' !== $sbEnrollFresh) {
            $fields[
                self::makeLabel(
                    $labelClass,
                    'sbenrollfresh',
                    _('Certificate Status')
                )
            ] = self::makeInput(
                'form-control hostsbenrollfresh-input',
                'sbenrollfresh',
                '',
                'text',
                'sbenrollfresh',
                $sbEnrollFresh,
                false,
                false,
                -1,
                -1,
                self::fogNoField(),
                true,
                true
            );
        }
        // Shown only for a bound host (#3680). The Remote FOG Servers page
        // releases it, so this line has no control.
        $source = Authorization::can('remoteserver.view')
            ? PeerExportOrigin::sourceOf((int)$this->obj->get('id')) : [];
        if ($source) {
            $fields[
                self::makeLabel(
                    $labelClass,
                    'remotesource',
                    _('Bound to Remote FOG host')
                )
            ] = self::makeInput(
                'form-control hostremotesource-input',
                'remotesource',
                '',
                'text',
                'remotesource',
                '' === $source['server']
                    ? sprintf(_('Source host ID %d on a server whose pairing was deleted'), $source['id'])
                    : sprintf(_('Source host ID %1$d on %2$s'), $source['id'], $source['server']),
                false,
                false,
                -1,
                -1,
                self::fogNoField(),
                true,
                true
            );
        }

        $buttons = self::makeButton(
            'general-send',
            _('Update'),
            'btn btn-primary float-end'
        );
        $buttons .= '<div class="btn-group float-start">';
        $buttons .= self::makeButton(
            'general-delete',
            _('Delete'),
            'btn btn-danger'
        );
        // The reset posts to clearAES, which needs host.edit whatever the
        // page (#2627); without it the button only leads to a 403.
        if (Authorization::can('host.edit')) {
            $buttons .= self::makeButton(
                'reset-encryption-data',
                _('Reset Encryption Data'),
                'btn btn-warning'
            );
        }
        $buttons .= '</div>';

        self::$HookManager->processEvent(
            'HOST_GENERAL_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'Host' => &$this->obj
            ]
        );
        // The enforce control moved here from the Service Settings tab; keep
        // firing its plugin hook so any external listeners still contribute.
        // Field additions merge into this form; button additions are appended.
        $enforceButtons = '';
        self::$HookManager->processEvent(
            'HOST_ENFORCE_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$enforceButtons,
                'Host' => &$this->obj
            ]
        );
        $buttons .= $enforceButtons;
        $rendered = self::formFields($fields);
        unset($fields);

        $modalresetBtn = self::makeButton(
            'resetencryptionConfirm',
            _('Confirm'),
            'btn btn-outline-secondary float-end',
            ' method="post" action="../management/index.php?sub=clearAES" '
        );
        $modalresetBtn .= self::makeButton(
            'resetencryptionCancel',
            _('Cancel'),
            'btn btn-outline-secondary float-start'
        );
        $modalreset = self::makeModal(
            'resetencryptionmodal',
            _('Reset Encryption Data'),
            _(
                'Resetting encryption data should only be done '
                . 'if you re-installed the FOG Client or are using Debugger'
            ),
            $modalresetBtn,
            '',
            'warning'
        );
        $buttons .= $modalreset;

        // Confirm modal for the seat Remove buttons. The body template
        // carries the translated sentence; the JS puts the OS in at %s.
        if ('' !== $seatRemove) {
            // Same shape as FOGPage::confirmDeleteModal(): the 'danger' modal
            // type carries the red, and the commit button takes its fill.
            $seatModalBtns = self::makeButton(
                'removeseatConfirm',
                _('Remove'),
                'btn btn-outline-secondary float-end'
            );
            $seatModalBtns .= self::makeButton(
                'removeseatCancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'data-bs-dismiss="modal"'
            );
            $buttons .= self::makeModal(
                'removeseatmodal',
                _('Remove agent seat'),
                '<p id="removeseat-body" data-template="'
                . \Initiator::e(
                    _(
                        'Remove the %s seat? Its agent stops authenticating '
                        . 'at its next poll. It returns to Pending Agents, '
                        . 'and only an admin can approve it again.'
                    )
                )
                . '"></p>',
                $seatModalBtns,
                '',
                'danger'
            );
        }

        $this->renderGeneralForm('host', $rendered, $buttons);
    }
    /**
     * Host general post update.
     *
     * @return void
     */
    public function hostGeneralPost()
    {
        self::checkAuthAndCSRF();
        $host = trim(
            (string)filter_input(INPUT_POST, 'host')
        );
        $description = trim(
            (string)filter_input(INPUT_POST, 'description')
        );
        $imageID = trim(
            (string)filter_input(INPUT_POST, 'image')
        );
        // A new image is checked like the image page. The stored one stays
        // allowed. An integer, so the id checked is the id saved.
        if ('' !== $imageID) {
            $imageID = (int)$imageID;
            if ($imageID !== (int)$this->obj->get('imageID')) {
                WimEdition::requirePageMayGive($imageID);
            }
        }
        $key = trim(
            (string)filter_input(INPUT_POST, 'key')
        );
        $productKey = self::productKeyResolve(
            $key,
            $this->obj->get('productKey')
        );
        $kernel = trim(
            (string)filter_input(INPUT_POST, 'kernel')
        );
        $args = trim(
            (string)filter_input(INPUT_POST, 'args')
        );
        $dev = trim(
            (string)filter_input(INPUT_POST, 'dev')
        );
        $init = trim(
            (string)filter_input(INPUT_POST, 'init')
        );
        // The per-host override from schema step 434. Stored as '' rather
        // than null for empty -- Agent\Update::version() tests it with
        // trim((string)...) and falls back to the global setting on '', so
        // the empty string IS "follow the global setting" and needs no
        // second sentinel.
        $agentDesiredVersion = \FOG\Agent\Update::normalize(
            filter_input(INPUT_POST, 'agentdesiredversion')
        );
        // FOG_AGENT_MIN_VERSION (schema 438) raises a version below it, so
        // an override below it would be stored and never obeyed. Refused,
        // so the form never shows a version the host will not run.
        if (\FOG\Agent\Update::belowMinimum($agentDesiredVersion)) {
            throw new \Exception(
                sprintf(
                    '%s %s %s %s',
                    _('Desired Agent Version'),
                    $agentDesiredVersion,
                    _('is below FOG_AGENT_MIN_VERSION'),
                    \FOG\Agent\Update::normalize(
                        self::getSetting('FOG_AGENT_MIN_VERSION')
                    )
                )
            );
        }
        // A ring number, or blank for the last ring. Stored without leading
        // zeros so a filter on 1 finds every ring 1 host.
        $agentUpdateRing = trim(
            (string)filter_input(INPUT_POST, 'agentupdatering')
        );
        if ('' !== $agentUpdateRing
            && (!ctype_digit($agentUpdateRing) || strlen($agentUpdateRing) > 3)
        ) {
            throw new \Exception(
                _('Agent Update Ring must be a ring number, such as 0, or blank')
            );
        }
        if ('' !== $agentUpdateRing) {
            $agentUpdateRing = (string)(int)$agentUpdateRing;
        }
        $bte = trim(
            (string)filter_input(INPUT_POST, 'bootTypeExit')
        );
        $ebte = trim(
            (string)filter_input(INPUT_POST, 'efiBootTypeExit')
        );
        $enforce = filter_has_var(INPUT_POST, 'enforce') ? 1 : 0;
        // Each of these saves through the helper the host mass edit uses, so
        // one setting is never validated two ways. The enrollment record
        // (schema step 377) is editable, unlike the reported state above it
        // on the form, because a technician who enrolled from a USB stick is
        // the only source for it.
        $archID = self::archIDResolve(filter_input(INPUT_POST, 'archID'));
        $sbEnrolled = self::sbEnrolledResolve(
            filter_input(INPUT_POST, 'sbenrolled')
        );
        $sbEnrollVia = self::sbEnrollViaResolve(
            filter_input(INPUT_POST, 'sbenrollvia')
        );
        $sbEnrollCert = self::sbEnrollCertResolve(
            filter_input(INPUT_POST, 'sbenrollcert')
        );
        if (strtolower($host) != strtolower($this->obj->get('name'))) {
            if (!$this->obj->isHostnameSafe($host)) {
                throw new \Exception(_('Please enter a valid hostname'));
            }
            if ($this->obj->getManager()->exists($host)) {
                throw new \Exception(_('Please use another hostname'));
            }
        }
        $Task = $this->obj->get('task');
        if ($Task->isValid()
            && $imageID != $this->obj->get('imageID')
        ) {
            throw new \Exception(_('Cannot change image when in tasking'));
        }
        $this->obj
            ->set('name', $host)
            ->set('description', $description)
            ->set('imageID', $imageID)
            ->set('kernel', $kernel)
            ->set('kernelArgs', $args)
            ->set('kernelDevice', $dev)
            ->set('init', $init)
            ->set('agentDesiredVersion', $agentDesiredVersion)
            ->set('agentUpdateRing', $agentUpdateRing)
            ->set('biosexit', $bte)
            ->set('efiexit', $ebte)
            ->set('enforce', $enforce)
            ->set('archID', $archID)
            ->set('siteScopeID', trim((string)filter_input(INPUT_POST, 'sitescope')))
            ->set('sbenrolled', $sbEnrolled)
            ->set('sbenrollvia', $sbEnrollVia)
            ->set('sbenrollcert', $sbEnrollCert)
            ->set('productKey', $productKey);
    }
    /**
     * The architectures an admin may pick on a host, as a select.
     *
     * The architectures an admin may pick on a HOST, which is what
     * `architectures.archIsAccess` is for -- the same flag taskTypes uses to
     * say a task type belongs to hosts, to groups, or to both. An architecture
     * flagged image-only never appears here. Shared by the host form and the
     * host mass edit, so the two offer the same list.
     *
     * buildSelectBox() treats an empty filter as "no filter" and would then
     * offer every row, so an empty pick list has to be spelled as an id that
     * matches nothing rather than as nothing.
     *
     * @param mixed  $matchID the selected architecture id, '' for none
     * @param string $name    the control name
     * @param string $id      the control id, '' to use the name
     * @param string $extra   raw attribute text for the select, such as
     *                        fogField('archID'). Not escaped.
     *
     * @return string
     */
    private static function hostArchSelector($matchID, $name, $id = '', $extra = '')
    {
        $archIds = array_keys(Architecture::pickable('host'));
        if (count($archIds) < 1) {
            $archIds = [0];
        }
        // The stored one stays in the list when hosts can no longer pick it.
        // Without its option the form would post an empty value.
        if ((int)$matchID > 0) {
            $archIds[] = (int)$matchID;
        }

        return (new ArchitectureManager())
            ->buildSelectBox(
                $matchID,
                $name,
                'name',
                $archIds,
                false,
                'id',
                $id,
                $extra
            );
    }
    /**
     * The site scope pick list of the host forms and the mass edit (#2959).
     *
     * One option per network scope, by name, plus a blank option that
     * means the host's own address picks the site. Every holder of
     * host.create or host.edit sees every scope's name and nothing else
     * about it: scopes are server config, not site-scoped objects (ADR
     * 0006). Hand built, because buildSelectBox() lists a manager's rows and
     * the scope manager is not one.
     *
     * @param mixed  $selected the scope id the host holds, '' for none
     * @param string $name     the control name
     * @param string $id       the control id
     * @param string $extra    raw attribute text for the select, such as
     *                         fogField('siteScopeID'). Not escaped.
     *
     * @return string
     */
    private static function _siteScopeSelect(
        $selected,
        $name = 'sitescope',
        $id = 'sitescope',
        $extra = ''
    ) {
        $scopes = (new NetworkScopeManager())->all();
        usort(
            $scopes,
            static function ($a, $b) {
                return strcasecmp($a['name'], $b['name']);
            }
        );
        $html = '<select name="' . $name . '" id="' . $id . '" '
            . 'class="form-control"' . $extra . '>'
            . '<option value="">'
            . \Initiator::e(_('None: use the host address'))
            . '</option>';
        foreach ($scopes as $scope) {
            $html .= '<option value="' . (int)$scope['id'] . '"'
                . ((string)$selected === (string)$scope['id'] ? ' selected' : '')
                . '>' . \Initiator::e($scope['name']) . '</option>';
        }

        return $html . '</select>';
    }
    /**
     * A posted architecture, as `hostArchID` stores it.
     *
     * The blank "- Please select -" option means "not recorded", which is a
     * real value here and not the absence of one: Architecture::canRun()
     * reads it as "nothing to contradict" and allows the deploy. Stored as
     * NULL rather than 0 so it reads the same as a host that has never been
     * touched -- and because the column's foreign key refuses 0.
     *
     * @param mixed $value the posted value
     *
     * @return int|null
     */
    private static function archIDResolve($value)
    {
        $value = trim((string)$value);

        return '' === $value ? null : (int)$value;
    }
    /**
     * A posted Secure Boot enrollment date, as `hostSbEnrolled` stores it.
     *
     * Validated rather than trusted, even though the writer is an
     * authenticated admin: an unparseable date written to a DATETIME is the
     * GH-1243/GH-1245 family -- it stores as the zero date and the display
     * layer then reads "never enrolled" as "enrolled in year zero". An empty
     * box is how an enrollment is cleared, and must stay distinguishable from
     * a bad one: '' stores NULL, garbage is refused out loud.
     *
     * @param mixed $sbEnrolled the posted value, as the viewer typed it
     *
     * @throws \Exception when the value is not a date
     *
     * @return string|null
     */
    private static function sbEnrolledResolve($sbEnrolled)
    {
        $sbEnrolled = trim((string)$sbEnrolled);
        if ('' === $sbEnrolled) {
            return null;
        }
        if (!self::validDate($sbEnrolled)) {
            throw new \Exception(
                _('Secure Boot enrollment date is not a valid date')
            );
        }
        // Typed into the form, so read in the viewer's zone.
        $sbEnrolled = self::viewerDate($sbEnrolled)
            ->format('Y-m-d H:i:s');

        return $sbEnrolled;
    }
    /**
     * A posted enrollment provenance, as `hostSbEnrollVia` stores it.
     *
     * Lower-cased on the way in, then checked against SB_ENROLL_VIA.
     *
     * @param mixed $sbEnrollVia the posted value
     *
     * @throws \Exception when the word is not in the vocabulary
     *
     * @return string|null
     */
    private static function sbEnrollViaResolve($sbEnrollVia)
    {
        $sbEnrollVia = strtolower(trim((string)$sbEnrollVia));
        if ('' === $sbEnrollVia) {
            return null;
        }
        if (!in_array($sbEnrollVia, self::SB_ENROLL_VIA, true)) {
            throw new \Exception(
                _(
                    'Enrolled Via must be one of: db, trusted, mok, '
                    . 'mok-pending, registration, manual'
                )
            );
        }

        return $sbEnrollVia;
    }
    /**
     * A posted enrolled-certificate fingerprint, as `hostSbEnrollCert` stores
     * it.
     *
     * Shape-checked, not merely trimmed, and through the same normalizer
     * service/secureboot.report.php uses -- this format was written out
     * longhand in four files, which is three places for it to drift. Accepts
     * the colon-formatted form the Secure Boot page displays and the bare hex
     * a copy-paste tends to produce, and stores the former.
     *
     * Rejecting rather than storing whatever arrived matters because this
     * column's only use is an equality test: a comparison against something
     * that is not a SHA-256 can only ever be false, silently, and looking
     * exactly like "this host trusts an older certificate".
     *
     * @param mixed $sbEnrollCert the posted value
     *
     * @throws \Exception when the value is not a SHA-256 fingerprint
     *
     * @return string|null
     */
    private static function sbEnrollCertResolve($sbEnrollCert)
    {
        $sbEnrollCert = trim((string)$sbEnrollCert);
        if ('' === $sbEnrollCert) {
            return null;
        }
        $sbEnrollCert = SecureBootState::normalizeFingerprint($sbEnrollCert);
        if ('' === $sbEnrollCert) {
            throw new \Exception(
                _(
                    'Enrolled certificate must be a SHA-256 fingerprint '
                    . '(64 hex characters)'
                )
            );
        }

        return $sbEnrollCert;
    }
    /**
     * Host MAC Address listing.
     *
     * @return void
     */
    public function hostMacaddress()
    {
        $newMac = (
            filter_input(INPUT_POST, 'newMac')
        );

        $props = ' method="post" action="'
            . self::makeTabUpdateURL(
                'host-macaddress',
                $this->obj->get('id')
            )
            . '" ';

        $fields = [
            self::makeLabel(
                'col-sm-3 col-form-label',
                'newMac',
                _('MAC Address')
            ) => self::makeInput(
                'form-control hostmac-input',
                'newMac',
                '00:00:00:00:00:00',
                'text',
                'newMac',
                $newMac,
                true,
                false,
                12,
                17,
                self::fogNoField()
            ),
            // Optional. Saved on the new association row (hostMAC.hmDesc).
            self::makeLabel(
                'col-sm-3 col-form-label',
                'newMacDesc',
                _('Description')
            ) => self::makeInput(
                'form-control',
                'newMacDesc',
                _('Optional, for example "Dock NIC"'),
                'text',
                'newMacDesc',
                '',
                false,
                false,
                -1,
                -1,
                self::fogNoField()
            )
        ];

        $buttons = self::makeButton(
            'newmac-cancel',
            _('Cancel'),
            'btn btn-outline-secondary float-start',
            'data-bs-dismiss="modal"'
        );
        $buttons .= self::makeButton(
            'newmac-send',
            _('Add'),
            'btn btn-primary float-end'
        );

        self::$HookManager->processEvent(
            'HOST_MACADDRESS_ADD_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'Host' => &$this->obj
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);

        // =========================================================
        // New MAC Address add.
        $macAddModal = self::makeModal(
            'macaddressModal',
            _('Add New MAC Address'),
            self::makeFormTag(
                '',
                'macaddress-add-form',
                self::makeTabUpdateURL(
                    'host-macaddress',
                    $this->obj->get('id')
                ),
                'post',
                'application/x-www-form-urlencoded',
                true
            )
            . $rendered
            . self::makeInput(
                '',
                'macadd',
                '',
                'hidden',
                '',
                '1',
                false,
                false,
                -1,
                -1,
                self::fogNoField()
            )
            . '</form>',
            $buttons,
            '',
            'info'
        );

        // =========================================================
        // Edit one MAC: its description, and the host it belongs to. The
        // MAC is shown read-only: it is the row's identity, and changing
        // it is delete + add. The JS fills the fields from the row and
        // posts `updatedesc`, plus `newHost` when the host changed.
        // The host select starts with this host as its one option; the
        // JS searches the rest through the scoped /host/names route.
        $hostSelect = '<select class="form-control" name="macdescHost" id="macdescHost"'
            . self::fogNoField() . '>'
            . '<option value="'
            . (int)$this->obj->get('id')
            . '" selected>'
            . \Initiator::e($this->obj->get('name'))
            . '</option>'
            . '</select>';
        $descButtons = self::makeButton(
            'macdesc-cancel',
            _('Cancel'),
            'btn btn-outline-secondary float-start',
            'data-bs-dismiss="modal"'
        );
        $descButtons .= self::makeButton(
            'macdesc-send',
            _('Update'),
            'btn btn-primary float-end'
        );
        $macDescModal = self::makeModal(
            'macdescModal',
            _('Edit MAC Address'),
            self::makeFormTag(
                '',
                'macdesc-form',
                self::makeTabUpdateURL(
                    'host-macaddress',
                    $this->obj->get('id')
                ),
                'post',
                'application/x-www-form-urlencoded',
                true
            )
            . self::formFields([
                self::makeLabel(
                    'col-sm-3 col-form-label',
                    'macdescMac',
                    _('MAC Address')
                ) => self::makeInput(
                    'form-control',
                    'macdescMac',
                    '',
                    'text',
                    'macdescMac',
                    '',
                    false,
                    false,
                    -1,
                    -1,
                    self::fogNoField(),
                    true
                ),
                self::makeLabel(
                    'col-sm-3 col-form-label',
                    'macdescDesc',
                    _('Description')
                ) => self::makeInput(
                    'form-control',
                    'macdescDesc',
                    '',
                    'text',
                    'macdescDesc',
                    '',
                    false,
                    false,
                    -1,
                    -1,
                    self::fogNoField()
                ),
                self::makeLabel(
                    'col-sm-3 col-form-label',
                    'macdescHost',
                    _('Host')
                ) => $hostSelect
            ])
            . '</form>',
            $descButtons,
            '',
            'info'
        );

        // MAC Address Table
        $buttons = self::makeButton(
            'macaddress-table-delete',
            _('Delete selected'),
            'btn btn-danger float-start',
            $props
        );
        $buttons .= self::makeActionGroup(
            [
                [
                    'id' => 'macaddress-table-update-image',
                    'text' => _('Mark selected image ignore'),
                    'props' => $props
                ],
                [
                    'id' => 'macaddress-table-update-unimage',
                    'text' => _('Unmark selected image ignore'),
                    'props' => $props
                ],
                [
                    'id' => 'macaddress-table-update-client',
                    'text' => _('Mark selected client ignore'),
                    'props' => $props
                ],
                [
                    'id' => 'macaddress-table-update-unclient',
                    'text' => _('Unmark selected client ignore'),
                    'props' => $props
                ],
                [
                    'id' => 'macaddress-table-update-pending',
                    'text' => _('Mark selected pending'),
                    'props' => $props
                ],
                [
                    'id' => 'macaddress-table-update-unpending',
                    'text' => _('Unmark selected pending'),
                    'props' => $props
                ]
            ],
            'left'
        );
        $buttons .= self::makeButton(
            'macaddress-add',
            _('Add New MAC Address'),
            'btn btn-primary float-end'
        );
        $this->headerData = [
            _('MAC Address'),
            _('Description'),
            _('Primary'),
            _('Ignore Imaging'),
            _('Ignore Client'),
            _('Pending')
        ];
        $this->attributes = [
            [],
            [],
            [],
            [],
            [],
            []
        ];
        echo '<div class="card">';
        echo '<div id="updatemacaddresses" class="">';
        echo '<div class="card-body">';
        $this->render(12, 'host-macaddresses-table', $buttons);
        echo '</div>';
        echo '<div class="card-footer">';
        echo $macAddModal;
        echo $macDescModal;
        echo '</div>';
        echo '</div>';
        echo '</div>';
    }
    /**
     * Host MAC Address update.
     *
     * @return void
     */
    public function hostMacaddressPost()
    {
        self::checkAuthAndCSRF();
        if (isset($_POST['macadd'])) {
            $mac = trim(
                (string)filter_input(
                    INPUT_POST,
                    'newMac'
                )
            );
            $mact = new MACAddress($mac);
            if (!$mact->isValid()) {
                throw new \Exception(_('MAC Address is invalid!'));
            }
            $mace = (new MACAddressAssociationManager())
                ->exists($mac, '', 'mac');
            if ($mace) {
                throw new \Exception(
                    _('MAC Address already exists')
                );
            }
            $this->obj->addMAC($mac);
            // addMAC() inserts hostID + mac only; the optional description
            // is set on the row it just made. addMAC() lowercases the MAC.
            $desc = (string)filter_input(INPUT_POST, 'newMacDesc');
            if ($desc !== '') {
                (new MACAddressAssociationManager())
                    ->update(
                        [
                            'mac' => strtolower($mac),
                            'hostID' => $this->obj->get('id')
                        ],
                        '',
                        ['description' => $desc]
                    );
            }
        }
        if (isset($_POST['updatedesc'])) {
            // One row's description. Scoped to this host's rows, like
            // every other action here, so a posted id from another host
            // changes nothing.
            $macid = (int)filter_input(INPUT_POST, 'macid');
            $desc = (string)filter_input(INPUT_POST, 'description');
            $exists = Route::getIds(
                'macaddressassociation',
                [
                    'id' => [$macid],
                    'hostID' => $this->obj->get('id')
                ]
            );
            if (count($exists ?: []) < 1) {
                throw new \Exception(_('MAC Address not found on this host'));
            }
            $fields = ['description' => $desc];
            // Optional move to another host. Every check runs before the
            // write, so a refused move changes nothing, description included.
            $newHost = (int)filter_input(INPUT_POST, 'newHost');
            if ($newHost > 0 && $newHost != $this->obj->get('id')) {
                // The target host must exist. objectInScope() alone would
                // pass an unknown id when no site is in use. wasFound(), not
                // isValid(): isValid() also applies today's hostname rule,
                // which an older host's stored name can fail. A temporary
                // maintenance host gets the same answer: a user with
                // host.edit does not learn that it exists (#3146).
                $target = new Host($newHost);
                if (!$target->wasFound() || $target->isMaintenanceOnly()) {
                    throw new \Exception(_('Target host not found'));
                }
                // This page's gate checked host.edit and this host's scope.
                // The target is a second host, so it gets the same scope
                // check: a user may only move a MAC to a host they can see.
                Authorization::requirePageObjectScope('host', $newHost);
                // The second guard of the same rule, as in every other writer:
                // the bulk update() below does not check it itself.
                Host::assertRegularAssignments([$newHost]);
                // The primary MAC stays: a host with no primary MAC cannot
                // be found at boot. Make another MAC primary first.
                $isPrimary = Route::getIds(
                    'macaddressassociation',
                    [
                        'id' => [$macid],
                        'hostID' => $this->obj->get('id'),
                        'primary' => [1]
                    ]
                );
                if (count($isPrimary ?: []) > 0) {
                    throw new \Exception(
                        _('Cannot move the primary MAC address. Make another MAC address primary first.')
                    );
                }
                // No move while either host has an active task (queued or
                // in progress, any type). FOG finds a booting machine by its
                // MAC, so a move can hand this machine the target's queued
                // deploy, or take it away from the source's running one.
                // The snapin job counts too: after a deploy the task row is
                // complete, but its snapin job stays queued for the client,
                // which also finds its host by MAC.
                foreach ([$this->obj, $target] as $taskHost) {
                    if ($taskHost->getActiveTaskCount() > 0
                        || $taskHost->get('snapinjob')->isValid()
                    ) {
                        throw new \Exception(
                            sprintf(
                                _('Cannot move the MAC address while %s has an active task. Cancel or finish the task first.'),
                                $taskHost->get('name')
                            )
                        );
                    }
                }
                // It arrives as an additional MAC; the target keeps its
                // own primary.
                $fields['hostID'] = $newHost;
                $fields['primary'] = 0;
            }
            (new MACAddressAssociationManager())
                ->update(
                    [
                        'id' => $macid,
                        'hostID' => $this->obj->get('id')
                    ],
                    '',
                    $fields
                );
        }
        if (isset($_POST['updateprimary'])) {
            $primary = (int)filter_input(
                INPUT_POST,
                'primary'
            );
            (new MACAddressAssociationManager())
                ->update(
                    ['hostID' => $this->obj->get('id')],
                    '',
                    ['primary' => 0]
                );
            if ($primary) {
                (new MACAddressAssociationManager())
                    ->update(
                        [
                            'id' => $primary,
                            'hostID' => $this->obj->get('id')
                        ],
                        '',
                        ['primary' => 1]
                    );
            }
        }
        $flags = ['flags' => FILTER_REQUIRE_ARRAY];
        if (isset($_POST['updatechecks'])) {
            $items = filter_input_array(
                INPUT_POST,
                [
                    'imageIgnore' => $flags,
                    'clientIgnore' => $flags,
                    'pending' => $flags
                ]
            );
            $imageIgnore = $items['imageIgnore'];
            $clientIgnore = $items['clientIgnore'];
            $pending = $items['pending'];
            (new MACAddressAssociationManager())
                ->update(
                    ['hostID' => $this->obj->get('id')],
                    '',
                    [
                        'imageIgnore' => 0,
                        'clientIgnore' => 0,
                        'pending' => 0
                    ]
                );
            if (count($imageIgnore ?: []) > 0) {
                (new MACAddressAssociationManager())
                    ->update(
                        [
                            'id' => $imageIgnore,
                            'hostID' => $this->obj->get('id')
                        ],
                        '',
                        ['imageIgnore' => 1]
                    );
            }
            if (count($clientIgnore ?: []) > 0) {
                (new MACAddressAssociationManager())
                    ->update(
                        [
                            'id' => $clientIgnore,
                            'hostID' => $this->obj->get('id')
                        ],
                        '',
                        ['clientIgnore' => 1]
                    );
            }
            if (count($pending ?: []) > 0) {
                (new MACAddressAssociationManager())
                    ->update(
                        [
                            'id' => $pending,
                            'hostID' => $this->obj->get('id')
                        ],
                        '',
                        ['pending' => 1]
                    );
            }
        }
        if (isset($_POST['removeMacs'])) {
            $toRemove = filter_input_array(
                INPUT_POST,
                [
                    'toRemove' => [
                        'flags' => FILTER_REQUIRE_ARRAY
                    ]
                ]
            );
            $toRemove = $toRemove['toRemove'];

            $find = [
                'id' => $toRemove,
                'hostID' => $this->obj->get('id'),
                'primary' => [1]
            ];

            $hasPrimary = Route::getIds(
                'macaddressassociation',
                $find
            );

            if (count($hasPrimary ?: []) > 0) {
                throw new \Exception(
                    _('Cannot delete the primary mac address, please reselect')
                );
            }

            $find = [
                'id' => $toRemove,
                'hostID' => $this->obj->get('id'),
                'primary' => [0, '']
            ];

            $toRemove = Route::getIds(
                'macaddressassociation',
                $find,
                'mac'
            );

            if (count($toRemove ?: []) < 1) {
                throw new \Exception(
                    _('No mac addresses to be removed')
                );
            }

            Route::deletemass(
                'macaddressassociation',
                ['mac' => $toRemove]
            );
        }
        if (isset($_POST['markimageignore'])) {
            $items = filter_input_array(
                INPUT_POST,
                ['imageIgnore' => $flags]
            );
            $imageIgnore = $items['imageIgnore'];
            if (count($imageIgnore ?: []) > 0) {
                (new MACAddressAssociationManager())
                    ->update(
                        [
                            'id' => $imageIgnore,
                            'hostID' => $this->obj->get('id')
                        ],
                        '',
                        ['imageIgnore' => 1]
                    );
            }
        }
        if (isset($_POST['markimageunignore'])) {
            $items = filter_input_array(
                INPUT_POST,
                ['imageIgnore' => $flags]
            );
            $imageIgnore = $items['imageIgnore'];
            if (count($imageIgnore ?: []) > 0) {
                (new MACAddressAssociationManager())
                    ->update(
                        [
                            'id' => $imageIgnore,
                            'hostID' => $this->obj->get('id')
                        ],
                        '',
                        ['imageIgnore' => 0]
                    );
            }
        }
        if (isset($_POST['markclientignore'])) {
            $items = filter_input_array(
                INPUT_POST,
                ['clientIgnore' => $flags]
            );
            $clientIgnore = $items['clientIgnore'];
            if (count($clientIgnore ?: []) > 0) {
                (new MACAddressAssociationManager())
                    ->update(
                        [
                            'id' => $clientIgnore,
                            'hostID' => $this->obj->get('id')
                        ],
                        '',
                        ['clientIgnore' => 1]
                    );
            }
        }
        if (isset($_POST['markclientunignore'])) {
            $items = filter_input_array(
                INPUT_POST,
                ['clientIgnore' => $flags]
            );
            $clientIgnore = $items['clientIgnore'];
            if (count($clientIgnore ?: []) > 0) {
                (new MACAddressAssociationManager())
                    ->update(
                        [
                            'id' => $clientIgnore,
                            'hostID' => $this->obj->get('id')
                        ],
                        '',
                        ['clientIgnore' => 0]
                    );
            }
        }
        if (isset($_POST['markpending'])) {
            $items = filter_input_array(
                INPUT_POST,
                ['pending' => $flags]
            );
            $pending = $items['pending'];
            if (count($pending ?: []) > 0) {
                (new MACAddressAssociationManager())
                    ->update(
                        [
                            'id' => $pending,
                            'hostID' => $this->obj->get('id')
                        ],
                        '',
                        ['pending' => 1]
                    );
            }
        }
        if (isset($_POST['markunpending'])) {
            $items = filter_input_array(
                INPUT_POST,
                ['pending' => $flags]
            );
            $pending = $items['pending'];
            if (count($pending ?: []) > 0) {
                (new MACAddressAssociationManager())
                    ->update(
                        [
                            'id' => $pending,
                            'hostID' => $this->obj->get('id')
                        ],
                        '',
                        ['pending' => 0]
                    );
            }
        }
    }
    /**
     * Host active directory post element.
     *
     * @return void
     */
    public function hostADPost()
    {
        self::checkAuthAndCSRF();
        $useAD = isset($_POST['domain']);
        $domain = trim(
            (string)filter_input(INPUT_POST, 'domainname')
        );
        $ou = trim(
            (string)filter_input(INPUT_POST, 'ou')
        );
        $user = trim(
            (string)filter_input(INPUT_POST, 'domainuser')
        );
        $pass = trim(
            (string)filter_input(INPUT_POST, 'domainpassword')
        );
        $this->obj->setAD(
            $useAD,
            $domain,
            $ou,
            $user,
            $pass,
            true,
            true,
            // The AD tab has no product key field, and override=true would
            // blank the stored key (#2754). Pass the current one back.
            $this->obj->get('productKey')
        );
        // Older forms and integrations do not submit the marker. Keep their
        // AD update path unchanged and do not read directory-operation POST fields.
        if ('1' === (string)filter_input(INPUT_POST, 'rejoin_settings_present')) {
            $checkbox = static function ($key) {
                return '1' === (string)filter_input(INPUT_POST, $key);
            };
            $text = static function ($key) {
                return trim((string)filter_input(INPUT_POST, $key));
            };
            if ($checkbox('rejoin_clear_review')) {
                // The operator's decision about a stored operation. It is
                // its own action: no other setting is applied with it.
                DirectoryRejoin::clearReview(
                    $this->obj,
                    $text('rejoin_clear_attempt'),
                    (string)self::$FOGUser->get('name')
                );
                return;
            }
            if ($checkbox('rejoin_clear_intent')) {
                // Same rule for an unknown OU placement result.
                DirectoryPlacementIntent::clearIntentReview(
                    $this->obj,
                    $text('rejoin_clear_intent_guid'),
                    (string)self::$FOGUser->get('name')
                );
                return;
            }
            DirectoryRejoin::configure(
                $this->obj,
                [
                    'rejoin_allow_create' => $checkbox(
                        'rejoin_allow_create'
                    ),
                    'rejoin_confirm_target' => $checkbox(
                        'rejoin_confirm_target'
                    ),
                    'rejoin_target_guid' => $text('rejoin_target_guid'),
                    'rejoin_retry' => $checkbox('rejoin_retry')
                ],
                (string)self::$FOGUser->get('name')
            );
        }
    }
    /**
     * Whether the legacy FOG Client's key may receive the domain join
     * password, with the Approve FOG Client button while it may not.
     *
     * A first handshake is vouched for only when this server deployed the
     * host recently (FOGPage::authorize()). Any other first key could have
     * come from whoever sent this host's MAC first, so it waits for an
     * administrator who knows the machine checked in (GHSA-97vv-f7hc-rp5m).
     *
     * @return string
     */
    private function _legacyClientVouchPanel()
    {
        $out = '<details class="mb-3"' . ($this->obj->get('sec_tok')
            && !$this->obj->get('sec_vouched') ? ' open' : '') . '><summary>'
            . \Initiator::e(_('FOG Client domain password')) . '</summary>'
            . '<div class="pt-2" id="legacy-client-vouch">';
        if (!$this->obj->get('sec_tok')) {
            $out .= '<p>' . \Initiator::e(_(
                'No FOG Client has checked in with a key yet.'
            )) . '</p>';
        } elseif ($this->obj->get('sec_vouched')) {
            $out .= self::_legacyClientApprovedHtml();
        } else {
            $out .= '<p>' . \Initiator::e(_(
                'Waiting for approval. A FOG Client checked in for this host,'
                . ' but this server did not deploy it recently, so nothing'
                . ' proves the key belongs to this machine. It is not sent'
                . ' the domain join password until you approve it.'
                . ' Approve only if you know this machine checked in just now.'
            )) . '</p>';
            if (self::mayPost('host', 'edit')) {
                $out .= '<button type="button" id="approve-client"'
                    . ' class="btn btn-success" data-client-key="'
                    . \Initiator::e(self::_legacyClientKeyId($this->obj)) . '">'
                    . \Initiator::e(_('Approve FOG Client')) . '</button>';
            }
        }
        return $out . '</div></details>';
    }
    /**
     * Names the key the administrator is looking at, so Approve vouches for
     * that key and not one bound after the page was drawn. A hash, because
     * the token itself is the client's secret.
     *
     * @param Host $Host the host
     *
     * @return string
     */
    private static function _legacyClientKeyId(Host $Host)
    {
        return hash('sha256', (string)$Host->get('sec_tok'));
    }
    /**
     * The status line for an approved key. One place, because the panel
     * renders it and the Approve FOG Client reply swaps it in.
     *
     * @return string
     */
    private static function _legacyClientApprovedHtml()
    {
        return '<p>' . \Initiator::e(_(
            'Approved. The FOG Client on this host receives the domain join password.'
        )) . '</p>';
    }
    /**
     * Approves the legacy FOG Client's current key, so it receives the
     * domain join password. Gated on host.edit, as the tab is.
     *
     * @return void
     */
    public function hostApproveClientPost()
    {
        self::checkAuthAndCSRF();
        // Nothing to vouch for yet. Approving an empty slot would vouch for
        // whichever caller binds next, which is the hole this closes.
        if (!$this->obj->get('sec_tok')) {
            HTTPResponseCodes::breakHead(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode([
                    'error' => _('No FOG Client has checked in with a key yet.'),
                    'title' => _('Approve FOG Client Fail')
                ])
            );
        }
        // The key must be the one the page showed. Otherwise a task that
        // cleared the key, and whoever sent this MAC first after it, would be
        // approved by a click meant for the earlier key.
        $shown = (string)filter_input(INPUT_POST, 'client_key');
        if (!hash_equals(self::_legacyClientKeyId($this->obj), $shown)) {
            HTTPResponseCodes::breakHead(
                HTTPResponseCodes::HTTP_CONFLICT,
                json_encode([
                    'error' => _('The FOG Client key changed since this page loaded. Reload the page and check again.'),
                    'title' => _('Approve FOG Client Fail')
                ])
            );
        }
        // save(), not a manager update, so the approval is in the audit trail.
        if (!$this->obj->set('sec_vouched', 1)->save()) {
            // jsonSend() adds the reference to this 500 (#4640).
            header('Content-type: application/json');
            self::jsonSend(
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                (string)json_encode([
                    'error' => _('The approval could not be saved.'),
                    'title' => _('Approve FOG Client Fail')
                ])
            );
        }
        HTTPResponseCodes::breakHead(
            HTTPResponseCodes::HTTP_ACCEPTED,
            json_encode([
                'msg' => _('The FOG Client on this host now receives the domain join password.'),
                'title' => _('Approve FOG Client Success'),
                'html' => self::_legacyClientApprovedHtml()
            ])
        );
    }
    /**
     * Answers the "Inspect target candidate" button with its details.
     *
     * A POST, not a link: the lookup contacts the directory server, so it
     * needs the same authentication and CSRF check as every other action.
     *
     * @return void
     */
    public function hostADInspectPost()
    {
        self::checkAuthAndCSRF();
        $candidate = $this->obj->get('useAD')
            ? DirectoryRejoin::targetCandidate($this->obj)
            : ['status' => 'unavailable'];
        HTTPResponseCodes::breakHead(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(['html' => $this->rejoinCandidateHtml($candidate)])
        );
    }
    /**
     * The read-only list of one computer account record.
     *
     * @param array $record the account, guid, sid and dn of the record
     * @param array $extra  more label => value rows to show after the record
     *
     * @return string
     */
    private function _rejoinRecordHtml(array $record, array $extra = [])
    {
        $html = '<dl class="row mb-2">';
        foreach ([
            _('Account') => (string)($record['account'] ?? ''),
            _('Computer GUID') => (string)($record['guid'] ?? ''),
            _('Computer SID') => (string)($record['sid'] ?? ''),
            _('Distinguished Name') => (string)($record['dn'] ?? '')
        ] + $extra as $label => $value) {
            $html .= '<dt class="col-sm-3">' . \Initiator::e($label)
                . '</dt><dd class="col-sm-9">'
                . \Initiator::e($value) . '</dd>';
        }
        return $html . '</dl>';
    }
    /**
     * Why the lookup of a computer account gave no answer.
     *
     * @param string $reason 'unconfigured', one of
     *                       DirectoryRejoin::LOOKUP_REASONS, or '' for a cause
     *                       that is only in the log
     *
     * @return string
     */
    private static function _rejoinLookupReason(string $reason): string
    {
        return [
            'unconfigured' => _('The directory server is not set in FOG Configuration.'),
            'rejoin_directory_unconfigured' => _('The directory server address is not valid.'),
            'rejoin_directory_unavailable' => _('The directory server did not answer, or it refused the sign-in.'),
            'rejoin_domain_unverified' => _('The directory server does not serve the domain of this host.'),
            'rejoin_scope_invalid' => _('The search base is not inside the domain of this host.'),
            'rejoin_lookup_failed' => _('The directory server answered the search with an error.'),
            'rejoin_state_invalid' => _('The stored directory settings of this host cannot be read.')
        ][$reason] ?? _('The log of the FOG server has the cause.');
    }
    /**
     * The confirm block for one directory candidate.
     *
     * @param array $candidate the answer of DirectoryRejoin::targetCandidate()
     *
     * @return string
     */
    private function rejoinCandidateHtml(array $candidate)
    {
        $status = (string)($candidate['status'] ?? 'unavailable');
        $record = is_array($candidate['record'] ?? null)
            ? $candidate['record'] : [];
        if ('found' !== $status) {
            return 'absent' === $status
                ? '<p>' . \Initiator::e(_('No matching computer account was found.')) . '</p>'
                : '<p>' . \Initiator::e(
                    _('Target lookup is unavailable.') . ' '
                    . self::_rejoinLookupReason('unconfigured' === $status ? $status : (string)($candidate['reason'] ?? ''))
                ) . '</p>';
        }
        $guid = (string)($record['guid'] ?? '');
        return $this->_rejoinRecordHtml($record)
            . self::makeInput(
                '',
                'rejoin_target_guid',
                '',
                'hidden',
                'rejoin_target_guid',
                $guid,
                false,
                false,
                -1,
                -1,
                self::fogNoField()
            )
            . '<div class="form-check">'
            . self::makeInput(
                'form-check-input',
                'rejoin_confirm_target',
                '',
                'checkbox',
                'rejoin_confirm_target',
                '1',
                false,
                false,
                -1,
                -1,
                self::fogNoField()
            )
            . '<label class="form-check-label" for="rejoin_confirm_target">'
            . \Initiator::e(_(
                'Confirm that this account is assigned to this host or its handoff is approved. Do not select an account belonging to another computer by mistake.'
            ))
            . '</label></div>';
    }
    /**
     * Displays the AD form together with directory account settings.
     *
     * The base renderer echoes its own form, so get its field map and render
     * the same hook/form scaffold here to keep the new controls in that form.
     *
     * @return void
     */
    private function hostAD()
    {
        global $node;

        // An unreadable stored state must not stop the form from rendering:
        // the operator needs this tab to clear it.
        $unreadable = false;
        try {
            $settings = DirectoryRejoin::settings($this->obj);
        } catch (\Throwable $e) {
            $settings = [];
            $unreadable = true;
        }
        $config = is_array($settings['config'] ?? null)
            ? $settings['config'] : [];
        $state = is_array($settings['state'] ?? null)
            ? $settings['state'] : [];
        $fields = $this->adFieldsToDisplay(
            $this->obj->get('useAD'),
            $this->obj->get('ADDomain'),
            $this->obj->get('ADOU'),
            $this->obj->get('ADUser'),
            '',
            false,
            true,
            false,
            true
        );
        $labelClass = 'col-sm-3 col-form-label';
        $marker = self::makeInput(
            '',
            'rejoin_settings_present',
            '',
            'hidden',
            'rejoin_settings_present',
            '1',
            false,
            false,
            -1,
            -1,
            self::fogNoField()
        );
        $allowCreate = DirectoryRejoin::allowsCreate($config);
        $phase = strtolower((string)($state['phase'] ?? ''));
        // A stored operation that may have changed the computer or its
        // account, or one nobody can read, is cleared by an operator's
        // explicit decision. Nothing else clears it.
        $needsReview = $unreadable
            || in_array($phase, ['started', 'awaiting_reboot', 'unknown', 'failed'], true);
        // An OU placement (Move) request that may have run, or whose result is
        // unknown. An operator reads the directory, then clears an unknown
        // one, or one stuck as may-have-run, so the next check-in may try again.
        try {
            $moves = DirectoryPlacementIntent::pendingReview($this->obj);
        } catch (\Throwable $e) {
            // The rest of the form still renders; the operator can see why
            // the placement review is missing.
            self::logFault('directory placement review unreadable for host ' . (int)$this->obj->get('id') . ': ' . $e->getMessage());
            $moves = [];
        }
        // A save that clears a review applies no other setting, so those
        // settings hide while a clear box is ticked. A rule names only the
        // boxes this page draws: a rule with a missing box does nothing.
        $notClearing = [];
        if ($needsReview) {
            $notClearing['rejoin_clear_review'] = 'unchecked';
        }
        if ($moves) {
            $notClearing['rejoin_clear_intent'] = 'unchecked';
        }
        $notClearing = self::fieldWhen($notClearing);
        $fields[
            self::makeLabel(
                $labelClass,
                'rejoin_allow_create',
                _('Allow Computer Account Creation')
            )
        ] = '<div class="form-check">'
            . self::makeInput(
                'form-check-input',
                'rejoin_allow_create',
                '',
                'checkbox',
                'rejoin_allow_create',
                '1',
                false,
                false,
                -1,
                -1,
                ($allowCreate ? 'checked' : '') . self::fogNoField()
                    . $notClearing
            ) . '</div>';

        $formAction = self::makeTabUpdateURL(
            $node . '-active-directory',
            (int)$this->obj->get('id')
        );
        // Read-only view of the account an operator confirmed (forum 18344).
        $confirmedTarget = is_array($config['target'] ?? null)
            ? $config['target'] : [];
        if (!empty($confirmedTarget)) {
            $confirmedRows = [];
            if (!empty($config['confirmed_by']) && !empty($config['confirmed_at'])) {
                $confirmedRows[_('Confirmed by')] = sprintf(
                    _('%s at %s'),
                    (string)$config['confirmed_by'],
                    (string)$config['confirmed_at']
                );
            }
            $confirmedHtml = '<p>'
                . \Initiator::e(_('Computer account FOG binds this host to'))
                . '</p>'
                . $this->_rejoinRecordHtml($confirmedTarget, $confirmedRows);
        } else {
            $confirmedHtml = '<p>' . \Initiator::e(_(
                'No account confirmed. A Deploy rebinds to the same-named account without confirmation.'
            )) . '</p>';
        }
        // The button posts rejoin_inspect_target and fills the second div.
        $candidatePanel = '<details class="mb-3"><summary>'
            . \Initiator::e(_('Target computer account')) . '</summary><div class="pt-2">'
            . $confirmedHtml
            . (
                self::mayPost('host', 'edit')
                ? '<p>' . \Initiator::e(_('Inspect the current directory candidate before confirming it.'))
                . '</p><button type="button" id="rejoin-inspect" class="btn btn-secondary">'
                . \Initiator::e(_('Inspect target candidate')) . '</button>'
                : ''
            )
            . '<div id="rejoin-target-candidate"' . $notClearing . '></div>'
            . '</div></details>';

        $phaseLabels = [
            'ready' => _('Ready'),
            'started' => _('In progress'),
            'awaiting_reboot' => _('Awaiting reboot'),
            'verified' => _('Verified'),
            'failed' => _('Failed'),
            'unknown' => _('Unknown'),
            'blocked' => _('Blocked')
        ];
        $observation = is_array($state['observation'] ?? null)
            ? $state['observation'] : [];
        $hostName = (string)$this->obj->get('name');
        $domain = (string)$this->obj->get('ADDomain');
        $checkDc = (string)($state['check_dc'] ?? '');
        $observedDc = (string)($observation['dc'] ?? '');
        $observationContextMatches = '' !== $hostName
            && 0 === strcasecmp(
                (string)($observation['current_name'] ?? ''),
                $hostName
            )
            && 0 === strcasecmp(
                (string)($observation['pending_name'] ?? ''),
                $hostName
            )
            && \FOG\Agent\DirectoryOperation::sameDomain(
                $observation,
                $domain
            )
            && ('' === $checkDc
                ? '' !== $observedDc
                : 0 === strcasecmp($observedDc, $checkDc));
        $currentObservation = \FOG\Agent\DirectoryOperation::observationFresh(
            $this->obj,
            $config,
            $state
        ) && $observationContextMatches;
        if ($unreadable) {
            $domainStatus = _('Directory operation state is unreadable');
        } elseif (!$this->obj->get('useAD')) {
            $domainStatus = _('Disabled');
        } elseif ($currentObservation
            && 'false' === ($observation['secure_channel'] ?? '')
        ) {
            $domainStatus = _('Latest secure channel check returned False');
        } elseif ($currentObservation
            && 'unknown' === ($observation['secure_channel'] ?? '')
        ) {
            $domainStatus = _('Secure channel status unknown');
        } elseif ($currentObservation
            && 'true' === ($observation['secure_channel'] ?? '')
            && true === ($observation['dc_reachable'] ?? false)
            && empty($state['placement_hold'])
        ) {
            $domainStatus = _('Joined and secure channel healthy');
        } elseif ($currentObservation
            && 'true' === ($observation['secure_channel'] ?? '')
            && !empty($state['placement_hold'])
        ) {
            $domainStatus = _('Latest secure channel check passed; directory actions are on hold');
        } elseif (!$observationContextMatches && !empty($observation)) {
            $domainStatus = _('Current directory observation does not match this host');
        } elseif ('verified' === $phase && !$currentObservation) {
            $domainStatus = _('Join operation verified; current status not confirmed');
        } elseif ('' === $phase) {
            $domainStatus = !empty($state['reason'])
                ? _('Needs operator review') : _('No status reported');
        } else {
            $domainStatus = $phaseLabels[$phase] ?? _('Unknown');
        }
        $candidatePanel .= '<p class="mb-3"><strong>'
            . \Initiator::e(_('Domain Join Status')) . ':</strong> '
            . \Initiator::e($domainStatus) . '</p>';

        $candidatePanel .= '<p class="small text-muted">'
            . \Initiator::e(_('This is a point-in-time observation, not proof of online authentication or a confirmed credential mismatch. Confirm the target and use explicit administrator judgment before retrying.'))
            . '</p>';

        $retryAllowed = !$unreadable
            && \FOG\Agent\DirectoryRejoin::canConfirmRetry($state)
            && $currentObservation
            && 'false' === ($observation['secure_channel'] ?? '');
        if (!$unreadable && !\FOG\Agent\DirectoryRejoin::canConfirmRetry($state)) {
            $candidatePanel .= '<p class="small text-muted">'
                . \Initiator::e(
                    $needsReview
                        ? _('The previous directory operation requires review. Preserve its evidence, then use "Clear directory operation review" to record your decision. Retry cannot clear it.')
                        : _('The previous directory operation requires review. Preserve its evidence and obtain a separate recovery decision; Retry cannot clear it.')
                )
                . '</p>';
        }
        if ($needsReview) {
            $fields[self::makeLabel(
                $labelClass,
                'rejoin_clear_review',
                _('Clear directory operation review')
            )] = '<div class="form-check">'
                . self::makeInput(
                    'form-check-input',
                    'rejoin_clear_review',
                    '',
                    'checkbox',
                    'rejoin_clear_review',
                    '1',
                    false,
                    false,
                    -1,
                    -1,
                    self::fogNoField()
                ) . '</div>'
                . self::makeInput(
                    '',
                    'rejoin_clear_attempt',
                    '',
                    'hidden',
                    'rejoin_clear_attempt',
                    (string)($state['attempt_id'] ?? ''),
                    false,
                    false,
                    -1,
                    -1,
                    self::fogNoField()
                )
                . '<p class="small text-muted">'
                . \Initiator::e(_('The previous operation may have changed this computer or its directory account. Clearing records your decision; it does not undo anything. The agent may still hold a local review marker until its own review.'))
                . '</p>';
        }
        if ($moves) {
            $move = $moves[0];
            $clearMinutes = (int)ceil(DirectoryPlacementIntent::CLEAR_REVIEW_AFTER / 60);
            $candidatePanel .= '<p class="small text-muted">'
                . \Initiator::e(
                    'UNKNOWN' === $move['status']
                        ? sprintf(_('A request to move this computer object to %s has an unknown result. Read the directory to see where the object is.'), $move['destination'])
                        : sprintf(_('A request to move this computer object to %s may have run, or may still be running.'), $move['destination'])
                )
                . '</p>';
            $fields[self::makeLabel(
                $labelClass,
                'rejoin_clear_intent',
                _('Clear OU placement review')
            )] = '<div class="form-check">'
                . self::makeInput(
                    'form-check-input',
                    'rejoin_clear_intent',
                    '',
                    'checkbox',
                    'rejoin_clear_intent',
                    '1',
                    false,
                    false,
                    -1,
                    -1,
                    self::fogNoField()
                ) . '</div>'
                . self::makeInput(
                    '',
                    'rejoin_clear_intent_guid',
                    '',
                    'hidden',
                    'rejoin_clear_intent_guid',
                    $move['guid'],
                    false,
                    false,
                    -1,
                    -1,
                    self::fogNoField()
                )
                . '<p class="small text-muted">'
                . \Initiator::e(sprintf(
                    ngettext(
                        'Clearing records your decision and undoes nothing. The move may have run. FOG may then try the move again. A request cannot be cleared until %d minute after its last change, because the directory may still apply it.',
                        'Clearing records your decision and undoes nothing. The move may have run. FOG may then try the move again. A request cannot be cleared until %d minutes after its last change, because the directory may still apply it.',
                        $clearMinutes
                    ),
                    $clearMinutes
                ))
                . '</p>';
        }
        if ($retryAllowed) {
            $fields[self::makeLabel($labelClass, 'rejoin_retry', _('Confirm Retry'))]
                = '<div class="form-check">'
                . self::makeInput(
                    'form-check-input',
                    'rejoin_retry',
                    '',
                    'checkbox',
                    'rejoin_retry',
                    '1',
                    false,
                    false,
                    -1,
                    -1,
                    self::fogNoField() . $notClearing
                ) . '</div>';
        }

        $statusDetails = '';
        foreach ([
            _('Directory operation phase') => '' === $phase
                ? '' : ($phaseLabels[$phase] ?? _('Unknown')),
            _('Saved diagnostic reason (may be historical)') => (string)($state['reason'] ?? ''),
            _('Recorded operation result (history)') => (string)($state['secure_channel'] ?? ''),
            _('Native status (history)') => isset($state['native_status'])
                ? sprintf('0x%08x', $state['native_status']) : '',
            _('Last operation result time (UTC)') => (string)($state['updated_at'] ?? '')
        ] as $label => $value) {
            if ('' !== $value) {
                $statusDetails .= '<dt class="col-sm-3">' . \Initiator::e($label)
                    . '</dt><dd class="col-sm-9">'
                    . \Initiator::e($value) . '</dd>';
            }
        }
        if ('' !== $statusDetails) {
            $candidatePanel .= '<details class="mb-3"><summary>'
                . \Initiator::e(_('Directory operation history')) . '</summary><dl class="row pt-2">'
                . $statusDetails . '</dl></details>';
        }
        $candidatePanel .= $this->_legacyClientVouchPanel();
        $fields[''] = $candidatePanel;

        $ucclass = strtoupper($this->childClass);
        $buttons = self::makeButton(
            'ad-send',
            _('Update'),
            'btn btn-primary float-end'
        ) . self::makeButton(
            'ad-clear',
            _('Clear Fields'),
            'btn btn-danger float-start'
        );
        self::$HookManager->processEvent(
            "{$ucclass}_EDIT_AD_FIELDS",
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'obj' => &$this->obj
            ]
        );
        $rendered = self::formFields($fields) . $marker;
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header"><h4 class="card-title">';
        echo $this->childClass . ' ' . _('Active Directory');
        echo '</h4></div>';
        echo self::makeFormTag(
            '',
            'active-directory-form',
            $formAction,
            'post',
            'application/x-www-form-urlencoded',
            true
        );
        // No ID: the tab pane has $node-active-directory (#3709).
        echo '<div>';
        echo '<div class="card-body">' . $rendered . '</div>';
        echo '<div class="card-footer">' . $buttons . '</div>';
        echo '</form></div></div>';
    }
    /**
     * Host groups dispay.
     *
     * @return void
     */
    public function hostGroups()
    {
        // Trailing 'group' opts this tab into the "Create New Group" button and
        // modal, so a group that does not exist yet does not mean leaving the
        // host page to make it.
        $this->renderAssocTab(
            'host-group',
            _('Host Group Associations'),
            _('Group Name'),
            'group',
            'btn btn-primary float-end',
            '',
            'group'
        );
    }
    /**
     * Host groups modifications.
     *
     * @return void
     */
    public function hostGroupPost()
    {
        $this->assocPost('addGroup', 'removeGroup');
    }
    /**
     * Host printers display.
     *
     * @return void
     */
    public function hostPrinters()
    {
        // Printer Associations. Trailing 'printer' opts this tab into the
        // "Create New Printer" button and modal (see renderAssocCreate), so a
        // printer that does not exist yet does not mean leaving the host page.
        $this->renderAssocTab(
            'host-printer',
            _('Host Printer Associations'),
            _('Printer Name'),
            'printer',
            'btn btn-primary float-end',
            '',
            'printer'
        );

        $props = ' method="post" action="'
            . self::makeTabUpdateURL(
                'host-printer',
                $this->obj->get('id')
            )
            . '" ';

        // DEFAULT Printer
        $buttons = self::makeButton(
            'host-printer-default-send',
            _('Update'),
            'btn btn-primary float-end',
            $props
        );
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Host Default Printer');
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<span id="printerselector"></span>';
        echo '</div>';
        echo '<div class="card-footer">';
        echo $buttons;
        echo '</div>';
        echo '</div>';

        // =========================================================
        // Printer Configuration
        // The host's own level, or '' when it has none and follows the
        // server default (Resolver::resolvePrinterLevel()). Compared as
        // strings: on PHP 8 '' == 0 is false, and '' is a choice here.
        $printerLevel = trim((string)$this->obj->get('printerLevel'));
        if (!in_array($printerLevel, Resolver::PRINTER_LEVELS, true)) {
            $printerLevel = '';
        }
        $levelNames = [
            _('No Printer Management'),
            _('Add/Remove Managed Printers'),
            _('All Printers'),
        ];
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Host Printer Configuration');
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<div class="form-check">';
        echo self::makeLabel(
            '',
            'defaultlevel',
            self::makeInput(
                'printer-defaultlevel',
                'level',
                '',
                'radio',
                'defaultlevel',
                '',
                false,
                false,
                -1,
                -1,
                ('' === $printerLevel ? 'checked' : '')
                . self::fogField('printerLevel')
            )
            . ' '
            . sprintf(
                _('Use the server default (now: %s)'),
                $levelNames[Resolver::printerLevelDefault()]
            ),
            'data-bs-toggle="tooltip" data-bs-placement="right" title="'
            . _(
                'This host follows the default printer level in FOG '
                . 'Configuration, FOG Client - Printer Manager. A change '
                . 'to the default reaches this host.'
            )
            . '"'
        );
        echo '</div>';
        echo '<div class="form-check">';
        echo self::makeLabel(
            '',
            'noLevel',
            self::makeInput(
                'printer-nolevel',
                'level',
                '',
                'radio',
                'noLevel',
                '0',
                false,
                false,
                -1,
                -1,
                ('0' === $printerLevel ? 'checked' : '')
                . self::fogField('printerLevel')
            )
            . ' '
            . _('No Printer Management'),
            'data-bs-toggle="tooltip" data-bs-placement="right" title="'
            . _(
                'This setting turns off all FOG Printer Management. '
                . 'Although there are multiple levels already, this '
                . 'is just another level if needed.'
            )
            . '"'
        );
        echo '</div>';
        echo '<div class="form-check">';
        echo self::makeLabel(
            '',
            'addlevel',
            self::makeInput(
                'printer-addlevel',
                'level',
                '',
                'radio',
                'addlevel',
                '1',
                false,
                false,
                -1,
                -1,
                ('1' === $printerLevel ? 'checked' : '')
                . self::fogField('printerLevel')
            )
            . ' '
            . _('Add/Remove Managed Printers'),
            'data-bs-toggle="tooltip" data-bs-placement="right" title="'
            . _(
                'This setting only adds and removes '
                . 'printers that are managed by FOG. '
                . 'If the printer exists in printer '
                . 'management but is not assigned to a '
                . 'host, it will remove the printer if '
                . 'it exists on the unassigned host. '
                . 'It will add printers to the host '
                . 'that are assigned.'
            )
            . '"'
        );
        echo '</div>';
        echo '<div class="form-check">';
        echo self::makeLabel(
            '',
            'alllevel',
            self::makeInput(
                'printer-alllevel',
                'level',
                '',
                'radio',
                'alllevel',
                '2',
                false,
                false,
                -1,
                -1,
                ('2' === $printerLevel ? 'checked' : '')
                . self::fogField('printerLevel')
            )
            . ' '
            . _('All Printers'),
            'data-bs-toggle="tooltip" data-bs-placement="right" title="'
            . _(
                'This setting will only allow FOG Assigned '
                . 'printers to be added to the host. Any '
                . 'printer that is not assigned will be '
                . 'removed including non-FOG managed printers.'
            )
            . '"'
        );
        echo '</div>';
        echo '</div>';
        echo '<div class="card-footer">';
        echo self::makeButton(
            'printer-config-send',
            _('Update'),
            'btn btn-primary float-end',
            $props
        );
        echo '</div>';
        echo '</div>';
    }
    /**
     * Host printer post.
     *
     * @return void
     */
    public function hostPrinterPost()
    {
        $this->assocPost('addPrinter', 'removePrinter');
        if (null !== filter_input(INPUT_POST, 'confirmdefault')) {
            $this->obj->updateDefault(
                filter_input(
                    INPUT_POST,
                    'default'
                )
            );
        }
        if (null !== filter_input(INPUT_POST, 'confirmlevelup')) {
            $level = filter_input(INPUT_POST, 'level');
            // Refuse anything but the three levels and '' (use the server
            // default). A MISSING level is refused: it used to be stored as
            // '' and logged as a success (#2046).
            if (!in_array($level, array_merge([''], Resolver::PRINTER_LEVELS), true)) {
                throw new \Exception(_('Please select a printer level!'));
            }
            $this->obj->set('printerLevel', $level);
        }
    }
    /**
     * Host snapins.
     *
     * @return void
     */
    public function hostSnapins()
    {
        // Trailing 'snapin' opts this tab into the "Create New Snapin" button
        // and modal (see renderAssocCreate), so a snapin that does not exist yet
        // does not mean leaving the host page to upload it.
        $this->renderAssocTab(
            'host-snapin',
            _('Host Snapin Associations'),
            _('Snapin Name'),
            'snapin',
            'btn btn-primary float-end',
            '',
            'snapin'
        );

        $props = ' method="post" action="'
            . self::makeTabUpdateURL(
                'host-snapin',
                $this->obj->get('id')
            )
            . '" ';

        $orderButton = self::makeButton(
            'host-snapin-order-save',
            _('Save order'),
            'btn btn-primary float-end',
            $props
        );
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Snapin Run Order');
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<p class="form-text">';
        echo _(
            'Snapins run in this order. The order only changes execution when '
            . '"Abort snapin sequence on failure" is enabled for the task; '
            . 'otherwise it sets the order snapins are sent.'
        );
        echo '</p>';
        echo '<ol id="host-snapin-order-list" class="list-group"></ol>';
        echo '</div>';
        echo '<div class="card-footer">';
        echo $orderButton;
        echo '</div>';
        echo '</div>';
    }
    /**
     * Returns the associated snapins for this host in run order.
     *
     * @return void
     */
    public function getSnapinOrderList()
    {
        $snapinIDs = (array)$this->obj->get('snapins');
        $names = [];
        if (count($snapinIDs) > 0) {
            $Snapins = Route::getList('snapin', ['id' => $snapinIDs]);
            foreach ($Snapins as $Snapin) {
                $names[$Snapin->id] = $Snapin->name;
            }
        }
        $data = [];
        foreach ($snapinIDs as $snapinID) {
            // Skip ids that don't resolve to a real snapin (a stale
            // association left by a removed snapin, or a 0/blank id). They
            // are not orderable and previously rendered as a phantom "#0".
            // Mirrors setSnapinOrder()'s "< 1" guard on the save path.
            if (!isset($names[$snapinID])) {
                continue;
            }
            $data[] = [
                'id' => $snapinID,
                'name' => $names[$snapinID]
            ];
        }
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(['data' => $data]));
    }
    /**
     * Host snapin post
     *
     * @return void
     */
    public function hostSnapinPost()
    {
        $this->assocPost('addSnapin', 'removeSnapin', 'setSnapinOrder');
    }
    /**
     * Host bundles (#2707).
     *
     * Mirrors hostSnapins(): Host::addBundles()/removeBundles() stage the
     * grant and save() persists it via assocSetter().
     *
     * @return void
     */
    public function hostBundles()
    {
        // Trailing 'bundle' opts this tab into the "Create New Bundle" button
        // and modal (see renderAssocCreate), shown with bundle.create.
        $this->renderAssocTab(
            'host-bundle',
            _('Host Bundle Associations'),
            _('Bundle Name'),
            'bundle',
            'btn btn-primary float-end',
            _(
                'A bundle granted here gives this host its software, snapins '
                . 'and printers. The host\'s own links apply first, then '
                . 'its bundles in this order, then its groups\' bundles.'
            ) . ' ' . \Initiator::e(self::certificateBundleNote()),
            'bundle'
        );

        $props = ' method="post" action="'
            . self::makeTabUpdateURL(
                'host-bundle',
                $this->obj->get('id')
            )
            . '" ';

        $orderButton = self::makeButton(
            'host-bundle-order-save',
            _('Save order'),
            'btn btn-primary float-end',
            $props
        );
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Bundle Order');
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<ol id="host-bundle-order-list" class="list-group"></ol>';
        echo '</div>';
        echo '<div class="card-footer">';
        echo $orderButton;
        echo '</div>';
        echo '</div>';
        $this->hostBundleModelGrants();
    }
    /**
     * Prints the read-only card of the bundles the host's hardware model
     * grants it (#3178).
     *
     * The list is Resolver::modelBundleGrants(), the query the resolution
     * itself uses, so the card shows what the host gets after the OS
     * condition. The card needs bundle.view. The model links to its page
     * only with hardwaremodel.view.
     *
     * @return void
     */
    public function hostBundleModelGrants()
    {
        if (!Authorization::can('bundle.view')) {
            return;
        }
        $hostID = (int)$this->obj->get('id');
        $grants = Resolver::modelBundleGrants([$hostID])[$hostID] ?? [];
        $bundleNames = [];
        $modelNames = [];
        if (count($grants) > 0) {
            $bundleIDs = array_unique(array_column($grants, 'bundleID'));
            foreach (Route::getList('bundle', ['id' => $bundleIDs]) as $item) {
                $bundleNames[(int)$item->id] = (string)$item->name;
            }
            $modelIDs = array_unique(array_column($grants, 'modelID'));
            foreach (
                Route::getList('hardwaremodel', ['id' => $modelIDs]) as $item
            ) {
                $modelNames[(int)$item->id] = (string)$item->name;
            }
        }
        $linkModel = Authorization::can('hardwaremodel.view');
        echo '<div class="card card-primary card-outline" '
            . 'id="host-bundle-model-grants">';
        echo '<div class="card-header"><h4 class="card-title">'
            . \Initiator::e(_('Bundles from the hardware model'))
            . '</h4></div>';
        echo '<div class="card-body">';
        if (count($grants) < 1) {
            echo '<p class="form-text">'
                . \Initiator::e(
                    _('This host gets no bundles from a hardware model.')
                )
                . '</p>';
        } else {
            $rows = '';
            foreach ($grants as $grant) {
                $bundleID = $grant['bundleID'];
                $modelID = $grant['modelID'];
                $modelName = $modelNames[$modelID] ?? '';
                $rows .= '<tr><td>'
                    . self::entityLink(
                        'bundle',
                        $bundleID,
                        $bundleNames[$bundleID] ?? ''
                    )
                    . '</td><td>'
                    . (
                        $linkModel
                        ? self::entityLink('hardwaremodel', $modelID, $modelName)
                        : \Initiator::e($modelName)
                    )
                    . '</td></tr>';
            }
            echo self::listTable(
                'host-bundle-model-grants-table',
                [_('Bundle'), _('Hardware model')],
                $rows
            );
        }
        echo '</div>';
        echo '</div>';
    }
    /**
     * Returns the bundles this host grants, in order.
     *
     * @return void
     */
    public function getBundleOrderList()
    {
        $bundleIDs = array_map('intval', (array)$this->obj->get('bundles'));
        $names = [];
        if (count($bundleIDs) > 0) {
            foreach (Route::getList('bundle', ['id' => $bundleIDs]) as $Bundle) {
                $names[(int)$Bundle->id] = (string)$Bundle->name;
            }
        }
        $data = [];
        foreach ($bundleIDs as $bundleID) {
            // Only ids that resolve to a real bundle are orderable.
            if (!isset($names[$bundleID])) {
                continue;
            }
            $data[] = ['id' => $bundleID, 'name' => $names[$bundleID]];
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(['data' => $data])
        );
    }
    /**
     * Host bundle post
     *
     * A new bundle is staged by Host::addBundles() and persisted by save().
     * The order only renumbers grants the host already holds.
     *
     * @return void
     */
    public function hostBundlePost()
    {
        $this->assocPost(
            'addBundles',
            'removeBundles',
            'setBundleOrder',
            'bundleorder'
        );
    }
    /**
     * The certificates of this host (#4440).
     *
     * @return void
     */
    public function hostCertificates()
    {
        $this->renderCertificateTab(
            'host-certificate',
            _('Host Client Certificate Assignment'),
            _(
                'The computer trusts each certificate granted here. It also '
                . 'gets the certificates of its groups and bundles.'
            )
        );
        $this->hostCertificateResults();
    }
    /**
     * Prints the read-only card of the certificates the host gets, where each
     * comes from, and what each system of the host last reported (#4440).
     *
     * The grants are Resolver::certificateSources(), the resolution the agent
     * gets. When the agent gets no list, the card says why. It needs
     * certificate.view. A certificate with a result but no grant is listed
     * too: the computer still has it.
     *
     * @return void
     */
    public function hostCertificateResults()
    {
        if (!Authorization::can('certificate.view')) {
            return;
        }
        $hostID = (int)$this->obj->get('id');
        $problem = '';
        try {
            CertificateSet::certificatesOf($hostID);
        } catch (\PDOException $e) {
            $problem = self::databaseFault('FOG: host certificates', $e);
        } catch (\RuntimeException $e) {
            $problem = $e->getMessage();
        }
        $sources = $results = $ids = $names = [];
        $fault = '';
        try {
            $sources = Resolver::certificateSources([$hostID])[$hostID] ?? [];
            foreach (
                HardwareCatalogJson::rows(
                    'SELECT `cstCertificateID`, `cstOS`, `cstStatus`, `cstReason`, `cstChecked` '
                    . 'FROM `certificateStatus` WHERE `cstHostID` = ? ORDER BY `cstOS`',
                    [$hostID]
                ) as $row
            ) {
                $results[(int)$row['cstCertificateID']][] = $row;
            }
            $ids = array_unique(array_merge(array_keys($sources), array_keys($results)));
            if ($ids) {
                foreach (
                    HardwareCatalogJson::rows(
                        'SELECT `certID`, `certName` FROM `certificates` WHERE `certID` IN ('
                        . implode(',', array_map('intval', $ids)) . ')'
                    ) as $row
                ) {
                    $names[(int)$row['certID']] = (string)$row['certName'];
                }
            }
        } catch (\PDOException $e) {
            // The other tabs of the host still show.
            $fault = self::databaseFault('FOG: host certificate results', $e);
            $sources = $results = $ids = $names = [];
        }
        // A group or a bundle the user cannot see is named by its type only.
        // One of them can give many certificates, so each is read once.
        $known = [];
        $grantor = static function ($node, $id, $label, $hidden) use (&$known) {
            if (!isset($known[$node][$id])) {
                if (!Authorization::can($node . '.view') || !Authorization::objectInScope($node, $id)) {
                    $known[$node][$id] = \Initiator::e($hidden);
                } else {
                    $Item = 'group' === $node ? new Group($id) : new Bundle($id);
                    $known[$node][$id] = \Initiator::e($label) . ' '
                        . self::entityLink($node, $id, $Item->get('name'));
                }
            }
            return $known[$node][$id];
        };

        $rows = '';
        foreach ($ids as $id) {
            $from = [];
            foreach ($sources[$id] ?? [] as $source) {
                if ($source['bundleID']) {
                    $text = $grantor('bundle', $source['bundleID'], _('Bundle'), _('A bundle'));
                    if ($source['groupID']) {
                        $text .= ', ' . $grantor('group', $source['groupID'], _('Group'), _('A group'));
                    }
                    $from[] = $text;
                    continue;
                }
                $from[] = $source['groupID']
                    ? $grantor('group', $source['groupID'], _('Group'), _('A group'))
                    : \Initiator::e(_('This host'));
            }
            $from = $from ? implode('<br>', $from) : \Initiator::e(_('Not granted'));
            $cell = isset($names[$id])
                ? self::entityLink('certificate', $id, $names[$id])
                : \Initiator::e(sprintf(_('Certificate %d cannot be read.'), $id));
            foreach ($results[$id] ?? [null] as $result) {
                $rows .= '<tr><td>' . $cell . '</td><td>' . $from . '</td>'
                    . self::certificateResultCells($result) . '</tr>';
            }
        }

        echo '<div class="card card-primary card-outline" id="host-certificate-results">';
        echo '<div class="card-header"><h4 class="card-title">'
            . \Initiator::e(_('Certificates of this host'))
            . '</h4></div>';
        echo '<div class="card-body">';
        if ('' !== $fault) {
            echo '<div class="alert alert-warning">' . \Initiator::e($fault) . '</div>';
        } elseif ('' !== $problem) {
            echo '<div class="alert alert-warning">'
                . \Initiator::e(
                    _('The computer gets no certificate list, so its certificates do not change.')
                    . ' ' . $problem
                )
                . '</div>';
        }
        echo self::listTable(
            'host-certificate-results-table',
            [
                _('Certificate'), _('Granted by'), _('System'), _('Result'),
                _('Reason'), _('Reported')
            ],
            $rows
        );
        echo '</div>';
        echo '</div>';
    }
    /**
     * Certificates tab post.
     *
     * @return void
     */
    public function hostCertificatePost()
    {
        $this->assocPost('addCertificate', 'removeCertificate');
    }
    /**
     * The certificates list, flagged with the ones granted to this host.
     *
     * @return void
     */
    public function getCertificatesList()
    {
        $this->certificateItemsList(
            'certificateassociation',
            'certificateAssoc',
            'caCertificateID',
            'caHostID',
            'hostAssoc'
        );
    }
    /**
     * Host software.
     *
     * Mirrors hostSnapins(): software is a package a host is held to
     * (design 0003), not a one-shot run, but the assignment/order machinery
     * is the same shape -- Host::addSoftware()/removeSoftware() stage the
     * assignment, save() persists it via assocSetter(), and
     * Host::appendSoftwareSequence()/setSoftwareOrder() manage the order the
     * agent applies packages in.
     *
     * @return void
     */
    public function hostSoftware()
    {
        $this->_softwareLevelCard();
        // One card, one grid: this host's own links in run order, then what
        // it inherits from its groups. getSoftwareGrid() fills it.
        $this->renderSoftwareGrid(
            'host-software',
            'host',
            _(
                'The order software is applied in when the agent '
                . 'reconciles this host: this host\'s own entries first, '
                . 'then each group\'s. The action comes from this host if '
                . 'it sets one, else from the first group that sets one, '
                . 'else from the package.'
            )
        );
    }
    /**
     * Draws the Software Management Level card above the Software grid.
     *
     * Two radios, like the printer level card: Assigned ('') and Exclusive.
     * Under them sits the Exclusive preview, shown by fog.host.edit.js only
     * while Exclusive is selected. The preview is built from the agent's last
     * report and the SAVED assignments, so it does not follow an unsaved edit
     * of the grid below.
     *
     * @return void
     */
    private function _softwareLevelCard()
    {
        $hostID = (int)$this->obj->get('id');
        $level = SoftwareSet::levelOf($this->obj);
        $e = function ($text) {
            return \Initiator::e($text);
        };
        $props = ' method="post" action="'
            . $e(self::makeTabUpdateURL('host-software', $hostID))
            . '" ';
        $backends = array_keys(Software::BACKENDS);
        $facts = (array)self::$DB->query(
            'SELECT `hsName` AS `name`, `hsSource` AS `source`, '
            . '`hsVersion` AS `version` FROM `hostSoftware` '
            . 'WHERE `hsHostID` = :host AND `hsRemovedAt` IS NULL '
            . 'AND `hsSource` IN (\'' . implode("','", $backends) . '\')',
            [],
            [':host' => $hostID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // The backends with an open fact row, in the server's backend order.
        $reported = array_values(
            array_intersect($backends, array_column($facts, 'source'))
        );
        // What the host gets and what the agent retains: the same split
        // desired() sends. The preview has no agent request, so every
        // enabled entry counts as gets.
        $gets = [];
        $retained = [];
        $resolved = $this->_resolvedSoftware($hostID);
        if (null !== $resolved) {
            list($gets, $retained) = SoftwareSet::splitResolved(
                $resolved,
                SoftwareGrid::entries(Route::getList('software')),
                true
            );
        }
        $preview = SoftwareGrid::exclusivePreview($facts, $gets, $retained);

        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header"><h4 class="card-title">';
        echo _('Software Management Level');
        echo '</h4></div>';
        echo '<div class="card-body">';
        $choices = [
            ['software-level-assigned', '', _(
                'Assigned: install and remove only what this host gets'
            )],
            ['software-level-exclusive', SoftwareSet::LEVEL_EXCLUSIVE, _(
                'Exclusive: also uninstall backend packages this host does '
                . 'not get'
            )]
        ];
        foreach ($choices as $choice) {
            echo '<div class="form-check">';
            echo self::makeLabel(
                '',
                $choice[0],
                self::makeInput(
                    'software-level',
                    'softwarelevel',
                    '',
                    'radio',
                    $choice[0],
                    $choice[1],
                    false,
                    false,
                    -1,
                    -1,
                    ($choice[1] === $level ? 'checked' : '')
                    . self::fogField('softwareLevel')
                )
                . ' ' . $e($choice[2])
            );
            echo '</div>';
        }
        echo '<div id="software-level-preview" class="mt-3'
            . (SoftwareSet::LEVEL_EXCLUSIVE === $level ? '' : ' d-none')
            . '">';
        if (null === $resolved) {
            echo '<p class="form-text">'
                . $e(_('The effective software could not be loaded.'))
                . '</p>';
        } else {
            if (count($facts) < 1) {
                echo '<p class="form-text">'
                    . $e(
                        _(
                            'The agent has not reported its backend packages '
                            . 'yet. That needs a fog-agent with Exclusive '
                            . 'support.'
                        )
                    )
                    . '</p>';
            } else {
                echo '<p class="mb-1">'
                    . $e(
                        sprintf(
                            _('Exclusive would remove up to %d package(s):'),
                            count($preview)
                        )
                    )
                    . '</p>';
                echo '<ul class="mb-1" style="max-height: 15em; overflow: auto">';
                foreach ($preview as $row) {
                    echo '<li>' . $e(Software::BACKENDS[$row['source']] . ': ' . $row['name'])
                        . '</li>';
                }
                echo '</ul>';
                // Which backends the count rests on: a backend with no
                // open rows has not reported, or has nothing installed.
                $missing = array_values(array_diff($backends, $reported));
                echo '<p class="form-text mb-1">'
                    . $e(
                        sprintf(
                            _('Counted from: %s.'),
                            implode(', ', $reported)
                        )
                        . (count($missing) > 0
                            ? ' ' . sprintf(
                                _('Not reported yet: %s.'),
                                implode(', ', $missing)
                            )
                            : '')
                    )
                    . '</p>';
            }
            echo '<p class="form-text">'
                . $e(
                    _(
                        'Based on the agent\'s last report and the saved '
                        . 'assignments. The agent keeps Chocolatey, its '
                        . 'extensions, dependencies of assigned packages, '
                        . 'snap bases and content providers, and the apps '
                        . 'the OS shipped with (such as Firefox on Ubuntu), '
                        . 'so it can remove fewer.'
                    )
                )
                . '</p>';
        }
        echo '</div>';
        echo '</div>';
        if (Authorization::can('host.edit')) {
            echo '<div class="card-footer">';
            echo self::makeButton(
                'software-level-send',
                _('Update'),
                'btn btn-primary float-end',
                $props . ' type="button" data-dirty="'
                . $e(_('Save or undo the software changes below first.'))
                . '" '
            );
            echo '</div>';
        }
        echo '</div>';
    }
    /**
     * Resolves this host's software with the link detail
     * (Resolver::resolveSoftwareDetail()).
     *
     * @param int $hostID the host
     *
     * @return array|null the host's links in run order, or null when the
     *                    resolver fails
     */
    private function _resolvedSoftware($hostID)
    {
        try {
            return Resolver::resolveSoftwareDetail([$hostID])[$hostID] ?? [];
        } catch (\Exception $e) {
            return null;
        }
    }
    /**
     * Returns the Software tab grid: this host's links, then what it
     * inherits, and the entries the Link modal can offer.
     *
     * A GET, so the 'get' prefix makes it view permission
     * (Authorization::_subToAction). The rows are built by
     * SoftwareGrid::hostRows(), which has no database in it; this method
     * only reads the inputs. When the Resolver fails the answer is a 500
     * rather than a grid that marks every entry superseded.
     *
     * @return void
     */
    public function getSoftwareGrid()
    {
        $hostID = (int)$this->obj->get('id');
        $resolved = $this->_resolvedSoftware($hostID);
        if (null === $resolved) {
            $this->jsonSend(
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                json_encode(
                    ['error' => _('The effective software could not be loaded.')]
                )
            );
        }
        $links = SoftwareGrid::links(
            Route::getList(
                'softwareassociation',
                ['hostID' => $hostID],
                'AND',
                'sequence'
            )
        );
        $software = SoftwareGrid::entries(Route::getList('software'));
        $groupIDs = [];
        foreach ($resolved as $row) {
            if ((int)$row['groupID'] > 0) {
                $groupIDs[] = (int)$row['groupID'];
            }
        }
        $groupNames = [];
        if (count($groupIDs) > 0) {
            foreach (
                Route::getList(
                    'group',
                    ['id' => array_values(array_unique($groupIDs))]
                ) as $Group
            ) {
                $groupNames[(int)$Group->id] = (string)$Group->name;
            }
        }
        // The bundle names for the state source label: one lookup for the
        // distinct bundle ids of the whole grid.
        $bundleIDs = [];
        foreach ($resolved as $row) {
            if ((int)($row['bundleID'] ?? 0) > 0) {
                $bundleIDs[] = (int)$row['bundleID'];
            }
        }
        $bundleNames = [];
        if (count($bundleIDs) > 0) {
            foreach (
                Route::getList(
                    'bundle',
                    ['id' => array_values(array_unique($bundleIDs))]
                ) as $Bundle
            ) {
                $bundleNames[(int)$Bundle->id] = (string)$Bundle->name;
            }
            // A bundle with no name (deleted since the state was set) reads
            // "(bundle #5)" in the label, not "(bundle )".
            foreach (array_unique($bundleIDs) as $bundleID) {
                if ('' === ($bundleNames[$bundleID] ?? '')) {
                    $bundleNames[$bundleID] = '#' . $bundleID;
                }
            }
        }
        $statuses = [];
        foreach (
            Route::getList('softwarestatus', ['hostID' => $hostID]) as $stat
        ) {
            $statuses[(int)$stat->softwareID] = [
                'status' => $stat->status,
                'installedVersion' => $stat->installedVersion,
                'checked' => $stat->checked
            ];
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'data' => SoftwareGrid::hostRows(
                        $links,
                        $software,
                        $resolved,
                        $groupNames,
                        $statuses,
                        $bundleNames
                    ),
                    'available' => SoftwareGrid::available(
                        $software,
                        array_column($links, 'id')
                    )
                ]
            )
        );
    }
    /**
     * Host software post
     *
     * @return void
     */
    public function hostSoftwarePost()
    {
        $this->assocPost('addSoftware', 'removeSoftware', 'setSoftwareOrder', 'softwareorder');
        // The software management level (a host column, never a group
        // grant). A missing or unknown level is refused rather than stored.
        if (null !== filter_input(INPUT_POST, 'confirmlevel')) {
            $level = SoftwareSet::requireLevel(
                filter_input(INPUT_POST, 'softwarelevel')
            );
            $this->obj->set('softwareLevel', $level);
        }
        // The order and the per-item states post together (one request), so
        // the states are applied here after assocPost()'s order branch.
        $states = filter_input(
            INPUT_POST,
            'softwarestate',
            FILTER_DEFAULT,
            FILTER_REQUIRE_ARRAY
        );
        if (is_array($states) && count($states) > 0) {
            $this->obj->setSoftwareStates($states);
        }
    }
    /**
     * Display's the host service stuff
     *
     * @return void
     */
    public function hostModules()
    {
        // Association Area
        // ADR 0038: a module is a switch with three states, not a link that
        // exists or does not. The per-row control is a select rather than a
        // checkbox, so "off" can be said out loud -- unticking used to
        // delete the row, which now means "unstated" and lets a group grant
        // turn the module back on.
        $this->renderAssocTab(
            'host-module',
            _('Host Module Associations'),
            _('Module Name'),
            'module',
            'btn btn-primary float-end',
            _('Disabled items are not displayed. Legacy items are removed.')
            . ' '
            . _('Not set follows the module default, and a group may also enable '
            . 'this module. Off is the '
            . 'host\'s own answer and no group can override it.'),
            '',
            '',
            true,
            _('State')
        );

        $props = ' method="post" action="'
            . self::makeTabUpdateURL(
                'host-module',
                $this->obj->get('id')
            )
            . '" ';

        $labelClass = 'col-sm-3 col-form-label';
        // Auto Log Out
        $aloEnabled = self::getSetting('FOG_CLIENT_AUTOLOGOFF_ENABLED');
        if ($aloEnabled) {
            $buttons = self::makeButton(
                'host-alo-send',
                _('Update'),
                'btn btn-primary float-end',
                $props
            );
            $tme = filter_input(INPUT_POST, 'tme');
            if (!$tme) {
                $tme = $this->obj->getAlo();
            }
            if (!$tme) {
                $tme = 0;
            }
            $fields = [
                self::makeLabel(
                    $labelClass,
                    'tme',
                    _('Auto Logout Time')
                    . '<br/>('
                    . _('in minutes')
                    . ')'
                ) => self::makeInput(
                    'form-control',
                    'tme',
                    '',
                    'number',
                    'tme',
                    $tme,
                    false,
                    false,
                    -1,
                    -1,
                    self::fogNoField()
                )
            ];

            self::$HookManager->processEvent(
                'HOST_ALO_FIELDS',
                [
                    'fields' => &$fields,
                    'buttons' => &$buttons,
                    'Host' => &$this->obj
                ]
            );

            $rendered = self::formFields($fields);
            unset($fields);

            echo '<div class="card card-warning card-outline">';
            echo '<div class="card-header">';
            echo '<h4 class="card-title">';
            echo _('Auto Logout Settings');
            echo '</h4>';
            echo '<p class="form-text">';
            echo _('Minimum time limit for Auto Logout to become active is 5 minutes.');
            echo '</p>';
            echo '</div>';
            echo '<div class="card-body">';
            echo self::makeFormTag(
                '',
                'host-alo-form',
                self::makeTabUpdateURL(
                    'host-module',
                    $this->obj->get('id')
                ),
                'post',
                'application/x-www-form-urlencoded',
                true
            );
            echo $rendered;
            echo '</form>';
            echo '</div>';
            echo '<div class="card-footer">';
            echo $buttons;
            echo '</div>';
            echo '</div>';
        }
    }
    /**
     * Update the actual thing.
     *
     * @return void
     */
    public function hostModulePost()
    {
        self::checkAuthAndCSRF();
        // NOT assocPost('addModule', 'removeModule'). Those go through the
        // `modules` array and assocSetter, which can only insert a row or
        // delete one -- it has no way to write a row that exists and means
        // OFF, which is the state ADR 0038 adds. Every write from this tab
        // therefore goes through Host::setModuleState(), including the two
        // bulk buttons, so the tab has exactly one writer and `modules` is
        // never marked dirty from here.
        //
        // The wire shape is the association tab's own, unchanged, so the
        // bulk buttons keep working with no client change:
        //   confirmadd + additems[]  -> ON
        //   confirmdel + remitems[]  -> unstated (the row is removed)
        // plus this tab's own third state:
        //   confirmmodulestate + moduleid + state
        if (isset($_POST['confirmadd'])) {
            $items = filter_input_array(
                INPUT_POST,
                ['additems' => ['flags' => FILTER_REQUIRE_ARRAY]]
            );
            $this->obj->setModuleState((array)$items['additems'], 1);
        }
        if (isset($_POST['confirmdel'])) {
            $items = filter_input_array(
                INPUT_POST,
                ['remitems' => ['flags' => FILTER_REQUIRE_ARRAY]]
            );
            $this->obj->setModuleState((array)$items['remitems'], null);
        }
        if (isset($_POST['confirmmodulestate'])) {
            $moduleID = (int)filter_input(INPUT_POST, 'moduleid');
            $state = filter_input(INPUT_POST, 'state');
            // Three spellings, and anything else is refused rather than
            // guessed at: a state this endpoint does not recognize must not
            // silently become one it does.
            $states = ['on' => 1, 'off' => 0, 'unset' => null];
            if (!array_key_exists((string)$state, $states)) {
                throw new \Exception(_('Unknown module state'));
            }
            $this->obj->setModuleState([$moduleID], $states[(string)$state]);
        }
        if (isset($_POST['confirmalosend'])) {
            $tme = (int)filter_input(INPUT_POST, 'tme');
            // HostAutoLogout::MIN_MINUTES, not the literal it was spelled as.
            // The same rule is stated in three other places -- the host page's
            // own validator, the group page's constant, and the data-alo-min
            // the group form hands the browser -- and this was the one copy
            // that would not move if the minimum ever changed. Below the
            // minimum means OFF, which is the existing behavior.
            if ($tme < HostAutoLogout::MIN_MINUTES) {
                $tme = 0;
            }
            $this->obj->setAlo($tme);
        }
    }
    /**
     * Generates the powermanagement display items.
     *
     * @return void
     */
    public function hostPowermanagement()
    {
        // The powermanagement table.
        $this->headerData = [
            _('Cron Schedule'),
            _('Action')
        ];
        $this->attributes = [
            [],
            []
        ];
        $buttons = '';
        // A plain button, not a split button. The second half of the split
        // was "Create New Immediate", and an immediate shut down, restart or
        // wake is a TASK: it acts on the machine now and leaves nothing
        // behind it. It is asked for from Queue Task on this same page, in
        // the Power pane, alongside every other one-off. This tab is for
        // SCHEDULES, which is what its card says it is.
        $scheduleButton = self::makeButton(
            'scheduleBtn',
            _('Create New Scheduled'),
            'btn btn-primary float-end'
        );
        $props = ' method="post" action="'
            . self::makeTabUpdateURL(
                'host-powermanagement',
                $this->obj->get('id')
            )
            . '" ';
        $buttons .= self::makeButton(
            'pm-delete',
            _('Delete selected'),
            'btn btn-danger float-start',
            $props
        );
        $scheduleModalBtns = self::makeButton(
            'scheduleCancelBtn',
            _('Cancel'),
            'btn btn-outline-secondary float-start',
            'data-bs-dismiss="modal"'
        );
        $scheduleModalBtns .= self::makeButton(
            'scheduleCreateBtn',
            _('Create'),
            'btn btn-outline-secondary float-end',
            $props
        );
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Scheduled Power Management Tasks');
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        $this->render(
            12,
            'host-powermanagement-table',
            $buttons . $scheduleButton
        );
        echo '</div>';
        echo '<div class="card-footer">';
        echo self::makeModal(
            'scheduleModal',
            _('Create Scheduled Power task'),
            $this->newPMDisplay(false),
            $scheduleModalBtns,
            '',
            'primary'
        );
        echo '</div>';
        echo '</div>';
    }
    /**
     * Host power management post: create and delete SCHEDULES.
     *
     * Nothing here fires an immediate action, and that is the point. This
     * sub is named `powermanagement`, which Authorization::_subToAction()
     * resolves to host.EDIT on a POST -- so anything reachable through it is
     * gated as "may change this host's settings". A schedule is exactly
     * that, and it matches the group side, where granting one is group.edit.
     *
     * An immediate shut down, restart or wake is not: it acts on the machine
     * now. Those live on taskPowerMulti, whose `task` prefix puts them
     * behind host.TASK, and are asked for from Queue Task. Two paths used to
     * create an on-demand row here -- `pmaddod`, behind "Create New
     * Immediate", and a `pmupdate` branch that no page had posted to in
     * years but that could still flip a saved schedule to on-demand. Both
     * are gone, and the insert pins onDemand to 0 rather than trusting that
     * they stay gone.
     *
     * @return void
     */
    public function hostPowermanagementPost()
    {
        self::checkAuthAndCSRF();
        $flags = ['flags' => FILTER_REQUIRE_ARRAY];
        if (isset($_POST['pmadd'])) {
            $min = trim(
                (string)filter_input(
                    INPUT_POST,
                    'scheduleCronMin'
                )
            );
            $hour = trim(
                (string)filter_input(
                    INPUT_POST,
                    'scheduleCronHour'
                )
            );
            $dom = trim(
                (string)filter_input(
                    INPUT_POST,
                    'scheduleCronDOM'
                )
            );
            $month = trim(
                (string)filter_input(
                    INPUT_POST,
                    'scheduleCronMonth'
                )
            );
            $dow = trim(
                (string)filter_input(
                    INPUT_POST,
                    'scheduleCronDOW'
                )
            );
            $action = trim(
                (string)filter_input(
                    INPUT_POST,
                    'action'
                )
            );
            $min = FOGCron::_sanitizeCronField($min);
            $hour = FOGCron::_sanitizeCronField($hour);
            $dom = FOGCron::_sanitizeCronField($dom);
            $month = FOGCron::_sanitizeCronField($month);
            $dow = FOGCron::_sanitizeCronField($dow);
            FOGCron::validate($min, $hour, $dom, $month, $dow);
            (new PowerManagement())
                ->set('hostID', $this->obj->get('id'))
                ->set('min', $min)
                ->set('hour', $hour)
                ->set('dom', $dom)
                ->set('month', $month)
                ->set('dow', $dow)
                // Always a schedule. This sub is gated host.EDIT by the
                // naming convention in Authorization::_subToAction(), and an
                // on-demand row is an immediate shut down of the machine --
                // which is a task, and belongs behind host.TASK. The one
                // endpoint that creates them is taskPowerMulti, whose name
                // is what puts it there.
                ->set('onDemand', 0)
                ->set('action', $action)
                ->save();
        }
        if (isset($_POST['pmdelete'])) {
            $pmid = filter_input_array(
                INPUT_POST,
                ['rempowermanagements' => $flags]
            );
            $pmid = (array)$pmid['rempowermanagements'];
            Route::assertRowsVisible('powermanagement', $pmid);
            // Only the schedules of the host this page edits (#3485).
            $own = [
                'id' => $pmid,
                'hostID' => $this->obj->get('id')
            ];
            if (!Route::getIds('powermanagement', $own)) {
                throw new \Exception(_('This host has none of the selected schedules.'));
            }
            Route::deletemass('powermanagement', $own);
        }
    }
    /**
     * Displays Host Inventory
     *
     * @param bool $static This is if we're displaying the static items
     *
     * @return void
     */
    public function hostInventory($static = false)
    {
        $props = ' method="post" action="'
            . self::makeTabUpdateURL(
                'host-inventory',
                $this->obj->get('id')
            )
            . '" ';
        $cpus = ['cpuman', 'cpuversion'];
        foreach ($cpus as &$x) {
            $this->obj->get('inventory')
                ->set(
                    $x,
                    implode(
                        ' ',
                        array_unique(
                            explode(
                                ' ',
                                $this->obj->get('inventory')->get($x)
                            )
                        )
                    )
                )
                ->set('hostID', $this->obj->get('id'));
            unset($x);
        }
        $Inv = $this->obj->get('inventory');
        $puser = $Inv->get('primaryUser');
        $other1 = $Inv->get('other1');
        $other2 = $Inv->get('other2');
        $sysman = $Inv->get('sysman');
        $sysprod = $Inv->get('sysproduct');
        $sysver = $Inv->get('sysversion');
        $sysser = $Inv->get('sysserial');
        $systype = $Inv->get('systype');
        $sysuuid = $Inv->get('sysuuid');
        $biosven = $Inv->get('biosvendor');
        $biosver = $Inv->get('biosversion');
        $biosdate = $Inv->get('biosdate');
        $mbman = $Inv->get('mbman');
        $mbprod = $Inv->get('mbproductname');
        $mbver = $Inv->get('mbversion');
        $mbser = $Inv->get('mbserial');
        $mbast = $Inv->get('mbasset');
        $cpuman = $Inv->get('cpuman');
        $cpuver = $Inv->get('cpuversion');
        $cpucur = $Inv->get('cpucurrent');
        $cpumax = $Inv->get('cpumax');
        $mem = $Inv->getMem();
        $hdmod = $Inv->get('hdmodel');
        $hdfirm = $Inv->get('hdfirmware');
        $hdser = $Inv->get('hdserial');
        $caseman = $Inv->get('caseman');
        // 'casever', not 'caseversion'. Inventory declares the key as
        // casever; get() returns false for a key the model does not have,
        // so the Chassis Version input has rendered empty for every host.
        $casever = $Inv->get('casever');
        $caseser = $Inv->get('caseserial');
        $caseast = $Inv->get('caseasset');
        $gpus = Inventory::getGpus($Inv->get('gpuvendors'), $Inv->get('gpuproducts'));

        $labelClass = 'col-sm-3 col-form-label';

        $buttons = '';

        if (!$static) {
            $fields = [
                self::makeLabel(
                    $labelClass,
                    'pu',
                    _('Primary User')
                ) => self::makeInput(
                    'form-control',
                    'pu',
                    _('Primary User'),
                    'text',
                    'pu',
                    $puser,
                    false,
                    false,
                    -1,
                    -1,
                    self::fogNoField()
                )
            ];
            // The two Other Tags come from the helper Host create uses too.
            $fields += $this->_otherTagFields($labelClass, $other1, $other2);
            $buttons = self::makeButton(
                'host-inventory-send',
                _('Update'),
                'btn btn-primary float-end'
            );
            // The hardware model of the host (#2651, ADR 0056). Saved
            // through the host edit post, so host.edit and no other
            // permission. Drawn only for a holder of host.edit: the model
            // names are listed for the people who may set one.
            if (Authorization::can('host.edit')) {
                $fields[self::makeLabel(
                    $labelClass,
                    'hardwaremodel',
                    _('Hardware model')
                )] = $this->_hardwareModelSelect($this->obj);
            }
        } else {
            $fields = [
                self::makeLabel(
                    $labelClass,
                    'inventory-manufacturer',
                    _('System Manufacturer')
                ) => self::makeInput(
                    'form-control',
                    'inventory-manufacturer',
                    '',
                    'text',
                    '',
                    $sysman,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-system-product',
                    _('System Product')
                ) => self::makeInput(
                    'form-control',
                    'inventory-system-product',
                    '',
                    'text',
                    '',
                    $sysprod,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-system-version',
                    _('System Version')
                ) => self::makeInput(
                    'form-control',
                    'inventory-system-version',
                    '',
                    'text',
                    '',
                    $sysver,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-system-serial',
                    _('System Serial')
                ) => self::makeInput(
                    'form-control',
                    'inventory-system-serial',
                    '',
                    'text',
                    '',
                    $sysser,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-system-uuid',
                    _('System UUID')
                ) => self::makeInput(
                    'form-control',
                    'inventory-system-uuid',
                    '',
                    'text',
                    '',
                    \Initiator::e($sysuuid),
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-system-type',
                    _('System Type')
                ) => self::makeInput(
                    'form-control',
                    'inventory-system-type',
                    '',
                    'text',
                    '',
                    $systype,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-bios-vendor',
                    _('BIOS Vendor')
                ) => self::makeInput(
                    'form-control',
                    'inventory-bios-vendor',
                    '',
                    'text',
                    '',
                    $biosven,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-bios-version',
                    _('BIOS Version')
                ) => self::makeInput(
                    'form-control',
                    'inventory-bios-version',
                    '',
                    'text',
                    '',
                    $biosver,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-bios-date',
                    _('BIOS Date')
                ) => self::makeInput(
                    'form-control',
                    'inventory-bios-date',
                    '',
                    'text',
                    '',
                    $biosdate,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-motherboard-manufacturer',
                    _('Motherboard Manufacturer')
                ) => self::makeInput(
                    'form-control',
                    'inventory-motherboard-manufacturer',
                    '',
                    'text',
                    '',
                    $mbman,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-motherboard-productname',
                    _('Motherboard Product Name')
                ) => self::makeInput(
                    'form-control',
                    'inventory-motherboard-productname',
                    '',
                    'text',
                    '',
                    $mbprod,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-motherboard-version',
                    _('Motherboard Version')
                ) => self::makeInput(
                    'form-control',
                    'inventory-motherboard-version',
                    '',
                    'text',
                    '',
                    $mbver,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-motherboard-serial-number',
                    _('Motherboard Serial Number')
                ) => self::makeInput(
                    'form-control',
                    'inventory-motherboard-serial-number',
                    '',
                    'text',
                    '',
                    $mbser,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-motherboard-asset-tag',
                    _('Motherboard Asset Tag')
                ) => self::makeInput(
                    'form-control',
                    'inventory-motherboard-asset-tag',
                    '',
                    'text',
                    '',
                    $mbast,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-cpu-manufacturer',
                    _('CPU Manufacturer')
                ) => self::makeInput(
                    'form-control',
                    'inventory-cpu-manufacturer',
                    '',
                    'text',
                    '',
                    $cpuman,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-cpu-version',
                    _('CPU Version')
                ) => self::makeInput(
                    'form-control',
                    'inventory-cpu-version',
                    '',
                    'text',
                    '',
                    $cpuver,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-cpu-normal-speed',
                    _('CPU Normal Speed')
                ) => self::makeInput(
                    'form-control',
                    'inventory-cpu-normal-speed',
                    '',
                    'text',
                    '',
                    $cpucur,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-cpu-max-speed',
                    _('CPU Max Speed')
                ) => self::makeInput(
                    'form-control',
                    'inventory-cpu-max-speed',
                    '',
                    'text',
                    '',
                    $cpumax,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-memory',
                    _('Memory')
                ) => self::makeInput(
                    'form-control',
                    'inventory-memory',
                    '',
                    'text',
                    '',
                    $mem,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-hard-drive-model',
                    _('Hard Drive Model')
                ) => self::makeInput(
                    'form-control',
                    'inventory-hard-drive-model',
                    '',
                    'text',
                    '',
                    $hdmod,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-hard-drive-firmware',
                    _('Hard Drive Firmware')
                ) => self::makeInput(
                    'form-control',
                    'inventory-hard-drive-firmware',
                    '',
                    'text',
                    '',
                    $hdfirm,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-hard-drive-serial-number',
                    _('Hard Drive Serial Number')
                ) => self::makeInput(
                    'form-control',
                    'inventory-hard-drive-serial-number',
                    '',
                    'text',
                    '',
                    $hdser,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-chassis-manufacturer',
                    _('Chassis Manufacturer')
                ) => self::makeInput(
                    'form-control',
                    'inventory-chassis-manufacturer',
                    '',
                    'text',
                    '',
                    $caseman,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-chassis-version',
                    _('Chassis Version')
                ) => self::makeInput(
                    'form-control',
                    'inventory-chassis-version',
                    '',
                    'text',
                    '',
                    $casever,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-chassis-serial-number',
                    _('Chassis Serial Number')
                ) => self::makeInput(
                    'form-control',
                    'inventory-chassis-serial-number',
                    '',
                    'text',
                    '',
                    $caseser,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                ),
                self::makeLabel(
                    $labelClass,
                    'inventory-chassis-asset-tag',
                    _('Chassis Asset Tag')
                ) => self::makeInput(
                    'form-control',
                    'inventory-chassis-asset-tag',
                    '',
                    'text',
                    '',
                    $caseast,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                )
            ];
            foreach ($gpus as $i => list($gpuVendor, $gpuProduct)) {
                $fields[
                    self::makeLabel(
                        $labelClass,
                        'inventory-gpu-vendor-' . $i,
                        sprintf(_('GPU-%d Vendor'), $i)
                    )
                ] = self::makeInput(
                    'form-control',
                    'inventory-gpu-vendor-' . $i,
                    '',
                    'text',
                    '',
                    $gpuVendor,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                );
                $fields[
                    self::makeLabel(
                        $labelClass,
                        'inventory-gpu-product-' . $i,
                        sprintf(_('GPU-%d Product'), $i)
                    )
                ] = self::makeInput(
                    'form-control',
                    'inventory-gpu-product-' . $i,
                    '',
                    'text',
                    '',
                    $gpuProduct,
                    false,
                    false,
                    -1,
                    -1,
                    '',
                    true
                );
            }
        }

        self::$HookManager->processEvent(
            'HOST_INVENTORY_FIELDS_' . (!$static ? 'EDITABLE' : 'STATIC'),
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'Host' => &$this->obj
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);

        if (!$static) {
            echo self::makeFormTag(
                '',
                'host-inventory-form',
                self::makeTabUpdateURL(
                    'host-inventory',
                    $this->obj->get('id')
                ),
                'post',
                'application/x-www-form-urlencoded',
                true
            );
        }
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Host Inventory');
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo $rendered;
        echo '</div>';
        echo '<div class="card-footer">';
        echo $buttons;
        echo '</div>';
        echo '</div>';
        if (!$static) {
            echo '</form>';
        }
    }
    /**
     * The two Other Tag inputs, for Host edit -> Inventory and Host create.
     *
     * One place for both forms, so a label or a field change reaches both.
     *
     * @param string $labelClass The label class of the form.
     * @param string $other1     The value of Other Tag #1.
     * @param string $other2     The value of Other Tag #2.
     *
     * @return array label => input
     */
    private function _otherTagFields($labelClass, $other1, $other2)
    {
        [$l1, $l2] = self::otherTagLabels();
        $fields = [];
        foreach ([1 => $other1, 2 => $other2] as $n => $value) {
            $name = 'other' . $n;
            $label = \Initiator::e($n === 1 ? $l1 : $l2);
            $fields[self::makeLabel($labelClass, $name, $label)]
                = self::makeInput(
                    'form-control',
                    $name,
                    '',
                    'text',
                    $name,
                    $value,
                    false,
                    false,
                    -1,
                    -1,
                    self::fogNoField()
                );
        }
        return $fields;
    }
    /**
     * The inventory fields of the Host create forms: the hardware model and
     * both Other Tags (#3205). The same inputs Host edit -> Inventory draws.
     * Drawn only for a holder of host.create, the verb of the form.
     *
     * @return array label => input
     */
    private function _createInventoryFields()
    {
        if (!Authorization::can('host.create')) {
            return [];
        }
        $labelClass = 'col-sm-3 col-form-label';
        $fields = $this->_otherTagFields(
            $labelClass,
            (string)filter_input(INPUT_POST, 'other1'),
            (string)filter_input(INPUT_POST, 'other2')
        );
        $fields[self::makeLabel(
            $labelClass,
            'hardwaremodel',
            _('Hardware model')
        )] = $this->_hardwareModelSelect();
        return $fields;
    }
    /**
     * Writes what the create form posted for the inventory fields onto a new
     * host (#3205). Call it before the host is inserted: the model rides the
     * host row, and the tags go to the inventory row later through
     * _saveCreateTags().
     *
     * A model chosen here is a manual choice, the same as on Host edit, so
     * _setHardwareModel() sets the Manual flag. Automatic or no field leaves
     * the host as it was. Nothing happens without host.create.
     *
     * @param Host $host The new host, not yet inserted.
     *
     * @return array the two tags to save after the insert
     */
    private function _applyCreateInventory(Host $host)
    {
        if (!Authorization::can('host.create')) {
            return ['', ''];
        }
        $choice = filter_input(INPUT_POST, 'hardwaremodel');
        if (is_string($choice) && '' !== $choice && 'auto' !== $choice) {
            $this->_setHardwareModelOn($host, $choice);
        }
        return [
            trim((string)filter_input(INPUT_POST, 'other1')),
            trim((string)filter_input(INPUT_POST, 'other2'))
        ];
    }
    /**
     * Saves the Other Tags of a new host to its inventory row (#3205). Writes
     * no row when both are empty, so a host created without them is the same
     * as before.
     *
     * @param Host   $host   The inserted host.
     * @param string $other1 Other Tag #1.
     * @param string $other2 Other Tag #2.
     *
     * @return void
     */
    private function _saveCreateTags(Host $host, $other1, $other2)
    {
        if ('' === $other1 && '' === $other2) {
            return;
        }
        $saved = false;
        try {
            $saved = (new Inventory())
                ->set('hostID', $host->get('id'))
                ->set('other1', $other1)
                ->set('other2', $other2)
                ->save();
        } catch (\Exception $e) {
            $saved = false;
        }
        if (!$saved) {
            // The host exists. Say so, so a second submit is not a surprise.
            throw new \Exception(
                _('The host was added, but its Other Tags were not saved.')
            );
        }
    }
    /**
     * The Hardware model select of the Inventory tab (#2651).
     *
     * The first option is Automatic and names what the rules give the host
     * now, with the reason when they give none. The second is None, which
     * pins the host to no model. Then each model. The value is auto, none or
     * a model id (hostInventoryPost() reads it).
     *
     * @return string
     */
    private function _hardwareModelSelect(?Host $host = null)
    {
        $catalog = HardwareModelAssignment::catalog();
        if (null === $host) {
            // Host create: no inventory yet, so the rules have nothing to
            // match. Automatic leaves the choice to inventory, later.
            $auto = _('Automatic');
        } else {
            $Inv = $host->get('inventory');
            $found = HardwareModelMatcher::match(
                (string)$Inv->get('sysman'),
                [
                    'sysproduct' => (string)$Inv->get('sysproduct'),
                    'sysversion' => (string)$Inv->get('sysversion'),
                    'mbproductname' => (string)$Inv->get('mbproductname'),
                    'sysserial' => (string)$Inv->get('sysserial'),
                    'caseasset' => (string)$Inv->get('caseasset')
                ],
                $catalog
            );
            if (null !== $found['modelID']
                && isset($catalog['models'][$found['modelID']])
            ) {
                $auto = sprintf(
                    _('Automatic (now: %s)'),
                    $catalog['models'][$found['modelID']]
                );
            } else {
                $auto = sprintf(
                    _('Automatic (now: none, %s)'),
                    HardwareModelManagement::reasonLabel($found['reason'])
                );
            }
        }
        $options = ['auto' => $auto, 'none' => _('None')];
        $names = (array)$catalog['models'];
        asort($names, SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($names as $id => $name) {
            $options[(string)$id] = $name;
        }
        if (null === $host) {
            // A rejected create posts the choice back. Keep it.
            $posted = filter_input(INPUT_POST, 'hardwaremodel');
            $selected = is_string($posted) && isset($options[$posted])
                ? $posted : 'auto';
        } else {
            $modelID = (int)$host->get('hardwareModelID');
            if (!(int)$host->get('hardwareModelManual')) {
                $selected = 'auto';
            } elseif ($modelID > 0) {
                $selected = (string)$modelID;
            } else {
                $selected = 'none';
            }
        }
        // A value the page sends back is auto, none or a model id, and the
        // model is the choice of the person, so this is not one column. The
        // post writes the id and the Manual flag together.
        $html = '<select class="form-control" id="hardwaremodel" '
            . 'name="hardwaremodel"' . self::fogNoField() . '>';
        foreach ($options as $value => $label) {
            $html .= '<option value="' . \Initiator::e((string)$value) . '"'
                . ((string)$value === $selected ? ' selected' : '')
                . '>' . \Initiator::e($label) . '</option>';
        }
        return $html . '</select>';
    }
    /**
     * Sets the hardware model of the host from the Inventory tab select.
     *
     * Automatic clears the model and the Manual flag, so inventory and Apply
     * rules now may set it. None clears the model and sets the flag, so the
     * host stays without one. A model id sets both. Host::save() refuses an id
     * that names no model with a 400.
     *
     * @param string $choice auto, none or a model id
     *
     * @return void
     */
    private function _setHardwareModel($choice)
    {
        $this->_setHardwareModelOn($this->obj, $choice);
    }
    /**
     * Sets the hardware model on a host from a form choice.
     *
     * @param Host   $host   The host.
     * @param string $choice auto, none or a model id
     *
     * @return void
     */
    private function _setHardwareModelOn(Host $host, $choice)
    {
        if ('auto' === $choice) {
            $host
                ->set('hardwareModelID', '')
                ->set('hardwareModelManual', 0);
            return;
        }
        if ('none' === $choice) {
            $host
                ->set('hardwareModelID', '')
                ->set('hardwareModelManual', 1);
            return;
        }
        $id = filter_var(
            $choice,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if (false === $id) {
            throw new \InvalidArgumentException(
                _('The hardware model does not exist.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        $host
            ->set('hardwareModelID', $id)
            ->set('hardwareModelManual', 1);
    }
    /**
     * Actually submit inventory data.
     *
     * @return void
     */
    public function hostInventoryPost()
    {
        self::checkAuthAndCSRF();
        if (isset($_POST['confirminventoryadd'])) {
            $pu = filter_input(INPUT_POST, 'pu');
            $other1 = filter_input(INPUT_POST, 'other1');
            $other2 = filter_input(INPUT_POST, 'other2');
            $Inventory = $this->obj->get('inventory');
            if ($Inventory->isValid()) {
                // The host filled this object without a load. The save
                // compares with the row that load() reads, so the audit rows
                // hold the true old values (#4546).
                $Inventory->load();
            }
            $Inventory
                ->set('primaryUser', $pu)
                ->set('other1', $other1)
                ->set('other2', $other2)
                ->set('hostID', $this->obj->get('id'))
                ->save();
            // An older form sends no choice, and then the model is left as
            // it is. The host is saved by editPost() after this returns.
            $choice = filter_input(INPUT_POST, 'hardwaremodel');
            if (is_string($choice)) {
                $this->_setHardwareModel($choice);
            }
        }
    }
    /**
     * Display Login History for Host.
     *
     * @return void
     */
    public function hostLoginHistory()
    {
        $this->renderHistoryTab(
            [
                _('Time'),
                _('Action'),
                _('Username'),
                _('Description')
            ],
            [
                [],
                [],
                [],
                []
            ],
            _('Host Login History'),
            'host-login-history-table'
        );
    }
    /**
     * Display host imaging history.
     *
     * @return void
     */
    public function hostImageHistory()
    {
        $this->renderHistoryTab(
            [
                _('Engineer'),
                _('Time'),
                _('State'),
                _('Task Type'),
                _('Image'),
                _('Message')
            ],
            [
                [],
                [],
                [],
                [],
                [],
                []
            ],
            _('Host Task History'),
            'host-image-history-table'
        );
    }
    /**
     * Display host snapin history
     *
     * @return void
     */
    public function hostAgentActivity()
    {
        $this->renderHistoryTab(
            [
                _('When'),
                _('Event'),
                _('Detail'),
                _('Outcome')
            ],
            [[], [], [], []],
            _('Host Agent Activity'),
            'host-agent-activity-table'
        );
    }
    /**
     * Renders the host's snapin history tab.
     *
     * @return void
     */
    public function hostSnapinHistory()
    {
        $this->renderHistoryTab(
            [
                _('Snapin Name'),
                _('Start Time'),
                _('Complete'),
                _('Duration'),
                _('Return Code'),
                _('Status')
            ],
            [
                [],
                [],
                [],
                [],
                [],
                []
            ],
            _('Host Snapin History'),
            'host-snapin-history-table'
        );
    }
    /**
     * Display host software status.
     *
     * Read only: this reports what the agent last converged, it does not
     * assign anything (that is the Software tab above). One alert replaces
     * the table's usual silence when the host has software assigned but the
     * package manager itself never ran -- reporting that failure once per
     * host rather than once per row.
     *
     * @return void
     */
    public function hostSoftwareStatus()
    {
        $hostID = (int)$this->obj->get('id');
        // A failed resolve (null) suppresses the alert.
        $resolved = $this->_resolvedSoftware($hostID) ?? [];
        if (count($resolved) > 0) {
            // GH-2129: count only rows for entries the host currently
            // resolves to (disabled ones included), the same set the grid
            // shows, so a dropped entry's stale row cannot trip the alert.
            $resolvedIDs = array_map('intval', array_column($resolved, 'id'));
            $statuses = (array)Route::getIds(
                'softwarestatus',
                ['hostID' => $hostID, 'softwareID' => $resolvedIDs],
                'status'
            );
            // 'cannot_run' is the backend-missing status in
            // FOG\Agent\SoftwareSet::STATUSES -- every row saying it means
            // the agent never got as far as trying any package.
            if (count($statuses) > 0
                && count(array_diff($statuses, ['cannot_run'])) < 1
            ) {
                // Name the managers of the entries that reported cannot_run.
                // The alert said "Chocolatey" for every host, which is wrong
                // for a WinGet, Flatpak or Snap entry. An entry with no row
                // (never sent to this agent) names nothing. An empty backend
                // is the column default, Software::DEFAULT_BACKEND.
                $failedIDs = (array)Route::getIds(
                    'softwarestatus',
                    [
                        'hostID' => $hostID,
                        'softwareID' => $resolvedIDs,
                        'status' => 'cannot_run'
                    ],
                    'softwareID'
                );
                $names = [];
                foreach ((array)Route::getIds(
                    'software',
                    ['id' => $failedIDs],
                    'backend'
                ) as $backend) {
                    $backend = (string)$backend ?: Software::DEFAULT_BACKEND;
                    $names[] = Software::BACKENDS[$backend] ?? $backend;
                }
                echo '<div class="alert alert-warning">';
                echo \Initiator::e(
                    sprintf(
                        _(
                            'This host reported that its package manager is '
                            . 'not installed. Install %s on the host before '
                            . 'software can be managed.'
                        ),
                        implode(', ', array_unique($names))
                    )
                );
                echo '</div>';
            }
        }
        $this->renderHistoryTab(
            [
                _('Software'),
                _('Package'),
                _('Desired'),
                _('Installed'),
                _('Status'),
                _('Exit Code'),
                _('Checked'),
                _('Details')
            ],
            [
                [], [], [], [], [], [], [], []
            ],
            _('Host Software Status'),
            'host-software-status-table'
        );
    }
    /**
     * Display the software the agent currently reports as installed.
     *
     * The grid shows open inventory observations. Remove schedules an Absent
     * assignment for the selected rows, without changing the observation.
     *
     * @return void
     */
    public function hostInstalledSoftware()
    {
        $columns = [
            _('OS'),
            _('Name'),
            _('Version'),
            _('Publisher'),
            _('Source'),
            _('Arch'),
            _('Installed'),
            _('First Seen'),
            _('Last Seen')
        ];
        $canRemove = Authorization::can('host.edit') && Authorization::can('software.view');
        $this->renderHistoryTab(
            $columns,
            array_fill(0, count($columns), []),
            _('Installed Software'),
            'host-installed-software-table',
            false,
            $canRemove ? self::makeActionGroup([[
                'id' => 'installed-software-remove',
                'text' => _('Remove'),
                'props' => 'disabled="disabled"'
            ]], 'left', 'danger') : ''
        );
        if (!$canRemove) {
            return;
        }
        $body = '<p>'
            . \Initiator::e(_('FOG sets each package to Absent for the host. The agent reports the result in Software Status.'))
            . '</p><div id="installed-software-removal-lines"' . self::dataAttributes([
                'suggested' => _('Previously selected for this inventory name.'),
                'empty' => _('No eligible software package is available.')
            ]) . '></div>'
            // fog.host.edit.js makes one line of it for each selected row, and
            // gives the picker its ID.
            . '<template id="installed-software-removal-line"><div class="mb-3">'
            . '<p class="mb-1 text-break"><strong></strong></p>'
            . '<label>' . \Initiator::e(_('Software package')) . '</label>'
            . '<select class="form-select" disabled' . self::fogNoField() . '>'
            . '<option value="">' . \Initiator::e(_('Select a software package')) . '</option></select>'
            . '<p class="form-text mb-0" role="status"></p>'
            . '</div></template>';
        // The text is in the footer, because the lines scroll.
        $buttons = '<p class="w-100 order-first" id="installed-software-removal-count" role="status"'
            . self::dataAttributes([
                'reading' => _('FOG looks for the packages now.'),
                'all' => _('%1$d of %2$d selected programs have a package.'),
                'some' => _('%1$d of %2$d selected programs have a package. The others stay.')
            ]) . '></p>' . self::makeButton(
                'installed-software-removal-confirm',
                _('Remove'),
                'btn btn-danger float-end',
                'type="button" disabled'
                . self::runTexts(_('Remove Installed Software'), _('Software removals scheduled: %d'))
            ) . self::makeButton(
                'installed-software-removal-cancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            );
        echo self::makeModal(
            'installed-software-removal',
            \Initiator::e(_('Remove Installed Software')),
            $body,
            $buttons,
            '',
            'danger',
            'modal-dialog-scrollable'
        );
    }

    /**
     * Load the package picker from an open inventory row of the scoped host.
     *
     * @return void
     */
    public function getInstalledSoftwareRemoval()
    {
        $hostID = (int)filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
        $rowID = (int)filter_input(INPUT_GET, 'row', FILTER_VALIDATE_INT);
        header('Content-Type: application/json');
        if (!Authorization::can('host.edit')) {
            $this->jsonSend(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                json_encode(['error' => _('You do not have permission to edit hosts.')])
            );
        }
        if (!Authorization::can('software.view')) {
            $this->jsonSend(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                json_encode(['error' => _('You do not have permission to view software packages.')])
            );
        }
        Authorization::requirePageObjectScope('host', $hostID);
        $code = HTTPResponseCodes::HTTP_SUCCESS;
        try {
            $observation = InstalledSoftwareRemoval::observation($hostID, $rowID);
            $suggestion = InstalledSoftwareRemoval::suggestion($observation);
            $choices = [];
            foreach (Route::getList('software') as $row) {
                $id = (int)$row->id;
                if (in_array($row->backend, ['flatpak', 'snap'], true)
                    || !Authorization::objectInScope('software', $id)
                ) {
                    continue;
                }
                $entry = new Software((array)$row);
                $reason = InstalledSoftwareRemoval::refusal($entry, $observation);
                $choices[] = [
                    'id' => $id,
                    'name' => (string)$row->name,
                    'reason' => $reason,
                    'suggested' => null === $reason && $id === $suggestion
                ];
            }
            $body = ['choices' => $choices];
        } catch (\DomainException $e) {
            $code = (int)$e->getCode();
            $body = ['error' => $e->getMessage()];
        } catch (\Exception $e) {
            Problem::logInternal($e, 'software removal picker');
            $code = HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
            $body = ['error' => Problem::genericText()];
        }
        $this->jsonSend($code, json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Refuse a request without the dispatcher's POST and CSRF checks.
     *
     * @return void
     */
    public function removeInstalledSoftware()
    {
        self::methodNotAllowed();
    }

    /**
     * Set the selected software assignment to Absent and remember the choice.
     *
     * @return void
     */
    public function removeInstalledSoftwarePost()
    {
        $hostID = (int)filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
        $rowID = (int)filter_input(INPUT_POST, 'row', FILTER_VALIDATE_INT);
        $softwareID = (int)filter_input(INPUT_POST, 'software', FILTER_VALIDATE_INT);
        header('Content-Type: application/json');
        if (!Authorization::can('software.view')) {
            $this->jsonSend(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                json_encode(['error' => _('You do not have permission to view software packages.')])
            );
        }
        if ($hostID < 1 || $rowID < 1 || $softwareID < 1) {
            $this->jsonSend(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(['error' => _('Select an installed software record and a software package.')])
            );
        }
        Authorization::requirePageObjectScope('host', $hostID);
        Authorization::requirePageObjectScope('software', $softwareID);
        $code = HTTPResponseCodes::HTTP_SUCCESS;
        try {
            InstalledSoftwareRemoval::remove($hostID, $rowID, $softwareID);
            $body = ['msg' => _('Software removal scheduled.')];
        } catch (\DomainException $e) {
            $code = (int)$e->getCode();
            $body = ['error' => $e->getMessage()];
        } catch (\Exception $e) {
            Problem::logInternal($e, 'software removal');
            $code = HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
            $body = ['error' => Problem::genericText()];
        }
        $this->jsonSend($code, json_encode($body));
    }
    /**
     * Display the host's Performance Test results.
     *
     * Read only. Each row is one run of the Performance Test task type
     * (fos#55), newest first. The grid is filled by getPerfTests().
     *
     * The empty-state text is translated here and handed to the grid
     * through a hidden element, because the script cannot call _().
     *
     * @return void
     */
    public function hostPerfTests()
    {
        printf(
            '<span id="host-perftest-empty" class="d-none">%s</span>',
            \Initiator::e(_('No performance tests have run for this host.'))
        );
        // The report with the model of this host chosen (#4090). A host
        // with an unknown model is not compared, so it gets no link.
        $Inv = $this->obj->get('inventory');
        $model = PerformanceStats::modelKey(
            (int)$this->obj->get('hardwareModelID'),
            (string)$Inv->get('sysman'),
            (string)$Inv->get('sysproduct')
        );
        if ('' !== $model) {
            printf(
                '<p><a href="../management/index.php?node=report&sub=file'
                . '&f=%s&model=%s">%s</a></p>',
                rawurlencode(base64_encode('performance report')),
                rawurlencode($model),
                \Initiator::e(_('Compare with this model'))
            );
        }
        $this->renderHistoryTab(
            [
                _('Date'),
                _('Disk'),
                _('Disk MB/s'),
                _('Network MB/s'),
                _('Decompress MB/s'),
                _('Ratio'),
                _('Format'),
                _('Limited by'),
                _('Kernel'),
                _('Init')
            ],
            [
                [], [], [], [], [], [], [], [], [], []
            ],
            _('Host Performance Tests'),
            'host-perftest-table'
        );
    }
    /**
     * Display the host's disk health history.
     *
     * Read only. Each row is one SMART report for one disk (#2354), from a
     * deploy, a capture or the Disk Diagnostics task, newest first. The grid is
     * filled by getDiskHealth().
     *
     * The empty-state text is translated here and handed to the grid
     * through a hidden element, because the script cannot call _().
     *
     * @return void
     */
    public function hostDiskHealth()
    {
        printf(
            '<span id="host-diskhealth-empty" class="d-none">%s</span>',
            \Initiator::e(_('No disk health has been reported for this host.'))
        );
        $this->renderHistoryTab(
            [
                _('Date'),
                _('Disk'),
                _('Model'),
                _('Serial'),
                _('Result'),
                _('Temp (°C)'),
                _('Wear (%)'),
                _('Media errors'),
                _('Reallocated'),
                _('Pending'),
                _('Power-on hours'),
                _('Self-test'),
                _('Source')
            ],
            [
                [], [], [], [], [], [], [], [], [], [], [], [], []
            ],
            _('Host Disk Health'),
            'host-diskhealth-table'
        );
    }
    /**
     * Display the host's firmware inventory.
     *
     * Read only. Each row is one firmware device from the last Firmware
     * Inventory task (#2457). The grid is filled by getFirmware().
     *
     * The empty-state text is translated here and handed to the grid
     * through a hidden element, because the script cannot call _().
     *
     * @return void
     */
    public function hostFirmware()
    {
        printf(
            '<span id="host-firmware-empty" class="d-none">%s</span>',
            \Initiator::e(
                _(
                    'No firmware inventory yet. Run the Firmware Inventory '
                    . 'task. It needs FOS from Latest.'
                )
            )
        );
        // The effective firmware policy of the host (#2651): the stricter of
        // the global setting and the policy of its hardware model.
        // One query gives the model name and its policy.
        $policy = '';
        $modelName = '';
        $global = FirmwareApproval::REQUIRED;
        try {
            $global = FirmwareApproval::mode();
            $rows = self::$DB->query(
                'SELECT `hardwareModels`.`hwmName`, '
                . '`hardwareModels`.`hwmFirmwarePolicy` FROM `hosts` '
                . 'LEFT JOIN `hardwareModels` ON `hardwareModels`.`hwmID` = '
                . '`hosts`.`hostHardwareModelID` WHERE `hosts`.`hostID` = :id',
                [],
                [':id' => (int)$this->obj->get('id')]
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        } catch (\Throwable $e) {
            $rows = null;
        }
        if (!is_array($rows)) {
            // A read error: modeForHost() fails closed to required, so the
            // tab says that, and says why, not "global setting".
            $line = sprintf(
                _('Firmware policy: %1$s (the policy could not be read)'),
                FirmwareApproval::policyLabels()[FirmwareApproval::REQUIRED]
            );
        } else {
            if (is_array($rows[0] ?? null)) {
                $policy = (string)($rows[0]['hwmFirmwarePolicy'] ?? '');
                $modelName = (string)($rows[0]['hwmName'] ?? '');
            }
            $line = FirmwareApproval::policyLine($global, $policy, $modelName);
        }
        echo '<p id="host-firmware-policy">'
            . \Initiator::e($line)
            . '</p>';
        $Inv = $this->obj->get('inventory');
        echo '<p id="host-firmware-bios">'
            . \Initiator::e(FirmwareApproval::biosLine(
                (string)$Inv->get('biosvendor'),
                (string)$Inv->get('biosversion'),
                (string)$Inv->get('biosdate')
            ))
            . '</p>';
        $this->renderHistoryTab(
            [
                _('Device'),
                _('Vendor'),
                _('Version'),
                _('Plugin'),
                _('Updatable'),
                _('GUIDs'),
                _('Last seen')
            ],
            [
                [], [], [], [], [], [], []
            ],
            _('Host Firmware'),
            'host-firmware-table'
        );
    }
    /**
     * Display the switch and port each network adapter of the host heard.
     *
     * Read only. Each row is one (interface, neighbor) pair from the last
     * Network Discovery task (#2480). The grid is filled by
     * getNetworkDiscovery().
     *
     * The empty-state text is translated here and handed to the grid
     * through a hidden element, because the script cannot call _().
     *
     * @return void
     */
    public function hostNetworkDiscovery()
    {
        printf(
            '<span id="host-netdiscovery-empty" class="d-none">%s</span>',
            \Initiator::e(
                _('No network discovery yet. Run the Network Discovery task.')
            )
        );
        $this->renderHistoryTab(
            [
                _('Interface'),
                _('MAC'),
                _('Link speed'),
                _('Duplex'),
                _('Switch'),
                _('Chassis ID'),
                _('Port'),
                _('Port description'),
                _('VLAN'),
                _('Management IP'),
                _('Last seen')
            ],
            [
                [], [], [], [], [], [], [], [], [], [], []
            ],
            _('Host Network Discovery'),
            'host-netdiscovery-table'
        );
        // Where each network adapter was connected before (#2477): one row
        // per continuous connection, newest first. Filled by
        // getNetworkConnectionHistory().
        $this->renderHistoryTab(
            [
                _('Interface'),
                _('MAC'),
                _('Switch'),
                _('Port'),
                _('Port description'),
                _('VLAN'),
                _('Link speed'),
                _('First seen'),
                _('Last seen')
            ],
            [
                [], [], [], [], [], [], [], [], []
            ],
            _('Connection history'),
            'host-netconnection-table'
        );
    }
    /**
     * Dispatch anchor for the POST-only export ownership action.
     *
     * @return never
     */
    public function confirmorigin()
    {
        self::methodNotAllowed();
    }

    /**
     * Confirms export ownership of the selected hosts.
     *
     * @return void
     */
    public function confirmoriginPost()
    {
        $this->confirmPeerExportOrigin();
    }

    /**
     * Edits an existing item.
     *
     * @return void
     */
    public function edit()
    {
        // Identity plus the facts you cannot see from the other twenty
        // tabs: which image is assigned and when it was last imaged.
        //
        // No group line. It used to say "Primary Group", meaning
        // minId($this->obj->get('groups')) -- the lowest-id group the host
        // happened to be in. There is no primary group: a group GRANTS, and
        // what a host ends up with is resolved from every group it belongs
        // to at task time, ordered by groupOrder (ADR 0038, and see
        // FOG\Assign\Resolver). So the label named a rank that does not
        // exist and the value picked one membership arbitrarily. Listing
        // them all instead was considered and dropped: a host in eight
        // groups blows the card out, and the Group Associations tab already
        // shows them properly.
        // Whichever of the two clients last spoke, named so the card is not
        // ambiguous about which one it is reporting.
        //
        // The agent WINS when both are set, and not by date: a host that has
        // enrolled an agent is a host whose legacy check-in has stopped
        // moving, so the newer client is the live signal even on the day
        // the agent is installed. Falling back keeps the card useful for the
        // hosts that have not migrated yet, which during a migration is most
        // of them.
        // Two literal calls rather than one with a computed column: the
        // column each date came out of decides whether it can predate the
        // UTC boundary, so it is named where a reader -- and
        // tests/utc-storage-boundary.test.php -- can see it.
        $agentRaw = (string)$this->obj->get('agentCheckin');
        if ('' !== $agentRaw && self::validDate($agentRaw)) {
            $checkinWho = _('agent');
            $lastSpoke = self::dateOrNever(
                $this->obj->get('agentCheckin'),
                'hosts',
                'hostAgentCheckin'
            );
        } else {
            $checkinWho = _('client');
            $lastSpoke = self::dateOrNever(
                $this->obj->get('lastcheckin'),
                'hosts',
                'hostLastCheckin'
            );
        }
        if (_('Never') !== $lastSpoke) {
            $lastSpoke = sprintf('%s (%s)', $lastSpoke, $checkinWho);
        }

        $this->notes = [
            _('Host') => $this->obj->get('name'),
            _('Export origin') => PeerExportOrigin::label('host', (int)$this->obj->get('id')),
            _('Primary MAC') => (string)$this->obj->get('mac'),
            _('Assigned Image') => $this->obj->getImageName(),
            _('Last Check-In') => $lastSpoke,
            _('Last Deployed') => self::dateOrNever(
                $this->obj->get('deployed'),
                'hosts',
                'hostLastDeploy'
            )
        ];
        // The rate of the last deploy (#2391). A host with no history shows
        // no line.
        $lastRate = HostImagingRate::latest((int)$this->obj->get('id'));
        if (null !== $lastRate) {
            // A multicast rate is the slowest client's, so the line says so.
            // One whole phrase for each case, never joined from pieces.
            if ($lastRate['multicast']) {
                $format = null === $lastRate['link']
                    ? _('%1$s/min (multicast: shared by every host in the session), link speed unknown, %3$s')
                    : _('%1$s/min (multicast: shared by every host in the session), link %2$d Mb/s, %3$s');
            } else {
                $format = null === $lastRate['link']
                    ? _('%1$s/min, link speed unknown, %3$s')
                    : _('%1$s/min, link %2$d Mb/s, %3$s');
            }
            $this->notes[_('Last imaging rate')] = sprintf(
                $format,
                Task::formatRate($lastRate['rate']),
                (int)$lastRate['link'],
                // The viewer's zone, as Last Deployed shows it. A row is
                // new, so it never predates the UTC boundary and needs none
                // of dateOrNever()'s marker.
                self::toDisplayStored($lastRate['recordedAt'])
                    ->format(self::displayFormat('datetime-short'))
            );
        }
        // Info-card notes that mirror a General-tab control, so the card
        // tracks the form instead of going stale until the next page
        // load. Keys must match $notes exactly; notes left out here (the
        // association counts, and anything no control on this page can
        // change) keep their server-rendered value.
        $this->noteSources = [
            _('Host') => '#host',
            _('Assigned Image') => '#image'
        ];
        // Deploy and Capture, one click, from whichever tab is open. Gated
        // on pending for the same reason the Tasks tab below is: a pending
        // host cannot be tasked, and deployPost() refuses it anyway, so
        // offering the button only produces a toast saying no.
        if (!$this->obj->get('pending')) {
            $this->noteActions = self::renderQuickTaskActions(
                'host',
                (int)$this->obj->get('id'),
                [TaskType::DEPLOY, TaskType::CAPTURE],
                sprintf(_('host "%s"'), $this->obj->get('name'))
            );
        }
        $tabData = [];

        // General
        $tabData[] = [
            'name' => _('General'),
            'id' => 'host-general',
            'generator' => function () {
                $this->hostGeneral();
            }
        ];

        // MAC Addresses
        $tabData[] = [
            'name' => _('MAC Addresses'),
            'id' => 'host-macaddress',
            'generator' => function () {
                $this->hostMacaddress();
            }
        ];

        // Tasks
        if (!$this->obj->get('pending')) {
            $tabData[] = [
                'name' =>  _('Tasks'),
                'id' => 'host-tasks',
                'generator' => function () {
                    $this->hostTasks();
                }
            ];
        }

        // Associations
        $tabData[] = [
            'tabs' => [
                'name' => _('Associations'),
                'tabData' => [
                    [
                        'name' => _('Group Associations'),
                        'id' => 'host-group',
                        'generator' => function () {
                            $this->hostGroups();
                        }
                    ],
                    [
                        'name' => _('Printer Associations'),
                        'id' => 'host-printer',
                        'generator' => function () {
                            $this->hostPrinters();
                        }
                    ],
                    [
                        'name' => _('Snapin Associations'),
                        'id' => 'host-snapin',
                        'generator' => function () {
                            $this->hostSnapins();
                        }
                    ],
                    [
                        'name' => _('Software'),
                        'id' => 'host-software',
                        'generator' => function () {
                            $this->hostSoftware();
                        }
                    ],
                    [
                        'name' => _('Bundles'),
                        'id' => 'host-bundle',
                        'generator' => function () {
                            $this->hostBundles();
                        }
                    ],
                    ...(!Authorization::can('certificate.view') ? [] : [[
                        'name' => _('Client Certificates'),
                        'id' => 'host-certificate',
                        'generator' => function () {
                            $this->hostCertificates();
                        }
                    ]]),
                ]
            ]
        ];

        // FOG Client settings.
        $tabData[] = [
            'tabs' => [
                'name' => _('Service Settings'),
                'tabData' => [
                    [
                        'name' => _('Client Settings'),
                        'id' => 'host-module',
                        'generator' => function () {
                            $this->hostModules();
                        }
                    ],
                    [
                        'name' =>  _('Active Directory'),
                        'id' => 'host-active-directory',
                        'generator' => function () {
                            $this->hostAD();
                        }
                    ],
                    [
                        'name' => _('Power Management'),
                        'id' => 'host-powermanagement',
                        'generator' => function () {
                            $this->hostPowermanagement();
                        }
                    ]
                ]
            ]
        ];

        // Inventory
        $tabData[] = [
            'name' => _('Inventory Edits'),
            'id' => 'host-inventory-edit',
            'generator' => function () {
                $this->hostInventory();
            }
        ];
        $tabData[] = [
            'name' => _('Inventory Static'),
            'id' => 'host-inventory-static',
            'generator' => function () {
                $this->hostInventory(true);
            }
        ];

        // History Items
        //
        // Login History is a movement log for named people and is gated on
        // usertracking.view, not on host.view like the rest of this page
        // (ADR 0023). The tab is dropped rather than shown-and-denied: its
        // grid would fetch and get a denial, which reads as a broken page.
        // getLoginHist has the matching SUB_OVERRIDE, so the endpoint is
        // closed whether or not the tab is drawn.
        $historyTabs = [];
        if (Authorization::can('usertracking.view')) {
            $historyTabs[] = [
                'name' => _('Login History'),
                'id' => 'host-login-history',
                'generator' => function () {
                    $this->hostLoginHistory();
                }
            ];
        }
        $tabData[] = [
            'tabs' => [
                'name' => _('History Items'),
                'tabData' => array_merge($historyTabs, [
                    [
                        // Reads taskLog since imagingLog was retired, so it
                        // is every task's states, not only imaging runs
                        // (ADR 0022 decision 3). The card inside says the
                        // same thing.
                        'name' => _('Task History'),
                        'id' => 'host-image-history',
                        'generator' => function () {
                            $this->hostImageHistory();
                        }
                    ],
                    [
                        'name' => _('Snapin History'),
                        'id' => 'host-snapin-history',
                        'generator' => function () {
                            $this->hostSnapinHistory();
                        }
                    ],
                    [
                        'name' => _('Software Status'),
                        'id' => 'host-software-status',
                        'generator' => function () {
                            $this->hostSoftwareStatus();
                        }
                    ],
                    [
                        'name' => _('Installed Software'),
                        'id' => 'host-installed-software',
                        'generator' => function () {
                            $this->hostInstalledSoftware();
                        }
                    ],
                    [
                        // What the Performance Test task type measured on
                        // this host (fos#55). Read only.
                        'name' => _('Performance'),
                        'id' => 'host-perftest',
                        'generator' => function () {
                            $this->hostPerfTests();
                        }
                    ],
                    [
                        // The SMART health each disk reported, from a deploy,
                        // a capture or the Disk Diagnostics task (#2354). Read
                        // only.
                        'name' => _('Disk Health'),
                        'id' => 'host-diskhealth',
                        'generator' => function () {
                            $this->hostDiskHealth();
                        }
                    ],
                    [
                        // The firmware devices the Firmware Inventory task
                        // reported (#2457). Read only.
                        'name' => _('Firmware'),
                        'id' => 'host-firmware',
                        'generator' => function () {
                            $this->hostFirmware();
                        }
                    ],
                    [
                        // The switch and port each network adapter heard,
                        // from the Network Discovery task (#2480). Read only.
                        'name' => _('Network Discovery'),
                        'id' => 'host-netdiscovery',
                        'generator' => function () {
                            $this->hostNetworkDiscovery();
                        }
                    ],
                    [
                        // The agent's own trail for THIS host. The rows have
                        // always been in auditLog tagged with the host id;
                        // nothing could read them by host, so answering
                        // "what has this machine's agent been doing" meant
                        // scrolling the whole install's audit grid.
                        'name' => _('Agent Activity'),
                        'id' => 'host-agent-activity',
                        'generator' => function () {
                            $this->hostAgentActivity();
                        }
                    ],
                ])
            ]
        ];
        // Site
        $tabData[] = [
            'name' => _('Site'),
            'id' => 'host-site',
            'generator' => function () {
                $this->hostSite();
            }
        ];

        $this->renderEditTabs($tabData, $this->obj);
    }
    /**
     * Updates the host when form is submitted
     *
     * @return void
     */
    public function editPost()
    {
        global $tab;
        // The target lookup is a read that answers the button. It is not an
        // edit, so it skips the save path and its success hooks.
        if ('host-active-directory' === $tab
            && '1' === (string)filter_input(INPUT_POST, 'rejoin_inspect_target')
        ) {
            $this->hostADInspectPost();
            return;
        }
        // An action of its own, not a field of the AD form.
        if ('host-active-directory' === $tab
            && '1' === (string)filter_input(INPUT_POST, 'approve_client')
        ) {
            $this->hostApproveClientPost();
            return;
        }
        $this->handleEditPost(
            'Host',
            'HOST_EDIT',
            _('Host updated!'),
            _('Host Update Success'),
            _('Host Update Fail'),
            function (&$serverFault) {
                global $tab;
                // Host::save() below refuses a name that breaks the hostname
                // rule, but several tabs write their own rows first (MAC
                // add, delete, move). On a host whose stored name predates
                // the rule, those writes stuck and the user saw "Host is not
                // valid!" (#2635). Refuse before any tab writes. The General
                // tab is the way out: it renames the host and checks the
                // new name itself.
                if ('host-general' !== $tab && !$this->obj->isHostnameSafe()) {
                    throw new \Exception(
                        _('This host name breaks the hostname rule. Rename the host on the General tab first.')
                    );
                }
                switch ($tab) {
                    case 'host-site':
                        $this->hostSitePost();
                        break;
                    case 'host-general':
                        $this->hostGeneralPost();
                        break;
                    case 'host-macaddress':
                        $this->hostMacaddressPost();
                        break;
                    case 'host-active-directory':
                        $this->hostADPost();
                        break;
                    case 'host-powermanagement':
                        $this->hostPowermanagementPost();
                        break;
                    case 'host-group':
                        $this->hostGroupPost();
                        break;
                    case 'host-printer':
                        $this->hostPrinterPost();
                        break;
                    case 'host-snapin':
                        $this->hostSnapinPost();
                        break;
                    case 'host-software':
                        $this->hostSoftwarePost();
                        break;
                    case 'host-bundle':
                        $this->hostBundlePost();
                        break;
                    case 'host-certificate':
                        $this->hostCertificatePost();
                        break;
                    case 'host-module':
                        $this->hostModulePost();
                        break;
                    case 'host-inventory':
                        $this->hostInventoryPost();
                        break;
                }
                if (!$this->obj->isValid()) {
                    throw new \Exception(_('Host is not valid!'));
                }
                if (!$this->obj->save()) {
                    $serverFault = true;
                    throw new \Exception(_('Host update failed!'));
                }
            }
        );
    }
    /**
     * The posted host selection, normalized once.
     *
     * Shared by the form and the apply so the two cannot disagree about what
     * "the selection" is -- a form rendered over one set of ids and a write
     * bounded by another is a scope check answering the wrong question.
     *
     * @return array int host ids, deduplicated, zeroes dropped
     *
     * @throws \Exception when nothing usable was posted
     */
    private function massEditSelection()
    {
        // The group page's launcher posts a group, not ids (GH-1938). Its
        // members are resolved here, on every request, so the form and the
        // apply each act on the membership at that moment.
        $group = $this->massEditGroupSelection();
        if (null !== $group) {
            return $group['hosts'];
        }
        $hosts = filter_input(
            INPUT_POST,
            'hosts',
            FILTER_DEFAULT,
            FILTER_REQUIRE_ARRAY
        );
        $hosts = array_values(
            array_unique(
                array_filter(
                    array_map('intval', (array)$hosts)
                )
            )
        );
        if (count($hosts) < 1) {
            throw new \Exception(_('No hosts are selected'));
        }

        return $hosts;
    }
    /**
     * The posted group's members, when the group page launched the edit.
     *
     * The members are read on the server rather than sent from the browser,
     * so a group larger than one grid page is never cut short. The group
     * itself must be in the caller's scope. A member outside the caller's
     * host scope is left out and counted, not refused: the person did not
     * pick those ids, and the form says how many were left out. The ids
     * that remain still go through requirePageObjectScopeMass() in both
     * handlers, unchanged.
     *
     * @return array|null ['id', 'name', 'hosts', 'excluded'], or null when
     *                    no group was posted
     *
     * @throws \Exception when the group does not exist or has no member the
     *                    caller may edit
     */
    private function massEditGroupSelection()
    {
        $groupID = (int)filter_input(INPUT_POST, 'group', FILTER_VALIDATE_INT);
        if ($groupID < 1) {
            return null;
        }
        Authorization::requirePageObjectScope('group', $groupID);
        $group = new Group($groupID);
        if (!$group->isValid()) {
            throw new \Exception(_('No group exists with that ID'));
        }
        $members = self::massEditScopeMembers(
            (array)$group->get('hosts'),
            Authorization::scopedObjectIDs('host')
        );
        if (count($members['hosts']) < 1) {
            throw new \Exception(_('This group has no hosts you can edit'));
        }

        return [
            'id' => $groupID,
            'name' => (string)$group->get('name'),
            'hosts' => $members['hosts'],
            'excluded' => $members['excluded']
        ];
    }
    /**
     * Splits a group's members into the ones in scope and a count of the rest.
     *
     * @param array      $members the member host ids
     * @param array|null $scoped  the caller's host scope; null means unbounded
     *
     * @return array ['hosts' => int ids, 'excluded' => int]
     */
    private static function massEditScopeMembers(array $members, $scoped)
    {
        $members = array_values(
            array_unique(array_filter(array_map('intval', $members)))
        );
        if (null === $scoped) {
            return ['hosts' => $members, 'excluded' => 0];
        }
        $kept = array_values(
            array_intersect($members, array_map('intval', (array)$scoped))
        );

        return [
            'hosts' => $kept,
            'excluded' => count($members) - count($kept)
        ];
    }

    /**
     * The core host fields a mass edit may change.
     *
     * The set started as every `hosts` column ADR 0038's disposition table
     * sends to mass edit -- the General tab's fields, the AD tab's, the
     * Enforce tab's and the printer level. Those are the ones the group page
     * pushes today through its in-band `NULL` sentinel and its tri-state
     * selects, so they are the ones the three-state replacement has to cover
     * before anything can be taken away from the group page (ADR 0038
     * decision 10).
     *
     * It also carries the rest of what a single host's General tab can set:
     * description, site scope, architecture, desired agent version and the
     * Secure Boot enrollment record. The group page never pushed those, so ADR 0038 did
     * not size them, and a setting you could change on one host had no bulk
     * path at all. The hostname is the one General field left out: it is
     * unique, so no single value fits two hosts.
     *
     * `hostBuilding` is deliberately NOT here. The `persistentgroups` trigger
     * copies it and both field maps declare it, but nothing in the tree ever
     * writes it and the only place it is read is an always-hidden export
     * column. Carrying a dead column into a new form would make it look
     * alive.
     *
     * `empty` is per field because "empty" is not one value: a varchar
     * clears to '', a foreign key to NULL. Writing '' into an int column
     * stores 0 on a permissive server and errors on a strict one, so the
     * answer belongs here rather than in a cast at the write.
     *
     * `normalize`, where present, is what SET writes instead of the posted
     * text, and it throws on a value the save must refuse. It is the helper
     * the single-host form saves through, so one setting is never validated
     * two ways. CLEAR never runs it.
     *
     * `kind` tells the form which control to draw. It carries no authority --
     * the apply path reads `field`, `empty` and `normalize` only -- but it
     * lives here so that the form and the whitelist cannot disagree about
     * which fields
     * exist. `secret` marks a field the form must render EMPTY with no read
     * path: ADR 0038 decision 11 rejects the 32-asterisk placeholder the
     * group page uses, because a fake value rendered into a form has to be
     * pattern-matched back out at every call site that ever touches it.
     *
     * A field ABSENT from this map cannot be written by a mass edit at all,
     * whatever a request asks for -- FOG\Util\MassEdit::columnUpdates()
     * skips what the spec does not name. That is the map's second job and
     * the reason it is a whitelist rather than a blacklist.
     *
     * `tab` says which tab of the form the field is drawn on, and mirrors
     * where the same setting sits on a single host's own page -- so someone
     * who knows where to find Host Init on a host finds it in the same place
     * here. It is presentation only: the apply path never reads it, and a
     * field that omits it still renders (on General), because a new field
     * silently vanishing from the form is a far worse failure than one
     * appearing on the wrong tab. massEditTabGroups() names the tabs.
     *
     * @return array key => ['field', 'empty', 'label', 'kind', 'secret',
     *               'normalize', 'tab']
     */
    private function massEditCoreFields()
    {
        return [
            'description' => [
                'field' => 'description',
                'empty' => '',
                'label' => _('Host Description'),
                'kind' => 'textarea',
                'tab' => 'general'
            ],
            // NULL, not 0. `hosts`.`hostImage` carries a foreign key to
            // `images`.`imageID` (ADR 0031, schema-constraints.php:145) and
            // 0 is not exempt from a constraint just because it looks like
            // an absence -- there is no image with id 0, so clearing to 0 is
            // rejected outright and the whole mass edit fails. The column is
            // nullable and the reconciler already swept every legacy 0 to
            // NULL, so NULL is what "no image" actually IS on any 1.6
            // database. Verified against a live install: 77 hosts hold NULL
            // and none holds 0.
            //
            // SET to the picker's blank "- Please select -" is NULL for the
            // same reason. It wrote '', which the column stores as the 0 the
            // constraint refuses, so the edit failed with no clue why.
            'image' => [
                'field' => 'imageID',
                'empty' => null,
                'label' => _('Image'),
                'kind' => 'image',
                'normalize' => static function ($value) {
                    return '' === $value ? null : $value;
                },
                'tab' => 'general'
            ],
            // A foreign key, so it clears to NULL: the host's address picks
            // the site. The update() here skips Host::save(), so the save's
            // check of the scope runs as the normalizer.
            'sitescope' => [
                'field' => 'siteScopeID',
                'empty' => null,
                'label' => _('Site scope'),
                'kind' => 'sitescope',
                'normalize' => static function ($value) {
                    return Host::siteScopeResolve($value);
                },
                'tab' => 'general'
            ],
            // A foreign key too, so it clears to NULL. The blank option is
            // "not recorded", and archIDResolve() stores that as NULL.
            'archID' => [
                'field' => 'archID',
                'empty' => null,
                'label' => _('Architecture'),
                'kind' => 'arch',
                'normalize' => static function ($value) {
                    return self::archIDResolve($value);
                },
                'tab' => 'general'
            ],
            'kernel' => [
                'field' => 'kernel',
                'empty' => '',
                'label' => _('Host Kernel'),
                'kind' => 'kernel',
                'tab' => 'general'
            ],
            'kernelArgs' => [
                'field' => 'kernelArgs',
                'empty' => '',
                'label' => _('Host Kernel Arguments'),
                'kind' => 'text',
                'tab' => 'general'
            ],
            'kernelDevice' => [
                'field' => 'kernelDevice',
                'empty' => '',
                'label' => _('Host Primary Disk'),
                'kind' => 'text',
                'tab' => 'general'
            ],
            'init' => [
                'field' => 'init',
                'empty' => '',
                'label' => _('Host Init'),
                'kind' => 'init',
                'tab' => 'general'
            ],
            'biosexit' => [
                'field' => 'biosexit',
                'empty' => '',
                'label' => _('Host BIOS Exit Type'),
                'kind' => 'biosexit',
                'tab' => 'general'
            ],
            'efiexit' => [
                'field' => 'efiexit',
                'empty' => '',
                'label' => _('Host EFI Exit Type'),
                'kind' => 'efiexit',
                'tab' => 'general'
            ],
            // The update ring for FOG_AGENT_UPDATE_MODE Latest (schema 438).
            // A host column, so it is set here and not on a group (ADR 0038
            // decision 1). A rollout selects hosts with a filter and sets
            // their ring. Clear means the last ring.
            'agentUpdateRing' => [
                'field' => 'agentUpdateRing',
                'empty' => '',
                'label' => _('Agent Update Ring'),
                'kind' => 'ring',
                'tab' => 'general'
            ],
            'productKey' => [
                'field' => 'productKey',
                'empty' => '',
                'label' => _('Product Key'),
                'kind' => 'text',
                'secret' => true,
                'tab' => 'general'
            ],
            // Printer level is a `hosts` column and so belongs to the
            // imperative half (ADR 0038 decision 1) even though the printers
            // it governs are group-owned. A group never grants it: a host
            // can be in several groups, and a grant only adds.
            //
            // CLEAR writes '', "not set", and the host follows
            // FOG_CLIENT_PRINTERMANAGER_DEFAULT_LEVEL. SET to 0 is the host
            // saying "no printer management" whatever the default says.
            'printerLevel' => [
                'field' => 'printerLevel',
                'empty' => '',
                'label' => _('Host Printer Management Level'),
                'kind' => 'printerlevel',
                // FOG Client, not General. On a host's own page this is drawn
                // by hostPrinters() -- the Printer Associations tab -- and
                // there is no Printer Associations here, because an
                // association is not a value a mass edit sets. What is left
                // when you take the list away is a statement about how hard
                // the client works on printers at check-in, which is what the
                // rest of this tab is: auto-logout, this.
                'tab' => 'client'
            ],
            // Software level, a `hosts` column like the printer level and
            // never a group grant, for the same reason. CLEAR writes '',
            // Assigned. SET is Exclusive, the only other level.
            'softwareLevel' => [
                'field' => 'softwareLevel',
                'empty' => '',
                'label' => _('Host Software Management Level'),
                'kind' => 'softwarelevel',
                'normalize' => static function ($value) {
                    return SoftwareSet::requireLevel($value);
                },
                // FOG Client, with the printer level: how hard the agent
                // works on a thing at check-in.
                'tab' => 'client'
            ],
            // The two booleans. A boolean has no meaningful "clear", so the
            // form draws them as No change / Enable on all / Disable on all
            // -- the shape the group page already gets right
            // (GroupManagement.php:1405, :1519) -- which lands here as SET
            // with '1' or '0'. `empty` is 0 so that a request that does ask
            // to clear one gets the safe answer rather than an error.
            'useAD' => [
                'field' => 'useAD',
                'empty' => 0,
                'label' => _('Join Domain after image task'),
                'kind' => 'bool',
                'tab' => 'ad'
            ],
            'enforce' => [
                'field' => 'enforce',
                'empty' => 0,
                'label' => _('Host Enforce Hostname Changes'),
                'kind' => 'bool',
                'tab' => 'general'
            ],
            // '' is "follow the global setting", which is what CLEAR means.
            'agentDesiredVersion' => [
                'field' => 'agentDesiredVersion',
                'empty' => '',
                'label' => _('Desired Agent Version'),
                'kind' => 'text',
                'normalize' => static function ($value) {
                    return \FOG\Agent\Update::normalize($value);
                },
                'tab' => 'general'
            ],
            // The asserted Secure Boot record. All three columns are
            // NULL-able from birth (schema step 377), so they clear to NULL,
            // and each saves through the host form's own validator.
            'sbenrolled' => [
                'field' => 'sbenrolled',
                'empty' => null,
                'label' => _('Secure Boot Enrolled'),
                'kind' => 'datetime',
                'normalize' => static function ($value) {
                    return self::sbEnrolledResolve($value);
                },
                'tab' => 'general'
            ],
            'sbenrollvia' => [
                'field' => 'sbenrollvia',
                'empty' => null,
                'label' => _('Enrolled Via'),
                'kind' => 'sbenrollvia',
                'normalize' => static function ($value) {
                    return self::sbEnrollViaResolve($value);
                },
                'tab' => 'general'
            ],
            'sbenrollcert' => [
                'field' => 'sbenrollcert',
                'empty' => null,
                'label' => _('Enrolled Certificate (SHA-256)'),
                'kind' => 'text',
                'normalize' => static function ($value) {
                    return self::sbEnrollCertResolve($value);
                },
                'tab' => 'general'
            ],
            'ADDomain' => [
                'field' => 'ADDomain',
                'empty' => '',
                'label' => _('Active Directory Domain Name'),
                'kind' => 'text',
                'tab' => 'ad'
            ],
            'ADOU' => [
                'field' => 'ADOU',
                'empty' => '',
                'label' => _('Active Directory Organizational Unit'),
                'kind' => 'text',
                'tab' => 'ad'
            ],
            'ADUser' => [
                'field' => 'ADUser',
                'empty' => '',
                'label' => _('Active Directory Username'),
                'kind' => 'text',
                'tab' => 'ad'
            ],
            // Set-only. There is no read path and there is deliberately no
            // 32-asterisk placeholder: the form renders an empty password
            // input whose action defaults to LEAVE, and typing into it is
            // what selects SET. ADPass matches Redaction::CREDENTIAL_PATTERN,
            // so it is already redacted from the audit trail -- displaying it
            // back into a form editing four hundred hosts at once would be
            // the one place it leaked.
            'ADPass' => [
                'field' => 'ADPass',
                'empty' => '',
                'label' => _('Active Directory Password'),
                'kind' => 'password',
                'secret' => true,
                'tab' => 'ad'
            ],
        ];
    }
    /**
     * The host settings a mass edit may change that are NOT `hosts` columns.
     *
     * Auto-logout lives one row per host in its own table, and the group
     * page writes it by deleting every member's row and inserting a fresh
     * one (`Group::setAlo()`). That shape maps onto the three states
     * exactly: SET is delete-then-insert, CLEAR is the delete on its own --
     * no row IS the absence of an override -- and LEAVE touches nothing.
     *
     * Deliberately separate from massEditCoreFields(): nothing here can ever
     * be a column update, and keeping the two lists apart is what stops one
     * from being handed to columnUpdates() by accident.
     *
     * @return array key => ['label', 'kind', 'tab']
     */
    private function massEditRowFields()
    {
        return [
            'autologout' => [
                'label' => _('Auto Log Out Time (in minutes)'),
                'kind' => 'number',
                'tab' => 'client'
            ],
        ];
    }

    /**
     * Applies the row-backed instructions, and says how many hosts it wrote.
     *
     * Each arm is delete-then-insert over the whole selection rather than a
     * loop, so it is two statements per field regardless of how many hosts
     * were picked -- the same reason the column half is one UPDATE.
     *
     * @param array $resolved the resolved row-backed instructions
     * @param array $hostIDs  the selected host ids, already scope-checked
     *
     * @return int the number of hosts written, 0 if nothing was asked for
     */
    private function massEditApplyRows(array $resolved, array $hostIDs)
    {
        $wrote = 0;
        $alo = $resolved['autologout'] ?? null;
        if (null !== $alo && MassEdit::LEAVE !== $alo['action']) {
            Route::deletemass('hostautologout', ['hostID' => $hostIDs]);
            if (MassEdit::SET === $alo['action']) {
                // Below the minimum means "off", which is how the group
                // page has always read it. A blank SET is therefore 0 rather
                // than an error, and CLEAR -- the delete with no insert -- is
                // the same outcome expressed as an absent row.
                $minutes = (int)$alo['value'];
                if ($minutes < HostAutoLogout::MIN_MINUTES) {
                    $minutes = 0;
                }
                $rows = [];
                foreach ($hostIDs as $hostID) {
                    $rows[] = [$hostID, $minutes];
                }
                (new HostAutoLogoutManager())
                    ->insertBatch(['hostID', 'time'], $rows);
            }
            $wrote = count($hostIDs);
        }

        return $wrote;
    }

    /**
     * The tabs the mass edit form is split across, in the order drawn.
     *
     * The form reached seventeen core fields plus whatever the plugins add,
     * which is a scroll rather than a form: the AD password sat below the
     * fold under a stack of kernel settings that have nothing to do with it.
     * Splitting it costs nothing at the wire -- every pane is in the DOM and
     * a hidden pane's inputs serialize exactly like a visible one's -- so
     * this is purely how the fields are laid out, and the POST is byte for
     * byte what it was.
     *
     * The names and the grouping mirror a single host's own page on purpose,
     * and the two fields that look misplaced are the ones following that rule
     * hardest: `enforce` is on General because hostGeneral() draws it there,
     * not because it has nothing to do with AD, and `printerLevel` is on FOG
     * Client because hostPrinters() draws it and there is no Printer
     * Associations tab here. Second-guessing the host page per field is how
     * the two drift apart.
     *
     * Plugin-contributed fields get their own tab, which is what tabFields()
     * does with plugin-contributed tabs everywhere else, and it is only drawn
     * when a plugin actually contributed something.
     *
     * @return array tab id => tab label
     */
    private function massEditTabGroups()
    {
        return [
            'general' => _('General'),
            'ad' => _('Active Directory'),
            'client' => _('FOG Client'),
            'plugins' => _('Plugins')
        ];
    }
    /**
     * Which tab a field spec is drawn on.
     *
     * Defaults to General rather than throwing or dropping the field. A spec
     * with no `tab`, or one naming a tab that does not exist, is a mistake in
     * the spec -- but the failure that mistake should produce is a control in
     * the wrong place, not a control that is silently absent from a form
     * whose whole job is to be the only way to set these values in bulk.
     *
     * @param array $spec one entry from massEditCoreFields()/RowFields()
     *
     * @return string a key of massEditTabGroups()
     */
    private function massEditTabFor(array $spec)
    {
        $tab = (string)($spec['tab'] ?? '');
        return isset($this->massEditTabGroups()[$tab]) ? $tab : 'general';
    }
    /**
     * The plugin-contributed field keys a mass edit may act on.
     *
     * HOST_MASSEDIT_FIELDS is the CONTRIBUTION seam: a plugin adds a key, a
     * label and a value control, and core renders the three-state action
     * control around it. The action control is core's on purpose -- a plugin
     * that rendered its own could ship a two-state field, and a two-state
     * field in a mass edit is the defect ADR 0038 decision 11 is entirely
     * about.
     *
     * This is also what makes the apply side safe: a key is actionable only
     * because a plugin declared it here, so a request cannot name one that
     * nothing offered.
     *
     * The wider point (decision 13): the ABI already has a bulk READ seam
     * (API_MASSDATA_MAPPING) and a bulk DELETE seam (DELETEMASS_API) and no
     * bulk EDIT seam. Between them sat the operation neither covers --
     * changing a value across a set -- and its absence is why `location` and
     * `ou` each shipped a whole second hook file whose only job was to set
     * one value across many hosts, always clobbering, unable to express
     * "leave alone" at all. Both now contribute through this seam instead
     * (fog-plugins #36), which is what allowed decision 10's last step --
     * removing the group page's push controls -- to happen at all.
     *
     * The selection is passed because a plugin's mixed-value hint has to be
     * computed over it -- "(varies)" is a statement about THESE hosts. Both
     * the form and the apply call this with the same ids, so the two can
     * never see different field sets: a key offered by the form and absent
     * from the apply would be a control that silently does nothing.
     *
     * @param array $hostIDs the selected host ids
     *
     * @return array key => ['label' => ..., 'input' => <html>,
     *               'hint' => <html>, 'kind' => ...]
     */
    private function massEditPluginFields(array $hostIDs = [])
    {
        $fields = [];
        self::$HookManager->processEvent(
            'HOST_MASSEDIT_FIELDS',
            [
                'fields' => &$fields,
                'hostIDs' => &$hostIDs
            ]
        );

        return $fields;
    }
    /**
     * The `hosts` columns behind the core field keys, for the shared-value
     * hints.
     *
     * The map is derived from the manager's own field map rather than
     * restated in massEditCoreFields(). Restating it would be a second place
     * that has to agree with `Host::$databaseFields`, and the failure when it
     * did not agree would be a hint quietly describing the wrong column --
     * which reads as a true statement about the selection and is not one.
     *
     * getColumns() also drops any field whose column is not actually on the
     * table, which is the state a server sits in between deploying new code
     * and running the schema updater. Such a field renders with no hint
     * rather than taking the whole form down with a SQL error.
     *
     * @param array $spec massEditCoreFields()
     *
     * @return array field key => `hosts` column name
     */
    private function massEditColumnMap(array $spec)
    {
        $map = (new HostManager())->getColumns();
        $columns = [];
        foreach ($spec as $key => $entry) {
            $field = $entry['field'] ?? '';
            if (isset($map[$field])) {
                $columns[$key] = $map[$field];
            }
        }

        return $columns;
    }

    /**
     * The action control. Core renders it, never the field's owner.
     *
     * ADR 0038 decision 11: a plugin that drew its own could ship a
     * two-state field, and a two-state field in a mass edit is the defect
     * that decision is entirely about -- it looks identical to a correct one
     * until somebody's images are gone.
     *
     * A boolean is offered LEAVE and SET only. Its value control is already
     * a yes/no, so a CLEAR that wrote 0 would be a second spelling of "set
     * to No" sitting next to the first, and two controls that mean the same
     * thing is how a person picks the wrong one.
     *
     * @param string $key  the field key
     * @param array  $spec that field's entry
     *
     * @return string
     */
    private function massEditActionControl($key, array $spec)
    {
        $id = self::massEditControlId('action', $key);
        $options = [MassEdit::LEAVE => _('No change')];
        $options[MassEdit::SET] = _('Set on all');
        if ('bool' !== ($spec['kind'] ?? 'text')) {
            $options[MassEdit::CLEAR] = _('Clear on all');
        }
        $html = '<select class="form-control massedit-action"'
            . ' name="action[' . \Initiator::e($key) . ']"'
            . ' id="' . $id . '"'
            . ' data-massedit-key="' . \Initiator::e($key) . '"'
            . ' autocomplete="off">';
        foreach ($options as $value => $label) {
            $html .= '<option value="' . $value . '">'
                . \Initiator::e($label)
                . '</option>';
        }

        return $html . '</select>';
    }

    /**
     * The value control for one field, by kind.
     *
     * Every control is rendered EMPTY. There is no read path in this form --
     * not for the credentials, which is decision 11's requirement, and not
     * for anything else either, because a control pre-filled from a
     * selection has to answer "pre-filled with which host's value" and there
     * is no honest answer when they differ. What the hosts currently hold is
     * reported by the hint beside it instead, where "(varies)" is sayable.
     *
     * @param string $key    the field key
     * @param array  $spec   that field's entry
     * @param string $shared the value the hosts share, only to read its label:
     *                       a picker lists a disabled image, or one the user
     *                       may not see, only when it is the current value
     *
     * @return string
     */
    private function massEditValueControl($key, array $spec, $shared = '')
    {
        $name = 'value[' . $key . ']';
        $id = self::massEditControlId('value', $key);
        $kind = $spec['kind'] ?? 'text';
        switch ($kind) {
            case 'image':
                return (new ImageManager())
                    ->buildSelectBox($shared, $name, 'name', '', false, 'id', $id);
                /**
                 * The same picker the single-host form uses. Mass edit was left on
                 * a free-text box when the dropdowns landed, so the one place a
                 * typo reaches four hundred hosts at once was the one place
                 * offering no list to choose from.
                 *
                 * Blank is a legitimate mass-edit value here -- it means "clear
                 * the override and inherit the global default" -- which is why
                 * the spec's 'empty' is '' rather than null.
                 */
            case 'kernel':
                return self::kernelFileSelect(
                    $name,
                    '',
                    'kernel',
                    'form-control',
                    $id,
                    _('Use the default kernel')
                );
            case 'init':
                return self::kernelFileSelect(
                    $name,
                    '',
                    'init',
                    'form-control',
                    $id,
                    _('Use the default init')
                );
            case 'biosexit':
            case 'efiexit':
                return Setting::buildExitSelector($name, '', true, $id);
            case 'arch':
                return self::hostArchSelector($shared, $name, $id);
            case 'sitescope':
                return self::_siteScopeSelect('', $name, $id);
            case 'textarea':
                return self::makeTextarea('form-control', $name, '', $id);
            case 'datetime':
                return self::makeInput(
                    'form-control',
                    $name,
                    'YYYY-MM-DD HH:MM:SS',
                    'text',
                    $id
                );
            case 'sbenrollvia':
                // A picker, where the host form has a text box: the save
                // refuses any other word, and here one typo would fail the
                // edit for every selected host.
                return self::massEditSelect(
                    $name,
                    $id,
                    array_combine(self::SB_ENROLL_VIA, self::SB_ENROLL_VIA)
                );
            case 'printerlevel':
                return self::massEditSelect(
                    $name,
                    $id,
                    [
                        '0' => _('No Printer Management'),
                        '1' => _('Add/Remove Managed Printers'),
                        '2' => _('All Printers'),
                    ]
                );
            case 'softwarelevel':
                // Assigned is the empty value, which is what Clear writes.
                return self::massEditSelect(
                    $name,
                    $id,
                    [SoftwareSet::LEVEL_EXCLUSIVE => _('Exclusive')]
                );
            case 'bool':
                return self::massEditSelect(
                    $name,
                    $id,
                    ['1' => _('Yes'), '0' => _('No')]
                );
            case 'ring':
                // A picker of the rings FOG_AGENT_UPDATE_RINGS defines, with
                // each delay, so a mass edit cannot store a ring by typo.
                $rings = [];
                $delays = \FOG\Agent\Releases::ringDelays(
                    self::getSetting('FOG_AGENT_UPDATE_RINGS')
                );
                foreach ($delays as $ring => $days) {
                    $rings[(string)$ring] = sprintf(
                        '%s %d (%d %s)',
                        _('Ring'),
                        $ring,
                        $days,
                        _('days')
                    );
                }
                return self::massEditSelect($name, $id, $rings);
            case 'password':
                // autocomplete off and no value: the browser must not offer
                // to fill a field that writes to four hundred hosts.
                return self::makeInput(
                    'form-control',
                    $name,
                    '',
                    'password',
                    $id,
                    '',
                    false,
                    false
                );
            case 'number':
                return self::makeInput(
                    'form-control',
                    $name,
                    '',
                    'number',
                    $id,
                    '',
                    false,
                    false,
                    -1,
                    -1,
                    'min="0"'
                );
        }

        return self::makeInput('form-control', $name, '', 'text', $id);
    }

    /**
     * A plain select whose options are a value => label map.
     *
     * @param string $name    the control name
     * @param string $id      the control id
     * @param array  $options value => label
     *
     * @return string
     */
    private static function massEditSelect($name, $id, array $options)
    {
        $html = '<select class="form-control" name="' . $name . '"'
            . ' id="' . $id . '" autocomplete="off">';
        foreach ($options as $value => $label) {
            $html .= '<option value="' . \Initiator::e((string)$value) . '">'
                . \Initiator::e($label)
                . '</option>';
        }

        return $html . '</select>';
    }

    /**
     * A control id from a field key.
     *
     * The keys are core's and the plugins', so they are not trusted to be
     * HTML identifiers even though every one today is. Stripping rather than
     * escaping, because an id with a bracket in it is a selector nobody
     * writes correctly on the first try.
     *
     * @param string $kind 'action' or 'value'
     * @param string $key  the field key
     *
     * @return string
     */
    private static function massEditControlId($kind, $key)
    {
        return 'massedit-' . $kind . '-'
            . preg_replace('/[^A-Za-z0-9_-]/', '', (string)$key);
    }

    /**
     * The label a picker shows for a stored value.
     *
     * Read from the rendered control, so each kind of picker is covered and
     * none can show one name in its list and another in its hint.
     *
     * @param string $control the HTML of the value control
     * @param string $value   the stored value
     *
     * @return string the label, or the value when the control has none for it
     */
    private static function massEditLabel($control, $value)
    {
        preg_match_all(
            '/<option\b[^>]*\bvalue="([^"]*)"[^>]*>(.*?)<\/option>/s',
            (string)$control,
            $options,
            PREG_SET_ORDER
        );
        foreach ($options as $option) {
            if (html_entity_decode($option[1], ENT_QUOTES, 'UTF-8') === (string)$value) {
                return trim(html_entity_decode($option[2], ENT_QUOTES, 'UTF-8'));
            }
        }
        return (string)$value;
    }

    /**
     * What the selection currently holds, per field, ready to render.
     *
     * Mixed values are SHOWN, never resolved (ADR 0038 decision 11): forty
     * hosts holding six images render as "(varies)", not as one of the six.
     *
     * @param array $hostIDs the selected host ids
     * @param array $core    massEditCoreFields()
     *
     * @return array field key => hint HTML
     */
    private function massEditHints(array $hostIDs, array $core)
    {
        $hints = [];
        $shared = SharedHostValues::forHosts(
            $hostIDs,
            $this->massEditColumnMap($core),
            array_keys(array_filter($core, static function ($spec) {
                return !empty($spec['secret']);
            }))
        );
        foreach ($core as $key => $spec) {
            if (!isset($shared[$key])) {
                continue;
            }
            // A stored date is shown in the viewer's zone, the zone the save
            // reads a typed date in. Shown raw, the hint and the value typed
            // beside it would disagree by the offset between the two.
            if ('datetime' === ($spec['kind'] ?? '')
                && !empty($shared[$key]['uniform'])
                && '' !== $shared[$key]['value']
            ) {
                $shared[$key]['value'] = self::toDisplayStored(
                    $shared[$key]['value']
                )->format('Y-m-d H:i:s');
            }
            // A picker stores an id or a code and shows a name. The hint says
            // what the picker beside it says, not "2" for an image.
            if (empty($spec['secret'])
                && !empty($shared[$key]['uniform'])
                && '' !== $shared[$key]['value']
            ) {
                $shared[$key]['value'] = self::massEditLabel(
                    $this->massEditValueControl($key, $spec, $shared[$key]['value']),
                    $shared[$key]['value']
                );
            }
            // A credential reports agreement and not the value. Both
            // secrets here match Redaction::CREDENTIAL_PATTERN, and a form
            // editing hundreds of hosts at once is the last place either
            // should be rendered back out.
            $hints[$key] = SharedHostValues::hint(
                $shared[$key],
                !empty($spec['secret'])
            );
            // A printer level of '' is not empty, it is "not set": the host
            // follows the server default, and CLEAR is how to get there.
            if ('printerlevel' === ($spec['kind'] ?? '')) {
                if (!empty($shared[$key]['uniform'])
                    && '' === (string)$shared[$key]['value']
                ) {
                    $hints[$key] = '<p class="form-text help-block-tight">'
                        . _('Hosts:') . ' ' . _('server default (all)')
                        . '</p>';
                }
                $hints[$key] .= '<p class="form-text help-block-tight">'
                    . _('Clear on all: the hosts follow the server default.')
                    . '</p>';
            }
            // A software level of '' is Assigned, not "unset".
            if ('softwarelevel' === ($spec['kind'] ?? '')) {
                if (!empty($shared[$key]['uniform'])
                    && '' === (string)$shared[$key]['value']
                ) {
                    $hints[$key] = '<p class="form-text help-block-tight">'
                        . _('Hosts:') . ' ' . _('Assigned (all)')
                        . '</p>';
                }
                $hints[$key] .= '<p class="form-text help-block-tight">'
                    . _('Clear on all: the hosts return to Assigned.')
                    . '</p>';
            }
        }

        $alo = SharedHostValues::forHostRows(
            $hostIDs,
            'hostAutoLogOut',
            'haloHostID',
            ['autologout' => 'haloTime']
        );
        $hints['autologout'] = SharedHostValues::hint($alo['autologout']);

        return $hints;
    }

    /**
     * Lays the mass edit controls out as tabs.
     *
     * Presentation only, and deliberately its own method: everything here is
     * pure string building over arrays it is handed, which is what lets a
     * test render the real form rather than assert on the shape of the code
     * that renders it.
     *
     * Every pane is in the DOM whether or not it is the visible one, and a
     * hidden pane's inputs serialize exactly like a visible one's -- so the
     * POST this form produces is byte for byte what the single flat list
     * produced. That is the whole reason tabbing it needed no change to
     * fog.host.list.js, which reaches its controls by class across the whole
     * form.
     *
     * @param array $core    massEditCoreFields()
     * @param array $rows    massEditRowFields()
     * @param array $hints   massEditHints(), keyed by field key
     * @param array $plugins massEditPluginFields(), keyed by field key
     *
     * @return string the rendered tab block
     */
    private function massEditTabbedFields(
        array $core,
        array $rows,
        array $hints,
        array $plugins
    ) {
        $labelClass = 'col-sm-3 col-form-label';
        $fields = [];
        // The value control is enabled only while its action says SET, so the
        // form shows "leave alone" as a gray box. The rule is on a wrapper: it
        // disables every control inside, whatever a plugin puts there.
        $cell = function ($key, array $spec, $value, $hint) {
            return '<div class="row g-2">'
                . '<div class="col-sm-4">'
                . $this->massEditActionControl($key, $spec)
                . '</div>'
                . '<div class="col-sm-8">'
                . '<div' . self::fieldWhen(
                    [],
                    [],
                    [self::massEditControlId('action', $key) => [MassEdit::SET]]
                ) . '>'
                . $value
                . '</div>'
                . $hint
                . '</div>'
                . '</div>';
        };
        foreach (array_merge($core, $rows) as $key => $spec) {
            $fields[$this->massEditTabFor($spec)][
                self::makeLabel(
                    $labelClass,
                    self::massEditControlId('value', $key),
                    $spec['label'] ?? $key
                )
            ] = $cell(
                $key,
                $spec,
                $this->massEditValueControl($key, $spec),
                $hints[$key] ?? ''
            );
        }
        foreach ($plugins as $key => $spec) {
            $fields['plugins'][
                self::makeLabel(
                    $labelClass,
                    self::massEditControlId('value', $key),
                    $spec['label'] ?? $key
                )
            ] = $cell(
                $key,
                $spec,
                $spec['input'] ?? '',
                $spec['hint'] ?? ''
            );
        }

        // A tab with nothing on it is not drawn -- Plugins is the one that is
        // routinely empty, and an empty tab in a modal reads as something
        // that failed to load.
        $tabData = [];
        foreach ($this->massEditTabGroups() as $tabID => $tabName) {
            if (empty($fields[$tabID])) {
                continue;
            }
            $pane = self::formFields($fields[$tabID]);
            $tabData[] = [
                'name' => $tabName,
                'id' => 'massedit-tab-' . $tabID,
                'generator' => function () use ($pane) {
                    echo $pane;
                }
            ];
        }

        // false, not the -1 default: -1 resolves the current node and id into
        // an object and fires TABDATA_HOOK and PLUGINS_INJECT_TABDATA against
        // it. There is no single host being edited here, and a plugin tab
        // built for one host would be wrong for all of them -- the mass
        // edit's plugin seam is HOST_MASSEDIT_FIELDS.
        return self::tabFields($tabData, false);
    }
    /**
     * Refuses a GET to the mass edit form endpoint.
     *
     * @return void
     */
    public function massEditForm()
    {
        // Dispatch anchor. FOGPageManager::render() will not look for
        // massEditFormPost() until a method literally named for the sub
        // resolves, so without this the POST below is unreachable and the
        // request is answered by the host list instead -- 200, valid JSON,
        // no msg, an empty modal. See FOGPagePost::methodNotAllowed().
        //
        // There is no GET form here on purpose: the form's "(varies)" hints
        // are computed over the actual selection, and several hundred host
        // ids do not go in a query string.
        self::methodNotAllowed();
    }
    /**
     * Builds the mass edit form for a selection of hosts.
     *
     * A POST rather than a GET, and that is not incidental. The hints beside
     * every control describe THIS selection, so the endpoint needs the ids to
     * render at all -- and several hundred of them do not go in a query
     * string. deployMulti() gets away with a GET because it only needs a
     * count. The one exception: for Multi-Cast the list sends the ids too,
     * only to preselect the shared image, and only up to PRESELECT_ID_CAP in
     * fog.host.list.js. Above that it sends none and nothing is preselected.
     *
     * @return void
     */
    public function massEditFormPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');

        try {
            $hosts = $this->massEditSelection();
            // The form reports what these hosts hold, so it is a read of
            // them and takes the same boundary the write does.
            Authorization::requirePageObjectScopeMass('host', $hosts);

            $core = $this->massEditCoreFields();
            $rows = $this->massEditRowFields();
            $hints = $this->massEditHints($hosts, $core);

            // The plugin half. A plugin supplies the label, the value
            // control and its own hint over the selection; core keeps the
            // action control. Same call the apply path makes, so the two
            // cannot see different field sets -- a plugin whose key appears
            // in the form and not in the apply would offer a control that
            // silently does nothing.
            $pluginFields = $this->massEditPluginFields($hosts);

            $rendered = $this->massEditTabbedFields(
                $core,
                $rows,
                $hints,
                $pluginFields
            );

            ob_start();
            echo self::makeFormTag(
                '',
                'host-massedit-form',
                '../management/index.php?node=host&sub=massedit',
                'post',
                'application/x-www-form-urlencoded',
                true
            );
            $group = $this->massEditGroupSelection();
            echo '<p class="form-text">';
            if (null === $group) {
                printf(
                    /* translators: %d is the number of selected hosts */
                    _('Editing %d selected hosts. Every field is left alone '
                    . 'unless you choose otherwise.'),
                    count($hosts)
                );
            } else {
                printf(
                    /* translators: %1$d is a host count, %2$s a group name */
                    _('Editing the %1$d hosts in group %2$s. Every field is '
                    . 'left alone unless you choose otherwise.'),
                    count($hosts),
                    \Initiator::e($group['name'])
                );
                if ($group['excluded'] > 0) {
                    echo ' ';
                    printf(
                        /* translators: %d is a host count */
                        _('%d hosts in this group are outside your sites '
                        . 'and are not included.'),
                        $group['excluded']
                    );
                }
            }
            echo '</p>';
            echo $rendered;
            // A group launch carries the group, not its ids, so the apply
            // reads the membership again rather than trusting this snapshot.
            if (null === $group) {
                foreach ($hosts as $hostID) {
                    echo '<input type="hidden" name="hosts[]" value="'
                        . (int)$hostID . '"/>';
                }
            } else {
                echo '<input type="hidden" name="group" value="'
                    . (int)$group['id'] . '"/>';
            }
            echo '</form>';

            $msg = json_encode(
                [
                    'msg' => ob_get_clean(),
                    'count' => count($hosts),
                    'title' => _('Mass edit form success')
                ]
            );
            $code = HTTPResponseCodes::HTTP_SUCCESS;
        } catch (\Exception $e) {
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Mass edit form fail')
                ]
            );
            $code = HTTPResponseCodes::HTTP_BAD_REQUEST;
        }
        $this->jsonSend($code, $msg);
    }

    /**
     * Refuses a GET to the mass edit apply endpoint.
     *
     * @return void
     */
    public function massEdit()
    {
        // Dispatch anchor for massEditPost(); see massEditForm() above.
        // This one is a WRITE, so being silently answered by the host list
        // meant the Update button reported nothing wrong and changed
        // nothing at all.
        self::methodNotAllowed();
    }
    /**
     * Applies a three-state edit to a selection of hosts.
     *
     * ADR 0038 decisions 11 and 12. The three-state resolution itself lives
     * in FOG\Util\MassEdit and fails closed; this is the endpoint around it.
     *
     * ONE STATEMENT, ONE AUDIT ROW. The host columns go out as a single
     * UPDATE ... WHERE hostID IN (...), so four hundred hosts is one
     * statement rather than four hundred: it succeeds or fails whole, and
     * "a 400-row loop that times out" is not a risk this path has. Per ADR
     * 0021 decision 11 that is ONE authorized action and therefore one audit
     * header with affectedCount, never a header per host. And per ADR 0021
     * decision 5 it carries NO auditChange rows, because a bulk update has
     * no before/after to record -- that gap is named in the ADR rather than
     * being a bug here.
     *
     * @return void
     */
    public function massEditPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');

        try {
            $hosts = $this->massEditSelection();
            // Airtight: one id outside the caller's site scope denies the
            // whole request rather than quietly editing the rest. The ids
            // come from the browser, so this is the only place they are
            // bounded -- same stance, and the same call, as
            // deployMultiPost() and saveGroup().
            Authorization::requirePageObjectScopeMass('host', $hosts);

            $coreFields = $this->massEditCoreFields();
            $rowFields = $this->massEditRowFields();
            $pluginFields = $this->massEditPluginFields($hosts);
            // Core wins a key collision. A plugin cannot capture `image` and
            // quietly redirect what the Image control writes, which it could
            // if the arrays were merged the other way round.
            $keys = array_values(
                array_unique(
                    array_merge(
                        array_keys($coreFields),
                        array_keys($pluginFields)
                    )
                )
            );
            // The row-backed fields are resolved separately, not merged
            // into $keys: they are written one row per host rather than as
            // columns and must never reach columnUpdates().
            $scalarRows = array_keys($rowFields);

            $flags = ['flags' => FILTER_REQUIRE_ARRAY];
            $posted = filter_input_array(
                INPUT_POST,
                ['action' => $flags, 'value' => $flags]
            );
            $resolved = MassEdit::resolve(
                $keys,
                $posted['action'] ?? null,
                $posted['value'] ?? null
            );
            $resolvedRows = MassEdit::resolve(
                $scalarRows,
                $posted['action'] ?? null,
                $posted['value'] ?? null
            );
            // The ring control is a picker, but the value still comes from
            // the browser, and columnUpdates() writes whatever SET carries.
            $ring = $resolved['agentUpdateRing'] ?? [];
            if (MassEdit::SET === ($ring['action'] ?? null)
                && !preg_match('/^(0|[1-9][0-9]{0,2})$/', (string)($ring['value'] ?? ''))
            ) {
                throw new \Exception(
                    _('Agent Update Ring must be a ring number, such as 0')
                );
            }
            $touched = array_merge(
                MassEdit::touched($resolved),
                MassEdit::touched($resolvedRows)
            );
            if (count($touched) < 1) {
                // Refused rather than treated as a no-op success. A form
                // that reports "12 hosts updated" having changed nothing is
                // how somebody concludes the edit landed and moves on.
                throw new \Exception(_('No fields were set to change'));
            }

            $updates = MassEdit::columnUpdates($resolved, $coreFields);
            // An image that is new to a selected host is checked like the
            // image page. An integer, so the id checked is the id saved.
            if (!empty($updates['imageID'])) {
                $updates['imageID'] = (int)$updates['imageID'];
                if (Image::isNewFor($updates['imageID'], $hosts)) {
                    WimEdition::requirePageMayGive($updates['imageID']);
                }
            }
            $affected = 0;
            if (count($updates) > 0) {
                // One statement over the whole selection. Guarded on being
                // non-empty because an UPDATE with no assignments is either
                // a syntax error or, worse, a statement whose WHERE is the
                // only part left.
                // The return value is CHECKED. perform_update() answers
                // false and writes a fault rather than throwing, so ignoring
                // it reported "Updated 1 field(s) on 86 host(s)" for a write
                // the database had refused -- which is how a clear that
                // never landed reads as a clear that did.
                if (!(new HostManager())
                    ->update(['id' => $hosts], '', $updates)
                ) {
                    throw new \Exception(
                        _('The database refused the update; nothing was changed')
                    );
                }
                $affected = count($hosts);
            }
            // Row-backed fields count toward the same affectedCount: one
            // authorized action is one audit header (ADR 0021 decision 11),
            // and a submission that only changed the resolution still
            // changed every selected host.
            $affected = max($affected, $this->massEditApplyRows($resolvedRows, $hosts));

            // The plugin half receives the RESOLVED actions for its own keys
            // only, already reduced to leave/set/clear. A plugin never parses
            // a sentinel, because there is no sentinel to parse.
            $forPlugins = array_intersect_key(
                $resolved,
                $pluginFields
            );
            if (count($forPlugins) > 0) {
                self::$HookManager->processEvent(
                    'HOST_MASSEDIT_APPLY',
                    [
                        'hostIDs' => &$hosts,
                        'actions' => &$forPlugins
                    ]
                );
            }

            Audit::record(
                [
                    'type' => 'host.massedit',
                    'subjectType' => 'host',
                    'subjectLabel' => implode(', ', $touched),
                    'permission' => 'host.edit',
                    'affectedCount' => $affected,
                    'renderable' => 1
                ]
            );

            $code = HTTPResponseCodes::HTTP_ACCEPTED;
            $msg = json_encode(
                [
                    'msg' => sprintf(
                        _('Updated %1$d field(s) on %2$d host(s).'),
                        count($touched),
                        count($hosts)
                    ),
                    'title' => _('Mass Edit Success')
                ]
            );
        } catch (\Exception $e) {
            // Always a 400. Every throw above is a bad request -- no hosts,
            // nothing to change, or a scope refusal -- so there is no
            // server-fault branch to carry. deployMultiPost() has one
            // because it can fail on a task type the server is missing;
            // this cannot.
            $code = HTTPResponseCodes::HTTP_BAD_REQUEST;
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Mass Edit Fail')
                ]
            );
        }
        $this->jsonSend($code, $msg);
    }
    /**
     * Adds the selected hosts to groups, or removes them from groups.
     *
     * The list's membership editor, and since ADR 0038 Decision 16a the
     * PRIMARY way membership is edited -- a group is a label now, and the
     * group page's own Hosts tab is one host list per group, which is three
     * trips to apply one label to a fleet.
     *
     * BOTH DIRECTIONS, because a label you can apply and cannot retract is
     * not a label (requirement 2). `action=remove` is the only difference on
     * the wire; everything else -- the gates, the id normalization, the
     * scope bounds -- is one path, so add and remove cannot drift apart on
     * who may do them or to what.
     *
     * @return void
     */
    public function saveGroup()
    {
        // This handler mutates and was reachable without either -- a session
        // cookie alone was enough, from any origin. Every other mutating
        // handler on this page calls it; saveGroup was missed because the
        // router's CSRF gate keys off a *Post/*Ajax suffix and this method
        // has neither (ADR 0038 decision 16a, UNKNOWN-6).
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        $flags = ['flags' => FILTER_REQUIRE_ARRAY];
        $items = filter_input_array(
            INPUT_POST,
            [
                'groups' => $flags,
                'hosts' => $flags,
                'groups_new' => $flags
            ]
        );
        // Normalized to ints before anything is bounded by them: the ids come
        // from the browser, and requirePageObjectScopeMass() below is the only
        // place they are checked. Same shape as deployMultiPost().
        $ids = function ($v) {
            return array_values(
                array_unique(
                    array_filter(
                        array_map('intval', (array)$v)
                    )
                )
            );
        };
        $groups = $ids($items['groups']);
        $hosts = $ids($items['hosts']);
        // Names, not ids -- deliberately not passed through $ids().
        $groups_new = array_values(
            array_filter(
                array_map('trim', (array)($items['groups_new'] ?: [])),
                function ($name) {
                    return '' !== $name;
                }
            )
        );
        // Add unless the request says otherwise. Anything unrecognized is an
        // add: that is what every client predating the remove half sends,
        // and it is the direction that cannot take a label off a fleet if a
        // value is somehow wrong.
        $remove = 'remove' === strtolower(
            (string)filter_input(INPUT_POST, 'action')
        );
        // A TYPED NAME THAT ALREADY NAMES A GROUP IS THAT GROUP.
        //
        // `groupName` is UNIQUE (the manifest declares it twice over), so
        // ->set('name', $taken)->save() fails on the duplicate key -- and the
        // old code discarded save()'s return, so typing a group's own name
        // into the modal's (new) slot silently did nothing at all. The group
        // page's rename path has checked for this the whole time
        // (GroupManagement.php:705, via getManager()->exists()); this endpoint
        // is now the primary membership surface and cannot be the looser of
        // the two.
        //
        // Resolved HERE, ahead of the scope bound below, and that placement
        // is the security half: a resolved id is an id, so it has to be
        // subject to the same boundary an id posted directly is. Typing a
        // name must not be a way round a check.
        //
        // One query for every typed name. groupName's collation is
        // case-insensitive, so this matches on exactly what the UNIQUE index
        // would have collided on.
        if (count($groups_new)) {
            $existing = [];
            foreach ((array)Route::getNames('group', ['name' => $groups_new]) as $row) {
                $id = (int)($row->id ?? 0);
                $name = strtolower(trim((string)($row->name ?? '')));
                if ($id > 0 && '' !== $name) {
                    $existing[$name] = $id;
                }
            }
            if (count($existing)) {
                $stillNew = [];
                foreach ($groups_new as $name) {
                    $key = strtolower($name);
                    if (isset($existing[$key])) {
                        $groups[] = $existing[$key];
                        continue;
                    }
                    $stillNew[] = $name;
                }
                $groups = array_values(array_unique($groups));
                $groups_new = $stillNew;
            }
        }
        // Airtight, both directions: one host outside the caller's site scope
        // denies the whole request rather than quietly adding the rest, and
        // the same for the target groups. A site-scoped operator could
        // previously add ANY host to ANY group from here, because neither
        // side was bounded.
        Authorization::requirePageObjectScopeMass('host', $hosts);
        Authorization::requirePageObjectScopeMass('group', $groups);
        // The body-dependent half of the permission split. The route requires
        // group.edit (Authorization::SUB_OVERRIDES); creating a group needs
        // group.create as well, and only when the request actually asks for
        // one. Checked here rather than at the route because the route cannot
        // see the body.
        //
        // AFTER the resolution above, deliberately. A name that turned out to
        // name an existing group creates nothing, so it is an edit and asking
        // for group.create would be asking for the wider right to do the
        // narrower thing -- which is the mistake this split was written to
        // undo.
        if (count($groups_new) && Authorization::refuses('group.create')) {
            $this->jsonSend(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                json_encode(
                    [
                        'error' => _(
                            'You do not have permission to create groups.'
                        ),
                        'title' => _('Add Hosts to Group Fail')
                    ]
                )
            );
        }
        try {
            if (!count($hosts)) {
                throw new \Exception(_('No hosts are selected'));
            }
            if (!count($groups) && !count($groups_new)) {
                throw new \Exception(_('No groups are being created or selected'));
            }
            // Every name left in groups_new after the resolution above is one
            // that does NOT exist. Removing hosts from a group that does not
            // exist removes nothing, and creating an empty group in order to
            // remove nobody from it is not what anyone meant -- so say so
            // rather than reporting success over a no-op.
            if ($remove && count($groups_new)) {
                throw new \Exception(
                    sprintf(
                        _('No group named "%s" exists to remove hosts from'),
                        implode('", "', $groups_new)
                    )
                );
            }
            // The site of the groups made here (#3414). This window has no
            // Site field, so a user with several sites cannot choose: the
            // group is in no site, and the answer below says so.
            $siteID = count($groups_new) ? Site::onlySite() : 0;
            $touched = [];
            foreach ($groups as $group) {
                $Group = new Group($group);
                if (!$Group->isValid()) {
                    continue;
                }
                if ($remove) {
                    $Group->removeHost($hosts);
                } else {
                    $Group->addHost($hosts);
                }
                // save() throws on a refused write of the hosts (#4640).
                $failText = sprintf(
                    _('Could not update the group "%s"'),
                    $Group->get('name')
                );
                try {
                    if (!$Group->save()) {
                        throw new ServerFault($failText);
                    }
                } catch (\Exception $e) {
                    throw self::pageWriteFault($e, $failText, 'group hosts');
                }
                $touched[] = $Group->get('name');
            }
            foreach ($groups_new as $group) {
                // save()'s return is propagated rather than discarded. It was
                // discarded here, which is how a duplicate name reported
                // success while inserting nothing -- see the resolution above
                // for the case that made it, and tests/save-propagates-
                // failure.test.php for why this tree treats it as a rule.
                $New = (new Group())
                    ->set('name', $group)
                    ->addHost($hosts);
                // A plain INSERT (#2928): a group made between the lookup
                // above and here is refused, not merged into, which would
                // have dropped its other members. The refusal starts with
                // this text and answers 400 below.
                $failText = sprintf(_('Could not create the group "%s"'), $group);
                $this->saveNewWithSite('group', $New, $failText, $siteID);
                $touched[] = $group;
            }
            // Membership is the label, and ADR 0038 makes this the surface it
            // is edited from -- so who applied which label to how many hosts
            // is exactly the question the audit log exists to answer. The
            // mass edit beside it has recorded its own writes since it
            // shipped; this one recorded nothing.
            Audit::record(
                [
                    'type' => $remove ? 'host.groupremove' : 'host.groupadd',
                    'subjectType' => 'host',
                    'subjectLabel' => implode(', ', $touched),
                    'permission' => 'group.edit',
                    'affectedCount' => count($hosts),
                    'renderable' => 1
                ]
            );
            $code = HTTPResponseCodes::HTTP_ACCEPTED;
            $msg = json_encode(
                [
                    'msg' => $remove
                        ? sprintf(
                            _('Removed %1$d host(s) from %2$d group(s).'),
                            count($hosts),
                            count($touched)
                        )
                        : sprintf(
                            _('Added %1$d host(s) to %2$d group(s).'),
                            count($hosts),
                            count($touched)
                        ) . (count($groups_new) && '' !== Site::unsitedNote(true)
                            ? ' ' . _('The new groups are in no site. You cannot see them until an administrator puts them in a site that you are in.')
                            : ''),
                    'title' => $remove
                        ? _('Remove Hosts from Groups Success')
                        : _('Add Hosts to Groups Success')
                ]
            );
        } catch (\Exception $e) {
            // A failed write of a new group or of its site is a 500 (#4543).
            $code = self::failureCode($e, $e instanceof ServerFault);
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => $remove
                        ? _('Remove Hosts from Groups Fail')
                        : _('Add Hosts to Group Fail')
                ]
            );
        }
        $this->jsonSend($code, $msg);
    }
    /**
     * The model choice select of the bulk actions (#3205).
     *
     * The values are the ones the Inventory tab uses: auto, none or a model
     * id. The Hosts With No Model page offers no Automatic, because every
     * host on it is Automatic already.
     *
     * @param string $id       The element id.
     * @param bool   $withAuto Offer Automatic.
     *
     * @return string
     */
    public static function bulkModelSelect($id, $withAuto = true)
    {
        $names = (array)HardwareModelAssignment::catalog()['models'];
        asort($names, SORT_NATURAL | SORT_FLAG_CASE);
        $html = '<select class="form-control" id="' . \Initiator::e($id)
            . '" name="hardwaremodel">'
            . '<option value="">' . \Initiator::e(_('Choose a model'))
            . '</option>';
        if ($withAuto) {
            $html .= '<option value="auto">' . \Initiator::e(_('Automatic'))
                . '</option>';
        }
        $html .= '<option value="none">' . \Initiator::e(_('None'))
            . '</option>';
        foreach ($names as $modelID => $name) {
            $html .= '<option value="' . (int)$modelID . '">'
                . \Initiator::e($name) . '</option>';
        }
        return $html . '</select>';
    }
    /**
     * The Set hardware model action and its modal for the host list (#3205).
     * Drawn only for a holder of host.edit, the verb the write needs.
     *
     * @return array ['items' => array, 'modal' => string]
     */
    public function hardwareModelActions()
    {
        if (!Authorization::can('host.edit')) {
            return ['items' => [], 'modal' => ''];
        }
        $item = ['id' => 'setHardwareModel', 'text' => _('Set hardware model'), 'props' => 'disabled'];
        $modal = self::makeModal(
            'setHardwareModelModal',
            '<h4 class="card-title">' . _('Set hardware model')
            . '<span class="hwm-host-count"></span></h4>',
            '<p>' . _(
                'The model is set on every selected host as a manual '
                . 'choice, so the rules do not change it. Automatic hands '
                . 'the hosts back to the rules.'
            ) . '</p>'
            . self::bulkModelSelect('setHardwareModelChoice'),
            self::makeButton(
                'setHardwareModelClose',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'setHardwareModelSend',
                _('Set model'),
                'btn btn-primary float-end'
            ),
            '',
            'secondary'
        );
        return ['items' => [$item], 'modal' => $modal];
    }
    /**
     * Sets the hardware model of the selected hosts (#3205).
     *
     * The permission is the one a single Host edit needs: this sub is a POST
     * with no verb prefix, so Authorization::resolvePagePermission() gives
     * host.edit, and the handler asks for it again. The scope is the one a
     * single edit meets: Authorization::requirePageObjectScopeMass() asks
     * objectInScope('host', id) for every id, and one id out of scope ends
     * the request with a 403 before anything is written.
     *
     * All or nothing. A malformed id, a host that does not exist and a model
     * that does not exist each refuse the whole request; the write is one
     * UPDATE inside a transaction that locks the rows first. Two requests at
     * once end with the later one's value on every host, never a mix per
     * host.
     *
     * The choice is a manual one (auto, none or a model id), the same as the
     * Inventory tab: a model or none sets the Manual flag, auto clears both.
     *
     * @return void
     */
    public function setHardwareModel()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        $title = _('Set Hardware Model Fail');
        $fail = function ($code, $text) use ($title) {
            $this->jsonSend(
                $code,
                json_encode(['error' => $text, 'title' => $title])
            );
        };
        if ('POST' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
            $fail(HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED, _('POST only'));
        }
        if (Authorization::refuses('host.edit')) {
            $fail(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                _('You do not have permission to perform this action.')
            );
        }
        $items = filter_input_array(
            INPUT_POST,
            ['hosts' => ['flags' => FILTER_REQUIRE_ARRAY]]
        );
        $ids = [];
        foreach ((array)($items['hosts'] ?? []) as $raw) {
            $id = is_scalar($raw)
                ? filter_var(
                    (string)$raw,
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                )
                : false;
            if (false === $id) {
                $fail(
                    HTTPResponseCodes::HTTP_BAD_REQUEST,
                    _('A selected host id is not valid.')
                );
            }
            $ids[$id] = $id;
        }
        $ids = array_values($ids);
        if (!count($ids)) {
            $fail(HTTPResponseCodes::HTTP_BAD_REQUEST, _('No hosts are selected'));
        }
        // Every id, the way a single Host edit is bounded. Ends the request
        // with a 403 for the first id out of scope; nothing is written.
        Authorization::requirePageObjectScopeMass('host', $ids);
        $choice = (string)filter_input(INPUT_POST, 'hardwaremodel');
        if ('auto' === $choice) {
            $model = null;
            $manual = 0;
        } elseif ('none' === $choice) {
            $model = null;
            $manual = 1;
        } else {
            $model = filter_var(
                $choice,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            $manual = 1;
            if (false === $model) {
                $fail(
                    HTTPResponseCodes::HTTP_BAD_REQUEST,
                    _('The hardware model does not exist.')
                );
            }
        }
        $db = self::$DB->link();
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $db->beginTransaction();
        try {
            // The locking read also gives the current pair, so the changed
            // set is computed from rows no other request can change before
            // the commit. A separate plain read would use the snapshot of the
            // transaction and miss a write that a concurrent request
            // committed while this one waited.
            //
            // It is the FIRST statement of the transaction, before any plain
            // read. A plain read starts the snapshot, and MariaDB 11.6+
            // (innodb_snapshot_isolation=ON by default) then refuses a
            // locking read of a row committed after that snapshot with error
            // 1020, "Record has changed since last read". With the model check
            // first, the second of two requests at once answered 500.
            $q = $db->prepare(
                'SELECT `hostID`, `hostName`, `hostHardwareModelID`, '
                . '`hostHardwareModelManual` FROM `hosts` WHERE `hostID` IN ('
                . $marks . ') ORDER BY `hostID` FOR UPDATE'
            );
            $q->execute($ids);
            $rows = $q->fetchAll(\PDO::FETCH_ASSOC);
            $q->closeCursor();
            if (null !== $model) {
                $q = $db->prepare(
                    'SELECT COUNT(*) FROM `hardwareModels` WHERE `hwmID` = ?'
                );
                $q->execute([$model]);
                $found = (int)$q->fetchColumn();
                $q->closeCursor();
                if (!$found) {
                    throw new \InvalidArgumentException(
                        _('The hardware model does not exist.'),
                        HTTPResponseCodes::HTTP_BAD_REQUEST
                    );
                }
            }
            if (count($rows) !== count($ids)) {
                throw new \InvalidArgumentException(
                    _('A selected host does not exist.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            $hosts = [];
            $changed = [];
            foreach ($rows as $row) {
                $hostID = (int)$row['hostID'];
                $hosts[$hostID] = $row['hostName'];
                $held = null === $row['hostHardwareModelID']
                    ? null
                    : (int)$row['hostHardwareModelID'];
                // Only the hosts whose pair changes are written and announced.
                if ($held !== $model
                    || (int)$row['hostHardwareModelManual'] !== $manual
                ) {
                    $changed[] = $hostID;
                }
            }
            if (count($changed)) {
                $q = $db->prepare(
                    'UPDATE `hosts` SET `hostHardwareModelID` = ?, '
                    . '`hostHardwareModelManual` = ? WHERE `hostID` IN ('
                    . implode(',', array_fill(0, count($changed), '?')) . ')'
                );
                $q->execute(array_merge([$model, $manual], $changed));
                $q->closeCursor();
            }
            $db->commit();
        } catch (\Throwable $e) {
            try {
                $db->rollBack();
            } catch (\Throwable $ignored) {
                // The server ended it already: the same end state.
            }
            $code = $e instanceof \InvalidArgumentException
                ? (int)$e->getCode()
                : HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
            $fail(
                $code,
                $e instanceof \InvalidArgumentException
                    ? $e->getMessage()
                    : _('The hardware model was not set.')
            );
        }
        if (count($changed)) {
            EntityEvents::updatedMany(
                'host',
                $changed,
                ['hardwareModelID', 'hardwareModelManual']
            );
            Audit::record(
                [
                    'type' => 'host.hardwaremodel',
                    'subjectType' => 'host',
                    'subjectLabel' => implode(
                        ', ',
                        array_intersect_key($hosts, array_flip($changed))
                    ),
                    'permission' => 'host.edit',
                    'affectedCount' => count($changed),
                    'renderable' => 1
                ]
            );
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_ACCEPTED,
            json_encode(
                [
                    'msg' => sprintf(
                        _('Hardware model set on %d host(s).'),
                        count($ids)
                    ),
                    'title' => _('Set Hardware Model Success')
                ]
            )
        );
    }
    /**
     * Presents the groups list table.
     *
     * @return void
     */
    public function getGroupsList()
    {
        return $this->assocItemsList(
            'group',
            'groupassociation',
            'groupMembers',
            '`groups`.`groupID`',
            '`groupMembers`.`gmGroupID`',
            '`groupMembers`.`gmHostID`',
            [
                [
                    'db' => 'hostAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ]
        );
    }
    /**
     * Presents the printers list table.
     *
     * @return void
     */
    public function getPrintersList()
    {
        return $this->assocItemsList(
            'printer',
            'printerassociation',
            'printerAssoc',
            '`printers`.`pID`',
            '`printerAssoc`.`paPrinterID`',
            '`printerAssoc`.`paHostID`',
            [
                [
                    'db' => 'hostAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ]
        );
    }
    /**
     * Presents the snapins list table.
     *
     * @return void
     */
    public function getSnapinsList()
    {
        return $this->assocItemsList(
            'snapin',
            'snapinassociation',
            'snapinAssoc',
            '`snapins`.`sID`',
            '`snapinAssoc`.`saSnapinID`',
            '`snapinAssoc`.`saHostID`',
            [
                [
                    'db' => 'hostAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ]
        );
    }
    /**
     * Presents the bundles list table.
     *
     * @return void
     */
    public function getBundlesList()
    {
        $this->assocItemsList(
            'bundle',
            'bundleassociation',
            'bundleAssoc',
            '`bundles`.`bID`',
            '`bundleAssoc`.`baBundleID`',
            '`bundleAssoc`.`baHostID`',
            [
                [
                    'db' => 'hostAssoc',
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ]
        );
    }
    /**
     * Returns the module list as well as the associated
     * for the host being edited.
     *
     * @return void
     */
    public function getModulesList()
    {
        $moduleName = self::getGlobalModuleStatus();
        $keys = [];
        foreach ((array)$moduleName as $short_name => $bool) {
            if ($bool) {
                $keys[] = $short_name;
            }
        }
        $where = "`modules`.`short_name` IN ('"
            . implode("','", $keys)
            . "')";

        $join = [
            'LEFT OUTER JOIN `moduleStatusByHost` '
            . "ON `modules`.`id` = `moduleStatusByHost`.`msModuleID` "
            . "AND `moduleStatusByHost`.`msHostID` = '" . $this->obj->get('id') . "'"
        ];
        $columns[] = [
            'db' => 'hostAssoc',
            'dt' => 'association',
            'removeFromQuery' => true
        ];
        // The host's own state for this module, which the association
        // column cannot carry: 'associated'/'dissociated' has two values
        // and ADR 0038 gives a module three. NULL here is the third -- the
        // LEFT JOIN found no row, so the host has said nothing and a group
        // grant may still turn it on.
        //
        // nosearch because the free-text box would otherwise match every
        // row on a typed 0 or 1, which is never what the box is for.
        $columns[] = [
            'db' => 'msState',
            'dt' => 'state',
            'nosearch' => true
        ];
        return $this->obj->getItemsList(
            'module',
            'moduleassociation',
            $join,
            $where,
            $columns
        );
    }
    /**
     * Resolves a typed MAC address to its hardware vendor (OUI) name.
     *
     * Read-only AJAX helper for the live vendor icon shown next to MAC inputs
     * on the host create/edit forms. Returns {"vendor": "..."} (empty when the
     * prefix is unknown or the oui table has not been loaded).
     *
     * @return void
     */
    public function getmacman()
    {
        header('Content-type: application/json');
        $prefix = filter_input(INPUT_GET, 'prefix');
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(['vendor' => MACAddress::getVendor($prefix)]));
    }
    /**
     * Get's the hosts mac address list.
     *
     * @return void
     */
    public function getMacaddressesList()
    {
        Route::listem(
            'macaddressassociation',
            ['hostID' => $this->obj->get('id')]
        );
        echo Route::getData();
        exit;
    }
    /**
     * Get pending host list.
     *
     * @return void
     */
    public function getPendingList()
    {
        $listed = self::_pendingRows('host');
        // listem() returns host rows whole, secrets included: strip them
        // as the REST emitter does. The pending grid shows name, primac
        // and description only.
        echo self::stripGridPayload($listed);
        exit;
    }
    /**
     * Get pending mac list.
     *
     * @return void
     */
    public function getPendingMacList()
    {
        echo self::_pendingRows('macaddressassociation');
        exit;
    }
    /**
     * The pending rows of a class as a grid payload.
     *
     * listem() counts the whole table in recordsTotal, so the grid said that
     * its rows were "filtered from" every host. Here the total is the pending
     * rows too, before the search of the grid (#3486), and only those that
     * the person can see.
     *
     * @param string $class host or macaddressassociation
     *
     * @return string JSON
     */
    private static function _pendingRows($class)
    {
        if ('host' === $class) {
            Route::listemGrid($class, ['pending' => 1]);
        } else {
            Route::listem($class, ['pending' => 1]);
        }
        $listed = json_decode((string)Route::getData());
        if (is_object($listed)) {
            $listed->recordsTotal = Route::getVisibleCount($class, ['pending' => 1]);
        }
        return (string)json_encode($listed, JSON_UNESCAPED_UNICODE);
    }
    /**
     * The pending agents grid's rows.
     *
     * Not Route::listem(): agentenrollment is deliberately not an API
     * class -- every row carries a CSR and, once approved, a certificate --
     * so the page takes the same whitelisted shape the admin JSON route
     * serves and the table pages it client-side. The list is bounded by
     * what an admin has not yet looked at, never by the fleet.
     *
     * The page adds the name of the bound host, which the route does not
     * send: the hostname in a row is only what the caller called itself.
     *
     * The rows come in blocks: the whole list can use all memory (#4519).
     *
     * @return void
     */
    public function getPendingAgentList()
    {
        header('Content-type: application/json');

        $state = $_GET['state'] ?? AgentEnrollment::STATE_PENDING;
        if (!in_array($state, [AgentEnrollment::STATE_PENDING, AgentEnrollment::STATE_DENIED], true)) {
            $this->jsonSend(400, json_encode(['error' => _('Invalid enrollment state.')]));
        }
        $namedBlocks = static function () use ($state) {
            $names = [];
            foreach (RouteAgent::pendingEnrollments($state, true) as $rows) {
                $ids = array_diff(array_unique(array_filter(array_column($rows, 'hostID'))), array_keys($names));
                if ($ids) {
                    // '' for an ID with no name, so it is not asked for again.
                    $names += array_column(Route::getNames('host', ['id' => array_values($ids)]), 'name', 'id')
                        + array_fill_keys($ids, '');
                }
                foreach ($rows as $at => $row) {
                    $rows[$at]['hostName'] = (string)($names[$row['hostID']] ?? '');
                }
                yield $rows;
            }
        };
        HTTPResponseCodes::sendText(HTTPResponseCodes::spoolRows($namedBlocks()));
        exit;
    }
    /**
     * The agent token grid's rows: the same whitelisted shape the admin
     * JSON route serves, paged client-side.
     *
     * @return void
     */
    public function getAgentTokenList()
    {
        Route::agentTokens();
        echo Route::getData();
        exit;
    }
    /**
     * Gets the current list of power management tasks.
     *
     * @return void
     */
    public function getPowermanagementList()
    {
        Route::listem(
            'powermanagement',
            ['hostID' => $this->obj->get('id')]
        );
        echo Route::getData();
        exit;
    }
    /**
     * The host tasks items.
     *
     * @return void
     */
    public function hostTasks()
    {
        $table = $this->taskTypeTable(
            'host',
            ['host', 'both'],
            'HOST_BASICTASKS_DATA',
            'HOST_ADVANCEDTASKS_DATA',
            function ($action, $label, $icon) {
                // `powertaskitem`, not `taskitem`: the tasking JS treats a
                // taskitem as "fetch this type's options form", and these
                // have no options. The action is what the server needs and
                // the only thing carried.
                return '<a href="#" class="powertaskitem" data-power="'
                    . \Initiator::e($action)
                    . '"><i class="fas fa-'
                    . \Initiator::e($icon)
                    . ' fa-2x"></i><br/>'
                    . \Initiator::e($label)
                    . '</a>';
            }
        );

        $modalApprovalBtns = self::makeButton(
            'tasking-send',
            _('Create'),
            'btn btn-outline-secondary float-end'
        );
        $modalApprovalBtns .= self::makeButton(
            'tasking-close',
            _('Cancel'),
            'btn btn-outline-secondary float-start',
            'data-bs-dismiss="modal"'
        );
        $taskModal = self::makeModal(
            'task-modal',
            '<h4 class="card-title">'
            . _('Create new tasking')
            . '<span class="task-name"></span></h4>',
            '<div id="task-form-holder"></div>',
            $modalApprovalBtns,
            '',
            'success'
        );

        // No ID: the tab pane has host-tasks (#3709).
        echo '<div class="card">';
        echo '<div class="card-body">';
        echo $table;
        echo '</div>';
        echo '<div class="card-footer">';
        echo $taskModal;
        echo '</div>';
        echo '</div>';
    }
    /**
     * The Mass Edit control for the host list: one action, one modal.
     *
     * Picked up by FOGPage::process() through method_exists, the same seam
     * queueTaskActions() uses, so the generic list toolbar does not learn a
     * second node name.
     *
     * The modal ships EMPTY. Its body is fetched on click, by POST, because
     * the hints beside every control describe the current selection and
     * several hundred host ids do not go in a query string. Rendering it
     * with the page would mean rendering it before anything is ticked.
     *
     * @return array ['items' => array, 'modal' => string]
     */
    public static function massEditActions()
    {
        // The list calls it Edit: it is the first action of the button that
        // holds everything that edits the ticked rows.
        $item = ['id' => 'massEditSelected', 'text' => _('Edit'), 'props' => 'disabled'];

        $modal = self::makeModal(
            'massEditModal',
            '<h4 class="card-title">'
            . _('Edit selected hosts')
            . '<span class="massedit-host-count"></span></h4>',
            '<div id="massedit-form-holder"></div>',
            self::makeButton(
                'massEditClose',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'massEditSend',
                _('Update'),
                'btn btn-primary float-end d-none'
            ),
            '',
            'secondary',
            'modal-lg'
        );

        return ['items' => [$item], 'modal' => $modal];
    }

    /**
     * The task actions for the host list, and the Queue Task modal.
     *
     * Called by FOGPage::process() when the page defines it, the same way
     * addModal() is picked up, so the generic list toolbar stays generic.
     *
     * The modal holds a Basic/Power/Advanced accordion, built from the same
     * rows as the table on the host's Tasks tab. What differs is the anchor:
     * no `id` in the href, because which hosts are tasked is whatever is
     * ticked at the moment of the click, and only the browser knows that.
     * Each row carries its `access` value instead, which is what lets the
     * script show Multi-Cast only when more than one row is selected (it is
     * `ttIsAccess = 'group'`) and Capture only when exactly one is (it is
     * `ttIsAccess = 'host'`).
     *
     * @return array ['items' => array, 'modal' => string]
     */
    public function queueTaskActions()
    {
        $accordion = $this->taskTypeAccordion(
            ['host', 'group', 'both'],
            function ($TaskType) {
                return '<a href="#" class="taskitem queuetaskitem" '
                    . 'data-type="' . (int)$TaskType->id . '" '
                    . 'data-access="'
                    . \Initiator::e($TaskType->access)
                    . '"><i class="fas fa-'
                    . \Initiator::e($TaskType->icon)
                    . ' fa-2x"></i><br/>'
                    . \Initiator::e($TaskType->name)
                    . '</a>';
            },
            'queueTaskAccordion',
            'HOST_BASICTASKS_DATA',
            'HOST_ADVANCEDTASKS_DATA',
            function ($action, $label, $icon) {
                // data-access="both": an immediate power action is as valid
                // on one machine as on forty, unlike Capture and Multi-Cast.
                // Carried anyway so applyTaskAvailability() has one rule to
                // apply rather than a list of exceptions to remember.
                return '<a href="#" class="powertaskitem" data-power="'
                    . \Initiator::e($action)
                    . '" data-access="both"><i class="fas fa-'
                    . \Initiator::e($icon)
                    . ' fa-2x"></i><br/>'
                    . \Initiator::e($label)
                    . '</a>';
            }
        );

        $modal = self::queueTaskModal(
            _('Queue task on selected hosts')
            . '<span class="queue-task-name"></span>',
            '<div id="queue-task-picker">' . $accordion . '</div>'
            . '<div id="queue-task-form-holder"></div>',
            self::makeButton(
                'queueTaskSend',
                _('Create'),
                'btn btn-primary float-end d-none'
            )
        );

        return [
            'items' => array_merge($this->_quickTaskItems(), [self::queueTaskItem()]),
            'modal' => $modal
        ];
    }
    /**
     * Carries out an immediate power action on a selection of hosts.
     *
     * Shut down and restart are `powerManagement` rows with `pmOndemand = 1`:
     * the FOG client asks for them on its next check-in, acts, and the row is
     * deleted. Wake is not a row at all -- a sleeping machine cannot ask for
     * anything, so the server sends the magic packet here and now.
     *
     * A TASK, NOT A GRANT, and it is on the task surface for that reason. It
     * acts on the hosts that are selected at the moment you press it and
     * leaves nothing standing behind it. Group POWER SCHEDULES are the other
     * thing entirely and live on the group as grants (ADR 0038); an immediate
     * action has no group-owned counterpart because a grant of "shut down
     * immediately" would fire again for every host that joined later.
     *
     * THE NAME IS THE PERMISSION. Authorization::_subToAction() reads the
     * prefix off the sub and answers `task` for `deploy`, `multicast` and
     * `task` -- so `taskPowerMulti` is gated as host.task, and renaming it to
     * something tidier like `powerMulti` would silently reclassify it as
     * host.EDIT on the POST. Anyone who could rename a host could then shut
     * down the fleet. The same convention already covers `wakeemup`,
     * which that function lists by name because it does not carry a prefix
     * (`clearpmtasks` resolves through GLOBAL_SUB_OVERRIDES); this one
     * carries the prefix instead.
     * tests/host-list-queue-task.test.php executes the resolution rather than
     * trusting the reading.
     *
     * The rest of the gate is deployMultiPost()'s, deliberately and not by
     * coincidence: the ids come from the browser, so one host outside the
     * caller's site scope must deny the whole request rather than quietly
     * acting on the rest. Pending hosts are excluded for the same reason
     * tasking excludes them -- a machine that has not been approved is not
     * one to act on.
     *
     * @return void
     */
    public function taskPowerMulti()
    {
        // Dispatch anchor. FOGPageManager::render() will not look for
        // taskPowerMultiPost() until a method literally named for the sub
        // resolves, so without this the POST below is unreachable and the
        // request is answered by the host list instead -- 200, valid JSON,
        // no msg, and a button that silently does nothing. See
        // FOGPagePost::methodNotAllowed().
        //
        // There is no GET form here on purpose: a power action takes no
        // options, which is the whole reason it is one click.
        self::methodNotAllowed();
    }
    /**
     * Carries out an immediate power action on a selection of hosts.
     *
     * See taskPowerMulti() above for why the bare method exists.
     *
     * @return void
     */
    public function taskPowerMultiPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');

        try {
            $action = trim((string)filter_input(INPUT_POST, 'action'));
            // Whitelisted, not passed through. The column is an ENUM, so an
            // unknown value would be stored as '' by a non-strict server
            // rather than refused -- a row the client reads as no action at
            // all and deletes, which looks exactly like the action having
            // been carried out.
            if (!in_array($action, ['shutdown', 'reboot', 'wol'], true)) {
                throw new \Exception(_('Unknown power action'));
            }

            $hosts = filter_input(
                INPUT_POST,
                'hosts',
                FILTER_DEFAULT,
                FILTER_REQUIRE_ARRAY
            );
            $hosts = array_values(
                array_unique(
                    array_filter(
                        array_map('intval', (array)$hosts)
                    )
                )
            );
            if (count($hosts) < 1) {
                throw new \Exception(_('No hosts are selected'));
            }
            Authorization::requirePageObjectScopeMass('host', $hosts);

            $hosts = Route::getIds(
                'host',
                [
                    'id' => $hosts,
                    'pending' => ['', 0]
                ]
            );
            if (count($hosts ?: []) < 1) {
                throw new \Exception(_('No hosts available'));
            }

            if ('wol' === $action) {
                foreach (Route::getList('host', ['id' => $hosts]) as $Host) {
                    (new Host($Host->id))->wakeOnLAN();
                }
            } else {
                // insertBatch UPSERTS against `powerManagement`.`cron`, so
                // pressing this twice before the client checks in leaves one
                // row rather than two -- which is what you want from a button
                // whose effect is "shut this machine down".
                $items = [];
                foreach ($hosts as $hostID) {
                    $items[] = [$hostID, '', '', '', '', '', 1, $action];
                }
                (new PowerManagementManager())
                    ->insertBatch(
                        [
                            'hostID',
                            'min',
                            'hour',
                            'dom',
                            'month',
                            'dow',
                            'onDemand',
                            'action'
                        ],
                        $items
                    );
            }

            self::jsonSend(
                HTTPResponseCodes::HTTP_OK,
                json_encode(
                    [
                        'msg' => sprintf(
                            _('Power action sent to %d host(s)'),
                            count($hosts)
                        )
                    ] + self::wakeWarning()
                )
            );
        } catch (\Exception $e) {
            // Always 400. Every throw above is a refusal of what was asked --
            // an unknown action, an empty or out-of-scope selection, nothing
            // left after the pending filter -- and there is no branch here
            // that can fail for the server's own reasons, so a 500 arm would
            // be a branch no request could reach.
            self::jsonSend(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(['error' => $e->getMessage()])
            );
        }
    }
    /**
     * The one-click task buttons, for the actionbox below the rows (rule R2).
     *
     * They act on the ticked rows, so they sit with the other selection
     * actions and not in a grid header. The server builds them, disabled:
     * which of the three types this install actually has, what each is
     * called in the reader's language, which icon it carries, and whether
     * the reader may task at all are all known here. fog.host.list.js
     * enables them by how many rows are ticked.
     *
     * Three types and no more. Deploy and Capture are the pair a single
     * host wants; Deploy and Multi-Cast are the pair a set of hosts wants.
     * Anything else stays behind the Queue Task button, which is where a
     * task that needs options -- a snapin choice, an account to reset, a
     * debug session -- belongs. These three take no options, which is the
     * whole reason they can be one click.
     *
     * `access` rides along rather than being hardcoded in the script: it is
     * the same ttIsAccess the Queue Task modal filters on and the same value
     * assertSelectionTaskable() refuses on, so all three agree by
     * construction. 'host' shows only for one selected row (Capture),
     * 'group' only for two or more (Multi-Cast), 'both' for any (Deploy).
     *
     * @return array
     */
    private function _quickTaskItems()
    {
        // ?node=host&sub=deployMulti resolves to host.task
        // (Authorization::_subToAction maps the 'deploy' prefix).
        return self::quickTaskItems(
            'host.task',
            [TaskType::DEPLOY, TaskType::CAPTURE, TaskType::MULTICAST],
            [
                TaskType::CAPTURE => _('Select one host only'),
                TaskType::MULTICAST => _('Select two or more hosts')
            ]
        );
    }
    /**
     * The task options form for an ad-hoc selection of hosts.
     *
     * Deliberately takes a COUNT and not the ids. The form does not vary by
     * which hosts were picked -- only by task type -- and putting a few
     * hundred ids in a query string to build a form that ignores them buys
     * nothing and eventually exceeds the request line. The ids are posted to
     * deployMultiPost(), which is where they are checked and used.
     *
     * The count is not decoration: it decides whether the chosen type is
     * even applicable. `ttIsAccess = 'group'` (Multi-Cast) needs more than
     * one host to mean anything, and `ttIsAccess = 'host'` (Capture) needs
     * exactly one -- capturing an image from several machines at once is not
     * a thing. The script hides those entries, and this refuses them, so a
     * hand-made request gets the same answer as the UI.
     *
     * @return void
     */
    public function deployMulti()
    {
        header('Content-type: application/json');
        global $type;

        try {
            if (!is_numeric($type) || $type < 1) {
                $type = 1;
            }
            $count = (int)filter_input(INPUT_GET, 'count');
            if ($count < 1) {
                throw new \Exception(_('No hosts are selected'));
            }

            $TaskType = new TaskType($type);
            if (!$TaskType->isValid()) {
                throw new \Exception(
                    sprintf(
                        _('Task type %d is missing from this server.'),
                        $type
                    )
                );
            }
            $this->assertSelectionTaskable($TaskType, $count);

            $this->title = $TaskType->get('name');

            $labelClass = 'col-sm-3 col-form-label';

            // A Multi-Cast task carries one image for every selected host,
            // so the admin picks it, first in the form. The selection's
            // shared image is preselected; with none shared nothing is, and
            // the admin has to choose. The hosts keep their own assigned
            // image either way. Unicast can offer an archived generation
            // of the image the selected hosts share.
            $defaultID = '';
            // The hosts whose images decide the options; empty unless the
            // form was sent every one of them.
            $formHosts = [];
            if ($TaskType->isMulticast() || $TaskType->isDeploy()) {
                $selected = filter_input(
                    INPUT_GET,
                    'hosts',
                    FILTER_DEFAULT,
                    FILTER_REQUIRE_ARRAY
                );
                $selected = array_values(
                    array_unique(
                        array_filter(
                            array_map('intval', (array)$selected)
                        )
                    )
                );
                $inScope = $selected && !array_filter($selected, static function ($id): bool {
                    return !Authorization::objectInScope('host', $id);
                });
                if ($selected && ($TaskType->isMulticast() || $inScope)) {
                    $defaultID = GroupManagement::sharedMemberImageID($selected) ?: '';
                }
                // A large selection sends a sample of its ids.
                if ($inScope && count($selected) === $count) {
                    $formHosts = $selected;
                }
            }
            $fields = $this->taskingOptionFields($type, $labelClass, $formHosts);
            if ($TaskType->isMulticast()) {
                $imageSelect = ImageManagement::multicastImageSelect($defaultID);
                $fields = self::fastmerge(
                    [
                        self::makeLabel(
                            $labelClass,
                            'image',
                            _('Image to deploy')
                        ) => str_replace(
                            '<select ',
                            '<select required ',
                            $imageSelect
                        )
                        . '<p class="form-text">'
                        . _(
                            'Every selected host receives this image. '
                            . 'Each host keeps its own assigned image.'
                        )
                        . '</p>'
                    ],
                    $fields
                );
            } elseif ($TaskType->isDeploy() && '' !== $defaultID && Authorization::objectInScope('image', $defaultID)) {
                $fields[self::makeLabel($labelClass, 'archiveGeneration', _('Image generation'))]
                    = self::generationWhen(self::selectForm('archiveGeneration', self::archiveChoices($defaultID), 'current', true))
                    . '<input type="hidden" name="archiveImageID" value="' . (int)$defaultID . '">';
            }

            $buttons = '';
            self::$HookManager->processEvent(
                'HOST_CREATE_TASKING',
                [
                    'fields' => &$fields,
                    'buttons' => &$buttons,
                    'Host' => &$this->obj
                ]
            );
            $rendered = self::formFields($fields);
            unset($fields);
            ob_start();
            echo self::makeFormTag(
                '',
                'host-deploy-multi-form',
                '../management/index.php?node=host&sub=deployMulti&type='
                . (int)$type,
                'post',
                'application/x-www-form-urlencoded',
                true
            );
            echo $rendered;
            echo $buttons;
            echo '</form>';
            $msg = json_encode(
                [
                    'msg' => ob_get_clean(),
                    'title' => _('Create task form success')
                ]
            );
            $code = HTTPResponseCodes::HTTP_SUCCESS;
        } catch (\Exception $e) {
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Create task form fail')
                ]
            );
            $code = HTTPResponseCodes::HTTP_BAD_REQUEST;
        }
        $this->jsonSend($code, $msg);
    }
    /**
     * Refuses a task type the selection size cannot support.
     *
     * Shared by the form builder and the create, so a request that skips the
     * UI is answered the same way the UI would have.
     *
     * @param object $TaskType the task type being created
     * @param int    $count    how many hosts are selected
     *
     * @throws \Exception
     *
     * @return void
     */
    private function assertSelectionTaskable($TaskType, $count)
    {
        $access = $TaskType->get('access');
        if ('group' === $access && $count < 2) {
            throw new \Exception(
                sprintf(
                    _('%s needs more than one host'),
                    $TaskType->get('name')
                )
            );
        }
        if ('host' === $access && $count > 1) {
            throw new \Exception(
                sprintf(
                    _('%s can only be run on one host at a time'),
                    $TaskType->get('name')
                )
            );
        }
    }
    /**
     * Creates the tasking for an ad-hoc selection of hosts.
     *
     * Instant only. A scheduled task is one `scheduledTasks` row carrying a
     * single hostID plus an isGroupTask flag, so it can name a host or a
     * group and has nowhere to put a set of hosts that is neither. Giving it
     * one is a schema change; until then the list creates tasks now and the
     * edit page still schedules them per host or per group.
     *
     * The work itself goes through Group::createImagePackage() on a Group
     * that is built here and never saved. That is not a shortcut around the
     * host path -- it is the only path that gets Multi-Cast right. One
     * multicast session has to cover the whole selection: one port, one
     * sender, one row per host in multicastSessionsAssoc. Looping
     * Host::createImagePackage() would create a separate session per host
     * and none of them would ever stream. Hosts that resolve to different
     * storage groups cannot share a sender: the post answers 409 with the
     * groups and, once the admin confirms (splitByStorageGroup=1), makes one
     * session for each (#2313).
     *
     * @return void
     */
    public function deployMultiPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        self::$HookManager->processEvent('HOST_DEPLOY_POST');

        $serverFault = false;
        try {
            global $type;
            if (!is_numeric($type) || $type < 1) {
                $type = 1;
            }

            $hosts = filter_input(
                INPUT_POST,
                'hosts',
                FILTER_DEFAULT,
                FILTER_REQUIRE_ARRAY
            );
            $hosts = array_values(
                array_unique(
                    array_filter(
                        array_map('intval', (array)$hosts)
                    )
                )
            );
            if (count($hosts) < 1) {
                throw new \Exception(_('No hosts are selected'));
            }
            // Airtight: one id outside the caller's site scope denies the
            // whole request rather than quietly tasking the rest. The ids
            // come from the browser, so this is the only place they are
            // bounded.
            Authorization::requirePageObjectScopeMass('host', $hosts);

            $TaskType = new TaskType($type);
            if (!$TaskType->isValid()) {
                throw new \Exception(
                    sprintf(
                        _('Task type %d is missing from this server.'),
                        $type
                    )
                );
            }
            Authorization::assertTaskType($TaskType->get('id'), 'host');
            // Update firmware first needs the deploy permission above and
            // tasktype.30 (#2457). Refused before any task is created.
            $firmwareFirst = $this->_assertFirmwareFirstAllowed('host');
            $this->assertSelectionTaskable($TaskType, count($hosts));
            $generation = self::archiveGenerationFor(
                self::requestParam('archiveGeneration', 'current'),
                $TaskType->isDeploy() && !$TaskType->isMulticast()
            );
            $submittedCount = count($hosts);

            // Pending hosts cannot be tasked -- the same refusal the single
            // host path makes, applied to the selection.
            $hosts = Route::getIds(
                'host',
                [
                    'id' => $hosts,
                    'pending' => ['', 0]
                ]
            );
            if (count($hosts ?: []) < 1) {
                throw new \Exception(_('No hosts available to be tasked'));
            }

            // A Multi-Cast task carries the image the admin picked, so the
            // hosts' own images no longer matter to it and hosts with no
            // assigned image are tasked too. One session, one image: the
            // picked one. Every other imaging task still drops the hosts
            // with no image.
            $imageID = 0;
            // The images of the hosts that a unicast imaging task uses.
            $imageIDs = [];
            if (null !== $generation) {
                $imageID = (int)filter_input(INPUT_POST, 'archiveImageID', FILTER_VALIDATE_INT);
                if ($imageID < 1 || count($hosts) !== $submittedCount
                    || $imageID !== GroupManagement::sharedMemberImageID($hosts)
                ) {
                    throw new \Exception(_('All selected hosts must be registered and still share the selected image'));
                }
                Authorization::requirePageObjectScope('image', $imageID);
            } elseif ($TaskType->isMulticast()) {
                $imageID = (int)filter_input(INPUT_POST, 'image');
                if ($imageID < 1) {
                    throw new \Exception(_('Select an image to deploy'));
                }
                // The id comes from the browser: checked like the image page.
                Authorization::requirePageObjectScope('image', $imageID);
            } elseif ($TaskType->isImagingTask()) {
                $withImage = [];
                foreach (Route::getList('host', ['id' => $hosts]) as $Host) {
                    if (!$Host->imageID) {
                        continue;
                    }
                    $withImage[] = (int)$Host->id;
                    $imageIDs[] = (int)$Host->imageID;
                }
                if (count($withImage) < 1) {
                    throw new \Exception(_('No hosts are assigned an image'));
                }
                if (WimEdition::isUnicastDeploy($TaskType)) {
                    WimEdition::requirePageMayDeploy($imageIDs);
                }
                $hosts = $withImage;
            }

            // Password reset setup
            $passreset = trim(
                (string)filter_input(INPUT_POST, 'account')
            );
            if (TaskType::PASSWORD_RESET == $type
                && !$passreset
            ) {
                throw new \Exception(_('Password reset requires a user account'));
            }

            // Snapin setup
            $enableSnapins = (int)filter_input(INPUT_POST, 'snapin');
            if (0 === $enableSnapins) {
                $enableSnapins = -1;
            }
            if (TaskType::DEPLOY_NO_SNAPINS === $type || $enableSnapins < -1) {
                $enableSnapins = 0;
            }
            $snapinAbortOnFailure = isset($_POST['snapinAbortOnFailure']);

            $enableShutdown = isset($_POST['shutdown']);

            $enableDebug = isset($_POST['debug']) || isset($_POST['isDebugTask']);

            $wol = (TaskType::WAKE_UP == $type) || isset($_POST['wol']);

            // The multicast IP family (#2152). This list is instant only.
            $family = self::multicastFamilyFor(
                filter_input(INPUT_POST, 'mcastFamily'),
                $TaskType->isMulticast(),
                'instant'
            );

            // The carrier for the selection. Never saved -- nothing reads it
            // back and a groups row would outlive the tasking it exists for.
            // Group::loadHosts() short circuits on an unsaved group, so the
            // ids set here are the ids used.
            $Selection = (new Group())
                ->set(
                    'name',
                    sprintf(
                        ngettext(
                            /* translators: %d is a number of hosts */
                            '%d selected host',
                            '%d selected hosts',
                            count($hosts)
                        ),
                        count($hosts)
                    )
                )
                ->set('hosts', $hosts);

            // getItem(), not indiv(): a deleted task type used to end the
            // response with a 404 rather than report it. Refs ADR 0011.
            $tasktype = Route::getItem('tasktype', $type);
            if (!$tasktype) {
                throw new \Exception(
                    sprintf(
                        _('Task type %d is missing from this server.'),
                        $type
                    )
                );
            }
            // The answer to the speed split 409 below (#2391). None posted
            // asks; keep or apply answers; anything else refuses.
            [$speedSplit, $slowHostIDs] = self::speedSplitAnswer();
            // Filled by reference; this list has no use for it.
            /** @var array<int> $leftOutIDs */
            $leftOutIDs = [];
            // Opt-in for a capture: createImagePackage() cancels the hosts'
            // queued snapins once the task is certain, so the capture is not
            // refused over them (forum 18325).
            $reportConflicts = '1' === filter_input(INPUT_POST, 'reportTaskConflicts');
            // The answer "Leave out all busy hosts" of the conflict dialog.
            $isExclude = $reportConflicts && 'exclude' === filter_input(INPUT_POST, 'conflicts');
            if ($isExclude && null === $generation) {
                // The ordinary create skips the busy hosts itself.
                $reportConflicts = false;
            } elseif ($isExclude) {
                // An archived deploy has no such skip: it is one task for each host.
                $hosts = TaskConflicts::freeHosts($Selection->targetHostIDs(), $tasktype);
                if (!$hosts) {
                    throw new \Exception(_('No hosts available to task'));
                }
                $Selection->set('hosts', $hosts);
            }
            if (null !== $generation) {
                $createTask = static fn (?callable $guard = null) => Host::createArchivedBulkDeployments($hosts, $imageID, $generation, $tasktype, [
                    'name' => sprintf('%s Task', $TaskType->get('name')),
                    'username' => self::$FOGUser->get('name'),
                    'shutdown' => $enableShutdown,
                    'debug' => $enableDebug,
                    'snapins' => $enableSnapins,
                    'snapinAbort' => $snapinAbortOnFailure,
                    'wol' => $wol,
                    'firmwareFirst' => $firmwareFirst,
                ], $guard);
            } else {
                $createTask = static function (?callable $guard = null) use (
                    $Selection,
                    $TaskType,
                    $enableDebug,
                    $enableShutdown,
                    $enableSnapins,
                    $family,
                    $firmwareFirst,
                    $imageID,
                    $passreset,
                    $reportConflicts,
                    $slowHostIDs,
                    $snapinAbortOnFailure,
                    $speedSplit,
                    $tasktype,
                    $wol,
                    &$leftOutIDs
                ): void {
                    $Selection->createImagePackage(
                        $tasktype,
                        sprintf('%s Task', $TaskType->get('name')),
                        $enableShutdown,
                        $enableDebug,
                        $enableSnapins,
                        true,
                        self::$FOGUser->get('name'),
                        $passreset,
                        false,
                        $wol,
                        false,
                        $snapinAbortOnFailure,
                        0,
                        0,
                        isset($_POST['cancelSnapins']),
                        $family,
                        $imageID,
                        [],
                        $leftOutIDs,
                        // The admin's answer to the 409 below: one multicast
                        // session for each storage group (#2313).
                        '1' === (string)filter_input(
                            INPUT_POST,
                            'splitByStorageGroup'
                        ),
                        // Asks, then re-posted with the storage group confirmation
                        // above.
                        $speedSplit,
                        $slowHostIDs,
                        $firmwareFirst,
                        null,
                        $reportConflicts ? $Selection->targetHostIDs() : null,
                        $guard
                    );
                };
            }
            if ($reportConflicts) {
                // An archived deploy is one task of its own for each host.
                TaskConflicts::admit($Selection->targetHostIDs(), $tasktype, null === $generation, $createTask);
            } else {
                $createTask();
            }

            $code = HTTPResponseCodes::HTTP_CREATED;
            $hook = 'HOST_DEPLOY_SUCCESS';
            $msg = json_encode(
                [
                    // No number after "leave out": it tells how many busy
                    // hosts there are, also those that the user may not see.
                    'msg' => $isExclude ? _('Tasking created for the hosts that were free') : sprintf(
                        // ngettext, not _(): a single-host tasking is by
                        // far the commonest thing this method does, and it
                        // used to answer "Tasking created for 1 hosts".
                        // The count is passed twice on purpose -- once to
                        // choose the form, once for sprintf to interpolate.
                        ngettext(
                            /* translators: %d is a number of hosts */
                            'Tasking created for %d host',
                            'Tasking created for %d hosts',
                            count($hosts)
                        ),
                        count($hosts)
                    ),
                    'title' => _('Create Task Success')
                ] + self::wakeWarning(WimReadiness::taskWarning($imageIDs, $TaskType->isCapture()))
            );
        } catch (RouteProblem $e) {
            $code = $e->getCode();
            $hook = 'HOST_DEPLOY_FAIL';
            $msg = TaskConflicts::webReply($e, false, count($hosts) > 1);
        } catch (MulticastSplitRequired $e) {
            // The selection spans storage groups and nothing was created.
            // 409 with the groups, so the browser asks and posts again with
            // splitByStorageGroup=1 (#2313).
            $code = HTTPResponseCodes::HTTP_CONFLICT;
            $hook = 'HOST_DEPLOY_FAIL';
            $msg = self::multicastSplitBody($e);
        } catch (MulticastSpeedSplitSuggested $e) {
            // Some selected hosts are much slower and nothing was created.
            // 409 with the hosts, so the browser asks and posts again with
            // speedSplit=keep or apply (#2391).
            $code = HTTPResponseCodes::HTTP_CONFLICT;
            $hook = 'HOST_DEPLOY_FAIL';
            $msg = self::multicastSpeedSplitBody($e);
        } catch (\Exception $e) {
            // A refusal is a property of the request or of configuration the
            // caller has to fix (image not enabled, not replicated to the
            // group): 400, or 403 for a task type the role may not start.
            // A write createImagePackage() could not make is a 500 (#3459).
            $error = self::taskFailureText($e, $serverFault);
            $code = self::failureCode($e, $serverFault);
            if (MulticastSession::PORT_LOCK_BUSY === $e->getCode()) {
                $code = MulticastSession::busyStatus();
            }
            $hook = 'HOST_DEPLOY_FAIL';
            $msg = json_encode(
                [
                    'error' => $error,
                    'title' => _('Create Task Fail')
                ]
            );
        }

        $this->jsonHookResponse(
            [
                'Host' => &$this->obj,
                'hook' => &$hook,
                'code' => &$code,
                'msg' => &$msg,
                'serverFault' => &$serverFault
            ],
            $hook
        );
    }
    /**
     * Tasking for this host.
     *
     * @return void
     */
    public function deploy()
    {
        header('Content-type: application/json');
        global $type;
        global $id;

        try {
            if (!is_numeric($type) || $type < 1) {
                $type = 1;
            }
            // getItem(), not indiv(): a deleted task type used to end the
            // response with a 404 rather than report it. Refs ADR 0011.
            $TaskType = Route::getItem('tasktype', $type);
            if (!$TaskType) {
                throw new \Exception(
                    sprintf(
                        _('Task type %d is missing from this server.'),
                        $type
                    )
                );
            }
            Authorization::assertTaskType(
                $TaskType->id,
                'host',
                $this->obj->get('id')
            );

            $this->title = $TaskType->name
                . ' '
                . $this->obj->get('name');

            $imagingTypes = $TaskType->isImagingTask;

            $iscapturetask = $TaskType->isCapture;

            $isdebug = $TaskType->isDebug;

            $image = $this->obj->getImage();

            if ($this->obj->get('pending') > 0) {
                throw new \Exception(_('Cannot task pending hosts'));
            }
            if ($imagingTypes
                && !$image->isValid()
            ) {
                throw new \Exception(_('Assigned image is invalid'));
            }
            if ($imagingTypes
                && $image->get('isEnabled') < 1
            ) {
                throw new \Exception(_('Assigned image is not enabled'));
            }
            if ($imagingTypes
                && $iscapturetask
                && $image->get('protected')
            ) {
                throw new \Exception(_('Assigned image is protected'));
            }
            $labelClass = 'col-sm-3 col-form-label';
            // Shared with GroupManagement::deploy() and deployMulti(); the
            // three forms differ only in which hosts they apply to.
            $fields = $this->taskingOptionFields(
                $type,
                $labelClass,
                [],
                (int)$image->get('id')
            );
            // #2419: a single-host unicast Deploy can let the person at the
            // client choose the target disk. Shown on a debug Deploy too: it
            // reads the disk through the same FOS path.
            if ($TaskType->isDeploy) {
                $fields[self::makeLabel($labelClass, 'archiveGeneration', _('Image generation'))]
                    = self::generationWhen($TaskType->isMulticast
                        ? self::multicastArchiveSelect((int)$image->get('id'))
                        : self::selectForm('archiveGeneration', self::archiveChoices((int)$image->get('id')), 'current', true))
                    . '<input type="hidden" name="archiveImageID" value="' . (int)$image->get('id') . '">';
            }
            if ($TaskType->isDeploy && !$TaskType->isMulticast) {
                $fields = self::fastmerge(
                    $fields,
                    [
                        self::makeLabel(
                            $labelClass,
                            'diskselect',
                            _('Choose the target disk at the client')
                        ) => self::makeInput(
                            '',
                            'diskselect',
                            '',
                            'checkbox',
                            'diskselect',
                            '',
                            false,
                            false,
                            -1,
                            -1,
                            // Only an instant task takes a disk choice. A
                            // ticked box stays on the screen and posts, so the
                            // server refuses it instead of dropping it.
                            self::fieldWhen([
                                ['instant' => ['checked']],
                                ['diskselect' => ['checked']]
                            ])
                        )
                    ]
                );
            }
            $fields = self::fastmerge(
                $fields,
                $this->scheduleTypeFields($labelClass, $isdebug, $type)
            );

            // $buttons is echoed below, after the rendered fields. It was
            // passed here by reference while being neither initialized nor
            // rendered, so the argument this hook advertises did nothing and
            // said nothing. Empty by default -- the modal's own Create button
            // lives in its static footer, not in this fragment.
            $buttons = '';
            self::$HookManager->processEvent(
                'HOST_CREATE_TASKING',
                [
                    'fields' => &$fields,
                    'buttons' => &$buttons,
                    'Host' => &$this->obj
                ]
            );
            $rendered = self::formFields($fields);
            unset($fields);
            ob_start();
            echo self::makeFormTag(
                '',
                'host-deploy-form',
                $this->formAction,
                'post',
                'application/x-www-form-urlencoded',
                true
            );
            echo $rendered;
            echo $buttons;
            echo '</form>';
            $msg = json_encode(
                [
                    'msg' => ob_get_clean(),
                    'title' => _('Create task form success')
                ]
            );
            $code = HTTPResponseCodes::HTTP_SUCCESS;
        } catch (\Exception $e) {
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Create task form fail')
                ]
            );
            $code = HTTPResponseCodes::HTTP_BAD_REQUEST;
        }
        $this->jsonSend($code, $msg);
    }
    /**
     * The generations a host form offers.
     *
     * @param int $imageID The host's image.
     *
     * @return array<string, string> Available Web generation selections.
     */
    private static function archiveChoices(int $imageID): array
    {
        $choices = ['current' => _('Current')];
        foreach ((new ImageArchiveManager())->deploymentChoices($imageID) as $generation => $recorded) {
            $choices['archive:' . $generation] = ImageArchiveManager::generationLabel($generation, $recorded);
        }
        return $choices;
    }

    /**
     * The generation select of a host's Multi-Cast form.
     *
     * @param int $imageID The host's image.
     *
     * @return string
     */
    private static function multicastArchiveSelect(int $imageID): string
    {
        $choices = ['current' => _('Current')];
        $sizes = (new ImageManifestFileManager())->generationSizes([$imageID])[$imageID] ?? [];
        $disabled = [];
        foreach ((new ImageArchiveManager())->deploymentChoices($imageID) as $generation => $recorded) {
            $value = 'archive:' . $generation;
            $option = ImageArchiveManager::multicastOption($generation, $recorded, $sizes[$generation] ?? null);
            $choices[$value] = $option['label'];
            if ($option['disabled']) {
                $disabled['value="' . $value . '"'] = 'value="' . $value . '" disabled';
            }
        }
        return strtr(self::selectForm('archiveGeneration', $choices, 'current', true), $disabled);
    }

    /**
     * Read the Web form's explicit archived selection.
     *
     * @param mixed $choice Submitted form value.
     * @param bool $instantUnicast Whether this task can select an archive.
     * @param bool $instantMulticast Whether it is a multicast that can.
     * @return int|null The generation, or null for Current.
     */
    public static function archiveGenerationFor($choice, bool $instantUnicast, bool $instantMulticast = false): ?int
    {
        if ('' === $choice || 'current' === $choice) {
            return null;
        }
        if (($instantUnicast || $instantMulticast) && is_string($choice) && preg_match('/^archive:(0|[1-9][0-9]{0,9})$/D', $choice, $match)) {
            $generation = filter_var($match[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
            if (false !== $generation) {
                return $generation;
            }
        }
        throw new \Exception($instantMulticast
            ? _('Select a valid archived generation for multicast')
            : _('Select a valid archive generation for an instant unicast deploy'));
    }

    /**
     * Actually creates the tasking.
     *
     * @return void
     */
    public function deployPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        self::$HookManager->processEvent('HOST_DEPLOY_POST');

        $serverFault = false;
        try {
            global $type;
            if (!is_numeric($type) && $type > 0) {
                $type = 1;
            }

            // getItem(), not indiv(): a deleted task type used to end the
            // response with a 404 rather than report it. Refs ADR 0011.
            $TaskType = Route::getItem('tasktype', $type);
            if (!$TaskType) {
                throw new \Exception(
                    sprintf(
                        _('Task type %d is missing from this server.'),
                        $type
                    )
                );
            }
            Authorization::assertTaskType(
                $TaskType->id,
                'host',
                $this->obj->get('id')
            );
            // Update firmware first needs the deploy permission above and
            // tasktype.30 (#2457). Refused before any task is created.
            $firmwareFirst = $this->_assertFirmwareFirstAllowed(
                'host',
                $this->obj->get('id')
            );
            // Pending check.
            if ($this->obj->get('pending')) {
                throw new \Exception(_('Pending hosts cannot be tasked'));
            }
            // Password reset setup
            $passreset = trim(
                (string)filter_input(INPUT_POST, 'account')
            );
            if (TaskType::PASSWORD_RESET == $TaskType->id
                && !$passreset
            ) {
                throw new \Exception(_('Password reset requires a user account'));
            }

            // Snapin setup
            $enableSnapins = (int)filter_input(INPUT_POST, 'snapin');
            if (0 === $enableSnapins) {
                $enableSnapins = -1;
            }
            if (TaskType::DEPLOY_NO_SNAPINS === $TaskType->id
                || $enableSnapins < -1
            ) {
                $enableSnapins = 0;
            }
            $snapinAbortOnFailure = isset($_POST['snapinAbortOnFailure']);

            // Generic setup
            $imagingTasks = $TaskType->isImagingTask;
            $taskName = sprintf(
                '%s Task',
                $TaskType->name
            );

            // Shutdown setup
            $shutdown = isset($_POST['shutdown']);
            $enableShutdown = false;
            if ($shutdown) {
                $enableShutdown = true;
            }

            // Debug setup
            $enableDebug = false;
            $debug = isset($_POST['debug']);
            $isdebug = isset($_POST['isDebugTask']);
            if ($debug || $isdebug) {
                $enableDebug = true;
            }

            // Bypass Bitlocker
            $bypassbitlocker = isset($_POST['bitlocker']);

            // Cancel queued snapins before a capture (forum 18325). A
            // scheduled task stores it in stCancelSnapins, so the capture
            // does the same when it runs.
            $cancelSnapins = isset($_POST['cancelSnapins']);

            // Choose the target disk at the client (#2419).
            $diskSelect = isset($_POST['diskselect']);

            // WOL setup
            $wol = false;
            $wolon = isset($_POST['wol']);
            if (TaskType::WAKE_UP == $type || $wolon) {
                $wol = true;
            }

            // Schedule Type setup + Delayed/Cron checks.
            [
                'scheduleType' => $scheduleType,
                'scheduleDeployTime' => $scheduleDeployTime,
                'min' => $min,
                'hour' => $hour,
                'dom' => $dom,
                'month' => $month,
                'dow' => $dow
            ] = $this->validateScheduleType();
            $archiveGeneration = self::archiveGenerationFor(
                self::requestParam('archiveGeneration', 'current'),
                $TaskType->isDeploy && !$TaskType->isMulticast && 'instant' === $scheduleType,
                $TaskType->isMulticast && 'instant' === $scheduleType
            );
            // The generation belongs to the image the form showed. The host
            // can have another image by now.
            if (null !== $archiveGeneration
                && (int)filter_input(INPUT_POST, 'archiveImageID', FILTER_VALIDATE_INT)
                    !== (int)$this->obj->get('imageID')
            ) {
                throw new \Exception(_('The host no longer uses the selected image'));
            }
            // Picking an old generation names the image, so it is checked as
            // on the host list and in the API. The current one is not.
            if (null !== $archiveGeneration) {
                Authorization::requirePageObjectScope('image', (int)$this->obj->get('imageID'));
            }
            if ($diskSelect && $scheduleType != 'instant') {
                throw new \Exception(
                    _('Choosing the target disk at the client needs an instant task')
                );
            }
            $this->_assertFirmwareFirstAllowed(
                'host',
                $this->obj->get('id'),
                $scheduleType != 'instant'
            );

            // The multicast IP family (#2152). A scheduled task cannot hold
            // one, so a non-Auto family is refused there.
            $family = self::multicastFamilyFor(
                filter_input(INPUT_POST, 'mcastFamily'),
                (bool)$TaskType->isMulticast,
                $scheduleType
            );

            // Task Type Imaging Checks.
            if ($TaskType->isImagingTask) {
                $Image = $this->obj->getImage();
                if (!$Image->isValid()) {
                    throw new \Exception(_('Image is invalid'));
                }
                if (!$Image->get('isEnabled')) {
                    throw new \Exception(_('Image is not enabled'));
                }
                if ($TaskType->isCapture) {
                    $Image->assertCapturable();
                }
                if ($TaskType->isDeploy && !$TaskType->isMulticast) {
                    WimEdition::requirePageMayDeploy([(int)$Image->get('id')]);
                }
            }

            // Actually create tasking
            if ($scheduleType == 'instant') {
                $createTask = fn (?callable $guard = null) => $this->obj->createImagePackage(
                    $TaskType,
                    $taskName,
                    $enableShutdown,
                    $enableDebug,
                    $enableSnapins,
                    false,
                    self::$FOGUser->get('name'),
                    $passreset,
                    false,
                    $wol,
                    $bypassbitlocker,
                    $snapinAbortOnFailure,
                    0,
                    0,
                    $cancelSnapins,
                    $family,
                    0,
                    0,
                    $diskSelect,
                    $firmwareFirst,
                    $archiveGeneration,
                    $guard
                );
                if (null !== $archiveGeneration && $TaskType->isMulticast) {
                    $package = $createTask;
                    $createTask = fn (?callable $guard = null) => $this->obj->createArchivedMulticast($package, (bool)$wol, $guard);
                }
                if ('1' === filter_input(INPUT_POST, 'reportTaskConflicts')) {
                    TaskConflicts::admit([(int)$this->obj->get('id')], $TaskType, false, $createTask);
                } else {
                    $createTask();
                }
            } else {
                $ScheduledTask = (new ScheduledTask())
                    ->set('taskTypeID', $TaskType->id)
                    ->set('name', $taskName)
                    ->set('hostID', $this->obj->get('id'))
                    ->set('shutdown', $enableShutdown)
                    ->set('other2', $enableSnapins)
                    ->set('other1', (int)$snapinAbortOnFailure)
                    ->set('type', 'single' == $scheduleType ? 'S' : 'C')
                    ->set('isGroupTask', 0)
                    ->set('other3', self::$FOGUser->get('name'))
                    ->set('isActive', 1)
                    ->set('other4', $wol)
                    ->set('other5', $bypassbitlocker)
                    ->set('cancelSnapins', (int)$cancelSnapins);
                if ($scheduleType == 'single') {
                    $ScheduledTask->set(
                        'scheduleTime',
                        $scheduleDeployTime->getTimestamp()
                    );
                } elseif ($scheduleType == 'cron') {
                    $ScheduledTask
                        ->set('minute', $min)
                        ->set('hour', $hour)
                        ->set('dayOfMonth', $dom)
                        ->set('month', $month)
                        ->set('dayOfWeek', $dow);
                }
                if (!$ScheduledTask->save()) {
                    $serverFault = true;
                    throw new \Exception(_('Failed to create scheduled task'));
                }
            }

            $code = HTTPResponseCodes::HTTP_CREATED;
            $hook = 'HOST_DEPLOY_SUCCESS';
            $msg = json_encode(
                [
                    'msg' => _('Create tasking succeeded'),
                    'title' => _('Create Task Success')
                ] + self::wakeWarning(
                    WimReadiness::taskWarning(
                        // An archived generation is Partclone and runs in FOS.
                        $TaskType->isImagingTask && null === $archiveGeneration
                            ? [(int)$this->obj->get('imageID')]
                            : [],
                        (bool)$TaskType->isCapture
                    )
                )
            );
        } catch (RouteProblem $e) {
            $code = $e->getCode();
            $hook = 'HOST_DEPLOY_FAIL';
            $msg = TaskConflicts::webReply($e);
        } catch (\Exception $e) {
            // Before the status: a server fault sets $serverFault here.
            $error = self::taskFailureText($e, $serverFault);
            // 403 for a task type the role may not start.
            $code = self::failureCode($e, $serverFault);
            if (MulticastSession::PORT_LOCK_BUSY === $e->getCode()) {
                $code = MulticastSession::busyStatus();
            }
            $hook = 'HOST_DEPLOY_FAIL';
            $msg = json_encode(
                [
                    'error' => $error,
                    'title' => _('Create Task Fail')
                ]
            );
        }

        $this->jsonHookResponse(
            [
                'Host' => &$this->obj,
                'hook' => &$hook,
                'code' => &$code,
                'msg' => &$msg,
                'serverFault' => &$serverFault
            ],
            $hook
        );
    }
    /**
     * Get the login history for this host.
     *
     * @return void
     */
    public function getLoginHist()
    {
        $this->renderHistoryData($this->obj->get('id'), 'usertracking');
    }
    /**
     * Get the image history for this host.
     *
     * @return void
     */
    public function getImageHist()
    {
        // taskLog since imagingLog was retired (ADR 0022 decision 3). The
        // tab shows more than it used to: every state a task passed through,
        // failures included, where imagingLog only ever held runs that had
        // been started and the last one to start at that.
        $this->renderHistoryData($this->obj->get('id'), 'tasklog');
    }
    /**
     * Get the snapin history for this host.
     *
     * @return void
     */
    public function getAgentActivity()
    {
        header('Content-type: application/json');
        // The same read AgentActivityManagement::getHostActivity() performs,
        // so the host tab and the Logging page cannot drift into showing
        // different histories for one machine. A LIKE on the prefix rather
        // than a list of type names: a new fact kind is a registry entry and
        // a block in the poll, not a third place to remember to edit.
        Route::listem(
            'auditlog',
            [
                'type' => AgentActivityManagement::TYPE_PREFIX . '%',
                'subjectType' => 'host',
                'subjectID' => (int)$this->obj->get('id')
            ],
            false,
            'AND',
            'id'
        );
        http_response_code(HTTPResponseCodes::HTTP_SUCCESS);
        echo Route::getData();
        exit;
    }
    /**
     * Serves the host's snapin history rows.
     *
     * @return void
     */
    public function getSnapinHist()
    {
        $this->renderSnapinHistoryData($this->obj->get('id'));
    }
    /**
     * Serves the host's software status grid.
     *
     * Joined to `software` for display (name/package/desired state), built
     * directly against FOGManagerController::complex() rather than through
     * Route::listem() -- listem()'s per-class column building (the
     * `taskTypeName`/`snapinLink`-style extras) lives entirely in
     * route.class.php, which this pass does not touch, so the join and the
     * DataTables envelope are assembled here instead, with the same generic
     * paging/search/order engine every other grid in FOG runs through.
     *
     * @return void
     */
    public function getSoftwareStatus()
    {
        header('Content-type: application/json');
        parse_str(
            file_get_contents('php://input'),
            $request
        );
        $hostID = (int)$this->obj->get('id');
        // softwareID => the effective state (the link's override, else the
        // entry's own swState), for the entries the resolver lists. The
        // 'desired' column shows it.
        $effective = [];
        // GH-2129: show only rows for entries the host currently resolves
        // to (disabled ones included). A dropped entry's last row never
        // updates and reads as a live duplicate. Rows stay in the table.
        // null = resolver failed, so no extra filter is applied.
        $resolvedIDs = null;
        $details = $this->_resolvedSoftware($hostID);
        if (null !== $details) {
            $resolvedIDs = [];
            foreach ($details as $detail) {
                $resolvedIDs[] = (int)$detail['id'];
                $effective[(int)$detail['id']] = $detail['effective'];
            }
        }
        $where = sprintf('`softwareStatus`.`sstHostID` = %d', $hostID);
        if (null !== $resolvedIDs) {
            // Ids are ints, so they are safe to inline. An empty set
            // matches nothing.
            $where .= count($resolvedIDs) > 0
                ? ' AND `softwareStatus`.`sstSoftwareID` IN ('
                    . implode(',', $resolvedIDs) . ')'
                : ' AND 1 = 0';
        }
        $columns = [
            ['db' => 'sstID', 'dt' => 'id'],
            ['db' => 'swName', 'dt' => 'software'],
            ['db' => 'swPackage', 'dt' => 'package'],
            // swVersion carries no column of its own in the grid; the
            // 'desired' formatter below reads it off the row, so it still
            // has to be selected.
            ['db' => 'swVersion', 'dt' => 'version'],
            // Likewise sstSoftwareID: not displayed, read by 'desired' to
            // look up the effective state.
            ['db' => 'sstSoftwareID', 'dt' => 'softwareID'],
            [
                'db' => 'swState',
                'dt' => 'desired',
                // The text comes from every rule that touches the host.
                'nogroup' => true,
                'formatter' => function ($state, $row) use ($effective) {
                    $state = $effective[(int)($row['sstSoftwareID'] ?? 0)]
                        ?? $state;
                    if ('absent' === $state) {
                        return _('absent');
                    }
                    $version = trim((string)($row['swVersion'] ?? ''));
                    return _('present') . ' '
                        . ('' !== $version ? $version : _('latest'));
                }
            ],
            ['db' => 'sstInstalledVersion', 'dt' => 'installed'],
            ['db' => 'sstStatus', 'dt' => 'status'],
            ['db' => 'sstReturnCode', 'dt' => 'returnCode'],
            ['db' => 'sstChecked', 'dt' => 'checked'],
            ['db' => 'sstDetails', 'dt' => 'details']
        ];
        $sqlstr = "SELECT `%s`
            FROM `%s`
            LEFT OUTER JOIN `software`
            ON `softwareStatus`.`sstSoftwareID` = `software`.`swID`
            %s
            %s
            %s";
        $fltrstr = "SELECT COUNT(`%s`)
            FROM `%s`
            LEFT OUTER JOIN `software`
            ON `softwareStatus`.`sstSoftwareID` = `software`.`swID`
            %s";
        $ttlstr = "SELECT COUNT(`%s`)
            FROM `%s`
            LEFT OUTER JOIN `software`
            ON `softwareStatus`.`sstSoftwareID` = `software`.`swID`";
        $data = FOGManagerController::complex(
            $request,
            'softwareStatus',
            'sstID',
            $columns,
            $sqlstr,
            $fltrstr,
            $ttlstr,
            null,
            $where,
            'checked'
        );
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode($data, JSON_UNESCAPED_UNICODE)
        );
    }
    /**
     * Serves the host's installed-software grid.
     *
     * No join: unlike getSoftwareStatus() above, hostSoftware carries
     * nothing that needs a lookup table, so this is built directly against
     * FOGManagerController::complex() the same way, just simpler.
     *
     * @return void
     */
    public function getInstalledSoftware()
    {
        header('Content-type: application/json');
        parse_str(
            file_get_contents('php://input'),
            $request
        );
        $hostID = (int)$this->obj->get('id');
        $columns = [
            ['db' => 'hsID', 'dt' => 'id'],
            ['db' => 'hsOS', 'dt' => 'os'],
            ['db' => 'hsName', 'dt' => 'name'],
            ['db' => 'hsVersion', 'dt' => 'version'],
            ['db' => 'hsPublisher', 'dt' => 'publisher'],
            ['db' => 'hsSource', 'dt' => 'source'],
            ['db' => 'hsArch', 'dt' => 'arch'],
            ['db' => 'hsInstallDate', 'dt' => 'installed'],
            ['db' => 'hsFirstSeen', 'dt' => 'firstSeen'],
            ['db' => 'hsLastSeen', 'dt' => 'lastSeen']
        ];
        $sqlstr = "SELECT `%s`
            FROM `%s`
            %s
            %s
            %s";
        $fltrstr = "SELECT COUNT(`%s`)
            FROM `%s`
            %s";
        $ttlstr = "SELECT COUNT(`%s`)
            FROM `%s`";
        $data = FOGManagerController::complex(
            $request,
            'hostSoftware',
            'hsID',
            $columns,
            $sqlstr,
            $fltrstr,
            $ttlstr,
            null,
            // hostSoftware rows are CLOSED (hsRemovedAt set), not deleted,
            // once the agent stops reporting a package -- so this IS NULL
            // clause is what makes the tab "what is installed now" rather
            // than "everything ever seen".
            sprintf(
                '`hostSoftware`.`hsHostID` = %d '
                . 'AND `hostSoftware`.`hsRemovedAt` IS NULL',
                $hostID
            ),
            'name'
        );
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode($data, JSON_UNESCAPED_UNICODE)
        );
    }
    /**
     * Serves the host's Performance Test grid.
     *
     * Newest first. The rates and the ratio are formatted here, by the same
     * functions the tests pin, so the grid script only escapes and shows.
     *
     * @return void
     */
    public function getPerfTests()
    {
        header('Content-type: application/json');
        parse_str(
            file_get_contents('php://input'),
            $request
        );
        $hostID = (int)$this->obj->get('id');
        $columns = [
            ['db' => 'hptID', 'dt' => 'id'],
            ['db' => 'hptDateTime', 'dt' => 'date'],
            ['db' => 'hptDisk', 'dt' => 'disk'],
            ['db' => 'hptDiskMBps', 'dt' => 'diskMBps'],
            ['db' => 'hptNetMBps', 'dt' => 'netMBps'],
            ['db' => 'hptCpuMBps', 'dt' => 'cpuMBps'],
            ['db' => 'hptRatio', 'dt' => 'ratio'],
            ['db' => 'hptFormat', 'dt' => 'format'],
            ['db' => 'hptBottleneck', 'dt' => 'bottleneck'],
            ['db' => 'hptKernel', 'dt' => 'kernel'],
            ['db' => 'hptInit', 'dt' => 'init']
        ];
        $sqlstr = "SELECT `%s`
            FROM `%s`
            %s
            %s
            %s";
        $fltrstr = "SELECT COUNT(`%s`)
            FROM `%s`
            %s";
        $ttlstr = "SELECT COUNT(`%s`)
            FROM `%s`";
        $data = FOGManagerController::complex(
            $request,
            'hostPerfTests',
            'hptID',
            $columns,
            $sqlstr,
            $fltrstr,
            $ttlstr,
            null,
            sprintf('`hostPerfTests`.`hptHostID` = %d', $hostID),
            'date'
        );
        foreach ($data['data'] as &$row) {
            $row['diskMBps'] = HostPerfTest::formatRate($row['diskMBps']);
            $row['netMBps'] = HostPerfTest::formatRate($row['netMBps']);
            $row['cpuMBps'] = HostPerfTest::formatRate($row['cpuMBps']);
            $row['ratio'] = HostPerfTest::formatRatio($row['ratio']);
        }
        unset($row);
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode($data, JSON_UNESCAPED_UNICODE)
        );
    }
    /**
     * Serves the host's disk health grid.
     *
     * Newest first, and only this host's rows: the host id comes from the
     * loaded host, never from the request. The result is turned into words
     * and a number the drive did not report is left empty, by the same
     * functions the tests pin. The grid script escapes every column.
     *
     * @return void
     */
    public function getDiskHealth()
    {
        header('Content-type: application/json');
        parse_str(
            file_get_contents('php://input'),
            $request
        );
        $hostID = (int)$this->obj->get('id');
        $columns = [
            ['db' => 'hdhID', 'dt' => 'id'],
            ['db' => 'hdhDate', 'dt' => 'date'],
            ['db' => 'hdhDisk', 'dt' => 'disk'],
            ['db' => 'hdhModel', 'dt' => 'model'],
            ['db' => 'hdhSerial', 'dt' => 'serial'],
            ['db' => 'hdhResult', 'dt' => 'result'],
            ['db' => 'hdhTempC', 'dt' => 'tempc'],
            ['db' => 'hdhWearPct', 'dt' => 'wearpct'],
            ['db' => 'hdhMediaErrors', 'dt' => 'mediaerrors'],
            ['db' => 'hdhReallocated', 'dt' => 'reallocated'],
            ['db' => 'hdhPending', 'dt' => 'pending'],
            ['db' => 'hdhPowerOnHours', 'dt' => 'poweronhours'],
            ['db' => 'hdhSelfTest', 'dt' => 'selftest'],
            ['db' => 'hdhSource', 'dt' => 'source']
        ];
        $sqlstr = "SELECT `%s`
            FROM `%s`
            %s
            %s
            %s";
        $fltrstr = "SELECT COUNT(`%s`)
            FROM `%s`
            %s";
        $ttlstr = "SELECT COUNT(`%s`)
            FROM `%s`";
        $data = FOGManagerController::complex(
            $request,
            'hostDiskHealth',
            'hdhID',
            $columns,
            $sqlstr,
            $fltrstr,
            $ttlstr,
            null,
            sprintf('`hostDiskHealth`.`hdhHostID` = %d', $hostID),
            'date'
        );
        foreach ($data['data'] as &$row) {
            $row['result'] = HostDiskHealth::resultLabel($row['result']);
            $row['selftest'] = HostDiskHealth::selftestLabel($row['selftest']);
            $row['source'] = HostDiskHealth::sourceLabel($row['source']);
            foreach ([
                'tempc', 'wearpct', 'mediaerrors', 'reallocated', 'pending',
                'poweronhours'
            ] as $key) {
                $row[$key] = HostDiskHealth::formatNumber($row[$key]);
            }
        }
        unset($row);
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode($data, JSON_UNESCAPED_UNICODE)
        );
    }
    /**
     * Serves the host's firmware grid.
     *
     * Only this host's rows: the host id comes from the loaded host, never
     * from the request. The updatable flag is turned into words, and the
     * GUIDs, stored one per line, are joined with a comma. The grid script
     * escapes every column.
     *
     * @return void
     */
    public function getFirmware()
    {
        header('Content-type: application/json');
        parse_str(
            file_get_contents('php://input'),
            $request
        );
        $hostID = (int)$this->obj->get('id');
        $columns = [
            ['db' => 'hfID', 'dt' => 'id'],
            ['db' => 'hfName', 'dt' => 'name'],
            ['db' => 'hfVendor', 'dt' => 'vendor'],
            ['db' => 'hfVersion', 'dt' => 'version'],
            ['db' => 'hfPlugin', 'dt' => 'plugin'],
            ['db' => 'hfUpdatable', 'dt' => 'updatable'],
            ['db' => 'hfGuids', 'dt' => 'guids'],
            ['db' => 'hfDate', 'dt' => 'date']
        ];
        $sqlstr = "SELECT `%s`
            FROM `%s`
            %s
            %s
            %s";
        $fltrstr = "SELECT COUNT(`%s`)
            FROM `%s`
            %s";
        $ttlstr = "SELECT COUNT(`%s`)
            FROM `%s`";
        $data = FOGManagerController::complex(
            $request,
            'hostFirmware',
            'hfID',
            $columns,
            $sqlstr,
            $fltrstr,
            $ttlstr,
            null,
            sprintf('`hostFirmware`.`hfHostID` = %d', $hostID),
            'name'
        );
        foreach ($data['data'] as &$row) {
            $row['updatable'] = HostFirmware::updatableLabel($row['updatable']);
            $row['guids'] = str_replace(
                "\n",
                ', ',
                (string)$row['guids']
            );
        }
        unset($row);
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode($data, JSON_UNESCAPED_UNICODE)
        );
    }
    /**
     * Serves the host's network discovery grid.
     *
     * Only this host's rows: the host id comes from the loaded host, never
     * from the request. The speed and the VLANs are turned into text here,
     * and a row with no neighbor says so in the Switch column. The switch
     * sent the text, so the grid script escapes every column.
     *
     * @return void
     */
    public function getNetworkDiscovery()
    {
        header('Content-type: application/json');
        parse_str(
            file_get_contents('php://input'),
            $request
        );
        $hostID = (int)$this->obj->get('id');
        // The dt names are the model's common names, so a row can go to
        // HostNetworkNeighbor::hasNeighbor() as it is. protocol,
        // pvid, vlans and autoneg are not grid columns: they decide the Switch
        // and VLAN text.
        $columns = [
            ['db' => 'hnnID', 'dt' => 'id'],
            ['db' => 'hnnInterface', 'dt' => 'interface'],
            ['db' => 'hnnMAC', 'dt' => 'mac'],
            ['db' => 'hnnSpeed', 'dt' => 'speed'],
            ['db' => 'hnnDuplex', 'dt' => 'duplex'],
            [
                'db' => 'hnnSysName',
                'dt' => 'sysName',
                'order' => HostNetworkNeighborManager::switchSortSql(
                    HostNetworkNeighborManager::notHeardSql('`hostNetworkNeighbor`'),
                    'hnn'
                )
            ],
            ['db' => 'hnnChassisID', 'dt' => 'chassisID'],
            ['db' => 'hnnPortID', 'dt' => 'portID'],
            ['db' => 'hnnPortDescr', 'dt' => 'portDescr'],
            [
                'db' => 'hnnPVID',
                'dt' => 'vlan',
                'order' => HostNetworkNeighborManager::vlanSortSql('hnn')
            ],
            ['db' => 'hnnMgmtIP', 'dt' => 'mgmtIP'],
            ['db' => 'hnnDate', 'dt' => 'date'],
            ['db' => 'hnnProtocol', 'dt' => 'protocol'],
            ['db' => 'hnnPVID', 'dt' => 'pvid'],
            ['db' => 'hnnVLANs', 'dt' => 'vlans'],
            ['db' => 'hnnAutoneg', 'dt' => 'autoneg']
        ];
        $sqlstr = "SELECT `%s`
            FROM `%s`
            %s
            %s
            %s";
        $fltrstr = "SELECT COUNT(`%s`)
            FROM `%s`
            %s";
        $ttlstr = "SELECT COUNT(`%s`)
            FROM `%s`";
        $data = FOGManagerController::complex(
            $request,
            'hostNetworkNeighbor',
            'hnnID',
            $columns,
            $sqlstr,
            $fltrstr,
            $ttlstr,
            null,
            sprintf('`hostNetworkNeighbor`.`hnnHostID` = %d', $hostID),
            'interface'
        );
        foreach ($data['data'] as &$row) {
            // The Switch column: "No LLDP heard", the name, the chassis
            // ID, or "Unknown switch".
            $row['sysName'] = HostNetworkNeighbor::switchLabel($row);
            $row['speed'] = HostNetworkNeighbor::speedLabel($row['speed']);
            $row['vlan'] = HostNetworkNeighbor::vlanLabel(
                $row['pvid'],
                $row['vlans']
            );
        }
        unset($row);
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode($data, JSON_UNESCAPED_UNICODE)
        );
    }
    /**
     * Serves the host's connection history grid (#2477).
     *
     * Only this host's rows: the host id comes from the loaded host, never
     * from the request. Switch is HostNetworkNeighbor::switchLabel() of the
     * row. The switch sent the text, so the grid script escapes every column.
     *
     * @return void
     */
    public function getNetworkConnectionHistory()
    {
        header('Content-type: application/json');
        parse_str(
            file_get_contents('php://input'),
            $request
        );
        $hostID = (int)$this->obj->get('id');
        // speed sorts by Mbps. sysName, chassisID, heard, pvid and vlans are
        // not grid columns: they decide the Switch and VLAN text.
        $columns = [
            ['db' => 'hncID', 'dt' => 'id'],
            ['db' => 'hncInterface', 'dt' => 'interface'],
            ['db' => 'hncMAC', 'dt' => 'mac'],
            [
                'db' => 'hncSysName',
                'dt' => 'switch',
                'order' => HostNetworkNeighborManager::switchSortSql(
                    '`hncHeard` = 0',
                    'hnc'
                )
            ],
            ['db' => 'hncPortID', 'dt' => 'portID'],
            ['db' => 'hncPortDescr', 'dt' => 'portDescr'],
            [
                'db' => 'hncPVID',
                'dt' => 'vlan',
                'order' => HostNetworkNeighborManager::vlanSortSql('hnc')
            ],
            ['db' => 'hncSpeed', 'dt' => 'speed'],
            ['db' => 'hncFirstSeen', 'dt' => 'firstSeen'],
            ['db' => 'hncLastSeen', 'dt' => 'lastSeen'],
            ['db' => 'hncSysName', 'dt' => 'sysName'],
            ['db' => 'hncChassisID', 'dt' => 'chassisID'],
            ['db' => 'hncHeard', 'dt' => 'heard'],
            ['db' => 'hncPVID', 'dt' => 'pvid'],
            ['db' => 'hncVLANs', 'dt' => 'vlans']
        ];
        $sqlstr = "SELECT `%s`
            FROM `%s`
            %s
            %s
            %s";
        $fltrstr = "SELECT COUNT(`%s`)
            FROM `%s`
            %s";
        $ttlstr = "SELECT COUNT(`%s`)
            FROM `%s`";
        $data = FOGManagerController::complex(
            $request,
            'hostNetworkConnection',
            'hncID',
            $columns,
            $sqlstr,
            $fltrstr,
            $ttlstr,
            null,
            sprintf('`hostNetworkConnection`.`hncHostID` = %d', $hostID),
            'lastSeen'
        );
        foreach ($data['data'] as &$row) {
            $row['switch'] = HostNetworkNeighbor::switchLabel($row);
            $row['speed'] = HostNetworkNeighbor::speedLabel($row['speed']);
            $row['vlan'] = HostNetworkNeighbor::vlanLabel(
                $row['pvid'],
                $row['vlans']
            );
        }
        unset($row);
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode($data, JSON_UNESCAPED_UNICODE)
        );
    }
    /**
     * Get the hosts display man values
     *
     * @return void
     */
    public function getHostAloVals()
    {
        header('Content-type: application/json');
        parse_str(
            file_get_contents('php://input'),
            $pass_vars
        );
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(
            [
                'tme' => $this->obj->getAlo()
            ]
        ));
    }
    /**
     * Gets the printer selector for setting default printers.
     *
     * @return string
     */
    public function getHostDefaultPrinters()
    {
        header('Content-type: application/json');
        parse_str(
            file_get_contents('php://input'),
            $pass_vars
        );
        $printersAssigned = Route::getIds(
            'printerassociation',
            ['hostID' => $this->obj->get('id')],
            'printerID'
        );
        if (!count($printersAssigned ?: [])) {
            $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(
                [
                    'content' => _('No printers assigned to this host'),
                    'disablebtn' => true
                ]
            ));
        }
        // getNames(): names() answers with its rows under a `data`
        // envelope, and this wants the rows.
        $printerNames = Route::getNames(
            'printer',
            ['id' => $printersAssigned]
        );
        foreach ($printerNames as $printer) {
            $printers[$printer->id] = $printer->name;
        }
        unset($printerNames);
        $defaultprinter = Route::getIds(
            'printerassociation',
            [
                'hostID' => $this->obj->get('id'),
                'isDefault' => '1'
            ],
            'printerID'
        );
        $defaultprinter = array_shift($defaultprinter);
        $printerSelector = self::selectForm(
            'printer',
            $printers ?? [],
            $defaultprinter,
            true,
            '',
            true
        );
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(
            [
                'content' => $printerSelector,
                'disablebtn' => false
            ]
        ));
    }

    /**
     * Presents the site tab.
     *
     * @return void
     */
    public function hostSite()
    {
        $this->renderSiteTab('host', $this->obj);
    }
    /**
     * Updates the site.
     *
     * @return void
     */
    public function hostSitePost()
    {
        $this->siteTabPost('host', $this->obj);
    }
}
