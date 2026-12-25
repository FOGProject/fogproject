<?php
/**
 * The worker that reports the marked shares of a machine and turns one on or
 * off (#3818, ADR 0068).
 *
 * Runs the real FOG\Service\NodeShareWorker with a fake fog-share, and checks
 * that:
 *  - it sends only marked shares, and an empty list once for each service start;
 *  - it acts only on a name and rev of its own list, with an argument array,
 *    a fixed environment and --if-rev, "off" before "on";
 *  - an answer with an unknown name, a name that is not marked, a path, shell
 *    characters or another rev runs nothing and is logged;
 *  - a script that is missing, a link, owned by another user or writable by
 *    others never runs;
 *  - no key, a key that waits for approval, a 404 and "unknown operation" run
 *    nothing;
 *  - "on" that takes too long is stopped and taken back, also when it prints
 *    without end;
 *  - an "off" that is asked for during a pass stops an "on" of the same pass
 *    that has not started;
 *  - the reason that it sends names no file, and its log has the full text;
 *  - only one worker runs at a time;
 *  - FOGScheduler starts it outside _commonOutput(), one at a time.
 *
 * Usage: php tests/node-share-worker.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * FOG_TEST_SERIAL: asserts how long a call takes and waits for a child process; CPU load from tests running beside it can skew both.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/fake-fog-share.php';

use FOG\Net\NodeShares;
use FOG\Service\NodeReportClient;
use FOG\Service\NodeShareWorker;
use FOG\Service\NodeWrites;
use FOG\Service\TaskScheduler;

FogTestHarness::boot('node-share-worker');
FogTestHarness::fakeDb();
$t = new FogChecks();
$fake = new FakeFogShare();
$root = dirname(__DIR__);

/**
 * What the worker said and sent.
 */
final class NswSeen
{
    /** @var string[] */
    public static $log = [];
    /** @var array[] each list that was sent */
    public static $sent = [];
    /** @var int */
    public static $now = 1800000000;
}

/**
 * Runs one pass.
 *
 * @param FakeFogShare $fake    the script
 * @param mixed        $answer  the wishes, null for "not taken", or a callable
 * @param array        $io      more seams
 * @param string       $start   the service start
 *
 * @return void
 */
function nswRun(FakeFogShare $fake, $answer = [], array $io = [], string $start = 'one')
{
    NswSeen::$log = [];
    NswSeen::$sent = [];
    $worker = new NodeShareWorker(
        $io + [
            'script' => $fake->script,
            'owner' => posix_geteuid(),
            'lock' => $fake->dir . '/lock',
            'now' => static function (): int {
                return NswSeen::$now;
            },
            'log' => static function (string $line): void {
                NswSeen::$log[] = $line;
            },
            'report' => static function (array $list) use ($answer): ?array {
                NswSeen::$sent[] = $list;
                return is_callable($answer) ? $answer($list) : $answer;
            },
        ]
    );
    $worker->run($start);
}

/**
 * A new memory for the worker, and new modes for the script.
 *
 * @param FakeFogShare $fake   the script
 * @param array[]      $shares what it lists
 * @param string[]     $modes  its modes
 *
 * @return void
 */
function nswFresh(FakeFogShare $fake, array $shares, array $modes = [])
{
    @unlink($fake->dir . '/lock');
    $fake->shares($shares);
    $fake->reset($modes);
}

$rev = FakeFogShare::rev('a');
$wish = static function (string $name, string $want = 'on', string $digit = 'a'): array {
    return ['name' => $name, 'want' => $want, 'rev' => FakeFogShare::rev($digit)];
};
$docs = FakeFogShare::share('docs');
$hidden = FakeFogShare::share('hidden', 'b', ['marked' => false, 'rev' => null]);

// ---- the list ---------------------------------------------------------------
nswFresh($fake, [$docs, $hidden]);
nswRun($fake);
$sent = $docs;
unset($sent['marked']);
$t->check('only the marked share is sent, as fog-share lists it', [[$sent]] == NswSeen::$sent);
$t->check('and nothing else runs', ['list --json'] === $fake->calls());

