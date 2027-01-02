<?php
/**
 * Writes the audit trail.
 *
 * PHP version 7.4+
 *
 * @category Audit
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Audit;

use FOG\Auth\Identity;
use FOG\Auth\Redaction;
use FOG\Base\FOGBase;
use FOG\Db\PDODB;
use FOG\Items\AuditChange;
use FOG\Items\AuditLog;
use FOG\Items\User;
use FOG\Managers\AuditLogManager;
use FOG\Router\RouteAuth;

/**
 * Writes the audit trail.
 *
 * The one place that creates AuditLog rows. Callers describe what happened;
 * this fills in the ambient facts about the request -- who, from where, how
 * they authenticated, which request this was -- so no call site has to
 * remember them and none of them can disagree.
 *
 * ADR 0021.
 *
 * THE CORRELATION ID IS REQUEST-SCOPED STATIC STATE, on purpose. FOG already
 * does this deliberately in the closest analogous place: Route::$_rethrowDepth
 * is static specifically so a nested call inherits an outer decision, and its
 * docblock says so. A correlation id is the same thing.
 *
 * It is generated WITHOUT firing a hook and read without one, and that is
 * load bearing rather than stylistic. Route::sensitiveFieldMap() carries
 * forty lines on the trap: processEvent() populates its known-event list by
 * calling Route::getIds('hookevent'), which re-enters Route, which asks for
 * the map again -- "an OOM in ~40 frames". Anything on this path that fired
 * an event could do the same, and it would do it inside the code that is
 * supposed to be recording the failure.
 *
 * NOTHING HERE THROWS. An audit write must not turn a working login into a
 * 500. record() returns the row or false, and the callers that MUST NOT
 * proceed without a row -- shrinking or disabling the trail, ADR 0021
 * Decision 10 -- are the ones that check it. That is a deliberate split:
 * silence is acceptable for recording an event, never for reducing the
 * record.
 *
 * @category Audit
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Audit extends FOGBase
{
    /**
     * The action was permitted and carried out.
     */
    const ALLOWED = 'allowed';
    /**
     * Authorization or authentication refused it.
     */
    const DENIED = 'denied';
    /**
     * It was permitted and then went wrong.
     */
    const FAILED = 'failed';
    /**
     * An iterating action where some objects landed and some did not.
     */
    const PARTIAL = 'partial';
    /**
     * Authentication event types.
     *
     * Dot-namespaced so a reader can filter a family with a prefix, and
     * machine-readable rather than prose: the sentence a person reads is
     * built from these at READ time, in the reader's locale (ADR 0020
     * Decision 5).
     */
    const LOGIN = 'auth.login';
    const LOGOUT = 'auth.logout';
    const LOGIN_FAILED = 'auth.login.failed';
    const TOKEN_REJECTED = 'auth.token.rejected';
    const API_DENIED = 'auth.api.denied';
    /*
     * API token lifecycle (ADR 0027). Recorded because the credential
     * itself cannot be: the table holds only a hash, so once a token is
     * gone there is no artifact left to reason about. These rows are the
     * only record that it ever existed, who minted it and who took it away.
     *
     * TOKEN_ISSUED carries the OWNER as its subject and the issuer as
     * createdBy, so "an admin minted a credential for somebody else" is
     * never ambiguous after the fact.
     */
    const TOKEN_ISSUED = 'apitoken.issued';
    const TOKEN_ENABLED = 'apitoken.enabled';
    const TOKEN_DISABLED = 'apitoken.disabled';
    const TOKEN_DELETED = 'apitoken.deleted';
    /**
     * A refused attempt to set another user's legacy token
     * (UserManagement::userAPIPost()).
     */
    const USER_TOKEN = 'user.token';
    // A sign-in turned the API access of an account off or on (#4384). The
    // subject is the account. The change rows hold the old and new values.
    const USER_API_SIGN_IN = 'user.api.signin';
    /*
     * OAuth client lifecycle and token requests (ADR 0054). The secret and
     * its hash are never recorded, only the client id. OAUTH_TOKEN_ISSUED and
     * OAUTH_TOKEN_REFUSED are written by the token endpoint, the refusal with
     * the RFC 6749 error code in its text and once per address, client,
     * reason and minute (ADR 0054 D7).
     */
    const OAUTH_CLIENT_CREATED = 'oauthclient.created';
    const OAUTH_CLIENT_ENABLED = 'oauthclient.enabled';
    const OAUTH_CLIENT_DISABLED = 'oauthclient.disabled';
    const OAUTH_CLIENT_ROTATED = 'oauthclient.rotated';
    const OAUTH_CLIENT_DELETED = 'oauthclient.deleted';
    const OAUTH_TOKEN_ISSUED = 'oauth.token.issued';
    const OAUTH_TOKEN_REFUSED = 'oauth.token.refused';
    /*
     * The Create replication token card on Remote FOG Servers (#3043). It
     * makes an API-only user, grants it the role Remote Image Replication and
     * issues one token (APIToken::generate writes TOKEN_ISSUED). The token
     * is never recorded.
     */
    const REMOTE_PULL_USER_CREATED = 'remoteserver.pulluser.created';
    const REMOTE_PULL_ROLE_GRANTED = 'remoteserver.pulluser.role';
    /*
     * Host binding on Remote FOG Servers (#3680). The subject is the local
     * host. The change rows name the source server and the source host.
     */
    const REMOTE_HOST_BIND = 'remote.host.bind';
    const REMOTE_HOST_RELEASE = 'remote.host.release';
    /*
     * Boot PIN lifecycle (#2213). A PIN is a credential the iPXE menu
     * accepts for one multicast session. Recorded on issue and revoke, on a
     * use, and on a refusal -- a wrong PIN, or a key that is locked out. The
     * PIN itself is never recorded, only the subject it opens.
     */
    const BOOTPIN_ISSUED = 'bootpin.issued';
    const BOOTPIN_REVOKED = 'bootpin.revoked';
    const BOOTPIN_USED = 'bootpin.used';
    const BOOTPIN_REJECTED = 'bootpin.rejected';
    // An administrator who holds bootpin.reveal read an image PIN again.
    // Recorded as the PIN's id, never the PIN.
    const BOOTPIN_REVEALED = 'bootpin.revealed';
    /*
     * An administrator asked a storage node to turn a marked share on or off
     * (#3818). The subject is the node. The text names the share and on or
     * off.
     */
    const NODESHARE_SWITCH = 'nodeshare.switch';
    // An administrator added, changed or removed a storage pool of a node
    // (#3995). The subject is the node. The text names the folder and, for a
    // change, the old and the new value.
    const STORAGENODE_POOL_ADDED = 'storagenode.pool.added';
    const STORAGENODE_POOL_CHANGED = 'storagenode.pool.changed';
    const STORAGENODE_POOL_REMOVED = 'storagenode.pool.removed';
    // An administrator took the folder of a node as a new image store (#4177).
    // The subject is the node. The text names the folder, the old ID and the
    // new one.
    const STORAGENODE_STORE_RENEWED = 'storagenode.store.renewed';
    // An administrator named an image store, or took its name away (#4248). The
    // subject is a node that leads to the store and that the administrator sees.
    // The text has the number of the store, and the old and the new name.
    const IMAGESTORE_RENAMED = 'imagestore.renamed';
    // An administrator changed the minimum of free space of an image store
    // (#4248). The subject is as for the name. The text has the number of the
    // store, and the old and the new minimum in bytes.
    const IMAGESTORE_MINIMUM = 'imagestore.minimum';
    /*
     * Deploy by hardware model (#3584). A machine with no login started the
     * image of its model, or was refused one. The strings the machine
     * reported are in the text.
     */
    const MODEL_DEPLOY_STARTED = 'modeldeploy.started';
    const MODEL_DEPLOY_REFUSED = 'modeldeploy.refused';
    /*
     * iPXE menu item passwords (#2254). An administrator sets or clears the
     * password on a menu item; a technician at the iPXE menu opens a
     * protected item (unlocked) or is refused (rejected). The password
     * itself is never recorded, only the item it protects.
     */
    const IPXEMENU_UNLOCKED = 'ipxemenu.unlocked';
    const IPXEMENU_REJECTED = 'ipxemenu.rejected';
    const IPXEMENU_PASSWORD_SET = 'ipxemenu.password.set';
    const IPXEMENU_PASSWORD_CLEARED = 'ipxemenu.password.cleared';
    // An administrator changed the networks a menu item is limited to
    // (#2313). Recorded as the item and the scope ids it now names.
    const IPXEMENU_NETWORKS_SET = 'ipxemenu.networks.set';
    // Recently Deleted (#2445). A deleted menu item moved to the bin, an
    // administrator restored it, or removed it from the bin for good.
    const IPXEMENU_DELETED = 'ipxemenu.deleted';
    const IPXEMENU_RESTORED = 'ipxemenu.restored';
    const IPXEMENU_PURGED = 'ipxemenu.purged';
    /*
     * VLAN interfaces (#2313). An administrator asks for a change (requested);
     * the daemon, which applies it as root, records that the administrator
     * confirmed it (confirmed), that the server undid it because nobody did
     * (rolledback), that it was refused when checked again (refused), and
     * that an interface was removed (removed). The subject is the row; the
     * text names the interface and never a credential.
     */
    const VLAN_REQUESTED = 'vlan.requested';
    const VLAN_CONFIRMED = 'vlan.confirmed';
    const VLAN_ROLLEDBACK = 'vlan.rolledback';
    const VLAN_REFUSED = 'vlan.refused';
    const VLAN_REMOVED = 'vlan.removed';
    /*
     * Server names (#2313). An administrator asks for a name to be added to
     * the web certificate and the vhost, or removed (requested, or refused when
     * the page checked it). The daemon, which applies it as root, records that
     * it was applied or that it failed. The subject is the request; the text
     * names the action and the name, and never a credential.
     */
    const DNS_REQUESTED = 'dns.requested';
    const DNS_REFUSED = 'dns.refused';
    const DNS_APPLIED = 'dns.applied';
    const DNS_FAILED = 'dns.failed';
    /*
     * Image integrity and repair (#2429). An administrator asks for a verify
     * (verify.requested: the web page and the API, a real user). The
     * services record the rest as MACHINE_ACTOR: FOGImageVerify says a copy
     * failed (verify.failed, on the change to Failed only), that it built
     * the first manifest of a generation (baseline.created) and that a
     * repaired copy verified (repair.succeeded). The replicator says it
     * began to repair a target (repair.started), gave up on it at the
     * attempt cap (repair.failed) and skipped an image because its own copy
     * is not a trusted source (repair.nosource). The subject is the image.
     * The text names a node and, for a failure, the first problem; it never
     * lists the files.
     */
    const IMAGE_VERIFY_REQUESTED = 'image.verify.requested';
    const IMAGE_VERIFY_FAILED = 'image.verify.failed';
    const IMAGE_BASELINE_CREATED = 'image.baseline.created';
    const IMAGE_REPAIR_STARTED = 'image.repair.started';
    const IMAGE_REPAIR_SUCCEEDED = 'image.repair.succeeded';
    const IMAGE_REPAIR_FAILED = 'image.repair.failed';
    const IMAGE_REPAIR_NOSOURCE = 'image.repair.nosource';
    // The archive tier (#2331). An administrator asks to restore an archived
    // generation as a new image, or to delete one (a real user, at the web
    // page and at the API). The subject is the image; the text names the
    // generation. Listing the generations writes no row.
    const IMAGE_GENERATION_RESTORE_REQUESTED = 'image.generation.restore.requested';
    const IMAGE_GENERATION_DELETE_REQUESTED = 'image.generation.delete.requested';
    // The same, for a protect, an unprotect or a label (S5).
    const IMAGE_GENERATION_UPDATE_REQUESTED = 'image.generation.update.requested';
    // An administrator imports one index of a WIM file (#3574), at the web
    // page or at the API. The subject is the image; the text names the index.
    // Reading the list of editions writes no row.
    const IMAGE_WIM_IMPORTED = 'image.wim.imported';
    // An administrator makes a new image from the WIM file of another image
    // (#3571). The subject is the new image; the text names the index.
    const IMAGE_WIM_EDITION_CREATED = 'image.wim.edition.created';
    // An administrator changes the imaging engine of an image that has no
    // data (#3690). The subject is the image; the text names both engines. A
    // preview and a refusal write no row.
    const IMAGE_ENGINE_CHANGED = 'image.engine.changed';
    // The same for an image with data (#3643): FOG deletes its files first
    // (ImageEngineJob). The subject is the image; the text names both engines.
    // An administrator asks for it, retries it or cancels it. The file delete
    // queue service writes the last one, when the job stops, and it writes
    // IMAGE_ENGINE_CHANGED at the end.
    const IMAGE_ENGINE_DELETE_REQUESTED = 'image.engine.delete.requested';
    const IMAGE_ENGINE_DELETE_RETRIED = 'image.engine.delete.retried';
    const IMAGE_ENGINE_DELETE_CANCELED = 'image.engine.delete.canceled';
    const IMAGE_ENGINE_DELETE_STOPPED = 'image.engine.delete.stopped';
    // The files of an image go to another storage pool of a node (#3128,
    // ImageMoveJob). The subject is the image; the text names the node, both
    // pools and each folder that can stay. An administrator asks for a move,
    // retries it (also "requested") or cancels it. The file delete queue
    // service writes the other three. "kept" ends a move after the switch: the
    // old files stay, because FOG could not prove that they are not needed.
    const IMAGE_MOVE_REQUESTED = 'image.move.requested';
    const IMAGE_MOVE_CANCELED = 'image.move.canceled';
    const IMAGE_MOVE_COMPLETED = 'image.move.completed';
    const IMAGE_MOVE_FAILED = 'image.move.failed';
    const IMAGE_MOVE_KEPT = 'image.move.kept';
    // An administrator settles a landing that never confirmed (#2961): the
    // branch copy is confirmed as the newest, or the primary copy is used
    // again. The subject is the image; the text names the group.
    const IMAGE_NEWEST_COPY_CONFIRMED = 'image.newestcopy.confirmed';
    const IMAGE_NEWEST_COPY_PRIMARY_USED = 'image.newestcopy.primary';
    // The button "Turn on for WIM imaging" turned a switch on (#3670). One row
    // for each storage node, the subject; the text names the settings.
    const STORAGENODE_WIM_TURNED_ON = 'storagenode.wim.turnedon';
    // A user asks for a Sync now of a sync item (#3848), at the web page. The
    // subject is the item; the text names the folder and the nodes. A refusal
    // writes a row too, with the reason.
    const SYNCPATH_SYNCNOW_REQUESTED = 'syncpath.syncnow.requested';
    // A Sync now of a sync item on one storage node ended (#3848), well or
    // not. The replicator writes it as MACHINE_ACTOR. The subject is the item;
    // the text names the node and the result.
    const SYNCPATH_SYNCNOW_ENDED = 'syncpath.syncnow.ended';
    // A user uploaded a CA certificate, or gave one another name (#4440). The
    // text has its SHA-256. The delete is certificate.deleted, from
    // Recently Deleted.
    const CERTIFICATE_UPLOADED = 'certificate.uploaded';
    const CERTIFICATE_RENAMED = 'certificate.renamed';
    // A grant of a certificate to a host, a group, a hardware model or a
    // bundle, or its removal (FOG\Assign\CertificateGrants).
    const CERTIFICATE_GRANTED = 'certificate.granted';
    const CERTIFICATE_REMOVED = 'certificate.removed';
    // The authSource of those service rows: the daemon that wrote them.
    const SOURCE_IMAGE_VERIFY = 'image-verify';
    const SOURCE_REPLICATOR = 'replicator';
    const SOURCE_FILE_DELETER = 'file-deleter';
    /**
     * How much of a failure reason markOutcome() stores.
     */
    const MAX_DETAIL = 512;
    /**
     * The size of auditLog.alSubjectLabel, in characters.
     */
    const MAX_LABEL = 255;
    /**
     * The size of auditChange.acSubjectLabel, history.hSubjectLabel and
     * history.hUser, in characters. A name can be longer (#4406).
     */
    const MAX_COPIED_NAME = 200;
    /**
     * The synthetic actor for a write no person made. Also for one made during
     * an impersonation when the administrator's name cannot be read (actor()).
     *
     * FOGController::save()'s createdBy auto-fill uses this same constant
     * when no user is valid, so every table names the server the same way.
     *
     * It must never be a name an account can have. It was 'fog', which is
     * also the default administrator's username, so a rejected API token or
     * a host registered by FOS read as the admin's own action in the Audit
     * Log and in every Created By column. The parentheses keep it outside
     * User::PATTERN and UserManagement::USERNAME_REGEX, which both require a
     * letter or digit first and last. Rows written before this change keep
     * 'fog'. Pinned by tests/machine-actor-is-not-a-username.test.php.
     */
    const MACHINE_ACTOR = '(system)';
    /**
     * The authSource for a write no credential was presented for.
     *
     * FOS's task and registration endpoints identify a host by the MAC in
     * the request and nothing else -- FOGBase::getHostItem() reads the mac,
     * normalizes it and looks the host up; there is no token check on that
     * path. So "anonymous" is the accurate word, not a placeholder, and
     * together with the empty `permission` these rows carry it makes FOG's
     * whole unauthenticated write surface a two-column query (ADR 0021
     * Decision 4).
     */
    const SOURCE_ANONYMOUS = 'anonymous';
    /**
     * This request's correlation id, or null before one was needed.
     *
     * @var string|null
     */
    private static $_correlationID = null;
    /**
     * The header this request wrote at its authorization gate, if any.
     *
     * @var object|null
     */
    private static $_current = null;
    /**
     * The id shared by every audit row this request produces.
     *
     * Generated on first use rather than at boot: most requests audit
     * nothing, and an id nobody records is 16 bytes of entropy spent for
     * nothing.
     *
     * random_bytes() rather than uniqid(): the id is a join key that appears
     * in an operator-visible log, and a time-derived one leaks request timing
     * and collides under concurrency, which would silently merge two people's
     * actions into one apparent operation.
     *
     * @return string 32 hex characters
     */
    public static function correlationID()
    {
        if (null === self::$_correlationID) {
            try {
                self::$_correlationID = bin2hex(random_bytes(16));
            } catch (\Exception $e) {
                // random_bytes() throws only when the platform has no usable
                // CSPRNG. Not a reason to lose the audit row: fall back to a
                // value that is still unique enough to JOIN on within one
                // request, which is all this field is for. It is not a
                // secret and nothing authenticates with it.
                self::$_correlationID = md5(uniqid((string)mt_rand(), true));
            }
        }

        return self::$_correlationID;
    }
    /**
     * The fields of one row, with every default. Without createdTime.
     *
     * @param array $row as record() takes it
     *
     * @return array the value of each field, always in the same order
     */
    private static function _fields(array $row)
    {
        return [
            'correlationID' => self::correlationID(),
            'createdBy' => $row['createdBy'] ?? self::actor(),
            'ip' => (string)self::$remoteaddr,
            'authSource' => $row['authSource'] ?? self::_authSource(),
            'type' => (string)($row['type'] ?? ''),
            'subjectType' => (string)($row['subjectType'] ?? ''),
            'subjectID' => (int)($row['subjectID'] ?? 0),
            'subjectLabel' => self::fit($row['subjectLabel'] ?? '', self::MAX_LABEL),
            'permission' => (string)($row['permission'] ?? ''),
            'outcome' => (string)($row['outcome'] ?? self::ALLOWED),
            'affectedCount' => (int)($row['affectedCount'] ?? 0),
            'renderable' => empty($row['renderable']) ? 0 : 1,
            'text' => (string)($row['text'] ?? ''),
            // The impersonation bracket (ADR 0033). Filled here, from
            // the session, rather than by the call sites -- the same
            // stance as createdBy, ip and correlationID above and for
            // the same reason: forty call sites cannot each be relied on
            // to remember, and a row that forgot would look exactly like
            // one written by an administrator acting as themselves.
            // Both are '' when no span is open, so `alActedAs <> ''` is
            // the whole impersonated write surface in one predicate.
            'actedAs' => Identity::impersonatedUserName(),
            'spanID' => Identity::spanID()
        ];
    }
    /**
     * Records one action.
     *
     * @param array $row type, subjectType, subjectID, subjectLabel,
     *                   permission, outcome, affectedCount, renderable, text,
     *                   createdBy, authSource. Everything has a default;
     *                   `type` is the only one worth always passing.
     *
     * @return object|false the AuditLog row, or false if it did not store
     */
    public static function record(array $row)
    {
        try {
            $audit = new AuditLog();
            foreach (self::_fields($row) as $field => $value) {
                $audit->set($field, $value);
            }
            // createdTime is left to save()'s auto-fill, which is where every
            // other model's gets set, so an audit row cannot disagree with a
            // history row about what "now" means.
            $audit->save();
        } catch (\Exception $e) {
            // save() has historically returned success on a swallowed SQL
            // error, so a throw is not the only failure -- see below. This
            // catch exists because the alternative is an exception escaping
            // into a login handler.
            self::_writeFailed((string)$e->getMessage());
            return false;
        }

        // The real check. FOGController::save() sets `id` from insertId on a
        // successful INSERT and throws when it cannot -- but PDODB does not
        // throw on query error by default, so "no id" is the reliable signal
        // that nothing was stored.
        if (!filter_var(
            $audit->get('id'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        )) {
            self::_writeFailed(_('no row id after save'));
            return false;
        }

        $before = self::$_current;
        self::$_current = $audit;
        if (self::DENIED === (string)($row['outcome'] ?? '')) {
            // A refusal inside a transaction throws, and the rollback would
            // take this row with it. Write it again after the rollback.
            PDODB::afterRollback(static function () use ($row, $audit) {
                $again = self::recordAside($row);
                // If the rolled-back row was the request's header, the copy
                // becomes the header. Otherwise a later identify() writes
                // the gone row again under its old id, a second DENIED row.
                // A change row then points at an id that does not exist.
                if (self::$_current === $audit) {
                    self::$_current = $again ?: null;
                }
            });
        }

        // A rollback takes the row with it. Give the header back to the row
        // that is still stored (#3392). A refusal is written again, here or in
        // identify(), and stays the header.
        PDODB::afterTransaction(
            static function ($committed) use ($audit, $before) {
                if (!$committed
                    && self::$_current === $audit
                    && self::DENIED !== (string)$audit->get('outcome')
                ) {
                    self::$_current = $before;
                }
            }
        );

        return $audit;
    }
    /**
     * Records one action that is not the request's own gate row.
     *
     * record() makes its row the request's current header, which is where
     * the change rows of the rest of the request attach. A side row (a
     * second fact about the request, such as a refused flag change) must not
     * take that place, so the header that was current stays current.
     *
     * @param array $row as record()
     *
     * @return object|false as record()
     */
    public static function recordAside(array $row)
    {
        $keep = self::$_current;
        $audit = self::record($row);
        self::$_current = $keep;

        return $audit;
    }
    /**
     * Records many side actions of one request in one batched INSERT (#3465).
     *
     * Like recordAside(), no row here becomes the request's header. A failed
     * write is reported as record() reports it, and does not throw.
     *
     * @param array $rows each as record() takes it, with a type
     *
     * @return bool false when they did not store
     */
    public static function recordMany(array $rows)
    {
        if (count($rows) < 1) {
            return true;
        }
        try {
            // The batch has no save() to fill createdTime.
            $now = ['createdTime' => self::storageNow()];
            $fields = [];
            $values = [];
            foreach ($rows as $row) {
                $row = $now + self::_fields($row);
                $fields = array_keys($row);
                $values[] = array_values($row);
            }
            (new AuditLogManager())->insertBatch($fields, $values);
        } catch (\Exception $e) {
            self::_writeFailed((string)$e->getMessage());
            return false;
        }
        return true;
    }
    /**
     * The header this request wrote at its authorization gate.
     *
     * Merge 6 hangs change rows off it: the model layer knows WHAT changed
     * and nothing about who was allowed to do it, so it reads the header
     * from here rather than being handed one through forty call sites.
     *
     * @return object|null
     */
    public static function current()
    {
        return self::$_current;
    }
    /**
     * Makes a header the request's current row again.
     *
     * record() makes each row it writes current, so a write that records its
     * own row (APIToken::generate()) leaves the request's header behind. A
     * caller that must mark the header afterward, success or failure, holds
     * current() before the write and hands it back here. Anything that is not
     * a row restores "no current row", so a later markOutcome() can never
     * land on the row the write left current (a rolled-back one included).
     *
     * @param object|null $row The row current() returned earlier.
     *
     * @return void
     */
    public static function restoreCurrent($row)
    {
        self::$_current = $row instanceof AuditLog ? $row : null;
    }
    /**
     * Names the subject on a header written before the subject existed.
     *
     * Registration is the case this exists for: the interesting fact is that
     * a host was created, and the id it was created with does not exist
     * until the INSERT returns. Recording the header first is what lets the
     * create's own auditChange rows attach to it; this fills in the two
     * fields that could not be known then.
     *
     * Same standing as markOutcome(): it revises a row written moments
     * earlier in the same request, before anybody could have read it, and it
     * cannot reach an older one.
     *
     * @param string $subjectType lowercased class name
     * @param int    $subjectID   the id the insert produced
     * @param string $subjectLabel a name that stays readable after a delete
     *
     * @return void
     */
    public static function identify($subjectType, $subjectID, $subjectLabel = '')
    {
        if (!self::$_current instanceof AuditLog
            || !self::$_current->isValid()
        ) {
            return;
        }
        try {
            self::$_current
                ->set('subjectType', strtolower((string)$subjectType))
                ->set('subjectID', (int)$subjectID)
                ->set('subjectLabel', self::fit($subjectLabel, self::MAX_LABEL))
                ->save();
        } catch (\Exception $e) {
            self::_writeFailed((string)$e->getMessage());
        }
    }
    /**
     * Revises this request's header now the outcome is known.
     *
     * The gate can only say "this was allowed". Whether it then WORKED is
     * known later, at the response -- and "allowed, and it failed" is a
     * different fact from "allowed", particularly when someone is reading
     * the trail to find out why a change did not stick.
     *
     * This is the one UPDATE the audit trail performs on itself, and it is
     * not in tension with append-only: it revises a row written moments
     * earlier in the same request, before anybody could have read it. There
     * is no path here that revises an OLDER row, and none that lowers a
     * denial to anything else.
     *
     * $detail is why. Without it a `failed` row says only that something
     * went wrong, and the trail cannot answer the first question anybody
     * asks of it -- every call site below already holds the reason (the
     * HTTP status it is about to send, the message it is about to throw)
     * and used to discard it on the way past.
     *
     * Untranslated, like every other alText: this is machine detail, and a
     * reason stored in the locale of whoever happened to trip it is not
     * greppable six months later.
     *
     * It does NOT overwrite. A row whose text was set at record() time
     * carries a more specific reason than anything known here, so the
     * detail fills an empty field and otherwise stands aside.
     *
     * @param string $outcome one of the outcome constants
     * @param string $detail  untranslated reason, or '' when none is known
     *
     * @return void
     */
    public static function markOutcome($outcome, $detail = '')
    {
        if (!self::$_current instanceof AuditLog
            || !self::$_current->isValid()
        ) {
            return;
        }
        // A denial is final. Nothing that happens afterward can turn
        // "refused" into "failed", and letting it would lose the only row
        // that says somebody was turned away.
        if (self::DENIED === self::$_current->get('outcome')) {
            return;
        }
        try {
            self::$_current->set('outcome', (string)$outcome);
            $detail = (string)$detail;
            if ('' !== $detail && '' === (string)self::$_current->get('text')) {
                // alText is longtext, so the cap is not about the column. A
                // PDOException carries the whole failing statement and every
                // bound placeholder, and this row is read in a grid.
                self::$_current->set('text', self::_trim($detail));
            }
            self::$_current->save();
            if (self::DENIED === (string)$outcome) {
                // A refusal inside a transaction rolls this UPDATE back, and
                // the router does not mark a 403, so the header would read
                // allowed. Save it again after the rollback. record() made
                // the header and never loaded it, so save() writes the whole
                // row: the denial, and the row itself if the rollback took it.
                $header = self::$_current;
                PDODB::afterRollback(static function () use ($header) {
                    try {
                        $header->save();
                    } catch (\Exception $e) {
                        self::_writeFailed((string)$e->getMessage());
                    }
                });
            }
        } catch (\Exception $e) {
            self::_writeFailed((string)$e->getMessage());
        }
    }
    /**
     * Cuts a name to the size of the column that keeps a copy of it. The
     * server refuses the whole row when the copy is too long (#4406). The size
     * is in characters, as the server counts them.
     *
     * @param mixed $name the name
     * @param int   $size the size of the column
     *
     * @return string
     */
    public static function fit($name, $size)
    {
        return mb_substr((string)$name, 0, $size, 'UTF-8');
    }
    /**
     * Bounds a reason string to something a log viewer can print.
     *
     * @param string $detail the reason
     *
     * @return string
     */
    private static function _trim($detail)
    {
        $cut = self::fit($detail, self::MAX_DETAIL);

        return $cut === (string)$detail ? $cut : $cut . '...';
    }
    /**
     * Records the change rows for one subject.
     *
     * Callers pass the diff; Redaction decides which values may be stored.
     * A caller must NOT pre-filter, because a caller that decides for itself
     * is exactly how a credential ends up in a log -- twice in one week, by
     * two different subsystems (ADR 0021 Context 4).
     *
     * THE LABEL IS WHAT MAKES A ROW READABLE, and it is denormalized here
     * for the reason history's hSubjectLabel is (ADR 0020 phase 3): resolved
     * at read time it goes blank the day the subject is deleted, which is
     * the day the row matters most. Read from the model when the caller
     * hands one over, because that is where the name is already in hand and
     * costs nothing -- get() returns false for a model with no `name` field,
     * which casts to the same empty string an unlabeled row already stored.
     *
     * Without it a settings edit named nothing at all. globalSettings has
     * one editable column, so `field` is `value` for every setting in the
     * install and the identifying part -- the key -- had nowhere to go.
     *
     * @param object $audit        the header returned by record()
     * @param mixed  $class        the model, or its name, the fields belong to
     * @param int    $subjectID    which object these changes are for
     * @param array  $diff         friendly key => [old, new]
     * @param string $subjectLabel names the subject when $class is a name,
     *                             not a model, and so carries no label
     *
     * @return int how many change rows stored
     */
    public static function changes(
        $audit,
        $class,
        $subjectID,
        array $diff,
        $subjectLabel = ''
    ) {
        if (!$audit instanceof AuditLog || !$audit->isValid()) {
            return 0;
        }
        $subjectType = strtolower(self::shortName($class));
        if ('' === (string)$subjectLabel && is_object($class)) {
            $subjectLabel = (string)$class->get('name');
        }
        $stored = 0;
        foreach ($diff as $field => $pair) {
            $values = Redaction::values(
                $class,
                $field,
                $pair[0] ?? null,
                $pair[1] ?? null
            );
            // #2760: save() now writes a NULL a caller sets on a nullable
            // column, so an AuditChange value set to NULL stays NULL. A NULL
            // there means "redacted" to the audit page and the edit conflict
            // history. So an unredacted value is stored as text, with NULL
            // as '', as it was before.
            if (!$values['redacted']) {
                $values['old'] = (string)$values['old'];
                $values['new'] = (string)$values['new'];
            }
            try {
                $change = (new AuditChange())
                    ->set('auditID', (int)$audit->get('id'))
                    ->set('subjectType', $subjectType)
                    ->set('subjectID', (int)$subjectID)
                    ->set('subjectLabel', self::fit($subjectLabel, self::MAX_COPIED_NAME))
                    ->set('field', (string)$field)
                    ->set('oldValue', $values['old'])
                    ->set('newValue', $values['new'])
                    ->set('redacted', $values['redacted']);
                $change->save();
                if ($change->get('id')) {
                    $stored++;
                }
            } catch (\Exception $e) {
                self::_writeFailed((string)$e->getMessage());
            }
        }

        return $stored;
    }
    /**
     * Who is acting, as far as this request knows. A row that names a user
     * outside the audit log (ImageEngineJob) asks here too.
     *
     * @return string
     */
    public static function actor()
    {
        // THE REAL ADMINISTRATOR, NEVER THE MASK. self::$FOGUser is a
        // reference to $GLOBALS['currentUser'], and Identity::bind() points
        // that at the IMPERSONATED user so permissions, site scope and
        // preferences follow them. Reading it here would therefore have
        // written the target's name into alCreatedBy for everything the
        // administrator did -- an audit trail that names somebody who did
        // not act is worse than none, because it destroys repudiation for
        // the one person with no way to disprove it.
        //
        // Checked first and unconditionally, not as a special case bolted
        // on after the normal path: an audit actor must not be correct only
        // when somebody remembered.
        if (Identity::isImpersonating()) {
            $real = Identity::realUserName();

            // When the name cannot be read, still not the mask below: the
            // span ID leads to the start row, which names the administrator.
            return '' !== $real ? $real : self::MACHINE_ACTOR;
        }
        if (self::$FOGUser instanceof User
            && self::$FOGUser->isValid()
            && self::$FOGUser->get('name')
        ) {
            return (string)self::$FOGUser->get('name');
        }

        return self::MACHINE_ACTOR;
    }
    /**
     * How this REQUEST authenticated -- not how the account is configured.
     *
     * The credential that the API accepted, or the source of the browser
     * session when it accepted none.
     *
     * @return string
     */
    private static function _authSource()
    {
        $accepted = RouteAuth::authSource();

        return '' !== $accepted ? $accepted : (string)User::sessionAuthSource();
    }
    /**
     * An audit write did not store. Say so somewhere that is not this table.
     *
     * error_log rather than logHistory(): logHistory() returns early unless a
     * user is valid, and the events most worth recording -- a rejected login,
     * a machine path -- are precisely the ones with no valid user. A logger
     * whose failure path shares the failure mode it is reporting records
     * nothing, which is the bug #1257/#1258 fixed and the one
     * logging-must-not-depend-on-logging describes.
     *
     * @param string $why what went wrong
     *
     * @return void
     */
    private static function _writeFailed($why)
    {
        error_log(
            sprintf('%s: %s', _('Audit row was not stored'), $why)
        );
    }
}
