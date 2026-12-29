<?php
/**
 * The schema updater page keeps its progress when the connection drops in a
 * plain statement (#2894).
 *
 * THE RISK. Only PDODB::transaction() replaces a dead connection. When a
 * plain statement meets it, every later query fails too, so the version was
 * not saved and the next run repeated every positional step.
 *
 * WHAT THIS RUNS. The real SchemaUpdaterPage::indexPost(), in a child
 * process, on a scratch database. The child boots a copy of the web tree
 * whose schema.php holds four small steps and one named step. Its PDODB
 * kills its own connection just before one of their statements. This checks,
 * for a drop in a positional step, in a positional step that hides the
 * error, in a named step, and in the repairs after the steps:
 *  - the page answers 500 and reports the lost connection;
 *  - the version and the step hashes of the finished steps are stored, those
 *    of the step that met the drop are not, and nothing runs after it;
 *  - the second run starts after the saved version and finishes the update;
 *  - when another updater moved the version on, it is not moved back.
 *
 * FOG_TEST_SERIAL: the updater holds a server-wide GET_LOCK.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/schema-update-dropped-connection-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP schema update dropped connection: FOG_TEST_DSN not set\n";
    exit(0);
}

$dsn = preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN'));
$user = false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER');
$pass = (string)getenv('FOG_TEST_PASS');
$admin = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);

if ('page' === ($argv[1] ?? '')) {
    list(, , $tree, $db, $dropAt, $ahead) = $argv;
    preg_match('/host=([^;]*)/i', $dsn, $host);
    preg_match('/port=(\d+)/i', $dsn, $port);
    define('DATABASE_TYPE', 'mysql');
    define('DATABASE_HOST', ($host[1] ?? 'localhost') . (isset($port[1]) ? ';port=' . $port[1] : ''));
    define('DATABASE_USERNAME', $user);
    define('DATABASE_PASSWORD', $pass);
    define('DATABASE_NAME', $db);
    define('FOG_SCHEMA', 4);
    define('FOG_SCHEMA_INSTALL_TOKEN', bin2hex(random_bytes(8)));
    $_SERVER['HTTP_X_FOG_INSTALL_TOKEN'] = FOG_SCHEMA_INSTALL_TOKEN;
    require $tree . '/tests/lib/fog-test-harness.php';
    FogTestHarness::boot('schema-update-dropped-connection-page');

    /** Kills its own connection just before the statement that holds $at. */
    class DroppedDb extends \FOG\Db\PDODB
    {
        /** @var string */
        public static $at = '';

        /** @var callable|null */
        public static $kill = null;

        public function query($sql, $data = [], $paramvals = [])
        {
            if ('' !== self::$at && false !== strpos((string)$sql, self::$at)) {
                self::$at = '';
                $id = parent::query('SELECT CONNECTION_ID() AS `id`')->fetch()->get('id');
                (self::$kill)((int)$id);
            }
            // PHP warns about the dead connection.
            return @parent::query($sql, $data, $paramvals);
        }
    }

    /** The page, with its reply caught in place of exit. */
    class DroppedPage extends \FOG\Pages\SchemaUpdaterPage
    {
        public function __construct()
        {
        }

        protected static function jsonSend($code, $body)
        {
            // Not an \Exception: indexPost() catches those.
            throw new \Error(json_encode([$code, json_decode($body, true)]));
        }
    }

    $DB = new DroppedDb();
    FogTestHarness::setStatic('FOGBase', 'DB', $DB);
    FogTestHarness::setStatic('DatabaseManager', 'DB', $DB);
    \FOG\Base\FOGBase::$mySchema = (int)$DB->query('SELECT `vValue` FROM `schemaVersion`')->fetch()->get('vValue');
    DroppedDb::$kill = function ($id) use ($admin, $db, $ahead) {
        $admin->exec('KILL ' . $id);
        if ('ahead' === $ahead) {
            $admin->exec("UPDATE `$db`.`schemaVersion` SET `vValue` = 4");
        }
    };
    DroppedDb::$at = $dropAt;
    try {
        (new DroppedPage())->indexPost();
        $reply = 'no reply';
    } catch (\Error $e) {
        $reply = $e->getMessage();
    }
    echo "\nREPLY " . $reply . "\n";
    FogTestHarness::verdict(0);
}

