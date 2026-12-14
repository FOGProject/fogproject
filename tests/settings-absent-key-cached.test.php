<?php
/**
 * A setting with no row is read from the database once, not on every call.
 *
 * getSetting() cached the rows a read returned and nothing else, so a key
 * with no row went back to the database on every read. info() reads
 * FOG_LOG_INFO on each log line: on a database without that row (the API
 * contract walk's fixture) one API request ran about 200 identical settings
 * queries (found while timing the walk, #2782).
 *
 * This runs the REAL FOGBase against a DB stub that counts its queries, as a
 * daemon and as a web request, and checks: an absent key costs one query,
 * then none, until its TTL or a cache clear; a row added later is then seen;
 * and a FAILED read (false, or an empty set with ->error) is not cached as
 * absent, so it is retried. No database.
 *
 * Usage: php tests/settings-absent-key-cached.test.php [repo-root]
 * Exit status 0 = pass, 1 = fail.
 */

$root = $argv[1] ?? dirname(__DIR__);
$src = $root . '/packages/web/src/';
$tmp = tempnam(sys_get_temp_dir(), 'fog-absent-setting-');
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
 * Stands in for PDODB: answers the rows whose key the SQL names, counts reads.
 */
class CountingDB
{
    public $fail = false;
    public $failEmpty = false;
    public $error = false;
    public $rows = [];
    public $queries = 0;
    private $_sql = '';
    public function query($sql)
    {
        $this->queries++;
        $this->_sql = $sql;
        // As PDODB::query(): ->error is false after a read that worked.
        $this->error = $this->failEmpty ? 'execute failed' : false;
        return $this;
    }
    /**
     * The reads since the last call, and resets the count.
     *
     * @return int
     */
    public function taken()
    {
        $n = $this->queries;
        $this->queries = 0;
        return $n;
    }
    public function fetch($type, $fetchType)
    {
        return $this;
    }
    public function get()
    {
        if ($this->fail) {
            return false;
        }
        if ($this->failEmpty) {
            // A failed execute() whose statement still fetches an empty set.
            return [];
        }
        $out = [];
        foreach ($this->rows as $key => $value) {
            if (false !== strpos($this->_sql, "'" . $key . "'")) {
                $out[] = ['settingKey' => $key, 'settingValue' => $value];
            }
        }
        return $out;
    }
}

$db = new CountingDB();
$db->rows = ['FOG_2782_PRESENT' => 'yes'];
$prop = new \ReflectionProperty('FOG\Base\FOGBase', 'DB');
$prop->setAccessible(true);
$prop->setValue(null, $db);

$fails = [];
$base = 'FOG\Base\FOGBase';
$check = static function ($cond, $msg) use (&$fails) {
    if (!$cond) {
        $fails[] = $msg;
    }
};

// 1. An absent key: one query, then served from the cache.
for ($i = 0; $i < 5; $i++) {
    $check(null === $base::getSetting('FOG_2782_ABSENT'), 'an absent key did not answer null');
}
$n = $db->taken();
$check(1 === $n, "five reads of an absent key ran $n queries, not 1");

// 2. The array form shares the cache: no new query, null in the absent slot.
$db->taken();
$vals = $base::getSetting(['FOG_2782_ABSENT', 'FOG_2782_PRESENT']);
$check([null, 'yes'] === $vals, 'the array form answered ' . var_export($vals, true));
$n = $db->taken();
$check(1 === $n, "the array form ran $n queries for one uncached key, not 1");

// 3. A cleared key is read again, and a row added since is seen.
$db->taken();
$db->rows['FOG_2782_ABSENT'] = 'now';
$base::clearSettingsCache('FOG_2782_ABSENT');
$check('now' === $base::getSetting('FOG_2782_ABSENT'), 'a cleared absent key did not see its new row');
$n = $db->taken();
$check(1 === $n, "a cleared key ran $n queries, not 1");

// 4. The absent entry obeys the TTL like a value does. The clears above
// raised the flush signal this second, which alone makes an entry stale, so
// it is back-dated first: then only the TTL can expire the entry.
unset($db->rows['FOG_2782_ABSENT']);
touch($tmp . '/.settings_cache_flush', time() - 100);
$base::getSetting('FOG_2782_TTL');
$base::getSetting('FOG_2782_TTL');
$n = $db->taken();
$check(1 === $n, "an absent key under a back-dated flush ran $n queries, not 1");
$base::$settingsCacheTTL = 0;
$base::getSetting('FOG_2782_TTL');
$n = $db->taken();
$check(1 === $n, "an expired absent entry ran $n queries, not 1");
$base::$settingsCacheTTL = 300;

// 5. A failed read is not an absent key: it is retried on the next call.
$db->fail = true;
$db->taken();
$base::getSetting('FOG_2782_FAILED');
$base::getSetting('FOG_2782_FAILED');
$n = $db->taken();
$check(2 === $n, "a failed read was cached: two reads ran $n queries, not 2");
$db->fail = false;
$db->rows['FOG_2782_FAILED'] = 'back';
$check('back' === $base::getSetting('FOG_2782_FAILED'), 'a key whose read failed did not see its row once the database answered');

// 6. A failed execute() that still fetches an empty set is not absence
// either: PDODB records the failure in ->error.
$db->failEmpty = true;
$db->taken();
$base::getSetting('FOG_2782_FAILED_EMPTY');
$base::getSetting('FOG_2782_FAILED_EMPTY');
$n = $db->taken();
$check(2 === $n, "a failed read with an empty set was cached: two reads ran $n queries, not 2");
$db->failEmpty = false;

// 7. The web tier (file cache warmed): an absent key costs one query in the
// request, then none.
$base::$settingsFileCache = true;
$checked = new \ReflectionProperty($base, '_settingsFileChecked');
$checked->setAccessible(true);
$checked->setValue(null, false);
$base::getSetting('FOG_2782_PRESENT');
$db->taken();
$base::getSetting('FOG_2782_WEB_ABSENT');
$base::getSetting('FOG_2782_WEB_ABSENT');
$n = $db->taken();
$check(1 === $n, "on the web tier two reads of an absent key ran $n queries, not 1");
$base::$settingsFileCache = null;

array_map('unlink', glob($tmp . '/*') ?: []);
@unlink($tmp . '/.settings_cache_flush');
@rmdir($tmp);

if ($fails) {
    foreach ($fails as $f) {
        fwrite(STDERR, "FAIL: $f\n");
    }
    exit(1);
}
echo "OK: an absent setting costs one query until its TTL or a clear; a failed read is retried\n";
exit(0);
