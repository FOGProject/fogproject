<?php
/**
 * A named multicast session is made from the image list, the image edit page
 * and Tasks > Active Multicast Tasks, and the Multicast Image page gives way
 * to the Tasks tab.
 *
 * - Each of the three shows its button only to a user whom the create post
 *   accepts: image.task and the Multi-Cast task type.
 * - No page draws the form. One GET sub answers it, to the same user only.
 * - The menu entry and the old page stay for a user who cannot see and cancel
 *   sessions on the Tasks tab. Everybody else is redirected.
 * - A disabled image is refused, for Current and for an archived generation.
 * - The Tasks tab names the image only for a user who may see it.
 *
 * The browser's half is tests/multicast-session-dialog.test.sh.
 *
 * Usage: php tests/multicast-session-entry.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Items\Image;
use FOG\Items\TaskType;
use FOG\Items\User;
use FOG\Pages\ImageManagement;
use FOG\Pages\TaskManagement;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/pages-filter-input-fixture.php';

FogTestHarness::boot('multicast-session-entry');
$db = FogTestHarness::fakeDb();

$user = (new User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_taskTypes', [1 => 'Deploy', 8 => 'Multi-Cast']);

$db->responder = static function ($sql, $params) use ($db) {
    $db->error = false;
    if (false !== strpos($sql, 'SELECT `ttID`, `ttKernelArgs`')) {
        // TaskType::_withCustom() reads every row, so this is a list of rows.
        return [['ttID' => 8, 'ttKernelArgs' => '']];
    }
    if (false !== strpos($sql, 'taskTypes')) {
        return [
            'ttID' => 8, 'ttName' => 'Multi-Cast', 'ttDescription' => '', 'ttIcon' => 'share-alt',
            'ttKernel' => '', 'ttKernelArgs' => '', 'ttType' => '', 'ttIsAdvanced' => 0,
            'ttIsAccess' => 'both', 'ttInitrd' => ''
        ];
    }
    return null;
};

$as = static function ($node, $sub, array $perms) {
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = $sub;
};
$may = ['image.view', 'image.task', 'tasktype.8'];

// The redirect ends the request, so it runs in a child.
if ('' !== (string)getenv('MSE_CHILD')) {
    $as('image', 'multicast', explode(',', (string)getenv('MSE_CHILD')));
    register_shutdown_function(static function () {
        echo "\nMSE-CODE:" . (int)http_response_code();
    });
    ob_start();
    (new \ReflectionClass(ImageManagement::class))->newInstanceWithoutConstructor()->multicast();
    echo ob_get_clean();
    FogTestHarness::verdict(0);
}

$t = new FogChecks();

$bare = static function ($class) {
    return (new \ReflectionClass($class))->newInstanceWithoutConstructor();
};
$call = static function ($object, $method, array $args = []) {
    $reflect = new \ReflectionMethod($object, $method);
    if (PHP_VERSION_ID < 80100) {
        $reflect->setAccessible(true);
    }
    ob_start();
    $out = $reflect->invokeArgs(is_object($object) ? $object : null, $args);
    $echoed = ob_get_clean();
    return null === $out ? $echoed : $out;
};

// Who gets the buttons.
foreach (
    [
        'image.task and the type' => [$may, true],
        'full access' => [['*'], true],
        'no task type 8' => [['image.view', 'image.task', 'tasktype.1'], false],
        'no image.task' => [['image.view', 'task.task', 'tasktype.8'], false]
    ] as $who => list($perms, $want)
) {
    $as('image', 'list', $perms);
    $list = $bare(ImageManagement::class)->queueTaskActions();
    $list['html'] = ImageManagement::makeActionGroup($list['items'], 'right', 'success');
    $t->check(
        "$who: the list button",
        $want === (false !== strpos($list['html'], 'id="quicktask-8"'))
    );
    $t->check("$who: the list dialog", $want === (false !== strpos($list['modal'], 'id="session-create-modal"')));
    $t->check("$who: the list draws no form", false === strpos($list['html'] . $list['modal'], 'session-create-form'));
}
$as('image', 'list', $may);
$list = $bare(ImageManagement::class)->queueTaskActions();
$list['html'] = ImageManagement::makeActionGroup($list['items'], 'right', 'success');
$t->check(
    'the list button starts disabled and carries the task type name',
    1 === preg_match('#^<button id="quicktask-8"[^>]* disabled="disabled"[^>]*>.*Multi-Cast</button>$#', $list['html'])
);

// The Tasks tab: Create session is the one primary button, rightmost.
foreach (
    [
        'may create' => [['task.view', 'task.task', 'image.task', 'tasktype.8'], true],
        'no image.task' => [['task.view', 'task.task', 'tasktype.8'], false],
        'no task type 8' => [['task.view', 'image.task', 'tasktype.1'], false]
    ] as $who => list($perms, $want)
) {
    $as('task', 'activemulticast', $perms);
    $html = $call($bare(TaskManagement::class), '_paneButtons', ['activemulticast', 'multicast']);
    $t->check("Tasks, $who: Create session", $want === (false !== strpos($html, 'id="task-session-create"')));
    $t->check("Tasks, $who: Create session is the only primary button", (int)$want === substr_count($html, 'btn-primary'));
    if ($want) {
        $t->check(
            'Create session is primary, right, and emitted before Request PIN',
            1 === preg_match('#id="task-session-create" class="btn btn-primary float-end".*id="request-pin-multicast" class="btn btn-secondary request-pin float-end#s', $html)
        );
    }
}
$as('task', 'active', ['*']);
$html = $call($bare(TaskManagement::class), '_paneButtons', ['active', 'active']);
$t->check('no other pane has Create session', false === strpos($html, 'session-create'));
$as('task', 'activemulticast', ['*']);
$html = $call($bare(TaskManagement::class), '_multicastPane');
$t->check(
    'the Tasks tab has the image name and progress columns, and no Site with no sites',
    false !== strpos($html, 'Image Name') && false !== strpos($html, 'Progress') && false === strpos($html, '>Site<')
);

// The image edit page's button.
$edit = static function () use ($bare) {
    $page = $bare(ImageManagement::class);
    $obj = new \ReflectionProperty(FOGPage::class, 'obj');
    if (PHP_VERSION_ID < 80100) {
        $obj->setAccessible(true);
    }
    $obj->setValue($page, (new Image())->set('id', 7)->set('name', 'lab'));
    ob_start();
    $page->imageGeneral();
    return ob_get_clean();
};
$as('image', 'edit', $may);
$html = $edit();
$t->check(
    'the General card has Multi-Cast, secondary, naming the image',
    1 === preg_match('#<button id="image-multicast" class="btn btn-secondary float-end" type="button" data-image="7" data-label="lab - \(7\)">#', $html)
);
$as('image', 'edit', ['image.view', 'image.edit', 'tasktype.8']);
$t->check('the General card has none without image.task', false === strpos($edit(), 'id="image-multicast"'));

// The form alone, from the one GET sub, under the permission of the post.
$t->check(
    'the GET asks the permission the create post asks',
    'image.task' === Authorization::resolvePagePermission('image', 'sessionCreateModal', false)
        && 'image.task' === Authorization::resolvePagePermission('image', 'multicast', true)
);

/** jsonSend() ends the request; this throws the status instead. */
class MseSent extends \Exception
{
}
class MseImagePage extends ImageManagement
{
    public function __construct()
    {
    }
    protected static function jsonSend($code, $body)
    {
        throw new MseSent((string)$body, (int)$code);
    }
}

