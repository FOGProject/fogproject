<?php
/**
 * A failed read of the task types is not "no task types" (#4504).
 *
 * Every check still denies while they cannot be read. But code that decides
 * from the list what to store, or who is smaller than whom, must know that the
 * read failed:
 *
 *  - a failure is kept for a few seconds only, so many checks do not each
 *    wait for the table, and a long-running process gets the types back;
 *  - the Task Types tab of a role shows its grants and has no save button;
 *  - an OAuth client with "everything" is not created without its task types;
 *  - a token does not lose the task types that it should carry;
 *  - 'tasktype.*' does not vanish from the subset tests of the impersonation
 *    and of a token for another user.
 *
 * tests/edit-field-role-db.test.php runs the save itself on a real database.
 *
 * DB-free. Usage: php tests/task-types-failed-read.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Auth\Identity;
use FOG\Items\APIToken;
use FOG\Items\Role;
use FOG\Items\User;
use FOG\Util\TokenIssueForm;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('task-types-failed-read');
$db = FogTestHarness::fakeDb();
/** @var string $fails How the read fails: '' (it works), 'false' or 'error'. */
$fails = '';
/** @var int $failsLeft After this many failed reads, a read works. -1 is never. */
$failsLeft = -1;
$reads = 0;
/** @var string[] $stored The scope lists of the tokens that were stored. */
$stored = [];
// As PDODB: a failed statement sets ->error and answers false. A failed fetch
// can also leave rows from before.
$db->responder = static function ($sql, $params = []) use ($db, &$fails, &$failsLeft, &$reads, &$stored) {
    $db->error = false;
    if (0 === strpos(ltrim($sql), 'INSERT INTO `apiTokens`')) {
        $stored[] = implode(' ', preg_grep('/^\[/', array_map('strval', $params)));
    }
    if (false === strpos($sql, 'FROM `taskTypes`')) {
        return null;
    }
    $rows = [['ttID' => 1, 'ttName' => 'Deploy'], ['ttID' => 2, 'ttName' => 'Capture']];
    ++$reads;
    if ('' === $fails || 0 === $failsLeft) {
        return $rows;
    }
    --$failsLeft;
    $db->error = 'the read failed';
    return 'error' === $fails ? $rows : false;
};
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', (new User())->set('id', 3)->set('name', 'viewer'));
}
$t = new FogChecks();
$reset = static function (string $how, int $times = -1) use (&$fails, &$failsLeft, &$reads) {
    Authorization::resetCache();
    $failsLeft = $times;
    $reads = 0;
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['*'], 5 => ['host.view', 'tasktype.*'], 6 => ['host.view']]);
    $fails = $how;
};

$t->check('the wait after a failed read is 5 seconds', 5 === FogTestHarness::getStatic('Authorization', '_taskTypesRetry'));
// An hour, so a slow test run does not end the wait.
FogTestHarness::setStatic('Authorization', '_taskTypesRetry', 3600);
foreach (['false', 'error'] as $how) {
    $reset($how);
    $t->check("$how: the list is empty and every type is denied", [] === Authorization::taskTypeNames() && !Authorization::canTaskType(1, 3));
    for ($i = 0; $i < 100; $i++) {
        Authorization::canTaskType(1, 3);
        Authorization::can('host.view', 6);
    }
    $t->check("$how: 200 more checks do not read again: $reads", 1 === $reads);
    $fails = '';
    $t->check("$how: within the wait, the answer stays closed", !Authorization::canTaskType(1, 3) && 1 === $reads);
    FogTestHarness::setStatic('Authorization', '_taskTypesFailed', hrtime(true) - 3601 * 1000000000);
    $t->check("$how: after it, the next read that works counts, with no restart", [1 => 'Deploy', 2 => 'Capture'] === Authorization::taskTypeNames() && Authorization::canTaskType(1, 3));
    $t->check("$how: and a type that does not exist stays denied", !Authorization::canTaskType(9, 3));
}

$draw = static function () {
    $ref = new \ReflectionClass('FOG\\Pages\\RoleManagement');
    $page = $ref->newInstanceWithoutConstructor();
    $obj = $ref->getProperty('obj');
    if (PHP_VERSION_ID < 80100) {
        $obj->setAccessible(true);
    }
    $obj->setValue($page, (new Role())->set('id', 7)->set('name', 'x')->set('permissions', ['tasktype.1']));
    ob_start();
    $page->roleTaskType();
    return (string)ob_get_clean();
};
$GLOBALS['node'] = 'role';
$GLOBALS['sub'] = 'edit';
$reset('false');
$html = $draw();
$t->check('the tab says that the types could not be read', false !== strpos($html, 'The task types could not be read'));
$t->check('it has no button that saves', false === strpos($html, 'tasktype-send') && false === strpos($html, 'tasktype-allow'));
$t->check(
    'the box "All task types" is off too',
    1 === preg_match('/<input[^>]*id="role-tasktype-all"[^>]*>/', $html, $box) && false !== strpos($box[0], 'disabled')
);
$t->check('it does not call a grant a removed type', false === strpos($html, 'Removed task type'));
$reset('');
$html = $draw();
$t->check(
    'with the types, the box is on',
    1 === preg_match('/<input[^>]*id="role-tasktype-all"[^>]*>/', $html, $box) && false === strpos($box[0], 'disabled')
);
$t->check(
    'with the types, the tab has its buttons and no warning',
    false !== strpos($html, 'tasktype-send') && false !== strpos($html, 'tasktype-allow') && false === strpos($html, 'could not be read')
);

