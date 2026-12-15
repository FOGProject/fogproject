<?php
/**
 * Gives a host the hardware model its inventory strings match (#2651).
 *
 * PHP version 7.4+
 *
 * @category HardwareModelAssignment
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

use FOG\Audit\Audit;
use FOG\Base\FOGBase;

/**
 * Gives a host the hardware model its inventory strings match (ADR 0056 D6,
 * D7).
 *
 * Inventory calls forHost() after it saved a host's inventory: the FOS post
 * (service/inventory.php) and the agent (InventoryFacts). The write is one
 * guarded UPDATE that never touches a host a person chose a model for
 * (hostHardwareModelManual = 1). A failure here is logged and never reaches
 * the caller, so a broken catalog cannot fail an inventory post.
 *
 * @category HardwareModelAssignment
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class HardwareModelAssignment extends FOGBase
{
    /**
     * The answers of forHost().
     *
     * @var string
     */
    const CHANGED = 'changed';
    const UNCHANGED = 'unchanged';
    const AMBIGUOUS = 'ambiguous';
    const SKIPPED = 'skipped';

    /**
     * Loads the catalog the matcher reads: the manufacturers with their
     * aliases, the rules, and the model names.
     *
     * One read of each table.
     *
     * @return array manufacturers, rules, models (id => name)
     */
    public static function catalog(): array
    {
        $catalog = ['manufacturers' => [], 'rules' => [], 'models' => []];
        $rows = self::$DB->link()->query(
            'SELECT `hwfID`, `hwfName` FROM `hardwareManufacturers`'
        )->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $catalog['manufacturers'][(int)$row['hwfID']] = [
                'name' => (string)$row['hwfName'],
                'aliases' => [],
            ];
        }
        $rows = self::$DB->link()->query(
            'SELECT `hwaManufacturerID`, `hwaAlias` '
            . 'FROM `hardwareManufacturerAliases`'
        )->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $id = (int)$row['hwaManufacturerID'];
            if (isset($catalog['manufacturers'][$id])) {
                $catalog['manufacturers'][$id]['aliases'][] = (string)$row['hwaAlias'];
            }
        }
        $rows = self::$DB->link()->query(
            'SELECT `hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, '
            . '`hwrPattern` FROM `hardwareModelRules`'
        )->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $catalog['rules'][] = [
                'model' => (int)$row['hwrModelID'],
                'manufacturer' => (int)$row['hwrManufacturerID'],
                'source' => (string)$row['hwrSource'],
                'mode' => (string)$row['hwrMode'],
                'pattern' => (string)$row['hwrPattern'],
            ];
        }
        $rows = self::$DB->link()->query(
            'SELECT `hwmID`, `hwmName` FROM `hardwareModels`'
        )->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $catalog['models'][(int)$row['hwmID']] = (string)$row['hwmName'];
        }
        // A rule whose model is gone never matches. The foreign key removes
        // it with the model, but a server where the reconciler could not add
        // that key keeps it, and a match would write a dead model id.
        $catalog['rules'] = array_values(array_filter(
            $catalog['rules'],
            static function (array $rule) use ($catalog) {
                return isset($catalog['models'][$rule['model']]);
            }
        ));
        return $catalog;
    }

    /**
     * Sets the model of one host from the inventory strings it just reported.
     *
     * Nothing changes when the four strings are all blank (an empty read
     * says nothing about the machine), when the catalog holds no rule, or
     * when a person chose the model of the host. A machine that matches no
     * model, or two, is given no model. The write is one UPDATE that names
     * the Manual flag in its WHERE, so a choice a person makes between the
     * read and the write wins. One audit row (host.hardwaremodel) is written
     * when the model changed, and none otherwise.
     *
     * Never throws.
     *
     * @param int    $hostID the host that was saved
     * @param array  $fields the inventory strings: sysman, sysproduct,
     *                       sysversion and mbproductname
     * @param string $source the Audit auth source of the caller
     *
     * @return string CHANGED, UNCHANGED, AMBIGUOUS or SKIPPED
     */
    public static function forHost(
        int $hostID,
        array $fields,
        string $source
    ): string {
        try {
            if ($hostID < 1) {
                return self::SKIPPED;
            }
            $sources = [];
            foreach (HardwareModelMatcher::SOURCES as $name) {
                $sources[$name] = (string)($fields[$name] ?? '');
            }
            $catalog = self::catalog();
            if (!count($catalog['rules'])) {
                return self::SKIPPED;
            }
            $found = HardwareModelMatcher::match(
                (string)($fields['sysman'] ?? ''),
                $sources,
                $catalog
            );
            // An empty read says nothing about the machine.
            if (HardwareModelMatcher::BLANK === $found['reason']) {
                return self::SKIPPED;
            }
            $q = self::$DB->link()->prepare(
                'SELECT `hostName`, `hostHardwareModelID`, '
                . '`hostHardwareModelManual` FROM `hosts` WHERE `hostID` = ?'
            );
            $q->execute([$hostID]);
            $host = $q->fetch(\PDO::FETCH_ASSOC);
            $q->closeCursor();
            if (!is_array($host) || 1 === (int)$host['hostHardwareModelManual']) {
                return self::SKIPPED;
            }
            $new = $found['modelID'];
            $q = self::$DB->link()->prepare(
                'UPDATE `hosts` SET `hostHardwareModelID` = ? '
                . 'WHERE `hostID` = ? AND `hostHardwareModelManual` = 0 '
                . 'AND NOT (`hostHardwareModelID` <=> ?)'
            );
            $q->execute([$new, $hostID, $new]);
            $changed = 1 === $q->rowCount();
            $q->closeCursor();
            if ($changed) {
                $old = null === $host['hostHardwareModelID']
                    ? null
                    : (int)$host['hostHardwareModelID'];
                $names = (array)($catalog['models'] ?? []);
                Audit::recordAside(
                    [
                        'type' => 'host.hardwaremodel',
                        'subjectType' => 'host',
                        'subjectID' => $hostID,
                        'subjectLabel' => (string)$host['hostName'],
                        'renderable' => 1,
                        'authSource' => $source,
                        'text' => substr(
                            sprintf(
                                'hardware model: %s -> %s (%s)',
                                null === $old ? 'none' : (string)($names[$old] ?? $old),
                                null === $new ? 'none' : (string)($names[$new] ?? $new),
                                $found['reason']
                            ),
                            0,
                            Audit::MAX_DETAIL
                        ),
                    ]
                );
                return self::CHANGED;
            }
            return HardwareModelMatcher::AMBIGUOUS === $found['reason']
                ? self::AMBIGUOUS
                : self::UNCHANGED;
        } catch (\Throwable $e) {
            self::error(
                'Hardware model assignment failed for host '
                . $hostID . ': ' . $e->getMessage()
            );
            return self::SKIPPED;
        }
    }
}
