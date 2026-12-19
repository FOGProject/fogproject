<?php
/**
 * Published FOG versions for the version information page.
 *
 * PHP version 7.4+
 */

use FOG\Auth\Authorization;
use FOG\Base\FOGCore;
use FOG\Util\UpdateInformation;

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

$stable = UpdateInformation::branchVersion([UpdateInformation::class, 'fetchUpstream'], 'stable');
$comparison = UpdateInformation::compareRelease(FOG_VERSION, $stable);
echo json_encode([
    'rows' => [[
        'channel' => _('Stable'),
        'version' => $stable !== '' ? $stable : _('Unavailable'),
        'status' => $stable === '' ? '' : (
            $comparison === null ? _('Version comparison unavailable') :
            ($comparison < 0 ? _('Update available') : '')
        ),
    ]],
]);
