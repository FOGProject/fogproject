<?php
/**
 * An image of a hardware model (#3584).
 *
 * PHP version 7.4+
 *
 * @category HardwareModelImageAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Auth\Authorization;
use FOG\Base\FOGController;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;

/**
 * An image of a hardware model (#3584).
 *
 * The boot menu deploys these images, with no login, to any unregistered or
 * pending machine that reports the model.
 *
 * @category HardwareModelImageAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HardwareModelImageAssociation extends FOGController
{
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'hardwareModelImageAssoc';
    /**
     * The fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'hmiaID',
        'modelID' => 'hmiaModelID',
        'imageID' => 'hmiaImageID'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'modelID',
        'imageID'
    ];
    /**
     * Refuses a change to the images of a model.
     *
     * The images of a model deploy to any machine that reports the model, and
     * a model is not site-scoped. So a change needs image.edit and
     * hardwaremodel.edit, and a caller bounded to sites is refused. Every
     * write path calls this: the REST create, edit and delete, the mass
     * delete, and the page subs of the hardware model Images tab.
     *
     * @throws \Exception code 403 when the caller may not change the images
     *
     * @return void
     */
    public static function assertChangeable()
    {
        Authorization::assertPermission('image.edit');
        Authorization::assertPermission('hardwaremodel.edit');
        if (null !== Authorization::scopedObjectIDs('host')) {
            throw new \Exception(
                _(
                    'The images of a hardware model deploy to every machine '
                    . 'of the model, in every site. You cannot change them. '
                    . 'Ask an administrator.'
                ),
                HTTPResponseCodes::HTTP_FORBIDDEN
            );
        }
    }
    /**
     * Refuses a write that widens which machines match some models (a rule,
     * a manufacturer alias or a manufacturer rename), when those models hold
     * images or bundles.
     * The write reaches new machines with them, so it needs the same check as
     * changing them.
     *
     * @param array $modelIDs the models the write makes match more
     *
     * @throws \Exception code 403 when the caller may not change what they hold
     *
     * @return void
     */
    public static function assertMatchWidenable(array $modelIDs)
    {
        $modelIDs = array_values(
            array_unique(
                array_filter(array_map('intval', $modelIDs), function ($id) {
                    return $id > 0;
                })
            )
        );
        if (!$modelIDs) {
            return;
        }
        foreach (
            [
                'hardwaremodelimageassociation' => self::class,
                'hardwaremodelbundleassociation' => HardwareModelBundleAssociation::class
            ] as $classname => $holder
        ) {
            $held = Route::getIds(
                $classname,
                ['modelID' => $modelIDs],
                'id',
                'AND',
                'id'
            );
            if (count((array)$held) > 0) {
                $holder::assertChangeable();
            }
        }
    }
    /**
     * Refuses deleting hardware models that hold images, for a caller bounded
     * to sites. The delete removes the images from the model, so it is a
     * change to them.
     *
     * @param array $modelIDs the models about to be deleted
     *
     * @throws \Exception code 403 for a bounded caller and a model with images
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
        if (count(
            (array)Route::getIds(
                'hardwaremodelimageassociation',
                ['modelID' => $modelIDs],
                'id',
                'AND',
                'id'
            )
        ) > 0) {
            self::assertChangeable();
        }
    }
    /**
     * Refuses an id that is not a whole number. An empty value is "no
     * reference" and passes.
     *
     * @param array $ids the raw ids
     *
     * @throws \Exception code 400 for a value that is not a whole number
     *
     * @return void
     */
    public static function assertWholeIds(array $ids)
    {
        HardwareModelBundleAssociation::assertWholeIds($ids);
    }
    /**
     * Whether the caller may change the images of a model. The page uses it,
     * so the form it shows and the write it allows cannot disagree.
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
}
