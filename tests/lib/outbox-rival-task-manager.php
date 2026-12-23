<?php
/**
 * A TaskManager that lets a second process in just before its UPDATE.
 *
 * For tests/webhook-outbox.test.php (#3409). Its own namespace, because
 * FOGManagerController takes the model from the short class name.
 *
 * Not a test: tests/run-all.sh runs only tests/*.test.*.
 */

namespace OutboxRival;

class TaskManager extends \FOG\Managers\TaskManager
{
    /** @var callable|null what the second process does, once */
    public $rival;

    public function update($findWhere = [], $whereOperator = 'AND', $insertData = [])
    {
        $rival = $this->rival;
        $this->rival = null;
        if (null !== $rival) {
            $rival();
        }
        return parent::update($findWhere, $whereOperator, $insertData);
    }
}
