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
use FOG\TaskHandling\MaintenanceInventory;
use FOG\Util\FirmwareApproval;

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
 * POST with mac, file and the boot proof serves temporary maintenance tasks
 * (#3146). Availability gets metadata only. An update can request the
 * approval policy, an approved CAB, or a single-use write grant over HTTPS.
 * The proof is in the body, so no access log holds it.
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
$contentType = 'application/octet-stream';
$granted = false;
try {
    require '../commons/base.inc.php';
    $cache = new FirmwareCache(FirmwareCache::storeDir());
    if ('POST' === ($_SERVER['REQUEST_METHOD'] ?? '')) {
        $mac = (string)filter_input(INPUT_POST, 'mac');
        $proof = (string)filter_input(INPUT_POST, \FOG\TaskHandling\BootToken::FIELD);
        $file = (string)filter_input(INPUT_POST, 'file');
        $sha = (string)filter_input(INPUT_POST, 'sha256');
        $version = (string)filter_input(INPUT_POST, 'version');
        $action = (string)filter_input(INPUT_POST, 'action');
        if ($action === 'inventory-metadata') {
            $fh = $cache->openInventoryMetadata(
                $mac,
                $file,
                \FOG\Net\ReportToken::posted(),
                (int)filter_input(INPUT_POST, 'taskid', FILTER_VALIDATE_INT)
            );
        } elseif ($action === '') {
            $fh = $cache->openMaintenanceMetadata($mac, $file, $proof, $sha, $version);
        } elseif ($action === 'policy') {
            $task = MaintenanceInventory::requestTask($mac, $proof);
            if ($task && MaintenanceInventory::mode($task) === MaintenanceInventory::UPDATE) {
                $json = json_encode(FirmwareApproval::hostinfoFields($task, true) + [
                    'recovery' => MaintenanceInventory::hasRecoverySchema() ? 1 : 0,
                    'nvramTask' => (int)$task->get('id'),
                    'nvramScope' => 1,
                ]);
                if (is_string($json) && ($policy = fopen('php://temp', 'w+b')) !== false) {
                    if (fwrite($policy, $json) === strlen($json) && rewind($policy)) {
                        $fh = $policy;
                        $contentType = 'application/json';
                    } else {
                        fclose($policy);
                    }
                }
            }
        } elseif ($action === 'grant' && FirmwareCache::validCab($file, $sha)) {
            $task = MaintenanceInventory::requestTask($mac, $proof);
            $scopeHash = filter_input(INPUT_POST, 'nvramScopeHash');
            if ($scopeHash !== false && $task && MaintenanceInventory::mode($task) === MaintenanceInventory::UPDATE
                && $cache->cabState($file, $sha) === 'available'
            ) {
                $granted = MaintenanceInventory::grantWrite(
                    $mac,
                    $proof,
                    $version,
                    $file,
                    $sha,
                    (string)filter_input(INPUT_POST, 'device'),
                    (string)filter_input(INPUT_POST, 'delivery'),
                    $scopeHash
                );
            }
        }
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
if ($granted) {
    http_response_code(204);
    exit;
}
// One open file for the length and the body: a refresh that renames a new
// file into place between a filesize() and a readfile() would send the old
// length with the new bytes.
if (null === $fh) {
    http_response_code(404);
    exit;
}
header('Content-Type: ' . $contentType);
if ($contentType === 'application/json') {
    header('Cache-Control: no-store');
}
header('Content-Length: ' . fstat($fh)['size']);
fpassthru($fh);
fclose($fh);
exit;
