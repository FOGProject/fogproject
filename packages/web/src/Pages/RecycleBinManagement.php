<?php
/**
 * Recently Deleted management page.
 *
 * PHP version 7.4+
 *
 * @category RecycleBinManagement
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Items\RecycleBin;
use FOG\Items\RecyclePolicy;
use FOG\Router\Problem;

/**
 * Lists and manages authorized recycle bin entries.
 */
class RecycleBinManagement extends FOGPage
{
    /** The node this page answers for. */
    public $node = 'recyclebin';

    /** The grid supplies its own actions, so omit the generic delete button. */
    public $selectable = false;

    /** The filter value of the entries whose type FOG no longer has. */
    const UNAVAILABLE = '_unavailable';

    /**
     * Initializes the Recently Deleted page.
     *
     * @param string $name the page title
     */
    public function __construct($name = '')
    {
        $this->name = $name ?: _('Recently Deleted');
        parent::__construct($this->name);
    }

    /**
     * Shows the shared recycle bin. The iPXE node keeps its detailed view.
     *
     * @param mixed ...$args unused page arguments
     *
     * @return void
     */
    public function index(...$args)
    {
        $this->title = _('Recently Deleted');
        $this->headerData = [
            _('Object type'), _('Name'), _('Deleted at'), _('Deleted by'), _('Retention remaining')
        ];
        $this->attributes = array_fill(0, count($this->headerData), []);
        $options = '<option value="">' . _('All types') . '</option>';
        // One option per type the user may view, by name.
        $labels = [];
        foreach (RecycleBin::types() as $type => $entry) {
            if (Authorization::can($entry['node'] . '.view')) {
                $labels[$type] = $entry['label'];
            }
        }
        natcasesort($labels);
        foreach ($labels as $type => $label) {
            $options .= '<option value="' . \Initiator::e($type) . '">'
                . \Initiator::e($label) . '</option>';
        }
        // The entries of a removed plugin are for an administrator only.
        if (Authorization::can('*')) {
            $options .= '<option value="' . self::UNAVAILABLE . '">'
                . _('Unavailable types') . '</option>';
        }
        $filter = '<label for="recycleBinType">' . _('Object type') . '</label>'
            . ' <select id="recycleBinType" class="form-select form-select-sm w-auto d-inline-block">'
            . $options . '</select>';
        // Both act on the ticked rows, so both are on the left.
        $buttons = self::makeButton(
            'recycleBinPurge',
            _('Delete permanently'),
            'btn btn-danger float-start',
            'disabled'
        ) . self::makeButton(
            'recycleBinRestore',
            _('Restore selected'),
            'btn btn-secondary float-start',
            'disabled'
        );
        // The script writes the list, and shows the lines that belong to it.
        $modal = self::makeModal(
            'recycleBinPurgeModal',
            _('Confirm delete'),
            '<ul class="text-break" id="recycleBinPurgeList" style="max-height: 15em; overflow: auto"></ul>'
            . '<p>' . _('This cannot be undone.') . '</p>'
            . '<p class="d-none" id="recycleBinPurgeScripts">'
            . _('The scripts of a storage group are deleted too.') . '</p>'
            . '<p class="d-none" id="recycleBinPurgeFiles">'
            . _('Files that wait for this delete are removed from the storage nodes.') . '</p>'
            . '<p class="mb-0" id="recycleBinPurgeProgress" role="status"></p>',
            self::makeButton(
                'cancelRecycleBinPurge',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'data-bs-dismiss="modal"'
            ) . self::makeButton(
                'confirmRecycleBinPurge',
                _('Delete permanently'),
                'btn btn-outline-secondary float-end'
            ),
            '',
            'danger'
        );
        // The texts of fog.recyclebin.list.js.
        $texts = '';
        foreach ([
            'title' => _('Recently Deleted'),
            'progress' => _('%1$d of %2$d'),
            'stop' => _('Stop'),
            // The script picks one by the count. ngettext() with 1 and with
            // 2 gives the translator's singular and plural form.
            'delete-one' => ngettext('Delete %d item', 'Delete %d items', 1),
            'delete-many' => ngettext('Delete %d item', 'Delete %d items', 2),
            'restore-one' => ngettext('Restored: %d item.', 'Restored: %d items.', 1),
            'restore-many' => ngettext('Restored: %d item.', 'Restored: %d items.', 2),
            'purge-one' => ngettext('Deleted permanently: %d item.', 'Deleted permanently: %d items.', 1),
            'purge-many' => ngettext('Deleted permanently: %d item.', 'Deleted permanently: %d items.', 2),
            'not-allowed' => _('You may not change this item, or its plugin is not installed.'),
            'no-answer' => _('The server gave no answer.'),
            // RecycleBin::restore() starts its answer with this one.
            'menu-restored' => _('Restored %s.')
        ] as $key => $text) {
            $texts .= ' data-' . $key . '="' . \Initiator::e($text) . '"';
        }
        echo $this->_box(
            $this->title,
            $filter . $this->process(12, 'dataTable', $buttons, 'display table table-bordered table-striped', false),
            ['footer' => $modal, 'bodyId' => 'recycleBin', 'bodyAttrs' => ltrim($texts)]
        );
    }

