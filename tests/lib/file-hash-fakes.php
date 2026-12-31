<?php
/**
 * An in-memory FOG\Managers\FileHashManager, for tests of FileHashCache (#2429).
 *
 * The real manager writes with INSERT ... ON DUPLICATE KEY UPDATE, which no
 * fake database runs, so a test declares this class first and the real
 * FileHashCache runs on top of it. The real SQL is run against a server by
 * tests/image-integrity-db.test.php.
 *
 * The class is declared with eval so that this file adds no second class
 * declaration of that name for the static analysis of tests/.
 *
 * Usage: require_once __DIR__ . '/lib/file-hash-fakes.php';
 *        FileHashFakes::install();
 *        FileHashFakes::$rows[$nodeID . '|' . $path] = [...];
 */

/**
 * Declares the fake manager and holds its rows.
 */
final class FileHashFakes
{
    /** @var array "nodeID|sha256(path)" => [size, mtime, ctime, sha256] */
    public static $rows = [];
    /** @var string The storage-zone datetime store() writes and returns. */
    public static $now = '2026-01-01 00:00:00';
    /** @var int How many times store() ran. */
    public static $stores = 0;
    /** @var \PDOException|null What the next store() throws, once. */
    public static $fault = null;
    /** @var int How many times forget() ran. */
    public static $forgets = 0;
    /** @var string[] The item each forget() named, as "kind|id". */
    public static $forgot = [];

    /**
     * Zeroes the two counters.
     *
     * @return void
     */
    public static function resetCounters()
    {
        self::$stores = 0;
        self::$forgets = 0;
        self::$forgot = [];
    }

    /**
     * Declares FOG\Managers\FileHashManager, once.
     *
     * @return void
     */
    public static function install()
    {
        if (class_exists('FOG\\Managers\\FileHashManager', false)) {
            return;
        }
        eval(
            'namespace FOG\\Managers;'
            . 'class FileHashManager {'
            // The end of a push cycle; this fake holds no row back.
            . '  public function flushStores() { return true; }'
            . '  public static function storablePath($path): bool {'
            . '    return 1 === preg_match("//u", (string)$path);'
            . '  }'
            . '  public function forPath($nodeID, $pathHash) {'
            . '    $k = (int)$nodeID . "|" . $pathHash;'
            . '    return \\FileHashFakes::$rows[$k] ?? null;'
            . '  }'
            . '  public function forget($nodeID, $pathHash, $kind = \'\', $itemID = 0) {'
            . '    \\FileHashFakes::$forgot[] = $kind . \'|\' . $itemID;'
            . '    \\FileHashFakes::$forgets++;'
            . '    unset(\\FileHashFakes::$rows[(int)$nodeID . "|" . $pathHash]);'
            . '  }'
            . '  public function store($nodeID, $path, $pathHash, $size, $mtime, $ctime, $sha256, $now = null) {'
            . '    if ($fault = \\FileHashFakes::$fault) {'
            . '      \\FileHashFakes::$fault = null;'
            . '      throw $fault;'
            . '    }'
            . '    \\FileHashFakes::$stores++;'
            . '    \\FileHashFakes::$rows[(int)$nodeID . "|" . $pathHash] = ['
            . '      "size" => (int)$size, "mtime" => (int)$mtime, "ctime" => (int)$ctime,'
            . '      "sha256" => (string)$sha256,'
            . '      "hashedAt" => \\FileHashFakes::$now'
            . '    ];'
            . '    return \\FileHashFakes::$now;'
            . '  }'
            . '}'
        );
    }

    /**
     * The key of a row, as the fake manager builds it.
     *
     * @param int    $nodeID The node.
     * @param string $path   The absolute path.
     *
     * @return string
     */
    public static function key($nodeID, $path)
    {
        return (int)$nodeID . '|'
            . hash('sha256', \FOG\Service\FileHashCache::normalizePath($path));
    }
}