nswFresh($fake, []);
nswRun($fake);
$t->check('an empty list is sent after a service start', [[]] === NswSeen::$sent);
nswRun($fake);
$t->check('and only once', [] === NswSeen::$sent);
nswRun($fake, [], [], 'two');
$t->check('and again after the next start', [[]] === NswSeen::$sent);
$fake->shares([$docs]);
nswRun($fake, [], [], 'two');
nswRun($fake, [], [], 'two');
$t->check('a list with a share is sent on every pass', 1 === count(NswSeen::$sent));
$fake->shares([]);
nswRun($fake, [], [], 'two');
$first = NswSeen::$sent;
nswRun($fake, [], [], 'two');
$t->check('the empty list is sent once when the last share goes', [[]] === $first && [] === NswSeen::$sent);
nswFresh($fake, []);
nswRun($fake, null);
$first = NswSeen::$sent;
NswSeen::$now += NodeShareWorker::EMPTY_RETRY - 1;
nswRun($fake);
$t->check('an empty list that was not taken is not sent on every pass', [[]] === $first && [] === NswSeen::$sent);
NswSeen::$now++;
nswRun($fake, null);
$t->check('it is sent again after an hour', [[]] === NswSeen::$sent);
NswSeen::$now += NodeShareWorker::EMPTY_RETRY;
nswRun($fake);
NswSeen::$now += NodeShareWorker::EMPTY_RETRY;
nswRun($fake);
$t->check('and not any more once it was taken', [] === NswSeen::$sent);
nswFresh($fake, [$docs]);
nswRun($fake);
$fake->shares([]);
nswRun($fake, null);
nswRun($fake);
$t->check('when the main server still has shares, it is sent again on the next pass', [[]] === NswSeen::$sent);
nswRun($fake);
$t->check('until it was taken', [] === NswSeen::$sent);

$many = static function (int $count): array {
    $shares = [];
    for ($i = 0; $i < $count; $i++) {
        $shares[] = FakeFogShare::share('s' . $i);
    }
    return $shares;
};
nswFresh($fake, $many(100));
nswRun($fake);
$t->check('100 shares are sent', 100 === count(NswSeen::$sent[0] ?? []));
nswFresh($fake, $many(101));
nswRun($fake, [$wish('s1')]);
$t->check(
    '101 shares send nothing, run nothing, and the log names the limit',
    [] === NswSeen::$sent && ['list --json'] === $fake->calls() && 1 === count(NswSeen::$log)
    && false !== strpos(NswSeen::$log[0], 'more than 100 shares')
);

foreach ([
    'no JSON' => 'Error: no',
    'half a list' => '[' . json_encode($docs) . ',',
    'an object' => json_encode($docs),
    'a share without a mark' => json_encode([array_diff_key($docs, ['marked' => 1])]),
    'a share with a bad rev' => json_encode([['rev' => 'x'] + $docs]),
    'a share with a bad name' => json_encode([['name' => '../x'] + $docs]),
] as $label => $text) {
    nswFresh($fake, []);
    file_put_contents($fake->dir . '/list.json', $text);
    nswRun($fake, [$wish('docs')]);
    $t->check(
        "$label: nothing is sent or run, and it is logged",
        [] === NswSeen::$sent && ['list --json'] === $fake->calls() && 1 === count(NswSeen::$log)
    );
}
nswFresh($fake, [$docs], ['list-fail']);
nswRun($fake);
$t->check(
    'a list with a warning is sent, and the warning is logged',
    1 === count(NswSeen::$sent) && false !== strpos(implode("\n", NswSeen::$log), 'a definition is damaged')
);

// ---- a wish -----------------------------------------------------------------
nswFresh($fake, [$docs, FakeFogShare::share('music', 'c', ['state' => 'on'])]);
nswRun($fake, static function (array $list) use ($wish): array {
    return 'off' === $list[0]['state'] ? [$wish('docs'), $wish('music', 'off', 'c')] : [];
});
$t->check(
    'the commands: "off" first, each with the rev of the own list: ' . json_encode($fake->calls()),
    [
        'list --json', 'off music --if-rev ' . FakeFogShare::rev('c'),
        'list --json', "on docs --if-rev $rev", 'list --json'
    ] === $fake->calls()
);
$t->check(
    'the report after each has the new states and no failure',
    3 === count(NswSeen::$sent) && ['off', 'off'] === array_column(NswSeen::$sent[1], 'state')
    && ['on', 'off'] === array_column(NswSeen::$sent[2], 'state') && !isset(NswSeen::$sent[2][0]['failed'])
);

