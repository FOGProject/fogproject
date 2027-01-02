<?php
/**
 * Shared FOGPagePost helpers for FOGPage subclasses.
 *
 * Holds the POST/write surface every *Management page submits to: the create/edit/association POST orchestrators, schedule-type validation, and the JSON-response helpers they answer with.
 *
 * Extracted verbatim from FOGPage so the controller base stops growing
 * without bound. A trait's methods compile into the using class exactly as
 * if declared there (same $this, same access to inherited statics like
 * self::$HookManager), so behavior is identical and every existing call
 * site keeps resolving unchanged. The file carries the `.class.php` suffix
 * so the existing filename-keyed autoloader resolves `use FOGPagePost;`
 * with no autoloader change. Its basename is lowercase like every other
 * class file (GH-1136): the autoloader lowercases both the map key and the
 * lookup, so case buys nothing here and a CamelCase name collides with its
 * own lowercased copy after an --oldcopy upgrade.
 *
 * @category Page
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Base;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Db\PDODB;
use FOG\Exception\DuplicateKey;
use FOG\Exception\EditConflict;
use FOG\Exception\ServerFault;
use FOG\Exception\SnapinFileProtected;
use FOG\Items\Role;
use FOG\Items\Site;
use FOG\Items\TaskType;
use FOG\Items\User;
use FOG\Items\UserGroup;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Problem;
use FOG\Router\ProblemCode;
use FOG\Router\Route;
use FOG\Router\RouteProblem;
use FOG\Util\FOGCron;
use FOG\Util\StoragePools;

trait FOGPagePost
{
    /**
     * The HTTP status for a failed page action.
     *
     * One mapping for every handler: an exception the code gave 403 stays a
     * 403 (a refusal), an EditConflict is a 409 when the handler has that
     * arm, a server fault is a 500, anything else is a 400. The 409 arm
     * comes first, then the 403 arm, as on the edit path.
     *
     * @param \Throwable $e           What stopped the action.
     * @param bool       $serverFault True when the server is at fault (500).
     * @param bool       $withConflict True for a handler with a 409 arm.
     *
     * @return int
     */
    protected static function failureCode(
        \Throwable $e,
        bool $serverFault,
        bool $withConflict = false
    ): int {
        if ($withConflict && $e instanceof EditConflict) {
            return HTTPResponseCodes::HTTP_CONFLICT;
        }
        // A taken unique value on an edit save is a 409, as on the API.
        // Only the edit path passes $withConflict, so create, delete and
        // import keep their status.
        if ($withConflict && $e instanceof DuplicateKey) {
            return HTTPResponseCodes::HTTP_CONFLICT;
        }
        // An uploaded file that a snapin in Recently Deleted needs (#3910).
        if ($withConflict && $e instanceof SnapinFileProtected) {
            return HTTPResponseCodes::HTTP_CONFLICT;
        }
        if (HTTPResponseCodes::HTTP_FORBIDDEN === $e->getCode()) {
            return HTTPResponseCodes::HTTP_FORBIDDEN;
        }
        $status = (int)$e->getCode();
        if (!$serverFault && in_array($status, [502, 503], true)) {
            return $status;
        }

        return $serverFault ?
            HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR :
            HTTPResponseCodes::HTTP_BAD_REQUEST;
    }

    /**
     * Turns a database error from a page write into a server fault (#4640).
     *
     * The three marks are the ones of FOGBase::taskFailureText(). The cause
     * goes to the log, and the answer is the page's own text. Any other
     * exception is a refusal and comes back as it is.
     *
     * @param \Exception $e     What stopped the write.
     * @param string     $text  The text for the page.
     * @param string     $label Where it happened, for the log.
     *
     * @return \Exception
     */
    protected static function pageWriteFault(\Exception $e, string $text, string $label): \Exception
    {
        if ($e instanceof ServerFault) {
            return $e;
        }
        $router = self::_routerError($e->getMessage(), $e);
        if (null !== $router && '' === $router[1]) {
            return $e;
        }
        $cause = self::_databaseCause($e);
        if (null === $cause && null === $router) {
            return $e;
        }
        Problem::logOnce(($cause ?? $e)->getMessage(), $label);

        return new ServerFault($text, 0, $e);
    }

    /**
     * A warning an edit handler wants shown with its success (see
     * handleEditPost()). Empty means none.
     *
     * @var string
     */
    protected $editPostWarning = '';

    /**
     * Reads and clears the warning a handleEditPost() builder set.
     *
     * @return string
     */
    private function _takeEditPostWarning()
    {
        $warning = (string)$this->editPostWarning;
        $this->editPostWarning = '';

        return $warning;
    }

    /**
     * Text an edit handler wants shown in place of the success message,
     * such as when there was nothing to save. Empty means none.
     *
     * @var string
     */
    protected $editPostMessage = '';

    /**
     * A one-time value an edit handler hands to the page with its success
     * (a regenerated node key). Merged into the response body after the
     * result hook has run, so no hook listener ever sees it, and never put
     * in `$msg`. Empty means none.
     *
     * @var array
     */
    protected $editPostReveal = [];

    /**
     * Reads and clears the one-time values a handleEditPost() builder set.
     *
     * @return array
     */
    private function _takeEditPostReveal()
    {
        $reveal = (array)$this->editPostReveal;
        $this->editPostReveal = [];

        return $reveal;
    }

    /**
     * Loads the baseline an edit POST carried into the page's object (#2693).
     *
     * The edit page sends back, as `fog_base`, what it showed: a keyed hash
     * of each column and the lists a tab posts whole. save() then writes
     * only what the user changed from that. Ignored, with no error, when
     * it is absent, not JSON, or for another node or id: the save then
     * behaves as before the baseline existed (an old cached script, a
     * plugin's own form, an API client posting to sub=edit). Made under
     * another session key (after a sign-out and sign-in) its field hashes
     * match nothing and would answer 409 for every field the user changed,
     * so only `fields` is dropped; a role keeps its list baseline
     * (FOGController::applyEditBase()).
     *
     * @return array ['applied' => whether any part was applied,
     *                'keyOk' => whether the key id matched,
     *                'at' => when the page loaded, or absent]
     */
    private function _applyEditBaseline()
    {
        global $node;
        if (!$this->obj instanceof FOGController) {
            return ['applied' => false, 'keyOk' => false];
        }
        $raw = self::requestParam('fog_base', '');
        if (!is_string($raw) || '' === $raw) {
            return ['applied' => false, 'keyOk' => false];
        }
        $base = json_decode($raw, true);
        $current = FOGController::editKeyId();
        if (!is_array($base)
            || ($base['node'] ?? null) !== $node
            || (int)($base['id'] ?? 0) !== (int)$this->obj->get('id')
            || (int)$this->obj->get('id') < 1
        ) {
            return ['applied' => false, 'keyOk' => false];
        }
        $keyOk = '' !== $current
            && is_string($base['keyId'] ?? null)
            && hash_equals($current, $base['keyId']);

        $at = $base['at'] ?? '';

        return [
            'applied' => $this->obj->applyEditBase($base, $keyOk),
            'keyOk' => $keyOk,
            // When the page loaded, for the who-changed-it lookup of a 409.
            // Only a well-formed time; anything else means no lookup.
            'at' => is_string($at)
                && 1 === preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $at)
                ? $at : ''
        ];
    }

    /**
     * The `conflicts` of an edit save's 409, one entry per field.
     *
     * A scalar field: field, label, yours, theirs, yoursHash, theirsHash,
     * and inputs: every posted field that holds the user's value. A secret
     * field: the same without yours and theirs, plus changed and secret. A
     * list: field, label, list, and yours and theirs as added/removed sets.
     * Each may add base (the value the page loaded), by and when; see
     * _editConflictHistory(). The modal shows by and when. base is in the
     * shape the feature's spec set for the 409 and has no reader in the
     * page yet.
     *
     * The label is the column key. The page reads the form's own label for
     * the input, which is translated and names the field the way the user
     * sees it.
     *
     * @param array  $conflicts EditConflict::conflicts()
     * @param string $at        when the page loaded, or ''
     *
     * @return array
     */
    private function _editConflictReport(array $conflicts, $at)
    {
        $canAudit = Authorization::can('audit.view');
        // The subject type exactly as Audit::changes() writes it. If that
        // writer changes its form, the who-changed-it lookup finds nothing.
        $type = strtolower(self::shortName($this->obj));
        $id = (int)$this->obj->get('id');
        $out = [];
        foreach ($conflicts as $c) {
            $field = (string)($c['field'] ?? '');
            $entry = ['field' => $field, 'label' => $field];
            $baseHash = '';
            if (!empty($c['list'])) {
                $entry['list'] = true;
                $entry['yours'] = $c['yours'];
                $entry['theirs'] = $c['theirs'];
            } else {
                if (!empty($c['secret'])) {
                    $entry['secret'] = true;
                    $entry['changed'] = true;
                } else {
                    $entry['yours'] = $c['yours'];
                    $entry['theirs'] = $c['theirs'];
                    $baseHash = (string)($c['baseHash'] ?? '');
                }
                $entry['yoursHash'] = $c['yoursHash'];
                $entry['theirsHash'] = $c['theirsHash'];
                $inputs = self::_editConflictInputs((string)$c['yoursHash']);
                // A stored value that is not UTF-8 reaches the page with
                // U+FFFD in it. Put in the input, it would be saved over
                // the real bytes next time; with no input, Take theirs
                // keeps the safe fallback instead.
                if (empty($c['secret'])
                    && !mb_check_encoding((string)($c['theirs'] ?? ''), 'UTF-8')
                ) {
                    $inputs = [];
                }
                if (count($inputs)) {
                    $entry['inputs'] = $inputs;
                }
            }
            $out[] = $entry + $this->_editConflictHistory(
                $type,
                $id,
                $field,
                $at,
                $canAudit,
                $baseHash
            );
        }

        return $out;
    }

    /**
     * The posted fields that may have carried the user's value, by hash.
     *
     * The POST names form inputs, not columns, and nothing maps one to the
     * other in general. The value does: a posted field whose value hashes
     * to what the save was about to write may be that column's input. All
     * of them go back. The page picks one only when exactly one of them is
     * an input the user changed from what it loaded: a conflict is always
     * on a field the user changed, so an untouched input that happens to
     * hold the same value is never taken for it. Hashes, so a secret field
     * is found without its value.
     *
     * @param string $hash the conflict's yoursHash
     *
     * @return array the input names, possibly none
     */
    private static function _editConflictInputs($hash)
    {
        if ('' === $hash) {
            return [];
        }
        $found = [];
        // Only the KEYS come from $_POST: there is no other way to list
        // them. Each value is read the sanctioned way, and the page matches
        // the name it gets back by comparison, never inside a selector.
        foreach (array_keys($_POST) as $name) {
            $name = (string)$name;
            if ('fog_base' === $name) {
                continue;
            }
            $val = self::requestParam($name);
            if (is_scalar($val)
                && FOGController::editHashMatches($val, $hash)
            ) {
                $found[] = $name;
            }
        }

        return $found;
    }

    /**
     * Who changed a conflicting field and when, and what the page loaded.
     *
     * Reads the audit change rows for this object and field written since
     * the page loaded. Only for a user who may read the audit trail
     * (`audit.view`); anyone else gets "another user" and nothing else, and
     * the trail is not read. The newest row names the writer and the time.
     * base is the old value of the row whose old value hashes to the posted
     * baseline, so it is exactly what the page showed, or absent; never for
     * a secret or a list.
     *
     * A failed lookup is not a failed 409: the entry goes without these.
     *
     * @param string $type     the audit subject type
     * @param int    $id       the object id
     * @param string $field    the column key
     * @param string $at       when the page loaded, or ''
     * @param bool   $canAudit the user holds audit.view
     * @param string $baseHash the posted baseline hash, or '' for none
     *
     * @return array by, when and base, each only when known
     */
    private function _editConflictHistory(
        $type,
        $id,
        $field,
        $at,
        $canAudit,
        $baseHash
    ) {
        $out = [];
        // Everything below reads the audit trail, base included: `at` and
        // the baseline hash come from the browser, so without this gate a
        // user could ask "was this field ever X since T" of the history.
        if (!$canAudit) {
            return ['by' => _('another user')];
        }
        if ('' === $at || $id < 1) {
            return $out;
        }
        try {
            // Newest first. LIMIT is a literal; every request value is
            // bound. More than 50 writes to one field while a page was
            // open only loses base, never the newest writer.
            $rows = self::$DB->query(
                'SELECT `ac`.`acOldValue`, `ac`.`acRedacted`, '
                . '`al`.`alCreatedBy`, `al`.`alCreatedTime`, `u`.`uDisplay` '
                . 'FROM `auditChange` `ac` '
                . 'JOIN `auditLog` `al` ON `al`.`alID` = `ac`.`acAuditID` '
                . 'LEFT JOIN `users` `u` ON `u`.`uName` = `al`.`alCreatedBy` '
                . 'WHERE `ac`.`acSubjectType` = :type '
                . 'AND `ac`.`acSubjectID` = :id '
                . 'AND `ac`.`acField` = :field '
                . 'AND `al`.`alCreatedTime` >= :at '
                . 'ORDER BY `ac`.`acID` DESC LIMIT 50',
                [],
                [
                    ':type' => $type,
                    ':id' => $id,
                    ':field' => $field,
                    ':at' => $at
                ]
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        } catch (\Throwable $e) {
            return $out;
        }
        if (!is_array($rows) || !count($rows)) {
            return $out;
        }
        $newest = $rows[0];
        $display = trim((string)($newest['uDisplay'] ?? ''));
        $out['by'] = '' !== $display
            ? $display
            : (string)($newest['alCreatedBy'] ?? '');
        $out['when'] = (string)self::formatTime(
            (string)$newest['alCreatedTime'],
            'Y-m-d H:i:s'
        );
        if ('' !== $baseHash) {
            // Oldest match wins: the first write since the page loaded is
            // the one that moved the field off what the page showed.
            foreach (array_reverse($rows) as $row) {
                if (empty($row['acRedacted'])
                    && null !== $row['acOldValue']
                    && FOGController::editHashMatches(
                        $row['acOldValue'],
                        $baseHash
                    )
                ) {
                    $out['base'] = (string)$row['acOldValue'];
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * The words of the edit conflict modal, translated here as the task
     * conflict modal's are. %1$s and %2$s are filled in by the page.
     *
     * @return array
     */
    private static function _editConflictLabels()
    {
        return [
            'title' => _('Edit conflict'),
            'heading' => _('Another user changed these fields since you opened this page. Choose what to keep for each one.'),
            'field' => _('Field'),
            'yours' => _('Your value'),
            'theirs' => _('Their value'),
            'keepMine' => _('Keep mine'),
            'takeTheirs' => _('Take theirs'),
            'keepMineSecret' => _('Keep mine (overwrite)'),
            'takeTheirsSecret' => _('Take theirs (discard my change)'),
            'takeAll' => _('Take all theirs'),
            'apply' => _('Save'),
            'cancel' => _('Cancel'),
            'hidden' => _('Hidden'),
            'changedBy' => _('Changed by %1$s at %2$s'),
            'changedByNoTime' => _('Changed by %s'),
            'added' => _('Added: %s'),
            'removed' => _('Removed: %s'),
            'stale' => _('The form still shows your value, but it is not saved again. Reload the page to see their value.')
        ];
    }

    /**
     * Emits a JSON response body and terminates the request.
     *
     * This is the universal terminal shared by every AJAX endpoint:
     * set the HTTP status, echo the (already-encoded) body, and exit.
     * Callers that fire a hook must do so before calling this; use
     * jsonHookResponse() when a result hook needs to mutate the body.
     *
     * @param int    $code The HTTP status code to send.
     * @param string $body The response body (already JSON-encoded).
     *
     * Annotated void until 1.6.0-beta, which made every caller look like it
     * fell through -- including FOGConfigurationPage::_jsonExit(), which is
     * itself declared as never returning.
     *
     * @return never
     */
    protected static function jsonSend($code, $body)
    {
        if ($code >= 400) {
            $body = self::formatErrorResponse((string)$body, (int)$code);
        }
        http_response_code($code);
        echo $body;
        exit;
    }

    /**
     * Formats a web error before sending it or saving its idempotent answer.
     *
     * @param string          $body   The response body (already JSON-encoded).
     * @param int             $status The HTTP status of the answer.
     * @param \Throwable|null $cause  The failure caught by the page.
     *
     * @return string
     */
    public static function formatErrorResponse(string $body, int $status, ?\Throwable $cause = null): string
    {
        $payload = json_decode($body, true);
        if (!is_array($payload) || !is_string($payload['error'] ?? null)) {
            return $body;
        }
        if (isset($payload['instance'])
            || false !== strpos($payload['error'], _('Reference') . ': ' . Problem::requestId())
        ) {
            return $body;
        }
        $error = $payload['error'];
        list($sentence, $code) = self::_pageError($error, $status, $cause);
        if ('' === $code && $sentence === $error) {
            return $body;
        }
        $payload['error'] = $sentence;
        if ('' !== $code) {
            $payload['code'] = $code;
            $payload['instance'] = Problem::instance();
        }
        return (string)json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Classifies the same error for HTML and JSON responses.
     *
     * @param string          $error  The text of the page.
     * @param int             $status The HTTP status of the answer.
     * @param \Throwable|null $cause  The failure caught by the page.
     *
     * @return array{string, string}
     */
    private static function _pageError(string $error, int $status, ?\Throwable $cause): array
    {
        $router = self::_routerError($error, $cause);
        if (null !== $router) {
            return [$router[0], $router[1]];
        }
        if (in_array($status, [401, 403, 404, 409], true)) {
            return [$error, ''];
        }
        if (null !== $cause && !$cause instanceof DuplicateKey) {
            $database = self::_databaseCause($cause);
            if (null !== $database) {
                Problem::logOnce($database, 'page');
                $safe = $error !== $database->getMessage()
                    && ($cause instanceof ServerFault || $error !== $cause->getMessage());
                $code = 500 === $status ? 'server.internal' : 'server.database';
                return [$safe ? $error : Problem::genericText(), $code];
            }
            if ($cause instanceof \Error) {
                Problem::logOnce($cause, 'page');
                return [Problem::genericText(), 'server.internal'];
            }
            $router = self::_routerError($cause->getMessage(), $cause);
            if (null !== $router) {
                return [$error, $router[1]];
            }
            if ($cause instanceof ServerFault || HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR === $status) {
                Problem::logOnce($cause, 'page');
                Problem::logCause();
                return [$error, 'server.internal'];
            }
        }
        if (HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR === $status && Problem::logCause()) {
            return [$error, 'server.internal'];
        }
        return [$error, ''];
    }

    /**
     * Reads the error that Route::sendResponse() throws when a page calls the
     * router. Its message is the JSON body of the answer, not a sentence
     * (ADR 0011).
     *
     * Only a message recorded by the router supplies its status and code.
     * Raw peer and temporary failure details are replaced with safe text.
     *
     * @param string          $message The message of the exception.
     * @param \Throwable|null $cause   The exception, when still available.
     *
     * @return array{string, string, int}|null Sentence, local fault code, status.
     */
    private static function _routerError($message, ?\Throwable $cause = null)
    {
        $thrown = $cause instanceof RouteProblem && $message === $cause->getMessage()
            ? [(int)$cause->getCode(), '']
            : Problem::thrownError($message);
        if (null === $thrown) {
            return null;
        }
        list($status, $code) = $thrown;
        $body = json_decode($message, true);
        $isBody = is_array($body) && is_string($body['error'] ?? null);
        if ('' === $code && $isBody && is_string($body['code'] ?? null)) {
            $code = $body['code'];
        }
        if (502 === $status || 503 === $status) {
            Problem::logOnce($message);
            $registered = ProblemCode::lookup($code);
            $text = 502 === $status ? _('Server unreachable.') : _('Service unavailable');
            return [null !== $registered && $status === $registered[0] ? $registered[1] : $text, '', $status];
        }
        if ($status >= 500 || in_array($code, ['server.internal', 'server.database'], true)) {
            if (!$isBody || Problem::genericText() !== $body['error']) {
                Problem::logOnce($message);
            }
            $database = 'server.database' === $code || self::_driverMessage($message);
            return [Problem::genericText(), $database ? 'server.database' : 'server.internal', $status];
        }
        return [$isBody ? $body['error'] : $message, '', $status];
    }

    /**
     * The sentence of an exception, for a page that puts it in a text of its
     * own (#4556). jsonSend() does the same for a whole error.
     *
     * An internal error is the generic text and its reference: no field of
     * such an answer can carry the reference.
     *
     * @param \Throwable $e The exception.
     *
     * @return string Plain text, not escaped.
     */
    public static function errorSentence(\Throwable $e): string
    {
        list($sentence, $code) = self::_pageError($e->getMessage(), (int)$e->getCode(), $e);
        if ('' !== $code) {
            if (!$e instanceof ServerFault) {
                $sentence = Problem::genericText();
            }
            $sentence .= ' ' . _('Reference') . ': ' . Problem::requestId();
        }
        return $sentence;
    }

    /**
     * Answers a page request whose exception no page caught, and exits.
     * management/index.php sets this as the exception handler (#4556).
     *
     * A refusal of the router (4xx) keeps its status and its sentence. Any
     * other text can name a file or a statement, so it goes to the log, and
     * the page gets the generic text with its reference and a 500.
     *
     * @param \Throwable $e The exception.
     *
     * @return never
     */
    public static function answerUncaught(\Throwable $e)
    {
        Problem::logInternal($e, 'uncaught');
        if (headers_sent()) {
            exit;
        }
        // What the page printed before it failed is not an answer.
        while (ob_get_level() > 0 && @ob_end_clean()) {
            continue;
        }
        header_remove('Content-Disposition');
        $router = self::_routerError($e->getMessage(), $e);
        $status = (int)$e->getCode();
        if (null !== $router && '' === $router[1]) {
            list($error, $problem, $status) = $router;
        } elseif (in_array($status, [502, 503], true) && !$e instanceof ServerFault
            && null === self::_databaseCause($e)
        ) {
            $error = 502 === $status ? _('Server unreachable.') : _('Service unavailable');
            $problem = '';
        } else {
            $status = HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
            list($error) = self::_pageError(Problem::genericText(), $status, $e);
            $problem = 'server.internal';
        }
        try {
            if (self::$DB instanceof PDODB) {
                self::$DB->rollBackOpen();
            }
            Audit::markOutcome(Audit::FAILED, $e->getMessage());
        } catch (\Throwable $second) {
            // The database can be the fault, and the user still gets an answer.
            Problem::logInternal($second, 'uncaught, audit');
        }
        if (503 === $status && $e instanceof RouteProblem) {
            foreach ($e->headers() as $header) {
                if (0 === stripos($header, 'Retry-After: ')) {
                    header($header);
                }
            }
        }
        // A script asked, also the one that loads a page into the shell.
        http_response_code($status);
        if ('' !== (string)self::$httpreqwith) {
            header('Content-Type: application/json');
            echo json_encode(
                ['error' => $error, 'title' => _('Error')]
                + ('' !== $problem ? ['code' => $problem, 'instance' => Problem::instance()] : []),
                JSON_INVALID_UTF8_SUBSTITUTE
            );
            exit;
        }
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html><head><title>' . \Initiator::e(_('Error')) . '</title></head><body><p>'
            . \Initiator::e($error) . '</p>';
        if ('' !== $problem) {
            echo '<p>' . \Initiator::e(_('Reference')) . ': ' . Problem::requestId() . '</p>';
        }
        echo '</body></html>';
        exit;
    }

    /**
     * Whether an exception is an error of the database, so that its text can
     * hold a statement.
     *
     * A plugin can throw the text of the driver as a plain exception, so the
     * text is a mark too, as in taskFailureText().
     *
     * @param \Throwable $e The exception.
     *
     * @return bool
     */
    protected static function isDatabaseError(\Throwable $e): bool
    {
        return $e instanceof \PDOException
            || self::_driverMessage($e->getMessage());
    }

    /**
     * Recognizes raw driver text from a legacy caller or plugin.
     *
     * @param string $message Error text.
     *
     * @return bool
     */
    private static function _driverMessage(string $message): bool
    {
        return 1 === preg_match('/^(?:Failed to query: Error:\s*)?SQLSTATE\[[A-Z0-9]{5}\]/', $message);
    }

    /**
     * Finds the database exception carried by a page or operation error.
     *
     * @param \Throwable $e The failure caught by the page.
     *
     * @return \Throwable|null
     */
    private static function _databaseCause(\Throwable $e): ?\Throwable
    {
        do {
            if ($e instanceof DuplicateKey || in_array((int)$e->getCode(), [401, 403, 404, 409], true)) {
                return null;
            }
            if (self::isDatabaseError($e)) {
                return $e;
            }
            $e = $e->getPrevious();
        } while (null !== $e);
        return null;
    }

    /**
     * Sends the answer of a refused or failed write, as JSON, and exits.
     *
     * The body is {error: <message>, title: <title>}. With no $code the
     * status is the exception's own code when it is 400-599, else 500, and
     * the audit outcome is FAILED. A page that maps its own exceptions
     * passes the status and the outcome it wants.
     *
     * @param \Exception $e       The exception.
     * @param string     $title   The title the page shows.
     * @param int|null   $code    The HTTP status, or null to derive it.
     * @param string     $outcome The Audit outcome constant to record.
     *
     * @return never
     */
    protected static function sendFail(
        \Exception $e,
        $title,
        $code = null,
        $outcome = Audit::FAILED
    ) {
        if (null === $code) {
            $code = (int)$e->getCode();
            if ($code < 400 || $code > 599) {
                $code = HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
            }
        }
        Audit::markOutcome($outcome, $e->getMessage());
        // The text of a database error holds the statement. It goes to the
        // fault log and the audit row; the page gets a plain phrase (#3490).
        $error = $e->getMessage();
        $database = self::_databaseCause($e);
        if (null !== $database && !$e instanceof ServerFault) {
            self::logFault($title . ': ' . $database->getMessage());
            Problem::logInternal($database->getMessage(), 'sendFail');
            $error = _('The database reported an error. The fault log has the details.');
        }
        $body = (string)json_encode(['error' => $error, 'title' => $title], JSON_INVALID_UTF8_SUBSTITUTE);
        static::jsonSend($code, self::formatErrorResponse($body, $code, $e));
    }
    /**
     * The minimum of free space that was posted from minFreeInput(), in bytes.
     * Empty is 0.
     *
     * @throws \RuntimeException code 400
     *
     * @return int
     */
    protected static function postedMinFree(): int
    {
        $number = trim((string)self::rawRequestParam('minfree', ''));
        if ('' === $number) {
            return 0;
        }
        $unit = StoragePools::UNITS[(string)self::rawRequestParam('unit', '')] ?? null;
        $bytes = null !== $unit && 1 === preg_match('/\A\d{1,15}(?:\.\d{1,15})?\z/', $number)
            ? round((float)$number * $unit)
            : INF;
        // (float)PHP_INT_MAX is one more than the largest integer.
        if ($bytes >= (float)PHP_INT_MAX) {
            throw new \RuntimeException(
                _('Enter the minimum free space as a number, for example 50 or 1.5. The largest one is 8388607 TB.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        return (int)$bytes;
    }
    /**
     * Refuses a cancel request that does not have the cancelconfirm field.
     *
     * Such a request cancels nothing, so it must not answer a success (#3629).
     *
     * @throws \Exception code 400
     *
     * @return void
     */
    protected static function requireCancelConfirm()
    {
        if (!isset($_POST['cancelconfirm'])) {
            throw new \Exception(
                _('Nothing was canceled. The request has no cancelconfirm field.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
    }

    /**
     * Answers a GET that reached a POST-only endpoint.
     *
     * WHY THIS EXISTS, and it is a dispatcher constraint rather than a
     * nicety. FOGPageManager::render() resolves the sub to a method BEFORE
     * it considers an Ajax or Post suffix:
     *
     *     if (... || !method_exists($class, $method) || empty($method)) {
     *         $method = 'index';
     *     }
     *     if (self::$ajax && method_exists($class, $method.'Ajax')) { ... }
     *     if (self::$post && method_exists($class, $method.'Post')) { ... }
     *
     * So a sub implemented ONLY as <sub>Post is never reached. The name is
     * not found, $method is rewritten to 'index', and the request is
     * answered by the node's own list -- HTTP 200, valid JSON, and nothing
     * anywhere saying the endpoint does not exist. That is how the host
     * list's mass edit shipped unreachable: the browser POSTed to
     * sub=masseditform, got the 86-row host list back, read data.msg as
     * undefined and rendered an empty modal.
     *
     * A page therefore declares the bare method too, and points it here.
     * The Post handler still runs for the POST -- the dispatcher appends
     * the suffix once the bare name resolves -- so the central
     * checkAuthAndCSRF() on that path is unchanged, and this only ever
     * answers the verb the endpoint does not implement.
     *
     * @return never
     */
    protected static function methodNotAllowed()
    {
        header('Content-type: application/json');
        header('Allow: POST');
        self::jsonSend(
            HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
            json_encode(
                [
                    'error' => _('This endpoint accepts POST only.'),
                    'title' => _('Method not allowed')
                ]
            )
        );
    }
    /**
     * Fires a result hook then emits the JSON response.
     *
     * Preserves the existing per-method hook contract exactly: the
     * caller passes the same by-reference argument array it always
     * has (including 'code' and 'msg'), so plugins registered on
     * $hook can still mutate the status code and body. The (possibly
     * mutated) values are read back from that same array after the
     * event fires. PHP preserves the member references when the array
     * is passed by value, so $args['code']/$args['msg'] resolve to the
     * caller's $code/$msg exactly as the inline code did.
     *
     * @param array           $args  The by-reference hook argument array.
     * @param string          $hook  The hook event name to fire.
     * @param \Throwable|null $cause The failure caught by the page.
     *
     * @return void
     */
    protected function jsonHookResponse(array $args, $hook, ?\Throwable $cause = null)
    {
        self::$HookManager->processEvent($hook, $args);
        $body = $args['msg'];
        if (null !== $cause && $args['code'] >= 400) {
            $body = self::formatErrorResponse((string)$body, (int)$args['code'], $cause);
        }
        $this->jsonSend($args['code'], $body);
    }

    /**
     * Shared scaffold for the create (addPost) AJAX handlers.
     *
     * Owns the boilerplate every create endpoint repeated verbatim:
     * the auth/CSRF gate, the JSON content-type header, the
     * "<BASE>_POST" pre-event, the $serverFault flag, the try/catch
     * that turns a thrown Exception into the proper HTTP status, the
     * success/fail hook names and JSON body, and the terminal
     * jsonHookResponse() that fires the result hook and emits the
     * response.
     *
     * The page-specific part — reading $_POST, validating, building
     * and saving the entity — lives in the $build closure. The closure
     * receives $serverFault by reference (set it true before throwing
     * to signal an HTTP 500 rather than a 400) and must return the
     * saved entity, which is handed to the result hook under
     * $entityKey so listeners registered on "<BASE>_SUCCESS" /
     * "<BASE>_FAIL" still see it exactly as before.
     *
     * @param string   $entityKey    Payload key for the entity (e.g. 'Group').
     * @param string   $hookBase     Hook prefix (e.g. 'GROUP_ADD'); the
     *                               _POST/_SUCCESS/_FAIL events derive from it.
     * @param string   $successMsg   Translated success message body.
     * @param string   $successTitle Translated success title.
     * @param string   $failTitle    Translated failure title.
     * @param callable $build        Closure(&$serverFault): returns the entity.
     * @param callable|null $addText Closure($entity): returns text to add to
     *                               the success message, '' for none. The
     *                               entity is saved, so a fault here goes to
     *                               the log and the success stays.
     *
     * @return void
     */
    protected function handleAddPost(
        $entityKey,
        $hookBase,
        $successMsg,
        $successTitle,
        $failTitle,
        callable $build,
        ?callable $addText = null
    ) {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        self::$HookManager->processEvent($hookBase . '_POST');
        $serverFault = false;
        $Entity = null;
        try {
            $Entity = $build($serverFault);
            $code = HTTPResponseCodes::HTTP_CREATED;
            $hook = $hookBase . '_SUCCESS';
            // A class that has sites: say when its creator cannot see it.
            $note = isset(self::$siteTabMap[strtolower($entityKey)])
                ? Site::unsitedNote()
                : '';
            $added = '';
            try {
                $added = null === $addText ? '' : (string)$addText($Entity);
            } catch (\Throwable $e) {
                self::logFault($hookBase . ': no text for the success message: ' . $e->getMessage());
            }
            $msg = json_encode(
                [
                    'msg' => trim(trim($successMsg . ' ' . $added) . ' ' . $note),
                    'title' => $successTitle
                ]
            );
        } catch (\Exception $e) {
            $e = self::pageWriteFault($e, Problem::genericText(), $hookBase);
            // A ServerFault from below the build closure (siteAddPost's
            // failed write) is the server's fault, as on the edit path.
            if ($e instanceof ServerFault) {
                $serverFault = true;
            }
            // An exception with code 403 is a refusal (a site the user may
            // not manage), as on the edit path.
            $code = self::failureCode($e, $serverFault);
            $hook = $hookBase . '_FAIL';
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'title' => $failTitle
                ]
            );
        }
        $args = [
            $entityKey => &$Entity,
            'hook' => &$hook,
            'code' => &$code,
            'msg' => &$msg,
            'serverFault' => &$serverFault
        ];
        self::$HookManager->processEvent($hook, $args);
        // Merged AFTER the hook, not before, so a listener that replaces $msg
        // wholesale cannot silently drop the object. No listener does that
        // today, but that is a snapshot, and a caller that stopped receiving
        // the created object would fail in a confusing place.
        $msg = self::attachCreatedObject($msg, $Entity);
        if ($code >= 400 && isset($e)) {
            $msg = self::formatErrorResponse((string)$msg, $code, $e);
        }
        $this->jsonSend($code, $msg);
    }
    /**
     * Adds the created entity to a create response under 'object'.
     *
     * Serialized through Route::getter(), the same path a single-entity API
     * GET uses, so a create answers in the shape callers already know and a
     * client can act on the result -- associating it, linking to it -- without
     * a second request to find out what it just made.
     *
     * Run through stripSensitive() because this helper is shared: Host goes
     * through it too, and a host's serialization carries ADPass, productKey
     * and its tokens. A create response is a new place for those to surface,
     * and the client gains nothing from them -- it just supplied them.
     *
     * Failure is silent by design. The entity is already saved and the success
     * message is already built; losing the convenience payload must not turn a
     * successful create into an error.
     *
     * @param string $msg    The JSON response body built so far.
     * @param mixed  $Entity The saved entity, or null when the create failed.
     *
     * @return string
     */
    protected static function attachCreatedObject($msg, $Entity)
    {
        if (!($Entity instanceof FOGController) || !$Entity->isValid()) {
            return $msg;
        }
        $payload = json_decode($msg, true);
        if (!is_array($payload) || isset($payload['error'])) {
            return $msg;
        }
        try {
            // The router class comes from the entity, not the page's hook
            // payload key: the iPXE pages pass 'Ipxe', which
            // the router knows as a different model (Items\Ipxe). The menu
            // item is 'pxemenuoptions', so the object was silently dropped
            // and Clone could not open the copy it made (#2254).
            $classname = strtolower(
                (new \ReflectionClass($Entity))->getShortName()
            );
            $object = Route::getter($classname, $Entity);
            if (!is_array($object)) {
                return $msg;
            }
            $payload['object'] = Route::stripSensitive($classname, $object);
        } catch (\Exception $e) {
            return $msg;
        }
        $encoded = json_encode($payload);
        return false === $encoded ? $msg : $encoded;
    }

    /**
     * Shared scaffold for the update (editPost) AJAX handlers.
     *
     * The edit counterpart of handleAddPost(). It owns the same
     * boilerplate, with three differences inherent to editing an
     * existing entity: the "<BASE>_POST" pre-event carries the loaded
     * entity ([$entityKey => &$this->obj]) so listeners can inspect or
     * replace it; the success status is HTTP 202 Accepted rather than
     * 201 Created; and the entity is the page's own $this->obj, so the
     * $build closure mutates it in place and need not return anything.
     *
     * The page-specific part — reading $_POST, applying changes to
     * $this->obj, and saving — lives in the $build closure. The closure
     * receives $serverFault by reference (set it true before throwing to
     * signal an HTTP 500 rather than a 400). $this->obj is handed to the
     * result hook under $entityKey so listeners on "<BASE>_SUCCESS" /
     * "<BASE>_FAIL" still see it exactly as before.
     *
     * @param string   $entityKey    Payload key for the entity (e.g. 'Group').
     * @param string   $hookBase     Hook prefix (e.g. 'GROUP_EDIT'); the
     *                               _POST/_SUCCESS/_FAIL events derive from it.
     * @param string   $successMsg   Translated success message body.
     * @param string   $successTitle Translated success title.
     * @param string   $failTitle    Translated failure title.
     * @param callable $build        Closure(&$serverFault): mutates $this->obj.
     * @param string   $warnTitle    Title for a success that carries a
     *                               warning: when $build sets
     *                               $this->editPostWarning, the response is
     *                               a warning with this title.
     *
     * @return void
     */
    protected function handleEditPost(
        $entityKey,
        $hookBase,
        $successMsg,
        $successTitle,
        $failTitle,
        callable $build,
        $warnTitle = ''
    ) {
        self::checkAuthAndCSRF();
        header('Content-type: application/json');
        self::$HookManager->processEvent(
            $hookBase . '_POST',
            [$entityKey => &$this->obj]
        );
        // #2693: load what the edit page showed, before $build runs.
        $baseline = $this->_applyEditBaseline();
        $baselineApplied = $baseline['applied'];
        $baselineKeyOk = $baseline['keyOk'];
        $serverFault = false;
        try {
            $build($serverFault);
            $code = HTTPResponseCodes::HTTP_ACCEPTED;
            $hook = $hookBase . '_SUCCESS';
            $body = [
                'msg' => '' !== $this->editPostMessage
                    ? $this->editPostMessage
                    : $successMsg,
                'title' => $successTitle
            ];
            $warning = $this->_takeEditPostWarning();
            if ('' !== $warning) {
                $body = [
                    'warning' => $warning,
                    'title' => $warnTitle
                ];
            }
            // Wake now, on the Power Management tab of a group (#4571).
            $body += self::wakeWarning();
            // What this save wrote, so the page moves its baseline for
            // those fields only. Only when a baseline was applied. After a
            // re-login the field hashes are dropped (they are under a key
            // the page's baseline is not), but a list still goes back: an
            // old tab that never moved its list baseline would re-apply
            // this save's changes on every later save.
            if ($baselineApplied && $this->obj instanceof FOGController) {
                $written = $this->obj->editBaselineWritten();
                if (!$baselineKeyOk) {
                    $written['fields'] = [];
                }
                if (count($written['fields']) || count($written['lists'] ?? [])) {
                    $body['base'] = $written;
                }
            }
            $msg = json_encode($body);
        } catch (\Exception $e) {
            $e = self::pageWriteFault($e, Problem::genericText(), $hookBase);
            // A ServerFault comes from below the build closure, which cannot
            // reach the flag, so the flag is set here.
            if ($e instanceof ServerFault) {
                $serverFault = true;
            }
            // An EditConflict (#2693): another user changed what this user
            // changed. Not a server fault. An exception the builder gave the
            // code 403 is a refusal (a catch-all change by a restricted
            // user, a bundle change outside the user's sites), so it is a
            // 403 and not a 400 or a 500.
            $code = self::failureCode($e, $serverFault, true);
            $hook = $hookBase . '_FAIL';
            // #2756: a duplicate unique key names the field, never the value
            // or the schema (the exception's own sentence).
            $body = [
                'error' => $e instanceof DuplicateKey
                    ? $e->sentence()
                    : $e->getMessage(),
                'title' => $failTitle
            ];
            // `error` and `title` stay for an old cached script, which shows
            // them as today. A current page resolves `conflicts` in place.
            if ($e instanceof EditConflict && count($e->conflicts())) {
                $body['conflicts'] = $this->_editConflictReport(
                    $e->conflicts(),
                    (string)($baseline['at'] ?? '')
                );
                $body['labels'] = self::_editConflictLabels();
            }
            // The conflict values are raw column data. One byte sequence
            // that is not UTF-8 would make json_encode() return false and
            // send an empty 409, so it is replaced, not refused.
            $msg = json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE);
        }
        // Taken (and so cleared) on every path, so a failed save never
        // leaves a value for a later response.
        $reveal = $this->_takeEditPostReveal();
        $args = [
            $entityKey => &$this->obj,
            'hook' => &$hook,
            'code' => &$code,
            'msg' => &$msg,
            'serverFault' => &$serverFault
        ];
        self::$HookManager->processEvent($hook, $args);
        // After the hook: a listener sees the body without the one-time
        // values. Only a success carries them.
        $decoded = json_decode((string)$msg, true);
        if (count($reveal)
            && HTTPResponseCodes::HTTP_ACCEPTED === $code
            && is_array($decoded)
        ) {
            $msg = json_encode(
                $decoded + $reveal,
                JSON_INVALID_UTF8_SUBSTITUTE
            );
        }
        // The build may already have reported a handled failure, for example
        // the recovery details of a staged snapin upload. Only pass a typed
        // cause through this catch. jsonSend() still handles a pending write.
        if ($code >= 400 && isset($e) && ($e instanceof ServerFault || $e instanceof RouteProblem)) {
            $msg = self::formatErrorResponse((string)$msg, $code, $e);
        }
        $this->jsonSend($code, $msg);
    }

    /**
     * The same POST, written from the other end of the association.
     *
     * assocPost() calls a method on the page's own object. That only works
     * when the page's class is the one the association table is keyed to --
     * assocSetter() derives the column it diffs on from the OWNING class
     * name, so `siteRoleGrants` can be driven from a Site and not from a
     * Role, whichever end an administrator happens to be looking at.
     *
     * So this inverts it: for each id the tab submitted, load THAT object
     * and call its add/remove with the page object's id. One table, one
     * writer, two doors -- which is the property that keeps the two ends
     * from drifting, and the reason every other association tab in FOG is
     * editable from both.
     *
     * The caller is responsible for the permission check. A reverse tab is
     * a second door onto somebody else's association, so it must take that
     * association's permission and not merely the edit right that got the
     * admin onto this page.
     *
     * @param string $ownerClass   class owning the association (e.g. 'Site')
     * @param string $addMethod    its add method (e.g. 'addGrantRole')
     * @param string $removeMethod its remove method (e.g. 'removeGrantRole')
     *
     * @return void
     */
    protected function assocPostInverse($ownerClass, $addMethod, $removeMethod)
    {
        self::checkAuthAndCSRF();
        $subjectID = (int)$this->obj->get('id');
        if ($subjectID < 1) {
            return;
        }
        $method = '';
        $items = [];
        if (isset($_POST['confirmadd'])) {
            $method = $addMethod;
            $items = filter_input_array(
                INPUT_POST,
                ['additems' => ['flags' => FILTER_REQUIRE_ARRAY]]
            );
            $items = $items['additems'];
        } elseif (isset($_POST['confirmdel'])) {
            $method = $removeMethod;
            $items = filter_input_array(
                INPUT_POST,
                ['remitems' => ['flags' => FILTER_REQUIRE_ARRAY]]
            );
            $items = $items['remitems'];
        }
        if ('' === $method) {
            return;
        }
        // When the owner is a site, this changes that site's grants from the
        // role or user group page. A restricted user may change the grants of
        // only the sites they belong to, never the catch-all. All the ids are
        // checked first, so a refusal (403) leaves every site unchanged.
        $ownerIDs = self::positiveIntIds($items);
        if ('Site' === $ownerClass) {
            Site::assertCanManage($ownerIDs, 'site.edit');
        }
        // A failed read or write of one owner must not answer a success
        // (#4640). The owners stored before it stay stored.
        $failText = _('The change was not saved for every selected item.');
        foreach ($ownerIDs as $ownerID) {
            try {
                $owner = self::getClass($ownerClass, $ownerID);
                if (!$owner->isValid()) {
                    // An owner that is gone is skipped. A failed read is not.
                    if (self::$DB->error) {
                        throw self::statementRefused();
                    }
                    continue;
                }
                $owner->{$method}([$subjectID]);
                if (!$owner->save()) {
                    throw new ServerFault($failText);
                }
            } catch (\Exception $e) {
                throw self::pageWriteFault($e, $failText, 'association');
            }
        }
    }

    /**
     * Handles a standard association add/remove POST: reads the additems /
     * remitems arrays and dispatches them to the object's add/remove methods.
     * When $orderMethod is supplied, also honors an ordered-id-list POST
     * array (used by the group/host snapin and software tabs to persist run
     * order), under the wire name $orderField.
     *
     * @param string $addMethod    obj method to add associations (e.g. 'addGroup')
     * @param string $removeMethod obj method to remove associations (e.g. 'removeGroup')
     * @param string $orderMethod  obj method to set ordering from the
     *                             $orderField POST array, or null when the
     *                             tab has no ordering
     * @param string $orderField   POST field name carrying the ordered id
     *                             list. Defaults to 'snapinorder', the
     *                             original (and still only pre-existing)
     *                             caller; a second ordered association
     *                             (software) needs its own name so the two
     *                             do not share one wire field.
     *
     * @return void
     */
    protected function assocPost($addMethod, $removeMethod, $orderMethod = null, $orderField = 'snapinorder')
    {
        self::checkAuthAndCSRF();
        if (isset($_POST['confirmadd'])) {
            $items = filter_input_array(
                INPUT_POST,
                [
                    'additems' => [
                        'flags' => FILTER_REQUIRE_ARRAY
                    ]
                ]
            );
            $items = $items['additems'];
            if (count($items ?: []) > 0) {
                $this->_assertItemsVisible($addMethod, $items, true);
                $this->obj->{$addMethod}($items);
            }
        }
        if (isset($_POST['confirmdel'])) {
            $items = filter_input_array(
                INPUT_POST,
                [
                    'remitems' => [
                        'flags' => FILTER_REQUIRE_ARRAY
                    ]
                ]
            );
            $items = $items['remitems'];
            if (count($items ?: []) > 0) {
                $this->_assertItemsVisible($addMethod, $items);
                $this->obj->{$removeMethod}($items);
            }
        }
        if ($orderMethod !== null && isset($_POST[$orderField])) {
            $order = filter_input_array(
                INPUT_POST,
                [
                    $orderField => [
                        'flags' => FILTER_REQUIRE_ARRAY
                    ]
                ]
            );
            $order = $order[$orderField];
            if (count($order ?: []) > 0) {
                $this->obj->{$orderMethod}($order);
            }
        }
    }

    /**
     * Refuses a posted host, group, user or user group that the caller may
     * not see (#3414). One id refuses the request with 404 before any write.
     *
     * The add method names the item, so a page needs no argument for this:
     * addHost is a host. On a user, addGroup is a user group.
     *
     * A page that already refuses the change with a 403 still does. That
     * check is in the save of the object, so it is asked here first.
     *
     * @param string $addMethod The add method of the tab.
     * @param array  $ids       The posted ids.
     * @param bool   $adding    True for an add, false for a remove.
     *
     * @throws \Exception code 403 when the caller may not make the change
     *
     * @return void
     */
    private function _assertItemsVisible($addMethod, array $ids, $adding = false)
    {
        $node = strtolower((string)preg_replace('/^add(Grant)?/', '', $addMethod));
        if ('group' === $node && $this->obj instanceof User) {
            $node = 'usergroup';
        }
        if (!SiteScope::isScopedNode($node)) {
            return;
        }
        if ($this->obj instanceof Site) {
            // Site::save() makes both refusals with a 403 and an audit row:
            // a site that is not the caller's, and a member they cannot see.
            // It does not judge the user group of a grant.
            Site::assertCanManage([(int)$this->obj->get('id')], 'site.edit');
            if (0 !== strpos($addMethod, 'addGrant')) {
                return;
            }
        } elseif ($adding
            && in_array($node, ['user', 'usergroup'], true)
            && ($new = array_diff($ids, (array)$this->obj->get($node . 's')))
        ) {
            // As in Role::save(), UserGroup::save() and User::save().
            if ($this->obj instanceof Role) {
                Authorization::assertCanAssignRoles([$this->obj->get('id')]);
            } elseif ($this->obj instanceof UserGroup) {
                Authorization::assertCanJoinUserGroups([$this->obj->get('id')]);
            } elseif ($this->obj instanceof User) {
                Authorization::assertCanJoinUserGroups($new);
            }
        }
        Route::assertRowsVisible($node, $ids);
    }

    /**
     * Whether the deploy post asks to update firmware first (#2457), and the
     * refusals for it: it needs tasktype.30 on top of the deploy permission,
     * and it needs an instant task. Call it before any task is created.
     *
     * @param string $subject   The subject named in the 403 ('host', 'group').
     * @param mixed  $id        The subject id, or null for a selection.
     * @param bool   $scheduled True when the posted task is not instant.
     *
     * @throws \Exception If the task is scheduled.
     *
     * @return bool
     */
    protected function _assertFirmwareFirstAllowed(
        $subject,
        $id = null,
        $scheduled = false
    ) {
        if (!isset($_POST['firmwarefirst'])) {
            return false;
        }
        if (null === $id) {
            Authorization::assertTaskType(TaskType::FIRMWARE_UPDATE, $subject);
        } else {
            Authorization::assertTaskType(
                TaskType::FIRMWARE_UPDATE,
                $subject,
                $id
            );
        }
        if ($scheduled) {
            throw new \Exception(
                _('Updating firmware first needs an instant task')
            );
        }

        return true;
    }

    /**
     * Validates the posted schedule type for the host/group deploy() create-task
     * handlers and resolves its parameters. Honors the SCHEDULE_TYPES hook,
     * rejects an unknown type, a past single-run time, or an invalid cron field.
     *
     * @throws Exception If the schedule type or any cron/time field is invalid.
     *
     * @return array Keyed: scheduleType, scheduleDeployTime (single), and
     *               min/hour/dom/month/dow (cron); unused entries are null.
     */
    protected function validateScheduleType()
    {
        $scheduleType = strtolower(
            (string)filter_input(INPUT_POST, 'scheduleType')
        );
        $scheduleTypes = [
            'cron',
            'instant',
            'single'
        ];
        self::$HookManager->processEvent(
            'SCHEDULE_TYPES',
            ['scheduleTypes' => &$scheduleTypes]
        );
        foreach ($scheduleTypes as $ind => &$val) {
            $scheduleTypes[$ind] = trim(
                strtolower(
                    $val
                )
            );
            unset($val);
        }
        if (!in_array($scheduleType, $scheduleTypes)) {
            throw new \Exception(_('Invalid scheduling type'));
        }
        $schedule = [
            'scheduleType' => $scheduleType,
            'scheduleDeployTime' => null,
            'min' => null,
            'hour' => null,
            'dom' => null,
            'month' => null,
            'dow' => null
        ];
        // Schedule Delayed/Cron checks.
        switch ($scheduleType) {
            case 'single':
                $scheduleSingleTime = filter_input(INPUT_POST, 'scheduleSingleTime');
                /*
                 * GH-1245: reject the missing time instead of scheduling now.
                 *
                 * niceDate() used to read an absent or empty value as the
                 * current time, so a single schedule with no time silently
                 * became "run immediately". It now reads empty as "no value",
                 * which would trip the past-time check below with a message
                 * that does not describe what happened.
                 */
                if (null === $scheduleSingleTime
                    || '' === trim((string) $scheduleSingleTime)
                ) {
                    throw new \Exception(_('A scheduled time is required'));
                }
                // The viewer typed this into a picker on a page rendered
                // in their own zone, so it is read in theirs and not the
                // install's -- see viewerDate(). The past-time check
                // below then compares two values that mean the same
                // thing.
                $scheduleDeployTime = self::viewerDate($scheduleSingleTime);
                if ($scheduleDeployTime < self::niceDate()) {
                    throw new \Exception(_('Scheduled time is in the past'));
                }
                $schedule['scheduleDeployTime'] = $scheduleDeployTime;
                break;
            case 'cron':
                $min = strval(
                    filter_input(INPUT_POST, 'scheduleCronMin')
                );
                $hour = strval(
                    filter_input(INPUT_POST, 'scheduleCronHour')
                );
                $dom = strval(
                    filter_input(INPUT_POST, 'scheduleCronDOM')
                );
                $month = strval(
                    filter_input(INPUT_POST, 'scheduleCronMonth')
                );
                $dow = strval(
                    filter_input(INPUT_POST, 'scheduleCronDOW')
                );
                FOGCron::validate($min, $hour, $dom, $month, $dow);
                $schedule['min'] = $min;
                $schedule['hour'] = $hour;
                $schedule['dom'] = $dom;
                $schedule['month'] = $month;
                $schedule['dow'] = $dow;
        }
        return $schedule;
    }

    /**
     * Saves the Site tab shared by the host, user, group and usergroup
     * edit pages.
     *
     * Replaces whatever memberships the object had with the one selected,
     * which is what a single dropdown can express. renderSiteTab() warns
     * first when that would drop more than one, so the replacement is
     * never silent.
     *
     * Selecting the blank option removes the object from every site. That
     * is a real choice and not an error -- but for a USER it means they
     * fall back to whatever the catch-all grants, and if there is no
     * catch-all they see nothing.
     *
     * @param string   $node   the owning node (host|user|group|usergroup)
     * @param object   $obj    the owning object
     * @param int|null $siteID the site, or null for the posted one
     *
     * @return void
     */
    protected function siteTabPost($node, $obj, $siteID = null)
    {
        self::checkAuthAndCSRF();
        if (!isset(self::$siteTabMap[$node])) {
            return;
        }
        list($route, $field, $manager) = self::$siteTabMap[$node];
        $objectID = (int)$obj->get('id');
        if ($objectID < 1) {
            return;
        }
        $siteID = (int)($siteID ?? filter_input(INPUT_POST, 'site'));
        $current = self::siteIDsFor($node, $objectID);

        // Nothing to do. Worth the check rather than delete-then-insert
        // anyway: this runs on every save of the tab, and rewriting an
        // unchanged row churns the id sequence for no reason.
        if ($siteID > 0 && $current === [$siteID]) {
            return;
        }
        if ($siteID < 1 && empty($current)) {
            return;
        }

        // Every check runs before the first write (#2791). A post that
        // names a deleted site is refused with the memberships untouched;
        // the delete used to run first and a refused post then left the
        // object in no site at all.
        $this->assertPostedSiteAllowed();

        // Putting an object in a site widens that site, and taking it out
        // narrows one, so both follow the same rule as editing the site's own
        // member tabs: a restricted user may change only the sites they
        // belong to, never the catch-all. It would otherwise let a user add
        // themselves (the user page) to any site, or remove anyone from a
        // site that is not theirs. So the chosen site AND every site the
        // object is in now are checked, even when the object is already in
        // the chosen one: the tab replaces every membership. A blank choice
        // still checks the current sites. Refused (403) before the
        // transaction, so nothing is written.
        // assertCanManage applies unique(positiveIntIds) itself.
        Site::assertCanManage(
            array_merge($current, [$siteID]),
            $node . '.edit'
        );

        // One transaction for the replace: if the insert fails after the
        // delete, the delete rolls back and the old membership stands.
        try {
            self::$DB->transaction(
                function () use ($route, $field, $manager, $objectID, $siteID) {
                    // asValue() raises Route's rethrow depth, so a failed
                    // delete throws out of the transaction, which then rolls
                    // back. Left alone, the router answers and exits inside
                    // the open transaction: the rollback is skipped, and the
                    // FAILED audit outcome it writes first dies with the
                    // connection.
                    Route::asValue(
                        function () use ($route, $field, $objectID) {
                            Route::deletemass($route, [$field => $objectID]);
                        }
                    );
                    if ($siteID < 1) {
                        return;
                    }
                    self::getClass($manager)
                        ->insertBatch(
                            [$field, 'siteID'],
                            [[$objectID, $siteID]]
                        );
                }
            );
        } catch (\Throwable $e) {
            // After the rollback, so the outcome the router would have
            // written before it exited is written on a connection that
            // commits it.
            Audit::markOutcome(Audit::FAILED, $e->getMessage());
            // Under asValue() the router's failed call throws its ENCODED
            // response body as the message. A toast shows that text, so
            // show the 'error' text alone. A failure stays a 500, as the
            // router would have answered it.
            // A failed insert throws the driver's own error, which names the
            // SQL. That goes to the log, and the toast gets the generic text.
            if ($e instanceof \PDOException) {
                Problem::logInternal($e, 'siteTabPost');
                throw new ServerFault(Problem::genericText(), 0, $e);
            }
            $router = self::_routerError($e->getMessage(), $e);
            if (null !== $router) {
                $class = '' !== $router[1] ? ServerFault::class : \Exception::class;
                throw new $class($router[0], 0, $e);
            }
            throw $e;
        }
    }
    /**
     * Refuses a post whose Site field names a site that does not exist.
     *
     * One check for the edit tab and the create forms. The create forms
     * call it before the object is inserted, so a refused post creates
     * nothing (#2791). A blank or absent field passes.
     *
     * The membership tables carry no foreign keys, and a stale row would
     * otherwise sit there granting scope for an id that could later be
     * reused by a different site.
     *
     * A create form passes its node. Then a posted site is also held to the
     * same rule as the edit tab (Site::assertCanManage): a restricted user
     * may create an object only in a site they belong to, never in the
     * catch-all. Refused (403) before the insert, so nothing is created.
     * A create that names no site follows Site::unnamedSite() (#3414), which
     * asks a restricted user with several sites to choose one (400).
     *
     * @param string $node the create form's node (host|user|group|usergroup), or
     *                     '' for the edit tab, which gates for itself
     *
     * @throws \Exception When the posted site does not exist (400), or when
     *                    the caller may not manage it (code 403).
     *
     * @return void
     */
    protected function assertPostedSiteAllowed($node = '')
    {
        $siteID = (int)filter_input(INPUT_POST, 'site');
        if ($siteID > 0 && !(new Site($siteID))->isValid()) {
            throw new \Exception(_('The selected site no longer exists'));
        }
        if ($siteID > 0 && '' !== $node) {
            Site::assertCanManage([$siteID], $node . '.create');
        }
        if ($siteID < 1 && '' !== $node) {
            Site::unnamedSite();
        }
    }
    /**
     * Applies the create form's Site field to the object just created.
     *
     * Same rule as the edit tab, so it is the same code -- but only when
     * the field was actually posted. siteAddField() renders nothing on a
     * server with no sites, and a hook may drop it; in either case the
     * absent field means "nothing was asked for", not "no site", and
     * treating it as the latter would delete the catch-all membership
     * User::save() had just given a brand new account.
     *
     * A restricted user who names no site gets their only one
     * (Site::unnamedSite()), so they can see what they made (#3414).
     *
     * @param string $node the owning node (host|user|group|usergroup)
     * @param object $obj  the object just created
     *
     * @return void
     */
    protected function siteAddPost($node, $obj)
    {
        $siteID = (int)filter_input(INPUT_POST, 'site') ?: Site::unnamedSite();
        if ($siteID < 1 && null === filter_input(INPUT_POST, 'site')) {
            return;
        }
        $this->siteTabPost($node, $obj, $siteID);
    }
    /**
     * Sets Enabled or Replicate of the posted items (#3843).
     *
     * The body of itemswitchPost() of the image, the snapin and the storage
     * sync page. The page gate asks for the edit permission of the page.
     *
     * Post: items[], field (isEnabled or toReplicate) and value (0 or 1). Not
     * "id": the page constructor loads that as the object of the page. It sets
     * the value and is no toggle, so a second request changes nothing.
     *
     * save() of the model holds the rules, writes only the changed column and
     * writes the audit change. An item that refuses does not stop the others.
     *
     * No edit hook runs: a listener of IMAGE_EDIT_POST or SNAPIN_EDIT_POST
     * reads the whole edit form.
     *
     * @return void
     */
    protected function postItemSwitch()
    {
        static::checkAuthAndCSRF();
        header('Content-type: application/json');
        $title = _('Update Fail');
        try {
            list($ids, $field, $value) = self::_postedItemSwitch();
        } catch (\Exception $e) {
            self::sendFail($e, $title);
        }
        Authorization::requirePageObjectScopeMass($this->node, $ids);
        $changed = [];
        $already = [];
        // ID => sentence.
        $refused = [];
        $serverFault = false;
        foreach ($ids as $id) {
            $name = sprintf(_('ID %d'), $id);
            try {
                if ($this->_itemSwitchOne($id, $field, $value, $name)) {
                    $changed[] = $name;
                } else {
                    $already[] = $name;
                }
            } catch (\Throwable $e) {
                $reason = $e->getMessage();
                if ($e instanceof \PDOException || $e instanceof \Error) {
                    // Its text can hold SQL or a path, so it goes to the log.
                    self::logFault("itemswitch $this->node $id: $reason");
                    $reason = _('The server reported an error. The fault log has the details.');
                    $serverFault = true;
                } elseif ($e instanceof ServerFault) {
                    $serverFault = true;
                }
                $refused[$id] = sprintf(_('Not changed: %1$s. %2$s'), $name, $reason);
            }
        }
        $lines = array_values($refused);
        if ([] !== $already) {
            array_unshift($lines, sprintf(_('No change was needed: %s.'), implode(', ', $already)));
        }
        if ([] !== $changed) {
            array_unshift($lines, sprintf(_('Changed: %s.'), implode(', ', $changed)));
        }
        $text = implode("\n", $lines);
        $detail = sprintf(
            'set %s to %d: changed %d, no change needed %d, not changed %d',
            $field,
            $value,
            count($changed),
            count($already),
            count($refused)
        );
        if ([] !== $refused) {
            Audit::markOutcome(
                [] === $changed ? Audit::FAILED : Audit::PARTIAL,
                $detail . ' (ID ' . implode(', ', array_keys($refused)) . ')'
            );
            static::jsonSend(
                $serverFault
                    ? HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                    : HTTPResponseCodes::HTTP_BAD_REQUEST,
                (string)json_encode(['error' => $text, 'title' => $title])
            );
        }
        Audit::markOutcome(Audit::ALLOWED, $detail);
        static::jsonSend(
            HTTPResponseCodes::HTTP_ACCEPTED,
            (string)json_encode(['msg' => $text, 'title' => _('Update Success')])
        );
    }
    /**
     * The checked fields of postItemSwitch().
     *
     * One item that is not an ID refuses the request: a cast would name
     * another item.
     *
     * @throws \Exception code 400
     *
     * @return array [int[] the IDs, each one once; string field; int value]
     */
    private static function _postedItemSwitch(): array
    {
        $field = self::requestParam('field');
        $value = filter_var(
            self::requestParam('value'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0, 'max_range' => 1]]
        );
        if (!in_array($field, ['isEnabled', 'toReplicate'], true) || false === $value) {
            throw new \Exception(
                _('Nothing was changed. The request does not name a setting and a value of 0 or 1.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        $items = self::requestParam('items');
        $ids = [];
        foreach (is_array($items) ? $items : [] as $item) {
            $ids[] = filter_var($item, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        }
        if ([] === $ids || in_array(false, $ids, true)) {
            throw new \Exception(
                _('Nothing was changed. The request does not name the items.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        return [array_values(array_unique($ids)), $field, $value];
    }
    /**
     * Sets the field of one item of postItemSwitch().
     *
     * @param int    $id    The ID of the item.
     * @param string $field isEnabled or toReplicate.
     * @param int    $value 0 or 1.
     * @param string $name  Gets the name of the item as soon as it is known.
     *
     * @throws \Throwable the reason, when the item was not saved
     *
     * @return bool whether the item had another value before
     */
    private function _itemSwitchOne(int $id, string $field, int $value, string &$name): bool
    {
        $Item = self::getClass($this->node, $id);
        // Before the save: save() makes a row for an ID that has none.
        self::_requireSwitchItem($Item);
        $name = (string)$Item->get('name');
        $changes = $value !== (int)$Item->get($field);
        if (!$Item->set($field, $value)->save()) {
            // Somebody can delete it between the load and the save.
            self::_requireSwitchItem(self::getClass($this->node, $id));
            throw new ServerFault(_('The database did not save it. The fault log has the details.'));
        }
        return $changes;
    }
    /**
     * Refuses an item of postItemSwitch() that has no row.
     *
     * @param FOGController $Item The item, just loaded.
     *
     * @throws \Exception
     *
     * @return void
     */
    private static function _requireSwitchItem($Item)
    {
        if ($Item->wasFound()) {
            return;
        }
        if (self::$DB->error) {
            throw new ServerFault(_('The database could not read it. The fault log has the details.'));
        }
        throw new \Exception(_('It no longer exists.'));
    }
    /**
     * Saves the new object of a create form together with its site, both or
     * neither (#3414). An object stored without its site is hidden from the
     * user who made it.
     *
     * The caller checks the site first, with assertPostedSiteAllowed().
     *
     * @param string   $node     the owning node (host|user|group|usergroup)
     * @param object   $obj      the new, unsaved object
     * @param string   $failText the page's "Add X failed!" text
     * @param int|null $siteID   the site, 0 for none, or null for the posted one
     *
     * @throws \Exception a refusal, or a ServerFault when a write failed
     *
     * @return void
     */
    protected function saveNewWithSite($node, $obj, $failText, $siteID = null)
    {
        try {
            self::$DB->transaction(
                function () use ($node, $obj, $failText, $siteID) {
                    if (!self::savePlainInsert($obj, $failText)) {
                        throw new ServerFault($failText);
                    }
                    if (null === $siteID) {
                        $this->siteAddPost($node, $obj);
                    } elseif ($siteID > 0) {
                        $this->siteTabPost($node, $obj, $siteID);
                    }
                }
            );
        } catch (\PDOException $e) {
            // The driver's text names the SQL, so it goes to the log.
            Problem::logInternal($e, 'saveNewWithSite');
            Audit::markOutcome(Audit::FAILED, $e->getMessage());
            throw new ServerFault($failText, 0, $e);
        } catch (ServerFault $e) {
            // Again after the rollback, which undoes siteTabPost()'s mark.
            Audit::markOutcome(Audit::FAILED, $e->getMessage());
            throw $e;
        }
    }
}
