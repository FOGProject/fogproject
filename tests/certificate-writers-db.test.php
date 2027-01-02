<?php
/**
 * Who may write a client certificate, and what each writer can change (#4440,
 * ADR 0073).
 *
 * THE RISK. A computer that trusts a CA accepts every site that the CA signs,
 * so the owner of a CA can read its encrypted traffic. A writer that changes
 * a certificate field would show one fingerprint and hand out another.
 *
 * WHAT THIS PINS, through the real router, the real Recently Deleted page and
 * a real scratch database:
 *  - a user with every permission except certificate.* gets a 403 for each
 *    verb on the three API prefixes, and nothing changes;
 *  - each of the four permissions opens its own verb only;
 *  - a create reads every field from the certificate, and refuses a field that
 *    the caller chooses;
 *  - an edit changes the name and the description, and refuses each other
 *    field, on the unversioned API, v1, v2, the bulk edit and the model;
 *  - a private key is refused, and no table and no log has a part of it;
 *  - the same certificate again is a 409;
 *  - upload, rename, delete and restore have an audit row with the SHA-256;
 *  - a restore needs certificate.create and certificate.edit.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/certificate-writers-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Base\FOGCore;
use FOG\Items\Certificate;
use FOG\Items\User;
use FOG\Pages\RecycleBinManagement;

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/certificate-maker.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    $action = (string)getenv('CERT_ACTION');
    if ('' === $action) {
        apiRouteChild();
        exit;
    }
    FogTestHarness::boot('certificate-writers');
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOGCore());
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => explode(',', (string)getenv('CERT_GRANTS'))]);
    $_SESSION['_csrf_token'] = 'test-token';
    if ('permissions' === $action) {
        $answer = [];
        foreach (explode(',', (string)getenv('CERT_FIELD')) as $subName) {
            $answer[$subName] = [
                Authorization::resolvePagePermission('certificate', $subName, false),
                Authorization::resolvePagePermission('certificate', $subName, true)
            ];
        }
        echo json_encode($answer);
        exit;
    }
    if ('model' === $action) {
        // A writer that uses the model only, such as a plugin.
        $field = (string)getenv('CERT_FIELD');
        try {
            (new Certificate((int)getenv('CERT_ID')))->set($field, (string)getenv('CERT_VALUE'))->save();
            echo 'saved';
        } catch (\InvalidArgumentException $e) {
            echo 'refused';
        }
        exit;
    }
    $page = (new \ReflectionClass(RecycleBinManagement::class))->newInstanceWithoutConstructor();
    if ('restore' === $action) {
        $page->recyclebinrestorePost();
    } else {
        $page->recyclebinlistPost();
    }
    exit;
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP certificate writers: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the certificate requests did not run');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`) VALUES (1, ?, ?, 1)')
    ->execute(['certificates', hash('sha256', 'fog_certificates_v2')]);

$all = 'certificate.view,certificate.create,certificate.edit,certificate.delete';
/**
 * One API request as user 1 with exactly these permissions.
 */
$call = static function ($perms, $method, $path, $body = null) use ($db) {
    $v2 = 0 === strpos($path, 'api/v2/');
    $headers = $v2 ? ['HTTP_AUTHORIZATION' => 'Bearer fog_certificates_v2', 'HTTPS' => 'on'] : [];

    return wsafeRequest(
        __FILE__,
        $db,
        $method,
        '/fog/' . $path,
        null === $body ? '' : json_encode($body),
        ['SNAP_PERMS' => $perms] + $headers,
        !$v2
    );
};
$page = static function ($action, $grants, $body = '', array $more = []) use ($db) {
    return wsafeRequest(__FILE__, $db, 'POST', '/fog/management/index.php', $body, [
        'CERT_ACTION' => $action,
        'CERT_GRANTS' => $grants,
        'HTTP_X_CSRF_TOKEN' => 'test-token',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded'
    ] + $more, false);
};
$row = static function ($id) use ($pdo) {
    $q = $pdo->prepare('SELECT * FROM `certificates` WHERE `certID` = ?');
    $q->execute([(int)$id]);
    return $q->fetch(\PDO::FETCH_ASSOC);
};
$byName = static function ($name) use ($pdo) {
    $q = $pdo->prepare('SELECT * FROM `certificates` WHERE `certName` = ?');
    $q->execute([$name]);
    return $q->fetch(\PDO::FETCH_ASSOC);
};
$count = static function ($sql) use ($pdo) {
    return (int)$pdo->query($sql)->fetchColumn();
};
$audit = static function ($type, $id) use ($pdo) {
    $q = $pdo->prepare('SELECT `alText` FROM `auditLog` WHERE `alType` = ? AND `alSubjectID` = ? ORDER BY `alID` DESC');
    $q->execute([$type, (int)$id]);
    return $q->fetchAll(\PDO::FETCH_COLUMN);
};

