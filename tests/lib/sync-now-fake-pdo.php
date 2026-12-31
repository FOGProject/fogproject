<?php
/**
 * The reads of FOG\Util\SyncNow, for a DB-free test of the Storage Sync page
 * (#3848).
 *
 * SyncNow reads through the raw PDO handle. Set one of these as the pdo of
 * FogTestHarness::fakeDb(), and set what the tables hold. The
 * real statements are tested on a database, in tests/sync-now-db.test.php and
 * tests/syncpath-sync-now-page-db.test.php.
 *
 * Not a test: tests/run-all.sh runs only tests/*.test.*.
 */

require_once __DIR__ . '/fog-test-harness.php';

/** A statement whose rows depend on the values it is executed with. */
class SyncNowFakeStatement extends FogFakeStatement
{
    /** @var callable fn(array $binds): array */
    private $_answer;
    /** @var array */
    private $_found = [];

    public function __construct(callable $answer)
    {
        parent::__construct([]);
        $this->_answer = $answer;
    }

    public function execute(array $binds = [])
    {
        $this->_found = ($this->_answer)($binds);
        return true;
    }

    public function fetchAll($mode = null)
    {
        return $this->_found;
    }
}

class SyncNowFakePdo extends FogFakePdo
{
    /**
     * @var array Each storage node: [id, name, group, group name, master], and
     *            what differs from a normal node, by column.
     */
    public $nodes = [];
    /** @var array [itemID => ['spName', 'spPath', 'spIsEnabled', 'groups' => [groupID => primary]]] */
    public $items = [];
    /** @var array Rows of syncNow, by column. See row(). */
    public $rows = [];

    /**
     * One row of syncNow, as SyncNow::_rows() reads it.
     *
     * @param int    $item  The sync item.
     * @param int    $node  The target node.
     * @param string $state The state.
     * @param array  $more  Other values, by column.
     *
     * @return void
     */
    public function row($item, $node, $state, array $more = [])
    {
        $names = array_column($this->nodes, 1, 0);
        $source = $more['snSourceID'] ?? 1;
        $this->rows[] = $more + [
            'snID' => count($this->rows) + 1, 'snItemID' => $item, 'snNodeID' => $node, 'snSourceID' => $source,
            'snPath' => $this->items[$item]['spPath'], 'snState' => $state, 'snMessage' => '', 'snBy' => 'ann',
            'snTime' => '2026-12-05 10:00:00', 'snSeen' => '2026-12-05 10:01:00',
            'snEnded' => in_array($state, ['done', 'failed'], true) ? '2026-12-05 10:02:00' : null,
            'active' => (int)in_array($state, ['waiting', 'copying', 'checking'], true),
            'name' => $names[$node], 'sourceName' => $names[$source] ?? null, 'age' => 60, 'silence' => 5
        ];
    }

    public function prepare($sql)
    {
        if (false !== strpos($sql, 'FROM `syncNow`')) {
            return new SyncNowFakeStatement(function (array $binds): array {
                return array_values(array_filter($this->rows, static function (array $row) use ($binds): bool {
                    return (int)$row['snItemID'] === (int)($binds[0] ?? 0);
                }));
            });
        }
        if (false !== strpos($sql, 'FROM `syncPaths` WHERE `spID` = ?')) {
            return new SyncNowFakeStatement(function (array $binds): array {
                return isset($this->items[$binds[0]]) ? [$this->items[$binds[0]]] : [];
            });
        }
        if (false !== strpos($sql, 'FROM `syncPathGroupAssoc` WHERE `spgaSyncPathID` = ?')) {
            return new SyncNowFakeStatement(function (array $binds): array {
                return $this->items[$binds[0]]['groups'] ?? [];
            });
        }
        if (false !== strpos($sql, 'FROM `nfsGroupMembers` LEFT JOIN `nfsGroups`')) {
            return new FogFakeStatement(array_map(static function (array $node): array {
                list($id, $name, $group, $groupName, $master) = $node;
                return ($node[5] ?? []) + [
                    'ngmID' => $id, 'ngmMemberName' => $name, 'ngmGroupID' => $group, 'ngName' => $groupName,
                    'ngmIsMasterNode' => (int)$master, 'ngmIsEnabled' => 1, 'ngmIsExternal' => 0,
                    'ngmHostname' => "10.0.0.$id", 'ngmFTPPath' => '/images'
                ];
            }, $this->nodes));
        }
        return parent::prepare($sql);
    }
}
