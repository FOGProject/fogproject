<?php
/**
 * The shape of one object on /api/v2, out to the client and in from it.
 *
 * PHP version 7.4+
 *
 * @category V2Entity
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Agent\CertificateSet;
use FOG\Agent\DirectoryFacts;
use FOG\Agent\PrinterFacts;
use FOG\Agent\Snapins;
use FOG\Agent\SoftwareSet;
use FOG\Agent\Token;
use FOG\Agent\Update;
use FOG\Agent\UserSessions;
use FOG\Agent\WakeRelay;
use FOG\Assign\Resolver;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Boot\SecureBootState;
use FOG\Items\BundleItem;
use FOG\Items\FileDeleteQueue;
use FOG\Items\History;
use FOG\Items\Host;
use FOG\Items\ImageArchive;
use FOG\Items\ImageRestore;
use FOG\Items\Printer;
use FOG\Items\ScheduledTask;
use FOG\Items\Setting;
use FOG\Items\Snapin;
use FOG\Items\Software;
use FOG\Items\TaskLog;
use FOG\Items\UserTracking;
use FOG\Items\WebhookDelivery;
use FOG\Items\WebhookEndpoint;
use FOG\Net\Ping;
use FOG\Pages\HostManagement;
use FOG\Util\FirmwareApproval;
use FOG\Util\WimEdition;
use FOG\Webhook\Endpoints;

/**
 * Maps a model to its v2 object (ADR 0050).
 *
 * One table of fields per class, built from the model and the column types.
 * The answer, the body check, the filters and the OpenAPI schema all read it,
 * so they cannot disagree.
 *
 * @category V2Entity
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class V2Entity extends FOGBase
{
    /**
     * A field a client may read and write.
     */
    const WRITABLE = 'writable';
    /**
     * A field only the server writes.
     */
    const READ_ONLY = 'readOnly';
    /**
     * A field that is never returned.
     */
    const WRITE_ONLY = 'writeOnly';
    /**
     * A field a create may set and an update may not change.
     */
    const CREATE_ONLY = 'createOnly';
    /**
     * Fields with a mode of their own. RegProfile::save() does not store
     * menuID, or nextNumber on an edit (see Route::SAVE_REWRITES). The name of
     * a setting is its key: FOG reads the setting by it, and the rules for its
     * value follow it.
     */
    const MODES = [
        'regprofile' => [
            'menuID' => self::READ_ONLY,
            'nextNumber' => self::CREATE_ONLY,
        ],
        'setting' => ['name' => self::CREATE_ONLY],
        // The certificate of an entry never changes (ADR 0073).
        'certificate' => ['der' => self::CREATE_ONLY],
        // Route::CREATE_ONLY_FIELDS (#3535).
        'multicastsession' => ['siteID' => self::CREATE_ONLY],
        // Plugin::getPlugins() writes it from the plugin's own files.
        'plugin' => ['icon' => self::READ_ONLY],
        // The code of FOG finds a module by these (V2Routes::FIXED_LIST).
        'module' => ['name' => self::READ_ONLY, 'shortName' => self::READ_ONLY, 'description' => self::READ_ONLY],
        // The list of the parent writes these links (V2Routes::LINKED_BY_LIST).
        'macaddressassociation' => ['hostID' => self::READ_ONLY, 'mac' => self::READ_ONLY, 'primary' => self::READ_ONLY],
        'snapinassociation' => ['hostID' => self::READ_ONLY, 'snapinID' => self::READ_ONLY],
        'printerassociation' => ['hostID' => self::READ_ONLY, 'printerID' => self::READ_ONLY],
        'imageassociation' => ['imageID' => self::READ_ONLY, 'storagegroupID' => self::READ_ONLY],
        'snapingroupassociation' => ['snapinID' => self::READ_ONLY, 'storagegroupID' => self::READ_ONLY],
    ];
    /**
     * Columns that hold on or off and are no tinyint(1), so their type does
     * not say it: class => keys. v2 answers, takes and filters them as a
     * boolean. A write stores 1 or 0, as the web form does; '' is what a
     * default leaves in a text column, and is off. `newest` is a tinyint(1)
     * with a second kind of on: 2 is a copy that is landing (ImageAssociation).
     */
    const FLAGS = [
        'host' => ['useAD'],
        'image' => ['protected'],
        'imageassociation' => ['newest'],
        'ipxe' => ['success', 'failure'],
        'module' => ['isDefault'],
        'plugin' => ['state', 'installed'],
        'pxemenuoptions' => ['default'],
        'snapin' => ['reboot', 'protected'],
        'storagenode' => ['isMaster', 'isEnabled'],
        'task' => ['isForced', 'shutdown', 'isDebug'],
        'scheduledtask' => ['isGroupTask', 'isActive', 'shutdown'],
    ];
    /**
     * The stored texts that are off in a FLAGS column. NULL is off too, and
     * any other text is on.
     */
    const FLAG_OFF = ['', '0'];
    /**
     * Columns whose stored text says nothing to a client: class => key =>
     * the name v2 uses => the stored texts it stands for. A write stores the
     * first one. NULL reads as ''.
     */
    const NAMED = [
        'agentenrollment' => [
            'state' => [
                'pending' => ['pending'],
                'denied' => ['denied'],
            ],
        ],
        'image' => [
            'format' => [
                'partclone-gzip' => ['0', ''],
                'partimage' => ['1'],
                'partclone-gzip-split' => ['2'],
                'partclone-uncompressed' => ['3'],
                'partclone-uncompressed-split' => ['4'],
                'partclone-zstd' => ['5'],
                'partclone-zstd-split' => ['6'],
            ],
        ],
        'hardwaremodel' => [
            'firmwarePolicy' => [
                'inherit' => [''],
                FirmwareApproval::OFF => [FirmwareApproval::OFF],
                FirmwareApproval::REQUIRED => [FirmwareApproval::REQUIRED],
                FirmwareApproval::NONE => [FirmwareApproval::NONE],
            ],
        ],
    ];
    /**
     * Columns that are tinyint(1), which V1Shape reads as on or off, and hold
     * more than two values: class => key => the values. v2 answers, takes and
     * filters them as a number. v1 has the boolean in a release, so the
     * column keeps its type (#4049). A new column of this kind is not a
     * tinyint(1), and needs no entry.
     */
    const NUMBERS = ['task' => ['diskselect' => [0, 1, 2]]];
    /**
     * Columns that no code reads or writes, so v2 does not have them.
     */
    const HIDDEN = ['plugin' => ['pAnon5'], 'task' => ['NFSFailures']];
    /**
     * The lists of related values an object carries: v2 name => where they
     * are. `class` is the association class, `owner` its field for this
     * object, `value` its field for the related one, `where` an extra filter,
     * `body` the key the write services read, `node` the class to check
     * against the caller's sites. `mode` is READ_ONLY for a list that another
     * path writes. `rows` is true for a list whose members V2Members writes
     * through the v1 services of the join rows, with their permissions.
     *
     * Each relation has one writer (ADR 0050).
     */
    const RELATIONS = [
        'host' => [
            'macs' => ['class' => 'macaddressassociation', 'owner' => 'hostID', 'value' => 'mac', 'body' => 'macs'],
            'snapinIds' => ['class' => 'snapinassociation', 'owner' => 'hostID', 'value' => 'snapinID', 'body' => 'snapins', 'node' => 'snapin'],
            'printerIds' => ['class' => 'printerassociation', 'owner' => 'hostID', 'value' => 'printerID', 'body' => 'printers', 'node' => 'printer'],
            'moduleIds' => ['class' => 'moduleassociation', 'owner' => 'hostID', 'value' => 'moduleID', 'body' => 'modules', 'node' => 'module', 'where' => ['state' => 1], 'mode' => self::READ_ONLY],
            'groupIds' => ['class' => 'groupassociation', 'owner' => 'hostID', 'value' => 'groupID', 'body' => 'groups', 'node' => 'group', 'mode' => self::READ_ONLY],
        ],
        'group' => [
            'hostIds' => ['class' => 'groupassociation', 'owner' => 'groupID', 'value' => 'hostID', 'body' => 'hosts', 'node' => 'host'],
            'snapinIds' => ['class' => 'groupsnapinassociation', 'owner' => 'groupID', 'value' => 'snapinID', 'body' => 'snapins', 'node' => 'snapin'],
            'printerIds' => ['class' => 'groupprinterassociation', 'owner' => 'groupID', 'value' => 'printerID', 'body' => 'printers', 'node' => 'printer'],
            'moduleIds' => ['class' => 'groupmoduleassociation', 'owner' => 'groupID', 'value' => 'moduleID', 'body' => 'modules', 'node' => 'module'],
        ],
        'image' => [
            'storageGroupIds' => ['class' => 'imageassociation', 'owner' => 'imageID', 'value' => 'storagegroupID', 'body' => 'storagegroups', 'node' => 'storagegroup'],
        ],
        'snapin' => [
            'storageGroupIds' => ['class' => 'snapingroupassociation', 'owner' => 'snapinID', 'value' => 'storagegroupID', 'body' => 'storagegroups', 'node' => 'storagegroup'],
        ],
        'usergroup' => [
            'userIds' => ['class' => 'usergroupmember', 'owner' => 'usergroupID', 'value' => 'userID', 'body' => 'users', 'node' => 'user', 'rows' => true],
            'roleIds' => ['class' => 'roleusergroupassociation', 'owner' => 'usergroupID', 'value' => 'roleID', 'body' => 'roles', 'node' => 'role', 'rows' => true],
        ],
        'role' => [
            'userIds' => ['class' => 'roleuserassociation', 'owner' => 'roleID', 'value' => 'userID', 'body' => 'users', 'node' => 'user', 'rows' => true],
        ],
        'multicastsession' => [
            'taskIds' => ['class' => 'multicastsessionassociation', 'owner' => 'msID', 'value' => 'taskID', 'body' => 'tasks', 'node' => 'task', 'mode' => self::READ_ONLY],
        ],
    ];
    /**
     * Where each read-only list is written: class => list => the sentence of
     * the document.
     */
    const READ_ONLY_LISTS = [
        'host' => [
            'moduleIds' => 'The modules a /module-associations row turns on for this host.',
            'groupIds' => 'The groups of the host. `hostIds` of a group writes them.',
        ],
        'multicastsession' => ['taskIds' => 'The tasks in the session. A task start adds them.'],
    ];
    /**
     * Body keys of the write services that no field table holds.
     */
    const BODY_NAMES = [
        'primac' => 'macs',
        'mac' => 'macs',
        V2Service::UPLOAD_SOURCE => V2Service::UPLOAD_FIELD,
    ];
    /**
     * A MAC address in a request, as a JSON Schema pattern.
     */
    const MAC_PATTERN = '^[0-9A-Fa-f]{2}(:[0-9A-Fa-f]{2}){5}$';
    /**
     * A column whose value is a JSON number with decimals.
     */
    const DECIMAL_PATTERN = '/^(decimal|numeric|float|double)/i';
    /**
     * References whose table another field of the row names, so no foreign key
     * can say it: class => field, the field that decides, and the table and
     * id column for each of its values.
     */
    const REFERENCES_BY_TYPE = [
        'scheduledtask' => [
            'field' => 'hostID', 'by' => 'isGroupTask',
            // Any other text is true (ScheduledTask::isGroupBased()).
            'tables' => ['' => ['hosts', 'hostID'], '0' => ['hosts', 'hostID'], '*' => ['groups', 'groupID']],
        ],
        'bundleitem' => [
            'field' => 'itemID', 'by' => 'type',
            'tables' => [
                'software' => ['software', 'swID'],
                'snapin' => ['snapins', 'sID'],
                'printer' => ['printers', 'pID'],
                'certificate' => ['certificates', 'certID'],
            ],
        ],
    ];
    /**
     * The field that holds the entity tag of the object: the value of the ETag
     * header, quotes included, before a web server changes it.
     */
    const TAG_FIELD = 'etag';
    /**
     * The writable fields and lists of ids that core classes got after the
     * freeze of v2: class => v2 names. A PUT may leave one out, and then keeps
     * its value. Without an entry here, a new column breaks every client that
     * sends a PUT (ADR 0050). It does not help a create: a new field that a
     * POST must hold needs a new version. tests/openapi-versioned-frozen.test.php fails
     * until it has one. A plugin declares its own with `v2Added` in
     * API_CLASS_POLICY.
     *
     * @var array<string, string[]>
     */
    const ADDED = [
        'hardwaremodel' => ['ipxeDriver'],
        'regprofile' => ['shutdown'],
        'storagenode' => ['replicationIp', 'replicationFallback'],
    ];
    /**
     * Fields that a create takes and that no answer has: class => v2 name => the
     * key of the write service and the schema. They are no secret, unlike a
     * WRITE_ONLY field. An edit refuses them as unknown.
     */
    const CREATE_FIELDS = [
        'image' => [
            'automaticStoragePool' => [
                'key' => 'automaticStoragePool',
                'schema' => [
                    'type' => 'boolean',
                    'description' => 'true lets FOG choose the storage pool one time, when the image is created. '
                        . 'FOG takes the pool with the most free space above its minimum. '
                        . 'It looks at the master node of the primary storage group. '
                        . 'The answer is a 409 `storage_pool.conflict` when no storage pool can take the image. '
                        . 'It is the same when the node or its pools change before the save. Nothing is saved then. '
                        . '`GET /images/{id}/pools` shows the result. Do not send it with a `storagePoolId`.',
                ],
            ],
            'storagePoolId' => [
                'key' => 'storagePoolID',
                'schema' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'nullable' => true,
                    'description' => 'The storage pool of the new image, on the master node of the primary storage group. '
                        . 'null is the default pool. A create without this field and without '
                        . '`automaticStoragePool` uses it too. The other storage nodes use their own default pool.',
                ],
            ],
        ],
    ];
    /**
     * The field tables built so far, by class.
     *
     * @var array
     */
    private static $_fields = [];
    /**
     * The declared foreign keys, by child table. Null until first read.
     *
     * @var array|null
     */
    private static $_constraints = null;
    /**
     * The class of each table. Null until first read.
     *
     * @var array|null
     */
    private static $_classes = null;
    /**
     * The fields of a class: v2 name => key, definition, mode, nullable,
     * parent (the table and column a declared foreign key points at),
     * required (a create must send it), computed (the answer is not the stored
     * value), schema (its JSON schema, when the column does not say it), flag
     * (whether FLAGS has it), names (its entry of NAMED, or null) and numbers
     * (its entry of NUMBERS, or null).
     *
     * A service class shows only the fields V2Service::SHOWN lists.
     *
     * A field that is secret and server-owned is not listed: a client can
     * neither read nor write it.
     *
     * @param string $class The lowercased class.
     *
     * @return array
     */
    public static function fields($class)
    {
        if (isset(self::$_fields[$class])) {
            return self::$_fields[$class];
        }
        $vars = RouteRead::_classVars($class);
        $table = (string)($vars['databaseTable'] ?? '');
        $server = array_merge(
            ['id'],
            (array)($vars['databaseFieldsToIgnore'] ?? []),
            RouteFieldPolicy::serverOwnedFields($class)
        );
        // A scoped field is no secret: rows() answers it, or null.
        $secret = array_diff(
            RouteFieldPolicy::unfilterableFields($class),
            RouteFieldPolicy::SCOPED_FIELDS[$class] ?? []
        );
        $parents = self::_parents($table);
        $shown = V2Service::SHOWN[$class] ?? null;
        $computed = V2Service::computed($class);
        $needed = array_merge(
            V2Service::REQUIRED[$class] ?? (array)($vars['databaseFieldsRequired'] ?? []),
            RouteFieldPolicy::EXPLICIT_NONE[$class] ?? []
        );
        $keys = array_keys((array)$vars['databaseFields']);
        $fields = [];
        foreach ((array)$vars['databaseFields'] as $key => $column) {
            if ((null !== $shown && !isset($shown[$key])) || in_array($key, self::HIDDEN[$class] ?? [], true)) {
                continue;
            }
            $flag = in_array($key, self::FLAGS[$class] ?? [], true);
            $mode = $shown[$key] ?? self::MODES[$class][$key] ?? self::WRITABLE;
            $serverOwned = in_array($key, $server, true);
            if (in_array($key, $secret, true)) {
                if ($serverOwned) {
                    continue;
                }
                $mode = self::WRITE_ONLY;
            } elseif ($serverOwned) {
                $mode = self::READ_ONLY;
            }
            $definition = (string)self::columnType($table, (string)$column);
            $numbers = self::NUMBERS[$class][$key] ?? null;
            if (null !== $numbers) {
                $definition = (string)preg_replace('/^tinyint\(1\)/i', 'tinyint(4)', $definition);
            }
            $names = self::NAMED[$class][$key] ?? self::_declaredValues($class, $key, $definition);
            $name = self::_name($class, $key, $keys);
            if (isset($fields[$name])) {
                // Only a plugin model can get here: a test pins the core names.
                error_log(sprintf('FOG API v2: two fields of %s have the name %s. The second is %s.', $class, $name, strtolower($key)));
                $name = strtolower($key);
            }
            $fields[$name] = [
                'key' => $key,
                'definition' => $definition,
                'mode' => $mode,
                'schema' => $computed[$key] ?? null,
                'computed' => array_key_exists($key, $computed),
                'flag' => $flag,
                'names' => $names,
                'numbers' => $numbers,
                // A computed value with the type of its column is null when
                // it is not shown. One with a schema of its own says it
                // there. NULL is off in a flag, and has a name in a named
                // column.
                'nullable' => array_key_exists($key, $computed)
                    ? null === $computed[$key] || !empty($computed[$key]['nullable'])
                    : !$flag && null === $names && self::WRITE_ONLY !== $mode && V1Shape::nullable($definition),
                'parent' => $parents[$column] ?? null,
                // A NOT NULL reference has no default that exists.
                'required' => self::READ_ONLY !== $mode
                    && (in_array($key, $needed, true)
                    || (isset($parents[$column]) && !V1Shape::nullable($definition))),
            ];
        }
        // A computed value with no column of its own.
        foreach (array_diff_key($computed, (array)$vars['databaseFields']) as $key => $schema) {
            $fields[self::_name($class, $key, $keys)] = [
                'key' => $key, 'definition' => '', 'mode' => self::READ_ONLY, 'schema' => $schema, 'computed' => true,
                'flag' => false, 'names' => null, 'numbers' => null, 'nullable' => false, 'parent' => null, 'required' => false,
            ];
        }
        // Only where If-Match is read (V2Routes::hasTag()).
        if (V2Routes::hasTag($class)) {
            if (isset($fields[self::TAG_FIELD])) {
                // Only a plugin model can get here, as above.
                error_log(sprintf('FOG API v2: the field %s of %s is not shown. The entity tag has that name.', self::TAG_FIELD, $class));
            }
            $fields[self::TAG_FIELD] = [
                'key' => self::TAG_FIELD, 'definition' => '', 'mode' => self::READ_ONLY,
                'schema' => [
                    'type' => 'string',
                    'description' => 'The entity tag of the object, with its double quotes. Send it as it is in If-Match. '
                        . 'It is the ETag header before a web server changes it for a compressed answer. '
                        . 'In the body of a PUT or a PATCH it works as an If-Match.',
                    'example' => '"9f2c1d5e7a8b4c3d9f2c1d5e7a8b4c3d"',
                ],
                'computed' => true, 'flag' => false, 'names' => null, 'numbers' => null, 'nullable' => false, 'parent' => null, 'required' => false,
            ];
        }

        return self::$_fields[$class] = $fields;
    }
    /**
     * The names a PUT must hold: every writable field and list of ids, but
     * not one that was added after the freeze.
     *
     * @param string $class The lowercased class.
     *
     * @return string[]
     */
    public static function neededByPut($class)
    {
        $modes = array_map(
            static function (array $item) {
                return $item['mode'] ?? self::WRITABLE;
            },
            self::fields($class) + self::relations($class)
        );

        return array_values(
            array_diff(
                array_keys($modes, self::WRITABLE, true),
                (self::ADDED + [$class => []])[$class],
                Route::apiClassPolicy($class)['v2Added']
            )
        );
    }
    /**
     * The names a plugin declares for the values of a column (v2Values), in
     * the shape of NAMED. A declaration that cannot be read, written and
     * filtered is logged and not used.
     *
     * @param string $class      The class.
     * @param string $key        The model's key.
     * @param string $definition The definition of the column.
     *
     * @return array|null
     */
    private static function _declaredValues($class, $key, $definition)
    {
        $map = Route::apiClassPolicy($class)['v2Values'][$key] ?? null;
        if (null === $map) {
            return null;
        }
        // PHP makes a number of the key '1', so a name cannot be one.
        $valid = is_array($map) && [] !== $map && 1 === preg_match('/^(var)?char|^enum|text/i', $definition);
        $seen = [];
        foreach ($valid ? $map : [] as $name => $texts) {
            $valid = $valid && is_string($name) && '' !== $name && is_array($texts) && [] !== $texts
                && $texts === array_values(array_filter($texts, 'is_string')) && [] === array_intersect($texts, $seen);
            $seen = array_merge($seen, (array)$texts);
        }
        if (!$valid) {
            error_log(
                sprintf(
                    'FOG API v2: the v2Values of %s of %s is not used: each name is a word with a list of stored texts, no text has two names, and the column holds text.',
                    $key,
                    $class
                )
            );

            return null;
        }

        return $map;
    }
    /**
     * The v2 name of a field: the one a plugin declares for it, else the one
     * V2Name makes. The id keeps its name, and a declaration cannot take the
     * key or a name of another field, or the name of the tag.
     *
     * @param string $class The lowercased class.
     * @param string $key   The key of the model.
     * @param array  $keys  Every key of the model.
     *
     * @return string
     */
    private static function _name($class, $key, array $keys)
    {
        $name = V2Name::field($key);
        $all = Route::apiClassPolicy($class)['v2Fields'];
        $declared = $all[$key] ?? null;
        if (null === $declared || $name === $declared) {
            return $name;
        }
        $others = array_diff($keys, [$key]);
        unset($all[$key]);
        $taken = array_merge([self::TAG_FIELD], $others, array_map([V2Name::class, 'field'], $others), array_values($all));
        if ('id' !== $key && is_string($declared) && V2Name::isFieldName($declared) && !in_array($declared, $taken, true)) {
            return $declared;
        }
        error_log(
            sprintf(
                'FOG API v2: the v2Fields name of %s.%s is not used: %s is not camelCase, or another field has it. The id keeps its name.',
                $class,
                $key,
                json_encode($declared)
            )
        );

        return $name;
    }
    /**
     * The declared foreign keys of a table: column => [table, column].
     *
     * @param string $table The table.
     *
     * @return array
     */
    private static function _parents($table)
    {
        if (null === self::$_constraints) {
            self::$_constraints = [];
            foreach (require dirname(__DIR__, 2) . '/commons/schema-constraints.php' as $key) {
                if (!empty($key['enabled'])) {
                    self::$_constraints[$key['child']][$key['column']] = [$key['parent'], $key['pcolumn']];
                }
            }
        }

        return self::$_constraints[$table] ?? [];
    }
    /**
     * The first id that names no object the caller may use, or null.
     *
     * An id of another site's object reads the same as one that does not
     * exist, so the answer does not say which ids are in use. The rules are
     * the ones a read of the object has.
     *
     * @param array $parent The table and its id column.
     * @param array $ids    The ids the client sent.
     * @param array $had    The ids that the object had already.
     * @param array $read   The ids that the first write of this request found
     *                      there. A refusal now would come after that write.
     * @param string $for   The lowercased class of the object.
     *
     * @return int|null
     */
    public static function missing(array $parent, array $ids, array $had = [], array $read = [], $for = '')
    {
        list($table, $column) = $parent;
        $marks = [];
        foreach (array_values($ids) as $i => $id) {
            $marks['id' . $i] = (int)$id;
        }
        $rows = (array)Route::$DB->query(
            sprintf(
                'SELECT `%2$s` FROM `%1$s` WHERE `%2$s` IN (:%3$s)',
                $table,
                $column,
                implode(', :', array_keys($marks))
            ),
            [],
            $marks
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $found = array_map('intval', array_column($rows, $column));
        $class = self::_classOf($table);
        $kept = array_intersect($found, $read);
        if ('' !== $class) {
            $found = V2Scope::visibleIds($class, $found);
            $found = array_filter($found, static function ($id) use ($class) {
                return self::_ownerInScope($class, $id);
            });
            // A plugin that answers only this hook is not in visibleIds(). The
            // write services ask it for these classes too, and answer a 404.
            // They ask nothing for the others, so those stay accepted (#4165).
            if ((in_array($class, Route::REFERENCE_SCOPE_FIELDS, true)
                || ('storagegroup' === $class && isset(RouteEntityWrite::PLACED[$for])))
                && FOGBase::$HookManager->hasListeners('OBJECT_SCOPE_CHECK')
            ) {
                $found = array_filter($found, static function ($id) use ($class, $had) {
                    return in_array($id, $had, true) || Authorization::objectInScope($class, $id);
                });
            }
        }

        return array_values(array_diff($marks, $found, $kept))[0] ?? null;
    }
    /**
     * The class that a table holds, or ''.
     *
     * @param string $table The table.
     *
     * @return string
     */
    private static function _classOf($table)
    {
        if (null === self::$_classes) {
            self::$_classes = [];
            foreach (Route::$validClasses as $class) {
                self::$_classes[(string)(RouteRead::_classVars($class)['databaseTable'] ?? '')] = strtolower($class);
            }
        }

        return self::$_classes[$table] ?? '';
    }
    /**
     * Whether the host or group that owns a row is one the caller may see.
     *
     * @param string $class The lowercased class.
     * @param int    $id    The id.
     *
     * @return bool
     */
    private static function _ownerInScope($class, $id)
    {
        if (null === Authorization::scopedObjectIDs('host')
            && null === Authorization::scopedObjectIDs('group')
        ) {
            return true;
        }
        $row = RouteRead::_newEntity($class, $id);
        $classVars = RouteRead::_classVars($class);
        try {
            RouteQuery::_assertReadRowInScope($row, $class, $classVars, true);
        } catch (RouteProblem $e) {
            return false;
        }
        if (!V2Scope::visible($class, $id)) {
            return false;
        }
        if ('multicastsession' !== $class) {
            return true;
        }
        // A session belongs to the host of each task in it. One with no task
        // host is only a caller's of its own site, as for its edit and delete.
        foreach (RouteTasking::_rowHosts($class, $classVars, $row) as $host) {
            if (!Authorization::objectInScope('host', $host)) {
                return false;
            }
        }

        return true;
    }
    /**
     * The related lists of a class.
     *
     * @param string $class The lowercased class.
     *
     * @return array
     */
    public static function relations($class)
    {
        return self::RELATIONS[$class] ?? [];
    }
    /**
     * The v2 names `fields` may use: every field a client can read.
     *
     * @param string $class The lowercased class.
     *
     * @return array
     */
    public static function readable($class)
    {
        return array_keys(
            array_filter(
                self::fields($class),
                static function (array $field) {
                    return self::WRITE_ONLY !== $field['mode'];
                }
            )
        );
    }
    /**
     * The v2 names a filter may use: a readable field that answers its stored
     * value. A filter on a scoped field would find a value that the answer
     * hides.
     *
     * @param string $class The lowercased class.
     *
     * @return array
     */
    public static function filterable($class)
    {
        $fields = self::fields($class);
        $scoped = RouteFieldPolicy::SCOPED_FIELDS[$class] ?? [];

        return array_values(
            array_filter(
                self::readable($class),
                static function ($name) use ($fields, $scoped) {
                    return !$fields[$name]['computed'] && !in_array($fields[$name]['key'], $scoped, true);
                }
            )
        );
    }
    /**
     * How a column sorts, as FOGManagerController::sortExpression() reads it.
     *
     * @param string $definition The column definition.
     *
     * @return string `text`, `name`, `blank`, or '' for the column itself.
     */
    public static function sortKind($definition)
    {
        if (1 === preg_match('/^(tiny|medium|long)?text\b/i', (string)$definition)) {
            return 'text';
        }

        if (1 === preg_match('/^(enum|set)\b/i', (string)$definition)) {
            return 'name';
        }

        return V1Shape::nullable($definition) && 1 === preg_match('/^(var)?char\b/i', (string)$definition) ? 'blank' : '';
    }
    /**
     * The v2 names a list can be sorted by.
     *
     * A cursor compares a stored value, so the column must hold one that is
     * never null. RouteQuery::_cursorPlan() refuses the others. A text and an
     * enum sort by an expression that is never null: see sortKind().
     *
     * @param string $class The lowercased class.
     *
     * @return array
     */
    public static function sortable($class)
    {
        $fields = self::fields($class);

        // A masked value would be readable from the order of the rows.
        $hidden = RouteFieldPolicy::_hiddenValueFields($class);

        return array_values(
            array_filter(
                self::filterable($class),
                static function ($name) use ($fields, $hidden) {
                    if (in_array($fields[$name]['key'], $hidden, true)) {
                        return false;
                    }
                    $definition = $fields[$name]['definition'];

                    return 'id' === $name
                        || ('' !== $definition
                        && ('' !== self::sortKind($definition) || !V1Shape::nullable($definition))
                        && 1 !== preg_match('/^(tiny|medium|long)?blob\b/i', $definition));
                }
            )
        );
    }
    /**
     * Shapes stored rows for the client.
     *
     * @param string     $class The lowercased class.
     * @param array      $rows  The rows, keyed by the model's field names.
     * @param array|null $only  The v2 names to answer, or null for all.
     * @param array      $tags  What tags() answered. A row that is not in it
     *                          has no tag field.
     * @param array|null $room  See V2Service::shape().
     *
     * @return array A list of objects, in the order of the rows.
     */
    public static function rows($class, array $rows, $only = null, array $tags = [], &$room = null)
    {
        $ctx = RoutePrefixShim::_v1Context();
        $lists = self::_relatedValues($class, array_column($rows, 'id'), $only);
        $rows = V2Service::shape($class, $rows, $only, $room);
        $out = [];
        foreach ($rows as $row) {
            // The one strip for every secret, a masked setting included. A
            // key it removes answers null.
            $row = RouteFieldPolicy::stripSensitive($class, (array)$row);
            $object = [];
            foreach (self::fields($class) as $name => $field) {
                if (self::WRITE_ONLY === $field['mode']
                    || (null !== $only && !in_array($name, $only, true))
                ) {
                    continue;
                }
                if (self::TAG_FIELD === $name) {
                    if (isset($tags[(int)$row['id']])) {
                        $object[$name] = $tags[(int)$row['id']];
                    }
                    continue;
                }
                $stored = $row[$field['key']] ?? null;
                if ($field['flag'] || null !== $field['names']) {
                    $object[$name] = self::shown($field, $stored);
                    continue;
                }
                $value = V1Shape::value($stored, $field['definition'], $ctx);
                $object[$name] = is_numeric($value) && 1 === preg_match(self::DECIMAL_PATTERN, $field['definition'])
                    ? (float)$value
                    : $value;
            }
            foreach ($lists as $name => $byOwner) {
                $object[$name] = $byOwner[(int)$row['id']] ?? [];
            }
            $out[] = $object;
        }

        return $out;
    }
    /**
     * What a FLAGS or NAMED field answers for a stored value. A stored text
     * with no name answers itself.
     *
     * @param array $field  One entry of fields().
     * @param mixed $stored The stored value.
     *
     * @return bool|string
     */
    public static function shown(array $field, $stored)
    {
        $stored = (string)$stored;
        if ($field['flag']) {
            return !in_array($stored, self::FLAG_OFF, true);
        }
        foreach ($field['names'] as $name => $texts) {
            if (in_array($stored, $texts, true)) {
                return $name;
            }
        }

        return $stored;
    }
    /**
     * The kind of value a filter on a field takes: a key of
     * V2Routes::FILTER_KINDS.
     *
     * @param array $field One entry of fields().
     *
     * @return string
     */
    public static function filterKind(array $field)
    {
        if (null !== $field['names']) {
            return 'Name';
        }
        $kinds = [
            V1Shape::BOOL => 'Boolean',
            V1Shape::INT => 'Integer',
            V1Shape::DATE => 'Day',
            V1Shape::OTHER => 'Text',
            V1Shape::UNKNOWN => 'Text',
        ];

        return $field['flag'] ? 'Boolean' : $kinds[V1Shape::kind($field['definition'])] ?? 'Date';
    }
    /**
     * The values a text field can have, or null when any text goes.
     *
     * The document names them, and body() refuses another one. A write may
     * use every value the server writes, so each list is the whole one, from
     * the constants of the code that writes it. An enum column and a rule of
     * the v1 services are not here: the v1 schema has them.
     *
     * @param string $class The lowercased class.
     * @param string $name  The v2 name.
     *
     * @return array|null
     */
    public static function values($class, $name)
    {
        $field = self::fields($class)[$name];
        if (null !== $field['names']) {
            return array_keys($field['names']);
        }
        $values = self::_sets($class)[$name] ?? null;
        // A column that can be empty, as well as one of the values. A
        // read-only column that can be null is null, not empty.
        if (null !== $values
            && !in_array('', $values, true)
            && (false !== strpos($field['definition'], "DEFAULT ''")
            || ($field['nullable'] && self::READ_ONLY !== $field['mode']))
        ) {
            array_unshift($values, '');
        }

        return $values;
    }
    /**
     * The value sets of one class: v2 field => the values.
     *
     * By class, so a request loads the constants of its own class only.
     *
     * @param string $class The lowercased class.
     *
     * @return array
     */
    private static function _sets($class)
    {
        switch ($class) {
            case 'agentenrolltoken':
                return ['state' => Token::STATES];
            case 'agentwake':
                return [
                    'status' => array_merge(
                        [WakeRelay::STATUS_PENDING],
                        WakeRelay::STATUSES,
                        [WakeRelay::STATUS_EXPIRED]
                    ),
                ];
            case 'bundleitem':
                return ['type' => BundleItem::TYPES, 'state' => Software::STATES];
            case 'filedeletequeue':
                // save() stores the type with a capital.
                return ['pathType' => array_map('ucfirst', FileDeleteQueue::PATH_TYPES)];
            case 'groupsoftwareassociation':
            case 'softwareassociation':
                return ['state' => Software::STATES];
            case 'history':
                return [
                    'type' => [
                        History::TYPE_UPDATE,
                        History::TYPE_UPDATE_FAILED,
                        History::TYPE_DELETE,
                        History::TYPE_DELETE_FAILED,
                        History::TYPE_LOG,
                    ],
                ];
            case 'host':
                return [
                    'printerLevel' => Resolver::PRINTER_LEVELS,
                    'pingMethod' => [Ping::METHOD_ICMP, Ping::METHOD_TCP],
                    'sbState' => SecureBootState::all(),
                    'sbEnrollVia' => HostManagement::SB_ENROLL_VIA,
                    'agentUpdateState' => [
                        Update::STATE_NONE,
                        Update::STATE_OK,
                        Update::STATE_PENDING,
                        Update::STATE_REFUSED,
                        Update::STATE_CANNOT,
                    ],
                    'authFailCode' => Host::AUTH_FAIL_CODES,
                    'softwareLevel' => SoftwareSet::LEVELS,
                    'biosExit' => Setting::EXIT_TYPES,
                    'efiExit' => Setting::EXIT_TYPES,
                ];
            case 'hostdirectory':
                return ['kind' => DirectoryFacts::KINDS];
            case 'hostspooler':
                return ['subsystem' => PrinterFacts::SUBSYSTEMS];
            case 'hostusersession':
                return ['endReason' => array_merge(UserSessions::AGENT_END_REASONS, [UserSessions::END_INFERRED])];
            case 'imagearchive':
                return ['state' => ImageArchive::STATES];
            case 'imagerestore':
                return ['state' => ImageRestore::STATES, 'checked' => ImageRestore::CHECKED];
            case 'printer':
                return ['config' => Printer::TYPES];
            case 'scheduledtask':
                return ['type' => ScheduledTask::TYPES];
            case 'snapin':
                return ['os' => Snapin::OSES];
            case 'snapintask':
                return [
                    'status' => array_merge(
                        Snapins::SNAPIN_OUTCOMES,
                        array_diff(Snapins::STATUSES, [Snapins::STATUS_RAN])
                    ),
                ];
            case 'software':
                return [
                    'state' => Software::STATES,
                    'backend' => array_keys(Software::BACKENDS),
                    'detectType' => Software::DETECT_TYPES,
                ];
            case 'certificatestatus':
                return ['status' => CertificateSet::STATUSES];
            case 'softwarestatus':
                return ['status' => array_merge(SoftwareSet::STATUSES, Snapins::OUTCOMES)];
            case 'tasklog':
                return ['type' => [TaskLog::TYPE_STATE, TaskLog::TYPE_ERROR, TaskLog::TYPE_WARNING]];
            case 'usertracking':
                return [
                    'action' => array_map(
                        'strval',
                        [UserTracking::ACTION_LOGOUT, UserTracking::ACTION_LOGIN, UserTracking::ACTION_SERVICE_START]
                    ),
                ];
            case 'webhookdelivery':
                return ['state' => WebhookDelivery::STATES];
            case 'webhookendpoint':
                // What an endpoint may ask for. An event may be any wire name.
                return [
                    'events' => array_merge(Endpoints::WIRE_NAMES, [Endpoints::WIRE_PREFIX]),
                    'apiVersion' => WebhookEndpoint::API_VERSIONS,
                ];
            case 'webhookevent':
                return ['wireName' => array_merge(Endpoints::WIRE_NAMES, [Endpoints::TEST_WIRE])];
        }

        return [];
    }
    /**
     * Shapes one loaded object.
     *
     * @param string $class  The lowercased class.
     * @param object     $entity The loaded object.
     * @param array      $tags   What tags() answered, or nothing for no tag field.
     *
     * @return array
     */
    public static function one($class, $entity, array $tags = [])
    {
        // Every column: a computed value can read one that is not shown.
        $row = [];
        foreach (array_keys((array)RouteRead::_classVars($class)['databaseFields']) as $key) {
            $row[$key] = RouteFieldPolicy::shownValue($class, $entity, $key);
        }

        return self::rows($class, [$row], null, $tags)[0];
    }
    /**
     * The related values of many objects, with one query for each list.
     *
     * @param string     $class The lowercased class.
     * @param array      $ids   The object ids.
     * @param array|null $only  The v2 names to answer, or null for all.
     *
     * @return array v2 name => object id => list of values.
     */
    private static function _relatedValues($class, array $ids, $only = null)
    {
        $out = [];
        foreach (self::relations($class) as $name => $relation) {
            if (null !== $only && !in_array($name, $only, true)) {
                continue;
            }
            $out[$name] = [];
            if (!count($ids)) {
                continue;
            }
            $macs = 'macaddressassociation' === $relation['class'];
            $rows = Route::getIds(
                $relation['class'],
                [$relation['owner'] => $ids] + ($relation['where'] ?? []),
                array_merge(['id', $relation['owner'], $relation['value']], $macs ? ['primary'] : []),
                'AND',
                'id'
            );
            if (isset($relation['node'])) {
                $seen = array_flip(
                    V2Scope::visibleIds(
                        $relation['node'],
                        array_column($rows, $relation['value'])
                    )
                );
                $rows = array_filter(
                    $rows,
                    static function ($row) use ($seen, $relation) {
                        return isset($seen[$row[$relation['value']]]);
                    }
                );
            }
            foreach ($rows as $row) {
                $owner = (int)$row[$relation['owner']];
                $value = $macs ? (string)$row['mac'] : (int)$row[$relation['value']];
                // The first MAC of a host is its primary one.
                if ($macs && '1' === (string)$row['primary']) {
                    $out[$name][$owner] = array_merge([$value], $out[$name][$owner] ?? []);
                    continue;
                }
                $out[$name][$owner][] = $value;
            }
        }

        return $out;
    }
    /**
     * The entity tags of stored objects, with their related lists.
     *
     * Made from the stored rows and not from loaded models, so a page of a
     * list costs one query more. The v2 body also holds the lists, so a changed
     * list must change the tag. A computed value can change while the row stays
     * the same (an image verification expires), so it is covered too.
     *
     * Read the tags before the body they go with. A change between the two then
     * gives an old tag, which If-Match refuses. The other order hides it.
     *
     * @param string $class The lowercased class.
     * @param array  $ids   The object ids.
     *
     * @return array id => the tag with its quotes. An id with no row is not
     *               there.
     */
    public static function tags($class, array $ids)
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!count($ids)) {
            return [];
        }
        $vars = RouteRead::_classVars($class);
        $select = [];
        foreach ((array)$vars['databaseFields'] as $key => $column) {
            $select[] = sprintf('`%s` AS `%s`', $column, $key);
        }
        $rows = self::$DB->link()->query(
            sprintf(
                'SELECT %s FROM `%s` WHERE `%s` IN (%s)',
                implode(', ', $select),
                $vars['databaseTable'],
                $vars['databaseFields']['id'],
                implode(', ', $ids)
            )
        )->fetchAll(\PDO::FETCH_ASSOC);
        $lists = self::_relatedValues($class, $ids);
        $shown = isset(V2Service::SHOWN[$class]) ? self::rows($class, $rows) : [];
        $out = [];
        foreach ($rows as $i => $row) {
            $id = (int)$row['id'];
            $parts = [$row, []];
            foreach ($lists as $name => $byOwner) {
                $parts[1][$name] = $byOwner[$id] ?? [];
            }
            if (isset($shown[$i])) {
                $parts[] = $shown[$i];
            }
            $out[$id] = '"' . substr(
                hash_hmac(
                    'sha256',
                    (string)json_encode($parts, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                    ETag::key()
                ),
                0,
                32
            ) . '"';
        }

        return $out;
    }
    /**
     * The answer that shows one stored object, with its tag.
     *
     * @param string $class The lowercased class.
     * @param int    $id    The id.
     *
     * @return array
     */
    public static function answer($class, $id)
    {
        // The tag first: see tags().
        $tags = V2Routes::hasTag($class) ? self::tags($class, [$id]) : [];

        return self::one($class, RouteRead::_newEntity($class, $id), $tags);
    }
    /**
     * Turns a request body into the body the write services read.
     *
     * Every problem of the body is collected, so one answer names them all.
     *
     * @param string      $class   The lowercased class.
     * @param object      $body    The decoded body.
     * @param object|null $entity  The stored object, or null on a create.
     * @param bool        $replace Whether every writable field must be there.
     * @param array       $read    What the object held when the request began,
     *                             when $entity was read later.
     *
     * @throws RouteProblem 422 when a field is not acceptable.
     *
     * @return object
     */
    public static function body($class, $body, $entity = null, $replace = false, array $read = [])
    {
        $fields = self::fields($class);
        $relations = self::relations($class);
        $stored = null === $entity ? [] : self::one($class, $entity);
        $given = get_object_vars($body);
        $vars = new \stdClass();
        $errors = [];
        foreach ($given as $name => $value) {
            $name = (string)$name;
            $onCreate = null === $entity ? self::CREATE_FIELDS[$class][$name] ?? null : null;
            if (null !== $onCreate) {
                $problem = self::_createFieldProblem($onCreate['schema'], $value);
                if ('' !== $problem) {
                    $errors[] = self::fieldError($name, 'validation.invalid', $problem);
                    continue;
                }
                $vars->{$onCreate['key']} = $value;
                continue;
            }
            if (!isset($fields[$name]) && !isset($relations[$name])) {
                $errors[] = self::fieldError($name, 'validation.unknown_field', _('There is no such field.'));
                continue;
            }
            // Unchanged: nothing to write and nothing to check, so a client
            // can send back what it read.
            if (array_key_exists($name, $stored) && $stored[$name] === $value) {
                continue;
            }
            if (self::READ_ONLY === ($relations[$name]['mode'] ?? '')) {
                $errors[] = self::fieldError($name, 'validation.invalid', _('Another path writes this list. It cannot be changed here.'));
                continue;
            }
            if (isset($relations[$name])) {
                $problem = self::_listProblem($relations[$name], $value, null === $entity ? null : (array)($stored[$name] ?? []));
                if ('' !== $problem) {
                    $errors[] = self::fieldError($name, 'validation.invalid', $problem);
                    continue;
                }
                if (null === $entity && !count($value)) {
                    continue;
                }
                $relation = self::fields($relations[$name]['class'])[V2Name::field($relations[$name]['value'])];
                $missing = null !== $relation['parent'] && count($value)
                    ? self::missing($relation['parent'], $value, (array)($stored[$name] ?? []), (array)($read[$name] ?? []), $class)
                    : null;
                if (null !== $missing) {
                    $errors[] = self::noReference($name, $missing);
                    continue;
                }
                if ('macs' === $name) {
                    // Stored in lowercase, and compared as text by the
                    // write service. The first one is the primary.
                    $value = array_values(array_unique(array_map('strtolower', $value)));
                    $vars->primac = $value[0];
                }
                $vars->{$relations[$name]['body']} = $value;
                continue;
            }
            $field = $fields[$name];
            if (self::READ_ONLY === $field['mode']
                || (self::CREATE_ONLY === $field['mode'] && null !== $entity)
            ) {
                // Sent back as it was read. This write can have changed the
                // answer since: an off for a user clears apiOffBy (#4226).
                if (array_key_exists($name, $read) && $read[$name] === $value) {
                    continue;
                }
                // An object can come back with its keys in another order.
                foreach ([$stored, $read] as $shown) {
                    if (is_object($value) && is_array($shown[$name] ?? null) && self::_same($shown[$name], $value)) {
                        continue 2;
                    }
                }
                $errors[] = self::fieldError($name, 'validation.invalid', _('The server sets this field. It cannot be changed.'));
                continue;
            }
            // Required, and "none" is an answer to it.
            if ((null === $value || 0 === $value)
                && in_array($field['key'], RouteFieldPolicy::EXPLICIT_NONE[$class] ?? [], true)
            ) {
                $vars->{$field['key']} = 0;
                continue;
            }
            if ($field['required'] && (null === $value || '' === $value)) {
                $errors[] = self::fieldError($name, 'validation.required', _('This field cannot be empty.'));
                continue;
            }
            list($problem, $converted) = self::_valueIn($class, $name, $value);
            // An old value that is not in the set, sent back as it was read.
            // A save replaced it since, so leave the new value.
            if ('' !== $problem && array_key_exists($name, $read) && $read[$name] === $value) {
                continue;
            }
            if ('' !== $problem) {
                $errors[] = self::fieldError($name, 'validation.invalid', $problem);
                continue;
            }
            if (null !== $field['parent'] && null !== $converted
                && (null !== self::missing($field['parent'], [$converted], [], (array)($read[$name] ?? []), $class)
                // An edition whose owner is hidden reads as a hidden image (#3571).
                || ('images' === $field['parent'][0]
                && in_array($class, RouteEntityWrite::GIVES_IMAGE, true)
                && (int)$converted !== (int)($read[$name] ?? 0)
                && !WimEdition::mayGive((int)$converted)))
            ) {
                $errors[] = self::noReference($name, $converted);
                continue;
            }
            // '' clears a nullable field in the write services, and [] a list;
            // a null there reads as a field the body left out.
            $vars->{$field['key']} = $converted ?? (null === $field['schema'] ? '' : []);
        }
        if ($replace) {
            foreach (self::neededByPut($class) as $name) {
                if (!array_key_exists($name, $given)) {
                    $errors[] = self::fieldError($name, 'validation.required', _('PUT replaces the object, so it needs every writable field. Use PATCH to change some.'));
                }
            }
        }
        // The server makes the key of the entity tags (ETag::key()). A create
        // too, so a deleted key cannot come back with a chosen value.
        if ('setting' === $class
            && isset($vars->value)
            && 0 === strcasecmp(
                trim((string)(null === $entity ? ($vars->name ?? '') : $entity->get('name'))),
                ETag::KEY_SETTING
            )
        ) {
            $errors[] = self::fieldError('value', 'validation.invalid', _('The server sets this field. It cannot be changed.'));
        }
        $error = self::_typedReference($class, $vars, $entity);
        if (null !== $error) {
            $errors[] = $error;
        }
        if ('image' === $class && !empty($vars->automaticStoragePool) && isset($vars->storagePoolID)) {
            $errors[] = self::fieldError('automaticStoragePool', 'validation.invalid', _('Send automaticStoragePool or storagePoolId, not both.'));
        }
        if (null === $entity) {
            foreach ($fields as $name => $field) {
                if ($field['required'] && !array_key_exists($name, $given)) {
                    $errors[] = self::fieldError($name, 'validation.required', _('This field is required.'));
                }
            }
        }
        if (count($errors)) {
            throw self::refuse($errors);
        }

        return $vars;
    }
    /**
     * Whether a decoded JSON value is the one that was answered. The order of
     * the members of an object says nothing.
     *
     * @param mixed $shown The answer, with objects as arrays.
     * @param mixed $value The value the client sent.
     *
     * @return bool
     */
    private static function _same($shown, $value)
    {
        $value = is_object($value) ? get_object_vars($value) : $value;
        if (!is_array($shown) || !is_array($value)) {
            return $shown === $value;
        }
        if (count($shown) !== count($value)) {
            return false;
        }
        foreach ($shown as $key => $part) {
            if (!array_key_exists($key, $value) || !self::_same($part, $value[$key])) {
                return false;
            }
        }

        return true;
    }
    /**
     * The errors[] entry for a REFERENCES_BY_TYPE id that names no object, or
     * null. Checked when the body changes the id or the field that decides.
     *
     * @param string      $class  The lowercased class.
     * @param object      $vars   The body the write services read.
     * @param object|null $entity The stored object, or null on a create.
     *
     * @return array|null
     */
    private static function _typedReference($class, $vars, $entity)
    {
        $rule = self::REFERENCES_BY_TYPE[$class] ?? null;
        if (null === $rule || (!isset($vars->{$rule['field']}) && !isset($vars->{$rule['by']}))) {
            return null;
        }
        $id = $vars->{$rule['field']} ?? ($entity ? $entity->get($rule['field']) : 0);
        $by = $vars->{$rule['by']} ?? ($entity ? $entity->get($rule['by']) : '0');
        $parent = $rule['tables'][(string)$by] ?? $rule['tables']['*'] ?? null;
        if (null === $parent || null === self::missing($parent, [$id])) {
            return null;
        }

        return self::noReference(V2Name::field($rule['field']), $id);
    }
    /**
     * A 422 that names each field it refuses.
     *
     * @param array $errors The errors[] entries.
     *
     * @return RouteProblem
     */
    public static function refuse(array $errors)
    {
        return RouteProblem::message(
            1 === count($errors)
                ? $errors[0]['field'] . ': ' . $errors[0]['message']
                : _('Some fields are not valid. The errors list names each one.'),
            HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY,
            [
                'code' => 1 === count($errors) ? $errors[0]['code'] : 'validation.failed',
                'errors' => $errors,
                // renameProblem() leaves the names: they are the client's.
                'v2' => true
            ]
        );
    }
    /**
     * One errors[] entry.
     *
     * @param string $field   The v2 name.
     * @param string $code    The problem code.
     * @param string $message The text.
     *
     * @return array
     */
    public static function fieldError($field, $code, $message)
    {
        return ['field' => $field, 'code' => $code, 'message' => $message];
    }
    /**
     * The errors[] entry for a body field that is unknown or has a wrong type.
     *
     * For a body that no table of fields describes.
     *
     * @param string $name  The name in the body.
     * @param mixed  $value The value.
     * @param array  $types The JSON types it takes. None is an unknown field.
     *
     * @return array|null The entry, or null when there is nothing wrong.
     */
    public static function typeError($name, $value, array $types)
    {
        if (!count($types)) {
            return self::fieldError((string)$name, 'validation.unknown_field', _('There is no such field.'));
        }
        // gettype() has the JSON names of the types these bodies use.
        if (in_array(gettype($value), $types, true)) {
            return null;
        }

        return self::fieldError(
            $name,
            'validation.invalid',
            sprintf(_('This field takes one of these types: %s.'), implode(', ', $types))
        );
    }
    /**
     * The errors[] entry for an id that names no object.
     *
     * @param string $name The v2 field name.
     * @param int    $id   The id.
     *
     * @return array
     */
    public static function noReference($name, $id)
    {
        return self::fieldError($name, 'validation.invalid', sprintf(_('There is no object with the id %d.'), $id));
    }
    /**
     * Checks and converts one value.
     *
     * The type, and the value set the document names. The write services
     * check the length and the range, as for v1.
     *
     * @param string $class The lowercased class.
     * @param string $name  The v2 name of the field.
     * @param mixed  $value The value the client sent.
     *
     * @return array [problem text or '', the value to store]
     */
    private static function _valueIn($class, $name, $value)
    {
        $field = self::fields($class)[$name];
        $definition = $field['definition'];
        if (null === $value) {
            return [$field['nullable'] ? '' : _('This field cannot be null.'), null];
        }
        if ($field['flag']) {
            return is_bool($value) ? ['', $value ? 1 : 0] : [_('This field takes true or false.'), null];
        }
        if (null !== $field['names']) {
            return is_string($value) && isset($field['names'][$value])
                ? ['', $field['names'][$value][0]]
                : [self::_oneOf(array_keys($field['names'])), null];
        }
        // The service checks what is in the list.
        if (null !== $field['schema']) {
            return is_array($value) ? ['', $value] : [_('This field takes a list.'), null];
        }
        switch (V1Shape::kind($definition)) {
            case V1Shape::BOOL:
                return is_bool($value) ? ['', $value ? 1 : 0] : [_('This field takes true or false.'), null];
            case V1Shape::INT:
                if (!is_int($value)) {
                    return [_('This field takes a whole number.'), null];
                }
                $values = $field['numbers']
                    ?? OpenAPI::versionedFieldSchema($class, $field['key'], $definition)['enum']
                    ?? null;

                return null === $values || in_array($value, $values, true) ? ['', $value] : [self::_oneOf($values), null];
            case V1Shape::DATE:
                return is_string($value) && $value === V1Shape::dateOut($value)
                    ? ['', $value]
                    : [_('This field takes a date, for example 2026-12-12.'), null];
            case V1Shape::DATETIME:
            case V1Shape::TIMESTAMP:
                $converted = self::instant($value, $definition);

                return null !== $converted
                    ? ['', $converted]
                    : [_('This field takes a date and time with a zone, for example 2026-12-12T14:03:00Z.'), null];
        }
        if (1 === preg_match(self::DECIMAL_PATTERN, $definition)) {
            return is_int($value) || is_float($value) ? ['', $value] : [_('This field takes a number.'), null];
        }

        if (!is_string($value)) {
            return [_('This field takes a string.'), null];
        }
        $values = self::values($class, $name)
            ?? OpenAPI::versionedFieldSchema($class, $field['key'], $definition)['enum']
            ?? null;

        return null === $values || in_array($value, $values, true) ? ['', $value] : [self::_oneOf($values), null];
    }
    /**
     * What is wrong with the value of a CREATE_FIELDS field, '' for nothing.
     *
     * @param array $schema The schema of the field: a boolean or an id.
     * @param mixed $value  The value the client sent.
     *
     * @return string
     */
    private static function _createFieldProblem(array $schema, $value): string
    {
        if ('boolean' === $schema['type']) {
            return is_bool($value) ? '' : _('This field takes true or false.');
        }

        return null === $value || (is_int($value) && $value >= $schema['minimum'])
            ? ''
            : sprintf(_('This field takes a whole number of %d or more, or null.'), $schema['minimum']);
    }
    /**
     * The text that names the values a field takes.
     *
     * @param array $values The values.
     *
     * @return string
     */
    private static function _oneOf(array $values)
    {
        return sprintf(_('This field takes one of these values: %s.'), implode(', ', array_diff($values, [''])));
    }
    /**
     * An instant as its column stores it, or null when it is not one.
     *
     * A DATETIME from before the server moved its storage to UTC is read in
     * the earlier zone (V1Shape::dateTimeOut()), so it is written in that
     * zone too. V1Shape::valueIn() writes every DATETIME in the new one.
     *
     * @param mixed  $value      The RFC 3339 text.
     * @param string $definition The column definition.
     *
     * @return string|null
     */
    public static function instant($value, $definition)
    {
        $ctx = RoutePrefixShim::_v1Context();
        if (V1Shape::DATETIME === V1Shape::kind($definition) && null !== $ctx['prior']) {
            $early = V1Shape::instantIn($value, $ctx['prior']);
            if (null !== $early && $early < $ctx['boundary']->format('Y-m-d H:i:s')) {
                return $early;
            }
        }
        list($ok, $stored) = V1Shape::operandIn($value, $definition, $ctx);

        return $ok ? $stored : null;
    }
    /**
     * Whether a list holds the members of the object: its hosts or its users.
     * It can be longer than the limit of a request, so an edit counts only the
     * ids that it adds.
     *
     * @param array $relation One entry of RELATIONS.
     *
     * @return bool
     */
    public static function isMemberList(array $relation)
    {
        return in_array($relation['node'] ?? '', ['host', 'user'], true);
    }
    /**
     * What is wrong with a related list, or ''.
     *
     * @param array      $relation One entry of RELATIONS.
     * @param mixed      $value    The value the client sent.
     * @param array|null $stored   The list the object has, or null for a new
     *                             object. A new host may have no MAC address;
     *                             a stored one keeps at least one.
     *
     * @return string
     */
    private static function _listProblem(array $relation, $value, ?array $stored)
    {
        $macs = 'macaddressassociation' === $relation['class'];
        if (!is_array($value)) {
            return $macs ? _('This field takes a list of MAC addresses.') : _('This field takes a list of ids.');
        }
        $members = null !== $stored && self::isMemberList($relation);
        $max = $macs ? Route::MACS_MAX_ITEMS : null;
        if (RouteFieldPolicy::isListTooLong($value, $members ? $stored : null, $max)) {
            return RouteFieldPolicy::listTooLongMessage($members, $max);
        }
        foreach ($value as $item) {
            if ($macs
                ? !is_string($item) || 1 !== preg_match('/' . self::MAC_PATTERN . '/D', $item)
                : !is_int($item) || $item < 1
            ) {
                return $macs
                    ? _('Each MAC address has the form 00:11:22:aa:bb:cc.')
                    : _('Each id is a whole number above 0.');
            }
        }
        if ($macs && null !== $stored && !count($value)) {
            return _('A host needs at least one MAC address.');
        }

        return '';
    }
    /**
     * Renames the fields a service named, in a finished problem.
     *
     * A service speaks the model's names. The client reads the v2 ones.
     *
     * @param array $problem The problem document.
     *
     * @return array
     */
    public static function renameProblem(array $problem)
    {
        if (isset($problem['v2'])) {
            unset($problem['v2']);

            return $problem;
        }
        $class = Problem::entity();
        $names = self::BODY_NAMES;
        foreach (self::relations($class) as $name => $relation) {
            $names[$relation['body']] = $name;
        }
        $v2 = '' === $class ? [] : self::fields($class) + self::relations($class);
        foreach ($v2 as $name => $field) {
            // A name that a plugin declared. V2Name makes the others.
            if (isset($field['key']) && $name !== V2Name::field($field['key'])) {
                $names[$field['key']] = $name;
            }
        }
        foreach (['errors', 'valid'] as $member) {
            foreach ((array)($problem[$member] ?? []) as $i => $entry) {
                $old = (string)(is_array($entry) ? ($entry['field'] ?? '') : $entry);
                if ('' === $old || isset($v2[$old])) {
                    continue;
                }
                $new = $names[$old] ?? V2Name::field($old);
                if (!is_array($entry)) {
                    $problem[$member][$i] = $new;
                    continue;
                }
                $problem[$member][$i]['field'] = $new;
                $whole = '/\b' . preg_quote($old, '/') . '\b/';
                $problem[$member][$i]['message'] = preg_replace($whole, $new, (string)($entry['message'] ?? ''));
                $problem['detail'] = preg_replace($whole, $new, (string)$problem['detail']);
            }
        }

        return $problem;
    }
}
