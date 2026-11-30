<?php
/**
 * The boot PIN wiring that no behavioral test reaches: permissions, the
 * schema step, the routes, the audit calls and the iPXE script's shape.
 *
 * #2213. tests/boot-pin-store.test.php and tests/boot-pin-menu.test.php run
 * the real code over a fake database. What they cannot see is a gate that was
 * never wired up: a route with no permission, a settings key with no bounds,
 * a menu item row that posts the wrong field. Each check here is one of
 * those, and each fails when the line it pins is taken out.
 *
 *  1. Permissions resolve to task.task for every PIN route and sub, through
 *     the real resolvers, not through a grep of the table.
 *  2. The PIN is never a REST class, so there is no CRUD that writes a hash.
 *  3. The schema step: both tables, a hash that is NOT unique, a tinyint
 *     flag, both settings, and the menu row with the iPXE script that reads
 *     the PIN and posts no username.
 *  4. The use-time gates and the audit calls are in the code that runs.
 *  5. The pages guard their POST subs.
 *
 * Usage: php tests/boot-pin-wiring.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Auth\Authorization;
use FOG\Router\Route;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('boot-pin-wiring');
FogTestHarness::fakeDb();
$t = new FogChecks();

$web = dirname(__DIR__) . '/packages/web';
$src = function ($rel) use ($web) {
    return (string)file_get_contents($web . '/' . $rel);
};
$schema = $src('commons/schema.php');
$menuSrc = $src('src/Boot/IpxeBootMenu.php');
$pinSrc = $src('src/Items/BootPin.php');
$routeSrc = $src('src/Router/Route.php');
$taskSrc = $src('src/Pages/TaskManagement.php');
$confSrc = $src('src/Pages/FOGConfigurationPage.php');
$taskJs = $src('management/js/fog/task/fog.task.list.js');

/**
 * The body of one method, from its signature to the closing brace at the
 * same indent.
 *
 * @param string $source the file
 * @param string $name   the method name
 *
 * @return string
 */
function methodBody($source, $name)
{
    if (!preg_match(
        '/function ' . preg_quote($name, '/') . '\([^)]*\)\s*\{(.*?)\n    \}\n/s',
        $source,
        $m
    )) {
        return '';
    }
    return $m[1];
}

// ---------------------------------------------------------------------------
// 1. Permissions, through the real resolvers.
// ---------------------------------------------------------------------------
$t->check(
    'POST /multicastsession/{id}/pin needs task.task',
    'task.task' === Authorization::resolveApiPermission('multicastsessionpin')
);
$t->check(
    'DELETE /bootpin/{id} needs task.task',
    'task.task' === Authorization::resolveApiPermission('bootpinrevoke')
);
$t->check(
    'the Request PIN sub needs task.task on POST',
    'task.task' === Authorization::resolvePagePermission('task', 'requestpin', true)
);
$t->check(
    'and on GET, so a viewer reaches nothing',
    'task.task' === Authorization::resolvePagePermission('task', 'requestpin', false)
);
foreach (['bootpins', 'bootpinlist', 'bootpinrevoke'] as $sub) {
    foreach ([true, false] as $isPost) {
        $t->check(
            "FOG Configuration sub $sub needs task.task (post=" . (int)$isPost . ')',
            'task.task' === Authorization::resolvePagePermission('about', $sub, $isPost)
        );
    }
}

// ---------------------------------------------------------------------------
// 2. Not a REST class.
// ---------------------------------------------------------------------------
$t->check(
    'bootpin is not in Route::$validClasses',
    !in_array('bootpin', array_map('strtolower', Route::$validClasses), true)
);
$t->check(
    'the model docblock says why',
    false !== strpos($pinSrc, 'DELIBERATELY ABSENT FROM Route::$validClasses')
);
$t->check(
    'both routes are registered under the names the permission table knows',
    false !== strpos($routeSrc, "'/multicastsession/[i:id]/pin', [__CLASS__, 'multicastSessionPin'], 'multicastsessionpin'")
    && false !== strpos($routeSrc, "'/bootpin/[i:id]', [__CLASS__, 'bootPinRevoke'], 'bootpinrevoke'")
);
$t->check(
    'the request route answers 201',
    1 === preg_match(
        '/self::printer\(\s*\[.*?\],\s*HTTPResponseCodes::HTTP_CREATED\s*\)/s',
        methodBody($routeSrc, 'multicastSessionPin')
    )
    && false === strpos(methodBody($routeSrc, 'multicastSessionPin'), 'http_response_code(')
);
$t->check(
    'and checks the object scope',
    false !== strpos(methodBody($routeSrc, 'multicastSessionPin'), "requireApiObjectScope('multicastsession'")
);

