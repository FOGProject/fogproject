<?php
/**
 * A parameter with a type and the default null must say that it can be null:
 * `?Type $x = null`, not `Type $x = null`.
 *
 * PHP 8.4 deprecates the second form and reports it each time the file is
 * compiled. The pull request checks run PHP 7.4, which accepts both, so only
 * the nightly run saw it (#3514). `?Type` works on every version FOG supports.
 *
 * Usage: php tests/nullable-default-null.test.php
 * Exit status 0 = pass, 1 = fail.
 */

chdir(dirname(__DIR__));

/**
 * Finds the parameters of a PHP source that are null by default and do not
 * say so in their type.
 *
 * @param string $source The PHP source.
 *
 * @return array [int how many parameter lists were read, string[] the
 *               findings, each "line: Type $name"]
 */
function implicitNullable($source)
{
    $tokens = array_values(array_filter(token_get_all($source), function ($token) {
        return !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
    }));
    $text = function ($token) {
        return is_array($token) ? $token[1] : $token;
    };
    $lists = 0;
    $found = [];
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], [T_FUNCTION, T_FN], true)) {
            continue;
        }
        // An "&" and a name can stand before the list. `use function x;` has
        // no list.
        $j = $i + 1;
        while ($j < $count && $j < $i + 3 && '(' !== $text($tokens[$j])) {
            $j++;
        }
        if ($j >= $count || '(' !== $text($tokens[$j])) {
            continue;
        }
        $lists++;
        $depth = 0;
        $type = '';
        for (; $j < $count; $j++) {
            $part = $text($tokens[$j]);
            if (in_array($part, ['(', '[', '{', '#['], true)) {
                $depth++;
            } elseif (in_array($part, [')', ']', '}'], true)) {
                if (0 === --$depth) {
                    break;
                }
            } elseif (1 !== $depth) {
                continue;
            } elseif (',' === $part) {
                $type = '';
            } elseif (is_array($tokens[$j]) && T_VARIABLE === $tokens[$j][0]) {
                if ('' !== $type
                    && '?' !== $type[0]
                    && !in_array(strtolower($type), ['mixed', 'null'], true)
                    && !in_array('null', explode('|', strtolower($type)), true)
                    && '=' === $text($tokens[$j + 1])
                    && 'null' === strtolower($text($tokens[$j + 2]))
                    && in_array($text($tokens[$j + 3]), [',', ')'], true)
                ) {
                    $found[] = $tokens[$j][2] . ": $type $part";
                }
            } elseif (!in_array(strtolower($part), ['&', '...', 'public', 'protected', 'private', 'readonly'], true)) {
                $type .= $part;
            }
        }
    }
    return [$lists, $found];
}

$fail = [];

// The scan itself: what it must find, and what it must leave alone.
$bad = '<?php class A { function __construct(private B $a = null) {}'
    . ' function f(array $a = null, \C\D &$b = NULL, int $c = 1) {} }'
    . ' $f = fn(string $a = null) => 1; $g = function ($x, callable $y = null) use ($z) {};'
    . " function h(#[D]\n int \$i, array \$j = null) {}";
$good = '<?php use function a\b; function f(?array $a = null, $b = null, B|null $c = null,'
    . ' mixed $d = null, int $e = 1, array $g = [null], ?C $h = null) { $x = null; }';
list(, $found) = implicitNullable($bad);
if (6 !== count($found)) {
    $fail[] = 'the scan misses a form, it found only ' . implode(' / ', $found);
}
list(, $found) = implicitNullable($good);
if ($found) {
    $fail[] = 'the scan refuses a correct form: ' . implode(' / ', $found);
}

$lists = 0;
foreach (explode("\n", (string)shell_exec('git ls-files "*.php"')) as $file) {
    if ('' === $file || !is_readable($file) || 0 === strpos($file, 'packages/web/vendor/')) {
        continue;
    }
    list($read, $found) = implicitNullable(file_get_contents($file));
    $lists += $read;
    foreach ($found as $where) {
        $fail[] = "$file:$where = null needs ?Type";
    }
}
// Far below the real number: a scan that reads nothing must not pass.
if ($lists < 5000) {
    $fail[] = "only $lists parameter lists were read; the scan is broken";
}

if ($fail) {
    echo 'FAIL (' . count($fail) . "):\n  - " . implode("\n  - ", $fail) . "\n";
    exit(1);
}
echo "ok  $lists parameter lists read\n";
