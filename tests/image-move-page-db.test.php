<?php
/**
 * The Move Image tab of the image page (#3128): the list of the storage nodes,
 * the choice, the buttons and the job. tests/image-move-js.test.sh has the
 * script, and tests/image-move-routes-db.test.php has the API.
 *
 * Runs the real ImageManagement page, ImageMoveJob and Authorization. The
 * storage node accepts each move: tests/lib/image-move-ssh.php.
 *
 *  1. The permission of each sub.
 *  2. Who gets the tab, and what is in it.
 *  3. The card in each state, and the same facts from the status.
 *  4. What a site hides: the page answers as for an image with no move.
 *  5. The start, the retry and the cancel.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-move-page-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image move page DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/image-move-rig.php';

use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Util\ImageMoveJob;

const EDITOR = ['image.view', 'image.edit'];
const VIEWER = ['image.view'];

$rig = new IejRig('imagemovepage');
$m = new MoveRig($rig);
$t = new FogChecks();
require_once __DIR__ . '/lib/image-move-ssh.php';
FogTestHarness::setStatic('FOGBase', 'FOGSSH', new MoveYesSsh());
$_SESSION['_csrf_token'] = $_SERVER['HTTP_X_CSRF_TOKEN'] = 'move-token';

/** The real image page. Only the answer is caught. */
class ImpPage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;

    public function __construct()
    {
    }
}

/** The same page with its constructor, to render the whole edit page. */
class ImpEditPage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;
}

/** @var string[] $deny the objects that a site hides, each as node:ID */
$deny = [];
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'OBJECT_SCOPE_CHECK',
    static function ($arguments) use (&$deny) {
        if (in_array($arguments['node'] . ':' . $arguments['id'], $deny, true)) {
            $arguments['allowed'] = false;
        }
    }
);
/** A new world, and a move in this state, '' for none. A failed move has no copy left to delete. */
$at = static function (string $state, string $set = '') use ($rig, $m): void {
    $m->seed();
    if ('' !== $state) {
        ImageMoveJob::request(1, 1, MoveRig::TO);
        $rig->sql("UPDATE imageMoveJobs SET imjState = '$state', imjUser = 'a<b>{time}', imjNewGone = " . (int)('failed' === $state) . ('' === $set ? '' : ", $set"));
    }
    if ('failed' === $state) {
        $rig->sql('UPDATE imageOnNode SET ionMoving = 0');
    }
    // A site that hides the master node of a group hides the group too.
    $rig->sql("UPDATE nfsGroupMembers SET ngmIsMasterNode = '0' WHERE ngmID = 1", "UPDATE nfsGroupMembers SET ngmIsMasterNode = '1' WHERE ngmID = 2");
};
$render = static function (array $can) use ($rig): \DOMDocument {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $rig->may(...$can);
    SiteScope::forgetCaches();
    return efdParse(efdRender(ImpEditPage::class, 'image'));
};
/** @return array [status, body] */
$post = static function (string $sub, array $can = EDITOR, array $given = []) use ($rig): array {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = $GLOBALS['filter_input_fixture'][INPUT_POST] = $given + ['imageid' => '1'];
    $rig->may(...$can);
    SiteScope::forgetCaches();
    try {
        (new ImpPage())->{$sub . 'Post'}();
    } catch (EfdSent $sent) {
        return [$sent->status, $sent->body];
    }
    return [0, []];
};
$text = static function (\DOMDocument $doc, string $id): ?string {
    $element = $doc->getElementById($id);
    return null === $element ? null : trim($element->textContent);
};
$has = static function (\DOMDocument $doc, string $id, string $class): bool {
    $element = $doc->getElementById($id);
    return null !== $element && in_array($class, preg_split('/\s+/', $element->getAttribute('class')), true);
};
/** The cells of each row of the list. */
$rows = static function (string $html): array {
    $found = [];
    foreach (efdParse($html)->getElementsByTagName('tr') as $row) {
        $cells = [];
        foreach ($row->getElementsByTagName('td') as $cell) {
            $cells[] = $cell->textContent;
        }
        $cells && $found[] = $cells;
    }
    return $found;
};
$panel = static function (\DOMDocument $doc): string {
    $element = $doc->getElementById('image-move-panel');
    return null === $element ? '' : (string)$doc->saveHTML($element);
};
$leaks = static function (string $said): array {
    return array_values(array_filter(['aaaa-1111', 'bbbb-2222', 'UUID', 'free', 'Free', 'minimum'], static function (string $fact) use ($said): bool {
        return false !== strpos($said, $fact);
    }));
};

