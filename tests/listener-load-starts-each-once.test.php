<?php
/**
 * A hook or an event that says it is active starts, one time (#4614).
 *
 * THE RISK. EventManager::load() loads a core class to read its $active. The
 * loader then skipped each class that was loaded already, so it skipped exactly
 * the core listeners that are active, and wrote no log line. A plugin listener
 * that other code had loaded first did not start either.
 *
 * The files are fixtures. The real load() of both managers finds them through
 * the lists that Initiator keeps, and starts them.
 *
 * No database.
 *
 * Usage: php tests/listener-load-starts-each-once.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 */

require __DIR__ . '/lib/fog-test-harness.php';

use FOG\Base\EventManager;
use FOG\Base\FOGBase;
use FOG\Base\HookManager;

FogTestHarness::boot('listener-load-starts-each-once');
FogTestHarness::fakeDb();

$t = new FogChecks();

/** Counts the constructors that ran, by class. */
class Started
{
    /** @var array<string, int> */
    public static $runs = [];
}

/** @var array<string, string> $fileOf the file of each fixture class */
$fileOf = [];
spl_autoload_register(static function ($class) use (&$fileOf) {
    if (isset($fileOf[$class])) {
        require_once $fileOf[$class];
    }
});

/**
 * Writes one listener file, and returns its path.
 *
 * @param string $root  the folder that holds the bucket
 * @param string $ns    the namespace of the bucket
 * @param string $class the class name
 * @param string $kind  what stands before the class name
 * @param string $body  the body of the class
 */
$write = static function ($root, $ns, $class, $kind, $body) use (&$fileOf) {
    $bucket = substr($ns, strrpos($ns, '\\') + 1);
    $path = "$root/$bucket/$class.php";
    @mkdir(dirname($path), 0700, true);
    $parent = 0 === strpos($kind, 'interface') || 0 === strpos($kind, 'trait')
        ? '' : ' extends \FOG\Base\\' . substr($bucket, 0, -1);
    file_put_contents($path, "<?php\nnamespace $ns;\n$kind $class$parent\n{\n$body\n}\n");
    $fileOf["$ns\\$class"] = $path;
    return $path;
};
$counts = 'public function __construct() { parent::__construct();'
    . ' \Started::$runs[static::class] = (\Started::$runs[static::class] ?? 0) + 1; }';
$throws = 'public function __construct() { throw new \RuntimeException("broken constructor"); }';

$tmp = dirname(FOG_PLUGIN_DIR) . '/core';
$plug = FOG_PLUGIN_DIR . '/demo/src';
$core = 'FOG\Hooks';
$demo = 'FOG\Plugins\Demo\Hooks';

/** Loads with these files as the only core and plugin files. */
$load = static function (array $coreFiles, array $pluginFiles, $manager) {
    FogTestHarness::setStatic('Initiator', 'srcMap', $coreFiles);
    FogTestHarness::setStatic('Initiator', 'pluginFileList', $pluginFiles);
    return FogTestHarness::errorLogOf(static function () use ($manager) {
        $manager->load();
    });
};
$runs = static function ($class) {
    return Started::$runs[$class] ?? 0;
};

// --- The shipped hooks and events stay off -----------------------------------
$shipped = array_merge(FOGBase::coreitems('Hooks'), FOGBase::coreitems('Events'));
$t->check('the shipped hooks and events are found', count($shipped) > 9);
foreach ($shipped as $file) {
    $class = FOGBase::classFromDiscoveredFile($file);
    $t->check("$class ships off", false === (new \ReflectionClass($class))->getDefaultProperties()['active']);
}
FogTestHarness::setStatic('Initiator', 'pluginFileList', []);
foreach ([HookManager::class => 'HookManager', EventManager::class => 'EventManager'] as $class => $name) {
    $manager = new $class();
    FogTestHarness::setStatic('FOGBase', $name, $manager);
    $manager->load();
    $t->check("$name: no shipped listener registers", [] === $manager->data);
}

FOGBase::$pluginsinstalled = ['demo'];
$hooks = new HookManager();
$events = new EventManager();

