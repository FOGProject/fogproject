<?php
/**
 * Presents the home/dashboard page.
 *
 * PHP version 7.4+
 *
 * @category DashboardPage
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Audit\ImagingStats;
use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Db\DatabaseManager;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Managers\PluginManager;
use FOG\Net\CertExpiry;
use FOG\Net\NetworkServices;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Util\VersionLabel;

/**
 * Presents the home/dashboard page.
 *
 * @category DashboardPage
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class DashboardPage extends FOGPage
{
    /**
     * The tftp variable.
     *
     * @var string
     */
    private static $_tftp = '';
    /**
     * The node urls
     *
     * @var array
     */
    private static $_nodeURLs = [];
    /**
     * The node names
     *
     * @var array
     */
    private static $_nodeNames = [];
    /**
     * The node options
     *
     * @var mixed
     */
    private static $_nodeOpts;
    /**
     * The node colors
     *
     * @var mixed
     */
    private static $_nodeColors;
    /**
     * The group options
     *
     * @var string
     */
    private static $_groupOpts;
    /**
     * The node to display page for.
     *
     * @var string
     */
    public $node = 'home';
    /**
     * Initialize the dashboard page
     *
     * @param string $name the name to initialize with.
     *
     * @return void
     */
    public function __construct($name = '')
    {
        $this->name = _('Dashboard');
        parent::__construct($this->name);
        global $sub;
        global $id;
        $objName = 'StorageNode';
        switch ($sub) {
            case 'clientcount':
                $this->obj = new StorageGroup($id);
                break;
            case 'diskusage':
                $this->obj = new StorageNode($id);
                break;
            default:
                $this->obj = new StorageNode();
        }
        if (self::$ajax) {
            return;
        }
        $Nodes = Route::getList('storagenode');
        foreach ($Nodes as &$StorageNode) {
            if (!($StorageNode->isEnabled && $StorageNode->isGraphEnabled)) {
                continue;
            }
            self::$_nodeOpts[] = sprintf(
                '<option value="%s" data-name="%s"%s>%s</option>',
                \Initiator::e($StorageNode->id),
                \Initiator::e($StorageNode->name),
                ($StorageNode->isMaster ? ' data-master="1"' : ''),
                \Initiator::e($StorageNode->name)
            );
            self::$_nodeNames[] = $StorageNode->name;
            self::$_nodeURLs[] = self::_bandwidthUrl(
                $StorageNode->ip,
                $StorageNode->webroot ?? null,
                $StorageNode->interface
            );
            self::$_nodeColors[] = $StorageNode->graphcolor;
            unset($StorageNode);
        }
        $Groups = Route::getList('storagegroup');
        foreach ($Groups as &$StorageGroup) {
            self::$_groupOpts .= sprintf(
                '<option value="%s">%s</option>',
                \Initiator::e($StorageGroup->id),
                \Initiator::e($StorageGroup->name)
            );
            unset($StorageGroup);
        }
        self::$_nodeOpts = implode((array)self::$_nodeOpts);
        self::$_tftp = self::getSetting('FOG_TFTP_HOST');
    }
    /**
     * The URL where a node reports its bandwidth.
     *
     * @param mixed $ip        the node's address
     * @param mixed $webroot   the node's webroot
     * @param mixed $interface the node's network interface
     *
     * @return string
     */
    private static function _bandwidthUrl($ip, $webroot, $interface)
    {
        /**
         * GH-529: was a literal '/fog/', so a node served from any other
         * webroot was graphed against a URL that does not exist. Each node
         * carries its own webroot (ngmWebroot) and they need not agree with
         * this server's, so use the node's. The collapse below tidies the
         * slashes whichever way the value was stored.
         */
        // Bracket an IPv6 literal: it is the host of the URL.
        $url = preg_replace(
            '#/+#',
            '/',
            self::urlHost($ip) . '/' . self::webrootPath($webroot) . '/'
        );

        return sprintf(
            '%s://%sstatus/bandwidth.php?dev=%s',
            self::$httpproto,
            $url,
            $interface
        );
    }
    /**
     * The posted URLs that are the bandwidth URL of a node the user may see,
     * each with its posted name.
     *
     * This server sends the requests, so the browser must not choose where
     * they go (GHSA-84gg-3hfm-x6c5).
     *
     * @return array [string[] $urls, array $names], with the same indexes
     */
    private static function _postedNodeUrls()
    {
        // With no storage node on the graph the browser posts neither list.
        $sent = (array)filter_input(
            INPUT_POST,
            'url',
            FILTER_DEFAULT,
            FILTER_REQUIRE_ARRAY
        );
        $sentNames = (array)filter_input(
            INPUT_POST,
            'names',
            FILTER_DEFAULT,
            FILTER_REQUIRE_ARRAY
        );
        if (count($sent) < 1) {
            return [[], []];
        }
        $known = [];
        foreach (StorageNode::visibleRows(['ip', 'webroot', 'interface']) as $node) {
            $known[] = self::_bandwidthUrl($node['ip'], $node['webroot'], $node['interface']);
        }
        $urls = [];
        $names = [];
        foreach ($sent as $i => $url) {
            if (in_array($url, $known, true)) {
                $urls[] = $url;
                $names[] = $sentNames[$i] ?? '';
            }
        }

        return [$urls, $names];
    }
    /**
     * The index to display.
     *
     * @return void
     */
    public function index(...$args)
    {
        $pendingHosts = Route::getCount(
            'host',
            ['pending' => 1]
        );
        if (DatabaseManager::getColumns('hostMAC', 'hmMAC')) {
            $pendingMACs = Route::getVisibleCount(
                'macaddressassociation',
                ['pending' => 1]
            );
        }
        $pendingInfo = '%s <a href="?node=%s&sub=%s"><b>%s</b></a> %s';
        $hostPend = sprintf(
            $pendingInfo,
            _('Click'),
            'host',
            'pending',
            _('here'),
            _('to review.')
        );
        $macPend = sprintf(
            $pendingInfo,
            _('Click'),
            'host',
            'pendingMacs',
            _('here'),
            _('to review.')
        );
        $setMesg = '';
        if ($pendingHosts > 0) {
            $title = $pendingHosts
                . ' '
                . (
                    $pendingHosts != 1 ?
                    _('Pending hosts') :
                    _('Pending host')
                );
            self::displayAlert($title, $hostPend, 'warning', true, true);
        }
        if ($pendingMACs > 0) {
            $title = $pendingMACs . ' ' . _('Pending macs');
            self::displayAlert($title, $macPend, 'warning', true, true);
        }
        // fog-agent installs waiting for an admin (Pending Agents). The
        // table arrives with schema step 416; before it, there is nothing
        // to count.
        if (DatabaseManager::getColumns('agentEnrollment', 'aeState')) {
            $pendingAgents = Route::getVisibleCount(
                'agentenrollment',
                ['state' => 'pending']
            );
            if ($pendingAgents > 0) {
                $title = $pendingAgents
                    . ' '
                    . (
                        $pendingAgents != 1 ?
                        _('Pending agents') :
                        _('Pending agent')
                    );
                $agentPend = sprintf(
                    $pendingInfo,
                    _('Click'),
                    'host',
                    'pendingAgents',
                    _('here'),
                    _('to review.')
                );
                self::displayAlert($title, $agentPend, 'warning', true, true);
            }
        }
        self::_pluginUpdateNotice();
        self::_userTrackingRetentionNotice();
        self::_certExpiryNotice();
        self::_twoMastersNotice();
        $SystemUptime = self::$FOGCore->systemUptime();
        $fields = [
            _('Web Server') => filter_input(
                INPUT_SERVER,
                'SERVER_ADDR'
            ),
            _('Load Average') => $SystemUptime['load'],
            _('System Uptime') => $SystemUptime['uptime']
        ];
        $fields = (array)$fields;
        self::$HookManager
            ->processEvent(
                'DASHBOARD_SYSTEM_FIELDS',
                ['fields' => &$fields]
            );

        // gy-3 because every card on this page is a column of this one row,
        // and a BS5 row is --bs-gutter-y: 0 by default -- so the stacked
        // full-width cards sat flush against the three across the top. A
        // standalone .card carries no bottom margin of its own in BS5; the
        // only rule that sets one is scoped to .card-group. gy- rather than
        // g- keeps the horizontal gutter at its default 1.5rem.
        echo '<div class="row gy-3">';
        echo '<!-- FOG Overview Boxes -->';
        // Server info basic.
        echo '<div class="col-md-4">';
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('System Overview');
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<div class="dl-horizontal">';
        foreach ($fields as $field => &$input) {
            echo '<dt>' . $field . '</dt>'
                . '<dd>' . $input . '</dd>';
            unset($input);
        }
        echo '</div>';
        echo '</div>';
        echo '</div>';
        echo '</div>';

        // Group Activity
        echo '<div class="col-md-4">';
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Storage Group Activity');
        echo '</h4>';
        echo '<div class="graph-selectors float-end" id="graph-activity-selector">';
        printf(
            '<select class="activity-count" name="groupsel">%s</select>',
            self::$_groupOpts
        );
        echo '</div>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<div id="graph-activity"></div>';
        echo '<div id="ActivityActive"></div>';
        echo '<div id="ActivityQueued"></div>';
        echo '<div id="ActivitySlots"></div>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
        unset(
            $fields,
            $SystemUptime,
            $tftp
        );
        // Storage Usage
        echo '<div class="col-md-4">';
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Storage Node Disk Usage');
        echo '</h4>';
        echo '<div class="graph-selectors float-end" id="diskusage-selector">';
        printf(
            '<select name="nodesel" class="nodeid">%s</select>',
            self::$_nodeOpts
        );
        echo '</div>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<a href="?node=hwinfo" id="hwinfolink">';
        echo '<div id="graph-diskusage"></div>';
        echo '</a>';
        echo '</div>';
        echo '</div>';
        echo '</div>';

        // The Agent Versions card moved to Hosts -> Overview (#2375), where
        // its counts follow the user's site scope.
        unset(
            $fields,
            $SystemUptime,
            $tftp
        );
        // Running and queued tasks, above the imaging history. Absent, not
        // empty, for a user who may not read the task list.
        echo self::activeTasksCard();
        // 30 day row.
        $onemonth = 30;
        $twomonth = 60;
        $tremonth = 90;
        $sixmonth = 183;
        $oneyears = 365;
        echo '<div class="col-12">';
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Imaging Over the last');
        echo '</h4>';
        echo '<div class="row">';
        // col-auto, not col-md-3: a quarter of the header is too narrow for
        // five links, and "6 Months" wrapped onto a second line.
        echo '<div class="col-auto">';
        echo '<a href="#" id="graph-day-filters-30" '
            . 'class="type-days graph-days active" rel="'
            . $onemonth
            . '">';
        echo _('30 Days');
        echo '</a>';
        echo '&nbsp;&nbsp;';
        echo '<a href="#" id="graph-day-filters-60" class='
            . '"type-days graph-days" rel="'
            . $twomonth
            . '">';
        echo _('60 Days');
        echo '</a>';
        echo '&nbsp;&nbsp;';
        echo '<a href="#" id="graph-day-filters-90" class='
            . '"type-days graph-days" rel="'
            . $tremonth
            . '">';
        echo _('90 Days');
        echo '</a>';
        echo '&nbsp;&nbsp;';
        echo '<a href="#" id="graph-day-filters-183" class='
            . '"type-days graph-days" rel="'
            . $sixmonth
            . '">';
        echo _('6 Months');
        echo '</a>';
        echo '&nbsp;&nbsp;';
        echo '<a href="#" id="graph-day-filters-365" class='
            . '"type-days graph-days" rel="'
            . $oneyears
            . '">';
        echo _('1 Year');
        echo '</a>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<div id="graph-30day"></div>';
        echo '<div class="fog-variable" id="Graph30dayData"></div>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
        // Bandwidth display
        $relhour = 3600;
        $rel30 = 1800;
        $rel10 = 600;
        $rel5 = 300;
        $rel2 = 120;
        echo '<div class="col-12">';
        echo self::makeInput(
            '',
            '',
            '',
            'hidden',
            'bandwidthUrls',
            implode(',', self::$_nodeURLs)
        );
        echo self::makeInput(
            '',
            '',
            '',
            'hidden',
            'nodeNames',
            implode(',', self::$_nodeNames)
        );
        echo self::makeInput(
            '',
            '',
            '',
            'hidden',
            'nodeColors',
            implode(',', (array)self::$_nodeColors)
        );
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Bandwidth');
        echo '</h4>';
        echo '<div class="card-tools float-end">';
        echo _('Real Time');
        echo '<div class="btn-group" id="realtime" data-toggle="btn-toggle">';
        echo self::makeButton(
            'btn-on',
            _('On'),
            'btn btn-secondary btn-sm active',
            ' data-toggle="on"'
        );
        echo self::makeButton(
            'btn-off',
            _('Off'),
            'btn btn-secondary btn-sm',
            ' data-toggle="off"'
        );
        echo '</div>';
        echo '</div>';
        echo '<div class="row">';
        echo '<div id="graph-bandwidth-filters-type">';
        echo '<div class="col-md-2">';
        echo '<div id="graph-bandwidth-title">';
        echo _('Bandwidth');
        echo ' - ';
        echo '<span>';
        echo _('Transmit');
        echo '</span>';
        echo '</div>';
        echo '</div>';
        echo '<div id="graph-bandwidth-filters-time"></div>';
        echo '<div class="offset-md-4 col-md-6">';
        echo '<div class="category" id="graph-bandwidth-time-title">';
        echo _('Time');
        echo ' - ';
        echo '<span>';
        echo _('2 Minutes');
        echo '</span>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
        echo '<div class="row">';
        echo '<div class="col-md-2">';
        echo '<a href="#" id="graph-bandwidth-filters-transmit" '
            . 'class="type-filters graph-filters active">';
        echo _('Transmit');
        echo '</a>';
        echo '&nbsp;&nbsp;';
        echo '<a href="#" id="graph-bandwidth-filters-receive" class='
            . '"type-filters graph-filters">';
        echo _('Receive');
        echo '</a>';
        echo '</div>';
        echo '<div class="offset-md-4 col-md-6">';
        echo '<a href="#" id="graph-bandwidth-time-filters-2min" '
            . 'class="time-filters graph-filters active" rel="' . $rel2 . '">';
        echo _('2 Minutes');
        echo '</a>';
        echo '&nbsp;&nbsp;';
        echo '<a href="#" id="graph-bandwidth-time-filters-5min" '
            . 'class="time-filters graph-filters" rel="' . $rel5 . '">';
        echo _('5 Minutes');
        echo '</a>';
        echo '&nbsp;&nbsp;';
        echo '<a href="#" id="graph-bandwidth-time-filters-10min" '
            . 'class="time-filters graph-filters" rel="' . $rel10 . '">';
        echo _('10 Minutes');
        echo '</a>';
        echo '&nbsp;&nbsp;';
        echo '<a href="#" id="graph-bandwidth-time-filters-30min" '
            . 'class="time-filters graph-filters" rel="' . $rel30 . '">';
        echo _('30 Minutes');
        echo '</a>';
        echo '&nbsp;&nbsp;';
        echo '<a href="#" id="graph-bandwidth-time-filters-1hr" '
            . 'class="time-filters graph-filters" rel="' . $relhour . '">';
        echo _('1 Hour');
        echo '</a>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<div id="graph-bandwidth"></div>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
    }
    /**
     * The "Active tasks" card markup, or '' for a user who may not list
     * tasks.
     *
     * The rows come from the Tasks page's own active list
     * (?node=task&sub=getActiveTasks), so the permission is the one that
     * route resolves to, not a second opinion about it. The browser draws
     * the rows (fog.dashboard.js, setupActiveTasks); this only carries the
     * translated text it needs.
     *
     * @return string
     */
    public static function activeTasksCard()
    {
        $perm = Authorization::resolvePagePermission(
            'task',
            'getActiveTasks',
            true
        );
        if (!Authorization::can($perm)) {
            return '';
        }
        return '<div class="col-12">'
            . '<div class="card card-primary card-outline" '
            . 'id="dashboard-active-tasks-card">'
            . '<div class="card-header">'
            . '<h4 class="card-title">' . \Initiator::e(_('Active tasks')) . '</h4>'
            . '</div>'
            . '<div class="card-body">'
            . '<div id="dashboard-active-tasks" '
            . 'data-empty="' . \Initiator::e(_('No active tasks')) . '" '
            . 'data-host="' . \Initiator::e(_('Host')) . '" '
            . 'data-type="' . \Initiator::e(_('Task Type')) . '" '
            . 'data-state="' . \Initiator::e(_('Status')) . '" '
            . 'data-progress="' . \Initiator::e(_('Progress')) . '" '
            . 'data-all="' . \Initiator::e(_('View all tasks')) . '" '
            . 'data-more="' . \Initiator::e(_('more not shown')) . '"></div>'
            . '</div>'
            . '</div>'
            . '</div>';
    }
    /**
     * Gets the client count active/used/queued
     *
     * @return void
     */
    public function clientcount()
    {
        header('Content-type: application/json');
        $ActivityActive = $ActivityQueued = $ActivityTotalClients = 0;
        $ActivityTotalClients = $this->obj->getTotalAvailableSlots();
        $ActivityQueued = $this->obj->getQueuedSlots();
        $ActivityActive = $this->obj->getUsedSlots();
        if (!$ActivityActive && !$ActivityTotalClients && !$ActivityQueued) {
            $error = _('No activity information available for this group');
        }
        $data = [
            '_labels' => [
                _('Free'),
                _('Queued'),
                _('Active')
            ],
            'ActivityActive' => &$ActivityActive,
            'ActivityQueued' => &$ActivityQueued,
            'ActivitySlots' => &$ActivityTotalClients
        ];
        if (isset($error) && $error) {
            $data['error'] = $error;
            $data['title'] = _('No Data Available');
        }
        unset(
            $ActivityActive,
            $ActivityQueued,
            $ActivityTotalClients
        );
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode($data));
    }
    /**
     * Gets the disk usage of the selected node.
     *
     * @return void
     */
    public function diskusage()
    {
        header('Content-type: application/json');
        $url = sprintf(
            '%s://%s/fog/status/freespace.php?path=%s',
            self::$httpproto,
            // Bracket an IPv6 literal: URL host part.
            self::urlHost($this->obj->get('ip')),
            base64_encode($this->obj->get('path'))
        );
        if (!$this->obj->get('online')) {
            $this->jsonSend(HTTPResponseCodes::HTTP_BAD_REQUEST, json_encode(
                [
                    '_labels' => [
                        _('Free'),
                        _('used')
                    ],
                    'free' => 0,
                    'used' => 0,
                    'error' => _('Node is unavailable'),
                    'title' => _('Node Offline')
                ]
            ));
        }
        $data = self::$FOGURLRequests
            ->process($url);
        $data = json_decode(
            array_shift($data)
        );
        if (!is_object($data)) {
            // Node was reachable but returned non-JSON; mirror the offline
            // fallback above instead of reading ->free/->used off a non-object.
            $data = (object)[
                'free' => 0,
                'used' => 0,
                'error' => _('Node is unavailable'),
                'title' => _('Node Offline')
            ];
        }
        $datatmp = [
            '_labels' => [
                _('Free'),
                _('Used')
            ],
            'free' => $data->free,
            'used' => $data->used
        ];
        if (isset($data->error) && $data->error) {
            $datatmp['error'] = $data->error;
            $datatmp['title'] = $data->title;
        }
        unset($url);
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode($datatmp));
    }
    /**
     * Gets the imaging history graph, one series per job kind.
     *
     * Sends [{key, label, data: [['Y-m-d', count], ...]}, ...], one entry per
     * kind in ImagingStats::KINDS order (#2371). It sent one bare list of
     * [date, count] pairs before; fog.dashboard.js is its only reader.
     *
     * @return void
     */
    public function get30day()
    {
        header('Content-type: application/json');
        $days = (int)filter_input(INPUT_POST, 'days', FILTER_VALIDATE_INT);
        if ($days < 1) {
            $days = 30;
        }
        // The viewer's days: midnight to midnight in the display zone, not
        // the storage zone. Storage is UTC once the boundary is crossed, so
        // a UTC window started the graph at 20:00 the evening before in
        // America/New_York (#1935). ImagingStats binds these in the storage
        // zone itself. The widest view this page offers is a year, inside
        // the class' cap.
        $start = self::toDisplay('now')
            ->setTime(00, 00, 00)
            ->modify("-$days days");
        $end = self::toDisplay('now')
            ->setTime(23, 59, 59);
        // ADR 0030 decision 3. The three rules for counting an imaging run
        // out of taskLog -- fold a task's transition rows to one, exclude
        // the canceled state, attribute to the earliest -- used to be
        // written out here, which made this method their definition as well
        // as their only caller. They are ImagingStats' now, tested there,
        // and the zero-filled series comes back already continuous.
        //
        // One series per job kind (#2371), stacked by the chart. The label
        // is translated here so the legend reads in the viewer's language.
        $labels = [
            'deploy' => _('Deploy'),
            'capture' => _('Capture'),
            'multicast' => _('Multicast'),
            'other' => _('Other')
        ];
        $data = [];
        // The day's total across the kinds: the single "Computers Imaged"
        // line the chart had before #2371, drawn over the bars (#2382).
        $totals = [];
        // The runs the person may see, as in the Imaging Report (#3414).
        $byKind = ImagingStats::runsPerDayByKind(
            $start,
            $end,
            null,
            null,
            Route::visibleWhere('tasklog')
        );
        foreach ($byKind as $kind => $series) {
            $points = [];
            foreach ($series as $point) {
                $totals[$point['date']] = ($totals[$point['date']] ?? 0)
                    + (int)$point['count'];
                // A pair per point is this page's shape and stays here,
                // while the counting does not.
                //
                // The day goes out as its 'Y-m-d' string, not as epoch
                // milliseconds. An instant is drawn in the BROWSER's zone,
                // so midnight of any other zone lands on the day before or
                // after wherever the two differ (#1935). The chart's time
                // axis reads a bare date as local midnight, which is the
                // calendar day itself.
                $points[] = [$point['date'], $point['count']];
            }
            $data[] = [
                'key' => $kind,
                'label' => $labels[$kind] ?? $kind,
                'data' => $points
            ];
        }
        // Every kind covers the same zero-filled days; sort anyway, so the
        // line's order never depends on which kind reported a day first.
        ksort($totals);
        $totalPoints = [];
        foreach ($totals as $date => $count) {
            $totalPoints[] = [$date, $count];
        }
        // 'total' is the key fog.dashboard.js draws as the line.
        $data[] = [
            'key' => 'total',
            'label' => _('Computers Imaged'),
            'data' => $totalPoints
        ];
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode($data));
    }
    /**
     * Gets the bandwidth of the nodes
     *
     * @return void
     */
    public function bandwidth()
    {
        header('Content-type: application/json');
        list($urls, $names) = self::_postedNodeUrls();
        $datas = count($urls) < 1 ? [] : self::$FOGURLRequests->process(
            $urls,
            'GET',
            null,
            false,
            false,
            false,
            false,
            false
        );
        $dataSet = [];
        foreach ((array)$datas as $i => $data) {
            $d = json_decode($data);
            $data = [
                'dev' => $d->dev ?? '',
                'name' => $names[$i],
                'rx' => $d->rx ?? 0,
                'tx' => $d->tx ?? 0
            ];
            $dataSet[] = $data;
            unset($data, $d);
        }
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode($dataSet));
    }
    /**
     * Test if the urls are available.
     *
     * @return array
     */
    public function testUrls()
    {
        header('Content-type: application/json');
        list($sent, $names) = self::_postedNodeUrls();
        $testurls = [];
        foreach ($sent as &$url) {
            $testurls[] = parse_url($url, PHP_URL_HOST);
            unset($url);
        }
        // Same class of bug as forums 18210: this probes the node's ftp, so a
        // moved ftp port made the node drop off the dashboard entirely.
        // Each node is probed on its own ftp port (forum 18303). The port is
        // resolved here from the stored node, found by the posted name (node
        // names are unique and $names lines up with $sent); a port sent by
        // the client is never used. A name that matches no node falls back to
        // the global FOG_FTP_PORT, then 21.
        $ftpPorts = [];
        $wanted = array_values(array_filter($names));
        if (count($wanted) > 0) {
            foreach (Route::getList('storagenode', ['name' => $wanted]) as $row) {
                $ftpPorts[$row->name] = $row->ftpport ?? 0;
            }
        }
        $tests = [];
        foreach ($testurls as $index => $testurl) {
            $port = StorageNode::resolveFtpPort(
                $ftpPorts[$names[$index] ?? ''] ?? 0
            );
            $probe = self::$FOGURLRequests->isAvailable([$testurl], 1, $port);
            $tests[$index] = array_shift($probe);
        }
        unset($testurls);
        foreach ($tests as $index => &$test) {
            if (!$test) {
                unset(
                    $sent[$index],
                    $names[$index]
                );
            }
            unset($test);
        }
        $names = array_values(
            array_filter($names)
        );

        $sent = array_values(
            array_filter($sent)
        );

        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(
            [
                'names' => $names,
                'urls' => $sent
            ]
        ));
    }
    /**
     * Returns the running FOG version of each graph-enabled storage node,
     * keyed by node id. Nodes that cannot be reached are simply omitted so
     * the dashboard leaves their version blank.
     *
     * @return void
     */
    public function nodeversions()
    {
        header('Content-type: application/json');
        $Nodes = Route::getList('storagenode');
        $ids = [];
        $urls = [];
        foreach ($Nodes as &$StorageNode) {
            if (!($StorageNode->isEnabled && $StorageNode->isGraphEnabled)) {
                continue;
            }
            $url = preg_replace(
                '#/+#',
                '/',
                // Bracket an IPv6 literal: URL host part.
                self::urlHost($StorageNode->ip)
                . '/' . self::webrootPath($StorageNode->webroot ?? null)
                . '/service/getversion.php'
            );
            $ids[] = $StorageNode->id;
            $urls[] = self::$httpproto . '://' . $url;
            unset($StorageNode);
        }
        $versions = [];
        if (count($urls)) {
            $datas = (array)self::$FOGURLRequests->process(
                $urls,
                'GET',
                null,
                false,
                false,
                false,
                false,
                3
            );
            foreach ($ids as $i => $id) {
                $ver = isset($datas[$i]) ? trim((string)$datas[$i]) : '';
                // Only accept a plausible version string; otherwise leave it
                // blank (unreachable node returns empty/garbage).
                if ($ver !== '' && preg_match('#^[0-9][0-9A-Za-z._-]*$#', $ver)) {
                    // A node on this same build gets the label. Another build
                    // keeps its number, because the label would hide that the
                    // node does not match.
                    $versions[$id] = $ver === FOG_VERSION
                        ? VersionLabel::label(FOG_VERSION, FOG_CHANNEL)
                        : $ver;
                }
            }
        }
        unset($ids, $urls, $datas);
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode($versions));
    }
    /**
     * Says that installed plugins need a database update, to a user whom the
     * update's post accepts.
     *
     * @return void
     */
    private static function _pluginUpdateNotice()
    {
        if (!Authorization::can(
            Authorization::resolvePagePermission('plugin', 'upgrade', true)
        )) {
            return;
        }
        $pluginsNeedingUpdate = (new PluginManager())
            ->getPluginsNeedingUpdate();
        $pluginUpdateCount = count($pluginsNeedingUpdate);
        if ($pluginUpdateCount < 1) {
            return;
        }
        $title = $pluginUpdateCount
            . ' '
            . (
                $pluginUpdateCount != 1 ?
                _('plugins need a database update') :
                _('plugin needs a database update')
            );
        $pluginPend = sprintf(
            '%s <a href="?node=%s"><b>%s</b></a> %s',
            _('Click'),
            'plugin',
            _('here'),
            _('to apply the update.')
        );
        self::displayAlert($title, $pluginPend, 'warning', true, true);
    }
    /**
     * Tells an upgrading admin that host login records are kept forever.
     *
     * ADR 0023 Decision 7. A new install gets a bounded window from the
     * installer; an upgrade deliberately does NOT, because silently deleting
     * records the administrator never chose to hold OR to delete is wrong --
     * some of them are legally required to retain it, and a privacy control
     * that destroys evidence someone must keep is not a privacy win. What the
     * decision asks for instead is that the choice be visible and
     * unavoidable, which is this.
     *
     * Three conditions, and each one removes a way of being noise:
     *
     * - Only to a holder of `audit.manage`. That is the permission the
     *   retention settings are gated on (ADR 0021 Decision 9), so anyone else
     *   cannot act on the notice and cannot even see the field it points at.
     * - Only while the window is 0. Choosing a window silences it, including
     *   choosing 0 deliberately later -- but a fresh 0 on an upgrade is the
     *   state nobody chose.
     * - Only when the table actually holds rows. A server that has never
     *   recorded a login has no privacy question to answer yet.
     *
     * Dismissible and recurring, the same as the pending-host notice above:
     * it is meant to keep asking until somebody decides.
     *
     * @return void
     */
    private static function _userTrackingRetentionNotice()
    {
        if (!Authorization::can('audit.manage')) {
            return;
        }
        if ((int) self::getSetting('FOG_USERTRACKING_RETENTION_DAYS') > 0) {
            return;
        }
        if (Route::getCount('usertracking') < 1) {
            return;
        }
        self::displayAlert(
            _('Host login records are kept forever'),
            sprintf(
                // The link opens FOG Settings filtered to the retention
                // setting this notice is about.
                '%s <a href="?node=about&sub=settings&search=FOG_USERTRACKING_RETENTION_DAYS"><b>%s</b></a> %s',
                _('This server records which person signed in to which '
                    . 'machine, and when, and no retention window is set. '
                    . 'Click'),
                _('here'),
                _('to choose one under Logging Settings, or to confirm that '
                    . 'keeping them is what you want.')
            ),
            'warning',
            true,
            true
        );
    }
    /**
     * Warns an admin that the served HTTPS certificate is near its end or
     * past it (#2590).
     *
     * The end time is cached for CertExpiry::CACHE_TTL, so the page does not
     * open a TLS connection to this server on every load. No banner when no
     * HTTPS listener answers or the certificate cannot be read. It shows to
     * whoever can see the Dashboard.
     *
     * @return void
     */
    private static function _certExpiryNotice()
    {
        try {
            // The session is the second tier when the cache file cannot be
            // written. Without a session, only the file serves.
            $none = null;
            $session = &$none;
            if (PHP_SESSION_ACTIVE === session_status()) {
                $session = &$_SESSION;
            }
            $validTo = CertExpiry::cached(
                function () {
                    return CertExpiry::servedExpiry(new NetworkServices());
                },
                FOG_CACHE_DIR . DS . 'cert-expiry.cache.json',
                time(),
                $session
            );
            $banner = CertExpiry::banner(
                CertExpiry::daysLeft($validTo, time())
            );
        } catch (\Throwable $ex) {
            // The check cannot tell: no banner.
            return;
        }
        if (null === $banner) {
            return;
        }
        self::displayAlert(
            'danger' === $banner['level']
                ? _('The HTTPS certificate has expired')
                : sprintf(
                    ngettext(
                        'The HTTPS certificate expires in %d day',
                        'The HTTPS certificate expires in %d days',
                        $banner['days']
                    ),
                    $banner['days']
                ),
            \Initiator::e(
                _('Run the FOG installer, or run /opt/fog/pki/renewal-helper --zone web')
            ),
            $banner['level'],
            true,
            true
        );
    }
    /**
     * Warns that a storage group has two or more enabled master nodes (#4634).
     *
     * The rule is the one of StorageGroupManagement::_twoMastersWarning(). A
     * user sees only the groups whose page they may open.
     *
     * @return void
     */
    private static function _twoMastersNotice()
    {
        if (!Authorization::can(
            Authorization::resolvePagePermission('storagegroup', 'edit', false)
        )) {
            return;
        }
        try {
            $query = self::$DB->link()->prepare(
                'SELECT `ngID`, `ngName` FROM `nfsGroups` '
                . 'INNER JOIN `nfsGroupMembers` ON `ngmGroupID` = `ngID` '
                . "WHERE `ngmIsMasterNode` = '1' AND `ngmIsEnabled` = '1' "
                . 'GROUP BY `ngID`, `ngName` HAVING COUNT(*) > 1 '
                . 'ORDER BY `ngName`, `ngID`'
            );
            $query->execute();
            $groups = $query->fetchAll(\PDO::FETCH_KEY_PAIR);
        } catch (\Throwable $e) {
            self::logFault(
                'Storage groups with two master nodes not read: '
                . $e->getMessage()
            );
            return;
        }
        $groups = array_filter(
            $groups,
            function ($id) {
                return Authorization::objectInScope('storagegroup', $id);
            },
            ARRAY_FILTER_USE_KEY
        );
        $count = count($groups);
        if ($count < 1) {
            return;
        }
        if (1 === $count) {
            $title = sprintf(
                _('Storage group %s has more than one master node'),
                \Initiator::e(reset($groups))
            );
            $text = _('New captures do not replace older copies in this storage group, so a computer can get an old image. With Require Verified, FOG refuses to deploy a new capture. The storage group needs one master node. Its page says what to check first.');
            $sub = 'edit&id=' . key($groups);
            $link = _('Open the storage group');
        } else {
            $title = sprintf(
                ngettext(
                    '%d storage group has more than one master node',
                    '%d storage groups have more than one master node',
                    $count
                ),
                $count
            );
            $names = implode(', ', array_slice($groups, 0, 5));
            $others = $count - 5;
            $text = (
                $others > 0 ?
                sprintf(
                    ngettext(
                        'Storage groups: %1$s and %2$d more.',
                        'Storage groups: %1$s and %2$d more.',
                        $others
                    ),
                    $names,
                    $others
                ) :
                sprintf(_('Storage groups: %s.'), $names)
            )
                . ' '
                . _('New captures do not replace older copies in these storage groups, so a computer can get an old image. With Require Verified, FOG refuses to deploy a new capture. Each storage group needs one master node. The page of each one says what to check first.');
            $sub = 'list';
            $link = _('Open Storage Groups');
        }
        self::displayAlert(
            $title,
            sprintf(
                '%s <a href="?node=storagegroup&sub=%s"><b>%s</b></a>',
                \Initiator::e($text),
                $sub,
                $link
            ),
            'warning',
            true,
            true
        );
    }
}