// ---------------------------------------------------------- 1. the permissions
foreach (['movecurrent' => 'image.edit', 'retrymove' => 'image.edit', 'cancelmove' => 'image.edit', 'currentmovestatus' => 'image.view'] as $sub => $needs) {
    $got = Authorization::resolvePagePermission('image', $sub, true);
    $t->check("$sub needs $needs, got " . json_encode($got), $needs === $got);
}

// --------------------------------------------------------------- 2. the tab
$at('');
$list = [['node1', $m->from, 'No move']];
foreach ([2, 3, 4] as $id) {
    $list[] = ["node$id", $rig->root . "/n$id", 'No move'];
}
foreach (['editor' => EDITOR, 'viewer' => VIEWER] as $who => $can) {
    $doc = $render($can);
    $t->check("the $who has the tab with each storage node of the image: " . json_encode($rows($panel($doc))), $list === $rows($panel($doc)));
    foreach (['image-move-target', 'image-move-start', 'image-move-cancel', 'image-move-retry'] as $id) {
        $t->check("...and #$id is there only for the editor", ('editor' === $who) === (null !== $doc->getElementById($id)));
    }
    $t->check("...with no job and no fact of a pool: " . json_encode($leaks($panel($doc))), $has($doc, 'image-move-job', 'd-none') && [] === $leaks($panel($doc))
        && null === $doc->getElementById('image-move-refresh'));
}
$doc = $render(EDITOR);
$options = [];
foreach ($doc->getElementById('image-move-target')->getElementsByTagName('option') as $option) {
    $options[$option->getAttribute('value')] = $option->textContent;
}
$t->check('the choice has the node and the path: ' . json_encode($options), ['' => 'Choose a destination pool', '1:' . MoveRig::TO => "node1 · $m->to"] === $options);
$t->check('the tab says what stays and what cannot run', false !== strpos($panel($doc), 'Archived generations stay in the old pool when you move the current image.')
    && false !== strpos($panel($doc), 'Until the image is in its new pool, this storage node cannot deploy or capture it.'));
$t->check('Move is blue on the right, Cancel red on the left, Retry gray on the right', $has($doc, 'image-move-start', 'btn-primary') && $has($doc, 'image-move-start', 'float-end')
    && $has($doc, 'image-move-cancel', 'btn-danger') && $has($doc, 'image-move-cancel', 'float-start')
    && $has($doc, 'image-move-retry', 'btn-secondary') && $has($doc, 'image-move-retry', 'float-end'));
$deny = ['storagenode:1'];
$t->check('no tab when the one node with two pools is hidden', '' === $panel($render(EDITOR)));
$deny = [];
$rig->sql('DELETE FROM storageNodePaths WHERE snpID = ' . MoveRig::TO);
$t->check('no tab when each node has one pool', '' === $panel($render(EDITOR)));
$at('copying');
$rig->sql('UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpID = ' . MoveRig::TO);
$t->check('a job alone gives the tab', '' !== $panel($render(EDITOR)));