    /**
     * Serves the metadata grid through the same gate on GET and POST.
     *
     * @return void
     */
    public function recyclebinlist()
    {
        $this->recyclebinlistPost();
    }

    /**
     * Returns only metadata for object types the actor may view.
     *
     * @return void
     */
    public function recyclebinlistPost()
    {
        self::checkAuthAndCSRF();
        $filter = (string)filter_input(INPUT_POST, 'type');
        $rows = [];
        try {
            foreach (RecycleBin::types() as $type => $entry) {
                if ('' !== $filter && $type !== $filter) {
                    continue;
                }
                $purge = Authorization::can($entry['node'] . '.delete');
                foreach (RecycleBin::listObjects($type) as $row) {
                    // The restore checks this permission. It is '*' for a
                    // user, a role, a user group or a site (D3). It is also
                    // '*' for a plugin copy with a role or user group mapping.
                    $restore = RecyclePolicy::mayRestore($type, $row['restorePermission']);
                    unset($row['restorePermission']);
                    $rows[] = $row + [
                        'node' => $entry['node'],
                        'restore' => $restore,
                        'purge' => $purge
                    ];
                }
            }
            // A removed plugin's entries: '*' may purge them, nobody can
            // restore them until the plugin is back.
            if ('' === $filter || self::UNAVAILABLE === $filter) {
                foreach (RecycleBin::listUnavailable() as $row) {
                    $rows[] = $row + ['node' => '*', 'restore' => false, 'purge' => true];
                }
            }
        } catch (\Exception $e) {
            Problem::logInternal($e, 'recently deleted list');
            $this->_jsonExit(500, ['error' => Problem::genericText()]);
        }
        $this->_jsonExit(200, ['data' => $rows]);
    }

    /**
     * Refuses a restore sent without POST.
     *
     * @return void
     */
    public function recyclebinrestore()
    {
        $this->_jsonExit(405, [
            'error' => _('This endpoint only accepts POST.'),
            'title' => _('Restore Failed')
        ]);
    }

    /**
     * Refuses a permanent deletion sent without POST.
     *
     * @return void
     */
    public function recyclebinpurge()
    {
        $this->_jsonExit(405, [
            'error' => _('This endpoint only accepts POST.'),
            'title' => _('Delete Failed')
        ]);
    }

    /**
     * Restores an item selected in the shared grid.
     *
     * @return void
     */
    public function recyclebinrestorePost()
    {
        $this->_changeRecycleBinObject(true);
    }

    /**
     * Permanently removes a snapshot selected in the shared grid.
     *
     * @return void
     */
    public function recyclebinpurgePost()
    {
        $this->_changeRecycleBinObject(false);
    }

