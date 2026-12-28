<?php
/**
 * The network boot menu in the server color, and the line that names the
 * server (#4175).
 *
 *  - Off (the settings, no color, a bad color, an own picture): the script is
 *    byte for byte the one without the feature, and the endpoint has no
 *    picture. bootmenu-ipxe-output.test.php compares that script with its
 *    golden file too.
 *  - On: every color pair of iPXE is set, no color of today is left on the
 *    graphical menu, and each text can be read on its background, with bold
 *    text as iPXE draws it.
 *  - The text console (:alt_console) gets the lines it gets today.
 *  - The picture has the size and the logo of bg.png.
 *  - The server line is in the picture, or it is one item of the menu: with
 *    an own picture, a text console, or a letter the font does not have. A
 *    label cannot become an iPXE command or variable.
 *  - A storage node may read the settings, because it renders the menu.
 *    The paired-server sync carries none of them.
 *
 * Usage: php tests/boot-menu-server-identity.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__);
$web = $root . '/packages/web';
foreach (['FOGBase', 'FOGPageRender', 'FOGPagePost', 'FOGPage'] as $class) {
    require_once "$web/src/Base/$class.php";
}
require_once "$web/src/Boot/MenuBackground.php";
require_once "$web/src/Db/NodeReadSchema.php";
require_once "$web/src/Util/SharedSettings.php";

use FOG\Base\FOGPage;
use FOG\Boot\MenuBackground;

$fails = [];
$count = 0;
$check = static function (string $name, bool $ok) use (&$fails, &$count): void {
    $count++;
    if (!$ok) {
        $fails[] = $name;
    }
};

/**
 * The script of one menu request.
 *
 * @param array $settings the settings that differ from a new install
 * @param bool  $known    the host is registered
 * @param array $more     more scenario fields
 *
 * @return string
 */
$render = static function (array $settings, bool $known = false, array $more = []) use ($root, $web): string {
    $scenario = array_replace_recursive(
        ['request' => ['arch' => 'x86_64', 'platform' => 'efi'], 'settings' => $settings],
        $known ? ['host' => ['id' => 1, 'name' => 'testhost']] : [],
        $more
    );
    return (string)shell_exec(
        implode(' ', array_map('escapeshellarg', [
            PHP_BINARY,
            "$root/tests/lib/bootmenu-render.php",
            (string)json_encode($scenario),
            "$web/src/Boot/IpxeBootMenu.php",
        ]))
    );
};
/**
 * The lines between two lines of a script.
 */
$between = static function (string $script, string $from, string $to): array {
    $lines = explode("\n", $script);
    $start = array_search($from, $lines, true);
    if (false === $start) {
        return [];
    }
    $rest = array_slice($lines, $start + 1);
    $end = array_search($to, $rest, true);
    return false === $end ? $rest : array_slice($rest, 0, $end);
};
$ratio = static function (string $a, string $b): float {
    $a = FOGPage::luminance($a) + 0.05;
    $b = FOGPage::luminance($b) + 0.05;
    return max($a, $b) / min($a, $b);
};
$bold = static function (string $hex): string {
    return sprintf('%06x', hexdec($hex) | 0x555555);
};

$stockColors = static function (string $script): array {
    return array_values((array)preg_grep('/^(colour --|cpair --)/', explode("\n", $script)));
};
$own = ['FOG_IPXE_BG_FILE' => 'mine.png'];
$on = ['FOG_IPXE_USE_SERVER_COLOR' => '1'];
$sub = [
    'request' => ['menuitem' => '50'],
    'menuRows' => [
        ['id' => 50, 'name' => 'fog.menu.x', 'description' => 'My Tools', 'submenu' => 1],
        ['id' => 51, 'name' => 'fog.inner', 'description' => 'Inner item', 'parent' => 50],
    ],
];

// 1. Off.
foreach ([false, true] as $known) {
    $stock = $render([], $known);
    $check('the stock menu renders', false !== strpos($stock, '/ipxe/bg.png --left 100'));
    $offs = [
        'the settings are off' => ['FOG_SERVER_COLOR' => '#cc0000', 'FOG_SERVER_LABEL' => 'Test'],
        'the rows are missing' => [
            'FOG_IPXE_USE_SERVER_COLOR' => null, 'FOG_IPXE_SHOW_SERVER' => null, 'FOG_SERVER_COLOR' => '#cc0000',
        ],
        'no color' => $on,
        'a bad color' => $on + ['FOG_SERVER_COLOR' => 'red ||'],
    ];
    foreach ($offs as $name => $settings) {
        $check("$name: the script is unchanged", $stock === $render($settings, $known));
    }
    $check(
        'an own picture: the script is unchanged',
        $render($own, $known) === $render($own + $on + ['FOG_SERVER_COLOR' => '#cc0000'], $known)
    );
}
$stockSub = $render([], false, $sub);
$check('the stock submenu has its title', false !== strpos($stockSub, "\nmenu My Tools\n"));

