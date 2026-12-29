<?php
/**
 * Import and export routes: the SQL backup, the fog-export JSON export, and JSON or CSV import.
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
use FOG\Base\FOGPage;
use FOG\Items\Schema;

/**
 * Import and export routes: the SQL backup, the fog-export JSON export, and JSON or CSV import.
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class RouteImportExport extends FOGBase
{
    /**
     * The most rows of one POST /{class}/import. An export stops at
     * FOGManagerController::MAX_ROWS rows, but a CSV can come from another
     * tool. The Import page of the UI has no such limit.
     *
     * @var int
     */
    const MAX_IMPORT_ROWS = 100000;
    /**
     * Streams a full SQL backup of the FOG database.
     *
     * Token-authenticated, headless equivalent of the management
     * "Export Database" button (management/export.php?type=sql), which
     * requires a logged-in session and CSRF token and so cannot be used
     * by scripts. This endpoint relies only on the standard API auth
     * already enforced in the constructor (a Bearer token, or fog-api-token
     * plus an api-enabled fog-user-token, or HTTP basic auth) and reuses
     * Schema::exportdb() so the dump matches the web UI byte-for-byte.
     *
     * The dump is streamed as an attachment. The handler ends the request
     * after it, to keep printer() from appending JSON to the SQL body.
     *
     * @return void
     */
    public static function export()
    {
        /**
         * Belt-and-suspenders: this streams the entire database, so never
         * serve it to an unauthenticated caller even if the routing
         * whitelist is ever mis-scoped again. A valid session bypasses
         * the token checks exactly as the constructor does.
         */
        if (!self::$FOGUser->isValid()) {
            RouteAuth::requireApiCredential();
        }
        $backup_name = sprintf(
            'fog_backup_%s.sql',
            self::formatTime('now', 'Ymd_His')
        );
        (new Schema())->exportdb($backup_name);
    }
    /**
     * Builds the management page of a class, the way the UI builds it for
     * sub=export and sub=import, so the API runs the page's own code (#2279).
     *
     * The page constructor reads the globals $node and $sub, which the web
     * dispatcher sets and the API does not. They are set for the build and put
     * back after, even when the build throws.
     *
     * It also reads the global $id, which the web request fills from ?id=.
     * With one set, the constructor loads that object (and some write to it)
     * or redirects when it is not valid. The API names no object here, so
     * $id is null for the build, and a request's id is hidden from
     * $_GET and $_POST for the same time.
     *
     * @param string $class  A route class from IMPORT_EXPORT_CLASSES.
     * @param string $action 'export' or 'import'.
     *
     * @return \FOG\Base\FOGPage|null Null when the class has no such page.
     */
    public static function importExportPage($class, $action)
    {
        $class = strtolower((string)$class);
        if (!in_array($class, Route::IMPORT_EXPORT_CLASSES, true)) {
            return null;
        }
        $pageNode = Authorization::API_CLASS_ENTITIES[$class];
        $pageClass = FOGBase::qualify(ucfirst($pageNode) . 'Management');
        if (!class_exists($pageClass)) {
            return null;
        }
        $saved = [];
        foreach (['node', 'sub', 'id'] as $name) {
            $saved[$name] = [
                array_key_exists($name, $GLOBALS),
                $GLOBALS[$name] ?? null
            ];
        }
        $hadGet = array_key_exists('id', $_GET);
        $hadPost = array_key_exists('id', $_POST);
        $oldGet = $_GET['id'] ?? null;
        $oldPost = $_POST['id'] ?? null;
        $GLOBALS['node'] = $pageNode;
        $GLOBALS['sub'] = $action;
        $GLOBALS['id'] = null;
        unset($_GET['id'], $_POST['id']);
        try {
            return new $pageClass();
        } finally {
            foreach ($saved as $name => $was) {
                if ($was[0]) {
                    $GLOBALS[$name] = $was[1];
                } else {
                    unset($GLOBALS[$name]);
                }
            }
            if ($hadGet) {
                $_GET['id'] = $oldGet;
            }
            if ($hadPost) {
                $_POST['id'] = $oldPost;
            }
        }
    }
    /**
     * Narrows export rows to the acting user's site scope, by the rule
     * GET /{class}/list applies (_applySiteScope()).
     *
     * @param string $class The route class the rows belong to.
     * @param array  $rows  Rows that each carry their object `id`.
     *
     * @return array The rows the caller may see.
     */
    public static function siteScopedRows($class, array $rows)
    {
        $payload = RouteQuery::_applySiteScope(
            strtolower((string)$class),
            [
                'data' => $rows,
                'recordsTotal' => count($rows),
                'recordsFiltered' => count($rows)
            ]
        );
        return (array)$payload['data'];
    }
    /**
     * The response headers of an export.
     *
     * @param bool $truncated True when the row cap cut the export short.
     *
     * @return string[]
     */
    public static function exportHeaders($truncated)
    {
        return $truncated ? ['X-FOG-Truncated: 1'] : [];
    }
    /**
     * GET /{class}/export: the fog-export JSON document for every row of the
     * class (#2279).
     *
     * The same document "JSON (All)" writes on the class's Export page, from
     * the same code (FOGPage::exportJson()). It is the document itself, not
     * wrapped in the usual envelope. It never carries a password hash. Auth
     * is the Route constructor's, and the permission is {class}.view.
     *
     * Only the rows the caller's site scope allows, as GET /{class}/list.
     * Up to the row cap; past it the document says "truncated": true and the
     * response carries X-FOG-Truncated: 1.
     *
     * @param string $class The class to export.
     *
     * @return array `document` (the encoded document) and `truncated`.
     */
    public static function classExport($class)
    {
        try {
            $page = self::importExportPage($class, 'export');
            if (null === $page) {
                throw new RouteProblem(
                    HTTPResponseCodes::HTTP_NOT_FOUND,
                    json_encode(RouteResponse::_noSuchRoute())
                );
            }
            $truncated = false;
            $scope = strtolower((string)$class);
            // ?group=<name> narrows a host export to the group's hosts and a
            // group export to the group (ADR 0055 D10). An unknown name is a
            // 404, never an export of every row.
            $groupName = trim((string)RouteRequest::queryParam('group'));
            if ('' !== $groupName && in_array($scope, ['host', 'group'], true)) {
                $st = self::$DB->link()->prepare(
                    'SELECT `groupID` FROM `groups` WHERE `groupName` = :n LIMIT 1'
                );
                $st->execute([':n' => $groupName]);
                $groupID = (int)$st->fetchColumn();
                // The link is unbuffered: an open cursor fails the next query (2014).
                $st->closeCursor();
                // A group outside the caller's site scope answers as unknown,
                // so the name of a group cannot be probed.
                $inScope = Authorization::scopedObjectIDs('group');
                if (is_array($inScope) && !in_array($groupID, array_map('intval', $inScope), true)) {
                    $groupID = 0;
                }
                if ($groupID < 1) {
                    throw new RouteProblem(
                        HTTPResponseCodes::HTTP_NOT_FOUND,
                        json_encode(['error' => _('No group has this name.')])
                    );
                }
                $document = FOGPage::exportGroupJson($page, $scope, $groupID, $truncated);
            } else {
                $document = $page->exportJson($scope, $truncated);
            }
        } catch (\Exception $e) {
            throw RouteProblem::caught($e);
        }

        return ['document' => $document, 'truncated' => $truncated];
    }
    /**
     * POST /{class}/import: imports the request body, a fog-export JSON
     * document or a CSV (#2279).
     *
     * Answers what the Import page answers: 202 with msg or warning and a
     * title, 400 or 500 with error and a title. The permission is
     * {class}.create.
     *
     * @param string $class The class to import into.
     *
     * @return array [int $httpStatus, array $body]
     */
    public static function classImport($class)
    {
        return self::importRequest(
            $class,
            (string)file_get_contents('php://input'),
            (string)filter_input(INPUT_SERVER, 'CONTENT_TYPE')
        );
    }
    /**
     * Decides what an import request answers.
     *
     * Split from classImport() so a test can run it without a web server.
     * The body is JSON for a JSON Content-Type, CSV for a CSV one, and is
     * sniffed (first non-blank byte "{" or "[") for any other, as the Import
     * page does for a name it does not know. A CSV is never sniffed: its
     * first cell may start with "[".
     *
     * @param string $class       The route class.
     * @param string $body        The request body.
     * @param string $contentType The Content-Type header, '' for none.
     *
     * @throws RouteProblem 400 for too many rows.
     *
     * @return array [int $httpStatus, array $body]
     */
    public static function importRequest($class, $body, $contentType)
    {
        try {
            $page = self::importExportPage($class, 'import');
            if (null === $page) {
                return [
                    HTTPResponseCodes::HTTP_NOT_FOUND,
                    RouteResponse::_noSuchRoute()
                ];
            }
            if ('' === trim($body)) {
                // A form upload leaves php://input empty: PHP moves the file
                // to $_FILES. Say how to send it.
                $form = 0 === strpos(
                    strtolower(trim($contentType)),
                    'multipart/form-data'
                );
                return [
                    HTTPResponseCodes::HTTP_BAD_REQUEST,
                    [
                        'error' => $form
                            ? _('The request body is empty. Send the file as '
                                . 'the request body, not as a form upload: '
                                . 'curl --data-binary @file.csv with a '
                                . 'Content-Type of text/csv.')
                            : _('The request body is empty.'),
                        'title' => _('Import Failed')
                    ]
                ];
            }
            $type = strtolower(trim((string)strtok($contentType, ';')));
            if (false !== strpos($type, 'json')) {
                $isJson = true;
            } elseif (false !== strpos($type, 'csv')) {
                $isJson = false;
            } else {
                $first = substr(ltrim($body, " \t\r\n\xEF\xBB\xBF"), 0, 1);
                $isJson = '{' === $first || '[' === $first;
            }
            // Before the first row is written.
            self::_assertImportSize($body, $isJson);
            return $page->importText($body, $isJson);
        } catch (RouteProblem $e) {
            // An answer already.
            throw $e;
        } catch (\Exception $e) {
            // An exception from outside importText(), such as building the
            // page: a generic message, because that text can name tables and
            // columns. What importText() answers, a per-row message
            // included, is what the Import page shows, and passes through.
            // The cause is logged with the request id, so the generic
            // message below can be traced (ADR 0049 rule 5).
            Problem::logInternal($e, 'import');
            return [
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                [
                    'error' => _('The import failed.'),
                    'title' => _('Import Failed')
                ]
            ];
        }
    }
    /**
     * Refuses an import with too many rows. Problem makes the 400 a 422 on a
     * versioned prefix.
     *
     * A body that cannot be read passes: importText() says what is wrong.
     *
     * @param string $body   The request body.
     * @param bool   $isJson True for a JSON document, false for a CSV.
     *
     * @throws RouteProblem 400 when it has too many.
     *
     * @return void
     */
    private static function _assertImportSize($body, $isJson)
    {
        $max = self::MAX_IMPORT_ROWS;
        if ($isJson) {
            // importText() reads past a BOM too.
            $doc = json_decode(0 === strncmp($body, "\xEF\xBB\xBF", 3) ? substr($body, 3) : $body, true);
            $rows = is_array($doc) ? $doc['rows'] ?? $doc : [];
            $count = is_array($rows) ? count($rows) : 0;
            unset($doc, $rows);
        } elseif (substr_count($body, "\n") <= $max) {
            // Too few lines for so many rows.
            return;
        } else {
            // A cell can hold a line break, so the lines are not the rows.
            $fh = fopen('php://temp', 'w+b');
            fwrite($fh, $body);
            rewind($fh);
            // The first row can be the header, which is no row of the import.
            fgetcsv($fh, 0, ',');
            $count = 0;
            while ($count <= $max && false !== ($row = fgetcsv($fh, 0, ','))) {
                // A blank line reads as one null cell.
                $count += [null] === $row ? 0 : 1;
            }
            fclose($fh);
        }
        if ($count <= $max) {
            return;
        }
        $message = sprintf(_('An import takes at most %d rows.'), $max);
        throw RouteProblem::message(
            $message,
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            RouteEntityWrite::_fieldProblem('rows', 'validation.invalid', $message)
            + ['title' => _('Import Failed')]
        );
    }
}
