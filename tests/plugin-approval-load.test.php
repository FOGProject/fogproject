<?php
/**
 * A process of root loads an external plugin only from an approved copy (#3928).
 *
 * When uploads are on, FOG_PLUGIN_DIR belongs to the web server user. FOG ran
 * its code as root in four places: the vendor/autoload.php of every plugin,
 * every manifest, the hooks and events of installed plugins, and a class on
 * demand. Each place is tried here through its real caller:
 *
 *   - `planted` is only in the plugin folder, `approved` also has an approved
 *     copy. The web server user loads both, from the plugin folder.
 *   - Root loads the approved copy of `approved` and nothing else.
 *   - Root does not follow a link in lib/plugins to a planted plugin.
 *   - Root runs from a copy of the code (#3929). A plugin or a link that an
 *     admin put in the web folder does not load, and there is a reason to log.
 *   - An approved copy that another user owns or can write, or that holds a
 *     link, is refused, and so is one below a folder like that.
 *   - Root writes no plugin row and no asset link at boot.
 *   - An approved copy that does not fit this FOG does not load.
 *   - The Plugins page has a note, with the command, for `planted` only.
 *
 * Every file of a fixture plugin writes its name into a file when it runs, so
 * a check sees which copy ran and not only which class exists.
 *
 * The process that does the work is this file again, with PROBE set. Three
 * users run it: the web server user is whoever runs the test, root is uid 0
 * in tests/lib/ns-root.sh, and a process whose user ID cannot be read is PHP
 * without posix_geteuid(). The last one needs no namespace, so the planted
 * plugin is tried on every machine.
 *
 * Usage: php tests/plugin-approval-load.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 */

use FOG\Base\FOGBase;
use FOG\Base\FOGCore;
use FOG\Db\PDODB;
use FOG\Items\Plugin;
use FOG\Pages\PluginManagement;

/**
 * Writes one fixture plugin.
 *
 * @param string $dir    the plugin's folder
 * @param string $say    what its files write when they run
 * @param string $fogMax the newest FOG it runs on, '' for any
 *
 * @return void
 */
function palPlugin(string $dir, string $say, string $fogMax = ''): void
{
    $name = basename($dir);
    $ns = 'FOG\\Plugins\\' . ucfirst($name);
    $ran = static function ($place) use ($say) {
        return 'file_put_contents(getenv("PROBE_LOG"), "' . $say . ' ' . $place . '\n", FILE_APPEND);';
    };
    $class = ucfirst($name);
    $files = [
        'vendor/autoload.php' => $ran('vendor')
            . ' $l = new \Composer\Autoload\ClassLoader();'
            . ' $l->setPsr4("' . $class . 'Vendor\\\\", __DIR__); $l->register(); return $l;',
        'config/plugin.config.php' => $ran('manifest')
            . ' $fog_plugin = ["name" => "' . $name . '", "version" => "1.0", "fog_max" => "' . $fogMax . '"];',
        'src/Hooks/' . $class . 'Hook.php' => 'namespace ' . $ns . '\Hooks; ' . $ran('hook')
            . ' class ' . $class . 'Hook extends \FOG\Base\Hook { public $active = true; }',
        'src/Events/' . $class . 'Event.php' => 'namespace ' . $ns . '\Events; ' . $ran('event')
            . ' class ' . $class . 'Event extends \FOG\Base\Event { public $active = true; }',
        'src/Items/' . $class . 'Item.php' => 'namespace ' . $ns . '\Items; ' . $ran('class')
            . ' class ' . $class . 'Item { }',
    ];
    foreach ($files as $file => $code) {
        @mkdir(dirname($dir . '/' . $file), 0755, true);
        file_put_contents($dir . '/' . $file, '<?php ' . $code . "\n");
    }
}

// --------------------------------------------------------------- the process

