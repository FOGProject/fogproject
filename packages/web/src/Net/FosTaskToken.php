<?php
/**
 * The task token check of service/fossecrets.php.
 *
 * PHP version 7.4+
 *
 * @category FosTaskToken
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Net;

use FOG\Base\FOGBase;
use FOG\TaskHandling\BootToken;

/**
 * Tells whether a request holds the token of an active task (#2607).
 *
 * Two tokens count, and either one is enough:
 *
 *  - the report token of the active task of the host that the MAC resolved
 *    to (ReportToken::refusal(), unchanged);
 *  - the boot token of an active hostless task for that MAC
 *    (BootToken::taskFor(), unchanged).
 *
 * This is a trust-check function. It reads no token from the query string:
 * the caller passes in what the POST body held. It answers a reason only for
 * the log. The endpoint never sends the reason to the caller, so a caller
 * cannot tell which check failed.
 *
 * @category FosTaskToken
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FosTaskToken extends FOGBase
{
    /**
     * Why a request holds no valid task token, or '' when it holds one.
     *
     * @param object|null $Host      the host the posted MAC resolved to
     * @param array       $macs      the MACs the request names
     * @param string      $reportRaw the posted fogreporttoken, as sent
     * @param string      $bootRaw   the posted fogtoken, as sent
     * @param array       $io        seam: bootTask(array, string): bool
     *
     * @return string '' on a match, else a reason for the log
     */
    public static function refusal(
        $Host,
        array $macs,
        string $reportRaw,
        string $bootRaw,
        array $io = []
    ): string {
        $io += [
            'bootTask' => function (array $macs, string $raw): bool {
                return BootToken::taskFor($macs, $raw)->isValid();
            },
        ];
        if ('' === $reportRaw && '' === $bootRaw) {
            return 'no token';
        }
        if ('' !== $reportRaw
            && '' === ReportToken::refusal($Host, $reportRaw)
        ) {
            return '';
        }
        if ('' !== $bootRaw && $io['bootTask']($macs, $bootRaw)) {
            return '';
        }
        return 'token refused';
    }
}