// ---------------------------------------------------------------------------
// 3. The schema step.
// ---------------------------------------------------------------------------
$version = [];
preg_match("/define\('FOG_SCHEMA', (\d+)\)/", $src('src/Base/System.php'), $version);
$t->check('FOG_SCHEMA is 480', '480' === ($version[1] ?? ''));
$t->check(
    'step 480 is the last step of schema.php',
    1 === preg_match('/\/\/ 480\n\$this->schema\[\] = \[.*\];\s*$/s', $schema)
);
$step = '';
if (preg_match('/\/\/ 480\n(\$this->schema\[\] = \[.*)$/s', $schema, $m)) {
    $step = $m[1];
}
$t->check('step 480 creates bootPins', false !== strpos($step, 'CREATE TABLE IF NOT EXISTS `bootPins`'));
$t->check('and bootPinFailures', false !== strpos($step, 'CREATE TABLE IF NOT EXISTS `bootPinFailures`'));
$t->check(
    'the hash is indexed and NOT unique',
    false !== strpos($step, 'KEY `bpHash` (`bpHash`)')
    && false === strpos($step, 'UNIQUE KEY `bpHash`')
);
$t->check(
    'the flag is tinyint(1), not an ENUM',
    false !== strpos($step, '`bpRevoked` tinyint(1) NOT NULL DEFAULT 0')
    && false === stripos(preg_replace('/^\s*\/\/.*$/m', '', $step), 'ENUM(')
);
$t->check('the failure key is the primary key', false !== strpos($step, 'PRIMARY KEY (`bpfKey`)'));
$t->check(
    'both settings are inserted with INSERT IGNORE, in Multicast Settings',
    false !== strpos($step, 'INSERT IGNORE INTO `globalSettings`')
    && false !== strpos($step, "('FOG_BOOT_PIN_LENGTH'")
    && false !== strpos($step, "('FOG_BOOT_PIN_MINUTES'")
    && 2 === substr_count($step, "'Multicast Settings'")
    && false !== strpos($step, "','6','Multicast Settings')")
    && false !== strpos($step, "','60','Multicast Settings')")
);
$t->check('the menu row is named fog.multijoinpin', false !== strpos($step, "':name' => 'fog.multijoinpin'"));
$t->check('with the label the menu shows', false !== strpos($step, "':desc' => 'Join Multicast Session by PIN'"));
$t->check(
    'it takes the regMenu of the item that joins by name',
    false !== strpos($step, "[':name' => 'fog.multijoin']") && false !== strpos($step, "\$regOnly = (string)\$join['pxeRegOnly']")
);
$t->check('and is not inserted twice', false !== strpos($step, "if ((int)(is_array(\$exists)"));
$t->check('the script asks for the PIN with read', false !== strpos($step, "'read bootpin'"));
$t->check(
    'and posts it with sessionPinJoin',
    false !== strpos($step, "'param bootpin \${bootpin}'")
    && false !== strpos($step, "'param sessionPinJoin 1'")
);
$t->check(
    'and posts no username, no password and no login',
    1 === preg_match('/\$params = (.*?);\n        for/s', $step, $pm)
    && !preg_match('/username|password|login/', $pm[1])
);
$t->check(
    'and the same MAC lines as the other items: macboot and net1 to net7',
    false !== strpos($step, "'isset \${netX/mac} && param macboot \${netX/mac} ||'")
    && false !== strpos($step, 'for ($nic = 1; $nic <= 7; $nic++)')
);

$fk = $src('commons/schema-constraints.php');
$t->check(
    'bootPins.bpCreatedBy cascades from users, enabled, group 15',
    false !== strpos(
        $fk,
        "['child' => 'bootPins', 'column' => 'bpCreatedBy', 'parent' => 'users', 'pcolumn' => 'uId', 'class' => 'satellite', 'action' => 'CASCADE', 'enabled' => true, 'group' => 15]"
    )
);

