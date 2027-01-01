<?php
/**
 * Give each reviewed Agent enrollment decision a version.
 *
 * PHP version 7.4+
 */

use FOG\Db\DatabaseManager;

return [
    'id' => 'gh4171-enrollment-decision-version',
    'run' => static function (): array {
        $steps = [];
        if (!DatabaseManager::getColumns('agentEnrollment', 'aeDecisionVersion')) {
            $steps[] = "ALTER TABLE `agentEnrollment` ADD COLUMN `aeDecisionVersion` varchar(32) NOT NULL DEFAULT ''";
        }
        // Give each existing denial a version before it can be reviewed.
        $steps[] = "UPDATE `agentEnrollment` SET `aeDecisionVersion` = REPLACE(UUID(), '-', '')"
            . " WHERE `aeState` = 'denied' AND `aeDecisionVersion` = ''";
        return $steps;
    },
];
