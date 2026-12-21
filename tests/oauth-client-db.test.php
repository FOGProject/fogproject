<?php
/**
 * OAuth client model and request-time checks (ADR 0054 D3, D4, D6), against a
 * real database.
 *
 * WHAT IS PINNED, and the failure each one catches:
 *
 *  1. checkClientScopes() refuses NULL, '*' and every scope that equals or
 *     lies under apitoken, oauthclient, user, usergroup or role, and still
 *     applies the owner and issuer rules. A client that could hold one could
 *     mint a credential or change who holds a permission.
 *  2. create() binds only an API-only user, stores a SHA-256 hash and never
 *     the secret, and shows the secret once.
 *  3. authenticate() answers null for an unknown id, a wrong secret, a
 *     disabled client, a user who is not API-only and an id that differs only
 *     in case. Every path runs one client query and one user query, so
 *     the unknown-id path costs what a real one does.
 *  4. Disable, delete and rotate are each ONE transaction: when the token
 *     update fails, the client row is unchanged. Each also ends every token the
 *     client issued.
 *  5. APIToken::lookup() refuses a client-issued token whose client is
 *     missing or disabled or whose owner is no longer API-only, even when the
 *     transaction never ran. A token with no client is untouched.
 *  6. TokenScope's client flag is request-scoped: bind() sets it, clear()
 *     resets it, and a question about another user is not this token's.
 *  7. Authorization::can() refuses a write on the credential-management
 *     nodes to a client token, whatever its scopes, and only to a client
 *     token.
 *  8. A user delete removes the user's clients and, through the foreign key,
 *     their tokens.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/oauth-client-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Auth\TokenScope;
use FOG\Items\APIToken;
use FOG\Items\OAuthClient;
use FOG\Items\User;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP oauth client db: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/directory-db-connect.php';

/**
 * The application's connection, recording every statement it prepares, so a
 * test can count which tables a call read.
 */
class OcRecordingPdo extends \PDO
{
    /** @var array */
    public $sql = [];

    #[\ReturnTypeWillChange]
    public function prepare($query, $options = [])
    {
        $this->sql[] = (string)$query;
        return parent::prepare($query, $options);
    }
}

FogTestHarness::boot('oauth-client-db');
$database = wsafeSetup();
$admin = wsafePdo($database);
putenv('FOG_DIRECTORY_TEST_DB=' . $database);
// The connection the application uses, so its Com_select counter is the one
// authenticate() moves.
$pdo = new OcRecordingPdo(
    rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';')
        . ';dbname=' . $database . ';charset=utf8',
    false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER'),
    false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS'),
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false]
);
directoryTestBindPdodb($pdo);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

$t = new FogChecks();

// The foreign keys the manifest tables do not carry: the schema-constraints
// map, group 18, applied as the reconciler applies them.
$map = require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php';
$applied = 0;
foreach ($map as $rel) {
    // Group 18 also holds other steps' keys (the software snapin keys,
    // #2793); this test needs the two OAuth ones.
    if (18 !== ($rel['group'] ?? 0)
        || !in_array($rel['child'], ['oauthClients', 'apiTokens'], true)
    ) {
        continue;
    }
    $admin->exec(
        sprintf(
            'ALTER TABLE `%s` ADD CONSTRAINT `fk_%s_%s` FOREIGN KEY (`%s`) '
            . 'REFERENCES `%s` (`%s`) ON DELETE %s',
            $rel['child'],
            $rel['child'],
            $rel['column'],
            $rel['column'],
            $rel['parent'],
            $rel['pcolumn'],
            $rel['action']
        )
    );
    $applied++;
}
$t->check('the map declares the two OAuth group 18 foreign keys', 2 === $applied);

