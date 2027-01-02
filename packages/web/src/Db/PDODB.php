<?php
/**
 * PDODB, the database connector.
 *
 * PHP version 7.4+
 *
 * This is what communicates between FOG and the Database.
 *
 * @category PDODB
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Db;

use FOG\Router\HTTPResponseCodes;
use FOG\Router\Problem;

/**
 * PDODB, the database connector.
 *
 * This is what communicates between FOG and the Database.
 *
 * @category PDODB
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class PDODB extends DatabaseManager
{
    /**
     * If true, query() will throw on error instead of swallowing it.
     * Default false to preserve legacy behavior.
     *
     * Toggle at runtime via:
     *   PDODB::$throwOnQueryError = true;
     *
     * @var bool
     */
    public static $throwOnQueryError = false;

    /**
     * If true, a failed statement with MySQL error 1062 (duplicate entry) is
     * not logged: no message, no bound values, no debug dump. Set by
     * FOGController::save() around a plain INSERT create (#2756), whose
     * caller answers the duplicate itself and must not leave the entry value
     * in a log. The error and its code are still recorded on the object.
     *
     * @var bool
     */
    public static $quietDuplicateKey = false;

    /**
     * The last write refused for a row that no parent holds (error 1452), as
     * ['table', 'column', 'parent'], or null. Kept apart from lastErrorInfo,
     * which the next query clears: save() writes history before the REST
     * layer can ask (#3392).
     *
     * @var array|null
     */
    public static $foreignKeyViolation = null;

    /**
     * How many statements failed in this request. A caller that reads through
     * a layer that turns a failed read into "no rows" compares it before and
     * after: $error does not serve there, the next query clears it.
     *
     * @var int
     */
    public static $failedQueries = 0;

    /**
     * Stores last errorcode for query.
     *
     * @var bool|int
     */
    public $errorCode;

    /**
     * Stores last error for query.
     *
     * @var bool|string
     */
    public $error;

    /**
     * Stores last errorInfo() array for the most recent statement.
     *
     * @var array
     */
    public $lastErrorInfo = array();

    /**
     * Stores the last SQL query (after vsprintf substitution).
     *
     * @var string
     */
    public $lastSql = '';

    /**
     * Stores the last bound params for debugging.
     *
     * @var array
     */
    public $lastParams = array();

    /**
     * Stores the current connection
     *
     * @var \PDO|false|null
     */
    private static $_link;

    /**
     * Stores the query string
     *
     * @var string
     */
    private static $_query;

    /**
     * Stores the query results
     *
     * @var object
     */
    private static $_queryResult;

    /**
     * Stores the returned results
     *
     * @var mixed
     */
    private static $_result;

    /**
     * Stores the database name
     *
     * @var string
     */
    private static $_dbName;

    /**
     * Stores last affected rows (since statements may be closed/nulled later)
     *
     * @var int
     */
    private static $_lastAffectedRows = 0;

    /**
     * Stores the last connection error message (e.g. the SQLSTATE string
     * returned by PDO when the database cannot be reached). Used to surface
     * a meaningful diagnostic when no link can be established.
     *
     * @var string
     */
    private static $_connectError = '';

    /**
     * The read of the storageEpoch row, here and in StorageEpoch.
     *
     * @var string
     */
    const EPOCH_ROW_SQL = 'SELECT `seBoundary`, `seZone`, `seDbZone`, `seSchema` '
        . 'FROM `storageEpoch` ORDER BY `seID` LIMIT 1';

    /**
     * The storageEpoch row, or null. See epochRow().
     *
     * @var array|null
     */
    private static $_epochRow = null;

    /**
     * Whether this connection runs at +00:00.
     *
     * @var bool
     */
    private static $_zonePinned = false;

    /**
     * Whether the zone is why this connection cannot be used: true from the
     * start of a pin until it worked.
     *
     * @var bool
     */
    private static $_zoneFailed = false;

    /**
     * Whether a connection refused for its zone is in the fault log. One line
     * until a connection is pinned again.
     *
     * @var bool
     */
    private static $_zoneFaultLogged = false;

    /**
     * Has the fall back from `<db>_node` to `<db>` been logged? It is logged
     * once for the process.
     *
     * @var bool
     */
    private static $_nodeFallbackLogged = false;

    /**
     * Has the fall back from `<db>_node` to `<db>` been logged in this
     * process?
     *
     * @return bool
     */
    public static function nodeFallbackLogged(): bool
    {
        return self::$_nodeFallbackLogged;
    }

    /**
     * Options for the connection
     *
     * @var array
     */
    private static $_options = [
        \PDO::ATTR_PERSISTENT => false,
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        \PDO::ATTR_EMULATE_PREPARES => false,
        // Unbuffered by default: _connect() adds the buffered-query option.
        // It is not written here because PDO::MYSQL_ATTR_USE_BUFFERED_QUERY
        // is deprecated from PHP 8.5, and a static default is evaluated the
        // moment this class loads, so every request would emit the notice.
    ];

    /**
     * Initializes the PDODB class
     *
     * @param array $options any custom options
     *
     * @return void|PDODB
     * @throws PDOException
     */
    public function __construct($options = [])
    {
        ignore_user_abort(true);
        set_time_limit(0);
        if (self::$_link) {
            return $this;
        }
        parent::__construct();
        try {
            if (count($options ?: []) > 0) {
                self::$_options = $options;
            }
            self::$_dbName = DATABASE_NAME;
            if (!$this->_connect()) {
                throw new \PDOException(
                    _('Failed to connect')
                );
            }
        } catch (\PDOException $e) {
            $msg = sprintf(
                '%s %s: %s, %s: %s',
                _('Failed to'),
                __FUNCTION__,
                $e->getMessage(),
                _('SQL Error'),
                $this->sqlerror()
            );
            self::debug($msg);
            self::error($msg);

            if (self::$throwOnQueryError) {
                throw $e;
            }
        }
    }

    /**
     * Uninitializes the PDODB Class
     *
     * @return void
     */
    public function __destruct()
    {
        self::disconnect();
    }

    /**
     * Whether the shared connection is open. Unlike link(), it opens none.
     *
     * @return bool
     */
    public static function isConnected(): bool
    {
        return (bool)self::$_link;
    }

    /**
     * Closes the shared connection; the next link() opens a new one.
     *
     * The statement is released too, because a PDOStatement holds a
     * reference to its PDO and would otherwise keep the connection open.
     *
     * The daemon supervisor calls this before every pcntl_fork(), so that no
     * child inherits the supervisor's socket (#1930).
     *
     * @return void
     */
    public static function disconnect()
    {
        self::$_result = null;

        if (self::$_queryResult instanceof \PDOStatement) {
            try {
                self::$_queryResult->closeCursor();
            } catch (\Exception $e) {
                // ignore
            }
        }
        self::$_queryResult = null;

        if (!self::$_link) {
            return;
        }
        self::$_link = null;
        // The server rolls an open transaction back.
        self::_watchedEnd(false);
    }

    /**
     * The default read deadline, in seconds, for a connection this class
     * opens.
     *
     * Five minutes: far above any query FOG issues in a request, far below
     * mysqlnd's own 86400. See _boundReadTimeout() for why it exists.
     *
     * @var int
     */
    const READ_TIMEOUT = 300;

    /**
     * Puts a ceiling on how long a read from MySQL may block.
     *
     * mysqlnd defaults net_read_timeout to 86400 -- a full day. If the server
     * stops answering on an established connection (a hang, a dropped
     * session, a restart leaving the socket half-open) PHP parks in read()
     * for that long. Neither backstop people assume covers this actually
     * does: max_execution_time does not count time in a blocking syscall
     * (measured: still blocked at 40s with the limit set to 5), and php-fpm's
     * request_terminate_timeout defaults to disabled. A stuck worker is held
     * from a finite pool, so enough of them and the UI and API stop serving
     * entirely. Refs #944.
     *
     * PDO::ATTR_TIMEOUT is deliberately not used: under mysqlnd it maps to
     * MYSQL_OPT_CONNECT_TIMEOUT and bounds only the TCP connect, which in
     * this failure succeeds. The read is what hangs.
     *
     * Only applied when the value is still mysqlnd's default, so an explicit
     * choice always wins -- the daemons set their own before bootstrapping
     * (packages/service/lib/service_lib.php), a migration lifts it while it
     * rebuilds tables (DatabaseManager::_convertEngine), and an admin's
     * php.ini is left alone.
     *
     * @return void
     */
    private static function _boundReadTimeout()
    {
        if ((int)ini_get('mysqlnd.net_read_timeout') === 86400) {
            ini_set('mysqlnd.net_read_timeout', (string)self::READ_TIMEOUT);
        }
    }

    /**
     * Connects the database as needed.
     *
     * @param bool $dbexists does db exist
     *
     * @return object
     * @throws PDOException
     */
    private function _connect($dbexists = true)
    {
        try {
            if (self::$_link) {
                return $this;
            }
            self::$_zoneFailed = false;
            self::_boundReadTimeout();
            $type = DATABASE_TYPE;
            $host = preg_replace('#p:#i', '', DATABASE_HOST);
            $user = DATABASE_USERNAME;
            $pass = DATABASE_PASSWORD;
            $dsn = sprintf(
                '%s:host=%s;dbname=%s;charset=utf8',
                $type,
                $host,
                self::$_dbName
            );
            if (!$dbexists) {
                $dsn = sprintf(
                    '%s:host=%s;charset=utf8',
                    $type,
                    $host
                );
            }
            // Keep unbuffered by default. Cursor closing prevents
            // SQLSTATE[HY000] 2014 in most cases. The attribute is read
            // through Pdo\Mysql where it exists (PHP 8.4+), so PHP 8.5 emits
            // no deprecation; the value is the same either way (Mysqldump
            // does the same). A caller's own value wins (left operand of +).
            $buffered = \defined('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY')
                ? \constant('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY')
                : \constant('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY');
            self::$_link = new WatchedConnection(
                $dsn,
                $user,
                $pass,
                self::$_options + [$buffered => false]
            );
            self::_watchLink();
            self::$_zonePinned = false;
            // A node database with no view in it (made, but the main
            // server's view build did not run or could not) is not usable
            // either: every read would fail. Fall back as for 1049 below.
            if ($dbexists
                && NodeReadSchema::mainDb((string)self::$_dbName) !== (string)self::$_dbName
            ) {
                $st = self::$_link->query(
                    'SELECT COUNT(*) FROM information_schema.TABLES WHERE `TABLE_SCHEMA` = DATABASE()'
                );
                $views = (int)$st->fetchColumn();
                $st->closeCursor();
                if ($views < 1) {
                    $empty = new \PDOException(
                        'the node database ' . self::$_dbName . ' holds no views'
                    );
                    $empty->errorInfo = ['42000', 1049, $empty->getMessage()];
                    throw $empty;
                }
            }
            if (!self::currentDb($this)) {
                if (preg_match('#schema#', self::$querystring)) {
                    self::redirect('../management/index.php?node=schema');
                }
            }
            /*
             * GH-1245: no `SET SESSION sql_mode=''` here.
             *
             * That line arrived in 13661edb (May 2016) as "try to set sql_mode
             * to non-strict which should allow 5.7 mysql to operate", and it
             * shipped with a TARGETED mode commented out one line above it --
             * one that kept STRICT_TRANS_TABLES. So even then the intent was
             * not to disable validation; the blanket clear was the fallback.
             *
             * It stayed for nine years and meant every statement FOG issued
             * ran with the server's checks off: truncations, out-of-range
             * numerics and invalid enum members were all silently coerced and
             * reported only as warnings nothing reads. That is how 83 of 86
             * hosts on the maintainer's own server came to hold a zero
             * `hostLastDeploy` on a MariaDB configured with
             * STRICT_TRANS_TABLES, and how the ENUM error value got into 27
             * columns.
             *
             * What actually needed fixing was FOGController::save(), which
             * wrote '' for every unset optional field regardless of the
             * column's type. emptyValueFor() now writes the value the server
             * was coercing to anyway, so nothing here depends on the checks
             * being off. Schema steps 344 and 345 repair the rows that were
             * written while they were.
             */
            self::_pinSessionZone();
        } catch (\PDOException $e) {
            // A storage node asks for `<db>_node` (ADR 0063). A main server
            // older than the node has no such database, or has not granted it
            // yet: connect to `<db>` and say so once, for as long as that
            // server's grant lasts. The storage account sees error 1044
            // (access denied) for a database it holds no right on, whether
            // it exists or not, and 1049 (unknown database) only when it has
            // a right there, so both mean "not usable yet"; a node database
            // with no view is raised as 1049 above. Once the main
            // server revokes `<db>`, the second connect fails with its own
            // error, so nothing is hidden. Any other error (a bad password,
            // the server down) is not about the database, and does not fall
            // back.
            $code = (int)($e->errorInfo[1] ?? $e->getCode());
            if ($dbexists
                && (1049 === $code || 1044 === $code)
                && NodeReadSchema::mainDb((string)self::$_dbName) !== (string)self::$_dbName
            ) {
                self::$_link = false;
                self::$_dbName = NodeReadSchema::mainDb((string)self::$_dbName);
                if (false === self::$_nodeFallbackLogged) {
                    self::$_nodeFallbackLogged = true;
                    self::error(
                        sprintf(
                            'The node database was not found (%s). Reading %s: update the main server.',
                            $e->getMessage(),
                            self::$_dbName
                        )
                    );
                }
                return $this->_connect(true);
            }
            if ($dbexists) {
                self::$_link = false;
                $this->_connect(false);
            } else {
                // Also when only _pinSessionZone() failed: that connection
                // must not be used.
                self::_refuseLink($e);
                self::$_connectError = $e->getMessage();
                $msg = sprintf(
                    '%s %s: %s: %s %s: %s',
                    _('Failed to'),
                    __FUNCTION__,
                    _('Error'),
                    $e->getMessage(),
                    _('Error Message'),
                    $this->sqlerror()
                );
                self::debug($msg);
                self::error($msg);

                if (self::$throwOnQueryError) {
                    throw $e;
                }
            }
        }
        return $this;
    }

    /**
     * Gets the current database.
     *
     * @param object $main Static method so we need the main element.
     *
     * @return object
     * @throws PDOException
     */
    public static function currentDb($main)
    {
        try {
            if (!self::$_link) {
                throw new \PDOException(
                    _('No link established to the database')
                );
            }
            if (!isset(self::$_dbName) || !self::$_dbName) {
                self::$_dbName = DATABASE_NAME;
            }
            $sql = sprintf(
                'USE `%s`',
                self::$_dbName
            );
            $dbTest = self::$_link->query($sql);
            if (false === $dbTest) {
                self::$_dbName = false;
            }
        } catch (\PDOException $e) {
            $msg = sprintf(
                '%s %s: %s: %s %s: %s',
                _('Failed to'),
                __FUNCTION__,
                _('Error'),
                $e->getMessage(),
                _('Error Message'),
                $main->sqlerror()
            );
            self::$_dbName = false;
            self::debug($msg);
            self::error($msg);
        }
        return $main;
    }

    /**
     * The query method.
     *
     * @param string $sql       the sql statement to query
     * @param array  $data      the data as needed
     * @param array  $paramvals the bound param variables
     *
     * @return PDODB
     * @throws PDOException
     */
    public function query(
        $sql,
        $data = [],
        $paramvals = []
    ) {
        // Save for diagnostics even if we fail early
        $this->lastSql = $sql;
        $this->lastParams = $paramvals;
        $this->lastErrorInfo = array();
        self::$_lastAffectedRows = 0;
        $refused = false;

        try {
            if (!self::$_link) {
                throw new \PDOException($this->sqlerror());
            }

            // Prevent "Cannot execute queries while other unbuffered queries are active"
            if (self::$_queryResult instanceof \PDOStatement) {
                try {
                    self::$_queryResult->closeCursor();
                } catch (\Exception $e) {
                    // best effort
                }
            }
            self::$_queryResult = null;

            // Outside the transaction it belongs to, this statement would
            // commit by itself. Not logged: the statement that lost the
            // transaction was.
            $lost = self::lostTransaction();
            if (null !== $lost) {
                $this->lastErrorInfo = (array)$lost->errorInfo;
                $this->errorCode = $lost->errorInfo[1] ?? false;
                $this->error = $lost->getMessage();
                if (!self::$throwOnQueryError) {
                    return $this;
                }
                $refused = true;
                throw $lost;
            }

            if (isset($data) && !is_array($data)) {
                $data = [$data];
            }
            if (count($data ?: [])) {
                $sql = vsprintf($sql, $data);
            }
            if (!$sql) {
                throw new \PDOException(_('No query passed'));
            }

            self::$_query = $sql;
            $this->lastSql = $sql;

            self::_prepare();

            $ok = self::_execute($paramvals);
            if ($ok === false) {
                // execute() can return false without throwing (driver-dependent edge cases)
                $info = (self::$_queryResult instanceof \PDOStatement)
                    ? self::$_queryResult->errorInfo()
                    : array(null, null, _('Unknown DB error'));

                $this->lastErrorInfo = $info;
                $this->errorCode = isset($info[1]) ? $info[1] : false;

                $msg = sprintf(
                    "Failed to %s: %s\nSQL: %s\nParams: %s\nErrorInfo: %s\nDebug: %s",
                    __FUNCTION__,
                    (isset($info[2]) ? $info[2] : _('Unknown DB error')),
                    self::$_query,
                    print_r($paramvals, true),
                    print_r($info, true),
                    self::_debugDumpParams()
                );

                // The exception goes out without the debug tail: with
                // throwOnQueryError the catch below rethrows it, and
                // transaction()'s callers hand its message to a reply or a
                // toast, bound values and all. The catch's error() line
                // rebuilds the same tail, so the log keeps every detail.
                throw new \PDOException(self::stripQueryDebug($msg));
            }

            // Capture affected rows while statement is alive
            if (self::$_queryResult instanceof \PDOStatement) {
                self::$_lastAffectedRows = (int) self::$_queryResult->rowCount();
            }

            $isSelected = !self::$_dbName;
            if (!self::$_dbName) {
                self::currentDb($this);
            }
            if (!self::$_dbName) {
                throw new \PDOException(
                    _('No database to work off')
                );
            }
            // The connection was made before the database was there, so its
            // zone is not known yet. The next statement can write.
            if ($isSelected) {
                try {
                    self::_pinSessionZone();
                } catch (\PDOException $e) {
                    self::_refuseLink($e);
                    throw $e;
                }
            }

            // Any statement but these can commit implicitly.
            if (self::$_txOpen
                && !preg_match('/^\s*(SELECT|INSERT|UPDATE|DELETE|REPLACE|WITH|SHOW|SET|SAVEPOINT|RELEASE)\b/i', $sql)
            ) {
                self::_probeTransaction();
            }

            $this->error = false;
        } catch (\PDOException $e) {
            self::$failedQueries++;
            if ($refused) {
                throw $e;
            }
            // Logging below can run queries of its own (getSetting(), the
            // storageEpoch timestamp), and each one replaces self::$_query.
            // Read the failed statement before anything logs, or every line
            // names the logger's query instead. And log with throwing off:
            // inside transaction() a failing logger query would otherwise
            // throw ITS exception in place of this one.
            $failedSql = (string)self::$_query;
            $throwing = self::$throwOnQueryError;
            self::$throwOnQueryError = false;
            // Take the code from the exception first. With native prepares a
            // statement the server rejects at PREPARE time (a missing table,
            // a syntax error) throws from prepare() and leaves no statement
            // handle, so reading only the handle kept the PREVIOUS failure's
            // code. The schema updater acts on that code: a stale 1060/1061
            // skipped a real failure, and a 1146 never reached the repair.
            if (is_array($e->errorInfo) && isset($e->errorInfo[1])) {
                $this->lastErrorInfo = $e->errorInfo;
            } elseif (self::$_queryResult instanceof \PDOStatement) {
                $this->lastErrorInfo = self::$_queryResult->errorInfo();
            }
            $this->errorCode = isset($this->lastErrorInfo[1])
                ? $this->lastErrorInfo[1]
                : false;
            if (1452 === (int)$this->errorCode
                && preg_match(
                    '/\(`[^`]+`\.`([^`]+)`, CONSTRAINT `[^`]+` FOREIGN KEY \(`([^`]+)`\) REFERENCES `([^`]+)`/',
                    (string)($this->lastErrorInfo[2] ?? ''),
                    $match
                )
            ) {
                self::$foreignKeyViolation = [
                    'table' => $match[1],
                    'column' => $match[2],
                    'parent' => $match[3]
                ];
            }
            // #2756: a plain INSERT create that hit a unique key is an
            // answer, not a fault, and the server's message, the bound
            // values and the debug dump all hold the entry the caller sent
            // (a user name, a token hash, a secret). Log none of it. The
            // caller reads errorCode and lastErrorInfo, which stay set.
            if (self::$quietDuplicateKey && 1062 === (int)$this->errorCode) {
                $this->error = 'Duplicate key (1062)';
                $this->lastSql = $failedSql;
                self::$throwOnQueryError = $throwing;
                if (self::$throwOnQueryError) {
                    // Never rethrow $e: its message is the server's, and it
                    // holds the duplicate entry. errorInfo[2] is that same
                    // text, so the new exception keeps only the two codes.
                    // The caller parses the key from lastErrorInfo instead.
                    $quiet = new \PDOException('Duplicate key (1062)');
                    $quiet->errorInfo = [
                        $e->errorInfo[0] ?? '23000',
                        $e->errorInfo[1] ?? 1062,
                    ];
                    throw $quiet;
                }
                return $this;
            }
            // Logging below can run a query of its own on this same object
            // (the log timestamp reads storageEpoch), and that query resets
            // lastErrorInfo and, if it fails, sets errorCode. Keep this
            // statement's values and put them back once the log is written.
            $failedCode = $this->errorCode;
            $failedInfo = $this->lastErrorInfo;
            // The logger's own reads are not part of the transaction: one
            // that fails must not be taken for what ended it.
            $txOpen = self::$_txOpen;
            self::$_txOpen = false;
            try {
                // sqlerror() logs, so it is inside the try as well.
                $msg = sprintf(
                    "Failed to %s: %s: %s\nSQL: %s\nParams: %s\nErrorInfo: %s\nDebug: %s\n%s",
                    __FUNCTION__,
                    _('Error'),
                    $e->getMessage(),
                    $failedSql,
                    print_r($paramvals, true),
                    print_r($failedInfo, true),
                    self::_debugDumpParams(),
                    $this->sqlerror()
                );
                self::debug($failedSql);
                self::error($msg);
                if (1146 !== (int)$failedCode || !self::hasNoTables()) {
                    self::_faultLine($failedInfo, $e->getMessage(), $failedSql);
                }
            } finally {
                self::$throwOnQueryError = $throwing;
                self::$_txOpen = $txOpen;
                // After the log, which reads the connection's last error.
                self::_probeTransaction($e);
            }
            $this->errorCode = $failedCode;
            $this->lastErrorInfo = $failedInfo;
            $this->error = $msg;
            $this->lastSql = $failedSql;

            if (self::$throwOnQueryError) {
                throw $e;
            }
        }

        return $this;
    }

    /**
     * The tables that a refused request writes too. A row in one of them is
     * not a change that a second run would repeat (#4158):
     *  - apiIdempotencyKeys: the key itself.
     *  - auditLog, auditChange: the audit trail. A refusal has a row, and its
     *    outcome is written later.
     *  - history: the log of the web interface. A failed save has a row.
     *  - apiRateLimits: the counters of the rate limit.
     * No request can ask for a row in one of them. Any other table counts. A
     * table that both a request and FOG itself write needs unwatched().
     *
     * @var string[]
     */
    const UNWATCHED_TABLES = ['apiIdempotencyKeys', 'auditLog', 'auditChange', 'history', 'apiRateLimits'];

    /**
     * The table of the running unwatched() call.
     *
     * @var string
     */
    private static $_unwatchedTable = '';

    /**
     * Does work whose rows in one table are not a change of the request.
     *
     * The first use of an event writes its name, also in a request that only
     * reads. But a request can also create such a row, and that one counts. So
     * the writer of the name says it here. Only that table is left out: the
     * save can run a hook, and what the hook writes counts.
     *
     * @param string   $table The table.
     * @param callable $work  The work.
     *
     * @return void
     */
    public static function unwatched($table, callable $work)
    {
        $before = self::$_unwatchedTable;
        self::$_unwatchedTable = $table;
        try {
            $work();
        } finally {
            self::$_unwatchedTable = $before;
        }
    }

    /**
     * Whether this request wants to know if it changed something.
     *
     * @var bool
     */
    private static $_watching = false;

    /**
     * Whether it committed a change.
     *
     * @var bool
     */
    private static $_watchedChange = false;

    /**
     * Whether the open transaction has a change.
     *
     * @var bool
     */
    private static $_watchedPending = false;

    /**
     * Whether a transaction is open, by the statements seen.
     *
     * @var bool
     */
    private static $_watchedOpen = false;

    /**
     * The savepoints, as name => whether there was a change before it.
     *
     * @var array
     */
    private static $_watchedSavepoints = [];

    /**
     * Starts to record whether this request commits a change (#4158).
     *
     * Records exec(), execute() and the transaction calls, also on link().
     * PDO::query() is not recorded. Without this call nothing is recorded, and
     * it costs one test for each exec(), commit() or rollBack().
     *
     * @return void
     */
    public static function watchChanges()
    {
        self::$_watching = true;
        self::$_watchedChange = false;
        self::$_watchedPending = false;
        self::$_watchedOpen = self::$_txDepth > 0;
        self::$_watchedSavepoints = [];
        self::_watchLink();
    }

    /**
     * Whether this request committed a change since watchChanges(). A change
     * in an open transaction is none yet.
     *
     * @return bool
     */
    public static function hasChanged(): bool
    {
        return self::$_watchedChange;
    }

    /**
     * Rolls back what a request left open when it ended with no answer: a
     * transaction(), or one that code opened on its own. A write after it is
     * then not lost with the transaction.
     *
     * @return void
     */
    public function rollBackAbandoned()
    {
        if (!$this->rollBackOpen() && self::$_watchedOpen) {
            $this->_rollBackOrDrop();
        }
    }

    /**
     * Makes the statements of the connection report themselves.
     *
     * @return void
     */
    private static function _watchLink()
    {
        if (self::$_watching && self::$_link instanceof \PDO) {
            self::$_link->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [WatchedStatement::class]);
        }
    }

    /**
     * Records the end of a transaction.
     *
     * @param bool $committed Whether it committed.
     *
     * @return void
     */
    private static function _watchedEnd($committed)
    {
        self::$_watchedChange = self::$_watchedChange || ($committed && self::$_watchedPending);
        self::$_watchedPending = false;
        self::$_watchedOpen = false;
        self::$_watchedSavepoints = [];
    }

    /**
     * Records what one statement did, for hasChanged().
     *
     * The COMMIT is a statement too. So the change is recorded before the work
     * of afterCommit() runs, and that work can end the request.
     *
     * A statement that it cannot judge counts as a change. The cost of that is
     * a failure that is sent again. The other way, the work is done twice.
     *
     * @param string             $sql   The statement.
     * @param int                $rows  How many rows it changed.
     * @param \PDOException|null $error The refusal of the server.
     *
     * @return void
     */
    public static function sawStatement($sql, $rows, $error = null)
    {
        if (!self::$_watching) {
            return;
        }
        // A comment or a parenthesis can come first.
        $sql = (string)preg_replace('~^(?:\s+|\(|/\*(?!!).*?\*/|(?:--\s|#)[^\n]*(?:\n|$))+~s', '', $sql);
        $verb = strtoupper((string)strtok($sql, " \t\r\n(;"));
        $code = null === $error ? 0 : (int)($error->errorInfo[1] ?? 0);
        if (null !== $error && self::askedToRestart($error)) {
            // The server ended the transaction.
            self::_watchedEnd(false);
            return;
        }
        // The connection broke while the statement ran, or the COMMIT failed.
        // It may have worked.
        $unknown = ($code >= 2000 && $code < 3000 && 2014 !== $code) || 'COMMIT' === $verb;
        if (null !== $error && !$unknown) {
            return;
        }
        switch ($verb) {
            case 'START':
            case 'BEGIN':
                // It commits the transaction before it.
                self::_watchedEnd(true);
                self::$_watchedOpen = true;
                return;
            case 'COMMIT':
            case 'LOCK':
                // LOCK TABLES commits too.
                self::_watchedEnd(true);
                return;
            case 'ROLLBACK':
                if (preg_match('/^ROLLBACK\s+(?:WORK\s+)?TO\s+(?:SAVEPOINT\s+)?`?(\w+)/i', $sql, $match)) {
                    self::$_watchedPending = self::$_watchedSavepoints[strtolower($match[1])] ?? self::$_watchedPending;
                    return;
                }
                self::_watchedEnd(false);
                return;
            case 'SAVEPOINT':
                if (preg_match('/^SAVEPOINT\s+`?(\w+)/i', $sql, $match)) {
                    self::$_watchedSavepoints[strtolower($match[1])] = self::$_watchedPending;
                }
                return;
            case 'SELECT':
            case 'SHOW':
            case 'SET':
            case 'DO':
            case 'USE':
            case 'EXPLAIN':
            case 'DESCRIBE':
            case 'DESC':
            case 'RELEASE':
            case 'UNLOCK':
                return;
            case 'WITH':
                if (!preg_match('/\b(?:UPDATE|DELETE)\b/i', $sql)) {
                    return;
                }
                break;
            case 'INSERT':
            case 'REPLACE':
            case 'UPDATE':
            case 'DELETE':
                $table = self::_writtenTable($sql);
                if (($rows < 1 && !$unknown)
                    || in_array($table, self::UNWATCHED_TABLES, true)
                    || ('' !== $table && $table === self::$_unwatchedTable)
                ) {
                    return;
                }
                break;
            case 'CREATE':
            case 'DROP':
            case 'ALTER':
            case 'TRUNCATE':
            case 'RENAME':
                if (preg_match('/^(?:CREATE|DROP)\s+TEMPORARY\b/i', $sql)) {
                    return;
                }
                // It commits what came before it.
                self::_watchedEnd(true);
                break;
        }
        if (self::$_watchedOpen) {
            self::$_watchedPending = true;
        } else {
            self::$_watchedChange = true;
        }
    }

    /**
     * The one table that an INSERT, REPLACE, UPDATE or DELETE writes.
     *
     * @param string $sql The statement.
     *
     * @return string '' when it names more than one table, or another form.
     */
    private static function _writtenTable($sql)
    {
        $table = '(?:`?\w+`?\s*\.\s*)?`?(\w+)`?';
        $alias = '(?:\s+(?:AS\s+)?`?\w+`?)?';
        $forms = [
            "/^(?:INSERT|REPLACE)\s+(?:(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE)\s+)*(?:INTO\s+)?$table/i",
            "/^UPDATE\s+(?:(?:LOW_PRIORITY|IGNORE)\s+)*$table$alias\s+SET\b/i",
            "/^DELETE\s+(?:(?:LOW_PRIORITY|QUICK|IGNORE)\s+)*FROM\s+$table$alias\s*(?:\bWHERE\b|\bORDER\b|\bLIMIT\b|;|$)/i",
        ];
        foreach ($forms as $form) {
            if (preg_match($form, $sql, $match)) {
                return $match[1];
            }
        }

        return '';
    }

    /**
     * How many transaction() calls are open on this process.
     *
     * @var int
     */
    private static $_txDepth = 0;

    /**
     * The throwOnQueryError value transaction() found when it opened the
     * outermost transaction, so rollBackOpen() can put it back.
     *
     * @var bool
     */
    private static $_txPriorThrow = false;

    /**
     * Work to run once the open transaction() rolls back: the refusal rows
     * a guard wrote inside it, which the ROLLBACK would otherwise remove.
     *
     * @var callable[]
     */
    private static $_afterRollback = [];

    /**
     * Runs $work again if the open transaction() rolls back.
     *
     * A guard inside a transaction writes its DENIED audit row and throws.
     * The throw rolls the transaction back, and the row with it, so the
     * refusal would leave no record. transaction() runs $work after its
     * ROLLBACK, outside any transaction, and so does rollBackOpen() for a
     * refusal that ended the request with exit. A COMMIT drops it: the row
     * stayed.
     *
     * @param callable $work writes the row again
     *
     * @return bool false when no transaction is open, so nothing is held
     */
    public static function afterRollback(callable $work): bool
    {
        if (self::$_txDepth < 1) {
            return false;
        }
        self::$_afterRollback[] = $work;
        return true;
    }

    /**
     * The savepoint transaction() sets first. It exists for exactly as long
     * as the transaction does, so releasing it just before the COMMIT proves
     * that this is still the same transaction. Releasing it drops every
     * savepoint the work set after it, so touch it earlier only when the
     * server gives no other answer (_probeTransaction()).
     *
     * @var string
     */
    const TX_SAVEPOINT = 'fog_transaction';

    /**
     * Whether statements belong to a transaction() that has not reached its
     * COMMIT or ROLLBACK.
     *
     * @var bool
     */
    private static $_txOpen = false;

    /**
     * The connection transaction() opened its transaction on.
     *
     * @var \PDO|null
     */
    private static $_txLink = null;

    /**
     * What ended the open transaction early, or null while it is alive.
     *
     * @var \PDOException|null
     */
    private static $_txLost = null;

    /**
     * Whether link() handed out the connection inside the transaction, so an
     * error may have happened, and been caught, that query() never saw.
     *
     * @var bool
     */
    private static $_txLinkUsed = false;

    /**
     * What ended the open transaction early. Public for a caller that catches
     * the errors of its parts and would go on (#4508).
     *
     * @return \PDOException|null null when the transaction is alive, or when
     *                            none is open
     */
    public static function lostTransaction()
    {
        if (self::$_txOpen
            && (self::$_txLinkUsed || self::$_link !== self::$_txLink)
        ) {
            self::_probeTransaction();
        }
        return self::$_txOpen ? self::$_txLost : null;
    }

    /**
     * Why the current connection cannot hold the open transaction.
     *
     * @return string '' when it is the connection the transaction began on
     */
    private static function _linkReplaced()
    {
        return self::$_link && self::$_link === self::$_txLink
            ? ''
            : 'the database connection was replaced';
    }

    /**
     * Asks the server whether the open transaction is still there, and
     * remembers when it is not.
     *
     * A deadlock rolls the whole transaction back, and so does a lock wait
     * timeout when innodb_rollback_on_timeout is on. A statement such as
     * CREATE TABLE commits it. A new connection never had it.
     *
     * SET TRANSACTION is refused with 1568 while a transaction is open, and
     * a refused statement changes nothing: the savepoints of the work and
     * the connection's last insert ID stay. PDO::inTransaction() is no
     * help: PHP 7.4 does not read the server's flag, and an error leaves it
     * as it was.
     *
     * Any other answer says nothing about the transaction: ProxySQL accepts
     * SET TRANSACTION itself, and KILL QUERY can interrupt it (1317). Then
     * TX_SAVEPOINT is released and set again. Only that case pays the price:
     * the savepoints the work has set so far are gone.
     *
     * It cannot tell this transaction from one that was opened after it. At
     * the COMMIT, $release asks that too.
     *
     * @param \PDOException|null $cause   the error just seen, kept as the reason
     * @param bool               $release release TX_SAVEPOINT: COMMIT follows
     *
     * @return void
     */
    private static function _probeTransaction($cause = null, $release = false)
    {
        if (!self::$_txOpen || null !== self::$_txLost) {
            return;
        }
        $savepoint = 'SAVEPOINT ' . self::TX_SAVEPOINT;
        $why = self::_linkReplaced();
        if ('' === $why) {
            list($code, $why) = self::_ask($release ? "RELEASE $savepoint" : 'SET TRANSACTION READ WRITE');
            $alive = $code === ($release ? 0 : 1568);
            // 2014: a result is still being read, so nothing was asked.
            if (!$alive && 2014 !== $code && !self::_meansLost($code)) {
                list($code, $why) = self::_ask("RELEASE $savepoint");
                $alive = 0 === $code;
                if ($alive && !$release) {
                    self::_ask($savepoint);
                }
            }
            if ($alive) {
                self::$_txLinkUsed = false;
                return;
            }
            // Still no answer: ask again at the next statement. The COMMIT
            // has no next statement, so it does not go on without a yes. It
            // is refused by itself with 2014.
            if (2014 === $code || (!$release && !self::_meansLost($code))) {
                self::$_txLinkUsed = true;
                return;
            }
        }
        if (null === $cause) {
            $cause = new \PDOException('The database transaction ended before its COMMIT: ' . $why);
            // 1305 is what the server answers for a savepoint that is gone.
            $cause->errorInfo = ['42000', 1305, $why];
            self::logFault($cause->getMessage() . ' | ' . self::_caller());
        }
        self::$_txLost = $cause;
    }

    /**
     * Runs a statement of the watch itself.
     *
     * @param string $sql the statement
     *
     * @return array the server's error code (0: it ran) and its message
     */
    private static function _ask($sql)
    {
        try {
            self::$_link->exec($sql);
            return [0, ''];
        } catch (\PDOException $e) {
            return [(int)($e->errorInfo[1] ?? -1), $e->getMessage()];
        }
    }

    /**
     * Whether an error code means that the transaction is gone: its savepoint
     * does not exist (1305), or the connection is dead. The client reports a
     * dead connection with a code from 2000 on.
     *
     * @param int $code the code _ask() returned
     *
     * @return bool
     */
    private static function _meansLost($code)
    {
        return 1305 === $code || ($code >= 2000 && $code < 3000 && 2014 !== $code);
    }

    /**
     * Rolls the open transaction back, or drops the connection it is on.
     *
     * With a result still being read, ROLLBACK is refused like any other
     * statement (2014) and the transaction stays open, so the next START
     * TRANSACTION would commit the very rows that failed. So the next statement
     * gets a new connection. The server rolls the old one back when it
     * really closes: PDO keeps it open for as long as a caller holds a
     * statement of it. Its GET_LOCK() locks stay until then too. The new
     * connection has neither those locks nor the old session settings.
     *
     * @return void
     */
    private function _rollBackOrDrop()
    {
        try {
            if (false === $this->query('ROLLBACK')->error) {
                return;
            }
        } catch (\Throwable $ignored) {
            // The caller has the error worth keeping.
        }
        self::disconnect();
        try {
            // query() does not open a connection by itself.
            $this->_connect(true);
        } catch (\Throwable $ignored) {
            // The next link() tries again.
        }
    }

    /**
     * Ends the watch on the open transaction, so its COMMIT or ROLLBACK, and
     * what follows, runs.
     *
     * @return void
     */
    private static function _closeTransaction()
    {
        self::$_txOpen = false;
        self::$_txLost = null;
        self::$_txLink = null;
        self::$_txLinkUsed = false;
    }

    /**
     * Work to run once the open transaction() ends, by COMMIT or ROLLBACK.
     * Each is called with true after a COMMIT, else false.
     *
     * @var callable[]
     */
    private static $_afterTransaction = [];

    /**
     * Runs $work once the open transaction() commits or rolls back.
     *
     * A lock that guards a write must outlive the write's COMMIT: released
     * earlier, a second request can read the rows before this one commits.
     *
     * @param callable $work runs after the transaction ends, and gets true
     *                       when it committed
     *
     * @return bool false when no transaction is open, so the caller runs it
     */
    public static function afterTransaction(callable $work): bool
    {
        if (self::$_txDepth < 1) {
            return false;
        }
        self::$_afterTransaction[] = $work;
        return true;
    }

    /**
     * Runs, once, the work afterTransaction() held. A failure in one does
     * not stop the rest.
     *
     * @param bool $committed whether the transaction committed
     *
     * @return void
     */
    private static function _runAfterTransaction($committed)
    {
        $held = self::$_afterTransaction;
        self::$_afterTransaction = [];
        foreach ($held as $work) {
            try {
                $work($committed);
            } catch (\Throwable $e) {
                // The outcome is already decided, so it stands.
                self::logFault(
                    'work held for the end of a transaction failed: '
                    . $e->getMessage()
                );
            }
        }
    }

    /**
     * Work to run once the open transaction() commits.
     *
     * @var callable[]
     */
    private static $_afterCommit = [];

    /**
     * Runs $work once the open transaction() commits, and never if it rolls
     * back.
     *
     * For a side effect the ROLLBACK cannot undo, such as an event sent to a
     * plugin or a file removed on the TFTP server (#3402). The work runs
     * outside any transaction, so it can open its own.
     *
     * @param callable $work runs after the COMMIT
     *
     * @return bool false when no transaction is open, so the caller runs it
     */
    public static function afterCommit(callable $work): bool
    {
        if (self::$_txDepth < 1) {
            return false;
        }
        self::$_afterCommit[] = $work;
        return true;
    }

    /**
     * Runs, once, the work afterCommit() held. A failure in one is logged,
     * does not stop the rest, and does not change the committed result.
     *
     * @return void
     */
    private static function _runAfterCommit()
    {
        $held = self::$_afterCommit;
        self::$_afterCommit = [];
        foreach ($held as $work) {
            try {
                $work();
            } catch (\Throwable $e) {
                self::logFault('PDODB::afterCommit: ' . $e->getMessage());
            }
        }
    }

    /**
     * Whether this connection has an open transaction.
     *
     * Older PDO versions track beginTransaction() but cannot see a
     * transaction opened by a START TRANSACTION statement.
     */
    public function hasActiveTransaction(): bool
    {
        return self::$_txDepth > 0 || $this->link()->inTransaction();
    }

    /**
     * What commitSent() answers.
     *
     * @var bool
     */
    private static $_commitSent = false;

    /**
     * Whether the last transaction() sent its COMMIT (#4569). A call inside
     * another one does not count: it has no COMMIT of its own.
     *
     * When transaction() throws and this is false, nothing was stored. When it
     * is true, the error came from the COMMIT itself, and the server may have
     * stored the work before the connection broke.
     *
     * @return bool
     */
    public static function commitSent(): bool
    {
        return self::$_commitSent;
    }

    /**
     * Runs $work in one transaction, and throws if any statement in it fails.
     *
     * query() reports a refused statement on ->error and carries on. That is
     * the wrong default inside a transaction: the hand-written
     *
     *     START TRANSACTION; try { ...; COMMIT } catch { ROLLBACK }
     *
     * that this replaces never reached its ROLLBACK for a SQL error, because
     * nothing threw, so a failure halfway through committed whatever came
     * before it. Here every statement throws while $work runs, any
     * exception rolls the whole thing back and is rethrown, and the old
     * throwOnQueryError value is put back however $work ends.
     *
     * A call inside another runs as part of the outer one: MySQL has no
     * nested transactions, and a second START TRANSACTION would commit the
     * outer work early.
     *
     * The server can end the transaction before the COMMIT, a deadlock being
     * the usual case. $work may catch that error, so it is remembered here:
     * no later statement runs, and this throws that error in place of the
     * COMMIT. A caller that catches the exception can run the whole call
     * again, never the rest of $work.
     *
     * @param callable $work does the writes; its return value is returned
     *
     * @throws \Throwable whatever $work, or the server, threw
     *
     * @return mixed
     */
    public function transaction(callable $work)
    {
        $throwing = self::$throwOnQueryError;
        self::$throwOnQueryError = true;
        try {
            if (self::$_txDepth > 0) {
                return $work();
            }
            // A START TRANSACTION that fails must not leave the last value.
            self::$_commitSent = false;
            $this->query('START TRANSACTION');
            self::$_txDepth++;
            self::$_txPriorThrow = $throwing;
            $committed = $sent = false;
            try {
                self::$_link->exec('SAVEPOINT ' . self::TX_SAVEPOINT);
                self::$_txLink = self::$_link;
                self::$_txOpen = true;
                $result = $work();
                if (!self::$_txOpen) {
                    throw new \PDOException(
                        'The transaction was rolled back before its COMMIT.'
                    );
                }
                self::_probeTransaction(null, true);
                if (null !== self::$_txLost) {
                    throw self::$_txLost;
                }
                self::_closeTransaction();
                $sent = true;
                $this->query('COMMIT');
                $committed = true;
                self::$_afterRollback = [];
            } catch (\Throwable $e) {
                self::_closeTransaction();
                $this->_rollBackOrDrop();
                self::$_afterCommit = [];
                if ($e instanceof \PDOException) {
                    // A page often has only the message (#4556).
                    Problem::noteThrown(HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR, $e->getMessage());
                }
                throw $e;
            } finally {
                // Not --: rollBackOpen() may have set it to 0 already.
                self::$_txDepth = 0;
                // Held work runs outside the transaction, with the caller's
                // own error handling.
                self::$throwOnQueryError = $throwing;
                self::_runAfterRollback();
                self::_runAfterTransaction($committed);
                // Last: the held work can run a transaction of its own.
                self::$_commitSent = $sent;
            }
            // Committed, and the depth is back to 0.
            self::$throwOnQueryError = $throwing;
            self::_runAfterCommit();
            return $result;
        } finally {
            self::$throwOnQueryError = $throwing;
        }
    }

    /**
     * Whether another request ended the transaction, so that running it again
     * can work (#3437).
     *
     * InnoDB ends one side of a deadlock (1213). MariaDB refuses a row that
     * changed since the transaction began (1020, on by default from 11.6.2).
     * Both roll back everything.
     *
     * @param \Throwable $e the error
     *
     * @return bool
     */
    public static function askedToRestart(\Throwable $e): bool
    {
        return $e instanceof \PDOException
            && in_array((int)($e->errorInfo[1] ?? 0), [1213, 1020], true);
    }

    /**
     * transaction(), run again when askedToRestart() says so, three times at
     * the most (#3437).
     *
     * It waits a random time before each new run: 20 to 100 ms, then 40 to
     * 200 ms. Two requests that run again at the same pace can meet again
     * each time (#4747).
     *
     * $work must be safe to run from its start: it changes nothing outside
     * the database that a second run would repeat or miss.
     *
     * Inside an open transaction the caller's own work is gone too, so the
     * error goes to the caller.
     *
     * @param callable $work does the writes; its return value is returned
     *
     * @throws \Throwable whatever $work, or the server, threw on the last run
     *
     * @return mixed
     */
    public function retryTransaction(callable $work)
    {
        $runs = self::$_txDepth > 0 ? 1 : 3;
        for ($run = 1;; $run++) {
            try {
                return $this->transaction($work);
            } catch (\PDOException $e) {
                if ($run >= $runs || !self::askedToRestart($e)) {
                    throw $e;
                }
            }
            // The rollback let go of the row locks. A GET_LOCK() lock of the
            // request, such as the one for If-Match, is still held.
            usleep(random_int(20000 * $run, 100000 * $run));
        }
    }

    /**
     * How many savepointTransaction() calls are open, for their names.
     *
     * @var int
     */
    private static $_savepoints = 0;

    /**
     * transaction() that undoes its own work also inside an open transaction
     * (#4508).
     *
     * transaction() joins an open one, so a caller that catches the error and
     * goes on commits what $work wrote before it failed. This one goes back to
     * a savepoint. Work that was held for the end of the transaction is told
     * that it was not committed.
     *
     * If the server cannot go back, the open transaction counts as lost: each
     * statement after it is refused, and so is the COMMIT.
     *
     * @param callable $work does the writes; its return value is returned
     *
     * @throws \Throwable whatever $work threw
     *
     * @return mixed
     */
    public function savepointTransaction(callable $work)
    {
        if (self::$_txDepth < 1) {
            return $this->transaction($work);
        }
        $name = 'fog_inner_' . ++self::$_savepoints;
        $held = count(self::$_afterTransaction);
        try {
            $this->query("SAVEPOINT $name");
            try {
                return $work();
            } catch (\Throwable $e) {
                foreach (array_slice(self::$_afterTransaction, $held, null, true) as $i => $after) {
                    self::$_afterTransaction[$i] = static function () use ($after) {
                        $after(false);
                    };
                }
                $why = self::_linkReplaced() ?: self::_ask("ROLLBACK TO SAVEPOINT $name")[1];
                if ('' !== $why) {
                    $this->loseTransaction($why);
                }
                throw $e;
            }
        } finally {
            self::$_savepoints--;
        }
    }

    /**
     * Gives the open transaction up, because a part of it that must go could
     * not be undone (#4508).
     *
     * A caller can catch the error and go on, but it cannot commit: each
     * statement after this is refused, and transaction() throws the error
     * returned here in place of the COMMIT. One that is lost already keeps its
     * own error, so askedToRestart() still knows a deadlock.
     *
     * @param string $why what the server said; it goes to the fault log only
     *
     * @return \PDOException the error the transaction ends with
     */
    public function loseTransaction($why)
    {
        if (self::$_txOpen && null !== self::$_txLost) {
            return self::$_txLost;
        }
        $lost = new \PDOException(
            _('A part of the work could not be undone, so nothing was saved. The fault log has the details.')
        );
        self::logFault('A part of the open transaction could not be undone: ' . $why . ' | ' . self::_caller());
        if (self::$_txOpen) {
            self::$_txLost = $lost;
        }
        return $lost;
    }

    /**
     * Rolls back a transaction() that a request ended with exit.
     *
     * Code that answers with Route::sendResponse() ends the request inside
     * the closure, so transaction()'s catch and finally never run. The router
     * calls this before it answers, so its own writes (the outcome of the
     * gate row, the idempotency record) are outside the open transaction
     * and are not rolled back with it.
     *
     * The held work runs here, as in transaction()'s catch. The router
     * writes no row of its own for a 401 or a 403, so a refusal row the
     * guard wrote inside the transaction is the only record of it.
     *
     * @return bool whether a transaction was open and is now rolled back
     */
    public function rollBackOpen(): bool
    {
        if (self::$_txDepth < 1) {
            return false;
        }
        self::_closeTransaction();
        $this->_rollBackOrDrop();
        self::$_txDepth = 0;
        self::$throwOnQueryError = self::$_txPriorThrow;
        self::$_afterCommit = [];
        self::_runAfterRollback();
        self::_runAfterTransaction(false);
        return true;
    }

    /**
     * Runs, once, the work afterRollback() held for the transaction that
     * just rolled back. The caller has already closed the transaction, so
     * the work writes outside it and is not held again.
     *
     * @return void
     */
    private static function _runAfterRollback()
    {
        $replay = self::$_afterRollback;
        self::$_afterRollback = [];
        foreach ($replay as $again) {
            try {
                $again();
            } catch (\Throwable $ignored) {
                // A refusal row that cannot be written again must not
                // replace the refusal itself, nor stop the rows after it.
            }
        }
    }

    /**
     * How long the same failure, from the same line, stays quiet after it
     * is logged, in seconds. A daemon is one process for weeks, so "once
     * per process" would mean once per boot.
     *
     * @var int
     */
    const FAULT_REPEAT_SECONDS = 300;

    /**
     * Whether the database holds no table at all: a new install, before the
     * schema runs. A missing table is no fault then (#3487).
     *
     * Asked on the connection itself, not through query(), which is what
     * calls this. A question that fails answers no, so the fault is logged.
     * FOGController::save() asks it too (#4715).
     *
     * @return bool
     */
    public static function hasNoTables(): bool
    {
        try {
            $answer = self::$_link->query(
                'SELECT DATABASE() IS NOT NULL AND NOT EXISTS('
                . 'SELECT 1 FROM `information_schema`.`TABLES`'
                . ' WHERE `TABLE_SCHEMA` = DATABASE())'
            );
            return $answer && 1 === (int)$answer->fetchColumn();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Writes one line to the fault log for a statement the server refused.
     *
     * error() above only writes when FOG_LOG_ERROR is on, and it ships off,
     * so on a stock server a refused statement was logged nowhere. A caller
     * that did not read ->error never knew, and neither did anyone else:
     * the WinGet cache deleted every installer it downloaded, and closed
     * user sessions were never stored, and both said nothing.
     *
     * logFault() is unconditional, never queries, and drops bound values.
     * This adds what makes the line useful: where the statement came from,
     * the server's code, and the statement with its quoted literals blanked
     * (legacy code builds some statements with values inlined, and those
     * can be credentials). The same failure from the same line is written
     * once per FAULT_REPEAT_SECONDS, with a count of the repeats, so a
     * failing statement in a loop or on a busy page cannot fill the log.
     *
     * @param array  $info    the statement's errorInfo
     * @param string $message the exception message
     * @param string $sql     the statement
     *
     * @return void
     */
    private static function _faultLine(array $info, $message, $sql)
    {
        static $seen = [];
        $where = self::_caller();
        $code = isset($info[1]) ? (string)$info[1] : '';
        $key = $where . '|' . $code;
        $now = time();
        if (isset($seen[$key]) && $now - $seen[$key][0] < self::FAULT_REPEAT_SECONDS) {
            $seen[$key][1]++;
            return;
        }
        $repeats = isset($seen[$key]) ? $seen[$key][1] : 0;
        $seen[$key] = [$now, 0];

        $statement = preg_replace(
            ["/'(?:[^'\\\\]|\\\\.)*'/s", '/"(?:[^"\\\\]|\\\\.)*"/s', '/\b0x[0-9a-f]+\b/i', '/\s+/'],
            ["'?'", '"?"', '?', ' '],
            $sql
        );
        if (null === $statement) {
            $statement = '';
        }
        if (strlen($statement) > 300) {
            $statement = substr($statement, 0, 300) . '...';
        }
        self::logFault(
            sprintf(
                'Query failed at %s: %s%s%s | %s',
                $where,
                '' === $code ? '' : '[' . $code . '] ',
                $message,
                $repeats ? sprintf(' (repeated %d times since last logged)', $repeats) : '',
                trim($statement)
            )
        );
    }

    /**
     * Where a statement came from: the first call outside the database
     * classes, and the method that made it. When that is the generic ORM
     * (FOGController, FOGManagerController, FOGBase), the first caller
     * outside it as well, since "FOGController.php:909 save" names every
     * model at once.
     *
     * Only runs on a failure, so the backtrace costs nothing on success.
     *
     * @return string e.g. "src/Items/Host.php:512 FOG\Items\Host::recordAuthFailure"
     */
    private static function _caller()
    {
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 24);
        $short = function ($file) {
            $file = str_replace('\\', '/', (string)$file);
            foreach (['/packages/web/', '/packages/service/'] as $root) {
                $at = strrpos($file, $root);
                if (false !== $at) {
                    return substr($file, $at + strlen($root));
                }
            }
            $at = strrpos($file, '/src/');
            return false === $at ? basename($file) : substr($file, $at + 1);
        };
        $inDb = function ($file) {
            return (bool)preg_match('#/src/Db/#', str_replace('\\', '/', (string)$file));
        };
        $inOrm = function ($file) {
            return (bool)preg_match(
                '#/src/Base/(FOGController|FOGManagerController|FOGBase)\.php$#',
                str_replace('\\', '/', (string)$file)
            );
        };
        $where = '';
        $count = count($frames);
        for ($i = 0; $i < $count; $i++) {
            if (empty($frames[$i]['file']) || $inDb($frames[$i]['file'])) {
                continue;
            }
            $fn = '';
            if (isset($frames[$i + 1]['function'])) {
                $fn = (isset($frames[$i + 1]['class']) ? $frames[$i + 1]['class'] . '::' : '')
                    . $frames[$i + 1]['function'];
            }
            $where = trim(sprintf('%s:%d %s', $short($frames[$i]['file']), $frames[$i]['line'] ?? 0, $fn));
            if ($inOrm($frames[$i]['file'])) {
                for ($j = $i + 1; $j < $count; $j++) {
                    if (!empty($frames[$j]['file']) && !$inOrm($frames[$j]['file']) && !$inDb($frames[$j]['file'])) {
                        $where .= sprintf(' via %s:%d', $short($frames[$j]['file']), $frames[$j]['line'] ?? 0);
                        break;
                    }
                }
            }
            break;
        }
        return '' === $where ? 'unknown caller' : $where;
    }

    /**
     * Fetches the information into a statement object to paarse.
     *
     * @param int    $type      the type of fetching PDO int.
     * @param string $fetchType the type in function calling
     * @param mixed  $params    any additional parameters needed.
     *
     * @return object
     * @throws PDOException
     */
    public function fetch(
        $type = \PDO::FETCH_ASSOC,
        $fetchType = 'fetch_assoc',
        $params = false
    ) {
        try {
            self::$_result = [];
            if (empty($type)) {
                $type = \PDO::FETCH_ASSOC;
            }
            if (empty($fetchType)) {
                $fetchType = 'fetch_assoc';
            }
            if (is_bool(self::$_queryResult)) {
                self::$_result = self::$_queryResult;
            } elseif (empty(self::$_queryResult)) {
                throw new \PDOException(
                    _('No query result, use query() first')
                );
            } else {
                $fetchType = strtolower($fetchType);
                if ($fetchType === 'fetch_all') {
                    self::_all($type);
                } else {
                    self::_single($type);
                }
            }
        } catch (\PDOException $e) {
            // query() ran just before this, so an error that is set now is
            // the refused statement. It stays the cause, with its code: "No
            // query result" is only the symptom. No error means that the
            // read of the rows failed, after a statement that worked.
            $queryError = $this->error;
            $failedInfo = $this->lastErrorInfo;
            $failedCode = $this->errorCode;
            $failedSql = $this->lastSql;
            if (!$queryError) {
                $failedInfo = (array)$e->errorInfo;
                $failedCode = $failedInfo[1] ?? false;
            }
            // As in query(): sqlerror() logs, and the log can run queries of
            // its own on this object. They must not throw in place of this
            // error, end the transaction, or leave their code behind.
            $throwing = self::$throwOnQueryError;
            $txOpen = self::$_txOpen;
            self::$throwOnQueryError = false;
            self::$_txOpen = false;
            try {
                $msg = sprintf(
                    "%s %s: %s: %s\nDebug: %s",
                    _('Failed to'),
                    __FUNCTION__,
                    _('Error'),
                    $e->getMessage(),
                    $this->sqlerror()
                );
                // query() has written the line for a refused statement. Its
                // time stamp can read the storage epoch with this object, so
                // write it before the error is put back (#4586).
                if (!$queryError && $failedCode) {
                    self::$failedQueries++;
                    self::_faultLine($failedInfo, $e->getMessage(), $failedSql);
                }
            } finally {
                self::$throwOnQueryError = $throwing;
                self::$_txOpen = $txOpen;
            }
            self::$_result = false;
            /*
             * $msg used to be built here and dropped on the floor: a failed
             * fetch set no ->error, logged nothing, and left $_result false
             * -- so get() answered an empty set and the caller could not tell
             * "the read failed" from "there are no rows". That is the same
             * defect GH-1257 fixed in FOGController::save() and load(), one
             * layer down, and it is why those checks alone were not enough:
             * they sat between query() and fetch(), covering a rejected
             * STATEMENT and missing a rejected READ of its rows.
             */
            $this->error = $queryError ?: $msg;
            $this->errorCode = $failedCode;
            $this->lastErrorInfo = $failedInfo;
            $this->lastSql = $failedSql;
            // A locking read can meet its deadlock here, not in query().
            self::_probeTransaction($e);

            if (self::$throwOnQueryError) {
                throw $e;
            }
        }

        // Close cursor to avoid unbuffered-query issues later.
        if (self::$_queryResult instanceof \PDOStatement) {
            try {
                self::$_queryResult->closeCursor();
            } catch (\Exception $e) {
                // ignore
            }
        }
        self::$_queryResult = null;

        return $this;
    }

    /**
     * Get's the relevante items or item as needed.
     *
     * @param string $field the field to get
     *
     * @throws PDOException
     * @return mixed
     */
    public function get($field = '')
    {
        // A single-row fetch returns false when no row matches. Query and
        // fetch already report failures. Calling sqlerror() here can read
        // the logging settings and overwrite the shared result (#3146).
        if (self::$_link && self::$_result === false) {
            return false;
        }
        try {
            if (!self::$_link) {
                throw new \Exception(
                    _('No connection to the database')
                );
            }
            if (self::$_result === true) {
                return self::$_result;
            }
            $result = [];
            if ($field) {
                foreach ((array)$field as &$key) {
                    $key = trim($key);
                    if (array_key_exists($key, (array)self::$_result)) {
                        return self::$_result[$key];
                    }
                    foreach ((array)self::$_result as &$value) {
                        if (array_key_exists($key, (array)$value)) {
                            $result[] = $value[$key];
                        }
                    }
                }
            }
            if (count($result ?: [])) {
                return $result;
            }
        } catch (\Exception $e) {
            $msg = sprintf(
                '%s %s: %s: %s %s: %s',
                _('Failed to'),
                __FUNCTION__,
                _('Error'),
                $e->getMessage(),
                _('Error Message'),
                $this->sqlerror()
            );
        }
        return self::$_result;
    }

    /**
     * Returns error of the last sql command
     *
     * @return string
     */
    public function sqlerror()
    {
        $msg = '';
        if (isset(self::$_link) && self::$_link) {
            if (isset(self::$_queryResult)
                && self::$_queryResult instanceof \PDOStatement
                && self::$_queryResult->errorCode()
            ) {
                $errCode = self::$_queryResult->errorCode();
                $errInfo = self::$_queryResult->errorInfo();
                $this->errorCode = $errInfo[1];

                $this->lastErrorInfo = $errInfo;
            }
            if (isset($errCode) && $errCode !== '00000') {
                $msg = sprintf(
                    '%s: %s, %s: %s, %s: %s',
                    _('Error Code'),
                    json_encode($errCode),
                    _('Error Message'),
                    json_encode($errInfo),
                    _('Debug'),
                    self::_debugDumpParams()
                );
            }
        } else {
            $msg = _('Cannot connect to database');
            self::$_link = false;
        }
        self::debug($msg);
        self::error($msg);
        return $msg;
    }

    /**
     * Returns the last insert ID
     *
     * @return int
     */
    public function insertId()
    {
        if (!self::$_link) {
            $this->sqlerror();
        }

        // Do NOT run a new SQL query here; it can trigger SQLSTATE[HY000] 2014
        // when unbuffered queries are still active. Use PDO's built-in method.
        return (int) self::$_link->lastInsertId();
    }

    /**
     * Returns the field count
     *
     * @return int
     */
    public function fieldCount()
    {
        if (self::$_queryResult instanceof \PDOStatement) {
            return self::$_queryResult->columnCount();
        }
        return 0;
    }

    /**
     * Returns affected rows
     *
     * @return int
     */
    public function affectedRows()
    {
        return (int) self::$_lastAffectedRows;
    }

    /**
     * Escapes data passed
     *
     * @param mixed $data the data to escape
     *
     * @return mixed
     */
    public function escape($data)
    {
        return $this->sanitize($data);
    }

    /**
     * Cleans data passed
     *
     * @param mixed $data the data to clean
     *
     * @return mixed
     */
    private function _clean($data)
    {
        $data = trim($data);
        if (!self::$_link) {
            return $data;
        }
        return self::$_link->quote($data);
    }

    /**
     * Santizes data passed
     *
     * @param mixed $data the data to be sanitized
     *
     * @return mixed
     */
    public function sanitize($data)
    {
        if (!is_array($data)) {
            return $this->_clean($data);
        }
        foreach ($data as $key => &$val) {
            if (is_array($val)) {
                foreach ($val as $i => $v) {
                    $data[$this->_clean($key)][$i] = $this->_clean($v);
                }
            } else {
                $data[$this->_clean($key)] = $this->_clean($val);
            }
        }
        return $data;
    }

    /**
     * Returns the database name
     *
     * @return string
     */
    public function dbName()
    {
        return self::$_dbName;
    }

    /**
     * Returns the last database connection error message, sanitized for
     * display. The SQLSTATE code and human-readable reason are preserved;
     * single-quoted identifiers (database user, host and name, which PDO
     * embeds in access-denied style messages) are redacted so the message
     * is safe to surface to any caller.
     *
     * @return string
     */
    /**
     * Runs the session at UTC once this install has crossed the boundary.
     *
     * Three clocks reach a date column and only one of them is PHP. NOW() in
     * a hand-written statement and DEFAULT current_timestamp() are both
     * evaluated by the server in the session zone, which FOG has never set
     * -- so it is SYSTEM, the database host's own zone. On a single-box
     * install that happens to agree with FOG_TZ_INFO and the disagreement is
     * invisible; on a remote-database or containerised one it is a silent
     * whole-hours error.
     *
     * Pinning the session to +00:00 makes all three agree by construction
     * rather than by call site, and it is what makes TIMESTAMP columns hand
     * their value back as UTC -- which is what they have always held
     * underneath.
     *
     * Read straight off the link rather than through StorageEpoch: this runs
     * inside _connect(), before FOGBase::$DB has been assigned, so the
     * helper would have nothing to query through and would answer "no
     * boundary" every time. A numeric offset rather than a name, so it works
     * on a server whose time zone tables were never loaded.
     *
     * No table leaves the session alone, which is the pre-boundary behavior:
     * the table does not exist on an install that has not upgraded, and the
     * query runs before the schema updater on one that is upgrading right
     * now. A row that an earlier connection read still counts: the table can
     * be gone for a moment while a backup is restored. Any other failure
     * throws, so that _connect() gives no connection.
     * Without the answer, every NOW() and every date that PHP writes is a
     * guess for as long as the connection lives (#4529).
     *
     * @throws \PDOException when the server did not answer
     *
     * @return void
     */
    private static function _pinSessionZone()
    {
        if (!self::$_link) {
            return;
        }
        self::$_zoneFailed = true;
        try {
            $st = self::$_link->query(self::EPOCH_ROW_SQL);
            // DRAINED AND CLOSED BEFORE THE SET, and that is not tidiness.
            // This link runs UNBUFFERED, so a statement left open makes the
            // very next call fail with "Cannot execute queries while other
            // unbuffered queries are active" -- and no connection is handed
            // out then. Found in the lab by asserting @@session.time_zone
            // rather than by trusting that the SET had run.
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
            $st->closeCursor();
            self::$_epochRow = $rows[0] ?? self::$_epochRow;
        } catch (\PDOException $e) {
            // 1146: no such table. 1046: no database is selected, because the
            // installer has not made it yet.
            if (!in_array((int)($e->errorInfo[1] ?? 0), [1146, 1046], true)) {
                throw $e;
            }
        }
        self::_setSessionZone();
    }
    /**
     * Sets the zone of the session to +00:00 when the row is known.
     *
     * @throws \PDOException when the server refused it
     *
     * @return void
     */
    private static function _setSessionZone()
    {
        self::$_zoneFailed = true;
        if (null !== self::$_epochRow && !self::$_zonePinned) {
            self::$_link->exec("SET SESSION time_zone = '+00:00'");
            self::$_zonePinned = true;
            self::$_zoneFaultLogged = false;
        }
        self::$_zoneFailed = false;
    }
    /**
     * Drops a connection that must not be used, and writes one line to the
     * fault log when its zone is the reason.
     *
     * Without the line, "Cannot connect to database" is all that anybody sees
     * while the server itself answers.
     *
     * @param \PDOException $e What failed.
     *
     * @return void
     */
    private static function _refuseLink(\PDOException $e)
    {
        // Closed, not only forgotten: an open transaction keeps its locks.
        // And before the log, which reads settings.
        self::disconnect();
        self::$_link = false;
        if (!self::$_zoneFailed || self::$_zoneFaultLogged) {
            return;
        }
        self::$_zoneFaultLogged = true;
        self::logFault(
            'No database connection: the time zone of the stored dates could not be read or set: '
            // 'user'@'host' names the machine that connects.
            . preg_replace("/@(['`])[^'`]*\\1/", "@'...'", $e->getMessage())
        );
    }
    /**
     * Takes the row that StorageEpoch found after this connection was made,
     * and pins the session to it.
     *
     * @param array $row The storageEpoch row.
     *
     * @return void
     */
    public static function useEpochRow(array $row)
    {
        self::$_epochRow = self::$_epochRow ?? $row;
        if (!self::$_link || self::$_zonePinned) {
            return;
        }
        try {
            self::_setSessionZone();
        } catch (\PDOException $e) {
            self::_refuseLink($e);
        }
    }
    /**
     * Whether insertId() holds the ID of an INSERT now.
     *
     * Every next statement sets it to 0, a SELECT too. So a read that can fall
     * between an INSERT and its insertId() asks here first, and waits.
     *
     * @return bool
     */
    public static function insertIdIsPending(): bool
    {
        return self::$_link && (int)self::$_link->lastInsertId() > 0;
    }
    /**
     * Runs a read, and throws when a statement in it failed.
     *
     * For the readers that turn a failed statement into "no rows".
     *
     * @param callable $read The read.
     *
     * @throws \RuntimeException When a statement failed. The code is 503.
     * @throws \Exception        What $read threw, when no statement failed.
     *
     * @return mixed What $read returned.
     */
    public static function readOrFail(callable $read)
    {
        $failed = self::$failedQueries;
        try {
            $answer = $read();
        } catch (\Exception $e) {
            if ($failed === self::$failedQueries) {
                throw $e;
            }
        }
        if ($failed !== self::$failedQueries) {
            throw new \RuntimeException(_('The database could not be read.'), 503);
        }
        return $answer ?? null;
    }
    /**
     * The storageEpoch row that this process knows.
     *
     * From the read at a connect, or from useEpochRow(). StorageEpoch asks
     * this when it does not read the row itself: its read failed, or its pause
     * lasts. The row is written once and never changes, so it also holds after
     * a disconnect.
     *
     * @return array|null null when no read has found one
     */
    public static function epochRow()
    {
        return self::$_epochRow;
    }
    public function connectError()
    {
        if (!self::$_connectError) {
            return '';
        }
        return preg_replace(
            "/'[^']*'/",
            "'***'",
            self::$_connectError
        );
    }

    /**
     * Returns the primary link
     *
     * @throws \PDOException inside a transaction() that the server has ended
     *
     * @return object
     */
    public function link()
    {
        $this->_connect(true);
        $lost = self::lostTransaction();
        if (null !== $lost) {
            throw $lost;
        }
        self::$_txLinkUsed = self::$_txOpen;
        return self::$_link;
    }

    /**
     * Returns the DB link object
     *
     * @return boolean
     */
    public function ping()
    {
        try {
            if (self::$_link) {
                return self::$_link->query('SELECT 1') ? true : false;
            }
        } catch (\PDOException $e) {
            self::debug($e->getMessage());
            self::error($e->getMessage());
        }
        return (self::$_link = false);
    }

    /**
     * Returns the item whatever this is
     * Could be database manager or pdodb.
     *
     * @return object
     */
    public function returnThis()
    {
        return $this;
    }

    /**
     * Dump PDO specific debug information
     *
     * @return string
     */
    private static function _debugDumpParams()
    {
        if (self::$_queryResult instanceof \PDOStatement) {
            ob_start();
            self::$_queryResult->debugDumpParams();
            return ob_get_clean();
        }
        return '';
    }

    /**
     * Executes the query.
     *
     * @param array $paramvals the parameters if any
     *
     * @return bool
     */
    private static function _execute($paramvals = [])
    {
        if (count($paramvals ?: []) > 0) {
            foreach ((array)$paramvals as $param => &$value) {
                if (is_array($value)) {
                    self::_bind($param, $value[0], $value[1]);
                } else {
                    self::_bind($param, $value);
                }
                unset($value);
            }
        }
        return self::$_queryResult->execute();
    }

    /**
     * Fetch all items
     *
     * PDO throws when the server reports an error at the first row. After
     * the first row fetchAll() returns the rows so far, and only the
     * statement says that the rest is missing (#3909). _single() needs no
     * such test: it reads one row, and PDOStatement::fetch() throws.
     *
     * @param int $type the type to fetch
     *
     * @return void
     * @throws \PDOException
     */
    private static function _all($type = \PDO::FETCH_ASSOC)
    {
        self::$_result = self::$_queryResult->fetchAll($type);
        $info = self::$_queryResult->errorInfo();
        // 00000 is success. A driver can still give the number of an older
        // error with it: SQLite does on PHP 7.4.
        if ('00000' === $info[0] || !isset($info[1])) {
            return;
        }
        $e = new \PDOException(
            sprintf('SQLSTATE[%s]: %s %s', $info[0], $info[1], $info[2] ?? '')
        );
        $e->errorInfo = $info;
        throw $e;
    }

    /**
     * Fetch single item
     *
     * @param int $type the type to fetch
     *
     * @return void
     */
    private static function _single($type = \PDO::FETCH_ASSOC)
    {
        self::$_result = self::$_queryResult->fetch($type);
    }

    /**
     * Prepare the query
     *
     * @return void
     */
    private static function _prepare()
    {
        self::$_queryResult = self::$_link->prepare(self::$_query);
    }

    /**
     * Bind the values as needed
     *
     * @param string $param the parameter
     * @param mixed  $value the value to bind
     * @param int    $type  the way to bind if needed
     *
     * @return void
     */
    private static function _bind($param, $value, $type = null)
    {
        if (is_null($type)) {
            $type = \PDO::PARAM_STR;
        }
        /*
         * A PHP boolean bound as a string is the string cast of it, and
         * (string)false is ''. Every caller reaches this method with the
         * default PDO::PARAM_STR, so `->set('shutdown', $action ==
         * 'shutdown')` -- an ordinary comparison, and how the snapin pages
         * have always spelled it -- stored '' into `snapins`.`sShutdown`,
         * an enum('0','1'). That is error 1265, "Data truncated for column
         * 'sShutdown' at row 1", on any server with STRICT_TRANS_TABLES.
         *
         * It is the same defect as GH-1245 arriving by a different door.
         * save()'s emptyValueFor() only recognizes null and '' as empty, so
         * a boolean walks straight past it, and the manager UPDATE path
         * (HostManager::update() writing `hosts`.`hostInfoLock` from
         * ->set('tokenlock', false) at the end of every imaging task) never
         * went through save() at all. Normalizing here is the only place
         * that covers save(), insertBatch(), the manager builders and
         * hand-written queries at once.
         *
         * '0'/'1' rather than PDO::PARAM_BOOL: bound as an integer, 0
         * against an ENUM is an *index*, and index 0 is the error value --
         * the same trap Schema::defaultLiteral() exists for. As strings
         * they are literal enum members, and a numeric column coerces them
         * to 0/1. Readers are unaffected either way; '0' is falsey in PHP
         * exactly as '' was.
         *
         * A caller that passes an explicit type is left alone -- it has
         * said what it means.
         */
        if (is_bool($value) && $type === \PDO::PARAM_STR) {
            $value = $value ? '1' : '0';
        }
        // bindValue() copies the value immediately; bindParam() would bind by
        // reference to a local variable that goes out of scope before execute().
        self::$_queryResult->bindValue($param, $value, $type);
    }
}
