<?php
/**
 * FOS downloads the files of a Firmware Update or a dbx Update task.
 *
 * PHP version 7.4+
 *
 * @category Firmware_Cache
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGBase;
use FOG\Net\FirmwareCache;

/**
 * FOS downloads the files of a Firmware Update task (#2465) or a Secure
 * Boot dbx Update task (#2489).
 *
 * GET ?mac=<mac>&file=<name>&sha256=<hex>. The file is the fwupd metadata
 * (firmware.xml.zst), its signature (firmware.xml.zst.jcat), or a firmware
 * CAB with the SHA-256 the metadata gives for it. The server fetches the
 * file from the LVFS when its cache does not hold it, so the client needs
 * no internet access.
 *
 * POST with mac, file and the boot proof is for the availability task of a
 * temporary maintenance host (#3146). It gets the metadata and its signature
 * only, never a CAB. The proof is in the body, so no access log holds it.
 *
 * Thin on purpose: FirmwareCache decides everything, so a test
 * drives the rules without a web server. The answer is the file, or a 404
 * with an empty body. Unlike firmware.php, this never prints `##`: the
 * body is the file and nothing else.
 *
 * @category Firmware_Cache
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
/*
 * A machine entry point: the caller is FOS, which cannot present a
 * credential. Declared per file -- see Authorization::_hasNoPrincipal().
 */
define('FOG_MACHINE_REQUEST', true);

$fh = null;
try {
    require '../commons/base.inc.php';
    $cache = new FirmwareCache(FirmwareCache::storeDir());
    if ('POST' === ($_SERVER['REQUEST_METHOD'] ?? '')) {
        $fh = $cache->openMaintenanceMetadata(
            (string)filter_input(INPUT_POST, 'mac'),
            (string)filter_input(INPUT_POST, 'file'),
            (string)filter_input(INPUT_POST, \FOG\TaskHandling\BootToken::FIELD)
        );
    } else {
        $fh = $cache->openResolved(
            (string)filter_input(INPUT_GET, 'mac'),
            (string)filter_input(INPUT_GET, 'file'),
            (string)filter_input(INPUT_GET, 'sha256')
        );
    }
} catch (\Throwable $e) {
    $line = 'FOG: firmware cache request failed: ' . $e->getMessage();
    if (class_exists(FOGBase::class, false)) {
        FOGBase::logFault($line);
    } else {
        error_log($line);
    }
}

// base.inc.php buffers the output through Initiator::sanitizeOutput(),
// which collapses whitespace. The file must reach FOS byte for byte, so
// every buffer is closed before the answer.
while (ob_get_level() > 0) {
    ob_end_clean();
}
// One open file for the length and the body: a refresh that renames a new
// file into place between a filesize() and a readfile() would send the old
// length with the new bytes.
if (null === $fh) {
    http_response_code(404);
    exit;
}
header('Content-Type: application/octet-stream');
header('Content-Length: ' . fstat($fh)['size']);
fpassthru($fh);
fclose($fh);
exit;
