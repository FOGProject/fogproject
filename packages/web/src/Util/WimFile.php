<?php
/**
 * Reads the list of Windows editions from a WIM file (#3574).
 *
 * PHP version 7.4+
 *
 * @category WimFile
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Router\HTTPResponseCodes;

/**
 * A parser for the header and the XML data of a WIM file.
 *
 * It reads the 208-byte header and the XML resource, and no file data. It
 * uses no XML extension: a FOG server does not need one, and the file can
 * come from anywhere, so nothing here may expand an entity.
 *
 * @category WimFile
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class WimFile
{
    /**
     * The bytes of the header.
     *
     * @var int
     */
    const HEADER_BYTES = 208;
    /**
     * The most bytes of XML data that are read.
     *
     * @var int
     */
    const XML_MAX_BYTES = 8388608;
    /**
     * The most images that are read. Each one is an array of its own, so a
     * crafted list of small ones could use up the memory of the request.
     *
     * @var int
     */
    const MAX_IMAGES = 1000;
    /**
     * The version of a normal and of a solid file.
     */
    const VERSION_NORMAL = 0x10d00;
    const VERSION_SOLID = 0xe00;
    /**
     * The header flags that make a file unusable here.
     */
    const FLAG_SPLIT = 0x8;
    const FLAG_WRITING = 0x40;
    const FLAG_SOLID = 0x80000;
    /**
     * The flag of a resource that is compressed.
     */
    const RESOURCE_COMPRESSED = 0x4;
    /**
     * The commands that make one normal file, for the refusal texts.
     */
    const EXPORT_ESD = 'dism /Export-Image /SourceImageFile:install.esd /SourceIndex:N /DestinationImageFile:image.wim /Compress:max /CheckIntegrity';
    const EXPORT_SPLIT = 'dism /Export-Image /SourceImageFile:install.swm /SWMFile:install*.swm /SourceIndex:N /DestinationImageFile:image.wim /Compress:max /CheckIntegrity';
    /**
     * The names in `architectures` of the ARCH numbers that Windows uses.
     */
    const ARCHITECTURES = ['0' => 'i386', '9' => 'x86_64', '12' => 'arm64'];

    /**
     * Reads the editions of a WIM file.
     *
     * An index that FOG cannot deploy stays in the list, with the reason in
     * `refusal`. The rest of the file stays usable.
     *
     * @param callable $read fn(int $offset, int $length): string gives
     *                       exactly that many bytes, or throws.
     * @param int      $size The bytes of the file.
     *
     * @throws \Exception 409 when the file cannot be used
     *
     * @return array[] rows of index, name, edition, arch, appliedBytes and
     *                 refusal, in the order of the index
     */
    public static function parse(callable $read, int $size): array
    {
        if ($size < self::HEADER_BYTES) {
            throw self::_refuse(_('image.wim is not a WIM file.'));
        }
        $header = (string)$read(0, self::HEADER_BYTES);
        $field = unpack('Vversion/Vflags', $header, 0x0c)
            + unpack('vpart/vparts/Vimages', $header, 0x28)
            // 7 bytes of size and 1 of flags, then the offset.
            + unpack('Psize/Poffset', $header, 0x48);
        $solid = self::VERSION_SOLID === $field['version'];
        if ("MSWIM\0\0\0" !== substr($header, 0, 8)
            || (!$solid && self::VERSION_NORMAL !== $field['version'])
        ) {
            throw self::_refuse(_('image.wim is not a WIM file.'));
        }
        if ($solid || $field['flags'] & self::FLAG_SOLID) {
            throw self::_refuse(
                sprintf(
                    _('This is an ESD file (solid compression), also when its name ends in .wim. Convert the edition you need on a Windows computer: %s'),
                    self::EXPORT_ESD
                )
            );
        }
        if ($field['flags'] & self::FLAG_SPLIT || $field['part'] > 1 || $field['parts'] > 1) {
            throw self::_refuse(
                sprintf(
                    _('This is one part of a split WIM file (.swm). Export it to one file on a Windows computer: %s'),
                    self::EXPORT_SPLIT
                )
            );
        }
        $xmlFlags = ord($header[0x4f]);
        $xmlBytes = $field['size'] & 0x00ffffffffffffff;
        // PHP reads an offset of 2^63 or more as a negative number. The last
        // test subtracts, because a sum can be over the largest integer.
        if ($field['flags'] & self::FLAG_WRITING
            || $field['offset'] < 0
            || $field['offset'] > $size - $xmlBytes
        ) {
            throw self::_refuse(_('image.wim is not complete. Wait until the copy is done, or copy it again.'));
        }
        if ($xmlFlags & self::RESOURCE_COMPRESSED || $xmlBytes < 2 || $xmlBytes > self::XML_MAX_BYTES) {
            throw self::_noList();
        }
        return self::_editions(
            self::_utf8((string)$read($field['offset'], $xmlBytes)),
            $field['images']
        );
    }
    /**
     * The XML data as UTF-8.
     *
     * @param string $xml The bytes of the file, UTF-16LE with a BOM.
     *
     * @throws \Exception 409 when it is something else, or holds markup that
     *                    a WIM file does not have
     *
     * @return string
     */
    private static function _utf8(string $xml): string
    {
        if ("\xff\xfe" !== substr($xml, 0, 2)
            || 0 !== strlen($xml) % 2
            || !mb_check_encoding($xml, 'UTF-16LE')
        ) {
            throw self::_noList();
        }
        $text = (string)mb_convert_encoding(substr($xml, 2), 'UTF-8', 'UTF-16LE');
        // A DOCTYPE, an ENTITY, a CDATA and a comment all start like this. In
        // correct XML nothing else does, and each can hide an element from
        // the string search below.
        if (false !== strpos($text, '<!')) {
            throw self::_noList();
        }
        return $text;
    }
    /**
     * The editions in the XML data.
     *
     * @param string $xml   The XML data as UTF-8.
     * @param int    $count The image count of the header.
     *
     * @throws \Exception 409 when the indexes are not 1 to $count, each once,
     *                    or there are more than MAX_IMAGES
     *
     * @return array[]
     */
    private static function _editions(string $xml, int $count): array
    {
        $open = '<IMAGE INDEX="';
        $close = '</IMAGE>';
        $editions = [];
        $at = 0;
        while (false !== ($start = strpos($xml, $open, $at))) {
            // The list decides, not the count in the header: both come from
            // the file, and only the list uses memory.
            if (count($editions) >= self::MAX_IMAGES) {
                throw self::_refuse(
                    sprintf(
                        _('image.wim has more than %d images, and FOG reads no more than that. Export the edition you need to a file of its own.'),
                        self::MAX_IMAGES
                    )
                );
            }
            $start += strlen($open);
            $quote = strpos($xml, '">', $start);
            $end = false === $quote ? false : strpos($xml, $close, $quote);
            $index = false === $end ? '' : substr($xml, $start, $quote - $start);
            if (!preg_match('/\A[1-9][0-9]{0,8}\z/', $index) || isset($editions[(int)$index])) {
                throw self::_noList();
            }
            $editions[(int)$index] = self::_edition((int)$index, substr($xml, $quote + 2, $end - $quote - 2));
            $at = $end + strlen($close);
        }
        ksort($editions);
        // Compared as a number first: a damaged header can say 4 billion.
        if (!$editions || count($editions) !== $count || $count !== array_key_last($editions)) {
            throw self::_noList();
        }
        return array_values($editions);
    }
    /**
     * One edition.
     *
     * @param int    $index The index.
     * @param string $image The text between its IMAGE tags.
     *
     * @return array
     */
    private static function _edition(int $index, string $image): array
    {
        $windows = self::_between($image, 'WINDOWS');
        // The rest of the element. WINDOWS has elements of its own.
        $file = null === $windows
            ? $image
            : str_replace('<WINDOWS>' . $windows . '</WINDOWS>', '', $image);
        $edition = self::_value((string)$windows, 'EDITIONID');
        $bytes = self::_value($file, 'TOTALBYTES');
        // 18 digits is what the WinPE script reads as a number.
        $applied = preg_match('/\A[1-9][0-9]{0,17}\z/', $bytes) ? (int)$bytes : 0;
        $usable = null !== $windows
            && $applied > 0
            && 0 !== strcasecmp('WindowsPE', $edition)
            && 0 !== strcasecmp('WindowsPE', self::_value($windows, 'INSTALLATIONTYPE'));
        $name = self::_value($file, 'DISPLAYNAME');
        return [
            'index' => $index,
            'name' => '' === $name ? self::_value($file, 'NAME') : $name,
            'edition' => $edition,
            'arch' => self::ARCHITECTURES[self::_value((string)$windows, 'ARCH')] ?? '',
            'appliedBytes' => $applied,
            'refusal' => $usable
                ? ''
                : sprintf(_('Index %d has no Windows installation that FOG can deploy.'), $index)
        ];
    }
    /**
     * The raw text of the first element with this name.
     *
     * @param string $xml The text to search.
     * @param string $tag The element name.
     *
     * @return string|null null when there is none
     */
    private static function _between(string $xml, string $tag): ?string
    {
        $start = strpos($xml, "<$tag>");
        if (false === $start) {
            return null;
        }
        $start += strlen($tag) + 2;
        $end = strpos($xml, "</$tag>", $start);
        return false === $end ? null : substr($xml, $start, $end - $start);
    }
    /**
     * The value of the first element with this name, its XML entities decoded.
     *
     * @param string $xml The text to search.
     * @param string $tag The element name.
     *
     * @return string '' when there is none, or when it holds elements
     */
    private static function _value(string $xml, string $tag): string
    {
        $value = (string)self::_between($xml, $tag);
        return false === strpos($value, '<')
            ? trim(html_entity_decode($value, ENT_QUOTES | ENT_XML1, 'UTF-8'))
            : '';
    }
    /**
     * The refusal of a file whose list of editions cannot be read.
     *
     * @return \Exception
     */
    private static function _noList(): \Exception
    {
        return self::_refuse(_('FOG cannot read the list of editions in image.wim.'));
    }
    /**
     * A refusal of the file.
     *
     * @param string $text The text.
     *
     * @return \Exception
     */
    private static function _refuse(string $text): \Exception
    {
        return new \Exception($text, HTTPResponseCodes::HTTP_CONFLICT);
    }
}
