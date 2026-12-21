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
    const PATTERN = '/^fogsec1:[0-9a-f]{32}\|(?:[0-9a-f]{32})+$/';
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
     * The core columns that hold a sealed value: table, key column, column.
     *
     * @var array
     */
    const COLUMNS = [
        ['hosts', 'hostID', 'hostADPass'],
        ['hosts', 'hostID', 'hostADPassLegacy'],
        ['hosts', 'hostID', 'hostProductKey'],
        ['hosts', 'hostID', 'hostSecToken'],
        ['hosts', 'hostID', 'hostSecTokenPrev'],
        ['hosts', 'hostID', 'hostPubKey'],
        ['nfsGroupMembers', 'ngmID', 'ngmPass'],
        ['nfsGroupMembers', 'ngmID', 'ngmKey'],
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
     * The canary text for a caller that already holds it, or null to read
     * the setting.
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
     * @param mixed $value The plain value, or a value already sealed.
     *
     * @throws \InvalidArgumentException A sealed value this key does not open,
     *                                   while the key is usable.
     *
     * @return string
     */
    public static function seal($value): string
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
        return null === $sealed ? $value : $sealed;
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
        foreach (self::COLUMNS as $target) {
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
        foreach (self::_pluginTargets($pdo) as $target) {
            $count += self::_sweepColumn($pdo, $target[0], $target[1], $target[2]);
        }
        return $count;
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
            if (false === $width) {
                return 0;
            }
            $width = (int)$width;
            $select = $pdo->prepare(
                "SELECT `$pk`, `$column` FROM `$table`"
                . " WHERE `$column` <> '' AND `$column` NOT LIKE 'fogsec1:%'"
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
                $sealed = self::_sealText($plain);
                if (null === $sealed) {
                    continue;
                }
                if (strlen($sealed) > $width) {
                    self::_logOnce(
                        "width-$table-$column",
                        "The column $table.$column is too narrow for a"
                        . ' sealed value; its values stay plain.'
                    );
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
            return $targets;
        }
        foreach ($locations as $location) {
            $files = glob(rtrim((string)$location, '/') . '/src/Items/*.php');
            foreach ((array)$files as $file) {
                $class = \Initiator::pluginFqcnFor($file);
                if ('' === $class || !class_exists($class)) {
                    continue;
                }
                $props = (new \ReflectionClass($class))->getDefaultProperties();
                $sealed = (array)($props['sealedFields'] ?? []);
                $fields = (array)($props['databaseFields'] ?? []);
                $table = (string)($props['databaseTable'] ?? '');
                $pk = (string)($fields['id'] ?? '');
                foreach ($sealed as $field) {
                    if ('' !== $table && '' !== $pk && isset($fields[$field])) {
                        $targets[] = [$table, $pk, (string)$fields[$field]];
                    }
                }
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
