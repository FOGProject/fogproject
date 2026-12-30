<?php
/**
 * Agent routes: enrollment and its review, polling and results, token mint and revoke, and peer approval.
 *
 * Split out of Route (ADR 0066). Route keeps the public entry points
 * and the per-request state; this class holds the code.
 *
 * PHP version 7.4+
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Items\Host;
use FOG\Net\FirmwareCache;
use FOG\Net\ReportToken;
use FOG\TaskHandling\FosProgress;
use FOG\TaskHandling\TaskHealth;
use FOG\Util\UpdateInformation;
use FOG\Util\SharedSettings;

/**
 * Agent routes: enrollment and its review, polling and results, token mint and revoke, and peer approval.
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class RouteAgent extends FOGBase
{
    /**
     * The most entries kept of each list that has no limit of its own in the
     * class that reads it. No real computer has so many. The MAC addresses
     * and the warnings are stored in one text column of the enrollment.
     */
    const MAX_FEATURES = 256;
    const MAX_MACS = 3000;
    const MAX_WARNINGS = 256;

    /**
     * The JSON body of an agent, with its long lists cut.
     *
     * Not a refusal: a list that is too long must not stop a computer from
     * its enrollment or its check-in.
     *
     * @return array
     */
    private static function _agentBody()
    {
        $body = (array)RouteRequest::_jsonBody();
        self::_keepFirst($body, 'features', self::MAX_FEATURES);
        if (is_array($body['identity'] ?? null)) {
            self::_keepFirst($body['identity'], 'macs', self::MAX_MACS);
            self::_keepFirst($body['identity'], 'warnings', self::MAX_WARNINGS);
        }

        return $body;
    }
    /**
     * Keeps the first entries of one list and logs that it was cut.
     *
     * @param array  $from  The array that holds the list.
     * @param string $key   The key of the list.
     * @param int    $limit The most entries.
     *
     * @return void
     */
    private static function _keepFirst(array &$from, $key, $limit)
    {
        if (!is_array($from[$key] ?? null) || count($from[$key]) <= $limit) {
            return;
        }
        $from[$key] = array_slice($from[$key], 0, $limit);
        self::logFaultOnce(
            sprintf('FOG agent at %s: only the first %d entries of %s are used', self::$remoteaddr, $limit, $key)
        );
    }
    /**
     * fog-agent enrollment, protocol v1.
     *
     * Public: the agent is asking for the credential it would otherwise
     * present. Everything that decides lives in FOG\Agent\Enrollment; this
     * only moves bytes. The status codes are the contract the agent was
     * written against (its docs/design/protocol-v1.md): 200 issued, 202
     * pending, 403 denied, 426 wrong protocol.
     *
     * @return array [int $httpStatus, array $body]
     */
    public static function agentEnroll()
    {
        $remoteIP = filter_var((string)self::$remoteaddr, FILTER_VALIDATE_IP)
            ? (string)self::$remoteaddr
            : '';
        try {
            list($code, $payload) = \FOG\Agent\Enrollment::handle(self::_agentBody(), $remoteIP);
        } catch (\RuntimeException $e) {
            // A refusal the handler throws: 400, 403 or 409 as thrown.
            $thrown = (int)$e->getCode();
            $status = in_array($thrown, [400, 403, 409], true) ? $thrown : HTTPResponseCodes::HTTP_BAD_REQUEST;
            return [
                $status,
                ['status' => 'error', 'reason' => self::_agentMessage($e, $status)]
            ];
        }
        return [$code, $payload];
    }
    /**
     * The directory features this server's enroll route understands.
     *
     * Public and read-only, so an agent can probe before it enrolls.
     *
     * @return string[]
     */
    public static function agentFeatures()
    {
        return [\FOG\Agent\MachineIdentity::FEATURE, \FOG\Agent\DirectoryOperation::FEATURE];
    }
    /**
     * fog-agent's claim of one planned directory operation.
     *
     * Returns the join credential only after the claim commits, so one
     * plan releases it once.
     *
     * @return array [int $httpStatus, array $body]
     */
    public static function agentRejoinStart()
    {
        try {
            $answer = \FOG\Agent\DirectoryRejoin::start(Route::$agentHost, self::_agentBody());
            return [200, $answer];
        } catch (\RuntimeException $e) {
            return [self::_agentErrorCode($e), ['status' => 'blocked', 'reason' => self::_agentMessage($e)]];
        }
    }
    /**
     * fog-agent's check that its live identity still resolves to its host.
     *
     * @return array [int $httpStatus, array $body]
     */
    public static function agentIdentityCheck()
    {
        try {
            $answer = \FOG\Agent\MachineIdentity::check(Route::$agentHost, self::_agentBody());
            return ['ok' === $answer['status'] ? 200 : 409, $answer];
        } catch (\RuntimeException $e) {
            return [self::_agentErrorCode($e), ['status' => 'blocked', 'reason' => self::_agentMessage($e)]];
        }
    }
    /**
     * POST /fos/v1/task/progress: imaging progress from FOS, as numbers.
     *
     * The body is JSON: mac, fogreporttoken and the fields
     * FosProgress::parse() reads. The host is found by the MAC, and the
     * post must carry the report token of its task (#2549), as the report
     * endpoints do. Only a registered host has that token: a hostless task
     * keeps posting to service/progress.php.
     * A deployment with a negotiated transfer can also report a segment
     * boundary without measurements.
     *
     * Answers 200 {"status":"ok"}, or a Problem: 401 auth.unauthenticated
     * (unknown host, no task, or a bad token), 409 request.conflict (the
     * task is not an imaging task, or its image is not valid) or 422
     * validation.failed (a bad field, named in the detail).
     *
     * @return array
     */
    public static function fosTaskProgress()
    {
        // A machine entry point, declared as service/progress.php declares
        // it: the caller is FOS, which has no user.
        if (!defined('FOG_MACHINE_REQUEST')) {
            define('FOG_MACHINE_REQUEST', true);
        }
        $body = RouteRequest::_jsonBody();
        $refuse = function (int $status, string $code, string $reason) {
            return RouteProblem::coded($status, $code, $reason);
        };
        $mac = is_string($body['mac'] ?? null) ? $body['mac'] : '';
        $token = is_string($body['fogreporttoken'] ?? null) ? $body['fogreporttoken'] : '';
        try {
            self::getHostItem(false, false, false, false, false, $mac);
        } catch (\Exception $e) {
            throw $refuse(HTTPResponseCodes::HTTP_UNAUTHORIZED, 'auth.unauthenticated', 'Unknown host');
        }
        $reason = ReportToken::refusal(self::$Host, $token);
        if ('' !== $reason) {
            throw $refuse(HTTPResponseCodes::HTTP_UNAUTHORIZED, 'auth.unauthenticated', $reason);
        }
        $Task = self::$Host->get('task');
        if (!($Task->isDeploy() || $Task->isCapture())) {
            throw $refuse(HTTPResponseCodes::HTTP_CONFLICT, 'request.conflict', 'The task is not an imaging task');
        }
        if (!$Task->getImage()->isValid()) {
            throw $refuse(HTTPResponseCodes::HTTP_CONFLICT, 'request.conflict', 'Invalid image');
        }
        $event = null;
        if (array_key_exists('transfer', $body)) {
            $event = TaskHealth::parse($body['transfer']);
            if (null === $event || $Task->isCapture() || $Task->isDebug()) {
                throw $refuse(HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY, 'validation.failed', 'Invalid transfer event');
            }
        }
        $report = null;
        $measurements = ['bytes_done', 'bytes_total', 'rate_bps', 'elapsed_s', 'remaining_s', 'percent',
            'link_mbps', 'partition_bytes'];
        if (null === $event || array_intersect($measurements, array_keys($body))) {
            $report = FosProgress::parse($body);
            if (is_string($report)) {
                throw $refuse(HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY, 'validation.failed', $report);
            }
        }
        if (null !== $event) {
            TaskHealth::record($Task, $token, $event, $report, (int)($_SERVER['REQUEST_TIME'] ?? time()));
        } elseif (null !== $report) {
            FosProgress::apply($Task, $report);
        }

        return ['status' => 'ok'];
    }
    /**
     * fog-agent's poll: "I am here, this version; anything for me?"
     *
     * The hard floor of protocol 1 (design 0001 5.1). Records the check-in
     * and answers with what this server can do, so a feature the server
     * lacks is simply not listed and the agent leaves it idle. Nothing
     * secret rides this answer. Written through the manager rather than
     * Host::save() because a save re-writes the MAC association on every
     * call, and this is called every few minutes by every host.
     *
     * @return array [int $httpStatus, array $body]
     */
    public static function agentPoll()
    {
        $Host = Route::$agentHost;
        $body = self::_agentBody();
        try {
            \FOG\Agent\DirectoryRejoin::beforePoll($Host, $body);
        } catch (\RuntimeException $e) {
            return [self::_agentErrorCode($e), ['status' => 'blocked', 'reason' => self::_agentMessage($e)]];
        }
        // Canonical form on the way in: the agent stamps itself from the
        // release tag and so reports `v0.1.6`, while every version the
        // server is given is written `0.1.6`. Storing the spelling the
        // agent used split the dashboard's version card in two and left
        // reconcile() comparing `v0.1.6` with `0.1.6` forever.
        $version = \FOG\Agent\Update::normalize(
            substr(
                preg_replace('/[^A-Za-z0-9.+_-]/', '', (string)($body['agent_version'] ?? '')),
                0,
                50
            )
        );
        $fields = ['agentCheckin' => self::niceDate()->format('Y-m-d H:i:s')];
        if ('' !== $version) {
            $fields['agentVersion'] = $version;
            // In memory as well. The update below writes the row, not this
            // object, and Latest mode resolves from the running version: on
            // the poll right after an update, a stale one could name a
            // version below the one the agent now runs.
            $Host->set('agentVersion', $version);
        }
        // Close the update loop on the poll rather than only on a result
        // report (design 0015 section 12). Arrival is the common case and it
        // is silent: an agent that updated successfully says so once, then
        // simply keeps polling as the new version, and nothing else would
        // ever turn the column green. This also puts a host back to "not
        // asked" when its desired version is withdrawn, so a refusal from a
        // rollout that was called off does not sit on the list forever.
        $state = \FOG\Agent\Update::reconcile(
            $Host,
            '' !== $version ? $version : (string)$Host->get('agentVersion')
        );
        if ($state !== (string)$Host->get('agentUpdateState')) {
            $fields['agentUpdateState'] = $state;
        }
        // Through the seat: it writes this OS's row and mirrors it to the
        // host, so a second OS's poll never overwrites this OS's version.
        // Liveness and IP are host facts, written the way the legacy client
        // writes them, so the Hosts Overview and PingHosts see an agent host
        // as up. They ride the seat's one host write: a second update here
        // would double the host-row writes on the busiest client path.
        \FOG\Agent\Seat::record($Host, $fields, Host::checkinFields());
        // The machine's own name, when the admin opted in. Before desired(),
        // so the answer below carries the new name. Never fails the poll.
        \FOG\Agent\ReportedName::apply($Host, (array)$body);
        $desired = \FOG\Agent\State::desired(
            $Host,
            $body,
            (string)filter_input(INPUT_SERVER, 'REMOTE_ADDR')
        );
        $answer = [
            'status' => 'ok',
            'protocol' => \FOG\Agent\Enrollment::PROTOCOL,
            'host' => [
                'id' => (int)$Host->get('id'),
                'name' => (string)$Host->get('name'),
            ],
            // The revision of the host's desired state. Opaque to the
            // agent: compared for equality with what it applied, never
            // parsed (protocol-v1.md), so how it is computed can change.
            'revision' => $desired['revision'],
            // The same check-in setting the legacy client obeys, so an
            // admin tunes both from one place. It was a fixed 300, which
            // made a reboot task wait up to five minutes (fog-agent#22).
            // The agent keeps its own default when this is not positive.
            'poll_interval' => (int)self::getSetting('FOG_CLIENT_CHECKIN_TIME'),
            'server_time' => self::niceDate()->format('c'),
        ];
        // The state rides the answer only when what the agent applied is
        // not current, or when it asked (a drift check wants the set
        // without the revision having moved). Same computation either
        // way; what changes is what goes on the wire.
        $applied = (string)($body['applied_revision'] ?? '');
        if ($applied !== $desired['revision'] || !empty($body['want_state'])) {
            $answer['state'] = $desired;
        }
        // Facts travel the other way on the same route (design 0006): the
        // request may carry what the host observed, and the answer says
        // which kinds the server still has nothing for. A bad block fails
        // this call and no other -- the agent retries, and meanwhile the
        // host has still checked in above.
        try {
            $answer += \FOG\Agent\State::facts($Host, $body);
            $answer += \FOG\Agent\State::sessions($Host, $body);
            // Only the directory seat gets the directory blocks, and only it
            // may note a blocked reason on the shared row (design 0019).
            if (\FOG\Agent\MachineIdentity::requested($body)
                && \FOG\Agent\Seat::isDirectorySeat($Host)
            ) {
                try {
                    $answer['directory_rejoin'] = \FOG\Agent\DirectoryRejoin::plan($Host, $body);
                } catch (\RuntimeException $rejoinError) {
                    // plan() reads the database, so a PDOException lands here
                    // too. _agentMessage() keeps a deliberate refusal's reason
                    // and swaps driver text, or a 5xx such as a failed seat
                    // query, for the generic sentence and a log line, both for
                    // the agent's body and for the row the UI shows (ADR 0049
                    // rule 5). No code passed: the exception's own code decides.
                    $rejoinReason = self::_agentMessage($rejoinError);
                    // Only a host with directory membership on has a row to note it on.
                    if ($Host->get('useAD')) {
                        \FOG\Agent\DirectoryRejoin::blocked($Host, $rejoinReason);
                    }
                    $answer['directory_rejoin'] = ['phase' => 'blocked', 'reason' => $rejoinReason];
                }
                if (\FOG\Agent\DirectoryOperation::requested($body)) {
                    $answer['directory_check'] = \FOG\Agent\DirectoryOperation::check($Host);
                    try {
                        $directorySaved = \FOG\Agent\DirectoryRejoin::settings($Host);
                        $answer['directory_hold'] = !empty($directorySaved['state']['placement_hold']);
                    } catch (\RuntimeException $holdError) {
                        // Unreadable state: hold placement rather than fail the poll.
                        $answer['directory_hold'] = true;
                    }
                }
            }
        } catch (\RuntimeException $e) {
            return [
                self::_agentErrorCode($e),
                ['status' => 'error', 'error' => self::_agentMessage($e)]
            ];
        }
        return [HTTPResponseCodes::HTTP_OK, $answer];
    }
    /**
     * fog-agent's report of what it did with one capability.
     *
     * @return array [int $httpStatus, array $body]
     */
    public static function agentResult()
    {
        $body = RouteRequest::_jsonBody();
        try {
            $outcome = \FOG\Agent\State::result(Route::$agentHost, (array)$body);
        } catch (\RuntimeException $e) {
            return [
                self::_agentErrorCode($e),
                ['status' => 'error', 'error' => self::_agentMessage($e)]
            ];
        }
        // An item report is answered with the server's reading of the
        // exit code against the return-code table; the agent acts on it.
        $answer = ['status' => 'ok'];
        if (null !== $outcome) {
            $answer['outcome'] = $outcome;
        }
        return [HTTPResponseCodes::HTTP_OK, $answer];
    }
    /**
     * fog-agent's payload: the bytes behind one thing under a capability,
     * today a snapin task's file. One route for every kind of payload:
     * the capability picks the class (Agent\State::PAYLOADS), which checks
     * the row is the host's own and streams (protocol-v1.md rule).
     *
     * @param string $capability the capability
     * @param int    $id         the row under it
     *
     * @return array|null [int $httpStatus, array $body], or null when the
     *                    payload class streamed the answer.
     */
    public static function agentPayload($capability, $id)
    {
        try {
            $class = \FOG\Agent\State::PAYLOADS[(string)$capability] ?? null;
            if (null === $class) {
                throw new \RuntimeException('capability has no payloads', 404);
            }
            $class::payload(Route::$agentHost, (int)$id);

            return null;
        } catch (\RuntimeException $e) {
            return [
                self::_agentErrorCode($e),
                ['status' => 'error', 'error' => self::_agentMessage($e)]
            ];
        }
    }
    /**
     * The HTTP status for an agent-side RuntimeException: its code when it
     * is one of the statuses these routes answer with, else 400. 500 is one
     * of them: a result that could not be stored must not read as a bad
     * request (forum 18340).
     *
     * @param \RuntimeException $e the exception
     *
     * @return int
     */
    private static function _agentErrorCode(\RuntimeException $e)
    {
        // A refused statement is the server's fault and worth retrying, not
        // a bad request. Its code is a SQLSTATE ('23000'), never an HTTP one.
        if ($e instanceof \PDOException) {
            return HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE;
        }
        $code = (int)$e->getCode();
        return in_array($code, [404, 409, 500, 503], true) ? $code : HTTPResponseCodes::HTTP_BAD_REQUEST;
    }
    /**
     * The message an agent route sends for a RuntimeException.
     *
     * The agent channel keeps its own body shape (ADR 0049 section 3), but
     * rule 5 still applies: at 500 and above the text can carry a helper's
     * raw output or a database message, and a \PDOException or an \Error is
     * internal at ANY status, so each goes to the log and the agent gets the
     * generic sentence.
     *
     * @param \Throwable $e    The exception.
     * @param int|null   $code The status being sent. Default: the one
     *                         _agentErrorCode() picks.
     *
     * @return string
     */
    private static function _agentMessage(\Throwable $e, $code = null)
    {
        if (null === $code) {
            $code = $e instanceof \RuntimeException
                ? self::_agentErrorCode($e)
                : HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
        }
        if ($code < 500 && !$e instanceof \PDOException && !$e instanceof \Error) {
            return $e->getMessage();
        }
        Problem::logInternal($e, 'agent');

        return Problem::genericText();
    }
    /**
     * fog-agent's certificate renewal, over the certificate being renewed.
     *
     * The gate has already bound the caller to a host; the body carries a
     * request for the same key and the answer is the enroll "issued" shape,
     * so the agent stores it exactly as it stored the first one. Refusals
     * are JSON with the reason: 400 for a request that is not for the bound
     * key, 503 when the signing helper is not available.
     *
     * @return array [int $httpStatus, array $body]
     */
    public static function agentRenew()
    {
        $Host = Route::$agentHost;
        $body = RouteRequest::_jsonBody();
        try {
            $cert = \FOG\Agent\Enrollment::renew($Host, (string)($body['csr_pem'] ?? ''));
        } catch (\RuntimeException $e) {
            $code = (int)$e->getCode();
            $code = $code >= 400 && $code <= 599 ? $code : HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
            return [
                $code,
                ['status' => 'error', 'error' => self::_agentMessage($e, $code)]
            ];
        }
        // Re-read: renew() wrote the new expiry through the manager.
        $Host = new Host((int)$Host->get('id'));
        return [
            HTTPResponseCodes::HTTP_OK,
            [
                'status' => 'issued',
                'host_id' => (int)$Host->get('id'),
                'certificate_pem' => $cert,
                'not_after' => (string)$Host->get('agentNotAfter')
            ]
        ];
    }
    /**
     * The pending fog-agent enrollments, for the admin's list.
     *
     * The CSR is left out: it is large and the admin decides on the
     * identity, the hostname and where the request came from, not on the
     * key bytes.
     *
     * A request bound to a host outside the caller's sites is left out, as
     * agentEnrollmentDecide() refuses it. A request with no host stays: no
     * site owns it yet.
     *
     * @return array
     */
    public static function agentEnrollments()
    {
        $pending = array_map(
            function ($row) {
                return (array)$row;
            },
            (array)Route::getList('agentenrollment', ['state' => 'pending'], 'AND', 'id')
        );
        $visible = array_flip(
            RouteEntityWrite::_visibleMembers('host', array_map('intval', array_column($pending, 'hostID')))
        );
        $rows = [];
        foreach ($pending as $row) {
            $hostID = (int)($row['hostID'] ?? 0);
            if ($hostID > 0 && !isset($visible[$hostID])) {
                continue;
            }
            $identity = json_decode((string)($row['identity'] ?? ''), true);
            $rows[] = [
                'id' => (int)($row['id'] ?? 0),
                'hostID' => (int)($row['hostID'] ?? 0),
                'conflictHosts' => self::_enrollmentConflictHosts($row, $identity),
                'hostname' => (string)($row['hostname'] ?? ''),
                'os' => (string)($row['os'] ?? ''),
                'arch' => (string)($row['arch'] ?? ''),
                'agentVersion' => (string)($row['agentVersion'] ?? ''),
                'remoteIP' => (string)($row['remoteIP'] ?? ''),
                'reason' => (string)($row['reason'] ?? ''),
                'fingerprint' => (string)($row['fingerprint'] ?? ''),
                'identity' => is_array($identity) ? $identity : [],
                'created' => (string)($row['created'] ?? ''),
                'updated' => (string)($row['updated'] ?? '')
            ];
        }
        return ['data' => $rows, 'msg' => _('success')];
    }
    /**
     * The other hosts an identity-conflict request names by MAC (forum
     * 18319), so the admin can see who the conflict is with before a
     * decision. The bound host is left out: the Host column shows it. So is
     * a host outside the caller's sites.
     *
     * @param array      $row      the enrollment row
     * @param array|null $identity the decoded identity the agent sent
     *
     * @return array of [id => int, name => string]
     */
    public static function _enrollmentConflictHosts(array $row, $identity)
    {
        if (\FOG\Agent\Enrollment::REASON_CONFLICT !== (string)($row['reason'] ?? '')) {
            return [];
        }
        $macs = is_array($identity) ? ($identity['macs'] ?? []) : [];
        $bound = (int)($row['hostID'] ?? 0);
        $hosts = [];
        $ids = RouteEntityWrite::_visibleMembers(
            'host',
            (array)\FOG\Agent\MachineIdentity::macHostIDs($macs)
        );
        foreach ($ids as $id) {
            if ($id !== $bound) {
                $hosts[] = ['id' => $id, 'name' => (string)(new Host($id))->get('name')];
            }
        }
        return $hosts;
    }
    /**
     * Approve or deny one pending fog-agent enrollment.
     *
     * Approving signs the stored request and binds the key to the host; the
     * agent collects the certificate on its next poll. Denying pins the key
     * as refused so its repeats are answered without re-deciding.
     *
     * @param int    $id     the enrollment row
     * @param string $action approve or deny
     *
     * @return array
     */
    public static function agentEnrollmentDecide($id, $action)
    {
        // Before the scope check: its answer would tell a hidden row from a
        // missing one.
        if (!in_array((string)$action, ['approve', 'deny'], true)) {
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                json_encode(['error' => _('unknown action')])
            );
        }
        $by = (string)self::$FOGUser->get('name');
        // An enrollment is bound to a host: one out of the caller's sites is
        // not theirs to decide (site scope). 404, as delete(). A plugin can
        // also hide the enrollment itself (#4153).
        try {
            RouteEntityWrite::_assertReferencesInScope('agentenrollment', [$id]);
            RouteEntityWrite::_assertReferencesInScope(
                'host',
                RouteTasking::rowHostIDs('agentenrollment', [$id])
            );
        } catch (\Exception $e) {
            // One answer for a hidden and a missing enrollment.
            if (HTTPResponseCodes::HTTP_NOT_FOUND === (int)$e->getCode()) {
                throw RouteProblem::runtime(new \RuntimeException('no such enrollment', 404));
            }
            throw RouteProblem::caught($e);
        }
        try {
            $Row = 'approve' === (string)$action
                ? \FOG\Agent\Enrollment::approve((int)$id, $by)
                : \FOG\Agent\Enrollment::deny((int)$id, $by);
        } catch (\RuntimeException $e) {
            throw RouteProblem::runtime($e);
        }
        return [
            'id' => (int)$Row->get('id'),
            'hostID' => (int)$Row->get('hostID'),
            'state' => (string)$Row->get('state'),
            'msg' => _('success')
        ];
    }
    /**
     * Removes one agent seat of a host. The agent's key stops
     * authenticating, and its enrollment row waits for an admin.
     *
     * @param int $id the host
     *
     * @return array
     */
    public static function agentSeatRemove($id)
    {
        $body = RouteRequest::_jsonBody();
        // The OS must be sent, as a string. An empty string names the seat a
        // migration left blank. A missing key or a non-string is refused.
        if (!isset($body['os']) || !is_string($body['os'])) {
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(['error' => _('os is required, as a string')])
            );
        }
        // The host must be one this caller can see (site scope).
        if (!count(Route::getIds('host', ['id' => (int)$id], 'id'))) {
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound('host')
            );
        }
        // Plugin OBJECT_SCOPE_CHECK listeners are consulted here.
        Authorization::assertApiObjectScope('host', (int)$id);
        try {
            \FOG\Agent\Seat::remove(
                (int)$id,
                $body['os'],
                (string)self::$FOGUser->get('name')
            );
        } catch (\RuntimeException $e) {
            throw RouteProblem::runtime($e);
        }
        return ['hostID' => (int)$id, 'msg' => _('success')];
    }
    /**
     * The enrollment tokens, for the admin's list. Never the hash.
     *
     * @return array
     */
    public static function agentTokens()
    {
        return ['data' => \FOG\Agent\Token::rows(), 'msg' => _('success')];
    }
    /**
     * Mints an enrollment token. The token is in this answer and nowhere
     * else, ever: only its hash is stored.
     *
     * @return array
     */
    public static function agentTokenMint()
    {
        $body = RouteRequest::_jsonBody();
        try {
            $minted = \FOG\Agent\Token::mint(
                (string)($body['name'] ?? ''),
                (int)($body['uses'] ?? 1),
                (string)($body['expires'] ?? ''),
                (string)self::$FOGUser->get('name')
            );
        } catch (\RuntimeException $e) {
            throw RouteProblem::runtime($e);
        }
        return [
            'id' => (int)$minted['row']->get('id'),
            'name' => (string)$minted['row']->get('name'),
            'token' => $minted['token'],
            'expires' => (string)$minted['row']->get('expires'),
            'msg' => _('success')
        ];
    }
    /**
     * Revokes an enrollment token.
     *
     * @param int $id the token row
     *
     * @return array
     */
    public static function agentTokenRevoke($id)
    {
        try {
            \FOG\Agent\Token::revoke((int)$id, (string)self::$FOGUser->get('name'));
        } catch (\RuntimeException $e) {
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                json_encode(
                    [
                        'error' => self::_agentMessage(
                            $e,
                            HTTPResponseCodes::HTTP_NOT_FOUND
                        )
                    ]
                )
            );
        }
        return ['id' => (int)$id, 'msg' => _('success')];
    }
    /**
     * Read-only version inventory for the existing server pairing credential.
     *
     * @return array
     */
    public static function peerVersionInformation()
    {
        RouteImages::_requireImageTransfer('peerversioninformation');
        $directory = trim((string)self::getSetting('FOG_TFTP_PXE_KERNEL_DIR'));

        return UpdateInformation::localVersions($directory);
    }

    /**
     * Export the installed shareable settings over the paired v1 channel.
     *
     * @return string
     */
    public static function peerSharedSettings()
    {
        RouteImages::_requireImageTransfer('peersharedsettings');
        if (!HttpsOnly::requestIsHttps($_SERVER, (string)self::getSetting('FOG_API_TRUSTED_PROXIES'))) {
            throw RouteProblem::coded(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                'auth.tls_required',
                _('Settings synchronization requires HTTPS.')
            );
        }
        $body = json_encode(SharedSettings::export(FOG_VERSION));
        if ($body === false || strlen($body) > SharedSettings::MAX_BYTES) {
            throw RouteProblem::coded(500, 'server.internal', _('Could not export the shared settings.'));
        }
        return $body;
    }
    /**
     * Read-only firmware export for a server paired with HTTPS and a Bearer.
     *
     * @throws RouteProblem 404, 401 or 403.
     *
     * @return string|resource The manifest as a JSON string, or the open
     *                         export file for the handler to send.
     */
    public static function peerFirmwareCache()
    {
        RouteImages::_requireImageTransfer('peerfirmwarecache');
        if (!HttpsOnly::requestIsHttps($_SERVER, (string)self::getSetting('FOG_API_TRUSTED_PROXIES'))) {
            throw RouteProblem::coded(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                'auth.tls_required',
                _('Firmware cache transfer requires HTTPS.')
            );
        }
        $cache = new FirmwareCache(FirmwareCache::storeDir());
        $file = filter_input(INPUT_GET, 'file');
        if ($file === null) {
            $manifest = $cache->manifest();
            $body = $manifest === null ? false : json_encode($manifest);
            if ($body !== false && strlen($body) <= FirmwareCache::MANIFEST_MAX) {
                return $body;
            }
        } elseif (is_string($file)) {
            $handle = $cache->openExport($file);
            if ($handle !== null) {
                if (fstat($handle) !== false) {
                    return $handle;
                }
                fclose($handle);
            }
        }
        throw new RouteProblem(HTTPResponseCodes::HTTP_NOT_FOUND, Problem::notFound('imagetransfer'));
    }
    /**
     * Read-only approval evidence for an explicitly paired scoped Bearer.
     *
     * @return array
     */
    public static function agentPeerApproval()
    {
        RouteImages::_requireImageTransfer('agentpeerapproval');
        $request = RouteRequest::_jsonBody();
        $match = \FOG\Agent\PeerApproval::lookup(RouteAuth::bearerTokenID(), $request);
        if ($match === null) {
            throw new RouteProblem(HTTPResponseCodes::HTTP_NOT_FOUND, Problem::notFound('agentpeerapproval'));
        }
        \FOG\Agent\PeerApproval::auditAnswer($match);

        return ['approved' => true, 'nonce' => $request['nonce'], 'key' => $request['key'], 'os' => $request['os']];
    }
}