// Users: 10 is API-only, 11 is the issuing administrator, 12 is an ordinary
// account. Roles: 10 holds host.* and image.view, 11 holds '*'.
$admin->exec(
    "INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAllowAPI`, `uAPIOnly`) VALUES "
    . "(10, 'machine', 'x', 1, 1), (11, 'issuer', 'x', 1, 0), (12, 'person', 'x', 1, 0)"
);
$admin->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (10, 'machine-role'), (11, 'admin-role')");
$admin->exec(
    "INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES "
    . "(10, 'host.*'), (10, 'image.view'), (10, 'user.edit'), (11, '*')"
);
$admin->exec(
    "INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (10, 10), (11, 11)"
);
Authorization::resetCache();
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(11));

$reset = static function () {
    Authorization::resetCache();
    TokenScope::clear();
};
$count = static function ($sql) use ($admin) {
    return (int)$admin->query($sql)->fetchColumn();
};
// A storage-zone time $seconds from now, the form lookup() compares.
$future = static function ($seconds) {
    return date('Y-m-d H:i:s', strtotime(APIToken::storageNow()) + $seconds);
};
// How many times the statements recorded since $from read a table.
$reads = static function ($from, $table) use ($pdo) {
    $n = 0;
    foreach (array_slice($pdo->sql, $from) as $sql) {
        if (false !== stripos($sql, 'FROM `' . $table . '`')) {
            $n++;
        }
    }
    return $n;
};

// ---------------------------------------------------------------------------
// 1. checkClientScopes(): NULL, the exclusions, the owner and issuer rules.
// ---------------------------------------------------------------------------
$check = static function ($scopes, $issuer = 11) {
    return APIToken::checkClientScopes(10, $scopes, $issuer);
};
$t->check('NULL scopes are refused', APIToken::INVALID_SCOPE === $check(null));
$t->check('an empty list is refused', APIToken::INVALID_SCOPE === $check([]));
foreach (
    [
        '*', 'apitoken.create', 'apitoken.*', 'oauthclient.view', 'oauthclient.edit',
        'user.view', 'user.edit', 'user.*', 'usergroup.edit', 'usergroup.view',
        'role.edit', 'role.*', 'USER.EDIT', ' usergroup.delete '
    ] as $scope
) {
    $t->check(
        "scope '$scope' is excluded",
        APIToken::SCOPE_EXCLUDED === $check([$scope])
    );
}
$t->check(
    'an excluded scope beside a good one is refused',
    APIToken::SCOPE_EXCLUDED === $check(['host.view', 'user.edit'])
);
$t->check("'host.view' is allowed", null === $check(['host.view']));
$t->check("'image.view' is allowed", null === $check(['image.view', 'host.edit']));
$t->check(
    "'userx.view' is not under 'user' (a prefix of letters is not a node)",
    APIToken::SCOPE_EXCLUDED !== $check(['userx.view'])
);
$t->check(
    'a scope the owner does not hold is refused',
    APIToken::SCOPE_NOT_HELD === $check(['snapin.view'])
);
// The issuer rule: user 12 holds nothing, so it cannot hand over host.view.
$t->check(
    'a scope the issuer does not hold is refused',
    APIToken::SCOPE_NOT_HELD === $check(['host.view'], 12)
);
$t->check('an unparseable scope is refused', APIToken::INVALID_SCOPE === $check(['nonode.view']));

// ---------------------------------------------------------------------------
// 2. create().
// ---------------------------------------------------------------------------
$t->check(
    'a user who is not API-only is refused',
    OAuthClient::NOT_API_ONLY === OAuthClient::create(12, 'c', ['host.view'], 11)
);
$t->check(
    'a missing user is refused',
    OAuthClient::NOT_API_ONLY === OAuthClient::create(999, 'c', ['host.view'], 11)
);
$t->check(
    'an excluded scope is refused at create',
    APIToken::SCOPE_EXCLUDED === OAuthClient::create(10, 'c', ['usergroup.edit'], 11)
);
$t->check('an empty name is refused', false === OAuthClient::create(10, ' ', ['host.view'], 11));
$t->check('no row was written by the refusals', 0 === $count('SELECT COUNT(*) FROM `oauthClients`'));

