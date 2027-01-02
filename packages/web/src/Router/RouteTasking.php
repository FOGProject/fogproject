<?php
/**
 * Tasking: start a task on a host or group, cancel one, and the host-id lookups behind both.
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
use FOG\Db\PDODB;
use FOG\Exception\DeployRefused;
use FOG\Exception\ImageProtected;
use FOG\Exception\MulticastSplitRequired;
use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Items\MulticastSession;
use FOG\Items\NodeAddress;
use FOG\Items\Task;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Managers\TaskManager;
use FOG\TaskHandling\TaskConflicts;

/**
 * Tasking: start a task on a host or group, cancel one, and the host-id lookups behind both.
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class RouteTasking extends FOGBase
{
    /**
     * Generates our task element.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string $class The class to work with.
     * @param int    $id    The id of the item.
     *
     * @return array `target` (the Host or Group), `made` (what
     *               createImagePackage() returned) and `had` (the task the
     *               target held before). taskHandles() reads it.
     */
    public static function task(ReadScope $scope, $class, $id)
    {
        $classname = strtolower($class);
        $class = RouteRead::_newEntity($class, $id);
        self::_requireFound($class);
        $tids = Route::getIds('tasktype', false);
        $task = RouteRequest::_requestObject();
        $profileRevision = null;
        if (ApiVersion::isV2() && property_exists($task, 'biosProfileRevisionID')) {
            $profileRevision = $task->biosProfileRevisionID;
            if (($task->taskTypeID ?? null) !== \FOG\Items\TaskType::BIOS_PROFILE_COMPARE
                || !is_int($profileRevision) || $profileRevision < 0
            ) {
                throw RouteProblem::message(_('Choose a BIOS profile revision for a BIOS profile task.'), 400);
            }
        }
        $reportConflicts = ApiVersion::isV2() && true === ($task->reportTaskConflicts ?? false);
        try {
            Authorization::assertTaskType(
                $task->taskTypeID ?? 0,
                $classname,
                $id
            );
        } catch (\Exception $e) {
            throw RouteProblem::caught($e);
        }
        // The other tasking classes have a cancel but nothing to image
        // (#3429). Before this check the call below was a fatal error.
        if (!method_exists($class, 'createImagePackage')) {
            throw RouteProblem::message(
                _('Only a host or a group can start a task'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        // Group only (#2213): `conflicts` is absent, "exclude" or "replace".
        // Both refusals sit out here with the check above, so no result
        // wrapper (ADR 0011) can turn them into a 500.
        if ($class instanceof Group && isset($task->conflicts)) {
            // One answers what the other asks.
            if ($reportConflicts) {
                throw RouteProblem::message(
                    _('Send conflicts or reportTaskConflicts, not both.'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
            if (!in_array($task->conflicts, ['exclude', 'replace'], true)) {
                throw RouteProblem::caught(
                    new \Exception(
                        _('Invalid choice for hosts that already have a task'),
                        HTTPResponseCodes::HTTP_BAD_REQUEST
                    )
                );
            }
            // Replacing cancels tasks: the permission Task Management's
            // cancel needs. The refusal writes a DENIED audit row (#2559).
            if ('replace' === $task->conflicts) {
                try {
                    Authorization::assertPermission(
                        'task.task',
                        _('You may not cancel tasks')
                    );
                } catch (\Exception $e) {
                    throw RouteProblem::caught($e);
                }
            }
        }
        if (ApiVersion::isV2() && isset($task->targetHostIds) && !$reportConflicts) {
            throw RouteProblem::message(_('Selecting group hosts requires reportTaskConflicts.'), 400);
        }
        // Group only (#2313): `splitByStorageGroup` is absent or a boolean.
        // The check sits out here with the one above, for the same reason.
        $splitByStorageGroup = false;
        if ($class instanceof Group && isset($task->splitByStorageGroup)) {
            $splitByStorageGroup = filter_var(
                $task->splitByStorageGroup,
                FILTER_VALIDATE_BOOLEAN,
                FILTER_NULL_ON_FAILURE
            );
            if (null === $splitByStorageGroup) {
                throw RouteProblem::caught(
                    new \Exception(
                        _('Invalid value for splitByStorageGroup'),
                        HTTPResponseCodes::HTTP_BAD_REQUEST
                    )
                );
            }
        }
        // A host that joins by name (#3431): `taskName` is one name, not a
        // list or an object. Out here with the two above, for the same reason.
        if ($class instanceof Host
            && !empty($task->sessionjoin)
            && isset($task->taskName)
            && !is_scalar($task->taskName)
        ) {
            throw RouteProblem::caught(
                new \Exception(
                    _('Invalid value for taskName'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                )
            );
        }
        try {
            $TaskType = json_decode(json_encode(
                RouteRead::indiv($scope, 'tasktype', $task->taskTypeID),
                JSON_UNESCAPED_UNICODE
            ));
        } catch (\Exception $e) {
            throw RouteProblem::caught($e);
        }
        // A snapin task has snapins to run, or it is refused (#3801). Out
        // here with the checks above, for the same reason. An All Snapins
        // task with no `deploySnapins` means every snapin.
        $typeID = (int)$TaskType->id;
        if (TaskType::ALL_SNAPINS === $typeID && !isset($task->deploySnapins)) {
            $task->deploySnapins = true;
        }
        if (in_array($typeID, TaskType::SNAPINTASKS, true)
            && !self::_isUsableDeploySnapins($task->deploySnapins ?? null)
        ) {
            throw RouteProblem::caught(
                new \Exception(
                    TaskType::SINGLE_SNAPIN === $typeID
                        ? _('Invalid value for deploySnapins: it must name one snapin')
                        : _('Invalid value for deploySnapins'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                )
            );
        }
        $generation = null;
        if (property_exists($task, 'archiveGeneration')) {
            throw RouteProblem::message(_('Use generation to select an archived image'), HTTPResponseCodes::HTTP_BAD_REQUEST);
        }
        if (property_exists($task, 'generation')) {
            $generation = $task->generation;
            if (!$TaskType->isDeploy
                || !($class instanceof Host || ($class instanceof Group && $TaskType->isMulticast))
                || !is_int($generation) || $generation < 0 || $generation > 2147483647
            ) {
                throw RouteProblem::message(
                    _('Select a valid archive generation for a host deploy or a group multicast deploy'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
            if ($class instanceof Group) {
                // The generation is one image's, and the members can have
                // several, so the body names the image.
                $generationImageID = (int)($task->imageID ?? 0);
                if ($generationImageID < 1) {
                    throw RouteProblem::message(
                        _('A group deploy of an archived generation must name the image'),
                        HTTPResponseCodes::HTTP_BAD_REQUEST
                    );
                }
            } else {
                $generationImageID = (int)$class->get('imageID');
            }
            try {
                Authorization::assertApiObjectScope($classname, (int)$id);
                Authorization::assertApiObjectScope('image', $generationImageID);
            } catch (\Exception $e) {
                throw RouteProblem::caught($e);
            }
        }
        // `firmwareFirst` (#2457): absent, or 0 or 1; a Deploy only. A 1
        // needs the Firmware Update permission, as the UI forms and the
        // generic task routes do. Checked here, outside the try below, so
        // no refusal can turn into a 500. Nothing is created on a refusal.
        $firmwareFirst = false;
        $targets = null;
        // A failed read can look like a refusal: no hosts, no image (#4704).
        // Taken here: the scope check below already reads the group's hosts.
        $failedQueries = PDODB::$failedQueries;
        try {
            if ($reportConflicts) {
                $targets = $class instanceof Group
                    ? TaskConflicts::targets($class->targetHostIDs(), $task->targetHostIds ?? null)
                    : [(int)$id];
            }
            // The helper only acts on the 'task' class name.
            RouteEntityWrite::_normalizeFirmwareFirst('task', $task);
            $firmwareFirst = 1 === ($task->firmwareFirst ?? 0);
            if ($firmwareFirst) {
                RouteEntityWrite::_assertFirmwareFirstFor(
                    $task->taskTypeID,
                    $classname,
                    $id
                );
            }
            if ($class instanceof Host) {
                self::_assertNamedSessionInScope($class, $TaskType, $task);
            } elseif (null === $generation && $TaskType->isMulticast && !empty($task->sessionjoin)) {
                self::_refuseGroupArchivedJoin($class, $task);
            }
            if ($class instanceof Group) {
                // The image the task names is checked like the image itself.
                RouteEntityWrite::_assertReferencesInScope(
                    'image',
                    [($task->imageID ?? null) ?: null]
                );
            }
            // An edition has no archived generation, which has its own checks.
            if (null === $generation) {
                RouteEntityWrite::_assertDeployInScope(
                    $class,
                    $task->taskTypeID,
                    $task->imageID ?? 0,
                    $class instanceof Group ? ($targets ?? $class->targetHostIDs()) : []
                );
            }
        } catch (\Exception $e) {
            throw RouteProblem::caught($e);
        }
        try {
            $deploySnapins = false;
            $snapinAbortOnFailure = false;
            if (isset($task->deploySnapins)) {
                $deploySnapins = $task->deploySnapins;
                if ($deploySnapins === true) {
                    $deploySnapins = -1;
                } elseif (
                    !is_numeric($deploySnapins) || (
                        $deploySnapins < 0 && $deploySnapins != -1
                    )
                ) {
                    $deploySnapins = false;
                }
            }
            if (isset($task->snapinAbortOnFailure)) {
                $snapinAbortOnFailure = (bool)$task->snapinAbortOnFailure;
            }
            // Opt-in for a capture: createImagePackage() cancels the target's
            // queued snapins once the task is certain, instead of refusing
            // the capture over them (forum 18325).
            $cancelSnapins = !empty($task->cancelSnapins);
            // Group only (#2213): `conflicts: "replace"` cancels the QUEUED
            // tasks of member hosts that already hold one, so those hosts
            // are tasked too. Absent or "exclude" keeps the old behavior:
            // such hosts are skipped. The API never answers 409 for this.
            // createImagePackage() cancels them itself, past its checks, and
            // only while they are still queued.
            $replaceTaskIDs = [];
            if ($class instanceof Group
                && 'replace' === ($task->conflicts ?? '')
            ) {
                $replaceTaskIDs = Group::replaceableTaskIDs(
                    $class->getTaskConflicts((array)$TaskType->initIDs)
                );
            }
            $packageArgs = [
                $TaskType,
                ($task->taskName ?? ''),
                ($task->shutdown ?? false),
                ($task->debug ?? false),
                $deploySnapins,
                $class instanceof Group,
                (RouteAuth::basicAuthUser() ?: 'API'),
                $task->passreset ?? '',
                $task->sessionjoin ?? '',
                $task->wol ?? 1,
                false,
                $snapinAbortOnFailure,
                0,
                0,
                $cancelSnapins,
                NodeAddress::FAMILY_AUTO,
                // Group only: the image every host receives (#2213). 0 keeps
                // the old choice. A host ignores it.
                (int)($task->imageID ?? 0),
            ];
            if ($class instanceof Host) {
                // Slots 18 and 19: taskImageID and diskSelect, which this
                // route leaves at their defaults, then firmwareFirst.
                $packageArgs[] = 0;
                $packageArgs[] = false;
                $packageArgs[] = $firmwareFirst;
                $packageArgs[] = $generation;
            }
            if ($class instanceof Group) {
                // Group only: slot 18 is $replaceTaskIDs on a Group but
                // $taskImageID on a Host, so a Host never receives it.
                $packageArgs[] = $replaceTaskIDs;
                // Slots 19 and 20: the left-out out-parameter, which this
                // route has no use for, then the split confirmation (#2313).
                $leftOut = [];
                $packageArgs[] = &$leftOut;
                $packageArgs[] = $splitByStorageGroup;
                // Slots 21 and 22: the two arguments after the split
                // confirmation, left at their defaults, then firmwareFirst.
                $packageArgs[] = 'keep';
                $packageArgs[] = [];
                $packageArgs[] = $firmwareFirst;
                // Slot 24: null is Current.
                $packageArgs[] = $generation;
                // Slot 25: the hosts that were checked. Null is each member.
                $packageArgs[] = $reportConflicts ? $targets : null;
            }
            // A host may already hold a task, and a snapin task converts it
            // and makes none. Read its id before the call to tell the two.
            $had = self::heldTaskID($class);
            $create = static function (?callable $guard = null) use ($class, $packageArgs, $profileRevision) {
                $packageArgs[] = $guard;
                if (null !== $profileRevision) {
                    $packageArgs[] = $profileRevision;
                }
                return $class->createImagePackage(...$packageArgs);
            };
            if (null !== $generation && $class instanceof Host && $TaskType->isMulticast) {
                $package = $create;
                $create = static fn (?callable $guard = null) => $class->createArchivedMulticast($package, !empty($task->wol ?? 1), $guard);
            }
            $made = $reportConflicts
                ? TaskConflicts::admit($targets, $TaskType, $class instanceof Group, $create)
                : $create();
            return ['target' => $class, 'made' => $made, 'had' => $had];
        } catch (MulticastSplitRequired $e) {
            // The hosts span storage groups and the body did not confirm.
            // Nothing was created. A 400 that names the groups, so an API
            // caller never gets a session that cannot reach some of its
            // hosts (#2313). Not a 409: this route answers none for tasks.
            throw RouteProblem::message(
                sprintf(
                    /* translators: %s is the sentence that names the storage
                       groups */
                    _('%s Send splitByStorageGroup as true to start one session for each group.'),
                    $e->getMessage()
                ),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        } catch (ImageProtected $e) {
            // Nothing was created. Only a group gets here:
            // Host::createImagePackage() makes its own refusal, a 400, or a
            // 422 on v2.
            // A query that failed meanwhile makes the reason doubtful: that
            // is a server fault, answered as the last catch does (#4704).
            if ($failedQueries !== PDODB::$failedQueries) {
                throw self::_taskFault($e);
            }
            throw self::_groupImageRefusal($e);
        } catch (\Exception $e) {
            // The multicast port lock stayed busy (#2892). Nothing was
            // created and the same request can succeed: answer it the way
            // ETag answers its own busy lock. Also after a failed query.
            if (MulticastSession::PORT_LOCK_BUSY === $e->getCode()) {
                throw RouteProblem::coded(
                    HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE,
                    'server.busy',
                    $e->getMessage(),
                    ['Retry-After: 1']
                );
            }
            // As above: after a failed query, no refusal below is sure.
            if ($failedQueries !== PDODB::$failedQueries) {
                throw self::_taskFault($e);
            }
            // After the check above: a conflict or "no hosts" comes from a read.
            if ($reportConflicts && $e instanceof RouteProblem) {
                throw $e;
            }
            // An archived refusal is a 400. Host::createImagePackage() gives
            // its own that code; a group's can have none.
            if (null !== $generation && DeployRefused::isRefusal($e)) {
                throw RouteProblem::caught(
                    $e->getCode() > 0
                        ? $e
                        : new DeployRefused($e->getMessage(), HTTPResponseCodes::HTTP_BAD_REQUEST, $e)
                );
            }
            // As ImageProtected above, and for a group only too: the engine,
            // the deploy policy or an edition (#3571) refused the image. The
            // engine throws an \InvalidArgumentException with the code 400.
            if ($e instanceof DeployRefused
                || ($e instanceof \InvalidArgumentException
                && HTTPResponseCodes::HTTP_BAD_REQUEST === $e->getCode())
            ) {
                throw self::_groupImageRefusal($e);
            }
            // A model refuses with a plain \Exception. On v2 that is the
            // caller's to fix, unless the model gave it a 5xx (ADR 0050).
            // Not isRefusal(): Host::createImagePackage() gives a database
            // error a 400 too, and its text must not reach the caller.
            if (ApiVersion::isV2() && DeployRefused::isPlainRefusal($e)) {
                throw RouteProblem::message($e->getMessage(), HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY);
            }
            throw self::_taskFault($e);
        }
    }
    /**
     * The answer to a task create that the server failed: 500.
     *
     * The emitter redacts a 5xx body (ADR 0049 rule 5), so the text is logged
     * here with the exception's class, file and trace.
     *
     * @param \Exception $e the failure
     *
     * @return RouteProblem
     */
    private static function _taskFault(\Exception $e): RouteProblem
    {
        Problem::logInternal($e, 'task create');
        return RouteProblem::message(
            $e->getMessage(),
            HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
        );
    }
    /**
     * Whether `deploySnapins` of a snapin task gives it snapins to run
     * (#3801): true or -1 for every snapin, or the ID of a snapin that exists.
     *
     * @param mixed $value The value from the request body.
     *
     * @return bool
     */
    private static function _isUsableDeploySnapins($value)
    {
        if (true === $value) {
            return true;
        }
        // Loose on purpose: "7" and 7.0 are the ID 7, and 7.5 is none.
        if (!is_numeric($value) || (int)$value != $value) {
            return false;
        }
        $id = (int)$value;
        return -1 === $id
            || ($id > 0 && count(Route::getIds('snapin', ['id' => $id])) > 0);
    }
    /**
     * The ids of the tasks a task create made, from what it returned.
     *
     * A Host keeps the task it holds after the call in its `task` relation: a
     * new one, or the one it had when the call converted it (see
     * tasksWereCreated()). A Group returns `sessions` for a multicast deploy,
     * each with the `taskIDs` of its session. Any other group task returns
     * the batch insert's exact `ids`, read from the server for every chunk,
     * so a concurrent insert or an auto_increment_increment above 1 cannot
     * skew them. A task type that makes no task, such as a group wake-up,
     * gives no id.
     *
     * @param object $class The Host or Group the task was made for.
     * @param mixed  $made  What createImagePackage() returned.
     *
     * @return array<int> The task ids, in the order made.
     */
    public static function createdTaskIDs($class, $made)
    {
        $ids = [];
        if ($class instanceof Host) {
            $ids[] = self::heldTaskID($class);
        } elseif (is_array($made) && isset($made['sessions'])) {
            foreach ((array)$made['sessions'] as $session) {
                foreach ((array)($session['taskIDs'] ?? []) as $taskID) {
                    $ids[] = (int)$taskID;
                }
            }
        } elseif (is_array($made)) {
            foreach ((array)($made['ids'] ?? []) as $taskID) {
                $ids[] = (int)$taskID;
            }
        }

        return array_values(array_filter($ids, static function ($id) {
            return $id > 0;
        }));
    }
    /**
     * The id of the valid task a Host holds, or 0 for none (or a Group).
     *
     * @param object $class The Host or Group.
     *
     * @return int
     */
    public static function heldTaskID($class)
    {
        if (!($class instanceof Host)) {
            return 0;
        }
        $task = $class->get('task');

        return ($task instanceof Task && $task->isValid())
            ? (int)$task->get('id')
            : 0;
    }
    /**
     * Did a task create make its tasks, or only reuse one?
     *
     * A snapin task on a host that already holds a task converts that task
     * and keeps its id. The id after the call is then the id before it, and
     * nothing was created.
     *
     * @param array<int> $ids The ids from createdTaskIDs().
     * @param int        $had The id heldTaskID() read before the call.
     *
     * @return bool
     */
    public static function tasksWereCreated(array $ids, $had)
    {
        if (count($ids) < 1) {
            return false;
        }

        return !(1 === count($ids) && (int)$had > 0 && $ids[0] === (int)$had);
    }
    /**
     * The tasks a task create names on v1 (ADR 0050 section 9).
     *
     * One entry for each task made. When the call only reused a task the host
     * held, `created` is false: the handle is useful, but nothing was made.
     *
     * @param array $result What task() returned.
     *
     * @return array `tasks` (a list of `id` and `url`) and `created`.
     */
    public static function taskHandles(array $result)
    {
        $ids = self::createdTaskIDs($result['target'], $result['made']);
        $tasks = [];
        foreach ($ids as $id) {
            $tasks[] = ['id' => $id, 'url' => RoutePrefixShim::_v1Url('task', $id)];
        }
        return [
            'tasks' => $tasks,
            'created' => self::tasksWereCreated($ids, $result['had'])
        ];
    }
    /**
     * Answers 404 unless the named item exists.
     *
     * Eight call sites: indiv(), edit(), task(), and all five of cancel()'s
     * arms. A cancel always names one object (GH-1949).
     *
     * @param object $class  The item addressed by the request.
     * @param bool   $toOpen The request reads or edits this item, so a row
     *                       that is not valid counts too when its class says
     *                       so (canOpen(), #4571). Never for a caller in PHP:
     *                       it uses the item, and takes 404 for "not usable".
     *
     * @throws RouteProblem 404 when it does not.
     *
     * @return void
     */
    public static function _requireFound($class, bool $toOpen = false)
    {
        // isValid() alone passes any positive id for a class with no
        // required fields (ipxe, multicastsession, tasklog), so also ask
        // that load() found a row.
        if (!($toOpen ? $class->canOpen() : $class->isValid()) || !$class->wasFound()) {
            // ADR 0049: a body naming `<class>.not_found`. It is the same
            // body an out-of-scope object gets on the versioned prefix.
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound(Problem::entity())
            );
        }
    }
    /**
     * The host ids a write on these rows reaches.
     *
     * A bulk cancel, approve or delete is a write, so the caller's scope
     * decides it, as for a REST delete (#2708). The management pages pass
     * the result to Authorization::requirePageObjectScopeMass('host', ...),
     * and cancel() to _assertReferencesInScope(). The resolver is _rowHosts().
     *
     * @param string $classname the class, such as snapintask, scheduledtask,
     *                          multicastsession, macaddressassociation or
     *                          agentenrollment
     * @param array  $ids       the ids the request names
     *
     * @return int[] host ids to judge, 0 left out
     */
    public static function rowHostIDs($classname, array $ids)
    {
        $classname = strtolower($classname);
        $classVars = RouteRead::_classVars($classname);
        $hosts = [];
        foreach (RouteEntityWrite::_positiveIds(array_filter($ids, 'is_scalar')) as $id) {
            $hosts = array_merge(
                $hosts,
                self::_rowHosts(
                    $classname,
                    $classVars,
                    RouteRead::_newEntity($classname, $id)
                )
            );
        }
        return RouteEntityWrite::_positiveIds($hosts);
    }
    /**
     * The host ids one loaded row reaches.
     *
     * The one resolver that rowHostIDs() (the bulk pages), delete(), the PUT
     * edit rules and cancel() share. The row is loaded by its own id with no
     * site-scope fragment, so another site's row is still read and judged.
     * It names:
     *  - each stored field that _referenceNode() says holds a host;
     *  - for a group scheduled task, every member of its group;
     *  - for a class whose host is one hop away (HOST_HOP_FIELDS), the host
     *    of the stored job or task;
     *  - for a multicast session, the host of every task in it.
     * A group task whose group is deleted or empty, and a session with no
     * task host, name UNPROVABLE_HOST: a bounded caller cannot be shown to
     * reach them, and unprovable is denied, as SiteScope::inScope() does for
     * a task. A caller with no bound passes it.
     *
     * @param string $classname the lowercased class name
     * @param array  $classVars the class's field definitions
     * @param object $row       the loaded row
     * @param bool   $groups    false leaves a group task's group out: the PUT
     *                          judges it in _assertScheduledEditInScope()
     *
     * @return int[] host ids, 0 left out
     */
    public static function _rowHosts($classname, $classVars, $row, $groups = true)
    {
        $hosts = [];
        foreach (array_keys($classVars['databaseFields']) as $ref) {
            if ('id' === $ref) {
                continue;
            }
            $node = RouteEntityWrite::_referenceNode($classname, $ref, (object)[], $row);
            if ('host' === $node) {
                $hosts[] = (int)$row->get($ref);
            } elseif ($groups && 'group' === $node && 'scheduledtask' === $classname) {
                // A group task's hostID names a group: every member counts.
                $group = new Group((int)$row->get($ref));
                $members = $group->isValid() ? $group->memberHostIDs() : [];
                $hosts = array_merge(
                    $hosts,
                    count($members) > 0 ? $members : [Route::UNPROVABLE_HOST]
                );
            }
        }
        // A host one hop away: the stored job or task names it.
        $hop = Route::HOST_HOP_FIELDS[$classname][0] ?? null;
        if (null !== $hop) {
            $hosts = array_merge(
                $hosts,
                RouteEntityWrite::_hopHostIDs($classname, [$row->get($hop)])
            );
        }
        if ('multicastsession' === $classname) {
            $hosts = array_merge(
                $hosts,
                self::_sessionHostIDs((int)$row->get('id'))
            );
        }
        return RouteEntityWrite::_positiveIds($hosts);
    }
    /**
     * Refuses a multicast task that joins a session by name, when the session
     * has a host outside the caller's scope.
     *
     * The sessions are the ones Host::createImagePackage() would pick from
     * (Host::sessionsByName()). Another site can use the same name in its own
     * group. A group task never joins by name.
     *
     * @param Host     $Host     the host the task is for
     * @param object   $TaskType the task type, as the REST read answers it
     * @param object   $task     the decoded request body
     *
     * @throws \Exception 404 when a host of the session is out of scope, and
     *                    any error of the reads: an unread session is not in
     *                    scope
     *
     * @return void
     */
    private static function _assertNamedSessionInScope($Host, $TaskType, $task)
    {
        if (empty($task->sessionjoin)
            || !$TaskType->isMulticast
            || null === Authorization::scopedObjectIDs('host')
        ) {
            return;
        }
        try {
            $Host->resolveStorageTarget($Host->getImage(), $TaskType, true, null, true);
        } catch (\Exception $e) {
            if (!DeployRefused::isRefusal($e)) {
                throw $e;
            }
            // The host has no storage target. createImagePackage() resolves
            // the same one, so it refuses for the same reason.
            return;
        }
        foreach ($Host->sessionsByName($TaskType, (string)($task->taskName ?? '')) as $session) {
            RouteEntityWrite::_assertSessionInScope((int)$session->get('id'));
        }
    }
    /**
     * The answer to a group task whose image is refused: 400, or 422 on v2.
     *
     * @param \Exception $e the refusal
     *
     * @return RouteProblem
     */
    private static function _groupImageRefusal(\Exception $e): RouteProblem
    {
        return RouteProblem::message(
            $e->getMessage(),
            ApiVersion::isV2()
                ? HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY
                : HTTPResponseCodes::HTTP_BAD_REQUEST
        );
    }
    /**
     * Refuses a group task that names a live archived session to join.
     *
     * A group never joins by name: the flag is ignored and Current starts.
     * For the name of an archived session of an image the group deploys, that
     * is the wrong generation. A session of any other image refuses nothing.
     *
     * @param Group  $Group the group the task is for
     * @param object $task  the decoded request body
     *
     * @throws \Exception 404 when a host of the session is out of scope, else
     *                    400
     *
     * @return void
     */
    private static function _refuseGroupArchivedJoin($Group, $task): void
    {
        $sessions = MulticastSession::liveArchivedByName((string)($task->taskName ?? ''));
        $hostIDs = $sessions ? $Group->targetHostIDs() : [];
        if (count($hostIDs) < 1) {
            return;
        }
        $imageIDs = (int)($task->imageID ?? 0) > 0
            ? [(int)$task->imageID]
            : array_map('intval', Route::getIds('host', ['id' => $hostIDs], 'imageID'));
        $sessions = array_filter($sessions, static function ($session) use ($imageIDs) {
            return in_array((int)$session->get('image'), $imageIDs, true);
        });
        if (count($sessions) < 1) {
            return;
        }
        if (null !== Authorization::scopedObjectIDs('host')) {
            foreach ($sessions as $session) {
                RouteEntityWrite::_assertSessionInScope((int)$session->get('id'));
            }
        }
        throw new \Exception(
            _('A group cannot join an archived multicast session by name'),
            HTTPResponseCodes::HTTP_BAD_REQUEST
        );
    }
    /**
     * The host of every task in a multicast session.
     *
     * A session stores no host. Its tasks are linked by taskMulticastSessionID
     * and by multicastSessionsAssoc rows, and both are read here. Read with
     * plain SQL by the session id, not through getIds(): that read applies
     * the caller's scope (and a plugin's API_SCOPE_WHERE), which could drop
     * another site's task and leave nothing to refuse, as _hopHostIDs()
     * explains. A session with no task host, or a read that fails, names
     * UNPROVABLE_HOST. The exception is a session of one of the acting user's
     * sites (#3535, MulticastSession::userSiteHosts()): its hosts in no site
     * are left out, and it may name nothing at all, so nothing refuses.
     *
     * @param int $sessionID the multicast session
     *
     * @return int[] host ids
     */
    public static function _sessionHostIDs($sessionID)
    {
        $res = self::$DB->query(
            'SELECT DISTINCT `taskHostID` AS `hid` FROM `tasks` '
            . 'WHERE `taskMulticastSessionID` = :ms OR `taskID` IN ('
            . 'SELECT `tID` FROM `multicastSessionsAssoc` WHERE `msID` = :ms2)',
            [],
            ['ms' => $sessionID, 'ms2' => $sessionID]
        );
        if (false !== $res->error) {
            return [Route::UNPROVABLE_HOST];
        }
        $hosts = [];
        foreach ((array)$res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get() as $row) {
            if ((int)($row['hid'] ?? 0) > 0) {
                $hosts[] = (int)$row['hid'];
            }
        }
        $own = MulticastSession::userSiteHosts((int)$sessionID, $hosts);
        if (null !== $own) {
            return $own;
        }
        return count($hosts) > 0 ? $hosts : [Route::UNPROVABLE_HOST];
    }
    /**
     * Cancels a task element.
     *
     * @param string $class The class to work with.
     * @param int    $id    The id of the item.
     *
     * @return void
     */
    public static function cancel($class, $id)
    {
        try {
            $classname = strtolower($class);
            // The hosts the row reaches decide, as for delete() (#2708): a
            // row out of scope answers 404 with the class's not-found body.
            RouteEntityWrite::_assertReferencesInScope(
                'host',
                self::rowHostIDs($classname, [$id])
            );
            $class = RouteRead::_newEntity($class, $id);
            // The states a task can be canceled FROM. This is the same
            // allowlist every "is this task live" test in the tree uses --
            // Host::loadTask() and getActiveTaskCount() both ask for exactly
            // it -- so anything outside it is already finished: Complete,
            // Canceled, and Failed since schema 339.
            $states = self::fastmerge(
                (array)self::getQueuedStates(),
                (array)self::getProgressState()
            );
            $done = true;
            switch ($classname) {
                case 'group':
                    self::_requireFound($class);
                    // Read ids, filtered by state, rather than paging through
                    // listem(). Two separate faults lived in that call:
                    //
                    //  - It passed NO state filter, and every row that came
                    //    back was canceled regardless of state. The listing
                    //    is not state-scoped either: the same host filter
                    //    matches 29 rows for group 2 on the development
                    //    server, none of them active. How much of that a real
                    //    bodyless DELETE actually reached could not be
                    //    reproduced outside a browser session -- listem()
                    //    returns nothing at all to a CLI harness -- so treat
                    //    29 as the exposure, not as a measured outcome.
                    //  - listem() returns a PAGINATED envelope, so the work
                    //    was bounded by a page either way. (Iterating the
                    //    envelope rather than ->data once canceled nothing at
                    //    all -- that half was already fixed.)
                    //
                    // TaskManager::cancel() is the established bulk path and
                    // re-applies the same state filter itself.
                    //
                    // Only the members the user can reach (#2384). With no
                    // target the query is not needed.
                    $targets = $class->targetHostIDs();
                    $taskIDs = count($targets) > 0 ? Route::getIds(
                        'task',
                        [
                            'hostID' => $targets,
                            'stateID' => $states
                        ]
                    ) : [];
                    if (count($taskIDs) < 1) {
                        self::_notCancellable(
                            _('No active tasks to cancel for this group')
                        );
                    }
                    $done = (new TaskManager())->cancel($taskIDs);
                    break;
                case 'host':
                    self::_requireFound($class);
                    // isValid(), not instanceof. Host::loadTask() sets this
                    // field to `new Task(null)` when the host has nothing
                    // running, and that IS `instanceof Task` -- so the old
                    // test was true unconditionally. Task::cancel() then opens
                    // with getHost()->get('snapinjob'), and getHost() on an
                    // empty task returns the empty STRING, so the call raised
                    // "Call to a member function get() on string": an Error,
                    // not an \Exception, so the catch below never saw it and
                    // an idle host answered a bodyless 500. Reproduced against
                    // a copy of the live database, host 154.
                    $Task = $class->get('task');
                    if (!($Task instanceof Task) || !$Task->isValid()) {
                        self::_notCancellable(
                            _('Host has no active task to cancel')
                        );
                    }
                    $done = $Task->cancel();
                    break;
                case 'scheduledtask':
                    // Has no stateID at all -- it carries isActive -- so it
                    // fell into the default arm below, failed the state test
                    // and returned 200 having done nothing. The endpoint has
                    // therefore never canceled a scheduled task. Its model
                    // cancel() is a destroy(), which is what the management
                    // page does too, and there is no state to be wrong about.
                    self::_requireFound($class);
                    $class->cancel();
                    break;
                case 'filedeletequeue':
                    // FileDeleteQueue is the one tasking class with no model
                    // cancel(); only the manager implements one. So a valid id
                    // reached $class->cancel() and raised an Error -- which is
                    // not an \Exception, so the catch below never saw it and
                    // the caller got a bodyless 500. The daemon does set these
                    // rows to the progress state (filedeleter.class.php), so
                    // that is reachable, not theoretical.
                    self::_requireFound($class);
                    if (!in_array($class->get('stateID'), $states)) {
                        self::_notCancellable(
                            _('Queued deletion is not active and cannot be canceled')
                        );
                    }
                    $class->getManager()->cancel([$class->get('id')]);
                    break;
                default:
                    // A cancel names one object, and one that does not load
                    // is a 404. This arm used to read an invalid object as
                    // "no id given" and cancel every active row matching the
                    // body, so DELETE /task/999999/cancel canceled every
                    // active task (GH-1949).
                    self::_requireFound($class);
                    // Falling out of this test used to be silent: the
                    // method returned normally and the router answered 200
                    // "canceled" with the state untouched. That is how a
                    // Failed task came back from the API reporting success
                    // and stayed Failed.
                    if (!in_array($class->get('stateID'), $states)) {
                        $stateName = (new TaskState($class->get('stateID')))->get('name');
                        self::_notCancellable(
                            sprintf(
                                '%s: %s',
                                _('Task is not active and cannot be canceled'),
                                ($stateName ?: $class->get('stateID'))
                            )
                        );
                    }
                    $done = $class->cancel();
            }
            // Only false is a failure: the cancel() of a plugin's class can
            // return nothing.
            if (false === $done) {
                throw new \Exception(
                    _('The cancel did not finish. Try again.'),
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                );
            }
        } catch (\Exception $e) {
            // A 404 from the scope check answers the class's own not-found
            // body.
            throw RouteProblem::caughtFor($e, $classname);
        }
    }
    /**
     * Cancels the exact task from a reviewed conflict, as the v2 cancel does.
     *
     * @param int    $id           Task id.
     * @param string $confirmation Revision shown to the operator.
     *
     * @return void
     */
    public static function cancelConfirmed(int $id, string $confirmation): void
    {
        try {
            TaskConflicts::cancel($id, $confirmation, static fn () => self::cancel('Task', $id));
        } catch (\Exception $e) {
            throw RouteProblem::caughtFor($e, 'task');
        }
    }
    /**
     * Refuses a cancel the named resource is not in a state to accept.
     *
     * The body is a JSON object keyed on `error`, like every other non-2xx
     * this class emits since the bare reason strings were retired.
     *
     * It used to be `{"msg": ...}`, chosen to match the shape the 200
     * already used on the reasoning that $.notifyFromAPI() reads it either
     * way. It does read it -- and then types it as a SUCCESS: `if (res.msg)
     * { type = 'success'; }`. So a 409 explaining that a task had already
     * finished drew a GREEN toast, and a caller who asked to cancel nothing
     * was told it worked. That is the failure this route exists to prevent,
     * reintroduced one layer further out, and it is the same shape as the
     * signed-out-save bug in GH-1370.
     *
     * `error` is what colors it red. Nothing else reads these two keys
     * differently, so this is a display fix, not a contract change -- but it
     * IS visible: the cancel route's refusal toast changes color.
     *
     * @param string $msg Why the resource cannot be canceled.
     *
     * @return void
     */
    private static function _notCancellable($msg)
    {
        throw new RouteProblem(
            HTTPResponseCodes::HTTP_CONFLICT,
            json_encode(['error' => $msg])
        );
    }
}
