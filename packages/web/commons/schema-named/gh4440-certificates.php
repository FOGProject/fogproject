<?php
/**
 * The CA certificates that an administrator uploads for the computers (#4440,
 * ADR 0073). certDer is the certificate in base64. The other fields are what
 * FOG read from it, and FOG\Items\Certificate writes the table. A private key
 * never comes here.
 */
return [
    'id' => 'gh4440-certificates',
    'requires' => [],
    'run' => function (): array {
        $tables = (require dirname(__DIR__) . '/schema-expected.php')['tables'];
        return [$tables['certificates']['create']];
    },
];
