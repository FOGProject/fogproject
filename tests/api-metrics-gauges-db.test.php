<?php
/**
 * Every gauge of the metrics counts the right rows, cheaply (ADR 0067).
 *
 * On a real scratch database with known rows, beside many rows that must not
 * count: finished tasks, a multicast child, a dual-boot host, an old limiter
 * window, a paused endpoint, a node that answers free: 0 with an error. It
 * checks:
 *
 * - each value, and the agent windows in both storage zones;
 * - that every query uses an index, except the two that read a table of a few
 *   rows whole (nodes, webhook endpoints);
 * - the number of queries of a cold and of a kept scrape, which it prints;
 * - the time limit of a query, which is put back after;
 * - a family that fails or starts too late, which is left out;
 * - the cache: its times, its file, and a planted link;
 * - two scrapes at once, and the deadline that holds the wait as well.
 *
 * FOG_TEST_SERIAL: it asserts the wall-clock time of a scrape.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-metrics-gauges-db.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api metrics gauges db: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Router\Metrics;
use FOG\Router\MetricsCache;
use FOG\Router\MetricsCounts;
use FOG\Router\RateLimit;

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/directory-db-connect.php';
require_once __DIR__ . '/lib/prometheus-parser.php';

/**
 * Keeps each statement that runs, with its values, for EXPLAIN.
 */
class MetricsStatement extends \PDOStatement
{
    /** @var array Each [sql, values]. */
    private static $ran = [];

    /**
     * What ran since the last call.
     *
     * @return array
     */
    public static function take()
    {
        $ran = self::$ran;
        self::$ran = [];

        return $ran;
    }

    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        self::$ran[] = [$this->queryString, (array)$params];

        return parent::execute($params);
    }
}

define('FOG_VERSION', '1.9.0-gauges');
FogTestHarness::boot('api-metrics-gauges-db');
$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
putenv('FOG_DIRECTORY_TEST_DB=' . $db);
$app = directoryTestPdo();
$app->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
// As in production: a query that leaves a row unread breaks the next one.
$app->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
$app->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [MetricsStatement::class]);
directoryTestBindPdodb($app);

/**
 * Inserts rows.
 *
 * @param \PDO   $pdo     The connection.
 * @param string $table   The table.
 * @param string $columns The columns, with commas.
 * @param array  $rows    The rows.
 *
 * @return void
 */
function metricsInsert(\PDO $pdo, $table, $columns, array $rows)
{
    $marks = implode(', ', array_fill(0, substr_count($columns, ',') + 1, '?'));
    $statement = $pdo->prepare("INSERT INTO `$table` ($columns) VALUES ($marks)");
    $pdo->beginTransaction();
    foreach ($rows as $row) {
        $statement->execute($row);
    }
    $pdo->commit();
}

// ---- the rows. Many old ones first, as on a real server: without them the
// server reads a small table whole and EXPLAIN proves nothing.
$tasks = array_merge(
    array_fill(0, 2000, [4, 1]),
    [[1, 1], [1, 1], [1, 2], [2, 8], [3, 1], [1, 99], [5, 1], [6, 1], [7, 1]]
);
metricsInsert($pdo, 'tasks', '`taskStateID`, `taskTypeID`', $tasks);
$sessions = array_fill(0, 1000, [4, 1, null, null]);
// Two sessions that a person started, and one of them split to two sites.
$sessions[] = [1, 1, null, null];
$sessions[] = [3, 1, null, null];
$sessions[] = [3, 1, 1001, 1];
$sessions[] = [1, 1, 1001, 2];
metricsInsert($pdo, 'multicastSessions', '`msState`, `msNFSGroupID`, `msParentID`, `msNodeID`', $sessions);
$deliveries = [];
for ($i = 1; $i <= 1000; $i++) {
    $deliveries[] = [$i, 1, 'delivered'];
}
foreach (['pending', 'pending', 'pending', 'dead', 'dead'] as $state) {
    $deliveries[] = [$i++, 1, $state];
}
metricsInsert($pdo, 'webhookDeliveries', '`wdlEventID`, `wdlEndpointID`, `wdlState`', $deliveries);
metricsInsert(
    $pdo,
    'webhookEndpoints',
    '`wepOwnerID`, `wepURL`, `wepEvents`, `wepSecretEnc`, `wepPaused`',
    [[1, 'https://canary.test', '', '', 1], [1, 'x', '', '', 0], [1, 'x', '', '', 1]]
);
$pdo->exec("INSERT INTO `schemaNamedSteps` (`snsID`) VALUES ('one'), ('two')");

