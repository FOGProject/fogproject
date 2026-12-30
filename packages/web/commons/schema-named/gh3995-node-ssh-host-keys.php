<?php
/**
 * The SSH host keys of a storage node, beside the node key that signed them
 * (#3995, ADR 0070). NULL is "not reported": the next run of the installer on
 * the node reports them.
 */
return [
    'id' => 'gh3995-node-ssh-host-keys',
    'requires' => ['gh2974-node-identities'],
    'run' => function (): array {
        // @phpstan-ignore outOfClass.self
        $db = self::$DB;
        return [
            static function () use ($db) {
                // The reconcile at step 290 may have added the column.
                if (\FOG\Db\DatabaseManager::getColumns('nodeIdentities', 'niSshHostKeys') > 0) {
                    return true;
                }
                $res = $db->query(
                    'ALTER TABLE `nodeIdentities` '
                    . 'ADD COLUMN `niSshHostKeys` text NULL DEFAULT NULL'
                );
                return false === $res->error ? true : (string)$db->error;
            },
        ];
    },
];
