<?php
/**
 * Which objects Recently Deleted keeps, and how their rows relate.
 *
 * PHP version 7.4+
 *
 * @category RecyclePolicy
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;
use FOG\Db\SchemaReconciler;
use FOG\Router\Route;
use FOG\Router\RouteRead;

/**
 * The type registry and the row policy of the generic engine (#3158).
 *
 * A type is a REST class. The registry derives the types from the classes
 * themselves: every class in Route::$validClasses, plugins included, whose
 * permission node has a delete action, less the exclusions, the child
 * classes (their rows go with a parent) and the runtime classes (work that
 * is never restored). A class a plugin adds joins the registry when the
 * plugin is installed, and leaves it when the plugin is removed.
 *
 * Every registered type is on (#3158, unit 6 removed the activation gate
 * of Phase 3). A plugin cannot list its classes in CHILD, so link and
 * credential classes are also derived (_derivedChild()). The rule covers a
 * core class too: a core class that a hook routes, and that CHILD misses,
 * must not become a type with no gate in front of it.
 *
 * @category RecyclePolicy
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class RecyclePolicy extends FOGBase
{
    /**
     * The types with a policy of their own (Phase 2). The generic engine
     * does not capture them.
     *
     * @var string[]
     */
    const LEGACY = ['host', 'printer', 'pxemenuoptions'];

    /**
     * Columns a restore writes whatever the snapshot holds (D8). A restored
     * user comes back turned off, with no password and no API token: an
     * administrator sets a new password and turns the account on. A restored
     * image or snapin comes back not shared with other FOG servers: the person
     * who restores it did not choose to share it (#3089).
     *
     * @var array table => [column => value]
     */
    const RESTORE_AS = [
        'users' => ['uDisabled' => 1, 'uPass' => '', 'uAPIToken' => ''],
        'images' => ['imageAllowRemotePull' => 0],
        'snapins' => ['sAllowRemotePull' => 0]
    ];

    /**
     * A flag that only one row may hold, in the whole table or within a
     * column's value. A restored row whose flag another row holds now comes
     * back without it, and the restore notes say so. D6: a storage group
     * that gained a master keeps it. A site that became the catch-all keeps
     * it (the column is a unique key, so the restore would be refused).
     *
     * @var array table => [column, held (the flag value), restored (the
     *            value written instead), within (a column, or null)]
     */
    const YIELDS = [
        'nfsGroupMembers' => [
            'column' => 'ngmIsMasterNode', 'held' => '1', 'restored' => '0', 'within' => 'ngmGroupID'
        ],
        'sites' => ['column' => 'siteCatchAll', 'held' => '1', 'restored' => null, 'within' => null]
    ];

    /**
     * The types whose delete can queue their files (#3158, unit 4). The
     * Recently Deleted entry holds the queued rows: a restore cancels them,
     * a purge or the retention sweep releases them. Each names the root
     * column with the path, the file delete type, and the table, owner
     * column and group column of its storage groups.
     *
     * The delete of these types also cancels work: an image its tasks and
     * boot PINs, a snapin its tasks and jobs. A restore does not bring the
     * work back.
     *
     * @var array type => spec
     */
    const HELD_FILES = [
        'image' => [
            'path' => 'imagePath', 'pathtype' => 'Image',
            'groups' => ['imageGroupAssoc', 'igaImageID', 'igaStorageGroupID']
        ],
        'snapin' => [
            'path' => 'sFilePath', 'pathtype' => 'Snapin',
            'groups' => ['snapinGroupAssoc', 'sgaSnapinID', 'sgaStorageGroupID']
        ]
    ];

    /**
     * Rows a type makes for itself. The delete removes them with the
     * object, and a restore makes them again, so a snapshot neither keeps
     * nor counts them. The root column that names the row is saved empty.
     *
     * A registration profile owns one boot menu entry (#2201). Restored,
     * the profile makes the entry again, as a save does.
     *
     * @var array type => [map class => root column]
     */
    const GENERATED = [
        'regprofile' => ['pxemenuoptions' => 'rpMenuID']
    ];

    /**
     * Deletable classes that are never kept, and why (#3158 plan, D1).
     *
     * @var array class => reason
     */
    const EXCLUDED = [
        'setting' => 'A setting row is configuration that FOG Configuration owns; a deleted key is re-created by the schema or the page.',
        'tasktype' => 'Task types are seeded by the schema and keyed by number in code; a restored row could not be trusted to match the code.',
        'taskstate' => 'Task states are seeded by the schema and keyed by number in code; a restored row could not be trusted to match the code.',
        'oui' => 'The vendor prefix list is imported in bulk from the IEEE file, and a re-import restores it.',
        'notifyevent' => 'Notification events are runtime hook bookkeeping, not an object a person created.'
    ];

    /**
     * Classes whose rows belong to a parent object. They are kept inside
     * the parent's snapshot, never as an entry of their own.
     *
     * @var string[]
     */
    const CHILD = [
        'agentwake', 'bundleassociation', 'bundleitem', 'certificateassociation',
        'groupassociation', 'groupbundleassociation', 'groupcertificateassociation',
        'groupmoduleassociation', 'groupprinterassociation',
        'groupsnapinassociation', 'groupsoftwareassociation', 'hardwaremanufactureralias',
        'hardwaremodelbundleassociation', 'hardwaremodelimageassociation',
        'hardwaremodelrule',
        'hostautologout', 'hostdirectory', 'hostfactstate', 'hostnetwork',
        'hostprinter', 'hostsoftware', 'hostspooler', 'hostusersession',
        'imageassociation', 'inventory', 'ipxe', 'macaddressassociation',
        'moduleassociation', 'powermanagement', 'printerassociation',
        'rolepermission', 'roleuserassociation', 'roleusergroupassociation',
        'snapinassociation', 'snapingroupassociation', 'softwareassociation',
        'softwarestatus', 'syncpathassociation', 'usergroupmember'
    ];

    /**
     * Classes of work and records. Never restored: a snapshot counts the
     * rows it leaves out, in `omitted`.
     *
     * @var string[]
     */
    const RUNTIME = [
        'task', 'scheduledtask', 'snapinjob', 'snapintask', 'nodefailure',
        'filedeletequeue', 'multicastsession', 'multicastsessionassociation',
        'plugin', 'hookevent', 'history', 'tasklog', 'usertracking',
        // What the computers reported (#4440). They report it again.
        'certificatestatus'
    ];

    /**
     * Tables that hold a credential, or a way in. A snapshot never keeps
     * their rows. It counts them in `omitted`. A restored user has none of
     * them (D8): no API token, OAuth client, remember-me login or boot PIN.
     * Its webhook endpoints, which hold a signing secret, are left out too
     * (D7). The links to an identity come back: see IDENTITY_LINKS. The
     * restore note in RecycleBinManagement names these kinds in one
     * translated sentence: change it with this list. A transfer grant holds
     * the hash of a token that lives one hour, and the other server asks for
     * a new one (#3523), so the note does not name it.
     *
     * @var string[]
     */
    const CREDENTIAL_TABLES = [
        'apiTokens', 'oauthClients', 'userAuths', 'bootPins', 'webhookEndpoints', 'contentTransfers', 'snapinTransfers'
    ];

    /**
     * Plugin tables that link an account to an identity of a sign-in
     * provider. The copy of a user keeps them, and a restore writes them
     * back: a directory plugin never links an identity to an account that
     * exists, so without its link the user could not use the account again.
     * The copy of a provider keeps the links of all its accounts, for the
     * same reason. The copy of any other object only counts them.
     *
     * A link comes back only when its provider is provably the same one (the
     * `same` columns, kept in the copy), its account is too (ACCOUNT_PROOF),
     * and the identity is not linked to another account now. If not, the
     * restore leaves it out and says so. For an LDAP server the address is
     * the whole proof: an external ID is unique by itself, and a base or a
     * port changes for good reasons.
     *
     * @var array table => [key, user, owner (the provider id), external (the
     *            identity), provider (its table), pkey, same (columns)]
     */
    const IDENTITY_LINKS = [
        'oidcIdentity' => [
            'key' => 'oiID', 'user' => 'oiUserID', 'owner' => 'oiProviderID', 'external' => 'oiSubject',
            'provider' => 'OIDCProviders', 'pkey' => 'opID',
            // A subject has a meaning only for one issuer and client.
            'same' => ['opIssuer', 'opClientID']
        ],
        'ldapIdentity' => [
            'key' => 'liID', 'user' => 'liUserID', 'owner' => 'liServerID', 'external' => 'liExternalID',
            'provider' => 'LDAPServers', 'pkey' => 'lsID',
            'same' => ['lsAddress']
        ]
    ];

    /**
     * The most identity links the copy of one provider keeps. More would
     * use too much of the memory limit of a request, 128 MB by default. The
     * delete then works, and the copy only counts them.
     *
     * @var int
     */
    const MAX_KEPT_LINKS = 25000;

    /**
     * The most bytes of a copy that holds identity links, for the same
     * reason. A copy that fills the column (16 MB) needs 121 MB of memory.
     *
     * @var int
     */
    const MAX_LINK_COPY_BYTES = 8388608;

    /**
     * The columns that prove an account is the one a saved identity link
     * names. A user ID alone does not: a new account can have it by now, and
     * the same name and source too. The creation date tells the two apart.
     *
     * @var string[]
     */
    const ACCOUNT_PROOF = ['uName', 'uAuthSource', 'uCreateDate'];

    /**
     * Credential columns, stripped from any row a snapshot keeps. Restore
     * leaves them at the column default.
     *
     * @var array table => columns
     */
    const CREDENTIAL_COLUMNS = [
        'users' => ['uPass', 'uAPIToken'],
        'hosts' => [
            'hostADPass', 'hostADPassLegacy', 'hostProductKey', 'hostPubKey',
            'hostSecToken', 'hostSecTokenPrev'
        ]
    ];

    /**
     * Polymorphic owners that core reads (D9): the column, the column that names
     * the target, and the class for each name.
     *
     * @var array table => [column, selector column, value => class]
     */
    const OWNERS = [
        'bundleItems' => [
            'biItemID',
            'biType',
            [
                BundleItem::TYPE_SOFTWARE => 'software',
                BundleItem::TYPE_SNAPIN => 'snapin',
                BundleItem::TYPE_PRINTER => 'printer',
                BundleItem::TYPE_CERTIFICATE => 'certificate'
            ]
        ],
        // The roles and groups that a directory gave a user. Without these
        // rows, a restored user, or a user of a restored role or group, keeps
        // them after the directory takes them away.
        'ldapUserGrant' => ['lugTargetID', 'lugTargetType', ['role' => 'role', 'usergroup' => 'usergroup']],
        'oidcUserGrant' => ['ougTargetID', 'ougTargetType', ['role' => 'role', 'usergroup' => 'usergroup']]
    ];

    /**
     * The plugin tables of OWNERS: the id column, and the columns that say
     * what a row records. Nothing names such a row by its id, so a restore
     * gives it a new one.
     *
     * @var array table => [id column, columns]
     */
    const PLUGIN_RECORDS = [
        'ldapUserGrant' => ['lugID', ['lugUserID', 'lugTargetType', 'lugTargetID']],
        'oidcUserGrant' => ['ougID', ['ougUserID', 'ougTargetType', 'ougTargetID']]
    ];

    /**
     * Columns a delete changed beside a SET NULL key, so a restore that
     * points the row back puts them back too (D10). A pinned host goes back
     * to automatic when its model goes.
     *
     * @var array table => [column => companion columns]
     */
    const COMPANIONS = [
        'hosts' => ['hostHardwareModelID' => ['hostHardwareModelManual']]
    ];

    /** The size of a mediumtext column. A larger snapshot is refused. */
    const MAX_SNAPSHOT_BYTES = 16777215;

    /** @var array|null the registry of this request */
    private static $_registry = null;

    /** @var array|null every routed class by table, for this request */
    private static $_tables = null;

    /** @var array|null the manifest's key lists, by table */
    private static $_keys = null;

    /** @var array|null the tables with a polymorphic column, as keys */
    private static $_poly = null;

    /**
     * The display name of each type the bin can hold.
     *
     * @return array type => label
     */
    public static function labels()
    {
        return [
            'architecture' => _('Architecture'),
            'bundle' => _('Bundle'),
            'certificate' => _('Client Certificate'),
            'hardwaremanufacturer' => _('Hardware Manufacturer'),
            'hardwaremodel' => _('Hardware Model'),
            'host' => _('Host'),
            'image' => _('Image'),
            'imagepartitiontype' => _('Image Partition Type'),
            'imagetype' => _('Image Type'),
            'group' => _('Group'),
            'keysequence' => _('Key Sequence'),
            'module' => _('Client Module'),
            'os' => _('Operating System'),
            'printer' => _('Printer'),
            'pxemenuoptions' => _('iPXE Menu Item'),
            'regprofile' => _('Registration Profile'),
            'role' => _('Role'),
            'site' => _('Site'),
            'snapin' => _('Snapin'),
            'software' => _('Software'),
            'storagegroup' => _('Storage Group'),
            'storagenode' => _('Storage Node'),
            'syncpath' => _('Sync Path'),
            'user' => _('User'),
            'usergroup' => _('User Group')
        ];
    }

    /**
     * Makes again the rows a restored object makes for itself (GENERATED).
     * Runs in the restore transaction: a failure refuses the restore. A
     * type added to GENERATED gets its maker here.
     *
     * @param string $type the type
     * @param int    $id   the restored object id
     *
     * @throws \RuntimeException 409 when a row cannot be made
     *
     * @return bool whether a row was made again, for the restore notes
     */
    public static function remakeGenerated($type, $id)
    {
        if ('regprofile' !== $type) {
            return false;
        }
        $profile = new RegProfile((int)$id);
        try {
            $profile->remakeMenu();
        } catch (\PDOException $e) {
            throw $e;
        } catch (\Exception $e) {
            throw new \RuntimeException(
                _('Not restored: the boot menu entry of the profile could not be made.'),
                409
            );
        }
        return (bool)(int)$profile->get('manageMenu');
    }

    /**
     * The registered types: every routed class with a delete action, less
     * the exclusions, child and runtime classes. Read once per request.
     *
     * @return array type => [node, table, key, name, plugin]
     */
    public static function registry()
    {
        if (null !== self::$_registry) {
            return self::$_registry;
        }
        $nodes = Authorization::registry();
        $registry = [];
        foreach (self::routedClasses() as $class) {
            if (self::_listedOut($class)) {
                continue;
            }
            $entry = self::_classEntry($class);
            if (null === $entry
                || !in_array('delete', (array)($nodes[$entry['node']] ?? []), true)
                || self::_derivedChild($entry['table'])
            ) {
                continue;
            }
            $registry[$class] = $entry;
        }
        return self::$_registry = $registry;
    }

    /**
     * Whether a class is listed out of the registry: excluded with a
     * reason, a child, or runtime.
     *
     * @param string $class the class
     *
     * @return bool
     */
    private static function _listedOut($class)
    {
        return isset(self::EXCLUDED[$class])
            || in_array($class, self::CHILD, true)
            || in_array($class, self::RUNTIME, true);
    }

    /**
     * Whether a table holds rows that are not objects of their own (#3158,
     * unit 6). Core lists its classes in CHILD; a plugin cannot, so a table
     * is also judged by what the declarations say about it:
     *
     *  - the child of two or more enabled junction keys: a link between
     *    objects, such as ldapGroupRoleAssoc. It is kept in its parent's
     *    copy.
     *  - a credential table, or a table of identity links: a way in, never
     *    an entry of its own.
     *
     * A satellite, such as LDAPGroups under LDAPServers, stays a type: an
     * administrator deletes one on its own, and its server's copy keeps it
     * too. So does a named object with one junction key, such as
     * subnetgroup under groups. The user grant tables (ldapUserGrant,
     * oidcUserGrant) have one junction key too, but they have no delete
     * node, so they never reach the registry.
     *
     * @param string $table the table of a class
     *
     * @return bool
     */
    private static function _derivedChild($table)
    {
        if (in_array($table, self::CREDENTIAL_TABLES, true) || isset(self::IDENTITY_LINKS[$table])) {
            return true;
        }
        $junctions = 0;
        foreach (SchemaReconciler::constraints() as $relation) {
            if (!empty($relation['enabled']) && $table === ($relation['child'] ?? null)
                && 'junction' === ($relation['class'] ?? null)
            ) {
                $junctions++;
            }
        }
        return $junctions >= 2;
    }

    /**
     * The routed classes, core and plugin. The plugin hook runs on a copy:
     * the router fires it on Route::$validClasses only for an API request.
     *
     * @return string[]
     */
    public static function routedClasses()
    {
        $classes = Route::$validClasses;
        self::$HookManager->processEvent(
            'API_VALID_CLASSES',
            ['validClasses' => &$classes]
        );
        return array_values(array_unique(array_map('strtolower', (array)$classes)));
    }

    /**
     * The types the bin holds: every registered type. A plugin type is
     * named by its class (LDAPGroup), since core has no label for it.
     *
     * @return array type => [node, label, ...registry entry]
     */
    public static function activeTypes()
    {
        $labels = self::labels();
        $types = [];
        foreach (self::registry() as $type => $entry) {
            $label = $labels[$type] ?? null;
            if (null === $label) {
                $label = self::shortName((string)(\Initiator::pluginShortMap()[$type] ?? $type));
            }
            $types[$type] = $entry + ['label' => $label];
        }
        return $types;
    }

    /**
     * Whether the generic engine handles this type: a registered type that
     * has no policy of its own (LEGACY).
     *
     * @param string $type the doType, compared exactly
     *
     * @return bool
     */
    public static function isGeneric($type)
    {
        return !in_array($type, self::LEGACY, true)
            && isset(self::registry()[$type]);
    }

    /**
     * The permission a restore of this type needs (D3). With the copy, a
     * plugin copy that brings back access needs '*' (_grantsAccess()). A
     * plugin model whose rows only full access may add declares
     * `protected $restoreNeedsAll = true`.
     *
     * @param string     $type     the type
     * @param string     $node     its permission node
     * @param array|null $snapshot the decoded copy, when it is known
     *
     * @return string
     */
    public static function restorePermission($type, $node, $snapshot = null)
    {
        if (in_array($type, self::restoreNeedsAll(), true)
            || !empty(self::registry()[$type]['restoreNeedsAll'])
            || (is_array($snapshot) && self::_grantsAccess($type, $snapshot))
        ) {
            return '*';
        }
        return $node . '.create';
    }

    /**
     * Whether the user may restore an entry. A certificate also needs
     * certificate.edit, because a restore changes what computers trust
     * (ADR 0073).
     *
     * @param string $type       the type
     * @param string $permission restorePermission() of the entry
     *
     * @return bool
     */
    public static function mayRestore($type, $permission)
    {
        return Authorization::can($permission)
            && ('certificate' !== $type || Authorization::can('certificate.edit'));
    }

    /**
     * Whether a registered type comes from a plugin.
     *
     * @param string $type the type
     *
     * @return bool
     */
    public static function isPluginType($type)
    {
        return '' !== (string)(self::registry()[$type]['plugin'] ?? '');
    }

    /**
     * Whether the copy of a plugin type brings back access (#3158, unit 6,
     * Tom 2026-12-22). Look for rows of a junction table into roles or
     * userGroups, such as an LDAP group's role mapping. Such a row gives a
     * role or a user group to the people the plugin signs in. So the
     * restore needs '*', as D3's types do. The declarations name the
     * junction tables, so core names no plugin. A copy with identity links
     * says who may sign in to which account, so it needs '*' too, also when
     * the plugin's model does not ask for it.
     *
     * @param string $type     the type
     * @param array  $snapshot the decoded copy
     *
     * @return bool
     */
    private static function _grantsAccess($type, array $snapshot)
    {
        if (!self::isPluginType($type)) {
            return false;
        }
        $tables = (array)($snapshot['tables'] ?? []);
        if (array_filter(array_intersect_key($tables, self::IDENTITY_LINKS))) {
            return true;
        }
        foreach (SchemaReconciler::constraints() as $relation) {
            if (!empty($relation['enabled']) && 'junction' === ($relation['class'] ?? null)
                && in_array($relation['parent'] ?? null, ['roles', 'userGroups'], true)
                && !empty($tables[$relation['child'] ?? ''])
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The types whose restore needs '*' rather than <node>.create (D3,
     * Tom 2026-12-21). Each one brings back who may sign in, or what they
     * may reach: an account, its roles and sites, a role's permissions, a
     * site's members and grants. A storage node too: a new node needs full
     * access (StorageNode::assertAssignable()), and a restore makes one,
     * with its address, paths, sign-in and node key.
     *
     * @return string[]
     */
    public static function restoreNeedsAll()
    {
        return ['user', 'usergroup', 'role', 'site', 'storagenode'];
    }

    /**
     * Whether a copy counts the rows of this table and does not keep them:
     * credentials, and identity links in the copy of anything but a user or
     * the provider of the links.
     *
     * @param string $table the table
     * @param string $root  the table of the object
     *
     * @return bool
     */
    public static function leftOut($table, $root)
    {
        return in_array($table, self::CREDENTIAL_TABLES, true)
            || (isset(self::IDENTITY_LINKS[$table])
                && !in_array($root, ['users', self::IDENTITY_LINKS[$table]['provider']], true));
    }

    /**
     * Whether rows of this table name their target through a sibling column
     * that no core resolver (OWNERS) reads (D9). A restore could not check
     * that the target still exists, so the rows are not kept: they are
     * counted in `unrestorable`, and a plugin that must keep them uses
     * RECYCLEBIN_CAPTURE and RECYCLEBIN_RESTORE.
     *
     * @param string $table the table
     *
     * @return bool
     */
    public static function unresolvedPoly($table)
    {
        if (isset(self::OWNERS[$table])) {
            return false;
        }
        if (null === self::$_poly) {
            self::$_poly = [];
            foreach (SchemaReconciler::constraints() as $relation) {
                if ('poly' === ($relation['class'] ?? '')) {
                    self::$_poly[(string)$relation['child']] = true;
                }
            }
        }
        return isset(self::$_poly[$table]);
    }

    /**
     * The selector column, and the values with which it says that this column
     * names an object of the type (OWNERS). Two types can use the same id, so
     * a row belongs to the type only when the selector holds one of them.
     *
     * @param string $table  the table
     * @param string $column the column that holds the id
     * @param string $type   the type
     *
     * @return array|null [selector column, values], or null when no resolver
     *                    ties the column to the type
     */
    public static function ownerSelector($table, $column, $type)
    {
        list($owner, $selector, $classes) = self::OWNERS[$table] ?? [null, null, []];
        $values = array_map('strval', array_keys($classes, $type, true));
        return $values && $column === $owner ? [$selector, $values] : null;
    }

    /**
     * The routed class, node and key of a table, or null when no routed
     * class reads it.
     *
     * @param string $table the table
     *
     * @return array|null [class, node, key, name]
     */
    public static function tableEntry($table)
    {
        if (null === self::$_tables) {
            self::$_tables = [];
            foreach (self::routedClasses() as $class) {
                $entry = self::_classEntry($class);
                if (null !== $entry && !isset(self::$_tables[$entry['table']])) {
                    self::$_tables[$entry['table']] = $entry;
                }
            }
        }
        return self::$_tables[$table] ?? null;
    }

    /**
     * Whether a core table holds this name. A plugin table does not.
     *
     * @param string $table the table
     *
     * @return bool
     */
    public static function isCoreTable($table)
    {
        return isset(self::_keys()[$table]);
    }

    /**
     * The primary key and unique keys of a core table, primary first, read
     * from commons/schema-expected.php. A plugin table has none here.
     *
     * @param string $table the table
     *
     * @return array list of column lists
     */
    public static function uniqueKeys($table)
    {
        $keys = self::_keys()[$table] ?? ['primary' => [], 'unique' => []];
        return array_values(array_filter(array_merge([$keys['primary']], $keys['unique'])));
    }

    /**
     * The primary key columns of a core table, [] when unknown.
     *
     * @param string $table the table
     *
     * @return string[]
     */
    public static function primaryKey($table)
    {
        return self::_keys()[$table]['primary'] ?? [];
    }

    /**
     * Live plugin indexes, grouped by index name with the parts in index order.
     * Core keys continue to come exclusively from the manifest.
     *
     * @param string $table a plugin table
     *
     * @return array|null index name => list of [column, prefix, type], or null on a read failure
     */
    public static function pluginKeys(string $table): ?array
    {
        if (self::isCoreTable($table)) {
            return [];
        }
        $rows = SchemaReconciler::uniqueIndexSnapshot($table);
        if (null === $rows) {
            return null;
        }
        $keys = [];
        foreach ($rows as $row) {
            $keys[$row['INDEX_NAME']][] = [
                'column' => $row['COLUMN_NAME'],
                'prefix' => null === $row['SUB_PART'] ? null : (int)$row['SUB_PART'],
                'type' => $row['DATA_TYPE']
            ];
        }
        return $keys;
    }

    /**
     * The plugin primary key part D10 can represent as a PHP integer.
     *
     * @param array $keys the live plugin indexes
     *
     * @return array|null the key part, or null for an unsupported key
     */
    public static function pluginPointBackKey(array $keys): ?array
    {
        $primary = $keys['PRIMARY'] ?? [];
        if (1 !== count($primary) || !is_string($primary[0]['column']) || null !== $primary[0]['prefix']
            || !in_array($primary[0]['type'], ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'], true)
        ) {
            return null;
        }
        return $primary[0];
    }

    /**
     * The tables a runtime class reads.
     *
     * @return string[]
     */
    public static function runtimeTables()
    {
        $tables = [];
        foreach (self::RUNTIME as $class) {
            $entry = self::_classEntry($class);
            if (null !== $entry) {
                $tables[] = $entry['table'];
            }
        }
        return $tables;
    }

    /**
     * The saved copy of an entry, or null when it cannot be read.
     *
     * Each copy has the row of its object (RowSnapshot::encode()). One without
     * it, such as {}, says nothing about the object, so it counts as one that
     * cannot be read (#4511).
     *
     * @param mixed $json the stored doSnapshot
     *
     * @return array|null
     */
    public static function readCopy($json): ?array
    {
        $copy = json_decode((string)$json, true);
        $row = is_array($copy) ? ($copy['root']['row'] ?? null) : null;
        return is_array($row) && [] !== $row ? $copy : null;
    }

    /**
     * The site ids saved with an object of a site-scoped node, from the
     * membership rows in its snapshot.
     *
     * A copy that cannot be read is not a copy with no site: the sites are
     * unknown. The answer is then 0, a site that nobody is in, so only a
     * caller without a site limit passes the scope check (#4504).
     *
     * @param string     $node     the permission node
     * @param array|null $snapshot the decoded snapshot, null when it cannot
     *                             be read
     *
     * @return int[] empty for a node that has no sites
     */
    public static function membershipSites($node, ?array $snapshot)
    {
        $membership = SiteScope::membership($node);
        if (null === $membership) {
            return [];
        }
        if (null === $snapshot) {
            return [0];
        }
        list($table, $siteColumn) = $membership;
        return array_map(
            'intval',
            array_column((array)($snapshot['tables'][$table] ?? []), $siteColumn)
        );
    }

    /**
     * The plugin that supplies a class, '' for a core class.
     *
     * @param string $class the class
     *
     * @return string
     */
    private static function _pluginOf($class)
    {
        $fqcn = (string)(\Initiator::pluginShortMap()[strtolower((string)$class)] ?? '');
        if (!preg_match('/^FOG\\\\Plugins\\\\([^\\\\]+)\\\\/', $fqcn, $match)) {
            return '';
        }
        return strtolower($match[1]);
    }

    /**
     * Whether the node's per-object scope speaks about this class's ids.
     *
     * Several classes share a node: os, imagetype and architecture are
     * governed by `image`, keysequence and pxemenuoptions by `ipxe`. An
     * OBJECT_SCOPE_CHECK listener or a plugin list boundary on that node
     * judges the node's own class by id. Asking it about an os id would
     * judge an unrelated image with the same number. Such a class has no
     * per-object scope: the <node>.<action> permission is the whole rule.
     *
     * @param array $entry a registry() or tableEntry() entry
     *
     * @return bool
     */
    public static function scopedById(array $entry)
    {
        $class = (string)($entry['class'] ?? '');
        $node = (string)($entry['node'] ?? '');
        // An entry that does not name its class keeps the node's scope.
        return '' === $class || $class === $node || !in_array($node, self::routedClasses(), true);
    }

    /**
     * Whether the caller may see a live object of this entry.
     *
     * @param array $entry a registry() or tableEntry() entry
     * @param int   $id    the object id
     *
     * @return bool
     */
    public static function inScope(array $entry, $id)
    {
        return !self::scopedById($entry)
            || Authorization::objectInScope((string)$entry['node'], (int)$id);
    }

    /**
     * Whether the caller may see an archived object of this entry, judged
     * from its snapshot only.
     *
     * @param array $entry a registry() entry
     * @param int   $id    the archived object id
     * @param array $sites the site ids saved with the object
     *
     * @return bool
     */
    public static function archivedInScope(array $entry, $id, array $sites)
    {
        return !self::scopedById($entry)
            || Authorization::archivedObjectInScope((string)$entry['node'], (int)$id, $sites);
    }

    /**
     * The node, table, key and name of a routed class.
     *
     * @param string $class the class
     *
     * @return array|null
     */
    private static function _classEntry($class)
    {
        try {
            $vars = RouteRead::_classVars($class);
        } catch (\Throwable $e) {
            if ('' === self::_pluginOf($class) && !self::_listedOut($class)) {
                // Dropping a core type from the registry would let its
                // delete go ahead with no copy. Refuse instead. A plugin
                // class that cannot be read is left out: its own delete
                // reads the same class and is refused there.
                throw $e;
            }
            return null;
        }
        $table = (string)($vars['databaseTable'] ?? '');
        $key = (string)($vars['databaseFields']['id'] ?? '');
        if ('' === $table || '' === $key) {
            return null;
        }
        $permission = (string)Authorization::resolveApiPermission('delete', $class);
        return [
            'class' => (string)$class,
            'node' => (string)strstr($permission, '.', true),
            'table' => $table,
            'key' => $key,
            'name' => (string)($vars['databaseFields']['name'] ?? $key),
            'plugin' => self::_pluginOf($class),
            'restoreNeedsAll' => !empty($vars['restoreNeedsAll'])
        ];
    }

    /**
     * Every core table's primary and unique keys, from the manifest file.
     * Read from the file, not SchemaReconciler::manifest(), which reads the
     * server version: a plain read inside a write transaction.
     *
     * @return array table => [primary => columns, unique => list of columns]
     */
    private static function _keys()
    {
        if (null !== self::$_keys) {
            return self::$_keys;
        }
        $file = dirname(__DIR__, 2) . '/commons/schema-expected.php';
        $manifest = is_file($file) ? include $file : [];
        $keys = [];
        foreach ((array)($manifest['tables'] ?? []) as $table => $definition) {
            $entry = ['primary' => [], 'unique' => []];
            // A column may carry a prefix length: `name`(191).
            preg_match_all(
                '/(PRIMARY KEY|UNIQUE KEY `[^`]+`) \(((?:`[^`]+`(?:\(\d+\))?,?)+)\)/',
                (string)($definition['create'] ?? ''),
                $found,
                PREG_SET_ORDER
            );
            foreach ($found as $match) {
                preg_match_all('/`([^`]+)`/', $match[2], $columns);
                if ('PRIMARY KEY' === $match[1]) {
                    $entry['primary'] = $columns[1];
                } else {
                    $entry['unique'][] = $columns[1];
                }
            }
            $keys[$table] = $entry;
        }
        return self::$_keys = $keys;
    }
}