require __DIR__ . '/lib/fog-test-harness.php';
$t = new FogChecks();

// A web tree with its own steps: commons/ is a copy, the rest is linked.
$repo = dirname(__DIR__);
$tree = (string)tempnam(sys_get_temp_dir(), 'fogtree');
unlink($tree);
mkdir($tree . '/packages/web/commons/schema-named', 0700, true);
mkdir($tree . '/tests/lib', 0700, true);
foreach (['src', 'vendor', 'lib', 'management'] as $dir) {
    symlink("$repo/packages/web/$dir", "$tree/packages/web/$dir");
}
foreach (glob("$repo/packages/web/commons/*.php") as $file) {
    // Never the generated files of an install.
    if (!in_array(basename($file), ['config.class.php', 'fogpaths.php'], true)) {
        copy($file, "$tree/packages/web/commons/" . basename($file));
    }
}
foreach (glob("$repo/tests/lib/*.php") as $file) {
    copy($file, "$tree/tests/lib/" . basename($file));
}
// The page builds what is missing after the steps. Give it only the tables its
// row seed and node views read, so that it takes seconds.
file_put_contents("$tree/packages/web/commons/schema-constraints.php", "<?php\nreturn [];\n");
rename("$tree/packages/web/commons/schema-expected.php", "$tree/packages/web/commons/schema-all.php");
file_put_contents("$tree/packages/web/commons/schema-expected.php", <<<'PHP'
<?php
$manifest = include __DIR__ . '/schema-all.php';
$manifest['tables'] = array_intersect_key(
    $manifest['tables'],
    \FOG\Db\NodeReadSchema::TABLES + ['pxeMenu' => '']
);
return $manifest;
PHP);
file_put_contents("$tree/packages/web/commons/schema.php", <<<'PHP'
<?php
// 1
$this->schema[] = ["INSERT INTO `ran` VALUES ('one')"];
// 2
$this->schema[] = ["INSERT INTO `ran` VALUES ('two')"];
// 3
$this->schema[] = [
    function () {
        // It hides its error, as a guard that reads no rows does.
        self::$DB->query("INSERT INTO `ran` VALUES ('three')");
        return true;
    },
];
// 4
$this->schema[] = ["INSERT INTO `ran` VALUES ('four')"];
PHP);
file_put_contents("$tree/packages/web/commons/schema-named.php", "<?php\nreturn ['steps' => []];\n");
file_put_contents("$tree/packages/web/commons/schema-named/gh1-named.php", <<<'PHP'
<?php
return [
    'id' => 'gh1-named',
    'run' => function (): array {
        return ["INSERT INTO `ran` VALUES ('named')"];
    },
];
PHP);
register_shutdown_function(function () use ($tree) {
    foreach (['src', 'vendor', 'lib', 'management'] as $dir) {
        unlink("$tree/packages/web/$dir");
    }
    $all = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($tree, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($all as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($tree);
});

$db = 'fog_schema_dropped_' . getmypid();
register_shutdown_function(function () use ($admin, $db) {
    $admin->exec("DROP DATABASE IF EXISTS `$db`");
    $admin->exec("DROP DATABASE IF EXISTS `{$db}_node`");
});
$read = function ($sql) use ($admin) {
    return implode(',', $admin->query($sql)->fetchAll(\PDO::FETCH_COLUMN));
};
$page = function ($dropAt, $ahead = '') use ($tree, $db) {
    $process = proc_open(
        [
            PHP_BINARY,
            '-d', 'error_reporting=E_ALL & ~E_DEPRECATED',
            // The page logs each repair it makes.
            '-d', 'error_log=/dev/null',
            __FILE__, 'page', $tree, $db, $dropAt, $ahead
        ],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
        $pipes
    );
    if (!is_resource($process)) {
        throw new \RuntimeException('cannot start the page');
    }
    $out = (string)stream_get_contents($pipes[1]);
    proc_close($process);
    preg_match('/^REPLY (.*)$/m', $out, $m);
    $reply = json_decode($m[1] ?? '', true);
    return is_array($reply) ? $reply : [0, ['error' => $out]];
};
$admin->exec("DROP DATABASE IF EXISTS `$db`");
$admin->exec("CREATE DATABASE `$db`");
$admin->exec("USE `$db`");
// The tables the first full run built stay, except the one that shows whether
// a later reconcile ran.
$reset = function () use ($admin) {
    $admin->exec('DROP TABLE IF EXISTS `schemaVersion`, `schemaSteps`, `schemaNamedSteps`, `ran`, `pxeMenu`');
    $admin->exec(
        'CREATE TABLE `schemaVersion` (`vID` int NOT NULL AUTO_INCREMENT PRIMARY KEY, `vValue` int NOT NULL) ENGINE=InnoDB'
    );
    $admin->exec('INSERT INTO `schemaVersion` VALUES (1, 1)');
    $admin->exec(
        'CREATE TABLE `schemaSteps` (`ssStep` int NOT NULL PRIMARY KEY, `ssHash` char(64) NOT NULL,'
        . ' `ssAppliedAt` timestamp NOT NULL DEFAULT current_timestamp()) ENGINE=InnoDB'
    );
    $admin->exec("INSERT INTO `schemaSteps` (`ssStep`,`ssHash`) VALUES (1, REPEAT('a', 64))");
    $admin->exec('CREATE TABLE `ran` (`what` varchar(20)) ENGINE=InnoDB');
};
// The version, the steps with a stored hash, and what ran.
$state = function () use ($read) {
    return [
        $read('SELECT vValue FROM schemaVersion'),
        $read('SELECT ssStep FROM schemaSteps ORDER BY ssStep'),
        $read('SELECT what FROM ran'),
    ];
};
$changed = "SELECT ssHash = REPEAT('a', 64) FROM schemaSteps WHERE ssStep = 1";
$cases = [
    'a positional step' => ["VALUES ('four')", ['3', '1,2,3', 'two,three']],
    'a positional step that hides it' => ["VALUES ('three')", ['2', '1,2', 'two']],
    'a named step' => ["VALUES ('named')", ['4', '1,2,3,4', 'two,three,four']],
];
foreach ($cases as $where => list($dropAt, $kept)) {
    $reset();
    list($code, $body) = $page($dropAt);
    $t->check(
        "$where: the page answers 500 and reports the lost connection",
        500 === $code && 0 === strpos((string)($body['error'] ?? ''), 'The database connection was lost')
    );
    $t->check("$where: only the finished steps are kept", $kept === $state());
    $t->check("$where: a hash this run did not apply stays", '1' === $read($changed));
    $t->check("$where: no reconcile ran", '0' === $read(
        "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$db' AND TABLE_NAME = 'pxeMenu'"
    ));
    list($code, $body) = $page('');
    $t->check("$where: the second run answers 200", 200 === $code);
    $t->check(
        "$where: and runs only what was left",
        ['4', '1,2,3,4', 'two,three,four,named'] === $state()
        && 'gh1-named' === $read('SELECT snsID FROM schemaNamedSteps')
    );
}

// Every step is finished here, so the next run must repeat none of them.
$cases = [
    'the information_schema read of the reconcile' => 'FROM `information_schema`.`COLUMNS`',
    'a repair of the reconcile' => 'CREATE TABLE IF NOT EXISTS `pxeMenu`',
    'the hash storage' => 'INSERT INTO `schemaSteps`',
];
$finished = ['4', '1,2,3,4', 'two,three,four,named'];
foreach ($cases as $where => $dropAt) {
    $reset();
    list($code, $body) = $page($dropAt);
    $t->check(
        "$where: the page answers 500 and reports the lost connection",
        500 === $code && 0 === strpos((string)($body['error'] ?? ''), 'The database connection was lost')
    );
    $t->check("$where: every step is kept", $finished === $state());
    list($code) = $page('');
    $t->check("$where: the second run answers 200 and repeats nothing", 200 === $code && $finished === $state());
}

$reset();
list($code) = $page("VALUES ('four')", 'ahead');
$t->check('another updater moved the version on: it stays', 500 === $code && ['4', '1', 'two,three'] === $state());

$t->finish();
