<?php
/**
 * Server name request manager.
 *
 * PHP version 7.4+
 *
 * @category NetworkNameRequestManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;
use FOG\Net\NetworkNames;

/**
 * Server name request manager.
 *
 * Two jobs. The DNS Names page stores a request with submit() and reads the
 * open one and the history with active() and history(). FOGNetworkServices
 * (root, on the master node) takes the pending request with pending(), claims
 * it with claim(), and ends it with finish().
 *
 * The same shape as NetworkSettingsRequestManager, with one difference. A
 * settings save supersedes the pending one, because the newest values are all
 * that count. A name request is a step: "add a" and then "add b" are both
 * wanted. So submit() refuses a second request while one is open, and the page
 * says "another change is not finished".
 *
 * @category NetworkNameRequestManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkNameRequestManager extends FOGManagerController
{
    /**
     * The table name.
     *
     * @var string
     */
    public $tablename = 'networkNameRequests';
    /**
     * How many requests the history lists.
     *
     * @var int
     */
    const HISTORY = 20;
    /**
     * The longest message stored with a request: the column's own limit.
     *
     * @var int
     */
    const MAX_MESSAGE = 1024;
    /**
     * The columns a read returns, with the name of the account behind
     * nnrRequestedBy. A LEFT JOIN: the account may be gone.
     *
     * @var string
     */
    const SELECT = 'SELECT `r`.`nnrID`,`r`.`nnrAction`,`r`.`nnrName`,'
        . '`r`.`nnrRequestedBy`,`u`.`uName`,`r`.`nnrRequestedAt`,'
        . '`r`.`nnrState`,`r`.`nnrMessage`,`r`.`nnrDoneAt`'
        . ' FROM `networkNameRequests` `r`'
        . ' LEFT JOIN `users` `u` ON `u`.`uId` = `r`.`nnrRequestedBy`';
    /**
     * Stores a new request, unless one is open.
     *
     * One transaction: the open check and the insert see the same rows, and
     * the check locks the open rows, so two administrators who submit at the
     * same time get one request and one refusal.
     *
     * @param string $action 'add' or 'remove'
     * @param string $name   the VALIDATED name, NetworkNames::validate()
     * @param int    $userId the acting user's id, 0 when there is none
     * @param string $now    the storage-zone datetime; only a test passes it
     *
     * @return int the id of the new request; 0 when another request is open
     */
    public function submit($action, $name, $userId, $now = null)
    {
        if (!in_array($action, NetworkNames::ACTIONS, true)) {
            throw new \InvalidArgumentException('action');
        }
        $now = null === $now ? self::storageNow() : (string)$now;
        $db = self::$DB->link();
        $db->beginTransaction();
        try {
            $open = $db->prepare(
                'SELECT COUNT(*) FROM `networkNameRequests`'
                . ' WHERE `nnrState` IN (?,?) FOR UPDATE'
            );
            $open->execute(['pending', 'applying']);
            $count = (int)$open->fetchColumn();
            // The link is UNBUFFERED (PDODB.php:141): an open cursor makes
            // the INSERT below fail with 2014 "other unbuffered queries are
            // active", and rollBack() then fails too.
            $open->closeCursor();
            if ($count > 0) {
                $db->rollBack();
                return 0;
            }
            $db->prepare(
                'INSERT INTO `networkNameRequests` (`nnrAction`,`nnrName`,'
                . '`nnrRequestedBy`,`nnrRequestedAt`,`nnrState`)'
                . ' VALUES (?,?,?,?,?)'
            )->execute(
                [
                    $action,
                    (string)$name,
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
     * @return array id, action, name, requestedBy (0 when the account is
     *               gone), by (the name, '' when gone), requestedAt, state,
     *               message, doneAt (null when open)
     */
    private function _shape(array $r)
    {
        return [
            'id' => (int)$r['nnrID'],
            'action' => (string)$r['nnrAction'],
            'name' => (string)$r['nnrName'],
            'requestedBy' => (int)$r['nnrRequestedBy'],
            'by' => (string)$r['uName'],
            'requestedAt' => (string)$r['nnrRequestedAt'],
            'state' => (string)$r['nnrState'],
            'message' => (string)$r['nnrMessage'],
            'doneAt' => null === $r['nnrDoneAt']
                ? null
                : (string)$r['nnrDoneAt'],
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
                . " WHERE `r`.`nnrState` IN ('pending','applying')"
                . ' ORDER BY `r`.`nnrID` DESC LIMIT 1'
            )
            ->fetch('', 'fetch_all')
            ->get();
        return [] === $rows ? null : $this->_shape($rows[0]);
    }
    /**
     * The oldest pending request, which is the one the daemon applies.
     *
     * @return array|null the _shape() of it, null when there is none
     */
    public function pending()
    {
        $rows = (array)self::$DB
            ->query(
                self::SELECT
                . " WHERE `r`.`nnrState` = 'pending'"
                . ' ORDER BY `r`.`nnrID` ASC LIMIT 1'
            )
            ->fetch('', 'fetch_all')
            ->get();
        return [] === $rows ? null : $this->_shape($rows[0]);
    }
    /**
     * Takes a pending request for the daemon: pending -> applying.
     *
     * One conditional UPDATE, so a request that was taken since pending() read
     * it changes no row and the caller skips it.
     *
     * @param int $id the request id
     *
     * @return bool true when this call took it
     */
    public function claim($id)
    {
        $st = self::$DB->link()->prepare(
            'UPDATE `networkNameRequests` SET `nnrState` = ?'
            . ' WHERE `nnrID` = ? AND `nnrState` = ?'
        );
        $st->execute(['applying', (int)$id, 'pending']);
        return 1 === $st->rowCount();
    }
    /**
     * Ends a request the daemon took: applying -> applied or failed.
     *
     * The message is cut to the column's 1024 characters. Only a request that
     * is applying changes, so a finished one is never rewritten.
     *
     * @param int    $id      the request id
     * @param string $state   'applied' or 'failed'
     * @param string $message what happened, for the page
     * @param string $now     the storage-zone datetime; only a test passes it
     *
     * @return bool true when a request was updated
     */
    public function finish($id, $state, $message, $now = null)
    {
        if (!in_array($state, ['applied', 'failed'], true)) {
            throw new \InvalidArgumentException('state');
        }
        $now = null === $now ? self::storageNow() : (string)$now;
        $st = self::$DB->link()->prepare(
            'UPDATE `networkNameRequests` SET `nnrState` = ?,'
            . ' `nnrMessage` = ?, `nnrDoneAt` = ?'
            . ' WHERE `nnrID` = ? AND `nnrState` = ?'
        );
        $st->execute(
            [
                $state,
                mb_substr((string)$message, 0, self::MAX_MESSAGE),
                $now,
                (int)$id,
                'applying'
            ]
        );
        return 1 === $st->rowCount();
    }
    /**
     * Marks every applying request failed, as interrupted.
     *
     * Only FOGNetworkServices claims a request, and it finishes the request
     * in the same pass. So a request still applying when the service starts
     * was left by a run that was killed. Without this it would show
     * "applying" forever, and submit() would refuse every new request.
     *
     * @param string|null $now the storage-zone time; now by default
     *
     * @return int how many were marked
     */
    public function failInterrupted($now = null)
    {
        $now = null === $now ? self::storageNow() : (string)$now;
        $st = self::$DB->link()->prepare(
            'UPDATE `networkNameRequests` SET `nnrState` = ?,'
            . ' `nnrMessage` = ?, `nnrDoneAt` = ?'
            . ' WHERE `nnrState` = ?'
        );
        $st->execute(
            [
                'failed',
                'The service stopped while it applied this request. Check the'
                . ' certificate names on the DNS Names page, then ask again.',
                $now,
                'applying',
            ]
        );
        return $st->rowCount();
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
                self::SELECT . ' ORDER BY `r`.`nnrID` DESC LIMIT '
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
