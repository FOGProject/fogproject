<?php
/**
 * A 1/0 switch on FOG Settings is a checkbox.
 *
 * A setting the schema seeds with 0 or 1 is either in the checkbox map of
 * FOGConfigurationPage::_settingsMeta() or in the list below, with the reason.
 * So a new switch cannot be left as a text box by accident.
 *
 * The seeds come from the text of the schema files, so the test also checks
 * that it can still read them.
 *
 * Usage: php tests/settings-switches-are-checkboxes.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('settings-switches-are-checkboxes');
FogTestHarness::fakeDb();
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

$t = new FogChecks();

/*
 * The seeds. Every literal of one array element is joined into one statement,
 * and a variable or a constant inside it reads as "?".
 */
$commons = dirname(__DIR__) . '/packages/web/commons';
$files = array_merge(
    [$commons . '/schema.php', $commons . '/schema-named.php'],
    glob($commons . '/schema-named/*.php')
);
$seeds = [];
$unread = [];
$nameless = 0;
$quoted = "'((?:[^'\\\\]|\\\\.|'')*)'";
foreach ($files as $file) {
    $statements = [];
    $text = '';
    $gap = false;
    foreach (token_get_all(file_get_contents($file)) as $token) {
        $id = is_array($token) ? $token[0] : $token;
        if (in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, '.'], true)) {
            continue;
        }
        if (T_CONSTANT_ENCAPSED_STRING === $id || T_ENCAPSED_AND_WHITESPACE === $id) {
            $body = $token[1];
            if (T_CONSTANT_ENCAPSED_STRING === $id) {
                $body = substr($body, 1, -1);
            }
            $body = "'" === $token[1][0]
                ? str_replace(['\\\\', "\\'"], ['\\', "'"], $body)
                : preg_replace('/\\\\(["\\\\$])/', '$1', $body);
            $text .= ($gap && '' !== $text ? '?' : '') . $body;
            $gap = false;
        } elseif (',' === $id || ';' === $id) {
            $statements[] = $text;
            $text = '';
            $gap = false;
        } else {
            $gap = true;
        }
    }
    $statements[] = $text;
    foreach ($statements as $sql) {
        if (!preg_match('/INSERT\s+(IGNORE\s+)?INTO\s+`?globalSettings`?[\s(]/i', $sql)) {
            continue;
        }
        // A copy of a row under a name the step works out.
        $nameless += substr_count($sql, "VALUES ('?'");
        preg_match_all(
            "/(?:\\(|SELECT)\\s*'([A-Z0-9_]+)'\\s*,\\s*$quoted\\s*,\\s*"
            . "(?:$quoted|(\\d+))\\s*,\\s*$quoted/s",
            $sql,
            $rows,
            PREG_SET_ORDER
        );
        foreach ($rows as $row) {
            $seeds[$row[1]][] = '' !== $row[4] ? $row[4] : $row[3];
        }
        preg_match_all("/(?:\\(|SELECT)\\s*'([A-Z][A-Z0-9_]{5,})'\\s*,\\s*'/", $sql, $named);
        $unread = array_merge($unread, array_diff($named[1], array_column($rows, 1)));
    }
}
sort($unread);

// Their values are SQL expressions. None is a switch.
$computed = ['FOG_AGENT_UPDATE_MODE', 'FOG_TASKLOG_RETENTION_DAYS', 'FOG_UUID'];
$t->check(
    'every other seeded setting can be read: ' . implode(', ', array_diff($unread, $computed)),
    $computed === $unread
);
// The two replicator switches of the old retirement steps.
$t->check('no new seed hides its name: ' . $nameless, 2 === $nameless);

/*
 * The page.
 */
$page = (new \ReflectionClass(\FOG\Pages\FOGConfigurationPage::class))
    ->newInstanceWithoutConstructor();
$meta = new \ReflectionMethod($page, '_settingsMeta');
$meta->setAccessible(true);
$checkbox = $meta->invoke($page)['checkbox'];

// These switches have no seed to read: two were renamed, and one is inserted
// under a name the step works out.
$unseeded = [
    'FOG_FORMAT_FLAG_IN_GUI', 'FOG_HOST_LOOKUP', 'SYNCREPLICATORIMAGESENABLED'
];
$missing = array_keys(array_diff_key($checkbox, $seeds));
sort($missing);
$t->check(
    'the seed of every other checkbox is found: ' . implode(', ', array_diff($missing, $unseeded)),
    [] === array_diff($missing, $unseeded)
);

