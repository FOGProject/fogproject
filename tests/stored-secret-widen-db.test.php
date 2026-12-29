<?php
/**
 * The sweep widens a plugin's narrow sealed column, drops its UNIQUE index,
 * then seals (#3156).
 *
 * A plugin never changes its own schema for sealing: a plugin release on an
 * older core would skip such a step and record it as done. So core's sweep
 * does it, through the same derivation it uses to find the sealed columns of
 * an installed plugin. This test installs a fixture plugin whose item class
 * names a sealed field. Its table holds a VARCHAR(255) column with a UNIQUE
 * index on it, as Pushbullet and Slack had:
 *
 *   - The sweep widens the column to TEXT NOT NULL with the empty default.
 *   - The sweep drops the UNIQUE index, and keeps the primary key.
 *   - The sweep then seals the plain value in that column.
 *   - A second sweep changes nothing.
 *   - A nullable narrow column stays nullable, and an unrelated UNIQUE
 *     index on another column stays.
 *   - A plugin that is not installed is not touched.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The rig makes the scratch database, named per run with getmypid(), and
 * drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=13306' php tests/stored-secret-widen-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Util\StoredSecret;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP stored secret widen DB: FOG_TEST_DSN not set\n";
    exit(0);
}

$work = (string)tempnam(sys_get_temp_dir(), 'fog-stored-widen-');
unlink($work);
$keyRoot = $work . '/pki';
$keyDir = $keyRoot . '/secrets';
$keyFile = $keyDir . '/stored.key';
$plugRoot = $work . '/plugins';
$itemDir = $plugRoot . '/widenfix/src/Items';
mkdir($keyDir, 0700, true);
mkdir($itemDir, 0755, true);
file_put_contents($keyFile, bin2hex(random_bytes(32)) . "\n");
define('FOG_PKI_DIR', $keyRoot);
define('FOG_PLUGIN_DIR', $plugRoot);
file_put_contents(
    $itemDir . '/Widenfix.php',
    "<?php\nnamespace FOG\\Plugins\\Widenfix\\Items;\n"
    . "class Widenfix extends \\FOG\\Base\\FOGController\n{\n"
    . "    protected \$databaseTable = 'widenfix';\n"
    . "    protected \$databaseFields = [\n"
    . "        'id' => 'wfID',\n"
    . "        'token' => 'wfToken',\n"
    . "        'note' => 'wfNote',\n"
    . "    ];\n"
    . "    protected \$sealedFields = ['token', 'note'];\n}\n"
);
// A second table whose widening fails: its sealed column is a foreign key.
file_put_contents(
    $itemDir . '/Widenblock.php',
    "<?php\nnamespace FOG\\Plugins\\Widenfix\\Items;\n"
    . "class Widenblock extends \\FOG\\Base\\FOGController\n{\n"
    . "    protected \$databaseTable = 'widenblock';\n"
    . "    protected \$databaseFields = ['id' => 'wbID', 'token' => 'wbToken'];\n"
    . "    protected \$sealedFields = ['token'];\n}\n"
);
register_shutdown_function(function () use ($work, $keyFile, $keyDir, $keyRoot, $itemDir, $plugRoot) {
    @unlink($itemDir . '/Widenblock.php');
    @unlink($keyFile);
    @rmdir($keyDir);
    @rmdir($keyRoot);
    @unlink($itemDir . '/Widenfix.php');
    @rmdir($itemDir);
    @rmdir(dirname($itemDir));
    @rmdir(dirname($itemDir, 2));
    @rmdir($plugRoot);
    @rmdir($work);
});

require __DIR__ . '/lib/node-report-rig.php';

$pdo = nodeReportRigOpen('stwiden');
$t = new FogChecks();
$cls = StoredSecret::class;

$raw = function (string $sql, array $args = []) use ($pdo) {
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $value = $st->fetchColumn();
    $st->closeCursor();
    return $value;
};
$meta = function (string $column) use ($raw) {
    return [
        strtolower((string)$raw(
            'SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'
            . " AND TABLE_NAME = 'widenfix' AND COLUMN_NAME = ?",
            [$column]
        )),
        (string)$raw(
            'SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'
            . " AND TABLE_NAME = 'widenfix' AND COLUMN_NAME = ?",
            [$column]
        ),
    ];
};
$uniques = function () use ($pdo) {
    $st = $pdo->query(
        'SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()'
        . " AND TABLE_NAME = 'widenfix' AND NON_UNIQUE = 0 ORDER BY INDEX_NAME"
    );
    $names = $st->fetchAll(\PDO::FETCH_COLUMN);
    $st->closeCursor();
    return $names;
};

$nonUnique = function () use ($pdo) {
    $st = $pdo->query(
        'SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()'
        . " AND TABLE_NAME = 'widenfix' AND NON_UNIQUE = 1 ORDER BY INDEX_NAME"
    );
    $names = $st->fetchAll(\PDO::FETCH_COLUMN);
    $st->closeCursor();
    return $names;
};
// Records every statement the sweep runs through it.
class WidenSpyPdo extends \PDO
{
    /** @var string[] */
    public $executed = [];

    #[\ReturnTypeWillChange]
    public function exec($statement)
    {
        $this->executed[] = (string)$statement;
        return parent::exec($statement);
    }
}
$spy = new WidenSpyPdo(
    preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN'))
    . ';dbname=' . $raw('SELECT DATABASE()') . ';charset=utf8',
    false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER'),
    false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS'),
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);

