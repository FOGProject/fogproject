<?php
/**
 * The schema must SAY which columns are optional, and agree with the models.
 *
 * GH-1245, third instalment. A column declared NOT NULL with no DEFAULT is
 * only mandatory if something enforces it, and under a non-strict sql_mode
 * the server does not -- it downgrades the error to a warning and substitutes
 * an implicit zero value. For the nine years PDODB cleared sql_mode, the
 * declaration was a comment. Removing the clear turned every one of those
 * columns into a real constraint at once, which is how saving FOG settings
 * started failing with 1364.
 *
 * Schema step 348 resolved it in the direction the models already pointed:
 * every column a model does NOT list in $databaseFieldsRequired carries a
 * DEFAULT, and every column it DOES list stays bare so that omitting it is a
 * real error. This test is what keeps those two statements the same
 * statement. Without it the schema fixes today's state and nothing stops the
 * next column arriving with the ambiguity built back in.
 *
 * ONE direction is checked: a column the models treat as optional must carry
 * a DEFAULT. That is the 1364 that started this.
 *
 * The reverse -- a required column that carries a DEFAULT -- is deliberately
 * NOT a failure, because the two senses of "required" are not the same rule.
 * $databaseFieldsRequired is what isValid() refuses to save without; a bare
 * NOT NULL is what the SERVER refuses to store. A column can honestly be both
 * ORM-required and storage-defaulted, and four already are:
 * auditChange.acSubjectID and auditLog.alSubjectID default to 0 because 0 is
 * a real "no subject" (ADR 0021), multicastSessions.msSenderPID defaults to 0
 * meaning "not running", and nfsFailures.nfDateTime defaults to the current
 * timestamp. In each the default is unreachable through the ORM, which
 * refuses the write first, so it is defense in depth rather than a hole.
 * An earlier revision of this test failed on all four, which is how the
 * distinction got noticed.
 *
 * Reads commons/schema-expected.php, which is generated FROM a migrated
 * database, so it is the shipped description of what an install looks like --
 * not a restatement of the step that produced it.
 *
 * Foreign keys are treated as required whether or not a model declares them:
 * an INSERT that forgets which host a row belongs to should fail. FOG's
 * convention is that such a column is an integer whose name ends in ID, and
 * primary keys are excluded by the AUTO_INCREMENT check.
 *
 * Usage: php tests/optional-columns-carry-defaults.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__) . '/packages/web';
$manifest = require $root . '/commons/schema-expected.php';
$failures = [];
$checks = 0;

if (empty($manifest['tables'])) {
    fwrite(STDERR, "FAIL: manifest carries no tables\n");
    exit(1);
}

/*
 * Model intent: table => [column => required?]. The chain matters -- Task
 * extends TaskType, not FOGController -- so a model that declares neither
 * $databaseFields nor $databaseFieldsRequired inherits its parent's.
 */
$raw = [];
/*
 * Two roots since core moved to PSR-4: core models live under src/, and
 * lib/ still holds the plugin tree (and the two unconverted router files).
 * Both carry models, so both have to be walked.
 */
$roots = [];
foreach (['/src', '/lib'] as $sub) {
    if (is_dir($root . $sub)) {
        $roots[] = $root . $sub;
    }
}
$files = new \AppendIterator();
foreach ($roots as $dir) {
    $files->append(
        new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir))
    );
}
foreach ($files as $file) {
    if (!$file->isFile() || 'php' !== $file->getExtension()) {
        continue;
    }
    $src = (string) file_get_contents($file->getPathname());
    if (!preg_match('/class\s+\w+\s+extends\s+\w+/', $src)) {
        continue;
    }
    foreach (
        preg_split('/(?=\bclass\s+\w+\s+extends\s+)/', $src) as $chunk
    ) {
        if (!preg_match('/^class\s+(\w+)\s+extends\s+(\w+)/', $chunk, $m)) {
            continue;
        }
        preg_match("/databaseTable\s*=\s*'([^']+)'/", $chunk, $t);
        preg_match('/databaseFields\s*=\s*\[(.*?)\n    \];/s', $chunk, $f);
        preg_match(
            '/databaseFieldsRequired\s*=\s*\[(.*?)\n    \];/s',
            $chunk,
            $r
        );
        $raw[$m[1]] = [
            'parent' => $m[2],
            'table' => $t[1] ?? null,
            'fieldsSrc' => $f[1] ?? '',
            'req' => isset($r[1])
                ? (preg_match_all("/'([^']+)'/", $r[1], $rq) ? $rq[1] : [])
                : null,
        ];
    }
}

