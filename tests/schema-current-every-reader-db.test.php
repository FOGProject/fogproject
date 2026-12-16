<?php
/**
 * Every "is the schema current" reader gives the same answer (#2894).
 *
 * THE RISK. Since the positional steps froze at 570, "current" means two
 * things: vValue is at the cutoff, and every ID in schema-named.php is in the
 * schemaNamedSteps ledger. That answer is worked out in two languages, each
 * reading the steps file and the ledger on its own:
 *  - PHP: FOGBase::schemaIsCurrent(). The establish redirect, the SQL log
 *    gate, status/dbrunning.php, the updater's gate and the install token
 *    all call it (tests/schema-current-readers.test.php pins that), and
 *    Schema::namedStatus() is what the updater and the upgrade rehearsal
 *    report as pending.
 *  - The installer's shell: schemaNamedStepsDone(), schemaIndexedStepsDone()
 *    (asks before a deploy), verifySchemaDeploy() (proves one landed) and
 *    schemaStateInDB() (offerRevert() and bin/revertupdate.sh).
 * If one of them drifts, the web sends nobody to the updater while the
 * installer says a step is missing, or the other way round.
 *
 * WHAT THIS RUNS. One scratch database at vValue 570 and one steps file with
 * two named steps, read by both languages:
 *  - both IDs recorded: every reader says current;
 *  - either ID missing: every reader says not current, and the PHP status
 *    names that ID as pending;
 *  - schemaStateInDB() lists exactly the recorded IDs.
 * PHP reads vValue through DatabaseManager's own read. The shell runs the
 * real functions.sh, with $sqlclient pointed at tests/lib/mysql-cli-shim.php,
 * so it needs no mysql client.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/schema-current-every-reader-db.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP schema current on every reader: FOG_TEST_DSN not set\n";
    exit(0);
}

define('FOG_SCHEMA', 570);
require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('schema-current-every-reader-db');
$pdo = namedDbOpen();
$db = 'fog_named_' . getmypid();

use FOG\Base\FOGBase;
use FOG\Items\Schema;

$t = new FogChecks();

// The release: a web tree with 570 positional steps and two named steps.
// The shell reads both files; PHP reads the steps file.
$web = tempnam(sys_get_temp_dir(), 'everyreader');
unlink($web);
mkdir($web . '/commons', 0700, true);
file_put_contents(
    $web . '/commons/schema.php',
    "<?php\n" . str_repeat("\$this->schema[] = [];\n", FOG_SCHEMA)
);
file_put_contents($web . '/commons/schema-named.php', <<<'PHP'
<?php
return ['steps' => [
    [
        'id' => 'gh1-alpha',
        'run' => function (): array {
            return [];
        },
    ],
    [
        'id' => 'gh2-beta',
        'requires' => ['gh1-alpha'],
        'run' => function (): array {
            return [];
        },
    ],
]];
PHP
);
register_shutdown_function(static function () use ($web) {
    @unlink($web . '/commons/schema.php');
    @unlink($web . '/commons/schema-named.php');
    @rmdir($web . '/commons');
    @rmdir($web);
});
Schema::$namedFile = $web . '/commons/schema-named.php';

// The database: vValue at the cutoff, and an empty ledger.
$pdo->exec(
    'CREATE TABLE `schemaVersion` (`vID` int(11) NOT NULL AUTO_INCREMENT, '
    . '`vValue` int(11) NOT NULL, PRIMARY KEY (`vID`)) ENGINE=InnoDB'
);
$pdo->exec('INSERT INTO `schemaVersion` (`vID`, `vValue`) VALUES (1, ' . FOG_SCHEMA . ')');
$pdo->exec(Schema::NAMED_LEDGER_DDL);

$getVersion = new \ReflectionMethod('FOG\\Db\\DatabaseManager', '_getVersion');
if (PHP_VERSION_ID < 80100) {
    $getVersion->setAccessible(true);
}

/**
 * Ask every reader. True means "current".
 *
 * @return array label => bool, plus 'state' => schemaStateInDB()'s word.
 */
