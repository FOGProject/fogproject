<?php

namespace FOG\Agent;

/**
 * Supplies the monotonic clock only in the peer-approval test process.
 * The signer still runs and generates the certificate in its temporary directory.
 */
final class PeerApprovalTestClock
{
    public static int $now = 1000000000;
    public static int $signingTime = 0;
}

function hrtime(bool $asNumber = false)
{
    return $asNumber ? PeerApprovalTestClock::$now : \hrtime(false);
}

function exec(string $command, &$output = null, &$status = null)
{
    $result = \exec($command, $output, $status);
    if (false !== strpos($command, '/bin/fog-sign-node-cert')) {
        PeerApprovalTestClock::$now += PeerApprovalTestClock::$signingTime;
    }
    return $result;
}
