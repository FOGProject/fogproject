<?php
/**
 * The Remote FOG Servers page.
 *
 * PHP version 7.4+
 *
 * @category RemoteServerManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Boot\FosTlsPin;
use FOG\Exception\DuplicateKey;
use FOG\Items\Image;
use FOG\Items\RemoteImage;
use FOG\Items\RemoteServer;
use FOG\Items\Site;
use FOG\Managers\GroupManager;
use FOG\Net\ContentEndpoint;
use FOG\Net\ContentToken;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Service\ImagePull;
use FOG\Service\RemotePull;
use FOG\Util\RemoteSecret;

/**
 * The Remote FOG Servers page (ADR 0055, slice 3b): the puller's side.
 *
 * An administrator adds another FOG server here, confirms the pin of its web
 * certificate, saves an API token, and picks images to pull. FOGSyncReplicator
 * runs the pulls (RemotePull). The page never moves image bytes.
 *
 * The order of trust is fixed. Add server reads the key the source presents
 * and keeps it as a PENDING pin: no token is asked or sent. Confirm pin takes
 * the pin the administrator read on the source's Certificates page and stores
 * it only when it equals the pending one. Save token and test accepts the
 * token only after that, tests it with a pinned request, and stores its
 * cipher only when the source answers 200. A token is write-only: no answer,
 * list or audit row holds it, and no sub returns the cipher.
 *
 * Because the node's name maps to an ORM class, FOGPage has generic subs
 * (export, import, delete) that would reach the tables. This page declares
 * each of them and refuses it, as the FOS secret page does.
 *
 * Permissions are the registry node `remoteserver`, mapped sub by sub in
 * Authorization::SUB_OVERRIDES. Pick also needs image.create.
 *
 * @category RemoteServerManagement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class RemoteServerManagement extends FOGPage
{
    /**
     * The node this page answers for.
     *
     * @var string
     */
    public $node = 'remoteserver';
    /**
     * The longest token saved, in bytes.
     *
     * @var int
     */
    const TOKEN_MAX = 4096;
    /**
     * Seconds a request to a source may take in all.
     *
     * @var int
     */
    const REQUEST_TIMEOUT = 30;
    /**
     * The longest image name, in characters (images.imageName is varchar(40)).
     *
     * @var int
     */
    const IMAGE_NAME_MAX = 40;
    /**
     * The largest group or host export read from a source, in bytes.
     *
     * @var int
     */
    const EXPORT_MAX = 33554432;
    /**
     * Initializes the page.
     */
    public function __construct()
    {
        $this->name = _('Remote FOG Servers');
        parent::__construct($this->name);
    }
    /**
     * Presents the add card, the server cards and the pull modal.
     *
     * @param mixed ...$args unused, present for signature compatibility
     *
     * @return void
     */
    public function index(...$args)
    {
        $this->title = _('Remote FOG Servers');
        $labelClass = 'col-sm-3 col-form-label';
        $groups = $unusable = [];
        foreach ((array)Route::getIds('storagegroup') as $groupID) {
            if (null === RemotePull::localMaster((int)$groupID, $why)) {
                $unusable[] = $why;
            } else {
                $names = Route::getIds('storagegroup', ['id' => $groupID], 'name');
                $groups[(int)$groupID] = (string)array_shift($names);
            }
        }
        $fields = [
            self::makeLabel($labelClass, 'remoteserver-name', _('Name'))
            => self::makeInput(
                'form-control',
                'name',
                _('Name'),
                'text',
                'remoteserver-name',
                '',
                false,
                false,
                -1,
                255,
                'spellcheck="false"'
            ),
            self::makeLabel($labelClass, 'remoteserver-url', _('Web address'))
            => self::makeInput(
                'form-control',
                'url',
                'https://fog.example.com/fog',
                'text',
                'remoteserver-url',
                '',
                false,
                false,
                -1,
                255,
                'spellcheck="false"'
            ),
            self::makeLabel($labelClass, 'remoteserver-group', _('Pull into storage group'))
            => self::selectForm('remoteserver-group', $groups, '', true)
        ];
        // The key that protects a saved token. The installer makes it.
        if (null === RemoteSecret::key()) {
            echo '<div class="alert alert-warning" role="alert" id="remoteserver-no-key">'
                . \Initiator::e(
                    _(
                        'remote.key is missing, so no token can be saved. '
                        . 'Run the FOG installer again to create it.'
                    )
                )
                . '</div>';
        }
        // Why a storage group is not in the list (#4571).
        foreach (array_filter($unusable) as $why) {
            echo '<div class="alert alert-warning remoteserver-node-unusable" role="alert">'
                . \Initiator::e($why)
                . '</div>';
        }
        if (self::mayPost('remoteserver', 'addserver')) {
            $this->_addServerCard($fields);
        }
        echo '<div id="remoteserver-cards"'
            . self::dataAttributes(
                [
                    // Which controls the script draws. Every one but Delete,
                    // Test and the two Show buttons posts to an edit sub.
                    'may-edit' => self::mayPost('remoteserver', 'editserver') ? '1' : '',
                    'may-delete' => self::mayPost('remoteserver', 'deleteserver') ? '1' : '',
                    // A pull creates items here, so these two also check what
                    // pickPost() and pullgroupPost() check.
                    'may-pull' => self::mayPost('remoteserver', 'pick')
                        && Authorization::can('image.create') ? '1' : '',
                    'may-pull-group' => self::mayPost('remoteserver', 'pullgroup')
                        && Authorization::can('group.create')
                        && Authorization::can('host.create') ? '1' : '',
                    'confirm-delete' => _('Delete this server? Its images stay on this server as local images.'),
                    'confirm-unlink' => _('Unlink this image? It stays on this server as a local image.'),
                    'confirm-unlink-moving' => _('Unlink this image? Its files are moving now: the image stays disabled and its folder holds files of two generations.'),
                    'no-servers' => _('No remote server is set up.'),
                    'delete-server' => _('Delete server'),
                    'confirm-pin' => _('Confirm pin'),
                    'confirm-new-pin' => _('Confirm new pin'),
                    'save-token' => _('Save token and test'),
                    'show-images' => _('Show source images'),
                    'show-groups' => _('Show source groups'),
                    // The same buttons, while their list is open (#3042).
                    'hide-images' => _('Hide source images'),
                    'hide-groups' => _('Hide source groups'),
                    'test' => _('Test'),
                    'side-source' => _('On the source server'),
                    'side-here' => _('On this server'),
                    'open-source' => _('Open the page on the source'),
                    'open-page' => _('Open the page'),
                    'pull-group' => _('Pull group'),
                    'col-group' => _('Host group'),
                    'dest-site' => _('Put the group and its hosts in site'),
                    'dest-site-source' => _('The site of the same name as on the source'),
                    'confirm-pull-group' => _('Pull this group and its hosts? A group or host whose name exists here is skipped.'),
                    'pull' => _('Pull'),
                    'pull-now' => _('Pull now'),
                    'accept' => _('Accept source copy'),
                    'unlink' => _('Unlink'),
                    'update' => _('Update'),
                    'auto' => _('Auto'),
                    'yes' => _('Yes'),
                    'no' => _('No'),
                    'group' => _('Storage group:'),
                    'last-contact' => _('Last contact:'),
                    'unreachable-since' => _('Unreachable since:'),
                    'last-error' => _('Last error:'),
                    'pin-compare' => _('Compare this pin with "TLS pin for remote FOG servers" on the Certificates page of the source server. Type the pin from the source below.'),
                    'pin-current' => _('Confirmed pin:'),
                    'pin-seen' => _('Pin the source presents now:'),
                    'pin-placeholder' => _('Pin from the source server'),
                    'token-help' => _('Save an API token of the source. The token is tested before it is saved and is never shown again.'),
                    'token-placeholder' => _('API token'),
                    'col-name' => _('Name'),
                    'col-generation' => _('Generation'),
                    'col-size' => _('Size'),
                    'col-transferable' => _('Ready to pull'),
                    'col-local' => _('Local copy'),
                    'edit' => _('Edit'),
                    // The server states the JS tests, from one place.
                    'states' => (string)json_encode(
                        [
                            'pinNew' => RemoteServer::STATE_PIN_NEW,
                            'pinChanged' => RemoteServer::STATE_PIN_CHANGED,
                            'needsToken' => RemoteServer::STATE_NEEDS_TOKEN,
                            'ready' => RemoteServer::STATE_READY,
                            'linkPulling' => RemoteImage::STATE_PULLING,
                            'linkMoving' => RemoteImage::STATE_MOVING,
                            'linkConflict' => RemoteImage::STATE_CONFLICT
                        ]
                    ),
                    // One label per link state; the JS never shows the raw value.
                    'state-' . RemoteImage::STATE_NEW => _('New'),
                    'state-' . RemoteImage::STATE_PULLING => _('Pulling'),
                    // A pulling link with a message is paused (no new state).
                    'state-paused' => _('Paused'),
                    'state-' . RemoteImage::STATE_MOVING => _('Moving files'),
                    'state-' . RemoteImage::STATE_IDLE => _('Up to date'),
                    'state-' . RemoteImage::STATE_CONFLICT => _('Local copy changed'),
                    'state-' . RemoteImage::STATE_GONE => _('Gone from the source'),
                    'state-' . RemoteImage::STATE_FAILED => _('Failed'),
                    'state-unknown' => _('Unknown')
                ]
            )
            . '></div>';
        echo self::makeModal(
            'remoteserver-edit-modal',
            '<h4 class="modal-title">' . _('Edit this server') . '</h4>',
            '<div class="form-group"><label for="remoteserver-edit-name">'
            . _('Name') . '</label>'
            . '<input type="text" class="form-control" id="remoteserver-edit-name" maxlength="255"></div>'
            . '<div class="form-group"><label for="remoteserver-edit-url">'
            . _('Web address') . '</label>'
            . '<input type="text" class="form-control" id="remoteserver-edit-url" '
            . 'maxlength="255" spellcheck="false"></div>'
            . '<div class="form-group"><label for="remoteserver-edit-group">'
            . _('Pull into storage group') . '</label>'
            . self::selectForm('remoteserver-edit-group', $groups, '', true) . '</div>'
            . '<div class="form-check"><input type="checkbox" class="form-check-input" '
            . 'id="remoteserver-edit-enabled">'
            . '<label class="form-check-label" for="remoteserver-edit-enabled">'
            . _('Enabled') . '</label></div>',
            self::makeButton(
                'remoteserver-edit-cancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'remoteserver-edit-commit',
                _('Update'),
                'btn btn-primary float-end'
            ),
            '',
            'default'
        );
        echo self::makeModal(
            'remoteserver-pull-modal',
            '<h4 class="modal-title">' . _('Pull this image') . '</h4>',
            '<p id="remoteserver-pull-source"></p>'
            . '<div class="form-group"><label for="remoteserver-pull-name">'
            . _('Image name') . '</label>'
            . '<input type="text" class="form-control" id="remoteserver-pull-name" maxlength="255"></div>'
            . '<div class="form-group"><label for="remoteserver-pull-path">'
            . _('Local image path') . '</label>'
            . '<input type="text" class="form-control" id="remoteserver-pull-path" '
            . 'maxlength="255" spellcheck="false"></div>'
            . '<div class="form-check"><input type="checkbox" class="form-check-input" '
            . 'id="remoteserver-pull-auto">'
            . '<label class="form-check-label" for="remoteserver-pull-auto">'
            . _('Pull again when the source has a new generation') . '</label></div>',
            self::makeButton(
                'remoteserver-pull-cancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'remoteserver-pull-commit',
                _('Pull'),
                'btn btn-primary float-end'
            ),
            '',
            'default'
        );
    }
    /**
     * The Add a remote FOG server card.
     *
     * @param array $fields the form fields
     *
     * @return void
     */
    private function _addServerCard(array $fields)
    {
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . _('Add a remote FOG server') . '</h4>';
        echo '</div>';
        echo '<div class="card-body" id="remoteserver-form">';
        echo '<p>'
            . \Initiator::e(
                _(
                    'The web address is the source server\'s FOG web root. '
                    . 'FOG reads the key of its web certificate and shows its '
                    . 'pin. You compare that pin with "TLS pin for remote FOG '
                    . 'servers" on the Certificates page of the source, then '
                    . 'confirm it. Only then can you save a token. The storage '
                    . 'group must have its master node on this machine.'
                )
            )
            . '</p>';
        echo self::formFields($fields);
        echo '</div>';
        echo '<div class="card-footer">'
            . self::makeButton(
                'remoteserver-add',
                _('Add server'),
                'btn btn-primary float-end'
            )
            . '</div>';
        echo '</div>';
    }
    /**
     * Serves the servers as one JSON list. No token cipher is in it.
     *
     * @return void
     */
    public function getRemoteServerList()
    {
        header('Content-type: application/json');
        $groups = [];
        foreach (RemotePull::rows('SELECT `ngID`, `ngName` FROM `nfsGroups`') as $g) {
            $groups[(int)$g['ngID']] = (string)$g['ngName'];
        }
        $data = [];
        foreach (RemotePull::rows('SELECT * FROM `remoteServers` ORDER BY `rsName`') as $row) {
            $data[] = [
                'id' => (int)$row['rsID'],
                'name' => (string)$row['rsName'],
                'url' => (string)$row['rsURL'],
                'groupID' => (int)$row['rsStorageGroupID'],
                'group' => $groups[(int)$row['rsStorageGroupID']] ?? '',
                'enabled' => (int)$row['rsEnabled'],
                'pin' => (string)$row['rsPin'],
                'pendingPin' => (string)$row['rsPendingPin'],
                'state' => self::_stateOf($row),
                'hasToken' => self::_hasToken($row),
                // Shown to the person, so in their zone and date and time
                // format (#3154); empty stays empty.
                'lastContact' => self::validDate((string)$row['rsLastContact'])
                    ? self::formatTime(
                        $row['rsLastContact'],
                        self::displayFormat('datetime')
                    )
                    : '',
                'unreachableSince' => self::validDate((string)$row['rsUnreachableSince'])
                    ? self::formatTime(
                        $row['rsUnreachableSince'],
                        self::displayFormat('datetime')
                    )
                    : '',
                'lastError' => (string)$row['rsLastError']
            ];
        }
        static::jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            (string)json_encode(['data' => $data])
        );
    }
    /**
     * Serves the images a source offers now, with this server's link to each.
     *
     * A live, pinned request. Only a ready server (confirmed pin, saved
     * token) is asked.
     *
     * @return void
     */
    public function getRemoteImages()
    {
        header('Content-type: application/json');
        try {
            $row = self::_serverRow((int)self::requestParam('id', 0));
            $token = self::_readyToken($row);
            $listed = self::_list($row, $token);
            $links = [];
            foreach (RemotePull::rows(
                'SELECT * FROM `remoteImages` WHERE `riRemoteServerID` = :s',
                [':s' => (int)$row['rsID']]
            ) as $link) {
                $links[(int)$link['riRemoteImageID']] = $link;
            }
            $master = RemotePull::localMaster((int)$row['rsStorageGroupID']);
            $root = null === $master ? '' : ImagePull::rootOf($master);
            $data = [];
            foreach ($listed as $item) {
                $link = $links[$item['id']] ?? null;
                unset($links[$item['id']]);
                $data[] = self::_imageRow($item, $link, $root);
            }
            // A linked image the source no longer lists still shows.
            foreach ($links as $link) {
                $data[] = self::_imageRow(
                    [
                        'id' => (int)$link['riRemoteImageID'],
                        'name' => (string)$link['riRemoteName'],
                        'generation' => (int)$link['riRemoteGeneration'],
                        'size' => 0,
                        'transferable' => false
                    ],
                    $link,
                    $root
                );
            }
            static::jsonSend(
                HTTPResponseCodes::HTTP_SUCCESS,
                (string)json_encode(['data' => $data])
            );
        } catch (\Exception $e) {
            self::sendFail($e, _('Source Images Fail'));
        }
    }
    /**
     * Dispatch anchor for sub=addserver. A GET never does the work.
     *
     * @return void
     */
    public function addserver()
    {
        self::methodNotAllowed();
    }
    /**
     * Adds a server and keeps the pin it presents as the PENDING pin.
     *
     * No token is asked or sent.
     *
     * @return void
     */
    public function addserverPost()
    {
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $name = trim((string)self::requestParam('name', ''));
            $url = rtrim(trim((string)self::requestParam('url', '')), '/');
            $groupID = (int)self::requestParam('groupid', 0);
            self::_checkServerFields($name, $url, $groupID, 0);
            $pin = self::_readablePin($url);
            $Server = (new RemoteServer())
                ->set('name', $name)
                ->set('url', $url)
                ->set('pin', '')
                ->set('pendingPin', $pin)
                ->set('storageGroupID', $groupID)
                ->set('enabled', 1)
                ->set('lastError', '');
            self::_save($Server);
            Audit::identify('remoteserver', (int)$Server->get('id'), $name);
            Audit::markOutcome(Audit::ALLOWED, 'added ' . $name);
            self::_sendDone(
                _('Server added. Compare its pin and confirm it.'),
                _('Server Add Success'),
                ['id' => (int)$Server->get('id'), 'pin' => $pin]
            );
        } catch (\Exception $e) {
            self::sendFail($e, _('Server Add Fail'));
        }
    }
    /**
     * Dispatch anchor for sub=confirmpin. A GET never does the work.
     *
     * @return void
     */
    public function confirmpin()
    {
        self::methodNotAllowed();
    }
    /**
     * Confirms the pending pin.
     *
     * The posted pin must equal the pending pin (hash_equals). Only then does
     * it become the pin every request is held to.
     *
     * @return void
     */
    public function confirmpinPost()
    {
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $row = self::_serverRow((int)self::requestParam('id', 0));
            $pending = (string)$row['rsPendingPin'];
            $posted = trim((string)self::requestParam('pin', ''));
            if ('' === $pending) {
                throw new \Exception(
                    _('There is no pin to confirm.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            if (!hash_equals($pending, $posted)) {
                throw new \Exception(
                    _('The pin does not match the key the source presented. Nothing was confirmed.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            self::_save(
                (new RemoteServer((int)$row['rsID']))
                    ->set('pin', $pending)
                    ->set('pendingPin', '')
                    ->set('lastError', '')
            );
            Audit::identify('remoteserver', (int)$row['rsID'], (string)$row['rsName']);
            Audit::markOutcome(Audit::ALLOWED, 'confirmed the pin');
            self::_sendDone(_('Pin confirmed.'), _('Pin Confirm Success'));
        } catch (\Exception $e) {
            self::sendFail($e, _('Pin Confirm Fail'));
        }
    }
    /**
     * Dispatch anchor for sub=settoken. A GET never does the work.
     *
     * @return void
     */
    public function settoken()
    {
        self::methodNotAllowed();
    }
    /**
     * Tests an API token with a pinned request and stores its cipher.
     *
     * Refused before the pin is confirmed, and refused with no remote.key.
     * The cipher is written only when the source answers 200 with a list. The
     * token is read exactly as sent, is never logged or echoed, and is never
     * part of an answer.
     *
     * @return void
     */
    public function settokenPost()
    {
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $row = self::_serverRow((int)self::requestParam('id', 0));
            if ('' === (string)$row['rsPin']) {
                throw new \Exception(
                    _('Confirm the pin of the source before you save a token.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            if (null === RemoteSecret::key()) {
                throw new \Exception(
                    _('remote.key is missing, so no token can be saved. Run the FOG installer again to create it.'),
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                );
            }
            // As sent: a credential is compared and used byte for byte.
            $token = (string)self::rawRequestParam('token', '');
            if ('' === $token || strlen($token) > self::TOKEN_MAX) {
                throw new \Exception(
                    sprintf(_('The token must be 1 to %d bytes.'), self::TOKEN_MAX),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
            // The test: a pinned GET of the list. Anything but a 200 with a
            // list stores nothing.
            self::_list($row, $token);
            try {
                $cipher = RemoteSecret::encrypt($token);
            } catch (\RuntimeException $e) {
                throw new \Exception(
                    _('The token could not be protected, so nothing was saved.'),
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                );
            }
            self::_save(
                (new RemoteServer((int)$row['rsID']))
                    ->set('tokenCipher', $cipher)
                    ->set('lastContact', self::storageNow())
                    ->set('unreachableSince', null)
                    ->set('lastError', '')
            );
            Audit::identify('remoteserver', (int)$row['rsID'], (string)$row['rsName']);
            Audit::markOutcome(Audit::ALLOWED, 'saved a token');
            self::_sendDone(_('The source accepted the token. It is saved.'), _('Token Save Success'));
        } catch (\Exception $e) {
            self::sendFail($e, _('Token Save Fail'));
        }
    }
    /**
     * Dispatch anchor for sub=editserver. A GET never does the work.
     *
     * @return void
     */
    public function editserver()
    {
        self::methodNotAllowed();
    }
    /**
     * Edits a server: name, address, enabled.
     *
     * A new address drops the confirmed pin and the saved token, and keeps
     * the new address's key as the pending pin: a pin and a token belong to
     * one server. The group is fixed once an image is linked.
     *
     * @return void
     */
    public function editserverPost()
    {
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $row = self::_serverRow((int)self::requestParam('id', 0));
            $name = trim((string)self::requestParam('name', (string)$row['rsName']));
            $url = rtrim(trim((string)self::requestParam('url', (string)$row['rsURL'])), '/');
            $groupID = (int)self::requestParam('groupid', (int)$row['rsStorageGroupID']);
            $enabled = (int)(1 === (int)self::requestParam('enabled', (int)$row['rsEnabled']));
            // Only a field that changed is checked: a server whose host no
            // longer resolves, or whose group is gone, can still be renamed
            // or disabled.
            $urlChanged = $url !== (string)$row['rsURL'];
            $groupChanged = $groupID !== (int)$row['rsStorageGroupID'];
            self::_checkServerFields(
                $name,
                $url,
                $groupID,
                (int)$row['rsID'],
                $urlChanged,
                $groupChanged
            );
            $Server = (new RemoteServer((int)$row['rsID']))
                ->set('name', $name)
                ->set('enabled', $enabled);
            if ($groupChanged) {
                if (self::_hasLinks((int)$row['rsID'])) {
                    throw new \Exception(
                        _('Unlink its images before you change the storage group.'),
                        HTTPResponseCodes::HTTP_CONFLICT
                    );
                }
                $Server->set('storageGroupID', $groupID);
            }
            if ($urlChanged) {
                // A linked image was pulled from the old address: its
                // source id means nothing on another server.
                if (self::_hasLinks((int)$row['rsID'])) {
                    throw new \Exception(
                        _('Unlink its images before you change the address.'),
                        HTTPResponseCodes::HTTP_CONFLICT
                    );
                }
                $Server->set('url', $url)
                    ->set('pin', '')
                    ->set('pendingPin', self::_readablePin($url))
                    ->set('tokenCipher', null);
            }
            self::_save($Server);
            Audit::identify('remoteserver', (int)$row['rsID'], $name);
            Audit::markOutcome(Audit::ALLOWED, 'edited the server');
            self::_sendDone(_('Server updated!'), _('Server Update Success'));
        } catch (\Exception $e) {
            self::sendFail($e, _('Server Update Fail'));
        }
    }
    /**
     * Dispatch anchor for sub=pullnow. A GET never does the work.
     *
     * @return void
     */
    public function pullnow()
    {
        self::methodNotAllowed();
    }
    /**
     * Asks for a pull of a linked image at the next pass.
     *
     * @return void
     */
    public function pullnowPost()
    {
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $link = self::_linkRow((int)self::requestParam('link', 0));
            if (RemoteImage::STATE_CONFLICT === (string)$link['riState']) {
                throw new \Exception(
                    _('The local copy changed. Accept the source copy first.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            self::_save(
                (new RemoteImage((int)$link['riID']))
                    ->set('pullRequested', 1)
                    ->set('message', '')
            );
            Audit::identify('remoteserver', (int)$link['riRemoteServerID'], (string)$link['riRemoteName']);
            Audit::markOutcome(Audit::ALLOWED, 'asked for a pull of ' . $link['riRemoteName']);
            self::_sendDone(_('The pull starts at the next pass.'), _('Pull Success'));
        } catch (\Exception $e) {
            self::sendFail($e, _('Pull Fail'));
        }
    }
    /**
     * Dispatch anchor for sub=setauto. A GET never does the work.
     *
     * @return void
     */
    public function setauto()
    {
        self::methodNotAllowed();
    }
    /**
     * Sets whether a linked image is pulled again for each new generation.
     *
     * @return void
     */
    public function setautoPost()
    {
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $link = self::_linkRow((int)self::requestParam('link', 0));
            $auto = (int)(1 === (int)self::requestParam('auto', 0));
            self::_save((new RemoteImage((int)$link['riID']))->set('auto', $auto));
            Audit::identify('remoteserver', (int)$link['riRemoteServerID'], (string)$link['riRemoteName']);
            Audit::markOutcome(Audit::ALLOWED, 'set auto to ' . $auto);
            self::_sendDone(_('Saved.'), _('Auto Update Success'));
        } catch (\Exception $e) {
            self::sendFail($e, _('Auto Update Fail'));
        }
    }
    /**
     * Dispatch anchor for sub=accept. A GET never does the work.
     *
     * @return void
     */
    public function accept()
    {
        self::methodNotAllowed();
    }
    /**
     * Accepts that the source copy replaces the changed local copy.
     *
     * The link records the local copy as it is now, so the conflict check
     * passes, and the next pass pulls over it.
     *
     * @return void
     */
    public function acceptPost()
    {
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $link = self::_linkRow((int)self::requestParam('link', 0));
            if (RemoteImage::STATE_CONFLICT !== (string)$link['riState']) {
                throw new \Exception(
                    _('This image has no conflict.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            $imageID = (int)$link['riLocalImageID'];
            $rows = RemotePull::rows(
                'SELECT `imageGeneration` FROM `images` WHERE `imageID` = :id',
                [':id' => $imageID]
            );
            $generation = isset($rows[0]) ? (int)$rows[0]['imageGeneration'] : 0;
            $manifest = ContentEndpoint::manifestBody(
                $imageID,
                $generation,
                ['rows' => [ContentToken::class, 'rows']]
            );
            // Before its first pull the image is disabled, so nothing can verify
            // it, and conflict() compares the generation only. The recorded
            // generation also lets mayReplace() pass (#3647).
            if (null === $manifest && null !== $link['riLastSuccess']) {
                throw new \Exception(
                    _('The local copy has no verified file list. Verify the image first.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            self::_save(
                (new RemoteImage((int)$link['riID']))
                    ->set('localGeneration', $generation)
                    ->set('manifestSha256', null === $manifest ? '' : hash('sha256', $manifest))
                    ->set('state', RemoteImage::STATE_IDLE)
                    ->set('pullRequested', 1)
                    ->set('message', '')
            );
            Audit::identify('remoteserver', (int)$link['riRemoteServerID'], (string)$link['riRemoteName']);
            Audit::markOutcome(Audit::ALLOWED, 'accepted the source copy of ' . $link['riRemoteName']);
            self::_sendDone(_('The next pass replaces the local copy.'), _('Accept Success'));
        } catch (\Exception $e) {
            self::sendFail($e, _('Accept Fail'));
        }
    }
    /**
     * Dispatch anchor for sub=unlink. A GET never does the work.
     *
     * @return void
     */
    public function unlink()
    {
        self::methodNotAllowed();
    }
    /**
     * Unlinks an image. It stays on this server as a local image.
     *
     * Allowed in every state. In `moving` the image stays disabled and its
     * folder holds files of two generations: the page warns before it posts.
     *
     * @return void
     */
    public function unlinkPost()
    {
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $link = self::_linkRow((int)self::requestParam('link', 0));
            if (!(new RemoteImage((int)$link['riID']))->destroy()) {
                throw new \Exception(
                    _('The image could not be unlinked.'),
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                );
            }
            Audit::identify('remoteserver', (int)$link['riRemoteServerID'], (string)$link['riRemoteName']);
            Audit::markOutcome(Audit::ALLOWED, 'unlinked ' . $link['riRemoteName']);
            self::_sendDone(_('Image unlinked.'), _('Unlink Success'));
        } catch (\Exception $e) {
            self::sendFail($e, _('Unlink Fail'));
        }
    }
    /**
     * Dispatch anchor for sub=deleteserver. A GET never does the work.
     *
     * @return void
     */
    public function deleteserver()
    {
        self::methodNotAllowed();
    }
    /**
     * Deletes a server. Its images stay as local images.
     *
     * @return void
     */
    public function deleteserverPost()
    {
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $row = self::_serverRow((int)self::requestParam('id', 0));
            if (1 !== (int)self::requestParam('confirmdel', 0)) {
                throw new \Exception(_('The delete was not confirmed'), HTTPResponseCodes::HTTP_BAD_REQUEST);
            }
            // The links go first, one by one: the foreign key would cascade
            // them, but a database without the key (an unreconciled one)
            // would keep them. Its images stay local. The links and the
            // server go in one transaction: a destroy that fails throws and
            // rolls the links back.
            // Unlike _linkRow(), this does not check the images: it is an
            // action on the server.
            self::$DB->transaction(
                function () use ($row) {
                    foreach (RemotePull::rows(
                        'SELECT `riID` FROM `remoteImages` WHERE `riRemoteServerID` = :s',
                        [':s' => (int)$row['rsID']]
                    ) as $link) {
                        if (!(new RemoteImage((int)$link['riID']))->destroy()) {
                            throw new \Exception(
                                _('A link could not be deleted.'),
                                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                            );
                        }
                    }
                    if (!(new RemoteServer((int)$row['rsID']))->destroy()) {
                        throw new \Exception(
                            _('The server could not be deleted.'),
                            HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                        );
                    }
                }
            );
            Audit::identify('remoteserver', (int)$row['rsID'], (string)$row['rsName']);
            Audit::markOutcome(Audit::ALLOWED, 'deleted ' . $row['rsName']);
            self::_sendDone(_('Server deleted!'), _('Server Delete Success'));
        } catch (\Exception $e) {
            self::sendFail($e, _('Server Delete Fail'));
        }
    }
    /**
     * Dispatch anchor for sub=pick. A GET never does the work.
     *
     * @return void
     */
    public function pick()
    {
        self::methodNotAllowed();
    }
    /**
     * Picks a source image: creates the local image and links it.
     *
     * Needs remoteserver.edit (the route) AND image.create (here): a pick
     * creates an image. The local image is created disabled, with Allow
     * remote pull off, and riWasEnabled keeps the source's flag; the first
     * successful pull restores it. The image, its primary group and the link
     * are one transaction.
     *
     * @return void
     */
    public function pickPost()
    {
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            if (Authorization::refuses('image.create')) {
                throw new \Exception(
                    _('You do not have permission to perform this action.'),
                    HTTPResponseCodes::HTTP_FORBIDDEN
                );
            }
            $row = self::_serverRow((int)self::requestParam('id', 0));
            $token = self::_readyToken($row);
            $master = RemotePull::localMaster((int)$row['rsStorageGroupID'], $why);
            if (null === $master) {
                throw new \Exception(
                    $why ?? _('The master node of the storage group is not on this machine.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            $remoteID = (int)self::requestParam('remoteid', 0);
            $name = trim((string)self::requestParam('name', ''));
            $path = trim((string)self::requestParam('path', ''));
            $auto = (int)(1 === (int)self::requestParam('auto', 0));
            $listed = null;
            foreach (self::_list($row, $token) as $item) {
                if ($item['id'] === $remoteID) {
                    $listed = $item;
                }
            }
            if (null === $listed) {
                throw new \Exception(
                    _('The source does not list this image.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            self::_checkName(
                $name,
                self::IMAGE_NAME_MAX,
                sprintf(_('The image name must be 1 to %d characters.'), self::IMAGE_NAME_MAX),
                HTTPResponseCodes::HTTP_CONFLICT
            );
            if (self::_imageNameTaken($name)) {
                throw new \Exception(
                    sprintf(_('An image named %s exists already.'), $name),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            $reason = RemotePull::localPathAllowed($path, ImagePull::rootOf($master));
            if (null !== $reason) {
                throw new \Exception($reason, HTTPResponseCodes::HTTP_CONFLICT);
            }
            if ([] !== RemotePull::rows(
                'SELECT `riID` FROM `remoteImages` WHERE `riRemoteServerID` = :s AND `riRemoteImageID` = :r',
                [':s' => (int)$row['rsID'], ':r' => $remoteID]
            )) {
                throw new \Exception(_('This image is picked already.'), HTTPResponseCodes::HTTP_CONFLICT);
            }
            $definition = self::_grantImage($row, $token, $remoteID);
            $ids = [];
            foreach ([
                'osID' => ['OS', _('This server has no operating system named %s.')],
                'imageTypeID' => ['ImageType', _('This server has no image type named %s.')],
                'imagePartitionTypeID' => ['ImagePartitionType', _('This server has no partition type named %s.')]
            ] as $key => $meta) {
                $unresolved = [];
                $found = self::resolveAssociationIds($meta[0], 'name', [(string)($definition[$key] ?? '')], $unresolved);
                if ([] === $found) {
                    throw new \Exception(
                        sprintf(
                            $meta[1],
                            (string)($definition[$key] ?? '')
                        ),
                        HTTPResponseCodes::HTTP_CONFLICT
                    );
                }
                $ids[$key] = $found[0];
            }
            $format = (int)($definition['format'] ?? 0);
            $compress = (int)($definition['compress'] ?? 6);
            $wasEnabled = (int)(1 === (int)($definition['isEnabled'] ?? 1));
            $groupID = (int)$row['rsStorageGroupID'];
            $created = self::$DB->retryTransaction(
                function () use ($name, $path, $definition, $ids, $format, $compress, $groupID, $row, $remoteID, $listed, $wasEnabled, $auto) {
                    $Image = (new Image())
                        ->set('name', $name)
                        ->set('description', (string)($definition['description'] ?? ''))
                        ->set('osID', $ids['osID'])
                        ->set('path', $path)
                        ->set('imageTypeID', $ids['imageTypeID'])
                        ->set('imagePartitionTypeID', $ids['imagePartitionTypeID'])
                        ->set('format', $format >= Image::FORMAT_MIN && $format <= Image::FORMAT_MAX ? $format : 0)
                        ->set('compress', $compress >= 0 && $compress <= 22 ? $compress : 6)
                        ->set('isEnabled', 0)
                        ->set('allowRemotePull', 0)
                        ->addGroup([$groupID]);
                    // The architecture, sector size, size and capture time of
                    // the source image (#3050). A key the source did not send
                    // stays unset.
                    foreach (RemotePull::imageMetadata($definition) as $key => $value) {
                        $Image->set($key, $value);
                    }
                    if (!self::savePlainInsert($Image, _('Add image failed!'))) {
                        throw new \Exception(_('Add image failed!'), HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR);
                    }
                    Image::setPrimaryGroup($groupID, $Image->get('id'));
                    $Link = (new RemoteImage())
                        ->set('remoteServerID', (int)$row['rsID'])
                        ->set('remoteImageID', $remoteID)
                        ->set('remoteName', (string)$listed['name'])
                        ->set('localImageID', (int)$Image->get('id'))
                        ->set('auto', $auto)
                        ->set('pullRequested', 1)
                        ->set('wasEnabled', $wasEnabled)
                        ->set('state', RemoteImage::STATE_NEW)
                        ->set('message', '');
                    if (!$Link->save()) {
                        throw new \Exception(_('The link could not be saved.'), HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR);
                    }
                    return (int)$Image->get('id');
                }
            );
            Audit::identify('remoteserver', (int)$row['rsID'], $name);
            Audit::markOutcome(Audit::ALLOWED, 'picked ' . $listed['name'] . ' as image ' . $created);
            self::_sendDone(
                _('Image created. It is pulled at the next pass.'),
                _('Pull Pick Success'),
                ['imageid' => $created]
            );
        } catch (\PDOException $e) {
            // A database error: its text is for the log, not the page (#3490).
            self::logFault('Remote image not added: ' . $e->getMessage());
            self::sendFail(new \Exception(_('Add image failed!')), _('Pull Pick Fail'));
        } catch (\Exception $e) {
            self::sendFail($e, _('Pull Pick Fail'));
        }
    }
    /**
     * Serves the names of the host groups a source exports (slice 3c).
     *
     * The token needs group.view on the source. A live, pinned request.
     *
     * @return void
     */
    public function getRemoteGroups()
    {
        header('Content-type: application/json');
        try {
            $row = self::_serverRow((int)self::requestParam('id', 0));
            $token = self::_readyToken($row);
            $data = [];
            foreach (self::_exportRowsOf($row, $token, 'group', '') as $group) {
                $name = (string)($group['name'] ?? '');
                if ('' !== $name) {
                    $data[] = ['name' => $name];
                }
            }
            // The sites a Pull group may put the group and its hosts in
            // (#2867). Empty while the install has no real site.
            static::jsonSend(
                HTTPResponseCodes::HTTP_SUCCESS,
                (string)json_encode(
                    ['data' => $data, 'sites' => Site::importDestinationSites()]
                )
            );
        } catch (\Exception $e) {
            self::sendFail($e, _('Source Groups Fail'));
        }
    }
    /**
     * The setup checklist of a server: what a pull from it needs.
     *
     * Sets nothing but the contact status of the server, and that only when
     * the source accepts the token (#3451): a missing step names what to do and links
     * to the existing page, on the source or here. On the source: the pin,
     * the image list and two exports narrowed to a group name no one has, so
     * a 404 proves the token may read groups and hosts. Here: the storage
     * group master, its free space and the replicator switches.
     *
     * Each check: level (ok, warn or fail), side (source or here), message,
     * and for a missing step fix and link.
     *
     * @return void
     */
    public function testServer()
    {
        header('Content-type: application/json');
        try {
            $row = self::_serverRow((int)self::requestParam('id', 0));
            $checks = [];
            $add = function (string $level, string $side, string $message, string $fix = '', string $link = '') use (&$checks) {
                $checks[] = ['level' => $level, 'side' => $side, 'message' => $message, 'fix' => $fix, 'link' => $link];
            };
            $url = rtrim(trim((string)$row['rsURL']), '/');
            // Pages on the source. rsURL passed urlAllowed(), so it is https.
            $sourceImages = $url . '/management/index.php?node=image&sub=list';
            $sourceUsers = $url . '/management/index.php?node=user&sub=list';
            $reachable = false;
            if (null === RemotePull::urlAllowed($url)) {
                $add('fail', 'here', _('The address of this server is not allowed.'), _('Edit the server and give its https address.'));
                $sourceImages = $sourceUsers = '';
            } elseif ('' === (string)$row['rsPin']) {
                $add('fail', 'here', _('The pin of the source is not confirmed.'), _('Click Confirm pin on this card.'));
            } else {
                $pin = static::currentPin($url);
                if ('' === $pin) {
                    $add('fail', 'source', _('The source does not answer on its address.'), _('Check that the source is on, and that its web server answers over https.'));
                } elseif (!hash_equals((string)$row['rsPin'], $pin)) {
                    $add('fail', 'source', _('The source presents a different pin.'), _('Ask the source administrator whether its certificate changed, then confirm the new pin.'));
                } else {
                    $reachable = true;
                    $add('ok', 'source', _('The source answers with the confirmed pin.'));
                }
            }
            $token = null;
            if (!self::_hasToken($row)) {
                $add('fail', 'here', _('No token is saved.'), _('On the source, create an API token for a user that holds imagetransfer.pull. Then paste it on this card and click Save token and test.'), $sourceUsers);
            } else {
                $token = RemoteSecret::decrypt((string)$row['rsTokenCipher']);
                if (null === $token) {
                    $add('fail', 'here', _('The saved token cannot be read.'), _('Paste the token on this card again and click Save token and test.'));
                }
            }
            if ($reachable && null !== $token) {
                try {
                    $listed = self::_list($row, $token);
                    try {
                        RemotePull::recordContact((int)$row['rsID']);
                    } catch (\PDOException $e) {
                        // A fault here, not at the source.
                        self::logFault('Remote server contact not recorded: ' . $e->getMessage());
                    }
                    $ready = count(array_filter(array_column($listed, 'transferable')));
                    $message = sprintf(
                        _('The source accepts the token. It offers %1$d images, %2$d ready to pull.'),
                        count($listed),
                        $ready
                    );
                    if ($ready > 0) {
                        $add('ok', 'source', $message);
                    } else {
                        $add('warn', 'source', $message, _('On the source, tick Allow remote pull on each image to share.'), $sourceImages);
                    }
                } catch (\Exception $e) {
                    $add(
                        'fail',
                        'source',
                        $e->getMessage(),
                        _('On the source, the token\'s user needs imagetransfer.pull, and the API must be on. If a role of that user has Allowed Networks, the list must hold the address of this server.'),
                        $sourceUsers
                    );
                }
                // Pull group reads both exports. A name no one has answers
                // 404 with an error body when the token may read the class;
                // a 401 or 403 (409 here) when it may not. Anything else, such
                // as a source that ignores ?group=, cannot be judged.
                $probe = bin2hex(random_bytes(16));
                $groupReadable = false;
                foreach (['group' => 'group.view', 'host' => 'host.view'] as $class => $perm) {
                    try {
                        $answer = json_decode(
                            self::_request($row, $token, '/api/v1/' . $class . '/export?group=' . $probe, 'GET', 404, 65536),
                            true
                        );
                        if (is_array($answer) && isset($answer['error'])) {
                            $add('ok', 'source', sprintf(_('The token can read %s for Pull group.'), $perm));
                            $groupReadable = $groupReadable || 'group' === $class;
                        } else {
                            $add('warn', 'source', sprintf(_('The source did not answer as expected for %s. Pull group may not work.'), $perm));
                        }
                    } catch (\Exception $e) {
                        if (HTTPResponseCodes::HTTP_CONFLICT === $e->getCode()) {
                            $add(
                                'warn',
                                'source',
                                sprintf(_('The token cannot read %s. Only Pull group needs it.'), $perm),
                                sprintf(_('On the source, give the token\'s user %s.'), $perm),
                                $sourceUsers
                            );
                        } else {
                            $add(
                                'warn',
                                'source',
                                sprintf(_('%1$s could not be checked: %2$s'), $perm, $e->getMessage()),
                                _('A source on an older FOG release cannot be checked for this. Update the source.')
                            );
                        }
                    }
                }
                // group.view alone is not enough on a source with sites: a
                // user in no site, or in a site that holds no groups, reads
                // an empty list with no error. Count what the token sees.
                if ($groupReadable) {
                    try {
                        $seen = count(self::_exportRowsOf($row, $token, 'group', ''));
                        if ($seen > 0) {
                            $add('ok', 'source', sprintf(ngettext('The token sees %d group on the source for Pull group.', 'The token sees %d groups on the source for Pull group.', $seen), $seen));
                        } else {
                            $add(
                                'warn',
                                'source',
                                _('The token sees no groups on the source, so Pull group has nothing to offer.'),
                                _('If the source uses sites, put the token\'s user in a site that holds the groups to pull. A user in no site sees none.'),
                                $sourceUsers
                            );
                        }
                    } catch (\Exception $e) {
                        $add('warn', 'source', sprintf(_('The groups on the source could not be counted: %s'), $e->getMessage()));
                    }
                }
            }
            $groupID = (int)$row['rsStorageGroupID'];
            $master = RemotePull::localMaster($groupID, $why);
            if (null === $master) {
                $add(
                    'fail',
                    'here',
                    $why ?? _('The master node of the storage group is not on this machine.'),
                    // $why names the settings to set on the node's own page.
                    null !== $why
                        ? _('Fill in the settings that this check names on the page of the node, then run the check again.')
                        : _('Pick a storage group whose master node is this server, or make this server its master.'),
                    null !== $why
                        ? '?node=storagenode&sub=list'
                        : '?node=storagegroup&sub=edit&id=' . $groupID
                );
            } else {
                $root = ImagePull::rootOf($master);
                $free = @disk_free_space($root);
                $add(
                    'ok',
                    'here',
                    false === $free
                        ? sprintf(_('The master node is on this machine. The free space of %s cannot be read.'), $root)
                        : sprintf(
                            _('The master node is on this machine, with %1$s free in %2$s. A pull needs about the size of the largest image.'),
                            self::formatByteSize((float)$free),
                            $root
                        )
                );
            }
            $off = [];
            foreach (['SYNCREPLICATORGLOBALENABLED', 'SYNCREPLICATORIMAGESENABLED'] as $key) {
                $value = self::getSetting($key);
                if (null !== $value && (int)$value < 1) {
                    $off[] = $key;
                }
            }
            if ([] === $off) {
                $add('ok', 'here', _('Image replication is on, so FOGSyncReplicator pulls.'));
            } else {
                $add(
                    'fail',
                    'here',
                    sprintf(_('Image replication is off: %s. Nothing is pulled.'), implode(', ', $off)),
                    _('Turn these settings on in FOG Settings.'),
                    // Filtered to the first setting that is off. With both
                    // off, that is the master switch, SYNCREPLICATORGLOBALENABLED;
                    // Test names the other one again once it is on.
                    '?node=about&sub=settings&search=' . $off[0]
                );
            }
            static::jsonSend(
                HTTPResponseCodes::HTTP_SUCCESS,
                (string)json_encode(['data' => $checks])
            );
        } catch (\Exception $e) {
            self::sendFail($e, _('Server Test Fail'));
        }
    }
    /**
     * Dispatch anchor for sub=pullgroup. A GET never does the work.
     *
     * @return void
     */
    public function pullgroup()
    {
        self::methodNotAllowed();
    }
    /**
     * Pulls one host group and its hosts from a source (ADR 0055 D10).
     *
     * One-shot. The source's group/export and host/export, narrowed to the
     * group, go through this server's own import, group first so the hosts
     * join it. The import skips a name that exists and never overwrites.
     * Needs remoteserver.edit (the route) AND group.create and host.create
     * (here), the permissions the two imports need.
     *
     * An optional `site` puts the group and every host in that site instead
     * of the source's site names (#2867), so a user with several sites can
     * pull. The site must pass Site::assertCanManage().
     *
     * @return void
     */
    public function pullgroupPost()
    {
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            if (Authorization::refuses('group.create')
                || Authorization::refuses('host.create')
            ) {
                throw new \Exception(
                    _('You do not have permission to perform this action.'),
                    HTTPResponseCodes::HTTP_FORBIDDEN
                );
            }
            $row = self::_serverRow((int)self::requestParam('id', 0));
            $token = self::_readyToken($row);
            $name = trim((string)self::requestParam('group', ''));
            if ('' === $name) {
                throw new \Exception(
                    _('Choose a group.'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
            // The rows are filtered here as well: a source from before slice
            // 3c ignores ?group= and answers with every row.
            $groups = array_values(array_filter(
                self::_exportRowsOf($row, $token, 'group', $name),
                function ($r) use ($name) {
                    return $name === (string)($r['name'] ?? '');
                }
            ));
            $hosts = array_values(array_filter(
                self::_exportRowsOf($row, $token, 'host', $name),
                function ($r) use ($name) {
                    $links = self::parseAssociationCell((string)($r['associations'] ?? ''));
                    return in_array($name, $links['groups'] ?? [], true);
                }
            ));
            if (1 !== count($groups)) {
                throw new \Exception(
                    _('The source has no group with this name.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            // The destination site the user chose (#2867), or 0 to keep the
            // source's site names. Checked by the same gate the import uses,
            // before anything is written. The import checks it again per row.
            $siteID = (int)self::requestParam('site', 0);
            $siteName = '';
            if ($siteID > 0) {
                // The gate first: a site id that does not exist then answers
                // a restricted user the same 403 as a site that is not theirs,
                // so the answer does not tell which ids exist.
                Site::assertCanManage([$siteID], 'group.create');
                $site = new Site($siteID);
                if (!$site->isValid()) {
                    throw new \Exception(
                        _('The selected site no longer exists'),
                        HTTPResponseCodes::HTTP_BAD_REQUEST
                    );
                }
                $siteName = (string)$site->get('name');
            }
            // A host joins the pulled group only: its other source groups
            // would match local groups of the same name, and their snapins.
            // A chosen site replaces the source's site on the group and on
            // every host.
            $relink = function (array $row, array $set) {
                $links = self::parseAssociationCell((string)($row['associations'] ?? ''));
                $cell = [];
                foreach (array_filter($set + $links) as $label => $values) {
                    $cell[] = $label . ':' . implode('|', array_map([self::class, 'escapeAssociationValue'], $values));
                }
                $row['associations'] = implode(';', $cell);
                return $row;
            };
            $siteSet = '' === $siteName ? [] : ['site' => [$siteName]];
            foreach ($hosts as $i => $host) {
                $hosts[$i] = $relink($host, ['groups' => [$name]] + $siteSet);
            }
            // Membership comes from the hosts that import successfully.
            // A group export's host names can otherwise attach a local host
            // that the host import then refuses as a duplicate.
            $groups[0] = $relink($groups[0], ['hosts' => []] + $siteSet);
            // Both imports or neither: a refused host import (a site rule)
            // must not leave the group behind, and a group that was not
            // stored must not leave its hosts. A host row that fails alone
            // does not stop the others.
            $messages = self::$DB->transaction(
                function () use ($groups, $hosts) {
                    $messages = [];
                    foreach (['group' => $groups, 'host' => $hosts] as $class => $rows) {
                        if ([] === $rows) {
                            continue;
                        }
                        // The name-to-id maps are per request. Two imports run
                        // in this one, so each starts cold and sees the rows
                        // the first wrote.
                        self::$associationMaps = [];
                        $page = Route::importExportPage($class, 'import');
                        if (null === $page) {
                            throw new \Exception(
                                _('The import is not available.'),
                                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                            );
                        }
                        list($code, $answer) = $page->importText(
                            (string)json_encode(
                                ['format' => 'fog-export', 'version' => 1, 'type' => $class, 'rows' => $rows]
                            ),
                            true
                        );
                        if ($code >= 400) {
                            throw new \Exception(
                                (string)($answer['error'] ?? _('The import failed.')),
                                $code
                            );
                        }
                        // Each import's answer starts with its counts
                        // (#3165), so say which import they belong to.
                        $message = ('group' === $class ? _('Groups') : _('Hosts'))
                            . ': ' . (string)($answer['msg'] ?? $answer['warning'] ?? '');
                        // The group row failed, and no group with its name was
                        // here before: the hosts have nothing to join (#4508).
                        if ('group' === $class && !(new GroupManager())->exists($rows[0]['name'])) {
                            throw new \Exception($message, HTTPResponseCodes::HTTP_BAD_REQUEST);
                        }
                        $messages[] = $message;
                    }
                    return $messages;
                }
            );
            Audit::identify('remoteserver', (int)$row['rsID'], (string)$row['rsName']);
            static::jsonSend(
                HTTPResponseCodes::HTTP_ACCEPTED,
                (string)json_encode(
                    [
                        // One line block per import: each answer is lines.
                        'msg' => trim(implode("\n", $messages)),
                        'title' => _('Pull Group Success')
                    ]
                )
            );
        } catch (\Exception $e) {
            self::sendFail($e, _('Pull Group Fail'));
        }
    }
    /**
     * Refuses the generic export. No export of this node is offered.
     *
     * @return void
     */
    public function export()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic export list.
     *
     * @return void
     */
    public function getExportList()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic export download.
     *
     * @return void
     */
    public function exportAll()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic JSON export.
     *
     * @param string $scopeClass unused
     * @param bool   $truncated  unused
     *
     * @return string never returns
     */
    public function exportJson(string $scopeClass, bool &$truncated): string
    {
        self::_notFound();
        return '';
    }
    /**
     * Refuses the one-row export (FOGPage::exportRow(), ADR 0055): a server
     * row holds a token cipher and never leaves by an export.
     *
     * @param int $id unused
     *
     * @return array|null never returns
     */
    public function exportRow(int $id): ?array
    {
        self::_notFound();
        return null;
    }
    /**
     * Refuses the generic import form.
     *
     * @return void
     */
    public function import()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic import.
     *
     * @return void
     */
    public function importPost()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic import text.
     *
     * @param string $text   unused
     * @param bool   $isJson unused
     *
     * @return array never returns
     */
    public function importText(string $text, bool $isJson): array
    {
        self::_notFound();
        return [];
    }
    /**
     * Refuses the generic delete.
     *
     * @return void
     */
    public function delete()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic bulk delete. sub=deleteserver is the delete.
     *
     * @return void
     */
    public function deletemulti()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic AD info read.
     *
     * @return void
     */
    public function adInfo()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic kernel fetch.
     *
     * @return void
     */
    public function kernelfetch()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic init fetch.
     *
     * @return void
     */
    public function initrdfetch()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic client configure.
     *
     * @return void
     */
    public function configure()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic client authorize.
     *
     * @return void
     */
    public function authorize()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic client info request.
     *
     * @return void
     */
    public function requestClientInfo()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic clear of a host's client key.
     *
     * @return void
     */
    public function clearAES()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic clear of power management tasks.
     *
     * @return void
     */
    public function clearPMTasks()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic wake on LAN.
     *
     * @return void
     */
    public function wakeEmUp()
    {
        self::_notFound();
    }
    /**
     * Refuses the generic power management form.
     *
     * @param bool $ondemand unused
     *
     * @return void
     */
    public function newPMDisplay($ondemand = false)
    {
        self::_notFound();
    }
    /**
     * Refuses the generic search across every class.
     *
     * @return string never returns
     */
    public function unisearch()
    {
        self::_notFound();
        return '';
    }
    /**
     * Answers a generic sub this page does not offer.
     *
     * @return void
     */
    private static function _notFound()
    {
        header('Content-type: application/json');
        static::jsonSend(
            HTTPResponseCodes::HTTP_NOT_FOUND,
            (string)json_encode(
                ['error' => _('Not found'), 'title' => _('Remote FOG Servers')]
            )
        );
    }
    /**
     * The pin of the key a source presents now. A test replaces it.
     *
     * @param string $url The source web root.
     *
     * @return string the pin, or ''
     */
    protected static function currentPin(string $url): string
    {
        return FosTlsPin::remotePin($url);
    }
    /**
     * The state of a server row, for the page.
     *
     * @param array $row The remoteServers row.
     *
     * @return string pin_new, pin_changed, needs_token or ready
     */
    private static function _stateOf(array $row): string
    {
        if ('' === (string)$row['rsPin']) {
            return RemoteServer::STATE_PIN_NEW;
        }
        if ('' !== (string)$row['rsPendingPin'] && (string)$row['rsPendingPin'] !== (string)$row['rsPin']) {
            return RemoteServer::STATE_PIN_CHANGED;
        }
        return self::_hasToken($row) ? RemoteServer::STATE_READY : RemoteServer::STATE_NEEDS_TOKEN;
    }
    /**
     * Whether a server row holds a token cipher.
     *
     * @param array $row The remoteServers row.
     *
     * @return bool
     */
    private static function _hasToken(array $row): bool
    {
        return null !== $row['rsTokenCipher'] && '' !== (string)$row['rsTokenCipher'];
    }
    /**
     * One server row.
     *
     * @param int $id The server.
     *
     * @throws \Exception 404 when there is none.
     *
     * @return array
     */
    private static function _serverRow(int $id): array
    {
        $rows = RemotePull::rows('SELECT * FROM `remoteServers` WHERE `rsID` = :id', [':id' => $id]);
        if ([] === $rows) {
            throw new \Exception(_('No such server.'), HTTPResponseCodes::HTTP_NOT_FOUND);
        }
        return $rows[0];
    }
    /**
     * One link row, for an action on it.
     *
     * The action changes the local image, so that image is checked like the
     * image page.
     *
     * @param int $id The remoteImages row.
     *
     * @throws \Exception 404 when there is none, 403 when the caller could
     *                    not open the local image.
     *
     * @return array
     */
    private static function _linkRow(int $id): array
    {
        $rows = RemotePull::rows('SELECT * FROM `remoteImages` WHERE `riID` = :id', [':id' => $id]);
        if ([] === $rows) {
            throw new \Exception(_('No such linked image.'), HTTPResponseCodes::HTTP_NOT_FOUND);
        }
        if (!Authorization::objectInScope('image', (int)$rows[0]['riLocalImageID'])) {
            throw new \Exception(
                _('You do not have permission to perform this action.'),
                HTTPResponseCodes::HTTP_FORBIDDEN
            );
        }
        return $rows[0];
    }
    /**
     * The saved token of a server that is ready to be asked.
     *
     * @param array $row The remoteServers row.
     *
     * @throws \Exception 409 when the pin is not confirmed or no token is
     *                    saved, 500 when the token cannot be read.
     *
     * @return string
     */
    private static function _readyToken(array $row): string
    {
        if ('' === (string)$row['rsPin'] || !self::_hasToken($row)) {
            throw new \Exception(
                _('Confirm the pin and save a token first.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        $token = RemoteSecret::decrypt((string)$row['rsTokenCipher']);
        if (null === $token) {
            throw new \Exception(
                _('The saved token cannot be read. Save it again.'),
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
            );
        }
        return $token;
    }
    /**
     * Checks the fields of a server form.
     *
     * @param string $name    The name.
     * @param string $url     The web address, with no trailing slash.
     * @param int    $groupID The storage group.
     * @param int    $ownID   The server being edited; 0 for a new one.
     * @param bool   $checkUrl   Check the address (false: it did not change).
     * @param bool   $checkGroup Check the group (false: it did not change).
     *
     * @throws \Exception 400 or 409.
     *
     * @return void
     */
    private static function _checkServerFields(
        string $name,
        string $url,
        int $groupID,
        int $ownID,
        bool $checkUrl = true,
        bool $checkGroup = true
    ): void {
        self::_checkName($name, 255, _('The name must be 1 to 255 characters.'));
        if ($checkUrl && (strlen($url) > 255 || null === RemotePull::urlAllowed($url))) {
            throw new \Exception(
                _('The address must be an https address of another machine, with no user name in it.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        if ([] !== RemotePull::rows(
            'SELECT `rsID` FROM `remoteServers` WHERE `rsName` = :n AND `rsID` <> :id',
            [':n' => $name, ':id' => $ownID]
        )) {
            throw new \Exception(
                sprintf(_('A server named %s exists already.'), $name),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        if ($checkGroup && null === RemotePull::localMaster($groupID, $why)) {
            throw new \Exception(
                $why ?? _('The master node of this storage group is not on this machine.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
    }
    /**
     * A request to a source: pinned to the confirmed pin, with the Bearer
     * token. A body is read to a bound and never returned whole on a failure.
     *
     * @param array  $row    The remoteServers row.
     * @param string $token  The token in the clear.
     * @param string $path   The path under the web root.
     * @param string $method GET or POST.
     * @param int    $okCode The status whose body is kept.
     * @param int    $max    The largest body read.
     *
     * @throws \Exception The failure, with the cause and no response body.
     *
     * @return string the body
     */
    private static function _request(array $row, string $token, string $path, string $method, int $okCode, int $max): string
    {
        $url = rtrim(trim((string)$row['rsURL']), '/');
        $checked = RemotePull::urlAllowed($url);
        if (null === $checked) {
            throw new \Exception(
                _('The address of this server is not allowed.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        $body = '';
        $options = RemotePull::curlOptions((string)$row['rsPin'], $checked, $token, ['Accept: application/json'])
            + [CURLOPT_TIMEOUT => self::REQUEST_TIMEOUT];
        if ('POST' === $method) {
            $options += [CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_POSTFIELDS => ''];
        }
        $answer = ImagePull::fetch(
            $url . $path,
            $options,
            function ($chunk, $status) use (&$body, $okCode, $max) {
                if ($okCode !== $status || strlen($body) + strlen($chunk) > $max) {
                    return false;
                }
                $body .= $chunk;
                return true;
            }
        );
        $status = (int)($answer['status'] ?? 0);
        $errno = (int)($answer['errno'] ?? 0);
        $error = (string)($answer['error'] ?? '');
        if (RemotePull::CURLE_PIN === $errno) {
            throw new \Exception(
                _('The key of the source server does not match the confirmed pin.'),
                HTTPResponseCodes::HTTP_BAD_GATEWAY
            );
        }
        if (401 === $status || 403 === $status) {
            throw new \Exception(
                sprintf(_('The source server refused the token (HTTP %d).'), $status),
                // 409, not the source's code: a 401 or 403 here would read as
                // this server refusing the administrator.
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        if ($okCode !== $status || '' !== $error) {
            // The cause only: a response body can hold anything. A status the
            // pull did not expect comes first: the body callback refuses that
            // answer, so curl's own error then only says the write stopped.
            if (0 === $status || $okCode === $status) {
                if (23 === $errno) {
                    // CURLE_WRITE_ERROR with the expected status: the body
                    // ran past $max and the callback stopped it.
                    throw new \Exception(
                        _('The source server sent a larger answer than this server accepts.'),
                        HTTPResponseCodes::HTTP_BAD_GATEWAY
                    );
                }
                $cause = '' !== $error ? $error : 'HTTP ' . $status;
            } else {
                $cause = 'HTTP ' . $status;
            }
            throw new \Exception(
                sprintf(
                    _('The source server did not answer as expected: %s'),
                    mb_substr($cause, 0, 200)
                ),
                in_array($status, [404, 409], true) ? $status : HTTPResponseCodes::HTTP_BAD_GATEWAY
            );
        }
        return $body;
    }
    /**
     * The rows of a source's fog-export document for one class.
     *
     * @param array  $row   The remoteServers row.
     * @param string $token The token in the clear.
     * @param string $class 'group' or 'host'.
     * @param string $group A group name to narrow to, or '' for every row.
     *
     * @throws \Exception When the document cannot be read, or the source
     *                    cut it short: a part of a group is never imported.
     *
     * @return array
     */
    private static function _exportRowsOf(array $row, string $token, string $class, string $group): array
    {
        $path = '/api/v1/' . $class . '/export'
            . ('' === $group ? '' : '?group=' . rawurlencode($group));
        $doc = json_decode(
            self::_request($row, $token, $path, 'GET', 200, self::EXPORT_MAX),
            true
        );
        if (!is_array($doc) || 'fog-export' !== ($doc['format'] ?? null)
            || !is_array($doc['rows'] ?? null)
        ) {
            throw new \Exception(
                _('The source server sent an export that cannot be read.'),
                HTTPResponseCodes::HTTP_BAD_GATEWAY
            );
        }
        if (!empty($doc['truncated']) && '' !== $group) {
            throw new \Exception(
                _('The source server cut the export short. Nothing was imported.'),
                HTTPResponseCodes::HTTP_BAD_GATEWAY
            );
        }
        return array_values(array_filter($doc['rows'], 'is_array'));
    }
    /**
     * The images a source lists.
     *
     * @param array  $row   The remoteServers row.
     * @param string $token The token in the clear.
     *
     * @throws \Exception When the list cannot be read.
     *
     * @return array each: id, name, generation, size, transferable
     */
    private static function _list(array $row, string $token): array
    {
        $doc = json_decode(
            self::_request($row, $token, '/api/v1/imagetransfer', 'GET', 200, RemotePull::LIST_MAX),
            true
        );
        if (!is_array($doc) || !is_array($doc['data'] ?? null)) {
            throw new \Exception(
                _('The source server sent a list that cannot be read.'),
                HTTPResponseCodes::HTTP_BAD_GATEWAY
            );
        }
        $out = [];
        foreach ($doc['data'] as $item) {
            if (is_array($item) && RemotePull::isStorableID($item['id'] ?? null)) {
                $out[] = [
                    'id' => $item['id'],
                    'name' => (string)($item['name'] ?? ''),
                    'generation' => (int)($item['generation'] ?? 0),
                    'size' => (int)($item['size'] ?? 0),
                    'transferable' => !empty($item['transferable'])
                ];
            }
        }
        return $out;
    }
    /**
     * The image definition of a grant: what the source exports for the image.
     *
     * The grant itself is checked as the pass checks one (RemotePull::
     * grantFromBody()) and is not kept: the pass asks for its own.
     *
     * @param array  $row      The remoteServers row.
     * @param string $token    The token in the clear.
     * @param int    $remoteID The image on the source.
     *
     * @throws \Exception When no usable grant comes.
     *
     * @return array
     */
    private static function _grantImage(array $row, string $token, int $remoteID): array
    {
        $body = self::_request($row, $token, '/api/v1/imagetransfer/' . $remoteID, 'POST', 201, RemotePull::GRANT_MAX);
        $doc = json_decode($body, true);
        if (null === RemotePull::grantFromBody($body) || !is_array($doc['image'] ?? null)) {
            throw new \Exception(
                _('The source sent a grant that cannot be used.'),
                HTTPResponseCodes::HTTP_BAD_GATEWAY
            );
        }
        return $doc['image'];
    }
    /**
     * One row of the source image table: the listed image, its link, and the
     * defaults the pull form shows.
     *
     * @param array      $item The listed image.
     * @param array|null $link The remoteImages row, if linked.
     * @param string     $root The target storage root.
     *
     * @return array
     */
    private static function _imageRow(array $item, ?array $link, string $root): array
    {
        $row = $item + ['link' => null];
        if (null !== $link) {
            $row['link'] = [
                'id' => (int)$link['riID'],
                'imageID' => (int)$link['riLocalImageID'],
                'state' => (string)$link['riState'],
                'message' => (string)$link['riMessage'],
                'auto' => (int)$link['riAuto'],
                'lastSuccess' => (string)$link['riLastSuccess']
            ];
            return $row;
        }
        $row['defaultName'] = self::_freeName($item['name']);
        $row['defaultPath'] = self::_freePath($item['name'], $root);
        return $row;
    }
    /**
     * A local image name that is free: the source name, then with a number.
     * Never longer than IMAGE_NAME_MAX: the name is cut, and the number fits
     * inside the limit.
     *
     * @param string $name The source name.
     *
     * @return string
     */
    private static function _freeName(string $name): string
    {
        $try = mb_substr($name, 0, self::IMAGE_NAME_MAX);
        for ($i = 2; $i < 1000; $i++) {
            if (!self::_imageNameTaken($try)) {
                return $try;
            }
            $suffix = ' (' . $i . ')';
            $try = mb_substr($name, 0, self::IMAGE_NAME_MAX - mb_strlen($suffix)) . $suffix;
        }
        return $try;
    }
    /**
     * Whether a local image has this name.
     *
     * @param string $name The image name.
     *
     * @return bool
     */
    private static function _imageNameTaken(string $name): bool
    {
        return [] !== RemotePull::rows('SELECT `imageID` FROM `images` WHERE `imageName` = :n', [':n' => $name]);
    }
    /**
     * The pin of the key a source presents, which must be a pin.
     *
     * @param string $url The source web root.
     *
     * @throws \Exception 502 when the key cannot be read.
     *
     * @return string the pin
     */
    private static function _readablePin(string $url): string
    {
        $pin = static::currentPin($url);
        if (!FosTlsPin::isPin($pin)) {
            throw new \Exception(
                _('The TLS key of the source server could not be read. Check the address and that the server answers on HTTPS.'),
                HTTPResponseCodes::HTTP_BAD_GATEWAY
            );
        }
        return $pin;
    }
    /**
     * Checks that a name is not empty and not longer than a column holds.
     *
     * @param string $name     The name.
     * @param int    $max      The longest name, in characters.
     * @param string $message  The answer for a name that fails.
     * @param int    $overCode The status for a name that is too long.
     *
     * @throws \Exception 400 for an empty name, $overCode for a long one.
     *
     * @return void
     */
    private static function _checkName(string $name, int $max, string $message, int $overCode = HTTPResponseCodes::HTTP_BAD_REQUEST): void
    {
        if ('' === $name) {
            throw new \Exception($message, HTTPResponseCodes::HTTP_BAD_REQUEST);
        }
        if (mb_strlen($name) > $max) {
            throw new \Exception($message, $overCode);
        }
    }
    /**
     * Whether a server has a linked image.
     *
     * @param int $serverID The server.
     *
     * @return bool
     */
    private static function _hasLinks(int $serverID): bool
    {
        return [] !== RemotePull::rows(
            'SELECT `riID` FROM `remoteImages` WHERE `riRemoteServerID` = :s LIMIT 1',
            [':s' => $serverID]
        );
    }
    /**
     * Saves an object of this feature.
     *
     * @param \FOG\Base\FOGController $item The object, with its changes set.
     *
     * @throws \Exception 500 when the save fails.
     *
     * @return void
     */
    private static function _save($item): void
    {
        try {
            $saved = $item->save();
        } catch (DuplicateKey $e) {
            // An update onto a taken name (a race with another admin). The
            // sentence names the field, never the table, the key or the value.
            throw new \Exception(
                $e->sentence(),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        if (!$saved) {
            throw new \Exception(
                _('The change could not be saved.'),
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }
    /**
     * A local image path that is allowed: the source name made safe, then
     * with a number.
     *
     * @param string $name The source name.
     * @param string $root The target storage root.
     *
     * @return string
     */
    private static function _freePath(string $name, string $root): string
    {
        $safe = trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '_', $name), '._');
        if ('' === $safe) {
            $safe = 'image';
        }
        $try = $safe;
        for ($i = 2; $i < 1000; $i++) {
            if (null === RemotePull::localPathAllowed($try, $root)) {
                return $try;
            }
            $try = $safe . '-' . $i;
        }
        return $try;
    }
    /**
     * Sends the answer of a write that worked.
     *
     * @param string $msg   the message
     * @param string $title the title
     * @param array  $extra more fields of the answer
     *
     * @return void
     */
    private static function _sendDone($msg, $title, array $extra = [])
    {
        static::jsonSend(
            HTTPResponseCodes::HTTP_ACCEPTED,
            (string)json_encode(['msg' => $msg, 'title' => $title] + $extra)
        );
    }
}
