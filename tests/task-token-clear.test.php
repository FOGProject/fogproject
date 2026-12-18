<?php
/**
 * Exercise the different clear policies through the three token issuers.
 *
 * Usage: php tests/task-token-clear.test.php
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

use FOG\Net\ContentToken;
use FOG\Net\ReportToken;
use FOG\Net\UploadToken;

FogTestHarness::boot('task-token-clear');
FogTestHarness::fakeDb();
$t = new FogChecks();
$task = new class {
    /** @var array<string, int|string> */
    public $fields = [
        'id' => 17,
        'readTokenHash' => '',
        'reportTokenHash' => '',
        'uploadTokenHash' => '',
    ];

    public function get(string $field)
    {
        return $this->fields[$field];
    }

    public function set(string $field, string $value): void
    {
        $this->fields[$field] = $value;
    }
};
$notCapture = new class {
    public function isCapture(): bool
    {
        return false;
    }
};
$image = new \stdClass();
$writer = new class {
    /** @var bool */
    public $ok = false;
    /** @var array */
    private $writes = [];

    public function exec(string $sql, array $binds): bool
    {
        $this->writes[] = [$sql, $binds];
        return $this->ok;
    }

    public function takeWrites(): array
    {
        $writes = $this->writes;
        $this->writes = [];
        return $writes;
    }
};
$io = ['exec' => [$writer, 'exec']];

$read = ContentToken::forTask($task, $notCapture, $image, null, false, $io);
$report = ReportToken::forTask($task, false, $io);
$upload = UploadToken::forTask($task, $notCapture, null, false, $io);
$t->check('empty read/report hashes and an unsolicited upload skip all writes', [] === $writer->takeWrites());
$t->check('none of those calls issues a token', '' === $read['fogcontenttoken']
    && '' === $report && '' === $upload['fogcontentuptoken']);

$uploadClear = [
    'UPDATE `tasks` SET `taskUploadTokenHash` = :hash WHERE `taskID` = :id',
    [':hash' => '', ':id' => 17],
];
$threw = false;
try {
    UploadToken::forTask($task, $notCapture, null, true, $io);
} catch (\Exception $e) {
    $threw = 'Unable to end the upload token of the task' === $e->getMessage();
}
$t->check('a requested upload must attempt a clear even with an empty task field', [$uploadClear] === $writer->takeWrites());
$t->check('failure to clear after an upload request throws', $threw);

$previous = str_repeat('a', 64);
$task->set('readTokenHash', $previous);
$task->set('reportTokenHash', $previous);
$read = ContentToken::forTask($task, $notCapture, $image, null, false, $io);
$report = ReportToken::forTask($task, false, $io);
$t->check('read and report issue no token if clearing fails', '' === $read['fogcontenttoken'] && '' === $report);
$t->check('failed clears leave the read and report model fields intact', $previous === $task->get('readTokenHash')
    && $previous === $task->get('reportTokenHash'));
$t->check('read and report clear their own columns with bound values', [
    ['UPDATE `tasks` SET `taskReadTokenHash` = :hash WHERE `taskID` = :id', [':hash' => '', ':id' => 17]],
    ['UPDATE `tasks` SET `taskReportTokenHash` = :hash WHERE `taskID` = :id', [':hash' => '', ':id' => 17]],
] === $writer->takeWrites());

$writer->ok = true;
$upload = UploadToken::forTask($task, $notCapture, null, true, $io);
$t->check('a successful mandatory clear permits a blank upload offer', [$uploadClear] === $writer->takeWrites()
    && array_fill_keys(UploadToken::NAMES, '') === $upload);
$t->check('clearing upload touches neither read nor report', '' === $task->get('uploadTokenHash')
    && $previous === $task->get('readTokenHash') && $previous === $task->get('reportTokenHash'));

$t->finish();
