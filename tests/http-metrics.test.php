<?php
/**
 * The request metrics, without a web server (ADR 0067 D10).
 *
 * FOG\Router\HttpMetrics runs on an array store: the labels, the buckets, the
 * sum, and what both text formats make of them. Then ApcuCounterStore runs on
 * the real extension, with processes that add at the same time. That part is
 * skipped with a line when the extension is missing.
 *
 * tests/http-metrics-requests-db.test.php sends real requests.
 *
 * DB-free.
 *
 * Usage: php tests/http-metrics.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router {
    /**
     * What HttpMetrics does in place of the real functions. An unqualified
     * call in a namespace finds the function of that namespace first.
     */
    final class HttpMetricsCalls
    {
        /** @var bool Does the extension look loaded and on? */
        public static $apcu = false;
        /** @var string[] The functions that HttpMetrics called. */
        public static $log = [];

        /**
         * What was called since the last call of this.
         *
         * @return string
         */
        public static function take()
        {
            $log = implode(', ', self::$log);
            self::$log = [];

            return $log;
        }
    }
    /**
     * Records the call.
     *
     * @param string $name The function.
     *
     * @return bool
     */
    function function_exists($name)
    {
        HttpMetricsCalls::$log[] = 'function_exists ' . $name;

        return HttpMetricsCalls::$apcu;
    }
    /**
     * Records the call.
     *
     * @return bool
     */
    function apcu_enabled()
    {
        HttpMetricsCalls::$log[] = 'apcu_enabled';

        return HttpMetricsCalls::$apcu;
    }
    /**
     * Records the call, and does not register it.
     *
     * @param callable $callback The function.
     *
     * @return void
     */
    function register_shutdown_function($callback)
    {
        HttpMetricsCalls::$log[] = 'register_shutdown_function';
    }
}

namespace {
    use FOG\Router\ApcuCounterStore;
    use FOG\Router\CounterStore;
    use FOG\Router\HttpMetrics;
    use FOG\Router\HttpMetricsCalls;
    use FOG\Router\Metrics;
    use FOG\Router\Route;

    require_once __DIR__ . '/lib/fog-test-harness.php';
    require_once __DIR__ . '/lib/prometheus-parser.php';

    if ('apcu' === ($argv[1] ?? '')) {
        FogTestHarness::boot('http-metrics-apcu');
        $t = new FogChecks();
        $store = new ApcuCounterStore();
        $t->check('APCu is on', apcu_enabled());
        apcu_store('other', 'kept');
        $children = [];
        for ($i = 0; $i < 4; $i++) {
            $pid = function_exists('pcntl_fork') ? pcntl_fork() : -1;
            if (0 === $pid) {
                for ($n = 0; $n < 5000; $n++) {
                    $store->add('fog.a|1', 2);
                }
                // No shutdown work: it belongs to the parent.
                posix_kill(getmypid(), SIGKILL);
            }
            $children[] = $pid;
        }
        foreach ($children as $pid) {
            if ($pid > 0) {
                pcntl_waitpid($pid, $status);
            }
        }
        if ($children[0] > 0) {
            $t->check('four processes that add at once lose nothing', ['fog.a|1' => 40000] === $store->all('fog.a|'));
        } else {
            echo "SKIP adds at the same time: no pcntl\n";
        }
        $store->add('fog.b|1', 7);
        $store->add('fog.b|2', 1);
        $store->add('fogxb|1', 9);
        $got = $store->all('fog.b|');
        ksort($got);
        $t->check('a prefix is plain text, and reads only its own keys', ['fog.b|1' => 7, 'fog.b|2' => 1] === $got);
        HttpMetrics::record('list', 'GET', 200, 0.02);
        HttpMetrics::record('list', 'GET', 200, 0.02);
        $samples = HttpMetrics::samples();
        $t->check('a request is counted in APCu', 2 === ($samples['fog_http_requests_total'][0][1] ?? null));
        $t->check('another key of the cache is untouched', 'kept' === apcu_fetch('other'));
        $t->finish();
        exit(0);
    }

    FogTestHarness::boot('http-metrics');
    FogTestHarness::fakeDb();
    $t = new FogChecks();

    /**
     * Counters in an array.
     */
    class HttpMetricsArray implements CounterStore
    {
        /** @var array */
        public $counters = [];

        public function add($key, $by)
        {
            $this->counters[$key] = ($this->counters[$key] ?? 0) + $by;
        }

