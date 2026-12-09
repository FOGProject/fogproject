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
use FOG\Managers\FosSecretManager;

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
     *                  bootTask(array, string): bool, secrets(): array
     *                  name => stored value
     *
     * @return array status, type, body and why (the reason of an empty
     *               answer, for the log and for a test; never sent)
     */
    public static function handle(array $in, array $io = []): array
    {
        $io += [
            'resolve' => function (string $mac): array {
                FOGCore::getHostItem(false, false, true, false, false, $mac);
                return [FOGCore::$Host, (array)FOGCore::$requestMacs];
            },
            'secrets' => function (): array {
                return FosSecretManager::sealedByName();
            },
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
        $mac = trim((string)($in['mac'] ?? ''));
        if ('' === $mac) {
            return self::_empty('no mac');
        }
        [$Host, $macs] = $io['resolve']($mac);
        $why = FosTaskToken::refusal(
            $Host,
            (array)$macs,
            (string)($in['reporttoken'] ?? ''),
            (string)($in['boottoken'] ?? ''),
            isset($io['bootTask']) ? ['bootTask' => $io['bootTask']] : []
        );
        if ('' !== $why) {
            return self::_empty($why);
        }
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
