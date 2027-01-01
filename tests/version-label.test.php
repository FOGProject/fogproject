<?php
/**
 * The web UI shows 1.8.1-Patches, never the build number, and links a commit
 * only when it is one.
 *
 * Run: php tests/version-label.test.php
 */

declare(strict_types=1);

require __DIR__ . '/../packages/web/commons/init.php';
require __DIR__ . '/../packages/web/src/Util/VersionLabel.php';

use FOG\Util\VersionLabel;

$failed = 0;
$check = static function (string $what, $got, $want) use (&$failed): void {
    if ($got !== $want) {
        $failed++;
        fwrite(STDERR, "FAIL: $what: got " . var_export($got, true) . ', want ' . var_export($want, true) . "\n");
    }
};

$candidate = (new \ReflectionClassConstant(VersionLabel::class, 'CANDIDATE_RELEASE'))->getValue();

foreach ([
    ['1.8.1.30', 'Stable', '1.8.1-Stable'],
    ['1.8.1.879', 'Patches', '1.8.1-Patches'],
    // This release has a candidate, so its working branch is the patch line of it.
    ["$candidate-beta.4672", 'Beta', "$candidate-RC-Patches"],
    ['1.99.0-beta.8000', 'Beta', '1.99.0-Beta'],
    ['1.9.0-feature.12', 'Feature', '1.9.0-Feature'],
    ['1.9.0.12', 'Patches', '1.9.0-Patches'],
    ['1.10.0-feature.12', 'Feature', '1.10.0-Feature'],
    ['1.8.1', 'Stable', '1.8.1'],
    ['1.9.0-RC-2', 'Release Candidate', '1.9.0-RC-2'],
    ['1.8.1.879', '', '1.8.1'],
    ['unknown', 'Beta', 'unknown'],
] as [$version, $channel, $want]) {
    $check("$version on '$channel'", VersionLabel::label($version, $channel), $want);
}

$commit = str_repeat('a1b2c3d4', 5);
$html = VersionLabel::html('1.8.1.879', 'Patches', $commit, '1798135617');
$check('the date', strpos($html, '2026-12-24') !== false, true);
$check('the link', strpos($html, 'fogproject/commit/' . $commit . '"') !== false, true);
$check('no build number', strpos($html, '879') === false, true);
$check('an unfilled archive placeholder', VersionLabel::html('1.8.1', 'Stable', '$Format:%H$', '$Format:%ct$'), '1.8.1');
$check('a hostile node', VersionLabel::html('<b>', '', '"><script>', '1'), '&lt;b&gt;');

// A release candidate writes its version into System.php. CANDIDATE_RELEASE must
// name the same release, or its working-* branch still reads Beta.
$system = (string)file_get_contents(__DIR__ . '/../packages/web/src/Base/System.php');
$check('System.php has a version', preg_match("/define\('FOG_VERSION', '([^']+)'\);/", $system, $found), 1);
if (preg_match('/\A([0-9]+\.[0-9]+\.[0-9]+)-RC-[0-9]+\z/', $found[1] ?? '', $rc)) {
    $check('CANDIDATE_RELEASE in src/Util/VersionLabel.php, on a release candidate', $candidate, $rc[1]);
}

if ($failed) {
    exit(1);
}
echo "version-label: ok\n";
