<?php
/**
 * The multicast association class.
 *
 * PHP version 7.4+
 *
 * @category MulticastSessionAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Managers\TaskManager;

/**
 * The multicast association class.
 *
 * @category MulticastSessionAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class MulticastSessionAssociation extends FOGController
{
    /**
     * The association table name.
     *
     * @var string
     */
    protected $databaseTable = 'multicastSessionsAssoc';
    /**
     * The association fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'msaID',
        'msID' => 'msID',
        'taskID' => 'tID'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'msID',
        'taskID'
    ];
    /**
     * Saves the row, then links its task to the session (#2259).
     *
     * Every row written here puts a task in a session, and the row is deleted
     * when the task is canceled. tasks.taskMulticastSessionID is the lasting
     * record, so it is written for the task: by the Host, the boot token and
     * the REST create alike. It is written only while it is NULL, so a task
     * keeps the session it was made for. A direct manager update, not
     * Task::save(), which would write every field of a copy that may be
     * stale. The batch insert in MulticastSession::createForHosts() bypasses
     * save() and writes the column in its own task rows.
     *
     * @return bool|object
     */
    public function save()
    {
        $saved = parent::save();
        $msID = (int)$this->get('msID');
        $taskID = (int)$this->get('taskID');
        if ($saved && $msID > 0 && $taskID > 0
            && !(new Task($taskID))->get('multicastSessionID')
        ) {
            (new TaskManager())->update(
                ['id' => $taskID],
                '',
                ['multicastSessionID' => $msID]
            );
        }
        return $saved;
    }
    /**
     * Return the multicast session object.
     *
     * @return object
     */
    public function getMulticastSession()
    {
        return new MulticastSession($this->get('msID'));
    }
    /**
     * Return the task object.
     *
     * @return object
     */
    public function getTask()
    {
        return new Task($this->get('taskID'));
    }
}
