<?php
/**
 * A bootable FOG with no database behind it.
 *
 * The suite's rule is standalone scripts with no framework and no database
 * (docs/adr/0008-secure-boot-enrolment-task-type.md:103,144), and until now
 * that has meant route tests read the SOURCE. Reading the source pins the
 * shape of the code, not what it does -- which is how eight separate
 * single-line deletions, each removing one access-control mechanism from the
 * API read path, all left the suite at "72 passed, 0 failed".
 * (docs/route-listem-access-control-map.md §6.)
 *
 * This is what lets a test drive the real functions instead. It is not a
 * mock framework and should not become one: it is the minimum surface of
 * PDODB that Route and its collaborators actually touch, plus the bootstrap
 * LoadGlobals normally performs against a live server.
 *
 * WHY IT REACHES AS FAR AS IT DOES. Route::listem() does not run its queries
 * through FOGBase::$DB. FOGManagerController::complex() asks
 * DatabaseManager::getLink() for the raw PDO handle and prepares statements on
 * that. But getLink() is `self::$DB->link()` -- so a fake installed on the
 * static $DB reaches the row query, the filter count and the total count as
 * well as everything going through the ordinary query() path. That is the one
 * fact that makes an end-to-end listem() assertion possible at all, and it is
 * worth knowing before anyone "tidies" getLink() into a private connection.
 *
 * NOT usable for: anything asserting real SQL semantics. The fake answers
 * statements structurally -- it reads the column list out of a SELECT and
 * synthesizes rows for it. It will happily "execute" SQL a real server would
 * reject. Tests here assert what the PHP layer does with rows, never that a
 * query is valid.
 *
 * Included, never run: run-all.sh globs tests/*.test.php and tests/*.test.sh
 * at the top level only, so a helper in tests/lib/ is invisible to it.
 */

use FOG\Base\EventManager;
use FOG\Base\FOGCore;
use FOG\Base\HookManager;
use FOG\Items\User;

// portableCreate(): every DB fixture that executes a manifest CREATE needs it,
// and every one of them already includes this file.
require_once __DIR__ . '/portable-create.php';

/**
 * One prepared statement's worth of canned rows.
 */
class FogFakeStatement
{
    private $_rows;

    /** @var array|null shared bind log, or null when nobody reads it */
    private $_bindLog;

    /** @var string the statement text, recorded beside each bound value */
    private $_sql;

    public function __construct(array $rows, ?array &$bindLog = null, $sql = '')
    {
        $this->_rows = $rows;
        $this->_bindLog = &$bindLog;
        $this->_sql = $sql;
    }

    public function bindValue($key, $val, $type = null)
    {
        if (null !== $this->_bindLog) {
            $this->_bindLog[] = ['sql' => $this->_sql, 'key' => $key, 'val' => $val];
        }
        return true;
    }

    public function execute()
    {
        return true;
    }

    public function fetchAll($mode = null)
    {
        return $this->_rows;
    }

    /**
     * The next row, or false, as PDOStatement::fetch().
     *
     * @return mixed
     */
    public function fetch($mode = null)
    {
        return array_shift($this->_rows) ?? false;
    }

    public function closeCursor()
    {
        return true;
    }

    /**
     * The first column of the first row, as PDOStatement::fetchColumn().
     *
     * @return mixed
     */
    public function fetchColumn()
    {
        $row = reset($this->_rows);
        return false === $row ? false : reset($row);
    }
}

/**
 * Stands in for the raw PDO handle DatabaseManager::getLink() hands out.
 */
class FogFakePdo
{
    /** @var array every statement prepared, in order */
    public $log = [];

    /** @var array every bindValue(), in order: sql, key, val */
    public $bindLog = [];

    /** @var int how many rows a non-COUNT SELECT returns */
    public $rowCount = 3;

    /** @var int what a COUNT(...) answers */
    public $countValue = 3;

    /**
     * @var callable|null fn(array $columns, int $n): array
     *                    Builds one row. $n is 1-based. Default fills the
     *                    primary key with $n and every other column with a
     *                    marker naming itself, so a test can tell which
     *                    column a value came from.
     */
    public $rowFactory = null;

