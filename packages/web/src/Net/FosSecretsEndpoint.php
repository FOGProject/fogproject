<?php
/**
 * The decisions behind service/fossecrets.php.
 *
 * PHP version 7.4+
 *
 * @category FosSecretsEndpoint
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Net;

use FOG\Base\FOGBase;
use FOG\Base\FOGCore;
use FOG\Items\FosSecret;
use FOG\Items\Task;
use FOG\Managers\FosSecretManager;
use FOG\Util\BiosProfileTask;

/**
 * Sends the FOS secrets to a boot that holds its task's token (#2607).
 *
 * service/fossecrets.php is a thin caller of handle(). FOS posts the MAC and
 * its task token once per task, before post-init. The answer holds a value
 * only when ALL of these are true:
 *
 *  1. FOG_HOSTKEY_ALLOWED_SOURCES is set, and the caller is inside it. This
 *     is the rule of the join password in service/hostinfo.php: the task
 *     token comes from status/hostgetkey.php, which is MAC-resolved and open,
 *     so the token alone is not enough. An empty setting means no value is
 *     sent. FOGBase::hostKeySourceAllowed() allows every source when the
 *     setting is empty, which is right for the token and wrong here, so the
 *     empty check is made first.
 *  2. The POST body names a MAC and a valid task token (FosTaskToken::refusal()).
 *     A token in the query string is never read.
 *  3. The caller's IP is the IP that armed the task (TaskBootArm), and the
 *     secrets were not yet sent for that arm. With
 *     FOG_FOS_SECRETS_REQUIRE_BOOT_IP set to 0, the IP part is skipped: any
 *     IP gets the release, once, after a boot armed the task. The release
 *     is one atomic UPDATE before the reply is built. The first IP that boots a task owns
 *     it, so a computer that copies a MAC and boots first takes the release,
 *     and the real host is refused and the log shows two IPs.
 *
 * Every request that passes rule 1 is logged (TaskBootArm::line()): the host,
 * the task, the caller's IP and the result. No token and no value is logged.
 *
 * Every other case answers one shape: status 200, no body. A caller cannot
 * tell a refused token from an empty setting from a caller outside the
 * sources. A taskless boot has no token, so it gets no secret. A failure
 * inside the server answers 500, also with no body.
 *
 * THE WIRE FORMAT (for the FOS side, slice B2). The body is text/plain,
 * UTF-8, one line for each secret, in the order of the names:
 *
 *     NAME=BASE64\n
 *
 * NAME is [A-Z][A-Z0-9_]{0,63}. BASE64 is the standard base64 (RFC 4648,
 * A-Z a-z 0-9 + / and = padding) of the value's bytes, with no line break
 * inside. So any byte survives in a value: a newline, a quote, a NUL, a
 * leading or trailing space. Split a line at the FIRST "=". The padding "="
 * is part of the value text. In bash:
 *
 *     while IFS= read -r line; do
 *         name=${line%%=*}
 *         value=$(printf %s "${line#*=}" | base64 -d)
 *     done
 *
 * Note that $(...) drops trailing newlines of a value. A value that must end
 * in a newline needs the decoded bytes read into a file or with
 * `IFS= read -r -d ''`. An empty body means no secrets. A client skips a line
 * with no "=", a name that does not match the pattern, and an empty line.
 *
 * The secrets and the host lookup go through $io, so a test needs no
 * database.
 *
 * @category FosSecretsEndpoint
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FosSecretsEndpoint extends FOGBase
{
    /**
     * Answer one request.
     *
     * @param array $in the POST values and the caller: mac, reporttoken,
     *                  boottoken, remote (REMOTE_ADDR)
     * @param array $io seams: resolve(string): array [Host|null, macs],
     *                  bootTask(array, string): int, secrets(): array
     *                  name => stored value, release(int, string): string
     *                  ('' or the reason), differs(int, string): ?string
     *                  (the boot IP when the match is off and it differs),
     *                  log(string)
     *
     * @return array status, type, body and why (the reason of an empty
     *               answer, for the log and for a test; never sent)
     */
    public static function handle(array $in, array $io = []): array
    {
        $io += [
            'resolve' => function (string $mac): array {
                FOGCore::getHostItem(false, false, true, false, false, $mac);
                return [FOGCore::$Host, (array)FOGCore::$postedMacs];
            },
            'secrets' => function (): array {
                return FosSecretManager::sealedByName();
            },
            'release' => function (int $taskId, string $ip): string {
                if (BiosProfileTask::isBiosTask(new Task($taskId))) {
                    return 'read-only BIOS profile task';
                }
                return TaskBootArm::release($taskId, $ip);
            },
            'differs' => function (int $taskId, string $ip): ?string {
                return TaskBootArm::differsFrom($taskId, $ip);
            },
            // The same log seam as TaskBootArm: one writer for both.
            'log' => TaskBootArm::defaultIo()['log'],
        ];
        // The source rule first. The empty check is made here because
        // hostKeySourceAllowed() allows every source when the setting is
        // empty.
        $sources = trim((string)self::getSetting('FOG_HOSTKEY_ALLOWED_SOURCES'));
        if ('' === $sources
            || !self::hostKeySourceAllowed((string)($in['remote'] ?? ''))
        ) {
            return self::_empty('source');
        }
        $ip = trim((string)($in['remote'] ?? ''));
        $mac = trim((string)($in['mac'] ?? ''));
        if ('' === $mac) {
            self::_record($io, 0, '', $ip, 'refused: no mac');
            return self::_empty('no mac');
        }
        [$Host, $macs] = $io['resolve']($mac);
        $taskId = 0;
        $why = FosTaskToken::refusal(
            $Host,
            (array)$macs,
            (string)($in['reporttoken'] ?? ''),
            (string)($in['boottoken'] ?? ''),
            isset($io['bootTask']) ? ['bootTask' => $io['bootTask']] : [],
            $taskId
        );
        $who = ($Host && $Host->isValid())
            ? (string)$Host->get('name')
            : $mac;
        if ('' !== $why) {
            self::_record($io, 0, $who, $ip, 'refused: token');
            return self::_empty($why);
        }
        // The release: only the IP that armed the task, and once for each
        // arm. The statement is atomic and runs BEFORE the reply is built,
        // so two requests at once cannot both get the values.
        $denied = (string)$io['release']((int)$taskId, $ip);
        if ('' !== $denied) {
            self::_record($io, (int)$taskId, $who, $ip, 'refused: ' . $denied);
            return self::_empty('release: ' . $denied);
        }
        // The boot IP, only when the boot IP match is off and the release
        // went to another IP.
        $differs = $io['differs']((int)$taskId, $ip);
        self::_record(
            $io,
            (int)$taskId,
            $who,
            $ip,
            null === $differs
                ? 'released'
                : 'released: IP differs from boot IP ' . $differs
                    . ' (boot IP match off)'
        );
        $rows = (array)$io['secrets']();
        ksort($rows, SORT_STRING);
        $body = '';
        foreach ($rows as $name => $stored) {
            $name = (string)$name;
            if (!FosSecret::validName($name)) {
                continue;
            }
            $value = FosSecret::open($stored);
            if (null === $value) {
                self::logFault(
                    'FOG fossecrets: the secret ' . $name . ' could not be read'
                );
                continue;
            }
            $body .= FosSecret::wireLine($name, $value);
        }
        return [
            'status' => 200,
            'type' => 'text/plain',
            'body' => $body,
            'why' => ''
        ];
    }
    /**
     * Log one request that passed the source rule (#2607).
     *
     * The line holds the host, the task, the requester IP and the result. It
     * never holds a token or a value. logFault() writes it to
     * faults-web.log, which the Log Viewer lists.
     *
     * @param array  $io     the seams
     * @param int    $taskId the task, 0 when the token proved none
     * @param string $who    the host name, or the posted MAC
     * @param string $ip     the requester
     * @param string $result released, or refused: and the reason
     *
     * @return void
     */
    private static function _record(
        array $io,
        int $taskId,
        string $who,
        string $ip,
        string $result
    ): void {
        $io['log'](TaskBootArm::line('fossecrets', $taskId, $who, $ip, $result));
    }
    /**
     * The one answer to every refusal: 200 and no body.
     *
     * @param string $why the reason, for the log and for a test
     *
     * @return array
     */
    private static function _empty(string $why): array
    {
        return [
            'status' => 200,
            'type' => 'text/plain',
            'body' => '',
            'why' => $why
        ];
    }
}