// ---------------------------------------------------------------------------
// 4. The use-time gates and the audit calls.
// ---------------------------------------------------------------------------
$boot = methodBody($menuSrc, 'bootPin');
$t->check('bootPin() exists', '' !== $boot);
$t->check(
    'the item is refused for a host that may not see it, before the PIN is read',
    false !== strpos($boot, "_refuseUnregistered('fog.multijoinpin')")
    && strpos($boot, "_refuseUnregistered('fog.multijoinpin')") < strpos($boot, "requestParam('bootpin'")
);
$t->check(
    'bootPin() reads no username and no password',
    !preg_match('/username|password|authenticateOnly/', $boot)
);
$t->check('it re-checks task.task', false !== strpos($boot, "->can('task.task')"));
$t->check(
    'and the Multi-Cast task type',
    false !== strpos($boot, 'Authorization::canTaskType(')
    && false !== strpos($boot, 'TaskType::MULTICAST')
);
$t->check('and that the session is still open', false !== strpos($boot, 'BootPin::sessionOpen($session)'));
$t->check('and that the requester can sign in at all (not API only)', false !== strpos($boot, '$requester->isAPIOnly()'));
$t->check(
    'the join passes the requester as the task owner',
    1 === preg_match('/\$this->multijoin\(\s*\(int\)\$row\[\'targetID\'\],\s*\(string\)\$requester->get\(\'name\'\)\s*\)/', $boot)
);
$t->check(
    'multijoin() takes the owner and falls back to the posted username',
    false !== strpos(methodBody($menuSrc, 'multijoin'), "null === \$username")
    && false !== strpos(methodBody($menuSrc, 'multijoin'), "rawRequestParam('username', '')")
);
foreach (['BOOTPIN_USED', 'BOOTPIN_REJECTED'] as $const) {
    $t->check("bootPin() audits $const", false !== strpos($boot, "Audit::$const"));
}
$t->check(
    'a rejection is DENIED and from the boot-pin source',
    substr_count($boot, "'outcome' => Audit::DENIED") + substr_count(methodBody($menuSrc, '_pinRefused'), "'outcome' => Audit::DENIED") >= 3
    && substr_count($boot, "'authSource' => 'boot-pin'") >= 3
);
$t->check('a use is created by the requester', false !== strpos($boot, "'createdBy' => (string)\$requester->get('name')"));
$issue = methodBody($pinSrc, 'issue');
$t->check('issue() audits BOOTPIN_ISSUED', false !== strpos($issue, 'Audit::BOOTPIN_ISSUED'));
$t->check('revoke() audits BOOTPIN_REVOKED', false !== strpos(methodBody($pinSrc, 'revoke'), 'Audit::BOOTPIN_REVOKED'));
$t->check(
    'no audit call passes the PIN',
    !preg_match('/self::audit\([^;]*\$pin\b/s', $issue)
);
$t->check(
    'issueForSession() needs task.task',
    false !== strpos(methodBody($pinSrc, 'issueForSession'), "Authorization::can('task.task')")
);
$t->check(
    'and the Multi-Cast task type',
    false !== strpos(methodBody($pinSrc, 'issueForSession'), 'Authorization::assertTaskType(')
    && false !== strpos(methodBody($pinSrc, 'issueForSession'), 'TaskType::MULTICAST')
);
$t->check(
    'the clash check reads ACTIVE rows only: not revoked and not expired',
    false !== strpos(methodBody($pinSrc, '_activeHashExists'), '`bpRevoked` = 0')
    && false !== strpos(methodBody($pinSrc, '_activeHashExists'), '`bpExpires` > :now')
);
$t->check('the PIN is drawn with random_int', false !== strpos($issue, 'random_int(0, (10 ** $length) - 1)'));
$t->check(
    'the lockout reads the address from REMOTE_ADDR (FOGBase::$remoteaddr)',
    false !== strpos($boot, 'self::$remoteaddr')
    && !preg_match('/X_FORWARDED|HTTP_X/', $boot . $pinSrc)
);
$t->check(
    'the dispatch tries a PIN after a login and before the anonymous branches',
    1 === preg_match(
        "/hasRequestParam\('username'\)\) \{\s*\\\$this->verifyCreds\(\);\s*\} elseif \(self::hasRequestParam\('bootpin'\)\) \{[^}]*\\\$this->bootPin\(\);/s",
        $menuSrc
    )
);

