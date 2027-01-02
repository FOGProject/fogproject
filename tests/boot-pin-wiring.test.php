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
require_once __DIR__ . '/lib/route-source.php';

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
$routeSrc = fogRouteSource();
// The handlers, which send the status. The services return the data.
$handlerSrc = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Router/Route.php');
$taskSrc = $src('src/Pages/TaskManagement.php');
$confSrc = $src('src/Pages/FOGConfigurationPage.php');
// The Boot PINs page moved to its own node; the PIN settings stayed with the
// FOG Settings meta in FOGConfigurationPage.
$pinPage = $src('src/Pages/BootPinManagement.php');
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
            "Boot PINs sub $sub needs task.task (post=" . (int)$isPost . ')',
            'task.task' === Authorization::resolvePagePermission('bootpins', $sub, $isPost)
        );
    }
}
// The default page of the node, reached as '' (the sidebar) and 'list'.
foreach (['', 'list'] as $sub) {
    foreach ([true, false] as $isPost) {
        $t->check(
            "Boot PINs default page '$sub' needs task.task (post=" . (int)$isPost . ')',
            'task.task' === Authorization::resolvePagePermission('bootpins', $sub, $isPost)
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
        '/self::printer\(\$issued, HTTPResponseCodes::HTTP_CREATED\)/',
        methodBody($handlerSrc, 'multicastSessionPin')
    )
    && false === strpos(methodBody($handlerSrc, 'multicastSessionPin'), 'http_response_code(')
);
$t->check(
    'and checks the object scope',
    false !== strpos(methodBody($routeSrc, 'multicastSessionPin'), "assertApiObjectScope('multicastsession'")
);

// ---------------------------------------------------------------------------
// 3. The schema step.
// ---------------------------------------------------------------------------
$version = [];
preg_match("/define\('FOG_SCHEMA', (\d+)\)/", $src('src/Base/System.php'), $version);
// A later step may follow, so pin "at least" (a "last step" pin breaks on
// every new step), and read each step from its marker to the next one.
$t->check('FOG_SCHEMA is 483 or later', (int)($version[1] ?? 0) >= 483);
// Step 482: the administrator's maximum, and the reworded default.
$step482 = '';
if (preg_match('/\/\/ 482\n(\$this->schema\[\] = \[.*?)\n\/\/ 483\n/s', $schema, $m)) {
    $step482 = $m[1];
}
$t->check('step 482 was found', '' !== $step482);
$t->check(
    'step 482 inserts FOG_BOOT_PIN_MAX_MINUTES at 1440 in Multicast Settings, keeping a value already set',
    false !== strpos($step482, 'INSERT IGNORE INTO `globalSettings`')
    && false !== strpos($step482, "('FOG_BOOT_PIN_MAX_MINUTES'")
    && false !== strpos($step482, "','1440','Multicast Settings')")
);
$t->check(
    'step 482 rewords the FOG_BOOT_PIN_MINUTES description, which no longer says 1 thru 1440',
    false !== strpos($step482, 'UPDATE `globalSettings` SET `settingDesc`')
    && false !== strpos($step482, "WHERE `settingKey` = 'FOG_BOOT_PIN_MINUTES'")
    // The PHP string joins and layout removed, so the text is matched as
    // written for a person, not as it is wrapped in the source.
    && false !== strpos(preg_replace('/"\s*\.\s*"/', '', $step482), '1 thru FOG_BOOT_PIN_MAX_MINUTES')
    && false === strpos(preg_replace('/"\s*\.\s*"/', '', $step482), 'thru 1440')
);
$t->check(
    'step 482 changes no table',
    !preg_match('/CREATE TABLE|ALTER TABLE|ADD COLUMN/i', $step482)
);
// Step 480 runs from its marker to the 481 marker.
$step = '';
if (preg_match('/\/\/ 480\n(\$this->schema\[\] = \[.*?)\n\/\/ 481\n/s', $schema, $m)) {
    $step = $m[1];
}
$t->check('step 480 was found', '' !== $step);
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
// The part both scopes share: refuse the item, read the PIN, count a wrong
// one, answer a locked key.
$resolve = methodBody($menuSrc, '_pinResolve');
$t->check('bootPin() exists', '' !== $boot);
$t->check('_pinResolve() exists', '' !== $resolve);
$t->check(
    'the item is refused for a host that may not see it, before the PIN is read',
    false !== strpos($resolve, '_refuseUnregistered($itemName)')
    && strpos($resolve, '_refuseUnregistered($itemName)') < strpos($resolve, "requestParam('bootpin'")
);
$t->check(
    'and a session PIN is looked up in the session scope against fog.multijoinpin',
    1 === preg_match(
        "/_pinResolve\(\s*BootPin::SCOPE_SESSION,\s*'fog.multijoinpin'\s*\)/",
        $boot
    )
);
$t->check(
    'bootPin() and _pinResolve() read no username and no password',
    !preg_match('/username|password|authenticateOnly/', $boot . $resolve)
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
    'the join passes the requester as the task owner, and as the scope account',
    1 === preg_match('/\$this->multijoin\(\s*\(int\)\$row\[\'targetID\'\],\s*\(string\)\$requester->get\(\'name\'\),\s*\(int\)\$requester->get\(\'id\'\)\s*\)/', $boot)
);
$t->check(
    'multijoin() takes the owner and falls back to the account that signed in',
    false !== strpos(methodBody($menuSrc, 'multijoin'), "null === \$username")
    && false !== strpos(methodBody($menuSrc, 'multijoin'), '$this->_signedInName')
);
$t->check(
    'multijoin() passes the owner on for a host with no record',
    false !== strpos(methodBody($menuSrc, 'multijoin'), '$this->falseTasking($MultiSess, false, $username)')
);
$t->check('bootPin() audits BOOTPIN_USED', false !== strpos($boot, 'Audit::BOOTPIN_USED'));
$t->check(
    '_pinResolve() audits BOOTPIN_REJECTED for a wrong and a locked PIN',
    2 === substr_count($resolve, 'Audit::BOOTPIN_REJECTED')
);
$t->check(
    'and _pinRefused() audits one for a refusal after a match',
    1 === substr_count(methodBody($menuSrc, '_pinRefused'), 'Audit::BOOTPIN_REJECTED')
);
$t->check(
    'a rejection is DENIED and from the boot-pin source',
    substr_count($resolve, "'outcome' => Audit::DENIED") + substr_count(methodBody($menuSrc, '_pinRefused'), "'outcome' => Audit::DENIED") >= 3
    && substr_count($resolve, "'authSource' => 'boot-pin'") + substr_count($boot, "'authSource' => 'boot-pin'") >= 3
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
    1 === preg_match(
        "/Authorization::assertPermission\(\s*'task\.task'/",
        methodBody($pinSrc, 'issueForSession')
    )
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
    false !== strpos($resolve, 'self::$remoteaddr')
    && !preg_match('/X_FORWARDED|HTTP_X/', $boot . $resolve . $pinSrc)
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
    "titleLines('Join this multicast session?')",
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
    'names go through _nameSafe(), the image name in the text it shares',
    1 === substr_count($confirm, '_nameSafe(')
    && 1 === substr_count($confirm, '_sessionImageText($session)')
    && 1 === substr_count(methodBody($menuSrc, '_sessionImageText'), '_nameSafe(')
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
    false !== strpos($taskJs, '{sessionid: pinSessionId}')
    && false === strpos($taskJs, '{id: pinSessionId}')
);
// The Content Security Policy refuses an inline handler.
$t->check(
    'the PIN modal markup and JS carry no inline event handler',
    0 === preg_match(
        '/\bon(click|change|submit|load|error|focus|blur|key\w+|mouse\w+)\s*=/i',
        methodBody($taskSrc, '_bootPinModal') . $taskJs
        . $src('management/js/fog/bootpins/fog.bootpins.list.js')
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
    'the Request PIN button and the modal are both gated on task.task and the Multi-Cast type',
    false !== strpos(methodBody($taskSrc, '_paneButtons'), "if ('activemulticast' === \$sub && self::_mayTaskMulticast()) {")
    && false !== strpos(methodBody($taskSrc, '_tabbed'), "if (self::_mayTaskMulticast()) {\n            echo \$this->_bootPinModal();")
    && false !== strpos(methodBody($taskSrc, '_mayTaskMulticast'), "Authorization::can('task.task')")
    && false !== strpos(methodBody($taskSrc, '_mayTaskMulticast'), 'Authorization::canTaskType(TaskType::MULTICAST)')
);
$t->check(
    'the JS has no Request PIN column: the button below the rows opens the modal for the one selected session',
    false !== strpos($taskJs, "var pinModal = \$('#boot-pin-modal');")
    && false === strpos($taskJs, 'if (pinModal.length) {')
    && false !== strpos($taskJs, "\$('#multicast').on('click', '.request-pin'")
);
$t->check(
    'the JS clears the PIN when the modal closes',
    1 === preg_match("/hidden\.bs\.modal', function\(\) \{\s*\\\$\('#boot-pin-value'\)\.val\(''\);/", $taskJs)
);
foreach (['bootpinlistPost', 'bootpinrevokePost'] as $post) {
    $body = methodBody($pinPage, $post);
    $t->check("$post checks auth and CSRF", false !== strpos($body, 'self::checkAuthAndCSRF();'));
    $t->check("$post checks task.task", false !== strpos($body, "Authorization::refuses('task.task')"));
}
$t->check(
    'bootpinrevoke() is the base anchor and refuses a GET',
    false !== strpos(methodBody($pinPage, 'bootpinrevoke'), 'HTTP_METHOD_NOT_ALLOWED')
);
$t->check(
    'the settings page bounds the length to 4..8 and both minute settings to 1 or more, with no developer maximum',
    false !== strpos($confSrc, "'FOG_BOOT_PIN_LENGTH' => ['min' => 4, 'max' => 8]")
    && false !== strpos($confSrc, "'FOG_BOOT_PIN_MINUTES' => ['min' => 1, 'max' => PHP_INT_MAX]")
    && false !== strpos($confSrc, "'FOG_BOOT_PIN_MAX_MINUTES' => ['min' => 1, 'max' => PHP_INT_MAX]")
    && false === strpos($confSrc, "'max' => 1440")
);
// The grid shows text people typed (a session name, an account name).
$pinJs = $src('management/js/fog/bootpins/fog.bootpins.list.js');
preg_match('/columns:\s*\[(.*?)\]\s*\}\);/s', $pinJs, $cm);
$cols = $cm[1] ?? '';
$t->check(
    'the Boot PINs grid has its eight text columns',
    8 === substr_count($cols, '$.escapedColumn(')
);
// The Mode column (#2639): Unattended or Interactive for an image PIN,
// blank for a session PIN, between State and the Reveal PIN column, so the
// Created sort index does not move.
$t->check(
    'the Boot PINs grid shows Mode after State, and the page heads it Mode',
    1 === preg_match("/\\$\\.escapedColumn\\('state'\\),\\s*(\\/\\/[^\\n]*\\s*)*\\$\\.escapedColumn\\('mode'\\),/", $cols)
    && 1 === preg_match("/_\\('State'\\),\\s*(\\/\\/[^\\n]*\\s*)*_\\('Mode'\\),/", $pinPage)
    && false !== strpos($pinJs, "order: [[3, 'desc']]")
);
$t->check(
    'bootpinlistPost() sends mode: Unattended or Interactive for an image PIN, blank otherwise',
    1 === preg_match(
        '/\'mode\' => \$isImage\s*\?\s*\(\$pin\[\'unattended\'\] \? _\(\'Unattended\'\) : _\(\'Interactive\'\)\)\s*:\s*\'\',/',
        methodBody($pinPage, 'bootpinlistPost')
    )
);
$t->check(
    'BootPinManager::listing() selects bpUnattended and returns it as unattended',
    false !== strpos(methodBody($src('src/Managers/BootPinManager.php'), 'listing'), '`p`.`bpUnattended`')
    && false !== strpos(
        methodBody($src('src/Managers/BootPinManager.php'), 'listing'),
        '\'unattended\' => (int)($row[\'bpUnattended\'] ?? 0) > 0'
    )
);
// The eighth is the PIN column: plain text saying whether the PIN can be
// revealed. Reveal PIN is a button below the rows, so no column renders markup.
$t->check(
    'and no column builds markup: the PIN column is escaped text, Reveal PIN is a button below the rows',
    0 === preg_match_all('/\{\s*data\s*:/', $cols)
    && false !== strpos($cols, "\$.escapedColumn('reveal')")
    && false === strpos($pinJs, 'bootpin-reveal')
    && false !== strpos($pinJs, "\$('#bootpinReveal')")
);
// The second column holds a session or an image, so its header names neither.
$t->check(
    'the Boot PINs grid heads its second column Target, not Session',
    1 === preg_match("/_\('Scope'\),\s*(?:\/\/[^\n]*\s*)?_\('Target'\),/", $pinPage)
);
foreach (['target', 'requestedBy'] as $col) {
    $t->check(
        "the free-text column $col goes through \$.escapedColumn",
        false !== strpos($cols, "\$.escapedColumn('$col')")
    );
}

// No raw superglobal in the page that holds the PIN and token handlers.
$t->check(
    'the Boot PINs page reads remitems from no raw superglobal',
    0 === preg_match('/\$_(POST|GET|REQUEST)\[\'remitems\'\]/', $pinPage)
);
// The one reader is FOGPage::postedRemItems(), hoisted there when the API
// token and webhook pages left FOGConfigurationPage. Its callers are spread
// over four files now: the Boot PIN handler, the two Deleted Menu Items
// handlers (restore and delete permanently, #2445) on IpxeManagement, the two
// API token handlers, and the webhook delete handler.
$t->check(
    'remitems is read with FILTER_REQUIRE_ARRAY, once, for all seven handlers',
    1 === substr_count($src('src/Base/FOGPage.php'), "'remitems' => ['flags' => FILTER_REQUIRE_ARRAY]")
    && 0 === substr_count($confSrc, "'remitems' => ['flags' => FILTER_REQUIRE_ARRAY]")
    && 0 === substr_count($confSrc, 'self::postedRemItems()')
    && 7 === substr_count($pinPage, 'self::postedRemItems()')
        + substr_count($src('src/Pages/IpxeManagement.php'), 'self::postedRemItems()')
        + substr_count($src('src/Pages/ApiTokenManagement.php'), 'self::postedRemItems()')
        + substr_count($src('src/Pages/WebhookManagement.php'), 'self::postedRemItems()')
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
    'issueForSession() checks the session and its hosts, answering 404',
    false !== strpos(methodBody($pinSrc, 'issueForSession'), 'self::requireSession(')
);
$t->check(
    'the site-scope test exists once, in BootPin::sessionInScope()',
    false !== strpos(methodBody($pinSrc, 'sessionInScope'), "Route::getIds('multicastsession'")
    && 1 === substr_count($pinSrc, "getIds('multicastsession'")
    && 0 === substr_count($src('src/Managers/BootPinManager.php'), "getIds('multicastsession', [")
);
$t->check(
    'and the manager seam delegates to it',
    false !== strpos(methodBody($src('src/Managers/BootPinManager.php'), 'sessionVisible'), 'BootPin::mayUseSession(')
    && false !== strpos(methodBody($pinSrc, 'mayUseSession'), 'self::sessionInScope(')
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
    'the Boot PINs page is in the sidebar menu',
    1 === preg_match(
        "/'bootpins' => \[\s*_\('Boot PINs'\)/",
        $src('src/Base/FOGPage.php')
    )
);
$t->check(
    'the audit types exist',
    1 === preg_match(
        "/BOOTPIN_ISSUED = 'bootpin\.issued'.*BOOTPIN_REVOKED = 'bootpin\.revoked'"
        . ".*BOOTPIN_USED = 'bootpin\.used'.*BOOTPIN_REJECTED = 'bootpin\.rejected'/s",
        $src('src/Audit/Audit.php')
    )
);

// ---------------------------------------------------------------------------
// 6. The image scope (#2213): Deploy Image by PIN.
// ---------------------------------------------------------------------------
$imgSrc = $src('src/Pages/ImageManagement.php');
$imgJs = $src('management/js/fog/image/fog.image.edit.js');
$hostSrc = $src('src/Items/Host.php');

// Permissions, through the real resolvers.
$t->check(
    'POST /image/{id}/pin needs task.task',
    'task.task' === Authorization::resolveApiPermission('imagepin')
);
$t->check(
    'the image Request PIN sub needs task.task on POST',
    'task.task' === Authorization::resolvePagePermission('image', 'requestpin', true)
);
$t->check(
    'and on GET, so a viewer reaches nothing',
    'task.task' === Authorization::resolvePagePermission('image', 'requestpin', false)
);

// The route.
$t->check(
    'the route is registered under the name the permission table knows',
    false !== strpos($routeSrc, "'/image/[i:id]/pin', [__CLASS__, 'imagePin'], 'imagepin'")
);
$t->check(
    'the image request route answers 201 through printer(), as the session route does',
    1 === preg_match(
        '/self::printer\(\$issued, HTTPResponseCodes::HTTP_CREATED\)/',
        methodBody($handlerSrc, 'imagePin')
    )
    && false === strpos(methodBody($handlerSrc, 'imagePin'), 'http_response_code(')
);
$t->check(
    'and checks the object scope, then asks BootPin::issueForImage()',
    false !== strpos(methodBody($routeSrc, 'imagePin'), "assertApiObjectScope('image'")
    && false !== strpos(methodBody($routeSrc, 'imagePin'), 'BootPin::issueForImage(')
);
$t->check(
    'a request is not a new REST class either',
    !in_array('image/pin', array_map('strtolower', Route::$validClasses), true)
);

// The OpenAPI document, built for real.
$doc = \FOG\Router\OpenAPI::document();
$op = $doc['paths']['/image/{id}/pin']['post'] ?? [];
$t->check('the OpenAPI document describes POST /image/{id}/pin', [] !== $op);
$t->check(
    'with the permission the router requires',
    'task.task' === ($op['x-fog-permission'] ?? '')
);
$t->check(
    'and a 201, a 404 and a 409',
    isset($op['responses']['201'], $op['responses']['404'], $op['responses']['409'])
);
$t->check(
    'the 201 carries id, pin and expires',
    ['id', 'pin', 'expires'] === array_keys(
        $op['responses']['201']['content']['application/json']['schema']['properties'] ?? []
    )
);
$t->check(
    'its operation id is its own, and differs from the session route\'s',
    'Image_IssuePin' === ($op['operationId'] ?? '')
    && 'Multicastsession_IssuePin' === ($doc['paths']['/multicastsession/{id}/pin']['post']['operationId'] ?? '')
);

// The schema step.
$step481 = '';
if (preg_match('/\/\/ 481\n(\$this->schema\[\] = \[.*?)\n\/\/ 482\n/s', $schema, $m)) {
    $step481 = $m[1];
}
$t->check('step 481 was found', '' !== $step481);
$t->check('step 481 is the Deploy Image by PIN row', false !== strpos($step481, "':name' => 'fog.deployimagepin'") && false !== strpos($step481, "':desc' => 'Deploy Image by PIN'"));
$t->check(
    'it takes the regMenu of the item that deploys with a login',
    false !== strpos($step481, "[':name' => 'fog.deployimage']")
    && false !== strpos($step481, "\$regOnly = (string)\$deploy['pxeRegOnly']")
);
$t->check('and is not inserted twice', false !== strpos($step481, "if ((int)(is_array(\$exists)"));
$t->check(
    'the script asks for the PIN with read and posts imagePinDeploy',
    false !== strpos($step481, "'read bootpin'")
    && false !== strpos($step481, "'param bootpin \${bootpin}'")
    && false !== strpos($step481, "'param imagePinDeploy 1'")
);
$t->check(
    'and posts no username, no password and no login',
    1 === preg_match('/\$params = (.*?);\n        for/s', $step481, $pm)
    && !preg_match('/username|password|login/', $pm[1])
);
$t->check(
    'and the same MAC lines as the other items: macboot and net1 to net7',
    false !== strpos($step481, "'isset \${netX/mac} && param macboot \${netX/mac} ||'")
    && false !== strpos($step481, 'for ($nic = 1; $nic <= 7; $nic++)')
);
$t->check(
    'it adds no table and no column',
    !preg_match('/CREATE TABLE|ALTER TABLE|ADD COLUMN/i', $step481)
);
$expected = $src('commons/schema-expected.php');
$t->check(
    'and the schema manifest does not mention it: the step adds a pxeMenu row only',
    false === strpos($expected, 'deployimagepin')
);

// The iPXE side.
$imgBoot = methodBody($menuSrc, 'bootPinImage');
$t->check('bootPinImage() exists', '' !== $imgBoot);
$t->check(
    'bootPin() sends an image post to it before the session branch',
    1 === preg_match(
        "/hasRequestParam\('imagePinDeploy'\)\s*\|\|\s*self::hasRequestParam\('imagePinConfirm'\)\s*\)\s*\{\s*\\\$this->bootPinImage\(\);\s*return;/",
        $boot
    )
    && strpos($boot, 'bootPinImage()') < strpos($boot, '_pinResolve(')
);
$t->check(
    'an image PIN is looked up in the image scope, against fog.deployimagepin',
    1 === preg_match(
        "/_pinResolve\(BootPin::SCOPE_IMAGE, 'fog.deployimagepin'\)/",
        $imgBoot
    )
);
$t->check(
    'bootPinImage() reads no username and no password',
    !preg_match('/username|password|authenticateOnly/', $imgBoot)
);
$t->check('it re-checks task.task', false !== strpos($imgBoot, "->can('task.task')"));
$t->check(
    'and the Deploy task type, for the requester',
    false !== strpos($imgBoot, 'Authorization::canTaskType(')
    && false !== strpos($imgBoot, 'TaskType::DEPLOY')
    && false !== strpos($imgBoot, "(int)\$requester->get('id')")
);
$t->check('and that the requester can sign in at all (not API only)', false !== strpos($imgBoot, '$requester->isAPIOnly()'));
$t->check(
    'and that the image exists, is enabled and is in the requester\'s scope',
    false !== strpos($imgBoot, '!$image->isValid()')
    && false !== strpos($imgBoot, "!\$image->get('isEnabled')")
    && 1 === preg_match(
        "/BootPin::imageInScope\(\s*\(int\)\\\$row\['targetID'\],\s*\(int\)\\\$requester->get\('id'\)\s*\)/",
        $imgBoot
    )
);
$t->check(
    'every refusal goes through _pinRefused() in the image scope',
    4 === substr_count($imgBoot, '_pinRefused(')
    && 4 === preg_match_all('/_pinRefused\([^;]*BootPin::SCOPE_IMAGE\s*\);/s', $imgBoot)
);
// #3158 U5a: a PIN acts with its requester's authority, so a disabled
// requester's PIN stops, in both scopes.
$t->check(
    'a disabled requester is refused, in the image scope',
    1 === preg_match("/\\\$requester->isDisabled\(\)\)\s*\{\s*\\\$this->_pinRefused\(\s*\\\$row,\s*\\\$mac,\s*'requester account is disabled'/s", $imgBoot)
);
$t->check(
    'and in the session scope',
    1 === preg_match("/\\\$requester->isDisabled\(\)\)\s*\{\s*\\\$this->_pinRefused\(\s*\\\$row,\s*\\\$mac,\s*'requester account is disabled'/s", $boot)
);
$t->check(
    'the host must be in the requester\'s site scope, before the confirm (#2641)',
    1 === preg_match(
        "/_hostOutOfScope\(\s*\(int\)\\\$requester->get\('id'\)\s*\).*?_pinImageConfirm/s",
        $imgBoot
    )
);
$t->check('a use is audited as BOOTPIN_USED, by the requester', false !== strpos($imgBoot, 'Audit::BOOTPIN_USED') && false !== strpos($imgBoot, "'createdBy' => (string)\$requester->get('name')"));
$t->check(
    'the task is made for the requester\'s name',
    1 === preg_match(
        // The third argument is #2640: an unattended PIN never asks for the
        // target disk.
        "/\\\$this->deployImagePin\(\s*\\\$image,\s*\(string\)\\\$requester->get\('name'\),\s*!\\\$unattended\s*\)/",
        $imgBoot
    )
);
$deployBody = methodBody($menuSrc, 'deployImagePin');
$t->check('deployImagePin() exists', '' !== $deployBody);
$t->check(
    'it does not use setTasking(), which sets the host\'s imageID',
    false === strpos($deployBody, 'setTasking(')
    && false === strpos($deployBody, "'imageID'")
    && false === strpos($deployBody, '->set(')
);
$t->check(
    'it hands createImagePackage() the PIN\'s image as the trailing argument',
    1 === preg_match(
        // Then the disk-select mode (#2640), the 19th argument.
        '/NodeAddress::FAMILY_AUTO,\s*0,\s*\(int\)\$Image->get\(\'id\'\),\s*\$askDisk \? \$this->_consoleDiskSelect\(\$Image\) : 0\s*\);/',
        $deployBody
    )
);
$t->check(
    'an unregistered or pending host goes through falseTasking() with the owner',
    false !== strpos($deployBody, "!self::\$Host->isValid() || self::\$Host->get('pending')")
    && false !== strpos($deployBody, "falseTasking('', \$Image, \$username, \$askDisk)")
);
$t->check(
    'falseTasking() takes the owner, and falls back to the account that signed in',
    1 === preg_match(
        '/function falseTasking\(\s*\$mc = false,\s*\$Image = false,\s*\$username = null,\s*\$askDisk = true\s*\)/',
        $menuSrc
    )
    && false !== strpos(methodBody($menuSrc, 'falseTasking'), "null === \$username")
    && false !== strpos(methodBody($menuSrc, 'falseTasking'), '$this->_signedInName')
);
$confirmImg = methodBody($menuSrc, '_pinImageConfirm');
foreach ([
    "titleLines('Deploy this image?')",
    "'item --key d pindeploy Deploy'",
    "'item --key b pinback Back'",
    "'choose --default pindeploy pinchoice || goto pinback'",
    "'param bootpin \${bootpin}'",
    "'param imagePinConfirm 1'",
    "'clear bootpin'",
] as $needle) {
    $t->check("the image confirm script has $needle", false !== strpos($confirmImg, $needle));
}
$t->check(
    'its names go through _nameSafe(), the image and the OS',
    2 === substr_count($confirmImg, '_nameSafe(')
);
$t->check(
    'its facts are `item --gap` lines, never echo',
    3 === substr_count($confirmImg, "'item --gap ") && 0 === substr_count($confirmImg, "'echo ")
);

// The host's own image is never changed by the task.
$t->check(
    'Host::createImagePackage() keeps the image, disk and firmware parameters before the optional archive generation',
    1 === preg_match(
        '/\$family = NodeAddress::FAMILY_AUTO,\s*\$imageID = 0,\s*\$taskImageID = 0,\s*\$diskSelect = false,\s*\$firmwareFirst = false,\s*\?int \$archiveGeneration = null,\s*\?callable \$guard = null,\s*\?int \$captureImageID = null\s*\) \{/',
        $hostSrc
    )
);
$t->check(
    'a picked image applies to a unicast Deploy, and to a capture from the boot menu',
    false !== strpos($hostSrc, '$isUnicastDeploy = $TaskType->isDeploy && !$TaskType->isMulticast;')
    && false !== strpos($hostSrc, '$chosenImageID = $captureImageID ?? ($isUnicastDeploy ? (int)$taskImageID : 0);')
);
$t->check(
    'the task checks run against the picked image',
    false !== strpos($hostSrc, '$Image = $chosenImageID > 0')
    && false !== strpos($hostSrc, '? new Image($chosenImageID)')
);
$t->check(
    'the host\'s imageID is not touched for a picked image: the restore block is skipped',
    1 === preg_match('/if \(\$chosenImageID < 1\) \{\s*\$imageTaskImgID = \$this->get\(\'imageID\'\);/', $hostSrc)
);
$t->check(
    'the task row names the picked image',
    1 === preg_match(
        '/\$Task->set\(\s*\'imageID\',\s*\$chosenImageID > 0 \? \$chosenImageID : \$this->get\(\'imageID\'\)\s*\);/',
        $hostSrc
    )
);
// Slot 18 is $replaceTaskIDs on a Group and $taskImageID on a Host. Count the
// arguments of every ->createImagePackage( call by token, so a comma in a
// comment or a nested call does not count.
$packageArgCounts = [];
foreach (glob($web . '/src/{*,*/*}.php', GLOB_BRACE) as $file) {
    $tokens = token_get_all((string)file_get_contents($file));
    $n = count($tokens);
    for ($i = 0; $i < $n - 2; $i++) {
        if (!is_array($tokens[$i]) || T_OBJECT_OPERATOR !== $tokens[$i][0]
            || !is_array($tokens[$i + 1]) || 'createImagePackage' !== $tokens[$i + 1][1]
            || '(' !== $tokens[$i + 2]
        ) {
            continue;
        }
        $depth = 1;
        $args = 0;
        $seen = false;
        for ($j = $i + 3; $depth > 0 && $j < $n; $j++) {
            $tok = $tokens[$j];
            if (is_array($tok)) {
                if (!in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    $seen = true;
                }
                continue;
            }
            if (in_array($tok, ['(', '[', '{'], true)) {
                $depth++;
                $seen = true;
            } elseif (in_array($tok, [')', ']', '}'], true)) {
                $depth--;
            } elseif (',' === $tok && 1 === $depth) {
                $args++;
            } else {
                $seen = true;
            }
        }
        // ADR 0066: a Route<Concern> class counts as the router.
        $key = preg_match('#/src/Router/Route\w+\.php$#', $file) ? 'Route.php' : basename($file);
        $packageArgCounts[$key][] = $seen ? $args + 1 : 0;
    }
}
$wide = [];
foreach ($packageArgCounts as $file => $counts) {
    foreach ($counts as $count) {
        if ($count > 17) {
            $wide[$file][] = $count;
        }
    }
}
$t->check(
    'wide task calls keep their native argument slots, including the archived host batch',
    count($packageArgCounts) >= 6
    && [19, 21, 19] === ($wide['IpxeBootMenu.php'] ?? [])
    && [18] === ($wide['MulticastSession.php'] ?? [])
    && 1 === count($wide['GroupManagement.php'] ?? [])
    && 2 === count($wide['HostManagement.php'] ?? [])
    && [21] === ($wide['Host.php'] ?? [])
    // The host task call in TaskScheduler stays at 17; only the $gbased
    // branch is wide (tests/multicast-auto-speed-split.test.php pins it).
    && [21] === ($wide['TaskScheduler.php'] ?? [])
    && [23] === ($wide['ClientCapture.php'] ?? [])
    && 7 === count($wide)
);
$t->check(
    'the REST route sends $replaceTaskIDs only on the Group branch, as a spread',
    1 === preg_match(
        '/if \(\$class instanceof Group\) \{[^}]*\$packageArgs\[\] = \$replaceTaskIDs;[^}]*\}[^}]*?\$class->createImagePackage\(\.\.\.\$packageArgs\);/',
        $routeSrc
    )
    && 1 === count($packageArgCounts['Route.php'] ?? [])
    && 1 === $packageArgCounts['Route.php'][0]
);
// The branch above is not enough on its own: $replaceTaskIDs could also be
// put in the array literal, or appended before the branch. So, between the
// literal and the call, it is named exactly once (the Group append).
$argsRegion = '';
if (preg_match('/\$packageArgs = \[(.*?)\$class->createImagePackage\(\.\.\.\$packageArgs\);/s', $routeSrc, $m)) {
    // Code only: the Group branch's comment names the variable too.
    $argsRegion = preg_replace('#//[^\n]*#', '', $m[1]);
}
$t->check(
    'the REST route names $replaceTaskIDs once in its arguments: only in the Group append',
    '' !== $argsRegion && 1 === substr_count($argsRegion, '$replaceTaskIDs')
);

// The store.
$forImage = methodBody($pinSrc, 'issueForImage');
$t->check(
    'issueForImage() needs task.task',
    1 === preg_match("/Authorization::assertPermission\(\s*'task\.task'/", $forImage)
);
$t->check(
    'and the Deploy task type',
    false !== strpos($forImage, 'Authorization::assertTaskType(')
    && false !== strpos($forImage, 'TaskType::DEPLOY')
);
$t->check(
    'and checks the image is visible, answering 404',
    false !== strpos($forImage, 'self::imageInScope(')
    && false !== strpos($forImage, 'HTTP_NOT_FOUND')
);
$t->check(
    'and refuses a disabled image with 409',
    false !== strpos($forImage, "\$image->get('isEnabled')")
    && false !== strpos($forImage, 'HTTP_CONFLICT')
);
$t->check(
    'the site-scope test exists once, in BootPin::imageInScope()',
    false !== strpos(methodBody($pinSrc, 'imageInScope'), "Route::getIds('image'")
    && 1 === substr_count($pinSrc, "getIds('image'")
    && false !== strpos(methodBody($pinSrc, 'imageInScope'), "Authorization::objectInScope(")
);
$t->check(
    'and the manager seam delegates to it, so revoke is scope-aware',
    false !== strpos(methodBody($mgrSrc, 'imageVisible'), 'BootPin::imageInScope(')
    && false !== strpos(methodBody($mgrSrc, 'canSee'), '$this->imageVisible(')
);
$t->check(
    'the list joins the image name, hides an image the user cannot see',
    false !== strpos(methodBody($mgrSrc, 'listing'), '`i`.`imageName`')
    && false !== strpos(methodBody($mgrSrc, 'listing'), 'LEFT JOIN `images` `i`')
    && false !== strpos(methodBody($mgrSrc, 'listing'), '$images = array_flip($this->visibleImageIDs())')
    && false !== strpos(methodBody($mgrSrc, 'listing'), '!isset($images[(int)$row[\'bpTargetID\']])')
);
$t->check(
    'the Boot PINs page labels the scope Image and escapes the target in the grid',
    false !== strpos(methodBody($pinPage, 'bootpinlistPost'), "'image' === \$pin['scope'] ? _('Image')")
    && false !== strpos($cols, "\$.escapedColumn('target')")
);

// The page.
$t->check(
    'requestpinPost() reads imageid, not id',
    false !== strpos(methodBody($imgSrc, 'requestpinPost'), "INPUT_POST, 'imageid'")
    && false === strpos(methodBody($imgSrc, 'requestpinPost'), "INPUT_POST, 'id'")
);
$t->check(
    'the Request PIN click posts imageid, not id',
    false !== strpos($imgJs, '{imageid: Common.id}')
    && false === strpos($imgJs, '{id: Common.id}')
);
$t->check(
    'requestpinPost() checks auth and CSRF first, then asks BootPin::issueForImage()',
    1 === preg_match('/function requestpinPost\(\)\s*\{\s*self::checkAuthAndCSRF\(\);/', $imgSrc)
    && false !== strpos(methodBody($imgSrc, 'requestpinPost'), 'BootPin::issueForImage(')
);
$t->check(
    'requestpin() is the base anchor and refuses a GET',
    false !== strpos(methodBody($imgSrc, 'requestpin'), 'HTTP_METHOD_NOT_ALLOWED')
);
$t->check(
    'the tab is gated on task.task, and an edition (#3571) has none',
    1 === preg_match(
        "/if \(!\\\$isEdition && Authorization::can\('task.task'\)\) \{\s*\\\$tabData\[\] = \[\s*'name' => _\('Boot PIN'\),\s*'id' => 'image-bootpin'/",
        methodBody($imgSrc, 'edit')
    )
);
$t->check(
    'the dismiss button is an outline secondary on the left, and the request a primary on the right',
    false !== strpos(methodBody($imgSrc, '_bootPinModal'), "'btn btn-outline-secondary float-start'")
    && false !== strpos(methodBody($imgSrc, 'imageBootPin'), "'btn btn-primary float-end'")
);
$t->check(
    'the tab, its modal and its JS carry no inline event handler',
    0 === preg_match(
        '/\bon(click|change|submit|load|error|focus|blur|key\w+|mouse\w+)\s*=/i',
        methodBody($imgSrc, 'imageBootPin') . methodBody($imgSrc, '_bootPinModal') . $imgJs
    )
);
$t->check(
    'the PIN field selects on a bound click handler, and the JS clears the PIN when the modal closes',
    false !== strpos($imgJs, "pinModal.on('click', '#image-boot-pin-value'")
    && 1 === preg_match("/hidden\.bs\.modal', function\(\) \{\s*\\\$\('#image-boot-pin-value'\)\.val\(''\);/", $imgJs)
);
$t->check(
    'the tab holds no form, so nothing nests one inside the other',
    false === stripos(methodBody($imgSrc, 'imageBootPin') . methodBody($imgSrc, '_bootPinModal'), '<form')
);

// ---------------------------------------------------------------------------
// 6. The lifetime a requester chooses.
// ---------------------------------------------------------------------------
// The bounds live on BootPin once, and every consumer reads them from there.
$t->check(
    'the minimum is a constant, the default maximum is 1440, and there is no MAX_MINUTES policy constant',
    [1, 1440] === array_values(
        array_intersect_key(
            (new \ReflectionClass('FOG\Items\BootPin'))->getConstants(),
            ['MIN_MINUTES' => 1, 'DEFAULT_MAX_MINUTES' => 1]
        )
    )
    && !array_key_exists('MAX_MINUTES', (new \ReflectionClass('FOG\Items\BootPin'))->getConstants())
);
$t->check(
    'pinMinutes() and the validator read maxMinutes(), not a fixed number',
    false !== strpos(methodBody($pinSrc, 'pinMinutes'), 'self::maxMinutes()')
    && false !== strpos(methodBody($pinSrc, 'lifetimeMinutes'), 'self::maxMinutes()')
    && false !== strpos(methodBody($pinSrc, 'lifetimeMinutes'), 'HTTP_BAD_REQUEST')
);
// The check comes before any lookup in all three issuers.
foreach (['issue', 'issueForSession', 'issueForImage'] as $fn) {
    $t->check(
        "$fn() validates the lifetime first and hands it on",
        1 === preg_match(
            '/^\s*(\/\/[^\n]*\n\s*)*\$minutes = self::lifetimeMinutes\(\$minutes(, \$now)?\);/',
            methodBody($pinSrc, $fn)
        )
    );
}
$t->check(
    'issueForSession() and issueForImage() pass the lifetime to issue()',
    1 === preg_match('/self::issue\(\s*self::SCOPE_SESSION,.*?\$minutes\s*\)/s', methodBody($pinSrc, 'issueForSession'))
    && 1 === preg_match('/self::issue\(\s*self::SCOPE_IMAGE,.*?\$minutes,\s*true === \$unattended\s*\)/s', methodBody($pinSrc, 'issueForImage'))
);
// Both page handlers: empty means the default, text that is not an int is
// refused through the validator (false), never replaced by the default.
foreach ([['task', $taskSrc, 'issueForSession'], ['image', $imgSrc, 'issueForImage']] as $h) {
    $body = methodBody($h[1], 'requestpinPost');
    $t->check(
        "the {$h[0]} requestpinPost() reads POST minutes and passes it to {$h[2]}()",
        false !== strpos($body, "filter_input(INPUT_POST, 'minutes')")
        && 1 === preg_match('/BootPin::' . $h[2] . '\(.*?\$minutes(,\s*\$unattended)?\s*\)/s', $body)
    );
    $t->check(
        "the {$h[0]} handler sends '' to the default and a non-int to the validator",
        1 === preg_match(
            "/null === \\\$minutes \|\| '' === \\\$minutes\)\s*\?\s*null\s*:\s*filter_var\(\\\$minutes, FILTER_VALIDATE_INT\)/",
            $body
        )
    );
}
// The routes cannot run here, so that they hand the lifetime on is a source
// pin. What _pinMinutes() does with a body is run below.
$t->check(
    'the REST routes pass the body lifetime on, and share one php://input reader',
    false !== strpos(methodBody($routeSrc, 'multicastSessionPin'), 'self::_pinMinutes()')
    && false !== strpos(methodBody($routeSrc, 'imagePin'), 'self::_pinMinutes()')
    && false !== strpos(methodBody($routeSrc, '_pinMinutes'), 'self::_pinBody($malformed)')
    && 1 === preg_match('/(?:self|Route\w*)::_rawRequestBody\(\)/', methodBody($routeSrc, '_pinBody'))
    && false !== strpos(methodBody($routeSrc, '_requestBody'), 'self::_rawRequestBody()')
    && false !== strpos(methodBody($routeSrc, '_rawRequestBody'), "'php://input'")
    && false === strpos(methodBody($routeSrc, '_requestBody'), 'php://input')
    && false === strpos(methodBody($routeSrc, '_pinMinutes'), 'php://input')
);
/**
 * Serves php://input from a string, so Route's body reader can run.
 */
class PinFakeInput
{
    /** @var string the request body */
    public static $body = '';
    /** @var resource|null set by PHP */
    public $context;
    /** @var int read position */
    private $pos = 0;

    public function stream_open($path, $mode, $options, &$opened)
    {
        return 'php://input' === $path;
    }

    public function stream_read($count)
    {
        $out = substr(self::$body, $this->pos, $count);
        $this->pos += strlen($out);
        return $out;
    }

    public function stream_eof()
    {
        return $this->pos >= strlen(self::$body);
    }

    public function stream_stat()
    {
        return [];
    }
}
/**
 * Runs RouteImages::_pinMinutes() against a request body.
 *
 * @param string $body the raw body
 *
 * @return mixed what _pinMinutes() answered
 */
$pinMinutesFor = function ($body) {
    PinFakeInput::$body = $body;
    stream_wrapper_unregister('php');
    stream_wrapper_register('php', 'PinFakeInput');
    try {
        $m = new \ReflectionMethod('FOG\Router\RouteImages', '_pinMinutes');
        $m->setAccessible(true);
        return $m->invoke(null);
    } finally {
        stream_wrapper_restore('php');
    }
};
/**
 * Does BootPin refuse this value with a 400 and the one message?
 *
 * @param mixed $v the value _pinMinutes() produced
 *
 * @return bool
 */
$refused = function ($v) {
    try {
        \FOG\Items\BootPin::lifetimeMinutes($v);
    } catch (\Exception $e) {
        return 400 === $e->getCode()
            && 'A PIN lifetime must be 1 to 1440 minutes.' === $e->getMessage();
    }
    return false;
};
$t->check('no body means the default', null === $pinMinutesFor(''));
$t->check('a whitespace-only body means the default', null === $pinMinutesFor(" \n\t "));
$t->check('{} means the default', null === $pinMinutesFor('{}'));
$t->check('a body without minutes means the default', null === $pinMinutesFor('{"other":1}'));
$t->check('{"minutes":5} is 5', 5 === $pinMinutesFor('{"minutes":5}'));
$t->check('{"minutes":null} is refused', $refused($pinMinutesFor('{"minutes":null}')));
$t->check('{"minutes":"5"} is refused', $refused($pinMinutesFor('{"minutes":"5"}')));
$t->check('{"minutes":0} is refused', $refused($pinMinutesFor('{"minutes":0}')));
$t->check('{"minutes":1441} is refused', $refused($pinMinutesFor('{"minutes":1441}')));
$t->check('malformed JSON is refused, not the default', $refused($pinMinutesFor('{"minutes":')));
$t->check('text that is not JSON is refused', $refused($pinMinutesFor('minutes=5')));

// POST /image/{id}/pin takes an optional JSON boolean `unattended` (#2639).
// RouteImages::_pinUnattended() is run against each body: true, false, absent,
// and the values that must answer 400 rather than issue a PIN.
/**
 * Runs RouteImages::_pinUnattended() against a request body.
 *
 * @param string $body the raw body
 *
 * @return mixed true or false, or [code, message] when it threw
 */
$pinUnattendedFor = function ($body) {
    PinFakeInput::$body = $body;
    stream_wrapper_unregister('php');
    stream_wrapper_register('php', 'PinFakeInput');
    try {
        $m = new \ReflectionMethod('FOG\Router\RouteImages', '_pinUnattended');
        $m->setAccessible(true);
        return $m->invoke(null);
    } catch (\Exception $e) {
        return [$e->getCode(), $e->getMessage()];
    } finally {
        stream_wrapper_restore('php');
    }
};
$t->check('{"unattended":true} is true', true === $pinUnattendedFor('{"unattended":true}'));
$t->check(
    '{"minutes":30,"unattended":true} is true',
    true === $pinUnattendedFor('{"minutes":30,"unattended":true}')
);
$t->check('{"unattended":false} is false', false === $pinUnattendedFor('{"unattended":false}'));
$t->check('no body is false', false === $pinUnattendedFor(''));
$t->check('{} is false', false === $pinUnattendedFor('{}'));
$t->check('a body with only minutes is false', false === $pinUnattendedFor('{"minutes":5}'));
foreach (['"yes"', '1', '"true"', 'null', '0', '[]'] as $bad) {
    $t->check(
        "{\"unattended\":$bad} answers 400",
        [400, 'unattended must be true or false.'] === $pinUnattendedFor('{"unattended":' . $bad . '}')
    );
}
// Malformed JSON is refused by _pinMinutes(); this helper must not call it
// unattended.
$t->check('malformed JSON is not unattended', false === $pinUnattendedFor('{"unattended":tr'));
// imagePin() reads both before issuing, so a 400 stores nothing, and hands
// the flag on. The session route never reads it.
$imagePinBody = methodBody($routeSrc, 'imagePin');
$t->check(
    'imagePin() reads _pinUnattended() inside the try, before issueForImage(), and passes it on',
    1 === preg_match(
        '/try \{.*?\$unattended = self::_pinUnattended\(\);.*?BootPin::issueForImage\(.*?\$minutes,\s*\$unattended\s*\)/s',
        $imagePinBody
    )
    && strpos($imagePinBody, 'self::_pinUnattended()') < strpos($imagePinBody, '$issued = BootPin::issueForImage(')
);
$t->check(
    'multicastSessionPin() does not read unattended',
    false === strpos(methodBody($routeSrc, 'multicastSessionPin'), 'unattended')
    && false !== strpos(methodBody($routeSrc, '_pinUnattended'), 'self::_pinBody($malformed)')
);
// The OpenAPI body: the image route lists unattended, the session route
// does not.
$pinBody = new \ReflectionMethod('FOG\Router\OpenAPI', '_pinRequestBody');
$pinBody->setAccessible(true);
$imgProps = $pinBody->invoke(null, true)['content']['application/json']['schema']['properties'] ?? [];
$sesProps = $pinBody->invoke(null)['content']['application/json']['schema']['properties'] ?? [];
$t->check(
    'the OpenAPI image PIN body has minutes and a boolean unattended, default false',
    isset($imgProps['minutes'])
    && 'boolean' === ($imgProps['unattended']['type'] ?? '')
    && false === ($imgProps['unattended']['default'] ?? null)
);
$t->check(
    'the OpenAPI session PIN body has minutes and no unattended',
    isset($sesProps['minutes']) && !isset($sesProps['unattended'])
);
$openapiSrc = $src('src/Router/OpenAPI.php');
$t->check(
    'the image route uses the unattended body and 400 text, the session route the plain ones',
    1 === preg_match(
        "/'\/image\/\{id\}\/pin' => \[.*?_pinBadMinutes\(true\).*?_pinRequestBody\(true\)/s",
        $openapiSrc
    )
    && 1 === preg_match(
        "/'\/multicastsession\/\{id\}\/pin' => \[.*?_pinBadMinutes\(\)\].*?_pinRequestBody\(\)\s*\)/s",
        $openapiSrc
    )
);
// The two modals, rendered for real.
$renderModal = function ($class, $minutes, $max = null) {
    $cache = ['FOG_BOOT_PIN_MINUTES' => ['value' => (string)$minutes, 'ts' => time()]];
    if (null !== $max) {
        $cache['FOG_BOOT_PIN_MAX_MINUTES'] = ['value' => (string)$max, 'ts' => time()];
    }
    FogTestHarness::setStatic('FOGBase', '_settingsCache', $cache);
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
    $ref = new \ReflectionClass($class);
    $m = $ref->getMethod('_bootPinModal');
    $m->setAccessible(true);
    return (string)$m->invoke($ref->newInstanceWithoutConstructor());
};
foreach ([
    ['FOG\Pages\TaskManagement', 'boot-pin'],
    ['FOG\Pages\ImageManagement', 'image-boot-pin']
] as $m) {
    $html = $renderModal($m[0], 90);
    $p = $m[1];
    // The lifetime fields (#2638): a number, a unit, an optional exact
    // expiry and a preview line. The old minutes-only box is gone.
    $t->check(
        "{$m[1]} modal has the Lifetime number, empty, and no minutes-only box",
        1 === preg_match(
            '/<label for="' . $p . '-amount">Lifetime<\/label><div class="input-group">'
            . '<input type="number" class="form-control" id="' . $p . '-amount" min="0" step="any"'
            . ' data-enable-when=\'\{"' . $p . '-expires-at":\[""\]\}\'\/>/',
            $html
        )
        && false === strpos($html, 'id="' . $p . '-minutes"')
    );
    $t->check(
        "{$m[1]} modal has the unit select, minutes selected, all six units in order",
        1 === preg_match(
            '/<select class="form-select" id="' . $p . '-unit" aria-label="Unit"'
            . ' data-enable-when=\'\{"' . $p . '-expires-at":\[""\]\}\'>'
            . '<option value="minutes" selected>Minutes<\/option>'
            . '<option value="hours">Hours<\/option>'
            . '<option value="days">Days<\/option>'
            . '<option value="weeks" disabled>Weeks<\/option>'
            . '<option value="months" disabled>Months<\/option>'
            . '<option value="years" disabled>Years<\/option><\/select>/',
            $html
        )
    );
    $t->check(
        "{$m[1]} modal has the Expires at datetime-local and the preview line",
        1 === preg_match(
            '/<label for="' . $p . '-expires-at">Expires at<\/label>'
            . '<input type="datetime-local" class="form-control" id="' . $p . '-expires-at"\/>/',
            $html
        )
        && false !== strpos($html, '<p id="' . $p . '-preview" aria-live="polite"></p>')
        // The issued-expiry text keeps its own id.
        && false !== strpos($html, '<span id="' . $p . '-expires"></span>')
    );
    // Every text the JS shows comes from PHP, in data- attributes on the
    // request div.
    $t->check(
        "{$m[1]} request div carries the maximum and every text the JS shows",
        1 === preg_match('/<div id="' . $p . '-request"([^>]*)>/', $html, $attrs)
        && false !== strpos($attrs[1], ' data-max-minutes="1440"')
        && false !== strpos(
            $attrs[1],
            ' data-preview="%1$s (%2$s) · expires %3$s (this computer&#039;s clock)"'
        )
        && false !== strpos($attrs[1], ' data-minutes-text="%1$s min"')
        && false !== strpos($attrs[1], ' data-hours-text="%1$s h"')
        && false !== strpos($attrs[1], ' data-default-text="Default lifetime: 90 minutes"')
        && false !== strpos($attrs[1], ' data-error-past="')
        && false !== strpos($attrs[1], ' data-error-min="')
        && false !== strpos($attrs[1], ' data-error-max="That is longer than the maximum of 1 day."')
    );
    // The help lines read in human units, through BootPin::humanMinutes().
    $sixty = $renderModal($m[0], 60);
    $t->check(
        "{$m[1]} modal on a default install reads 'Default: 1 hour' and 'Maximum: 1 day'",
        false !== strpos($sixty, '>Default: 1 hour<')
        && false !== strpos($sixty, '>Maximum: 1 day<')
    );
    $t->check(
        "{$m[1]} modal with a default of 90 reads 'Default: 90 minutes'",
        false !== strpos($html, '>Default: 90 minutes<')
    );
    // The maximum is the administrator's setting: the help line shows it,
    // the units longer than it are disabled, and the default shown is
    // clamped to it.
    $big = $renderModal($m[0], 90, 100000);
    $t->check(
        "{$m[1]} modal with a maximum of 100000 enables weeks and months, not years (no developer cap)",
        false !== strpos($big, '>Maximum: 100000 minutes<')
        && false !== strpos($big, ' data-max-minutes="100000"')
        && false !== strpos($big, '<option value="weeks">')
        && false !== strpos($big, '<option value="months">')
        && false !== strpos($big, '<option value="years" disabled>')
    );
    $t->check(
        "{$m[1]} modal with a maximum of 525600 enables every unit",
        false === strpos($renderModal($m[0], 90, 525600), ' disabled>')
    );
    $one = $renderModal($m[0], 60, 1);
    $t->check(
        "{$m[1]} modal with a maximum of 1 reads 'Maximum: 1 minute', clamps the default to 1, and enables only minutes",
        false !== strpos($one, '>Maximum: 1 minute<')
        && false !== strpos($one, '>Default: 1 minute<')
        && false !== strpos($one, '<option value="minutes" selected>')
        && false !== strpos($one, '<option value="hours" disabled>')
    );
    $fifteen = $renderModal($m[0], 60, 15);
    $t->check(
        "{$m[1]} modal with a maximum of 15 and a default of 60 shows a default of 15",
        false !== strpos($fifteen, '>Default: 15 minutes<')
        && false !== strpos($fifteen, '>Maximum: 15 minutes<')
    );
    $t->check(
        "{$m[1]} Request PIN is primary on the right, Cancel outline on the left",
        1 === preg_match(
            '/<button id="' . $p . '-cancel" class="btn btn-outline-secondary float-start"[^>]*data-bs-dismiss="modal">Cancel<\/button>'
            . '<button id="' . $p . '-submit" class="btn btn-primary float-end"[^>]*>Request PIN<\/button>/',
            $html
        )
    );
    $t->check(
        "{$m[1]} modal starts in the request state: the result and Done are hidden",
        1 === preg_match('/id="' . $p . '-result" class="d-none"/', $html)
        && 1 === preg_match('/id="' . $p . '-close" class="[^"]*d-none"/', $html)
    );
}
// The Unattended deploy box (#2639): on the image modal only, unticked, with
// its help line and a hidden warning that carries its texts and the default
// lifetime in data- attributes.
$imgModal = $renderModal('FOG\Pages\ImageManagement', 90);
$t->check(
    'the image modal has the Unattended deploy box, unticked, with its label and help line',
    1 === preg_match(
        '/<input class="form-check-input" type="checkbox" id="image-boot-pin-unattended"\/>'
        . '<label class="form-check-label" for="image-boot-pin-unattended">'
        . 'Unattended deploy: skip the image confirmation<\/label>/',
        $imgModal
    )
    && false === strpos($imgModal, 'checked')
    && false !== strpos(
        $imgModal,
        '<p class="form-text">The deploy starts as soon as the PIN is entered. '
        . 'The disk checks still run.</p>'
    )
);
$t->check(
    'the image modal has the hidden alert-warning with the default lifetime and both texts',
    1 === preg_match(
        '/<div id="image-boot-pin-unattended-warning" class="alert alert-warning d-none" role="alert"([^>]*)><\/div>/',
        $imgModal,
        $warnAttrs
    )
    && false !== strpos($warnAttrs[1], ' data-default-minutes="90"')
    && false !== strpos(
        $warnAttrs[1],
        ' data-warning="Any computer that boots this PIN is erased and deployed with no '
        . 'confirmation, until %1$s. A longer lifetime gives more time to guess the PIN."'
    )
    && false !== strpos(
        $warnAttrs[1],
        ' data-warning-no-date="Any computer that boots this PIN is erased and deployed with no '
        . 'confirmation, until the PIN expires. A longer lifetime gives more time to guess the PIN."'
    )
);
$t->check(
    'the box sits in the request state, before the result',
    strpos($imgModal, 'id="image-boot-pin-mode"') > strpos($imgModal, 'id="image-boot-pin-request"')
    && strpos($imgModal, 'id="image-boot-pin-mode"') < strpos($imgModal, 'id="image-boot-pin-result"')
);
$t->check(
    'the multicast modal has no Unattended deploy box',
    false === strpos($renderModal('FOG\Pages\TaskManagement', 90), 'unattended')
);
$t->check(
    'the image requestpinPost() reads unattended as a boolean and passes it to issueForImage()',
    1 === preg_match(
        '/\$unattended = true === filter_input\(\s*INPUT_POST,\s*\'unattended\',\s*FILTER_VALIDATE_BOOLEAN\s*\);/',
        methodBody($imgSrc, 'requestpinPost')
    )
    && 1 === preg_match(
        '/BootPin::issueForImage\(.*?\$minutes,\s*\$unattended\s*\)/s',
        methodBody($imgSrc, 'requestpinPost')
    )
);
$t->check(
    'the image JS posts unattended, unticks it on every open, and hides it with the request state',
    false !== strpos($imgJs, "opts.unattended = \$('#image-boot-pin-unattended').is(':checked') ? 1 : 0;")
    && 1 === preg_match(
        "/function showPinRequestState\(\) \{[^}]*?\\\$\('#image-boot-pin-unattended'\)\.prop\('checked', false\);/s",
        $imgJs
    )
    && false !== strpos($imgJs, "\$('#image-boot-pin-request, #image-boot-pin-mode').removeClass('d-none');")
    && false !== strpos($imgJs, "\$('#image-boot-pin-request, #image-boot-pin-mode').addClass('d-none');")
);
$t->check(
    'the warning redraws with the lifetime and the box, and never touches Request PIN',
    1 === preg_match('/showUnattendedWarning\(result\);\s*\$\(\'#image-boot-pin-submit\'\)/', $imgJs)
    && 1 === preg_match("/'#image-boot-pin-amount, #image-boot-pin-unit, #image-boot-pin-expires-at, '\\s*\\+\\s*'#image-boot-pin-unattended'/", $imgJs)
    && 1 === preg_match('/function showUnattendedWarning\(result\) \{(.*?)\n    \}\n/s', $imgJs, $warnFn)
    && false === strpos($warnFn[1], '-submit')
);

// The JS: Request PIN no longer issues; the modal's own button posts the
// minutes fog.bootpin.lifetime.js converted, the same ones the preview shows.
foreach ([[$taskJs, 'boot-pin', 'pinSessionId'], [$imgJs, 'image-boot-pin', 'Common.id']] as $j) {
    $submitAt = (int)strpos($j[0], "'click', '#" . $j[1] . "-submit'");
    $submitBody = substr($j[0], $submitAt, 2000);
    $t->check(
        "the {$j[1]} JS converts the lifetime with FogBootPinLifetime and draws the preview from it",
        1 === preg_match(
            '/function showPinLifetime\(\) \{.*?FogBootPinLifetime\.lifetime\(.*?'
            . "FogBootPinLifetime\.describe\(result, form\.data\(\)\);.*?"
            . "\\\$\('#" . preg_quote($j[1], '/') . "-preview'\)\.text\(shown\.text\).*?"
            . "\\\$\('#" . preg_quote($j[1], '/') . "-submit'\)\.prop\('disabled', shown\.error \|\| pinBusy\);"
            . '\s*return result;/s',
            $j[0]
        )
    );
    // A number the browser cannot parse reads as ''; it must become an
    // error, not a silent default lifetime.
    $t->check(
        "the {$j[1]} JS turns an unparseable number into an error, not the default",
        1 === preg_match(
            '/amountField\[0\]\.validity\.badInput\s*\?\s*NaN\s*:/',
            $j[0]
        )
    );
    // An edit while a request is out must not turn Request PIN back on: a
    // second click would issue a second PIN.
    $t->check(
        "the {$j[1]} JS keeps Request PIN off while a request is out",
        1 === preg_match(
            '/pinBusy = true;\s*btn\.prop\(\'disabled\', true\);\s*\$\.apiCall\(/',
            $submitBody
        )
        && 1 === preg_match(
            '/if \(mySeq !== pinSeq\) \{\s*return;\s*\}(\s*\/\/[^\n]*\n)*\s*pinBusy = false;\s*showPinLifetime\(\);/',
            $submitBody
        )
    );
    $t->check(
        "the {$j[1]} JS posts nothing on an error, and minutes only when a lifetime was chosen",
        $submitAt > 0
        && 1 === preg_match(
            '/lifetime = showPinLifetime\(\),.*?if \(lifetime\.error\) \{\s*return;\s*\}'
            . '.*?if \(lifetime\.minutes !== null\) \{\s*opts\.minutes = lifetime\.minutes;/s',
            $submitBody
        )
        // The post comes after the error return, never before it.
        && strpos($submitBody, 'if (lifetime.error)') < strpos($submitBody, '$.apiCall(')
    );
    $t->check(
        "the {$j[1]} JS resets the number, the unit, Expires at and the preview when the modal closes",
        1 === preg_match(
            "/hidden\.bs\.modal', function\(\) \{.*?showPinRequestState\(\);/s",
            $j[0]
        )
        && 1 === preg_match(
            '/function showPinRequestState\(\) \{\s*'
            . "\\\$\('#" . preg_quote($j[1], '/') . "-amount'\)\.val\(''\);\s*"
            . "\\\$\('#" . preg_quote($j[1], '/') . "-unit'\)\.val\('minutes'\);\s*"
            // change: the amount and unit rules read the Expires at box.
            . "\\\$\('#" . preg_quote($j[1], '/') . "-expires-at'\)\.val\(''\)\.trigger\('change'\);"
            . "[^}]*?pinBusy = false;"
            . '\s*showPinLifetime\(\);\s*\}/s',
            $j[0]
        )
        && false === strpos($j[0], "-minutes')")
    );
}
// The text between the row/tab button handler and the modal's submit handler
// holds no API call: the button only opens the modal.
foreach ([
    [$taskJs, "'.request-pin'", "'click', '#boot-pin-submit'"],
    [$imgJs, "'#image-request-pin'", "'click', '#image-boot-pin-submit'"]
] as $j) {
    $from = (int)strpos($j[0], $j[1]);
    $to = (int)strpos($j[0], $j[2]);
    $between = substr($j[0], $from, $to - $from);
    $t->check(
        "the {$j[1]} button only opens the modal: no API call before the submit handler",
        $from > 0 && $to > $from
        && false === strpos($between, '$.apiCall(')
        && false !== strpos($between, "pinModal.modal('show');")
        && false !== strpos(substr($j[0], $to), '$.apiCall(')
    );
}
// A reply that arrives after the modal closed must draw nothing: submit and
// close each bump a counter, and the callback returns early on a stale one.
foreach ([$taskJs, $imgJs] as $js) {
    $submit = (int)strpos($js, "-submit'", (int)strpos($js, 'pinSeq = 0'));
    $cbPos = (int)strpos($js, 'function(err, data) {', $submit);
    $t->check(
        'the PIN reply handler checks its request number first',
        $submit > 0 && $cbPos > 0
        && 1 === preg_match(
            '/^function\(err, data\) \{\s*\/\/[^\n]*\n(\s*\/\/[^\n]*\n)*\s*if \(mySeq !== pinSeq\) \{\s*return;/',
            substr($js, $cbPos, 400)
        )
        && 1 === preg_match('/mySeq = \+\+pinSeq/', $js)
        && 1 === preg_match("/hidden\.bs\.modal', function\(\) \{[^}]*?pinSeq\+\+;/", $js)
    );
}
// The Boot PINs page shows the viewer's zone, as the request modal did.
$listBody = methodBody($pinPage, 'bootpinlistPost');
$t->check(
    'bootpinlistPost() formats createdTime and expires through formatTime()',
    1 === preg_match("/'createdTime' => self::formatTime\(\s*\\\$pin\['createdTime'\],\s*'Y-m-d H:i:s'\s*\)/", $listBody)
    && 1 === preg_match("/'expires' => self::formatTime\(\\\$pin\['expires'\], 'Y-m-d H:i:s'\)/", $listBody)
);
// OpenAPI: an optional body with minimum 1 and NO maximum (the maximum is a
// server setting, and the document must not vary by server), and a 400.
foreach (['/multicastsession/{id}/pin', '/image/{id}/pin'] as $path) {
    $op = $doc['paths'][$path]['post'] ?? [];
    $body = $op['requestBody'] ?? [];
    $minutes = $body['content']['application/json']['schema']['properties']['minutes'] ?? [];
    $t->check(
        "POST $path has an optional requestBody with integer minutes, minimum 1 and no maximum",
        false === ($body['required'] ?? null)
        && 'integer' === ($minutes['type'] ?? '')
        && \FOG\Items\BootPin::MIN_MINUTES === ($minutes['minimum'] ?? 0)
        && !array_key_exists('maximum', $minutes)
        && false !== strpos(
            (string)($minutes['description'] ?? ''),
            sprintf('%d to FOG_BOOT_PIN_MAX_MINUTES (default %d)', \FOG\Items\BootPin::MIN_MINUTES, \FOG\Items\BootPin::DEFAULT_MAX_MINUTES)
        )
        && false !== strpos((string)($minutes['description'] ?? ''), 'FOG_BOOT_PIN_MINUTES')
        && !isset($body['content']['application/json']['schema']['required'])
    );
    $t->check(
        "POST $path documents the 400 and the prose, naming the setting",
        isset($op['responses']['400']['description'])
        && false !== strpos(
            (string)$op['responses']['400']['description'],
            sprintf('%d to FOG_BOOT_PIN_MAX_MINUTES (default %d)', \FOG\Items\BootPin::MIN_MINUTES, \FOG\Items\BootPin::DEFAULT_MAX_MINUTES)
        )
        && false !== strpos(
            (string)$op['description'],
            sprintf('(%d to FOG_BOOT_PIN_MAX_MINUTES, default %d)', \FOG\Items\BootPin::MIN_MINUTES, \FOG\Items\BootPin::DEFAULT_MAX_MINUTES)
        )
    );
}

// The Boot PINs page text covers both scopes (#2213), not only a session.
$t->check(
    'the Boot PINs page text names an image as well as a multicast session',
    false !== strpos(methodBody($pinPage, 'index'), 'Every PIN requested for a multicast session or an image.')
);
// Deleting an image revokes its PINs, in the image case of the pre-delete
// effects (#3158), which run before the cascade map removes the rows.
$t->check(
    'the image delete revokes the image PINs before the rows go',
    1 === preg_match(
        "/case 'image':.{0,4000}?BootPin::revokeForImages\\(\\(array\\)\\\$itemIDs\\);/s",
        methodBody($routeSrc, '_preDeleteEffectsFor')
    )
);

$t->finish();
