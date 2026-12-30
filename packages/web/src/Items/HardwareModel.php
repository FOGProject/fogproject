<?php
/**
 * A hardware model (#2651).
 *
 * PHP version 7.4+
 *
 * @category HardwareModel
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Router\HTTPResponseCodes;
use FOG\Util\FirmwareApproval;
use FOG\Util\HardwareModelMatcher;
use FOG\Webhook\EntityEvents;

/**
 * A hardware model (ADR 0056 D1): a name an administrator gives to a kind of
 * machine. Rules say which SMBIOS strings belong to it. A host holds at most
 * one model (hosts.hostHardwareModelID).
 *
 * @category HardwareModel
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HardwareModel extends FOGController
{
    /**
     * The models table.
     *
     * @var string
     */
    protected $databaseTable = 'hardwareModels';
    /**
     * The table fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'hwmID',
        'name' => 'hwmName',
        'description' => 'hwmDescription',
        'createdTime' => 'hwmCreatedTime',
        'createdBy' => 'hwmCreatedBy',
        'firmwarePolicy' => 'hwmFirmwarePolicy',
        'shutdown' => 'hwmShutdown',
        'ipxeDriver' => 'hwmIpxeDriver'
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
     * Stores the model.
     *
     * The name is trimmed and must not be empty or longer than the column,
     * so a REST call gets a 400 and not a database error.
     *
     * @throws \InvalidArgumentException with code 400
     *
     * @return bool|object
     */
    public function save()
    {
        $name = trim((string)$this->get('name'));
        $refusal = HardwareModelMatcher::nameRefusal(
            $name,
            _('The name is empty.'),
            _('The name is longer than 250 characters.')
        );
        if (null !== $refusal) {
            throw new \InvalidArgumentException(
                $refusal,
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        if ($name !== (string)$this->get('name')) {
            $this->set('name', $name);
        }
        // The firmware policy (ADR 0057): an exact match of one of the
        // values, '' included. A stored value is never guessed from a near
        // miss, so a REST call with a bad one gets a 400.
        $policy = $this->get('firmwarePolicy');
        if (null === $policy) {
            $policy = '';
            $this->set('firmwarePolicy', $policy);
        }
        if (!is_string($policy)
            || !in_array($policy, FirmwareApproval::POLICIES, true)
        ) {
            throw new \InvalidArgumentException(
                _('The firmware policy must be empty, off, required or none.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        // Shut down after deploy (#3584): on or off, and off when not set.
        // Another value would be stored as a number that nobody typed.
        $shutdown = $this->get('shutdown');
        if (!in_array($shutdown, [null, '', false, true, 0, 1, '0', '1'], true)) {
            throw new \InvalidArgumentException(
                _('Shut down after deploy must be 0 or 1.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        $this->set('shutdown', (int)(bool)$shutdown);
        // Use the network driver of iPXE (#4477): the same rule.
        $ipxeDriver = $this->get('ipxeDriver');
        if (!in_array($ipxeDriver, [null, '', false, true, 0, 1, '0', '1'], true)) {
            throw new \InvalidArgumentException(
                _('Use the network driver of iPXE must be 0 or 1.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        $this->set('ipxeDriver', (int)(bool)$ipxeDriver);
        return parent::save();
    }
    /**
     * Returns the ids of the hosts a person pinned to these models.
     *
     * Read before the delete, because the foreign key on
     * hosts.hostHardwareModelID clears the id when the model goes, and the
     * hosts can no longer be found by it.
     *
     * @param int[] $ids the models being deleted
     *
     * @return int[] the host ids
     */
    public static function pinnedHostIDs(array $ids): array
    {
        return self::_hostsOfModels($ids, '`hostHardwareModelManual` = 1 AND ');
    }
    /**
     * Returns the ids of every host that holds one of these models.
     *
     * Read before the delete, as pinnedHostIDs() is: the foreign key clears
     * hosts.hostHardwareModelID when the model goes. releaseHosts() announces
     * that change (#3216).
     *
     * @param int[] $ids the models being deleted
     *
     * @return int[] the host ids
     */
    public static function modelHostIDs(array $ids): array
    {
        return self::_hostsOfModels($ids, '');
    }
    /**
     * Returns the ids of the hosts that hold one of these models. A temporary
     * firmware host (#3146) is left out: no webhook names it.
     *
     * @param int[]  $ids   the models
     * @param string $extra a fixed SQL term and its trailing AND, or ''
     *
     * @return int[] the host ids
     */
    private static function _hostsOfModels(array $ids, string $extra): array
    {
        $ids = HardwareModelMatcher::positiveIDs($ids);
        if (!count($ids)) {
            return [];
        }
        $regular = Host::regularHostWhere('`hostID`');
        $q = self::$DB->link()->prepare(
            'SELECT `hostID` FROM `hosts` WHERE ' . $extra
            . '`hostHardwareModelID` IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ')'
            . (null === $regular ? '' : ' AND ' . $regular)
        );
        $q->execute($ids);
        $hostIDs = array_map('intval', $q->fetchAll(\PDO::FETCH_COLUMN));
        $q->closeCursor();
        return $hostIDs;
    }
    /**
     * Returns hosts to automatic after their model was deleted.
     *
     * The Manual flag stays when the foreign key clears the model id, so a
     * host a person pinned to the model would hold "no model, never
     * automatic". A deleted model is not a choice of "none", so the flag is
     * cleared. It runs after the delete, and only for the hosts that now hold
     * no model: if the delete fails, no host changes. Route::deletemass()
     * calls this, and the REST delete and the model destroy() both reach it
     * (#3158), so both hold the same rule.
     *
     * It also sends the `host.updated` events of the delete (#3216). The
     * foreign key cleared hardwareModelID on every host of $clearedIDs.
     * This method clears hardwareModelManual on the pinned ones. A host gets
     * one event that names each field that changed on it.
     *
     * @param int[] $hostIDs    the hosts pinnedHostIDs() returned
     * @param int[] $clearedIDs the hosts modelHostIDs() returned
     *
     * @return void
     */
    public static function releaseHosts(array $hostIDs, array $clearedIDs = [])
    {
        $hostIDs = HardwareModelMatcher::positiveIDs($hostIDs);
        // #3216: the ids among $ids that now hold no model and match $term.
        $noModel = static function (array $ids, $term) {
            $ids = array_values(HardwareModelMatcher::positiveIDs($ids));
            if (!count($ids)) {
                return [];
            }
            $marks = [];
            $params = [];
            foreach ($ids as $i => $hostID) {
                $marks[] = ':rel' . $i;
                $params['rel' . $i] = $hostID;
            }
            return EntityEvents::idsBefore(
                'hosts',
                'hostID',
                '`hostHardwareModelID` IS NULL AND ' . $term
                . '`hostID` IN (' . implode(',', $marks) . ')',
                $params
            );
        };
        // A server without the foreign key keeps the model id, so only the
        // hosts that now hold no model changed.
        $fields = [];
        foreach ($noModel($clearedIDs, '') as $id) {
            $fields[$id] = ['hardwareModelID'];
        }
        if (!count($hostIDs)) {
            EntityEvents::updatedEach('host', $fields);
            return;
        }
        // A host that was pinned changes; one already automatic does not.
        // Read the changing ids while their value still differs.
        $changed = $noModel(
            $hostIDs,
            'NOT (`hostHardwareModelManual` <=> 0) AND '
        );
        $q = self::$DB->link()->prepare(
            'UPDATE `hosts` SET `hostHardwareModelManual` = 0 '
            . 'WHERE `hostHardwareModelID` IS NULL AND `hostID` IN ('
            . implode(',', array_fill(0, count($hostIDs), '?')) . ')'
        );
        $q->execute($hostIDs);
        $q->closeCursor();
        foreach ($changed as $id) {
            $fields[$id][] = 'hardwareModelManual';
        }
        EntityEvents::updatedEach('host', $fields);
    }
    /**
     * Removes the rules, bundle grants and images whose model is gone.
     *
     * The hwrModelID, hmbaModelID and hmiaModelID foreign keys (ON DELETE
     * CASCADE) remove these rows in the same statement as the model. The reconciler logs and goes on
     * when it cannot add a key, so a server can lack it; there this sweep
     * removes them once the model delete has landed. With the key it finds
     * nothing.
     *
     * Only the rows of the deleted models (#3327). The sweep runs in the
     * delete transaction, after plain reads. A sweep of the whole table
     * locks every row, and on MariaDB 11.6+ a row that another connection
     * changed since raises error 1020.
     *
     * @param array $modelIDs the ids of the deleted models
     *
     * @return void
     */
    public static function dropOrphanRules(array $modelIDs)
    {
        $modelIDs = HardwareModelMatcher::positiveIDs($modelIDs);
        if (!count($modelIDs)) {
            return;
        }
        $marks = implode(',', array_fill(0, count($modelIDs), '?'));
        foreach ([
            'DELETE `r` FROM `hardwareModelRules` `r` '
            . 'LEFT JOIN `hardwareModels` `m` ON `m`.`hwmID` = `r`.`hwrModelID` '
            . 'WHERE `r`.`hwrModelID` IN (' . $marks . ') AND `m`.`hwmID` IS NULL',
            // The bundle grants of a deleted model (#3178), likewise.
            'DELETE `a` FROM `hardwareModelBundleAssoc` `a` '
            . 'LEFT JOIN `hardwareModels` `m` ON `m`.`hwmID` = `a`.`hmbaModelID` '
            . 'WHERE `a`.`hmbaModelID` IN (' . $marks . ') AND `m`.`hwmID` IS NULL',
            // The images of a deleted model (#3584), likewise.
            'DELETE `a` FROM `hardwareModelImageAssoc` `a` '
            . 'LEFT JOIN `hardwareModels` `m` ON `m`.`hwmID` = `a`.`hmiaModelID` '
            . 'WHERE `a`.`hmiaModelID` IN (' . $marks . ') AND `m`.`hwmID` IS NULL'
        ] as $sql) {
            $q = self::$DB->link()->prepare($sql);
            $q->execute($modelIDs);
            $q->closeCursor();
        }
    }
}