// An administrator asks for "off" while the first command runs.
nswFresh($fake, [$docs, FakeFogShare::share('music', 'c'), FakeFogShare::share('video', 'e')]);
nswRun($fake, static function (array $list) use ($wish): array {
    return 1 === count(NswSeen::$sent)
        ? [$wish('docs'), $wish('music', 'on', 'c'), $wish('video', 'on', 'e')]
        : ('on' === $list[0]['state'] ? [$wish('docs', 'off'), $wish('music', 'off', 'c')] : []);
});
$t->check(
    'an "off" that came while an "on" ran stops every "on" that has not started: ' . json_encode($fake->calls()),
    [
        'list --json', "on docs --if-rev $rev", 'list --json',
        "off docs --if-rev $rev", 'off music --if-rev ' . FakeFogShare::rev('c'), 'list --json'
    ] === $fake->calls()
);
nswFresh($fake, [$docs, FakeFogShare::share('music', 'c')]);
nswRun($fake, static function () use ($wish): ?array {
    return 1 === count(NswSeen::$sent) ? [$wish('docs'), $wish('music', 'on', 'c')] : null;
});
$t->check(
    'and no "on" runs when the main server does not answer any more',
    ['list --json', "on docs --if-rev $rev", 'list --json'] === $fake->calls()
);
nswFresh($fake, [$docs]);
nswRun($fake, [$wish('docs')]);
$t->check(
    'a wish that the main server repeats is not done twice in one pass',
    ['list --json', "on docs --if-rev $rev", 'list --json'] === $fake->calls()
);
$env = array_map(static function (string $line): string {
    return (string)strstr($line, '=', true);
}, (array)file($fake->dir . '/env', FILE_IGNORE_NEW_LINES));
$t->check(
    'the script gets PATH and LANG only (bash adds PWD, SHLVL and _): ' . implode(' ', $env),
    [] === array_diff($env, ['PATH', 'LANG', 'PWD', 'SHLVL', '_', 'OLDPWD'])
);

foreach (['last' => ['on', 'off'], 'first' => ['off', 'on']] as $place => $wants) {
    nswFresh($fake, [$docs]);
    nswRun($fake, [$wish('docs', $wants[0]), $wish('docs', $wants[1])]);
    $t->check(
        "\"off\" wins when the answer has both, \"off\" $place",
        ['list --json', "off docs --if-rev $rev", 'list --json'] === $fake->calls()
    );
}

nswFresh($fake, [$docs]);
nswRun($fake, [['path' => '/etc', 'command' => 'rm -rf /', 'who' => 'all'] + $wish('docs')]);
$t->check(
    'another value of the answer is not used',
    ['list --json', "on docs --if-rev $rev", 'list --json'] === $fake->calls()
);

foreach ([
    'an unknown name' => $wish('nobody'),
    'a name that is not marked' => $wish('hidden', 'on', 'b'),
    'a path' => $wish('/srv/docs'),
    'a path with dots' => $wish('../docs'),
    'shell characters' => $wish('docs; touch /srv/x'),
    'a command substitution' => $wish('$(id)'),
    'an option' => $wish('--help'),
    'a name in other letters' => $wish('DOCS'),
    'a name with a line end' => $wish("docs\n"),
    'another rev' => $wish('docs', 'on', 'd'),
    'no rev' => ['name' => 'docs', 'want' => 'on'],
    'a rev that is a list' => ['name' => 'docs', 'want' => 'on', 'rev' => [$rev]],
    'another command' => $wish('docs', 'remove'),
    'no command' => ['name' => 'docs', 'rev' => $rev],
    'true as the command' => ['name' => 'docs', 'rev' => $rev, 'want' => true],
    'a name that is a list' => ['name' => ['docs'], 'rev' => $rev, 'want' => 'on'],
    'text' => 'docs',
    'null' => null,
] as $label => $bad) {
    nswFresh($fake, [$docs, $hidden]);
    nswRun($fake, [$bad]);
    $t->check(
        "an answer with $label runs nothing and is logged",
        ['list --json'] === $fake->calls() && 1 === count(NswSeen::$log) && 1 === count(NswSeen::$sent)
    );
}

// ---- a failure --------------------------------------------------------------
foreach (['on' => 'off', 'off' => 'on'] as $want => $state) {
    nswFresh($fake, [['state' => $state] + $docs], ["$want-fail"]);
    nswRun($fake, [$wish('docs', $want)]);
    $last = NswSeen::$sent[1][0] ?? [];
    $t->check(
        "a failed \"$want\" sends what failed and a short reason",
        $want === ($last['failed'] ?? null) && NodeShares::isText($last['message'] ?? null)
        && null !== NodeShares::parse(NswSeen::$sent[1])
    );
    $t->check(
        "a failed \"$want\" names the private file in the log only",
        false === strpos((string)json_encode(NswSeen::$sent, JSON_UNESCAPED_SLASHES), 'salaries')
        && false !== strpos(implode("\n", NswSeen::$log), '/srv/private/salaries.txt')
    );
}
nswFresh($fake, [$docs], ['on-noop']);
nswRun($fake, [$wish('docs')]);
$t->check('"on" that ends well and turns nothing on is a failure', 'on' === (NswSeen::$sent[1][0]['failed'] ?? null));