/**
 * Walks up the extends chain for a property the class itself did not set.
 *
 * @param array  $raw  every parsed class
 * @param string $cls  the class to start from
 * @param string $key  which property
 *
 * @return mixed
 */
function ocInherit($raw, $cls, $key)
{
    $seen = [];
    while (isset($raw[$cls]) && !isset($seen[$cls])) {
        $seen[$cls] = true;
        if (null !== $raw[$cls][$key] && '' !== $raw[$cls][$key]) {
            return $raw[$cls][$key];
        }
        $cls = $raw[$cls]['parent'];
    }
    return $key === 'req' ? [] : '';
}

/**
 * True when the class is a FOGController, however far down the chain.
 *
 * @param array  $raw every parsed class
 * @param string $cls the class to test
 *
 * @return bool
 */
function ocIsController($raw, $cls)
{
    $seen = [];
    while (isset($raw[$cls]) && !isset($seen[$cls])) {
        $seen[$cls] = true;
        if ('FOGController' === $raw[$cls]['parent']) {
            return true;
        }
        $cls = $raw[$cls]['parent'];
    }
    return false;
}

$intent = [];
foreach ($raw as $cls => $def) {
    if (!ocIsController($raw, $cls) || empty($def['table'])) {
        continue;
    }
    $fieldsSrc = $def['fieldsSrc'] ?: ocInherit($raw, $cls, 'fieldsSrc');
    $req = $def['req'] ?? ocInherit($raw, $cls, 'req');
    preg_match_all("/'([^']+)'\s*=>\s*'([^']+)'/", (string) $fieldsSrc, $pairs, PREG_SET_ORDER);
    $map = [];
    foreach ($pairs as $pair) {
        $map[strtolower($pair[2])] = in_array($pair[1], (array) $req, true);
    }
    $intent[strtolower($def['table'])] = $map;
}

/*
 * The placement-intent table is a deliberately raw-SQL store, not a
 * FOGController model, so the model scan above cannot infer its required
 * fields. Keep this one explicit storage contract tied to the product's
 * prepare() INSERT column list and the generated schema manifest. This is a
 * specialized durable-record contract; it does not exempt arbitrary
 * non-model tables or relax the schema's NOT NULL requirements.
 */
