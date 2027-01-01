<?php
/**
 * Who acts, and how they signed in, after the session is closed (#3748).
 *
 * A request closes its session before a long wait, so that the wait does not
 * hold the session lock. User::sessionAuthSource() and Identity::realUserID(),
 * impersonatedUserID() and spanID() then answered "nothing". So an audit row
 * written after the close had no sign-in method, it named the impersonated
 * user as the actor, and the read-only gate of impersonation did not run.
 *
 * Each case is a child process with a real session in its own directory. The
 * session is closed by the real caller, FOGURLRequests::process(), with a
 * request that nobody answers. The gate ends the request, so a gate case
 * reports from a shutdown function.
 *
 * MUTATION-VERIFIED:
 *
 *   the four readers of before #3748            -> the closed cases red
 *   no session_id() check in sessionValue()     -> no session, destroyed red
 *   no $_SESSION = [] in User::logout()         -> logout after a close red
 *   User::logout() names $this while masked     -> logout after a close red
 *   no session check in begin(), or in end()    -> that case red
 *   a '' answer kept in $_realName or $_maskName -> the names case red
 *   actor() falls through to $FOGUser          -> the names case red
 *
 * Usage: php tests/session-identity-after-close.test.php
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

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Auth\Identity;
use FOG\Items\User;
use FOG\Net\FOGURLRequests;

const SPAN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

$case = (string)getenv('AFTER_CLOSE_CASE');
if ('' !== $case) {
    // ------------------------------------------------------------ child mode
    ob_start();
    define('FOG_SESSION_DIR', (string)getenv('AFTER_CLOSE_DIR'));
    if ('none' !== $case && 'names' !== $case) {
        define('FOG_WANTS_SESSION', true);
    }
    require_once __DIR__ . '/lib/fog-test-harness.php';
    FogTestHarness::boot('session-identity-after-close-child');
    // A gate exits inside FOG. The parent reads the verdict from the answer.
    FogTestHarness::markVerdict();

    $out = ['rows' => [], 'nameReads' => 0, 'done' => false];
    $db = FogTestHarness::fakeDb();
    $answer = static function ($sql, $params) use (&$out) {
        $names = [1 => 'adminuser', 7 => 'sarah'];
        if (0 === strpos($sql, 'INSERT INTO `auditLog`')) {
            preg_match('/\((.+?)\) VALUES \((.+?)\)/s', $sql, $m);
            $row = array_combine(
                explode(',', str_replace(['`', ' '], '', $m[1])),
                explode(',', str_replace([':', ' '], '', $m[2]))
            );
            foreach ($row as $column => $bind) {
                $row[$column] = $params[$bind] ?? $params[':' . $bind] ?? null;
            }
            $out['rows'][] = $row;
            return [];
        }
        if (false === strpos($sql, 'FROM `users`')) {
            return null;
        }
        $isName = false !== strpos($sql, 'SELECT `uName` FROM `users`');
        $out['nameReads'] += (int)$isName;
        $id = (int)reset($params);
        if (!isset($names[$id])) {
            return [];
        }
        $columns = ['uPass', 'uCreateDate', 'uCreateBy', 'uType', 'uDisplay',
            'uAllowAPI', 'uAPIToken', 'uAuthSource', 'uDisabled', 'uAPIOnly', 'uAPIOffBy'];
        return ['uId' => $id, 'uName' => $names[$id]] + array_fill_keys($columns, 0);
    };
    // The same, but each read of the users table fails.
    $gone = static function ($sql, $params) use ($answer, $db) {
        $isUsers = false !== strpos($sql, 'FROM `users`');
        $db->error = $isUsers ? 'gone away' : false;
        return $isUsers ? [] : $answer($sql, $params);
    };
    $db->responder = $answer;
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 7 => ['*']]);
    $url = new FOGURLRequests();

    register_shutdown_function(static function () use (&$out): void {
        while (ob_get_level()) {
            ob_end_clean();
        }
        echo '## ' . json_encode($out) . "\n";
    });

    // The user of this request, as LoadGlobals and Identity::bind() leave it.
    $act = static function (int $id): void {
        $GLOBALS['currentUser'] = new User($id);
        FogTestHarness::setStatic('FOGBase', 'FOGUser', $GLOBALS['currentUser']);
    };
    $values = [
        'FOG_USER' => 1,
        'FOG_AUTH_SOURCE' => 'oidc',
        'FOG_IMPERSONATE' => 7,
        'FOG_IMPERSONATE_SPAN' => SPAN,
    ];
    $signIn = static function (bool $masked) use ($act, $values): void {
        $_SESSION = array_slice($values, 0, $masked ? 4 : 2, true);
        $act($masked ? 7 : 1);
    };
    $close = static function () use ($url): void {
        $url->process('http://127.0.0.1:1/', 'GET', null, false, false, false, false, 2);
    };
    // The four readers of the issue, then what is built on them.
    $read = static function (): array {
        return [
            User::sessionAuthSource(),
            Identity::realUserID(),
            Identity::impersonatedUserID(),
            Identity::spanID(),
            Identity::isImpersonating(),
            Identity::realUserName(),
            Identity::impersonatedUserName(),
        ];
    };
    $audit = static function (string $type): void {
        Audit::record(['type' => $type]);
    };
    $note = static function (string $name) use (&$out, $read): void {
        $out[$name] = $read();
        $out[$name . 'Status'] = PHP_SESSION_ACTIVE === session_status() ? 'open' : 'closed';
    };

    switch ($case) {
        case 'masked':
        case 'plain':
            $signIn('masked' === $case);
            $note('before');
            $out['canStartBefore'] = Identity::canStart();
            $audit('test.before');
            $close();
            $note('after');
            $out['canStartAfter'] = Identity::canStart();
            $audit('test.after');
            break;
        case 'none':
            // Boot started no session: no cookie, and not a browser page.
            $note('before');
            // And not when something fills the array without a session.
            $_SESSION = $values;
            $note('after');
            $audit('test.after');
            break;
        case 'logout':
            $signIn(false);
            Identity::realUserName();
            $GLOBALS['currentUser']->logout();
            $note('after');
            session_write_close();
            $note('later');
            $audit('test.after');
            break;
        case 'logout-closed':
            $signIn(true);
            Identity::realUserName();
            $close();
            $GLOBALS['currentUser']->logout();
            $note('after');
            $audit('test.after');
            break;
        case 'destroyed':
            $signIn(true);
            Identity::realUserName();
            session_destroy();
            $out['left'] = $_SESSION;
            $note('after');
            break;
        case 'unset-destroyed':
            $signIn(true);
            session_unset();
            session_destroy();
            $note('after');
            break;
        case 'begin':
        case 'begin-open':
            $signIn(false);
            'begin' === $case && $close();
            try {
                Identity::begin(7);
                $out['begun'] = true;
            } catch (\Exception $e) {
                $out['begun'] = false;
            }
            $note('after');
            'begin' === $case || $close();
            session_start();
            $out['stored'] = $_SESSION;
            break;
        case 'end':
        case 'end-open':
            $signIn(true);
            'end' === $case && $close();
            Identity::end('test');
            $note('after');
            'end' === $case || $close();
            session_start();
            $out['stored'] = $_SESSION;
            break;
        case 'names':
            // Asked before the session, as an early hook can.
            $out['early'] = Identity::realUserName();
            session_start();
            $signIn(true);
            // A mask that is not loaded, so its name is a read too.
            FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(0));
            $db->responder = $gone;
            $out['failed'] = [Identity::realUserName(), Identity::impersonatedUserName()];
            $db->responder = $answer;
            $db->error = false;
            // The query works and the fetch fails: [] and no error to see.
            $db->fetchError = 'gone away';
            $out['unfetched'] = Identity::realUserName();
            $db->fetchError = false;
            $db->error = false;
            $act(7);
            $db->responder = $gone;
            $audit('test.failed');
            $db->responder = $answer;
            $db->error = false;
            FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(0));
            $out['nameReads'] = 0;
            $out['good'] = [Identity::realUserName(), Identity::impersonatedUserName()];
            $act(7);
            $audit('test.after');
            $audit('test.after');
            break;
        default:
            // <page or api>-<action>-<open or closed>[-plain], where plain is
            // the administrator without a span.
            $parts = explode('-', $case);
            $signIn(!isset($parts[3]));
            'closed' === $parts[2] && $close();
            $_SERVER['REQUEST_METHOD'] = 'view' === $parts[1] ? 'GET' : 'POST';
            if ('schema' === $parts[1]) {
                // No permission at all, so only the gate can refuse it.
                Authorization::requirePagePermission('schema', '');
            } elseif ('page' === $parts[0]) {
                Authorization::requirePagePermission('host', 'view' === $parts[1] ? 'list' : 'delete');
            } else {
                Authorization::requireApiPermission('host.' . $parts[1], 'host', 3, 'test');
            }
            break;
    }
    $out['done'] = true;
    exit(0);
}

// ---------------------------------------------------------------- parent mode

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('session-identity-after-close');
$t = new FogChecks();
$dir = sys_get_temp_dir() . '/fog-after-close-' . bin2hex(random_bytes(6));
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir): void {
    array_map('unlink', (array)glob($dir . '/*'));
    @rmdir($dir);
});

/**
 * Runs one case in its own process.
 *
 * @return array what the child reported
 */