// The confirm script, by shape.
$confirm = methodBody($menuSrc, '_pinConfirm');
foreach ([
    "'menu Join this multicast session?'",
    "'item --key j pinjoin Join'",
    "'item --key b pinback Back'",
    "'choose --default pinjoin pinchoice || goto pinback'",
    "'param bootpin \${bootpin}'",
    "'param sessionPinConfirm 1'",
    "'clear bootpin'",
] as $needle) {
    $t->check("the confirm script has $needle", false !== strpos($confirm, $needle));
}
$t->check(
    'names go through _nameSafe()',
    2 === substr_count($confirm, '_nameSafe(')
);

// ---------------------------------------------------------------------------
// 5. The pages and the settings.
// ---------------------------------------------------------------------------
// The page constructor reads `id` on node=task as a Task id and 404s, so the
// session travels as `sessionid`, on both sides.
$t->check(
    'requestpinPost() reads sessionid, not id',
    false !== strpos(methodBody($taskSrc, 'requestpinPost'), "INPUT_POST, 'sessionid'")
    && false === strpos(methodBody($taskSrc, 'requestpinPost'), "INPUT_POST, 'id'")
);
$t->check(
    'the Request PIN click posts sessionid, not id',
    false !== strpos($taskJs, '{sessionid: btn.data(\'id\')}')
    && false === strpos($taskJs, '{id: btn.data(\'id\')}')
);
// The Content Security Policy refuses an inline handler.
$t->check(
    'the PIN modal markup and JS carry no inline event handler',
    0 === preg_match(
        '/\bon(click|change|submit|load|error|focus|blur|key\w+|mouse\w+)\s*=/i',
        methodBody($taskSrc, '_bootPinModal') . $taskJs
        . $src('management/js/fog/about/fog.about.bootpins.js')
    )
);
$t->check(
    'the PIN field selects on a bound click handler instead',
    false !== strpos($taskJs, "pinModal.on('click', '#boot-pin-value'")
);
$t->check(
    'requestpinPost() checks auth and CSRF first',
    1 === preg_match('/function requestpinPost\(\)\s*\{\s*self::checkAuthAndCSRF\(\);/', $taskSrc)
);
$t->check(
    'requestpin() is the base anchor and refuses a GET',
    false !== strpos(methodBody($taskSrc, 'requestpin'), 'HTTP_METHOD_NOT_ALLOWED')
);
$t->check(
    'the PIN comes from BootPin::issueForSession()',
    false !== strpos(methodBody($taskSrc, 'requestpinPost'), 'BootPin::issueForSession(')
);
$t->check(
    'the column and the modal are both gated on task.task',
    false !== strpos(methodBody($taskSrc, '_multicastPane'), "Authorization::can('task.task')")
    && false !== strpos(methodBody($taskSrc, '_tabbed'), "Authorization::can('task.task')")
);
$t->check(
    'the JS adds the column only when the modal is on the page',
    false !== strpos($taskJs, "var pinModal = \$('#boot-pin-modal');")
    && false !== strpos($taskJs, 'if (pinModal.length) {')
);
$t->check(
    'the JS clears the PIN when the modal closes',
    1 === preg_match("/hidden\.bs\.modal', function\(\) \{\s*\\\$\('#boot-pin-value'\)\.val\(''\);/", $taskJs)
);
foreach (['bootpinlistPost', 'bootpinrevokePost'] as $post) {
    $body = methodBody($confSrc, $post);
    $t->check("$post checks auth and CSRF", false !== strpos($body, 'self::checkAuthAndCSRF();'));
    $t->check("$post checks task.task", false !== strpos($body, "Authorization::can('task.task')"));
}
$t->check(
    'bootpinrevoke() is the base anchor and refuses a GET',
    false !== strpos(methodBody($confSrc, 'bootpinrevoke'), 'HTTP_METHOD_NOT_ALLOWED')
);
$t->check(
    'the settings page bounds the length to 4..8 and the lifetime to 1..1440',
    false !== strpos($confSrc, "'FOG_BOOT_PIN_LENGTH' => ['min' => 4, 'max' => 8]")
    && false !== strpos($confSrc, "'FOG_BOOT_PIN_MINUTES' => ['min' => 1, 'max' => 1440]")
);
// The grid shows text people typed (a session name, an account name).
$pinJs = $src('management/js/fog/about/fog.about.bootpins.js');
preg_match('/columns:\s*\[(.*?)\]\s*\}\);/s', $pinJs, $cm);
$cols = $cm[1] ?? '';
$t->check(
    'the Boot PINs grid has its six columns',
    6 === substr_count($cols, '$.escapedColumn(')
);
$t->check(
    'and every one is escaped: no column is a bare {data: ...}',
    '' !== $cols && !preg_match('/\{\s*data\s*:/', $cols)
);
foreach (['target', 'requestedBy'] as $col) {
    $t->check(
        "the free-text column $col goes through \$.escapedColumn",
        false !== strpos($cols, "\$.escapedColumn('$col')")
    );
}

