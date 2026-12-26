<?php

/**
 * PHPStan-only stub for the constants FOG defines at runtime.
 *
 * Two sources, neither visible to static analysis:
 *   - commons/config.class.php, written by the installer and not in git
 *     (DATABASE_*, STORAGE_*, UDPSENDERPATH, ...)
 *   - define() calls made conditionally at boot in commons/init.php,
 *     commons/base.inc.php and src/Base/System.php (BASEPATH, FOG_*).
 *
 * Values are placeholders; only the TYPE matters to PHPStan. Add a constant
 * here when a new one starts being read before it is statically defined.
 *
 * Never loaded by FOG itself -- referenced only from phpstan.neon.
 *
 * DELIBERATELY ABSENT: DATABASE_PASSWORD, STORAGE_FTP_PASSWORD,
 * TFTP_FTP_PASSWORD and FOG_SCHEMA_INSTALL_TOKEN. This is a public repository
 * and tests/generated-config-is-untracked.test.sh refuses any tracked file
 * that define()s one of them -- the guard that stands between the installer's
 * generated config and a commit. Exempting this file would put a hole in it
 * for the sake of four baseline entries, so the reads of those four constants
 * are baselined instead. Do not add them back.
 */

define('BASEPATH', '');
define('CAPTURERESIZEPCT', '');
define('CHECKIN_TIMEOUT', 0);
define('DATABASE_HOST', '');
define('DATABASE_NAME', '');
define('DATABASE_TYPE', '');
define('DATABASE_USERNAME', '');
define('FOG_BASE_DIR', '');
define('FOG_BCACHE_VER', 0);
define('FOG_CACHE_DIR', '');
define('FOG_CAPTUREIGNOREPAGEHIBER', '');
define('FOG_CHANNEL', '');
define('FOG_COMMIT', '');
define('FOG_COMMIT_TIME', '');
define('FOG_CLIENT_VERSION', '');
define('FOG_CSP_NONCE', '');
define('FOG_JPGRAPH_VERSION', '');
define('FOG_LOG_DIR', '');
define('FOG_MULTICAST_MAX_SESSIONS', '');
define('FOG_PKI_DIR', '');
define('FOG_PLUGIN_APPROVED_DIR', '');
define('FOG_PLUGIN_DIR', '');
define('FOG_REPORT_DIR', '');
define('FOG_SCHEMA', 0);
define('FOG_SESSION_DIR', '');
define('FOG_VERSION', '');
define('FOG_WEB_DIR', '');
define('MEMTEST_KERNEL', '');
define('NFS_ETH_MONITOR', '');
define('PXE_IMAGE', '');
define('PXE_KERNEL', '');
define('PXE_KERNEL_RAMDISK', '');
define('SNAPINDIR', '');
define('STORAGE_BANDWIDTHPATH', '');
define('STORAGE_DATADIR', '');
define('STORAGE_DATADIR_CAPTURE', '');
define('STORAGE_FTP_USERNAME', '');
define('STORAGE_HOST', '');
define('STORAGE_INTERFACE', '');
define('TFTP_FTP_USERNAME', '');
define('TFTP_HOST', '');
define('TFTP_PXE_KERNEL_DIR', '');
define('UDPCAST_INTERFACE', '');
define('UDPCAST_STARTINGPORT', '');
define('UDPSENDERPATH', '');
define('USER_MINPASSLENGTH', '');
define('USE_SLOPPY_NAME_LOOKUPS', '');
define('WEBROOT', '');
define('WEB_HOST', '');
define('WOL_HOST', '');
define('WOL_INTERFACE', '');
define('WOL_PATH', '');