// The limiter: the same sums in this window and in the next one, so a minute
// that ends during the test changes nothing. Then rows that must not count.
$now = time();
$buckets = [];
foreach ([0, 1] as $next) {
    $minute = $now - $now % 60 + $next * 60;
    $window = $now - $now % 300 + $next * 300;
    $buckets[] = ["p:over$next", $minute, 1205];
    $buckets[] = ["p:at$next", $minute, 1200];
    $buckets[] = ["p:under$next", $minute, 3];
    $buckets[] = ["i:192.0.2.77$next", $minute, 307];
    $buckets[] = ["i:under$next", $minute, 1];
    $buckets[] = ["f:192.0.2.77:a$next", $window, 4];
    $buckets[] = ["f:192.0.2.77:b$next", $window, 21];
    $buckets[] = ["a:192.0.2.77:$next", $minute, 9999];
}
$buckets[] = ['p:old', $now - $now % 60 - 60, 5000];
$buckets[] = ['f:old', $now - $now % 300 - 300, 50];
for ($i = 0; $i < 1000; $i++) {
    $buckets[] = ["a:$i", $now - 1800, 1];
}
metricsInsert($pdo, 'apiRateLimits', '`rlKey`, `rlWindow`, `rlCount`', $buckets);

metricsInsert(
    $pdo,
    'nfsGroupMembers',
    '`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmHostname`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmSshPort`, `ngmIsEnabled`, `ngmIsExternal`',
    [
        [1, 'canarynode1', 1, 'canary1.test', '/images/', '', '', 0, '1', 0],
        [2, 'canarynode2', 1, 'canary2.test', '/images', '', '', 2222, '1', 0],
        [3, 'canarynode3', 1, 'canary3.test', '/', '', '', 0, '1', 0],
        [4, 'canarynode4', 2, 'canary4.test', '/images', '', '', 0, '1', 0],
        [5, 'canarynode5', 2, 'canary5.test', '/images', '', '', 0, '0', 0],
        [6, 'canarynode6', 2, 'canary6.test', '/images', '', '', 0, '1', 1],
        [7, 'canarynode7', 3, 'canary7.test', '/images', '', '', 0, '1', 0],
    ]
);
$asked = [];
MetricsCounts::$ask = static function (array $nodes, $seconds) use (&$asked) {
    $asked[] = [$nodes, $seconds];

    return [
        1 => ['up' => true, 'free' => 500],
        2 => ['up' => true, 'free' => 300],
        // It answered free: 0 with an error, which NodeProbe reads as null
        // (tests/node-probe.test.php).
        3 => ['up' => true, 'free' => null],
        4 => ['up' => false, 'free' => null],
        6 => ['up' => true, 'free' => null],
        7 => ['up' => true, 'free' => 0]
    ];
};

/**
 * The agents, with the check-ins written as Agent\Seat writes them: in the
 * zone of the storage.
 *
 * @param \PDO   $pdo  The connection.
 * @param string $zone That zone.
 *
 * @return void
 */
function metricsAgents(\PDO $pdo, $zone)
{
    $pdo->exec('DELETE FROM `hostAgents`');
    $at = static function ($minutes) use ($zone) {
        return (new \DateTime("-$minutes minutes", new \DateTimeZone($zone)))->format('Y-m-d H:i:s');
    };
    $rows = [
        // One host with two systems, both seen now: one host.
        [1, 'windows', 'a', $at(1)], [1, 'linux', 'b', $at(2)],
        // Seen in two windows by two systems: one host in each.
        [2, 'windows', 'c', $at(3)], [2, 'linux', 'd', $at(30)],
        [3, 'linux', 'e', $at(30)],
        [4, 'linux', 'f', $at(300)],
        [5, 'linux', 'g', $at(2000)],
        [6, 'linux', 'h', null],
    ];
    for ($i = 10; $i < 2010; $i++) {
        $rows[] = [$i, 'linux', "x$i", $at(20000 + $i)];
    }
    metricsInsert($pdo, 'hostAgents', '`haHostID`, `haOS`, `haFingerprint`, `haCheckin`', $rows);
}

