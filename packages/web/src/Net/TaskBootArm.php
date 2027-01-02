<?php
/**
 * Binds the FOS secrets of a task to the first IP that boots it.
 *
 * PHP version 7.4+
 *
 * @category TaskBootArm
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Net;

use FOG\Base\FOGBase;
use FOG\Service\NodeWrites;

/**
 * Arms a task for one boot, and releases its FOS secrets once (#2607).
 *
 * Any computer that can copy a host's MAC can ask for a task's report token,
 * because boot.php and hostinfo.php identify a computer by MAC alone. No
 * network check stops that. So the secrets go to one IP, once per boot, and
 * every step is logged. A copier that boots first takes the release. Then the
 * real host's fetch is refused, its scripts fail where an admin sees it, and
 * the log shows two IPs for one task.
 *
 * The state is three columns of `tasks`: taskBootIP (the first IP that armed
 * the task, '' before), taskBootTime and taskSecretsServed. Every write is one
 * atomic UPDATE with its condition in the WHERE, so two concurrent requests
 * cannot both win. Task::save() never writes them (insert-only fields).
 *
 * arm() rules:
 *  - BootIP is '': the IP owns the task (`arm: owned`).
 *  - BootIP is the IP and this is a new boot: SecretsServed goes to 0
 *    (`arm: re-armed`). A reboot of the same task, such as the capsule reboot
 *    of a firmware-first deploy, gets the secrets again.
 *  - BootIP is the IP and this is not a new boot: no change.
 *  - BootIP is another IP: no change (`arm refused: task owned by <IP>`).
 *    This is the theft signal.
 *
 * release() sends nothing unless BootIP is the caller's IP and SecretsServed
 * is 0, and it sets SecretsServed to 1 in the same statement.
 *
 * The setting FOG_FOS_SECRETS_REQUIRE_BOOT_IP (default 1) can turn the IP
 * match off for a network that gives FOS another IP than iPXE. Then release()
 * drops only the `taskBootIP = :ip` condition: the task must still be armed
 * and unserved, so the once-per-boot rule and the log stay. Only a stored 0
 * turns the match off; a missing or unreadable setting keeps it on.
 *
 * Every outcome goes to FOGBase::logFault(), which writes
 * /var/log/fog/faults/faults-web.log. 'faults' is in FOGLogPaths::FOG_SUBDIRS,
 * so the Log Viewer in the web UI lists the file. A line never holds a token
 * or a secret value.
 *
 * The statements and the log go through $io, so a test needs no database.
 *
 * @category TaskBootArm
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class TaskBootArm extends FOGBase
{
    /**
     * Arm a task for one boot.
     *
     * @param int    $taskId  the task
     * @param string $ip      the requester (REMOTE_ADDR); '' never arms
     * @param bool   $newBoot true when this request is a new boot of the task
     * @param string $who     the host name or MAC, for the log only
     * @param array  $io      seams: exec, row, log, now
     *
     * @return string owned, rearmed, same, refused or skipped
     */
    public static function arm(
        int $taskId,
        string $ip,
        bool $newBoot,
        string $who = '',
        array $io = []
    ): string {
        $viaMaster = !isset($io['exec']);
        $io += self::defaultIo();
        if ($taskId < 1 || '' === $ip) {
            return 'skipped';
        }
        // A storage node writes nothing (#2988, ADR 0062). It sends the task,
        // the booting address, the new-boot flag and the host name for the
        // log. The main server runs this method and answers the result word.
        // A refusal or no answer is 'skipped', so the task stays unarmed and
        // a release sends nothing (fail closed).
        if ($viaMaster && NodeWrites::route(
            ['op' => 'bootArm', 'task' => $taskId, 'ip' => $ip, 'newBoot' => $newBoot, 'who' => substr(self::_clean($who), 0, 64)],
            $result
        ) === false) {
            return NodeWrites::accepted($result) && is_string($result['arm'] ?? null)
                ? (string)$result['arm']
                : 'skipped';
        }
        // A boot never fails because the arm did. The task is then unarmed,
        // so a release finds no boot and sends nothing (fail closed).
        try {
            return self::_arm($taskId, $ip, $newBoot, $who, $io);
        } catch (\Throwable $e) {
            self::_say($io, $taskId, $who, $ip, 'arm failed: ' . self::shortName($e));
            return 'skipped';
        }
    }
    /**
     * The body of arm(), without the failure guard.
     *
     * @param int    $taskId  the task
     * @param string $ip      the requester
     * @param bool   $newBoot whether this request is a new boot
     * @param string $who     the host name or MAC, for the log only
     * @param array  $io      the seams
     *
     * @return string
     */
    private static function _arm(
        int $taskId,
        string $ip,
        bool $newBoot,
        string $who,
        array $io
    ): string {
        $now = (int)$io['now']();
        $changed = $io['exec'](
            'UPDATE `tasks` SET `taskBootIP` = :ip, `taskBootTime` = :now, '
            . '`taskSecretsServed` = 0 '
            . "WHERE `taskID` = :id AND `taskBootIP` = ''",
            [':ip' => $ip, ':now' => $now, ':id' => $taskId]
        );
        if (1 === $changed) {
            self::_say($io, $taskId, $who, $ip, 'arm: owned');
            return 'owned';
        }
        $row = $io['row']($taskId);
        $owner = (string)($row['taskBootIP'] ?? '');
        if ('' === $owner) {
            // The row is gone, or the database refused the write: nothing
            // is armed, so a release finds no boot and sends nothing.
            self::_say($io, $taskId, $who, $ip, 'arm failed: no row armed');
            return 'skipped';
        }
        if ($owner !== $ip) {
            // With the boot IP match off, a second IP is the normal case
            // (FOS leases a different address than iPXE), so the log must
            // not read as a theft. The arm changes nothing either way.
            self::_say(
                $io,
                $taskId,
                $who,
                $ip,
                self::_matchRequired($io)
                    ? 'arm refused: task owned by ' . self::_clean($owner)
                    : 'arm: other IP ' . self::_clean($ip) . ', owner '
                        . self::_clean($owner) . ' (boot IP match off)'
            );
            return 'refused';
        }
        if (!$newBoot) {
            return 'same';
        }
        $typeID = (int)($row['taskTypeID'] ?? 0);
        $resetReport = $typeID === \FOG\Items\TaskType::BIOS_PROFILE_COMPARE
            && (new \FOG\Items\TaskType($typeID))->get('kernelArgs') === 'mode=biosprofile';
        $io['exec'](
            'UPDATE `tasks` SET `taskBootTime` = :now, '
            . '`taskSecretsServed` = 0'
            . ($resetReport ? ", `taskReportTokenHash` = ''" : '')
            . ' WHERE `taskID` = :id AND `taskBootIP` = :ip',
            [':now' => $now, ':id' => $taskId, ':ip' => $ip]
        );
        self::_say($io, $taskId, $who, $ip, 'arm: re-armed');
        return 'rearmed';
    }
    /**
     * Release the secrets of a task to its boot IP, once.
     *
     * @param int    $taskId the task the token matched
     * @param string $ip     the requester (REMOTE_ADDR)
     * @param array  $io     seams: exec, row, matchBootIp
     *
     * @return string '' when the secrets may go out, else the reason
     */
    public static function release(
        int $taskId,
        string $ip,
        array $io = []
    ): string {
        $io += self::defaultIo();
        if ($taskId < 1 || '' === $ip) {
            return 'no boot';
        }
        $match = self::_matchRequired($io);
        try {
            // With the match off, only the IP condition goes. The task must
            // still be armed by a boot (taskBootIP <> '') and unserved.
            $changed = $match
                ? $io['exec'](
                    'UPDATE `tasks` SET `taskSecretsServed` = 1 '
                    . 'WHERE `taskID` = :id AND `taskSecretsServed` = 0 '
                    . "AND `taskBootIP` = :ip AND `taskBootIP` <> ''",
                    [':id' => $taskId, ':ip' => $ip]
                )
                : $io['exec'](
                    'UPDATE `tasks` SET `taskSecretsServed` = 1 '
                    . 'WHERE `taskID` = :id AND `taskSecretsServed` = 0 '
                    . "AND `taskBootIP` <> ''",
                    [':id' => $taskId]
                );
            if (1 === $changed) {
                return '';
            }
            if ($changed < 0) {
                return 'database error';
            }
            $row = $io['row']($taskId);
        } catch (\Throwable $e) {
            return 'database error';
        }
        $owner = (string)($row['taskBootIP'] ?? '');
        if ('' === $owner) {
            return 'no boot';
        }
        if ($match && $owner !== $ip) {
            return 'not the boot IP (owner ' . self::_clean($owner) . ')';
        }
        return 'already released';
    }
    /**
     * The boot IP, when a release just went to a different IP.
     *
     * Call it after release() returned ''. It is null with the boot IP match
     * on (a release then always goes to the boot IP) and when the IPs are the
     * same. The log line of a release with the match off names this IP.
     *
     * @param int    $taskId the task
     * @param string $ip     the requester
     * @param array  $io     seams: row, matchBootIp
     *
     * @return ?string the boot IP, cut for the log, or null
     */
    public static function differsFrom(
        int $taskId,
        string $ip,
        array $io = []
    ): ?string {
        $io += self::defaultIo();
        if (self::_matchRequired($io)) {
            return null;
        }
        try {
            $owner = (string)($io['row']($taskId)['taskBootIP'] ?? '');
        } catch (\Throwable $e) {
            // Only a detail for the log line. The release is already decided.
            return null;
        }
        return '' !== $owner && $owner !== $ip ? self::_clean($owner) : null;
    }
    /**
     * Whether the secrets go only to the IP that armed the task.
     *
     * Only a stored value of exactly 0 turns the match off. A missing row,
     * an unreadable setting or any other value keeps it on (fail closed).
     *
     * @param array $io the seams
     *
     * @return bool
     */
    private static function _matchRequired(array $io): bool
    {
        try {
            return (bool)$io['matchBootIp']();
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * A registered report always needs an armed boot. The site setting
     * controls whether the report must come from that boot's address.
     */
    public static function reportAddressMatches(string $boot, string $address): bool
    {
        return $boot !== '' && $address !== ''
            && ($boot === $address || !self::_matchRequired(self::defaultIo()));
    }
    /**
     * The default seams: the FOG database, the clock and the fault log.
     *
     * @return array
     */
    public static function defaultIo(): array
    {
        return [
            // The rows the statement changed, or -1 when it failed.
            'exec' => [ContentToken::class, 'changed'],
            'row' => function (int $taskId): array {
                $rows = self::$DB->query(
                    'SELECT `taskBootIP`, `taskSecretsServed`, `taskTypeID` FROM `tasks` '
                    . 'WHERE `taskID` = :id',
                    [],
                    [':id' => $taskId]
                )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
                return is_array($rows) && is_array($rows[0] ?? null)
                    ? $rows[0]
                    : [];
            },
            'now' => function (): int {
                return time();
            },
            // FOG_FOS_SECRETS_REQUIRE_BOOT_IP: false only for a stored 0.
            'matchBootIp' => function (): bool {
                return '0' !== trim((string)self::getSetting(
                    'FOG_FOS_SECRETS_REQUIRE_BOOT_IP'
                ));
            },
            'log' => function (string $line): void {
                self::logFault($line);
            },
        ];
    }
    /**
     * One log line: the task, the host, the requester and the result.
     *
     * @param array  $io     the seams
     * @param int    $taskId the task
     * @param string $who    the host name or MAC
     * @param string $ip     the requester
     * @param string $result what happened
     *
     * @return void
     */
    private static function _say(
        array $io,
        int $taskId,
        string $who,
        string $ip,
        string $result
    ): void {
        $io['log'](self::line('bootarm', $taskId, $who, $ip, $result));
    }
    /**
     * Build a log line. No token and no value ever goes into it.
     *
     * The host and the IP can come from the request, so each is cut to a
     * safe alphabet and a length: a request cannot forge a second line.
     *
     * @param string $source bootarm or fossecrets
     * @param int    $taskId the task, 0 when not known
     * @param string $who    the host name or MAC
     * @param string $ip     the requester
     * @param string $result what happened
     *
     * @return string
     */
    public static function line(
        string $source,
        int $taskId,
        string $who,
        string $ip,
        string $result
    ): string {
        return sprintf(
            'FOG %s: host %s task %s ip %s: %s',
            $source,
            '' === $who ? '-' : self::_clean($who),
            $taskId > 0 ? (string)$taskId : '-',
            '' === $ip ? '-' : self::_clean($ip),
            $result
        );
    }
    /**
     * Cut a value to the characters of a name, a MAC or an IP.
     *
     * @param string $text the value
     *
     * @return string at most 64 characters
     */
    private static function _clean(string $text): string
    {
        return substr(
            (string)preg_replace('/[^0-9A-Za-z:.\-_ ]/', '?', $text),
            0,
            64
        );
    }
}
