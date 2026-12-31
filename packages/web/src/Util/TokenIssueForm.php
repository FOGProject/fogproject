<?php
/**
 * The access fields of the two API token issue forms.
 *
 * PHP version 7.4+
 *
 * @category TokenIssueForm
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Auth\Identity;
use FOG\Base\FOGBase;
use FOG\Base\FOGPage;
use FOG\Items\APIToken;

/**
 * The access mode, the scope list and the expiry date of a new API token
 * (ADR 0052).
 *
 * Two pages issue a token: the API tab of the user edit page
 * (UserManagement::issueAPIToken()) and the API Tokens pane of FOG
 * Configuration (FOGConfigurationPage::issueAPITokenForPost()). Both draw the
 * same three controls, read the same three POST fields, and map the same
 * refusals of APIToken::generate() to the same sentences. They share this
 * class so the two forms cannot drift apart.
 *
 * The scope list offers every string in Authorization::registry(). It does
 * not try to guess what the owner holds: generate() decides that on the
 * server, and answers SCOPE_NOT_HELD.
 *
 * @category TokenIssueForm
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class TokenIssueForm
{
    /**
     * The access modes, as the form posts them.
     *
     * @var string
     */
    const MODE_FULL = 'full';
    const MODE_READONLY = 'readonly';
    const MODE_CUSTOM = 'custom';
    /**
     * The actions with a column of their own in a permission grid. Every
     * other action is a labeled box in the column Other.
     *
     * @var array
     */
    const COLUMNS = ['view', 'create', 'edit', 'delete', 'task'];

    /**
     * Every permission string the Custom list offers.
     *
     * '*', then each 'node.*' and each 'node.action' of the registry, sorted.
     *
     * @return array
     */
    public static function scopeChoices()
    {
        $out = ['*'];
        foreach (Authorization::registry() as $node => $actions) {
            $out[] = $node . '.*';
            foreach ((array)$actions as $action) {
                $out[] = $node . '.' . $action;
            }
        }
        $out = array_values(array_unique($out));
        sort($out, SORT_STRING);
        return $out;
    }

    /**
     * The permission strings an OAuth client may hold (ADR 0054 D3).
     *
     * scopeChoices() without '*' and without the credential-management nodes
     * a client may never hold.
     *
     * @return array
     */
    public static function clientScopeChoices()
    {
        return array_values(
            array_filter(
                self::scopeChoices(),
                static function ($scope) {
                    return !APIToken::isScopeExcluded($scope);
                }
            )
        );
    }

    /**
     * The name of a permission area, with what it grants small below it.
     *
     * For this grid and for the Permissions tab of a role.
     *
     * @param string $node the registry node
     *
     * @return string
     */
    public static function areaName($node)
    {
        $help = Authorization::permNodeHelp()[$node] ?? '';
        return \Initiator::e(
            Authorization::permNodeLabels()[$node] ?? FOGPage::menuTitles()[$node] ?? ucfirst($node)
        )
            . ('' === $help ? '' : '<small class="text-muted d-block">' . \Initiator::e($help) . '</small>');
    }

    /**
     * The permission grid of a Custom list: area rows by action columns, as
     * in the role editor, with an All column first (the row's 'node.*').
     *
     * Every cell is a checkbox whose value is the raw scope and whose name
     * is $inputName, so the handlers read the same array as before. A row's
     * cells are disabled under its All box, and the grid under the '*' box,
     * by the rule on each box (fog.conditional.fields.js). The page JS
     * ($.scopeMatrix change handler in fog.common.js) ticks a row's cells with
     * its All box.
     * The columns are Area, All, View, Create, Edit, Delete, Task and Other.
     * Other holds the rest of a row's actions as labeled checkboxes. The Task
     * types row has the All cell and one Other box per task type.
     * A cell not in $grantable is disabled and muted. That is display only;
     * the server checks stay the authority.
     *
     * @param string $idPrefix  Id of the wrapper, and prefix of every box id.
     * @param string $inputName The checkbox name, such as 'newtokenscopes[]'.
     * @param array  $choices   The scopes the grid offers. A node has a row
     *                          when its 'node.*' is offered. '*' adds the
     *                          Administrator box above the grid.
     * @param array  $grantable The scopes that may be ticked.
     *
     * @return string
     */
    public static function scopeMatrix(
        $idPrefix,
        $inputName,
        array $choices,
        array $grantable
    ) {
        $offered = array_flip($choices);
        $can = array_flip($grantable);
        $actionLabels = Authorization::permActionLabels();
        $registry = Authorization::registry();
        // The task type actions are ttIDs: they go in the Other cell of
        // their own row, under the task type's name.
        $typeIDs = array_map('strval', (array)($registry['tasktype'] ?? []));
        $typeNames = Authorization::taskTypeNames();
        unset($registry['tasktype']);
        $columns = self::COLUMNS;
        $rows = [];
        foreach ($registry as $node => $nodeActions) {
            if (isset($offered[$node . '.*'])) {
                $rows[$node] = array_map('strval', (array)$nodeActions);
            }
        }
        $box = static function (
            $scope,
            $id,
            $class,
            array $enable = []
        ) use (
            $can,
            $inputName
        ) {
            $locked = !isset($can[$scope]);
            return '<input type="checkbox" class="form-check-input '
                . $class . ($locked ? ' text-muted' : '') . '" name="'
                . \Initiator::e($inputName) . '" id="' . \Initiator::e($id)
                . '" value="' . \Initiator::e($scope) . '"'
                . ($locked ? ' disabled data-locked="1"' : '')
                . FOGPage::fieldWhen([], [], $enable) . '/>';
        };
        // The Administrator box covers the whole grid, and a row's All box
        // covers its other cells: a covered cell is disabled, so it does not
        // post. A grid with no Administrator box must not name one.
        $admin = isset($offered['*'])
            ? [$idPrefix . '-admin' => 'unchecked']
            : [];
        $inRow = static function ($node) use ($admin, $idPrefix) {
            return $admin + [$idPrefix . '-' . $node . '-all' => 'unchecked'];
        };
        $html = '<div class="scope-matrix-wrap" id="'
            . \Initiator::e($idPrefix) . '">';
        if (isset($offered['*'])) {
            $html .= '<div class="form-check mb-2">'
                . $box('*', $idPrefix . '-admin', 'scope-admin')
                . '<label class="form-check-label" for="'
                . \Initiator::e($idPrefix . '-admin') . '">'
                . \Initiator::e(_('Administrator (everything)'))
                . '</label></div>';
        }
        // One labeled box for the Other cell.
        $inline = static function ($scope, $id, $label, array $enable) use ($box, $can) {
            return '<div class="form-check form-check-inline">'
                . $box($scope, $id, 'scope-box', $enable)
                . '<label class="form-check-label'
                . (isset($can[$scope]) ? '' : ' text-muted') . '" for="'
                . \Initiator::e($id) . '">' . \Initiator::e($label)
                . '</label></div>';
        };
        $html .= '<div class="table-responsive">'
            . '<table class="table table-sm table-striped align-middle">'
            . '<thead><tr><th style="min-width: 14rem">'
            . \Initiator::e(_('Area')) . '</th>'
            . '<th class="text-center">' . \Initiator::e(_('All')) . '</th>';
        foreach ($columns as $action) {
            $html .= '<th class="text-center">'
                . \Initiator::e($actionLabels[$action] ?? ucfirst($action))
                . '</th>';
        }
        $html .= '<th>' . \Initiator::e(_('Other')) . '</th>'
            . '</tr></thead><tbody>';
        foreach ($rows as $node => $nodeActions) {
            $html .= '<tr><td>'
                . self::areaName($node)
                . '</td><td class="text-center">'
                . $box($node . '.*', $idPrefix . '-' . $node . '-all', 'scope-all scope-box', $admin)
                . '</td>';
            foreach ($columns as $action) {
                $html .= '<td class="text-center">';
                if (in_array($action, $nodeActions, true)
                    && isset($offered[$node . '.' . $action])
                ) {
                    $html .= $box(
                        $node . '.' . $action,
                        $idPrefix . '-' . $node . '-' . $action,
                        'scope-box',
                        $inRow($node)
                    );
                }
                $html .= '</td>';
            }
            $html .= '<td>';
            foreach ($nodeActions as $action) {
                if (!in_array($action, $columns, true)
                    && isset($offered[$node . '.' . $action])
                ) {
                    $html .= $inline(
                        $node . '.' . $action,
                        $idPrefix . '-' . $node . '-' . $action,
                        $actionLabels[$action] ?? ucfirst($action),
                        $inRow($node)
                    );
                }
            }
            $html .= '</td></tr>';
        }
        if (isset($offered['tasktype.*'])) {
            $html .= '<tr><td>' . \Initiator::e(_('Task types'))
                . '</td><td class="text-center">'
                . $box('tasktype.*', $idPrefix . '-tasktype-all', 'scope-all scope-box', $admin)
                . '</td>'
                . str_repeat('<td></td>', count($columns))
                . '<td>';
            foreach ($typeIDs as $id) {
                if (isset($offered['tasktype.' . $id])) {
                    $html .= $inline(
                        'tasktype.' . $id,
                        $idPrefix . '-tasktype-' . $id,
                        $typeNames[(int)$id] ?? ('#' . $id),
                        $inRow('tasktype')
                    );
                }
            }
            $html .= '</td></tr>';
        }
        return $html . '</tbody></table></div></div>';
    }

    /**
     * The scope list of a new OAuth client for the posted access mode.
     *
     * 'full' is every permission the owner and the issuer both hold that a
     * client may have. 'readonly' is the view permissions among them.
     * 'custom' is the picked list, unchanged. An empty mode reads as custom,
     * so a caller that posts only the list still works. The list then goes
     * through OAuthClient::create(), which keeps every refusal (ADR 0054 D3).
     *
     * @param int      $ownerID  The client's bound user.
     * @param string   $mode     full, readonly or custom.
     * @param array    $picked   The Custom selection.
     * @param int|null $issuerID Who creates the client.
     *
     * @return array ['scopes' => array] to go on, or ['error' => string]
     *               for a 400, with 'code' for another status.
     */
    public static function clientScopesFor($ownerID, $mode, array $picked, $issuerID = null)
    {
        if (self::MODE_FULL === $mode) {
            // The list is stored once. Without the task types it would miss
            // them for good, and the create would answer success (#4504).
            if (null === Authorization::readTaskTypes()) {
                return [
                    'error' => self::refusal(APIToken::TYPES_UNREAD),
                    'code' => self::refusalCode(APIToken::TYPES_UNREAD)
                ];
            }
            $scopes = APIToken::clientFullScopes((int)$ownerID, $issuerID);
            if (count($scopes) < 1) {
                return [
                    'error' => _('This user holds nothing that you also '
                        . 'hold and that a client may have, so the client '
                        . 'would grant nothing.')
                ];
            }
            return ['scopes' => $scopes];
        }
        if (self::MODE_READONLY === $mode) {
            $scopes = array_values(
                array_filter(
                    APIToken::readOnlyScopes((int)$ownerID, $issuerID),
                    static function ($scope) {
                        return !APIToken::isScopeExcluded($scope);
                    }
                )
            );
            if (count($scopes) < 1) {
                return [
                    'error' => _('This user cannot view anything that you '
                        . 'can also view and that a client may have, so a '
                        . 'read-only client would grant nothing.')
                ];
            }
            return ['scopes' => $scopes];
        }
        if ('' !== $mode && self::MODE_CUSTOM !== $mode) {
            return ['error' => _('Pick an access mode.')];
        }
        $scopes = self::_cleanScopes($picked);
        if (count($scopes) < 1) {
            return ['error' => _('Pick at least one permission.')];
        }
        return ['scopes' => $scopes];
    }

    /**
     * The picked scopes, trimmed, without the empty ones.
     *
     * @param array $picked The Custom selection.
     *
     * @return array
     */
    private static function _cleanScopes(array $picked)
    {
        $scopes = [];
        foreach ($picked as $scope) {
            $scope = trim((string)$scope);
            if ('' !== $scope) {
                $scopes[] = $scope;
            }
        }
        return $scopes;
    }

    /**
     * The Access radio group of a token or client form.
     *
     * The first mode is checked. Ids are '<name>-<mode>'.
     *
     * @param string $name  The radio name, such as 'newtokenmode'.
     * @param array  $modes Mode value => label, already translated.
     *
     * @return string
     */
    public static function accessRadios($name, array $modes)
    {
        $html = '';
        $first = true;
        foreach ($modes as $value => $label) {
            $id = \Initiator::e($name . '-' . $value);
            $html .= '<div class="form-check form-check-inline">'
                . '<input class="form-check-input" type="radio" '
                . 'name="' . \Initiator::e($name) . '" id="' . $id . '" '
                . 'value="' . \Initiator::e($value) . '"'
                . ($first ? ' checked' : '')
                . '/>'
                . '<label class="form-check-label" for="' . $id . '">'
                . \Initiator::e($label) . '</label>'
                . '</div>';
            $first = false;
        }
        return $html;
    }

    /**
     * The form rows: access mode, the Custom list, the expiry date.
     *
     * The list row ships hidden (d-none) and the page's JS shows it only for
     * Custom. The list is a scopeMatrix().
     *
     * @param int|null $ownerID  The token's owner, when the page knows it.
     *                           A cell the owner and the issuer do not both
     *                           hold is drawn disabled. Null means the owner
     *                           is picked after the form is drawn (the
     *                           issue-for-user pane): the grid then disables
     *                           what the issuer does not hold.
     * @param int|null $issuerID Who issues it. See APIToken::heldScopes().
     *                           With both null every cell is enabled.
     *
     * @return string
     */
    public static function fields($ownerID = null, $issuerID = null)
    {
        $html = '<div class="row mb-3">';
        $html .= FOGPage::makeLabel(
            'col-sm-3 col-form-label',
            'newtokenmode-full',
            _('Access')
        );
        $html .= '<div class="col-sm-9">';
        $html .= self::accessRadios(
            'newtokenmode',
            [
                self::MODE_FULL => _('Full access'),
                self::MODE_READONLY => _('Read-only'),
                self::MODE_CUSTOM => _('Custom')
            ]
        );
        $html .= '<small class="form-text text-muted d-block">'
            . _('Full access acts with all of the owner\'s permissions. '
                . 'If you issue it for another user and do not have full '
                . 'access yourself, it is limited to the permissions you '
                . 'hold now. '
                . 'Read-only keeps only the view permissions the owner '
                . 'holds. Custom keeps the permissions you pick, and never '
                . 'more than the owner holds. The agent.* scopes are for '
                . 'tokens only: a Custom token needs one to mint an agent '
                . 'enrollment token, decide an enrollment, or revoke an '
                . 'agent credential. host.* does not include them.')
            . '</small>';
        $html .= '</div>';
        $html .= '</div>';

        // The grid is wide, so it takes a row of its own under the Access row.
        $owner = null === $ownerID ? $issuerID : $ownerID;
        $html .= '<div class="row mb-3 d-none" id="newtokenscopes-row"'
            . FOGPage::fieldWhen(['newtokenmode-custom' => 'checked']) . '>';
        $html .= '<div class="col-12">'
            . '<div class="form-label fw-bold">'
            . \Initiator::e(_('Permissions')) . '</div>'
            . self::scopeMatrix(
                'newtokenscopes',
                'newtokenscopes[]',
                self::scopeChoices(),
                null === $owner
                    ? self::scopeChoices()
                    : APIToken::heldScopes((int)$owner, $issuerID)
            )
            . '</div>';
        $html .= '</div>';

        $html .= '<div class="row mb-3">';
        $html .= FOGPage::makeLabel(
            'col-sm-3 col-form-label',
            'newtokenexpires',
            _('Expires (optional)')
        );
        $html .= '<div class="col-sm-9">'
            . FOGPage::makeInput(
                'form-control',
                'newtokenexpires',
                'YYYY-MM-DD',
                'date',
                'newtokenexpires'
            )
            . '<small class="form-text text-muted">'
            . _('The token stops working at the end of this day. Leave it '
                . 'empty for a token that does not expire.')
            . '</small>'
            . '</div>';
        $html .= '</div>';
        return $html;
    }

    /**
     * Reads the three POST fields and resolves them for generate().
     *
     * @param int      $ownerID  The user the token is for.
     * @param int|null $issuerID Who issues it. See resolve().
     *
     * @return array See resolve().
     */
    public static function fromPost($ownerID, $issuerID = null)
    {
        $scopes = filter_input(
            INPUT_POST,
            'newtokenscopes',
            FILTER_DEFAULT,
            FILTER_REQUIRE_ARRAY
        );
        return self::resolve(
            (int)$ownerID,
            trim((string)filter_input(INPUT_POST, 'newtokenmode')),
            is_array($scopes) ? $scopes : [],
            trim((string)filter_input(INPUT_POST, 'newtokenexpires')),
            $issuerID
        );
    }

    /**
     * Turns the posted values into generate()'s $scopes and $expires.
     *
     * @param int      $ownerID  The user the token is for.
     * @param string   $mode     full, readonly or custom. Empty means full.
     * @param array    $picked   The Custom selection.
     * @param string   $date     YYYY-MM-DD in the display zone, or ''.
     * @param int|null $issuerID Who issues it. Read-only keeps only the
     *                           view permissions the issuer also holds.
     *
     * @return array ['scopes' => array|null, 'expires' => string|null] to
     *               go on, or ['error' => string] for a 400.
     */
    public static function resolve($ownerID, $mode, array $picked, $date, $issuerID = null)
    {
        $scopes = null;
        if ('' === $mode || self::MODE_FULL === $mode) {
            $scopes = null;
        } elseif (self::MODE_READONLY === $mode) {
            $scopes = APIToken::readOnlyScopes((int)$ownerID, $issuerID);
            if (count($scopes) < 1) {
                return [
                    'error' => _('This user cannot view anything that you '
                        . 'can also view, so a read-only token would grant '
                        . 'nothing.')
                ];
            }
        } elseif (self::MODE_CUSTOM === $mode) {
            $scopes = self::_cleanScopes($picked);
            if (count($scopes) < 1) {
                return ['error' => _('Pick at least one permission.')];
            }
        } else {
            return ['error' => _('Pick an access mode.')];
        }

        $expires = null;
        if ('' !== $date) {
            $expires = self::expiryOf($date);
            if (null === $expires) {
                return [
                    'error' => _('The expiry date must be a date after '
                        . 'today, written YYYY-MM-DD.')
                ];
            }
        }
        return ['scopes' => $scopes, 'expires' => $expires];
    }

    /**
     * 23:59:59 of a date in the display zone, as a storage-zone datetime.
     *
     * @param string $date YYYY-MM-DD.
     *
     * @return string|null Null for a malformed date, or one that is today
     *                     or earlier in the display zone.
     */
    public static function expiryOf($date)
    {
        $parsed = \DateTime::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            return null;
        }
        if ($date <= FOGBase::toDisplay('now')->format('Y-m-d')) {
            return null;
        }
        $expires = FOGBase::displayToStorage($date . ' 23:59:59');
        // With FOG_API_TOKEN_MAX_DAYS set, the last allowed day ends at now
        // plus the cap, not at 23:59:59. Clamp that one day to the cap, so
        // the picker's last day is accepted. A later day stays later than
        // the cap, and generate() refuses it. It also refuses when the cap
        // could not be read.
        $limit = APIToken::expiryLimit();
        if (null !== $limit && APIToken::LIMIT_UNREAD !== $limit) {
            // The day is taken from the limit itself, so a DST change in the
            // display zone cannot put the clamp on a different day.
            $lastDay = FOGBase::toDisplay($limit)->format('Y-m-d');
            if ($date === $lastDay && strtotime($expires) > strtotime($limit)) {
                $expires = $limit;
            }
        }
        return $expires;
    }

    /**
     * The sentence for a refusal constant from APIToken::generate().
     *
     * @param mixed $token The return value of generate().
     *
     * @return string|null Null when $token is not one of the scope and
     *                     expiry refusals.
     */
    public static function refusal($token)
    {
        if (APIToken::INVALID_SCOPE === $token) {
            return _('A permission in the list does not exist.');
        }
        if (APIToken::SCOPE_NOT_HELD === $token) {
            return _('The token cannot carry a permission that its owner, '
                . 'or you, do not hold.');
        }
        if (APIToken::SUBSET_NOT_HELD === $token) {
            return self::subsetMessage();
        }
        if (APIToken::INVALID_EXPIRY === $token) {
            return _('The expiry date is not valid, or is later than '
                . 'FOG_API_TOKEN_MAX_DAYS allows.');
        }
        if (APIToken::LIMIT_UNREAD === $token) {
            return _('FOG_API_TOKEN_MAX_DAYS could not be read from the '
                . 'database, so no token was issued. Try again.');
        }
        if (APIToken::TYPES_UNREAD === $token) {
            return _('The task types could not be read, so nothing was saved. Try again.');
        }
        return null;
    }

    /**
     * The HTTP status for a refusal constant from APIToken::generate().
     *
     * @param mixed $token The return value of generate().
     *
     * @return int 403 for the subset backstop, 500 for a maximum lifetime
     *             or task types that could not be read, else 400.
     */
    public static function refusalCode($token)
    {
        if (in_array($token, [APIToken::LIMIT_UNREAD, APIToken::TYPES_UNREAD], true)) {
            return 500;
        }
        return APIToken::SUBSET_NOT_HELD === $token ? 403 : 400;
    }

    /**
     * The 403 sentence for a target outside the caller's permissions or
     * sites.
     *
     * @return string
     */
    public static function subsetMessage()
    {
        return _('You can only set a token for a user whose permissions and '
            . 'sites are within your own.');
    }

    /**
     * The 403 sentence for a caller without apitoken.create.
     *
     * @return string
     */
    public static function permissionMessage()
    {
        return _('You do not have permission to issue API tokens.');
    }

    /**
     * Whether the target's permissions and sites are inside the caller's,
     * and the one DENIED audit row when they are not.
     *
     * The one place the subset rule is asked for a credential handed to
     * another user: the legacy token, Issue Token on the user page, the
     * admin pane's issue-for-user and OAuth client create, rotate and
     * enable. The caller is exempt for itself. The
     * caller answers the 403 its own way with the returned sentence.
     *
     * @param int    $callerID The user handing over the credential.
     * @param int    $targetID The user who would hold it.
     * @param string $type     The audit type of the row.
     * @param string $label    The target's name, for the row.
     * @param string $perm     The permission the row names.
     *
     * @return string '' when allowed, else the 403 sentence.
     */
    public static function subsetDenial(
        $callerID,
        $targetID,
        $type,
        $label,
        $perm = 'apitoken.create'
    ) {
        $callerID = (int)$callerID;
        $targetID = (int)$targetID;
        if ($callerID === $targetID) {
            return '';
        }
        $why = Identity::subsetRefusal($callerID, $targetID);
        if ('' === $why) {
            return '';
        }
        Audit::record(
            [
                'type' => $type,
                'subjectType' => 'user',
                'subjectID' => $targetID,
                'subjectLabel' => (string)$label,
                'permission' => (string)$perm,
                'outcome' => Audit::DENIED,
                'renderable' => 1,
                'text' => 'refused to hand over a token: ' . $why
            ]
        );

        return self::subsetMessage();
    }

    /**
     * One grid row's access and expiry fields.
     *
     * @param array $row A row of APITokenManager::visibleTo().
     *
     * @return array 'scopes' is null for full access, else the list.
     *               'expires' is 'Never' or a date in the display zone.
     */
    public static function gridFields(array $row)
    {
        $expires = (string)$row['expires'];
        return [
            'scopes' => $row['scopes'],
            // The grid shows this text, so a translated UI shows one
            // language for "Full access" in the form and in the list.
            'scopesLabel' => null === $row['scopes']
                ? _('Full access')
                : implode(', ', (array)$row['scopes']),
            'expires' => '' === $expires
                ? _('Never')
                : FOGBase::formatTime($expires, FOGBase::displayFormat('datetime-short'))
        ];
    }
}
