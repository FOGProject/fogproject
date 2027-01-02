<?php
/**
 * The client certificates that a group grants (#4440, ADR 0073).
 */
return [
    'id' => 'gh4440-group-certificate-assoc',
    'requires' => ['gh4440-certificates'],
    'run' => function (): array {
        $tables = (require dirname(__DIR__) . '/schema-expected.php')['tables'];
        return [$tables['groupCertificateAssoc']['create']];
    },
];