$reset('false');
$answer = TokenIssueForm::clientScopesFor(3, TokenIssueForm::MODE_FULL, [], 3);
$t->check('a client with everything is refused: ' . json_encode($answer), isset($answer['error']) && false !== strpos($answer['error'], 'could not be read'));

// A token for another user stores the permissions of the issuer. Issuer 7 holds
// one task type, issuer 5 all of them, and user 6 is inside both.
$issue = static function (string $how, int $times, int $issuerID, $scopes) use ($reset, &$stored) {
    $reset($how, $times);
    FogTestHarness::setStatic('Authorization', '_permCache', [
        5 => ['host.view', 'tasktype.*'], 6 => ['host.view'], 7 => ['host.view', 'tasktype.1']
    ]);
    $stored = [];
    return APIToken::generate(7 === $issuerID && null !== $scopes ? 7 : 6, 'backup', $scopes, null, $issuerID);
};
foreach ([3600, 0] as $retry) {
    FogTestHarness::setStatic('Authorization', '_taskTypesRetry', $retry);
    foreach ([1, 2, 3, 4, -1] as $times) {
        $n = "wait $retry, " . (-1 === $times ? 'all' : $times) . ' failed reads';
        foreach ([null, ['host.view', 'tasktype.1']] as $scopes) {
            $what = null === $scopes ? 'of another user' : 'with a task type picked';
            $token = $issue('false', $times, 7, $scopes);
            $t->check(
                "$n: a token $what is refused, or it has its task type: " . json_encode($stored),
                'types-unread' === $token ? [] === $stored : ['["host.view","tasktype.1"]'] === $stored
            );
        }
    }
}
FogTestHarness::setStatic('Authorization', '_taskTypesRetry', 3600);
$issue('', -1, 7, null);
$t->check('with the types, the token has its task type: ' . json_encode($stored), ['["host.view","tasktype.1"]'] === $stored);
$t->check('one list with no read: refused', 'types-unread' === $issue('false', -1, 7, null) && [] === $stored);
$issue('false', -1, 5, null);
$t->check('tasktype.* needs no list, so it is stored: ' . json_encode($stored), ['["host.view","tasktype.*"]'] === $stored);
$reset('false');
FogTestHarness::setStatic('Authorization', '_permCache', [7 => ['host.view', 'tasktype.1']]);
$got = APIToken::checkClientScopes(7, ['host.view', 'tasktype.1'], 7);
$t->check("a client with a task type picked is refused for the same reason: $got", 'types-unread' === $got);
$text = TokenIssueForm::refusal('types-unread');
$t->check('the refusal says why, and is a fault of the server', is_string($text) && false !== strpos($text, 'could not be read') && 500 === TokenIssueForm::refusalCode('types-unread'));

// The holder of tasktype.* is larger than one without it, read or no read.
foreach (['', 'false'] as $how) {
    $reset($how);
    $t->check("types '$how': a user who holds tasktype.* is refused as a target", '' !== Identity::permissionRefusal(6, 5));
    $t->check("types '$how': and does not nest inside the smaller one", !APIToken::ownerNestsInside(['host.view', 'tasktype.*'], ['host.view']));
    $t->check("types '$how': the other way round is allowed", '' === Identity::permissionRefusal(5, 6));
    $t->check("types '$how': equals nest", '' === Identity::permissionRefusal(5, 5) && APIToken::ownerNestsInside(['tasktype.*'], ['tasktype.*']));
}

// The table comes back between two reads. With no wait, each question reads
// again, so a check that asks twice would see the failure and then the list.
FogTestHarness::setStatic('Authorization', '_taskTypesRetry', 0);
foreach ([1, 2, 3, 4, -1] as $times) {
    $n = -1 === $times ? 'all' : $times;
    $reset('false', $times);
    $t->check("$n failed reads: a user who holds tasktype.* is refused as a target", '' !== Identity::permissionRefusal(6, 5));
    $reset('false', $times);
    $t->check("$n failed reads: and does not nest inside the smaller one", !APIToken::ownerNestsInside(['host.view', 'tasktype.*'], ['host.view']));
    $reset('false', $times);
    $t->check("$n failed reads: nor inside one with a single type", !APIToken::ownerNestsInside(['tasktype.*'], ['tasktype.1']));
    $reset('false', $times);
    $html = $draw();
    $warned = false !== strpos($html, 'The task types could not be read');
    $listed = false !== strpos($html, '>Deploy<');
    $t->check("$n failed reads: the tab warns, or it has the list and the save button", $warned !== $listed && $warned === (false === strpos($html, 'tasktype-send')));
    $reset('false', $times);
    $answer = TokenIssueForm::clientScopesFor(5, TokenIssueForm::MODE_FULL, [], 5);
    $t->check(
        "$n failed reads: a client gets its task types, or it is refused: " . json_encode($answer),
        isset($answer['error']) || [] !== preg_grep('/^tasktype\\./', $answer['scopes'])
    );
}

$t->finish();