    /**
     * The answer to a lock statement, or null for any other statement.
     *
     * The multicast port lock (MulticastSession::withPortLock()): this
     * handle holds no lock, so it grants GET_LOCK at once, says the
     * connection holds none (IS_USED_LOCK is NULL), and releases. A subclass
     * that overrides prepare() calls this first.
     *
     * @param string $sql the statement
     *
     * @return FogFakeStatement|null
     */
    public function lockStatement($sql)
    {
        if (preg_match('/^\s*SELECT\s+(GET_LOCK|RELEASE_LOCK)\(/i', $sql)) {
            return new FogFakeStatement([[0 => '1']], $this->bindLog, $sql);
        }
        if (preg_match('/^\s*SELECT\s+IS_USED_LOCK\(/i', $sql)) {
            return new FogFakeStatement([[0 => null]], $this->bindLog, $sql);
        }
        return null;
    }

    /**
     * PDO::query(). StorageNode::lockImageFiles() asks for the name of the
     * database with it.
     *
     * @param string $sql the statement
     *
     * @return FogFakeStatement
     */
    public function query($sql)
    {
        if (preg_match('/^\s*SELECT\s+DATABASE\(\)/i', $sql)) {
            $this->log[] = $sql;
            return new FogFakeStatement([[0 => 'fog']], $this->bindLog, $sql);
        }
        return $this->prepare($sql);
    }

    /** The tasking fixtures put every image on a legacy storage node, and none moves. */
    public function legacyPlacementStatement($sql): ?FogFakeStatement
    {
        // Image::assertNoneMoving() and the path check of Image::save() (#3128).
        if (false !== strpos($sql, 'FROM `imageOnNode` WHERE `ionMoving` = 1') || false !== strpos($sql, 'FROM imageMoveJobs WHERE')) {
            return new FogFakeStatement([], $this->bindLog, $sql);
        }
        if (false === strpos($sql, 'LEFT JOIN imageOnNode i ON i.ionNodeID = n.ngmID AND i.ionImageID = ?')) {
            return null;
        }
        return new FogFakeStatement([[
            'nodeID' => 1,
            'groupID' => 1,
            'nodeEnabled' => 1,
            'isMaster' => 1,
            'maxClients' => 10,
            'legacyPath' => '/images',
            'legacyFtpPath' => '/images',
            'isExternal' => 0,
            'imageID' => null,
            'moving' => null,
            'defaultPath' => null,
        ]], $this->bindLog, $sql);
    }

    public function prepare($sql)
    {
        $this->log[] = $sql;
        $legacy = $this->legacyPlacementStatement($sql);
        if (null !== $legacy) {
            return $legacy;
        }
        $lock = $this->lockStatement($sql);
        if (null !== $lock) {
            return $lock;
        }
        if (preg_match('/^\s*SELECT\s+COUNT/i', $sql)) {
            return new FogFakeStatement(
                [[0 => $this->countValue, 'cnt' => $this->countValue]],
                $this->bindLog,
                $sql
            );
        }
        $columns = self::selectedColumns($sql);
        $rows = [];
        for ($n = 1; $n <= $this->rowCount; $n++) {
            $row = null !== $this->rowFactory
                ? call_user_func($this->rowFactory, $columns, $n)
                : self::defaultRow($columns, $n);
            // A factory returns null to answer this SELECT with no row,
            // e.g. one table empty while another has rows.
            if (null !== $row) {
                $rows[] = $row;
            }
        }
        return new FogFakeStatement($rows, $this->bindLog, $sql);
    }

    public function quote($value)
    {
        return "'" . str_replace("'", "''", (string)$value) . "'";
    }

    /**
     * Writes a column that a SELECT computes as the plain column that it
     * answers: IF(...) AS `a` becomes `a` (the image of a task, #3571).
     *
     * @param string $sql the statement
     *
     * @return string
     */
    public static function plainColumns($sql)
    {
        return (string)preg_replace('/\bIF\([^()]*\) AS (`\w+`)/', '$1', (string)$sql);
    }

    /**
     * PDO::lastInsertId(). This handle stores no row.
     *
     * @return string
     */
    public function lastInsertId()
    {
        return '0';
    }

