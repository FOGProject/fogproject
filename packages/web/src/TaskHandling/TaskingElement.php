<?php
/**
 * The tasking element base class.
 *
 * PHP version 7.4+
 *
 * @category TaskingElement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\TaskHandling;

use FOG\Base\FOGBase;
use FOG\Db\PDODB;
use FOG\Items\MulticastSession;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskLog;
use FOG\Router\Route;
use FOG\Util\WimEdition;

/**
 * The tasking element base class.
 *
 * @category TaskingElement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
abstract class TaskingElement extends FOGBase
{
    /**
     * The task object.
     *
     * @var object
     */
    protected $Task;
    /**
     * The image object.
     *
     * @var object
     */
    protected $Image;
    /**
     * The storage group object
     *
     * @var object
     */
    protected $StorageGroup;
    /**
     * The storage node object
     *
     * @var object
     */
    protected $StorageNode;
    /**
     * The storage nodes array
     *
     * @var array
     */
    protected $StorageNodes;
    /**
     * The imaging task holder
     *
     * @var bool
     */
    protected $imagingTask;
    /**
     * Whether a caller whose task is gone also gets X-FOG-Task: none
     * (#3388). Each script in service/ that a computer checks in with, checks
     * out with or blames a node with sets it: the body is translated, and the
     * caller (FOS, or the FOG WinPE script) must tell a canceled task from a
     * reason to wait.
     * Gone means that the host is unknown or has no active task, that the
     * posted boot token finds no active task (#3576), or that the taskid the
     * caller posts is no active task of it. A locally staged WinPE and a WinPE
     * with a boot token post one: they must not check in a task they have no
     * tokens for. FOS posts one before it wipes a disk (#4443). A lookup with a
     * failed database read sends no header: the task can still be there, and FOS
     * stops on the header.
     *
     * @var bool
     */
    public static $signalNoTask = false;
    /**
     * Initializes the Tasking stuff
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
        $failedQueries = PDODB::$failedQueries;
        // Until the task is known to wait. The catch sends the header: a failed
        // read of the MACs ends the request inside the lookup, so a header
        // sent here would go out with it (#4563).
        $noTask = self::$signalNoTask;
        try {
            // Token first, then host. A posted boot token that finds an
            // active hostless task skips the host lookup and leaves
            // self::$Host an empty Host; with no token the host flow runs
            // exactly as it always has. A token that finds no active task
            // throws, and FOS gets the message.
            $this->Task = BootToken::resolve();
            if (null === $this->Task) {
                self::getHostItem(false);
                MaintenanceInventory::requireProof(self::$Host);
                $this->Task = self::$Host
                    ->get('task');
                // Only the host flow can come back without a task. A task
                // the token found is valid, and the empty Host it leaves has
                // no name or MAC to read.
                self::checkTasking(
                    $this->Task,
                    self::$Host->get('name'),
                    self::$Host->get('mac')
                );
            }
            if (self::$signalNoTask) {
                $this->Task = self::namedTask($this->Task);
                if (null === $this->Task) {
                    throw new \Exception(_('The task this machine started is no longer active.'));
                }
                $noTask = false;
            }
            $this->imagingTask = $this
                ->Task
                ->isImagingTask();
            $this->StorageGroup = $this->StorageNode = null;
            // A listener of this event overrides a HOST's node and group. A
            // hostless task has no host to hand it (forum 18086), and its
            // node and group were set when the task was issued.
            if (!$this->Task->isHostless()) {
                self::$HookManager->processEvent(
                    'HOST_NEW_SETTINGS',
                    [
                        'Host' => &self::$Host,
                        'StorageNode' => &$this->StorageNode,
                        'StorageGroup' => &$this->StorageGroup
                    ]
                );
            }
            if (!$this->StorageGroup
                || !$this->StorageGroup->isValid()
            ) {
                $this->StorageGroup = $this
                    ->Task
                    ->getStorageGroup();
            }
            if ($this->imagingTask) {
                if (!$this->StorageNode
                    || !$this->StorageNode->isValid()
                ) {
                    if ($this->Task->isCapture()
                        || $this->Task->isMulticast()
                    ) {
                        $this->StorageNode = $this
                            ->StorageGroup
                            ->getMasterStorageNode();
                    } else {
                        $this->StorageNode = $this
                            ->StorageGroup
                            ->getOptimalStorageNode();
                    }
                }
                self::checkStorageGroup(
                    $this->StorageGroup
                );
                self::checkStorageNodes(
                    $this->StorageGroup
                );
                $this->Image = $this
                    ->Task
                    ->getImage();
                // The texts of the deploy policy at the check-in then name
                // the edition of the task (#3571).
                WimEdition::shownImage($this->Task);
                $getter = 'enablednodes';
                if (!count($this->StorageGroup->get($getter) ?: [])) {
                    $getter = 'allnodes';
                }
                $StorageNodes = Route::getList(
                    'storagenode',
                    ['id' => $this->StorageGroup->get($getter)]
                );
                foreach ($StorageNodes as &$StorageNode) {
                    $this->StorageNodes[] = new StorageNode($StorageNode->id);
                    unset($StorageNode);
                }
                if ($this->Task->isCapture()
                    || $this->Task->isMulticast()
                ) {
                    $this->StorageNode = $this
                        ->StorageGroup
                        ->getMasterStorageNode();
                }
                // A multicast session a site node sends (#2892): that node
                // serves the task, not the master of the group.
                if ($this->Task->isMulticast()) {
                    $msID = self::minId(
                        Route::getIds(
                            'multicastsessionassociation',
                            ['taskID' => $this->Task->get('id')],
                            'msID'
                        )
                    );
                    $SiteNode = $msID > 0
                        ? (new MulticastSession($msID))->siteNode()
                        : null;
                    if ($SiteNode) {
                        $this->StorageNode = $SiteNode;
                    }
                }
            }
        } catch (\Exception $e) {
            if ($noTask && $failedQueries === PDODB::$failedQueries) {
                header('X-FOG-Task: none');
            }
            echo \Initiator::e($e->getMessage());
            exit;
        }
    }
    /**
     * The active task that the client names with taskid= (#4576).
     *
     * Without a taskid it is the task that the lookup found, as before. A boot
     * token has one task, so with a token only that one can be named.
     *
     * @param Task $Task the task that the token or the host gave
     *
     * @return Task|null null when the named task is not active on this host
     */
    public static function namedTask($Task)
    {
        $asked = (string)self::requestParam('taskid', '');
        if ('' === $asked || $asked === (string)$Task->get('id')) {
            return $Task;
        }
        if (BootToken::isToken(BootToken::posted())
            || !self::$Host->isValid()
            || !self::$Host->useTask($asked)
        ) {
            return null;
        }
        return self::$Host->get('task');
    }
    /**
     * The answer for a machine with no active task.
     *
     * @param string $name the host name.
     * @param string $mac  the mac address of the host.
     *
     * @return \Exception
     */
    public static function noActiveTask($name, $mac)
    {
        return new \Exception(
            sprintf(
                '%s: %s (%s)',
                _('No Active Task found for Host'),
                $name,
                $mac
            )
        );
    }
    /**
     * Checks the tasking of the current task.
     *
     * @param object $Task the task to check.
     * @param string $name the host name.
     * @param string $mac  the mac address of the host.
     *
     * @throws Exception
     *
     * @return void
     */
    protected static function checkTasking(
        &$Task,
        $name,
        $mac
    ) {
        if (!$Task->isValid()) {
            throw self::noActiveTask($name, $mac);
        }
    }
    /**
     * One line of a listing for FOS.
     *
     * FOS expands the text with `echo -e`. So the \t and \n stay literal, and
     * a backslash in the name is doubled: "Lab\new" would split its line, and
     * "Lab\cad" would hide every line after it.
     *
     * @param int|string $id   the ID of the item
     * @param string     $name the name of the item
     *
     * @return string
     */
    public static function listingLine($id, $name)
    {
        return sprintf(
            '\tID# %s\t-\t%s\n',
            $id,
            str_replace('\\', '\\\\', (string)$name)
        );
    }
    /**
     * Returns item listings more dynamically
     *
     * A class that no core file and no plugin provides answers nothing: an
     * older FOS can still ask for the OUs of the retired OU plugin (#3688).
     *
     * @return void
     * @throws Exception
     */
    public static function getlisting($classname)
    {
        try {
            // getNames(): names() answers with its rows under a `data`
            // envelope, and this wants the rows. It raises on failure into
            // the caller rather than ending the response, as asValue() did.
            $names = Route::getNames($classname);
            if (count($names ?: []) <= 0) {
                throw new \Exception(
                    sprintf(
                        _('There are no %s on this server'),
                        $classname . 's'
                    )
                );
            }
            foreach ($names as $item) {
                echo self::listingLine($item->id, $item->name);
            }
        } catch (\Exception $e) {
            echo $e->getMessage();
        }
        exit;
    }
    /**
     * Checks the storage group.
     *
     * @param object $StorageGroup the storage group object.
     *
     * @throws Exception
     *
     * @return void
     */
    protected static function checkStorageGroup(&$StorageGroup)
    {
        if (!$StorageGroup->isValid()) {
            throw new \Exception(
                _('Invalid Storage Group')
            );
        }
    }
    /**
     * Checks that there are nodes on the storage group.
     *
     * @param object $StorageGroup the storage group object.
     *
     * @throws Exception
     *
     * @return void
     */
    protected static function checkStorageNodes(&$StorageGroup)
    {
        $getter = 'enablednodes';
        if (!count($StorageGroup->get($getter) ?: [])) {
            $getter = 'allnodes';
        }
        if (!count($StorageGroup->get($getter) ?: [])) {
            throw new \Exception(
                sprintf(
                    '%s, %s?',
                    _('Could not find a Storage Node in this group'),
                    _('is there one enabled')
                )
            );
        }
    }
    /**
     * Checks the node failure status.
     *
     * @param object $StorageNode the storage node object.
     * @param object $Host        the host object.
     *
     * @return object
     */
    protected static function nodeFail(
        $StorageNode,
        $Host
    ) {
        if ($StorageNode->getNodeFailure($Host)) {
            printf(
                '%s %s (%s) %s.',
                _('Storage Node'),
                $StorageNode->get('name'),
                $StorageNode->get('ip'),
                sprintf(
                    '%s, %s',
                    _('is open'),
                    _('but has recently failed for this host')
                )
            );
            $StorageNode = new StorageNode();
        }
        return $StorageNode;
    }
    /**
     * Creates the log record for the task.
     *
     * @return bool|object
     */
    protected function taskLog()
    {
        // ADR 0022 decision 3: this row is now the whole record of an
        // imaging run, so it carries what imagingLog used to -- host name,
        // task type name and image name, denormalized because tasks are
        // deleted routinely and this row outlives them (schema 341's
        // reasoning, extended to the image).
        //
        // The row is built by TaskLog::recordState() rather than here, because
        // a state transition is not something only a TaskingElement can cause.
        // Cancellation reaches the tasks table through Task::cancel() and
        // TaskManager::cancel(), neither of which has a TaskingElement, and so
        // wrote no row at all -- leaving In-Progress as the last thing the log
        // ever said about a canceled task.
        //
        // recordState() resolves the host from the task instead of from
        // self::$Host. For this caller they are the same host; for the cancel
        // callers there is no request host to resolve.
        return TaskLog::recordState($this->Task);
    }
}
