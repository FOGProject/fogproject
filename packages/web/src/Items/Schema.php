<?php
/**
 * Handles the database insert/export
 *
 * PHP version 7.4+
 *
 * @category Schema
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Db\DatabaseManager;
use FOG\Db\Mysqldump;

/**
 * Handles the database insert/export
 *
 * @category Schema
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Schema extends FOGController
{
    /**
     * All of the available comparators.
     *
     * @var array
     */
    protected $operators = [
        '=', '<', '>', '<=', '>=', '<>', '!=',
        'like', 'like binary', 'not like', 'between', 'ilike',
        '&', '|', '^', '<<', '>>',
        'rlike', 'regexp', 'not regexp',
        '~', '~*', '!~', '!~*', 'similar to',
        'not similar to', 'not ilike', '~~*', '!~~*'
    ];
    /**
     * The schema version table
     *
     * @var string
     */
    protected $databaseTable = 'schemaVersion';
    /**
     * The schema table and common names
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'vID',
        'version' => 'vValue'
    ];
    /**
     * Simply returns the database name
     *
     * @return string
     */
    public static function getDBName()
    {
        return DATABASE_NAME;
    }
    /**
     * Creates the database creation query
     *
     * @return string
     */
    public static function createDatabaseQuery()
    {
        return self::createDatabase(self::getDBName(), false);
    }
    /**
     * Ensures we're using the database
     *
     * @return string
     */
    public static function useDatabaseQuery()
    {
        return sprintf(
            'USE `%s`',
            self::getDBName()
        );
    }
    /**
     * Recreates the database passed and removes
     * duplicate data
     *
     * $table is a positional tuple, not a name: [0] the table, [1] the
     * column or columns the uniqueness is over, and optionally [2] an index
     * to drop afterward. The queries are RETURNED for the caller to fold
     * into its own upgrade step -- commons/schema.php fastmerge()s them --
     * and are not executed here.
     *
     * @param string $dbname      the database name
     * @param array  $table       [tablename, indexes, dropIndex]
     * @param bool   $indexNeeded index is needed
     *
     * @return array the queries to run, empty when there is nothing to do
     */
    public function dropDuplicateData(
        $dbname,
        $table = [],
        $indexNeeded = false
    ) {
        if (empty($dbname)) {
            return [];
        }
        if (count($table) < 1) {
            return [];
        }
        $queries = [];
        $tablename = $table[0];
        $indexes = (array)$table[1];
        $dropIndex = false;
        if (isset($table[2])) {
            $dropIndex = $table[2];
        }
        if ($indexNeeded) {
            if (count($indexes) < 1) {
                return [];
            } elseif (count($indexes) === 1) {
                $ending = sprintf(
                    'INDEX (`%s`)',
                    array_shift($indexes)
                );
            } else {
                $ending = sprintf(
                    'INDEX `%s` (`%s`)',
                    array_shift($indexes),
                    implode('`,`', $indexes)
                );
            }
        } else {
            $ending = sprintf(
                '(`%s`)',
                implode('`,`', $indexes)
            );
        }
        $queries[] = sprintf(
            'DROP TABLE IF EXISTS `%s`.`_%s`',
            $dbname,
            $tablename
        );
        $queries[] = sprintf(
            'CREATE TABLE `%s`.`_%s` LIKE `%s`.`%s`',
            $dbname,
            $tablename,
            $dbname,
            $tablename
        );
        $queries[] = sprintf(
            'ALTER TABLE `%s`.`_%s` ADD UNIQUE %s',
            $dbname,
            $tablename,
            $ending
        );
        $queries[] = sprintf(
            'INSERT IGNORE INTO `%s`.`_%s` %s',
            $dbname,
            $tablename,
            sprintf(
                'SELECT * FROM `%s`.`%s`',
                $dbname,
                $tablename
            )
        );
        $queries[] = sprintf(
            'DROP TABLE `%s`.`%s`',
            $dbname,
            $tablename
        );
        $queries[] = sprintf(
            'RENAME TABLE `%s`.`_%s` TO `%s`.`%s`',
            $dbname,
            $tablename,
            $dbname,
            $tablename
        );
        if ($dropIndex) {
            $queries[] = sprintf(
                'ALTER TABLE `%s`.`%s` DROP INDEX `%s`',
                $dbname,
                $tablename,
                $dropIndex
            );
        }
        return $queries;
    }
    /**
     * Export the db and present it as a file.
     *
     * @param string $backup_name The backup name to use.
     * @param bool   $remove_file Remove the backup when done.
     *
     * @return string The filename to export from.
     */
    public function exportdb(
        $backup_name = '',
        $remove_file = true
    ) {
        $orig_exec_time = ini_get('max_execution_time');
        set_time_limit(0);
        // A fixed path in /tmp was three bugs at once (GH-1410): the dump
        // holds every credential in the deployment and the default umask
        // made it world-readable for the duration; two concurrent exports
        // clobbered each other; and fopen() follows symlinks, so a
        // pre-planted symlink at a guessable name was a write-as-web-user
        // primitive. tempnam() creates the file 0600 and unpredictably
        // named, and Mysqldump's own fopen(...,'wb') truncates rather than
        // recreating it, so the mode survives.
        $file = tempnam(sys_get_temp_dir(), 'fog_backup_');
        if (false === $file) {
            throw new \Exception(_('Could not create tmp file.'));
        }
        chmod($file, 0600);
        if (!$backup_name) {
            $backup_name = sprintf(
                'fog_backup_%s.sql',
                self::formatTime('now', 'Ymd_His')
            );
        }
        $dump = new Mysqldump();
        $dump->start($file);
        if (!file_exists($file) || !is_readable($file)) {
            throw new \Exception(_('Could not read tmp file.'));
        }
        if ($remove_file) {
            while (ob_get_level()) {
                ob_end_clean();
            }
            $fh = fopen($file, 'rb');
            header('Content-Type: text/plain');
            header("Content-Disposition: attachment; filename=$backup_name");
            header('Cache-Control: private');
            while (feof($fh) === false) {
                echo fread($fh, 4096);
            }
            fclose($fh);
            ini_set('max_execution_time', $orig_exec_time);
            // No request_terminate_timeout restore: nothing here changes it,
            // it is a php-fpm pool directive rather than a runtime-settable
            // ini, and the line that restored it passed $orig_term_time --
            // a variable this method never captured.
            if (file_exists($file)) {
                unlink($file);
            }
            return;
        }
        set_time_limit($orig_exec_time);
        return $file;
    }
    /**
     * Import the db from a file.
     *
     * @param string $file The file to import from.
     *
     * @return bool|string True on success, error string on failure.
     */
    public function importdb($file)
    {
        $orig_exec_time = ini_get('max_execution_time');
        set_time_limit(0);

        if (false === ($fh = fopen($file, 'rb'))) {
            throw new \Exception(_('Error Opening DB File'));
        }

        $error = '';
        $tmpline = '';

        // Transaction + FK off (best-effort)
        try {
            self::$DB->query('SET FOREIGN_KEY_CHECKS=0');
            self::$DB->query('SET autocommit=0');
            self::$DB->query('START TRANSACTION');
        } catch (\Throwable $e) {
            // ignore
        }

        while (($line = fgets($fh)) !== false) {
            $trim = trim($line);

            // Skip plain comments/blank
            if ($trim === '' || substr($trim, 0, 2) === '--') {
                continue;
            }

            // Unwrap guarded mysqldump directives: /*!40101 SET ... */;
            if (preg_match('#^/\*![0-9]{3,}\s+(.*)\*/\s*;?$#s', $trim, $m)) {
                $tmpline .= rtrim($m[1], ';') . ';' . PHP_EOL;
            } else {
                $tmpline .= $line;
            }

            // End of statement?
            if (substr(rtrim($line), -1) !== ';') {
                continue;
            }

            $stmt = trim($tmpline);
            $tmpline = '';

            // Pre-drop on CREATE TABLE (so imports work over existing schemas)
            if (preg_match('/^CREATE\s+TABLE\s+`?([A-Za-z0-9_]+)`?/i', $stmt, $m)) {
                $drop = sprintf('DROP TABLE IF EXISTS `%s`', $m[1]);
                if (false !== self::$DB->query($drop)->error) {
                    $error .= sprintf(
                        "%s '<strong>%s': %s</strong><br/><br/>",
                        _('Error performing query'),
                        $drop,
                        \Initiator::e(strtok((string)self::$DB->error, "\n"))
                    );
                    break;
                }
            }

            // Chunk extended INSERTS safely
            if (preg_match('/^INSERT\s+INTO\s+`?([A-Za-z0-9_]+)`?.*?\sVALUES\s*(.+);\s*$/is', $stmt, $mm)) {
                $insertHead = substr($stmt, 0, stripos($stmt, 'VALUES'));
                $valuesPart = trim(substr($stmt, stripos($stmt, 'VALUES') + 6)); // includes the (...)… list, no trailing ';'

                // Build rows array using a state machine that respects quotes/escapes/paren depth.
                $rows = self::splitExtendedInsertRows($valuesPart);

                $batchSize = 200; // tune as you like
                $batch = [];
                foreach ($rows as $row) {
                    if ($row === '') {
                        continue;
                    }
                    $batch[] = $row;
                    if (count($batch) >= $batchSize) {
                        $sql = $insertHead . ' VALUES ' . implode(',', $batch) . ';';
                        if (false !== self::$DB->query($sql)->error) {
                            $error .= sprintf(
                                "%s '<strong>%s': %s</strong><br/><br/>",
                                _('Error performing query'),
                                \Initiator::e($insertHead . ' VALUES …'),
                                \Initiator::e(strtok((string)self::$DB->error, "\n"))
                            );
                            break 2;
                        }
                        $batch = [];
                    }
                }
                if (!$error && $batch) {
                    $sql = $insertHead . ' VALUES ' . implode(',', $batch) . ';';
                    if (false !== self::$DB->query($sql)->error) {
                        $error .= sprintf(
                            "%s '<strong>%s': %s</strong><br/><br/>",
                            _('Error performing query'),
                            \Initiator::e($insertHead . ' VALUES …'),
                            \Initiator::e(strtok((string)self::$DB->error, "\n"))
                        );
                    }
                }
            } else {
                if (false !== self::$DB->query($stmt)->error) {
                    $error .= sprintf(
                        "%s '<strong>%s': %s</strong><br/><br/>",
                        _('Error performing query'),
                        \Initiator::e($stmt),
                        \Initiator::e(strtok((string)self::$DB->error, "\n"))
                    );
                    break;
                }
            }
        }

        fclose($fh);
        set_time_limit($orig_exec_time);

        try {
            $end = self::$DB->query($error ? 'ROLLBACK' : 'COMMIT');
            // A refused COMMIT stored nothing since the last implicit one.
            if (!$error && false !== $end->error) {
                $error = sprintf(
                    "%s '<strong>%s': %s</strong><br/><br/>",
                    _('Error performing query'),
                    'COMMIT',
                    \Initiator::e(strtok((string)$end->error, "\n"))
                );
            }
        } catch (\Throwable $e) { /* ignore */
        }
        try {
            self::$DB->query('SET FOREIGN_KEY_CHECKS=1');
            self::$DB->query('SET autocommit=1');
        } catch (\Throwable $e) { /* ignore */
        }

        return $error ?: true;
    }
    /**
     * Split a VALUES blob like:  (..),(..),(..)
     * into an array of row chunks preserving inner commas/parentheses/quotes.
     */
    private static function splitExtendedInsertRows(string $valuesPart): array
    {
        $valuesPart = rtrim(trim($valuesPart), ';');
        // Ensure the overall thing starts with '(' and treat commas at depth 0 as separators.
        $rows = [];
        $buf = '';
        $inQuote = false;
        $q = '';
        $esc = false;
        $depth = 0;
        $len = strlen($valuesPart);

        for ($i = 0; $i < $len; $i++) {
            $ch = $valuesPart[$i];

            if ($esc) {
                $buf .= $ch;
                $esc = false;
                continue;
            }
            if ($ch === '\\') {
                $buf .= $ch;
                $esc = true;
                continue;
            }

            if ($inQuote) {
                if ($ch === $q) {
                    $inQuote = false;
                }
                $buf .= $ch;
                continue;
            }
            if ($ch === "'" || $ch === '"') {
                $inQuote = true;
                $q = $ch;
                $buf .= $ch;
                continue;
            }

            if ($ch === '(') {
                $depth++;
                $buf .= $ch;
                continue;
            }
            if ($ch === ')') {
                $depth--;
                $buf .= $ch;
                continue;
            }

            // Split on commas only when not inside quotes and depth == 0
            if ($ch === ',' && $depth === 0) {
                $row = trim($buf);
                if ($row !== '') {
                    $rows[] = $row;
                }
                $buf = '';
                continue;
            }

            $buf .= $ch;
        }

        $row = trim($buf);
        if ($row !== '') {
            $rows[] = $row;
        }

        // Normalize: ensure each row retains its surrounding parentheses
        $rows = array_map(function ($r) {
            $r = trim($r);
            if ($r[0] !== '(') {
                $r = '(' . $r;
            }
            if ($r[strlen($r) - 1] !== ')') {
                $r .= ')';
            }
            return $r;
        }, $rows);

        return $rows;
    }
    /**
     * SQL create database syntax.
     *
     * @param string $name   What are we calling it?
     * @param bool   $exists If not exists?
     *
     * @return string
     */
    public static function createDatabase(
        $name,
        $exists
    ) {
        if (!is_bool($exists)) {
            throw new \Exception(_('Exists item must be boolean'));
        }
        $string = sprintf(
            'CREATE DATABASE %s`%s`',
            (
                false == $exists ?
                ' IF NOT EXISTS' :
                ''
            ),
            $name
        );
        return $string;
    }
    /**
     * Renders a caller's default as an SQL literal.
     *
     * GH-1245. What callers pass is a VALUE, not SQL -- a literal like '0' or
     * '0000-00-00 00:00:00'. The one exception is CURRENT_TIMESTAMP, which is
     * an expression and must go in bare. Emitting them all raw puts an
     * unquoted 0 against an ENUM -- where 0 is an INDEX, and index 0 is the
     * error value -- and an unquoted zero date against a TIMESTAMP. The
     * server refuses both, so a plugin's CREATE TABLE would die on itself.
     *
     * It never showed because the truthiness test in createTable() dropped
     * every '0' before it could reach the server. Fixing that test is what
     * makes these visible; they were wrong the whole time.
     *
     * Quoting is skipped for a value that is already quoted, for a
     * parenthesised expression -- which is how MySQL 8.0.13+ requires a
     * TEXT/BLOB default to be written -- and for the small set of bare SQL
     * expressions FOG actually uses.
     *
     * @param string $value the default as the caller wrote it
     *
     * @return string
     */
    public static function defaultLiteral($value)
    {
        $value = (string)$value;
        $trim = trim($value);
        if (preg_match("/^'.*'$/s", $trim)
            || preg_match('/^\(.*\)$/s', $trim)
            || preg_match(
                '/^(CURRENT_TIMESTAMP(\(\))?|NOW\(\)|NULL)$/i',
                $trim
            )
        ) {
            return $value;
        }

        return sprintf("'%s'", str_replace("'", "''", $value));
    }
    /**
     * The DEFAULT an optional NOT NULL column of this type should carry.
     *
     * GH-1245. A column declared NOT NULL with no DEFAULT is only mandatory
     * if something enforces it, and for nine years nothing did: PDODB cleared
     * sql_mode on every connection, so the server downgraded the error to a
     * warning and substituted an implicit zero. What is returned here IS that
     * implicit zero, written down -- the same rule schema step 348 applies to
     * an existing install and FOGBase::emptyValueFor() applies to a write. So
     * a table a plugin creates and a table the step migrated end up saying
     * the same thing, which is the point: two installs of the same FOG should
     * not have two different schemas.
     *
     * The type vocabulary here is deliberately NOT step 348's. The step reads
     * COLUMN_TYPE, where an integer is always 'int(11)' or 'bigint(20)';
     * these types are hand-written by the caller, and the plugins say
     * 'INTEGER' far more often than anything else, plus BOOLEAN and
     * TIMESTAMP. A rule copied across without widening it silently gives
     * every integer column a default of '' -- so the two are not identical on
     * purpose.
     *
     * @param string $type the column type, as handed to createTable()
     *
     * @return string|null the SQL literal, or null if this server cannot
     *                     carry a default for this type at all
     */
    public static function emptyDefaultFor($type)
    {
        $type = trim((string)$type);
        $lob = (bool)preg_match(
            '/^(tiny|medium|long)?(text|blob)\b/i',
            $type
        );
        if ($lob) {
            // MySQL could not attach a DEFAULT to a TEXT or BLOB column
            // until 8.0.13 and still requires it parenthesised as an
            // expression; MariaDB has taken the plain literal since 10.2.1.
            // Below that there is nothing to do and nothing broken by
            // skipping: save() writes the column explicitly and
            // insertBatch() backfills it.
            static $lobStyle = null;
            if (null === $lobStyle) {
                $version = (string)self::$DB
                    ->query('SELECT VERSION() AS `v`')
                    ->fetch()
                    ->get('v');
                if (false !== stripos($version, 'mariadb')) {
                    $lobStyle = 'literal';
                } else {
                    preg_match('/^(\d+)\.(\d+)\.(\d+)/', $version, $m);
                    $lobStyle = count($m) === 4
                        && (int)$m[1] * 10000
                            + (int)$m[2] * 100
                            + (int)$m[3] >= 80013
                        ? 'expression'
                        : 'none';
                }
            }
            if ($lobStyle === 'none') {
                return null;
            }

            return $lobStyle === 'expression' ? "('')" : "''";
        }
        if (preg_match('/^(datetime|timestamp)\b/i', $type)) {
            return 'current_timestamp()';
        }
        if (preg_match('/^(tiny|small|medium|big)?int(eger)?\b/i', $type)
            || preg_match('/^bool(ean)?\b/i', $type)
        ) {
            return '0';
        }
        if (preg_match("/^(enum|set)\\s*\\(\\s*'((?:[^']|'')*)'/i", $type, $member)) {
            return "'" . $member[2] . "'";
        }

        return "''";
    }
    /**
     * Converts enum('0','1') columns to tinyint(1), preserving every value.
     *
     * ADR 0028. FOG spelled its two-state columns enum('0','1') for years,
     * which put a trap in every one of them: an integer written to an ENUM is
     * a member INDEX, not a value, so 1 selects the member '0' -- FALSE --
     * and 0 is the error value STRICT_TRANS_TABLES refuses. tinyint(1) has no
     * such trap. Core converts its columns in schema step 368; each bundled
     * plugin converts its own from its own schema() (ADR 0009), and calls
     * this so there is one implementation of the conversion rather than four.
     *
     * 🔴 THREE STATEMENTS, NOT ONE, AND THAT IS NOT OPTIONAL. A direct
     * `ALTER TABLE t MODIFY c TINYINT(1)` converts an ENUM BY INDEX. Measured
     * on MariaDB 11.8:
     *
     *     before:  '0'  '1'  '0'  '1'
     *     after:    1    2    1    2
     *
     * Every false becomes 1 and every true becomes 2 -- both truthy, no
     * error, nothing logged, on every upgrading server. VARCHAR(1) first
     * converts by LABEL; the second ALTER then converts the resulting
     * '0'/'1' strings by VALUE, which is the wanted mapping. The UPDATE
     * between the two is not cosmetic either: a row still holding the ENUM
     * error value from before GH-1245 arrives at the varchar stage as '',
     * which tinyint refuses, so without it the upgrade fails hard on exactly
     * the databases that most need repairing.
     *
     * Nullability and default are read from the catalog and carried across
     * rather than assumed -- LDAPServers.lsAllowAPI is nullable and
     * lsUseGroupMatch has no default at all, and rewriting either would be a
     * behavior change smuggled in by a type change.
     *
     * Re-running is a read: a column that is not still exactly
     * enum('0','1') is skipped, so a converted column is left alone and so is
     * one an admin has changed to something else.
     *
     * @param array $map table name => list of column names.
     *
     * @return bool|string true, or the first refused statement's error,
     *                     which is what a schema step returns to fail
     */
    public static function enumToTinyint(array $map)
    {
        foreach ($map as $table => $columns) {
            $rows = self::$DB->query(
                "SELECT `COLUMN_NAME` AS `c`, `COLUMN_TYPE` AS `ty`, "
                . "`COLUMN_DEFAULT` AS `d`, `IS_NULLABLE` AS `n` "
                . "FROM `information_schema`.`COLUMNS` "
                . "WHERE `TABLE_SCHEMA` = DATABASE() "
                . "AND LOWER(`TABLE_NAME`) = :table",
                [],
                [':table' => strtolower($table)]
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();

            $want = array_map('strtolower', (array) $columns);
            foreach ((array) $rows as $row) {
                if (!isset($row['c'], $row['ty'])
                    || !in_array(strtolower($row['c']), $want, true)
                ) {
                    continue;
                }
                if (!preg_match("/^enum\\('0','1'\\)$/i", trim($row['ty']))) {
                    continue;
                }

                $nullable = isset($row['n'])
                    && 0 === strcasecmp((string) $row['n'], 'YES');
                // MariaDB reports a string default quoted ('1') and reports
                // "no default" as SQL NULL; MySQL 8 reports the member
                // unquoted. Trimming the quotes normalizes both.
                $raw = $row['d'];
                $hasDefault = null !== $raw
                    && 0 !== strcasecmp((string) $raw, 'NULL');
                $default = ('1' === trim((string) $raw, "'")) ? '1' : '0';

                $null = $nullable ? 'NULL' : 'NOT NULL';
                if (!$hasDefault && $nullable) {
                    $strTail = $null . ' DEFAULT NULL';
                    $intTail = $null . ' DEFAULT NULL';
                } elseif (!$hasDefault) {
                    $strTail = $null;
                    $intTail = $null;
                } else {
                    $strTail = $null . " DEFAULT '" . $default . "'";
                    $intTail = $null . ' DEFAULT ' . $default;
                }

                $steps = [
                    sprintf(
                        'ALTER TABLE `%s` MODIFY COLUMN `%s` VARCHAR(1) %s',
                        $table,
                        $row['c'],
                        $strTail
                    ),
                    sprintf(
                        'UPDATE `%s` SET `%s` = \'0\' '
                        . "WHERE `%s` IS NOT NULL AND `%s` NOT IN ('0', '1')",
                        $table,
                        $row['c'],
                        $row['c'],
                        $row['c']
                    ),
                    sprintf(
                        'ALTER TABLE `%s` MODIFY COLUMN `%s` TINYINT(1) %s',
                        $table,
                        $row['c'],
                        $intTail
                    )
                ];
                // A schema step that returns a string has failed, and the
                // updater stops there. Returning true after a refused ALTER
                // recorded the step as applied with the column half-converted.
                foreach ($steps as $sql) {
                    if (false !== self::$DB->query($sql)->error) {
                        return sprintf(
                            '%s.%s: %s',
                            $table,
                            $row['c'],
                            strtok((string)self::$DB->error, "\n")
                        );
                    }
                }
            }
        }

        return true;
    }
    /**
     * SQL create table syntax
     *
     * @param string $name    What are we calling the table?
     * @param bool   $exists  If not exists?
     * @param array  $fields  The fields and names.
     * @param array  $types   The types for the fields.
     * @param array  $nulls   Which fields to have null or not.
     * @param array  $default Default values for field(s).
     * @param array  $unique  The unique fields.
     * @param string $engine  The db engine for the table.
     * @param string $charset The charset to use for the table.
     * @param string $prime   The primary field, if one.
     * @param string $autoin  The auto increment field.
     *
     * @throws Exception
     * @return string
     */
    public static function createTable(
        $name,
        $exists,
        $fields,
        $types,
        $nulls,
        $default,
        $unique,
        $engine = 'InnoDB',
        $charset = 'utf8',
        $prime = '',
        $autoin = ''
    ) {
        if (empty($name)) {
            throw new \Exception(_('Must have a name to create the table'));
        }
        $fieldCount = count($fields);
        $typeCount = count($types);
        if ($fieldCount !== $typeCount) {
            throw new \Exception(_('Fields and types must have equal count'));
        }
        if (empty($engine)) {
            $engine = 'InnoDB';
        }
        if (empty($charset)) {
            $charset = 'utf8';
        }
        $sql = sprintf(
            'CREATE TABLE%s `%s` (',
            (
                $exists ?
                ' IF NOT EXISTS' :
                ''
            ),
            $name
        );
        foreach ((array)$fields as $i => &$field) {
            $sql .= sprintf(
                '`%s` %s%s%s%s,',
                $field,
                $types[$i],
                (
                    $nulls[$i] === false ?
                    ' NOT NULL' :
                    ''
                ),
                (
                    // Truthiness dropped a DEFAULT of '0' on the floor: '0'
                    // is falsey in PHP, so a caller asking for DEFAULT '0'
                    // -- an enum's first member, a boolean-ish flag -- got a
                    // bare NOT NULL column instead. That is GH-1245's defect
                    // inflicted by the builder itself.
                    isset($default[$i])
                    && false !== $default[$i]
                    && null !== $default[$i]
                    && '' !== $default[$i] ?
                    sprintf(
                        ' DEFAULT %s',
                        self::defaultLiteral($default[$i])
                    ) :
                    ''
                ),
                (
                    $field === $autoin ?
                    ' AUTO_INCREMENT' :
                    ''
                )
            );
            unset($field);
        }
        if ($prime) {
            $sql .= sprintf(
                'PRIMARY KEY (`%s`)',
                $prime
            );
        }
        foreach ((array)$unique as $i => &$uniq) {
            if (!$uniq) {
                continue;
            }
            if (is_array($uniq)) {
                $uniq = implode('`,`', $uniq);
            }
            $sql .= sprintf(
                ',UNIQUE INDEX `index%d` (`%s`)',
                $i,
                $uniq
            );
            unset($uniq);
        }
        $sql .= ') ';
        $sql .= sprintf(
            'ENGINE=%s',
            $engine
        );
        if ($autoin) {
            $sql .= ' AUTO_INCREMENT=1';
        }
        $sql .= ' DEFAULT ';
        $sql .= sprintf(
            'CHARSET=%s',
            $charset
        );
        $sql .= ' ROW_FORMAT=DYNAMIC';
        return $sql;
    }
    /**
     * Applies an ordered, append-only list of schema update steps,
     * starting after the already-applied count.
     *
     * Mirrors the core Schema Updater's idempotent runner: "already
     * exists / does not exist" style errors are tolerated so additive
     * steps (CREATE TABLE IF NOT EXISTS, ALTER TABLE ... ADD COLUMN,
     * INSERT IGNORE, ...) are safe to re-run. This is what makes a
     * re-run/upgrade non-destructive: nothing here drops data.
     *
     * Each step is either a SQL string or a callable. A callable should
     * return true on success or an error string on failure.
     *
     * @param array $steps   Ordered steps (SQL string or callable).
     * @param int   $applied Number of steps already applied.
     *
     * @return array ['applied' => int, 'error' => string|null]
     */
    public static function applyUpdates($steps, $applied = 0)
    {
        $steps = (array)$steps;
        $applied = (int)$applied;
        $total = count($steps);
        if ($total <= $applied) {
            return ['applied' => $applied, 'error' => null];
        }
        $skiperrs = [
            1050, // Table already exists
            1054, // Unknown column
            1060, // Duplicate column name
            1061, // Duplicate key name
            1062, // Duplicate entry
            1091, // Can't DROP; does not exist
        ];
        $items = array_slice($steps, $applied, null, true);
        foreach ($items as $index => $step) {
            if (!$step) {
                $applied = $index + 1;
                continue;
            }
            if (is_callable($step)) {
                $result = $step();
                if (is_string($result)) {
                    return ['applied' => $applied, 'error' => $result];
                }
            } elseif (false !== self::$DB->query($step)->error) {
                $err = self::$DB->errorCode;
                if (!in_array($err, $skiperrs)) {
                    return [
                        'applied' => $applied,
                        'error' => self::$DB->error
                    ];
                }
            }
            $applied = $index + 1;
        }
        return ['applied' => $applied, 'error' => null];
    }
    /**
     * The sql to drop the table passed.
     *
     * @param string $name The table name to drop.
     *
     * @return string
     */
    public static function dropTable($name)
    {
        if (empty($name)) {
            throw new \Exception(_('Need the table name to drop'));
        }
        return sprintf(
            'DROP TABLE IF EXISTS `%s`',
            $name
        );
    }
    /**
     * Rows this release requires to exist, seeded by identity rather than
     * by array position.
     *
     * The row-data counterpart to SchemaReconciler, and it exists for the
     * same reason -- an indexed step only ever runs for installs sitting
     * below it. vValue is a COUNT of applied elements, so a database whose
     * count already exceeds the array length is permanently "up to date"
     * and will never run another indexed step, whatever FOG_SCHEMA says. A
     * 1.5 count carried across an upgrade does exactly that, and so does a
     * value set by hand to get past a version check. Those installs are
     * structurally repaired by the reconciler and were, until this, left
     * missing any row a later step was supposed to insert.
     *
     * SchemaReconciler cannot cover it: it is declared strictly additive
     * and explicitly never touches row data, which is what makes a stale
     * manifest harmless there. This is the narrow, explicit exception --
     * rows keyed by a natural identity, inserted only when absent, never
     * updated and never deleted. An entry that is already present is left
     * exactly as the administrator has it.
     *
     * Seeded WITHOUT a primary key value. pxeMenu.pxeID is auto_increment
     * and the table is user-writable, so hardcoding "the next free id" is
     * only correct on a pristine install -- see IpxeBootMenu::_menuOpt(), which
     * matches these rows by name for the same reason.
     *
     * @return array Table => ['key' => identity column, 'rows' => name => cols]
     */
    private static function _requiredRows()
    {
        // name => column => value. Identity is the name.
        //
        // Every NOT NULL column without a default has to be listed, including
        // pxeHotKeyEnable and pxeKeySequence -- both added by later ALTERs
        // (see commons/schema.php) and so absent from the original CREATE
        // TABLE. The seeding steps that came before could omit them because
        // INSERT IGNORE downgrades error 1364 ("field doesn't have a default
        // value") to a warning and substitutes an implicit default; a plain
        // INSERT does not, and fails outright. Matching the values every
        // existing row already carries: hotkeys off, empty sequence.
        return [
            'pxeMenu' => [
                'key' => 'pxeName',
                'rows' => [
                    'fog.enrollsecureboot' => [
                        'pxeDesc' => 'Enroll Secure Boot Key (MOK attended setup)',
                        'pxeParams' => '',
                        'pxeDefault' => 0,
                        'pxeRegOnly' => 2,
                        'pxeArgs' => null,
                        'pxeHotKeyEnable' => '0',
                        'pxeKeySequence' => '',
                    ],
                    'fog.enrollsecurebootunattended' => [
                        'pxeDesc' => 'Enroll Secure Boot Key (Unattended - '
                            . 'secure boot in setup mode required)',
                        'pxeParams' => '',
                        'pxeDefault' => 0,
                        'pxeRegOnly' => 2,
                        'pxeArgs' => 'mode=enrollsb',
                        'pxeHotKeyEnable' => '0',
                        'pxeKeySequence' => '',
                    ],
                ],
            ],
            // Settings 1.6 still reads, inserted by steps at indexes 1.5 had
            // already used. A fully patched 1.5.10 arrives at vValue 288, so
            // the updater never ran them and the rows never existed. The code
            // falls back to a default, but the setting is missing from FOG
            // Settings, so it cannot be changed. Forum 18303: an sshd on a
            // non-standard port needed a hand-written INSERT for FOG_SSH_PORT.
            // Values copy the step that inserts each row on a fresh install,
            // except FOG_ENABLE_SHOW_PASSWORDS: those servers have run with it
            // absent, which reads as off, so it is seeded off. Seeding the
            // fresh default of 1 would switch the reveal on with no one asking.
            'globalSettings' => [
                'key' => 'settingKey',
                'rows' => [
                    'FOG_USER_VALIDPASSHELPMSG' => [
                        'settingDesc' => 'This is just a simple text '
                            . 'describing the user password requirements. '
                            . 'Default: Must be at least 4 characters.',
                        'settingValue' => 'Must be at least 4 characters.',
                        'settingCategory' => 'User Management',
                    ],
                    'FOG_ENABLE_SHOW_PASSWORDS' => [
                        'settingDesc' => 'Allow Admins the possibility of '
                            . 'allowing the password fields to be displayed '
                            . 'in plain text. Values are 0 or 1, Default is 1.',
                        'settingValue' => '0',
                        'settingCategory' => 'General Settings',
                    ],
                    'FOG_USER_VALIDPASSCHARS' => [
                        'settingDesc' => 'This is the regex pattern to match '
                            . 'for valid passwords. Default: (?=.*){4,}',
                        'settingValue' => '(?=.*){4,}',
                        'settingCategory' => 'User Management',
                    ],
                    'FOG_LOG_INFO' => [
                        'settingDesc' => 'Turn logging on for Informational '
                            . 'messages. (Defaults to off)',
                        'settingValue' => '0',
                        'settingCategory' => 'Logging Settings',
                    ],
                    'FOG_LOG_DEBUG' => [
                        'settingDesc' => 'Turn logging on for Debug messages. '
                            . '(Defaults to off)',
                        'settingValue' => '0',
                        'settingCategory' => 'Logging Settings',
                    ],
                    'FOG_LOG_ERROR' => [
                        'settingDesc' => 'Turn logging on for Errors messages. '
                            . '(Defaults to off)',
                        'settingValue' => '0',
                        'settingCategory' => 'Logging Settings',
                    ],
                    'FOG_SSH_PORT' => [
                        'settingDesc' => 'What port for SSH into the FOG '
                            . 'Server. (Defaults to 22)',
                        'settingValue' => '22',
                        'settingCategory' => 'General Settings',
                    ],
                ],
            ],
        ];
    }
    /**
     * Is any required row missing?
     *
     * Exists so SchemaUpdaterPage can tell "up to date" apart from "nothing
     * INDEXED left to do, but rows are still missing".
     *
     * That distinction is load-bearing. The updater page redirects away
     * whenever vValue >= FOG_SCHEMA, and the installer's own deploy POSTs to
     * that same page -- so on a database sitting at or above the constant,
     * seedRequiredRows() could never be reached, which is precisely the state
     * it was written to repair. Found by deleting a seeded row on a server at
     * vValue == FOG_SCHEMA and watching the updater redirect instead of
     * restoring it.
     *
     * Costs one COUNT per required row, and only on the schema page -- never
     * on a normal request, which is why the equivalent gate in
     * DatabaseManager::init() is deliberately left alone.
     *
     * @return bool True when at least one required row is absent.
     */
    public static function requiredRowsMissing()
    {
        foreach (self::_requiredRows() as $table => $spec) {
            foreach ((array)$spec['rows'] as $name => $values) {
                $sql = sprintf(
                    'SELECT COUNT(*) AS `cnt` FROM `%s` WHERE `%s` = %s',
                    $table,
                    $spec['key'],
                    self::$DB->escape($name)
                );
                $res = self::$DB->query($sql);
                if (false !== $res->error) {
                    // Unreadable means unknown. Saying "missing" would strand
                    // an admin on the updater page for a probe that cannot run.
                    continue;
                }
                $row = $res->fetch(\PDO::FETCH_ASSOC)->get();
                if (is_array($row) && isset($row['cnt']) && (int)$row['cnt'] < 1) {
                    return true;
                }
            }
        }
        return false;
    }
    /**
     * Inserts any required row that is absent. See _requiredRows().
     *
     * @return int|string Rows inserted, or an error string on failure.
     */
    public static function seedRequiredRows()
    {
        $required = self::_requiredRows();
        $inserted = 0;
        foreach ($required as $table => $spec) {
            foreach ((array)$spec['rows'] as $name => $values) {
                $sql = sprintf(
                    'SELECT COUNT(*) AS `cnt` FROM `%s` WHERE `%s` = %s',
                    $table,
                    $spec['key'],
                    self::$DB->escape($name)
                );
                $res = self::$DB->query($sql);
                if (false !== $res->error) {
                    // The updater writes this to its error log; without
                    // PDODB's debug tail, which prints the
                    // statement's bound values.
                    return self::stripQueryDebug($res->error);
                }
                $row = $res->fetch(\PDO::FETCH_ASSOC)->get();
                // Unreadable count is not "absent" -- inserting on a failed
                // probe is how you end up with duplicates. Skip instead.
                if (!is_array($row) || !isset($row['cnt'])) {
                    continue;
                }
                if ((int)$row['cnt'] > 0) {
                    continue;
                }
                $cols = array_merge([$spec['key']], array_keys($values));
                $vals = array_merge([$name], array_values($values));
                $sql = sprintf(
                    'INSERT INTO `%s` (`%s`) VALUES (%s)',
                    $table,
                    implode('`,`', $cols),
                    implode(
                        ',',
                        array_map(
                            function ($v) {
                                return null === $v
                                    ? 'NULL'
                                    : self::$DB->escape($v);
                            },
                            $vals
                        )
                    )
                );
                $res = self::$DB->query($sql);
                if (false !== $res->error) {
                    // Same as the probe above.
                    return self::stripQueryDebug($res->error);
                }
                ++$inserted;
            }
        }
        return $inserted;
    }
    /**
     * The sha256 of the source text of each section of commons/schema.php.
     *
     * Pure: it reads text, never runs it. A comment of the form "// N" on
     * its own starts section N. Every token up to the next such label
     * belongs to section N. Comments and whitespace are dropped, so a
     * reformat does not change a hash. A label that appears twice adds to
     * the same section. Tokens before the first label are ignored.
     * The hash is of the code as written, so no uniqid(), host, password or
     * setting can change it.
     *
     * The keys are labels, not array indexes. In the early file the labels
     * have gaps and repeats, and one foreach writes many elements. From
     * step 284 on, label N is step N. tests/schema-gate.test.php pins the
     * highest label to the step count and to FOG_SCHEMA.
     *
     * @param string $source The PHP source of commons/schema.php.
     *
     * @return array Label (int) => 64 lowercase hex characters, by label.
     */
    public static function sectionHashes(string $source): array
    {
        $texts = [];
        $label = null;
        foreach (token_get_all($source) as $token) {
            if (!is_array($token)) {
                if (null !== $label) {
                    $texts[$label] .= $token;
                }
                continue;
            }
            if (T_COMMENT === $token[0]
                && preg_match('/^\/\/ ([0-9]+)$/', trim($token[1]), $m)
            ) {
                $label = (int)$m[1];
                if (!isset($texts[$label])) {
                    $texts[$label] = '';
                }
                continue;
            }
            if (null === $label
                || in_array(
                    $token[0],
                    [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE],
                    true
                )
            ) {
                continue;
            }
            $texts[$label] .= $token[1];
        }
        $hashes = [];
        foreach ($texts as $label => $text) {
            $hashes[$label] = hash('sha256', $text);
        }
        ksort($hashes);
        return $hashes;
    }
    /**
     * The section hashes of the commons/schema.php this code holds.
     *
     * The file is read as text, from the path the updater includes.
     *
     * @return array See sectionHashes(). Empty when the file is unreadable.
     */
    public static function schemaFileHashes(): array
    {
        $source = @file_get_contents(
            sprintf('%s%scommons%sschema.php', BASEPATH, DS, DS)
        );
        return false === $source ? [] : self::sectionHashes($source);
    }
    /**
     * Compare the stored step hashes with the current ones.
     *
     * A label is "changed" when both lists hold it and the hashes differ.
     * A label is "ahead" when the database holds a label above the number
     * of steps in this code.
     *
     * @param array $stored  Label => hash, from the database.
     * @param array $current Label => hash, from sectionHashes().
     * @param int   $count   The number of steps in this code.
     *
     * @return array ['changed' => [label, ...], 'ahead' => [label, ...]]
     */
    public static function stepMismatches(
        array $stored,
        array $current,
        int $count
    ): array {
        $changed = [];
        $ahead = [];
        foreach ($stored as $step => $hash) {
            $step = (int)$step;
            if ($step > $count) {
                $ahead[] = $step;
            } elseif (isset($current[$step]) && $current[$step] !== $hash) {
                $changed[] = $step;
            }
        }
        sort($changed);
        sort($ahead);
        return ['changed' => $changed, 'ahead' => $ahead];
    }
    /**
     * The machine-readable result of a check, for the installer.
     *
     * It is not translated. The installer reads it and writes its own text.
     *
     * @param array $mismatches The result of stepMismatches().
     * @param int   $count      The number of steps in this code.
     *
     * @return string Empty when clean, else
     *                "FOG_SCHEMA_STEPS changed=1,2 ahead=3 count=495".
     */
    public static function stepCheckLine(array $mismatches, int $count): string
    {
        $changed = (array)($mismatches['changed'] ?? []);
        $ahead = (array)($mismatches['ahead'] ?? []);
        if (!$changed && !$ahead) {
            return '';
        }
        return sprintf(
            'FOG_SCHEMA_STEPS changed=%s ahead=%s count=%d',
            implode(',', $changed),
            implode(',', $ahead),
            $count
        );
    }
    /**
     * Read the stored step hashes.
     *
     * An empty array is the answer when the table does not exist yet,
     * which is every database before schema step 495, and on any error.
     *
     * @return array Step number => hash.
     */
    public static function storedSteps(): array
    {
        $res = self::$DB->query('SELECT `ssStep`,`ssHash` FROM `schemaSteps`');
        if (false !== $res->error) {
            return [];
        }
        $stored = [];
        $rows = $res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        foreach ((array)$rows as $row) {
            if (is_array($row) && isset($row['ssStep'], $row['ssHash'])) {
                $stored[(int)$row['ssStep']] = (string)$row['ssHash'];
            }
        }
        return $stored;
    }
    /**
     * Store the hash of each step given.
     *
     * A row that exists is overwritten. A step that the updater reported as
     * changed is stored again with its current hash, so it is reported once.
     * A hash that is not 64 lowercase hex characters is skipped.
     *
     * @param array $hashes Step number => hash.
     *
     * @return bool False on a database error.
     */
    public static function recordSteps(array $hashes): bool
    {
        $values = [];
        foreach ($hashes as $step => $hash) {
            if (!is_string($hash) || !preg_match('/^[0-9a-f]{64}$/', $hash)) {
                continue;
            }
            $values[] = sprintf("(%d,'%s')", (int)$step, $hash);
        }
        if (!$values) {
            return true;
        }
        $res = self::$DB->query(
            'INSERT INTO `schemaSteps` (`ssStep`,`ssHash`) VALUES '
            . implode(',', $values)
            . ' ON DUPLICATE KEY UPDATE `ssHash`=VALUES(`ssHash`),'
            . '`ssAppliedAt`=current_timestamp()'
        );
        return false === $res->error;
    }
    /**
     * One warning line for each mismatched step.
     *
     * The lines are translated, for the GUI and the logs. The installer
     * reads stepCheckLine() instead.
     *
     * @param array $mismatches The result of stepMismatches().
     * @param int   $count      The number of steps in this code.
     *
     * @return array The lines.
     */
    public static function stepWarnings(array $mismatches, int $count): array
    {
        $lines = [];
        foreach ((array)($mismatches['changed'] ?? []) as $step) {
            $lines[] = sprintf(
                _(
                    'Schema step %d in this database was applied '
                    . 'from different code than step %d here. A data, index '
                    . 'or type change in it may be missing.'
                ),
                $step,
                $step
            );
        }
        foreach ((array)($mismatches['ahead'] ?? []) as $step) {
            $lines[] = sprintf(
                _(
                    'Schema step %d is recorded in this database, '
                    . 'but this code has only %d steps. The database ran '
                    . 'newer or unmerged code.'
                ),
                $step,
                $count
            );
        }
        return $lines;
    }
    /**
     * The shape of a named step ID: lowercase letters and digits, single
     * hyphens between them, a letter first.
     *
     * @var string
     */
    const NAMED_ID_PATTERN = '/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/';
    /**
     * The longest named step ID. The ledger column is varchar(64).
     *
     * @var int
     */
    const NAMED_ID_MAX = 64;
    /**
     * The ledger of named steps: one row for each ID a database has run.
     *
     * snsID is utf8mb3_bin so two IDs never compare equal by case. The
     * updater runs this before it reads the table.
     *
     * @var string
     */
    const NAMED_LEDGER_DDL = "CREATE TABLE IF NOT EXISTS `schemaNamedSteps` ( "
        . "`snsID` varchar(64) CHARACTER SET utf8mb3 COLLATE utf8mb3_bin NOT NULL, "
        . "`snsFogVersion` varchar(32) NOT NULL DEFAULT '', "
        . "`snsAppliedAt` datetime NOT NULL DEFAULT current_timestamp(), "
        . "PRIMARY KEY (`snsID`) "
        . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC";
    /**
     * The named steps file to read. Null reads commons/schema-named.php.
     * A test points it at a fixture.
     *
     * @var string|null
     */
    public static $namedFile = null;
    /**
     * The path of the named steps file in use.
     *
     * @return string
     */
    public static function namedFilePath(): string
    {
        return null !== self::$namedFile
            ? self::$namedFile
            : sprintf('%s%scommons%sschema-named.php', BASEPATH, DS, DS);
    }
    /**
     * Load the named steps file.
     *
     * @return array ['data' => mixed, 'error' => string|null]
     */
    private static function _loadNamedFile(): array
    {
        $file = self::namedFilePath();
        if (!is_readable($file)) {
            return ['data' => null, 'error' => sprintf(_('cannot read %s'), $file)];
        }
        try {
            $data = (static function ($file) {
                return include $file;
            })($file);
        } catch (\Throwable $e) {
            return ['data' => null, 'error' => $e->getMessage()];
        }
        // The steps directory (#3193) follows the frozen file. The checks
        // below then read one list, so a duplicate across the two, or a
        // requires that names a later step, is refused as before.
        if (is_array($data) && is_array($data['steps'] ?? null)) {
            $dir = self::_loadNamedDir();
            if (null !== $dir['error']) {
                return ['data' => null, 'error' => $dir['error']];
            }
            // No array_values(): a keyed steps array must stay keyed, so
            // namedFileProblems() still refuses it. array_merge() keeps a
            // string key and renumbers a list.
            $data['steps'] = array_merge($data['steps'], $dir['steps']);
        }
        return ['data' => $data, 'error' => null];
    }
    /**
     * The directory of named steps, one file per step (#3193).
     *
     * commons/schema-named.php is frozen. A new step is the file
     * commons/schema-named/<id>.php, which returns one step array. Two
     * branches that each add a step then add two files, and git merges them
     * without a conflict. It sits beside the frozen file, so a test that
     * points $namedFile at a fixture gets that fixture's directory.
     *
     * @return string
     */
    public static function namedDirPath(): string
    {
        return dirname(self::namedFilePath()) . DS . 'schema-named';
    }
    /**
     * Load the steps directory, in run order.
     *
     * Files are read in name order. A step runs after every step it
     * requires, so a step whose requires are not loaded yet waits for them;
     * name order breaks every tie. A requires that never loads is left for
     * namedFileProblems() to name. The file name must be the step's ID, so
     * one directory cannot hold one ID twice.
     *
     * @return array ['steps' => array, 'error' => string|null]
     */
    private static function _loadNamedDir(): array
    {
        $dir = self::namedDirPath();
        $files = is_dir($dir) ? (glob($dir . DS . '*.php') ?: []) : [];
        sort($files, SORT_STRING);
        $pending = [];
        foreach ($files as $file) {
            try {
                $step = (static function ($file) {
                    return include $file;
                })($file);
            } catch (\Throwable $e) {
                return ['steps' => [], 'error' => $e->getMessage()];
            }
            $name = basename($file, '.php');
            if (!is_array($step) || ($step['id'] ?? null) !== $name) {
                return [
                    'steps' => [],
                    'error' => sprintf(
                        'schema-named/%s.php does not return a step with the ID %s',
                        $name,
                        $name
                    ),
                ];
            }
            $pending[$name] = $step;
        }
        $steps = [];
        while ($pending) {
            $ready = null;
            foreach ($pending as $name => $step) {
                $needs = is_array($step['requires'] ?? null)
                    ? $step['requires']
                    : [];
                $waiting = false;
                foreach ($needs as $need) {
                    // A requires that is not a string is left for
                    // namedFileProblems() to name, as in the frozen file.
                    if (is_string($need) && isset($pending[$need])) {
                        $waiting = true;
                        break;
                    }
                }
                if (!$waiting) {
                    $ready = $name;
                    break;
                }
            }
            // A cycle: keep name order, and the requires check reports it.
            if (null === $ready) {
                $ready = array_key_first($pending);
            }
            $steps[] = $pending[$ready];
            unset($pending[$ready]);
        }
        return ['steps' => $steps, 'error' => null];
    }
    /**
     * Whether a value is a well-formed named step ID.
     *
     * @param mixed $id The value.
     *
     * @return bool
     */
    public static function isValidNamedId($id): bool
    {
        return is_string($id)
            && strlen($id) <= self::NAMED_ID_MAX
            && 1 === preg_match(self::NAMED_ID_PATTERN, $id);
    }
    /**
     * The named steps, in run order.
     *
     * @return array A list of steps. Empty when the file is unreadable or
     *               has no list of steps. namedFileProblems() says why.
     */
    public static function namedSteps(): array
    {
        $loaded = self::_loadNamedFile();
        $steps = is_array($loaded['data'])
            ? ($loaded['data']['steps'] ?? null)
            : null;
        return is_array($steps) ? array_values($steps) : [];
    }
    /**
     * The IDs of the named steps, in run order. A step with a malformed ID
     * is left out: it cannot be recorded.
     *
     * @return array A list of ID strings.
     */
    public static function namedIds(): array
    {
        $ids = [];
        foreach (self::namedSteps() as $step) {
            $id = is_array($step) ? ($step['id'] ?? null) : null;
            if (self::isValidNamedId($id)) {
                $ids[] = $id;
            }
        }
        return $ids;
    }
    /**
     * Every defect in the named steps file.
     *
     * A file with no defect returns an empty list. The test suite refuses a
     * file with one, so the updater never meets it.
     *
     * @return array A list of strings.
     */
    public static function namedFileProblems(): array
    {
        $loaded = self::_loadNamedFile();
        if (null !== $loaded['error']) {
            return [$loaded['error']];
        }
        $data = $loaded['data'];
        if (!is_array($data) || !is_array($data['steps'] ?? null)) {
            return ['the file does not return an array with a steps list'];
        }
        $steps = $data['steps'];
        if (array_keys($steps) !== array_keys(array_values($steps))) {
            return ['steps is not a list: it must have no keys'];
        }
        $problems = [];
        $position = [];
        foreach ($steps as $index => $step) {
            $id = is_array($step) ? ($step['id'] ?? null) : null;
            if (self::isValidNamedId($id)) {
                if (isset($position[$id])) {
                    $problems[] = sprintf('duplicate ID %s', $id);
                } else {
                    $position[$id] = $index;
                }
            }
        }
        foreach ($steps as $index => $step) {
            if (!is_array($step)) {
                $problems[] = sprintf('step %d is not an array', $index);
                continue;
            }
            $id = $step['id'] ?? null;
            if (!self::isValidNamedId($id)) {
                $problems[] = sprintf(
                    'step %d has a malformed ID (%s)',
                    $index,
                    is_string($id) ? $id : gettype($id)
                );
                $id = sprintf('#%d', $index);
            }
            if (!($step['run'] ?? null) instanceof \Closure) {
                $problems[] = sprintf('step %s: run is not a Closure', $id);
            }
            if (!array_key_exists('requires', $step)) {
                continue;
            }
            if (!is_array($step['requires'])) {
                $problems[] = sprintf('step %s: requires is not a list', $id);
                continue;
            }
            foreach ($step['requires'] as $need) {
                if (!is_string($need) || !isset($position[$need])) {
                    $problems[] = sprintf(
                        'step %s: requires an unknown ID (%s)',
                        $id,
                        is_string($need) ? $need : gettype($need)
                    );
                } elseif ($position[$need] >= $index) {
                    $problems[] = sprintf(
                        'step %s: requires %s, which is not earlier in the file',
                        $id,
                        $need
                    );
                }
            }
        }
        return $problems;
    }
    /**
     * Why the named steps file cannot be trusted, or null when it can.
     *
     * A file that is missing, unreadable, returns no steps list, or fails
     * the shape check is a defect. The caller fails closed: a database is
     * not current and nothing runs, because an empty list read from a broken
     * file would hide every pending step.
     *
     * @return string|null A message for the admin, or null.
     */
    public static function namedLoadError(): ?string
    {
        $problems = self::namedFileProblems();
        if (!$problems) {
            return null;
        }
        return sprintf(
            _('The named schema steps file cannot be used: %s'),
            implode('; ', $problems)
        );
    }
    /**
     * The IDs this database has recorded.
     *
     * A missing ledger table is a database from before the table: no ID is
     * recorded and there is no error. Any other failure is an error, so the
     * caller can fail closed.
     *
     * @return array ['ids' => list of string, 'error' => string|null]
     */
    public static function namedApplied(): array
    {
        $res = self::$DB->query('SELECT `snsID` FROM `schemaNamedSteps`');
        if (false !== $res->error) {
            // 1146 is "table does not exist".
            if (1146 === (int)self::$DB->errorCode) {
                return ['ids' => [], 'error' => null];
            }
            return ['ids' => [], 'error' => (string)self::$DB->error];
        }
        $ids = [];
        $rows = $res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        foreach ((array)$rows as $row) {
            if (is_array($row) && isset($row['snsID'])) {
                $ids[] = (string)$row['snsID'];
            }
        }
        return ['ids' => $ids, 'error' => null];
    }
    /**
     * Which named steps this database still needs, and which IDs it holds
     * that this code does not know.
     *
     * The ledger is read even when this code has no named steps, so a
     * database that ran newer steps is reported. An unknown ID never makes
     * the database not current, so an older node keeps working against a
     * newer one. A steps file that cannot be loaded is an error and reads
     * nothing.
     *
     * @return array ['pending' => IDs in run order, 'unknown' => IDs,
     *               'error' => string|null]
     */
    public static function namedStatus(): array
    {
        $loadError = self::namedLoadError();
        if (null !== $loadError) {
            return ['pending' => [], 'unknown' => [], 'error' => $loadError];
        }
        $known = self::namedIds();
        $applied = self::namedApplied();
        if (null !== $applied['error']) {
            return ['pending' => [], 'unknown' => [], 'error' => $applied['error']];
        }
        return [
            'pending' => array_values(array_diff($known, $applied['ids'])),
            'unknown' => array_values(array_diff($applied['ids'], $known)),
            'error' => null,
        ];
    }
    /**
     * Whether this process took the schema update lock.
     *
     * @var bool
     */
    private static $_updateLock = false;
    /**
     * Take the schema update lock for this database, without waiting.
     *
     * The lock is per database, so two FOG servers on one MySQL server do not
     * block each other. It belongs to the connection: it ends with
     * releaseUpdateLock(), or when the connection closes.
     *
     * @return bool False only when another updater holds it. A query that
     *              fails (no connection) is not a held lock: it returns true,
     *              and the next database check reports the failure.
     */
    public static function acquireUpdateLock(): bool
    {
        $res = self::$DB->query(
            "SELECT GET_LOCK(CONCAT('fog_schema_update.', DATABASE()), 0) AS `l`"
        );
        if (false !== $res->error) {
            return true;
        }
        self::$_updateLock = 1 === (int)$res->fetch()->get('l');
        return self::$_updateLock;
    }
    /**
     * Whether the lock acquireUpdateLock() took is gone.
     *
     * A connection that drops takes the lock and its sql_mode with it, and
     * PDODB can open a new one in the middle of the update. Another updater
     * may hold the lock by then, so nothing more may run.
     *
     * @return string|null The error for the administrator. Null when this
     *                     connection holds the lock, or never took it.
     */
    public static function updateLockLost(): ?string
    {
        if (!self::$_updateLock) {
            return null;
        }
        $res = self::$DB->query(
            "SELECT IS_USED_LOCK(CONCAT('fog_schema_update.', DATABASE())) = CONNECTION_ID() AS `l`"
        );
        if (false === $res->error && 1 === (int)$res->fetch()->get('l')) {
            return null;
        }
        return _('The database connection was lost during the update. The update stopped there. Run it again to finish it.');
    }
    /**
     * Release the lock acquireUpdateLock() took.
     *
     * @return void
     */
    public static function releaseUpdateLock()
    {
        self::$_updateLock = false;
        self::$DB->query(
            "SELECT RELEASE_LOCK(CONCAT('fog_schema_update.', DATABASE()))"
        );
    }
    /**
     * Create the ledger table when it is not there.
     *
     * @return string|null The error, or null.
     */
    public static function ensureNamedLedger(): ?string
    {
        $res = self::$DB->query(self::NAMED_LEDGER_DDL);
        return false === $res->error ? null : (string)self::$DB->error;
    }
    /**
     * Record one named step as run. A row that is already there counts as
     * recorded: two updaters that both ran a step that guards itself end the
     * same.
     *
     * @param string $id The step ID.
     *
     * @return string|null The error, or null.
     */
    public static function recordNamed(string $id): ?string
    {
        if (!self::isValidNamedId($id)) {
            return sprintf(_('malformed step ID: %s'), $id);
        }
        $res = self::$DB->query(
            sprintf(
                'INSERT INTO `schemaNamedSteps` (`snsID`,`snsFogVersion`) '
                . "VALUES ('%s',%s)",
                $id,
                self::$DB->escape(defined('FOG_VERSION') ? FOG_VERSION : '')
            )
        );
        if (false === $res->error || 1062 === (int)self::$DB->errorCode) {
            return null;
        }
        return (string)self::$DB->error;
    }
    /**
     * Run every named step the ledger does not hold, in file order.
     *
     * The ledger table is created first. Nothing runs when the ledger cannot
     * be read, or when it holds an ID this code does not know (a database
     * from a newer line). A step records its ID only after every statement
     * passed. The first failing statement, or a failed record, stops the
     * run: the steps after it do not run. So does an update lock that is
     * gone (updateLockLost()): the statement that lost it may have reported
     * success.
     *
     * The caller runs each statement, so it keeps one way to tolerate an
     * error code, repair a table, and log. $exec takes the statement, the
     * step ID and the step's whole statement list, and returns true when the
     * statement stands.
     *
     * @param callable $exec fn($statement, string $id, array $statements): bool
     *
     * @return array ['ran' => IDs recorded, 'failed' => ID or null,
     *               'unknown' => IDs, 'error' => string or null]
     */
    public static function runNamedSteps(callable $exec): array
    {
        $out = ['ran' => [], 'failed' => null, 'unknown' => [], 'error' => null];
        $out['error'] = self::ensureNamedLedger();
        if (null !== $out['error']) {
            return $out;
        }
        $status = self::namedStatus();
        if (null !== $status['error']) {
            $out['error'] = $status['error'];
            return $out;
        }
        if ($status['unknown']) {
            $out['unknown'] = $status['unknown'];
            return $out;
        }
        $byId = [];
        foreach (self::namedSteps() as $step) {
            if (is_array($step) && self::isValidNamedId($step['id'] ?? null)) {
                $byId[$step['id']] = $step;
            }
        }
        foreach ($status['pending'] as $id) {
            // An earlier step, positional or named, may have changed the
            // columns. The step's guard must not read a list kept from before.
            DatabaseManager::forgetTableColumns();
            try {
                $statements = $byId[$id]['run']();
            } catch (\Throwable $e) {
                $out['failed'] = $id;
                $out['error'] = sprintf('%s: %s', $id, $e->getMessage());
                return $out;
            }
            if (!is_array($statements)) {
                $out['failed'] = $id;
                $out['error'] = sprintf(_('%s: run did not return a list'), $id);
                return $out;
            }
            foreach ($statements as $statement) {
                if (!$exec($statement, $id, $statements)) {
                    $out['failed'] = $id;
                    return $out;
                }
                $lost = self::updateLockLost();
                if (null !== $lost) {
                    $out['failed'] = $id;
                    $out['error'] = sprintf('%s: %s', $id, $lost);
                    return $out;
                }
            }
            $out['error'] = self::recordNamed($id);
            if (null !== $out['error']) {
                $out['failed'] = $id;
                return $out;
            }
            $out['ran'][] = $id;
        }
        return $out;
    }
    /**
     * The machine-readable named step line, for the installer.
     *
     * It is not translated. An ID is lowercase letters, digits and hyphens,
     * so it holds nothing the installer's shell could run. A recorded ID
     * that does not fit the pattern is left out.
     *
     * @param array $status The result of namedStatus().
     *
     * @return string Empty when nothing is pending or unknown, else
     *                "FOG_SCHEMA_NAMED pending=a,b unknown=c".
     */
    public static function namedCheckLine(array $status): string
    {
        $pending = array_filter((array)($status['pending'] ?? []), [self::class, 'isValidNamedId']);
        $unknown = array_filter((array)($status['unknown'] ?? []), [self::class, 'isValidNamedId']);
        if (!$pending && !$unknown) {
            return '';
        }
        return sprintf(
            'FOG_SCHEMA_NAMED pending=%s unknown=%s',
            implode(',', $pending),
            implode(',', $unknown)
        );
    }
}
