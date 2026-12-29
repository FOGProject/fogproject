<?php
/**
 * The rate limit counts one user or one OAuth client, and not each token
 * (#3216), and the setting says so. Only settingDesc changes, never the value.
 * The description holds no apostrophe: it is a single-quoted SQL literal.
 */
return [
    'id' => 'gh3216-rate-limit-text',
    'requires' => [],
    'run' => function (): array {
        return [
            "UPDATE `globalSettings` SET `settingDesc` = 'Requests per minute "
            . "for one user or OAuth client. 0 turns this limit off. "
            . "(Default 1200)' "
            . "WHERE `settingKey` = 'FOG_API_RATE_LIMIT_PER_MINUTE'",
        ];
    },
];
