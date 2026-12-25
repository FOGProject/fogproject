<?php
/**
 * An internal `Route::getIds()` call must not read the request body.
 *
 * `Route::ids()` serves the `/ids` REST route, and there the body may name
 * the column (`getField`) and, for an empty filter, the filter itself. But
 * `getIds()` calls the same `ids()` for about 220 internal callers. Each one
 * read `php://input` too, so a body sent to any endpoint steered every
 * `getIds()` call made while serving it. The status endpoints build their
 * storage node path lists and address lists that way (GH-2203).
 *
 * The CLI SAPI fills no `php://input`, so this file swaps the `php://` stream
 * wrapper for one that serves a body. Four checks:
 * - `ids()` called the way the router calls it reads a body getField. This
 *   proves the stub works, so the internal checks cannot pass by accident.
 * - `getIds()` ignores a body getField.
 * - `getIds()` with an empty filter ignores a body filter.
 * - `ids()` called the way the router calls it reads that body filter.
 *
 * Usage: php tests/getids-ignores-request-body.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Router\Route;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('getids-body');
FogTestHarness::setStatic('DatabaseManager', '_tableColumns', ['hosts' => ['hostid', 'hostname']]);
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

/**
 * Serves BodyStream::$body for php://input. Every other php:// stream
 * (php://stdout, php://memory, ...) is opened with the real wrapper.
 */
class BodyStream
{
    /** @var string The request body php://input returns. */
    public static $body = '';
    /** @var resource|null */
    public $context;
    /** @var resource|false|null The real stream, for any path but input. */
    private $_real = null;
    /** @var int Read offset into $body. */
    private $_pos = 0;

    public function stream_open($path, $mode, $options, &$opened)
    {
        if ('php://input' === strtolower($path)) {
            return true;
        }
        stream_wrapper_restore('php');
        $this->_real = fopen($path, $mode);
        stream_wrapper_unregister('php');
        stream_wrapper_register('php', self::class);
        return false !== $this->_real;
    }

    public function stream_read($count)
    {
        if (is_resource($this->_real)) {
            return fread($this->_real, $count);
        }
        $chunk = substr(self::$body, $this->_pos, $count);
        $this->_pos += strlen($chunk);
        return $chunk;
    }

    public function stream_write($data)
    {
        return is_resource($this->_real) ? fwrite($this->_real, $data) : 0;
    }

    public function stream_eof()
    {
        if (is_resource($this->_real)) {
            return feof($this->_real);
        }
        return $this->_pos >= strlen(self::$body);
    }

    public function stream_stat()
    {
        return [];
    }

    public function stream_close()
    {
        if (is_resource($this->_real)) {
            fclose($this->_real);
        }
    }
}

/**
 * The statements against `hosts` that one call ran.
 *
 * @param FogFakeDb $db       The fake database.
 * @param callable  $call     The call to run.
 * @param bool      $prepared Read the prepared-statement log, which the
 *                            list and count path uses, not query()'s.
 *
 * @return string[]
 */
function hostQueries(FogFakeDb $db, callable $call, $prepared = false)
{
    $log = function () use ($db, $prepared) {
        return $prepared ? $db->pdo->log : $db->log;
    };
    $before = count($log());
    $call();
    $found = [];
    foreach (array_slice($log(), $before) as $sql) {
        if (false !== strpos($sql, '`hosts`')) {
            $found[] = $sql;
        }
    }
    return $found;
}

/**
 * The column list between SELECT and FROM.
 *
 * @param string $sql The statement.
 *
 * @return string
 */
function selectedColumns($sql)
{
    return preg_match('/SELECT (.+?) FROM/is', $sql, $m) ? $m[1] : '';
}

/**
 * Whether the statement filters on anything. ORDER BY names hostName on
 * every call, so the WHERE clause is read on its own.
 *
 * @param string $sql The statement.
 *
 * @return bool
 */
function hasWhere($sql)
{
    return 1 === preg_match('/ WHERE /i', $sql);
}

stream_wrapper_unregister('php');
stream_wrapper_register('php', BodyStream::class);

BodyStream::$body = (string)json_encode(['getField' => 'name']);
$q = hostQueries(
    $db,
    function () {
        Route::ids('host', [], 'id');
        Route::getData();
    }
);
$t->check(
    'the /ids route reads getField from the body (the stub works)',
    1 === count($q) && '`hostName`' === selectedColumns($q[0])
);

$q = hostQueries(
    $db,
    function () {
        Route::getIds('host', [], 'id');
    }
);
$t->check(
    'getIds() selects the column it asked for, not the body getField',
    1 === count($q) && '`hostID`' === selectedColumns($q[0])
);

BodyStream::$body = (string)json_encode(['name' => 'only-this-host']);
$q = hostQueries(
    $db,
    function () {
        Route::getIds('host', [], 'id');
    }
);
$t->check(
    'getIds() with an empty filter ignores a body filter',
    1 === count($q) && !hasWhere($q[0])
);

$q = hostQueries(
    $db,
    function () {
        Route::ids('host', [], 'id');
        Route::getData();
    }
);
$t->check(
    'the /ids route reads the filter from the body',
    1 === count($q) && hasWhere($q[0])
);

// getNames() and getCount() are the same bug class: names() and count()
// read a body filter for an empty filter too. The same body is still set.
// The count path runs a filtered and an unfiltered COUNT, so its checks look
// for the body's value in any statement.
$q = hostQueries(
    $db,
    function () {
        Route::names('host');
        Route::getData();
    }
);
$t->check(
    'the /names route reads the filter from the body (the stub works)',
    1 === count($q) && hasWhere($q[0])
);

$q = hostQueries(
    $db,
    function () {
        Route::getNames('host');
    }
);
$t->check(
    'getNames() with an empty filter ignores a body filter',
    1 === count($q) && !hasWhere($q[0])
);

$q = hostQueries(
    $db,
    function () {
        Route::count('host');
        Route::getData();
    },
    true
);
$t->check(
    'the /count route reads the filter from the body (the stub works)',
    false !== strpos(implode("\n", $q), 'only-this-host')
);

$q = hostQueries(
    $db,
    function () {
        Route::getCount('host');
    },
    true
);
$t->check(
    'getCount() with an empty filter ignores a body filter',
    count($q) > 0
        && false === strpos(implode("\n", $q), 'only-this-host')
);

stream_wrapper_restore('php');
$t->finish();
