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
use FOG\Exception\DuplicateKey;
use FOG\Router\HTTPResponseCodes;
use FOG\Util\HardwareModelMatcher;

/**
 * A hardware model rule (ADR 0056 D3, D4): one literal pattern on one SMBIOS
 * source of one manufacturer names one model. A NULL manufacturer is any
 * manufacturer (#3584).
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
     * The required fields. The manufacturer is not here, because isValid()
     * reads this list and a stored rule may have none. save() and
     * RouteFieldPolicy::EXPLICIT_NONE make a create name it.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'modelID',
        'source',
        'mode',
        'pattern'
    ];
    /**
     * Stores the rule, with the pattern normalized.
     *
     * @throws \InvalidArgumentException with code 400 for an unknown source
     *                                   or mode, an empty pattern, a
     *                                   wildcard pattern under four
     *                                   characters, or a manufacturer that
     *                                   is missing or is no id
     * @throws DuplicateKey              for a second rule of any manufacturer
     *                                   with this source, mode and pattern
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
        $this->_settleManufacturer();
        // UNIQUE lets NULL repeat, so the key hwrRule does not stop a second
        // rule of any manufacturer. This gives the answer that key gives.
        if ('' === (string)$this->get('manufacturerID')
            && self::anyRuleExists(
                (string)$this->get('source'),
                (string)$this->get('mode'),
                $pattern,
                (int)$this->get('id')
            )
        ) {
            throw new DuplicateKey(
                $this->databaseTable,
                'hwrRule',
                ['hwrManufacturerID', 'hwrSource', 'hwrMode', 'hwrPattern'],
                ['manufacturerID', 'source', 'mode', 'pattern']
            );
        }
        return parent::save();
    }
    /**
     * Turns 0 into NULL (any manufacturer) and refuses a value that is no id.
     *
     * Any manufacturer must be asked for: 0 or null. A missing or an empty
     * value is refused, and so is a value the save would otherwise store as
     * NULL because it is no id. A stored rule whose manufacturer nobody set
     * keeps it.
     *
     * @throws \InvalidArgumentException with code 400
     *
     * @return void
     */
    private function _settleManufacturer()
    {
        if ($this->wasFound() && !isset($this->dirty['manufacturerID'])) {
            return;
        }
        $value = array_key_exists('manufacturerID', $this->data)
            ? $this->data['manufacturerID']
            : '';
        if (null === $value || 0 === $value || '0' === $value) {
            $this->set('manufacturerID', null);
            return;
        }
        if (is_bool($value)
            || false === filter_var(
                $value,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            )
        ) {
            throw new \InvalidArgumentException(
                _('Choose a manufacturer, or 0 for any manufacturer.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
    }
    /**
     * Whether another rule of any manufacturer has this source, mode and
     * pattern.
     *
     * @param string $source  the source
     * @param string $mode    the mode
     * @param string $pattern the normalized pattern
     * @param int    $notID   the rule being saved, 0 for a new one
     *
     * @return bool
     */
    public static function anyRuleExists(
        string $source,
        string $mode,
        string $pattern,
        int $notID = 0
    ): bool {
        $q = self::$DB->link()->prepare(
            'SELECT COUNT(*) FROM `hardwareModelRules` '
            . 'WHERE `hwrManufacturerID` IS NULL AND `hwrSource` = ? '
            . 'AND `hwrMode` = ? AND `hwrPattern` = ? AND `hwrID` <> ?'
        );
        $q->execute([$source, $mode, $pattern, $notID]);
        $found = (int)$q->fetchColumn() > 0;
        $q->closeCursor();
        return $found;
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