$intentRequiredColumns = [
    'dpiguid', 'dpisid', 'dpihostid', 'dpigeneration', 'dpistatus',
    'dpipayload', 'dpihash', 'dpiupdated',
];
$storageRequired = [
    'directoryplacementintent' => array_fill_keys($intentRequiredColumns, true),
    // Another raw-SQL store, not a model: BootPin::recordFailure() writes it
    // with one INSERT ... ON DUPLICATE KEY UPDATE that always names the key.
    // The key is the lockout identity ("ip:...", "mac:...", "all"); a row
    // without one is meaningless, so it stays bare on purpose.
    'bootpinfailures' => ['bpfkey' => true],
    // Another raw-SQL store, not a model: PxeMenuPassword::set() writes it
    // with one INSERT ... ON DUPLICATE KEY UPDATE that always names the hash.
    // An item with a password row and no hash would be open to the empty
    // string, so the column stays bare on purpose (#2254).
    'pxemenupasswords' => ['pmphash' => true],
    // Another raw-SQL store, not a model: Schema::recordSteps() writes it with
    // one INSERT ... ON DUPLICATE KEY UPDATE that always names the step and
    // the hash. A row without either is meaningless, so both stay bare.
    'schemasteps' => ['ssstep' => true, 'sshash' => true],
    // Another raw-SQL store, not a model: Schema::recordNamed() writes it with
    // one INSERT that always names the step ID, and the updater creates it
    // from Schema::NAMED_LEDGER_DDL. The ID is the primary key and the
    // identity of the row, so it stays bare on purpose.
    'schemanamedsteps' => ['snsid' => true],
    // gh3089-peer-export initializes this raw-SQL singleton with both
    // columns. An absent origin ID must never become a shared default.
    'peerexportidentity' => ['peislot' => true, 'peiserverid' => true],
    // RemoteApply always persists the confirmed identity and both comparison
    // baselines. A binding without them cannot distinguish concurrent changes.
    'remoteapplypeers' => ['rapserverid' => true],
    // A printer mapping always names the confirmed source identity and ID.
    'remoteprinters' => ['rprsourceserver' => true, 'rprsourceid' => true],
    'remoteapplyobjects' => [
        'raoserverid' => true, 'raotype' => true, 'raoseen' => true, 'raoapplied' => true,
    ],
    // StoragePaths always writes both transport roots. An omitted root must
    // not turn a configured image pool into an empty path.
    'storagenodepaths' => ['snppath' => true, 'snpftppath' => true],
    // Composite model and GUID key. A minimum has meaning only with both
    // its version and its comparison format, so they have no default.
    'hardwaremodelfirmwareminimums' => [
        'hfmmodelid' => true, 'hfmguid' => true, 'hfmversion' => true, 'hfmversionformat' => true,
    ],
    // The compliance store always writes a named current revision and its full
    // rule document. An implicit value would make an incomplete policy active.
    'hardwarecomplianceprofiles' => ['hcpname' => true, 'hcprevision' => true],
    'hardwarecompliancerevisions' => ['hcrrevision' => true, 'hcrrules' => true, 'hcrcreated' => true],
    // ImageArchiveManager::holdForDeployment() writes this internal row in
    // one INSERT. An archive, owner, resolved root and settings are required.
    'imagedeploysources' => [
        'idsarchiveid' => true, 'idsownertype' => true, 'idsownerid' => true,
        'idsroot' => true, 'idssettings' => true,
    ],
    // Another raw-SQL store, not a model: RecycleBin::_captureOne() writes it
    // with one INSERT that always names the type, the name, the snapshot and
    // the time (#2445). A row without the snapshot could not be restored, so
    // these stay bare on purpose.
    'deletedobjects' => [
        'dotype' => true, 'doname' => true, 'dosnapshot' => true,
        'dodeletedat' => true
    ],
    // Another raw-SQL store, not a model: HostImagingRate::record() writes it
    // with one INSERT that always names the time (#2391), in the storage
    // zone. A row without the time could not be ordered, so it stays bare.
    'hostimagingrates' => ['hirrecordedat' => true],
    // Two more raw-SQL stores, not models: Router\Idempotency and
    // Router\RateLimit write them with INSERT statements that always name
    // the key (phase 4, write safety). A row without a key is meaningless,
    // so both stay bare on purpose.
    'apiidempotencykeys' => ['ikkey' => true],
    'apiratelimits' => ['rlkey' => true],
    // Another raw-SQL store, not a model: Route::imageTransferGrant() writes
    // it with one INSERT that always names the token hash, the generation and
    // the expiry (ADR 0055, D4). A row without the hash could never match a
    // token, and without the expiry it would never end, so they stay bare.
    'contenttransfers' => [
        'cttokenhash' => true, 'ctgeneration' => true, 'ctexpires' => true
    ],
    // SnapinTransfer::mint() always writes the file identity and expiry.
    'snapintransfers' => [
        'spttokenhash' => true, 'spthash' => true, 'sptsize' => true, 'sptexpires' => true
    ],
    // Two more raw-SQL stores, not models (#2974, ADR 0059):
    // NodeIdentity::enroll() writes nodeIdentities with one INSERT that
    // always names the key and its fingerprint, and NodeIdentity's nonce
    // check writes nodeReportNonces with one INSERT that names all three
    // columns. A key row without the key, or a nonce row without the nonce,
    // could never match a signed request, so they stay bare on purpose.
    'nodeidentities' => ['nipublickey' => true, 'nifingerprint' => true],
    'nodereportnonces' => [
        'nrnnonce' => true, 'nrnfingerprint' => true, 'nrntime' => true
    ],
    // Another raw-SQL store, not a model: ImageEngineJob::_insert() writes it
    // with one INSERT that always names these columns (#3643). A job without
    // an engine, a path or its places must never start to delete files, so
    // they stay bare on purpose.
    'imageenginejobs' => [
        'iejfrom' => true, 'iejto' => true, 'iejpath' => true,
        'iejplaces' => true, 'iejcreatedby' => true, 'iejcreated' => true,
        'iejupdated' => true
    ],
    // ImageMoveJob::_start() writes the row with one INSERT that names the plan
    // and the three times (#3128).
    'imagemovejobs' => [
        'imjplan' => true, 'imjstateat' => true, 'imjcreated' => true, 'imjupdated' => true
    ],
    // Another raw-SQL store, not a model: NodeShares::_replace() writes it
    // with one INSERT that always names these columns (#3818). A share without
    // its access, its rev or its state would show a false state on the page,
    // and nobody may switch one without its machine. So they stay bare on
    // purpose.
    'nodeshares' => [
        'nshname' => true, 'nshkind' => true, 'nshaccess' => true,
        'nshpath' => true, 'nshwho' => true, 'nshstate' => true,
        'nshrev' => true, 'nshreported' => true, 'nshmachine' => true
    ],
    // Another raw-SQL store, not a model: SyncNow::request() writes it with
    // one INSERT that always names these columns (#3848). A request without
    // its path could copy another folder than the user saw, and without its
    // times it would have no order and no end. So they stay bare on purpose.
    'syncnow' => [
        'snpath' => true, 'snstate' => true, 'sntime' => true, 'snseen' => true
    ],
    // Another raw-SQL store, not a model: SshKnownKeys::remember() writes it
    // with one INSERT that always names these columns (ADR 0070). A row
    // without the key of the server would refuse the right one. So they stay
    // bare on purpose.
    'nodesshknownkeys' => [
        'nskaddress' => true, 'nsktype' => true, 'nskalgo' => true,
        'nskfingerprint' => true, 'nsktime' => true
    ],
    // Another raw-SQL store, not a model: StorePlaces::store() writes it with one
    // INSERT that always names these columns (#4177). A place without its
    // path or its ID would match no folder. So they stay bare on purpose.
    'imagestoreplaces' => [
        'isppath' => true, 'isppathdigest' => true, 'ispstoreid' => true,
        'ispcheckedtime' => true
    ],
    // Another raw-SQL store, not a model: StoreAttachments writes it with one
    // INSERT that always names these columns (#4248). A store without its ID
    // would match no folder. So they stay bare on purpose.
    'imagestores' => ['istname' => true, 'iststoreid' => true, 'istcreatedtime' => true],
    // Another raw-SQL store, not a model: ImageCopyWaitManager::store() writes
    // it with one INSERT that always names these columns (#4190). A wait
    // without its times has no age, and one without its reason says nothing.
    // So they stay bare on purpose.
    'imagecopywaits' => [
        'icwreason' => true, 'icwsince' => true, 'icwlastreport' => true
    ],
    // Another raw-SQL store, not a model: FosScreen::store() writes it with one
    // INSERT that always names these columns (#4012). A screen without its size
    // cannot be drawn. So they stay bare on purpose.
    'taskscreens' => [
        'tscrows' => true, 'tsccols' => true, 'tscdata' => true, 'tsctime' => true
    ],
    // The target insert always names the captured SFTP root. There is no
    // default path that a delayed image delete can safely use.
    'filedeletetargets' => ['fdtroot' => true],
];
$intentTable = $manifest['tables']['directoryPlacementIntent'] ?? null;
$intentExpectedColumns = [
    'dpiGUID', 'dpiSID', 'dpiHostID', 'dpiGeneration', 'dpiStatus',
    'dpiPayload', 'dpiHash', 'dpiResult', 'dpiUpdated',
];
$intentModelPath = $root . '/src/Agent/DirectoryPlacementIntent.php';
$intentModelSource = is_file($intentModelPath)
    ? (string)file_get_contents($intentModelPath)
    : '';
