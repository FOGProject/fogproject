<?php
/**
 * A create response carries the saved entity under 'object' (#2254).
 *
 * FOGPagePost::attachCreatedObject() serializes the saved entity through
 * Route::getter(). It used to name the router class from the page's hook
 * payload key. The iPXE pages pass 'Ipxe', which the router knows as a
 * different model (FOG\Items\Ipxe), so getter() returned null and every
 * iPXE create and Clone answered with no object. Clone needs the new id to
 * open the copy, so the page stayed on the original.
 *
 * DB-free.
 *
 * Usage: php tests/create-response-object.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGPagePost;
use FOG\Items\PXEMenuOptions;
use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('create-response-object');
$db = FogTestHarness::fakeDb();
$db->pdo->rowCount = 1;
$db->pdo->countValue = 1;

$admin = (new User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

$failures = [];
$checks = 0;
$check = function ($name, $ok) use (&$failures, &$checks) {
    $checks++;
    if (!$ok) {
        $failures[] = $name;
    }
};

$attach = new \ReflectionMethod(FOGPagePost::class, 'attachCreatedObject');
$attach->setAccessible(true);

// A saved menu item, as Clone returns it.
$item = (new PXEMenuOptions())
    ->set('id', 42)
    ->set('name', 'fog.memtest_copy');
$msg = json_encode(['msg' => 'Menu cloned!', 'title' => 'Done']);
$out = json_decode($attach->invoke(null, $msg, $item), true);

$check(
    'a menu item create answers with its object',
    isset($out['object']) && is_array($out['object'])
);
$check(
    'the object carries the new id, for Clone to open it',
    42 === (int)($out['object']['id'] ?? 0)
);
$check(
    'the message is kept',
    'Menu cloned!' === ($out['msg'] ?? null)
);

// A new user. The Create New window on a Site page reads object.id to add the
// user to the site. The answer must not carry the sign-in secrets.
$user = (new User())->set('id', 43)->set('name', 'new-user')
    ->set('password', 'the-password-hash')->set('token', 'the-api-token');
$out = $attach->invoke(null, json_encode(['msg' => 'User added!']), $user);
$check(
    'a user create answers with the new id',
    43 === (int)(json_decode($out, true)['object']['id'] ?? 0)
);
$check(
    'without the password or the token',
    false === strpos($out, 'the-password-hash') && false === strpos($out, 'the-api-token')
);
$source = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Pages/UserManagement.php'
);
$check(
    'the user page adds it',
    1 === preg_match('/USER_ADD_FAIL.*?attachCreatedObject\(\$msg, \$User\)/s', $source)
);

// A failed create is answered as it was built: no object.
$err = json_encode(['error' => 'nope', 'title' => 'Fail']);
$check(
    'an error response gets no object',
    $err === $attach->invoke(null, $err, $item)
);

if ($failures) {
    fwrite(STDERR, sprintf("FAIL (%d of %d):\n", count($failures), $checks));
    foreach ($failures as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    FogTestHarness::verdict(1);
}
fwrite(STDERR, "ok  $checks checks passed\n");
FogTestHarness::verdict(0);