// A plugin that adds a field to the form, through the hook.
$hooks = self_hooks();
FogTestHarness::setStatic('FOGBase', 'HookManager', $hooks);
function self_hooks()
{
    return new class () {
        public $fired = [];

        public $imageScope = null;

        public function processEvent($event, $args = [])
        {
            if ('IMAGE_MULTICAST_SESSION_FIELDS' === $event) {
                $this->fired[] = array_keys($args);
                $args['fields']['<label for="plugin-field">Plugin</label>']
                    = '<input type="text" name="pluginfield" id="plugin-field"/>';
            }
            if ('API_SCOPE_WHERE' === $event && 'image' === $args['classname']
                && null !== $this->imageScope
            ) {
                $args['where'] = sprintf($this->imageScope, $args['idExpr'] ?? '`images`.`imageID`');
            }
        }

        public $data = [];

        public function hasListeners($event)
        {
            return 'API_SCOPE_WHERE' === $event && null !== $this->imageScope;
        }

        public function listenerCount($event)
        {
            return $this->hasListeners($event) ? 1 : 0;
        }
    };
}

$as('image', 'sessionCreateModal', $may);
$page = new MseImagePage();
ob_start();
$page->sessionCreateModal();
$html = ob_get_clean();
$t->check(
    'the form posts to the one create path, from any page',
    false !== strpos($html, 'action="../management/index.php?node=image&sub=multicast&tab=session-create"')
);
$missing = [];
foreach (['sessionname', 'sessioncount', 'sessiontimeout', 'archiveGeneration', 'sessionshutdown'] as $name) {
    if (false === strpos($html, "name=\"$name\"")) {
        $missing[] = $name;
    }
}
$t->check('the form has every field; missing: ' . implode(' ', $missing), !$missing);
$t->check('a plugin field is in the fetched form', false !== strpos($html, 'name="pluginfield"'));
$t->check('the hook got the fields as before', [['fields']] === $hooks->fired);
$t->check('the sub answers the form alone', 0 === strpos($html, '<form') && false === strpos($html, 'class="modal'));

