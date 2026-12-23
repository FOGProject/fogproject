<?php
/**
 * API Tokens.
 *
 * PHP version 7.4+
 *
 * @category ApiTokenManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Items\APIToken;
use FOG\Items\User;
use FOG\Managers\APITokenManager;
use FOG\Managers\UserManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Util\TokenIssueForm;

/**
 * API Tokens.
 *
 * Its own node rather than a tab on the About/FOG Configuration page, so it
 * can sit in the sidebar's API group beside API Documentation and Webhooks.
 *
 * The node is `apitokens`, plural, on purpose. FOGPage derives its manager
 * from the node name, and a node named `apitoken` would resolve to
 * APITokenManager, handing the generic deletemulti/export/import subs a
 * path onto the apiTokens table that skips visibleToken() scoping.
 *
 * MOVING IT DOES NOT MOVE ITS GATE. Authorization::NODE_ALIASES maps
 * `apitokens` onto the `apitoken` permission node, which is what the old
 * `about&sub=apitokens` URL resolved to, so whoever could use it before
 * still can.
 *
 * @category ApiTokenManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ApiTokenManagement extends FOGPage
{
    /**
     * The node this page answers for.
     *
     * @var string
     */
    public $node = 'apitokens';
    /**
     * Where the list script posts "Delete selected".
     *
     * @var string
     */
    public $deleteSub = 'apitokendelete';
    /**
     * Initializes the API tokens page.
     *
     * @param string $name the name to construct with.
     */
    public function __construct($name = '')
    {
        $this->name = ('' !== trim((string)$name)) ? $name : _('API Tokens');
        parent::__construct($this->name);
    }
    /**
     * The estate-wide API token inventory.
     *
     * The per-user API tab answers "what does this user have". This answers
     * the question that actually drives revocation: "what credentials exist
     * on this server, and which has nothing touched in months". Without it
     * that is only answerable by opening every user in turn, which is why
     * atLastUsed was worth recording in the first place.
     *
     * Sits in the sidebar's API group, with API Documentation and
     * Webhooks.
     *
     * A REAL GRID, not a hand-built table. The first cut of this rendered
     * its own <table> with no sorting, no search and no paging, which is
     * not what any other list in FOG looks like and stops being usable at
     * about thirty rows. It now goes through process() like every other
     * list page, so selection, the delete/enable bulk actions and the
     * Refresh button are the shared ones rather than a second
     * implementation of them.
     *
     * It is fed by ajax (apitokenlistPost) rather than rendered inline,
     * because registerTable()'s standard Refresh button calls
     * dt.ajax.reload() -- a DOM-sourced table would render fine and then
     * throw on the button every other list page has.
     *
     * CLIENT-SIDE processing, unlike the top-level lists. Those are
     * serverSide because a host list is tens of thousands of rows; the
     * number of API tokens on a server is bounded by how many people have
     * clicked Issue, so paginating it on the server would be a second copy
     * of DataTables' search and order logic bought for nothing.
     *
     * WHAT IT CANNOT DO, because people will ask: show a token. The table
     * holds hashes. This is inventory and revocation, never recovery.
     *
     * Variadic to match FOGPage::index(...$args). It is index() so render()
     * loads this node's fog.apitokens.list.js.
     *
     * @param mixed ...$args unused, present for signature compatibility
     *
     * @return void
     */
    public function index(...$args)
    {
        $this->title = _('API Tokens');

        if (!Authorization::can('apitoken.view')) {
            echo $this->_box(
                _('API Tokens'),
                '<p>' . _('You do not have permission to view API tokens.')
                . '</p>',
                ['color' => 'warning']
            );
            return;
        }

        $mayEdit = Authorization::can('apitoken.edit');
        $mayDelete = Authorization::can('apitoken.delete');
        $mayCreate = Authorization::can('apitoken.create');

        $this->headerData = [
            _('User'),
            _('Name'),
            _('Created'),
            _('Created By'),
            _('Last Used'),
            _('Scope'),
            _('Expires'),
            _('Enabled')
        ];
        $this->attributes = [
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            ['width' => 22]
        ];

        // Destructive left, commit right, one primary and it is the
        // rightmost -- the house rule. Enable/Disable are a genuinely
        // different operation from Issue rather than a lesser version of
        // it, but they are still not the card's commit action, so they sit
        // to its left as secondaries.
        $buttons = '';
        if ($mayDelete) {
            $buttons .= self::makeButton(
                'deleteSelected',
                _('Delete selected'),
                'btn btn-danger float-start'
            );
        }
        $buttons .= '<div class="btn-group float-end">';
        if ($mayEdit) {
            $buttons .= self::makeButton(
                'apitokenDisable',
                _('Disable selected'),
                'btn btn-secondary'
            );
            $buttons .= self::makeButton(
                'apitokenEnable',
                _('Enable selected'),
                'btn btn-secondary'
            );
        }
        if ($mayCreate) {
            $buttons .= self::makeButton(
                'issuetoken',
                _('Issue Token'),
                'btn btn-primary'
            );
        }
        $buttons .= '</div>';

        $modals = '';
        if ($mayDelete) {
            // The confirm dialog $.deleteSelected opens before every delete.
            // process() builds this for a page whose sub is 'list' and this
            // pane's is not, so without it $.confirmDelete calls
            // modal('show') on an empty jQuery set: nothing opens, nothing
            // is deleted, nothing is logged, and the button looks broken.
            // Named for this grid rather than reusing 'deleteModal', so the
            // pane never depends on being the only deletable thing on its
            // page -- the assumption that broke the same card on the user
            // edit page, where the account's own delete modal already holds
            // that id.
            $modals .= self::makeModal(
                'apitokenDeleteModal',
                _('Confirm delete'),
                '<p>' . _('This cannot be undone.') . '</p>',
                self::makeButton(
                    'closeAPITokenDeleteModal',
                    _('Cancel'),
                    'btn btn-outline-secondary float-start',
                    'data-bs-dismiss="modal"'
                )
                . self::makeButton(
                    'confirmAPITokenDelete',
                    // One msgid: $.confirmDelete() fills {0} with the count
                    // and {node} with the noun.
                    _('Delete {0} {node}'),
                    'btn btn-outline-secondary float-end'
                ),
                '',
                'danger'
            );
        }
        if ($mayCreate) {
            $issueBody = '<p>'
                . _('For service accounts and unattended integrations. The '
                    . 'token acts with that user\'s roles, and the audit log '
                    . 'records that you issued it for them.')
                . '</p>';
            $issueBody .= '<div class="row mb-3">';
            $issueBody .= self::makeLabel(
                'col-sm-3 col-form-label',
                'issuefor',
                _('User')
            );
            $issueBody .= '<div class="col-sm-9">'
                . (new UserManager())
                    ->buildSelectBox('', 'issuefor', 'name')
                . '</div>';
            $issueBody .= '</div>';
            $issueBody .= '<div class="row mb-3">';
            $issueBody .= self::makeLabel(
                'col-sm-3 col-form-label',
                'newtokenname',
                _('Name')
                . '<br/>('
                . _('what this token is for')
                . ')'
            );
            $issueBody .= '<div class="col-sm-9">'
                . self::makeInput(
                    'form-control',
                    'newtokenname',
                    _('e.g. nightly inventory script'),
                    'text',
                    'newtokenname',
                    '',
                    true,
                    false,
                    1,
                    255
                )
                . '</div>';
            $issueBody .= '</div>';
            // Access mode, the Custom permission list and the expiry date.
            $issueBody .= TokenIssueForm::fields(
                null,
                (int)self::$FOGUser->get('id')
            );

            $modals .= self::makeModal(
                'issueTokenModal',
                _('Issue a token on behalf of a user'),
                $issueBody,
                self::makeButton(
                    'closeIssueModal',
                    _('Cancel'),
                    'btn btn-outline-secondary float-start',
                    'data-bs-dismiss="modal"'
                )
                . self::makeButton(
                    'confirmIssueToken',
                    _('Issue Token'),
                    'btn btn-primary float-end'
                ),
                '',
                'primary',
                'modal-xl'
            );

            // The plaintext lands here and nowhere else. Its own modal
            // rather than an alert on the page because it has to be
            // DISMISSED: closing it is the moment the grid reloads, and a
            // banner nobody closes leaves a credential on screen behind
            // whatever the administrator does next.
            $freshBody = '<p>'
                . _('This is the only time it will be shown. Hand it to the '
                    . 'person or service it was issued for &mdash; you are '
                    . 'seeing a credential that belongs to another account.')
                . '</p>'
                . '<input type="text" class="form-control" readonly '
                . 'id="fresh-token-value"/>';
            $modals .= self::makeModal(
                'freshTokenModal',
                _('Copy this token now'),
                $freshBody,
                self::makeButton(
                    'closeFreshToken',
                    _('Done'),
                    'btn btn-primary float-end',
                    'data-bs-dismiss="modal"'
                ),
                '',
                'success'
            );
        }

        echo $this->_box(
            _('API Tokens'),
            '<p>'
            . _('Every API token on this server. Tokens are stored hashed '
                . '&mdash; a token cannot be shown again after it is issued, '
                . 'so this page can revoke one but never recover it.')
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
     * Dispatch anchor for sub=apitokenlist. See _postOnlyRefusal().
     *
     * This one DOES the work rather than refusing, because it is a read:
     * the grid asks for it over POST only because DataTables is configured
     * that way, and answering the same question on a GET is correct.
     *
     * @return void
     */
    public function apitokenlist()
    {
        $this->apitokenlistPost();
    }
    /**
     * Dispatch anchor for sub=apitokendelete. See _postOnlyRefusal().
     *
     * @return void
     */
    public function apitokendelete()
    {
        $this->_postOnlyRefusal();
    }
    /**
     * Dispatch anchor for sub=apitokenenable. See _postOnlyRefusal().
     *
     * @return void
     */
    public function apitokenenable()
    {
        $this->_postOnlyRefusal();
    }
    /**
     * Dispatch anchor for sub=issueAPITokenFor. See _postOnlyRefusal().
     *
     * Without this the pane's Issue Token button has never worked: the
     * request returned the version page, so the JS saw no data.token and
     * returned quietly, and the modal simply did nothing.
     *
     * @return void
     */
    public function issueAPITokenFor()
    {
        $this->_postOnlyRefusal();
    }
    /**
     * The grid's rows, as DataTables JSON.
     *
     * Not Route::listem(). APIToken is deliberately absent from
     * Route::$validClasses -- a token-management REST surface would let one
     * API credential mint another -- so the REST layer cannot answer this
     * and should not be taught to. The manager's own scoped query answers
     * it instead, which is the same reason it holds direct SQL.
     *
     * @return void
     */
    public function apitokenlistPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');

        $uid = (int)self::$FOGUser->get('id');
        $rows = [];
        foreach (
            (new APITokenManager())->visibleTo($uid) as $token
        ) {
            $rows[] = [
                'id' => $token['id'],
                'userName' => $token['userName'],
                'name' => $token['name'],
                'createdTime' => $token['createdTime'],
                'createdBy' => $token['createdBy'],
                // "Never" is a different fact from "used at the epoch", and
                // the column exists precisely to tell them apart -- so an
                // empty value is spelled out rather than left as a blank
                // cell the reader has to interpret.
                'lastUsed' => '' === $token['lastUsed']
                    ? _('Never')
                    : $token['lastUsed'],
                // 'scopes' is null for a full-access token, else the list;
                // 'expires' is "Never" or a date in the display zone.
                'enabled' => $token['enabled'] ? 1 : 0,
                // A token an OAuth client's secret was exchanged for: the
                // grid marks it, and the server refuses to enable it.
                'oauth' => $token['clientID'] > 0 ? 1 : 0
            ] + TokenIssueForm::gridFields($token);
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
     * Revokes every selected token.
     *
     * Shaped as remitems[] so the shared $.deleteSelected can drive it --
     * the same helper, the same re-auth prompt and the same table redraw
     * every other list page gets, rather than a second delete path that
     * would have to grow those separately.
     *
     * Every id is resolved through visibleToken(), never loaded directly:
     * the ids arrive from a form, and a scoped administrator must not be
     * able to revoke a credential belonging to a user they cannot see just
     * by posting its number.
     *
     * @return void
     */
    public function apitokendeletePost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');

        if (Authorization::refuses('apitoken.delete')) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to revoke API '
                        . 'tokens.'),
                    'title' => _('API Token Failed')
                ]
            );
        }

        // null owner: spanning users is this pane's whole job. The
        // per-user tab passes its own id here instead.
        $deleted = (new APITokenManager())->revokeMany(
            self::postedRemItems(),
            (int)self::$FOGUser->get('id')
        );

        $this->_jsonExit(
            HTTPResponseCodes::HTTP_SUCCESS,
            [
                'msg' => sprintf(
                    _('%d token(s) revoked.'),
                    $deleted
                ),
                'title' => _('API Tokens Revoked')
            ]
        );
    }
    /**
     * Enables or disables every selected token.
     *
     * One endpoint for both directions rather than two, because the only
     * difference is the value written and setEnabled() already decides
     * whether anything changed -- two endpoints would be two copies of the
     * scope resolution above it.
     *
     * @return void
     */
    public function apitokenenablePost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');

        if (Authorization::refuses('apitoken.edit')) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to change API '
                        . 'tokens.'),
                    'title' => _('API Token Failed')
                ]
            );
        }

        $enabled = (int)filter_input(INPUT_POST, 'enabled') === 1;
        $changed = (new APITokenManager())->setEnabledMany(
            self::postedRemItems(),
            $enabled,
            (int)self::$FOGUser->get('id')
        );

        $this->_jsonExit(
            HTTPResponseCodes::HTTP_SUCCESS,
            [
                'msg' => sprintf(
                    $enabled
                        ? _('%d token(s) enabled.')
                        : _('%d token(s) disabled.'),
                    $changed
                ),
                'title' => _('API Tokens Updated')
            ]
        );
    }
    /**
     * Issues a token on behalf of another user and returns it once.
     *
     * Its own permission (apitoken.create) rather than part of edit,
     * because this is the one action here that produces a plaintext
     * credential and hands it to somebody who is not its owner. The audit
     * row generate() writes carries the owner as subject and the issuer as
     * createdBy, so that asymmetry is legible afterward.
     *
     * @return void
     */
    public function issueAPITokenForPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');

        if (Authorization::refuses('apitoken.create')) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => _('You do not have permission to issue API '
                        . 'tokens.'),
                    'title' => _('API Token Failed')
                ]
            );
        }

        $forUserID = (int)filter_input(INPUT_POST, 'issuefor');
        $name = trim((string)filter_input(INPUT_POST, 'newtokenname'));

        // Required, and required on the SERVER rather than only by the
        // form's required attribute. A nameless token is the one nobody
        // can ever revoke with confidence: the whole point of the last-used
        // column is deciding what to delete, and "(no name), never used" is
        // not a decision anybody will act on.
        if ('' === $name) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                [
                    'error' => _('Give the token a name saying what it is for.'),
                    'title' => _('API Token Failed')
                ]
            );
        }

        // The target must be in scope. Without this a scoped administrator
        // could mint a working credential for an account they are not
        // allowed to see, which is a privilege escalation dressed up as a
        // convenience feature.
        $user = new User($forUserID);
        $inScope = (new APITokenManager())
            ->userInScope($forUserID, (int)self::$FOGUser->get('id'));

        if (!$user->isValid() || !$inScope) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                [
                    'error' => _('No such user.'),
                    'title' => _('API Token Failed')
                ]
            );
        }

        // A token for ANOTHER user is a credential for them, so their
        // permissions and sites must be inside the issuer's: the two subset
        // checks of the impersonation gate (TokenIssueForm::subsetDenial()).
        // #2737 caps the token's permissions in generate(), but nothing caps
        // the target's site scope, and this refuses before a row is made.
        // generate() checks it too, as the backstop.
        $denial = TokenIssueForm::subsetDenial(
            (int)self::$FOGUser->get('id'),
            $forUserID,
            Audit::TOKEN_ISSUED,
            (string)$user->get('name')
        );
        if ('' !== $denial) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                [
                    'error' => $denial,
                    'title' => _('API Token Failed')
                ]
            );
        }

        // Access mode, permission list and expiry. A refusal here is the
        // administrator's input, so it is a 400 and not a server fault.
        $access = TokenIssueForm::fromPost(
            $forUserID,
            (int)self::$FOGUser->get('id')
        );
        if (isset($access['error'])) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                [
                    'error' => $access['error'],
                    'title' => _('API Token Failed')
                ]
            );
        }

        // The acting user is the issuer: generate() holds a token issued for
        // someone else to what the issuer holds (#2737).
        $token = APIToken::generate(
            $forUserID,
            $name,
            $access['scopes'],
            $access['expires'],
            (int)self::$FOGUser->get('id')
        );
        $refusal = TokenIssueForm::refusal($token);
        if (null !== $refusal) {
            // The backstop of generate() is a 403, the other refusals a 400.
            $this->_jsonExit(
                TokenIssueForm::refusalCode($token),
                [
                    'error' => $refusal,
                    'title' => _('API Token Failed')
                ]
            );
        }
        if (APIToken::DUPLICATE_NAME === $token) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                [
                    'error' => sprintf(
                        _('%s already has a token called "%s". Names have to '
                            . 'be unique per user so a token can be told '
                            . 'apart from its neighbors when it comes time '
                            . 'to revoke one.'),
                        $user->get('name'),
                        $name
                    ),
                    'title' => _('API Token Failed')
                ]
            );
        }
        if (false === $token) {
            $this->_jsonExit(
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                [
                    'error' => _('Could not issue the token!'),
                    'title' => _('API Token Failed')
                ]
            );
        }

        $this->_jsonExit(
            HTTPResponseCodes::HTTP_CREATED,
            [
                'msg' => sprintf(
                    _('API token issued for %s.'),
                    $user->get('name')
                ),
                'title' => _('API Token Created'),
                'token' => $token
            ]
        );
    }
}
