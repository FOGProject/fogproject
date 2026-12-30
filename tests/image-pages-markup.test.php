<?php
/**
 * Small faults in the markup of the admin pages (#4385).
 *
 * THE RISK. A close button on a card of the image Information tab removed the
 * card until the next page load. The add and the edit form of an image printed
 * the path of the storage node as HTML. The heading "API?" of the user list
 * was cut by a fixed width.
 *
 * The Information tab is drawn by its own method. The rest is read from the
 * source, without its comments where the check is about code.
 *
 * Usage: php tests/image-pages-markup.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Architecture;
use FOG\Items\Image;
use FOG\Pages\ImageManagement;

require __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('image-pages-markup');
FogTestHarness::fakeDb();
$t = new FogChecks();

$pages = dirname(__DIR__) . '/packages/web/src/Pages';

/**
 * A source file without its comments.
 *
 * @param string $file the path
 *
 * @return string
 */
function ipmCode(string $file): string
{
    $code = '';
    foreach (token_get_all((string)file_get_contents($file)) as $token) {
        if (!is_array($token)) {
            $code .= $token;
        } elseif (!in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            $code .= $token[1];
        }
    }
    return $code;
}

// --------------------------------------------------- the Information tab

FogTestHarness::setStatic('FOGPage', 'FOGCollapseBox', '[collapse]');
FogTestHarness::setStatic('FOGPage', 'FOGCloseBox', '[close]');
$page = (new \ReflectionClass(ImageManagement::class))
    ->newInstanceWithoutConstructor();
$obj = new \ReflectionProperty(ImageManagement::class, 'obj');
if (PHP_VERSION_ID < 80100) {
    $obj->setAccessible(true);
}
$obj->setValue($page, (new Image())->set('arch', new Architecture()));
ob_start();
$page->imageInformation();
$html = (string)ob_get_clean();
$cards = substr_count($html, 'class="card card-primary card-outline"');
$t->check('the Information tab draws its cards', $cards > 0);
$t->check(
    'each card keeps its collapse button',
    $cards === substr_count($html, '[collapse]')
);
$t->check('no card has a close button', false === strpos($html, '[close]'));

$image = ipmCode($pages . '/ImageManagement.php');
$t->check(
    'the image pages print no close button',
    false === strpos($image, '$FOGCloseBox')
);

// ------------------------------------------------- the path of the node

$t->check(
    'the add and the edit form print the folder of the node',
    2 === substr_count($image, 'self::_pathPrefix(')
);
$t->check(
    'the folder is escaped, and there is none without a node',
    false !== strpos(
        FogTestHarness::callStatic(\FOG\Pages\ImageManagement::class, '_pathPrefix', ['/a<b>/']),
        '/a&lt;b&gt;/<'
    )
    && '' === FogTestHarness::callStatic(\FOG\Pages\ImageManagement::class, '_pathPrefix', [''])
);

// ------------------------------------- the printer comment, the user list

$t->check(
    'the printer page does not say that pluck() reindexes',
    false === strpos(
        (string)file_get_contents($pages . '/PrinterManagement.php'),
        'pluck() reindexes'
    )
);
$t->check(
    'the user list has no fixed column width',
    false === strpos(ipmCode($pages . '/UserManagement.php'), "'width' => 22")
);

$t->finish();
