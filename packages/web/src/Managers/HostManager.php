<?php
/**
 * Manager class for Hosts.
 *
 * PHP version 7.4+
 *
 * @category HostManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Agent\MachineIdentity;
use FOG\Base\FOGManagerController;
use FOG\Base\SmbiosIdentity;
use FOG\Exception\MacTie;
use FOG\Items\Host;
use FOG\Router\Route;

/**
 * Manager class for Hosts.
 *
 * @category HostManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HostManager extends FOGManagerController
{
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'hosts';
    /**
     * Resolve a booting machine to a host by what its firmware reports.
     *
     * Returns an id rather than setting self::$Host so the caller can hold
     * the MAC's answer and this one side by side -- FOG_HOST_IDENTIFY_SMBIOS
     * in `log` mode exists to report where the two disagree.
     *
     * A pending host is never returned: it is not a host yet, and the MAC
     * path applies the same rule.
     *
     * @param array $ids field => raw value, keyed by SmbiosIdentity::FIELDS
     *
     * @return int|null
     */
    public static function resolveHostBySmbios(array $ids)
    {
        $filter = SmbiosIdentity::usable($ids);
        if (empty($filter)) {
            return null;
        }
        $rows = Route::getList('inventory', $filter, 'OR');
        $hostID = SmbiosIdentity::pick($filter, (array)$rows);
        if (null === $hostID) {
            return null;
        }
        $Host = new Host($hostID);
        if (!$Host->isValid() || $Host->get('pending')) {
            return null;
        }
        return $hostID;
    }
    /**
     * Find a unique host by UUID, system serial, board serial and asset tag,
     * leaving it in self::$Host.
     *
     * Kept for callers of the original signature; the decision now lives in
     * SmbiosIdentity::pick() behind resolveHostBySmbios().
     *
     * @param string $sysuuid   The UUID to search
     * @param string $mbserial  The MB Serial to search
     * @param string $sysserial The system serial to search
     * @param string $caseasset The chassis asset tag to search
     *
     * @return void
     */
    public static function getHostByUuidAndSerial(
        $sysuuid,
        $mbserial,
        $sysserial,
        $caseasset = ''
    ) {
        $hostID = self::resolveHostBySmbios(
            [
                'sysuuid' => $sysuuid,
                'sysserial' => $sysserial,
                'mbserial' => $mbserial,
                'caseasset' => $caseasset
            ]
        );
        self::$Host = new Host((int)$hostID);
    }
    /**
     * Which host a computer is when its MAC addresses tie (#4506).
     *
     * The one place that decides a tie. The boot menu, registration and the
     * fog-agent enrollment call it, each with the values it already decodes:
     * getHostItem() cannot, because its callers send the same field names in
     * different encodings (ADR 0039).
     *
     * Every mode but `off` asks the hardware identity. A unique match on a
     * tied host is the answer. A match on another host counts only when
     * $outside says so. No match counts when the serial that the computer
     * reports contradicts the one of that host: a copied UUID names a host
     * that this computer is not (MachineIdentity::serialClash()).
     *
     * No answer means that a person must decide: the caller then refuses, and
     * never picks one of the tied hosts. One line in the error log names the
     * tied hosts and what decided.
     *
     * One case is neither: the computer is provably new. In register mode the
     * reported serial contradicts every tied host, no host matches, and no
     * tied host has its primary MAC here. It then stays an unregistered
     * computer, as with one shared adapter (SmbiosIdentity::
     * registrationAction(), forum 18319).
     *
     * @param MacTie    $tie     the tie that getHostByMacAddresses() threw
     * @param array     $ids     field => decoded value, keyed by
     *                           SmbiosIdentity::FIELDS
     * @param string    $source  who asks, for the log
     * @param bool|null $outside whether a match on a host outside the tie
     *                           counts. Null: only where the hardware
     *                           overrules a MAC (enforce and register), and
     *                           the computer can be a new one
     *
     * @return int|null the host ID, 0 when a person must decide, null when
     *                  the computer is new
     */
    public static function settleMacTie(MacTie $tie, array $ids, $source, $outside = null)
    {
        $mode = SmbiosIdentity::mode(self::getSetting('FOG_HOST_IDENTIFY_SMBIOS'));
        $reads = 'off' !== $mode;
        $smbiosID = $reads ? (int)self::resolveHostBySmbios($ids) : 0;
        $usable = SmbiosIdentity::usable($ids);
        $clash = MachineIdentity::serialClash($smbiosID, $usable);
        $new = 'register' === $mode && $tie->additional && null === $outside && $smbiosID < 1;
        foreach ($new ? $tie->hostIDs : [] as $hostID) {
            $new = $new && null !== MachineIdentity::serialClash($hostID, $usable);
        }
        $counts = $smbiosID > 0
            && null === $clash
            && (in_array($smbiosID, $tie->hostIDs, true)
            || ($outside ?? SmbiosIdentity::enforces($mode)));
        $name = function ($hostID) {
            return sprintf(
                '"%s" (id %d)',
                (new Host($hostID))->get('name'),
                $hostID
            );
        };
        if (!$reads) {
            $found = 'SMBIOS not read';
        } elseif ($smbiosID < 1) {
            $found = 'SMBIOS resolved no host';
        } else {
            $found = 'SMBIOS resolved ' . $name($smbiosID)
                . (null === $clash ? '' : ", but its $clash contradicts the firmware");
        }
        error_log(
            sprintf(
                'FOG host identity (%s, %s): MAC %s tied between %s; %s; %s',
                $source,
                $mode,
                implode(',', $tie->macs),
                implode(', ', array_map($name, $tie->hostIDs)),
                $found,
                $counts ? 'SMBIOS decides' : (
                    $new
                    ? 'its serial contradicts every one, handled as an unregistered machine'
                    : 'no decision, an administrator must correct the MACs'
                )
            )
        );
        if ($new) {
            return null;
        }
        return $counts ? $smbiosID : 0;
    }
    /**
     * Returns a single host object based on the passed MACs.
     *
     * @param array|string $macs the macs to search for the host; a bare
     *                            string or a stringable is wrapped
     * @param bool         $anyTie also throw when several hosts match and
     *                            none of them by its primary MAC. Without it
     *                            that finds no host, as an unknown MAC does:
     *                            the FOG Client then goes by its host name
     *
     * @throws MacTie when more than one host has its primary MAC among them,
     *                and several hosts hold the same highest number of them
     *
     * @return void
     */
    public function getHostByMacAddresses($macs, $anyTie = false)
    {
        self::$Host = new Host();
        if (!is_array($macs)) {
            $macs = [$macs];
        }
        // Coerce each entry to a string (a MACAddress object, for example,
        // stringifies to its mac) and drop empties. Anything that cannot be
        // stringified is discarded rather than fataling strlen() on PHP 8.
        $macs = array_values(
            array_filter(
                array_map(
                    static function ($mac) {
                        if (is_scalar($mac)
                            || (is_object($mac)
                            && method_exists($mac, '__toString'))
                        ) {
                            return (string)$mac;
                        }
                        return '';
                    },
                    $macs
                ),
                'strlen'
            )
        );
        if (count($macs) < 1) {
            return;
        }
        $find = [
            'pending' => [0, ''],
            'mac' => $macs
        ];
        $MACHost = array_unique(Route::getIds('macaddressassociation', $find, 'hostID'));
        if (count($MACHost) < 1) {
            return;
        }
        if (count($MACHost) > 1) {
            // A temporary firmware host never outvotes or ties a regular one.
            $MACHost = Host::preferRegular($MACHost);
        }
        if (count($MACHost) > 1) {
            $matched = $MACHost;
            $find['primary'] = 1;
            $MACHost = array_intersect(
                array_unique(Route::getIds('macaddressassociation', $find, 'hostID')),
                $matched
            );
            $macs = (array)$macs;

            if (count($MACHost ?? []) < 1) {
                if ($anyTie) {
                    throw new MacTie(
                        _('Unable to determine the suspected true host') . ': '
                        . implode(', ', $matched),
                        $matched,
                        $macs,
                        true
                    );
                }
                return;
            }
            if (count($MACHost ?? []) > 1 && count($macs ?? []) > 0) {
                $hostIDCounts = [];
                error_log(_('Error multiple hosts returned for list of mac addresses').'.');
                foreach ($macs as $mac) {

                    // So we can loop and print the individual host IDs
                    // as they're associated to devices.
                    $hostIDs = array_intersect(
                        Route::getIds('macaddressassociation', ['pending' => [0, ''], 'mac' => [$mac]], 'hostID'),
                        $matched
                    );
                    // Loop through the hostIDs
                    // and whichever host id occurs the most
                    // can be suspected "true" host and we can
                    // return that one.
                    foreach ($hostIDs as $hostID) {
                        $err = sprintf(
                            '%s: %s, %s: %s, %s: %s',
                            _('MAC'),
                            $mac,
                            _('Host ID'),
                            $hostID,
                            _('Hostname'),
                            (new Host($hostID))->get('name')
                        );
                        // Print it in the error log.
                        error_log($err);
                        if (!isset($hostIDCounts[$hostID])) {
                            $hostIDCounts[$hostID] = 0;
                        }
                        $hostIDCounts[$hostID]++;
                    }
                }
                // Sort host ID by frequency (descending order) and get the most frequent one
                arsort($hostIDCounts);
                $mostFrequentHostIDs = array_keys($hostIDCounts, self::maxId($hostIDCounts));

                // Check if there is a tie for the most frequent host ID
                if (count($mostFrequentHostIDs) > 1) {
                    throw new MacTie(
                        _('Unable to determine the suspected true host'). '.'
                        . ' ' . _('Most Frequent Host IDs') . ': '
                        . '[' . _('Host ID') . '] => ' . _('Count'). ': '
                        . print_r($hostIDCounts, 1),
                        $mostFrequentHostIDs,
                        $macs
                    );
                }

                // Logging for notice somewhere
                error_log(
                    sprintf(
                        '%s: %s. %s: %s. %s. %s: %s',
                        _('Found the most used ID'),
                        $mostFrequentHostIDs[0],
                        _('Hostname'),
                        (new Host($mostFrequentHostIDs[0]))->get('name'),
                        _('Assuming this is the intended host to resolve the MAC conflict'),
                        _('List of MACs'),
                        implode(', ', $macs)
                    )
                );
                $MACHost = $mostFrequentHostIDs;
            }
        }
        self::$Host = new Host(self::maxId($MACHost));
    }
}
