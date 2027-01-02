<?php
/**
 * FOGController, individual SQL getters/setters.
 *
 * PHP version 7.4+
 *
 * Gets and sets data for an individual object.
 * Generates the SQL Statements more specifically.
 *
 * @category FOGController
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Base;

use FOG\Assign\CertificateGrants;
use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Items\Host;
use FOG\Auth\Redaction;
use FOG\Db\ConstraintViolation;
use FOG\Db\DatabaseManager;
use FOG\Db\PDODB;
use FOG\Db\SchemaReconciler;
use FOG\Exception\DuplicateKey;
use FOG\Exception\EditConflict;
use FOG\Items\AuditChange;
use FOG\Items\AuditLog;
use FOG\Items\History;
use FOG\Items\HookEvent;
use FOG\Items\NotifyEvent;
use FOG\Items\Plugin;
use FOG\Items\RecyclePolicy;
use FOG\Router\Problem;
use FOG\Router\Route;
use FOG\Service\NodeWrites;
use FOG\Util\StoredSecret;
use FOG\Webhook\EntityEvents;

/**
 * FOGController, individual SQL getters/setters.
 *
 * Gets and sets data for an individual object.
 * Generates the SQL Statements more specifically.
 *
 * @category FOGController
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
abstract class FOGController extends FOGBase
{
    /**
     * Storage point for plugins tab data.
     *
     * @var array
     */
    public $pluginsTabData = [];
    /**
     * The data to set/get.
     *
     * @var array
     */
    protected $data = [];
    /**
     * If true, saves the object automatically.
     *
     * @var bool
     */
    protected $autoSave = false;
    /** @var string Export origin of a new host or group. */
    private $exportOrigin = 'local';

    /**
     * The database table to work from.
     *
     * @var string
     */
    protected $databaseTable = '';
    /**
     * The database fields to get.
     *
     * @var array
     */
    protected $databaseFields = [];
    /**
     * The fields that hold a sealed credential (#3156): friendly names, each
     * a key of $databaseFields. get($key) opens one, save() seals one, and
     * StoredSecret::sweep() seals the rows that are already stored.
     *
     * @var array
     */
    protected $sealedFields = [];
    /**
     * The required DB fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [];
    /**
     * Fields that are required while another field has a listed value (#3385).
     *
     *     ['bindPass' => ['authType' => ['simple', 'ntlm']]]
     *
     * Friendly names on both sides. With more than one controller, all of
     * them must match. A list of such rule sets means that any one may
     * match. A controller takes a list of values, ['not' => values] or
     * ['min' => number]. save() refuses an empty field, on every path that
     * saves the object: a page, the API, an import and a daemon. On a row
     * that was loaded, save() checks only when the caller set the field or
     * one of its controllers.
     *
     * @var array
     */
    protected $databaseFieldsRequiredWhen = [];
    /**
     * Keys that end in "id" but do not hold a foreign key.
     *
     * save() infers "this is an integer id" from the key's name, which is
     * right for all 95 real foreign keys in the tree and wrong for a string
     * identifier that happens to end the same way -- an OIDC client id, a
     * system UUID. The name is a proxy for the column's type, and the model
     * is the only thing that knows the actual type, so it says so here.
     *
     * @var array
     */
    protected $databaseFieldsNotInt = [];
    /**
     * Keys that save() writes on a new row only (#2551).
     *
     * For a field another writer owns once the row exists, through its own
     * narrow UPDATE. save() on an existing row leaves the column out, so an
     * object loaded before that writer ran cannot write the old value back.
     * The INSERT of a new row still writes it.
     *
     * @var array
     */
    protected $databaseFieldsInsertOnly = [];
    /**
     * Keys save() writes on EVERY UPDATE of an existing row.
     *
     * For a column the server rewrites by itself when any other column
     * changes: `ON UPDATE CURRENT_TIMESTAMP`. Left out of the UPDATE it would
     * move to now. Written back as itself, it keeps its value. Only for a
     * statement that writes something else: a save with nothing to write is
     * still no statement.
     *
     * @var array
     */
    protected $databaseFieldsAlwaysWritten = [];
    /**
     * Additional elements unrelated to DB side directly for object.
     *
     * @var array
     */
    protected $additionalFields = [];
    /**
     * The flipped fields as we commonize names, flipping allows
     * translation to the main db column.
     *
     * @var array
     */
    protected $databaseFieldsFlipped = [];
    /**
     * Fields to ignore.
     *
     * These two are the first half of the event-record frame (ADR 0020
     * Decision 2). Any model that records *an event that happened* -- rather
     * than a thing that exists -- uses the same six friendly keys, so that a
     * reader of one such table can read the others without learning a second
     * vocabulary. They are friendly keys, not column names: each model maps
     * them onto whatever its own columns are called.
     *
     * | key            | meaning                                            |
     * |----------------|----------------------------------------------------|
     * | `createdTime`  | when it happened; filled by save()                 |
     * | `createdBy`    | the FOG identity responsible -- an operator, an API |
     * |                | user, or Audit::MACHINE_ACTOR for the server.       |
     * |                | Filled by save(). NEVER an endpoint's OS account.  |
     * | `ip`           | the address the event arrived from                 |
     * | `type`         | what kind of event, as a stable machine code --     |
     * |                | class constants, NEVER translated at write time     |
     * | `subjectID` /  | what it is about: the id, plus a denormalized label |
     * | `subjectLabel` | that stays readable after the id is deleted         |
     * | `text`         | detail for a human, untranslated at write time      |
     *
     * `subjectType` joins them only where the subject is not always the same
     * class: `history` is about anything and needs it; `taskLog` and
     * `userTracking` are always about a Host and do not.
     *
     * `TaskLog` is the worked example -- it maps all six. The rule the frame
     * exists to prevent is the one `userTracking` got wrong: `utUserName` is
     * the *subject* of the event, not its actor, and `createdBy` is the
     * machine actor
     * (ADR 0020 Decision 3).
     *
     * @var array
     */
    protected $databaseFieldsToIgnore = [
        'createdBy',
        'createdTime'
    ];
    /**
     * Not used now, but can be used to setup alternate db aliases.
     *
     * @var array
     */
    protected $aliasedFields = [];
    /**
     * The sql query string.
     *
     * @var string
     */
    protected $sqlQueryStr = "SELECT `%s`
        FROM `%s`
        %s
        %s
        %s";
    /**
     * The sql filter string.
     *
     * @var string
     */
    protected $sqlFilterStr = "SELECT COUNT(`%s`)
        FROM `%s`
        %s";
    /**
     * The sql total string.
     *
     * @var string
     */
    protected $sqlTotalStr = "SELECT COUNT(`%s`)
        FROM `%s`";
    /**
     * Class relationships, for inner joins of data.
     *
     * @var array
     */
    protected $databaseFieldClassRelationships = [];
    /**
     * The select query template to use.
     *
     * @var string
     */
    protected $loadQueryTemplate = 'SELECT %s FROM `%s` %s WHERE `%s`=%s %s';
    /**
     * The bulk sibling of loadQueryTemplate, used by loadMany().
     *
     * Identical apart from IN in place of =, so a bulk load sees exactly the
     * columns, joins and join filters a single load() would. Refs GH-707.
     *
     * @var string
     */
    protected $loadManyQueryTemplate = 'SELECT %s FROM `%s` %s WHERE `%s` IN (%s) %s';
    /**
     * The insert query template to use.
     *
     * @var string
     */
    protected $insertQueryTemplate = 'INSERT INTO `%s` (%s) VALUES (%s) %s %s';
    /**
     * Whether save() of a NEW object is a plain INSERT (#2756).
     *
     * Off, a new row is INSERT ... ON DUPLICATE KEY UPDATE, which is what
     * internal callers that re-save a row they cannot read first rely on
     * (Host::setModuleState). On, a duplicate unique key writes nothing and
     * save() throws DuplicateKey.
     * Every user-facing create turns it on: REST create, import, UI add.
     * The flag stays set after the save: every save of a new object (no id)
     * is a plain INSERT while it is set. See plainInsert().
     *
     * @var bool
     */
    protected $plainInsertCreate = false;
    /**
     * The update query template save() uses for an existing row.
     *
     * @var string
     */
    protected $updateQueryTemplate = 'UPDATE `%s` SET %s WHERE `%s`=%s';
    /**
     * The delete query template to use.
     *
     * @var string
     */
    protected $destroyQueryTemplate = 'DELETE FROM `%s` WHERE %s=%s%s';
    /**
     * Constructor to set variables.
     *
     * @param mixed $data the data to construct from if different
     *
     * @throws Exception
     *
     * @return self
     */
    public function __construct($data = '')
    {
        parent::__construct();
        $this->databaseTable = trim($this->databaseTable);
        $this->databaseFields = array_unique($this->databaseFields);
        $this->databaseFields = array_filter($this->databaseFields);
        try {
            if (!isset($this->databaseTable)) {
                throw new \Exception(_('Table not defined for this class'));
            }
            if (!count($this->databaseFields ?: [])) {
                throw new \Exception(_('Fields not defined for this class'));
            }
            $this->databaseFieldsFlipped = array_flip($this->databaseFields);
            if (is_numeric($data) && $data > 0) {
                $this->set('id', $data)->load();
            } elseif (is_numeric($data)) {
                $this->set('id', $data);
            } elseif (is_array($data)) {
                $this->setQuery($data);
            }
        } catch (\Exception $e) {
            $str = sprintf(
                '%s, %s: %s',
                _('Record not found'),
                _('Error'),
                $e->getMessage()
            );
            self::error($str);
        }

        return $this;
    }
    /**
     * Closes out the object.
     *
     * @return bool
     */
    public function __destruct()
    {
        if ($this->autoSave) {
            $this->save();
        }

        return false;
    }
    /**
     * Default way to present object as a string.
     *
     * @return string
     */
    public function __toString()
    {
        $str = sprintf(
            '%s ID: %s',
            self::shortName($this),
            $this->get('id')
        );
        if ($this->get('name')) {
            $str = sprintf(
                '%s %s: %s',
                $str,
                _('Name'),
                $this->get('name')
            );
        }

        return $str;
    }
    /**
     * Test our needed fields.
     *
     * @param string $key the key to test
     *
     * @return bool
     */
    private function _testFields($key)
    {
        $this->key($key);
        $inFields = array_key_exists($key, $this->databaseFields);
        $inFieldsFlipped = array_key_exists($key, $this->databaseFieldsFlipped);
        $inAddFields = in_array($key, $this->additionalFields);
        if (!$inFields && !$inFieldsFlipped && !$inAddFields) {
            return false;
        }

        return true;
    }
    /**
     * Gets an item from the key sent, if no key all object data is returned.
     *
     * @param mixed $key the key to get
     *
     * @return mixed
     */
    public function get($key = '')
    {
        $key = $this->key($key);
        if (!$key) {
            return $this->data;
        }
        $test = $this->_testFields($key);
        if (!$test) {
            return false;
        }
        if (!$this->isLoaded($key)) {
            $this->loadItem($key);
        }

        $retVal = isset($this->data[$key]) ? $this->data[$key] : '';
        // A sealed field (#3156) reads back plain, whatever the row holds.
        // $this->data keeps the stored form, so a whole-row get() stays
        // sealed and a field nobody set is not rewritten by save().
        $sealed = $this->_isSealedField($key);
        if ($sealed) {
            $retVal = StoredSecret::open($retVal);
        }
        $msg = sprintf(
            '%s: %s, %s: %s',
            _('Returning value of key'),
            $key,
            _('Value'),
            $sealed ? '[sealed]' : print_r($retVal, 1)
        );
        self::info($msg);

        return $retVal;
    }
    /**
     * Does a field hold a sealed value that this server cannot open (#3156)?
     *
     * get() reads such a value as '', the same as a field nobody set. A
     * caller that treats '' as "not set yet, so create or accept" must ask
     * this first and refuse.
     *
     * @param string $key the friendly name
     *
     * @return bool
     */
    public function isSealedUnreadable($key)
    {
        $key = $this->key($key);
        if (!$key || !$this->_testFields($key)) {
            return false;
        }
        if (!$this->isLoaded($key)) {
            $this->loadItem($key);
        }
        $raw = isset($this->data[$key]) ? $this->data[$key] : '';

        return StoredSecret::isSealed($raw)
            && '' === StoredSecret::open($raw);
    }
    /**
     * Is this key one of the model's sealed fields (#3156)?
     *
     * @param string $key the friendly name, already normalized by key()
     *
     * @return bool
     */
    protected function _isSealedField($key)
    {
        if (count($this->sealedFields) < 1) {
            return false;
        }
        foreach ($this->sealedFields as $field) {
            if ($this->key($field) === $key) {
                return true;
            }
        }
        return false;
    }
    /**
     * Set value to key.
     *
     * @param string $key   the key to set to
     * @param mixed  $value the value to set
     *
     * @throws Exception
     *
     * @return object
     */
    public function set($key, $value)
    {
        try {
            $key = $this->key($key);
            if (!$key) {
                throw new \Exception(_('No key being requested'));
            }
            $test = $this->_testFields($key);
            if (!$test) {
                throw new \Exception(_('Invalid key being set'));
            }
            if (!$this->isLoaded($key)) {
                $this->loadItem($key);
            }
            $msg = sprintf(
                '%s: %s, %s: %s',
                _('Setting Key'),
                $key,
                _('Value'),
                print_r($value, 1)
            );
            self::info($msg);
            $this->data[$key] = $value;
            $this->dirty[$key] = true;
        } catch (\Exception $e) {
            $str = sprintf(
                '%s: %s: %s, %s: %s',
                _('Set failed'),
                _('Key'),
                $key,
                _('Error'),
                $e->getMessage()
            );
            self::debug($str);
        }

        return $this;
    }
    /**
     * Add value to key (array).
     *
     * @param string $key   the key to add to
     * @param mixed  $value the value to add
     *
     * @throws Exception
     *
     * @return object
     */
    public function add($key, $value)
    {
        try {
            $key = $this->key($key);
            if (!$key) {
                throw new \Exception(_('No key being requested'));
            }
            $test = $this->_testFields($key);
            if (!$test) {
                throw new \Exception(_('Invalid key being added'));
            }
            if (!$this->isLoaded($key)) {
                $this->loadItem($key);
            }
            $msg = sprintf(
                '%s: %s, %s: %s',
                _('Adding Key'),
                $key,
                _('Value'),
                print_r($value, 1)
            );
            self::info($msg);
            if (isset($this->data[$key]) && !is_array($this->data[$key])) {
                $this->data[$key] = [$this->data[$key]];
            }
            $this->data[$key][] = $value;
            $this->dirty[$key] = true;
        } catch (\Exception $e) {
            $str = sprintf(
                '%s: %s: %s, %s: %s',
                _('Add failed'),
                _('Key'),
                $key,
                _('Error'),
                $e->getMessage()
            );
            self::debug($str);
        }

        return $this;
    }
    /**
     * Remove value from key (array).
     *
     * @param string $key   the key to remove from
     * @param mixed  $value the value to remove
     *
     * @throws Exception
     *
     * @return object
     */
    public function remove($key, $value)
    {
        try {
            $key = $this->key($key);
            if (!$key) {
                throw new \Exception(_('No key being requested'));
            }
            $test = $this->_testFields($key);
            if (!$test) {
                throw new \Exception(_('Invalid key being removed'));
            }
            if (!$this->isLoaded($key)) {
                $this->loadItem($key);
            }
            if (!is_array($this->data[$key])) {
                $this->data[$key] = [$this->data[$key]];
            }
            $this->data[$key] = array_unique($this->data[$key]);
            $ind = array_search($value, $this->data[$key]);
            if (false !== $ind) {
                $msg = sprintf(
                    '%s: %s, %s: %s',
                    _('Removing Key'),
                    $key,
                    _('Value'),
                    print_r($this->data[$key][$ind], 1)
                );
                self::info($msg);
                unset($this->data[$key][$ind]);
            }
            $this->data[$key] = array_values(array_filter($this->data[$key]));
            $this->dirty[$key] = true;
        } catch (\Exception $e) {
            $str = sprintf(
                '%s: %s: %s, %s: %s',
                _('Remove failed'),
                _('Key'),
                $key,
                _('Error'),
                $e->getMessage()
            );
            self::debug($str);
        }

        return $this;
    }

    /**
     * The row as it was READ, before anything set() touched it.
     *
     * Empty until load() fills it, and empty forever on an object that was
     * built and saved without being read -- which is correct: there was no
     * "before", and the diff against an empty snapshot reads as a create.
     *
     * Filled from data FOG has already paid for. load() SELECTs every column
     * in one query, so this is an array copy of what is already in memory --
     * measured at -0.0058 ms/op against a 0.79 ms object load, which is to
     * say inside the noise. The alternative, re-reading the row before the
     * write, measured +17.6% per edited object and could not be made
     * consistent anyway: outside PDODB::transaction() (the bulk join and
     * a few multi-row writers use it) there are no transactions in packages/web or
     * packages/service, so the re-read is of a row that may already have
     * moved. See ADR 0021's Measurements section.
     *
     * @var array
     */
    protected $original = [];
    /**
     * Whether the last load() fetched a row.
     *
     * isValid() cannot say this: it checks the required fields and an id of
     * 1 or more, and a load() that finds nothing leaves the requested id in
     * place. See wasFound(). Not FOGBase::isLoaded(), the lazy-load guard.
     *
     * @var bool
     */
    protected $found = false;
    /**
     * Each association as it was first read, key => list of ids.
     *
     * Filled by loadItem() for an object that was found, and only then. The
     * list a caller edits with set()/add()/remove() is compared with this to
     * tell what the CALLER added and removed from what another writer did
     * to the links since the read. See assocSetter() and Image::save().
     *
     * @var array
     */
    protected $assocBaseline = [];
    /**
     * Each column as the edit page showed it, key => keyed hash (#2693).
     *
     * Sent back with an edit POST and loaded by setEditBaseline(). save()
     * uses it for one decision only: did the USER change this column? A
     * posted value equal to the baseline is what the form showed, so the
     * user left it alone and it is not written, even when another writer
     * has changed the row since. It is NOT $original: that stays the row as
     * loaded this request, because the audit diff reads it.
     *
     * Hashes, never values: $databaseFields hold secrets (tokens,
     * passwords) and the baseline travels through the browser.
     *
     * @var array
     */
    protected $editBaseline = [];
    /**
     * The columns the last save() wrote, key => the value it bound.
     *
     * Hashed only when the edit handler asks (editBaselineWritten()), so a
     * save with no baseline does no hashing and makes no session key.
     *
     * @var array
     */
    protected $editWritten = [];
    /**
     * Writes the auditChange rows for this save.
     *
     * Attaches to the header the authorization gate wrote for this request.
     * NO HEADER MEANS NO CHANGE ROWS, on purpose: a change row with nothing
     * saying who was allowed to make it is half a record, and the paths with
     * no gate -- service/, reg-task/, the daemons -- get headers of their own
     * in a later merge rather than orphaned detail now.
     *
     * The diff is restricted to keys this object actually set. A save writes
     * every column it can resolve, so diffing the whole row would report
     * every field of every object as changed-from-null on any path that did
     * not load first.
     *
     * Values are NOT filtered here. Redaction decides, inside Audit, because
     * a caller that decides for itself is exactly how a credential ends up in
     * a log -- twice in one week, in two subsystems (ADR 0021 Context 4).
     *
     * @param array|null $changed the columns save() decided changed, as keys,
     *                            when an UPDATE wrote them. That decision is
     *                            the diff, so the audit row and the write
     *                            cannot disagree. Null (a new row) diffs the
     *                            dirty keys, null and '' being the same
     *                            non-change.
     *
     * @return void
     */
    private function _auditChanges($changed = null)
    {
        $audit = Audit::current();
        if (!$audit || $this->_isLogTable()) {
            return;
        }
        $diff = [];
        $keys = null === $changed
            ? array_keys((array)$this->dirty)
            : array_keys($changed);
        foreach ($keys as $key) {
            // Columns only. additionalFields and the objects built by
            // databaseFieldClassRelationships are not storage, and an object
            // has no meaningful before/after to write down.
            if (!isset($this->databaseFields[$key])) {
                continue;
            }
            $old = $this->original[$key] ?? null;
            $new = $this->data[$key] ?? null;
            if (is_object($old) || is_array($old)
                || is_object($new) || is_array($new)
            ) {
                continue;
            }
            // Cast both, so null and '' are the same non-change: set() is
            // called with either spelling all over the tree and neither is a
            // fact worth a row.
            if (null === $changed && (string)$old === (string)$new) {
                continue;
            }
            if ($this->onlyFormChanged((string)$old, (string)$new)) {
                continue;
            }
            $diff[$key] = [$old, $new];
        }
        if (count($diff) < 1) {
            return;
        }
        Audit::changes($audit, $this, (int)$this->get('id'), $diff);
        // This state is now the state of record. Without it a second save in
        // the same request re-reports the first save's changes.
        $this->original = $this->data;
        $this->_openSealedOriginal();
    }
    /**
     * Opens the sealed fields of the snapshot (#3156).
     *
     * The snapshot is what save() compares against, and what an edit page's
     * baseline hash was made from. Both see the plain value, as get() does,
     * so a sealed value does not read as a change on every write.
     *
     * @return void
     */
    protected function _openSealedOriginal()
    {
        foreach (array_keys($this->original) as $key) {
            if ($this->_isSealedField($key)) {
                $this->original[$key] = StoredSecret::open($this->original[$key]);
            }
        }
    }
    /**
     * Whether a write changed only how a value is stored, not the value. Such
     * a write gets no audit row. A model that has such writes overrides it.
     *
     * @param string $old the stored text
     * @param string $new the text that the save wrote
     *
     * @return bool
     */
    protected function onlyFormChanged(string $old, string $new): bool
    {
        return false;
    }
    /**
     * Is this model one of the tables that RECORDS what happened?
     *
     * A log table must not log its own writes. save() and destroy() call
     * logHistory() on success and on failure, so without this a History row
     * would write a History row -- and, since ADR 0021, an auditLog row would
     * write a History row for every audited action, doubling the volume of
     * the table the audit trail exists to replace.
     *
     * Was four separate `!$this instanceof History` checks. Named, because
     * the reason is a property of the class and not an accident of which
     * classes happened to be excluded.
     *
     * @return bool
     */
    private function _isLogTable()
    {
        return $this instanceof History
            || $this instanceof AuditLog
            || $this instanceof AuditChange;
    }
    /**
     * Is this a row that stores the name of an event?
     *
     * FOG saves one for itself the first time that it meets a name. The
     * `..._FAIL` event of a page fires after the failed save and before the
     * answer, so save() must not take such a row for the save of the page
     * (#4627). Not in _isLogTable(): these rows do have a history row.
     *
     * @return bool
     */
    private function _isEventName(): bool
    {
        return $this instanceof HookEvent || $this instanceof NotifyEvent;
    }
    /**
     * The stored history line for a save or a destroy.
     *
     * ADR 0020 decision 5, writer half. This text is DELIBERATELY NOT
     * TRANSLATED, which is the whole change: the four call sites used to
     * wrap every fragment in _(), so what landed in `hText` was a sentence
     * in whatever locale the person who triggered it happened to be using.
     * The row was then unreadable to the next admin, unsearchable across an
     * install with more than one language, and impossible to filter on --
     * "has been successfully updated" is not a value, it is a translation of
     * one.
     *
     * Phase 4 made that stop mattering for anything a person reads: every
     * reader now builds its sentence from the frame (type, subjectType,
     * subjectID, subjectLabel) in the READER's locale. History::summary()
     * is that renderer. So this string's job changed -- it is the stable,
     * machine-comparable record of the event, not the thing on screen.
     *
     * It is not emptied, and that is deliberate too. Three readers still
     * fall back to it: History::summary() itself for any row it cannot
     * frame (legacy rows, TYPE_LOG rows, a plugin's own type), the REST
     * `info` field, and the search filter. An empty column would break all
     * three to save nothing.
     *
     * Kept byte-for-byte in the shape the prose has always had, minus the
     * _() calls, so a legacy row and a new one still sort and read
     * together. The one change is "NAME:" to "Name:" -- save() shouted it
     * and the other three did not, and the inconsistency only survived
     * because each site built its own string.
     *
     * @param string $outcome untranslated outcome clause, e.g.
     *                        'has been successfully updated'
     * @param string $error   optional error text to append
     *
     * @return string
     */
    protected function _historyText($outcome, $error = '')
    {
        $msg = sprintf(
            '%s ID: %s',
            self::shortName($this),
            $this->get('id')
        );
        if ($this->get('name')) {
            $msg .= sprintf(' Name: %s', $this->get('name'));
        }
        $msg .= ' ' . $outcome . '.';
        if ('' !== (string)$error) {
            // The exception's own message. Not translated here either, and
            // frequently not translatable at all -- it is usually the
            // database server's text. Without PDODB's debug tail, which
            // prints the failed statement's bound values -- a password hash
            // or a token -- into a row anyone with History can read.
            $msg .= sprintf(' Error: %s', self::stripQueryDebug($error));
        }

        return $msg;
    }
    /**
     * What save() would bind for one column, from one value.
     *
     * The id, optional-id, empty-value, createdBy/createdTime and trim rules
     * that used to sit inline in save(), unchanged.
     *
     * @param string $key      the friendly key
     * @param string $column   the column
     * @param mixed  $val      the value
     * @param array  $required normalized required keys
     * @param array  $notInt   normalized keys that end in id but are strings
     *
     * @return array|null [value, write a real NULL], or null to omit the id
     */
    private function _bindValue($key, $column, $val, $required, $notInt)
    {
        // GH-1245: set when an empty value has to reach the database
        // as a real SQL NULL rather than being omitted from the
        // statement. See the null guard in save().
        $writeNull = false;

        // Primary key 'id': allow null/empty/0 so DB auto-increments.
        // If it's not a valid positive int, we exclude it from INSERT/UPDATE.
        if (strtolower($key) === 'id') {
            $validId = filter_var($val, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($validId === false) {
                return null; // omit id column entirely
            }
            $val = (int)$validId;
        }

        // Keys ending with "id" (case-insensitive), unless the model
        // has said this one is a string. Without that exclusion a
        // required string id throws "Required database field is
        // empty" while holding a perfectly good value, and an
        // optional one is silently rewritten to 0.
        elseif (strtolower(substr($key, -2)) === 'id'
            && !isset($notInt[$key])
        ) {
            $isRequired = isset($required[$key]);
            $isEmpty = ($val === null) || (is_string($val) && trim($val) === '');

            if ($isRequired) {
                // Required *id must be integer >= 1
                $validated = filter_var($val, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($validated === false) {
                    throw new \Exception(_('Required database field is empty') . ": " . $key);
                }
                $val = (int)$validated;
            } else {
                // Optional *id: allow empty -> NULL; if present, require integer >= 1
                if ($isEmpty) {
                    /*
                     * GH-1245: a null value is omitted from the
                     * statement further down, which is right for a
                     * nullable column -- the server stores NULL. For a
                     * NOT NULL one it is error 1364, "field doesn't
                     * have a default value", on any strict server;
                     * without one the server quietly supplied 0, which
                     * is what `hosts.hostImage` has been getting for
                     * every host created without an image.
                     *
                     * So write that 0 rather than leaving the column
                     * out and depending on the server to guess.
                     */
                    if (self::columnIsNullable($this->databaseTable, $column)) {
                        $val = null;
                    } else {
                        $val = 0;
                    }
                } else {
                    $validated = filter_var($val, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    if ($validated === false) {
                        /*
                         * A present value that is not a row id --
                         * 0, '0', a negative, a non-number. The
                         * meaning is the same "no reference" the
                         * empty branch above handles, so the answer
                         * has to be the same: NULL where the column
                         * can hold one, 0 only where it cannot.
                         *
                         * ADR 0031 is what makes this a fault
                         * rather than a wart. Once a nullable *id
                         * carries a foreign key, 0 is not a value
                         * it can hold at all -- there is no parent
                         * row with that id -- so writing one is
                         * error 1452 and the save is refused. The
                         * migration nulled every 0 already in these
                         * columns; this stops the ORM putting a
                         * fresh one back.
                         */
                        $validated = self::columnIsNullable(
                            $this->databaseTable,
                            $column
                        ) ? null : 0;
                    }
                    $val = (null === $validated)
                        ? null
                        : (int)$validated;
                }
            }
        } else {
            $isRequired = isset($required[$key]);
            $isEmpty = ($val === null) || (is_string($val) && trim($val) === '');
            if ($isEmpty) {
                if ($isRequired) {
                    throw new \Exception(_('Required database field is empty') . ": " . $key);
                }
                // GH-1245: '' is a value only a string column can
                // hold. Everywhere else the server was coercing it;
                // emptyValueFor() writes down what to.
                $val = self::emptyValueFor(
                    $this->databaseTable,
                    $column
                );
                /*
                 * A NULL for a column that cannot hold one means
                 * "leave it out and let the server's DEFAULT apply".
                 * Binding it is error 1048 -- `snapinTasks
                 * .stCheckinDate` and `userAuths.uaExpireDate` are
                 * NOT NULL DEFAULT current_timestamp(), which is why
                 * step 344 left them alone, and MySQL 8 ships
                 * explicit_defaults_for_timestamp=ON so an explicit
                 * NULL is refused rather than turned into "now".
                 */
                $writeNull = (null === $val)
                    && self::columnIsNullable(
                        $this->databaseTable,
                        $column
                    );
            }
        }

        switch ($key) {
            case 'createdBy':
                // Only treat null/empty-string as missing (don't treat "0" as empty)
                if ($val === null || (is_string($val) && trim($val) === '')) {
                    if (self::$FOGUser->isValid()) {
                        $val = trim(self::$FOGUser->get('name'));
                    } else {
                        $val = Audit::MACHINE_ACTOR;
                    }
                }
                break;

            case 'createdTime':
                if (!($val && self::validDate($val))) {
                    $val = self::storageNow();
                }
                break;
        }

        // Normalize strings (but preserve NULL)
        if ($val !== null && is_string($val)) {
            $val = trim($val);
        }

        return [$val, $writeNull];
    }
    /**
     * Does the value about to be bound differ from the one the row held?
     *
     * Both as a string or NULL, compared with ===: '5' and 5 are the same, a
     * boolean is the '0'/'1' PDODB binds, a string is compared trimmed (save()
     * trims what it binds), and NULL and '' are NOT the same. The loaded value
     * is NOT run through save()'s empty-value rules: a stored NULL stays NULL
     * and a stored 0 stays 0, so emptying a column that holds either is seen
     * as the change it is. An array or an object cannot be bound, so it
     * always differs. Wrong in the direction of one extra write, never of a
     * skipped one.
     *
     * @param mixed $new the value about to be bound
     * @param mixed $old the value the row held, as loaded
     *
     * @return bool
     */
    private static function _boundDiffers($new, $old)
    {
        $text = function ($val) {
            if (null === $val) {
                return null;
            }
            if (is_bool($val)) {
                return $val ? '1' : '0';
            }
            if (is_scalar($val)) {
                return trim((string)$val);
            }

            return false;
        };
        $new = $text($new);
        $old = $text($old);

        return false === $new || false === $old || $new !== $old;
    }
    /**
     * The session's key for edit baseline hashes.
     *
     * Random, made once per session and kept in $_SESSION. Keyed, so a hash
     * of a secret cannot be tested offline against guesses.
     *
     * Only the edit page path makes it: editBaselineData() (the page emits a
     * baseline) and the hashing that a posted baseline needs. A save with no
     * baseline, from the API, a daemon or a client check-in, never reaches
     * here, so those requests do not write the session.
     *
     * @return string
     */
    private static function _editBaseKey()
    {
        if (!self::_hasEditBaseKey()) {
            $_SESSION['fog_edit_base_key'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['fog_edit_base_key'];
    }
    /**
     * Does the session hold a usable key for edit baseline hashes?
     *
     * @return bool
     */
    private static function _hasEditBaseKey()
    {
        return !empty($_SESSION['fog_edit_base_key'])
            && is_string($_SESSION['fog_edit_base_key']);
    }
    /**
     * An id for the session's key, safe to send to the browser.
     *
     * The baseline carries it. After a sign-out and sign-in the key is new
     * and the hashes an old tab holds match nothing, so the edit handler
     * ignores a baseline made under another key instead of answering 409
     * for every field the user changed. Never creates the key.
     *
     * @return string the id, or '' when the session has no key
     */
    public static function editKeyId()
    {
        if (!self::_hasEditBaseKey()) {
            return '';
        }

        return substr(
            hash_hmac(
                'sha256',
                'fog-edit-base-key-id',
                $_SESSION['fog_edit_base_key']
            ),
            0,
            16
        );
    }
    /**
     * The keyed hash of one value, as save() would bind it.
     *
     * Normalized by _editText(): a string is trimmed, a boolean
     * is '0'/'1' and a number is its string. NULL is the same as '': a form
     * cannot show the difference, and it posts '' for a NULL column, so an
     * untouched field must hash the same on the page and in the POST.
     *
     * @param mixed $val the value
     *
     * @return string|bool the hash, or false for an array or an object
     */
    public static function editHash($val)
    {
        $text = self::_editText($val);
        if (false === $text) {
            return false;
        }

        return hash_hmac('sha256', $text, self::_editBaseKey());
    }
    /**
     * A value as the edit baseline compares it: NULL is '', a boolean is
     * '0'/'1', a string is trimmed. The one normalization for editHash() and
     * for the conflict decision, so the two cannot disagree about NULL.
     *
     * @param mixed $val the value
     *
     * @return string|bool the text, or false for an array or an object
     */
    private static function _editText($val)
    {
        if (null === $val) {
            return '';
        }
        if (is_bool($val)) {
            return $val ? '1' : '0';
        }
        if (is_scalar($val)) {
            return trim((string)$val);
        }

        return false;
    }
    /**
     * Does a bound value hash to the baseline's hash?
     *
     * @param mixed  $val  the value about to be bound
     * @param string $base the baseline hash
     *
     * @return bool
     */
    private static function _editSame($val, $base)
    {
        $hash = self::editHash($val);

        return false !== $hash && hash_equals((string)$base, $hash);
    }
    /**
     * Does this key still hold what the edit page showed? save() does not
     * write such a column.
     *
     * @param string $key the friendly key
     *
     * @return bool
     */
    protected function editUntouched($key)
    {
        return $this->found
            && array_key_exists($key, $this->editBaseline)
            && self::_editSame($this->get($key), $this->editBaseline[$key]);
    }
    /**
     * One conflicting column, for EditConflict (resolvable conflicts).
     *
     * The two hashes let the page resolve it: Keep mine sends theirsHash
     * as the baseline, so the re-post overwrites on purpose; Take theirs
     * sends yoursHash, so save() reads the column as untouched and skips
     * it. baseHash is the posted baseline, which the edit handler uses to
     * find the loaded value in the audit trail. A secret column carries
     * no value: it is stripped here, so a value never sits in the
     * exception or reaches a log that prints one.
     *
     * @param string $key the friendly key
     * @param mixed  $val the value the save was about to bind
     *
     * @return array
     */
    private function _editConflictEntry($key, $val)
    {
        $theirs = $this->original[$key] ?? null;
        $entry = [
            'field' => $key,
            'yoursHash' => (string)self::editHash($val),
            'theirsHash' => (string)self::editHash($theirs),
            'baseHash' => (string)$this->editBaseline[$key]
        ];
        if (1 === Redaction::values($this, $key, null, null)['redacted']) {
            $entry['secret'] = true;

            return $entry;
        }
        $entry['yours'] = (string)self::_editText($val);
        $entry['theirs'] = (string)self::_editText($theirs);

        return $entry;
    }
    /**
     * Is this an edit baseline hash of this value? For the edit handler,
     * which finds the loaded value of a conflicting column in the audit
     * trail and keeps only the one that matches what the page showed.
     *
     * @param mixed  $val  the value
     * @param string $hash the baseline hash
     *
     * @return bool
     */
    public static function editHashMatches($val, $hash)
    {
        return self::_editSame($val, $hash);
    }
    /**
     * What the edit page emits as this row's baseline.
     *
     * Hashes of the row as loaded, and the id of the key they are made
     * under. A model that posts a list whole adds it under 'lists' (Role).
     * Empty for an object that did not load from a row.
     *
     * @return array ['fields' => key => hash, 'keyId' => string]
     */
    public function editBaselineData()
    {
        $fields = [];
        if (!$this->found) {
            return ['fields' => $fields, 'keyId' => self::editKeyId()];
        }
        foreach ($this->databaseFields as $rawKey => $column) {
            $key = $this->key($rawKey);
            if (trim($column) === ''
                || strtolower($key) === 'id'
                || !array_key_exists($key, $this->original)
            ) {
                continue;
            }
            $hash = self::editHash($this->original[$key]);
            if (false !== $hash) {
                $fields[$key] = $hash;
            }
        }

        return [
            'fields' => $fields,
            'keyId' => self::editKeyId(),
            // When the page loaded, in the zone auditLog.alCreatedTime is
            // written in. A 409 reads the audit trail from here on to say
            // who changed a field. Display only, and only to a user who
            // holds audit.view and could read the trail anyway: a forged
            // time changes the name shown, never what is written.
            'at' => self::storageNow()
        ];
    }
    /**
     * Load the baseline a POST carried.
     *
     * Keeps only keys this model has and hashes of the expected shape. An
     * object that did not load from a row keeps none: with no baseline
     * save() does what it did before. The caller has already checked the key
     * id (FOGPagePost::_applyEditBaseline()).
     *
     * @param array $fields key => hash
     *
     * @return self
     */
    public function setEditBaseline(array $fields)
    {
        if (!$this->found) {
            return $this;
        }
        foreach ($fields as $name => $hash) {
            $key = (string)$name;
            $this->key($key);
            if (!array_key_exists($key, $this->databaseFields)
                || !is_string($hash)
                || 1 !== preg_match('/^[0-9a-f]{64}$/', $hash)
            ) {
                continue;
            }
            $this->editBaseline[$key] = $hash;
        }

        return $this;
    }
    /**
     * Apply the baseline an edit POST carried (FOGPagePost).
     *
     * The field hashes count only when made under this session's key: after
     * a sign-out and sign-in they match nothing. A model with a list
     * baseline (Role) overrides this, since a list is plain names and does
     * not depend on the key.
     *
     * @param array $base  the decoded baseline
     * @param bool  $keyOk the baseline's key id is this session's
     *
     * @return bool whether any part of the baseline was applied
     */
    public function applyEditBase(array $base, $keyOk)
    {
        if (!$keyOk) {
            return false;
        }
        $this->setEditBaseline((array)($base['fields'] ?? []));

        return true;
    }
    /**
     * What the last save() wrote, for the edit page to merge into its
     * baseline. Only these: a tab still showing another column's old value
     * must stay protected. Hashed here, so only the edit handler pays for it.
     *
     * @return array ['fields' => key => hash]; Role adds 'lists'
     */
    public function editBaselineWritten()
    {
        $fields = [];
        foreach ($this->editWritten as $key => $val) {
            $hash = self::editHash($val);
            if (false !== $hash) {
                $fields[$key] = $hash;
            }
        }

        return ['fields' => $fields];
    }
    /**
     * A save has stored everything it was going to: nothing is pending.
     *
     * Clears the dirty mark of the columns only. additionalFields stay
     * marked: Host::save(), Image::save() and every assocSetter() read them
     * AFTER parent::save() returns, and clearing them here would turn every
     * association write off.
     *
     * @return void
     */
    private function _savedClean()
    {
        foreach ($this->_columnKeys() as $columnKey) {
            unset($this->dirty[$columnKey]);
        }
    }
    /**
     * The database fields' keys, normalized the way dirty() marks them.
     *
     * @return string[]
     */
    private function _columnKeys()
    {
        $keys = [];
        foreach (array_keys($this->databaseFields) as $rawKey) {
            $keys[] = $this->key($rawKey);
        }
        return $keys;
    }
    /**
     * Makes the next save() of a NEW object a plain INSERT (#2756).
     *
     * A duplicate unique key then writes nothing and save() throws
     * DuplicateKey, where it used to overwrite the stored row (or fail with
     * an unexplained false). Call it on every create a person or an API
     * client asks for. Leave it off for an internal re-save that relies on
     * the upsert. It changes nothing for an object that has an id. The flag
     * stays set: every save of a new object (no id) is a plain INSERT.
     *
     * @param bool $on turn the mode on or off
     *
     * @return object
     */
    public function plainInsert($on = true)
    {
        $this->plainInsertCreate = (bool)$on;
        return $this;
    }
    /**
     * Mark an import before its first save, even if a later association
     * write fails. The marker is internal and never changes an existing row.
     *
     * @param bool $remote True for a Remote FOG pull, false for a file import.
     *
     * @return void
     */
    public function markImportedOrigin(bool $remote = true): void
    {
        $this->exportOrigin = $remote ? 'imported' : 'unknown';
    }
    /**
     * Builds the DuplicateKey for a refused insert.
     *
     * The columns come from the schema manifest (no query after the failure)
     * and the field names from this model's $databaseFields.
     *
     * @param string $key the unique key name, parsed by the caller
     *
     * @return DuplicateKey
     */
    private function _duplicateKey($key)
    {
        $columns = DuplicateKey::columnsFromManifest(
            SchemaReconciler::manifest(),
            $this->databaseTable,
            $key
        );
        $fields = [];
        foreach ($columns as $column) {
            foreach ($this->databaseFields as $field => $dbColumn) {
                if (0 === strcasecmp(trim($dbColumn), $column)) {
                    $fields[] = (string)$field;
                    break;
                }
            }
        }
        return new DuplicateKey($this->databaseTable, $key, $columns, $fields);
    }
    /**
     * Is a field empty, by the rule isValid() has for a required field?
     *
     * @param string $key the friendly name
     *
     * @return bool
     */
    private function _isRequiredEmpty($key)
    {
        $key = $this->key($key);
        $val = $this->get($key);
        $notInt = [];
        foreach ($this->databaseFieldsNotInt as $name) {
            $notInt[$this->key($name)] = true;
        }
        // A foreign key holds an integer >= 1, unless the model says that the
        // key is a string (GH-1153).
        if (strtolower(substr($key, -2)) === 'id' && !isset($notInt[$key])) {
            return false === filter_var(
                $val,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
        }

        // 0 and "0" are values.
        return $val === null || (is_string($val) && trim($val) === '');
    }
    /**
     * Did the caller set the field or one of its controllers?
     *
     * @param string $field the required field
     * @param array  $sets  its rule sets
     *
     * @return bool
     */
    private function _isAnySet($field, array $sets)
    {
        $names = [$field];
        foreach ($sets as $set) {
            $names = array_merge($names, array_keys($set));
        }
        foreach ($names as $name) {
            if (isset($this->dirty[$this->key($name)])) {
                return true;
            }
        }
        return false;
    }
    /**
     * Do all the controllers of one rule set match? Mirrors evaluate() in
     * js/fog/fog.conditional.fields.js.
     *
     * @param array $set controller => accepted values, ['not' => values] or
     *                   ['min' => number]
     *
     * @return bool
     */
    private function _ruleSetMatches(array $set)
    {
        foreach ($set as $controller => $condition) {
            $value = (string)$this->get($controller);
            $condition = (array)$condition;
            if (array_key_exists('not', $condition)) {
                $match = !in_array(
                    $value,
                    array_map('strval', (array)$condition['not']),
                    true
                );
            } elseif (array_key_exists('min', $condition)) {
                $match = is_numeric($value) && $value >= $condition['min'];
            } else {
                $match = in_array(
                    $value,
                    array_map('strval', $condition),
                    true
                );
            }
            if (!$match) {
                return false;
            }
        }
        return true;
    }
    /**
     * Refuses an empty field that $databaseFieldsRequiredWhen requires.
     *
     * @throws \InvalidArgumentException code 400, naming the field
     *
     * @return void
     */
    protected function assertRequiredWhen()
    {
        // The same test save() has for a row it will UPDATE.
        $existing = $this->found
            && isset($this->databaseFields['id'])
            && false !== filter_var(
                $this->data['id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
        foreach ($this->databaseFieldsRequiredWhen as $field => $when) {
            // One rule set, or a list of rule sets of which any one may match.
            $sets = array_keys($when) === range(0, count($when) - 1)
                ? $when
                : [$when];
            // A stored row that already breaks the rule must still take a
            // write of another field: a host has to check in.
            if ($existing && !$this->_isAnySet($field, $sets)) {
                continue;
            }
            $applies = false;
            foreach ($sets as $set) {
                if ($this->_ruleSetMatches($set)) {
                    $applies = true;
                    break;
                }
            }
            if (!$applies) {
                continue;
            }
            // A sealed value this server cannot open reads as '', but the
            // field is not empty.
            if ($this->_isRequiredEmpty($field)
                && !$this->isSealedUnreadable($field)
            ) {
                throw new \InvalidArgumentException(
                    _('Required database field is empty') . ': ' . $field,
                    400
                );
            }
        }
    }
    /** Refuse writes that would assign ordinary settings to maintenance hosts. */
    protected function assertRegularHostAssignment(): void
    {
        if (isset($this->databaseFields['hostID'])
            && \FOG\Items\Host::isRegularAssignmentTable($this->databaseTable)
        ) {
            \FOG\Items\Host::assertRegularAssignments([
                $this->get('hostID'),
                $this->original['hostID'] ?? null,
            ]);
        }
    }

    /**
     * Stores data into the database.
     *
     * An existing row is UPDATEd with the columns a caller set whose bound
     * value differs from the row as loaded, so two writers of different
     * columns do not undo each other. A new row writes every column, as it
     * always did. See $databaseFieldsAlwaysWritten.
     *
     * A unique value another row holds throws DuplicateKey on every arm:
     * the UPDATE, the plain INSERT and the upsert. An edit conflict throws
     * EditConflict (#2693), and a subclass may throw its own refusal. So does
     * a field that $databaseFieldsRequiredWhen requires. Other failures
     * return false.
     *
     * @return bool|object
     */
    public function save()
    {
        // The cause of an older failure is not the cause of this one (#4627).
        // A row that FOG saves for itself changes nothing here.
        $noted = !$this->_isLogTable() && !$this->_isEventName();
        if ($noted) {
            Problem::noteFailedSave('');
        }
        $this->assertRegularHostAssignment();
        // Before the try: the refusal is the caller's to answer, not a
        // failed write to log.
        $this->assertRequiredWhen();
        // #4440: a change to who gets a certificate needs its own right.
        $certificateGrants = CertificateGrants::beforeSave($this->databaseTable, $this);
        // The server's code for the failed write. 0 when no write failed.
        $failCode = 0;
        try {
            $insertKeys = [];
            $insertValKeys = [];
            $insertValues = [];
            $updateData = [];

            if (count($this->aliasedFields ?: []) > 0) {
                self::arrayRemove($this->aliasedFields, $this->databaseFields);
            }

            // Build a lookup of required keys (normalized the same way isValid() does)
            $required = [];
            foreach ($this->databaseFieldsRequired as $reqKey) {
                $reqKeyNorm = $this->key($reqKey);
                $required[$reqKeyNorm] = true;
            }

            // The model's own list of keys that end in "id" without being a
            // foreign key. Normalized the same way, so the branch below can
            // ask about $key directly.
            $notInt = [];
            foreach ($this->databaseFieldsNotInt as $strKey) {
                $notInt[$this->key($strKey)] = true;
            }

            // GH-1946: on a new row, a field the caller never set is left
            // out of the INSERT, so the column's own DEFAULT applies. Filled
            // in with emptyValueFor() instead, imageEnabled DEFAULT 1 became
            // 0 and POST /image made a disabled image. Not for an existing
            // row: there an omitted column keeps its stored value, which is
            // already right. Only for a NOT NULL column with a DEFAULT: one
            // with no DEFAULT is error 1364 if omitted, and a nullable one
            // would turn today's '' into NULL.
            $isNew = false === filter_var(
                $this->data['id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            $noDefault = $isNew
                ? self::columnsRequiringValue($this->databaseTable)
                : [];

            // An EXISTING row is one this object read: load() found it. Not
            // "the id is a positive int" -- an object handed an id whose row
            // does not exist has to INSERT it, as it always did, and an
            // UPDATE would write nothing and report success. An object built
            // from an array or by loadMany() has no snapshot, so it keeps
            // the whole-row statement too.
            $isExisting = !$isNew
                && $this->found
                && isset($this->databaseFields['id']);
            // #3216: the properties the caller marked, read before the
            // save clears the marks. Only a host, an image or a snapin
            // sends a webhook event, and only an object with an id it did
            // not load needs this list (the others report what they wrote).
            $eventDirty = [];
            if (!$isNew
                && !$isExisting
                && null !== EntityEvents::keyOf($this)
            ) {
                $eventDirty = array_values(
                    array_intersect(
                        array_keys($this->dirty),
                        $this->_columnKeys()
                    )
                );
            }
            // Columns written, dirty and different, on an existing row.
            $changed = [];
            // #2693: columns the user changed that another writer changed
            // too since the edit page loaded, and the value bound for each
            // column this save writes.
            $conflicts = [];
            $writtenBound = [];
            $setParts = [];
            $setValues = [];
            $always = [];
            foreach ($this->databaseFieldsAlwaysWritten as $alwaysKey) {
                $always[$this->key($alwaysKey)] = true;
            }

            // #2551: the model's insert-only keys, normalized as above. On
            // an existing row the column is left out of the statement, so
            // the stored value stays.
            $insertOnly = [];
            if (!$isNew) {
                foreach ($this->databaseFieldsInsertOnly as $onlyKey) {
                    $insertOnly[$this->key($onlyKey)] = true;
                }
            }

            foreach ($this->databaseFields as $rawKey => $column) {
                $key = $this->key($rawKey);
                $column = trim($column);

                if ($column === '' || isset($insertOnly[$key])) {
                    continue;
                }

                // createdBy and createdTime are filled in below when empty,
                // so they always go through.
                if ($isNew
                    && !array_key_exists($key, $this->data)
                    && !isset($required[$key])
                    && !isset($noDefault[strtolower($column)])
                    && '' !== self::columnType($this->databaseTable, $column)
                    && !self::columnIsNullable($this->databaseTable, $column)
                    && !in_array($key, ['createdBy', 'createdTime'], true)
                ) {
                    continue;
                }

                $eColumn = sprintf('`%s`', $column);
                $paramInsert = sprintf(':%s_insert', $column);
                $paramSet = sprintf(':%s_set', $column);

                // An existing row writes only what a caller touched. An
                // untouched column is not read, not validated and not sent:
                // it holds what some other writer may have stored since this
                // object was loaded, and a write of the loaded value would
                // undo it. The id is the WHERE, never the SET.
                if ($isExisting
                    && (strtolower($key) === 'id' || !isset($this->dirty[$key]))
                ) {
                    continue;
                }

                $sealedKey = $this->_isSealedField($key);
                $bound = $this->_bindValue(
                    $key,
                    $column,
                    $this->get($key),
                    $required,
                    $notInt
                );
                if (null === $bound) {
                    continue; // omit id column entirely
                }
                list($val, $writeNull) = $bound;
                // A sealed field (#3156): get() above opened the value. A
                // caller that holds sealed text (a copied row) binds that
                // text, not the '' an unopenable value opens to, so seal()
                // below can refuse another server's key instead of
                // overwriting it with ''.
                if ($sealedKey && is_string($val)) {
                    $held = trim((string)($this->data[$key] ?? ''));
                    if (StoredSecret::isSealed($held)) {
                        $val = $held;
                    }
                }
                // #2760: a caller that set() NULL on a nullable column asked
                // for NULL. get() above read it as '' and _bindValue() mapped
                // that to '' for a string column, so NULL was stored as ''.
                // The raw value is read from the data, not through get(), and
                // is bound as a real NULL, the way an emptied nullable *id is.
                // Only a column the caller set: an unset one on a new row is
                // not dirty and keeps the handling above (GH-1946). An
                // explicit '' is not NULL and is still bound as '' (6b1c9f6f9d:
                // NULL and '' are a change). NOT NULL columns are left alone,
                // and so are the two columns _bindValue() fills in.
                if (isset($this->dirty[$key])
                    && strtolower($key) !== 'id'
                    && !in_array($key, ['createdBy', 'createdTime'], true)
                    && array_key_exists($key, $this->data)
                    && null === $this->data[$key]
                    && self::columnIsNullable($this->databaseTable, $column)
                ) {
                    $val = null;
                    $writeNull = true;
                }
                // An existing row can be CLEARED: a nullable *id column the
                // caller emptied binds NULL, where a new row leaves it out
                // and lets the server's NULL default apply. Omitted here, the
                // UPDATE would report success and keep the old id.
                if ($isExisting
                    && null === $val
                    && !$writeNull
                    && self::columnIsNullable($this->databaseTable, $column)
                ) {
                    $writeNull = true;
                }

                // Don't make an entry if the value isn't set (null = truly unset).
                // Empty string is a valid user-supplied value and must be written.
                //
                // GH-1245: an emptied DATE column is the exception. Omitting
                // it would leave ON DUPLICATE KEY UPDATE with nothing to say
                // about that column, so an existing date could never be
                // cleared -- the write would report success and change
                // nothing. It is bound as a real NULL instead.
                if ($val === null && !$writeNull) {
                    continue;
                }

                if ($isExisting && array_key_exists($key, $this->editBaseline)) {
                    // #2693: the edit page sent what it showed for this
                    // column. A posted value equal to it is a column the
                    // user did not touch, so it is not written, even if
                    // the row has moved since the page loaded.
                    if (self::_editSame($val, $this->editBaseline[$key])) {
                        continue;
                    }
                    // The user changed it. If the row also moved off what
                    // the page showed, to something other than what is
                    // being posted, two people changed one column: refuse.
                    // Compared the way the baseline hashes it (NULL is ''),
                    // so a NULL written since, then cleared here, is no clash.
                    if (array_key_exists($key, $this->original)
                        && (false === self::_editText($val)
                            || self::_editText($val)
                            !== self::_editText($this->original[$key]))
                        && !self::_editSame(
                            $this->original[$key],
                            $this->editBaseline[$key]
                        )
                    ) {
                        $conflicts[] = $this->_editConflictEntry($key, $val);
                        continue;
                    }
                }

                if ($isExisting) {
                    // Dirty is "a caller said so"; changed is "and it is not
                    // what the row already held". The value is compared the
                    // way it will be bound, so '5' and 5, or ' x ' and 'x',
                    // are no change, and null and '' are not one.
                    if (array_key_exists($key, $this->original)
                        && !self::_boundDiffers($val, $this->original[$key])
                    ) {
                        continue;
                    }
                    // A sealed field (#3156): the plain value that equals
                    // the opened stored one is no change either, since a
                    // new seal would differ on every write. seal() throws
                    // for a sealed value this key does not open; the catch
                    // below makes that a failed save.
                    if ($sealedKey && is_string($val) && '' !== $val) {
                        if (array_key_exists($key, $this->original)
                            && !self::_boundDiffers(
                                $val,
                                StoredSecret::open($this->original[$key])
                            )
                        ) {
                            continue;
                        }
                        $val = StoredSecret::sealFor($this->databaseTable, $column, $val);
                    }
                    $changed[$key] = true;
                    $writtenBound[$key] = $val;
                    $setParts[] = sprintf('%s=%s', $eColumn, $paramSet);
                    $setValues[$paramSet] = $val;
                    continue;
                }

                // A new row stores a sealed field sealed (#3156).
                if ($sealedKey && is_string($val) && '' !== $val) {
                    $val = StoredSecret::sealFor($this->databaseTable, $column, $val);
                }
                $insertKeys[] = $eColumn;
                $insertValKeys[] = $paramInsert;
                $insertValues[] = $val;

                $updateData[] = sprintf('%s=VALUES(%s)', $eColumn, $eColumn);
            }

            if ($isNew) {
                $originColumns = ['hosts' => 'hostExportOrigin', 'groups' => 'groupExportOrigin'];
                $originColumn = $originColumns[$this->databaseTable] ?? '';
                // New code can run before its schema update (#3089). Naming
                // a column the table does not have would refuse every new
                // host and group until then.
                if ('' !== $originColumn
                    && in_array(
                        strtolower($originColumn),
                        DatabaseManager::tableColumns($this->databaseTable),
                        true
                    )
                ) {
                    $insertKeys[] = '`' . $originColumn . '`';
                    $insertValKeys[] = ':fog_export_origin';
                    $insertValues[] = $this->exportOrigin;
                }
            }

            if (count($conflicts) > 0) {
                // Nothing has been written. The edit handler answers this
                // class as HTTP 409, and the catch below hands it on instead
                // of turning it into "false".
                throw new EditConflict(
                    sprintf(
                        _('Another user changed %s since you opened this page. Reload to see the change.'),
                        implode(', ', array_column($conflicts, 'field'))
                    ),
                    $conflicts
                );
            }
            $plainInsert = false;
            if ($isExisting) {
                if (count($setParts) < 1) {
                    // Nothing a caller touched differs from the row. No
                    // statement, no history line and no audit row: nothing
                    // happened. Still a success, so `if (!parent::save())`
                    // in every override carries on to its associations.
                    $this->_savedClean();
                    return $this;
                }
                // A column the server rewrites on its own whenever any other
                // column changes (userAuths.uaExpireDate) is written back as
                // itself, which is the one thing that stops the server doing
                // it. Only reached when a real column is being written.
                foreach ($this->databaseFields as $rawKey => $column) {
                    $column = trim($column);
                    if ($column === ''
                        || !isset($always[$this->key($rawKey)])
                        || isset($changed[$this->key($rawKey)])
                    ) {
                        continue;
                    }
                    $setParts[] = sprintf('`%s`=`%s`', $column, $column);
                }
                $query = sprintf(
                    $this->updateQueryTemplate,
                    $this->databaseTable,
                    implode(',', $setParts),
                    trim($this->databaseFields['id']),
                    ':fog_pk_id'
                );
                $queryArray = $setValues;
                $queryArray[':fog_pk_id'] = (int)$this->data['id'];
            } else {
                // #2756: a create that must not overwrite is a plain INSERT.
                // Only for a new object; an id that names no row keeps the
                // upsert it always had.
                $plainInsert = $isNew && $this->plainInsertCreate;
                if (!$plainInsert) {
                    // #2844: when the unique key meets an existing row and
                    // no value differs, the server reports insertId() 0, and
                    // the "no valid ID" check below fails a save that stored
                    // the data. LAST_INSERT_ID(expr) sets the value
                    // insertId() returns (MySQL and MariaDB), so the existing
                    // row's id comes back, changed or not. A real insert
                    // still returns its new id. The server counts rows 1 for
                    // an insert, 2 for a changed duplicate and 0 for an
                    // unchanged one (save() reads that below).
                    $idColumn = trim($this->databaseFields['id']);
                    $updateData[] = sprintf(
                        '`%s`=LAST_INSERT_ID(`%s`)',
                        $idColumn,
                        $idColumn
                    );
                }
                $query = sprintf(
                    $this->insertQueryTemplate,
                    $this->databaseTable,
                    implode(',', (array)$insertKeys),
                    implode(',', (array)$insertValKeys),
                    $plainInsert ? '' : 'ON DUPLICATE KEY UPDATE',
                    $plainInsert ? '' : implode(',', (array)$updateData)
                );

                $queryArray = array_combine($insertValKeys, $insertValues);
            }

            $msg = sprintf(
                '%s %s %s',
                _('Saving data for'),
                self::shortName($this),
                _('object')
            );
            self::info($msg);

            // A unique value another row holds is refused the same way on
            // every arm (#2756 for a plain INSERT create, then the UPDATE,
            // then the upsert, scorecard row 65): nothing is logged and no
            // server text is recorded, because it holds the value the
            // caller sent, and the caller gets a DuplicateKey. The upsert
            // meets one when its UPDATE half moves a row onto a value a
            // third row holds: an object with an id it did not load, or a
            // table with two unique keys.
            $wasQuiet = PDODB::$quietDuplicateKey;
            PDODB::$quietDuplicateKey = true;
            try {
                self::$DB->query($query, [], $queryArray);
            } catch (\PDOException $pe) {
                // Inside PDODB::transaction() the query throws instead of
                // returning. A duplicate must still become DuplicateKey
                // below, not reach the generic catch, which writes the
                // object's name (the duplicate value) to history and answers
                // 500. Anything else propagates as before.
                if (1062 !== (int)($pe->errorInfo[1] ?? 0)) {
                    throw $pe;
                }
            } finally {
                PDODB::$quietDuplicateKey = $wasQuiet;
            }
            // #2844: read the row count first, before any other query on
            // the shared handle replaces it. Only the upsert reads it.
            $upsertRows = (!$isExisting && !$plainInsert)
                ? self::$DB->affectedRows()
                : null;
            // Read the failure before anything else runs a query on the
            // shared handle and replaces it (manifest() asks the server for
            // its version). The code is read only after a failure, and the
            // server text only for a duplicate.
            $failCode = self::$DB->error ? (int)self::$DB->errorCode : 0;
            $failInfo = 1062 === $failCode ? (array)self::$DB->lastErrorInfo : [];
            if (self::$DB->error && 1062 === $failCode) {
                // The key name is parsed here, in a call that has returned
                // before the exception exists. Passing the server message
                // into the builder would put the entry value in the
                // exception's stack trace arguments.
                $dupKey = DuplicateKey::keyFromServerMessage(
                    $this->databaseTable,
                    (string)($failInfo[2] ?? '')
                );
                $dup = $this->_duplicateKey($dupKey);
                // Row 65: callers of the upsert used to ignore its false, so
                // the old failed-save log line was the only trace a daemon
                // or a FOS endpoint left. Keep one, without the value: the
                // message names the table and the key only.
                // Only the upsert arm writes this line, on purpose: the UPDATE
                // and plain-INSERT arms never logged a duplicate, and their
                // callers answer the DuplicateKey themselves.
                if (!$isExisting && !$plainInsert) {
                    self::logFault($dup->getMessage());
                }
                throw $dup;
            }
            /*
             * PDODB swallows a rejected statement, so ASK it.
             *
             * PDO runs in ERRMODE_EXCEPTION, but PDODB::query() catches the
             * PDOException, records the message on ->error and returns
             * normally; it rethrows only when $throwOnQueryError is true,
             * which nothing sets and which must not be set globally -- it
             * would turn every already-tolerated failure across the codebase
             * into an uncaught 500 at once.
             *
             * So without this check the catch below never runs on a real SQL
             * error. For a NEW row that was survivable by accident: insertId()
             * comes back 0 and the "no valid ID was assigned" throw further
             * down catches it. For an EXISTING row -- every progress update,
             * every task state change, every inventory write against a known
             * host -- there was nothing to catch on, so save() went on to log
             * the SUCCESS message and return $this. `if (!$obj->save())` was
             * not merely unrecorded on those paths, it was answered "fine".
             *
             * Truthy rather than `false !== ...`: PDODB declares $error with
             * no default, so it is null until the first statement runs, and
             * Schema::_processSchema()'s `false !== ->error` idiom would fire
             * on that. Truthy reads both spellings of "no error" the same way.
             */
            if (self::$DB->error) {
                throw new \Exception((string) self::$DB->error);
            }
            // #2844: an upsert that met an existing row and changed nothing
            // reports 0 rows, and LAST_INSERT_ID() gave insertId() that row's
            // id. Like an existing object with no change (above), it is a
            // clean save: no history line and no audit row.
            if (!$isExisting && !$plainInsert && 0 === (int)$upsertRows) {
                $existingId = (int)self::$DB->insertId();
                if ($existingId > 0) {
                    if (false === filter_var(
                        $this->get('id'),
                        FILTER_VALIDATE_INT,
                        ['options' => ['min_range' => 1]]
                    )) {
                        $this->set('id', $existingId);
                    }
                    $this->_savedClean();
                    return $this;
                }
            }
            // An UPDATE that matched no row is a success only if the row is
            // still there: MySQL also counts 0 when every value was already
            // equal. A row another writer deleted since the load is neither
            // updated nor reported as saved, and gets no history or audit row.
            if ($isExisting && 0 === (int)self::$DB->affectedRows()) {
                self::$DB->query(
                    sprintf(
                        'SELECT 1 FROM `%s` WHERE `%s`=:fog_pk_id',
                        $this->databaseTable,
                        trim($this->databaseFields['id'])
                    ),
                    [],
                    [':fog_pk_id' => (int)$this->data['id']]
                );
                if (self::$DB->error) {
                    throw new \Exception((string) self::$DB->error);
                }
                if (!self::$DB->fetch()->get()) {
                    self::logFault(
                        sprintf(
                            '%s: %s, %s: %s',
                            _('The row no longer exists'),
                            self::shortName($this),
                            _('ID'),
                            $this->get('id')
                        )
                    );
                    return false;
                }
            }
            $lastInsertID = self::$DB->insertId();

            // Force ID correctness: if we still don't have a valid ID, this wasn't created properly.
            $currentId = $this->get('id');
            $validCurrentId = filter_var($currentId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if ($validCurrentId === false) {
                $newId = (int)$lastInsertID;
                if ($newId > 0) {
                    $this->set('id', $newId);
                } else {
                    // This prevents "Task ID: 0 ... successfully updated" lies.
                    throw new \Exception(_('Save completed but no valid ID was assigned (insertId=0). Possible duplicate-key update or missing auto-increment.'));
                }
            }

            if (!$this->_isLogTable() && !$this instanceof Plugin) {
                $msg = $this->_historyText('has been successfully updated');
                // ADR 0020 phase 3: the frame beside the prose. The
                // subject is this object -- its class, its id and its name
                // -- and it is read here rather than at the writer because
                // this is where all three are in hand. Same two fields the
                // sentence above uses, so the row and its prose cannot
                // disagree.
                self::logHistory(
                    $msg,
                    [
                        'type' => History::TYPE_UPDATE,
                        'subjectType' => strtolower(self::shortName($this)),
                        'subjectID' => (int)$this->get('id'),
                        'subjectLabel' => (string)$this->get('name')
                    ]
                );
            }
            // After the row is known to have stored, and after its id
            // exists: a change row pointing at subject 0 is worse than none.
            // An existing row audits the columns it just wrote, so the
            // write and its audit row cannot disagree about "changed".
            $this->_auditChanges($isExisting ? $changed : null);
            // The row now holds what was written, so that is the baseline
            // for the next save of this object. After the audit, which
            // diffs against the old one.
            // A new row has no snapshot to refresh: a partial one would stop
            // a later load() from taking the real one.
            if ($isExisting) {
                foreach (array_keys($changed) as $writtenKey) {
                    $this->original[$writtenKey]
                        = $this->data[$writtenKey] ?? null;
                    $this->editWritten[$writtenKey]
                        = $writtenBound[$writtenKey];
                }
            }
            $this->_savedClean();
            CertificateGrants::record($certificateGrants);
            // #3216: the row is stored. A host, an image or a snapin tells
            // the webhook outbox. Best effort: it never throws.
            if (null !== EntityEvents::keyOf($this)) {
                EntityEvents::saved(
                    $this,
                    $isNew,
                    $isExisting ? array_keys($changed) : $eventDirty
                );
            }
        } catch (\Exception $e) {
            // #2693: an edit conflict is the caller's to answer, not a
            // failed write to log.
            if ($e instanceof EditConflict) {
                throw $e;
            }
            // #2756, row 65: a duplicate on any arm is the caller's to
            // answer. No history row and no fault line: either would carry
            // the entry the caller sent.
            if ($e instanceof DuplicateKey) {
                throw $e;
            }
            // #3437: the whole transaction is gone, not this row alone, so
            // the error is for whoever opened it. retryTransaction() runs
            // the work again.
            if (PDODB::askedToRestart($e) && self::$DB->hasActiveTransaction()) {
                throw $e;
            }
            if (!$this->_isLogTable()) {
                $msg = $this->_historyText(
                    'has failed to save',
                    $e->getMessage()
                );
                // ADR 0020 phase 3: the frame beside the prose. The
                // subject is this object -- its class, its id and its name
                // -- and it is read here rather than at the writer because
                // this is where all three are in hand. Same two fields the
                // sentence above uses, so the row and its prose cannot
                // disagree.
                $write = function () use ($msg) {
                    self::logHistory(
                        $msg,
                        [
                            'type' => History::TYPE_UPDATE_FAILED,
                            'subjectType' => strtolower(self::shortName($this)),
                            'subjectID' => (int)$this->get('id'),
                            'subjectLabel' => (string)$this->get('name')
                        ]
                    );
                };
                $write();
                // A rollback takes the row with it. Write it again (#3392).
                PDODB::afterTransaction(
                    static function ($committed) use ($write) {
                        if (!$committed) {
                            $write();
                        }
                    }
                );
            }

            $msg = sprintf(
                '%s: %s: %s, %s: %s, %s: %s, %s: %s',
                _('Database save failed'),
                _('Class'),
                self::shortName($this),
                _('Table'),
                $this->databaseTable,
                _('ID'),
                $this->get('id'),
                _('Error'),
                $e->getMessage()
            );
            self::debug($msg);
            /*
             * The line that actually gets written. debug() above needs
             * FOG_LOG_DEBUG turned on, and logHistory() needs somebody signed
             * in -- neither is true on the paths that generate most of these,
             * which is the whole of packages/web/service/, lib/reg-task/ and
             * the eight daemons. See FOGBase::logFault().
             *
             * Written LAST, after the history row has been attempted rather
             * than before, so the fault line names the failure that started
             * this and any second failure logging it produces gets its own
             * line rather than replacing that one. Which class and table
             * carry it are in the message because the reader of this file has
             * only the message: there is no row to join back to.
             *
             * Not for a missing table on a new install, before the schema
             * runs: PDODB logs none either (#3487, #4715).
             */
            if (1146 !== $failCode || !PDODB::hasNoTables()) {
                self::logFault($msg);
            }
            if ($noted) {
                Problem::noteFailedSave(self::faultText($msg));
            }

            return false;
        }

        return $this;
    }
    /**
     * Loads the item from the database.
     *
     * @param string $key the key to load
     *
     * @throws Exception
     *
     * @return object
     */
    public function load($key = 'id')
    {
        // Reset first: a load() that throws or finds nothing must not keep
        // the answer of an earlier one. See wasFound().
        $this->found = false;
        try {
            if (!is_string($key)) {
                throw new \Exception(_('Key field must be a string'));
            }
            if (!$key) {
                throw new \Exception(_('No key being requested'));
            }
            $test = $this->_testFields($key);
            if (!$test) {
                throw new \Exception(_('Invalid key being added'));
            }
            $val = $this->get($key);
            if (!$val) {
                throw new \Exception(
                    sprintf(
                        '%s: %s',
                        _('Operation field not set'),
                        $key
                    )
                );
            }
            $join = $whereArrayAnd = [];
            $c = null;
            $this->buildQuery($join, $whereArrayAnd, $c);
            $join = array_filter((array) $join);
            $join = implode((array) $join);
            $fields = [];
            $this->getcolumns($fields);
            $key = $this->key($key);
            $paramKey = sprintf(':%s', $key);
            $query = sprintf(
                $this->loadQueryTemplate,
                implode(',', $fields),
                $this->databaseTable,
                $join,
                $this->databaseFields[$key],
                $paramKey,
                (
                    count($whereArrayAnd ?: []) ?
                    sprintf(
                        ' AND %s',
                        implode(' AND ', $whereArrayAnd)
                    ) :
                    ''
                )
            );
            $msg = sprintf(
                '%s %s',
                _('Loading data to field'),
                $key
            );
            self::info($msg);
            $queryArray = array_combine(
                (array) $paramKey,
                (array) $val
            );
            self::$DB->query(
                $query,
                [],
                $queryArray
            );
            $vals = self::$DB->fetch()->get();
            /*
             * A rejected SELECT is swallowed the same way a rejected INSERT
             * is -- see save(). fetch()->get() then hands back nothing, and
             * an object that could not be read is indistinguishable from a
             * row that genuinely holds no data. That is the read half of the
             * same defect: not a wrong answer anybody can see, a plausible
             * empty one.
             *
             * AFTER the fetch, not between it and the query, so that ONE
             * check covers both halves of the read. fetch() records its own
             * failure on ->error and never clears one, and query() always
             * sets ->error immediately before -- so a fetch that failed
             * because the query did still reports the query's message here,
             * not "No query result, use query() first".
             *
             * Recorded HERE rather than in the catch below, and that split is
             * the point. This catch also handles the method's ORDINARY
             * control flow -- "Operation field not set" fires on every
             * `new Host()` built without an id, which is constant traffic --
             * so faulting the whole catch would bury the one line that
             * matters under thousands that do not.
             *
             * Throwing after logging costs nothing and buys the debug line
             * below: setQuery() merges (fastmerge, never clears), so skipping
             * it with no rows to merge leaves the object exactly as it was.
             * load() still returns $this either way -- `new Host(42)` must
             * not become fatal because a read failed.
             */
            if (self::$DB->error) {
                self::logFault(
                    sprintf(
                        '%s: %s: %s, %s: %s, %s: %s, %s: %s',
                        _('Database load failed'),
                        _('Class'),
                        self::shortName($this),
                        _('Table'),
                        $this->databaseTable,
                        _('Key'),
                        $key,
                        _('Error'),
                        self::$DB->error
                    )
                );
                throw new \Exception((string) self::$DB->error);
            }
            // A fetch with no row merges nothing and leaves the requested id
            // in place, so the object looks like a record. Note whether a row
            // came back; wasFound() reads this.
            $this->found = is_array($vals) && count($vals) > 0;
            $this->setQuery($vals);
            // The audit "before", taken here because here is where the row
            // exists in memory for free. FIRST read only: loadItem() calls
            // load() again for a lazily-fetched key, and refreshing the
            // snapshot then would fold changes already made into the
            // baseline and report them as no change at all.
            // The one exception: an object with no column set since its last
            // save is exactly the row it just read, so that read is the new
            // baseline. save() compares against this, and a stale one would
            // skip a real change that happens to equal the first read.
            $pending = false;
            foreach ($this->_columnKeys() as $dirtyKey) {
                if ('id' !== $dirtyKey && isset($this->dirty[$dirtyKey])) {
                    $pending = true;
                    break;
                }
            }
            if (count($this->original) < 1 || (!$pending && $this->found)) {
                $this->original = $this->data;
                $this->_openSealedOriginal();
            }
        } catch (\Exception $e) {
            $str = sprintf(
                '%s: %s: %s, %s: %s',
                _('Load failed'),
                _('Key'),
                $key,
                _('Error'),
                $e->getMessage()
            );
            self::debug($str);
        }

        return $this;
    }
    /**
     * Loads many records of this class in a single query.
     *
     * The bulk counterpart of load(). It reuses the same buildQuery()/
     * getcolumns() pair, so a record hydrated here is indistinguishable from
     * one that load() produced -- same joins, same join filters, same
     * relationship objects hung off it -- rather than a thinner
     * SELECT * that would quietly differ once someone called a getter that
     * relies on a joined table.
     *
     * Called on a prototype instance, e.g.
     * `self::getClass('Image')->loadMany([1, 2, 3])`. Refs GH-707.
     *
     * @param array  $vals The values to load.
     * @param string $key  The field those values are for.
     *
     * @return array The loaded objects, keyed by their $key value. Values
     *               with no matching record are simply absent.
     */
    public function loadMany(array $vals, $key = 'id')
    {
        $objects = [];
        try {
            if (!is_string($key) || !$key) {
                throw new \Exception(_('Key field must be a string'));
            }
            $key = $this->key($key);
            if (!$this->_testFields($key)) {
                throw new \Exception(_('Invalid key being requested'));
            }
            $vals = array_values(
                array_unique(
                    array_filter(
                        $vals,
                        function ($val) {
                            return null !== $val && '' !== $val;
                        }
                    )
                )
            );
            if (count($vals ?: []) < 1) {
                return $objects;
            }
            $join = $whereArrayAnd = [];
            $c = null;
            $this->buildQuery($join, $whereArrayAnd, $c);
            $join = implode((array) array_filter((array) $join));
            $fields = [];
            $this->getcolumns($fields);
            $realKey = $this->databaseFields[$key];
            $holders = [];
            $queryArray = [];
            foreach ($vals as $index => &$val) {
                $holder = sprintf(':loadmany%d', $index);
                $holders[] = $holder;
                $queryArray[$holder] = $val;
                unset($val);
            }
            $query = sprintf(
                $this->loadManyQueryTemplate,
                implode(',', $fields),
                $this->databaseTable,
                $join,
                $realKey,
                implode(',', $holders),
                (
                    count($whereArrayAnd ?: []) ?
                    sprintf(
                        ' AND %s',
                        implode(' AND ', $whereArrayAnd)
                    ) :
                    ''
                )
            );
            self::$DB->query($query, [], $queryArray);
            $rows = self::$DB
                ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')
                ->get();
            // Same as load()'s, after the fetch for the same reason: a
            // rejected bulk read returns an EMPTY set, and the caller reads
            // that as "none of those ids exist" rather than "the question
            // was not asked".
            if (self::$DB->error) {
                self::logFault(
                    sprintf(
                        '%s: %s: %s, %s: %s, %s: %s, %s: %d, %s: %s',
                        _('Database bulk load failed'),
                        _('Class'),
                        self::shortName($this),
                        _('Table'),
                        $this->databaseTable,
                        _('Key'),
                        $key,
                        _('Requested'),
                        count($vals),
                        _('Error'),
                        self::$DB->error
                    )
                );
                throw new \Exception((string) self::$DB->error);
            }
            // class-name consumer: fed straight back to getClass(), which
            // resolves a namespaced name and a global one alike.
            $classname = get_class($this);
            foreach ((array) $rows as &$row) {
                if (!isset($row[$realKey])) {
                    unset($row);
                    continue;
                }
                $id = $row[$realKey];
                // A one-to-many join repeats the base row. load() keeps the
                // first row it is handed and ignores the rest, so match it.
                if (!isset($objects[$id])) {
                    $objects[$id] = self::getClass($classname)->setQuery($row);
                }
                unset($row);
            }
        } catch (\Exception $e) {
            $str = sprintf(
                '%s: %s: %s, %s: %s',
                _('Bulk load failed'),
                _('Key'),
                $key,
                _('Error'),
                $e->getMessage()
            );
            self::debug($str);
        }

        return $objects;
    }
    /**
     * Gets the columns.
     *
     * @param array $fields The fields to get.
     *
     * @return void
     */
    public function getcolumns(&$fields)
    {
        /**
         * Lambda to get the fields to use.
         *
         * @param string $k      The key (for class relations).
         * @param string $column The column name.
         */
        $getFields = function (&$column, $k) use (&$fields, &$table) {
            $column = trim($column);
            $fields[] = sprintf('`%s`.*', $table);
            unset($column, $k);
        };
        $table = $this->databaseTable;
        if (count($this->databaseFields ?: []) > 0) {
            array_walk($this->databaseFields, $getFields);
        }
        foreach ((array)$this->databaseFieldClassRelationships as $class => &$arr) {
            self::getClass($class)->getcolumns($fields);
            unset($arr);
        }
        $fields = array_unique($fields);
    }
    /**
     * Removes the item from the database.
     *
     * @param string $key the key to remove
     *
     * @throws Exception
     *
     * @return bool|object false when the delete failed, $this otherwise
     */
    public function destroy($key = 'id')
    {
        // ADR 0021 Decision 7: a delete writes a header carrying
        // subjectType/subjectID/subjectLabel and NO auditChange rows. The
        // header is the only record a delete leaves, so without this it says
        // that somebody exercised host.delete and not which host -- and the
        // row is gone, so nothing can recover it afterward. Identified here,
        // before either path below deletes the row, while the label is in
        // hand; it reads the same two fields the history line in
        // _logDestroyed() does, so the two cannot disagree. A delete that is
        // then refused or fails keeps the subject, and Audit revises the
        // header's outcome at the response.
        if (!$this->_isLogTable()) {
            Audit::identify(
                strtolower(self::shortName($this)),
                (int)$this->get('id'),
                (string)$this->get('name')
            );
        }
        // #3158: a deletable type deletes by id through Route::deletemass(),
        // the one path that runs the delete guards, the cascade map and
        // DELETEMASS_API. Any other key keeps the direct DELETE below.
        $short = strtolower(self::shortName($this));
        $funnelKey = $key ?: 'id';
        if ('id' === $this->key($funnelKey)
            && self::destroysThroughDeleteMass($short)
        ) {
            return $this->_destroyThroughDeleteMass($short);
        }
        // #4440: removing a certificate grant needs its own right. Before
        // the try, so the refusal reaches the caller.
        $keyName = $key ?: 'id';
        $certificateGrants = isset($this->databaseFields[$keyName])
            ? CertificateGrants::beforeDelete(
                $this->databaseTable,
                [$this->get($keyName)],
                $this->databaseFields[$keyName]
            )
            : [];
        // Set when this call holds the last-administrator guard lock.
        $adminLocked = false;
        try {
            if (empty($key)) {
                $key = 'id';
            }
            $key = $this->key($key);
            if (!$key) {
                throw new \Exception(_('No key being requested'));
            }
            $test = $this->_testFields($key);
            if (!$test) {
                throw new \Exception(_('Invalid key being destroyed'));
            }
            $val = $this->get($key);
            if (!is_numeric($val) && !$val) {
                throw new \Exception(
                    sprintf(
                        '%s: %s',
                        _('Operation field not set'),
                        $key
                    )
                );
            }
            // Lockout guard for the other delete path. Route::deletemass()
            // covers the API and assocSetter()'s cascade; this covers a
            // model destroyed directly. Both build their own DELETE, so
            // neither can rely on the other. Only the by-id form is
            // guarded: destroying by some other key is a bulk operation
            // that goes through deletemass() in practice, and resolving
            // arbitrary keys to ids here would cost a query on every
            // destroy() in the system.
            if ('id' === $key) {
                // #3346: the guard and the DELETE below run under the same
                // named lock as Route::deletemass(), released in the
                // finally.
                if (in_array($short, Authorization::ADMIN_GUARD_CLASSES, true)) {
                    Authorization::lockAdminGuard();
                    $adminLocked = true;
                }
                // Short name: the callee switches on 'user'/'role'/
                // 'usergroup' with a `default: return;`, so a namespaced
                // FQCN here would silently skip the lockout guard.
                Authorization::assertAdminRemainsAfterDelete(
                    strtolower(self::shortName($this)),
                    [$val]
                );
            }
            $column = $this->databaseFields[$key];
            $eColumn = sprintf(
                '`%s`.`%s`',
                $this->databaseTable,
                $column
            );
            $paramKey = sprintf(':%s', $column);
            $query = sprintf(
                $this->destroyQueryTemplate,
                $this->databaseTable,
                $eColumn,
                $paramKey,
                ''
            );
            $queryArray = array_combine(
                (array) $paramKey,
                (array) $val
            );
            // #3216: who could see the object, decided while it exists.
            $eventKey = EntityEvents::keyOf($this);
            $eventAudience = null === $eventKey
                ? []
                : EntityEvents::audienceBefore(
                    $eventKey,
                    [(int)$this->get('id')]
                );
            self::$DB->query($query, [], $queryArray);
            // Same reason as save()'s, above: a rejected DELETE is swallowed
            // by PDODB, so destroy() reported success for a row still there.
            // A DELETE matching nothing is not an error and does not land
            // here -- only a statement the server actually rejected does.
            //
            // ADR 0031 made one kind of rejection routine: a delete the
            // database refuses because something still refers to the record.
            // That is not a fault to be read out of a log by whoever wrote
            // the schema, it is an answer for the person who pressed the
            // button -- so it is translated here, where the class being
            // deleted is known and can name itself in the sentence. Anything
            // else keeps the raw text, which is worse to read and never
            // wrong.
            if (self::$DB->error) {
                $explained = ConstraintViolation::explain(
                    (string) self::$DB->error,
                    ConstraintViolation::label($this->databaseTable)
                );
                throw new \Exception(
                    $explained ?? (string) self::$DB->error
                );
            }
            // #3216: read before any other query replaces the count, so a
            // DELETE that removed nothing announces nothing.
            $removed = (int) self::$DB->affectedRows();
            $this->_logDestroyed();
            if ($removed > 0) {
                CertificateGrants::record($certificateGrants);
            }
            // #3216: the row is gone. Best effort: it never throws.
            if (null !== $eventKey && $removed > 0) {
                EntityEvents::deleted(
                    $eventKey,
                    [(int)$this->get('id')],
                    $eventAudience
                );
            }
        } catch (\Exception $e) {
            $this->_logDestroyFailed($e->getMessage());

            return false;
        } finally {
            if ($adminLocked) {
                Authorization::unlockAdminGuard();
            }
        }

        return $this;
    }
    /**
     * The classes whose destroy() by id goes through Route::deletemass()
     * (#3158). Host, printer and the iPXE menu item override destroy() to
     * do the same.
     *
     * @var string[]
     */
    const DESTROY_THROUGH_DELETEMASS = [
        'bundle',
        'certificate',
        'group',
        'hardwaremanufacturer',
        'hardwaremodel',
        'image',
        'module',
        'regprofile',
        'role',
        'site',
        'snapin',
        'software',
        'storagegroup',
        'storagenode',
        'syncpath',
        'user',
        'usergroup'
    ];
    /**
     * Whether destroy() by id deletes this class through Route::deletemass()
     * (#3158): a core class in DESTROY_THROUGH_DELETEMASS, or a plugin class
     * that Recently Deleted keeps (RecyclePolicy::registry()).
     *
     * A plugin reads it to leave the cleanup of its rows to its
     * DELETEMASS_API listener. That listener then runs inside the delete,
     * so Recently Deleted copies the rows before they go. A core without
     * this method deletes a plugin row directly, and the plugin keeps its
     * own cleanup.
     *
     * @param string $short The lowercased class name.
     *
     * @return bool
     */
    public static function destroysThroughDeleteMass($short)
    {
        $short = strtolower((string)$short);
        if (in_array($short, self::DESTROY_THROUGH_DELETEMASS, true)) {
            return true;
        }
        // Only a plugin class reads the registry: a core class not in the
        // list above keeps the direct DELETE without the cost of a lookup.
        if (!isset(\Initiator::pluginShortMap()[$short])) {
            return false;
        }
        $entry = RecyclePolicy::registry()[$short] ?? null;
        return null !== $entry && '' !== $entry['plugin'];
    }
    /**
     * Deletes this object through Route::deletemass(), at depth 0 when the
     * caller is not itself in a delete.
     *
     * deletemass() deletes the row, its cascade and its plugin rows, and
     * sends the webhook event. A refusal (a guard, a foreign key) throws
     * with its status and sentence, as a guard in destroy() always did. A
     * fault in the database answers false, as the direct DELETE did.
     *
     * @param string $short The lowercased class name.
     *
     * @throws \InvalidArgumentException When the delete is refused.
     *
     * @return bool|object false when the delete failed, $this otherwise
     */
    private function _destroyThroughDeleteMass($short)
    {
        $id = (int)$this->get('id');
        if ($id < 1) {
            $this->_logDestroyFailed(_('Operation field not set') . ': id');
            return false;
        }
        try {
            // asValue(): a failure throws here rather than ending the
            // request, so this method decides what the caller gets.
            Route::asValue(static function () use ($short, $id) {
                Route::deletemass($short, ['id' => [$id]]);
            });
        } catch (\Exception $e) {
            // The body deletemass() would have answered. A server fault
            // carries a `server.*` code (Problem::internalBody()).
            $body = json_decode($e->getMessage(), true);
            $text = is_array($body) && is_string($body['error'] ?? null)
                ? $body['error']
                : $e->getMessage();
            $this->_logDestroyFailed($text);
            if (is_array($body)
                && 0 === strpos((string)($body['code'] ?? ''), 'server.')
            ) {
                return false;
            }
            // A refusal of the request, with the status deletemass() would
            // have answered: the class the guards and the page handlers
            // already treat as a client error.
            throw new \InvalidArgumentException($text, (int)$e->getCode(), $e);
        }
        $this->_logDestroyed();

        return $this;
    }
    /**
     * Writes the History row and the audit subject of a delete that landed.
     *
     * @return void
     */
    private function _logDestroyed()
    {
        if ($this->_isLogTable()) {
            return;
        }
        $msg = $this->_historyText('has been successfully destroyed');
        // ADR 0020 phase 3: the frame beside the prose. The subject is this
        // object -- its class, its id and its name -- and it is read here
        // rather than at the writer because this is where all three are in
        // hand. Same two fields the sentence above uses, so the row and its
        // prose cannot disagree.
        self::logHistory(
            $msg,
            [
                'type' => History::TYPE_DELETE,
                'subjectType' => strtolower(self::shortName($this)),
                'subjectID' => (int)$this->get('id'),
                'subjectLabel' => (string)$this->get('name')
            ]
        );
    }
    /**
     * Writes the History row and the fault log of a delete that failed.
     *
     * @param string $error What went wrong.
     *
     * @return void
     */
    private function _logDestroyFailed($error)
    {
        if (!$this->_isLogTable()) {
            $msg = $this->_historyText('has failed to destroy', $error);
            // ADR 0020 phase 3: the frame beside the prose, as in
            // _logDestroyed().
            self::logHistory(
                $msg,
                [
                    'type' => History::TYPE_DELETE_FAILED,
                    'subjectType' => strtolower(self::shortName($this)),
                    'subjectID' => (int)$this->get('id'),
                    'subjectLabel' => (string)$this->get('name')
                ]
            );
        }
        $msg = sprintf(
            '%s: %s: %s, %s: %s, %s: %s, %s: %s',
            _('Destroy failed'),
            _('Class'),
            self::shortName($this),
            _('Table'),
            $this->databaseTable,
            _('ID'),
            $this->get('id'),
            _('Error'),
            $error
        );
        self::debug($msg);
        // Same sink as save()'s, for the same reason.
        self::logFault($msg);
    }
    /**
     * Get's the relevant common key if available.
     *
     * @param string|array $key the key to get commonized
     *
     * @return mixed
     */
    public function key(&$key)
    {
        $key = trim($key);
        if (array_key_exists($key, $this->databaseFieldsFlipped)) {
            $key = $this->databaseFieldsFlipped[$key];
        }

        return $key;
    }
    /**
     * Load the item field.
     *
     * @param string $key the key to load
     *
     * @throws Exception
     *
     * @return object
     */
    protected function loadItem($key)
    {
        $key = $this->key($key);
        if (!$key) {
            throw new \Exception(_('No key being requested'));
        }
        $test = $this->_testFields($key);
        if (!$test) {
            return $this;
        }
        $methodCall = sprintf('load%s', ucfirst($key));
        if (method_exists($this, $methodCall)) {
            $this->{$methodCall}();
            // A loadX() method caches what it fetched via set(), which
            // marks $key dirty as an unavoidable side effect. That's a
            // cache-fill, not a caller-driven change, so retract the mark
            // immediately -- isDirty() should only ever report true for a
            // key a caller actually meant to write.
            unset($this->dirty[$key]);
            // What the object held when it first read this association. Only
            // for a row that exists: a new object has no links yet, and what
            // its loader answers for an id of 0 is not a membership. See
            // assocSetter(), which writes the difference from this and not
            // the whole list.
            if ($this->found
                && !isset($this->databaseFields[$key])
                && !array_key_exists($key, $this->assocBaseline)
            ) {
                $this->assocBaseline[$key] = (array)($this->data[$key] ?? []);
            }
        }
        unset($methodCall);

        return $this;
    }
    /**
     * Loads the related host ids into the 'hosts' field.
     *
     * Shared by entity classes (image, group, printer, snapin, ...) whose
     * loadHosts() differs only by the route queried, the filter applied and
     * the id field plucked.
     *
     * @param string $route the route to query
     * @param array  $find  the filter to apply
     * @param string $field the id field to pluck
     *
     * @return void
     */
    protected function _loadHostIds($route, array $find, $field = 'id')
    {
        $this->set('hosts', (array)Route::getIds($route, $find, $field));
    }
    /**
     * Sets the given storage group as the primary one for an entity.
     *
     * Creates the storagegroup association if missing, clears the primary
     * flag on all of the entity's associations, then marks the chosen group
     * primary. Shared by image/snapin, whose association schema differs only
     * by the entity id field, the route and the association class.
     *
     * @param int    $groupID    the storage group id to set as primary
     * @param int    $entityID   the owning entity id
     * @param string $field      the entity id field (e.g. 'imageID')
     * @param string $assocRoute the association route to query
     * @param string $assocClass the association class name
     *
     * @return bool whether every row was written
     */
    protected static function _setPrimaryGroup(
        $groupID,
        $entityID,
        $field,
        $assocRoute,
        $assocClass
    ) {
        $find = [
            'storagegroupID' => $groupID,
            $field => $entityID
        ];
        $exists = Route::getIds(
            $assocRoute,
            $find,
            'storagegroupID'
        );
        $made = true;
        if (count($exists) < 1) {
            $made = (bool)self::getClass($assocClass)
                ->set($field, $entityID)
                ->set('storagegroupID', $groupID)
                ->save();
        }
        $manager = $assocClass . 'Manager';
        // Unset all current groups to non-primary
        $cleared = self::getClass($manager)->update(
            [$field => $entityID],
            '',
            ['primary' => 0]
        );
        // Set the passed group as primary
        $marked = self::getClass($manager)->update(
            [
                $field => $entityID,
                'storagegroupID' => $groupID
            ],
            '',
            ['primary' => 1]
        );

        return $made && $cleared && $marked;
    }
    /**
     * Is a storage group the primary one of an image or a snapin?
     *
     * With no primary flag on any association row, the primary group is the
     * lowest associated group, else the lowest group, as ImageSource reads
     * it. The main server then sets the flag. A storage node only reads the
     * database (NodeReadSchema), so it gives the answer and writes nothing.
     *
     * @param int    $groupID    the storage group id to check
     * @param int    $entityID   the owning entity id
     * @param string $field      the entity id field (e.g. 'imageID')
     * @param string $assocRoute the association route to query
     * @param string $assocClass the association class name
     *
     * @return bool
     */
    protected static function _isPrimaryGroup(
        $groupID,
        $entityID,
        $field,
        $assocRoute,
        $assocClass
    ) {
        $primary = Route::getIds(
            $assocRoute,
            [$field => $entityID, 'primary' => 1],
            'storagegroupID'
        );
        if (count($primary) < 1) {
            $groupids = Route::getIds(
                $assocRoute,
                [$field => $entityID],
                'storagegroupID'
            );
            if (count($groupids) < 1) {
                $groupids = Route::getIds('storagegroup', false);
            }
            $primary = [self::minId($groupids)];
            if ($primary[0] > 0 && !NodeWrites::active()) {
                self::_setPrimaryGroup(
                    $primary[0],
                    $entityID,
                    $field,
                    $assocRoute,
                    $assocClass
                );
            }
        }

        // Two flagged rows: only the lowest counts, as in ImageSource and
        // Snapin::primarySnapinIDs().
        return (int)$groupID > 0
            && (int)$groupID === (int)self::minId($primary);
    }
    /**
     * The storage groups this image or snapin is really in.
     *
     * The 'storagegroups' list of an item with no association row holds the
     * lowest group, so that a reader always has a group to use. That group
     * is no membership. A caller that works out which groups to add needs
     * this list: compared with the other, the lowest group looks present
     * and is never written.
     *
     * @return array
     */
    public function ownStorageGroups()
    {
        $groups = (array)$this->get('storagegroups');
        if ($this->isDirty('storagegroups')) {
            return $groups;
        }
        return $this->assocBaseline['storagegroups'] ?? $groups;
    }
    /**
     * Holds the storage groups read for an image or a snapin.
     *
     * With no association row the list is the lowest group, for the readers,
     * and the baseline is empty, for assocSetter(). A second read replaces
     * the list, so it replaces the baseline too.
     *
     * @param array $groups the associated group ids
     *
     * @return void
     */
    protected function _holdStorageGroups(array $groups)
    {
        unset($this->assocBaseline['storagegroups']);
        if (count($groups) < 1) {
            $groups = [self::minId(Route::getIds('storagegroup', false))];
            $this->assocBaseline['storagegroups'] = [];
        }
        $this->set('storagegroups', $groups);
    }
    /**
     * Adds storage groups to an image or a snapin.
     *
     * The first groups of an item start an empty list, so the group that
     * _holdStorageGroups() filled in is not saved with them.
     *
     * @param array $addArray the group ids to add
     *
     * @return object
     */
    protected function _addStorageGroups(array $addArray)
    {
        if (count(array_filter($addArray)) > 0
            && [] === $this->ownStorageGroups()
        ) {
            $this->set('storagegroups', []);
        }
        return $this->addRemItem('storagegroups', $addArray, 'merge');
    }
    /**
     * Removes storage groups from an image or a snapin.
     *
     * An item in no group has none to remove. Its list is the group that
     * _holdStorageGroups() filled in, and an edit of that list would save it.
     *
     * @param array $removeArray the group ids to remove
     *
     * @return object
     */
    protected function _removeStorageGroups(array $removeArray)
    {
        if ([] === $this->ownStorageGroups()) {
            return $this;
        }
        return $this->addRemItem('storagegroups', $removeArray, 'diff');
    }
    /**
     * Adds or removes items from key field.
     *
     * Example:
     * Remove:
     * $this->addRemItem('hosts', $some_var_data, 'diff')
     * Add:
     * $this->addRemItem('hosts', $some_var_data, 'merge')
     *
     * @param string $key        the key to add/remove from
     * @param mixed  $array      the data to add/remove from
     * @param string $array_type the array type to use
     *
     * @throws Exception
     *
     * @return object
     */
    protected function addRemItem($key, $array, $array_type)
    {
        $key = $this->key($key);
        if (!$key) {
            throw new \Exception(_('No key being requested'));
        }
        $test = $this->_testFields($key);
        if (!$test) {
            throw new \Exception(_('Invalid key being requested'));
        }
        if (!in_array($array_type, ['merge', 'diff'])) {
            throw new \Exception(
                _('Invalid type, merge to add, diff to remove')
            );
        }
        $array = array_filter($array);
        if (count($array) < 1) {
            return $this;
        }
        switch ($array_type) {
            case 'merge':
                foreach ((array)$array as &$a) {
                    $this->add($key, $a);
                    unset($a);
                }
                break;
            case 'diff':
                foreach ((array)$array as &$a) {
                    $this->remove($key, $a);
                    unset($a);
                }
        }
        return $this;
    }
    /**
     * Tests whether the object came from a database row.
     *
     * True only after a load() that found a row. isValid() cannot tell a
     * found row from a requested id: it checks the required fields and an
     * id of 1 or more, so a class with no required fields is valid for
     * every positive id. An in-memory object that was never loaded is valid
     * but not found.
     *
     * @return bool
     */
    public function wasFound()
    {
        return $this->found;
    }
    /**
     * Whether the edit page and the API may open the object.
     *
     * A model overrides this when a row that is not valid must open, so that
     * its settings can be filled in again.
     *
     * @return bool
     */
    public function canOpen(): bool
    {
        return (bool)$this->isValid();
    }
    /**
     * Tests if an object is valid.
     *
     * @throws Exception
     *
     * @return bool
     */
    public function isValid()
    {
        try {
            // The same opt-out save() honors (GH-1153): a key ending in "id"
            // that the model has declared is not a foreign key gets the
            // generic non-empty check, not the integer one. Without this an
            // OIDC provider whose clientId is "fog-web" is valid enough to
            // save and then invalid forever after, so its login button
            // silently never renders. Built here rather than read in the
            // loop because key() has to run over the declared names too.
            $notInt = [];
            foreach ($this->databaseFieldsNotInt as $strKey) {
                $notInt[$this->key($strKey)] = true;
            }

            foreach ($this->databaseFieldsRequired as &$key) {
                $key = $this->key($key);
                $val = $this->get($key);

                // If key ends with ID (case-insensitive), require integer >= 1
                if (strtolower(substr($key, -2)) === 'id'
                    && !isset($notInt[$key])
                ) {
                    if (filter_var($val, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                        throw new \Exception(_('Required database field is empty') . ": " . $key);
                    }
                    continue; // don't fall through to the generic empty-check
                }

                // Generic "required" check for non-ID fields:
                // treat null / empty string as missing, but allow 0 / "0"
                if ($val === null || (is_string($val) && trim($val) === '')) {
                    throw new \Exception(_('Required database field is empty') . ": " . $key);
                }
            }

            // Validate the model's own 'id' field
            if (filter_var($this->get('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                throw new \Exception(_('Invalid ID passed'));
            }

            if (array_key_exists('name', $this->databaseFields)) {
                $val = trim($this->get('name'));
            }

        } catch (\Exception $e) {
            $str = sprintf('%s: %s: %s', _('Failed'), _('Error'), $e->getMessage());
            self::debug($str);
            return false;
        }

        return true;
    }
    /**
     * Builds query strings as needed.
     *
     * @param array  $join          The join array.
     * @param array  $whereArrayAnd The where array.
     * @param array  $c             The join object.
     * @param bool   $not           Whether to compare using not operator.
     * @param string $compare       The comparator to use.
     *
     * @return array
     */
    public function buildQuery(
        &$join,
        &$whereArrayAnd,
        &$c,
        $not = false,
        $compare = '='
    ) {
        /**
         * Lambda function to build the join of a query.
         *
         * @param string $class  the class to work from
         * @param mixed  $fields the fields to work off
         */
        $joinInfo = function (
            &$fields,
            $class
        ) use (
            &$join,
            &$whereArrayAnd,
            &$c,
            $not,
            $compare
        ) {
            $className = strtolower($class);
            $c = self::getClass($class);
            if (!array_key_exists($className, $join)) {
                // The relationship's optional 4th element is a filter on the
                // joined (optional) table. It must live in the JOIN ON clause,
                // not in WHERE: a WHERE condition on the right-hand table of a
                // LEFT JOIN silently degrades it to an INNER JOIN, dropping the
                // base row entirely when there is no matching joined row (e.g.
                // a host with no primary MAC would fail to load at all).
                $onExtra = '';
                if (isset($fields[3]) && $fields[3]) {
                    foreach ((array) $fields[3] as $filterField => $filterValue) {
                        if (is_array($filterValue)) {
                            $onExtra .= sprintf(
                                " AND `%s`.`%s` IN ('%s')",
                                $c->databaseTable,
                                $c->databaseFields[$filterField],
                                implode("','", $filterValue)
                            );
                        } else {
                            $onExtra .= sprintf(
                                " AND `%s`.`%s` = '%s'",
                                $c->databaseTable,
                                $c->databaseFields[$filterField],
                                $filterValue
                            );
                        }
                    }
                }
                $join[$className] = sprintf(
                    ' LEFT OUTER JOIN `%s` ON `%s`.`%s`=`%s`.`%s`%s ',
                    $c->databaseTable,
                    $c->databaseTable,
                    $c->databaseFields[$fields[0]],
                    $this->databaseTable,
                    $this->databaseFields[$fields[1]],
                    $onExtra
                );
            }
            $c->buildQuery($join, $whereArrayAnd, $c, $not, $compare);
            unset($class, $fields, $c);
        };
        // Short name: this is a join-table key, compared against keys the
        // relationship map supplies as bare lowercase class names.
        $className = strtolower(self::shortName($this));
        if (!array_key_exists($className, $join)) {
            $join[$className] = false;
        }
        if (count($this->databaseFieldClassRelationships ?: []) > 0) {
            foreach ($this->databaseFieldClassRelationships as $key => &$val) {
                $joinInfo($val, $key);
                unset($val);
            }
        }
        return [implode((array) $join), $whereArrayAnd];
    }
    /**
     * Set's the queries data into the object as/where needed.
     *
     * @param array $queryData The data to work from.
     *
     * @return object
     */
    public function setQuery(&$queryData)
    {
        $classData = array_intersect_key(
            (array) $queryData,
            (array) $this->databaseFieldsFlipped
        );
        if (count($classData ?: []) < 1) {
            $classData = array_intersect_key(
                (array) $queryData,
                (array)$this->databaseFields
            );
        } else {
            foreach ($this->databaseFieldsFlipped as $db_key => &$obj_key) {
                self::arrayChangeKey($classData, $db_key, $obj_key);
                unset($db_key, $obj_key);
            }
        }
        $this->data = self::fastmerge(
            (array) $this->data,
            (array) $classData
        );
        foreach ($this->databaseFieldClassRelationships as $class => &$fields) {
            $class = self::getClass($class);
            $this->set(
                $fields[2],
                $class->setQuery($queryData)
            );
            unset($class, $fields);
        }
        unset($queryData);

        return $this;
    }
    /**
     * Get an objects manager class.
     *
     * @return object
     */
    public function getManager()
    {
        // shortName() is deliberate: FOG\Items\Host's manager is
        // FOG\Managers\HostManager, a different bucket, so the name has to
        // be rebuilt from the bare one rather than derived from __NAMESPACE__.
        // qualify() then puts it back in its own namespace, which is what
        // stops this depending on the compatibility alias.
        $man = self::qualify(self::shortName($this).'Manager');
        return new $man;
    }
    /**
     * Will a save change one of these id fields, or make a new row?
     *
     * Compared by value: set() marks a field dirty even when a client sends
     * back the value it read.
     *
     * @param array $fields the id fields to compare
     *
     * @return bool
     */
    protected function differsFromStored(array $fields)
    {
        $id = (int)$this->get('id');
        $stored = $id > 0 ? self::getClass(self::shortName($this), $id) : null;
        if (null === $stored || !$stored->isValid()) {
            return true;
        }
        foreach ($fields as $field) {
            if ((int)$this->get($field) !== (int)$stored->get($field)) {
                return true;
            }
        }
        return false;
    }
    /**
     * The links the next assocSetter() of this association will add.
     *
     * For a check that must refuse before save() writes the row.
     *
     * @param string $assocItem    the association, as for assocSetter()
     * @param string $alterItem    the other end, as for assocSetter()
     * @param bool   $implicitCall as for assocSetter()
     *
     * @return array the other end's ids; empty when the caller changed nothing
     */
    protected function assocAdded($assocItem, $alterItem = '', $implicitCall = false)
    {
        return $this->_assocChange($assocItem, $alterItem, $implicitCall)[0];
    }
    /**
     * The ids assocSetter() would unlink, for a check before the save.
     *
     * @param string $assocItem    as for assocSetter()
     * @param string $alterItem    as for assocSetter()
     * @param bool   $implicitCall as for assocSetter()
     *
     * @return array
     */
    protected function assocDropped($assocItem, $alterItem = '', $implicitCall = false)
    {
        return $this->_assocChange($assocItem, $alterItem, $implicitCall)[1];
    }
    /**
     * What assocSetter() would do now.
     *
     * @param string $assocItem    as for assocSetter()
     * @param string $alterItem    as for assocSetter()
     * @param bool   $implicitCall as for assocSetter()
     *
     * @return array the ids to link, and the ids to unlink
     */
    private function _assocChange($assocItem, $alterItem, $implicitCall)
    {
        $alterItem = strtolower($alterItem ?: $assocItem);
        $plural = "{$alterItem}s";
        if (!$this->isDirty($plural)) {
            return [[], []];
        }
        $id = (int)$this->get('id');
        $cur = $id < 1 ? [] : Route::getIds(
            $implicitCall ? $assocItem : "{$assocItem}Association",
            [strtolower(self::shortName($this)) . 'ID' => $id],
            "{$alterItem}ID"
        );
        $items = self::positiveIntIds($this->get($plural));

        return [
            $this->_assocToAdd($plural, $items, $cur),
            $this->_assocToRemove($plural, $items, $cur)
        ];
    }
    /**
     * The ids to add to an association: what the caller added to the list as
     * first read, less what the table already holds. See assocSetter().
     *
     * @param string $plural the association's list key
     * @param array  $items  the list to store
     * @param mixed  $cur    the ids the table holds
     *
     * @return array
     */
    private function _assocToAdd($plural, $items, $cur)
    {
        return array_diff(
            array_key_exists($plural, $this->assocBaseline)
                ? array_diff($items, self::positiveIntIds($this->assocBaseline[$plural]))
                : (array)$items,
            (array)$cur
        );
    }
    /**
     * The ids to unlink: in the table and not in $items. With a list as
     * first read, only what this object dropped; see assocSetter().
     *
     * @param string $plural the association list
     * @param array  $items  the list this object holds, positive integers
     * @param array  $cur    the ids linked in the database now
     *
     * @return array
     */
    private function _assocToRemove($plural, $items, $cur)
    {
        return array_key_exists($plural, $this->assocBaseline)
            ? array_intersect(
                array_diff(self::positiveIntIds($this->assocBaseline[$plural]), $items),
                (array)$cur
            )
            : array_diff((array)$cur, (array)$items);
    }
    /**
     * Sets values for associative fields.
     *
     * @param string $assocItem    the assoc item to work from/with
     * @param string $alterItem    the alternate item to work with
     * @param bool   $implicitCall call class implicitly instead of appending
     *                             with association
     *
     * @return object
     */
    public function assocSetter($assocItem, $alterItem = '', $implicitCall = false)
    {
        // Lower our item.
        $alterItem = strtolower($alterItem ?: $assocItem);
        // Getter is pluralized.
        $plural = "{$alterItem}s";
        // Class to call, if implicit leave off association.
        $classCall = ($implicitCall ? $assocItem : "{$assocItem}Association");
        // Main object and string setters.
        // Short name: $objstr below becomes a database column name.
        $obj = strtolower(self::shortName($this));
        $objstr = "{$obj}ID";
        $assocstr = "{$alterItem}ID";

        // Don't work on an association the caller didn't actually touch.
        // isDirty(), not isPopulated(): isPopulated() is also true when a
        // key was merely lazy-loaded for reading (e.g. reported in a
        // status response), which would otherwise make this run a full
        // DB diff -- for a no-op result -- on every save() that happens
        // to read this association first. isDirty() only reports true
        // for a real caller-driven write, so an untouched association
        // costs nothing here, not even the Route::getIds() lookup below.
        if (!$this->isDirty($plural)) {
            return $this;
        }

        // Get the current items, normalized to positive integer ids.
        //
        // Every relation routed through here diffs on a "{$alterItem}ID"
        // column, so a non-positive or non-numeric entry can only ever be
        // junk. Two shapes of junk reach this point: a wholly falsy get()
        // fallback (an empty string casts to [''], which subtracts nothing
        // from $cur and then inserts as id 0), and a 0 sitting inside an
        // otherwise valid list.
        //
        // Filtering here rather than at the caller is the point. The filter
        // used to live in Host::save() alone (8e31b5cf0), which left the
        // other 23 assocSetter() call sites unguarded -- and patching a
        // shared hole at one caller is what produced the snapin wipe this
        // supersedes (PR #906). A standing property of the writer cannot be
        // bypassed by a caller that does not know it needs to opt in.
        $items = self::positiveIntIds($this->get($plural));

        // Fetch current associations from the database.
        $cur = Route::getIds(
            $classCall,
            [$objstr => $this->get('id')],
            $assocstr
        );

        // What THIS object changed, not what the table looks like now. The
        // list was read lazily and edited in memory, so any link another
        // writer added after that read is in $cur and not in $items: diffing
        // $cur against $items would delete it. With the list as first read
        // (assocBaseline) the caller's own work is $items against it: the links
        // it dropped, and the links it added. A link it dropped that is
        // already gone, or one it added that is already there, is left alone.
        // An object with no read of this list (new, or built from an array)
        // has no baseline and diffs the whole table as it always did.
        //
        // Determine items to remove (in $cur but not in $items).
        $rem = $this->_assocToRemove($plural, $items, $cur);
        if (count($rem ?: [])) {
            Route::deletemass(
                $classCall,
                [
                    $assocstr => $rem,
                    $objstr => $this->get('id')
                ]
            );
        }

        // Determine items to add (in $items but not in $cur).
        $diff = $this->_assocToAdd($plural, $items, $cur);
        // The list is now what the table holds for this object's own edits.
        $this->assocBaseline[$plural] = $items;
        if (!count($diff ?: [])) {
            return $this->_associationUpdated($classCall, $alterItem, [], $rem);
        }

        // Prepare for insertion.
        $insert_fields = [
            $objstr,
            $assocstr
        ];
        $insert_values = [];
        // No special case for module associations any more. This used to
        // append an explicit `state` of 1 to every module row, because
        // `moduleStatusByHost`.`msState` was a varchar(1) NOT NULL DEFAULT
        // '' -- an insert that omitted it wrote the empty string. Schema step
        // 409 makes the column tinyint(1) NOT NULL DEFAULT 1, so the database
        // supplies the same value and one generic insert covers every
        // association table.
        //
        // The default is load-bearing, not cosmetic: under ADR 0038 a state
        // of 0 is a host saying OFF, which beats every group grant. If the
        // DEFAULT is ever dropped or changed, this insert starts writing the
        // strongest statement in the system by accident. That pairing is
        // pinned in tests/assign-resolver.test.php, which inserts a row
        // omitting the column against the real DDL and reads it back.
        foreach ($diff as $id) {
            $insert_values[] = [
                $this->get('id'),
                $id
            ];
        }

        // Perform batch insertion if there are values to insert.
        if (count($insert_values ?: []) > 0) {
            self::getClass("{$classCall}manager")->insertBatch(
                $insert_fields,
                $insert_values
            );
        }

        return $this->_associationUpdated($classCall, $alterItem, $diff, $rem);
    }
    /**
     * Tells listeners which links assocSetter() just added and removed.
     *
     * Fires ASSOCIATION_UPDATED once per changed association, after the rows
     * are written. A plugin can then keep its own rule about a membership,
     * whichever page or route saved it. Example: the directorygroups plugin
     * lets a host sit in one OU group only, and writes that OU onto the host.
     *
     * This is the one place every Host::save() and Group::save() membership
     * change passes through. A REST create or edit of one association row
     * does not pass through it.
     *
     * @param string $classCall the association class, e.g. GroupAssociation
     * @param string $alterItem the other end, lower case, e.g. host
     * @param array  $added     the other end's ids now linked
     * @param array  $removed   the other end's ids now unlinked
     *
     * @return object
     */
    private function _associationUpdated($classCall, $alterItem, $added, $removed)
    {
        if (!count($added ?: []) && !count($removed ?: [])) {
            return $this;
        }
        $event = [
            'association' => $classCall,
            'owner' => $this,
            'item' => $alterItem,
            'added' => array_values(array_map('intval', (array)$added)),
            'removed' => array_values(array_map('intval', (array)$removed))
        ];
        $fire = static function () use ($event) {
            self::$HookManager->processEvent('ASSOCIATION_UPDATED', $event);
        };
        // Inside a transaction the rows can still be rolled back, so the
        // listeners hear of them after the COMMIT, or not at all (#3392).
        $held = PDODB::afterTransaction(
            static function ($committed) use ($fire) {
                if ($committed) {
                    $fire();
                }
            }
        );
        if (!$held) {
            $fire();
        }
        return $this;
    }
    /**
     * Gets items in list format.
     *
     * @param string $primary    What are we getting?
     * @param string $secondary  The secondary (what we're getting items from)?
     * @param array  $join       Any Joins needed?
     * @param string $where      Any special "Where" items?
     * @param array  $addColumns Any additional columns
     * @param string $qStr       Custom SQL String to use?
     * @param string $qFilterStr Custom SQL Filter String to use?
     * @param string $qTotalStr  Custom SQL Total string to use?
     * @param string $assocOrder Alias to ORDER BY when the grid sorts on the
     *                           association column, for a custom $qStr whose
     *                           association value does not sort the way it
     *                           reads (group's all/some/none tri-state).
     * @param array  $extra      Keys to add beside the DataTables ones.
     *
     * @return string
     */
    public function getItemsList(
        $primary,
        $secondary,
        $join = [],
        $where = '',
        $addColumns = [],
        $qStr = '',
        $qFilterStr = '',
        $qTotalStr = '',
        $assocOrder = '',
        array $extra = [],
        bool $hostAssets = false
    ) {
        header('Content-type: application/json');
        parse_str(
            file_get_contents('php://input'),
            $pass_vars
        );
        $priman = $primary . 'manager';
        $secman = $secondary . 'manager';

        $priman = self::getClass($priman);
        $privars = $priman->getColumns();

        if ($secondary) {
            $secman = self::getClass($secman);
            $secvars = $secman->getColumns();
        }

        $itemID = $privars['id'];
        // Short name: both of these become database column names.
        $itemassocID = strtolower(self::shortName($this)). 'ID';
        $secondID = strtolower(self::shortName($this)). 'Assoc';
        // $secvars only exists when a secondary is supplied; $secondRID is
        // likewise only consumed inside the secondary branches below, so keep
        // its computation guarded to avoid touching an undefined $secvars.
        $secondRID = '';
        if ($secondary) {
            // A site-grant table names its owner `grant<owner>ID`
            // (SiteRoleGrant's grantroleID, SiteUserGroupGrant's
            // grantusergroupID), to match Site's grantroles and
            // grantusergroups fields. Without this lookup the IF below fell
            // back to the grant row's own primary key, compared it with the
            // owner's id, and never marked a granted site (#2556).
            if (isset($secvars[$itemassocID])) {
                $secondRID = $secvars[$itemassocID];
            } elseif ('bundleitem' === strtolower((string)$secondary)) {
                // Seen from the item (a certificate's bundles, #4440), the
                // owner is the item column. The join names the type.
                $secondRID = $secvars['itemID'];
            } elseif (isset($secvars['grant' . $itemassocID])) {
                $secondRID = $secvars['grant' . $itemassocID];
            } else {
                $secondRID = $secvars['id'];
            }
        }

        if ($hostAssets && Authorization::can('host.view')) {
            $assetColumns = Host::assetGridColumns($pass_vars);
            if ($assetColumns !== []) {
                $join[] = Host::ASSET_JOINS;
                $addColumns = array_merge($addColumns, $assetColumns);
            }
        }

        $qStr = trim($qStr);
        $qFilterStr = trim($qFilterStr);
        $qTotalStr = trim($qTotalStr);

        if (empty($qStr)) {
            if ($secondary) {
                $sqlStr = "SELECT `%s`,"
                    . "IF(`" . $secondRID . "` = '"
                    . $this->get('id')
                    . "','associated','dissociated') AS `" . $secondID . "` "
                    . "FROM `%s`";
            } else {
                $sqlStr = "SELECT `%s` FROM `%s`";
            }
            foreach ($join as &$j) {
                $sqlStr .= ' ' . $j . ' ';
                unset($j);
            }
            $sqlStr .= ' %s %s %s';
        } else {
            $sqlStr = $qStr;
        }
        if (empty($qFilterStr)) {
            $sqlFilterStr = "SELECT COUNT(`%s`) "
                . "FROM `%s`";
            foreach ($join as &$j) {
                $sqlFilterStr .= ' ' . $j . ' ';
                unset($j);
            }
            $sqlFilterStr .= ' %s';
        } else {
            $sqlFilterStr = $qFilterStr;
        }
        if (empty($qTotalStr)) {
            $sqlTotalStr = "SELECT COUNT(`%s`) "
                . "FROM `%s`";
        } else {
            $sqlTotalStr = $qTotalStr;
        }

        // Secret fields never join the column set, so the association tabs
        // (host, user, storagenode, plugin classes) do not send them.
        $primarySecrets = Route::unfilterableFields($primary);
        foreach ($privars as $common => &$real) {
            if (in_array($common, $primarySecrets, true)) {
                unset($real);
                continue;
            }
            $columns[] = [
                'db' => $real,
                'dt' => $common
            ];
            switch ($common) {
                case 'id':
                    $idField = $real;
                    break;
                case 'name':
                    $columns[] = [
                        'db' => $real,
                        'dt' => 'mainLink',
                        'formatter' => function ($d, $row) use ($primary, $idField) {
                            if (!$d) {
                                return;
                            }
                            // Aisle 097: entity names are stored verbatim (Initiator
                            // only trims and strips NULs), and this string is emitted
                            // as JSON then injected as raw HTML by DataTables column 0
                            // in every association tab. entityLink() escapes, so that
                            // holds for every tab using the default association column
                            // set -- and it is now the single sink for the `Name -
                            // (id)` format, which the 'mainlink' formatter in
                            // route.class.php also goes through. It did not before:
                            // that one emitted `(id) - Name`, and the comment this
                            // replaces wrongly claimed the two already matched.
                            return self::entityLink($primary, $row[$idField], $d);
                        }
                    ];
                    break;
            }
            unset($real);
        }
        if ($secondary) {
            $assocColumn = [
                'do' => $secondID,
                'dt' => 'association'
            ];
            if ('' !== $assocOrder) {
                $assocColumn['order'] = $assocOrder;
            }
            $columns[] = $assocColumn;
        }
        foreach ((array)$addColumns as &$column) {
            $columns[] = $column;
            unset($column);
        }

        // Only the items the user may see (#3414), in the rows and in both
        // counts. complex() adds the last argument to the total as a WHERE,
        // so a caller's own total, which can hold a WHERE, does not get it.
        $visible = Route::visibleWhere($primary);
        if (null !== $visible) {
            $visible = '(' . $visible . ')';
            if ('' !== $qTotalStr) {
                $where = '' === (string)$where
                    ? $visible
                    : '(' . $where . ') AND ' . $visible;
                $visible = null;
            }
        }
        // $extra adds keys beside the DataTables ones, such as
        // recordsAssociated for an association tab's info-card count. It
        // never replaces a key complex() set.
        echo json_encode(
            FOGManagerController::complex(
                $pass_vars,
                $priman->getTable(),
                $itemID,
                $columns,
                $sqlStr,
                $sqlFilterStr,
                $sqlTotalStr,
                $where,
                $visible
            ) + $extra
        );
        exit;
    }
}
