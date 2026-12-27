<?php
/**
 * Boot PINs.
 *
 * PHP version 7.4+
 *
 * @category BootPinManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Items\BootPin;
use FOG\Managers\BootPinManager;
use FOG\Router\HTTPResponseCodes;

/**
 * Boot PINs.
 *
 * Its own node rather than a tab on the About/FOG Configuration page, so it
 * can sit in the sidebar's Imaging section with the other boot pages.
 *
 * The node is `bootpins`, plural, on purpose. FOGPage derives its manager
 * from the node name, and a node named `bootpin` would resolve to
 * BootPinManager, handing the generic deletemulti/export/import subs a path
 * onto the bootPins table.
 *
 * MOVING IT DOES NOT MOVE ITS GATE. Authorization::NODE_ALIASES maps
 * `bootpins` onto the `bootpin` permission node, and SUB_OVERRIDES['bootpin']
 * keeps the default page on task.task, which is what the old
 * `about&sub=bootpins` URL resolved to.
 *
 * @category BootPinManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class BootPinManagement extends FOGPage
{
    /**
     * The node this page answers for.
     *
     * @var string
     */
    public $node = 'bootpins';
    /**
     * Where the list script posts "Delete selected", which revokes.
     *
     * @var string
     */
    public $deleteSub = 'bootpinrevoke';
    /**
     * Initializes the Boot PINs page.
     *
     * @param string $name the name to construct with.
     */
    public function __construct($name = '')
    {
        $this->name = ('' !== trim((string)$name)) ? $name : _('Boot PINs');
        parent::__construct($this->name);
    }
    /**
     * The Boot PINs list: every PIN requested for a multicast session or an
     * image.
     *
     * Same shape as ApiTokenManagement::index(), for the same reasons: a
     * registerTable() grid fed by ajax, client-side paging, and a confirm
     * modal of its own for the revoke. It lists and revokes. A session PIN is
     * stored only as a hash and cannot be shown again. An active image PIN
     * with an encrypted copy can be shown again, to a holder of
     * bootpin.reveal (bootpinrevealPost()).
     *
     * It is index() so render() loads fog.bootpins.list.js for the node's
     * default page.
     *
     * @param mixed ...$args unused, present for signature compatibility
     *
     * @return void
     */
    public function index(...$args)
    {
        $this->title = _('Boot PINs');

        // The sub is gated on task.task by GLOBAL_SUB_OVERRIDES; this is the
        // same test again, for a page reached some other way.
        if (!Authorization::can('task.task')) {
            echo $this->_box(
                _('Boot PINs'),
                '<p>' . _('You do not have permission to view boot PINs.')
                . '</p>',
                ['color' => 'warning']
            );
            return;
        }

        $this->headerData = [
            _('Scope'),
            // The session or the image, by scope.
            _('Target'),
            _('Requested By'),
            _('Created'),
            _('Expires'),
            _('State'),
            // Unattended or Interactive for an image PIN (#2639); blank for
            // a session PIN, which always shows its join screen.
            _('Mode'),
            // Whether Reveal PIN applies, or why it does not.
            _('PIN')
        ];
        $this->attributes = [
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            []
        ];

        // Revoke is the destructive action, so it sits left and is danger.
        $buttons = self::makeButton(
            'deleteSelected',
            _('Revoke selected'),
            'btn btn-danger float-start'
        );

        // Reveal PIN (#2213) acts on the one selected PIN, below the rows
        // beside Revoke. It is the right-hand action, so it takes the
        // primary. The user needs bootpin.reveal, as the modal does; the JS
        // keeps it off until a PIN that can be shown is selected.
        if (Authorization::can('bootpin.reveal')) {
            $buttons .= self::makeButton(
                'bootpinReveal',
                _('Reveal PIN'),
                'btn btn-primary float-end',
                ' type="button" disabled="disabled" data-hint="'
                    . \Initiator::e(_('Select one PIN that can be revealed')) . '"'
            );
        }

        $modals = self::makeModal(
            'bootpinRevokeModal',
            _('Confirm revoke'),
            '<p>' . _('The PIN stops working at once.') . '</p>',
            self::makeButton(
                'closeBootPinRevokeModal',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'confirmBootPinRevoke',
                // One msgid: $.confirmDelete() fills {0} and {node}.
                _('Revoke {0} {node}'),
                'btn btn-outline-secondary float-end'
            ),
            '',
            'danger'
        );

        // Reveal PIN (#2213). The modal exists only for a user who holds
        // bootpin.reveal, as the button does: the server checks it again.
        if (Authorization::can('bootpin.reveal')) {
            $modals .= self::makeModal(
                'bootpinRevealModal',
                _('Boot PIN'),
                '<input type="text" class="form-control form-control-lg '
                . 'text-center" readonly id="bootpinRevealValue"/>',
                self::makeButton(
                    'closeBootPinRevealModal',
                    _('Done'),
                    'btn btn-outline-secondary float-start',
                    'data-bs-dismiss="modal"'
                ),
                '',
                'success'
            );
        }

        echo $this->_box(
            _('Boot PINs'),
            '<p>'
            . _('Every PIN requested for a multicast session or an image. '
                . 'A PIN is stored hashed, so a multicast session PIN '
                . 'cannot be shown again after it is requested. An image '
                . 'PIN can be shown again, by a user with the Reveal PIN '
                . 'permission, if the server kept a copy and the PIN is '
                . 'still active. Request a session PIN from Task '
                . 'Management, on the Active Multi-Cast Tasks tab, or an '
                . 'image PIN from the Boot PIN tab of an image.')
            . '</p>'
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
     * Dispatch anchor for sub=bootpinlist. See _postOnlyRefusal().
     *
     * A read, so it answers a GET with the same rows.
     *
     * @return void
     */
    public function bootpinlist()
    {
        $this->bootpinlistPost();
    }
    /**
     * Dispatch anchor for sub=bootpinrevoke. See _postOnlyRefusal().
     *
     * @return void
     */
    public function bootpinrevoke()
    {
        header('Content-type: application/json');
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
            [
                'error' => _('This endpoint only accepts POST.'),
                'title' => _('Boot PIN Failed')
            ]
        );
    }
    /**
     * The Boot PINs grid's rows, as DataTables JSON.
     *
     * @return void
     */
    public function bootpinlistPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');

        if (Authorization::refuses('task.task')) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to view boot '
                        . 'PINs.'),
                    'title' => _('Boot PIN Failed')
                ]
            );
        }

        $states = [
            'active' => _('Active'),
            'expired' => _('Expired'),
            'revoked' => _('Revoked')
        ];
        $rows = [];
        $mayReveal = Authorization::can('bootpin.reveal');
        foreach ((new BootPinManager())->listing() as $pin) {
            // Reveal PIN: a button only on an active image PIN that has a
            // copy, for a user who holds bootpin.reveal. An image PIN that
            // has no copy, or is no longer active, says so instead.
            $isImage = BootPin::SCOPE_IMAGE === $pin['scope'];
            $canReveal = $mayReveal
                && $isImage
                && 'active' === $pin['state']
                && $pin['hasSecret'];
            $rows[] = [
                'id' => $pin['id'],
                'scope' => 'session' === $pin['scope']
                    ? _('Multicast session')
                    : ('image' === $pin['scope'] ? _('Image') : $pin['scope']),
                // The grid escapes this text (fog.bootpins.list.js): a
                // session or an image name is typed by whoever made it.
                'target' => '' !== $pin['targetName']
                    ? $pin['targetName']
                    : sprintf(
                        'image' === $pin['scope']
                            ? _('(deleted image) #%d')
                            : _('(ended) #%d'),
                        $pin['targetID']
                    ),
                'requestedBy' => $pin['requestedBy'],
                // Storage zone in the table; shown in the viewer's zone,
                // the same time the request modal showed.
                'createdTime' => self::formatTime(
                    $pin['createdTime'],
                    'Y-m-d H:i:s'
                ),
                'expires' => self::formatTime($pin['expires'], 'Y-m-d H:i:s'),
                // The viewer's date and time format (#3154); the values
                // above stay the sortable machine strings.
                'createdTime__display' => self::formatTime(
                    $pin['createdTime'],
                    self::displayFormat('datetime')
                ),
                'expires__display' => self::formatTime(
                    $pin['expires'],
                    self::displayFormat('datetime')
                ),
                'state' => $states[$pin['state']],
                'mode' => $isImage
                    ? ($pin['unattended'] ? _('Unattended') : _('Interactive'))
                    : '',
                'canReveal' => $canReveal,
                // Whether the PIN can be shown, or the reason it cannot.
                'reveal' => $canReveal
                    ? _('Can be revealed')
                    : (($isImage
                        && ('active' !== $pin['state'] || !$pin['hasSecret']))
                        ? _('Not recoverable')
                        : '')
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
     * Revokes every selected boot PIN the acting user may see.
     *
     * Shaped as remitems[] so the shared $.deleteSelected can drive it, as
     * ApiTokenManagement::apitokendeletePost() is.
     *
     * @return void
     */
    public function bootpinrevokePost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');

        if (Authorization::refuses('task.task')) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to revoke boot '
                        . 'PINs.'),
                    'title' => _('Boot PIN Failed')
                ]
            );
        }

        $revoked = (new BootPinManager())->revokeMany(
            self::postedRemItems()
        );

        $this->_jsonExit(
            HTTPResponseCodes::HTTP_SUCCESS,
            [
                'msg' => sprintf(_('%d boot PIN(s) revoked.'), $revoked),
                'title' => _('Boot PINs Revoked')
            ]
        );
    }
    /**
     * Dispatch anchor for sub=bootpinreveal. See _postOnlyRefusal().
     *
     * @return void
     */
    public function bootpinreveal()
    {
        header('Content-type: application/json');
        $this->_jsonExit(
            HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
            [
                'error' => _('This endpoint only accepts POST.'),
                'title' => _('Boot PIN Failed')
            ]
        );
    }
    /**
     * Shows one image PIN again (Reveal PIN, #2213).
     *
     * The sub is gated on bootpin.reveal by GLOBAL_SUB_OVERRIDES; the same
     * test is made again here, then the PIN's own site scope (canSee(), the
     * test the list uses). BootPin::reveal() refuses a revoked, expired or
     * unrecoverable row and audits a success as bootpin.revealed. The PIN
     * travels in this answer only.
     *
     * @return void
     */
    public function bootpinrevealPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');

        if (Authorization::refuses('bootpin.reveal')) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to reveal boot '
                        . 'PINs.'),
                    'title' => _('Boot PIN Failed')
                ]
            );
        }

        try {
            // "pinid", not "id": the page constructor reads id as its own
            // object, as the image page does for imageid.
            $id = (int)filter_input(INPUT_POST, 'pinid', FILTER_VALIDATE_INT);
            if ($id < 1 || !(new BootPinManager())->canSee($id)) {
                throw new \Exception(
                    _('No such boot PIN.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            $pin = BootPin::reveal($id);
        } catch (\Exception $e) {
            $code = (int)$e->getCode();
            if ($code < 400 || $code > 599) {
                $code = HTTPResponseCodes::HTTP_BAD_REQUEST;
            }
            $this->_jsonExit(
                $code,
                [
                    'error' => $e->getMessage(),
                    'title' => _('Boot PIN Failed')
                ]
            );
        }

        $this->_jsonExit(
            HTTPResponseCodes::HTTP_SUCCESS,
            [
                'msg' => _('Boot PIN shown.'),
                'title' => _('Boot PIN'),
                'pin' => $pin
            ]
        );
    }
}
