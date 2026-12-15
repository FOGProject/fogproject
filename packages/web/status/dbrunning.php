<?php
/**
 * Checks the database is running
 *
 * PHP version 7.4+
 *
 * @category Dbrunning
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGBase;
use FOG\Base\FOGCore;
use FOG\Db\DatabaseManager;
use FOG\Items\Schema;
use FOG\Router\HTTPResponseCodes;

/**
 * Checks the database is running
 *
 * @category Dbrunning
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
require '../commons/base.inc.php';
header('Content-type: application/json');
ignore_user_abort(true);
set_time_limit(0);
$link = DatabaseManager::getLink();
$redirect = false;
if ($link) {
    $redirect = (new Schema(1))
        ->get('version') == FOG_SCHEMA
        && FOGBase::schemaIsCurrent();
}
$ret = [
    'running' => (bool)$link,
    'redirect' => (bool)$redirect,
];
/**
 * When the database is unreachable, expose the underlying connection error
 * (e.g. SQLSTATE[HY000] [2002] Permission denied) so the cause is diagnosable.
 * The message is sanitized by connectError() -- the SQLSTATE/reason is kept
 * while identifiers (db user/host/name) are redacted -- so it is safe to
 * return even though this page is reachable pre-authentication.
 */
if (!$link) {
    $ret['error'] = DatabaseManager::getDB()->connectError();
    // A full disk is the usual reason a local database stopped. Name it, so
    // "Connection refused" does not read the same as a stopped service.
    $diskNote = DatabaseManager::fullDiskNote();
    if ('' !== $diskNote) {
        $ret['error'] .= '; ' . $diskNote;
    }
}
http_response_code(
    $ret['running'] ?
    HTTPResponseCodes::HTTP_SUCCESS :
    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
);
$ret = json_encode($ret);
echo $ret;
exit;