if (in_array(getenv('PROBE'), ['boot', 'page'], true)) {
    // A whole boot: the autoloaders, then what LoadGlobals does.
    if (false !== getenv('PROBE_UID')) {
        posix_setegid((int)getenv('PROBE_UID'));
        posix_seteuid((int)getenv('PROBE_UID'));
    }
    $opt = getenv('PROBE_OPT');
    define('FOG_BASE_DIR', $opt . '/fog');
    define('FOG_WEB_DIR', $opt . '/web');
    define('FOG_PLUGIN_DIR', $opt . '/fog/plugins');
    define('FOG_VERSION', '1.8.0');
    require __DIR__ . '/lib/fog-test-harness.php';
    ini_set('error_log', getenv('PROBE_LOG') . '.err');
    FogTestHarness::boot('plugin-approval-load');
    // The real PDODB on SQLite, with two installed and active plugins.
    $lite = new \PDO('sqlite::memory:');
    $lite->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $lite->exec('CREATE TABLE `globalSettings` (`settingKey` TEXT PRIMARY KEY, `settingValue` TEXT)');
    $lite->exec("INSERT INTO `globalSettings` VALUES ('FOG_PLUGINSYS_ENABLED', '1')");
    $columns = FOGCore::getClass('Plugin', '', true)['databaseFields'];
    $lite->exec('CREATE TABLE `plugins` (`' . implode('` TEXT, `', $columns) . '` TEXT)');
    $lite->prepare(
        'INSERT INTO `plugins` (`pID`, `pName`, `pInstalled`, `pState`, `pVersion`, `pLocation`)'
        . " VALUES (1, 'planted', 1, 1, :v, '/x/planted/'), (2, 'approved', 1, 1, :v, '/x/approved/')"
    )->execute([':v' => (string)getenv('PROBE_ROW_VERSION')]);
    if (false !== getenv('PROBE_SQL')) {
        $lite->exec(getenv('PROBE_SQL'));
    }
    FogTestHarness::setStatic(PDODB::class, '_link', $lite);
    FogTestHarness::setStatic(PDODB::class, '_dbName', 'main');
    $db = new PDODB();
    FogTestHarness::setStatic('FOGBase', 'DB', $db);
    FogTestHarness::setStatic('DatabaseManager', 'DB', $db);
    $table = static function () use ($lite): array {
        return $lite->query('SELECT * FROM `plugins` ORDER BY `pID`')->fetchAll(\PDO::FETCH_ASSOC);
    };
    if ('page' === getenv('PROBE')) {
        // What the grid of the Plugins page gets. It echoes JSON and exits.
        FogTestHarness::setStatic('FOGBase', 'ajax', true);
        FogTestHarness::markVerdict();
        (new PluginManagement())->index();
    }
    $before = $table();
    FOGBase::$pluginsinstalled = FogTestHarness::callStatic('FOGBase', 'getActivePlugins');
    FogTestHarness::getStatic('FOGBase', 'HookManager')->load();
    FogTestHarness::getStatic('FOGBase', 'EventManager')->load();
    class_exists('FOG\Plugins\Planted\Items\PlantedItem');
    class_exists('FOG\Plugins\Approved\Items\ApprovedItem');
    Plugin::readManifest(FOG_PLUGIN_DIR . '/planted/');
    echo json_encode(
        [
            'active' => FOGBase::$pluginsinstalled,
            'changed' => $before !== $table(),
            'links' => array_values(array_diff((array)scandir(FOG_WEB_DIR . '/lib/plugins'), ['.', '..'])),
            'notices' => Plugin::approvalNotices(),
        ]
    );
    FogTestHarness::verdict();
}
if ('link' === getenv('PROBE')) {
    // Only the autoloaders, in a web folder whose lib/plugins holds a link.
    $opt = getenv('PROBE_OPT');
    define('FOG_BASE_DIR', $opt . '/fog');
    define('FOG_CACHE_DIR', getenv('PROBE_LOG') . '.cache');
    define('FOG_PLUGIN_DIR', $opt . '/none');
    ini_set('error_log', getenv('PROBE_LOG') . '.err');
    if (false !== getenv('PROBE_CODE')) {
        // The code is a copy beside the web folder, as for a service of root.
        define('FOG_WEB_DIR', $opt . '/ownweb');
    }
    require $opt . (getenv('PROBE_CODE') ?: '/linkweb') . '/commons/init.php';
    new Initiator();
    class_exists('FOG\Plugins\Planted\Items\PlantedItem');
    class_exists('FOG\Plugins\Shipped\Items\ShippedItem');
    echo json_encode(
        [
            'files' => array_map('basename', Initiator::pluginFileList()),
            // For this process the link is one that an admin made: it points
            // to no plugin of FOG_PLUGIN_DIR.
            'link' => Plugin::rootFault('planted'),
            'shipped' => Plugin::rootFault('shipped'),
            'own' => Plugin::rootFault('own'),
            'none' => Plugin::rootFault('none'),
        ]
    );
    exit(0);
}
if ('fault' === getenv('PROBE')) {
    // Why root refuses the approved copy, for the copy that a case broke.
    // Broken before the boot: the answer is kept from the first question on.
    if (false === getenv('FOG_NS_ROOT')) {
        exit("FAIL: this changes /opt, so it runs only in tests/lib/ns-root.sh\n");
    }
    exec((string)getenv('PROBE_BREAK'), $unused, $rc);
    define('FOG_BASE_DIR', '/opt/fog');
    define('FOG_SESSION_DIR', '/tmp');
    require dirname(__DIR__) . '/packages/web/commons/init.php';
    new Initiator();
    echo json_encode(['rc' => $rc, 'fault' => Initiator::approvedPluginFault((string)getenv('PROBE_NAME'))]);
    // The user outside cannot delete what belongs to another one.
    exec('chown -hR 0:0 /opt 2>/dev/null');
    exit(0);
}

