<?php
/**
 * The cache files in FOG_CACHE_DIR are trusted only when they are ours (#2595).
 *
 * FOG_CACHE_DIR is world-writable and sticky, so another local user can plant
 * settings.cache.json or cert-expiry.cache.json, or a symlink with that name.
 * FOGBase::_warmFromFileCache() and CertExpiry::cached() read through
 * OwnedFile::read(), which refuses a symlink and checks the owner on the open
 * handle. A payload dated in the future is refused like a stale one.
 *
 * This runs the REAL FOGBase against a DB stub, and the REAL CertExpiry, in a
 * temporary cache directory. A file of another user needs a chown, so the
 * test runs again inside a user namespace (unshare --map-root-user --map-auto)
 * when one is available. Without one the foreign-owner cases print SKIP.
 *
 * Usage: php tests/settings-cache-owner.test.php [repo-root]
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/foreign-owner.php';
fogForeignOwnerReexec($argv);

$root = $argv[1] ?? dirname(__DIR__);
$src = $root . '/packages/web/src/';
$tmp = tempnam(sys_get_temp_dir(), 'fog-cache-owner-');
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
 * Stands in for PDODB: answers one row.
 */
class OwnerDB
{
    public function query($sql)
    {
        return $this;
    }
    public function fetch($type, $fetchType)
    {
        return $this;
    }
    public function get()
    {
        return [['settingKey' => 'FOG_GH2595', 'settingValue' => 'fromdb']];
    }
}

$base = 'FOG\Base\FOGBase';
$prop = new \ReflectionProperty($base, 'DB');
$prop->setAccessible(true);
$prop->setValue(null, new OwnerDB());
$base::$settingsFileCache = true;

$cacheProp = new \ReflectionProperty($base, '_settingsCache');
$cacheProp->setAccessible(true);
$checkedProp = new \ReflectionProperty($base, '_settingsFileChecked');
$checkedProp->setAccessible(true);
$file = $tmp . '/settings.cache.json';
$certFile = $tmp . '/cert-expiry.cache.json';
$real = $tmp . '/real.json';

/**
 * Remove whatever sits at a path, a symlink included.
 *
 * @param string $path the path
 *
 * @return void
 */
$clear = function ($path) {
    if (is_link($path) || file_exists($path)) {
        unlink($path);
    }
};

/**
 * Put a payload at $file the way a case needs it.
 *
 * @param string $kind owned, foreign or symlink
 * @param array  $data the payload
 * @param string $path where the reader looks
 *
 * @return bool false when the kind cannot be set up here
 */
$plant = function ($kind, $data, $path) use ($clear, $real) {
    $clear($path);
    $clear($real);
    $json = json_encode($data);
    if ('symlink' === $kind) {
        // The target is a valid payload this process owns.
        file_put_contents($real, $json);
        return symlink($real, $path);
    }
    file_put_contents($path, $json);
    return 'foreign' === $kind ? fogChownForeign($path) : true;
};

// A new request: nothing in memory, the file not yet consulted.
$settingAfter = function () use ($cacheProp, $checkedProp, $base) {
    $cacheProp->setValue(null, []);
    $checkedProp->setValue(null, false);
    return $base::getSetting('FOG_GH2595');
};

$fails = [];
$now = time();
$settingsPayload = ['ts' => $now, 'data' => ['FOG_GH2595' => 'fromfile']];
$certPayload = ['ts' => $now, 'validTo' => $now + 99999];

$settingCase = function ($label, $kind, $payload, $want) use (
    &$fails, $plant, $settingAfter, $file
) {
    if (!$plant($kind, $payload, $file)) {
        echo "SKIP: settings cache, $label (cannot set up a $kind file here)\n";
        return;
    }
    $got = $settingAfter();
    if ($want !== $got) {
        $fails[] = "settings cache, $label: got " . var_export($got, true)
            . ', wanted ' . var_export($want, true);
    }
};
$settingCase('owned fresh file is used', 'owned', $settingsPayload, 'fromfile');
$settingCase(
    'future ts is ignored',
    'owned',
    ['ts' => $now + 100000, 'data' => ['FOG_GH2595' => 'fromfile']],
    'fromdb'
);
$settingCase(
    'stale ts is ignored',
    'owned',
    ['ts' => $now - 100000, 'data' => ['FOG_GH2595' => 'fromfile']],
    'fromdb'
);
$settingCase('file of another user is ignored', 'foreign', $settingsPayload, 'fromdb');
$settingCase('symlink to an owned file is ignored', 'symlink', $settingsPayload, 'fromdb');

$certCase = function ($label, $kind, $want) use (
    &$fails, $plant, $certFile, $certPayload, $now
) {
    if (!$plant($kind, $certPayload, $certFile)) {
        echo "SKIP: certificate cache, $label (cannot set up a $kind file here)\n";
        return;
    }
    $fetched = 12345;
    $got = \FOG\Net\CertExpiry::cached(
        function () use ($fetched) {
            return $fetched;
        },
        $certFile,
        $now
    );
    if ($want !== $got) {
        $fails[] = "certificate cache, $label: got " . var_export($got, true)
            . ', wanted ' . var_export($want, true);
    }
};
$certCase('owned fresh file is used', 'owned', $certPayload['validTo']);
$certCase('file of another user is ignored', 'foreign', 12345);
$certCase('symlink to an owned file is ignored', 'symlink', 12345);

foreach (array_merge(glob($tmp . '/*') ?: [], glob($tmp . '/.[!.]*') ?: []) as $f) {
    $clear($f);
}
@rmdir($tmp);

if ($fails) {
    foreach ($fails as $f) {
        fwrite(STDERR, "FAIL: $f\n");
    }
    exit(1);
}
echo "OK: cache files are trusted only when owned, not linked, fresh and not future-dated\n";
exit(0);
