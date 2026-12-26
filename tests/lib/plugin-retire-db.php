<?php
/**
 * What the tests of the named schema steps gh3688-retire-location and
 * gh3688-retire-ou share (#3688).
 *
 * Included, never run. Needs FOG_TEST_DSN; the test file checks it.
 */

require_once __DIR__ . '/capone-retire-db.php';

/**
 * A step that retires a plugin, on the newest schema, so FOG's own classes
 * can read the result. A subclass names the step in STEP and AUDITS.
 */
abstract class PluginRetireRig extends CaponeRetireRig
{
    /** The plugin, in lower case. */
    const PLUGIN = '';

    /**
     * Builds the cutoff and runs every shipped step except the one under test.
     *
     * @param string $test the test name
     */
    public function __construct(string $test)
    {
        parent::__construct($test, 'fog_named_' . getmypid());
        // A step logs each line of its report. The checks read the audit row.
        ini_set('error_log', '/dev/null');
        $errors = [];
        foreach (array_keys($this->steps) as $id) {
            if (static::STEP !== $id && !isset($this->ran[$id])) {
                $errors[] = $this->runStep($id);
            }
        }
        $errors = array_filter($errors);
        $this->t->check('setup: every other step runs: ' . implode('; ', $errors), [] === $errors);
        $this->sql('INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (910, \'north\'), (920, \'south\'), (930, \'empty\')');
        foreach ([911 => [910, 1], 912 => [910, 1], 921 => [920, 1], 922 => [920, 0], 931 => [930, 0]] as $id => $node) {
            $this->sql(
                'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmHostname`,'
                . ' `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmIsEnabled`, `ngmMaxClients`)'
                . " VALUES ($id, 'node$id', {$node[0]}, '192.0.2." . ($id - 900) . "', '/images', '/images', 'u', '{$node[1]}', 10)"
            );
        }
    }

    /**
     * Runs one seed statement, in the loose mode that old rows need.
     */
    public function sql(string $sql, array $values = []): void
    {
        $this->pdo->exec("SET SESSION sql_mode=''");
        $this->pdo->prepare($sql)->execute($values);
    }

    /**
     * The first column of every row.
     */
    public function column(string $sql): array
    {
        return $this->pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * A clean start: these hosts, the plugin row, and the plugin system on.
     *
     * @param int[] $hosts  the host ids; each name is h and the id
     * @param array $plugin pInstalled and pState
     */
    public function start(array $hosts, array $plugin = ['1', '1']): void
    {
        $this->pdo->exec('DELETE FROM `hosts`');
        $this->pdo->exec('DELETE FROM ' . static::AUDITS);
        $this->sql('DELETE FROM `plugins` WHERE LOWER(`pName`) = ?', [static::PLUGIN]);
        $this->sql('INSERT INTO `plugins` (`pName`, `pInstalled`, `pState`) VALUES (?, ?, ?)', array_merge([static::PLUGIN], $plugin));
        $this->pluginSystem('1');
        foreach ($hosts as $id) {
            $this->sql('INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (?, ?)', [$id, "h$id"]);
        }
    }

    /**
     * The blank row that Plugin::getPlugins() inserts at each boot while the
     * release still bundles the plugin.
     */
    public function boot(): void
    {
        $this->sql('INSERT IGNORE INTO `plugins` (`pName`, `pDescription`) VALUES (?, \'d\')', [static::PLUGIN]);
    }

    /**
     * The hosts table without one column, to prove that nothing else changed.
     */
    public function hostsWithout(string $column): array
    {
        $rows = $this->pdo->query('SELECT * FROM `hosts` ORDER BY `hostID`')->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            unset($row[$column]);
        }
        return $rows;
    }

    /**
     * How many foreign keys these tables have.
     */
    public function foreignKeys(string $a, string $b): int
    {
        return $this->count(
            'information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE()'
            . " AND TABLE_NAME IN ('$a', '$b') AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
        );
    }

    /**
     * The checks that are the same for each plugin, run last. $seed makes one
     * convertible row for host 1, with these pInstalled and pState. $state
     * reads what the conversion changes.
     */
    public function commonCases(callable $seed, callable $state, string $table, string $assoc): void
    {
        $t = $this->t;
        $active = "`plugins` WHERE LOWER(`pName`) = '" . static::PLUGIN . "'";

        foreach (['installed but off' => ['1', '0'], 'not installed but on' => ['0', '1']] as $what => $plugin) {
            $seed($plugin);
            $was = $state();
            $err = $this->runStep();
            $t->check(
                "a plugin that is $what converts nothing: " . (string)$err,
                null === $err && $was === $state() && 0 === $this->count($active)
            );
            $t->check(
                'and the report says why',
                $this->says('was not installed and active') && 'partial' === $this->report()[1]
            );
        }
        foreach (['0', '', null] as $switch) {
            $seed(['1', '1']);
            $this->pluginSystem($switch);
            $was = $state();
            $err = $this->runStep();
            $t->check(
                'the plugin system off (' . var_export($switch, true) . ') converts nothing: ' . (string)$err,
                null === $err && $was === $state() && $this->says('The plugin system was turned off')
            );
        }

        // Never installed: a blank row and no table row to report.
        $seed(['0', '0']);
        $was = $state();
        $err = $this->runStep();
        $t->check(
            'a blank plugins row converts and reports nothing: ' . (string)$err,
            null === $err && $was === $state() && 0 === $this->count(static::AUDITS)
        );

        // A write that fails halfway, after the first ones went through.
        $seed(['1', '1']);
        $was = [$state(), $this->count($active)];
        $this->pdo->exec(
            'CREATE TRIGGER `retire_stop` BEFORE UPDATE ON `hosts` FOR EACH ROW'
            . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stopped by the test'"
        );
        $err = (string)$this->runStep();
        $t->check("a failed write is the step's error: $err", false !== strpos($err, 'stopped by the test'));
        $t->check('and it leaves nothing half converted', $was === [$state(), $this->count($active)] && 0 === $this->count(static::AUDITS));
        $this->pdo->exec('DROP TRIGGER `retire_stop`');
        $err = $this->runStep();
        $t->check('the next run converts: ' . (string)$err, null === $err && $was[0] !== $state());

        // A failed read is not "no rows".
        $seed(['1', '1']);
        $was = [$state(), $this->count($active)];
        $this->pdo->exec("RENAME TABLE `hosts` TO `hosts_gone`");
        $err = $this->runStep();
        $this->pdo->exec("RENAME TABLE `hosts_gone` TO `hosts`");
        $t->check(
            'a failed read is the error, and the plugin stays: ' . (string)$err,
            null !== $err && $was === [$state(), $this->count($active)]
        );

        $seed(['1', '1']);
        $this->pdo->exec("DROP TABLE `$assoc`");
        $err = $this->runStep();
        $t->check('the step runs without the association table: ' . (string)$err, null === $err && 0 === $this->count($active));
        $this->pdo->exec("DROP TABLE `$table`");
        $this->start([1]);
        $err = $this->runStep();
        $t->check(
            'the step runs with no table: ' . (string)$err,
            null === $err && 0 === $this->count($active) && 0 === $this->count(static::AUDITS)
        );
    }
}
