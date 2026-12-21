<?php

use FOG\Util\WebLogo;

require_once __DIR__ . '/../packages/web/vendor/autoload.php';

$encode = new \ReflectionMethod(WebLogo::class, '_encodeUpload');
$encode->setAccessible(true);
function checkLogo(bool $ok, string $message): void
{
    if (!$ok) {
        fwrite(STDERR, 'FAIL  ' . $message . PHP_EOL);
        exit(1);
    }
    echo 'ok    ' . $message . PHP_EOL;
}

function checkLogoRejected(\ReflectionMethod $encode, string $name, string $source, string $message): void
{
    try {
        $encode->invoke(null, $name, $source);
    } catch (\InvalidArgumentException $exception) {
        checkLogo(true, $message);
        return;
    }
    checkLogo(false, $message);
}

checkLogoRejected($encode, 'mark.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>', 'SVG is refused');
checkLogoRejected($encode, 'mark.png', 'plain text', 'a PNG suffix does not make an image');
checkLogoRejected($encode, 'mark.png', str_repeat('x', 2 * 1024 * 1024 + 1), 'file size is bounded');
checkLogoRejected($encode, 'mark.png', '', 'empty files are refused');

if (!extension_loaded('gd')) {
    echo "skip  GD raster round trips require the PHP GD extension\n";
    exit(0);
}

$image = imagecreatetruecolor(640, 160);
if ($image === false) {
    throw new \RuntimeException('Could not create the logo fixture');
}
imagealphablending($image, false);
imagesavealpha($image, true);
imagefill($image, 0, 0, (int)imagecolorallocatealpha($image, 30, 50, 80, 127));
ob_start();
imagepng($image);
$png = (string)ob_get_clean();
ob_start();
imagejpeg($image);
$jpeg = (string)ob_get_clean();

[$extension, $raster] = $encode->invoke(null, 'HiDPI mark.PNG', $png);
$decoded = imagecreatefromstring($raster);
$pixel = $decoded === false ? false : imagecolorat($decoded, 0, 0);
checkLogo($extension === 'png' && $decoded !== false && imagesx($decoded) === 640
    && imagesy($decoded) === 160 && $pixel !== false && (($pixel >> 24) & 127) === 127, 'PNG dimensions and transparency survive');
[$extension, $raster] = $encode->invoke(null, 'Replacement.jpeg', $jpeg);
$type = getimagesizefromstring($raster);
checkLogo($extension === 'jpg' && $type !== false && $type[2] === IMAGETYPE_JPEG, 'JPEG round trip');

[$extension] = $encode->invoke(null, 'Company logo (1), final.png', $png);
checkLogo($extension === 'png', 'an ordinary download name with parentheses and a comma is accepted');
checkLogoRejected($encode, 'mark.jpg', $png, 'file extension must match decoded format');
checkLogoRejected($encode, '../mark.png', $png, 'parent path is refused');
checkLogoRejected($encode, 'folder\\mark.png', $png, 'Windows path is refused');
[, $raster] = $encode->invoke(null, 'mark.png', $png . 'trailing data');
checkLogo(strpos($raster, 'trailing data') === false, 'trailing bytes are accepted and dropped by the re-encode');
[, $raster] = $encode->invoke(null, 'camera.jpg', $jpeg . 'trailing data');
checkLogo(strpos($raster, 'trailing data') === false, 'a JPEG with a camera trailer is accepted and the trailer dropped');
checkLogoRejected($encode, 'mark.jpg', substr($jpeg, 0, 38) . "\xff\xd9", 'truncated JPEG with an end marker is refused');
$damaged = $png;
$data = strpos($damaged, 'IDAT');
if ($data === false) {
    throw new \RuntimeException('Fixture has no PNG data chunk');
}
$damaged[$data + 5] = chr(ord($damaged[$data + 5]) ^ 1);
checkLogoRejected($encode, 'mark.png', $damaged, 'corrupt PNG data is refused');

$large = imagecreatetruecolor(2049, 1);
if ($large === false) {
    throw new \RuntimeException('Could not create the large logo fixture');
}
ob_start();
imagepng($large);
$largePng = (string)ob_get_clean();
checkLogoRejected($encode, 'mark.png', $largePng, 'pixel dimensions are bounded');

exit(0);
