<?php
/**
 * Live directory identity resolution for an enrolled agent.
 *
 * PHP version 7.4+
 *
 * @category DirectoryMembership
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Agent;

use FOG\Base\FOGBase;
use FOG\Base\FOGCore;
use FOG\Base\SmbiosIdentity;
use FOG\Boot\Registration;
use FOG\Db\PDODB;
use FOG\Exception\MacTie;
use FOG\Items\Host;
use FOG\Managers\HostManager;
use FOG\Router\Route;

/**
 * Decides which host a machine's live SMBIOS and MAC values name.
 *
 * Authentication remains the existing client certificate. This class only
 * answers whether the identity the machine reports still names the host the
 * certificate is bound to, so a directory join cannot act on the wrong host.
 *
 * @category DirectoryMembership
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class MachineIdentity extends FOGBase
{
    /**
     * The feature token an agent sends to opt in to this check.
     *
     * @var string
     */
    const FEATURE = 'directory-join-target-v1';

    /**
     * The most MACs an identity may name, on both enrollment paths. A
     * longer list is a conflict with no host.
     */
    const MAX_MACS = 64;

    /**
     * Did the request declare the directory identity feature?
     *
     * @param array $body the decoded JSON body
     *
     * @return bool
     */
    public static function requested(array $body)
    {
        return in_array(self::FEATURE, (array)($body['features'] ?? []), true);
    }

    /**
     * Resolves the host a live identity names.
     *
     * Unlike the legacy MAC resolver, it never votes between different
     * hosts by itself: any disagreement is a conflict, with two exceptions.
     * A MAC host whose stored serial proves it is a different machine does
     * not count (choose()). SMBIOS settles MACs of several hosts when it
     * names a host that they tie on, or the one that they name
     * (_macsAllow()), and the reported serial does not contradict that host
     * (#4506). A pending host never settles them.
     *
     * @param array $identity     the identity block from the request
     * @param bool  $allowPending whether a pending host may resolve
     * @param int   $boundID      the host the request is bound to, 0 for none
     *
     * @throws \RuntimeException 409 when a read failed: that is no answer
     *
     * @return array [status => resolved|unresolved|conflict, host_id => int]
     */
    public static function resolve(array $identity, $allowPending = false, $boundID = 0)
    {
        // Most failed reads do not throw. They look like a row that is not there.
        $failed = PDODB::$failedQueries;
        try {
            $answer = self::_resolve($identity, $allowPending, $boundID);
        } catch (\Exception $e) {
            throw new \RuntimeException('identity_unread', 409, $e);
        }
        if ($failed !== PDODB::$failedQueries) {
            throw new \RuntimeException('identity_unread', 409);
        }
        return $answer;
    }

    /**
     * The answer of resolve(), before it knows whether every read worked.
     *
     * Nobody has checked the MACs of a pending host. So where a pending host
     * may resolve, one that only a MAC names is a conflict for an admin
     * (#4509), unless it is the host the request is bound to already.
     *
     * @param array $identity     the identity block from the request
     * @param bool  $allowPending whether a pending host may resolve
     * @param int   $boundID      the host the request is bound to, 0 for none
     *
     * @return array [status => resolved|unresolved|conflict, host_id => int]
     */
    private static function _resolve(array $identity, $allowPending, $boundID)
    {
        foreach (Enrollment::IDENTITY_MAP as $key => $field) {
            if (!isset($identity[$key])) {
                continue;
            }
            // memory_serials is a list; every other field is one string.
            if (SmbiosIdentity::MEMORY_FIELD === $field) {
                // The first entries only: a 96-slot machine, or an agent
                // that sends every slot, is not refused. This is the one
                // shape check; reportedValue() relies on it.
                $list = self::memoryList($identity[$key]);
                if (null === $list) {
                    return ['status' => 'conflict', 'host_id' => 0];
                }
                $identity[$key] = $list;
            } elseif (!is_string($identity[$key]) || strlen($identity[$key]) > 256) {
                return ['status' => 'conflict', 'host_id' => 0];
            }
        }
        $ids = [];
        if ('off' !== SmbiosIdentity::mode(self::getSetting('FOG_HOST_IDENTIFY_SMBIOS'))) {
            foreach (Enrollment::IDENTITY_MAP as $key => $field) {
                $ids[$field] = self::reportedValue($identity, $key, $field);
            }
        }
        $filter = SmbiosIdentity::usable($ids);
        $rows = empty($filter)
            ? []
            : (array)Route::getList('inventory', SmbiosIdentity::storedForms($filter), 'OR');
        $smbios = SmbiosIdentity::pick($filter, $rows);
        // Only a row that matches the UUID or a serial is a candidate. A row
        // found only through the asset tag or the memory fingerprint must not
        // make the answer ambiguous (#2329, #1902): the MAC decides instead.
        $candidates = array_filter(
            $rows,
            function ($row) use ($filter) {
                return SmbiosIdentity::primaryMatch($filter, $row);
            }
        );
        $macHosts = self::macHostIDs($identity['macs'] ?? []);
        if (null === $macHosts) {
            return ['status' => 'conflict', 'host_id' => 0];
        }
        // SMBIOS settles MACs of several hosts, so choose() sees one MAC host.
        // Not for a pending host, as in HostManager::resolveHostBySmbios():
        // anybody can make one with a serial of their choice.
        if (count($macHosts) > 1 && isset($macHosts[(int)$smbios])
            && !(new Host((int)$smbios))->get('pending')
            && null === self::serialClash((int)$smbios, $filter)
            && self::_macsAllow((int)$smbios, $identity['macs'])
        ) {
            $macHosts = [(int)$smbios => (int)$smbios];
        }
        // A serial that contradicts a MAC host's means a different machine
        // carries that MAC (a shared USB adapter, forum 18319). Firmware
        // that names no host cannot vouch, but it can still refuse. Firmware
        // that names a host wins over such a MAC host.
        $macClash = null === $smbios && 1 === count($macHosts)
            && null !== self::serialClash((int)reset($macHosts), $filter);
        // The firmware host must not contradict the serial either. A UUID
        // match alone (a copied UUID) never moves the host past a MAC.
        $sharedHosts = [];
        foreach ($macHosts as $id) {
            if (self::sharedAdapter((int)$smbios, $id, $filter)) {
                $sharedHosts[] = $id;
            }
        }
        $answer = self::choose(
            $smbios,
            !empty($candidates) && null === $smbios,
            array_values($macHosts),
            $macClash,
            $sharedHosts
        );
        if ('resolved' === $answer['status']) {
            $host = new Host($answer['host_id']);
            if (!$host->isValid() || (!$allowPending && $host->get('pending'))) {
                return ['status' => 'unresolved', 'host_id' => 0];
            }
            if (!$smbios && $host->get('pending') && $answer['host_id'] !== (int)$boundID) {
                return ['status' => 'conflict', 'host_id' => 0];
            }
        }
        return $answer;
    }

    /**
     * Do the MACs of several hosts leave this host as an answer?
     *
     * The rule of boot and of the ordinary enrollment: the MACs name this
     * host, or tie between it and others. A host that the MACs outvote is
     * not an answer.
     *
     * @param int   $hostID the host the firmware names
     * @param array $macs   the MACs the machine reported
     *
     * @return bool
     */
    private static function _macsAllow($hostID, array $macs)
    {
        // The lookup sets the host of the request, which is not ours to change.
        $current = self::$Host;
        // One form, and each MAC once: a MAC sent twice is not two votes.
        $macs = array_unique(array_map('strtolower', str_replace('-', ':', $macs)));
        try {
            (new HostManager())->getHostByMacAddresses($macs, true);
            return $hostID === (int)self::$Host->get('id');
        } catch (MacTie $tie) {
            return in_array($hostID, $tie->hostIDs, true);
        } finally {
            self::$Host = $current;
        }
    }

    /**
     * The entries of a memory_serials value that the server reads, or null
     * when the value is malformed.
     *
     * Only the first SmbiosIdentity::MEMORY_INSTANCES entries count, so the
     * rest are cut BEFORE the shape check. A malformed value is anything
     * that is not a list, an entry that is not a string, or an entry over
     * 256 bytes, within those first entries.
     *
     * @param mixed $value the value the agent sent
     *
     * @return array|null
     */
    public static function memoryList($value)
    {
        if (!is_array($value)) {
            return null;
        }
        $list = array_slice($value, 0, SmbiosIdentity::MEMORY_INSTANCES, true);
        return self::_validSerialList($list) ? $list : null;
    }

    /**
     * Is a value a list of strings of at most 256 bytes each?
     *
     * @param array $list the entries, already cut to the ones that count
     *
     * @return bool
     */
    private static function _validSerialList(array $list)
    {
        // array_is_list() is PHP 8.1; the floor here is 7.4.
        if (array_keys($list) !== ($list ? range(0, count($list) - 1) : [])) {
            return false;
        }
        foreach ($list as $serial) {
            if (!is_string($serial) || strlen($serial) > 256) {
                return false;
            }
        }
        return true;
    }

    /**
     * One identity field of a request, in the form the identity code
     * compares: canonicalized, and for memory_serials the fingerprint of the
     * list (SmbiosIdentity::reported()). Every IDENTITY_MAP read goes
     * through here, so an array never reaches canonicalize() or a string
     * cast.
     *
     * @param array  $identity the identity block from the request
     * @param string $key      the agent JSON key
     * @param string $field    the SmbiosIdentity::FIELDS name
     *
     * @return string
     */
    public static function reportedValue(array $identity, $key, $field)
    {
        $raw = $identity[$key] ?? '';
        // The memory list was checked by memoryList() already: resolve() and
        // Enrollment::handle() both run it before any read.
        if (SmbiosIdentity::MEMORY_FIELD !== $field) {
            $raw = (string)$raw;
        }
        return SmbiosIdentity::canonicalize(SmbiosIdentity::reported($field, $raw));
    }

    /**
     * Is the MAC host's MAC on a shared adapter, so the firmware's host wins?
     *
     * True only when the firmware names a different host, the MAC host's
     * stored serial contradicts the reported one (a different machine), and
     * the firmware host's stored serial does not (a copied UUID alone never
     * wins). Forum 18319. Both enrollment resolvers use this one rule.
     *
     * @param int   $smbiosID the host the firmware names, or 0
     * @param int   $macID    the host a MAC names
     * @param array $ids      field => value the machine reported
     *
     * @return bool
     */
    public static function sharedAdapter($smbiosID, $macID, array $ids)
    {
        return $smbiosID > 0 && $macID > 0 && $smbiosID !== $macID
            && null !== self::serialClash($macID, $ids)
            && null === self::serialClash($smbiosID, $ids);
    }

    /**
     * One MAC an agent sent, as hostMAC stores it: lowercase, with colons.
     *
     * @param mixed $mac one entry of the MAC list
     *
     * @return string|null null when it is not a MAC
     */
    public static function normalMac($mac)
    {
        $mac = is_string($mac) ? strtolower(trim($mac)) : '';
        if (!filter_var($mac, FILTER_VALIDATE_MAC)) {
            return null;
        }
        return implode(':', str_split(str_replace([':', '-', '.'], '', $mac), 2));
    }

    /**
     * The entries of a MAC list as the agent sent them, when there are not
     * too many. This is the one place that refuses a list over MAX_MACS.
     *
     * An entry that is no MAC gets two answers on purpose. Route's site rule
     * skips it and judges the request by its other MACs. validMacs() refuses
     * the whole list, because resolve() then names no host by MAC, and the
     * list of an identity conflict shows what resolve() read. The refusal in
     * the site rule would hide a request that its site can decide today.
     *
     * @param mixed $macs the MAC list from the identity block
     *
     * @return array|null null for more than MAX_MACS entries
     */
    public static function sentMacs($macs)
    {
        $macs = (array)$macs;
        return count($macs) > self::MAX_MACS ? null : $macs;
    }

    /**
     * The MACs of an identity block, each as normalMac() gives it.
     *
     * @param mixed $macs the MAC list from the identity block
     *
     * @return array|null null when it is not a list of at most MAX_MACS valid
     *                    MACs
     */
    public static function validMacs($macs)
    {
        if (!is_array($macs) || null === self::sentMacs($macs)) {
            return null;
        }
        $valid = [];
        foreach ($macs as $sent) {
            $mac = self::normalMac($sent);
            // Only colons or dashes, and no space around it.
            if (null === $mac || $mac !== strtolower(str_replace('-', ':', $sent))) {
                return null;
            }
            $valid[] = $mac;
        }
        return $valid;
    }

    /**
     * The hosts the reported MACs belong to, by approved MAC rows.
     *
     * @param mixed $macs the MAC list from the identity block
     *
     * @return array|null host id => host id, or null when the list is not
     *                    a list of at most MAX_MACS valid MACs
     */
    public static function macHostIDs($macs)
    {
        $macs = self::validMacs($macs);
        if (null === $macs) {
            return null;
        }
        $hosts = [];
        foreach ($macs as $mac) {
            foreach ((array)Route::getList('macaddressassociation', ['mac' => $mac, 'pending' => 0]) as $row) {
                $id = self::candidateHostID($row);
                if ($id > 0) {
                    $hosts[$id] = $id;
                }
            }
        }
        return $hosts;
    }

    /**
     * The owners of many MACs in one read, by the rule of macHostIDs(): only
     * an approved MAC row names a host.
     *
     * The hosts are of every site. The caller applies the site rule.
     *
     * @param array $macs MACs of any number of requests
     *
     * @return array|null MAC => [id => int, name => string], or null when the
     *                    read failed
     */
    public static function macOwners(array $macs)
    {
        $macs = array_filter(array_map([self::class, 'normalMac'], $macs));
        if (count($macs) < 1) {
            return [];
        }
        $res = self::$DB->query(
            'SELECT `hmMAC` AS `mac`, `hmHostID` AS `id`, `hostName` AS `name` FROM `hostMAC`'
            . ' LEFT JOIN `hosts` ON `hostID` = `hmHostID`'
            . " WHERE `hmPending` = 0 AND `hmHostID` > 0 AND `hmMAC` IN ('" . implode("','", $macs) . "')"
        );
        // A failed fetch makes get() answer false.
        $rows = false === $res->error ? $res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get() : null;
        if (!is_array($rows)) {
            return null;
        }
        $owners = [];
        foreach ($rows as $row) {
            $owners[strtolower($row['mac'])] = ['id' => (int)$row['id'], 'name' => (string)$row['name']];
        }
        return $owners;
    }

    /**
     * The host id of one association row, from an object or an array.
     *
     * @param object|array $row a Route::getList() row
     *
     * @return int 0 when the row names no host
     */
    public static function candidateHostID($row)
    {
        if (is_object($row) && method_exists($row, 'get')) {
            return (int)$row->get('hostID');
        }
        $row = (array)$row;
        return (int)($row['hostID'] ?? 0);
    }

    /**
     * Decides whether an enroll request may use the stored row.
     *
     * A key enrolled with the feature cannot drop it, and a key enrolled
     * without it cannot acquire it or change its SMBIOS identity afterward.
     *
     * The MAC list may change. Docks, USB adapters, and an agent that stops
     * sending a software adapter (a VPN TAP copied in an image) all change
     * it, and the agent keeps its key across each of them. Allowing the
     * change never writes the stored identity: a repeat is answered from
     * the stored row, and issuance revalidates the stored identity
     * (Enrollment::guardDirectoryIdentity), never this request's.
     *
     * @param array $saved    the identity stored with the row
     * @param array $incoming the identity in this request
     * @param bool  $required whether this request declares the feature
     *
     * @return string allowed, feature_required or upgrade_blocked
     */
    public static function enrollmentGate(array $saved, array $incoming, $required)
    {
        $meta = $saved['_directoryIdentity'] ?? [];
        if (!empty($meta['required']) && !$required) {
            return 'feature_required';
        }
        if ($required) {
            if (empty($meta['required'])) {
                return 'upgrade_blocked';
            }
            foreach (Enrollment::IDENTITY_MAP as $key => $field) {
                // Memory is replaced and upgraded: a changed or newly sent
                // list is not a different machine, and a row saved before
                // the agent sent the list has none to compare (#2329).
                if (SmbiosIdentity::MEMORY_FIELD === $field) {
                    continue;
                }
                if (($saved[$key] ?? null) !== ($incoming[$key] ?? null)) {
                    return 'upgrade_blocked';
                }
            }
        }
        return 'allowed';
    }

    /**
     * The serial on which a host's stored inventory contradicts what a
     * machine reports, or null (SmbiosIdentity::contradicts()).
     *
     * A host with no inventory row has nothing to contradict.
     *
     * @param int   $hostID the host a MAC named
     * @param array $ids    field => value the machine reported
     *
     * @return string|null
     */
    public static function serialClash($hostID, array $ids)
    {
        $stored = self::_storedIdentity($hostID, $ids);
        return null === $stored
            ? null
            : SmbiosIdentity::contradicts($stored, $ids);
    }

    /**
     * The field that shows a machine is not the host its MAC names, or null.
     *
     * This is the one question of a machine that the firmware match names no
     * host for. The boot menu, registration, the inventory post and agent
     * enrollment all ask it. In every mode a serial that differs answers it
     * (serialClash()). Register mode also answers 'sysuuid' when no serial
     * can be compared and the UUID shows another machine
     * (SmbiosIdentity::otherUuidMachine(), #4642). The agent's live identity
     * check (resolve()) asks serialClash() only: the certificate of an
     * enrolled agent already binds it to its host.
     *
     * A failed read of the inventory answers null, as for serialClash().
     *
     * @param int    $hostID the host a MAC named
     * @param array  $ids    field => value the machine reported
     * @param string $mode   the FOG_HOST_IDENTIFY_SMBIOS value
     *
     * @return string|null 'sysserial', 'mbserial', 'sysuuid' or null
     */
    public static function hardwareClash($hostID, array $ids, $mode)
    {
        $stored = self::_storedIdentity($hostID, $ids);
        if (null === $stored) {
            return null;
        }
        $clash = SmbiosIdentity::contradicts($stored, $ids);
        if (null === $clash
            && 'register' === strtolower(trim((string)$mode))
            && SmbiosIdentity::otherUuidMachine($stored, $ids)
        ) {
            return 'sysuuid';
        }
        return $clash;
    }

    /**
     * The host that a booting computer is, by its MAC host and its firmware.
     *
     * The one rule of the boot menu and of a boot from USB (#4645):
     *
     *  - enforce and register: a unique firmware match wins over the MAC.
     *  - register: when the firmware names no host and the hardware
     *    contradicts the MAC host (hardwareClash()), it is no host. A
     *    temporary firmware host stores no hardware that could contradict it.
     *  - else the MAC's answer stays.
     *
     * @param int    $macID the host the MACs name, 0 for none
     * @param array  $ids   field => value the computer reported
     * @param string $mode  the FOG_HOST_IDENTIFY_SMBIOS value, lowercased,
     *                      one of SmbiosIdentity::MODES
     *
     * @return array [int host to use (0 = none), int host the firmware names,
     *               string|null the field that contradicts the MAC host]
     */
    public static function bootHost($macID, array $ids, $mode)
    {
        $smbiosID = (int)HostManager::resolveHostBySmbios($ids);
        $clash = null;
        if ($smbiosID < 1) {
            if ('register' === $mode && $macID > 0 && !(new Host($macID))->isMaintenanceOnly()) {
                $clash = self::hardwareClash($macID, $ids, $mode);
            }
            return [null === $clash ? (int)$macID : 0, 0, $clash];
        }
        return [SmbiosIdentity::enforces($mode) ? $smbiosID : (int)$macID, $smbiosID, null];
    }

    /**
     * Sets the host of a request of FOS for the key or the settings of its
     * task (#4645).
     *
     * A network boot is decided by the boot menu, on its kernel line. A boot
     * from USB has no menu, so FOS sends the identity of the computer with
     * these two requests, and bootHost() answers as the menu does. Without
     * the fields (a network boot, an older FOS), in off and log mode, and
     * from a source that gets no key (FOG_HOSTKEY_ALLOWED_SOURCES), the MAC
     * decides, as before.
     *
     * The requests have no login, and the identity is a claim. So another
     * host is named only when this caller could get it without the claim: it
     * sent a MAC of that host, or that MAC is the one register mode computes
     * from the sent values (SmbiosIdentity::syntheticMac()). Else there is no
     * host. A request with the fields is refused when a read fails.
     *
     * With the fields, MACs that tie between hosts are settled as in the boot
     * menu (HostManager::settleMacTie()).
     *
     * @throws \Exception when there is no host, or not the one of the MAC, or
     *                    the database cannot be read
     *
     * @return string the MAC by which FOS names the host from now on, when it
     *                is not the host of the MACs it sent; else ''
     */
    public static function fosHost()
    {
        // The server field, as status/hostgetkey.php reads it.
        if (null === filter_input(INPUT_POST, 'sysserial')) {
            self::getHostItem(false);
            return '';
        }
        // A read that fails looks like "no host" and "no clash", and the MAC
        // host would then get the key and the settings.
        return PDODB::readOrFail(
            static function () {
                return self::_usbHost();
            }
        );
    }

    /**
     * fosHost() for a request that carries the identity of the computer.
     *
     * @throws \Exception as fosHost()
     *
     * @return string as fosHost()
     */
    private static function _usbHost()
    {
        $mode = SmbiosIdentity::mode(self::getSetting('FOG_HOST_IDENTIFY_SMBIOS'));
        if (!SmbiosIdentity::enforces($mode)
            || !FOGCore::hostKeySourceAllowed(filter_input(INPUT_SERVER, 'REMOTE_ADDR'))
        ) {
            self::getHostItem(false);
            return '';
        }
        $ids = Registration::smbiosFromRequest();
        try {
            self::getHostItem(false, false, true, false, false, false, true);
        } catch (MacTie $tie) {
            // One text for all, so a caller with made-up values does not learn
            // that a host has them.
            $hostID = (int)HostManager::settleMacTie($tie, $ids, 'boot');
            $mac = $hostID > 0 ? self::_claimableMac($hostID, $ids) : '';
            if ('' === $mac) {
                throw $tie;
            }
            self::$Host = new Host($hostID);
            return $mac;
        }
        $macID = self::$Host->isValid() && !self::$Host->get('pending')
            ? (int)self::$Host->get('id')
            : 0;
        list($hostID, , $clash) = self::bootHost($macID, $ids, $mode);
        if ($hostID > 0 && $hostID === $macID) {
            return '';
        }
        $mac = $hostID > 0 ? self::_claimableMac($hostID, $ids) : '';
        if ('' !== $mac) {
            error_log(
                sprintf(
                    'FOG host identity (USB boot, %s): MAC resolved host id %d; SMBIOS '
                    . 'resolved host id %d; SMBIOS decides',
                    $mode,
                    $macID,
                    $hostID
                )
            );
            self::$Host = new Host($hostID);
            return $mac;
        }
        self::$Host = new Host(0);
        // With no host of the MAC there is nothing to explain, and a caller
        // with made-up values must not learn that a host has them.
        if ($macID < 1) {
            throw new \Exception(_('Invalid Host'));
        }
        error_log(
            sprintf(
                'FOG host identity (USB boot, %s): MAC resolved host id %d, but %s; '
                . 'no key and no task',
                $mode,
                $macID,
                null !== $clash
                    ? "its $clash contradicts the firmware"
                    : sprintf('SMBIOS resolved host id %d', $hostID)
            )
        );
        throw new \Exception(
            _('The hardware of this computer does not match the host of its network card. Boot it from the network, or register it.')
        );
    }

    /**
     * A MAC of a host that this caller has: one it sent, or the one register
     * mode computes from the values it sent. Both are approved rows of the
     * host, and both pass the filter that getHostItem() applies to a sent MAC.
     *
     * @param int   $hostID the host the firmware names
     * @param array $ids    field => value the computer reported
     *
     * @return string '' when it has none
     */
    private static function _claimableMac($hostID, array $ids)
    {
        $macs = self::$requestMacs;
        $generated = SmbiosIdentity::syntheticMac($ids);
        if (null !== $generated) {
            foreach (self::parseMacList($generated, true, false) as $MAC) {
                $macs[] = (string)$MAC;
            }
        }
        $macs = array_map('strtolower', $macs);
        if (!$macs) {
            return '';
        }
        $own = array_map('strtolower', (array)Route::getIds(
            'macaddressassociation',
            ['hostID' => $hostID, 'mac' => $macs, 'pending' => [0, '']],
            'mac'
        ));
        $own = array_values(array_intersect($macs, $own));
        return $own[0] ?? '';
    }

    /**
     * Whether register mode made this host for this very firmware: its
     * primary MAC is the generated one (SmbiosIdentity::syntheticMac()).
     *
     * @param int   $hostID the host
     * @param array $ids    field => value the machine reported
     *
     * @return bool
     */
    public static function madeForFirmware($hostID, array $ids)
    {
        $mac = SmbiosIdentity::syntheticMac($ids);
        return null !== $mac
            && 0 === strcasecmp($mac, (string)(new Host($hostID))->get('mac'));
    }

    /**
     * The identity fields a host's inventory holds, or null when there is
     * nothing to compare: no host, no report, or no row that can be read.
     *
     * @param int   $hostID the host
     * @param array $ids    field => value the machine reported
     *
     * @return array|null
     */
    private static function _storedIdentity($hostID, array $ids)
    {
        if ($hostID < 1 || empty($ids)) {
            return null;
        }
        $Inventory = (new Host($hostID))->get('inventory');
        if (!$Inventory || !$Inventory->isValid()) {
            return null;
        }
        $stored = [];
        foreach (SmbiosIdentity::FIELDS as $field) {
            $stored[$field] = $Inventory->get($field);
        }
        return $stored;
    }

    /**
     * What a computer reported beside what FOG has stored of a host, for the
     * person who selects the host (#4510).
     *
     * It decides nothing. Only two known values can differ: an empty value or
     * a placeholder of the firmware is not known.
     *
     * @param array $identity the identity block of the request
     * @param int   $hostID   the host
     *
     * @return array [field => string, computer => string, host => string,
     *               result => match|differs|unknown] for each MAC of the two,
     *               with the field `mac`, and for each IDENTITY_MAP key
     */
    public static function compare(array $identity, $hostID)
    {
        $rows = [];
        $lower = static function ($mac) {
            return strtolower(str_replace('-', ':', (string)$mac));
        };
        $sent = array_map($lower, array_filter((array)($identity['macs'] ?? []), 'is_string'));
        $held = array_map(
            $lower,
            (array)Route::getIds('macaddressassociation', ['hostID' => (int)$hostID, 'pending' => [0, '']], 'mac')
        );
        foreach (array_unique(array_merge($sent, $held)) as $mac) {
            $computer = in_array($mac, $sent, true) ? $mac : '';
            $host = in_array($mac, $held, true) ? $mac : '';
            $rows[] = [
                'field' => 'mac',
                'computer' => $computer,
                'host' => $host,
                'result' => '' !== $computer && '' !== $host ? 'match' : 'unknown'
            ];
        }
        $Inventory = (new Host((int)$hostID))->get('inventory');
        foreach (Enrollment::IDENTITY_MAP as $key => $field) {
            $computer = self::reportedValue($identity, $key, $field);
            $host = $Inventory && $Inventory->isValid()
                ? SmbiosIdentity::canonicalize($Inventory->get($field))
                : '';
            $result = 'unknown';
            if (SmbiosIdentity::isUsable($computer) && SmbiosIdentity::isUsable($host)) {
                $result = 0 === strcasecmp($computer, $host) ? 'match' : 'differs';
            }
            $rows[] = ['field' => $key, 'computer' => $computer, 'host' => $host, 'result' => $result];
        }
        return $rows;
    }

    /**
     * Combines the SMBIOS answer and the MAC answers into one host.
     *
     * SMBIOS and a MAC that name different hosts are a conflict. The one
     * exception is a host in $sharedHosts: its stored serial proves that it
     * is a different machine, so its MAC is on a shared adapter. When
     * SMBIOS names a host, such a MAC host is ignored and the firmware's
     * host wins (forum 18319). Boot does the same in enforce and register
     * mode.
     *
     * @param int|null $smbios      the host SMBIOS names, or null
     * @param bool     $ambiguous   whether SMBIOS matched several hosts
     * @param array    $macHosts    the host ids the MACs name
     * @param bool     $macClash    whether the reported serial contradicts
     *                              the MAC host's stored one (serialClash())
     * @param array    $sharedHosts the MAC host ids sharedAdapter() accepts
     *
     * @return array [status => resolved|unresolved|conflict, host_id => int]
     */
    public static function choose($smbios, $ambiguous, array $macHosts, $macClash = false, array $sharedHosts = [])
    {
        $macHosts = array_values(array_unique(array_map('intval', $macHosts)));
        if ($smbios) {
            $macHosts = array_values(array_diff($macHosts, array_map('intval', $sharedHosts)));
        }
        if ($ambiguous || count($macHosts) > 1
            || ($smbios && $macHosts && (int)$smbios !== $macHosts[0])
            || (!$smbios && $macHosts && $macClash)) {
            return ['status' => 'conflict', 'host_id' => 0];
        }
        $id = (int)($smbios ?: ($macHosts[0] ?? 0));
        return ['status' => $id > 0 ? 'resolved' : 'unresolved', 'host_id' => $id];
    }

    /**
     * Answers POST /agent/v1/identity/check for the calling host.
     *
     * host_id is the resolved host only on a match; otherwise it is 0, so a
     * mismatch does not reveal which host owns the values sent.
     *
     * @param Host  $host the host the client certificate is bound to
     * @param array $body the decoded JSON body
     *
     * @throws \RuntimeException 400 when the request is not a valid check
     *
     * @return array [status => ok|identity_blocked, identity => array]
     */
    public static function check(Host $host, array $body)
    {
        if (!self::requested($body) || !is_array($body['identity'] ?? null)) {
            throw new \RuntimeException('identity_request_invalid', 400);
        }
        $answer = self::resolve($body['identity']);
        $principal = (int)$host->get('id');
        if ('resolved' === $answer['status']) {
            $answer['status'] = $answer['host_id'] === $principal ? 'matched' : 'mismatch';
        }
        // Only a match may name a host. On a mismatch the resolved id would
        // tell an enrolled agent which host owns the values it sent.
        if ('matched' !== $answer['status']) {
            $answer['host_id'] = 0;
        }
        return ['status' => 'matched' === $answer['status'] ? 'ok' : 'identity_blocked',
            'identity' => $answer + ['principal_host_id' => $principal]];
    }
}
