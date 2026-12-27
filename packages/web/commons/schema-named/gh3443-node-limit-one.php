<?php
/**
 * Removes the replication limit of 1 Kbps from a storage node (#3972). Until
 * #3443 the installer registered a new node with it, and an image never
 * arrived there. 0 is no limit. Nobody sets 1 on purpose, so only 1 changes.
 */
return [
    'id' => 'gh3443-node-limit-one',
    'requires' => [],
    'run' => function (): array {
        return [
            'UPDATE `nfsGroupMembers` SET `ngmBandwidthLimit` = 0 '
            . 'WHERE `ngmBandwidthLimit` = 1',
        ];
    },
];
