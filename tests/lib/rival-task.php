<?php
/**
 * A Task that lets a second process in while it ends.
 *
 * For tests/task-end-race-db.test.php (#3436). Its own namespace, because
 * FOGController takes the manager from the short class name.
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
