<?php
/**
 * Displays tasks to the user.
 *
 * PHP version 7.4+
 *
 * @category TaskManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGManagerController;
use FOG\Base\FOGPage;
use FOG\Base\StorageEpoch;
use FOG\Items\BootPin;
use FOG\Items\Host;
use FOG\Items\HostImagingRate;
use FOG\Items\HostNetworkNeighbor;
use FOG\Items\MulticastSession;
use FOG\Items\Site;
use FOG\Items\Task;
use FOG\Items\TaskLog;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Managers\FileDeleteQueueManager;
use FOG\Managers\HostManager;
use FOG\Managers\HostNetworkNeighborManager;
use FOG\Managers\ImageManager;
use FOG\Managers\MulticastSessionManager;
use FOG\Managers\ScheduledTaskManager;
use FOG\Managers\SnapinTaskManager;
use FOG\Managers\StorageNodeManager;
use FOG\Managers\TaskManager;
use FOG\Managers\TaskStateManager;
use FOG\Managers\TaskTypeManager;
use FOG\Managers\UserManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\TaskHandling\WaitingRoom;
use FOG\Util\ImagingEngine;
use FOG\Util\WimEdition;

/**
 * Displays tasks to the user.
 *
 * @category TaskManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class TaskManagement extends FOGPage
{
    /**
     * The node this page works with.
     *
     * @var string
     */
    public $node = 'task';
    /**
     * The shipped task types Force start applies to. _forceableTypes() adds
     * the custom ones.
     *
     * Plain deploy, deploy without snapins, and capture: the types whose
     * check-in waits for a free slot on a storage node. TaskType's own
     * isDeploy() list is wider (it holds multicast and the debug types), so
     * the ids are named here.
     *
     * @var int[]
     */
    const FORCEABLE_TYPES = [
        TaskType::DEPLOY,
        TaskType::DEPLOY_NO_SNAPINS,
        TaskType::CAPTURE
    ];
    /**
     * This grid does not select.
     *
     * Tasks are canceled per-pane, never deleted, so there is nothing for a
     * selection to act on.
     *
     * @var bool
     */
    public $selectable = false;
    /**
     * Whether the Recent tab opens with State = Failed and every task type.
     *
     * @var bool
     */
    private $_recentFailed = false;
    /**
     * Initializes the task page items.
     *
     * @param string $name The name to initialize with.
     *
     * @return void
     */
    public function __construct($name = '')
    {
        $this->name = _('Task Management');
        parent::__construct($this->name);
    }
    /**
     * The default landing: the tabbed task view.
     *
     * @param mixed ...$args Unused, signature match with FOGPage.
     *
     * @return void
     */
    public function index(...$args)
    {
        $this->_tabbed('active');
    }
    /**
     * Legacy deep link: pre-select the active tasks tab.
     *
     * @return void
     */
    public function active()
    {
        $this->_tabbed('active');
    }
    /**
     * Legacy deep link: pre-select the multicast tab.
     *
     * @return void
     */
    public function activemulticast()
    {
        $this->_tabbed('multicast');
    }

    public function waitingroom()
    {
        $this->title = _('Waiting Room');
        if (!WaitingRoom::enabled()) {
            echo '<p>' . \Initiator::e(_('Enable the Waiting Room in FOG Boot Settings.')) . '</p>';
            return;
        }
        $user = (int)self::$FOGUser->get('id');
        $canDeploy = WaitingRoom::canDeploy($user);
        $url = '../management/index.php?node=task&amp;sub=waitingroom';
        echo '<div id="waiting-room">';
        if ($canDeploy) {
            $this->_waitingRoomOpenForm($url, $user);
        }
        echo '<p><a href="' . $url . '">' . \Initiator::e(_('Refresh')) . '</a></p>';
        $rooms = WaitingRoom::rooms();
        $now = time();
        foreach ($rooms as $room) {
            $site = (int)$room['siteID'];
            if (!WaitingRoom::siteAllowed($site, $user)) {
                continue;
            }
            $roomID = (int)$room['id'];
            $name = $site ? (new Site($site))->get('name') : _('All hosts');
            echo '<section class="card card-body mb-3 waiting-room-queue" data-room="' . $roomID . '"'
                . ' data-selection-hint="' . \Initiator::e(_('Select at least one host for Unicast or two for Multicast.')) . '">';
            echo '<h3>' . \Initiator::e($name) . '</h3>';
            echo '<p>' . \Initiator::e(sprintf(_('Open until %s UTC'), gmdate('Y-m-d H:i:s', (int)$room['endsAt'])))
                . ' · ' . \Initiator::e((int)$room['signIn'] ? _('Sign-in required') : _('Sign-in off')) . '</p>';
            if ($canDeploy) {
                echo self::makeFormTag('waiting-room-action mb-3', 'waiting-close-' . $roomID, $url);
                echo '<input type="hidden" name="closeRoom" value="' . $roomID . '">';
                echo '<button class="btn btn-outline-secondary" type="submit">' . \Initiator::e(_('Close room')) . '</button></form>';
            }
            echo '<div class="table-responsive"><table class="table"><thead><tr>';
            foreach ([_('Select'), _('Host'), _('Model'), _('Serial number'), _('MAC'),
                _('Waiting since (UTC)'), _('Last contact (UTC)'), _('Status')] as $label) {
                echo '<th>' . \Initiator::e($label) . '</th>';
            }
            echo '</tr></thead><tbody>';
            foreach (WaitingRoom::sessions($roomID) as $session) {
                $host = (int)$session['hostID'];
                if (!Authorization::can('host.view', $user) || !Authorization::objectInScope('host', $host, $user)) {
                    continue;
                }
                $status = (int)$session['staleAt'] > $now ? _('Waiting') : _('No contact');
                if ((int)$session['conflicted']) {
                    $status .= ' · ' . _('Competing host claim refused');
                }
                echo '<tr><td>';
                if ($canDeploy && WaitingRoom::selectable($session, $now)) {
                    echo '<input type="checkbox" name="host" value="' . $host
                        . '" aria-label="' . \Initiator::e($session['hostName']) . '">';
                }
                echo '</td><td class="waiting-host-name">' . \Initiator::e($session['hostName']) . '</td>';
                foreach ([$session['model'] ?: _('Unknown'), $session['serialNumber'] ?: _('Unknown'),
                    $session['bootMac'], gmdate('H:i:s', (int)$session['joinedAt']),
                    gmdate('H:i:s', (int)$session['lastSeen']), $status] as $value) {
                    echo '<td>' . \Initiator::e($value) . '</td>';
                }
                echo '</tr>';
            }
            echo '</tbody></table></div>';
            if ($canDeploy) {
                echo '<div><button type="button" class="btn btn-primary waiting-room-deploy" value="'
                    . TaskType::DEPLOY . '">' . \Initiator::e(_('Unicast')) . '</button>';
                if (Authorization::canTaskType(TaskType::MULTICAST, $user)) {
                    echo ' <button type="button" class="btn btn-secondary waiting-room-deploy" value="'
                        . TaskType::MULTICAST . '">' . \Initiator::e(_('Multicast')) . '</button>';
                }
                echo '</div>';
            }
            echo '</section>';
        }
        echo '<div id="waiting-room-deploy-options" aria-live="polite" data-confirm="'
            . \Initiator::e(_('Confirm deployment')) . '"></div></div>';
    }

    private function _waitingRoomOpenForm(string $url, int $user): void
    {
        $sites = [];
        if (SiteScope::sitesInUse()) {
            foreach (Route::getList('site') as $site) {
                if (WaitingRoom::siteAllowed((int)$site->id, $user)) {
                    $sites[(int)$site->id] = $site->name;
                }
            }
            if (!$sites) {
                return;
            }
        }
        echo self::makeFormTag('waiting-room-action mb-3', 'waiting-room-open', $url);
        if ($sites) {
            echo '<label for="waiting-room-site">' . \Initiator::e(_('Site')) . '</label>';
            echo '<select class="form-select" name="site" id="waiting-room-site" required>';
            foreach ($sites as $id => $label) {
                echo '<option value="' . $id . '">' . \Initiator::e($label) . '</option>';
            }
            echo '</select>';
        }
        echo '<label for="waiting-room-duration">' . \Initiator::e(_('Open for (minutes)')) . '</label>';
        echo '<input class="form-control" type="number" min="1" max="' . WaitingRoom::MAX_MINUTES
            . '" id="waiting-room-duration" name="duration" value="' . WaitingRoom::DEFAULT_MINUTES . '" required>';
        if (Authorization::isUnrestricted($user)) {
            echo '<input type="hidden" name="signIn" value="0">';
            echo '<label><input type="checkbox" name="signIn" value="1" checked> '
                . \Initiator::e(_('Require a sign-in at the computer')) . '</label>';
            echo '<p class="form-text">' . \Initiator::e(_(
                'When sign-in is off, a computer that copies a registered host’s MAC and hardware identity can join and receive a deployment if selected.'
            )) . '</p>';
        } else {
            echo '<input type="hidden" name="signIn" value="1">';
        }
        echo '<button type="submit" class="btn btn-primary">' . \Initiator::e(_('Open Waiting Room')) . '</button></form>';
    }

    public function waitingroomPost()
    {
        self::checkAuthAndCSRF();
        header('Content-Type: application/json');
        $user = (int)self::$FOGUser->get('id');
        try {
            $close = (int)filter_input(INPUT_POST, 'closeRoom', FILTER_VALIDATE_INT);
            if ($close > 0) {
                WaitingRoom::close($close, $user);
                $message = _('Waiting Room closed.');
            } else {
                WaitingRoom::open(
                    (int)filter_input(INPUT_POST, 'site', FILTER_VALIDATE_INT),
                    (int)filter_input(INPUT_POST, 'duration', FILTER_VALIDATE_INT),
                    '0' !== filter_input(INPUT_POST, 'signIn'),
                    $user
                );
                $message = _('Waiting Room opened.');
            }
            $this->jsonSend(200, json_encode(['msg' => $message, 'title' => _('Waiting Room')]));
        } catch (\Throwable $error) {
            $serverFault = false;
            $message = self::taskFailureText($error, $serverFault);
            $code = self::failureCode($error, $serverFault);
            $this->jsonSend($code, json_encode(['error' => $message, 'title' => _('Waiting Room')]));
        }
    }
    /**
     * Legacy deep link: pre-select the snapins tab.
     *
     * @return void
     */
    public function activesnapins()
    {
        $this->_tabbed('snapins');
    }
    /**
     * Legacy deep link: pre-select the scheduled tab.
     *
     * @return void
     */
    public function activescheduled()
    {
        $this->_tabbed('scheduled');
    }
    /**
     * Legacy deep link: pre-select the path deletions tab.
     *
     * @return void
     */
    public function activescheduleddels()
    {
        $this->_tabbed('deletions');
    }
    /**
     * Deep link: pre-select the recent tasks tab.
     *
     * state=failed opens it on the failed tasks of every type, for the
     * "Needs attention" card of the Dashboard (#4370). Any other state is
     * ignored.
     *
     * @return void
     */
    public function recent()
    {
        $this->_recentFailed = 'failed' === filter_input(INPUT_GET, 'state');
        $this->_tabbed('recent');
    }
    /**
     * Deep link: pre-select the task log tab.
     *
     * @return void
     */
    public function logs()
    {
        $this->_tabbed('logs');
    }
    /**
     * Every task type Force start applies to: FORCEABLE_TYPES, and the custom
     * unicast deploy and capture types, whose tasks wait for a slot too
     * (#3759).
     *
     * @return int[]
     */
    private static function _forceableTypes()
    {
        return array_merge(
            self::FORCEABLE_TYPES,
            TaskType::customIDs(TaskType::DEPLOY),
            TaskType::customIDs(TaskType::CAPTURE)
        );
    }
    /**
     * The states a task waits in before it starts: queued or checked in.
     *
     * The Force Start marker and forcestartPost() both read this, so the
     * button and the refusal cannot disagree.
     *
     * @return int[]
     */
    private static function _forceableStates()
    {
        return array_map('intval', TaskState::getQueuedStates());
    }
    /**
     * May the user act on a multicast session? The Boot PIN, Start Now and
     * shutdown posts check the task right and the Multi-Cast task type.
     *
     * @return bool
     */
    private static function _mayTaskMulticast()
    {
        return Authorization::can('task.task')
            && Authorization::canTaskType(TaskType::MULTICAST);
    }
    /**
     * May the user act on a task of at least one of these types? For a
     * control whose post checks the type of the tasks the user selects.
     *
     * @param array $types The task type ids.
     *
     * @return bool
     */
    private static function _mayTaskAny(array $types)
    {
        return Authorization::can('task.task')
            && count(array_filter($types, [Authorization::class, 'canTaskType'])) > 0;
    }
    /**
     * Renders the single tabbed task page.
     *
     * @param string $initialTab The tab pane id to pre-select client side.
     *
     * @return void
     */
    private function _tabbed($initialTab)
    {
        $this->title = _('Task Management');
        $badge = function ($key) {
            return ' <span class="badge task-count-badge" data-count="'
                . $key
                . '"></span>';
        };
        $tabData = [
            [
                'name' => _('Active Tasks') . $badge('active'),
                'id' => 'active',
                'generator' => function () {
                    $this->_activePane();
                }
            ],
            [
                'name' => _('Active Multicast Tasks') . $badge('multicast'),
                'id' => 'multicast',
                'generator' => function () {
                    $this->_multicastPane();
                }
            ],
            [
                'name' => _('Active Snapin Tasks') . $badge('snapins'),
                'id' => 'snapins',
                'generator' => function () {
                    $this->_snapinsPane();
                }
            ],
            [
                'name' => _('Scheduled Tasks') . $badge('scheduled'),
                'id' => 'scheduled',
                'generator' => function () {
                    $this->_scheduledPane();
                }
            ],
            [
                'name' => _('Queued Path Deletions') . $badge('deletions'),
                'id' => 'deletions',
                'generator' => function () {
                    $this->_deletionsPane();
                }
            ],
            [
                'name' => _('Recent'),
                'id' => 'recent',
                'generator' => function () {
                    $this->_recentPane();
                }
            ],
            [
                'name' => _('Logs'),
                'id' => 'logs',
                'generator' => function () {
                    $this->_logsPane();
                }
            ]
        ];
        self::$HookManager->processEvent(
            'TASK_TABS',
            ['tabData' => &$tabData]
        );
        echo self::tabFields($tabData, false);
        // Create is this modal's commit action, so it is the primary and sits
        // right; the dismiss sits left. Matches the multicast session modal on
        // imagemanagement, which is the reference for this pane shape.
        $modalApprovalBtns = self::makeButton(
            'tasking-send',
            _('Create'),
            'btn btn-primary float-end'
        );
        $modalApprovalBtns .= self::makeButton(
            'tasking-close',
            _('Cancel'),
            'btn btn-outline-secondary float-start',
            'data-bs-dismiss="modal"'
        );
        echo self::makeModal(
            'task-modal',
            '<h4 class="card-title">'
            . _('Create new tasking')
            . '<span class="task-name"></span></h4>',
            '<div id="task-form-holder"></div>',
            $modalApprovalBtns,
            '',
            'success'
        );
        if (self::_mayTaskMulticast()) {
            echo $this->_bootPinModal();
        }
        if (ImageManagement::mayCreateSession()) {
            echo ImageManagement::sessionCreateDialog();
        }
        if (Authorization::can('task.task')) {
            // What the Force start selected button needs from the server:
            // which types and states it applies to, and its translated
            // text, so the JS carries no English and no ids.
            echo '<input type="hidden" id="force-start-config"'
                . ' data-types="' . implode(
                    ',',
                    array_filter(
                        self::_forceableTypes(),
                        [Authorization::class, 'canTaskType']
                    )
                ) . '"'
                . ' data-states="' . implode(
                    ',',
                    self::_forceableStates()
                ) . '"'
                . ' data-confirm="' . \Initiator::e(
                    _('Start this task now, even if its storage node has no free slot?')
                ) . '"'
                . ' data-forced="' . \Initiator::e(_('Forced')) . '"/>';
        }
        echo '<input type="hidden" id="task-initial-tab" value="'
            . $initialTab
            . '" data-unregistered-heading="'
            . \Initiator::e(_('Unregistered hosts'))
            . '" data-no-report-link="'
            . \Initiator::e(_('What can cause this?'))
            . '"/>';
    }
    /**
     * The cancel/pause/resume footer buttons for one pane.
     *
     * Ids are suffixed so all panes can coexist in one page; the JS
     * binds by class and reads the POST endpoint off the action prop.
     *
     * @param string $sub    The sub endpoint the cancel POST targets.
     * @param string $suffix The per-pane button id suffix.
     *
     * @return string
     */
    private function _paneButtons($sub, $suffix)
    {
        $props = ' method="post" action="'
            . '../management/index.php?node=task&sub='
            . $sub
            . '" ';
        $buttons = '';
        if (self::mayPost('task', $sub)) {
            $buttons .= self::makeButton(
                'cancel-selected-' . $suffix,
                _('Cancel Selected'),
                'btn btn-danger cancel-selected float-start',
                $props
            );
        }
        // Create session, on the multicast pane only. Emitted before the
        // toggle: in this block container the first float-end lands rightmost.
        $create = 'activemulticast' === $sub
            && ImageManagement::mayCreateSession();
        if ($create) {
            $buttons .= self::makeButton(
                'task-session-create',
                _('Create session'),
                'btn btn-primary float-end',
                'type="button"'
            );
        }
        // One self-relabeling toggle, not a pause/resume pair -- pausing the
        // auto-refresh destroys nothing so it never belonged on the left with
        // Cancel Selected, and only ever one of the two was pressable. It
        // takes primary unless Create session holds it.
        $buttons .= self::makeReloadToggle(
            'reload-toggle-' . $suffix,
            $create ? 'btn btn-secondary float-end' : 'btn btn-primary float-end'
        );
        // Force start (restored from 1.5) for the selected tasks that wait
        // for a slot. A supporting button, so secondary. The JS keeps it off
        // until a selected task can be forced. forcestartPost() checks the
        // type of each task, so one type it takes is enough to show it.
        if ('active' === $sub && self::_mayTaskAny(self::FORCEABLE_TYPES)) {
            $buttons .= self::makeButton(
                'force-start-selected-' . $suffix,
                _('Force start selected'),
                'btn btn-secondary force-start-selected float-end',
                ' type="button" disabled="disabled"'
            );
        }
        // Shutdown after deploy for the selected unicast tasks (#2286). Two
        // supporting buttons, so both are secondary: the reload toggle
        // stays the one primary. In this block container the first float-end
        // button lands rightmost, so they follow the toggle. The types are the
        // ones TaskManager::setShutdown() changes.
        if ('active' === $sub
            && self::_mayTaskAny(TaskType::imagingIDs())
        ) {
            $shutdownProps = ' method="post" action="'
                . '../management/index.php?node=task&sub=taskshutdown" ';
            $buttons .= self::makeButton(
                'shutdown-no-selected-' . $suffix,
                _('Reboot After Deploy'),
                'btn btn-secondary shutdown-selected float-end',
                $shutdownProps . 'data-shutdown="0"'
            );
            $buttons .= self::makeButton(
                'shutdown-yes-selected-' . $suffix,
                _('Shutdown After Deploy'),
                'btn btn-secondary shutdown-selected float-end',
                $shutdownProps . 'data-shutdown="1"'
            );
        }
        // Request PIN (#2213) for the one selected multicast session. A PIN
        // is a multicast join without a password, so the button, like its
        // modal, exists only for a user who may start one.
        if ('activemulticast' === $sub && self::_mayTaskMulticast()) {
            $buttons .= self::makeButton(
                'request-pin-' . $suffix,
                _('Request PIN'),
                'btn btn-secondary request-pin float-end',
                ' type="button" disabled="disabled"'
            );
        }
        return $buttons;
    }
    /**
     * Renders the active tasks pane.
     *
     * @return void
     */
    private function _activePane()
    {
        $this->headerData = [
            _('Host Name'),
            _('Image Name'),
            _('Storage Node'),
            _('Started By'),
            _('First Check In'),
            _('Last Check In'),
            _('Task Type'),
            _('Status'),
            _('Progress')
        ];
        $this->attributes = [
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            []
        ];
        if (Authorization::can('host.view')) {
            $this->appendHostAssetHeaders();
        }
        echo '<!-- Active Tasks -->';
        $this->render(
            12,
            'active-tasks-table',
            $this->_paneButtons('active', 'active')
        );
    }
    /**
     * Renders the active multicast tasks pane.
     *
     * @return void
     */
    private function _multicastPane()
    {
        $this->headerData = [
            _('Task Name'),
            _('Image Name'),
            _('Hosts in tasking'),
            _('Start Time'),
            _('Status'),
            _('Progress')
        ];
        $this->attributes = [
            [],
            [],
            [],
            [],
            [],
            []
        ];
        if (SiteScope::sitesInUse()) {
            $this->headerData[] = _('Site');
            $this->attributes[] = [];
        }
        echo '<!-- Active Multi-cast Tasks -->';
        $this->render(
            12,
            'active-multicast-table',
            $this->_paneButtons('activemulticast', 'multicast')
        );
    }
    /**
     * The modal that shows a requested boot PIN.
     *
     * Emitted beside task-modal in _tabbed(), outside the tab pane: a modal
     * inside a pane sits in the pane's stacking context. The PIN lands here
     * and nowhere else, and closing the modal clears it, because the server
     * cannot show it again.
     *
     * @return string
     */
    private function _bootPinModal()
    {
        return self::makeModal(
            'boot-pin-modal',
            '<h4 class="card-title">'
            . _('Boot PIN')
            . '<span class="boot-pin-session"></span></h4>',
            // Two states in one modal. The request state asks how long the
            // PIN works and issues nothing; the result state shows the PIN.
            // fog.task.list.js swaps them with d-none.
            self::bootPinRequestFields('boot-pin')
            . '<div id="boot-pin-result" class="d-none">'
            . '<p>'
            . _('Type this PIN at the iPXE menu, under Join Multicast '
                . 'Session by PIN. It opens this session only.')
            . '</p>'
            . '<input type="text" class="form-control form-control-lg '
            . 'text-center" readonly id="boot-pin-value"/>'
            . '<p class="mt-3">'
            . _('Expires')
            . ': <span id="boot-pin-expires"></span></p>'
            . '<p>'
            . _('This is the only time it is shown.')
            . '</p>'
            . '</div>',
            // A dismiss takes the outline secondary on the left and the
            // commit takes the primary on the right; the footer is flex, so
            // the classes place them, not the order. Done replaces both once
            // the PIN is shown.
            self::makeButton(
                'boot-pin-cancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'boot-pin-submit',
                _('Request PIN'),
                'btn btn-primary float-end',
                'type="button"'
            )
            . self::makeButton(
                'boot-pin-close',
                _('Done'),
                'btn btn-outline-secondary float-start d-none',
                'data-bs-dismiss="modal"'
            ),
            '',
            'success'
        );
    }
    /**
     * One multicast session on its own page (#2253).
     *
     * Reached from the "Hosts in tasking" count on Active Multicast Tasks.
     * The session id arrives as "sessionid", not "id": on node=task the
     * constructor reads id as a Task id and 404s before this sub runs.
     * fog.task.multicastSession.js (loaded by the sub's name) refreshes the
     * tiles, the session card and the host table from
     * getMulticastSessionClients; this method draws the first paint from the
     * same payload so the page is not blank while that first request runs.
     *
     * @return void
     */
    public function multicastSession()
    {
        $id = (int)filter_var(
            self::requestParam('sessionid', 0),
            FILTER_VALIDATE_INT
        );
        // A session the user may not use reads as a missing one (#3414).
        $sessions = BootPin::mayUseSession($id)
            ? (array)Route::getList('multicastsession', ['id' => $id])
            : [];
        $session = reset($sessions);
        if (!$session) {
            // The page's normal not-found handling, as an edit page for a
            // missing object does: back to the node's list.
            self::objectNotFound($this->node, $id);
            return;
        }
        $data = self::_sessionPayload($id, $session);
        $info = $data['session'];
        $counts = $data['counts'];
        $progress = $data['progress'];
        $this->title = (string)$info['name'];
        $listUrl = '../management/index.php?node=task&sub=activemulticast';
        $canTask = Authorization::can('task.task');

        // The root element: the JS does nothing when it is absent, which is
        // how its refresh stops after an AJAX navigation away.
        $i18n = self::_sessionI18n();
        // data-topology tells the JS whether to draw the five switch and
        // port columns (#2477, phase 3).
        echo '<div id="multicast-session-root" data-session-id="'
            . (int)$id . '" data-topology="'
            . ($info['topology'] ? '1' : '0') . '" data-i18n="'
            . \Initiator::e(json_encode($i18n)) . '">';
        echo '<p><a href="' . \Initiator::e($listUrl) . '"><i class="fas '
            . 'fa-arrow-left"></i> ' . \Initiator::e(_('Active Multicast Tasks'))
            . '</a></p>';
        echo '<div class="card">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo '<span id="multicast-session-name">'
            . \Initiator::e($info['name']) . '</span> ';
        echo '<span id="multicast-session-state" class="badge '
            . \Initiator::e($info['stateclass']) . '">' . \Initiator::e($info['state'])
            . '</span>';
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        // renderStatTiles() cannot name a tile, so the row is wrapped in a
        // container with a stable id and the JS finds the Nth tile's h3 by
        // order. Keep this order in step with updateTiles() in the JS:
        // Expected, Waiting, Active, Complete, Failed.
        echo '<div id="multicast-session-tiles">';
        echo self::renderStatTiles(
            [
                [
                    'value' => $info['expected'],
                    'label' => _('Expected')
                ],
                [
                    'value' => $counts['queued'] + $counts['checkedin'],
                    'label' => _('Waiting')
                ],
                [
                    'value' => $counts['running'],
                    'label' => _('Active')
                ],
                [
                    'value' => $counts['complete'],
                    'label' => _('Complete')
                ],
                [
                    'value' => $counts['failed'],
                    'label' => _('Failed'),
                    'warn' => true
                ]
            ],
            2
        );
        echo '</div>';
        // The session card: facts on the left, the stream's progress on the
        // right.
        echo '<div class="row">';
        echo '<div class="col-md-6"><dl class="row mb-0">';
        $rows = [
            [
                _('Image'),
                '<a id="multicast-session-image" href="'
                . '../management/index.php?node=image&amp;sub=edit&amp;id='
                . (int)$info['imageid'] . '">' . \Initiator::e($info['imagename'])
                . '</a>'
            ],
            [
                _('Started'),
                '<span id="multicast-session-start" title="'
                . \Initiator::e($info['starttimeNote']) . '">'
                . \Initiator::e($info['starttime']) . '</span>'
            ]
        ];
        // The time a group deploy predicted for the session (#2469). The
        // value never changes, so the refresh JSON does not carry it. NULL
        // (no prediction) shows no row.
        $predictedSecs = $session->predictedSecs ?? null;
        if (null !== $predictedSecs && '' !== $predictedSecs) {
            $rows[] = [
                _('Predicted'),
                '<span id="multicast-session-predicted">'
                . \Initiator::e(ceil((int)$predictedSecs / 60) . ' ' . _('min'))
                . '</span>'
            ];
        }
        $rows[] = [
            _('Max wait'),
            '<span id="multicast-session-maxwait">'
            . \Initiator::e(self::_maxWaitText((int)$info['maxwait'])) . '</span>'
        ];
        foreach ($rows as $row) {
            echo '<dt class="col-sm-5">' . \Initiator::e($row[0]) . '</dt>'
                . '<dd class="col-sm-7">' . $row[1] . '</dd>';
        }
        echo '</dl></div>';
        echo '<div class="col-md-6"><dl class="row mb-0">';
        $shutdownText = '<span id="multicast-session-shutdown">'
            . \Initiator::e($info['shutdown'] ? $i18n['yes'] : $i18n['no'])
            . '</span>';
        $rows = [
            [
                _('Port'),
                '<span id="multicast-session-port">'
                . (int)$info['port'] . '</span>'
            ],
            [
                _('Interface'),
                '<span id="multicast-session-interface">'
                . \Initiator::e($info['interface']) . '</span>'
            ],
            [
                _('Shutdown after deploy'),
                // A user who may change it sees a Yes/No switch (#2286). It
                // posts like the buttons above: method and action are on
                // the control. Others see the value.
                self::_mayTaskMulticast()
                    ? '<div class="form-check form-switch">'
                    . '<input type="checkbox" class="form-check-input" '
                    . 'role="switch" id="multicast-session-shutdown-switch" '
                    . 'method="post" action="../management/index.php?'
                    . 'node=task&sub=sessionshutdown"'
                    . ($info['shutdown'] ? ' checked' : '') . '/>'
                    . '<label class="form-check-label" '
                    . 'for="multicast-session-shutdown-switch">'
                    . $shutdownText . '</label></div>'
                    : $shutdownText
            ]
        ];
        foreach ($rows as $row) {
            echo '<dt class="col-sm-5">' . \Initiator::e($row[0]) . '</dt>'
                . '<dd class="col-sm-7">' . $row[1] . '</dd>';
        }
        echo '</dl></div>';
        echo '</div>';
        // Overall progress. Every client receives the one stream, so the
        // session is only as far along as its slowest running client.
        $percent = (int)$progress['percent'];
        echo '<h5 class="mt-3">' . \Initiator::e(_('Overall progress')) . '</h5>';
        echo '<div class="progress progress-md">'
            . '<div id="multicast-session-bar" class="progress-bar '
            . 'progress-bar-success progress-bar-striped" '
            . 'role="progressbar" aria-valuenow="' . $percent . '" '
            . 'aria-valuemin="0" aria-valuemax="100" style="width:'
            . $percent . '%">' . $percent . '%</div></div>';
        echo '<p class="mt-2 mb-0"><span id="multicast-session-complete">'
            . \Initiator::e(
                sprintf(
                    $i18n['complete'],
                    (int)$progress['complete'],
                    (int)$progress['of']
                )
            )
            . '</span><span id="multicast-session-speed-wrap" class="ms-3'
            . (null === $progress['bpm'] ? ' d-none' : '') . '">'
            . \Initiator::e(_('Speed')) . ': <span id="multicast-session-speed">'
            . \Initiator::e(
                null === $progress['bpm']
                ? ''
                : sprintf($i18n['perMin'], $progress['bpm'])
            )
            . '</span></span></p>';
        echo '</div>';
        // Cancel is the page's one destructive action, so it sits left and
        // is danger. It posts what the Active Multicast Tasks cancel posts:
        // the method and action are read by the JS off the button, as
        // _paneButtons() does for the grid.
        if ($canTask) {
            echo '<div class="card-footer">';
            // Drawn disabled for a session that is not active, so the first
            // paint matches what the first refresh would set.
            echo self::makeButton(
                'multicast-session-cancel',
                _('Cancel session'),
                'btn btn-danger float-start',
                'type="button" method="post" action="'
                . '../management/index.php?node=task&amp;sub=activemulticast"'
                . ($info['active'] ? '' : ' disabled')
            );
            // Start Now (#2258) is a different operation from commit or
            // destroy, so it is success, and the one right-side button. The
            // footer is a block container, so float-end places it. Enabled
            // only while the session still waits for hosts.
            if (self::_mayTaskMulticast()) {
                echo self::makeButton(
                    'multicast-session-startnow',
                    _('Start Now'),
                    'btn btn-success float-end',
                    'type="button" method="post" action="'
                    . '../management/index.php?node=task&amp;sub=startnow"'
                    . ($info['waiting'] ? '' : ' disabled')
                );
            }
            // Retry incomplete hosts (#2259) is a genuinely different
            // operation from Start Now, and neither is the card's primary
            // commit, so it is warning beside Start Now's success rather than
            // a second blue. Emitted after Start Now: the footer is a block
            // container, so the first float-end lands rightmost and this one
            // sits to its left. Enabled only while a host can be retried.
            // One host makes a Deploy task and more make a Multi-Cast session,
            // so either type is enough to show it.
            if (self::_mayTaskAny([TaskType::MULTICAST, TaskType::DEPLOY])) {
                echo self::makeButton(
                    'multicast-session-retry',
                    _('Retry incomplete hosts'),
                    'btn btn-warning float-end',
                    'type="button" method="post" action="'
                    . '../management/index.php?node=task&amp;sub=retryhosts"'
                    . ($data['retryable'] > 0 ? '' : ' disabled')
                );
            }
            echo '</div>';
        }
        echo '</div>';
        // The hosts in the session. The JS fills the rows client side.
        $this->headerData = [
            _('Host'),
            _('State'),
            _('Progress'),
            _('Speed'),
            _('Data'),
            _('Previous rate')
        ];
        $this->attributes = [[], [], [], [], [], []];
        // The host's switch and port, for a user the payload gave them to.
        if ($info['topology']) {
            foreach ([
                _('Switch'),
                _('Port'),
                _('Link speed'),
                _('VLAN'),
                _('Last network discovery')
            ] as $header) {
                $this->headerData[] = $header;
                $this->attributes[] = [];
            }
        }
        echo '<div class="card">';
        echo '<div class="card-header"><h4 class="card-title">'
            . \Initiator::e(_('Hosts')) . '</h4></div>';
        echo '<div class="card-body">';
        $this->render(
            12,
            'multicast-session-clients-table',
            '',
            'display table table-bordered table-striped',
            false
        );
        echo '</div>';
        echo '</div>';
        echo '</div>';
        // The failure report of one host: opened from a Failed state cell and
        // filled by the script from the latest payload. Dismiss only, and a
        // Copy for the report text.
        echo self::makeModal(
            'multicast-session-fail-modal',
            '<h4 class="card-title">'
            . \Initiator::e(_('Failure report'))
            . '</h4>',
            '<dl class="row mb-0">'
            . '<dt class="col-sm-3">' . \Initiator::e(_('Host')) . '</dt>'
            . '<dd class="col-sm-9" id="multicast-session-fail-host"></dd>'
            . '<dt class="col-sm-3">' . \Initiator::e(_('Time')) . '</dt>'
            . '<dd class="col-sm-9" id="multicast-session-fail-time"></dd>'
            . '<dt class="col-sm-3">' . \Initiator::e(_('Message')) . '</dt>'
            . '<dd class="col-sm-9"><pre class="mb-0" '
            . 'id="multicast-session-fail-text" '
            . 'style="white-space:pre-wrap;overflow-wrap:anywhere;"></pre>'
            . '</dd></dl>',
            self::makeButton(
                'multicast-session-fail-close',
                _('Close'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'multicast-session-fail-copy',
                _('Copy'),
                'btn btn-primary float-end',
                'type="button"'
            ),
            '',
            'default',
            'modal-lg'
        );
        // The cancel confirmation, in the page's own modal like the quick
        // task confirmation: the text is translated here, and the JS only
        // shows the modal. Emitted after the root so it is not nested in a
        // card's stacking context.
        if ($canTask) {
            echo self::makeModal(
                'multicast-session-cancel-modal',
                '<h4 class="card-title">'
                . \Initiator::e(_('Cancel session'))
                . '</h4>',
                '<p class="mb-0">' . \Initiator::e($i18n['confirm']) . '</p>',
                self::makeButton(
                    'multicast-session-cancel-close',
                    _('Close'),
                    'btn btn-outline-secondary float-start',
                    'type="button" data-bs-dismiss="modal"'
                )
                . self::makeButton(
                    'multicast-session-cancel-go',
                    _('Cancel session'),
                    'btn btn-danger float-end',
                    'type="button"'
                ),
                '',
                'danger'
            );
            // The Start Now confirmation, the same shape. Not danger: the
            // action is a start, though it cancels the hosts not joined.
            echo self::makeModal(
                'multicast-session-startnow-modal',
                '<h4 class="card-title">'
                . \Initiator::e(_('Start Now'))
                . '</h4>',
                '<p class="mb-0">' . \Initiator::e($i18n['startConfirm']) . '</p>',
                self::makeButton(
                    'multicast-session-startnow-close',
                    _('Close'),
                    'btn btn-outline-secondary float-start',
                    'type="button" data-bs-dismiss="modal"'
                )
                . self::makeButton(
                    'multicast-session-startnow-go',
                    _('Start Now'),
                    'btn btn-success float-end',
                    'type="button"'
                ),
                '',
                'success'
            );
            // The Retry incomplete hosts list (#2259). The rows are written
            // by the script on open from the latest payload, so they are
            // current. Every row starts checked: the admin unchecks a host
            // that must not be retried.
            echo self::makeModal(
                'multicast-session-retry-modal',
                '<h4 class="card-title">'
                . \Initiator::e(_('Retry incomplete hosts'))
                . '</h4>',
                '<p>' . \Initiator::e($i18n['retryHint']) . '</p>'
                . '<table class="table table-sm mb-0">'
                . '<thead><tr><th></th><th>'
                . \Initiator::e(_('Host'))
                . '</th><th>'
                . \Initiator::e(_('State'))
                . '</th></tr></thead>'
                . '<tbody id="multicast-session-retry-list"></tbody>'
                . '</table>',
                self::makeButton(
                    'multicast-session-retry-close',
                    _('Close'),
                    'btn btn-outline-secondary float-start',
                    'type="button" data-bs-dismiss="modal"'
                )
                . self::makeButton(
                    'multicast-session-retry-go',
                    _('Retry incomplete hosts'),
                    'btn btn-primary float-end',
                    'type="button"'
                ),
                '',
                'warning'
            );
        }
    }
    /**
     * The text the session page's script writes, translated here.
     *
     * Rendered into data-i18n on the page's root, so a refresh writes the
     * same words the first paint did. The script formats nothing itself.
     * %d, %s and the numbered forms are replaced by the script.
     *
     * @return array
     */
    private static function _sessionI18n(): array
    {
        return [
            'min' => _('%d min'),
            'yes' => _('Yes'),
            'no' => _('No'),
            'complete' => _('%1$d of %2$d complete'),
            'perMin' => _('%s/min'),
            // The Previous rate of a multicast deploy (#2391).
            'perMinMulticast' => _('%s/min (multicast)'),
            'dataOf' => _('%1$s of %2$s'),
            'confirm' => _(
                'Cancel this multicast session? Every host in it is canceled.'
            ),
            'startConfirm' => _(
                'Start the transfer now with the hosts that have joined? '
                . 'Every host that has not joined is canceled.'
            ),
            // Retry incomplete hosts (#2259).
            'retryHint' => _(
                'Two or more hosts get one new multicast session. '
                . 'One host gets a unicast deploy.'
            ),
            'failNone' => _('No error report was recorded for this task.'),
            'copied' => _('Copied'),
            'retryNone' => _('No host can be retried.'),
            'retryOpen' => _('Open the new session')
        ];
    }
    /**
     * Text for a session's max wait, which is stored in seconds.
     *
     * @param int $seconds The msMaxwait value.
     *
     * @return string
     */
    private static function _maxWaitText(int $seconds): string
    {
        if ($seconds < 1) {
            return '-';
        }
        return sprintf(
            self::_sessionI18n()['min'],
            (int)round($seconds / 60)
        );
    }
    /**
     * Dispatch anchor for sub=requestpin. A GET never does the work.
     *
     * FOGPageManager::render() looks the BASE method up first, so a sub that
     * exists only as requestpinPost() would fall through to the node's
     * default page and answer 200 (see FOGPage::_postOnlyRefusal()).
     *
     * @return void
     */
    public function requestpin()
    {
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
            json_encode(
                [
                    'error' => _('This endpoint only accepts POST.'),
                    'title' => _('Boot PIN Failed')
                ]
            )
        );
    }
    /**
     * Requests a boot PIN for one multicast session.
     *
     * The route-level permission is task.task (Authorization::SUB_OVERRIDES).
     * BootPin::issueForSession() adds the Multi-Cast task type, the same gate
     * the username and password join applies, and the PIN is returned in this
     * answer only.
     *
     * @return void
     */
    public function requestpinPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            // "sessionid", not "id": on node=task the constructor reads id
            // as a Task id and 404s before this sub runs.
            $id = (int)filter_input(INPUT_POST, 'sessionid', FILTER_VALIDATE_INT);
            // No value means the default lifetime. Text that is not an int
            // becomes false, which issueForSession() refuses with 400
            // rather than quietly using the default.
            $minutes = filter_input(INPUT_POST, 'minutes');
            $minutes = (null === $minutes || '' === $minutes)
                ? null
                : filter_var($minutes, FILTER_VALIDATE_INT);
            // issueForSession() answers 404 for an id this user cannot see.
            $issued = BootPin::issueForSession(
                $id,
                (int)self::$FOGUser->get('id'),
                $minutes
            );
            $code = HTTPResponseCodes::HTTP_CREATED;
            $msg = json_encode(
                [
                    'msg' => _('Boot PIN issued.'),
                    'title' => _('Boot PIN'),
                    'pin' => $issued['pin'],
                    'expires' => self::formatTime(
                        $issued['expires'],
                        'Y-m-d H:i:s'
                    )
                ]
            );
        } catch (\Exception $e) {
            $code = (int)$e->getCode();
            if ($code < 400 || $code > 599) {
                $code = HTTPResponseCodes::HTTP_BAD_REQUEST;
            }
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Boot PIN Failed')
                ]
            );
        }
        $this->jsonSend($code, $msg);
    }
    /**
     * Dispatch anchor for sub=startnow. A GET never does the work.
     *
     * Same reason as requestpin(): the base method has to exist, or a GET
     * falls through to the node's default page and answers 200.
     *
     * @return void
     */
    public function startnow()
    {
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
            json_encode(
                [
                    'error' => _('This endpoint only accepts POST.'),
                    'title' => _('Start Now Failed')
                ]
            )
        );
    }
    /**
     * Starts a waiting multicast session with the hosts that have joined.
     *
     * The route-level permission is task.task (Authorization::SUB_OVERRIDES).
     * Every host of the session must be in the user's sites, and its task type is
     * checked, as BootPin::issueForSession() does. MulticastSession::startNow()
     * cancels the hosts that have not joined. Issue #2258.
     *
     * @return void
     */
    public function startnowPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            // "sessionid", not "id": on node=task the constructor reads id
            // as a Task id and 404s before this sub runs.
            $id = (int)filter_input(INPUT_POST, 'sessionid', FILTER_VALIDATE_INT);
            // Site scope: every host of the session must be in the user's
            // sites, the same rule as for a PIN request.
            BootPin::requireSession($id);
            Authorization::assertTaskType(
                TaskType::MULTICAST,
                'multicastsession',
                $id
            );
            $canceled = (new MulticastSession($id))->startNow();
            $code = HTTPResponseCodes::HTTP_ACCEPTED;
            $msg = json_encode(
                [
                    'msg' => sprintf(
                        ngettext(
                            'Starting now. %d host that had not joined was canceled.',
                            'Starting now. %d hosts that had not joined were canceled.',
                            $canceled
                        ),
                        $canceled
                    ),
                    'title' => _('Start Now')
                ]
            );
        } catch (\Exception $e) {
            $code = (int)$e->getCode();
            if ($code < 400 || $code > 599) {
                $code = HTTPResponseCodes::HTTP_BAD_REQUEST;
            }
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Start Now Failed')
                ]
            );
        }
        $this->jsonSend($code, $msg);
    }
    /**
     * Dispatch anchor for sub=forcestart. A GET never does the work.
     *
     * Same reason as startnow(): the base method has to exist, or a GET
     * falls through to the node's default page and answers 200.
     *
     * @return void
     */
    public function forcestart()
    {
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
            json_encode(
                [
                    'error' => _('This endpoint only accepts POST.'),
                    'title' => _('Force Start Failed')
                ]
            )
        );
    }
    /**
     * Forces a waiting unicast deploy or capture to start.
     *
     * 1.5's "Force task to start", restored. It sets the task's isForced
     * flag (taskForce). At the task's next check-in TaskQueue::checkIn()
     * then skips the wait for a free slot on its storage node. The route
     * permission is task.task (Authorization::SUB_OVERRIDES). The task is
     * looked up through the router, so a task outside the user's site scope
     * is one that does not exist. The audit trail is the taskForce change
     * row that Task::save() writes under this request's gate header, the
     * same record Cancel leaves.
     *
     * @return void
     */
    public function forcestartPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        $serverFault = false;
        try {
            // "taskid", not "id": on node=task the constructor reads id as
            // a Task id and 404s before this sub runs.
            $id = (int)filter_input(INPUT_POST, 'taskid', FILTER_VALIDATE_INT);
            // Site scope: a task this user cannot see does not exist.
            $found = $id > 0 ? (array)Route::getIds('task', ['id' => [$id]]) : [];
            $Task = new Task($id);
            if (count($found) < 1 || !$Task->isValid()) {
                throw new \Exception(
                    _('No such task.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            if (!in_array((int)$Task->get('typeID'), self::_forceableTypes(), true)) {
                throw new \Exception(
                    _('Only a deploy or a capture task can be forced to start.'),
                    HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY
                );
            }
            Authorization::assertTaskType($Task->get('typeID'), 'task', $id);
            // Waiting means queued or checked in. In progress has started.
            if (!in_array(
                (int)$Task->get('stateID'),
                self::_forceableStates(),
                true
            )) {
                throw new \Exception(
                    _('This task is not waiting to start.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            if ($Task->isForced()) {
                throw new \Exception(
                    _('This task is already forced to start.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            // The 1.5 event name, so a plugin that listens still works.
            self::$HookManager->processEvent(
                'TASK_FORCE',
                ['Task' => &$Task]
            );
            if (!$Task->set('isForced', 1)->save()) {
                $serverFault = true;
                throw new \Exception(_('Failed to update Task'));
            }
            $code = HTTPResponseCodes::HTTP_ACCEPTED;
            $hook = 'TASK_FORCE_SUCCESS';
            $msg = json_encode(
                [
                    'msg' => _('Task forced to start.'),
                    'title' => _('Force Start')
                ]
            );
        } catch (\Exception $e) {
            $code = (int)$e->getCode();
            if ($code < 400 || $code > 599) {
                $code = $serverFault
                    ? HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                    : HTTPResponseCodes::HTTP_BAD_REQUEST;
            }
            $hook = 'TASK_FORCE_FAIL';
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Force Start Failed')
                ]
            );
        }
        $this->jsonHookResponse(
            [
                'hook' => &$hook,
                'code' => &$code,
                'msg' => &$msg,
                'serverFault' => &$serverFault
            ],
            $hook
        );
    }
    /**
     * Dispatch anchor for sub=sessionshutdown. A GET never does the work.
     *
     * Same reason as startnow(): the base method has to exist, or a GET
     * falls through to the node's default page and answers 200.
     *
     * @return void
     */
    public function sessionshutdown()
    {
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
            json_encode(
                [
                    'error' => _('This endpoint only accepts POST.'),
                    'title' => _('Shutdown Change Failed')
                ]
            )
        );
    }
    /**
     * Sets Shutdown after deploy for a multicast session and its tasks.
     *
     * The route-level permission is task.task (Authorization::SUB_OVERRIDES).
     * MulticastSession::changeShutdown() looks the session up through the
     * site scope and checks its task type, as startnowPost() does. #2286.
     *
     * @return void
     */
    public function sessionshutdownPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            // "sessionid", not "id": see startnowPost().
            $id = (int)filter_input(INPUT_POST, 'sessionid', FILTER_VALIDATE_INT);
            $shutdown = (int)filter_input(INPUT_POST, 'shutdown', FILTER_VALIDATE_INT);
            // Site scope and the multicast type gate are checked there.
            $changed = MulticastSession::changeShutdown($id, 1 === $shutdown);
            $code = HTTPResponseCodes::HTTP_ACCEPTED;
            $msg = json_encode(
                [
                    'msg' => sprintf(
                        ngettext(
                            'Shutdown after deploy changed for %d host.',
                            'Shutdown after deploy changed for %d hosts.',
                            $changed
                        ),
                        $changed
                    ),
                    'title' => _('Shutdown After Deploy')
                ]
            );
        } catch (\Exception $e) {
            $code = (int)$e->getCode();
            if ($code < 400 || $code > 599) {
                $code = HTTPResponseCodes::HTTP_BAD_REQUEST;
            }
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Shutdown Change Failed')
                ]
            );
        }
        $this->jsonSend($code, $msg);
    }
    /**
     * Dispatch anchor for sub=taskshutdown. A GET never does the work.
     *
     * @return void
     */
    public function taskshutdown()
    {
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
            json_encode(
                [
                    'error' => _('This endpoint only accepts POST.'),
                    'title' => _('Shutdown Change Failed')
                ]
            )
        );
    }
    /**
     * Sets Shutdown after deploy for the selected unicast tasks.
     *
     * Only live tasks of the imaging types change: Queued, Checked In and In
     * Progress (TaskState::getLiveStates()), deploy and capture, which FOS
     * completes through the reply that carries the flag. The ids go through
     * the router, so a task outside the user's site scope is left out. Each
     * distinct type goes through the task type gate. Issue #2286.
     *
     * @return void
     */
    public function taskshutdownPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $post = filter_input_array(
                INPUT_POST,
                [
                    'tasks' => [
                        'filter' => FILTER_VALIDATE_INT,
                        'flags' => FILTER_REQUIRE_ARRAY
                    ],
                    'shutdown' => FILTER_VALIDATE_INT
                ]
            );
            // One task of another site refuses the whole batch (#3414).
            Route::assertRowsVisible('task', (array)($post['tasks'] ?? []));
            $changed = (new TaskManager())->setShutdown(
                (array)($post['tasks'] ?? []),
                1 === (int)($post['shutdown'] ?? 0)
            );
            $code = HTTPResponseCodes::HTTP_ACCEPTED;
            $msg = json_encode(
                [
                    'msg' => sprintf(
                        ngettext(
                            'Shutdown after deploy changed for %d task.',
                            'Shutdown after deploy changed for %d tasks.',
                            $changed
                        ),
                        $changed
                    ),
                    'title' => _('Shutdown After Deploy')
                ]
            );
        } catch (\Exception $e) {
            $code = (int)$e->getCode();
            if ($code < 400 || $code > 599) {
                $code = HTTPResponseCodes::HTTP_BAD_REQUEST;
            }
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Shutdown Change Failed')
                ]
            );
        }
        $this->jsonSend($code, $msg);
    }
    /**
     * Dispatch anchor for sub=retryhosts. A GET never does the work.
     *
     * Same reason as startnow(): the base method has to exist, or a GET
     * falls through to the node's default page and answers 200.
     *
     * @return void
     */
    public function retryhosts()
    {
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
            json_encode(
                [
                    'error' => _('This endpoint only accepts POST.'),
                    'title' => _('Retry Failed')
                ]
            )
        );
    }
    /**
     * Retries the selected incomplete hosts of a multicast session (#2259).
     *
     * The route-level permission is task.task (Authorization::SUB_OVERRIDES).
     * The session and every selected host are looked up through the site
     * scope, and a host out of scope answers 404 for the whole request. The
     * task type permission follows what will be created: Multi-Cast for two
     * or more hosts, Deploy for one. MulticastSession::retryHosts() does the
     * work and checks no permission itself.
     *
     * @return void
     */
    public function retryhostsPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            // "sessionid", not "id": on node=task the constructor reads id
            // as a Task id and 404s before this sub runs.
            $id = (int)filter_input(INPUT_POST, 'sessionid', FILTER_VALIDATE_INT);
            // Site scope: every host of the session must be in the user's
            // sites, the same rule as for Start Now.
            BootPin::requireSession($id);
            $selected = filter_input(
                INPUT_POST,
                'hostids',
                FILTER_VALIDATE_INT,
                FILTER_REQUIRE_ARRAY
            );
            // A value that is not an int is false, and a missing field is
            // null. Both leave nothing to filter on.
            $hostIDs = array_values(
                array_unique(
                    array_filter(
                        array_map('intval', (array)$selected),
                        function ($hostID) {
                            return $hostID > 0;
                        }
                    )
                )
            );
            // Nothing selected has nothing to retry.
            if (count($hostIDs) < 1) {
                throw new \Exception(
                    _('None of the selected hosts can be retried.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            // Every selected host must be visible to this user. Route::getIds
            // applies the site scope, so a host outside it is not returned,
            // and one hidden host refuses the whole request.
            $visible = array_map(
                'intval',
                (array)Route::getIds('host', ['id' => $hostIDs])
            );
            if (count(array_diff($hostIDs, $visible)) > 0) {
                throw new \Exception(
                    _('No such host.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            $session = new MulticastSession($id);
            // Decided after the scope filter and from the hosts the retry
            // would really task, so the permission matches what is created.
            $mode = $session->retryPlan($visible)['mode'];
            Authorization::assertTaskType(
                'multicast' === $mode ? TaskType::MULTICAST : TaskType::DEPLOY,
                'multicastsession',
                $id
            );
            $result = $session->retryHosts(
                $visible,
                (string)self::$FOGUser->get('name'),
                $mode
            );
            $tasked = count($result['retried']);
            $text = 'multicast' === $result['mode']
                ? sprintf(
                    ngettext(
                        'Created a new multicast session for %d host.',
                        'Created a new multicast session for %d hosts.',
                        $tasked
                    ),
                    $tasked
                )
                : sprintf(
                    ngettext(
                        'Created a deploy task for %d host.',
                        'Created deploy tasks for %d hosts.',
                        $tasked
                    ),
                    $tasked
                );
            $left = count($result['leftOut']);
            if ($left > 0) {
                $text .= ' ' . sprintf(
                    ngettext(
                        '%1$d host already had a task and was left out: %2$s.',
                        '%1$d hosts already had a task and were left out: %2$s.',
                        $left
                    ),
                    $left,
                    implode(', ', $result['leftOut'])
                );
            }
            $code = HTTPResponseCodes::HTTP_CREATED;
            $msg = json_encode(
                [
                    'msg' => $text,
                    'title' => _('Retry incomplete hosts'),
                    'mode' => $result['mode'],
                    'sessionid' => $result['sessionID'],
                    'leftOut' => $result['leftOut']
                ]
            );
        } catch (\Exception $e) {
            $serverFault = false;
            $error = self::taskFailureText($e, $serverFault);
            $code = (int)$e->getCode();
            if ($code < 400 || $code > 599) {
                $code = self::failureCode($e, $serverFault);
            }
            $msg = json_encode(
                [
                    'error' => $error,
                    'title' => _('Retry Failed')
                ]
            );
        }
        $this->jsonSend($code, $msg);
    }
    /**
     * Renders the active snapin tasks pane.
     *
     * @return void
     */
    private function _snapinsPane()
    {
        $this->headerData = [
            _('Snapin Name'),
            _('Host Name'),
            _('Start Time'),
            _('Status')
        ];
        $this->attributes = [
            [],
            [],
            [],
            []
        ];
        echo '<!-- Active Snapin Tasks -->';
        $this->render(
            12,
            'active-snapintasks-table',
            $this->_paneButtons('activesnapins', 'snapins')
        );
    }
    /**
     * Renders the scheduled tasks pane.
     *
     * @return void
     */
    private function _scheduledPane()
    {
        $this->headerData = [
            _('Host/Group Name'),
            _('Task Type'),
            // A cron task starts again and again, so "Start Time" read as
            // the first run. The column is the next run.
            _('Next Run'),
            _('Active'),
            _('Type')
        ];
        $this->attributes = [
            [],
            [],
            [],
            [],
            []
        ];
        if (Authorization::can('host.view')) {
            $this->appendHostAssetHeaders();
        }
        echo '<!-- Scheduled Tasks -->';
        $this->render(
            12,
            'scheduled-task-table',
            $this->_paneButtons('activescheduled', 'scheduled')
        );
    }
    /**
     * Renders the queued path deletions pane.
     *
     * @return void
     */
    private function _deletionsPane()
    {
        $this->headerData = [
            _('Storage Group Name'),
            _('Path Name'),
            _('Path Type'),
            _('Created Time'),
            _('Completed Time'),
            _('Created By'),
            _('State'),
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
        echo '<!-- Scheduled Deletions -->';
        $this->render(
            12,
            'scheduled-deletion-table',
            $this->_paneButtons('activescheduleddels', 'deletions')
        );
    }
    /**
     * Renders the recent (completed/canceled) tasks pane.
     *
     * @return void
     */
    private function _recentPane()
    {
        $this->headerData = [
            _('Host Name'),
            _('Image Name'),
            _('Task Type'),
            _('Started By'),
            _('State'),
            _('Completed')
        ];
        $this->attributes = [
            [],
            [],
            [],
            [],
            [],
            []
        ];
        if (Authorization::can('host.view')) {
            $this->appendHostAssetHeaders();
        }
        echo '<!-- Recent Tasks -->';
        echo '<div class="row mb-3">';
        echo '<div class="col-sm-4">';
        echo '<label class="form-label" for="recent-type-filter">'
            . _('Task Type')
            . '</label>';
        echo '<select id="recent-type-filter" class="form-select" '
            . 'autocomplete="off">';
        echo '<option value="imaging"' . ($this->_recentFailed ? '' : ' selected') . '>'
            . _('Imaging') . '</option>';
        echo '<option value="snapins">' . _('Snapins') . '</option>';
        echo '<option value="wipes">' . _('Wipes') . '</option>';
        echo '<option value="other">' . _('Other') . '</option>';
        echo '<option value="all"' . ($this->_recentFailed ? ' selected' : '') . '>'
            . _('All Types') . '</option>';
        echo '</select>';
        echo '</div>';
        echo '<div class="col-sm-8">';
        echo '<label class="form-label d-block">' . _('State') . '</label>';
        echo '<div class="btn-group" role="group" aria-label="'
            . _('State filter')
            . '">';
        // 'all' rather than 'both': there are three finished states since
        // schema 339 added Failed, so a two-way label was about to start
        // lying. getRecentTasks() still treats any unrecognized value as
        // all-of-them, so a page cached before this keeps working.
        echo '<input type="radio" class="btn-check" name="recent-state-filter"'
            . ' id="recent-state-all" value="all" autocomplete="off"'
            . ($this->_recentFailed ? '' : ' checked') . '/>';
        echo '<label class="btn btn-outline-primary" for="recent-state-all">'
            . _('All')
            . '</label>';
        echo '<input type="radio" class="btn-check" name="recent-state-filter"'
            . ' id="recent-state-complete" value="complete" autocomplete="off"/>';
        echo '<label class="btn btn-outline-primary" for="recent-state-complete">'
            . _('Complete')
            . '</label>';
        echo '<input type="radio" class="btn-check" name="recent-state-filter"'
            . ' id="recent-state-cancelled" value="cancelled" autocomplete="off"/>';
        echo '<label class="btn btn-outline-primary" for="recent-state-cancelled">'
            . _('Canceled')
            . '</label>';
        echo '<input type="radio" class="btn-check" name="recent-state-filter"'
            . ' id="recent-state-failed" value="failed" autocomplete="off"'
            . ($this->_recentFailed ? ' checked' : '') . '/>';
        echo '<label class="btn btn-outline-primary" for="recent-state-failed">'
            . _('Failed')
            . '</label>';
        echo '<input type="radio" class="btn-check" name="recent-state-filter"'
            . ' id="recent-state-noreport" value="noreport" autocomplete="off"/>';
        echo '<label class="btn btn-outline-primary" for="recent-state-noreport">'
            . _('No Report')
            . '</label>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
        // The types this user may run again. The post takes host.task and
        // the type of the row, so the button is on only for these.
        echo '<input type="hidden" id="recent-run-config" data-types="'
            . (
                Authorization::can('host.task')
                ? implode(
                    ',',
                    array_filter(
                        array_keys(Authorization::taskTypeNames()),
                        [Authorization::class, 'canTaskType']
                    )
                )
                : ''
            )
            . '"/>';
        // Run this task again (R2: no button in a row). The old per-row link
        // opened ?node=host&sub=deploy, which resolves to host.task, so the
        // button shows for the same permission and nothing else. The JS keeps
        // it off until exactly one row that has a host and a type is selected.
        $buttons = '';
        if (Authorization::can('host.task')) {
            $buttons = self::makeButton(
                'recent-run-again',
                _('Run this task again'),
                'btn btn-primary float-end',
                ' type="button" disabled="disabled"'
            );
        }
        $this->render(12, 'recent-tasks-table', $buttons);
    }
    /**
     * Renders the task log pane.
     *
     * taskLog has existed since 1.2 and nothing has ever shown it. Every task
     * state transition wrote a row and the only way to read one was SQL --
     * which stopped being merely untidy at schema 338, when FOS reports
     * started landing in the same table: the text a machine sends when a
     * deploy dies was being stored and shown to nobody.
     *
     * Defaults to reports rather than everything. State rows are one per
     * transition per task, so they outnumber reports by roughly five to one
     * and would bury them on the tab that exists to surface them; 'All' is
     * one click away.
     *
     * @return void
     */
    private function _logsPane()
    {
        $this->headerData = [
            _('Time'),
            _('Host Name'),
            _('Task Type'),
            _('State'),
            _('Type'),
            _('Message'),
            _('Recorded By')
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
        if (Authorization::can('host.view')) {
            $this->appendHostAssetHeaders();
        }
        echo '<!-- Task Logs -->';
        echo '<div class="row mb-3">';
        echo '<div class="col-sm-6">';
        echo '<label class="form-label d-block">' . _('Entry Type') . '</label>';
        echo '<div class="btn-group" role="group" aria-label="'
            . _('Log entry type filter')
            . '">';
        $types = [
            'reports' => _('Reports'),
            'error' => _('Errors'),
            'warning' => _('Warnings'),
            'state' => _('State changes'),
            'all' => _('All')
        ];
        foreach ($types as $value => $label) {
            echo '<input type="radio" class="btn-check" name="log-type-filter"'
                . ' id="log-type-' . $value . '" value="' . $value . '"'
                . ' autocomplete="off"'
                . ($value == 'reports' ? ' checked' : '')
                . '/>';
            echo '<label class="btn btn-outline-primary" for="log-type-'
                . $value
                . '">'
                . $label
                . '</label>';
        }
        echo '</div>';
        echo '</div>';
        echo '</div>';
        $this->render(12, 'task-logs-table');
        // Clicking a row opens this. The message column is the one that gets
        // truncated on a narrow viewport, and it is also the only column
        // whose whole point is its text -- a FOS report carries the script it
        // came from and the arguments it was passed. The modal is filled
        // client side from the row the grid already has, so opening it costs
        // no request.
        //
        // Dismiss only: nothing here is editable, so there is no commit
        // button for it to sit to the left of, and it takes the outline
        // secondary a modal dismiss always takes.
        echo self::makeModal(
            'task-log-modal',
            '<h4 class="card-title">'
            . _('Log entry')
            . '</h4>',
            '<dl class="row mb-0" id="task-log-detail"></dl>',
            self::makeButton(
                'task-log-close',
                _('Close'),
                'btn btn-outline-secondary float-start',
                'data-bs-dismiss="modal"'
            ),
            '',
            'default',
            'modal-lg'
        );
    }
    /**
     * The derived table every task-log query reads from.
     *
     * The row's own copy of the host and task type wins; the joins
     * through `tasks` are the fallback for rows written before schema
     * 341.
     *
     * State rows used to be part of that fallback -- 341's backfill excluded
     * them explicitly, so they never carried a copy at all. They do now:
     * TaskLog::recordState() writes one on every transition, and schema 373
     * backfilled the existing rows whose task is still there. What is left in
     * the fallback is the historical rows whose task survives, and what no
     * query can answer is a pre-373 state row whose task is already gone --
     * the grid renders those with a placeholder.
     *
     * That order is deliberate and not just a null-check: a report is a
     * historical record, so the name the host had WHEN IT FAILED is the
     * answer, not the name it has been renamed to since.
     *
     * The state a row records needs none of this -- taskLog stores
     * taskStateID itself, so that join survives its task.
     *
     * `logHostID` still comes from the `hosts` join, because the grid
     * links the name with it and a link to a deleted host is worse than
     * no link. Resolving the join through the STORED id first is what
     * keeps that link working once the task is gone but the host is not.
     *
     * `reportType` resolves the stored type name back to its icon;
     * taskTypes.ttName is UNIQUE, so it matches at most one row.
     *
     * The caller sees the rows of their sites, by the same rule as the task
     * log list on the Activity page. It judges the stored host, not
     * `logHostID` of this table, which is empty for a deleted host.
     *
     * Its own method so tests/tasklog-report-retention.test.php can run the
     * real statement rather than a copy of it that drifts.
     *
     * @return string a FROM clause with one %s for the derived table alias
     */
    private static function _logQueryFrom(array $assets = [])
    {
        $visible = Route::visibleWhere('tasklog');
        // The result is a sprintf() template.
        $visible = null === $visible
            ? ''
            : ' WHERE ' . str_replace('%', '%%', $visible);
        $select = '';
        foreach ($assets as $asset) {
            $select .= ', `' . $asset['db'] . '`';
        }
        $joins = $assets === [] ? '' : Host::ASSET_JOINS;
        return "FROM (
            SELECT `taskLog`.`id` AS `id`,
                `taskLog`.`createTime` AS `logTime`,
                `taskLog`.`createdBy` AS `logBy`,
                `taskLog`.`logType` AS `logType`,
                `taskLog`.`logText` AS `logText`,
                `taskLog`.`taskID` AS `logTaskID`,
                `taskStates`.`tsName` AS `logStateName`,
                `taskStates`.`tsIcon` AS `logStateIcon`,
                COALESCE(
                    NULLIF(`taskLog`.`logTaskTypeName`, ''),
                    `taskTypes`.`ttName`
                ) AS `logTypeName`,
                COALESCE(
                    `reportType`.`ttIcon`,
                    `taskTypes`.`ttIcon`
                ) AS `logTypeIcon`,
                `hosts`.`hostID` AS `logHostID`,
                COALESCE(
                    NULLIF(`taskLog`.`logHostName`, ''),
                    `hosts`.`hostName`
                ) AS `logHostName`,
                `taskLog`.`logMAC` AS `logMAC`$select
            FROM `taskLog`
            LEFT OUTER JOIN `taskStates`
            ON `taskLog`.`taskStateID` = `taskStates`.`tsID`
            LEFT OUTER JOIN `tasks`
            ON `taskLog`.`taskID` = `tasks`.`taskID`
            LEFT OUTER JOIN `taskTypes`
            ON `tasks`.`taskTypeID` = `taskTypes`.`ttID`
            LEFT OUTER JOIN `taskTypes` AS `reportType`
            ON `reportType`.`ttName` = NULLIF(`taskLog`.`logTaskTypeName`, '')
            LEFT OUTER JOIN `hosts`
            ON `hosts`.`hostID` = COALESCE(
                `taskLog`.`logHostID`,
                `tasks`.`taskHostID`
            )$joins$visible
        ) AS `%s`";
    }
    /**
     * Get the task log entries.
     *
     * Read through a derived table because taskLog and tasks both have
     * `taskID` and `taskStateID` columns, and complex() builds its select
     * list as bare backticked names -- an unqualified `taskID` across that
     * join is ambiguous and the query dies. Aliasing inside the subquery
     * gives every column a name of its own, and MariaDB merges a derived
     * table with no aggregate in it, so this is not a materialisation.
     *
     * @return void
     */
    public function getTaskLogs()
    {
        header('Content-type: application/json');
        parse_str(
            file_get_contents('php://input'),
            $pass_vars
        );

        $reports = [TaskLog::TYPE_ERROR, TaskLog::TYPE_WARNING];
        switch ($pass_vars['logtypes'] ?? '') {
            case 'error':
                $types = [TaskLog::TYPE_ERROR];
                break;
            case 'warning':
                $types = [TaskLog::TYPE_WARNING];
                break;
            case 'state':
                $types = [TaskLog::TYPE_STATE];
                break;
            case 'all':
                $types = [];
                break;
            default:
                $types = $reports;
        }
        $where = '';
        if (count($types) > 0) {
            $where = "`logType` IN ('" . implode("','", $types) . "')";
        }

        $assets = Host::assetGridColumns($pass_vars);
        if ($assets !== [] && !Authorization::can('host.view')) {
            $assets = [];
        }
        $from = self::_logQueryFrom($assets);
        $logsSqlStr = "SELECT `%s` $from %s %s %s";
        $logsFilterStr = "SELECT COUNT(`%s`) $from %s";
        $logsTotalStr = "SELECT COUNT(`%s`) $from";

        $columns = [
            ['db' => 'id', 'dt' => 'id'],
            // Shown, and searched by date, in the viewer's zone and format
            // as the Recent list is. Sorting stays on the stored value.
            [
                'db' => 'logTime',
                'dt' => 'logtime',
                'typeFrom' => ['taskLog', 'createTime']
            ],
            ['db' => 'logHostName', 'dt' => 'hostname'],
            ['db' => 'logHostID', 'dt' => 'hostid'],
            ['db' => 'logMAC', 'dt' => 'mac'],
            [
                'db' => 'logMAC',
                'dt' => 'hostLabel',
                'nogroup' => true,
                'formatter' => function ($d, $row) {
                    return self::_unregisteredLabel(
                        $row['logHostID'] ?? null,
                        $d
                    );
                }
            ],
            ['db' => 'logTypeName', 'dt' => 'tasktypename'],
            ['db' => 'logTypeIcon', 'dt' => 'tasktypeicon'],
            ['db' => 'logStateName', 'dt' => 'taskstatename'],
            ['db' => 'logStateIcon', 'dt' => 'taskstateicon'],
            ['db' => 'logType', 'dt' => 'logtype'],
            ['db' => 'logText', 'dt' => 'logtext'],
            ['db' => 'logBy', 'dt' => 'createdBy'],
            ['db' => 'logTaskID', 'dt' => 'taskid']
        ];
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(
            FOGManagerController::complex(
                $pass_vars,
                'taskLogView',
                'id',
                array_merge($columns, $assets),
                $logsSqlStr,
                $logsFilterStr,
                $logsTotalStr,
                $where
            )
        ));
    }
    /**
     * Get the active tasks
     *
     * @return void
     */
    public function getActiveTasks()
    {
        header('Content-type: application/json');
        parse_str(
            file_get_contents('php://input'),
            $pass_vars
        );

        // By id: a plugin can rename a task state.
        $where = '`tasks`.`taskStateID` IN (' . implode(',', self::_activeStateIDs())
            . ')' . Route::visibleSql('task');
        // The total is a sprintf() template.
        $total = str_replace('%', '%%', $where);

        $tasksSqlStr = "SELECT `%s`
            FROM `%s`
            LEFT OUTER JOIN `taskTypes`
            ON `tasks`.`taskTypeID` = `taskTypes`.`ttID`
            LEFT OUTER JOIN `taskStates`
            ON `tasks`.`taskStateID` = `taskStates`.`tsID`
            LEFT OUTER JOIN `hosts`
            ON `tasks`.`taskHostID` = `hosts`.`hostID`
            LEFT OUTER JOIN `images`
            ON `images`.`imageID` = " . WimEdition::SHOWN_IMAGE_SQL . "
            LEFT OUTER JOIN `nfsGroupMembers`
            ON `tasks`.`taskNFSMemberID` = `nfsGroupMembers`.`ngmID`
            LEFT OUTER JOIN `users`
            ON `tasks`.`taskCreateBy` = `users`.`uName`
            %s
            %s
            %s";
        $tasksFilterStr = "SELECT COUNT(`%s`)
            FROM `%s`
            LEFT OUTER JOIN `taskTypes`
            ON `tasks`.`taskTypeID` = `taskTypes`.`ttID`
            LEFT OUTER JOIN `taskStates`
            ON `tasks`.`taskStateID` = `taskStates`.`tsID`
            LEFT OUTER JOIN `hosts`
            ON `tasks`.`taskHostID` = `hosts`.`hostID`
            LEFT OUTER JOIN `images`
            ON `images`.`imageID` = " . WimEdition::SHOWN_IMAGE_SQL . "
            LEFT OUTER JOIN `nfsGroupMembers`
            ON `tasks`.`taskNFSMemberID` = `nfsGroupMembers`.`ngmID`
            LEFT OUTER JOIN `users`
            ON `tasks`.`taskCreateBy` = `users`.`uName`
            %s";
        $tasksTotalStr = "SELECT COUNT(`%s`)
            FROM `%s`
            LEFT OUTER JOIN `taskTypes`
            ON `tasks`.`taskTypeID` = `taskTypes`.`ttID`
            LEFT OUTER JOIN `taskStates`
            ON `tasks`.`taskStateID` = `taskStates`.`tsID`
            LEFT OUTER JOIN `hosts`
            ON `tasks`.`taskHostID` = `hosts`.`hostID`
            LEFT OUTER JOIN `images`
            ON `images`.`imageID` = " . WimEdition::SHOWN_IMAGE_SQL . "
            LEFT OUTER JOIN `nfsGroupMembers`
            ON `tasks`.`taskNFSMemberID` = `nfsGroupMembers`.`ngmID`
            LEFT OUTER JOIN `users`
            ON `tasks`.`taskCreateBy` = `users`.`uName`
            WHERE $total";
        $columns = $this->_taskJoinColumns();
        $assetColumns = Authorization::can('host.view') ? Host::assetGridColumns($pass_vars) : [];
        if ($assetColumns !== []) {
            [$tasksSqlStr, $tasksFilterStr] = Host::assetGridQueries($tasksSqlStr, $tasksFilterStr);
            $columns = array_merge($columns, $assetColumns);
        }
        $output = FOGManagerController::complex(
            $pass_vars,
            'tasks',
            'taskID',
            $columns,
            $tasksSqlStr,
            $tasksFilterStr,
            $tasksTotalStr,
            $where
        );
        $hints = self::_noReportHints(array_column($output['data'], 'id'), time());
        foreach ($output['data'] as &$row) {
            $row['noReport'] = $hints[(int)$row['id']] ?? '';
        }
        unset($row);
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode($output));
    }
    /**
     * The hint for each task whose computer got its boot files and whose FOS
     * did not report back within five minutes (#4487).
     *
     * FOS asks service/hostinfo.php when it starts, and that fills the report
     * token hash. The hash is only in the WHERE here: as a column of the table,
     * a request could sort or filter by it. A task with no host has no hint,
     * because its FOS does not always ask. Memtest and WinPE run no FOS. The
     * WinPE rule is the one in BootMenuBase: a restore of an archived
     * generation, generation 0 included, boots FOS.
     *
     * Known limits:
     * - FOS reported once, and the next boot of the same task goes black: no
     *   hint, because the hash of the first boot stays.
     * - The next boot comes from another address: the hint shows the time of
     *   the first boot.
     * - FOS is older and does not ask for the report token: the hint can show
     *   while a task waits in the queue.
     *
     * @param array $taskIDs The tasks to look at.
     * @param int   $now     The current Unix time.
     *
     * @return string[] task ID => the translated sentence
     */
    private static function _noReportHints(array $taskIDs, int $now): array
    {
        if (!$taskIDs) {
            return [];
        }
        $winpeTypes = array_diff(TaskType::imagingIDs(), TaskType::multicastIDs());
        // <=>, not =: a task with no image has no engine, and NULL would drop it.
        $rows = self::$DB->query(
            'SELECT `tasks`.`taskID`, `tasks`.`taskBootTime` FROM `tasks` '
            . 'LEFT JOIN `images` ON `images`.`imageID` = `tasks`.`taskImageID` '
            . 'WHERE `tasks`.`taskID` IN (' . implode(',', array_map('intval', $taskIDs)) . ') '
            . 'AND `tasks`.`taskHostID` > 0 '
            . 'AND `tasks`.`taskStateID` = :queued '
            . 'AND `tasks`.`taskBootTime` > 0 '
            . 'AND `tasks`.`taskBootTime` < :before '
            . "AND `tasks`.`taskReportTokenHash` = '' "
            . 'AND `tasks`.`taskTypeID` <> :memtest '
            . 'AND NOT (`tasks`.`taskTypeID` IN (' . implode(',', array_map('intval', $winpeTypes)) . ') '
            . 'AND `tasks`.`taskArchiveGeneration` IS NULL '
            . 'AND `images`.`imageEngine` <=> :wim)',
            [],
            [
                ':queued' => (int)self::getQueuedState(),
                ':before' => $now - 300,
                ':memtest' => TaskType::MEMTEST,
                ':wim' => ImagingEngine::WIM
            ]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $hints = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $hints[(int)$row['taskID']] = sprintf(
                _('FOG sent the boot files at %s. FOS has not reported back.'),
                self::formatTime('@' . $row['taskBootTime'], self::displayFormat('datetime'))
            );
        }
        return $hints;
    }
    /**
     * Get recently completed/canceled tasks.
     *
     * The Recent tab posts two extra filter vars alongside the
     * DataTables request: states (both|complete|canceled) and
     * typegroup (imaging|snapins|wipes|other|all).
     *
     * @return void
     */
    public function getRecentTasks()
    {
        header('Content-type: application/json');
        parse_str(
            file_get_contents('php://input'),
            $pass_vars
        );

        $complete = (int)self::getCompleteState();
        $canceled = (int)self::getCancelledState();
        // Failed has to be here or it is in no pane at all: it is not an
        // active state, so the active pane excludes it by construction, and
        // this is the only view of finished tasks there is.
        $failed = (int)self::getFailedState();
        // Same reasoning for No Report, the 24 hour reap of a host-less
        // token task (forum 18086).
        $noReport = (int)self::getNoReportState();
        switch ($pass_vars['states'] ?? '') {
            case 'complete':
                $states = [$complete];
                break;
            case 'cancelled':
                $states = [$canceled];
                break;
            case 'failed':
                $states = [$failed];
                break;
            case 'noreport':
                $states = [$noReport];
                break;
            default:
                $states = self::getTerminalStates();
        }
        $where = "`tasks`.`taskStateID` IN ("
            . implode(',', $states)
            . ")";

        $groups = [
            'imaging' => TaskType::imagingIDs(),
            'snapins' => TaskType::SNAPINTASKS,
            'wipes' => TaskType::WIPETASKS
        ];
        $typegroup = $pass_vars['typegroup'] ?? 'imaging';
        if (isset($groups[$typegroup])) {
            $where .= " AND `tasks`.`taskTypeID` IN ("
                . implode(',', $groups[$typegroup])
                . ")";
        } elseif ($typegroup == 'other') {
            $where .= " AND `tasks`.`taskTypeID` NOT IN ("
                . implode(',', array_unique(array_merge(...array_values($groups))))
                . ")";
        }
        // Anything else ('all' included) adds no type clause.
        $where .= Route::visibleSql('task');
        // The total is a sprintf() template.
        $total = str_replace('%', '%%', $where);

        $tasksSqlStr = "SELECT `%s`
            FROM `%s`
            LEFT OUTER JOIN `taskTypes`
            ON `tasks`.`taskTypeID` = `taskTypes`.`ttID`
            LEFT OUTER JOIN `taskStates`
            ON `tasks`.`taskStateID` = `taskStates`.`tsID`
            LEFT OUTER JOIN `hosts`
            ON `tasks`.`taskHostID` = `hosts`.`hostID`
            LEFT OUTER JOIN `images`
            ON `images`.`imageID` = " . WimEdition::SHOWN_IMAGE_SQL . "
            LEFT OUTER JOIN `nfsGroupMembers`
            ON `tasks`.`taskNFSMemberID` = `nfsGroupMembers`.`ngmID`
            LEFT OUTER JOIN `users`
            ON `tasks`.`taskCreateBy` = `users`.`uName`
            %s
            %s
            %s";
        $tasksFilterStr = "SELECT COUNT(`%s`)
            FROM `%s`
            LEFT OUTER JOIN `taskTypes`
            ON `tasks`.`taskTypeID` = `taskTypes`.`ttID`
            LEFT OUTER JOIN `taskStates`
            ON `tasks`.`taskStateID` = `taskStates`.`tsID`
            LEFT OUTER JOIN `hosts`
            ON `tasks`.`taskHostID` = `hosts`.`hostID`
            LEFT OUTER JOIN `images`
            ON `images`.`imageID` = " . WimEdition::SHOWN_IMAGE_SQL . "
            LEFT OUTER JOIN `nfsGroupMembers`
            ON `tasks`.`taskNFSMemberID` = `nfsGroupMembers`.`ngmID`
            LEFT OUTER JOIN `users`
            ON `tasks`.`taskCreateBy` = `users`.`uName`
            %s";
        $tasksTotalStr = "SELECT COUNT(`%s`)
            FROM `%s`
            LEFT OUTER JOIN `taskTypes`
            ON `tasks`.`taskTypeID` = `taskTypes`.`ttID`
            LEFT OUTER JOIN `taskStates`
            ON `tasks`.`taskStateID` = `taskStates`.`tsID`
            LEFT OUTER JOIN `hosts`
            ON `tasks`.`taskHostID` = `hosts`.`hostID`
            LEFT OUTER JOIN `images`
            ON `images`.`imageID` = " . WimEdition::SHOWN_IMAGE_SQL . "
            LEFT OUTER JOIN `nfsGroupMembers`
            ON `tasks`.`taskNFSMemberID` = `nfsGroupMembers`.`ngmID`
            LEFT OUTER JOIN `users`
            ON `tasks`.`taskCreateBy` = `users`.`uName`
            WHERE $total";
        $columns = $this->_taskJoinColumns();
        $noChange = self::noDateSql('`taskStateChangedTime`');
        $noCheckIn = self::noDateSql('`taskCheckIn`');
        $noCreate = self::noDateSql('`taskCreateTime`');
        $columns[] = [
            'db' => 'taskStateChangedTime',
            'dt' => 'statechanged',
            // The time the formatter below shows.
            'order' => "IF($noChange, GREATEST(IF($noCheckIn, '', `taskCheckIn`), "
                . "IF($noCreate, '', `taskCreateTime`)), `taskStateChangedTime`)",
            'formatter' => function ($d, $row) {
                // Rows created before taskStateChangedTime existed have
                // NULL/zero dates; fall back to the newest of the task's
                // check-in and creation times for display.
                $empty = function ($v) {
                    return !$v || strpos($v, '0000') === 0;
                };
                if (!$empty($d)) {
                    return $d;
                }
                $best = '';
                foreach (['taskCheckIn', 'taskCreateTime'] as $col) {
                    $v = $row[$col] ?? '';
                    if (!$empty($v) && $v > $best) {
                        $best = $v;
                    }
                }
                return $best;
            }
        ];
        $assetColumns = Authorization::can('host.view') ? Host::assetGridColumns($pass_vars) : [];
        if ($assetColumns !== []) {
            [$tasksSqlStr, $tasksFilterStr] = Host::assetGridQueries($tasksSqlStr, $tasksFilterStr);
            $columns = array_merge($columns, $assetColumns);
        }
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(
            FOGManagerController::complex(
                $pass_vars,
                'tasks',
                'taskID',
                $columns,
                $tasksSqlStr,
                $tasksFilterStr,
                $tasksTotalStr,
                $where
            )
        ));
    }
    /**
     * The shared column set for the joined tasks queries.
     *
     * @return array
     */
    private function _taskJoinColumns()
    {
        $columns = [];
        foreach ((new TaskManager())
            ->getColumns() as $common => &$real
        ) {
            // The boot token's hash is a credential-equivalent: it must
            // never reach a task grid's JSON (forum 18086).
            if ('tokenHash' === $common
                || 'readTokenHash' === $common
                || 'reportTokenHash' === $common
                || 'uploadTokenHash' === $common
                // The edition of a WIM file (#3571): no person reads them.
                || array_key_exists($common, WimEdition::TASK_FIELDS)
            ) {
                unset($real);
                continue;
            }
            $columns[] = [
                // The joined image, which is the edition of a task of one.
                'db' => 'imageID' === $common ? 'imageID' : $real,
                'dt' => $common
            ];
            unset($real);
        }
        // The joined host, image and node columns skip every field the REST
        // emitter strips, the rule FOGPage::_buildExportColumns() uses. For
        // an image that is wimSourceID: the user may not see that image.
        $hostSecrets = Route::unfilterableFields('host');
        $imageSecrets = Route::unfilterableFields('image');
        $nodeSecrets = Route::unfilterableFields('storagenode');
        foreach ((new HostManager())
            ->getColumns() as $common => &$real
        ) {
            if (in_array($common, $hostSecrets, true)) {
                unset($real);
                continue;
            }
            $columns[] = [
                'db' => $real,
                'dt' => 'host' . $common
            ];
            unset($real);
        }
        foreach ((new ImageManager())
            ->getColumns() as $common => &$real
        ) {
            if (in_array($common, $imageSecrets, true)) {
                unset($real);
                continue;
            }
            $columns[] = [
                'db' => $real,
                'dt' => 'image' . $common
            ];
            unset($real);
        }
        foreach ((new TaskTypeManager())
            ->getColumns() as $common => &$real
        ) {
            $columns[] = [
                'db' => $real,
                'dt' => 'tasktype' . $common
            ];
            unset($real);
        }
        foreach ((new TaskStateManager())
            ->getColumns() as $common => &$real
        ) {
            $columns[] = [
                'db' => $real,
                'dt' => 'taskstate' . $common
            ];
            unset($real);
        }
        foreach ((new StorageNodeManager())
            ->getColumns() as $common => &$real
        ) {
            if (in_array($common, $nodeSecrets, true)) {
                unset($real);
                continue;
            }
            $columns[] = [
                'db' => $real,
                'dt' => 'storagenode' . $common
            ];
            unset($real);
        }
        foreach ((new UserManager())
            ->getColumns() as $common => &$real
        ) {
            if (in_array($common, ['id', 'name'])) {
                $columns[] = [
                    'db' => $real,
                    'dt' => 'user' . $common
                ];
                continue;
            }
            break;
            unset($real);
        }
        // The Host cell's text for a task with no host row (forum 18086),
        // translated here so the JS does not carry English.
        $columns[] = [
            'db' => 'taskMAC',
            'dt' => 'hostLabel',
            'nogroup' => true,
            'formatter' => function ($d, $row) {
                return self::_unregisteredLabel($row['hostID'] ?? null, $d);
            }
        ];
        return $columns;
    }
    /**
     * The Host cell text for a row with no host: "<MAC> (unregistered)".
     *
     * @param mixed $hostID the joined host id, null when there is no host
     * @param mixed $mac    the MAC the machine booted with
     *
     * @return string empty when the row has a host or no MAC
     */
    private static function _unregisteredLabel($hostID, $mac)
    {
        $mac = (string)$mac;
        if ($hostID || '' === $mac) {
            return '';
        }
        // Translated because it is for the UI. The stored audit and
        // notification text stays English: see BootToken::label().
        return sprintf(_('%s (unregistered)'), $mac);
    }
    /**
     * The task states that the active tabs and their badges show.
     *
     * @return int[]
     */
    private static function _activeStateIDs()
    {
        return [
            (int)self::getQueuedState(),
            (int)self::getCheckedInState(),
            (int)self::getProgressState()
        ];
    }
    /**
     * Live counts for the tab badges. Each count mirrors the WHERE
     * its tab's table query uses so badge and row counts agree.
     *
     * @return void
     */
    public function getTaskCounts()
    {
        header('Content-type: application/json');
        $activeStates = self::_activeStateIDs();
        $queuedProgress = self::getQueuedStates();
        $queuedProgress[] = self::getProgressState();
        echo json_encode(
            [
                'active' => Route::getVisibleCount(
                    'task',
                    ['stateID' => $activeStates]
                ),
                'multicast' => Route::getVisibleCount(
                    'multicastsession',
                    ['stateID' => $activeStates]
                ),
                'snapins' => Route::getVisibleCount(
                    'snapintask',
                    ['stateID' => $queuedProgress]
                ),
                'scheduled' => Route::getVisibleCount(
                    'scheduledtask',
                    ['isActive' => 1]
                ),
                'deletions' => Route::getVisibleCount(
                    'filedeletequeue',
                    ['stateID' => $queuedProgress]
                )
            ]
        );
    }
    /**
     * Get the active multicast tasks
     *
     * @return void
     */
    public function getActiveMulticastTasks()
    {
        header('Content-type: application/json');
        parse_str(
            file_get_contents('php://input'),
            $pass_vars
        );

        // By id: a plugin can rename a task state or a task type.
        $where = '`multicastSessions`.`msState` IN (' . implode(',', self::_activeStateIDs())
            . ') AND `taskTypes`.`ttID` = ' . TaskType::MULTICAST
            . Route::visibleSql('multicastsession');
        // The total is a sprintf() template.
        $total = str_replace('%', '%%', $where);
        // The image's name, left empty for an image the user cannot see. In
        // the join, so no session row drops. The statements below are
        // sprintf() templates.
        $imageScope = Authorization::scopedObjectWhere('image', '`images`.`imageID`');
        $imageJoin = str_replace(
            '%',
            '%%',
            'LEFT OUTER JOIN `images`'
            . ' ON `multicastSessions`.`msImage` = `images`.`imageID`'
            . ($imageScope ? " AND ($imageScope)" : '')
        );

        $tasksSqlStr = "SELECT `%s`
            FROM `%s`
            CROSS JOIN `taskTypes`
            LEFT OUTER JOIN `taskStates`
            ON `multicastSessions`.`msState` = `taskStates`.`tsID`
            $imageJoin
            %s
            %s
            %s";
        $tasksFilterStr = "SELECT COUNT(`%s`)
            FROM `%s`
            CROSS JOIN `taskTypes`
            LEFT OUTER JOIN `taskStates`
            ON `multicastSessions`.`msState` = `taskStates`.`tsID`
            $imageJoin
            %s";
        $tasksTotalStr = "SELECT COUNT(`%s`)
            FROM `%s`
            CROSS JOIN `taskTypes`
            LEFT OUTER JOIN `taskStates`
            ON `multicastSessions`.`msState` = `taskStates`.`tsID`
            WHERE $total";
        $columns = [
            ['db' => 'imageID', 'dt' => 'imageid'],
            ['db' => 'imageName', 'dt' => 'imagename']
        ];
        if (SiteScope::sitesInUse()) {
            $columns[] = ImageManagement::sessionSiteColumn();
        }
        foreach ((new MulticastSessionManager())
            ->getColumns() as $common => &$real
        ) {
            $columns[] = [
                'db' => $real,
                'dt' => $common
            ];
            unset($real);
        }
        foreach ((new TaskTypeManager())
            ->getColumns() as $common => &$real
        ) {
            $columns[] = [
                'db' => $real,
                'dt' => 'tasktype'.$common
            ];
            unset($real);
        }
        foreach ((new TaskStateManager())
            ->getColumns() as $common => &$real
        ) {
            $columns[] = [
                'db' => $real,
                'dt' => 'taskstate'.$common
            ];
            unset($real);
        }
        // complex() converts the grid's starttime to the viewer's zone.
        // Read the same selected column under a private key for the age check.
        $columns[] = [
            'do' => 'msStartDateTime',
            'dt' => '_storedStarttime',
            'removeFromQuery' => true
        ];
        $result = FOGManagerController::complex(
            $pass_vars,
            'multicastSessions',
            'msID',
            $columns,
            $tasksSqlStr,
            $tasksFilterStr,
            $tasksTotalStr,
            $where
        );
        unset(
            $result['_searchtypes']['_storedStarttime'],
            $result['_groupable']['_storedStarttime']
        );
        // The grid's "Hosts in tasking" column showed 0 / dash for a session
        // with no preset client count (sessclients 0), although its hosts are
        // tasked. Give the grid the preset count when there is one, else the
        // number of hosts associated with the session. One query for every
        // row. sessclients itself is untouched: it controls join-by-name.
        $rows = (array)($result['data'] ?? []);
        $sessionIDs = array_values(
            array_filter(
                array_map(
                    function ($row) {
                        return (int)($row['id'] ?? 0);
                    },
                    $rows
                )
            )
        );
        $assocCounts = [];
        if (count($sessionIDs) > 0) {
            $assocCounts = array_count_values(
                array_map(
                    'intval',
                    (array)Route::getIds(
                        'multicastsessionassociation',
                        ['msID' => $sessionIDs],
                        'msID'
                    )
                )
            );
        }
        // A site child that no node sends gets a notice (#2892). Plain text:
        // the grid escapes it when it draws it. The names of the site nodes
        // come in one query.
        $siteNodeIDs = array_values(
            array_unique(
                array_filter(
                    array_map(
                        function ($row) {
                            return (int)($row['nodeID'] ?? 0);
                        },
                        $rows
                    )
                )
            )
        );
        $siteNodeNames = [];
        if (count($siteNodeIDs) > 0) {
            foreach ((array)Route::getList(
                'storagenode',
                ['id' => $siteNodeIDs]
            ) as $siteNode) {
                $siteNodeNames[(int)$siteNode->id] = (string)$siteNode->name;
            }
        }
        $sleepSecs = (int)self::getSetting('MULTICASTSLEEPTIME') ?: 10;
        $now = self::niceDate()->getTimestamp();
        foreach ($rows as $index => $row) {
            $result['data'][$index]['expectedClients'] = self::_expectedClients(
                (int)($row['sessclients'] ?? 0),
                $assocCounts[(int)($row['id'] ?? 0)] ?? 0
            );
            unset($result['data'][$index]['_storedStarttime']);
            $result['data'][$index]['unclaimed'] = MulticastSession::isUnclaimed(
                ['starttime' => $row['_storedStarttime']] + $row,
                $now,
                $sleepSecs
            )
                ? MulticastSession::unclaimedNotice(
                    $siteNodeNames[(int)($row['nodeID'] ?? 0)] ?? ''
                )
                : '';
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode($result)
        );
    }
    /**
     * The client count a session expects.
     *
     * One rule for the grid and the session page, so they always agree: the
     * preset size when there is one, else the associated host rows.
     *
     * @param int $preset    The session's sessclients value.
     * @param int $assocRows The association rows for the session.
     *
     * @return int
     */
    private static function _expectedClients(int $preset, int $assocRows): int
    {
        return $preset > 0 ? $preset : $assocRows;
    }
    /**
     * Counts a session's client tasks by state.
     *
     * Pure, so a test can drive it with no database. A state that is not one
     * of the five (for example No Report) counts in the total only.
     *
     * @param array $stateIDs One task state id per client task.
     *
     * @return array queued, checkedin, running, complete, failed, canceled
     *               and total.
     */
    public static function multicastClientCounts(array $stateIDs)
    {
        $counts = [
            'queued' => 0,
            'checkedin' => 0,
            'running' => 0,
            'complete' => 0,
            'failed' => 0,
            'canceled' => 0,
            'total' => count($stateIDs)
        ];
        $map = [
            (int)TaskState::getQueuedState() => 'queued',
            (int)TaskState::getCheckedInState() => 'checkedin',
            (int)TaskState::getProgressState() => 'running',
            (int)TaskState::getCompleteState() => 'complete',
            (int)TaskState::getFailedState() => 'failed',
            (int)TaskState::getCancelledState() => 'canceled'
        ];
        foreach ($stateIDs as $stateID) {
            $key = $map[(int)$stateID] ?? null;
            if (null !== $key) {
                ++$counts[$key];
            }
        }
        return $counts;
    }
    /**
     * Get the client tasks of one multicast session.
     *
     * The session id arrives as "sessionid", not "id": on node=task the
     * constructor reads id as a Task id and 404s before this sub runs. The
     * "get" prefix makes Authorization resolve this to the task view
     * permission, like getActiveMulticastTasks(). The query count does not
     * depend on the number of clients.
     *
     * @return void
     */
    public function getMulticastSessionClients()
    {
        header('Content-type: application/json');
        $id = (int)filter_var(
            self::requestParam('sessionid', 0),
            FILTER_VALIDATE_INT
        );
        if ($id < 1) {
            $this->jsonSend(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(
                    [
                        'error' => _('A session id is required.'),
                        'title' => _('Session clients')
                    ]
                )
            );
        }
        // A session the user may not use reads as a missing one (#3414).
        $sessions = BootPin::mayUseSession($id)
            ? (array)Route::getList('multicastsession', ['id' => $id])
            : [];
        $session = reset($sessions);
        if (!$session) {
            $this->jsonSend(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                json_encode(
                    [
                        'error' => _('No such multicast session.'),
                        'title' => _('Session clients')
                    ]
                )
            );
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(self::_sessionPayload($id, $session))
        );
    }
    /**
     * Builds the session page's payload: details, counts, progress, clients.
     *
     * One builder for the first paint of multicastSession() and the JSON the
     * page then polls, so they cannot disagree. The query count does not
     * depend on the number of clients: one each for the association rows,
     * the tasks, the hosts, the states and the image, and one for the
     * hosts' network links when the user may see them.
     *
     * @param int    $id      The session id.
     * @param object $session The session row from Route::getList().
     *
     * @return array session, counts, progress and clients.
     */
    private static function _sessionPayload(int $id, $session): array
    {
        $assocTaskIDs = array_map(
            'intval',
            (array)Route::getIds(
                'multicastsessionassociation',
                ['msID' => $id],
                'taskID'
            )
        );
        // The tasks the session ever had (#2259). The association row is
        // deleted when a task is canceled, so a host canceled by Start Now or
        // by hand would vanish from the table. taskMulticastSessionID is never
        // cleared, so those hosts stay listed, as Canceled. The association
        // rows are still read, for a task made before the column existed and
        // for the Expected count below.
        $linkedTaskIDs = array_map(
            'intval',
            (array)Route::getIds(
                'task',
                ['multicastSessionID' => $id]
            )
        );
        $taskIDs = array_values(
            array_unique(array_merge($assocTaskIDs, $linkedTaskIDs))
        );
        // With no task id the query is not needed.
        $tasks = count($taskIDs) > 0
            ? (array)Route::getList('task', ['id' => $taskIDs])
            : [];
        $hostIDs = [];
        $uniqueStateIDs = [];
        foreach ($tasks as $task) {
            if ((int)$task->hostID > 0) {
                $hostIDs[(int)$task->hostID] = (int)$task->hostID;
            }
            $uniqueStateIDs[(int)$task->stateID] = (int)$task->stateID;
        }
        // The session's own state name rides on the same state query.
        $sessionStateID = (int)($session->stateID ?? 0);
        if ($sessionStateID > 0) {
            $uniqueStateIDs[$sessionStateID] = $sessionStateID;
        }
        // One query each for host names and state names and icons.
        $hostNames = [];
        if (count($hostIDs) > 0) {
            foreach ((array)Route::getList(
                'host',
                ['id' => array_values($hostIDs)]
            ) as $host) {
                $hostNames[(int)$host->id] = (string)$host->name;
            }
        }
        $states = [];
        if (count($uniqueStateIDs) > 0) {
            foreach ((array)Route::getList(
                'taskstate',
                ['id' => array_values($uniqueStateIDs)]
            ) as $state) {
                $states[(int)$state->id] = $state;
            }
        }
        // The image is named on the session card. One query, by its id.
        $imageID = (int)($session->image ?? 0);
        $imageName = '';
        if ($imageID > 0) {
            $images = (array)Route::getList('image', ['id' => $imageID]);
            $image = reset($images);
            $imageName = (string)($image->name ?? '');
        }
        // The rate each host had before its task in this session, in one
        // query for all the hosts (#2391).
        $hostByTask = [];
        foreach ($tasks as $task) {
            $hostByTask[(int)$task->id] = (int)$task->hostID;
        }
        $previousRates = HostImagingRate::previousRates($hostByTask);
        // Each host's switch and port (#2477, phase 3). Only a user who can
        // already see that data, on the host tab (host.view) or on Network
        // Topology (settings.view), gets it here. task.view is already
        // required by the page and the poll. One query, for the ids of the
        // host rows read, so a task whose host row is gone binds no id.
        $topology = HostNetworkNeighbor::canViewLinks();
        $links = $topology
            ? HostNetworkNeighborManager::sessionLinks(array_keys($hostNames))
            : [];
        // The FOS error report of each failed task, from Task Logs: the
        // newest error row, one query for all the failed tasks.
        $failedState = (int)TaskState::getFailedState();
        $failedTaskIDs = [];
        foreach ($tasks as $task) {
            if ((int)$task->stateID === $failedState) {
                $failedTaskIDs[] = (int)$task->id;
            }
        }
        $failReports = self::_failureReports($failedTaskIDs);
        // A host that updates its firmware first is in progress, but the
        // session still waits for it (#3147). Count and show it that way.
        $updating = array_flip(MulticastSession::updatingTaskIDs($taskIDs));
        $clients = [];
        $taskStateIDs = [];
        $progressRows = [];
        foreach ($tasks as $task) {
            $isUpdating = isset($updating[(int)$task->id]);
            $stateID = $isUpdating
                ? (int)TaskState::getCheckedInState()
                : (int)$task->stateID;
            $taskStateIDs[] = $stateID;
            $progressRows[] = [
                'stateID' => $stateID,
                'percent' => (string)$task->percent,
                'pct' => (int)$task->pct,
                'bpm' => (string)$task->bpm
            ];
            $hostID = (int)$task->hostID;
            $client = [
                'hostid' => $hostID,
                // A task with no host row shows the MAC it booted with.
                'hostname' => $hostNames[$hostID] ?? (string)($task->mac ?? ''),
                'state' => $isUpdating
                    ? _('Updating firmware')
                    : (string)($states[$stateID]->name ?? ''),
                'stateicon' => $isUpdating
                    ? 'microchip'
                    : (string)($states[$stateID]->icon ?? ''),
                // The state cell links to the failure report when true.
                'failed' => $stateID === $failedState,
                'failTime' => $failReports[(int)$task->id]['failTime'] ?? '',
                'failTime__display' => $failReports[(int)$task->id]['failTime__display'] ?? '',
                'failText' => $failReports[(int)$task->id]['failText'] ?? '',
                // Same fields, same names, as the Active Tasks progress cell.
                'percent' => (string)$task->percent,
                'pct' => (int)$task->pct,
                'bpm' => (string)$task->bpm,
                // The Speed column sorts on this: "500.00 MB" is slower
                // than "1.50 GB", which the bare numbers would invert.
                'bpmBytes' => Task::rateBytes((string)$task->bpm) ?? 0.0,
                'dataCopied' => (string)$task->dataCopied,
                'dataTotal' => (string)$task->dataTotal,
                // The host's rate before this task (#2391). Empty with no
                // earlier run. The bytes sort the column.
                'previousBpm' => isset($previousRates[(int)$task->id])
                    ? Task::formatRate($previousRates[(int)$task->id]['rate'])
                    : '',
                'previousBpmBytes' => $previousRates[(int)$task->id]['rate']
                    ?? 0.0,
                // A multicast rate is the session's, not the host's own.
                'previousMulticast' => !empty(
                    $previousRates[(int)$task->id]['multicast']
                )
            ];
            if ($topology) {
                // Every client carries all six keys, so the grid never
                // renders undefined: a client with no row (no host row, a
                // hostless task, no discovery yet, a failed read) gets the
                // "no row" values. The labels take the raw values.
                // linkSpeedMbps sorts the Link speed column, as bpmBytes
                // sorts Speed.
                $link = $links[$hostID] ?? null;
                $client += HostNetworkNeighbor::linkFields($link);
                if (null === $link) {
                    $client['linkSpeedMbps'] = 0;
                    $client['discovered'] = '';
                } else {
                    $client['linkSpeedMbps'] = (int)($link['speed'] ?? 0);
                    $client['discovered'] = (string)($link['date'] ?? '');
                }
            }
            $clients[] = $client;
        }
        // The discovery date in the viewer's zone (#2557), through the
        // helper the host Network Discovery tab uses: the same conversion,
        // and the same `discovered__unadjusted` flag on a pre-boundary value.
        if ($topology) {
            $clients = FOGManagerController::displayDates(
                $clients,
                'hostNetworkNeighbor',
                [['db' => 'hnnDate', 'dt' => 'discovered']]
            );
        }
        usort(
            $clients,
            function ($a, $b) {
                return strnatcasecmp($a['hostname'], $b['hostname']);
            }
        );
        // The hosts Retry incomplete hosts would offer (#2259). The same
        // method the retry itself uses, so the list and the retry cannot
        // disagree.
        $candidates = (new MulticastSession($id))->retryCandidates();
        // Route::getList() has already formatted starttime through
        // displayDates(). Pass its boundary marker to both card renders.
        $unadjustedStart = !empty($session->starttime__unadjusted);
        $unadjustedNote = FOGManagerController::unadjustedNote();
        // The raw association row count, as the grid uses, so the page and
        // the grid agree even when a row is duplicated.
        return [
            'session' => [
                'id' => $id,
                // A session started from a group deploy can have no name.
                // Fall back to its number, so the page title is never empty.
                'name' => '' !== trim((string)($session->name ?? ''))
                    ? (string)$session->name
                    : sprintf(_('Session %d'), $id),
                'expected' => self::_expectedClients(
                    (int)($session->sessclients ?? 0),
                    count($assocTaskIDs)
                ),
                'state' => (string)($states[$sessionStateID]->name ?? ''),
                // The badge color, so the page and its refresh agree.
                'stateclass' => self::_sessionStateClass($sessionStateID),
                // True while a cancel still means something.
                'active' => MulticastSession::isActive($sessionStateID),
                // True while udp-sender still holds for hosts, which is the
                // only time Start Now means something (#2258). The manager
                // sets transferstart when the sender's log says it began.
                'waiting' => MulticastSession::isWaiting(
                    $sessionStateID,
                    $session->transferstart ?? null
                ),
                'imageid' => $imageID,
                'imagename' => $imageName,
                // The viewer's date and time format (#3154), from displayDates().
                'starttime' => (string)($session->starttime__display ?? $session->starttime ?? '')
                    . ($unadjustedStart ? StorageEpoch::MARKER : ''),
                'starttimeNote' => $unadjustedStart ? $unadjustedNote : '',
                // Seconds, as stored.
                'maxwait' => (int)($session->maxwait ?? 0),
                'port' => (int)($session->port ?? 0),
                'interface' => (string)($session->interface ?? ''),
                'shutdown' => (int)($session->shutdown ?? 0),
                // True when the clients carry the switch and port fields.
                'topology' => $topology
            ],
            'counts' => self::multicastClientCounts($taskStateIDs),
            'progress' => self::multicastSessionProgress($progressRows),
            'clients' => $clients,
            // How many hosts can be retried, and who they are. The JS
            // enables the button from the count and fills the modal from the
            // rows, so both are as current as the table.
            'retryable' => count($candidates),
            'candidates' => $candidates,
            // The tooltip for a flagged discovery date, as complex() sends
            // it to a grid. Empty before the boundary.
            '_unadjustednote' => $unadjustedNote
        ];
    }
    /**
     * The newest Task Logs error report of each of the given tasks.
     *
     * One query for all of them. A task with no error row has no entry.
     *
     * @param int[] $taskIDs The failed tasks' ids.
     *
     * @return array task id => ['failTime' => string,
     *               'failTime__display' => string, 'failText' => string].
     */
    private static function _failureReports(array $taskIDs): array
    {
        $taskIDs = array_values(array_filter(array_map('intval', $taskIDs)));
        if (count($taskIDs) < 1) {
            return [];
        }
        $bind = [':type' => TaskLog::TYPE_ERROR];
        $marks = [];
        foreach ($taskIDs as $i => $taskID) {
            $marks[] = ':t' . $i;
            $bind[':t' . $i] = $taskID;
        }
        $result = self::$DB->query(
            'SELECT `taskID`,`createTime`,`logText` FROM `taskLog`'
            . ' WHERE `logType` = :type AND `taskID` IN ('
            . implode(',', $marks)
            . ') ORDER BY `id` ASC',
            [],
            $bind
        );
        if (false !== $result->error) {
            return [];
        }
        $result = $result->fetch(\PDO::FETCH_ASSOC, 'fetch_all');
        if (false !== $result->error) {
            return [];
        }
        // Ascending by id, so the newest row of a task overwrites the rest.
        $rows = [];
        foreach ((array)$result->get() as $row) {
            $rows[(int)$row['taskID']] = [
                'taskID' => (int)$row['taskID'],
                'failTime' => (string)$row['createTime'],
                'failText' => (string)$row['logText']
            ];
        }
        $rows = FOGManagerController::displayDates(
            $rows,
            'taskLog',
            [['db' => 'createTime', 'dt' => 'failTime']]
        );
        return $rows;
    }
    /**
     * The badge class for a multicast session's state.
     *
     * @param int $stateID The session's task state id.
     *
     * @return string
     */
    private static function _sessionStateClass(int $stateID): string
    {
        if ($stateID === (int)TaskState::getCompleteState()) {
            return 'bg-success';
        }
        if ($stateID === (int)TaskState::getFailedState()
            || $stateID === (int)TaskState::getCancelledState()
        ) {
            return 'bg-danger';
        }
        if ($stateID === (int)TaskState::getProgressState()) {
            return 'bg-primary';
        }
        return 'bg-secondary';
    }
    /**
     * A session's overall progress from its client tasks.
     *
     * Pure, so a test can drive it with no database. Every client receives
     * the one multicast stream, so the session is only as far along as its
     * slowest running client: the percent is the LOWEST among clients in
     * progress. It is 0 when none is running, and 100 once every client that
     * can still finish (not failed, not canceled) is complete. Failed and
     * canceled clients are left out of the percent and of the total.
     *
     * @param array $clients One row per client task: stateID, percent (text,
     *                       preferred), pct (number, the fallback) and bpm.
     *
     * @return array percent (int), complete (int), of (int) and bpm (the
     *               average rate of the running clients that report a
     *               unit, as text such as "13.11 GB", or null).
     */
    public static function multicastSessionProgress(array $clients)
    {
        $running = (int)TaskState::getProgressState();
        $complete = (int)TaskState::getCompleteState();
        $failed = (int)TaskState::getFailedState();
        $canceled = (int)TaskState::getCancelledState();
        $of = 0;
        $done = 0;
        $lowest = null;
        $bpmSum = 0.0;
        $bpmCount = 0;
        foreach ($clients as $client) {
            $stateID = (int)($client['stateID'] ?? 0);
            if ($stateID === $failed || $stateID === $canceled) {
                continue;
            }
            ++$of;
            if ($stateID === $complete) {
                ++$done;
                continue;
            }
            if ($stateID !== $running) {
                continue;
            }
            // The percent text wins, the number is the fallback: the same
            // order the progress bar uses.
            $text = trim((string)($client['percent'] ?? ''));
            $pct = '' !== $text ? (int)$text : (int)($client['pct'] ?? 0);
            $pct = max(0, min(100, $pct));
            $lowest = null === $lowest ? $pct : min($lowest, $pct);
            // Clients can report in different units (MB and GB), so the
            // average is taken in bytes (#2286). A rate with no unit is
            // left out: its size is unknown.
            $bytes = Task::rateBytes((string)($client['bpm'] ?? ''));
            if (null !== $bytes) {
                $bpmSum += $bytes;
                ++$bpmCount;
            }
        }
        $percent = ($of > 0 && $done === $of) ? 100 : (int)($lowest ?? 0);
        return [
            'percent' => $percent,
            'complete' => $done,
            'of' => $of,
            'bpm' => $bpmCount > 0
                ? Task::formatRate($bpmSum / $bpmCount)
                : null
        ];
    }
    /**
     * Get the active snapin tasks
     *
     * @return void
     */
    public function getActiveSnapinTasks()
    {
        header('Content-type: application/json');
        parse_str(
            file_get_contents('php://input'),
            $pass_vars
        );

        $states = self::getQueuedStates();
        $states[] = self::getProgressState();
        $stateList = implode(
            ',',
            array_map('intval', (array)$states)
        );

        $where = "`snapinTasks`.`stState` IN ($stateList)"
            . Route::visibleSql('snapintask');
        // The total is a sprintf() template.
        $total = str_replace('%', '%%', $where);

        // Join snapins/hosts so the snapin and host NAMES are real, sortable
        // columns (the generic snapintask listing only exposes their IDs, so
        // sorting by "name" silently sorted by ID). Mirrors getActiveTasks().
        $joins = "LEFT OUTER JOIN `snapins`
            ON `snapinTasks`.`stSnapinID` = `snapins`.`sID`
            LEFT OUTER JOIN `snapinJobs`
            ON `snapinTasks`.`stJobID` = `snapinJobs`.`sjID`
            LEFT OUTER JOIN `hosts`
            ON `snapinJobs`.`sjHostID` = `hosts`.`hostID`
            LEFT OUTER JOIN `taskStates`
            ON `snapinTasks`.`stState` = `taskStates`.`tsID`";
        $snapinSqlStr = "SELECT `%s`
            FROM `%s`
            $joins
            %s
            %s
            %s";
        $snapinFilterStr = "SELECT COUNT(`%s`)
            FROM `%s`
            $joins
            %s";
        $snapinTotalStr = "SELECT COUNT(`%s`)
            FROM `%s`
            $joins
            WHERE $total";
        $columns = [
            ['db' => 'stID', 'dt' => 'id'],
            [
                'db' => 'stID',
                'dt' => 'DT_RowId',
                'formatter' => function ($d, $row) {
                    return 'row_' . $d;
                }
            ],
            ['db' => 'stSnapinID', 'dt' => 'snapinid'],
            ['db' => 'sName', 'dt' => 'snapinname'],
            ['db' => 'hostID', 'dt' => 'hostid'],
            ['db' => 'hostName', 'dt' => 'hostname'],
            ['db' => 'stCheckinDate', 'dt' => 'checkin'],
            ['db' => 'tsName', 'dt' => 'taskstatename'],
            ['db' => 'tsIcon', 'dt' => 'taskstateicon'],
        ];
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(
            FOGManagerController::complex(
                $pass_vars,
                'snapinTasks',
                'stID',
                $columns,
                $snapinSqlStr,
                $snapinFilterStr,
                $snapinTotalStr,
                $where
            )
        ));
    }
    /**
     * Get the scheduled tasks list.
     *
     * @return void
     */
    public function getScheduledTasks()
    {
        header('Content-type: application/json');
        Route::listemGrid('scheduledtask', ['isActive' => 1]);
        echo Route::getData();
    }
    /**
     * Get the scheduled deletions list.
     *
     * @return void
     */
    public function getScheduledDeleteQueues()
    {
        header('Content-type: application/json');
        parse_str(
            file_get_contents('php://input'),
            $pass_vars
        );

        Route::active('filedeletequeue');
        echo Route::getData();
    }
    /**
     * For canceling/forcing tasks.
     *
     * @return void
     */
    public function activePost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        self::$HookManager->processEvent(
            'TASK_ACTIVE_CANCEL'
        );
        $serverFault = false;
        try {
            self::requireCancelConfirm();
            $tasks = filter_input_array(
                INPUT_POST,
                [
                    'tasks' => [
                        'flags' => FILTER_REQUIRE_ARRAY
                    ]
                ]
            );
            $tasks = $tasks['tasks'];
            // Every id first: one out of scope refuses the request.
            Authorization::requirePageObjectScopeMass('task', (array)$tasks);
            if (!(new TaskManager())->cancel($tasks)) {
                $serverFault = true;
                throw new \Exception(_('The cancel did not finish. Try again.'));
            }
            $code = HTTPResponseCodes::HTTP_ACCEPTED;
            $hook = 'TASK_CANCEL_SUCCESS';
            $msg = json_encode(
                [
                    'msg' => _('Selected tasks canceled!'),
                    'title' => _('Task Cancel Success')
                ]
            );
        } catch (\Exception $e) {
            $code = $serverFault
                ? HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                : HTTPResponseCodes::HTTP_BAD_REQUEST;
            $hook = 'TASK_CANCEL_FAIL';
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Task Cancel Fail')
                ]
            );
        }
        $this->jsonHookResponse(
            [
                'hook' => &$hook,
                'code' => &$code,
                'msg' => &$msg,
                'serverFault' => &$serverFault
            ],
            $hook
        );
    }
    /**
     * Removes multicast sessions.
     *
     * @return void
     */
    public function activemulticastPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        self::$HookManager->processEvent(
            'TASK_ACTIVEMULTICAST_CANCEL'
        );
        $serverFault = false;
        try {
            self::requireCancelConfirm();
            $tasks = filter_input_array(
                INPUT_POST,
                [
                    'tasks' => [
                        'flags' => FILTER_REQUIRE_ARRAY
                    ]
                ]
            );
            $tasks = $tasks['tasks'];
            $mtasks = $tasks;
            Authorization::requirePageObjectScopeMass(
                'host',
                Route::rowHostIDs('multicastsession', (array)$mtasks)
            );
            $find = ['msID' => $mtasks];
            $tasks = Route::getIds(
                'multicastsessionassociation',
                $find,
                'taskID'
            );
            if (!(new TaskManager())->cancel($tasks)
                || !(new MulticastSessionManager())->cancel($mtasks)
            ) {
                $serverFault = true;
                throw new \Exception(_('The cancel did not finish. Try again.'));
            }
            $code = HTTPResponseCodes::HTTP_ACCEPTED;
            $hook = 'TASK_CANCEL_SUCCESS';
            $msg = json_encode(
                [
                    'msg' => _('Selected tasks canceled!'),
                    'title' => _('Task Cancel Success')
                ]
            );
        } catch (\Exception $e) {
            $code = $serverFault
                ? HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                : HTTPResponseCodes::HTTP_BAD_REQUEST;
            $hook = 'TASK_CANCEL_FAIL';
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Task Cancel Fail')
                ]
            );
        }
        $this->jsonHookResponse(
            [
                'hook' => &$hook,
                'code' => &$code,
                'msg' => &$msg,
                'serverFault' => &$serverFault
            ],
            $hook
        );
    }
    /**
     * Cancels and snapin taskings.
     *
     * @return void
     */
    public function activesnapinsPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        self::$HookManager->processEvent(
            'TASK_ACTIVESNAPIN_CANCEL'
        );
        $serverFault = false;
        try {
            self::requireCancelConfirm();
            $tasks = filter_input_array(
                INPUT_POST,
                [
                    'tasks' => [
                        'flags' => FILTER_REQUIRE_ARRAY
                    ]
                ]
            );
            $tasks = $tasks['tasks'];
            Authorization::requirePageObjectScopeMass(
                'host',
                Route::rowHostIDs('snapintask', (array)$tasks)
            );
            if (!(new SnapinTaskManager())->cancel($tasks)) {
                $serverFault = true;
                throw new \Exception(_('The cancel did not finish. Try again.'));
            }
            $code = HTTPResponseCodes::HTTP_ACCEPTED;
            $hook = 'TASK_CANCEL_SUCCESS';
            $msg = json_encode(
                [
                    'msg' => _('Selected tasks canceled!'),
                    'title' => _('Task Cancel Success')
                ]
            );
        } catch (\Exception $e) {
            $code = $serverFault
                ? HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                : HTTPResponseCodes::HTTP_BAD_REQUEST;
            $hook = 'TASK_CANCEL_FAIL';
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Task Cancel Fail')
                ]
            );
        }
        $this->jsonHookResponse(
            [
                'hook' => &$hook,
                'code' => &$code,
                'msg' => &$msg,
                'serverFault' => &$serverFault
            ],
            $hook
        );
    }
    /**
     * Canceled tasks for us.
     *
     * @return void
     */
    public function activescheduledPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        self::$HookManager->processEvent(
            'TASK_ACTIVESCHEDULED_CANCEL'
        );
        $serverFault = false;
        try {
            self::requireCancelConfirm();
            $tasks = filter_input_array(
                INPUT_POST,
                [
                    'tasks' => [
                        'flags' => FILTER_REQUIRE_ARRAY
                    ]
                ]
            );
            $tasks = $tasks['tasks'];
            Authorization::requirePageObjectScopeMass(
                'host',
                Route::rowHostIDs('scheduledtask', (array)$tasks)
            );
            (new ScheduledTaskManager())->cancel($tasks);
            $code = HTTPResponseCodes::HTTP_ACCEPTED;
            $hook = 'TASK_CANCEL_SUCCESS';
            $msg = json_encode(
                [
                    'msg' => _('Selected tasks canceled!'),
                    'title' => _('Task Cancel Success')
                ]
            );
        } catch (\Exception $e) {
            $code = HTTPResponseCodes::HTTP_BAD_REQUEST;
            $hook = 'TASK_CANCEL_FAIL';
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Task Cancel Fail')
                ]
            );
        }
        $this->jsonHookResponse(
            [
                'hook' => &$hook,
                'code' => &$code,
                'msg' => &$msg,
                'serverFault' => &$serverFault
            ],
            $hook
        );
    }
    /**
     * Canceled scheduled path deletions.
     *
     * @return void
     */
    public function activescheduleddelsPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        self::$HookManager->processEvent(
            'QUEUED_DELETION_CANCEL'
        );
        $serverFault = false;
        try {
            self::requireCancelConfirm();
            $tasks = filter_input_array(
                INPUT_POST,
                [
                    'tasks' => [
                        'flags' => FILTER_REQUIRE_ARRAY
                    ]
                ]
            );
            $tasks = $tasks['tasks'];
            (new FileDeleteQueueManager())->cancel($tasks);
            $code = HTTPResponseCodes::HTTP_ACCEPTED;
            $hook = 'QUEUED_DELETION_CANCEL_SUCCESS';
            $msg = json_encode(
                [
                    'msg' => _('Selected tasks canceled!'),
                    'title' => _('Queue Deletion Cancel Success')
                ]
            );
        } catch (\Exception $e) {
            $code = HTTPResponseCodes::HTTP_BAD_REQUEST;
            $hook = 'QUEUED_DELETION_CANCEL_FAIL';
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Queue Deletion Cancel Fail')
                ]
            );
        }
        $this->jsonHookResponse(
            [
                'hook' => &$hook,
                'code' => &$code,
                'msg' => &$msg,
                'serverFault' => &$serverFault
            ],
            $hook
        );
    }
}