    /**
     * The backticked column names a SELECT asks for.
     *
     * @param string $sql the statement
     *
     * @return array
     */
    public static function selectedColumns($sql)
    {
        $sql = self::plainColumns($sql);
        if (!preg_match('/SELECT (.+?) FROM/is', $sql, $m)) {
            return [];
        }
        $out = [];
        // Whitespace too, not only spaces: a SELECT that puts FROM on the
        // next line leaves a newline on its last column, which then matched
        // no key and read as empty (#2850).
        // Around the comma as well: `a`, `b` read as one column (#3293).
        foreach (preg_split('/`\s*,\s*`/', trim($m[1], "` \t\r\n")) as $col) {
            $col = trim($col, "` \t\r\n");
            if ('' !== $col) {
                $out[] = $col;
            }
        }
        return $out;
    }

    /**
     * @param array $columns the selected columns
     * @param int   $n       1-based row number
     *
     * @return array
     */
    public static function defaultRow(array $columns, $n)
    {
        $row = [];
        foreach ($columns as $col) {
            // An id column has to be an integer: _applySiteScope() casts the
            // row's id and matches it against the scope list, so a marker
            // string there would cast to 0 and every row would look
            // out-of-scope for reasons that have nothing to do with the test.
            $row[$col] = preg_match('/ID$/', $col) || 'id' === $col
                ? $n
                : $col . '-' . $n;
        }
        // A marker is a state that FOG does not know, so every image would
        // refuse a new path (#3643). 0 is what a stored row has.
        if (isset($row['imageDataState'])) {
            $row['imageDataState'] = 0;
        }
        return $row;
    }
}

/**
 * The ids a bulk update asks its rows for (RouteJoining::_joinRows()), or null when
 * the statement is not that query. A responder answers one [column => id] row
 * for each id its fixture holds. It must test this before any other branch:
 * the query's site clause names the site tables too.
 *
 * @param string $sql    the statement
 * @param array  $params the bound values
 * @param string $table  the table the responder answers for
 * @param string $column the id column
 *
 * @return int[]|null
 */
function fogFakeJoinIds($sql, array $params, $table, $column)
{
    $head = 'SELECT `' . $column . '` FROM `' . $table . '` WHERE `' . $column
        . '` IN (:where_0_';
    if (0 !== strpos($sql, $head)) {
        return null;
    }
    $ids = [];
    foreach ($params as $name => $value) {
        if (0 === strpos(ltrim((string)$name, ':'), 'where_0_')) {
            $ids[] = (int)$value;
        }
    }
    return $ids;
}

/**
 * Stands in for PDODB. Only the surface Route's paths actually call.
 */
class FogFakeDb
{
    /** Event names answered to HookManager's known-event lookup. */
    const KNOWN_EVENTS = [
        'API_SENSITIVE_FIELDS',
        'API_SERVER_OWNED_FIELDS',
        'API_CLASS_POLICY',
        'API_REMOVE_COLUMNS',
        'CUSTOMIZE_DT_COLUMNS',
        'API_MASSDATA_MAPPING',
        'API_INDIVDATA_MAPPING',
        'API_VALID_CLASSES',
        'API_TASKING_CLASSES',
        'API_ACTIVE_TASK_CLASSES',
        'API_PLUGIN_ROUTES',
        'API_UNISEARCH_RESULTS',
        'SEARCH_PAGES',
        'PERMISSION_REGISTRY_DATA',
        'PLUGINS_INJECT_TABDATA',
        'MAIN_MENU_DATA',
    ];

    /**
     * Last error, matching PDODB::$error: false when the statement
     * succeeded, the driver's message when it did not. Typed the same way
     * on purpose -- a fake that can only ever say "fine" cannot stand in
     * for the real one in a test about what happens when it is not.
     *
     * @var bool|string
     */
    public $error = false;

    /**
     * Last error code, matching PDODB::$errorCode. SchemaReconciler reads
     * it to decide whether a failure is one of the tolerated duplicates.
     *
     * @var bool|int|string
     */
    public $errorCode = false;

    /** @var array|null The errorInfo of the last failure, as in PDODB. */
    public $lastErrorInfo = null;

    /**
     * An error fetch() records, the way PDODB::fetch() does when the read
     * fails after query() succeeded. False: fetch() never fails.
     *
     * @var bool|string
     */
    public $fetchError = false;

    /** @var array every statement passed to query(), in order */
    public $log = [];

