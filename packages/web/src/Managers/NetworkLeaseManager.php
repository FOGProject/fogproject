<?php
/**
 * Network lease manager.
 *
 * PHP version 7.4+
 *
 * @category NetworkLeaseManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Auth\Authorization;
use FOG\Base\FOGManagerController;
use FOG\Router\Route;

/**
 * Network lease manager.
 *
 * Two jobs. FOGNetworkServices (root, on the master node) replaces the whole
 * table with replaceAll(). The DHCP Leases page reads it with listing(),
 * which matches each lease to a FOG host by MAC in one query.
 *
 * @category NetworkLeaseManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkLeaseManager extends FOGManagerController
{
    /**
     * The table name.
     *
     * @var string
     */
    public $tablename = 'networkLeases';
    /**
     * The most leases listing() returns.
     *
     * @var int
     */
    const MAX_LISTED = 20000;
    /**
     * How many rows one INSERT carries.
     *
     * @var int
     */
    const BATCH = 200;
    /**
     * Replaces the whole table with these leases, in one transaction.
     *
     * Only the master node writes this table, so a pass replaces everything:
     * the rows of a server that was renamed or retired go, and so does the
     * clash between two servers that share a hostname. Delete, then insert,
     * in one transaction: the page never reads a half-written table, and a
     * failed insert leaves the old rows in place. An empty list empties the
     * table. DELETE and not TRUNCATE, which commits on its own.
     *
     * @param string $server the hostname of the master, kept in nlServer
     *                       for information
     * @param array  $rows   LeaseParser rows, each with an 'engine' added
     * @param string $now    the storage-zone datetime for nlSeen; only a test
     *                       passes it
     *
     * @return int how many rows the table had before
     */
    public function replaceAll($server, array $rows, $now = null)
    {
        $now = null === $now ? self::storageNow() : (string)$now;
        $zone = self::storageTimeZone();
        $db = self::$DB->link();
        $db->beginTransaction();
        try {
            $del = $db->prepare('DELETE FROM `networkLeases`');
            $del->execute();
            $removed = (int)$del->rowCount();
            foreach (array_chunk($rows, self::BATCH) as $chunk) {
                $values = [];
                $bound = [];
                foreach ($chunk as $row) {
                    $values[] = '(?,?,?,?,?,?,?,?,?)';
                    $expires = null;
                    if (null !== ($row['expires'] ?? null)) {
                        // The file holds a unix time. The table holds the
                        // storage zone's wall clock.
                        $expires = (new \DateTime('@' . (int)$row['expires']))
                            ->setTimezone($zone)
                            ->format('Y-m-d H:i:s');
                    }
                    array_push(
                        $bound,
                        (string)$server,
                        (string)$row['family'],
                        (string)$row['address'],
                        (string)$row['mac'],
                        (string)$row['duid'],
                        (string)$row['hostname'],
                        $expires,
                        (string)$row['engine'],
                        $now
                    );
                }
                $db->prepare(
                    'INSERT INTO `networkLeases` (`nlServer`,`nlFamily`,'
                    . '`nlAddress`,`nlMAC`,`nlDUID`,`nlHostname`,`nlExpires`,'
                    . '`nlEngine`,`nlSeen`) VALUES ' . implode(',', $values)
                )->execute($bound);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return $removed;
    }
    /**
     * The host IDs the acting user may see.
     *
     * The one visibility decision of this manager: hostsByMAC() and
     * hostAddresses() both call it, so a count and a list never disagree.
     *
     * @return array|null host ID => true, null for a user who sees every host
     */
    private function _visibleHostIds()
    {
        if (Authorization::isUnrestricted()) {
            return null;
        }
        return array_flip(
            array_map('intval', (array)Route::getIds('host', false))
        );
    }
    /**
     * The registered address of each host the acting user may see, in one
     * query. A host with no address is left out.
     *
     * @return array host ID => the text of hostIP
     */
    public function hostAddresses()
    {
        $visible = $this->_visibleHostIds();
        $stmt = self::$DB->link()->prepare(
            "SELECT `hostID`,`hostIP` FROM `hosts` WHERE `hostIP` <> ''"
        );
        $stmt->execute();
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $id = (int)$r['hostID'];
            if (null === $visible || isset($visible[$id])) {
                $out[$id] = (string)$r['hostIP'];
            }
        }
        $stmt->closeCursor();
        return $out;
    }
    /**
     * The FOG hosts the given MACs belong to, in one query.
     *
     * The match itself is not scoped, so "no host has this MAC" stays true
     * for the user who is scoped. A host the acting user may not see comes
     * back with visible false and no id and no name, so a site-scoped
     * administrator learns nothing about it but that it exists.
     *
     * @param array $macs lower-case colon MACs
     *
     * @return array lower-case MAC => ['id', 'name', 'visible']
     */
    public function hostsByMAC(array $macs)
    {
        $macs = array_values(array_unique(array_filter($macs)));
        if (!$macs) {
            return [];
        }
        $visible = $this->_visibleHostIds();
        $found = [];
        foreach (array_chunk($macs, 500) as $chunk) {
            $stmt = self::$DB->link()->prepare(
                'SELECT `m`.`hmMAC`,`h`.`hostID`,`h`.`hostName`'
                . ' FROM `hostMAC` `m`'
                . ' INNER JOIN `hosts` `h` ON `h`.`hostID` = `m`.`hmHostID`'
                . ' WHERE `m`.`hmMAC` IN ('
                . implode(',', array_fill(0, count($chunk), '?')) . ')'
            );
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $id = (int)$r['hostID'];
                $seen = null === $visible || isset($visible[$id]);
                $found[strtolower((string)$r['hmMAC'])] = [
                    'id' => $seen ? $id : 0,
                    'name' => $seen ? (string)$r['hostName'] : '',
                    'visible' => $seen,
                ];
            }
            $stmt->closeCursor();
        }
        return $found;
    }
    /**
     * Every lease, with the FOG host it belongs to when its MAC matches one.
     *
     * Plain rows rather than model objects: a read-only list with a host
     * name from a join no model carries. Capped at MAX_LISTED, and total()
     * says how many there are. A lease that never expires (NULL) comes
     * first, then the one that expires last, so the cap drops the leases
     * that ended longest ago.
     *
     * @return array each: id, server, family, address, mac, duid, hostname,
     *               expires (storage-zone datetime or null), engine, seen,
     *               hostID (0 when no host or not visible), hostName,
     *               hostHidden (a host has the MAC and the user may not see
     *               it)
     */
    public function listing()
    {
        $rows = self::$DB
            ->query(
                'SELECT `nlID`,`nlServer`,`nlFamily`,`nlAddress`,`nlMAC`,'
                . '`nlDUID`,`nlHostname`,`nlExpires`,`nlEngine`,`nlSeen`'
                . ' FROM `networkLeases`'
                . ' ORDER BY (`nlExpires` IS NULL) DESC,`nlExpires` DESC,'
                . '`nlID`'
                . ' LIMIT ' . (int)self::MAX_LISTED
            )
            ->fetch('', 'fetch_all')
            ->get();
        $rows = (array)$rows;
        $hosts = $this->hostsByMAC(array_column($rows, 'nlMAC'));
        $out = [];
        foreach ($rows as $r) {
            $host = $hosts[strtolower((string)$r['nlMAC'])] ?? null;
            $out[] = [
                'id' => (int)$r['nlID'],
                'server' => (string)$r['nlServer'],
                'family' => (string)$r['nlFamily'],
                'address' => (string)$r['nlAddress'],
                'mac' => (string)$r['nlMAC'],
                'duid' => (string)$r['nlDUID'],
                'hostname' => (string)$r['nlHostname'],
                'expires' => null === $r['nlExpires']
                    ? null
                    : (string)$r['nlExpires'],
                'engine' => (string)$r['nlEngine'],
                'seen' => (string)$r['nlSeen'],
                'hostID' => null === $host ? 0 : $host['id'],
                'hostName' => null === $host ? '' : $host['name'],
                'hostHidden' => null !== $host && !$host['visible'],
            ];
        }
        return $out;
    }
    /**
     * The addresses of the leases of one family that have not expired.
     *
     * A lease with no expiry (NULL) counts. The compare is in the storage
     * zone, as replaceAll() writes it. No LIMIT: the count must not be capped
     * by MAX_LISTED.
     *
     * @param string      $family 'v4' or 'v6'
     * @param string|null $now    storage-zone datetime; only a test passes it
     *
     * @return array of address strings (may repeat)
     */
    public function activeAddresses($family, $now = null)
    {
        $now = null === $now ? self::storageNow() : (string)$now;
        $stmt = self::$DB->link()->prepare(
            'SELECT `nlAddress` FROM `networkLeases` WHERE `nlFamily` = ?'
            . ' AND (`nlExpires` IS NULL OR `nlExpires` > ?)'
        );
        $stmt->execute([(string)$family, $now]);
        $out = array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        $stmt->closeCursor();
        return $out;
    }
    /**
     * The leases that have not expired, of the given MACs, in one query a
     * chunk. The same MAC column listing() joins the hosts on, so a lease
     * matches a host here as it does on the DHCP Leases page.
     *
     * A lease with no expiry (NULL) counts, and comes first, then the one
     * that expires last: the first lease of a MAC is its current one. Not
     * scoped, as hostsByMAC() is not: the caller gives the MACs of hosts it
     * already scoped.
     *
     * @param array       $macs lower-case colon MACs
     * @param string|null $now  storage-zone datetime; only a test passes it
     *
     * @return array each: family, mac, address
     */
    public function currentByMAC(array $macs, $now = null)
    {
        $macs = array_values(array_unique(array_filter($macs)));
        $now = null === $now ? self::storageNow() : (string)$now;
        $out = [];
        foreach (array_chunk($macs, 500) as $chunk) {
            $stmt = self::$DB->link()->prepare(
                'SELECT `nlFamily`,`nlMAC`,`nlAddress` FROM `networkLeases`'
                . ' WHERE `nlMAC` IN ('
                . implode(',', array_fill(0, count($chunk), '?')) . ')'
                . ' AND (`nlExpires` IS NULL OR `nlExpires` > ?)'
                . ' ORDER BY (`nlExpires` IS NULL) DESC,`nlExpires` DESC,'
                . '`nlID`'
            );
            $stmt->execute(array_merge($chunk, [$now]));
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $out[] = [
                    'family' => (string)$r['nlFamily'],
                    'mac' => strtolower((string)$r['nlMAC']),
                    'address' => (string)$r['nlAddress'],
                ];
            }
            $stmt->closeCursor();
        }
        return $out;
    }
    /**
     * How many leases there are, whatever listing() caps.
     *
     * @return int
     */
    public function total()
    {
        $rows = (array)self::$DB
            ->query('SELECT COUNT(*) AS `n` FROM `networkLeases`')
            ->fetch('', 'fetch_all')
            ->get();
        return (int)($rows[0]['n'] ?? 0);
    }
}