$number = 'a number';
$gone = 'a later step removes it';
$emptyIsOn = 'its reader takes an empty value as on';
$notCheckbox = [
    'FOG_AES_ENCRYPT' => $gone,
    'FOG_API_TOKEN_MAX_DAYS' => $number,
    'FOG_AUDIT_RETENTION_DAYS' => $number,
    'FOG_BANDWIDTH_TIME' => $number,
    'FOG_CLIENT_AUTOLOGOFF_MIN' => $number,
    'FOG_CLIENT_CLIENTUPDATER_ENABLED' => $gone,
    'FOG_CLIENT_DIRECTORYCLEANER_ENABLED' => $gone,
    'FOG_CLIENT_DISPLAYMANAGER_ENABLED' => $gone,
    'FOG_CLIENT_GREENFOG_ENABLED' => $gone,
    'FOG_CLIENT_PRINTERMANAGER_DEFAULT_LEVEL' => 'a level: 0, 1 or 2',
    'FOG_CLIENT_USERCLEANUP_ENABLED' => $gone,
    'FOG_DATA_RETURNED' => $number,
    'FOG_DISKHEALTH_RETENTION_DAYS' => $number,
    'FOG_FIRMWARE_MAINTENANCE_SITE' => 'a serving site ID, or 0 when no site is configured',
    'FOG_FIRMWARE_MAX_CONCURRENT' => $number,
    'FOG_HISTORY_RETENTION_DAYS' => $number,
    'FOG_HOST_LOCKUP' => 'renamed to FOG_HOST_LOOKUP',
    'FOG_IMAGE_COMPRESSION_FORMAT_DEFAULT' => 'one of a list of formats',
    'FOG_IMAGINGLOG_RETENTION_DAYS' => $gone,
    'FOG_INACTIVITY_TIMEOUT' => $number,
    'FOG_KEY_SEQUENCE' => $number,
    'FOG_LEGACY_FLAG_IN_GUI' => 'renamed to FOG_FORMAT_FLAG_IN_GUI',
    'FOG_MULTICAST_ADDRESS' => 'an address, or 0',
    'FOG_MULTICAST_PORT_OVERRIDE' => $number,
    'FOG_NETDISCOVERY_HISTORY_RETENTION_DAYS' => $number,
    'FOG_NEW_CLIENT' => $gone,
    'FOG_QUICKREG_GROUP_ASSOC' => 'a group id, or 0',
    'FOG_QUICKREG_SYS_NUMBER' => $number,
    'FOG_REAUTH_ON_DELETE' => $gone,
    'FOG_REAUTH_ON_EXPORT' => $gone,
    'FOG_SNAPIN_LIMIT' => $number,
    'FOG_STORAGESCRIPT_HISTORY_RETENTION_DAYS' => $number,
    'FOG_USERTRACKING_COMPAT_WRITE' => $emptyIsOn,
    'FOG_USERTRACKING_RETENTION_DAYS' => $number,
    'FOG_WEBHOOK_ALLOW_PRIVATE' => $emptyIsOn,
    'IMAGEARCHIVEGENERATIONS' => $number,
    'IMAGEREPLICATORGLOBALENABLED' => $gone,
    'IMAGEVERIFYMAXJOBS' => $number,
    'IMAGEVERIFYREADLIMIT' => $number,
    'IMAGEVERIFYVALIDDAYS' => $number,
    'SNAPINREPLICATORGLOBALENABLED' => $gone
];
$switchSeeds = array_filter(
    $seeds,
    function ($values) {
        return (bool)array_intersect($values, ['0', '1']);
    }
);
$boxless = array_keys(array_diff_key($switchSeeds, $checkbox));
sort($boxless);
$listed = array_keys($notCheckbox);
sort($listed);
$t->check(
    'a setting seeded 0 or 1 is a checkbox or is listed with a reason. Neither: '
    . implode(', ', array_diff($boxless, $listed))
    . '. Listed for nothing: ' . implode(', ', array_diff($listed, $boxless)),
    $boxless === $listed
);

$t->finish();
