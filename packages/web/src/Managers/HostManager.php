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
use FOG\Db\PDODB;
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
     * path applies the same rule. Its row is still scored, so it can tie with
     * an approved host or outscore it, and then the answer is null.
     *
     * Register mode has one exception (_hostMadeForIt(), #4642): the host
     * that register mode itself made for this hardware is found although a
     * pending row ties with it.
     *
     * @param array      $ids  field => raw value, keyed by
     *                         SmbiosIdentity::FIELDS
     * @param array|null $macs the MACs the computer sent; null takes the ones
     *                         of this request
     * @param bool       $madeForIt false leaves out the exception of register
     *                              mode
     *
     * @return int|null
     */
    public static function resolveHostBySmbios(array $ids, ?array $macs = null, bool $madeForIt = true)
    {
        $filter = SmbiosIdentity::usable($ids);
        if (empty($filter)) {
            return null;
        }
        $rows = (array)Route::getList('inventory', SmbiosIdentity::storedForms($filter), 'OR');
        $hostID = self::_approvedHost(SmbiosIdentity::pick($filter, $rows));
        if (null !== $hostID || !$madeForIt
            || 'register' !== strtolower(trim((string)self::getSetting('FOG_HOST_IDENTIFY_SMBIOS')))
        ) {
            return $hostID;
        }
        return self::_hostMadeForIt($filter, $rows, $ids, $macs ?? self::$postedMacs);
    }
    /**
     * The id, when it is of a host that is approved.
     *
     * @param int|null $hostID the host pick() named
     *
     * @return int|null
     */
    private static function _approvedHost($hostID)
    {
        if (null === $hostID) {
            return null;
        }
        $Host = new Host($hostID);
        return $Host->isValid() && !$Host->get('pending') ? $hostID : null;
    }
    /**
     * The host that register mode made for this hardware, when only pending
     * rows hide it (#4642).
     *
     * An agent can make a pending host of a computer that FOG registered. Its
     * row ties with the registered host. So score again without the pending
     * rows. Accept only a host whose primary MAC is the one computed from
     * these values (madeForFirmware()). A UUID can be copied, so never when a
     * pending host of these rows holds a MAC that the computer sent: the
     * pending host is this computer, and its MAC decides.
     *
     * @param array $filter the usable reported values
     * @param array $rows   the inventory rows of the first scoring
     * @param array $ids    field => value the computer reported
     * @param array $macs   the MACs the computer sent
     *
     * @return int|null
     */
    private static function _hostMadeForIt(array $filter, array $rows, array $ids, array $macs)
    {
        $hostOf = static function ($row) {
            return (int)(((array)$row)['hostID'] ?? 0);
        };
        $hostIDs = array_map($hostOf, array_values($rows));
        if (!$hostIDs) {
            return null;
        }
        // A read that fails looks like "no pending host" or "no such MAC".
        $failedReads = PDODB::$failedQueries;
        $pending = array_map(
            'intval',
            (array)Route::getIds('host', ['id' => $hostIDs, 'pending' => [1]], 'id')
        );
        if (!$pending
            || ($macs && Route::getIds('macaddressassociation', ['hostID' => $pending, 'mac' => $macs], 'hostID'))
        ) {
            return null;
        }
        $hostID = self::_approvedHost(
            SmbiosIdentity::pick(
                $filter,
                array_filter(
                    $rows,
                    static function ($row) use ($hostOf, $pending) {
                        return !in_array($hostOf($row), $pending, true);
                    }
                )
            )
        );
        if (null === $hostID
            || !MachineIdentity::madeForFirmware($hostID, $ids)
            || $failedReads !== PDODB::$failedQueries
        ) {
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
     * The boot menu, registration, the FOS inventory post and the ordinary
     * fog-agent enrollment call it. An agent with the directory feature has a
     * resolver of its own, MachineIdentity::resolve(). Each passes the values
     * it already decodes: getHostItem() cannot, because its callers send the
     * same field names in different encodings (ADR 0039).
     *
     * Every mode but `off` asks the hardware identity. A unique match on a
     * tied host is the answer. A match on another host counts in enforce and
     * register mode at boot and registration. For the agent it counts, in
     * each of the modes, only when the serials prove that every tied host is
     * another machine (shared adapters, forum 18319). No match counts when
     * the reported serial contradicts the one of that host: a copied UUID
     * names a host that this computer is not.
     *
     * No answer means that a person must decide: the caller then refuses, and
     * never picks one of the tied hosts. One line in the error log names the
     * tied hosts and what decided.
     *
     * A computer whose hosts match by an additional MAC only can also be a
     * new one that uses shared adapters. A failed read is never proof of it.
     * - In register mode it is proven new when no host matches the hardware
     *   and the hardware shows that every tied host is another machine
     *   (MachineIdentity::hardwareClash()). Boot and registration both accept
     *   that.
     * - Else registration makes a new host only when no host has the FIRST
     *   MAC. The computer can be a tied host with a replaced network card,
     *   and that host would then be registered twice.
     * - Else boot shows the menu of an unregistered computer when any MAC is
     *   free.
     *
     * @param MacTie $tie    the tie that getHostByMacAddresses() threw
     * @param array  $ids    field => decoded value, keyed by
     *                       SmbiosIdentity::FIELDS
     * @param string $source who asks: boot, registration, inventory or agent.
     *                       An inventory gets the answer of a registration
     *
     * @throws \Exception for the agent, when the hardware cannot be read
     *
     * @return int|null the host ID, 0 when a person must decide, null when
     *                  the computer is new ($tie->free has its own MACs,
     *                  if any)
     */
    public static function settleMacTie(MacTie $tie, array $ids, $source)
    {
        $agent = 'agent' === $source;
        $queries = PDODB::$failedQueries;
        $mode = SmbiosIdentity::mode(self::getSetting('FOG_HOST_IDENTIFY_SMBIOS'));
        $usable = SmbiosIdentity::usable($ids);
        $smbiosID = 0;
        $clash = null;
        $allOthers = false;
        $unread = $tie->unread;
        if (!$unread && 'off' !== $mode) {
            try {
                $smbiosID = (int)self::resolveHostBySmbios($ids, $tie->macs, !$agent);
                $clash = MachineIdentity::serialClash($smbiosID, $usable);
                $allOthers = !in_array(
                    null,
                    array_map(
                        // For an agent only a serial proves it, as in
                        // MachineIdentity::resolve(): a UUID can be copied.
                        function ($hostID) use ($usable, $agent, $mode) {
                            return $agent
                                ? MachineIdentity::serialClash($hostID, $usable)
                                : MachineIdentity::hardwareClash($hostID, $usable, $mode);
                        },
                        $tie->hostIDs
                    ),
                    true
                );
            } catch (\Exception $e) {
                if ($agent) {
                    throw $e;
                }
                $unread = true;
            }
        }
        // Most failed reads do not throw. They look like a missing row.
        $unread = $unread || $queries !== PDODB::$failedQueries;
        $counts = !$unread
            && $smbiosID > 0
            && null === $clash
            && (in_array($smbiosID, $tie->hostIDs, true)
            || ($agent ? $allOthers : SmbiosIdentity::enforces($mode)));
        $new = false;
        if (!$unread && !$agent && $tie->additional) {
            // Registration can also add the free MACs to the host that counts.
            $tie->free = self::_freeMacs($tie->macs);
            if (!$counts) {
                $tie->unread = $unread = $queries !== PDODB::$failedQueries;
                $tie->proven = !$unread && 'register' === $mode && $smbiosID < 1 && $allOthers;
                $new = !$unread && ($tie->proven
                    || ('boot' === $source ? [] !== $tie->free : $tie->firstIsFree()));
            }
        }
        $name = function ($hostID) {
            return sprintf(
                '"%s" (id %d)',
                (new Host($hostID))->get('name'),
                $hostID
            );
        };
        if ($tie->unread) {
            $found = 'the MACs could not be read, a database read failed';
        } elseif ($unread) {
            $found = 'SMBIOS could not be read, a database read failed';
        } elseif ('off' === $mode) {
            $found = 'SMBIOS not read';
        } elseif ($smbiosID < 1) {
            $found = 'SMBIOS resolved no host';
        } else {
            $found = 'SMBIOS resolved ' . $name($smbiosID)
                . (null === $clash ? '' : ", but its $clash contradicts the firmware");
        }
        if ($counts) {
            $decision = 'SMBIOS decides';
        } elseif ($new) {
            // An inventory makes no host, so a new computer is refused.
            $decision = 'inventory' === $source
                ? 'no host, nothing stored'
                : 'handled as an unregistered machine on shared adapters';
        } else {
            $decision = 'no decision, an administrator must correct the MACs';
        }
        error_log(
            sprintf(
                'FOG host identity (%s, %s): MAC %s tied between %s; %s; %s',
                $source,
                $mode,
                implode(',', $tie->macs),
                implode(', ', array_map($name, $tie->hostIDs)),
                $found,
                $decision
            )
        );
        if ($new) {
            return null;
        }
        return $counts ? $smbiosID : 0;
    }
    /**
     * The MACs that no host has. A pending MAC of a host is not free.
     *
     * @param array $macs the MACs of a computer
     *
     * @return array empty also when the read fails
     */
    private static function _freeMacs(array $macs): array
    {
        $queries = PDODB::$failedQueries;
        $held = Route::getIds('macaddressassociation', ['mac' => $macs], 'mac');
        if ($queries !== PDODB::$failedQueries) {
            return [];
        }
        return array_values(
            array_diff(
                array_map('strtolower', $macs),
                array_map('strtolower', (array)$held)
            )
        );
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
     *                and several hosts hold the same highest number of them;
     *                with $anyTie also when several hosts match and none has
     *                its primary MAC among them; and when a failed read hides
     *                which of several hosts has the most of them
     *
     * @return void
     */
    public function getHostByMacAddresses($macs, $anyTie = false)
    {
        // The lines of the last conflict. The check-in of the FOG Client asks
        // two times in one request, and the log needs them once (#4547).
        static $logged = [];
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
        $queries = PDODB::$failedQueries;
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
            $text = _('Unable to determine the suspected true host') . ': ' . implode(', ', $matched);

            if (count($MACHost ?? []) < 1) {
                if ($anyTie) {
                    throw new MacTie(
                        $text,
                        $matched,
                        $macs,
                        true,
                        $queries !== PDODB::$failedQueries
                    );
                }
                return;
            }
            if (count($MACHost ?? []) > 1 && count($macs ?? []) > 0) {
                $hostIDCounts = [];
                $lines = [_('Error multiple hosts returned for list of mac addresses').'.'];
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
                        $lines[] = sprintf(
                            '%s: %s, %s: %s, %s: %s',
                            _('MAC'),
                            $mac,
                            _('Host ID'),
                            $hostID,
                            _('Hostname'),
                            (new Host($hostID))->get('name')
                        );
                        if (!isset($hostIDCounts[$hostID])) {
                            $hostIDCounts[$hostID] = 0;
                        }
                        $hostIDCounts[$hostID]++;
                    }
                }
                // Print them in the error log.
                if ($lines !== $logged) {
                    foreach ($lines as $line) {
                        error_log($line);
                    }
                    $logged = $lines;
                }
                // A failed read counts as no MAC, so the votes prove nothing.
                if ($queries !== PDODB::$failedQueries) {
                    throw new MacTie(
                        $text,
                        $matched,
                        $macs,
                        false,
                        true
                    );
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
