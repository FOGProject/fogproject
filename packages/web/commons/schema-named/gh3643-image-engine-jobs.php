<?php
// The jobs that delete the files of an image and then change its imaging
// engine (#3643). An image has a row here exactly while imageDataState is 2.
return [
    'id' => 'gh3643-image-engine-jobs',
    'requires' => ['gh3643-image-data-state'],
    'run' => static function (): array {
        return [(require dirname(__DIR__) . '/schema-expected.php')['tables']['imageEngineJobs']['create']];
    },
];