// ---- a call that takes too long ---------------------------------------------
$quick = ['listSeconds' => 1, 'switchSeconds' => 1, 'graceSeconds' => 1];
// The default of the FOG services. A worker that needs more dies before it
// takes the "on" back.
ini_set('memory_limit', '128M');
foreach ([
    'on-hang' => 'hangs and stops on TERM',
    'on-deaf' => 'hangs and ignores TERM',
    'on-flood' => 'prints without end',
] as $mode => $label) {
    nswFresh($fake, [$docs], [$mode]);
    $begin = microtime(true);
    nswRun($fake, [$wish('docs')], $quick);
    $t->check("\"on\" that $label ends in time", microtime(true) - $begin < 10);
    $t->check(
        "\"on\" that $label is taken back: " . json_encode($fake->calls()),
        ['list --json', "on docs --if-rev $rev", "off docs --if-rev $rev", 'list --json'] === $fake->calls()
    );
    $t->check(
        "\"on\" that $label leaves the share off, and is reported",
        'off' === (NswSeen::$sent[1][0]['state'] ?? null) && 'on' === (NswSeen::$sent[1][0]['failed'] ?? null)
    );
    $t->check("\"on\" that $label does not fill the log", count(NswSeen::$log) < NodeShareWorker::LOG_LINES + 10);
}
nswFresh($fake, [$docs], ['on-hang', 'off-fail']);
nswRun($fake, [$wish('docs')], $quick);
$last = NswSeen::$sent[1][0] ?? [];
$t->check(
    'an "on" that cannot be taken back is tried again, and the page gets the error with the state on',
    array_merge(
        ['list --json', "on docs --if-rev $rev"],
        array_fill(0, NodeShareWorker::TAKE_BACK_TRIES, "off docs --if-rev $rev"),
        ['list --json']
    ) === $fake->calls() && 'on' === ($last['state'] ?? null) && 'on' === ($last['failed'] ?? null)
    && false !== strpos($last['message'], 'could not be turned off again') && null !== NodeShares::parse([$last])
);
nswFresh($fake, [$docs], ['on-hang', 'off-hang']);
nswRun($fake, [$wish('docs')], $quick);
$t->check(
    'an "off" that takes too long is not tried again',
    ['list --json', "on docs --if-rev $rev", "off docs --if-rev $rev", 'list --json'] === $fake->calls()
);
nswFresh($fake, [$docs], ['on-hang', 'off-fail']);
nswRun($fake, static function () use ($wish): ?array {
    return 1 === count(NswSeen::$sent) ? [$wish('docs')] : null;
}, $quick);
$fake->reset();
nswRun($fake);
$t->check(
    'a failure that the main server did not take is sent by the next pass',
    'on' === (NswSeen::$sent[0][0]['failed'] ?? null)
);
nswRun($fake);
$t->check('and only until it was taken', 1 === count(NswSeen::$sent) && !isset(NswSeen::$sent[0][0]['failed']));
foreach (['list-hang' => 'hangs', 'list-flood' => 'prints without end'] as $mode => $label) {
    nswFresh($fake, [$docs], [$mode]);
    $begin = microtime(true);
    nswRun($fake, [$wish('docs')], $quick);
    $t->check(
        "a list that $label ends in time, sends nothing and runs nothing",
        microtime(true) - $begin < 10 && [] === NswSeen::$sent && ['list --json'] === $fake->calls()
    );
}

// ---- the script -------------------------------------------------------------
$broken = [
    'missing' => static function (string $file): void {
        unlink($file);
    },
    'a link' => static function (string $file): void {
        rename($file, $file . '.real');
        symlink($file . '.real', $file);
    },
    'writable by its group' => static function (string $file): void {
        chmod($file, 0775);
    },
    'writable by all' => static function (string $file): void {
        chmod($file, 0757);
    },
    'not executable' => static function (string $file): void {
        chmod($file, 0644);
    },
];
foreach ($broken as $label => $break) {
    $other = new FakeFogShare();
    $other->shares([$docs]);
    $break($other->script);
    nswRun($other, [$wish('docs')]);
    $t->check(
        "a script that is $label does not run, and nothing is sent",
        [] === NswSeen::$sent && [] === $other->calls() && 1 === count(NswSeen::$log)
    );
}
nswFresh($fake, [$docs]);
nswRun($fake, [$wish('docs')], ['owner' => posix_geteuid() + 1]);
$t->check('a script of another user does not run', [] === NswSeen::$sent && [] === $fake->calls());

