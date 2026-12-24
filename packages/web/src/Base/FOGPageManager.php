<?php
/**
 * Manages and presents the page items
 *
 * PHP version 7.4+
 *
 * @category FOGPageManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Base;

use FOG\Auth\Authorization;
use FOG\Router\HTTPResponseCodes;
use FOG\Util\UploadLimit;

/**
 * Manages and presents the page items
 *
 * @category FOGPageManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FOGPageManager extends FOGBase
{
    /**
     * Pages node reference point
     *
     * @var array
     */
    private $_nodes = [];
    /**
     * The pages class value
     *
     * @var string
     */
    protected $classValue;
    /**
     * The pages method to use
     *
     * @var string
     */
    protected $methodValue;
    /**
     * Replaces the variable passed with nicer names
     *
     * @param string $value the valu
     *
     * @return string
     */
    public static function replaceVariable(&$value)
    {
        $value = trim($value);
        $value = preg_replace(
            '#[^\w]#',
            '_',
            urldecode($value)
        );
        $value = trim($value);
        return $value;
    }
    /**
     * Initializes the pages
     */
    public function __construct()
    {
        parent::__construct();
        global $node;
        global $sub;
        if (!empty($node)) {
            $this->classValue = self::replaceVariable($node);
        } else {
            $this->classValue = 'home';
        }
        $this->loadPageClasses();
        $this->methodValue = self::replaceVariable($sub);
        self::$HookManager->processEvent(
            'SEARCH_PAGES',
            ['searchPages' => &self::$searchPages]
        );
    }
    /**
     * Gets the page class
     *
     * @param string $override The sting to use in case.
     *
     * @return object
     */
    public function getFOGPageClass($override = '')
    {
        if (empty($override)) {
            $override = $this->classValue;
        }
        return $this->_nodes[$override];
    }
    /**
     * Whether a resolved method name is an Ajax or Post handler. Case
     * insensitive, because method_exists() is.
     *
     * @param string $method the resolved method name
     *
     * @return bool
     */
    private static function _isSuffixedHandler(string $method): bool
    {
        return 1 === preg_match('/(ajax|post)$/i', $method);
    }
    /**
     * Whether a resolved method name is a Post handler. Case insensitive,
     * because method_exists() is: sub=EDITPOST reaches editPost.
     *
     * @param string $method the resolved method name
     *
     * @return bool
     */
    private static function _isPostHandler(string $method): bool
    {
        return 1 === preg_match('/post$/i', $method);
    }
    /**
     * Answers 405 for a handler that must arrive by POST, and stops. The
     * Allow header names the one method it accepts, as a 405 must.
     *
     * @param string $title the toast title
     *
     * @return never
     */
    private static function _methodNotAllowed(string $title)
    {
        header('Content-type: application/json');
        header('Allow: POST');
        http_response_code(HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED);
        echo json_encode(
            [
                'error' => _('Method Not Allowed'),
                'title' => $title
            ]
        );
        exit;
    }
    /**
     * Whether a resolved method name is a destructive handler with no
     * Ajax or Post suffix. delete and deletemulti destroy objects, but the
     * suffix test misses them, so bulk delete ran with no CSRF check on
     * every page. Overrides (roles, user groups, plugins) run their own
     * guards before the parent method, so the check belongs here, ahead of
     * all of them. Case insensitive, because method_exists() is.
     *
     * @param string $method the resolved method name
     *
     * @return bool
     */
    private static function _isDestructiveHandler(string $method): bool
    {
        return in_array(strtolower($method), ['delete', 'deletemulti'], true);
    }
    /**
     * Whether ?sub= may dispatch to this method.
     *
     * method_exists() is true for a protected or a static method too, and
     * this class extends FOGBase, so PHP let render() call a protected
     * FOGBase method on the page object. A sub is a public instance
     * method; anything else answers like an unknown sub (#2627).
     *
     * @param object $class  the page
     * @param string $method the method name
     *
     * @return bool
     */
    private static function _isDispatchable($class, string $method): bool
    {
        if ('' === $method || !method_exists($class, $method)) {
            return false;
        }
        $ref = new \ReflectionMethod($class, $method);
        return $ref->isPublic() && !$ref->isStatic();
    }
    /**
     * Gets the name of the page
     *
     * @return string
     */
    public function getFOGPageName()
    {
        return $this->getFOGPageClass()
            ->name;
    }
    /**
     * Gets the page title
     *
     * @return string
     */
    public function getFOGPageTitle()
    {
        return $this->getFOGPageClass()
            ->title;
    }
    /**
     * Prints the data to the browser/screen
     *
     * @return void
     */
    public function render()
    {
        global $node;
        global $sub;
        global $id;
        $nodes = [
            'client',
            'schema'
        ];
        // Any POST supersedes a saved body that no GET replayed, even one
        // that exits below without reaching its handler (#2522).
        if (self::$post && session_status() === PHP_SESSION_ACTIVE) {
            unset($_SESSION['post_request_vals']);
        }
        if (!self::$FOGUser->isValid()
            && !in_array($node, $nodes)
        ) {
            return;
        }
        $method = $this->methodValue;
        $fellBackToIndex = false;
        try {
            if (!array_key_exists($this->classValue, $this->_nodes)) {
                // Dispatch owns the unknown-node case.
                //
                // It used to be caught upstream: buildMainMenuItems() compared
                // $node against the known node list and redirected to the
                // dashboard, and that ran from Page::__construct() -- before
                // this dispatch. The menu build now happens at page-render
                // time so AJAX requests stop building a menu they discard,
                // which puts it AFTER dispatch, so the guard can no longer be
                // relied on to get here first.
                //
                // Redirect rather than throw. Throwing landed in the catch
                // below, which called get_class($class) with $class still
                // unassigned -- on PHP 8 a TypeError, uncaught, so an unknown
                // node returned a bare HTTP 500 with an empty body. Matching
                // the old 308-to-dashboard keeps the behavior users and any
                // stale bookmarks already expect.
                self::redirect('../management/index.php');
                // redirect() returns for a service request; an unknown
                // node must still dispatch nothing.
                return;
            }
            $class = $this->getFOGPageClass();
            if ($this->classValue == 'schema'
                || !self::_isDispatchable($class, $method)
                || empty($method)
            ) {
                $method = 'index';
                $fellBackToIndex = true;
                (new Page())
                    ->addJavascript("js/fog/{$node}/fog.{$node}.list.js");
            }
            // The schema deploy endpoint must run before any user/session or
            // database exists (fresh install), so it cannot satisfy
            // checkAuthAndCSRF(). Allow it without auth ONLY when a valid
            // bootstrap credential is presented: the installer's request
            // header, or the URL token while the install is still userless.
            // Every other node -- and schema without one -- still requires
            // auth (#825). An admin upgrading needs no bypass; 'schema' is an
            // Authorization::EXEMPT_NODES entry, so they pass the gate below.
            $schemaBootstrap = ($node === 'schema'
                && self::validSchemaBootstrap());
            if (self::$ajax && self::_isDispatchable($class, $method.'Ajax')) {
                $method .= 'Ajax';
            }
            if (self::$post && self::_isDispatchable($class, $method.'Post')) {
                $method .= 'Post';
            }
            // The destructive handlers must arrive by POST. The CSRF check
            // returns early on a GET by design, so without this a plain
            // cross-site GET to sub=deletemulti would reach the handler
            // unchecked. Every shipped caller POSTs.
            if (!$schemaBootstrap
                && self::_isDestructiveHandler($method)
                && 'POST' !== strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET')
            ) {
                self::_methodNotAllowed(_('Delete Fail'));
            }
            // A Post handler must arrive by POST. A GET (or HEAD, PUT) that
            // names it (sub=editPost, sub=EDITPOST) passes method_exists(),
            // so no suffix is appended. The CSRF check returns early on a
            // GET, and the permission gate resolves the lowercased sub with
            // isPost false to "view". So the handler ran with view
            // permission and no CSRF check (#2882).
            if (!$schemaBootstrap
                && self::_isPostHandler($method)
                && 'POST' !== strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET')
            ) {
                self::_methodNotAllowed(_('Error'));
            }
            // One CSRF gate for every suffixed handler and for the two
            // unsuffixed destructive handlers (delete, deletemulti), after
            // both suffix blocks. Two bypasses came from checking only where
            // the suffix was appended. A request that names the suffixed method itself
            // (sub=pendingAgentsAjax) passes method_exists(), so no suffix
            // is appended and no check ran. And method_exists() ignores
            // case, so sub=removeagentseatajax reaches the handler while a
            // case-sensitive suffix test misses it. The handler then ran
            // behind only the role permission, which lowercases the sub.
            if (!$schemaBootstrap
                && (self::_isSuffixedHandler($method)
                || self::_isDestructiveHandler($method))
            ) {
                self::checkAuthAndCSRF();
            }
            // Role-based permission gate: every page load, AJAX fragment,
            // and POST funnels through here. Resolution uses the base sub
            // (not the Ajax/Post-suffixed method) plus the actual request
            // method. Denial responds/redirects and exits.
            if (!$schemaBootstrap) {
                // A sub that is not a method falls back to the node's index
                // page above, but the check below is for the REQUESTED sub.
                // A global sub override (apitokens, bootpinlist, ...) gives
                // that sub the same permission on every node, so a holder of
                // only that permission reached any node's index page, which
                // needs the node's own default permission (#3035). Require
                // that one too. It only narrows: a request that reaches a
                // real method is unchanged.
                //
                // Checked FIRST, so a refused fallback writes no audit row
                // that says the requested sub's permission was allowed.
                if ($fellBackToIndex) {
                    Authorization::requirePagePermission(
                        $this->classValue,
                        ''
                    );
                }
                Authorization::requirePagePermission(
                    $this->classValue,
                    $this->methodValue
                );
                // Object-scope boundary (optional, plugin-enforced): when a
                // single object is addressed by URL id, confirm it is within
                // the acting user's scope. Inert unless a listener registers
                // for OBJECT_SCOPE_CHECK.
                Authorization::requirePageObjectScope(
                    $this->classValue,
                    $id
                );
            }
            // PHP drops the body of a POST over post_max_size, so the handler
            // would report an empty form (#3662). Answer for every upload here,
            // after sign-in, CSRF and permission, before the handler.
            $limit = (string)ini_get('post_max_size');
            if (!$schemaBootstrap
                && self::$FOGUser->isValid()
                && UploadLimit::postDropped($_SERVER, $_POST, $_FILES, $limit)
            ) {
                // A handler with no Post or Ajax suffix checks CSRF itself,
                // and it does not run now.
                self::checkAuthAndCSRF();
                header('Content-type: application/json');
                http_response_code(HTTPResponseCodes::HTTP_PAYLOAD_TOO_LARGE);
                echo json_encode(
                    [
                        'error' => UploadLimit::tooLargeMessage($limit),
                        'title' => _('Upload Failed')
                    ]
                );
                exit;
            }
            if (self::$post) {
                self::setRequest();
            } else {
                self::resetRequest();
            }
        } catch (\Exception $e) {
            $this->debug(
                _('Failed to Render Page: Node: %s, Error: %s'),
                [
                    // The node name, not get_class($class): $class is assigned
                    // inside the try, so anything thrown before that left it
                    // undefined and get_class(null) fatally errored *inside the
                    // error handler*, replacing the real diagnostic with an
                    // uncaught TypeError. classValue is always set and is what
                    // "Node: %s" actually wants.
                    $this->classValue,
                    $e->getMessage()
                ]
            );
        }
        // Nothing to dispatch to if the try never got as far as assigning
        // $class. Calling a method on null here would be a second fatal, in
        // the path that is supposed to be recovering from the first.
        if (!isset($class) || !is_object($class)) {
            return;
        }
        $class->{$method}();
    }
    /**
     * Registers the class for display
     *
     * @param object $class the page to register
     *
     * @return void
     */
    private function _register($class)
    {
        if (!$class) {
            die(_('No class value sent'));
        }
        try {
            if (!($class instanceof FOGPage)) {
                throw new \Exception(_('Class is not extended from FOGPage'));
            }
            if (!$class->node) {
                throw new \Exception(_('No node associated'));
            }
            self::info(
                sprintf(
                    _('Adding FOGPage: %s, Node: %s'),
                    self::shortName($class),
                    $class->node
                )
            );
            $this->_nodes[$class->node] = $class;
        } catch (\Exception $e) {
            $this->debug(
                _('Failed to add Page: Node: %s, Page Class: %s, Error: %s'),
                [
                    $class->node,
                    self::shortName($class),
                    $e->getMessage()
                ]
            );
        }
        return $this;
    }
    /**
     * The report class a `?node=report&f=` value names, or '' for none.
     *
     * The report name off the URL is a bare, user-supplied string; qualify()
     * is what turns it into the namespaced core report it names, and leaves
     * a plugin's alone.
     *
     * It must name the same report Authorization::_reportNode() gates on, or
     * a request passes one report's gate and loads another report:
     *
     *   - Strict decode, as the gate does. A loose decode skips characters
     *     that are not base64, so a malformed f that the gate read as "no
     *     report" (report.view) still loaded a gated report, e.g. Product
     *     Keys or the Audit Report.
     *   - Bare names only. qualify() passes a namespaced name through
     *     unchanged, so "FOG\Reports\Product_Keys" loaded the report while
     *     the gate, which maps the short name, asked for report.view. A bare,
     *     trimmed name gives the gate and qualify() the same lowercase key.
     *
     * @param string $f the raw `f` query value
     *
     * @return string the class name, or '' when f names no report
     */
    public static function reportClassFromF(string $f): string
    {
        $name = base64_decode($f, true);
        // trim() as the gate does, and \z rather than $, which would also
        // match before a trailing newline.
        $name = false === $name ? '' : trim($name);
        if (1 !== preg_match('/^[A-Za-z0-9 _]+\z/', $name)) {
            return '';
        }
        return self::qualify(str_replace(' ', '_', $name));
    }
    /**
     * Loads the page class for us
     *
     * @return void
     */
    public function loadPageClasses()
    {
        global $node;
        // Core pages are src/Pages/<Class>.php and a plugin's are
        // <plugin>/src/Pages/<Class>.php -- one shape, two roots. Two calls
        // because they are two roots, not because core is special (ADR 0035).
        $files = self::fastmerge(
            self::coreitems('Pages'),
            self::pluginitems('Pages')
        );

        foreach ($files as &$file) {
            $className = self::classFromDiscoveredFile($file);
            if ($node == 'report') {
                $f = filter_input(INPUT_GET, 'f');
                if ($f) {
                    $className = self::reportClassFromF((string)$f);
                }
            }
            if (!$className || !isset($className)) {
                continue;
            }
            if (in_array($className, get_declared_classes())
                || class_exists($className, false)
            ) {
                continue;
            }
            // The same two failure shapes FOGBase::startClassFromFiles()
            // already guards, for the same reason -- and the consequence is
            // worse here, because this runs on the way to rendering EVERY
            // page rather than only while registering listeners.
            //
            // get_class_vars() on a name no class declares is an uncaught
            // TypeError in PHP 8, thrown out of FOGPageManager's constructor,
            // which management/index.php builds before it can render
            // anything. So one bad file is a bodyless 500 on the whole admin
            // UI, not just on that plugin's own page -- and deleting the file
            // does NOT clear it, because the class-file list is a TTL-cached
            // snapshot that keeps naming it for up to five more minutes.
            //
            // Reachable from outside the tree since ADR 0009: a third-party
            // plugin whose page file does not declare the class its name
            // promises (a namespace that is not the one its directory implies
            // is the easy way to get there) takes the whole UI down for
            // everyone, and the only way out is a shell. Observed exactly
            // that way while verifying the PSR-4 move -- a probe plugin
            // uploaded through Plugin Management, 500 on every page, and the
            // fix was rm plus clearing /opt/fog/cache/pluginsrc.*.json.
            //
            // Narrower now than it was: the class name is DERIVED from the
            // path (ADR 0035) rather than looked up from a basename, so a
            // filename and a class that disagree can no longer name a class
            // no file declares. What is left is a file that declares
            // something else entirely, which is what these two guards report.
            //
            // Skipped and logged rather than swallowed, and error_log() for
            // the reasons startClassFromFiles() sets out: a page that does
            // not register is a feature that silently stops happening, and
            // this can run before FOG can write its own log.
            if (!is_file($file)) {
                error_log(
                    sprintf(
                        'FOG loadPageClasses: %s is in the cached class file'
                        . ' list but no longer exists; skipping %s. Harmless'
                        . ' if a plugin was just updated -- the list refreshes'
                        . ' on its own.',
                        $file,
                        $className
                    )
                );
                continue;
            }
            if (!class_exists($className)) {
                error_log(
                    sprintf(
                        'FOG loadPageClasses: %s does not declare %s, so its'
                        . ' page cannot be registered. A page file must'
                        . ' declare a class named after the file: a core page'
                        . ' is src/Pages/<Class>.php declaring'
                        . ' FOG\Pages\<Class>, and a plugin page is'
                        . ' <plugin>/src/Pages/<Class>.php declaring'
                        . ' FOG\Plugins\<Segment>\Pages\<Class>, where'
                        . ' <Segment> lowercases to the plugin\'s own'
                        . ' directory name. See ADR 0035.',
                        $file,
                        $className
                    )
                );
                continue;
            }
            $vals = get_class_vars($className);
            // ?? null, not a bare read: a class with no $node property is an
            // undefined-key warning here, and the answer is the same as a
            // mismatch -- this is not the page being asked for.
            if (($vals['node'] ?? null) !== trim($node)) {
                continue;
            }
            unset($vals);
            $class = new $className;
            $this->_nodes[$this->classValue] = $class;
            $this->_register($class);
            unset($class);
        }
    }
}
