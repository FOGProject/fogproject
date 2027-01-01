<?php
/**
 * The scratch database of the API contract walk (plan D5, R4, R6).
 *
 * Included by a test that has already checked FOG_TEST_DSN, never run on its
 * own. cfxBuild() makes fog_contract_<pid> on the server FOG_TEST_DSN names
 * and does four things, in this order:
 *
 *  1. Creates every table of commons/schema-expected.php.
 *  2. Applies the foreign keys EXACTLY as production does, with
 *     SchemaReconciler::applyConstraints() on the shipped map, and asserts
 *     that the count is above zero and that no constraint was refused.
 *     FOREIGN_KEY_CHECKS is never turned off, anywhere in this file: every
 *     row below is inserted parent first, with a real reference.
 *  3. Seeds one table per class of Route::$validClasses (and the support
 *     tables the fixed routes read) in the order the constraint map allows.
 *  4. Plants a canary (a recognizable fake secret) in every secret-bearing
 *     column, so a response that leaks one is caught by cfxCanaries().
 *
 * Rows per class (side-effects.md, plan D5). Four rows, k = 0..3:
 *
 *   k 0  every nullable column NULL
 *   k 1  a value everywhere; every boolean 1; DATETIME after the boundary
 *   k 2  a value everywhere; every boolean 0; DATETIME before the boundary
 *   k 3  a value everywhere; DATETIME inside the 26 hour window (v1: null)
 *
 * A boolean here is tinyint(1), enum('0','1') or char(1). So both values of
 * every boolean appear, even where the column is nullable.
 *
 * Isolation rules from side-effects.md, kept by the values below: storage
 * node IPs are 192.0.2.x (TEST-NET-1, never routed); every task is Complete
 * or Canceled, so no task is queued or in progress for an image; the
 * FOG_TFTP_HOST setting is 192.0.2.1; every host owns one primary MAC; the
 * settings the walk may change are the CFX_ rows this file makes.
 *
 * A read-only class (history, tasklog, usertracking, syncpath,
 * syncpathassociation) is seeded by SQL like the rest and is walked with GET
 * only (the walk lists them).
 *
 * Environment: FOG_TEST_DSN, FOG_TEST_USER (default root), FOG_TEST_PASS
 * (default empty). Only the creating process drops the database (#2532).
 * A child process gets the name from the environment (FOG_CONTRACT_DB),
 * never from its own getmypid().
 *
 * Not a test: tests/run-all.sh runs only tests/*.test.*.
 */

require_once __DIR__ . '/api-write-safety-db.php';
/** The StorageEpoch boundary the fixture seeds, UTC. */
const CFX_BOUNDARY = '2026-06-01 00:00:00';
/** Rows per class, see the file header. */
const CFX_ROWS = 4;
/** The multicast session row whose image id points at no image, and that id. */
const CFX_DANGLING_IMAGE_ROW = 4;
const CFX_DANGLING_IMAGE = '999999';
/** Tables seeded besides the class tables: the fixed routes and the agent lists read them. */
// firmwareDiscovery (#4330) has no route. Its catalogHash is secret-looking,
// so the seed gives it a canary that no response may carry.
const CFX_EXTRA_TABLES = ['apiTokens', 'oauthClients', 'webhookEndpoints', 'webhookEvents', 'webhookDeliveries', 'webhookAttempts', 'savedFilters', 'userPrefs', 'agentEnrollment', 'agentEnrollToken', 'contentTransfers', 'snapinTransfers', 'remoteServers', 'remoteSnapins', 'nodeIdentities', 'firmwareDiscovery'];
/** Datetimes by row: k 1 after, k 2 before, k 3 inside the window. */
const CFX_DATETIMES = [1 => '2026-09-15 12:00:00', 2 => '2026-05-20 12:00:00', 3 => '2026-06-01 01:30:00'];

/**
 * The scratch database name, one per test run, exported for children.
 *
 * @return string
 */
function cfxDatabase()
{
    $name = getenv('FOG_CONTRACT_DB');
    if (false === $name || '' === $name) {
        $name = 'fog_contract_' . getmypid();
        putenv('FOG_CONTRACT_DB=' . $name);
    }

    return $name;
}

/**
 * A canary: a value no honest response carries. The label says which column.
 *
 * @param string $label table.column
 *
 * @return string
 */
function cfxCanary($label)
{
    return 'CNRY' . substr(md5('fog-contract|' . $label), 0, 14) . 'ZZ';
}

/**
 * Splits a manifest column definition.
 *
 * @param string $def e.g. "enum('0','1') NOT NULL DEFAULT '0'"
 *
 * @return array type, len, values (enum), nullable, unsigned
 */
function cfxParseColumn($def)
{
    preg_match('/^(\w+)(?:\(([^)]*)\))?/', $def, $m);
    $type = strtolower($m[1]);
    $arg = $m[2] ?? '';
    $values = [];
    if ('enum' === $type) {
        preg_match_all("/'([^']*)'/", $arg, $v);
        $values = $v[1];
    }

    return [
        'type' => $type,
        'len' => ctype_digit($arg) ? (int)$arg : 0,
        'values' => $values,
        'nullable' => false === stripos($def, 'NOT NULL'),
    ];
}