// ------------------------------------------------------------------ the test

require __DIR__ . '/lib/fog-test-harness.php';
$t = new FogChecks();
$repo = dirname(__DIR__);
$work = trim((string)shell_exec('mktemp -d'));
if (!is_dir($work)) {
    fwrite(STDERR, "FAIL: no scratch folder\n");
    exit(1);
}
chmod($work, 0755);
register_shutdown_function(
    static function () use ($work) {
        exec('rm -rf ' . escapeshellarg($work));
    }
);

palPlugin($work . '/fog/plugins/planted', 'planted');
palPlugin($work . '/fog/plugins/approved', 'uploaded');
palPlugin($work . '/fog/plugins-approved/approved', 'root-copy');
@mkdir($work . '/web/lib/plugins', 0755, true);
// A web folder of its own for the link: init.php takes BASEPATH from its place.
@mkdir($work . '/linkweb/commons', 0755, true);
copy($repo . '/packages/web/commons/init.php', $work . '/linkweb/commons/init.php');
symlink($repo . '/packages/web/vendor', $work . '/linkweb/vendor');
symlink($repo . '/packages/web/src', $work . '/linkweb/src');
palPlugin($work . '/linkweb/lib/plugins/shipped', 'shipped');
symlink($work . '/fog/plugins/planted', $work . '/linkweb/lib/plugins/planted');
// The copy that the services of root run from (#3929), and a web folder with
// what an admin added there: a plugin and a link. The copy has neither.
@mkdir($work . '/codecopy/commons', 0755, true);
copy($repo . '/packages/web/commons/init.php', $work . '/codecopy/commons/init.php');
symlink($repo . '/packages/web/vendor', $work . '/codecopy/vendor');
symlink($repo . '/packages/web/src', $work . '/codecopy/src');
palPlugin($work . '/codecopy/lib/plugins/shipped', 'shipped');
palPlugin($work . '/ownweb/lib/plugins/shipped', 'web-shipped');
palPlugin($work . '/ownweb/lib/plugins/own', 'own');
symlink($work . '/fog/plugins/planted', $work . '/ownweb/lib/plugins/planted');
exec('chmod -R go-w ' . escapeshellarg($work));

/**
 * Runs this file as one of the three users.
 *
 * @param string $user web, root or unknown
 * @param array  $env  PROBE and what it reads
 *
 * @return array ['ran' => the lines that the plugin files wrote, 'err' => the
 *               error log, 'out' => what the process answered]
 */
$run = static function (string $user, array $env) use ($work, $repo): array {
    static $n = 0;
    $log = $work . '/ran.' . ++$n;
    foreach (['', '.err'] as $end) {
        // Another user of the namespace writes them too.
        touch($log . $end);
        chmod($log . $end, 0666);
    }
    $opt = 'root' === $user ? '/opt' : $work;
    $env += ['PROBE_LOG' => 'root' === $user ? '/opt/' . basename($log) : $log, 'PROBE_OPT' => $opt];
    $cmd = 'env';
    foreach ($env as $key => $value) {
        $cmd .= ' ' . escapeshellarg($key . '=' . $value);
    }
    if ('root' === $user) {
        $cmd .= ' bash ' . escapeshellarg($repo . '/tests/lib/ns-root.sh') . ' ' . escapeshellarg($work);
    }
    $cmd .= ' ' . escapeshellarg(PHP_BINARY)
        . ('unknown' === $user ? ' -d disable_functions=posix_geteuid' : '')
        . ' ' . escapeshellarg(__FILE__);
    exec($cmd . ' 2>&1', $out, $status);
    $text = implode("\n", $out);
    $lines = array_values(array_unique(array_filter(explode("\n", (string)file_get_contents($log)))));
    sort($lines);
    return [
        'ran' => $lines,
        'err' => (string)@file_get_contents($log . '.err'),
        'out' => 0 === $status ? json_decode($text, true) : null,
        'text' => $text,
    ];
};
$places = ['class', 'event', 'hook', 'manifest', 'vendor'];
$say = static function (string ...$who) use ($places): array {
    $lines = [];
    foreach ($who as $one) {
        foreach ($places as $place) {
            $lines[] = $one . ' ' . $place;
        }
    }
    sort($lines);
    return $lines;
};
/**
 * Checks one place at a time, so a failure names it.
 */
