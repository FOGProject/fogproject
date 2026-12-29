<?php
/**
 * Handles the display of schema and schema updating in general.
 *
 * PHP version 7.4+
 *
 * @category SchemaUpdaterPage
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Base\FOGPage;
use FOG\Db\DatabaseManager;
use FOG\Db\NodeReadSchema;
use FOG\Db\PDODB;
use FOG\Db\SchemaReconciler;
use FOG\Items\Schema;
use FOG\Router\HTTPResponseCodes;
use FOG\Util\StoredSecret;

/**
 * Handles the display of schema and schema updating in general.
 *
 * @category SchemaUpdaterPage
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SchemaUpdaterPage extends FOGPage
{
    /**
     * The relavent calling node url
     *
     * @var string
     */
    public $node = 'schema';
    /**
     * The page initializer
     *
     * @param string $name The name to work from.
     *
     * @return void
     */
    public function __construct($name = '')
    {
        parent::__construct($name);
        // The row seed has to survive this gate. A current schema is the
        // normal "nothing to do" state, but it is also exactly the state a
        // database with a carried-over 1.5 count sits in permanently -- and
        // that is the install most likely to be missing a seeded row. Bouncing
        // it to index.php made Schema::seedRequiredRows() unreachable for the
        // very case it was written for, including via the installer, which
        // POSTs its deploy to this same page.
        if (self::schemaIsCurrent()
            && !Schema::requiredRowsMissing()
        ) {
            /*
             * The installer POSTs its deploy here and reads nothing but the
             * HTTP status, so bouncing it to the dashboard made "the schema
             * is already current" indistinguishable from "the login page
             * happened to render" -- and once a plugin could send that page
             * to an identity provider instead, installfog.sh reported
             * "Updating Database...Failed!" on a healthy database.
             *
             * Only the header channel can reach this: validSchemaBootstrap()
             * accepts the URL token only while a deploy is outstanding, and
             * by definition none is here.
             */
            if (self::validSchemaBootstrap()) {
                // An up to date count can still hide a step that differs from
                // the code. Only a caller who proved the install token gets
                // here, so an anonymous GET never reads, logs or writes the
                // step hashes. Step 495 in commons/schema.php says which
                // warnings repeat.
                $check = self::_checkSteps(FOG_SCHEMA);
                self::_logStepWarnings($check['warnings']);
                self::_recordSteps($check['changed']);
                // The storage node views (#2998), rebuilt on every installer
                // run and not only when a step runs: an admin who ran the
                // printed grants by hand re-runs the installer, and this is
                // the only deploy that then reaches the rebuild. A failure is
                // logged (rebuildQuietly) and does not fail a current schema;
                // the installer reads the view count itself.
                NodeReadSchema::rebuildQuietly(self::$DB->link());
                // Stored secrets (#3156): seal any value a plain write left
                // behind while stored.key was missing. Never fails a deploy.
                StoredSecret::sweepQuietly(self::$DB->link());
                echo _('Database schema is already up to date.');
                if ('' !== $check['line']) {
                    echo "\n" . $check['line'];
                }
                // An ID this database holds and this code does not know.
                $namedLine = Schema::namedCheckLine(Schema::namedStatus());
                if ('' !== $namedLine) {
                    echo "\n" . $namedLine;
                }
                exit;
            }
            self::redirect('../management/index.php');
        }
        $this->name = _('Database Schema Installer / Updater');
    }
    /**
     * Compare the stored step hashes with the code. Reads, never writes.
     *
     * @param int $count The number of steps in this code.
     *
     * @return array 'warnings' (translated lines), 'line' (stepCheckLine()),
     *               'current' (label => hash of every section) and 'changed'
     *               (label => hash of each changed section).
     */
    private static function _checkSteps(int $count): array
    {
        $current = Schema::schemaFileHashes();
        $mismatches = Schema::stepMismatches(
            Schema::storedSteps(),
            $current,
            $count
        );
        return [
            'warnings' => Schema::stepWarnings($mismatches, $count),
            'line' => Schema::stepCheckLine($mismatches, $count),
            'current' => $current,
            'changed' => array_intersect_key(
                $current,
                array_flip($mismatches['changed'])
            ),
        ];
    }
    /**
     * The update error log: in FOG's web log directory, not the web tree.
     *
     * Anything under the web tree is served, with no session, and a failed
     * step's line carries the statement and its values. The installer reads
     * this file back after a failed deploy (updateDB in functions.sh).
     *
     * @return string the path, or '' when the directory is not usable
     */
    private static function _errorLogFile()
    {
        $dir = self::webLogDir();
        if ('' === $dir) {
            return '';
        }

        return $dir . DS . 'fog_schema_update_error.log';
    }
    /**
     * Append one message to the update error log, when it is usable.
     *
     * @param string $message the message, newline included
     *
     * @return void
     */
    private static function _updateLog($message)
    {
        $file = self::_errorLogFile();
        if ('' !== $file) {
            error_log($message, 3, $file);
        }
    }
    /**
     * Makes the update error log write-only: nobody reads it back without
     * root.
     *
     * @return void
     */
    private static function _lockErrorLog()
    {
        $file = self::_errorLogFile();
        if ('' !== $file && file_exists($file)) {
            chmod($file, 0200);
        }
    }
    /**
     * Write each warning to the update error log and to the PHP error log.
     *
     * @param array $warnings The lines from Schema::stepWarnings().
     *
     * @return void
     */
    private static function _logStepWarnings(array $warnings)
    {
        foreach ($warnings as $line) {
            self::_updateLog($line . "\n");
            error_log($line);
        }
        // Same as indexPost(): nobody reads the file back without root.
        self::_lockErrorLog();
    }
    /**
     * Save the positional steps a run finished before it lost its connection,
     * so the next run does not repeat them.
     *
     * Only transaction() replaces a dead connection, so this opens a new one.
     * Another updater can hold the lock by now. This needs no lock: it only
     * moves the version forward, over steps that this run finished, and stores
     * the hashes only when it moved it. A failure here is logged, and the lost
     * connection stays the error of the update.
     *
     * @param int   $lastApplied The last positional step that was applied.
     * @param array $applied     Label => hash of the steps this run applied.
     *
     * @return void
     */
    private static function _keepProgress(int $lastApplied, array $applied): void
    {
        try {
            PDODB::disconnect();
            self::$DB->link();
            $res = self::$DB->query(
                sprintf(
                    'UPDATE `schemaVersion` SET `vValue` = %1$d WHERE `vValue` < %1$d',
                    $lastApplied
                )
            );
            if (false !== $res->error) {
                error_log('The schema version could not be stored');
            } elseif (0 < $res->affectedRows()) {
                self::_recordSteps($applied);
            }
        } catch (\Throwable $e) {
            error_log('The schema version could not be stored: ' . $e->getMessage());
        }
    }
    /**
     * Store step hashes. A failure is logged and never fails the update.
     *
     * @param array $hashes Label => hash.
     *
     * @return void
     */
    private static function _recordSteps(array $hashes)
    {
        if (!Schema::recordSteps($hashes)) {
            error_log('Schema step hashes could not be stored');
        }
    }
    /**
     * The first page displayed if on GUI
     *
     * @return void
     */
    public function index(...$args)
    {
        $this->title = _('Database Schema Installer / Updater');
        $vals = [
            "\n",
        ];

        // Established install, no admin session: an admin login is the
        // credential here, so render the login form itself rather than an
        // update button that can only 403. It has to be THIS page: while the
        // schema is stale DatabaseManager::establish() redirects every other
        // request here, so there is no reachable login page to send them to.
        // page.class.php already loads fog.login.js for any invalid user, so
        // the form is wired up, and it reloads ?node=schema on success.
        //
        // validSchemaBootstrap() first, though: a caller holding the install
        // token must not be sent to a login form. Logging in reads the schema
        // this deploy is about to create, so on an upgrade that form cannot be
        // passed at all -- see GH-927. The token IS the credential in that
        // case, exactly as it is for the installer's own header.
        if (!self::validSchemaBootstrap()
            && self::hasFogUsers()
            && !self::isSchemaAdmin()
        ) {
            // A non-admin who is already signed in gets bounced here by the
            // same stale-schema redirect. They are shown the way out rather
            // than a login form, because the form does not work for them:
            // page.class.php only enqueues fog.login.js when the user is
            // INVALID, so for a signed-in user nothing intercepts the submit,
            // the browser posts natively, and loginPost() answers with
            // Content-type: application/json -- a raw JSON blob on screen
            // instead of a reloaded page.
            //
            // Sending them through logout is also the honest sequence: it
            // ends the session that cannot do this, and the login form they
            // land on afterward is the wired one. Logout survives the
            // stale-schema redirect for exactly this reason (see the
            // carve-out in DatabaseManager::establish()).
            if (self::$FOGUser && self::$FOGUser->isValid()) {
                printf(
                    // alert-link, not btn-primary: a .btn inside a .alert
                    // renders its label unreadably dark on the fill under the
                    // dark theme. .alert-link is Bootstrap's own mechanism for
                    // a link in this exact placement -- it takes its color
                    // from --bs-alert-link-color, which the alert variant
                    // defines per theme -- so it is legible in both without
                    // this page having to know anything about the palette.
                    '<div class="container-fluid pt-3">'
                    . '<div class="alert alert-warning" role="alert">'
                    . '<p class="mb-1"><strong>%s</strong> %s</p>'
                    . '<a href="../management/index.php?node=logout" '
                    . 'class="alert-link">%s</a>'
                    . '</div></div>',
                    \Initiator::e(
                        sprintf(
                            _('Signed in as %s.'),
                            self::$FOGUser->get('name')
                        )
                    ),
                    \Initiator::e(
                        _(
                            'Applying a database schema update requires an '
                            . 'administrator account.'
                        )
                    ),
                    \Initiator::e(_('Log out and sign in as an administrator'))
                );
                return;
            }
            ProcessLogin::mainLoginForm();
            return;
        }
        // A step that differs from the code is shown here. This view only
        // reads: the update run stores the hashes. Only a signed-in schema
        // admin gets the check, so the installer's anonymous probe of a fresh
        // install (no users yet) does no new work here.
        $stepCheck = self::isSchemaAdmin()
            ? self::_checkSteps(FOG_SCHEMA)
            : ['warnings' => []];
        if ($stepCheck['warnings']) {
            echo '<div class="alert alert-warning" role="alert" '
                . 'id="schema-step-warnings">';
            echo '<h5 class="alert-heading">'
                . \Initiator::e(_('Schema steps that differ from this code'))
                . '</h5>';
            foreach ($stepCheck['warnings'] as $line) {
                echo '<p class="mb-1">' . \Initiator::e($line) . '</p>';
            }
            echo '</div>';
        }
        $buttons = self::makeButton(
            'schema-send',
            _('Install/Update now'),
            'btn btn-primary d-none runningdb float-end'
        );

        echo self::makeFormTag(
            '',
            'schema-update-form',
            $this->formAction,
            'post',
            'application/x-www-form-urlencoded',
            true
        );
        // Carry the token into the POST so the deploy runs without a session.
        // Emitted solely to a caller who already proved possession, and only
        // while a deploy is outstanding -- so it is never disclosed, and it
        // stops working the moment this deploy brings the schema up to date.
        // Not gated on hasFogUsers(): an upgrade has users and still needs
        // this path, which is the whole of GH-927.
        if (self::installTokenParam()) {
            echo '<input type="hidden" name="fogtoken" value="'
                . \Initiator::e(FOG_SCHEMA_INSTALL_TOKEN)
                . '"/>';
        }
        echo '<div class="card" id="schema-modify">';
        echo '<div class="card-body">';
        echo '<!-- Schema Update -->';
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">';
        echo _('Database Install | Update');
        echo '</h4>';
        echo '</div>';

        echo '<div class="card-body">';

        // DB Running
        echo '<div class="d-none runningdb" id="runningdb">';
        echo '<p class="form-text">';
        // Each sentence is one msgid, so a translator can reorder its words
        // (GH-2409). They used to be built from fragments.
        echo _(
            'To back up your FOG database yourself, run the command below in'
            . ' a terminal. It saves the backup in the directory you run it'
            . ' from.'
        );
        echo '</p>';
        echo '<hr/>';
        echo '<p class="form-text">';
        printf(
            _(
                'Your FOG database schema is not up to date, either because'
                . ' you have updated or because this is a new FOG'
                . ' installation. If this is an upgrade, a database backup is'
                . ' stored on your FOG server, by default under %s. If'
                . ' anything goes wrong, this backup lets you return to the'
                . ' previous install.'
            ),
            '/home/fogDBbackups'
        );
        echo '</p>';
        echo '<pre><code>';
        echo 'mysqldump --allow-keywords -x -v fog > fogbackup.sql';
        echo '</code></pre>';
        echo '</div>';

        // Completed Update.
        echo '<div class="d-none" id="completed">';
        echo '<p class="form-text">';
        // The link markup is passed in, so the translation carries only the
        // words, and the link is always closed. It was once left open, and
        // every panel after it rendered as part of one link.
        printf(
            _('Click %shere%s to log in.'),
            '<a href="../management/index.php">',
            '</a>'
        );
        echo '</p>';
        echo '</div>';

        // DB Not Running
        echo '<div class="d-none" id="stoppeddb">';
        echo '<p class="form-text">';
        printf(
            _(
                'Your database connection appears to be invalid. FOG is'
                . ' unable to communicate with the database. Please check'
                . ' your credentials in %s. Also confirm that the database'
                . ' service is running and that its filesystem has enough'
                . ' free space.'
            ),
            // The installer writes the config to commons/. The old text named
            // src/fog/config.class.php, a path that does not exist.
            \Initiator::e(
                dirname(__DIR__, 2) . DS . 'commons' . DS . 'config.class.php'
            )
        );
        echo '</p>';
        echo '<pre id="dberror" class="d-none"></pre>';
        echo '</div>';

        echo '</div>';
        echo '</div>';
        echo '</div>';
        echo '<div class="card-footer">';
        echo $buttons;
        echo '</div>';
        echo '</div>';
        echo '</form>';
    }
    /**
     * When a form is submitted, this function handles it.
     *
     * @return void
     */
    public function indexPost()
    {
        header('Content-type: application/json');
        // Defense in depth: the dispatcher already gates this. Three tiers,
        // keyed on the credential *channel* rather than on install state,
        // because the installer's own non-interactive update runs on upgrades
        // too -- where users already exist and no session is possible. See
        // FOGBase::installTokenHeader()/installTokenParam().
        if (self::installTokenHeader()) {
            // Tier 1, the installer. A header cannot be driven cross-site.
        } elseif (self::isSchemaAdmin()) {
            // Tier 2, a human upgrading. The dispatcher's checkAuthAndCSRF()
            // has already enforced CSRF on this POST; isSchemaAdmin() tightens
            // is_authorized(), which also admits uType 1 mobile users.
        } elseif (self::schemaNeedsDeploy() && self::installTokenParam()) {
            // Tier 3, browser bootstrap. Dies once this deploy brings the
            // schema up to date, which is the point -- this is the copy of the
            // token that reaches stdout, install logs and browser history.
            // Gated on a deploy being outstanding rather than on the install
            // being userless: an upgrade has users and is exactly when the
            // Tier 2 login is unusable. GH-927.
        } else {
            $this->jsonSend(HTTPResponseCodes::HTTP_FORBIDDEN, json_encode(
                [
                    'error' => _('Unauthorized'),
                    'title' => _('Schema Update Fail')
                ]
            ));
        }
        // One updater at a time for this database. Two admins, or an admin and
        // the installer, would otherwise run the same steps together. The
        // lock is the connection's: the finally below releases it, and so does
        // the end of the request. A lock query that fails is not a held lock:
        // with no connection the check inside the try reports it.
        if (!Schema::acquireUpdateLock()) {
            $this->jsonSend(HTTPResponseCodes::HTTP_CONFLICT, json_encode(
                [
                    'error' => _(
                        'Another schema update is running on this '
                        . 'database. Wait for it to finish.'
                    ),
                    'title' => _('Schema Update Fail')
                ]
            ));
        }
        include sprintf(
            '%s%scommons%sschema.php',
            BASEPATH,
            DS,
            DS
        );
        $errors = [];
        $serverFault = false;
        // True when the database holds a named step this code does not know.
        $conflict = false;
        // Set inside the try once the check has run, and carried by the error
        // reply too, so a failed run does not lose them.
        $warnings = [];
        $stepCheck = '';
        $namedCheck = '';
        try {
            if (!DatabaseManager::getLink()) {
                throw new \Exception(_('Database connection unavailable.'));
            }
            // portableDdl() needs MySQL expression defaults, from 8.0.13.
            // Refuse an older MySQL before any step runs against it.
            $serverVersion = SchemaReconciler::serverVersion();
            if (SchemaReconciler::isUnsupportedMysql($serverVersion)) {
                throw new \Exception(
                    sprintf(
                        _(
                            'FOG needs MariaDB, or MySQL 8.0.13 or newer. '
                            . 'This server runs MySQL %s.'
                        ),
                        $serverVersion
                    )
                );
            }
            // A database that holds a named step this code does not know ran
            // newer code. Run nothing against it and say which steps.
            $named = Schema::namedStatus();
            if ($named['unknown']) {
                $conflict = true;
                $namedCheck = Schema::namedCheckLine($named);
                throw new \Exception(
                    sprintf(
                        _('This database ran schema steps this version does not know: %s. Update FOG on this server.'),
                        implode(
                            ', ',
                            array_filter(
                                $named['unknown'],
                                [Schema::class, 'isValidNamedId']
                            )
                        )
                    )
                );
            }
            // Whether there is any INDEXED work. There may be none and still
            // be work to do: the reconcile and the required-row seed below are
            // keyed on what the database actually looks like, not on a
            // position in the array, and they are the only repair a database
            // whose vValue already exceeds the array length can ever get. That
            // used to return here before either of them ran, which is what
            // left such a server permanently "up to date" AND permanently
            // missing whatever a later step was supposed to insert.
            $hasIndexed = count($this->schema) > self::$mySchema;
            // A named step that is pending is work too. A ledger that cannot
            // be read is not "no work": the run below reports it.
            $hasWork = $hasIndexed
                || [] !== $named['pending']
                || null !== $named['error'];
            $items = $hasIndexed
                ? array_slice(
                    $this->schema,
                    self::$mySchema,
                    null,
                    true
                )
                : [];
            // Compare the stored step hashes before any step runs. The hashes
            // are of the source text of schema.php, so they do not depend on
            // what the steps build at run time.
            $check = self::_checkSteps(count($this->schema));
            $warnings = $check['warnings'];
            $stepCheck = $check['line'];
            self::_logStepWarnings($warnings);
            $start = self::$mySchema;
            $lastApplied = $start;
            $newSchema = new Schema(1);
            $sqlMode = self::_relaxZeroDateChecks();
            foreach ((array)$items as $version => $updates) {
                foreach ((array)$updates as $update) {
                    if (!self::_runStatement(
                        $update,
                        $version + 1,
                        $this->schema[$version],
                        $serverVersion,
                        $errors
                    )) {
                        break 2;
                    }
                }
                // A callable can hide that its connection died. Then the step
                // did not run, so it must not count as applied.
                if (null !== Schema::updateLockLost()) {
                    break;
                }
                $newSchema->set('version', $version + 1);
                $lastApplied = $version + 1;
            }
            // Named steps, once the positional steps are done and none
            // failed. A named step may rely on the table or column a
            // positional step made. It runs before the reconcile, as the
            // positional steps do.
            if (!$errors && $lastApplied >= FOG_SCHEMA) {
                $namedRun = Schema::runNamedSteps(
                    function ($statement, $id, $statements) use (
                        &$errors,
                        $serverVersion
                    ) {
                        return self::_runStatement(
                            $statement,
                            $id,
                            $statements,
                            $serverVersion,
                            $errors
                        );
                    }
                );
                $namedFault = $namedRun['error'];
                if (null === $namedFault && $namedRun['unknown']) {
                    $namedFault = sprintf(
                        _('This database ran schema steps this version does not know: %s. Update FOG on this server.'),
                        implode(', ', $namedRun['unknown'])
                    );
                }
                if (null !== $namedFault) {
                    $errors[] = sprintf(
                        "%s: %s\n",
                        _('Named schema step'),
                        $namedFault
                    );
                    self::_updateLog(
                        sprintf("%s: %s\n", _('Named schema step'), $namedFault)
                    );
                    error_log(
                        sprintf('%s: %s', _('Named schema step'), $namedFault)
                    );
                }
                self::schemaIsCurrent(true);
            }
            $namedCheck = Schema::namedCheckLine(Schema::namedStatus());
            // The hash of each label this run applied
            // ($start < label <= $lastApplied).
            $applied = [];
            foreach ($check['current'] as $label => $hash) {
                if ($label > $start && $label <= $lastApplied) {
                    $applied[$label] = $hash;
                }
            }
            // Without the update lock nothing below may run: another updater
            // may be at work, and the relaxed sql_mode is gone too.
            $stopIfLockLost = function () use (
                $lastApplied,
                $start,
                $applied,
                &$serverFault
            ) {
                $lost = Schema::updateLockLost();
                if (null === $lost) {
                    return;
                }
                if ($lastApplied > $start) {
                    self::_keepProgress($lastApplied, $applied);
                }
                self::_updateLog($lost);
                error_log($lost);
                $serverFault = true;
                throw new \Exception($lost);
            };
            $stopIfLockLost();
            // Structural reconcile, after every update run.
            //
            // Deliberately NOT an indexed step. vValue is a count of applied
            // array elements, so a step only ever runs for installs sitting
            // below it: index 318 will never fire again for anyone already at
            // 319, and a divergence introduced after that would go unrepaired
            // until someone remembered to append another reconciler step.
            // Running it here ties the reconcile to "an update happened"
            // rather than to a position in the array, so it keeps working for
            // divergences that do not exist yet.
            //
            // 1.5.x was meant to be frozen but keeps taking security-driven
            // schema changes, so the branches will go on filling the same
            // indexes with different migrations. This is what makes that
            // survivable without per-divergence maintenance.
            //
            // Costs one information_schema read and no DDL when there is
            // nothing to repair, which is the normal case.
            $reconcile = SchemaReconciler::reconcile();
            if (is_string($reconcile)) {
                $errors[] = sprintf(
                    "%s: %s\n",
                    _('Schema reconcile'),
                    $reconcile
                );
                // Both destinations on purpose. The file keeps this next to
                // the updater's other failures, but it is chmod'd to 0200
                // when the run finishes, so nobody
                // can read it back without root. Mirroring to the PHP error
                // log is what makes the failure actually diagnosable.
                self::_updateLog(
                    sprintf("%s: %s\n", _('Schema reconcile'), $reconcile)
                );
                error_log(
                    sprintf('%s: %s', _('Schema reconcile'), $reconcile)
                );
            }
            // Also the hash of each label reported as changed. The table exists
            // by now on an upgrade that ran step 495. Storing must never fail
            // an update.
            self::_recordSteps($applied + $check['changed']);
            // Before the row seed: the relaxed mode is for ALTERs on legacy
            // tables, not for writes.
            self::_restoreSqlMode($sqlMode);
            // Required rows, seeded by identity rather than by array position.
            // Same rationale as the reconcile above -- see
            // Schema::seedRequiredRows() -- but for row data, which the
            // reconciler is declared never to touch.
            $seeded = Schema::seedRequiredRows();
            if (is_string($seeded)) {
                $errors[] = sprintf("%s: %s\n", _('Schema row seed'), $seeded);
                self::_updateLog(
                    sprintf("%s: %s\n", _('Schema row seed'), $seeded)
                );
                error_log(sprintf('%s: %s', _('Schema row seed'), $seeded));
                $seeded = 0;
            }
            // The views a storage node reads through (#2998, ADR 0063), made
            // after every schema deploy so a new column appears in its view.
            // A rebuild that fails fails the deploy, as a failed step does:
            // the admin sees the error text, and the next deploy tries again.
            if (!NodeReadSchema::rebuildQuietly(self::$DB->link())) {
                $viewError = sprintf(
                    "%s: %s\n",
                    _('Storage node views'),
                    NodeReadSchema::lastError()
                );
                $errors[] = $viewError;
                self::_updateLog($viewError);
            } elseif (NodeReadSchema::skipped()) {
                // An external database whose account may not create the
                // node database: logged, not a failure (rebuildQuietly()).
                self::_updateLog(
                    sprintf(
                        "%s: %s\n",
                        _('Storage node views skipped; grant the account CREATE on the node database'),
                        NodeReadSchema::lastError()
                    )
                );
            }
            // Stored secrets (#3156), sealed after the columns are widened
            // and the plugins' tables exist. It never fails the deploy.
            StoredSecret::sweepQuietly(self::$DB->link());
            // The connection can also drop in the repairs above.
            $stopIfLockLost();
            if (!$newSchema->save()
                || count($errors) > 0
            ) {
                $serverFault = true;
                throw new \Exception(_('Unable to update schema'));
            }
            // Reported only once everything above has actually run, so a
            // server with no indexed steps left still gets its reconcile and
            // its row seed before being told there was nothing to do.
            // A warning takes the full success reply below instead.
            // 200, not 204: a 204 has no body, so the page could not read
            // this message and showed a red "Bad Response" toast (#2983).
            // The installer accepts any status below 300.
            if (!$hasWork && $seeded < 1 && empty($warnings)) {
                // jsonSend() exits, which skips the finally below.
                Schema::releaseUpdateLock();
                $this->jsonSend(HTTPResponseCodes::HTTP_SUCCESS, json_encode(
                    [
                        'msg' => _('Update not required'),
                        'title' => _('Update Not Required')
                    ]
                ));
            }
            $db = self::$DB->returnThis();
            self::$DB->currentDb($db);
            $code = HTTPResponseCodes::HTTP_SUCCESS;
            $msg = json_encode(
                [
                    'msg' => implode(
                        "\n",
                        array_merge(
                            [_('Schema updated successfully!')],
                            $warnings
                        )
                    ),
                    'stepCheck' => $stepCheck,
                    'namedCheck' => $namedCheck,
                    'warnings' => $warnings,
                    'title' => _('Schema Update Success')
                ]
            );
        } catch (\Exception $e) {
            $code = (
                $conflict ?
                HTTPResponseCodes::HTTP_CONFLICT :
                (
                    $serverFault ?
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR :
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                )
            );
            $msg = json_encode(
                [
                    'error' => $e->getMessage(),
                    'stepCheck' => $stepCheck,
                    'namedCheck' => $namedCheck,
                    'warnings' => $warnings,
                    'title' => _('Schema Update Fail')
                ]
            );
            if ($serverFault) {
                $fatal = implode("\n", $errors);
                self::_updateLog($fatal);
            };
        } finally {
            Schema::releaseUpdateLock();
        }
        self::_lockErrorLog();
        $this->jsonSend($code, $msg);
    }
    /**
     * Run one statement of a step: a positional step and a named step share
     * this, so both tolerate the same error codes, repair a missing table the
     * same way, and write the same error text and log.
     *
     * @param mixed  $update        The statement: SQL, a callable, or empty.
     * @param mixed  $id            The step number or ID, for the messages.
     * @param mixed  $context       The step's statements, for the messages.
     * @param string $serverVersion The server version, for portableDdl().
     * @param array  $errors        Receives the error text on a failure.
     *
     * @return bool True when the statement stands: it ran, was empty, or hit
     *              a tolerated code. False after the failure is recorded in
     *              $errors and the update log.
     */
    private static function _runStatement(
        $update,
        $id,
        $context,
        $serverVersion,
        array &$errors
    ) {
        if (!$update) {
            return true;
        }
        if (is_string($update)) {
            // schema.php is written for MariaDB; rewrite the
            // TEXT/BLOB defaults for MySQL, as the reconciler
            // does for the manifest.
            $update = SchemaReconciler::portableDdl(
                $update,
                $serverVersion
            );
        }
        if (is_callable($update)) {
            $result = $update();
            if (is_string($result)) {
                $errors[] = sprintf(
                    "%s: %s\n",
                    _('Update ID'),
                    $id
                )
                . ' '
                . sprintf(
                    "%s: %s\n",
                    _('Function Error'),
                    $result
                )
                . ' '
                . sprintf(
                    "%s: %s\n",
                    _('Function'),
                    print_r($update, 1)
                );
                self::_updateLog(
                    sprintf(
                        "%s: %s\n",
                        _('Update ID'),
                        $id
                    )
                );
                self::_updateLog(
                    sprintf(
                        "%s: %s\n",
                        _('Function Error'),
                        $result
                    )
                );
                self::_updateLog(
                    sprintf(
                        "%s: %s\n",
                        _('Function'),
                        print_r($update, 1)
                    )
                );
                return false;
            }
        } elseif (false !== self::$DB->query($update)->error) {
            $skiperrs = [
                1050, // Can't drop not exist
                1054, // Column not found.
                1060, // Duplicate column name
                1061, // Duplicate index/key name
                1062, // Duplicate entry
                1091  // Table not exist.
            ];
            $err = self::$DB->errorCode;
            if (in_array($err, $skiperrs)) {
                return true;
            }
            if (self::_repairAndRetry($update, $err, $skiperrs)) {
                return true;
            }
            $errors[] = sprintf(
                "%s: %s\n",
                _('Update ID'),
                $id
            )
            . ' '
            . sprintf(
                "%s: %s\n",
                _('Database Error'),
                // Written to the updater's error log; PDODB's
                // debug tail would add the
                // statement's bound values to it.
                self::stripQueryDebug(self::$DB->error)
            )
            . ' '
            . sprintf(
                "%s: %s\n",
                _('Variable contains'),
                print_r($context, 1)
            )
            . ' '
            . sprintf(
                "%s: %s\n",
                _('Database SQL'),
                $update
            );

            self::_updateLog(
                sprintf(
                    "%s: %s\n",
                    _('Update ID'),
                    $id
                )
            );
            self::_updateLog(
                sprintf(
                    "%s: %s\n",
                    _('Database Error'),
                    // Same text, into the updater's error log;
                    // the debug tail would add bound values.
                    self::stripQueryDebug(self::$DB->error)
                )
            );
            self::_updateLog(
                sprintf(
                    "%s: %s\n",
                    _('Variable contains'),
                    print_r($context, 1)
                )
            );
            self::_updateLog(
                sprintf(
                    "%s: %s\n",
                    _('Database SQL'),
                    $update
                )
            );
            return false;
        }
        return true;
    }
    /**
     * Repair the structure and run the statement once more after a 1146.
     *
     * 1146 means the step names a table this database never got. Steps are
     * positions, not identities, and 1.5.x fills the same positions with
     * different migrations: 1.5.10.2518 arrives at 288, so 1.6's
     * `CREATE TABLE fileDeleteQueue` (`// 287`) is skipped and `// 290`
     * ALTERs a table that is not there. The reconcile after the loop creates
     * it, but only once the update has already failed, so the installer
     * printed "Failed!" and a second run was needed. This runs that repair at
     * the point of failure instead.
     *
     * Any other error is left to the caller. So is a repair that does not
     * succeed, and a retry that still fails: one repair, one retry.
     *
     * @param string        $update   the statement that failed
     * @param int|string    $err      its MySQL error number
     * @param array         $skiperrs the codes the updater tolerates
     * @param callable|null $repair   SchemaReconciler::reconcile() unless given
     *
     * @return bool true when the statement now stands
     */
    private static function _repairAndRetry(
        $update,
        $err,
        array $skiperrs,
        $repair = null
    ) {
        if (1146 != $err) {
            return false;
        }
        if (true !== call_user_func($repair ?: [SchemaReconciler::class, 'reconcile'])) {
            // Leave the statement's own error behind for the caller to
            // report, not whatever the repair ran last.
            self::$DB->query($update);
            return false;
        }
        if (false === self::$DB->query($update)->error) {
            return true;
        }
        return in_array(self::$DB->errorCode, $skiperrs);
    }
    /**
     * Drop NO_ZERO_DATE and NO_ZERO_IN_DATE from this session's sql_mode.
     *
     * Forum 18266. Tables built before GH-1245 can carry a column whose
     * DEFAULT is '0000-00-00 00:00:00' -- on MySQL a second TIMESTAMP NOT
     * NULL column got one implicitly. Any ALTER TABLE re-checks EVERY
     * column's default, not only the one it names. So under MySQL's stock
     * sql_mode, step 344's MODIFY of hosts.hostLastDeploy fails with 1067
     * "Invalid default value for 'hostSecTime'", and the update stops on the
     * very step that removes that default. The reconcile's ALTERs meet the
     * same check, so the relaxed mode covers them too.
     *
     * Which columns carry one depends on each server's history, so no step
     * can list them. This covers the updater's own connection only, for the
     * steps and the reconcile. STRICT_TRANS_TABLES stays on, and every other
     * request still runs under the server's own sql_mode.
     *
     * @return string|false the sql_mode to restore, or false if unread
     */
    private static function _relaxZeroDateChecks()
    {
        $mode = self::$DB
            ->query('SELECT @@SESSION.sql_mode AS `mode`')
            ->fetch()
            ->get('mode');
        if (!is_string($mode)) {
            return false;
        }
        $keep = array_diff(
            explode(',', $mode),
            ['NO_ZERO_DATE', 'NO_ZERO_IN_DATE']
        );
        self::$DB->query(
            sprintf(
                'SET SESSION sql_mode = %s',
                self::$DB->escape(implode(',', $keep))
            )
        );
        return $mode;
    }
    /**
     * Put back the sql_mode _relaxZeroDateChecks() replaced.
     *
     * @param string|false $mode the sql_mode it returned
     *
     * @return void
     */
    private static function _restoreSqlMode($mode)
    {
        if (!is_string($mode)) {
            return;
        }
        self::$DB->query(
            sprintf('SET SESSION sql_mode = %s', self::$DB->escape($mode))
        );
    }
}
