<?php
/**
 * A user's preferred language must reach the session at every sign-in.
 *
 * An OIDC user never sees the login page's language list, so before this
 * preference existed they could not choose a language at all (#2233
 * follow-up). The language for a request comes from $_SESSION['FOG_LANG'],
 * read before LoadGlobals knows the user, so the preference has to be put
 * into the session where a session becomes the account's, and where the
 * preference is saved:
 *
 *   - User::establishSession(): password, LDAP and OIDC sign-ins;
 *   - ProcessLogin's remember-me return, which does not pass through it;
 *   - Route::userpref(), when display.language is saved, after the store
 *     succeeds -- and it refuses a code FOG does not offer before storing.
 *
 * Usage: php tests/user-language-pref.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__);
$fails = [];

/*
 * The body of one method, so a match elsewhere cannot stand in for it.
 * A closure, not a function: seven other tests declare a global
 * methodBody(), and phpstan reads every tests/ file as one program.
 */
$methodBody = function (string $src, string $signature): ?string {
    $start = strpos($src, $signature);
    if (false === $start) {
        return null;
    }
    $end = strpos($src, "\n    }\n", $start);
    if (false === $end) {
        return null;
    }

    return substr($src, $start, $end - $start);
};

$user = (string)file_get_contents($root . '/packages/web/src/Items/User.php');
$body = $methodBody($user, 'public function establishSession(');
if (null === $body) {
    $fails[] = 'User::establishSession() not found';
} else {
    $stamp = strpos($body, '$this->_startSignIn();');
    $apply = strpos($body, '$this->applyLanguagePref();');
    if (false === $apply) {
        $fails[] = 'establishSession() does not apply the language preference';
    } elseif (false === $stamp || $apply < $stamp) {
        $fails[] = 'establishSession() applies the language before the '
            . 'session belongs to the account';
    }
}
if (!preg_match("#const LANGUAGE_PREF = 'display\\.language';#", $user)) {
    $fails[] = "User::LANGUAGE_PREF is not 'display.language', the key the "
        . 'Preferences dialog stores';
}

$login = (string)file_get_contents(
    $root . '/packages/web/src/Pages/ProcessLogin.php'
);
if (!preg_match(
    '#isLoggedIn\(true\)->isValid\(\)\)\s*\{[^}]*applyLanguagePref\(\);[^}]*return;#s',
    $login
)) {
    $fails[] = 'the remember-me return does not apply the language preference';
}

// The login page has no language list any more: it would only compete with
// the preference. Signed out, the page uses FOG_DEFAULT_LOCALE instead.
if (false !== strpos($login, 'ulang')) {
    $fails[] = 'ProcessLogin still carries the login-page language field';
}
$globals = (string)file_get_contents(
    $root . '/packages/web/src/Base/LoadGlobals.php'
);
if (!preg_match(
    "#if \(!\\\$currentUser->isValid\(\)\s*&& session_status\(\) === PHP_SESSION_ACTIVE\s*\) \{\s*\\\\Initiator::language\(\(string\)self::getSetting\('FOG_DEFAULT_LOCALE'\)\);#",
    $globals
)) {
    $fails[] = 'LoadGlobals does not give a signed-out request '
        . 'FOG_DEFAULT_LOCALE';
}

$route = (string)file_get_contents($root . '/packages/web/src/Router/Route.php');
$handler = $methodBody($route, 'public static function userpref($key)');
if (null === $handler) {
    $fails[] = 'Route::userpref() not found';
} else {
    $check = strpos($handler, '\Initiator::LANGUAGES');
    $store = strpos($handler, '->store(');
    $apply = strpos($handler, 'self::$FOGUser->applyLanguagePref();');
    if (false === $check || false === $store || $check > $store) {
        $fails[] = 'userpref() does not refuse an unknown language before '
            . 'storing it';
    }
    if (false === $apply || false === $store || $apply < $store) {
        $fails[] = 'userpref() does not put a saved language into the '
            . 'session after the store succeeds';
    }
    // An administrator impersonating someone stores the TARGET's language;
    // it must not land in the administrator's own session.
    if (!preg_match(
        '#Identity::impersonatedUserID\(\)\s*<\s*1\)\s*\{\s*self::\$FOGUser->applyLanguagePref\(\);#',
        $handler
    )) {
        $fails[] = 'userpref() writes the language into the session while '
            . 'impersonating';
    }
}

if ($fails) {
    foreach ($fails as $f) {
        echo "FAIL: $f\n";
    }
    exit(1);
}
echo "PASS: the language preference reaches the session at sign-in, at "
    . "remember-me, and on save\n";
exit(0);