$only = static function (string $who, array $got, array $want) use ($t): void {
    foreach (array_unique(array_merge($got['ran'], $want)) as $line) {
        $t->check(
            "$who: " . (in_array($line, $want, true) ? 'runs' : 'does not run') . " \"$line\"",
            in_array($line, $want, true) === in_array($line, $got['ran'], true)
        );
    }
    $t->check("$who: the process answers (" . substr($got['text'], 0, 300) . ')', is_array($got['out']));
};

/**
 * Checks whose classes the scan of the plugin folders found. The hooks and
 * events come from this list. The active plugins are a second check behind it,
 * so what ran does not show a scan that holds too much.
 */
$scan = static function (string $who, array $got, array $want) use ($t): void {
    $found = preg_replace('/(Hook|Event|Item)\.php$/', '', $got['out']['files'] ?? ['no answer']);
    $found = array_values(array_unique($found));
    sort($found);
    $t->check("$who: the scan finds the classes of " . implode(', ', $want) . ' (' . implode(', ', $found) . ')', $want === $found);
};

$isRoot = 0 === posix_geteuid();
$canNamespace = 0 === (static function () use ($repo): int {
    exec('bash ' . escapeshellarg($repo . '/tests/lib/ns-root.sh') . ' --probe 2>/dev/null', $unused, $rc);
    return $rc;
})();

exec('unshare --map-root-user --map-auto true >/dev/null 2>&1', $unused, $rc);
$otherUser = $isRoot || 0 === $rc;

if (!$isRoot) {
    $web = $run('web', ['PROBE' => 'boot', 'PROBE_ROW_VERSION' => '0.9']);
    $only('web user', $web, $say('planted', 'uploaded'));
    $t->check('web user: both plugins are active', ['approved', 'planted'] === ($web['out']['active'] ?? null));
    $t->check('web user: writes the plugin rows', true === ($web['out']['changed'] ?? null));
    $t->check('web user: makes the asset links', ['approved', 'planted'] === ($web['out']['links'] ?? null));
    $t->check('web user: says nothing about approvals', [] === ($web['out']['notices'] ?? null));
    exec('rm -f ' . escapeshellarg($work) . '/web/lib/plugins/*');
    $link = $run('web', ['PROBE' => 'link']);
    $only('web user, link in lib/plugins', $link, [
        'planted class', 'planted vendor', 'shipped class', 'shipped vendor'
    ]);
    $scan('web user', $link, ['Planted', 'Shipped']);
} else {
    echo "SKIP: run as root, so the part of the web server user did not run\n";
}

// The user ID cannot be read: root, and here no approved copy belongs to root.
$unknown = $run('unknown', ['PROBE' => 'boot', 'PROBE_ROW_VERSION' => '0.9']);
if (!$isRoot) {
    $only('unknown user', $unknown, []);
}
$t->check('unknown user: writes no plugin row', false === ($unknown['out']['changed'] ?? null));
$t->check('unknown user: makes no asset link', [] === ($unknown['out']['links'] ?? null));
$link = $run('unknown', ['PROBE' => 'link']);
$t->check(
    'unknown user: does not follow a link in lib/plugins',
    ['shipped class', 'shipped vendor'] === $link['ran']
);
$scan('unknown user', $link, ['Shipped']);

if (!$canNamespace) {
    echo "SKIP: no user and mount namespaces, so the part of root did not run\n";
    $t->finish();
}

