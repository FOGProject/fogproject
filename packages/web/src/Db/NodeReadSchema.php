<?php
/**
 * The secret-free views a storage node reads the database through (#2998).
 *
 * PHP version 7.4+
 *
 * @category NodeReadSchema
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Db;

/**
 * A storage node connects as `fogstorage` and holds SELECT on one database,
 * `<db>_node`, and nothing on `<db>` (ADR 0063). That database holds one view
 * for each table in TABLES. A view has the table's name and every column of
 * it, so the node's queries run unchanged. A secret column is returned as an
 * empty string (MASK, and any column that SECRET_PATTERN matches). The
 * `globalSettings` view lists the keys in SETTINGS only, and filters in each
 * column too. The `deletedObjects` view lists deleted images and snapins only,
 * and filters in each column too. It has the place of their files (#3834),
 * and of the saved copy of an image a small part (#3523).
 *
 * The views are SQL SECURITY DEFINER, so they read with the rights of the
 * account that made them: the main server's account. rebuild() makes them. It
 * runs at the end of every schema deploy and after a plugin install or
 * uninstall, and it reads the columns from information_schema, so a column a
 * step adds appears in its view with no edit here.
 *
 * @category NodeReadSchema
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NodeReadSchema
{
    /**
     * The end of the node database name.
     *
     * @var string
     */
    const SUFFIX = '_node';
    /**
     * A column that only the `deletedObjects` view has. It says that the view
     * lists the snapins too, and the place of the files (#3834). A view of an
     * older main server lacks it, so a node that selects it gets an error,
     * and not an answer that says that no entry needs the files.
     *
     * @var string
     */
    const PLACES = 'doNodePlaces';
    /**
     * A column name that holds a credential, token, key or hash. A listed
     * table's column that matches is masked unless EXEMPT names it.
     *
     * @var string
     */
    const SECRET_PATTERN = '/pass|secret|token|cipher|key|cert|hash|salt|credential/i';
    /**
     * The tables a storage node reads, and why. A table of the node's web
     * endpoints and services (service/content.php, status/*.php, the
     * boot-file endpoints, and the daemons a node runs: multicast, image
     * verify, sync replicator, task scheduler, agent release sync) and of the
     * ORM objects they load.
     *
     * @var array
     */
    const TABLES = [
        'globalSettings' => 'Settings the node services read (SETTINGS only)',
        'nfsGroupMembers' => 'The node records: replication targets, the group master, content.php',
        'nfsGroups' => 'The storage groups',
        'nodeAddresses' => 'The addresses of a node record',
        'nodeIdentities' => 'The public keys of the nodes: a node checks a node pull against the puller key',
        'networkScopes' => 'The site scope of a site node (multicast, boot files)',
        'networkScopeNodes' => 'The nodes of a site scope',
        'images' => 'Image folders and generations: replication, verify, content.php',
        'imageGroupAssoc' => 'The groups an image belongs to',
        'storageNodePaths' => 'Node-local storage pools and configured defaults',
        'imageOnNode' => 'Per-node placement of images and active moves',
        'imageStorePlaces' => 'Which folders are attached to one image store: a copy between two of them is skipped',
        'imageManifestFiles' => 'The manifest content.php serves and verify checks',
        'imageVerifications' => 'The verify rows of an image on a node',
        'imageCopyWaits' => 'The waits of the replicator: it reads a row before it reports a change',
        'imageArchive' => 'The archive generations a node holds',
        'deletedObjects' => 'The images and snapins in Recently Deleted: a sweep keeps their archives, a copy their files',
        'imageArchiveStats' => 'The archive sizes the verify pass reads',
        'imageRestore' => 'The restores of an archive',
        'imageDeploySources' => 'Archived deployment preparation and teardown in the node worker',
        'imageTypes' => 'The image type of an image (multicast, replication)',
        'imagePartitionTypes' => 'The partition type of an image',
        'os' => 'The operating system of an image',
        'fileHashes' => 'The file hashes the replicator compares',
        'syncStates' => 'The replication state of an item on a node',
        'syncPaths' => 'The sync paths the replicator copies',
        'syncPathGroupAssoc' => 'The groups of a sync path',
        'snapins' => 'The snapin files the replicator copies and content.php serves',
        'snapinGroupAssoc' => 'The groups of a snapin',
        'snapinJobs' => 'The job of a snapin task (content.php checks it)',
        'snapinTasks' => 'The snapin tasks content.php serves a file for',
        'tasks' => 'The tasks: content.php read tokens, multicast, the scheduler',
        'taskStates' => 'The task states',
        'taskTypes' => 'The task types',
        'taskLog' => 'The task log the multicast loop reads',
        'hosts' => 'The hosts of a multicast session and a scheduled task',
        'hostMAC' => 'The addresses of a host (wake-on-LAN)',
        'groups' => 'The host groups of a scheduled task',
        'groupMembers' => 'The members of a host group',
        'scheduledTasks' => 'The scheduled tasks the scheduler runs',
        'multicastSessions' => 'The multicast sessions of a node',
        'multicastSessionsAssoc' => 'The members of a multicast session',
        'softwareCache' => 'The software cache a node mirrors',
        'softwareCacheNodes' => 'The cache state of a node',
        'software' => 'The software of a cache entry',
        'bootFile' => 'The boot files a node mirrors',
        'bootFileNodes' => 'The boot files wanted on a node',
        'winpeMedia' => 'The WinPE media a node mirrors',
        'contentTransfers' => 'The transfer grants content.php looks up (fails closed on a node)',
        'clientCaptureRequests' => 'Whether a capture came from the boot menu: its boot holds after an error',
        'agentReleaseArtifacts' => 'The agent installers a node mirrors',
        'storageEpoch' => 'The storage time zone epoch every database read checks',
        'schemaNamedSteps' => 'The named schema steps: the router reads whether the schema is current',
        'schemaSteps' => 'The schema step hashes: the router reads whether the schema is current',
        'schemaVersion' => 'The schema version: the router reads whether the schema is current',
        'hostAutoLogOut' => 'The host record load joins it',
        'inventory' => 'The host record load joins it',
        'powerManagement' => 'The power tasks the scheduler sends',
        'groupPowerManagement' => 'The group power tasks the scheduler sends',
        'sites' => 'The site scope the router reads for every list',
        'siteUserMembers' => 'The site scope of the router (user ids only)',
        'siteUserGroupMembers' => 'The site scope of the router (user group ids only)',
        'siteHostMembers' => 'The site scope of the router (host ids only)',
        'siteGroupMembers' => 'The site scope of the router (group ids only)',
        'hookEvents' => 'The hook event names the router reads',
        'architectures' => 'The architecture of an image (joined by the image load)',
        'pxeMenu' => 'The items of the PXE boot menu (service/ipxe/boot.php runs on a node)',
        'pxeMenuPasswords' => 'Which menu items have a password (the hash is masked: a node never verifies one)',
        'pxeMenuScopes' => 'The networks a menu item shows on',
        'oui' => 'The MAC vendor names a host record load looks up',
        'regProfiles' => 'The registration profiles a network scope names (the boot menu hides the entry of one)',
        'hardwareModelImageAssoc' => 'The boot menu offers Deploy by Hardware Model only while a model has an enabled image',
        'hardwareModelFirmwareMinimums' => 'The boot menu refuses a WIM deploy to a model with a firmware minimum',
        'hardwareModels' => 'The boot menu loads ipxe.efi first for a model that asks for it',
        'hardwareModelRules' => 'The rules that find the model of a computer at its boot',
        'hardwareManufacturers' => 'The manufacturer a model rule names',
        'hardwareManufacturerAliases' => 'The other names of that manufacturer',
    ];
    /**
     * The columns returned as '', by table. SECRET_PATTERN adds to these.
     *
     * @var array
     */
    const MASK = [
        'nfsGroupMembers' => ['ngmPass', 'ngmKey'],
        // Only the main server signs in to a node (#3995).
        'nodeIdentities' => ['niSshHostKeys'],
        // Arguments an admin types: they can hold a secret (a license key, a
        // password for an installer). Only the host agent endpoints on the
        // main server read them (Snapins::queue(), SoftwareSet::desired());
        // no node-side code does.
        'snapins' => ['sArgs', 'sRunWithArgs'],
        'software' => ['swArgs'],
        'hosts' => [
            'hostADPass', 'hostADPassLegacy', 'hostProductKey', 'hostPubKey',
            'hostSecToken', 'hostSecTokenPrev', 'hostInfoKey'
        ],
        // The ID in the file of a store. A node compares the attachments only.
        'imageStorePlaces' => ['ispStoreID'],
        // The main server evaluates the report and its bound credential.
        'tasks' => ['taskFirmwareVerification'],
        // Not doFilePath and doFileGroups: a copy to a node asks where the
        // files of an entry are (#3834). Without the groups, an entry reads
        // as one of the lowest storage group, and its files are replaced.
        'deletedObjects' => ['doName', 'doDeletedBy'],
        // Who and why: the match of a computer needs neither. Not
        // hwmFirmwarePolicy: '' reads as "use the setting", which is looser.
        'hardwareModels' => ['hwmDescription', 'hwmCreatedBy'],
        'hardwareManufacturers' => ['hwfCreatedBy'],
    ];
    /**
     * A column SECRET_PATTERN matches that the node needs as it is, and why.
     * A column in a table of TABLES that matches the pattern is in MASK, or
     * here with its reason.
     *
     * @var array
     */
    const EXEMPT = [
        'nodeIdentities.niPublicKey' => 'A public key. The serving node checks a node pull against it',
        'tasks.taskReadTokenHash' => 'The SHA-256 of a random 256-bit token. content.php finds the task by it',
        'tasks.taskUploadTokenHash' => 'The SHA-256 of a random 256-bit token. content.php finds the task by it for a capture upload',
        'contentTransfers.ctTokenHash' => 'The SHA-256 of a random 256-bit token. content.php finds the grant by it',
        'fileHashes.fhPathHash' => 'The hash of a path, not of a secret',
        'fileHashes.fhHashedAt' => 'A time, not a hash',
        'contentTransfers.ctAPITokenID' => 'The id of a token, not the token',
        'snapins.sHash' => 'The checksum of the snapin file. The replicator compares it',
        'schemaSteps.ssHash' => 'The hash of a schema step source. The router compares it',
        'globalSettings.settingKey' => 'The name of the setting, not a key',
        'tasks.taskPassreset' => 'A flag of the task, not a password',
        'tasks.taskBypassBitlocker' => 'A flag of the task, not a password',
        'regProfiles.rpProductKey' => 'A flag: the profile asks for a product key, not a key',
        'pxeMenu.pxeHotKeyEnable' => 'A flag: the menu item has a hot key',
        'pxeMenu.pxeKeySequence' => 'The hot key of a menu item, not a secret',
        'hardwareModelRules.hwrConditionsKey' => 'The hash of the conditions of a rule. It shows that a list got lost',
    ];
    /**
     * The keys of globalSettings a node sees. A key that holds a secret is
     * never here (a test refuses KEY, CIPHER, PASS, SECRET and TOKEN).
     *
     * @var string[]
     */
    const SETTINGS = [
        'FOG_WEB_HOST', 'FOG_WEB_ROOT', 'FOG_UUID', 'FOG_USED_TASKS', 'FOG_DEFAULT_LOCALE',
        'FOG_TZ_INFO', 'FOG_FTP_PORT', 'FOG_FTP_TIMEOUT', 'FOG_SSH_PORT',
        // Read by every entry point when it starts, and by every log line.
        'FOG_HOST_LOOKUP', 'FOG_MEMORY_LIMIT', 'FOG_VIEW_DEFAULT_SCREEN', 'FOG_TIME_FORMAT',
        'FOG_LOG_DEBUG', 'FOG_LOG_ERROR', 'FOG_LOG_INFO', 'FOG_HOST_IDENTIFY_SMBIOS_IGNORE',
        'FOG_SOFTWARECACHE_NODES',
        'FOG_STORAGENODE_MYSQLUSER', 'FOG_UDPCAST_MAXWAIT', 'FOG_UDPCAST_STARTINGPORT',
        'FOG_MULTICAST_MAX_SESSIONS', 'FOG_MULTICAST_PORT_OVERRIDE', 'FOG_MULTICAST_ADDRESS',
        'FOG_MULTICAST_DUPLEX', 'FOG_MULTICAST_RENDEZVOUS', 'FOG_MULTICAST_BUDGET_ADMISSION',
        'FOG_TFTP_PXE_KERNEL', 'FOG_TFTP_PXE_KERNEL_32', 'FOG_TFTP_PXE_KERNEL_ARM',
        'FOG_TFTP_PXE_KERNEL_DIR',
        'SERVICESLEEPTIME', 'SERVICEMASTERLOGFILENAME', 'SERVICE_LOG_SIZE', 'SERVICE_LOG_PATH',
        'MULTICASTGLOBALENABLED', 'MULTICASTSLEEPTIME', 'MULTICASTDEVICEOUTPUT', 'MULTICASTLOGFILENAME',
        'SCHEDULERGLOBALENABLED', 'SCHEDULERSLEEPTIME', 'SCHEDULERDEVICEOUTPUT', 'SCHEDULERLOGFILENAME',
        'IMAGEVERIFYGLOBALENABLED', 'IMAGEVERIFYSLEEPTIME', 'IMAGEVERIFYSCHEDULE', 'IMAGEVERIFYREPAIR',
        'IMAGEVERIFYREADLIMIT', 'IMAGEVERIFYMAXJOBS', 'IMAGEVERIFYVALIDDAYS',
        'IMAGEVERIFYDEVICEOUTPUT', 'IMAGEVERIFYLOGFILENAME',
        'IMAGECHUNKINDEX', 'IMAGEARCHIVEGENERATIONS',
        // SyncReplicator builds the first three names from its prefix.
        'SYNCREPLICATORGLOBALENABLED', 'SYNCREPLICATORDEVICEOUTPUT', 'SYNCREPLICATORLOGFILENAME',
        'SYNCREPLICATORSYNCPATHSENABLED', 'SYNCREPLICATORSNAPINSENABLED', 'SYNCREPLICATORIMAGESENABLED',
        'SYNCREPSLEEPTIME',
        'AGENTRELEASESYNCGLOBALENABLED', 'AGENTRELEASESYNCSLEEPTIME',
        'AGENTRELEASESYNCDEVICEOUTPUT', 'AGENTRELEASESYNCLOGFILENAME',
        // The PXE boot menu and the boot script of a task (service/ipxe/boot.php
        // runs on a node). Without them the node draws the menu and the kernel
        // line from defaults: no kernel arguments, no init file, no ramdisk size.
        'FOG_TFTP_HOST', 'FOG_KERNEL_ARGS', 'FOG_KERNEL_DEBUG', 'FOG_KERNEL_LOGLEVEL',
        'FOG_KERNEL_RAMDISK_SIZE', 'FOG_KEYMAP', 'FOG_KEY_SEQUENCE', 'FOG_MEMTEST_KERNEL',
        'FOG_PXE_BOOT_IMAGE', 'FOG_PXE_BOOT_IMAGE_32', 'FOG_PXE_BOOT_IMAGE_ARM',
        'FOG_PXE_ADVANCED', 'FOG_PXE_MENU_HIDDEN', 'FOG_PXE_MENU_TIMEOUT', 'FOG_PXE_HIDDENMENU_TIMEOUT',
        'FOG_PXE_ARCHIVE_DEPLOY', 'FOG_CLIENT_CAPTURE_INIT_SHA256',
        'FOG_BOOT_EXIT_TYPE', 'FOG_EFI_BOOT_EXIT_TYPE', 'FOG_NO_MENU', 'FOG_IMAGE_LIST_MENU',
        'FOG_ADVANCED_MENU_LOGIN', 'FOG_REGISTRATION_ENABLED', 'FOG_HOST_IDENTIFY_SMBIOS',
        'FOG_REGISTRATION_SB_SETUP',
        'FOG_REGISTRATION_SB_CONFIRM_REBOOT',
        'FOG_QUICKREG_AUTOPOP', 'FOG_QUICKREG_PROD_KEY_BIOS', 'FOG_QUICKREG_PENDING_MAC_FILTER',
        'FOG_IPXE_BG_FILE', 'FOG_IPXE_HOST_CPAIRS', 'FOG_IPXE_INVALID_HOST_COLOURS',
        'FOG_IPXE_MAIN_COLOURS', 'FOG_IPXE_MAIN_CPAIRS', 'FOG_IPXE_MAIN_FALLBACK_CPAIRS',
        'FOG_IPXE_VALID_HOST_COLOURS',
        // The server color and name in the boot menu (#4175). While a
        // switch is on, the menu shows its value to every computer that boots.
        'FOG_IPXE_USE_SERVER_COLOR', 'FOG_SERVER_COLOR', 'FOG_IPXE_SHOW_SERVER', 'FOG_SERVER_LABEL',
        'FOG_CAPTUREIGNOREPAGEHIBER', 'FOG_CAPTURE_AUTO_REPAIR', 'FOG_CAPTURERESIZEPCT', 'FOG_CHANGE_HOSTNAME_EARLY',
        'FOG_DISABLE_CHKDSK', 'FOG_DISK_HEALTH_CHECK', 'FOG_DISKSELECT_CONSOLE', 'FOG_PIGZ_COMP',
        'FOG_NONREG_DEVICE',
        'FOG_WIPE_TIMEOUT', 'FOG_UNICAST_BUDGET_ADMISSION', 'IMAGEVERIFYDEPLOYPOLICY',
        'FOG_URL_AVAILABLE_TIMEOUT', 'FOG_URL_BASE_CONNECT_TIMEOUT', 'FOG_URL_BASE_TIMEOUT',
        // Named by shared code that node code can load: the software and
        // firmware caches, the recycle bin and the display settings.
        'FOG_FIRMWARECACHE_OFFLINE', 'FOG_RECYCLEBIN_RETENTION_DAYS', 'FOG_OTHER_TAG_1_LABEL',
        'FOG_OTHER_TAG_2_LABEL', 'FOG_WEB_BRAND_TEXT', 'FOG_WEB_LOGO', 'FOG_TABLE_SCROLL_MODE',
        'FOG_DATA_RETURNED', 'FOG_USE_ANIMATION_EFFECTS',
    ];
    /**
     * Settings a node must not have, though node code names them, and why.
     * The node gets them another way (nodeCreds), or does not use them.
     *
     * @var array
     */
    const HELD = [
        'FOG_STORAGENODE_MYSQLPASS' => 'The storage password. A node pull is signed with the puller key (ADR 0063)',
        'FOG_AGENT_CONTENT_SECRET' => 'The root of the snapin content keys. A node gets its own derived key (nodeCreds)',
        'FOG_NODE_API_KEY' => 'The shared signing key. A node checks a signature with its own key (nodeCreds)',
        'FOG_PLUGINSYS_ENABLED' => 'A node runs no plugin: the plugin tables are not in the node views',
        'FOG_PROXY_PASSWORD' => 'The proxy login. A node asks the FOG servers only, and they are never behind the proxy',
        'FOG_PROXY_USERNAME' => 'As FOG_PROXY_PASSWORD',
        'FOG_PROXY_IP' => 'As FOG_PROXY_PASSWORD',
        'FOG_PROXY_PORT' => 'As FOG_PROXY_PASSWORD',
        'FOG_TFTP_FTP_PASSWORD' => 'The login of the boot file server. The main server writes the U-Boot files',
        'FOG_TFTP_FTP_USERNAME' => 'As FOG_TFTP_FTP_PASSWORD',
        'FOG_TFTP_ROOT_DIR' => 'As FOG_TFTP_FTP_PASSWORD',
        'FOG_FIRMWARE_APPROVAL' => 'Absent means required, the strict value. A model policy only tightens it',
        'FOG_FIRMWARE_WITH_DEPLOY' => 'Read when a task is created or edited, on the main server. A node does neither',
        'FOG_NFS_FTP_PASSWORD' => 'A stored login. StoredSecret names it to seal it, on the main server',
        'FOG_AD_DEFAULT_PASSWORD' => 'As FOG_NFS_FTP_PASSWORD',
        'FOG_DIRECTORY_BIND_PASSWORD' => 'As FOG_NFS_FTP_PASSWORD',
    ];

    /**
     * The error text of the last failed rebuildQuietly().
     *
     * @var string
     */
    private static $_lastError = '';

    /**
     * Whether the last rebuildQuietly() skipped the views (skipped()).
     *
     * @var bool
     */
    private static $_skipped = false;

    /**
     * The name of the node database for a database.
     *
     * @param string $db The main database.
     *
     * @return string
     */
    public static function nodeDb(string $db): string
    {
        return $db . self::SUFFIX;
    }

    /**
     * The main database for a node database name, or the name as it is.
     *
     * @param string $db The database name.
     *
     * @return string
     */
    public static function mainDb(string $db): string
    {
        $n = strlen(self::SUFFIX);
        return strlen($db) > $n && self::SUFFIX === substr($db, -$n) ? substr($db, 0, -$n) : $db;
    }

    /**
     * Is a column masked in a view?
     *
     * @param string $table  The table.
     * @param string $column The column.
     *
     * @return bool
     */
    public static function masked(string $table, string $column): bool
    {
        if (in_array($column, self::MASK[$table] ?? [], true)) {
            return true;
        }
        return 1 === preg_match(self::SECRET_PATTERN, $column)
            && !isset(self::EXEMPT[$table . '.' . $column]);
    }

    /**
     * The SELECT of one view.
     *
     * @param string $db      The main database.
     * @param string $table   The table.
     * @param array  $columns Rows of COLUMN_NAME and DATA_TYPE.
     *
     * @return string
     */
    public static function viewSelect(string $db, string $table, array $columns): string
    {
        $list = [];
        foreach ($columns as $c) {
            $name = (string)$c['COLUMN_NAME'];
            if (self::masked($table, $name)) {
                $text = in_array(
                    strtolower((string)$c['DATA_TYPE']),
                    ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext',
                        'binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob'],
                    true
                );
                $list[] = ($text ? "''" : 'NULL') . ' AS `' . $name . '`';
            } elseif ('pxeMenu' === $table && 'pxeParams' === $name) {
                // The script of a password-protected item, and of every item
                // inside a protected submenu at any depth, is gated content:
                // the main server serves it only after the password, and a
                // node sends that chain to the main server. So the node
                // never needs it, and a stolen node must not read it. The
                // CTE has no outer reference; UNION (not ALL) stops a loop.
                $list[] = "IF(`pxeID` IN (WITH RECURSIVE `g` (`id`) AS ("
                    . "SELECT `pmpMenuID` FROM `" . $db . "`.`pxeMenuPasswords`"
                    . " UNION SELECT `m`.`pxeID` FROM `" . $db . "`.`pxeMenu` `m`"
                    . " JOIN `g` ON `m`.`pxeParentID` = `g`.`id`"
                    . ") SELECT `id` FROM `g`), '', `pxeParams`) AS `pxeParams`";
            } elseif ('deletedObjects' === $table && 'doSnapshot' === $name) {
                // A saved copy can hold more than a node may read: transfer
                // grants, remote servers, the data of any plugin. The view
                // builds a new copy with the archive rows, the image ID and
                // the image path, and nothing else (#3523). The sweep needs
                // the ID and the path to know which waiting copies belong to
                // a deleted image (#3494). A part that is missing is null. A copy that is not a JSON object stays
                // unreadable, so the archive sweep stops: IFNULL() returns
                // text that is not JSON. IF() is nested because JSON_TYPE()
                // of text that is not JSON is an error on MySQL. BINARY,
                // because MariaDB 11.8 gives JSON_TYPE() a collation that
                // the text here may not have (error 1267). The copy of a
                // snapin is empty: a node reads the place of its file only.
                $list[] = "IF(BINARY `doType` <> 'image', '', IFNULL(IF(JSON_VALID(`doSnapshot`), IF(BINARY JSON_TYPE(`doSnapshot`) = 'OBJECT', JSON_OBJECT("
                    . "'root', JSON_OBJECT('row', JSON_OBJECT("
                    . "'imageID', JSON_EXTRACT(`doSnapshot`, '$.root.row.imageID'),"
                    . " 'imagePath', JSON_EXTRACT(`doSnapshot`, '$.root.row.imagePath'))),"
                    . " 'tables', JSON_OBJECT("
                    . "'imageArchive', JSON_EXTRACT(`doSnapshot`, '$.tables.imageArchive'))"
                    . "), NULL), NULL), '{\"imageArchive\"')) AS `doSnapshot`";
            } else {
                $list[] = '`' . $name . '`';
            }
        }
        if ('deletedObjects' === $table) {
            // The server may test a caller's condition on a row before the
            // WHERE below drops it. So a row of another type gives NULL in
            // every column but its ID.
            foreach ($list as $i => $expression) {
                $name = (string)$columns[$i]['COLUMN_NAME'];
                if ('doID' !== $name) {
                    $expression = preg_replace('/ AS `' . $name . '`$/D', '', $expression);
                    $list[$i] = "IF(BINARY `doType` IN ('image', 'snapin'), " . $expression . ', NULL) AS `' . $name . '`';
                }
            }
            $list[] = '1 AS `' . self::PLACES . '`';
        }
        $listed = '';
        if ('globalSettings' === $table) {
            $keys = array_map(
                static function ($k) {
                    return "'" . $k . "'";
                },
                self::SETTINGS
            );
            $listed = '`settingKey` IN (' . implode(',', $keys) . ')';
            // The server may test a caller's condition on a row before the
            // WHERE below drops it. So a setting that is not listed gives
            // NULL in every column.
            foreach ($list as $i => $expression) {
                $name = (string)$columns[$i]['COLUMN_NAME'];
                $expression = preg_replace('/ AS `' . $name . '`$/D', '', $expression);
                $list[$i] = 'IF(' . $listed . ', ' . $expression . ', NULL) AS `' . $name . '`';
            }
        }
        $sql = 'SELECT ' . implode(', ', $list) . ' FROM `' . $db . '`.`' . $table . '`';
        if ('' !== $listed) {
            $sql .= ' WHERE ' . $listed;
        }
        if ('deletedObjects' === $table) {
            // Exact: the column collation matches 'IMAGE' to 'image'.
            $sql .= " WHERE `doType` IN ('image', 'snapin') AND BINARY `doType` IN ('image', 'snapin')";
        }
        return $sql;
    }

    /**
     * Makes the node database and its views, and drops a view that is no
     * longer listed. Safe to run again. Run it as the main server's account.
     *
     * @param \PDO        $pdo The connection of the main server's account.
     * @param string|null $db  The main database; the connection's own when null.
     *
     * @throws \PDOException When a statement fails.
     *
     * @return int The number of views made
     */
    public static function rebuild(\PDO $pdo, ?string $db = null): int
    {
        if (null === $db) {
            $db = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
        }
        $node = self::nodeDb($db);
        $pdo->exec('CREATE DATABASE IF NOT EXISTS `' . $node . '`');
        $made = 0;
        foreach (array_keys(self::TABLES) as $table) {
            $st = $pdo->prepare(
                'SELECT `COLUMN_NAME`, `DATA_TYPE` FROM information_schema.COLUMNS'
                . ' WHERE `TABLE_SCHEMA` = ? AND `TABLE_NAME` = ? ORDER BY `ORDINAL_POSITION`'
            );
            $st->execute([$db, $table]);
            $columns = $st->fetchAll(\PDO::FETCH_ASSOC);
            $st->closeCursor();
            if (count($columns) < 1) {
                // A table this release does not have yet: no view.
                continue;
            }
            $pdo->exec(
                'CREATE OR REPLACE ALGORITHM=MERGE SQL SECURITY DEFINER VIEW `' . $node . '`.`' . $table
                . '` AS ' . self::viewSelect($db, $table, $columns)
            );
            ++$made;
        }
        $st = $pdo->prepare(
            'SELECT `TABLE_NAME` FROM information_schema.TABLES WHERE `TABLE_SCHEMA` = ?'
        );
        $st->execute([$node]);
        $have = $st->fetchAll(\PDO::FETCH_COLUMN);
        $st->closeCursor();
        foreach ($have as $name) {
            if (!isset(self::TABLES[$name])) {
                $pdo->exec('DROP VIEW IF EXISTS `' . $node . '`.`' . $name . '`');
            }
        }
        return $made;
    }

    /**
     * rebuild() for a caller that must not fail on it: a schema deploy, a
     * plugin install. A server whose account cannot create the database
     * logs one line, and the node installer's note says what to grant.
     *
     * @param \PDO|null $pdo The connection; null does nothing.
     *
     * @return bool true when the views were made
     */
    public static function rebuildQuietly(?\PDO $pdo): bool
    {
        self::$_lastError = '';
        self::$_skipped = false;
        if (null === $pdo) {
            return false;
        }
        try {
            self::rebuild($pdo);
            return true;
        } catch (\Throwable $e) {
            self::$_lastError = $e->getMessage();
            error_log('FOG node views: ' . $e->getMessage());
            // A server whose account may not create `<db>_node` (an external
            // database the installer does not manage) and that has none: no
            // node there reads through views yet, and the installer printed
            // the grants to run. Not a failed deploy. Once the database
            // exists, any failure is one.
            $code = (int)(($e instanceof \PDOException ? ($e->errorInfo[1] ?? null) : null) ?? $e->getCode());
            if (1044 === $code && !self::_nodeDbExists($pdo)) {
                self::$_skipped = true;
                return true;
            }
            return false;
        }
    }

    /**
     * Whether the last rebuildQuietly() skipped the views because the
     * account may not create the node database and it does not exist.
     * lastError() then holds the refusal, for the deploy log.
     *
     * @return bool
     */
    public static function skipped(): bool
    {
        return self::$_skipped;
    }

    /**
     * Whether `<db>_node` exists for the connection's database.
     *
     * @param \PDO $pdo The connection.
     *
     * @return bool true also when the check itself fails, so a failure is
     *              never taken for a skip
     */
    private static function _nodeDbExists(\PDO $pdo): bool
    {
        try {
            $db = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
            $st = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE `SCHEMA_NAME` = ?'
            );
            $st->execute([self::nodeDb($db)]);
            return (int)$st->fetchColumn() > 0;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * The error text of the last rebuildQuietly() that failed, so a caller
     * that must show it (the schema deploy) can. '' when it did not fail.
     *
     * @return string
     */
    public static function lastError(): string
    {
        return self::$_lastError;
    }
}