    /** @var FogFakePdo */
    public $pdo;

    /** @var \PDO|null Raw connection for code whose contract requires PDO. */
    public $rawConnection = null;

    /**
     * @var callable|null fn(string $sql, array $params): array|null
     *                    Return null to fall through to the defaults.
     */
    public $responder = null;

    private $_result = [];

    public function __construct()
    {
        $this->pdo = new FogFakePdo();
    }

    public function link()
    {
        return $this->rawConnection ?? $this->pdo;
    }

    public function query($sql, $a = [], $params = [])
    {
        self::assertBindable($sql, $params);
        $this->log[] = $sql;
        $this->_lastWasPkUpdate = 1 === preg_match('/^\s*UPDATE\b.*:fog_pk_id/s', $sql);
        // A new statement clears what the last fetch() recorded, as PDODB
        // does. Only in fetch-error mode: other tests set ->error by hand.
        if (false !== $this->fetchError) {
            $this->error = false;
        }
        if (null !== $this->responder) {
            $answer = call_user_func($this->responder, $sql, $params);
            if ($this->_throwing && false !== $this->error) {
                throw new \PDOException((string)$this->error);
            }
            if (null !== $answer) {
                $this->_result = $answer;
                return $this;
            }
        }
        // SiteScope::sitesInUse() reads a missing row as a failed read and
        // keeps the site boundary on (#2661). A real COUNT(*) always answers
        // a row, so the default is "no sites in use". A test that sets up
        // sites answers this query from its responder.
        if (false !== strpos($sql, 'FROM `sites` WHERE `siteCatchAll` IS NULL')) {
            $this->_result = ['cnt' => 0];
            return $this;
        }
        // HookManager::processEvent() learns which events exist by calling
        // Route::getIds('hookevent'). Answering nothing sends it off to
        // save() a row for every event fired, which on a fake database is
        // pure noise -- and, less obviously, is what makes
        // sensitiveFieldMap() re-entrant (see F-37). Answer the lookup so
        // the re-entrant call still happens and stops there.
        if (false !== strpos($sql, 'hookEvents')) {
            $rows = [];
            foreach (self::KNOWN_EVENTS as $name) {
                $rows[] = ['heName' => $name];
            }
            $this->_result = $rows;
            return $this;
        }
        $this->_result = [];
        return $this;
    }

    /**
     * Refuses what a native prepare refuses. PDODB turns emulation off, so
     * a :name used twice, or a :name with no value, is HY093 on a real
     * server, and PDODB::query() logs it and carries on. This stub never
     * prepares anything, so without this check such a write passes every
     * test and silently does nothing in production.
     *
     * @param string $sql    the statement
     * @param array  $params the named values
     *
     * @throws \LogicException naming the placeholder
     *
     * @return void
     */
    public static function assertBindable($sql, array $params)
    {
        // Quoted text is not a placeholder: '10:30', 'a:b'.
        $code = preg_replace('/\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"/s', "''", (string)$sql);
        preg_match_all('/(?<![:\w]):([A-Za-z_]\w*)/', $code, $m);
        if (empty($m[1]) && empty($params)) {
            return;
        }
        foreach (array_count_values($m[1]) as $name => $n) {
            if ($n > 1) {
                throw new \LogicException(
                    sprintf('placeholder :%s is used %d times; native prepares refuse that (HY093): %s', $name, $n, $sql)
                );
            }
            if (!array_key_exists(':' . $name, $params) && !array_key_exists($name, $params)) {
                throw new \LogicException(sprintf('placeholder :%s has no value: %s', $name, $sql));
            }
        }
        foreach (array_keys($params) as $key) {
            if (is_string($key) && !in_array(ltrim($key, ':'), $m[1], true)) {
                throw new \LogicException(sprintf('value %s has no placeholder (HY093): %s', $key, $sql));
            }
        }
    }

    /**
     * PDODB::retryTransaction(). No statement here loses to a rival, so it is
     * one run.
     *
     * @param callable $work does the writes; its return value is returned
     *
     * @return mixed
     */
    public function retryTransaction(callable $work)
    {
        return $this->transaction($work);
    }