$root = certMake('Writers Root');
$sub = certMake('Writers Sub', $root);
$third = certMake('Writers Third');
$prefixes = ['unversioned' => 'certificate', 'v1' => 'api/v1/certificate', 'v2' => 'api/v2/certificates'];

// --- a create reads the certificate ------------------------------------------
$r = $call($all, 'POST', $prefixes['unversioned'], ['name' => 'Root', 'description' => 'd', 'der' => $root['pem']]);
$stored = $byName('Root');
$t->check("unversioned: a create with PEM works ({$r['status']})", 2 === intdiv($r['status'], 100) && is_array($stored));
$id = (int)($stored['certID'] ?? 0);
$want = Certificate::parse($root['pem']);
$t->check(
    'the row has what FOG read from the certificate',
    'root' === $stored['certKind'] && $want['subject'] === $stored['certSubject'] && $want['issuer'] === $stored['certIssuer']
    && $want['serial'] === $stored['certSerial'] && $want['sha256'] === $stored['certSha256']
    && base64_encode($root['der']) === $stored['certDer'] && '' !== (string)$stored['certCreatedBy']
    && gmdate('Y-m-d H:i:s', $want['validTo']) === $stored['certValidTo']
);
$r = $call($all, 'POST', $prefixes['v1'], ['name' => 'Sub', 'der' => base64_encode($sub['der'])]);
$t->check("v1: a create with DER in base64 works ({$r['status']})", 2 === intdiv($r['status'], 100) && 'intermediate' === ($byName('Sub')['certKind'] ?? ''));
$r = $call($all, 'POST', $prefixes['v2'], ['name' => 'Third', 'der' => $third['pem']]);
$t->check("v2: a create works ({$r['status']})", 2 === intdiv($r['status'], 100) && 'root' === ($byName('Third')['certKind'] ?? ''));
$r = $call($all, 'GET', $prefixes['v2'] . '/' . $id);
$shown = json_decode($r['body'], true);
$t->check('v2: an answer has the certificate', 200 === $r['status'] && false !== strpos($r['body'], $want['sha256']));
$t->check('the audit row of an upload has the SHA-256', ['SHA-256 ' . $want['sha256']] === $audit('certificate.uploaded', $id));

// --- what a create refuses ------------------------------------------------------
$rows = $count('SELECT COUNT(*) FROM `certificates`');
$new = certMake('Writers New');
openssl_pkey_export($new['key'], $keyPem, null, certConfig());
$secret = substr($keyPem, 100, 40);
foreach ($prefixes as $label => $path) {
    $r = $call($all, 'POST', $path, ['name' => 'Copy', 'der' => $root['pem']]);
    $t->check("$label: the same certificate again is a 409 ({$r['status']})", 409 === $r['status']);
    $r = $call($all, 'POST', $path, ['name' => 'Root', 'der' => $new['pem']]);
    $t->check("$label: a name that is taken is a 409 ({$r['status']})", 409 === $r['status']);
    $r = $call($all, 'POST', $path, ['name' => 'Nothing']);
    $t->check("$label: a create with no certificate is refused ({$r['status']})", 4 === intdiv($r['status'], 100));
    foreach (['kind' => 'intermediate', 'sha256' => str_repeat('0', 64), 'subject' => 'CN=x'] as $field => $value) {
        $r = $call($all, 'POST', $path, ['name' => 'New', 'der' => $new['pem'], $field => $value]);
        $t->check("$label: a create cannot choose $field ({$r['status']})", 4 === intdiv($r['status'], 100));
    }
    foreach (['a private key' => $keyPem, 'a certificate with its private key' => $new['pem'] . $keyPem] as $what => $file) {
        $r = $call($all, 'POST', $path, ['name' => 'Secret', 'der' => $file]);
        $t->check(
            "$label: $what is refused, and the answer names it ({$r['status']})",
            4 === intdiv($r['status'], 100) && false !== strpos($r['body'], 'holds a private key')
            && false === strpos($r['raw'] . $r['log'], $secret)
        );
        $r = $call($all, 'PUT', $path . '/' . $id, ['name' => 'Root', 'der' => $file]);
        $t->check(
            "$label: an edit with $what is refused ({$r['status']})",
            4 === intdiv($r['status'], 100) && false === strpos($r['raw'] . $r['log'], $secret)
        );
    }
}
$t->check('no refused create stored a row', $rows === $count('SELECT COUNT(*) FROM `certificates`'));
$found = [];
foreach ($pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $table) {
    foreach ($pdo->query('SELECT * FROM `' . $table . '`')->fetchAll(\PDO::FETCH_ASSOC) as $any) {
        if (false !== strpos(str_replace(["\r", "\n"], '', implode("\0", array_map('strval', $any))), str_replace("\n", '', $secret))) {
            $found[] = $table;
        }
    }
}
$t->check('no table has a part of the private key' . ($found ? ': ' . implode(',', $found) : ''), [] === $found);

