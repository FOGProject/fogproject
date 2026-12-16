<?php
/**
 * Reads the DHCP leases and applies Network Settings requests.
 *
 * PHP version 7.4+
 *
 * @category NetworkServiceRunner
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Service;

use FOG\Audit\Audit;
use FOG\Managers\NetworkDnsRecordManager;
use FOG\Managers\NetworkLeaseManager;
use FOG\Managers\NetworkNameRequestManager;
use FOG\Managers\NetworkReservationManager;
use FOG\Managers\NetworkScopeManager;
use FOG\Managers\NetworkSettingsRequestManager;
use FOG\Managers\NetworkVlanManager;
use FOG\Net\LeaseParser;
use FOG\Net\NetworkDnsRecords;
use FOG\Net\NetworkNames;
use FOG\Net\NetworkReservations;
use FOG\Net\NetworkScopes;
use FOG\Net\NetworkServices;
use FOG\Net\NetworkSettings;
use FOG\Net\NetworkVlans;

/**
 * Reads the DHCP leases and applies Network Settings requests.
 *
 * A ROOT DAEMON, because the lease files are not the web user's to read. Kea
 * keeps /var/lib/kea at 0750 for its own user, and an SELinux host in
 * enforcing mode stops httpd_t from reading the dhcpd and dnsmasq state
 * files. So this daemon reads them and replaces the whole networkLeases
 * table, and Network -> DHCP Leases reads the table. It runs on
 * the master node only: a storage node's database account cannot write.
 *
 * It is named for network services, not for leases, because it also applies
 * DHCP configuration, which needs root too (see APPLYING below).
 *
 * APPLYING A REQUEST (#2267 phase 3c). Each pass, on the master node, takes
 * the newest pending request of the Network Settings page, validates the
 * payload again with the same NetworkSettings::validate() the page used,
 * writes /opt/fog/.fognetwork, and runs lib/common/apply-network.sh, which
 * puts the installer's own configureDHCP() and configureDHCP6() to work. A
 * failure restores the old file and runs the script once more, so the DHCP
 * service is not left on a configuration that did not start.
 *
 * RESERVATIONS (#2267 phase 4b). Each pass, after the request, the enabled
 * rows of the Reservations page are checked again and written to
 * /opt/fog/.fogreservations, which apply-network.sh and the installer read.
 * The script runs only when the text changed, with the same backup, atomic
 * write and rollback as a request (reconcileReservations()).
 *
 * SCOPES (#2313). Each pass, after the request and before the reservations,
 * the enabled rows of the DHCP Scopes page are checked again and written to
 * /opt/fog/.fogscopes, which apply-network.sh and the installer read. Same
 * guarded write, and the same rollback, as the reservations
 * (reconcileScopes()). A scope row is checked against the rows accepted
 * before it in the same pass, so of two scopes that overlap the later one is
 * refused.
 *
 * DNS RECORDS (#2267). Each pass, after the reservations, the enabled rows of
 * the DNS Records page are checked again and written to
 * /opt/fog/.fogdnsrecords, which apply-network.sh and the installer read. Same
 * guarded write, and the same rollback, as the reservations
 * (reconcileDnsRecords()). The rows come host records first, so a cname is
 * checked against the host rows accepted before it.
 *
 * VLANS (#2313). Each pass, after the scopes and the reservations, takes one
 * waiting row of the VLANs page (a pending add, or a confirmed row that a
 * removal was asked for), checks it again with NetworkVlans::validate() against
 * the interfaces, the default route and the scopes of this host, writes
 * /opt/fog/.fogvlans, and runs lib/common/apply-vlan.sh, which asks the
 * platform (netplan or NetworkManager) to apply the change with ITS OWN
 * rollback timer. The row is then "awaiting". The administrator confirms with
 * a new request, which sets a flag on the row; this daemon sees the flag and
 * runs the script again to accept the change. A change that is not confirmed
 * is undone by the platform, so a crash of this daemon still gets the server
 * back; the daemon only records it (vlanPass()). While a row is awaiting, the
 * next pass runs $vlanPoll seconds later instead of after the usual sleep, so
 * a confirmation does not wait a full pass, and the scopes, the settings and
 * the leases keep running in between.
 *
 * SERVER NAMES (#2313). Each pass, after the settings request, takes the
 * oldest pending request of the DNS Names page (add a name, or remove one the
 * page added), checks it again with NetworkNames::validate(), writes the new
 * list as NET_extra_server_names in /opt/fog/.fognetwork, and runs
 * lib/common/apply-names.sh, which issues the web leaf again and puts the
 * names in the vhost (namesApply()). The same guarded write as a settings
 * request: a failure puts the old file back and runs the script once more.
 * The installer reads the same key, so a later install keeps the names.
 *
 * THE THREAT, AGAIN. A web-originated value ends up in a file that a root
 * shell function turns into a daemon configuration. So: the payload is
 * validated here as well; every value written must be free of a quote and of
 * a line break; the script is started from an argv ARRAY with no request data
 * in it and a clean environment; and it is not started at all unless the
 * script, everything under the install directory's lib/, .fogsettings,
 * .fognetwork, /etc/fog and fog.conf, and every ancestor directory of the
 * install directory and of /etc/fog, belong to root and are writable by
 * nobody else (trustEntries()). The script is the installer's copy under the
 * install directory, not the web tree's.
 *
 * WHICH FILES. The rule for "does FOG manage DHCP here" is not repeated: it
 * is NetworkServices::services(), the same answer the Network Services page
 * shows, read from /opt/fog/.fognetwork. When FOG manages neither DHCPv4
 * nor DHCPv6, the table is emptied: its rows would describe a DHCP service
 * FOG no longer runs.
 *
 * NO SHELL, NO EXEC. A file is read with file_get_contents(), after a size
 * check, and handed to LeaseParser as text. A file over MAX_BYTES is logged
 * and the pass ends without touching the table: a stale table is better than
 * one half-replaced.
 *
 * @category NetworkServiceRunner
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkServiceRunner extends FOGService
{
    /**
     * The largest lease file this daemon reads, in bytes.
     *
     * A lease file is text a DHCP client can make grow. 32 MB holds hundreds
     * of thousands of leases.
     *
     * @var int
     */
    const MAX_BYTES = 33554432;
    /**
     * Seconds before an unchanged result is repeated in the log.
     *
     * At the default sleep of 60 seconds a line each pass is 1440 lines a
     * day, and nearly all of them the same.
     *
     * @var int
     */
    const REPEAT = 900;
    /**
     * Where dnsmasq keeps its leases. The v6 leases are in the same file.
     *
     * @var string
     */
    const DNSMASQ_FILE = '/var/lib/fog-dnsmasq/dnsmasq.leases';
    /**
     * Where Kea keeps its v4 leases.
     *
     * @var string
     */
    const KEA4_FILE = '/var/lib/kea/kea-leases4.csv';
    /**
     * Where Kea keeps its v6 leases.
     *
     * @var string
     */
    const KEA6_FILE = '/var/lib/kea/kea-leases6.csv';
    /**
     * Where ISC dhcpd keeps its leases, in the order they are tried. The
     * first one that can be read is used.
     *
     * @var array
     */
    const ISC_FILES = [
        '/var/lib/dhcp/dhcpd.leases',
        '/var/lib/dhcpd/dhcpd.leases',
    ];
    /**
     * The keys .fognetwork holds besides the NET_ copies, in the order of
     * _networkSettingKeys in lib/common/functions.sh.
     * tests/network-settings-apply.test.php pins the two lists together.
     *
     * @var array
     */
    const SETTING_KEYS = [
        'DHCP_enabled',
        'DHCP_engine',
        'DHCP_service_name',
        'DHCP_router',
        'DHCP_dns_server_ip',
        'DHCP_range_start',
        'DHCP_range_end',
        'DHCP6_range_start',
        'DHCP6_range_end',
        'DHCP6_dns',
        'DHCP_proxy',
        'DHCP_dnsmasq_dns',
        'DHCP_dnsmasq_domain',
        'DHCP6_stateless',
        'DHCP6_ra',
        'DHCP6_slaac',
        'DHCP6_boot_only',
        'DHCP_lease_time',
        'DHCP_ntp_servers',
        'DHCP_domain_search',
    ];
    /**
     * The NET_ and PKI_ lines of .fognetwork. They are copies for the web;
     * the installer ignores them when it reads the file. The one exception is
     * the last, NET_extra_server_names: the DNS Names page's list, which this
     * daemon writes (namesApply()) and the installer reads.
     *
     * @var array
     */
    const NET_COPIES = [
        'NET_interface', 'NET_fog_server_ip', 'NET_subnet_mask',
        // The DNS Names page's copies. Kept so a Network Settings save does
        // not drop them; the installer writes them, in this order.
        'NET_hostname', 'PKI_san_dns_names', 'PKI_san_ip_addresses',
        'PKI_web_leaf_external',
        // Kept by a Network Settings save, and changed by a names request.
        'NET_extra_server_names',
        // The --extra-server-ip copy for the webhook URL guard. Kept so a save
        // does not drop it, in the installer's order.
        'NET_extra_server_ips',
        // The boot file names the installer resolved (#2267), for the PXE
        // Health page. Kept so a Network Settings save does not drop them.
        'NET_boot_bios', 'NET_boot_uefi32', 'NET_boot_uefi64', 'NET_boot_arm64',
    ];
    /**
     * The most output of the installer script that is kept, in bytes. The end
     * is kept: that is where a failure is.
     *
     * @var int
     */
    const MAX_OUTPUT = 65536;
    /**
     * The longest message stored with a request, in bytes. The column
     * nsrMessage is varchar(1024).
     *
     * @var int
     */
    const MAX_MESSAGE = 1000;
    /**
     * The start of the message of a reservation that failed the second check.
     * The next pass tries such a row again; a row that failed in the script
     * waits for an edit.
     *
     * @var string
     */
    const REFUSED = 'The reservation was refused when it was checked again';
    /**
     * The same, for a scope (#2313).
     *
     * @var string
     */
    const REFUSED_SCOPE = 'The scope was refused when it was checked again';
    /**
     * The same, for a DNS record (#2267).
     *
     * @var string
     */
    const REFUSED_DNS = 'The DNS record was refused when it was checked again';
    /**
     * Seconds past a VLAN row's deadline that the platform has to put the
     * interface back before the row is marked failed.
     *
     * @var int
     */
    const ROLLBACK_GRACE = 90;
    /**
     * The kernel's IPv4 routing table, which holds the default routes.
     *
     * @var string
     */
    const ROUTE_FILE = '/proc/net/route';
    /**
     * The kernel's list of VLAN devices. It is not there when no VLAN has
     * been made on the host.
     *
     * @var string
     */
    const VLAN_CONFIG_FILE = '/proc/net/vlan/config';
    /**
     * The longest message stored with a VLAN row: the column's own limit,
     * kept in one place by the manager that writes it.
     *
     * @var int
     */
    const MAX_VLAN_MESSAGE = NetworkVlanManager::MAX_MESSAGE;
    /**
     * Seconds between two passes while a VLAN row is awaiting. A seam for
     * tests.
     *
     * @var int
     */
    public static $vlanPoll = 2;
    /**
     * The install directory, null for FOG_BASE_DIR. A seam for tests.
     *
     * @var string|null
     */
    public static $fogProgramDir = null;
    /**
     * The user id that must own the installer script, the functions file it
     * sources, and the directories down to them. 0, root. A seam for tests,
     * which cannot be root.
     *
     * @var int
     */
    public static $expectedOwner = 0;
    /**
     * Seconds the installer script may run before it is killed.
     *
     * @var int
     */
    public static $scriptTimeout = 300;
    /**
     * The directory of fog.conf, the pointer the script sources as root. A
     * seam for tests.
     *
     * @var string
     */
    public static $fogConfDir = '/etc/fog';
    /**
     * The last directory whose ancestors the trust check walks to, from each
     * of the install directory and $fogConfDir. '/' in production: every
     * ancestor up to and including the root must be root's, because whoever
     * can rename /opt can swap /opt/fog. A seam for tests, which cannot be
     * root and whose temporary tree sits under /tmp, which is world-writable
     * by design. The walk stops at this directory, and checks it, with the
     * same rule and owner as every other entry. A path that is not under it
     * is walked to '/'.
     *
     * @var string
     */
    public static $trustStopAt = '/';
    /**
     * Where setsid may be. A fixed list: no PATH is searched for a program
     * that root runs.
     *
     * @var array
     */
    const SETSID_PATHS = ['/usr/bin/setsid', '/bin/setsid'];
    /**
     * Whether this process has closed the requests a killed run left
     * applying. Done once, on the first pass.
     *
     * @var bool
     */
    private static $_interruptedChecked = false;
    /**
     * Whether this process has closed the server name requests a killed run
     * left applying. Done once, on the first pass.
     *
     * @var bool
     */
    private static $_namesChecked = false;
    /**
     * Whether this process has closed the VLAN rows a killed run left
     * applying. Done once, on the first pass.
     *
     * @var bool
     */
    private static $_vlansChecked = false;
    /**
     * True when the last pass left a VLAN row awaiting its confirmation:
     * nextRunAfterPass() then runs the next pass in $vlanPoll seconds.
     *
     * @var bool
     */
    private static $_awaitingConfirm = false;
    /**
     * True until "recover" has run and worked since the service started.
     *
     * @var bool
     */
    private static $_recoverPending = true;
    /**
     * The ids of the awaiting rows recover has been run for once, before
     * the row is marked failed. See the method _vlanAwaiting().
     *
     * @var array<int,bool>
     */
    private static $_recoverTried = [];
    /**
     * Where to get the service's sleeptime.
     *
     * @var string
     */
    public static $sleeptime = 'FOGNETSERVICESSLEEPTIME';
    /**
     * Runs on the main server only: it reads network profiles and writes
     * their state (#2999).
     *
     * @var bool
     */
    protected static $masterOnly = true;
    /**
     * Fallback sleep when the globalSetting above is unset.
     *
     * @var int
     */
    public static $sleepdefault = 60;
    /**
     * The last result logged, and when.
     *
     * @var string|null
     */
    private $_lastLine = null;
    /**
     * @var int
     */
    private $_lastLineAt = 0;
    /**
     * Initializes the NetworkServiceRunner class.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
        list(
            $dev,
            $log,
            $zzz
        ) = self::getSetting([
            'FOGNETSERVICESDEVICEOUTPUT',
            'FOGNETSERVICESLOGFILENAME',
            self::$sleeptime
        ]);
        static::$log = sprintf(
            '%s%s',
            (
                self::$logpath ?
                self::$logpath :
                FOG_LOG_DIR . DS
            ),
            (
                $log ?
                $log :
                'fognetworkservices.log'
            )
        );
        static::$dev = (
            $dev ?
            $dev :
            '/dev/tty3'
        );
        static::$zzz = (
            $zzz ?
            $zzz :
            self::$sleepdefault
        );
    }
    /**
     * Are the network settings unknown, that is, no readable .fognetwork?
     *
     * NetworkServices answers 'unknown' only when the file gives no
     * settings. That is not "FOG does not manage DHCP", so the caller keeps
     * the rows instead of emptying the table.
     *
     * @param array $dhcp4 the managed answer of NetworkServices for dhcp4
     * @param array $dhcp6 the managed answer of NetworkServices for dhcp6
     *
     * @return bool
     */
    public static function settingsUnknown(array $dhcp4, array $dhcp6): bool
    {
        return 'unknown' === ($dhcp4['code'] ?? '')
            || 'unknown' === ($dhcp6['code'] ?? '');
    }
    /**
     * The lease files to read, for what FOG manages on this server.
     *
     * Pure: it reads no file. Each source names the engine, the parser, the
     * paths, and whether all of them are read (all) or only the first that
     * can be read.
     *
     * dnsmasq serves v4 and v6 from one file, so it is one source even when
     * it does both. Kea has a file for each family, and each family is read
     * in the order Kea itself uses: "<file>.2" and "<file>.1" hold the
     * leases its cleanup run (lfc-interval) moved out of the main file, so
     * they are read first and the main file last. ISC has two paths that are
     * two distros' spellings, so the first one that can be read is used. A
     * family FOG does not manage has no source.
     *
     * @param array $dhcp4 the managed answer of NetworkServices for dhcp4
     * @param array $dhcp6 the managed answer of NetworkServices for dhcp6
     *
     * @return array each: engine, format, paths
     */
    public static function sources(array $dhcp4, array $dhcp6): array
    {
        $kea = function ($file) {
            return ['kea', [$file . '.2', $file . '.1', $file]];
        };
        $table = [
            'dnsmasq' => [
                ['dnsmasq', [self::DNSMASQ_FILE]],
            ],
            'kea' => [
                $kea(self::KEA4_FILE),
                $kea(self::KEA6_FILE),
            ],
            'isc' => [
                ['isc', self::ISC_FILES],
            ],
        ];
        $out = [];
        $seen = [];
        foreach ([[$dhcp4, 0], [$dhcp6, 1]] as $pair) {
            list($managed, $family) = $pair;
            if ('fog' !== ($managed['code'] ?? '')) {
                continue;
            }
            $engine = (string)($managed['engine'] ?? '');
            if (!isset($table[$engine])) {
                continue;
            }
            // dnsmasq and isc have one entry for both families, and Kea
            // has one entry for each.
            $entry = $table[$engine][min($family, count($table[$engine]) - 1)];
            $key = $entry[1][0];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = [
                'engine' => $engine,
                'format' => $entry[0],
                'paths' => $entry[1],
            ];
        }
        return $out;
    }
    /**
     * Reads one lease file, with a size cap.
     *
     * @param array $paths the paths to try, in order
     *
     * @return string|null the text; '' when no path exists (no leases yet);
     *                     null when a file exists and cannot be read, or is
     *                     over MAX_BYTES
     */
    public static function readSource(array $paths): ?string
    {
        foreach ($paths as $path) {
            if (!is_file($path)) {
                continue;
            }
            $size = @filesize($path);
            if (false === $size || $size > self::MAX_BYTES) {
                return null;
            }
            $text = @file_get_contents($path, false, null, 0, self::MAX_BYTES);
            if (false === $text) {
                // A file that exists and cannot be read: try the next path.
                // If no path can be read, the loop below finds the file
                // that exists and answers null.
                continue;
            }
            return $text;
        }
        foreach ($paths as $path) {
            if (is_file($path)) {
                return null;
            }
        }
        return '';
    }
    /**
     * Reads every file of a list that exists, with the size cap on each.
     *
     * @param array $paths the paths, oldest first
     *
     * @return array|null the texts of the files that exist, in order; null
     *                    when one exists and cannot be read, or is over
     *                    MAX_BYTES
     */
    public static function readAll(array $paths): ?array
    {
        $texts = [];
        foreach ($paths as $path) {
            if (!is_file($path)) {
                continue;
            }
            $text = self::readSource([$path]);
            if (null === $text) {
                return null;
            }
            $texts[] = $text;
        }
        return $texts;
    }
    /**
     * Parses the text of one source.
     *
     * Kea is not here: it reads several files, which readRows() hands to
     * LeaseParser::keaCsvFiles() together.
     *
     * @param string $format 'dnsmasq' or 'isc'
     * @param string $text   the file's text
     *
     * @return array the LeaseParser rows
     */
    public static function parse(string $format, string $text): array
    {
        switch ($format) {
            case 'dnsmasq':
                return LeaseParser::dnsmasq($text);
            case 'isc':
                return LeaseParser::isc($text);
        }
        return [];
    }
    /**
     * Reads and parses one source from sources().
     *
     * @param array $source engine, format, paths
     *
     * @return array|null the rows, each with its engine; null when a file
     *                    could not be read or is over MAX_BYTES
     */
    public static function readRows(array $source): ?array
    {
        if ('kea' === $source['format']) {
            $texts = self::readAll($source['paths']);
            if (null === $texts) {
                return null;
            }
            // Kea reads all its files, and its parser takes them together
            // so that a later file's row wins.
            $rows = LeaseParser::keaCsvFiles($texts);
        } else {
            $text = self::readSource($source['paths']);
            if (null === $text) {
                return null;
            }
            $rows = self::parse($source['format'], $text);
        }
        foreach ($rows as $i => $row) {
            $rows[$i]['engine'] = $source['engine'];
        }
        return $rows;
    }
    /**
     * The install directory the settings file and the installer copy live in.
     *
     * @return string no trailing slash
     */
    public static function fogDir(): string
    {
        $dir = null !== self::$fogProgramDir
            ? self::$fogProgramDir
            : (defined('FOG_BASE_DIR') ? FOG_BASE_DIR : '/opt/fog');
        return rtrim((string)$dir, '/');
    }
    /**
     * The payload of a request, as validate() is given it again.
     *
     * The page stores the installer's placeholder comment of DHCP_router and
     * DHCP_dns_server_ip ("#   No router address added") when the field was
     * left empty, because validate() keeps it. validate() refuses a "#" in
     * its input, so the kept placeholder goes back in as the empty text that
     * produced it. Only a value equal to what the file holds now is mapped.
     * One that differs stays, and validate() refuses it.
     *
     * @param array $payload the stored payload
     * @param array $config  NetworkServices::config()
     *
     * @return array the input for NetworkSettings::validate()
     */
    public static function revalidationInput(array $payload, array $config): array
    {
        foreach (NetworkSettings::PLACEHOLDER_KEYS as $key) {
            $value = $payload[$key] ?? null;
            if (is_string($value) && '' !== $value && '#' === $value[0]
                && $value === trim((string)($config[$key] ?? ''))
            ) {
                $payload[$key] = '';
            }
        }
        return $payload;
    }
    /**
     * The settings .fognetwork holds after a request: the current file, with
     * the validated values on top.
     *
     * Pure. Only the 20 DHCP_ and DHCP6_ keys are carried; the NET_ copies are
     * written from the current file separately. DHCP6_slaac is editable on
     * dnsmasq, and the validator refuses a slaac value that cannot work. A
     * change to another key can still strand a saved one. bin/installfog.sh
     * drops a saved slaac setting that cannot work (engine other than
     * dnsmasq, stateless on, no v6 pool, no router advertisement), and the
     * same rule runs here as a safety net: the service would otherwise be
     * configured with a flag the installer refuses.
     *
     * @param array $config the current settings, NetworkServices::config()
     * @param array $values the validated values (NetworkSettings::validate())
     *
     * @return array key => value for SETTING_KEYS, in order
     */
    public static function mergeSettings(array $config, array $values): array
    {
        $out = [];
        foreach (self::SETTING_KEYS as $key) {
            $out[$key] = array_key_exists($key, $values)
                ? (string)$values[$key]
                : (string)($config[$key] ?? '');
        }
        if ('' !== $out['DHCP6_slaac']
            && ('dnsmasq' !== strtolower($out['DHCP_engine'])
            || '' !== $out['DHCP6_stateless']
            || '' === $out['DHCP6_range_start']
            || '' === $out['DHCP6_ra'])
        ) {
            $out['DHCP6_slaac'] = '';
        }
        // Boot-only addresses need dnsmasq or Kea, a stateful pool and no
        // stateless DHCPv6. The router-advertisement rule is not repeated
        // here: it is the validator's.
        if ('' !== $out['DHCP6_boot_only']
            && (!in_array(strtolower($out['DHCP_engine']), ['dnsmasq', 'kea'], true)
            || '' !== $out['DHCP6_stateless']
            || '' === $out['DHCP6_range_start'])
        ) {
            $out['DHCP6_boot_only'] = '';
        }
        return $out;
    }
    /**
     * The first value that cannot be written to .fognetwork.
     *
     * The installer's loader reads KEY='value' with no quote inside, one per
     * line. A quote ends the value and a line break starts a new setting. The
     * validator already refuses both; this is the second wall.
     *
     * @param array $settings key => value
     *
     * @return string|null the key of the first bad value, null when all pass
     */
    public static function valueGuard(array $settings): ?string
    {
        foreach ($settings as $key => $value) {
            if (1 !== preg_match('/^[^\'\n\r]*$/D', (string)$value)) {
                return (string)$key;
            }
        }
        return null;
    }
    /**
     * The text of .fognetwork, in the format of the installer's writer
     * (writeUpdateFile in lib/common/functions.sh). Only the first header
     * line differs, to say who wrote it. tests/network-settings-apply.test.php
     * compares the setting lines of the two writers.
     *
     * @param array  $config   the current settings, for the NET_ copies
     * @param array  $settings mergeSettings()
     * @param string $when     the time written, for the header
     * @param int    $id       the request id, for the header
     * @param string $by       what asked for the change, for the header
     *
     * @return string
     */
    public static function networkFileText(
        array $config,
        array $settings,
        string $when,
        int $id,
        string $by = 'Network Settings request'
    ): string {
        $text = "## Written by FOGNetworkServices from the Network Settings page, not by the installer.\n"
            . "## The DHCP, DNS and router advertisement settings.\n"
            . "## Last changed: $when by $by $id\n"
            . "##\n"
            . "## This file is parsed as data and never sourced. One setting per line\n"
            . "## as KEY='value'. A line that does not match, a key that is not listed\n"
            . "## here, or a value of the wrong type is skipped with a warning.\n"
            . "## .fogsettings holds the passwords and is not written from here.\n"
            . "\n"
            . "## The NET_ and PKI_ lines are copies published for the web. .fogsettings owns\n"
            . "## them and the installer ignores them when it reads this file. The exception is\n"
            . "## NET_extra_server_names: FOGNetworkServices writes it and the installer reads it.\n";
        foreach (self::NET_COPIES as $key) {
            $text .= $key . "='" . (string)($config[$key] ?? '') . "'\n";
        }
        $text .= "\n";
        foreach ($settings as $key => $value) {
            $text .= $key . "='" . $value . "'\n";
        }
        return $text;
    }
    /**
     * Whether the installer files may be run as root.
     *
     * Pure. Every entry must belong to the expected user and be writable by
     * nobody else: a file a lesser user can change is a root command for that
     * user. A path that is not there has uid -1 and is refused as well.
     *
     * @param array $entries each: path, uid, mode (from lstat)
     * @param int   $uid     the user id that must own all of them
     *
     * @return array|null path and reason of the first entry that fails (the
     *                    reason reads after "is": missing, a symlink, not
     *                    owned by root, group-writable, world-writable); null
     *                    when all pass
     */
    public static function trustDecision(array $entries, int $uid): ?array
    {
        foreach ($entries as $e) {
            $mode = (int)$e['mode'];
            $reason = null;
            if (-1 === (int)$e['uid']) {
                $reason = 'missing';
            } elseif (0120000 === ($mode & 0170000)) {
                $reason = 'a symlink';
            } elseif ((int)$e['uid'] !== $uid) {
                $reason = 'not owned by root';
            } elseif (0 !== ($mode & 0020)) {
                $reason = 'group-writable';
            } elseif (0 !== ($mode & 0002)) {
                $reason = 'world-writable';
            }
            if (null !== $reason) {
                return ['path' => (string)$e['path'], 'reason' => $reason];
            }
        }
        return null;
    }
    /**
     * Every path under a directory, with no symlink followed.
     *
     * @param string $dir the directory
     *
     * @return array the paths; a directory that cannot be read adds one path
     *               that is not there, so the trust check refuses it
     */
    private static function _walk(string $dir): array
    {
        $out = [];
        if (!is_dir($dir) || is_link($dir)) {
            return $out;
        }
        try {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(
                    $dir,
                    \FilesystemIterator::SKIP_DOTS
                ),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            // One entry at a time, so a directory that cannot be read part
            // way through still leaves the paths already listed in the
            // refusal log. The key is the full path. (A foreach would keep
            // them too; this form has no unused value variable.)
            for ($it->rewind(); $it->valid(); $it->next()) {
                $out[] = (string)$it->key();
            }
        } catch (\Exception $e) {
            $out[] = $dir . '/(unreadable)';
        }
        return $out;
    }
    /**
     * Every ancestor directory of a path, nearest first, up to and including
     * $trustStopAt; to '/' when the path is not under it.
     *
     * @param string $path an absolute path, resolved
     *
     * @return array the directories
     */
    private static function _ancestors(string $path): array
    {
        $stop = realpath((string)self::$trustStopAt);
        $stop = false === $stop ? '/' : $stop;
        $out = [];
        $dir = dirname($path);
        while (true) {
            $out[] = $dir;
            if ($dir === $stop || '/' === $dir || '.' === $dir) {
                break;
            }
            $dir = dirname($dir);
        }
        return $out;
    }
    /**
     * The owner and mode of everything root reads or runs for the script.
     *
     * - the install directory, lib/ and everything under it, recursively
     *   (the script, functions.sh, every config.sh root sources)
     * - .fogsettings, which root sources, and .fognetwork and
     *   .fogreservations, .fogscopes, .fogdnsrecords and .fogvlans, which it
     *   parses (those four only when they exist)
     * - the directory of fog.conf, and fog.conf, which root sources
     * - every ancestor directory of the install directory and of the fog.conf
     *   directory, up to $trustStopAt ('/' in production)
     *
     * lstat, so a symlink is seen as a link, and trustDecision() refuses it.
     * The install directory and the fog.conf directory are resolved first, as
     * /opt/fog may be a link; their ancestors are then the real ones.
     *
     * @param string $fogDir the install directory
     *
     * @return array each: path, uid, mode
     */
    public static function trustEntries(string $fogDir): array
    {
        $real = realpath($fogDir);
        if (false !== $real) {
            $paths = [
                $real,
                $real . '/lib',
                $real . '/lib/common',
                $real . '/lib/common/apply-network.sh',
                $real . '/lib/common/functions.sh',
                $real . '/.fogsettings',
                $real . '/.fognetwork',
            ];
            $paths = array_merge(
                $paths,
                self::_walk($real . '/lib'),
                self::_ancestors($real)
            );
            // .fogreservations is a file the installer script reads as root.
            // The daemon creates it on the first apply, so a file that is not
            // there is not refused: trustDecision() refuses a missing path.
            if (false !== @lstat($real . '/.fogreservations')) {
                $paths[] = $real . '/.fogreservations';
            }
            // .fogscopes is the same: read by the script as root, created by
            // the daemon on the first apply, so it is checked only when there.
            if (false !== @lstat($real . '/.fogscopes')) {
                $paths[] = $real . '/.fogscopes';
            }
            // .fogdnsrecords is the same: read by the script as root, created
            // by the daemon on the first apply (#2267).
            if (false !== @lstat($real . '/.fogdnsrecords')) {
                $paths[] = $real . '/.fogdnsrecords';
            }
            // .fogvlans is the same: parsed by apply-vlan.sh as root, created
            // by the daemon on the first VLAN change (#2313).
            if (false !== @lstat($real . '/.fogvlans')) {
                $paths[] = $real . '/.fogvlans';
            }
        } else {
            $paths = [$fogDir];
        }
        $conf = rtrim((string)self::$fogConfDir, '/');
        $confReal = realpath($conf);
        if (false !== $confReal) {
            $paths = array_merge(
                $paths,
                [$confReal, $confReal . '/fog.conf'],
                self::_ancestors($confReal)
            );
        } else {
            $paths = array_merge($paths, [$conf, $conf . '/fog.conf']);
        }
        $out = [];
        foreach (array_unique($paths) as $path) {
            $st = @lstat($path);
            $out[] = [
                'path' => $path,
                'uid' => false === $st ? -1 : $st['uid'],
                'mode' => false === $st ? 0 : $st['mode'],
            ];
        }
        return $out;
    }
    /**
     * Text safe to store and show: printable ASCII and line breaks, the end
     * kept when it is too long.
     *
     * @param string $text the text
     * @param int    $max  the most bytes
     *
     * @return string
     */
    public static function tailText(string $text, int $max): string
    {
        $text = (string)preg_replace('/[^\n\x20-\x7e]/', '?', $text);
        $text = trim($text);
        if (strlen($text) > $max) {
            $text = '...' . substr($text, -($max - 3));
        }
        return $text;
    }
    /**
     * Runs the installer script and collects its output.
     *
     * An argv ARRAY, so no shell reads it and nothing is parsed. The script
     * gets no argument, no stdin, and an environment of PATH and LANG only.
     * Its stdout and stderr are kept together, the last MAX_OUTPUT bytes. A
     * script that runs past the timeout is killed.
     *
     * When setsid is there (SETSID_PATHS), the script leads its own process
     * group, and a timeout kills the whole group. proc_terminate() ends only
     * bash, so a child that hangs (systemctl, kea-dhcp4 -t) would run on
     * into the rollback run.
     *
     * @param string $script  the script path
     * @param int    $timeout seconds
     *
     * @return array code (int, -1 when it did not exit, and so always -1 on
     *               a timeout), output, timedOut
     */
    public static function runScript(string $script, int $timeout): array
    {
        $argv = ['/bin/bash', $script];
        $leader = false;
        foreach (self::SETSID_PATHS as $setsid) {
            if (is_executable($setsid)) {
                // setsid calls setsid(2) and execs bash with the same pid, as
                // the child of this process is not a group leader. The pid of
                // proc_get_status() is then the process group id.
                $argv = [$setsid, '/bin/bash', $script];
                $leader = true;
                break;
            }
        }
        $proc = @proc_open(
            $argv,
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            '/',
            ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin', 'LANG' => 'C']
        );
        if (!is_resource($proc)) {
            return [
                'code' => -1,
                'output' => 'The installer script could not be started.',
                'timedOut' => false,
            ];
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $code = -1;
        $timedOut = false;
        $deadline = microtime(true) + $timeout;
        $read = function () use (&$out, $pipes) {
            foreach ([$pipes[1], $pipes[2]] as $pipe) {
                while (is_resource($pipe) && !feof($pipe)) {
                    $chunk = fread($pipe, 8192);
                    if (false === $chunk || '' === $chunk) {
                        break;
                    }
                    $out .= $chunk;
                    if (strlen($out) > self::MAX_OUTPUT) {
                        $out = substr($out, -self::MAX_OUTPUT);
                    }
                }
            }
        };
        while (true) {
            $read();
            $st = proc_get_status($proc);
            if (!$st['running']) {
                $code = (int)$st['exitcode'];
                break;
            }
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                if ($leader && function_exists('posix_kill')) {
                    // The group, so a hung child dies with the script.
                    @posix_kill(-(int)$st['pid'], 9);
                }
                proc_terminate($proc, 9);
                break;
            }
            usleep(50000);
        }
        $read();
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        if ($timedOut) {
            $out .= "\nThe script ran past $timeout seconds and was stopped.";
        }
        return ['code' => $code, 'output' => $out, 'timedOut' => $timedOut];
    }
    /**
     * Applies one request: validates it, writes .fognetwork, runs the
     * installer script, and puts the old file back when the script fails.
     *
     * Everything here is the file system and the script. The database is the
     * caller's, so a test can run this against a temporary tree.
     *
     * @param array         $request the request, with its 'payload' array
     * @param callable|null $log     called with one line per step
     *
     * @return array state ('applied' or 'failed'), message
     */
    public static function apply(array $request, ?callable $log = null): array
    {
        $say = function ($line) use ($log) {
            if (null !== $log) {
                $log($line);
            }
        };
        $fail = function ($message) use ($say) {
            $say('failed');
            return [
                'state' => 'failed',
                'message' => self::tailText((string)$message, self::MAX_MESSAGE),
            ];
        };
        $fogDir = self::fogDir();
        $file = $fogDir . '/.fognetwork';
        $svc = new NetworkServices('/sys/class/net', '/proc/net', $file);
        $config = $svc->config();

        // The payload is checked again, by the function that checked it on
        // the page. The values are the validator's, not the payload's.
        $payload = is_array($request['payload'] ?? null) ? $request['payload'] : [];
        $result = NetworkSettings::validate(
            self::revalidationInput($payload, $config),
            $config,
            $svc->interfaces()
        );
        if ([] !== $result['errors']) {
            return $fail(
                'The settings were refused when they were checked again, and nothing was changed: '
                . self::_codes($result['errors'])
            );
        }
        $say('checked');
        $settings = self::mergeSettings($config, $result['values']);
        $bad = self::valueGuard($settings);
        if (null !== $bad) {
            return $fail(
                'The value of ' . $bad . ' cannot be written to the settings file, and nothing was changed.'
            );
        }

        $text = self::networkFileText(
            $config,
            $settings,
            gmdate('Y-m-d H:i:s') . ' UTC',
            (int)($request['id'] ?? 0)
        );
        $done = self::guardedWrite($fogDir, $file, $text, true, 'settings', $log);
        if (!$done['ok']) {
            return $fail($done['message']);
        }
        return ['state' => 'applied', 'message' => 'The settings were applied.'];
    }
    /**
     * Applies one server name request: validates it again, writes the new
     * list as NET_extra_server_names in .fognetwork, runs apply-names.sh, and
     * puts the old file back when the script fails (#2313).
     *
     * The file system and the script only. The database is the caller's, so a
     * test can run this against a temporary tree. $io holds one callable:
     *
     *   chain()   the certificates the server sends over HTTPS, PEM texts with
     *             the leaf first, null when nothing answers. The Web CA's
     *             nameConstraints are read from the CA certificates in it.
     *
     * @param array         $request the request: id, action, name
     * @param array         $io      the callable above
     * @param callable|null $log     called with one line per step
     *
     * @return array state ('applied' or 'failed'), message
     */
    public static function namesApply(array $request, array $io, ?callable $log = null): array
    {
        $say = function ($line) use ($log) {
            if (null !== $log) {
                $log($line);
            }
        };
        $fail = function ($message) use ($say) {
            $say('failed');
            return [
                'state' => 'failed',
                'message' => self::tailText((string)$message, self::MAX_MESSAGE),
            ];
        };
        $fogDir = self::fogDir();
        $file = $fogDir . '/.fognetwork';
        $svc = new NetworkServices('/sys/class/net', '/proc/net', $file);
        $config = $svc->config();
        if ([] === $config) {
            return $fail('FOG has no network settings for this server, so nothing was changed.');
        }

        // The request is checked again, by the function that checked it on
        // the page, against the file as it is now. The values written are the
        // validator's: a name that passes is already in one canonical form.
        $action = (string)($request['action'] ?? '');
        $name = (string)($request['name'] ?? '');
        $names = $svc->serverNames();
        // This request is the open one, so it is not "busy".
        $context = NetworkNames::context($names, $io['chain'](), false);
        $errors = NetworkNames::validate($action, $name, $context);
        $sets = (array)$context['constraints'];
        if (($errors['name'] ?? '') === 'ca_forbids') {
            // The same words as the page and apply-names.sh: the name, why,
            // and what the CA permits.
            return $fail(
                'Nothing was changed. '
                . NetworkNames::caForbidsText($name, NetworkNames::permittedBases($sets))
            );
        }
        if ([] !== $errors) {
            return $fail(
                'The name was refused when it was checked again, and nothing was changed: '
                . self::_codes($errors)
            );
        }
        $say('checked');
        $list = $names['extra'];
        if ('add' === $action) {
            $list[] = $name;
        } else {
            $list = array_values(
                array_filter(
                    $list,
                    function ($n) use ($name) {
                        return 0 !== strcasecmp($n, $name);
                    }
                )
            );
        }
        $config['NET_extra_server_names'] = implode(' ', $list);
        $bad = self::valueGuard($config);
        if (null !== $bad) {
            return $fail(
                'The value of ' . $bad . ' cannot be written to the settings file, and nothing was changed.'
            );
        }
        $text = self::networkFileText(
            $config,
            self::mergeSettings($config, []),
            gmdate('Y-m-d H:i:s') . ' UTC',
            (int)($request['id'] ?? 0),
            'DNS Names request'
        );
        // Exits 4 and 5 are refusals that changed nothing, so the file goes
        // back and the script is not run again. 4: the web certificate is not
        // FOG's. 5: the Web CA does not permit a name; the script's own line
        // names the name and the permitted bases (an empty message keeps it).
        // The daemon reaches 5 when its own check had no constraints to read,
        // for example when nothing answered HTTPS.
        $done = self::guardedWrite(
            $fogDir,
            $file,
            $text,
            true,
            'server names',
            $log,
            'apply-names.sh',
            [
                4 => 'FOG does not issue this server\'s web certificate. Add the name to that certificate instead.',
                5 => '',
            ]
        );
        if (!$done['ok']) {
            return $fail($done['message']);
        }
        return [
            'state' => 'applied',
            'message' => 'add' === $action
                ? 'The name was added to the certificate and the vhost.'
                : 'The name was removed from the certificate and the vhost.',
        ];
    }
    /**
     * The trust check of the install directory, before a root write.
     *
     * @param string $fogDir the install directory
     * @param array  $extra  paths to name as well, that the walk of lib/ would
     *                       not notice when they are missing (a script)
     *
     * @return string|null why it is refused ("<path> is <reason>"), null when
     *                     the files are trusted
     */
    private static function _trustRefusal(string $fogDir, array $extra = []): ?string
    {
        $entries = self::trustEntries($fogDir);
        foreach ($extra as $path) {
            $st = @lstat($path);
            $entries[] = [
                'path' => $path,
                'uid' => false === $st ? -1 : $st['uid'],
                'mode' => false === $st ? 0 : $st['mode'],
            ];
        }
        $refused = self::trustDecision($entries, (int)self::$expectedOwner);
        return null === $refused ? null : $refused['path'] . ' is ' . $refused['reason'];
    }
    /**
     * Writes a file whole and renames it into place, mode 0644.
     *
     * @param string $file the file
     * @param string $text its text
     *
     * @return bool false when it could not be written; no .tmp is left
     */
    private static function _writeAtomic(string $file, string $text): bool
    {
        $tmp = $file . '.tmp';
        if (false === @file_put_contents($tmp, $text, LOCK_EX)
            || !@chmod($tmp, 0644)
            || !@rename($tmp, $file)
        ) {
            @unlink($tmp);
            return false;
        }
        return true;
    }
    /**
     * The guarded write path of a file the installer script reads as root:
     * the trust check, a .bak copy, an atomic write, the script, and on a
     * failure of the script the old file back and the script once more.
     * apply() writes .fognetwork through it and reconcileReservations()
     * writes .fogreservations.
     *
     * @param string        $fogDir  the install directory
     * @param string        $file    the file to replace
     * @param string        $text    its new text
     * @param bool          $existed whether $file exists now. A file that did
     *                               not exist is deleted again on a rollback.
     * @param string        $noun    what the file holds, in the messages:
     *                               'settings', 'reservations', 'scopes' or
     *                               'server names'
     * @param callable|null $log     called with one line per step
     * @param string        $scriptName the script in lib/common to run:
     *                               apply-names.sh for the server names
     * @param array         $refusals exit code => message, for a script that
     *                               refuses and changed nothing (apply-names.sh
     *                               exit 4: the leaf is not FOG's). The old
     *                               file is put back and the script is NOT run
     *                               again: a second run would refuse again and
     *                               the message would say "rollback failed"
     *                               for a change that never happened. An
     *                               empty message stores the script's own
     *                               output (apply-names.sh exit 5 names the
     *                               refused name itself).
     *
     * @return array ok (bool); message (what to store when not ok, cut to
     *               MAX_MESSAGE); script (true when the failure is the
     *               script's: the same text would fail again, so a caller
     *               must not write it on every pass)
     */
    public static function guardedWrite(
        string $fogDir,
        string $file,
        string $text,
        bool $existed,
        string $noun,
        ?callable $log = null,
        string $scriptName = 'apply-network.sh',
        array $refusals = []
    ): array {
        $say = function ($line) use ($log) {
            if (null !== $log) {
                $log($line);
            }
        };
        $fail = function ($message, $script = false) {
            return [
                'ok' => false,
                'message' => self::tailText((string)$message, self::MAX_MESSAGE),
                'script' => $script,
            ];
        };
        // The guard comes before the first write. A script other than the
        // default is named as well: the walk of lib/ lists a script that is
        // there, and does not notice one that is not (runVlan() does the same).
        $real = realpath($fogDir);
        $why = self::_trustRefusal(
            $fogDir,
            'apply-network.sh' === $scriptName
                ? []
                : [(false === $real ? $fogDir : $real) . '/lib/common/' . $scriptName]
        );
        if (null !== $why) {
            // The reason is logged as well as stored.
            $say('refused: ' . $why);
            return $fail(
                'The ' . $noun . ' were not applied: ' . $why
                . '. Run the FOG installer again to reset the file owners.'
            );
        }
        $say('installer files trusted');
        $script = (string)realpath($fogDir . '/lib/common/' . $scriptName);

        $bak = $file . '.bak';
        if ($existed && (!@copy($file, $bak) || !@chmod($bak, 0644))) {
            return $fail(
                'The current ' . $noun . ' file could not be copied to ' . $bak
                . ', so nothing was changed.'
            );
        }
        $say('backup written');
        if (!self::_writeAtomic($file, $text)) {
            return $fail(
                'The ' . $noun . ' file could not be written, and nothing was changed.'
            );
        }
        $say($noun . ' file written');

        $say('running the installer script');
        $began = microtime(true);
        $run = self::runScript($script, (int)self::$scriptTimeout);
        // A timeout always has code -1, so the code alone says "applied".
        if (0 === $run['code']) {
            return ['ok' => true, 'message' => '', 'script' => false];
        }

        // Put the old file back, and run the script on it, so the service
        // is on the configuration it had before.
        $refusal = $run['timedOut'] ? null : ($refusals[$run['code']] ?? null);
        $say(null !== $refusal
            ? 'the script refused; restoring the previous ' . $noun . ' without a rerun'
            : 'the script failed; restoring the previous ' . $noun);
        $head = self::_failHead($run);
        $restored = $existed ? @rename($bak, $file) : @unlink($file);
        if (null !== $refusal && $restored) {
            // $fail cuts the text to MAX_MESSAGE. A script that refused with
            // no output still gets a reason.
            $output = trim((string)$run['output']);
            return $fail(
                '' !== $refusal ? $refusal : ('' !== $output ? $output : $head . 'The script refused.'),
                true
            );
        }
        if (!$restored) {
            return $fail(
                $head . 'The previous ' . $noun . ' file could not be put back, so '
                . $file . ' holds the new ' . $noun . '. Output: '
                . self::tailText($run['output'], self::MAX_MESSAGE - strlen($head) - 120),
                true
            );
        }
        $again = self::_rerun($began, $script);
        $back = self::_backText($again, $noun);
        $say($back);
        return $fail(self::_failText($head, $back, $run), true);
    }
    /**
     * The first sentence of a failed script run.
     *
     * @param array $run runScript()
     *
     * @return string
     */
    private static function _failHead(array $run): string
    {
        return $run['timedOut']
            ? 'The installer script timed out. '
            : 'The installer script failed (exit ' . $run['code'] . '). ';
    }
    /**
     * Runs the installer script again, after the previous file is back.
     *
     * The installer names the backup of a config <config>.<timestamp>
     * with a one-second timestamp, and the generators mv over it. A
     * second run in the same second as the first would overwrite the
     * backup of the original config with the new one. So the rollback
     * starts in a later second than the first run: at least one second
     * after it started, and past the end of the second it ended in.
     *
     * @param float  $began  microtime(true) when the first run started
     * @param string $script the script path
     *
     * @return array runScript()
     */
    private static function _rerun(float $began, string $script): array
    {
        $wait = max($began + 1.0, floor(microtime(true)) + 1.0) - microtime(true);
        if ($wait > 0) {
            usleep((int)ceil($wait * 1000000));
        }
        return self::runScript($script, (int)self::$scriptTimeout);
    }
    /**
     * What the rerun of the previous file says.
     *
     * @param array  $again runScript() of the rerun
     * @param string $what  'settings' or 'reservations'
     *
     * @return string
     */
    private static function _backText(array $again, string $what): string
    {
        return 0 === $again['code']
            ? 'The previous ' . $what . ' were put back and applied again (rollback succeeded). '
            : 'The previous ' . $what . ' were put back, but applying them again also failed (rollback failed). ';
    }
    /**
     * The message of a failed run: the sentences, then the end of the output.
     *
     * @param string $head _failHead()
     * @param string $back _backText()
     * @param array  $run  runScript() of the failed run
     *
     * @return string
     */
    private static function _failText(string $head, string $back, array $run): string
    {
        return $head . $back . 'Output: '
            . self::tailText(
                $run['output'],
                max(100, self::MAX_MESSAGE - strlen($head) - strlen($back) - 10)
            );
    }
    /**
     * The message for a row refused when it is checked again: the REFUSED
     * prefix, then each field with its error code, cut to fit nrMessage.
     *
     * @param array  $errors field => error code
     * @param string $prefix REFUSED or REFUSED_SCOPE
     *
     * @return string
     */
    private static function _refusedText(
        array $errors,
        string $prefix = self::REFUSED
    ): string {
        return self::tailText(
            $prefix . ', and it is not written: ' . self::_codes($errors),
            self::MAX_MESSAGE
        );
    }
    /**
     * A validator's refusal codes as text: "field (code), field (code)".
     * Never the values: they are the input that was refused.
     *
     * @param array $errors field => code
     *
     * @return string
     */
    private static function _codes(array $errors): string
    {
        $parts = [];
        foreach ($errors as $key => $code) {
            $parts[] = $key . ' (' . $code . ')';
        }
        return implode(', ', $parts);
    }
    /**
     * Writes /opt/fog/.fogreservations from the enabled reservations, and runs
     * the installer script when the text changed (#2267 phase 4b).
     *
     * The rows are checked again, by the function the page used, against the
     * settings of now (a range or a router may have changed since the row was
     * saved). A row that fails is marked failed and left out. The text is then
     * compared with the file: the same bytes mean nothing to apply. Otherwise
     * the same guarded write as apply() (guardedWrite()). Where nothing can be
     * reserved (DHCP not managed, or proxyDHCP) every enabled row is marked
     * failed with the reason, and proxy mode also applies the empty file when
     * the file still holds lines. Where FOG manages no DHCP the script is not
     * run.
     *
     * Everything here is the file system and the script. The database is the
     * caller's, so a test can run this against a temporary tree.
     *
     * @param array         $rows   the enabled rows: id, family, client,
     *                              address, hostname, state
     * @param callable|null $log    called with one line per step
     * @param array         $scopes the enabled scopes that are served
     *                              (network, prefix, rangeStart, rangeEnd,
     *                              router): a v4 address in one is allowed
     *                              (#2313)
     *
     * @return array id => ['state' => applied|failed|pending, 'message' =>
     *               ...] for every row that is to be recorded; a row already
     *               applied that stays applied is not listed
     */
    public static function reconcileReservations(
        array $rows,
        ?callable $log = null,
        array $scopes = []
    ): array {
        return self::_reconcileFile(
            $rows,
            NetworkReservations::class,
            '.fogreservations',
            'reservations',
            self::REFUSED,
            false,
            $log,
            [],
            $scopes
        );
    }
    /**
     * Writes /opt/fog/.fogdnsrecords from the enabled DNS records, and runs
     * the installer script when the text changed (#2267).
     *
     * The same shape as reconcileReservations(): each row is checked again by
     * NetworkDnsRecords::validate() against the settings of now, and against
     * the rows accepted before it in this pass. The caller passes host rows
     * first (NetworkDnsRecordManager::enabled()), so a cname is checked
     * against the host records that are in the file. A row that fails is marked
     * failed and left out. Where FOG serves no DNS (DHCP not managed, another
     * engine, or --dnsmasq-dns off) every enabled row is marked failed with
     * the reason and nothing is written: the installer emits no record while
     * it serves no DNS.
     *
     * @param array         $rows the enabled rows: id, type, name, value,
     *                            value6, state, message
     * @param callable|null $log  called with one line per step
     *
     * @return array id => ['state' => applied|failed|pending, 'message' =>
     *               ...] for every row that is to be recorded
     */
    public static function reconcileDnsRecords(
        array $rows,
        ?callable $log = null
    ): array {
        return self::_reconcileFile(
            $rows,
            NetworkDnsRecords::class,
            '.fogdnsrecords',
            'DNS records',
            self::REFUSED_DNS,
            false,
            $log
        );
    }
    /**
     * The body of reconcileReservations() and reconcileScopes().
     *
     * The two differ only in the class that checks and renders the rows, the
     * file, the noun in the log, the start of a refused row's message, and
     * whether a rendered row carries its id (a scope's id names its subnet in
     * the DHCP configuration; a reservation has no such use for it).
     *
     * @param array         $rows          the enabled rows
     * @param string        $class         NetworkReservations, NetworkScopes or
     *                                     NetworkDnsRecords
     * @param string        $fileName      the file's name in the FOG directory
     * @param string        $noun          reservations, scopes or DNS records
     * @param string        $refusedPrefix the start of a refused row's message
     * @param bool          $withId        whether a rendered row carries its id
     * @param callable|null $log           called with one line per step
     * @param array         $vlans         the VLAN rows (scopes only)
     * @param array         $scopes        the enabled scopes (reservations only)
     *
     * @phpstan-param class-string<NetworkReservations>|class-string<NetworkScopes>|class-string<NetworkDnsRecords> $class
     *
     * @return array id => ['state' => applied|failed|pending, 'message' =>
     *               ...] for every row that is to be recorded
     */
    private static function _reconcileFile(
        array $rows,
        string $class,
        string $fileName,
        string $noun,
        string $refusedPrefix,
        bool $withId,
        ?callable $log,
        array $vlans = [],
        array $scopes = []
    ): array {
        $fogDir = self::fogDir();
        $file = $fogDir . '/' . $fileName;
        $svc = new NetworkServices('/sys/class/net', '/proc/net', $fogDir . '/.fognetwork');
        $config = $svc->config();
        $why = $class::unavailable($config);
        if ([] !== $why) {
            // Nothing can be served here: every enabled row says so.
            return self::_failAll(
                $rows,
                $why,
                $fogDir,
                $file,
                $class::render([]),
                $noun,
                $refusedPrefix,
                $log
            );
        }
        $interfaces = $svc->interfaces();
        $states = [];
        $valid = [];
        $good = [];
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            // A direct scope may not name a FOG VLAN that is not confirmed.
            $result = NetworkScopes::class === $class
                ? NetworkScopes::validate($row, $config, $valid, $interfaces, $vlans)
                : $class::validate($row, $config, $valid, $interfaces, $scopes);
            if ([] !== $result['errors']) {
                $states[$id] = [
                    'state' => 'failed',
                    'message' => self::_refusedText($result['errors'], $refusedPrefix),
                ];
                continue;
            }
            // A row whose apply failed waits for an edit or a toggle. Written
            // again each pass, it would restart the DHCP service each pass. A
            // row refused by the check above is tried again, since the
            // settings it failed against may have changed.
            if ('failed' === (string)($row['state'] ?? '')
                && 0 !== strpos((string)($row['message'] ?? ''), $refusedPrefix)
            ) {
                continue;
            }
            $valid[] = $withId ? ['id' => $id] + $result['values'] : $result['values'];
            $good[$id] = $row;
        }
        $text = $class::render($valid);
        $current = is_file($file) ? @file_get_contents($file) : null;
        if (false === $current) {
            $current = null;
        }
        // The rows that are not applied yet take the verdict of this pass.
        $mark = function ($state, $message) use (&$states, $good) {
            foreach ($good as $id => $row) {
                if ('applied' !== (string)($row['state'] ?? '')) {
                    $states[$id] = ['state' => $state, 'message' => $message];
                }
            }
        };
        // No file and no rows is the same as an empty file. Nothing to write.
        if ($current === $text || (null === $current && [] === $valid)) {
            $mark('applied', '');
            return $states;
        }

        $done = self::guardedWrite($fogDir, $file, $text, null !== $current, $noun, $log);
        if ($done['ok']) {
            $mark('applied', '');
            return $states;
        }
        // Only a failure of the script makes a row failed, and so keeps it
        // out of the file until an edit. A trust refusal, a backup that
        // cannot be copied and a write error are fixed outside the rows, so
        // the rows stay pending with the message and the next pass tries
        // again once the cause is gone.
        $mark($done['script'] ? 'failed' : 'pending', $done['message']);
        return $states;
    }
    /**
     * Marks every enabled row failed, because nothing can be served here.
     *
     * proxyDHCP serves no address, but the file may still hold the lines of
     * an earlier mode, and the installer would write them into the
     * configuration. So proxy mode applies the empty file when it still holds
     * lines. Where FOG manages no DHCP at all the script is not run.
     *
     * @param array         $rows          the enabled rows
     * @param array         $why           the unavailable() codes
     * @param string        $fogDir        the directory of the file
     * @param string        $file          the reservations or scopes file
     * @param string        $emptyText     the render of no rows
     * @param string        $noun          reservations or scopes
     * @param string        $refusedPrefix the start of the row message
     * @param callable|null $log           called with one line per step
     *
     * @return array id => ['state' => 'failed', 'message' => ...]
     */
    private static function _failAll(
        array $rows,
        array $why,
        string $fogDir,
        string $file,
        string $emptyText,
        string $noun,
        string $refusedPrefix,
        ?callable $log
    ): array {
        $message = self::_refusedText($why, $refusedPrefix);
        $states = [];
        foreach ($rows as $row) {
            $states[(int)$row['id']] = ['state' => 'failed', 'message' => $message];
        }
        if (isset($why['DHCP_proxy'])) {
            $held = is_file($file) ? @file_get_contents($file) : false;
            if (false !== $held && self::_hasDataLines($held)) {
                if (null !== $log) {
                    $log('proxy mode: removing the old ' . $noun);
                }
                $done = self::guardedWrite($fogDir, $file, $emptyText, true, $noun, $log);
                if (!$done['ok'] && null !== $log) {
                    $log('the old ' . $noun . ' were not removed: ' . $done['message']);
                }
            }
        }
        return $states;
    }
    /**
     * Whether the text of a reservations or scopes file holds a data line.
     *
     * @param string $text the file's text
     *
     * @return bool
     */
    private static function _hasDataLines(string $text): bool
    {
        foreach (explode("\n", $text) as $line) {
            $line = trim($line);
            if ('' !== $line && '#' !== $line[0]) {
                return true;
            }
        }
        return false;
    }
    /**
     * Writes /opt/fog/.fogscopes from the enabled scopes, and runs the
     * installer script when the text changed (#2313).
     *
     * The same shape as reconcileReservations(): each row is checked again
     * by NetworkScopes::validate() against the settings and the interfaces of
     * now. The other scopes it is checked against are the rows already
     * accepted in this pass, so a later row that overlaps is the one refused.
     * A row that fails is marked failed and left out; a row whose apply
     * failed waits for an edit. The text is compared with the file, and a
     * change goes through guardedWrite(). Where no scope can be served (DHCP
     * not managed, or proxyDHCP) every enabled row is marked failed with the
     * reason, and proxy mode also applies the empty file when the file still
     * holds lines.
     *
     * Everything here is the file system and the script. The database is the
     * caller's, so a test can run this against a temporary tree.
     *
     * @param array         $rows the enabled rows: id, the fields of
     *                            NetworkScopes::FIELDS, state, message
     * @param callable|null $log  called with one line per step
     * @param array         $vlans the VLAN rows of the VLANs page: a direct
     *                             scope may not name one that is not
     *                             confirmed (#2313)
     *
     * @return array id => ['state' => applied|failed|pending, 'message' =>
     *               ...] for every row that is to be recorded
     */
    public static function reconcileScopes(
        array $rows,
        ?callable $log = null,
        array $vlans = []
    ): array {
        return self::_reconcileFile(
            $rows,
            NetworkScopes::class,
            '.fogscopes',
            'scopes',
            self::REFUSED_SCOPE,
            true,
            $log,
            $vlans
        );
    }
    /**
     * What to do with a VLAN row that is awaiting its confirmation.
     *
     * Pure. The platform owns the timer, so the daemon only reads what the
     * row says and what the host looks like, and records it:
     *
     *   confirm   the flag is set and the deadline is ahead: accept the change
     *   wait      the deadline is ahead; or it is past, and the interface is
     *             not back to its prior state yet but the grace is not over
     *   rollback  the deadline is past and the interface is back to its prior
     *             state: absent after an add, present after a removal
     *   fail      the deadline and the grace are past and it is not back
     *
     * A flag set after the deadline is ignored: the platform is undoing the
     * change, and a late confirmation must not claim it kept it.
     *
     * @param array $row      the row: action, confirm
     * @param int   $now      now, as a timestamp
     * @param int   $deadline the row's deadline, as a timestamp; 0 for none
     * @param bool  $present  whether the interface "<parent>.<vid>" is there
     * @param int   $grace    seconds past the deadline to wait for the platform
     *
     * @return array 'do' => confirm, wait, rollback or fail
     */
    public static function vlanDecision(
        array $row,
        int $now,
        int $deadline,
        bool $present,
        int $grace
    ): array {
        if ($now <= $deadline) {
            return ['do' => !empty($row['confirm']) ? 'confirm' : 'wait'];
        }
        // The prior state: after a removal the interface is expected back.
        $prior = 'remove' === (string)($row['action'] ?? '');
        if ($present === $prior) {
            return ['do' => 'rollback'];
        }
        return ['do' => $now > $deadline + $grace ? 'fail' : 'wait'];
    }
    /**
     * The text of the kernel's IPv4 routing table, for the default routes.
     *
     * Read as a file, with a size cap, and no program is run: the table holds
     * what `ip -4 route show default` prints, and a root daemon starts no
     * second program for it. NetworkVlans::defaultRouteInterfaces() parses it.
     *
     * @return string|null the text; null when it cannot be read
     */
    public static function defaultRoutes(): ?string
    {
        $text = @file_get_contents(self::ROUTE_FILE, false, null, 0, 65536);
        return false === $text ? null : $text;
    }
    /**
     * Writes /opt/fog/.fogvlans and runs lib/common/apply-vlan.sh.
     *
     * The same guard as guardedWrite(): the trust check comes first, on the
     * install directory, .fogsettings and the rest, and on the script itself.
     * The file is written whole and renamed into place. There is no .bak and
     * no second run: the platform's timer is the rollback, and the file is
     * rewritten from the rows on the next change.
     *
     * @param string        $op      'apply' or 'confirm'
     * @param int           $timeout the seconds the platform waits (apply)
     * @param array         $rows    each: verb, parent, vid, address
     * @param callable|null $log     called with one line per step
     *
     * @return array ok (bool); unsupported (bool, the system has no netplan
     *               and no NetworkManager); message (what to store)
     */
    public static function runVlan(
        string $op,
        int $timeout,
        array $rows,
        ?callable $log = null
    ): array {
        $say = function ($line) use ($log) {
            if (null !== $log) {
                $log($line);
            }
        };
        $fail = function ($message, $unsupported = false) {
            return [
                'ok' => false,
                'unsupported' => $unsupported,
                'message' => self::tailText((string)$message, self::MAX_VLAN_MESSAGE),
            ];
        };
        $fogDir = self::fogDir();
        $real = realpath($fogDir);
        $script = (false === $real ? $fogDir : $real) . '/lib/common/apply-vlan.sh';
        // The guard comes before the first write. The script is named here
        // as well: the walk of lib/ lists a script that is there, and does not
        // notice one that is not.
        $why = self::_trustRefusal($fogDir, [$script]);
        if (null !== $why) {
            $say('refused: ' . $why);
            return $fail(
                'The VLAN change was not applied: ' . $why
                . '. Run the FOG installer again to reset the file owners.'
            );
        }
        $say('installer files trusted');
        if (!self::_writeAtomic($fogDir . '/.fogvlans', NetworkVlans::render($op, $timeout, $rows))) {
            return $fail('The VLAN file could not be written, and nothing was changed.');
        }
        $say('VLAN file written');
        $run = self::runScript($script, (int)self::$scriptTimeout);
        $lines = array_values(array_filter(
            explode("\n", (string)preg_replace('/[^\n\x20-\x7e]/', '?', $run['output'])),
            function ($l) {
                return '' !== trim($l);
            }
        ));
        $last = [] === $lines ? '' : $lines[count($lines) - 1];
        if (0 === $run['code']) {
            return [
                'ok' => true,
                'unsupported' => false,
                'message' => self::tailText($last, self::MAX_VLAN_MESSAGE),
            ];
        }
        if ($run['timedOut']) {
            return $fail('The VLAN script timed out.');
        }
        if (3 === $run['code']) {
            return $fail('VLANs are not supported on this system: it uses neither netplan nor NetworkManager.', true);
        }
        return $fail('' !== $last ? $last : 'The VLAN script failed (exit ' . $run['code'] . ').');
    }
    /**
     * One VLAN pass: settles a row that is awaiting, or takes the next row.
     *
     * Everything the host and the database do is passed in, so a test runs
     * the state machine with no root and no network. $io holds callables:
     *
     *   interfaces()          NetworkServices::interfaces(), read now
     *   scopes()              the DHCP scope rows
     *   routes()              the text of /proc/net/route, null when it
     *                         cannot be read
     *   vlanConfig()          the text of /proc/net/vlan/config, '' when it
     *                         is not there
     *   confirmSeconds()      the value of FOG_VLAN_CONFIRM_SECONDS
     *   now()                 the time, as a timestamp
     *   stamp(int)            a timestamp as a storage-zone datetime
     *   parse(string)         a storage-zone datetime as a timestamp
     *   run(op, secs, rows)   runVlan()
     *   log(string)           one line
     *   audit(type, row, text, outcome)
     *
     * @param NetworkVlanManager|object $manager the rows
     * @param array                     $io      the callables above
     *
     * @return bool true when a row is still awaiting, so the caller looks
     *              again soon
     */
    public static function vlanPass($manager, array $io): bool
    {
        $active = $manager->active();
        foreach ($active as $row) {
            if ('awaiting' === $row['state']) {
                return self::_vlanAwaiting($manager, $row, $io);
            }
        }
        // A row applying or removing here was left by a run that was killed;
        // failInterrupted() closes it. This pass does not touch it.
        if ([] !== $active) {
            return false;
        }
        $row = $manager->next();
        return null === $row ? false : self::_vlanTake($manager, $row, $io);
    }
    /**
     * Settles a row that is awaiting. See vlanDecision().
     *
     * @param object $manager the rows
     * @param array  $row     the awaiting row
     * @param array  $io      vlanPass()
     *
     * @return bool true when the row is still awaiting
     */
    private static function _vlanAwaiting($manager, array $row, array $io): bool
    {
        $name = NetworkVlans::interfaceName($row['parent'], (int)$row['vid']);
        $removal = 'remove' === $row['action'];
        $present = false;
        foreach ($io['interfaces']() as $if) {
            if ((string)($if['name'] ?? '') === $name) {
                $present = true;
                break;
            }
        }
        $deadline = null === $row['deadline'] ? 0 : (int)$io['parse']($row['deadline']);
        $do = self::vlanDecision(
            $row,
            (int)$io['now'](),
            $deadline,
            $present,
            self::ROLLBACK_GRACE
        )['do'];
        if ('wait' === $do) {
            return true;
        }
        if ('fail' !== $do) {
            // Settled now: a row id is never awaiting again.
            unset(self::$_recoverTried[(int)$row['id']]);
        }
        if ('confirm' === $do) {
            $run = $io['run']('confirm', 0, []);
            if (!$run['ok']) {
                // The platform may have undone the change a moment ago. The
                // deadline decides; the next look tries again until then.
                $io['log']('VLAN ' . $name . ': the confirmation was not accepted: ' . $run['message']);
                return true;
            }
            if ($removal) {
                $manager->finish($row['id'], 'removed', 'remove', 'The interface was removed.');
                $io['audit'](Audit::VLAN_REMOVED, $row, 'removed ' . $name, Audit::ALLOWED);
            } else {
                $manager->finish($row['id'], 'confirmed', 'add', 'The interface was confirmed and is kept.');
                $io['audit'](Audit::VLAN_CONFIRMED, $row, 'confirmed ' . $name . ' ' . $row['address'], Audit::ALLOWED);
            }
            $io['log']('VLAN ' . $name . ': confirmed');
            return false;
        }
        if ('rollback' === $do) {
            // An unconfirmed removal comes back: the interface is there, and
            // FOG still owns it.
            $state = $removal ? 'confirmed' : 'rolledback';
            $manager->finish(
                $row['id'],
                $state,
                'add',
                'The change was not confirmed in time, and the server undid it.'
            );
            $io['audit'](
                Audit::VLAN_ROLLEDBACK,
                $row,
                ($removal ? 'removal of ' : 'adding ') . $name . ' was not confirmed and was undone',
                Audit::ALLOWED
            );
            $io['log']('VLAN ' . $name . ': rolled back');
            return false;
        }
        // Past the grace and not back as it was: the platform's rollback was
        // lost (NetworkManager restarted, and this service did not). Undo it
        // once, then look again; only a change still not back is failed.
        $id = (int)$row['id'];
        if (empty(self::$_recoverTried[$id])) {
            self::$_recoverTried[$id] = true;
            $recover = $io['run']('recover', 0, []);
            if ($recover['ok']) {
                $io['log']('VLAN ' . $name . ': the lost rollback was undone; looking again');
                return true;
            }
        }
        unset(self::$_recoverTried[$id]);
        $manager->finish(
            $row['id'],
            'failed',
            $removal ? 'remove' : 'add',
            'The change was not confirmed, and the interface is not back to what it was. Check the server network.'
        );
        $io['audit'](
            Audit::VLAN_ROLLEDBACK,
            $row,
            $name . ' was not confirmed and the interface is not back to what it was',
            Audit::FAILED
        );
        $io['log']('VLAN ' . $name . ': failed, the interface is not back to what it was');
        return false;
    }
    /**
     * Takes one waiting row: claims it, checks it again as root, and starts
     * the platform's timed change.
     *
     * @param object $manager the rows
     * @param array  $row     the waiting row
     * @param array  $io      vlanPass()
     *
     * @return bool true when the row is awaiting now
     */
    private static function _vlanTake($manager, array $row, array $io): bool
    {
        $name = NetworkVlans::interfaceName($row['parent'], (int)$row['vid']);
        $removal = 'remove' === $row['action'];
        // Taken with one conditional UPDATE. A row that changed since it was
        // read is skipped.
        if (!$manager->claim($row['id'])) {
            $io['log']('VLAN ' . $name . ' changed since it was read, so it is skipped');
            return false;
        }
        $io['audit'](
            Audit::VLAN_REQUESTED,
            $row,
            ($removal ? 'remove ' : 'add ') . $name . ' ' . $row['address']
            . ' (requested by user ' . (null === $row['createdBy'] ? 'none' : $row['createdBy']) . ')',
            Audit::ALLOWED
        );
        // The row is "applying" now. The rule for a removal asks for a
        // confirmed row, so the check sees the row as it was read.
        $all = [];
        foreach ($manager->listing() as $one) {
            $all[] = $one['id'] === $row['id'] ? $row : $one;
        }
        $routes = $io['routes']();
        $refuse = function ($message) use ($manager, $row, $io, $name, $removal) {
            // An add that is refused failed. A removal that is refused leaves
            // the interface where it was, and FOG owns it still.
            $manager->finish(
                $row['id'],
                $removal ? 'confirmed' : 'failed',
                'add',
                self::tailText((string)$message, self::MAX_VLAN_MESSAGE)
            );
            $io['audit'](Audit::VLAN_REFUSED, $row, $name . ': ' . $message, Audit::DENIED);
            $io['log']('VLAN ' . $name . ': refused: ' . $message);
            return false;
        };
        if ($removal && null === $routes) {
            return $refuse('The default route could not be read, so the removal was refused.');
        }
        $interfaces = $io['interfaces']();
        $scopes = $io['scopes']();
        // The kernel's own list of VLAN devices: a parent may not be one,
        // whatever its name.
        $devices = NetworkVlans::vlanDevices((string)$io['vlanConfig']());
        $result = NetworkVlans::validate(
            $row['action'],
            [
                'id' => $row['id'],
                'parent' => $row['parent'],
                'vid' => $row['vid'],
                'address' => $row['address'],
            ],
            $interfaces,
            $scopes,
            $all,
            NetworkVlans::defaultRouteInterfaces((string)$routes),
            '',
            $devices
        );
        if ([] !== $result['errors']) {
            return $refuse('The VLAN was refused when it was checked again, and nothing was changed: ' . self::_codes($result['errors']));
        }
        // Every confirmed VLAN is written into the file again, so root
        // checks each one against the server of now. One that fails is left
        // out and marked failed: it does not reach the platform's file.
        $rows = [];
        $kept = [];
        foreach ($manager->confirmed() as $one) {
            if ($one['id'] !== $row['id']) {
                $kept[] = $one;
            }
        }
        foreach ($kept as $one) {
            $others = [];
            foreach ($kept as $other) {
                if ($other['id'] !== $one['id']) {
                    $others[] = $other;
                }
            }
            $problems = NetworkVlans::validateKeep($one, $interfaces, $scopes, $others, $devices);
            if ([] !== $problems) {
                $text = 'This VLAN was left out when the list was checked again, and it is marked failed: '
                    . self::_codes($problems);
                $manager->failKept($one['id'], self::tailText($text, self::MAX_VLAN_MESSAGE));
                $io['audit'](
                    Audit::VLAN_REFUSED,
                    $one,
                    NetworkVlans::interfaceName($one['parent'], (int)$one['vid']) . ': ' . $text,
                    Audit::DENIED
                );
                $io['log']('VLAN ' . NetworkVlans::interfaceName($one['parent'], (int)$one['vid']) . ': left out: ' . $text);
                continue;
            }
            $rows[] = [
                'verb' => 'keep',
                'parent' => $one['parent'],
                'vid' => $one['vid'],
                'address' => $one['address'],
            ];
        }
        $rows[] = [
            'verb' => $removal ? 'remove' : 'add',
            'parent' => $row['parent'],
            'vid' => $row['vid'],
            'address' => $row['address'],
        ];
        $secs = NetworkVlans::confirmSeconds($io['confirmSeconds']());
        // The deadline counts from before the script starts: the platform's
        // timer starts inside it, so it ends at or after this time, and the
        // page never offers a confirmation the platform may have taken back.
        $began = (int)$io['now']();
        $run = $io['run']('apply', $secs, $rows);
        if (!$run['ok']) {
            return $refuse($run['message']);
        }
        $manager->setAwaiting($row['id'], $io['stamp']($began + $secs), $run['message']);
        $io['log']('VLAN ' . $name . ': applied, awaiting confirmation for ' . $secs . ' seconds');
        return true;
    }
    /**
     * Applies the newest pending request, if there is one.
     *
     * @return void
     */
    private function _applyPending()
    {
        try {
            $manager = new NetworkSettingsRequestManager();
            // First pass since the service started: a request still applying
            // was left by a run that was killed. Close it, so it does not
            // show "applying" forever.
            if (!self::$_interruptedChecked) {
                self::$_interruptedChecked = true;
                $stale = $manager->failInterrupted();
                if ($stale > 0) {
                    $this->_logChange(
                        sprintf('%d interrupted network settings request(s) marked failed', $stale)
                    );
                }
            }
            $request = $manager->pending();
            if (null === $request) {
                return;
            }
            $id = $request['id'];
            // Taken with one conditional UPDATE. A request that was replaced
            // since it was read changes no row, and is skipped.
            if (!$manager->claim($id)) {
                $this->_logChange(
                    sprintf('Network settings request %d was replaced, so it is skipped', $id)
                );
                return;
            }
            $log = function ($line) use ($id) {
                $this->_logChange(
                    sprintf('Network settings request %d: %s', $id, $line)
                );
            };
            $log('applying');
            try {
                $result = self::apply($request, $log);
            } catch (\Throwable $e) {
                self::outall(' * ' . $e->getMessage());
                $result = [
                    'state' => 'failed',
                    'message' => 'The settings could not be applied: ' . self::shortName($e),
                ];
            }
            $manager->finish($id, $result['state'], $result['message']);
            $log($result['state']);
        } catch (\Throwable $e) {
            self::outall(
                sprintf(
                    ' * %s: %s',
                    'Applying the network settings request failed',
                    $e->getMessage()
                )
            );
        }
    }
    /**
     * The certificates this server sends over HTTPS, leaf first, null when
     * nothing answers. A method of its own so that a test can answer for the
     * web server (tests/network-names-loop.test.php).
     *
     * @param string $hostname the server name, sent as SNI
     * @param string $address  the address to connect to: nginx listens on
     *                         the server address, not on 127.0.0.1
     *                         (NetworkServices::servedAddress())
     *
     * @return array|null the PEM texts
     */
    protected function servedChain(string $hostname, string $address): ?array
    {
        return NetworkServices::servedCertificates($hostname, $address);
    }
    /**
     * Applies the oldest pending server name request, if there is one. See
     * namesApply().
     *
     * One request a pass: submit() lets only one be open, so there is no
     * second. The request is claimed with one conditional UPDATE and finished
     * in the same pass, so a request still applying when the service starts
     * was left by a run that was killed, and the first pass closes it.
     *
     * @return void
     */
    private function _applyNames()
    {
        try {
            $manager = new NetworkNameRequestManager();
            if (!self::$_namesChecked) {
                self::$_namesChecked = true;
                $stale = $manager->failInterrupted();
                if ($stale > 0) {
                    $this->_logChange(
                        sprintf('%d interrupted server name request(s) marked failed', $stale)
                    );
                }
            }
            $request = $manager->pending();
            if (null === $request) {
                return;
            }
            $id = $request['id'];
            if (!$manager->claim($id)) {
                $this->_logChange(
                    sprintf('Server name request %d was taken, so it is skipped', $id)
                );
                return;
            }
            $log = function ($line) use ($id) {
                $this->_logChange(
                    sprintf('Server name request %d: %s', $id, $line)
                );
            };
            $log('applying');
            // The same words for the log and the audit row: what was asked.
            $what = $request['action'] . ' ' . $request['name'];
            try {
                $result = self::namesApply(
                    $request,
                    [
                        'chain' => function () {
                            // One NetworkServices gives the name and the
                            // address; each call reads .fognetwork.
                            $ns = new NetworkServices(
                                '/sys/class/net',
                                '/proc/net',
                                self::fogDir() . '/.fognetwork'
                            );
                            $names = $ns->serverNames();
                            return $this->servedChain(
                                $names['hostname'],
                                $ns->servedAddress()
                            );
                        },
                    ],
                    $log
                );
            } catch (\Throwable $e) {
                self::outall(' * ' . $e->getMessage());
                $result = [
                    'state' => 'failed',
                    'message' => 'The server name could not be applied: ' . self::shortName($e),
                ];
            }
            $manager->finish($id, $result['state'], $result['message']);
            $log($result['state']);
            // A write that fails is not the change's failure: the row and the
            // log still say what happened.
            try {
                Audit::record(
                    [
                        'type' => 'applied' === $result['state'] ? Audit::DNS_APPLIED : Audit::DNS_FAILED,
                        'subjectType' => 'networkNameRequest',
                        'subjectID' => $id,
                        'subjectLabel' => $request['name'],
                        'permission' => 'network.dns',
                        'outcome' => 'applied' === $result['state'] ? Audit::ALLOWED : Audit::DENIED,
                        'affectedCount' => 1,
                        'text' => substr($what . ': ' . $result['message'], 0, Audit::MAX_DETAIL),
                        'createdBy' => Audit::MACHINE_ACTOR,
                        'authSource' => 'network-services',
                    ]
                );
            } catch (\Throwable $e) {
                self::outall(' * ' . 'The server name audit row was not stored: ' . $e->getMessage());
            }
        } catch (\Throwable $e) {
            self::outall(
                sprintf(
                    ' * %s: %s',
                    'Applying the server name request failed',
                    $e->getMessage()
                )
            );
        }
    }
    /**
     * Writes the reservations file from the enabled rows, and records the
     * state of each row. See reconcileReservations().
     *
     * @return void
     */
    private function _reconcileReservations()
    {
        $this->_reconcileTable(
            'reservations',
            function () {
                return new NetworkReservationManager();
            },
            function ($rows, $log) {
                // The scopes the pass above wrote to .fogscopes: an enabled
                // scope that failed its own check is not in the file, so a
                // reservation in it would be dropped by the installer.
                $scopes = [];
                foreach ((new NetworkScopeManager())->enabled() as $scope) {
                    if ('failed' !== (string)($scope['state'] ?? '')) {
                        $scopes[] = $scope;
                    }
                }
                return self::reconcileReservations($rows, $log, $scopes);
            }
        );
    }
    /**
     * Writes the DNS records file from the enabled rows, and records the
     * state of each row. See reconcileDnsRecords().
     *
     * @return void
     */
    private function _reconcileDnsRecords()
    {
        $this->_reconcileTable(
            'DNS records',
            function () {
                return new NetworkDnsRecordManager();
            },
            function ($rows, $log) {
                return self::reconcileDnsRecords($rows, $log);
            }
        );
    }
    /**
     * Writes the scopes file from the enabled rows, and records the state of
     * each row. See reconcileScopes().
     *
     * @return void
     */
    private function _reconcileScopes()
    {
        $this->_reconcileTable(
            'scopes',
            function () {
                return new NetworkScopeManager();
            },
            function ($rows, $log) {
                return self::reconcileScopes($rows, $log, (new NetworkVlanManager())->listing());
            }
        );
    }
    /**
     * Applies the VLAN rows of the VLANs page, once. See vlanPass().
     *
     * The pass sleeps $zzz seconds (60 by default) between runs, and a
     * confirmation has to be seen within the platform's timer, which is 60
     * seconds at the least. So while a row is awaiting, nextRunAfterPass()
     * brings the next pass forward to $vlanPoll seconds. The wait is NOT
     * inside this pass: a pass that held here would hold the DHCP scope and
     * settings changes and the lease reads for the whole timer. vlanPass()
     * settles every row by the deadline and the grace, so the short interval
     * ends by itself.
     *
     * @return void
     */
    private function _reconcileVlans()
    {
        try {
            $manager = new NetworkVlanManager();
            $io = $this->_vlanIo();
            // First pass since the service started: a row still applying was
            // left by a run that was killed. Close it.
            if (!self::$_vlansChecked) {
                self::$_vlansChecked = true;
                $stale = $manager->failInterrupted();
                if ($stale > 0) {
                    $this->_logChange(
                        sprintf('%d interrupted VLAN change(s) closed', $stale)
                    );
                }
            }
            // A reboot before the deadline takes the platform's timer with
            // it, and the unconfirmed change would stay for good. The script
            // undoes it; the awaiting row then settles as rolled back,
            // because the interface is back as it was. Every pass until it
            // works: at boot NetworkManager may not answer yet. Only on a
            // server that has used VLANs: one with no row has nothing to
            // undo, and runs no root script for it.
            if (self::$_recoverPending && [] !== $manager->listing()) {
                $recover = $io['run']('recover', 0, []);
                if ($recover['ok'] || !empty($recover['unsupported'])) {
                    self::$_recoverPending = false;
                } else {
                    $this->_logChange('VLANs: ' . $recover['message']);
                }
            }
            self::$_awaitingConfirm = self::vlanPass($manager, $io);
        } catch (\Throwable $e) {
            self::$_awaitingConfirm = false;
            self::outall(
                sprintf(
                    ' * %s: %s',
                    'Applying the VLANs failed',
                    $e->getMessage()
                )
            );
        }
    }
    /**
     * The next pass: in $vlanPoll seconds when this pass left a VLAN row
     * awaiting its confirmation, else as scheduled. Decided after the pass,
     * so the pass that applies a change already brings the next one forward.
     *
     * @param \DateTime $nextrun the run scheduled before the pass
     *
     * @return \DateTime
     */
    protected function nextRunAfterPass($nextrun)
    {
        if (!self::$_awaitingConfirm) {
            return $nextrun;
        }
        $soon = self::niceDate()->modify(
            sprintf('+%d seconds', max(1, (int)self::$vlanPoll))
        );
        return $soon < $nextrun ? $soon : $nextrun;
    }
    /**
     * What vlanPass() reads and does, for the running daemon.
     *
     * @return array the callables of vlanPass()
     */
    private function _vlanIo(): array
    {
        $fogDir = self::fogDir();
        return [
            'interfaces' => function () use ($fogDir) {
                return (new NetworkServices('/sys/class/net', '/proc/net', $fogDir . '/.fognetwork'))->interfaces();
            },
            'scopes' => function () {
                return (new NetworkScopeManager())->all();
            },
            'vlanConfig' => function () {
                $text = @file_get_contents(self::VLAN_CONFIG_FILE, false, null, 0, 65536);
                return false === $text ? '' : $text;
            },
            'routes' => function () {
                return self::defaultRoutes();
            },
            'confirmSeconds' => function () {
                return self::getSetting('FOG_VLAN_CONFIRM_SECONDS');
            },
            'now' => function () {
                return time();
            },
            'stamp' => function ($ts) {
                return (new \DateTime('@' . (int)$ts))
                    ->setTimezone(self::storageTimeZone())
                    ->format('Y-m-d H:i:s');
            },
            'parse' => function ($text) {
                return (new \DateTime((string)$text, self::storageTimeZone()))->getTimestamp();
            },
            'run' => function ($op, $secs, $rows) {
                return self::runVlan(
                    $op,
                    $secs,
                    $rows,
                    function ($line) {
                        $this->_logChange('VLANs: ' . $line);
                    }
                );
            },
            'log' => function ($line) {
                $this->_logChange($line);
            },
            'audit' => function ($type, $row, $text, $outcome) {
                // A write that fails is not the change's failure: the row and
                // the log still say what happened.
                try {
                    Audit::record(
                        [
                            'type' => $type,
                            'subjectType' => 'networkVlan',
                            'subjectID' => (int)$row['id'],
                            'subjectLabel' => NetworkVlans::interfaceName($row['parent'], (int)$row['vid']),
                            'permission' => 'network.vlan',
                            'outcome' => $outcome,
                            'affectedCount' => 1,
                            'text' => $text,
                            'createdBy' => Audit::MACHINE_ACTOR,
                            'authSource' => 'network-services',
                        ]
                    );
                } catch (\Throwable $e) {
                    self::outall(' * ' . 'The VLAN audit row was not stored: ' . $e->getMessage());
                }
            },
        ];
    }
    /**
     * The body of _reconcileReservations(), _reconcileScopes() and
     * _reconcileDnsRecords(): reads the enabled rows, reconciles the file, and
     * records each row whose state or message changed.
     *
     * The manager is made inside the try, so a failure there is logged like
     * any other failure of the pass.
     *
     * @param string   $noun        reservations, scopes or DNS records
     * @param callable $makeManager returns the NetworkReservationManager, the
     *                              NetworkScopeManager or the
     *                              NetworkDnsRecordManager
     * @param callable $reconcile   reconcileReservations(), reconcileScopes()
     *                              or reconcileDnsRecords()
     *
     * @return void
     */
    private function _reconcileTable(
        string $noun,
        callable $makeManager,
        callable $reconcile
    ): void {
        try {
            $manager = $makeManager();
            $rows = $manager->enabled();
            $log = function ($line) use ($noun) {
                $this->_logChange('DHCP ' . $noun . ': ' . $line);
            };
            $states = $reconcile($rows, $log);
            // Only a row whose state or message changed is written, so a
            // pass that changes nothing writes nothing.
            $byId = [];
            foreach ($rows as $row) {
                $byId[$row['id']] = $row;
            }
            $changed = [];
            foreach ($states as $id => $one) {
                $was = $byId[$id] ?? null;
                if (null === $was
                    || $was['state'] !== $one['state']
                    || $was['message'] !== $one['message']
                ) {
                    // The time the row had when this pass read it: an edit
                    // made since then keeps its pending state.
                    $changed[$id] = $one + ['updatedAt' => $was['updatedAt'] ?? null];
                }
            }
            if ([] !== $changed) {
                $manager->setStates($changed);
                $this->_logChange(
                    sprintf('DHCP %s recorded: %d', $noun, count($changed))
                );
            }
        } catch (\Throwable $e) {
            self::outall(
                sprintf(
                    ' * %s: %s',
                    'Applying the DHCP ' . $noun . ' failed',
                    $e->getMessage()
                )
            );
        }
    }
    /**
     * Logs a line, throttled to one per REPEAT while it does not change.
     *
     * @param string $line the line
     *
     * @return void
     */
    private function _logChange($line)
    {
        $now = self::niceDate()->getTimestamp();
        if ($line === $this->_lastLine
            && ($now - $this->_lastLineAt) < self::REPEAT
        ) {
            return;
        }
        self::outall(' * ' . $line);
        $this->_lastLine = $line;
        $this->_lastLineAt = $now;
    }
    /**
     * Service run.
     *
     * @return void
     */
    public function serviceRun()
    {
        parent::serviceRun();
        // The master node only. A storage node's database account can read
        // networkLeases but not write it, and two nodes writing one table
        // that each replaces whole would undo each other's rows. This is the
        // check the other daemons make; it throws on a node that is not the
        // master.
        try {
            $this->checkIfNodeMaster();
        } catch (\Exception $e) {
            $this->_logChange(
                _('Leases are read on the master node only, and this is not '
                    . 'the master node')
            );
            return;
        }
        // A VLAN change awaiting its confirmation is looked at first: the
        // confirmation must be seen before the platform's deadline.
        $vlanFirst = self::$_awaitingConfirm;
        if ($vlanFirst) {
            $this->_reconcileVlans();
        }
        // Before the leases are read, so that a pass which changed the DHCP
        // settings reads the leases of the configuration it just applied.
        $this->_applyPending();
        // After the settings request: both rewrite .fognetwork, one after the
        // other, and the second reads what the first wrote. Independent of
        // DHCP, so nothing below waits on it.
        $this->_applyNames();
        // After the settings request, so a pass that changed the DHCP
        // settings checks the scopes against the settings it applied.
        // Before the reservations: they may later depend on a scope, and a
        // scope change applies before the leases are read.
        $this->_reconcileScopes();
        // After the scopes, for the same reason: the reservations are
        // checked against the settings the pass applied.
        $this->_reconcileReservations();
        // After the settings request: the records exist only while the saved
        // settings say FOG serves DNS.
        $this->_reconcileDnsRecords();
        // After the scopes: a VLAN row is checked against them. Before the
        // leases are read. While a change awaits its confirmation, the look
        // ran first instead (above), so a slow settings or scope change
        // cannot make a confirmation that arrived in time miss the deadline.
        if (!$vlanFirst) {
            $this->_reconcileVlans();
        }
        $server = (string)gethostname();
        if ('' === $server) {
            $this->_logChange(_('This server has no hostname'));
            return;
        }
        $manager = new NetworkLeaseManager();
        try {
            // The rule for "FOG manages DHCP here" is NetworkServices's, so
            // this page and this daemon cannot disagree about it.
            $managed = [];
            foreach ((new NetworkServices())->services() as $svc) {
                $managed[$svc['key']] = $svc['managed'];
            }
            // No readable .fognetwork means the settings are unknown, not
            // "not managed". The installer removes the file when it cannot
            // rewrite it, so a FOG-managed server can be in this state.
            // Keep the rows until the file is back.
            if (self::settingsUnknown(
                $managed['dhcp4'] ?? [],
                $managed['dhcp6'] ?? []
            )) {
                $this->_logChange(
                    _('The network settings file is missing or gives no settings, so the leases are not updated')
                );
                return;
            }
            $sources = self::sources(
                $managed['dhcp4'] ?? [],
                $managed['dhcp6'] ?? []
            );
            if ([] === $sources) {
                $removed = $manager->replaceAll($server, []);
                self::setSetting('FOGNETSERVICESLASTREAD', self::storageNow());
                $this->_logChange(
                    $removed > 0
                    ? sprintf(
                        '%s (%d)',
                        _('DHCP is not managed by FOG, leases removed'),
                        $removed
                    )
                    : _('DHCP is not managed by FOG on this server')
                );
                return;
            }
            $rows = [];
            foreach ($sources as $source) {
                $found = self::readRows($source);
                if (null === $found) {
                    $this->_logChange(
                        sprintf(
                            _('Could not read a lease file, or it is over '
                                . '%d MB, so the leases are not updated: %s'),
                            self::MAX_BYTES / 1048576,
                            implode(', ', $source['paths'])
                        )
                    );
                    return;
                }
                $rows = array_merge($rows, $found);
            }
            $manager->replaceAll($server, $rows);
            // Written on every successful pass, so a server with no leases
            // still shows when it was last read.
            self::setSetting('FOGNETSERVICESLASTREAD', self::storageNow());
            $this->_logChange(
                sprintf('%s: %d', _('Leases read'), count($rows))
            );
        } catch (\Throwable $e) {
            // Throwable: a database error must end this pass and not the
            // child, which the supervisor would re-fork into the same fault.
            self::outall(
                sprintf(
                    ' * %s: %s',
                    _('Reading the DHCP leases failed'),
                    $e->getMessage()
                )
            );
        }
    }
}
