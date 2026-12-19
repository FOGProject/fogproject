<?php
/**
 * Version information follows the updater's sources and compares known formats.
 *
 * PHP version 7.4+
 */
require_once __DIR__ . '/lib/fog-test-harness.php';

use FOG\Util\UpdateInformation;

FogTestHarness::boot('update-information');
$t = new FogChecks();
$urls = [];
$legacyOnly = static function (string $url) use (&$urls): ?string {
    $urls[] = $url;
    return strpos($url, '/lib/fog/system.class.php') !== false
        ? "<?php\n    define('FOG_VERSION', '1.8.1.30');"
        : null;
};
$t->check('legacy updater path works', UpdateInformation::branchVersion($legacyOnly, 'stable') === '1.8.1.30');
$t->check('modern path is tried first', substr($urls[0], -strlen('/src/Base/System.php')) === '/src/Base/System.php');
$t->check(
    'offline metadata stays unavailable',
    UpdateInformation::branchVersion(static function () { return null; }, 'stable') === ''
);
$t->check(
    'arbitrary upstream markup is rejected',
    UpdateInformation::branchVersion(static function () { return '<b>1.8.1</b>'; }, 'stable') === ''
);
foreach ([
    ['1.8.1.2', '1.8.1.30', -1],
    ['1.8.1', '1.8.1.0', 0],
    ['1.8.1.30', '1.8.1', 1],
    ['1.9.0-beta.30', '1.8.1', null],
    ['1.8.1-RC-10', '1.8.1', null],
    ['local-1.8.1', '1.8.1', null],
    ['1.8.1', '', null],
] as [$installed, $available, $expected]) {
    $t->check(
        "$installed compared with $available",
        UpdateInformation::compareRelease($installed, $available) === $expected
    );
}

$channelFixture = static function (array $overrides = []): callable {
    $responses = $overrides + [
        '/releases/latest' => '{"tag_name":"1.8.1.30","target_commitish":"stable"}',
        '/dev-branch/packages/web/src/Base/System.php' => "define('FOG_VERSION', '1.8.1');",
        '/compare/1.8.1...dev-branch?per_page=1' => '{"ahead_by":85,"behind_by":0}',
        '/compare/master...dev-branch?per_page=1' => '{"ahead_by":91,"behind_by":0}',
        '/git/matching-refs/heads/working-' => '[{"ref":"refs/heads/working-1.10"},{"ref":"refs/heads/working-1.9"}]',
        '/compare/master...working-1.10?per_page=1' => '{"ahead_by":122,"behind_by":3}',
    ];
    return static function (string $url) use ($responses): ?string {
        foreach ($responses as $suffix => $response) {
            if (substr($url, -strlen($suffix)) === $suffix) {
                return $response;
            }
        }
        return null;
    };
};
$t->check(
    'publishes the stable tag and the native counts for Patches and Beta',
    UpdateInformation::channelVersions($channelFixture()) === [
        'Stable' => '1.8.1.30',
        'Patches' => '1.8.1.85',
        'Beta' => '1.10.0-beta.122',
    ]
);
$t->check(
    'does not use a release from another branch as Stable',
    UpdateInformation::channelVersions($channelFixture([
        '/releases/latest' => '{"tag_name":"1.8.1.85","target_commitish":"dev-branch"}',
    ]))['Stable'] === ''
);
$t->check(
    'counts patches from master only when the release base is not an ancestor',
    UpdateInformation::channelVersions($channelFixture([
        '/compare/1.8.1...dev-branch?per_page=1' => '{"ahead_by":85,"behind_by":1}',
    ]))['Patches'] === '1.8.1.91'
);
$t->check(
    'a failed release comparison never substitutes a different count',
    UpdateInformation::channelVersions($channelFixture([
        '/compare/1.8.1...dev-branch?per_page=1' => null,
    ]))['Patches'] === ''
);
$t->check(
    'distinguishes no published beta from unavailable metadata',
    UpdateInformation::channelVersions($channelFixture([
        '/git/matching-refs/heads/working-' => '[]',
    ]))['Beta'] === null
    && UpdateInformation::channelVersions($channelFixture([
        '/git/matching-refs/heads/working-' => '{"message":"API rate limit exceeded"}',
    ]))['Beta'] === ''
);
$t->check(
    'all channel metadata can be unavailable independently of the installed inventory',
    UpdateInformation::channelVersions(static function () { return null; }) === [
        'Stable' => '',
        'Patches' => '',
        'Beta' => '',
    ]
);
$t->check(
    'orders native beta build numbers numerically',
    UpdateInformation::compareChannel('1.10.0-beta.9', 'Beta', '1.10.0-beta.10', 'Beta') === -1
);
$t->check(
    'does not compare beta, feature and release formats across families',
    UpdateInformation::compareChannel('1.9.0-beta.2', 'Beta', '1.8.1.30', 'Stable') === null
    && UpdateInformation::compareChannel('1.8.1.2', 'Stable', '1.9.0-beta.2', 'Beta') === null
    && UpdateInformation::compareChannel('1.8.1.2', 'Development', '1.8.1.30', 'Stable') === null
);
$remote = UpdateInformation::peerVersions('{"version":"1.9.0-beta.4","channel":"Beta","hasBuild":true,"files":[{"name":"init.xz","role":"init","version":false,"release":"1.9"},{"name":"noise","role":"payload"}]}');
$t->check(
    'peer versions share the comparison key and discard invalid inventory fields',
    $remote !== null && $remote['key'] === UpdateInformation::comparisonKey('1.9.0-beta.4', 'Beta')
    && $remote['files'] === [['name' => 'init.xz', 'version' => '', 'release' => '1.9']]
);
$remote = UpdateInformation::peerVersions('{"version":"1.8.1","channel":"Stable","hasBuild":false}');
$t->check(
    'a peer without a known build remains displayable but cannot signal an update',
    $remote !== null && $remote['version'] === '1.8.1' && $remote['key'] === null && $remote['files'] === []
);
$t->check(
    'invalid remote versions are never used as installed versions',
    UpdateInformation::peerVersions('{"version":42}') === null
    && UpdateInformation::peerVersions('<html>Old remote</html>') === null
);
$t->finish();
