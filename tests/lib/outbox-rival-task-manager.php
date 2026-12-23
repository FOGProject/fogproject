<?php
/**
 * A TaskManager that lets a second process in just before its locked read, or
 * just before its UPDATE.
 *
 * For tests/task-end-race-db.test.php (#3409) and
 * tests/task-ends-once-db.test.php (#3436). Its own namespace, because
 * FOGManagerController takes the model from the short class name.
 *
 * Not a test: tests/run-all.sh runs only tests/*.test.*.
 */

namespace OutboxRival;

class TaskManager extends \FOG\Managers\TaskManager
{
    /** @var callable|null what the second process does, once */
    public $rival;

    /** @var int how many times the UPDATE was tried */
    public $tries = 0;

    /** @var callable|null what the second process does before the locked read, once */
    public $beforeLock;

    public function lockLive($taskIDs)
    {
        $rival = $this->beforeLock;
        $this->beforeLock = null;
        if (null !== $rival) {
            $rival();
        }
        return parent::lockLive($taskIDs);
    }

    public function update($findWhere = [], $whereOperator = 'AND', $insertData = [])
    {
        $this->tries++;
        $rival = $this->rival;
        $this->rival = null;
        if (null !== $rival) {
            $rival();
        }
        return parent::update($findWhere, $whereOperator, $insertData);
    }
}
