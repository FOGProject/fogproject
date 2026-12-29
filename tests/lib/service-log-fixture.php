<?php
/**
 * Shared parts of the service log tests (#3924): settings for a fake database,
 * and a daemon that runs the real service_lib.php in a process of its own.
 *
 * Used by tests/service-log-names.test.php and tests/service-log-links.test.php.
 * Not a test: tests/run-all.sh runs only tests/*.test.*.
 *
 * PHP version 7.4+
 */

/**
 * Makes a fake database answer the settings of a list.
 *
 * @param object $db       the fake database (FogTestHarness::fakeDb())
 * @param array  $settings name => value; a name that is not here has no row
 *
 * @return void
 */
function slfSettings($db, array &$settings)
{
    \FOG\Base\FOGBase::$settingsCacheTTL = 0;
    $db->responder = static function ($sql) use (&$settings) {
        if (false === strpos($sql, 'FROM `globalSettings`')) {
            return null;
        }
        $rows = [];
        foreach ($settings as $key => $value) {
            if (false !== strpos($sql, "'$key'")) {
                $rows[] = ['settingKey' => $key, 'settingValue' => $value];
            }
        }
        return $rows;
    };
}

/**
 * Makes a copy of service_lib.php that also starts for root on fake code in a
 * scratch folder. Root refuses such a folder (#3929), and that check has a test
 * of its own: tests/root-service-code.test.sh.
 *
 * @param string $dir where the copy goes
 *
 * @return string the path of the copy
 */
function slfLibrary($dir)
{
    $code = str_replace(
        '= Service_root_code_fault(WEBROOT);',
        "= '';",
        (string)file_get_contents(dirname(__DIR__, 2) . '/packages/service/lib/service_lib.php'),
        $checks
    );
    if (1 !== $checks) {
        throw new \RuntimeException('service_lib.php does not check its code folder once');
    }
    file_put_contents($dir . '/service_lib.php', $code);
    return $dir . '/service_lib.php';
}

/**
 * Runs a daemon that loads service_lib.php and writes one line by each of its
 * two ways: Service_Log_message() and error_log().
 *
 * Its log folder is $dir/log, which must exist.
 *
 * @param string $dir    a scratch folder
 * @param string $name   the value of SERVICEMASTERLOGFILENAME
 * @param string $target a file; once the daemon has started, its log is
 *                       replaced by a link to this file. '' for no link
 *
 * @return array [the exit status, stdout and stderr as one text]
 */
function slfMaster($dir, $name, $target = '')
{
    $root = dirname(__DIR__, 2);
    @mkdir($dir . '/commons', 0700);
    file_put_contents(
        $dir . '/commons/base.inc.php',
        '<?php namespace FOG\Db; class DatabaseManager { public static function getLink() { } }'
        . ' namespace FOG\Base; class FOGCore { public static $pluginsUnread = false;'
        . ' public static function niceDate() { return new \DateTime("2026-08-31 15:45:12 UTC"); }'
        . ' public static function getSetting($key) { return ["SERVICE_LOG_PATH" => ' . var_export($dir . '/log', true) . ','
        . ' "SERVICEMASTERLOGFILENAME" => $GLOBALS["argv"][1]][$key] ?? ""; } }'
        // What the service says about its plugins (#3928): SLF_NOTICE, if set.
        . ' namespace FOG\Items; class Plugin { public static function approvalNotices() {'
        . ' return array_filter([(string)getenv("SLF_NOTICE")]); } }'
        . ' require ' . var_export($root . '/packages/web/src/Util/SyncPathRules.php', true) . ';'
        . ' require ' . var_export($root . '/packages/web/src/Util/ServiceLog.php', true) . ';'
    );
    file_put_contents(
        $dir . '/daemon.php',
        '<?php define("WEBROOT", ' . var_export($dir, true) . '); define("DS", "/");'
        . ' define("FOG_LOG_DIR", ' . var_export($dir . '/log', true) . ');'
        . ' require ' . var_export(slfLibrary($dir), true) . ';'
        . ' if ("" !== $argv[2]) { @unlink($service_logpath); symlink($argv[2], $service_logpath); }'
        . ' Service_Log_message($service_logpath, "Test", "the message"); error_log("the error");'
    );
    exec(
        implode(' ', array_map('escapeshellarg', [PHP_BINARY, $dir . '/daemon.php', $name, $target])) . ' 2>&1',
        $out,
        $status
    );

    return [$status, implode("\n", $out)];
}
