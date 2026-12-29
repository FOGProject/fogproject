<?php
/**
 * The page display/modifier
 *
 * PHP version 7.4+
 *
 * @category Page
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Base;

use FOG\Util\WebLogo;

/**
 * The page display/modifier
 *
 * @category Page
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Page extends FOGBase
{
    /**
     * The title element.
     *
     * @var string
     */
    protected $title;
    /**
     * The body container
     *
     * @var string
     */
    protected $body;
    /**
     * The menu container
     *
     * @var mixed
     */
    protected $menu;
    /**
     * The menu hook container
     *
     * @var mixed
     */
    protected $menuHook;
    /**
     * The core entries at the top of the Resources section
     *
     * @var mixed
     */
    protected $menuResources;
    /**
     * The media container
     *
     * @var mixed
     */
    protected $media;
    /**
     * The theme container
     *
     * @var mixed
     */
    protected $theme;
    /**
     * If this is homepage
     *
     * @var bool
     */
    protected $isHomepage;
    /**
     * The page title container
     *
     * @var string
     */
    protected $pageTitle;
    /**
     * The section title container
     *
     * @var string
     */
    protected $sectionTitle;
    /**
     * The stylesheets to add
     *
     * @var array
     */
    protected $stylesheets = [];
    /**
     * The javascripts to add
     *
     * @var array
     */
    protected $javascripts = [];
    /**
     * Stylesheets that are common to every authenticated page.
     *
     * @var array
     */
    protected static $commonStylesheets = [
        'css/bootstrap5.min.css',
        'css/tempus-dominus.min.css',
        'css/font-awesome.min.css',
        'css/select2.min.css',
        'css/select2-bootstrap-5-theme.min.css',
        'css/ionicons.min.css',
        'css/datatables.min.css',
        // Styles the calendar the SearchBuilder date conditions open.
        // Outside datatables.min.css because that file is downloader-builder
        // output -- see the note in js/datatables.min.js.
        'css/dataTables.dateTime.min.css',
        'css/slider.css',
        'css/animate.css',
        'css/pace.min.css',
        'css/adminlte4.min.css',
        'css/fog-default-ui.min.css'
    ];
    /**
     * Stylesheets for unauthenticated pages (login, schema, client).
     * Kept slim so the login page loads fast on slow/mobile connections.
     *
     * @var array
     */
    protected static $loginStylesheets = [
        'css/bootstrap5.min.css',
        'css/font-awesome.min.css',
        'css/select2.min.css',
        'css/select2-bootstrap-5-theme.min.css',
        'css/animate.css',
        'css/pace.min.css',
        'css/adminlte4.min.css',
        'css/fog-default-ui.min.css'
    ];
    /**
     * Scripts that must be executed at most once per browser session.
     *
     * renderPage() in fog.common.js re-adds every script a page declares on
     * each AJAX navigation, and that is deliberate: FOG's page scripts are
     * IIFEs that wire the new DOM the moment they run, so a page revisited
     * without re-executing its script would render buttons that do nothing.
     *
     * A library is the opposite case. swagger-ui-bundle.js defines a global
     * and touches nothing until it is called, so re-running it only builds a
     * second copy of a 1.5MB module graph -- measured on the 1.6 lab with
     * forced GC, and creating no Swagger instances at all, each re-execution
     * kept ~3.5MB that collection never returned (10MB, 14, 18, 21, 24).
     *
     * Naming a script here means: never remove it on navigation, and add it
     * only if it is not already loaded.
     *
     * The bar for this list is that the script has NO side effects at
     * execution time. jscolor.js deliberately is NOT here despite looking
     * similar: it scans the DOM for .jscolor inputs when it runs, so loading
     * it once would leave the storage node edit page with no color pickers
     * the second time it is opened. If in doubt, leave a script out -- the
     * cost of being wrong is silent, and it is missing behavior rather than
     * a visible error.
     *
     * @var array
     */
    protected static $onceJavascripts = [
        'js/swagger-ui-bundle.js',
        'js/swagger-ui-standalone-preset.js',
        // Defines the CodeMirror global and touches nothing until an editor
        // is made from it (#2260).
        'js/codemirror.min.js',
        // The shell mode of the post-download script editor (#2322). It
        // registers on the CodeMirror global above, so it follows it.
        'js/codemirror-mode-shell.min.js'
    ];
    /**
     * Javascripts that are common to every page.
     * Currently, the contents of this array is added to $javascripts for output.
     *
     * @var array
     */
    protected static $commonJavascripts = [
        'js/jquery.min.js',
        'js/bootstrap5.bundle.min.js',
        'js/fog/bootstrap-jquery-shim.js',
        'js/bootstrap-slider.min.js',
        'js/moment.min.js',
        'js/popper.min.js',
        'js/tempus-dominus.min.js',
        'js/fog/datetimepicker-shim.js',
        'js/vfs_fonts.js',
        'js/fastclick.js',
        'js/jquery-cron.min.js',
        'js/select2.full.min.js',
        'js/jquery.slimscroll.min.js',
        'js/adminlte4.min.js',
        'js/datatables.min.js',
        // MUST follow datatables.min.js: it registers itself onto
        // $.fn.dataTable.DateTime, which SearchBuilder tests for at table
        // init. Absent, a grid carrying any date column throws
        // "SearchBuilder Requires DateTime" as a browser alert and no table
        // is built at all -- and DataTables' own type detection reaches that
        // verdict on its own, so it is not avoidable by declining to type a
        // column as a date.
        'js/dataTables.dateTime.min.js',
        'js/bootbox.min.js',
        'js/pace.min.js',
        'js/input-mask/jquery.inputmask.js',
        'js/input-mask/jquery.inputmask.extensions.js',
        'js/input-mask/jquery.inputmask.regex.extensions.js',
        'js/input-mask/jquery.inputmask.numeric.extensions.js',
        'js/input-mask/jquery.inputmask.date.extensions.js',
        'js/fog/bootstrap-csrf.js',
        'js/fog/fog.common.js',
        // Shows, hides and requires a field by the value of another field,
        // from the attributes FOGPageRender::fieldWhen() writes (#3385).
        // Authenticated list only -- the login page declares no rule.
        'js/fog/fog.conditional.fields.js',
        // After fog.common.js: it uses $.escapeHtml. Defines $.fogOverview,
        // the list and pane loader every Overview page's own script calls.
        // Authenticated list only -- the login page has no Overview.
        'js/fog/fog.overview.js',
        // After fog.common.js: it registers window.fogSavedFilters, which the
        // grid toolbar's Filters button calls. Authenticated list only -- the
        // login page has no grids and no session to own a filter.
        'js/fog/fog.filters.js',
        // Authenticated list only. The impersonation trigger and its modal
        // are emitted by the page shell for a signed-in user, so the login
        // page has neither -- and no session to impersonate from.
        'js/fog/fog.impersonate.js',
        // After fog.common.js: it uses fogPrefStore(). Fills the container
        // of the page shell, which only a signed-in user has (#3974).
        'js/fog/fog.notices.js',
        // After fog.notices.js: Show again calls $.fogLoadNotices(). Fills
        // "Saved for you" in the Preferences dialog of the page shell (#3975).
        'js/fog/fog.savedprefs.js',
        'js/fog/theme.js'
    ];
    /**
     * Javascripts for unauthenticated pages (login, schema, client).
     * fog.common.js guards its DataTables/inputmask/tooltip integrations so it
     * runs cleanly without the heavy libraries the full app list carries.
     * adminlte4.min.js stays: the client download page renders card-collapse
     * buttons whose behavior lives in its CardWidget.
     *
     * @var array
     */
    protected static $loginJavascripts = [
        'js/jquery.min.js',
        // Needed for $.notify(): toasts are Bootstrap's Toast component now,
        // and this list carried no Bootstrap JS at all. The login page is
        // where the queued flash messages land -- "logged out due to
        // inactivity" is preserved across the session rebuild in
        // User::logout() specifically so it can toast here -- so without this
        // that notice dies on `bootstrap is not defined` and the user is
        // returned to a login screen that never says why.
        'js/bootstrap5.bundle.min.js',
        'js/select2.full.min.js',
        'js/adminlte4.min.js',
        'js/pace.min.js',
        'js/fog/bootstrap-csrf.js',
        'js/fog/fog.common.js',
        'js/fog/theme.js'
    ];
    /**
     * Initializes the page element
     *
     * @throws Exception
     * @return void
     */
    public function __construct()
    {
        global $node;
        global $sub;
        parent::__construct();
        $stylesheets = self::$FOGUser->isValid()
            ? self::$commonStylesheets
            : self::$loginStylesheets;
        foreach ($stylesheets as $stylesheet) {
            $this->addCSS($stylesheet);
        }
        // Node scoped stylesheets, same reasoning as the node scoped scripts
        // in setJavascripts(): this is the Page instance that renders, so it
        // is the only one whose addCSS() survives. Swagger UI's stylesheet is
        // 182KB and belongs on exactly one page, and the FOG overlay after it
        // keys off data-bs-theme so the reference follows the dark mode toggle
        // rather than staying white in a dark UI.
        if ('apidocs' === $node) {
            $this->addCSS('css/swagger-ui.css');
            $this->addCSS('css/swagger-ui-fog.css');
        }
        // The iPXE menu script editor (#2260), on the node's pages only. The
        // FOG overlay after it follows the dark mode toggle.
        // The post-download script editor (#2322) uses the same editor.
        if ('ipxe' === $node || 'postdownload' === $node) {
            $this->addCSS('css/codemirror.css');
            $this->addCSS('css/codemirror-fog.css');
        }
        if (!$this->theme) {
            $this->theme = self::getSetting('FOG_THEME');
            if (!$this->theme) {
                $this->theme = 'default/fog.css';
            } elseif (!file_exists("../management/css/$this->theme")) {
                $this->theme = 'default/fog.css';
            }
            $dispTheme = "css/$this->theme";
            $this->imagelink = 'css/'
                . dirname($this->theme)
                . '/images/';
            if (!file_exists("../management/$dispTheme")) {
                $dispTheme = 'css/default/fog.css';
            }
        }
        if (!isset($node)
            || !$node
        ) {
            $node = 'home';
        }
        $homepages = [
            'home',
            'dashboard',
            'schema',
            'client',
            'ipxe',
            'login',
            'logout'
        ];
        $this->isHomepage = in_array($node, $homepages)
            || !self::$FOGUser->isValid();
        // Menu building deliberately does NOT happen here -- see render(),
        // which builds it only when the page shell is actually emitted.
        $files = [];
        if (!self::_isContentOnly()) {
            $files = self::$FOGUser->isValid()
                ? self::$commonJavascripts
                : self::$loginJavascripts;
        }
        if (!self::$FOGUser->isValid()) {
            $files[] = 'js/fog/fog.login.js';
        } else {
            $subset = $sub;
            $node = preg_replace(
                '#_#',
                '-',
                $node
            );
            $subset = preg_replace(
                '#_#',
                '-',
                $subset
            );
            $filepaths = '';
            if (empty($subset)) {
                $filepaths = "js/fog/{$node}/fog.{$node}.js";
            } else {
                $filepaths = "js/fog/{$node}/fog.{$node}.{$subset}.js";
            }
            // Both nodes show one page, on every sub that draws one (#4043).
            if (in_array($node, ['service', 'module'], true)) {
                $filepaths = 'js/fog/service/fog.service.overview.js';
            }
            $jscolorNodeSubArray = [
                'about' => ['settings'],
                'storagenode' => [
                    'list',
                    'add',
                    'edit'
                ]
            ];
            $jscolorneeded = false;
            switch ($node) {
                case 'about':
                    if ('settings' == $sub) {
                        $jscolorneeded = true;
                    }
                    break;
                case 'storagenode':
                    if (in_array($sub, $jscolorNodeSubArray[$node])) {
                        $jscolorneeded = true;
                    }
                    break;
                default:
                    $jscolorneeded = false;
            }
            if ($jscolorneeded) {
                $files[] = 'js/jscolor.js';
            }
            // Swagger UI renders the API reference. It has to be added here,
            // with the rest of the page's scripts, because this list is built
            // on the Page instance that actually renders. A page class calling
            // getClass('Page')->addJavascript() gets a fresh throwaway object
            // -- getClass() news one up every call -- so the asset is served
            // but never referenced, and the only symptom is a blank panel.
            //
            // Node scoped like jscolor above: the bundle is 1.5MB and nothing
            // else on the site uses it. Listed before the node's own list.js
            // so it is defined first, though fog.apidocs.list.js no longer
            // depends on that.
            //
            // fog.apidocs.snippets.js goes with it, and before the node's own
            // list.js, because that file reads FogRequestSnippets at render
            // time to build the try-it snippet tabs. If it is missing, the
            // page shows no command, because Swagger UI's own shows the token.
            if ('apidocs' === $node) {
                $files[] = 'js/swagger-ui-bundle.js';
                $files[] = 'js/swagger-ui-standalone-preset.js';
                $files[] = 'js/fog/apidocs/fog.apidocs.snippets.js';
            }
            // Reports draw charts (ADR 0030), so Chart.js and the panel
            // renderer go with the node -- the same node scoping jscolor
            // and Swagger UI above use, and for the same reason.
            //
            // Scoped to the node rather than to the reports that actually
            // have a chart, because this list is built by the Page instance
            // that renders and the report class has not run yet. Both files
            // are no-ops on a report with no canvas, and Chart.js is an
            // order of magnitude smaller than the Swagger bundle already
            // loaded this way. Listed before the node's own file.js so
            // `Chart` is defined by the time the panels file runs.
            // The iPXE menu script editor (#2260): line numbers, and the
            // label and goto check as the administrator types. Node scoped
            // like Swagger UI above, and before the node's own file, which
            // wires the editor onto its form.
            if ('ipxe' === $node) {
                $files[] = 'js/codemirror.min.js';
                $files[] = 'js/fog/ipxe/fog.ipxe.script.js';
            }
            // The post-download script editor (#2322): CodeMirror, its shell
            // mode, then the node's editor script. Node scoped like the
            // iPXE editor above.
            if ('postdownload' === $node) {
                $files[] = 'js/codemirror.min.js';
                $files[] = 'js/codemirror-mode-shell.min.js';
                $files[] = 'js/fog/postdownload/fog.postdownload.js';
            }
            if ('report' === $node) {
                $files[] = 'js/Chart/chart.umd.min.js';
                $files[] = 'js/fog/report/fog.report.panels.js';
            }
            // The Boot PIN lifetime converter (#2638): the image Boot PIN
            // tab and the multicast PIN modal both call
            // FogBootPinLifetime.lifetime(). Before the node's own file,
            // so the global exists when that file binds its handlers.
            if ('image' === $node || 'task' === $node) {
                $files[] = 'js/fog/fog.bootpin.lifetime.js';
            }
        }
        if (isset($filepaths) && $filepaths && !file_exists($filepaths)) {
            $listpath = "js/fog/{$node}/fog.{$node}.list.js";
            if (file_exists($listpath)) {
                $files[] = $listpath;
            }
        }
        if (isset($filepaths) && file_exists($filepaths)) {
            $files[] = $filepaths;
        }
        // The Reserve button on a DHCP lease row opens the reservation form
        // on the leases page itself, so the reservation script loads there
        // too. Appended here, after the sub's own file above, so it follows
        // fog.network.netleases.js.
        if ('network' === $node && 'netleases' === $sub) {
            $files[] = 'js/fog/network/fog.network.netreservations.js';
        }
        // The Information tab of a storage node is the page of node=hwinfo, so
        // its script loads there too.
        if ('storagenode' === $node && 'edit' === $sub) {
            $files[] = 'js/fog/hwinfo/fog.hwinfo.list.js';
        }
        if ($this->isHomepage
            && self::$FOGUser->isValid()
            && ($node == 'home'
            || !$node)
        ) {
            $files[] = 'js/Chart/chart.umd.min.js';
            $files[] = 'js/Chart/chartjs-adapter-moment.min.js';
            $files[] = 'js/fog/dashboard/fog.dashboard.js';
        }
        if ($node === 'schema') {
            $files[] = 'js/fog/schema/fog.schema.js';
        }
        self::$HookManager->processEvent(
            'PAGE_JS_FILES',
            ['files' => &$files]
        );
        $files = array_unique((array)$files);
        foreach ($files as &$path) {
            if (!file_exists($path)) {
                continue;
            }
            $this->addJavascript($path);
            unset($path);
        }
    }
    /**
     * Sets the title
     *
     * @param string $title the title to set
     *
     * @return object
     */
    public function setTitle($title)
    {
        $this->pageTitle = $title;
        return $this;
    }
    /**
     * Sets the section title
     *
     * @param string $title the title to set
     *
     * @return object
     */
    public function setSecTitle($title)
    {
        $this->sectionTitle = $title;
        return $this;
    }
    /**
     * The ?ver= a stylesheet or script tag carries, so a changed file is
     * fetched again rather than served from the browser's cache.
     *
     * FOG_BCACHE_VER was the whole of this, bumped by hand whenever a
     * script changed -- and not bumped when it was forgotten, which with
     * a 30-day max-age on static files meant a returning browser ran the
     * previous fog.common.js against the current server for a month. The
     * file's own mtime cannot be forgotten: a deploy that changes the file
     * changes it, and a deploy that does not leaves the cache valid. The
     * constant stays in front as the global bust it always was, for the
     * day a change needs EVERY asset refetched at once.
     *
     * Paths are what the tags carry, relative to the management directory
     * (`js/fog/fog.common.js`, `../management/css/fog.css`, a plugin's
     * `../lib/plugins/<name>/js/...`). One that resolves to no file --
     * an absolute URL, a CDN, a typo -- gets the bare constant, which is
     * what it got before.
     *
     * @param string $path The asset path as written in the tag.
     *
     * @return string
     */
    public static function assetVersion($path)
    {
        $path = (string)$path;
        $file = '';
        if ('' !== $path
            && false === strpos($path, '://')
            && 0 !== strpos($path, '//')
            && 0 !== strpos($path, '/')
        ) {
            $file = (string)realpath(
                dirname(__DIR__, 2) . '/management/' . $path
            );
        }
        if ('' === $file || !is_file($file)) {
            return (string)FOG_BCACHE_VER;
        }
        return FOG_BCACHE_VER . '.' . (int)filemtime($file);
    }
    /**
     * The asset paths of one X-FOG-* header, each with its ?ver= appended.
     *
     * @param array $paths Asset paths as the tags would carry them.
     *
     * @return array
     */
    private static function _versionedAssets($paths)
    {
        $out = [];
        foreach ((array)$paths as $path) {
            if (null === $path || '' === $path) {
                continue;
            }
            $out[] = $path . '?ver=' . self::assetVersion($path);
        }
        return $out;
    }
    /**
     * Adds a css path
     *
     * @param string $path the path to add
     *
     * @return object
     */
    public function addCSS($path)
    {
        $this->stylesheets[] = "../management/$path";
        return $this;
    }
    /**
     * Adds a javascript path
     *
     * @param string $path the path to add
     *
     * @return object
     */
    public function addJavascript($path)
    {
        $this->javascripts[] = $path;
        return $this;
    }
    /**
     * Starts the body
     *
     * @return object
     */
    public function startBody()
    {
        ob_start();
        return $this;
    }
    /**
     * Ends the body
     *
     * @return object
     */
    public function endBody()
    {
        $this->body = ob_get_clean();
        return $this;
    }
    /**
     * Renders the index page
     *
     * @return object
     */
    public function render()
    {
        if (true !== self::$showhtml) {
            echo $this->body;
            exit;
        }
        $contentOnly = (int)self::_isContentOnly();
        switch ($contentOnly) {
            case 0:
                // Built here rather than in the constructor because this is
                // the only consumer: $this->menu / $this->menuHook are read
                // exclusively by other/index.php, the page shell, and nothing
                // else reads them.
                //
                // The constructor runs on EVERY request, but management's
                // index.php short-circuits AJAX with
                // `if (FOGCore::$ajax) { $FOGPageManager->render(); exit; }`
                // -- so a JSON/AJAX endpoint built the whole main menu,
                // firing MAIN_MENU_DATA and DELETE_MENU_DATA across 15
                // listeners, and then exited without ever emitting it. The
                // contentOnly and !$showhtml paths above discard it equally.
                //
                // The AJAX sidebar refresh does not regress: it calls
                // buildMainMenuItems() directly (PluginManagement::sidebarAjax)
                // rather than relying on the constructor having run it.
                FOGPage::buildMainMenuItems(
                    $this->menu,
                    $this->menuHook,
                    $this->menuResources
                );
                // BASEPATH-anchored, not relative. A bare
                // '../management/other/index.php' resolved only because
                // include_path was built from the dirnames of the class
                // files (commons/init.php), and lib/fog/.. happened to land
                // on packages/web. After the PSR-4 move no include_path
                // entry makes '..' land there, and PHP's remaining fallback
                // is the CALLING script's directory -- which happens to work
                // from management/index.php and api/index.php and is luck,
                // not design. This is what it always meant.
                include BASEPATH . 'management' . DS . 'other' . DS . 'index.php';
                break;
            case 1:
                $userValid = (int)self::$FOGUser->isValid();
                switch ($userValid) {
                    case 0:
                        echo '<noscript>';
                        echo '<p>';
                        echo _('The current user is invalid.');
                        echo '</p>';
                        echo '</noscript>';
                        echo '<script src="js/fog/redirect.js?ver=' . self::assetVersion('js/fog/redirect.js') . '"></script>';
                        break;
                    case 1:
                        // #3157: the brand text names the product; empty drops it.
                        $brand = WebLogo::brandTitle(WebLogo::brandText());
                        header(
                            'X-FOG-PageTitle: '
                            . rawurlencode(
                                $this->pageTitle
                                . WebLogo::titleSuffix($brand)
                            )
                        );
                        header(
                            'X-FOG-Memory-Usage: '
                            . self::formatByteSize(
                                memory_get_usage(true)
                            )
                        );
                        header(
                            'X-FOG-Memory-Peak: '
                            . self::formatByteSize(
                                memory_get_peak_usage()
                            )
                        );
                        // Each path carries its own ?ver= (see
                        // assetVersion()), the same string the full-page
                        // template put on the tag, so the client's delta
                        // between what is loaded and what this page needs
                        // compares like with like. The client appends
                        // X-FOG-BCacheVer only to a path that has no
                        // version of its own; that header stays for a
                        // fog.common.js older than this server.
                        header(
                            'X-FOG-Stylesheets: '
                            . json_encode(
                                self::_versionedAssets($this->stylesheets)
                            )
                        );
                        header(
                            'X-FOG-JavaScripts: '
                            . json_encode(
                                self::_versionedAssets($this->javascripts)
                            )
                        );
                        header(
                            'X-FOG-Common-JavaScripts: '
                            . json_encode(
                                self::_versionedAssets(self::$commonJavascripts)
                            )
                        );
                        header(
                            'X-FOG-Once-JavaScripts: '
                            . json_encode(
                                self::_versionedAssets(self::$onceJavascripts)
                            )
                        );
                        header(
                            'X-FOG-BCacheVer: ' . FOG_BCACHE_VER
                        );
                        echo '<div class="app-content-header">';
                        echo '<div class="container-fluid">';
                        echo '<h1 id="sectionTitle">';
                        echo \Initiator::e($this->sectionTitle);
                        echo '<small id="pageTitle">';
                        echo \Initiator::e($this->pageTitle);
                        echo '</small>';
                        echo '</h1>';
                        echo '</div>';
                        echo '</div>';
                        echo '<div class="app-content">';
                        echo '<div class="container-fluid">';
                        echo $this->body;
                        echo '</div>';
                        echo '</div>';
                        break;
                }
                break;
        }
        foreach (array_keys(get_defined_vars()) as $var) {
            unset($$var);
        }
        return $this;
    }
    /**
     * Determines whether or not the current request is only for content.
     *
     * @return bool
     */
    private static function _isContentOnly()
    {
        self::$FOGUser->isLoggedIn();
        return (bool)filter_input(INPUT_GET, 'contentOnly');
    }
}
