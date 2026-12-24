<?php
/**
 * The site scope of a host on Create New Host and in the mass edit (#3688),
 * through the real HostManagement page against a real scratch database.
 *
 * THE RISK. The retired Location plugin set a location at create and in mass
 * edit. Site scope replaced it, so both must set hosts.hostSiteScopeID:
 *  - create with no scope leaves NULL, and an unknown id is refused with the
 *    edit page's message and leaves no host;
 *  - the mass edit writes the column with no Host::save(), so it must refuse
 *    an unknown id itself and change no host, and Clear must write NULL;
 *  - No change, and a post with no action for the field, keep every value.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it. It makes its own scratch
 * database, fog_editfield_sitescope_<pid>.
 *
 * Usage: FOG_TEST_DSN=... php tests/host-site-scope-pages-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Pages\HostManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP host site scope pages db: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';

$pdo = efdBoot('sitescope');
$t = new FogChecks();

/**
 * The real host page, stubbed as EfdPageStub says.
 */
class HssHostPage extends HostManagement
{
    use EfdPageStub;
}

// Only the NOT NULL columns without a default. A site-only scope is disabled.
// Not $id: the page reads the global of that name as the host to open.
foreach ([[1, 'Branch', 'site', 0], [2, 'Annex', 'dhcp', 1]] as list($nsid, $name, $kind, $enabled)) {
    $pdo->prepare(
        'INSERT INTO `networkScopes` (`nsID`, `nsName`, `nsKind`, `nsNetwork`, `nsPrefix`, '
        . '`nsRangeStart`, `nsRangeEnd`, `nsEnabled`) VALUES (?, ?, ?, ?, 24, \'\', \'\', ?)'
    )->execute([$nsid, $name, $kind, '10.' . $nsid . '.0.0', $enabled]);
}
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SESSION['_csrf_token'] = $_SERVER['HTTP_X_CSRF_TOKEN'] = 'hss-token';

/**
 * One POST to a page method. Returns [status, body].
 */
$post = static function ($sub, $method, array $fields) {
    $_POST = $fields;
    $GLOBALS['filter_input_fixture'][INPUT_POST] = $fields;
    $GLOBALS['filter_input_array_fixture'] = $fields;
    $GLOBALS['node'] = 'host';
    $GLOBALS['sub'] = $sub;
    $page = new HssHostPage();
    try {
        $page->$method();
    } catch (EfdSent $sent) {
        return [$sent->status, $sent->body];
    }

    return [0, []];
};
// The pin of a host by name: false for no host, null for no pin.
$pin = static function ($name) use ($pdo) {
    $q = $pdo->prepare('SELECT `hostSiteScopeID` FROM `hosts` WHERE `hostName` = ?');
    $q->execute([$name]);
    $row = $q->fetch(\PDO::FETCH_NUM);

    return !$row ? false : (null === $row[0] ? null : (int)$row[0]);
};

// --- Create -------------------------------------------------------------------
$create = static function ($name, $mac, array $extra) use ($post) {
    return $post('add', 'addPost', ['host' => $name, 'mac' => $mac, 'description' => ''] + $extra);
};
list($status, $body) = $create('hsswith', '00:11:22:33:55:01', ['sitescope' => '1']);
$t->check(
    "create with a scope pins the host: $status " . json_encode($body),
    201 === $status && 1 === $pin('hsswith')
);
list($status) = $create('hssblank', '00:11:22:33:55:02', ['sitescope' => '']);
$t->check("create with the blank option stores NULL: $status", 201 === $status && null === $pin('hssblank'));
list($status) = $create('hssabsent', '00:11:22:33:55:03', []);
$t->check("create with no field stores NULL: $status", 201 === $status && null === $pin('hssabsent'));
foreach (['999' => 'hssbad1', 'abc' => 'hssbad2'] as $value => $name) {
    list($status, $body) = $create($name, '00:11:22:33:55:' . ('hssbad1' === $name ? '04' : '05'), ['sitescope' => (string)$value]);
    $t->check(
        "create with scope '$value' is refused and leaves no host: $status " . json_encode($body),
        400 === $status && 'The network scope does not exist.' === ($body['error'] ?? '') && false === $pin($name)
    );
}

