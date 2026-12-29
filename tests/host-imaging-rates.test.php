<?php
/**
 * The imaging speed history of a host (#2391, phase 1).
 *
 * A successful deploy leaves one hostImagingRates row, and the host page and
 * the multicast session page read it back. Each case drives the real code
 * against a fake database, as tests/deploy-clears-software-status.test.php
 * does:
 *
 * - TaskQueue::checkout() writes exactly one row for a unicast deploy and
 *   for a multicast deploy. It writes none for a capture, for a hostless
 *   task, or for a rate with no unit.
 * - A checkout never fails because the history could not be written.
 * - The newest 20 rows of a host stay. The older ones are deleted.
 * - The host General tab shows "Last imaging rate", and nothing for a host
 *   with no history.
 * - The multicast session client list shows each host's previous rate, one
 *   query for all the hosts, and the live task's own row is not its
 *   previous rate.
 *
 * service/progress.php field 8 is driven in tests/boot-token-lookup.test.php,
 * which runs the real script in a php-cgi child.
 *
 * Usage: php tests/host-imaging-rates.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Host;
use FOG\Items\HostImagingRate;
use FOG\Items\Task;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Pages\HostManagement;
use FOG\Pages\TaskManagement;

require __DIR__ . '/lib/fog-test-harness.php';
require __DIR__ . '/lib/hostless-fixture.php';

FogTestHarness::boot('host-imaging-rates');
$db = FogTestHarness::fakeDb();
$db->pdo->countValue = 0;
$db->pdo->rowCount = 0;
// Fatals only: the fixture rows are thinner than a real database's, and the
// missing-column warnings would bury the verdict.
error_reporting(E_ERROR | E_PARSE);

/**
 * A registered host, valid without a database row.
 */
class RatesHost extends Host
{
    public function isValid()
    {
        return true;
    }

    public function getImageName()
    {
        return 'img';
    }

    public function get($key = '')
    {
        $fixed = [
            'id' => 12,
            'name' => 'labhost',
            'mac' => 'aa:bb:cc:dd:ee:ff',
            'deployed' => '2026-12-01 10:00:00'
        ];
        return $fixed[$key] ?? parent::get($key);
    }
}

/**
 * A task that is valid without a database row.
 */
class RatesTask extends Task
{
    public function isValid()
    {
        return true;
    }
}

/**
 * Builds a TaskQueue around a loaded task without running its constructor,
 * which would read the token from a request.
 *
 * @param Task $Task the task
 *
 * @return object
 */
function ratesQueueFor(Task $Task)
{
    $tq = (new \ReflectionClass('FOG\TaskHandling\TaskQueue'))
        ->newInstanceWithoutConstructor();
    foreach ([
        'Task' => $Task,
        'imagingTask' => true,
        'Image' => $Task->getImage(),
    ] as $name => $value) {
        $p = new \ReflectionProperty('FOG\TaskHandling\TaskingElement', $name);
        $p->setAccessible(true);
        $p->setValue($tq, $value);
    }
    return $tq;
}

/**
 * Runs one checkout and returns every [sql, params] the database saw.
 *
 * @param array    $over    columns of the task row to override
 * @param callable|null $extra an optional responder tried first
 *
 * @return array
 */
function ratesCheckoutSeen(array $over, $extra = null)
{
    global $db;
    $hostless = !isset($over['taskHostID']);
    $tasks = [
        7 => hostlessRow(array_merge([
            'taskTokenHash' => $hostless ? hash('sha256', str_repeat('a', 64)) : '',
            'taskStateID' => TaskState::getProgressState(),
        ], $over)),
    ];
    $seen = [];
    $base = hostlessResponder($tasks, $seen);
    $db->responder = function ($sql, $params) use ($base, $extra) {
        if (null !== $extra) {
            $answer = $extra($sql, $params);
            if (null !== $answer) {
                return $answer;
            }
        }
        $answer = $base($sql, $params);
        if (null !== $answer) {
            return $answer;
        }
        if (false !== strpos($sql, 'FROM `taskStates`')
            && false !== strpos($sql, ':id')
        ) {
            return ['tsID' => (int)$params[':id'], 'tsName' => 'state'];
        }
        return null;
    };
    FogTestHarness::setStatic(
        'FOGBase',
        'Host',
        $hostless ? new Host() : new RatesHost()
    );
    $tq = ratesQueueFor(new Task(7));
    ob_start();
    try {
        $tq->checkout();
    } catch (\Throwable $e) {
        // A capture checkout moves an upload that the fake has no files for.
        // What it wrote before that point is what this test reads.
    }
    $echoed = ob_get_clean();
    foreach ($db->pdo->log as $sql) {
        $seen[] = [$sql, []];
    }
    $seen['echo'] = $echoed;
    return $seen;
}