/**
 * Samples as "label=value,... => value" lines.
 *
 * @param array|null $samples The samples of one family.
 *
 * @return array
 */
function metricsFlat($samples)
{
    $out = [];
    foreach ((array)$samples as list($labels, $value)) {
        $out[implode(',', $labels)] = $value;
    }
    ksort($out);

    return $out;
}

// ---- every value. The storage zone is that of the server first, as on an
// install from before the UTC boundary, then UTC.
FogTestHarness::setStatic('FOGBase', 'TimeZone', 'Pacific/Kiritimati');
metricsAgents($pdo, 'Pacific/Kiritimati');
$pdo->query('ANALYZE TABLE `tasks`, `multicastSessions`, `hostAgents`, `webhookDeliveries`, `apiRateLimits`')->fetchAll();
$questions = static function () use ($app) {
    return (int)$app->query("SHOW SESSION STATUS LIKE 'Questions'")->fetchAll(\PDO::FETCH_ASSOC)[0]['Value'];
};
/** Makes a kept result as old as $seconds. */
$age = static function ($path, $seconds) {
    $data = json_decode((string)file_get_contents($path), true);
    $data['at'] = microtime(true) - $seconds;
    file_put_contents($path, json_encode($data));
};
// The names of the hooks are registered on their first use on a server, and the
// storage zone is read once per request. Neither is a cost of the metrics.
\FOG\Items\MulticastSession::activeStates();
\FOG\Base\FOGBase::storageNow();
FogTestHarness::holdStorageEpochRead();
MetricsStatement::take();
$before = $questions();
$samples = Metrics::collect();
$cold = $questions() - $before - 1;
$ran = MetricsStatement::take();
$want = [
    'fog_tasks_active' => [
        'queued,deploy' => 2, 'queued,capture' => 1, 'checked_in,multicast' => 1,
        'in_progress,deploy' => 1, 'queued,custom_99' => 1
    ],
    'fog_multicast_sessions_active' => ['' => 2],
    'fog_storage_nodes' => ['up' => 5, 'down' => 1, 'disabled' => 1],
    // The least of the group. Group 2 has no report, so it has no sample.
    'fog_storage_group_free_bytes' => [1 => 300, 3 => 0],
    'fog_agents_checked_in' => [5 => 2, 60 => 3, 1440 => 4],
    'fog_webhook_deliveries' => ['pending' => 3, 'dead' => 2],
    'fog_webhook_endpoints_paused' => ['' => 2],
    // 5 over 1200, and 7 over 300.
    'fog_api_rate_limited_requests' => ['' => 12],
    'fog_api_failed_sign_ins' => ['' => 25],
    // 1 when this PHP has APCu on, with apc.enable_cli=1.
    'fog_http_metrics_available' => ['' => function_exists('apcu_enabled') && apcu_enabled() ? 1 : 0],
];
foreach ($want as $family => $values) {
    ksort($values);
    $got = metricsFlat($samples[$family] ?? null);
    $t->check("$family is " . json_encode($values) . ' (got ' . json_encode($got) . ')', $values === $got);
}
$t->check('fog_build_info counts the named steps', 2 === ($samples['fog_build_info'][0][0]['schema_steps'] ?? null));
$success = metricsFlat($samples['fog_scrape_family_success']);
$t->check(
    'each of the ' . count($success) . ' families is a success',
    [] === array_diff_key($want + ['fog_build_info' => 1], $success) && [1] === array_values(array_unique($success))
);
$t->check('the enabled nodes were asked, once, with one deadline', 1 === count($asked) && 3 === $asked[0][1]
    && [1, 2, 3, 4, 6, 7] === array_keys($asked[0][0]));
$t->check(
    'a node is asked for its path without the last slash, at its own SSH port or the default',
    ['address' => 'canary1.test', 'path' => '/images', 'sshPort' => 22, 'external' => false] === $asked[0][0][1]
    && 2222 === $asked[0][0][2]['sshPort'] && '/' === $asked[0][0][3]['path'] && true === $asked[0][0][6]['external']
);