$insertColumns = [];
if (preg_match(
    '/\$db->prepare\(\s*\'INSERT INTO directoryPlacementIntent\s*\(([^)]*)\)\s*VALUES/s',
    $intentModelSource,
    $insertMatch
)) {
    $insertColumns = array_map('strtolower', array_map('trim', explode(',', $insertMatch[1])));
}
$checks++;
if (!is_array($intentTable)
    || array_keys((array)($intentTable['columns'] ?? [])) !== $intentExpectedColumns
    || $insertColumns !== $intentRequiredColumns) {
    $failures[] = 'directoryPlacementIntent storage contract must match the actual '
        . 'DirectoryPlacementIntent::prepare() INSERT and schema manifest columns';
} else {
    foreach ($intentRequiredColumns as $column) {
        $name = array_search($column, array_map('strtolower', array_keys($intentTable['columns'])), true);
        $definition = false === $name ? '' : (string)$intentTable['columns'][array_keys($intentTable['columns'])[$name]];
        if (!preg_match('/\bNOT\s+NULL\b/i', $definition)
            || preg_match('/\bDEFAULT\b/i', $definition)) {
            $failures[] = 'directoryPlacementIntent.' . $column
                . ' must remain storage-required (NOT NULL without DEFAULT)';
        }
    }
    if (preg_match('/\bNOT\s+NULL\b/i', (string)$intentTable['columns']['dpiResult'])) {
        $failures[] = 'directoryPlacementIntent.dpiResult must remain nullable';
    }
}

