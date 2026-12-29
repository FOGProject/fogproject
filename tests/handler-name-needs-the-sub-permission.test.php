<?php
/**
 * A request that names a handler needs the permission of its sub.
 *
 * The page dispatcher accepts sub=fooPost and sub=fooAjax: the method exists,
 * so it runs. The permission map holds only "foo". The full name missed the
 * map and got the default answer, which is "edit" for any POST. So a user
 * with only that permission reached a handler that needs more.
 *
 * This test reads every page class and compares both spellings.
 *
 * Usage: php tests/handler-name-needs-the-sub-permission.test.php
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

use FOG\Auth\Authorization;

FogTestHarness::boot('handler-name-needs-the-sub-permission');
FogTestHarness::fakeDb();
$t = new FogChecks();

$seen = 0;
$wrong = [];
foreach (glob(dirname(__DIR__) . '/packages/web/src/Pages/*.php') as $file) {
    $class = 'FOG\\Pages\\' . basename($file, '.php');
    $ref = new \ReflectionClass($class);
    if ($ref->isAbstract() || !$ref->hasProperty('node')) {
        continue;
    }
    $node = strtolower((string)($ref->getDefaultProperties()['node'] ?? ''));
    if ('' === $node) {
        continue;
    }
    foreach ($ref->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
        if ($method->isStatic() || 1 !== preg_match('/^(.+)(Post|Ajax)$/', $method->getName(), $m)) {
            continue;
        }
        foreach ([true, false] as $isPost) {
            $seen++;
            $want = Authorization::resolvePagePermission($node, $m[1], $isPost);
            foreach ([$m[0], strtoupper($m[0])] as $name) {
                $got = Authorization::resolvePagePermission($node, $name, $isPost);
                if ($got !== $want) {
                    $wrong["$node $m[0] " . ($isPost ? 'POST' : 'GET')] = "$got, needs $want";
                }
            }
        }
    }
}
foreach ($wrong as $what => $how) {
    fwrite(STDERR, "$what: $how\n");
}
$t->check('the page classes have handlers to compare', $seen > 100);
$t->check('every handler name needs the permission of its sub', [] === $wrong);
// The dispatcher reads the method in any case, so the permission must too.
foreach (['POST', 'post', 'Post'] as $method) {
    $_SERVER['REQUEST_METHOD'] = $method;
    $t->check(
        "the method $method: edit needs the edit permission",
        'host.edit' === Authorization::resolvePagePermission('host', 'edit')
    );
}
$_SERVER['REQUEST_METHOD'] = 'GET';
$t->check(
    'the method GET: edit needs the view permission',
    'host.view' === Authorization::resolvePagePermission('host', 'edit')
);
$t->finish();
