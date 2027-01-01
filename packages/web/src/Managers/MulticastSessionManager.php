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
     * A session that has ended keeps its state and its time (#3508).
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
        $findWhere = ['id' => self::positiveIntIds($multicastsessionids)];
        if ([] === $findWhere['id']) {
            return true;
        }
        /**
         * Get the current id for canceled state.
         */
        $canceled = self::getCancelledState();
        /**
         * Get sessions's associated task IDs (if any)
         */
        $taskIDs = Route::getIds(
            'multicastsessionassociation',
            ['msID' => $findWhere['id']],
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
         * Set our canceled state and remove the association rows, in one
         * transaction: a refused update must not leave a live session with
         * no association row.
         */
        $run = function () use ($findWhere, $canceled) {
            // The lock keeps a session from completing before the update.
            $open = self::$DB->query(
                'SELECT `msID` FROM `multicastSessions`'
                . ' WHERE `msID` IN (' . implode(',', $findWhere['id']) . ')'
                . ' AND (`msState` IS NULL OR `msState` NOT IN (' . implode(',', self::getTerminalStates()) . '))'
                . ' FOR UPDATE'
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
            $open = self::positiveIntIds(array_column((array)$open, 'msID'));
            if ($open && !$this->update(
                ['id' => $open],
                '',
                [
                    'stateID' => $canceled,
                    'name' => '',
                    'clients' => 0,
                    'completetime' => self::niceDate()->format('Y-m-d H:i:s')
                ]
            )) {
                throw new \PDOException('the update was refused');
            }
            Route::asValue(
                static function () use ($findWhere) {
                    Route::deletemass(
                        'multicastsessionassociation',
                        ['msID' => $findWhere['id']]
                    );
                }
            );
            return true;
        };
        try {
            $saved = self::$DB->retryTransaction($run);
        } catch (\Exception $e) {
            if (self::$DB->hasActiveTransaction()) {
                throw $e;
            }
            self::logFault(
                sprintf(
                    'Multicast sessions %s were not canceled: %s',
                    implode(', ', $findWhere['id']),
                    $e->getMessage()
                )
            );
            $saved = false;
        }
        // The hosts of the tasks this call ended, after the locks (#4701).
        (new TaskManager())->resetHostTokens($fileHosts);
        UbootTftpSync::removeMany($fileHosts);
        return $saved;
    }
}