// --- Core opts in with $active -----------------------------------------------
$files = [
    'corehookon' => $write($tmp, $core, 'CoreHookOn', 'class', "public \$active = true;\n$counts"),
    'corehookoff' => $write($tmp, $core, 'CoreHookOff', 'class', "public \$active = false;\n$counts"),
    'coreeventon' => $write($tmp, 'FOG\Events', 'CoreEventOn', 'class', "public \$active = true;\n$counts"),
    'coreeventoff' => $write($tmp, 'FOG\Events', 'CoreEventOff', 'class', "public \$active = false;\n$counts"),
];
$load($files, [], $hooks);
$load($files, [], $events);
$t->check('a core hook that is active starts one time', 1 === $runs("$core\\CoreHookOn"));
$t->check('a core hook that is not active does not start', 0 === $runs("$core\\CoreHookOff"));
$t->check('a core event that is active starts one time', 1 === $runs('FOG\Events\CoreEventOn'));
$t->check('a core event that is not active does not start', 0 === $runs('FOG\Events\CoreEventOff'));
$load($files, [], $hooks);
$t->check('a second load starts no hook again', 1 === $runs("$core\\CoreHookOn"));

// --- A plugin, with a class that other code loaded first ---------------------
$early = $write($plug, $demo, 'EarlyHook', 'class', $counts);
$late = $write($plug, $demo, 'LateHook', 'class', $counts);
class_exists("$demo\\EarlyHook");
$load([], [$early, $late], $hooks);
$t->check('a plugin hook that was loaded before starts one time', 1 === $runs("$demo\\EarlyHook"));
$t->check('a plugin hook that was not loaded before starts one time', 1 === $runs("$demo\\LateHook"));
$load([], [$early, $late], $hooks);
$t->check('a second load starts no plugin hook again', 1 === $runs("$demo\\EarlyHook") && 1 === $runs("$demo\\LateHook"));

// --- What cannot start is skipped, loaded before or not ----------------------
$shared = [];
foreach (['Loaded', 'Fresh'] as $when) {
    foreach (['abstract class' => 'Base', 'interface' => 'Contract', 'trait' => 'Part'] as $kind => $name) {
        $shared[] = $write($plug, $demo, "$when$name", $kind, '');
    }
}
class_exists("$demo\\LoadedBase");
interface_exists("$demo\\LoadedContract");
trait_exists("$demo\\LoadedPart");
$abstract = $write($tmp, $core, 'CoreBase', 'abstract class', 'public $active = true;');
$child = $write($plug, $demo, 'ZChild', 'class', $counts);
$log = null;
$fault = '';
try {
    $log = $load(['corebase' => $abstract], array_merge($shared, [$child]), $hooks);
} catch (\Throwable $e) {
    $fault = get_class($e) . ': ' . $e->getMessage();
}
$t->check("an abstract class, an interface and a trait end no page $fault", '' === $fault);
$t->check('they are no fault, so nothing is logged ' . json_encode($log), [] === $log);
$t->check('the hook after them starts', 1 === $runs("$demo\\ZChild"));

// --- A constructor that throws -----------------------------------------------
$broken = $write($tmp, $core, 'CoreBroken', 'class', "public \$active = true;\n$throws");
$after = $write($tmp, $core, 'CoreHookZ', 'class', "public \$active = true;\n$counts");
$fault = '';
$log = [];
try {
    $log = $load(['corebroken' => $broken, 'corehookz' => $after], [], $hooks);
} catch (\Throwable $e) {
    $fault = get_class($e) . ': ' . $e->getMessage();
}
$t->check("a core hook whose constructor throws ends no page $fault", '' === $fault);
$t->check('the log names it and the reason',
    1 === count($log) && false !== strpos($log[0], 'CoreBroken') && false !== strpos($log[0], 'broken constructor'));
$t->check('the core hook after it starts', 1 === $runs("$core\\CoreHookZ"));

// A plugin hook can hold back what a user may see. FOG must not go on without it.
$guard = $write($plug, $demo, 'GuardHook', 'class', $throws);
$fault = '';
try {
    $load([], [$guard], $hooks);
} catch (\Throwable $e) {
    $fault = $e->getMessage();
}
$t->check('a plugin hook whose constructor throws still stops the request', 'broken constructor' === $fault);

// --- The two guards of the file list -----------------------------------------
$gone = $plug . '/Hooks/GoneHook.php';
$other = $write($plug, $demo, 'OtherName', 'class', $counts);
file_put_contents($other, "<?php\nnamespace $demo;\nclass NotThatName {}\n");
$log = $load([], [$gone, $other], $hooks);
$t->check('a file that is gone, and a file without its class, are logged ' . json_encode($log),
    2 === count($log) && false !== strpos($log[0], 'no longer exists') && false !== strpos($log[1], 'does not declare'));

$t->finish();
