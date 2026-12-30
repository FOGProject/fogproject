<?php
/**
 * Every tag on a user edit input names what the input writes (#2748 slice 4c).
 *
 * The ratchet (edit-field-ratchet.test.php) proves each edit input carries a
 * declaration. It cannot prove a declaration is TRUE. This test proves it
 * against a real server, through the real page, one ELEMENT at a time:
 *
 * - General: the form as rendered writes nothing; user, display and apionly
 *   write exactly their columns. returnlocal is declared `authsource`: ticked,
 *   it clears the auth source and writes exactly uAuthSource. The read-only
 *   authsource display opts out and writes nothing;
 * - API: apienabled is declared `api` and writes exactly uAllowAPI. The
 *   apitoken box opts out as a secret and writes only uAPIToken;
 * - Password: password and password_name opt out. password writes only
 *   uPass. password_name is the confirm box and is never read: the stored
 *   hash is the password input's, whatever the confirm box holds;
 * - a stale baseline is refused with a 409 that writes nothing, on General,
 *   on General's returnlocal, and on API. No 409 body holds the stored
 *   password hash, the plaintext API token, or its base64 (the form shows the
 *   token as base64).
 *
 * The handlers read no write before save() on the General, Password and API
 * tabs (userGeneralPost, userChangePWPost, userAPIPost only set values). The
 * Site tab's siteTabPost deletes and inserts its membership rows before the
 * User is saved (FOGPagePost::siteTabPost); it has no column that could go
 * stale.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it,
 * as every database test does. It makes its own scratch database,
 * fog_editfield_user_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/edit-field-user-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP edit field user DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('user');
$t = new FogChecks();

/**
 * The real user page, stubbed as EfdPageStub says.
 */
class EfuPage extends \FOG\Pages\UserManagement
{
    use EfdPageStub;
}

// The stored password hash and the plaintext API token: the values no 409 may
// show.
// The three question marks and three greater-than signs put a '/' and a '+'
// in the token's base64, the two characters a base64 echo carries and a JSON
// encoder escapes (a '/' as '\/').
const EFU_TOKEN = 'eftoken???>>>plaintext1234567890';
// The token another admin sets in the API conflict case.
const EFU_OTHER_TOKEN = 'efothertokenplaintext0987';
$efuHash = \FOG\Items\User::generateHash('efseedpassword1');
$efuOtherHash = \FOG\Items\User::generateHash('efotheradminpass1');
$secrets = [
    $efuHash, EFU_TOKEN, base64_encode(EFU_TOKEN),
    EFU_OTHER_TOKEN, base64_encode(EFU_OTHER_TOKEN), base64_encode('efmytokenvalue'), 'efmytokenvalue',
    // A fixed value with the two characters, whatever the token's base64 is.
    'efS3cr3t/with+slash/and+plus==',
    // Any password hash the model stores starts with one of these.
    '$2y$', '$2b$', '$argon2'
];
$t->check(
    'premise: the token\'s base64 holds a "/" and a "+"',
    false !== strpos(base64_encode(EFU_TOKEN), '/') && false !== strpos(base64_encode(EFU_TOKEN), '+')
);

/**
 * Seed user 1, the edited user (it is also the signed-in user).
 *
 * @param \PDO   $pdo        the connection
 * @param string $authSource the auth source ('' for a local account)
 * @param int    $apiOnly    the API-only flag
 * @param int    $api        the legacy API flag
 *
 * @return void
 */
function efuSeed(\PDO $pdo, $authSource, $apiOnly, $api)
{
    global $efuHash;
    efdClear($pdo, ['users']);
    $q = $pdo->prepare(
        'INSERT INTO `users` (`uId`, `uName`, `uPass`, `uDisplay`, `uAllowAPI`, `uAPIToken`, `uAuthSource`, `uAPIOnly`)'
        . " VALUES (1, 'efuser', ?, 'original display', ?, ?, ?, ?)"
    );
    // The token is stored as its hash (#3169).
    $q->execute([$efuHash, $api, 'sha256:' . hash('sha256', EFU_TOKEN), $authSource, $apiOnly]);
    // The administrator guard fires the first two, and a turn-on of API access
    // the third (#4226). The first firing on an empty database records the
    // name, and that is no write of the edit.
    $pdo->exec("INSERT IGNORE INTO `hookEvents` (`heName`) VALUES ('USER_TYPE_HOOK'), ('USER_TYPE_VALID'), ('USER_API_LIMIT')");
}

