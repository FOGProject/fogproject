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
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;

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
            $ip = $StorageNode->ip;
            /**
             * GH-529: was a literal '/fog/', so a node served from any other
             * webroot was graphed against a URL that does not exist. Each node
             * carries its own webroot (ngmWebroot) and they need not agree with
             * this server's, so use the node's. The collapse below tidies the
             * slashes whichever way the value was stored.
             */
            // Bracket an IPv6 literal: it becomes the host of a URL below.
            $url = self::urlHost($ip)
                . '/' . self::webrootPath($StorageNode->webroot ?? null) . '/';
            $url = preg_replace(
                '#/+#',
                '/',
                $url
            );
            $url = self::$httpproto.'://' . $url;
            self::$_nodeOpts[] = sprintf(
                '<option value="%s" data-name="%s"%s>%s</option>',
                \Initiator::e($StorageNode->id),
                \Initiator::e($StorageNode->name),
                ($StorageNode->isMaster ? ' data-master="1"' : ''),
                \Initiator::e($StorageNode->name)
            );
            self::$_nodeNames[] = $StorageNode->name;
            self::$_nodeURLs[] = sprintf(
                '%sstatus/bandwidth.php?dev=%s',
                $url,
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
            $pendingMACs = Route::getCount(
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
            $pendingAgents = Route::getCount(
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
        $pluginsNeedingUpdate = (new PluginManager())
            ->getPluginsNeedingUpdate();
        $pluginUpdateCount = count($pluginsNeedingUpdate);
        if ($pluginUpdateCount > 0) {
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
        self::_userTrackingRetentionNotice();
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

        // Agent Versions.
        //
        // Rendered only where there is a fleet to describe. Every other card
        // on this page reports on something a FOG server always has -- disks,
        // a storage group, its own uptime -- but agents are opt-in and brand
        // new, so on the great majority of installs this card would be a
        // permanent empty box teaching admins to ignore that corner of the
        // dashboard. One host having enrolled is the moment it starts being
        // worth the space.
        $agents = (int)self::$DB->query(
            'SELECT COUNT(*) AS `total` FROM `hosts` '
            . 'WHERE `hostAgentFingerprint` <> \'\''
        )->fetch()->get('total');
        if ($agents > 0) {
            echo '<div class="col-md-4">';
            echo '<div class="card card-primary card-outline">';
            echo '<div class="card-header">';
            echo '<h4 class="card-title">';
            echo _('Agent Versions');
            echo '</h4>';
            echo '</div>';
            echo '<div class="card-body">';
            // Not wrapped in a link: each version row links to the host list
            // filtered to that version (fog.dashboard.js), and an anchor
            // cannot contain another anchor.
            echo '<div id="graph-agentversions"></div>';
            echo '</div>';
            echo '</div>';
            echo '</div>';
        }
        unset(
            $agents,
            $fields,
            $SystemUptime,
            $tftp
        );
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
        foreach (ImagingStats::runsPerDayByKind($start, $end) as $kind => $series) {
            $points = [];
            foreach ($series as $point) {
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
        $sent = filter_input(
            INPUT_POST,
            'url',
            FILTER_DEFAULT,
            FILTER_REQUIRE_ARRAY
        );
        $names = filter_input(
            INPUT_POST,
            'names',
            FILTER_DEFAULT,
            FILTER_REQUIRE_ARRAY
        );
        $urls = [];
        foreach ((array)$sent as &$url) {
            $urls[] = $url;
            unset($url);
        }
        $urls = array_values(
            array_filter($urls)
        );
        $datas = self::$FOGURLRequests->process(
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
        $sent = filter_input(
            INPUT_POST,
            'url',
            FILTER_DEFAULT,
            FILTER_REQUIRE_ARRAY
        );
        $names = filter_input(
            INPUT_POST,
            'names',
            FILTER_DEFAULT,
            FILTER_REQUIRE_ARRAY
        );
        $testurls = [];
        foreach ((array)$sent as &$url) {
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
        $wanted = array_values(array_filter((array)$names));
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
     * The enrolled agent fleet, grouped by the version each host is running
     * and by whether it is converging on the version it was told to run.
     *
     * This is the card an admin watches DURING a staged rollout (design 0015
     * section 12), which is what decides its shape. The host list can already
     * answer "which hosts are on 0.4.2" one filter at a time; what it cannot
     * do is answer "is this rollout moving, and is anything stuck" at a
     * glance, on a page that refreshes itself. So both halves are here: the
     * version census says how far it has got, and the state census says
     * whether the remainder is still working on it or has given up.
     *
     * Enrolled means it has a fingerprint. A host with a certificate but no
     * version yet has enrolled and not polled, which is a real and temporary
     * state worth showing rather than hiding -- it is counted under an empty
     * version and rendered as unknown.
     *
     * One GROUP BY rather than a host-object walk: this runs on every
     * dashboard poll, and instantiating every Host on an install with
     * thousands of them to read two columns is the shape that makes admins
     * turn the dashboard off.
     *
     * @return void
     */
    public function agentversions()
    {
        header('Content-type: application/json');
        $rows = (array)self::$DB->query(
            'SELECT `hostAgentVersion` AS `version`, '
            . '`hostAgentUpdateState` AS `state`, COUNT(*) AS `total` '
            . 'FROM `hosts` '
            . 'WHERE `hostAgentFingerprint` <> \'\' '
            . 'GROUP BY `hostAgentVersion`, `hostAgentUpdateState`'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $versions = [];
        $states = [];
        $total = 0;
        foreach ($rows as $row) {
            $count = (int)($row['total'] ?? 0);
            $version = (string)($row['version'] ?? '');
            $state = (string)($row['state'] ?? '');
            $total += $count;
            if (!isset($versions[$version])) {
                $versions[$version] = 0;
            }
            $versions[$version] += $count;
            // An empty state is "nothing has been asked of this host", which
            // is the shipped default and must not be counted as a problem.
            // It is reported under its own key so the card can say "not
            // managed" rather than leaving the numbers not adding up.
            $key = '' === $state ? 'unmanaged' : $state;
            if (!isset($states[$key])) {
                $states[$key] = 0;
            }
            $states[$key] += $count;
        }
        // Highest version first, so a rollout fills the card from the top and
        // the number an admin is watching does not move down the list as it
        // grows. version_compare rather than a string sort: 0.4.10 is above
        // 0.4.9, and a plain sort puts it below.
        uksort(
            $versions,
            function ($a, $b) {
                if ('' === $a || '' === $b) {
                    // Unknown last, whichever side it falls on.
                    return '' === $a ? 1 : -1;
                }
                return version_compare($b, $a);
            }
        );
        $out = [];
        foreach ($versions as $version => $count) {
            $out[] = ['version' => $version, 'count' => $count];
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'total' => $total,
                    'desired' => self::_agentTarget(),
                    'versions' => $out,
                    'states' => $states
                ]
            )
        );
    }
    /**
     * The version the dashboard marks as the fleet's target (schema 438).
     *
     * Pinned: the pinned version. Latest: the newest release, which ring 0
     * gets first. Off: none. FOG_AGENT_MIN_VERSION raises each, and in Off
     * mode it is the target itself, because hosts below it are raised to it.
     *
     * @return string
     */
    private static function _agentTarget()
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
                    $versions[$id] = $ver;
                }
            }
        }
        unset($ids, $urls, $datas);
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode($versions));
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
                '%s <a href="?node=about&sub=settings"><b>%s</b></a> %s',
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
}