/**
 * The INSERT statements into hostImagingRates, with their bound values.
 *
 * @param array $seen [sql, params] pairs
 *
 * @return array
 */
function rateInserts(array $seen)
{
    $out = [];
    foreach ($seen as $key => $one) {
        if ('echo' === $key) {
            continue;
        }
        if (0 === strpos($one[0], 'INSERT INTO `hostImagingRates`')) {
            $out[] = $one;
        }
    }
    return $out;
}

$t = new FogChecks();

// ---------------------------------------------------------- checkout rows

$deploy = [
    'taskTypeID' => TaskType::DEPLOY,
    'taskHostID' => 12,
    'taskBPM' => '13.11 GB',
    'taskLinkMbps' => 1000,
];
$rows = rateInserts(ratesCheckoutSeen($deploy));
$t->check('a unicast deploy writes exactly one row', 1 === count($rows));
$p = $rows[0][1] ?? [];
$t->check(
    'the row carries the host, the task, the type and the rate in bytes',
    12 === ($p[':host'] ?? null) && 7 === ($p[':task'] ?? null)
    && TaskType::DEPLOY === ($p[':type'] ?? null)
    && 13110000000 === ($p[':rate'] ?? null)
);
$t->check(
    'the row carries the link speed and no session',
    1000 === ($p[':link'] ?? null)
    && array_key_exists(':session', $p) && null === $p[':session']
);
$t->check(
    'the row time is a storage-zone datetime',
    1 === preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string)($p[':at'] ?? ''))
);

$rows = rateInserts(ratesCheckoutSeen(array_merge($deploy, [
    'taskTypeID' => TaskType::MULTICAST,
    'taskMulticastSessionID' => 9,
    'taskLinkMbps' => null,
])));
$p = $rows[0][1] ?? [];
$t->check('a multicast deploy writes exactly one row', 1 === count($rows));
$t->check(
    'a multicast row carries its session, and NULL for an unknown link',
    9 === ($p[':session'] ?? null)
    && array_key_exists(':link', $p) && null === $p[':link']
    && TaskType::MULTICAST === ($p[':type'] ?? null)
);

$t->check(
    'a capture writes no row',
    [] === rateInserts(ratesCheckoutSeen(array_merge($deploy, [
        'taskTypeID' => TaskType::CAPTURE
    ])))
);
$t->check(
    'a hostless deploy writes no row',
    [] === rateInserts(ratesCheckoutSeen(array_merge($deploy, ['taskHostID' => null])))
);
$t->check(
    'a rate with no unit writes no row',
    [] === rateInserts(ratesCheckoutSeen(array_merge($deploy, ['taskBPM' => '13.11'])))
);
$t->check(
    'an empty rate writes no row',
    [] === rateInserts(ratesCheckoutSeen(array_merge($deploy, ['taskBPM' => ''])))
);

// ------------------------------------------------ a failure never fails it

$seen = ratesCheckoutSeen(
    $deploy,
    function ($sql, $params) use ($db) {
        // Only the history insert fails.
        $db->error = false;
        if (0 === strpos($sql, 'INSERT INTO `hostImagingRates`')) {
            $db->error = 'boom';
            return [];
        }
        return null;
    }
);
$db->error = false;
$t->check(
    'a history write that fails still completes the checkout',
    '##' === $seen['echo']
);

// A failed Task save is retried by FOS, so it must leave no history row: the
// retry would write a second one.
$seen = ratesCheckoutSeen(
    $deploy,
    function ($sql, $params) use ($db) {
        // Only the task save fails.
        $db->error = false;
        // The task is loaded, so save() UPDATEs its changed columns.
        if (0 === strpos($sql, 'INSERT INTO `tasks`')
            || (0 === strpos($sql, 'UPDATE `tasks` SET')
                && false !== strpos($sql, ':fog_pk_id'))
        ) {
            $db->error = 'boom';
            return [];
        }
        return null;
    }
);
$db->error = false;
$t->check(
    'a failed Task save writes no history row',
    [] === rateInserts($seen) && '##' !== $seen['echo']
);