$base = [
    'class' => EfuPage::class,
    'node' => 'user',
    'model' => 'User',
    'optClass' => 'User',
    'table' => 'users',
    'idCol' => 'uId'
];

// ---------------------------------------------------------------------------
// General, an account with an auth source: five elements.
// ---------------------------------------------------------------------------
$general = $base + [
    'label' => 'user general (auth source)',
    'tab' => 'user-general',
    'names' => ['user', 'display', 'apionly', 'authsource', 'returnlocal'],
    'states' => [true],
    'conflictKey' => 'display',
    'conflictInput' => 'display',
    'seed' => function (\PDO $pdo) {
        efuSeed($pdo, 'ldap', 0, 1);
    }
];
efdGeneralChecks($t, $pdo, $general);

// ---------------------------------------------------------------------------
// General, a local account: three elements, and apionly already ticked.
// ---------------------------------------------------------------------------
$local = $base + [
    'label' => 'user general (local)',
    'tab' => 'user-general',
    'names' => ['user', 'display', 'apionly'],
    'states' => [true],
    'conflictKey' => 'display',
    'conflictInput' => 'display',
    'seed' => function (\PDO $pdo) {
        efuSeed($pdo, '', 1, 1);
    }
];
efdGeneralChecks($t, $pdo, $local);

// ---------------------------------------------------------------------------
// API: apienabled declared, apitoken opted out.
// ---------------------------------------------------------------------------
$api = $base + [
    'label' => 'user api',
    'tab' => 'user-api',
    'names' => ['apienabled', 'apitoken'],
    // The form carries the token as base64.
    'known' => ['apitoken' => base64_encode('efnewtokenvalue')],
    // The token is the one stale column on this tab that is not a bare flag.
    // The other admin sets a new token; this user posts another. apitoken
    // opts out, so no declaration names the column and the page reports no
    // conflicting input for it.
    'conflictKey' => 'token',
    'conflictInput' => 'apitoken',
    'conflictOther' => EFU_OTHER_TOKEN,
    'conflictMine' => base64_encode('efmytokenvalue'),
    'conflictChecked' => true,
    'seed' => function (\PDO $pdo, $checked) {
        efuSeed($pdo, '', 0, (int)$checked);
    }
];
efdGeneralChecks($t, $pdo, $api);

// ---------------------------------------------------------------------------
// Password: password writes only uPass. password_name is never read.
// ---------------------------------------------------------------------------
$pwTab = $base + [
    'label' => 'user password',
    'tab' => 'user-changepw',
    'seed' => function (\PDO $pdo) {
        efuSeed($pdo, '', 0, 1);
    }
];
($pwTab['seed'])($pdo, true);
$form = efdGeneralForm($pwTab);
$t->check('user password: the page has a Password form', null !== $form);
$rows = null === $form ? [] : efdElements($form);
$names = array_column($rows, 'name');
sort($names);
$t->check('user password: the form posts exactly [password,password_name] [' . implode(',', $names) . ']', ['password', 'password_name'] === $names);
$map = efdKeys('User');
foreach ($rows as $r) {
    $t->check(
        "user password: {$r['name']} opts out and declares nothing",
        $r['el']->hasAttribute('data-fog-no-field') && !$r['el']->hasAttribute('data-fog-field')
    );
}
$newPassword = 'Efd-new-pass-7731';
$confirm = 'Efd-confirm-box-never-read-1';
foreach (['password', 'password_name'] as $name) {
    ($pwTab['seed'])($pdo, true);
    // password writes the column; the confirm box differs from the password in
    // this post, and a valid password is needed for any save, so the confirm
    // box's own write is judged by what the stored hash holds.
    $post = ['password' => $newPassword, 'password_name' => 'password' === $name ? $newPassword : $confirm];
    $run = efdRun($pdo, 'users', 'uId', function () use ($post) {
        return efdPost(EfuPage::class, 'user', 'user-changepw', $post);
    });
    list($status, $error, $changed, $sib) = $run;
    $stored = (string)efdRow($pdo, 'users', 'uId')['uPass'];
    if ('password' === $name) {
        efdOptOutChecks($t, 'user password: changing password', 'User', $name, $map, $run, ['history']);
        $t->check('user password: the stored password is a hash that verifies', password_verify($newPassword, $stored));
    } else {
        // The allowlist says password_name writes nothing. A valid password
        // is needed for any save, so the box is judged by what the stored
        // hash holds, and the entry must still be there.
        $none = efdOptOut('User', 'password_name', $map);
        $t->check(
            'user password: password_name is on the allowlist and writes none',
            null !== $none && [] === $none['columns'] && [] === $none['tables']
        );
        $t->check(
            "user password: a post with another confirm box saves (202) [$status $error]",
            202 === $status
        );
        $t->check(
            'user password: password_name is never read: the hash is the password input\'s, not the confirm box\'s',
            password_verify($newPassword, $stored) && !password_verify($confirm, $stored)
        );
        $t->check(
            'user password: password_name writes nothing the password input does not (only uPass) ['
            . implode(',', $changed) . ']',
            ['uPass'] === $changed
        );
    }
    $t->check(
        "user password: $name writes no other table but the audit row [" . implode(',', $sib) . ']',
        [] === array_diff($sib, ['history'])
    );
}

