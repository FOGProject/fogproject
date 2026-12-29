<?php
/**
 * API Documentation Page
 *
 * PHP version 7.4+
 *
 * Renders this server's own OpenAPI description, with a working try-it
 * console.
 *
 * @category ApiDocumentation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Base\FOGPage;
use FOG\Router\ApiVersion;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\OpenAPI;
use FOG\Router\Route;
use FOG\Router\V2OpenAPI;

/**
 * API Documentation Page
 *
 * Renders documents generated per request from this server's live routing
 * and model metadata (see the OpenAPI class).
 *
 * Rendered here, inside the web UI, rather than published to the docs site,
 * and the reason is try-it. A console on a static docs page has no server to
 * call; served from the FOG server itself it is same-origin against the very
 * install the admin is looking at, and describes the classes THIS server
 * exposes, plugin contributions included. A published page could only ever
 * show one version of one stock install.
 *
 * @category ApiDocumentation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ApiDocumentation extends FOGPage
{
    /**
     * The node that's related to this class
     *
     * @var string
     */
    public $node = 'apidocs';
    /**
     * Initializes the page
     *
     * @param string $name the name to initialize with
     *
     * @return void
     */
    public function __construct($name = '')
    {
        $this->name = _('API Documentation');
        parent::__construct($this->name);
    }
    /**
     * Displays the API reference.
     *
     * @return void
     */
    public function index(...$args)
    {
        /**
         * The Swagger UI bundle and its stylesheets are registered against
         * the apidocs node in Page, alongside every other page's assets.
         * They were queued from here originally, through
         * getClass('Page')->addJavascript(), which silently did nothing:
         * getClass() news up a fresh Page every call, so the assets landed on
         * a throwaway object and were never emitted.
         */
        if (!self::getSetting('FOG_API_ENABLED')) {
            /**
             * The whole API tree redirects away when it is disabled, so the
             * spec URL is unreachable too and the console would render an
             * empty document with no explanation. Say why, and say where to
             * fix it, rather than letting it look broken.
             */
            echo '<div class="row"><div class="col-md-12">';
            echo '<div class="card card-warning card-outline">';
            echo '<div class="card-header"><h4 class="card-title">';
            echo _('The API is disabled');
            echo '</h4></div><div class="card-body">';
            echo '<p>';
            echo _(
                'This page documents the FOG REST API, which is currently '
                . 'switched off. Enable it under FOG Configuration > FOG '
                . 'Settings > API System, then return here.'
            );
            echo '</p>';
            echo '</div></div></div></div>';
            return;
        }

        $root = self::_atWebroot(
            static function () {
                return sprintf('%s://%s%s', self::$httpproto, self::$httphost, Route::webrootbase());
            }
        );
        $v1Base = $root . Route::API_V1_SEGMENT;
        $v1Url = $v1Base . '/system/openapi';
        $v2Url = $root . ApiVersion::V2_SEGMENT . '/openapi';
        // Swagger UI opens the first one.
        $definitions = [
            [
                'name' => _('API v2 (newest)'),
                'url' => $root . 'management/index.php?node=apidocs&sub=getV2Document'
            ],
            ['name' => _('API v1'), 'url' => $v1Base . Route::OPENAPI_UI_PATH],
            ['name' => _('Old addresses without a version (deprecated)'), 'url' => $root . 'system/openapi'],
        ];

        echo '<div class="row"><div class="col-md-12">';
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header"><h4 class="card-title">';
        echo _('REST API reference');
        echo '</h4></div>';
        echo '<div class="card-body">';
        echo '<p class="mb-1">';
        printf(
            // translators: %s is the name of a button.
            _('Choose a version, then click %s and enter a token before you try a call.'),
            '<strong>Authorize</strong>'
        );
        echo '</p>';
        echo '<p class="mb-0">';
        printf(
            _(
                // translators: %1$s is the start of a token, %2$s the name of a tab.
                'Version 2 takes an API token that starts with %1$s. Make one on the %2$s tab '
                . 'of your user account. It is shown one time.'
            ),
            '<code>fog_</code>',
            '<strong>' . _('API') . '</strong>'
        );
        echo '</p>';
        if ('https' !== self::$httpproto && '1' !== (string)self::getSetting('FOG_API_ALLOW_HTTP')) {
            echo '<p class="mt-1 mb-0">';
            echo _(
                'Version 1 and version 2 take API tokens over HTTPS only on this server. '
                . 'Open this page over HTTPS to try a call.'
            );
            echo '</p>';
        }
        echo '</div></div></div></div>';

        // fog.apidocs.list.js draws these. The Markdown is what it renders.
        $texts = [
            'label' => _('API version'),
            'about' => _('About this API'),
            'tokens' => sprintf(
                _(
                    // translators: %s is the name of a tab.
                    'Version 1 also takes your older personal token, which is on the %s tab of your '
                    . 'user account, and the server-wide token. The server-wide token is in FOG '
                    . 'Configuration > FOG Settings > API System.'
                ),
                '**' . _('API') . '**'
            ),
            'documents' => _(
                'This page shows a short form of each document. The full documents, with the webhook '
                . 'definitions, are here:'
            ),
            // translators: %s is an OpenAPI version.
            'v1' => sprintf(_('Version 1, OpenAPI %s:'), OpenAPI::OAS_VERSION_V1),
            // translators: %s is an OpenAPI version.
            'v2' => sprintf(_('Version 2, OpenAPI %s:'), OpenAPI::OAS_VERSION_V1),
            'needsToken' => _('It needs an API token.'),
            'copy' => _('Copy'),
            'copied' => _('Copied.'),
            'copyFailed' => _('Could not copy. Select and copy the value manually.'),
        ];
        echo '<div class="row"><div class="col-md-12">';
        printf(
            '<div id="apidocs-container" data-definitions="%s" data-v1-url="%s" data-v2-url="%s" data-texts="%s" '
            . 'data-token-note="%s"></div>',
            \Initiator::e(json_encode($definitions, JSON_INVALID_UTF8_SUBSTITUTE)),
            \Initiator::e($v1Url),
            \Initiator::e($v2Url),
            \Initiator::e(json_encode($texts, JSON_INVALID_UTF8_SUBSTITUTE)),
            \Initiator::e(
                _('Your token is hidden here. The copy button copies the command with your token in it.')
            )
        );
        echo '</div></div>';
    }
    /**
     * Sends the version 2 document in its display form, for this page only.
     *
     * /api/v2/openapi takes a Bearer token and drops the session, so the page
     * cannot read that one.
     *
     * @return void
     */
    public function getV2Document()
    {
        header('Content-type: application/json');
        if (!self::getSetting('FOG_API_ENABLED')) {
            self::jsonSend(
                HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE,
                json_encode(['error' => _('The API is turned off on this server.')])
            );
        }
        $document = self::_atWebroot(
            static function () {
                $classes = Route::$validClasses;
                try {
                    self::$HookManager->processEvent(
                        'API_VALID_CLASSES',
                        ['validClasses' => &Route::$validClasses]
                    );

                    return V2OpenAPI::document(true);
                } finally {
                    Route::$validClasses = $classes;
                }
            }
        );
        self::jsonSend(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
        );
    }
    /**
     * Runs a callback with the web root that the API answers on.
     *
     * An API request sets it in RouteAuth::_openRequest(). A page does not run
     * that, so Route holds its default, /fog/.
     *
     * @param callable $work What to run.
     *
     * @return mixed What it returns.
     */
    private static function _atWebroot(callable $work)
    {
        $before = Route::$_webrootbase;
        $path = trim((string)self::getSetting('FOG_WEB_ROOT'), '/');
        Route::$_webrootbase = '/' . ('' === $path ? '' : $path . '/');
        try {
            return $work();
        } finally {
            Route::$_webrootbase = $before;
        }
    }
}