$ask = static function () use ($getVersion, $web, $db): array {
    // vValue as a request reads it, then the answer fresh.
    $getVersion->invoke(null);
    $status = Schema::namedStatus();
    $out = [
        'PHP FOGBase::schemaIsCurrent()' => FOGBase::schemaIsCurrent(true),
        'PHP FOGBase::schemaNeedsDeploy()' => !FOGBase::schemaNeedsDeploy(),
        'PHP Schema::namedStatus()' => [] === $status['pending'] && null === $status['error'],
    ];

    $script = <<<'SH'
. "$FUNCS" >/dev/null 2>&1
webdirdest=$WEB
sqlclient="$PHPBIN $SHIM"
sqloptionsuser="-s --user=test"
DB_password=unused
DB_name=$DBNAME
DB_external=no
exitFail=1
schemaNamedStepsDone; echo "shell schemaNamedStepsDone()=$?"
schemaIndexedStepsDone; echo "shell schemaIndexedStepsDone()=$?"
verifySchemaDeploy >/dev/null; echo "shell verifySchemaDeploy()=$?"
echo "state=$(schemaStateInDB)"
SH;
    $env = [
        'FUNCS' => dirname(__DIR__) . '/lib/common/functions.sh',
        'WEB' => $web,
        'PHPBIN' => PHP_BINARY,
        'SHIM' => __DIR__ . '/lib/mysql-cli-shim.php',
        'DBNAME' => $db,
    ];
    $prefix = '';
    foreach ($env as $k => $v) {
        $prefix .= $k . '=' . escapeshellarg($v) . ' ';
    }
    $lines = [];
    exec($prefix . 'bash -c ' . escapeshellarg($script) . ' </dev/null 2>/dev/null', $lines);
    foreach ($lines as $line) {
        if (!preg_match('/^(.+?)=(.*)$/', $line, $m)) {
            continue;
        }
        $out[$m[1]] = 'state' === $m[1] ? $m[2] : '0' === $m[2];
    }
    return $out;
};
$labels = [
    'PHP FOGBase::schemaIsCurrent()',
    'PHP FOGBase::schemaNeedsDeploy()',
    'PHP Schema::namedStatus()',
    'shell schemaNamedStepsDone()',
    'shell schemaIndexedStepsDone()',
    'shell verifySchemaDeploy()',
];

// Every named step recorded, at the cutoff.
$pdo->exec("INSERT INTO `schemaNamedSteps` (`snsID`) VALUES ('gh1-alpha'), ('gh2-beta')");
$got = $ask();
foreach ($labels as $label) {
    $t->check("every step recorded: $label says current", true === ($got[$label] ?? null));
}
$t->check(
    'every step recorded: schemaStateInDB() is 570+gh1-alpha,gh2-beta',
    '570+gh1-alpha,gh2-beta' === ($got['state'] ?? null)
);

// One named step missing, each in turn.
foreach (['gh1-alpha' => 'gh2-beta', 'gh2-beta' => 'gh1-alpha'] as $missing => $kept) {
    $pdo->exec("DELETE FROM `schemaNamedSteps` WHERE `snsID` = '$missing'");
    $got = $ask();
    foreach ($labels as $label) {
        $t->check("$missing missing: $label says not current", false === ($got[$label] ?? null));
    }
    $t->check(
        "$missing missing: PHP names it pending",
        [$missing] === Schema::namedStatus()['pending']
    );
    $t->check(
        "$missing missing: schemaStateInDB() is 570+$kept",
        "570+$kept" === ($got['state'] ?? null)
    );
    $pdo->exec("INSERT INTO `schemaNamedSteps` (`snsID`) VALUES ('$missing')");
}

Schema::$namedFile = null;
$t->finish();
