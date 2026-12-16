<?php
/**
 * The main configuration FOG uses.
 *
 * PHP Version 5
 *
 * Constructs the configuration we need to run FOG.
 *
 * @category Config
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
/**
 * The main configuration FOG uses.
 *
 * @category Config
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Config
{
    /**
     * Calls the required functions to define items
     *
     * @return void
     */
    public function __construct()
    {
        global $node;
        self::_dbSettings();
        self::_svcSetting();
        if ($node == 'schema') {
            self::_initSetting();
        }
    }
    /**
     * Defines the database settings for FOG
     *
     * @return void
     */
    private static function _dbSettings()
    {
        define('DATABASE_TYPE', 'mysql'); // mysql or oracle
        define('DATABASE_HOST', 'localhost');
        define('DATABASE_NAME', 'fogfixture');
        define('DATABASE_USERNAME', 'fixtureuser');
        define('DATABASE_PASSWORD', 'fixture-pa\'ss\\x');
        // Per-install secret allowing the schema deploy endpoint to run before
        // any user/database exists. Presented back by the installer; required
        // for any unauthenticated schema operation.
        define('FOG_SCHEMA_INSTALL_TOKEN', '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef');
    }
    /**
     * Defines the service settings
     *
     * @return void
     */
    private static function _svcSetting()
    {
        define('UDPSENDERPATH', '/usr/local/sbin/udp-sender');
        define('MULTICASTINTERFACE', 'fixeth0');
        define('UDPSENDER_MAXWAIT', null);
        // The services run replication and image verification as this
        // account (#2366), so it is defined for every caller, not only
        // the schema node (forum 18350).
        define('STORAGE_FTP_USERNAME', "fixturesvc");
    }
    /**
     * Initial values if fresh install are set here
     * NOTE: These values are only used on initial
     * installation to set the database values.
     * If this is an upgrade, they do not change
     * the values within the Database.
     * Please use FOG Configuration->FOG Settings
     * to change these values after everything is
     * setup.
     *
     * @return void
     */
    private static function _initSetting()
    {
        define('TFTP_HOST', "192.0.2.10");
        define('TFTP_FTP_USERNAME', "fixturesvc");
        define('TFTP_FTP_PASSWORD', 'fixture-svc-pass');
        define('TFTP_PXE_KERNEL_DIR', "/var/www/fixture/service/ipxe/");
        define('TFTP_ROOT_DIR', "/tftpboot-fixture");
        define('PXE_KERNEL', 'bzImage');
        define('PXE_KERNEL_RAMDISK', 275000);
        define('USE_SLOPPY_NAME_LOOKUPS', true);
        define('MEMTEST_KERNEL', 'mt86plus_x86_64');
        define('PXE_IMAGE', 'init.xz');
        define('STORAGE_HOST', "192.0.2.10");
        define('STORAGE_FTP_PASSWORD', 'fixture-svc-pass');
        define('STORAGE_DATADIR', '/images-fixture/');
        define('STORAGE_DATADIR_CAPTURE', '/images-fixture/dev');
        define('STORAGE_BANDWIDTHPATH', '/fog/status/bandwidth.php');
        define('STORAGE_INTERFACE', 'fixeth0');
        define('STORAGE_DEFAULT_CIDR', "192.0.2.0/24");
        define('CAPTURERESIZEPCT', 7);
        define('WEB_HOST', "192.0.2.10");
        define('WEB_ROOT', '/fog/');
        define('WOL_HOST', "192.0.2.10");
        define('WOL_PATH', '//fog/wol/wol.php');
        define('WOL_INTERFACE', "fixeth0");
        define('SNAPINDIR', "/opt/fixture/snapins/");
        define('QUEUESIZE', '10');
        define('CHECKIN_TIMEOUT', 600);
        define('USER_MINPASSLENGTH', 4);
        define('NFS_ETH_MONITOR', "fixeth0");
        define('UDPCAST_INTERFACE', "fixeth0");
        // Must be an even number! recommended between 49152 to 65535
        define('UDPCAST_STARTINGPORT', 63100);
        define('FOG_MULTICAST_MAX_SESSIONS', 64);
        define('FOG_JPGRAPH_VERSION', '2.3');
        define('FOG_REPORT_DIR', './reports/');
        define('FOG_CAPTUREIGNOREPAGEHIBER', true);
        define('FOG_THEME', 'default/fog.css');
    }
}