$root = $run('root', ['PROBE' => 'boot', 'PROBE_ROW_VERSION' => '1.0']);
$only('root', $root, $say('root-copy'));
$t->check('root: only the approved plugin is active', ['approved'] === ($root['out']['active'] ?? null));
$t->check('root: writes no plugin row', false === ($root['out']['changed'] ?? null));
$t->check('root: makes no asset link', [] === ($root['out']['links'] ?? null));
$notices = $root['out']['notices'] ?? [];
$t->check('root: one notice, for the plugin that is not approved', 1 === count($notices));
$t->check(
    'root: it names the plugin and the exact command',
    false !== strpos($notices[0] ?? '', 'the plugin planted:')
    && false !== strpos($notices[0] ?? '', '/opt/fog/bin/fog-plugin-approve.sh approve planted')
);
$link = $run('root', ['PROBE' => 'link']);
$only('root, link in lib/plugins', $link, ['root-copy vendor', 'shipped class', 'shipped vendor']);
$scan('root', $link, ['Approved', 'Shipped']);
$t->check(
    'root, link in lib/plugins: there is a reason to log',
    '/opt/linkweb/lib/plugins/planted is a symbolic link' === ($link['out']['link'] ?? null)
);
$t->check('root: no reason for a plugin that ships with FOG', '' === ($link['out']['shipped'] ?? null));
$copied = $run('root', ['PROBE' => 'link', 'PROBE_CODE' => '/codecopy']);
$only('root, code in a copy', $copied, ['root-copy vendor', 'shipped class', 'shipped vendor']);
$t->check(
    'root, code in a copy: it names what is only in the web folder, and why',
    [
        '/opt/ownweb/lib/plugins/planted is a symbolic link',
        '/opt/ownweb/lib/plugins/own did not come with FOG',
        '',
        '',
    ] === [
        $copied['out']['link'] ?? null,
        $copied['out']['own'] ?? null,
        $copied['out']['shipped'] ?? null,
        $copied['out']['none'] ?? null,
    ]
);

// The Plugins page, for a web server user who sees copies that root owns.
if ($otherUser) {
    $page = ['PROBE' => 'page', 'PROBE_UID' => '1', 'PROBE_ROW_VERSION' => '1.0'];
    $notes = static function (array $got): ?array {
        return isset($got['out']['data']) ? array_column($got['out']['data'], 'unapproved', 'name') : null;
    };
    $got = $run('root', $page);
    $shown = $notes($got);
    $t->check('the page answers (' . substr($got['text'], -300) . ')', null !== $shown);
    $t->check(
        'the page: the plugin that is not approved has the note with the command',
        false !== strpos($shown['planted'] ?? '', 'do not run in the FOG services that run as root')
        && false !== strpos($shown['planted'] ?? '', '/opt/fog/bin/fog-plugin-approve.sh approve planted')
    );
    $t->check('the page: the approved plugin has no note', '' === ($shown['approved'] ?? null));
    $shown = $notes($run('root', $page + ['PROBE_SQL' => 'UPDATE `plugins` SET `pInstalled` = 0']));
    $t->check('the page: a plugin that is not installed has no note', '' === ($shown['planted'] ?? null));
}

// An update changes the row and the plugin folder, and root keeps its copy.
$newer = $run('root', ['PROBE' => 'boot', 'PROBE_ROW_VERSION' => "2.0\nforged line"]);
$only('root, after an update', $newer, $say('root-copy'));
$notices = array_values(preg_grep('/plugin approved/', $newer['out']['notices'] ?? []));
$t->check('root, after an update: one line about the versions', 1 === count($notices));
$t->check(
    'root, after an update: it holds both versions, and no line break',
    false !== strpos($notices[0] ?? '', 'version 1.0 of')
    && false !== strpos($notices[0] ?? '', '2.0?forged?line')
);

// Its folder is deleted by hand, and root keeps its copy.
exec('mv ' . escapeshellarg($work . '/fog/plugins/approved') . ' ' . escapeshellarg($work . '/gone'));
$gone = $run('root', ['PROBE' => 'boot', 'PROBE_ROW_VERSION' => '1.0']);
$notices = array_values(preg_grep('/still load/', $gone['out']['notices'] ?? []));
$t->check(
    'root, the plugin folder is gone: one line, with the command that stops it',
    1 === count($notices)
    && false !== strpos($notices[0], 'the plugin approved,')
    && false !== strpos($notices[0], '/opt/fog/bin/fog-plugin-approve.sh remove approved')
);
exec('mv ' . escapeshellarg($work . '/gone') . ' ' . escapeshellarg($work . '/fog/plugins/approved'));

