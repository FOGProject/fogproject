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
use FOG\Auth\SiteScope;
use FOG\Base\FOGPage;
use FOG\Boot\FosTlsPin;
use FOG\Exception\DuplicateKey;
use FOG\Items\APIToken;
use FOG\Items\AuditLog;
use FOG\Items\Printer;
use FOG\Items\RemoteImage;
use FOG\Items\RemoteServer;
use FOG\Items\Setting;
use FOG\Items\Site;
use FOG\Items\StorageNode;
use FOG\Items\User;
use FOG\Managers\GroupManager;
use FOG\Managers\UserManager;
use FOG\Net\ContentEndpoint;
use FOG\Net\ContentToken;
use FOG\Net\FirmwareCache;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Service\ImagePull;
use FOG\Service\RemoteHostSnapinApply;
use FOG\Service\RemoteHostAssignments;
use FOG\Service\RemoteHostPrinterApply;
use FOG\Service\RemoteSnapinSource;
use FOG\Service\RemoteApply;
use FOG\Service\RemoteApplySchedule;
use FOG\Service\RemoteImagePick;
use FOG\Service\RemotePrinterCatalog;
use FOG\Service\RemotePull;
use FOG\Service\RemoteSnapinPick;
use FOG\Util\ImageChunker;
use FOG\Util\RemoteSecret;
use FOG\Util\SharedSettings;
use FOG\Util\StoragePools;
use FOG\Util\TokenIssueForm;
use FOG\Util\UpdateInformation;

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
     * The longest image name, in characters.
     *
     * @var int
     */
    const IMAGE_NAME_MAX = RemoteImagePick::NAME_MAX;
    /**
     * The largest group or host export read from a source, in bytes.
     *
     * @var int
     */
    const EXPORT_MAX = 33554432;
    /**
     * The stock role the replication token card grants (named step
     * gh3043-remote-replication-role).
     *
     * @var string
     */
    const REPLICATION_ROLE = 'Remote Image Replication';
    /**
     * The permissions of that role, and of its token. Exactly these three:
     * what Test checks a source token for. Sorted, for the compare.
     *
     * @var array
     */
    const REPLICATION_PERMS = ['group.view', 'host.view', 'imagetransfer.pull'];
    /**
     * The account name prefix the card gives the API-only user.
     *
     * @var string
     */
    const REPLICATION_PREFIX = 'remote-pull-';
    /**
     * The settings that must be on before this server builds a chunk index:
     * the index itself, and the Image Verify service that builds it (#3602).
     *
     * @var string[]
     */
    const CHUNK_INDEX_KEYS = ['IMAGECHUNKINDEX', 'IMAGEVERIFYGLOBALENABLED'];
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
            if (null === self::_seenMaster((int)$groupID, $why)) {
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
        echo self::_replicationCard();
        $mayEdit = self::mayPost('remoteserver', 'editserver');
        // What pullgroupPost() checks: a pull of a group creates items here.
        $mayPullGroup = self::mayPost('remoteserver', 'pullgroup')
            && Authorization::can('group.create')
            && Authorization::can('host.create');
        // What the list, the map and the unlink of a printer check.
        $mayMapPrinter = self::mayPost('remoteserver', 'mapremoteprinter')
            && Authorization::can('printer.view');
        echo '<div id="remoteserver-cards"'
            . self::dataAttributes(
                [
                    // Which controls the script draws. Every one but Delete,
                    // Test and the two Show buttons posts to an edit sub.
                    'may-edit' => $mayEdit ? '1' : '',
                    'may-apply-export' => self::mayPost('remoteserver', 'applyexport') ? '1' : '',
                    'apply-schedule' => _('Scheduled Apply'),
                    'schedule-title' => _('Scheduled Apply'),
                    'schedule-enabled' => _('Enable scheduled Apply'),
                    'schedule-interval' => _('Interval in minutes'),
                    'schedule-hosts' => _('Hosts, MAC addresses, and inventory'),
                    'schedule-snapins' => _('Host Snapin assignments'),
                    'schedule-snapinChanges' => _('Snapin assignment changes'),
                    'schedule-snapinPending' => _('Snapin assignments to review'),
                    'schedule-snapinWithheld' => _('Hosts with Snapin assignments not shared'),
                    'schedule-snapins-unsupported' => _('The source does not offer host Snapin assignments.'),
                    'schedule-printers' => _('Host printer assignments'),
                    'schedule-printerChanges' => _('Printer assignments added'),
                    'schedule-printerPending' => _('Printer assignments to review'),
                    'schedule-printerWithheld' => _('Hosts with printer assignments not shared'),
                    'schedule-printers-unsupported' => _('The source does not offer host printer assignments.'),
                    'apply-image-assignments' => _('Apply host image assignments'),
                    'apply-host-settings' => _('Apply host deployment settings'),
                    'apply-host-settings-help' => _('Kernel, kernel arguments, primary disk, init, exit types, AD domain and OU. The source can change what these computers boot.'),
                    'may-apply-host-snapins' => self::mayPost('remoteserver', 'applyhostsnapins')
                        && Authorization::can('host.edit') && Authorization::can('snapin.view') ? '1' : '',
                    'apply-host-snapins' => _('Apply host Snapin assignments'),
                    'host-snapins-choose' => _('Choose a bound host'),
                    'host-snapins-preview' => _('Preview assignments'),
                    'host-snapins-add' => _('Add'),
                    'host-snapins-remove' => _('Remove'),
                    'host-snapins-enabled' => _('This enabled Snapin can run on this host with the next deployment. Confirm this assignment.'),
                    'host-snapins-pending' => _('Some Snapins need a confirmed, unchanged local Pick before they can be assigned.'),
                    'host-snapins-empty' => _('There are no changes to apply.'),
                    'host-snapins-none' => _('The source shared no Snapin list of a host that is bound here.'),
                    'may-apply-host-printers' => self::mayPost('remoteserver', 'applyhostprinters')
                        && Authorization::can('host.edit') && Authorization::can('printer.view') ? '1' : '',
                    'apply-host-printers' => _('Apply host printer assignments'),
                    'host-printers-pending' => _('These source printers need an available, confirmed local mapping:'),
                    'host-printers-none' => _('The source shared no printer list for a bound host. Check the source token and printer catalog permissions.'),
                    'schedule-groups' => _('Groups'),
                    'schedule-group-ids' => _('Source group IDs'),
                    'schedule-group-help' => _('Leave empty for all visible records. When hosts are selected, the chosen groups include their visible hosts.'),
                    'schedule-first' => _('Complete a successful manual Apply from this pairing before enabling a schedule.'),
                    'schedule-save' => _('Save schedule'),
                    'schedule-user' => _('Run as'),
                    'schedule-attempt' => _('Last attempt'),
                    'schedule-success' => _('Last success'),
                    'schedule-next' => _('Next due'),
                    'schedule-created' => _('Created'),
                    'schedule-updated' => _('Updated'),
                    'schedule-conflicts' => _('Conflicts'),
                    'schedule-pending' => _('Pending'),
                    'schedule-missing' => _('No longer visible'),
                    'schedule-unshared' => _('Image assignments not shared'),
                    'schedule-images-unsupported' => self::_imagesUnsupported(),
                    'schedule-settings-unsupported' => self::_settingsUnsupported(),
                    'schedule-state-off' => _('Off'),
                    'schedule-state-waiting' => _('Waiting'),
                    'schedule-state-due' => _('Due'),
                    'schedule-state-running' => _('Running'),
                    'schedule-state-success' => _('Successful'),
                    'schedule-state-review' => _('Completed with items to review'),
                    'schedule-state-retry' => _('Source or database unavailable. A retry is scheduled.'),
                    'schedule-state-fault' => sprintf(
                        _('The last run failed. A retry is scheduled, and the schedule pauses after %d failures.'),
                        RemoteApplySchedule::MAX_FAILURES
                    ),
                    'schedule-state-permission' => _('Paused because the user or permissions are unavailable.'),
                    'schedule-state-pairing' => _('Paused because the pairing changed or the source refused the request. Run a manual Apply, then save the schedule again.'),
                    'schedule-state-group' => _('Paused because a selected group is no longer in the source export.'),
                    'schedule-state-export' => _('Paused because the source export was invalid or incomplete several times.'),
                    'schedule-state-error' => _('Paused because the run failed several times. See fogsyncreplicator.log in the Log Viewer.'),
                    'schedule-choose-site' => _('Choose a site. You cannot manage the site that is set now.'),
                    'may-bind-host' => self::mayPost('remoteserver', 'bindexistinghost') && Authorization::can('host.edit') ? '1' : '',
                    'host-binding' => _('Existing host binding'),
                    'source-host-id' => _('Source host ID'),
                    'local-host-id' => _('Local host ID'),
                    'compare-hosts' => _('Compare hosts'),
                    'bind-host' => _('Bind existing host'),
                    'hosts-bound' => _('These hosts are bound to each other already. To undo it, click Release host binding.'),
                    'release-host' => _('Release host binding'),
                    'release-host-no-pairing' => _('Release a host whose pairing was deleted'),
                    'confirm-release-host' => _('Release this host so that it belongs to this server again?'),
                    'host-source' => _('Source host'),
                    'host-local' => _('Local host'),
                    'host-name' => _('Name'),
                    'host-macs' => _('MAC addresses'),
                    'host-uuid' => _('System UUID'),
                    'host-serial' => _('System serial number'),
                    'host-identity-warning' => _('The system UUID or serial number differs. I confirm these records are for the same host.'),
                    'host-binding-effect' => _('Binding stops this server from exporting the host as its own. The host does not change now. The next Apply from this source can change it.'),
                    'apply-sites' => json_encode(Site::importDestinationSites()),
                    'apply-export' => _('Apply source export'),
                    'apply-site' => _('Destination site for new records'),
                    'apply-no-site' => _('No destination site selected'),
                    'confirm-apply-export' => _('Apply the visible export from this source server?'),
                    'may-delete' => self::mayPost('remoteserver', 'deleteserver') ? '1' : '',
                    // A pull creates an image here, so this also checks what
                    // pickPost() checks.
                    'may-pull' => self::mayPost('remoteserver', 'pick')
                        && Authorization::can('image.create') ? '1' : '',
                    'may-pick-snapin' => self::mayPost('remoteserver', 'picksnapin')
                        && Authorization::can('snapin.create') ? '1' : '',
                    'show-snapins' => _('Show source snapins'),
                    'may-map-printer' => $mayMapPrinter ? '1' : '',
                    'may-create-printer' => Authorization::can('printer.create') ? '1' : '',
                    'show-printers' => _('Show source printers'),
                    'hide-printers' => _('Hide source printers'),
                    'map-printer' => _('Map printer'),
                    'create-printer' => _('Create a local printer'),
                    'col-printer-type' => _('Printer Type'),
                    'col-printer-driver' => _('Driver file on the source'),
                    'col-printer-config' => _('Settings file on the source'),
                    'col-printer-local' => _('Local printer'),
                    // The script writes the name of the type for %s.
                    'printer-type-unknown' => _('%s (not known on this server)'),
                    'printer-gone' => _('No longer on the source server'),
                    'printer-hidden' => _('A printer that you may not see'),
                    'printers-too-many' => _('The source sent too many printers to list.'),
                    'printer-form-failed' => _('The printer form could not be loaded. Close this dialog and try again.'),
                    'confirm-unlink-printer' => _('Unlink each source printer below? The local printer stays on this server.'),
                    // Why a button of the printer list is off.
                    'hint-one-printer' => _('Select one printer'),
                    'hint-printer-linked' => _('Select one or more printers that have a local printer'),
                    'hint-printer-hidden' => _('You may not see the local printer of this row. Ask an administrator to change it.'),
                    'hint-printer-type' => _('This server does not know this printer type. Update this FOG server.'),
                    'hint-printer-none' => _('There is no local printer to map to. Create one.'),
                    'pick-snapin' => _('Pick snapin'),
                    'snapin-file' => _('Local file name'),
                    'snapin-kind' => _('Snapin type'),
                    'normal-snapin' => _('Normal Snapin'),
                    'snapin-pack' => _('Snapin Pack'),
                    'snapin-run-with' => _('Run with'),
                    'snapin-run-with-args' => _('Run with arguments'),
                    'snapin-args' => _('Snapin arguments'),
                    'snapin-os' => _('Operating system'),
                    'snapin-any' => _('Any'),
                    'snapin-choose' => _('Choose'),
                    'snapin-close' => _('Close'),
                    'snapin-no-args' => _('The source has arguments. Enter local values or confirm that none are needed.'),
                    'snapins-too-many' => _('The source sent too many snapins to list.'),
                    // Why Pick snapin is off.
                    'hint-one-snapin' => _('Select one snapin'),
                    'hint-snapin-here' => _('This snapin is already here. Delete the local snapin to pick it again.'),
                    'hint-snapin-busy' => _('The last pick of this snapin is not finished.'),
                    'hint-snapin-blocked' => _('The source cannot send this snapin.'),
                    'hint-snapin-group' => _('There is no storage group to pick this snapin into.'),
                    'snapin-pick-queued' => _('Queued'),
                    'snapin-pick-running' => _('Downloading'),
                    'snapin-pick-cleanup' => _('Finishing'),
                    'snapin-pick-complete' => _('Picked'),
                    'snapin-pick-failed' => _('Failed'),
                    'snapin-pick-changed' => _('Changed on the remote server. Delete the local snapin to pick it again.'),
                    'may-pull-group' => $mayPullGroup ? '1' : '',
                    'confirm-delete' => _('Delete this server? Its images stay on this server as local images.'),
                    'confirm-unlink' => _('Unlink each image below? It stays on this server as a local image.'),
                    'confirm-unlink-moving' => sprintf(
                        _('Unlink each image below? It stays on this server as a local image. The files of an image marked "%s" are moving now: that image stays disabled, and its folder holds files of two generations.'),
                        _('Moving files')
                    ),
                    'confirm-accept' => _('Accept the source copy of each image below? The next pass replaces the local copy, and the changes in it are lost.'),
                    'no-servers' => _('No remote server is set up.'),
                    'delete-server' => _('Delete server'),
                    'confirm-pin' => _('Confirm pin'),
                    'confirm-new-pin' => _('Confirm new pin'),
                    'save-token' => _('Save token and test'),
                    'replace-token' => _('Replace token'),
                    'replace-token-help' => _('The pin and the links stay. Snapin pulls that wait or run stop.'),
                    'replace-token-pull-all' => _('Pull all images then uses your account. If you may not create images here, or cannot use its storage group, it turns off.'),
                    'replace-token-schedule' => self::_scheduleStops(),
                    'show-images' => _('Show source images'),
                    'show-groups' => _('Show source groups'),
                    // The same buttons, while their list is open (#3042).
                    'hide-images' => _('Hide source images'),
                    'hide-groups' => _('Hide source groups'),
                    'hide-snapins' => _('Hide source snapins'),
                    'select-hint' => _('Select one or more rows first'),
                    'no-answer' => _('The server gave no answer.'),
                    'toggle-menu' => _('Toggle Dropdown'),
                    'test' => _('Test'),
                    'side-source' => _('On the source server'),
                    'side-here' => _('On this server'),
                    'open-source' => _('Open the page on the source'),
                    'open-page' => _('Open the page'),
                    'pull-group' => _('Pull group'),
                    'col-group' => _('Host group'),
                    'dest-site-source' => _('The site of the same name as on the source'),
                    'confirm-pull-group' => _('Pull each group below and its hosts? A group or host whose name exists here is skipped.'),
                    'pull' => _('Pull'),
                    'pull-now' => _('Pull now'),
                    'pull-firmware' => _('Pull firmware cache'),
                    'accept' => _('Accept source copy'),
                    'unlink' => _('Unlink selected'),
                    'auto-on' => _('Turn on Auto'),
                    'auto-off' => _('Turn off Auto'),
                    // Why a button of the image list is off.
                    'hint-linked' => _('Select one or more linked images'),
                    'hint-conflict' => _('Select one or more images whose local copy changed'),
                    'hint-one-image' => _('Select one image'),
                    'hint-image-linked' => _('This image is linked already.'),
                    'hint-image-not-ready' => _('The source is not ready to send this image.'),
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
                    'col-auto' => _('Auto'),
                    'edit' => _('Edit'),
                    'fix' => _('Fix'),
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
                    'settings-overview' => _('Overview'),
                    'settings-tab' => _('Settings'),
                    'settings-compare' => _('Compare with this server'),
                    'settings-apply' => _('Apply selected'),
                    'settings-setting' => _('Setting'),
                    'settings-local' => _('Local value'),
                    'settings-source' => _('Source value'),
                    'settings-status' => _('Status'),
                    'settings-empty' => _('Empty'),
                    'settings-pick' => _('Select'),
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
            . '<div class="form-group"><label for="remoteserver-edit-bandwidth">'
            . _('Receive Bandwidth (Kbps)') . '</label>'
            . '<input type="text" inputmode="numeric" class="form-control" id="remoteserver-edit-bandwidth" '
            . 'aria-describedby="remoteserver-edit-bandwidth-help">'
            . '<small id="remoteserver-edit-bandwidth-help" class="form-text text-muted">'
            . _('Leave empty or enter 0 for unlimited image pulls.') . '</small></div>'
            . '<div class="form-check"><input type="checkbox" class="form-check-input" '
            . 'id="remoteserver-edit-enabled">'
            . '<label class="form-check-label" for="remoteserver-edit-enabled">'
            . _('Enabled') . '</label></div>'
            . '<div class="form-check"><input type="checkbox" class="form-check-input" '
            . 'id="remoteserver-edit-pull-all" aria-describedby="remoteserver-edit-pull-all-help">'
            . '<label class="form-check-label" for="remoteserver-edit-pull-all">'
            . _('Pull all images that this server offers') . '</label>'
            . '<small id="remoteserver-edit-pull-all-help" class="form-text text-muted d-block">'
            . _('FOG adds each image that the source offers and keeps it up to date. An image that you unlink or delete here is not added again. The source decides how many images it offers, and an image that is enabled there is enabled here after its first pull.')
            . '</small></div>'
            . (Authorization::can('*')
                ? '<div class="form-check"><input type="checkbox" class="form-check-input" '
                    . 'id="remoteserver-edit-peer-pull"><label class="form-check-label" for="remoteserver-edit-peer-pull">'
                    . _('Use this server for agent enrollment approval') . '</label></div>'
                    . '<div class="form-group"><label for="remoteserver-edit-peer-token">'
                    . _('Local API token ID issued to this server for agent approval checks')
                    . '</label><input type="number" min="0" class="form-control" id="remoteserver-edit-peer-token"></div>'
                : ''),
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
        if ($mayEdit) {
            echo self::_rowsModal('unlink', _('Unlink images'), _('Unlink'), 'danger');
            echo self::_rowsModal('accept', _('Accept source copy'), _('Accept'), 'warning');
        }
        if ($mayPullGroup) {
            // The script shows the site only when there is one to choose (#2867).
            echo self::_rowsModal(
                'pull-group',
                _('Pull host groups'),
                _('Pull'),
                'primary',
                '<div class="form-group d-none" id="remoteserver-pull-group-sites">'
                . '<label for="remoteserver-pull-group-site">'
                . _('Put each group and its hosts in site') . '</label>'
                . '<select class="form-select" id="remoteserver-pull-group-site"'
                . self::fogNoField() . '></select></div>'
            );
        }
        if ($mayMapPrinter) {
            echo self::_rowsModal('unlink-printer', _('Unlink printers'), _('Unlink'), 'danger');
            echo self::_printerModal(
                'map-printer',
                _('Map printer'),
                '<div class="form-group"><label for="remoteserver-map-printer-local">' . _('Local printer') . '</label>'
                . '<select class="form-select" id="remoteserver-map-printer-local"' . self::fogNoField() . '></select></div>',
                _('Map')
            );
            // The script fetches the form of the printer page into it.
            echo self::_printerModal('create-printer', _('Create a local printer'), '<div id="remoteserver-create-printer-form"></div>', _('Create'));
        }
    }
    /**
     * A dialog for one printer of a source. The script writes its name.
     *
     * @param string $name   The action, for the IDs.
     * @param string $title  The title.
     * @param string $body   The fields below the name.
     * @param string $commit The text of the button that saves.
     *
     * @return string
     */
    private static function _printerModal(string $name, string $title, string $body, string $commit): string
    {
        return self::makeModal(
            'remoteserver-' . $name . '-modal',
            '<h4 class="modal-title">' . $title . '</h4>',
            '<p>' . sprintf(_('Source printer: %s'), '<span class="remoteserver-printer-name"></span>') . '</p>' . $body,
            self::makeButton(
                'remoteserver-' . $name . '-close',
                _('Close'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            )
            . self::makeButton('remoteserver-' . $name . '-commit', $commit, 'btn btn-primary float-end', 'type="button"'),
            '',
            'default'
        );
    }
    /**
     * A dialog that names the ticked rows of a source list and asks about
     * them. The script writes the question and the names.
     *
     * @param string $name   The action, for the IDs.
     * @param string $title  The title.
     * @param string $commit The text of the button that starts the action.
     * @param string $color  The color of that button, as in btn-<color>.
     * @param string $fields The fields below the names.
     *
     * @return string
     */
    private static function _rowsModal(string $name, string $title, string $commit, string $color, string $fields = ''): string
    {
        return self::makeModal(
            'remoteserver-' . $name . '-modal',
            '<h4 class="modal-title">' . $title . '</h4>',
            '<p class="remoteserver-rows-question"></p><ul class="remoteserver-rows-names"></ul>' . $fields,
            self::makeButton(
                'remoteserver-' . $name . '-cancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'remoteserver-' . $name . '-commit',
                $commit,
                'btn btn-' . $color . ' float-end remoteserver-rows-commit',
                'type="button"'
            ),
            'remoteserver-rows-modal',
            // The type of the dialog colors its buttons too.
            'primary' === $color ? 'default' : $color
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
     * Serves the servers as one JSON list. No token cipher is in it. A storage
     * group that the user cannot see reads as none (#4174). An edit that sends
     * no group keeps it.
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
            $groupID = self::_seenGroup((int)$row['rsStorageGroupID']);
            $data[] = [
                'id' => (int)$row['rsID'],
                'name' => (string)$row['rsName'],
                'url' => (string)$row['rsURL'],
                'groupID' => $groupID,
                'group' => $groups[$groupID] ?? '',
                'receiveBandwidth' => (int)($row['rsReceiveBandwidth'] ?? 0),
                'enabled' => (int)$row['rsEnabled'],
                'pullAll' => (int)($row['rsPullAll'] ?? 0),
                'peerApprovalPull' => Authorization::can('*') ? (int)($row['rsPeerApprovalPull'] ?? 0) : 0,
                'peerApprovalTokenID' => Authorization::can('*') ? (int)($row['rsPeerApprovalTokenID'] ?? 0) : 0,
                'pin' => (string)$row['rsPin'],
                'pendingPin' => (string)$row['rsPendingPin'],
                'state' => self::_stateOf($row),
                'hasToken' => self::_hasToken($row),
                'schedule' => RemoteApplySchedule::status((int)$row['rsID']),
                'canPullFirmware' => Authorization::can('remoteserver.edit')
                    && RemoteServer::STATE_READY === self::_stateOf($row)
                    && 1 === (int)$row['rsEnabled'],
                'canCompareSettings' => Authorization::can('settings.view'),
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
                'lastError' => (string)$row['rsLastError'],
                'pullAllError' => (string)($row['rsPullAllError'] ?? '')
            ];
        }
        static::jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            (string)json_encode(['data' => $data])
        );
    }

    /**
     * Read version information for one explicitly paired server.
     *
     * @return void
     */
    public function getVersionInformation()
    {
        header('Cache-Control: no-store');
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            header('Allow: GET');
            $this->_jsonExit(405, ['status' => _('Method Not Allowed')]);
        }
        $id = filter_var(self::requestParam('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$id) {
            $this->_jsonExit(400, ['status' => _('Invalid server identifier.')]);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        try {
            $row = self::_serverRow($id);
        } catch (\PDOException $e) {
            // A fault is not an absent row.
            $this->_jsonExit(500, ['status' => self::databaseFault('remote server versions', $e)]);
        } catch (\Exception $e) {
            $this->_jsonExit(404, ['status' => _('No such server.')]);
        }
        $this->_jsonExit(200, static::readVersionInformation($row));
    }

    /**
     * Compare settings on demand. Keep only the selectable baselines and
     * bind the latest comparison to this management session and pairing.
     */
    public function compareSharedSettings()
    {
        header('Cache-Control: no-store');
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            header('Allow: GET');
            $this->_jsonExit(405, ['error' => _('Method Not Allowed')]);
        }
        try {
            self::_refuseWithout('settings.view');
            $row = self::_serverRow(self::_settingsServerID());
            $remote = self::_readSharedSettings($row);
            $local = SharedSettings::installed();
            $diff = SharedSettings::compare($local, $remote);
            $selected = [];
            foreach ($diff as $key => $entry) {
                if ($entry['selectable']) {
                    $selected[$key] = [
                        'id' => $local[$key]['id'],
                        // Bootstrap trims strings in the session. Keep the
                        // exact stored baselines by hashing them before that.
                        'localHash' => hash('sha256', $local[$key]['value']),
                        'sourceHash' => hash('sha256', $remote[$key]['value']),
                    ];
                }
            }
            $ref = bin2hex(random_bytes(16));
            $_SESSION['FOG_SHARED_SETTINGS_PREVIEW'] = [
                'ref' => $ref,
                'user' => (int)self::$FOGUser->get('id'),
                'server' => (int)$row['rsID'],
                'pairing' => self::_settingsPairing($row),
                'expires' => time() + 600,
                'rows' => $selected,
            ];
            $this->_jsonExit(200, [
                'rows' => array_values($diff),
                'preview' => $ref,
                'canApply' => Authorization::can('settings.edit'),
            ]);
        } catch (\Exception $e) {
            self::sendFail($e, _('Settings Comparison'));
        }
    }

    public function applySharedSettings()
    {
        self::methodNotAllowed();
    }

    /**
     * Recheck the source before opening the transaction. Acquire the local
     * locks before comparing and retain them until the setting saves commit.
     */
    public function applySharedSettingsPost()
    {
        self::requirePostMethod();
        static::checkAuthAndCSRF();
        header('Cache-Control: no-store');
        $count = 0;
        $source = '';
        try {
            self::_refuseWithout('remoteserver.view');
            $id = self::_settingsServerID();
            $row = self::_serverRow($id);
            Audit::identify('remoteserver', $id, (string)$row['rsName']);
            // The outcome text names the source by name and URL (#3321).
            $source = sprintf('%s (%s)', $row['rsName'], $row['rsURL']);
            $preview = $_SESSION['FOG_SHARED_SETTINGS_PREVIEW'] ?? [];
            if ($id !== ($preview['server'] ?? null)
                || (int)self::$FOGUser->get('id') !== ($preview['user'] ?? null)
                || time() >= ($preview['expires'] ?? 0)
                || filter_input(INPUT_POST, 'preview') !== ($preview['ref'] ?? null)
                || self::_settingsPairing($row) !== ($preview['pairing'] ?? null)
            ) {
                throw new \RuntimeException(_('Compare settings again before applying.'), 409);
            }
            $keys = filter_input(INPUT_POST, 'keys', FILTER_DEFAULT, FILTER_REQUIRE_ARRAY);
            if (!is_array($keys) || $keys === [] || count($keys) > count(SharedSettings::KEYS)) {
                throw new \RuntimeException(_('Select one or more compared settings.'), 400);
            }
            $seen = [];
            foreach ($keys as $key) {
                if (!is_string($key) || !isset($preview['rows'][$key]) || isset($seen[$key])) {
                    throw new \RuntimeException(_('The selection contains a setting that cannot be applied.'), 400);
                }
                $seen[$key] = true;
            }
            $count = count($keys);
            unset($_SESSION['FOG_SHARED_SETTINGS_PREVIEW']);
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }

            $remote = self::_readSharedSettings($row);
            $result = self::$DB->transaction(static function () use ($id, $keys, $preview, $remote) {
                $locked = self::_serverRow($id, true);
                if (self::_settingsPairing($locked) !== $preview['pairing']) {
                    throw new \RuntimeException(_('The pairing changed. Compare settings again.'), 409);
                }
                $plan = SharedSettings::plan($keys, $preview['rows'], SharedSettings::installed(true), $remote);
                return self::_saveSharedSettings($plan);
            });
        } catch (\Exception $e) {
            if ($source !== '') {
                Audit::markOutcome(Audit::FAILED, sprintf('applied 0 of %d settings from %s', $count, $source));
            }
            self::sendFail($e, _('Apply Settings'));
        }
        $applied = $result['applied'];
        if ($applied > 0) {
            // Setting::save() also flushes. Signal again after commit so
            // another process cannot retain a value read during the write.
            self::clearSettingsCache();
        }
        Audit::markOutcome(
            $applied === $count ? Audit::ALLOWED : ($applied > 0 ? Audit::PARTIAL : Audit::FAILED),
            sprintf('applied %d of %d settings from %s', $applied, $count, $source)
        );
        $message = sprintf(_('Applied %d of %d settings.'), $applied, $count);
        $this->_jsonExit($result['conflict'] ? 409 : 200, [
            $result['conflict'] ? 'error' : 'msg' => $message,
            'results' => $result['results'],
        ]);
    }

    /**
     * Save approved rows inside the transaction. Isolate a failed write
     * so other independent settings can still be applied and audited.
     */
    private static function _saveSharedSettings(array $plan): array
    {
        $applied = 0;
        $audit = Audit::current();
        if ($plan['changes'] !== [] && (!$audit || !$audit->isValid())) {
            throw new \RuntimeException(_('Could not open the settings audit record.'), 500);
        }
        foreach ($plan['changes'] as $key => $change) {
            self::$DB->query('SAVEPOINT shared_setting');
            try {
                $setting = new Setting($change['id']);
                // An absent row must never turn this edit into an insert.
                if (!$setting->isValid() || $setting->get('name') !== $key
                    || !$setting->set('value', $change['value'])->save()
                    || !RemotePull::rows(
                        'SELECT 1 FROM `auditChange` WHERE `acAuditID` = ? AND `acSubjectType` = ?'
                            . ' AND `acSubjectID` = ? AND `acField` = ?',
                        [(int)$audit->get('id'), 'setting', $change['id'], 'value']
                    )
                ) {
                    throw new \RuntimeException(_('Could not save and audit the setting.'));
                }
                $applied++;
                $plan['results'][$key] = _('Applied');
            } catch (\Exception $e) {
                self::$DB->query('ROLLBACK TO SAVEPOINT shared_setting');
                $plan['results'][$key] = _('Failed to save and audit the setting.');
            }
            self::$DB->query('RELEASE SAVEPOINT shared_setting');
        }
        return ['applied' => $applied, 'results' => $plan['results'], 'conflict' => $plan['conflict']];
    }

    private static function _settingsServerID(): int
    {
        $id = filter_var(self::requestParam('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new \RuntimeException(_('Invalid server identifier.'), 400);
        }
        return $id;
    }

    /**
     * Track the connection and trust state, excluding background metadata.
     */
    private static function _settingsPairing(array $row): string
    {
        return hash('sha256', serialize([
            (int)$row['rsEnabled'], $row['rsURL'], $row['rsPin'], $row['rsPendingPin'], $row['rsTokenCipher'],
        ]));
    }

    private static function _readSharedSettings(array $row): array
    {
        if ((int)$row['rsEnabled'] !== 1 || self::_stateOf($row) !== RemoteServer::STATE_READY) {
            throw new \RuntimeException(_('Enable the source, confirm its pin, and save a token first.'), 409);
        }
        $reply = self::_pinnedResponse(
            $row,
            self::_readyToken($row),
            '/api/v1/imagetransfer/settings',
            'GET',
            200,
            SharedSettings::MAX_BYTES,
            10
        );
        $status = (int)$reply['status'];
        $errno = (int)$reply['errno'];
        if ($errno === RemotePull::CURLE_PIN) {
            throw new \RuntimeException(_('Server key does not match the confirmed pin.'), 502);
        }
        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            throw new \RuntimeException(_('Server request timed out.'), 504);
        }
        if ($status === 0) {
            throw new \RuntimeException(_('Server unreachable.'), 502);
        }
        if ($status === 404) {
            throw new \RuntimeException(_('This server does not offer settings sync. Update it to use this.'), 409);
        }
        if ($status === 401 || $status === 403) {
            throw new \RuntimeException(_('Server rejected the pairing token or its permission.'), 409);
        }
        if ($status !== 200 || $errno !== 0 || !empty($reply['error'])) {
            throw new \RuntimeException(_('Server returned an unsuccessful or oversized settings response.'), 502);
        }
        return SharedSettings::decode($reply['body']);
    }

    /**
     * Report a pairing's current version status without updating its record.
     *
     * @param array $row The stored pairing
     *
     * @return array
     */
    protected static function readVersionInformation(array $row): array
    {
        if ((int)$row['rsEnabled'] !== 1) {
            return ['status' => _('Pairing disabled')];
        }
        try {
            $token = self::_readyToken($row);
        } catch (\Exception $e) {
            return ['status' => _('Pairing is missing a confirmed pin or a usable token')];
        }
        try {
            $reply = self::_pinnedResponse($row, $token, '/api/v1/imagetransfer/versions', 'GET', 200, 262144, 5);
        } catch (\Exception $e) {
            return ['status' => _('Could not query the paired server')];
        }
        $status = (int)($reply['status'] ?? 0);
        $errno = (int)($reply['errno'] ?? 0);
        if ($errno === RemotePull::CURLE_PIN) {
            return ['status' => _('Server key does not match the confirmed pin')];
        }
        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            return ['status' => _('Server request timed out')];
        }
        if ($status === 0) {
            return ['status' => _('Server unreachable')];
        }
        if ($status === 401 || $status === 403) {
            return ['status' => _('Server rejected the pairing token or its permission')];
        }
        if ($status === 404 || $status === 405 || $status === 501) {
            return ['status' => _('Server API does not provide version information')];
        }
        if ($status !== 200 || $errno !== 0 || !empty($reply['error'])) {
            return ['status' => _('Server returned an unsuccessful version response')];
        }
        $versions = UpdateInformation::peerVersions($reply['body']);
        if ($versions === null) {
            return ['status' => _('Server returned invalid version information')];
        }
        return [
            'status' => _('Reachable'),
            'checkedAt' => self::formatTime(new \DateTime(), 'Y-m-d H:i:s T'),
            'versions' => $versions,
        ];
    }
    /**
     * Serves the images a source offers now, with this server's link to each.
     *
     * A live, pinned request. Only a ready server (confirmed pin, saved
     * token) is asked.
     *
     * @return void
     */
    public function getRemoteSnapins()
    {
        header('Content-type: application/json');
        try {
            $peer = (int)self::requestParam('id', 0);
            $after = max(0, (int)self::requestParam('after', 0));
            echo json_encode(RemoteSnapinPick::catalog($peer, $after) + [
                'picks' => RemoteSnapinPick::status($peer), 'groups' => RemoteSnapinPick::groups(),
            ]);
        } catch (\Exception $error) {
            self::sendFail($error, _('Remote snapins'));
        }
    }

    public function pickSnapin()
    {
        $this->_postOnlyRefusal();
    }

    public function pickSnapinPost()
    {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $fields = [];
            foreach (['name', 'file', 'group', 'type', 'run', 'args', 'rwa', 'os', 'noArgs', 'sourceName', 'sourceHash'] as $field) {
                $fields[$field] = self::requestParam($field, '');
            }
            $result = RemoteSnapinPick::queue(
                (int)self::requestParam('id', 0),
                (int)self::requestParam('source', 0),
                $fields
            );
            self::_sendDone(_('Snapin pick status updated.'), _('Remote snapins'), $result);
        } catch (\Exception $error) {
            self::sendFail($error, _('Remote snapins'));
        }
    }

    public function getRemoteImages()
    {
        header('Content-type: application/json');
        try {
            $row = self::_serverRow((int)self::requestParam('id', 0));
            $token = self::_readyToken($row);
            $listed = self::_list($row, $token);
            $links = [];
            // A stored message can name the folder of the master node (#4174).
            $isHidden = null !== StoragePools::hiddenGroup([(int)$row['rsStorageGroupID']]);
            foreach (RemotePull::rows(
                'SELECT * FROM `remoteImages` WHERE `riRemoteServerID` = :s',
                [':s' => (int)$row['rsID']]
            ) as $link) {
                // Not empty: the page reads a paused pull from the message.
                if ($isHidden && '' !== (string)$link['riMessage']) {
                    $link['riMessage'] = _('Ask an administrator for the reason.');
                }
                $links[(int)$link['riRemoteImageID']] = $link;
            }
            $master = self::_seenMaster((int)$row['rsStorageGroupID']);
            $root = null === $master ? '' : ImagePull::rootOf($master);
            // Why "Pull all images" did not add an image (#3089). The text can
            // name what only the user of the option can see.
            $reasons = 1 !== (int)($row['rsPullAll'] ?? 0) ? [] : array_column(
                RemotePull::rows(
                    'SELECT `rioRemoteImageID`, `rioReason` FROM `remoteImageOffers` '
                    . "WHERE `rioRemoteServerID` = :s AND `rioReason` <> ''",
                    [':s' => (int)$row['rsID']]
                ),
                'rioReason',
                'rioRemoteImageID'
            );
            $seesReasons = Authorization::isUnrestricted()
                || (!$isHidden && (int)self::$FOGUser->get('id') === (int)($row['rsPullAllUser'] ?? 0));
            $data = [];
            foreach ($listed as $item) {
                $link = $links[$item['id']] ?? null;
                unset($links[$item['id']]);
                if (null === $link && isset($reasons[$item['id']])) {
                    $item['reason'] = $seesReasons ? $reasons[$item['id']] : _('Ask an administrator for the reason.');
                }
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
                        'transferable' => false,
                        // The row is there only for its link (#4405).
                        'gone' => true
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
     * One page of the printers of a source, with the links and the local
     * printers that the user may see.
     *
     * @return void
     */
    public function getRemotePrinters()
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        try {
            Authorization::assertPermission('remoteserver.edit');
            RemotePrinterCatalog::mainServer();
            $local = RemotePrinterCatalog::localPrinters();
            $id = (int)self::requestParam('id', 0);
            $after = max(0, (int)self::requestParam('after', 0));
            $row = self::_serverRow($id);
            $all = RemotePrinterCatalog::allLinks($id);
            $page = self::_printerCatalog($row, $after);
            $links =RemotePrinterCatalog::links($id, $page['serverId'], $page['data']);
            $names = array_column($local, 'name', 'id');
            $types = Printer::typeNames();
            foreach ($page['data'] as &$printer) {
                $type = Printer::knownType($printer['type']);
                $localID = (int)($links[$printer['id']] ?? 0);
                $printer += [
                    'gone' => false,
                    'serverId' => $page['serverId'],
                    // '' for a type that this server does not know.
                    'knownType' => (string)$type,
                    'typeName' => null === $type ? $printer['type'] : $types[$type],
                    // A link to a printer that this user may not see has the
                    // localID 0. links() gives null for it.
                    'linked' => array_key_exists($printer['id'], $links),
                    'localID' => $localID,
                    'localName' => (string)($names[$localID] ?? ''),
                ];
            }
            unset($printer);
            // A link stays when its source printer is deleted. It is listed, so
            // that it can be unlinked. The link holds no name.
            foreach (RemotePrinterCatalog::goneLinks($all, $page, $after) as $link) {
                $page['data'][] = [
                    'id' => (int)$link['source'],
                    'name' => sprintf(_('Source printer %d'), (int)$link['source']),
                    'type' => '',
                    'hasDriver' => false,
                    'hasConfig' => false,
                    'gone' => true,
                    'serverId' => (string)$link['server'],
                    'knownType' => '',
                    'typeName' => '',
                    'linked' => true,
                    'localID' => (int)$link['local'],
                    'localName' => (string)($names[(int)$link['local']] ?? ''),
                ];
            }
            static::jsonSend(HTTPResponseCodes::HTTP_SUCCESS, (string)json_encode(
                ['data' => $page['data'], 'next' => $page['next'], 'local' => $local],
                JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
            ));
        } catch (\Exception $error) {
            self::sendFail($error, _('Remote printers'));
        }
    }

    /**
     * Dispatch anchor for sub=mapRemotePrinter. A GET never does the work.
     *
     * @return void
     */
    public function mapRemotePrinter()
    {
        self::methodNotAllowed();
    }

    /**
     * Links one source printer to a local printer: one that exists, or a new
     * one from the posted form.
     *
     * @return void
     */
    public function mapRemotePrinterPost()
    {
        static::checkAuthAndCSRF();
        header('Content-Type: application/json');
        try {
            Authorization::assertPermission('remoteserver.edit');
            Authorization::assertPermission('printer.view');
            RemotePrinterCatalog::mainServer();
            $id = (int)self::requestParam('id', 0);
            // Before the work, so that the audit row of a refused request names the server.
            Audit::identify('remoteserver', $id, (string)self::_serverRow($id)['rsName']);
            $source = (int)self::requestParam('source', 0);
            $server = (string)self::requestParam('serverId', '');
            $expected = (int)self::requestParam('expected', -1);
            $target =(int)self::requestParam('target', 0);
            $name = (string)self::requestParam('sourceName', '');
            $type = (string)self::requestParam('sourceType', '');
            $local = null;
            if ('1' === (string)self::requestParam('create', '')) {
                Authorization::assertPermission('printer.create');
                self::$HookManager->processEvent('PRINTER_ADD_POST');
                // The form is the one of the printer page, with its field names.
                $local = [];
                foreach (['printer' => 'name', 'description' => 'description', 'printertype' => 'config', 'ip' => 'ip', 'port' => 'port',
                    'model' => 'model', 'inf' => 'file', 'configFile' => 'configFile', 'uri' => 'uri'] as $posted => $field) {
                    $local[$field] = self::requestParam($posted, '');
                }
            }
            // map() checks this too. Here it saves the request to the source.
            RemotePrinterCatalog::checkChoice($server, $source, $expected, $target, $local);
            $result = RemoteApplySchedule::withPeer($id, static function (callable $held) use ($id, $source, $server, $name, $type, $expected, $target, $local): array {
                $row = self::_serverRow($id);
                RemotePrinterCatalog::checkReviewed(self::_printerCatalog($row, 0, $source), $server, $name, $type);
                $lock = self::_applyPairLock($id, $row);
                return RemotePrinterCatalog::map($id, $server, $source, $expected, $target, $local, static function () use ($held, $lock): void {
                    $held();
                    $lock();
                });
            }, self::_printerBusy());
        } catch (\Exception $error) {
            self::sendFail($error, _('Remote printers'));
        }
        Audit::markOutcome(Audit::ALLOWED, 'mapped source printer ' . $source . ' to local printer ' . $result['localId']);
        $code = HTTPResponseCodes::HTTP_ACCEPTED;
        $msg = (string)json_encode(['msg' => _('The local printer is saved for this source printer.'), 'title' => _('Remote printers')] + $result);
        if (null !== $local) {
            $Printer = new Printer($result['localId']);
            $hook = 'PRINTER_ADD_SUCCESS';
            $serverFault = false;
            self::$HookManager->processEvent(
                $hook,
                ['Printer' => &$Printer, 'hook' => &$hook, 'code' => &$code, 'msg' => &$msg, 'serverFault' => &$serverFault]
            );
        }
        static::jsonSend($code, $msg);
    }

    /**
     * Dispatch anchor for sub=unlinkRemotePrinter. A GET never does the work.
     *
     * @return void
     */
    public function unlinkRemotePrinter()
    {
        self::methodNotAllowed();
    }

    /**
     * Removes the link of one source printer. The local printer stays, and the
     * source gets no request, so an unreachable source does not stop it.
     *
     * @return void
     */
    public function unlinkRemotePrinterPost()
    {
        static::checkAuthAndCSRF();
        header('Content-Type: application/json');
        try {
            Authorization::assertPermission('remoteserver.edit');
            Authorization::assertPermission('printer.view');
            RemotePrinterCatalog::mainServer();
            $id = (int)self::requestParam('id', 0);
            $source = (int)self::requestParam('source', 0);
            $server = (string)self::requestParam('serverId', '');
            $expected = (int)self::requestParam('expected', -1);
            $row = self::_serverRow($id);
            Audit::identify('remoteserver', $id, (string)$row['rsName']);
            RemoteApplySchedule::withPeer($id, static function (callable $held) use ($id, $row, $source, $server, $expected): array {
                $lock = self::_applyPairLock($id, $row);
                RemotePrinterCatalog::unlink($id, $server, $source, $expected, static function () use ($held, $lock): void {
                    $held();
                    $lock();
                });
                return [];
            }, self::_printerBusy());
            Audit::markOutcome(Audit::ALLOWED, 'unlinked source printer ' . $source);
            self::_sendDone(_('Printer unlinked. The local printer stays.'), _('Remote printers'));
        } catch (\Exception $error) {
            self::sendFail($error, _('Remote printers'));
        }
    }

    /**
     * The refusal of a printer change while another change holds the pairing.
     *
     * @return string
     */
    private static function _printerBusy(): string
    {
        return _('Another change of this source server is running. Wait until it ends, then try again.');
    }

    /**
     * Asks a source for its printers.
     *
     * @param array $row    The remoteServers row.
     * @param int   $after  The cursor, or 0.
     * @param int   $source One printer, or 0 for a page.
     *
     * @throws \RuntimeException when the pairing is not ready, when the source
     *                           refuses, or when another server answers
     *
     * @return array serverId, data and next
     */
    private static function _printerCatalog(array $row, int $after, int $source = 0): array
    {
        if (self::_stateOf($row) !== RemoteServer::STATE_READY || !(int)$row['rsEnabled']) {
            throw new \RuntimeException(_('Enable the source, confirm its pin, and save a token first.'), 409);
        }
        $path = RemotePrinterCatalog::PATH . ($source ? '?printer=' . $source : ($after ? '?after=' . $after : ''));
        // A * scope opens every other list of a source, but not this one.
        $refused = _('The source server refused the token (HTTP 403). On the source server, the scope list of the token must name printercatalog.export: the scope * does not include it. The user of the token needs printercatalog.export and printer.view. To save another token here, select Replace token on this server\'s card.');
        $page = RemotePrinterCatalog::decode(self::_request(
            $row,
            self::_readyToken($row),
            $path,
            'GET',
            200,
            RemotePrinterCatalog::MAX_BYTES,
            '',
            [
                403 => $refused,
                404 => _('The source server has no printer list. Update FOG on the source server, then try again.')
            ]
        ), $after, $source);
        $expected = RemoteApply::expected((int)$row['rsID']);
        if ('' !== $expected && $expected !== $page['serverId']) {
            throw new \RuntimeException(_('Another FOG server answers at this address now. Check the address of the source server. If the server was replaced, delete this one and add it again.'), 409);
        }
        return $page;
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
            $id = (int)self::requestParam('id', 0);
            $posted = trim((string)self::requestParam('pin', ''));
            [$row, $note] = self::_saveServer($id, static function (array $row) use ($posted): string {
                $pending = (string)$row['rsPendingPin'];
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
                $isNew = $row['rsPin'] !== $pending;
                $server = (new RemoteServer((int)$row['rsID']))
                    ->set('pin', $pending)
                    ->set('pendingPin', '')
                    ->set('lastError', '');
                if ($isNew) {
                    self::_clearPeerApproval($server, $row);
                }
                $note = self::_setPullAll($server, $row, 1 === (int)$row['rsPullAll'], $isNew, (int)$row['rsStorageGroupID']);
                self::_save($server);
                // A new certificate at the same address answers the question of
                // Apply too. A new address does not: it has no old pin, so the
                // recorded one stays and Apply asks.
                if ('' !== (string)$row['rsPin']) {
                    self::$DB->link()->prepare('UPDATE `remoteApplyPeers` SET `rapPin` = ? WHERE `rapRemoteID` = ? AND `rapPin` = ?')
                        ->execute([$pending, (int)$row['rsID'], (string)$row['rsPin']]);
                }
                return $note;
            });
            Audit::identify('remoteserver', (int)$row['rsID'], (string)$row['rsName']);
            Audit::markOutcome(Audit::ALLOWED, 'confirmed the pin');
            self::_sendDone(trim(_('Pin confirmed.') . ' ' . $note), _('Pin Confirm Success'));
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
            // list stores nothing. The token that a 401 refuses is the new one,
            // so the text is not the one of a saved token (#4405).
            self::_list($row, $token, [
                401 => self::_hasToken($row)
                    ? _('The source server refused this token (HTTP 401). Check that you copied the whole token, that it is not revoked, expired or disabled, and that its user is enabled. The saved token stays.')
                    : _('The source server refused this token (HTTP 401). Check that you copied the whole token, that it is not revoked, expired or disabled, and that its user is enabled.')
            ]);
            try {
                $cipher = RemoteSecret::encrypt($token);
            } catch (\RuntimeException $e) {
                throw new \Exception(
                    _('The token could not be protected, so nothing was saved.'),
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                );
            }
            [$row, $note] = self::_saveServer((int)$row['rsID'], static function (array $now) use ($row, $cipher): string {
                // The source that accepted the token is the one of the first read.
                self::_assertSame($row, $now, ['rsURL', 'rsPin']);
                $server = (new RemoteServer((int)$now['rsID']))
                    ->set('tokenCipher', $cipher)
                    ->set('lastContact', self::storageNow())
                    ->set('unreachableSince', null)
                    ->set('lastError', '');
                $note = self::_setPullAll($server, $now, 1 === (int)$now['rsPullAll'], true, (int)$now['rsStorageGroupID']);
                if (RemoteApplySchedule::status((int)$now['rsID'])['enabled'] ?? false) {
                    $note = trim($note . ' ' . self::_scheduleStops());
                }
                self::_save($server);
                return $note;
            });
            Audit::identify('remoteserver', (int)$row['rsID'], (string)$row['rsName']);
            Audit::markOutcome(Audit::ALLOWED, 'saved a token');
            self::_sendDone(trim(_('The source accepted the token. It is saved.') . ' ' . $note), _('Token Save Success'));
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
     * Edits a server: name, address, enabled, "Pull all images".
     *
     * A new address drops the confirmed pin and the saved token, and keeps
     * the new address's key as the pending pin: a pin and a token belong to
     * one server. It turns "Pull all images" off too, and removes the printer
     * links. The group is fixed once
     * an image is linked.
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
            // The form sends an empty group when its list does not have the
            // stored one: that is no change (#4165).
            $groupID = (int)self::requestParam('groupid', 0) ?: (int)$row['rsStorageGroupID'];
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
            $bandwidth = self::requestParam('receivebandwidth');
            if (null !== $bandwidth && (!is_string($bandwidth) || ('' !== $bandwidth
                && (!ctype_digit($bandwidth) || (float)$bandwidth > 2147483647)))
            ) {
                throw new \Exception(
                    _('Receive Bandwidth must be empty or a whole number from 0 to 2147483647 Kbps.'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
            $assertUnlinked = static function () use ($row, $groupChanged, $urlChanged): void {
                if (($groupChanged || $urlChanged) && self::_hasLinks((int)$row['rsID'])) {
                    // A linked image was pulled from the old address: its
                    // source id means nothing on another server.
                    throw new \Exception(
                        $groupChanged
                            ? _('Unlink its images before you change the storage group.')
                            : _('Unlink its images before you change the address.'),
                        HTTPResponseCodes::HTTP_CONFLICT
                    );
                }
            };
            $assertUnlinked();
            $pendingPin = $urlChanged ? self::_readablePin($url) : '';
            [, $note] = self::_saveServer((int)$row['rsID'], static function (array $now) use (
                $row,
                $name,
                $url,
                $groupID,
                $enabled,
                $bandwidth,
                $pendingPin,
                $urlChanged,
                $groupChanged,
                $assertUnlinked
            ): string {
                // The checks above are for the address and group of the first read.
                self::_assertSame($row, $now, ['rsURL', 'rsStorageGroupID']);
                // The pass can link an image while the source gives its pin.
                $assertUnlinked();
                $Server = (new RemoteServer((int)$now['rsID']))
                    ->set('name', $name)
                    ->set('enabled', $enabled);
                if (null !== $bandwidth) {
                    $Server->set('receiveBandwidth', (int)$bandwidth);
                }
                if ($groupChanged) {
                    $Server->set('storageGroupID', $groupID);
                }
                if ($urlChanged) {
                    $Server->set('url', $url)
                        ->set('pin', '')
                        ->set('pendingPin', $pendingPin)
                        ->set('tokenCipher', null);
                    self::_clearPeerApproval($Server, $now);
                    $note = self::_dropPullAll($Server, $now);
                    if (RemotePrinterCatalog::forget((int)$now['rsID'])) {
                        $note = trim($note . ' ' . _('The printer links of this server were removed. The local printers stay. Map the printers again.'));
                    }
                } else {
                    self::_editPeerApproval($Server, $now);
                    $isWanted = 1 === (int)self::requestParam('pullall', $now['rsPullAll']);
                    $note = self::_setPullAll($Server, $now, $isWanted, $groupChanged, $groupID);
                }
                self::_save($Server);
                return $note;
            });
            Audit::identify('remoteserver', (int)$row['rsID'], $name);
            Audit::markOutcome(Audit::ALLOWED, 'edited the server');
            self::_sendDone(trim(_('Server updated!') . ' ' . $note), _('Server Update Success'));
        } catch (\Exception $e) {
            self::sendFail($e, _('Server Update Fail'));
        }
    }
    /**
     * Runs a save of one server in one transaction, on its locked row (#3089).
     * So a save, a pick and the pull pass run one after the other.
     *
     * @param int      $id   The server.
     * @param callable $work fn(array $row): string does the writes and returns
     *                       a sentence for the answer, or ''.
     *
     * @throws \Exception The refusal of $work; 404 with no server; 500 for a
     *                    database error, with its text in the log only.
     *
     * @return array the locked row, and what $work returned
     */
    private static function _saveServer(int $id, callable $work): array
    {
        try {
            return self::$DB->retryTransaction(static function () use ($id, $work): array {
                $row = self::_serverRow($id, true);
                return [$row, $work($row)];
            });
        } catch (\PDOException $e) {
            self::logFault('Remote server not saved: ' . $e->getMessage());
            throw new \Exception(
                _('The change could not be saved.'),
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }
    /**
     * Refuses a save whose checks were for a row that changed meanwhile.
     *
     * @param array $first   The row that the checks used.
     * @param array $now     The locked row.
     * @param array $columns The columns that must be the same.
     * @param string $text   The refusal, or '' for the one of a save.
     *
     * @throws \Exception 409
     *
     * @return void
     */
    private static function _assertSame(array $first, array $now, array $columns, string $text = ''): void
    {
        foreach ($columns as $column) {
            if ((string)$first[$column] !== (string)$now[$column]) {
                throw new \Exception(
                    '' !== $text
                        ? $text
                        : _('This server was changed meanwhile. Nothing was saved. Reload the page and try again.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
        }
    }
    /**
     * Turns "Pull all images that this server offers" on or off, or gives it to
     * the user who saves (#3089). The pull pass creates images as that user, so
     * turning it on needs what a manual pick needs. A new token, pin or storage
     * group is checked the same way. The caller saves the server.
     *
     * @param RemoteServer $server    The server, to set the option on.
     * @param array        $row       Its locked row.
     * @param bool         $isWanted  The value that the save asks for.
     * @param bool         $isRenewed Whether the token, pin or group is new.
     * @param int          $groupID   The storage group after the save.
     *
     * @throws \Exception 403 or 409 when this user may not turn it on.
     *
     * @return string a sentence for the answer when the save turned it off, or ''
     */
    private static function _setPullAll(RemoteServer $server, array $row, bool $isWanted, bool $isRenewed, int $groupID): string
    {
        $wasOn = 1 === (int)$row['rsPullAll'];
        if ($isWanted === $wasOn && !($wasOn && $isRenewed)) {
            return '';
        }
        $note = '';
        $user = 0;
        if (!$wasOn) {
            if (Authorization::refuses('image.create')) {
                throw new \Exception(
                    _('You do not have permission to perform this action.'),
                    HTTPResponseCodes::HTTP_FORBIDDEN
                );
            }
            if (null === self::_seenMaster($groupID, $why)) {
                throw RemoteImagePick::noMaster($why);
            }
            $user = (int)self::$FOGUser->get('id');
            // An image that is linked now counts as handled when it is
            // unlinked later.
            RemotePull::write(
                'INSERT INTO `remoteImageOffers` (`rioRemoteServerID`, `rioRemoteImageID`) '
                . 'SELECT `riRemoteServerID`, `riRemoteImageID` FROM `remoteImages` WHERE `riRemoteServerID` = :s '
                . "ON DUPLICATE KEY UPDATE `rioReason` = ''",
                [':s' => (int)$row['rsID']]
            );
        } elseif ($isWanted) {
            if (Authorization::can('image.create') && null !== self::_seenMaster($groupID)) {
                $user = (int)self::$FOGUser->get('id');
            } else {
                $note = self::_pullAllOff();
            }
        }
        if ($user !== (int)$row['rsPullAllUser']) {
            // A reason was written for what the previous user may see.
            RemotePull::write(
                "DELETE FROM `remoteImageOffers` WHERE `rioRemoteServerID` = :s AND `rioReason` <> ''",
                [':s' => (int)$row['rsID']]
            );
        }
        $server->set('pullAll', $user > 0 ? 1 : 0)->set('pullAllUser', $user)->set('pullAllError', '');
        return $note;
    }
    /**
     * Turns "Pull all images" off for a new address, and forgets the images
     * that were handled: an ID of the old source means nothing on another one.
     *
     * @param RemoteServer $server The server, to set the option on.
     * @param array        $row    Its locked row.
     *
     * @return string a sentence for the answer when the option was on, or ''
     */
    private static function _dropPullAll(RemoteServer $server, array $row): string
    {
        RemotePull::write('DELETE FROM `remoteImageOffers` WHERE `rioRemoteServerID` = :s', [':s' => (int)$row['rsID']]);
        $server->set('pullAll', 0)->set('pullAllUser', 0)->set('pullAllError', '');
        return 1 === (int)$row['rsPullAll'] ? self::_pullAllOff() : '';
    }
    /**
     * What an answer says when a save turned "Pull all images" off.
     *
     * @return string
     */
    private static function _pullAllOff(): string
    {
        return _('"Pull all images that this server offers" is off now. A user who may create images in the storage group can turn it on again.');
    }
    /**
     * What a new token does to a scheduled Apply that is on: the schedule is
     * tied to the token it was saved with (#4405).
     *
     * @return string
     */
    private static function _scheduleStops(): string
    {
        return _('The scheduled Apply stops. Run Apply once, then save the schedule again.');
    }
    private static function _clearPeerApproval(RemoteServer $server, array $row): void
    {
        if (array_key_exists('rsPeerApprovalPull', $row)) {
            $server->set('peerApprovalPull', 0)->set('peerApprovalTokenID', null);
        }
    }

    private static function _editPeerApproval(RemoteServer $server, array $row): void
    {
        $pull = self::requestParam('peerapprovalpull', null);
        $token = self::requestParam('peerapprovaltoken', null);
        if ($pull === null && $token === null) {
            return;
        }
        if (!Authorization::can('*')) {
            throw new \RuntimeException(_('An administrator must configure agent approval pairing.'), 403);
        }
        $pull = $pull === null ? (int)$row['rsPeerApprovalPull'] : (int)(1 === (int)$pull);
        $token = $token === null ? (int)$row['rsPeerApprovalTokenID'] : (int)$token;
        if (($pull || $token) && ('' === $row['rsPin'] || ($row['rsPendingPin'] !== '' && $row['rsPendingPin'] !== $row['rsPin']))) {
            throw new \RuntimeException(_('Confirm the paired server key before enabling agent approval.'), 409);
        }
        if ($pull && !self::_hasToken($row)) {
            throw new \RuntimeException(_('Save the pairing token before using this source for agent approval.'), 409);
        }
        if ($token) {
            $local = new \FOG\Items\APIToken($token);
            if (!$local->isValid()
                || !in_array(\FOG\Agent\PeerApproval::PERMISSION, $local->scopes() ?? [], true)
            ) {
                throw new \RuntimeException(_('Select a local token with the explicit agent peer approval scope.'), 400);
            }
        }
        $server->set('peerApprovalPull', $pull)->set('peerApprovalTokenID', $token ?: null);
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
     * Dispatch anchor for the POST-only firmware pull.
     *
     * @return void
     */
    public function pullfirmware()
    {
        self::methodNotAllowed();
    }

    /**
     * Pulls the configured peer's firmware cache through its pinned API.
     *
     * @return void
     */
    public function pullfirmwarePost()
    {
        static::checkAuthAndCSRF();
        set_time_limit(0);
        // A long transfer must not hold the session lock: every other page of
        // this user would wait for it.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        header('Content-type: application/json');
        try {
            $row = self::_serverRow((int)self::requestParam('id', 0));
            Audit::identify('remoteserver', (int)$row['rsID'], (string)$row['rsName']);
            if (1 !== (int)$row['rsEnabled'] || RemoteServer::STATE_READY !== self::_stateOf($row)) {
                throw new \RuntimeException(_('Enable the source, confirm its pin, and save a token first.'), 409);
            }
            $count = RemotePull::pullFirmware(
                (string)$row['rsURL'],
                (string)$row['rsPin'],
                self::_readyToken($row),
                new FirmwareCache(FirmwareCache::storeDir())
            );
            Audit::markOutcome(Audit::ALLOWED, 'pulled the remote firmware cache');
            self::_sendDone(sprintf(_('Firmware cache pulled (%d CAB files from the source).'), $count), _('Firmware'));
        } catch (\Exception $e) {
            self::sendFail($e, _('Firmware pull failed'));
        }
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
                    // The recorded server ID and its pin stay without a
                    // pairing, as remoteApplyObjects does. The same server
                    // can be paired again and finds its objects. A server
                    // with another pin has to be confirmed first.
                    self::$DB->link()->prepare('UPDATE `remoteApplyPeers` SET `rapRemoteID` = NULL WHERE `rapRemoteID` = ?')
                        ->execute([(int)$row['rsID']]);
                    RemoteApplySchedule::forget((int)$row['rsID']);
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
            // Before the source is asked: a pick puts an image in this group.
            $master = self::_seenMaster((int)$row['rsStorageGroupID'], $why);
            if (null === $master) {
                throw RemoteImagePick::noMaster($why);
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
            RemoteImagePick::assertFree($row, $remoteID, $name, $path, ImagePull::rootOf($master));
            $definition = self::_grantImage($row, $token, $remoteID);
            $ids = RemoteImagePick::references($definition);
            [$created, $link] = self::$DB->retryTransaction(
                static function () use ($row, $remoteID, $listed, $name, $path, $auto, $definition, $ids): array {
                    // One at a time with the pull pass, which locks this row
                    // too and can link the same image (#3089). The list and the
                    // grant are of the source that the pick started with.
                    self::_assertSame(
                        $row,
                        self::_serverRow((int)$row['rsID'], true),
                        ['rsURL', 'rsPin', 'rsTokenCipher', 'rsStorageGroupID'],
                        _('This server was changed meanwhile, so no image was added. Load the list again with Show source images, then pick the image.')
                    );
                    if (RemoteImagePick::linked((int)$row['rsID'], $remoteID)) {
                        throw RemoteImagePick::pickedAlready();
                    }
                    $created = RemoteImagePick::create($row, $remoteID, (string)$listed['name'], $name, $path, $auto, $definition, $ids);
                    $links = RemotePull::rows('SELECT * FROM `remoteImages` WHERE `riLocalImageID` = :i', [':i' => $created]);
                    return [$created, self::_linkOf($links[0])];
                }
            );
            Audit::identify('remoteserver', (int)$row['rsID'], $name);
            Audit::markOutcome(Audit::ALLOWED, 'picked ' . $listed['name'] . ' as image ' . $created);
            self::_sendDone(
                _('Image created. It is pulled at the next pass.'),
                _('Pull Pick Success'),
                // The list shows the link before the source answers again (#4405).
                ['imageid' => $created, 'link' => $link]
            );
        } catch (\PDOException $e) {
            // A database error: its text is for the log, not the page (#3490).
            self::logFault('Remote image not added: ' . $e->getMessage());
            self::sendFail(new \Exception(_('Add image failed!')), _('Pull Pick Fail'));
        } catch (DuplicateKey $e) {
            // Another request linked the image meanwhile.
            self::sendFail(RemoteImagePick::pickedAlready(), _('Pull Pick Fail'));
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
            // $action names a Fix button (#3043): '' for none, else one of
            // replication, servehttps or chunkindex. The caller sets it only
            // when this user may make that write.
            $add = function (string $level, string $side, string $message, string $fix = '', string $link = '', string $action = '') use (&$checks) {
                $checks[] = ['level' => $level, 'side' => $side, 'message' => $message, 'fix' => $fix, 'link' => $link, 'action' => $action];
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
            // Only a ready card has Replace token (#4405).
            if (!self::mayPost('remoteserver', 'settoken')) {
                $newToken = _('Ask an administrator of this server to save a new token on this card.');
            } elseif (RemoteServer::STATE_READY === self::_stateOf($row)) {
                $newToken = _('Select Replace token on this card, paste the token and click Save token and test.');
            } else {
                $newToken = _('Confirm the pin on this card, then save a token.');
            }
            if (!self::_hasToken($row)) {
                $add('fail', 'here', _('No token is saved.'), _('On the source, create an API token for a user that holds imagetransfer.pull. Then paste it on this card and click Save token and test.'), $sourceUsers);
            } else {
                $token = RemoteSecret::decrypt((string)$row['rsTokenCipher']);
                if (null === $token) {
                    $add('fail', 'here', _('The saved token cannot be read.'), $newToken);
                }
            }
            if ($reachable && null !== $token) {
                // A 401: the token is the cause, so no check names a permission.
                $isRefused = static function (\Exception $e): bool {
                    return RemoteSnapinSource::tokenRefused() === $e->getMessage();
                };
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
                        $isRefused($e)
                            ? $newToken
                            : _('On the source, the token and its user need imagetransfer.pull, and the API must be on. If a role of that user has Allowed Networks, the list must hold the address of this server.'),
                        $isRefused($e) ? '' : $sourceUsers
                    );
                }
                // Pull group, both kinds of Apply and Compare hosts read both
                // exports. A name no one has answers
                // 404 with an error body when the token may read the class;
                // a 401 or 403 (409 here) when it may not. Anything else, such
                // as a source that ignores ?group=, cannot be judged.
                $probe = bin2hex(random_bytes(16));
                $groupReadable = false;
                $unreadable = [
                    'group' => _('The token cannot read group.view. Show source groups, Pull group, Apply source export, Scheduled Apply and Compare hosts need it.'),
                    'host' => _('The token cannot read host.view. Pull group, Apply source export, Scheduled Apply and Compare hosts need it.')
                ];
                $unchecked = [
                    'group' => _('The groups could not be checked. The source server refused the token (HTTP 401).'),
                    'host' => _('The hosts could not be checked. The source server refused the token (HTTP 401).')
                ];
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
                        if ($isRefused($e)) {
                            $add('warn', 'source', $unchecked[$class], $newToken);
                        } elseif (HTTPResponseCodes::HTTP_CONFLICT === $e->getCode()) {
                            $add(
                                'warn',
                                'source',
                                $unreadable[$class],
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
                        $add('warn', 'source', sprintf(_('The groups on the source could not be counted: %s'), $e->getMessage()), $isRefused($e) ? $newToken : '');
                    }
                }
            }
            $groupID = self::_seenGroup((int)$row['rsStorageGroupID']);
            $master = self::_seenMaster($groupID, $why);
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
                // A pull needs serveHttps on the SOURCE's node. Here it only
                // decides how pulled images then reach hosts (ADR 0046), so
                // it is a warning and not a failure (#3043).
                if (1 !== (int)$master->serveHttps) {
                    $add(
                        'warn',
                        'here',
                        _('The master node does not serve images over HTTPS, so pulled images deploy to hosts here over NFS.'),
                        _('Turn on Serve images over HTTPS on the master node.'),
                        '?node=storagenode&sub=edit&id=' . (int)$master->id,
                        self::_mayWrite('storagenode.edit') ? 'servehttps' : ''
                    );
                } else {
                    $add('ok', 'here', _('The master node serves images over HTTPS.'));
                }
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
                    '?node=about&sub=settings&search=' . $off[0],
                    self::_mayWrite('settings.edit') ? 'replication' : ''
                );
            }
            // An incremental pull reuses the chunks this server holds, and
            // it holds an index of them only while IMAGECHUNKINDEX is on. The
            // Image Verify service builds the index, so its switch counts too
            // (#3602). A missing row is off, as the service reads it.
            // "Incremental" here: a link of this server pulls each new
            // generation (Auto).
            $auto = (int)RemotePull::rows(
                'SELECT COUNT(*) AS `c` FROM `remoteImages` WHERE `riRemoteServerID` = :s AND `riAuto` = 1',
                [':s' => (int)$row['rsID']]
            )[0]['c'];
            if ($auto > 0) {
                $off = array_values(array_filter(
                    self::CHUNK_INDEX_KEYS,
                    static function (string $key): bool {
                        return (int)self::getSetting($key) < 1;
                    }
                ));
                if ([] !== $off) {
                    $supported = ImageChunker::isSupported();
                    $fix = sprintf(
                        $supported
                            ? _('Turn on %s here. The source needs both IMAGECHUNKINDEX and IMAGEVERIFYGLOBALENABLED on too, to serve the index of each file.')
                            : _('Turn on %s here. The source needs both IMAGECHUNKINDEX and IMAGEVERIFYGLOBALENABLED on too, to serve the index of each file. Chunk index needs 64-bit PHP.'),
                        implode(', ', $off)
                    );
                    $add(
                        'warn',
                        'here',
                        sprintf(
                            ngettext(
                                '%d image of this server pulls each new generation, and no chunk index is built here, so each file of a new generation downloads whole.',
                                '%d images of this server pull each new generation, and no chunk index is built here, so each file of a new generation downloads whole.',
                                $auto
                            ),
                            $auto
                        ),
                        $fix,
                        '?node=about&sub=settings&search=' . $off[0],
                        $supported && self::_mayWrite('settings.edit') ? 'chunkindex' : ''
                    );
                } else {
                    $add('ok', 'here', _('Chunk index is on, so a new generation reuses the chunks this server holds.'));
                }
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
     * Dispatch anchor for sub=fixreplication. A GET never does the work.
     *
     * @return void
     */
    public function fixreplication()
    {
        self::methodNotAllowed();
    }
    /**
     * The Fix button of Test: turns image replication on here (#3043).
     *
     * Needs remoteserver.edit (the route) AND settings.edit (here), the
     * permission FOG Settings needs for the same write. It writes only the
     * two switches the daemons read, and only a key that is off. The request
     * carries no key. A missing row counts as on, as the daemons count it.
     *
     * @return void
     */
    public function fixreplicationPost()
    {
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            self::_serverRow((int)self::requestParam('id', 0));
            self::_refuseWithout('settings.edit');
            $set = self::_switchOn(['SYNCREPLICATORGLOBALENABLED', 'SYNCREPLICATORIMAGESENABLED']);
            if ([] === $set) {
                self::_sendDone(_('Image replication is on already.'), _('Replication Fix Success'));
            }
            self::_auditSetting($set[0], implode(', ', $set));
            self::_sendDone(
                _('Image replication is on. FOGSyncReplicator pulls on its next pass.'),
                _('Replication Fix Success')
            );
        } catch (\Exception $e) {
            self::sendFail($e, _('Replication Fix Fail'));
        }
    }
    /**
     * Dispatch anchor for sub=fixchunkindex. A GET never does the work.
     *
     * @return void
     */
    public function fixchunkindex()
    {
        self::methodNotAllowed();
    }
    /**
     * The Fix button of Test: turns Chunk index on here (#3043).
     *
     * Needs remoteserver.edit (the route) AND settings.edit (here). It turns
     * on IMAGECHUNKINDEX and the Image Verify service that builds the index
     * (#3602), and only a key that is off. A missing row (a database that
     * never ran the schema step) and a 32-bit PHP, which cannot build the
     * index, are 409 with nothing written.
     *
     * @return void
     */
    public function fixchunkindexPost()
    {
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            self::_serverRow((int)self::requestParam('id', 0));
            self::_refuseWithout('settings.edit');
            foreach (self::CHUNK_INDEX_KEYS as $key) {
                if (null === self::getSetting($key)) {
                    throw new \Exception(
                        sprintf(_('%s is missing. Run the database schema update.'), $key),
                        HTTPResponseCodes::HTTP_CONFLICT
                    );
                }
            }
            if (!ImageChunker::isSupported()) {
                throw new \Exception(
                    _('Chunk index needs 64-bit PHP.'),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            $set = self::_switchOn(self::CHUNK_INDEX_KEYS);
            if ([] === $set) {
                self::_sendDone(_('Chunk index is on already.'), _('Chunk Index Fix Success'));
            }
            self::_auditSetting($set[0], implode(', ', $set));
            self::_sendDone(
                sprintf(_('Turned on: %s. The Image Verify service builds the index.'), implode(', ', $set)),
                _('Chunk Index Fix Success')
            );
        } catch (\Exception $e) {
            self::sendFail($e, _('Chunk Index Fix Fail'));
        }
    }
    /**
     * Dispatch anchor for sub=fixservehttps. A GET never does the work.
     *
     * @return void
     */
    public function fixservehttps()
    {
        self::methodNotAllowed();
    }
    /**
     * The Fix button of Test: turns Serve images over HTTPS on for the
     * master node on this machine (#3043).
     *
     * Needs remoteserver.edit (the route) AND storagenode.edit (here). The
     * node is the local master of the server's storage group, read here. A
     * posted node id is never read. The save writes the one dirty column.
     *
     * @return void
     */
    public function fixservehttpsPost()
    {
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        try {
            $row = self::_serverRow((int)self::requestParam('id', 0));
            self::_refuseWithout('storagenode.edit');
            $master = self::_seenMaster((int)$row['rsStorageGroupID'], $why);
            if (null === $master) {
                throw RemoteImagePick::noMaster($why);
            }
            if (1 === (int)$master->serveHttps) {
                self::_sendDone(
                    _('The master node serves images over HTTPS already.'),
                    _('Serve Over HTTPS Fix Success')
                );
            }
            self::_save((new StorageNode((int)$master->id))->set('serveHttps', 1));
            Audit::identify('storagenode', (int)$master->id, (string)$master->name);
            Audit::markOutcome(Audit::ALLOWED, 'set serveHttps to 1 from Remote FOG Servers Test');
            self::_sendDone(
                _('The master node serves images over HTTPS.'),
                _('Serve Over HTTPS Fix Success')
            );
        } catch (\Exception $e) {
            self::sendFail($e, _('Serve Over HTTPS Fix Fail'));
        }
    }
    /**
     * Dispatch anchor for sub=replicationtoken. A GET never does the work.
     *
     * @return void
     */
    public function replicationtoken()
    {
        self::methodNotAllowed();
    }
    /**
     * The Create replication token card: an API-only user, the role Remote
     * Image Replication and one scoped token, so another FOG server can pull
     * from this one (#3043).
     *
     * A credential is minted here, so the gate is narrow. The route needs
     * remoteserver.view. The caller also needs user.create AND every
     * permission of the role (imagetransfer.pull, group.view, host.view).
     * The token goes through APIToken::generate() with the caller as issuer,
     * so its nesting check refuses a scope the caller lacks. The expiry is
     * required, and capped by FOG_API_TOKEN_MAX_DAYS in generate(). While
     * sites are in use, a site list is required and every site must be one
     * of the caller's own (Site::assertCanManage). Everything that can
     * refuse runs before the first write, and every write is one
     * transaction, so a refusal leaves no account, role grant, site row or
     * token behind. The password is random, never shown and never kept.
     * The token is in the answer once and in no log or audit row.
     *
     * @return void
     */
    public function replicationtokenPost()
    {
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        header('Cache-Control: no-store');
        $header = null;
        try {
            $denied = false;
            foreach (array_merge(['user.create'], self::REPLICATION_PERMS) as $perm) {
                // Every refusal writes its own DENIED row.
                $denied = Authorization::refuses($perm) || $denied;
            }
            if ($denied) {
                throw new \Exception(
                    _('You do not have permission to perform this action.'),
                    HTTPResponseCodes::HTTP_FORBIDDEN
                );
            }
            $roleID = self::_replicationRole();
            if (null === $roleID) {
                throw new \Exception(self::_roleMissingText(), HTTPResponseCodes::HTTP_CONFLICT);
            }
            // A posted array (name[]=x) is not a name: 400, before any cast.
            $postedName = self::requestParam('name', '');
            $name = is_string($postedName) ? strtolower(trim($postedName)) : '';
            if (!is_string($postedName)
                || 1 !== preg_match('/^[a-z0-9](?:[a-z0-9.-]{0,36}[a-z0-9])?$/', $name)
                || 1 === preg_match('/[.-]{2}/', $name)
            ) {
                throw new \Exception(
                    _('The name must be 1 to 38 characters: lowercase letters, digits, dots and hyphens, starting and ending with a letter or digit.'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
            $uname = self::REPLICATION_PREFIX . $name;
            if (mb_strlen($uname) > 50
                || 1 !== preg_match('/' . UserManagement::USERNAME_REGEX . '/', $uname)
            ) {
                throw new \Exception(
                    _('The name is not allowed for a user name.'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
            // The card never reuses an account: that would skip user.edit.
            if ((new UserManager())->exists($uname)) {
                throw new \Exception(
                    sprintf(
                        _('A user named %s exists. Pick another name, or issue a token for that user on its API tab.'),
                        $uname
                    ),
                    HTTPResponseCodes::HTTP_CONFLICT
                );
            }
            // No never-expiring token: an empty date is refused too.
            $postedExpires = self::requestParam('expires', '');
            $expires = is_string($postedExpires) ? TokenIssueForm::expiryOf(trim($postedExpires)) : null;
            if (null === $expires) {
                throw new \Exception(
                    _('The expiry date is not valid. Give a day after today, written YYYY-MM-DD.'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
            $siteIDs = [];
            if (SiteScope::sitesInUse()) {
                $posted = self::requestParam('sites', []);
                $real = self::_pickableSiteIDs();
                foreach (is_array($posted) ? $posted : [$posted] as $one) {
                    if (!is_string($one) && !is_int($one)
                        || 1 !== preg_match('/^[1-9][0-9]*$/', (string)$one)
                        || !isset($real[(int)$one])
                    ) {
                        throw new \Exception(
                            _('Pick sites from the list. The all-sites site cannot be picked.'),
                            HTTPResponseCodes::HTTP_BAD_REQUEST
                        );
                    }
                    $siteIDs[(int)$one] = (int)$one;
                }
                if ([] === $siteIDs) {
                    throw new \Exception(
                        _('Pick at least one site for the user.'),
                        HTTPResponseCodes::HTTP_BAD_REQUEST
                    );
                }
                $siteIDs = array_values($siteIDs);
                // 403 and its own DENIED row for a site the caller may not manage.
                Site::assertCanManage($siteIDs, 'user.create');
            }
            $clickerID = (int)self::$FOGUser->get('id');
            // The route needs only remoteserver.view, and the gate writes no
            // header for a view permission, so this request writes its own.
            // generate() then makes its token row the current row; the header
            // is made current again after the transaction, so the outcome
            // lands on it whether the commit works or not.
            $header = Audit::record([
                'type' => 'remoteserver.replicationtoken',
                'permission' => 'user.create',
                'subjectType' => 'user',
                'outcome' => Audit::ALLOWED,
                'renderable' => 1,
            ]);
            list($userID, $token) = self::$DB->transaction(
                function () use ($uname, $name, $siteIDs, $roleID, $expires, $clickerID) {
                    $User = (new User())
                        ->set('name', $uname)
                        ->set('password', bin2hex(random_bytes(32)))
                        ->set('display', sprintf(_('Remote pull: %s'), $name))
                        // The APIToken needs no uAllowAPI. 1 would open the
                        // legacy header and Basic path for this account.
                        ->set('api', 0)
                        ->set('apionly', 1)
                        ->set('type', 0);
                    // No legacy token: the one credential is the APIToken.
                    $User->plainInsert();
                    try {
                        $saved = $User->save();
                    } catch (DuplicateKey $e) {
                        throw new \Exception($e->sentence(), HTTPResponseCodes::HTTP_CONFLICT);
                    }
                    $userID = (int)$User->get('id');
                    if (!$saved || $userID < 1) {
                        throw new \Exception(
                            _('Add user failed!'),
                            HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                        );
                    }
                    // Before generate(): its audit row becomes the request's
                    // current row, and this names the header's subject.
                    Audit::identify('user', $userID, $uname);
                    foreach ($siteIDs as $siteID) {
                        self::$DB->query(
                            'INSERT IGNORE INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (:s, :u)',
                            [],
                            [':s' => $siteID, ':u' => $userID]
                        );
                    }
                    SiteScope::forgetCaches();
                    if (!(new User($userID))->addRole([$roleID])->save()) {
                        throw new \Exception(
                            _('The role could not be granted.'),
                            HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                        );
                    }
                    $token = APIToken::generate(
                        $userID,
                        'remote pull',
                        self::REPLICATION_PERMS,
                        $expires,
                        $clickerID
                    );
                    $refusal = TokenIssueForm::refusal($token);
                    if (!is_string($token) || 0 !== strpos($token, APIToken::PREFIX) || null !== $refusal) {
                        throw new \Exception(
                            null !== $refusal ? $refusal : _('Could not issue the token!'),
                            null !== $refusal
                                ? TokenIssueForm::refusalCode($token)
                                : (is_string($token) && APIToken::SCOPE_EXCLUDED === $token
                                    ? HTTPResponseCodes::HTTP_FORBIDDEN
                                    : HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR)
                        );
                    }
                    return [$userID, $token];
                }
            );
            // The commit worked: the header is current again, and allowed.
            Audit::restoreCurrent($header);
            Audit::markOutcome(
                Audit::ALLOWED,
                'created API-only user ' . $uname . ' and one replication token'
            );
            // Aside rows keep the request's current row. The token row is
            // written by generate(), inside the transaction.
            Audit::recordAside(
                [
                    'type' => Audit::REMOTE_PULL_USER_CREATED,
                    'subjectType' => 'user',
                    'subjectID' => $userID,
                    'subjectLabel' => $uname,
                    'permission' => 'user.create',
                    'renderable' => 1,
                    'text' => 'created API-only user for remote pull; sites: '
                        . ([] === $siteIDs ? 'none' : implode(',', $siteIDs))
                ]
            );
            Audit::recordAside(
                [
                    'type' => Audit::REMOTE_PULL_ROLE_GRANTED,
                    'subjectType' => 'user',
                    'subjectID' => $userID,
                    'subjectLabel' => $uname,
                    'permission' => 'user.create',
                    'renderable' => 1,
                    'text' => 'granted role ' . self::REPLICATION_ROLE
                ]
            );
            static::jsonSend(
                HTTPResponseCodes::HTTP_CREATED,
                (string)json_encode(
                    [
                        'msg' => _('Replication token created. Copy it now: it is shown only once.'),
                        'title' => _('Replication Token Created'),
                        'token' => $token,
                        'user' => $uname,
                        'userID' => $userID,
                        'expires' => self::toDisplay($expires)->format('Y-m-d')
                    ]
                )
            );
        } catch (\Exception $e) {
            // A failure after generate() left the token row current: it was
            // rolled back, so the header is the row to mark FAILED. The user
            // identify() named was rolled back too: drop its ID (the label
            // stays) so the row never points at a later user with that ID.
            if ($header instanceof AuditLog) {
                $header->set('subjectID', 0);
            }
            Audit::restoreCurrent($header);
            self::sendFail($e, _('Replication Token Fail'));
        }
    }
    /**
     * Whether this user may offer the Fix of a write: remoteserver.edit AND
     * the permission of the write itself. can(), not refuses(): a page view
     * writes no DENIED row.
     *
     * @param string $perm The permission of the write.
     *
     * @return bool
     */
    private static function _mayWrite(string $perm): bool
    {
        return Authorization::can('remoteserver.edit') && Authorization::can($perm);
    }
    /**
     * Refuses a handler that lacks the permission of its own write.
     *
     * @param string $perm The permission.
     *
     * @throws \Exception 403, after one DENIED audit row.
     *
     * @return void
     */
    private static function _refuseWithout(string $perm): void
    {
        if (Authorization::refuses($perm)) {
            throw new \Exception(
                _('You do not have permission to perform this action.'),
                HTTPResponseCodes::HTTP_FORBIDDEN
            );
        }
    }
    /**
     * Sets each listed setting to 1 when it is off, and flushes it for the
     * daemons. A missing row is skipped, and so is a value of 1 or more.
     *
     * @param array $keys The allow-listed keys (never from a request).
     *
     * @throws \Exception 500 naming the key when a write fails.
     *
     * @return array The keys written.
     */
    private static function _switchOn(array $keys): array
    {
        $set = [];
        foreach ($keys as $key) {
            $value = self::getSetting($key);
            if (null === $value || (int)$value >= 1) {
                continue;
            }
            if (!self::setSetting($key, '1')) {
                throw new \Exception(
                    sprintf(_('%s could not be saved.'), $key),
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                );
            }
            // setSetting() clears the web tier's file only. This raises the
            // flush marker the daemons read, as the FOG Settings save does.
            self::clearSettingsCache($key);
            $set[] = $key;
        }
        return $set;
    }
    /**
     * Names the setting a Fix wrote on this request's audit row.
     *
     * @param string $key  The first key written, the subject.
     * @param string $keys Every key written.
     *
     * @return void
     */
    private static function _auditSetting(string $key, string $keys): void
    {
        $rows = RemotePull::rows(
            'SELECT `settingID` FROM `globalSettings` WHERE `settingKey` = :k',
            [':k' => $key]
        );
        Audit::identify('setting', (int)($rows[0]['settingID'] ?? 0), $key);
        Audit::markOutcome(Audit::ALLOWED, 'set ' . $keys . ' to 1 from Remote FOG Servers Test');
    }
    /**
     * The id of the role Remote Image Replication, when it holds exactly the
     * three permissions of REPLICATION_PERMS.
     *
     * @return int|null Null when the role is missing, or an administrator
     *                  widened or emptied it.
     */
    private static function _replicationRole(): ?int
    {
        $role = RemotePull::rows(
            'SELECT `rID` FROM `roles` WHERE `rName` = :n',
            [':n' => self::REPLICATION_ROLE]
        );
        if ([] === $role) {
            return null;
        }
        $held = array_column(
            RemotePull::rows(
                'SELECT `rpName` FROM `rolePermissions` WHERE `rpRoleID` = :r',
                [':r' => (int)$role[0]['rID']]
            ),
            'rpName'
        );
        sort($held, SORT_STRING);
        return $held === self::REPLICATION_PERMS ? (int)$role[0]['rID'] : null;
    }
    /**
     * The sentence for a role that is missing or changed.
     *
     * @return string
     */
    private static function _roleMissingText(): string
    {
        return _('The role Remote Image Replication is missing or does not hold exactly imagetransfer.pull, group.view and host.view, so no token can be made here.');
    }
    /**
     * The sites the caller may pick on the replication token card.
     *
     * Only while sites are in use. Never the all-sites site. A global
     * administrator sees every site; anyone else, only their own.
     *
     * @return array site id => name
     */
    private static function _replicationSites(): array
    {
        if (!SiteScope::sitesInUse()) {
            return [];
        }
        $own = null;
        if (!Authorization::isUnrestricted()) {
            $own = SiteScope::userSiteIDs((int)self::$FOGUser->get('id'));
        }
        // By design: only an unrestricted caller sees every site. A catch-all
        // member who is not unrestricted gets only their own non-catch-all
        // sites, and Site::assertCanManage refuses the rest.
        $sites = [];
        foreach (self::_pickableSiteIDs() as $siteID => $siteName) {
            if (null === $own || in_array($siteID, $own, true)) {
                $sites[$siteID] = $siteName;
            }
        }
        return $sites;
    }
    /**
     * Every site a token user may be put in: all real sites, never the
     * all-sites (catch-all) site.
     *
     * @return array site id => name
     */
    private static function _pickableSiteIDs(): array
    {
        $sites = [];
        foreach (RemotePull::rows(
            'SELECT `siteID`, `siteName` FROM `sites` WHERE `siteCatchAll` IS NULL ORDER BY `siteName`'
        ) as $site) {
            $sites[(int)$site['siteID']] = (string)$site['siteName'];
        }
        return $sites;
    }
    /**
     * The Create replication token card (#3043).
     *
     * Shown only to a user who may use it: user.create and every permission
     * of the role. can(), so a page view writes no DENIED row. When the role
     * is missing or changed, the card says so and has no button.
     *
     * @return string The markup, or '' for a user who may not use it.
     */
    private static function _replicationCard(): string
    {
        foreach (array_merge(['user.create'], self::REPLICATION_PERMS) as $perm) {
            if (!Authorization::can($perm)) {
                return '';
            }
        }
        $html = '<div class="card card-primary card-outline" id="remoteserver-token-card">'
            . '<div class="card-header"><h4 class="card-title">'
            . \Initiator::e(_('Let another FOG server pull from this one'))
            . '</h4></div>';
        if (null === self::_replicationRole()) {
            return $html . '<div class="card-body"><div class="alert alert-warning mb-0" role="alert">'
                . \Initiator::e(self::_roleMissingText())
                . '</div></div></div>';
        }
        $limit = self::niceDate('now')->modify('+365 days')->format('Y-m-d H:i:s');
        $cap = APIToken::expiryLimit();
        if (null !== $cap && APIToken::LIMIT_UNREAD !== $cap && strtotime($cap) < strtotime($limit)) {
            $limit = $cap;
        }
        $sites = self::_replicationSites();
        $html .= '<div class="card-body"'
            . self::dataAttributes(
                [
                    'copy' => _('Copy'),
                    'copied' => _('Copied'),
                    'revoke' => _('Revoke it on the API Tokens tab of this user:'),
                    'shown-once' => _('Copy this token now. It is shown only once and is not kept.')
                ]
            )
            . '><p>'
            . \Initiator::e(
                _(
                    'Create an account and an API token for another FOG server. The token can pull images and read groups, hosts, and shareable display settings. '
                    . 'Paste it on the Remote FOG Servers page of the other server.'
                )
            )
            . '</p>'
            . '<div class="row mb-2"><label class="col-sm-3 col-form-label" for="remoteserver-token-name">'
            . \Initiator::e(_('Name of the other server'))
            . '</label><div class="col-sm-9"><input type="text" class="form-control" id="remoteserver-token-name" '
            . 'maxlength="38" spellcheck="false" autocomplete="off"></div></div>'
            . '<div class="row mb-2"><label class="col-sm-3 col-form-label" for="remoteserver-token-expires">'
            . \Initiator::e(_('Expires'))
            . '</label><div class="col-sm-9"><input type="date" class="form-control" id="remoteserver-token-expires" value="'
            . \Initiator::e(self::toDisplay($limit)->format('Y-m-d'))
            . '"></div></div>';
        if (SiteScope::sitesInUse()) {
            $html .= '<div class="row mb-2"><label class="col-sm-3 col-form-label" for="remoteserver-token-sites">'
                . \Initiator::e(_('Sites of the user'))
                . '</label><div class="col-sm-9"><select multiple class="form-select" id="remoteserver-token-sites">';
            foreach ($sites as $siteID => $siteName) {
                $html .= '<option value="' . (int)$siteID . '">' . \Initiator::e($siteName) . '</option>';
            }
            $html .= '</select></div></div>';
        }
        $html .= '<div class="row mb-2 d-none" id="remoteserver-token-result"><label class="col-sm-3 col-form-label" '
            . 'for="remoteserver-token-value">' . \Initiator::e(_('Token')) . '</label>'
            . '<div class="col-sm-9"><div class="input-group"><input type="text" class="form-control" '
            . 'id="remoteserver-token-value" readonly autocomplete="off" spellcheck="false">'
            . self::makeButton('remoteserver-token-copy', \Initiator::e(_('Copy')), 'btn btn-secondary', 'type="button"')
            . '</div><p class="text-muted mt-1 mb-0" id="remoteserver-token-note"></p></div></div>'
            . '</div><div class="card-footer">'
            . self::makeButton(
                'remoteserver-token-create',
                \Initiator::e(_('Create replication token')),
                'btn btn-primary float-end'
            )
            . '</div></div>';
        return $html;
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

    /** @return never Apply accepts POST only. */
    public function applyexport()
    {
        self::methodNotAllowed();
    }

    /** @return never Host binding uses POST for comparison and confirmation. */
    public function bindexistinghost()
    {
        self::methodNotAllowed();
    }

    /** @return void Compare one pair of hosts, or confirm the reviewed evidence. */
    public function bindexistinghostPost()
    {
        static::checkAuthAndCSRF();
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        $title = _('Bind existing host');
        try {
            $remote = (int)self::requestParam('id', 0);
            $source = (int)self::requestParam('source', 0);
            $host = self::_bindingDestination();
            $review = (string)self::requestParam('review', '');
            $selection = [$remote, $source, $host, (int)self::$FOGUser->get('id')];
            $evidence = '';
            if ('' !== $review) {
                $preview = $_SESSION['FOG_HOST_BINDING_PREVIEW'] ?? [];
                if ($selection !== ($preview['selection'] ?? null) || time() >= ($preview['expires'] ?? 0)
                    || $review !== ($preview['ref'] ?? null)
                ) {
                    throw new \RuntimeException(_('Compare the hosts again before binding.'), 409);
                }
                $evidence = $preview['evidence'];
                unset($_SESSION['FOG_HOST_BINDING_PREVIEW']);
            }
            $expected = RemoteApply::expected($remote);
            $row = self::_serverRow($remote);
            if ($source < 1) {
                throw new \RuntimeException(_('Choose a source host.'), 400);
            }
            if ('' === $expected || 1 !== (int)$row['rsEnabled'] || RemoteServer::STATE_READY !== self::_stateOf($row)) {
                throw new \RuntimeException(_('Apply a verified export from this pairing before binding a host.'), 409);
            }
            set_time_limit(0);
            // As in applyexportPost(): a long read must not hold the session lock.
            $session = session_status() === PHP_SESSION_ACTIVE;
            if ($session) {
                session_write_close();
            }
            $token = self::_readyToken($row);
            $snapshot = RemoteApply::fetch(self::_applyReader($row, $token), $expected);
            $comparison = RemoteApply::existingHost(
                $remote,
                $snapshot,
                $source,
                $host,
                self::_applyPairLock($remote, $row),
                $evidence,
                '1' === (string)self::requestParam('acknowledged', '')
            );
            if ('' === $review) {
                $ref = bin2hex(random_bytes(16));
                if ($session) {
                    // No new cookie: the user can have signed out during the read.
                    $id = session_id();
                    session_start(['use_cookies' => 0]);
                    if (session_id() !== $id) {
                        session_destroy();
                        throw new \RuntimeException(_('Compare the hosts again before binding.'), 409);
                    }
                }
                $_SESSION['FOG_HOST_BINDING_PREVIEW'] = [
                    'selection' => $selection, 'expires' => time() + 600, 'ref' => $ref, 'evidence' => $comparison['review'],
                ];
                $comparison['review'] = $ref;
                static::jsonSend(HTTPResponseCodes::HTTP_SUCCESS, (string)json_encode([
                    'comparison' => $comparison, 'title' => $title,
                    'msg' => $comparison['bound']
                        ? _('These hosts are bound to each other already.')
                        : _('Review both hosts before binding.'),
                ], JSON_INVALID_UTF8_SUBSTITUTE));
            }
            self::_sendDone(_('Host bound.'), $title);
        } catch (\Exception $e) {
            self::sendFail($e, $title);
        }
    }

    /** @return never Host release uses POST only. */
    public function releaseboundhost()
    {
        self::methodNotAllowed();
    }

    /** @return void Release one existing host from this source. */
    public function releaseboundhostPost()
    {
        static::checkAuthAndCSRF();
        header('Content-Type: application/json');
        $title = _('Release host binding');
        try {
            $host = self::_bindingDestination();
            if ('1' !== (string)self::requestParam('confirmed', '')) {
                throw new \RuntimeException(_('Confirm release of the selected host first.'), 400);
            }
            $remote = (int)self::requestParam('id', 0);
            $lock = $remote > 0 ? self::_applyPairLock($remote, self::_serverRow($remote)) : null;
            RemoteApply::releaseHost($remote, $host, $lock);
            self::_sendDone(_('Host released.'), $title);
        } catch (\Exception $e) {
            self::sendFail($e, $title);
        }
    }

    private static function _bindingDestination(): int
    {
        $host = filter_var(self::requestParam('host', ''), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (false === $host) {
            throw new \RuntimeException(_('Choose a local host.'), 400);
        }
        if (Authorization::refuses('remoteserver.edit') || Authorization::refuses('host.edit')
            || !Authorization::objectInScope('host', $host)
        ) {
            throw new \RuntimeException(_('You do not have permission to change this host binding.'), 403);
        }
        return $host;
    }

    /** The read of the source that Apply and Compare hosts share. It needs both permissions. */
    private static function _applyReader(array $row, string $token): callable
    {
        return static function (string $path) use ($row, $token): string {
            return self::_request($row, $token, $path, 'GET', 200, self::EXPORT_MAX, 'group.view, host.view');
        };
    }

    private static function _applyPairLock(int $id, array $row): callable
    {
        return static function () use ($id, $row): string {
            $current = self::_serverRow($id, true);
            foreach (['rsURL', 'rsPin', 'rsPendingPin', 'rsTokenCipher', 'rsEnabled'] as $field) {
                if ($row[$field] !== $current[$field]) {
                    throw new \RuntimeException(_('The settings of this source server changed. Nothing was saved. Reload the page and try again.'), 409);
                }
            }
            return (string)$current['rsPin'];
        };
    }

    public function applyhostsnapins()
    {
        self::methodNotAllowed();
    }

    /** Read a preview or apply only the reviewed assignments of one host. */
    public function applyhostsnapinsPost()
    {
        self::checkAuthAndCSRF();
        set_time_limit(0);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        header('Content-Type: application/json');
        $title = _('Apply host Snapin assignments');
        try {
            RemoteHostSnapinApply::authorize();
            $peer = (int)self::requestParam('id', 0);
            $host = (int)self::requestParam('source', 0);
            $review = (string)self::requestParam('review', '');
            $confirmed = json_decode((string)self::requestParam('confirmed', '[]'), true);
            if ($peer < 1 || $host < 0 || !is_array($confirmed) || ($review !== '' && !preg_match('/^[0-9a-f]{64}$/D', $review))) {
                throw new \RuntimeException(_('The Snapin assignment request is invalid.'), 400);
            }
            $result = RemoteApplySchedule::withPeer($peer, static function (callable $held) use ($peer, $host, $review, $confirmed): array {
                $row = self::_serverRow($peer);
                $server = RemoteApply::expected($peer);
                if ($server === '' || (int)$row['rsEnabled'] !== 1 || self::_stateOf($row) !== RemoteServer::STATE_READY) {
                    throw new \RuntimeException(_('Apply a verified export from this pairing first.'), 409);
                }
                $token = self::_readyToken($row);
                $records = RemoteHostSnapinApply::fetch(self::_applyReader($row, $token), $server);
                if ($host === 0) {
                    $withheld = RemoteHostSnapinApply::withheld($records, $server);
                    return [
                        'hosts' => RemoteHostSnapinApply::hosts($records),
                        'withheld' => $withheld < 1 ? '' : sprintf(
                            ngettext(
                                'The source did not share the Snapin list of %d host. Check there that each Snapin of the host allows remote pull and has a hash, and check the token permissions.',
                                'The source did not share the Snapin lists of %d hosts. Check there that each Snapin of these hosts allows remote pull and has a hash, and check the token permissions.',
                                $withheld
                            ),
                            $withheld
                        ),
                    ];
                }
                if (!array_key_exists($host, $records) || $records[$host] === null) {
                    throw new \RuntimeException(_('The source did not share the complete Snapin assignment list for this host.'), 409);
                }
                $record = $records[$host];
                $source = new RemoteSnapinSource($row);
                $catalog = RemoteHostSnapinApply::catalog([$source, 'catalog'], $record['assignments']);
                $pair = self::_applyPairLock($peer, $row);
                return RemoteHostSnapinApply::take(
                    $peer,
                    $server,
                    $host,
                    $record['origin'],
                    $record['assignments'],
                    $catalog,
                    static function () use ($held, $pair): string {
                        $held();
                        return $pair();
                    },
                    $review,
                    $confirmed
                );
            });
            if (isset($result['applied'])) {
                self::_sendDone(_('Host Snapin assignments applied.'), $title, $result);
            }
            static::jsonSend(HTTPResponseCodes::HTTP_SUCCESS, (string)json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE));
        } catch (\Exception $error) {
            self::sendFail($error, $title);
        }
    }

    public function applyhostprinters()
    {
        self::methodNotAllowed();
    }

    /** List eligible hosts, preview their mappings, or add reviewed assignments. */
    public function applyhostprintersPost()
    {
        self::checkAuthAndCSRF();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        header('Content-Type: application/json');
        $title = _('Apply host printer assignments');
        try {
            RemoteHostPrinterApply::authorize();
            $peer = filter_var(self::requestParam('id', 0), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $host = filter_var(self::requestParam('source', 0), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
            $review = self::requestParam('review', '');
            if ($peer === false || $host === false || !is_string($review)
                || ($review !== '' && ($host === 0 || !preg_match('/^[0-9a-f]{64}$/D', $review)))
            ) {
                throw new \RuntimeException(_('The printer assignment request is invalid.'), 400);
            }
            $result = RemoteApplySchedule::withPeer($peer, static function (callable $held) use ($peer, $host, $review): array {
                $row = self::_serverRow($peer);
                $server = RemoteApply::expected($peer);
                if ($server === '' || (int)$row['rsEnabled'] !== 1 || self::_stateOf($row) !== RemoteServer::STATE_READY) {
                    throw new \RuntimeException(_('Apply a verified export from this pairing first.'), 409);
                }
                $token = self::_readyToken($row);
                $read = static fn (string $path): string =>
                    self::_request($row, $token, $path, 'GET', 200, self::EXPORT_MAX, 'host.view');
                $records = RemoteHostPrinterApply::fetch($read, $server);
                if ($host === 0) {
                    return ['hosts' => RemoteHostAssignments::hosts($records)];
                }
                $record = $records[$host] ?? null;
                if ($record === null) {
                    throw new \RuntimeException(_('The source did not share the printer assignment list for this host.'), 409);
                }
                $catalog = RemoteHostPrinterApply::catalog(
                    static fn (int $after): array => self::_printerCatalog($row, $after),
                    $server,
                    $record['assignments']
                );
                $pair = self::_applyPairLock($peer, $row);
                return RemoteHostPrinterApply::take(
                    $peer,
                    $server,
                    $host,
                    $record,
                    $catalog,
                    static function () use ($held, $pair): string {
                        $held();
                        return $pair();
                    },
                    $review
                );
            });
            if (isset($result['applied'])) {
                self::_sendDone(_('Host printer assignments applied.'), $title, $result);
            }
            static::jsonSend(HTTPResponseCodes::HTTP_SUCCESS, (string)json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE));
        } catch (\Exception $error) {
            self::sendFail($error, $title);
        }
    }

    /** @return void Read the paired source, then apply its complete export. */
    public function applyexportPost()
    {
        static::checkAuthAndCSRF();
        set_time_limit(0);
        // As in pullfirmwarePost(): a long read must not hold the session lock.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        header('Content-Type: application/json');
        $title = _('Apply source export');
        try {
            if (Authorization::refuses('remoteserver.edit')) {
                throw new \RuntimeException(_('You do not have permission to apply these records.'), 403);
            }
            $id = (int)self::requestParam('id', 0);
            $site = (int)self::requestParam('site', 0);
            $assignments = '1' === (string)self::requestParam('imageAssignments', '');
            $settings = '1' === (string)self::requestParam('hostSettings', '');
            [$row, $snapshot, $result] = RemoteApplySchedule::withPeer($id, static function (callable $held) use ($id, $site, $assignments, $settings): array {
                $row = self::_serverRow($id);
                if (1 !== (int)$row['rsEnabled'] || RemoteServer::STATE_READY !== self::_stateOf($row)) {
                    throw new \RuntimeException(_('Enable the source, confirm its pin, and save a token first.'), 409);
                }
                $token = self::_readyToken($row);
                $snapshot = RemoteApply::fetch(
                    self::_applyReader($row, $token),
                    RemoteApply::expected($id),
                    RemoteApply::FETCH_SECONDS,
                    $assignments,
                    $settings
                );
                $lockPair = self::_applyPairLock($id, $row);
                $result = RemoteApply::apply(
                    $id,
                    $snapshot,
                    $site,
                    static function () use ($held, $lockPair): string {
                        $held();
                        return $lockPair();
                    },
                    (string)self::requestParam('confirmserver', ''),
                    null,
                    static function (array $summary, string $server) use ($id, $row, $held): void {
                        $held();
                        RemoteApplySchedule::recordManual($id, $row, $server);
                    }
                );
                return [$row, $snapshot, $result];
            });
            Audit::identify('remoteserver', $id, (string)$row['rsName']);
            if (isset($result['confirm'])) {
                Audit::markOutcome(Audit::FAILED, 'the certificate is not the one recorded for server ID ' . $result['confirm']);
                static::jsonSend(HTTPResponseCodes::HTTP_CONFLICT, (string)json_encode([
                    'error' => sprintf(
                        _('Nothing was applied. The server ID %s belonged to a server with another certificate. Confirm only when this is the same server. It then controls the records that the old one applied here.'),
                        $result['confirm']
                    ),
                    'title' => $title, 'confirmserver' => $result['confirm'],
                ]));
            }
            if ($result['confirmed']) {
                Audit::markOutcome(Audit::ALLOWED, 'confirmed a new certificate for server ID ' . $snapshot['serverId']);
            }
            $lines = [sprintf(_('Created: %d. Updated: %d.'), $result['created'], $result['updated'])];
            if (!empty($result['imageAssignmentsUnsupported'])) {
                $lines[] = self::_imagesUnsupported();
            }
            if (!empty($result['hostSettingsUnsupported'])) {
                $lines[] = self::_settingsUnsupported();
            }
            if ($result['unshared'] > 0) {
                $lines[] = sprintf(
                    ngettext(
                        'The source did not share the image assignment of %d host. Check there that the image is enabled, allows remote pull, and is not a WIM edition image, and check the token permissions.',
                        'The source did not share the image assignment of %d hosts. Check there that the image is enabled, allows remote pull, and is not a WIM edition image, and check the token permissions.',
                        $result['unshared']
                    ),
                    $result['unshared']
                );
            }
            foreach ($result['conflicts'] as $item) {
                $source = $snapshot['collections'][$item['type']][$item['id']] ?? [];
                $line = [
                    $item['type'],
                    $item['id'],
                    $source['name'] ?? '',
                    $item['reason'] ?? implode(', ', $item['fields']),
                ];
                $lines[] = isset($item['local'])
                    ? sprintf(
                        _('Conflict: %1$s %2$d %3$s (%4$s). Local host %5$d %6$s has the same MAC address.'),
                        ...array_merge($line, [$item['local']['id'], $item['local']['name']])
                    )
                    : sprintf(_('Conflict: %s %d %s (%s)'), ...$line);
            }
            foreach ($result['pending'] as $item) {
                $lines[] = sprintf(
                    _('Pending membership: %d (group %d of server %s, host %d of server %s)'),
                    $item['id'],
                    $item['group']['id'],
                    $item['group']['serverId'],
                    $item['host']['id'],
                    $item['host']['serverId']
                );
            }
            foreach ($result['missing'] as $item) {
                $lines[] = sprintf('%s: %s %d', _('No longer in the export of this server'), $item['type'], $item['id']);
            }
            self::_sendDone($lines[0], $title, ['details' => $lines] + $result);
        } catch (\Exception $e) {
            self::sendFail($e, $title);
        }
    }

    /** @return string The line of the report and of the schedule card. */
    private static function _imagesUnsupported(): string
    {
        return _('The source server does not support image assignments. Update it to use this option.');
    }

    /** @return string The line of the report and of the schedule card. */
    private static function _settingsUnsupported(): string
    {
        return _('The source server does not support host deployment settings. Update it to use this option.');
    }

    /** @return never Schedule configuration is POST only. */
    public function saveapplyschedule()
    {
        self::methodNotAllowed();
    }

    /** @return void Save one peer's schedule as the current operator. */
    public function saveapplyschedulePost()
    {
        static::checkAuthAndCSRF();
        header('Content-Type: application/json');
        $title = _('Scheduled Apply');
        try {
            $interval = filter_var(self::requestParam('interval', ''), FILTER_VALIDATE_INT);
            $site = filter_var(self::requestParam('site', '0'), FILTER_VALIDATE_INT);
            $groups = preg_split('/[\s,]+/', trim((string)self::requestParam('groupsids', '')), -1, PREG_SPLIT_NO_EMPTY);
            if (false === $interval || false === $site || false === $groups) {
                throw new \RuntimeException(_('Enter an interval and destination site.'), 400);
            }
            RemoteApplySchedule::configure(
                (int)self::requestParam('id', 0),
                '1' === (string)self::requestParam('enabled', ''),
                [
                    'interval' => $interval, 'site' => $site,
                    'hosts' => '1' === (string)self::requestParam('hosts', ''),
                    'imageAssignments' => '1' === (string)self::requestParam('imageAssignments', ''),
                    'snapinAssignments' => '1' === (string)self::requestParam('snapinAssignments', ''),
                    'printerAssignments' => '1' === (string)self::requestParam('printerAssignments', ''),
                    'hostSettings' => '1' === (string)self::requestParam('hostSettings', ''),
                    'groups' => '1' === (string)self::requestParam('groups', ''),
                    'groupIds' => array_map(static fn (string $id) => filter_var($id, FILTER_VALIDATE_INT), $groups),
                ]
            );
            self::_sendDone(_('Schedule saved.'), $title);
        } catch (\Exception $error) {
            self::sendFail($error, $title);
        }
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
                            true,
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
    public function importText(string $text, bool $isJson, bool $remote = false): array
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
    private static function _serverRow(int $id, bool $lock = false): array
    {
        $rows = RemotePull::rows(
            'SELECT * FROM `remoteServers` WHERE `rsID` = :id' . ($lock ? ' FOR UPDATE' : ''),
            [':id' => $id]
        );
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
        if ($checkGroup && $groupID < 1) {
            throw new \Exception(
                _('Choose a storage group to pull into.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        if ($checkGroup && null === self::_seenMaster($groupID, $why)) {
            throw new \Exception(
                $why ?? _('The master node of this storage group is not on this machine.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
    }
    /**
     * RemoteImagePick::seenMaster(): the master node that this user can see.
     *
     * @param int         $groupID The storage group.
     * @param string|null $why     as RemoteImagePick::seenMaster()
     *
     * @return object|null
     */
    private static function _seenMaster(int $groupID, ?string &$why = null)
    {
        return RemoteImagePick::seenMaster($groupID, $why);
    }
    /**
     * The storage group, or 0 when the user cannot see it: a server whose group
     * was deleted has none (#4174).
     *
     * @param int $groupID The storage group.
     *
     * @return int
     */
    private static function _seenGroup(int $groupID): int
    {
        return 'storagegroup' === (StoragePools::hiddenGroup([$groupID])[0] ?? '') ? 0 : $groupID;
    }
    /**
     * A request to a source: pinned to the confirmed pin, with the Bearer
     * token. A body is read to a bound and never returned whole on a failure.
     *
     * @param array  $row     The remoteServers row.
     * @param string $token   The token in the clear.
     * @param string $path    The path under the web root.
     * @param string $method  GET or POST.
     * @param int    $okCode  The status whose body is kept.
     * @param int    $max     The largest body read.
     * @param int    $timeout Request time limit in seconds.
     *
     * @throws \Exception The failure, with the cause and no response body.
     *
     * @return array HTTP and curl status with the bounded response body
     */
    private static function _pinnedResponse(
        array $row,
        string $token,
        string $path,
        string $method,
        int $okCode,
        int $max,
        int $timeout
    ): array {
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
            + [CURLOPT_TIMEOUT => $timeout];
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
        return ['body' => $body] + $answer;
    }

    /**
     * Read the expected body from the existing pinned pairing transport.
     *
     * @param array  $row    Stored pairing
     * @param string $token  Pairing credential
     * @param string $path   API path
     * @param string $method HTTP method
     * @param int    $okCode Expected HTTP status
     * @param int    $max    Maximum response bytes
     * @param string $needs  The permissions that a refusal names, or ''
     * @param array  $texts  status => the refusal text of this path
     *
     * @return string
     */
    private static function _request(
        array $row,
        string $token,
        string $path,
        string $method,
        int $okCode,
        int $max,
        string $needs = '',
        array $texts = []
    ): string {
        $answer = self::_pinnedResponse($row, $token, $path, $method, $okCode, $max, self::REQUEST_TIMEOUT);
        $status = (int)($answer['status'] ?? 0);
        $errno = (int)($answer['errno'] ?? 0);
        $error = (string)($answer['error'] ?? '');
        if (RemotePull::CURLE_PIN === $errno) {
            throw new \Exception(
                _('The key of the source server does not match the confirmed pin.'),
                HTTPResponseCodes::HTTP_BAD_GATEWAY
            );
        }
        if (isset($texts[$status])) {
            throw new \Exception($texts[$status], HTTPResponseCodes::HTTP_CONFLICT);
        }
        // 409, not the source's code: a 401 or 403 here would read as this
        // server refusing the administrator.
        if (401 === $status) {
            throw new \Exception(RemoteSnapinSource::tokenRefused(), HTTPResponseCodes::HTTP_CONFLICT);
        }
        if (403 === $status) {
            throw new \Exception(
                '' === $needs
                    ? sprintf(_('The source server refused the token (HTTP %d).'), $status)
                    : sprintf(
                        _('The source server refused the token (HTTP %1$d). On the source server, the token and its user need %2$s.'),
                        $status,
                        $needs
                    ),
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
        return $answer['body'];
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
            self::_request($row, $token, $path, 'GET', 200, self::EXPORT_MAX, $class . '.view'),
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
     * @param array  $texts status => the refusal text, as in _request()
     *
     * @throws \Exception When the list cannot be read.
     *
     * @return array each: id, name, generation, size, transferable
     */
    private static function _list(array $row, string $token, array $texts = []): array
    {
        $doc = json_decode(
            self::_request($row, $token, '/api/v1/imagetransfer' . RemotePull::ENGINES_QUERY, 'GET', 200, RemotePull::LIST_MAX, 'imagetransfer.pull', $texts),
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
        $body = self::_request(
            $row,
            $token,
            '/api/v1/imagetransfer/' . $remoteID . RemotePull::ENGINES_QUERY,
            'POST',
            201,
            RemotePull::GRANT_MAX,
            'imagetransfer.pull'
        );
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
     * What the page shows of the link of an image.
     *
     * @param array $link The remoteImages row.
     *
     * @return array
     */
    private static function _linkOf(array $link): array
    {
        return [
            'id' => (int)$link['riID'],
            'imageID' => (int)$link['riLocalImageID'],
            'state' => (string)$link['riState'],
            'message' => (string)$link['riMessage'],
            'auto' => (int)$link['riAuto'],
            'lastSuccess' => (string)$link['riLastSuccess']
        ];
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
        // A linked row has the defaults too: after an unlink the page offers
        // Pull at once, also when the source does not answer (#4405).
        $row = $item + ['link' => null === $link ? null : self::_linkOf($link)];
        $row['defaultName'] = self::_freeName($item['name']);
        $row['defaultPath'] = RemoteImagePick::freePath($item['name'], $root);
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
            if (!RemoteImagePick::nameTaken($try)) {
                return $try;
            }
            $suffix = ' (' . $i . ')';
            $try = mb_substr($name, 0, self::IMAGE_NAME_MAX - mb_strlen($suffix)) . $suffix;
        }
        return $try;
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
     * @param string $name    The name.
     * @param int    $max     The longest name, in characters.
     * @param string $message The answer for a name that fails.
     *
     * @throws \Exception 400
     *
     * @return void
     */
    private static function _checkName(string $name, int $max, string $message): void
    {
        if ('' === $name || mb_strlen($name) > $max) {
            throw new \Exception($message, HTTPResponseCodes::HTTP_BAD_REQUEST);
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
