<?php
/**
 * The server enforces the password rules (#2514).
 *
 * FOG_USER_MINPASSLENGTH and FOG_USER_VALIDPASSCHARS were checked only by the
 * browser on the User page. A direct form post or the REST API set any
 * password. Split from #2513 (forum topic 18349).
 *
 * WHAT IS PINNED, and the failure each one catches:
 *
 *  1. PasswordPolicy::errorFor() refuses a password shorter than the
 *     minimum (in characters, not bytes) and one the pattern does not
 *     match, and gives the help text. It accepts a password that keeps both
 *     rules, any password under the default pattern, and any password when
 *     the pattern cannot compile in PCRE (a refusal there would lock out
 *     every password change, the failure #2513 fixed). A JavaScript \uXXXX
 *     escape is enforced, not skipped.
 *  2. Every path where a person chooses a password calls error() before it
 *     writes: the add form (not for the generated API-only password), the
 *     Password tab, REST create, REST edit and the bulk edit (both through
 *     _applyEditFields()), and an import of a typed password (not a hash).
 *     Source checks: these need a session, CSRF, and an exit.
 *  3. Setting::save(), the REST settings writer, refuses a pattern that no
 *     password matches, with code 400, and writes nothing. An unchanged
 *     stored value does not block the save.
 *
 * Usage: php tests/password-policy-server.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/route-source.php';

FogTestHarness::boot('password-policy-server');
$db = FogTestHarness::fakeDb();

use FOG\Items\Setting;
use FOG\Util\PasswordPolicy;

$t = new FogChecks();

// ---------------------------------------------------------------------------
// 1. The rules.
// ---------------------------------------------------------------------------
$digit = '^(?=.*\d).+$';
$help = 'Must contain a digit.';
$t->check(
    'refuses a password shorter than the minimum',
    null !== PasswordPolicy::errorFor('abc1', 8, '', '')
);
$t->check(
    'the length refusal names the minimum',
    false !== strpos((string)PasswordPolicy::errorFor('abc1', 8, '', ''), '8')
);
$t->check(
    'counts characters, not bytes',
    null === PasswordPolicy::errorFor('éééé', 4, '', '')
);
$t->check(
    'refuses a password the pattern does not match',
    null !== PasswordPolicy::errorFor('abcdefgh', 8, $digit, $help)
);
$t->check(
    'the pattern refusal gives the help text',
    false !== strpos((string)PasswordPolicy::errorFor('abcdefgh', 8, $digit, $help), $help)
);
$t->check(
    'accepts a password that keeps both rules',
    null === PasswordPolicy::errorFor('abcdefg1', 8, $digit, $help)
);
$t->check(
    'the default pattern accepts any password',
    null === PasswordPolicy::errorFor('x', 0, '(?=.*){4,}', '')
);
$t->check(
    'a pattern PCRE cannot compile is not applied',
    null === PasswordPolicy::errorFor('anything', 0, '([a-z]', '')
);
$t->check(
    'the minimum still applies when the pattern cannot compile',
    null !== PasswordPolicy::errorFor('abc', 8, '([a-z]', '')
);
$t->check(
    'a \u range is enforced',
    null !== PasswordPolicy::errorFor('abc{}', 0, '^[\u0061-\u007A]+$', '')
        && null === PasswordPolicy::errorFor('abcxyz', 0, '^[\u0061-\u007A]+$', '')
);

$t->check(
    'counts UTF-16 units like the browser: an emoji is two',
    null === PasswordPolicy::errorFor('abc' . "\u{1F600}\u{1F600}\u{1F600}", 9, '', '')
);
$t->check(
    '$ does not match before a final newline, as in JavaScript',
    null !== PasswordPolicy::errorFor("abcdefgh\n", 0, '^[a-z]{8}$', '')
);

// ---------------------------------------------------------------------------
// 2. Every person-chosen password goes through error() before the write.
// ---------------------------------------------------------------------------
$strip = function ($src) {
    $src = preg_replace('#/\*.*?\*/#s', '', $src);
    return preg_replace('#(^|\s)//[^\n]*#', '$1', $src);
};
/**
 * The source of one method, from its signature to the next method.
 *
 * @param string $src  the class source, comments stripped
 * @param string $name the method name
 *
 * @return string
 */