// ---- the log ----------------------------------------------------------------
nswFresh($fake, [$docs, $hidden]);
nswRun($fake, [$wish('nobody')]);
nswRun($fake, [$wish('nobody')]);
$t->check('the same line is not logged on every pass', [] === NswSeen::$log);
NswSeen::$now += 3600;
nswRun($fake, [$wish('nobody')]);
$t->check('it is logged again after an hour', 1 === count(NswSeen::$log));

// ---- one worker -------------------------------------------------------------
nswFresh($fake, [$docs]);
nswRun($fake);
$t->check('only the owner can open the lock file', 0600 === (fileperms($fake->dir . '/lock') & 0777));
$held = fopen($fake->dir . '/lock', 'r+');
// Without a wait: a worker that keeps its lock must fail here, not hang.
$t->check('the lock is free after a pass', flock($held, LOCK_EX | LOCK_NB));
$fake->reset();
nswRun($fake, [$wish('docs')]);
$t->check('no second worker runs', [] === $fake->calls() && [] === NswSeen::$sent);
fclose($held);
nswFresh($fake, [$docs], ['list-orphan']);
nswRun($fake);
$fake->reset();
nswRun($fake);
$t->check('a process that the script leaves behind does not hold the lock', ['list --json'] === $fake->calls());

// ---- the way to the main server ---------------------------------------------
NodeWrites::useForTest(null, true);
$dir = $fake->dir;
FOG\Net\NodeIdentity::ensureKey($dir . '/node.key');
$viaClient = static function (string $keyFile, int $code, array $results) use ($fake, $docs): void {
    nswFresh($fake, [$docs]);
    $worker = new NodeShareWorker(
        [
            'script' => $fake->script,
            'owner' => posix_geteuid(),
            'lock' => $fake->dir . '/lock',
            'log' => static function (string $line): void {
                NswSeen::$log[] = $line;
            },
            'client' => static function (callable $log) use ($keyFile, $code, $results): NodeReportClient {
                return new NodeReportClient([], [
                    'log' => $log,
                    'keyFile' => static function () use ($keyFile): string {
                        return $keyFile;
                    },
                    'url' => static function (): string {
                        return 'https://main.example.test/fog/service/nodereport.php';
                    },
                    'pin' => static function (): string {
                        return str_repeat('A', 43) . '=';
                    },
                    'post' => static function ($url, $headers, $body) use ($code, $results): array {
                        NswSeen::$sent[] = json_decode($body, true);
                        return [$code, (string)json_encode(['results' => $results])];
                    },
                ]);
            },
        ]
    );
    NswSeen::$log = [];
    NswSeen::$sent = [];
    $worker->run('one');
};
$ok = [['ok' => true, 'changed' => true, 'wishes' => [$wish('docs')]]];
$viaClient($dir . '/node.key', 200, $ok);
$t->check(
    'a node sends the operation, names no node, and acts on the answer',
    ['shares'] === array_column(NswSeen::$sent[0]['ops'] ?? [], 'op') && !isset(NswSeen::$sent[0]['nodeIDs'])
    && in_array("on docs --if-rev $rev", $fake->calls(), true)
);
foreach ([
    'no report key' => [$dir . '/no.key', 200, $ok],
    'a 404' => [$dir . '/node.key', 404, $ok],
    'a key that waits for approval (401)' => [$dir . '/node.key', 401, $ok],
    'no answer' => [$dir . '/node.key', 0, $ok],
    'an unknown operation' => [
        $dir . '/node.key', 200, [['ok' => false, 'changed' => false, 'error' => 'unknown operation']]
    ],
    'a refusal that still has a wish' => [$dir . '/node.key', 200, [['ok' => false] + $ok[0]]],
    'an answer without wishes' => [$dir . '/node.key', 200, [['ok' => true, 'changed' => true]]],
    'wishes that are text' => [$dir . '/node.key', 200, [['ok' => true, 'wishes' => 'docs']]],
] as $label => $case) {
    $viaClient(...$case);
    $t->check("$label runs nothing", ['list --json'] === $fake->calls());
}
NodeWrites::useForTest();
nswFresh($fake, [$docs]);
nswRun($fake, static function (): array {
    throw new \RuntimeException('the query failed');
});
$t->check(
    'a store that throws runs nothing and is logged',
    ['list --json'] === $fake->calls() && false !== strpos(implode("\n", NswSeen::$log), 'the query failed')
);

