<?php
/**
 * The Firmware page: approve or exclude firmware releases (#2457, phase 3).
 *
 * PHP version 7.4+
 *
 * @category FirmwareManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Net\FirmwareCache;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\RouteQuery;
use FOG\Util\FirmwareApproval;

/**
 * The Firmware page.
 *
 * Lists the firmware releases that the Firmware Update task was offered, and
 * the decisions an administrator made. The page is not a core API class: no
 * REST route reads or writes a decision or an offer.
 *
 * It lists the union of two sets: each distinct (GUIDs, version) in
 * firmwareOffer, and each decision group in firmwareDecision with no offer
 * row left. Approve, Exclude and Clear work on both. The permission is
 * `host.view` to read the page and `firmware.approve` to approve, exclude or
 * clear (Authorization::SUB_OVERRIDES). The page never trusts posted GUIDs or
 * CAB names: a post names a group by its key, and the server reads the group
 * back from the tables.
 *
 * @category FirmwareManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FirmwareManagement extends FOGPage
{
    /**
     * The node this page answers for.
     *
     * @var string
     */
    public $node = 'firmware';
    /**
     * Initializes the page.
     */
    public function __construct()
    {
        $this->name = _('Firmware');
        parent::__construct($this->name);
    }
    /**
     * Presents the release list.
     *
     * @param mixed ...$args unused, present for signature compatibility
     *
     * @return void
     */
    public function index(...$args)
    {
        $this->title = _('Firmware Releases');
        $this->headerData = [
            _('Device'),
            _('Vendor'),
            _('Plugin'),
            _('Version'),
            _('CAB'),
            _('Hosts'),
            _('State'),
            _('Decided by'),
            _('Decided on')
        ];
        $this->attributes = [[], [], [], [], [], [], [], [], []];
        $buttons = '';
        if (self::mayPost('firmware', 'clear')) {
            $buttons .= self::makeButton(
                'firmware-clear',
                _('Clear selected'),
                'btn btn-danger float-start'
            );
        }
        $decide = [];
        if (self::mayPost('firmware', 'approve')) {
            $decide[] = ['id' => 'firmware-approve', 'text' => _('Approve selected')];
        }
        if (self::mayPost('firmware', 'exclude')) {
            $decide[] = ['id' => 'firmware-exclude', 'text' => _('Exclude selected')];
        }
        $buttons .= self::makeActionGroup($decide, 'left');
        if (self::mayPost('firmware', 'fetchapproved')) {
            $buttons .= self::makeButton(
                'firmware-fetch-approved',
                _('Fetch approved firmware'),
                'btn btn-primary float-end'
            );
        }
        echo self::makeFormTag(
            '',
            'firmware-form',
            $this->formAction,
            'post',
            'application/x-www-form-urlencoded',
            true
        );
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . $this->title . '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<div id="firmware-readiness" aria-live="polite"></div>';
        echo '<p>'
            . _(
                'Approving a release lets the Firmware Update task flash it. '
                . 'Excluding a release stops every host from flashing it.'
            )
            . '</p>';
        $this->render(12, 'dataTable', $buttons, 'display table table-bordered table-striped', false);
        echo '</div>';
        echo '</div>';
        echo '</form>';
        // The Host devices card: one row per host, and one row per host device
        // and offered release. It sits outside the release form: it has no
        // actions. The checkbox acts on both tables.
        $tabData = [
            [
                'name' => _('By host'),
                'id' => 'firmware-tab-by-host',
                'generator' => function () {
                    $this->_byHostTable();
                }
            ],
            [
                'name' => _('All devices'),
                'id' => 'firmware-tab-devices',
                'generator' => function () {
                    $this->_devicesTable();
                }
            ],
            [
                'name' => _('Update history'),
                'id' => 'firmware-tab-history',
                'generator' => function () {
                    $this->_historyTable();
                }
            ]
        ];
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . _('Host devices') . '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<div class="form-check mb-2">';
        echo '<input type="checkbox" class="form-check-input" '
            . 'id="firmware-offered-only"/>';
        echo '<label class="form-check-label" for="firmware-offered-only">'
            . _('Update offered only') . '</label>';
        echo '</div>';
        echo '<p>' . \Initiator::e(\FOG\Util\FirmwareDiscovery::cachedCatalogLabel()) . '</p>';
        echo self::tabFields($tabData, false);
        echo '</div>';
        echo '</div>';
        // The devices of one host. The script fills the title and the body.
        echo self::makeModal(
            'firmware-by-host-modal',
            '<h4 class="modal-title" id="firmware-by-host-title"></h4>',
            '<div id="firmware-by-host-devices" class="table-responsive" '
            . 'aria-live="polite"></div>',
            self::makeButton(
                'firmware-by-host-close',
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
     * The By host table, and the texts its script shows.
     *
     * @return void
     */
    private function _byHostTable()
    {
        self::_hostTable(
            'firmware-by-host',
            [
                _('Host'),
                _('Manufacturer'),
                _('Model'),
                _('Hardware model'),
                _('BIOS vendor'),
                _('BIOS version'),
                _('BIOS date'),
                _('Devices'),
                _('Updates'),
                _('Reported'),
                _('Firmware policy')
            ],
            // Never shown: the search box and the Filter button find a host
            // by one of its devices through these.
            [
                _('Device'),
                _('Vendor'),
                _('Installed'),
                _('Offered')
            ]
        );
        echo '<span id="firmware-by-host-texts" class="d-none"'
            . self::dataAttributes([
                'devicesof' => _('Devices of %s'),
                'loading' => _('Loading...'),
                'failed' => _('The devices of this host could not be read.'),
                'none' => _('No firmware report'),
                'device' => _('Device'),
                'vendor' => _('Vendor'),
                'installed' => _('Installed'),
                'offered' => _('Offered'),
                'decision' => _('Decision'),
                'status' => _('Status'),
                'history' => _('Update history'),
                'reported' => _('Reported')
            ])
            . '></span>';
    }
    /**
     * The All devices table.
     *
     * @return void
     */
    private function _devicesTable()
    {
        self::_hostTable(
            'firmware-hosts',
            [
                _('Host'),
                _('Manufacturer'),
                _('Model'),
                _('Hardware model'),
                _('Device'),
                _('Vendor'),
                _('Installed'),
                _('Offered'),
                _('Decision'),
                _('Status'),
                _('Reported'),
                _('Firmware policy')
            ]
        );
    }
    /**
     * One table of the Host devices card. The script fills it.
     *
     * The fourth title is Hardware model, which is one of the shared asset
     * columns. The other asset columns come last, because
     * fogHostAssetColumns() adds them after the columns of the script.
     *
     * @param string $id         the table ID
     * @param array  $titles     the column titles
     * @param array  $searchOnly titles of columns that are never shown
     *
     * @return void
     */
    private static function _hostTable(string $id, array $titles, array $searchOnly = [])
    {
        $assetHeaders = self::hostAssetHeaders();
        $modelColumn = array_key_first($assetHeaders);
        echo '<table id="' . $id . '" class="display table table-bordered '
            . 'table-striped"><thead><tr>';
        foreach ($titles as $index => $title) {
            $asset = $index === 3
                ? ' data-host-asset-existing="' . \Initiator::e($modelColumn) . '"'
                : '';
            echo '<th' . $asset . '>' . \Initiator::e($title) . '</th>';
        }
        foreach ($searchOnly as $title) {
            echo '<th class="noVis">' . \Initiator::e($title) . '</th>';
        }
        // The Hardware model column is already part of the layout.
        foreach (array_slice($assetHeaders, 1, null, true) as $key => $label) {
            echo '<th data-host-asset="' . \Initiator::e($key) . '">'
                . \Initiator::e($label) . '</th>';
        }
        echo '</tr></thead><tbody></tbody></table>';
    }

    private function _historyTable(): void
    {
        $this->headerData = [
            _('Host'), _('Component'), _('Previous'), _('Target'), _('Checked'),
            _('Result'), _('Reason'), _('Observed'), _('Task'),
        ];
        $this->attributes = array_fill(0, count($this->headerData), []);
        $this->render(12, 'firmware-update-history');
    }

    public function getFirmwareHistory(): void
    {
        parse_str(file_get_contents('php://input'), $request);
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(\FOG\Util\FirmwareUpdateHistory::grid($request), JSON_UNESCAPED_UNICODE)
        );
    }
    /**
     * Serves the server-side By host grid.
     *
     * It lists the hosts inside the host site limit of the user, without the
     * temporary firmware hosts.
     *
     * @return void
     */
    public function getHostFirmwareList()
    {
        header('Content-type: application/json');
        $scope = RouteQuery::_requestScopeWhere('host', '`hosts`.`hostID`');
        parse_str(file_get_contents('php://input'), $request);
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(FirmwareApproval::hostGrid($scope, $request))
        );
    }
    /**
     * Serves the server-side Host devices grid and its existing unpaged read.
     *
     * Every row is inside the host site limit. A host outside the user's
     * sites never appears.
     *
     * @return void
     */
    public function getHostDeviceList()
    {
        header('Content-type: application/json');
        $scope = RouteQuery::_requestScopeWhere('host', '`hostFirmware`.`hfHostID`');
        parse_str(file_get_contents('php://input'), $request);
        $payload = $request === []
            ? ['data' => FirmwareApproval::hostDeviceRows($scope)]
            : FirmwareApproval::hostDeviceGrid($scope, $request);
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode($payload));
    }
    /**
     * Serves the grid rows as one JSON list.
     *
     * The Hosts count and the releases listed are inside the host site limit.
     *
     * @return void
     */
    public function getFirmwareList()
    {
        header('Content-type: application/json');
        $groups = FirmwareApproval::scopedGroups(
            RouteQuery::_requestScopeWhere(
                'host',
                '`firmwareOffer`.`foHostID`'
            )
        );
        $data = [];
        foreach ($groups as $group) {
            $data[] = [
                'key' => $group['key'],
                'name' => $group['name'],
                'vendor' => $group['vendor'],
                'plugin' => $group['plugin'],
                'version' => $group['version'],
                'cab' => $group['cab'],
                'hosts' => $group['hosts'],
                'state' => $group['state'],
                'user' => $group['user'],
                'date' => $group['date']
            ];
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode([
                'data' => $data,
                'readiness' => self::_readiness($groups),
                'offline' => FirmwareCache::isOffline(),
            ])
        );
    }

    /**
     * Shows the cache and the approved releases visible to the acting user.
     *
     * @param array $groups Firmware release groups in the user's scope
     *
     * @return string
     */
    private static function _readiness(array $groups): string
    {
        $cache = new FirmwareCache(FirmwareCache::storeDir());
        $summary = $cache->readiness();
        $age = $summary['age'];
        $metadata = [
            'missing' => _('The metadata pair is missing.'),
            'invalid' => _('The metadata pair is invalid.'),
            'available' => $age === null ? _('The metadata age is unknown.') : sprintf(
                _('Metadata cached on %s.'),
                self::formatTime('@' . (time() - $age), self::displayFormat('datetime'))
            ),
        ];
        $html = '<p>' . \Initiator::e(implode(' ', [
            $metadata[$summary['metadata']],
            sprintf(_('CAB files in the local cache: %d.'), $summary['count']),
            FirmwareCache::isOffline()
                ? _('Offline mode is on.')
                : _('Offline mode is off.')
        ])) . '</p>';
        $visible = array_fill_keys(array_column($groups, 'key'), true);
        $unavailable = [];
        foreach (FirmwareApproval::groups([], FirmwareApproval::fullDecisionRows()) as $decision) {
            if ($decision['state'] !== FirmwareApproval::APPROVED || !isset($visible[$decision['key']])) {
                continue;
            }
            $state = $cache->cabState($decision['cab'], $decision['sha256']);
            if ($state !== 'available') {
                $unavailable[] = '<li>' . \Initiator::e(sprintf(
                    $state === 'missing' ? _('%1$s %2$s (%3$s): missing CAB') : _('%1$s %2$s (%3$s): invalid CAB'),
                    $decision['name'],
                    $decision['version'],
                    $decision['cab']
                )) . '</li>';
            }
        }
        if ($unavailable !== []) {
            $html .= '<ul>' . implode('', $unavailable) . '</ul>';
        }
        return $html . '<p class="text-muted">' . \Initiator::e(
            _('Cache availability only. FOS verifies firmware signatures, compatibility, and applicable policy during a task.')
        ) . '</p>';
    }

    /**
     * Dispatch anchor for the POST-only cache preparation action.
     *
     * @return void
     */
    public function fetchapproved()
    {
        $this->_postOnlyAnswer();
    }

    /**
     * Downloads CABs identified by existing local approvals.
     *
     * @return void
     */
    public function fetchapprovedPost()
    {
        self::checkAuthAndCSRF();
        set_time_limit(0);
        // A long transfer must not hold the session lock: every other page of
        // this user would wait for it.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        header('Content-type: application/json');
        if (FirmwareCache::isOffline()) {
            $this->jsonSend(409, json_encode(['error' => _('Firmware offline mode is enabled.'), 'title' => _('Firmware')]));
        }
        $count = (new FirmwareCache(FirmwareCache::storeDir()))->fetchApproved(FirmwareApproval::fullDecisionRows());
        $incomplete = $count['failed'] + $count['offline'];
        $this->jsonSend(
            $incomplete === 0 ? 200 : 409,
            json_encode([
                $incomplete === 0 ? 'msg' : 'error' => sprintf(
                    _('Approved firmware: %1$d fetched, %2$d already cached, %3$d unavailable.'),
                    $count['fetched'],
                    $count['available'],
                    $incomplete
                ),
                'title' => _('Firmware'),
            ])
        );
    }
    /**
     * Dispatch anchor for sub=approve. A GET never does the work.
     *
     * @return void
     */
    public function approve()
    {
        $this->_postOnlyAnswer();
    }
    /**
     * Dispatch anchor for sub=exclude. A GET never does the work.
     *
     * @return void
     */
    public function exclude()
    {
        $this->_postOnlyAnswer();
    }
    /**
     * Dispatch anchor for sub=clear. A GET never does the work.
     *
     * @return void
     */
    public function clear()
    {
        $this->_postOnlyAnswer();
    }
    /**
     * Approves the selected releases.
     *
     * @return void
     */
    public function approvePost()
    {
        $this->_decide(FirmwareApproval::APPROVED);
    }
    /**
     * Excludes the selected releases.
     *
     * @return void
     */
    public function excludePost()
    {
        $this->_decide(FirmwareApproval::EXCLUDED);
    }
    /**
     * Clears the decisions of the selected releases.
     *
     * @return void
     */
    public function clearPost()
    {
        $this->_decide(FirmwareApproval::CLEARED);
    }
    /**
     * Answers a GET that reached a POST-only sub.
     *
     * @return void
     */
    private function _postOnlyAnswer()
    {
        header('Content-type: application/json');
        $this->jsonSend(
            HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
            json_encode(
                [
                    'error' => _('This endpoint only accepts POST.'),
                    'title' => _('Firmware')
                ]
            )
        );
    }
    /**
     * Writes one decision for each selected group, and one audit row each.
     *
     * The post names a group by its key. The group is read back from the
     * offer and decision tables, and the CAB name, the SHA-256 and the device
     * text are copied from it.
     *
     * @param string $state approved, excluded or cleared
     *
     * @return void
     */
    private function _decide($state)
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $keys = filter_input(
                INPUT_POST,
                'groups',
                FILTER_DEFAULT,
                FILTER_REQUIRE_ARRAY
            );
            if (!is_array($keys) || [] === $keys) {
                throw new \Exception(_('No release was selected'), 400);
            }
            $done = FirmwareApproval::apply(
                $state,
                $keys,
                (string)self::$FOGUser->get('name'),
                self::niceDate()->format('Y-m-d H:i:s')
            );
            if (0 === $done) {
                throw new \Exception(_('No selected release was found'), 404);
            }
            $code = HTTPResponseCodes::HTTP_SUCCESS;
            $msg = json_encode(
                [
                    'msg' => _('Firmware decisions saved.'),
                    'title' => _('Firmware')
                ]
            );
        } catch (\Exception $e) {
            $code = (int)$e->getCode();
            if ($code < 400 || $code > 599) {
                $code = HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
            }
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Firmware')
                ]
            );
        }
        $this->jsonSend($code, $msg);
    }
}