        public function all($prefix)
        {
            return array_filter($this->counters, static function ($key) use ($prefix) {
                return $prefix === substr($key, 0, strlen($prefix));
            }, ARRAY_FILTER_USE_KEY);
        }
    }

    // ---- APCu off: one check, and nothing else.
    HttpMetrics::start();
    $calls = HttpMetricsCalls::take();
    $t->check(
        "without the extension there is one check and no shutdown function ($calls)",
        'function_exists apcu_enabled' === $calls
    );
    $t->check('...and the requests are not counted', !HttpMetrics::available());
    HttpMetricsCalls::$apcu = true;
    HttpMetricsCalls::take();
    HttpMetrics::start();
    $t->check(
        'with it there is one shutdown function',
        'function_exists apcu_enabled, apcu_enabled, register_shutdown_function' === HttpMetricsCalls::take()
    );
    HttpMetricsCalls::$apcu = false;

    // ---- the labels.
    $store = new HttpMetricsArray();
    HttpMetrics::$store = $store;
    $t->check('no request yet: both families are there and empty', [[], []] === array_values(HttpMetrics::samples()));
    $labels = static function ($route, $method, $status) use ($store) {
        $store->counters = [];
        HttpMetrics::record($route, $method, $status, 0.001);

        return implode(' ', HttpMetrics::samples()['fog_http_requests_total'][0][0]);
    };
    foreach (
        [
            ['list', 'GET', 200, 'list GET 2xx'], ['list', 'POST', 201, 'list POST 2xx'],
            ['list', 'PUT', 304, 'list PUT 3xx'], ['list', 'PATCH', 404, 'list PATCH 4xx'],
            ['list', 'DELETE', 599, 'list DELETE 5xx'], ['list', 'HEAD', 100, 'list HEAD 1xx'],
            ['list', 'OPTIONS', 200, 'list OPTIONS 2xx'], ['list', 'get', 200, 'list other 2xx'],
            ['list', 'BREW|x', 200, 'list other 2xx'], ['list', '', 200, 'list other 2xx'],
            ['list', 'GET', false, 'list GET 2xx'], ['list', 'GET', 600, 'list GET other'],
            ['list', 'GET', 0, 'list GET other'], [null, 'GET', 404, 'none GET 4xx'],
            ['', 'GET', 404, 'none GET 4xx'], ['ext:start', 'GET', 200, 'ext:start GET 2xx'],
        ] as list($route, $method, $status, $want)
    ) {
        $got = $labels($route, $method, $status);
        $t->check('labels of ' . json_encode([$route, $method, $status]) . " are $want (got $got)", $want === $got);
    }

    // ---- the buckets and the sum.
    $store->counters = [];
    $times = [0.0, 0.005, 0.0051, 0.02, 0.3, 1.0, 9.99, 10.0, 10.01, 600.0, -3.0];
    foreach ($times as $seconds) {
        HttpMetrics::record('list', 'GET', 200, $seconds);
    }
    $value = HttpMetrics::samples()['fog_http_request_duration_seconds'][0][1];
    $t->check(
        'a bound is part of its bucket, and each bucket holds the ones below (got ' . json_encode($value['buckets']) . ')',
        [[0.005, 3], [0.01, 4], [0.025, 5], [0.05, 5], [0.1, 5], [0.25, 5], [0.5, 6], [1.0, 7], [2.5, 7], [5.0, 7], [10.0, 9]]
        === $value['buckets']
    );
    $t->check('the count has the slow ones too', 11 === $value['count']);
    $t->check('a time below 0 counts as 0, and the sum is in seconds (got ' . $value['sum'] . ')', abs(631.3301 - $value['sum']) < 1e-6);
    HttpMetrics::record('indiv', 'GET', 404, 0.1234567);
    HttpMetrics::record(null, 'GET', 401, 0.01);
    foreach ([false, true] as $open) {
        $family = $open ? 'fog_http_requests' : 'fog_http_requests_total';
        $parsed = prometheusParse(Metrics::render(HttpMetrics::samples(), $open), $open);
        $totals = [];
        foreach ($parsed[$family]['samples'] as $sample) {
            $totals[$sample['labels']['route']] = $sample['value'];
        }
        $t->check(
            ($open ? 'OpenMetrics' : '0.0.4') . ': both families parse, and the totals are right',
            ['indiv' => 1.0, 'list' => 11.0, 'none' => 1.0] === $totals && isset($parsed['fog_http_request_duration_seconds'])
        );
    }