// ---- the real script --------------------------------------------------------
$shown = (string)shell_exec(
    'bash -c ' . escapeshellarg(
        'source ' . escapeshellarg($root . '/bin/fog-share.sh') . '; SH_KIND=smb SH_NAME=docs SH_PATH="/srv/my docs"'
        . ' SH_USERS="jane, @staff" SH_GUEST=0 SH_NETWORKS="10.0.5.0/24 fd00::/8" SH_WEB=1 SH_REV=' . $rev
        . ' SH_STATE="still shared" SH_ACCESS=writable; printShareJson'
    ) . ' 2>&1'
);
$real = json_decode($shown, true);
$t->check(
    'the share that bin/fog-share.sh prints has the fields that the worker sends: ' . $shown,
    is_array($real) && [] === array_diff(array_keys($real), array_merge(NodeShares::FIELDS, ['marked']))
    && null !== NodeShares::parse([array_intersect_key($real, array_flip(NodeShares::FIELDS))])
);

// ---- FOGScheduler starts it -------------------------------------------------
$source = (string)file_get_contents($root . '/packages/web/src/Service/TaskScheduler.php');
$t->check(
    'the worker starts before _commonOutput(), so its switch does not matter',
    1 === preg_match(
        '/public function serviceRun\(\)\s*\{(?:\s*\/\/[^\n]*)*\s*\$this->_startShareWorker\(\);\s*\$this->_commonOutput\(\);/',
        $source
    ) && 1 === substr_count($source, '$this->_startShareWorker()')
);
$t->check('the entry script is there', is_file($root . '/packages/service/FOGTaskScheduler/nodeshares.php'));
$code = '';
foreach (token_get_all((string)file_get_contents($root . '/packages/web/src/Service/NodeShareWorker.php')) as $token) {
    $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token;
}
$t->check(
    'the worker reads no setting, FOG_git_path least of all, and never NodeWrites::route()',
    1 !== preg_match('/getSetting|FOG_git_path|NodeWrites::route/', $code)
);

$daemon = (string)tempnam(sys_get_temp_dir(), 'fog-sharedaemon-');
unlink($daemon);
mkdir($daemon, 0700);
register_shutdown_function(static function () use ($daemon) {
    foreach ((array)glob($daemon . '/*') as $file) {
        @unlink((string)$file);
    }
    @rmdir($daemon);
});
touch($daemon . '/FOGTaskScheduler');
file_put_contents(
    $daemon . '/nodeshares.php',
    '<?php file_put_contents(__DIR__ . "/ran", implode(" ", array_slice($argv, 1)) . "\n", FILE_APPEND);'
    . ' while (is_file(__DIR__ . "/wait")) { usleep(20000); clearstatcache(); }'
);
$_SERVER['SCRIPT_FILENAME'] = $daemon . '/FOGTaskScheduler';
TaskScheduler::$log = $daemon . '/scheduler.log';
$scheduler = (new \ReflectionClass(TaskScheduler::class))->newInstanceWithoutConstructor();
$start = new \ReflectionMethod(TaskScheduler::class, '_startShareWorker');
$start->setAccessible(true);
$ran = static function (int $want) use ($daemon): array {
    $lines = [];
    for ($i = 0; $i < 100 && count($lines) < $want; $i++) {
        usleep(50000);
        $lines = is_file($daemon . '/ran') ? (array)file($daemon . '/ran', FILE_IGNORE_NEW_LINES) : [];
    }
    return $lines;
};
touch($daemon . '/wait');
$start->invoke($scheduler);
$one = $ran(1);
$start->invoke($scheduler);
usleep(500000);
$t->check('FOGScheduler starts one worker, and no second one while it runs', 1 === count($one) && 1 === count($ran(1)));
unlink($daemon . '/wait');
usleep(500000);
$start->invoke($scheduler);
$two = $ran(2);
$t->check(
    'it starts the next one after that, with the same service start and its log: ' . json_encode($two),
    2 === count($two) && $two[0] === $two[1]
    && 1 === preg_match('~\A[0-9a-f]{16} ' . preg_quote($daemon, '~') . '/scheduler\.log\z~', $two[0])
);

$t->finish();
