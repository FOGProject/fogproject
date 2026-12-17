<?php
/**
 * The license page.
 *
 * PHP version 7.4+
 *
 * @category LicensePage
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Base\FOGPage;

/**
 * The license page.
 *
 * Its own node so it can sit in the sidebar's Resources section instead of
 * under FOG Configuration. MOVING IT DOES NOT MOVE ITS GATE:
 * Authorization::NODE_ALIASES maps `license` onto `settings`, exactly what
 * `about` maps to, so whoever could read it before still can.
 *
 * @category LicensePage
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class LicensePage extends FOGPage
{
    /**
     * The node this page answers for.
     *
     * @var string
     */
    public $node = 'license';
    /**
     * Initializes the license page.
     *
     * @param string $name the name to construct with.
     */
    public function __construct($name = '')
    {
        $this->name = ('' !== trim((string)$name)) ? $name : _('License');
        parent::__construct($this->name);
    }
    /**
     * Display the fog license information
     *
     * Variadic to match FOGPage::index(...$args). It is index() because that
     * is the node's default entry point; the page has no script of its own.
     *
     * @param mixed ...$args unused, present for signature compatibility
     *
     * @return void
     */
    public function index(...$args)
    {
        $this->title = _('GNU General Public License');

        $lang = '';
        switch (self::$locale) {
            case 'de':
                $lang = 'de_DE';
                break;
            case 'en':
                $lang = 'en_US';
                break;
            case 'es':
                $lang = 'es_ES';
                break;
            case 'fr':
                $lang = 'fr_FR';
                break;
            case 'it':
                $lang = 'it_IT';
                break;
                // eu and ja shipped catalogs without a case here, so their
                // license page fell back to English.
            case 'eu':
                $lang = 'eu_ES';
                break;
            case 'ja':
                $lang = 'ja_JP';
                break;
            case 'pl':
                $lang = 'pl_PL';
                break;
            case 'pt':
                $lang = 'pt_BR';
                break;
            case 'zh':
                $lang = 'zh_CN';
                break;
            default:
                $lang = 'en_US';
        }
        $file = BASEPATH . 'management/languages/'
            . $lang
            . '.UTF-8/gpl-3.0.txt';
        $contents = nl2br(
            file_get_contents($file)
        );
        echo $this->_box(
            $this->title,
            $contents,
            ['id' => 'license']
        );
    }
}
