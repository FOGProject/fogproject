<?php
/**
 * A hardware model's bundle grant (#3178).
 *
 * PHP version 7.4+
 *
 * @category HardwareModelBundleAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Auth\Authorization;
use FOG\Base\FOGController;
use FOG\Router\HTTPResponseCodes;

/**
 * A hardware model's bundle grant (#3178).
 *
 * A grant reaches the hosts of the model. osID narrows it to the hosts whose
 * image has that OS; NULL is every host of the model.
 *
 * @category HardwareModelBundleAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HardwareModelBundleAssociation extends FOGController
{
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'hardwareModelBundleAssoc';
    /**
     * The fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'hmbaID',
        'modelID' => 'hmbaModelID',
        'bundleID' => 'hmbaBundleID',
        'osID' => 'hmbaOSID'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'modelID',
        'bundleID'
    ];
    /**
     * Stores the grant. An empty or zero osID is stored as NULL (any OS).
     *
     * @return bool|object
     */
    public function save()
    {
        $osID = $this->get('osID');
        if (null === $osID
            || '' === $osID
            || (is_numeric($osID) && 0 === (int)$osID)
        ) {
            $this->set('osID', null);
        }
        return parent::save();
    }
    /**
     * Refuses a change to a model grant (#3178).
     *
     * A model grant reaches every host of the model, and a model is not
     * site-scoped. So a change needs bundle.edit and hardwaremodel.edit, and a
     * caller bounded to sites is refused. Every write path calls this: the
     * REST create, edit and delete, the mass delete, and the three page subs
     * of the hardware model Bundles tab.
     *
     * @throws \Exception code 403 when the caller may not change a grant
     *
     * @return void
     */
    public static function assertChangeable()
    {
        Authorization::assertPermission('bundle.edit');
        Authorization::assertPermission('hardwaremodel.edit');
        if (null !== Authorization::scopedObjectIDs('host')) {
            throw new \Exception(
                _(
                    'A hardware model grants a bundle to every host of the '
                    . 'model, in every site. You cannot change what a '
                    . 'hardware model grants. Ask an administrator.'
                ),
                HTTPResponseCodes::HTTP_FORBIDDEN
            );
        }
    }
    /**
     * Refuses deleting hardware models that hold grants, for a caller bounded
     * to sites (#3178). The delete removes the grants, which reach every
     * host of the model in every site, so it is a change to them.
     *
     * @param array $modelIDs the models about to be deleted
     *
     * @throws \Exception code 403 for a bounded caller and a model with grants
     *
     * @return void
     */
    public static function assertModelsDeletable(array $modelIDs)
    {
        $modelIDs = array_values(
            array_filter(array_map('intval', $modelIDs), function ($id) {
                return $id > 0;
            })
        );
        if (count($modelIDs) < 1
            || null === Authorization::scopedObjectIDs('host')
        ) {
            return;
        }
        $grants = (array)\FOG\Router\Route::getIds(
            'hardwaremodelbundleassociation',
            ['modelID' => $modelIDs],
            'id',
            'AND',
            'id'
        );
        if (count($grants) > 0) {
            self::assertChangeable();
        }
    }
    /**
     * Refuses an id that is not a whole number. Unlike
     * Bundle::assertWholeIds(), it applies to every caller. An empty value is
     * "no reference" and passes.
     *
     * @param array $ids the raw ids
     *
     * @throws \Exception code 400 for a value that is not a whole number
     *
     * @return void
     */
    public static function assertWholeIds(array $ids)
    {
        foreach ($ids as $id) {
            if (null === $id || '' === $id) {
                continue;
            }
            if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                throw new \Exception(
                    _('A referenced id must be a whole number.'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
        }
    }
    /**
     * Whether the caller may change a model grant. The page uses it, so the
     * form it shows and the write it allows cannot disagree.
     *
     * @return bool
     */
    public static function canChange()
    {
        try {
            self::assertChangeable();
        } catch (\Exception $e) {
            return false;
        }
        return true;
    }
    /**
     * Whether any grant names the bundle.
     *
     * @param int $bundleID the bundle
     *
     * @return bool
     */
    public static function bundleHasGrants($bundleID)
    {
        return count(self::grantIDsFor('bundleID', (int)$bundleID)) > 0;
    }
    /**
     * Whether any grant names the model.
     *
     * @param int $modelID the model
     *
     * @return bool
     */
    public static function modelHasGrants($modelID)
    {
        return count(self::grantIDsFor('modelID', (int)$modelID)) > 0;
    }
    /**
     * The ids of the grants that name one model or one bundle.
     *
     * @param string $field   modelID or bundleID
     * @param int    $valueID the id
     *
     * @return array
     */
    protected static function grantIDsFor($field, $valueID)
    {
        if ($valueID < 1) {
            return [];
        }
        return (array)\FOG\Router\Route::getIds(
            'hardwaremodelbundleassociation',
            [$field => $valueID],
            'id',
            'AND',
            'id'
        );
    }
}