// 2. On, for a dark, a red, a green, a middle, a light and both end colors.
foreach (['001f3f', 'cc0000', '008000', '808080', 'ffe680', '000000', 'ffffff', '777777'] as $color) {
    foreach (['bg.png', 'bgdark.png'] as $bgfile) {
        $settings = $on + ['FOG_SERVER_COLOR' => "#$color", 'FOG_IPXE_BG_FILE' => $bgfile];
        foreach ([false, true] as $known) {
            $what = "$color $bgfile " . ($known ? 'registered' : 'not registered');
            $script = $render($settings, $known);
            $check("$what: loads the picture", false !== strpos(
                $script,
                'console --picture http://10.0.0.1/fog/service/ipxe/background.php --left 100 --right 80 '
                . '&& goto console_set || goto alt_console'
            ));
            $lines = $between($script, ':console_set', 'goto MENU');
            $colors = $pairs = [];
            foreach ($lines as $line) {
                if (preg_match('/^colour --rgb 0x([0-9a-f]{6}) ([0-7]) \|\|$/', $line, $m)) {
                    $colors[$m[2]] = $m[1];
                } elseif (preg_match('/^cpair --foreground ([0-7])(?: --background ([0-7]))? ([0-7]) \|\|$/', $line, $m)) {
                    // No background: the picture shows, in the server color.
                    $pairs[$m[3]] = [$m[1], $m[2]];
                } else {
                    $check("$what: unexpected line $line", false);
                }
            }
            ksort($pairs);
            $check("$what: sets each of the 8 pairs", range(0, 7) === array_keys($pairs));
            foreach ($pairs as $pair => list($fg, $bg)) {
                $front = $colors[$fg] ?? '';
                $behind = '' === $bg ? $color : ($colors[$bg] ?? '');
                $check("$what: pair $pair uses colors that are set", '' !== $front && '' !== $behind);
                // The selected entry is bold.
                $front = 2 === $pair ? $bold($front) : $front;
                $check(
                    "$what: pair $pair can be read ($front on $behind)",
                    $ratio($front, $behind) >= 3
                );
            }
            $text = FOGPage::serverIdentity('', $color)['textColor'] === '#000' ? '000000' : 'ffffff';
            $check("$what: normal text is the text color", $text === ($colors[$pairs[1][0]] ?? ''));
            $check("$what: the selected entry is on the text color", $text === ($colors[$pairs[2][1]] ?? ''));
            $red = !$known && $ratio('ff0000', $color) >= 3;
            $check("$what: the host line", ($red ? 'ff0000' : $text) === ($colors[$pairs[3][0]] ?? ''));
            $check(
                "$what: the menu itself sets no color",
                !preg_grep('/^(colour --|cpair --)/', $between($script, ':MENU', 'no such line'))
            );
            // The text console ends with the same settings as today.
            $today = $render(['FOG_IPXE_BG_FILE' => $bgfile], $known);
            $console = static function (array $lines): array {
                return array_values((array)preg_grep('/^(colour --|cpair --)/', $lines));
            };
            $check(
                "$what: the text console is as today",
                $console($between($script, ':alt_console', 'goto MENU'))
                === array_merge(
                    $console($between($today, ':alt_console', 'goto MENU')),
                    $console($between($today, ':MENU', 'no such line'))
                )
            );
            // All the rest of the script is the one of today.
            $rest = static function (string $script): array {
                $script = str_replace(['background.php', 'bgdark.png'], 'bg.png', $script);
                return array_values((array)preg_grep('/^(colour --|cpair --)/', explode("\n", $script), PREG_GREP_INVERT));
            };
            $check("$what: nothing else changes", $rest($script) === $rest($today));
        }
    }
    // The title of a submenu is bold. When that cannot be read it is a line.
    $script = $render($on + ['FOG_SERVER_COLOR' => $color], false, $sub);
    $text = FOGPage::serverIdentity('', $color)['textColor'] === '#000' ? '000000' : 'ffffff';
    $check(
        "$color: the submenu title can be read",
        false !== strpos(
            $script,
            $ratio($bold($text), $color) >= 3
            ? "\nmenu My Tools\nitem --gap Host is "
            : "\nmenu\nitem --gap -- My Tools\nitem --gap Host is "
        )
    );
}

