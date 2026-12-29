<?php
/**
 * An update or a delete of the MAC vendor list says what happened (#4231).
 *
 * A failed download answered 200 with the old count, so it looked like a
 * success. No statement was checked, and two updates at once wrote in one
 * side table.
 *
 * Runs the real maclistPost(). The download is a fake FOGURLRequests, and the
 * database is FogTestHarness::fakeDb() with a responder that keeps the three
 * things the answers depend on: the rows of the live table, whether the side
 * table exists, and who holds the lock.
 *
 * Usage: php tests/maclist-post.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\CSRF;
use FOG\Items\User;
use FOG\Pages\FOGConfigurationPage;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('maclist-post');

/** What the page throws here instead of ending the request. */
class MaclistSent extends \Error
{
    /** @var int */
    public $status;
    /** @var string */
    public $body;
}

/** The real page. Its answer is caught, because jsonSend() exits. */
class MaclistPage extends FOGConfigurationPage
{
    protected static function jsonSend($code, $body)
    {
        $sent = new MaclistSent('sent');
        $sent->status = $code;
        $sent->body = $body;
        throw $sent;
    }
}

/** Answers the download as the case says, and keeps what was asked. */
class MaclistRequests
{
    /** @var array [output, HTTP status] */
    public $answer = [false, 0];
    /** @var array the arguments of each process() call */
    public $calls = [];
    /** @var callable|null runs during the download */
    public $during = null;

    public function process(...$args)
    {
        $this->calls[] = $args;
        if (null !== $this->during) {
            call_user_func($this->during);
        }
        if (is_callable($args[5] ?? false)) {
            call_user_func($args[5], $this->answer[0], $this->answer[1], null);
        }
        return (array)$this->answer[0];
    }
}

const OLD_ROWS = 5;
const DRIVER_TEXT = 'SQLSTATE[HY000]: General error: 1030 driver-text';
// The second prefix is there twice, as in the real list.
const GOOD_LIST = "OUI/MA-L  Organization\r\n"
    . "28-6F-B9   (hex)\t\tNokia Shanghai Bell Co., Ltd.\r\n"
    . "286FB9     (base 16)\t\tNokia Shanghai Bell Co., Ltd.\r\n"
    . "08-00-30   (hex)\t\tNETWORK RESEARCH CORPORATION\r\n"
    . "08-00-30   (hex)\t\tCERN\r\n";
const NO_ANSWER = 'The site standards-oui.ieee.org did not answer. The old list stays.';
const NOT_SAVED = 'The database could not save the list. The old list stays. The PHP error log has the cause.';

$log = (string)tempnam(sys_get_temp_dir(), 'fog-maclist-log-');
register_shutdown_function(static function () use ($log) {
    @unlink($log);
});
ini_set('error_log', $log);

$user = (new User())->set('id', 3)->set('name', 'admin');
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_X_CSRF_TOKEN'] = CSRF::token();

$t = new FogChecks();

/**
 * Posts once, and gives the answer with the state after it.
 *
 * @param array  $post   the posted fields
 * @param array  $answer [output, HTTP status] of the download
 * @param string $refuse a pattern: the database refuses these statements
 * @param bool   $locked whether another connection holds the lock
 *
 * @return array<string, mixed>
 */
