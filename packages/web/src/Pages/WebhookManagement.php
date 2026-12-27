<?php
/**
 * Webhooks.
 *
 * PHP version 7.4+
 *
 * @category WebhookManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Exception\WebhookProblem;
use FOG\Items\WebhookEndpoint;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\RouteProblem;
use FOG\Webhook\Endpoints;

/**
 * Webhooks.
 *
 * Its own node rather than a tab on the About/FOG Configuration page, so it
 * can sit in the sidebar's API group beside API Documentation and API
 * Tokens.
 *
 * The node is `webhooks`, plural, on purpose: see ApiTokenManagement for
 * why a page node must not share a name with a registry node.
 *
 * MOVING IT DOES NOT MOVE ITS GATE. Authorization::NODE_ALIASES maps
 * `webhooks` onto the `webhook` permission node, which is what the old
 * `about&sub=webhooks` URL resolved to, so whoever could use it before
 * still can.
 *
 * @category WebhookManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class WebhookManagement extends FOGPage
{
    /**
     * The node this page answers for.
     *
     * @var string
     */
    public $node = 'webhooks';
    /**
     * Where the list script posts "Delete selected".
     *
     * @var string
     */
    public $deleteSub = 'webhookdelete';
    /**
     * Initializes the webhooks page.
     *
     * @param string $name the name to construct with.
     */
    public function __construct($name = '')
    {
        $this->name = ('' !== trim((string)$name)) ? $name : _('Webhooks');
        parent::__construct($this->name);
    }
    /**
     * The label of each data format: WebhookEndpoint::API_VERSIONS.
     *
     * @return array
     */
    private static function _dataFormats()
    {
        return [
            'v1' => _('API v1'),
            'v2' => _('API v2 (preview)')
        ];
    }
    /**
     * The form fields shared by the create modal and the General tab of the
     * edit page.
     *
     * One copy, so the two forms cannot drift apart. The ids carry the prefix.
     * No event ticked means every event: the server stores an empty list,
     * which the sender reads as all (Matcher).
     *
     * @param string $prefix The id prefix: webhook-create or webhook-edit.
     *
     * @return string
     */
    private static function _webhookFields($prefix)
    {
        $body = '<div class="row mb-3">'
            . self::makeLabel(
                'col-sm-3 col-form-label',
                $prefix . '-url',
                _('URL')
            )
            . '<div class="col-sm-9">'
            . self::makeInput(
                'form-control',
                'url',
                _('https://example.com/hook'),
                'url',
                $prefix . '-url',
                '',
                true,
                false,
                1,
                Endpoints::MAX_URL
            )
            . '</div></div>';
        $body .= '<div class="row mb-3">'
            . self::makeLabel(
                'col-sm-3 col-form-label',
                $prefix . '-name',
                _('Name')
            )
            . '<div class="col-sm-9">'
            . self::makeInput(
                'form-control',
                'name',
                _('what this endpoint is for'),
                'text',
                $prefix . '-name',
                '',
                false,
                false,
                0,
                Endpoints::MAX_NAME
            )
            . '</div></div>';
        $body .= '<div class="row mb-3">'
            . self::makeLabel(
                'col-sm-3 col-form-label',
                $prefix . '-events',
                _('Events')
            )
            . '<div class="col-sm-9" id="' . $prefix . '-events">';
        foreach (
            [
                'task.completed' => _('Task completed'),
                'task.failed' => _('Task failed'),
                'task.canceled' => _('Task canceled'),
                'host.created' => _('Host created'),
                'host.updated' => _('Host updated'),
                'host.deleted' => _('Host deleted'),
                'image.created' => _('Image created'),
                'image.updated' => _('Image updated'),
                'image.deleted' => _('Image deleted'),
                'snapin.created' => _('Snapin created'),
                'snapin.updated' => _('Snapin updated'),
                'snapin.deleted' => _('Snapin deleted')
            ] as $wire => $label
        ) {
            // The task ids stay as they were (event-completed); a new one
            // keeps its class so image.created and host.created differ.
            $id = $prefix . '-event-' . (
                0 === strpos($wire, 'task.')
                    ? substr($wire, 5)
                    : str_replace('.', '-', $wire)
            );
            $body .= '<div class="form-check">'
                . '<input class="form-check-input webhook-event" '
                . 'type="checkbox" value="' . $wire . '" id="' . $id . '"/>'
                . '<label class="form-check-label" for="' . $id . '">'
                . \Initiator::e($label) . '</label></div>';
        }
        $body .= '<small class="form-text text-muted">'
            . _('If none is ticked, every event is sent.')
            . '</small></div></div>';
        // The version of the body FOG sends (ADR 0051). The first is the
        // default.
        $body .= '<div class="row mb-3">'
            . self::makeLabel(
                'col-sm-3 col-form-label',
                $prefix . '-api-version',
                _('Data format')
            )
            . '<div class="col-sm-9">'
            . '<select class="form-select" name="apiVersion" id="'
            . $prefix . '-api-version">';
        foreach (self::_dataFormats() as $version => $label) {
            $body .= '<option value="' . $version . '"'
                . (WebhookEndpoint::API_VERSIONS[0] === $version ? ' selected' : '')
                . '>' . \Initiator::e($label) . '</option>';
        }
        $body .= '</select><small class="form-text text-muted">'
            . _('The field names in the data FOG sends. API v2 is a preview and can change.')
            . '</small></div></div>';
        $body .= '<div class="row mb-3"><div class="col-sm-9 offset-sm-3">'
            . '<div class="form-check">'
            . '<input class="form-check-input" type="checkbox" id="'
            . $prefix . '-enabled" checked/>'
            . '<label class="form-check-label" for="' . $prefix
            . '-enabled">' . _('Enabled') . '</label></div></div></div>';
        return $body;
    }
    /**
     * Outbound webhooks (ADR 0051 section 6).
     *
     * Same shape as ApiTokenManagement::index(): a registerTable() grid fed by ajax, with
     * client-side paging, because the number of endpoints is small. The page
     * and the REST routes share one service (Endpoints), so the rules are
     * written once. The grid lists the endpoints the viewer owns. A holder of
     * `*` sees all of them.
     *
     * The secret of an endpoint is shown once, in its own modal, when the
     * endpoint is created or its secret is rotated. It is not in the grid and
     * not in any other answer.
     *
     * Variadic to match FOGPage::index(...$args). It is index() so render()
     * loads this node's fog.webhooks.list.js.
     *
     * @param mixed ...$args unused, present for signature compatibility
     *
     * @return void
     */
    public function index(...$args)
    {
        $this->title = _('Webhooks');

        if (!Authorization::can('webhook.view')) {
            echo $this->_box(
                _('Webhooks'),
                '<p>' . _('You do not have permission to view webhooks.')
                . '</p>',
                ['color' => 'warning']
            );
            return;
        }

        $mayCreate = Authorization::can('webhook.create');
        $mayDelete = Authorization::can('webhook.delete');
        $mayEdit = Authorization::can('webhook.edit');

        $this->headerData = [
            _('Name'),
            _('URL'),
            _('Events'),
            _('Enabled'),
            _('Paused'),
            _('Consecutive Dead'),
            _('Data format')
        ];
        $this->attributes = [
            [],
            [],
            [],
            ['width' => 22],
            ['width' => 22],
            ['width' => 22],
            []
        ];

        // Destructive left, commit right, the primary is the rightmost.
        $buttons = '';
        if ($mayDelete) {
            $buttons .= self::makeButton(
                'deleteSelected',
                _('Delete selected'),
                'btn btn-danger float-start'
            );
        }
        if ($mayCreate) {
            $buttons .= self::makeButton(
                'webhookCreate',
                _('Create Webhook'),
                'btn btn-primary float-end'
            );
        }
        // A holder of webhook.view without webhook.edit has no edit page, so
        // the delivery log stays reachable here: read only, one endpoint,
        // below the rows (rule R2). A holder of webhook.edit gets the log as
        // the Deliveries tab of the edit page, so the button is not drawn for
        // them. The primary is the rightmost, so this one sits left of Create.
        if (!$mayEdit) {
            $buttons .= self::makeButton(
                'webhookViewDeliveries',
                _('View deliveries'),
                'btn btn-secondary float-end',
                ' type="button" disabled="disabled" data-hint="'
                    . \Initiator::e(_('Select one webhook')) . '"'
            );
        }

        $modals = '';
        if ($mayDelete) {
            // The confirm dialog $.deleteSelected opens before every delete,
            // named for this grid as the API token pane names its own.
            $modals .= self::makeModal(
                'webhookDeleteModal',
                _('Confirm delete'),
                '<p>' . _('The endpoint, its deliveries and their attempts '
                    . 'are deleted. This cannot be undone.') . '</p>',
                self::makeButton(
                    'closeWebhookDeleteModal',
                    _('Cancel'),
                    'btn btn-outline-secondary float-start',
                    'data-bs-dismiss="modal"'
                )
                . self::makeButton(
                    'confirmWebhookDelete',
                    // One msgid: $.confirmDelete() fills {0} and {node}.
                    _('Delete {0} {node}'),
                    'btn btn-outline-secondary float-end'
                ),
                '',
                'danger'
            );
        }
        if ($mayCreate) {
            $modals .= self::makeModal(
                'webhookCreateModal',
                _('Create a webhook'),
                '<p>'
                . _('FOG sends a signed message to this URL when a task '
                    . 'ends. The next window shows the signing secret once.')
                . '</p>'
                . self::_webhookFields('webhook-create'),
                self::makeButton(
                    'closeWebhookCreateModal',
                    _('Cancel'),
                    'btn btn-outline-secondary float-start',
                    'data-bs-dismiss="modal"'
                )
                . self::makeButton(
                    'confirmWebhookCreate',
                    _('Create'),
                    'btn btn-primary float-end'
                ),
                '',
                'primary'
            );
        }
        // The delivery log of one endpoint, read only, for a viewer without
        // webhook.edit. A holder of webhook.edit reads it as the Deliveries
        // tab of the edit page, with Redeliver selected under the rows.
        if (!$mayEdit) {
            $modals .= self::makeModal(
                'webhookDeliveriesModal',
                _('Deliveries'),
                self::_deliveriesTable(false),
                self::makeButton(
                    'closeWebhookDeliveriesModal',
                    _('Close'),
                    'btn btn-outline-secondary float-start',
                    'data-bs-dismiss="modal"'
                ),
                '',
                'default',
                'modal-xl'
            );
        }
        $modals .= self::_secretModal();

        // The texts the JS shows, so it carries no English.
        $texts = '<span id="webhook-texts" class="d-none"'
            . self::dataAttributes(
                self::_webhookTexts()
            )
            . '></span>';

        $lastRun = Endpoints::senderLastRun();
        echo $this->_box(
            _('Webhooks'),
            '<p>'
            . _('Endpoints that FOG sends a signed message to when a task '
                . 'completes, fails or is canceled. A secret is shown once, '
                . 'when it is made, and cannot be shown again.')
            . '</p><p>'
            . _('The sender last ran at:') . ' '
            . \Initiator::e(null === $lastRun ? _('unknown') : $lastRun)
            . '</p>'
            . $texts
            . $this->process(
                12,
                'dataTable',
                $buttons,
                'display table table-bordered table-striped'
            ),
            ['footer' => $modals]
        );
    }
    /**
     * The texts the page scripts show, so they carry no English.
     *
     * @return array
     */
    private static function _webhookTexts()
    {
        return [
            'paused' => _('Paused'),
            'webhook' => _('Webhook'),
            'webhookfailed' => _('Webhook Failed'),
            'timecol' => _('Time'),
            'statuscol' => _('Status'),
            'durationcol' => _('Duration (ms)'),
            'errorcol' => _('Error'),
            'responsecol' => _('Response'),
            'noattempts' => _('No attempts were made yet.'),
            'copied' => _('Secret copied.'),
            'copyfailed' => _('Select the secret and copy it by hand.'),
            'urlrequired' => _('Give the endpoint a URL.')
        ];
    }
    /**
     * The delivery log table of one endpoint.
     *
     * One copy for the read-only modal on the list and the Deliveries tab of
     * the edit page. With edit, a leading select column and a Last Response
     * column are drawn, matching the columns fog.webhooks.edit.js builds.
     *
     * @param bool $withEdit True for a viewer who holds webhook.edit.
     *
     * @return string
     */
    private static function _deliveriesTable($withEdit)
    {
        return '<table class="table table-bordered table-striped" '
            . 'id="webhookDeliveriesTable"><thead><tr>'
            // The select checkbox of "Redeliver selected": a row click opens
            // the attempts, so a row is picked at its first cell.
            . ($withEdit ? '<th></th>' : '')
            . '<th>' . _('Event') . '</th>'
            . '<th>' . _('Type') . '</th>'
            . '<th>' . _('State') . '</th>'
            . '<th>' . _('Attempts') . '</th>'
            . '<th>' . _('Next Attempt') . '</th>'
            . '<th>' . _('Last Status') . '</th>'
            . '<th>' . _('Last Duration (ms)') . '</th>'
            . ($withEdit ? '<th>' . _('Last Response') . '</th>' : '')
            . '</tr></thead><tbody></tbody></table>';
    }
    /**
     * The modal that shows a new or rotated signing secret.
     *
     * The secret lands here and nowhere else. It is its own modal so it has
     * to be dismissed, and dismissing clears it.
     *
     * @return string
     */
    private static function _secretModal()
    {
        return self::makeModal(
            'webhookSecretModal',
            _('Copy this secret now'),
            '<p>'
            . _('This is the only time the secret is shown. FOG stores it '
                . 'encrypted and cannot show it again.')
            . '</p>'
            . '<input type="text" class="form-control" readonly '
            . 'id="webhook-secret-value"/>',
            self::makeButton(
                'webhookCopySecret',
                _('Copy'),
                'btn btn-secondary float-start'
            )
            . self::makeButton(
                'closeWebhookSecret',
                _('Done'),
                'btn btn-primary float-end',
                'data-bs-dismiss="modal"'
            ),
            '',
            'success'
        );
    }
    /**
     * The edit page of one webhook (?node=webhooks&sub=edit&id=N).
     *
     * Tabs: General (the fields, Update and Test send), Secret (Rotate) and
     * Deliveries (the log, with Redeliver selected under the rows). It
     * replaces the row buttons the list used to carry (rule R2).
     *
     * Permissions are the ones the row buttons held. A GET of sub=edit
     * resolves to webhook.view like every edit page, so this method asks for
     * webhook.edit itself before it shows anything, and a viewer without it
     * learns nothing about the id. Every action posts to the same sub the
     * row button posted to (webhookedit, webhooktest, webhookrotate,
     * webhookredeliver), each of which keeps its own gate.
     *
     * @return void
     */
    public function edit()
    {
        global $id;
        $this->title = _('Webhooks');
        if (!Authorization::can('webhook.edit')) {
            echo $this->_box(
                _('Webhooks'),
                '<p>' . _('You do not have permission to edit webhooks.')
                . '</p>',
                ['color' => 'warning']
            );
            return;
        }
        $endpoint = Endpoints::find($id);
        if (null === $endpoint) {
            self::objectNotFound($this->node, $id);
            return;
        }
        $row = Endpoints::present($endpoint, true);
        $this->title = sprintf(
            '%s: %s %s: %d',
            _('Edit'),
            $row['name'],
            _('ID'),
            $row['id']
        );
        $tabData = [
            [
                'name' => _('General'),
                'id' => 'webhook-general',
                'generator' => function () use ($row) {
                    $this->_editGeneral($row);
                }
            ],
            [
                'name' => _('Secret'),
                'id' => 'webhook-secret',
                'generator' => function () {
                    $this->_editSecret();
                }
            ],
            [
                'name' => _('Deliveries'),
                'id' => 'webhook-deliveries',
                'generator' => function () {
                    $this->_editDeliveries();
                }
            ]
        ];
        // No model object: the tabs are drawn without the plugin tab hooks.
        echo self::tabFields($tabData, false);
        echo self::makeModal(
            'webhookRotateModal',
            _('Rotate the signing secret'),
            '<p>' . _('A new secret is made and shown once. The old '
                . 'secret keeps working for 24 hours, so the receiver can '
                . 'switch over.') . '</p>',
            self::makeButton(
                'closeWebhookRotateModal',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'confirmWebhookRotate',
                _('Rotate'),
                'btn btn-primary float-end'
            ),
            '',
            'primary'
        );
        echo self::_secretModal();
        echo '<span id="webhook-texts" class="d-none"'
            . self::dataAttributes(self::_webhookTexts())
            . '></span>';
    }
    /**
     * The General tab: the fields, Update, and Test send.
     *
     * The row the form is filled from rides in one data attribute, which the
     * script reads. The signing secret is not in it.
     *
     * @param array $row The endpoint as Endpoints::present() shapes it.
     *
     * @return void
     */
    private function _editGeneral(array $row)
    {
        $all = [] === $row['events']
            || in_array(Endpoints::WIRE_PREFIX, $row['events'], true);
        $fill = json_encode(
            [
                'url' => $row['url'],
                'name' => $row['name'],
                'enabled' => $row['enabled'],
                'eventList' => $all ? [] : $row['events'],
                'apiVersion' => $row['apiVersion']
            ]
        );
        echo '<div class="card" id="webhook-general-card" data-fill="'
            // Double encoding on: Initiator::e() leaves an entity in the
            // stored text alone, and the browser would decode it.
            . htmlspecialchars($fill, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '">';
        echo '<div class="card-body">';
        echo self::_webhookFields('webhook-edit');
        // Resume is offered only for a paused endpoint.
        echo '<div class="row mb-3' . ($row['paused'] > 0 ? '' : ' d-none')
            . '" id="webhook-edit-resume-row">'
            . '<div class="col-sm-9 offset-sm-3"><div class="form-check">'
            . '<input class="form-check-input" type="checkbox" '
            . 'id="webhook-edit-resume"/>'
            . '<label class="form-check-label" for="webhook-edit-resume">'
            . _('Resume this paused endpoint') . '</label></div>'
            . '<small class="form-text text-muted">'
            . _('The sender paused it after many failed deliveries. '
                . 'Resuming sets the count to 0.')
            . '</small></div></div>';
        echo '</div>';
        echo '<div class="card-footer">';
        // Bare float-end siblings in a block container: the first emitted
        // lands rightmost, so the primary comes first.
        echo self::makeButton(
            'webhook-edit-update',
            _('Update'),
            'btn btn-primary float-end'
        );
        echo self::makeButton(
            'webhook-edit-test',
            _('Test send'),
            'btn btn-secondary float-end'
        );
        echo '</div>';
        echo '</div>';
    }
    /**
     * The Secret tab: what rotating does, and the Rotate button.
     *
     * @return void
     */
    private function _editSecret()
    {
        echo '<div class="card">';
        echo '<div class="card-body"><p>'
            . _('The signing secret is shown once, when the webhook is made '
                . 'or its secret is rotated. FOG stores it encrypted and '
                . 'cannot show it again.')
            . '</p><p>'
            . _('Rotating makes a new secret. The old secret keeps working '
                . 'for 24 hours, so the receiver can switch over.')
            . '</p></div>';
        echo '<div class="card-footer">'
            . self::makeButton(
                'webhook-rotate',
                _('Rotate secret'),
                // A different operation, as Reset token is: warning, not the
                // primary.
                'btn btn-warning float-end'
            )
            . '</div>';
        echo '</div>';
    }
    /**
     * The Deliveries tab: the log, with Redeliver selected under the rows.
     *
     * @return void
     */
    private function _editDeliveries()
    {
        echo '<div class="card">';
        echo '<div class="card-body">'
            . self::_deliveriesTable(true)
            // Below the rows (rule R2). The script keeps it off until a dead
            // or delivered delivery is selected.
            . '<div class="clearfix mt-2">'
            . self::makeButton(
                'webhookRedeliverSelected',
                _('Redeliver selected'),
                'btn btn-primary float-end',
                ' type="button" disabled="disabled"'
            )
            . '</div></div>';
        echo '</div>';
    }
    /**
     * Answers a webhook refusal as the JSON the grid's toast reads.
     *
     * @param \Exception $e The refusal.
     *
     * @return never
     */
    private function _webhookFail(\Exception $e)
    {
        $message = $e->getMessage();
        $status = $e instanceof WebhookProblem ? (int)$e->status : 500;
        if ($e instanceof RouteProblem) {
            // Another request has the webhook: 503 server.busy.
            $status = (int)$e->getCode();
            $message = $e->text();
        }
        if ($status < 400 || $status > 599) {
            $status = HTTPResponseCodes::HTTP_BAD_REQUEST;
        }
        $this->_jsonExit(
            $status,
            [
                'error' => $message,
                'title' => _('Webhook Failed')
            ]
        );
    }
    /**
     * Refuses a webhook sub that needs a permission the viewer lacks.
     *
     * @param string $permission The permission, such as webhook.edit.
     *
     * @return void
     */
    private function _webhookRequire($permission)
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        if (Authorization::refuses($permission)) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to do this to '
                        . 'webhooks.'),
                    'title' => _('Webhook Failed')
                ]
            );
        }
    }
    /**
     * The endpoint id of a webhook request. "webhookid", not "id": the page
     * constructor reads id as its own object.
     *
     * @return int
     */
    private static function _webhookID()
    {
        return (int)filter_input(INPUT_POST, 'webhookid', FILTER_VALIDATE_INT);
    }
    /**
     * The endpoint fields of a create or an edit request.
     *
     * Only a field that was sent is put in the body, so an edit changes only
     * what the form carried.
     *
     * @return array
     */
    private static function _webhookBody()
    {
        $body = [];
        foreach (['url', 'name', 'apiVersion'] as $field) {
            $value = filter_input(INPUT_POST, $field);
            if (null !== $value && false !== $value) {
                $body[$field] = $value;
            }
        }
        $events = filter_input_array(
            INPUT_POST,
            ['events' => ['flags' => FILTER_REQUIRE_ARRAY]]
        );
        if (is_array($events['events'] ?? null)) {
            $body['events'] = array_values($events['events']);
        } elseif (null !== filter_input(INPUT_POST, 'eventsSent')) {
            // A form with no event ticked posts no events[] at all. It sends
            // eventsSent, so "none ticked" reads as an empty list (all).
            $body['events'] = [];
        }
        $enabled = filter_input(INPUT_POST, 'enabled');
        if (null !== $enabled && false !== $enabled) {
            $body['enabled'] = $enabled;
        }
        return $body;
    }
    /**
     * Refuses a GET on a webhook endpoint that only acts on POST.
     *
     * @return void
     */
    private function _webhookPostOnly()
    {
        header('Content-type: application/json');
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
            [
                'error' => _('This endpoint only accepts POST.'),
                'title' => _('Webhook Failed')
            ]
        );
    }
    /**
     * Dispatch anchor for sub=webhooklist. A read, so a GET gets the rows.
     *
     * @return void
     */
    public function webhooklist()
    {
        $this->webhooklistPost();
    }
    /**
     * Dispatch anchor for sub=webhookdeliveries. A read, as webhooklist().
     *
     * @return void
     */
    public function webhookdeliveries()
    {
        $this->webhookdeliveriesPost();
    }
    /**
     * Dispatch anchor for sub=webhookcreate. See _postOnlyRefusal().
     *
     * @return void
     */
    public function webhookcreate()
    {
        $this->_webhookPostOnly();
    }
    /**
     * Dispatch anchor for sub=webhookedit. See _postOnlyRefusal().
     *
     * @return void
     */
    public function webhookedit()
    {
        $this->_webhookPostOnly();
    }
    /**
     * Dispatch anchor for sub=webhookrotate. See _postOnlyRefusal().
     *
     * @return void
     */
    public function webhookrotate()
    {
        $this->_webhookPostOnly();
    }
    /**
     * Dispatch anchor for sub=webhooktest. See _postOnlyRefusal().
     *
     * @return void
     */
    public function webhooktest()
    {
        $this->_webhookPostOnly();
    }
    /**
     * Dispatch anchor for sub=webhookredeliver. See _postOnlyRefusal().
     *
     * @return void
     */
    public function webhookredeliver()
    {
        $this->_webhookPostOnly();
    }
    /**
     * Dispatch anchor for sub=webhookdelete. See _postOnlyRefusal().
     *
     * @return void
     */
    public function webhookdelete()
    {
        $this->_webhookPostOnly();
    }
    /**
     * The grid's rows, as DataTables JSON.
     *
     * @return void
     */
    public function webhooklistPost()
    {
        $this->_webhookRequire('webhook.view');
        $mayEdit = Authorization::can('webhook.edit');
        list($found) = Endpoints::rows(0, Endpoints::MAX_PAGE, true);
        $formats = self::_dataFormats();
        $rows = [];
        foreach ($found as $endpoint) {
            $all = [] === $endpoint['events']
                || in_array(Endpoints::WIRE_PREFIX, $endpoint['events'], true);
            $rows[] = [
                'id' => $endpoint['id'],
                'name' => $endpoint['name'],
                'url' => $endpoint['url'],
                // The grid escapes both: the viewer did not type them.
                'events' => $all
                    ? _('All events')
                    : implode(', ', $endpoint['events']),
                'enabled' => $endpoint['enabled'],
                'paused' => $endpoint['paused'],
                'deadCount' => $endpoint['deadCount'],
                'apiVersion' => $formats[$endpoint['apiVersion']] ?? $endpoint['apiVersion'],
                'canEdit' => $mayEdit
            ];
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'draw' => (int)filter_input(INPUT_POST, 'draw') ?: 0,
                    'recordsTotal' => count($rows),
                    'recordsFiltered' => count($rows),
                    'data' => $rows
                ]
            )
        );
    }
    /**
     * The deliveries of one endpoint, as DataTables JSON.
     *
     * The response snippet is in a row only for a viewer who holds
     * webhook.edit: Endpoints::deliveries() decides.
     *
     * @return void
     */
    public function webhookdeliveriesPost()
    {
        $this->_webhookRequire('webhook.view');
        try {
            list($rows) = Endpoints::deliveries(
                self::_webhookID(),
                0,
                Endpoints::MAX_PAGE
            );
        } catch (\Exception $e) {
            $this->_webhookFail($e);
        }
        $this->jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'draw' => (int)filter_input(INPUT_POST, 'draw') ?: 0,
                    'recordsTotal' => count($rows),
                    'recordsFiltered' => count($rows),
                    'data' => $rows,
                    'canRedeliver' => Authorization::can('webhook.edit')
                ]
            )
        );
    }
    /**
     * Creates an endpoint and returns its secret once.
     *
     * @return void
     */
    public function webhookcreatePost()
    {
        $this->_webhookRequire('webhook.create');
        try {
            list($endpoint, $secret) = Endpoints::create(self::_webhookBody(), true);
        } catch (\Exception $e) {
            $this->_webhookFail($e);
        }
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_CREATED,
            [
                'msg' => _('Webhook created.'),
                'title' => _('Webhook Created'),
                'id' => (int)$endpoint->get('id'),
                'secret' => $secret
            ]
        );
    }
    /**
     * Edits an endpoint. "resume" puts a paused endpoint back to work.
     *
     * @return void
     */
    public function webhookeditPost()
    {
        $this->_webhookRequire('webhook.edit');
        $body = self::_webhookBody();
        if ('1' === (string)filter_input(INPUT_POST, 'resume')) {
            $body['paused'] = 0;
        }
        try {
            Endpoints::update(self::_webhookID(), $body, true);
        } catch (\Exception $e) {
            $this->_webhookFail($e);
        }
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_SUCCESS,
            [
                'msg' => _('Webhook updated.'),
                'title' => _('Webhook Updated')
            ]
        );
    }
    /**
     * Rotates the secret of an endpoint and returns the new one once.
     *
     * @return void
     */
    public function webhookrotatePost()
    {
        $this->_webhookRequire('webhook.edit');
        try {
            list(, $secret) = Endpoints::rotate(self::_webhookID());
        } catch (\Exception $e) {
            $this->_webhookFail($e);
        }
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_SUCCESS,
            [
                'msg' => _('The secret was rotated. The old one works for 24 hours.'),
                'title' => _('Webhook Secret Rotated'),
                'secret' => $secret
            ]
        );
    }
    /**
     * Queues one test delivery for one endpoint.
     *
     * @return void
     */
    public function webhooktestPost()
    {
        $this->_webhookRequire('webhook.edit');
        try {
            Endpoints::testSend(self::_webhookID());
        } catch (\Exception $e) {
            $this->_webhookFail($e);
        }
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_ACCEPTED,
            [
                'msg' => _('A test message is queued. The sender sends it on its next pass.'),
                'title' => _('Webhook Test Queued')
            ]
        );
    }
    /**
     * Sends dead or delivered deliveries again.
     *
     * "Redeliver selected" posts remitems[] (the delivery ids) with the
     * webhookid of the log it was selected in, and every id has to be one of
     * that endpoint's: another endpoint's id answers 404 and changes nothing.
     * A single "deliveryid" is still accepted.
     *
     * @return void
     */
    public function webhookredeliverPost()
    {
        $this->_webhookRequire('webhook.edit');
        $many = self::postedRemItems();
        $count = 1;
        try {
            if ([] !== $many) {
                $count = Endpoints::redeliverMany($many, self::_webhookID());
            } else {
                Endpoints::redeliver(
                    (int)filter_input(
                        INPUT_POST,
                        'deliveryid',
                        FILTER_VALIDATE_INT
                    )
                );
            }
        } catch (\Exception $e) {
            $this->_webhookFail($e);
        }
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_ACCEPTED,
            [
                'msg' => sprintf(
                    ngettext(
                        'The delivery is queued again.',
                        '%d deliveries are queued again.',
                        $count
                    ),
                    $count
                ),
                'title' => _('Webhook Delivery Queued')
            ]
        );
    }
    /**
     * Deletes every selected endpoint the viewer may see.
     *
     * Shaped as remitems[] so the shared $.deleteSelected can drive it.
     *
     * @return void
     */
    public function webhookdeletePost()
    {
        $this->_webhookRequire('webhook.delete');
        $deleted = 0;
        foreach (self::postedRemItems() as $id) {
            try {
                Endpoints::delete($id);
                ++$deleted;
            } catch (WebhookProblem $e) {
                // Not found or not the viewer's: skipped, as a miss is.
                continue;
            }
        }
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_SUCCESS,
            [
                'msg' => sprintf(
                    ngettext(
                        '%d webhook deleted.',
                        '%d webhooks deleted.',
                        $deleted
                    ),
                    $deleted
                ),
                'title' => _('Webhooks Deleted')
            ]
        );
    }
}