$checks++;
if (count($intent) < 40) {
    $failures[] = 'only ' . count($intent) . ' models were parsed, so this '
        . 'would pass vacuously -- the scan did not reach the tree';
}

$optionalBare = [];
foreach ($manifest['tables'] as $table => $def) {
    $create = (string) ($def['create'] ?? '');
    foreach ((array) ($def['columns'] ?? []) as $column => $type) {
        $type = (string) $type;
        // Primary keys are the server's to fill.
        if (preg_match(
            '/`' . preg_quote($column, '/') . '`[^,]*AUTO_INCREMENT/i',
            $create
        )) {
            continue;
        }
        if (!preg_match('/\bNOT\s+NULL\b/i', $type)) {
            continue;
        }
        $hasDefault = (bool) preg_match('/\bDEFAULT\b/i', $type);
        $isFk = (bool) preg_match('/ID$/', $column)
            && (bool) preg_match('/^(tiny|small|medium|big)?int\b/i', $type);
        $declared = $intent[strtolower($table)][strtolower($column)] ?? null;
        $explicitStorageRequired = $storageRequired[strtolower($table)][strtolower($column)] ?? false;
        $required = $isFk || (true === $declared) || (true === $explicitStorageRequired);

        $checks++;
        if (!$required && !$hasDefault) {
            $optionalBare[] = "$table.$column ($type)";
        }
    }
}

if (count($optionalBare)) {
    $failures[] = count($optionalBare) . ' column(s) the models treat as '
        . 'optional are NOT NULL with no DEFAULT, so an INSERT that omits '
        . 'them is error 1364 on a strict server: '
        . implode(', ', array_slice($optionalBare, 0, 8))
        . (count($optionalBare) > 8 ? ', ...' : '');
}
if (count($failures)) {
    fwrite(STDERR, 'FAIL (' . count($failures) . " problem(s)):\n");
    foreach ($failures as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}

echo "ok  $checks checks passed\n";
exit(0);
