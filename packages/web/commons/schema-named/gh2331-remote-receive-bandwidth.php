<?php

// Existing peers stay unlimited. The named steps run after positional step 563,
// which creates the remoteServers table.
return [
    'id' => 'gh2331-remote-receive-bandwidth',
    'requires' => [],
    'run' => static function (): array {
        if (\FOG\Db\DatabaseManager::getColumns('remoteServers', 'rsReceiveBandwidth')) {
            return [];
        }
        return [
            'ALTER TABLE `remoteServers` ADD COLUMN `rsReceiveBandwidth` int(11) NOT NULL DEFAULT 0',
        ];
    },
];
