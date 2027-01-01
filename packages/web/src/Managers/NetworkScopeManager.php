<?php
/**
 * Network scope manager.
 *
 * PHP version 7.4+
 *
 * @category NetworkScopeManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Net\NetworkScopes;

/**
 * Network scope manager.
 *
 * Two jobs. The DHCP Scopes page stores and reads scopes with add(), edit(),
 * setEnabled(), remove() and listing(). FOGNetworkServices (root, on the
 * master node) reads the enabled rows with enabled() and records what
 * happened with setStates().
 *
 * NO UPSERT. The table has a unique key on the name and one on (network,
 * prefix). add() and edit() are plain INSERT and UPDATE, never ON DUPLICATE
 * KEY UPDATE or REPLACE, so a duplicate is an exception the page shows
 * (duplicateField()) and it can never overwrite another row.
 *
 * @category NetworkScopeManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkScopeManager extends NetworkRowManager
{
    /**
     * The table name.
     *
     * @var string
     */
    public $tablename = 'networkScopes';
    /**
     * The column prefix of the table.
     *
     * @var string
     */
    const PREFIX = 'ns';
    /**
     * The MySQL error for a table that does not exist (before step 498).
     *
     * @var int
     */
    const TABLE_MISSING = 1146;
    /**
     * The columns of a read.
     *
     * @var string
     */
    const COLUMNS = '`nsID`,`nsName`,`nsDescription`,`nsVLAN`,`nsKind`,'
        . '`nsInterface`,`nsNetwork`,`nsPrefix`,`nsRangeStart`,`nsRangeEnd`,'
        . '`nsRouter`,`nsDNS`,`nsLeaseTime`,`nsEnabled`,`nsState`,'
        . '`nsMessage`,`nsUpdatedAt`,`nsRegProfileID`,`nsFamily`,`nsBootFiles`,'
        . '`nsStorageGroupID`';
    /**
     * Turns a table row into the shape the page and the daemon read.
     *
     * @param array $r          the row
     * @param array $nodeIDs    the explicit site storage nodes
     * @param array $groupNodes the enabled nodes of the row's storage group
     *
     * @return array id, name, description, vlan (null for none), kind,
     *               interface, network ('' for none), prefix (0 for none),
     *               rangeStart, rangeEnd, router,
     *               dns, leaseTime (null for none), enabled, state, message,
     *               updatedAt (null for none), regProfileID (null for none),
     *               family (v4 or v6), bootFiles (bool: serve the FOS kernel
     *               and init from site nodes), storageNodeIDs (the explicit
     *               site storage nodes, ascending; [] for none),
     *               storageGroupID (the storage group whose enabled nodes
     *               serve the scope; null for none), storageGroupNodeIDs
     *               (the enabled nodes of that group read with the row,
     *               ascending; [] for none)
     */
    protected function _shape(
        array $r,
        array $nodeIDs = [],
        array $groupNodes = []
    ) {
        return [
            'id' => (int)$r['nsID'],
            'name' => (string)$r['nsName'],
            'description' => (string)$r['nsDescription'],
            'vlan' => null === $r['nsVLAN'] ? null : (int)$r['nsVLAN'],
            'kind' => (string)$r['nsKind'],
            'interface' => (string)$r['nsInterface'],
            'network' => (string)$r['nsNetwork'],
            'prefix' => (int)$r['nsPrefix'],
            'rangeStart' => (string)$r['nsRangeStart'],
            'rangeEnd' => (string)$r['nsRangeEnd'],
            'router' => (string)$r['nsRouter'],
            'dns' => (string)$r['nsDNS'],
            'leaseTime' => null === $r['nsLeaseTime']
                ? null
                : (int)$r['nsLeaseTime'],
            'enabled' => 1 === (int)$r['nsEnabled'],
            'state' => (string)$r['nsState'],
            'message' => (string)$r['nsMessage'],
            'updatedAt' => null === $r['nsUpdatedAt']
                ? null
                : (string)$r['nsUpdatedAt'],
            'regProfileID' => null === $r['nsRegProfileID']
                ? null
                : (int)$r['nsRegProfileID'],
            'family' => (string)($r['nsFamily'] ?? 'v4'),
            'bootFiles' => 1 === (int)($r['nsBootFiles'] ?? 0),
            'storageNodeIDs' => $nodeIDs,
            // A fake row without the key reads as no group.
            'storageGroupID' => null === ($r['nsStorageGroupID'] ?? null)
                ? null
                : (int)$r['nsStorageGroupID'],
            'storageGroupNodeIDs' => $groupNodes,
        ];
    }
    /**
     * The enabled nodes of storage groups, in one query.
     *
     * Read with the scope rows, so each boot reads the group as it is now:
     * a node added to the group later serves the scope with no scope edit.
     * Enabled means ngmIsEnabled = '1'; max clients is not checked here.
     *
     * @param array $groupIDs the storage group ids
     *
     * @return array group id => node ids, ascending; a group with no enabled
     *               node has no key. [] with no query for no ids.
     */
    private function _groupNodesOf(array $groupIDs)
    {
        $groupIDs = array_filter(array_map('intval', $groupIDs));
        if ([] === $groupIDs) {
            return [];
        }
        $rows = (array)self::$DB->query(
            'SELECT `ngmGroupID`,`ngmID` FROM `nfsGroupMembers` '
            . "WHERE `ngmIsEnabled` = '1' AND `ngmGroupID` IN ("
            . implode(',', array_unique($groupIDs))
            . ') ORDER BY `ngmID`'
        )->fetch('', 'fetch_all')->get();
        $nodes = [];
        foreach ($rows as $row) {
            $nodes[(int)$row['ngmGroupID']][] = (int)$row['ngmID'];
        }
        return $nodes;
    }
    /**
     * Refuses a row that names both site node sources.
     *
     * @param array $values the row of a write
     *
     * @throws \InvalidArgumentException when it has an explicit node list and
     *                                   a storage group
     *
     * @return void
     */
    private function _oneSource(array $values)
    {
        if ([] !== (array)($values['storageNodeIDs'] ?? [])
            && !empty($values['storageGroupID'])
        ) {
            throw new \InvalidArgumentException('one site node source');
        }
    }
    /**
     * Refuses a row with no network that may not have none (#3688): one with
     * no site nodes, a registration profile or an address range. The page
     * and the profile import say why first; this is the second wall.
     *
     * @param array $values the row of a write
     *
     * @throws \InvalidArgumentException when it may not
     *
     * @return void
     */
    private function _mayHaveNoNetwork(array $values)
    {
        if (NetworkScopes::hasNetwork($values)) {
            return;
        }
        if ([] !== NetworkScopes::noNetworkErrors($values)
            || !NetworkScopes::isSiteOnly($values)
        ) {
            throw new \InvalidArgumentException('this scope needs a network');
        }
    }
    /**
     * The explicit site storage nodes of scopes, in one query.
     *
     * @param array $ids the scope ids
     *
     * @return array scope id => node ids, ascending; a scope with none has
     *               no key
     */
    private function _nodesOf(array $ids)
    {
        if ([] === $ids) {
            return [];
        }
        $rows = (array)self::$DB->query(
            'SELECT `nsnScopeID`,`nsnNodeID` FROM `networkScopeNodes` '
            . 'WHERE `nsnScopeID` IN (' . implode(',', array_map('intval', $ids))
            . ') ORDER BY `nsnNodeID`'
        )->fetch('', 'fetch_all')->get();
        $nodes = [];
        foreach ($rows as $row) {
            $nodes[(int)$row['nsnScopeID']][] = (int)$row['nsnNodeID'];
        }
        return $nodes;
    }
    /**
     * Replaces the explicit site storage nodes of a scope.
     *
     * @param int   $id      the scope id
     * @param array $nodeIDs the node ids; [] names none
     *
     * @return void
     */
    private function _setNodes($id, array $nodeIDs)
    {
        $db = self::$DB->link();
        $db->prepare(
            'DELETE FROM `networkScopeNodes` WHERE `nsnScopeID` = ?'
        )->execute([(int)$id]);
        $insert = $db->prepare(
            'INSERT INTO `networkScopeNodes` (`nsnScopeID`,`nsnNodeID`) '
            . 'VALUES (?,?)'
        );
        foreach (array_unique(array_map('intval', $nodeIDs)) as $nodeID) {
            $insert->execute([(int)$id, $nodeID]);
        }
    }
    /**
     * The values of a write, in the order of the placeholders of add() and
     * edit().
     *
     * @param array $values the VALIDATED row, NetworkScopes::validate(),
     *                      and regProfileID (NetworkScopes::regProfile());
     *                      a row with no regProfileID names no profile
     *
     * @return array name, description, vlan, kind, interface, network, prefix,
     *               rangeStart, rangeEnd, router, dns, leaseTime,
     *               regProfileID, family (v4 when the row has none),
     *               storageGroupID (null when the row has none)
     */
    private function _bind(array $values)
    {
        return [
            (string)$values['name'],
            (string)$values['description'],
            null === $values['vlan'] ? null : (int)$values['vlan'],
            (string)$values['kind'],
            (string)$values['interface'],
            // No network is NULL in both, so the unique key allows many.
            NetworkScopes::hasNetwork($values) ? (string)$values['network'] : null,
            NetworkScopes::hasNetwork($values) ? (int)$values['prefix'] : null,
            (string)$values['rangeStart'],
            (string)$values['rangeEnd'],
            (string)$values['router'],
            (string)$values['dns'],
            null === $values['leaseTime'] ? null : (int)$values['leaseTime'],
            empty($values['regProfileID']) ? null : (int)$values['regProfileID'],
            'v6' === ($values['family'] ?? 'v4') ? 'v6' : 'v4',
            empty($values['storageGroupID']) ? null : (int)$values['storageGroupID'],
        ];
    }
    /**
     * The stored value of the boot files switch.
     *
     * Only true or 1 turns it on. A row that says nothing returns $absent.
     *
     * @param array $values the row of a write
     * @param mixed $absent what a row with no bootFiles key gets
     *
     * @return int|null 1, 0, or $absent
     */
    private function _bootFlag(array $values, $absent)
    {
        if (!array_key_exists('bootFiles', $values)) {
            return $absent;
        }
        return true === $values['bootFiles'] || 1 === $values['bootFiles']
            ? 1
            : 0;
    }
    /**
     * Stores a new scope.
     *
     * A plain INSERT. A name or a subnet that is already used makes the
     * unique key refuse it, and the PDOException reaches the caller.
     *
     * @param array  $values the VALIDATED row, NetworkScopes::validate(), and
     *                       storageNodeIDs (NetworkScopes::storageNodes());
     *                       a row with none names no explicit site nodes.
     *                       storageGroupID (NetworkScopes::storageGroup())
     *                       names the group whose enabled nodes serve the
     *                       scope; a row with none names no group. enabled
     *                       (bool) is optional: absent means true
     * @param int    $userId the acting user's id, 0 when there is none
     * @param string $now    the storage-zone datetime; only a test passes it
     *
     * @throws \InvalidArgumentException when the row names a node list and a
     *                                   storage group, or has no network and
     *                                   needs one; nothing is written
     * @throws \PDOException             when a key refuses the row; a deleted
     *                                   group is 1452 (missingGroup())
     *
     * @return int the id of the new row
     */
    public function add(array $values, $userId, $now = null)
    {
        $this->_oneSource($values);
        $this->_mayHaveNoNetwork($values);
        $now = null === $now ? self::storageNow() : (string)$now;
        $db = self::$DB->link();
        // One transaction: the row and its site nodes commit or fail
        // together, so a refused node never leaves a scope with no nodes.
        return (int)self::$DB->transaction(
            function () use ($db, $values, $userId, $now) {
                $db->prepare(
                    'INSERT INTO `networkScopes` (`nsName`,`nsDescription`,'
                    . '`nsVLAN`,`nsKind`,`nsInterface`,`nsNetwork`,`nsPrefix`,'
                    . '`nsRangeStart`,`nsRangeEnd`,`nsRouter`,`nsDNS`,'
                    . '`nsLeaseTime`,`nsRegProfileID`,`nsFamily`,'
                    . '`nsStorageGroupID`,`nsBootFiles`,'
                    . '`nsCreatedBy`,`nsCreatedAt`,`nsEnabled`) '
                    . 'VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
                )->execute(
                    array_merge(
                        $this->_bind($values),
                        [
                            // Not DHCP data. A row that says nothing is off.
                            $this->_bootFlag($values, 0),
                            (int)$userId > 0 ? (int)$userId : null,
                            $now,
                            // A site-only scope (no DHCP data) is stored
                            // disabled in the same statement, so the daemon
                            // never reads it enabled. A row that says
                            // nothing is enabled, as the column default is. A
                            // row with no network is never enabled (#3688).
                            NetworkScopes::hasNetwork($values)
                            && ($values['enabled'] ?? true) ? 1 : 0
                        ]
                    )
                );
                $id = (int)$db->lastInsertId();
                $this->_setNodes(
                    $id,
                    (array)($values['storageNodeIDs'] ?? [])
                );
                return $id;
            }
        );
    }
    /**
     * Changes a scope, and makes it pending again.
     *
     * A plain UPDATE: a name or a subnet that another row holds is refused by
     * the unique key, and the PDOException reaches the caller.
     *
     * @param int    $id     the row id
     * @param array  $values the VALIDATED row; its storageNodeIDs REPLACE the
     *                       scope's explicit site nodes, so every write
     *                       passes them and an empty list clears them. Its
     *                       storageGroupID REPLACES the group the same way:
     *                       a row with none clears it
     * @param string $now    the storage-zone datetime; only a test passes it
     *
     * @throws \InvalidArgumentException when the row names a node list and a
     *                                   storage group, has no network and
     *                                   needs one, or clears a network that
     *                                   is in use, with the code as its
     *                                   message (NetworkScopes::CLEAR_REFUSALS);
     *                                   nothing is written
     * @throws \PDOException             when a key refuses the row; a name or
     *                                   subnet another row holds, or a deleted
     *                                   group (missingGroup())
     *
     * @return void
     */
    public function edit($id, array $values, $now = null)
    {
        $this->_oneSource($values);
        $this->_mayHaveNoNetwork($values);
        $now = null === $now ? self::storageNow() : (string)$now;
        // One transaction: the UPDATE comes before the site nodes, so a name
        // or subnet the unique key refuses leaves the old ones in place.
        self::$DB->transaction(
            function () use ($id, $values, $now) {
                if (!NetworkScopes::hasNetwork($values)) {
                    $this->_mayClearNetwork((int)$id);
                }
                self::$DB->link()->prepare(
                    'UPDATE `networkScopes` SET `nsName` = ?,'
                    . '`nsDescription` = ?,'
                    . '`nsVLAN` = ?,`nsKind` = ?,`nsInterface` = ?,'
                    . '`nsNetwork` = ?,'
                    . '`nsPrefix` = ?,`nsRangeStart` = ?,`nsRangeEnd` = ?,'
                    . '`nsRouter` = ?,`nsDNS` = ?,`nsLeaseTime` = ?,'
                    . '`nsRegProfileID` = ?,`nsFamily` = ?,'
                    . '`nsStorageGroupID` = ?,'
                    . '`nsBootFiles` = COALESCE(?, `nsBootFiles`),'
                    . '`nsState` = ?,`nsMessage` = ?,`nsUpdatedAt` = '
                    . self::_nextUpdate() . ' WHERE `nsID` = ?'
                )->execute(
                    array_merge(
                        $this->_bind($values),
                        // A write that carries no bootFiles (a profile
                        // import) keeps the stored switch.
                        [$this->_bootFlag($values, null)],
                        ['pending', '', $now, $now, (int)$id]
                    )
                );
                $this->_setNodes(
                    $id,
                    (array)($values['storageNodeIDs'] ?? [])
                );
            }
        );
    }
    /**
     * Refuses to clear the network of a scope that is in use, inside the
     * transaction of the edit (#3688).
     *
     * The caller read the row before the transaction, so another save can
     * have bound it to a registration profile, given it a range or limited a
     * menu entry to it. This locks the scope row, then its menu limits, the
     * order setMenuScopes() uses, and decides on what they hold now. Both
     * reads lock, so neither answers from an older snapshot.
     *
     * @param int $id the scope id
     *
     * @throws \InvalidArgumentException when it may not, with a code of
     *                                   NetworkScopes::CLEAR_REFUSALS
     *
     * @return void
     */
    private function _mayClearNetwork(int $id)
    {
        $db = self::$DB->link();
        $st = $db->prepare(
            'SELECT `nsNetwork` AS `network`,`nsRangeStart` AS `rangeStart`,'
            . '`nsRangeEnd` AS `rangeEnd`,`nsRegProfileID` AS `regProfileID` '
            . 'FROM `networkScopes` WHERE `nsID` = ? FOR UPDATE'
        );
        $st->execute([$id]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        $st->closeCursor();
        if (!is_array($row) || !NetworkScopes::hasNetwork($row)) {
            return;
        }
        // Not on link(): fetch() sees an error after the first row (#4671).
        $limits = self::$DB->query(
            'SELECT `pmsMenuID` FROM `pxeMenuScopes` WHERE `pmsScopeID` = ? '
            . 'FOR UPDATE',
            [],
            [1 => $id]
        )->fetch(\PDO::FETCH_COLUMN, 'fetch_all')->get();
        $code = '';
        if (null !== $row['regProfileID']) {
            $code = NetworkScopes::PROFILE_BOUND;
        } elseif ([] !== $limits) {
            $code = NetworkScopes::MENU_LIMIT;
        } elseif (!NetworkScopes::isSiteOnly($row)) {
            $code = NetworkScopes::RANGE_NO_NETWORK;
        }
        if ('' !== $code) {
            throw new \InvalidArgumentException($code);
        }
    }
    /**
     * One scope, with its explicit site storage nodes. This replaces
     * NetworkRowManager::find(), which cannot read them.
     *
     * @param int $id the row id
     *
     * @return array|null the _shape() of it, null when there is none
     */
    public function find($id)
    {
        $st = self::$DB->link()->prepare(
            'SELECT ' . self::COLUMNS . ' FROM `networkScopes`'
            . ' WHERE `nsID` = ?'
        );
        $st->execute([(int)$id]);
        $r = $st->fetch(\PDO::FETCH_ASSOC);
        $st->closeCursor();
        if (false === $r) {
            return null;
        }
        $nodes = $this->_nodesOf([(int)$r['nsID']]);
        $group = (int)($r['nsStorageGroupID'] ?? 0);
        $groupNodes = $this->_groupNodesOf([$group]);
        return $this->_shape(
            $r,
            $nodes[(int)$r['nsID']] ?? [],
            $groupNodes[$group] ?? []
        );
    }
    /**
     * Every scope, for the checks of a new or changed one.
     *
     * Not scoped: a duplicate is a duplicate whatever the user can see.
     *
     * @return array each the _shape() of a row
     */
    public function all()
    {
        return $this->_select('', 0);
    }
    /**
     * The sites that have no network (#3688), by name.
     *
     * Full registration offers these: no address can choose one, so a person
     * must. Only the id and the name are read, because the list goes to FOS,
     * which has no login.
     *
     * @return array each id (int) and name (string)
     */
    public function withoutNetwork(): array
    {
        // get() answers false for a failed query, and (array)false is one row.
        $rows = self::$DB
            ->query(
                'SELECT `nsID`,`nsName` FROM `networkScopes` '
                . 'WHERE `nsNetwork` IS NULL ORDER BY `nsName`'
            )
            ->fetch('', 'fetch_all')
            ->get();
        $sites = [];
        foreach ($rows ?: [] as $row) {
            $sites[] = [
                'id' => (int)$row['nsID'],
                'name' => (string)$row['nsName']
            ];
        }
        return $sites;
    }
    /**
     * The enabled scopes, the ones the daemon writes to the file.
     *
     * @return array each the _shape() of a row (the daemon reads id, name,
     *               kind, interface, network, prefix, rangeStart, rangeEnd,
     *               router, dns, leaseTime, state, message, updatedAt),
     *               oldest first, at most NetworkScopes::MAX_SCOPES
     */
    public function enabled()
    {
        // A site with no network is stored disabled. The second test keeps it
        // from the DHCP file whatever its flag says (#3688).
        return $this->_select(
            'WHERE `nsEnabled` = 1 AND `nsNetwork` IS NOT NULL',
            NetworkScopes::MAX_SCOPES
        );
    }
    /**
     * The scopes that name a registration profile, enabled or not. A
     * disabled scope still counts: the binding is about the profile.
     *
     * @return array each the _shape() of a row, at most
     *               NetworkScopes::MAX_SCOPES
     */
    public function bound()
    {
        return $this->_select(
            'WHERE `nsRegProfileID` IS NOT NULL',
            NetworkScopes::MAX_SCOPES
        );
    }
    /**
     * The networks each limited menu entry is limited to (#2313), enabled
     * scopes or not: the limit is about the network, as bound() is.
     *
     * The rows are bounded by the entries times the scopes, so there is no
     * LIMIT: a cut list would show an entry that lost its row everywhere. For
     * the same reason a scope with no network stays in the list, with a null
     * network that no address matches: its entry is hidden (#3688).
     *
     * @return array|null each menuID, network and prefix; [] when no entry
     *                    is limited, and also before step 498 made the
     *                    table. null when the read failed: that is NOT
     *                    "none", and the boot menu fails closed on it.
     */
    public function menuLimits()
    {
        $result = self::$DB->query(
            'SELECT `pmsMenuID` AS `menuID`,`nsNetwork` AS `network`,'
            . '`nsPrefix` AS `prefix` FROM `pxeMenuScopes` '
            . 'INNER JOIN `networkScopes` ON `nsID` = `pmsScopeID` '
            . 'ORDER BY `pmsMenuID`,`pmsScopeID`'
        );
        if (false !== $result->error) {
            return self::TABLE_MISSING === (int)$result->errorCode ? [] : null;
        }
        $result = $result->fetch('', 'fetch_all');
        if (false !== $result->error) {
            return null;
        }
        return (array)$result->get();
    }
    /**
     * How many menu entries are limited to each scope, in one query.
     *
     * @return array scope id => count; a scope no entry names has no key. A
     *               failed read gives [], for a count on a page.
     */
    public function menuCounts()
    {
        $result = self::$DB->query(
            'SELECT `pmsScopeID` AS `scope`,COUNT(*) AS `n` '
            . 'FROM `pxeMenuScopes` GROUP BY `pmsScopeID`'
        );
        if (false !== $result->error) {
            return [];
        }
        $counts = [];
        foreach ((array)$result->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get() as $row) {
            $counts[(int)$row['scope']] = (int)$row['n'];
        }
        return $counts;
    }
    /**
     * The ids of the scopes a menu entry is limited to.
     *
     * @param int $menuID the menu entry id
     *
     * @return int[] ascending; [] for every network
     */
    public function menuScopeIDs($menuID)
    {
        $rows = (array)self::$DB
            ->query(
                'SELECT `pmsScopeID` FROM `pxeMenuScopes` '
                . 'WHERE `pmsMenuID` = :menu ORDER BY `pmsScopeID`',
                [],
                [':menu' => (int)$menuID]
            )
            ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')
            ->get();
        return array_map(
            function ($row) {
                return (int)$row['pmsScopeID'];
            },
            $rows
        );
    }
    /**
     * Every menu limit: which menu entry is limited to which scope, for the
     * network profile export (#2313).
     *
     * @return array each menuID and scopeID; [] when no entry is limited,
     *               and when the table does not exist yet
     */
    public function menuPairs()
    {
        $result = self::$DB->query(
            'SELECT `pmsMenuID`,`pmsScopeID` FROM `pxeMenuScopes` '
            . 'ORDER BY `pmsMenuID`,`pmsScopeID`'
        );
        if (false !== $result->error) {
            return [];
        }
        $pairs = [];
        foreach ((array)$result->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get() as $row) {
            $pairs[] = [
                'menuID' => (int)$row['pmsMenuID'],
                'scopeID' => (int)$row['pmsScopeID']
            ];
        }
        return $pairs;
    }
    /**
     * The iPXE menu entries by name, for the network profile (#2313).
     *
     * @return array menu id => name
     */
    public function menuNames()
    {
        $menus = [];
        $rows = (array)self::$DB->query(
            'SELECT `pxeID`,`pxeName` FROM `pxeMenu`'
        )->fetch('', 'fetch_all')->get();
        foreach ($rows as $row) {
            $menus[(int)$row['pxeID']] = (string)$row['pxeName'];
        }
        return $menus;
    }
    /**
     * The menu entries that a registration profile owns, for the network
     * profile (#2313). Their networks are the profile's: the iPXE form
     * refuses to change them.
     *
     * @return array menu id => the name of the owning profile
     */
    public function managedMenus()
    {
        $managed = [];
        $rows = (array)self::$DB->query(
            'SELECT `rpMenuID`,`rpName` FROM `regProfiles` '
            . 'WHERE `rpMenuID` IS NOT NULL'
        )->fetch('', 'fetch_all')->get();
        foreach ($rows as $row) {
            $managed[(int)$row['rpMenuID']] = (string)$row['rpName'];
        }
        return $managed;
    }
    /**
     * The registration profiles a scope can name (#2313).
     *
     * @return array id => ['name' => text, 'enabled' => bool], by name
     */
    public function regProfiles()
    {
        $rows = (array)self::$DB->query(
            'SELECT `rpID`,`rpName`,`rpEnabled` FROM `regProfiles` '
            . 'ORDER BY `rpName`'
        )->fetch('', 'fetch_all')->get();
        $profiles = [];
        foreach ($rows as $row) {
            $profiles[(int)$row['rpID']] = [
                'name' => (string)$row['rpName'],
                'enabled' => 1 === (int)$row['rpEnabled'],
            ];
        }
        return $profiles;
    }
    /**
     * The storage nodes a scope can prefer.
     *
     * @return array id => ['name' => node name, 'group' => group name,
     *               'address' => the node's ngmHostname, 'extra' => its
     *               nodeAddresses by id (#4182), 'serveHttps' => bool,
     *               'tlsPin' => its stored pin or ''], by group name, then
     *               node name
     */
    public function storageNodes()
    {
        // One query for the extra addresses of every node. get() answers
        // false for a failed query, and (array)false is one row.
        $extraRows = self::$DB->query(
            'SELECT `naStorageNodeID`,`naAddress` FROM `nodeAddresses` '
            . 'ORDER BY `naID`'
        )->fetch('', 'fetch_all')->get();
        $extra = [];
        foreach ($extraRows ?: [] as $row) {
            $extra[(int)$row['naStorageNodeID']][] = (string)$row['naAddress'];
        }
        $rows = (array)self::$DB->query(
            'SELECT `ngmID`,`ngmMemberName`,`ngmHostname`,`ngmServeHttps`,`ngmTlsPin`,`ngName` '
            . 'FROM `nfsGroupMembers` '
            . 'INNER JOIN `nfsGroups` ON `ngmGroupID` = `ngID` '
            . 'ORDER BY `ngName`,`ngmMemberName`'
        )->fetch('', 'fetch_all')->get();
        $nodes = [];
        foreach ($rows as $row) {
            $nodes[(int)$row['ngmID']] = [
                'name' => (string)$row['ngmMemberName'],
                'group' => (string)$row['ngName'],
                'address' => (string)$row['ngmHostname'],
                'extra' => $extra[(int)$row['ngmID']] ?? [],
                'serveHttps' => 1 === (int)$row['ngmServeHttps'],
                'tlsPin' => (string)$row['ngmTlsPin']
            ];
        }
        return $nodes;
    }
    /**
     * The storage groups a scope can take its nodes from (#2960).
     *
     * @return array id => group name, by name
     */
    public function storageGroups()
    {
        $rows = (array)self::$DB->query(
            'SELECT `ngID`,`ngName` FROM `nfsGroups` ORDER BY `ngName`'
        )->fetch('', 'fetch_all')->get();
        $groups = [];
        foreach ($rows as $row) {
            $groups[(int)$row['ngID']] = (string)$row['ngName'];
        }
        return $groups;
    }
    /**
     * Limits a menu entry to the scopes another entry is limited to.
     *
     * @param int $fromID the entry to copy from
     * @param int $toID   the entry to limit
     *
     * @return int|false how many rows were copied, 0 when the original is
     *                   limited to none; false when the write failed
     */
    public function copyMenuScopes($fromID, $toID)
    {
        $result = self::$DB->query(
            'INSERT INTO `pxeMenuScopes` (`pmsMenuID`,`pmsScopeID`) '
            . 'SELECT :to, `pmsScopeID` FROM `pxeMenuScopes` '
            . 'WHERE `pmsMenuID` = :from',
            [],
            [':to' => (int)$toID, ':from' => (int)$fromID]
        );
        return false === $result->error
            ? (int)self::$DB->affectedRows()
            : false;
    }
    /**
     * Why a scope with no network may not limit a menu entry (#3688), for
     * setMenuScopes() and for the menu form.
     *
     * @return string
     */
    public static function noNetworkLimitText(): string
    {
        return _('A site with no network cannot limit a menu entry. Remove it from the networks.');
    }
    /**
     * Replaces the scopes a menu entry is limited to, in one transaction.
     *
     * It locks the scope rows first, lowest id first, and refuses one with no
     * network: no client is in it. An edit that clears a network locks the
     * same row before it reads the menu limits (_mayClearNetwork()), so one of
     * the two always sees the other (#3688).
     *
     * @param int   $menuID the menu entry id
     * @param int[] $ids    the scope ids, from NetworkScopes::menuScopes();
     *                      [] limits it to none
     *
     * @throws \InvalidArgumentException when a scope has no network
     * @throws \Throwable                when a write failed; nothing is
     *                                   changed in either case
     *
     * @return void
     */
    public function setMenuScopes($menuID, array $ids)
    {
        self::$DB->transaction(
            function () use ($menuID, $ids) {
                if ([] !== $ids) {
                    $rows = (array)self::$DB->query(
                        'SELECT `nsNetwork` FROM `networkScopes` '
                        . 'WHERE `nsID` IN ('
                        . implode(',', array_map('intval', $ids))
                        . ') ORDER BY `nsID` FOR UPDATE'
                    )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
                    foreach ($rows as $row) {
                        if (!NetworkScopes::hasNetwork(['network' => $row['nsNetwork']])) {
                            throw new \InvalidArgumentException(
                                self::noNetworkLimitText()
                            );
                        }
                    }
                }
                self::$DB->query(
                    'DELETE FROM `pxeMenuScopes` WHERE `pmsMenuID` = :menu',
                    [],
                    [':menu' => (int)$menuID]
                );
                foreach ($ids as $id) {
                    self::$DB->query(
                        'INSERT INTO `pxeMenuScopes` (`pmsMenuID`,`pmsScopeID`)'
                        . ' VALUES (:menu, :scope)',
                        [],
                        [':menu' => (int)$menuID, ':scope' => (int)$id]
                    );
                }
            }
        );
    }
    /**
     * Every scope, for the page.
     *
     * @return array each the _shape() of a row, oldest first, at most
     *               NetworkScopes::MAX_SCOPES
     */
    public function listing()
    {
        return $this->_select('', NetworkScopes::MAX_SCOPES);
    }
    /**
     * Reads rows, oldest first.
     *
     * @param string $where a fixed WHERE clause, '' for none
     * @param int    $limit the most rows, 0 for no limit
     *
     * @return array each the _shape() of a row
     */
    private function _select($where, $limit)
    {
        $rows = (array)self::$DB
            ->query(
                'SELECT ' . self::COLUMNS . ' FROM `networkScopes` '
                . $where . ' ORDER BY `nsID`'
                . ($limit > 0 ? ' LIMIT ' . (int)$limit : '')
            )
            ->fetch('', 'fetch_all')
            ->get();
        // One query for the explicit site nodes of every row, not one per row.
        $nodes = $this->_nodesOf(array_column($rows, 'nsID'));
        // One query for the enabled nodes of every row's group, read live.
        $groupNodes = $this->_groupNodesOf(
            array_column($rows, 'nsStorageGroupID')
        );
        $shaped = [];
        foreach ($rows as $row) {
            $shaped[] = $this->_shape(
                $row,
                $nodes[(int)$row['nsID']] ?? [],
                $groupNodes[(int)($row['nsStorageGroupID'] ?? 0)] ?? []
            );
        }
        return $shaped;
    }
    /**
     * Which field a duplicate-key exception is about.
     *
     * @param \Throwable $e what add() or edit() threw
     *
     * @return string 'name' or 'network' for a duplicate of that key; '' for
     *                any other error
     */
    public static function duplicateField(\Throwable $e)
    {
        $text = self::_duplicateText($e);
        if (false !== strpos($text, 'nsName')) {
            return 'name';
        }
        return false !== strpos($text, 'nsNetwork') ? 'network' : '';
    }
    /**
     * Whether an exception says the storage group is gone.
     *
     * The page checked the id against the groups that existed, and a group
     * deleted since then makes the foreign key refuse the write.
     *
     * @param \Throwable $e what add() or edit() threw
     *
     * @return bool true for a foreign key error (1452) on nsStorageGroupID
     */
    public static function missingGroup(\Throwable $e)
    {
        return $e instanceof \PDOException
            && is_array($e->errorInfo)
            && 1452 === (int)($e->errorInfo[1] ?? 0)
            && false !== strpos((string)($e->errorInfo[2] ?? ''), 'nsStorageGroupID');
    }
}