// 3. The picture.
$dir = "$web/service/ipxe/";
$picture = static function (...$settings): string {
    return (new MenuBackground($settings + ['bg.png', '0', '', '0', '']))->picture();
};
$stockLogo = imagecreatefrompng($dir . 'bg.png');
foreach (['001f3f' => 0xffffff, 'ffe680' => 0x000000] as $color => $text) {
    $png = $picture('bg.png', '1', "#$color");
    $image = imagecreatefromstring($png);
    $check("$color: the picture is 800x600", 800 === imagesx($image) && 600 === imagesy($image));
    imagepalettetotruecolor($image);
    $wrong = 0;
    for ($y = 0; $y < 600; $y++) {
        for ($x = 0; $x < 800; $x++) {
            $now = imagecolorat($image, $x, $y) & 0xffffff;
            $was = imagecolorat($stockLogo, $x, $y) & 0xffffff;
            // White is the background, 0x00567a the logo, 0xa0a0a0 the line.
            if ((0xffffff === $was && hexdec($color) !== $now)
                || ((0x00567a === $was || 0xa0a0a0 === $was) && $text !== $now)
            ) {
                $wrong++;
            }
        }
    }
    $check("$color: the logo is where bg.png has it ($wrong wrong pixels)", 0 === $wrong);
}
foreach ([['bg.png', '0', '#cc0000'], ['bgdark.png', '1', ''], ['mine.png', '1', '#cc0000'],
    ['../../commons/config.class.php', '1', '#cc0000'], [null, null, null]] as $case) {
    $check('not active: no picture ' . json_encode($case), '' === $picture(...$case));
}
$source = (string)file_get_contents($dir . 'background.php');
$check('the endpoint reads no input', !preg_match('/filter_input|requestParam|\$_[A-Z]/i', $source));
$check('the endpoint asks for no session', false === strpos($source, 'FOG_WANTS_SESSION'));
$check('the endpoint sends the length', false !== strpos($source, "'Content-Length: ' . strlen(\$png)"));

// 4. The server line in the picture.
$_SERVER['SERVER_ADDR'] = '10.1.2.3';
$address = gethostname() . ' (10.1.2.3)';
$check('the header shows the host and the address', $address === FOGPage::serverAddress(gethostname(), '10.1.2.3'));
$check('no address: the host only', 'fog' === FOGPage::serverAddress('fog', ''));
$check(
    'the page header uses the same text',
    false !== strpos((string)file_get_contents("$web/management/other/index.php"), 'FOGPage::serverAddress(')
);
$text = static function (string $label): string {
    return (new MenuBackground(['bg.png', '0', '', '1', $label]))->serverText();
};
$check('the text without a label', $address === $text(''));
$check('the text with a label', "Test - $address" === $text(' Test '));
$check('the text is off', '' === (new MenuBackground(['bg.png', '1', '#cc0000', '0', 'Test']))->serverText());
/**
 * The box of the pixels that differ between two pictures.
 */
