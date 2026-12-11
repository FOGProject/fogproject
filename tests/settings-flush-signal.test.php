<?php
/**
 * The settings flush signal and refreshSettingsCache() (#2688).
 *
 * 1. FOG_CACHE_DIR is world-writable, so another local user can plant
 *    .settings_cache_flush with a future mtime. FOG only raises the signal
 *    with touch() (the current time), so _cacheFlushMtime() ignores a future
 *    mtime instead of making every process re-read until that time.
 * 2. refreshSettingsCache() marks the cache warm only in the web tier. A
 *    marked cache skips the TTL and flush checks, and a daemon never re-warms,
 *    so a daemon that called it used to keep those values until it restarted.
 *
 * This runs the REAL FOGBase against a DB stub that counts its queries, in a
 * temporary cache directory.
 *
 * Usage: php tests/settings-flush-signal.test.php [repo-root]
 * Exit status 0 = pass, 1 = fail.
 */

$root = $argv[1] ?? dirname(__DIR__);
$src = $root . '/packages/web/src/';
$tmp = tempnam(sys_get_temp_dir(), 'fog-flush-signal-');
unlink($tmp);
mkdir($tmp, 0700, true);

define('DS', DIRECTORY_SEPARATOR);
define('BASEPATH', $root . '/packages/web/');
define('FOG_CACHE_DIR', $tmp);

spl_autoload_register(function ($class) use ($src) {
    if (0 !== strpos($class, 'FOG\\')) {
        return;
    }
    $file = $src . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

/**
 * Stands in for PDODB: answers one setting row and counts the reads.
 */
class FlushDB
{
    public $reads = 0;
    public $value = 'first';
    public function query($sql)
    {
        $this->reads++;
        return $this;
    }
    public function fetch($type, $fetchType)
    {
        return $this;
    }
    public function get()
    {
        return [['settingKey' => 'FOG_GH2688', 'settingValue' => $this->value]];
    }
}

$base = 'FOG\Base\FOGBase';
$db = new FlushDB();
$prop = new \ReflectionProperty($base, 'DB');
$prop->setAccessible(true);
$prop->setValue(null, $db);

$cacheProp = new \ReflectionProperty($base, '_settingsCache');
$cacheProp->setAccessible(true);
$checkedProp = new \ReflectionProperty($base, '_settingsFileChecked');
$checkedProp->setAccessible(true);
$flushMtime = new \ReflectionMethod($base, '_cacheFlushMtime');
$flushMtime->setAccessible(true);
$flushFile = $tmp . '/.settings_cache_flush';

$fails = [];
$check = function ($label, $ok) use (&$fails) {
    if (!$ok) {
        $fails[] = $label;
    }
};

// 1. The flush signal's mtime.
$check('no flush file reads as 0', 0 === $flushMtime->invoke(null));
// One clock read: two would straddle a second boundary under load.
$past = time() - 5;
touch($flushFile, $past);
$check(
    'a flush file stamped in the past is honored',
    $past === $flushMtime->invoke(null)
);
touch($flushFile, time() + 86400);
$check(
    'a flush file stamped in the future is ignored',
    0 === $flushMtime->invoke(null)
);
unlink($flushFile);

// 2. refreshSettingsCache() in a daemon (no file cache).
$base::$settingsFileCache = false;
$checkedProp->setValue(null, false);
$cacheProp->setValue(null, []);
$base::refreshSettingsCache();
$check(
    'a daemon refresh does not mark the cache warm',
    false === $checkedProp->getValue(null)
);
// Another process changes the setting and raises the signal after this
// daemon's entry was cached.
$cache = $cacheProp->getValue(null);
$cache['FOG_GH2688']['ts'] = time() - 10;
$cacheProp->setValue(null, $cache);
$db->value = 'second';
touch($flushFile, time() - 1);
$readsBefore = $db->reads;
$got = $base::getSetting('FOG_GH2688');
$check(
    'the daemon re-reads after a newer flush signal',
    'second' === $got && $db->reads > $readsBefore
);
unlink($flushFile);

// The web tier still marks the cache warm after a refresh.
$base::$settingsFileCache = true;
$checkedProp->setValue(null, false);
$base::refreshSettingsCache();
$check(
    'a web refresh marks the cache warm',
    true === $checkedProp->getValue(null)
);

foreach (array_merge(glob($tmp . '/*') ?: [], glob($tmp . '/.[!.]*') ?: []) as $f) {
    @unlink($f);
}
@rmdir($tmp);

if ($fails) {
    foreach ($fails as $f) {
        fwrite(STDERR, "FAIL: $f\n");
    }
    exit(1);
}
echo "OK: the flush signal ignores a future mtime; a daemon refresh stays checked\n";
exit(0);
