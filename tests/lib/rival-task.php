<?php
/**
 * A Task that lets a second process in while it ends.
 *
 * For tests/task-end-race-db.test.php and tests/task-ends-once-db.test.php
 * (#3436). The second process runs before the locked read, or before the save
 * that follows it. Its own namespace, because FOGController takes the manager
 * from the short class name.
 *
 * Not a test: tests/run-all.sh runs only tests/*.test.*.
 */

namespace OutboxRival;

class Task extends \FOG\Items\Task
{
    /** @var callable|null what the second process does before the row is read */
    public $beforeEnd;

    /** @var callable|null what the second process does before the save */
    public $beforeSave;

    /** @var callable|null what the second process does before a check-in write */
    public $beforeLive;

    /** @var callable|null what the second process does after the first check-in write, once */
    public $afterCheckIn;

    public function taskCheckIn()
    {
        $done = parent::taskCheckIn();
        $rival = $this->afterCheckIn;
        $this->afterCheckIn = null;
        if (null !== $rival) {
            $rival();
        }
        return $done;
    }

    public function saveLive(array $fields, ?callable $also = null)
    {
        if (null !== $this->beforeLive) {
            ($this->beforeLive)();
        }
        return parent::saveLive($fields, $also);
    }

    public function endOnce($stateID, $wire, array $fields = [], ?callable $also = null)
    {
        if (null !== $this->beforeEnd) {
            ($this->beforeEnd)();
        }
        return parent::endOnce($stateID, $wire, $fields, $also);
    }

    public function save()
    {
        if (null !== $this->beforeSave) {
            ($this->beforeSave)();
        }
        return parent::save();
    }
}