// UTC storage. Only the agents have a stored time.
$pdo->exec("INSERT INTO `storageEpoch` (`seBoundary`, `seZone`, `seDbZone`, `seSchema`) VALUES ('2020-01-01 00:00:00', 'Pacific/Kiritimati', '', 396)");
FogTestHarness::setStatic('FOG\\Base\\StorageEpoch', '_row', false);
// The read before found no row, and the next one waits (#4535).
FogTestHarness::setStatic('FOGBase', '_nextRead', []);
$count = static function ($family) {
    return metricsFlat(Metrics::count(8)[$family] ?? null);
};
$t->check('after the UTC boundary, a check-in in the old zone is not one of now', [5 => 2, 60 => 3, 1440 => 4] !== $count('fog_agents_checked_in'));
metricsAgents($pdo, 'UTC');
$got = $count('fog_agents_checked_in');
$t->check('after the UTC boundary, the agents count in UTC (got ' . json_encode($got) . ')', [5 => 2, 60 => 3, 1440 => 4] === $got);

// ---- the cost.
$tables = [];
foreach ($ran as list($sql, $values)) {
    if (!preg_match('/^SELECT .* FROM `(\w+)`/s', $sql, $m) || 'globalSettings' === $m[1]) {
        continue;
    }
    foreach ($values as $name => $value) {
        $sql = preg_replace('/:' . ltrim((string)$name, ':') . '\b/', $pdo->quote((string)$value), $sql);
    }
    $plan = $pdo->query('EXPLAIN ' . $sql)->fetchAll(\PDO::FETCH_ASSOC)[0];
    $tables[] = $m[1];
    $keyless = in_array($m[1], ['nfsGroupMembers', 'schemaNamedSteps', 'webhookEndpoints'], true);
    echo sprintf("explain %-18s %-6s key=%s rows=%s\n", $m[1], $plan['type'], $plan['key'] ?? 'none', $plan['rows']);
    $t->check(
        "the query on {$m[1]} " . ($keyless ? 'may read a small table whole' : 'uses an index and not the whole table') . " ({$plan['type']}, " . ($plan['key'] ?? 'none') . ", {$plan['rows']} rows)",
        $keyless || (null !== $plan['key'] && 'ALL' !== $plan['type'])
    );
    if ('hostAgents' === $m[1]) {
        $t->check('...the new index', 'idx_haCheckin' === $plan['key']);
    }
}
sort($tables);
$t->check(
    'one query for each family, and one for both node families: ' . implode(' ', $tables),
    [
        'apiRateLimits', 'apiRateLimits', 'hostAgents', 'multicastSessions', 'nfsGroupMembers', 'schemaNamedSteps',
        'tasks', 'webhookDeliveries', 'webhookEndpoints'
    ] === $tables
);
// The checks above can take longer than the 5 seconds.
$age(MetricsCache::file('scrape'), 0);
$before = $questions();
$again = Metrics::collect();
$kept = $questions() - $before - 1;
echo "queries per scrape: $cold cold, $kept kept (nodes are asked with a stub: a real one adds one key read per node)\n";
$t->check('a kept scrape runs no query', 0 === $kept);
$t->check('...and has the same samples', $samples === $again);
$pdo->exec('UPDATE `webhookEndpoints` SET `wepPaused` = 0');
$age(MetricsCache::file('scrape'), 0);
$t->check('...even after a change', $again === Metrics::collect());

