<?php
/**
 * Shared FOGPageRender helpers for FOGPage subclasses.
 *
 * Holds the GET/read surface every *Management page renders: create/edit form builders, association/history/edit tab renderers, and the AJAX read endpoints that feed their tables.
 *
 * Extracted verbatim from FOGPage so the controller base stops growing
 * without bound. A trait's methods compile into the using class exactly as
 * if declared there (same $this, same access to inherited statics like
 * self::$HookManager), so behavior is identical and every existing call
 * site keeps resolving unchanged. The file carries the `.class.php` suffix
 * so the existing filename-keyed autoloader resolves `use FOGPageRender;`
 * with no autoloader change. Its basename is lowercase like every other
 * class file (GH-1136): the autoloader lowercases both the map key and the
 * lookup, so case buys nothing here and a CamelCase name collides with its
 * own lowercased copy after an --oldcopy upgrade.
 *
 * @category Page
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Base;

use FOG\Agent\SoftwareSet;
use FOG\Audit\ImagingStats;
use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Exception\MulticastSpeedSplitSuggested;
use FOG\Exception\MulticastSplitRequired;
use FOG\Items\BundleItem;
use FOG\Items\Certificate;
use FOG\Items\Host;
use FOG\Items\HostNetworkNeighbor;
use FOG\Items\Image;
use FOG\Items\MulticastSession;
use FOG\Items\NodeAddress;
use FOG\Items\Site;
use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\Managers\HostNetworkNeighborManager;
use FOG\Managers\SiteManager;
use FOG\Managers\SnapinManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Util\FirmwareApproval;
use FOG\Util\HardwareCatalogJson;
use FOG\Util\ImagingEngine;
use FOG\Util\StoragePools;

trait FOGPageRender
{
    /**
     * Renders a standard association tab: a primary box containing the
     * add/remove buttons, the server-side list table, and the dissociate
     * confirmation modal.
     *
     * @param string $tabSlug   node-sub slug (e.g. 'host-group') driving the
     *                          button ids, table id, and tab update URL
     * @param string $boxTitle  translated card title (e.g. _('Host Group Associations'))
     * @param string $colHeader translated first-column header (e.g. _('Group Name'))
     * @param string $delItem   singular item name passed to assocDelModal (e.g. 'group')
     * @param string $sendClass css class for the "Add selected" button. Kept as
     *                          an escape hatch, but every association tab now
     *                          takes the primary default: green read as a
     *                          different KIND of action on tabs that are doing
     *                          the same thing as their blue neighbors, and the
     *                          two were mixed even within one page (host printer
     *                          vs host group). Green stays for genuinely
     *                          different actions like Resume.
     * @param string $helpBlock optional translated help text rendered as
     *                          form-text in the card header (already escaped/safe)
     * @param string $createNode optional node owning a create form (e.g. 'group').
     *                          When given, the tab grows a "Create New X" button
     *                          and the modal it opens. See renderAssocCreate().
     * @param string $noun     optional display noun for that button, for the
     *                          nodes where ucfirst() reads badly -- 'usergroup'
     *                          becomes "Usergroup", 'ou' becomes "Ou". Forwarded
     *                          to renderAssocCreate(), which has always taken
     *                          one; without this pass-through a tab could only
     *                          reach it by calling that helper itself.
     * @param bool   $allowRemove whether the association can be broken at all.
     *                          Defaults true, which is every many-to-many tab:
     *                          a link row exists or it does not, and removing
     *                          it is meaningful. Pass false where membership is
     *                          a single-valued property of the row rather than
     *                          a link -- a storage node's group is a column on
     *                          the node, so there is no association to delete,
     *                          only one to repoint, and "remove" would have to
     *                          invent a group-less state that cannot be stored.
     *                          Suppresses the Remove button and the confirm
     *                          modal it opens, so the tab stops offering an
     *                          operation the model has no way to perform.
     * @param string $assocHeader optional header for the association column.
     *                          Defaults to "Associated", which is right for
     *                          a link row that either exists or does not.
     *                          The host Modules tab passes "State": a module
     *                          has three (on, off, unstated -- ADR 0038), and
     *                          a column headed "Associated" over a control
     *                          offering three answers describes something
     *                          else.
     * @param bool   $locked    whether the tab is locked: "Add selected" and
     *                          "Remove selected" are shown disabled, a ticked
     *                          box is rendered disabled, and the Create New
     *                          button is left out (#2707). The
     *                          bundle page passes true when a grantor of the
     *                          bundle is outside the user's sites.
     *                          Presentation only: the server refuses the
     *                          add, remove and edit either way.
     * @param bool   $allowAdd  whether the tab has "Add selected". False for a
     *                          user who may see the rows and not change them,
     *                          together with $allowRemove (#4043).
     * @param string $action    the address the buttons post to; '' for the
     *                          tab's own address on this node.
     * @param array  $single    a column that marks one row, and the button that
     *                          moves the mark to the ticked row: 'header' is
     *                          the heading of the column, 'id' and 'text' are
     *                          the ID and the text of the button, 'props' more
     *                          attributes of the button. The script is the
     *                          `single` option of $.registerAssociationTab().
     *
     * @return void
     */
    protected function renderAssocTab(
        $tabSlug,
        $boxTitle,
        $colHeader,
        $delItem,
        $sendClass = 'btn btn-primary float-end',
        $helpBlock = '',
        $createNode = '',
        $noun = '',
        $allowRemove = true,
        $assocHeader = '',
        $locked = false,
        $allowAdd = true,
        $action = '',
        array $single = []
    ) {
        $this->headerData = [
            $colHeader,
            '' !== $assocHeader ? $assocHeader : _('Associated')
        ];
        $this->attributes = [
            [],
            []
        ];
        if ($single) {
            array_splice($this->headerData, 1, 0, [$single['header']]);
            array_splice($this->attributes, 1, 0, [[]]);
        }
        $props = ' method="post" action="'
            . (
                '' !== $action
                ? $action
                : self::makeTabUpdateURL($tabSlug, $this->obj->get('id'))
            )
            . '" ';

        // A locked add carries data-add-locked, which only the assoc tab's
        // script reads, so a row selection does not enable the button again.
        $buttons = !$allowAdd ? '' : self::makeButton(
            "$tabSlug-send",
            _('Add selected'),
            $sendClass,
            $locked
                ? $props . ' disabled="disabled" data-add-locked="1" '
                : $props
        );
        if ($allowRemove) {
            $buttons .= self::makeButton(
                "$tabSlug-remove",
                _('Remove selected'),
                'btn btn-danger float-start',
                $locked
                    ? $props . ' disabled="disabled" data-remove-locked="1" '
                    : $props
            );
        }
        if ($single) {
            $buttons .= self::makeButton(
                $single['id'],
                $single['text'],
                'btn btn-secondary float-start',
                'type="button" disabled="disabled"' . $props . ($single['props'] ?? '')
            );
        }

        $createModal = '';
        if ($createNode !== '' && !$locked) {
            $createModal = self::renderAssocCreate(
                $tabSlug,
                $createNode,
                $buttons,
                $this->obj->get('id'),
                $noun
            );
        }

        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo $boxTitle;
        echo '</h4>';
        if ($helpBlock !== '') {
            echo '<p class="form-text">';
            echo $helpBlock;
            echo '</p>';
        }
        echo '</div>';
        echo '<div class="card-body">';
        $baseHeaderCount = count($this->headerData);
        if ('host' === $delItem && Authorization::can('host.view')) {
            $this->appendHostAssetHeaders();
        }
        $this->render(12, "$tabSlug-table", $buttons);
        $this->headerData = array_slice($this->headerData, 0, $baseHeaderCount);
        $this->attributes = array_slice($this->attributes, 0, $baseHeaderCount);
        echo '</div>';
        echo '<div class="card-footer">';
        // Without the button there is nothing to open this, and the confirm
        // modal's own Remove would post the same confirmdel if it were reached.
        echo $allowRemove ? $this->assocDelModal($delItem, $noun) : '';
        echo $createModal;
        echo '</div>';
        echo '</div>';
    }

    /**
     * The Client Certificates tab of a host, a group or a bundle (#4440).
     *
     * Without certificate.edit the tab is locked and says why. The server
     * refuses the change either way (Certificate::assertGrantable()).
     *
     * @param string $tabSlug the tab
     * @param string $title   the title of the card, translated
     * @param string $help    the translated help text, as plain text
     * @param bool   $locked  another reason to lock the tab
     *
     * @return void
     */
    protected function renderCertificateTab($tabSlug, $title, $help, $locked = false)
    {
        $may = Authorization::can('certificate.edit');
        if (!$may) {
            $help .= ' ' . Certificate::grantRefusal();
        }
        $this->renderAssocTab(
            $tabSlug,
            $title,
            _('Certificate Name'),
            'certificate',
            'btn btn-primary float-end',
            \Initiator::e($help),
            $may ? 'certificate' : '',
            _('Certificate'),
            true,
            '',
            $locked || !$may
        );
    }

    /**
     * The certificates list of such a tab. The names of certificates need
     * certificate.view, as on their own page.
     *
     * @param string $listType    the association class
     * @param string $assocTable  its table
     * @param string $itemColumn  its certificate column
     * @param string $ownerColumn its owner column
     * @param string $flag        the name of the association column
     * @param string $joinExtra   as for assocItemsList()
     *
     * @return void
     */
    protected function certificateItemsList(
        $listType,
        $assocTable,
        $itemColumn,
        $ownerColumn,
        $flag,
        $joinExtra = ''
    ) {
        Authorization::assertActorPermission(
            'certificate.view',
            _('You do not have permission to see client certificates.')
        );
        $this->assocItemsList(
            'certificate',
            $listType,
            $assocTable,
            '`certificates`.`certID`',
            "`$assocTable`.`$itemColumn`",
            "`$assocTable`.`$ownerColumn`",
            [
                [
                    'db' => $flag,
                    'dt' => 'association',
                    'removeFromQuery' => true
                ]
            ],
            null,
            $joinExtra
        );
    }

    /**
     * Names the bundles that the user cannot grant, because they hold a
     * certificate (#4440), for the help text of a bundle tab. '' when there
     * are none.
     *
     * @return string plain text
     */
    protected static function certificateBundleNote()
    {
        if (Authorization::can('certificate.edit')) {
            return '';
        }
        $names = array_column(
            HardwareCatalogJson::rows(
                'SELECT `bName` FROM `bundles` WHERE `bID` IN '
                . '(SELECT `biBundleID` FROM `bundleItems` WHERE `biType` = ?) '
                . 'ORDER BY `bName`',
                [BundleItem::TYPE_CERTIFICATE]
            ),
            'bName'
        );
        if (!$names) {
            return '';
        }
        return sprintf(
            _('You cannot add or remove these bundles, because they hold a client certificate and you do not have the permission certificate.edit: %s.'),
            implode(', ', $names)
        );
    }

    /**
     * The name of a system that reported a certificate result (#4440).
     *
     * @param string $os the stored value
     *
     * @return string
     */
    protected static function certificateSystemLabel(string $os): string
    {
        $systems = ['windows' => 'Windows', 'linux' => 'Linux', 'darwin' => 'macOS'];

        return $systems[$os] ?? _('Unknown');
    }

    /**
     * The words for a certificate result (#4440).
     *
     * @param string $status the stored value
     *
     * @return string
     */
    protected static function certificateStatusLabel(string $status): string
    {
        $statuses = [
            'converged' => _('Present'),
            'installed' => _('Installed'),
            'held' => _('Removal held'),
            'unsupported' => _('Unsupported'),
            'failed' => _('Failed')
        ];

        return $statuses[$status] ?? $status;
    }

    /**
     * The cells of one certificate result of a host (#4440): the system, the
     * result, the reason and the time. A row with no result gets empty cells.
     * The reason is the text of the computer, so it is escaped like the rest.
     *
     * @param array|null $result a certificateStatus row, or null
     *
     * @return string the four <td> cells
     */
    protected static function certificateResultCells(?array $result): string
    {
        if (null === $result) {
            return '<td></td><td>' . \Initiator::e(_('No report'))
                . '</td><td></td><td data-order=""></td>';
        }
        $checked = (string)$result['cstChecked'];
        return '<td>' . \Initiator::e(self::certificateSystemLabel((string)$result['cstOS']))
            . '</td><td>' . \Initiator::e(self::certificateStatusLabel((string)$result['cstStatus']))
            . '</td><td>' . \Initiator::e((string)$result['cstReason'])
            . '</td><td data-order="' . \Initiator::e($checked) . '">'
            . \Initiator::e(self::dateOrNever($checked, 'certificateStatus', 'cstChecked'))
            . '</td>';
    }

    /**
     * The dialog that asks before an association tab adds: the confirmAdd
     * option of $.registerAssociationTab().
     *
     * @param string $id    the ID of the dialog
     * @param string $title the title, translated
     * @param string $text  the question, translated
     *
     * @return string
     */
    protected static function addDialog($id, $title, $text)
    {
        return self::makeModal(
            $id,
            '<h4 class="card-title">' . \Initiator::e($title) . '</h4>',
            \Initiator::e($text),
            self::makeButton(
                "$id-cancel",
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                ' type="button" data-bs-dismiss="modal" '
            )
            . self::makeButton(
                "$id-confirm",
                _('Add'),
                'btn btn-primary float-end',
                ' type="button" '
            ),
            '',
            'warning'
        );
    }

    /**
     * The $single argument of renderAssocTab() for the storage groups of an
     * image or a snapin.
     *
     * @param string $tabSlug the tab
     *
     * @return array
     */
    protected static function primaryGroupColumn($tabSlug)
    {
        return [
            'header' => _('Primary'),
            'id' => "$tabSlug-primary-send",
            'text' => _('Make primary'),
            'props' => self::dataAttributes([
                'hint' => _('Select one associated group that is not the primary group.'),
                'locked-title' => _('Make another group primary first, or use Remove selected.')
            ])
        ];
    }

    /**
     * The dialog that asks before the `single` button of renderAssocTab()
     * posts. $.singleDialog() shows it and writes the name of the row.
     *
     * @param string $id     The ID of the dialog.
     * @param string $commit The title, and the text of the commit button.
     * @param string $text   The question, with %1$s for the name of the row.
     *
     * @return string
     */
    protected static function singleDialog($id, $commit, $text)
    {
        return self::makeModal(
            $id,
            '<h4 class="card-title">' . $commit . '</h4>',
            '<p' . self::dataAttributes(['text' => $text]) . '></p>',
            self::makeButton(
                $id . '-cancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            )
            . self::makeButton(
                $id . '-confirm',
                $commit,
                'btn btn-danger float-end',
                'type="button"'
            )
        );
    }

    /**
     * Raw attribute text that says when a form field applies (#3385).
     *
     * js/fog/fog.conditional.fields.js reads it: it hides the field's row
     * while $showWhen does not hold, and makes the field required while
     * $requireWhen holds. A hidden field keeps its value and still posts it.
     * Pass the text in a helper's raw attribute argument, as fogField().
     *
     *     self::fieldWhen(['engine' => ['wim']])
     *
     * Each key is the id of a controller, each value the list of the values
     * that match, ['not' => values] or ['min' => number]. All the keys must
     * match. A list of such rule sets means that any one may match. A
     * checkbox is 'checked' or 'unchecked'. A controller that is not a form
     * control states its value in data-value.
     *
     * While $enableWhen does not hold, the field is disabled and does not
     * post. On an element that is not a form control, a show rule toggles
     * that element and an enable rule disables the controls inside it.
     *
     * The browser rule is a convenience: a direct POST and the API skip it.
     * The model enforces its own with $databaseFieldsRequiredWhen.
     *
     * Public and static so a plugin hook, which is not a FOGPage, uses the
     * same helper, as with renderAssocCreate().
     *
     * @param array $showWhen    controller id => values that show the field;
     *                           [] always shows it
     * @param array $requireWhen controller id => values that require it
     * @param array $enableWhen  controller id => values that enable it
     *
     * @return string
     */
    public static function fieldWhen(
        array $showWhen,
        array $requireWhen = [],
        array $enableWhen = []
    ) {
        $text = static function ($values) {
            return array_map('strval', array_values((array)$values));
        };
        $ruleSet = static function (array $set) use ($text) {
            foreach ($set as $controller => $values) {
                if (is_array($values) && isset($values['not'])) {
                    $set[$controller] = ['not' => $text($values['not'])];
                } elseif (is_array($values) && isset($values['min'])) {
                    $set[$controller] = ['min' => $values['min']];
                } else {
                    $set[$controller] = $text($values);
                }
            }
            return $set;
        };
        $extra = '';
        $kinds = [
            'show' => $showWhen,
            'require' => $requireWhen,
            'enable' => $enableWhen
        ];
        foreach ($kinds as $kind => $rules) {
            if (count($rules) < 1) {
                continue;
            }
            // A list of rule sets means OR.
            $rules = array_keys($rules) === range(0, count($rules) - 1)
                ? array_map($ruleSet, $rules)
                : $ruleSet($rules);
            // The JSON_HEX flags leave no quote, & or < in a value, so the
            // single-quoted attribute needs no other escaping.
            $extra .= ' data-' . $kind . "-when='"
                . json_encode(
                    $rules,
                    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                )
                . "'";
        }
        return $extra;
    }

    /**
     * Gives an association tab a "Create New X" button plus the modal it opens,
     * so the thing being associated can be made without leaving the page.
     *
     * Why this exists: admins work out of the host page as their central point,
     * and hitting a tab whose grid does not yet contain the thing they need
     * meant navigating away, creating it, and navigating back. This closes that
     * loop in place -- create, then associate to the entity being edited.
     *
     * The button joins the grid's own action row rather than opening a second
     * card below it: it is one more thing you can do to this list, so it belongs
     * with "Add selected"/"Remove selected". It is deliberately the SAME modal
     * the node's list page shows for its own create -- same header wording, same
     * Cancel/Create footer, same modal-lg -- so the form an admin already knows
     * does not look different depending on where it was opened from.
     *
     * The modal ships EMPTY and the browser pulls the real create form from the
     * target node's addModal endpoint (an AJAX request renders page-manager
     * output only, so that endpoint already answers chrome-free). The list page
     * can build its form inline because it IS that node's page; an edit page on
     * another node cannot -- FOGPage::__construct() redirects when the id does
     * not resolve, so instantiating GroupManagement from HostManagement is not
     * an option. Fetching also means the field list cannot drift from the create
     * page's own, and anything a plugin injects via {NODE}_ADD_FIELDS still
     * appears.
     *
     * ACCESS CONTROL: the button and modal are suppressed unless the acting user
     * holds the target node's create permission, and may edit the page that
     * holds the tab. This is presentation only and
     * grants nothing -- the create still POSTs to the real endpoint, which is
     * gated by Authorization::requirePagePermission() exactly as before. It is
     * here so a user who cannot create groups is not shown a form that would
     * only fail.
     *
     * PUBLIC STATIC, and the owner id is a parameter rather than being read from
     * $this->obj, so a PLUGIN can use it too. Plugins inject their tabs through
     * PLUGINS_INJECT_TABDATA from a Hook, which is not a FOGPage and has no
     * $this->obj -- it is handed the object being edited. Every plugin tab wants
     * exactly this button and this modal, so they call in here rather than each
     * hand-rolling markup the shared JS then has to keep guessing at.
     *
     * @param string $tabSlug    The association tab slug (e.g. 'host-group').
     * @param string $createNode The node owning the create form (e.g. 'group').
     * @param string $buttons    Action-row buttons, appended to by reference.
     * @param mixed  $ownerId    Id of the entity being edited (the association
     *                           target), used to build the tab update URL.
     * @param string $noun       Optional display name for the thing being
     *                           created. Defaults to the node capitalised,
     *                           which reads fine for group/printer/snapin but
     *                           not for every node -- 'ou' and 'windowskey'
     *                           would come out as "Ou" and "Windowskey".
     *
     * @return string The modal markup, for the caller to place in the footer.
     */
    public static function renderAssocCreate(
        $tabSlug,
        $createNode,
        &$buttons,
        $ownerId,
        $noun = ''
    ) {
        list($action, $modal) = self::_assocCreate($tabSlug, $createNode, $ownerId, $noun);
        if (null === $action) {
            return '';
        }
        // float-end so it sits on the right with "Add selected": creating is
        // non-destructive, and destructive actions stay left (the "Remove
        // selected" side) so destroying something takes deliberate travel.
        // Secondary rather than primary keeps "Add selected" the row's primary.
        $buttons .= self::makeButton(
            $action['id'],
            $action['text'],
            'btn btn-secondary float-end',
            ' type="button" ' . $action['props'] . ' '
        );
        return $modal;
    }

    /**
     * The "Create New X" action of an association tab and the dialog it opens,
     * for renderAssocCreate() and renderSoftwareGrid(). The parameters and the
     * access control are those of renderAssocCreate().
     *
     * @param string $tabSlug    The association tab slug.
     * @param string $createNode The node owning the create form.
     * @param mixed  $ownerId    Id of the entity being edited.
     * @param string $noun       Optional display name.
     *
     * @return array [the action for makeActionGroup(), the dialog markup], or
     *               [null, ''] for a user who may not create and associate
     */
    private static function _assocCreate($tabSlug, $createNode, $ownerId, $noun = '')
    {
        // Associating the new item posts to the edit of the page that holds
        // the tab, so that post must be accepted too.
        global $node;
        if (self::$_editLocked
            || !Authorization::can($createNode . '.create')
            || !Authorization::can(
                Authorization::resolvePagePermission($node, 'edit', true)
            )
        ) {
            return [null, ''];
        }
        $label = _('Create New') . ' '
            . ('' !== $noun ? $noun : ucfirst(_($createNode)));
        // The node and the association endpoint ride on the button as data
        // attributes -- that is what the JS reads, so no URL is rebuilt there.
        $action = [
            'id' => "$tabSlug-create",
            'text' => $label,
            'props' => sprintf(
                'data-create-node="%s" data-assoc-action="%s"',
                \Initiator::e($createNode),
                \Initiator::e(
                    self::makeTabUpdateURL($tabSlug, $ownerId)
                )
            )
        ];
        $modal = self::makeModal(
            "$tabSlug-createModal",
            $label,
            sprintf(
                '<div id="%s-create-form"></div>',
                \Initiator::e($tabSlug)
            ),
            self::makeButton(
                "$tabSlug-create-cancel",
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                ' type="button" data-bs-dismiss="modal" '
            )
            . self::makeButton(
                "$tabSlug-create-send",
                _('Create'),
                'btn btn-primary float-end',
                ' type="button" '
            ),
            '',
            'primary',
            'modal-lg'
        );
        return [$action, $modal];
    }

    /**
     * Renders the Software tab: ONE card with ONE grid, plus the modals.
     *
     * The host and the group page differ in a few words and in the host's
     * extra columns, so they share this card and the JS that drives it
     * ($.registerSoftwareGrid). The grid is filled from getSoftwareGrid().
     * Every string the script shows rides on a data attribute of the hidden
     * #{slug}-i18n element, because the script cannot call _().
     *
     * Write controls (Save, Link, Create, Remove, the Action select, the
     * drag handle) exist only for a user who holds {node}.edit. This is
     * presentation only: the POST is gated on the server as before. Create
     * also needs software.create, which _assocCreate() checks.
     *
     * Every button sits below the rows, in the card footer (rule R3 of the
     * grid consistency plan), and no row carries a button (R2). The footer is
     * a block container, so float-end siblings land first-emitted rightmost:
     * Save (primary) is emitted first, then one secondary button: Link, with
     * Create in its menu. Without Create, Link is a plain button with no arrow.
     * Remove selected is the destructive action, so it floats left.
     *
     * @param string $tabSlug   the tab slug: 'host-software' or 'group-software'
     * @param string $node      the node being edited: 'host' or 'group'
     * @param string $helpBlock the help line, translated, NOT escaped: it is
     *                          escaped here
     * @param bool   $locked    whether the grid is locked: Link is shown
     *                          disabled and Create is left out, and the grid
     *                          is read-only (no Action select, remove, drag
     *                          or selection; Save and Remove selected
     *                          disabled). #2707, a bundle with a grantor
     *                          outside the user's sites. Presentation only.
     *
     * @return void
     */
    protected function renderSoftwareGrid(
        $tabSlug,
        $node,
        $helpBlock,
        $locked = false
    ) {
        // 'bundle' (#2707) is a group-shaped owner: it has no parent to
        // inherit from, so it takes the group's columns and wording.
        $canEdit = Authorization::can($node . '.edit');
        $isHost = 'host' === $node;
        $isBundle = 'bundle' === $node;
        $level = $isHost ? SoftwareSet::levelOf($this->obj) : '';
        $e = function ($text) {
            return \Initiator::e($text);
        };
        $props = ' method="post" action="'
            . $e(
                self::makeTabUpdateURL(
                    $tabSlug,
                    $this->obj->get('id')
                )
            )
            . '" type="button" ';
        $buttons = '';
        $modals = '';
        if ($canEdit) {
            $actions = [[
                'id' => "$tabSlug-link",
                'text' => _('Link software'),
                'props' => $locked ? 'disabled="disabled"' : ''
            ]];
            if (!$locked) {
                list($create, $modals) = self::_assocCreate(
                    $tabSlug,
                    'software',
                    $this->obj->get('id')
                );
                if (null !== $create) {
                    $actions[] = $create;
                }
            }
            // Secondary: Save is the one primary of the footer's right cluster.
            $buttons = self::makeActionGroup($actions, 'right');
            $modals .= self::makeModal(
                "$tabSlug-linkModal",
                _('Link software'),
                '<select id="' . $tabSlug . '-link-select" multiple="multiple" '
                . 'class="form-select" style="width: 100%" '
                . 'aria-label="' . $e(_('Software to link')) . '"></select>',
                self::makeButton(
                    "$tabSlug-link-cancel",
                    _('Cancel'),
                    'btn btn-outline-secondary float-start',
                    ' type="button" data-bs-dismiss="modal" '
                )
                . self::makeButton(
                    "$tabSlug-link-send",
                    _('Link'),
                    'btn btn-primary float-end',
                    ' type="button" '
                ),
                '',
                'primary'
            );
            // The forced choice for Remove, for every row selected. Cancel is dismiss (left); the two answers follow in
            // emission order, the destructive one rightmost.
            $modals .= self::makeModal(
                "$tabSlug-removeModal",
                _('Remove software'),
                '<p id="' . $tabSlug . '-remove-text"></p>',
                self::makeButton(
                    "$tabSlug-remove-cancel",
                    _('Cancel'),
                    'btn btn-outline-secondary float-start',
                    ' type="button" data-bs-dismiss="modal" '
                )
                . self::makeButton(
                    "$tabSlug-remove-stop",
                    _('Stop managing (leave installed)'),
                    'btn btn-secondary',
                    ' type="button" '
                )
                . self::makeButton(
                    "$tabSlug-remove-uninstall",
                    $isHost
                        ? _('Uninstall from this host')
                        : (
                            $isBundle
                                ? _('Uninstall from the hosts this bundle reaches')
                                : _('Uninstall from this group\'s hosts')
                        ),
                    'btn btn-danger',
                    ' type="button" '
                ),
                '',
                'primary'
            );
        }
        $labels = [
            'inherit' => _('Inherit'),
            'install' => _('Install'),
            'uninstall' => _('Uninstall'),
            // A group has no parent, so its Inherit says what an unset
            // action falls back to; a host's Inherit is explained by the
            // resolved text next to it.
            'inheritGroup' => $isBundle
                ? _('Not set (a later link, else package default)')
                : _('Not set (other groups, else package default)'),
            'tplPackage' => _('{action} (package default)'),
            'tplPackageVia' => _('{action} (package default, via group {group})'),
            'tplGroup' => _('{action} (group {group})'),
            'tplBundle' => _('{action} (bundle {bundle})'),
            'tplHost' => _('{action} (this host)'),
            'statusConverged' => _('Converged'),
            'statusInstalled' => _('Installed'),
            'statusUpgraded' => _('Upgraded'),
            'statusRemoved' => _('Removed'),
            // Not agent statuses: SoftwareSet::report() stores the
            // outcome (Snapins::OUTCOME_*) when an action exits non-zero.
            'statusFailed' => _('Failed'),
            'statusRetry' => _('Retry'),
            'statusReboot' => _('Reboot'),
            'statusTimeout' => _('Timeout'),
            'statusCannotRun' => _('Cannot Run'),
            'moveUp' => _('Move up'),
            'moveDown' => _('Move down'),
            'loadFailed' => _('The effective software could not be loaded.'),
            'disabled' => _('disabled'),
            'superseded' => _('superseded'),
            'undo' => _('Undo'),
            'willUnlink' => _('Will stop managing'),
            'willLink' => _('Will link on save'),
            'empty' => _('No software is linked.'),
            'dragTitle' => _('Drag to reorder'),
            'removeText' => _('What should happen to {name}?'),
            'removeExclusive' => _(
                'This host is Exclusive, so a package it no longer gets is '
                . 'uninstalled.'
            ),
            'nothing' => _('Nothing to save.')
        ];
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Software');
        echo '</h4>';
        if ('' !== $helpBlock) {
            echo '<p class="form-text">';
            echo $e($helpBlock);
            echo '</p>';
        }
        echo '</div>';
        echo '<div class="card-body">';
        echo '<div id="' . $tabSlug . '-i18n" class="d-none"';
        foreach ($labels as $key => $text) {
            echo ' data-'
                . strtolower(preg_replace('/([A-Z])/', '-$1', $key))
                . '="' . $e($text) . '"';
        }
        echo '></div>';
        echo '<table id="' . $tabSlug . '-grid" class="table table-sm w-100"'
            . ' data-can-edit="'
            . ($canEdit && !$locked ? '1' : '0') . '"'
            // The host's software level, so the Remove modal can drop
            // "Stop managing" for an Exclusive host. A group has none.
            . ($isHost
                ? ' data-software-level="' . $e($level) . '"'
                : '')
            . '>';
        echo '<thead><tr>';
        // The first column holds the drag handle, the position and the
        // up/down buttons.
        $heads = [
            '#', _('Software'), _('Package'), _('Backend'), _('Action')
        ];
        if ($isHost) {
            $heads[] = _('Last result');
        }
        foreach ($heads as $head) {
            echo '<th>' . $e($head) . '</th>';
        }
        echo '</tr></thead><tbody></tbody></table>';
        echo '</div>';
        if ($canEdit) {
            echo '<div class="card-footer">';
            echo self::makeButton(
                "$tabSlug-save",
                _('Save changes'),
                'btn btn-primary float-end',
                $locked ? $props . ' disabled="disabled" ' : $props
            );
            // Link, with Create in its menu, to the left of Save.
            echo $buttons;
            // Destructive, so left. Opens the forced choice (uninstall or
            // stop managing) for every selected row.
            echo self::makeButton(
                "$tabSlug-remove-selected",
                _('Remove selected'),
                'btn btn-danger float-start',
                ' type="button" disabled="disabled" '
            );
            echo '<span id="' . $tabSlug . '-dirty" '
                . 'class="badge text-bg-warning float-end me-2 mt-2 d-none">'
                . $e(_('Unsaved changes'))
                . '</span>';
            echo $modals;
            echo '</div>';
        }
        echo '</div>';
    }
    /**
     * Renders a simple display tab: a box-primary panel with a title and a
     * single DataTable. Shared by the group/host history tabs whose only
     * differences are the column set, the title text and the table id.
     *
     * @param array  $headerData The column headers (already translated).
     * @param array  $attributes The per-column attribute arrays.
     * @param string $title      The box title (already translated).
     * @param string $tableId    The DataTable element id.
     * @param bool   $assets     True for the grid that also shows asset columns.
     * @param string $buttons    The buttons below the table, as HTML.
     *
     * @return void
     */
    protected function renderHistoryTab(
        array $headerData,
        array $attributes,
        $title,
        $tableId,
        bool $assets = false,
        string $buttons = ''
    ) {
        $this->headerData = $headerData;
        $this->attributes = $attributes;
        if ($assets && Authorization::can('host.view')) {
            // The description header of some history grids has no attributes.
            $this->attributes = array_pad($attributes, count($headerData), []);
            $this->appendHostAssetHeaders();
        }
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo $title;
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        $this->render(12, $tableId, $buttons);
        echo '</div>';
        echo '</div>';
    }

    /**
     * Lists one history tab's rows into Route's data, with the tab's own total.
     *
     * Route::listem() sets recordsTotal to every row the user can see, so a
     * new host's tab said "filtered from 465 total entries" (#4078). The cap
     * is the count for the same filter without the search. It can only lower
     * the total.
     *
     * @param string $route  the Route resource to list (e.g. 'tasklog')
     * @param array  $filter the tab's own filter, with no search in it
     * @param bool   $assets true for the grid that also shows asset columns
     *
     * @return void
     */
    private function _listHistory($route, array $filter, bool $assets = false)
    {
        // true: the count ignores the request, so it has no search.
        Route::count($route, $filter, true);
        $total = (int)Route::$data['total'];
        if ($assets) {
            Route::listemGrid($route, $filter);
        } else {
            Route::listem($route, $filter);
        }
        Route::$data['recordsTotal'] = min(
            (int)Route::$data['recordsTotal'],
            $total
        );
    }

    /**
     * Streams a Login/Image history datatable payload as JSON.
     *
     * Shared by the host and group Login/Image history AJAX endpoints, which
     * differ only in the host scope (a single host id for a host, the member
     * host ids for a group) and the route resource to list.
     *
     * @param mixed  $scope the hostID scope (int for a host, array for a group)
     * @param string $route the Route resource to list (e.g. 'usertracking')
     *
     * @return void
     */
    protected function renderHistoryData($scope, $route, bool $assets = false)
    {
        header('Content-type: application/json');
        $this->_listHistory(
            $route,
            ['hostID' => $assets ? ($scope ?: [-1]) : $scope],
            $assets
        );
        echo Route::getData();
        exit;
    }

    /**
     * Streams the snapin-task history datatable payload as JSON.
     *
     * Shared by the host and group Snapin history AJAX endpoints; differs only
     * in the host scope. Returns an empty datatable payload (rather than an
     * unscoped lookup) when the scope has no snapin jobs.
     *
     * @param mixed $scope the hostID scope (int for a host, array for a group)
     *
     * @return void
     */
    protected function renderSnapinHistoryData($scope, bool $assets = false)
    {
        header('Content-type: application/json');
        $checkStates = [
            self::getCancelledState(),
            self::getCompleteState()
        ];

        $snapinJobs = self::positiveIntIds(
            Route::getIds('snapinjob', ['hostID' => $assets && !$scope ? [-1] : $scope])
        );

        // If there are no jobs in scope, return an empty datatable payload and
        // avoid an unscoped snapintask lookup.
        if (count($snapinJobs) < 1) {
            $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(
                [
                    'draw' => (int)filter_input(INPUT_POST, 'draw') ?: 0,
                    'recordsTotal' => 0,
                    'recordsFiltered' => 0,
                    'data' => [],
                    '_lang' => 'snapintask'
                ]
            ));
        }

        $this->_listHistory(
            'snapintask',
            ['jobID' => $snapinJobs, 'stateID' => $checkStates],
            $assets
        );

        echo Route::getData();
        exit;
    }

    /**
     * Builds a standard association list table via getItemsList using a LEFT
     * OUTER JOIN that flags which rows are already associated with the current
     * object.
     *
     * @param string $itemType     item class to list (e.g. 'group')
     * @param string $listType     list/association type key (e.g. 'groupassociation')
     * @param string $assocTable   join table (e.g. 'groupMembers')
     * @param string $itemKey      listed item's key column (e.g. '`groups`.`groupID`')
     * @param string $assocItemKey join table's item column (e.g. '`groupMembers`.`gmGroupID`')
     * @param string $ownerKey     join table's owner column (e.g. '`groupMembers`.`gmHostID`')
     * @param array  $columns      extra association column definition(s)
     * @param mixed  $assocCount   the number of items now associated, or
     *                             null. Sent as recordsAssociated so the tab
     *                             can repaint the info card's count after an
     *                             add or remove. Pass the same expression the
     *                             page's info-card note uses (assocCount()),
     *                             so the two never disagree.
     * @param string $joinExtra    an extra, trusted ON condition for a join
     *                             table that holds several kinds of row (a
     *                             bundle's items: the type column). Built by
     *                             the caller from constants, never request
     *                             input.
     *
     * @return void
     */
    protected function assocItemsList(
        $itemType,
        $listType,
        $assocTable,
        $itemKey,
        $assocItemKey,
        $ownerKey,
        array $columns,
        $assocCount = null,
        $joinExtra = ''
    ) {
        $join = [
            "LEFT OUTER JOIN `$assocTable` ON "
            . "$itemKey = $assocItemKey "
            . "AND $ownerKey = '" . $this->obj->get('id') . "'"
            . ('' !== $joinExtra ? " AND $joinExtra" : '')
        ];
        $extra = [];
        if (null !== $assocCount) {
            $extra['recordsAssociated'] = (int)$assocCount;
        }
        return $this->obj->getItemsList(
            $itemType,
            $listType,
            $join,
            '',
            $columns,
            '',
            '',
            '',
            '',
            $extra,
            'host' === $itemType
        );
    }

    /**
     * Asset column headings, keyed by their DataTables data source.
     *
     * @return array<string, string>
     */
    protected static function hostAssetHeaders(): array
    {
        return array_combine(
            array_keys(Host::ASSET_COLUMNS),
            array_merge([_('Hardware Model')], self::otherTagLabels())
        );
    }

    /**
     * Append the shared optional columns to the current grid.
     *
     * @return void
     */
    protected function appendHostAssetHeaders()
    {
        foreach (self::hostAssetHeaders() as $key => $label) {
            $this->headerData[] = \Initiator::e($label);
            $this->attributes[] = ['data-host-asset' => $key];
        }
    }

    /**
     * Writes the optional headers of an Overview table.
     *
     * @return void
     */
    protected static function renderOverviewAssetHeaders()
    {
        if (Authorization::can('host.view')) {
            foreach (self::hostAssetHeaders() as $key => $label) {
                echo '<th data-host-asset="' . \Initiator::e($key) . '">'
                    . \Initiator::e($label) . '</th>';
            }
        }
    }

    /**
     * Sends an Overview grid over a scoped query with a hosts relation.
     *
     * @param array  $fields grid keys mapped to trusted SQL expressions
     * @param string $from   trusted FROM clause, including the hosts table
     * @param string $scope  trusted WHERE predicate, applied to all counts
     * @param array  $format display formatters keyed by grid key
     * @param array  $order  alternate order aliases keyed by grid key
     * @param string $cap    trusted "<order> LIMIT <n>" that bounds the rows and
     *                       counts of a user without host.view
     * @param array  $nogroup grid keys that a person cannot group the grid by
     *
     * @return void
     */
    protected function sendOverviewAssetGrid(
        array $fields,
        string $from,
        string $scope,
        array $format = [],
        array $order = [],
        string $cap = '',
        array $nogroup = []
    ) {
        parse_str(file_get_contents('php://input'), $request);
        $viewsHosts = Authorization::can('host.view');
        $assets = $viewsHosts ? Host::assetGridColumns($request) : [];
        $columns = [];
        $select = [];
        foreach ($fields as $key => $expression) {
            $select[] = "$expression AS `$key`";
            $column = ['db' => $key, 'dt' => $key];
            if (isset($format[$key])) {
                $column['formatter'] = $format[$key];
            }
            if (isset($order[$key])) {
                $column['order'] = $order[$key];
            }
            $column['nogroup'] = in_array($key, $nogroup, true);
            $columns[] = $column;
        }
        foreach ($assets as $asset) {
            $select[] = '`' . $asset['db'] . '`';
            $columns[] = $asset;
        }
        $query = '(SELECT ' . implode(', ', $select) . ' FROM ' . $from
            . ($assets === [] ? '' : Host::ASSET_JOINS)
            . ' WHERE ' . $scope
            . ($viewsHosts || $cap === '' ? '' : ' ORDER BY ' . $cap) . ')';
        $query = str_replace('%', '%%', $query) . ' AS `%s`';
        $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(
            FOGManagerController::complex(
                $request,
                'overviewRows',
                'id',
                $columns,
                "SELECT `%s` FROM $query %s %s %s",
                "SELECT COUNT(`%s`) FROM $query %s",
                "SELECT COUNT(`%s`) FROM $query",
                null,
                null,
                'id'
            )
        ));
    }

    /**
     * Quotes a translated display value in an Overview SQL expression.
     *
     * @return string
     */
    protected static function overviewSqlText(string $value): string
    {
        return "CONVERT(X'" . bin2hex($value) . "' USING utf8mb4)";
    }

    /**
     * The `locked` column of a list of sites on a site grants tab: true for a
     * site that assocPostInverse() refuses. $.registerSiteGrantTab reads it.
     *
     * @return array
     */
    protected static function siteLockColumn()
    {
        $manageable = [];
        return [
            'db' => 'siteID',
            'dt' => 'locked',
            'removeFromQuery' => true,
            'prime' => function ($rows) use (&$manageable) {
                $manageable = Site::manageable(array_column((array)$rows, 'siteID'));
            },
            'formatter' => function ($siteID) use (&$manageable) {
                return !in_array((int)$siteID, $manageable, true);
            }
        ];
    }

    /**
     * Counts the items the object holds through one of its loaders.
     *
     * The one expression behind both an info-card association note and the
     * recordsAssociated an association tab sends after a change, so the card
     * and the tab cannot disagree about the number.
     *
     * The loader reads every item, because a save needs them all. The tab
     * lists only the ones the user may see, so only those count (#3414).
     *
     * @param string $field the object field that loads the items, e.g. 'hosts'
     *
     * @return int
     */
    protected function assocCount($field)
    {
        $scope = Authorization::scopedObjectIDs(rtrim($field, 's'));
        if (null === $scope) {
            return count((array)$this->obj->get($field));
        }
        return count(
            array_intersect(
                array_map('intval', (array)$this->obj->get($field)),
                array_map('intval', $scope)
            )
        );
    }

    /**
     * Renders a stored datetime for display, or the word "Never".
     *
     * NULL means the event has never happened, which is a different fact
     * from "it happened at the zero date" -- so it gets its own word rather
     * than an empty box the reader has to interpret. validDate() also
     * catches the 0000-00-00 spelling, which a column added at step 353
     * cannot hold but which a hand-edited database still can.
     *
     * Lived on HostManagement as _lastSeenText() until the edit info card
     * needed the same guard for an image's capture date. Every empty-date
     * column in the schema reaches a page this way, so the guard belongs
     * next to the other shared renderers rather than on one page.
     *
     * @param string|null $value  The stored datetime, or null.
     * @param string      $table  The table it came out of.
     * @param string      $column The column it came out of.
     *
     * @return string
     */
    /**
     * Whether dateOrNever() has marked anything on this page as predating the
     * UTC boundary.
     *
     * Per RENDER, not per value: the marker goes beside each affected date,
     * the sentence explaining it appears once. A page that shows five dates
     * of which one is old should not say the same thing five times.
     *
     * Never reset. dateOrNever() runs while a page builds its notes and
     * renderInfoCard() runs afterward, both inside one request, so there is
     * exactly one render to remember.
     *
     * @var bool
     */
    protected static $_unadjustedSeen = false;
    /**
     * Modal markup a note-card action built, held back until the card has
     * closed.
     *
     * #edit-info-card is position:sticky with a z-index, which makes it a
     * stacking context: every z-index inside it is resolved against its
     * siblings, not against the page. A .modal in there therefore paints
     * BELOW the backdrop and the app header however high its own z-index
     * is, and the backdrop swallows the clicks on its buttons. Same class
     * of trap as the flex/float mismatch in the button rules -- the
     * property that breaks it is on the container, not on the modal.
     *
     * Set by renderQuickTaskActions(), drained by renderInfoCard(). One
     * render per request, the same lifetime as $_unadjustedSeen above.
     *
     * @var string
     */
    protected static $_infoCardModals = '';
    /**
     * Whether the quick-task confirm modal is already on the page.
     *
     * Set by renderInfoCard() when it prints the queued modal, read by
     * takeTabQuickTaskModal(). One render per request.
     *
     * @var bool
     */
    protected static $_quickTaskModalPrinted = false;
    protected static function dateOrNever($value, $table = '', $column = '')
    {
        if (!$value || !self::validDate($value)) {
            return _('Never');
        }

        // toDisplayStored(), not niceDate(): niceDate reads the value in the
        // zone it was STORED in and formatting it straight back hands you the
        // same string you started with, so the viewer's zone would never be
        // applied anywhere a date is shown on a form.
        //
        // The table and column decide whether the value can predate the UTC
        // boundary: a TIMESTAMP column has always held a UTC instant, a
        // DATETIME one holds whatever clock wrote it. Unhinted callers are
        // treated as DATETIME, which is what all five in core are and what a
        // page adding a sixth is overwhelmingly likely to be.
        $type = '' === $table
            ? 'datetime'
            : strtolower(trim((string)self::columnType($table, $column)));

        $isDatetime = 0 !== strpos($type, 'timestamp');
        $out = self::toDisplayStored($value, $isDatetime)
            ->format(self::displayFormat('datetime'));

        // A pre-boundary value is real and usually means exactly what the
        // reader thinks; what it is NOT is UTC, and nothing else on the page
        // says so. Mark it and remember that we did, so renderInfoCard() can
        // explain the marker once at the foot of the card rather than
        // repeating a sentence beside every date.
        if (\FOG\Base\StorageEpoch::isPreBoundary($value, $isDatetime)) {
            self::$_unadjustedSeen = true;
            $out .= \FOG\Base\StorageEpoch::MARKER;
        }

        return $out;
    }

    /**
     * Renders the edit page's info card: the record's identity and the few
     * facts about it you cannot see from whichever tab you are on.
     *
     * 1.5 had this as an "Info" dropdown at the head of the tab strip
     * (FOGSubMenu::addNotes), because that strip lived in a col-xs-3 sidebar
     * with no room for anything else. 1.6's tab card is full width, and the
     * whole value of this block is context that SURVIVES a tab switch -- a
     * dropdown that closes on the next click gives you one glance per click,
     * which is the thing it was supposed to save you. So it is a static card
     * above the tabs instead.
     *
     * Full width rather than a sidebar column for the same reason the tab
     * card is full width: a col-3 sidebar would squeeze every tab body on
     * the page (the host page alone has six DataTables grids) for the whole
     * page height, to keep five lines on screen. At md and below a sidebar
     * column stacks to the top anyway, so it would only ever differ on
     * desktop.
     *
     * Plain .card, not card-primary card-outline like the tab card below it:
     * two identically accented outlined cards stacked read as one confused
     * object, and the tabs should keep the visual weight.
     *
     * Values are escaped. 1.5's fixTitle() only collapsed whitespace, so
     * host names, image names and file paths went into that panel raw; that
     * also means these entries are text, and a page wanting markup here has
     * to grow an explicit opt-in rather than smuggling it through a value.
     *
     * @return void
     */
    /**
     * Builds the attributes that tie one info-card note to what changes it,
     * most often a form control.
     *
     * Accepts either a bare CSS selector, or an array carrying the two labels
     * a checkbox toggles between:
     *
     *     '#maxClients'
     *     ['sel' => '#isMaster', 'on' => _('Master'), 'off' => _('Member')]
     *
     * The on/off labels are built here rather than in JS because they are
     * translated strings -- gettext runs server side, and a msgid assembled in
     * JS would never make it into the .pot.
     *
     * An association count has no control to mirror. It names the tab slug
     * instead, and the tab repaints the note when its grid reloads:
     *
     *     ['assoc' => 'group-host']
     *
     * A value that the page's own script writes after an action names the id
     * for its element:
     *
     *     ['id' => 'image-note-srvsize']
     *
     * @param mixed $source One entry from $this->noteSources, or null.
     *
     * @return string The attributes, leading space included, or ''.
     */
    protected static function noteSourceAttrs($source)
    {
        if (is_string($source)) {
            $source = ['sel' => $source];
        }
        if (!is_array($source)) {
            return '';
        }
        if (($source['id'] ?? '') && !($source['sel'] ?? '')) {
            return ' id="' . \Initiator::e($source['id']) . '"';
        }
        if (($source['assoc'] ?? '') && !($source['sel'] ?? '')) {
            return ' data-note-assoc="' . \Initiator::e($source['assoc']) . '"';
        }
        if (!($source['sel'] ?? '')) {
            return '';
        }
        $attrs = ' data-note-src="' . \Initiator::e($source['sel']) . '"';
        foreach (['on', 'off'] as $state) {
            if (isset($source[$state])) {
                $attrs .= ' data-note-' . $state . '="'
                    . \Initiator::e($source[$state]) . '"';
            }
        }
        return $attrs;
    }

    /**
     * The info card's one-click task buttons.
     *
     * The host and group LIST grids have carried these since
     * HostManagement::_quickTaskItems(): the two or three task types that
     * take no options, fired straight at the create endpoint instead of
     * fetching an options form only to post it back untouched. This is the
     * same affordance on the edit pages, so an admin already looking at a
     * host or a group does not have to go back to the grid, find the row
     * again and tick it to do the obvious thing to it.
     *
     * Deploy and Capture for a host, Deploy and Multi-Cast for a group --
     * the same pairing _quickTaskItems() documents, and for the same
     * reason: those are the types that need no options, which is the whole
     * reason they can be one click.
     *
     * btn-secondary, and neither of them primary. Nothing here is the card's
     * commit action -- the General tab's Update is -- so these are two
     * shortcuts in a header strip, not a decision cluster in a form footer,
     * and the weight a red button would carry is carried by the
     * confirmation modal instead. It is also what the list grid's own quick
     * buttons are, since DataTables draws its button bar that way.
     *
     * Filled, NOT btn-outline-secondary, and that is a contrast decision
     * rather than a taste one. Outline keeps #6c757d as the TEXT color, and
     * against the dark card (#212529) that is 3.29:1 -- under the 4.5:1 AA
     * floor for body-sized text. Filled puts white on #6c757d instead and
     * holds 4.69:1 in both themes. Measured against the shipped
     * adminlte4.min.css + fog-default-ui.min.css, not assumed.
     *
     * @param string $node    Page node, e.g. 'host' or 'group'. Also decides
     *                        the permission: ?node=X&sub=deploy resolves to
     *                        X.task via Authorization::_subToAction(), so
     *                        the gate here and the gate the POST hits are
     *                        the same string by construction.
     * @param int    $id      The entity being edited.
     * @param array  $typeIds TaskType ids, in the order they should appear.
     * @param string $target  Already-translated description of what the task
     *                        lands on, e.g. 'host "foo"'. Interpolated into
     *                        the confirmation. Built by the caller because
     *                        only the caller knows whether it is one machine
     *                        or a group of them. Ignored when $live is given.
     * @param array  $live    Optional. A target that shows a count the page
     *                        can change. All four keys are required:
     *                        note   slug of the info-card count note
     *                               (data-note-assoc) whose live number the
     *                               confirmation shows when a button is
     *                               clicked;
     *                        count  the count on this render, which the
     *                               client falls back to;
     *                        format the translated format, %1$d for the
     *                               count and %2$s for the name;
     *                        name   the name that fills %2$s.
     *                        The target is built here from the format, and
     *                        the client rebuilds it from the same parts.
     *
     * @return string The button group markup, or '' if none may be shown.
     */
    public static function renderQuickTaskActions(
        $node,
        $id,
        array $typeIds,
        $target,
        array $live = []
    ) {
        // Same refusal _quickTaskItems() makes: a user without the
        // permission would be shown buttons whose POST can only be denied.
        if (!Authorization::can($node . '.task')) {
            return '';
        }

        $isLive = isset(
            $live['note'],
            $live['count'],
            $live['format'],
            $live['name']
        );
        if ($isLive) {
            $target = sprintf(
                $live['format'],
                (int)$live['count'],
                $live['name']
            );
        }

        $buttons = '';
        foreach ($typeIds as $typeId) {
            $TaskType = new TaskType($typeId);
            // A server whose taskTypes row was deleted simply loses that
            // button, the same way the accordion and the grid lose theirs.
            if (!$TaskType->isValid()) {
                continue;
            }
            // Nor a type the role may not start (GH-1878).
            if (!Authorization::canTaskType($typeId)) {
                continue;
            }
            $name = (string)$TaskType->get('name');
            // Built here, not in the script. gettext runs server side, so a
            // sentence assembled in JS would never reach the .pot -- the
            // same reason noteSourceAttrs() builds its on/off labels here.
            $confirm = sprintf(
                _('Create a %1$s task for %2$s?'),
                $name,
                $target
            );
            $buttons .= self::makeButton(
                'quicktask-' . \Initiator::e($node) . '-' . (int)$TaskType->get('id'),
                '<i class="fas fa-' . \Initiator::e((string)$TaskType->get('icon'))
                . '"></i> ' . \Initiator::e($name),
                'btn btn-secondary fog-quicktask',
                'type="button"'
                . ' data-node="' . \Initiator::e($node) . '"'
                . ' data-id="' . (int)$id . '"'
                . ' data-type="' . (int)$TaskType->get('id') . '"'
                . ' data-confirm="' . \Initiator::e($confirm) . '"'
                // A group deploy or multicast carries the image the admin
                // picks (#2213), so it opens the task form instead of
                // confirming and posting. A host deploys its own image.
                . (('group' === $node && $TaskType->isDeploy())
                    ? ' data-open-form="1"' : '')
                . (!$isLive ? '' : (
                    ' data-count-note="' . \Initiator::e($live['note']) . '"'
                    . ' data-count="' . (int)$live['count'] . '"'
                    . ' data-count-format="' . \Initiator::e($live['format']) . '"'
                    . ' data-count-name="' . \Initiator::e($live['name']) . '"'
                    . ' data-count-target="' . \Initiator::e($target) . '"'
                ))
            );
        }
        if ('' === $buttons) {
            return '';
        }

        // The confirmation is a modal, not window.confirm(). The browser's
        // own dialog cannot be styled, ignores the dark theme entirely, and
        // announces itself with the page's URL -- next to AdminLTE it reads
        // as something the site got wrong. Same shape as assocDelModal(),
        // which is what every other "are you sure" in this app looks like.
        //
        // ONE modal for the whole card, filled in by the script from the
        // clicked button's data-confirm, rather than one per button: two
        // would eventually say the same thing in two different wordings.
        //
        // NOT emitted next to the buttons, which is where assocDelModal()
        // sits in its card-footer. That works there because a plain .card
        // is position:relative with z-index:auto; #edit-info-card is
        // position:sticky WITH a z-index, so it is a stacking context and
        // a modal inside it can never rise above the backdrop. Held in
        // $_infoCardModals and emitted by renderInfoCard() once the card
        // has closed.
        self::$_infoCardModals .= self::makeModal(
            'quicktask-confirm-modal',
            '<h4 class="card-title">' . \Initiator::e(_('Create tasking'))
            . '</h4>',
            '<p id="quicktask-confirm-text" class="mb-0"></p>',
            self::makeButton(
                'quicktask-confirm-cancel',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'type="button" data-bs-dismiss="modal"'
            )
            . self::makeButton(
                'quicktask-confirm-go',
                _('Create'),
                'btn btn-outline-secondary float-end',
                'type="button"'
            ),
            '',
            'warning'
        );

        return '<div class="btn-group" role="group" aria-label="'
            . \Initiator::e(_('Quick tasks'))
            . '">' . $buttons . '</div>';
    }

    protected function renderInfoCard()
    {
        $notes = (array)$this->notes;
        $sources = (array)$this->noteSources;
        $actions = (string)$this->noteActions;
        // Mirrors PLUGINS_INJECT_TABDATA in tabFields(): a plugin that adds
        // a tab to a core page can add its line here too. 1.5's equivalent
        // rode SUB_MENULINK_DATA, which 1.6 repurposed for the sidebar node
        // menu, so there is no back-compat name to keep.
        //
        // 'actions' rides the same event rather than getting one of its own:
        // a plugin adding a button to this card is doing the same thing as a
        // plugin adding a line to it, and a second event would mean two
        // registrations for one card.
        self::$HookManager->processEvent(
            'EDIT_INFO_DATA',
            [
                'notes' => &$notes,
                'noteSources' => &$sources,
                'noteActions' => &$actions,
                'obj' => &$this->obj
            ]
        );
        // Either half is enough to be worth drawing. A page with buttons and
        // no notes is unusual but not wrong, and returning early on the note
        // count alone would silently drop the buttons.
        if (!count($notes) && '' === trim($actions)) {
            return;
        }
        echo '<div class="card mb-3" id="edit-info-card">';
        echo '<div class="card-body py-2">';
        echo '<div class="row row-cols-auto gx-5 gy-2">';
        foreach ($notes as $label => $value) {
            $value = (string)($value ?? '');
            echo '<div class="col">';
            echo '<div class="small text-secondary text-uppercase">';
            echo \Initiator::e($label);
            echo '</div>';
            // Where the page has told us which control this note mirrors,
            // hand the selector to the client so it can repaint the note as
            // the control changes. Without this the card silently disagrees
            // with the form as soon as you type in it, and only a full page
            // reload puts it right.
            echo '<div class="fw-semibold"' . self::noteSourceAttrs(
                $sources[$label] ?? null
            ) . '>';
            // An em dash rather than dropping the entry: a host with no
            // deploy date is telling you something, and a card whose fields
            // come and go is harder to read than one that always says the
            // same things. Muted, matching how the grids already draw an
            // empty cell (Route's imageLink, lastping, deployed).
            echo $value === '' ?
                '<span class="text-muted">&mdash;</span>' :
                \Initiator::e($value);
            echo '</div>';
            echo '</div>';
        }
        // Last in the row and pushed to the far edge with ms-auto, so the
        // buttons sit clear of the notes however many notes there are. A
        // flex auto margin, not a float: the row is display:flex and a float
        // would do nothing here.
        if ('' !== trim($actions)) {
            echo '<div class="col ms-auto d-flex align-items-center"'
                . ' id="edit-info-actions">';
            echo $actions;
            echo '</div>';
        }
        echo '</div>';
        // Once, and only when something above actually carries the marker.
        // A standing disclaimer on every edit page would be noise on the
        // overwhelming majority of them, where every date is post-boundary.
        if (self::$_unadjustedSeen) {
            echo '<div class="small text-secondary mt-2" id="edit-info-unadjusted">';
            echo \Initiator::e(
                trim(\FOG\Base\StorageEpoch::MARKER)
                . ' ' . \FOG\Base\StorageEpoch::note()
            );
            echo '</div>';
        }
        echo '</div>';
        echo '</div>';
        // Outside the card, and therefore outside its stacking context, so
        // the modal's own z-index is resolved against the page and it lands
        // above the backdrop and the header. Drained, so a second call in
        // the same request cannot emit the same modal id twice.
        if ('' !== self::$_infoCardModals) {
            echo self::$_infoCardModals;
            self::$_infoCardModals = '';
            self::$_quickTaskModalPrinted = true;
        }
    }
    /**
     * The quick-task confirm modal for a tab that draws quick-task buttons.
     *
     * renderInfoCard() drains the queued modal before the tabs are built, so
     * a button drawn inside a tab queues a modal nobody prints. The page must
     * hold exactly one #quicktask-confirm-modal: when the info card printed
     * it, the tab's queued copy is dropped; when the info card printed none
     * (no button of its own survived the role check), the tab prints it.
     * Either way nothing stays queued.
     *
     * @return string The modal markup, or '' when the page already has it.
     */
    protected static function takeTabQuickTaskModal()
    {
        $modal = self::$_infoCardModals;
        self::$_infoCardModals = '';
        if (self::$_quickTaskModalPrinted || '' === $modal) {
            return '';
        }
        self::$_quickTaskModalPrinted = true;

        return $modal;
    }

    /**
     * Shared scaffold for the standard edit() tab pages.
     *
     * Sets the canonical "Edit: <name> ID: <id>" page title from the
     * loaded $this->obj and echoes the assembled tab markup. The page's
     * own edit() keeps building its page-specific $tabData entries and
     * hands the finished array here; the title and the tabFields() echo
     * are the only shared bookends, so they live here.
     *
     * The $obj argument is passed straight through to tabFields() with
     * the same -1 default, preserving its three behaviors: -1 rebuilds
     * the entity from the node/id globals, an explicit object uses it as
     * given, and false skips the TABDATA/plugin hook injection. The page
     * title always derives from $this->obj regardless of $obj.
     *
     * @param array $tabData The page's assembled tab definitions.
     * @param mixed $obj     tabFields() obj arg: -1 (default), an entity,
     *                       or false. Does not affect the title.
     *
     * @return void
     */
    protected function renderEditTabs(array $tabData, $obj = -1)
    {
        $this->title = sprintf(
            '%s: %s %s: %s',
            _('Edit'),
            $this->obj->get('name'),
            _('ID'),
            $this->obj->get('id')
        );
        $this->renderInfoCard();
        echo self::tabFields($tabData, $obj);
    }

    /**
     * Renders the standard create-form scaffold shared by the add() pages:
     * a CSRF-protected horizontal form wrapping a box-solid that holds one or
     * more titled box-primary sections, with the action buttons in the footer.
     *
     * @param string $idBase   Id prefix; yields form id "<idBase>-create-form"
     *                         and container id "<idBase>-create".
     * @param array  $sections List of [title, body] pairs; each renders as a
     *                         box-primary (one for most pages, two for hosts).
     * @param string $buttons  Pre-rendered footer buttons.
     * @param string $enctype  Form enctype (default urlencoded; snapin uses
     *                         multipart/form-data).
     *
     * @return void
     */
    protected function renderCreateForm(
        $idBase,
        array $sections,
        $buttons,
        $enctype = 'application/x-www-form-urlencoded'
    ) {
        echo self::makeFormTag(
            '',
            $idBase . '-create-form',
            $this->formAction,
            'post',
            $enctype,
            true
        );
        echo '<div class="card" id="' . $idBase . '-create">';
        echo '<div class="card-body">';
        foreach ($sections as $section) {
            echo '<div class="card card-primary card-outline">';
            echo '<div class="card-header">';
            echo '<h4 class="card-title">';
            echo $section[0];
            echo '</h4>';
            echo '</div>';
            echo '<div class="card-body">';
            echo $section[1];
            echo '</div>';
            echo '</div>';
        }
        echo '</div>';
        echo '<div class="card-footer">';
        echo $buttons;
        echo '</div>';
        echo '</div>';
        echo '</form>';
    }

    /**
     * Renders the standard Edit -> General tab form.
     *
     * Wraps the verbatim tail shared by every full-CRUD page's xxxGeneral():
     * a tab-update form tag, a single card with the pre-rendered fields in the
     * body, and a footer holding the action buttons plus the delete modal.
     *
     * @param string $idBase   id base (e.g. 'site' -> 'site-general-form')
     * @param string $rendered pre-rendered form fields (self::formFields(...))
     * @param string $buttons  the footer action buttons markup
     * @param string $enctype  form enctype, default urlencoded
     *
     * @return void
     */
    protected function renderGeneralForm(
        $idBase,
        $rendered,
        $buttons,
        $enctype = 'application/x-www-form-urlencoded'
    ) {
        echo self::makeFormTag(
            '',
            $idBase . '-general-form',
            self::makeTabUpdateURL(
                $idBase . '-general',
                $this->obj->get('id')
            ),
            'post',
            $enctype,
            true
        );
        echo '<div class="card">';
        echo '<div class="card-body">';
        echo $rendered;
        echo '</div>';
        echo '<div class="card-footer">';
        echo $buttons;
        echo $this->deleteModal();
        echo '</div>';
        echo '</div>';
        echo '</form>';
    }

    /**
     * Renders the standard "Create New X" page form.
     *
     * Wraps the near-identical add() body shared by nearly every management
     * page: set the page title, build the create-form fields via _addFields(),
     * add the uniform Create button, fire the page's *_ADD_FIELDS hook (with
     * the fields, buttons, and the entity class in the payload), then hand the
     * single titled section off to renderCreateForm().
     *
     * The section title shown above the fields is the same text as the page
     * title, matching every page that used this template.
     *
     * @param string      $idBase      renderCreateForm id base (e.g. 'group')
     * @param string      $title       page + section title (already _()'d)
     * @param string      $hookEvent   the *_ADD_FIELDS event name to fire
     * @param string      $entityKey   payload key for the entity class
     * @param string|null $entityClass class to instantiate (defaults to key)
     * @param string      $enctype     form enctype, default urlencoded
     *
     * @return void
     */
    protected function renderAddForm(
        $idBase,
        $title,
        $hookEvent,
        $entityKey,
        $entityClass = null,
        $enctype = 'application/x-www-form-urlencoded'
    ) {
        $this->title = $title;

        $fields = $this->_addFields();

        $buttons = self::makeButton(
            'send',
            _('Create'),
            'btn btn-primary float-end'
        );

        self::$HookManager->processEvent(
            $hookEvent,
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                $entityKey => self::getClass($entityClass ?? $entityKey)
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);

        $this->renderCreateForm(
            $idBase,
            [[$title, $rendered]],
            $buttons,
            $enctype
        );
    }

    /**
     * Renders the standard create form fragment used inside the "add" modal.
     *
     * Wraps the near-identical addModal() body shared by nearly every
     * management page: build the create-form fields via _addFields(), fire the
     * page's *_ADD_FIELDS hook (fields + entity class, no buttons), then echo a
     * bare form tag, the rendered fields, and the closing tag.
     *
     * @param string      $node        URL node for the form action target
     * @param string      $hookEvent   the *_ADD_FIELDS event name to fire
     * @param string      $entityKey   payload key for the entity class
     * @param string|null $entityClass class to instantiate (defaults to key)
     * @param string      $enctype     form enctype, default urlencoded
     * @param callable    $extra       optional callback returning extra HTML
     *                                 to emit inside the form after the fields
     *                                 (e.g. host's Active Directory section)
     *
     * @return void
     */
    protected function renderAddModalForm(
        $node,
        $hookEvent,
        $entityKey,
        $entityClass = null,
        $enctype = 'application/x-www-form-urlencoded',
        $extra = null
    ) {
        $fields = $this->_addFields();

        self::$HookManager->processEvent(
            $hookEvent,
            [
                'fields' => &$fields,
                $entityKey => self::getClass($entityClass ?? $entityKey)
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);

        echo self::makeFormTag(
            '',
            'create-form',
            '../management/index.php?node=' . $node . '&sub=add',
            'post',
            $enctype,
            true
        );
        echo $rendered;
        if (is_callable($extra)) {
            echo $extra();
        }
        echo '</form>';
    }

    /**
     * Builds the Basic / Power / Advanced task-type accordion.
     *
     * `taskTypes` already carries both axes this needs. `ttIsAdvanced`
     * splits basic from advanced -- Deploy and Multi-Cast are basic,
     * everything from Memtest to Password Reset is advanced -- and
     * `ttIsAccess` says which kind of target a type applies to: `host`,
     * `group`, or `both`. Neither is derived here; the caller passes the
     * access values it wants and gets back the accordion.
     *
     * The "Queue Task" dialogs of the host list and the group list use it.
     * The Tasks tabs draw the same rows with taskTypeTable().
     *
     * THE POWER PANE, AND WHY IT SITS IN THE MIDDLE. Shut down, restart and
     * wake are tasks in every sense that matters: each acts on the machines
     * you have selected at the moment you press it, and none of them is a
     * standing statement about anything. Two of the three had nowhere to be
     * asked for except a single host's Power Management tab, so there was no
     * way to shut down a selection at all; the third, Wake-Up, was a task
     * type filed under Advanced beside Memtest and the disk wipes, which is
     * not where anyone looks for it.
     *
     * So the three are collected into one pane between Basic and Advanced.
     * Wake-Up MOVES here rather than being duplicated -- it is excluded from
     * whichever of the other two panes `ttIsAdvanced` would have put it in --
     * and it is still rendered with the caller's own anchor, so it queues
     * exactly the task it always did. The pane appears only when the caller
     * supplies $powerAnchor, so a surface that cannot carry out an immediate
     * power action does not offer one.
     *
     * @param array         $access       ttIsAccess values to include.
     * @param callable      $anchor       fn(stdClass $TaskType): string.
     * @param string        $accordionId  DOM id for the accordion wrapper.
     * @param string        $basicHook    Event fired with the basic rows.
     * @param string        $advancedHook Event fired with the advanced rows.
     * @param callable|null $powerAnchor  fn(string $action, string $label,
     *                                    string $icon): string, the link for
     *                                    shutdown and reboot. Null omits the
     *                                    pane entirely.
     *
     * @return string The accordion markup.
     */
    protected function taskTypeAccordion(
        array $access,
        callable $anchor,
        $accordionId,
        $basicHook = '',
        $advancedHook = '',
        ?callable $powerAnchor = null
    ) {
        $panes = [];
        foreach ($this->taskTypeRows(
            $access,
            $anchor,
            $basicHook,
            $advancedHook,
            $powerAnchor
        ) as $part => $rows) {
            $panes[$part] = self::stripedTable(
                array_column($rows, 'description', 'anchor')
            );
        }

        // Basic, Power, Advanced. The order is the answer to "what am I most
        // likely to want": imaging first, the three one-click power actions
        // next, and the things that need thinking about last.
        $cards = [
            [
                'id' => 'Basic',
                'title' => _('Basic Tasks'),
                'class' => 'primary',
                'body' => $panes['basic'],
                'open' => true
            ]
        ];
        if ('' !== $panes['power']) {
            $cards[] = [
                'id' => 'Power',
                'title' => _('Power'),
                'class' => 'info',
                'body' => $panes['power'],
                'open' => false
            ];
        }
        $cards[] = [
            'id' => 'Advanced',
            'title' => _('Advanced Tasks'),
            'class' => 'warning',
            'body' => $panes['advanced'],
            'open' => false
        ];

        ob_start();
        echo '<div id="' . $accordionId . '">';
        foreach ($cards as $card) {
            $paneId = $accordionId . $card['id'];
            echo '<div class="card card-'
                . $card['class']
                . ' card-outline">';
            echo '<div class="card-header">';
            echo '<h4 class="card-title">';
            echo '<a href="#' . $paneId . '" class="" data-bs-toggle="collapse" '
                . 'data-bs-parent="#' . $accordionId . '">';
            echo $card['title'];
            echo '</a>';
            echo '</h4>';
            echo '</div>';
            echo '<div id="' . $paneId . '" class="collapse'
                . ($card['open'] ? ' show' : '')
                . '">';
            echo '<div class="card-body">';
            echo '<table class="table table-striped">';
            echo '<tbody>';
            echo $card['body'];
            echo '</tbody>';
            echo '</table>';
            echo '</div>';
            echo '</div>';
            echo '</div>';
        }
        echo '</div>';

        return ob_get_clean();
    }

    /**
     * The task types to offer, in the parts basic, power and advanced.
     *
     * The one source of the "Queue Task" accordion and of the table on the
     * Tasks tabs. The anchor is the caller's: a Tasks tab names its host or
     * group in the URL, while a list tasks whatever is selected and has to
     * defer that to the browser.
     *
     * A type the role may not start is not offered (GH-1878). Shut Down and
     * Restart are not task types, so that check does not apply to them.
     *
     * A hook gets anchor => description, and can add, change or remove a row.
     * No description is escaped here. 'core' says that the row is still the one
     * core gave the hook: taskTypeTable() escapes those.
     *
     * @param array         $access       ttIsAccess values to include.
     * @param callable      $anchor       fn(stdClass $TaskType): string.
     * @param string        $basicHook    Event fired with the basic rows.
     * @param string        $advancedHook Event fired with the advanced rows.
     * @param callable|null $powerAnchor  fn(string $action, string $label,
     *                                    string $icon): string, the link for
     *                                    shutdown and reboot. Null leaves
     *                                    those two out.
     * @param bool          $withPower    Put Wake-Up under power also when
     *                                    there is no $powerAnchor.
     *
     * @return array<string, array<int, array{anchor: string, description: mixed, core: bool}>>
     */
    protected function taskTypeRows(
        array $access,
        callable $anchor,
        $basicHook = '',
        $advancedHook = '',
        ?callable $powerAnchor = null,
        $withPower = false
    ) {
        $items = Route::getList(
            'tasktype',
            ['access' => $access],
            'AND',
            'id'
        );

        $withPower = $withPower || null !== $powerAnchor;
        $power = [];
        if (null !== $powerAnchor) {
            // Icons chosen from the set the task types already use, so the
            // pane does not look like it came from somewhere else.
            $power[$powerAnchor('shutdown', _('Shut Down'), 'power-off')] = _(
                'Shuts down the selected machines. The FOG client carries '
                . 'this out at its next check-in, so a machine that is off, '
                . 'or has no client installed, is unaffected.'
            );
            $power[$powerAnchor('reboot', _('Restart'), 'arrow-rotate-right')]
                = _(
                    'Restarts the selected machines. As with Shut Down, the '
                    . 'FOG client carries this out at its next check-in.'
                );
        }

        $parts = ['basic' => [], 'power' => [], 'advanced' => []];
        foreach ([0 => 'basic', 1 => 'advanced'] as $advanced => $part) {
            $data = [];
            foreach ($items as $TaskType) {
                if ($advanced != $TaskType->isAdvanced) {
                    continue;
                }
                // A type the role may not start is not offered (GH-1878).
                if (!Authorization::canTaskType($TaskType->id)) {
                    continue;
                }
                // Wake-Up belongs with the other two power actions, not in
                // whichever part ttIsAdvanced happens to put it in. Moved
                // rather than copied: offering the same task twice is worse
                // than offering it in the wrong place.
                if ($withPower && TaskType::WAKE_UP == $TaskType->id) {
                    $power[$anchor($TaskType)] = $TaskType->description;
                    continue;
                }
                $data[$anchor($TaskType)] = $TaskType->description;
            }
            $core = $data;
            $hook = $advanced ? $advancedHook : $basicHook;
            if ($hook) {
                self::$HookManager->processEvent($hook, ['data' => &$data]);
            }
            foreach ($data as $link => $description) {
                $parts[$part][] = [
                    'anchor' => (string)$link,
                    'description' => $description,
                    'core' => array_key_exists($link, $core)
                        && $core[$link] === $description
                ];
            }
            unset($data);
        }
        foreach ($power as $link => $description) {
            $parts['power'][] = [
                'anchor' => (string)$link,
                'description' => $description,
                'core' => true
            ];
        }

        return $parts;
    }

    /**
     * The table of the Tasks tab of a host or a group, with its filter.
     *
     * $.registerTaskTable() in fog.common.js makes it a DataTable, and the
     * page's own script binds the links. The CSS of .fog-task-types draws the
     * link on one line: its markup is what the hooks have always received.
     *
     * @param string        $node         'host' or 'group', for the IDs and
     *                                    the address of a link.
     * @param array         $access       ttIsAccess values to include.
     * @param string        $basicHook    Event fired with the basic rows.
     * @param string        $advancedHook Event fired with the advanced rows.
     * @param callable|null $powerAnchor  See taskTypeRows().
     *
     * @return string
     */
    protected function taskTypeTable(
        $node,
        array $access,
        $basicHook,
        $advancedHook,
        ?callable $powerAnchor = null
    ) {
        global $id;

        $parts = $this->taskTypeRows(
            $access,
            function ($TaskType) use ($node, $id) {
                return '<a href="?node=' . $node . '&sub=deploy&id='
                    . $id
                    . '&type='
                    . $TaskType->id
                    . '" class="taskitem"><i class="fas fa-'
                    . \Initiator::e($TaskType->icon)
                    . ' fa-2x"></i><br/>'
                    . \Initiator::e($TaskType->name)
                    . '</a>';
            },
            $basicHook,
            $advancedHook,
            $powerAnchor,
            true
        );
        $names = [
            'basic' => _('Basic'),
            'power' => _('Power'),
            'advanced' => _('Advanced')
        ];
        $options = '<option value="all" selected>' . _('All') . '</option>';
        $body = '';
        foreach (array_keys($names) as $order => $part) {
            if (!$parts[$part]) {
                continue;
            }
            $options .= '<option value="' . $part . '">' . $names[$part] . '</option>';
            foreach ($parts[$part] as $row) {
                $body .= '<tr data-category="' . $part . '">'
                    . '<td class="fog-task-type">' . $row['anchor'] . '</td>'
                    . '<td data-order="' . $order . '">' . $names[$part] . '</td>'
                    . self::_taskDescriptionCell($row)
                    . '</tr>';
            }
        }
        $table = $node . '-tasks-table';

        return '<div class="row mb-3"><div class="col-sm-4">'
            . '<label class="form-label" for="' . $table . '-category">'
            . _('Category')
            . '</label>'
            . '<select id="' . $table . '-category" class="form-select" '
            . 'autocomplete="off">' . $options . '</select>'
            . '</div></div>'
            . '<table id="' . $table . '" class="display table table-bordered '
            . 'table-striped fog-task-types"><thead><tr>'
            . '<th scope="col" width="25%">' . _('Task') . '</th>'
            . '<th scope="col" width="12%">' . _('Category') . '</th>'
            . '<th scope="col">' . _('Description') . '</th>'
            . '</tr></thead><tbody>' . $body . '</tbody></table>';
    }

    /**
     * The Description cell of one task: its first sentence, and a button for
     * the whole text when there is more.
     *
     * The description of a hook row can be HTML. The <template> keeps it as
     * it is for the child row. A short one with a tag gets the button too, or
     * a link in it would be lost.
     *
     * @param array $row One row of taskTypeRows().
     *
     * @return string
     */
    private static function _taskDescriptionCell(array $row)
    {
        $whole = (string)$row['description'];
        $text = $whole;
        if ($row['core']) {
            $whole = \Initiator::e($whole);
        } else {
            // A line break or the end of a block keeps two words apart.
            $text = html_entity_decode(
                strip_tags(preg_replace('#<(?:br|/(?:p|div|li|h\d))\b#i', ' $0', $whole)),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            );
        }
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        $short = self::_firstSentence($text);
        // Escaped two times: DataTables takes the tags out of a search value,
        // and decodes one with an "&" through innerHTML. So the value itself
        // has to be HTML.
        $cell = '<td data-search="'
            . htmlspecialchars(\Initiator::e($text), ENT_QUOTES, 'UTF-8')
            . '">' . \Initiator::e($short);
        if ($short !== $text || strip_tags($whole) !== $whole) {
            $cell .= ' <button type="button" class="btn btn-sm btn-link p-0'
                . ' fog-task-more" aria-expanded="false" aria-label="'
                . \Initiator::e(sprintf(
                    _('Show the whole description of %s'),
                    trim(strip_tags($row['anchor']))
                ))
                . '"><i class="fas fa-chevron-right" aria-hidden="true"></i></button>'
                . '<template>' . $whole . '</template>';
        }

        return $cell . '</td>';
    }

    /**
     * A block of code or a command to copy, with a Copy button.
     *
     * The handler of the button is in fog.common.js. Every block of code uses
     * this (tests/code-blocks-have-copy.test.sh). A name inside a sentence is
     * a plain <code>.
     *
     * @param string $code The code, as plain text.
     * @param bool   $wrap Break a long line on the screen. A copy stays one line.
     *
     * @return string
     */
    public static function codeBlock(string $code, bool $wrap = false): string
    {
        return '<div class="fog-code"><pre'
            . ($wrap ? ' class="fog-code-wrap"' : '') . '><code>'
            . \Initiator::e($code) . '</code></pre>'
            . '<button type="button" class="btn btn-sm btn-secondary fog-code-copy" data-copied="'
            . \Initiator::e(_('Copied')) . '" data-copy-failed="'
            . \Initiator::e(_('Press Ctrl+C')) . '"><i class="fas fa-copy" aria-hidden="true"></i> '
            . '<span aria-live="polite">' . _('Copy') . '</span></button></div>';
    }

    /**
     * The first sentence of a text, or its start when that sentence is long.
     *
     * @param string $text Plain text, with single spaces.
     *
     * @return string
     */
    private static function _firstSentence($text)
    {
        $max = 160;
        $end = mb_strlen($text, 'UTF-8');
        foreach (['. ', '! ', '? '] as $mark) {
            $at = mb_strpos($text, $mark, 0, 'UTF-8');
            if (false !== $at) {
                $end = min($end, $at + 1);
            }
        }
        if ($end <= $max) {
            return mb_substr($text, 0, $end, 'UTF-8');
        }
        // One more character: a word can end right at the limit.
        $space = mb_strrpos(mb_substr($text, 0, $max + 1, 'UTF-8'), ' ', 0, 'UTF-8');
        // A language without spaces has none near the limit.
        return mb_substr($text, 0, $space > $max / 2 ? $space : $max, 'UTF-8') . '…';
    }

    /**
     * The one-click tasks of a list, for makeActionGroup().
     *
     * The host, group and image lists use it. Every action starts disabled;
     * the list's script enables it for the ticked rows.
     *
     * @param string $permission what the create behind the buttons needs,
     *                           'host.task' or 'group.task'
     * @param int[]  $typeIds    TaskType ids, in the order they should appear
     * @param array  $hints      TaskType id => what to select, for a task that
     *                           does not take every selection
     *
     * @return array empty when the user may not task
     */
    protected static function quickTaskItems($permission, array $typeIds, array $hints = [])
    {
        // A user without it would be shown buttons that can only be refused.
        if (!Authorization::can($permission)) {
            return [];
        }

        $items = [];
        foreach ($typeIds as $typeId) {
            $TaskType = new TaskType($typeId);
            // A server whose taskTypes row was deleted simply loses that
            // button, the same way the accordion loses the entry.
            if (!$TaskType->isValid()) {
                continue;
            }
            // Nor a type the role may not start (GH-1878).
            if (!Authorization::canTaskType($typeId)) {
                continue;
            }
            // get(), not ->prop. These are FOGController instances built
            // by getClass(); the class has no __get, so a property read
            // answers null and the button label comes out blank -- which is
            // exactly what the first cut of this did. The accordion above
            // reads properties because ITS objects come from
            // Route::getList(), which hands back plain decoded objects.
            $items[] = [
                'id' => 'quicktask-' . (int)$TaskType->get('id'),
                'text' => '<i class="fas fa-fw fa-' . \Initiator::e($TaskType->get('icon'))
                    . '"></i> ' . \Initiator::e($TaskType->get('name')),
                'class' => 'quicktask',
                'props' => 'disabled="disabled"'
                    . ' data-type="' . (int)$TaskType->get('id') . '"'
                    . ' data-access="' . \Initiator::e($TaskType->get('access'))
                    . '" data-name="' . \Initiator::e($TaskType->get('name')) . '"'
                    . (isset($hints[$typeId]) ? ' data-hint="' . \Initiator::e($hints[$typeId]) . '"' : '')
            ];
        }

        return $items;
    }
    /**
     * The Queue Task action of a list, after its one-click tasks.
     *
     * @return array
     */
    protected static function queueTaskItem()
    {
        return [
            'id' => 'queueTask',
            'text' => '<i class="fas fa-fw fa-list-check"></i> ' . _('Queue Task'),
            'props' => 'disabled'
        ];
    }

    /**
     * The Queue Task modal of a list: the title, the body and a Cancel button.
     *
     * @param string $title  the heading, already translated
     * @param string $body   the task picker, and whatever follows it
     * @param string $commit a button beside Cancel, for a list that submits
     *                       from this modal
     *
     * @return string
     */
    protected static function queueTaskModal($title, $body, $commit = '')
    {
        return self::makeModal(
            'queueTaskModal',
            '<h4 class="card-title">' . $title . '</h4>',
            $body,
            self::makeButton(
                'queueTaskClose',
                _('Cancel'),
                'btn btn-outline-secondary float-start',
                'data-bs-dismiss="modal"'
            )
            . $commit,
            '',
            'success',
            'modal-lg'
        );
    }

    /**
     * Whether a task form is known to deploy nothing but WIM images.
     *
     * The image the form deploys to every host decides. With none, every
     * host must have a WIM image of its own. A form that knows neither
     * answers false, and the server still refuses (#3674).
     *
     * @param int[] $hostIDs the hosts the form tasks
     * @param int   $imageID the image for every host, 0 for each host's own
     *
     * @return bool
     */
    private static function _deploysOnlyWim(array $hostIDs, int $imageID): bool
    {
        if ($imageID > 0) {
            $imageIDs = [$imageID];
        } elseif ($hostIDs) {
            // With no host there is no image to read, hence the guard above.
            $imageIDs = array_unique(
                array_map(
                    'intval',
                    (array)Route::getIds('host', ['id' => $hostIDs], 'imageID')
                )
            );
        } else {
            return false;
        }
        // A host with no image is id 0, which is not a WIM image.
        foreach ($imageIDs as $id) {
            if ($id < 1
                || ImagingEngine::WIM !== (new Image($id))->get('engine')
            ) {
                return false;
            }
        }
        return [] !== $imageIDs;
    }

    /**
     * Builds the task-option form fields shared by every create-task form:
     * the snapin picker, the password-reset account, and the abort/bitlocker/
     * shutdown/wake/debug checkboxes. The caller adds scheduleTypeFields()
     * after these, and owns the form tag and its own hook.
     *
     * Extracted from HostManagement::deploy() and GroupManagement::deploy(),
     * which carried the same 200 lines twice and had already drifted: only
     * the host copy offered the bitlocker bypass. Keeping one copy is what
     * lets deployMulti() exist without a third. The bitlocker block is gated
     * on the task being a capture, and a group cannot capture, so folding
     * the two together adds nothing to a group's form.
     *
     * Takes the type ID rather than a task-type object on purpose. The two
     * callers hold two different things under the same name -- deploy() on
     * the host page holds the decoded API row Route::getItem() answers with,
     * where the predicates are properties, and the group page holds the
     * model, where they are methods. Building the model here is what lets
     * one body serve both.
     *
     * @param int    $type       The task type id.
     * @param string $labelClass The label class used by the deploy form.
     * @param int[]  $hostIDs    The hosts the form tasks, empty when the form
     *                           does not know all of them.
     * @param int    $imageID    The image the form deploys to every host, 0
     *                           for each host's own.
     *
     * @return array The field fragment to fastmerge onto the form fields.
     */
    protected function taskingOptionFields(
        $type,
        $labelClass,
        array $hostIDs = [],
        int $imageID = 0
    ) {
        $TaskType = new TaskType($type);
        $issnapintask = $TaskType->isSnapinTasking();
        $isinitneeded = $TaskType->isInitNeededTasking();
        $iscapturetask = $TaskType->isCapture();
        $isdebug = $TaskType->isDebug();

        $fields = [];

        if ($issnapintask
            && TaskType::SINGLE_SNAPIN == $type
        ) {
            $fields[
                self::makeLabel(
                    $labelClass,
                    'snapin',
                    _('Select Snapin to run')
                )
            ] = (new SnapinManager())
                ->buildSelectBox('', 'snapin');
        } elseif (TaskType::PASSWORD_RESET == $type) {
            $fields[
                self::makeLabel(
                    $labelClass,
                    'account',
                    _('Account Name')
                )
            ] = self::makeInput(
                'form-control',
                'account',
                _('Administrator'),
                'text',
                'account',
                '',
                true
            );
        }
        if ($TaskType->isSnapinTask()) {
            $fields = self::fastmerge(
                $fields,
                [
                    self::makeLabel(
                        $labelClass,
                        'snapinAbortOnFailure',
                        _('Abort snapin sequence on failure')
                    ) => self::makeInput(
                        '',
                        'snapinAbortOnFailure',
                        '',
                        'checkbox',
                        'snapinAbortOnFailure'
                    )
                ]
            );
        }
        if ($isinitneeded) {
            if ($iscapturetask) {
                $fields = self::fastmerge(
                    $fields,
                    [
                        self::makeLabel(
                            $labelClass,
                            'bitlocker',
                            _('Bypass Bitlocker Detection')
                        ) => self::makeInput(
                            '',
                            'bitlocker',
                            '',
                            'checkbox',
                            'bitlocker',
                            '',
                            false,
                            false,
                            -1,
                            -1,
                            ''
                        ),
                        // A capture refuses a host with queued snapins; this
                        // option cancels them first (forum 18325).
                        self::makeLabel(
                            $labelClass,
                            'cancelSnapins',
                            _('Cancel queued snapins first')
                        ) => self::makeInput(
                            '',
                            'cancelSnapins',
                            '',
                            'checkbox',
                            'cancelSnapins',
                            '',
                            false,
                            false,
                            -1,
                            -1,
                            ''
                        )
                    ]
                );
            }
            if (!$isdebug) {
                $shutdownchecked = self::getSetting(
                    'FOG_TASKING_ADV_SHUTDOWN_ENABLED'
                ) ? ' checked' : '';
                $fields = self::fastmerge(
                    $fields,
                    [
                        self::makeLabel(
                            $labelClass,
                            'shutdown',
                            _('Shutdown when complete')
                        ) => self::makeInput(
                            '',
                            'shutdown',
                            '',
                            'checkbox',
                            'shutdown',
                            '',
                            false,
                            false,
                            -1,
                            -1,
                            $shutdownchecked
                            . self::fieldWhen(['checkdebug' => ['unchecked']])
                        )
                    ]
                );
            }
        }
        // Update firmware first (#2457, phase 4): a unicast Deploy only, for
        // a user who may also start a Firmware Update task. Not offered for
        // multicast. It shows and posts for an instant task only: a scheduled
        // task has no place to store it. With the setting on before (#3147), every
        // deploy does it, and the box asks to wait for the firmware window.
        // Not offered for WIM, which ImagingEngine::taskRefusal() refuses.
        if (TaskType::DEPLOY == $type
            && Authorization::canTaskType(TaskType::FIRMWARE_UPDATE)
            && !self::_deploysOnlyWim($hostIDs, $imageID)
        ) {
            $fields = self::fastmerge(
                $fields,
                [
                    self::makeLabel(
                        $labelClass,
                        'firmwarefirst',
                        FirmwareApproval::beforeEveryDeploy()
                            ? _('Wait for the firmware update window')
                            : _('Update firmware first')
                    ) => self::makeInput(
                        '',
                        'firmwarefirst',
                        '',
                        'checkbox',
                        'firmwarefirst',
                        '',
                        false,
                        false,
                        -1,
                        -1,
                        // A form with no schedule fields has no instant radio:
                        // the box then shows and is enabled.
                        self::fieldWhen(
                            ['instant' => ['checked']],
                            [],
                            ['instant' => ['checked']]
                        )
                    )
                ]
            );
        }
        if (TaskType::WAKE_UP != $type) {
            $wolchecked = self::getSetting(
                'FOG_TASKING_ADV_WOL_ENABLED'
            ) ? ' checked' : '';
            $fields = self::fastmerge(
                $fields,
                [
                    self::makeLabel(
                        $labelClass,
                        'wol',
                        _('Wake Up')
                    ) => self::makeInput(
                        '',
                        'wol',
                        '',
                        'checkbox',
                        'wol',
                        '',
                        false,
                        false,
                        -1,
                        -1,
                        $wolchecked
                    )
                ]
            );
        }
        if (TaskType::PASSWORD_RESET != $type
            && !$isdebug
            && $isinitneeded
        ) {
            $debugchecked = self::getSetting(
                'FOG_TASKING_ADV_DEBUG_ENABLED'
            ) ? ' checked' : '';
            $fields = self::fastmerge(
                $fields,
                [
                    self::makeLabel(
                        $labelClass,
                        'checkdebug',
                        _('Debug Task')
                    ) => self::makeInput(
                        '',
                        'isDebugTask',
                        '',
                        'checkbox',
                        'checkdebug',
                        '',
                        false,
                        false,
                        -1,
                        -1,
                        $debugchecked
                    )
                ]
            );
        }
        // The IP family the multicast session is sent in (#2152). Auto keeps
        // the storage node's primary address, as before.
        if (TaskType::MULTICAST == $type) {
            $fields[
                self::makeLabel(
                    $labelClass,
                    'mcastFamily',
                    _('Multicast IP family')
                )
            ] = '<select class="form-control" name="mcastFamily" id="mcastFamily"'
                // A family other than Auto stays on the screen and posts, so
                // the server refuses it on a scheduled task.
                . self::fieldWhen([
                    ['instant' => ['checked']],
                    ['mcastFamily' => ['not' => [NodeAddress::FAMILY_AUTO]]]
                ])
                . '>'
                . '<option value="' . NodeAddress::FAMILY_AUTO . '" selected>'
                . _('Auto') . '</option>'
                . '<option value="' . NodeAddress::FAMILY_IPV4 . '">'
                . _('IPv4') . '</option>'
                . '<option value="' . NodeAddress::FAMILY_IPV6 . '">'
                . _('IPv6') . '</option>'
                . '</select>'
                . '<p class="form-text">'
                . _(
                    'Auto uses the address of the storage node. IPv4 or '
                    . 'IPv6 needs the node to have an address in that family. '
                    . 'A scheduled task always uses Auto.'
                )
                . '</p>';
        }

        return $fields;
    }

    /**
     * Adds the schedule rule to the image generation select of a create-task
     * form (#3385). Only a task that starts now can use an archived
     * generation. A generation other than Current stays on the screen and
     * posts, so the server refuses it on a scheduled task.
     *
     * @param string $select The select, from selectForm().
     *
     * @return string
     */
    protected static function generationWhen(string $select): string
    {
        return str_replace(
            '<select ',
            '<select' . self::fieldWhen([
                ['instant' => ['checked']],
                ['archiveGeneration' => ['not' => ['current', '']]]
            ]) . ' ',
            $select
        );
    }
    /**
     * The multicast IP family a create-task form asked for (#2152).
     *
     * 0 is Auto, 4 is IPv4, 6 is IPv6. Only a multicast task has a family;
     * any other task gets 0. A scheduled task has no place to store one, so
     * a non-Auto family on a scheduled task is refused rather than dropped.
     *
     * @param mixed  $posted       the posted mcastFamily value
     * @param bool   $isMulticast  whether the task is a multicast task
     * @param string $scheduleType instant, single or cron
     *
     * @return int
     */
    protected static function multicastFamilyFor($posted, $isMulticast, $scheduleType)
    {
        if (!$isMulticast) {
            return NodeAddress::FAMILY_AUTO;
        }
        $family = (int)$posted;
        if (NodeAddress::FAMILY_AUTO !== $family
            && !NodeAddress::isFamily($family)
        ) {
            throw new \Exception(_('Unknown multicast IP family'));
        }
        if (NodeAddress::isFamily($family) && 'instant' !== $scheduleType) {
            throw new \Exception(
                _('A scheduled task can only use the Auto multicast IP family')
            );
        }
        return $family;
    }

    /**
     * The 409 body for a multicast deploy whose hosts span storage groups
     * (#2313).
     *
     * Shared by the group and the host list deploy, so both ask the same
     * question and the browser helper reads one shape: `splits` lists each
     * storage group and its host count, and `labels` holds the text. The
     * browser re-posts with splitByStorageGroup=1 when the admin confirms.
     *
     * @param MulticastSplitRequired $e The refusal Group::createImagePackage()
     *                                  threw.
     *
     * @return string JSON.
     */
    protected static function multicastSplitBody(MulticastSplitRequired $e)
    {
        $splits = $e->getBuckets();
        if ($e->isScheduled()) {
            // A schedule cannot be split. The browser shows the groups and
            // a Stop button, with no start button: `start` is absent.
            return json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => _('Hosts are in different storage groups'),
                    'splits' => $splits,
                    'labels' => [
                        'heading' => $e->getMessage(),
                        'group' => _('Storage group'),
                        'hosts' => _('Hosts'),
                        'stop' => _('Close')
                    ]
                ]
            );
        }
        return json_encode(
            [
                'error' => $e->getMessage(),
                'title' => _('Hosts are in different storage groups'),
                'splits' => $splits,
                'labels' => [
                    'heading' => _('A multicast session streams from one storage group, so each group below needs its own session.'),
                    'group' => _('Storage group'),
                    'hosts' => _('Hosts'),
                    'question' => sprintf(
                        ngettext(
                            /* translators: %d is a number of sessions */
                            'Start %d multicast session?',
                            'Start %d multicast sessions?',
                            count($splits)
                        ),
                        count($splits)
                    ),
                    'start' => _('Start the sessions'),
                    'stop' => _('Stop')
                ]
            ]
        );
    }

    /**
     * The admin's answer to the speed split question, from the post (#2391).
     *
     * No `speedSplit` asks: the deploy answers 409 when some hosts are much
     * slower. `keep` and `apply` are the two answers, and anything else is
     * refused. `slowHosts[]` is read with `apply` only.
     *
     * @throws \Exception When `speedSplit` is not empty, keep or apply.
     *
     * @return array [speedSplit ('ask', 'keep' or 'apply'), slow host ids].
     */
    protected static function speedSplitAnswer()
    {
        $speedSplit = (string)filter_input(INPUT_POST, 'speedSplit');
        if ('' === $speedSplit) {
            return ['ask', []];
        }
        if (!in_array($speedSplit, ['keep', 'apply'], true)) {
            throw new \Exception(_('Invalid choice for the slow hosts'));
        }
        if ('keep' === $speedSplit) {
            return ['keep', []];
        }
        return [
            'apply',
            // A nested array is not an id, so it is dropped, not cast to 1.
            array_map(
                'intval',
                array_values(
                    array_filter(
                        (array)FOGBase::requestParam('slowHosts', []),
                        'is_scalar'
                    )
                )
            )
        ];
    }

    /**
     * The 409 body that asks whether to put the slow hosts of a multicast
     * deploy in a session of their own (#2391 phase 2).
     *
     * The group deploy page and the host list multi-select deploy both answer
     * MulticastSpeedSplitSuggested with it, so the browser reads one shape:
     * `speedSplit`, one entry per host, and `labels`. The rate is text the
     * server formats, the same way the host page's "Last imaging rate" does,
     * so the browser formats nothing. A user who holds host.view or
     * settings.view also gets `switch`, `port`, `linkSpeed` and `vlan` on
     * each host, the link FOS last heard over LLDP, and a label for each
     * in `labels` (#2680). Without either, none of those keys is present.
     * `labels.predicted` is the list of predicted-time lines, one per
     * storage group with a prediction (#2469).
     *
     * @param MulticastSpeedSplitSuggested $e The refusal
     *                                        Group::createImagePackage()
     *                                        threw.
     *
     * @return string JSON.
     */
    protected static function multicastSpeedSplitBody(
        MulticastSpeedSplitSuggested $e
    ) {
        $hosts = [];
        // One predicted line per bucket with a prediction (#2469). With two
        // or more buckets, each line starts with its storage group.
        $predicted = [];
        $many = count($e->getBuckets()) > 1;
        $minutes = function ($seconds) {
            return ceil($seconds / 60) . ' ' . _('min');
        };
        // Each host's switch and port (#2680). Only a user who can already
        // see that data, on the host tab (host.view) or on Network Topology
        // (settings.view), gets it here, as on the session page. One query,
        // for the hosts of every bucket.
        $topology = HostNetworkNeighbor::canViewLinks();
        $links = [];
        if ($topology) {
            $hostIDs = [];
            foreach ($e->getBuckets() as $bucket) {
                foreach ($bucket['hosts'] as $host) {
                    $hostIDs[] = (int)$host['id'];
                }
            }
            $links = HostNetworkNeighborManager::sessionLinks($hostIDs);
        }
        foreach ($e->getBuckets() as $bucket) {
            $times = $bucket['predicted'] ?? null;
            if (null !== $times) {
                $line = sprintf(
                    /* translators: %1$s, %2$s and %3$s are times, such as
                       "11 min" */
                    _('Predicted: hosts finish on average in %1$s instead of %2$s; the last host in %3$s.'),
                    $minutes($times['average']),
                    $minutes($times['one']),
                    $minutes($times['last'])
                );
                $predicted[] = $many
                    ? (string)$bucket['group'] . ': ' . $line
                    : $line;
            }
            foreach ($bucket['hosts'] as $host) {
                $entry = [
                    'id' => (int)$host['id'],
                    'name' => (string)$host['name'],
                    'group' => (string)$bucket['group'],
                    'rate' => null === $host['median']
                        ? _('no history')
                        : sprintf(
                            /* translators: %s is an imaging rate, such as
                               "6.00 GB" */
                            _('%s/min'),
                            Task::formatRate((float)$host['median'])
                        ),
                    'failing' => (bool)$host['failing'],
                    'slow' => (bool)$host['slow']
                ];
                if ($topology) {
                    $entry += HostNetworkNeighbor::linkFields(
                        $links[(int)$host['id']] ?? null
                    );
                }
                $hosts[] = $entry;
            }
        }
        return json_encode(
            [
                'error' => $e->getMessage(),
                'title' => _('Some hosts would slow the multicast down'),
                'speedSplit' => $hosts,
                // Several storage groups make several sessions already, so
                // the group column shows only then.
                'showGroup' => count($e->getBuckets()) > 1,
                'labels' => [
                    'heading' => $e->getMessage(),
                    'detail' => _('Hosts left on Slow get a session of their own, so they no longer hold up the rest. The rate is the median of each host\'s recent unicast deploys.'),
                    // A list of lines, shown under the detail line.
                    'predicted' => $predicted,
                    'host' => _('Host'),
                    'group' => _('Storage group'),
                    'rate' => _('Rate'),
                    'session' => _('Session'),
                    'standard' => _('Standard'),
                    'slow' => _('Slow'),
                    'failing' => _('failing disk'),
                    'keep' => _('Keep one session'),
                    'split' => _('Split')
                ] + ($topology ? [
                    'switch' => _('Switch'),
                    'port' => _('Port'),
                    'linkSpeed' => _('Link speed'),
                    'vlan' => _('VLAN')
                ] : [])
            ]
        );
    }

    /**
     * Builds the schedule-type form fields shared by the host/group deploy()
     * create-task forms: the always-present "Schedule Immediately" radio plus,
     * unless this is a debug or password-reset task, the "Schedule Later"
     * (single) and "Schedule Crontab Style" (cron) inputs.
     *
     * @param string $labelClass The label class used by the deploy form.
     * @param bool   $isdebug    Whether this is a debug-session task.
     * @param int    $type       The task type id (to suppress for resets).
     *
     * @return array The field fragment to fastmerge onto the form fields.
     */
    protected function scheduleTypeFields($labelClass, $isdebug, $type)
    {
        $fields = [
            self::makeLabel(
                $labelClass,
                'instant',
                _('Schedule Immediately')
            ) => self::makeInput(
                'instant',
                'scheduleType',
                '',
                'radio',
                'instant',
                'instant',
                false,
                false,
                -1,
                -1,
                ' checked'
            )
        ];
        if (!$isdebug
            && TaskType::PASSWORD_RESET != $type
        ) {
            // The form has a Debug Task box for an init tasking only (see
            // taskingOptionFields()). A rule must not name it otherwise: a
            // missing controller leaves a field shown and not required.
            $notDebug = (new TaskType($type))->isInitNeededTasking()
                ? ['checkdebug' => ['unchecked']]
                : [];
            $later = ['delayed' => ['checked']] + $notDebug;
            $cron = ['cron' => ['checked']] + $notDebug;
            // The five cron inputs share one row. The same rule on each hides
            // that whole row and requires all five.
            $cronInput = function ($class, $name, $placeholder, $id) use ($cron) {
                return self::makeInput(
                    'col-sm-2 ' . $class,
                    $name,
                    $placeholder,
                    'text',
                    $id,
                    '',
                    false,
                    false,
                    -1,
                    -1,
                    self::fieldWhen($cron, $cron)
                );
            };
            $fields = self::fastmerge(
                $fields,
                [
                    self::makeLabel(
                        $labelClass,
                        'delayed',
                        _('Schedule Later')
                    ) => self::makeInput(
                        '',
                        'scheduleType',
                        '',
                        'radio',
                        'delayed',
                        'single',
                        false,
                        false,
                        -1,
                        -1,
                        self::fieldWhen($notDebug)
                    ),
                    self::makeLabel(
                        $labelClass,
                        'delayedinput',
                        _('Start Time')
                    ) => self::makeInput(
                        'form-control',
                        'scheduleSingleTime',
                        // The POST reads this with viewerDate(), so seed it in
                        // the viewer's zone, not the storage zone. Machine
                        // format: the picker and the server both parse it.
                        self::toDisplay('now')->format('Y-m-d H:i:s'),
                        'text',
                        'delayedinput',
                        '',
                        false,
                        false,
                        -1,
                        -1,
                        self::fieldWhen($later, $later)
                    ),
                    self::makeLabel(
                        $labelClass,
                        'cron',
                        _('Schedule Crontab Style')
                    ) => self::makeInput(
                        '',
                        'scheduleType',
                        '',
                        'radio',
                        'cron',
                        'cron',
                        false,
                        false,
                        -1,
                        -1,
                        self::fieldWhen($notDebug)
                    ),
                    self::makeLabel(
                        $labelClass,
                        'cronMin',
                        _('Cron Entry')
                    ) => '<div class="fogcron"></div><br/>'
                    . $cronInput('cronmin', 'scheduleCronMin', _('min'), 'cronMin')
                    . $cronInput('cronhour', 'scheduleCronHour', _('hour'), 'cronHour')
                    . $cronInput('crondom', 'scheduleCronDOM', _('day'), 'cronDom')
                    . $cronInput('cronmonth', 'scheduleCronMonth', _('month'), 'cronMonth')
                    . $cronInput('crondow', 'scheduleCronDOW', _('weekday'), 'cronDow')
                ]
            );
        }
        return $fields;
    }

    /**
     * Site membership map for the per-object Site tab.
     *
     * node => [member route, object id field, manager class]. The
     * manager is spelled out rather than derived: ucfirst() on the route
     * yields Sitehostmember, not SiteHostMember, and getClass() would fail
     * to resolve it only at the moment somebody saves the tab.
     *
     * Kept here rather than read
     * from SiteScope: that map is table and column names for the boundary
     * queries, this one is route names for the ORM, and collapsing them
     * would tie a security lookup to a presentation detail.
     *
     * @var array
     */
    protected static $siteTabMap = [
        'host' => ['sitehostmember', 'hostID', 'SiteHostMemberManager'],
        'user' => ['siteusermember', 'userID', 'SiteUserMemberManager'],
        'group' => ['sitegroupmember', 'groupID', 'SiteGroupMemberManager'],
        'usergroup' => [
            'siteusergroupmember',
            'usergroupID',
            'SiteUserGroupMemberManager'
        ]
    ];
    /**
     * The site ids an object currently belongs to.
     *
     * @param string $node     the owning node
     * @param int    $objectID the object id
     *
     * @return array int site ids
     */
    protected static function siteIDsFor($node, $objectID)
    {
        if (!isset(self::$siteTabMap[$node]) || (int)$objectID < 1) {
            return [];
        }
        list($route, $field) = self::$siteTabMap[$node];
        return array_map(
            'intval',
            (array)Route::getIds(
                $route,
                [$field => (int)$objectID],
                'siteID'
            )
        );
    }
    /**
     * The Site field for a "Create New X" form, or nothing if this install
     * has no sites at all.
     *
     * Creating an object and then having to open it again to say where it
     * lives is the shape the site plugin had, and for a USER it is worse
     * than tedious: site scope is deny-all, so between the two steps the
     * account exists and sees nothing.
     *
     * The default differs by what the server is doing, and deliberately:
     *
     *   - no real site yet -- the catch-all is the only option there is, so
     *     it is preselected. This is the same answer User::save() reaches
     *     on its own for the paths with no form behind them; the field is
     *     here so the page agrees with what is about to happen rather than
     *     appearing to offer a choice it does not have.
     *   - real sites exist -- blank. Which site a new object belongs to is
     *     the admin's call at that point, and preselecting the catch-all
     *     would quietly grant every new account sight of everything.
     *   - a user who is limited to sites -- only the sites the post accepts
     *     are offered, and their only site is selected (#3414).
     *
     * Returns [] when there are no sites and no catch-all, which is the
     * pre-schema-333 window: rendering a select box out of a table that
     * may not exist yet would take the create page down with it.
     *
     * @param string $labelClass the form's label class
     *
     * @return array fields fragment to merge onto the create form
     */
    protected static function siteAddField($labelClass = 'col-sm-3 col-form-label')
    {
        if (SiteScope::catchAllID() < 1 && !SiteScope::sitesInUse()) {
            return [];
        }
        // A user who is in no site has nothing to choose (#3414).
        $note = Site::unsitedNote();
        if ('' !== $note) {
            return [
                self::makeLabel($labelClass, 'site', _('Site')) =>
                    '<p class="form-control-plaintext" id="site">' . \Initiator::e($note) . '</p>'
            ];
        }
        $mine = MulticastSession::limitedSites();
        $only = Site::onlySite();
        $siteID = (
            (int)filter_input(INPUT_POST, 'site') ?:
            (SiteScope::sitesInUse() ? $only : SiteScope::catchAllID())
        );
        return [
            self::makeLabel(
                $labelClass,
                'site',
                _('Site')
            ) => (new SiteManager())->buildSelectBox(
                $siteID,
                'site',
                'name',
                // An empty filter means every site, so 0 stands for none.
                null === $mine ? '' : (Site::manageable($mine) ?: [0]),
                false,
                'id',
                '',
                count((array)$mine) > 1 ? ' required' : ''
            )
        ];
    }
    /**
     * Renders the Site tab shared by the host, user, group and usergroup
     * edit pages.
     *
     * A single dropdown, as the site plugin had it: an object sits at one
     * site, and that is the shape admins already know.
     *
     * The membership tables are many-to-many though, and the site page's
     * association grids can genuinely put one object in several sites --
     * at which point saving this tab replaces all of them with the one
     * selected. That is the plugin's behavior and it is kept, but it is
     * no longer SILENT: when an object is in more than one site the tab
     * says so and names them, so the replacement is a choice rather than a
     * surprise. Losing a membership with no message is the failure worth
     * spending markup on.
     *
     * @param string $node the owning node (host|user|group|usergroup)
     * @param object $obj  the owning object
     *
     * @return void
     */
    protected function renderSiteTab($node, $obj)
    {
        $objectID = (int)$obj->get('id');
        $current = self::siteIDsFor($node, $objectID);
        $siteID = (
            (int)filter_input(INPUT_POST, 'site') ?:
            (int)reset($current)
        );

        // siteTabPost() refuses every choice when it refuses one of the sites
        // the object is in now.
        $mayChange = Site::mayChangeSitesOf($current);
        // Only the sites that the post accepts. buildSelectBox() adds the
        // selected one. An empty filter means every site, so 0 stands for none.
        $offered = Site::manageable((array)Route::getIds('site')) ?: [0];

        // The select writes the site membership, not a column of this object,
        // so it opts out (#2748).
        $fields = [
            self::makeLabel(
                'col-sm-3 col-form-label',
                'site',
                _('Site')
            ) => (new SiteManager())->buildSelectBox(
                $siteID,
                'site',
                'name',
                $offered,
                false,
                'id',
                '',
                self::fogNoField() . ($mayChange ? '' : ' disabled')
            )
        ];

        $buttons = self::makeButton(
            'site-send',
            _('Update'),
            'btn btn-primary float-end' . ($mayChange ? '' : ' d-none')
        );
        // Create-and-associate, same button and modal the grid tabs get.
        // Added before the *_FIELDS event so a listener still sees it, and
        // right after Update so Update stays the rightmost (primary) one.
        // Only an unrestricted user may put the object in a site made here:
        // nobody else belongs to it yet.
        $createModal = Authorization::isUnrestricted()
            ? self::renderAssocCreate(
                $node . '-site',
                'site',
                $buttons,
                $objectID
            )
            : '';

        self::$HookManager->processEvent(
            strtoupper($node) . '_SITE_FIELDS',
            [
                'fields' => &$fields,
                'buttons' => &$buttons,
                'obj' => &$obj
            ]
        );
        $rendered = self::formFields($fields);
        unset($fields);

        echo self::makeFormTag(
            '',
            $node . '-site-form',
            self::makeTabUpdateURL($node . '-site', $objectID),
            'post',
            'application/x-www-form-urlencoded',
            true
        );
        echo '<div class="card">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Site');
        echo '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        if (count($current) > 1) {
            $names = [];
            foreach ($current as $sid) {
                $site = new Site($sid);
                if ($site->isValid()) {
                    $names[] = $site->get('name');
                }
            }
            echo '<div class="alert alert-warning">'
                . sprintf(
                    _(
                        'This is currently in %d sites (%s). Saving here '
                        . 'replaces them all with the single site selected '
                        . 'below. Use the site\'s own page to keep more '
                        . 'than one.'
                    ),
                    count($current),
                    \Initiator::e(implode(', ', $names))
                )
                . '</div>';
        }
        echo $rendered;
        echo '</div>';
        echo '<div class="card-footer">';
        echo $buttons;
        echo '</div>';
        echo '</div>';
        echo '</form>';
        // Outside the form, deliberately: the modal holds a fetched create
        // form, and a <form> inside another <form> is invalid markup -- the
        // browser drops the inner one and the create posts nothing.
        echo $createModal;
    }
    /**
     * The window picker every report shares.
     *
     * A GET FORM, and the range is part of the URL on purpose: a report
     * someone is going to paste into a ticket has to survive being pasted,
     * and a range held only in JS state does not. That is ADR 0030
     * decision 1.
     *
     * IT CANNOT RELY ON THE BROWSER'S OWN SUBMIT. `disableFormDefaults()`
     * in fog.common.js binds submit -> preventDefault on EVERY form on the
     * page, so the native GET never runs and clicking Show does nothing at
     * all -- no error, no request, no change. The form is marked
     * `data-report-window` and fog.report.panels.js navigates on submit.
     * The first cut of this helper shipped without that and the control
     * was inert on every report.
     *
     * `step="1"` IS LOAD-BEARING, not decoration. A datetime-local input
     * defaults to step=60, which makes any value carrying a non-zero
     * SECONDS component fail HTML5 constraint validation -- and an invalid
     * form fires no submit event at all, so the button is simply dead. The
     * default window ends at "now", so the emitted value carries the
     * current second and the control was born invalid on 59 page loads out
     * of 60. That is what "I change the date and click Show and nothing
     * happens" was: no request, no error, no console message.
     *
     * The alternative was truncating the displayed value to the minute,
     * which was rejected: the URL is the source of truth and is meant to be
     * pasted, so a control showing a different range from the one in effect
     * breaks the thing the range is in the URL FOR -- and truncating the
     * end bound would silently drop up to 59 seconds of events.
     *
     * EVERY PARAMETER THAT ADDRESSES THE PAGE IS A HIDDEN FIELD, because a
     * GET submit REPLACES the query string rather than merging into it.
     * `f` IS the report -- the menu is built from the file names in
     * lib/reports, so it is the only thing telling index.php which class to
     * load -- and `sub` is what distinguishes the report from the report
     * index. Dropping either lands on Report Management, which reads as the
     * form having wiped the page.
     *
     * @param string $slug  id prefix for the form and its fields
     * @param string $start current lower bound, FOG's clock, 'Y-m-d H:i:s'
     * @param string $end   current upper bound, FOG's clock, 'Y-m-d H:i:s'
     * @param string $extra already-escaped markup for report-specific
     *                      controls, dropped in before the submit button
     *
     * @return string
     */
    public static function renderReportWindow(
        $slug,
        $start,
        $end,
        $extra = ''
    ) {
        ob_start();
        printf(
            '<form method="get" action="../management/index.php" '
            . 'class="row g-3 mb-3" id="%s-form" data-report-window="1">'
            . '<input type="hidden" name="node" value="report">'
            . '<input type="hidden" name="sub" value="file">'
            . '<input type="hidden" name="f" value="%s">',
            \Initiator::e($slug),
            \Initiator::e((string) filter_input(INPUT_GET, 'f'))
        );
        foreach (['start' => _('From'), 'end' => _('To')] as $key => $label) {
            echo '<div class="col-md-3">';
            echo self::makeLabel(
                'col-form-label',
                $slug . '-' . $key,
                $label
            );
            printf(
                '<input type="datetime-local" class="form-control" '
                . 'step="1" id="%s-%s" name="%s" value="%s">',
                \Initiator::e($slug),
                \Initiator::e($key),
                \Initiator::e($key),
                // In the zone of the viewer, because ReportWindow reads it
                // back in that zone.
                // datetime-local wants the ISO 'T' separator; a space-
                // separated value is simply ignored by the control, which
                // then renders blank and posts nothing.
                \Initiator::e(
                    self::toDisplay('start' === $key ? $start : $end)
                        ->format('Y-m-d\TH:i:s')
                )
            );
            echo '</div>';
        }
        echo $extra;
        echo '<div class="col-md-2 d-flex align-items-end">';
        echo self::makeButton(
            $slug . '-go',
            _('Show'),
            'btn btn-primary float-end',
            'type="submit"'
        );
        echo '</div>';
        echo '</form>';

        return ob_get_clean();
    }
    /**
     * The banner an ADR 0030 report shows when its rows hit the cap.
     *
     * EVERY NUMBER ON THESE PAGES IS COMPUTED OFF THE CAPPED SET, so a
     * silent cap makes the tiles quietly wrong for exactly the busy fleets
     * that most need them right -- and, since the CSV export is the same
     * fold, hands out a file that looks complete and is not.
     *
     * Shared rather than written per report. The imaging and snapin reports
     * each had their own copy of this sentence and the other four had none,
     * which is how "some reports warn you" became a thing that was true.
     *
     * The wording carries no noun, deliberately. "%s runs" would have to be
     * built at runtime to say "hosts" on the fleet report, and a msgid
     * assembled at runtime never matches the literal xgettext extracted --
     * so it would silently stop translating. "Rows" is what every one of
     * them shows.
     *
     * @param bool $truncated whether the source hit its cap
     * @param int  $max       the cap that was hit
     *
     * @return string the alert markup, or '' when nothing was cut
     */
    public static function renderReportCap($truncated, $max)
    {
        if (!$truncated) {
            return '';
        }

        return sprintf(
            '<div class="alert alert-warning">%s</div>',
            \Initiator::e(
                sprintf(
                    _(
                        'More than %s rows match this range. Everything '
                        . 'below covers the first %s only -- narrow the '
                        . 'dates for exact figures.'
                    ),
                    number_format((int) $max),
                    number_format((int) $max)
                )
            )
        );
    }
    /**
     * A list whose rows the server prints, as a standard FOG table.
     *
     * fogStartLists() in fog.common.js starts it, so the page needs no script
     * of its own. From outside a page, call it as FOGPage::listTable().
     *
     * DataTables reads data-order and data-search from the first row only. A
     * column that needs one carries it in every cell.
     *
     * @param string $id      the ID of the table: the saved layout of the user
     *                        belongs to it
     * @param array  $headers the plain texts of the headings
     * @param string $rows    the <tr> markup, escaped by the caller
     * @param bool   $select  true: a click on a row selects it, for the buttons
     *                        of the actionBox() directly after the table. The
     *                        data of a row is in dataAttributes() on its <tr>.
     *
     * @return string
     */
    public static function listTable($id, array $headers, $rows, bool $select = false)
    {
        return '<table id="' . \Initiator::e($id)
            . '" class="display table table-bordered table-striped"'
            . ' data-fog-list' . ($select ? ' data-fog-select' : '') . '><thead><tr><th>'
            . implode('</th><th>', array_map(['Initiator', 'e'], $headers))
            . '</th></tr></thead><tbody>' . $rows . '</tbody></table>';
    }
    /**
     * The number and the unit of a minimum of free space.
     *
     * @param string $prefix The start of the IDs and the names.
     *
     * @return string
     */
    protected static function minFreeInput(string $prefix): string
    {
        $options = '';
        foreach (array_keys(StoragePools::UNITS) as $unit) {
            $options .= '<option value="' . $unit . '">' . $unit . '</option>';
        }
        // Not type="number": a browser gives '' for a text that is no number,
        // and '' is no minimum.
        return '<div class="input-group">'
            . self::makeInput(
                'form-control',
                $prefix . 'minfree',
                '',
                'text',
                $prefix . 'minfree',
                '',
                false,
                false,
                -1,
                -1,
                'inputmode="decimal"' . self::fogNoField()
            )
            . '<select class="form-select" id="' . $prefix . 'unit" name="' . $prefix . 'unit" aria-label="'
            . \Initiator::e(_('Unit')) . '"' . self::fogNoField() . '>' . $options . '</select>'
            . '</div><div class="form-text">'
            . _('With less free space than this, FOG refuses new captures and copies. Empty is no minimum. The units go in steps of 1024, so 50 GB here is 50 GiB in the table.')
            . '</div>';
    }
    /**
     * What the script puts in minFreeInput(). It posts them only when the user
     * changes them, so the rounding changes no minimum.
     *
     * @param int $bytes The minimum, 0 for none.
     *
     * @return array{minFree: string, unit: string}
     */
    protected static function minFreeFields(int $bytes): array
    {
        $unit = $bytes < StoragePools::UNITS['TB'] ? 'GB' : 'TB';
        return [
            'minFree' => $bytes < 1 ? '' : (string)round($bytes / StoragePools::UNITS[$unit], 3),
            'unit' => $unit
        ];
    }
    /**
     * The texts of the one message that $.postForRows() shows at the end, for
     * the button that starts it.
     *
     * @param string $title the title
     * @param string $done  what worked, with %d for the number of rows
     *
     * @return string the data- attributes, escaped
     */
    protected static function runTexts(string $title, string $done): string
    {
        return self::dataAttributes([
            'run-title' => $title,
            'run-done' => $done,
            'no-answer' => _('The server gave no answer.')
        ]);
    }
    /**
     * A row of headline numbers.
     *
     * CARDS, NOT AdminLTE's `small-box`. small-box paints a near-white
     * `bg-light` behind its own text; under the dark theme the text turns
     * light and the number becomes invisible against it. The outline card
     * takes the theme's own surface color, so it works in both. Lifted
     * from ImageManagement::_archStat(), which found this the hard way.
     *
     * @param array $tiles ordered list of ['value' =>, 'label' =>,
     *                     'warn' => bool]. `warn` paints the card red when
     *                     the value is above zero -- for counts that are
     *                     bad news rather than progress. An optional `id`
     *                     is set (escaped) on the value's <h3>, so a live
     *                     page can update the number from script. A tile
     *                     with no `id` renders exactly as before. An optional
     *                     `href` (escaped here) makes the whole card a link:
     *                     the label is the link, and stretched-link spreads
     *                     its click area over the card.
     * @param int   $cols bootstrap columns each tile occupies at md and up
     *
     * @return string
     */
    public static function renderStatTiles(array $tiles, $cols = 3)
    {
        ob_start();
        // row-gap-3: the tiles that wrap to a second row keep the gap of the cards.
        echo '<div class="row row-gap-3">';
        foreach ($tiles as $tile) {
            $value = $tile['value'] ?? 0;
            $warn = !empty($tile['warn']) && (float)$value > 0;
            // Empty when no id was given, so the markup of every existing
            // caller is byte-identical.
            $idAttr = (isset($tile['id']) && '' !== (string)$tile['id'])
                ? ' id="' . \Initiator::e((string)$tile['id']) . '"'
                : '';
            $label = \Initiator::e((string)($tile['label'] ?? ''));
            if (isset($tile['href']) && '' !== (string)$tile['href']) {
                $label = sprintf(
                    '<a class="stretched-link" href="%s">%s</a>',
                    \Initiator::e((string)$tile['href']),
                    $label
                );
            }
            printf(
                '<div class="col-sm-6 col-md-%d">'
                . '<div class="card %s card-outline">'
                . '<div class="card-body text-center">'
                . '<h3 class="mb-0"%s>%s</h3>'
                . '<p class="mb-0 text-muted">%s</p>'
                . '</div></div></div>',
                (int)$cols,
                $warn ? 'card-danger' : 'card-primary',
                $idAttr,
                // Formatted, not cast: a fleet report counting tens of
                // thousands of runs is unreadable as a bare integer, and
                // number_format is locale-independent here by design --
                // the grid below it is not localized either.
                //
                // One decimal place only when the value has one. A rate
                // tile is a genuine fraction -- three runs across a month
                // is 0.1 a day -- and number_format's default of zero
                // decimals rounds that to "0", which reads as "no imaging
                // happened" directly beside a tile saying three runs did.
                \Initiator::e(
                    is_numeric($value)
                        ? number_format(
                            (float)$value,
                            (float)$value == (int)(float)$value ? 0 : 1
                        )
                        : (string)$value
                ),
                $label
            );
        }
        echo '</div>';

        return ob_get_clean();
    }
    /**
     * An Overview page's imaging runs per day and kind, for the stacked chart.
     *
     * The window is the viewer's last OVERVIEW_CHART_DAYS days, as
     * DashboardPage::get30day() takes them. The runs come from ImagingStats,
     * which owns the definition of a run. Used by the Images, Storage Group
     * and Storage Node Overviews.
     *
     * @param string|null $hostWhere Authorization::scopedObjectWhere('host',
     *                               '`taskLog`.`logHostID`'); null is none.
     * @param string|null $imageName Only this image's runs, with $imageID.
     * @param int|null    $imageID   The image's id; see
     *                               ImagingStats::runsPerDayByKind().
     * @param array|null  $storage   ['group' => id] or ['node' => id] for one
     *                               storage group's or node's runs; see
     *                               ImagingStats::runsPerDayByKind().
     *
     * @return array List of [key, label, total, data] where data is
     *               [[date, count], ...].
     */
    public static function overviewImagingKinds(
        $hostWhere = null,
        $imageName = null,
        $imageID = null,
        $storage = null
    ) {
        $end = self::toDisplay('now')->setTime(23, 59, 59);
        $start = self::toDisplay('now')
            ->setTime(0, 0, 0)
            ->modify('-' . (self::OVERVIEW_CHART_DAYS - 1) . ' days');
        $labels = [
            'deploy' => _('Deploy'),
            'capture' => _('Capture'),
            'multicast' => _('Multicast'),
            'other' => _('Other')
        ];
        $kinds = [];
        foreach (
            ImagingStats::runsPerDayByKind(
                $start,
                $end,
                $imageName,
                $imageID,
                $hostWhere,
                $storage
            ) as $kind => $series
        ) {
            $points = [];
            $total = 0;
            foreach ($series as $point) {
                $points[] = [$point['date'], (int)$point['count']];
                $total += (int)$point['count'];
            }
            $kinds[] = [
                'key' => $kind,
                'label' => $labels[$kind] ?? $kind,
                'total' => $total,
                'data' => $points
            ];
        }
        return $kinds;
    }
    /**
     * The list-left, pane-right shell of an Overview page.
     *
     * Groups -> Overview and Images -> Overview used to carry a copy each.
     * The shell holds the search box, the list, the "showing the first N"
     * line and the empty pane. fog.overview.js ($.fogOverview) fills the list
     * and the pane. It reads the node, the list sub, the JSON keys, the
     * selected id and the text from the data-* attributes of the root div.
     * The element ids are `<slug>-overview`, `-search`, `-list`, `-more`,
     * `-pane` and `-empty`.
     *
     * @param array $o slug (id prefix, e.g. 'images'), node ('image'),
     *                 listSub ('getOverviewImages'), itemsKey ('images'),
     *                 badgeKey ('hosts'), selected (int, 0 for none),
     *                 listTitle, searchLabel, emptyText (already
     *                 translated), i18n (noItems, more, loadFail; already
     *                 translated)
     *                 Optional: idParam (the query parameter that carries the
     *                 selected item, default 'id'; written to data-id-param
     *                 only when given), defaultKind (the kind of a selected
     *                 item when the URL has an id but no kind; written to
     *                 data-default-kind only when given) and filters (a list of
     *                 ['name' =>, 'label' =>, 'options' => [[id, name] or
     *                 [id, name, ['group' => 5]], ...]]). Each filter is a
     *                 select above the search box, with _('All') (0) first.
     *                 The third option element becomes data-* attributes.
     *
     * @return string
     */
    public static function renderOverviewShell(array $o)
    {
        $slug = \Initiator::e((string)$o['slug']);
        $searchLabel = \Initiator::e((string)$o['searchLabel']);
        $idParam = isset($o['idParam'])
            ? ' data-id-param="' . \Initiator::e((string)$o['idParam']) . '"'
            : '';
        $defaultKind = isset($o['defaultKind'])
            ? ' data-default-kind="'
                . \Initiator::e((string)$o['defaultKind']) . '"'
            : '';
        ob_start();
        echo '<div id="' . $slug . '-overview"'
            . ' data-node="' . \Initiator::e((string)$o['node']) . '"'
            . ' data-list-sub="' . \Initiator::e((string)$o['listSub']) . '"'
            . ' data-items-key="' . \Initiator::e((string)$o['itemsKey']) . '"'
            . ' data-badge-key="' . \Initiator::e((string)$o['badgeKey']) . '"'
            . $idParam
            . $defaultKind
            . ' data-selected="' . (int)$o['selected']
            . '" data-i18n="'
            . \Initiator::e((string)json_encode($o['i18n'])) . '">';
        echo '<div class="row row-gap-3">';
        // The list.
        echo '<div class="col-lg-3">';
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">'
            . \Initiator::e((string)$o['listTitle']) . '</h4>';
        echo '</div>';
        echo '<div class="card-body p-2">';
        // Optional filter selects. fog.overview.js sends each one's value
        // under its data-filter-name with every list and pane request.
        foreach ((array)($o['filters'] ?? []) as $filter) {
            $name = \Initiator::e((string)$filter['name']);
            $label = \Initiator::e((string)$filter['label']);
            // A visible label: every filter's first option reads "All", so
            // without it two selects look the same.
            echo '<label class="form-label small text-muted mb-0" for="'
                . $slug . '-overview-filter-' . $name . '">' . $label
                . '</label>';
            echo '<select class="form-select form-select-sm mb-2" '
                . 'id="' . $slug . '-overview-filter-' . $name . '" '
                . 'data-filter-name="' . $name . '" aria-label="'
                . $label . '">';
            echo '<option value="0">' . \Initiator::e(_('All')) . '</option>';
            foreach ((array)$filter['options'] as $opt) {
                $extra = '';
                foreach ((array)($opt[2] ?? []) as $key => $val) {
                    // An attribute name is restricted to [a-z0-9-].
                    $key = preg_replace('/[^a-z0-9-]/', '', strtolower((string)$key));
                    if ('' === $key) {
                        continue;
                    }
                    $extra .= ' data-' . $key . '="'
                        . \Initiator::e((string)$val) . '"';
                }
                echo '<option value="' . (int)$opt[0] . '"' . $extra . '>'
                    . \Initiator::e((string)$opt[1]) . '</option>';
            }
            echo '</select>';
        }
        echo '<input type="search" class="form-control form-control-sm mb-2" '
            . 'id="' . $slug . '-overview-search" placeholder="'
            . $searchLabel . '" aria-label="'
            . $searchLabel . '">';
        // The list scrolls inside the card. It can hold up to 200 items, and
        // without a height cap the card ran far below the pane. The
        // position-relative makes each item's offsetTop relative to the
        // list, so fog.overview.js can scroll the selected item into view.
        echo '<div class="list-group list-group-flush position-relative" id="'
            . $slug . '-overview-list" style="max-height: 65vh; '
            . 'overflow-y: auto;"></div>';
        echo '<p class="small text-muted mb-0 mt-2" id="'
            . $slug . '-overview-more"></p>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
        // The selected item's summary, fetched from the page's overviewPane().
        echo '<div class="col-lg-9" id="' . $slug . '-overview-pane">';
        echo '<p class="text-muted" id="' . $slug . '-overview-empty">'
            . \Initiator::e((string)$o['emptyText']) . '</p>';
        echo '</div>';
        echo '</div>';
        echo '</div>';

        return ob_get_clean();
    }
    /**
     * The buttons that post to sub=itemswitch (#3843).
     *
     * $.itemSwitch() of fog.common.js reads the field, the value and the
     * question from each button, so the text is translated here.
     *
     * A list draws one split button for each field, off until a row is
     * selected: Enable with Disable in its menu, and Replicate on with Replicate
     * off in its menu. An Overview gives
     * the current values and gets one visible button for each field: the one
     * that changes it. $.itemSwitchState() swaps the two after a refresh.
     *
     * @param string     $offText More text for the question before Disable.
     * @param array|null $current null for a list, or field => current value.
     *                            A field that is not in it gets no button.
     * @param string     $node    The page that the buttons post to, for a page
     *                            that shows the items of several pages. Each
     *                            node gets its own IDs. Empty: this page.
     *
     * @return string
     */
    protected static function itemSwitchButtons($offText = '', $current = null, $node = '')
    {
        $question = _('No new copy starts. A copy that runs now can continue to its end. The files on the storage nodes stay.');
        $html = '';
        $main = [];
        foreach (
            [
                ['isEnabled', 1, _('Enable'), ''],
                ['isEnabled', 0, _('Disable'), trim($question . ' ' . $offText)],
                ['toReplicate', 1, _('Replicate on'), ''],
                ['toReplicate', 0, _('Replicate off'), $question]
            ] as list($field, $value, $label, $confirm)
        ) {
            if (null !== $current && !isset($current[$field])) {
                continue;
            }
            $id = ('' === $node ? '' : $node . '-') . 'itemswitch-' . $field . '-' . $value;
            $props = 'data-field="' . $field . '" data-value="' . $value . '"'
                . ('' === $node ? '' : ' data-node="' . $node . '"')
                . ('' === $confirm ? '' : ' data-confirm="' . \Initiator::e($confirm) . '"');
            if (null !== $current) {
                $hidden = $value === (int)$current[$field];
                $html .= self::makeButton(
                    $id,
                    $label,
                    'btn btn-secondary float-start item-switch' . ($hidden ? ' d-none' : ''),
                    'type="button" ' . $props
                );
                continue;
            }
            // The first value of a field is the button, the second its menu.
            if (1 === $value) {
                $main = [$id, $label, $props];
                continue;
            }
            $html .= self::makeSplitButton(
                $main[0],
                $main[1],
                [['id' => $id, 'text' => $label, 'props' => $props, 'class' => 'item-switch']],
                'left',
                'secondary',
                $main[2] . ' disabled',
                'disabled',
                'item-switch'
            );
        }
        return $html;
    }
    /**
     * One chart, with its data alongside it.
     *
     * THE SERIES IS EMBEDDED, NOT FETCHED. The dashboard's charts poll
     * because their subject is live; a report's window is fixed and already
     * in the URL, so a second round trip would re-run the same aggregation
     * to draw the same picture. Embedding it also means the chart and the
     * grid beneath it are rendered from one request and cannot disagree.
     *
     * A `type="application/json"` block rather than an inline assignment:
     * the browser does not execute it, so nothing here can become script
     * however the values are shaped, and JSON_HEX_TAG closes the one way a
     * string could end the block early.
     *
     * @param string $id     unique element id for this panel
     * @param string $title  translated card title
     * @param array  $chart  ['type' =>, 'labels' => [], 'series' => [
     *                       ['label' =>, 'data' => []] ]]. With `links` in a
     *                       series and `url` beside it, a part is a link to
     *                       url + its link; '' is no link. Two series with
     *                       `links` also need `lineFormat`, such as
     *                       '%1$s, %2$s': the series, then the label.
     * @param int    $cols   bootstrap columns at md and up
     * @param int    $height chart height in pixels
     *
     * @return string
     */
    public static function renderChartPanel(
        $id,
        $title,
        array $chart,
        $cols = 6,
        $height = 260
    ) {
        ob_start();
        printf(
            '<div class="col-md-%d">'
            . '<div class="card card-primary card-outline">'
            . '<div class="card-header"><h3 class="card-title">%s</h3></div>'
            . '<div class="card-body">'
            . '<div class="fog-report-chart" id="%s" '
            . 'data-chart-height="%d"></div>'
            . '<script type="application/json" id="%s-data">%s</script>'
            . '</div></div></div>',
            (int)$cols,
            \Initiator::e((string)$title),
            \Initiator::e((string)$id),
            (int)$height,
            \Initiator::e((string)$id),
            json_encode($chart, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS
                | JSON_HEX_QUOT)
        );

        return ob_get_clean();
    }
}