    // ---- the number of keys has a limit.
    $names = [];
    FogTestHarness::setStatic('Route', '_pluginRoutes', []);
    /**
     * Keeps the names of the routes.
     */
    class HttpMetricsRoutes extends \FastRoute\RouteCollector
    {
        /** @var array */
        public $names = [];

        public function __construct()
        {
        }

        public function addRoute($httpMethod, $route, $handler)
        {
            $this->names[(string)$handler['name']] = true;
        }
    }
    $routes = new HttpMetricsRoutes();
    $define = new \ReflectionMethod(Route::class, 'defineRoutes');
    $define->setAccessible(true);
    $define->invoke(null, $routes);
    $names = array_keys($routes->names);
    $t->check('a route name has no separator and no digit, so no ID (' . count($names) . ' names)', count($names) > 50 && [] === preg_grep('/^[A-Za-z:_]+$/', $names, PREG_GREP_INVERT));
    $store->counters = [];
    foreach (array_merge($names, [null]) as $route) {
        foreach (array_merge(HttpMetrics::METHODS, ['BREW', 'X']) as $method) {
            foreach ([100, 200, 201, 300, 400, 404, 500, 600, 999] as $status) {
                foreach (array_merge(HttpMetrics::BOUNDS, [99]) as $seconds) {
                    HttpMetrics::record($route, $method, $status, $seconds);
                }
            }
        }
    }
    $limit = 13 * 8 * 6 * (count($names) + 1);
    $t->check("every mix of labels makes $limit keys, as the docblock says", $limit === count($store->all('')));

    // ---- a scrape. The kept result must not hold the counters: one that is
    // written late would put them back.
    $kept = ['fog_scrape_family_success' => []];
    \FOG\Router\MetricsCache::remember('scrape', 60, 0, static function () use ($kept) {
        return $kept;
    });
    $store->counters = [];
    $read = static function () {
        $samples = Metrics::collect();

        return [
            $samples['fog_http_metrics_available'][0][1],
            $samples['fog_http_requests_total'][0][1] ?? null,
            array_column(array_map(static function ($s) {
                return [$s[0]['family'], $s[1]];
            }, $samples['fog_scrape_family_success']), 1, 0)
        ];
    };
    $all = ['fog_http_metrics_available' => 1, 'fog_http_requests_total' => 1, 'fog_http_request_duration_seconds' => 1];
    HttpMetrics::record('list', 'GET', 200, 0.1);
    $t->check('the first scrape has 1', [1, 1, $all] === $read());
    HttpMetrics::record('list', 'GET', 200, 0.1);
    $t->check('the next one has 2, from the same kept result', [1, 2, $all] === $read());
    // A slow scrape writes its older result now.
    $file = \FOG\Router\MetricsCache::file('scrape');
    file_put_contents($file, json_encode(['at' => microtime(true), 'value' => $kept + ['fog_http_requests_total' => [[['route' => 'list'], 1]]]]));
    $t->check('a kept result with an older count does not put the counter back', [1, 2, $all] === $read());
    HttpMetrics::$store = null;
    $off = $read();
    $t->check(
        'APCu off: 0, and the families are not in the success list',
        0 === $off[0] && ['fog_http_metrics_available' => 1] === $off[2]
    );
    /**
     * A store that always fails.
     */
    class HttpMetricsBroken implements CounterStore
    {
        public function add($key, $by)
        {
            throw new \RuntimeException('store');
        }

        public function all($prefix)
        {
            throw new \RuntimeException('store');
        }
    }
    HttpMetrics::$store = new HttpMetricsBroken();
    \FOG\Router\MetricsCache::remember('scrape', 0, 0, static function () use ($kept) {
        return $kept;
    });
    $t->check(
        'a store that cannot be read: both families are left out with success 0',
        [1, null, ['fog_http_requests_total' => 0, 'fog_http_request_duration_seconds' => 0] + $all] == $read()
    );
    HttpMetrics::$store = null;

    // ---- the real extension.
    if (extension_loaded('apcu')) {
        $lines = [];
        exec(escapeshellarg(PHP_BINARY) . ' -d apc.enabled=1 -d apc.enable_cli=1 ' . escapeshellarg(__FILE__) . ' apcu 2>&1', $lines, $code);
        echo 'real APCu ', phpversion('apcu'), ': ', end($lines), "\n";
        $t->check('the store works on real APCu: ' . implode(' / ', $lines), 0 === $code);
    } else {
        echo "SKIP real APCu: the extension is not loaded\n";
    }
    $t->finish();
}