$box = static function (string $one, string $two): array {
    $a = imagecreatefromstring($one);
    $b = imagecreatefromstring($two);
    imagepalettetotruecolor($a);
    imagepalettetotruecolor($b);
    $found = [];
    for ($y = 0; $y < 600; $y++) {
        for ($x = 0; $x < 800; $x++) {
            if ((imagecolorat($a, $x, $y) & 0xffffff) !== (imagecolorat($b, $x, $y) & 0xffffff)) {
                $found = [
                    min($x, $found[0] ?? $x), min($y, $found[1] ?? $y),
                    max($x, $found[2] ?? $x), max($y, $found[3] ?? $y),
                ];
            }
        }
    }
    return $found;
};
$wide = str_repeat('W', 32);
foreach ([['bg.png', '0', ''], ['bgdark.png', '0', ''], ['bg.png', '1', '#1f3a5f']] as $base) {
    $before = '1' === $base[1] ? $picture(...$base) : (string)file_get_contents($dir . $base[0]);
    foreach (['', 'Test', $wide, 'Büro #1 ${ip} || x'] as $label) {
        $what = json_encode($base) . " label '$label'";
        $area = $box($before, $picture($base[0], $base[1], $base[2], '1', $label));
        $check("$what: the line is drawn", [] !== $area);
        // Right of the logo, and under the menu entries. Those end at 556.
        $check(
            "$what: the line is in its place " . json_encode($area),
            $area && $area[0] >= 528 && $area[1] >= 556 && $area[2] <= 792 && $area[3] < 600
        );
    }
}
// Every character that is drawn has a glyph. The font has format 4 only.
$font = (string)file_get_contents("$web/management/fonts/source-sans-pro-v11-latin-regular.ttf");
$u16 = static function (int $at) use ($font): int {
    return unpack('n', $font, $at)[1];
};
$glyphs = [];
for ($i = 0; $i < $u16(4); $i++) {
    if ('cmap' !== substr($font, 12 + 16 * $i, 4)) {
        continue;
    }
    $cmap = unpack('N', $font, 12 + 16 * $i + 8)[1];
    for ($j = 0; $j < $u16($cmap + 2); $j++) {
        $at = $cmap + unpack('N', $font, $cmap + 8 + 8 * $j)[1];
        $n = 4 === $u16($at) ? intdiv($u16($at + 6), 2) : 0;
        for ($k = 0; $k < $n; $k++) {
            $glyphs += array_fill_keys(range($u16($at + 16 + 2 * $n + 2 * $k), $u16($at + 14 + 2 * $k)), true);
        }
    }
}
$missing = [];
for ($code = 0x20; $code < 0x3000; $code++) {
    if (1 === preg_match(MenuBackground::DRAWABLE, mb_chr($code, 'UTF-8')) && !isset($glyphs[$code])) {
        $missing[] = dechex($code);
    }
}
$check('the font has each character that is drawn: ' . implode(' ', $missing), !$missing && isset($glyphs[0x2026]));

// 5. The server line in the script. The host of the child is this host too.
$show = ['FOG_IPXE_SHOW_SERVER' => '1'];
$host = gethostname();
$items = static function (string $script): array {
    return array_values((array)preg_grep('/fog-server|^item --gap -- [^-]/', explode("\n", $script)));
};
foreach ([[], $on + ['FOG_SERVER_COLOR' => '#1f3a5f']] as $color) {
    $script = $render($show + $color + ['FOG_SERVER_LABEL' => 'Test'], false);
    $check('drawn: the picture of FOG is loaded', false !== strpos($script, '/ipxe/background.php --left 100'));
    $check('drawn: only a text console gets the item', [
        'clear fog-server ||',
        "set fog-server Test - $host",
        'isset -- ${fog-server} && item --gap -- ${fog-server} ||',
    ] === $items($script));
    $check(
        'drawn: the variable is set on the text console only',
        in_array('clear fog-server ||', $between($script, ':console_set', 'goto MENU'), true)
        && in_array("set fog-server Test - $host", $between($script, ':alt_console', 'goto MENU'), true)
    );
    $check(
        'drawn: the item is under the host line',
        false !== strpos($script, "item --gap Host is NOT registered!\nisset -- \${fog-server}")
    );
}
$script = $render($show, false);
$check('the line alone changes no color', $stockColors($script) === $stockColors($render([], false)));
$script = $render($show + $own + ['FOG_SERVER_LABEL' => 'Test'], false);
$check('own picture: it is loaded', false !== strpos($script, '/ipxe/mine.png --left 100'));
$check('own picture: one item', ["item --gap -- Test - $host"] === $items($script));
$script = $render($show + ['FOG_SERVER_LABEL' => 'Сервер'], false);
// iPXE has no glyph for the label either, so the host names the server.
$check('a letter without a glyph: one item', ["item --gap -- $host"] === $items($script));
$check('a letter without a glyph: the stock picture', false !== strpos($script, '/ipxe/bg.png --left 100'));
$script = $render($show + ['FOG_SERVER_LABEL' => 'Büro'], false);
$check(
    'a letter that only the font has: drawn, and the item has no label',
    false !== strpos($script, '/ipxe/background.php --left 100')
    && in_array("set fog-server $host", explode("\n", $script), true)
);
$labels = [
    '${net0/mac}' => 'net0/mac',
    "a\nchain http://x" => 'achain http://x',
    'a || shell' => 'a  shell',
    'a && shell' => 'a  shell',
    'a ; shell' => 'a  shell',
    '#1 server' => '1 server',
    '--help' => '--help',
    'a \\' => 'a \\',
];
foreach ($labels as $label => $safe) {
    // A line break is not drawn, so that label is an item on every console.
    $forms = ['item --gap -- ' => $own]
        + (false === strpos((string)$label, "\n") ? ['set fog-server ' => []] : []);
    foreach ($forms as $command => $more) {
        $got = $render($show + $more + ['FOG_SERVER_LABEL' => (string)$label], false);
        // The output filter of the page joins spaces, and so does iPXE.
        $check(
            "label '$label' stays text in '$command'",
            in_array("$command$safe - $host", explode("\n", $got), true)
        );
        // The label adds no line and no command.
        $check("label '$label' adds no line", substr_count($got, "\n") === substr_count(
            $render($show + $more + ['FOG_SERVER_LABEL' => 'x'], false),
            "\n"
        ));
    }
}