$made = OAuthClient::create(10, 'backup', ['host.view', 'image.view'], 11);
$t->check('a client is created', is_array($made));
$secret = (string)($made['secret'] ?? '');
$cid = (string)($made['clientID'] ?? '');
$t->check('the id has the prefix', 0 === strpos($cid, OAuthClient::ID_PREFIX));
$t->check('the secret is 43 base64url characters', 1 === preg_match('/^[A-Za-z0-9_-]{43}$/', $secret));
$row = $admin->query('SELECT * FROM `oauthClients`')->fetch(\PDO::FETCH_ASSOC);
$t->check('the stored hash is the SHA-256 of the secret', hash('sha256', $secret) === $row['ocSecretHash']);
$t->check('the secret is not in the row', false === strpos(json_encode($row), $secret));
$t->check(
    'the secret is not in the audit log',
    0 === $count("SELECT COUNT(*) FROM `auditLog` WHERE CONCAT_WS(' ', `alType`, `alText`, `alSubjectLabel`) LIKE '%" . $secret . "%'")
);
$t->check('the scopes are stored as a JSON list', '["host.view","image.view"]' === $row['ocScopes']);
$t->check('a client audit row was written', 1 <= $count("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'oauthclient.created'"));
$t->check('ocLastUsed starts NULL', null === $row['ocLastUsed']);
$client = $made['client'];
$ocid = (int)$client->get('id');
// D4: createdBy is the issuer (user 11), by the id passed in, not the user the
// client was created for (10) and not by whoever the session global names.
// User 12 is the session here.
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(12));
$byOther = OAuthClient::create(10, 'by-issuer', ['host.view'], 11);
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(11));
$t->check(
    'createdBy is the issuing user, not the session user',
    is_array($byOther)
        && 'issuer' === (string)$admin->query('SELECT `ocCreatedBy` FROM `oauthClients` WHERE `ocID` = ' . (int)$byOther['client']->get('id'))->fetchColumn()
);
$admin->exec('DELETE FROM `oauthClients` WHERE `ocName` = \'by-issuer\'');

// ---------------------------------------------------------------------------
// 3. authenticate().
// ---------------------------------------------------------------------------
$t->check('the right id and secret authenticate', null !== OAuthClient::authenticate($cid, $secret));
$t->check('a wrong secret is refused', null === OAuthClient::authenticate($cid, $secret . 'x'));
$t->check('an empty secret is refused', null === OAuthClient::authenticate($cid, ''));
$t->check('an unknown id is refused', null === OAuthClient::authenticate('fogc_unknown', $secret));
$t->check('an empty id is refused', null === OAuthClient::authenticate('', $secret));
$t->check(
    'an id that differs only in case is refused',
    null === OAuthClient::authenticate(strtoupper($cid), $secret)
);
// D4: every path loads the client by id and loads one user. An unknown id
// loads the dummy user, so neither query shows whether the id exists.
foreach (
    [
        'a known id' => [$cid, $secret],
        'an unknown id' => ['fogc_unknown', $secret],
        'a wrong secret' => [$cid, 'wrong']
    ] as $label => $args
) {
    $mark = count($pdo->sql);
    OAuthClient::authenticate($args[0], $args[1]);
    $t->check(
        "$label reads oauthClients once and users once",
        1 === $reads($mark, 'oauthClients') && 1 === $reads($mark, 'users')
    );
}
$admin->exec('UPDATE `users` SET `uAPIOnly` = 0 WHERE `uId` = 10');
$t->check('a bound user who is no longer API-only is refused', null === OAuthClient::authenticate($cid, $secret));
$admin->exec('UPDATE `users` SET `uAPIOnly` = 1 WHERE `uId` = 10');
$admin->exec('UPDATE `oauthClients` SET `ocEnabled` = 0 WHERE `ocID` = ' . $ocid);
$t->check('a disabled client is refused', null === OAuthClient::authenticate($cid, $secret));
$admin->exec('UPDATE `oauthClients` SET `ocEnabled` = 1 WHERE `ocID` = ' . $ocid);
$t->check('re-enabled, it authenticates again', null !== OAuthClient::authenticate($cid, $secret));