    /**
     * Applies the selected action after authentication and CSRF validation.
     *
     * @param bool $restore whether to restore the object
     *
     * @return void
     */
    private function _changeRecycleBinObject($restore)
    {
        self::requirePostMethod();
        self::checkAuthAndCSRF();
        $ids = filter_input(INPUT_POST, 'remitems', FILTER_VALIDATE_INT, FILTER_REQUIRE_ARRAY);
        if (!is_array($ids) || count($ids) !== 1 || (int)reset($ids) < 1) {
            $this->_jsonExit(400, ['error' => _('Select one deleted item.')]);
        }
        try {
            $report = RecycleBin::changeObject((int)reset($ids), $restore);
        } catch (\Throwable $e) {
            $status = (int)$e->getCode();
            if (in_array($status, [403, 404, 409], true) && !$e instanceof \PDOException) {
                $this->_jsonExit($status, ['error' => $e->getMessage()]);
            }
            // The reference of the answer finds this entry (#4630).
            Problem::logInternal(
                self::isDatabaseError($e) ? self::faultText($e->getMessage()) : $e,
                'recycle bin'
            );
            self::error('Recycle bin: ' . self::stripQueryDebug($e->getMessage()));
            $this->_jsonExit(500, ['error' => _('The recycle bin operation failed.')]);
        }
        // One whole sentence per type and reason: a sentence built from
        // translated fragments cannot be translated.
        $skippedText = [
            'host' => [
                'missing' => _('Host #%d was not restored: it no longer exists.'),
                'scope' => _('Host #%d was not restored: it is outside your sites.')
            ],
            'group' => [
                'missing' => _('Group #%d was not restored: it no longer exists.'),
                'scope' => _('Group #%d was not restored: it is outside your sites.')
            ],
            'bundle' => [
                'missing' => _('Bundle #%d was not restored: it no longer exists.'),
                'scope' => _('Bundle #%d was not restored: it is outside your sites.'),
                'assigned' => _('Bundle #%d was not restored: it already holds this printer.'),
                'certificate' => _('Bundle #%d was not restored: it holds a client certificate, and you cannot change who gets one.')
            ],
            'certificate' => [
                'missing' => _('Client certificate #%d was not restored: it no longer exists.'),
                'certificate' => _('Client certificate #%d was not restored: you cannot change who gets a client certificate.')
            ],
            'hardwaremodelimageassociation' => [
                'permission' => _('Image #%1$d of hardware model #%2$d was not restored: you cannot change the images of a hardware model.')
            ],
            'hardwaremodelbundleassociation' => [
                'permission' => _('Bundle #%1$d of hardware model #%2$d was not restored: you cannot change what a hardware model grants.'),
                'certificate' => _('Bundle #%1$d of hardware model #%2$d was not restored: it holds a client certificate, and you cannot change who gets one.')
            ],
            'hardwaremodelrule' => [
                'duplicate' => _('Rule #%1$d of hardware model #%2$d was not restored: another rule for any manufacturer has the same conditions.')
            ]
        ];
        $defaultOffText = [
            'host' => _('Host #%d (%s) was restored without the default printer flag.'),
            'group' => _('Group #%d (%s) was restored without the default printer flag.')
        ];
        // A pair with no sentence of its own still gets a line, so no
        // skipped link disappears from the notes.
        $skipped = [];
        foreach ($report['skipped'] as $item) {
            $format = $skippedText[$item['type']][$item['reason']]
                ?? null;
            if (!$format && 'parent' === $item['reason']) {
                $skipped[] = sprintf(
                    _('A saved %1$s row (#%2$d) was not restored: the row it belongs to was not restored.'),
                    $item['type'],
                    $item['id']
                );
                continue;
            }
            $skipped[] = $format
                ? sprintf($format, $item['id'], $item['model'] ?? 0)
                : sprintf(_('The %1$s dependency #%2$d was unavailable.'), $item['type'], $item['id']);
        }
        // The generic engine (#3158): parents it cleared, rows it could not
        // keep, and surviving rows it pointed back (D10).
        foreach ((array)($report['nulled'] ?? []) as $item) {
            $skipped[] = sprintf(
                _('The %1$s #%2$d it named no longer exists or is outside your scope, so that field is now empty.'),
                $item['type'],
                $item['id']
            );
        }
        $unrestorable = array_sum((array)($report['unrestorable'] ?? []));
        if ($unrestorable) {
            $skipped[] = sprintf(
                ngettext(
                    '%d related row was not kept, because no declared key ties it to the item.',
                    '%d related rows were not kept, because no declared key ties them to the item.',
                    $unrestorable
                ),
                $unrestorable
            );
        }
        $pluginGone = (int)($report['pluginGone'] ?? 0);
        if ($pluginGone) {
            $skipped[] = sprintf(
                ngettext(
                    '%d related row was not restored, because its plugin is not installed now.',
                    '%d related rows were not restored, because their plugin is not installed now.',
                    $pluginGone
                ),
                $pluginGone
            );
        }
        $repointed = (int)($report['repointed'] ?? 0);
        if ($repointed) {
            $skipped[] = sprintf(
                ngettext(
                    '%d row that named the item now names it again.',
                    '%d rows that named the item now name it again.',
                    $repointed
                ),
                $repointed
            );
        }
        $notRepointed = (int)($report['notRepointed'] ?? 0);
        if ($notRepointed) {
            $skipped[] = sprintf(
                ngettext(
                    '%d row that named the item was left as it is: it changed since, or it is outside your scope.',
                    '%d rows that named the item were left as they are: they changed since, or they are outside your scope.',
                    $notRepointed
                ),
                $notRepointed
            );
        }
        // A registration profile makes its boot menu entry again (#3158).
        if (!empty($report['remade'])) {
            $skipped[] = _(
                'The boot menu entry was made again, after Quick Registration. '
                . 'Changes made by hand to the old entry, and its password and networks, are not kept.'
            );
        }
        // An image or a snapin (#3158): the files it held, and the work its
        // delete canceled, which a restore does not bring back.
        $filesKept = (int)($report['filesKept'] ?? 0);
        if ($filesKept) {
            $skipped[] = _('FOG kept its files and canceled the file delete queued with it.');
        }
        $canceledText = [
            'image' => _('Tasks and boot PINs that the delete canceled stay canceled.'),
            'snapin' => _('Snapin tasks and jobs that the delete canceled stay canceled.')
        ];
        if (isset($canceledText[$report['canceledWork'] ?? ''])) {
            $skipped[] = $canceledText[$report['canceledWork']];
        }
        // The other image is not named: the caller may not see it (#4461).
        // FOG refuses a capture only of the outer one of two nested folders.
        if (isset($report['sharedFolder'])) {
            $skipped[] = sprintf(
                _(
                    'The folder %s overlaps the folder of another image. '
                    . 'A capture of one of the two images can replace the files of the other, or FOG refuses the capture. '
                    . 'Change the path of one of the two images.'
                ),
                $report['sharedFolder']
            );
        }
        // A user (#3158 unit 5b, D8): turned off, with no way in. One
        // sentence per type, as for the yielded flag below.
        // The sign-in sentence is left out when a sign-in ID did not come
        // back: the notes below say why.
        $noSignIn = array_sum(array_diff_key((array)($report['links'] ?? []), ['linked' => 0]))
            + array_sum(array_intersect_key((array)($report['omitted'] ?? []), RecyclePolicy::IDENTITY_LINKS));
        $externalText = $noSignIn
            ? _('The user is restored and turned off, with no API token. Turn on Enabled on the General tab.')
            : _(
                'The user is restored and turned off, with no API token. '
                . 'They sign in through their OIDC provider or LDAP server, as before. '
                . 'Turn on Enabled on the General tab.'
            );
        $restoredAsText = [
            'user' => !empty($report['external'])
                ? $externalText
                : _(
                    'The user is restored and turned off, with no password and no API token. '
                    . 'Set a new password, then turn on Enabled on the General tab.'
                ),
            'image' => _('It is not shared with other FOG servers any more. Turn on "Allow remote pull" again if you want that.'),
            'snapin' => _('It is not shared with other FOG servers any more. Turn on "Allow remote snapin pull" again if you want that.')
        ];
        if (!empty($report['restoredAs']) && isset($restoredAsText[$report['type'] ?? ''])) {
            $skipped[] = $restoredAsText[$report['type']];
        }
        // A flag another row holds now stays with it (D6).
        $yieldedText = [
            'storagenode' => _('It is restored as a normal node, because its storage group has another master node now.'),
            'site' => _('It is restored without the catch-all flag, because another site is the catch-all now.')
        ];
        if (!empty($report['yielded']) && isset($yieldedText[$report['type'] ?? ''])) {
            $skipped[] = $yieldedText[$report['type']];
        }
        // The rows a snapshot never keeps: the sign-in credentials, the
        // webhook endpoints (D7), and the runtime rows.
        $omittedRows = (array)($report['omitted'] ?? []);
        $hooks = (int)($omittedRows['webhookEndpoints'] ?? 0);
        // A transfer grant is not a sign-in credential, and the other server
        // asks for a new one: there is nothing to tell (#3523).
        unset($omittedRows['webhookEndpoints'], $omittedRows['contentTransfers'], $omittedRows['snapinTransfers']);
        $credentials = array_sum(array_intersect_key($omittedRows, array_flip(RecyclePolicy::CREDENTIAL_TABLES)));
        if ($credentials) {
            $skipped[] = sprintf(
                ngettext(
                    '%d sign-in credential was not kept: API tokens, OAuth clients, remember-me logins and boot PINs are not restored.',
                    '%d sign-in credentials were not kept: API tokens, OAuth clients, remember-me logins and boot PINs are not restored.',
                    $credentials
                ),
                $credentials
            );
        }
        if ($hooks) {
            $skipped[] = sprintf(
                ngettext(
                    '%d webhook endpoint of the user was not kept. Create it again.',
                    '%d webhook endpoints of the user were not kept. Create them again.',
                    $hooks
                ),
                $hooks
            );
        }
        // The links in a copy from before FOG kept them, or of a provider
        // with more accounts than an entry can hold.
        $unkept = array_sum(array_intersect_key($omittedRows, RecyclePolicy::IDENTITY_LINKS))
            + (int)($report['links']['unkept'] ?? 0);
        if ($unkept) {
            $skipped[] = sprintf(
                ngettext(
                    '%d sign-in ID was not in the saved copy, so its account cannot sign in through that OIDC provider or LDAP server.',
                    '%d sign-in IDs were not in the saved copy, so their accounts cannot sign in through that OIDC provider or LDAP server.',
                    $unkept
                ),
                $unkept
            );
        }
        $noProvider = (int)($report['links']['provider'] ?? 0);
        if ($noProvider) {
            $skipped[] = sprintf(
                ngettext(
                    '%d sign-in ID was left out: its OIDC provider or LDAP server is gone, or is not the same one now.',
                    '%d sign-in IDs were left out: their OIDC provider or LDAP server is gone, or is not the same one now.',
                    $noProvider
                ),
                $noProvider
            );
        }
        $noAccount = (int)($report['links']['account'] ?? 0);
        if ($noAccount) {
            $skipped[] = sprintf(
                ngettext(
                    '%d sign-in ID was left out: its account is gone, or is not the same one now.',
                    '%d sign-in IDs were left out: their accounts are gone, or are not the same ones now.',
                    $noAccount
                ),
                $noAccount
            );
        }
        $linked = (int)($report['links']['linked'] ?? 0);
        if ($linked) {
            $skipped[] = sprintf(
                ngettext(
                    '%d sign-in ID was left out: its account already has one for that OIDC provider or LDAP server.',
                    '%d sign-in IDs were left out: their accounts already have one for that OIDC provider or LDAP server.',
                    $linked
                ),
                $linked
            );
        }
        $moved = (int)($report['links']['moved'] ?? 0);
        if ($moved) {
            $skipped[] = sprintf(
                ngettext(
                    '%d sign-in ID is not back yet: its account, or its OIDC provider or LDAP server, is still in Recently Deleted. It comes back when you restore that too.',
                    '%d sign-in IDs are not back yet: their accounts, or their OIDC provider or LDAP server, are still in Recently Deleted. They come back when you restore those too.',
                    $moved
                ),
                $moved
            );
        }
        $taken = (int)($report['links']['taken'] ?? 0);
        if ($taken) {
            $skipped[] = sprintf(
                ngettext(
                    '%d sign-in ID was left out: it belongs to another account now.',
                    '%d sign-in IDs were left out: they belong to other accounts now.',
                    $taken
                ),
                $taken
            );
        }
        $omitted = array_sum(
            array_diff_key($omittedRows, array_flip(RecyclePolicy::CREDENTIAL_TABLES), RecyclePolicy::IDENTITY_LINKS)
        );
        if ($omitted) {
            $skipped[] = sprintf(
                ngettext('%d runtime row was left out.', '%d runtime rows were left out.', $omitted),
                $omitted
            );
        }
        $state = array_sum((array)($report['omittedState'] ?? []));
        if ($state) {
            $skipped[] = sprintf(
                ngettext(
                    '%d row of agent-reported data was left out. The agent sends it again.',
                    '%d rows of agent-reported data were left out. The agent sends them again.',
                    $state
                ),
                $state
            );
        }
        $defaultOff = [];
        foreach ($report['defaultOff'] as $item) {
            $format = $defaultOffText[$item['type']]
                ?? _('Assignment #%d (%s) was restored without the default printer flag.');
            $defaultOff[] = sprintf($format, $item['id'], $item['name']);
        }
        $this->_jsonExit(
            200,
            [
                'msg' => $restore ? _('Item restored.') : _('Item permanently deleted.'),
                // For an API client. The page shows its own title, and does
                // not read notesTitle.
                'title' => $restore ? _('Restore Success') : _('Delete Success'),
                'notesTitle' => _('Restore notes'),
                'skipped' => $skipped,
                'defaultOff' => $defaultOff
            ]
        );
    }
}