/**
 * Whether a column is a boolean: tinyint(1), enum('0','1') or char(1).
 *
 * @param array $col cfxParseColumn()
 *
 * @return bool
 */
function cfxIsBool(array $col)
{
    return ('tinyint' === $col['type'] && 1 === $col['len'])
        || ('enum' === $col['type'] && ['0', '1'] === $col['values'])
        || ('char' === $col['type'] && 1 === $col['len']);
}

/**
 * The tables of every class of Route::$validClasses, class => table.
 *
 * @return array
 */
function cfxClassTables()
{
    $ref = new \ReflectionProperty(\FOG\Router\Route::class, 'validClasses');
    if (PHP_VERSION_ID < 80100) {
        $ref->setAccessible(true);
    }
    $out = [];
    foreach ($ref->getValue() as $class) {
        $vars = \FOG\Base\FOGCore::getClass($class, '', true);
        $out[$class] = [
            'table' => $vars['databaseTable'],
            'fields' => $vars['databaseFields'],
        ];
    }

    return $out;
}

/**
 * Builds the scratch database and returns its name.
 *
 * Needs the harness booted (FogTestHarness::boot) so BASEPATH and the
 * autoloader exist. Registers the shutdown drop for the creating process.
 *
 * @return string
 */
function cfxBuild()
{
    $user = false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER');
    $pass = false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS');
    $server = preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN'));
    $name = cfxDatabase();
    $admin = new \PDO($server, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $admin->exec('CREATE DATABASE `' . $name . '`');
    $creator = getmypid();
    register_shutdown_function(static function () use ($name, $creator, $server, $user, $pass) {
        if (getmypid() !== $creator) {
            return;
        }
        try {
            $drop = new \PDO($server, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $drop->exec('DROP DATABASE IF EXISTS `' . $name . '`');
        } catch (\Throwable $e) {
            fwrite(STDERR, 'cannot drop ' . $name . ': ' . $e->getMessage() . "\n");
        }
    });
    $pdo = wsafePdo($name);
    $manifest = require dirname(__DIR__, 2) . '/packages/web/commons/schema-expected.php';
    foreach ($manifest['tables'] as $table) {
        $pdo->exec(portableCreate($pdo, $table['create']));
    }
    cfxApplyConstraints($pdo, $name);
    cfxSeed($pdo, $manifest);

    return $name;
}

/**
 * Gives each image partition facts of its current files, so a walk checks the
 * schema of `captureFacts` with a value: one partition known, one not.
 *
 * @param \PDO $pdo The scratch connection.
 *
 * @return void
 */
function cfxCaptureFacts(\PDO $pdo)
{
    $unknown = ['number' => 2, 'size' => null, 'fs' => null, 'encryption' => 'unknown', 'method' => null, 'reason' => '', 'resize' => null, 'encrypted' => null];
    $partition = ['number' => 1, 'size' => 510000000000, 'fs' => 'ntfs', 'encryption' => 'none', 'method' => 'used', 'reason' => '', 'resize' => true, 'encrypted' => false];
    $disks = [['number' => 1, 'size' => 512110190592, 'partitions' => [$partition, $unknown]]];
    $set = $pdo->prepare('UPDATE `images` SET `imageCaptureFacts` = ? WHERE `imageID` = ?');
    foreach ($pdo->query('SELECT `imageID`, `imageGeneration`, `imagePath` FROM `images`')->fetchAll(\PDO::FETCH_NUM) as list($id, $generation, $path)) {
        $set->execute([json_encode(['generation' => (int)$generation, 'path' => $path, 'disks' => $disks]), $id]);
    }
}

/**
 * Applies the foreign keys the way an installed server has them.
 *
 * SchemaReconciler::applyConstraints() with the shipped map, through the
 * application's own PDODB bound to the scratch database. Then counts the
 * constraints the server holds.
 *
 * @param \PDO   $pdo  The scratch connection.
 * @param string $name The scratch database.
 *
 * @return int the number of foreign keys
 */
function cfxApplyConstraints(\PDO $pdo, $name)
{
    require_once __DIR__ . '/directory-db-connect.php';
    putenv('FOG_DIRECTORY_TEST_DB=' . $name);
    directoryTestBindPdodb(directoryTestPdo());
    // The reconciler logs one line per constraint it adds: keep them out of
    // the test output.
    $log = (string)tempnam(sys_get_temp_dir(), 'cfx-fk-');
    $prior = ini_set('error_log', $log);
    // Speed: the reconciler adds each foreign key with its own ALTER, and
    // with FOREIGN_KEY_CHECKS on each ALTER copies the whole table. Take the
    // reconciler's own plan and send one ALTER per table instead, so each
    // table is rebuilt once (#2782). applyConstraints() below then runs the
    // real path over the result and must find nothing left to add.
    $byTable = [];
    $plan = \FOG\Db\SchemaReconciler::planConstraints(
        \FOG\Db\SchemaReconciler::constraints(),
        \FOG\Db\SchemaReconciler::snapshot(),
        \FOG\Db\SchemaReconciler::constraintSnapshot(),
        null,
        \FOG\Db\SchemaReconciler::nullableSnapshot()
    );
    foreach ($plan as $sql) {
        if (preg_match('/^ALTER TABLE (`[^`]+`) (ADD CONSTRAINT .+)$/', $sql, $m)) {
            $byTable[$m[1]][] = $m[2];
        }
    }
    foreach ($byTable as $table => $adds) {
        $pdo->exec('ALTER TABLE ' . $table . ' ' . implode(', ', $adds));
    }
    \FOG\Db\SchemaReconciler::applyConstraints();
    ini_set('error_log', (string)$prior);
    $late = (string)@file_get_contents($log);
    @unlink($log);
    // Each key the real path still had to add is one logged line: the
    // batched ALTERs must have left it nothing.
    if ('' !== trim($late)) {
        throw new \RuntimeException('applyConstraints() still added keys after the batch: ' . $late);
    }
    $failures = \FOG\Db\SchemaReconciler::constraintFailures();
    if (count($failures)) {
        throw new \RuntimeException('constraints refused: ' . json_encode($failures));
    }

    return cfxForeignKeyCount($pdo, $name);
}

/**
 * How many foreign keys the scratch database holds.
 *
 * @param \PDO   $pdo  The scratch connection.
 * @param string $name The scratch database.
 *
 * @return int
 */
function cfxForeignKeyCount(\PDO $pdo, $name)
{
    $q = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = ?'
    );
    $q->execute([$name]);

    return (int)$q->fetchColumn();
}

/**
 * The enabled foreign keys, as child table => [column => [parent, pcolumn]].
 *
 * @return array
 */
function cfxForeignKeys()
{
    $out = [];
    foreach (\FOG\Db\SchemaReconciler::constraints() as $rel) {
        if (empty($rel['enabled']) || empty($rel['child']) || empty($rel['column'])) {
            continue;
        }
        $out[$rel['child']][$rel['column']] = [$rel['parent'], $rel['pcolumn']];
    }

    return $out;
}

/**
 * Seeds every table, parents first.
 *
 * @param \PDO  $pdo      The scratch connection.
 * @param array $manifest commons/schema-expected.php
 *
 * @return array table => [ids in row order]
 */
function cfxSeed(\PDO $pdo, array $manifest)
{
    $classes = cfxClassTables();
    $fks = cfxForeignKeys();
    $tables = [];
    foreach ($classes as $c) {
        $tables[$c['table']] = true;
    }
    foreach (CFX_EXTRA_TABLES as $extra) {
        $tables[$extra] = true;
    }
    // Parents first. A table waits until every parent it names, among the
    // tables being seeded, has gone in. No cycle exists in the enabled map
    // (side-effects.md); a leftover is a bug here and throws.
    $order = [];
    $left = array_keys($tables);
    while (count($left)) {
        $progress = false;
        foreach ($left as $i => $table) {
            $ready = true;
            foreach ($fks[$table] ?? [] as $col => $parent) {
                if ($parent[0] !== $table && isset($tables[$parent[0]]) && !isset($order[$parent[0]])) {
                    $ready = false;
                }
            }
            if ($ready) {
                $order[$table] = true;
                unset($left[$i]);
                $progress = true;
            }
        }
        if (!$progress) {
            throw new \RuntimeException('foreign key cycle among: ' . implode(',', $left));
        }
    }
    $ids = [];
    cfxSeedCore($pdo, $ids);
    foreach (array_keys($order) as $table) {
        if (!isset($ids[$table]) || 'users' === $table) {
            cfxSeedTable($pdo, $manifest, $fks, $table, $ids);
        }
    }
    cfxSeedSupport($pdo, $ids);

    return $ids;
}

/**
 * The rows the router needs to authenticate a request, the epoch row and the
 * lookup rows the application reads by id.
 *
 * @param \PDO  $pdo The scratch connection.
 * @param array $ids By reference: table => [ids].
 *
 * @return void
 */
function cfxSeedCore(\PDO $pdo, array &$ids)
{
    $setting = $pdo->prepare(
        'INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) '
        . "VALUES (?, '', ?, 'API System')"
    );
    foreach (
        [
            'FOG_API_ENABLED' => '1',
            'FOG_API_TOKEN' => 'sha256:' . hash('sha256', 'servertoken'),
            'FOG_WEB_ROOT' => '/fog/',
            'FOG_API_RATE_LIMIT_ENABLED' => '1',
            // The walk sends more requests a minute than one client may (1200).
            'FOG_API_RATE_LIMIT_PER_MINUTE' => '100000',
            'FOG_API_RATE_LIMIT_ANON_PER_MINUTE' => '300',
            'FOG_API_AUTH_FAIL_LIMIT' => '20',
            'FOG_API_AUTH_FAIL_WINDOW' => '300',
            // side-effects.md: an image delete that cancels a task opens an
            // SSH connection to this host. The reserved TEST-NET-1 address.
            'FOG_TFTP_HOST' => '192.0.2.1',
        ] as $key => $value
    ) {
        $setting->execute([$key, $value]);
    }
    // The StorageEpoch row: boundary 2026-06-01 UTC, the prior zone New York.
    $pdo->prepare(
        'INSERT INTO `storageEpoch` (`seBoundary`, `seZone`, `seDbZone`, `seSchema`) VALUES (?, ?, ?, ?)'
    )->execute([CFX_BOUNDARY, 'America/New_York', '+00:00', 396]);
    // Task states by their real ids (TaskState reads 1..6 by number).
    $state = $pdo->prepare('INSERT INTO `taskStates` (`tsID`, `tsName`, `tsDescription`, `tsOrder`, `tsIcon`) VALUES (?, ?, ?, ?, ?)');
    foreach ([1 => 'Queued', 2 => 'Checked In', 3 => 'In-Progress', 4 => 'Complete', 5 => 'Cancel' . 'led', 6 => 'Failed'] as $id => $label) {
        $state->execute([$id, $label, $label . ' state', $id, 'check']);
        $ids['taskStates'][] = $id;
    }
    // Users 1 and 2 are the API principals; each has its own user token and
    // a canary where the password hash goes.
    $users = $pdo->prepare(
        'INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAllowAPI`, `uAPIToken`) VALUES (?, ?, ?, 1, ?)'
    );
    $users->execute([1, 'snapshot', cfxCanary('users.uPass.1'), 'sha256:' . hash('sha256', 'usertoken')]);
    $users->execute([2, 'second', cfxCanary('users.uPass.2'), 'sha256:' . hash('sha256', 'usertoken2')]);
    $ids['users'] = [1, 2];
    // User 1 (the walk's principal) is an administrator by a role that holds
    // `*`. Without one, no account counts as an administrator, and every
    // delete in the role family is refused as "no account able to administer".
    // It goes in first and stays out of $ids, so the spare last row of a
    // parent class, which the walk shifts a duplicate create to, is never it.
    $pdo->prepare("INSERT INTO `roles` (`rName`, `rDesc`) VALUES ('CFX Administrator', 'the walk principal')")->execute();
    $admin = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (?, '*')")->execute([$admin]);
    $pdo->prepare("INSERT INTO `roleUserAssoc` (`ruaName`, `ruaRoleID`, `ruaUserID`) VALUES ('', ?, 1)")->execute([$admin]);
    $ids['_core'] = true;
}

/**
 * The conditions after the first of the hardware model rule in row k.
 *
 * @param int $k The row, 0..3.
 *
 * @return string|null hwrConditions
 */
function cfxRuleConditions($k)
{
    return 0 === $k % 2
        ? null
        : (string)json_encode([['source' => 'caseasset', 'mode' => 'exact', 'pattern' => 'CFTAG' . $k]]);
}

/**
 * Rows by table that need more than the generic value of a column.
 *
 * Returns column => callable(k) or a list indexed by k. A column here wins
 * over the generic value, including the NULL of row 0.
 *
 * @param string $table The table.
 *
 * @return array
 */
function cfxOverrides($table)
{
    $ip = static function ($k) {
        return '192.0.2.' . (10 + $k);
    };
    $map = [
        'images' => [
            'imageEngine' => static function ($k) {
                return 'partclone';
            },
            'imageWimCompress' => static function ($k) {
                return 'max';
            },
            'imageCleanBootEntries' => static function ($k) {
                return $k % 3;
            },
            'imageWimIndex' => static function ($k) {
                return 1;
            },
            'imageWimAppliedBytes' => static function ($k) {
                return 0;
            },
            // No row is an edition: an edition refuses most writes.
            'imageWimSourceID' => static function ($k) {
                return null;
            },
            // Every image has its data: another state refuses a deploy.
            'imageDataState' => static function ($k) {
                return 0;
            },
        ],
        'hosts' => [
            // The generic rows exercise ordinary host operations. A
            // maintenance reservation can only be created by its lifecycle.
            'hostMaintenanceOnly' => static function ($k) {
                return 0;
            },
            'hostMaintenanceSiteID' => static function ($k) {
                return null;
            },
            'hostName' => static function ($k) {
                return 'cfhost' . $k;
            },
            'hostIP' => $ip,
            'hostCreateBy' => static function ($k) {
                return 'fixture';
            },
        ],
        'hostMAC' => [
            'hmMAC' => static function ($k) {
                return 'aa:bb:cc:dd:ee:0' . $k;
            },
            // Every host needs a primary MAC (Host.php:537).
            'hmPrimary' => static function ($k) {
                return '1';
            },
        ],
        'nfsGroupMembers' => [
            'ngmHostname' => $ip,
            'ngmMemberName' => static function ($k) {
                return 'cfnode' . $k;
            },
            'ngmIsMasterNode' => static function ($k) {
                return 0 === $k % 2 ? '1' : '0';
            },
        ],
        'globalSettings' => [
            'settingKey' => static function ($k) {
                return 'CFX_SETTING_' . $k;
            },
        ],
        // A CHECK allows only 1 or NULL, and a UNIQUE key allows one 1.
        'sites' => [
            'siteCatchAll' => static function ($k) {
                return 1 === $k ? 1 : null;
            },
        ],
        // Values the model checks on load or save.
        'printers' => [
            'pConfig' => static function ($k) {
                return ['Local', 'Network', 'Cups', 'iPrint', 'Local'][$k];
            },
        ],
        'roles' => [
            'rAllowedNetworks' => static function ($k) {
                return 0 === $k ? '' : '192.0.2.0/24';
            },
        ],
        'software' => [
            'swBackend' => static function ($k) {
                return ['choco', 'snap', 'winget', 'choco', 'winget'][$k];
            },
            'swState' => static function ($k) {
                return 0 === $k % 2 ? 'present' : 'absent';
            },
            'swVersion' => static function ($k) {
                return '';
            },
        ],
        // The link state is empty or present or absent (Software::STATES).
        'softwareAssoc' => [
            'swaState' => static function ($k) {
                return [null, 'present', 'absent', 'present', 'absent'][$k];
            },
        ],
        'groupSoftwareAssoc' => [
            'gswaState' => static function ($k) {
                return [null, 'present', 'absent', 'present', 'absent'][$k];
            },
        ],
        // A role holds a name the permission registry knows.
        'rolePermissions' => [
            'rpName' => static function ($k) {
                return ['host.view', 'image.view', 'snapin.view', 'group.view', 'host.edit'][$k];
            },
        ],
        'pxeMenu_' => [],
        'regProfiles' => [
            'rpMask' => static function ($k) {
                return 'cf-*';
            },
            'rpSlug' => static function ($k) {
                return 'cfslug' . $k;
            },
        ],
        // A rule's source and mode are fixed lists (HardwareModelRule), and a
        // wildcard pattern needs four characters, so a filler value is refused.
        'hardwareModelRules' => [
            'hwrSource' => static function ($k) {
                // Reversed: the table gets fewer rows than there are sources,
                // and the newest ones, at the end, need the walk most.
                $sources = array_reverse(\FOG\Util\HardwareModelMatcher::SOURCES);

                return $sources[$k % count($sources)];
            },
            'hwrMode' => static function ($k) {
                return ['exact', 'prefix', 'suffix', 'contains'][$k % 4];
            },
            'hwrPattern' => static function ($k) {
                return 'CFPATTERN' . $k;
            },
            // The asset tag is the last source, so each list is in the order
            // that a save gives it (#3828). No route may answer the key: row 2
            // has a canary there. A save of that row clears it, so it is not
            // row 0, which a PUT must leave as it was.
            'hwrConditions' => static function ($k) {
                return cfxRuleConditions($k);
            },
            'hwrConditionsKey' => static function ($k) {
                if (2 === $k) {
                    return cfxCanary('hardwareModelRules.hwrConditionsKey.2');
                }

                return 0 === $k ? '' : hash('sha256', cfxRuleConditions($k));
            },
        ],
        // The firmware policy of a model is one of four values (ADR 0057),
        // so a filler string is refused with 400.
        'hardwareModels' => [
            'hwmFirmwarePolicy' => static function ($k) {
                return '';
            },
            // On or off (#3584); a filler number is refused with 400.
            'hwmShutdown' => static function ($k) {
                return $k % 2;
            },
            // The same (#4477).
            'hwmIpxeDriver' => static function ($k) {
                return $k % 2;
            },
        ],
        'fileDeleteQueue' => [
            'fdqPathType' => static function ($k) {
                return 0 === $k % 2 ? 'Image' : 'Snapin';
            },
        ],
        'bundleItems' => [
            'biType' => static function ($k) {
                return ['software', 'snapin', 'printer', 'software', 'snapin'][$k];
            },
            'biState' => static function ($k) {
                return null;
            },
        ],
        'pxeMenu' => [
            'pxeParentID' => static function ($k) {
                return null;
            },
            // A submenu (odd rows) cannot be the default item.
            'pxeDefault' => static function ($k) {
                return 2 === $k ? 1 : 0;
            },
        ],
        // msImage holds an image id as a string, '' for none. Row 4 (the extra
        // row cfxSeedTable() adds) names an image that does not exist: v1 must
        // answer it as it answers a session with no image.
        'multicastSessions' => [
            'msImage' => static function ($k) {
                if (CFX_DANGLING_IMAGE_ROW === $k) {
                    return CFX_DANGLING_IMAGE;
                }

                return 0 === $k ? '' : (string)($k + 1);
            },
        ],
        // GET /agent/enrollments lists the pending ones, and decodes the
        // identity as JSON.
        'agentEnrollment' => [
            'aeState' => static function ($k) {
                return 'pending';
            },
            'aeIdentity' => static function ($k) {
                return '{}';
            },
        ],
        'webhookEndpoints' => [
            'wepApiVersion' => static function ($k) {
                return 0 === $k % 2 ? 'v1' : 'v2';
            },
        ],
        'webhookDeliveries' => [
            'wdlState' => static function ($k) {
                return 'pending';
            },
        ],
        'oui' => [
            'ouiMACPrefix' => static function ($k) {
                return '00:00:0' . $k;
            },
        ],
        // The column holds only 0 or 1 (#3697), so a filler string is refused.
        'scheduledTasks' => [
            'stIsGroup' => static function ($k) {
                return (string)($k % 2);
            },
        ],
        'tasks' => [
            // Complete or Canceled: never queued or in progress.
            'taskStateID' => static function ($k) {
                return 0 === $k % 2 ? 4 : 5;
            },
            // These are ordinary tasks without an archived source.
            'taskArchiveGeneration' => static function () {
                return null;
            },
        ],
        'users' => [
            'uName' => static function ($k) {
                return 'cfuser' . $k;
            },
            'uAPIToken' => static function ($k) {
                return cfxCanary('users.uAPIToken.' . $k);
            },
            'uPass' => static function ($k) {
                return cfxCanary('users.uPass.' . $k);
            },
        ],
    ];

    return $map[$table] ?? [];
}

/**
 * Inserts the four rows of one table.
 *
 * @param \PDO   $pdo      The scratch connection.
 * @param array  $manifest commons/schema-expected.php
 * @param array  $fks      cfxForeignKeys()
 * @param string $table    The table.
 * @param array  $ids      By reference: table => [ids].
 *
 * @return void
 */
function cfxSeedTable(\PDO $pdo, array $manifest, array $fks, $table, array &$ids)
{
    $spec = $manifest['tables'][$table];
    preg_match('/PRIMARY KEY \(`([^`]+)`\)/', $spec['create'], $pk);
    // Only a counted key fills itself: the key of snapinTransfers is a hash.
    $pkCol = false === strpos($spec['create'], 'AUTO_INCREMENT') ? null : ($pk[1] ?? null);
    $over = cfxOverrides($table);
    $sensitive = cfxSecretColumns();
    // A table other tables point at gets one spare row nothing points at, so
    // the walk can create a child (a host's autologout row) without a
    // duplicate key.
    $isParent = false;
    foreach ($fks as $columns) {
        foreach ($columns as $parent) {
            $isParent = $isParent || $parent[0] === $table;
        }
    }
    $rows = CFX_ROWS + ($isParent ? 1 : 0);
    if ('multicastSessions' === $table) {
        // The row after the four: a session whose image row does not exist.
        $rows = max($rows, CFX_DANGLING_IMAGE_ROW + 1);
    }
    for ($k = 0; $k < $rows; $k++) {
        $row = [];
        foreach ($spec['columns'] as $name => $def) {
            if ($name === $pkCol) {
                continue;
            }
            $col = cfxParseColumn($def);
            if (isset($over[$name])) {
                $row[$name] = is_callable($over[$name]) ? $over[$name]($k) : $over[$name][$k];
                continue;
            }
            if (isset($fks[$table][$name])) {
                $parent = $fks[$table][$name];
                $parentIds = $ids[$parent[0]] ?? [];
                if ($parent[0] === $table) {
                    $parentIds = $ids[$table] ?? [];
                }
                if ('users' === $parent[0]) {
                    // Users 1 and 2 sign the walk's requests. They keep no
                    // role, group or site, so their permissions stay `*`.
                    $parentIds = array_slice($parentIds, 2);
                }
                if (!count($parentIds)) {
                    $row[$name] = $col['nullable'] ? null : 0;
                } elseif ($col['nullable'] && 0 === $k) {
                    $row[$name] = null;
                } else {
                    $row[$name] = $parentIds[$k % count($parentIds)];
                }
                continue;
            }
            if (isset($sensitive[$table][$name])) {
                $row[$name] = cfxCanary($table . '.' . $name . '.' . $k);
                continue;
            }
            if ($col['nullable'] && 0 === $k) {
                $row[$name] = null;
                continue;
            }
            $row[$name] = cfxValue($table, $name, $col, $k);
        }
        $cols = array_keys($row);
        $sql = 'INSERT INTO `' . $table . '` (`' . implode('`, `', $cols) . '`) VALUES ('
            . implode(', ', array_fill(0, count($cols), '?')) . ')';
        if (!count($cols)) {
            $sql = 'INSERT INTO `' . $table . '` () VALUES ()';
        }
        $pdo->prepare($sql)->execute(array_values($row));
        $ids[$table][] = (int)$pdo->lastInsertId();
    }
}

/**
 * The generic value of a column in row k (k >= 1, or a NOT NULL column).
 *
 * @param string $table The table.
 * @param string $name  The column.
 * @param array  $col   cfxParseColumn()
 * @param int    $k     The row, 0..3.
 *
 * @return mixed
 */
function cfxValue($table, $name, array $col, $k)
{
    if (cfxIsBool($col)) {
        return 1 === $k % 2 ? '1' : '0';
    }
    switch ($col['type']) {
        case 'datetime':
        case 'timestamp':
            return CFX_DATETIMES[$k] ?? CFX_DATETIMES[1];
        case 'date':
            return substr(CFX_DATETIMES[$k] ?? CFX_DATETIMES[1], 0, 10);
        case 'time':
            return '10:00:0' . $k;
        case 'enum':
            return $col['values'][$k % count($col['values'])];
        case 'int':
        case 'tinyint':
        case 'smallint':
        case 'mediumint':
        case 'bigint':
            return $k + 1;
        case 'decimal':
        case 'float':
        case 'double':
            return $k + 1;
        case 'varchar':
        case 'char':
            // The row number stays at the end, so a unique column stays unique
            // when the name is cut to the column length.
            return substr($name, 0, max(0, $col['len'] - 1)) . $k;
        default:
            return $name . ' text ' . $k;
    }
}

/**
 * The secret-bearing columns: table => [column => true].
 *
 * A friendly key that matches Redaction::CREDENTIAL_PATTERN and is not
 * exempt, plus Route's own two tiers, mapped to the database column through
 * the model. Plus the columns of the tables that no route exposes through a
 * class (api tokens, webhook secrets).
 *
 * @return array
 */
function cfxSecretColumns()
{
    static $out = null;
    if (null !== $out) {
        return $out;
    }
    $out = [
        'apiTokens' => ['atHash' => true],
        'webhookEndpoints' => ['wepSecretHash' => true, 'wepSecretEnc' => true, 'wepPrevSecretEnc' => true],
        'remoteSnapins' => ['rspSettings' => true],
    ];
    $always = \FOG\Router\Route::$sensitiveAlwaysFields;
    $manifestFile = dirname(__DIR__, 2) . '/packages/web/commons/schema-expected.php';
    $manifest = require $manifestFile;
    foreach (cfxClassTables() as $class => $info) {
        foreach ($info['fields'] as $friendly => $column) {
            $listed = in_array($friendly, $always[$class] ?? [], true);
            // The exempt list is in the case of the friendly key it names.
            $exempt = array_map('strtolower', \FOG\Auth\Redaction::$patternExempt[$class] ?? []);
            $pattern = 1 === preg_match(\FOG\Auth\Redaction::CREDENTIAL_PATTERN, $friendly)
                && !in_array(strtolower($friendly), $exempt, true);
            if (!$listed && !$pattern) {
                continue;
            }
            $def = $manifest['tables'][$info['table']]['columns'][$column] ?? null;
            if (null === $def) {
                continue;
            }
            $parsed = cfxParseColumn($def);
            if (in_array($parsed['type'], ['varchar', 'text', 'longtext', 'char'], true) && ($parsed['len'] ?: 99) >= 20) {
                $out[$info['table']][$column] = true;
            }
        }
    }
    // The second, independent list: by column NAME over the whole manifest,
    // so a secret column the model code does not know about is planted too.
    foreach (cfxPatternColumns()['planted'] as $table => $cols) {
        foreach (array_keys($cols) as $column) {
            $out[$table][$column] = true;
        }
    }

    return $out;
}

/** The column names that look like a secret, over the whole manifest. */
const CFX_SECRET_NAME_PATTERN = '/pass|key|token|secret|hash|cred|psk/i';

/**
 * Columns whose name matches CFX_SECRET_NAME_PATTERN and that get no canary,
 * with the reason. The set may only shrink (CFX_SECRET_EXEMPT_COUNT): a name
 * that looks like a secret is planted unless it is here. "table.column".
 */
const CFX_SECRET_EXEMPT = [
    'globalSettings.settingKey' => 'The NAME of a setting (FOG_API_TOKEN), the key of a key/value pair. The fixture sets it by cfxOverrides().',
    'hostUserSession.husSessionKey' => 'The operating system\'s own session identifier (a WTS number, a logind id): an opaque local handle that authenticates nobody (Redaction::$patternExempt, hostusersession).',
    'pxeMenu.pxeKeySequence' => 'The unlock sequence of a menu entry, rendered into the iPXE menu in clear (Redaction::$patternExempt, pxemenuoptions).',
    'tasks.taskPassreset' => 'A "reset the password on next boot" setting of the task, not a credential (Redaction::$patternExempt, task).',
    'hostFactState.hfsHash' => 'A digest of the facts the agent reported, for change detection: it is data about the host, not a credential, and the route returns it by design.',
    'snapins.sHash' => 'The digest of the snapin file, which the client checks the download against: public by design, returned on every snapin.',
];
/** The size of CFX_SECRET_EXEMPT. Lower it with an entry, never raise it. */
const CFX_SECRET_EXEMPT_COUNT = 6;
/** Secret-looking columns of tables the fixture does not seed. May only shrink. */
const CFX_SECRET_UNSEEDED_COUNT = 15;
/** Secret-looking columns that cannot hold a canary (type, foreign key). May only shrink. */
// 6 since contentTransfers is seeded (ADR 0055): its ctTokenHash now carries
// a canary, and ctAPITokenID is a foreign key, an id and not a secret.
// 7 with remoteServers.rsPeerApprovalTokenID (#3089): the id of the API token
// a paired server's peer approvals use, an int and not a secret, as
// ctAPITokenID is.
// 8 with snapinTransfers.sptAPITokenID (#3089): an id, as ctAPITokenID is.
const CFX_SECRET_CANNOT_COUNT = 8;

/**
 * Every manifest column whose name matches CFX_SECRET_NAME_PATTERN, sorted
 * into the ones that get a canary, the ones on the exempt list, and the ones
 * that cannot hold one (a type that is not text of 20 characters or more, or a
 * foreign key, whose value the seeder takes from the parent row).
 *
 * @return array planted, exempt, cannot, unseeded, unknownExempt: table.column
 *               => true (exempt: the reason; cannot: column => reason);
 *               unseeded lists columns of a table the fixture has no rows for;
 *               unknownExempt lists exempt entries that name no manifest column
 */
function cfxPatternColumns()
{
    static $out = null;
    if (null !== $out) {
        return $out;
    }
    $manifest = require dirname(__DIR__, 2) . '/packages/web/commons/schema-expected.php';
    $fks = cfxForeignKeys();
    $out = ['planted' => [], 'exempt' => [], 'cannot' => [], 'unseeded' => [], 'unknownExempt' => []];
    $seen = [];
    $seeded = array_fill_keys(CFX_EXTRA_TABLES, true);
    foreach (cfxClassTables() as $info) {
        $seeded[$info['table']] = true;
    }
    foreach ($manifest['tables'] as $table => $spec) {
        foreach ($spec['columns'] as $column => $def) {
            if (1 !== preg_match(CFX_SECRET_NAME_PATTERN, $column)) {
                continue;
            }
            $seen[$table . '.' . $column] = true;
            $parsed = cfxParseColumn($def);
            if (isset(CFX_SECRET_EXEMPT[$table . '.' . $column])) {
                $out['exempt'][$table . '.' . $column] = CFX_SECRET_EXEMPT[$table . '.' . $column];
            } elseif (!isset($seeded[$table])) {
                // No rows in the fixture, so no canary can be planted. Counted
                // and pinned (CFX_SECRET_UNSEEDED_COUNT): it may only shrink.
                $out['unseeded'][$table . '.' . $column] = true;
            } elseif (isset($fks[$table][$column])) {
                $out['cannot'][$table . '.' . $column] = 'foreign key';
            } elseif (!in_array($parsed['type'], ['varchar', 'text', 'longtext', 'mediumtext', 'tinytext', 'char'], true) || ($parsed['len'] ?: 99) < 20) {
                $out['cannot'][$table . '.' . $column] = 'type ' . $parsed['type'] . ($parsed['len'] ? '(' . $parsed['len'] . ')' : '');
            } else {
                $out['planted'][$table][$column] = true;
            }
        }
    }
    $out['unknownExempt'] = array_values(array_diff(array_keys(CFX_SECRET_EXEMPT), array_keys($seen)));

    return $out;
}

/**
 * Every canary the fixture planted, plus the credentials the requests use.
 *
 * @param \PDO $pdo The scratch connection.
 *
 * @return string[] value => the column it came from
 */
function cfxCanaries(\PDO $pdo)
{
    $out = [];
    foreach (cfxSecretColumns() as $table => $cols) {
        foreach (array_keys($cols) as $col) {
            foreach ($pdo->query('SELECT `' . $col . '` FROM `' . $table . '`')->fetchAll(\PDO::FETCH_COLUMN) as $v) {
                if (is_string($v) && 0 === strpos($v, 'CNRY')) {
                    $out[$v] = $table . '.' . $col;
                }
            }
        }
    }
    $out[cfxCanary('users.uPass.1')] = 'users.uPass';
    $out[cfxCanary('users.uPass.2')] = 'users.uPass';
    // The credentials of the requests themselves.
    $out['servertoken'] = 'FOG_API_TOKEN';
    $out['usertoken'] = 'users.uAPIToken of the caller (also the prefix of the second user\'s)';
    $out['usertoken2'] = 'users.uAPIToken';
    // The requests send both tokens base64 encoded in their headers.
    $out[base64_encode('servertoken')] = 'FOG_API_TOKEN, base64';
    $out[base64_encode('usertoken')] = 'users.uAPIToken of the caller, base64';
    $out[WSAFE_BEARER] = 'apiTokens bearer';

    return $out;
}

/**
 * The seeds the support tables and the lookup rows need (webhook, saved
 * filter, user preference, API token).
 *
 * @param \PDO  $pdo The scratch connection.
 * @param array $ids table => [ids]
 *
 * @return void
 */
function cfxSeedSupport(\PDO $pdo, array $ids)
{
    // One Bearer token for user 1 (the walk's principal) with its real hash.
    $pdo->prepare(
        'INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`) VALUES (1, ?, ?, 1)'
    )->execute(['contract', hash('sha256', WSAFE_BEARER)]);
}
