<?php
/**
 * The SSH host keys that FOG saved for an address and port of a node (ADR 0070).
 * nskFingerprint is the key of the first sign-in to a server that reports none,
 * or a key that a user accepted. It is empty when the row is only an offer.
 * nskNewFingerprint is the offer: the last key that FOG refused, or the first
 * key of a report that it held back. FOG\Net\SshKnownKeys reads and writes it.
 *
 * No grant and no view: a storage node cannot read the table.
 */
return [
    'id' => 'gh3995-ssh-known-keys',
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