$as('image', 'sessionCreateModal', ['image.view', 'image.task', 'tasktype.1']);
$status = 0;
ob_start();
try {
    $page->sessionCreateModal();
} catch (MseSent $sent) {
    $status = $sent->getCode();
}
$html = ob_get_clean();
$t->check('without task type 8 the form is refused', 403 === $status && '' === $html);

// A disabled image, before anything is written.
$responder = $db->responder;
// A whole row, so the load warns of no missing column.
$columns = [];
foreach (['Image', 'OS', 'ImageType', 'ImagePartitionType'] as $class) {
    $vars = (new \ReflectionClass('FOG\\Items\\' . $class))->getDefaultProperties();
    $columns += array_fill_keys($vars['databaseFields'], '');
}
$row = [
    'imageID' => 10, 'imageName' => 'off', 'imagePath' => 'off', 'imageTypeID' => 1,
    'imagePartitionTypeID' => 1, 'imageOSID' => 1, 'imageEnabled' => 0, 'imageEngine' => 'partclone'
] + $columns;
$db->responder = static function ($sql, $params) use ($db, $responder, $row) {
    if (preg_match('/FROM `images`/', $sql)) {
        $db->error = false;
        return $row;
    }
    return $responder($sql, $params);
};
$as('image', 'multicast', ['*']);
foreach (['current', 'archive:0'] as $generation) {
    $_POST['archiveGeneration'] = $generation;
    $GLOBALS['filter_input_fixture'][INPUT_POST] = ['sessionname' => 's', 'image' => '10'];
    $refused = '';
    try {
        (new MseImagePage())->sessionCreate();
    } catch (\Exception $e) {
        $refused = get_class($e) . ': ' . $e->getMessage();
    }
    $t->check(
        "a disabled image is refused for $generation; got $refused",
        'FOG\\Exception\\DeployRefused: Image is not enabled' === $refused
    );
}
unset($_POST['archiveGeneration'], $GLOBALS['filter_input_fixture']);
$db->responder = $responder;

// The Tasks tab names an image only for a user who may see it: the image
// scope is part of the join, so the session row stays.
$query = static function () use ($db) {
    $from = count($db->pdo->log);
    $db->pdo->rowCount = 0;
    ob_start();
    try {
        $page = new class () extends TaskManagement {
            public function __construct()
            {
            }
            protected static function jsonSend($code, $body)
            {
                throw new MseSent((string)$body, (int)$code);
            }
        };
        $page->getActiveMulticastTasks();
    } catch (MseSent $sent) {
        // The answer is not the point, the statements are.
    }
    ob_end_clean();
    $data = '';
    foreach (array_slice($db->pdo->log, $from) as $sql) {
        if (false !== strpos($sql, 'CROSS JOIN `taskTypes`') && false !== strpos($sql, '`imageName`')) {
            $data = $sql;
        }
    }
    return $data;
};
$as('task', 'activemulticast', ['task.view']);
$hooks->imageScope = '%s IN (10)';
$sql = $query();
$t->check(
    "a site-limited user: the image scope is in the image join; got $sql",
    1 === preg_match('#LEFT OUTER JOIN `images` ON `multicastSessions`\.`msImage` = `images`\.`imageID` AND \(.*`images`\.`imageID` IN \(10\).*\)\s+WHERE#s', $sql)
);
$hooks->imageScope = null;

// The old page and its menu entry.
$as('image', 'list', ['*']);
foreach (
    [
        'sees and cancels on the tab' => [['task.view', 'task.task', 'image.task', 'image.view'], true],
        'full access' => [['*'], true],
        'image.task with no task.view' => [['image.view', 'image.task', 'tasktype.8'], false],
        'task.view with no task.task' => [['image.view', 'image.task', 'task.view'], false]
    ] as $who => list($perms, $gone)
) {
    $as('image', 'list', $perms);
    $t->check("$who: the tab replaces the page", $gone === ImageManagement::tasksTabReplacesPage());
    $menu = $call(FOGPage::class, '_buildSubMenuItems', ['image']);
    $t->check("$who: the Multicast Image menu entry", $gone !== isset($menu['multicast']));

    $env = getenv();
    $env['MSE_CHILD'] = implode(',', $perms);
    $process = proc_open([PHP_BINARY, __FILE__], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    proc_close($process);
    $drew = false !== strpos($out, 'multicast-sessions-table');
    $t->check(
        "$who: the old URL " . ($gone ? 'redirects' : 'draws the page') . '; got ' . substr($out . $err, -200),
        $gone ? !$drew && false !== strpos($out, 'MSE-CODE:302') : $drew && false !== strpos($out, 'id="session-cancel"')
    );
}

$t->finish();
