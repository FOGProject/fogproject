<?php
/**
 * The per-task report token that the six FOS report endpoints require.
 *
 * PHP version 7.4+
 *
 * @category ReportToken
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Net;

use FOG\Base\FOGBase;
use FOG\Base\FOGCore;

/**
 * Mints and checks the report token (#2549).
 *
 * service/hostinfo.php calls forTask() last and sends the token as
 * fogreporttoken. FOS posts it back as the POST field fogreporttoken to
 * firmware.php, diskhealth.php, netdiscovery.php, perftest.php,
 * secureboot.report.php and inventory.php. Each of them writes only when
 * refusal() returns ''.
 *
 * The token is 64 hex characters from random_bytes(32), and the task stores
 * only its sha256, so a database read gives no usable token. Every
 * hostinfo.php call replaces the hash, as ContentToken does: a new token
 * when FOS asks with report=1, '' when it does not. So only the latest boot
 * of the task can post. The token dies with the task, because refusal()
 * reads only the host's active task.
 *
 * The UPDATE goes through $io, so a test needs no database. The default $io
 * uses FOGBase::$DB.
 *
 * @category ReportToken
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ReportToken extends FOGBase
{
    /**
     * The reply variable and the POST field. Not fogtoken, which
     * BootToken::posted() and FOGBase::installTokenParam() read. Not
     * fogcontent*, because FOS rejects an unknown fogcontent* line.
     *
     * @var string
     */
    const FIELD = 'fogreporttoken';
    /**
     * Mint the report token for one task, and save its hash.
     *
     * @param object $Task  the task: get(), set()
     * @param bool   $asked whether FOS asked for it (report=1)
     * @param array  $io    seams: exec
     *
     * @return string the token, or '' when FOS did not ask or the hash
     *                could not be saved
     */
    public static function forTask($Task, bool $asked, array $io = []): string
    {
        $io += self::defaultIo();
        // A FOS that does not ask gets no token, and the earlier boot's
        // token stops working.
        if (!$asked) {
            self::_store($Task, '', $io);
            return '';
        }
        $token = bin2hex(random_bytes(32));
        if (!self::_store($Task, hash('sha256', $token), $io)) {
            self::_store($Task, '', $io);
            return '';
        }
        return $token;
    }
    /**
     * The default seam: the FOG database.
     *
     * @return array
     */
    public static function defaultIo(): array
    {
        return [
            'exec' => function (string $sql, array $binds): bool {
                return false !== self::$DB->query($sql, [], $binds);
            },
        ];
    }
    /**
     * Why a report post for this host is refused, or '' when it matches.
     *
     * A post matches only when the host is valid, the host has an active
     * task, the task holds a report token hash, the posted token is 64
     * lowercase hex characters, and its sha256 equals the stored hash. No
     * database: the hash comes from $Host->get('task').
     *
     * @param object|null $Host the host the posted MAC resolved to
     * @param string      $raw  the posted fogreporttoken, as sent
     *
     * @return string
     */
    public static function refusal($Host, string $raw): string
    {
        if (!$Host || !$Host->isValid()) {
            return 'Unknown host';
        }
        $Task = $Host->get('task');
        if (!$Task || !$Task->isValid()) {
            return 'No active task for this host';
        }
        $stored = (string)$Task->get('reportTokenHash');
        if ('' === $stored) {
            return 'No report token was issued for this task';
        }
        if (1 !== preg_match('/\A[0-9a-f]{64}\z/', $raw)) {
            return 'The report token is missing or malformed';
        }
        if (!hash_equals($stored, hash('sha256', $raw))) {
            return 'The report token does not match';
        }
        return '';
    }
    /**
     * The posted fogreporttoken, read raw, as sent.
     *
     * @return string '' when the post has none
     */
    public static function posted(): string
    {
        return (string)filter_input(INPUT_POST, self::FIELD);
    }
    /**
     * refusal() for the token this request posted.
     *
     * @param object|null $Host the host the posted MAC resolved to
     *
     * @return string '' on a match, else the reason
     */
    public static function refusalForPost($Host): string
    {
        return self::refusal($Host, self::posted());
    }
    /**
     * Whether a tokenless inventory post falls in the registration window.
     *
     * FOS posts the inventory right after a registration, and an older FOS
     * has no token then. The post is accepted when the host was created
     * FOGCore::HOST_TOKEN_TTL seconds ago or less, and every active task of
     * the host was created at or after the host. A registration with imaging
     * creates its deploy task after the host, so it passes. A task queued on
     * an older host fails: that host is older than the window. An empty or
     * invalid date refuses, and so does a host created after $now.
     *
     * Both dates are written by FOGController::save() with storageNow(), so
     * they are in one zone, and niceDate() reads them in that zone.
     *
     * @param string $hostCreated      the host's createdTime
     * @param array  $taskCreatedTimes the createdTime of each active task
     * @param int    $now              the current time, as a Unix time
     *
     * @return bool
     */
    public static function registrationWindow(
        string $hostCreated,
        array $taskCreatedTimes,
        int $now
    ): bool {
        if (!self::validDate($hostCreated)) {
            return false;
        }
        $created = self::niceDate($hostCreated)->getTimestamp();
        $age = $now - $created;
        // A host dated in the future is refused, not trusted.
        if ($age < 0 || $age > FOGCore::HOST_TOKEN_TTL) {
            return false;
        }
        foreach ($taskCreatedTimes as $taskCreated) {
            if (!self::validDate((string)$taskCreated)) {
                return false;
            }
            if (self::niceDate((string)$taskCreated)->getTimestamp() < $created) {
                return false;
            }
        }
        return true;
    }
    /**
     * Save the task's report token hash, and keep the object in step.
     *
     * A narrow UPDATE, not a Task::save(): hostinfo.php runs while the task
     * checks in, and a full save would write back every stale field. Task
     * lists reportTokenHash in $databaseFieldsInsertOnly, so no other save()
     * writes it.
     *
     * @param object $Task the task
     * @param string $hash the sha256, or ''
     * @param array  $io   the seams
     *
     * @return bool whether the row holds $hash
     */
    private static function _store($Task, string $hash, array $io): bool
    {
        if ('' === $hash && '' === (string)$Task->get('reportTokenHash')) {
            return true;
        }
        $ok = $io['exec'](
            'UPDATE `tasks` SET `taskReportTokenHash` = :hash '
            . 'WHERE `taskID` = :id',
            [':hash' => $hash, ':id' => (int)$Task->get('id')]
        );
        if ($ok) {
            $Task->set('reportTokenHash', $hash);
        }
        return $ok;
    }
}
