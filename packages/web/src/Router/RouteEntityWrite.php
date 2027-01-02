<?php
/**
 * Creates and edits: the write handlers, body validation and the save path.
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
use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;
use FOG\Boot\UbootTftpSync;
use FOG\Db\PDODB;
use FOG\Exception\DeployRefused;
use FOG\Exception\DuplicateKey;
use FOG\Exception\ImageProtected;
use FOG\Exception\MulticastSplitRequired;
use FOG\Exception\SnapinFileProtected;
use FOG\Items\Bundle;
use FOG\Items\Certificate;
use FOG\Items\Group;
use FOG\Items\HardwareModelBundleAssociation;
use FOG\Items\HardwareManufacturer;
use FOG\Items\HardwareManufacturerAlias;
use FOG\Items\HardwareModelImageAssociation;
use FOG\Items\HardwareModelRule;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\MulticastSession;
use FOG\Items\Plugin;
use FOG\Items\Printer;
use FOG\Items\RegProfile;
use FOG\Items\ScheduledTask;
use FOG\Items\Site;
use FOG\Items\Snapin;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskLog;
use FOG\Items\TaskType;
use FOG\Managers\TaskManager;
use FOG\Util\DeployPolicy;
use FOG\Util\FirmwareApproval;
use FOG\Util\ImagingEngine;
use FOG\Util\PasswordPolicy;
use FOG\Util\StoragePaths;
use FOG\Util\StoragePools;
use FOG\Util\StoreClash;
use FOG\Util\StoredSecret;
use FOG\Util\UploadLimit;
use FOG\Util\WimEdition;
use FOG\Webhook\Outbox;

/**
 * Creates and edits: the write handlers, body validation and the save path.
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class RouteEntityWrite extends FOGBase
{
    /**
     * The bytes a text column holds. A longer value is refused, and the v2
     * document has the limit as `maxLength`: a character is one byte or more.
     * No request reaches the limit of a longtext, so the document leaves it out.
     */
    const TEXT_BYTES = ['text' => 65535, 'mediumtext' => 16777215, 'longtext' => 4294967295];
    /**
     * The classes whose image a host gets: the host, and the two sources of a
     * quick registration (#3571). See _assertEditionInScope().
     */
    public const GIVES_IMAGE = ['host', 'regprofile', 'setting'];
    /**
     * The classes whose write can put an image or a snapin in a storage group:
     * the class of the item, and the field with its ID (#4165).
     */
    public const PLACED = [
        'image' => ['image', 'id'],
        'imageassociation' => ['image', 'imageID'],
        'snapin' => ['snapin', 'id'],
        'snapingroupassociation' => ['snapin', 'snapinID']
    ];
    /**
     * Starts the Idempotency-Key protocol for the request, when it is a REST
     * request that sent the header.
     *
     * The hash input is the logical path (ADR 0050), so /fog/host and
     * /fog/api/v1/host are the same request, and the raw body.
     *
     * @return void
     */
    public static function _idempotencyBegin()
    {
        if (!Route::$apiRequest) {
            return;
        }
        // v1 only: a value here marks the fingerprint. For these two routes it
        // is the collection URL of the class, because the Location of their
        // 201 is that URL and the new ID. Another route gets '': the ID of a
        // new storage pool is not the ID of a storage node (#4095). A task
        // create gets its Location from the stored body. Add a route here
        // when it answers 201 with a Location made of its class and the ID.
        $v1Base = null;
        if (Problem::$strict) {
            $rest = (string)substr(
                Route::$_logicalRequestPath,
                strlen(Route::$_webrootbase)
            );
            $v1Base = in_array(Route::$matches['name'] ?? '', ['create', 'snapinCreateWithFile'], true)
                ? Route::$_webrootbase . Route::API_V1_SEGMENT . '/' . rawurlencode((string)strtok($rest, '/'))
                : '';
        }
        Idempotency::begin(
            'POST',
            Route::$_logicalRequestPath,
            self::_idempotencyBody(),
            $v1Base
        );
    }
    /**
     * The body an Idempotency-Key fingerprint hashes.
     *
     * The raw body. PHP gives php://input no bytes for multipart/form-data,
     * so for an upload (createwithfile, import, uploadsnapinfiles) the body
     * is the form fields and, per file, its field, name, size and SHA-256.
     * Without that, one key sent with two different files is the same
     * request and replays the first answer (#3216). The files are hashed
     * only when the request sends a key.
     *
     * @return string
     */
    public static function _idempotencyBody()
    {
        $raw = RouteRequest::_rawRequestBody();
        if ('' !== $raw
            || (empty($_FILES) && empty($_POST))
            || null === RouteRequest::requestHeader(Idempotency::SERVER_KEY)
        ) {
            return $raw;
        }
        $form = $_POST;
        ksort($form);
        $files = [];
        foreach ($_FILES as $field => $file) {
            $names = (array)($file['name'] ?? []);
            $sizes = (array)($file['size'] ?? []);
            foreach ((array)($file['tmp_name'] ?? []) as $i => $tmp) {
                $files[] = [
                    (string)$field,
                    (string)($names[$i] ?? ''),
                    (int)($sizes[$i] ?? 0),
                    is_string($tmp) && is_uploaded_file($tmp)
                        ? (string)hash_file('sha256', $tmp)
                        : ''
                ];
            }
        }
        sort($files);

        return "multipart\n" . (string)json_encode(
            ['form' => $form, 'files' => $files],
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES
        );
    }
    /**
     * The If-Match header of a REST request, or '' for none.
     *
     * Route::delete() is also called by the web tier (the login page, the
     * node-failure clean-up). Those calls are not REST requests and take no
     * precondition, whatever header the page request carried.
     *
     * @return string
     */
    public static function _ifMatch()
    {
        return Route::$apiRequest ? ETag::ifMatch() : '';
    }
    /**
     * The entity tag of a loaded object (see ETag).
     *
     * On v2 only the id of $entity is read: the tag comes from the stored rows
     * as they are now (V2Entity::tags()), so it does not matter when $entity
     * was loaded.
     *
     * @param object $entity    The loaded object.
     * @param string $classname The lowercased class name.
     *
     * @return string The tag with its quotes.
     */
    private static function _entityTag($entity, $classname)
    {
        if (ApiVersion::isV2()) {
            $id = (int)$entity->get('id');

            // A row that is gone has no tag. "" is one that nothing holds.
            return V2Entity::tags($classname, [$id])[$id] ?? '""';
        }

        return ETag::forEntity(
            $entity,
            array_keys((array)RouteRead::_classVars($classname)['databaseFields'])
        );
    }
    /**
     * Records the ETag of the object the request is about to answer with, and
     * throws a 304 when the caller already holds that version.
     *
     * Only the two routes that answer with the object's own state have one:
     * the single GET (`indiv`) and the PUT (`update`), whose answer is the
     * saved object, so its tag is the NEW tag. indiv() also runs inside
     * create(), task() and the web tier's getItem(), none of which is a
     * response about one stored object, so they record nothing. The matched
     * route name tells them apart.
     *
     * The tag is computed right after load(), before getter() and the
     * expansions, so it describes the stored row and nothing the response
     * adds to it. On v2 it also covers the related lists and the computed
     * values: see _entityTag().
     *
     * @param ReadScope $scope     The scope of the read. It gets the tag.
     * @param object    $entity    The loaded object.
     * @param string    $classname The lowercased class name.
     * @param string    $route     What the route does, `indiv` or `update`, when
     *                             its name does not say it (a v2 service).
     *
     * @throws RouteProblem 304 when If-None-Match names the tag.
     *
     * @return void
     */
    public static function _recordETag(ReadScope $scope, $entity, $classname, $route = '')
    {
        $route = '' !== $route ? $route : (string)(Route::$matches['name'] ?? '');
        if ('indiv' !== $route && 'update' !== $route) {
            return;
        }
        $tag = self::_entityTag($entity, $classname);
        $scope->entityTag = $tag;
        if ('indiv' === $route
            && ETag::matches(ETag::ifNoneMatch(), $tag)
        ) {
            throw RouteProblem::notModified();
        }
    }
    /**
     * Refuses a PUT or a single DELETE whose If-Match does not name the
     * stored version, with 412 and the current tag.
     *
     * @param object $entity    The loaded object.
     * @param string $classname The lowercased class name.
     * @param string $ifMatch   The If-Match header, not blank.
     *
     * @return void
     */
    public static function _requirePrecondition($entity, $classname, $ifMatch)
    {
        $tag = self::_entityTag($entity, $classname);
        if (ETag::matches($ifMatch, $tag, ApiVersion::isV2())) {
            return;
        }
        throw RouteProblem::coded(
            HTTPResponseCodes::HTTP_PRECONDITION_FAILED,
            'request.precondition_failed',
            ApiVersion::isV2()
                ? _('The object changed since you read it, or the If-Match is not a strong tag. Read it again and send the value of its etag field.')
                : _('The object changed since you read it. Read it again and retry the change.'),
            ['ETag: ' . $tag]
        );
    }
    /**
     * A request name as the writer stores it, or a 400 for a non-scalar.
     *
     * FOGController::save() trims every string before it writes, so " x" is
     * stored as "x" and would overwrite that row through the unique name
     * index. A duplicate check must test the trimmed name. An array or an
     * object is refused: (string) turns an array into "Array".
     *
     * @param mixed $value the name from the decoded request body
     *
     * @return string the trimmed name
     */
    public static function _requestName($value)
    {
        if (null !== $value && !is_scalar($value)) {
            throw RouteProblem::message(
                _('A name must be a string'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        return trim((string)$value);
    }
    /**
     * Refuses an edit whose `name` is empty or already taken.
     *
     * Two separate refusals, and the second one is narrower than it looks.
     * A name that already exists is only a collision when it belongs to a
     * DIFFERENT object -- PUTting an object back under its own name is
     * ordinary REST -- so the stored name is compared before refusing.
     * Classes in $nonUniqueNameClasses are exempt entirely.
     *
     * Both throw a RouteProblem, so this either
     * returns having found nothing wrong or does not return at all.
     *
     * @param object $class     The loaded object being edited.
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    public static function _assertEditName($class, $classname, $vars)
    {
        $exists = false;
        $var_name = false;
        if (property_exists($vars, 'name')) {
            // The name the writer stores (see _requestName()).
            $name = self::_requestName($vars->name);
            $exists = self::_nameExists($classname, $name);
            $var_name = strtolower($name);
            if (!$var_name) {
                throw RouteProblem::message(
                    _('A name must be defined if using the "name" property'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
        }
        $uniqueNames = !in_array($classname, Route::$nonUniqueNameClasses);
        if ($uniqueNames
            && $exists
            && $var_name
            && strtolower($class->get('name')) != $var_name
        ) {
            throw RouteProblem::message(
                _('Already created'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
    }
    /**
     * Refuses a new name for a setting.
     *
     * FOG finds a setting by its name, so the name is its identity and not a
     * label. The stored name is accepted, so a GET then PUT still works.
     *
     * @param object $class     The loaded object being edited.
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    private static function _assertSettingName($class, $classname, $vars)
    {
        if ('setting' !== $classname
            || !isset($vars->name)
            || self::_requestName($vars->name) === trim((string)$class->get('name'))
        ) {
            return;
        }
        $message = _('The name of a setting cannot be changed');
        throw RouteProblem::message(
            $message,
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            self::_fieldProblem('name', 'validation.invalid', $message)
        );
    }
    /**
     * Refuses a value for the key of the entity tags.
     *
     * The server makes that key (ETag::key()). On an edit and on a create, so
     * a deleted key cannot come back with a chosen value.
     *
     * @param string $classname The lowercased class name.
     * @param mixed  $name      The name of the setting.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    private static function _assertTagKeyUnset($classname, $name, $vars)
    {
        // The column compares without case.
        if ('setting' !== $classname
            || !isset($vars->value)
            || !is_scalar($name)
            || 0 !== strcasecmp(trim((string)$name), ETag::KEY_SETTING)
        ) {
            return;
        }
        $message = sprintf(
            _('%s is maintained by the server and cannot be set'),
            ETag::KEY_SETTING
        );
        throw RouteProblem::message(
            $message,
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            self::_fieldProblem('value', 'validation.invalid', $message)
        );
    }
    /**
     * The scoped node a body field names, or null when it names none.
     *
     * @param string      $classname The lowercased class name.
     * @param string      $key       The field.
     * @param object      $vars      The decoded request body.
     * @param object|null $class     The stored object on an edit, else null.
     *
     * @return string|null
     */
    public static function _referenceNode($classname, $key, $vars, $class = null)
    {
        if ('agentwake' === $classname
            && in_array($key, ['targetID', 'senderID'], true)
        ) {
            return 'host';
        }
        if ('multicastsession' === $classname && 'image' === $key) {
            return 'image';
        }
        // The column of the name compares without case.
        if ('setting' === $classname && 'value' === $key) {
            $name = null !== $class ? $class->get('name') : ($vars->name ?? '');
            return [
                'FOG_QUICKREG_IMG_ID' => 'image',
                'FOG_QUICKREG_GROUP_ASSOC' => 'group',
            ][is_scalar($name) ? strtoupper(trim((string)$name)) : ''] ?? null;
        }
        if (!isset(Route::REFERENCE_SCOPE_FIELDS[$key])) {
            return null;
        }
        // A group task keeps its group's id in hostID.
        if ('scheduledtask' === $classname && 'hostID' === $key) {
            // isset, not property_exists: _applyEditFields() skips a null
            // field, so a null isGroupTask leaves the stored flag in force.
            $isGroup = isset($vars->isGroupTask)
                ? $vars->isGroupTask
                : (null !== $class ? $class->get('isGroupTask') : 0);
            return $isGroup ? 'group' : 'host';
        }
        return Route::REFERENCE_SCOPE_FIELDS[$key];
    }
    /**
     * Refuses a body that names an object outside the caller's scope.
     *
     * 404, as for an id the caller cannot open, so the answer does not say
     * whether the object exists (TaskManagement::retryhostsPost() does the
     * same). One id out of scope refuses the whole request (#2295).
     *
     * @param string $node The scoped node.
     * @param array  $ids  The ids the body names.
     *
     * @throws \Exception 400 for a value that is not an id (bounded callers
     *                    only), 404 when any id is out of scope.
     *
     * @return void
     */
    public static function _assertReferencesInScope($node, array $ids)
    {
        foreach ($ids as $id) {
            // Empty means "no reference".
            if (null === $id || '' === $id) {
                continue;
            }
            // A caller whose scope is bounded must send a whole number: the
            // check casts to int, and a value such as 5.9 or an array would
            // be checked as one id and stored as another. A caller with no
            // bound (mayRefuseObject() false) keeps the old behavior, so an
            // admin or a site-less install sees no change.
            if (!RouteJoining::_isWholeId($id)
                && Authorization::mayRefuseObject($node)
            ) {
                throw new \Exception(
                    _('A referenced id must be a whole number.'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
            $id = (int)$id;
            if ($id > 0 && !Authorization::objectInScope($node, $id)) {
                throw new \Exception(
                    _('A referenced object does not exist.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
        }
    }
    /**
     * Refuses the object of a fixed route when the caller may not see it.
     *
     * The unversioned API gets the 403 of the generic routes. On /api/v1 the
     * route must answer as for a missing object, in its own words. Another
     * text would tell the caller that the object exists.
     *
     * @param string $class The class of the object.
     * @param int    $id    The id from the path.
     *
     * @throws RouteProblem 403 when the prefix is not /api/v1.
     *
     * @return bool True when the route must answer that nothing is there.
     */
    public static function _refuseHidden($class, $id)
    {
        if (Authorization::objectInScope($class, (int)$id)) {
            return false;
        }
        if (!Problem::$strict) {
            Authorization::assertApiObjectScope($class, (int)$id);
        }

        return true;
    }
    /**
     * Refuses a body whose hosts or groups list names an object outside the
     * caller's scope (#2295).
     *
     * For the add-only paths: create and both joins. Called before anything
     * is written, so a refusal leaves nothing half done. `groups` is the
     * host's FOG groups; storage groups come as `storagegroups`.
     *
     * @param object $vars The decoded request body.
     *
     * @throws \Exception 404 when any id is out of scope.
     *
     * @return void
     */
    public static function _assertListsInScope($vars)
    {
        if (isset($vars->hosts)) {
            self::_assertReferencesInScope('host', (array)$vars->hosts);
        }
        if (isset($vars->groups)) {
            self::_assertReferencesInScope('group', (array)$vars->groups);
        }
    }
    /**
     * Refuses a group body that gives its hosts an image outside the caller's
     * scope.
     *
     * A group stores no image: imageID is written to its hosts. An image that
     * every one of them has already is not a new reference. '' and false
     * change nothing, see _addGroupImage().
     *
     * @param object $vars  The decoded request body.
     * @param array  $hosts The ids of the hosts that get the image.
     *
     * @throws \Exception 400 or 404, as _assertReferencesInScope().
     *
     * @return void
     */
    public static function _assertGroupImageInScope($vars, array $hosts)
    {
        $image = $vars->imageID ?? '';
        if ('' === $image
            || false === $image
            || (RouteJoining::_isWholeId($image) && !Image::isNewFor((int)$image, $hosts))
        ) {
            return;
        }
        self::_assertReferencesInScope('image', [$image]);
        self::_assertEditionInScope($image);
    }
    /**
     * Refuses an edition for a host when the image that holds its WIM file is
     * outside the caller's scope (#3571).
     *
     * The answer is that of an image out of scope. An image that is not an
     * edition is not checked here.
     *
     * @param mixed $imageID The image that a host would get.
     *
     * @throws \Exception 404, as _assertReferencesInScope().
     *
     * @return void
     */
    private static function _assertEditionInScope($imageID)
    {
        self::_assertReferencesInScope('image', WimEdition::scopeImageIDs([$imageID]));
    }
    /**
     * Refuses a field that names an object outside the caller's scope, and an
     * edition for a host as _assertEditionInScope().
     *
     * @param string $classname The lowercased class of the field.
     * @param string $node      The class that the field names.
     * @param mixed  $val       The new value.
     *
     * @throws \Exception 400 or 404, as _assertReferencesInScope().
     *
     * @return void
     */
    private static function _assertFieldInScope($classname, $node, $val)
    {
        self::_assertReferencesInScope($node, [$val]);
        if ('image' === $node && in_array($classname, self::GIVES_IMAGE, true)) {
            self::_assertEditionInScope($val);
        }
    }
    /**
     * _assertEditionInScope() for an image body whose hosts list gives the
     * image to a host that does not have it.
     *
     * @param object $class     The loaded object being edited.
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     *
     * @throws \Exception 404, as _assertReferencesInScope().
     *
     * @return void
     */
    public static function _assertNewHostsOfEdition($class, $classname, $vars)
    {
        if ('image' === $classname
            && isset($vars->hosts)
            && count(array_diff((array)$vars->hosts, (array)$class->get('hosts'))) > 0
        ) {
            self::_assertEditionInScope($class->get('id'));
        }
    }
    /**
     * Refuses a unicast deploy of an edition when the edition, or the image
     * that holds its WIM file, is outside the caller's scope (#3571).
     *
     * An image that is not an edition is not checked here.
     *
     * @param Host|Group $target  What the task is for.
     * @param mixed      $typeID  The task type.
     * @param mixed      $imageID The image that a group task names.
     * @param int[]      $hostIDs The members that a group task is for.
     *
     * @throws \Exception 404, as _assertReferencesInScope().
     *
     * @return void
     */
    public static function _assertDeployInScope($target, $typeID, $imageID = 0, array $hostIDs = [])
    {
        if (!WimEdition::isUnicastDeploy(new TaskType((int)$typeID))) {
            return;
        }
        if ($target instanceof Host) {
            $imageIDs = [$target->get('imageID')];
        } elseif ((int)$imageID > 0) {
            $imageIDs = [$imageID];
        } else {
            // With no member the query is not needed.
            $imageIDs = $hostIDs ? Route::getIds('host', ['id' => $hostIDs], 'imageID') : [];
        }
        self::_assertReferencesInScope('image', WimEdition::scopeImageIDs($imageIDs));
    }
    /**
     * _assertDeployInScope() for a scheduled task, when a write gives it a
     * new image, target or type.
     *
     * The schedule runs later with no account, so the account that saves it
     * is checked. A group schedule runs on every member.
     *
     * @param object $class     The entity, after the body is applied.
     * @param string $classname The lowercased class name.
     * @param array  $before    _scheduledKey() before that; [] on a create.
     *
     * @throws \Exception 404, as _assertReferencesInScope().
     *
     * @return void
     */
    public static function _assertScheduledDeployInScope($class, $classname, array $before = [])
    {
        if ('scheduledtask' !== $classname) {
            return;
        }
        $isGroup = $class->isGroupBased();
        // The flag is read as bool: 'y' is on, but (int)'y' is 0.
        $new = [] === $before || (bool)$before['isGroupTask'] !== $isGroup;
        foreach (['taskTypeID', 'hostID', 'imageID'] as $field) {
            $new = $new || (int)$before[$field] !== (int)$class->get($field);
        }
        if (!$new) {
            return;
        }
        self::_assertDeployInScope(
            $isGroup ? $class->getGroup() : $class->getHost(),
            $class->get('taskTypeID'),
            $class->get('imageID'),
            $isGroup ? $class->getGroup()->memberHostIDs() : []
        );
    }
    /**
     * Does an edit send another value than the stored one?
     *
     * @param mixed $sent   The sent value; null when it is absent.
     * @param mixed $stored The stored value.
     *
     * @return bool
     */
    private static function _isOtherValue($sent, $stored)
    {
        return null !== $sent
            && !(is_scalar($sent) && (string)$sent === (string)$stored);
    }
    /**
     * Refuses an edit that would point a field at an object outside the
     * caller's scope (#2295).
     *
     * Runs before any field is set. A field is checked when its value
     * changes, or when the node it names changes: flipping a scheduled
     * task's isGroupTask turns the stored hostID from a group id into a
     * host id without sending hostID at all. Re-sending a stored value is
     * not a new reference. For the task of an edition (#3571) that is the
     * edition, which a read shows: the image that it stores is a new one.
     *
     * @param object $class     The loaded object being edited.
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's field definitions.
     * @param object $vars      The decoded request body.
     *
     * @throws \Exception 400 or 404, as _assertReferencesInScope().
     *
     * @return void
     */
    public static function _assertEditReferences($class, $classname, $classVars, $vars)
    {
        // A change to a row of a host out of scope is refused (#2708).
        self::_assertStoredHostInScope($class, $classname, $classVars, $vars);
        // A new image or storage group takes the stored image out of its
        // group, and primary moves its primary group, so that image is
        // checked as for a delete of the row.
        if ('imageassociation' === $classname) {
            foreach (['imageID', 'storagegroupID', 'primary'] as $key) {
                $val = $vars->$key ?? null;
                // JSON false is 0, not ''.
                $val = is_bool($val) ? (int)$val : $val;
                if (null !== $val
                    && !(is_scalar($val)
                    && (string)$val === (string)$class->get($key))
                ) {
                    self::_assertReferencesInScope('image', [$class->get('imageID')]);
                }
            }
        }
        // Another host for the task of an edition gives that host the file, so
        // it needs both images, as a new task does (#3571). A new image is
        // checked below in their place.
        if ('task' === $classname
            && WimEdition::isTask($class)
            && self::_isOtherValue($vars->hostID ?? null, $class->get('hostID'))
            && !self::_isOtherValue($vars->imageID ?? null, WimEdition::shownImageID($class))
        ) {
            self::_assertReferencesInScope('image', [$class->get('imageID'), $class->get('wimEditionID')]);
        }
        $stored = (object)[];
        foreach (array_keys($classVars['databaseFields']) as $key) {
            $node = self::_referenceNode($classname, $key, $vars, $class);
            if (null === $node) {
                continue;
            }
            $shown = RouteFieldPolicy::shownValue($classname, $class, $key);
            $val = property_exists($vars, $key)
                ? $vars->$key
                : $shown;
            if (is_scalar($val)
                && (string)$val === (string)$shown
                && $node === self::_referenceNode($classname, $key, $stored, $class)
            ) {
                continue;
            }
            self::_assertFieldInScope($classname, $node, $val);
        }
        // After the scope check above (#3392).
        $bad = [];
        foreach (array_keys($classVars['databaseFields']) as $key) {
            $isTaskTarget = 'scheduledtask' === $classname && 'hostID' === $key;
            if (!isset($vars->$key) && !$isTaskTarget) {
                continue;
            }
            $val = isset($vars->$key) ? $vars->$key : $class->get($key);
            // A task target sent back unchanged is not a new reference, even
            // when the host it named is gone.
            if ($isTaskTarget
                && is_scalar($val)
                && !is_bool($val)
                && (string)$val === (string)$class->get($key)
                && self::_referenceNode($classname, $key, $vars, $class)
                === self::_referenceNode($classname, $key, $stored, $class)
            ) {
                continue;
            }
            if (self::_refusedReference($classname, $classVars, $key, $val, $vars, $class)) {
                $bad[] = $key;
            }
        }
        self::_sendBadReferences($bad);
    }
    /**
     * Refuses an edit whose hosts or groups list adds an object outside the
     * caller's scope (#2295).
     *
     * Runs before _applyEditAssociations() writes anything: its arms add
     * snapins, printers and MACs as they go, so a check inside an arm would
     * refuse a request that has already been partly written. Only ADDED
     * members are checked. A member already stored stays, seen or not.
     *
     * @param object $class     The loaded object being edited.
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     *
     * @throws \Exception 400 or 404, as _assertReferencesInScope().
     *
     * @return void
     */
    private static function _assertEditListsInScope($class, $classname, $vars)
    {
        if ('host' === $classname && isset($vars->groups)) {
            self::_assertReferencesInScope(
                'group',
                array_diff((array)$vars->groups, (array)$class->get('groups'))
            );
        }
        if (in_array($classname, ['group', 'image', 'snapin', 'printer'], true)
            && isset($vars->hosts)
        ) {
            self::_assertReferencesInScope(
                'host',
                array_diff((array)$vars->hosts, (array)$class->get('hosts'))
            );
        }
        self::_assertNewHostsOfEdition($class, $classname, $vars);
        if ('group' === $classname) {
            self::_assertGroupImageInScope(
                $vars,
                isset($vars->hosts) ? (array)$vars->hosts : $class->targetHostIDs()
            );
        }
    }
    /**
     * The members of an association the caller may see: for an edit diff,
     * and for the related ids a narrowed read reports (#2725).
     *
     * An edit's hosts or groups list is the whole new membership, and a
     * member it leaves out is removed. A site-scoped caller cannot list a
     * member it cannot see, so without this the edit would remove every
     * hidden member. Only visible members are removed; hidden ones stay
     * (#2295).
     *
     * @param string $node    The scoped node.
     * @param array  $members The current member ids.
     *
     * @return array The member ids the caller may see.
     */
    public static function _visibleMembers($node, array $members)
    {
        $scope = Authorization::scopedObjectIDs($node);
        if (null === $scope) {
            return $members;
        }
        return array_values(
            array_intersect(
                array_map('intval', $members),
                array_map('intval', $scope)
            )
        );
    }
    /**
     * Copies the request body onto a loaded object, field by field.
     *
     * Deliberately NOT shared with create()'s loop, which looks almost
     * identical and differs in three ways that all matter: create tests
     * property_exists() so an explicit null reads as absent, passes null to
     * _refuseServerOwned() because there is no stored value to compare a
     * create against, and has no object to leave untouched. One flag
     * parameter doing those three jobs would hide exactly the distinctions
     * the comments here exist to explain.
     *
     * @param object $class     The loaded object being edited.
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's reflected variables.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    public static function _applyEditFields($class, $classname, $classVars, $vars)
    {
        // The bulk edit (_joiningUpdate()) reaches here too, so one call
        // covers every body-to-fields path of the generic routes.
        self::_signalColumnKeys($classVars, $vars);
        if ('image' === $classname && property_exists($vars, 'engine')) {
            ImagingEngine::assertValue($vars->engine);
        }
        if ('image' === $classname && property_exists($vars, 'wimCompress')) {
            ImagingEngine::assertWimCompress($vars->wimCompress);
        }
        if ('image' === $classname && property_exists($vars, 'cleanBootEntries')) {
            ImagingEngine::assertCleanBootEntries($vars->cleanBootEntries);
        }
        if ('image' === $classname && property_exists($vars, 'wimRecovery')) {
            ImagingEngine::assertWimRecovery($vars->wimRecovery);
        }
        if ('image' === $classname && property_exists($vars, 'wimFastStartupOff')) {
            ImagingEngine::assertWimFastStartupOff($vars->wimFastStartupOff);
        }
        if ('image' === $classname && property_exists($vars, 'storagePoolID')) {
            self::_assertSamePool($class, $vars->storagePoolID);
        }
        if ('image' === $classname && property_exists($vars, 'automaticStoragePool')) {
            self::_refuseAutomaticPool($vars->automaticStoragePool);
        }
        // v1: dates need a zone and booleans arrive as JSON booleans. Before
        // the checks below, which judge what is stored.
        $vars = RoutePrefixShim::_v1NormalizeBody($classVars, $vars);
        // A role's association keys write nothing here: refuse them (#2691).
        self::_refuseUnwrittenLists($classname, $vars);
        self::_normalizeFirmwareFirst($classname, $vars);
        self::_normalizeGroupFlag($classname, $vars);
        self::_acceptCertificate($classname, $vars);
        // A string that cannot fit its column is a 400, not a 500 (#2694).
        self::_assertFieldLengths($classname, $classVars, $vars);
        self::_assertListSizes($classname, $vars, $class);
        // Before any field is set (#2295).
        self::_assertSettingName($class, $classname, $vars);
        self::_assertTagKeyUnset($classname, $class->get('name'), $vars);
        self::_assertEditReferences($class, $classname, $classVars, $vars);
        // Here, not in edit(), so the bulk edit (_joiningUpdate()) is
        // checked too (#2514).
        self::_assertUserPassword($classname, $vars);
        // The bulk edit is checked too: a node edit that moves the node
        // needs a new password, as on the edit page.
        self::_assertStorageNodePassword($class, $classname, $vars);
        // Another node's address is refused here too (#2965).
        self::_assertStorageNodeAddress($class, $classname, $vars);
        // Max reboot re-runs has a fixed range (Snapin::REBOOT_RERUNS_*);
        // set() would store any value. An empty value becomes the default.
        if ('snapin' === $classname && isset($vars->rerunLimit)) {
            $vars->rerunLimit = Snapin::parseRerunLimit($vars->rerunLimit);
        }
        $serverOwned = RouteFieldPolicy::serverOwnedFields($classname);
        // A create may name these; an edit never changes them.
        $createOnly = Route::CREATE_ONLY_FIELDS[$classname] ?? [];
        // The pair that puts a host in a multicast session, before the body.
        $joinKeys = isset(Route::SESSION_FIELDS[$classname])
            ? [
                Route::SESSION_FIELDS[$classname],
                'task' === $classname ? 'hostID' : 'taskID'
            ]
            : [];
        $joined = [];
        foreach ($joinKeys as $joinKey) {
            $joined[] = (int)$class->get($joinKey);
        }
        // The loop below rewrites the column names in $classVars into keys;
        // the datetime check needs the columns as declared.
        $columnVars = $classVars;
        foreach ($classVars['databaseFields'] as &$key) {
            $key = $class->key($key);
            if ($key == 'id') {
                unset($key);
                continue;
            }
            // A field the body did not mention is left exactly as
            // loaded. It used to be re-set to its own current value,
            // which looks like a no-op and is not: set() may
            // transform, and User::set() hashes any non-override
            // write to 'password'. So every PUT to a user re-hashed
            // the stored hash and locked that account out for good.
            // save() writes only the dirty columns whose value differs from
            // the loaded row, so a skipped key is simply not written.
            if (!isset($vars->$key)) {
                unset($key);
                continue;
            }
            // A create stores the catch-all site as none (#3535), so an edit
            // that sends the same body again changes nothing.
            if ('siteID' === $key
                && in_array($key, $createOnly, true)
                && !$class->get($key)
                && RouteJoining::_isWholeId($vars->$key)
                && SiteScope::sitesInUse()
                && (int)$vars->$key === SiteScope::catchAllID()
            ) {
                unset($key);
                continue;
            }
            if (in_array($key, $serverOwned, true)
                || in_array($key, $createOnly, true)
            ) {
                RouteFieldPolicy::_refuseServerOwned($class, $key, $vars->$key, $columnVars);
                unset($key);
                continue;
            }
            // The task of an edition (#3571): its edition sent back changes
            // nothing. Every other image makes it a task of that image, also
            // the one that it stores, which save() sees as unchanged.
            if ('task' === $classname && 'imageID' === $key && WimEdition::isTask($class)) {
                if (is_scalar($vars->$key)
                    && (string)$vars->$key === (string)WimEdition::shownImageID($class)
                ) {
                    unset($key);
                    continue;
                }
                $class->clearEdition();
            }
            $class->set($key, $vars->$key);
            unset($key);
        }
        // A body that moves a task or a host into a session (#3535).
        foreach ($joinKeys as $index => $joinKey) {
            if ((int)$class->get($joinKey) !== $joined[$index]) {
                self::_assertSessionAccepts($class, $classname);
                break;
            }
        }
        // The bulk edit reaches this too.
        if ('filedeletequeue' === $classname) {
            $class->assertObjectDeletable();
        }
        if ('task' === $classname) {
            self::_settleFirmwareFlag($class, isset($vars->firmwareFirst));
        }
    }
    /**
     * Judges an edit of a task whose firmware first flag the setting
     * FOG_FIRMWARE_WITH_DEPLOY added (#3147). Nobody asked for that flag, so:
     *
     *  - an edit that leaves it alone needs no extra permission;
     *  - a 1 from a user with the Firmware Update permission makes it that
     *    person's request, which waits for the window. From another user, who
     *    may only send back what a read gave, it changes nothing. Neither does
     *    it on another type, where a person may not ask for the flag;
     *  - an edit to a type or an image that cannot have it takes it away;
     *  - turning it off needs the Firmware Update permission, as every
     *    change of the flag by a person does.
     *
     * @param object $Task the task, with the body applied
     * @param bool   $sent whether the body names firmwareFirst
     *
     * @throws \Exception 403 without the Firmware Update permission
     *
     * @return void
     */
    private static function _settleFirmwareFlag($Task, bool $sent)
    {
        if (1 !== (int)$Task->get('firmwareBySetting')) {
            return;
        }
        $may = FirmwareApproval::settingMayFlag(
            (int)$Task->get('typeID'),
            (int)$Task->get('imageID')
        );
        $on = 1 === (int)$Task->get('firmwareFirst');
        if ($may && $on) {
            if ($sent
                && TaskType::DEPLOY === (int)$Task->get('typeID')
                && Authorization::canTaskType(TaskType::FIRMWARE_UPDATE)
            ) {
                $Task->set('firmwareBySetting', 0);
            }
            return;
        }
        if ($may) {
            Authorization::assertTaskType(
                TaskType::FIRMWARE_UPDATE,
                'task',
                (int)$Task->get('id')
            );
        }
        $Task->set('firmwareFirst', 0)->set('firmwareBySetting', 0);
    }
    /**
     * Applies the association changes an edit's body asks for.
     *
     * The associations are not columns, so the databaseFields loop above
     * cannot reach them: `snapins`, `printers`, `modules`, `hosts`,
     * `groups`, `macs` and `storagegroups` each mean a join table, and each
     * class supports a different subset. This is the DIFF form -- what the
     * body names becomes the whole membership, so anything missing from it
     * is removed -- which is what makes it different from create()'s
     * add-only version and from joining()'s, and why the three are not one
     * function.
     *
     * Stays a switch, dispatched on one variable. Fifteen per-class methods
     * is the shape docs/route-listem-plan.md rejected for the column table
     * and the reasoning is unchanged here.
     *
     * $id rather than $class->get('id') for the plugin arm, which has to
     * read the STORED state rather than the object it has just mutated.
     *
     * @param object $class     The loaded object being edited.
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     * @param int    $id        The id being edited.
     *
     * @return void
     */
    private static function _applyEditAssociations($class, $classname, $vars, $id)
    {
        // Before any arm writes (#2295).
        self::_assertEditListsInScope($class, $classname, $vars);
        // Every new id looked up before anything is written (#3392).
        self::_assertListIdsExist($classname, $vars, $class);
        switch ($classname) {
            case 'host':
                // Before any write below: a MAC another host owns refuses
                // the edit with 409 and leaves the host as it was (#2763).
                if (isset($vars->macs)) {
                    $class->assertMacsFree(
                        array_diff((array)$vars->macs, $class->getMyMacs()),
                        'macs'
                    );
                }
                if (isset($vars->primac)
                    && $vars->primac != $class->get('mac')
                ) {
                    $class->assertMacsFree((array)$vars->primac, 'primac');
                }
                if (isset($vars->macs)) {
                    $macsToAdd = array_diff(
                        (array)$vars->macs,
                        $class->getMyMacs()
                    );
                    $macsToRem = array_diff(
                        $class->getMyMacs(),
                        (array)$vars->macs
                    );
                    $class
                        ->addMAC($macsToAdd)
                        ->removeMAC($macsToRem);
                }
                if (isset($vars->primac)) {
                    $oldMac = $class->get('mac');
                    if ($vars->primac != $oldMac) {
                        $class
                            ->removeMAC([$oldMac])
                            ->addMAC([$oldMac])
                            ->addPriMAC($vars->primac);

                    }
                }
                if (isset($vars->snapins)) {
                    $snapinsToAdd = array_diff(
                        (array)$vars->snapins,
                        $class->get('snapins')
                    );
                    $snapinsToRem = array_diff(
                        $class->get('snapins'),
                        (array)$vars->snapins
                    );
                    $class
                        ->removeSnapin($snapinsToRem)
                        ->addSnapin($snapinsToAdd);
                }
                if (isset($vars->printers)) {
                    $printersToAdd = array_diff(
                        (array)$vars->printers,
                        $class->get('printers')
                    );
                    $printersToRem = array_diff(
                        $class->get('printers'),
                        (array)$vars->printers
                    );
                    $class
                        ->removePrinter($printersToRem)
                        ->addPrinter($printersToAdd);
                }
                if (isset($vars->modules)) {
                    $modulesToAdd = array_diff(
                        (array)$vars->modules,
                        $class->get('modules')
                    );
                    $modulesToRem = array_diff(
                        $class->get('modules'),
                        (array)$vars->modules
                    );
                    $class
                        ->removeModule($modulesToRem)
                        ->addModule($modulesToAdd);
                }
                if (isset($vars->groups)) {
                    $groupsToAdd = array_diff(
                        (array)$vars->groups,
                        $class->get('groups')
                    );
                    // A hidden member is never removed (#2295).
                    $groupsToRem = array_diff(
                        self::_visibleMembers('group', (array)$class->get('groups')),
                        (array)$vars->groups
                    );
                    $class
                        ->removeGroup($groupsToRem)
                        ->addGroup($groupsToAdd);
                }
                break;
            case 'group':
                // The hosts first, in memory (save() writes them later), so
                // the grant check below sees the members the group will
                // hold after this request (#2384). The grants and removals
                // write at once, so nothing may refuse after them.
                if (isset($vars->hosts)) {
                    $hostsToAdd = array_diff(
                        (array)$vars->hosts,
                        $class->get('hosts')
                    );
                    // A hidden member is never removed (#2295).
                    $hostsToRem = array_diff(
                        self::_visibleMembers('host', (array)$class->get('hosts')),
                        (array)$vars->hosts
                    );
                    $class
                        ->removeHost($hostsToRem)
                        ->addHost($hostsToAdd);
                }
                self::_assertGroupGrantInScope($class, $vars);
                if (isset($vars->snapins)) {
                    $snapins = Route::getIds('snapin', false);
                    $snapinsToRem = array_diff(
                        $snapins,
                        (array)$vars->snapins
                    );
                    $class
                        ->removeSnapin($snapinsToRem)
                        ->addSnapin($vars->snapins);
                }
                if (isset($vars->printers)) {
                    $printers = Route::getIds('printer', false);
                    $printersToRem = array_diff(
                        $printers,
                        (array)$vars->printers
                    );
                    $class
                        ->removePrinter($printersToRem)
                        ->addPrinter($vars->printers);
                }
                if (isset($vars->modules)) {
                    $modules = Route::getIds('module', false);
                    $modulesToRem = array_diff(
                        $modules,
                        (array)$vars->modules
                    );
                    $class
                        ->removeModule($modulesToRem)
                        ->addModule($vars->modules);
                }
                if (isset($vars->imageID)) {
                    self::_addGroupImage($class, $vars->imageID);
                }
                break;
            case 'image':
            case 'snapin':
                if (isset($vars->hosts)) {
                    $hostsToAdd = array_diff(
                        (array)$vars->hosts,
                        $class->get('hosts')
                    );
                    // A hidden member is never removed (#2295).
                    $hostsToRem = array_diff(
                        self::_visibleMembers('host', (array)$class->get('hosts')),
                        (array)$vars->hosts
                    );
                    $class
                        ->removeHost($hostsToRem)
                        ->addHost($hostsToAdd);
                }
                if (isset($vars->storagegroups)) {
                    $storageGroups = $class->ownStorageGroups();
                    $storageGroupsToAdd = array_diff(
                        (array)$vars->storagegroups,
                        $storageGroups
                    );
                    $storageGroupsToRem = array_diff(
                        $storageGroups,
                        (array)$vars->storagegroups
                    );
                    $class
                        ->removeGroup($storageGroupsToRem)
                        ->addGroup($storageGroupsToAdd);
                }
                break;
            case 'printer':
                if (isset($vars->hosts)) {
                    $hostsToAdd = array_diff(
                        (array)$vars->hosts,
                        $class->get('hosts')
                    );
                    // A hidden member is never removed (#2295).
                    $hostsToRem = array_diff(
                        self::_visibleMembers('host', (array)$class->get('hosts')),
                        (array)$vars->hosts
                    );
                    $class
                        ->removeHost($hostsToRem)
                        ->addHost($hostsToAdd);
                }
                break;
            case 'plugin':
                // installed and schema are server-owned, but state is
                // deliberately not: activating is a plain column write
                // and doing it over the API is legitimate. What is NOT
                // legitimate is using it to switch on a plugin the
                // server refuses to run -- an installed plugin left
                // deactivated because a FOG upgrade moved past its
                // fog_max is exactly the case activationBlockers()
                // exists for, and without this it is one PUT away from
                // loading on every boot (installed=1 AND state=1 is
                // what getActivePlugins() selects on).
                //
                // Gated on the TRANSITION to active, read from the
                // stored row rather than the mutated object, for the
                // same reason _refuseServerOwned() compares values: a
                // client that reads a plugin and PUTs it back
                // unchanged is asking for nothing, and an ordinary
                // description edit on an already-active plugin must
                // not start failing the day it becomes blocked.
                if (isset($vars->state)
                    && (int)$vars->state === 1
                    && !(int)(new Plugin($id))->get('state')
                ) {
                    $blockers = Plugin::activationBlockers([(int)$id]);
                    if (count($blockers)) {
                        throw RouteProblem::message(
                            RouteRead::_blockerReasons($blockers),
                            HTTPResponseCodes::HTTP_BAD_REQUEST
                        );
                    }
                }
                break;
        }
    }
    /**
     * Refuses a printer of a type that does not load: its row would be stored
     * and read back as "No such printer" (#3392).
     *
     * @param object $class The object about to be saved.
     *
     * @return void
     */
    private static function _assertPrinterType($class)
    {
        if (!$class instanceof Printer || $class->hasKnownType()) {
            return;
        }
        $message = sprintf(
            _('config must be one of: %s'),
            implode(', ', Printer::TYPES)
        );
        throw RouteProblem::message(
            $message,
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            self::_fieldProblem('config', 'validation.invalid', $message)
        );
    }
    /**
     * Refuses an edit that leaves a required setting of a storage node empty.
     *
     * Such a node opens for an edit, so that it can be repaired (#4571). The
     * edit must fill in every empty setting, as on create. The full access rule
     * of the model goes first: a user who cannot repair the node is told so.
     *
     * @param object $class The object, with the body applied.
     *
     * @return void
     */
    public static function _assertNodeComplete($class)
    {
        if (!$class instanceof StorageNode) {
            return;
        }
        $class->assertAssignable();
        $errors = [];
        foreach ($class->emptySettings() as $field) {
            $errors[] = self::_fieldProblem(
                $field,
                'validation.required',
                _('Required database field is empty') . ': ' . $field
            )['errors'][0];
        }
        self::_sendFieldProblems($errors);
    }
    /**
     * Refuses a replication address that StorageNode::save() would refuse, so
     * the answer names the field. The full access rule of the model goes first:
     * the refusal tells that another node uses the address.
     *
     * @param object $class The object, with the body applied.
     *
     * @return void
     */
    public static function _assertReplicationAddress($class)
    {
        $error = $class instanceof StorageNode ? $class->replicationAddressRefusal() : null;
        if (null !== $error) {
            $class->assertAssignable();
            throw RouteProblem::message(
                $error,
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                self::_fieldProblem('replicationIP', 'validation.invalid', $error)
            );
        }
    }
    /**
     * Whether a row of the class has this name. A class with no name field
     * has none: exists() would build a query on an empty column, which the
     * database refuses, and in a transaction that fails the request (#3392).
     *
     * @param string $classname The lowercased class name.
     * @param string $name      The name, as the writer stores it.
     *
     * @return bool
     */
    private static function _nameExists($classname, $name)
    {
        if (!isset(RouteRead::_classVars($classname)['databaseFields']['name'])) {
            return false;
        }
        return (bool)self::getClass($classname)->getManager()->exists($name);
    }
    /**
     * Sets the image of a group's hosts for an edit or a create.
     *
     * '' and false are not ids and change nothing. The foreign key refused
     * them, so a database without that key lost the images (#3392).
     * PUT /group/join answers an error for them and does not use this.
     *
     * @param Group $class   The group.
     * @param mixed $imageID The sent value.
     *
     * @return void
     */
    private static function _addGroupImage($class, $imageID)
    {
        if ('' !== $imageID && false !== $imageID) {
            $class->addImage($imageID);
        }
    }
    /**
     * Turns a task body's firmwareFirst into int 0 or 1, or refuses it (#2457).
     *
     * Only 0, 1, '0', '1', true and false are accepted, strictly. A spelling
     * such as "01", " 1", "+1" or "1.0" would pass a string comparison as
     * not 1 and still be stored by MySQL as 1, past the tasktype.30 gate.
     * Runs before the fields are applied, so the gate reads the normalized
     * value. Other classes and bodies without the field pass through.
     *
     * @param string $classname the lowercased class name
     * @param object $vars      the decoded request body
     *
     * @throws \Exception 400 for any other value
     *
     * @return void
     */
    public static function _normalizeFirmwareFirst($classname, $vars)
    {
        if ('task' !== $classname || !property_exists($vars, 'firmwareFirst')) {
            return;
        }
        // A null is skipped by the field loops, as for every field.
        if (null === $vars->firmwareFirst) {
            return;
        }
        $flag = '' === $vars->firmwareFirst
            ? null
            : Task::normalizeFirmwareFirst($vars->firmwareFirst);
        if (null === $flag) {
            $message = _('firmwareFirst must be 0 or 1');
            throw RouteProblem::message(
                $message,
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                self::_fieldProblem('firmwareFirst', 'validation.invalid', $message)
            );
        }
        $vars->firmwareFirst = $flag;
    }
    /**
     * Turns a scheduled task body's isGroupTask into int 0 or 1, or refuses
     * it (#3697).
     *
     * Runs before every check that asks whether hostID names a host or a
     * group, so the checks judge the value that is stored. The refusal is not
     * collected with the other problems of a create: without this answer
     * hostID cannot be judged. Other classes, and bodies without the field or
     * with a null, pass through.
     *
     * @param string $classname the lowercased class name
     * @param object $vars      the decoded request body
     *
     * @throws \Exception 400 for any other value
     *
     * @return void
     */
    public static function _normalizeGroupFlag($classname, $vars)
    {
        if ('scheduledtask' !== $classname || !isset($vars->isGroupTask)) {
            return;
        }
        $flag = ScheduledTask::groupFlag($vars->isGroupTask);
        if (null === $flag) {
            $message = _('isGroupTask must be true or false');
            throw RouteProblem::message(
                $message,
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                self::_fieldProblem('isGroupTask', 'validation.invalid', $message)
            );
        }
        $vars->isGroupTask = $flag;
    }
    /**
     * Turns the null of a RouteFieldPolicy::EXPLICIT_NONE field into 0.
     *
     * For a create only. The create loop skips a null, as if the body left the
     * field out, and the field is required. Here a null is an answer, and the
     * model reads the 0 the same way. An edit ignores a null, as it does for
     * every field: only 0 changes the row. v2 is the exception, and
     * V2Entity sends the 0 itself.
     *
     * @param string $classname the class being written
     * @param object $vars      the decoded request body
     *
     * @return void
     */
    private static function _normalizeExplicitNone($classname, $vars)
    {
        foreach (RouteFieldPolicy::EXPLICIT_NONE[$classname] ?? [] as $key) {
            if (property_exists($vars, $key) && null === $vars->{$key}) {
                $vars->{$key} = 0;
            }
        }
    }
    /**
     * The lists of links the generic create and edit paths do not write.
     *
     * Class => list => the class whose route writes the link, or '' when
     * no route does. A list a GET sends back (a storage group's
     * nodes) is not here, so a client can send back what it read.
     *
     * @var array
     */
    private static $_unwrittenLists = [
        'host' => [
            'softwares' => 'softwareassociation',
            'bundles' => 'bundleassociation',
            'powermanagementtasks' => 'powermanagement',
            'certificates' => 'certificateassociation',
        ],
        // A certificate grant needs its own right, so only its own rows
        // write one (#4440).
        'group' => ['certificates' => 'groupcertificateassociation'],
        'module' => ['hosts' => 'moduleassociation'],
        'powermanagement' => ['hosts' => ''],
        'regprofile' => ['groups' => ''],
        'role' => [
            'permissions' => 'rolepermission',
            'users' => 'roleuserassociation',
            'usergroups' => 'roleusergroupassociation',
        ],
        'site' => [
            'users' => '',
            'hosts' => '',
            'groups' => '',
            'usergroups' => '',
            'grantroles' => '',
            'grantusergroups' => '',
        ],
        'software' => ['hosts' => 'softwareassociation'],
        'storagegroup' => [
            'images' => 'imageassociation',
            'snapins' => 'snapingroupassociation',
        ],
        'user' => [
            'roles' => 'roleuserassociation',
            'usergroups' => 'usergroupmember',
        ],
        'usergroup' => [
            'roles' => 'roleusergroupassociation',
            'users' => 'usergroupmember',
        ],
    ];
    /**
     * Refuse a body that carries a list of links this route does not write.
     *
     * The generic create and edit paths have no case for these keys in the
     * association switch, so they answered 200 and wrote nothing (#2691).
     * Making them write would add a second way to grant access, so the
     * generic route refuses them and names the route that does the work.
     * Runs before any write, for create and edit alike.
     *
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     *
     * @throws \Exception 400 when one of the keys is present
     *
     * @return void
     */
    public static function _refuseUnwrittenLists($classname, $vars)
    {
        foreach (self::$_unwrittenLists[$classname] ?? [] as $key => $route) {
            if (!property_exists($vars, $key)) {
                continue;
            }
            $message = '' === $route
                ? sprintf(_('%s cannot be set here. Nothing was written.'), $key)
                : sprintf(_('%1$s cannot be set here. Use the %2$s route.'), $key, $route);
            throw RouteProblem::message(
                $message,
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                self::_fieldProblem($key, 'validation.invalid', $message)
            );
        }
    }
    /**
     * Refuse a body string that is longer than its column (#2694).
     *
     * The OpenAPI document publishes maxLength for every char(N) and
     * varchar(N) column, but the server never held a client to it: strict
     * SQL mode refused the write (1406 Data too long) and the route
     * answered 500 for what is a bad value. Runs before the fields are
     * applied, for create and edit alike.
     *
     * Only a body key spelled as a property name is checked, because that is
     * the only spelling the generic routes write. A null and a non-scalar
     * value are left to the field loops. The length is counted in characters,
     * as the column counts it, not in bytes.
     *
     * An image's `format` also has a fixed range, 0 to 6 (the options of the
     * image pages); a one character column would store "9" or "x" without
     * error, so the length check alone does not cover it.
     *
     * The create passes $problems: each refused field is added to it, by
     * field, and the check goes on, so the create can name every problem in
     * one answer (#3294). Without it the first problem is answered at once.
     *
     * @param string     $classname The lowercased class name.
     * @param array      $classVars The class's reflected variables.
     * @param object     $vars      The decoded request body.
     * @param array|null $problems  Collects the problems instead, field =>
     *                              errors[] entry.
     *
     * @throws \Exception 400 for a value that does not fit
     *
     * @return void
     */
    public static function _assertFieldLengths($classname, $classVars, $vars, &$problems = null)
    {
        $collect = is_array($problems);
        $fields = (array)($classVars['databaseFields'] ?? []);
        $table = (string)($classVars['databaseTable'] ?? '');
        foreach ($fields as $property => $column) {
            if (!property_exists($vars, $property)) {
                continue;
            }
            $value = $vars->$property;
            if (null === $value || !is_scalar($value)) {
                continue;
            }
            // save() trims every string before it writes, so measure and
            // match what it would store, not the raw body value.
            $stored = is_string($value) ? trim($value) : $value;
            if ('image' === $classname && 'format' === $property) {
                // '' stays allowed: an image with no format reads back as
                // '', and a client that PUTs back what it read must not fail.
                // A whole float such as 3.0 stored '3' before, so it still
                // does.
                // Range first: (int) of INF or of a float past 2^63 is 0.
                if (is_float($value)
                    && floor($value) === $value
                    && $value >= Image::FORMAT_MIN
                    && $value <= Image::FORMAT_MAX
                ) {
                    $stored = (int)$value;
                }
                $ok = is_int($stored)
                    ? $stored >= Image::FORMAT_MIN && $stored <= Image::FORMAT_MAX
                    : is_string($stored)
                        && ('' === $stored
                            || (ctype_digit($stored)
                                && (int)$stored >= Image::FORMAT_MIN
                                && (int)$stored <= Image::FORMAT_MAX));
                if (!$ok) {
                    $message = _('format must be a number from 0 to 6');
                    if ($collect) {
                        $problems[$property] = self::_fieldProblem(
                            $property,
                            'validation.invalid',
                            $message
                        )['errors'][0];
                        continue;
                    }
                    throw RouteProblem::message(
                        $message,
                        HTTPResponseCodes::HTTP_BAD_REQUEST,
                        self::_fieldProblem($property, 'validation.invalid', $message)
                    );
                }
            }
            // The other types the database refuses (#2698), judged on the
            // value the model's set() leaves, not the raw body value. A key
            // the model's save() drops or rewrites is not stored as sent,
            // so it is not judged here.
            $problem = in_array(
                $property,
                Route::SAVE_REWRITES[$classname] ?? [],
                true
            ) ? '' : self::_columnValueProblem(
                $property,
                $table,
                (string)$column,
                self::_valueAfterSet($classname, $property, $value, $stored),
                $classVars
            );
            if ('' !== $problem) {
                if ($collect) {
                    $problems[$property] = self::_fieldProblem(
                        $property,
                        'validation.invalid',
                        $problem
                    )['errors'][0];
                    continue;
                }
                throw RouteProblem::message(
                    $problem,
                    HTTPResponseCodes::HTTP_BAD_REQUEST,
                    self::_fieldProblem($property, 'validation.invalid', $problem)
                );
            }
            if (preg_match(
                '/^(?:var)?char\((\d+)\)/i',
                self::columnType($table, (string)$column),
                $m
            )) {
                $max = (int)$m[1];
            } else {
                // A sealed column grew to TEXT (#3156), but the API keeps
                // the limit of the plain value the column held before.
                $max = StoredSecret::plainLimit($table, (string)$column);
                if ($max < 1) {
                    continue;
                }
            }
            if (mb_strlen((string)$stored, 'UTF-8') <= $max) {
                continue;
            }
            $message = sprintf(
                _('%1$s is longer than %2$d characters'),
                $property,
                $max
            );
            if ($collect) {
                $problems[$property] = self::_fieldProblem(
                    $property,
                    'validation.invalid',
                    $message
                )['errors'][0];
                continue;
            }
            throw RouteProblem::message(
                $message,
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                self::_fieldProblem($property, 'validation.invalid', $message)
            );
        }
    }
    /**
     * The value the model will store for a body key, or $stored.
     *
     * Some models change a value in set(): User hashes a password and Task
     * turns a 10-digit epoch into a date. The column checks must judge that
     * result, not the raw body value. A scratch object with no id takes the
     * set(); a set() that throws leaves the trimmed raw value.
     *
     * @param string $classname The lowercased class name.
     * @param string $property  The body key.
     * @param mixed  $value     The scalar body value.
     * @param mixed  $stored    The trimmed body value.
     *
     * @return mixed
     */
    private static function _valueAfterSet($classname, $property, $value, $stored)
    {
        try {
            $scratch = self::getClass($classname);
            $scratch->set($property, $value);
            $after = $scratch->get($property);
        } catch (\Throwable $e) {
            // Deliberate: the real set() later in this request throws the
            // same error and answers it. This check only judges what set()
            // would leave, so it falls back to the raw value.
            return $stored;
        }
        if (!is_scalar($after) || false === $after) {
            return $stored;
        }

        return is_string($after) ? trim($after) : $after;
    }
    /**
     * Why the database would refuse this value for its column, or '' (#2698).
     *
     * The same manifest question as the length check, for the other types:
     * an integer out of range or not a number, an enum outside its list, a
     * date that is not one, a text over its byte limit, and a 4-byte
     * character in a utf8mb3 column. Strict SQL mode refuses each of these
     * and the route answered 500 for a bad value. A value the ORM already
     * turns into a valid one is left alone: '' (save() writes NULL, 0 or the
     * first enum member for it), and a non-number in a key that ends in "id"
     * (save() writes NULL or 0 for it).
     *
     * @param string $property  The body key.
     * @param string $table     The database table.
     * @param string $column    The database column.
     * @param mixed  $stored    The value the model will store (trimmed).
     * @param array  $classVars The class's reflected variables.
     *
     * @return string the problem, naming the field, or ''
     */
    private static function _columnValueProblem(
        $property,
        $table,
        $column,
        $stored,
        $classVars
    ) {
        $type = self::columnType($table, $column);
        // The type name is parsed once: the helpers take its parts.
        if (!preg_match('/^\w+/', $type, $m)) {
            return '';
        }
        $kind = strtolower($m[0]);
        $intSizes = ['tinyint' => 'tiny', 'smallint' => 'small', 'mediumint' => 'medium', 'int' => '', 'bigint' => 'big'];
        if (isset($intSizes[$kind])) {
            return self::_intProblem(
                $property,
                $intSizes[$kind],
                (bool)preg_match('/\bunsigned\b/i', $type),
                $stored,
                (array)($classVars['databaseFieldsNotInt'] ?? [])
            );
        }
        if (in_array($kind, ['date', 'datetime', 'timestamp'], true)) {
            // createdTime falls back to now() in save() when it is not a date.
            return 'createdTime' === $property
                ? ''
                : self::_dateProblem($property, $kind, $stored);
        }
        if (!in_array($kind, ['enum', 'char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext'], true)) {
            return '';
        }
        if ('enum' === $kind) {
            $problem = self::_enumProblem($property, $type, $stored);
        } else {
            $problem = self::_textBytesProblem($property, $kind, $stored);
        }
        if ('' !== $problem) {
            return $problem;
        }
        // A 4-byte character needs utf8mb4. Counted by lead byte, as the
        // column refuses it, so a body string with one fails here and not as
        // an incorrect string value (error 1366).
        if (is_string($stored)
            && preg_match('/[\xF0-\xF4]/', $stored)
            && in_array(self::columnCharset($table, $column), ['utf8', 'utf8mb3'], true)
        ) {
            return sprintf(
                _('%s contains a character this field cannot store'),
                $property
            );
        }

        return '';
    }
    /**
     * An integer column's problem with a value, or ''.
     *
     * @param string $property The body key.
     * @param string $size     tiny, small, medium, big or ''.
     * @param bool   $unsigned Whether the column is unsigned.
     * @param mixed  $stored   The value as save() would store it.
     * @param array  $notInt   The model's keys that end in "id" and are strings.
     *
     * @return string
     */
    private static function _intProblem($property, $size, $unsigned, $stored, $notInt)
    {
        if (is_bool($stored) || '' === $stored) {
            return '';
        }
        $lower = strtolower($property);
        if ('id' === $lower) {
            // save() keeps a positive integer and leaves the column out
            // for anything else.
            return '';
        }
        if ('id' === substr($lower, -2) && !in_array($property, $notInt, true)) {
            // save() turns anything but an integer of 1 or more into NULL or
            // 0, so only an integer can be out of range. Mirrors the "id"
            // key rule in FOGController::save(); change both together.
            $whole = filter_var($stored, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (false === $whole) {
                return '';
            }
            $stored = (string)$whole;
        }
        // [max, |min|, unsigned max] of each size, as digits: bigint is past
        // PHP's int.
        $limits = [
            'tiny' => ['127', '128', '255'],
            'small' => ['32767', '32768', '65535'],
            'medium' => ['8388607', '8388608', '16777215'],
            '' => ['2147483647', '2147483648', '4294967295'],
            'big' => ['9223372036854775807', '9223372036854775808', '18446744073709551615'],
        ][$size];
        $max = $unsigned ? $limits[2] : $limits[0];
        // Built only for a refusal: most values fit.
        $message = function () use ($property, $unsigned, $limits, $max) {
            return sprintf(
                _('%1$s must be a whole number from %2$s to %3$s'),
                $property,
                $unsigned ? '0' : '-' . $limits[1],
                $max
            );
        };
        if (is_float($stored) || (is_string($stored) && !preg_match('/^[+-]?\d+$/', $stored))) {
            // The server rounds a numeric string such as '3.5' or '1e3'
            // and refuses a non-number.
            if (!is_numeric($stored) || !is_finite((float)$stored)) {
                return $message();
            }
            $rounded = round((float)$stored);
            $low = $unsigned ? 0.0 : -(float)$limits[1];

            return $rounded > (float)$max || $rounded < $low ? $message() : '';
        }
        $digits = (string)$stored;
        $negative = '-' === $digits[0];
        $digits = ltrim($digits, '+-');
        $digits = ltrim($digits, '0');
        if ('' === $digits) {
            $digits = '0';
            $negative = false;
        }
        $bound = $negative ? $limits[1] : $max;
        $fits = strlen($digits) !== strlen($bound)
            ? strlen($digits) < strlen($bound)
            : strcmp($digits, $bound) <= 0;
        if ($negative && $unsigned) {
            $fits = false;
        }

        return $fits ? '' : $message();
    }
    /**
     * A date column's problem with a value, or ''.
     *
     * Refuses only what strict SQL mode is known to refuse: a value with no
     * digit, and the canonical Y-m-d[ H:i:s] spelling naming a day or time
     * that does not exist (or a timestamp before 1970). Every other spelling
     * goes to the database, which reads many more forms than a pattern here
     * can list (any punctuation, compact digits, two-digit years). A
     * spelling the database refuses still answers 500, as before. A zero
     * date passes: the server stores it. '' passes: save() writes NULL.
     *
     * @param string $property The body key.
     * @param string $kind     date, datetime or timestamp.
     * @param mixed  $stored   The value as save() would store it.
     *
     * @return string
     */
    private static function _dateProblem($property, $kind, $stored)
    {
        $text = trim((string)$stored);
        if ('' === $text) {
            return '';
        }
        $ok = true;
        if (!preg_match('/\d/', $text)) {
            $ok = false;
        } elseif (preg_match(
            '/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}):(\d{2})(?:\.\d+)?)?$/',
            $text,
            $m
        )) {
            $year = (int)$m[1];
            $month = (int)$m[2];
            $day = (int)$m[3];
            $zero = 0 === $year && 0 === $month && 0 === $day;
            $ok = ($zero || ($month <= 12 && $day <= 31
                    && (0 === $month || 0 === $day || checkdate($month, $day, $year))))
                && (int)($m[4] ?? 0) <= 23
                && (int)($m[5] ?? 0) <= 59
                && (int)($m[6] ?? 0) <= 59
                && ('timestamp' !== $kind || $zero || $year >= 1970);
        }
        if ($ok) {
            return '';
        }

        return sprintf(_('%1$s is not a valid %2$s'), $property, $kind);
    }
    /**
     * An enum column's problem with a value, or ''.
     *
     * The server matches a member without regard to case or trailing
     * spaces, and takes a number from 1 to the member count as its position.
     * '' passes: save() writes the first member for it.
     *
     * @param string $property The body key.
     * @param string $type     The column type from the manifest.
     * @param mixed  $stored   The value as save() would store it.
     *
     * @return string
     */
    private static function _enumProblem($property, $type, $stored)
    {
        $text = trim((string)$stored);
        if ('' === $text
            || !preg_match("/^enum\\s*\\(\\s*((?:'(?:[^']|'')*'\\s*,?\\s*)+)\\)/i", $type, $list)
            || !preg_match_all("/'((?:[^']|'')*)'/", $list[1], $members)
        ) {
            return '';
        }
        $names = [];
        foreach ($members[1] as $member) {
            $names[] = mb_strtolower(rtrim(str_replace("''", "'", $member)), 'UTF-8');
        }
        if (in_array(mb_strtolower($text, 'UTF-8'), $names, true)
            || (ctype_digit($text) && (int)$text >= 1 && (int)$text <= count($names))
        ) {
            return '';
        }

        return sprintf(
            _('%1$s must be one of: %2$s'),
            $property,
            implode(', ', $names)
        );
    }
    /**
     * A text column's problem with a value's length in bytes, or ''.
     *
     * Only text, mediumtext and longtext have a byte limit; char and varchar
     * are counted in characters by the check above.
     *
     * @param string $property The body key.
     * @param string $kind     The lowercased column type name.
     * @param mixed  $stored   The value as save() would store it.
     *
     * @return string
     */
    private static function _textBytesProblem($property, $kind, $stored)
    {
        $limits = self::TEXT_BYTES;
        if (!isset($limits[$kind]) || strlen((string)$stored) <= $limits[$kind]) {
            return '';
        }

        return sprintf(
            _('%1$s is longer than %2$d bytes'),
            $property,
            $limits[$kind]
        );
    }
    /**
     * Refuse a task or scheduled task row of a type the user may not start.
     *
     * The generic create and update routes write these rows directly, so
     * without this a role could schedule a Deploy and then edit its type
     * into a wipe. Other classes pass through.
     *
     * A task row that sets firmwareFirst to '1' (#2457) also needs the
     * Firmware Update permission, tasktype.30, and must be a Deploy: the
     * flag on any other type is refused with 400, as a bad field value is.
     * A flag that FOG_FIRMWARE_WITH_DEPLOY set needs neither (#3147);
     * _settleFirmwareFlag() judges an edit of it.
     *
     * @param object $class     the entity being written
     * @param string $classname the lowercased class name
     *
     * @throws \Exception code 403 when the type is not permitted
     *
     * @return void
     */
    public static function _assertTaskTypeOf($class, $classname)
    {
        $fields = ['task' => 'typeID', 'scheduledtask' => 'taskTypeID'];
        if (!isset($fields[$classname])) {
            return;
        }
        Authorization::assertTaskType(
            $class->get($fields[$classname]),
            $classname,
            (int)$class->get('id')
        );
        if ('task' === $classname
            && 1 === (int)$class->get('firmwareFirst')
            && 1 !== (int)$class->get('firmwareBySetting')
        ) {
            self::_assertFirmwareFirstFor(
                $class->get('typeID'),
                $classname,
                (int)$class->get('id')
            );
        }
    }
    /**
     * What a task or a scheduled task would capture: its type, and its image
     * or host. For a task also whether it is active, and its storage node.
     * Read before the body is applied, for _assertCaptureAllowed().
     *
     * @param object $class     the entity
     * @param string $classname the lowercased class name
     *
     * @return array [] for another class
     */
    public static function _captureKey($class, $classname)
    {
        $fields = [
            'task' => ['typeID', 'imageID'],
            'scheduledtask' => ['taskTypeID', 'hostID', 'isGroupTask']
        ];
        $key = [];
        foreach ($fields[$classname] ?? [] as $field) {
            $key[$field] = (int)$class->get($field);
        }
        if ('task' === $classname) {
            $key['active'] = in_array(
                (int)$class->get('stateID'),
                array_merge(self::getQueuedStates(), [self::getProgressState()])
            );
            $key['storagenodeID'] = (int)$class->get('storagenodeID');
        }
        return $key;
    }
    /**
     * Refuse a write that makes a task a capture of a protected image.
     *
     * createImagePackage() refuses such a task, so an edit must not make one
     * either, or make a finished one active again. An edit that leaves the
     * type and the image alone and does not do that passes: a capture that
     * was queued before the image was protected goes on, and any task can be
     * finished or canceled. A scheduled task has the check the host page has
     * when it schedules one; a group schedule is refused when it runs. With
     * no such host or image there is nothing to check: the other checks of
     * the write answer that.
     *
     * An edit pins no storage pool on a task, so it cannot make a capture of
     * an image that is on a pool of the task's node either, or move one to
     * such a node (#3128). A task with no node gets that check when it boots.
     *
     * @param object $class     the entity, after the body is applied
     * @param string $classname the lowercased class name
     * @param array  $before    _captureKey() before that; [] on a create
     *
     * @throws ImageProtected code 400
     * @throws \FOG\Exception\DeployRefused code 400, for the task of an edition
     *                                      and for a storage pool
     *
     * @return void
     */
    public static function _assertCaptureAllowed($class, $classname, $before)
    {
        $after = self::_captureKey($class, $classname);
        $nodeID = $after['storagenodeID'] ?? 0;
        $moved = ($after['active'] ?? false) && $nodeID !== ($before['storagenodeID'] ?? 0);
        unset($after['storagenodeID'], $before['storagenodeID']);
        // Free: nothing changed, or an active task was finished or canceled
        // and nothing else changed ($before is $after, but active).
        $same = $before == $after || $before == ['active' => true] + $after;
        if ($same && !$moved) {
            return;
        }
        $scheduled = 'scheduledtask' === $classname;
        $type = new TaskType((int)$class->get($scheduled ? 'taskTypeID' : 'typeID'));
        if (!$scheduled && !$same) {
            // Before the check of the image: the task of an edition stores
            // another image, and the caller may not see that one (#3571).
            WimEdition::assertTaskType($class, $type);
        }
        if (!$type->isCapture() || ($scheduled && $class->isGroupBased())) {
            return;
        }
        // By id: getImage() of a host that does not exist is no object.
        $imageID = $scheduled
            ? (new Host((int)$class->get('hostID')))->get('imageID')
            : $class->get('imageID');
        $Image = new Image((int)$imageID);
        if (!$same) {
            $Image->assertCapturable();
        }
        // Task::save() keeps the node and the image of a task with a pin.
        if ($nodeID > 0 && !(int)$class->get('capturePathID')) {
            StoragePaths::assertCaptureStore($Image, new StorageNode($nodeID), 0);
        }
    }
    /**
     * What a multicast session sends: its image, and the storage group whose
     * master sends it when no site node does. Read before the body is
     * applied, for _assertSessionVerified().
     *
     * @param object $class     the entity
     * @param string $classname the lowercased class name
     *
     * @return array the two ids; [] for another class
     */
    public static function _sessionKey($class, $classname)
    {
        if ('multicastsession' !== $classname) {
            return [];
        }
        // The id that save() stores: the first entry of a list, and trimmed
        // text. The object that a read embeds is no id: a cast makes it 1.
        $image = $class->get('image');
        if (is_array($image)) {
            $image = $image[0] ?? '';
        }
        $image = is_scalar($image) ? trim((string)$image) : '';
        return [
            is_numeric($image) ? (int)$image : 0,
            (int)$class->get('storagegroupID')
        ];
    }
    /**
     * Refuse a multicast session whose image is not verified on the node that
     * sends it, under the deploy policy Require Verified (#4643).
     *
     * The sender would refuse such a session on each pass. An edit that
     * leaves the image and the storage group alone passes, so a waiting
     * session can still be canceled. A session with no image has nothing to
     * check, and the save answers a storage group that does not exist. The
     * policy does not cover a session of an archived generation.
     *
     * @param object $class     the entity, after the body is applied
     * @param string $classname the lowercased class name
     * @param array  $before    _sessionKey() before that; [] on a create
     *
     * @throws \FOG\Exception\DeployRefused when the copy is not verified
     * @throws \Exception when the storage group has no node
     *
     * @return void
     */
    public static function _assertSessionVerified($class, $classname, $before)
    {
        $after = self::_sessionKey($class, $classname);
        // The policy before the node: the master lookup probes the nodes.
        if ($before === $after || null !== $class->archiveGeneration() || !DeployPolicy::isRequired()) {
            return;
        }
        list($imageID, $groupID) = $after;
        $Image = new Image($imageID);
        $StorageGroup = new StorageGroup($groupID);
        if (!$Image->isValid() || !$StorageGroup->isValid()) {
            return;
        }
        DeployPolicy::assertSessionVerified(
            $Image,
            $class->siteNode() ?: $StorageGroup->getMasterStorageNode()
        );
    }
    /**
     * The stored firmware policy of a hardware model, read before the body is
     * applied, for _assertFirmwarePolicyOf().
     *
     * @param object $class     the entity, before the body is applied
     * @param string $classname the lowercased class name
     *
     * @return string the stored policy; '' for another class
     */
    public static function _firmwarePolicyBefore($class, $classname)
    {
        return 'hardwaremodel' === $classname
            ? (string)$class->get('firmwarePolicy')
            : '';
    }
    /**
     * Refuse a change of a hardware model's firmware policy without
     * firmware.approve (#2651, ADR 0057).
     *
     * hardwaremodel.edit alone may rename a model or change its description,
     * but a policy decides which firmware a host flashes, so changing it also
     * needs firmware.approve. The check fires only when the value differs from
     * the stored one, so a PUT that repeats the value passes. A create is
     * compared with '' (use the global setting), so a create with '' needs
     * nothing extra. The refusal is a 403 with a DENIED audit row, written by
     * Authorization::assertPermission(). Other classes pass through.
     *
     * @param object $class     the entity, after the body is applied
     * @param string $classname the lowercased class name
     * @param string $before    the value _firmwarePolicyBefore() read; '' on
     *                          a create
     *
     * @throws \Exception code 403 when the value changed and the user lacks
     *                    firmware.approve
     *
     * @return void
     */
    public static function _assertFirmwarePolicyOf($class, $classname, $before)
    {
        if ('hardwaremodel' !== $classname
            || (string)$class->get('firmwarePolicy') === (string)$before
        ) {
            return;
        }
        Authorization::assertPermission(
            'firmware.approve',
            _('You do not have permission to change a firmware policy.')
        );
    }
    /**
     * Refuse firmwareFirst on a type other than Deploy, or without tasktype.30.
     *
     * The one gate for every route that accepts the flag (#2457): the
     * generic task routes and the host and group task routes.
     *
     * @param mixed  $typeID    the task type id
     * @param string $classname the lowercased class name, for the audit row
     * @param int    $id        the entity id, for the audit row
     *
     * @throws \Exception 400 for a type other than Deploy, 403 without
     *                    the Firmware Update permission
     *
     * @return void
     */
    public static function _assertFirmwareFirstFor($typeID, $classname, $id)
    {
        if (TaskType::DEPLOY !== (int)$typeID) {
            $message = _('firmwareFirst applies only to a Deploy task');
            throw RouteProblem::message(
                $message,
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                self::_fieldProblem('firmwareFirst', 'validation.invalid', $message)
            );
        }
        Authorization::assertTaskType(
            TaskType::FIRMWARE_UPDATE,
            $classname,
            $id
        );
    }
    /**
     * Refuse an active scheduled group multicast whose hosts use two or more
     * storage groups (#2313).
     *
     * A schedule has nobody to confirm a split, so the scheduler would skip it
     * at every run. The body field splitByStorageGroup does not apply here.
     * Throws a RouteProblem, so this either returns
     * having found nothing wrong or does not return at all. Other classes, a
     * host schedule, and an inactive row pass through.
     *
     * @param object $class     the entity being written
     * @param string $classname the lowercased class name
     *
     * @return void
     */
    public static function _assertScheduledMulticastOneGroup($class, $classname)
    {
        if ('scheduledtask' !== $classname
            || !$class->isGroupBased()
            || !$class->isActive()
            || !$class->isMulticast()
        ) {
            return;
        }
        try {
            $class->getGroup()->assertScheduledMulticastUsesOneGroup(
                Route::getItem('tasktype', $class->get('taskTypeID')),
                (int)$class->get('imageID')
            );
        } catch (MulticastSplitRequired $e) {
            throw RouteProblem::message(
                $e->getMessage(),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
    }
    /**
     * Refuse a scheduled group task for a group with a member outside the
     * user's sites (#2384).
     *
     * The task runs later on every member, with no user. A host schedule and
     * other classes pass through.
     *
     * @param object $class     the entity being written
     * @param string $classname the lowercased class name
     *
     * @throws \Exception code 403 when a member is outside the user's sites
     *
     * @return void
     */
    private static function _assertScheduledGroupInScope($class, $classname)
    {
        if ('scheduledtask' !== $classname || !$class->isGroupBased()) {
            return;
        }
        $class->getGroup()->assertScheduleInScope();
    }
    /**
     * Every field of a scheduled task, as text, to tell what an edit changed.
     *
     * @param object $class     the entity
     * @param string $classname the lowercased class name
     * @param array  $classVars the reflected class variables
     *
     * @return array field => value, or [] for another class
     */
    public static function _scheduledKey($class, $classname, array $classVars)
    {
        if ('scheduledtask' !== $classname) {
            return [];
        }
        $key = [];
        foreach (array_keys($classVars['databaseFields']) as $field) {
            $key[$field] = (string)$class->get($field);
        }
        return $key;
    }
    /**
     * Refuse a scheduled task edit that changes what a mixed group's task
     * does (#2384).
     *
     * The task runs later on every member, with no user. On a group task
     * for a group with a member outside the user's sites (the stored group
     * or the one the edit names), an edit passes only when every changed
     * field is the name or the description. Any other change is refused with
     * 403 and the #2384 message, and writes nothing: isActive in either
     * direction, the schedule fields, the type, the image, the task
     * parameters, hostID and isGroupTask. A group that is empty, deleted or
     * unloadable counts as mixed for a bounded caller. A field sent with its
     * stored value is not a change. A task that touches no group, and a
     * caller with no bound, pass.
     *
     * @param object $class     the entity, after the body is applied
     * @param string $classname the lowercased class name
     * @param array  $classVars the reflected class variables
     * @param array  $before    _scheduledKey() before the body was applied
     *
     * @throws \Exception code 403 when a mixed group's task changes a field
     *                    other than name or description
     *
     * @return void
     */
    public static function _assertScheduledEditInScope(
        $class,
        $classname,
        array $classVars,
        array $before
    ) {
        $now = self::_scheduledKey($class, $classname, $classVars);
        if ([] === $now) {
            return;
        }
        $changed = false;
        foreach ($now as $field => $value) {
            if (($before[$field] ?? null) !== $value
                && !in_array($field, ['name', 'description'], true)
            ) {
                $changed = true;
                break;
            }
        }
        if (!$changed) {
            return;
        }
        // A caller with no bound is not judged.
        if (null === Authorization::scopedObjectIDs('host')) {
            return;
        }
        // The stored group counts as well as the one the edit names: moving
        // a mixed group's task to another group is a change to it.
        $groups = [];
        if ($class->isGroupBased()) {
            $groups[] = (int)$class->get('hostID');
        }
        if (!empty($before['isGroupTask'])) {
            $groups[] = (int)($before['hostID'] ?? 0);
        }
        foreach ($groups as $groupID) {
            $group = new Group($groupID);
            // A group that is empty, deleted or unloadable cannot be shown
            // to be in scope, so it counts as mixed (as _rowHosts() does).
            if ($group->isValid() && [] !== $group->memberHostIDs()
                && !$group->hasMembersOutsideScope()
            ) {
                continue;
            }
            throw new \Exception(
                $group->scheduleRefusalMessage(),
                HTTPResponseCodes::HTTP_FORBIDDEN
            );
        }
    }
    /**
     * Whether a class is a group-keyed grant row (GRANT_CLASS_FIELDS).
     *
     * @param string $classname the lowercased class name
     *
     * @return bool
     */
    public static function _isGroupGrantClass($classname)
    {
        return 'group' === (Route::GRANT_CLASS_FIELDS[$classname][0] ?? null);
    }
    /**
     * The group and item a group-keyed grant row names.
     *
     * @param object $class     the entity
     * @param string $classname the lowercased class name
     *
     * @return array [groupID, item id], or [] for another class
     */
    public static function _groupGrantKey($class, $classname)
    {
        if (!self::_isGroupGrantClass($classname)) {
            return [];
        }
        $spec = Route::GRANT_CLASS_FIELDS[$classname];
        return [
            (int)$class->get($spec[1]),
            (int)$class->get($spec[2])
        ];
    }
    /**
     * Refuse a group grant on a group with a member outside the user's
     * sites (#2384).
     *
     * Only a row that names a group or item it did not name before is a
     * new grant. An edit that keeps both (sequence, state) only orders or
     * flags a grant that exists, and passes. A changed key is also refused
     * when the STORED group has a member outside the sites (#2708), and
     * answers 404 first when the stored group is outside the user's group
     * scope, so a hidden group is never confirmed (#2727). Other classes
     * pass through.
     *
     * @param object $class     the entity being written
     * @param string $classname the lowercased class name
     * @param array  $before    _groupGrantKey() before the edit, or []
     *
     * @throws \Exception code 404 when the stored group is outside the
     *                    user's group scope, or 403 when a member is
     *                    outside the user's sites
     *
     * @return void
     */
    public static function _assertGroupGrantRowInScope(
        $class,
        $classname,
        array $before = []
    ) {
        $key = self::_groupGrantKey($class, $classname);
        if ([] === $key) {
            return;
        }
        // An edit that keeps the key (sequence, state) still writes a grant
        // of its stored group, so a group outside the caller's group scope is
        // a 404 here too (#2727). A mixed group in scope passes, as before.
        if ($key === $before) {
            if ($before[0] > 0) {
                (new Group($before[0]))->assertVisibleInScope();
            }
            return;
        }
        // A changed key also takes the row off its STORED group: moving a
        // grant off a group with an outside member, or swapping its item,
        // is refused with the same 403 (#2708).
        // A group outside the caller's group scope is a 404 first, so a
        // hidden group is not confirmed by the 403 (#2727).
        if ([] !== $before && $before[0] > 0) {
            $stored = new Group($before[0]);
            $stored->assertVisibleInScope();
            $stored->assertGrantInScope();
        }
        (new Group($key[0]))->assertNewGrantInScope(
            $classname,
            Route::GRANT_CLASS_FIELDS[$classname][2],
            [$key[1]]
        );
    }
    /**
     * The bundle, type and item a bundleitem row names (#2707).
     *
     * The key is never the row id: an edit that re-points any of the three
     * is a new item, so it cannot pass as a re-save.
     *
     * @param object $class     the entity
     * @param string $classname the lowercased class name
     *
     * @return array [bundleID, type, itemID], or [] for another class
     */
    public static function _bundleItemKey($class, $classname)
    {
        if ('bundleitem' !== $classname) {
            return [];
        }
        return [
            (int)$class->get('bundleID'),
            (string)$class->get('type'),
            (int)$class->get('itemID')
        ];
    }
    /**
     * Refuse a new bundle item when a grantor of the bundle reaches a host
     * outside the user's sites (#2707).
     *
     * Only a row whose key differs from the key before the edit is a new
     * item. A state or sequence change on a held item passes. After a
     * re-point of bundleID the check runs on the NEW bundle (key[0] after).
     * Other classes pass through.
     *
     * @param object $class     the entity being written
     * @param string $classname the lowercased class name
     * @param array  $before    _bundleItemKey() before the edit, or []
     *
     * @throws \Exception code 403 when a grantor is outside the user's sites
     *
     * @return void
     */
    public static function _assertBundleItemGrantInScope(
        $class,
        $classname,
        array $before = []
    ) {
        if ('bundleitem' === $classname) {
            // The raw ids, before the key casts them: see
            // Bundle::assertWholeIds().
            Bundle::assertWholeIds(
                [$class->get('bundleID'), $class->get('itemID')]
            );
        }
        $key = self::_bundleItemKey($class, $classname);
        // An edit of a held row (a state, a sequence, a re-point) changes
        // what every grantor's hosts get: refuse it for the bundle the row
        // was in, even when its key did not change.
        if ([] !== $before) {
            (new Bundle($before[0]))->assertItemsChangeable();
        }
        if ([] === $key || $key === $before) {
            return;
        }
        (new Bundle($key[0]))->assertNewItemInScope($key[1], $key[2]);
    }
    /**
     * The group and bundle a groupbundleassociation row names (#2707).
     *
     * @param object $class     the entity
     * @param string $classname the lowercased class name
     *
     * @return array [groupID, bundleID], or [] for another class
     */
    public static function _groupBundleKey($class, $classname)
    {
        if ('groupbundleassociation' !== $classname) {
            return [];
        }
        return [
            (int)$class->get('groupID'),
            (int)$class->get('bundleID')
        ];
    }
    /**
     * Refuse a bundle grant on a group with a member outside the user's
     * sites (#2707), as _assertGroupGrantRowInScope() does for the other
     * group grant classes.
     *
     * @param object $class     the entity being written
     * @param string $classname the lowercased class name
     * @param array  $before    _groupBundleKey() before the edit, or []
     *
     * @throws \Exception code 403 when a member is outside the user's sites
     *
     * @return void
     */
    public static function _assertGroupBundleGrantInScope(
        $class,
        $classname,
        array $before = []
    ) {
        // Any write to a model grant, a create, an edit or a mass edit, is
        // refused to a bounded caller and to one without both edit rights
        // (#3178). The ids are whole numbers or the request is a 400.
        if ('hardwaremodelbundleassociation' === $classname) {
            HardwareModelBundleAssociation::assertChangeable();
            HardwareModelBundleAssociation::assertWholeIds(
                [
                    $class->get('modelID'),
                    $class->get('bundleID'),
                    $class->get('osID')
                ]
            );
            return;
        }
        // The images of a hardware model (#3584): the same rule.
        if ('hardwaremodelimageassociation' === $classname) {
            HardwareModelImageAssociation::assertChangeable();
            HardwareModelImageAssociation::assertWholeIds(
                [$class->get('modelID'), $class->get('imageID')]
            );
            return;
        }
        // A rule or an alias makes models match more machines (#3584).
        if ('hardwaremodelrule' === $classname) {
            HardwareModelRule::assertWritable(
                $class->get('modelID'),
                $class->get('manufacturerID')
            );
            return;
        }
        if ('hardwaremanufactureralias' === $classname) {
            HardwareManufacturerAlias::assertWritable($class->get('manufacturerID'));
            return;
        }
        if ('hardwaremanufacturer' === $classname) {
            HardwareManufacturer::assertRenamable($class->get('id'), $class->get('name'));
            return;
        }
        if ('groupbundleassociation' === $classname) {
            // The raw id, before the key casts it: see
            // Bundle::assertWholeIds().
            Bundle::assertWholeIds([$class->get('bundleID')]);
        }
        $key = self::_groupBundleKey($class, $classname);
        if ([] === $key || $key === $before) {
            return;
        }
        // A re-point leaves the STORED group: judge it as an unlink, so the
        // lock cannot be shed by moving a grant off an outside group.
        if ([] !== $before) {
            (new Group($before[0]))->assertUnlinkInScope();
        }
        (new Group($key[0]))->assertNewGrantInScope(
            'groupbundleassociation',
            'bundleID',
            [$key[1]]
        );
    }
    /**
     * Refuses a grant row whose owner or item id is not a whole number (#2708).
     *
     * The key compare of _assertGroupGrantRowInScope() casts to int, so
     * "5.6" would be checked as item 5. The model's required-id check
     * already refuses "5.6" at save (500, no row), so this is not an open
     * path. This 400 is a clean refusal earlier, with the same rule and
     * message as _assertReferencesInScope(). A caller with no bound keeps
     * the old behavior. Runs on the body, before any key compare.
     *
     * @param string $classname the lowercased class name
     * @param object $vars      the decoded request body
     *
     * @throws \Exception 400 when an id is not a whole number
     *
     * @return void
     */
    public static function _assertGrantIdsWhole($classname, $vars)
    {
        if (!isset(Route::GRANT_CLASS_FIELDS[$classname])) {
            return;
        }
        $spec = Route::GRANT_CLASS_FIELDS[$classname];
        if (null === Authorization::scopedObjectIDs($spec[0])) {
            return;
        }
        foreach ([$spec[1], $spec[2]] as $field) {
            if (null === $field || !property_exists($vars, $field)) {
                continue;
            }
            $id = $vars->$field;
            if (null === $id || '' === $id || RouteJoining::_isWholeId($id)) {
                continue;
            }
            throw new \Exception(
                _('A referenced id must be a whole number.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
    }
    /**
     * The whole, positive ids in a list, each once (#2708).
     *
     * @param array $ids the raw values
     *
     * @return array the ids as ints
     */
    public static function _positiveIds(array $ids)
    {
        return array_values(
            array_unique(
                array_filter(array_map('intval', $ids))
            )
        );
    }
    /**
     * The hosts the jobs or tasks of a hop class name (#2708).
     *
     * The create, edit and delete rules share this. The read loads each owner row by
     * its own id, with no site-scope fragment: a scoped read would drop
     * another site's job or task, and then nothing would refuse.
     *
     * @param string $classname the lowercased class name (a HOST_HOP_FIELDS key)
     * @param array  $ownerIDs  the stored or sent job or task ids
     *
     * @return array the host ids, 0 left out
     */
    public static function _hopHostIDs($classname, array $ownerIDs)
    {
        $owner = Route::HOST_HOP_FIELDS[$classname][1];
        $hosts = [];
        foreach (self::_positiveIds(array_filter($ownerIDs, 'is_scalar')) as $id) {
            $hosts[] = (int)RouteRead::_newEntity($owner, $id)->get('hostID');
        }
        return self::_positiveIds($hosts);
    }
    /**
     * Refuses a job or task a body names when its host is outside the
     * caller's scope (#2708).
     *
     * For a hop class, on a create and on an edit that changes the field. An
     * id that names no host is refused the same way, so the answer does not
     * say whether the job or task exists. A caller with no bound passes.
     *
     * @param string $classname the lowercased class name (a HOST_HOP_FIELDS key)
     * @param mixed  $id        the job or task id the body names
     *
     * @throws \Exception 400 for a value that is not an id, 404 when the host
     *                    is out of scope
     *
     * @return void
     */
    private static function _assertHopInScope($classname, $id)
    {
        if (null === Authorization::scopedObjectIDs('host')) {
            return;
        }
        self::_assertWholeId($id);
        $hosts = self::_hopHostIDs($classname, [$id]);
        self::_assertReferencesInScope(
            'host',
            count($hosts) > 0 ? $hosts : [Route::UNPROVABLE_HOST]
        );
    }
    /**
     * Refuses a multicast session a body names, unless every host in it is in
     * the caller's scope.
     *
     * For the SESSION_FIELDS, on a create and on an edit that changes the
     * field. A session with no task host is refused too, as its own edit and
     * delete are. 0 names no session: it takes a task out of one. A caller
     * with no bound passes.
     *
     * @param mixed $id the session id the body names
     *
     * @throws \Exception 400 for a value that is not an id, 404 when a host is
     *                    out of scope
     *
     * @return void
     */
    public static function _assertSessionInScope($id)
    {
        // Empty means "no session", as for any other reference.
        if ('' === $id || null === Authorization::scopedObjectIDs('host')) {
            return;
        }
        self::_assertWholeId($id);
        if ((int)$id > 0) {
            self::_assertReferencesInScope('host', RouteTasking::_sessionHostIDs((int)$id));
        }
    }
    /**
     * Refuses a task or an association that puts a host in a session of
     * another site (#3535). The rule holds for every caller, not only for one
     * who is limited to sites.
     *
     * @param object $class     the row with the body applied
     * @param string $classname a SESSION_FIELDS key
     *
     * @throws \Exception 400
     *
     * @return void
     */
    private static function _assertSessionAccepts($class, $classname)
    {
        $sessionID = (int)$class->get(Route::SESSION_FIELDS[$classname]);
        if ($sessionID < 1) {
            return;
        }
        $hostID = 'task' === $classname
            ? (int)$class->get('hostID')
            : (int)RouteRead::_newEntity('task', (int)$class->get('taskID'))->get('hostID');
        if (!MulticastSession::acceptsHost($sessionID, $hostID)) {
            throw new \Exception(
                _('That session belongs to another site'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
    }
    /**
     * Refuses a site for a new session that a user limited to sites does not
     * have (#3535). 404, as for another reference out of scope.
     *
     * @param mixed $siteID the site the body names
     *
     * @throws \Exception 404
     *
     * @return void
     */
    private static function _assertSessionSite($siteID)
    {
        $mine = MulticastSession::writerSites();
        if ('' === $siteID || null === $mine) {
            return;
        }
        if (!RouteJoining::_isWholeId($siteID) || !in_array((int)$siteID, $mine, true)) {
            throw new \Exception(
                _('A referenced object does not exist.'),
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
    }
    /**
     * Sets the site of a session that a create makes (#3535). A body that
     * names none gets the only site of a user who is limited to one, and a
     * user limited to several or to none is refused. The catch-all is every
     * site, so it is stored as none.
     *
     * @param object $Session the session with the body applied
     * @param object $vars    the decoded request body
     *
     * @return void
     */
    private static function _setSessionSite($Session, $vars)
    {
        $posted = $vars->siteID ?? '';
        if ('' === $posted) {
            $site = MulticastSession::unnamedSite();
            if (null !== $site) {
                $Session->set('siteID', $site);
            }
        } elseif (SiteScope::sitesInUse()
            && (int)$posted === SiteScope::catchAllID()
        ) {
            $Session->set('siteID', null);
        }
    }
    /**
     * The site of a host, group, user or user group that a create makes
     * (#3414). The class has no siteID field: the caller stores the answer
     * with Site::addNewMember(), in the transaction of the create. A named
     * site is also held to the rule of the create page
     * (Site::assertCanManage()).
     *
     * @param string $classname the lowercased class
     * @param object $vars      the decoded request body
     *
     * A body with no siteID, or an empty one (0, null, ''), is never refused:
     * a client that knows no sites sends none.
     *
     * @throws \Exception for a named site only: 400 when it does not exist,
     *                    404 when it is not the user's, 403 when the create
     *                    page refuses it
     *
     * @return int The site id, or 0 for none.
     */
    public static function _newObjectSite($classname, $vars)
    {
        if (!in_array($classname, Route::SITE_CREATE_CLASSES, true)) {
            return 0;
        }
        $posted = $vars->siteID ?? '';
        if (in_array($posted, ['', 0, '0'], true)) {
            return Site::onlySite();
        }
        self::_assertSessionSite($posted);
        if (!RouteJoining::_isWholeId($posted) || !(new Site((int)$posted))->isValid()) {
            self::_sendBadReferences(['siteID']);
        }
        Site::assertCanManage([$posted], $classname . '.create');
        return (int)$posted;
    }
    /**
     * Refuses a value that is not a whole number. A check casts to int and
     * the column can round, so "5.9" would be judged as one id and stored as
     * another.
     *
     * @param mixed $id the id the body names
     *
     * @throws \Exception 400
     *
     * @return void
     */
    private static function _assertWholeId($id)
    {
        if (!RouteJoining::_isWholeId($id)) {
            throw new \Exception(
                _('A referenced id must be a whole number.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
    }
    /**
     * Refuses a change to a row whose stored host is outside the caller's
     * scope (#2708).
     *
     * _assertEditReferences() skips a field the edit leaves unchanged, so a
     * new softwareID on a row whose hostID stays put was never checked. The
     * stored host decides: a row of a host the caller cannot open is not
     * the caller's to change. Every class counts, by what _referenceNode()
     * says the stored field names, and the two classes whose host is one hop
     * away (HOST_HOP_FIELDS) count through the job or task they store. A
     * multicast session counts through every task host in it (_rowHosts()).
     * A group scheduled task is not judged here: _assertScheduledEditInScope()
     * decides what a PUT may change on it (name and description only, when
     * the group has a member out of scope). Same status and
     * message as a reference to such a host. Re-sending a stored value is
     * not a change.
     *
     * @param object $class     the loaded row
     * @param string $classname the lowercased class name
     * @param array  $classVars the class's field definitions
     * @param object $vars      the decoded request body
     *
     * @throws \Exception 404 when the stored host is out of scope
     *
     * @return void
     */
    private static function _assertStoredHostInScope(
        $class,
        $classname,
        $classVars,
        $vars
    ) {
        foreach (array_keys($classVars['databaseFields']) as $key) {
            // _applyEditFields() skips a null field and never sets the id.
            if ('id' === $key
                || !property_exists($vars, $key)
                || null === $vars->$key
            ) {
                continue;
            }
            $val = $vars->$key;
            if (is_scalar($val)
                && (string)$val === (string)RouteFieldPolicy::shownValue($classname, $class, $key)
            ) {
                continue;
            }
            // A change. The stored host decides, not the one the body names.
            // _rowHosts() names them all: a stored host, every member of a
            // stored group (a group scheduled task), the host of a stored
            // job or task, and every task host of a multicast session.
            // A group task is judged by _assertScheduledEditInScope(): a
            // mixed group's task changes only name and description. Its
            // group is left out here, so a rename still passes.
            $hosts = RouteTasking::_rowHosts($classname, $classVars, $class, false);
            // The one a changed hop field would move the row to counts too.
            $changes = static function ($field) use ($class, $vars) {
                return null !== $field
                    && isset($vars->$field)
                    && !(is_scalar($vars->$field)
                    && (string)$vars->$field === (string)$class->get($field));
            };
            $hop = Route::HOST_HOP_FIELDS[$classname][0] ?? null;
            if ($changes($hop)) {
                self::_assertHopInScope($classname, $vars->$hop);
            }
            // Another task in the same session joins it too.
            $session = Route::SESSION_FIELDS[$classname] ?? null;
            if ($changes($session)) {
                self::_assertSessionInScope($vars->$session);
            } elseif (null !== $session && $changes($hop)) {
                self::_assertSessionInScope($class->get($session));
            }
            self::_assertReferencesInScope('host', $hosts);
            return;
        }
    }
    /**
     * Refuse a group body that grants a printer, snapin or module when the
     * group has a member outside the user's sites (#2384).
     *
     * Called with the body's hosts already applied to $group in memory, so
     * the members are the ones the group will hold after the request. It
     * runs before the first grant or removal is written, so a refusal
     * leaves nothing changed. Only an id the group does not hold yet adds
     * reach, so a list of held ids, or an empty one, passes.
     *
     * @param Group  $group the group, with the body's hosts applied
     * @param object $vars  the decoded request body
     *
     * @throws \Exception code 403 when a member is outside the user's sites
     *
     * @return void
     */
    public static function _assertGroupGrantInScope($group, $vars)
    {
        $grants = [
            'snapins' => ['groupsnapinassociation', 'snapinID'],
            'printers' => ['groupprinterassociation', 'printerID'],
            'modules' => ['groupmoduleassociation', 'moduleID']
        ];
        foreach ($grants as $key => $spec) {
            if (isset($vars->{$key})) {
                $group->assertNewGrantInScope(
                    $spec[0],
                    $spec[1],
                    $vars->{$key}
                );
            }
        }
    }
    /**
     * Enables editing/updating a specified object.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string $class The class to work with.
     * @param int    $id    The id of the item.
     *
     * @return array The saved object, as indiv() returns it.
     */
    public static function edit(ReadScope $scope, $class, $id)
    {
        $lock = null;
        // Read by the catch below (#3392).
        $classname = '';
        $classVars = [];
        $vars = null;
        try {
            $classname = strtolower($class);
            $classVars = RouteRead::_classVars($class);
            if ('storagenode' === $classname) {
                self::askStoreClash((int)$id);
            }
            // If-Match: hold the object lock from before the load until the
            // save is done, so the compare below and the write are one step
            // (see ETag). No If-Match: no lock, the behavior of old.
            $ifMatch = self::_ifMatch();
            if ('' !== $ifMatch) {
                $lock = ETag::lock($classVars['databaseTable'], $id);
            }
            // One transaction for every write: a refusal at any step leaves
            // the database as it was (#3392).
            $endedTasks = [];
            self::$DB->retryTransaction(
                static function () use (
                    $class,
                    $classname,
                    $classVars,
                    $id,
                    $ifMatch,
                    &$vars,
                    &$endedTasks
                ) {
                    $endedTasks = [];
                    $class = RouteRead::_newEntity($class, $id);
                    RouteTasking::_requireFound($class, true);
                    if ('' !== $ifMatch) {
                        self::_requirePrecondition($class, $classname, $ifMatch);
                    }
                    $vars = RouteRequest::_requestObject();
                    self::_assertEditName($class, $classname, $vars);
                    // Before any key compare (#2708).
                    self::_assertGrantIdsWhole($classname, $vars);
                    $grantBefore = self::_groupGrantKey($class, $classname);
                    $bundleItemBefore = self::_bundleItemKey($class, $classname);
                    $groupBundleBefore = self::_groupBundleKey($class, $classname);
                    $schedBefore = self::_scheduledKey($class, $classname, $classVars);
                    // Both ends: editing a task of a type the role may not start
                    // is refused, and so is changing one into such a type.
                    self::_assertTaskTypeOf($class, $classname);
                    $policyBefore = self::_firmwarePolicyBefore($class, $classname);
                    $captureBefore = self::_captureKey($class, $classname);
                    $sessionBefore = self::_sessionKey($class, $classname);
                    $stateBefore = self::_editState($class);
                    $placed = self::_placedItems($class, $classname);
                    self::_applyEditFields($class, $classname, $classVars, $vars);
                    self::_assertTaskTypeOf($class, $classname);
                    self::_assertCaptureAllowed($class, $classname, $captureBefore);
                    self::_assertSessionVerified($class, $classname, $sessionBefore);
                    self::_assertFirmwarePolicyOf($class, $classname, $policyBefore);
                    self::_assertScheduledMulticastOneGroup($class, $classname);
                    self::_assertScheduledEditInScope(
                        $class,
                        $classname,
                        $classVars,
                        $schedBefore
                    );
                    self::_assertScheduledDeployInScope($class, $classname, $schedBefore);
                    self::_assertGroupGrantRowInScope(
                        $class,
                        $classname,
                        $grantBefore
                    );
                    self::_assertBundleItemGrantInScope(
                        $class,
                        $classname,
                        $bundleItemBefore
                    );
                    self::_assertGroupBundleGrantInScope(
                        $class,
                        $classname,
                        $groupBundleBefore
                    );
                    self::_applyEditAssociations($class, $classname, $vars, $id);
                    // A bad slug or mask is a refused field value: 400 (v1: 422),
                    // as on create, not the 406 save() would answer (ADR 0049 §7).
                    if ($class instanceof RegProfile) {
                        $formatErrors = [];
                        foreach ($class->formatProblems() as $field => $message) {
                            $formatErrors[] = self::_fieldProblem(
                                $field,
                                'validation.invalid',
                                $message
                            )['errors'][0];
                        }
                        self::_sendFieldProblems($formatErrors);
                    }
                    self::_assertPrinterType($class);
                    self::_assertNodeComplete($class);
                    self::_assertReplicationAddress($class);
                    $placesBefore = self::_places(
                        $classname,
                        array_merge($placed, self::_placedItems($class, $classname))
                    );
                    // Store the data and recreate.
                    // If failed present so.
                    if (self::_saveEdited($class, $endedTasks, $stateBefore)) {
                        self::_assertPlacesSeen($classname, $placesBefore, $vars);
                        // An object that does not read back answers 404, so it is
                        // checked before the COMMIT.
                        RouteTasking::_requireFound(new $class($id));
                    } else {
                        self::_refuseBadReference($classname, $classVars, $vars);
                        throw new RouteProblem(
                            HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                        );
                    }
                }
            );
            self::_finishEndedTasks($endedTasks);
            // Read under the lock, so the tag is the one this save made. The
            // related rows are the ones a GET shows the caller (#3427).
            $narrow = $scope->beginNarrow(true);
            try {
                return RouteRead::indiv($scope, $classname, $id);
            } finally {
                if ($narrow) {
                    $scope->endNarrow();
                }
            }
        } catch (DuplicateKey $e) {
            // A MAC another host owns (#2763): nothing was written.
            throw self::_duplicate($e);
        } catch (\Exception $e) {
            self::_rethrowRestart($e);
            self::_refuseBadReference($classname, $classVars, $vars, $e);
            self::_refuseMulticast($classname, $e);
            throw RouteProblem::caughtWrite($e);
        } finally {
            ETag::unlock($lock);
        }
    }
    /**
     * The ENDS_ONCE columns of an object.
     *
     * @param object $class The edited object.
     *
     * @return array|null Table, id column and state column; null for others.
     */
    private static function _stateColumns($class)
    {
        foreach (Route::ENDS_ONCE as $columns) {
            if ($class instanceof $columns[0]) {
                return array_slice($columns, 1);
            }
        }
        return null;
    }
    /**
     * The state of an object before an edit applies its fields.
     *
     * @param object $class The loaded object.
     *
     * @return int The state id, or 0 for a class that _stateColumns() skips.
     */
    public static function _editState($class)
    {
        return null === self::_stateColumns($class)
            ? 0
            : (int)$class->get('stateID');
    }
    /**
     * Saves the object of an edit. A task the edit moves to Complete,
     * Canceled or Failed also gets its webhook event, in the transaction of
     * the save (ADR 0051 section 6, #3409).
     *
     * An object of _stateColumns() that is in one of getTerminalStates() does
     * not change its state: 409 (#3448). The same state, or no state, is not
     * a change. A state that an administrator added is not an end state.
     *
     * Only the task row is written, as before: its snapin job and its
     * multicast session are not touched. The cancel route does that.
     *
     * @param object $class       The edited object.
     * @param array  $endedTasks  Takes the host id and the new state of each
     *                            task that moved, by task id, for
     *                            _finishEndedTasks().
     * @param int    $stateBefore The _editState() before the edit's fields.
     *
     * @throws DuplicateKey when a unique value is taken, as save() does
     *
     * @return bool Whether the object was saved.
     */
    public static function _saveEdited($class, array &$endedTasks, $stateBefore)
    {
        $columns = self::_stateColumns($class);
        $stateID = self::_editState($class);
        // save() writes only the fields that changed, so the stored state
        // is not touched here.
        if (null === $columns || $stateID === $stateBefore) {
            return (bool)$class->save();
        }
        $wires = [
            (int)self::getCompleteState() => Outbox::TASK_COMPLETED,
            (int)self::getCancelledState() => Outbox::TASK_CANCELED,
            (int)self::getFailedState() => Outbox::TASK_FAILED
        ];
        $wire = $class instanceof Task ? ($wires[$stateID] ?? null) : null;
        $ends = self::getTerminalStates();
        $moved = false;
        $save = static function () use ($class) {
            return (bool)$class->save();
        };
        try {
            $saved = self::$DB->transaction(
                static function () use ($class, $columns, $ends, $wire, $stateID, $save, &$moved) {
                    // The stored state, locked: another process can have
                    // ended the task since the edit loaded it.
                    list($table, $idColumn, $stateColumn) = $columns;
                    $rows = self::$DB->query(
                        "SELECT `$stateColumn` FROM `$table`"
                        . " WHERE `$idColumn` = :id FOR UPDATE",
                        [],
                        [':id' => (int)$class->get('id')]
                    )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
                    $stored = array_column((array)$rows, $stateColumn);
                    if ($stateID === (int)($stored[0] ?? 0)) {
                        return $save();
                    }
                    if (isset($stored[0]) && in_array((int)$stored[0], $ends, true)) {
                        // Ends the request, which rolls back the edit.
                        throw RouteProblem::message(
                            $class instanceof Task
                                ? _('It has ended, so its state cannot change. Create a new task instead.')
                                : _('It has ended, so its state cannot change.'),
                            HTTPResponseCodes::HTTP_CONFLICT
                        );
                    }
                    if (null === $wire) {
                        return $save();
                    }
                    $moved = true;
                    return Outbox::transition($class, $wire, $save);
                }
            );
        } catch (\PDOException $e) {
            // The whole edit is gone, and runs again (#3437).
            if (PDODB::askedToRestart($e)) {
                throw $e;
            }
            // Rolled back, and PDODB logged the statement. In a bulk edit
            // the caller rolls back the other objects on this false.
            $saved = false;
        }
        if ($saved && $moved) {
            $endedTasks[(int)$class->get('id')] = [(int)$class->get('hostID'), $stateID];
        }
        return $saved;
    }
    /**
     * Writes the log row of each task an edit ended, and the audit row of
     * each one it canceled (#3465), and refreshes the U-Boot files of their
     * hosts. Call it after the COMMIT.
     *
     * @param array $endedTasks [host id, state id] by task id, of
     *                          _saveEdited().
     *
     * @return void
     */
    public static function _finishEndedTasks(array $endedTasks)
    {
        TaskLog::recordStates(array_keys($endedTasks));
        $canceled = array_filter(
            $endedTasks,
            static function ($ended) {
                return (int)self::getCancelledState() === $ended[1];
            }
        );
        (new TaskManager())->auditCancel(array_keys($canceled));
        UbootTftpSync::removeMany(array_column($endedTasks, 0));
    }
    /**
     * Lets a lost write go on as it is to the transaction of a caller, which
     * runs again (#3437), as FOGController::save() does. An answer made of it
     * here would hide it from that caller.
     *
     * @param \Throwable $e The caught error.
     *
     * @throws \Throwable $e, inside an open transaction
     *
     * @return void
     */
    public static function _rethrowRestart(\Throwable $e)
    {
        if (PDODB::askedToRestart($e) && self::$DB->hasActiveTransaction()) {
            throw $e;
        }
    }
    /**
     * Refuses a create whose `name` is already taken.
     *
     * Narrower than _assertEditName(): there is no stored object to compare
     * against, so any existing name is a collision, and an empty name is not
     * refused here -- the databaseFieldsRequired pass below is what catches a
     * missing one. Classes in $nonUniqueNameClasses are exempt entirely.
     *
     * Throws a RouteProblem, so this either returns
     * having found nothing wrong or does not return at all.
     *
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    private static function _assertCreateName($classname, $vars)
    {
        $exists = false;
        if (property_exists($vars, 'name')) {
            // The name the writer stores (see _requestName()).
            $exists = self::_nameExists(
                $classname,
                self::_requestName($vars->name)
            );
        }
        $uniqueNames = !in_array($classname, Route::$nonUniqueNameClasses);
        if ($exists && $uniqueNames) {
            throw RouteProblem::message(
                _('Already created'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
    }
    /**
     * Refuses a user password that breaks the password rules (#2514).
     *
     * FOG_USER_MINPASSLENGTH and FOG_USER_VALIDPASSCHARS were checked only by
     * the browser, so the API set any password. Runs before any field is
     * set: from create(), and from _applyEditFields(), which both edit() and
     * the bulk edit use. A body that does not name a password changes none,
     * so it is not checked.
     *
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    private static function _assertUserPassword($classname, $vars)
    {
        if ('user' !== $classname || !isset($vars->password)) {
            return;
        }
        $error = PasswordPolicy::error((string)$vars->password);
        if (null !== $error) {
            throw RouteProblem::message(
                $error,
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                self::_fieldProblem('password', 'validation.invalid', $error)
            );
        }
    }
    /**
     * Refuses a storage node edit that moves the node with no new password.
     *
     * The same rule as the edit page (StorageNode::targetChangeRefusal()):
     * a changed address, user, SSH port or FTP port needs a new non-empty
     * password, or the stored one would go to the new target. A field the
     * body does not name keeps its stored value.
     *
     * @param object $class     The loaded object being edited.
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    private static function _assertStorageNodePassword($class, $classname, $vars)
    {
        if ('storagenode' !== $classname || !$class instanceof StorageNode) {
            return;
        }
        $pass = isset($vars->pass) ? trim((string)$vars->pass) : '';
        $error = $class->targetChangeRefusal(
            '' === $pass,
            isset($vars->ip) ? trim((string)$vars->ip) : $class->get('ip'),
            isset($vars->user) ? trim((string)$vars->user) : $class->get('user'),
            isset($vars->sshport) ? $vars->sshport : $class->get('sshport'),
            isset($vars->ftpport) ? $vars->ftpport : $class->get('ftpport')
        );
        if (null !== $error) {
            throw RouteProblem::message(
                $error,
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                self::_fieldProblem('pass', 'validation.invalid', $error)
            );
        }
    }
    /**
     * Asks the nodes whether this create or edit gives one image store to two
     * storage groups (#4177). Call it before the transaction: it signs in to
     * nodes. StoreClash keeps the answer, and StorageNode::save() refuses with
     * it, so each other refusal of the request keeps its place.
     *
     * @param int   $id     the storage node, 0 for a new one
     * @param int[] $allIDs each storage node that this request edits, in a bulk
     *                      edit. A storage group in the body is that of all
     *
     * @return void
     */
    public static function askStoreClash(int $id, array $allIDs = []): void
    {
        $body = RouteRequest::_requestBody();
        if (!is_object($body)) {
            return;
        }
        $settings = array_filter(array_intersect_key((array)$body, array_flip(StoreClash::FIELDS)), 'is_scalar');
        if ($id > 0) {
            $text = static function (string $field) use ($settings): string {
                return trim((string)($settings[$field] ?? ''));
            };
            $node = new StorageNode($id);
            // The stored password never goes to a new target. The edit itself
            // refuses this body too (_assertStorageNodePassword()). canOpen(),
            // because an edit can repair a node that is not valid (#4571).
            if (!$node->canOpen() || null !== $node->targetChangeRefusal(
                '' === $text('pass'),
                isset($settings['ip']) ? $text('ip') : $node->get('ip'),
                isset($settings['user']) ? $text('user') : $node->get('user'),
                $settings['sshport'] ?? $node->get('sshport'),
                $node->get('ftpport')
            )) {
                return;
            }
        }
        StoreClash::refusal($id, $settings, isset($settings['storagegroupID']) ? $allIDs : []);
    }
    /**
     * Refuses a storage node create or edit that sets another node's address.
     *
     * The same rule as the pages (StorageNode::addressRefusal()), answered
     * 409 like a name that is already taken. A body with no `ip` sets none.
     * The full access rule of the model goes first, for a free address too: the
     * answer must not tell that another node uses the address (#4688).
     *
     * @param object $class     The loaded object, or the new one on a create.
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    private static function _assertStorageNodeAddress($class, $classname, $vars)
    {
        if ('storagenode' !== $classname || !isset($vars->ip)) {
            return;
        }
        (clone $class)->set('ip', (string)$vars->ip)->assertAssignable();
        $error = StorageNode::addressRefusal(
            (string)$vars->ip,
            (int)$class->get('id')
        );
        if (null !== $error) {
            // The API never names the other node: addressRefusal() searches
            // every node, and a caller may not be allowed to read them all.
            // The UI message, for an admin on the storage pages, keeps it.
            $error = _('Another storage node already uses this address.');
            // The errors[] entry in the shape _duplicate() uses, so a
            // client that reads errors[].field on resource.duplicate finds
            // `ip` here too.
            throw RouteProblem::message(
                $error,
                HTTPResponseCodes::HTTP_CONFLICT,
                [
                    'code' => 'resource.duplicate',
                    'errors' => [[
                        'field' => 'ip',
                        'code' => 'resource.duplicate',
                        'message' => _('This value is already in use')
                    ]]
                ]
            );
        }
    }
    /**
     * Refuses a snapin create that asks to share the file (#3089). A create
     * needs only snapin.create, and sharing needs snapin.edit.
     *
     * @param mixed $value The allowRemotePull of the request, or null.
     *
     * @throws RouteProblem 400 for any value but an off one.
     *
     * @return void
     */
    private static function _refuseSharedSnapin($value)
    {
        if (!Snapin::asksToShare($value)) {
            return;
        }
        $message = _('A new snapin cannot be shared. Create it, then turn on allowRemotePull in an edit.');
        // request.invalid, so the answer is a 400 on the versioned prefixes
        // too, where a validation code is a 422.
        throw RouteProblem::message(
            $message,
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            ['code' => 'request.invalid'] + self::_fieldProblem('allowRemotePull', 'validation.invalid', $message)
        );
    }
    /**
     * Reads the certificate of a body before anything else takes it (#4440).
     *
     * The value can be a file with a private key. The checks after this one
     * give it to set(), which a debug log writes, so a refused value stops
     * here. An accepted one goes on as the table holds it: DER in base64.
     *
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     *
     * @throws RouteProblem 400 for a value that is refused
     *
     * @return void
     */
    private static function _acceptCertificate($classname, $vars)
    {
        if ('certificate' !== $classname || !isset($vars->der) || '' === $vars->der) {
            return;
        }
        try {
            $vars->der = Certificate::accept($vars->der);
        } catch (\InvalidArgumentException $e) {
            throw RouteProblem::message(
                $e->getMessage(),
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                self::_fieldProblem('der', 'validation.invalid', $e->getMessage())
            );
        }
    }
    /**
     * Copies the request body onto a new object, field by field.
     *
     * Deliberately NOT shared with _applyEditFields(); see the note there
     * for the three differences, all of which live in this loop.
     *
     * @param object $class     The new object being populated.
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's reflected variables.
     * @param object $vars      The decoded request body.
     *
     * @return array The fields refused for length or type, field => errors[]
     *               entry. Not set on the object; create() answers them with
     *               the required fields (#3294).
     */
    private static function _applyCreateFields($class, $classname, $classVars, $vars)
    {
        self::_signalColumnKeys($classVars, $vars);
        if ('image' === $classname && property_exists($vars, 'engine')) {
            ImagingEngine::assertValue($vars->engine);
        }
        if ('image' === $classname && property_exists($vars, 'wimCompress')) {
            ImagingEngine::assertWimCompress($vars->wimCompress);
        }
        if ('image' === $classname && property_exists($vars, 'cleanBootEntries')) {
            ImagingEngine::assertCleanBootEntries($vars->cleanBootEntries);
        }
        if ('image' === $classname && property_exists($vars, 'wimRecovery')) {
            ImagingEngine::assertWimRecovery($vars->wimRecovery);
        }
        if ('image' === $classname && property_exists($vars, 'wimFastStartupOff')) {
            ImagingEngine::assertWimFastStartupOff($vars->wimFastStartupOff);
        }
        // Collected, so the create names every problem at once (#3294).
        $problems = [];
        // v1: dates need a zone and booleans arrive as JSON booleans. Before
        // the checks below, which judge what is stored. A date without a
        // zone is collected too.
        $vars = RoutePrefixShim::_v1NormalizeBody($classVars, $vars, $problems);
        // A role's association keys write nothing here: refuse them (#2691).
        self::_refuseUnwrittenLists($classname, $vars);
        self::_normalizeFirmwareFirst($classname, $vars);
        self::_normalizeGroupFlag($classname, $vars);
        self::_normalizeExplicitNone($classname, $vars);
        self::_assertTagKeyUnset($classname, $vars->name ?? '', $vars);
        self::_acceptCertificate($classname, $vars);
        // A string that cannot fit its column is a 400, not a 500 (#2694).
        self::_assertFieldLengths($classname, $classVars, $vars, $problems);
        self::_assertListSizes($classname, $vars, null, $problems);
        // Max reboot re-runs has a fixed range (Snapin::REBOOT_RERUNS_*);
        // set() would store any value. An empty value becomes the default.
        if ('snapin' === $classname && isset($vars->rerunLimit)) {
            $vars->rerunLimit = Snapin::parseRerunLimit($vars->rerunLimit);
        }
        if ('snapin' === $classname) {
            self::_refuseSharedSnapin($vars->allowRemotePull ?? null);
        }
        $serverOwned = RouteFieldPolicy::serverOwnedFields($classname);
        // The loop below rewrites the column names in $classVars into keys;
        // the reference check needs the columns as declared.
        $columnVars = $classVars;
        foreach ($classVars['databaseFields'] as &$key) {
            $key = $class->key($key);
            if (property_exists($vars, $key)) {
                $val = $vars->$key;
            } else {
                $val = null;
            }
            // A refused value is never set.
            if ('id' == $key
                || null === $val
                || isset($problems[$key])
            ) {
                continue;
            }
            // Null passed above rather than the object: there is no
            // stored value to compare a create against, so the test
            // is whether a value was asked for at all.
            if (in_array($key, $serverOwned, true)) {
                RouteFieldPolicy::_refuseServerOwned(null, $key, $val);
                unset($key);
                continue;
            }
            // A reference to a scoped object must be one the caller may
            // see (#2295).
            $node = self::_referenceNode($classname, $key, $vars);
            if (null !== $node) {
                self::_assertFieldInScope($classname, $node, $val);
            }
            if ($key === (Route::HOST_HOP_FIELDS[$classname][0] ?? null)) {
                self::_assertHopInScope($classname, $val);
            }
            if ($key === (Route::SESSION_FIELDS[$classname] ?? null)) {
                self::_assertSessionInScope($val);
            }
            // Before the reference check, so another site and a missing one
            // answer alike for a limited user (#3535).
            if ('multicastsession' === $classname && 'siteID' === $key) {
                self::_assertSessionSite($val);
            }
            // After the scope check, so a hidden object and a missing one
            // answer alike for a bounded caller (#3392). '' stays "required".
            if ('' !== $val
                && self::_refusedReference($classname, $columnVars, $key, $val, $vars)
            ) {
                $problems[$key] = self::_badReference($key);
                continue;
            }
            $class->set($key, $val);
            unset($key);
        }
        // GH-1946: save() now lets an omitted field take its column DEFAULT.
        // uAllowAPI's DEFAULT is 1, which would grant API access to every
        // user created without the field. Held at the old 0 until that
        // access change is decided on its own.
        if ('user' === $classname && !property_exists($vars, 'api')) {
            $class->set('api', 0);
        }
        return $problems;
    }
    /**
     * Signals a body key that is spelled as a COLUMN of the class (ADR 0050
     * section 6).
     *
     * The REST layer reads and writes property names only. A key that is a
     * column name and not a property name (`hostName` for `name`) is ignored,
     * as it always was, so a script that sends it believes it wrote a field
     * and did not. Behavior stays the same on both prefixes; the response
     * gains the Deprecation headers and the log gains one line, which finds
     * those scripts.
     *
     * @param array  $classVars The class's reflected variables.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    private static function _signalColumnKeys($classVars, $vars)
    {
        $fields = (array)($classVars['databaseFields'] ?? []);
        $found = [];
        foreach (array_keys(get_object_vars($vars)) as $key) {
            if (array_key_exists($key, $fields)) {
                // A property name: accepted.
                continue;
            }
            if (in_array($key, $fields, true)) {
                $found[] = $key;
            }
        }
        if ([] === $found) {
            return;
        }
        Deprecation::signal(
            'column-name body keys: ' . implode(',', $found),
            Route::COLUMN_KEYS_DEPRECATED_SINCE,
            null,
            Route::COLUMN_KEYS_DOCS
        );
    }
    /**
     * Applies the join-table changes a create body asks for.
     *
     * A switch on one variable, for the same reason _applyEditAssociations()
     * is: per-class methods here would each have a single call site.
     *
     * Two things it does that are not associations, and both have to stay
     * here rather than move to the caller. The host arm folds `mac` and
     * `primac` into `$vars->macs` and shifts the primary off the front, and
     * create() reads what is left of that list after save() to add the
     * secondaries -- so the mutation has to be visible to the caller, which
     * it is because $vars is an object handle rather than a copied array.
     *
     * @param object $class     The new object being populated.
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    private static function _applyCreateAssociations($class, $classname, $vars)
    {
        self::_assertListsInScope($vars);
        // A new group reads imageID only with hosts.
        if ('group' === $classname && isset($vars->hosts)) {
            self::_assertGroupImageInScope($vars, (array)$vars->hosts);
        }
        // Every id looked up before anything is written (#3392).
        self::_assertListIdsExist($classname, $vars, null, true);
        switch ($classname) {
            case 'host':
                // A MAC another host owns refuses the create with 409,
                // before the host row is written and with the field that
                // carried it, since the three are merged below (#2763).
                foreach (['primac', 'mac', 'macs'] as $macField) {
                    if (isset($vars->$macField)) {
                        $class->assertMacsFree(
                            (array)$vars->$macField,
                            $macField
                        );
                    }
                }
                // A MAC that another request stores after this check stays
                // with its host too (#4508).
                $class->keepMacOwners();
                if (isset($vars->mac)) {
                    $vars->macs = array_merge(
                        (array)$vars->mac,
                        isset($vars->macs) ? (array)$vars->macs : []
                    );
                }
                // edit() honors 'primac' but create() did not, and 'primac'
                // is an additionalFields entry derived from the
                // MACAddressAssociation join rather than a real column, so
                // the databaseFields loop above skips it too. The result was
                // a create that named its primary MAC returning 200 with a
                // host that had no MAC at all -- which then never matches a
                // PXE request, so the host silently reads as unregistered.
                // Prepended rather than appended: 'primac' says explicitly
                // which MAC is primary, so it must win the array_shift below
                // over the positional 'mac'/'macs' forms.
                if (isset($vars->primac)) {
                    $vars->macs = array_merge(
                        (array)$vars->primac,
                        isset($vars->macs) ? (array)$vars->macs : []
                    );
                }
                if (isset($vars->macs)) {
                    // Set the primary MAC now (deferred via the 'mac' key
                    // and persisted by save() once the host id exists).
                    // Secondaries are added after save() below, when
                    // $this->get('id') is valid — otherwise they would be
                    // inserted with hmHostID=0 and orphaned.
                    $vars->macs = array_unique((array)$vars->macs);
                    $class->addPriMAC(array_shift($vars->macs));
                }
                if (isset($vars->snapins)) {
                    $class->addSnapin($vars->snapins);
                }
                if (isset($vars->printers)) {
                    $class->addPrinter($vars->printers);
                }
                if (isset($vars->modules)) {
                    $class->set('modules', $vars->modules);
                }
                if (isset($vars->groups)) {
                    $class->addGroup($vars->groups);
                }
                break;
            case 'group':
                // snapins, printers and modules are NOT applied here: the
                // Group add methods write their join rows at once, keyed on
                // the group id, and a new group has no id until save(). They
                // returned early and the grants were dropped while the
                // create answered 200 (#2395). create() applies them after
                // save(), like a host's secondary MACs.
                if (isset($vars->hosts)) {
                    $class->addHost($vars->hosts);
                    if (isset($vars->imageID)) {
                        self::_addGroupImage($class, $vars->imageID);
                    }
                }
                break;
            case 'image':
            case 'snapin':
                if (isset($vars->hosts)) {
                    $class->addHost($vars->hosts);
                }
                if (isset($vars->storagegroups)) {
                    $class->addGroup($vars->storagegroups);
                }
                break;
            case 'printer':
                if (isset($vars->hosts)) {
                    $class->addHost($vars->hosts);
                }
                break;
        }
    }
    /**
     * The body lists that write a link row, by the table each one names.
     *
     * @var array
     */
    private static $_listsByParent = [
        'groups' => 'groups',
        'hosts' => 'hosts',
        'modules' => 'modules',
        'nfsgroups' => 'storagegroups',
        'printers' => 'printers',
        'snapins' => 'snapins',
    ];
    /**
     * The body keys that carry the MAC addresses of a host. A create merges
     * the three, and each one can be a list.
     *
     * @var array
     */
    private static $_macLists = ['macs', 'mac', 'primac'];
    /**
     * Whether an edit sends back the MAC addresses that the host has. A host
     * can have more than the limit.
     *
     * @param mixed  $macs The `macs` of the body.
     * @param object $host The stored host.
     *
     * @return bool
     */
    private static function _areStoredMacs($macs, $host)
    {
        $sorted = static function ($list) {
            $list = array_map(
                static function ($mac) {
                    return is_string($mac) ? strtolower($mac) : '';
                },
                array_values((array)$list)
            );
            sort($list, SORT_STRING);

            return $list;
        };

        return $sorted($macs) === $sorted($host->getMyMacs());
    }
    /**
     * Refuses a body with too many ids or MAC addresses in one list
     * (RouteFieldPolicy::isListTooLong()).
     *
     * @param string      $classname The lowercased class name.
     * @param object      $vars      The decoded request body.
     * @param object|null $class     The stored object, when `hosts` of the
     *                               body replaces its list. Hosts that the
     *                               caller cannot see count as added. The
     *                               stored `macs` can be sent back.
     * @param array|null  $problems  Collects the problems instead, as in
     *                               _assertFieldLengths().
     *
     * @throws RouteProblem 400 for the first list that is too long.
     *
     * @return void
     */
    public static function _assertListSizes($classname, $vars, $class = null, &$problems = null)
    {
        // V2Entity::body() has checked the list of the client. Since then,
        // V2Members::keepHidden() added the members that the caller cannot see.
        if (ApiVersion::isV2()) {
            return;
        }
        // The limit of each list. Null is the one of a list of ids.
        $lists = array_fill_keys(array_keys(RouteFieldPolicy::LIST_REFERENCES[$classname] ?? []), null);
        if ('host' === $classname) {
            $lists += array_fill_keys(self::$_macLists, Route::MACS_MAX_ITEMS);
        }
        foreach ($lists as $field => $max) {
            // Reads the stored list only for a list over the limit.
            if (!RouteFieldPolicy::isListTooLong($vars->$field ?? null, null, $max)) {
                continue;
            }
            if ('macs' === $field && null !== $class && self::_areStoredMacs($vars->macs, $class)) {
                continue;
            }
            if (!is_array($problems)) {
                $stored = null !== $class && 'hosts' === $field
                    ? self::_visibleMembers('host', self::_linkedIds($class, $classname, $field))
                    : null;
                RouteFieldPolicy::assertListSize($field, $vars->$field, $stored, $max);
                continue;
            }
            $problems[$field] = self::_fieldProblem(
                $field,
                'validation.invalid',
                RouteFieldPolicy::listTooLongMessage(false, $max)
            )['errors'][0];
        }
    }
    /**
     * Refuses a body whose list, or a group's imageID, names no object
     * (#3392).
     *
     * Runs before anything of the request is written: the list writes are
     * separate statements, so a failure on one of them left the earlier ones
     * done. It comes after the scope check, which answers for an object out of
     * scope and a missing one alike. So the query here asks only whether the
     * row is there.
     *
     * @param string      $classname The lowercased class name.
     * @param object      $vars      The decoded request body.
     * @param object|null $class     The stored object on an edit: an id it
     *                               already links is not looked up.
     * @param bool        $create    A group create reads imageID only with
     *                               hosts.
     * @param int[]       $items     The objects that a bulk update writes.
     *
     * @return void
     */
    public static function _assertListIdsExist($classname, $vars, $class = null, $create = false, array $items = [])
    {
        if (null !== $class) {
            $items = [(int)$class->get('id')];
        }
        $problems = [];
        foreach (RouteFieldPolicy::LIST_REFERENCES[$classname] ?? [] as $field => $node) {
            if (!isset($vars->$field)) {
                continue;
            }
            // The ids the writers keep: they drop 0 and blanks.
            $ids = self::positiveIntIds((array)$vars->$field);
            if (null !== $class && count($ids) > 0) {
                $ids = array_diff(
                    $ids,
                    self::positiveIntIds(self::_linkedIds($class, $classname, $field))
                );
            }
            if (!self::_idsExist($node, $ids)
                || ('storagegroup' === $node && self::_isNewGroupHidden($classname, $ids, $items))
            ) {
                $problems[] = $field;
            }
        }
        // An association names one group. The foreign key refuses a missing one
        // later, so with no plugin nothing is looked up here (#4165).
        if (isset($vars->storagegroupID)
            && 'id' !== (self::PLACED[$classname][1] ?? 'id')
            && StoragePools::canHidePlace()
        ) {
            $ids = self::positiveIntIds((array)$vars->storagegroupID);
            if (!self::_idsExist('storagegroup', $ids) || self::_isNewGroupHidden($classname, $ids, $items)) {
                $problems[] = 'storagegroupID';
            }
        }
        if ('group' === $classname
            && isset($vars->imageID)
            && (!$create || isset($vars->hosts))
        ) {
            $image = $vars->imageID;
            // '' and false are not ids. See _addGroupImage().
            if ('' !== $image
                && false !== $image
                && !((is_int($image) || (is_scalar($image) && ctype_digit((string)$image)))
                && self::_idsExist('image', [(int)$image]))
            ) {
                $problems[] = 'imageID';
            }
        }
        self::_sendBadReferences($problems);
    }
    /**
     * Does the body name a storage group that the user cannot see, and that is
     * new to one of the objects (#4165)?
     *
     * @param string $classname The lowercased class name, one of PLACED.
     * @param int[]  $groupIDs  The groups that the body names.
     * @param int[]  $items     The objects that the write changes. With none,
     *                          the group is new.
     *
     * @return bool
     */
    private static function _isNewGroupHidden($classname, array $groupIDs, array $items): bool
    {
        $isHidden = static function (array $ids): bool {
            return 'storagegroup' === (StoragePools::hiddenGroup($ids)[0] ?? '');
        };
        // On v2, V2Entity::missing() has refused it.
        if (ApiVersion::isV2() || !$isHidden($groupIDs)) {
            return false;
        }
        foreach ($items as $id) {
            // As stored: the caller can have changed its own object.
            $class = RouteRead::_newEntity($classname, $id);
            $had = !$class->isValid() ? [] : ('id' === self::PLACED[$classname][1]
                ? self::_linkedIds($class, $classname, 'storagegroups')
                : [$class->get('storagegroupID')]);
            if ($isHidden(array_diff($groupIDs, self::positiveIntIds($had)))) {
                return true;
            }
        }
        return !$items;
    }
    /**
     * The ids an object already links in one of its lists.
     *
     * @param object $class     The stored object.
     * @param string $classname The lowercased class name.
     * @param string $field     The list field.
     *
     * @return array
     */
    private static function _linkedIds($class, $classname, $field)
    {
        // A group's grants are not fields of the group.
        $grants = [
            'modules' => ['groupmoduleassociation', 'moduleID'],
            'printers' => ['groupprinterassociation', 'printerID'],
            'snapins' => ['groupsnapinassociation', 'snapinID'],
        ];
        if ('group' === $classname && isset($grants[$field])) {
            return (array)Route::getIds(
                $grants[$field][0],
                ['groupID' => $class->get('id')],
                $grants[$field][1]
            );
        }
        return (array)$class->get($field);
    }
    /**
     * Whether every id names a row of the class. One query.
     *
     * Not a scoped read: the scope check has answered before this.
     *
     * @param string $node The class.
     * @param array  $ids  Integer ids.
     *
     * @return bool
     */
    private static function _idsExist($node, array $ids)
    {
        $ids = array_values(array_unique($ids));
        if (count($ids) < 1) {
            return true;
        }
        $classVars = RouteRead::_classVars($node);
        $column = $classVars['databaseFields']['id'];
        $params = [];
        foreach ($ids as $i => $id) {
            $params['ref_' . $i] = $id;
        }
        $rows = self::$DB->query(
            'SELECT `' . $column . '` FROM `' . $classVars['databaseTable']
            . '` WHERE `' . $column . '` IN (:' . implode(',:', array_keys($params)) . ')',
            [],
            $params
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get() ?: [];
        return count($rows) === count($ids);
    }
    /**
     * The validation answer for fields that name no object. Returns when the
     * list is empty.
     *
     * @param array $fields The field names.
     *
     * @return void
     */
    private static function _sendBadReferences(array $fields)
    {
        $errors = [];
        foreach ($fields as $field) {
            $errors[] = self::_badReference($field);
        }
        self::_sendFieldProblems($errors);
    }
    /**
     * One errors[] entry for a field that names no object.
     *
     * @param string $field The field name.
     *
     * @return array
     */
    private static function _badReference($field)
    {
        return self::_fieldProblem(
            $field,
            'validation.invalid',
            _('A referenced object does not exist.')
        )['errors'][0];
    }
    /**
     * Whether a sent reference is refused before the write (#3392).
     *
     * A scheduled task's hostID names a host, or a group when isGroupTask is
     * set, so it has no foreign key and a wrong id was stored. A boolean in a
     * required reference stored 1.
     *
     * @param string      $classname The lowercased class name.
     * @param array       $classVars The class's field definitions.
     * @param string      $key       The field.
     * @param mixed       $value     The value sent, or the stored one.
     * @param object      $vars      The decoded request body.
     * @param object|null $class     The stored object on an edit, else null.
     *
     * @return bool
     */
    private static function _refusedReference($classname, $classVars, $key, $value, $vars, $class = null)
    {
        if ('scheduledtask' === $classname && 'hostID' === $key) {
            return !self::_isReferenceId($value)
                || !self::_idsExist(
                    self::_referenceNode($classname, $key, $vars, $class),
                    [(int)$value]
                );
        }
        return is_bool($value)
            && in_array($key, RouteFieldPolicy::_requiredReferenceFields($classname, $classVars), true);
    }
    /**
     * Whether a value is a whole number of 1 or more, as save() reads a
     * required reference. A boolean is not one.
     *
     * @param mixed $value The value.
     *
     * @return bool
     */
    private static function _isReferenceId($value)
    {
        return !is_bool($value)
            && false !== filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    }
    /**
     * Answers a failed write whose cause is a bad id that the client sent
     * (#3392). Returns when the cause is anything else, so the caller's own
     * answer stands.
     *
     * The database says which column it refused (PDODB), so no lookup is made
     * before a write. A zero id in a required reference fails in save()
     * before the database, so the sent value is read for that one.
     * The scope checks have already run: a caller bound to sites never gets
     * here with an id it may not see.
     *
     * @param string          $classname The lowercased class name.
     * @param array           $classVars The class's reflected variables.
     * @param object|null     $vars      The decoded request body.
     * @param \Throwable|null $e         What was caught, if anything.
     *
     * @return void
     */
    public static function _refuseBadReference($classname, $classVars, $vars, ?\Throwable $e = null)
    {
        // A refusal with a status of its own keeps it.
        if (null !== $e && $e->getCode() >= 400 && $e->getCode() < 500) {
            return;
        }
        if (!is_object($vars)) {
            return;
        }
        $field = null;
        $violation = PDODB::$foreignKeyViolation;
        if (null !== $violation) {
            if (0 === strcasecmp($violation['table'], (string)$classVars['databaseTable'])) {
                $key = array_search($violation['column'], $classVars['databaseFields'], true);
            } else {
                $key = self::$_listsByParent[strtolower($violation['parent'])] ?? false;
            }
            if (false !== $key && isset($vars->$key)) {
                $field = $key;
            }
        }
        if (null === $field) {
            // save() refuses a required reference that is no whole number of
            // 1 or more, where the column takes NULL too (images.imageOSID).
            foreach (RouteFieldPolicy::_requiredReferenceFields($classname, $classVars) as $key) {
                if (isset($vars->$key) && !self::_isReferenceId($vars->$key)) {
                    $field = $key;
                    break;
                }
            }
        }
        if (null !== $field) {
            self::_sendBadReferences([$field]);
        }
    }
    /**
     * Refuses a create that leaves a required column null.
     *
     * Required is $databaseFieldsRequired, createReferenceFields() and
     * RouteFieldPolicy::EXPLICIT_NONE.
     *
     * create() calls it at two points. When _applyCreateFields() refused a
     * field, it runs straight after the field loop, before the checks on the
     * populated object and the associations, with those $problems: the
     * create is refused there, so nothing after it runs. A scope or
     * server-owned refusal in the field loop still answers first, alone.
     * Otherwise it runs after the
     * associations, with no $problems, because an arm such as host's
     * `modules` sets a column of its own -- so a body that only names it
     * there would otherwise be refused for a field it did in fact supply.
     * At the early call such a field can be named missing beside the
     * refused ones.
     *
     * $problems are the fields _applyCreateFields() refused for length,
     * type or (v1) a date without a zone. They lead errors[], and a field
     * among them is not also called missing.
     *
     * @param object $class     The populated object, not yet saved.
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's reflected variables.
     * @param array  $problems  Refused fields, field => errors[] entry.
     *
     * @return void
     */
    private static function _assertCreateRequired($class, $classname, $classVars, array $problems = [])
    {
        // Every problem in one answer, so a client fixes the payload once
        // (#3294). One missing field answers exactly as it always did.
        $errors = $problems;
        $needed = array_merge(
            (array)$classVars['databaseFieldsRequired'],
            RouteFieldPolicy::createReferenceFields($classname, $classVars),
            RouteFieldPolicy::EXPLICIT_NONE[$classname] ?? []
        );
        foreach ($needed as $required) {
            $key = (string)$class->key($required);
            if (isset($errors[$key])) {
                continue;
            }
            $val = $class->get($key);
            // get() answers '' for a field nobody set, never null, so a
            // null-only test never fired and save() failed later as a 500.
            // A missing required field is the client's error: 400. GH-1952.
            if (null === $val || (is_string($val) && '' === trim($val))) {
                $errors[$key] = [
                    'field' => $key,
                    'code' => 'validation.required',
                    'message' => _('Required database field is empty') . ": " . $key
                ];
            }
        }
        // A registration profile's slug and mask have a format of their
        // own, which save() would refuse one at a time.
        if ($class instanceof RegProfile) {
            foreach ($class->formatProblems() as $field => $message) {
                if (isset($errors[$field])) {
                    continue;
                }
                $errors[$field] = [
                    'field' => $field,
                    'code' => 'validation.invalid',
                    'message' => $message
                ];
            }
        }
        self::_sendFieldProblems($errors);
    }
    /**
     * Answers 400 (v1: 422) naming every refused field, or returns if none.
     *
     * One field answers the body _fieldProblem() builds. More fields answer
     * one body: the shared code when every field has it, else
     * validation.invalid, and the messages joined with "; " (ADR 0049).
     *
     * @param array $errors errors[] entries, keyed by field or not.
     *
     * @throws RouteProblem 400 (v1: 422) when $errors is not empty.
     *
     * @return void
     */
    private static function _sendFieldProblems(array $errors)
    {
        if (0 === count($errors)) {
            return;
        }
        $errors = array_values($errors);
        if (1 === count($errors)) {
            $message = $errors[0]['message'];
            $code = $errors[0]['code'];
        } else {
            $codes = array_unique(array_column($errors, 'code'));
            $code = 1 === count($codes) ? $codes[0] : 'validation.invalid';
            // Every field is named in the text, as in errors[].
            $message = implode('; ', array_column($errors, 'message'));
        }
        throw RouteProblem::message(
            $message,
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            ['code' => $code, 'errors' => $errors]
        );
    }
    /**
     * The problem members for a refusal that names one field (ADR 0049).
     *
     * @param string $field   The field the client sent, by its API name.
     * @param string $code    The problem code, for the body and for the field.
     * @param string $message The text for the field.
     *
     * @return array `code` and `errors`, ready for RouteProblem::message().
     */
    public static function _fieldProblem($field, $code, $message)
    {
        return [
            'code' => $code,
            'errors' => [
                [
                    'field' => $field,
                    'code' => $code,
                    'message' => $message
                ]
            ]
        ];
    }
    /**
     * Refuses the classes the generic v1 create cannot make.
     *
     * Its own step, because it runs before the idempotency record.
     *
     * @param string $class The class to create.
     *
     * @throws RouteProblem 405 on v1 for a task or a host directory row.
     *
     * @return void
     */
    public static function assertCreatable($class)
    {
        // v1: a Task and a HostDirectory row cannot be made by the generic
        // create. Task requires an `id` that only the insert assigns. The
        // router refuses hostID on a HostDirectory as server-owned, and the
        // model requires it. Every request answered a validation.* code. A
        // task starts from a host or a group. The FOG Client reports a
        // directory row (DirectoryFacts::report()). Before the idempotency
        // record, the body and any save. The route's permission has run
        // already (401 and 403 come first). The unversioned route keeps its
        // frozen answer.
        $refusedCreates = [
            'task' => _('A task is not created here. Start one with POST /api/v1/{host,group}/{id}/task.'),
            'hostdirectory' => _('A host directory row is not created here. The server writes these rows from FOG Client reports and directory rejoins.'),
        ];
        $refusedKey = strtolower((string)$class);
        if (Problem::$strict && isset($refusedCreates[$refusedKey])) {
            throw RouteProblem::message(
                $refusedCreates[$refusedKey],
                HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
                ['code' => 'request.method_not_allowed'],
                ['Allow: GET, HEAD']
            );
        }
    }
    /**
     * The storage pool that a body asks for a new image. An empty value asks
     * for none, and so does Automatic.
     *
     * @param object $vars The decoded request body.
     *
     * @throws RouteProblem 400 when it is not the ID of a pool, when
     *                      automaticStoragePool is not a boolean, or when the
     *                      body asks for both
     *
     * @return int|null
     */
    private static function _newImagePool($vars): ?int
    {
        $sent = $vars->storagePoolID ?? '';
        if ('' !== $sent && !self::_isReferenceId($sent)) {
            throw self::_invalidPool(_('storagePoolID must be the ID of a storage pool, or null for the default pool.'));
        }
        if (property_exists($vars, 'automaticStoragePool')) {
            self::_assertAutomaticValue($vars->automaticStoragePool);
            if ($vars->automaticStoragePool && '' !== $sent) {
                throw self::_invalidPool(_('Send automaticStoragePool or storagePoolID, not both.'));
            }
        }
        return '' === $sent ? null : (int)$sent;
    }
    /**
     * The 400 for a body that asks for a storage pool in a wrong way.
     *
     * @param string $text What the client reads.
     *
     * @return RouteProblem
     */
    private static function _invalidPool(string $text): RouteProblem
    {
        return RouteProblem::coded(HTTPResponseCodes::HTTP_BAD_REQUEST, 'storage_pool.invalid', $text);
    }
    /**
     * Refuses an automaticStoragePool that is not a boolean.
     *
     * @param mixed $sent The value of the body.
     *
     * @throws RouteProblem 400
     *
     * @return void
     */
    private static function _assertAutomaticValue($sent): void
    {
        if (!is_bool($sent)) {
            throw self::_invalidPool(_('automaticStoragePool must be true or false.'));
        }
    }
    /**
     * The storage pool of a new image that asks for Automatic. It can wait for
     * the storage node, so call it before the transaction, and after the checks
     * of the body.
     *
     * @param object $vars The decoded request body.
     *
     * @throws RouteProblem 400, 404 or 409, on v2 409 or 422
     *
     * @return array What StoragePools::automaticPool() gave.
     */
    private static function _automaticPool($vars): array
    {
        // A create marks no group as the primary one, so the lowest one is it, as
        // in StoragePools::groupsAndMaster().
        $groupIDs = self::positiveIntIds((array)($vars->storagegroups ?? [])) ?: [StoragePools::defaultGroupID()];
        sort($groupIDs);
        self::_assertGroupsSeen('image', $groupIDs, $vars);
        try {
            $nodeID = StoragePools::assertMaster($groupIDs, StorageNode::groupMasterID($groupIDs[0]));
        } catch (\RuntimeException $e) {
            throw RouteStoragePools::groupRefusal($e, 'storageGroupIds');
        }
        try {
            return StoragePools::automaticPool($groupIDs[0], $nodeID);
        } catch (\RuntimeException $e) {
            throw RouteStoragePools::automaticRefusal($e);
        }
    }
    /**
     * Puts a new image in the storage pool that its create asks for, in the
     * transaction of the create.
     *
     * @param int        $imageID The new image.
     * @param int|null   $poolID  The pool that the body names, if any.
     * @param array|null $choice  What _automaticPool() gave, if it was asked.
     *
     * @throws RouteProblem 404 or 409, on v2 409 or 422
     *
     * @return void
     */
    private static function _assignPool(int $imageID, ?int $poolID, ?array $choice): void
    {
        if (null !== $choice) {
            try {
                StoragePools::assignAutomatic($imageID, $choice);
            } catch (\RuntimeException $e) {
                throw RouteStoragePools::automaticRefusal($e);
            }
        } elseif (null !== $poolID) {
            list($groupIDs, $nodeID) = StoragePools::groupsAndMaster($imageID);
            // Two calls, because v2 names the field that is wrong.
            try {
                $nodeID = StoragePools::assertMaster($groupIDs, $nodeID);
            } catch (\RuntimeException $e) {
                throw RouteStoragePools::groupRefusal($e, 'storageGroupIds');
            }
            try {
                StoragePools::assignNewImage($imageID, $groupIDs, $nodeID, $poolID);
            } catch (\RuntimeException $e) {
                throw RouteStoragePools::groupRefusal($e, 'storagePoolId');
            }
        }
    }
    /**
     * Refuses an edit that names another storage pool than the image has. An
     * edit that sends back what a GET answered changes nothing.
     *
     * @param Image $image The loaded image.
     * @param mixed $sent  The storagePoolID of the body.
     *
     * @throws RouteProblem 400
     *
     * @return void
     */
    private static function _assertSamePool(Image $image, $sent): void
    {
        $poolID = $image->storagePoolID();
        $isSame = null === $poolID
            ? in_array($sent, [null, ''], true)
            : self::_isReferenceId($sent) && (int)$sent === $poolID;
        if (!$isSame) {
            throw self::_invalidPool(_('An edit cannot change the storage pool of an image. Use POST /image/{id}/pools/move to move it.'));
        }
    }
    /**
     * Refuses an edit that asks for Automatic: it is only for a new image.
     *
     * @param mixed $sent The automaticStoragePool of the body.
     *
     * @throws RouteProblem 400
     *
     * @return void
     */
    private static function _refuseAutomaticPool($sent): void
    {
        self::_assertAutomaticValue($sent);
        if ($sent) {
            throw self::_invalidPool(_('FOG chooses the storage pool of a new image only. An edit cannot ask for it.'));
        }
    }
    /**
     * The images or snapins that a write of this object can put in a storage
     * group. Call it before and after the body is applied: an association can
     * name another item.
     *
     * @param object $class     The object.
     * @param string $classname The lowercased class name.
     *
     * @return int[]
     */
    public static function _placedItems($class, $classname): array
    {
        $key = self::PLACED[$classname][1] ?? null;
        return null === $key ? [] : [(int)$class->get($key)];
    }
    /**
     * StoragePools::places() for a write of this class.
     *
     * @param string $classname The lowercased class name.
     * @param int[]  $ids       What _placedItems() gave.
     *
     * @return array|null
     */
    public static function _places($classname, array $ids): ?array
    {
        return isset(self::PLACED[$classname]) ? StoragePools::places($ids, self::PLACED[$classname][0]) : null;
    }
    /**
     * StoragePools::assertPlacesSeen(), with the answer of this API version.
     *
     * @param string     $classname The lowercased class name.
     * @param array|null $before    What StoragePools::places() gave.
     * @param mixed      $vars      The body, null for a delete.
     *
     * @throws RouteProblem as _assertGroupsSeen()
     *
     * @return void
     */
    public static function _assertPlacesSeen($classname, ?array $before, $vars = null): void
    {
        self::_assertGroupsSeen($classname, StoragePools::newGroups($before), $vars);
    }
    /**
     * StoragePools::assertGroupsSeen(), with the answer of this API version. A
     * hidden group that the body names gets the answer of a group that does not
     * exist. V2Entity::missing() does that on v2.
     *
     * @param string $classname The lowercased class name.
     * @param int[]  $groupIDs  The groups.
     * @param mixed  $vars      The body.
     *
     * @throws RouteProblem 400 or 404, on v2 422
     *
     * @return void
     */
    private static function _assertGroupsSeen($classname, array $groupIDs, $vars): void
    {
        $hidden = StoragePools::hiddenGroup($groupIDs);
        if (null === $hidden) {
            return;
        }
        $isItem = 'id' === self::PLACED[$classname][1];
        $field = $isItem ? 'storagegroups' : 'storagegroupID';
        if ('storagegroup' === $hidden[0]
            && !ApiVersion::isV2()
            && in_array($hidden[1], array_map('intval', (array)($vars->$field ?? [])), true)
        ) {
            self::_sendBadReferences([$field]);
        }
        try {
            StoragePools::assertGroupsSeen([$hidden[1]]);
        } catch (\RuntimeException $e) {
            throw RouteStoragePools::groupRefusal($e, $isItem ? 'storageGroupIds' : 'primary');
        }
    }
    /**
     * The new object with the fields and the lists of the body, after each check
     * that needs no save. It writes nothing.
     *
     * @param string $class     The class to work with.
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's reflected variables.
     * @param mixed  $vars      Gets the decoded request body.
     *
     * @throws \Exception when the body is refused
     *
     * @return array{0: object, 1: int, 2: int|null} the object, its site, and the
     *   storage pool that the body names for an image
     */
    private static function _checkedCreate($class, $classname, $classVars, &$vars): array
    {
        $class = RouteRead::_newEntity($class);
        // #2756: a create never overwrites. A duplicate unique key
        // throws DuplicateKey, answered by create() as 409 resource.duplicate.
        $class->plainInsert();

        $vars = RouteRequest::_requestObject();

        self::_assertCreateName($classname, $vars);
        self::_assertUserPassword($classname, $vars);
        // Before any key compare (#2708).
        self::_assertGrantIdsWhole($classname, $vars);
        $problems = self::_applyCreateFields($class, $classname, $classVars, $vars);
        // A value that cannot be stored is answered now, with every
        // missing or invalid field beside it (#3294). The checks below
        // would judge an object that lacks the refused value.
        if ([] !== $problems) {
            self::_assertCreateRequired($class, $classname, $classVars, $problems);
        }
        self::_assertTaskTypeOf($class, $classname);
        if ('multicastsession' === $classname) {
            self::_setSessionSite($class, $vars);
        }
        if (isset(Route::SESSION_FIELDS[$classname])) {
            self::_assertSessionAccepts($class, $classname);
        }
        self::_assertCaptureAllowed($class, $classname, []);
        self::_assertFirmwarePolicyOf($class, $classname, '');
        self::_assertScheduledMulticastOneGroup($class, $classname);
        self::_assertScheduledGroupInScope($class, $classname);
        self::_assertScheduledDeployInScope($class, $classname);
        self::_assertGroupGrantRowInScope($class, $classname);
        self::_assertBundleItemGrantInScope($class, $classname);
        self::_assertGroupBundleGrantInScope($class, $classname);
        self::_applyCreateAssociations($class, $classname, $vars);
        self::_assertCreateRequired($class, $classname, $classVars);
        // After the missing fields, which every caller may read. The address is
        // for full access only (#4688).
        self::_assertStorageNodeAddress($class, $classname, $vars);
        self::_assertSessionVerified($class, $classname, []);
        if ('filedeletequeue' === $classname) {
            $class->assertObjectDeletable();
        }
        self::_assertPrinterType($class);
        self::_assertReplicationAddress($class);
        $site = self::_newObjectSite($classname, $vars);

        return [$class, $site, 'image' === $classname ? self::_newImagePool($vars) : null];
    }
    /**
     * Creates an item.
     *
     * @param string $class The class to work with.
     *
     * @return int The id of the new object.
     */
    public static function create($class)
    {
        // Read by the catch below (#3392).
        $classname = '';
        $classVars = [];
        $vars = null;
        try {
            $classname = strtolower($class);
            $classVars = RouteRead::_classVars($class);
            if ('storagenode' === $classname) {
                self::askStoreClash(0);
            }
            $choice = null;
            if ('image' === $classname && true === (RouteRequest::_requestObject()->automaticStoragePool ?? null)) {
                // The body is checked before the node is asked, and again in the transaction.
                self::_checkedCreate($class, $classname, $classVars, $vars);
                $choice = self::_automaticPool($vars);
            }
            // One transaction for every write: a refusal at any step leaves
            // nothing stored (#3392).
            $id = self::$DB->retryTransaction(
                static function () use (
                    $class,
                    $classname,
                    $classVars,
                    $choice,
                    &$vars
                ) {
                    list($class, $site, $poolID) = self::_checkedCreate($class, $classname, $classVars, $vars);
                    $placesBefore = self::_places($classname, self::_placedItems($class, $classname));
                    // Store the data and recreate.
                    // If failed present so.
                    try {
                        $saved = $class->save();
                    } catch (DuplicateKey $e) {
                        // The primary MAC, taken after the check.
                        if ('host' === $classname && $e->isHostMac()) {
                            throw DuplicateKey::hostMac(self::_macField($vars, $class->get('mac')));
                        }
                        throw $e;
                    }
                    if ($saved) {
                        $id = $class->get('id');
                        Site::addNewMember($classname, $id, $site);
                        $class = RouteRead::_newEntity($classname, $id);
                        if ('id' === (self::PLACED[$classname][1] ?? '')) {
                            if (StoragePools::canHidePlace()) {
                                self::_assertGroupsSeen($classname, StoragePools::groupsAndMaster((int)$id, $classname)[0], $vars);
                            }
                            self::_assignPool((int)$id, $poolID, $choice);
                        }
                        self::_assertPlacesSeen($classname, $placesBefore, $vars);
                        if ('host' === $classname && !empty($vars->macs)) {
                            $class->addMacsOrRefuse(
                                (array)$vars->macs,
                                static function ($mac) use ($vars) {
                                    return self::_macField($vars, $mac);
                                }
                            );
                        }
                        // A group's grants need its id; see the group arm of
                        // _applyCreateAssociations() (#2395).
                        if ('group' === $classname) {
                            if (isset($vars->snapins)) {
                                $class->addSnapin($vars->snapins);
                            }
                            if (isset($vars->printers)) {
                                $class->addPrinter($vars->printers);
                            }
                            if (isset($vars->modules)) {
                                $class->addModule($vars->modules);
                            }
                        }
                        // An object that does not read back answers 404, so it is
                        // checked before the COMMIT.
                        RouteTasking::_requireFound(RouteRead::_newEntity($classname, $id));
                    } else {
                        self::_refuseBadReference($classname, $classVars, $vars);
                        throw new RouteProblem(
                            HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                        );
                    }

                    return $id;
                }
            );
            return (int)$id;
        } catch (DuplicateKey $e) {
            throw self::_duplicate($e);
        } catch (\Exception $e) {
            self::_rethrowRestart($e);
            self::_refuseBadReference($classname, $classVars, $vars, $e);
            self::_refuseMulticast($classname, $e);
            throw RouteProblem::caughtWrite($e);
        }
    }
    /**
     * The field of a create that carried a MAC.
     *
     * For the refusal of a MAC that another request stored between the check
     * and the write (#4508): it names the field, as the check does.
     *
     * @param object $vars The body, after _applyCreateAssociations().
     * @param mixed  $mac  The taken MAC.
     *
     * @return string
     */
    private static function _macField($vars, $mac)
    {
        // `macs` holds the MACs of the other two by now, so it is not asked.
        foreach (['primac', 'mac'] as $name) {
            $sent = array_map('strval', Host::parseMacList((array)($vars->$name ?? [])));
            if (in_array(Host::macToLower((string)$mac), $sent, true)) {
                return $name;
            }
        }
        return 'macs';
    }
    /**
     * A session that no storage node can send (#4172) is a 422 on v2, as a host
     * task and a group task with that refusal. The older prefixes keep the 400.
     *
     * @param string     $classname The class of the write.
     * @param \Throwable $e         What the save threw.
     *
     * @throws RouteProblem
     *
     * @return void
     */
    private static function _refuseMulticast($classname, \Throwable $e)
    {
        if ('multicastsession' === $classname && $e instanceof DeployRefused && ApiVersion::isV2()) {
            throw RouteProblem::message($e->getMessage(), HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY);
        }
    }
    /**
     * The answer for a write that hit a unique key: 409 resource.duplicate (#2756).
     *
     * One errors[] entry per clashing field, in the shape of _fieldProblem().
     * The text names fields and never the value the client sent. The legacy
     * `error` key is the same text as `detail` on both prefixes (ADR 0049).
     * Nothing was written.
     *
     * @param DuplicateKey $e The refused insert.
     *
     * @return RouteProblem
     */
    public static function _duplicate(DuplicateKey $e)
    {
        $code = 'resource.duplicate';
        $errors = [];
        foreach ($e->fields() as $field) {
            $errors[] = [
                'field' => $field,
                'code' => $code,
                'message' => _('This value is already in use')
            ];
        }
        $extra = ['code' => $code];
        if (count($errors) > 0) {
            $extra['errors'] = $errors;
        }
        return RouteProblem::message(
            $e->sentence(),
            HTTPResponseCodes::HTTP_CONFLICT,
            $extra
        );
    }
    /**
     * Answers 413 when PHP dropped the body of an upload over post_max_size,
     * so the handler does not report that no file was sent (#3662).
     * The same when PHP dropped the files over max_file_uploads, so the
     * handler does not report success for files it never got.
     *
     * @throws RouteProblem
     *
     * @return void
     */
    private static function _refuseDroppedUpload()
    {
        $limit = (string)ini_get('post_max_size');
        if (UploadLimit::postDropped($_SERVER, $_POST, $_FILES, $limit)) {
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_PAYLOAD_TOO_LARGE,
                json_encode(['error' => UploadLimit::tooLargeMessage($limit)])
            );
        }
        if (UploadLimit::filesDropped()) {
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_PAYLOAD_TOO_LARGE,
                json_encode(['error' => UploadLimit::tooManyMessage()])
            );
        }
    }
    /**
     * Creates a Snapin from a multipart/form-data POST that includes
     * the snapin file. The UI's snapin add flow accepts an uploaded
     * file; the generic JSON `create` endpoint does not, so this is
     * the API-side counterpart for that flow.
     *
     * Maps the same exception types as the helper but with REST-
     * conventional codes: validation -> 400, transport/save -> 500.
     * The UI page deliberately preserves the legacy 400 for SSH/SFTP
     * RuntimeExceptions. See
     * docs/adr/0001-api-ui-http-status-divergence.md.
     *
     * @return int The id of the new snapin.
     */
    public static function createSnapinWithFile()
    {
        try {
            self::_refuseDroppedUpload();
            if (empty($_FILES['snapinfile']['name'])
                || (int)($_FILES['snapinfile']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE
            ) {
                throw RouteProblem::message(
                    _('A file must be uploaded via the "snapinfile" multipart field'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
            self::_refuseSharedSnapin($_POST['allowRemotePull'] ?? null);
            $Snapin = Snapin::uploadAndCreate($_POST, $_FILES);
            return (int)$Snapin->get('id');
        } catch (RouteProblem $e) {
            // An answer already, and a \RuntimeException: not for the arm below.
            throw $e;
        } catch (DuplicateKey $e) {
            // #2756: the create lost a race on a unique key. Nothing was
            // written and the uploaded file was taken back off the node.
            throw self::_duplicate($e);
        } catch (SnapinFileProtected $e) {
            // #3910: a snapin in Recently Deleted needs the file.
            throw RouteProblem::coded(HTTPResponseCodes::HTTP_CONFLICT, 'request.conflict', $e->getMessage());
        } catch (\InvalidArgumentException $e) {
            // JSON, not bare text: ADR 0049 rule 5. The 400 text is a
            // deliberate refusal and stays in the body.
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(['error' => $e->getMessage()])
            );
        } catch (\RuntimeException $e) {
            // #4165: a storage group that the user cannot see.
            $refusal = RouteStoragePools::refusal($e);
            if (null !== $refusal) {
                throw $refusal;
            }
            // Covers SnapinSaveException (subclass) and any SSH/SFTP failure.
            // The text names a storage node address and a remote path, so
            // it goes to the log and the emitter redacts the body.
            Problem::logInternal($e, 'snapin upload');
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                json_encode(['error' => $e->getMessage()])
            );
        }
    }
    /**
     * Uploads one or more snapin files to a Storage Group's Master
     * Node over SFTP. Pure transport — does not create or modify any
     * Snapin DB row. After upload, the FOGSyncReplicator daemon
     * propagates the files to the group's other nodes on its normal
     * cycle.
     *
     * Closes #823.
     *
     * Multi-file: pass files as snapinfiles[]=@file1 snapinfiles[]=@file2.
     * Collision: a file that a snapin row names at the same place is
     * refused with 409 resource.duplicate, field snapinfiles, and nothing is
     * written (scorecard row 62), by the rule createwithfile uses (row 22).
     * A name that a snapin takes during the upload gets the same 409.
     * A file that a snapin in Recently Deleted needs is refused with 409
     * request.conflict (#3910). A file at that name that no snapin needs is
     * overwritten.
     *
     * @param int $id Storage Group ID
     *
     * @return void
     */
    public static function uploadSnapinFiles($id)
    {
        try {
            self::_refuseDroppedUpload();
            // As GET /storagegroup/{id} (#4143). The v1 path has no class
            // segment, so the dispatcher did not ask.
            Authorization::assertApiObjectScope('storagegroup', (int)$id);
            $StorageGroup = new StorageGroup((int)$id);
            if (self::_refuseHidden('storagegroup', $id)
                || !$StorageGroup->isValid()
            ) {
                throw new RouteProblem(
                    HTTPResponseCodes::HTTP_NOT_FOUND,
                    Problem::notFound('storagegroup')
                );
            }
            if (empty($_FILES['snapinfiles']['name'])
                || !is_array($_FILES['snapinfiles']['name'])
            ) {
                throw new RouteProblem(
                    HTTPResponseCodes::HTTP_BAD_REQUEST,
                    json_encode(
                        [
                            'error' => _('One or more files must be uploaded'
                                . ' via the "snapinfiles[]" multipart field')
                        ]
                    )
                );
            }
            $StorageNode = $StorageGroup->getMasterStorageNode();
            if (!$StorageNode || !$StorageNode->isValid()) {
                throw new RouteProblem(
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                    json_encode(
                        [
                            'error' => _('Storage Group has no reachable'
                                . ' Master Node')
                        ]
                    )
                );
            }
            Snapin::uploadFilesToNode(
                $StorageNode,
                $_FILES['snapinfiles'],
                (int)$StorageGroup->get('id')
            );
        } catch (RouteProblem $e) {
            // An answer already, and a \RuntimeException: not for the arm below.
            throw $e;
        } catch (DuplicateKey $e) {
            // Scorecard row 62: a snapin names one of the files here.
            throw self::_duplicate($e);
        } catch (SnapinFileProtected $e) {
            // #3910: a snapin in Recently Deleted needs one of the files.
            throw RouteProblem::coded(HTTPResponseCodes::HTTP_CONFLICT, 'request.conflict', $e->getMessage());
        } catch (\InvalidArgumentException $e) {
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(['error' => $e->getMessage()])
            );
        } catch (\RuntimeException $e) {
            Problem::logInternal($e, 'snapin upload');
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                json_encode(['error' => $e->getMessage()])
            );
        }
    }
}
