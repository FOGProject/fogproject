<?php
/**
 * What each system of a host last reported for a client certificate (#4440,
 * ADR 0073): one row for each host, system and certificate. The result has its
 * own table, because a grant from a group or a bundle has no host row.
 */
return [
    'id' => 'gh4440-certificate-status',
    'requires' => ['gh4440-certificates'],
    'run' => function (): array {
        $tables = (require dirname(__DIR__) . '/schema-expected.php')['tables'];
        return [$tables['certificateStatus']['create']];
    },
];