// --- an edit --------------------------------------------------------------------
$other = certMake('Writers Other');
$before = $row($id);
$changes = [
    'der' => $other['pem'],
    'kind' => 'intermediate',
    'subject' => 'CN=x',
    'issuer' => 'CN=x',
    'serial' => 'AA',
    'sha256' => str_repeat('0', 64),
    'validFrom' => '2030-01-01T00:00:00Z',
    'validTo' => '2040-01-01T00:00:00Z',
    'createdBy' => 'someone',
    'createdTime' => '2030-01-01T00:00:00Z'
];
// The names of v2, from its own answer.
$v2Name = static function ($field) use ($shown) {
    foreach ([$field, $field . 'Time', str_replace('Time', 'At', $field)] as $name) {
        if (array_key_exists($name, (array)$shown)) {
            return $name;
        }
    }
    return $field;
};
foreach ($prefixes as $label => $path) {
    foreach ($changes as $field => $value) {
        $name = 'v2' === $label ? $v2Name($field) : $field;
        $r = $call($all, 'v2' === $label ? 'PATCH' : 'PUT', $path . '/' . $id, [$name => $value]);
        $t->check(
            "$label: an edit cannot change $name ({$r['status']})",
            4 === intdiv($r['status'], 100) && $before === $row($id)
        );
    }
    $r = $call($all, 'v2' === $label ? 'PATCH' : 'PUT', $path . '/' . $id, ['name' => "Root $label", 'description' => "by $label"]);
    $after = $row($id);
    $t->check(
        "$label: an edit changes the name and the description only ({$r['status']})",
        2 === intdiv($r['status'], 100) && "Root $label" === $after['certName'] && "by $label" === $after['certDescription']
        && array_diff_key($before, ['certName' => 1, 'certDescription' => 1]) === array_diff_key($after, ['certName' => 1, 'certDescription' => 1])
    );
    $t->check(
        "$label: the audit row of the rename has both names and the SHA-256",
        sprintf('name "%s" -> "Root %s", SHA-256 %s', $before['certName'], $label, $want['sha256']) === ($audit('certificate.renamed', $id)[0] ?? '')
    );
    $before = $after;
}
$r = $call($all, 'PUT', 'certificate/' . $id, ['name' => $before['certName'], 'der' => $root['pem'], 'sha256' => $want['sha256']]);
$t->check("an edit takes back the values the entry has ({$r['status']})", 2 === intdiv($r['status'], 100) && $before === $row($id));
$r = $call($all, 'PUT', 'certificate/join', ['ids' => [$id], 'kind' => 'intermediate']);
$t->check("the bulk edit cannot change a certificate field ({$r['status']})", $before === $row($id));
foreach (['kind' => 'intermediate', 'sha256' => str_repeat('0', 64), 'der' => base64_encode($other['der']), 'validTo' => '2040-01-01 00:00:00'] as $field => $value) {
    $r = $page('model', '*', '', ['CERT_ID' => (string)$id, 'CERT_FIELD' => $field, 'CERT_VALUE' => $value]);
    $t->check("the model refuses a change of $field", 'refused' === trim($r['body']) && $before === $row($id));
}