    /**
     * PDODB::savepointTransaction(), without the savepoint.
     *
     * @param callable $work does the writes; its return value is returned
     *
     * @return mixed
     */
    public function savepointTransaction(callable $work)
    {
        return $this->transaction($work);
    }

    /**
     * PDODB::lostTransaction(): no server here can end a transaction.
     *
     * @return null
     */
    public function lostTransaction()
    {
        return null;
    }

    /**
     * PDODB::transaction(), recorded in ->log: START TRANSACTION, then
     * COMMIT, or ROLLBACK when $work throws. The real one is driven against
     * a server in tests/pdodb-transaction-and-faults-db.test.php. A call
     * inside another is part of the outer one, as in PDODB.
     *
     * @param callable $work the writes
     *
     * @return mixed what $work returns
     */
    public function transaction(callable $work)
    {
        if ($this->_throwing) {
            return $work();
        }
        $this->query('START TRANSACTION');
        // As in PDODB, a refused statement inside throws.
        $this->_throwing = true;
        try {
            $result = $work();
        } catch (\Throwable $e) {
            $this->_throwing = false;
            $this->query('ROLLBACK');
            throw $e;
        }
        $this->_throwing = false;
        $this->query('COMMIT');
        return $result;
    }

    /** @var bool whether a refused statement throws (inside transaction()) */
    private $_throwing = false;

    public function fetch($mode = null, $type = '')
    {
        if (false !== $this->fetchError) {
            $this->error = $this->fetchError;
        }
        return $this;
    }

    public function get($field = '')
    {
        // PDODB::get() answers [] after a failed fetch().
        if (false !== $this->fetchError) {
            return [];
        }
        if ('' === $field || !is_array($this->_result)) {
            return $this->_result;
        }
        // PDODB::get('COLUMN_NAME') flattens to that column's values.
        $flat = [];
        foreach ($this->_result as $row) {
            if (is_array($row) && array_key_exists($field, $row)) {
                $flat[] = $row[$field];
            }
        }
        return $flat ?: $this->_result;
    }

    /**
     * What insertId() answers. 1 unless a test models a table's own ids.
     *
     * @var int
     */
    public $nextInsertId = 1;

    public function insertId()
    {
        return $this->nextInsertId;
    }

    /**
     * Row count the next affectedRows() reports.
     *
     * Settable because a sweep's only operator-visible evidence is the count
     * in its log line, and a hardcoded 0 makes "swept nothing" and "never
     * counted" indistinguishable from a test.
     *
     * @var int
     */
    public $affected = 0;

    /**
     * Rows a FOGController::save() UPDATE of an existing row reports.
     *
     * save() treats an UPDATE that matched no row as a failure unless the
     * row is still there, so a fake that answers 0 for every statement turns
     * every save of a loaded row into a failure. 1 is the row it changed.
     * The deleted-row case is tested against a real database
     * (save-dirty-fields-db.test.php), not through this flag.
     *
     * @var int
     */
    public $pkUpdateAffected = 1;

    public function affectedRows()
    {
        if ($this->_lastWasPkUpdate) {
            return (int)$this->pkUpdateAffected;
        }
        return (int)$this->affected;
    }

    /** @var bool whether the last statement was save()'s UPDATE by primary key */
    private $_lastWasPkUpdate = false;

    public function sqlerror()
    {
        return '';
    }

    public function escape($value)
    {
        return "'" . str_replace("'", "''", (string)$value) . "'";
    }

    public function dbName()
    {
        return 'fogtest';
    }

    public function close()
    {
        return $this;
    }
}

/**
 * Bootstrap and teardown.
 */
class FogTestHarness
{
    /** @var string */
    private static $_tmp = '';

    /** @var bool whether this test process reached its verdict */
    private static $_finished = false;

    /** @var int|false|null PID owning the shutdown check */
    private static $_pid = null;

    /** @var string the call that ends the test, named in the failure */
    private static $_verdictCall = 'FogTestHarness::verdict()';

