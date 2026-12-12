<?php
/**
 * Sends the signed webhook requests.
 *
 * PHP version 7.4+
 *
 * @category WebhookSender
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Service;

/**
 * Sends the signed webhook requests.
 *
 * ADR 0051 section 6. A daemon of its own, named for its job as
 * FOGRetentionRunner is named for retention, so "is the sender running" is a
 * question `systemctl status` can answer. It runs as the web user, not root:
 * it needs a database connection, the webhook key file and outbound network.
 * The User=/Group= lines in the unit file enforce that, and
 * installInitScript() fills them in.
 *
 * The loop sleep must stay under the 30 second first retry, so the retry
 * schedule is not rounded up. That is why FOGPluginRunner, with its 60 second
 * floor, is not the host.
 *
 * This class holds the service shell: the settings, the log file and the
 * sleep. The pass itself (fan-out, the URL guard, signing, sending, retries)
 * is filled in by the sender slice.
 *
 * @category WebhookSender
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class WebhookSender extends FOGService
{
    /**
     * Where to get the service's sleeptime.
     *
     * @var string
     */
    public static $sleeptime = 'WEBHOOKSENDERSLEEPTIME';

    /**
     * Fallback sleep when the globalSetting above is unset. Under 30, the
     * first retry delay.
     *
     * @var int
     */
    public static $sleepdefault = 10;

    /**
     * Initializes the WebhookSender class.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
        $senderkeys = [
            'WEBHOOKSENDERDEVICEOUTPUT',
            'WEBHOOKSENDERLOGFILENAME',
            self::$sleeptime
        ];
        list(
            $dev,
            $log,
            $zzz
        ) = self::getSetting($senderkeys);
        // Its own sub-directory of the service log path, for the reason
        // FOGRetentionRunner's is: wlog() rotates by rename() and unlink(),
        // which need write on the DIRECTORY, and the top level belongs to
        // the root daemons. FOGLogPaths::FOG_SUBDIRS carries the same name
        // and is what makes the file reachable from the log viewer.
        $logdir = sprintf(
            '%swebhooksender%s',
            (
                self::$logpath ?
                self::$logpath :
                FOG_LOG_DIR . DS
            ),
            DS
        );
        // Best effort. The installer creates and chowns this, and this
        // daemon cannot create it as root the way the root daemons could.
        if (!is_dir($logdir)) {
            @mkdir($logdir, 0755, true);
        }
        static::$log = sprintf(
            '%s%s',
            $logdir,
            (
                $log ?
                $log :
                'fogwebhooksender.log'
            )
        );
        static::$dev = (
            $dev ?
            $dev :
            '/dev/tty3'
        );
        static::$zzz = (
            $zzz ?
            $zzz :
            self::$sleepdefault
        );
    }

    /**
     * Service run.
     *
     * @return void
     */
    public function serviceRun()
    {
        // The sender pass is filled in by the sender slice.
    }
}
