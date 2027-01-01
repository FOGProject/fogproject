<?php
/**
 * The core elements accessible for all else
 *
 * PHP version 7.4+
 *
 * @category FOGCore
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Base;

/**
 * The core elements accessible for all else
 *
 * @category FOGCore
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FOGCore extends FOGBase
{
    /**
     * Seconds a host token stays usable after status/hostgetkey.php issues
     * it. service/hostinfo.php refuses an older token, and hostgetkey.php
     * issues a new one over a lock this old.
     *
     * @var int
     */
    const HOST_TOKEN_TTL = 120;
    /**
     * Returns the systems uptime
     *
     * @return array
     */
    public static function systemUptime()
    {
        exec('cat /proc/uptime', $data);
        $uptime = explode(' ', $data[0]);
        $idletime = $uptime[1];
        $uptime = (float)$uptime[0];
        $day = 86400;
        $days = floor($uptime/$day);
        $uptimestr = sprintf(
            'Up: %d %s ',
            $days,
            ngettext('day', 'days', (int)$days)
        );
        $utdelta = $uptime - ($days * $day);
        $hour = 3600;
        $hours = floor($utdelta/$hour);
        $uptimestr .= sprintf(
            '%d %s ',
            $hours,
            ngettext('hr', 'hrs', (int)$hours)
        );
        $utdelta -= $hours*$hour;
        $minute = 60;
        $minutes = floor($utdelta/$minute);
        $uptimestr .= sprintf(
            '%d %s',
            $minutes,
            ngettext('min', 'mins', (int)$minutes)
        );
        $uptime = $uptimestr;
        if (stristr(PHP_OS, 'win')) {
            $cmd = 'wmic cpu get loadpercentage /all';
            exec($cmd, $output);
            if ($output) {
                foreach ($output as &$line) {
                    if ($line && preg_match('/^[0-9]+$/', $line)) {
                        $loadAvg = $line;
                        break;
                    }
                }
            }
            $load = sprintf(
                '%s%% (%s)',
                $loadAvg,
                _('Running Windows')
            );
        } else {
            if (function_exists('sys_getloadavg')) {
                $loadAvg = sys_getloadavg();
                $load = sprintf(
                    '%.2f, %.2f, %.2f',
                    $loadAvg[0],
                    $loadAvg[1],
                    $loadAvg[2]
                );
            } else {
                $load = _('Unavailable');
            }
        }
        return [
            'uptime' => $uptime,
            'load' => $load
        ];
    }
    /**
     * Reads the CPU facts by key, because only x86 has them on fixed lines.
     *
     * @param string $cpuinfo the text of /proc/cpuinfo
     * @param string $lscpu   the output of lscpu in the C locale
     *
     * @return array cputype, cpumodel, cpuspeed and cpucache, '' if unknown
     */
    public static function cpuFacts(string $cpuinfo, string $lscpu): array
    {
        $find = static function ($text, $key) {
            foreach (explode("\n", $text) as $line) {
                $parts = explode(':', $line, 2);
                if (isset($parts[1]) && trim($parts[0]) === $key) {
                    return trim($parts[1]);
                }
            }
            return '';
        };
        $type = $find($cpuinfo, 'vendor_id');
        $model = $find($cpuinfo, 'model name');
        return [
            'cputype' => '' !== $type ? $type : $find($lscpu, 'Vendor ID'),
            'cpumodel' => '' !== $model ? $model : $find($lscpu, 'Model name'),
            'cpuspeed' => $find($cpuinfo, 'cpu MHz'),
            'cpucache' => $find($cpuinfo, 'cache size'),
        ];
    }
    /**
     * Gets the hardware information of the selected item
     *
     * @return array
     */
    public static function getHWInfo()
    {
        $cpu = self::cpuFacts(
            (string)shell_exec('cat /proc/cpuinfo'),
            (string)shell_exec('LC_ALL=C lscpu 2>/dev/null')
        );
        $memcmd = sprintf(
            '%s | %s | %s | %s',
            'free -b',
            'head -n2',
            'tail -n1',
            "awk '{print \$%d}'"
        );
        $totmem = shell_exec(sprintf($memcmd, 2));
        $usedmem = shell_exec(sprintf($memcmd, 3));
        $freemem = shell_exec(sprintf($memcmd, 4));
        $data['general'] = [
            'kernel' => php_uname('r'),
            'hostname' => php_uname('n'),
            'uptimeload' => implode(' Load: ', self::systemUptime()),
            'cputype' => $cpu['cputype'],
            'cpucount' => shell_exec('nproc'),
            'cpumodel' => $cpu['cpumodel'],
            'cpuspeed' => $cpu['cpuspeed'],
            'cpucache' => $cpu['cpucache'],
            'totmem' => self::formatByteSize($totmem),
            'usedmem' => self::formatByteSize($usedmem),
            'freemem' => self::formatByteSize($freemem),
            'fogversion' => FOG_VERSION,
            'fogchannel' => FOG_CHANNEL,
            'fogcommit' => FOG_COMMIT,
            'fogcommittime' => FOG_COMMIT_TIME,
            // The sizes above as whole bytes, for the bars of Server Information.
            'totmembytes' => (int)$totmem,
            'usedmembytes' => (int)$usedmem,
            'freemembytes' => (int)$freemem,
        ];
        $hdtotal = 0;
        $hdused = 0;
        $freespace = explode(
            "\n",
            shell_exec('df -PB1 | grep -vE "^Filesystem|shm" | awk \'!filesystem[$1]++\'')
        );
        $patmatch = '/(\d+) +(\d+) +(\d+) +\d+%/';
        $hdtotal = $hdused = $hdfree = 0;
        foreach ((array)$freespace as &$free) {
            if (!preg_match($patmatch, $free, $matches)) {
                continue;
            }
            $hdtotal += (float)$matches[1];
            $hdused += (float)$matches[2];
            unset($free);
        }
        $hdfree = (float)$hdtotal - $hdused;
        $data['filesys'] = [
            'totalspace' => self::formatByteSize($hdtotal),
            'usedspace' => self::formatByteSize($hdused),
            'freespace' => self::formatByteSize($hdfree),
            'totalbytes' => (int)$hdtotal,
            'usedbytes' => (int)$hdused,
            'freebytes' => (int)$hdfree
        ];
        $netfaces = explode(
            "\n",
            shell_exec("cat '/proc/net/dev'")
        );
        $data['nic'] = [];
        foreach ((array)$netfaces as $netface) {
            if (!preg_match('#:#', $netface)) {
                continue;
            }
            list(
                $dev_name,
                $stats_list
            ) = preg_split('/:/', $netface, 2);
            $stats_list = trim($stats_list);
            $stats = preg_split(
                '/\s+/',
                $stats_list
            );
            $dev_name = trim($dev_name);
            $macfile = '/sys/class/net/' . $dev_name . '/address';
            $mac = '';
            if (is_readable($macfile)) {
                $mac = trim((string)file_get_contents($macfile));
            }
            $data['nic'][$dev_name] = sprintf(
                '%s$$%s$$%s$$%s$$%s$$%s',
                $dev_name,
                $stats[0],
                $stats[8],
                ($stats[2] + $stats[10]),
                ($stats[3] + $stats[11]),
                $mac
            );
            unset($netface);
        }
        print json_encode($data);
        exit;
    }
    /**
     * Sets the environment for us
     *
     * @return void
     */
    public static function setEnv()
    {
        $plugins = self::getActivePlugins();
        self::$pluginsUnread = null === $plugins;
        self::$pluginsinstalled = (array)$plugins;
        $getSettings = [
            'FOG_HOST_LOOKUP',
            'FOG_MEMORY_LIMIT',
            'FOG_TZ_INFO',
            'FOG_VIEW_DEFAULT_SCREEN',
        ];
        list(
            $hostLookup,
            $memoryLimit,
            $tzInfo,
            $view
        ) = self::getSetting($getSettings);
        self::$defaultscreen = $view;
        self::$fogpingactive = $hostLookup;
        self::$timeZoneUnread = self::isTimeZoneUnread($tzInfo);
        $GLOBALS['TimeZone'] = $tzInfo ?? (ini_get('date.timezone') ?: 'UTC');
        ini_set('max_input_vars', 10000);
        $memorySet = preg_replace('#M#', '', ini_get('memory_limit'));
        if ($memorySet < $memoryLimit) {
            if (is_numeric($memoryLimit)) {
                ini_set('memory_limit', sprintf('%dM', $memoryLimit));
            }
        }
        // class-name consumer: getClass() resolves either spelling.
        return self::getClass(__CLASS__);
    }
}