// 6. An own picture under the name of a stock one. The installer keeps it.
foreach (['bg.png', 'bgdark.png'] as $name) {
    $check(
        "the $name of this release is stock",
        isset(MenuBackground::STOCK[$name][hash_file('sha256', $dir . $name)])
    );
}
// A tree of links with its own copy of the class, so it reads its own picture.
$tree = sys_get_temp_dir() . '/fog-own-picture-' . getmypid() . '-' . bin2hex(random_bytes(4));
$treeWeb = "$tree/packages/web";
$fill = static function (string $to, string $from, array $skip): void {
    mkdir($to, 0700, true);
    foreach (array_diff((array)scandir($from), ['.', '..'], $skip) as $name) {
        symlink("$from/$name", "$to/$name");
    }
};
$fill($treeWeb, $web, ['src', 'service']);
$fill("$treeWeb/src", "$web/src", ['Boot']);
$fill("$treeWeb/src/Boot", "$web/src/Boot", ['MenuBackground.php']);
$fill("$treeWeb/service/ipxe", "$web/service/ipxe", ['bg.png', 'bglogo.png']);
$fill("$tree/tests/lib", "$root/tests/lib", ['bootmenu-render.php']);
copy("$web/src/Boot/MenuBackground.php", "$treeWeb/src/Boot/MenuBackground.php");
copy("$root/tests/lib/bootmenu-render.php", "$tree/tests/lib/bootmenu-render.php");
$mine = imagecreatetruecolor(800, 600);
imagepng($mine, "$treeWeb/service/ipxe/bg.png");
file_put_contents("$treeWeb/service/ipxe/bglogo.png", 'not a picture');
$class = "$treeWeb/src/Boot/MenuBackground.php";
$both = $show + $on + ['FOG_SERVER_COLOR' => '#1f3a5f', 'FOG_SERVER_LABEL' => 'Test'];
$ownRender = static function (array $settings) use ($tree, $web): string {
    return (string)shell_exec(implode(' ', array_map('escapeshellarg', [
        PHP_BINARY,
        "$tree/tests/lib/bootmenu-render.php",
        (string)json_encode([
            'request' => ['arch' => 'x86_64', 'platform' => 'efi'],
            'settings' => $settings,
        ]),
        "$web/src/Boot/IpxeBootMenu.php",
    ])));
};
$script = $ownRender($both);
$check('replaced bg.png: it is loaded', false !== strpos($script, '/ipxe/bg.png --left 100'));
$check('replaced bg.png: the server is one item', ["item --gap -- Test - $host"] === $items($script));
$check('replaced bg.png: the colors stay', $stockColors($script) === $stockColors($render([], false)));
$check(
    'replaced bg.png: the color alone changes nothing',
    $render([], false) === $ownRender($on + ['FOG_SERVER_COLOR' => '#1f3a5f'])
);
$check(
    'the same tree with a stock picture uses the server color',
    false !== strpos($ownRender(['FOG_IPXE_BG_FILE' => 'bgdark.png'] + $both), '/ipxe/background.php --left 100')
);
// The endpoint has no picture then, and none when the drawing fails.
$code = 'require ' . var_export("$web/src/Base/FOGBase.php", true) . ';'
    . 'require ' . var_export("$web/src/Base/FOGPageRender.php", true) . ';'
    . 'require ' . var_export("$web/src/Base/FOGPagePost.php", true) . ';'
    . 'require ' . var_export("$web/src/Base/FOGPage.php", true) . ';'
    . 'require ' . var_export($class, true) . ';'
    . 'foreach (["bg.png", "bgdark.png"] as $name) {'
    . '$one = new FOG\Boot\MenuBackground([$name, "1", "#1f3a5f", "1", "Test"]);'
    . 'echo $one->file(), " ", strlen($one->picture()), "\n"; }';
