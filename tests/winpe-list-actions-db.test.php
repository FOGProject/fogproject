<?php
/**
 * WinPE boot media: Add and Delete selected on the list (#3841).
 *
 * THE RISK. One request deletes the files of several media. It must not
 * delete a media that a menu entry boots, a media that another request is
 * changing, or a media that the post does not name. It must say what it did:
 * an answer that calls a kept media "deleted", or an audit row that says
 * "allowed" for a delete that failed, hides the fault.
 *
 * WHAT THIS DRIVES. The real page (index, addModal and deletemulti), the real
 * WinpeMedia::destroy(), the real permission gate with its audit row, and a
 * real database, with a fake SFTP session (WinpeStore::useTransport). The
 * answer is captured. tests/winpe-permission-gate.test.php holds the refusals
 * of the request itself (permission, CSRF, GET, scope, a dropped body).
 *  - who asks: the list draws Add and Delete selected, and their dialogs, only
 *    for a user who may do it;
 *  - two at once: another connection holds the lock of a media; a second
 *    delete waits for the lock while the first one removes the media;
 *  - an error: a menu entry uses one of three media, the storage host does not
 *    answer, one folder cannot be removed;
 *  - edge input: no ID, text, a number with text after it, the same ID twice,
 *    an ID that does not exist, a name with markup.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_editfield_winpelist_<pid>.
 *
 * FOG_TEST_SERIAL: holds a server-wide advisory lock (GET_LOCK) on a second
 * connection, and forces a race for it between two processes.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/winpe-list-actions-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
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
use FOG\Items\User;
use FOG\Items\WinpeMedia;
use FOG\Pages\WinpeManagement;
use FOG\Util\WinpeStore;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WinPE list actions DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';

// The other request of the "two at once" case. It holds the lock of a media,
// waits until the parent waits for that lock, removes the row, and lets go.
if ('' !== (string)getenv('WLA_LOCK')) {
    $first = efdConnect((string)getenv('WLA_DATABASE'));
    $lock = $first->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute([(string)getenv('WLA_LOCK')]);
    echo '1' === (string)$lock->fetchColumn() ? "held\n" : "no lock\n";
    $lock->closeCursor();
    $waits = $first->prepare(
        "SELECT COUNT(*) FROM `information_schema`.`PROCESSLIST` WHERE `ID` = ? AND `STATE` = 'User lock'"
    );
    $end = microtime(true) + 20;
    do {
        usleep(20000);
        $waits->execute([(int)getenv('WLA_PARENT')]);
        $waiting = (int)$waits->fetchColumn();
        $waits->closeCursor();
    } while (!$waiting && microtime(true) < $end);
    $first->prepare('DELETE FROM `winpeMedia` WHERE `wpmID` = ?')->execute([(int)getenv('WLA_MEDIA')]);
    echo $waiting ? "removed\n" : "nobody waited\n";
    exit(0);
}

$pdo = efdBoot('winpelist');
require_once __DIR__ . '/lib/winpe-fake-transport.php';
$database = 'fog_editfield_winpelist_' . getmypid();
// The failures below are logged on purpose.
ini_set('error_log', '/dev/null');

/** The real page, with its answer captured. */
class WlaWinpePage extends WinpeManagement
{
    use EfdPageStub;
}

$t = new FogChecks();
$base = WinpeStore::baseDir();
$_SERVER['REQUEST_METHOD'] = 'POST';
FogTestHarness::setStatic('FOGBase', 'ajax', true);

/** @var WinpeFakeTransport $host the storage host of the current case */
$host = new WinpeFakeTransport();
/** @var \ArrayObject<int, int> $sessions one entry per session */
$sessions = new \ArrayObject();
$connect = static function () use (&$host, $sessions) {
    $sessions[] = 1;
    return $host;
};
WinpeStore::useTransport($connect);