// ------------------------------------------------------ 3. the card in each state
foreach ([
    'queued' => ['Waits for earlier writes to end', 'Cancel move', []], 'copying' => ['Copies the files', 'Cancel move', ['new']],
    'staged' => ['Changes the pool', 'Cancel move', ['new', 'target']], 'switched' => ['Checks before the old files are removed', 'Keep the old files', ['old']],
    'retiring' => ['Removes the old files', 'Keep the old files', ['aside']], 'failed' => ['Stopped', 'Cancel move', ['target']]
] as $state => [$step, $cancel, $names]) {
    // The reason has a text for a user who may not see the storage node.
    $at($state, "imjReason = 'The disk <i>is off</i>.', imjPlan = JSON_SET(imjPlan, '$.short', 'It <i>waits</i>.')" . ('retiring' === $state ? ', imjDeleting = 1' : ''));
    $paths = ['new' => $m->aside('new'), 'target' => $m->to . '/win11', 'old' => $m->from . '/win11', 'aside' => $m->aside('old')];
    $doc = $render(EDITOR);
    $message = ('failed' === $state ? '' : 'FOG tries again in a minute. ') . 'It <i>waits</i>.';
    $t->check("$state: the step, the reason, and the list has the step: " . $text($doc, 'image-move-job'), $step === $text($doc, 'image-move-step')
        && $message === $text($doc, 'image-move-message') && !$has($doc, 'image-move-job', 'd-none')
        && ['node1', $m->from, $step] === $rows($panel($doc))[0] && 'No move' === $rows($panel($doc))[1][2]);
    $t->check("$state: who started it and the last change: " . $text($doc, 'image-move-by'), 1 === preg_match('/^Started by a<b>\{time\}, .*\d/', (string)$text($doc, 'image-move-by'))
        && 1 === preg_match('/^Last change: .*\d/', (string)$text($doc, 'image-move-updated')));
    $t->check("$state: red only for a stopped move, and Retry only then", ('failed' === $state) === $has($doc, 'image-move-job', 'alert-danger')
        && ('failed' === $state) === !$has($doc, 'image-move-retry', 'd-none') && $cancel === $text($doc, 'image-move-cancel') && !$has($doc, 'image-move-cancel', 'd-none'));
    [$status, $body] = $post('currentmovestatus', VIEWER);
    $t->check("$state: the status has the same texts: " . json_encode($body), 200 === $status && [$step, $message, $cancel] === [$body['step'], $body['message'], $body['cancel']]
        && $text($doc, 'image-move-by') === $body['by'] && $text($doc, 'image-move-updated') === $body['updated']
        && $doc->getElementById('image-move-panel')->getAttribute('data-places') === $body['placesKey']
        && [true, 'failed' !== $state] === [$body['isActive'], $body['isRunning']] && [] === $leaks((string)json_encode($body))
        && !isset($body['title']) && !isset($body['msg']));
    $full = str_replace('It <i>waits</i>.', 'The disk <i>is off</i>.', $message);
    $sees = [$post('currentmovestatus', array_merge(VIEWER, ['storagenode.view']))[1]['message'], $text($render(array_merge(EDITOR, ['storagenode.view'])), 'image-move-message')];
    $t->check("$state: a user who may see the storage node reads the whole reason: " . json_encode($sees), [$full, $full] === $sees);
    // bootbox.confirm() takes HTML.
    $lines = array_map(static function (string $line): string {
        return html_entity_decode($line, ENT_QUOTES, 'UTF-8');
    }, explode('<br>', $body['confirm']));
    $t->check("$state: the text of the dialog is escaped: $body[confirm]", $body['confirm'] === implode('<br>', array_map([\Initiator::class, 'e'], $lines)));
    $where = array_values(preg_grep('/files can stay in/i', $lines));
    $t->check("$state: one folder or more: " . json_encode($where), ([] === $names && [] === $where) || (1 === count($where)
        && (1 < count($names) ? 'these folders:' : 'this folder:') === implode(' ', array_slice(explode(' ', $where[0]), -2))));
    $t->check("$state: the move can be canceled now", true === $body['canCancel']);
    $named = array_keys(array_filter($paths, static function (string $path) use ($lines): bool {
        return in_array($path, $lines, true);
    }));
    $t->check("$state: the dialog names each folder that can stay: " . json_encode($lines), $names === $named
        && ('retiring' === $state) === in_array('This folder can be incomplete.', $lines, true));
}

