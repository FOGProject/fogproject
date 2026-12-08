<?php
/**
 * The report token: hostinfo.php mints it, the six report endpoints check it
 * (#2549).
 *
 * Drives the real FOG\Net\ReportToken with a fake $io (a log of the UPDATE
 * statements) and stand-in host and task objects. It checks that:
 *
 *  - a mint stores the sha256 of the token, never the token;
 *  - a mint that FOS did not ask for (no report=1) stores '' and returns '';
 *  - a second mint replaces the first, so the first token stops matching;
 *  - a failed UPDATE returns '' and the task claims no hash;
 *  - refusal() refuses no host, no task, an empty stored hash, a wrong
 *    token, a token that is not hex, and uppercase hex, and accepts the
 *    token that was minted.
 *
 * The endpoints are in their own CGI tests. Needs no database.
 *
 * Usage: php tests/report-token.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('report-token');
FogTestHarness::fakeDb();

use FOG\Net\ReportToken;

$t = new FogChecks();

/**
 * A task or host stand-in: get(), set() and isValid() over an array.
 */
class ReportTokenFakeModel
{
    /** @var array */
    public $f;
    /** @var bool */
    public $valid;

    public function __construct(array $f, $valid = true)
    {
        $this->f = $f;
        $this->valid = $valid;
    }

    public function get($k)
    {
        return $this->f[$k] ?? null;
    }

    public function set($k, $v)
    {
        $this->f[$k] = $v;
        return $this;
    }

    public function isValid()
    {
        return $this->valid;
    }
}

/**
 * The UPDATE statements one mint sent, and the token it returned.
 *
 * @param ReportTokenFakeModel $task  the task
 * @param bool                 $asked whether FOS sent report=1
 * @param bool                 $ok    what the fake UPDATE answers
 *
 * @return array [token, writes]
 */
function reportTokenMint($task, $asked, $ok = true)
{
    $writes = [];
    $io = [
        'exec' => function ($sql, $binds) use (&$writes, $ok) {
            $writes[] = ['sql' => $sql, 'binds' => $binds];
            return $ok;
        },
    ];
    $token = ReportToken::forTask($task, $asked, $io);
    return [$token, $writes];
}

// --- the mint ---------------------------------------------------------------
$task = new ReportTokenFakeModel(['id' => 99, 'reportTokenHash' => '']);
list($token, $w) = reportTokenMint($task, true);
$t->check('a mint returns 64 lowercase hex', 1 === preg_match('/\A[0-9a-f]{64}\z/', $token));
$t->check(
    'the task stores the sha256 of the token and not the token',
    1 === count($w)
    && false !== strpos($w[0]['sql'], 'UPDATE `tasks` SET `taskReportTokenHash` = :hash')
    && false !== strpos($w[0]['sql'], 'WHERE `taskID` = :id')
    && hash('sha256', $token) === $w[0]['binds'][':hash']
    && 99 === $w[0]['binds'][':id']
    && $token !== $w[0]['binds'][':hash']
    && hash('sha256', $token) === $task->get('reportTokenHash')
);
$host = new ReportTokenFakeModel(['id' => 12, 'task' => $task]);
$t->check('the minted token matches', '' === ReportToken::refusal($host, $token));

// A second mint replaces the first.
$first = $token;
list($second, $w) = reportTokenMint($task, true);
$t->check(
    'a second mint stores a new hash',
    $second !== $first
    && 1 === count($w)
    && hash('sha256', $second) === $w[0]['binds'][':hash']
    && hash('sha256', $second) === $task->get('reportTokenHash')
);
$t->check('the first token stops matching', '' !== ReportToken::refusal($host, $first));
$t->check('the second token matches', '' === ReportToken::refusal($host, $second));

// No report=1: '' is stored and '' is returned.
list($none, $w) = reportTokenMint($task, false);
$t->check(
    'a mint FOS did not ask for returns empty and clears the stored hash',
    '' === $none
    && 1 === count($w)
    && '' === $w[0]['binds'][':hash']
    && '' === $task->get('reportTokenHash')
);
$t->check('after that, the earlier token stops matching', '' !== ReportToken::refusal($host, $second));
list($none, $w) = reportTokenMint($task, false);
$t->check('no ask with no stored hash writes nothing', '' === $none && [] === $w);

// A failed UPDATE.
$task = new ReportTokenFakeModel(['id' => 99, 'reportTokenHash' => '']);
list($token, $w) = reportTokenMint($task, true, false);
$t->check(
    'a failed UPDATE returns empty, and the task claims no hash',
    '' === $token && '' === (string)$task->get('reportTokenHash')
);

// --- refusal() ----------------------------------------------------------------
$raw = str_repeat('ab', 32);
$hash = hash('sha256', $raw);
$withTask = function ($stored, $taskValid = true) {
    return new ReportTokenFakeModel(
        [
            'id' => 12,
            'task' => new ReportTokenFakeModel(
                ['id' => 7, 'reportTokenHash' => $stored],
                $taskValid
            ),
        ]
    );
};
$refusals = [
    'no host' => [null, $raw],
    'a host that is not valid' => [new ReportTokenFakeModel(['id' => 0], false), $raw],
    'a host with no task' => [new ReportTokenFakeModel(['id' => 12, 'task' => null]), $raw],
    'a host whose task is not valid' => [$withTask($hash, false), $raw],
    'an empty stored hash' => [$withTask(''), $raw],
    'an empty stored hash and an empty token' => [$withTask(''), ''],
    'no token' => [$withTask($hash), ''],
    'a wrong token' => [$withTask($hash), str_repeat('cd', 32)],
    'a token that is not hex' => [$withTask($hash), str_repeat('zz', 32)],
    'uppercase hex of the right token' => [$withTask($hash), strtoupper($raw)],
    'the right token with a newline' => [$withTask($hash), $raw . "\n"],
    'a short token' => [$withTask($hash), substr($raw, 0, 63)],
    'the stored hash itself' => [$withTask($hash), $hash],
];
foreach ($refusals as $label => $case) {
    $t->check("$label is refused", '' !== ReportToken::refusal($case[0], $case[1]));
}
$t->check('the valid token is accepted', '' === ReportToken::refusal($withTask($hash), $raw));

$t->finish();
