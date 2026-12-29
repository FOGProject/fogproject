<?php

/**
 * The option "Pull all images that this server offers" (#3089), and the source
 * images that it handled. A row with an empty reason was linked once, so the
 * pass does not add it again. Any other reason says why it was not added.
 *
 * An image that is linked now gets its row here, so an unlink before the
 * option is turned on counts too.
 */
return [
    'id' => 'gh3089-pull-all-images',
    'requires' => ['gh2331-remote-receive-bandwidth'],
    'run' => static function (): array {
        $steps = [];
        foreach ([
            'rsPullAll' => 'tinyint(1) NOT NULL DEFAULT 0',
            'rsPullAllUser' => 'int(11) NOT NULL DEFAULT 0',
            'rsPullAllError' => "varchar(255) NOT NULL DEFAULT ''",
        ] as $column => $definition) {
            if (!\FOG\Db\DatabaseManager::getColumns('remoteServers', $column)) {
                $steps[] = "ALTER TABLE `remoteServers` ADD COLUMN `$column` $definition";
            }
        }
        $tables = (require dirname(__DIR__) . '/schema-expected.php')['tables'];
        return array_merge($steps, [
            $tables['remoteImageOffers']['create'],
            'INSERT IGNORE INTO `remoteImageOffers` (`rioRemoteServerID`, `rioRemoteImageID`) '
            . 'SELECT `riRemoteServerID`, `riRemoteImageID` FROM `remoteImages`',
            static function () {
                return \FOG\Db\SchemaReconciler::applyConstraints(43);
            },
        ]);
    },
];
