<?php
/**
 * The failed sign-in limit covers the web sign-in form too (#3633), and the
 * three settings say so. Only settingDesc changes, never a value. The
 * descriptions hold no apostrophe: each is a single-quoted SQL literal.
 */
return [
    'id' => 'gh3633-sign-in-limit-text',
    'requires' => [],
    'run' => function (): array {
        $texts = [
            'FOG_API_RATE_LIMIT_ENABLED' => 'Limit how fast one caller can use '
                . 'the REST API. A request over a limit gets 429 with a '
                . 'Retry-After header. The fog-agent channel is never limited. '
                . 'Requests of the web interface are never limited, only failed '
                . 'sign-ins. (Default on)',
            'FOG_API_AUTH_FAIL_LIMIT' => 'Failed sign-ins from one IP address '
                . 'with the same credential or user name in each window before '
                . 'the next one gets 429 without a test of the credential. This '
                . 'covers the REST API and the web sign-in form, which share the '
                . 'count for a user name. Only a presented credential that is '
                . 'refused counts. FOG_API_AUTH_FAIL_LIMIT=0 disables the failed '
                . 'sign-in limit; the window is at least 1 second. (Default 20)',
            'FOG_API_AUTH_FAIL_WINDOW' => 'Seconds in the failed sign-in window '
                . 'of the REST API and the web sign-in form. '
                . 'FOG_API_AUTH_FAIL_LIMIT=0 disables the failed sign-in limit; '
                . 'the window is at least 1 second. (Default 300)',
        ];
        $sql = [];
        foreach ($texts as $key => $text) {
            $sql[] = "UPDATE `globalSettings` SET `settingDesc` = '$text' "
                . "WHERE `settingKey` = '$key'";
        }

        return $sql;
    },
];
