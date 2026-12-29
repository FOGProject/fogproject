<?php
/**
 * The JSON answer of a failed write to the hardware catalog (#2651).
 *
 * PHP version 7.4+
 *
 * @category HardwareCatalogJson
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Exception\DuplicateKey;
use FOG\Router\HTTPResponseCodes;

/**
 * The reads and the JSON answers that the hardware catalog pages share.
 *
 * The Hardware Models page and the Hardware Manufacturers page read rows and
 * answer a list, a write that worked and a refused write the same way, so
 * that code lives here once. Each answer is returned as [status, body]: a page
 * sends it with its own jsonSend(), so a page that stubs the send still
 * does. The failure mapping is not FOGPagePost::failureCode(): that answers
 * 400 for every refusal that is not a 403, and the manufacturer delete needs
 * its 409 kept. It extends FOGBase only for the database handle.
 *
 * @category HardwareCatalogJson
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class HardwareCatalogJson extends FOGBase
{
    /**
     * Reads rows with one query.
     *
     * @param string $sql    the statement
     * @param array  $params the values to bind
     *
     * @return array
     */
    public static function rows(string $sql, array $params = []): array
    {
        $q = self::$DB->link()->prepare($sql);
        $q->execute($params);
        $rows = $q->fetchAll(\PDO::FETCH_ASSOC);
        $q->closeCursor();
        return is_array($rows) ? $rows : [];
    }
    /**
     * The ORDER BY terms of a DataTables request, one for each order entry.
     *
     * The column goes by the data name the grid sends: a user can drag a
     * column (ColReorder), which changes its index and not its name. An entry
     * on a column outside $by is dropped.
     *
     * @param mixed  $order   the `order` of the request
     * @param mixed  $columns the `columns` of the request
     * @param array  $by      data name => trusted SQL, the columns that sort
     * @param string $default the data name to sort by when no entry is left
     *
     * @return string
     */
    public static function gridOrder($order, $columns, array $by, string $default): string
    {
        $terms = [];
        foreach (is_array($order) ? $order : [] as $entry) {
            if (!is_array($entry) || !isset($entry['column'])) {
                continue;
            }
            $key = $columns[(int)$entry['column']]['data'] ?? '';
            if (!is_string($key) || !isset($by[$key])) {
                continue;
            }
            $terms[] = $by[$key]
                . ('desc' === strtolower((string)($entry['dir'] ?? '')) ? ' DESC' : ' ASC');
        }
        return $terms ? implode(', ', $terms) : $by[$default] . ' ASC';
    }
    /**
     * The status and the JSON body of a list, as {"data": [...]}.
     *
     * @param array $data the rows
     *
     * @return array [int status, string JSON body]
     */
    public static function listing(array $data): array
    {
        header('Content-type: application/json');
        return [
            HTTPResponseCodes::HTTP_SUCCESS,
            (string)json_encode(['data' => $data], JSON_INVALID_UTF8_SUBSTITUTE)
        ];
    }
    /**
     * The status and the JSON body of a write that worked.
     *
     * @param string $msg   the message
     * @param string $title the toast title
     * @param array  $extra more keys for the page script
     * @param int    $code  the status
     *
     * @return array [int status, string JSON body]
     */
    public static function done(
        string $msg,
        string $title,
        array $extra = [],
        int $code = HTTPResponseCodes::HTTP_SUCCESS
    ): array {
        header('Content-type: application/json');
        return [
            $code,
            (string)json_encode(
                ['msg' => $msg, 'title' => $title] + $extra,
                JSON_INVALID_UTF8_SUBSTITUTE
            )
        ];
    }
    /**
     * The status and the JSON body of a write that failed. Never a blank 500.
     *
     * A refusal the model threw (a 400 for a bad rule, a 409 for a
     * manufacturer that rules still name) keeps its status and its words. A
     * taken unique value is a 409. Anything else is logged and answered with
     * one sentence, so a database message never reaches the page.
     *
     * @param \Throwable $e     what stopped the write
     * @param string     $title the toast title
     *
     * @return array [int status, string JSON body]
     */
    public static function failure(\Throwable $e, string $title): array
    {
        if ($e instanceof DuplicateKey) {
            $code = HTTPResponseCodes::HTTP_CONFLICT;
            $text = $e->sentence();
        } elseif (in_array(
            (int)$e->getCode(),
            [HTTPResponseCodes::HTTP_FORBIDDEN, HTTPResponseCodes::HTTP_BAD_REQUEST],
            true
        )) {
            // A refusal of who asked (assertChangeable(), a permission) or
            // of an id that is not a whole number (assertWholeIds()).
            $code = (int)$e->getCode();
            $text = $e->getMessage();
        } elseif ($e instanceof \InvalidArgumentException) {
            $code = (int)$e->getCode();
            if ($code < 400 || $code > 599) {
                $code = HTTPResponseCodes::HTTP_BAD_REQUEST;
            }
            $text = $e->getMessage();
        } else {
            FOGBase::error('Hardware catalog page: ' . $e->getMessage());
            $code = HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
            $text = _('The change failed. See the server log.');
        }
        header('Content-type: application/json');
        return [
            $code,
            (string)json_encode(
                ['error' => $text, 'title' => $title],
                JSON_INVALID_UTF8_SUBSTITUTE
            )
        ];
    }
}