    /**
     * Require an explicit verdict from this test process. FogTestHarness::boot()
     * and FogChecks share this one check, so a test that uses both is
     * reported once.
     *
     * @param string $verdictCall the call that ends the test
     * @param bool   $override    whether this caller names the verdict call
     *
     * @return void
     */
    public static function armVerdictCheck(string $verdictCall, bool $override): void
    {
        if ('cli' !== PHP_SAPI) {
            return;
        }
        if ($override) {
            self::$_verdictCall = $verdictCall;
        }
        $pid = getmypid();
        if (self::$_pid === $pid) {
            return;
        }
        self::$_pid = $pid;
        self::$_finished = false;
        $name = basename($_SERVER['SCRIPT_FILENAME'] ?? 'PHP test');
        register_shutdown_function(
            static function () use ($pid, $name): void {
                // A forked worker inherits callbacks, but owns its exit status.
                if ($pid !== getmypid() || self::$_finished) {
                    return;
                }
                // Exiting from a shutdown callback cancels callbacks still
                // in the queue. Enqueue the verdict after test cleanups.
                register_shutdown_function(
                    static function () use ($name): void {
                        fwrite(STDERR, "\nFAIL: $name exited before " . self::$_verdictCall . "\n");
                        exit(1);
                    }
                );
            }
        );
    }

    /**
     * Record that the test reached its verdict.
     *
     * @return void
     */
    public static function markVerdict(): void
    {
        self::$_finished = true;
    }

    /**
     * End a test that does not use FogChecks: mark the verdict and exit.
     *
     * @param int $code 0 for a pass or a skip, 1 for a failure
     *
     * @return never It exits, so code after a call is unreachable.
     */
    public static function verdict(int $code = 0): void
    {
        self::$_finished = true;
        exit($code);
    }

    /**
     * Fail in CI when php-cgi is missing. run-all.sh reports any exit 0 as
     * ok and hides the output, so a SKIP would pass unseen. CI has php-cgi.
     *
     * @param string $what what could not run
     *
     * @return void
     */
    public static function failIfCiLacksCgi(string $what): void
    {
        if (false !== getenv('GITHUB_ACTIONS')) {
            fwrite(STDERR, "FAIL: no php-cgi binary in CI; $what\n");
            exit(1);
        }
    }

    /**
     * Copy one method's source out of a class file, by brace matching, so a
     * test can eval it into a stub class. A non-public method comes back public.
     *
     * @param string $file the class file to read
     * @param string $name the method name
     *
     * @return string
     */
    public static function liftMethod($file, $name)
    {
        $code = file_get_contents($file);
        if (false === $code) {
            fwrite(STDERR, "cannot read $file\n");
            exit(1);
        }
        if (!preg_match(
            '/^    (?:public |protected |private )?(?:static )?function '
            . preg_quote($name, '/') . '\(/m',
            $code,
            $m,
            PREG_OFFSET_CAPTURE
        )) {
            fwrite(STDERR, "$name() not found in $file\n");
            exit(1);
        }
        $start = $m[0][1];
        $open = strpos($code, '{', $start);
        $depth = 0;
        $end = null;
        for ($i = $open, $n = strlen($code); $i < $n; $i++) {
            if ('{' === $code[$i]) {
                $depth++;
            } elseif ('}' === $code[$i]) {
                $depth--;
                if (0 === $depth) {
                    $end = $i;
                    break;
                }
            }
        }
        if (null === $end) {
            fwrite(STDERR, "could not brace-match $name()\n");
            exit(1);
        }
        $text = substr($code, $start, $end - $start + 1);
        return preg_replace('/^    (?:protected|private) /', '    public ', $text);
    }

