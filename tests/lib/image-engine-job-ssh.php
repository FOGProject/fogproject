<?php
/**
 * The SSH session, the port check and the statement hook of
 * tests/lib/image-engine-job-rig.php.
 *
 * Load it after FogTestHarness::boot(): the classes it extends come from the
 * autoloader.
 */

use FOG\Net\FOGSSH;
use FOG\Net\FOGURLRequests;

require_once __DIR__ . '/wim-import-ssh.php';

/** The SSH session to each node, on the local disk. */
class IejSsh extends WidSsh
{
    /** @var string[] the address of each connect */
    public static $hosts = [];
    /** @var string[] each path that a delete was asked for */
    public static $deletes = [];
    /** @var array what fails, by its name: the addresses or the paths */
    public static $fault = [];
    /** @var int the disconnects */
    public static $closes = 0;
    /** @var callable[] runs once at a disconnect, by its number */
    public static $onClose = [];
    /** @var callable|null runs before a delete, and gets its path */
    public static $onDelete;
    /** @var callable|null runs after a delete, and gets its path */
    public static $afterDelete;

    /**
     * No fault, no hook, no call.
     *
     * @return void
     */
    public static function reset(): void
    {
        self::$hosts = self::$deletes = self::$fault = self::$onClose = [];
        self::$closes = 0;
        self::$onDelete = self::$afterDelete = null;
    }
    /**
     * Does this call fail?
     *
     * @param string $what the name of the fault
     * @param string $of   the address or the path
     *
     * @return bool
     */
    private static function fails(string $what, string $of): bool
    {
        return in_array($of, self::$fault[$what] ?? [], true);
    }
    public function connect($host = '', $port = 0, $autologin = true, $connectmethod = 'ssh2_connect')
    {
        $address = (string)$this->data['host'];
        self::$hosts[] = $address;
        return self::fails('login', $address) ? false : parent::connect($host, $port, $autologin, $connectmethod);
    }
    public function sftp()
    {
    }
    public function disconnect()
    {
        self::$closes++;
        $run = self::$onClose[self::$closes] ?? null;
        unset(self::$onClose[self::$closes]);
        if (null !== $run) {
            $run();
        }
        return parent::disconnect();
    }
    public function __call($func, $args)
    {
        if ('sftp_stat' === $func) {
            clearstatcache();
            return @stat($args[0]);
        }
        if ('sftp_realpath' === $func) {
            return realpath($args[0]);
        }
        if ('sftp_lstat' === $func && self::fails('lstat', $args[0])) {
            return false;
        }
        return parent::__call($func, $args);
    }
    public function listDir($path)
    {
        return self::fails('list', $path) || !is_dir($path) ? null : parent::listDir($path);
    }
    /**
     * The real rule, on the lstat and the list of this session. The one of
     * WidSsh calls a failed lstat "gone".
     */
    public function isGone(string $path): bool
    {
        return FOGSSH::isGone($path);
    }
    public function delete($path)
    {
        self::$deletes[] = $path;
        if (null !== self::$onDelete) {
            (self::$onDelete)($path);
        }
        if (self::fails('delete', $path)) {
            return false;
        }
        // The answer is right and the files are not gone.
        $done = self::fails('delete in part', $path) || parent::delete($path);
        if (null !== self::$afterDelete) {
            (self::$afterDelete)($path);
        }
        return $done;
    }
}

/** Says if a port of a node answers. */
class IejProbe extends FOGURLRequests
{
    /** @var string[] the addresses with an SSH port that is silent */
    public static $silent = [];

    public function isAvailable($urls, $timeout = 30, $port = -1)
    {
        return [!in_array($urls, self::$silent, true)];
    }
}

/** A statement that runs a function once, before the query that a test names. */
class IejStatement extends \PDOStatement
{
    /** @var array|null what to wait for: a part of the query, the ones to let pass, the function */
    private static $wait;

    /**
     * Uses this class for every statement of a connection from now on.
     *
     * @param \PDO     $link   the connection of the framework
     * @param string   $query  a part of the query
     * @param int      $skip   the queries to let pass first
     * @param callable $before what to run before the next one
     *
     * @return void
     */
    public static function arm(\PDO $link, string $query, int $skip, callable $before): void
    {
        $link->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [self::class]);
        self::$wait = [$query, $skip, $before];
    }
    /**
     * Takes the function away.
     *
     * @return bool whether it ran
     */
    public static function disarm(): bool
    {
        $ran = null === self::$wait;
        self::$wait = null;
        return $ran;
    }
    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        if (null !== self::$wait && false !== strpos($this->queryString, self::$wait[0]) && self::$wait[1]-- < 1) {
            $run = self::$wait[2];
            self::$wait = null;
            $run();
        }
        return parent::execute($params);
    }
}