$run = static function (string $case) use ($dir, $t): array {
    $child = proc_open(
        [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', __FILE__],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $dir . '/err', 'w']],
        $pipes,
        null,
        ['AFTER_CLOSE_CASE' => $case, 'AFTER_CLOSE_DIR' => $dir] + getenv()
    );
    $raw = (string)stream_get_contents($pipes[1]);
    proc_close($child);
    $err = trim((string)file_get_contents($dir . '/err'));
    $answer = json_decode((string)substr($raw, (int)strrpos($raw, '## ') + 3), true);
    // Not a deprecation: FOGURLRequests calls curl_close(), which PHP 8.5
    // deprecates.
    $t->check("$case: the child reports, with no PHP error: $raw $err", is_array($answer)
        && 0 === preg_match('/Warning|Notice|Fatal/', $err));

    return (array)$answer + ['rows' => [], 'done' => null, 'before' => null, 'after' => null];
};
/** What a row says about who acted, how, and for whom. */
$who = static function (array $answer, string $type): array {
    $found = [];
    foreach ($answer['rows'] as $row) {
        if ($type === $row['alType']) {
            $found[] = [$row['alCreatedBy'], $row['alAuthSource'], $row['alActedAs'], $row['alSpanID']];
        }
    }

    return $found;
};
$masked = ['oidc', 1, 7, SPAN, true, 'adminuser', 'sarah'];
$plain = ['oidc', 1, 0, '', false, 'adminuser', ''];
$empty = ['', 0, 0, '', false, '', ''];

// The same answers and the same row, before and after the close.
foreach (['masked' => $masked, 'plain' => $plain] as $case => $want) {
    $r = $run($case);
    $row = [['adminuser', 'oidc', $want[6], $want[3]]];
    $t->check("$case: the readers answer while the session is open", [$want, 'open'] === [$r['before'], $r['beforeStatus']]);
    $t->check("$case: and the same after the close: " . json_encode($r['after']), [$want, 'closed'] === [$r['after'], $r['afterStatus']]);
    $t->check("$case: canStart() asks the administrator, before and after", [true, true] === [$r['canStartBefore'], $r['canStartAfter']]);
    $t->check("$case: the audit row before the close", $row === $who($r, 'test.before'));
    $t->check("$case: the audit row after the close is the same: " . json_encode($who($r, 'test.after')), $row === $who($r, 'test.after'));
}

// No session, and a session that has ended.
$r = $run('none');
$t->check('no session: the readers are empty', [$empty, 'closed'] === [$r['before'], $r['beforeStatus']]);
$t->check('no session: a filled $_SESSION does not count: ' . json_encode($r['after']), $empty === $r['after']);
$t->check('no session: the audit row is of the machine: ' . json_encode($who($r, 'test.after')), [[Audit::MACHINE_ACTOR, '', '', '']] === $who($r, 'test.after'));
$r = $run('logout');
$t->check('logout: the readers are empty after it: ' . json_encode($r['after']), $empty === $r['after']);
$t->check('logout: and when the new session is closed too', [$empty, 'closed'] === [$r['later'], $r['laterStatus']]);
$t->check('logout: the logout row has the sign-in method', [['adminuser', 'oidc', '', '']] === $who($r, Audit::LOGOUT));
$t->check('logout: a row after it is of the machine', [[Audit::MACHINE_ACTOR, '', '', '']] === $who($r, 'test.after'));
$r = $run('logout-closed');
$t->check('logout after a close: the readers are empty: ' . json_encode($r['after']), $empty === $r['after']);
$t->check('logout after a close: the logout row is of the administrator: ' . json_encode($r['rows']), [['adminuser', 'oidc', 'sarah', SPAN]] === $who($r, Audit::LOGOUT)
    && [1, 'adminuser'] === [$r['rows'][0]['alSubjectID'], $r['rows'][0]['alSubjectLabel']]);
$t->check('logout after a close: a row after it is of the machine', [[Audit::MACHINE_ACTOR, '', '', '']] === $who($r, 'test.after'));
$r = $run('destroyed');
$t->check('destroyed, not started again: PHP leaves $_SESSION filled', 7 === ($r['left']['FOG_IMPERSONATE'] ?? 0));
$t->check('destroyed, not started again: the readers are empty: ' . json_encode($r['after']), $empty === $r['after']);
$r = $run('unset-destroyed');
$t->check('unset and destroyed, not started again: the readers are empty', $empty === $r['after']);

// A span opens and ends in an open session only, because it must be stored.
$r = $run('begin');
$t->check('begin() after a close is refused, as before', false === $r['begun'] && $plain === $r['after']);
$t->check('begin() after a close stores no mask', 1 === $r['stored']['FOG_USER']
    && !isset($r['stored']['FOG_IMPERSONATE']) && !isset($r['stored']['FOG_IMPERSONATE_SPAN']));
$t->check('begin() after a close writes the refusal and no start', [['adminuser', 'oidc', '', '']] === $who($r, Identity::REFUSED)
    && [] === $who($r, Identity::START));
$r = $run('begin-open');
$t->check('begin() in an open session works', true === $r['begun'] && 7 === $r['stored']['FOG_IMPERSONATE']
    && 1 === count($who($r, Identity::START)));
$r = $run('end');
$t->check('end() after a close leaves the span, which the store keeps', $masked === $r['after'] && 7 === $r['stored']['FOG_IMPERSONATE']);
$t->check('end() after a close writes no end row', [] === $who($r, Identity::END));
$r = $run('end-open');
$t->check('end() in an open session ends it', $plain === $r['after'] && !isset($r['stored']['FOG_IMPERSONATE'])
    && [['adminuser', 'oidc', 'sarah', SPAN]] === $who($r, Identity::END));

// A name that could not be read is asked for again, and never replaced.
$r = $run('names');
$t->check('names: no session and a failed read have no answer', ['', ['', ''], ''] === [$r['early'], $r['failed'], $r['unfetched']]);
$t->check('names: the next read has one: ' . json_encode($r['good']), ['adminuser', 'sarah'] === $r['good']);
$t->check('names: the rows of a request share one read', 1 === $r['nameReads']);
$t->check('names: a row whose read failed does not name the mask: ' . json_encode($who($r, 'test.failed')), [[Audit::MACHINE_ACTOR, 'oidc', 'sarah', SPAN]] === $who($r, 'test.failed'));
$t->check('names: a later row names the administrator', array_fill(0, 2, ['adminuser', 'oidc', 'sarah', SPAN]) === $who($r, 'test.after'));

// The read-only gate: the same requests pass and stop, open or closed. The
// impersonated user holds '*', so the gate is the only thing that refuses.
foreach (['open', 'closed'] as $state) {
    foreach (['page' => 'access.page', 'api' => 'access.api'] as $surface => $type) {
        $r = $run("$surface-view-$state");
        $t->check("$surface, $state: a span may read", true === $r['done'] && [] === $r['rows']);
        $r = $run("$surface-delete-$state");
        $t->check("$surface, $state: a span may not delete", false === $r['done']);
        $t->check("$surface, $state: the refusal names the administrator: " . json_encode($r['rows']), [['adminuser', 'oidc', 'sarah', SPAN]] === $who($r, $type)
            && Audit::DENIED === $r['rows'][0]['alOutcome']);
        $r = $run("$surface-delete-$state-plain");
        $t->check("$surface, $state: the administrator, with no span, may delete", true === $r['done']
            && Audit::ALLOWED === ($r['rows'][0]['alOutcome'] ?? null));
    }
    $t->check("page, $state: a span may not reach the schema updater", false === $run("page-schema-$state")['done']);
}
$t->finish();
