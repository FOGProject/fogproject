<?php
/**
 * The access fields of the API token issue forms (ADR 0052, slice S2).
 *
 * WHAT IS PINNED, and the failure each one catches:
 *
 *  1. The three modes map to the arguments the handlers hand to
 *     APIToken::generate(): full is $scopes null, read-only is
 *     readOnlyScopes() of the OWNER, custom is the picked list. A mode that
 *     mapped full to [] would issue a token that can do nothing; one that
 *     mapped read-only to null would issue a token that can do everything.
 *  2. An empty read-only list and an empty custom list are 400s with their
 *     own sentences, and never reach generate().
 *  3. The expiry date becomes 23:59:59 of that day, a date that is today or
 *     earlier is refused, and an empty date is no expiry.
 *  4. Each refusal constant of generate() has its sentence, and the three
 *     refusals are not mistaken for DUPLICATE_NAME or a token.
 *  5. Both handlers read the form through TokenIssueForm, answer 400 on its
 *     error and on a refusal, and pass the ACTING user as the issuer.
 *  6. Both forms carry the same controls, and both grids carry the Scope and
 *     Expires columns.
 *
 * Usage: php tests/api-token-issue-form.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Auth\TokenScope;
use FOG\Items\APIToken;
use FOG\Util\TokenIssueForm;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('api-token-issue-form');

$t = new FogChecks();

/** @var array<int, array<int, string>> $PERMS */
$PERMS = [1 => ['host.*', 'image.view']];

$db = FogTestHarness::fakeDb();
$db->responder = function ($sql, $params) use (&$PERMS) {
    if (false !== strpos($sql, 'FROM `roleUserAssoc`')
        && false !== strpos($sql, '`rpName`')
    ) {
        $rows = [];
        foreach ((array)($PERMS[(int)($params['userid'] ?? 0)] ?? []) as $p) {
            $rows[] = ['rpName' => $p];
        }
        return $rows;
    }
    return null;
};
Authorization::resetCache();
TokenScope::clear();

// ---------------------------------------------------------------------------
// 1. Modes.
// ---------------------------------------------------------------------------
$full = TokenIssueForm::resolve(1, 'full', ['host.view'], '');
$t->check(
    'full: scopes null even when a list was posted, no expiry',
    [] === array_diff_key($full, ['scopes' => 1, 'expires' => 1])
    && null === $full['scopes'] && null === $full['expires']
);
$t->check(
    'an empty mode reads as full',
    null === TokenIssueForm::resolve(1, '', [], '')['scopes']
);
$ro = TokenIssueForm::resolve(1, 'readonly', [], '');
$t->check(
    'readonly: the owner\'s readOnlyScopes()',
    APIToken::readOnlyScopes(1) === $ro['scopes']
    && in_array('host.view', $ro['scopes'], true)
    && in_array('image.view', $ro['scopes'], true)
    && !in_array('host.edit', $ro['scopes'], true)
);
$custom = TokenIssueForm::resolve(1, 'custom', [' host.edit ', '', 'image.view'], '');
$t->check(
    'custom: the picked list, trimmed, blanks dropped',
    ['host.edit', 'image.view'] === $custom['scopes']
);

// ---------------------------------------------------------------------------
// 2. Empty lists are 400s.
// ---------------------------------------------------------------------------
$PERMS = [1 => []];
Authorization::resetCache();
$none = TokenIssueForm::resolve(1, 'readonly', [], '');
$t->check(
    'readonly for an owner who cannot view anything is refused',
    [
        'error' => 'This user cannot view anything that you can also view, '
            . 'so a read-only token would grant nothing.'
    ] === $none
);
$t->check(
    'custom with nothing picked is refused',
    ['error' => 'Pick at least one permission.']
        === TokenIssueForm::resolve(1, 'custom', ['', ' '], '')
);
$t->check(
    'an unknown mode is refused',
    isset(TokenIssueForm::resolve(1, 'admin', [], '')['error'])
);

