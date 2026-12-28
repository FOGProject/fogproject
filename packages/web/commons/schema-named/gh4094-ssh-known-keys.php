<?php
/**
 * The SSH host key that FOG saw at the first sign-in to a node that reports
 * none, and the last one that it refused (ADR 0070). FOG\Net\SshKnownKeys reads
 * and writes it.
 *
 * No grant and no view: only the main server signs in to a node.
 */
return [
    'id' => 'gh4094-ssh-known-keys',
    'requires' => [],
    'run' => function (): array {
        $tables = (require dirname(__DIR__) . '/schema-expected.php')['tables'];
        return [
            $tables['nodeSshKnownKeys']['create'],
            static function () {
                return \FOG\Db\SchemaReconciler::applyConstraints(41);
            },
        ];
    },
];