function policyMethodBody($src, $name)
{
    $at = strpos($src, "function $name(");
    if (false === $at) {
        return '';
    }
    // The next method, not a closure inside this one.
    $next = preg_match(
        '/(?:public|protected|private)\s+(?:static\s+)?function /',
        $src,
        $m,
        PREG_OFFSET_CAPTURE,
        $at
    ) ? $m[0][1] : strlen($src);
    return substr($src, $at, $next - $at);
}
$um = $strip(file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Pages/UserManagement.php'
));
$add = policyMethodBody($um, 'addPost');
$t->check(
    'addPost() checks the password before it sets it',
    false !== strpos($add, 'PasswordPolicy::error($password)')
        && strpos($add, 'PasswordPolicy::error($password)') < strpos($add, "->set('password', \$password)")
);
$t->check(
    'addPost() does not check the generated API-only password',
    1 === preg_match('/\$generated\s*\?\s*null\s*:\s*PasswordPolicy::error\(\$password\)/', $add)
);
$pw = policyMethodBody($um, 'userChangePWPost');
$t->check(
    'the Password tab checks the password before it sets it',
    false !== strpos($pw, 'PasswordPolicy::error($password)')
        && strpos($pw, 'PasswordPolicy::error($password)') < strpos($pw, "->set('password', \$password)")
);
$route = $strip(fogRouteSource());
// create() saves the object of _checkedCreate(), which sets the fields.
$create = policyMethodBody($route, 'create');
$body = policyMethodBody($route, '_checkedCreate');
$assert = strpos($body, 'self::_assertUserPassword($classname, $vars);');
$apply = strpos($body, 'self::_applyCreateFields(');
$t->check(
    'Route::create() checks a user password before it sets any field',
    false !== $assert && false !== $apply && $assert < $apply
        && false === strpos($create, 'self::_applyCreateFields(')
        && 1 === preg_match('/= self::_checkedCreate\(.*->save\(\)/s', $create)
);
// edit() and the bulk edit (_joiningUpdate()) both set fields through
// _applyEditFields(), so the check lives there, before its field loop.
$body = policyMethodBody($route, '_applyEditFields');
$assert = strpos($body, 'self::_assertUserPassword($classname, $vars);');
$loop = strpos($body, 'foreach (');
$t->check(
    '_applyEditFields() checks a user password before its field loop',
    false !== $assert && false !== $loop && $assert < $loop
);
foreach (['edit', '_joiningUpdate'] as $caller) {
    $t->check(
        "Route::$caller() sets fields through _applyEditFields()",
        1 === preg_match('/(?:self|RouteEntityWrite)::_applyEditFields\(/', policyMethodBody($route, $caller))
    );
}
$page = $strip(file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Base/FOGPage.php'
));
$t->check(
    'an import checks a typed password, not a hash, before it sets it',
    1 === preg_match(
        "/!User::isStoredHash\\(\\\$pw\\)\\)\\s*\\{\\s*\\\$policyError = PasswordPolicy::error\\(\\\$pw\\);\\s*if \\(null !== \\\$policyError\\)\\s*\\{\\s*throw/",
        $page
    )
);
$assertBody = policyMethodBody($route, '_assertUserPassword');
$t->check(
    '_assertUserPassword() answers 400 with the policy error',
    false !== strpos($assertBody, 'PasswordPolicy::error(')
        && false !== strpos($assertBody, 'HTTP_BAD_REQUEST')
);

// ---------------------------------------------------------------------------
// 3. Setting::save() refuses a pattern no password matches.
// ---------------------------------------------------------------------------
/**
 * The INSERT and UPDATE statements the fake database saw since the reset.
 *
 * A function, not a captured array: PHPStan cannot see a closure fill an
 * array, and reads every later check on it as constant.
 *
 * @param string|null $sql   a statement to record, or null to read
 * @param bool        $reset start a new list
 *
 * @return string[]
 */
function policyWrites($sql = null, $reset = false)
{
    static $writes = [];
    if ($reset) {
        $writes = [];
    }
    if (null !== $sql) {
        $writes[] = $sql;
    }
    return $writes;
}
/**
 * Make the fake database hold one stored globalSettings row, and record the
 * writes it sees.
 *
 * @param int    $id    the row id
 * @param string $name  the stored name
 * @param string $value the stored value
 *
 * @return void
 */
function policyStoredRow($id, $name, $value)
{
    global $db;
    policyWrites(null, true);
    $db->responder = function ($sql) use ($id, $name, $value) {
        $verb = strtoupper((string)strtok(ltrim($sql), ' '));
        if ('INSERT' === $verb || 'UPDATE' === $verb) {
            policyWrites($sql);
        }
        if (false !== stripos($sql, '`globalSettings`.*')) {
            return [
                'settingID' => $id,
                'settingKey' => $name,
                'settingDesc' => '',
                'settingValue' => $value,
                'settingCategory' => 'User Management',
            ];
        }
        return null;
    };
}
policyStoredRow(9, 'FOG_USER_VALIDPASSCHARS', '(?=.*){4,}');
$refused = null;
try {
    (new Setting())
        ->set('id', 9)
        ->set('name', 'FOG_USER_VALIDPASSCHARS')
        ->set('value', '1234567890ABCxyz_()!@#$%^&*-=+')
        ->save();
} catch (\InvalidArgumentException $e) {
    $refused = $e;
}
$t->check(
    'Setting::save() refuses a pattern no password matches, with code 400',
    null !== $refused && 400 === $refused->getCode()
);
$t->check('a refused save writes nothing', 0 === count(policyWrites()));

// A value ending in an escaped space is trimmed to a dangling backslash
// before it is written, so the check must see the trimmed value.
policyStoredRow(9, 'FOG_USER_VALIDPASSCHARS', '(?=.*){4,}');
$refused = null;
try {
    (new Setting())
        ->set('id', 9)
        ->set('name', 'FOG_USER_VALIDPASSCHARS')
        ->set('value', 'a|\\ ')
        ->save();
} catch (\InvalidArgumentException $e) {
    $refused = $e;
}
$t->check('Setting::save() checks the value it will store (trimmed)', null !== $refused);

policyStoredRow(9, 'FOG_USER_VALIDPASSCHARS', '$never');
$saved = null;
try {
    $saved = (new Setting())
        ->set('id', 9)
        ->set('name', 'FOG_USER_VALIDPASSCHARS')
        ->set('value', '$never')
        ->save();
} catch (\InvalidArgumentException $e) {
    $saved = $e;
}
$t->check(
    'an unchanged stored value does not block the save',
    !($saved instanceof \Throwable)
);

policyStoredRow(9, 'FOG_USER_VALIDPASSCHARS', '(?=.*){4,}');
$saved = null;
try {
    $saved = (new Setting())
        ->set('id', 9)
        ->set('name', 'FOG_USER_VALIDPASSCHARS')
        ->set('value', '^(?=.*\d).{8,}$')
        ->save();
} catch (\InvalidArgumentException $e) {
    $saved = $e;
}
$t->check(
    'Setting::save() accepts a working pattern',
    !($saved instanceof \Throwable) && count(policyWrites()) > 0
);

$t->finish();
