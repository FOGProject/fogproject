<?php
/**
 * A scratch database and a real PDODB for the named schema step tests (#2894).
 *
 * The tests need the application's own PDODB, because Schema::namedApplied()
 * and the updater run their queries through FOGBase::$DB. This builds one
 * scratch database for the run, binds a PDODB to it, and writes fixture files
 * for Schema::$namedFile.
 *
 * Environment: FOG_TEST_DSN (mysql:host=...;port=...), FOG_TEST_USER (default
 * root) and FOG_TEST_PASS (default empty). The database is
 * fog_named_<pid>. Two runs at once on one MySQL server would drop each
 * other's fixed-name database (#2532).
 *
 * Included, never run: run-all.sh globs tests/*.test.php at the top level
 * only, so a helper in tests/lib/ is invisible to it.
 */

require_once __DIR__ . '/fog-test-harness.php';

/**
 * Open the scratch database and bind PDODB to it.
 *
 * Call it after FogTestHarness::boot().
 *
 * @return \PDO The connection the PDODB uses. The database is empty.
 */
function namedDbOpen(): \PDO
{
    $db = 'fog_named_' . getmypid();
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    $server = new \PDO(
        preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')),
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
    );
    $server->exec("DROP DATABASE IF EXISTS `$db`");
    $server->exec("CREATE DATABASE `$db`");
    $server->exec("USE `$db`");
    register_shutdown_function(static function () use ($server, $db) {
        $server->exec("DROP DATABASE IF EXISTS `$db`");
    });
    if (!defined('DATABASE_NAME')) {
        define('DATABASE_NAME', $db);
    }
    $link = new \ReflectionProperty(FOG\Db\PDODB::class, '_link');
    $name = new \ReflectionProperty(FOG\Db\PDODB::class, '_dbName');
    if (PHP_VERSION_ID < 80100) {
        $link->setAccessible(true);
        $name->setAccessible(true);
    }
    $link->setValue(null, $server);
    // PDODB::query() refuses to run until it knows its database name.
    $name->setValue(null, $db);
    $pdodb = new FOG\Db\PDODB();
    FogTestHarness::setStatic('FOGBase', 'DB', $pdodb);
    FogTestHarness::setStatic('DatabaseManager', 'DB', $pdodb);
    return $server;
}

/**
 * Holds the error text SchemaUpdaterPage::_runStatement() writes.
 */
class NamedErrorSink
{
    /** @var array */
    public $errors = [];

    public function reset(): void
    {
        $this->errors = [];
    }

    public function count(): int
    {
        return count($this->errors);
    }

    public function first(): string
    {
        return (string)($this->errors[0] ?? '');
    }
}

/**
 * The statement runner the updater page hands to Schema::runNamedSteps():
 * the real _runStatement(), with its errors collected in $sink.
 *
 * @param NamedErrorSink $sink Where the error text goes.
 *
 * @return Closure fn($statement, $id, $statements): bool
 */
function namedExecutor(NamedErrorSink $sink): Closure
{
    $method = new \ReflectionMethod('FOG\\Pages\\SchemaUpdaterPage', '_runStatement');
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    return static function ($statement, $id, $statements) use ($method, $sink) {
        $args = [$statement, $id, $statements, '', &$sink->errors];
        return $method->invokeArgs(null, $args);
    };
}

/**
 * Point Schema::$namedFile at a fixture that returns the given steps.
 *
 * @param string $steps A PHP expression for the steps list.
 *
 * @return string The fixture path. The caller unlinks it.
 */
function namedFixture(string $steps): string
{
    $file = tempnam(sys_get_temp_dir(), 'named');
    file_put_contents($file, "<?php\nreturn ['steps' => $steps];\n");
    FOG\Items\Schema::$namedFile = $file;
    return $file;
}
