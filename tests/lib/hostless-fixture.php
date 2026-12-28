<?php
/**
 * A fake `tasks` table for the hostless-task tests (forum 18086).
 *
 * Included, never run: run-all.sh globs tests/*.test.php at the top level
 * only. It answers the statements BootToken and the TaskingElement family
 * send, by reading the SQL and its bound values -- so a test that gets the
 * state list, the NULL-host clause or the MAC filter wrong in the real code
 * sees a different answer, instead of a canned one.
 *
 * Not for asserting that a query is valid SQL; see fog-test-harness.php.
 */

use FOG\Items\TaskState;

final class HostlessImageLockStatement extends \PDOStatement
{
    /** @var FogFakeStatement */
    private $fixture;

    public function __construct(FogFakeStatement $fixture)
    {
        $this->fixture = $fixture;
    }

    public function execute($params = null): bool
    {
        return $this->fixture->execute();
    }

    public function bindValue($param, $value, $type = \PDO::PARAM_STR): bool
    {
        return $this->fixture->bindValue($param, $value, $type);
    }

    public function fetchAll($mode = \PDO::FETCH_BOTH, ...$args): array
    {
        return $this->fixture->fetchAll($mode);
    }

    #[\ReturnTypeWillChange]
    public function fetch($mode = \PDO::FETCH_BOTH, $orientation = \PDO::FETCH_ORI_NEXT, $offset = 0)
    {
        return $this->fixture->fetch($mode);
    }

    #[\ReturnTypeWillChange]
    public function fetchColumn($column = 0)
    {
        return $this->fixture->fetchColumn();
    }

    public function closeCursor(): bool
    {
        return $this->fixture->closeCursor();
    }
}

/**
 * Give checkout tests a PDO connection for the image-files lock while
 * retaining the fixture's SQL responses and statement log.
 */
function hostlessUsePdoImageLock(FogFakeDb $db): void
{
    $db->rawConnection = new class($db->pdo) extends \PDO {
        /** @var FogFakePdo */
        private $fixture;

        public function __construct(FogFakePdo $fixture)
        {
            $this->fixture = $fixture;
        }

        public function query($query, ?int $fetchMode = null, ...$args): HostlessImageLockStatement
        {
            return new HostlessImageLockStatement($this->fixture->query($query));
        }

        public function prepare($query, $options = []): HostlessImageLockStatement
        {
            return new HostlessImageLockStatement($this->fixture->prepare($query));
        }
    };
}

/**
 * One full `tasks` row as the joined load query returns it.
 *
 * @param array $over columns to override
 *
 * @return array
 */
function hostlessRow(array $over = [])
{
    return array_merge(
        [
            'taskID' => 7,
            'taskName' => 'Unregistered - aa:bb:cc:dd:ee:ff',
            'taskCheckIn' => null,
            'taskHostID' => null,
            'taskStateID' => TaskState::getQueuedState(),
            'taskCreateTime' => '2026-11-27 10:00:00',
            'taskCreateBy' => 'menuuser',
            'taskForce' => 0,
            'taskScheduledStartTime' => null,
            'taskTypeID' => 1,
            'taskPCT' => 0,
            'taskBPM' => '',
            'taskTimeElapsed' => '',
            'taskTimeRemaining' => '',
            'taskDataCopied' => '',
            'taskPercentText' => '',
            'taskDataTotal' => '',
            'taskNFSGroupID' => 2,
            'taskNFSMemberID' => 3,
            'taskNFSFailures' => 0,
            'taskLastMemberID' => 3,
            'taskShutdown' => 0,
            'taskPassreset' => '',
            'taskIsDebug' => 0,
            'taskImageID' => 5,
            'taskWOL' => 0,
            'taskBypassBitlocker' => 0,
            'taskDiskSelect' => 0,
            'taskStateChangedTime' => null,
            'taskMAC' => 'aa:bb:cc:dd:ee:ff',
            'taskTokenHash' => str_repeat('0', 64),
            // The joined image, so Task::getImage() is valid.
            'imageID' => 5,
            'imageName' => 'win11-base',
            'imagePath' => 'win11-base',
            'imageTypeID' => 1,
            'imageOSID' => 1,
            'imagePartitionTypeID' => 1,
            'imageArchID' => 1,
            'imageSize' => '',
            'imageEnabled' => 1,
            'imageToReplicate' => 1,
        ],
        $over
    );
}

/**
 * Builds the responder for a set of tasks.
 *
 * `$tasks` is by reference so a test can change a row (state, MAC) between
 * calls. Every statement the responder sees is appended to `$seen` as
 * [sql, params], so a test can assert on what was written.
 *
 * @param array $tasks task rows keyed by taskID, from hostlessRow()
 * @param array $seen  receives every [sql, params]
 *
 * @return callable for FogFakeDb::$responder
 */