function maclistRun(array $post, array $answer = [false, 0], string $refuse = '', bool $locked = false): array
{
    global $user, $log;
    $db = FogTestHarness::fakeDb();
    foreach (['FOGBase', 'Authorization'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', $user);
    }
    $requests = new MaclistRequests();
    $requests->answer = $answer;
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', $requests);

    $db->pdo->countValue = OLD_ROWS;
    // MySQL counts an updated duplicate as 2, so this is not the row count.
    $db->affected = 4;
    $state = ['temp' => false, 'lock' => false, 'lockAtDownload' => null];
    $requests->during = static function () use (&$state) {
        $state['lockAtDownload'] = $state['lock'];
    };
    $db->responder = static function ($sql) use ($db, $refuse, $locked, &$state) {
        // As PDODB does: a statement sets the error or clears it.
        $db->error = false;
        if ('' !== $refuse && preg_match($refuse, $sql)) {
            $db->error = DRIVER_TEXT . "\nSQL: $sql\nParams: bound-value";
            return [];
        }
        if (false !== strpos($sql, 'GET_LOCK(')) {
            $state['lock'] = !$locked;
            // The fake's get() gives the row itself: (int)[] is 0.
            return $locked ? [] : ['l' => 1];
        }
        if (false !== strpos($sql, 'RELEASE_LOCK(')) {
            $state['lock'] = false;
        } elseif (0 === strpos($sql, 'DROP TABLE IF EXISTS `oui_temp`')) {
            $state['temp'] = false;
        } elseif (0 === strpos($sql, 'CREATE TABLE `oui_temp`')) {
            $state['temp'] = true;
        } elseif (0 === strpos($sql, 'RENAME TABLE `oui`')) {
            $state['temp'] = false;
            $db->pdo->countValue = 3;
        } elseif (0 === strpos($sql, 'TRUNCATE TABLE `oui`')) {
            $db->pdo->countValue = 0;
        }
        return null;
    };

    file_put_contents($log, '');
    $_POST = $post;
    $page = (new \ReflectionClass(MaclistPage::class))->newInstanceWithoutConstructor();
    try {
        $page->maclistPost();
        $sent = null;
    } catch (MaclistSent $sent) {
        // The answer.
    } catch (\Exception $e) {
        // Nothing caught it: the user sees a broken page.
        $sent = null;
    }
    $count = static function ($start) use ($db) {
        return count(preg_grep('/^' . $start . '/', $db->log));
    };
    return [
        'status' => $sent ? $sent->status : 0,
        'raw' => $sent ? $sent->body : '',
        'body' => $sent ? (array)json_decode($sent->body, true) : [],
        'calls' => $requests->calls,
        'renames' => $count('RENAME'),
        'writes' => $count('(DROP|CREATE|INSERT|RENAME|TRUNCATE)'),
        'locks' => array_values(preg_grep('/GET_LOCK\(/', $db->log)),
        'releases' => array_values(preg_grep('/RELEASE_LOCK\(/', $db->log)),
        'rows' => $db->pdo->countValue,
        'log' => (string)file_get_contents($log),
    ] + $state;
}

// A good list.
$r = maclistRun(['update' => '1'], [GOOD_LIST, 200]);
$t->check('good list: 200', 200 === $r['status']);
$t->check(
    'good list: the message has the rows of the table: ' . $r['raw'],
    [
        'title' => 'MAC vendor list updated',
        'msg' => 'FOG imported 3 makers.',
        'count' => 3
    ] === $r['body']
);
$t->check('good list: one RENAME', 1 === $r['renames']);
$t->check('good list: the side table is gone', false === $r['temp']);
$t->check('good list: the lock is held during the download', true === $r['lockAtDownload']);
$t->check('good list: the lock is free', false === $r['lock'] && 1 === count($r['releases']));
$t->check(
    'the lock does not wait, and its name holds the database name',
    1 === count($r['locks'])
    && 1 === preg_match('/GET_LOCK\(CONCAT\(\'(\w+\.)\', DATABASE\(\)\), 0\)/', $r['locks'][0], $name)
    && 1 === count($r['releases'])
    && false !== strpos($r['releases'][0], "RELEASE_LOCK(CONCAT('{$name[1]}', DATABASE()))")
);
$t->check('the download has 90 seconds', 90 === ($r['calls'][0][7] ?? null));
$url = $r['calls'][0][0] ?? '';
$t->check('the download uses https', 'https://standards-oui.ieee.org/oui/oui.txt' === $url);

// Each failure of an update.
$status = 'The site standards-oui.ieee.org answered with the error %d. The old list stays.';
foreach (
    [
        'false from curl' => [[false, 0], '', false, NO_ANSWER, false],
        'an answer that stops in the middle' => [[false, 200], '', false, NO_ANSWER, false],
        '503 with a page' => [['<html>28-6F-B9   (hex)		Down</html>', 503], '', false, sprintf($status, 503), false],
        '404 with a list' => [[GOOD_LIST, 404], '', false, sprintf($status, 404), false],
        '200 with no list' => [['<html>Sign in</html>', 200], '', false, 'The answer of the site had no list in it. The old list stays.', false],
        '200 with no body' => [['', 200], '', false, 'The answer of the site had no list in it. The old list stays.', false],
        'a refused GET_LOCK' => [[GOOD_LIST, 200], '/ GET_LOCK/', false, NOT_SAVED, true],
        'a refused CREATE' => [[GOOD_LIST, 200], '/^CREATE/', false, NOT_SAVED, true],
        'an exception from the insert' => [[GOOD_LIST, 200], '/^INSERT/', false, NOT_SAVED, true],
        'a refused DROP of the old table' => [[GOOD_LIST, 200], '/^DROP TABLE IF EXISTS `oui_old`/', false, NOT_SAVED, true],
        'a refused RENAME' => [[GOOD_LIST, 200], '/^RENAME/', false, NOT_SAVED, true],
        'a lock that is taken' => [[GOOD_LIST, 200], '', true, 'Another update of the list runs now. Try again when it is done.', false],
    ] as $label => list($answer, $refuse, $locked, $error, $logged)
) {
    $r = maclistRun(['update' => '1'], $answer, $refuse, $locked);
    $t->check("$label: 500, not {$r['status']}", 500 === $r['status']);
    $t->check(
        "$label: the answer: " . $r['raw'],
        ['title' => 'MAC vendor list not updated', 'error' => $error, 'count' => OLD_ROWS] === $r['body']
    );
    $t->check("$label: the live table is as it was", OLD_ROWS === $r['rows']);
    // A refused RENAME is in the log one time: it was asked and changed nothing.
    $t->check("$label: no RENAME", ('/^RENAME/' === $refuse ? 1 : 0) === $r['renames']);
    $t->check("$label: the side table is gone", false === $r['temp']);
    $t->check("$label: the lock is free", false === $r['lock']);
    $t->check(
        "$label: no driver text in the answer",
        false === strpos($r['raw'], 'driver-text') && false === strpos($r['raw'], 'bound-value')
    );
    $t->check(
        "$label: the driver text is " . ($logged ? '' : 'not ') . 'in the PHP error log',
        $logged === (false !== strpos($r['log'], 'driver-text'))
        && false === strpos($r['log'], 'bound-value')
    );
}
foreach (['update', 'clear'] as $field) {
    $r = maclistRun([$field => '1'], [GOOD_LIST, 200], '', true);
    $t->check("$field, the lock is taken: no download", [] === $r['calls']);
    $t->check("$field, the lock is taken: no write", 0 === $r['writes']);
    $t->check("$field, the lock is taken: the lock of the other one stays", [] === $r['releases']);
}

// Delete.
$r = maclistRun(['clear' => '1']);
$t->check(
    'delete: ' . $r['raw'],
    200 === $r['status']
    && ['title' => 'MAC vendor list deleted', 'msg' => 'The MAC vendor list is empty now.', 'count' => 0] === $r['body']
);
$t->check('delete: takes the lock and frees it', 1 === count($r['locks']) && 1 === count($r['releases']));
$t->check('delete: no download', [] === $r['calls']);
foreach (
    [
        'a refused delete' => ['/^TRUNCATE/', false, 'The database could not delete the list. The PHP error log has the cause.'],
        'a delete during an update' => ['', true, 'Another update of the list runs now. Try again when it is done.'],
    ] as $label => list($refuse, $locked, $error)
) {
    $r = maclistRun(['clear' => '1'], [false, 0], $refuse, $locked);
    $t->check(
        "$label: " . $r['raw'],
        500 === $r['status']
        && ['title' => 'MAC vendor list not deleted', 'error' => $error, 'count' => OLD_ROWS] === $r['body']
    );
    $t->check("$label: the lock is free", false === $r['lock']);
    $t->check("$label: the rows stay", OLD_ROWS === $r['rows']);
    $t->check("$label: the driver text is not in the answer", false === strpos($r['raw'], 'driver-text'));
    $t->check("$label: the log", $locked === (false === strpos($r['log'], 'driver-text')));
}

// A post that asks for neither changes nothing.
$r = maclistRun([]);
$t->check('neither: the count only', 200 === $r['status'] && ['count' => OLD_ROWS] === $r['body']);
$t->check('neither: no write', 0 === $r['writes']);

// The page: the link is the address of the download, and the buttons.
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['settings.edit']]);
$GLOBALS['node'] = 'about';
$GLOBALS['sub'] = 'maclist';
ob_start();
(new \ReflectionClass(MaclistPage::class))->newInstanceWithoutConstructor()->maclist();
$html = (string)ob_get_clean();
$t->check('the link is the address of the download', false !== strpos($html, "<a href=\"$url\">$url</a>"));
$t->check('no other address of the list', 2 === substr_count($html, 'standards-oui.ieee.org'));
foreach (
    [
        'updatemacsConfirm' => ['btn btn-primary float-end', 'Update MAC List'],
        'updatemacsCancel' => ['btn btn-outline-secondary float-start', 'Cancel'],
        'deletemacsConfirm' => ['btn btn-danger float-end', 'Delete MAC List'],
        'deletemacsCancel' => ['btn btn-outline-secondary float-start', 'Cancel'],
    ] as $id => list($class, $text)
) {
    $t->check("$id: $class, $text", false !== strpos($html, "<button id=\"$id\" class=\"$class\">$text</button>"));
}
// fog-default-ui.scss colors the buttons of a dialog by the type of the
// dialog, with !important. With 'warning', Confirm of Delete was orange.
foreach (['updatemacsmodal' => 'primary', 'deletemacsmodal' => 'danger'] as $id => $type) {
    $t->check(
        "$id is a $type dialog",
        1 === preg_match('/<div class="modal modal-' . $type . ' [^>]*id="' . $id . '"/', $html)
    );
}

$t->finish();