// ---------------------------------------------------------------------------
// 3. Expiry.
// ---------------------------------------------------------------------------
$future = TokenIssueForm::resolve(1, 'full', [], '2099-06-15');
$t->check(
    'a future date is 23:59:59 of that day (storage zone)',
    is_string($future['expires'])
    && 1 === preg_match('/^2099-06-1[56] \d\d:\d\d:59$/', $future['expires'])
    && FOG\Base\FOGBase::displayToStorage('2099-06-15 23:59:59') === $future['expires']
);
$t->check(
    'a past date is refused',
    isset(TokenIssueForm::resolve(1, 'full', [], '2001-01-01')['error'])
);
$today = FOG\Base\FOGBase::toDisplay('now')->format('Y-m-d');
$t->check(
    'today is refused',
    isset(TokenIssueForm::resolve(1, 'full', [], $today)['error'])
);
$t->check(
    'a malformed date is refused',
    isset(TokenIssueForm::resolve(1, 'full', [], '2099-02-31')['error'])
    && isset(TokenIssueForm::resolve(1, 'full', [], 'soon')['error'])
);

// ---------------------------------------------------------------------------
// 4. Refusals.
// ---------------------------------------------------------------------------
$t->check(
    'INVALID_SCOPE sentence',
    'A permission in the list does not exist.'
        === TokenIssueForm::refusal(APIToken::INVALID_SCOPE)
);
$t->check(
    'SCOPE_NOT_HELD sentence',
    'The token cannot carry a permission that its owner, or you, do not hold.'
        === TokenIssueForm::refusal(APIToken::SCOPE_NOT_HELD)
);
$t->check(
    'INVALID_EXPIRY sentence',
    'The expiry date is not valid, or is later than FOG_API_TOKEN_MAX_DAYS allows.'
        === TokenIssueForm::refusal(APIToken::INVALID_EXPIRY)
);
$t->check(
    'DUPLICATE_NAME, false and a token are not scope refusals',
    null === TokenIssueForm::refusal(APIToken::DUPLICATE_NAME)
    && null === TokenIssueForm::refusal(false)
    && null === TokenIssueForm::refusal('fog_abc')
);

// ---------------------------------------------------------------------------
// 5. The handlers, by source.
// ---------------------------------------------------------------------------
$web = dirname(__DIR__) . '/packages/web';
$strip = function ($src) {
    $src = preg_replace('#/\*.*?\*/#s', '', $src);
    return preg_replace('#(^|\s)//[^\n]*#', '$1', $src);
};
$usr = $strip(file_get_contents($web . '/src/Pages/UserManagement.php'));
$cfg = $strip(file_get_contents($web . '/src/Pages/ApiTokenManagement.php'));
$handlers = [
    'UserManagement::issueAPIToken' => [
        $usr,
        'public function issueAPIToken()',
        '$uid'
    ],
    'issueAPITokenForPost' => [
        $cfg,
        'public function issueAPITokenForPost()',
        '$forUserID'
    ]
];
foreach ($handlers as $label => $h) {
    list($src, $sig, $ownerVar) = $h;
    $start = strpos($src, $sig);
    $end = false === $start ? false : strpos($src, 'public function ', $start + 10);
    $body = false === $start
        ? ''
        : substr($src, $start, (false === $end ? strlen($src) : $end) - $start);
    $t->check(
        "$label reads the form for the owner, with the acting user as issuer",
        (bool)preg_match(
            '/TokenIssueForm::fromPost\(\s*' . preg_quote($ownerVar, '/')
                . '\s*,\s*\(int\)self::\$FOGUser->get\(\'id\'\)\s*\)/',
            $body
        )
    );
    $t->check(
        "$label answers 400 on the form's error",
        (bool)preg_match(
            '/isset\(\$access\[\'error\'\]\)\)\s*\{.*?HTTP_BAD_REQUEST.*?\$access\[\'error\'\]/s',
            $body
        )
    );
    $t->check(
        "$label passes the mode's scopes and expiry, and the acting user as issuer",
        (bool)preg_match(
            '/APIToken::generate\(\s*' . preg_quote($ownerVar, '/')
            . ',\s*\$name,\s*\$access\[\'scopes\'\],\s*\$access\[\'expires\'\],'
            . '\s*\(int\)self::\$FOGUser->get\(\'id\'\)\s*\)/',
            $body
        )
    );
    $t->check(
        "$label maps a scope refusal to 400 before the duplicate check",
        (bool)preg_match(
            '/TokenIssueForm::refusal\(\$token\);\s*if \(null !== \$refusal\)\s*\{.*?(?:HTTP_BAD_REQUEST|TokenIssueForm::refusalCode\(\$token\)).*?\'error\' => \$refusal.*?DUPLICATE_NAME/s',
            $body
        )
    );
}