    /**
     * Bring up enough of FOG to call into lib/ classes, with no database.
     *
     * @param string $label used in the temp directory name
     *
     * @return void
     */
    public static function boot($label)
    {
        $webroot = dirname(__DIR__, 2) . '/packages/web';
        $init = $webroot . '/commons/init.php';
        if (!is_readable($init)) {
            fwrite(STDERR, "FAIL: cannot read $init\n");
            exit(1);
        }

        self::$_tmp = sys_get_temp_dir() . '/fog-' . $label . '-' . getmypid();
        foreach (['cache', 'log', 'plugins'] as $dir) {
            @mkdir(self::$_tmp . '/' . $dir, 0700, true);
        }
        // A forked child inherits this callback, and the directory is the
        // parent's: two children that delete it at once break each other.
        $pid = getmypid();
        register_shutdown_function(
            static function () use ($pid): void {
                if ($pid === getmypid()) {
                    self::cleanup();
                }
            }
        );
        self::armVerdictCheck('FogTestHarness::verdict()', false);

        if (!defined('FOG_CACHE_DIR')) {
            define('FOG_CACHE_DIR', self::$_tmp . '/cache');
        }
        if (!defined('FOG_LOG_DIR')) {
            define('FOG_LOG_DIR', self::$_tmp . '/log');
        }
        if (!defined('FOG_PLUGIN_DIR')) {
            define('FOG_PLUGIN_DIR', self::$_tmp . '/plugins');
        }
        // FOGBase::_writeLog() stamps this into every line. A real install
        // gets it from the generated config.class.php, which a test has not
        // got, and without it any logging call is a fatal.
        if (!defined('FOG_SCHEMA')) {
            define('FOG_SCHEMA', 0);
        }

        require_once $init;
        new Initiator();

        // FOGBase binds self::$foglang by reference to the global that
        // commons/text.php defines. base.inc.php requires it; init.php does
        // not, and without it the language-name lookup warns on a null array.
        //
        // `global` is not decoration: a require inside a METHOD evaluates the
        // included file in that method's scope, so text.php's $foglang would
        // be a local that vanishes on return and the binding would still find
        // nothing.
        global $foglang;
        require_once $webroot . '/commons/text.php';

        // LoadGlobals builds these against a live server. Real instances,
        // not stubs: the re-entrancy the read-path tests pin runs through
        // HookManager::processEvent()'s own getIds() call. They load nothing
        // -- the plugin dir above is empty and every core hook ships
        // $active = false (F-11).
        // Event::__construct() -- which every Hook runs through -- calls
        // self::$FOGUser->isValid() before anything else, so an acting user
        // has to exist before the first hook is built, even an anonymous one.
        // It falls back to $GLOBALS['currentUser'] when that user is invalid,
        // so both are seeded.
        $anon = new User();
        $GLOBALS['currentUser'] = $anon;
        self::setStatic('FOGBase', 'FOGUser', $anon);

        self::setStatic('FOGBase', 'HookManager', new HookManager());
        self::setStatic('FOGBase', 'EventManager', new EventManager());
    }

    /**
     * Install a fake database everywhere the read path looks for one.
     *
     * Both statics matter. FOGBase::$DB is what query() callers use;
     * DatabaseManager::$DB is what getLink() dereferences for complex().
     * They are the same property inherited twice, but PHP resolves a static
     * per declaring class, so both are set explicitly rather than trusting
     * which one wins.
     *
     * @return FogFakeDb
     */
    public static function fakeDb()
    {
        $db = new FogFakeDb();
        self::setStatic('FOGBase', 'DB', $db);
        self::setStatic('DatabaseManager', 'DB', $db);
        return $db;
    }

    /**
     * Set a static property regardless of visibility.
     *
     * @param string $class    the declaring class
     * @param string $property the property name
     * @param mixed  $value    what to set
     *
     * @return void
     */
    /**
     * Resolve a short core class name to its namespaced one.
     *
     * The reflection helpers below take a class NAME as a string, and every
     * call site in the suite passes the short one -- setStatic('FOGBase', ...)
     * reads as what it is in a way that FOG\Base\FOGBase does not. Core is no
     * longer aliased into the global namespace (ADR 0013 §2), so a string has
     * to be resolved rather than merely reflected on.
     *
     * FOGBase::qualify() is the same lookup production code uses -- getClass()
     * and Route::_newEntity() both go through it -- so the harness cannot
     * accept a name the application would reject, and a name that is not
     * core's (a test's own fixture class, a plugin double) is returned
     * untouched and reflects exactly as before.
     *
     * @param string $class the short or already-qualified class name
     *
     * @return string
     */
    private static function _resolve($class)
    {
        return \FOG\Base\FOGBase::qualify((string)$class);
    }

    public static function setStatic($class, $property, $value)
    {
        $p = new \ReflectionProperty(self::_resolve($class), $property);
        // PHP 7.4 needs setAccessible(). It does nothing since PHP 8.1 and
        // is deprecated in PHP 8.5, so call it only below 8.1. Every
        // setAccessible() guard in tests/lib/ follows this rule.
        if (PHP_VERSION_ID < 80100) {
            $p->setAccessible(true);
        }
        $p->setValue(null, $value);
    }

