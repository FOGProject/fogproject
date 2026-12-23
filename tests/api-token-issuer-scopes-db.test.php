<?php
/**
 * A token with no scope list, issued for another user by a user without full
 * access, stores the issuer's permissions as its scopes.
 *
 * So a permission that the owner gains later does not reach the token. The
 * roles are real rows, and Authorization reads them from the database.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/api-token-issuer-scopes-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Auth\TokenScope;
use FOG\Items\APIToken;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP token issuer scopes: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('token_issuer');
$t = new FogChecks();

// User 1 has full access, 2 is the issuer, 3 the owner. The issuer holds one
// permission of a node this server does not have.
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'issuer', 'x'), (3, 'owner', 'x')");
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (1,'full'),(2,'issuer'),(3,'owner'),(4,'later')");
$pdo->exec(
    "INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1,'*'),(2,'host.*'),(2,'apitoken.create'),"
    . "(2,'zzgone.view'),(3,'host.view'),(4,'host.edit'),(4,'user.edit')"
);
$pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (1,1),(2,2),(3,3)');
$fresh = static function () {
    FogTestHarness::setStatic('Authorization', '_permCache', []);
    TokenScope::clear();
};
$stored = static function ($name) use ($pdo) {
    $row = $pdo->prepare('SELECT `atScopes` FROM `apiTokens` WHERE `atName` = ?');
    $row->execute([$name]);
    return $row->fetchColumn();
};

$fresh();
$token = APIToken::generate(3, 'by-issuer', null, null, 2);
$t->check('a token for another user is issued, got ' . json_encode(is_string($token)), is_string($token) && 0 === strpos($token, APIToken::PREFIX));
$t->check(
    'it stores the issuer\'s permissions, without the one that is no scope, got ' . json_encode($stored('by-issuer')),
    ['apitoken.create', 'host.*'] === json_decode((string)$stored('by-issuer'), true)
);
APIToken::generate(3, 'by-admin', null, null, 1);
$t->check('a token issued with full access stores no list', null === APIToken::decodeScopes($stored('by-admin')));
APIToken::generate(2, 'own', null, null, 2);
$t->check('a token for yourself stores no list', null === APIToken::decodeScopes($stored('own')));
APIToken::generate(3, 'listed', ['host.view'], null, 2);
$t->check('a list that was sent is kept', '["host.view"]' === $stored('listed'));

// The owner is promoted: the token gains only what its issuer held.
$pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (4,3)');
$fresh();
$t->check('premise: the owner holds the new permissions', Authorization::covers(Authorization::getPermissions(3), 'user.edit'));
TokenScope::bind(3, json_decode((string)$stored('by-issuer'), true));
$perms = Authorization::getPermissions(3);
$t->check(
    'the token does not follow the promotion past its issuer, got ' . json_encode($perms),
    Authorization::covers($perms, 'host.view')
    && Authorization::covers($perms, 'host.edit')
    && !Authorization::covers($perms, 'user.edit')
);
$fresh();

$t->finish();
