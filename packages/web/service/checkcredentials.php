<?php
/**
 * Checks credentials for init based calls
 *
 * PHP version 7.4+
 *
 * @category CheckCredentials
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Audit\Audit;
use FOG\Auth\LoginRateLimit;
use FOG\Base\FOGCore;
use FOG\Items\User;

/**
 * Checks credentials for init based calls
 *
 * @category CheckCredentials
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
/*
 * A machine entry point: the caller is a booting NIC, FOS, the fog-client
 * or a storage node, none of which can present a credential. Declared per
 * file rather than inferred from the absence of one -- see
 * Authorization::_hasNoPrincipal() for what it licenses and why the
 * distinction matters.
 */
define('FOG_MACHINE_REQUEST', true);

require '../commons/base.inc.php';

$remoteIP = LoginRateLimit::remoteIP();

/**
 * 200 with the '#!rl' body, not a 429.
 *
 * This endpoint speaks a body-level protocol: '#!ok', '#!il' and '#!rl' are
 * the whole vocabulary, and the rate-limit case was the only one that also
 * moved the status code. FOS reads it with `curl -Lks` and matches on the
 * body, so the 429 bought nothing there and would have cost the body
 * outright under a fetcher that treats 4xx as "no output" -- the same shape
 * as the client-protocol regression fixed in dc393ade0.
 *
 * Nothing else calls this endpoint, and nothing keys on the status.
 *
 * Refs https://github.com/FOGProject/fogproject/issues/890
 */
if (LoginRateLimit::locked($remoteIP)) {
    echo '#!rl';
    exit;
}

// The name that is tested, for the lockout. '' until it is decoded.
$username = '';

/**
 * Read the original POST body, before Initiator::sanitizeItems() changes
 * the superglobals. Credentials in the query string can appear in access logs.
 */

try {
    /*
     * Through FOGBase::decodeCredential(), which is this decode lifted out so
     * Registration::_deployHost() can share it. The two validate the SAME
     * credential for the SAME caller, and them disagreeing was the bug:
     * _deployHost() ran the value through stripAndDecode(), whose closing
     * \Initiator::e() HTML-escapes it, so this endpoint answered '#!ok' for a
     * password registration then rejected as "Invalid Login".
     * Forums topic 18228.
     *
     * The false-is-not-base64 arm is kept exactly as it was, throwing before
     * LoginRateLimit::recordBad(), so invalid base64 does not count toward
     * the lockout.
     */
    $username = FOGCore::decodeCredential(
        filter_input(INPUT_POST, 'username', FILTER_UNSAFE_RAW)
    );
    if (false === $username) {
        throw new \Exception('#!il');
    }
    $password = FOGCore::decodeCredential(
        filter_input(INPUT_POST, 'password', FILTER_UNSAFE_RAW)
    );
    if (false === $password) {
        throw new \Exception('#!il');
    }
    $account = new User();
    if (!$account->passwordValidate($username, $password)) {
        LoginRateLimit::recordBad($remoteIP, (string)$username);
        throw new \Exception('#!il');
    }
    LoginRateLimit::clear($remoteIP, (string)$username);
    // A credential proved with no session behind it. passwordValidate()
    // records the refusals, including this endpoint's, but it cannot record
    // the acceptances: it is also the funnel for the web login form, where
    // establishSession() is what says a login happened. Here nothing
    // establishes anything, so this is the only place the success exists.
    //
    // ADR 0021 Context 1 counts this endpoint as one of the four login paths
    // FOG's own login files never covered.
    Audit::record(
        [
            'type' => Audit::LOGIN,
            'outcome' => Audit::ALLOWED,
            'subjectType' => 'user',
            'subjectLabel' => $account->get('name'),
            'createdBy' => $account->get('name'),
            'authSource' => 'ipxe',
            'renderable' => 1
        ]
    );
    echo '#!ok';
} catch (\Exception $e) {
    if ($e->getMessage() !== '#!il') {
        LoginRateLimit::recordBad($remoteIP, (string)$username);
    }
    echo $e->getMessage();
}
