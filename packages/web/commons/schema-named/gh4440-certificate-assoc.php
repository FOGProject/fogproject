<?php
/**
 * The client certificates that a host grants (#4440, ADR 0073).
 */
return [
    'id' => 'gh4440-certificate-assoc',
    'requires' => ['gh4440-certificates'],
    'run' => function (): array {
        $tables = (require dirname(__DIR__) . '/schema-expected.php')['tables'];
        return [$tables['certificateAssoc']['create']];
    },
];
