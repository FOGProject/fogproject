<?php
/**
 * Builds small WIM files for the tests of the WIM import (#3574).
 *
 * Only what FOG reads is there: the 208-byte header and the XML data.
 *
 * PHP version 7.4+
 */

/**
 * The XML of one image.
 *
 * @param int    $index   The index.
 * @param string $name    The name, as XML text.
 * @param string $edition The EDITIONID.
 * @param array  $o       `arch` (9), `bytes` (1000), `type` (Client),
 *                        `windows` (false: no WINDOWS element), `display`.
 *
 * @return string
 */
function wimImage($index, $name, $edition = 'Professional', array $o = [])
{
    $o += ['arch' => 9, 'bytes' => 1000 * $index, 'type' => 'Client', 'windows' => true];
    return "<IMAGE INDEX=\"$index\"><DIRCOUNT>5</DIRCOUNT><FILECOUNT>9</FILECOUNT>"
        . "<TOTALBYTES>{$o['bytes']}</TOTALBYTES><HARDLINKBYTES>7</HARDLINKBYTES>"
        . (!$o['windows'] ? '' : "<WINDOWS><ARCH>{$o['arch']}</ARCH><PRODUCTNAME>Windows</PRODUCTNAME>"
            . "<EDITIONID>$edition</EDITIONID><INSTALLATIONTYPE>{$o['type']}</INSTALLATIONTYPE>"
            // Two traps: the parser must take these names outside WINDOWS.
            . '<TOTALBYTES>1</TOTALBYTES><NAME>inside</NAME></WINDOWS>')
        . "<NAME>$name</NAME>"
        . (isset($o['display']) ? "<DISPLAYNAME>{$o['display']}</DISPLAYNAME>" : '')
        . '</IMAGE>';
}

/**
 * A WIM file.
 *
 * @param string[] $images The images, from wimImage().
 * @param array    $o      What differs from a good file: `magic`, `version`,
 *                         `flags`, `part`, `parts`, `count`, `xmlflags`,
 *                         `xmlbytes`, `offset`, `xml` (the text), `raw` (the
 *                         bytes of the resource).
 *
 * @return string
 */
function wimFile(array $images, array $o = [])
{
    $xml = $o['xml'] ?? '<WIM><TOTALBYTES>5</TOTALBYTES>' . implode('', $images) . '</WIM>';
    $raw = $o['raw'] ?? "\xff\xfe" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8');
    $data = str_repeat('D', 64);
    $o += [
        'magic' => "MSWIM\0\0\0", 'version' => 0x10d00, 'flags' => 0x82, 'part' => 1, 'parts' => 1,
        'count' => count($images), 'xmlflags' => 2, 'xmlbytes' => strlen($raw), 'offset' => 208 + strlen($data)
    ];
    $header = $o['magic'] . pack('VVV', 208, $o['version'], $o['flags']) . pack('V', 32768) . str_repeat('g', 16)
        . pack('vvV', $o['part'], $o['parts'], $o['count']) . str_repeat("\0", 24)
        . pack('P', $o['xmlbytes'] | $o['xmlflags'] << 56) . pack('P', $o['offset']) . pack('P', strlen($raw));
    return str_pad($header, 208, "\0") . $data . $raw;
}
