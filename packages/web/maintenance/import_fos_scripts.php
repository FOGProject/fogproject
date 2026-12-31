<?php
/**
 * Imports the FOS scripts from the shares into the script store, once
 *
 * Command line only. The installer runs this as the web user, once, at the
 * upgrade, after the schema update:
 *
 *   php import_fos_scripts.php
 *
 * It does nothing when the script store has the .import-done marker. This is
 * the only code that reads a share. It copies the scripts FOS runs today from
 * each storage group's master node into the store (FosScriptImport), prints
 * each imported set with its source folder and each file with its sha256, and
 * writes the same lines to IMPORT-REPORT-<timestamp>.txt in the store. A group
 * that fails is listed in .import-pending and stays not imported.
 *
 * Exit status: 0 when the run ended (a failed group is reported, not fatal),
 * 1 when the script store folder does not exist, the storage groups could not
 * be read or the boot failed. Over a web SAPI it answers 404 and does nothing
 * else.
 *
 * PHP version 7.4+
 *
 * @category Import_Fos_Scripts
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Util\FosScriptImport;

// A web request does no work. This runs before anything is loaded.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

// The boot can end the process by itself. On a database schema that is not
// current it redirects and exits, which is a silent "exit 0" here. So a run
// that never got past the boot says so and exits 1.
register_shutdown_function(function () {
    if (!defined('FOG_MAINTENANCE_BOOTED')) {
        echo 'failed: FOG stopped while starting (database schema not'
            . ' current, or database unreachable); see the error log';
        exit(1);
    }
});
require __DIR__ . '/../commons/base.inc.php';
define('FOG_MAINTENANCE_BOOTED', true);

$result = FosScriptImport::run();
foreach ($result['lines'] as $line) {
    echo $line . "\n";
}
exit($result['ran'] || [] === $result['lines'] ? 0 : 1);