// ---------------------------------------------------------------------------
// 6. Controls and columns.
// ---------------------------------------------------------------------------
$fields = TokenIssueForm::fields();
foreach ([
    'name="newtokenmode" id="newtokenmode-full" value="full" checked',
    'name="newtokenmode" id="newtokenmode-readonly" value="readonly"',
    'name="newtokenmode" id="newtokenmode-custom" value="custom"',
    'class="scope-matrix-wrap" id="newtokenscopes"',
    'id="newtokenscopes-row"',
    'name="newtokenexpires"',
    'type="date"',
    'name="newtokenscopes[]" id="newtokenscopes-admin" value="*"',
    'name="newtokenscopes[]" id="newtokenscopes-host-all" value="host.*"',
    'name="newtokenscopes[]" id="newtokenscopes-host-view" value="host.view"'
] as $needle) {
    $t->check(
        "the fields carry: $needle",
        false !== strpos($fields, $needle)
    );
}
$t->check(
    'the list is a checkbox grid, not a select2 multi-select',
    false === strpos($fields, '<select')
);
// scopeMatrix(): the client grid skips excluded nodes, host.* is the All
// cell, a scope not grantable is disabled, every value is escaped.
$clientChoices = TokenIssueForm::clientScopeChoices();
$grid = TokenIssueForm::scopeMatrix(
    'newclientscopes',
    'newclientscopes[]',
    $clientChoices,
    ['host.*', 'host.view', 'host.edit']
);
$t->check(
    'client grid: an excluded node has no row',
    false === strpos($grid, 'value="user.')
    && false === strpos($grid, 'value="role.')
    && false === strpos($grid, 'value="apitoken.')
    && false === strpos($grid, 'value="oauthclient.')
    && false === strpos($grid, 'value="*"')
);
$t->check(
    'client grid: host.* is the row\'s All cell',
    false !== strpos(
        $grid,
        'id="newclientscopes-host-all" value="host.*"'
    )
    && 1 === preg_match('/scope-all scope-box[^>]*id="newclientscopes-host-all"/', $grid)
);
$t->check(
    'client grid: a grantable cell is enabled',
    1 === preg_match('/<input[^>]*value="host\.view"(?![^>]*disabled)[^>]*\/>/', $grid)
);
$t->check(
    'client grid: a scope that is not grantable renders disabled and muted',
    1 === preg_match('/<input[^>]*text-muted[^>]*value="host\.delete" disabled/', $grid)
);
$t->check(
    'grid: the columns are Area, All, View..Task, Other, and Area has a min-width',
    1 === preg_match(
        '/<th style="min-width: 14rem">Area<\/th><th[^>]*>All<\/th>'
        . '<th[^>]*>View<\/th><th[^>]*>Create<\/th><th[^>]*>Edit<\/th>'
        . '<th[^>]*>Delete<\/th><th[^>]*>Task<\/th><th>Other<\/th>/',
        $grid
    )
);
$t->check(
    'grid: an action outside the five columns is a labeled box in Other',
    1 === preg_match(
        '/<div class="form-check form-check-inline"><input[^>]*value="agent\.enroll"[^>]*\/>'
        . '<label class="form-check-label[^"]*" for="newclientscopes-agent-enroll">Enroll<\/label>/',
        $grid
    )
);
$t->check(
    'grid: the Task types row has its All cell',
    false !== strpos($grid, 'id="newclientscopes-tasktype-all" value="tasktype.*"')
);
$t->check(
    'grid: what an area grants is small below its name',
    false !== strpos(
        $grid,
        'Audit Log<small class="text-muted d-block">shows attempted usernames; Manage sets how long it is kept</small></td>'
    )
);
// The id prefix and the input name are caller input, so they are escaped.
$hostile = TokenIssueForm::scopeMatrix('p"<i>', 'n"<i>[]', ['host.*', 'host.view'], ['host.*']);
$t->check(
    'grid: a prefix and a name with " and < are escaped',
    false === strpos($hostile, '<i>')
    && false !== strpos($hostile, 'p&quot;&lt;i&gt;')
    && false !== strpos($hostile, 'name="n&quot;&lt;i&gt;[]"')
);
$tokenGrid = TokenIssueForm::scopeMatrix(
    'newtokenscopes',
    'newtokenscopes[]',
    TokenIssueForm::scopeChoices(),
    []
);
$t->check(
    'token grid: * is a checkbox above the grid, disabled when not grantable',
    1 === preg_match('/<input[^>]*scope-admin[^>]*value="\*" disabled/', $tokenGrid)
);
$choices = TokenIssueForm::scopeChoices();
$sorted = $choices;
sort($sorted, SORT_STRING);
$t->check(
    'every registry string is offered, sorted, once',
    $sorted === $choices
    && count($choices) === count(array_unique($choices))
    && '*' === $choices[0]
);
$t->check(
    'both pages draw the fields',
    false !== strpos($usr, 'TokenIssueForm::fields(')
    && false !== strpos($cfg, 'TokenIssueForm::fields(')
);
foreach ([
    'user grid' => [$usr, "'<th>' . _('Scope') . '</th>'"],
    'config grid' => [$cfg, "_('Scope'),"]
] as $label => $c) {
    $t->check(
        "$label has the Scope and Expires headers",
        false !== strpos($c[0], $c[1])
        && false !== strpos($c[0], "_('Expires')")
        && false !== strpos($c[0], 'TokenIssueForm::gridFields($token)')
    );
}
foreach ([
    '/management/js/fog/user/fog.user.edit.js',
    '/management/js/fog/apitokens/fog.apitokens.list.js'
] as $js) {
    $src = file_get_contents($web . $js);
    $t->check(
        "$js posts the three fields and shows the Full access badge",
        false !== strpos($src, 'newtokenmode:')
        && false !== strpos($src, 'newtokenscopes:')
        && false !== strpos($src, 'newtokenexpires:')
        && false !== strpos($src, 'badge text-bg-warning')
    );
}
$t->check(
    'the Permissions row shows only for the Custom access mode',
    false !== strpos(
        $fields,
        'id="newtokenscopes-row" data-show-when=\'{"newtokenmode-custom":["checked"]}\''
    )
);
$t->check(
    'a cell is disabled by the Administrator box and by its row\'s All box',
    false !== strpos(
        $fields,
        'data-enable-when=\'{"newtokenscopes-admin":["unchecked"],'
        . '"newtokenscopes-host-all":["unchecked"]}\''
    )
);

