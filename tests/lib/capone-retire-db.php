<?php
/**
 * The scratch database and the seeds of the two tests of the named schema step
 * gh3584-retire-capone (#3584). tests/lib/plugin-retire-db.php extends it for
 * the steps that retire location and ou (#3688).
 *
 * Included, never run. Needs FOG_TEST_DSN; the test file checks it.
 */

if (!defined('FOG_SCHEMA')) {
    define('FOG_SCHEMA', 570);
}
require_once __DIR__ . '/named-schema-db.php';
require_once __DIR__ . '/schema-placeholders.php';

/**
 * The step under test, on a database at the positional cutoff.
 */
class CaponeRetireRig
{
    const STEP = 'gh3584-retire-capone';
    const AUDITS = "`auditLog` WHERE `alType` = 'schema.capone.convert'";

    /** @var \PDO */
    public $pdo;
    /** @var FogChecks */
    public $t;
    /** @var array the shipped steps, by id */
    public $steps = [];
    /** @var array the ids of the steps that ran */
    public $ran = [];
    /** @var string */
    private $_serverMode;
    /** @var NamedErrorSink */
    private $_sink;
    /** @var Closure */
    private $_exec;

    /**
     * Builds the cutoff and runs the steps that the step requires.
     *
     * @param string $test     the test name
     * @param string $database the database of this run, as namedDbOpen() names it
     */
    public function __construct(string $test, string $database)
    {
        FogTestHarness::boot($test);
        $this->pdo = namedDbOpen();
        $this->t = new FogChecks();
        $this->_sink = new NamedErrorSink();
        $this->_exec = namedExecutor($this->_sink);

        // The shipped steps, not a fixture.
        \FOG\Items\Schema::$namedFile = null;
        foreach (\FOG\Items\Schema::namedSteps() as $step) {
            $this->steps[$step['id']] = $step;
        }
        $this->t->check('the step ' . static::STEP . ' is there', isset($this->steps[static::STEP]));
        if (!isset($this->steps[static::STEP])) {
            $this->t->finish();
        }

        fogDefineSchemaPlaceholders(dirname(__DIR__, 2) . '/packages/web/commons/schema.php');
        $this->_serverMode = (string)$this->pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $this->pdo->exec("SET SESSION sql_mode=''");
        require_once __DIR__ . '/rehearsal-runner.php';
        namedUseDatabase($this->pdo, $database);
        $built = (new RehearsalRunner())->run(0, FOG_SCHEMA);
        $this->t->check(
            'the positional steps build the cutoff: ' . implode('; ', $built['errors']),
            [] === $built['errors'] && FOG_SCHEMA === $built['landed']
        );
        $this->_need(static::STEP);
    }

    /**
     * Runs the steps that a step requires, and theirs, in order.
     */
    private function _need(string $id): void
    {
        foreach ((array)($this->steps[$id]['requires'] ?? []) as $before) {
            if (isset($this->ran[$before])) {
                continue;
            }
            $this->_need($before);
            $this->ran[$before] = true;
            $err = $this->runStep($before);
            $this->t->check("setup: $before runs: " . (string)$err, null === $err);
        }
    }

    /**
     * Runs a step as the updater does.
     *
     * @param string|null $id   the step, null for the one under test
     * @param int|null    $only how many statements run before the
     *                          interruption, null for all
     *
     * @return string|null the error
     */
    public function runStep(?string $id = null, ?int $only = null): ?string
    {
        $id = $id ?? static::STEP;
        // The step runs in the server's own mode, as the updater runs it.
        $this->pdo->exec('SET SESSION sql_mode=' . $this->pdo->quote($this->_serverMode));
        \FOG\Db\DatabaseManager::forgetTableColumns();
        $statements = $this->steps[$id]['run']();
        foreach (array_slice($statements, 0, $only) as $statement) {
            $this->_sink->reset();
            if (!($this->_exec)($statement, $id, $statements)) {
                return $this->_sink->first();
            }
        }
        return null;
    }

    /**
     * The rows of a table expression.
     */
    public function count(string $from): int
    {
        return (int)$this->pdo->query("SELECT COUNT(*) FROM $from")->fetchColumn();
    }

    /**
     * One OS, two enabled images and a disabled one.
     */
    public function images(): void
    {
        $this->pdo->exec("SET SESSION sql_mode=''");
        $this->pdo->exec("INSERT IGNORE INTO `os` (`osID`, `osName`) VALUES (900, 'capone test os')");
        foreach ([901 => 1, 902 => 1, 903 => 0] as $id => $enabled) {
            $this->pdo->exec(
                'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageOSID`, `imageTypeID`, `imagePartitionTypeID`, `imageEnabled`)'
                . " VALUES ($id, 'capone$id', 'capone$id', 900, 1, 1, $enabled)"
            );
        }
    }

