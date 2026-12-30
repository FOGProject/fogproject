<?php
/**
 * The v2 lists that are read live and have no database table (ADR 0050).
 *
 * PHP version 7.4+
 *
 * @category V2LiveList
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Base\FOGBase;

/**
 * Filters, sorts and pages rows in memory, as a list of a table does.
 *
 * The kernels and initrds come from the FOS releases on GitHub, and the log
 * files from a storage node. Text compares without case. An accent counts, which
 * it does not in a list of a table. The key of a list is the last sort key, and
 * case decides between two keys that are otherwise the same, so every row has
 * one place. The cursor is the signed one of RouteQuery, and holds the sort
 * values of a row, so a row that goes away between two pages breaks nothing.
 *
 * @category V2LiveList
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class V2LiveList extends FOGBase
{
    /**
     * The type of a release by the first three letters of its name, in lower
     * case. Any other one is `other`.
     */
    const TYPES = ['fog' => 'release', 'lat' => 'development', 'exp' => 'experimental'];
    /**
     * The architecture by the one FOGPage::FOS_FILES has.
     */
    const ARCHITECTURES = ['64' => 'x86_64', '32' => 'i386', 'arm64' => 'arm64'];
    /**
     * The column definition a filter on each kind of field reads.
     */
    const DEFINITIONS = [
        'int' => 'int(11)',
        'text' => 'varchar(255)',
        'enum' => 'varchar(255)',
        'date' => 'datetime',
    ];
    /**
     * What a kernel and an initrd are: name => kind, description, example and,
     * for an enum, its values.
     */
    const BOOT_FILE_FIELDS = [
        'id' => ['int', 'The id of the file on GitHub. No two files have the same one.', 250000001],
        'name' => ['text', 'The file name.', 'bzImage'],
        'version' => ['text', 'The version of the kernel, or of Buildroot for an initrd. It sorts as text, so 6.6 comes after 6.18.', '6.18.65'],
        'architecture' => ['enum', 'The architecture, as /architectures names it.', 'x86_64', ['i386', 'x86_64', 'arm64']],
        'type' => ['enum', 'The kind of the release.', 'development', ['release', 'development', 'experimental', 'other']],
        'releaseName' => ['text', 'The name of the FOS release.', 'Latest from 2026-12-19'],
        'tagName' => ['text', 'The tag of the FOS release.', '20261219-124953'],
        'createdTime' => ['date', 'When the file was made.', '2026-12-19T12:49:53Z'],
        'size' => ['int', 'The size in bytes.', 11534336],
        'downloadUrl' => ['text', 'The file on GitHub.', 'https://github.com/FOGProject/fos/releases/download/20261219-124953/bzImage'],
    ];
    /**
     * Every list, by the v1 route that gives its permission.
     */
    const LISTS = [
        'kernelUpdate' => [
            'schema' => 'AvailableKernel',
            'operationId' => 'AvailableKernel_List',
            'path' => '/available-kernels',
            'class' => '',
            'group' => 'boot',
            'key' => 'id',
            'description' => 'The kernels of the newest 100 FOS releases, read from GitHub and kept for 15 minutes.',
            'fields' => self::BOOT_FILE_FIELDS,
        ],
        'initrdUpdate' => [
            'schema' => 'AvailableInitrd',
            'operationId' => 'AvailableInitrd_List',
            'path' => '/available-initrds',
            'class' => '',
            'group' => 'boot',
            'key' => 'id',
            'description' => 'The initrds of the newest 100 FOS releases, read from GitHub and kept for 15 minutes.',
            'fields' => self::BOOT_FILE_FIELDS,
        ],
        'logfiles' => [
            'schema' => 'LogFile',
            'operationId' => 'StorageNode_ListLogFiles',
            'path' => '/storage-nodes/{id}/log-files',
            'class' => 'storagenode',
            'group' => 'storage',
            'key' => 'path',
            'description' => 'The names of the log files of a storage node, never their content. The node is asked '
                . 'on each request. It reports names only, so another folder in a log directory can be in the list. '
                . 'An external node keeps no FOG logs, so its list is empty.',
            'fields' => [
                'path' => ['text', 'The full path of the file on the node.', '/var/log/fog/fogreplicator.log'],
                'name' => ['text', 'The last part of the path.', 'fogreplicator.log'],
            ],
        ],
    ];
    /**
     * The fields of a list, in the form V2Handler reads a filter with.
     *
     * @param string $route The key of LISTS.
     *
     * @return array
     */
    public static function fields($route)
    {
        $fields = [];
        foreach (self::LISTS[$route]['fields'] as $name => $spec) {
            list($kind) = $spec;
            $fields[$name] = [
                'key' => $name,
                'kind' => $kind,
                'flag' => false,
                'names' => 'enum' === $kind
                    ? array_combine($spec[3], array_map(
                        static function ($value) {
                            return [$value];
                        },
                        $spec[3]
                    ))
                    : null,
                'definition' => self::DEFINITIONS[$kind],
            ];
            // A live row has no storage zone: its times are compared in UTC.
            if ('date' === $kind) {
                $fields[$name]['context'] = V1Shape::context(false, null, null, new \DateTimeZone('UTC'));
            }
        }

        return $fields;
    }
    /**
     * One page of a list.
     *
     * The query is checked before the rows are read, so a bad one asks nothing
     * of GitHub or the node.
     *
     * @param array       $route An entry of V2Routes::all().
     * @param int         $id    The id the path names, or 0.
     * @param array       $query The checked query.
     * @param object|null $node  The storage node of the path.
     *
     * @throws RouteProblem 422, or 503 when the source does not answer.
     *
     * @return array [status, body, header lines]
     */
    public static function answer(array $route, $id, array $query, $node = null)
    {
        $list = self::LISTS[$route['route']];
        $fields = self::fields($route['route']);
        $valid = array_keys($fields);
        $key = $list['key'];
        $limit = V2Handler::_limit($query);
        $only = V2Handler::fieldNames($valid, $query, $key);
        $filter = V2Handler::filterTests($fields, $valid, $query['filter'] ?? []);
        $sort = V2Handler::sortNames($valid, $query) ?? [$key => 'ASC'];
        // A key after the key of the list never matters.
        $keys = [];
        foreach ($sort as $name => $dir) {
            $keys[$name] = $dir;
            if ($name === $key) {
                break;
            }
        }
        $keys += [$key => 'ASC'];
        $spec = [];
        foreach ($keys as $name => $dir) {
            $spec[] = ('DESC' === $dir ? '-' : '') . $name;
        }
        $spec = implode(',', $spec);
        $bind = serialize([$route['route'], $id, V2Handler::cursorBind($filter, $only)]);
        $cursor = V2Handler::_text($query, 'cursor');
        $from = '' === $cursor ? null : RouteQuery::cursorRead($cursor, $spec, count($keys), $bind);

        $rows = array_values(array_filter(
            self::_rows($route['route'], $node),
            static function (array $row) use ($filter, $fields) {
                return self::_matches($row, $filter, $fields);
            }
        ));
        $values = static function (array $row) use ($keys) {
            return array_values(array_intersect_key(array_replace($keys, $row), $keys));
        };
        $order = static function (array $a, array $b) use ($keys, $fields, $key) {
            $i = 0;
            foreach ($keys as $name => $dir) {
                $got = self::_compare($a[$i], $b[$i], $fields[$name]['kind'], $name === $key);
                if (0 !== $got) {
                    return 'DESC' === $dir ? -$got : $got;
                }
                $i++;
            }

            return 0;
        };
        usort($rows, static function (array $a, array $b) use ($order, $values) {
            return $order($values($a), $values($b));
        });
        $total = count($rows);
        // The rows after the cursor, or for a previous page the rows before
        // it, the nearest first.
        $back = null !== $from && 'p' === $from['d'];
        if (null !== $from) {
            $rows = array_values(array_filter(
                $rows,
                static function (array $row) use ($order, $values, $from, $back) {
                    $got = $order($values($row), $from['k']);

                    return $back ? $got < 0 : $got > 0;
                }
            ));
        }
        if ($back) {
            $rows = array_reverse($rows);
        }
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        if ($back) {
            $rows = array_reverse($rows);
        }
        $next = $prev = null;
        if ($rows) {
            $make = static function (array $row, $dir) use ($spec, $values, $bind) {
                return RouteQuery::cursorMake($spec, $values($row), $dir, $bind);
            };
            if ($back || $more) {
                $next = $make($rows[count($rows) - 1], 'n');
            }
            if ($back ? $more : null !== $from) {
                $prev = $make($rows[0], 'p');
            }
        }
        $links = [
            'next' => null === $next ? null : RouteQuery::cursorUrl($next),
            'prev' => null === $prev ? null : RouteQuery::cursorUrl($prev),
        ];
        RouteResponse::emitLinkHeader(['prevUrl' => $links['prev'], 'nextUrl' => $links['next']]);
        $data = [];
        foreach ($rows as $row) {
            $object = [];
            foreach ($fields as $name => $field) {
                if (null !== $only && !in_array($name, $only, true)) {
                    continue;
                }
                $object[$name] = 'date' === $field['kind']
                    ? gmdate(V1Shape::WIRE, $row[$name])
                    : $row[$name];
            }
            $data[] = $object;
        }

        return [
            HTTPResponseCodes::HTTP_SUCCESS,
            [
                'data' => $data,
                'page' => [
                    'limit' => $limit,
                    'returned' => count($data),
                    'total' => $total,
                    'nextCursor' => $next,
                    'prevCursor' => $prev,
                ],
                'links' => $links,
            ],
            [],
        ];
    }
    /**
     * The rows of a list, keyed by the v2 names. A time is a Unix time.
     *
     * @param string      $route The key of LISTS.
     * @param object|null $node  The storage node of the path.
     *
     * @throws RouteProblem 503 when the source does not answer.
     *
     * @return array
     */
    private static function _rows($route, $node)
    {
        if ('logfiles' !== $route) {
            return RouteSystem::fosFiles('kernelUpdate' === $route ? 'kernel' : 'initrd');
        }
        $paths = $node->logListing();
        if (null === $paths) {
            throw RouteProblem::coded(
                HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE,
                'storagenode.unavailable',
                _('The storage node did not give a list of its log files.')
            );
        }

        return array_map(
            static function ($path) {
                $slash = strrpos($path, '/');

                return ['path' => $path, 'name' => false === $slash ? $path : substr($path, $slash + 1)];
            },
            $paths
        );
    }
    /**
     * Whether a row passes every test of a filter.
     *
     * @param array $row    The row.
     * @param array $filter What V2Handler::filterTests() answered.
     * @param array $fields The fields of the list.
     *
     * @return bool
     */
    private static function _matches(array $row, array $filter, array $fields)
    {
        foreach ($filter as $name => $tests) {
            $kind = $fields[$name]['kind'];
            foreach ($tests as $operator => $operand) {
                // The names of an enum are exact already.
                if ('in' === $operator || 'notIn' === $operator) {
                    if (in_array($row[$name], $operand, true) !== ('in' === $operator)) {
                        return false;
                    }
                    continue;
                }
                if ('like' === $operator) {
                    // `*` is any text, and every other character is itself:
                    // the escapes of the database form come off.
                    $parts = array_map(
                        static function ($part) {
                            return preg_quote(self::_fold($part), '/');
                        },
                        explode('*', (string)preg_replace('/\\\\(.)/s', '$1', $operand))
                    );
                    $pattern = array_shift($parts);
                    if ($parts) {
                        $end = array_pop($parts);
                        // Each part takes its first place and keeps it, so a
                        // long text cannot reach the backtrack limit of PCRE.
                        foreach ($parts as $part) {
                            $pattern .= '(?>.*?' . $part . ')';
                        }
                        $pattern .= '.*' . $end;
                    }
                    if (1 !== preg_match('/\A' . $pattern . '\z/su', self::_fold($row[$name]))) {
                        return false;
                    }
                    continue;
                }
                if ('date' === $kind) {
                    $operand = strtotime($operand . ' UTC');
                }
                $got = self::_compare($row[$name], $operand, $kind, false);
                $passes = [
                    'gt' => $got > 0,
                    'gte' => $got >= 0,
                    'lt' => $got < 0,
                    'lte' => $got <= 0,
                    'ne' => 0 !== $got,
                ];
                // An equal test has no operator name.
                if (!($passes[$operator] ?? 0 === $got)) {
                    return false;
                }
            }
        }

        return true;
    }
    /**
     * Compares two values of a field.
     *
     * @param mixed  $a     The one.
     * @param mixed  $b     The other.
     * @param string $kind  The kind of the field.
     * @param bool   $exact Whether two texts that differ only in case differ.
     *
     * @return int -1, 0 or 1.
     */
    private static function _compare($a, $b, $kind, $exact)
    {
        if ('int' === $kind || 'date' === $kind) {
            return (int)$a <=> (int)$b;
        }
        $got = strcmp(self::_fold($a), self::_fold($b)) <=> 0;

        return 0 === $got && $exact ? strcmp($a, $b) <=> 0 : $got;
    }
    /**
     * Takes the case off a text. From PHP 8.3 on, mb_strtolower() reads a
     * sigma by its place in the word, so a part of a `like` would not match.
     *
     * @param string $text The text.
     *
     * @return string
     */
    private static function _fold($text)
    {
        return mb_convert_case($text, MB_CASE_FOLD_SIMPLE, 'UTF-8');
    }
}