// ---- the kept file.
$file = MetricsCache::file('scrape');
$nodes = MetricsCache::file('nodes');
$t->check('the files are of this user only', 0600 === (fileperms($file) & 0777) && 0600 === (fileperms($nodes) & 0777));
$text = Metrics::render($samples) . file_get_contents($file) . file_get_contents($nodes);
$t->check('no node name and no address is in the text or in a file', false === stripos($text, 'canary') && false === strpos($text, '192.0.2.77'));
$paused =static function (array $samples) {
    return $samples['fog_webhook_endpoints_paused'][0][1];
};
$age($file, 5);
$t->check('a result of 5 seconds ago is counted again', 0 === $paused(Metrics::collect()));
$t->check('...but the nodes are not asked again', 1 === count($asked));
$age($file, 5);
$age($nodes, 60);
Metrics::collect();
$t->check('the nodes are asked again after 60 seconds', 2 === count($asked));
$pdo->exec('UPDATE `webhookEndpoints` SET `wepPaused` = 1');
$age($file, -100);
$t->check('a result from the future is not used', 3 === $paused(Metrics::collect()));
// A planted link, with a value that would be accepted from a real file.
$planted = dirname($file) . '/planted';
file_put_contents($planted, json_encode(['at' => microtime(true), 'value' => ['planted' => []]]));
unlink($file);
symlink($planted, $file);
$got = Metrics::collect();
$t->check('a link is not read', !isset($got['planted']) && 3 === $paused($got));
$t->check('...and it is replaced, not followed', !is_link($file) && false !== strpos((string)file_get_contents($planted), 'planted'));
unlink($file);
unlink($file . '.lock');
symlink(dirname($file) . '/not-there', $file . '.lock');
$t->check('a lock that is a link is not followed, and the count still runs', 3 === $paused(Metrics::collect()) && !file_exists(dirname($file) . '/not-there'));
unlink($file . '.lock');
posix_mkfifo($file . '.fifo', 0600);
rename($file . '.fifo', $file);
$t->check('a FIFO does not block the scrape', 3 === $paused(Metrics::collect()));
@unlink($file);
// Another process is counting: this one gives up the wait and counts.
$busy = MetricsCache::file('busy');
$holder = fopen($busy . '.lock', 'xb');
flock($holder, LOCK_EX);
$t->check('a held lock does not stop a count', [1] === MetricsCache::remember('busy', 5, 0.05, static function () {
    return [1];
}));
unlink($busy);
// A planted link to a file that is locked would make each scrape wait.
symlink($busy . '.lock', MetricsCache::file('linked') . '.lock');
$start = hrtime(true);
MetricsCache::remember('linked', 5, 30, static function () {
    return [1];
});
$t->check('a lock that is a link is not waited for', hrtime(true) - $start < 15e9);
fclose($holder);
// Two processes ask at once: the second waits, and reads what the first
// counted. The first says when it has the lock.
$code = 'require ' . var_export(__DIR__ . '/lib/fog-test-harness.php', true) . ';'
    . 'define("FOG_CACHE_DIR", ' . var_export(FOG_CACHE_DIR, true) . ');'
    . 'define("DATABASE_NAME", ' . var_export($db, true) . ');'
    . 'FogTestHarness::boot("metrics-first"); (new FogChecks())->check("x", true);'
    . 'FOG\Router\MetricsCache::remember("busy", 60, 0, function () {'
    . 'echo "counting\n"; usleep(300000); return ["first"]; }); exit(0);';
$pipes = [];
$first = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $pipes);
while (false !== ($line = fgets($pipes[1])) && "counting\n" !== $line);
$t->check('a scrape that waits for another one uses its result', ['first'] === MetricsCache::remember('busy', 60, 20, static function () {
    return ['second'];
}));
stream_get_contents($pipes[1]);
proc_close($first);
// Another user has its own file, and a folder in the place of the file
// refuses the write, as the file of another user in a sticky folder does.
$t->check('the file name has the user', 1 === preg_match('/^metrics\.[0-9a-f]{32}\.' . posix_geteuid() . '\.scrape\.json$/D', basename($file)));
$log = (string)tempnam(sys_get_temp_dir(), 'gauges');
$oldLog = ini_set('error_log', $log);
mkdir(MetricsCache::file('refused'));
$got = MetricsCache::remember('refused', 5, 0, static function () {
    return ['secret'];
});
ini_set('error_log', (string)$oldLog);
$lines = array_values(array_filter(explode("\n", (string)file_get_contents($log))));
unlink($log);
$t->check('a write that fails: the scrape still answers', ['secret'] === $got);
$t->check(
    '...and one log line names the file and not the content: ' . implode(' / ', $lines),
    1 === count($lines) && false !== strpos($lines[0], MetricsCache::file('refused')) && false === strpos($lines[0], 'secret')
);
$t->check('...and no temporary file stays', [] === glob(MetricsCache::file('refused') . '.*[0-9a-f]'));