function hostlessResponder(array &$tasks, array &$seen)
{
    return function ($sql, $params) use (&$tasks, &$seen) {
        $params = (array)$params;
        $seen[] = [$sql, $params];

        // BootToken::taskFor(): the token, the NULL host, the states, the MAC.
        if (false !== strpos($sql, '`taskTokenHash` = :hash')) {
            $states = [];
            if (preg_match('/`taskStateID` IN \(([0-9,]+)\)/', $sql, $m)) {
                $states = array_map('intval', explode(',', $m[1]));
            }
            $exact = null;
            if (preg_match('/`taskStateID` = :state/', $sql)) {
                $exact = (int)$params[':state'];
            }
            $macs = [];
            foreach ($params as $key => $value) {
                if (0 === strpos($key, ':mac')) {
                    $macs[] = $value;
                }
            }
            $out = [];
            krsort($tasks);
            foreach ($tasks as $row) {
                if (($row['taskTokenHash'] ?? '') !== ($params[':hash'] ?? null)) {
                    continue;
                }
                if (false !== strpos($sql, '`taskHostID` IS NULL')
                    && null !== $row['taskHostID']
                ) {
                    continue;
                }
                if (null !== $exact && (int)$row['taskStateID'] !== $exact) {
                    continue;
                }
                if ([] !== $states
                    && !in_array((int)$row['taskStateID'], $states, true)
                ) {
                    continue;
                }
                if (!in_array($row['taskMAC'], $macs, true)) {
                    continue;
                }
                $out[] = ['taskID' => $row['taskID']];
                break;
            }
            return $out;
        }

        // TaskManager::lockLive(): the tasks that have not ended (#3436).
        if (preg_match(
            '/^SELECT `taskID`, `taskHostID` FROM `tasks` WHERE `taskID` IN'
            . ' \(([0-9,]+)\) AND `taskStateID` IN \(([0-9,]+)\) FOR UPDATE$/',
            $sql,
            $m
        )) {
            $out = [];
            foreach (explode(',', $m[1]) as $id) {
                $row = $tasks[(int)$id] ?? null;
                if (null !== $row
                    && in_array((string)$row['taskStateID'], explode(',', $m[2]), true)
                ) {
                    $out[] = [
                        'taskID' => $row['taskID'],
                        'taskHostID' => $row['taskHostID']
                    ];
                }
            }
            return $out;
        }

        // Task::load(): the joined row of one task.
        if (0 === strpos($sql, 'SELECT `tasks`.*')
            && false !== strpos($sql, 'WHERE `taskID`=:id')
        ) {
            return $tasks[(int)$params[':id']] ?? [];
        }
        // Image::load(): a landing reads the image again (#3532). The task
        // row holds the joined image.
        if (0 === strpos($sql, 'SELECT `images`.*')
            && false !== strpos($sql, 'WHERE `imageID`=:id')
        ) {
            foreach ($tasks as $row) {
                if ((int)($row['imageID'] ?? 0) === (int)$params[':id']) {
                    return $row;
                }
            }
            return [];
        }
        // TaskType::load(): isImagingTask() reads the id, so the row has to
        // exist for `new TaskType($id)` to be a deploy at all.
        if (false !== strpos($sql, 'FROM `taskTypes`')
            && false !== strpos($sql, 'WHERE `ttID`=:id')
        ) {
            return [
                'ttID' => (int)$params[':id'],
                'ttName' => 'Deploy',
                'ttIcon' => 'download',
            ];
        }
        return null;
    };
}

/**
 * The report token of a second host's active task (#2549).
 *
 * The report-token tests post it with the first host's MAC. It is valid for
 * host 13's task 99, so only a check scoped to the posting host's own task
 * refuses it.
 */
const OTHER_HOST_REPORT_TOKEN = 'b0b1b2b3b4b5b6b7b8b9babbbcbdbebfb0b1b2b3b4b5b6b7b8b9babbbcbdbebf';

/**
 * Answers the rows of the second host and its task, or null.
 *
 * Host 13 has task 99 in progress, and the task holds the hash of
 * OTHER_HOST_REPORT_TOKEN. A responder calls this first, so any lookup of a
 * task by that hash, or a load of task 99 or host 13, sees them.
 *
 * @param string $sql    the statement, whitespace collapsed
 * @param array  $params the bound values
 * @param int    $type   the task type of task 99
 *
 * @return array|null
 */
function otherHostReportRows($sql, array $params, $type)
{
    $hash = hash('sha256', OTHER_HOST_REPORT_TOKEN);
    // Built only for a statement it answers: getProgressState() fires a
    // hook, and the hook's own lookup comes back through the responder.
    $row = function () use ($type, $hash) {
        return hostlessRow([
            'taskID' => 99,
            'taskHostID' => 13,
            'taskStateID' => TaskState::getProgressState(),
            'taskTypeID' => $type,
            'taskTokenHash' => '',
            'taskReportTokenHash' => $hash,
        ]);
    };
    // Strict string compare: a loose in_array() would let `true` or "99abc"
    // match an id and over-answer.
    $values = array_map('strval', array_values($params));
    // A lookup scoped to another host must not find host 13's task, or a
    // correct host-scoped check would wrongly accept the token.
    $otherHostScope = false !== strpos($sql, 'taskHostID')
        && !in_array('13', $values, true);
    if (false !== strpos($sql, 'FROM `tasks`')
        && in_array($hash, $values, true)
        && !$otherHostScope
    ) {
        return 0 === strpos($sql, 'SELECT `tasks`.*')
            ? $row()
            : [['taskID' => 99, 'taskHostID' => 13]];
    }
    if (0 === strpos($sql, 'SELECT `tasks`.*') && in_array('99', $values, true)) {
        return $row();
    }
    if (0 === strpos($sql, 'SELECT `hosts`.*') && in_array('13', $values, true)) {
        return ['hostID' => 13, 'hostName' => 'other-13'];
    }
    return null;
}