// #2738: every free-text column of both grids is escaped on display. A raw
// {data: 'x'} column writes the stored value into the page as HTML.
foreach ([
    '/management/js/fog/user/fog.user.edit.js',
    '/management/js/fog/apitokens/fog.apitokens.list.js'
] as $js) {
    $src = file_get_contents($web . $js);
    $ok = true;
    foreach (['name', 'createdTime', 'createdBy', 'lastUsed', 'expires'] as $col) {
        $ok = $ok
            && false !== strpos($src, "\$.escapedColumn('$col')")
            && 1 !== preg_match("/\\{\\s*data:\\s*'$col'\\s*\\}/", $src);
    }
    $t->check("$js escapes name, createdTime, createdBy, lastUsed and expires", $ok);
}

// gridFields(): NULL is full access and never expires.
$g = TokenIssueForm::gridFields(['scopes' => null, 'expires' => '']);
$t->check(
    'gridFields: NULL scopes stay null, empty expiry is Never',
    null === $g['scopes'] && 'Never' === $g['expires']
);
$g = TokenIssueForm::gridFields(['scopes' => ['host.view'], 'expires' => '2099-06-15 23:59:59']);
$t->check(
    'gridFields: a list stays a list, an expiry is a display date',
    ['host.view'] === $g['scopes']
    && 1 === preg_match('/^2099-06-1[56] \d{1,2}:\d\d( [AP]M)? \S+$/', $g['expires'])
);

// refusalCode() picks the status the two issue pages send. The source-shape
// check above only proves they call it, so pin what it returns.
$t->check(
    'refusalCode: the subset backstop answers 403',
    403 === TokenIssueForm::refusalCode(APIToken::SUBSET_NOT_HELD)
);
$t->check(
    'refusalCode: a scope refusal answers 400',
    400 === TokenIssueForm::refusalCode(APIToken::SCOPE_NOT_HELD)
);

$t->finish();