// ---------------------------------------------------------------------------
// 409 tests. None of their bodies may hold a secret.
// ---------------------------------------------------------------------------
// General, a stale display name.
efdConflictChecks($t, $local, efdStaleConflict($pdo, $local), $secrets);

// General, a stale returnlocal: another admin re-pointed the auth source
// after the page loaded; this user ticks "Return To Local Login". The clear
// is refused, and nothing is written.
$returnLocal = [
    'label' => 'user returnlocal',
    'conflictKey' => 'authsource',
    'conflictInput' => 'returnlocal',
    'conflictOther' => 'oidc',
    'conflictMine' => '1',
    'conflictChecked' => true
] + $general;
$r = efdStaleConflict($pdo, $returnLocal);
efdConflictChecks($t, $returnLocal, $r, $secrets);
$t->check(
    "user returnlocal conflict: the other admin's auth source stays [{$r['after']['uAuthSource']}]",
    'oidc' === $r['after']['uAuthSource']
);

// API, a stale token: the tab that shows the token.
efdConflictChecks($t, $api, efdStaleConflict($pdo, $api), $secrets);

// Password, a stale baseline: the page loads, another admin changes the
// stored password hash, then this user posts a new password. The refusal
// reports the field as a secret with no value, writes nothing, and the body
// holds no plaintext, no hash and no hash prefix.
$pwConflict = $pwTab + [
    'conflictKey' => 'password',
    'conflictInput' => 'password',
    'conflictOther' => $efuOtherHash,
    'conflictMine' => $newPassword,
    'conflictChecked' => true,
    'label' => 'user password'
];
$r = efdStaleConflict($pdo, $pwConflict);
efdConflictChecks(
    $t,
    $pwConflict,
    $r,
    array_merge($secrets, [$newPassword, $confirm])
);
$decoded = (array)json_decode($r['body'], true);
$entries = array_values(array_filter(
    (array)($decoded['conflicts'] ?? []),
    function ($c) {
        return 'password' === ($c['field'] ?? null);
    }
));
$t->check(
    'user password conflict: one conflicts[] entry names the field password',
    1 === count(array_keys(efdConflictFields($r['body']), 'password', true))
);
$t->check(
    'user password conflict: the entry is a secret with no yours and no theirs',
    1 === count($entries) && true === ($entries[0]['secret'] ?? null)
    && !array_key_exists('yours', $entries[0]) && !array_key_exists('theirs', $entries[0])
);
$t->check(
    "user password conflict: uPass is the other admin's hash, unchanged",
    $efuOtherHash === $r['after']['uPass']
);

