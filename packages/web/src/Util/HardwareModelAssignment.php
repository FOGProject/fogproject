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
    // A count of applyAll(), not an answer of forHost().
    const NOMATCH = 'nomatch';

    /**
     * Reads every row of one statement that takes no value.
     *
     * Through prepare(), the call every other reader of the handle makes.
     *
     * @param string $sql the SELECT
     *
     * @return array
     */
    private static function _all(string $sql): array
    {
        $q = self::$DB->link()->prepare($sql);
        $q->execute();
        $rows = $q->fetchAll(\PDO::FETCH_ASSOC);
        $q->closeCursor();
        return is_array($rows) ? $rows : [];
    }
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
        $rows = self::_all(
            'SELECT `hwfID`, `hwfName` FROM `hardwareManufacturers`'
        );
        foreach ($rows as $row) {
            $catalog['manufacturers'][(int)$row['hwfID']] = [
                'name' => (string)$row['hwfName'],
                'aliases' => [],
            ];
        }
        $rows = self::_all(
            'SELECT `hwaManufacturerID`, `hwaAlias` '
            . 'FROM `hardwareManufacturerAliases`'
        );
        foreach ($rows as $row) {
            $id = (int)$row['hwaManufacturerID'];
            if (isset($catalog['manufacturers'][$id])) {
                $catalog['manufacturers'][$id]['aliases'][] = (string)$row['hwaAlias'];
            }
        }
        $rows = self::_all(
            'SELECT `hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, '
            . '`hwrPattern` FROM `hardwareModelRules`'
        );
        foreach ($rows as $row) {
            $catalog['rules'][] = [
                'model' => (int)$row['hwrModelID'],
                // NULL is any manufacturer. A stray 0 stays 0 and matches
                // no machine.
                'manufacturer' => null === $row['hwrManufacturerID']
                    ? null
                    : (int)$row['hwrManufacturerID'],
                'source' => (string)$row['hwrSource'],
                'mode' => (string)$row['hwrMode'],
                'pattern' => (string)$row['hwrPattern'],
            ];
        }
        $rows = self::_all(
            'SELECT `hwmID`, `hwmName` FROM `hardwareModels`'
        );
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
     * Nothing changes when the catalog holds no rule, or when a person chose
     * the model of the host. A machine that matches no model, or two, is
     * given no model. When the manufacturer and the model strings are all
     * blank, the read says too little: a host that has a model keeps it,
     * whatever the rules of any manufacturer say, and a host with none gets
     * one only when they name exactly one. The write is one UPDATE that names
     * the Manual flag in its WHERE, so a choice a person makes between the
     * read and the write wins. One audit row (host.hardwaremodel) is written
     * when the model changed, and none otherwise.
     *
     * Never throws.
     *
     * @param int    $hostID the host that was saved
     * @param array  $fields the inventory strings: sysman and each of
     *                       HardwareModelMatcher::SOURCES
     * @param string $source the Audit auth source of the caller
     * @param array  $loaded a catalog applyAll() already read, so a run over
     *                       many hosts reads the tables once; empty reads it
     *
     * @return string CHANGED, UNCHANGED, AMBIGUOUS or SKIPPED
     */
    public static function forHost(
        int $hostID,
        array $fields,
        string $source,
        array $loaded = []
    ): string {
        try {
            if ($hostID < 1) {
                return self::SKIPPED;
            }
            $sources = [];
            foreach (HardwareModelMatcher::SOURCES as $name) {
                $sources[$name] = (string)($fields[$name] ?? '');
            }
            $catalog = count($loaded) ? $loaded : self::catalog();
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
            // On an empty read a serial number or an asset tag alone can give
            // a host its first model, and never changes the one it has.
            $empty = HardwareModelMatcher::isEmptyRead(
                (string)($fields['sysman'] ?? ''),
                $sources
            );
            $q = self::$DB->link()->prepare(
                'UPDATE `hosts` SET `hostHardwareModelID` = ? '
                . 'WHERE `hostID` = ? AND `hostHardwareModelManual` = 0 '
                . ($empty ? 'AND `hostHardwareModelID` IS NULL ' : '')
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
    /**
     * Runs the rules over every automatic host that has an inventory row.
     *
     * This is "Apply rules now" (ADR 0056 D7): editing a rule changes no
     * host, so an administrator runs this to bring the hosts in line. A host
     * a person chose a model for (hostHardwareModelManual = 1) is never read.
     * The catalog is read once and every host goes through forHost(), so the
     * guarded write, the audit row and the never-throws rule are the same as
     * for an inventory post. A host whose rules no longer match loses its
     * model, as it would at its next inventory.
     *
     * @param array|null $scopeHostIDs the host ids the caller may reach
     *                                 (Authorization::scopedObjectIDs()), or
     *                                 null for every host; an empty list
     *                                 reaches none
     * @param string     $source       the Audit auth source of the caller
     *
     * @return array the counts: changed, unchanged, nomatch, ambiguous
     */
    public static function applyAll(?array $scopeHostIDs, string $source): array
    {
        $counts = [
            self::CHANGED => 0,
            self::UNCHANGED => 0,
            self::NOMATCH => 0,
            self::AMBIGUOUS => 0
        ];
        if (null !== $scopeHostIDs && !count($scopeHostIDs)) {
            return $counts;
        }
        $allowed = null === $scopeHostIDs
            ? null
            : array_flip(array_map('intval', $scopeHostIDs));
        $catalog = self::catalog();
        $rows = self::_all(
            'SELECT `hostID`, `iSysman`, `iSysproduct`, `iSysversion`, '
            . '`iMbproductname`, `iSysserial`, `iCaseasset` '
            . 'FROM `hosts` INNER JOIN `inventory` '
            . 'ON `inventory`.`iHostID` = `hosts`.`hostID` '
            . 'WHERE `hosts`.`hostHardwareModelManual` = 0'
        );
        $seen = [];
        foreach ($rows as $row) {
            $hostID = (int)$row['hostID'];
            if (isset($seen[$hostID])
                || (null !== $allowed && !isset($allowed[$hostID]))
            ) {
                continue;
            }
            $seen[$hostID] = true;
            $fields = [
                'sysman' => (string)$row['iSysman'],
                'sysproduct' => (string)$row['iSysproduct'],
                'sysversion' => (string)$row['iSysversion'],
                'mbproductname' => (string)$row['iMbproductname'],
                'sysserial' => (string)$row['iSysserial'],
                'caseasset' => (string)$row['iCaseasset']
            ];
            // forHost() answers UNCHANGED for a host that matched its own
            // model and for one that matched none; the match tells them apart.
            $found = HardwareModelMatcher::match(
                $fields['sysman'],
                $fields,
                $catalog
            );
            $answer = self::forHost($hostID, $fields, $source, $catalog);
            if (self::CHANGED === $answer) {
                ++$counts[self::CHANGED];
            } elseif (self::AMBIGUOUS === $answer) {
                ++$counts[self::AMBIGUOUS];
            } elseif (null === $found['modelID']) {
                ++$counts[self::NOMATCH];
            } else {
                ++$counts[self::UNCHANGED];
            }
        }
        return $counts;
    }
}