// Issue two tokens the way the endpoint does.
$issue = static function () use ($ocid, $future) {
    return APIToken::issueForClient(
        new OAuthClient($ocid),
        ['host.view'],
        $future(3600)
    );
};
$tokA = $issue();
$tokB = $issue();
$t->check('issueForClient returns two distinct tokens', is_string($tokA) && is_string($tokB) && $tokA !== $tokB);
$t->check(
    'the tokens are named for the client and carry atClientID',
    2 === $count("SELECT COUNT(*) FROM `apiTokens` WHERE `atClientID` = $ocid AND `atName` = 'oauth:$cid'")
);
$reason = null;
$t->check('a fresh client token passes lookup()', null !== APIToken::lookup($tokA, $reason));

// ---------------------------------------------------------------------------
// 4. One transaction each, and each ends the issued tokens.
// ---------------------------------------------------------------------------
$trigger = static function ($on) use ($admin) {
    $admin->exec('DROP TRIGGER IF EXISTS `oc_fail`');
    if ($on) {
        $admin->exec(
            'CREATE TRIGGER `oc_fail` BEFORE UPDATE ON `apiTokens` FOR EACH ROW '
            . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced'"
        );
    }
};
$enabledTokens = static function () use ($count, $ocid) {
    return $count("SELECT COUNT(*) FROM `apiTokens` WHERE `atClientID` = $ocid AND `atEnabled` = 1");
};
$trigger(true);
$t->check('setEnabled(false) reports failure when the token update fails', false === (new OAuthClient($ocid))->setEnabled(false));
$t->check('...and the client is still enabled (rolled back)', 1 === $count("SELECT `ocEnabled` FROM `oauthClients` WHERE `ocID` = $ocid"));
$oldHash = $count("SELECT COUNT(*) FROM `oauthClients` WHERE `ocSecretHash` = '" . hash('sha256', $secret) . "'");
$t->check('rotate() reports failure when the token update fails', false === (new OAuthClient($ocid))->rotate());
$t->check(
    '...and the old secret is still the stored one (rolled back)',
    1 === $oldHash && null !== OAuthClient::authenticate($cid, $secret)
);
$t->check('revoke() reports failure when the token update fails', false === (new OAuthClient($ocid))->revoke());
$t->check('...and the client still exists (rolled back)', 1 === $count("SELECT COUNT(*) FROM `oauthClients` WHERE `ocID` = $ocid"));
// U2: the delete is recorded after the transaction, so a rollback leaves no row.
$t->check('...and no delete audit row was written for the delete that rolled back', 0 === $count("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'oauthclient.deleted'"));
$trigger(false);
$t->check('two tokens are still enabled after the failed attempts', 2 === $enabledTokens());

$t->check('setEnabled(false) works', true === (new OAuthClient($ocid))->setEnabled(false));
$t->check('...the client is disabled', 0 === $count("SELECT `ocEnabled` FROM `oauthClients` WHERE `ocID` = $ocid"));
$t->check('...and every issued token is disabled with it', 0 === $enabledTokens());
$t->check('...so lookup() refuses the token', null === APIToken::lookup($tokA, $reason));
$t->check('setEnabled(true) works', true === (new OAuthClient($ocid))->setEnabled(true));
$t->check('...and does not re-enable the issued tokens', 0 === $enabledTokens());
$t->check('setEnabled to the same value changes nothing', false === (new OAuthClient($ocid))->setEnabled(true));

$tokC = $issue();
$t->check('a token issued after re-enabling works', null !== APIToken::lookup($tokC, $reason));
$new = (new OAuthClient($ocid))->rotate();
$t->check('rotate() returns a new secret', is_string($new) && $new !== $secret && 43 === strlen($new));
$t->check('the old secret stops working', null === OAuthClient::authenticate($cid, $secret));
$t->check('the new secret works', null !== OAuthClient::authenticate($cid, $new));
$t->check('rotate() disabled the token issued before it', 0 === $enabledTokens() && null === APIToken::lookup($tokC, $reason));
$secret = $new;