// ------------------------------------------------------------------ prune

/**
 * The prune statements of one record() call, for a host holding $n rows.
 *
 * @param int $n how many rows the host holds after the insert
 *
 * @return array the DELETE statements sent
 */
function pruneDeletes($n)
{
    global $db;
    $ids = [];
    for ($i = $n; $i >= 1; $i--) {
        $ids[] = ['hirID' => $i];
    }
    $from = count($db->log);
    $db->responder = function ($sql, $params) use ($ids) {
        if (0 === strpos($sql, 'SELECT `hirID` FROM `hostImagingRates`')) {
            return $ids;
        }
        return null;
    };
    $task = new RatesTask();
    $task->set('hostID', 12)->set('typeID', TaskType::DEPLOY)
        ->set('bpm', '1.00 GB');
    HostImagingRate::record($task);
    $out = [];
    foreach (array_slice($db->log, $from) as $sql) {
        if (0 === strpos($sql, 'DELETE FROM `hostImagingRates`')) {
            $out[] = $sql;
        }
    }
    return $out;
}

$t->check('20 rows are all kept', [] === pruneDeletes(20));
$del = pruneDeletes(21);
$t->check(
    'a 21st row deletes only the oldest',
    1 === count($del) && false !== strpos($del[0], 'IN (1)')
);
$del = pruneDeletes(25);
$t->check(
    'the newest 20 stay and the five oldest go',
    1 === count($del) && false !== strpos($del[0], 'IN (5,4,3,2,1)')
);

// ------------------------------------------------------------- host tab

/**
 * The info card the host edit page prints, for a history row or none.
 *
 * @param array|null $row the hostImagingRates row, or null for none
 *
 * @return array
 */
function hostCard($row)
{
    global $db;
    $db->responder = function ($sql, $params) use ($row) {
        if (false !== strpos($sql, 'FROM `hostImagingRates`')) {
            return null === $row ? [] : [$row];
        }
        return null;
    };
    $page = (new \ReflectionClass(HostManagement::class))
        ->newInstanceWithoutConstructor();
    $o = new \ReflectionProperty(HostManagement::class, 'obj');
    $o->setAccessible(true);
    $o->setValue($page, new RatesHost());
    // The page prints through its own output handling, so the card is read
    // from the notes it was built from.
    $level = ob_get_level();
    ob_start();
    try {
        $page->edit();
    } catch (\Throwable $e) {
        // Past the info card, the page needs more than the fake gives it.
    }
    // The page can leave a buffer of its own open.
    while (ob_get_level() > $level) {
        ob_end_clean();
    }
    $notes = new \ReflectionProperty(HostManagement::class, 'notes');
    $notes->setAccessible(true);
    return (array)$notes->getValue($page);
}

/**
 * Does the note start with $prefix and then the 14:37 recording time, in
 * either hour cycle? The format follows the language (#3154).
 */
function hirStarts($note, $prefix)
{
    return 1 === preg_match(
        '/^' . preg_quote($prefix, '/') . '2026-12-04 (14:37|2:37 PM)/',
        (string)$note
    );
}
$card = hostCard([
    'hirRateBytes' => '13110000000',
    'hirLinkMbps' => 1000,
    'hirRecordedAt' => '2026-12-04 14:37:10',
]);
$t->check(
    'the host tab shows the last imaging rate, link and time',
    isset($card['Last imaging rate'])
    && hirStarts($card['Last imaging rate'], '13.11 GB/min, link 1000 Mb/s, ')
);
$card = hostCard([
    'hirRateBytes' => '3200000000',
    'hirLinkMbps' => 1000,
    'hirRecordedAt' => '2026-12-04 14:37:10',
    'hirTaskTypeID' => 8,
    'hirMulticastSessionID' => 9,
]);
$t->check(
    'the host tab marks a multicast rate as shared by the session',
    isset($card['Last imaging rate'])
    && hirStarts(
        $card['Last imaging rate'],
        '3.20 GB/min (multicast: shared by every host in the session), '
        . 'link 1000 Mb/s, '
    )
);
$card = hostCard([
    'hirRateBytes' => '750000000',
    'hirLinkMbps' => null,
    'hirRecordedAt' => '2026-12-04 14:37:10',
]);
$t->check(
    'the host tab says the link speed is unknown when it is NULL',
    isset($card['Last imaging rate'])
    && hirStarts($card['Last imaging rate'], '750.00 MB/min, link speed unknown, ')
);
$card = hostCard([
    'hirRateBytes' => '750000000',
    'hirLinkMbps' => null,
    'hirRecordedAt' => '2026-12-04 14:37:10',
    'hirTaskTypeID' => 8,
    'hirMulticastSessionID' => 9,
]);
$t->check(
    'the multicast line says the link speed is unknown when it is NULL',
    isset($card['Last imaging rate'])
    && hirStarts(
        $card['Last imaging rate'],
        '750.00 MB/min (multicast: shared by every host in the session), '
        . 'link speed unknown, '
    )
);
$card = hostCard(null);
$t->check(
    'a host with no history shows no imaging rate line',
    !isset($card['Last imaging rate']) && isset($card['Last Deployed'])
);

