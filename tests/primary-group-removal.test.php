<?php
/**
 * Removing the primary storage group of an image or a snapin.
 *
 * Image::save() and Snapin::save() read the primary group id before
 * assocSetter() deletes the removed rows. They then call setPrimaryGroup(),
 * which INSERTs a missing row and flags it primary. So removing the primary
 * group on the Storage Groups tab did nothing: the page said updated and the
 * group was still associated, as primary. SyncPath::save() calls
 * setPrimaryGroup() only for a group that is still in `storagegroups` after
 * the association change; the two models now do the same.
 *
 * This drives the real save() of both models with a database that keeps the
 * association rows in memory, and reads the rows after save().
 *
 * Usage: php tests/primary-group-removal.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('primary-group-removal');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

/**
 * The rows of one association table, and the INSERTs the code tried.
 */
class PrimaryGroupFakeTable
{
    /** @var string */
    public $table;
    /** @var array<string, string> column name => key of a test row */
    public $cols;
    /** @var array<int, array<string, int>> */
    public $rows = [];
    /** @var int */
    public $inserts = 0;

    /**
     * @param string $table The table name.
     * @param array  $cols  Column name => row key (id, item, group, primary).
     */
    public function __construct($table, array $cols)
    {
        $this->table = $table;
        $this->cols = $cols;
    }

    /**
     * Does one row pass the WHERE of a statement?
     *
     * @param array  $row    The test row.
     * @param string $sql    The statement.
     * @param array  $params The bound values.
     *
     * @return bool
     */
    public function matches(array $row, $sql, array $params)
    {
        preg_match_all(
            '/`(\w+)`\s*(?:=\s*:(\w+)|IN\s*\(([^)]*)\))/',
            substr($sql, (int)strpos($sql, 'WHERE')),
            $m,
            PREG_SET_ORDER
        );
        foreach ($m as $cond) {
            if (!isset($this->cols[$cond[1]])) {
                continue;
            }
            $have = (int)$row[$this->cols[$cond[1]]];
            if (!empty($cond[3])) {
                preg_match_all('/:(\w+)/', $cond[3], $names);
                $wants = [];
                foreach ($names[1] as $name) {
                    $wants[] = (int)($params[$name] ?? $params[':' . $name] ?? -1);
                }
                if (!in_array($have, $wants, true)) {
                    return false;
                }
                continue;
            }
            $want = $params[$cond[2]] ?? $params[':' . $cond[2]] ?? null;
            if ($have !== (int)$want) {
                return false;
            }
        }
        return true;
    }

    /**
     * The INSERTs the code tried. A method, so a test reads the live value.
     *
     * @return int
     */
    public function insertCount()
    {
        return $this->inserts;
    }

    /**
     * The group ids of one item, ascending.
     *
     * @param int $item The item id.
     *
     * @return int[]
     */
    public function groupsOf($item)
    {
        $g = [];
        foreach ($this->rows as $row) {
            if ((int)$row['item'] === $item) {
                $g[] = (int)$row['group'];
            }
        }
        sort($g);
        return $g;
    }

    /**
     * The primary group ids of one item.
     *
     * @param int $item The item id.
     *
     * @return int[]
     */
    public function primaryOf($item)
    {
        $p = [];
        foreach ($this->rows as $row) {
            if ((int)$row['item'] === $item && $row['primary']) {
                $p[] = (int)$row['group'];
            }
        }
        return $p;
    }

    /**
     * Answer one statement on this table.
     *
     * @param string $sql    The statement.
     * @param array  $params The bound values.
     *
     * @return array|null
     */
    public function answer($sql, array $params)
    {
        if (false === strpos($sql, $this->table)) {
            return null;
        }
        $keyOf = array_flip($this->cols);
        if (0 === strpos($sql, 'DELETE')) {
            foreach ($this->rows as $i => $row) {
                if ($this->matches($row, $sql, $params)) {
                    unset($this->rows[$i]);
                }
            }
            $this->rows = array_values($this->rows);
            return [];
        }
        if (0 === strpos($sql, 'INSERT')) {
            // INSERT (item col, group col) VALUES (:a, :b), ...
            preg_match('/\(([^)]*)\)\s*VALUES/is', $sql, $c);
            $names = array_map(
                function ($col) {
                    return trim($col, '` ');
                },
                explode(',', $c[1])
            );
            $values = array_values($params);
            $n = count($names);
            for ($i = 0; $i + $n <= count($values); $i += $n) {
                $row = ['id' => count($this->rows) + 100, 'primary' => 0];
                foreach ($names as $k => $name) {
                    $row[$this->cols[$name]] = (int)$values[$i + $k];
                }
                $this->rows[] = $row;
            }
            ++$this->inserts;
            return [];
        }
        if (0 === strpos($sql, 'UPDATE')) {
            // SET primary = :update_primary WHERE (item [AND group])
            foreach ($this->rows as $i => $row) {
                if ($this->matches($row, $sql, $params)) {
                    $this->rows[$i]['primary'] = (int)$params['update_primary'];
                }
            }
            return [];
        }
        if (0 === strpos($sql, 'SELECT')) {
            preg_match('/^SELECT\s+(.*?)\s+FROM/s', $sql, $c);
            $out = [];
            foreach ($this->rows as $row) {
                if (!$this->matches($row, $sql, $params)) {
                    continue;
                }
                // The model load reads one row, not a list of rows.
                if (false !== strpos($c[1], '`' . $this->table . '`.*')) {
                    $one = [];
                    foreach ($this->cols as $col => $key) {
                        $one[$col] = $row[$key];
                    }
                    return $one;
                }
                $one = [];
                foreach ($this->cols as $col => $key) {
                    if (false !== strpos($c[1], "`$col`")) {
                        $one[$col] = $row[$key];
                    }
                }
                $out[] = $one;
            }
            return $out;
        }
        return null;
    }
}