$at('switched');
$plain = $post('currentmovestatus')[1];
$rig->db->prepare('UPDATE nfsGroupMembers SET ngmSnapinPath = ? WHERE ngmID = 1')->execute([$m->from . '/win11/snapins']);
$t->check('snapins in the old folder since the last look of the service: the page does not look itself', $plain['confirm'] === $post('currentmovestatus')[1]['confirm']);
$m->pass();
$body = $post('currentmovestatus')[1];
$t->check("...and after a look the dialog says so, for the same move: $body[confirm]", false === strpos($plain['confirm'], 'snapins')
    && false !== strpos($body['confirm'], 'also has the snapins of a storage node. Do not delete it.') && $plain['shown'] === $body['shown']);
[$status, $body] = $post('cancelmove', EDITOR, ['shown' => $plain['shown']]);
$t->check("...a click on the dialog from before is no 409, and the answer names the snapins: $status " . json_encode($body['canceled'] ?? $body), 200 === $status
    && false !== strpos($body['canceled'], 'also has the snapins of a storage node. Do not delete it.'));

// ------------------------------------------------------- 4. what a site hides
$at('');
$rig->sql('UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpID = ' . MoveRig::TO);
$none = [];
foreach (['currentmovestatus', 'retrymove', 'cancelmove'] as $sub) {
    $none[$sub] = $post($sub);
}
$t->check('no move: a retry and a cancel are a 409: ' . json_encode($none), 409 === $none['retrymove'][0] && 409 === $none['cancelmove'][0]
    && 'This image has no move.' === $none['cancelmove'][1]['error'] && 'This image has no move.' === $none['retrymove'][1]['error']);
$at('failed', "imjReason = 'Look at $m->from'");
foreach (['storagenode:1', 'storagegroup:2'] as $hidden) {
    $deny = [$hidden];
    $t->check("$hidden is hidden: no tab", '' === $panel($render(EDITOR)));
    foreach (['retrymove', 'cancelmove'] as $sub) {
        $got = $post($sub);
        $t->check("$hidden is hidden: $sub answers as with no move: " . json_encode($got), $none[$sub] === $got && 'failed' === $m->state());
    }
    [$status, $body] = $post('currentmovestatus');
    $said = (string)json_encode($body, JSON_UNESCAPED_SLASHES);
    $t->check("$hidden is hidden: the status has no job and does not name it: $said", 200 === $status && !$body['isActive'] && '' === $body['message']
        && false === strpos($said, 'node1') && false === strpos($said, $m->from));
    [$status, $body] = $post('movecurrent', EDITOR, ['nodeid' => '1', 'poolid' => (string)MoveRig::TO]);
    $t->check("$hidden is hidden: no start: $status " . json_encode($body), 404 === $status && 'failed' === $m->state());
}
$deny = [];

// ----------------------------------------------- 5. the start, the retry, the cancel
$at('');
[$status, $body] = $post('movecurrent', EDITOR, ['nodeid' => '1', 'poolid' => (string)MoveRig::TO]);
$t->check('a start is a 202 with a message and the new card: ' . json_encode($body), 202 === $status && 'queued' === $m->state() && '' !== $body['msg'] && '' !== $body['title']
    && true === $body['isRunning'] && false !== strpos($body['places'], 'Waits for earlier writes to end'));