// Single UNIQUE on a sealed column, a composite UNIQUE that contains one, a
// UNIQUE on a column that is not sealed, and a non-unique index on a column
// that is not sealed.
$pdo->exec(
    'CREATE TABLE widenfix (wfID INT NOT NULL AUTO_INCREMENT, wfToken VARCHAR(255) NOT NULL,'
    . ' wfNote VARCHAR(100) NULL, wfOther VARCHAR(50) NOT NULL DEFAULT \'\','
    . ' PRIMARY KEY (wfID), UNIQUE KEY wfToken (wfToken), UNIQUE KEY wfOther (wfOther),'
    . ' UNIQUE KEY wfComposite (wfOther, wfNote), KEY k_other (wfOther))'
);
$pdo->exec("INSERT INTO widenfix (wfToken, wfNote, wfOther) VALUES ('tok-1', 'note-1', 'o1')");
// A table that cannot be widened: the sealed column is the child of a foreign
// key, and no server changes a foreign key column to TEXT (MySQL and MariaDB
// both refuse it). The UNIQUE index on it must stay, because the drop and the
// widen are one statement. A non-unique index on a TEXT column is not a
// portable way to fail: MariaDB accepts it.
$pdo->exec('CREATE TABLE widenparent (wpToken VARCHAR(255) NOT NULL, PRIMARY KEY (wpToken)) ENGINE=InnoDB');
$pdo->exec("INSERT INTO widenparent (wpToken) VALUES ('blocked-1')");
$pdo->exec(
    'CREATE TABLE widenblock (wbID INT NOT NULL AUTO_INCREMENT, wbToken VARCHAR(255) NOT NULL,'
    . ' PRIMARY KEY (wbID), UNIQUE KEY uq_tok (wbToken),'
    . ' FOREIGN KEY (wbToken) REFERENCES widenparent (wpToken)) ENGINE=InnoDB'
);
$pdo->exec("INSERT INTO widenblock (wbToken) VALUES ('blocked-1')");
$pdo->exec(
    "INSERT INTO plugins (pName, pDescription, pVersion, pInstalled, pLocation)"
    . " VALUES ('widenfix', 'x', '1', '1', " . $pdo->quote($plugRoot . '/widenfix') . ')'
);
StoredSecret::useCanary('');
FogTestHarness::setStatic($cls, 'opened', []);
FogTestHarness::setStatic($cls, 'usable', false);
FogTestHarness::setStatic($cls, 'logged', []);

$t->check('the fixture column starts as varchar', 'varchar' === $meta('wfToken')[0]);
$t->check('with a UNIQUE index on it', in_array('wfToken', $uniques(), true));

// Count the lines the sweep writes, per message. The fault log has no
// directory in this rig, so logFault() falls through to error_log().
$errorLog = (string)tempnam(sys_get_temp_dir(), 'fog-widen-errlog-');
$prevErrorLog = ini_set('error_log', $errorLog);
$n = StoredSecret::sweep($spy);
ini_set('error_log', (string)$prevErrorLog);
$logLines = array_count_values(array_map(function ($line) {
    return preg_replace('/^\[[^\]]*\]\s*/', '', $line);
}, (array)file($errorLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)));
@unlink($errorLog);

