<?php
/**
 * The web UI shows 1.8.1-Patches, never the build number, and links a commit
 * only when it is one.
 *
 * Run: php tests/version-label.test.php
 */

declare(strict_types=1);

require __DIR__ . '/../packages/web/src/Util/VersionLabel.php';

use FOG\Util\VersionLabel;

if (!class_exists('Initiator')) {
    class Initiator
    {
        public static function e($value)
        {
            return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
        }
    }
}

$failed = 0;
$check = static function (string $what, $got, $want) use (&$failed): void {
    if ($got !== $want) {
        $failed++;
        fwrite(STDERR, "FAIL: $what: got " . var_export($got, true) . ', want ' . var_export($want, true) . "\n");
    }
};

foreach ([
    ['1.8.1.30', 'Stable', '1.8.1-Stable'],
    ['1.8.1.879', 'Patches', '1.8.1-Patches'],
    ['1.9.0-beta.4672', 'Beta', '1.9.0-Beta'],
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
$check(
    'the version service reply',
    VersionLabel::withoutBuilds('<p>Latest dev-branch version is 1.8.1.879</p><p>beta 1.9.0-beta.4672</p>'),
    '<p>Latest dev-branch version is 1.8.1</p><p>beta 1.9.0-Beta</p>'
);

if ($failed) {
    exit(1);
}
echo "version-label: ok\n";
