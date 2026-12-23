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

use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Webhook\EntityEvents;
use FOG\Webhook\EventBody;
use FOG\Webhook\Matcher;
use FOG\Webhook\RetrySchedule;
use FOG\Webhook\SecretBox;
use FOG\Webhook\Signer;
use FOG\Webhook\Transport;
use FOG\Webhook\UrlGuard;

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
 * A pass has two steps. fanOut() writes one delivery row per matching
 * endpoint for each new event (Matcher decides who matches). drain() sends
 * the due deliveries: it checks the URL (UrlGuard), signs (Signer), sends
 * (Transport) and schedules the retry (RetrySchedule). A paused endpoint
 * still gets delivery rows, and drain() does not send them.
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
     * Runs on the main server only: it reads the webhook secrets and writes
     * the delivery rows (#2999).
     *
     * @var bool
     */
    protected static $masterOnly = true;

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
     * Seconds before an unchanged idle reason is repeated in the log. The
     * sleep is 10 seconds, so an unthrottled idle line would be 8,640 lines
     * a day (the reason FOGRetentionRunner throttles).
     *
     * @var int
     */
    const IDLE_REPEAT = 900;

    /**
     * Events fanned out, and deliveries sent, in one pass at most. A backlog
     * drains over several passes instead of one long pass.
     *
     * @var int
     */
    const MAX_PER_PASS = 100;

    /**
     * Seconds a pass may keep starting new sends. Each send can take up to
     * the 10 second timeout, and the first retry is 30 seconds away.
     *
     * @var int
     */
    const PASS_BUDGET = 45;

    /**
     * A test replaces the HTTP send with
     * callable(string $url, string $body, array $headers, string $address):
     * array{status, durationMs, body, error}. Null means Transport::send().
     *
     * @var callable|null
     */
    public static $send = null;

    /**
     * The last idle reason logged, and when.
     *
     * @var string|null
     */
    private $_lastIdle = null;

    /**
     * @var int
     */
    private $_lastIdleAt = 0;

    /**
     * Cycles that went by without a line since the last one was written.
     *
     * @var int
     */
    private $_idleSkipped = 0;

    /**
     * Where the last pass time is kept. The web UI reads this file to show
     * when the sender last ran. It is a file because globalSettings has no
     * way to create a row from code (setSetting() only updates), and the
     * installer owns the log directory for this daemon's account.
     *
     * @return string
     */
    public static function lastRunPath()
    {
        return rtrim(FOG_LOG_DIR, DS) . DS . 'webhooksender' . DS . 'lastrun';
    }

    /**
     * Logs a reason the cycle did no work, throttled to one line per
     * IDLE_REPEAT while the reason is unchanged.
     *
     * @param string $reason Why nothing happened.
     *
     * @return void
     */
    private function _logIdle($reason)
    {
        $now = self::niceDate()->getTimestamp();
        if ($reason === $this->_lastIdle
            && ($now - $this->_lastIdleAt) < self::IDLE_REPEAT
        ) {
            $this->_idleSkipped++;
            return;
        }
        self::outall(
            sprintf(
                ' * %s%s',
                $reason,
                (
                    $this->_idleSkipped > 0 ?
                    sprintf(
                        ' (%s %d %s)',
                        _('unchanged for'),
                        $this->_idleSkipped,
                        _('further cycles')
                    ) :
                    ''
                )
            )
        );
        $this->_lastIdle = $reason;
        $this->_lastIdleAt = $now;
        $this->_idleSkipped = 0;
    }

    /**
     * Service run.
     *
     * @return void
     */
    public function serviceRun()
    {
        // The time stamp is written before the gates: it answers "is the
        // daemon alive", and a disabled sender is alive.
        @file_put_contents(
            self::lastRunPath(),
            (string)self::niceDate()->getTimestamp(),
            LOCK_EX
        );
        // Two try blocks, as in RetentionRunner: "disabled" and "not the
        // master" are normal states and are throttled. A pass that threw is
        // a fault and is not.
        try {
            if ((int)self::getSetting('WEBHOOKSENDERGLOBALENABLED') < 1) {
                throw new \Exception(_('The webhook sender is globally disabled'));
            }
            // Called for the throw: it throws when this is not the master.
            $this->checkIfNodeMaster();
        } catch (\Exception $e) {
            $this->_logIdle($e->getMessage());
            return;
        }
        try {
            list($fanned, $sent) = self::runPass();
        } catch (\Throwable $e) {
            self::outall(
                sprintf(
                    ' * %s: %s',
                    _('The webhook sender pass failed'),
                    $e->getMessage()
                )
            );
            return;
        }
        if ($fanned > 0 || $sent > 0) {
            $this->_lastIdle = null;
            $this->_idleSkipped = 0;
            return;
        }
        $this->_logIdle(_('Nothing to send'));
    }

    /**
     * One pass: the fan-out, then the drain. serviceRun() calls it after its
     * gates, and a test calls it without them.
     *
     * This process lives for days. Role, permission and site edits made in
     * the UI must reach the owner checks, so the caches that Authorization
     * and SiteScope keep are dropped at the start of every pass
     * (SiteScope::forgetCaches() says daemons must). Without this a revoked
     * webhook.view keeps delivering.
     *
     * @return int[] [events fanned out, deliveries attempted]
     */
    public static function runPass()
    {
        Authorization::resetCache();
        SiteScope::forgetCaches();
        // The guard's own-address set is rebuilt once per pass, so a name
        // resolves once per pass and DNS edits reach a long-lived daemon.
        UrlGuard::resetCache();
        $fanned = self::fanOut();
        $sent = self::drain();
        // A self name that resolves to nothing adds no address to the guard
        // (it fails open). Say so once per pass, not once per URL.
        $unresolved = array_unique(UrlGuard::unresolvedNames());
        if ([] !== $unresolved) {
            self::outall(
                sprintf(
                    ' * %s: %s',
                    _('Webhook URL guard: these server names do not resolve and are not checked'),
                    implode(', ', $unresolved)
                )
            );
        }
        return [$fanned, $sent];
    }

    /**
     * Writes one delivery row per matching endpoint for each new event.
     *
     * @return int How many events were fanned out.
     */
    public static function fanOut()
    {
        $events = self::$DB->query(
            'SELECT `wevID`,`wevWireName`,`wevPayload`,`wevAudience`'
            . ' FROM `webhookEvents`'
            . " WHERE `wevFannedOut` = 0 AND `wevWireName` <> 'webhook.test'"
            . ' ORDER BY `wevID` LIMIT ' . self::MAX_PER_PASS
        )->fetch('', 'fetch_all')->get();
        if (!is_array($events) || [] === $events) {
            return 0;
        }
        $endpoints = self::$DB->query(
            'SELECT `wepID`,`wepOwnerID`,`wepEvents` FROM `webhookEndpoints`'
            . ' WHERE `wepEnabled` = 1 ORDER BY `wepID`'
        )->fetch('', 'fetch_all')->get();
        $endpoints = is_array($endpoints) ? $endpoints : [];
        // The owner answer is the same for every event on one host in one
        // pass, and it costs queries.
        $may = [];
        $next = self::niceDate()->format('Y-m-d H:i:s');
        $done = 0;
        foreach ($events as $event) {
            $payload = json_decode((string)$event['wevPayload'], true);
            $hostID = is_array($payload) ?
                ($payload['data']['hostID'] ?? null) :
                null;
            $wire = (string)$event['wevWireName'];
            foreach ($endpoints as $endpoint) {
                $list = json_decode((string)$endpoint['wepEvents'], true);
                if (!Matcher::eventMatches(is_array($list) ? $list : [], $wire)) {
                    continue;
                }
                // An image or snapin event has no host, so the key also
                // names the class and the object (#3216).
                $key = (int)$endpoint['wepOwnerID'] . ':'
                    . self::_objectKey($wire, $payload, $event['wevAudience'])
                    . ':' . (int)$hostID;
                if (!isset($may[$key])) {
                    $may[$key] = Matcher::ownerMayReceiveEvent(
                        (int)$endpoint['wepOwnerID'],
                        $wire,
                        is_array($payload) ? $payload : null,
                        $event['wevAudience']
                    );
                }
                if (!$may[$key]) {
                    continue;
                }
                // UNIQUE (event, endpoint) makes a second fan-out of the
                // same event a no-op, so a crash before the mark below is
                // safe. A paused endpoint still gets its row: it records,
                // and the drain does not send it.
                self::$DB->query(
                    'INSERT IGNORE INTO `webhookDeliveries`'
                    . ' (`wdlEventID`,`wdlEndpointID`,`wdlState`,'
                    . '`wdlAttempts`,`wdlNextAttempt`)'
                    . " VALUES (:ev, :ep, 'pending', 0, :at)",
                    [],
                    [
                        ':ev' => (int)$event['wevID'],
                        ':ep' => (int)$endpoint['wepID'],
                        ':at' => $next
                    ]
                );
            }
            self::$DB->query(
                'UPDATE `webhookEvents` SET `wevFannedOut` = 1'
                . ' WHERE `wevID` = :ev',
                [],
                [':ev' => (int)$event['wevID']]
            );
            $done++;
        }
        return $done;
    }

    /**
     * Sends the due deliveries.
     *
     * @return int How many deliveries were attempted.
     */
    public static function drain()
    {
        $now = self::niceDate()->format('Y-m-d H:i:s');
        $due = self::$DB->query(
            'SELECT d.`wdlID`,d.`wdlAttempts`,d.`wdlEndpointID`,'
            . 'e.`wevUuid`,e.`wevWireName`,e.`wevPayload`,e.`wevAudience`,'
            . 'p.`wepOwnerID`,p.`wepURL`,p.`wepSecretEnc`,p.`wepPrevSecretEnc`,'
            . 'p.`wepPrevSecretExpires`,p.`wepApiVersion`'
            . ' FROM `webhookDeliveries` d'
            . ' JOIN `webhookEvents` e ON e.`wevID` = d.`wdlEventID`'
            . ' JOIN `webhookEndpoints` p ON p.`wepID` = d.`wdlEndpointID`'
            . " WHERE d.`wdlState` = 'pending' AND d.`wdlNextAttempt` <= :now"
            . ' AND p.`wepEnabled` = 1 AND p.`wepPaused` = 0'
            . ' ORDER BY d.`wdlNextAttempt`, d.`wdlID`'
            . ' LIMIT ' . self::MAX_PER_PASS,
            [],
            [':now' => $now]
        )->fetch('', 'fetch_all')->get();
        if (!is_array($due) || [] === $due) {
            return 0;
        }
        $started = time();
        $attempted = 0;
        // Endpoints that could not decrypt (logged once) or that did not
        // answer (not tried again this pass).
        $logged = [];
        $skip = [];
        // Endpoints paused during this pass (the due list was read before
        // the pause) and the owner answers, one per owner and host.
        $paused = [];
        $may = [];
        foreach ($due as $row) {
            $endpointID = (int)$row['wdlEndpointID'];
            if (isset($skip[$endpointID])) {
                continue;
            }
            // A pause in this pass stops the sends that were already
            // queued. The delivery stays pending for a resume.
            if (isset($paused[$endpointID])) {
                continue;
            }
            if (time() - $started >= self::PASS_BUDGET) {
                break;
            }
            try {
                // Fail closed: the owner is checked again at send time,
                // because the fan-out may be minutes or retries old.
                $host = self::_hostOf($row);
                $key = (int)$row['wepOwnerID'] . ':' . $row['wevWireName']
                    . ':' . $host . ':' . self::_objectKey(
                        (string)$row['wevWireName'],
                        json_decode((string)$row['wevPayload'], true),
                        $row['wevAudience']
                    );
                if (!isset($may[$key])) {
                    $may[$key] = self::_ownerMay($row);
                }
                if (!$may[$key]) {
                    self::_refuseOwner($row);
                    $attempted++;
                    continue;
                }
                $result = self::_deliver($row, $logged);
            } catch (\Throwable $e) {
                self::outall(
                    sprintf(
                        ' * %s %d: %s',
                        _('Webhook delivery failed to run for delivery'),
                        (int)$row['wdlID'],
                        $e->getMessage()
                    )
                );
                continue;
            }
            if (null === $result) {
                // Not attempted: the secret will not decrypt.
                $skip[$endpointID] = true;
                continue;
            }
            $attempted++;
            if ($result['transportFailed']) {
                $skip[$endpointID] = true;
            }
            if ($result['paused']) {
                $paused[$endpointID] = true;
            }
        }
        return $attempted;
    }

    /**
     * The host id in a delivery row's event payload, as text.
     *
     * @param array $row The delivery row from drain().
     *
     * @return string The host id, or '' for a hostless event.
     */
    private static function _hostOf(array $row)
    {
        $payload = json_decode((string)$row['wevPayload'], true);
        $host = is_array($payload) ? ($payload['data']['hostID'] ?? null) : null;
        return null === $host ? '' : (string)(int)$host;
    }

    /**
     * The class and id of the object of a host, image or snapin event, for
     * the owner-answer cache key. Empty for any other event. A `*.deleted`
     * event also names its stored audience, because the answer depends on it.
     *
     * @param string      $wire     The wire name.
     * @param mixed       $payload  The decoded payload.
     * @param string|null $audience The wevAudience column.
     *
     * @return string For example image:12.
     */
    private static function _objectKey($wire, $payload, $audience = null)
    {
        $subject = EntityEvents::subjectOf((string)$wire, $payload);
        if (null === $subject) {
            return '';
        }
        return $subject[0] . ':' . $subject[1] . (
            EntityEvents::isDeleted((string)$wire)
                ? ':' . md5((string)$audience)
                : ''
        );
    }

    /**
     * May the endpoint's owner still receive this delivery's event.
     *
     * @param array $row The delivery row from drain().
     *
     * @return bool
     */
    private static function _ownerMay(array $row)
    {
        $payload = json_decode((string)$row['wevPayload'], true);
        return Matcher::ownerMayReceiveEvent(
            (int)$row['wepOwnerID'],
            (string)$row['wevWireName'],
            is_array($payload) ? $payload : null,
            $row['wevAudience']
        );
    }

    /**
     * Ends a delivery whose owner may no longer receive it. It is recorded
     * as an attempt with a reason, set dead, and is not counted toward the
     * endpoint's pause: the endpoint did nothing wrong.
     *
     * @param array $row The delivery row from drain().
     *
     * @return void
     */
    private static function _refuseOwner(array $row)
    {
        self::$DB->query(
            'INSERT INTO `webhookAttempts` (`watDeliveryID`,`watTime`,'
            . '`watStatus`,`watDurationMs`,`watResponse`,`watError`)'
            . ' VALUES (:d, :t, 0, 0, NULL, :e)',
            [],
            [
                ':d' => (int)$row['wdlID'],
                ':t' => self::niceDate()->format('Y-m-d H:i:s'),
                ':e' => _('owner may no longer receive this event')
            ]
        );
        self::_setDelivery(
            (int)$row['wdlID'],
            'dead',
            (int)$row['wdlAttempts'] + 1,
            null
        );
    }

    /**
     * The signing secrets for one endpoint: the current one first, then the
     * previous one while its expiry is in the future.
     *
     * @param array $row The delivery row from drain().
     *
     * @return string[]|null Null when the current secret will not decrypt.
     */
    private static function _secrets(array $row)
    {
        $current = SecretBox::decrypt($row['wepSecretEnc']);
        if (null === $current) {
            return null;
        }
        $secrets = [$current];
        $expires = (string)$row['wepPrevSecretExpires'];
        $prev = (string)$row['wepPrevSecretEnc'];
        if ('' !== $prev && '' !== $expires
            && $expires > self::niceDate()->format('Y-m-d H:i:s')
        ) {
            $old = SecretBox::decrypt($prev);
            if (null !== $old) {
                $secrets[] = $old;
            }
        }
        return $secrets;
    }

    /**
     * Makes one attempt for one delivery and records it.
     *
     * @param array $row    The delivery row from drain().
     * @param array $logged Endpoint ids already logged this pass, by ref.
     *
     * @return array|null Null when no attempt was made.
     */
    private static function _deliver(array $row, array &$logged)
    {
        $endpointID = (int)$row['wdlEndpointID'];
        $secrets = self::_secrets($row);
        if (null === $secrets) {
            // The key file is missing or the secret is not readable. Leave
            // the delivery pending and do not count an attempt: the fault
            // is ours, not the endpoint's. Once per endpoint per pass.
            if (!isset($logged[$endpointID])) {
                $logged[$endpointID] = true;
                self::outall(
                    sprintf(
                        ' * %s %d',
                        _('Webhook secret cannot be read for endpoint'),
                        $endpointID
                    )
                );
            }
            return null;
        }
        $body = EventBody::of((string)$row['wevPayload'], (string)$row['wepApiVersion']);
        $eventID = (string)$row['wevUuid'];
        $verdict = UrlGuard::check((string)$row['wepURL']);
        if ($verdict['ok']) {
            $timestamp = self::niceDate()->getTimestamp();
            $headers = [
                'Content-Type: application/json',
                'X-FOG-Event: ' . $row['wevWireName'],
                'X-FOG-Delivery: ' . $eventID,
                'X-FOG-Timestamp: ' . $timestamp,
                'X-FOG-Signature: '
                . Signer::header($secrets, $timestamp, $eventID, $body)
            ];
            $send = null === self::$send ?
                [Transport::class, 'send'] :
                self::$send;
            $out = call_user_func(
                $send,
                (string)$row['wepURL'],
                $body,
                $headers,
                $verdict['addresses'][0]
            );
        } else {
            // A guard refusal counts as a failed attempt. The address may
            // have changed since the create, and the delivery log should
            // say why nothing was sent.
            $out = [
                'status' => 0,
                'durationMs' => 0,
                'body' => '',
                'error' => $verdict['reason']
            ];
        }
        $status = (int)$out['status'];
        $ok = $status >= 200 && $status < 300;
        $paused = false;
        // The answer body is kept for a non-2xx answer only (ADR 0051).
        $snippet = null;
        if (!$ok && '' !== (string)$out['body']) {
            $snippet = self::_text(substr((string)$out['body'], 0, 1024));
        }
        $attempts = (int)$row['wdlAttempts'] + 1;
        $when = self::niceDate();
        self::$DB->query(
            'INSERT INTO `webhookAttempts` (`watDeliveryID`,`watTime`,'
            . '`watStatus`,`watDurationMs`,`watResponse`,`watError`)'
            . ' VALUES (:d, :t, :s, :ms, :r, :e)',
            [],
            [
                ':d' => (int)$row['wdlID'],
                ':t' => $when->format('Y-m-d H:i:s'),
                ':s' => $status,
                ':ms' => (int)$out['durationMs'],
                ':r' => $snippet,
                ':e' => substr(self::_text((string)$out['error']), 0, 255)
            ]
        );
        if ($ok) {
            self::_setDelivery((int)$row['wdlID'], 'delivered', $attempts, null);
            self::$DB->query(
                'UPDATE `webhookEndpoints` SET `wepDeadCount` = 0'
                . ' WHERE `wepID` = :ep',
                [],
                [':ep' => $endpointID]
            );
        } else {
            $delay = RetrySchedule::delayAfter($attempts);
            if (null === $delay) {
                self::_setDelivery((int)$row['wdlID'], 'dead', $attempts, null);
                $paused = self::_countDead($endpointID);
            } else {
                $at = clone $when;
                $at->modify('+' . $delay . ' seconds');
                self::_setDelivery(
                    (int)$row['wdlID'],
                    'pending',
                    $attempts,
                    $at->format('Y-m-d H:i:s')
                );
            }
        }
        // Event name and delivery id only: no header value, no signature,
        // no secret and no URL (a URL can carry a token in its query).
        self::outall(
            sprintf(
                ' * %s %s %s: %s',
                $row['wevWireName'],
                $eventID,
                _('webhook attempt'),
                $ok ? _('delivered') : _('failed')
            )
        );
        return ['transportFailed' => 0 === $status, 'paused' => $paused];
    }

    /**
     * Saves a delivery's state.
     *
     * @param int         $id       The delivery.
     * @param string      $state    pending, delivered or dead.
     * @param int         $attempts The attempts made.
     * @param string|null $next     The next attempt time, or null.
     *
     * @return void
     */
    private static function _setDelivery($id, $state, $attempts, $next)
    {
        self::$DB->query(
            'UPDATE `webhookDeliveries` SET `wdlState` = :st,'
            . ' `wdlAttempts` = :n, `wdlNextAttempt` = :nx'
            . ' WHERE `wdlID` = :id',
            [],
            [':st' => $state, ':n' => $attempts, ':nx' => $next, ':id' => $id]
        );
    }

    /**
     * Counts a dead delivery against its endpoint and pauses the endpoint
     * at the limit.
     *
     * @param int $endpointID The endpoint.
     *
     * @return bool True when this call paused the endpoint.
     */
    private static function _countDead($endpointID)
    {
        self::$DB->query(
            'UPDATE `webhookEndpoints` SET `wepDeadCount` = `wepDeadCount` + 1'
            . ' WHERE `wepID` = :ep',
            [],
            [':ep' => $endpointID]
        );
        $read = self::$DB->query(
            'SELECT `wepDeadCount` FROM `webhookEndpoints` WHERE `wepID` = :ep',
            [],
            [':ep' => $endpointID]
        )->fetch('', 'fetch_all')->get();
        $count = (int)($read[0]['wepDeadCount'] ?? 0);
        if ($count >= RetrySchedule::PAUSE_AT) {
            self::$DB->query(
                'UPDATE `webhookEndpoints` SET `wepPaused` = 1'
                . ' WHERE `wepID` = :ep',
                [],
                [':ep' => $endpointID]
            );
            self::outall(
                sprintf(
                    ' * %s %d',
                    _('Webhook endpoint paused after 50 dead deliveries'),
                    $endpointID
                )
            );
            return true;
        }
        return false;
    }

    /**
     * Text safe for a utf8mb3 column: invalid bytes and four byte
     * characters become "?". An endpoint can answer with anything.
     *
     * @param string $text The text.
     *
     * @return string
     */
    private static function _text($text)
    {
        $text = (string)mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        return (string)preg_replace('/[\x{10000}-\x{10FFFF}]/u', '?', $text);
    }
}
