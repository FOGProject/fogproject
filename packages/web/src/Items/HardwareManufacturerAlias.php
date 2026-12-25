<?php
/**
 * Another spelling of a hardware manufacturer's name (#2651).
 *
 * PHP version 7.4+
 *
 * @category HardwareManufacturerAlias
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Util\HardwareModelMatcher;

/**
 * Another spelling of a hardware manufacturer's name (ADR 0056 D3).
 *
 * The alias is stored in the normalized form, the one the matcher compares,
 * so the unique key refuses two spellings that match the same sysman string.
 *
 * @category HardwareManufacturerAlias
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HardwareManufacturerAlias extends FOGController
{
    /**
     * The aliases table.
     *
     * @var string
     */
    protected $databaseTable = 'hardwareManufacturerAliases';
    /**
     * The table fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'hwaID',
        'manufacturerID' => 'hwaManufacturerID',
        'alias' => 'hwaAlias'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'manufacturerID',
        'alias'
    ];
    /**
     * Normalizes and checks the alias.
     *
     * @throws \InvalidArgumentException with code 400
     *
     * @return void
     */
    private function _assertUsable()
    {
        $alias = HardwareModelMatcher::normalize((string)$this->get('alias'));
        $refusal = HardwareModelMatcher::nameRefusal(
            $alias,
            _('The alias is empty.'),
            _('The alias is longer than 250 characters.')
        );
        if (null === $refusal) {
            $q = self::$DB->link()->prepare(
                'SELECT `hwfName` FROM `hardwareManufacturers`'
            );
            $q->execute();
            $names = $q->fetchAll(\PDO::FETCH_COLUMN);
            $q->closeCursor();
            foreach ($names as $name) {
                if (HardwareModelMatcher::normalize((string)$name) === $alias) {
                    $refusal = _('A manufacturer already has this name.');
                }
            }
        }
        if (null !== $refusal) {
            throw new \InvalidArgumentException(
                $refusal,
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        $this->set('alias', $alias);
    }
    /**
     * Refuses a create or edit of an alias that the caller may not make
     * (#3584). The alias makes the rules of its manufacturer match more
     * machines, so each model with such a rule is checked. Every page and
     * REST write calls this.
     *
     * @param mixed $manufacturerID the manufacturer id as sent
     *
     * @throws \Exception code 400 for an id that is not a whole number, 403
     *                    for a caller who may not
     *
     * @return void
     */
    public static function assertWritable($manufacturerID)
    {
        HardwareModelImageAssociation::assertWholeIds([$manufacturerID]);
        if ((int)$manufacturerID < 1) {
            return;
        }
        HardwareModelImageAssociation::assertMatchWidenable(
            (array)Route::getIds(
                'hardwaremodelrule',
                ['manufacturerID' => (int)$manufacturerID],
                'modelID',
                'AND',
                'id'
            )
        );
    }
    /**
     * Stores the alias, normalized.
     *
     * @return bool|object
     */
    public function save()
    {
        $this->_assertUsable();
        return parent::save();
    }
}