// No raw superglobal in the page that holds the PIN and token handlers.
$t->check(
    'FOGConfigurationPage reads remitems from no raw superglobal',
    0 === preg_match('/\$_(POST|GET|REQUEST)\[\'remitems\'\]/', $confSrc)
);
$t->check(
    'remitems is read with FILTER_REQUIRE_ARRAY, once, for all three handlers',
    1 === substr_count($confSrc, "'remitems' => ['flags' => FILTER_REQUIRE_ARRAY]")
    && 3 === substr_count($confSrc, 'self::_postedRemItems()')
);

// Revoking must not go through the capped list.
$mgrSrc = $src('src/Managers/BootPinManager.php');
$t->check(
    'revokeMany() asks canSee() per id and does not call listing()',
    false !== strpos(methodBody($mgrSrc, 'revokeMany'), '$this->canSee($id)')
    && false === strpos(methodBody($mgrSrc, 'revokeMany'), 'listing(')
);
$t->check(
    'canSee() reads the PIN row and checks its session, with no LIMIT',
    false !== strpos(methodBody($mgrSrc, 'canSee'), 'FROM `bootPins`')
    && false !== strpos(methodBody($mgrSrc, 'canSee'), '$this->sessionVisible(')
    && false === strpos(methodBody($mgrSrc, 'canSee'), 'LIMIT')
);

// The site-scope check lives in one place.
$t->check(
    'issueForSession() checks the session is visible, answering 404',
    false !== strpos(methodBody($pinSrc, 'issueForSession'), 'self::sessionInScope(')
);
$t->check(
    'the site-scope test exists once, in BootPin::sessionInScope()',
    false !== strpos(methodBody($pinSrc, 'sessionInScope'), "Route::getIds('multicastsession'")
    && 1 === substr_count($pinSrc, "getIds('multicastsession'")
    && 0 === substr_count($src('src/Managers/BootPinManager.php'), "getIds('multicastsession', [")
);
$t->check(
    'and the manager seam delegates to it',
    false !== strpos(methodBody($src('src/Managers/BootPinManager.php'), 'sessionVisible'), 'BootPin::sessionInScope(')
);
$t->check(
    'and the route and the page no longer carry a copy of it',
    false === strpos(methodBody($routeSrc, 'multicastSessionPin'), "getIds('multicastsession'")
    && false === strpos(methodBody($taskSrc, 'requestpinPost'), 'getIds(')
);

// One atomic statement counts a wrong PIN.
$rec = methodBody($pinSrc, 'recordFailure');
$t->check(
    'recordFailure() is one INSERT ... ON DUPLICATE KEY UPDATE',
    1 === substr_count($rec, '$DB->query(')
    && false !== strpos($rec, 'ON DUPLICATE KEY UPDATE')
    && false !== strpos($rec, '`bpfCount` + 1')
    && false === strpos($rec, 'INSERT IGNORE')
);

// The reason a matched PIN was refused is in the audit text.
$refusedBody = methodBody($menuSrc, '_pinRefused');
$t->check(
    'a refusal after a match says "matched but refused" and "not counted"',
    false !== strpos($refusedBody, 'matched but refused: %s; not counted as a wrong PIN')
    && false !== strpos($menuSrc, "'requester lost permission to start multicast tasks'")
    && false !== strpos($menuSrc, "'session not joinable'")
);
$t->check(
    'the Boot PINs page is in the FOG Configuration menu',
    false !== strpos($src('src/Base/FOGPage.php'), "'bootpins' => _('Boot PINs')")
);
$t->check(
    'the audit types exist',
    1 === preg_match(
        "/BOOTPIN_ISSUED = 'bootpin\.issued'.*BOOTPIN_REVOKED = 'bootpin\.revoked'"
        . ".*BOOTPIN_USED = 'bootpin\.used'.*BOOTPIN_REJECTED = 'bootpin\.rejected'/s",
        $src('src/Audit/Audit.php')
    )
);

$t->finish();
