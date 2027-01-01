<?php
/**
 * Image routes: pins, integrity, generations and restore, image transfer grants, and boot-pin revoke.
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

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Boot\FosTlsPin;
use FOG\Exception\DeployRefused;
use FOG\Items\BootPin;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Managers\BootPinManager;
use FOG\Net\ContentEndpoint;
use FOG\Net\ContentToken;
use FOG\Service\RemotePull;
use FOG\Util\ImageEngineChange;
use FOG\Util\ImageEngineJob;
use FOG\Util\ImageGenerations;
use FOG\Util\ImageIntegrity;
use FOG\Util\ImageMoveJob;
use FOG\Util\ImagingEngine;
use FOG\Util\StoragePools;
use FOG\Util\WimEdition;
use FOG\Util\WimImport;

/**
 * Image routes: pins, integrity, generations and restore, image transfer grants, and boot-pin revoke.
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class RouteImages extends FOGBase
{
    /**
     * The optional JSON body of the two boot PIN routes, decoded once.
     *
     * The one parse _pinMinutes() and _pinUnattended() share, so the two
     * cannot disagree on what an empty or a malformed body is.
     *
     * @param bool $malformed Set true when the body is not valid JSON.
     *
     * @return object|null The body object, or null for a missing, empty or
     *                     whitespace-only body, one that is not a JSON
     *                     object, or one that is not valid JSON.
     */
    private static function _pinBody(&$malformed)
    {
        $malformed = false;
        $raw = trim(RouteRequest::_rawRequestBody());
        if ('' === $raw) {
            return null;
        }
        $vars = json_decode($raw);
        if (JSON_ERROR_NONE !== json_last_error()) {
            $malformed = true;
            return null;
        }
        return is_object($vars) ? $vars : null;
    }
    /**
     * The PIN lifetime a request body asks for, or null for the default.
     *
     * The body is optional. A missing, empty or whitespace-only body, or one
     * without a `minutes` key, means the default. A `minutes` key is always
     * handed on, so BootPin refuses a value that is not an int in range with
     * 400. An explicit null counts as present, so it becomes false and is
     * refused. A body that is not valid JSON is refused the same way: a
     * typo must not issue a PIN with a lifetime nobody asked for.
     *
     * @return mixed An int to validate, false to be refused, or null.
     */
    private static function _pinMinutes()
    {
        $vars = self::_pinBody($malformed);
        if ($malformed) {
            return false;
        }
        if (null === $vars || !property_exists($vars, 'minutes')) {
            return null;
        }
        return $vars->minutes ?? false;
    }
    /**
     * Whether an image PIN request body asks for an unattended PIN (#2639).
     *
     * The sibling of _pinMinutes(), for POST /image/{id}/pin only. A missing
     * or empty body, or one without an `unattended` key, means false. A body
     * that is not valid JSON also gives false here: _pinMinutes() already
     * hands that body on to be refused with 400. Only JSON true or false is
     * accepted; anything else ("yes", 1, "true", null) is refused with 400,
     * as a bad `minutes` is, so a typo never issues a PIN that skips the
     * confirm screen.
     *
     * @throws \Exception With code 400 for a value that is not a boolean.
     *
     * @return bool
     */
    private static function _pinUnattended()
    {
        $vars = self::_pinBody($malformed);
        if (null === $vars || !property_exists($vars, 'unattended')) {
            return false;
        }
        if (!is_bool($vars->unattended)) {
            throw new \Exception(
                _('unattended must be true or false.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        return $vars->unattended;
    }
    /**
     * Requests a boot PIN for one multicast session. The PIN is in this
     * answer and nowhere else, ever: only its hash is stored.
     *
     * @param int $id the multicast session
     *
     * @return array `id`, `pin` and `expires`.
     */
    public static function multicastSessionPin($id)
    {
        // BootPin::issueForSession() answers 404 for a session this caller
        // cannot see (site scope); a plugin scope listener is consulted here.
        Authorization::assertApiObjectScope('multicastsession', (int)$id);
        try {
            $issued = BootPin::issueForSession(
                (int)$id,
                (int)self::$FOGUser->get('id'),
                self::_pinMinutes()
            );
        } catch (\Exception $e) {
            throw RouteProblem::caughtFor($e, 'multicastsession');
        }
        return [
            'id' => $issued['id'],
            'pin' => $issued['pin'],
            'expires' => $issued['expires']
        ];
    }
    /**
     * Requests a boot PIN for one image. The PIN is in this answer and
     * nowhere else, ever: only its hash is stored.
     *
     * @param int $id the image
     *
     * @return array `id`, `pin` and `expires`.
     */
    public static function imagePin($id)
    {
        // BootPin::issueForImage() answers 404 for an image this caller
        // cannot see (site scope); a plugin scope listener is consulted here.
        Authorization::assertApiObjectScope('image', (int)$id);
        try {
            // Read before the PIN is issued, so a bad value stores nothing.
            $minutes = self::_pinMinutes();
            $unattended = self::_pinUnattended();
            $issued = BootPin::issueForImage(
                (int)$id,
                (int)self::$FOGUser->get('id'),
                $minutes,
                $unattended
            );
        } catch (\Exception $e) {
            throw RouteProblem::caughtFor($e, 'image');
        }
        return [
            'id' => $issued['id'],
            'pin' => $issued['pin'],
            'expires' => $issued['expires']
        ];
    }
    /**
     * The integrity result of one image on each of its storage nodes.
     *
     * @param int $id the image
     *
     * @return array
     */
    public static function imageIntegrity($id)
    {
        Authorization::assertApiObjectScope('image', (int)$id);
        if (!(new Image((int)$id))->isValid()) {
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound('image')
            );
        }
        return ['rows' => ImageIntegrity::apiRows(ImageIntegrity::rows((int)$id))];
    }
    /**
     * The archived generations of one image, and its restore requests.
     *
     * @param int $id the image
     *
     * @return array
     */
    public static function imageGenerations($id)
    {
        Authorization::assertApiObjectScope('image', (int)$id);
        if (!(new Image((int)$id))->isValid()) {
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound('image')
            );
        }
        return ImageGenerations::listFor((int)$id);
    }
    /**
     * Reads the editions of the WIM file in the folder of one image (#3574).
     *
     * @param int $id the image
     *
     * @return array
     */
    public static function imageWim($id)
    {
        Authorization::assertApiObjectScope('image', (int)$id);
        try {
            return WimImport::read((int)$id);
        } catch (\Exception $e) {
            throw self::_refusal($e);
        }
    }
    /**
     * Imports one index of that file. The answer is 202: a storage node must
     * verify the image before it can deploy.
     *
     * @param int $id the image
     *
     * @return array
     */
    public static function imageWimImport($id)
    {
        Authorization::assertApiObjectScope('image', (int)$id);
        $given = RouteRequest::_requestObject();
        $index = $given->index ?? null;
        if (!is_int($index) || $index < 1) {
            throw RouteProblem::coded(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                'request.invalid',
                _('index must be a whole number, 1 or more.')
            );
        }
        // Optional: a client that does not send it gets no check of the file.
        if (property_exists($given, 'fileId') && !is_string($given->fileId)) {
            throw RouteProblem::coded(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                'request.invalid',
                _('fileId must be the text that the read of the file gave.')
            );
        }
        // As the page does (ImageManagement::importwimPost()).
        try {
            $body = WimImport::import((int)$id, $index, $given->fileId ?? null);
        } catch (\Exception $e) {
            throw self::_refusal($e);
        }
        Audit::record(WimImport::auditRow((int)$id, (string)(new Image((int)$id))->get('name'), $index));

        return $body;
    }
    /**
     * Makes a new image of one index of that file (#3571). The answer is 201.
     *
     * The route asks for image.create. This also reads the file of the owner,
     * so image.edit is asked here.
     *
     * @param int $id the image that holds the file
     *
     * @return array
     */
    public static function imageWimEdition($id)
    {
        try {
            Authorization::assertPermission('image.edit');
        } catch (\Exception $e) {
            throw RouteProblem::caught($e);
        }
        Authorization::assertApiObjectScope('image', (int)$id);
        // Before the body: the answer of an image out of scope.
        if (!(new Image((int)$id))->isValid()) {
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound('image')
            );
        }
        $body = RouteRequest::_requestObject();
        $name = $body->name ?? null;
        $index = $body->index ?? null;
        if (!is_string($name) || !is_int($index) || $index < 1) {
            throw RouteProblem::coded(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                'request.invalid',
                is_string($name)
                    ? _('index must be a whole number, 1 or more.')
                    : _('An image name is required')
            );
        }
        // As the page does (ImageManagement::createwimeditionPost()).
        try {
            $newID = WimEdition::create((int)$id, $name, $index);
        } catch (\Exception $e) {
            throw self::_refusal($e);
        }
        Audit::record(WimEdition::auditRow($newID, trim($name), $index));

        return ['id' => $newID];
    }
    /**
     * Tells if the imaging engine of one image can change, and everything
     * that stops it (#3691). It changes nothing, so a refused preview is an
     * answer and not an error.
     *
     * While FOG changes the engine of an image with data (#3643), it gives
     * the progress in `job` and asks no storage node.
     *
     * @param int $id the image
     *
     * @return array
     */
    public static function imageEngine($id)
    {
        self::_scopedImage($id);
        // As the page does (ImageManagement::enginepreviewPost()).
        try {
            $job = ImageEngineJob::view((int)$id);
            if (null !== $job) {
                return self::_engineChanging($job);
            }
            $body = ImageEngineChange::preview((int)$id, Authorization::can('image.delete'));
        } catch (\Exception $e) {
            throw self::_refusal($e);
        }
        // The dialog of the page needs the name. A client has the image.
        unset($body['name']);
        // A user who may not delete the data, or not see where it is, gets it
        // as a refusal.
        $body['hasData'] = ($body['hasData'] ?? false)
            || [] !== array_intersect(['data', 'generations'], array_column($body['refusals'], 'code'));

        return $body + ['willDelete' => [], 'generations' => [], 'job' => null];
    }
    /**
     * The answer of imageEngine() while a job deletes the data of the image.
     *
     * @param array $job The job, as ImageEngineJob::view() gives it.
     *
     * @return array
     */
    private static function _engineChanging(array $job): array
    {
        return [
            'from' => $job['from'],
            'to' => $job['to'],
            'allowed' => false,
            'token' => '',
            'refusals' => [
                ['code' => 'state', 'text' => ImagingEngine::stateRefusal(ImagingEngine::DATA_CHANGING)]
            ],
            'warnings' => [],
            'schedules' => [],
            'notChecked' => [],
            'hasData' => true,
            'willDelete' => [],
            'generations' => [],
            'job' => $job
        ];
    }
    /**
     * Changes the imaging engine of one image. It needs the token of
     * imageEngine(), so it refuses an image that changed after it.
     *
     * With `deleteData` it starts the job that deletes the data of the image
     * first (#3643), and the answer has that `job`. The route asks for
     * image.edit; a delete needs more, see _assertMayDeleteData().
     *
     * @param int $id the image
     *
     * @return array
     */
    public static function imageEngineChange($id)
    {
        // Before the body: the answer of an image out of scope.
        $Image = self::_scopedImage($id);
        $given = RouteRequest::_requestObject();
        foreach ([
            'engine' => _('Imaging engine must be partclone or wim.'),
            'token' => _('token must be the text that the preview gave.')
        ] as $field => $text) {
            if (!is_string($given->{$field} ?? null)) {
                throw RouteProblem::coded(
                    HTTPResponseCodes::HTTP_BAD_REQUEST,
                    'request.invalid',
                    $text
                );
            }
        }
        if (property_exists($given, 'deleteData') && !is_bool($given->deleteData)) {
            throw RouteProblem::coded(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                'request.invalid',
                _('deleteData must be true or false.')
            );
        }
        // As the page does (ImageManagement::changeenginePost()).
        if ($given->deleteData ?? false) {
            self::_assertMayDeleteData((int)$id);
            try {
                $job = ImageEngineJob::request((int)$id, $given->engine, $given->token);
            } catch (\Exception $e) {
                throw self::_refusal($e);
            }
            Audit::record(
                ImageEngineJob::auditRow(
                    Audit::IMAGE_ENGINE_DELETE_REQUESTED,
                    (int)$id,
                    (string)$Image->get('name'),
                    $job['from'],
                    $job['to']
                )
            );

            return ['job' => $job];
        }
        try {
            $body = ImageEngineChange::change((int)$id, $given->engine, $given->token);
        } catch (\Exception $e) {
            throw self::_refusal($e);
        }
        Audit::record(
            ImageEngineChange::auditRow(
                (int)$id,
                (string)$Image->get('name'),
                $body['from'],
                $body['engine']
            )
        );

        return $body;
    }
    /**
     * Starts a stopped change of the engine again (#3643). It deletes files,
     * so it asks what the start asked.
     *
     * @param int $id the image
     *
     * @return array
     */
    public static function imageEngineRetry($id)
    {
        $Image = self::_scopedImage($id);
        self::_assertMayDeleteData((int)$id);
        // As the page does (ImageManagement::retryenginePost()).
        try {
            $job = ImageEngineJob::retry((int)$id);
        } catch (\Exception $e) {
            throw self::_refusal($e);
        }
        Audit::record(
            ImageEngineJob::auditRow(
                Audit::IMAGE_ENGINE_DELETE_RETRIED,
                (int)$id,
                (string)$Image->get('name'),
                $job['from'],
                $job['to'],
                $job['started']
            )
        );

        return ['job' => $job];
    }
    /**
     * Ends a change of the engine that deletes files, and keeps the engine
     * (#3643).
     *
     * @param int $id the image
     *
     * @return array
     */
    public static function imageEngineCancel($id)
    {
        $Image = self::_scopedImage($id);
        // As the page does (ImageManagement::cancelenginePost()).
        try {
            // Read first: the cancel removes the job, and the audit row names
            // both engines.
            $job = ImageEngineJob::view((int)$id);
            if (null === $job) {
                throw ImageEngineChange::refuse(_('The imaging engine of this image is not being changed.'));
            }
            $body = ImageEngineJob::cancel((int)$id);
        } catch (\Exception $e) {
            throw self::_refusal($e);
        }
        Audit::record(
            ImageEngineJob::auditRow(
                Audit::IMAGE_ENGINE_DELETE_CANCELED,
                (int)$id,
                (string)$Image->get('name'),
                $job['from'],
                $job['to'],
                $body['deleted']
            )
        );

        return $body;
    }
    /**
     * The post-download scripts assigned to one image (#4608), read or replaced.
     *
     * @param int  $id      the image
     * @param bool $replace true for the PUT
     *
     * @return array
     */
    public static function postDownloadScripts($id, bool $replace): array
    {
        $image = self::_scopedImage($id);
        $scripts = \FOG\Util\ImagePostDownloadScripts::class;
        if ($replace) {
            Authorization::assertPermission('postdownload.edit');
            $body = RouteRequest::_requestObject();
            $rows = $body->assignments ?? null;
            if (!is_array($rows) || array_keys(get_object_vars($body)) !== ['assignments']) {
                throw RouteProblem::coded(422, 'validation.invalid', _('Expected an assignments list.'));
            }
            foreach ($rows as $row) {
                if (!$row instanceof \stdClass || array_diff(
                    array_keys(get_object_vars($row)),
                    ['ownerGroupId', 'scriptName', 'position', 'enabled']
                )) {
                    throw RouteProblem::coded(422, 'validation.invalid', _('Invalid image script assignment.'));
                }
            }
            $tag = ETag::ifMatch();
            if ('' === $tag) {
                throw RouteProblem::coded(428, 'request.invalid', _('Set If-Match to the assignment list ETag.'));
            }
            try {
                $view = $scripts::replace($image, array_map('get_object_vars', $rows), $tag);
            } catch (RouteProblem $error) {
                // A scope refusal keeps its own code.
                throw $error;
            } catch (\RuntimeException | DeployRefused $error) {
                $status = (int)$error->getCode();
                $codes = [
                    403 => 'auth.forbidden',
                    404 => 'image.not_found',
                    409 => 'request.conflict',
                    412 => 'request.precondition_failed',
                    422 => 'validation.invalid',
                ];
                if (isset($codes[$status])) {
                    throw RouteProblem::coded($status, $codes[$status], $error->getMessage());
                }
                throw $error;
            }
        } else {
            $view = $scripts::view($image);
        }
        $headers = ['Cache-Control: no-store'];
        if ($view['editable']) {
            $view['etag'] = $scripts::revision($view);
            $headers[] = 'ETag: ' . $view['etag'];
        }
        unset($view['ownersByGroup']);
        return [HTTPResponseCodes::HTTP_SUCCESS, $view, $headers];
    }

    /**
     * Where the files of one image are, where they can go, and the move that
     * runs now (#3128). It reads the database only.
     *
     * @param int $id the image
     *
     * @return array
     */
    public static function imagePools($id)
    {
        self::_scopedImage($id);
        // As the page does (ImageManagement::_moveBody()).
        try {
            return ['nodes' => ImageMoveJob::places((int)$id), 'job' => self::_poolJob((int)$id)];
        } catch (\Exception $e) {
            throw self::_refusal($e);
        }
    }
    /**
     * Starts a move of the files of one image to another storage pool of the
     * same storage node.
     *
     * @param int $id the image
     *
     * @return array
     */
    public static function imagePoolMove($id)
    {
        // Before the body: the answer of an image out of scope.
        self::_scopedImage($id);
        $given = RouteRequest::_requestObject();
        foreach (['nodeID', 'poolID'] as $field) {
            if (!is_int($given->{$field} ?? null) || $given->{$field} < 1) {
                throw RouteProblem::coded(
                    HTTPResponseCodes::HTTP_BAD_REQUEST,
                    'request.invalid',
                    sprintf(_('%s must be a whole number above 0.'), $field)
                );
            }
        }
        try {
            ImageMoveJob::request((int)$id, $given->nodeID, $given->poolID);
            return ['job' => self::_poolJob((int)$id)];
        } catch (\Exception $e) {
            throw self::_refusal($e);
        }
    }
    /**
     * Starts a stopped move again.
     *
     * @param int $id the image
     *
     * @return array
     */
    public static function imagePoolRetry($id)
    {
        self::_scopedImage($id);
        try {
            ImageMoveJob::retry((int)$id);
            return ['job' => self::_poolJob((int)$id)];
        } catch (\Exception $e) {
            throw self::_refusal($e);
        }
    }
    /**
     * Ends a move. The image stays in the pool that it uses now.
     *
     * @param int $id the image
     *
     * @return array
     */
    public static function imagePoolCancel($id)
    {
        self::_scopedImage($id);
        try {
            return ['folders' => ImageMoveJob::cancel((int)$id)['folders']];
        } catch (\Exception $e) {
            throw self::_refusal($e);
        }
    }
    /**
     * The move of an image, as jobOut().
     *
     * @param int $id the image
     *
     * @return array|null null for no move, and for one that the user may not see
     */
    private static function _poolJob(int $id): ?array
    {
        $job = ImageMoveJob::status($id);
        // For the image page only.
        unset($job['shown'], $job['snapins']);
        return null === $job ? null : self::jobOut($job);
    }
    /**
     * A job of an image for an answer: its times in UTC, and null for a value
     * that is not there (ADR 0050).
     *
     * @param array $job status() of ImageMoveJob or ImageEngineJob
     *
     * @return array
     */
    public static function jobOut(array $job): array
    {
        foreach (['created', 'updated'] as $field) {
            $job[$field] = V1Shape::dateTimeOut($job[$field], V1Shape::DATETIME, RoutePrefixShim::_v1Context());
        }
        $job['createdBy'] = '' === $job['createdBy'] ? null : $job['createdBy'];
        return $job;
    }
    /**
     * Refuses a caller who may not delete the data of an image and change its
     * engine. A host outside their scope that uses the image refuses too, as
     * it does for a delete of the image.
     *
     * Both permissions here: the one of the route is one of the two.
     *
     * @param int $id the image
     *
     * @throws RouteProblem 403, 409, or 500 when it cannot be read
     *
     * @return void
     */
    private static function _assertMayDeleteData(int $id): void
    {
        try {
            Authorization::assertPermission('image.edit');
            Authorization::assertPermission('image.delete');
        } catch (\Exception $e) {
            throw RouteProblem::caught($e);
        }
        try {
            Image::assertDeleteInScope([$id]);
        } catch (\Exception $e) {
            throw self::_refusal($e);
        }
    }
    /**
     * One image, when the caller may see it. An image out of scope and a
     * missing one get the same answer on v1 and v2.
     *
     * @param int $id the image
     *
     * @throws RouteProblem
     *
     * @return Image
     */
    private static function _scopedImage($id): Image
    {
        Authorization::assertApiObjectScope('image', (int)$id);
        $Image = new Image((int)$id);
        if (!$Image->isValid()) {
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound('image')
            );
        }
        return $Image;
    }
    /**
     * Asks for one archived generation to be restored as a new image.
     *
     * The new image is disabled until the service has rebuilt and checked
     * every file. The answer is 202.
     *
     * @param int $id  the image
     * @param int $gen the generation
     *
     * @return array
     */
    public static function imageRestore($id, $gen)
    {
        // As the page does (ImageManagement::restoregenerationPost()).
        return self::_generationRequest(
            $id,
            $gen,
            function ($Image) use ($gen) {
                try {
                    return ImageGenerations::requestRestore($Image, (int)$gen);
                } catch (\RuntimeException $e) {
                    throw RouteStoragePools::groupRefusal($e, 'sourceImageId');
                }
            },
            [ImageGenerations::class, 'restoreAuditRow']
        );
    }
    /**
     * Asks for one archived generation to be deleted. The service removes it
     * on its next pass. The answer is 202.
     *
     * @param int $id  the image
     * @param int $gen the generation
     *
     * @return array
     */
    public static function imageGenerationDelete($id, $gen)
    {
        // As the page does (ImageManagement::deletegenerationPost()).
        return self::_generationRequest(
            $id,
            $gen,
            function ($Image) use ($id, $gen) {
                return ImageGenerations::requestDelete((int)$id, (int)$gen);
            },
            [ImageGenerations::class, 'deleteAuditRow']
        );
    }
    /**
     * Protects or unprotects one generation, or names it. The answer is 200
     * with the updated row.
     *
     * @param int $id  the image
     * @param int $gen the generation
     *
     * @return array
     */
    public static function imageGenerationUpdate($id, $gen)
    {
        // As the page does (ImageManagement::updategenerationPost()).
        return self::_generationRequest(
            $id,
            $gen,
            function ($Image) use ($id, $gen) {
                return ImageGenerations::requestUpdate(
                    (int)$id,
                    (int)$gen,
                    RouteRequest::_jsonBody()
                );
            },
            [ImageGenerations::class, 'updateAuditRow']
        );
    }
    /**
     * The shared body of imageRestore(), imageGenerationDelete() and
     * imageGenerationUpdate(): scope check, load the image (404), run the
     * work, audit it.
     *
     * @param int      $id     the image
     * @param int      $gen    the generation
     * @param callable $work   takes the Image, returns the body
     * @param callable $audit  builds the audit row from (id, name, generation)
     *
     * @return array What the work returned.
     */
    private static function _generationRequest(
        $id,
        $gen,
        callable $work,
        callable $audit
    ) {
        Authorization::assertApiObjectScope('image', (int)$id);
        $Image = new Image((int)$id);
        if (!$Image->isValid()) {
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound('image')
            );
        }
        try {
            $body = $work($Image);
        } catch (RouteProblem $e) {
            throw $e;
        } catch (\Exception $e) {
            throw self::_refusal($e);
        }
        Audit::record($audit((int)$id, $Image->get('name'), (int)$gen));

        return $body;
    }
    /**
     * The answer for a refusal of ImageGenerations, WimImport,
     * ImageEngineChange, ImageEngineJob or ImageMoveJob: its exception code is the status. A 400
     * (Image::save() refusing the derived name or path, or an engine that FOG
     * does not know) stays a 400. It names no problem code, so the answer has
     * the code of its status.
     *
     * @param \Exception $e the refusal
     *
     * @return RouteProblem
     */
    private static function _refusal(\Exception $e)
    {
        $status = (int)$e->getCode();
        if (!in_array($status, [
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            HTTPResponseCodes::HTTP_NOT_FOUND,
            HTTPResponseCodes::HTTP_CONFLICT
        ], true)) {
            $status = HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
        }
        return new RouteProblem($status, json_encode(['error' => $e->getMessage()]));
    }
    /**
     * Revokes a boot PIN.
     *
     * @param int $id the PIN row
     *
     * @return array
     */
    public static function bootPinRevoke($id)
    {
        // Through the manager, which only acts on a PIN whose target this
        // caller can see: the id arrives from the URL.
        if (!(new BootPinManager())->revokeMany([(int)$id])) {
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound('bootpin')
            );
        }
        return ['id' => (int)$id, 'msg' => _('success')];
    }
    /**
     * Throws a 404 unless the request is on /api/v1, and a 401 unless a
     * Bearer API token authenticated it (ADR 0055, D3).
     *
     * Shared by the image transfer, the peer version, the peer approval and
     * the metrics (ADR 0067, D2) routes.
     *
     * The permission gate runs before a handler, so an unversioned caller
     * without the route's permission sees its 403 first.
     *
     * @param string $node The node that the 404 names.
     *
     * @throws RouteProblem 404 or 401.
     *
     * @return void
     */
    public static function _requireImageTransfer($node = 'imagetransfer')
    {
        if (!Problem::$strict) {
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound($node)
            );
        }
        // These routes are for another machine, which holds an API token. An
        // image grant names that token, so content.php can check it on every
        // request. The peer approval looks the token up, and the metrics
        // route reads its own scope list. A session, basic auth or the
        // legacy token pair has no such row.
        if (RouteAuth::bearerTokenID() < 1) {
            throw RouteProblem::coded(
                HTTPResponseCodes::HTTP_UNAUTHORIZED,
                'auth.bearer_required',
                _('This route needs a Bearer API token.'),
                ['WWW-Authenticate: Bearer']
            );
        }
    }
    /**
     * Chooses the node that serves an image to a pull (ADR 0055, D3a).
     *
     * The candidates are the enabled nodes of the image's storage groups. The
     * master of the image's primary group goes first, when
     * ContentToken::nodeOffer() gives an offer for it. Otherwise the lowest
     * node id that gives one is chosen. The source chooses, not the puller.
     *
     * @param int $imageID    The image.
     * @param int $generation The image's current generation.
     *
     * @return array ['offer' => nodeOffer() result, 'nodeID' => int], or
     *               ['reason' => 'not_verified' or 'no_serving_node']
     */
    private static function _imageTransferNode($imageID, $generation)
    {
        $rows = self::_imageTransferCandidates(
            [(int)$imageID => (int)$generation]
        );
        $nodes = [];
        $pins = [];
        return self::_imageTransferChoose(
            $imageID,
            $generation,
            $rows[(int)$imageID] ?? [],
            $nodes,
            $pins
        );
    }
    /**
     * Loads the candidate nodes of many images in one query (ADR 0055, D3a).
     *
     * Only a node with a verified row for the image's generation is a
     * candidate, so the query starts at the verified rows. The list asks for
     * every listed image at once, and the grant for one: the data loading is
     * the only thing that differs between them. A node that the caller cannot
     * see, or whose storage group the caller cannot see, is no candidate
     * (#4174).
     *
     * @param array $generations Image id => the image's current generation.
     *
     * @return array Image id => rows of ngmID, ngmIsMasterNode and igaPrimary.
     */
    private static function _imageTransferCandidates(array $generations)
    {
        if (count($generations) < 1) {
            return [];
        }
        $binds = [];
        $marks = [];
        foreach (array_keys($generations) as $i => $imageID) {
            $marks[] = ':i' . $i;
            $binds[':i' . $i] = (int)$imageID;
        }
        $out = [];
        $canHide = StoragePools::canHidePlace();
        $seen = [];
        foreach (ContentToken::rows(
            'SELECT DISTINCT `ivImageID`, `ivGeneration`, `ngmID`, '
            . '`ngmGroupID`, `ngmIsMasterNode`, `igaPrimary` '
            . 'FROM `imageVerifications` '
            . 'JOIN `nfsGroupMembers` ON `ngmID` = `ivNodeID` '
            . 'JOIN `imageGroupAssoc` ON `igaImageID` = `ivImageID` '
            . 'AND `igaStorageGroupID` = `ngmGroupID` '
            . 'WHERE `ivImageID` IN (' . implode(',', $marks) . ') '
            . 'AND `ivState` = \'verified\' AND `ngmIsEnabled` = \'1\'',
            $binds
        ) as $row) {
            $nodeID = (int)$row['ngmID'];
            $seen[$nodeID] = $seen[$nodeID] ?? (!$canHide
                || (Authorization::objectInScope('storagegroup', (int)$row['ngmGroupID'])
                    && Authorization::objectInScope('storagenode', $nodeID)));
            if (!$seen[$nodeID]) {
                continue;
            }
            $imageID = (int)$row['ivImageID'];
            // The generation is matched here so one query serves every image.
            if ((int)$row['ivGeneration'] === ($generations[$imageID] ?? null)) {
                $out[$imageID][] = $row;
            }
        }
        return $out;
    }
    /**
     * Picks the serving node from an image's candidates (ADR 0055, D3a).
     *
     * The one rule both the list and the grant use. The primary group's
     * master first, then the lowest node id, the first whose
     * ContentToken::nodeOffer() gives an offer.
     *
     * @param int   $imageID    The image.
     * @param int   $generation The image's current generation.
     * @param array $rows       The image's rows from _imageTransferCandidates().
     * @param array $nodes      StorageNode objects by id, filled as used, so a
     *                          list loads each node once.
     * @param array $pins       Live pins by URL, filled as used, so a list
     *                          probes this machine's TLS key once per URL.
     *
     * @return array ['offer' => nodeOffer() result, 'nodeID' => int], or
     *               ['reason' => 'not_verified' or 'no_serving_node']
     */
    private static function _imageTransferChoose(
        $imageID,
        $generation,
        array $rows,
        array &$nodes,
        array &$pins
    ) {
        if (count($rows) < 1) {
            return ['reason' => 'not_verified'];
        }
        $order = [];
        foreach ($rows as $row) {
            $first = '1' === (string)$row['ngmIsMasterNode']
                && '1' === (string)$row['igaPrimary'];
            $nodeID = (int)$row['ngmID'];
            // A node in two groups is first if it is the master in either.
            $order[$nodeID] = min($order[$nodeID] ?? 1, $first ? 0 : 1);
        }
        // The primary group's master first, then by node id.
        uksort(
            $order,
            function ($a, $b) use ($order) {
                return [$order[$a], $a] <=> [$order[$b], $b];
            }
        );
        // The offer reads only the image's id and generation.
        $image = (new Image())
            ->set('id', (int)$imageID)
            ->set('generation', (int)$generation);
        // Every candidate is a verified row already, so nodeOffer()'s own
        // verified lookup is answered without another query. Only that
        // lookup is answered: any other query nodeOffer() might make gets
        // no row, so a check added there later fails closed, not open.
        // The live pin is a TLS probe of this machine; it is cached by URL,
        // so a list of many images on one local node probes once.
        $io = [
            'rows' => function (string $sql): array {
                return false !== strpos($sql, 'imageVerifications')
                    ? [['ivID' => 1]]
                    : [];
            },
            'livePin' => function (string $url) use (&$pins): string {
                if (!isset($pins[$url])) {
                    $pins[$url] = (string)FosTlsPin::localPin($url);
                }
                return $pins[$url];
            },
        ];
        foreach (array_keys($order) as $nodeID) {
            if (!isset($nodes[$nodeID])) {
                $nodes[$nodeID] = new StorageNode($nodeID);
            }
            $offer = ContentToken::nodeOffer($image, $nodes[$nodeID], $io);
            if (null !== $offer) {
                return ['offer' => $offer, 'nodeID' => (int)$nodeID];
            }
        }
        return ['reason' => 'no_serving_node'];
    }
    /**
     * Whether the caller of an image transfer route can pull a WIM image.
     *
     * The pulling server names its imaging engines in the `engines` query
     * parameter, `partclone,wim` (#3577). An older one names none, and it
     * would store a WIM image as a Partclone image. So only the exact name
     * `wim` counts. A Partclone image never needs the parameter.
     *
     * @return bool
     */
    private static function _transferKnowsWim(): bool
    {
        return in_array(
            ImagingEngine::WIM,
            explode(',', (string)RouteRequest::queryParam('engines')),
            true
        );
    }
    /**
     * GET /imagetransfer: the images the caller may pull (ADR 0055, D3).
     *
     * v1 only, Bearer only. The images are the ones whose Allow remote pull
     * box is ticked and that the acting user's object scope allows, by the
     * fragment GET /image/list applies (Authorization::scopedObjectWhere()).
     * Core does not scope images by site; a plugin's listener can narrow
     * them (ADR 0055, D2). A WIM image is left out for a caller that does not
     * name that engine (_transferKnowsWim()). An edition is never listed: it
     * has no files of its own (#3571).
     *
     * @return array
     */
    public static function imageTransferList()
    {
        self::_requireImageTransfer();
        // Only an image whose Allow remote pull box is ticked is listed, in
        // the query. The scope is the fragment GET /image/list applies; it
        // folds in a plugin's API_SCOPE_WHERE and API_SCOPE_IDS.
        $where = ' WHERE `imageAllowRemotePull` = 1 AND `imageWimSourceID` IS NULL';
        if (!self::_transferKnowsWim()) {
            $where .= " AND `imageEngine` <> 'wim'";
        }
        $scope = Authorization::scopedObjectWhere('image', '`imageID`');
        if (null !== $scope && '' !== $scope) {
            $where .= ' AND (' . $scope . ')';
        }
        $images = ContentToken::rows(
            'SELECT `imageID`, `imageName`, `imageGeneration`, `imageDateTime` FROM `images`'
            . $where . ' ORDER BY `imageID`',
            []
        );
        // One query for every size, at each image's current generation.
        $sizes = [];
        foreach (ContentToken::rows(
            'SELECT `imfImageID`, SUM(`imfSize`) AS `total` '
            . 'FROM `imageManifestFiles` JOIN `images` '
            . 'ON `imageID` = `imfImageID` '
            . 'AND `imageGeneration` = `imfGeneration` '
            . 'GROUP BY `imfImageID`',
            []
        ) as $row) {
            $sizes[(int)$row['imfImageID']] = (int)$row['total'];
        }
        // One query for every candidate node, then the shared choice rule.
        $generations = [];
        foreach ($images as $row) {
            $generations[(int)$row['imageID']] = (int)$row['imageGeneration'];
        }
        $candidates = self::_imageTransferCandidates($generations);
        $nodes = [];
        $pins = [];
        $out = [];
        foreach ($images as $row) {
            $id = (int)$row['imageID'];
            $generation = (int)$row['imageGeneration'];
            $node = self::_imageTransferChoose(
                $id,
                $generation,
                $candidates[$id] ?? [],
                $nodes,
                $pins
            );
            $item = [
                'id' => $id,
                'name' => (string)$row['imageName'],
                'generation' => $generation,
                'size' => $sizes[$id] ?? 0,
                'transferable' => isset($node['offer']),
            ];
            $createdTime = RemotePull::captureTime($row['imageDateTime']);
            if ($item['transferable'] && null !== $createdTime) {
                $item['createdTime'] = $createdTime;
            }
            $out[] = $item;
        }

        return V1Shape::envelope($out, 0, count($out), null, null);
    }
    /**
     * POST /imagetransfer/{id}: a transfer grant for one image (ADR 0055, D4).
     *
     * v1 only, Bearer only. The grant names one node, the generation, the
     * sha256 of the manifest that node serves, the node's URL and pin, and a
     * transfer token. Only the token's sha256 is stored, with the API token
     * that minted it. The answer is never cached. A WIM image is a 409 for a
     * caller that does not name that engine (_transferKnowsWim()).
     *
     * @param int $id The image.
     *
     * @return array The grant. It holds a credential: a handler sends it with
     *               Cache-Control: no-store.
     */
    public static function imageTransferGrant($id)
    {
        self::_requireImageTransfer();
        $id = (int)$id;
        $image = ContentToken::rows(
            'SELECT `imageGeneration`, `imageEngine`, `imageWimIndex`, `imageWimAppliedBytes` '
            . 'FROM `images` WHERE `imageID` = :id AND `imageAllowRemotePull` = 1 '
            . 'AND `imageWimSourceID` IS NULL',
            [':id' => $id]
        )[0] ?? null;
        // A missing image, one without the Allow remote pull box, an edition
        // (#3571) and one outside the caller's scope answer alike.
        if (null === $image || !Authorization::objectInScope('image', $id)) {
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound('image')
            );
        }
        // After the 404, so an image the caller may not reach says nothing
        // about its engine. Before the token row, so none is stored.
        if (ImagingEngine::WIM === $image['imageEngine'] && !self::_transferKnowsWim()) {
            throw RouteProblem::coded(
                HTTPResponseCodes::HTTP_CONFLICT,
                'imagetransfer.engine_unsupported',
                _('This image uses an imaging engine that the pulling server did not name.')
            );
        }
        $generation = (int)$image['imageGeneration'];
        $node = self::_imageTransferNode($id, $generation);
        $manifest = isset($node['offer'])
            ? ContentEndpoint::manifestBody(
                $id,
                $generation,
                ['rows' => [ContentToken::class, 'rows']]
            )
            : null;
        if (!isset($node['offer']) || null === $manifest) {
            // No manifest rows is "not verified" too: nothing is pullable.
            $reason = isset($node['reason']) ? $node['reason'] : 'not_verified';
            throw RouteProblem::coded(
                HTTPResponseCodes::HTTP_CONFLICT,
                'imagetransfer.' . $reason,
                'no_serving_node' === $reason
                    ? _('No server that holds this image can serve it over HTTPS.')
                    : _('No server holds a verified copy of this image.')
            );
        }
        $definition = RouteImportExport::importExportPage('image', 'export');
        $row = null === $definition ? null : $definition->exportRow($id);
        if (null === $row) {
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound('image')
            );
        }
        // This cell names the storage groups. No puller reads it, so it is empty
        // when the caller cannot see one of them (#4174).
        if (StoragePools::canHidePlace()
            && 'storagegroup' === (StoragePools::hiddenGroup(StoragePools::groupsAndMaster($id)[0])[0] ?? '')
        ) {
            $row['associations'] = '';
        }
        // The export leaves these two out: no client may write them. The
        // puller needs them (#3577). They are from the query that read the
        // generation, so they belong to its files.
        $row['wimIndex'] = (int)$image['imageWimIndex'];
        $row['wimAppliedBytes'] = (int)$image['imageWimAppliedBytes'];
        // 64 hex characters, as the task token is. Only the hash is stored.
        $token = bin2hex(random_bytes(32));
        // The storage zone is the clock APIToken uses for atExpires, so
        // content.php compares ctExpires against the same clock.
        $expires = self::niceDate('now')
            ->modify('+' . Route::IMAGE_TRANSFER_TTL . ' seconds');
        $stored = self::$DB->query(
            'INSERT INTO `contentTransfers` (`ctTokenHash`, `ctImageID`, '
            . '`ctGeneration`, `ctNodeID`, `ctAPITokenID`, `ctExpires`) '
            . 'VALUES (:hash, :image, :gen, :node, :api, :expires)',
            [],
            [
                ':hash' => hash('sha256', $token),
                ':image' => $id,
                ':gen' => $generation,
                ':node' => $node['nodeID'],
                ':api' => RouteAuth::bearerTokenID(),
                ':expires' => $expires->format('Y-m-d H:i:s'),
            ]
        );
        // query() returns its object also when the statement failed.
        if (!empty($stored->error)) {
            throw RouteProblem::coded(
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                'server.internal',
                _('The transfer grant could not be saved.')
            );
        }

        return [
            'image' => $row,
            'generation' => $generation,
            'manifest' => hash('sha256', $manifest),
            'url' => $node['offer']['url'],
            'pin' => $node['offer']['pin'],
            'token' => $token,
            'expires' => gmdate('Y-m-d\TH:i:s\Z', $expires->getTimestamp()),
        ];
    }
}
