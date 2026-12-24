<?php
/**
 * A hardware model rule (#2651).
 *
 * PHP version 7.4+
 *
 * @category HardwareModelRule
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
 * A hardware model rule (ADR 0056 D3, D4): one literal pattern on one SMBIOS
 * source of one manufacturer names one model.
 *
 * The pattern is stored normalized (HardwareModelMatcher::normalize()), the
 * same form the matcher compares. A wildcard mode needs at least four
 * characters. The source and the mode are plain strings, not enums.
 *
 * @category HardwareModelRule
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HardwareModelRule extends FOGController
{
    /**
     * The rules table.
     *
     * @var string
     */
    protected $databaseTable = 'hardwareModelRules';
    /**
     * The table fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'hwrID',
        'modelID' => 'hwrModelID',
        'manufacturerID' => 'hwrManufacturerID',
        'source' => 'hwrSource',
        'mode' => 'hwrMode',
        'pattern' => 'hwrPattern'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'modelID',
        'manufacturerID',
        'source',
        'mode',
        'pattern'
    ];
    /**
     * Stores the rule, with the pattern normalized.
     *
     * @throws \InvalidArgumentException with code 400 for an unknown source
     *                                   or mode, an empty pattern, or a
     *                                   wildcard pattern under four
     *                                   characters
     *
     * @return bool|object
     */
    public function save()
    {
        $pattern = HardwareModelMatcher::normalize((string)$this->get('pattern'));
        $refusal = HardwareModelMatcher::ruleRefusal(
            (string)$this->get('source'),
            (string)$this->get('mode'),
            $pattern
        );
        if (null !== $refusal) {
            throw new \InvalidArgumentException(
                $refusal,
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        $this->set('pattern', $pattern);
        return parent::save();
    }
    /**
     * Refuses a create or edit of a rule that the caller may not make, because
     * its model holds images or bundles (#3584). The model is the one the
     * rule names after the write. Every page and REST write calls this.
     *
     * @param mixed $modelID        the model id as sent
     * @param mixed $manufacturerID the manufacturer id as sent
     *
     * @throws \Exception code 400 for an id that is not a whole number, 403
     *                    for a caller who may not
     *
     * @return void
     */
    public static function assertWritable($modelID, $manufacturerID)
    {
        // Whole numbers, so the model checked is the model stored.
        HardwareModelImageAssociation::assertWholeIds([$modelID, $manufacturerID]);
        HardwareModelImageAssociation::assertMatchWidenable([$modelID]);
    }
}