    /**
     * Read a static property regardless of visibility.
     *
     * @param string $class    the declaring class
     * @param string $property the property name
     *
     * @return mixed
     */
    public static function getStatic($class, $property)
    {
        $p = new \ReflectionProperty(self::_resolve($class), $property);
        if (PHP_VERSION_ID < 80100) {
            $p->setAccessible(true);
        }
        return $p->getValue();
    }

    /**
     * Keeps FOG from reading the storage epoch again. Call it before a check
     * that counts queries.
     *
     * A test database has no storageEpoch row. FOG then reads it again after
     * StorageEpoch::NONE_PAUSE_SECONDS, as soon as a log line or a date needs
     * the time zone (#4529). On a slow machine that read can fall in the
     * count, which is then one query too high.
     *
     * @return void
     */
    public static function holdStorageEpochRead()
    {
        $next = self::getStatic('FOGBase', '_nextRead');
        $next['storageEpoch'] = PHP_INT_MAX;
        self::setStatic('FOGBase', '_nextRead', $next);
    }

    /**
     * Call a private/protected static method.
     *
     * @param string $class  the declaring class
     * @param string $method the method name
     * @param array  $args   arguments
     *
     * @return mixed
     */
    public static function callStatic($class, $method, array $args = [])
    {
        $m = new \ReflectionMethod(self::_resolve($class), $method);
        if (PHP_VERSION_ID < 80100) {
            $m->setAccessible(true);
        }
        return $m->invokeArgs(null, $args);
    }

    /**
     * Run some work and return the lines it wrote with error_log().
     *
     * @param callable $work the work
     *
     * @return string[] the lines, without the time PHP puts before each
     */
    public static function errorLogOf(callable $work)
    {
        $file = tempnam(sys_get_temp_dir(), 'fog-error-log-');
        if (false === $file) {
            throw new \RuntimeException('cannot make a log file');
        }
        $before = (string)ini_get('error_log');
        ini_set('error_log', $file);
        try {
            $work();
            return preg_replace('/^\[[^\]]*\] /', '', file($file, FILE_IGNORE_NEW_LINES));
        } finally {
            ini_set('error_log', $before);
            unlink($file);
        }
    }

    /**
     * @return void
     */
    public static function cleanup()
    {
        if ('' === self::$_tmp || !is_dir(self::$_tmp)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(
                self::$_tmp,
                \FilesystemIterator::SKIP_DOTS
            ),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir(self::$_tmp);
    }
}

/**
 * The assertion helper every test in this suite hand-rolls.
 */
class FogChecks
{
    /** @var array */
    public $failures = [];

    /** @var int */
    public $count = 0;

    /**
     * Require an explicit verdict once a test starts using this helper.
     */
    public function __construct()
    {
        // One check serves boot() and this class: finish() and skip() mark it.
        FogTestHarness::armVerdictCheck('FogChecks::finish()', true);
    }

    /**
     * Report an intentional skip after starting a test.
     *
     * @param string $reason why the test cannot run
     *
     * @return void
     */
    public function skip(string $reason): void
    {
        if ($this->failures) {
            $this->finish();
        }
        echo "SKIP: $reason\n";
        FogTestHarness::markVerdict();
        exit(0);
    }

    /**
     * @param string $label what is being asserted
     * @param bool   $cond  the assertion
     *
     * @return bool the assertion, so a caller can branch on it
     */
    public function check($label, $cond)
    {
        $this->count++;
        if (!$cond) {
            $this->failures[] = $label;
        }
        return (bool)$cond;
    }

    /**
     * Print the verdict and exit with the suite's convention.
     *
     * @param string $suffix optional detail after the successful check count
     *
     * @return void
     */
    public function finish(string $suffix = '')
    {
        if (count($this->failures)) {
            fwrite(
                STDERR,
                'FAIL (' . count($this->failures) . ' of ' . $this->count . "):\n"
            );
            foreach ($this->failures as $f) {
                fwrite(STDERR, "  - $f\n");
            }
            FogTestHarness::markVerdict();
            exit(1);
        }
        echo 'ok  ' . $this->count . ' checks passed' . $suffix . "\n";
        FogTestHarness::markVerdict();
        exit(0);
    }
}