$t->check('the sweep widens the NOT NULL column to text', ['text', 'NO'] === $meta('wfToken'));
$t->check('and keeps a nullable column nullable', ['text', 'YES'] === $meta('wfNote'));
$t->check('the UNIQUE index on the sealed column is dropped', !in_array('wfToken', $uniques(), true));
$t->check(
    'a composite UNIQUE index that contains a sealed column is dropped',
    !in_array('wfComposite', $uniques(), true)
);
$t->check(
    'the primary key and a UNIQUE index on a column that is not sealed stay',
    ['PRIMARY', 'wfOther'] === $uniques()
);
$t->check('a non-unique index stays', ['k_other'] === $nonUnique());
$alters = array_values(array_filter($spy->executed, function ($sql) {
    return 0 === strpos($sql, 'ALTER TABLE `widenfix`');
}));
$t->check(
    'the drops and the widening are one ALTER statement',
    1 === count($alters)
    && 2 === substr_count($alters[0], 'DROP INDEX')
    && 2 === substr_count($alters[0], 'MODIFY')
);
// The table that cannot be widened.
$blockType = strtolower((string)$raw(
    'SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'
    . " AND TABLE_NAME = 'widenblock' AND COLUMN_NAME = 'wbToken'"
));
$blockStmt = $pdo->query(
    'SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()'
    . " AND TABLE_NAME = 'widenblock' AND NON_UNIQUE = 0 AND INDEX_NAME <> 'PRIMARY'"
);
$blockUniques = $blockStmt->fetchAll(\PDO::FETCH_COLUMN);
$blockStmt->closeCursor();
$t->check('a failed widening leaves the column as it was', 'varchar' === $blockType);
$t->check('and the UNIQUE index is still there (all or nothing)', ['uq_tok'] === $blockUniques);
$t->check(
    'and the failure does not stop the other tables',
    ['text', 'NO'] === $meta('wfToken')
);
$default = (string)$raw(
    "SELECT COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()"
    . " AND TABLE_NAME = 'widenfix' AND COLUMN_NAME = 'wfToken'"
);
$t->check('the widened column carries the empty default', in_array($default, ['', "''"], true));
$token = (string)$raw('SELECT wfToken FROM widenfix WHERE wfID = 1');
$t->check('the sweep then seals the value', StoredSecret::isSealed($token));
$t->check('and it opens to the plain value', 'tok-1' === StoredSecret::open($token));
$t->check(
    'the nullable column is sealed too',
    'note-1' === StoredSecret::open((string)$raw('SELECT wfNote FROM widenfix WHERE wfID = 1'))
);
$t->check('the sweep counts the plugin values', $n >= 2);
$logged = array_keys((array)FogTestHarness::getStatic($cls, 'logged'));
$t->check(
    'each widen and the index drop are marked as logged',
    in_array('widen-widenfix-wfToken', $logged, true)
    && in_array('widen-widenfix-wfNote', $logged, true)
    && in_array('unique-widenfix-wfToken', $logged, true)
    && in_array('unique-widenfix-wfComposite', $logged, true)
    && !in_array('widen-widenblock-wbToken', $logged, true)
);
// The keys above merge duplicates, so count the lines per message.
$widenCounts = [];
foreach ($logLines as $message => $count) {
    if (false !== strpos($message, 'was widened to TEXT')
        || false !== strpos($message, 'UNIQUE')
    ) {
        $widenCounts[$message] = $count;
    }
}
$t->check(
    'the sweep wrote widen and index lines (got ' . json_encode($logLines) . ')',
    count($widenCounts) >= 4
);
$t->check(
    'each widen and the index drop write exactly one line (got ' . json_encode($widenCounts) . ')',
    [] === array_diff(array_values($widenCounts), [1])
    && 1 === ($logLines['The column widenfix.wfToken was widened to TEXT for sealed values.'] ?? 0)
    && 1 === ($logLines['The column widenfix.wfNote was widened to TEXT for sealed values.'] ?? 0)
);

$before = (array)$pdo->query('SELECT wfToken, wfNote FROM widenfix')->fetch(\PDO::FETCH_NUM);
$mark = count($spy->executed);
$second = StoredSecret::sweep($spy);
$t->check(
    'a second sweep seals nothing and runs no ALTER on the widened table',
    0 === $second && [] === array_filter(array_slice($spy->executed, $mark), function ($sql) {
        return false !== strpos($sql, '`widenfix`');
    })
);
$after = (array)$pdo->query('SELECT wfToken, wfNote FROM widenfix')->fetch(\PDO::FETCH_NUM);
$t->check('and keeps every stored text', $before === $after);
$t->check('and the schema', ['text', 'NO'] === $meta('wfToken') && ['PRIMARY', 'wfOther'] === $uniques());

// A plugin that is not installed is left alone.
$pdo->exec("ALTER TABLE widenfix MODIFY wfToken VARCHAR(255) NOT NULL DEFAULT ''");
$pdo->exec("UPDATE plugins SET pInstalled = '0' WHERE pName = 'widenfix'");
StoredSecret::sweep($pdo);
$t->check('a plugin that is not installed is not widened', 'varchar' === $meta('wfToken')[0]);

$t->finish();
