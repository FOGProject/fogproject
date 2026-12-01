<?php
/**
 * Reads this server's DHCP lease files into the database.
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

use FOG\Managers\NetworkLeaseManager;
use FOG\Net\LeaseParser;
use FOG\Net\NetworkServices;

/**
 * Reads this server's DHCP lease files into the database.
 *
 * A ROOT DAEMON, because the lease files are not the web user's to read. Kea
 * keeps /var/lib/kea at 0750 for its own user, and an SELinux host in
 * enforcing mode stops httpd_t from reading the dhcpd and dnsmasq state
 * files. So this daemon reads them and replaces the whole networkLeases
 * table, and FOG Configuration -> DHCP Leases reads the table. It runs on
 * the master node only: a storage node's database account cannot write.
 *
 * It is named for network services, not for leases, because the next phase
 * extends it to apply DHCP configuration, which also needs root.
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
     * Where to get the service's sleeptime.
     *
     * @var string
     */
    public static $sleeptime = 'FOGNETSERVICESSLEEPTIME';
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
