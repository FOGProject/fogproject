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
        '/git/matching-refs/heads/rc-' => '[{"ref":"refs/heads/rc-1.9.0"},{"ref":"refs/heads/rc-1.10.0-test"},{"ref":"refs/heads/rc-1.8.10"}]',
        '/rc-1.9.0/packages/web/src/Base/System.php' => "define('FOG_VERSION', '1.9.0-RC-2');",
        '/compare/' . UpdateInformation::BETA_BASE . '...working-1.10?per_page=1' => '{"ahead_by":122,"behind_by":3}',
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
        'Release Candidate' => '1.9.0-RC-2',
        'Beta' => '1.10.0-beta.122',
    ]
);
$t->check(
    'the Beta count starts at the same commit as fog-version.sh (#3648)',
    strpos(
        (string)file_get_contents(dirname(__DIR__) . '/.githooks/lib/fog-version.sh'),
        "\nbeta_base=" . UpdateInformation::BETA_BASE . "\n"
    ) !== false
);
$sha = str_repeat('0123456789', 4);
$commits = UpdateInformation::channelCommits(static function () use ($sha): string {
    return json_encode([
        ['ref' => 'refs/heads/dev-branch', 'object' => ['sha' => $sha]],
        ['ref' => 'refs/heads/working-1.10', 'object' => ['sha' => strrev($sha)]],
        ['ref' => 'refs/heads/working-1.9', 'object' => ['sha' => $sha]],
        ['ref' => 'refs/heads/working-1.11-hotfix', 'object' => ['sha' => $sha]],
        ['ref' => 'refs/heads/rc-1.9.2', 'object' => ['sha' => $sha]],
        ['ref' => 'refs/heads/rc-1.9.10', 'object' => ['sha' => strrev($sha)]],
        ['ref' => 'refs/heads/stable', 'object' => ['sha' => '"><script>']],
    ]);
});
$t->check(
    'names the head of dev-branch and of the newest working-X.Y and rc-X.Y.Z, and drops a bad commit',
    $commits === ['Patches' => $sha, 'Release Candidate' => strrev($sha), 'Beta' => strrev($sha)]
);
$t->check(
    'a failed branch lookup names no commit',
    UpdateInformation::channelCommits(static function () { return null; }) === []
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
    'a longer working branch name never replaces the newest working-X.Y beta',
    UpdateInformation::channelVersions($channelFixture([
        '/git/matching-refs/heads/working-' => '[{"ref":"refs/heads/working-1.10"},{"ref":"refs/heads/working-1.10-hotfix"},{"ref":"refs/heads/working-1.9"}]',
    ]))['Beta'] === '1.10.0-beta.122'
);
$t->check(
    'only odd working branches publish no beta rather than a wrong one',
    UpdateInformation::channelVersions($channelFixture([
        '/git/matching-refs/heads/working-' => '[{"ref":"refs/heads/working-1.9-hotfix"}]',
    ]))['Beta'] === ''
);
$t->check(
    'all channel metadata can be unavailable independently of the installed inventory',
    UpdateInformation::channelVersions(static function () { return null; }) === [
        'Stable' => '',
        'Patches' => '',
        'Release Candidate' => '',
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
$candidate = 'Release Candidate';
$t->check(
    'no rc branch, or one that holds the final release, publishes no candidate (#4491)',
    UpdateInformation::channelVersions($channelFixture([
        '/git/matching-refs/heads/rc-' => '[]',
    ]))[$candidate] === null
    && UpdateInformation::channelVersions($channelFixture([
        '/rc-1.9.0/packages/web/src/Base/System.php' => "define('FOG_VERSION', '1.9.0');",
    ]))[$candidate] === null
);
$t->check(
    'a candidate whose version cannot be read is unavailable',
    UpdateInformation::channelVersions($channelFixture([
        '/rc-1.9.0/packages/web/src/Base/System.php' => null,
    ]))[$candidate] === ''
);
foreach ([
    ['1.9.0-RC-2', $candidate, '1.9.0-RC-10', $candidate, -1, 'a newer candidate is an update'],
    ['1.9.0-RC-2', $candidate, '1.9.0-RC-2', $candidate, 0, 'the same candidate is not'],
    ['1.9.0-RC-2', $candidate, '1.9.0', 'Stable', -1, 'the final release is an update'],
    ['1.9.0-RC-2', $candidate, '1.9.0.4', 'Patches', -1, 'so is a patch of it'],
    ['1.9.0-RC-2', $candidate, '1.8.1.1299', 'Stable', 1, 'an older release is not'],
    ['1.9.0', $candidate, '1.9.0.4', 'Stable', -1, 'the rc branch after the release'],
    ['1.8.1.1299', 'Stable', '1.9.0-RC-2', $candidate, null, 'a candidate is not offered to Stable'],
    ['1.8.1.1410', 'Patches', '1.9.0-RC-2', $candidate, null, 'nor to Patches'],
    ['1.9.0-beta.7000', 'Beta', '1.9.0-RC-2', $candidate, null, 'nor to Beta'],
    ['1.8.1.9', 'Stable', '1.8.1.30', 'Stable', -1, 'releases still sort by number'],
] as [$installed, $from, $available, $to, $expected, $what]) {
    $t->check(
        "$installed against $available: $what",
        UpdateInformation::compareChannel($installed, $from, $available, $to) === $expected
    );
}
$t->check(
    'the command of the candidate channel is one that updatefog.sh takes',
    UpdateInformation::updateCommand($candidate) === './updatefog.sh --channel rc --fos-channel latest -y'
);
$remote = UpdateInformation::peerVersions('{"version":"1.9.0-beta.4","channel":"Beta","hasBuild":true,"files":[{"name":"init.xz","role":"init","version":false,"release":"1.9"},{"name":"noise","role":"payload"}]}');
$t->check(
    'a peer without a commit shows the label alone',
    $remote['label'] === '1.9.0-RC-Patches' && $remote['build'] === ['commit' => '', 'date' => '']
);
$withCommit = UpdateInformation::peerVersions(json_encode([
    'version' => '1.8.1.879', 'channel' => 'Patches', 'commit' => $sha, 'commitTime' => '1798135617',
]));
$t->check(
    'a peer that sends its commit shows it',
    $withCommit['label'] === '1.8.1-Patches' && $withCommit['build'] === ['commit' => $sha, 'date' => '2026-12-24']
);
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
// The cache keeps a good value for 900 seconds and never keeps a failed one.
$calls = 0;
$load = static function () use (&$calls) {
    $calls++;
    return ['Stable' => '1.8.1.30', 'Beta' => null];
};
$good = static function ($value) {
    return is_array($value) && !in_array('', $value, true);
};
$cacheFile = static function (): string {
    $files = glob(FOG_CACHE_DIR . '/update-information.*.json');
    return $files[0] ?? '';
};
$clearCache = static function () {
    array_map('unlink', glob(FOG_CACHE_DIR . '/update-information.*') ?: []);
};
if (!is_dir(FOG_CACHE_DIR)) {
    mkdir(FOG_CACHE_DIR, 0700, true);
}
$clearCache();
$first = UpdateInformation::cached('versions', $load, $good);
$second = UpdateInformation::cached('versions', $load, $good);
$t->check(
    'a fresh cached value skips the lookup',
    $calls === 1 && $first === $second && $second['Beta'] === null
    && (fileperms($cacheFile()) & 0777) === 0600
);
$t->check(
    'another key is a separate entry',
    UpdateInformation::cached('other', $load, $good) !== null && $calls === 2
);
foreach (['expired' => time() - 901, 'dated in the future' => time() + 60] as $label => $ts) {
    foreach (glob(FOG_CACHE_DIR . '/update-information.*.json') as $file) {
        file_put_contents($file, json_encode(['ts' => $ts, 'data' => ['Stable' => 'old']]));
    }
    $before = $calls;
    $result = UpdateInformation::cached('versions', $load, $good);
    $t->check("an entry $label is fetched again", $calls === $before + 1 && $result['Stable'] === '1.8.1.30');
}
$clearCache();
$calls = 0;
$failed = static function () use (&$calls) {
    $calls++;
    return ['Stable' => '', 'Beta' => null];
};
UpdateInformation::cached('failed', $failed, $good);
UpdateInformation::cached('failed', $failed, $good);
$t->check('a failed lookup is not stored', $calls === 2 && glob(FOG_CACHE_DIR . '/update-information.*') === []);
file_put_contents(
    FOG_CACHE_DIR . '/update-information.' . hash('sha256', 'poisoned') . '.json',
    json_encode(['ts' => time(), 'data' => ['Stable' => '']])
);
$before = $calls;
UpdateInformation::cached('poisoned', $load, $good);
$t->check('a stored value the check refuses is fetched again', $calls === $before + 1);
$clearCache();
$t->finish();
