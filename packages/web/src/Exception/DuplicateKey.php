<?php
/**
 * The error a create throws when the row already exists (#2756).
 *
 * PHP version 7.4+
 *
 * @category DuplicateKey
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Exception;

/**
 * The error FOGController::save() throws for a plain INSERT create that hits a
 * unique key (MySQL error 1062).
 *
 * Until #2756 every create was INSERT ... ON DUPLICATE KEY UPDATE, so a
 * duplicate silently overwrote the stored row. A plain INSERT save writes
 * nothing on a duplicate and throws this instead. Route::create answers it as
 * HTTP 409 resource.duplicate, and the UI add pages show their own "Add X
 * failed" text.
 *
 * It carries the name of the unique key and its columns, and never the entry
 * value. The server's message ("Duplicate entry 'x' for key 'y'") holds the
 * value the caller sent: a user name, an API token hash, a secret. So the
 * value is not in the message, the properties, or anything this class builds.
 * Only keyFromServerMessage() reads the server text, and it keeps the key name
 * from the end of it.
 *
 * @category DuplicateKey
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class DuplicateKey extends \Exception
{
    /**
     * The table the insert targeted.
     *
     * @var string
     */
    private $table = '';

    /**
     * The name of the unique key that refused the row. '' when unparsed.
     *
     * @var string
     */
    private $key = '';

    /**
     * The database columns of that key, from the schema manifest. Empty for
     * a key the manifest does not list (a plugin table).
     *
     * @var string[]
     */
    private $columns = [];

    /**
     * The same columns as the model's field names (the REST body keys).
     *
     * @var string[]
     */
    private $fields = [];

    /**
     * The sentence of a model that has its own. '' for the general one.
     *
     * @var string
     */
    private $sentence = '';

    /**
     * Construct.
     *
     * @param string   $table    the table
     * @param string   $key      the unique key name
     * @param string[] $columns  the key's database columns
     * @param string[] $fields   the key's field names
     * @param string   $sentence a translated sentence for sentence() to give
     *                           in place of the general one. Never the entry
     *                           value.
     */
    public function __construct(
        $table = '',
        $key = '',
        array $columns = [],
        array $fields = [],
        $sentence = ''
    ) {
        parent::__construct(
            sprintf('Duplicate key on table %s (key %s)', $table, $key)
        );
        $this->table = (string)$table;
        $this->key = (string)$key;
        $this->columns = $columns;
        $this->fields = $fields;
        $this->sentence = (string)$sentence;
    }

    /**
     * A MAC that another host has.
     *
     * @param string $field the request field that carried the MAC
     *
     * @return self
     */
    public static function hostMac($field)
    {
        return new self('hostMAC', 'hmMAC', ['hmMAC'], [(string)$field]);
    }

    /**
     * Whether the taken value is a MAC of a host.
     *
     * @return bool
     */
    public function isHostMac()
    {
        return 'hostMAC' === $this->table;
    }

    /**
     * The table.
     *
     * @return string
     */
    public function table()
    {
        return $this->table;
    }

    /**
     * The unique key name.
     *
     * @return string
     */
    public function key()
    {
        return $this->key;
    }

    /**
     * The key's database columns.
     *
     * @return string[]
     */
    public function columns()
    {
        return $this->columns;
    }

    /**
     * The key's field names.
     *
     * @return string[]
     */
    public function fields()
    {
        return $this->fields;
    }

    /**
     * The sentence for a person or an API client: the one the model gave, or
     * the clashing fields. Never the entry value.
     *
     * @return string
     */
    public function sentence()
    {
        if ('' !== $this->sentence) {
            return $this->sentence;
        }
        if (count($this->fields) < 1) {
            return _('A matching item already exists');
        }
        return sprintf(
            _('The value of %s is already in use'),
            implode(', ', $this->fields)
        );
    }

    /**
     * Takes the key name out of the server's duplicate-entry message.
     *
     * MariaDB writes "Duplicate entry 'v' for key 'name'". MySQL 8 writes
     * "... for key 'table.name'". The entry value is caller data and can hold
     * the words " for key '" itself, so the key name is read from the END of
     * the message: the last occurrence, and the text after it up to the final
     * quote. The value is dropped and never returned. A name that does not
     * parse is ''.
     *
     * @param string $table   the table the insert targeted
     * @param string $message the server's message (errorInfo[2])
     *
     * @return string the key name, without a "table." prefix
     */
    public static function keyFromServerMessage($table, $message)
    {
        $message = (string)$message;
        $marker = " for key '";
        $at = strrpos($message, $marker);
        if (false === $at || "'" !== substr($message, -1)) {
            return '';
        }
        $key = substr($message, $at + strlen($marker), -1);
        $prefix = $table . '.';
        // Case-insensitive: MySQL 8 with lower_case_table_names=1 writes
        // the table part in lower case ("imagetypes.imageTypeValue").
        if (0 === strncasecmp($key, $prefix, strlen($prefix))) {
            $key = substr($key, strlen($prefix));
        }
        return $key;
    }

    /**
     * The database columns of a unique key, read from the manifest's CREATE
     * statement for the table. Static: nothing is asked of the server after
     * the failure. A key or table the manifest lacks gives [].
     *
     * @param array  $manifest the commons/schema-expected.php array
     * @param string $table    the table
     * @param string $key      the key name
     *
     * @return string[]
     */
    public static function columnsFromManifest(array $manifest, $table, $key)
    {
        $create = '';
        foreach ((array)($manifest['tables'] ?? []) as $name => $def) {
            if (0 === strcasecmp((string)$name, (string)$table)) {
                $create = (string)($def['create'] ?? '');
                break;
            }
        }
        if ('' === $create || '' === (string)$key) {
            return [];
        }
        if (!preg_match_all(
            '/(UNIQUE\s+)?(?:KEY|INDEX)\s+`([^`]+)`\s*'
            . '\(((?:[^()]|\([^()]*\))*)\)/i',
            $create,
            $matches,
            PREG_SET_ORDER
        )) {
            return [];
        }
        foreach ($matches as $m) {
            if ('' === $m[1] || $m[2] !== $key) {
                continue;
            }
            preg_match_all('/`([^`]+)`/', $m[3], $cols);
            return $cols[1];
        }
        return [];
    }
}
