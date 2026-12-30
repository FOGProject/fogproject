<?php
/**
 * What the schema steps that retire a plugin have in common (#3688).
 *
 * PHP version 7.4+
 *
 * @category PluginRetirement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Db;

use FOG\Audit\Audit;
use FOG\Base\FOGBase;

/**
 * What the schema steps that retire a plugin have in common (#3688).
 *
 * The plugin's code can be gone when a step runs, so a step reads the plugin's
 * tables with SQL.
 *
 * The rules are the ones of commons/schema-named/gh3584-retire-capone.php,
 * which came first and keeps its own copy. That step already ran on Beta
 * servers, so it stays as it ran: a change to it would reach only the servers
 * that did not run it yet, and the two would differ.
 *
 * @category PluginRetirement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class PluginRetirement extends FOGBase
{
    /**
     * The most lines of one kind that the Audit Log row holds. The PHP error
     * log has every line.
     *
     * @var int
     */
    const MAX_LINES = 50;
    /**
     * Runs one statement.
     *
     * @param string $sql    the statement
     * @param array  $values the values of its placeholders
     *
     * @throws \PDOException when it fails
     *
     * @return \PDOStatement
     */
    public static function run(string $sql, array $values = []): \PDOStatement
    {
        $statement = self::$DB->link()->prepare($sql);
        $statement->execute($values);
        return $statement;
    }
    /**
     * Reads every row. A failed read throws: it is not "no rows".
     *
     * @param string $sql    the query
     * @param array  $values the values of its placeholders
     *
     * @throws \PDOException when it fails
     *
     * @return array
     */
    public static function rows(string $sql, array $values = []): array
    {
        return self::run($sql, $values)->fetchAll(\PDO::FETCH_ASSOC);
    }
    /**
     * Whether each of these tables exists.
     *
     * @param string ...$tables the tables
     *
     * @return bool
     */
    public static function hasTables(string ...$tables): bool
    {
        foreach ($tables as $table) {
            if (!self::rows(
                'SELECT 1 FROM information_schema.TABLES'
                . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$table]
            )) {
                return false;
            }
        }
        return true;
    }
    /**
     * Whether a plugin is installed and active. The switch of the plugin
     * system is not part of the answer.
     *
     * @param string $plugin the plugin, in lower case
     *
     * @return bool
     */
    public static function isActive(string $plugin): bool
    {
        return [] !== self::rows(
            'SELECT 1 FROM `plugins` WHERE LOWER(`pName`) = ?'
            . " AND `pInstalled` = '1' AND `pState` = '1'",
            [$plugin]
        );
    }
    /**
     * Converts the data of a plugin, reports it in the Audit Log, and deletes
     * its plugins row and its settings, in one transaction. A failure leaves
     * everything as it was.
     *
     * @param string   $plugin   the plugin, which is its main table too
     * @param string   $label    what the Audit Log row is about
     * @param string[] $settings the settings that only the plugin used
     * @param array    $off      why nothing converts: 'system' when the plugin
     *                           system is off, 'plugin' when the plugin is
     * @param callable $convert  does the writes. It returns 'text' (one
     *                           sentence), 'count' (the affected rows),
     *                           'missed' (what did not convert) and 'notes'
     *                           (what to check), the last two as lines
     *
     * @return true|string true, or the error
     */
    public static function retire(
        string $plugin,
        string $label,
        array $settings,
        array $off,
        callable $convert
    ) {
        try {
            $lines = self::$DB->transaction(
                static function () use ($plugin, $label, $settings, $off, $convert): array {
                    $why = self::_whyNot($plugin, $settings, $off);
                    $lines = [];
                    if (null !== $why) {
                        $lines = self::_record(
                            $plugin,
                            $label,
                            '' === $why
                                ? $convert()
                                : ['text' => $why, 'count' => 0, 'missed' => [], 'notes' => []],
                            '' !== $why
                        );
                    }
                    self::run('DELETE FROM `plugins` WHERE LOWER(`pName`) = ?', [$plugin]);
                    foreach ($settings as $key) {
                        self::run('DELETE FROM `globalSettings` WHERE `settingKey` = ?', [$key]);
                    }
                    return $lines;
                }
            );
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
        self::_log($plugin, $lines);
        return true;
    }
    /**
     * Removes what a retired plugin leaves in core.
     *
     * Every foreign key of its tables goes, so a leftover row never blocks a
     * delete in core and never goes with one. The keys are read from
     * information_schema, so their names do not matter. The role grants go as
     * an uninstall removes them (Authorization::purgePermissions()).
     *
     * @param string $plugin    the plugin, which is its permission node
     * @param string ...$tables its tables; one that does not exist has no key
     *
     * @return true|string true, or the error
     */
    public static function removeLeftovers(string $plugin, string ...$tables)
    {
        try {
            self::run(
                'DELETE FROM `rolePermissions` WHERE `rpName` = ? OR `rpName` LIKE ?',
                [$plugin, "$plugin.%"]
            );
            foreach ($tables as $table) {
                $keys = self::rows(
                    'SELECT `CONSTRAINT_NAME` AS `n` FROM information_schema.TABLE_CONSTRAINTS'
                    . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
                    . " AND CONSTRAINT_TYPE = 'FOREIGN KEY'",
                    [$table]
                );
                foreach ($keys as $key) {
                    self::run("ALTER TABLE `$table` DROP FOREIGN KEY `{$key['n']}`");
                }
            }
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
        return true;
    }
    /**
     * Why the data of a plugin does not convert.
     *
     * Off means that an administrator turned it off, so the upgrade does not
     * turn its effect on. The switch is read here and not through
     * getSetting(), whose cache can be older than this transaction.
     *
     * Plugin::getPlugins() inserts a blank row at each boot while the release
     * still bundles the plugin. So a blank row and no setting is a server
     * where a run before this one decided, or where nobody installed it.
     *
     * @param string   $plugin   the plugin
     * @param string[] $settings its settings
     * @param array    $off      the reasons, as retire() takes them
     *
     * @return string|null '' to convert, null when there is nothing to
     *                     convert or to report
     */
    private static function _whyNot(string $plugin, array $settings, array $off): ?string
    {
        if (!self::hasTables($plugin) || !self::rows("SELECT 1 FROM `$plugin` LIMIT 1")) {
            return null;
        }
        $known = [] !== self::rows(
            'SELECT 1 FROM `plugins` WHERE LOWER(`pName`) = ?'
            . " AND (`pInstalled` = '1' OR `pState` = '1')",
            [$plugin]
        );
        foreach ($settings as $key) {
            $known = $known || self::rows('SELECT 1 FROM `globalSettings` WHERE `settingKey` = ?', [$key]);
        }
        if (!$known) {
            return null;
        }
        $switch = self::rows("SELECT `settingValue` FROM `globalSettings` WHERE `settingKey` = 'FOG_PLUGINSYS_ENABLED'");
        if (!trim((string)($switch[0]['settingValue'] ?? ''))) {
            return $off['system'];
        }
        return self::isActive($plugin) ? '' : $off['plugin'];
    }
    /**
     * Writes the Audit Log row.
     *
     * @param string $plugin  the plugin
     * @param string $label   what the row is about
     * @param array  $report  the report, as retire() describes it
     * @param bool   $partial whether the row is "partial" with no missed line
     *
     * @return string[] the lines for the error log, after the commit
     */
    private static function _record(string $plugin, string $label, array $report, bool $partial): array
    {
        $text = $report['text'];
        $log = [$text];
        foreach (
            [
                [_('Not converted:'), $report['missed']],
                [_('Check:'), $report['notes']]
            ] as list($head, $lines)
        ) {
            if (!$lines) {
                continue;
            }
            // One line for each entry: a stored name can hold a line break.
            $lines = (array)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $lines);
            foreach ($lines as $line) {
                $log[] = "$head $line";
            }
            $text .= " $head " . implode(' ', array_slice($lines, 0, self::MAX_LINES));
            if (count($lines) > self::MAX_LINES) {
                $text .= ' ' . sprintf(
                    /* translators: %d is a count of report lines that are not shown */
                    _('And %d more: see the PHP error log.'),
                    count($lines) - self::MAX_LINES
                );
            }
        }
        // A row that cannot be stored must not stop the upgrade: record()
        // then answers false, and the log is the only report. It is written
        // now, so a crash after the commit does not lose it.
        $stored = Audit::record(
            [
                'type' => "schema.$plugin.convert",
                'subjectType' => 'schema',
                'subjectID' => 0,
                'subjectLabel' => $label,
                'outcome' => $partial || $report['missed'] ? Audit::PARTIAL : Audit::ALLOWED,
                'affectedCount' => $report['count'],
                'renderable' => 1,
                'text' => $text
            ]
        );
        if (false === $stored) {
            self::_log($plugin, $log);
            return [];
        }
        return $log;
    }
    /**
     * Writes the report to the PHP error log.
     *
     * @param string   $plugin the plugin
     * @param string[] $lines  the lines
     *
     * @return void
     */
    private static function _log(string $plugin, array $lines): void
    {
        foreach ($lines as $line) {
            error_log("FOG $plugin conversion: $line");
        }
    }
}
