<?php
/**
 * Task log class.
 *
 * PHP version 7.4+
 *
 * @category TaskLog
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Managers\TaskLogManager;
use FOG\Util\WimEdition;

/**
 * Task log class.
 *
 * @category TaskLog
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class TaskLog extends FOGController
{
    /**
     * The task log table.
     *
     * @var string
     */
    protected $databaseTable = 'taskLog';
    /**
     * The task log fields and common names.
     *
     * hostID/hostName/taskTypeName are a copy of who the report was about,
     * kept because the row outlives what it points at. taskLog reaches host
     * and task type through `tasks`; nothing deletes taskLog rows, but
     * Route::deletemass('host') cascades to `task` and taskLog is in no
     * cascade -- so deleting a host destroys its tasks and leaves the
     * reports with nothing to join to, losing the host name at the same
     * moment the host row that could supply it goes. Host name is the first
     * thing anyone searches a failure by, so schema 341 stores it here.
     *
     * imageName joined them under ADR 0022 decision 3, when imagingLog was
     * retired and this row became the whole record of an imaging run. It is
     * only set for an imaging task; every other task type leaves it empty,
     * and the dashboard chart counts rows where it is not.
     *
     * All four are written on every transition, not just on the FOS report
     * rows -- schema 341 backfilled only the report rows, which left
     * capture-versus-deploy absent from exactly the rows a per-event count
     * reads. See TaskingElement::taskLog().
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'id',
        'taskID' => 'taskID',
        'stateID' => 'taskStateID',
        'ip' => 'ip',
        'createdTime' => 'createTime',
        'createdBy' => 'createdBy',
        'type' => 'logType',
        'text' => 'logText',
        'hostID' => 'logHostID',
        'hostName' => 'logHostName',
        'taskTypeName' => 'logTaskTypeName',
        'imageName' => 'logImageName',
        'mac' => 'logMAC',
        // The type by id (schema 509, #2371). taskTypeName can be renamed;
        // the id is what the dashboard sorts a run into deploy/capture by.
        // Last, so the task log grid's existing column positions stay put.
        'taskTypeID' => 'logTaskTypeID',
        // The image by id (schema 514, #2402). imageName is the display
        // snapshot; the id is what finds a renamed image's runs.
        'imageID' => 'logImageID',
        // The storage group and node of an imaging run (schema 516). The
        // task row is deleted with its host, so the log keeps its own copy.
        'storagegroupID' => 'logStorageGroupID',
        'storagenodeID' => 'logStorageNodeID'
    ];
    /**
     * The grid list query, with the host joined in.
     *
     * The default template carries no join, so a grid can only ORDER BY the
     * listed table's own columns. That is fine for everything this class
     * shows except one thing: the group page's Task History tab groups its
     * rows by host, and RowGroup only groups correctly when the grouped
     * column is also the primary sort -- so the group order is whatever the
     * sort key is. Sorting on `logHostID` puts the hosts in id order, which
     * is the order they were created in and means nothing to a reader.
     *
     * `logHostName` cannot stand in for the join. It is a denormalized copy
     * taken at write time, so a host renamed midway through its history has
     * two different values against one id, and ordering on it would split
     * that host into two runs with the group header repeated. The joined
     * name is a function of the id alone, which is what grouping needs.
     *
     * LEFT OUTER so a row whose host has since been deleted is still listed
     * -- keeping those rows readable is why the name is denormalized at all.
     *
     * @var string
     */
    protected $sqlQueryStr = "SELECT `%s`
        FROM `%s`
        LEFT OUTER JOIN `hosts`
        ON `taskLog`.`logHostID` = `hosts`.`hostID`
        %s
        %s
        %s";
    /**
     * The sql filter string, carrying the same join as the query.
     *
     * @var string
     */
    protected $sqlFilterStr = "SELECT COUNT(`%s`)
        FROM `%s`
        LEFT OUTER JOIN `hosts`
        ON `taskLog`.`logHostID` = `hosts`.`hostID`
        %s";
    /**
     * The sql total string, carrying the same join as the query.
     *
     * @var string
     */
    protected $sqlTotalStr = "SELECT COUNT(`%s`)
        FROM `%s`
        LEFT OUTER JOIN `hosts`
        ON `taskLog`.`logHostID` = `hosts`.`hostID`";
    /**
     * A row recording a state transition, which is what every row was
     * before schema 338.
     *
     * @var string
     */
    const TYPE_STATE = 'state';
    /**
     * A row recording that something went wrong and the task stopped.
     *
     * @var string
     */
    const TYPE_ERROR = 'error';
    /**
     * A row recording that something went wrong and the task carried on.
     *
     * @var string
     */
    const TYPE_WARNING = 'warning';
    /**
     * Initializes the class to set the ip from the remote.
     *
     * Also types the row, because the column default cannot. Schema 338 gave
     * `logType` a DEFAULT of 'state', and a default only applies when the
     * column is left out of the INSERT -- which FOGController::save() never
     * does: it writes every declared field, so an unset one arrives as ''.
     * So TaskingElement::taskLog(), which has recorded task state changes
     * since long before this column existed and sets no type, started writing
     * untyped rows the moment the field was declared. Proven on a live
     * install 2026-08-19: one row with logType '' against 52 pre-existing
     * rows reading 'state', those 52 being rows the ALTER had backfilled.
     *
     * The consequence is silent: Task Management's log pane filters on
     * `logType IN ('state')`, so every state row written after the upgrade
     * would be missing from the one view built to show them.
     *
     * Guarded rather than assigned, so loading an existing row and saving it
     * cannot retype it as a state change.
     *
     * @param mixed $data the data to initialize with.
     *
     * @return void
     */
    public function __construct($data = '')
    {
        parent::__construct($data);
        $this->set('ip', self::$remoteaddr);
        if ('' === (string) $this->get('type')) {
            $this->set('type', self::TYPE_STATE);
        }
    }
    /**
     * Records one task state transition.
     *
     * The single definition of what a state row looks like. It used to live
     * inline in TaskingElement::taskLog(), which meant only the two callers
     * that go through a TaskingElement -- checkIn() and checkout() -- could
     * write one. Cancellation does not go through either, so a canceled task
     * left no row at all and the last thing the log said about it was
     * In-Progress, forever.
     *
     * The timestamp is the moment of the TRANSITION. taskLog() used to pass the
     * task's own createdTime, and `createdTime` maps to this row's `createTime`
     * -- one column, not two -- so every row a task ever wrote carried the
     * instant the task was created. In-Progress and Complete came out sharing a
     * timestamp to the second, which is what made the log unreadable: nothing
     * could be ordered, and repeated transitions looked like duplicates.
     *
     * hostName/taskTypeName/imageName are denormalized here for the reason
     * schema 341 gave: tasks are deleted routinely and this row outlives them.
     *
     * @param object $Task the task whose state just changed.
     * @param string $text a line for the row's text column, such as the
     *                     deploy policy's warning (#2429). '' leaves it unset.
     *
     * @param array|null $deployment Source and generation resolved at admission.
     * @return bool|object false if there is no task to record.
     */
    public static function recordState($Task, $text = '', ?array $deployment = null)
    {
        if (!$Task instanceof Task || !$Task->isValid()) {
            return false;
        }
        $Host = $Task->getHost();
        $hasHost = ($Host && $Host->isValid());
        // Only an imaging task has an image; every other type leaves this empty
        // and the dashboard chart counts rows where it is not.
        $imageName = '';
        $imageID = 0;
        // The storage group and node of an imaging run (schema 516). A task
        // gets its node at check-in, so its early rows (queued) carry none;
        // a reader takes the node from any row of the run.
        $storageGroupID = 0;
        $storageNodeID = 0;
        if ($Task->isImagingTask()) {
            $storageGroupID = (int)$Task->get('storagegroupID');
            $storageNodeID = (int)$Task->get('storagenodeID');
            $Image = WimEdition::shownImage($Task);
            // A multicast task made before the task carried its image has
            // taskImageID 0; its session knows the image (#2402). Such a run
            // used to log an empty image name, so the dashboard and the
            // Images Overview never saw it. It now records the session
            // image's name and id.
            if ((!($Image instanceof Image) || !$Image->isValid())
                && (int)$Task->get('multicastSessionID') > 0
            ) {
                // msImage is a longtext. Read it by the same digits-only rule
                // as schema step 514 and recordStates(): '05' is image 5, but
                // '2.0', '+2' or '1e0' is no id (is_numeric() would accept
                // them). One difference stays: the model load trims the
                // value (FOGBase::arrayChangeKey()), so a hand-edited ' 2' or
                // '2\n' is image 2 here and no id in the SQL paths.
                $msImage = (string)(new MulticastSession(
                    (int)$Task->get('multicastSessionID')
                ))->get('image');
                if (preg_match('/^0*[1-9][0-9]{0,8}\z/', $msImage)) {
                    $Image = new Image((int)$msImage);
                }
            }
            if ($Image && $Image->isValid()) {
                $imageName = $Image->get('name');
                $imageID = (int)$Image->get('id');
            }
        }

        $Row = new TaskLog();
        if ('' !== $text) {
            $Row->set('text', $text);
        }

        $saved = $Row
            ->set('taskID', $Task->get('id'))
            ->set('taskStateID', $Task->get('stateID'))
            ->set('createdTime', self::niceDate()->format('Y-m-d H:i:s'))
            // taskLog.createdBy is varchar(30); tasks.taskCreateBy is 200.
            // An uncut value fails the INSERT on a strict server.
            ->set('createdBy', substr((string)$Task->get('createdBy'), 0, 30))
            ->set('hostID', ($hasHost ? $Host->get('id') : 0))
            ->set('hostName', ($hasHost ? $Host->get('name') : ''))
            ->set('taskTypeName', $Task->getTaskTypeText())
            ->set('taskTypeID', (int)$Task->get('typeID'))
            ->set('imageName', $imageName)
            // save() writes a 0 as NULL here, so a row with no image has no id.
            ->set('imageID', $imageID)
            // save() writes a 0 as NULL for these two as well.
            ->set('storagegroupID', $storageGroupID)
            ->set('storagenodeID', $storageNodeID)
            // The MAC of a hostless task; '' for a task with a host.
            ->set('mac', (string)$Task->get('mac'))
            ->save();
        if (null === $deployment || !$saved) {
            return $saved;
        }
        // These are internal history fields. The model's field map is also
        // the pinned API and grid contract. Only the native handoff and
        // checkout in the task's transaction write the snapshot.
        self::$DB->query(
            'UPDATE `taskLog` SET `logDeploySource` = :source, `logDeployGeneration` = :generation WHERE `id` = :id',
            [],
            [
                ':source' => $deployment['source'],
                ':generation' => $deployment['generation'],
                ':id' => (int)$Row->get('id'),
            ]
        );
        return 1 === self::$DB->affectedRows() ? $saved : false;
    }

    /**
     * Read the last successful handoff for a task whose row is locked.
     *
     * @return array{source: string, generation: int}|null
     */
    public static function deploymentSource(int $taskID): ?array
    {
        $rows = self::$DB->query(
            'SELECT `logDeploySource`, `logDeployGeneration` FROM `taskLog`'
            . ' WHERE `taskID` = :task AND `taskStateID` = :state AND `logType` = :type'
            . ' AND `logDeploySource` IS NOT NULL AND `logDeployGeneration` IS NOT NULL'
            . ' ORDER BY `id` DESC LIMIT 1',
            [],
            [':task' => $taskID, ':state' => (int)self::getProgressState(), ':type' => self::TYPE_STATE]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!isset($rows[0]['logDeployGeneration'])) {
            return null;
        }
        return ['source' => (string)$rows[0]['logDeploySource'], 'generation' => (int)$rows[0]['logDeployGeneration']];
    }
    /**
     * Records a state transition for many tasks at once.
     *
     * recordState()'s bulk sibling, and it exists because the per-object shape
     * does not survive TaskManager::cancel(). That method cancels every active
     * task in a group in ONE statement; recording the result by rebuilding each
     * Task cost five queries apiece -- the reload, the host, the task type, the
     * image and the INSERT -- so a 300-host group turned a two-statement cancel
     * into ~1500 queries inside one request.
     *
     * Same row, same columns, one SELECT and one batched INSERT (insertBatch()
     * splits at 500 rows of its own accord, so a very large group costs a
     * handful rather than one -- still a constant, not a multiple of the
     * task count). The join is
     * the denormalization recordState() does by walking relationships: host
     * name, task type name and image name, copied onto the row because tasks
     * are deleted routinely and this row outlives them (schema 341's reasoning,
     * extended to the image).
     *
     * Reading `tasks` rather than trusting the ids is what makes this safe to
     * call after the update: the state written is whatever the row says NOW, so
     * a task whose state moved concurrently logs the truth rather than what the
     * caller assumed, and an id that no longer resolves returns no row at all
     * instead of one claiming a transition. That is the same guarantee
     * recordState()'s `$Task->isValid()` gate gives, expressed as a join.
     *
     * `hostID` comes from the `hosts` join, not from `tasks`.`taskHostID`, so a
     * task pointing at a deleted host records 0 exactly as recordState() does
     * rather than a dangling id.
     *
     * @param array $taskIDs ids of the tasks whose state just changed.
     *
     * @return int how many rows were written.
     */
    public static function recordStates($taskIDs)
    {
        $ids = [];
        foreach ((array)$taskIDs as $taskID) {
            $taskID = (int)$taskID;
            if ($taskID > 0) {
                $ids[$taskID] = $taskID;
            }
        }
        if (count($ids) < 1) {
            return 0;
        }
        // Interpolated rather than bound: every element has been through
        // (int) above, and a bound IN list needs a placeholder per element,
        // which is what sitescope.class.php does with its site ids for the
        // same reason.
        $rows = self::$DB->query(
            "SELECT `tasks`.`taskID` AS `taskID`, "
            . "`tasks`.`taskStateID` AS `stateID`, "
            . "`tasks`.`taskCreateBy` AS `createdBy`, "
            . "`tasks`.`taskMAC` AS `mac`, "
            . "`tasks`.`taskTypeID` AS `typeID`, "
            . "`hosts`.`hostID` AS `hostID`, "
            . "COALESCE(`hosts`.`hostName`, '') AS `hostName`, "
            . "COALESCE(`taskTypes`.`ttName`, '') AS `taskTypeName`, "
            . "COALESCE(`images`.`imageName`, `sessImages`.`imageName`, '') "
            . "AS `imageName`, "
            . "COALESCE(`images`.`imageID`, `sessImages`.`imageID`) "
            . "AS `imageID`, "
            . "`tasks`.`taskNFSGroupID` AS `storagegroupID`, "
            . "`tasks`.`taskNFSMemberID` AS `storagenodeID` "
            . "FROM `tasks` "
            . "LEFT OUTER JOIN `hosts` "
            . "ON `hosts`.`hostID` = `tasks`.`taskHostID` "
            . "LEFT OUTER JOIN `taskTypes` "
            . "ON `taskTypes`.`ttID` = `tasks`.`taskTypeID` "
            // As recordState(): the edition that the task applied (#3571).
            . "LEFT OUTER JOIN `images` "
            . "ON `images`.`imageID` = " . WimEdition::SHOWN_IMAGE_SQL . " "
            // A multicast task whose own image is gone or 0 takes its
            // session's image, as recordState() does (#2402).
            . "LEFT OUTER JOIN `multicastSessions` "
            . "ON `multicastSessions`.`msID` = `tasks`.`taskMulticastSessionID` "
            // msImage is a longtext holding the image id. It is read by the
            // same rule as schema step 514: digits only ('05' is image 5),
            // so '5abc', '' or a trailing newline match no image. The CASE
            // casts only a value that passed the test, so no row converts
            // a non-numeric string.
            . "LEFT OUTER JOIN `images` AS `sessImages` "
            . "ON `sessImages`.`imageID` = CASE "
            . "WHEN `multicastSessions`.`msImage` REGEXP '^0*[1-9][0-9]{0,8}$' "
            . "AND `multicastSessions`.`msImage` NOT REGEXP '[^0-9]' "
            . "THEN CAST(`multicastSessions`.`msImage` AS UNSIGNED) END "
            . "WHERE `tasks`.`taskID` IN (" . implode(',', $ids) . ")"
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!count((array)$rows ?: [])) {
            return 0;
        }
        // Which type ids count as imaging, asked of TaskType rather than
        // written down here or pushed into the SQL above. recordState() gates
        // the image name on isImagingTask(), and two definitions of "imaging"
        // that can drift is exactly the kind of thing that makes one row
        // disagree with another.
        $TaskType = new TaskType();
        $imagingTypes = self::fastmerge(
            (array)$TaskType->isDeploy(true),
            (array)$TaskType->isCapture(true)
        );
        // `ip` and `type` as well: recordState() gets both from TaskLog's
        // constructor, which a batched INSERT never runs, and a bulk-canceled
        // row must not be distinguishable from a singly-canceled one.
        $fields = [
            'taskID',
            'stateID',
            'ip',
            'createdTime',
            'createdBy',
            'type',
            'hostID',
            'hostName',
            'taskTypeName',
            'taskTypeID',
            'imageName',
            'imageID',
            'storagegroupID',
            'storagenodeID',
            'mac'
        ];
        $now = self::niceDate()->format('Y-m-d H:i:s');
        $values = [];
        foreach ((array)$rows as $row) {
            // Once per row: the image and the storage ids all hang on it.
            $isImaging = in_array((int)$row['typeID'], $imagingTypes);
            $values[] = [
                (int)$row['taskID'],
                (int)$row['stateID'],
                // Cast, because there is no remote address in a daemon.
                // filter_input(INPUT_SERVER, 'REMOTE_ADDR') is null under CLI,
                // `ip` is varchar(15) NOT NULL, and a null bound into a NOT
                // NULL column is error 1048 on a strict server -- which is
                // every server since GH-1245 stopped PDODB clearing sql_mode.
                // TaskManager::cancel() is reached from the multicast manager
                // and from TaskManager::reapUnrunnable(), both daemons.
                (string)self::$remoteaddr,
                $now,
                // varchar(30), as in recordState().
                substr((string)$row['createdBy'], 0, 30),
                self::TYPE_STATE,
                (int)$row['hostID'],
                (string)$row['hostName'],
                (string)$row['taskTypeName'],
                (int)$row['typeID'],
                ($isImaging ? (string)$row['imageName'] : ''),
                // NULL, not 0: a batch write does not go through save()'s
                // 0-to-NULL step.
                (
                    $isImaging
                    && (int)$row['imageID'] > 0
                    ? (int)$row['imageID']
                    : null
                ),
                // The storage group and node (schema 516), NULL for the
                // same reason. A task gets its node at check-in, so a
                // queued task has none.
                (
                    $isImaging
                    && (int)$row['storagegroupID'] > 0
                    ? (int)$row['storagegroupID']
                    : null
                ),
                (
                    $isImaging
                    && (int)$row['storagenodeID'] > 0
                    ? (int)$row['storagenodeID']
                    : null
                ),
                (string)$row['mac']
            ];
        }
        /*
         * Caught, because the cancel has already happened.
         *
         * insertBatch() THROWS where FOGController::save() returns false, and
         * the only caller sits inside Route::cancel()'s try -- so an
         * unhandled failure here would answer a caller whose tasks really were
         * canceled with an error, which is the same class of lie the rest of
         * this change exists to remove. recordState() cannot do this to its
         * caller and neither should this.
         *
         * Not silent: logFault() is where a failure on a path with nobody
         * signed in gets written, exactly as save()'s own catch does with it.
         */
        try {
            list($insertID, $affected) = (new TaskLogManager())
                ->insertBatch($fields, $values);
            unset($insertID);
        } catch (\Exception $e) {
            self::logFault(
                sprintf(
                    '%s: %s: %s',
                    _('Failed to record task state changes'),
                    _('Error'),
                    $e->getMessage()
                )
            );

            return 0;
        }

        return (int)$affected;
    }
    /**
     * Gets the task object.
     *
     * @return object
     */
    public function getTask()
    {
        return new Task($this->get('taskID'));
    }
    /**
     * Gets the task state.
     *
     * @return object
     */
    public function getTaskState()
    {
        return new TaskState($this->get('stateID'));
    }
    /**
     * Gets the tasks host.
     *
     * @return object
     */
    public function getHost()
    {
        return $this->getTask()->getHost();
    }
}