// ---------------------------------------------------------------------------
// 5. The lookup() net, with the transactions skipped.
// ---------------------------------------------------------------------------
$tokD = $issue();
$t->check('a new token works', null !== APIToken::lookup($tokD, $reason));
$admin->exec('UPDATE `oauthClients` SET `ocEnabled` = 0 WHERE `ocID` = ' . $ocid);
$t->check(
    'a disabled client ends its token even when the token row is still enabled',
    1 === $enabledTokens() && null === APIToken::lookup($tokD, $reason) && 'invalid' === $reason
);
$admin->exec('UPDATE `oauthClients` SET `ocEnabled` = 1 WHERE `ocID` = ' . $ocid);
$t->check('the client enabled again, the token works again', null !== APIToken::lookup($tokD, $reason));
$admin->exec('UPDATE `users` SET `uAPIOnly` = 0 WHERE `uId` = 10');
$t->check(
    'an owner who is no longer API-only ends the token',
    null === APIToken::lookup($tokD, $reason) && 'invalid' === $reason
);
// A token a person minted for the same account is untouched by that rule.
$personal = APIToken::generate(10, 'personal', ['host.view'], null, 11);
$t->check('a token with no client still works for a non-API-only owner', null !== APIToken::lookup((string)$personal, $reason));
$admin->exec('UPDATE `users` SET `uAPIOnly` = 1 WHERE `uId` = 10');
$t->check('the owner API-only again, the token works', null !== APIToken::lookup($tokD, $reason));
// The cascade is skipped by dropping the named foreign key in this throwaway
// database and putting it back, not by a session switch that would also skip
// every other key the next statement touches.
$admin->exec('ALTER TABLE `apiTokens` DROP FOREIGN KEY `fk_apiTokens_atClientID`');
$admin->exec('DELETE FROM `oauthClients` WHERE `ocID` = ' . $ocid);
$t->check(
    'a missing client ends its token (the cascade was skipped)',
    1 <= $count("SELECT COUNT(*) FROM `apiTokens` WHERE `atClientID` = $ocid")
        && null === APIToken::lookup($tokD, $reason)
);
$admin->exec('DELETE FROM `apiTokens` WHERE `atClientID` IS NOT NULL');
$admin->exec(
    'ALTER TABLE `apiTokens` ADD CONSTRAINT `fk_apiTokens_atClientID` FOREIGN KEY (`atClientID`) '
    . 'REFERENCES `oauthClients` (`ocID`) ON DELETE CASCADE'
);
$t->check(
    'the foreign key is back',
    1 === $count("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'fk_apiTokens_atClientID'")
);

// ---------------------------------------------------------------------------
// 6. TokenScope's flag.
// ---------------------------------------------------------------------------
$reset();
$t->check('no flag with nothing bound', false === TokenScope::isClientToken());
TokenScope::bind(10, ['host.*'], false);
$t->check('a bound person token has no flag', false === TokenScope::isClientToken());
TokenScope::bind(10, ['host.*'], true);
$t->check('a bound client token has the flag', true === TokenScope::isClientToken());
$t->check('the flag answers for the bound owner', true === TokenScope::isClientToken(10));
$t->check('the flag does not answer for another user', false === TokenScope::isClientToken(11));
TokenScope::bind(10, ['host.*']);
$t->check('bind() without the argument clears the flag', false === TokenScope::isClientToken());
TokenScope::bind(10, ['host.*'], true);
TokenScope::clear();
$t->check('clear() resets the flag', false === TokenScope::isClientToken());
// isClientToken() also needs a bound token, so the stored flag is read
// directly: a clear() that left it set would carry into the next bind().
$flag = new \ReflectionProperty(TokenScope::class, '_client');
$flag->setAccessible(true);
$t->check('clear() resets the stored flag itself', false === $flag->getValue());

