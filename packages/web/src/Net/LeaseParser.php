<?php
/**
 * Turns the text of a DHCP lease file into rows. A pure parser: no I/O.
 *
 * PHP version 7.4+
 *
 * @category LeaseParser
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

/**
 * Turns the text of a DHCP lease file into rows.
 *
 * Three formats: the dnsmasq lease file, the Kea memfile CSV, and the ISC
 * dhcpd.leases file. Each method takes the text and returns a list of rows.
 * Each row has the keys family ('v4' or 'v6'), address, mac, duid, hostname
 * and expires (a unix timestamp, or null for a lease that never expires).
 *
 * The class reads no file and runs no command. FOGNetworkServices reads the
 * file as root and gives the text to this class, so a test can feed it a
 * captured file.
 *
 * EVERY FIELD IS HOSTILE INPUT. A DHCP client chooses its own hostname, and
 * the lease file holds it as sent. So each value is cut to the size of the
 * networkLeases column it goes into, a MAC or a DUID that does not have the
 * right shape becomes '', an address that is not an address drops the row,
 * and a hostname keeps printable ASCII only. A hostname with a control
 * character, or with a character outside the three-byte UTF-8 range the
 * column holds, would otherwise reach the page or fail the INSERT for every
 * lease after it.
 *
 * Not handled: the ISC dhcpd6.leases format (ia-na blocks). Its client
 * identifier is an octal-escaped string and its times are not in the
 * dhcpd.leases format, so it needs a parser of its own.
 *
 * @category LeaseParser
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class LeaseParser
{
    /**
     * The size of networkLeases.nlHostname.
     *
     * @var int
     */
    const MAX_HOSTNAME = 255;
    /**
     * The size of networkLeases.nlDUID.
     *
     * @var int
     */
    const MAX_DUID = 255;
    /**
     * The size of networkLeases.nlAddress, the longest text form of IPv6.
     *
     * @var int
     */
    const MAX_ADDRESS = 45;
    /**
     * Parses a dnsmasq lease file.
     *
     * A v4 line is "expiry mac address hostname clientid". A line "duid
     * <server-duid>" switches to v6, and a v6 line is "expiry iaid address
     * hostname client-duid". A hostname or an id of "*" means none. An expiry
     * of 0 means the lease never expires.
     *
     * @param string $text the file's text
     *
     * @return array the rows
     */
    public static function dnsmasq(string $text): array
    {
        $rows = [];
        $v6 = false;
        foreach (self::_lines($text) as $line) {
            $f = preg_split('/\s+/', trim($line), -1, PREG_SPLIT_NO_EMPTY);
            if (!is_array($f) || [] === $f) {
                continue;
            }
            if ('duid' === $f[0]) {
                $v6 = true;
                continue;
            }
            if (count($f) < 4 || !ctype_digit($f[0])) {
                continue;
            }
            $address = self::_address($f[2], $v6 ? 'v6' : 'v4');
            if ('' === $address) {
                continue;
            }
            $rows[] = [
                'family' => $v6 ? 'v6' : 'v4',
                'address' => $address,
                'mac' => $v6 ? '' : self::mac($f[1]),
                'duid' => $v6 ? self::_duid($f[4] ?? '') : '',
                'hostname' => self::_hostname('*' === $f[3] ? '' : $f[3]),
                'expires' => (int)$f[0] > 0 ? (int)$f[0] : null,
            ];
        }
        return $rows;
    }
    /**
     * Parses a Kea memfile CSV.
     *
     * The header row names the columns, so the v4 and the v6 file both work.
     * Kea appends a row for every change, so a later row for an address
     * replaces an earlier one. Only then are the rows that are not a live
     * lease dropped: a state that is not 0 (declined, or expired and
     * reclaimed), and a valid_lifetime of 0, which is how Kea records a
     * release. Doing it in that order is what makes a release remove the
     * lease it follows.
     *
     * @param string $text the file's text
     *
     * @return array the rows
     */
    public static function keaCsv(string $text): array
    {
        return self::keaCsvFiles([$text]);
    }
    /**
     * Parses several Kea memfile CSV files as one history.
     *
     * Kea's cleanup run (lfc-interval) rewrites the file: the leases that
     * did not change move to "<file>.2" (to "<file>.1" while the run is in
     * progress) and the main file holds only what changed since. So the
     * files are given oldest first, and a later file's row for an address
     * replaces an earlier file's, exactly as a later row does inside one
     * file. Each file has its own header row. A file with no address column
     * adds nothing.
     *
     * @param array $texts the files' texts, oldest first
     *
     * @return array the rows
     */
    public static function keaCsvFiles(array $texts): array
    {
        $latest = [];
        foreach ($texts as $text) {
            self::_keaRows((string)$text, $latest);
        }
        return self::_keaLive($latest);
    }
    /**
     * Adds one Kea file's rows to the latest row of each address.
     *
     * @param string $text   the file's text
     * @param array  $latest address => row, changed in place
     *
     * @return void
     */
    private static function _keaRows(string $text, array &$latest): void
    {
        $col = null;
        foreach (self::_lines($text) as $line) {
            if ('' === trim($line)) {
                continue;
            }
            $f = str_getcsv($line, ',', '"', '');
            if (null === $col) {
                $col = array_flip(array_map('trim', $f));
                if (!isset($col['address'])) {
                    return;
                }
                continue;
            }
            $get = function ($name) use ($col, $f) {
                return isset($col[$name], $f[$col[$name]])
                    ? trim((string)$f[$col[$name]])
                    : '';
            };
            $address = strtolower($get('address'));
            if ('' === $address) {
                continue;
            }
            $latest[$address] = [
                'address' => $address,
                'hwaddr' => $get('hwaddr'),
                'duid' => $get('duid'),
                'hostname' => $get('hostname'),
                'expire' => $get('expire'),
                'state' => $get('state'),
                'valid' => $get('valid_lifetime'),
            ];
        }
    }
    /**
     * The rows that are live leases, from the latest row of each address.
     *
     * @param array $latest address => row
     *
     * @return array the rows
     */
    private static function _keaLive(array $latest): array
    {
        $rows = [];
        foreach ($latest as $r) {
            if ('' !== $r['state'] && '0' !== $r['state']) {
                continue;
            }
            if ('' !== $r['valid'] && 0 === (int)$r['valid']) {
                continue;
            }
            $family = false !== strpos($r['address'], ':') ? 'v6' : 'v4';
            $address = self::_address($r['address'], $family);
            if ('' === $address) {
                continue;
            }
            $rows[] = [
                'family' => $family,
                'address' => $address,
                'mac' => self::mac($r['hwaddr']),
                'duid' => 'v6' === $family ? self::_duid($r['duid']) : '',
                'hostname' => self::_hostname($r['hostname']),
                'expires' => ctype_digit($r['expire']) && (int)$r['expire'] > 0
                    ? (int)$r['expire']
                    : null,
            ];
        }
        return $rows;
    }
    /**
     * Parses an ISC dhcpd.leases file.
     *
     * Each "lease <ip> { ... }" block is one lease. dhcpd appends a block
     * for every change, so a later block for the same address replaces an
     * earlier one, and only then is a block that is not "binding state
     * active" dropped. The times are UTC. "ends never" is a lease with no
     * expiry. A block's nested braces are skipped, and so are the ia-na
     * blocks of a dhcpd6.leases file (see the class comment).
     *
     * @param string $text the file's text
     *
     * @return array the rows
     */
    public static function isc(string $text): array
    {
        $latest = [];
        $address = '';
        $depth = 0;
        $block = [];
        foreach (self::_lines($text) as $line) {
            $line = trim($line);
            if (0 === $depth) {
                if (preg_match('/^lease\s+(\S+)\s*\{$/', $line, $m)) {
                    $address = $m[1];
                    $depth = 1;
                    $block = [];
                } elseif (substr($line, -1) === '{') {
                    // A block this parser does not read, such as ia-na.
                    $address = '';
                    $depth = 1;
                    $block = [];
                }
                continue;
            }
            // The braces outside quoted strings. A hostname is a quoted
            // string and may hold either brace.
            $bare = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '""', $line);
            $depth += substr_count((string)$bare, '{');
            $depth -= substr_count((string)$bare, '}');
            if ($depth > 0) {
                if (1 === $depth) {
                    $block[] = $line;
                }
                continue;
            }
            $depth = 0;
            if ('' !== $address) {
                $latest[strtolower($address)] = $block;
            }
            $address = '';
        }
        $rows = [];
        foreach ($latest as $address => $block) {
            $row = self::_iscBlock($address, $block);
            if (null !== $row) {
                $rows[] = $row;
            }
        }
        return $rows;
    }
    /**
     * One ISC lease block as a row.
     *
     * @param string $address the lease's address
     * @param array  $block   the lines directly inside the block
     *
     * @return array|null the row, null when the lease is not a live v4 lease
     */
    private static function _iscBlock(string $address, array $block): ?array
    {
        $address = self::_address($address, 'v4');
        if ('' === $address) {
            return null;
        }
        $active = false;
        $mac = '';
        $host = '';
        $expires = null;
        foreach ($block as $line) {
            if (preg_match('/^binding state (\S+);$/', $line, $m)) {
                $active = 'active' === $m[1];
            } elseif (preg_match('/^hardware ethernet (\S+);$/', $line, $m)) {
                $mac = self::mac($m[1]);
            } elseif (preg_match(
                '/^client-hostname "((?:[^"\\\\]|\\\\.)*)";$/',
                $line,
                $m
            )) {
                $host = self::_hostname($m[1]);
            } elseif ('ends never;' === $line) {
                $expires = null;
            } elseif (preg_match(
                '/^ends \d (\d{4})\/(\d\d)\/(\d\d) (\d\d):(\d\d):(\d\d);$/',
                $line,
                $m
            )) {
                $expires = gmmktime(
                    (int)$m[4],
                    (int)$m[5],
                    (int)$m[6],
                    (int)$m[2],
                    (int)$m[3],
                    (int)$m[1]
                );
            }
        }
        if (!$active) {
            return null;
        }
        return [
            'family' => 'v4',
            'address' => $address,
            'mac' => $mac,
            'duid' => '',
            'hostname' => $host,
            'expires' => $expires,
        ];
    }
    /**
     * Normalizes a MAC address to lower-case colon form.
     *
     * @param string $mac a MAC with ':', '-' or '.' between octets, or none
     *
     * @return string "aa:bb:cc:dd:ee:ff", or '' when it is not a 6-octet MAC
     */
    public static function mac(string $mac): string
    {
        $hex = strtolower(str_replace([':', '-', '.'], '', trim($mac)));
        if (!preg_match('/^[0-9a-f]{12}$/', $hex)) {
            return '';
        }
        return implode(':', str_split($hex, 2));
    }
    /**
     * The lines of a file, whatever its line ending.
     *
     * @param string $text the file's text
     *
     * @return array the lines
     */
    private static function _lines(string $text): array
    {
        return preg_split('/\r\n|\n|\r/', $text) ?: [];
    }
    /**
     * Checks an address against the family the file layout says it has.
     *
     * @param string $address the address as the file wrote it
     * @param string $family  'v4' or 'v6'
     *
     * @return string the address in the form PHP prints, '' when it is not
     *                an address of that family
     */
    private static function _address(string $address, string $family): string
    {
        $flag = 'v4' === $family ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6;
        if (false === filter_var($address, FILTER_VALIDATE_IP, $flag)) {
            return '';
        }
        return substr(strtolower($address), 0, self::MAX_ADDRESS);
    }
    /**
     * A DUID in lower-case colon-separated hex.
     *
     * @param string $duid the DUID as the file wrote it
     *
     * @return string the DUID, '' when it is "*" or has another shape
     */
    private static function _duid(string $duid): string
    {
        $duid = strtolower(trim($duid));
        if (!preg_match('/^[0-9a-f]{2}(?::[0-9a-f]{2})*$/', $duid)) {
            return '';
        }
        return substr($duid, 0, self::MAX_DUID);
    }
    /**
     * A hostname the page can show.
     *
     * Keeps printable ASCII only. That drops every control character, and
     * every multibyte character, because the column is utf8mb3 and a
     * four-byte character fails an INSERT. The result is cut to the column.
     *
     * @param string $name the hostname as the file wrote it
     *
     * @return string the hostname
     */
    private static function _hostname(string $name): string
    {
        $name = (string)preg_replace('/[^\x20-\x7E]/', '', $name);
        return substr(trim($name), 0, self::MAX_HOSTNAME);
    }
}
