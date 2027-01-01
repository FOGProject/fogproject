<?php
/**
 * Published FOG versions for the version information page.
 *
 * PHP version 7.4+
 */

use FOG\Auth\Authorization;
use FOG\Base\FOGCore;
use FOG\Util\UpdateInformation;
use FOG\Util\VersionLabel;

require '../commons/base.inc.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit;
}
FOGCore::checkAuthAndCSRF();
Authorization::requirePagePermission('about', 'version');
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$labels = [
    'Stable' => _('Stable'),
    'Patches' => _('Patches'),
    'Release Candidate' => _('Release Candidate'),
    'Beta' => _('Beta'),
];
$rows = [];
// Without the generated file System.php has only the release base, even on
// a development checkout. There is no reliable installed build to compare.
$installedBuild = UpdateInformation::hasLocalBuild();
// api.github.com allows 60 unauthenticated requests an hour per address, and
// the Kernel and initrd catalog shares that budget. A failed lookup is not kept.
$versions = UpdateInformation::cached(
    'channel-versions',
    static function () {
        return UpdateInformation::channelVersions([UpdateInformation::class, 'fetchUpstream']);
    },
    static function ($value) {
        return is_array($value) && !in_array('', $value, true);
    }
);
$commits = UpdateInformation::cached(
    'channel-commits',
    static function () {
        return UpdateInformation::channelCommits([UpdateInformation::class, 'fetchUpstream']);
    },
    static function ($value) {
        return is_array($value) && $value !== [];
    }
);
foreach ($versions as $channel => $version) {
    $status = '';
    if ($version !== null && $version !== '') {
        $comparison = $installedBuild
            ? UpdateInformation::compareChannel(FOG_VERSION, FOG_CHANNEL, $version, $channel)
            : null;
        // A null comparison has two causes. A build or version that does not
        // parse is unavailable. Two parsed versions of different families
        // (release against beta) are not comparable, and show no status. A
        // release candidate is no update for a server that is not on one.
        if ($comparison === null) {
            if (!$installedBuild
                || UpdateInformation::comparisonKey(FOG_VERSION, FOG_CHANNEL) === null
                || UpdateInformation::comparisonKey($version, $channel) === null
            ) {
                $status = _('Version comparison unavailable');
            }
        } elseif ($comparison < 0) {
            $status = _('Update available');
        }
    }
    $rows[] = [
        'channel' => $labels[$channel],
        'key' => $version === null ? null : UpdateInformation::comparisonKey($version, $channel),
        'version' => $version === ''
            ? _('Unavailable')
            : ($version === null ? _('Not published') : VersionLabel::label($version, $channel)),
        'commit' => $version === '' || $version === null ? '' : ($commits[$channel] ?? ''),
        'status' => $status,
        'command' => UpdateInformation::updateCommand($channel),
    ];
}
echo json_encode(['rows' => $rows]);
