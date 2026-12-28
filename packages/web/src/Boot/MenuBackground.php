<?php
/**
 * The background picture and the colors of the network boot menu (#4175).
 *
 * PHP version 7.4+
 *
 * @category MenuBackground
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Boot;

use FOG\Base\FOGBase;
use FOG\Base\FOGPage;

/**
 * The menu in the server color, and the line that names the server.
 *
 * IpxeBootMenu writes the iPXE lines, and service/ipxe/background.php sends
 * the picture. Both make this object from the same settings, so they agree on
 * what the picture shows. With both settings off, the menu is the stock one.
 *
 * @category MenuBackground
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class MenuBackground
{
    /**
     * The settings the constructor takes, in this order.
     *
     * @var string[]
     */
    const SETTINGS = [
        'FOG_IPXE_BG_FILE',
        'FOG_IPXE_USE_SERVER_COLOR',
        'FOG_SERVER_COLOR',
        'FOG_IPXE_SHOW_SERVER',
        'FOG_SERVER_LABEL',
    ];
    /**
     * The pictures FOG ships: the SHA-256 of the content, and the color of a
     * text on it. The installer keeps a picture that an admin put in place of
     * one of these, so a name alone does not make it stock. Any other content
     * is a picture of the admin, and it is never changed.
     *
     * Each file has not changed since 1.3.0. When one changes, keep its old
     * hash too.
     *
     * @var array
     */
    const STOCK = [
        'bg.png' => [
            '3cc1a91e36e94ef9ecee60a09d15db065de385577f154cd1794ac9cd857e0f42' => '00567a',
        ],
        'bgdark.png' => [
            '6075e0a11d054b3ce1db3a9a72be9ed336b03bb36f41a6d02d00d4f3d971a143' => 'ffffff',
        ],
    ];
    /**
     * The lowest contrast ratio (WCAG) a color may have to be used for text.
     *
     * @var float
     */
    const MIN_CONTRAST = 3.0;
    /**
     * iPXE draws bold text on a picture as (color OR 0x555555). The menu
     * title and the selected entry are bold.
     *
     * @var int
     */
    const BOLD = 0x555555;
    /**
     * The characters the font has a glyph for: ASCII and Latin-1.
     *
     * @var string
     */
    const DRAWABLE = '/\A[\x{20}-\x{7E}\x{A1}-\x{AC}\x{AE}-\x{FF}]+\z/u';
    /**
     * The place of the server line: right of the logo, under the last row
     * that iPXE draws a menu entry on. The size is in points.
     *
     * @var int[]
     */
    const LINE = ['left' => 530, 'right' => 790, 'bottom' => 592, 'height' => 20, 'size' => 12];
    /**
     * The file name of the picture setting.
     *
     * @var string
     */
    private $_file;
    /**
     * The color of a text on the stock picture. Empty for an own picture.
     *
     * @var string
     */
    private $_stockText = '';
    /**
     * The menu colors, or null when the server color is not used.
     *
     * @var array|null
     */
    private $_colors;
    /**
     * The parts of the server line: label, host and ip. Empty when it is off.
     *
     * @var string[]
     */
    private $_server = [];
    /**
     * The picture holds the server line.
     *
     * @var bool
     */
    private $_drawn = false;
    /**
     * Decides what the menu shows.
     *
     * @param array $settings the values of SETTINGS, in that order
     */
    public function __construct(array $settings)
    {
        list($file, $useColor, $color, $showServer, $label) = $settings;
        $this->_file = (string)$file;
        $color = '1' === (string)$useColor ? (string)$color : '';
        $server = '1' === (string)$showServer;
        if ('' === $color && !$server) {
            return;
        }
        $identity = FOGPage::serverIdentity((string)$label, $color);
        if (isset(self::STOCK[$this->_file])) {
            $hash = (string)@hash_file('sha256', self::_dir() . $this->_file);
            $this->_stockText = self::STOCK[$this->_file][$hash] ?? '';
        }
        $stock = '' !== $this->_stockText && function_exists('imagecreatefrompng');
        if ($stock && '' !== $identity['color'] && is_readable(self::_dir() . 'bglogo.png')) {
            $this->_colors = self::_pick($identity);
        }
        if ($server) {
            $this->_server = [$identity['label'], $identity['host'], $identity['ip']];
            $this->_drawn = $stock
                && function_exists('imagettftext')
                && is_readable(self::_font())
                && 1 === preg_match(self::DRAWABLE, implode('', $this->_server));
        }
    }
    /**
     * The object for the settings of this server.
     *
     * @return self
     */
    public static function current(): self
    {
        return new self(FOGBase::getSetting(self::SETTINGS));
    }
    /**
     * The name that the menu loads from service/ipxe.
     *
     * @return string
     */
    public function file(): string
    {
        return null !== $this->_colors || $this->_drawn ? 'background.php' : $this->_file;
    }
    /**
     * The colors of the menu, or null when the server color is not used.
     *
     * @return array|null back, text, selected and alert as 6 hex digits, and
     *                    boldTitle: a bold title is readable
     */
    public function colors(): ?array
    {
        return $this->_colors;
    }
    /**
     * The lines that open a menu with a title.
     *
     * iPXE draws the title bold. When that cannot be read on the server color,
     * the title is the first line of the menu, which is not bold.
     *
     * @param string $title the title, safe for iPXE, or '' for none
     *
     * @return string[]
     */
    public function titleLines(string $title): array
    {
        if ('' === $title) {
            return ['menu'];
        }
        return null === $this->_colors || $this->_colors['boldTitle']
            ? ["menu $title"]
            : ['menu', "item --gap -- $title"];
    }
    /**
     * The server line as an item of the menu, or '' when it is off.
     *
     * iPXE has a glyph for ASCII only, and draws a box for any other letter.
     * A label with such a letter is left out. The host still names the server.
     *
     * @return string
     */
    public function serverText(): string
    {
        if (!$this->_server) {
            return '';
        }
        list($label, $host, $ip) = $this->_server;
        return self::_join(preg_match('/[^\x00-\x7F]/', $label) ? '' : $label, $host, $ip);
    }
    /**
     * Does the picture hold the server line?
     *
     * @return bool
     */
    public function isDrawn(): bool
    {
        return $this->_drawn;
    }
    /**
     * The iPXE lines that set every color pair of the menu and its forms.
     *
     * The pairs of iPXE: 0 plain text (echo), 1 menu and form text, 2 the
     * selected entry, 3 separators (the host line), 4 edit fields, 5 errors,
     * 6 and 7 the settings screen and the PXE menu of iPXE. A pair with no
     * --background shows the picture.
     *
     * @param bool $registered the host is registered
     *
     * @return string[] empty when the server color is not used
     */
    public function colorLines(bool $registered): array
    {
        if (null === $this->_colors) {
            return [];
        }
        $host = $this->_colors[$registered ? 'text' : 'alert'];
        return [
            "colour --rgb 0x$host 0 ||",
            "colour --rgb 0x{$this->_colors['text']} 1 ||",
            "colour --rgb 0x{$this->_colors['back']} 2 ||",
            "colour --rgb 0x{$this->_colors['selected']} 3 ||",
            'cpair --foreground 1 0 ||',
            'cpair --foreground 1 1 ||',
            'cpair --foreground 3 --background 1 2 ||',
            'cpair --foreground 0 3 ||',
            'cpair --foreground 1 4 ||',
            'cpair --foreground 2 --background 1 5 ||',
            'cpair --foreground 1 6 ||',
            'cpair --foreground 2 --background 1 7 ||',
        ];
    }
    /**
     * The picture as PNG bytes. When FOG does not draw it, the stock one.
     *
     * @return string
     */
    public function picture(): string
    {
        $stock = isset(self::STOCK[$this->_file]) ? $this->_file : 'bg.png';
        $image = false;
        if (null !== $this->_colors) {
            $image = $this->_logo();
        } elseif ($this->_drawn) {
            $image = @imagecreatefrompng(self::_dir() . $stock);
        }
        if (false !== $image) {
            if ($this->_drawn) {
                $this->_drawServer($image);
            }
            ob_start();
            // Level 1 is fast. iPXE loads the picture from the local network.
            $done = imagepng($image, null, 1);
            $png = (string)ob_get_clean();
            if ($done && '' !== $png) {
                return $png;
            }
        }
        return (string)file_get_contents(self::_dir() . $stock);
    }
    /**
     * The logo on the server color.
     *
     * bglogo.png is the logo of bg.png as white with 32 levels of alpha, one
     * palette entry each. Only the palette is mixed with the server color, so
     * no pixel is drawn.
     *
     * @return mixed an image of GD, or false
     */
    private function _logo()
    {
        $image = @imagecreatefrompng(self::_dir() . 'bglogo.png');
        if (false === $image) {
            return false;
        }
        $back = sscanf($this->_colors['back'], '%2x%2x%2x');
        $text = sscanf($this->_colors['text'], '%2x%2x%2x');
        for ($i = 0, $n = imagecolorstotal($image); $i < $n; $i++) {
            $part = 1 - imagecolorsforindex($image, $i)['alpha'] / 127;
            $mix = [];
            foreach ($back as $c => $from) {
                $mix[] = (int)round($from + ($text[$c] - $from) * $part);
            }
            imagecolorset($image, $i, $mix[0], $mix[1], $mix[2], 0);
        }
        imagesavealpha($image, false);
        return $image;
    }
    /**
     * Writes the server line on the picture, at the right side.
     *
     * One line when it fits, else the label above the host and the address.
     * A part that is still too wide is cut with an ellipsis. The address of
     * the server stays as long as it can.
     *
     * @param mixed $image the picture, an image of GD
     *
     * @return void
     */
    private function _drawServer($image): void
    {
        list($label, $host, $ip) = $this->_server;
        $lines = [self::_join($label, $host, $ip)];
        if (!self::_fits($lines[0])) {
            $lines = [self::_shorten($host, '' === $ip ? '' : " ($ip)")];
            if ('' !== $label) {
                array_unshift($lines, self::_shorten($label));
            }
        }
        $hex = null === $this->_colors ? $this->_stockText : $this->_colors['text'];
        $color = imagecolorallocate($image, ...sscanf($hex, '%2x%2x%2x'));
        $y = self::LINE['bottom'];
        foreach (array_reverse($lines) as $line) {
            $x = self::LINE['right'] - self::_width($line);
            imagettftext($image, self::LINE['size'], 0, $x, $y, $color, self::_font(), $line);
            $y -= self::LINE['height'];
        }
    }
    /**
     * The parts of the server line as one text.
     *
     * @param string $label the label, or ''
     * @param string $host  the host name
     * @param string $ip    the address, or ''
     *
     * @return string
     */
    private static function _join(string $label, string $host, string $ip): string
    {
        return ('' === $label ? '' : "$label - ") . FOGPage::serverAddress($host, $ip);
    }
    /**
     * Cuts a text until it fits with its end.
     *
     * @param string $text the text to cut
     * @param string $end  the end to keep. It is cut too when it is too wide.
     *
     * @return string
     */
    private static function _shorten(string $text, string $end = ''): string
    {
        if (self::_fits($text . $end)) {
            return $text . $end;
        }
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        while ($chars) {
            array_pop($chars);
            $short = implode('', $chars) . '…' . $end;
            if (self::_fits($short)) {
                return $short;
            }
        }
        return '' === $end ? '…' : self::_shorten(trim($end));
    }
    /**
     * Does a text fit beside the logo?
     *
     * @param string $text the text
     *
     * @return bool
     */
    private static function _fits(string $text): bool
    {
        return self::_width($text) <= self::LINE['right'] - self::LINE['left'];
    }
    /**
     * The width of a text in pixels.
     *
     * @param string $text the text
     *
     * @return int
     */
    private static function _width(string $text): int
    {
        $box = imagettfbbox(self::LINE['size'], 0, self::_font(), $text);
        return $box ? $box[2] - $box[0] : 0;
    }
    /**
     * The menu colors for the server color.
     *
     * @param array $identity FOGPage::serverIdentity()'s answer
     *
     * @return array
     */
    private static function _pick(array $identity): array
    {
        $back = substr($identity['color'], 1);
        $text = '#000' === $identity['textColor'] ? '000000' : 'ffffff';
        return [
            'back' => $back,
            'text' => $text,
            // The server color on the text color. Bold can wash it out, a
            // green on white for example: then black, which bold makes gray.
            'selected' => self::_readable(self::_bold($back), $text)
                ? $back
                : '000000',
            'alert' => self::_readable('ff0000', $back) ? 'ff0000' : $text,
            'boldTitle' => self::_readable(self::_bold($text), $back),
        ];
    }
    /**
     * The folder of the boot menu files, with a slash at the end.
     *
     * @return string
     */
    private static function _dir(): string
    {
        return dirname(__DIR__, 2) . '/service/ipxe/';
    }
    /**
     * The font of the server line.
     *
     * @return string
     */
    private static function _font(): string
    {
        return dirname(__DIR__, 2) . '/management/fonts/source-sans-pro-v11-latin-regular.ttf';
    }
    /**
     * The color iPXE draws for bold text.
     *
     * @param string $hex 6 hex digits
     *
     * @return string
     */
    private static function _bold(string $hex): string
    {
        return sprintf('%06x', hexdec($hex) | self::BOLD);
    }
    /**
     * Can text in one color be read on the other?
     *
     * @param string $one 6 hex digits
     * @param string $two 6 hex digits
     *
     * @return bool
     */
    private static function _readable(string $one, string $two): bool
    {
        $a = FOGPage::luminance($one) + 0.05;
        $b = FOGPage::luminance($two) + 0.05;
        return max($a, $b) / min($a, $b) >= self::MIN_CONTRAST;
    }
}