// The approved copy is for an older FOG, and the row still says active.
palPlugin($work . '/fog/plugins-approved/approved', 'root-copy', '1.0');
$old = $run('root', ['PROBE' => 'boot', 'PROBE_ROW_VERSION' => '1.0']);
$t->check('root, incompatible copy: no hook and no event', [] === preg_grep('/hook|event/', $old['ran']));
$t->check('root, incompatible copy: it is not active', [] === ($old['out']['active'] ?? null));
$t->check('root, incompatible copy: writes no plugin row', false === ($old['out']['changed'] ?? null));
palPlugin($work . '/fog/plugins-approved/approved', 'root-copy');

// ---------------------------------------------- the copies that root refuses

$copy = '/opt/fog/plugins-approved/approved';
$inside = $copy . '/src/Items/ApprovedItem.php';
$cases = [
    'nothing wrong' => ['true', ''],
    'a file that others can write' => ["chmod o+w $inside", 'can be written by another user'],
    'a file that the group can write' => ["chmod g+w $inside", 'can be written by another user'],
    'a folder that others can write' => ["chmod o+w $copy/src", 'can be written by another user'],
    'a link to /etc in it' => ["ln -s /etc $copy/src/etc", 'is a symbolic link'],
    'a link in place of a file' => ["ln -sf /etc/hostname $inside", 'is a symbolic link'],
    'a pipe in it' => ["mkfifo $copy/pipe", 'is not a file or a folder'],
    'the copy is a link' => ["mv $copy $copy.x && ln -s $copy.x $copy", 'is a symbolic link'],
    'the folder of the copies is writable' => ['chmod g+w /opt/fog/plugins-approved', 'can be written by another user'],
    'a folder further up is writable' => ['chmod o+w /opt/fog', 'can be written by another user'],
    'a folder further up is a link' => ['mv /opt/fog /opt/f && ln -s /opt/f /opt/fog', '/opt/fog is a symbolic link'],
    'no approved copy' => ["rm -r $copy", 'it has no approved copy'],
];
// A file of this machine's root is not root's here, as in a container.
$cases['a file of a user outside the namespace'] = [
    "mount --bind /etc/hostname $inside", 'does not belong to root'
];
if ($otherUser) {
    $cases['a file of another user'] = ["chown 1 $inside", 'does not belong to root'];
    $cases['a folder further up of another user'] = ['chown 1 /opt/fog', '/opt/fog does not belong to root'];
} else {
    echo "SKIP: no subordinate user IDs, so the page and the chown cases did not run\n";
}
foreach ($cases as $label => [$break, $want]) {
    exec('cp -a ' . escapeshellarg($work . '/fog') . ' ' . escapeshellarg($work . '/keep'));
    $got = $run('root', ['PROBE' => 'fault', 'PROBE_BREAK' => $break, 'PROBE_NAME' => 'approved'])['out'];
    $t->check("refused: $label: the case is set up", 0 === ($got['rc'] ?? 1));
    $t->check(
        "refused: $label (" . ($got['fault'] ?? 'no answer') . ')',
        '' === $want ? '' === ($got['fault'] ?? null) : false !== strpos($got['fault'] ?? '', $want)
    );
    exec(
        'rm -rf ' . escapeshellarg($work . '/fog') . ' ' . escapeshellarg($work . '/f')
        . '; mv ' . escapeshellarg($work . '/keep') . ' ' . escapeshellarg($work . '/fog')
    );
}
foreach (['../plugins/planted', '..', '.new.abc', "approved\n", 'Approved', ''] as $name) {
    $got = $run('root', ['PROBE' => 'fault', 'PROBE_BREAK' => 'true', 'PROBE_NAME' => $name])['out'];
    $t->check(
        'refused: the name ' . json_encode($name),
        'the name is not a plugin name' === ($got['fault'] ?? null)
    );
}
// `unshare -r` alone: the real / belongs to nobody there, so nothing passes.
if (!$isRoot) {
    putenv('PROBE=fault');
    putenv('PROBE_BREAK=true');
    putenv('PROBE_NAME=approved');
    exec(
        'unshare -r ' . escapeshellarg(PHP_BINARY) . ' -r '
        . escapeshellarg(
            'define("FOG_BASE_DIR", ' . var_export($work . '/fog', true) . ');'
            . ' require ' . var_export($repo . '/packages/web/commons/init.php', true) . ';'
            . ' new Initiator(); echo Initiator::approvedPluginFault("approved");'
        ) . ' 2>/dev/null',
        $out
    );
    $t->check(
        'refused: every copy, when / belongs to nobody (' . implode('', $out) . ')',
        1 === preg_match('/does not belong to root|can be written/', implode('', $out))
    );
}
$t->finish();
