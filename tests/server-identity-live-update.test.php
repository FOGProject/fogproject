<?php
/**
 * Saving FOG_SERVER_LABEL or FOG_SERVER_COLOR updates the header in place
 * (#3135). Source check, no database: the page serves the identity, the
 * shell carries the label the title was built with, and the settings JS
 * updates the badge, the stripe and the title after a save.
 *
 * Usage: php tests/server-identity-live-update.test.php
 */
$repo = dirname(__DIR__);
$page = file_get_contents($repo . '/packages/web/src/Pages/FOGConfigurationPage.php');
$js = file_get_contents($repo . '/packages/web/management/js/fog/about/fog.about.settings.js');
$shell = file_get_contents($repo . '/packages/web/management/other/index.php');
$fails = [];
$check = function ($name, $ok) use (&$fails) {
    if (!$ok) {
        $fails[] = $name;
    }
};
$check('page serves identity', (bool)preg_match('/function serverIdentityJson\(\).*?FOGPage::serverIdentity\(\).*?textColor/s', $page));
$check('shell carries data-label', strpos($shell, 'fog-server-identity" data-label=') !== false);
$check('js fetches identity', strpos($js, "'&sub=serverIdentityJson'") !== false);
$check('js handles label and color', strpos($js, 'FOG_SERVER_LABEL') !== false && strpos($js, 'FOG_SERVER_COLOR') !== false);
// A setting input carries its key in id and its row id in name ("4416"),
// so the match must read the id. Reading name never fired.
$refresh = preg_match('/function refreshServerIdentity\(el\) \{(.*?)\n  \}/s', $js, $m) ? $m[1] : '';
$check('js matches the setting key by id', strpos($refresh, 'el.id') !== false && strpos($refresh, "attr('name')") === false);
$check('js updates stripe', strpos($js, "border-top") !== false);
$check('js updates title', strpos($js, 'document.title =') !== false);
$check('js removes badge', strpos($js, '$badge.remove()') !== false);
if ($fails) {
    foreach ($fails as $f) {
        fwrite(STDERR, "FAIL: $f\n");
    }
    exit(1);
}
echo "PASS: server-identity-live-update\n";