    /**
     * What an installed capone leaves, with these rules. No model is left.
     *
     * @param array  $rules    each [key, image id]
     * @param string $dmi      the DMI field
     * @param array  $plugin   pInstalled and pState
     * @param string $shutdown the shutdown setting
     */
    public function seed(
        array $rules,
        string $dmi = 'system-product-name',
        array $plugin = ['1', '1'],
        string $shutdown = '0'
    ): void {
        $pdo = $this->pdo;
        $pdo->exec("SET SESSION sql_mode=''");
        foreach (['hardwareModelImageAssoc', 'hardwareModelRules', 'hardwareModels', 'hardwareManufacturerAliases', 'hardwareManufacturers'] as $table) {
            $pdo->exec("DELETE FROM `$table`");
        }
        $pdo->exec('DELETE FROM ' . self::AUDITS);
        $pdo->exec("DELETE FROM `plugins` WHERE `pName` = 'capone'");
        $pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` LIKE 'FOG\\_PLUGIN\\_CAPONE%'");
        $pdo->exec('DROP TABLE IF EXISTS `capone`');
        // The 1.5 table.
        $pdo->exec(
            'CREATE TABLE `capone` (`cID` int NOT NULL AUTO_INCREMENT, `cImageID` int NOT NULL, '
            . '`cOSID` int NOT NULL, `cKey` varchar(255) NOT NULL, PRIMARY KEY (`cID`)) ENGINE=MyISAM DEFAULT CHARSET=utf8'
        );
        $add = $pdo->prepare('INSERT INTO `capone` (`cKey`, `cImageID`, `cOSID`) VALUES (?, ?, 0)');
        foreach ($rules as $rule) {
            $add->execute($rule);
        }
        $add = $pdo->prepare(
            'INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`)'
            . " VALUES (?, 'd', ?, 'Plugin: Capone')"
        );
        $add->execute(['FOG_PLUGIN_CAPONE_DMI', $dmi]);
        $add->execute(['FOG_PLUGIN_CAPONE_SHUTDOWN', $shutdown]);
        $this->pluginSystem('1');
        $pdo->prepare("INSERT INTO `plugins` (`pName`, `pInstalled`, `pState`) VALUES ('capone', ?, ?)")->execute($plugin);
    }

    /**
     * The blank row that Plugin::getPlugins() inserts at each boot for a
     * plugin directory with no row. A release can still bundle capone.
     */
    public function boot(): void
    {
        $this->pdo->exec("SET SESSION sql_mode=''");
        $this->pdo->exec("INSERT IGNORE INTO `plugins` (`pName`, `pDescription`) VALUES ('capone', 'd')");
    }

    /**
     * Stores the plugin system switch, or removes its row for null.
     */
    public function pluginSystem(?string $value): void
    {
        $this->pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` = 'FOG_PLUGINSYS_ENABLED'");
        if (null !== $value) {
            $this->pdo->prepare(
                'INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`)'
                . " VALUES ('FOG_PLUGINSYS_ENABLED', 'd', ?, 'Plugin System')"
            )->execute([$value]);
        }
    }

    /**
     * Every model as name => [rules, image ids].
     */
    public function models(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT `hwmID`, `hwmName` FROM `hardwareModels` ORDER BY `hwmID`')->fetchAll(\PDO::FETCH_NUM) as $row) {
            $rules = $this->pdo->query(
                "SELECT CONCAT_WS('|', IFNULL(`hwrManufacturerID`, 'any'), `hwrSource`, `hwrMode`, `hwrPattern`)"
                . ' FROM `hardwareModelRules` WHERE `hwrModelID` = ' . (int)$row[0]
            )->fetchAll(\PDO::FETCH_COLUMN);
            $images = $this->pdo->query(
                'SELECT `hmiaImageID` FROM `hardwareModelImageAssoc` WHERE `hmiaModelID` = ' . (int)$row[0] . ' ORDER BY `hmiaImageID`'
            )->fetchAll(\PDO::FETCH_COLUMN);
            $out[$row[1]] = [$rules, array_map('intval', $images)];
        }
        return $out;
    }

    /**
     * The text, outcome and count of the one report.
     */
    public function report(): array
    {
        $rows = $this->pdo->query(
            'SELECT `alText`, `alOutcome`, `alAffectedCount` FROM ' . static::AUDITS
        )->fetchAll(\PDO::FETCH_NUM);
        return 1 === count($rows) ? $rows[0] : ['no single report', count($rows), 0];
    }

    /**
     * Whether the one report holds each of these texts.
     */
    public function says(string ...$parts): bool
    {
        foreach ($parts as $part) {
            if (false === strpos($this->report()[0], $part)) {
                return false;
            }
        }
        return true;
    }

    /**
     * How many plugins rows and settings of capone are left.
     */
    public function leftovers(): array
    {
        return [
            $this->count("`plugins` WHERE `pName` = 'capone'"),
            $this->count("`globalSettings` WHERE `settingKey` LIKE 'FOG\\_PLUGIN\\_CAPONE%'")
        ];
    }
}
