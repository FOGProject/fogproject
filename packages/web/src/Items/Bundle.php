<?php
/**
 * A bundle: a named list of software entries, snapins and printers that a
 * group or a host grants as one unit (#2707).
 *
 * PHP version 7.4+
 *
 * @category Bundle
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Router\Route;

/**
 * A bundle: a named list of software entries, snapins and printers that a
 * group or a host grants as one unit (#2707).
 *
 * @category Bundle
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Bundle extends FOGController
{
    /**
     * The bundles table.
     *
     * @var string
     */
    protected $databaseTable = 'bundles';
    /**
     * The fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'bID',
        'name' => 'bName',
        'description' => 'bDescription',
        'createdBy' => 'bCreatedBy',
        'createdTime' => 'bCreatedTime'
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
     * Removes the bundle and everything that hangs off it.
     *
     * @param string $key the key to match on
     *
     * @return object
     */
    public function destroy($key = 'id')
    {
        // Funnel cleanup through the single cascade authority: the bundle
        // case in Route::deletemass removes the items and both kinds of
        // grant, and deletemass also deletes the bundle row. The trailing
        // parent::destroy() is a harmless no-op that keeps the history.
        Route::deletemass('bundle', ['id' => $this->get('id')]);
        return parent::destroy($key);
    }
}
