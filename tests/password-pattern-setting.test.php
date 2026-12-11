<?php
/**
 * FOG Settings refuses a FOG_USER_VALIDPASSCHARS value no password matches.
 *
 * Reported on the forum (topic 18349, #2513). The setting is a regular
 * expression, and the browser tests every password on the User page against
 * it. Its name reads like a list of characters. A list typed there is a
 * pattern that can never match ("$" with text after it), so every local
 * password change failed with "Does not meet the requirements." FOG Settings
 * saved the value without a check.
 *
 * WHAT IS PINNED, and the failure each one catches:
 *
 *  1. PasswordPolicy::patternError() (PHP) refuses the reported value, a value that
 *     does not compile, and a pattern anchored so nothing matches.
 *  2. It accepts the default, an empty value, and real policies. A false
 *     refusal would stop an administrator from saving a working policy, so
 *     the list includes the ones a narrow probe set missed: lowercase plus a
 *     digit, "starts with an uppercase letter", and a minimum over 64.
 *  3. The settings page runs the same check in JavaScript, the dialect the
 *     User page uses. Under node, it refuses what PHP refuses, accepts what
 *     PHP accepts, builds the same probe list, and agrees with PHP on every
 *     escaped letter. Both refuse PCRE syntax the browser reads differently
 *     ([[:alnum:]], \A, \p{L}, (?i)). Without node this part prints SKIP.
 *  4. settingsPost() calls PasswordPolicy::patternError() for the setting and throws
 *     its message, and the settings page calls its check before it posts.
 *     Source checks: settingsPost() needs a session, CSRF and a JSON exit.
 *  5. The User page validator compiles the pattern inside a try, so a value
 *     already stored that JavaScript cannot compile names the cause instead
 *     of aborting the validator with no message.
 *
 * Usage: php tests/password-pattern-setting.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('password-pattern-setting');

use FOG\Util\PasswordPolicy;

$t = new FogChecks();

$refuse = [
    'the reported character list' => '1234567890ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_()!@#$%^&*-=+',
    'an unclosed group' => '([a-z]',
    'a bare quantifier' => '*abc',
    'end anchor then text' => '$a',
];
$accept = [
    'the default' => '(?=.*){4,}',
    'an empty value' => '',
    'a class lookahead policy' => '^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[^\w]).{12,}$',
    'digits only' => '^[0-9]{6}$',
    'lowercase only' => '^[a-z]+$',
    'a length range' => '^.{8,64}$',
    'a pattern with a slash and a tilde' => '^[^/~]{4,}$',
    'lowercase alphanumeric with a digit' => '^(?=.*\d)(?=.*[a-z])[a-z0-9]{8,}$',
    'starts with an uppercase letter' => '^[A-Z](?=.*\d)(?=.*[a-z]).{7,}$',
    'at least 80 characters' => '^.{80,}$',
    'a space is required' => '^(?=.* ).{8,}$',
];
// Round 2 of review: policies the first symbol order refused (a space was
// the first symbol of every probe), and a JavaScript code point escape that
// PCRE alone cannot compile.
$accept['a symbol allowlist'] = '^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[!@#$%^&*])[A-Za-z\d!@#$%^&*]{8,}$';
$accept['a symbol with no whitespace'] = '^(?=.*[^A-Za-z0-9])(?!.*\s).{8,}$';
$accept['a \u code point range'] = '^[\u0020-\u007E]{8,}$';
// PCRE reads these as intended; the browser reads them differently.
$refuse['a POSIX class'] = '^[[:alnum:]]{8,}$';
$refuse['a Unicode property'] = '^\p{L}+$';
$refuse['an inline flag'] = '(?i)^[a-z]{8,}$';
$refuse['the \A anchor'] = '\A.{8,}\z';
// PCRE compiles these; JavaScript refuses to (#2514 review).
$refuse['a possessive quantifier'] = 'a++';
$refuse['an atomic group'] = '(?>a)';
$refuse['a comment group'] = '(?#x)a';
$refuse['a quoted group name'] = "(?'n'a).{4,}";
$refuse['a PCRE verb'] = '(*SKIP).{4,}';
$refuse['a PCRE option'] = '(*UTF).{4,}';
// "*+" inside a class is two characters, not a quantifier.
$accept['a class holding * and +'] = '^[A-Za-z0-9!@#*+]{8,}$';
$refuse['an escaped letter after an escaped backslash'] = '\\\\\A';
// An escaped backslash before a letter is a real backslash: accepted.
$accept['an escaped backslash before a letter'] = '\\\\A|.';

// ---------------------------------------------------------------------------
// 1 and 2. The PHP check.
// ---------------------------------------------------------------------------
foreach ($refuse as $what => $pattern) {
    $t->check(
        "PHP refuses $what",
        null !== PasswordPolicy::patternError($pattern)
    );
}
$t->check(
    'the PHP refusal names the regular expression and the default',
    false !== strpos(
        (string)PasswordPolicy::patternError($refuse['the reported character list']),
        '(?=.*){4,}'
    )
);
foreach ($accept as $what => $pattern) {
    $t->check(
        "PHP accepts $what",
        null === PasswordPolicy::patternError($pattern)
    );
}

// ---------------------------------------------------------------------------
// 3. The JavaScript check, under node.
// ---------------------------------------------------------------------------
$jsFile = dirname(__DIR__)
    . '/packages/web/management/js/fog/about/fog.about.settings.js';
$js = file_get_contents($jsFile);
$from = strpos($js, 'function passwordPatternProbes()');
$to = strpos($js, 'function saveCheckbox(');
$t->check(
    'fog.about.settings.js defines its pattern check',
    false !== $from && false !== $to && $from < $to
);
// Every escaped letter, through both checks: the two letter lists must agree.
$letterPatterns = [];
foreach (array_merge(range('a', 'z'), range('A', 'Z')) as $letter) {
    if ('u' !== $letter && 'x' !== $letter && 'c' !== $letter) {
        $letterPatterns[$letter] = '\\' . $letter . '|.';
    }
}
$node = trim((string)shell_exec('command -v node 2>/dev/null'));
if ('' === $node) {
    echo "SKIP the JavaScript check: node is not installed\n";
} elseif (false !== $from && false !== $to) {
    $input = json_encode([
        'refuse' => array_values($refuse),
        'accept' => array_values($accept),
        'letters' => $letterPatterns,
    ]);
    $script = substr($js, $from, $to - $from)
        . 'var d = JSON.parse(require("fs").readFileSync(0, "utf8"));'
        . 'process.stdout.write(JSON.stringify({'
        . 'refuse: d.refuse.map(function(p){return passwordPatternError(p) !== null;}),'
        . 'accept: d.accept.map(function(p){return passwordPatternError(p) === null;}),'
        . 'letters: d.letters ? Object.keys(d.letters).map(function(k){return passwordPatternError(d.letters[k]) === null;}) : [],'
        . 'probes: passwordPatternProbes()'
        . '}));';
    $tmp = tempnam(sys_get_temp_dir(), 'pwpat');
    file_put_contents($tmp, $script);
    $out = null;
    $err = 'node did not start';
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'pwpat-err-');
    $proc = proc_open(
        [$node, $tmp],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes
    );
    if (is_resource($proc)) {
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $out = json_decode(stream_get_contents($pipes[1]), true);
        fclose($pipes[1]);
        proc_close($proc);
        $err = (string)file_get_contents($errFile);
    }
    @unlink($errFile);
    unlink($tmp);
    $t->check('node ran the check' . ($err ? ": $err" : ''), is_array($out));
    foreach (array_keys($refuse) as $i => $what) {
        $t->check("JavaScript refuses $what", !empty($out['refuse'][$i]));
    }
    foreach (array_keys($accept) as $i => $what) {
        $t->check("JavaScript accepts $what", !empty($out['accept'][$i]));
    }
    $phpLetters = [];
    foreach ($letterPatterns as $pattern) {
        $phpLetters[] = null === PasswordPolicy::patternError($pattern);
    }
    $t->check(
        'PHP and JavaScript agree on every escaped letter',
        is_array($out) && $out['letters'] === $phpLetters
    );
    $t->check(
        'JavaScript builds the same probes as PHP',
        is_array($out) && $out['probes'] === PasswordPolicy::patternProbes()
    );
}

// ---------------------------------------------------------------------------
// 4. Both save paths call their check.
// ---------------------------------------------------------------------------
$cfg = file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Pages/FOGConfigurationPage.php'
);
$case = strpos($cfg, "case 'FOG_USER_VALIDPASSCHARS':");
// The case body runs to the next case label.
$next = false === $case ? false : strpos($cfg, 'case ', $case + 5);
$caseBody = false === $case ? '' : substr($cfg, $case, (false === $next ? strlen($cfg) : $next) - $case);
$t->check(
    'settingsPost() checks FOG_USER_VALIDPASSCHARS with PasswordPolicy::patternError()',
    false !== strpos($caseBody, 'PasswordPolicy::patternError(')
    && false !== strpos($caseBody, 'throw new \Exception(')
);
$t->check(
    'the settings page checks the pattern before it posts',
    1 === preg_match(
        "/'FOG_USER_VALIDPASSCHARS'[^{]*\{[^}]*passwordPatternError\(el\.value\)[^}]*\{[^}]*return;/",
        $js
    )
);

// ---------------------------------------------------------------------------
// 5. The User page validator survives a pattern it cannot compile.
// ---------------------------------------------------------------------------
$common = file_get_contents(
    dirname(__DIR__) . '/packages/web/management/js/fog/fog.common.js'
);
$t->check(
    'fog.common.js compiles beRegexTo inside a try',
    1 === preg_match(
        '/try\s*\{\s*regex = new RegExp\(beRegexTo\);\s*\}\s*catch/',
        $common
    )
);

$t->finish();
