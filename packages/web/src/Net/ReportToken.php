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
use FOG\Items\Host;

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
 * reads only the active tasks of the host. When the host has two, the token
 * says which one the post is about (#4576).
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
            ContentToken::storeTaskHash($Task, 'reportTokenHash', '', $io);
            return '';
        }
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        if (!ContentToken::storeTaskHash($Task, 'reportTokenHash', $hash, $io)) {
            ContentToken::storeTaskHash($Task, 'reportTokenHash', '', $io);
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
            'exec' => [ContentToken::class, 'exec'],
        ];
    }
    /**
     * Make the active task that holds this token the host's current task.
     *
     * A host can have two active tasks, and get('task') is the first one by
     * name. Without a match the current task stays, so refusal() refuses the
     * post for it, with the same reason as before. This decides nothing.
     *
     * @param object|null $Host the host the posted MAC resolved to
     * @param string      $raw  the posted fogreporttoken, as sent
     *
     * @return void
     */
    public static function selectTask($Host, string $raw): void
    {
        if (!$Host instanceof Host
            || !$Host->isValid()
            || 1 !== preg_match('/\A[0-9a-f]{64}\z/', $raw)
        ) {
            return;
        }
        $hash = hash('sha256', $raw);
        // One task is the usual case, and it needs no second lookup.
        if (!hash_equals((string)$Host->get('task')->get('reportTokenHash'), $hash)) {
            $Host->useTaskOfReportHash($hash);
        }
    }
    /**
     * selectTask() for the token this request posted. A service that checks
     * the type or the state of the task before the token calls it first.
     *
     * @param object|null $Host the host the posted MAC resolved to
     *
     * @return void
     */
    public static function selectTaskForPost($Host): void
    {
        self::selectTask($Host, self::posted());
    }
    /**
     * Why a report post for this host is refused, or '' when it matches.
     *
     * A post matches only when the host is valid, the host has an active
     * task, the task holds a report token hash, the posted token is 64
     * lowercase hex characters, and its sha256 equals the stored hash. After
     * a match, $Host->get('task') is the task that holds the token.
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
        self::selectTask($Host, $raw);
        $Task = $Host->get('task');
        if (!$Task || !$Task->isValid()) {
            return 'No active task for this host';
        }
        return self::refusalForHash((string)$Task->get('reportTokenHash'), $raw);
    }
    /**
     * Apply the report credential check to a freshly locked task row.
     *
     * @param string $stored the report token hash stored on the current task
     * @param string $raw    the posted token, as sent
     *
     * @return string the reason for refusal, or an empty string on success
     */
    public static function refusalForHash(string $stored, string $raw): string
    {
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
}