$check(
    'a replaced picture and a logo that GD cannot read give no picture',
    "bg.png 0\nbackground.php 0\n"
        === (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code))
);
// The answers of the endpoint, with a class that only holds an answer.
mkdir("$tree/stub/service/ipxe", 0700, true);
mkdir("$tree/stub/commons");
copy($dir . 'background.php', "$tree/stub/service/ipxe/background.php");
file_put_contents("$tree/stub/commons/base.inc.php", <<<'STUB'
<?php
namespace FOG\Boot;

final class MenuBackground
{
    public static function current(): self
    {
        return new self();
    }
    public function file(): string
    {
        return (string)getenv('STUB_FILE');
    }
    public function picture(): string
    {
        return (string)getenv('STUB_PNG');
    }
}
http_response_code(200);
ob_start();
register_shutdown_function(static function (): void {
    echo '|', http_response_code();
});
STUB
);
foreach ([
    'a picture is sent' => ['background.php', 'PNG', 'PNG|200'],
    'not active is 404 with no body' => ['bg.png', '', '|404'],
    'a drawing that fails is 500 with no body' => ['background.php', '', '|500'],
] as $what => $case) {
    $check("the endpoint: $what", $case[2] === (string)shell_exec(
        'cd ' . escapeshellarg("$tree/stub/service/ipxe")
        . ' && STUB_FILE=' . escapeshellarg($case[0]) . ' STUB_PNG=' . escapeshellarg($case[1])
        . ' ' . escapeshellarg(PHP_BINARY) . ' background.php'
    ));
}
$left = new \RecursiveIteratorIterator(
    new \RecursiveDirectoryIterator($tree, \FilesystemIterator::SKIP_DOTS),
    \RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($left as $entry) {
    // A link is removed, never what it points to.
    if ($entry->isDir() && !$entry->isLink()) {
        rmdir($entry->getPathname());
    } else {
        unlink($entry->getPathname());
    }
}
rmdir($tree);

// 7. The title of a menu.
$title = static function (string $color, string $title): array {
    return (new MenuBackground(['bg.png', '1', $color, '0', '']))->titleLines($title);
};
$check('a title on a dark color', ['menu Deploy this image?'] === $title('#1f3a5f', 'Deploy this image?'));
$check('a title with the option off', ['menu Deploy this image?'] === $title('', 'Deploy this image?'));
$check(
    'a title on a middle color is a line',
    ['menu', 'item --gap -- Deploy this image?'] === $title('#808080', 'Deploy this image?')
);
$check('no title', ['menu'] === $title('#808080', ''));
// Every screen with a title asks titleLines().
$check('no screen writes its own title', 0 === preg_match(
    '/[\'"]menu [^\'"]*[\'"]/',
    (string)file_get_contents("$web/src/Boot/IpxeBootMenu.php")
));

// 8. The settings.
foreach (['FOG_IPXE_USE_SERVER_COLOR' => 'color', 'FOG_IPXE_SHOW_SERVER' => 'name'] as $key => $id) {
    $step = require "$web/commons/schema-named/gh4175-boot-menu-server-$id.php";
    $sql = implode("\n", $step['run']());
    $check("$key: the step keeps a value that is set", 0 === strpos($sql, 'INSERT IGNORE INTO `globalSettings`'));
    $check(
        "$key is off by default, in FOG Boot Settings",
        1 === preg_match("/\('$key','[^']+','0','FOG Boot Settings'\)$/", $sql)
    );
    $check("$key is a checkbox", false !== strpos(
        (string)file_get_contents("$web/src/Pages/FOGConfigurationPage.php"),
        "'$key' => true,"
    ));
}
// By reflection, so the analyzer does not take the lists as fixed.
$nodeKeys = (array)(new \ReflectionClass(\FOG\Db\NodeReadSchema::class))->getConstant('SETTINGS');
$syncKeys = (array)(new \ReflectionClass(\FOG\Util\SharedSettings::class))->getConstant('KEYS');
foreach (MenuBackground::SETTINGS as $key) {
    $check("a node may read $key", in_array($key, $nodeKeys, true));
    $check("the settings sync does not carry $key", !isset($syncKeys[$key]));
}

if ($fails) {
    foreach ($fails as $fail) {
        fwrite(STDERR, "FAIL: $fail\n");
    }
    exit(1);
}
echo "PASS: boot-menu-server-identity ($count checks)\n";
exit(0);