// --- who ------------------------------------------------------------------------
$others = [];
foreach (Authorization::coreRegistry() as $node => $actions) {
    foreach ('certificate' === $node ? [] : $actions as $action) {
        $others[] = $node . '.' . $action;
    }
}
$others = implode(',', $others);
$one = [
    'POST' => ['name' => 'Who', 'der' => $new['pem']],
    'PUT' => ['name' => 'Who'],
    'PATCH' => ['name' => 'Who'],
    'GET' => null,
    'DELETE' => null
];
$snapshot = static function () use ($pdo) {
    return $pdo->query('SELECT * FROM `certificates` ORDER BY `certID`')->fetchAll(\PDO::FETCH_ASSOC);
};
$held = $snapshot();
$may = ['GET' => 'certificate.view', 'POST' => 'certificate.create', 'PUT' => 'certificate.edit', 'PATCH' => 'certificate.edit', 'DELETE' => 'certificate.delete'];
foreach ($prefixes as $label => $path) {
    foreach ($one as $method => $body) {
        if ('PATCH' === $method && 'v2' !== $label) {
            continue;
        }
        $uri = $path . ('POST' === $method ? '' : '/' . $id);
        $r = $call($others, $method, $uri, $body);
        $t->check("$label: $method with every other permission is a 403 ({$r['status']})", 403 === $r['status']);
        $without = implode(',', array_diff(explode(',', $all), [$may[$method]]));
        $r = $call($without, $method, $uri, $body);
        $t->check("$label: $method without {$may[$method]} is a 403 ({$r['status']})", 403 === $r['status']);
    }
    $r = $call($others, 'GET', $path);
    $t->check("$label: the list with every other permission is a 403 ({$r['status']})", 403 === $r['status']);
}
$t->check('no refused request changed a row', $held === $snapshot());
// Each sub of the page: the permission of a GET and of a POST.
$subs = [
    '' => ['view', null], 'list' => ['view', null], 'getlist' => ['view', null], 'edit' => ['view', 'edit'],
    'add' => ['create', 'create'], 'addmodal' => ['create', null], 'delete' => [null, 'delete'], 'deletemulti' => [null, 'delete']
];
$got = json_decode($page('permissions', '*', '', ['CERT_FIELD' => implode(',', array_keys($subs))])['body'], true);
foreach ($subs as $subName => $wanted) {
    foreach (['GET', 'POST'] as $i => $method) {
        $t->check(
            "page: $method of sub '$subName' (" . ($got[$subName][$i] ?? 'nothing') . ')',
            null === $wanted[$i] || 'certificate.' . $wanted[$i] === ($got[$subName][$i] ?? null)
        );
    }
}

// --- delete and restore ------------------------------------------------------------
$before = $row($id);
$r = $call('certificate.delete', 'DELETE', 'certificate/' . $id);
$entry = $count("SELECT `doID` FROM `deletedObjects` WHERE `doType` = 'certificate' AND `doObjectID` = $id");
$t->check("a delete goes to Recently Deleted ({$r['status']})", 2 === intdiv($r['status'], 100) && false === $row($id) && $entry > 0);
$t->check('the audit row of the delete has the SHA-256', ['SHA-256 ' . $want['sha256']] === $audit('certificate.deleted', $id));
foreach (['certificate.view,certificate.create', 'certificate.view,certificate.edit', $others] as $grants) {
    $r = $page('restore', $grants, 'remitems[]=' . $entry);
    $t->check(
        'a restore without both permissions is a 403 (' . $r['status'] . ')',
        403 === $r['status'] && false === $row($id)
    );
}
$r = $page('list', 'certificate.view,certificate.create', 'type=certificate');
$list = json_decode($r['body'], true);
$t->check('the list says that this user cannot restore it', false === ($list['data'][0]['restore'] ?? null));
$r = $page('list', $all, 'type=certificate');
$list = json_decode($r['body'], true);
$t->check('the list says that a user with both can', true === ($list['data'][0]['restore'] ?? null));
$r = $page('restore', 'certificate.view,certificate.create,certificate.edit', 'remitems[]=' . $entry);
$t->check("a restore with both brings the row back ({$r['status']})", 200 === $r['status'] && $before === $row($id));
$t->check('the audit row of the restore has the SHA-256', ['SHA-256 ' . $want['sha256']] === $audit('certificate.restored', $id));

$t->finish();
