<?php

namespace FogBootOrderFixture;

use FOG\Route;
use FOG\StubModel;
use FOG\StubTask;

class Database extends \FOG\PDODB
{
    public static function readOrFail(callable $read)
    {
        return $read();
    }
}

class TaskState
{
    public static function getCheckedInState(): int
    {
        return 2;
    }

    public static function getProgressState(): int
    {
        return 3;
    }

    public static function getLiveStates(): array
    {
        return [0, 1, 2, 3];
    }
}

class Task extends StubTask
{
    public function __construct($rowOrID = [])
    {
        if (is_int($rowOrID)) {
            $rowOrID = (array)Route::getItem('task', $rowOrID);
        }
        parent::__construct($rowOrID);
    }

    public function isDeploy(): bool
    {
        return $this->getTaskType()->isDeploy();
    }
}

class_alias(Database::class, 'FOG\\Db\\PDODB');
class_alias(TaskState::class, 'FOG\\Items\\TaskState');
class_alias(StubModel::class, 'FOG\\Items\\SnapinJob');
class_alias(Task::class, 'FOG\\Items\\Task');
