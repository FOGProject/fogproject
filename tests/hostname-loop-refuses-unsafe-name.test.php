<?php

/**
 * service/hostnameloop.php refuses a name that the registration refuses at its
 * end (#4315). FOS asks for the name again when the answer is not "#!ok".
 *
 * The real script runs, with doubles for the start of FOG and for the host
 * table. The rule for a name comes from Host.php: a constant, or a variable in isHostnameSafe().
 *
 * Run: php tests/hostname-loop-refuses-unsafe-name.test.php
 */
$root = dirname(__DIR__) . '/packages/web';
$fail = 0;

if (!preg_match('/(?:const NAME_PATTERN|\$pattern) = ("\/\^\[.*");/', file_get_contents("$root/src/Items/Host.php"), $m)) {
    echo "FAIL: cannot read the rule for a name from Host.php\n";
    exit(1);
}
$work = tempnam(sys_get_temp_dir(), 'fog-hostnameloop-');
unlink($work);
mkdir("$work/service", 0700, true);
mkdir("$work/commons", 0700, true);
copy("$root/service/hostnameloop.php", "$work/service/hostnameloop.php");
file_put_contents(
    "$work/commons/base.inc.php",
    '<?php
namespace FOG\Base {
    class FOGCore
    {
        public static function requestParam($key)
        {
            return getenv("TEST_HOST");
        }
    }
}
namespace FOG\Items {
    class Host
    {
        private $name = "";
        public function isHostnameSafe($name = "")
        {
            return (bool)preg_match(' . $m[1] . ', $name);
        }
        public function set($key, $value)
        {
            $this->name = $value;
            return $this;
        }
        public function load($key)
        {
            return $this;
        }
        public function isValid()
        {
            return "taken" === $this->name;
        }
        public function get($key)
        {
            return new class {
                public function __toString()
                {
                    return "00:11:22:33:44:55";
                }
            };
        }
    }
}
'
);

/**
 * Runs the script for one name.
 *
 * @param string $work the folder of the copy
 * @param string $name the name as typed
 *
 * @return string
 */
function ask($work, $name)
{
    putenv('TEST_HOST=' . base64_encode($name . "\n"));
    return (string)shell_exec(
        'cd ' . escapeshellarg("$work/service") . ' && '
        . escapeshellarg(PHP_BINARY) . ' hostnameloop.php 2>&1'
    );
}

$cases = [
    // name, accepted
    ['PC-01', true],
    ['001122334455', true],
    ['', false],
    ['   ', false],
    ['my pc', false],
    ['pc/1', false],
    ['abcdefghijklmnop', false],
    ['taken', false],
];
foreach ($cases as [$name, $accepted]) {
    $answer = ask($work, $name);
    $ok = $accepted ? '#!ok' === $answer : ('' !== $answer && false === strpos($answer, '#!ok'));
    // The page is HTML, so it does not repeat what was typed
    if ('' !== trim($name) && 'taken' !== $name && !$accepted && false !== strpos($answer, $name)) {
        $ok = false;
    }
    echo ($ok ? 'ok    ' : 'FAIL  ') . json_encode($name) . ($accepted ? ' is accepted' : ' is refused') . ($ok ? '' : ": $answer") . "\n";
    $fail += $ok ? 0 : 1;
}
unlink("$work/service/hostnameloop.php");
unlink("$work/commons/base.inc.php");
rmdir("$work/service");
rmdir("$work/commons");
rmdir($work);
exit($fail ? 1 : 0);
