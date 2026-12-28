<?php

return [
    'id' => 'gh3089-host-snapin-apply',
    'requires' => ['gh3089-remote-snapin-pick'],
    'run' => static function (): array {
        $columns = \FOG\Db\DatabaseManager::tableColumns('snapinAssoc');
        $statements = [];
        if (!in_array('saremoteorigin', $columns, true)) {
            $statements[] = "ALTER TABLE `snapinAssoc` ADD COLUMN `saRemoteOrigin` char(32) NOT NULL DEFAULT ''";
        }
        if (!in_array('saremotesnapin', $columns, true)) {
            $statements[] = 'ALTER TABLE `snapinAssoc` ADD COLUMN `saRemoteSnapin` int(11) NOT NULL DEFAULT 0';
        }
        return $statements;
    },
];