// Column names are the real ones: ImageAssociation and
// SnapinGroupAssociation $databaseFields.
$cases = [
    'Image' => [
        'class' => 'FOG\Items\Image',
        'entity' => '/FROM `images`.*WHERE `imageID`=:id/s',
        'table' => new PrimaryGroupFakeTable(
            'imageGroupAssoc',
            [
                'igaID' => 'id',
                'igaImageID' => 'item',
                'igaStorageGroupID' => 'group',
                'igaPrimary' => 'primary',
            ]
        ),
    ],
    'Snapin' => [
        'class' => 'FOG\Items\Snapin',
        'entity' => '/FROM `snapins`.*WHERE `sID`=:id/s',
        'table' => new PrimaryGroupFakeTable(
            'snapinGroupAssoc',
            [
                'sgaID' => 'id',
                'sgaSnapinID' => 'item',
                'sgaStorageGroupID' => 'group',
                'sgaPrimary' => 'primary',
            ]
        ),
    ],
];

foreach ($cases as $name => $case) {
    $store = $case['table'];
    $entity = $case['entity'];
    $class = $case['class'];
    // The item row: every column of the model, filled with a marker.
    $ref = new \ReflectionProperty($class, 'databaseFields');
    $ref->setAccessible(true);
    $itemRow = FogFakePdo::defaultRow(
        array_values($ref->getValue((new \ReflectionClass($class))
            ->newInstanceWithoutConstructor())),
        7
    );
    // The image load also joins the type tables; give it their columns.
    if ('Image' === $name) {
        $itemRow += [
            'imageTypeName' => 'type',
            'imageTypeValue' => 'type',
            'imagePartitionTypeName' => 'part',
            'imagePartitionTypeValue' => 'part',
        ];
    }
    $db->responder = function ($sql, $params) use ($store, $entity, $itemRow) {
        if (preg_match($entity, $sql)) {
            return $itemRow;
        }
        return $store->answer($sql, $params);
    };
    $groupsRow = function () {
        return [
            ['id' => 1, 'item' => 7, 'group' => 2, 'primary' => 1],
            ['id' => 2, 'item' => 7, 'group' => 3, 'primary' => 0],
        ];
    };

    // Removing the primary group: the row stays gone, nothing is put back.
    $store->rows = $groupsRow();
    $store->inserts = 0;
    $item = new $class(7);
    $item->removeGroup([2]);
    $item->save();
    $t->check(
        "$name: removing the primary group leaves it removed, no row put back",
        [3] === $store->groupsOf(7)
            && !in_array(2, $store->primaryOf(7), true)
            && 0 === $store->insertCount()
    );

    // Removing a group that is not primary: the primary stays.
    $store->rows = $groupsRow();
    $store->inserts = 0;
    $item = new $class(7);
    $item->removeGroup([3]);
    $item->save();
    $t->check(
        "$name: removing a non-primary group keeps the primary",
        [2] === $store->groupsOf(7) && [2] === $store->primaryOf(7)
    );

    // Adding a group: the primary stays and the new group is not primary.
    $store->rows = [['id' => 1, 'item' => 7, 'group' => 2, 'primary' => 1]];
    $item = new $class(7);
    $item->addGroup([4]);
    $item->save();
    $t->check(
        "$name: adding a group keeps the primary, the new group is not primary",
        [2, 4] === $store->groupsOf(7) && [2] === $store->primaryOf(7)
    );
}

$t->finish();
