<?php

return [
    'id' => 'gh3089-remote-apply-schedule',
    'requires' => ['gh3089-remote-apply'],
    'run' => static function (): array {
        return [(require dirname(__DIR__) . '/schema-expected.php')['tables']['remoteApplySchedules']['create']];
    },
];
