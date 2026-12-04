<?php
/**
 * A "+" typed at an iPXE prompt reaches FOG as a "+" (#2445).
 *
 * iPXE builds a form body with uri_encode_string(0, ...), which never escapes
 * "+", and always sends a space as "%20". PHP decodes a raw "+" as a space, so
 * "a+b" reached $_POST and filter_input() as "a b". IpxeForm reads the body
 * itself. Three layers:
 *
 *  - parse(): the decoder, on a body with every shape it must handle.
 *  - A real SAPI: `php -S` serves a router that loads the REAL IpxeForm.php,
 *    and curl posts to it. A urlencoded POST keeps the "+", and a GET and a
 *    POST that is not urlencoded fall back to FOGBase::rawRequestParam().
 *  - The real call sites: the REAL IpxeBootMenu runs in the boot-menu harness
 *    with a scenario rawBody, and the iPXE login password and a menu password
 *    "a+b" must reach authenticateOnly() and the password check unchanged.
 *
 * Usage: php tests/ipxe-form-plus.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__);
$formFile = $root . '/packages/web/src/Boot/IpxeForm.php';
$renderer = __DIR__ . '/lib/bootmenu-render.php';
$classFile = $root . '/packages/web/src/Boot/IpxeBootMenu.php';
$fails = [];
$check = function ($what, $ok, $detail = '') use (&$fails) {
    if ($ok) {
        echo "ok: $what\n";
        return;
    }
    $fails[] = $what;
    fwrite(STDERR, "FAIL: $what" . ('' === $detail ? '' : "\n$detail") . "\n");
};

/*
 * parse(). Loaded in a child process too, so the harness FOGBase stays out of
 * this one.
 */
$parsed = json_decode((string)shell_exec(sprintf(
    '%s -r %s 2>&1',
    escapeshellarg(PHP_BINARY),
    escapeshellarg(
        'require ' . var_export($formFile, true) . ';'
        . 'echo json_encode(FOG\Boot\IpxeForm::parse('
        . var_export('menupass5=a+b%20c!%26d&k&dup=1&dup=2&x=%2B&=skipped&', true)
        . '));'
    )
)), true);
$check(
    'parse(): a raw + stays a +, %20 is a space, %26 is an &',
    is_array($parsed) && 'a+b c!&d' === ($parsed['menupass5'] ?? null),
    var_export($parsed, true)
);
$check(
    'parse(): a key with no = is \'\', the last duplicate wins, %2B is a +',
    is_array($parsed) && '' === ($parsed['k'] ?? null)
    && '2' === ($parsed['dup'] ?? null) && '+' === ($parsed['x'] ?? null)
);
$check(
    'parse(): an empty key is skipped',
    is_array($parsed) && !array_key_exists('', $parsed)
    && 4 === count($parsed)
);

/*
 * The real SAPI.
 */
$sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$port = (int)substr((string)strrchr(
    (string)stream_socket_get_name($sock, false),
    ':'
), 1);
fclose($sock);
$dir = sys_get_temp_dir() . '/ipxe-form-plus-' . getmypid();
mkdir($dir);
$router = $dir . '/router.php';
// A copy of the real FOGBase::rawRequestParam() (FOGBase.php): filter_input,
// POST then GET, no trim; an array value (false) gives the default and does
// not fall through to GET.
file_put_contents($router, '<?php
namespace FOG\Base {
    class FOGBase {
        public static function rawRequestParam(string $key, $default = null) {
            foreach ([INPUT_POST, INPUT_GET] as $type) {
                $v = filter_input($type, $key, FILTER_UNSAFE_RAW);
                if (null !== $v) { return false === $v ? $default : $v; }
            }
            return $default;
        }
    }
}
namespace {
    require ' . var_export($formFile, true) . ';
    header("Content-Type: text/plain");
    echo json_encode(FOG\Boot\IpxeForm::param("menupass5", "DEFAULT"));
}
');
$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:$port", $router],
    [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
    $pipes
);
$up = false;
for ($i = 0; $i < 50 && !$up; $i++) {
    $c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
    if ($c) {
        fclose($c);
        $up = true;
    } else {
        usleep(100000);
    }
}
$curl = function (array $args) use ($port) {
    return trim((string)shell_exec(
        'curl -s ' . implode(' ', array_map('escapeshellarg', $args))
        . ' ' . escapeshellarg("http://127.0.0.1:$port/")
    ));
};
if (!$up) {
    $check('real SAPI: the php -S server started', false);
} else {
    $got = $curl(['-X', 'POST', '--data-binary', 'menupass5=a+b',
        '-H', 'Content-Type: application/x-www-form-urlencoded']);
    $check(
        'real SAPI: a urlencoded POST keeps a raw +',
        '"a+b"' === $got,
        'got ' . $got
    );
    $check(
        'real SAPI: a GET falls back to rawRequestParam()',
        '"x"' === $curl(['-G', '--data-urlencode', 'menupass5=x'])
    );
    // A body that is not urlencoded is not parsed, even when it looks like
    // one: PHP leaves it in php://input and fills no $_POST, so the gate on
    // the content type is the only thing that keeps this from answering a+b.
    $check(
        'real SAPI: a POST that is not urlencoded falls back to rawRequestParam()',
        '"DEFAULT"' === $curl(['-X', 'POST', '--data-binary', 'menupass5=a+b',
            '-H', 'Content-Type: text/plain'])
    );
    $check(
        'real SAPI: a urlencoded POST without the key falls back too',
        '"DEFAULT"' === $curl(['--data-binary', 'other=1'])
    );
}
proc_terminate($server);
proc_close($server);
@unlink($router);
@rmdir($dir);

/*
 * The real call sites, through the boot-menu harness.
 */
$run = function (array $scenario) use ($renderer, $classFile) {
    return (string)shell_exec(sprintf(
        '%s %s %s %s 2>&1',
        escapeshellarg(PHP_BINARY),
        escapeshellarg($renderer),
        escapeshellarg(json_encode($scenario)),
        escapeshellarg($classFile)
    ));
};
$out = $run([
    'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
    'rawBody' => 'username=u&password=p+w',
    'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
    'reportAuth' => true,
]);
$check(
    'login: password "p+w" reaches authenticateOnly() as sent',
    false !== strpos($out, '#auth ' . json_encode(['u', 'p+w'])),
    $out
);

// A protected leaf at the top, as tests/ipxe-menu-password.test.php builds one.
$rows = [['id' => 130, 'name' => 'leaf.top', 'params' => 'echo OMEGA_BODY']];
$menu = function (string $password) use ($run, $rows) {
    return $run([
        'request' => ['arch' => 'x86_64', 'platform' => 'bios',
            'mac0' => 'aa:bb:cc:dd:ee:01', 'menuitem' => '130'],
        'rawBody' => 'menupass130=' . $password,
        'menuRows' => $rows,
        'menuPasswords' => [130 => 'a+b'],
        'menuLocked' => false,
        'menuReadFails' => false,
        'httpproto' => 'https',
        'reportMenuPw' => true,
    ]);
};
$right = $menu('a+b');
$check(
    'menu password: "a+b" typed at a protected item opens it',
    false !== strpos($right, 'OMEGA_BODY')
    && false === strpos($right, 'That password is not valid.'),
    $right
);
$wrong = $menu('a%20b');
$check(
    'menu password: "a b" (a space) is not "a+b" and is refused',
    false === strpos($wrong, 'OMEGA_BODY')
    && false !== strpos($wrong, 'That password is not valid.'),
    $wrong
);

if ($fails) {
    fwrite(STDERR, count($fails) . " check(s) failed\n");
    exit(1);
}
echo "ok: all checks passed\n";
exit(0);
