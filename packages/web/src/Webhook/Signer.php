<?php
/**
 * The webhook signature: v1= and the lowercase hex HMAC-SHA256.
 *
 * PHP version 7.4+
 *
 * @category Signer
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Webhook;

/**
 * The webhook signature: v1= and the lowercase hex HMAC-SHA256.
 *
 * ADR 0051 Decision 2. The signing string is
 * "<X-FOG-Timestamp>.<X-FOG-Delivery>.<raw body bytes>" and the key is the
 * endpoint secret. During the 24 hours after a rotation the header carries
 * two signatures, the current secret first, so a consumer that has not
 * switched yet still verifies.
 *
 * @category Signer
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Signer
{
    /**
     * One signature.
     *
     * @param string $secret    The endpoint secret.
     * @param int    $timestamp Unix seconds, as sent in X-FOG-Timestamp.
     * @param string $eventID   The event id, as sent in X-FOG-Delivery.
     * @param string $body      The exact body bytes that are sent.
     *
     * @return string "v1=" and 64 lowercase hex characters.
     */
    public static function sign($secret, $timestamp, $eventID, $body)
    {
        return 'v1=' . hash_hmac(
            'sha256',
            sprintf('%d.%s.%s', (int)$timestamp, $eventID, $body),
            (string)$secret
        );
    }

    /**
     * The X-FOG-Signature header value.
     *
     * @param string[] $secrets   The secrets, the current one first.
     * @param int      $timestamp Unix seconds.
     * @param string   $eventID   The event id.
     * @param string   $body      The body bytes.
     *
     * @return string One "v1=" signature per secret, comma separated.
     */
    public static function header(array $secrets, $timestamp, $eventID, $body)
    {
        $out = [];
        foreach ($secrets as $secret) {
            $out[] = self::sign($secret, $timestamp, $eventID, $body);
        }
        return implode(',', $out);
    }
}