[$status, $body] = $post('movecurrent', EDITOR, ['nodeid' => '1', 'poolid' => (string)MoveRig::TO]);
$t->check('a second start is a 409: ' . json_encode($body), 409 === $status && '' !== $body['error']);
/** What the page posts with a cancel and a retry now. */
$shown = static function () use ($post): array {
    return ['shown' => $post('currentmovestatus')[1]['shown']];
};
/** @phpstan-impure */
$world = static function () use ($rig, $m): array {
    return [$rig->db->query('SELECT * FROM imageMoveJobs')->fetchAll(\PDO::FETCH_ASSOC), $m->pool(), $m->isFenced(), $m->audit()];
};
$to = static function (string $state, string $set = '') use ($rig): void {
    $rig->sql("UPDATE imageMoveJobs SET imjState = '$state'$set");
};
$changed = [409, 'The move has changed. Look at its state again.'];
// The page is stale: another user or FOG changed the move after it was drawn.
foreach ([
    'stopped, and it runs again and switched' => ['failed', static function () use ($post, $shown, $to): void {
        $post('retrymove', EDITOR, $shown());
        $to('switched');
    }],
    'stopped, and it runs again' => ['failed', static function () use ($post, $shown): void {
        $post('retrymove', EDITOR, $shown());
    }],
    'stopped, and it runs again and stopped again' => ['failed', static function () use ($post, $shown, $to): void {
        $post('retrymove', EDITOR, $shown());
        $to('failed', ', imjNewGone = 1');
    }],
    'before the switch, and it switched' => ['staged', static function () use ($to): void {
        $to('switched');
    }],
    'after the switch, and the old files went' => ['switched', static function () use ($to): void {
        $to('retiring', ', imjDeleting = 1');
    }]
] as $what => [$state, $change]) {
    $at($state);
    $stale = $shown();
    $change();
    $before = $world();
    foreach (['cancelmove', 'retrymove'] as $sub) {
        foreach (['a stale' => $stale, 'no' => []] as $kind => $given) {
            [$status, $body] = $post($sub, EDITOR, $given);
            $t->check("$what: a $sub with $kind text is refused and writes nothing: $status " . json_encode($body), $changed === [$status, $body['error'] ?? ''] && $before === $world());
        }
    }
    [$status, $body] = $post('cancelmove', EDITOR, $shown());
    $t->check("$what: ...and with the text of now it works: $status " . json_encode($body), 200 === $status && '' === $m->state());
}
$at('failed');
[$status, $body] = $post('retrymove', EDITOR, $shown());
$t->check('a retry is a 202: ' . json_encode($body), 202 === $status && 'queued' === $m->state() && !$body['canRetry'] && '' !== $body['msg']);
// A start on a node that the user sees, beside a move on one that they do not.
foreach (['queued', 'failed'] as $state) {
    $at($state);
    $before = $world();
    $deny = ['storagenode:1'];
    [$status, $body] = $post('movecurrent', EDITOR, ['nodeid' => '2', 'poolid' => (string)MoveRig::TO]);
    $deny = [];
    $t->check("$state on a hidden node: a start elsewhere tells nothing of it: $status " . json_encode($body), 409 === $status && 'This image cannot be moved now.' === $body['error']
        && false === strpos((string)json_encode($body), 'node1') && $before === $world());
}
$at('switched');
[$status, $body] = $post('cancelmove', EDITOR, $shown());
$t->check('a cancel names the folder that can stay, and the card has no job: ' . json_encode($body), 200 === $status && '' === $m->state() && !$body['isActive']
    && false !== strpos($body['canceled'], $m->from . '/win11') && '' !== $body['msg']);

