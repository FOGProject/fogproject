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

// The sidebar brand (#3157). The page shell boots Initiator; this test does
// not, so it carries the same escape as Initiator::e() (commons/init.php).
if (!class_exists('Initiator', false)) {
    eval(<<<'PHP'
class Initiator
{
    public static function e($value): string
    {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
    }
}
PHP
    );
}
$logoUrl = '../management/other/fog-web-logo-0123456789abcdef0123456789abcdef.png';
$brand = WebLogo::sidebarBrand($logoUrl, 'FOG Project');
checkLogo(strpos($brand, 'fog-web-logo-sidebar') !== false && strpos($brand, 'brand-text') === false, 'a logo takes the place of the brand text');
checkLogo(WebLogo::sidebarBrand('', 'FOG Project') === '<span class="brand-text fw-light"><b>FOG</b> Project</span>', 'the default brand text keeps the FOG wordmark');
checkLogo(WebLogo::sidebarBrand('', '  ') === '', 'an empty brand text shows nothing');
checkLogo(WebLogo::sidebarBrand('', 'Acme <IT>') === '<span class="brand-text fw-light">Acme &lt;IT&gt;</span>', 'custom brand text is escaped');
// A missing row (the step has not run) means the default; only a stored
// empty value hides the text.
checkLogo(WebLogo::sidebarBrand('', null) === '<span class="brand-text fw-light"><b>FOG</b> Project</span>', 'a missing brand row shows the default wordmark');
checkLogo(WebLogo::brandTitle(null) === 'FOG Project', 'a missing brand row titles the page FOG Project');
checkLogo(WebLogo::brandTitle('') === '', 'a stored empty brand text titles the page with nothing');
checkLogo(WebLogo::brandTitle('Acme IT') === 'Acme IT', 'a custom brand text titles the page');
// The title suffix, used by the page <title> and X-FOG-PageTitle alike.
checkLogo(WebLogo::titleSuffix(WebLogo::brandTitle('Acme IT')) === ' | Acme IT', 'a custom brand text makes the title suffix');
checkLogo(WebLogo::titleSuffix(WebLogo::brandTitle('')) === '', 'an empty brand text drops the title suffix');
checkLogo(WebLogo::titleSuffix(WebLogo::brandTitle(null)) === ' | FOG Project', 'a missing brand row keeps the FOG Project suffix');
$page = (string)file_get_contents(__DIR__ . '/../packages/web/src/Base/Page.php');
checkLogo(strpos($page, 'WebLogo::titleSuffix(') !== false && strpos($page, "WebLogo::brandTitle(WebLogo::brandText())") !== false, 'X-FOG-PageTitle uses the same brand title and suffix');
$shellCode = (string)file_get_contents(__DIR__ . '/../packages/web/management/other/index.php');
checkLogo(preg_match('/\$brandTitle = \$isLoggedIn \? WebLogo::brandTitle\(WebLogo::brandText\(\)\) : _\(\'FOG Project\'\);/', $shellCode) === 1
    && strpos($shellCode, 'WebLogo::titleSuffix($brandTitle)') !== false, 'the sign-in page title does not use the admin-set brand text');
$step = require __DIR__ . '/../packages/web/commons/schema-named/gh3157-web-brand-text.php';
$sql = implode("\n", $step['run']());
checkLogo($step['requires'] === ['gh3157-web-logo'] && strpos($sql, "'FOG_WEB_BRAND_TEXT'") !== false
    && strpos($sql, "'FOG Project', 'Rebranding'") !== false, 'the brand text step seeds FOG Project after the logo step');
$shell = (string)file_get_contents(__DIR__ . '/../packages/web/management/other/index.php');
checkLogo(strpos($shell, 'WebLogo::sidebarBrand(') !== false && strpos($shell, '<b>FOG</b>') === false, 'the sidebar renders the brand through WebLogo::sidebarBrand()');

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