// ---- two scrapes and a node that hangs.
$t->check(
    'the nodes are counted last, and the success list keeps the order of the text',
    ['fog_storage_nodes', 'fog_storage_group_free_bytes'] === array_slice(array_keys(MetricsCounts::families(0)), -2)
    && array_keys(array_intersect_key(Metrics::FAMILIES, MetricsCounts::families(0)))
    === array_column(array_column(Metrics::count(8)['fog_scrape_family_success'], 0), 'family')
);
// Read by reflection: phpstan refuses to compare two constants.
$t->check(
    'a scrape waits longer for another one than the nodes may take',
    (new \ReflectionClassConstant(Metrics::class, 'WAIT'))->getValue()
    > (new \ReflectionClassConstant(MetricsCounts::class, 'NODE_SECONDS'))->getValue()
);
// The first one still asks the nodes when the wait of the second is over.
@unlink($file);
@unlink($nodes);
$holder = fopen($nodes . '.lock', 'cb');
flock($holder, LOCK_EX);
$before = count($asked);
$got = Metrics::count(8);
$failed = array_keys(metricsFlat($got['fog_scrape_family_success']), 0, true);
fclose($holder);
$t->check(
    'while another scrape asks the nodes, they are not asked again, and only their families fail (' . implode(', ', $failed) . ')',
    $before === count($asked) && ['fog_storage_group_free_bytes', 'fog_storage_nodes'] === $failed
);