// ---------------------------------------------------------------------------
// 7. Authorization::can().
// ---------------------------------------------------------------------------
// User 13 holds '*' through its role, so only the flag can refuse.
$admin->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAllowAPI`, `uAPIOnly`) VALUES (13, 'wide', 'x', 1, 1)");
$admin->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (11, 13)');
$reset();
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(13));
$writes = [
    'apitoken.create', 'apitoken.edit', 'apitoken.delete', 'oauthclient.create',
    'oauthclient.edit', 'oauthclient.delete', 'user.create', 'user.edit',
    'user.delete', 'user.export', 'usergroup.create', 'usergroup.edit',
    'usergroup.delete', 'role.create', 'role.edit', 'role.delete'
];
foreach ($writes as $perm) {
    $t->check("without the flag a '*' user may $perm", true === Authorization::can($perm));
}
// A hand-edited scope list of '*' and one of 'user.*' narrow nothing here.
foreach ([null, ['*'], ['user.*', 'apitoken.*', 'role.*', 'usergroup.*']] as $scopes) {
    $reset();
    TokenScope::bind(13, $scopes, true);
    $label = null === $scopes ? 'NULL' : implode(',', $scopes);
    foreach ($writes as $perm) {
        $t->check("a client token with scopes [$label] is refused $perm", false === Authorization::can($perm));
    }
    // Reads are not in the runtime deny: the create rule keeps a scope under
    // these nodes off a client, so a stored list that reaches them was edited
    // by hand, and only its writes are the credential risk.
    $t->check("a client token with scopes [$label] may still read users", true === Authorization::can('user.view'));
    if (null === $scopes || ['*'] === $scopes) {
        $t->check("a client token with scopes [$label] keeps host.edit", true === Authorization::can('host.edit'));
    }
}
$reset();
TokenScope::bind(13, ['*'], false);
$t->check('a person token with scope * may still user.edit', true === Authorization::can('user.edit'));
$reset();
TokenScope::bind(13, ['*'], true);
$t->check('another user is not refused by this request\'s client flag', true === Authorization::can('user.edit', 11));
$reset();
$t->check('the registry names the oauthclient node', ['view', 'create', 'edit', 'delete'] === (Authorization::registry()['oauthclient'] ?? null));

// ---------------------------------------------------------------------------
// 8. A user delete removes the user's clients and their tokens.
// ---------------------------------------------------------------------------
$made2 = OAuthClient::create(10, 'second', ['host.view'], 11);
$oc2 = (int)$made2['client']->get('id');
APIToken::issueForClient(new OAuthClient($oc2), ['host.view'], $future(600));
$t->check('a second client and its token exist', 1 === $count("SELECT COUNT(*) FROM `apiTokens` WHERE `atClientID` = $oc2"));
$remove = new \ReflectionMethod('FOG\Router\RouteEntityDelete', '_removeItemsFor');
$remove->setAccessible(true);
$items = $remove->invoke(null, 'user', [10]);
$t->check(
    "the user delete's cascade list names oauthclient by userID",
    [10] === ($items['oauthclient']['userID'] ?? null)
);
$admin->exec('DELETE FROM `users` WHERE `uId` = 10');
$t->check('deleting the user deletes its clients', 0 === $count('SELECT COUNT(*) FROM `oauthClients`'));
$t->check('...and the tokens those clients issued', 0 === $count("SELECT COUNT(*) FROM `apiTokens` WHERE `atClientID` IS NOT NULL"));

// delete() through the model removes the client and its tokens.
$admin->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAllowAPI`, `uAPIOnly`) VALUES (14, 'machine2', 'x', 1, 1)");
$admin->exec("INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (10, 14)");
$reset();
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(11));
$made3 = OAuthClient::create(14, 'third', ['host.view'], 11);
$oc3 = (int)$made3['client']->get('id');
$tok3 = APIToken::issueForClient(new OAuthClient($oc3), ['host.view'], $future(600));
$t->check('revoke() deletes the client', true === (new OAuthClient($oc3))->revoke());
$t->check('...the client row is gone', 0 === $count("SELECT COUNT(*) FROM `oauthClients` WHERE `ocID` = $oc3"));
$t->check('...and its token with it', 0 === $count("SELECT COUNT(*) FROM `apiTokens` WHERE `atClientID` = $oc3"));
$t->check('...so lookup() refuses the token', null === APIToken::lookup((string)$tok3, $reason));
$t->check('a delete audit row was written', 1 <= $count("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'oauthclient.deleted'"));

