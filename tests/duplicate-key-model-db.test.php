<?php
/**
 * FOGController::save() plain INSERT mode and DuplicateKey (#2756).
 *
 * A plainInsert() save of a NEW object is a plain INSERT. A duplicate unique
 * key writes nothing and throws FOG\Exception\DuplicateKey, which carries the
 * key name and its columns, never the entry value. Every other save keeps the
 * INSERT ... ON DUPLICATE KEY UPDATE it always had. This runs against a real
 * scratch database (tests/lib/api-write-safety-db.php), in process.
 *
 * What it pins, and why each is here:
 *
 *  1. The key-name parser, from MESSAGES CAPTURED from real servers, not from
 *     a format this file believes in: MariaDB 11.8.8 writes `key`, MySQL 8.4
 *     writes `table.key`. An entry value that holds " for key '" or a quote
 *     does not fool it.
 *  2. The manifest agrees with the server (F5): for every unique key of every
 *     table, DuplicateKey::columnsFromManifest() equals what
 *     information_schema.STATISTICS says, in order. A hand-written table pins
 *     the shapes: one column, composite, two separate keys, a legacy `_2`
 *     index.
 *  3. The mode is narrow: an object WITHOUT plainInsert() still upserts (the
 *     internal callers rely on it: Host::setModuleState), an object that
 *     names an id keeps the upsert, and a no-change upsert keeps the
 *     existing row's id (#2844; it used to return false). A 1062 on the
 *     upsert arm (its UPDATE half moving a row onto a value a third row
 *     holds) is the same DuplicateKey (row 65; it used to return false).
 *  4. The exception, the history table and the logs never hold the entry
 *     value, for a user, an API token and a FOS secret (F1), with the quiet
 *     duplicate path on and with throwOnQueryError on.
 *  5. One case per unique key of every REST class (the ratchet). A row is
 *     created, then a second object that collides on exactly that key is
 *     saved with plainInsert(): DuplicateKey, the key and columns are the
 *     server's, the stored row is byte-identical, the count is unchanged. A
 *     REST class with a unique key that this file neither covers nor exempts
 *     fails.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/duplicate-key-model-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/certificate-maker.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP duplicate key model: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Exception\DuplicateKey;
use FOG\Router\Route;

$t = new FogChecks();

// Setup: the scratch database and the boot. ---------------------------------
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('duplicate-key-model');
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-snapshot');
}
if (!defined('FOG_CHANNEL')) {
    define('FOG_CHANNEL', 'snapshot');
}
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

// 1. The parser, from captured server messages. -----------------------------
// Captured 2026-12-12 by the #2756 build: the same statement on both servers.
$captured = [
    // [server, table, message, expected key]
    ['MariaDB 11.8.8', 'imageTypes', "Duplicate entry 'x' for key 'imageTypeValue'", 'imageTypeValue'],
    ['MariaDB 11.8.8', 'hostMAC', "Duplicate entry 'aa' for key 'hmMAC'", 'hmMAC'],
    ['MariaDB 11.8.8', 'u2', "Duplicate entry '1-2' for key 'abKey'", 'abKey'],
    ['MariaDB 11.8.8', 'u2', "Duplicate entry 'it's' for key 'imageTypeValue'", 'imageTypeValue'],
    ['MySQL 8.4', 'imageTypes', "Duplicate entry 'x' for key 'imageTypes.imageTypeValue'", 'imageTypeValue'],
    ['MySQL 8.4', 'hostMAC', "Duplicate entry 'aa' for key 'hostMAC.hmMAC'", 'hmMAC'],
    ['MySQL 8.4', 'u2', "Duplicate entry '1-2' for key 'u2.abKey'", 'abKey'],
    ['MySQL 8.4', 'imageTypes', "Duplicate entry 'it's' for key 'imageTypes.imageTypeValue'", 'imageTypeValue'],
    // lower_case_table_names=1 lowers the table part, not the key name.
    ['MySQL 8.4 lower_case_table_names=1', 'imageTypes', "Duplicate entry 'x' for key 'imagetypes.imageTypeValue'", 'imageTypeValue'],
    // An entry value that carries the marker itself. The key is the LAST one.
    ['MariaDB 11.8.8', 'imageTypes', "Duplicate entry 'a for key 'nope'' for key 'imageTypeValue'", 'imageTypeValue'],
    ['MySQL 8.4', 'imageTypes', "Duplicate entry 'a for key 'nope'' for key 'imageTypes.imageTypeValue'", 'imageTypeValue'],
];
foreach ($captured as $c) {
    $t->check(
        "the key name parses from a $c[0] message: $c[3]",
        $c[3] === DuplicateKey::keyFromServerMessage($c[1], $c[2])
    );
}
$t->check('a message with no key name parses to an empty name', '' === DuplicateKey::keyFromServerMessage('t', 'Something else'));

// 2. The manifest against the server. ---------------------------------------
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$stat = $pdo->prepare(
    'SELECT TABLE_NAME t, INDEX_NAME i, COLUMN_NAME c FROM information_schema.STATISTICS '
    . "WHERE TABLE_SCHEMA = ? AND NON_UNIQUE = 0 AND INDEX_NAME <> 'PRIMARY' "
    . 'ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX'
);
$stat->execute([$db]);
$oracle = [];
foreach ($stat->fetchAll(\PDO::FETCH_ASSOC) as $row) {
    $oracle[$row['t']][$row['i']][] = $row['c'];
}
$mismatch = [];
$keys = 0;
foreach ($oracle as $table => $indexes) {
    foreach ($indexes as $index => $columns) {
        $keys++;
        if ($columns !== DuplicateKey::columnsFromManifest($manifest, $table, $index)) {
            $mismatch[] = "$table.$index";
        }
    }
}
$t->check("the manifest gives the server's columns for all $keys unique keys", [] === $mismatch);
if ([] !== $mismatch) {
    fwrite(STDERR, 'mismatch: ' . implode(', ', $mismatch) . "\n");
}
// The shapes, by hand, so the oracle above is not the only witness.
$cases = [
    'one column' => ['imageTypes', 'imageTypeValue', ['imageTypeValue']],
    'composite' => ['groupMembers', 'gmHostID', ['gmHostID', 'gmGroupID']],
    'a second key on the same table' => ['groupMembers', 'gmGroupID', ['gmHostID', 'gmGroupID']],
    'two separate keys: the first' => ['sites', 'siteName', ['siteName']],
    'two separate keys: the second' => ['sites', 'siteCatchAll', ['siteCatchAll']],
    'a legacy _2 index' => ['hostMAC', 'hmMAC_2', ['hmMAC']],
    'a key named like the column' => ['modules', 'short_name', ['short_name']],
    'an unknown key' => ['imageTypes', 'nope', []],
    'an unknown table (a plugin)' => ['pluginTable', 'k', []],
    'the primary key is not a unique key here' => ['imageTypes', 'PRIMARY', []],
];
foreach ($cases as $label => $c) {
    $t->check("columns: $label", $c[2] === DuplicateKey::columnsFromManifest($manifest, $c[0], $c[1]));
}
$t->check(
    'a key with a prefix length still lists its column',
    ['a'] === DuplicateKey::columnsFromManifest(
        ['tables' => ['x' => ['create' => 'CREATE TABLE `x` ( `a` text, UNIQUE KEY `k` (`a`(10)) )']]],
        'x',
        'k'
    )
);
$t->check(
    'the old insertId = 0 path has no key and no columns',
    [] === DuplicateKey::columnsFromManifest($manifest, 'imageTypes', '')
);

// Helpers for 3 to 5. --------------------------------------------------------
// (Section 1 is the parser, section 2 the manifest, above.)
$modelOf = static function ($class) {
    $fqcn = '\\FOG\\Items\\' . $class;

    return new $fqcn();
};
$prop = static function ($object, $name) {
    $r = new \ReflectionProperty(\FOG\Base\FOGController::class, $name);
    $r->setAccessible(true);

    return $r->getValue($object);
};
$dump = static function ($table) use ($pdo) {
    return json_encode($pdo->query('SELECT * FROM `' . $table . '` ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC));
};
$count = static function ($table) use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
};

// 3. The mode is narrow. -----------------------------------------------------
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeName`, `imageTypeValue`) VALUES ('Base', 'k1')");
$before = $dump('imageTypes');
$plain = $modelOf('ImageType')->set('name', 'Other')->set('type', 'k1');
$thrown = null;
try {
    $plain->plainInsert()->save();
} catch (DuplicateKey $e) {
    $thrown = $e;
}
$t->check('a plainInsert() duplicate throws DuplicateKey', $thrown instanceof DuplicateKey);
$t->check('it names the server key and its column', $thrown && 'imageTypeValue' === $thrown->key() && ['imageTypeValue'] === $thrown->columns());
$t->check('it names the model field, not the column', $thrown && ['type'] === $thrown->fields());
$t->check('it names the table', $thrown && 'imageTypes' === $thrown->table());
$t->check('the stored row is byte-identical', $before === $dump('imageTypes'));

// Without plainInsert() the same object is today's upsert: the row is replaced.
$upsert = $modelOf('ImageType')->set('name', 'Replaced')->set('type', 'k1');
$ok = $upsert->save();
$t->check('without plainInsert() a duplicate still upserts', false !== $ok && 1 === $count('imageTypes'));
$t->check(
    'and the upsert replaced the row (the behavior internal callers rely on)',
    'Replaced' === $pdo->query("SELECT `imageTypeName` FROM `imageTypes` WHERE `imageTypeValue` = 'k1'")->fetchColumn()
);
// Turning the mode off again is allowed.
$off = $modelOf('ImageType')->set('name', 'Back')->set('type', 'k1')->plainInsert()->plainInsert(false);
$t->check('plainInsert(false) is the upsert again', false !== $off->save());

// An object that names an id with no row keeps the upsert (the narrow reading).
$withId = $modelOf('ImageType');
$withId->set('id', 77)->set('name', 'IdGiven')->set('type', 'k1')->plainInsert();
$idSave = null;
try {
    $idSave = $withId->save();
} catch (DuplicateKey $e) {
    $idSave = 'threw';
}
$t->check('an object with an id and no row keeps the upsert', 'threw' !== $idSave);

// #2844: an upsert that changes nothing keeps the existing row's id and is a
// success (it used to be insertId 0 and false).
$pdo->exec('DELETE FROM `imageTypes`');
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeName`, `imageTypeValue`) VALUES ('Same', 'k2')");
$sameId = (int)$pdo->query("SELECT `imageTypeID` FROM `imageTypes` WHERE `imageTypeValue` = 'k2'")->fetchColumn();
$same = $modelOf('ImageType')->set('name', 'Same')->set('type', 'k2');
$t->check('a no-change upsert is a success with the existing id', false !== $same->save() && $sameId === (int)$same->get('id'));
$same = $modelOf('ImageType')->set('name', 'Same')->set('type', 'k2')->plainInsert();
$caught = false;
try {
    $same->save();
} catch (DuplicateKey $e) {
    $caught = true;
}
$t->check('the same row with plainInsert() is a DuplicateKey, not false', $caught);

// Host::setModuleState flips an existing row through the upsert.
$pdo->exec('DELETE FROM `moduleStatusByHost`');
$host = (new \FOG\Items\Host())->set('name', 'modhost');
$host->save();
$hid = (int)$host->get('id');
$mod = (new \FOG\Items\Module())->set('name', 'm')->set('shortName', 'mm');
$mod->save();
$mid = (int)$mod->get('id');
$host = new \FOG\Items\Host($hid);
$host->setModuleState([$mid], 1);
$host = new \FOG\Items\Host($hid);
$host->setModuleState([$mid], 0);
$state = $pdo->query('SELECT COUNT(*), MIN(`msState`) FROM `moduleStatusByHost` WHERE `msHostID` = ' . $hid)->fetch(\PDO::FETCH_NUM);
$t->check('Host::setModuleState flips an existing row, one row, no 409', 1 === (int)$state[0] && 0 === (int)$state[1]);

// 4. The entry value reaches no exception, history row or log (F1). ----------
// A random name, created with mkdir() and no recursion, so it fails if the
// directory exists: no fixed or pid-reused path.
$logDir = sys_get_temp_dir() . '/fog-dup-log-' . bin2hex(random_bytes(8));
if (!mkdir($logDir, 0700)) {
    fwrite(STDERR, "cannot create the log directory $logDir\n");
    exit(1);
}
$errLog = $logDir . '/php-error.log';
ini_set('error_log', $errLog);
ini_set('log_errors', '1');
// The fault log directory, as the installer makes it: PDODB writes a failed
// statement's server message there (FOGBase::logFault()). Without it a fault
// falls back to PHP's error log above. The helper reads both places.
@mkdir(FOG_LOG_DIR . DIRECTORY_SEPARATOR . \FOG\Base\FOGBase::FAULT_LOG_SUBDIR, 0700, true);
$logText = static function () use ($logDir) {
    $s = '';
    foreach ([$logDir, FOG_LOG_DIR] as $dir) {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile()) {
                $s .= (string)@file_get_contents($f->getPathname());
            }
        }
    }

    return $s;
};
$clearLogs = static function () use ($logDir) {
    foreach ([$logDir, FOG_LOG_DIR] as $dir) {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile()) {
                @unlink($f->getPathname());
            }
        }
    }
};
$secret = 'Zq7Xk9-' . bin2hex(random_bytes(4));
// History is written only for a signed-in user (FOGBase::logHistory()), and
// the harness boots an anonymous one. Sign a real user in, or the history
// checks below pass with no history writer running at all.
$pdo->exec("INSERT INTO `users` (`uName`, `uPass`, `uType`) VALUES ('dk-actor', 'x', 0)");
$actor = new \FOG\Items\User((int)$pdo->lastInsertId());
FogTestHarness::setStatic('FOGBase', 'FOGUser', $actor);
// Full access: the role and user group rows below are refused without it.
FogTestHarness::setStatic('Authorization', '_permCache', [(int)$actor->get('id') => ['*']]);
$t->check('the acting user is signed in', $actor->isValid());
// How many history lines hold a value. The first, successful create of a
// user or a FOS secret writes its name (here the value) into history by
// design, so the checks compare the count before and after the duplicate.
$historyCount = static function ($value) use ($pdo) {
    $q = $pdo->prepare('SELECT COUNT(*) FROM `history` WHERE `hText` LIKE :v');
    $q->execute([':v' => '%' . $value . '%']);

    return (int)$q->fetchColumn();
};
// Control: with that user, a history line does land, so "no history row holds
// the entry value" below can fail.
$logHistory = new \ReflectionMethod(\FOG\Base\FOGBase::class, 'logHistory');
$logHistory->setAccessible(true);
$controlValue = 'dk-control-' . bin2hex(random_bytes(4));
$logHistory->invoke(null, 'control ' . $controlValue);
$t->check('control: a history line lands for the signed-in user', $historyCount($controlValue) > 0);
$secretCases = [
    'a user' => [
        static function ($value) {
            return (new \FOG\Items\User())->set('name', $value)->set('password', 'Passw0rd!x')->set('type', 0);
        },
        'users',
    ],
    'an API token' => [
        static function ($value) {
            return (new \FOG\Items\APIToken())->set('userID', 1)->set('name', 'n' . bin2hex(random_bytes(3)))->set('hash', $value);
        },
        'apiTokens',
    ],
    'a FOS secret' => [
        static function ($value) {
            return (new \FOG\Items\FosSecret())->set('name', $value)->set('secretValue', 'sekrit');
        },
        'fosSecrets',
    ],
];
foreach ($secretCases as $label => $case) {
    list($build, $table) = $case;
    $first = $build($secret);
    $first->plainInsert();
    $saved = false;
    try {
        $saved = $first->save();
    } catch (\Throwable $e) {
        fwrite(STDERR, "setup for $label failed: " . get_class($e) . ' ' . $e->getMessage() . "\n");
    }
    $t->check("$label: the first create stored a row", false !== $saved && $count($table) >= 1);
    $rowsBefore = $dump($table);
    $histBefore = $historyCount($secret);
    $second = $build($secret);
    $second->plainInsert();
    $e2 = null;
    try {
        $second->save();
    } catch (\Throwable $e) {
        $e2 = $e;
    }
    $t->check("$label: the second create throws DuplicateKey", $e2 instanceof DuplicateKey);
    $dumpText = !($e2 instanceof DuplicateKey) ? '' : $e2->getMessage() . print_r($e2->columns(), true) . print_r($e2->fields(), true)
        . $e2->key() . $e2->table() . $e2->sentence() . $e2->getTraceAsString() . json_encode($e2->getTrace());
    $t->check("$label: the exception holds no entry value", false === strpos($dumpText, $secret));
    $t->check("$label: the table is unchanged", $rowsBefore === $dump($table));
    $t->check("$label: the duplicate adds no history row holding the entry value", $histBefore === $historyCount($secret));
}
$t->check('no log line holds the entry value', false === strpos($logText(), $secret));
// The same duplicate WITHOUT the quiet mode does log it: the check above can fail.
\FOG\Db\PDODB::$quietDuplicateKey = false;
$pdoDb = FogTestHarness::getStatic('FOGBase', 'DB');
$pdoDb->query('INSERT INTO `fosSecrets` (`fsName`, `fsValue`) VALUES (:n, :s)', [], [':n' => $secret, ':s' => 'x']);
// Only the log capture may satisfy this: it proves the check above can fail.
// The fault log hides the value itself (#4377).
$t->check('a duplicate outside the quiet mode still logs its fault (the log check can fail)', false !== strpos($logText(), "Duplicate entry '...'"));
$clearLogs();
// throwOnQueryError on: the quiet branch throws its own exception, never the
// server's, which holds the entry value. errorInfo stays on it for a caller.
\FOG\Db\PDODB::$quietDuplicateKey = true;
\FOG\Db\PDODB::$throwOnQueryError = true;
$pdoThrown = null;
try {
    $pdoDb->query('INSERT INTO `fosSecrets` (`fsName`, `fsValue`) VALUES (:n, :s)', [], [':n' => $secret, ':s' => 'x']);
} catch (\PDOException $e) {
    $pdoThrown = $e;
} finally {
    \FOG\Db\PDODB::$quietDuplicateKey = false;
    \FOG\Db\PDODB::$throwOnQueryError = false;
}
$t->check('throwOnQueryError: the quiet duplicate throws a PDOException', $pdoThrown instanceof \PDOException);
$t->check(
    'throwOnQueryError: its message is the fixed text, without the entry value',
    $pdoThrown && 'Duplicate key (1062)' === $pdoThrown->getMessage() && false === strpos($pdoThrown->getMessage(), $secret)
);
$t->check(
    'throwOnQueryError: it keeps errorInfo, code 1062',
    $pdoThrown && is_array($pdoThrown->errorInfo) && 1062 === (int)($pdoThrown->errorInfo[1] ?? 0)
);
// errorInfo[2] is the server's text, which holds the entry: not carried.
$t->check(
    'throwOnQueryError: its errorInfo holds no entry value',
    $pdoThrown && false === strpos(json_encode($pdoThrown->errorInfo), $secret)
);
// The same through a model create: a user, a token and a secret.
foreach ($secretCases as $label => $case) {
    list($build, $table) = $case;
    $rowsBefore = $dump($table);
    $histBefore = $historyCount($secret);
    $dupe = $build($secret);
    $dupe->plainInsert();
    \FOG\Db\PDODB::$throwOnQueryError = true;
    $outcome = null;
    try {
        $dupe->save();
    } catch (\Throwable $e) {
        $outcome = $e;
    } finally {
        \FOG\Db\PDODB::$throwOnQueryError = false;
    }
    $t->check(
        "throwOnQueryError, $label: the duplicate create writes nothing",
        $rowsBefore === $dump($table)
    );
    // Inside a transaction the duplicate is the same DuplicateKey (409), not
    // the generic failure (500 plus a history row naming the object).
    $t->check(
        "throwOnQueryError, $label: the duplicate create throws DuplicateKey",
        $outcome instanceof DuplicateKey
    );
    $t->check(
        "throwOnQueryError, $label: the thrown message holds no entry value",
        null === $outcome || false === strpos($outcome->getMessage(), $secret)
    );
    $t->check("throwOnQueryError, $label: the duplicate adds no history row holding the entry value", $histBefore === $historyCount($secret));
}

// Row 65: the upsert arm. Its UPDATE half meets a 1062 when it moves the
// matched row onto a value a third row holds: here an object that names an
// existing id it did not load, with another row's unique type. It used to
// log the statement (the entry value with it), write a failed-save history
// row and return false, which the router answered 500. It is now the same
// DuplicateKey as the other two arms, with and without a transaction.
$pdo->exec('DELETE FROM `imageTypes`');
// imageTypeValue is short, so a short value of its own, random per run.
$held = 'h' . bin2hex(random_bytes(4));
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeName`, `imageTypeValue`) VALUES ('Mover', 'u1'), ('Holder', '" . $held . "')");
$moverId = (int)$pdo->query("SELECT `imageTypeID` FROM `imageTypes` WHERE `imageTypeValue` = 'u1'")->fetchColumn();
foreach (['throwOnQueryError off' => false, 'throwOnQueryError on' => true] as $label => $inTx) {
    $rowsBefore = $dump('imageTypes');
    $histBefore = $historyCount($held);
    $mover = $modelOf('ImageType');
    $mover->set('id', $moverId)->set('name', 'Mover')->set('type', $held);
    $t->check("upsert arm, $label: the object was not loaded (the upsert arm)", false === $prop($mover, 'found'));
    $outcome = null;
    // PDODB::transaction() sets throwOnQueryError for its work, as section
    // 4 does by hand: the duplicate then arrives as a PDOException.
    \FOG\Db\PDODB::$throwOnQueryError = $inTx;
    try {
        $outcome = $mover->save();
    } catch (\Exception $e) {
        $outcome = $e;
    } finally {
        \FOG\Db\PDODB::$throwOnQueryError = false;
    }
    $t->check("upsert arm, $label: a duplicate throws DuplicateKey, not false", $outcome instanceof DuplicateKey);
    $t->check(
        "upsert arm, $label: it names the key and the model field",
        $outcome instanceof DuplicateKey && 'imageTypeValue' === $outcome->key() && ['type'] === $outcome->fields()
    );
    $t->check("upsert arm, $label: the thrown message holds no entry value", !$outcome instanceof \Exception || false === strpos($outcome->getMessage(), $held));
    $t->check("upsert arm, $label: both rows are byte-identical", $rowsBefore === $dump('imageTypes'));
    $t->check("upsert arm, $label: no history row holds the entry value", $histBefore === $historyCount($held));
}
$t->check('upsert arm: no log line holds the entry value', false === strpos($logText(), $held));
$t->check(
    'upsert arm: a fault line names the table and key, so an operator still sees it',
    false !== strpos($logText(), 'Duplicate key on table imageTypes (key imageTypeValue)')
);
// The arm itself is unchanged: the same object with a free value is saved.
$free = $modelOf('ImageType');
$free->set('id', $moverId)->set('name', 'Mover')->set('type', 'u3');
$t->check(
    'upsert arm: a free value still saves through the upsert',
    false !== $free->save()
    && 'u3' === $pdo->query('SELECT `imageTypeValue` FROM `imageTypes` WHERE `imageTypeID` = ' . $moverId)->fetchColumn()
);

// Row 65, built the way a relationship builds it: Task::getImage() is
// `get('image')`, an Image that FOGController::setQuery() filled from the
// joined row. It was never load()ed, so `found` is false and its save() is
// the upsert. Another image now holds the name it is renamed onto.
$pdo->exec('DELETE FROM `images`');
$imageIns = $pdo->prepare(
    'INSERT INTO `images` (`imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`) VALUES (?, ?, 1, 1, 1)'
);
$imageIns->execute(['rel-' . bin2hex(random_bytes(3)), '/images/a']);
$relId = (int)$pdo->lastInsertId();
$heldName = 'held-' . bin2hex(random_bytes(3));
$imageIns->execute([$heldName, '/images/b']);
$relRow = $pdo->query('SELECT * FROM `images` WHERE `imageID` = ' . $relId)->fetch(\PDO::FETCH_ASSOC);
$relImage = $modelOf('Image');
$relImage->setQuery($relRow);
$t->check('relationship image: built by setQuery, not loaded (the upsert arm)', false === $prop($relImage, 'found') && $relId === (int)$relImage->get('id'));
$relImage->set('name', $heldName);
$imagesBefore = $dump('images');
$relOutcome = null;
try {
    $relOutcome = $relImage->save();
} catch (\Exception $e) {
    $relOutcome = $e;
}
$t->check('relationship image: a name another image holds throws DuplicateKey, not false', $relOutcome instanceof DuplicateKey);
$t->check('relationship image: both rows are byte-identical', $imagesBefore === $dump('images'));
$t->check('throwOnQueryError: no log line holds the entry value', false === strpos($logText(), $secret));
$clearLogs();
@rmdir($logDir);

// 5. One case per unique key of every REST class. ----------------------------
// Values a model's own save() refuses the generated ones for. Fixed for both
// rows: the generated value is only needed on the columns that collide.
$certificates = [1 => certMake('One CA')['pem'], 2 => certMake('Two CA')['pem']];
$overrides = [
    'BundleItem' => ['type' => 'snapin', 'state' => ''],
    // A certificate is read from its bytes, so its sha256 collides only when
    // both rows have the same one (#4440).
    'Certificate' => ['der' => static function ($n, $keyColumns) use ($certificates) {
        return $certificates[in_array('certSha256', $keyColumns, true) ? 1 : $n];
    }],
    'GroupSoftwareAssociation' => ['state' => 'present'],
    // A model rule's source and mode are fixed values, and its other conditions
    // are a list, not text. The generated hardware model id of a host names no
    // model, and Host::save() refuses that (400).
    'HardwareModelRule' => ['source' => 'sysproduct', 'mode' => 'exact', 'conditions' => null],
    // The same for the site scope pin (#2959): a generated id names no scope.
    'Host' => ['hardwareModelID' => '', 'siteScopeID' => ''],
    // The firmware policy is one of four values (ADR 0057); a filler is a 400.
    // Shut down after deploy is on or off (#3584); a filler is a 400 too. The
    // network driver of iPXE (#4477) is the same.
    'HardwareModel' => ['firmwarePolicy' => '', 'shutdown' => 0, 'ipxeDriver' => 0],
    'Image' => ['engine' => 'partclone', 'wimCompress' => 'max', 'wimRecovery' => 0, 'wimFastStartupOff' => 0],
    'SoftwareAssociation' => ['state' => 'present'],
    'RegProfile' => ['mask' => 'pc-*', 'imageID' => ''],
    'Role' => ['allowednetworks' => ''],
    'RolePermission' => ['name' => 'host.view'],
    'Software' => ['backend' => 'winget'],
    // The replication address is an IP address or empty (ADR 0076); a filler is
    // a 400.
    'StorageNode' => ['replicationIP' => ''],
    'SyncPath' => ['deleteOnTarget' => 0],
];
// A unique key the model cannot reach: a column that is not one of its
// databaseFields, so no save of the model ever writes it. The list is pinned
// and only shrinks: a class cannot be added to make the ratchet pass.
$unreachable = ['Site.siteCatchAll' => 'siteCatchAll is not a Site field; the column is only NULL or 1 (a CHECK)'];
// A key the model's own save() checks first and refuses, before any INSERT.
// The REST create is then not a DuplicateKey but that refusal. Pinned too.
$guarded = [
    'Certificate.certSha256' => \InvalidArgumentException::class,
    'RegProfile.rpSlug' => \InvalidArgumentException::class,
    'SyncPath.spName' => \InvalidArgumentException::class,
    'SyncPath.spPath' => \InvalidArgumentException::class,
];
$restClasses = array_map('strtolower', (array)Route::$validClasses);
$columnsOf = $pdo->prepare(
    'SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE '
    . 'FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION'
);
$valueFor = static function ($col, $n) {
    $type = strtolower($col['DATA_TYPE']);
    if (in_array($type, ['tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'float', 'double'], true)) {
        return $n;
    }
    if (in_array($type, ['enum', 'set'], true)) {
        preg_match_all("/'([^']*)'/", $col['COLUMN_TYPE'], $m);

        return $m[1][min($n - 1, count($m[1]) - 1)];
    }
    if (in_array($type, ['datetime', 'timestamp'], true)) {
        return sprintf('2026-01-%02d 00:00:00', $n);
    }
    if ('date' === $type) {
        return sprintf('2026-01-%02d', $n);
    }
    if ('time' === $type) {
        return sprintf('%02d:00:00', $n);
    }
    $len = (int)$col['CHARACTER_MAXIMUM_LENGTH'];
    $text = 'v' . $n . 'x';
    if ($len > 0 && $len < strlen($text)) {
        $text = substr((string)$n . 'abcdefghij', 0, $len);
    }

    return $text;
};
$fqcnDir = dirname(__DIR__) . '/packages/web/src/Items';
$covered = [];
$failed = [];
$reached = [];
foreach (glob($fqcnDir . '/*.php') as $file) {
    $class = basename($file, '.php');
    $fqcn = '\\FOG\\Items\\' . $class;
    if (!class_exists($fqcn) || (new \ReflectionClass($fqcn))->isAbstract()
        || !is_subclass_of($fqcn, \FOG\Base\FOGController::class)
    ) {
        continue;
    }
    $probe = new $fqcn();
    $table = (string)$prop($probe, 'databaseTable');
    if (!isset($oracle[$table]) || !in_array(strtolower($class), $restClasses, true)) {
        continue;
    }
    $fields = (array)$prop($probe, 'databaseFields');
    $columnsOf->execute([$db, $table]);
    $colInfo = [];
    foreach ($columnsOf->fetchAll(\PDO::FETCH_ASSOC) as $c) {
        $colInfo[$c['COLUMN_NAME']] = $c;
    }
    foreach ($oracle[$table] as $index => $keyColumns) {
        $label = "$class.$index";
        $modelColumns = array_map('trim', array_values($fields));
        if ([] !== array_diff($keyColumns, $modelColumns)) {
            $reached[$label] = true;
            if (!isset($unreachable[$label])) {
                $failed[] = "$label (a key column the model cannot write, and no entry in \$unreachable)";
            }
            continue;
        }
        $pdo->exec('DELETE FROM `' . $table . '`');
        // SyncPath::save() compares its path with every image path and every
        // storage node's snapin path.
        if ('SyncPath' === $class) {
            $pdo->exec('DELETE FROM `images`');
            $pdo->exec('DELETE FROM `nfsGroupMembers`');
        }
        // An alias and a manufacturer name may not be the same text, so each
        // class starts with the other's table empty.
        if ('HardwareManufacturerAlias' === $class) {
            $pdo->exec('DELETE FROM `hardwareManufacturers`');
        }
        if ('HardwareManufacturer' === $class) {
            $pdo->exec('DELETE FROM `hardwareManufacturerAliases`');
        }
        $build = static function ($n) use ($modelOf, $class, $fields, $colInfo, $keyColumns, $valueFor, $overrides) {
            $obj = $modelOf($class);
            foreach ($fields as $field => $column) {
                $column = trim($column);
                if ('id' === $field || !isset($colInfo[$column])) {
                    continue;
                }
                $use = in_array($column, $keyColumns, true) ? 1 : $n;
                $value = array_key_exists($field, $overrides[$class] ?? [])
                    ? $overrides[$class][$field]
                    : $valueFor($colInfo[$column], $use);
                $obj->set($field, $value instanceof \Closure ? $value($n, $keyColumns) : $value);
            }

            return $obj->plainInsert();
        };
        $err = '';
        try {
            $one = $build(1);
            $ok = $one->save();
        } catch (\Throwable $e) {
            $ok = false;
            $err = get_class($e) . ': ' . $e->getMessage();
        }
        if (false === $ok) {
            $failed[] = "$label (setup: $err)";
            continue;
        }
        $rowsBefore = $dump($table);
        $n = $count($table);
        $caught = null;
        try {
            $build(2)->save();
        } catch (DuplicateKey $e) {
            $caught = $e;
        } catch (\Throwable $e) {
            if (isset($guarded[$label]) && $e instanceof $guarded[$label]) {
                $covered[] = $label;
                continue;
            }
            $failed[] = "$label (" . get_class($e) . ': ' . $e->getMessage() . ')';
            continue;
        }
        if (null === $caught) {
            $failed[] = "$label (no DuplicateKey; the second create wrote a row or replaced one)";
            continue;
        }
        $reported = $caught->columns();
        $inside = [] === array_diff($reported, $keyColumns) && [] !== $reported
            && isset($oracle[$table][$caught->key()])
            && $oracle[$table][$caught->key()] === $reported;
        if (!$inside) {
            $failed[] = "$label (the key '" . $caught->key() . "' and its columns are not the server's)";
            continue;
        }
        if ($rowsBefore !== $dump($table) || $n !== $count($table)) {
            $failed[] = "$label (the stored rows changed)";
            continue;
        }
        $covered[] = $label;
    }
}
$t->check(
    'every unique key of every REST class: DuplicateKey, the original rows unchanged (' . count($covered) . ' keys)',
    [] === $failed
);
foreach ($failed as $f) {
    fwrite(STDERR, "not covered: $f\n");
}
// The ratchet: a REST class with a non-PK unique key is covered, or named in
// $unreachable with its reason, and $unreachable holds nothing that is not
// real. A new REST class with a unique key fails above until it is covered.
$t->check(
    'the unreachable list holds only keys the model really cannot write',
    array_keys($unreachable) === array_keys($reached)
);
$t->check('at least 40 unique keys were exercised (the table list did not collapse)', count($covered) >= 40);

$t->finish();