// --- The two create forms -----------------------------------------------------
$_POST = [];
$GLOBALS['filter_input_fixture'][INPUT_POST] = [];
$GLOBALS['node'] = 'host';
$GLOBALS['sub'] = 'add';
$page = new HssHostPage();
$modal = (function () {
    return $this->_addFields();
})->call($page);
$modal = implode('', array_keys($modal)) . implode('', $modal);
ob_start();
$page->add();
$full = ob_get_clean();
foreach (['the create modal' => $modal, 'the create page' => $full] as $what => $html) {
    $image = strpos($html, 'for="image"');
    $scope = strpos($html, 'for="sitescope"');
    $kernel = strpos($html, 'for="kernel"');
    $t->check(
        "$what draws Site scope between the image and the kernel, sorted by name",
        false !== $image && false !== $scope && $image < $scope && $scope < $kernel
        && false !== strpos($html, 'None: use the host address')
        && strpos($html, '>Annex<') < strpos($html, '>Branch<')
        && false === strpos($html, 'data-fog-field="siteScopeID"')
    );
}

// --- Mass edit ----------------------------------------------------------------
$reset = static function () use ($pdo) {
    $pdo->exec('DELETE FROM `hosts`');
    $pdo->exec('DELETE FROM `groups`');
    $pdo->exec('DELETE FROM `groupMembers`');
    $pdo->exec(
        "INSERT INTO `hosts` (`hostID`, `hostName`, `hostSiteScopeID`) VALUES (11, 'me1', 1), (12, 'me2', NULL)"
    );
    $pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'g')");
    $pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (11, 1), (12, 1)');
};
$pins = static function () use ($pin) {
    return [$pin('me1'), $pin('me2')];
};
$mass = static function (array $selection, array $action, array $value) use ($post) {
    return $post('massEdit', 'massEditPost', $selection + ['action' => $action, 'value' => $value]);
};
foreach (['the host list' => ['hosts' => ['11', '12']], 'the group page' => ['group' => '1']] as $from => $selection) {
    $reset();
    list($status, $body) = $mass($selection, ['sitescope' => 'set'], ['sitescope' => '2']);
    $t->check("$from, set: $status " . json_encode($body), 202 === $status && [2, 2] === $pins());
    list($status, $body) = $mass($selection, ['sitescope' => 'clear'], []);
    $t->check("$from, clear writes NULL: $status " . json_encode($body), 202 === $status && [null, null] === $pins());

    $reset();
    list($status) = $mass($selection, ['sitescope' => 'set'], ['sitescope' => '']);
    $t->check("$from, set to the blank option writes NULL: $status", 202 === $status && [null, null] === $pins());

    foreach (['leave' => ['sitescope' => 'leave', 'description' => 'set'], 'no action' => ['description' => 'set']] as $what => $action) {
        $reset();
        list($status) = $mass($selection, $action, ['sitescope' => '2', 'description' => 'd']);
        $t->check("$from, $what keeps each value: $status " . json_encode($pins()), 202 === $status && [1, null] === $pins());
    }

    foreach (['999', 'abc'] as $bad) {
        $reset();
        list($status, $body) = $mass(
            $selection,
            ['sitescope' => 'set', 'description' => 'set'],
            ['sitescope' => $bad, 'description' => 'changed']
        );
        $t->check(
            "$from, scope '$bad' is refused and no host changes: $status " . json_encode($body),
            400 === $status && 'The network scope does not exist.' === ($body['error'] ?? '')
            && [1, null] === $pins()
            && '0' === (string)$pdo->query("SELECT COUNT(*) FROM `hosts` WHERE `hostDesc` = 'changed'")->fetchColumn()
        );
    }
}

// --- The mass edit form -------------------------------------------------------
$reset();
$pdo->exec('UPDATE `hosts` SET `hostSiteScopeID` = 1');
list($status, $body) = $post('massEditForm', 'massEditFormPost', ['hosts' => ['11', '12']]);
$form = (string)($body['msg'] ?? '');
$t->check(
    "the form offers the scopes under value[sitescope]: $status " . json_encode($body['error'] ?? null),
    false !== strpos($form, 'name="action[sitescope]"')
    && false !== strpos($form, 'name="value[sitescope]" id="massedit-value-sitescope"')
    && false !== strpos($form, '<option value="2">Annex</option>')
);
$t->check('the hint names the shared scope', false !== strpos($form, 'Hosts: Branch (all)'));

$t->finish();
