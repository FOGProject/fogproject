<?php
/**
 * Network settings request manager.
 *
 * PHP version 7.4+
 *
 * @category NetworkSettingsRequestManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;

/**
 * Network settings request manager.
 *
 * Two jobs. The Network Settings page stores a request with submit() and
 * reads the newest open one and the history with active() and history().
 * FOGNetworkServices (root, on the master node) takes the pending request
 * and updates its state; that half is a later change.
 *
 * @category NetworkSettingsRequestManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkSettingsRequestManager extends FOGManagerController
{
    /**
     * The table name.
     *
     * @var string
     */
    public $tablename = 'networkSettingsRequests';
    /**
     * How many requests the history lists.
     *
     * @var int
     */
    const HISTORY = 20;
    /**
     * The columns a read returns, with the name of the account behind
     * nsrRequestedBy. A LEFT JOIN: the account may be gone.
     *
     * @var string
     */
    const SELECT = 'SELECT `r`.`nsrID`,`r`.`nsrPayload`,`r`.`nsrRequestedBy`,'
        . '`u`.`uName`,`r`.`nsrRequestedAt`,`r`.`nsrState`,`r`.`nsrMessage`,'
        . '`r`.`nsrDoneAt` FROM `networkSettingsRequests` `r`'
        . ' LEFT JOIN `users` `u` ON `u`.`uId` = `r`.`nsrRequestedBy`';
    /**
     * Stores a new request, and supersedes every pending one.
     *
     * One transaction: a reader never sees two pending requests, and a failed
     * insert leaves the old pending request in place. The daemon applies the
     * newest request only. A request that is already applying is left alone.
     *
     * @param array  $values the VALIDATED values, NetworkSettings::validate()
     * @param int    $userId the acting user's id, 0 when there is none
     * @param string $now    the storage-zone datetime; only a test passes it
     *
     * @return int the id of the new request
     */
    public function submit(array $values, $userId, $now = null)
    {
        $now = null === $now ? self::storageNow() : (string)$now;
        $payload = json_encode($values, JSON_UNESCAPED_SLASHES);
        if (false === $payload) {
            throw new \Exception(_('The settings could not be encoded.'));
        }
        $db = self::$DB->link();
        $db->beginTransaction();
        try {
            $db->prepare(
                'UPDATE `networkSettingsRequests` SET `nsrState` = ?,'
                . ' `nsrDoneAt` = ? WHERE `nsrState` = ?'
            )->execute(['superseded', $now, 'pending']);
            $db->prepare(
                'INSERT INTO `networkSettingsRequests` (`nsrPayload`,'
                . '`nsrRequestedBy`,`nsrRequestedAt`,`nsrState`)'
                . ' VALUES (?,?,?,?)'
            )->execute(
                [
                    $payload,
                    (int)$userId > 0 ? (int)$userId : null,
                    $now,
                    'pending'
                ]
            );
            $id = (int)$db->lastInsertId();
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        return $id;
    }
    /**
     * Turns a table row into the shape the page reads.
     *
     * @param array $r the row
     *
     * @return array id, payload (decoded; [] when it is not JSON), requestedBy
     *               (0 when the account is gone), by (the name, '' when gone),
     *               requestedAt, state, message, doneAt (null when open)
     */
    private function _shape(array $r)
    {
        $payload = json_decode((string)$r['nsrPayload'], true);
        return [
            'id' => (int)$r['nsrID'],
            'payload' => is_array($payload) ? $payload : [],
            'requestedBy' => (int)$r['nsrRequestedBy'],
            'by' => (string)$r['uName'],
            'requestedAt' => (string)$r['nsrRequestedAt'],
            'state' => (string)$r['nsrState'],
            'message' => (string)$r['nsrMessage'],
            'doneAt' => null === $r['nsrDoneAt']
                ? null
                : (string)$r['nsrDoneAt'],
        ];
    }
    /**
     * The newest request that is pending or applying.
     *
     * @return array|null the _shape() of it, null when there is none
     */
    public function active()
    {
        $rows = (array)self::$DB
            ->query(
                self::SELECT
                . " WHERE `r`.`nsrState` IN ('pending','applying')"
                . ' ORDER BY `r`.`nsrID` DESC LIMIT 1'
            )
            ->fetch('', 'fetch_all')
            ->get();
        return [] === $rows ? null : $this->_shape($rows[0]);
    }
    /**
     * The newest requests, newest first.
     *
     * @param int $limit how many; HISTORY by default
     *
     * @return array each the _shape() of a request
     */
    public function history($limit = self::HISTORY)
    {
        $rows = (array)self::$DB
            ->query(
                self::SELECT . ' ORDER BY `r`.`nsrID` DESC LIMIT '
                . max(1, (int)$limit)
            )
            ->fetch('', 'fetch_all')
            ->get();
        $out = [];
        foreach ($rows as $r) {
            $out[] = $this->_shape($r);
        }
        return $out;
    }
}