// ---------------------------------------------------------------------------
// 9. The UI card (S4): the sub gates, the read-only client token, the list.
// ---------------------------------------------------------------------------
foreach (
    [
        'userOAuthClientList' => ['GET' => 'oauthclient.view', 'POST' => 'oauthclient.view'],
        'userOAuthClientCreate' => ['GET' => 'oauthclient.create', 'POST' => 'oauthclient.create'],
        'userOAuthClientEnable' => ['GET' => 'oauthclient.edit', 'POST' => 'oauthclient.edit'],
        'userOAuthClientRotate' => ['GET' => 'oauthclient.edit', 'POST' => 'oauthclient.edit'],
        'userOAuthClientDelete' => ['GET' => 'oauthclient.delete', 'POST' => 'oauthclient.delete']
    ] as $sub => $want
) {
    $t->check(
        "$sub resolves to its own oauthclient permission on both verbs, not user.edit",
        $want['GET'] === Authorization::resolvePagePermission('user', $sub, false)
        && $want['POST'] === Authorization::resolvePagePermission('user', $sub, true)
    );
}
$choices = \FOG\Util\TokenIssueForm::clientScopeChoices();
$t->check('the client scope list has host.view and no wildcard', in_array('host.view', $choices, true) && !in_array('*', $choices, true));
$t->check(
    'the client scope list has no credential-management node',
    [] === array_values(array_filter($choices, static function ($s) {
        return 1 === preg_match('/^(apitoken|oauthclient|user|usergroup|role)\./', $s);
    }))
);
$reset();
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(11));
$made4 = OAuthClient::create(14, 'fourth', ['host.view'], 11);
$oc4 = (int)$made4['client']->get('id');
$tok4 = APIToken::issueForClient(new OAuthClient($oc4), ['host.view'], $future(600));
$tokRow = (int)$admin->query("SELECT `atID` FROM `apiTokens` WHERE `atClientID` = $oc4")->fetchColumn();
$ct = new APIToken($tokRow);
$t->check('a client token can be disabled from the grid', true === $ct->setEnabled(false));
$t->check('...and cannot be enabled again from the grid', false === (new APIToken($tokRow))->setEnabled(true));
$t->check('...so it stays disabled', '0' === (string)$admin->query("SELECT `atEnabled` FROM `apiTokens` WHERE `atID` = $tokRow")->fetchColumn());
$minted = APIToken::generate(14, 'by-hand', ['host.view'], null, 11);
$mintedRow = (int)$admin->query("SELECT `atID` FROM `apiTokens` WHERE `atName` = 'by-hand'")->fetchColumn();
(new APIToken($mintedRow))->setEnabled(false);
$t->check('a token a person minted can still be enabled', true === (new APIToken($mintedRow))->setEnabled(true));
$rows = (new \FOG\Managers\APITokenManager())->visibleTo(11);
$byName = [];
foreach ($rows as $r) {
    $byName[$r['name']] = $r['clientID'];
}
$t->check('visibleTo() marks a client token with its client id and a minted one 0', ($byName['oauth:' . $made4['clientID']] ?? -1) === $oc4 && 0 === ($byName['by-hand'] ?? -1));
$t->check('the OAuth clients of one user list newest first and only that user\'s', [$oc4] === array_map(static function ($c) { return (int)$c->get('id'); }, (new \FOG\Managers\OAuthClientManager())->forUser(14)));

$t->finish();