// --------------------------------------------------- session client list

$sessionRows = [
    // Newest first, as the query orders them.
    ['hirHostID' => 21, 'hirTaskID' => 11, 'hirRateBytes' => '5000000000'],
    [
        'hirHostID' => 21, 'hirTaskID' => 4, 'hirRateBytes' => '2000000000',
        'hirTaskTypeID' => 8, 'hirMulticastSessionID' => 7
    ],
    ['hirHostID' => 22, 'hirTaskID' => 30, 'hirRateBytes' => '9000000000'],
    [
        'hirHostID' => 22, 'hirTaskID' => 3, 'hirRateBytes' => '3000000000',
        'hirTaskTypeID' => 1, 'hirMulticastSessionID' => null
    ],
];
$sessionFrom = count($db->log);
$db->pdo->rowCount = 2;
$db->pdo->rowFactory = function ($columns, $n) {
    $row = FogFakePdo::defaultRow($columns, $n);
    if (in_array('taskHostID', $columns, true)) {
        $row['taskID'] = [1 => 11, 2 => 12][$n];
        $row['taskHostID'] = [1 => 21, 2 => 22][$n];
    }
    return $row;
};
$db->responder = function ($sql, $params) use ($sessionRows) {
    if (0 === strpos($sql, 'SELECT `taskID` FROM `tasks`')) {
        return [['taskID' => 11], ['taskID' => 12]];
    }
    if (false !== strpos($sql, 'FROM `hostImagingRates`')) {
        return $sessionRows;
    }
    return null;
};
$m = new \ReflectionMethod(TaskManagement::class, '_sessionPayload');
$m->setAccessible(true);
$payload = $m->invoke(null, 5, (object)['stateID' => 1, 'image' => 0]);
$byHost = [];
foreach ($payload['clients'] as $client) {
    $byHost[$client['hostid']] = $client;
}
$t->check(
    'the previous rate is the newest row of an earlier task',
    '2.00 GB' === ($byHost[21]['previousBpm'] ?? null)
    && 2000000000.0 === (float)($byHost[21]['previousBpmBytes'] ?? -1)
);
$t->check(
    'the live task\'s own row is not its previous rate',
    '5.00 GB' !== ($byHost[21]['previousBpm'] ?? null)
);
$t->check(
    'a row of a later task is not a previous rate',
    '3.00 GB' === ($byHost[22]['previousBpm'] ?? null)
);
$t->check(
    'a multicast previous rate is marked, a unicast one is not',
    true === ($byHost[21]['previousMulticast'] ?? null)
    && false === ($byHost[22]['previousMulticast'] ?? null)
);
$queries = 0;
foreach (array_slice($db->log, $sessionFrom) as $sql) {
    if (false !== strpos($sql, 'FROM `hostImagingRates`')) {
        $queries++;
    }
}
$t->check('one history query serves every client', 1 === $queries);

// The page, its script and the column are wired together.
$js = (string)file_get_contents(
    dirname(__DIR__)
    . '/packages/web/management/js/fog/task/fog.task.multicastSession.js'
);
$t->check(
    'the script draws a Previous rate column, sorted on bytes and escaped',
    false !== strpos($js, "{data: 'previousBpm'}")
    && false !== strpos($js, 'row.previousBpmBytes')
    && false !== strpos($js, "row.previousMulticast ? 'perMinMulticast' : 'perMin'")
);

$t->finish();
