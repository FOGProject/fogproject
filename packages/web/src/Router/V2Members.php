<?php
/**
 * Writes the member lists of a v2 object through the join rows of v1.
 *
 * PHP version 7.4+
 *
 * @category V2Members
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\Snapin;

/**
 * The writes of related ids that the edit service does not do as v2 needs
 * (ADR 0050).
 *
 * The main part is the lists V2Entity::RELATIONS marks `rows`: the users and
 * roles of a user group, and the users of a role. A membership there gives permissions. So an added id is a create of the join
 * row and a removed one is a delete of it, with the permission, the scope and
 * the audit row that the v1 route of the join table has.
 *
 * @category V2Members
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class V2Members extends FOGBase
{
    /**
     * Takes the member lists out of a checked body.
     *
     * The edit services of v1 refuse these keys, or write them with the
     * permission of the parent only.
     *
     * @param string $class The lowercased class.
     * @param object $body  What V2Entity::body() answered. Changed.
     *
     * @return array v2 name => the ids the client sent
     */
    public static function take($class, $body)
    {
        $lists = [];
        foreach (V2Entity::relations($class) as $name => $relation) {
            if (!empty($relation['rows']) && isset($body->{$relation['body']})) {
                $lists[$name] = array_values(array_unique($body->{$relation['body']}));
                unset($body->{$relation['body']});
            }
        }

        return $lists;
    }
    /**
     * Refuses with 403 when the caller may not make one of the changes.
     *
     * Runs before the first write, because a 403 ends the request.
     *
     * @param string $class The lowercased class.
     * @param int    $id    The id, or 0 for an object that is not made yet.
     * @param array  $lists What take() answered.
     *
     * @return void
     */
    public static function authorize($class, $id, array $lists)
    {
        foreach (self::_changes($class, $id, $lists) as $change) {
            foreach (['create' => $change['add'], 'delete' => $change['remove']] as $route => $ids) {
                if (count($ids)) {
                    Authorization::requireApiPermission(
                        Authorization::resolveApiPermission($route, $change['class']),
                        $change['class'],
                        0,
                        $route
                    );
                }
            }
        }
    }
    /**
     * Adds the members the caller may not see to the lists the edit service
     * writes. That service replaces a list, so without them an edit removes
     * members its caller never knew about.
     *
     * @param string $class The lowercased class.
     * @param int    $id    The id.
     * @param object $edit  The body for the edit service.
     *
     * @return void
     */
    public static function keepHidden($class, $id, $edit)
    {
        foreach (V2Entity::relations($class) as $relation) {
            $key = $relation['body'];
            if (!isset($relation['node'], $edit->$key)) {
                continue;
            }
            $stored = array_map(
                'intval',
                (array)Route::getIds($relation['class'], [$relation['owner'] => [(int)$id]], $relation['value'])
            );
            $hidden = array_diff($stored, V2Scope::visibleIds($relation['node'], $stored));
            $edit->$key = array_values(array_unique(array_merge($edit->$key, $hidden)));
        }
    }
    /**
     * Whether a write makes one row the primary storage group or the default
     * printer, so keepOneFlag() has to run after it.
     *
     * @param string $class The lowercased class.
     * @param object $body  What V2Entity::body() answered.
     *
     * @return bool
     */
    public static function setsOneFlag($class, $body)
    {
        $flags = ['imageassociation' => 'primary', 'snapingroupassociation' => 'primary', 'printerassociation' => 'isDefault'];

        return isset($flags[$class]) && !empty($body->{$flags[$class]});
    }
    /**
     * Clears the flag of the other rows of the parent. The parent has one
     * primary storage group and one default printer, and the edit service
     * writes only the named row.
     *
     * Call it in the transaction of the edit, when setsOneFlag() says so. A
     * statement the database refuses throws there, and
     * Host::updateDefault() relies on that: it does not answer a failure.
     *
     * @param string $class The lowercased class.
     * @param object $row   The row as it was read.
     *
     * @throws \PDOException when a row could not be written: a 500, as for any
     *                       statement the database refuses
     *
     * @return void
     */
    public static function keepOneFlag($class, $row)
    {
        $written = true;
        switch ($class) {
            case 'imageassociation':
                $written = Image::setPrimaryGroup($row->get('storagegroupID'), $row->get('imageID'));
                break;
            case 'snapingroupassociation':
                $written = Snapin::setPrimaryGroup($row->get('storagegroupID'), $row->get('snapinID'));
                break;
            case 'printerassociation':
                (new Host($row->get('hostID')))->updateDefault($row->get('printerID'));
                break;
        }
        if (!$written) {
            throw new \PDOException(sprintf('The primary storage group of %s %d was not written.', $class, $row->get('id')));
        }
    }
    /**
     * Writes the changes. Call it in the transaction of the whole write.
     *
     * The new members go in first, so one administrator can replace another.
     *
     * @param string $class The lowercased class.
     * @param int    $id    The id.
     * @param array  $lists What take() answered.
     *
     * @return void
     */
    public static function write($class, $id, array $lists)
    {
        $changes = self::_changes($class, $id, $lists);
        foreach ($changes as $change) {
            foreach ($change['add'] as $member) {
                RouteRequest::useBody((object)[$change['owner'] => (int)$id, $change['value'] => $member]);
                RouteEntityWrite::create($change['class']);
            }
        }
        RouteRequest::useBody(new \stdClass());
        foreach ($changes as $change) {
            if (!count($change['remove'])) {
                continue;
            }
            // Asked once, of all of them. The v1 delete then asks it for each row.
            Authorization::assertAdminRemainsAfterDelete($change['class'], $change['remove']);
            foreach ($change['remove'] as $row) {
                RouteEntityDelete::delete($change['class'], $row, false);
            }
        }
    }
    /**
     * What each list changes: the ids to add and the join rows to remove.
     *
     * A member the caller may not see is in neither, so a write keeps it.
     *
     * @param string $class The lowercased class.
     * @param int    $id    The id, or 0.
     * @param array  $lists What take() answered.
     *
     * @return array
     */
    private static function _changes($class, $id, array $lists)
    {
        $out = [];
        foreach ($lists as $name => $wanted) {
            $relation = V2Entity::relations($class)[$name];
            $stored = [];
            if ($id > 0) {
                $stored = array_column(
                    Route::getIds(
                        $relation['class'],
                        [$relation['owner'] => [(int)$id]],
                        ['id', $relation['value']],
                        'AND',
                        'id'
                    ),
                    $relation['value'],
                    'id'
                );
            }
            $stored = array_map('intval', $stored);
            $seen = V2Scope::visibleIds($relation['node'], $stored);
            $out[] = [
                'class' => $relation['class'],
                'owner' => $relation['owner'],
                'value' => $relation['value'],
                'add' => array_values(array_diff($wanted, $stored)),
                'remove' => array_keys(array_diff(array_intersect($stored, $seen), $wanted)),
            ];
        }

        return $out;
    }
}
