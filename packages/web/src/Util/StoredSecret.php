<?php
/**
 * Seals the reversible credentials that FOG keeps in its own database.
 *
 * PHP version 7.4+
 *
 * @category StoredSecret
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Db\DatabaseManager;
use FOG\Items\Schema;

/**
 * Seals the reversible credentials that FOG keeps in its own database (#3156).
 *
 * A stored AD password, an LDAP bind password, a storage node login: FOG
 * must send each one to something else, so a hash cannot hold it. The value
 * is stored as "fogsec1:" and then the ciphertext that PkiSecret makes under
 * secrets/stored.key. The installer makes that key once and never replaces it
 * (_ensureStoredSecretKey in lib/common/functions.sh).
 *
 * The value is sealed as stored, byte for byte. A legacy value, such as a
 * base64 password or an "iv|cipher|key" string, stays what it was inside the
 * seal: a reader opens first, then runs the old decoder. The text is wrapped
 * in base64 before it is sealed, so the NUL padding of aesencrypt() cannot
 * change a value that ends in white space.
 *
 * READS FAIL CLOSED. A sealed value that does not open reads as '', never as
 * the ciphertext. WRITES FALL BACK TO PLAIN when the key is not usable, so a
 * machine path (a legacy client that rotates its token) never fails. The next
 * sweep() seals what a fallback left plain.
 *
 * The canary is a sealed known value in the setting FOG_STORED_SECRET_CHECK.
 * With it, "the key file is gone" and "the key file is another server's" are
 * told apart from "no secret was ever sealed here".
 *
 * @category StoredSecret
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class StoredSecret
{
    /**
     * The key file in secrets/ under FOG_PKI_DIR.
     *
     * @var string
     */
    const KEY_FILE = 'stored.key';
    /**
     * The mark in front of every sealed value.
     *
     * @var string
     */
    const PREFIX = 'fogsec1:';
    /**
     * The whole shape of a sealed value: the mark, then "<iv hex>|<data hex>".
     * A value that has the mark but not this shape is plain text.
     *
     * @var string
     */
    const PATTERN = '/^' . self::PREFIX . '[0-9a-f]{32}\|(?:[0-9a-f]{32})+$/';
    /**
     * The setting that holds the canary.
     *
     * @var string
     */
    const CANARY_SETTING = 'FOG_STORED_SECRET_CHECK';
    /**
     * The text the canary seals.
     *
     * @var string
     */
    const CANARY_PLAIN = 'fog-stored-secret-check';
    /**
     * The plain length limit of each core column the sweep widens to TEXT.
     *
     * @var array
     */
    const PLAIN_LIMITS = [
        'hosts.hostadpass' => 250,
        'nfsgroupmembers.ngmpass' => 250,
        'nfsgroupmembers.ngmkey' => 250,
    ];

    /**
     * The length limit of a core column that the sweep widened to TEXT.
     *
     * A sealed value is longer than the plain one, so the column grew. A
     * client still sends and reads the plain value, so the API keeps the
     * limit the narrow column had (the OpenAPI maxLength, and the 400 for a
     * longer value). A column that the core never narrowed has no entry.
     *
     * @param string $table  The table name.
     * @param string $column The column name.
     *
     * @return int the plain length limit, or 0 for none
     */
    public static function plainLimit($table, $column): int
    {
        return self::PLAIN_LIMITS[strtolower((string)$table . '.' . (string)$column)] ?? 0;
    }


    /**
     * The settings that hold a sealed value.
     *
     * FOG_API_TOKEN is not here: it is a hash since #3169. Neither is
     * FOG_STORAGENODE_MYSQLPASS: the installer reads it with SQL, and it is
     * plain in every node's own config.
     *
     * @var array
     */
    const SETTINGS = [
        'FOG_TFTP_FTP_PASSWORD',
        'FOG_NFS_FTP_PASSWORD',
        'FOG_AD_DEFAULT_PASSWORD',
        'FOG_PROXY_PASSWORD',
        'FOG_DIRECTORY_BIND_PASSWORD',
        'FOG_NODE_API_KEY',
        'FOG_AGENT_CONTENT_SECRET',
        'FOG_API_ETAG_KEY',
    ];
    /**
     * The core models that hold a sealed value. Their protected
     * $sealedFields name the fields, and their $databaseFields name the
     * columns, the same as a plugin's item (see _classTargets()).
     *
     * @var array
     */
    const CORE_CLASSES = [
        \FOG\Items\Host::class,
        \FOG\Items\StorageNode::class,
    ];
    /**
     * Values this process opened, by sealed text. Only a success is kept, so
     * a key that is restored mid process is seen.
     *
     * @var array
     */
    protected static $opened = [];
    /**
     * Whether the key and the canary agreed. Only a success is kept.
     *
     * @var bool
     */
    protected static $usable = false;
    /**
     * The canary text for a caller that already holds it (useCanary()), or
     * null to read the setting.
     *
     * @var string|null
     */
    protected static $canaryOverride = null;
    /**
     * The failures this process already logged.
     *
     * @var array
     */
    protected static $logged = [];

    /**
     * Names the canary for a caller that does not boot FOG.
     *
     * bin/fog-node-key.php runs with a bare autoloader and no settings
     * cache, so usable() cannot read FOG_STORED_SECRET_CHECK. The CLI reads
     * the row itself and hands it here. Tests use it to choose the canary.
     * '' means no canary.
     *
     * @param string $canary The stored canary, sealed text or ''.
     *
     * @return void
     */
    public static function useCanary(string $canary): void
    {
        self::$canaryOverride = $canary;
        self::$usable = false;
    }

    /**
     * Whether a canary exists, which is when something was sealed here.
     *
     * With no usable key and a canary, sealed values exist and cannot open.
     *
     * @return bool
     */
    public static function hasCanary(): bool
    {
        return '' !== self::_canary();
    }

    /**
     * Whether a setting holds a sealed secret.
     *
     * @param mixed $name The setting key, as stored.
     *
     * @return bool
     */
    public static function isSecretSetting($name): bool
    {
        return in_array($name, self::SETTINGS, true);
    }

    /**
     * Whether a value is sealed text.
     *
     * @param mixed $value The stored value.
     *
     * @return bool
     */
    public static function isSealed($value): bool
    {
        return is_string($value) && 1 === preg_match(self::PATTERN, $value);
    }

    /**
     * Whether a new value can be sealed and read back here.
     *
     * The key file reads, and the canary opens when one exists. With no
     * canary yet (nothing was ever sealed) the key alone decides.
     *
     * @return bool
     */
    public static function usable(): bool
    {
        if (self::$usable) {
            return true;
        }
        if (null === PkiSecret::read(self::KEY_FILE)) {
            return false;
        }
        $canary = self::_canary();
        if ('' !== $canary
            && self::CANARY_PLAIN !== self::_openText($canary)
        ) {
            return false;
        }
        return self::$usable = true;
    }

    /**
     * The plain value of a stored one.
     *
     * '' and a value that is not sealed pass through. A sealed value that
     * does not open is '' and one line in the error log.
     *
     * @param mixed $value The stored value.
     *
     * @return mixed
     */
    public static function open($value)
    {
        if (!self::isSealed($value)) {
            return $value;
        }
        if (isset(self::$opened[$value])) {
            return self::$opened[$value];
        }
        $plain = self::_openText($value);
        if (null === $plain) {
            self::_logOnce(
                'open',
                'A stored secret did not open. Is '
                . self::KEY_FILE . ' missing or from another server?'
            );
            return '';
        }
        return self::$opened[$value] = $plain;
    }

    /**
     * The stored form of a value that is about to be written.
     *
     * @param mixed  $value The plain value, or a value already sealed.
     * @param string $where The setting or the column it is for, for the log.
     *
     * @throws \InvalidArgumentException A sealed value this key does not open,
     *                                   while the key is usable.
     *
     * @return string
     */
    public static function seal($value, string $where = ''): string
    {
        $value = (string)$value;
        if ('' === $value) {
            return '';
        }
        if (self::isSealed($value)) {
            if (null !== self::_openText($value)) {
                return $value;
            }
            if (self::usable()) {
                throw new \InvalidArgumentException(
                    _("sealed under another server's key; type it again")
                );
            }
            return $value;
        }
        if (!self::usable()) {
            self::_logOnce(
                'seal',
                'A secret was stored as typed, because '
                . self::KEY_FILE . ' is missing or does not match. '
                . 'Restore it; the next schema update seals the value.'
            );
            return $value;
        }
        $sealed = self::_sealText($value);
        if (null === $sealed) {
            self::_logNotSealed($where);
            return $value;
        }
        return $sealed;
    }

    /**
     * Seal new input for a caller that must never store plaintext.
     * The ordinary seal() retains its fallback for existing callers.
     */
    public static function sealRequired(string $plain): ?string
    {
        if ('' === $plain || !self::usable()) {
            return null;
        }
        $sealed = self::_sealText($plain);
        return $sealed !== null && self::_openText($sealed) === $plain
            ? $sealed : null;
    }

    /**
     * The stored form of a value bound for a table column.
     *
     * Like seal(), and a value whose sealed text does not fit the column
     * stays plain. The column may be a VARCHAR that the schema step or a
     * plugin upgrade has not widened yet, and a sealed value there would fail
     * with error 1406. It logs once, and the next sweep seals the value when
     * the column is wide enough.
     *
     * @param string $table  The table.
     * @param string $column The column.
     * @param mixed  $value  The plain value, or a value already sealed.
     *
     * @throws \InvalidArgumentException A sealed value this key does not open,
     *                                   while the key is usable.
     *
     * @return string
     */
    public static function sealFor(string $table, string $column, $value): string
    {
        $stored = self::seal($value, "$table.$column");
        if ($stored === (string)$value || !self::isSealed($stored)) {
            return $stored;
        }
        try {
            $width = self::_width(DatabaseManager::getLink(), $table, $column);
        } catch (\Throwable $e) {
            // Keep the sealed text when the width is unknown. Plain text would
            // expose the secret.
            return $stored;
        }
        if (null !== $width && strlen($stored) > $width) {
            self::_logTooNarrow($table, $column);
            return (string)$value;
        }
        return $stored;
    }

    /**
     * Seals what sweep() seals, and never throws or fails the caller.
     *
     * A schema deploy and a plugin install call this at their end, as they
     * call NodeReadSchema::rebuildQuietly(). A missing or wrong key seals
     * nothing and logs one line.
     *
     * @param \PDO $pdo The database handle.
     *
     * @return int The number of values sealed.
     */
    public static function sweepQuietly(\PDO $pdo): int
    {
        try {
            return self::sweep($pdo);
        } catch (\Throwable $e) {
            self::_logOnce(
                'sweep-quiet',
                'Stored secrets were not sealed: ' . $e->getMessage()
            );
            return 0;
        }
    }

    /**
     * Seals every plain stored secret: the core columns, the settings and the
     * sealed fields of the installed plugins.
     *
     * A column that is too narrow for the sealed text keeps its plain value
     * and gets one log line. An update only runs when the stored value is
     * still the one that was read, so two sweeps, or a sweep and a save, do
     * not overwrite each other.
     *
     * @param \PDO $pdo The database handle.
     *
     * @return int The number of values sealed.
     */
    public static function sweep(\PDO $pdo): int
    {
        // Every sealed column must hold the sealed text before it is sealed:
        // widened first, and with no key too, so a column is ready when the
        // key returns. A plugin never changes its own schema for this, so the
        // order of a plugin install and a core upgrade does not matter.
        $targets = array_merge(self::_coreTargets(), self::_pluginTargets($pdo));
        self::widen($pdo, $targets);
        if (null === PkiSecret::read(self::KEY_FILE)) {
            self::_logOnce(
                'sweep-key',
                'Stored secrets were not sealed: ' . self::KEY_FILE
                . ' is missing.'
            );
            return 0;
        }
        try {
            $canary = self::_canaryFrom($pdo);
        } catch (\Throwable $e) {
            self::_logOnce('sweep-canary', 'The canary was not read.');
            return 0;
        }
        if ('' !== $canary && self::CANARY_PLAIN !== self::_openText($canary)) {
            self::_logOnce(
                'sweep-wrong',
                'Stored secrets were not sealed: ' . self::KEY_FILE
                . ' does not open the canary. It is from another server.'
            );
            return 0;
        }
        if ('' === $canary) {
            self::_createCanary($pdo);
        }
        $count = 0;
        foreach ($targets as $target) {
            $count += self::_sweepColumn($pdo, $target[0], $target[1], $target[2]);
        }
        $count += self::_sweepColumn(
            $pdo,
            'globalSettings',
            'settingID',
            'settingValue',
            'settingKey IN ('
            . implode(',', array_fill(0, count(self::SETTINGS), '?'))
            . ')',
            self::SETTINGS
        );
        return $count;
    }

    /**
     * Makes each target column able to hold a sealed value.
     *
     * Per table, read from information_schema first:
     *  - A UNIQUE index (single or composite, not the primary key) that
     *    contains a sealed column is dropped. A sealed value has a random IV,
     *    so two equal secrets never compare equal and the index guards
     *    nothing, and TEXT cannot carry the index without a prefix length. A
     *    non-unique index and the primary key stay.
     *  - A varchar, char or tinytext sealed column becomes TEXT. It keeps its
     *    nullability, and a NOT NULL column keeps the empty default that
     *    Schema::emptyDefaultFor() gives a TEXT column.
     * Both go in ONE ALTER TABLE per table, so either the index drops and the
     * column widens, or neither happens. A column that is missing or already
     * wide, with no such index, changes nothing, so a second run does
     * nothing. Each change logs once, after the ALTER succeeds.
     *
     * @param \PDO  $pdo     The database handle.
     * @param array $targets Each one: table, key column, column.
     *
     * @return int The number of changes made.
     */
    protected static function widen(\PDO $pdo, array $targets): int
    {
        $byTable = [];
        foreach ($targets as $target) {
            list($table, , $column) = $target;
            if (1 !== preg_match('/^[A-Za-z0-9_]+$/', (string)$table)
                || 1 !== preg_match('/^[A-Za-z0-9_]+$/', (string)$column)
            ) {
                continue;
            }
            $byTable[$table][$column] = true;
        }
        $count = 0;
        foreach ($byTable as $table => $columns) {
            try {
                $count += self::_widenTable($pdo, (string)$table, array_keys($columns));
            } catch (\Throwable $e) {
                self::_logOnce(
                    "widen-$table",
                    "The table $table was not changed for sealed values: "
                    . $e->getMessage()
                );
            }
        }
        return $count;
    }

    /**
     * One ALTER TABLE for one table: drop the UNIQUE indexes that contain a
     * sealed column, and widen the narrow sealed columns.
     *
     * @param \PDO   $pdo     The database handle.
     * @param string $table   The table.
     * @param array  $columns The sealed columns of the table.
     *
     * @return int The number of indexes dropped and columns widened.
     */
    protected static function _widenTable(\PDO $pdo, string $table, array $columns): int
    {
        $marks = implode(',', array_fill(0, count($columns), '?'));
        $stmt = $pdo->prepare(
            'SELECT `INDEX_NAME`, `COLUMN_NAME` FROM `information_schema`.`STATISTICS`'
            . ' WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ?'
            . ' AND `NON_UNIQUE` = 0 AND `INDEX_NAME` <> \'PRIMARY\''
            . ' ORDER BY `INDEX_NAME`, `SEQ_IN_INDEX`'
        );
        $stmt->execute([$table]);
        $indexes = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) {
            $indexes[(string)$row[0]][] = (string)$row[1];
        }
        $stmt->closeCursor();
        $stmt = $pdo->prepare(
            'SELECT `COLUMN_NAME`, `DATA_TYPE`, `IS_NULLABLE`'
            . ' FROM `information_schema`.`COLUMNS`'
            . ' WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ?'
            . " AND `COLUMN_NAME` IN ($marks)"
        );
        $stmt->execute(array_merge([$table], $columns));
        $rows = $stmt->fetchAll(\PDO::FETCH_NUM);
        $stmt->closeCursor();
        $clauses = [];
        $notes = [];
        foreach ($indexes as $name => $indexColumns) {
            if ([] === array_intersect($indexColumns, $columns)) {
                continue;
            }
            $clauses[] = 'DROP INDEX `' . str_replace('`', '``', $name) . '`';
            $notes[] = [
                "unique-$table-$name",
                "The UNIQUE index $name on $table (" . implode(', ', $indexColumns)
                . ') was dropped: a sealed value cannot be compared for uniqueness.',
            ];
        }
        foreach ($rows as $row) {
            if (!in_array(strtolower((string)$row[1]), ['varchar', 'char', 'tinytext'], true)) {
                continue;
            }
            $notNull = 'NO' === strtoupper((string)$row[2]);
            $default = $notNull ? Schema::emptyDefaultFor('TEXT') : null;
            $clauses[] = sprintf(
                'MODIFY `%s` TEXT %s%s',
                $row[0],
                $notNull ? 'NOT NULL' : 'NULL',
                null !== $default ? ' DEFAULT ' . $default : ''
            );
            $notes[] = [
                "widen-$table-{$row[0]}",
                "The column $table.{$row[0]} was widened to TEXT for sealed values.",
            ];
        }
        if ([] === $clauses) {
            return 0;
        }
        $pdo->exec('ALTER TABLE `' . $table . '` ' . implode(', ', $clauses));
        foreach ($notes as $note) {
            self::_logOnce($note[0], $note[1]);
        }
        return count($clauses);
    }

    /**
     * Seals one text.
     *
     * @param string $plain The text, verbatim.
     *
     * @return string|null The stored form, or null when there is no key.
     */
    protected static function _sealText(string $plain): ?string
    {
        $cipher = PkiSecret::seal(self::KEY_FILE, base64_encode($plain));
        return null === $cipher ? null : self::PREFIX . $cipher;
    }

    /**
     * Opens one sealed text.
     *
     * CBC with no padding returns garbage under a wrong key, so the result
     * must also be strict base64.
     *
     * @param string $sealed The stored form.
     *
     * @return string|null The text, or null when it does not open.
     */
    protected static function _openText($sealed): ?string
    {
        if (!self::isSealed($sealed)) {
            return null;
        }
        $b64 = PkiSecret::open(
            self::KEY_FILE,
            substr($sealed, strlen(self::PREFIX))
        );
        if (null === $b64 || '' === $b64) {
            return null;
        }
        $plain = base64_decode($b64, true);
        if (false === $plain || base64_encode($plain) !== $b64) {
            return null;
        }
        return $plain;
    }

    /**
     * The canary as stored, or '' when there is none.
     *
     * @return string
     */
    protected static function _canary(): string
    {
        if (null !== self::$canaryOverride) {
            return self::$canaryOverride;
        }
        try {
            return (string)FOGBase::getSetting(self::CANARY_SETTING);
        } catch (\Throwable $e) {
            // An unreadable canary counts as none, so the key file alone
            // decides. "Not usable" would make seal() store plain text.
            return '';
        }
    }

    /**
     * The canary as stored, read with one handle.
     *
     * @param \PDO $pdo The database handle.
     *
     * @return string
     */
    protected static function _canaryFrom(\PDO $pdo): string
    {
        $stmt = $pdo->prepare(
            'SELECT `settingValue` FROM `globalSettings`'
            . ' WHERE `settingKey` = ? LIMIT 1'
        );
        $stmt->execute([self::CANARY_SETTING]);
        $canary = (string)$stmt->fetchColumn();
        $stmt->closeCursor();
        return $canary;
    }

    /**
     * Stores the canary.
     *
     * @param \PDO $pdo The database handle.
     *
     * @return void
     */
    protected static function _createCanary(\PDO $pdo): void
    {
        $sealed = self::_sealText(self::CANARY_PLAIN);
        if (null === $sealed) {
            self::_logOnce(
                'encrypt-canary',
                self::CANARY_SETTING . ', the value that tests ' . self::KEY_FILE
                . ', was not stored: the key could not be read, or openssl failed.'
                . ' The next schema update tries again.'
            );
            return;
        }
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO `globalSettings`'
                . ' (`settingKey`, `settingDesc`, `settingValue`,'
                . ' `settingCategory`) VALUES (?, ?, ?, ?)'
            );
            $stmt->execute(
                [
                    self::CANARY_SETTING,
                    'A sealed known value. It shows whether stored.key'
                    . ' still opens the stored secrets.',
                    $sealed,
                    'Hidden',
                ]
            );
        } catch (\Throwable $e) {
            self::_logOnce('canary', 'The canary was not stored.');
        }
    }

    /**
     * Seals the plain values of one column.
     *
     * @param \PDO   $pdo    The database handle.
     * @param string $table  The table.
     * @param string $pk     The key column.
     * @param string $column The column.
     * @param string $where  An extra condition with ? marks.
     * @param array  $params The values of the marks.
     *
     * @return int The number of values sealed.
     */
    protected static function _sweepColumn(
        \PDO $pdo,
        string $table,
        string $pk,
        string $column,
        string $where = '',
        array $params = []
    ): int {
        foreach ([$table, $pk, $column] as $name) {
            if (1 !== preg_match('/^[A-Za-z0-9_]+$/', $name)) {
                return 0;
            }
        }
        $count = 0;
        try {
            $width = self::_width($pdo, $table, $column);
            if (null === $width) {
                return 0;
            }
            // Every non-empty value is read and isSealed() filters in PHP: a
            // plain value that only starts with the mark is not sealed text,
            // and a LIKE on the mark would never seal it.
            $select = $pdo->prepare(
                "SELECT `$pk`, `$column` FROM `$table`"
                . " WHERE `$column` <> ''"
                . ('' === $where ? '' : " AND $where")
            );
            $select->execute($params);
            $rows = $select->fetchAll(\PDO::FETCH_NUM);
            $update = $pdo->prepare(
                "UPDATE `$table` SET `$column` = ?"
                . " WHERE `$pk` = ? AND BINARY `$column` = ?"
            );
            foreach ($rows as $row) {
                $plain = (string)$row[1];
                if (self::isSealed($plain)) {
                    continue;
                }
                $sealed = self::_sealText($plain);
                if (null === $sealed) {
                    self::_logNotSealed("$table.$column");
                    continue;
                }
                if (strlen($sealed) > $width) {
                    self::_logTooNarrow($table, $column);
                    continue;
                }
                $update->execute([$sealed, $row[0], $plain]);
                $count += $update->rowCount();
            }
        } catch (\Throwable $e) {
            self::_logOnce(
                "sweep-$table-$column",
                "The column $table.$column was not swept."
            );
        }
        return $count;
    }

    /**
     * The width of a column in characters, which one sealed value must fit.
     *
     * @param \PDO   $pdo    The database handle.
     * @param string $table  The table.
     * @param string $column The column.
     *
     * @return int|null Null when the column does not exist or has no
     *                  character width.
     */
    protected static function _width(\PDO $pdo, string $table, string $column): ?int
    {
        $stmt = $pdo->prepare(
            'SELECT `CHARACTER_MAXIMUM_LENGTH`'
            . ' FROM `information_schema`.`COLUMNS`'
            . ' WHERE `TABLE_SCHEMA` = DATABASE()'
            . ' AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ?'
        );
        $stmt->execute([$table, $column]);
        $width = $stmt->fetchColumn();
        // The application's link is unbuffered: drain the result, or the
        // next statement fails with 2014.
        $stmt->closeCursor();
        return false === $width || null === $width ? null : (int)$width;
    }

    /**
     * One log line for a column that is too narrow for a sealed value.
     *
     * @param string $table  The table.
     * @param string $column The column.
     *
     * @return void
     */
    protected static function _logTooNarrow(string $table, string $column): void
    {
        self::_logOnce(
            "width-$table-$column",
            "The column $table.$column is too narrow for a sealed value;"
            . ' its values stay plain.'
        );
    }

    /**
     * One log line for a value that the key was there for, and that still did
     * not encrypt: it is stored as plain text. The line never has the value.
     *
     * @param string $where The setting or the column, or '' when not known.
     *
     * @return void
     */
    protected static function _logNotSealed(string $where): void
    {
        self::_logOnce(
            "encrypt-$where",
            'A secret' . ('' === $where ? '' : " of $where")
            . ' was not sealed and stays plain: ' . self::KEY_FILE
            . ' could not be read, or openssl failed. The next schema update tries again.'
        );
    }

    /**
     * The sweep targets of the core models: table, key column, column.
     *
     * @return array
     */
    protected static function _coreTargets(): array
    {
        $targets = [];
        foreach (self::CORE_CLASSES as $class) {
            if (class_exists($class)) {
                $targets = array_merge($targets, self::_classTargets($class));
            }
        }
        return $targets;
    }

    /**
     * The sealed columns of one model class: table, key column, column.
     *
     * Each name in the protected $sealedFields is a key of $databaseFields.
     *
     * @param string $class The model class.
     *
     * @return array
     */
    protected static function _classTargets(string $class): array
    {
        $props = (new \ReflectionClass($class))->getDefaultProperties();
        $sealed = (array)($props['sealedFields'] ?? []);
        $fields = (array)($props['databaseFields'] ?? []);
        $table = (string)($props['databaseTable'] ?? '');
        $pk = (string)($fields['id'] ?? '');
        $targets = [];
        foreach ($sealed as $field) {
            if ('' !== $table && '' !== $pk && isset($fields[$field])) {
                $targets[] = [$table, $pk, (string)$fields[$field]];
            }
        }
        return $targets;
    }

    /**
     * The sealed fields of the installed plugins, as table, key and column.
     *
     * A plugin item class names them in its protected $sealedFields. Each
     * name is a key of the class's $databaseFields.
     *
     * @param \PDO $pdo The database handle.
     *
     * @return array
     */
    protected static function _pluginTargets(\PDO $pdo): array
    {
        $targets = [];
        if (!class_exists('\Initiator')) {
            return $targets;
        }
        try {
            $stmt = $pdo->query(
                'SELECT `pLocation` FROM `plugins`'
                . ' WHERE CAST(`pInstalled` AS UNSIGNED) > 0'
            );
            $locations = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        } catch (\Throwable $e) {
            self::_logOnce(
                'sweep-plugins',
                'The stored secrets of plugins were not sealed: the plugin list was not read: '
                . $e->getMessage()
            );
            return $targets;
        }
        foreach ($locations as $location) {
            $files = glob(rtrim((string)$location, '/') . '/src/Items/*.php');
            foreach ((array)$files as $file) {
                $class = \Initiator::pluginFqcnFor($file);
                if ('' === $class || !class_exists($class)) {
                    continue;
                }
                $targets = array_merge($targets, self::_classTargets($class));
            }
        }
        return $targets;
    }

    /**
     * One line in the error log, once per process.
     *
     * @param string $id      What the line is about.
     * @param string $message The line.
     *
     * @return void
     */
    protected static function _logOnce(string $id, string $message): void
    {
        if (isset(self::$logged[$id])) {
            return;
        }
        self::$logged[$id] = true;
        FOGBase::logFault($message);
    }
}