// Stores a media with a folder on the host, and returns its ID.
$make = static function (string $name) use (&$host, $base): int {
    $media = (new WinpeMedia())->set('name', $name);
    $media->save();
    $id = (int)$media->get('id');
    $local = (string)tempnam(sys_get_temp_dir(), 'winpe-list-');
    file_put_contents($local, 'bytes of ' . $id);
    WinpeStore::install($host, $base, $id, ['bcd' => $local, 'sdi' => $local, 'wim' => $local]);
    unlink($local);
    return $id;
};
$left = static function () use ($pdo): array {
    return array_map('intval', $pdo->query('SELECT `wpmID` FROM `winpeMedia` ORDER BY `wpmID`')->fetchAll(\PDO::FETCH_COLUMN));
};
$hasFiles = static function (int $id) use (&$host, $base): bool {
    return $host->has(WinpeStore::path($base, $id, 'wim'));
};
$entries = static function (int $id) use ($pdo): array {
    return $pdo->query("SELECT `pxeName` FROM `pxeMenu` WHERE `pxeWinpeID` = $id ORDER BY `pxeName`")->fetchAll(\PDO::FETCH_COLUMN);
};
// One post of Delete selected: the gate writes its audit row, then the page runs.
$delete = static function ($remitems): array {
    efdRequest('winpe', '', null === $remitems ? [] : ['remitems' => $remitems]);
    $GLOBALS['sub'] = 'deletemulti';
    unset($GLOBALS['id']);
    Audit::restoreCurrent(null);
    Authorization::requirePagePermission('winpe', 'deletemulti');
    ob_start();
    try {
        (new WlaWinpePage())->deletemulti();
    } catch (EfdSent $sent) {
        return [(int)$sent->status, (array)$sent->body];
    } finally {
        ob_end_clean();
    }
    return [0, []];
};
$audit = static function () use ($pdo): array {
    return (array)$pdo->query('SELECT * FROM `auditLog` ORDER BY `alID` DESC LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
};

// --- several media ------------------------------------------------------------
$a = $make('one');
$b = $make('two');
$keep = $make('not selected');
$t->check('the media have files and a menu entry', $hasFiles($a) && ['fog.winpe.' . $a] === $entries($a));
list($status, $body) = $delete([(string)$a, (string)$b]);
$t->check("two media: 200 ($status " . json_encode($body) . ')', 200 === $status && !isset($body['error']));
$t->check('two media: the answer names both', 'Deleted: one, two.' === ($body['msg'] ?? ''));
$t->check('two media: only the other media is left', [$keep] === $left());
$t->check('two media: their folders are gone, and only theirs', !$hasFiles($a) && !$hasFiles($b) && $hasFiles($keep));
$t->check('two media: their own menu entries are gone', [] === $entries($a) && [] === $entries($b) && [] !== $entries($keep));
$row = $audit();
$t->check(
    'two media: the audit row is allowed, with both IDs (' . $row['alText'] . ')',
    'allowed' === $row['alOutcome'] && 'winpe.delete' === $row['alPermission']
    && "deleted 2 of 2 boot media (IDs deleted: $a,$b; not deleted: none)" === $row['alText']
);
$t->check(
    'two media: the audit row does not name only the last one',
    'winpe' === $row['alSubjectType'] && 0 === (int)$row['alSubjectID'] && '' === $row['alSubjectLabel']
);
list($status, $body) = $delete([(string)$keep]);
$row = $audit();
$t->check('one media: it is deleted', 200 === $status && 'Deleted: not selected.' === ($body['msg'] ?? '') && [] === $left());
$t->check(
    'one media: the audit row names it',
    'winpemedia' === $row['alSubjectType'] && $keep === (int)$row['alSubjectID'] && 'not selected' === $row['alSubjectLabel']
);

// --- a partial result ---------------------------------------------------------
$a = $make('free');
$b = $make('in use');
$c = $make('free too');
$pdo->exec("INSERT INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeParams`, `pxeWinpeID`) VALUES ('my entry', 'x', '', $b)");
list($status, $body) = $delete([(string)$a, (string)$b, (string)$c]);
$t->check("one of three is used: 500 ($status)", 500 === $status && !isset($body['msg']));
$t->check(
    'one of three is used: the answer names the deleted ones, the third, and the entry: ' . ($body['error'] ?? ''),
    "Deleted: free, free too.\nNot deleted: in use. This WinPE media is used by the iPXE menu entry my entry."
    . ' Change or delete that entry first.' === ($body['error'] ?? '')
);
$t->check('one of three is used: the other two are deleted', [$b] === $left() && !$hasFiles($a) && !$hasFiles($c));
$t->check('one of three is used: it keeps its files and entries', $hasFiles($b) && 2 === count($entries($b)));
$row = $audit();
$t->check(
    'one of three is used: the audit row is partial (' . $row['alText'] . ')',
    'partial' === $row['alOutcome']
    && "deleted 2 of 3 boot media (IDs deleted: $a,$c; not deleted: $b)" === $row['alText']
);
$pdo->exec("DELETE FROM `pxeMenu` WHERE `pxeName` = 'my entry'");

// --- the storage host ---------------------------------------------------------
$c = $make('second');
WinpeStore::useTransport(static function () {
    throw new \Exception('no ssh');
});
list($status, $body) = $delete([(string)$b, (string)$c]);
WinpeStore::useTransport($connect);
$t->check(
    "the storage host does not answer: nothing is deleted, and both are named ($status " . ($body['error'] ?? '') . ')',
    500 === $status && [$b, $c] === $left() && $hasFiles($b) && $hasFiles($c)
    && 1 === preg_match('/^Not deleted: in use\. .+\nNot deleted: second\. .+$/', (string)($body['error'] ?? ''))
    && false === strpos((string)($body['error'] ?? ''), 'no ssh')
);
$t->check('the storage host does not answer: the audit row is failed', 'failed' === $audit()['alOutcome']);
$host->failOn('removeTree', '/winpe/' . $b);
list($status, $body) = $delete([(string)$b, (string)$c]);
$t->check(
    'one folder cannot be removed: that media stays and the next one is deleted',
    500 === $status && [$b] === $left()
    && 0 === strpos((string)($body['error'] ?? ''), "Deleted: second.\nNot deleted: in use. Its files on the storage host")
    && 'partial' === $audit()['alOutcome']
);
$host = new WinpeFakeTransport();
$pdo->exec('DELETE FROM `winpeMedia`');

// --- two at once --------------------------------------------------------------
$a = $make('uploading');
$b = $make('idle');
$upload = efdConnect($database);
$lockName = (new WinpeMedia($a))->lockName();
$upload->prepare('SELECT GET_LOCK(?, 0)')->execute([$lockName]);
WinpeMedia::$lockSeconds = 0;
list($status, $body) = $delete([(string)$a, (string)$b]);
$t->check(
    'an upload holds the lock: that media is refused and named, the other is deleted: ' . ($body['error'] ?? ''),
    500 === $status && [$a] === $left() && $hasFiles($a)
    && "Deleted: idle.\nNot deleted: uploading. Another change to this WinPE media is in progress."
    . ' Try again when it finishes.' === ($body['error'] ?? '')
);
$upload->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
WinpeMedia::$lockSeconds = 20;
$env = [
    'WLA_LOCK' => $lockName,
    'WLA_DATABASE' => $database,
    'WLA_MEDIA' => (string)$a,
    'WLA_PARENT' => (string)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn(),
];
$pipes = [];
$first = proc_open(
    [PHP_BINARY, __FILE__],
    [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    null,
    $env + getenv()
);
$said = is_resource($first) ? trim((string)fgets($pipes[1])) : 'not started';
$sessions->exchangeArray([]);
list($status, $body) = 'held' === $said ? $delete([(string)$a]) : [0, []];
if (is_resource($first)) {
    $said .= ' ' . trim((string)stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    proc_close($first);
}
WinpeMedia::$lockSeconds = 5;
$t->check("two deletes of one media: the second one waited ($said)", 'held removed' === $said);
$t->check(
    "two deletes of one media: the second one does not claim it ($status " . json_encode($body) . ')',
    500 === $status && 'Not deleted: uploading. It does not exist any more.' === ($body['error'] ?? '')
);
$t->check('two deletes of one media: the second one opens no session', 0 === count($sessions));
$free = $pdo->prepare('SELECT IS_FREE_LOCK(?)');
$free->execute([$lockName]);
$t->check('a delete lets go of the lock', '1' === (string)$free->fetchColumn());
$free->closeCursor();

// --- edge input ---------------------------------------------------------------
$a = $make('<b onclick="x()">lab</b> & co');
$bad = [
    'no field' => null,
    'an empty list' => [],
    'text' => ['abc'],
    'a number with text after it' => [$a . ' old'],
    'zero and a negative number' => ['0', '-' . $a],
    'a list in the list' => [[(string)$a]],
    'a value that is not a list' => false,
];
foreach ($bad as $what => $remitems) {
    list($status, $body) = $delete($remitems);
    $t->check(
        "$what: 400, and nothing is deleted ($status " . json_encode($body) . ')',
        400 === $status && 'No WinPE boot media is selected.' === ($body['error'] ?? '') && [$a] === $left()
        && 'failed' === $audit()['alOutcome']
    );
}
list($status, $body) = $delete(['999999', 'abc']);
$t->check(
    'an ID that does not exist: not deleted, with a reason',
    500 === $status && 'Not deleted: ID 999999. It does not exist any more.' === ($body['error'] ?? '')
);
list($status, $body) = $delete([(string)$a, (string)$a]);
$t->check('the same ID twice is one delete', 200 === $status && [] === $left() && 1 === substr_count($body['msg'] ?? '', 'lab'));
$t->check(
    'a name with markup is in the answer as it is stored: ' . ($body['msg'] ?? ''),
    'Deleted: <b onclick="x()">lab</b> & co.' === ($body['msg'] ?? '')
);
// A listener that takes a media out of the list keeps it.
$a = $make('gone');
$b = $make('kept');
/** @var \ArrayObject<int, int> $seen the IDs that the listener got */
$seen = new \ArrayObject();
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'MULTI_REMOVE',
    static function ($arguments) use ($b, $seen) {
        $seen->exchangeArray(array_values($arguments['removing']));
        $arguments['removing'] = array_diff($arguments['removing'], [$b]);
    }
);
$sessions->exchangeArray([]);
list($status, $body) = $delete([(string)$a, (string)$a, (string)$b]);
$t->check('MULTI_REMOVE gets each ID one time', [$a, $b] === $seen->getArrayCopy());
$t->check(
    'a media that a listener keeps stays, and the answer and the audit row name it: ' . ($body['error'] ?? ''),
    500 === $status && 1 === count($sessions) && [$b] === $left() && $hasFiles($b)
    && "Deleted: gone.\nNot deleted: kept. A plugin refused the delete." === ($body['error'] ?? '')
    && "deleted 1 of 2 boot media (IDs deleted: $a; not deleted: $b)" === $audit()['alText']
);
list($status, $body) = $delete([(string)$b]);
$t->check(
    'a listener keeps every media: the answer names them',
    500 === $status && [$b] === $left() && 'failed' === $audit()['alOutcome']
    && 'Not deleted: kept. A plugin refused the delete.' === ($body['error'] ?? '')
);
// A listener that hands back no list of IDs deletes nothing. Media 1 is there,
// because PHP reads true as the integer 1.
$pdo->exec("INSERT INTO `winpeMedia` (`wpmID`, `wpmName`) VALUES (1, 'the first')");
$a = $make('flagged');
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'MULTI_REMOVE',
    static function ($arguments) use ($a, $b) {
        $arguments['removing'] = count($arguments['removing']) ? [$a => true, $b => false] : null;
    }
);
foreach (['flags' => [$a, $b], 'null' => [$b]] as $what => $ids) {
    $sessions->exchangeArray([]);
    list($status, $body) = $delete(array_map('strval', $ids));
    $t->check(
        "a listener hands back $what: nothing is deleted, and each media is named ($status " . json_encode($body) . ')',
        500 === $status && [1, $b, $a] === $left() && 0 === count($sessions)
        && count($ids) === substr_count($body['error'] ?? '', 'Not deleted: ')
        && count($ids) === substr_count($body['error'] ?? '', 'A plugin refused the delete.')
    );
}

// --- what the list draws ------------------------------------------------------
$draw = static function (array $perms): \DOMDocument {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms]);
    efdRequest('winpe', '', []);
    $GLOBALS['sub'] = 'list';
    unset($GLOBALS['id']);
    ob_start();
    try {
        (new WlaWinpePage())->index();
    } finally {
        $html = (string)ob_get_clean();
        FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
    }
    return efdParse($html);
};
foreach ([['*'], ['winpe.view'], ['winpe.view', 'winpe.edit'], ['winpe.view', 'winpe.create'], ['winpe.view', 'winpe.delete']] as $perms) {
    $doc = $draw($perms);
    $create = (bool)array_intersect(['*', 'winpe.create'], $perms);
    $remove = (bool)array_intersect(['*', 'winpe.delete'], $perms);
    $who = implode(' and ', $perms);
    foreach (['createnew' => $create, 'createnewModal' => $create, 'create-form' => $create, 'deleteSelected' => $remove, 'deleteModal' => $remove] as $mark => $want) {
        $t->check("$who: #$mark is " . ($want ? 'there' : 'not there'), $want === (null !== $doc->getElementById($mark)));
    }
}
$doc = $draw(['*']);
$path = new \DOMXPath($doc);
$t->check('the list keeps its card and its three columns', null !== $doc->getElementById('winpe-list') && 3 === $path->query('//table[@id="dataTable"]//th')->length);
$form = $doc->getElementById('create-form');
$t->check(
    'the dialog posts the files to sub=add',
    null !== $form && 'multipart/form-data' === $form->getAttribute('enctype')
    && '../management/index.php?node=winpe&sub=add' === $form->getAttribute('action')
);
$t->check(
    'the dialog has its own title',
    'Create New WinPE Boot Media' === trim($path->evaluate('string(//*[@id="createnewModal"]//*[@class="modal-header"])'))
);
$t->check('the dialog has the three file inputs', 3 === $path->query('//form[@id="create-form"]//input[@type="file"]')->length);
// $.apiCall draws the progress after each .filedisp, and fog.common.js sets
// the value of each .filedisp, so it is one empty div and never an input.
$places = $path->query('//*[contains(concat(" ", @class, " "), " filedisp ")]');
$t->check(
    'the upload progress has one place, after the last file field',
    1 === $places->length && 'div' === $places->item(0)->nodeName && '' === $places->item(0)->textContent
    && 1 === $path->query('//div[@class="filedisp"]/preceding-sibling::input[@id="winpewim"]')->length
);

WinpeStore::useTransport(null);
$t->finish();