// ---------------------------------------------------------------------------
// The legacy API token is write-only (#2776): never rendered, an empty or
// blank post keeps it, a typed value replaces it, and a conflict names the
// field with no value.
// ---------------------------------------------------------------------------
efuSeed($pdo, '', 0, 1);
$html = efdRender(EfuPage::class, 'user');
$t->check(
    'token write-only: the page holds neither the token, its base64, nor its stored hash',
    false === strpos($html, EFU_TOKEN) && false === strpos($html, base64_encode(EFU_TOKEN))
        && false === strpos($html, 'sha256:' . hash('sha256', EFU_TOKEN))
);
$tokenInput = efdParse($html)->getElementById('apitoken');
$t->check(
    'token write-only: the input is empty, declared token, and its placeholder says unchanged',
    null !== $tokenInput && '' === $tokenInput->getAttribute('value')
    && 'token' === $tokenInput->getAttribute('data-fog-field')
    && 'Unchanged - use Reset Token to replace' === $tokenInput->getAttribute('placeholder')
);

/**
 * Post the API tab as rendered, with changes, on a fresh fixture.
 *
 * @param \PDO  $pdo   the connection
 * @param array $extra fields that replace the rendered ones
 * @param string|null $other the token another admin sets after the page loaded
 *
 * @return array [status, error, stored uAPIToken, body]
 */
function efuTokenPost(\PDO $pdo, array $extra, $other = null)
{
    global $api;
    efuSeed($pdo, '', 0, 1);
    $stale = efdBaseline(EfuPage::class, 'user');
    if (null !== $other) {
        $pdo->prepare('UPDATE `users` SET `uAPIToken` = ? WHERE `uId` = 1')->execute(['sha256:' . hash('sha256', $other)]);
    }
    $post = $extra + efdDefaults(efdElements(efdGeneralForm($api)));
    $post['fog_base'] = json_encode($stale);
    $GLOBALS['efd_last_body'] = '';
    list($status, $error) = efdPost(EfuPage::class, 'user', 'user-api', efdBrowserPost($post));
    return [$status, $error, (string)efdRow($pdo, 'users', 'uId')['uAPIToken'], (string)$GLOBALS['efd_last_body']];
}

// An empty post, and a post of base64 spaces only, keep the token.
foreach (['empty' => '', 'blank' => base64_encode('   ')] as $label => $blank) {
    list($status, $error, $stored) = efuTokenPost($pdo, ['apitoken' => $blank]);
    $t->check("token write-only: an $label post keeps the stored token [$status $error]", 202 === $status && 'sha256:' . hash('sha256', EFU_TOKEN) === $stored);
}
// A typed value replaces it.
list($status, $error, $stored) = efuTokenPost($pdo, ['apitoken' => base64_encode('efreplacedtoken')]);
$t->check("token write-only: a typed value replaces it [$status $error]", 202 === $status && 'sha256:' . hash('sha256', 'efreplacedtoken') === $stored);
// Two at once: another admin set a new token, this user saves blank.
list($status, $error, $stored) = efuTokenPost($pdo, ['apitoken' => ''], EFU_OTHER_TOKEN);
$t->check(
    "token write-only: a blank save after another admin set a token keeps theirs [$status $error]",
    202 === $status && 'sha256:' . hash('sha256', EFU_OTHER_TOKEN) === $stored
);
// No failed-save case other than the 409 below: userAPIPost() only sets two
// values and never throws, so a refused save here is a conflict.
// The other way round: a typed value over a changed token is a 409 that names
// the field and carries no value.
list($status, $error, $stored, $body) = efuTokenPost($pdo, ['apitoken' => base64_encode('efmytokenvalue')], EFU_OTHER_TOKEN);
$t->check("token write-only conflict: 409, the other admin's token stays [$status $error]", 409 === $status && 'sha256:' . hash('sha256', EFU_OTHER_TOKEN) === $stored);
$decoded = (array)json_decode($body, true);
$entries = array_values(array_filter(
    (array)($decoded['conflicts'] ?? []),
    function ($c) {
        return 'token' === ($c['field'] ?? null);
    }
));
$t->check(
    'token write-only conflict: one entry names token, a secret with no yours and no theirs',
    1 === count($entries) && true === ($entries[0]['secret'] ?? null)
    && !array_key_exists('yours', $entries[0]) && !array_key_exists('theirs', $entries[0])
);
foreach ($secrets as $secret) {
    $t->check("token write-only conflict: the body does not hold '$secret'", false === strpos($body, $secret));
}

$t->finish();
