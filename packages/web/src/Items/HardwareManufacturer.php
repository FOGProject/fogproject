<?php
/**
 * A hardware manufacturer (#2651).
 *
 * PHP version 7.4+
 *
 * @category HardwareManufacturer
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Router\HTTPResponseCodes;
use FOG\Util\HardwareModelMatcher;

/**
 * A hardware manufacturer (ADR 0056 D1, D3).
 *
 * The name is what the SMBIOS sysman string reports, such as "Dell Inc.". An
 * alias holds another spelling. Every rule names one manufacturer, so the
 * manufacturer of a machine decides which rules apply to it.
 *
 * @category HardwareManufacturer
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HardwareManufacturer extends FOGController
{
    /**
     * The manufacturers table.
     *
     * @var string
     */
    protected $databaseTable = 'hardwareManufacturers';
    /**
     * The table fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'hwfID',
        'name' => 'hwfName',
        'createdTime' => 'hwfCreatedTime',
        'createdBy' => 'hwfCreatedBy'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'name'
    ];
    /**
     * Refuses a name the matcher cannot use.
     *
     * Here and not only on a page, because the REST API sets fields
     * directly. A name is refused when it is empty after normalizing, longer
     * than the column, or the same as the normalized name of another
     * manufacturer or the alias of any manufacturer: the matcher would
     * resolve the sysman string to whichever it met first.
     *
     * @throws \InvalidArgumentException with code 400
     *
     * @return void
     */
    private function _assertUsable()
    {
        $name = trim((string)$this->get('name'));
        $normal = HardwareModelMatcher::normalize($name);
        // A name that is empty after normalizing is empty; the length is
        // that of the stored name.
        $refusal = HardwareModelMatcher::nameRefusal(
            '' === $normal ? '' : $name,
            _('The name is empty.'),
            _('The name is longer than 250 characters.')
        );
        if (null === $refusal) {
            $ownID = (int)$this->get('id');
            $q = self::$DB->link()->prepare(
                'SELECT `hwfName` AS `n`, `hwfID` AS `id` '
                . 'FROM `hardwareManufacturers` WHERE `hwfID` <> ?'
            );
            $q->execute([$ownID]);
            $others = $q->fetchAll(\PDO::FETCH_ASSOC);
            $q->closeCursor();
            // A name that differs only in case is left to the unique key,
            // which answers with a DuplicateKey (409) like every other class.
            foreach ($others as $row) {
                $raw = trim((string)$row['n']);
                if (HardwareModelMatcher::normalize($raw) === $normal
                    && 0 !== strcasecmp($raw, $name)
                ) {
                    $refusal = _('Another manufacturer has this name.');
                }
            }
            $q = self::$DB->link()->prepare(
                'SELECT `hwaAlias` FROM `hardwareManufacturerAliases`'
            );
            $q->execute();
            $aliases = $q->fetchAll(\PDO::FETCH_COLUMN);
            $q->closeCursor();
            if (in_array($normal, array_map('strval', $aliases), true)) {
                $refusal = _('An alias already uses this name.');
            }
        }
        if (null !== $refusal) {
            throw new \InvalidArgumentException(
                $refusal,
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        if ($name !== (string)$this->get('name')) {
            $this->set('name', $name);
        }
    }
    /**
     * Refuses a rename that the caller may not make (#3584). The new name
     * makes the rules of the manufacturer match other machines, as an alias
     * does. A new manufacturer has no rule, and a name that normalizes to the
     * same value matches the same machines, so both pass.
     *
     * @param mixed $id   the manufacturer id, 0 for a new one
     * @param mixed $name the name as sent
     *
     * @throws \Exception code 403 for a caller who may not
     *
     * @return void
     */
    public static function assertRenamable($id, $name)
    {
        if ((int)$id < 1) {
            return;
        }
        $stored = (string)(new self((int)$id))->get('name');
        if (HardwareModelMatcher::normalize($stored)
            !== HardwareModelMatcher::normalize((string)$name)
        ) {
            HardwareManufacturerAlias::assertWritable((int)$id);
        }
    }
    /**
     * Stores the manufacturer.
     *
     * @return bool|object
     */
    public function save()
    {
        $this->_assertUsable();
        return parent::save();
    }
    /**
     * Refuses a delete that rules still name.
     *
     * A rule names its manufacturer with a RESTRICT key. The answer here is
     * a 409 that names the count, where the database would answer with a
     * foreign key error. Route::deletemass() calls this, and the REST delete
     * and the model destroy() both reach it (#3158), so both hold the same
     * rule.
     *
     * @param int[] $ids the manufacturers being deleted
     *
     * @throws \InvalidArgumentException with code 409
     *
     * @return void
     */
    public static function assertNoRulesLeft(array $ids)
    {
        $ids = HardwareModelMatcher::positiveIDs($ids);
        if (!count($ids)) {
            return;
        }
        $q = self::$DB->link()->prepare(
            'SELECT COUNT(*) FROM `hardwareModelRules` WHERE `hwrManufacturerID` IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ')'
        );
        $q->execute($ids);
        $count = (int)$q->fetchColumn();
        $q->closeCursor();
        if ($count > 0) {
            throw new \InvalidArgumentException(
                sprintf(
                    _(
                        '%d rule(s) still name this manufacturer. Delete '
                        . 'or move them first.'
                    ),
                    $count
                ),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
    }
    /**
     * Removes the aliases whose manufacturer is gone.
     *
     * The hwaManufacturerID foreign key (ON DELETE CASCADE) removes them in
     * the same statement as the manufacturer. A server where the reconciler
     * could not add that key keeps them; this sweep removes them once the
     * delete has landed. With the key it finds nothing.
     *
     * @param array $manufacturerIDs the manufacturers the delete removed
     *
     * @return void
     */
    public static function dropOrphanAliases(array $manufacturerIDs)
    {
        // Only the deleted manufacturers' aliases, by the indexed column: an
        // unbounded sweep locks every alias row inside the delete
        // transaction, and a change to another manufacturer's alias then
        // fails the delete with 1020 on MariaDB 11.8 (#3327).
        $manufacturerIDs = HardwareModelMatcher::positiveIDs($manufacturerIDs);
        if (!count($manufacturerIDs)) {
            return;
        }
        $q = self::$DB->link()->prepare(
            'DELETE `a` FROM `hardwareManufacturerAliases` `a` '
            . 'LEFT JOIN `hardwareManufacturers` `f` ON `f`.`hwfID` = `a`.`hwaManufacturerID` '
            . 'WHERE `a`.`hwaManufacturerID` IN ('
            . implode(',', array_fill(0, count($manufacturerIDs), '?'))
            . ') AND `f`.`hwfID` IS NULL'
        );
        $q->execute($manufacturerIDs);
        $q->closeCursor();
    }
}
