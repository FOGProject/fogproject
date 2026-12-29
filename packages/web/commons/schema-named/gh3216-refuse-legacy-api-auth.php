<?php
// FOG_API_REFUSE_LEGACY_AUTH (#3216): a 1/0 flag, off by default. On, the
// REST API answers 401 auth.legacy_refused to Basic auth and to the
// fog-api-token/fog-user-token pair. INSERT IGNORE keeps an administrator's
// value if the step runs again. The description holds no apostrophe: the
// SQL is a single-quoted literal.
return [
    'id' => 'gh3216-refuse-legacy-api-auth',
    'run' => function (): array {
        return [
            "INSERT IGNORE INTO `globalSettings` "
            . "(`settingKey`, `settingDesc`, `settingValue`, "
            . "`settingCategory`) VALUES "
            . "('FOG_API_REFUSE_LEGACY_AUTH','Refuse Basic auth (a user "
            . "name and password) and the fog-api-token and fog-user-token "
            . "headers on the REST API with 401. Clients must send a fog_ "
            . "API token as Authorization: Bearer, or use an OAuth client. "
            . "(Default off)','0','API System')",
        ];
    },
];
