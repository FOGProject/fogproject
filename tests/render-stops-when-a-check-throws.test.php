<?php
/**
 * A page method runs only when every check before it finished (#4595).
 *
 * FOGPageManager::render() asks the CSRF, permission and scope checks and
 * then calls the page method. A check that throws has given no answer, so
 * render() must end with that exception and the page method must not run.
 *
 * WHAT THIS DRIVES. The real render() with the real gates, on a page that
 * records which of its methods ran. Each check throws a \RuntimeException and
 * an \Error, at the place where it asks its first question. The last cases
 * are normal requests: the page method still runs, also for the two nodes
 * that need no sign-in.
 *
 * DB-free.
 *
 * Usage: php tests/render-stops-when-a-check-throws.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('render-stops-when-a-check-throws');
FogTestHarness::fakeDb();

/**
 * The page: each method records that it ran.
 */
class RstPage
{
    /**
     * The methods that ran, in order.
     *
     * @var string[]
     */
    public $ran = [];
    /**
     * The page a request with no sub gets.
     *
     * @return void
     */
    public function index()
    {
        $this->ran[] = 'index';
    }
    /**
     * A page load.
     *
     * @return void
     */
    public function edit()
    {
        $this->ran[] = 'edit';
    }
    /**
     * Its save.
     *
     * @return void
     */
    public function editPost()
    {
        $this->ran[] = 'editPost';
    }
}

/**
 * The signed-in user. Its sign-in can fail inside checkAuthAndCSRF() only.
 */
class RstUser extends \FOG\Items\User
{
    /**
     * What checkAuthAndCSRF() meets, or null.
     *
     * @var \Throwable|null
     */
    public static $fault = null;
    /**
     * Whether somebody is signed in.
     *
     * @return bool
     */
    public function isValid()
    {
        $callers = array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
        if (null !== self::$fault && in_array('checkAuthAndCSRF', $callers, true)) {
            throw self::$fault;
        }
        return (int)$this->get('id') > 0;
    }
}

const RST_USER = 41;

/**
 * Runs one request through render().
 *
 * @param string          $method GET or POST
 * @param string          $check  csrf, permission, scope or '' for none
 * @param \Throwable|null $fault  what that check throws
 * @param string          $node   the node
 * @param string          $sub    the sub
 * @param int             $userID the signed-in user, 0 for nobody
 *
 * @return array the methods that ran, and what came out of render()
 */
function rstRender($method, $check, $fault, $node = 'host', $sub = 'edit', $userID = RST_USER)
{
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['HTTP_X_CSRF_TOKEN'] = 'rst-token';
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'rst-token';
    FogTestHarness::setStatic('FOGBase', 'reqmethod', $method);
    FogTestHarness::setStatic('FOGBase', 'post', 'POST' === $method);
    FogTestHarness::setStatic('FOGBase', 'ajax', false);
    RstUser::$fault = null;
    $user = (new RstUser())->set('id', $userID)->set('name', 'probe');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    // Made for a node with no page class, so no real page loads its object.
    $GLOBALS['node'] = 'rst';
    $GLOBALS['sub'] = $sub;
    $manager = new \FOG\Base\FOGPageManager();
    $GLOBALS['node'] = $node;
    $GLOBALS['id'] = 'host' === $node ? 7 : 0;

    $page = new RstPage();
    foreach (['_nodes' => [$node => $page], 'classValue' => $node] as $name => $value) {
        $property = new \ReflectionProperty(\FOG\Base\FOGPageManager::class, $name);
        $property->setAccessible(true);
        $property->setValue($manager, $value);
    }

    FogTestHarness::setStatic('Authorization', '_permCache', [RST_USER => ['host.view', 'host.edit']]);
    FogTestHarness::setStatic('Authorization', '_registry', null);
    $hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
    $kept = $hooks->data;
    $throws = static function () use ($fault) {
        throw $fault;
    };
    if ('csrf' === $check) {
        RstUser::$fault = $fault;
    } elseif ('permission' === $check) {
        $hooks->data['PERMISSION_REGISTRY_DATA'] = [$throws];
    } elseif ('scope' === $check) {
        $hooks->data['OBJECT_SCOPE_CHECK'] = [$throws];
    }
    $out = null;
    ob_start();
    try {
        $manager->render();
    } catch (\Throwable $e) {
        $out = $e;
    } finally {
        ob_end_clean();
        $hooks->data = $kept;
        RstUser::$fault = null;
    }
    return [$page->ran, $out];
}

$t = new FogChecks();

// A check that throws: the page method does not run, and the exception comes
// out, so the request is answered as a failure.
$cases = [
    ['permission', 'GET'],
    ['permission', 'POST'],
    ['scope', 'GET'],
    ['scope', 'POST'],
    ['csrf', 'POST'],
];
foreach ($cases as list($check, $method)) {
    foreach ([new \RuntimeException('no answer'), new \Error('no answer')] as $fault) {
        list($ran, $out) = rstRender($method, $check, $fault);
        $what = sprintf('%s, the %s check throws %s', $method, $check, get_class($fault));
        $t->check("$what: the page method does not run", [] === $ran);
        $t->check("$what: the exception comes out of render()", $out === $fault);
    }
}
// The check of the node's own permission, for a sub that is not a method.
list($ran, $out) = rstRender('GET', 'permission', $fault = new \RuntimeException('no answer'), 'host', 'nosuchsub');
$t->check('a sub that falls back to the index: the index does not run', [] === $ran && $out === $fault);

// Normal requests.
foreach ([['GET', 'edit', 'edit'], ['POST', 'edit', 'editPost'], ['GET', '', 'index']] as list($method, $sub, $want)) {
    list($ran, $out) = rstRender($method, '', null, 'host', $sub);
    $t->check("$method sub='$sub': $want runs once", [$want] === $ran && null === $out);
}
foreach (['schema', 'client'] as $node) {
    list($ran, $out) = rstRender('GET', '', null, $node, '', 0);
    $t->check("signed out, node=$node: its page runs", ['index'] === $ran && null === $out);
}

$t->finish();