// ------------------------------------------------ 6. the last move kept the old files
/** The real end of a move that keeps the old files. tests/image-current-move-db.test.php gets there with real files. */
$keep = static function () use ($at, $m, $rig): string {
    $at('switched');
    $job = $rig->db->query('SELECT * FROM imageMoveJobs')->fetch(\PDO::FETCH_ASSOC);
    $end = new \ReflectionMethod(ImageMoveJob::class, '_keep');
    $end->setAccessible(true);
    $end->invoke(null, $job, json_decode($job['imjPlan'], true), $m->from . '/win11', 'The files changed.');
    if ('' !== $m->state() || 0 !== strpos($m->audit(), 'image.move.kept')) {
        throw new \RuntimeException('the move did not end: ' . $m->state() . ' ' . $m->reason());
    }
    return (string)$rig->one("SELECT alText FROM auditLog WHERE alType = 'image.move.kept' ORDER BY alID DESC LIMIT 1");
};
$kept = static function (array $can = VIEWER) use ($post): string {
    return $post('currentmovestatus', $can)[1]['kept'];
};
$audit = static function (string $type, string $text, string $subject = 'image', int $id = 1) use ($rig): void {
    $rig->db->prepare("INSERT INTO auditLog (alCreatedTime, alType, alSubjectType, alSubjectID, alText) VALUES ('2026-01-02 03:04:05', ?, ?, ?, ?)")
        ->execute([$type, $subject, $id, $text]);
};
$stored = $keep();
$want = substr($stored, (int)strpos($stored, '. ') + 2);
$doc = $render(VIEWER);
$said = $kept();
$t->check("kept: the page and the poll say why, and when, also to a user who can only look: $said", $said === $text($doc, 'image-move-kept')
    && 1 === preg_match('/^The last move, .*\d.*, on storage node node1: ' . preg_quote($want, '/') . '$/', $said) && false !== strpos($want, $m->from . '/win11')
    && false === strpos($said, 'Node 1, pool') && !$has($doc, 'image-move-kept', 'd-none') && $has($doc, 'image-move-kept', 'alert-info')
    && $has($doc, 'image-move-kept', 'text-break') && $has($doc, 'image-move-canceled', 'd-none') && $has($doc, 'image-move-job', 'd-none'));
$advice = 'Check that the image deploys and that no other image uses the folder. Then delete the folder by hand.';
$t->check("kept: the audit row, the log of the service and the box have the same advice: $stored", $advice === substr($stored, -strlen($advice))
    && $advice === substr($said, -strlen($advice)) && false !== strpos((string)file_get_contents($rig->log), $want));
$last = ImageMoveJob::lastKept(1);
$t->check('kept: the time is the one of the audit row', null !== $last && $want === $last['text']
    && $last['time'] === $rig->one("SELECT alCreatedTime FROM auditLog WHERE alType = 'image.move.kept' ORDER BY alID DESC LIMIT 1"));
