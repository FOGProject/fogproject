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
     * The form rows: access mode, the Custom list, the expiry date.
     *
     * The list row ships hidden (d-none) and the page's JS shows it only for
     * Custom. Its select carries fog-select2, so the page's own init gives it
     * a select2 anchored to the enclosing modal.
     *
     * @return string
     */
    public static function fields()
    {
        $html = '<div class="row mb-3">';
        $html .= FOGPage::makeLabel(
            'col-sm-3 col-form-label',
            'newtokenmode-full',
            _('Access')
        );
        $html .= '<div class="col-sm-9">';
        $modes = [
            self::MODE_FULL => _('Full access'),
            self::MODE_READONLY => _('Read-only'),
            self::MODE_CUSTOM => _('Custom')
        ];
        foreach ($modes as $value => $label) {
            $html .= '<div class="form-check form-check-inline">'
                . '<input class="form-check-input" type="radio" '
                . 'name="newtokenmode" id="newtokenmode-' . $value . '" '
                . 'value="' . $value . '"'
                . (self::MODE_FULL === $value ? ' checked' : '')
                . '/>'
                . '<label class="form-check-label" for="newtokenmode-'
                . $value . '">' . \Initiator::e($label) . '</label>'
                . '</div>';
        }
        $html .= '<small class="form-text text-muted d-block">'
            . _('Full access acts with all of the owner\'s permissions. '
                . 'Read-only keeps only the view permissions the owner '
                . 'holds. Custom keeps the permissions you pick, and never '
                . 'more than the owner holds. The agent.* scopes are for '
                . 'tokens only: a Custom token needs one to mint an agent '
                . 'enrollment token, decide an enrollment, or revoke an '
                . 'agent credential. host.* does not include them.')
            . '</small>';
        $html .= '</div>';
        $html .= '</div>';

        $html .= '<div class="row mb-3 d-none" id="newtokenscopes-row">';
        $html .= FOGPage::makeLabel(
            'col-sm-3 col-form-label',
            'newtokenscopes',
            _('Permissions')
        );
        $html .= '<div class="col-sm-9">'
            . '<select multiple="multiple" class="form-control fog-select2" '
            . 'name="newtokenscopes[]" id="newtokenscopes" '
            . 'autocomplete="off">';
        foreach (self::scopeChoices() as $choice) {
            $html .= '<option value="' . \Initiator::e($choice) . '">'
                . \Initiator::e($choice) . '</option>';
        }
        $html .= '</select></div>';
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
            $scopes = [];
            foreach ($picked as $scope) {
                $scope = trim((string)$scope);
                if ('' !== $scope) {
                    $scopes[] = $scope;
                }
            }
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
        // the cap, and generate() refuses it.
        $limit = APIToken::expiryLimit();
        if (null !== $limit) {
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
     * @return string|null Null when $token is not one of the three scope
     *                     and expiry refusals.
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
        return null;
    }

    /**
     * The HTTP status for a refusal constant from APIToken::generate().
     *
     * @param mixed $token The return value of generate().
     *
     * @return int 403 for the subset backstop, else 400.
     */
    public static function refusalCode($token)
    {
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
                : FOGBase::formatTime($expires, 'Y-m-d H:i')
        ];
    }
}