// ---- the limits of a scrape.
$maria = false !== stripos((string)$app->getAttribute(\PDO::ATTR_SERVER_VERSION), 'mariadb');
$variable = $maria ? 'max_statement_time' : 'max_execution_time';
$limit = static function () use ($app, $variable) {
    return (float)$app->query("SELECT @@SESSION.`$variable`")->fetchAll(\PDO::FETCH_COLUMN)[0];
};
$app->exec("SET SESSION `$variable` = 7");
$inside = MetricsCounts::limited(static function (callable $set) use ($limit) {
    $seen = [];
    foreach ([8, 0.5, 0] as $left) {
        $set($left);
        $seen[] = $limit();
    }

    return $seen;
});
$t->check(
    "a query has 2 seconds, or the time left, and never no limit ($variable was " . implode(', ', $inside) . ')',
    ($maria ? [2.0, 0.5, 0.001] : [2000.0, 500.0, 1.0]) === $inside
);
$t->check('the old limit is put back', 7.0 === $limit());
try {
    MetricsCounts::limited(static function () {
        throw new \LogicException('x');
    });
} catch (\LogicException $e) {
    $t->check('...after an error as well', 7.0 === $limit());
}
@unlink($nodes);
$before = count($asked);
// The family alone, so that no other query uses up the time.
MetricsCounts::families(hrtime(true) / 1e9 + 2.9)['fog_storage_nodes']();
$t->check(
    'the nodes get the time left (got ' . json_encode(end($asked)[1]) . ')',
    $before + 1 === count($asked) && end($asked)[1] <= 2.9 && end($asked)[1] >= MetricsCounts::MIN_NODE_SECONDS
);
@unlink($nodes);
$error = '';
try {
    MetricsCounts::families(hrtime(true) / 1e9 + 0.9)['fog_storage_nodes']();
} catch (\RuntimeException $e) {
    $error = $e->getMessage();
}
$t->check(
    "with less than a second left the nodes are not asked, and the family fails ($error)",
    $before + 1 === count($asked) && 'too little time left to ask the nodes' === $error
);
// The same two limits through a whole scrape. A slow machine may have no time
// left for the nodes, so the check is on each request that was made.
@unlink($nodes);
$before = count($asked);
$got = Metrics::count(2);
$given = array_column(array_slice($asked, $before), 1);
$t->check(
    'a scrape hands its deadline to the nodes (gave ' . json_encode($given) . ')',
    [] === array_filter($given, static function ($seconds) {
        return $seconds > 2;
    })
    && ([] !== $given || !isset($got['fog_storage_nodes']))
);
@unlink($nodes);
$before = count($asked);
$got = Metrics::count(0.9);
$t->check(
    'a scrape with less than a second does not ask the nodes, and leaves their families out',
    $before === count($asked) && !isset($got['fog_storage_nodes']) && !isset($got['fog_storage_group_free_bytes'])
);
// Another scrape has the lock and does not end.
@unlink($file);
$holder = fopen($file . '.lock', 'cb');
flock($holder, LOCK_EX);
$start = hrtime(true);
$got = Metrics::collect();
$took = (hrtime(true) - $start) / 1e9;
fclose($holder);
$t->check(
    sprintf('a scrape waits for another one before it counts (took %.1f s)', $took),
    $took >= Metrics::WAIT - 0.1 && isset($got['fog_build_info'])
);
// The worst case: the wait for another scrape, then every query hangs.
@unlink($file);
$holder = fopen($file . '.lock', 'cb');
flock($holder, LOCK_EX);
$pdo->exec(
    'LOCK TABLES `tasks` WRITE, `multicastSessions` WRITE, `hostAgents` WRITE, `webhookDeliveries` WRITE, '
    . '`webhookEndpoints` WRITE, `apiRateLimits` WRITE, `nfsGroupMembers` WRITE'
);
$start = hrtime(true);
$got = Metrics::collect();
$took = (hrtime(true) - $start) / 1e9;
$pdo->exec('UNLOCK TABLES');
fclose($holder);
$t->check(sprintf('the wait and the queries share the 8 seconds (took %.1f s)', $took), $took > 4 && $took < 10);
$t->check('...and what was counted is sent', isset($got['fog_build_info']) && !isset($got['fog_tasks_active']));
@unlink($file);
$late = Metrics::count(0.2);
$success = metricsFlat($late['fog_scrape_family_success']);
$t->check(
    'after the deadline, or just before it, no family starts: each is left out, and its success is 0',
    ['fog_scrape_family_success'] === array_keys($late) && 0 === array_sum($success) && 10 === count($success)
);
// One broken family at a time: the others stay.
foreach (
    [
        'tasks' => ['fog_tasks_active'],
        'multicastSessions' => ['fog_multicast_sessions_active'],
        'hostAgents' => ['fog_agents_checked_in'],
        'webhookDeliveries' => ['fog_webhook_deliveries'],
        'webhookEndpoints' => ['fog_webhook_endpoints_paused'],
        'apiRateLimits' => ['fog_api_failed_sign_ins', 'fog_api_rate_limited_requests'],
        'nfsGroupMembers' => ['fog_storage_group_free_bytes', 'fog_storage_nodes'],
    ] as $table => $families
) {
    @unlink($nodes);
    $pdo->exec("RENAME TABLE `$table` TO `gone`");
    $got = Metrics::count(8);
    $pdo->exec("RENAME TABLE `gone` TO `$table`");
    $failed = array_keys(metricsFlat($got['fog_scrape_family_success']), 0, true);
    sort($failed);
    $t->check(
        "without $table only its families fail (" . implode(', ', $failed) . ')',
        $families === $failed && [] === array_intersect_key($got, array_flip($families))
    );
}
$parsed = prometheusParse(Metrics::render($got), false);
$t->check('a scrape with a failed family is valid text', !isset($parsed['fog_storage_nodes']) && isset($parsed['fog_tasks_active']));

// ---- a limit that is off is 0, not a sum over 0.
$set = static function (array $settings) use ($pdo) {
    foreach ($settings as $name => $value) {
        $pdo->prepare('UPDATE `globalSettings` SET `settingValue` = ? WHERE `settingKey` = ?')->execute([$value, $name]);
    }
    FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
};
$set(['FOG_API_RATE_LIMIT_PER_MINUTE' => '0']);
$t->check('no principal limit: only the anonymous one counts', 7 === RateLimit::overLimitTotal($now));
$set(['FOG_API_RATE_LIMIT_ANON_PER_MINUTE' => '0', 'FOG_API_AUTH_FAIL_LIMIT' => '0']);
$t->check('no limit: 0', 0 === RateLimit::overLimitTotal($now) && 0 === RateLimit::failedSignInTotal($now));
$set(['FOG_API_RATE_LIMIT_PER_MINUTE' => '1200', 'FOG_API_AUTH_FAIL_LIMIT' => '20', 'FOG_API_RATE_LIMIT_ENABLED' => '0']);
$t->check('the limiter off: 0', 0 === RateLimit::overLimitTotal($now) && 0 === RateLimit::failedSignInTotal($now));

$t->finish();