$t->check('kept: another image has nothing', null === ImageMoveJob::lastKept(2));
foreach (['storagenode:1', 'storagegroup:2'] as $hidden) {
    $deny = [$hidden];
    $said = [$kept(), $kept(EDITOR)];
    $deny = [];
    $t->check("kept, and $hidden is hidden: nothing: " . json_encode($said), ['', ''] === $said);
}
$t->check('...and it is there again', '' !== $kept());
// Many rows of other subjects, as on a server that is in use.
$rig->sql("INSERT INTO auditLog (alType, alSubjectType, alSubjectID, alText) VALUES ('host.edit', 'host', 1, 'x'), ('image.edit', 'image', 9, 'x')");
for ($i = 0; $i < 11; ++$i) {
    $rig->sql("INSERT INTO auditLog (alType, alSubjectType, alSubjectID, alText) SELECT alType, alSubjectType, alID + 100, 'x' FROM auditLog WHERE alText = 'x'");
}
$rig->db->query('ANALYZE TABLE auditLog')->fetchAll();
$plan = $rig->db->query("EXPLAIN SELECT alType, alText, alCreatedTime FROM auditLog WHERE alSubjectType = 'image' AND alSubjectID = 1 AND alType IN"
    . " ('image.move.requested', 'image.move.completed', 'image.move.kept', 'image.move.canceled') ORDER BY alID DESC LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
$t->check('the query uses the index alSubject: ' . json_encode($plan), 'alSubject' === $plan['key']);
$rig->sql("DELETE FROM auditLog WHERE alText = 'x'");
$audit('image.move.canceled', 'Node 1, pool 51 to 52.', 'host');
$audit('image.move.canceled', 'Node 1, pool 51 to 52.', 'image', 2);
$audit('image.edit', 'Another act on this image.');
$t->check('kept: a row of another subject type, of another image, or of another act does not count', false !== strpos($kept(), $want));
foreach (['image.move.completed', 'image.move.canceled', 'image.move.requested'] as $type) {
    $keep();
    $audit($type, 'Node 1, pool 51 to 52.');
    $t->check("$type after it: nothing", '' === $kept() && $has($render(VIEWER), 'image-move-kept', 'd-none'));
}
$audit('image.move.kept', 'Node 1, pool 51 to 52. The folder <b>x</b> & {time} stays.', 'host');
$t->check('a row of a host with the same ID is not of the image', '' === $kept());
$audit('image.move.kept', 'Node 1, pool 51 to 52. The folder <b>x</b> & {time} stays.');
$html = $render(VIEWER);
$t->check('HTML in the text is text', false !== strpos((string)$text($html, 'image-move-kept'), ': The folder <b>x</b> & {time} stays.')
    && 0 === $html->getElementById('image-move-kept')->getElementsByTagName('b')->length);
foreach (['No node here.', 'Node x, pool 51 to 52. Text', 'Node 1, pool 51 to 52.', ' Node 1, pool 51 to 52. Text', 'Node 0, pool 51 to 52. Text'] as $odd) {
    $audit('image.move.kept', $odd);
    $t->check("a text of another form gives nothing: $odd", '' === $kept());
}
// Two storage nodes with the same path: only the name tells which one has the files.
$names = $rig->db->query('SELECT ngmID, ngmMemberName FROM nfsGroupMembers WHERE ngmID IN (1, 2)')->fetchAll(\PDO::FETCH_KEY_PAIR);
$rename = $rig->db->prepare('UPDATE nfsGroupMembers SET ngmMemberName = ? WHERE ngmID = ?');
$rename->execute(['west <i>{text}</i>', 2]);
$rig->sql('UPDATE nfsGroupMembers AS a JOIN nfsGroupMembers AS b ON b.ngmID = 1 SET a.ngmRootPath = b.ngmRootPath WHERE a.ngmID = 2');
foreach ([1 => $names[1], 2 => 'west <i>{text}</i>'] as $nodeID => $name) {
    $audit('image.move.kept', "Node $nodeID, pool 51 to 52. The old files stay in /images/win11.");
    $html = $render(VIEWER);
    $said = $kept();
    $t->check("two nodes with one path: the box names node $nodeID: $said", false !== strpos($said, ", on storage node $name: The old files stay in /images/win11.")
        && $said === $text($html, 'image-move-kept') && 0 === $html->getElementById('image-move-kept')->getElementsByTagName('i')->length);
}
$rename->execute([$names[2], 2]);
$rig->sql('DELETE FROM nfsGroupMembers WHERE ngmID = 2');
$t->check('the storage node was deleted: nothing', '' === $kept() && null === ImageMoveJob::lastKept(1));
$rig->sql('DELETE FROM auditLog');
$t->check('no row any more: nothing', '' === $kept());
$m->seed();
$audit('image.move.kept', 'Node 1, pool 51 to 52. The files changed.');
$t->check('kept: it is there before the next move', '' !== $kept());
[$status, $body] = $post('movecurrent', EDITOR, ['nodeid' => '1', 'poolid' => (string)MoveRig::TO]);
$t->check("a new move removes it: $status", 202 === $status && '' === $body['kept'] && '' === $kept() && null === ImageMoveJob::lastKept(1));
[$status, $body] = $post('cancelmove', EDITOR, $shown());
$t->check("...also after its cancel, so there is one text for one end: $status", 200 === $status && '' !== $body['canceled'] && '' === $body['kept'] && '' === $kept());

$t->finish();
