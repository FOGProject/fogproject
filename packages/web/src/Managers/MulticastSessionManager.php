<?php
/**
 * Multicast session manager mass management class.
 *
 * PHP version 7.4+
 *
 * @category MulticastSessionManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;
use FOG\Boot\UbootTftpSync;
use FOG\Router\Route;

/**
 * Multicast session manager mass management class.
 *
 * @category MulticastSessionManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class MulticastSessionManager extends FOGManagerController
{
    /**
     * Cancels all passed sessions, with their tasks.
     *
     * When a task could not be canceled, every passed session stays open
     * with its tasks, so the next cancel finds them (#3409).
     *
     * @param mixed $multicastsessionids the id's to cancel
     *
     * @return bool False when a session is still open.
     */
    public function cancel($multicastsessionids)
    {
        /**
         * Setup for our finding needs.
         */
        $findWhere = ['id' => (array)$multicastsessionids];
        /**
         * Get the current id for canceled state.
         */
        $canceled = self::getCancelledState();
        /**
         * Get sessions's associated task IDs (if any)
         */
        $taskIDs = Route::getIds(
            'multicastsessionassociation',
            ['msID' => $multicastsessionids],
            'taskID'
        );
        /**
         * Set tasks to canceled as the main session was canceled. A session
         * whose tasks could not be canceled stays open (#3409).
         */
        $fileHosts = [];
        if (!(new TaskManager())->cancelTaskRows($taskIDs, $fileHosts)) {
            return false;
        }
        /*
         * Set our canceled state
         */
        $saved = $this->update(
            $findWhere,
            '',
            [
                'stateID' => $canceled,
                'name' => '',
                'clients' => 0,
                'completetime' => self::niceDate()->format('Y-m-d H:i:s')
            ]
        );
        /*
         * Perform change for alternative data
         */
        self::arrayChangeKey(
            $findWhere,
            'id',
            'msID'
        );
        /*
         * Remove the other entries
         */
        Route::deletemass(
            'multicastsessionassociation',
            $findWhere
        );
        UbootTftpSync::removeMany($fileHosts);
        return $saved;
    }
}
