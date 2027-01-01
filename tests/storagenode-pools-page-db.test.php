<?php
/**
 * The Storage Pools tab of the storage node page and its five subs (#4096).
 *
 * The REAL page and the REAL database. A stub stands in place of ssh, and
 * counts how often it was started. It checks that:
 *  - each state has its badge and its sentence, and a pool that is not ready
 *    has the command for it;
 *  - a user who may only view the node gets the rows with the last state and no
 *    button, starts no ssh, and is refused by each handler;
 *  - a user with storagenode.edit reads and edits, but does not add or remove;
 *  - a hidden node, a GET and a POST without the token are refused;
 *  - poolstate takes no path, and reads the node once for two requests;
 *  - a pool that another user removed is a 404;
 *  - a table that cannot be read is a 500, and the server log has the cause;
 *  - a minimum is saved in bytes, and one that is no number is refused;
 *  - no value with a tag gets into the page as a tag, and a path or an account
 *    that the installer does not accept gets into no command.
 *
 * Needs FOG_TEST_DSN; skips without it.
 *
 * Usage: php tests/storagenode-pools-page-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP storage node pools page DB: FOG_TEST_DSN not set\n";
    exit(0);
}

// rawRequestParam() reads filter_input(), which the CLI answers with null.
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/pool-ssh-stub.php';

use FOG\Auth\Authorization;
use FOG\Items\User;

const SPP_SUBS = ['poolstate', 'poolcheck', 'pooladd', 'pooledit', 'poolremove'];

/** The real page. Only the end of a request is replaced. */
$newPage = static function (): \FOG\Pages\StorageNodeManagement {
    return new class extends \FOG\Pages\StorageNodeManagement {
        use EfdPageStub;
    };
};

// A refusal of the guards ends with exit. So each of these runs in a child, on
// the parent's database.
$child = explode(' ', (string)getenv('SPP_CHILD'));
if (2 === count($child)) {
    // Not $sub: the page reads the global of that name.
    list($mode, $name) = $child;
    if ('session' === $mode) {
        // Before the first output.
        ini_set('session.save_path', (string)getenv('SPP_DIR'));
        session_start();
    }
    FogTestHarness::boot('edit-field-sppage-child-db');
    $database = (string)getenv('SPP_DB');
    efdBind(efdConnect($database), $database);
    efdRequest('storagenode', '', ['poolpath' => '/data/images', 'pool' => '1']);
    $_SERVER['REQUEST_METHOD'] = in_array($mode, ['token', 'session'], true) ? 'POST' : 'GET';
    FogTestHarness::markVerdict();
    if ('session' === $mode) {
        FogTestHarness::setStatic('FOG\\Net\\PoolReader', '_keyFile', '');
        try {
            $newPage()->{$name . 'Post'}();
        } catch (EfdSent $sent) {
            fwrite(STDOUT, 'session ' . (PHP_SESSION_ACTIVE === session_status() ? 'open' : 'closed') . "\n");
        }
        FogTestHarness::verdict(0);
    }
    (new \FOG\Pages\StorageNodeManagement())->{'get' === $mode ? $name : $name . 'Post'}();
    echo 'REACHED_THE_END';
    FogTestHarness::verdict(0);
}

$pdo = efdBoot('sppage');
$pdo->exec("SET SESSION sql_mode = ''");
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());
$t = new FogChecks();

// ---- the stub of ssh ----------------------------------------------------------
$dir = (string)tempnam(sys_get_temp_dir(), 'fog-pools-page-');
unlink($dir);
mkdir($dir . '/bin', 0700, true);
$parent = getmypid();
register_shutdown_function(static function () use ($dir, $parent): void {
    if (getmypid() === $parent) {
        exec('rm -rf ' . escapeshellarg($dir));
    }
});
file_put_contents($dir . '/key', 'key');
file_put_contents($dir . '/bin/ssh', "#!/bin/sh\nexec " . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . '/ssh.php') . "\n");
chmod($dir . '/bin/ssh', 0755);
file_put_contents($dir . '/ssh.php', '<?php require ' . var_export(__DIR__ . '/lib/pool-ssh-stub.php', true) . ';'
    . ' $asked = array_values(array_filter(explode("\n", stream_get_contents(STDIN))));'
    . ' file_put_contents(__DIR__ . "/asked", implode(" ", $asked) . "\n", FILE_APPEND);'
    . ' $world = json_decode(file_get_contents(__DIR__ . "/world"), true);'
    . ' if (null === $world) { exit(255); }'
    . ' $text = ""; foreach ($asked as $n => $path) {'
    . ' $text .= PoolSshStub::folder($n + 1, $path, $world[$path] ?? []); }'
    . ' echo PoolSshStub::whole($text);');
putenv('PATH=' . $dir . '/bin:' . getenv('PATH'));
FogTestHarness::setStatic('FOG\\Net\\PoolReader', '_keyFile', $dir . '/key');
/** What each start of ssh was asked for since the last call. */
$asked = static function () use ($dir): array {
    $lines = @file($dir . '/asked', FILE_IGNORE_NEW_LINES) ?: [];
    @unlink($dir . '/asked');
    return $lines;
};
/** What the node answers, null for a node that is off. The last state is lost. */
$world = static function (?array $folders) use ($dir, $asked): void {
    $own = ['mount' => 'UUID="1111-2222" TARGET="/images" FSTYPE="xfs"'];
    $root = ['mount' => 'UUID="9999-0000" TARGET="/" FSTYPE="xfs"'];
    file_put_contents($dir . '/world', json_encode(null === $folders ? null : $folders + ['/images' => $own, '/snapins' => $root, '/ssl' => $root]));
    foreach (glob(FOG_CACHE_DIR . '/*pool-facts-*') ?: [] as $file) {
        unlink($file);
    }
    $asked();
};

// ---- the database -------------------------------------------------------------
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1')");
foreach ([1 => 0, 2 => 1] as $id => $isExternal) {
    $pdo->exec(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmRootPath`,'
        . ' `ngmFTPPath`, `ngmSnapinPath`, `ngmSSLPath`, `ngmHostname`, `ngmIsEnabled`, `ngmUser`, `ngmPass`, `ngmIsExternal`)'
        . " VALUES ($id, 'node$id', '" . (1 - $isExternal) . "', 1, '/images', '/images', '/snapins', '/ssl', '192.0.2.$id',"
        . " '1', 'fogproject', 'p', '$isExternal')"
    );
}
$hostKey = 'ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . str_repeat('A', 32));
$pdo->prepare('INSERT INTO `nodeIdentities` (`niNodeID`, `niPublicKey`, `niFingerprint`, `niSshHostKeys`) VALUES (1, ?, ?, ?)')
    ->execute(['k', str_repeat('a', 64), $hostKey]);
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'limited', 'x')");
/** Replaces the pools of node 1 with [path, default, enabled, UUID, minimum] by ID. */
$pools = static function (array $pools) use ($pdo): void {
    $pdo->exec('DELETE FROM `storageNodePaths`');
    $insert = $pdo->prepare(
        'INSERT INTO `storageNodePaths` (`snpID`, `snpNodeID`, `snpPath`, `snpFtpPath`, `snpDefault`, `snpEnabled`,'
        . ' `snpFilesystemUUID`, `snpMinFree`) VALUES (?, 1, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($pools as $id => list($path, $default, $enabled, $uuid, $minFree)) {
        $insert->execute([$id, $path, $path, $default, $enabled, $uuid, $minFree]);
    }
};
$own = ['/images', 1, 1, '1111-2222', 0];
$data = ['/data/images', null, 1, 'abcd-1234', 0];
$stored = static function (string $column, int $id) use ($pdo): ?string {
    $value = $pdo->query("SELECT `$column` FROM `storageNodePaths` WHERE `snpID` = $id")->fetchColumn();
    return in_array($value, [false, null], true) ? null : (string)$value;
};

/** Signs in user 2 with these permissions, or user 1 with full access. */
$signIn = static function (?array $perms): void {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => (array)$perms]);
    foreach (['FOGBase', 'Authorization'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', new User(null === $perms ? 1 : 2));
    }
};
/** The Storage Pools tab of the edit page, '' when there is none. */
$render = static function (int $id = 1) use ($newPage): string {
    efdRequest('storagenode', '', []);
    $GLOBALS['id'] = $id;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    ob_start();
    try {
        $newPage()->edit();
    } finally {
        $html = (string)ob_get_clean();
    }
    $tab = (string)strstr($html, 'id="storagenode-pools"');
    // Up to the next tab.
    return (string)preg_replace('/<div[^>]*class="[^"]*tab-pane.*/s', '', $tab);
};
/** The data that the script draws from. */
$view = static function (string $tab): array {
    $json = preg_match('~<script type="application/json" id="storagenode-pools-view">(.*?)</script>~s', $tab, $m) ? $m[1] : '';
    return (array)json_decode($json, true);
};
/** Posts to a sub. Returns [status, body]. */
$post = static function (string $sub, array $fields = [], int $id = 1) use ($newPage): array {
    efdRequest('storagenode', '', $fields);
    $GLOBALS['id'] = $id;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    ob_start();
    try {
        $newPage()->{$sub . 'Post'}();
    } catch (EfdSent $sent) {
        return [(int)$sent->status, $sent->body];
    } finally {
        ob_end_clean();
    }
    return [0, []];
};
$is = static function (string $label, $want, $got) use ($t): void {
    $t->check($label . ($want === $got ? '' : ': want ' . json_encode($want) . ', got ' . json_encode($got)), $want === $got);
};
$has = static function (string $text, string ...$parts): bool {
    foreach ($parts as $part) {
        // PHP 7.4 finds no empty text, and warns.
        if ('' !== $part && false === strpos($text, $part)) {
            return false;
        }
    }
    return true;
};

// ---- the tab ------------------------------------------------------------------
$signIn(null);
$world([]);
$tab = $render();
$rows = $view($tab)['rows'] ?? [];
$is('a node with no pool record has one row: its own folder', [[null, '/images']], array_map(static function (array $row): array {
    return [$row['id'], $row['path']];
}, $rows));
$is('no space is known yet, and the numbers to sort by are there', [null, 0, 0], [
    $rows[0]['freeBytes'] ?? null, $rows[0]['imageCount'] ?? null, $rows[0]['minFreeBytes'] ?? null
]);
$t->check('no row has a button', !$has((string)json_encode($rows), '<button'));
$t->check('nothing was read yet, and it says so', $has($rows[0]['state'] ?? '', 'Unknown', 'Not read yet.') && '' === $view($tab)['at']);
$is('the page itself starts no ssh', [], $asked());
$t->check('full access has all the buttons', $has(
    $tab,
    'id="storagenode-pools-add"',
    'id="storagenode-pools-remove"',
    'id="storagenode-pools-edit"',
    'id="storagenode-pools-refresh"',
    'id="storagenode-pool-add-modal"',
    'id="storagenode-pool-edit-modal"',
    'id="storagenode-pool-remove-modal"'
));
list($status, $answer) = $post('poolstate');
$t->check(
    'then the node is read: Ready, the space and the time',
    200 === $status && $has($answer['rows'][0]['state'], 'text-bg-success', 'Ready') && $has($answer['rows'][0]['space'], 'used', 'free', 'total')
    && 1 === preg_match('/^Read at \d/', $answer['at'])
);
$t->check('the free space is a number too', is_int($answer['rows'][0]['freeBytes'] ?? null) && $answer['rows'][0]['freeBytes'] > 0);
$is('it asked for the folder of the node', ['/images'], $asked());
$t->check('the page has that state the next time', $has($view($render())['rows'][0]['state'], 'Ready'));
$post('poolstate');
$is('a second request in the same minute starts no ssh', [], $asked());
$tab = $render(2);
$t->check('a NAS node has one sentence', $has($tab, 'A NAS node keeps one image folder.') && !$has($tab, 'storagenode-pools-card'));

// ---- each state ---------------------------------------------------------------
$mount = static function (string $uuid): array {
    return ['mount' => 'UUID="' . $uuid . '" TARGET="/data" FSTYPE="ext4"'];
};
$make = "mkdir -p '/data/images/dev' && chown fogproject: '/data/images' '/data/images/dev'";
foreach ([
    'ready' => [[], $data, 'success', 'Ready', '', ''],
    'notmounted' => [$mount('9999-0000'), $data, 'danger', 'Not mounted', 'The disk of this pool is not mounted. FOG does not write here. Mount it. If a computer still cannot open it then, restart the NFS server of the node.', ''],
    'notready, a link' => [['realpath' => '/data/other'], $data, 'danger', 'Not ready', 'is a symbolic link', "readlink -f '/data/images'"],
    'notready, no UUID' => [[], [3 => null] + $data, 'danger', 'Not ready', 'FOG has no filesystem UUID for this pool.', ''],
    'notready, the owner' => [['owned' => 'no'], $data, 'danger', 'Not ready', 'The storage account fogproject does not own this folder', $make],
    'notready, not writable' => [['writable' => 'no'], $data, 'danger', 'Not ready', 'The storage account fogproject cannot write to this folder', "chmod u+rwx '/data/images'"],
    'notready, no dev' => [['dev' => 'no'], $data, 'danger', 'Not ready', 'has no dev folder that the storage account fogproject owns', $make],
    'notexported' => [['etab' => ''], $data, 'warning', 'Not exported', 'FOG did not find the NFS export of this pool, or a .mntcheck file in it. A capture to it, or a deploy from it over NFS, can fail. Run the FOG installer again on this node, as root.', ''],
    'belowminimum' => [[], [4 => 1024 ** 5] + $data, 'warning', 'Below the minimum', 'Deploys work. FOG refuses new captures and copies until there is more space.', ''],
    'disabled' => [[], [2 => 0] + $data, 'secondary', 'Disabled', 'No capture and no deploy uses this pool. The files stay.', ''],
    'unknown, no UUID on the node' => [['mount' => 'UUID="" TARGET="/data" FSTYPE="ext4"'], $data, 'secondary', 'Unknown', 'FOG cannot read a filesystem UUID for this folder.', '']
] as $label => list($facts, $pool, $color, $badge, $sentence, $command)) {
    $pools([1 => $own, 2 => $pool]);
    $world(['/data/images' => $facts]);
    $answer = $post('poolstate')[1];
    $state = (string)($answer['rows'][1]['state'] ?? '');
    $text = html_entity_decode($state, ENT_QUOTES);
    $t->check(
        "$label: the badge, the sentence, and the command if there is one: $state",
        0 === strpos($state, '<span class="badge text-bg-' . $color . '">' . $badge . '</span>')
        && $has($text, $sentence) && ('' === $command ? !$has($state, '<code') : $has($text, '<div class="fog-code">', '<code>' . $command . '</code>'))
    );
    $commands = html_entity_decode((string)($answer['commands'] ?? ''), ENT_QUOTES);
    $is("$label: has the second card the command of this folder", 0 !== strpos($label, 'disabled'), $has($commands, $make));
}

$inside = ['/images/pool', null, 1, '1111-2222', 0];
$pools([1 => $own, 2 => $inside]);
$world(['/images/pool' => ['mount' => 'UUID="1111-2222" TARGET="/images" FSTYPE="xfs"']]);
$state = (string)($post('poolstate')[1]['rows'][1]['state'] ?? '');
$t->check(
    "a pool inside another folder: Not ready, the two folders, and no command: $state",
    $has($state, 'text-bg-danger', 'Not ready', '/images/pool') && !$has($state, 'no dev folder') && !$has($state, '<code')
);

$pools([1 => $own, 2 => $data]);
$world(null);
$tab = $render();
$is('with the node off the rows are there', ['/images', '/data/images<br><small class="text-muted">abcd-1234</small>'], [
    strtok($view($tab)['rows'][0]['path'], '<'), $view($tab)['rows'][1]['path']
]);
$answer = $post('poolstate')[1];
$t->check('and the state is Unknown with the reason', $has($answer['rows'][1]['state'], 'Unknown', 'The node does not answer over SSH.'));

// The default is the first row, not the own folder of the node.
$pools([1 => [1 => null] + $own, 2 => ['/data/images', 1, 1, 'abcd-1234', 53687091200]]);
$row = $view($render())['rows'][0];
$is('the default is the first row, with a badge', [2, true], [$row['id'], $has($row['default'], 'badge', 'Default')]);
$t->check("the minimum has its unit: {$row['minFree']}", 1 === preg_match('/^50(\.0+)? GiB$|^50(\.0+)? GB$/', $row['minFree']));
$is('and its number to sort by', 53687091200, $row['minFreeBytes']);
$is('no minimum reads None', 'None', $view($render())['rows'][1]['minFree']);
$is('the modal gets the minimum as a number and a unit', ['50', 'GB'], [$row['edit']['minFree'], $row['edit']['unit']]);

$pools([1 => $own, 2 => $data]);
foreach ([1 => 0, 2 => 2] as $id => $generation) {
    $pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageGeneration`) VALUES ($id, 'i$id', 'i$id', $generation)");
    $pdo->exec("INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES ($id, 1, 2)");
}
$row = $view($render())['rows'][1];
$is('the images of a pool', ['2', 2], [strtok($row['images'], '<'), $row['imageCount']]);

// ---- who asks -----------------------------------------------------------------
foreach (SPP_SUBS as $name) {
    $is("$name takes storagenode.edit", 'storagenode.edit', Authorization::resolvePagePermission('storagenode', $name, true));
}
$fields = ['poolpath' => '/data/new', 'pool' => '2', 'minfree' => '5', 'unit' => 'GB', 'enabled' => '0'];
$count = static function () use ($pdo): array {
    return $pdo->query('SELECT `snpID`, `snpPath`, `snpDefault`, `snpEnabled`, `snpMinFree` FROM `storageNodePaths` ORDER BY `snpID`')
        ->fetchAll(\PDO::FETCH_NUM);
};
$before = $count();
/** The status of each sub, and that none of them changed a pool. */
$refused = static function (array $subs) use ($post, $fields, $count, $before): array {
    $codes = [];
    foreach ($subs as $sub) {
        $codes[$sub] = $post($sub, $fields)[0];
    }
    return [$codes, $before === $count()];
};
$world([]);
$post('poolstate');
$asked();
$signIn(['storagenode.view']);
$tab = $render();
$shown = $view($tab);
$t->check('view only: the rows, the last state and its time', 2 === count($shown['rows']) && $has($shown['rows'][1]['state'], 'Ready') && $has($shown['at'], 'Read at'));
$t->check(
    'view only: no button but Copy, no modal, and the script knows it',
    !preg_match('#<button(?![^>]*fog-code-copy)#', $tab) && !$has($tab, 'modal') && $has($tab, 'data-may-edit="0"', 'data-may-all="0"')
    && !isset($shown['rows'][1]['edit'])
);
$is('view only: each forged POST is refused', [array_fill_keys(SPP_SUBS, 403), true], $refused(SPP_SUBS));
$is('view only: nothing started ssh', [], $asked());

$signIn(['storagenode.view', 'storagenode.edit']);
$tab = $render();
$t->check(
    'storagenode.edit: Refresh and Edit selected, and no Add or Remove',
    $has($tab, 'id="storagenode-pools-refresh"', 'id="storagenode-pools-edit"', 'id="storagenode-pool-edit-modal"', 'data-may-edit="1"', 'data-may-all="0"')
    && isset($view($tab)['rows'][1]['edit']) && !$has($tab, 'id="storagenode-pools-add"')
    && !$has($tab, 'id="storagenode-pools-remove"') && !$has($tab, 'id="storagenode-pool-add-modal"')
);
$full = ['poolcheck', 'pooladd', 'poolremove'];
$is('storagenode.edit: check, add and remove are refused', [array_fill_keys($full, 403), true], $refused($full));
$is('and they start no ssh', [], $asked());
$is('storagenode.edit: it can read', 200, $post('poolstate')[0]);
$asked();

$hidden = new \ArrayObject([1]);
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'OBJECT_SCOPE_CHECK',
    static function ($arguments) use ($hidden) {
        if ('storagenode' === $arguments['node'] && in_array((int)$arguments['id'], (array)$hidden, true)) {
            $arguments['allowed'] = false;
        }
    }
);
$is(
    'a user of another site: the node is not found, and the rest needs full access',
    [['poolstate' => 404, 'pooledit' => 404] + array_fill_keys($full, 403), true],
    $refused(array_merge(['poolstate', 'pooledit'], $full))
);
$is('and there is no tab', '', $render());
$is('and nothing started ssh', [], $asked());
$hidden->exchangeArray([]);

// A GET, a POST without the token, and the session of a call that waits.
$children = [];
foreach (array_merge(SPP_SUBS, ['storestate', 'storenew']) as $name) {
    foreach (['get' => 'This endpoint accepts POST only.', 'getPost' => 'Method Not Allowed', 'token' => 'CSRF'] as $mode => $want) {
        $children["$mode $name"] = $want;
    }
}
$children += ['session storestate' => 'session closed', 'session storenew' => 'session closed', 'session poolstate' => 'session closed', 'session poolcheck' => 'session closed', 'session poolremove' => 'session open'];
$run = [];
foreach ($children as $name => $want) {
    $process = proc_open(
        [PHP_BINARY, __FILE__],
        [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
        $pipes,
        null,
        array_merge(getenv(), ['SPP_CHILD' => $name, 'SPP_DIR' => $dir, 'SPP_DB' => 'fog_editfield_sppage_' . getmypid()])
    );
    $run[$name] = [$process, $pipes[1]];
}
foreach ($run as $name => list($process, $pipe)) {
    $out = (string)stream_get_contents($pipe);
    proc_close($process);
    $t->check(
        "$name: want {$children[$name]}: $out",
        false !== stripos($out, $children[$name]) && !$has($out, 'REACHED_THE_END')
    );
}
$is('and none of them changed a pool', $before, $count());

// ---- poolstate and poolcheck ----------------------------------------------------
$signIn(null);
$world([]);
$post('poolstate', ['poolpath' => '/etc', 'path' => '/etc']);
$is('poolstate reads no path of the request', ['/images /data/images'], $asked());

$pools([1 => $own]);
$world(['/data/new' => ['mount' => 'UUID="abcd-1234" TARGET="/data" FSTYPE="ext4"']]);
$post('poolstate');
$asked();
list($status, $answer) = $post('poolcheck', ['poolpath' => ' /data/new ']);
$is('a good folder passes', [200, true, false, [], 'ext4 (abcd-1234)', '/data'], [
    $status, $answer['passed'] ?? null, $answer['needsShared'] ?? null, $answer['problems'] ?? null, $answer['type'] ?? null, $answer['mount'] ?? null
]);
$t->check('and has its size', $has((string)($answer['size'] ?? ''), '1000'));
$is('poolcheck reads the node each time', 1, count($asked()));
$post('poolcheck', ['poolpath' => '/data/new']);
$is('also in the same minute', 1, count($asked()));
$typed = "mkdir -p '/data/new one/dev' && chown fogproject: '/data/new one' '/data/new one/dev'";
foreach ([
    'not there' => [['realpath' => '', 'mount' => '', 'size' => ''], '/data/new one', $typed],
    'of another owner' => [['owned' => 'no'], '/data/new one/', $typed],
    'with no dev' => [['dev' => 'no'], '/data/new one', $typed],
    'good' => [[], '/data/new one', ''],
    'that is a link' => [['realpath' => '/data/b', 'owned' => 'no'], '/data/new one', ''],
    'read-only' => [['writable' => 'no'], '/data/new one', ''],
    'of the system' => [['owned' => 'no'], '/etc/x', ''],
    'with a quote' => [['owned' => 'no'], "/data/a'; id; '", '']
] as $label => list($facts, $path, $command)) {
    $world([rtrim($path, '/') => $facts]);
    $is("the command for a folder $label", $command, $post('poolcheck', ['poolpath' => $path])[1]['command'] ?? null);
}
// On this machine FOG looks into the folder first.
$pdo->exec("UPDATE nfsGroupMembers SET ngmHostname = '127.0.0.1' WHERE ngmID = 1");
$look = $dir . '/look';
mkdir($look);
$give = "mkdir -p '$look/dev' && chown fogproject: '$look' '$look/dev'";
foreach ([
    'that is empty' => [[], 'no', $give, 0],
    'of a new disk' => [['lost+found', 'dev'], 'no', $give, 0],
    'with files of another program' => [['ibdata1'], 'no', '', 1],
    'with files, that the storage account owns' => [['img1'], 'yes', $give, 0]
] as $label => list($names, $owned, $command, $said)) {
    foreach (array_diff((array)scandir($look), ['.', '..']) as $old) {
        rmdir("$look/$old");
    }
    foreach ($names as $name) {
        mkdir("$look/$name");
    }
    $world([$look => ['owned' => $owned, 'dev' => 'no']]);
    $answer = $post('poolcheck', ['poolpath' => $look])[1];
    $is("this machine, a folder $label", [$command, $said, false], [
        $answer['command'] ?? null, count(preg_grep('/^FOG shows no command for this folder/', $answer['problems'] ?? [])), $answer['passed'] ?? null
    ]);
}
$pdo->exec("UPDATE nfsGroupMembers SET ngmHostname = '192.0.2.1' WHERE ngmID = 1");
$t->check('the page says that the command changes the owner', $has($render(), 'Use a new or empty folder: the command changes its owner.'));
$pdo->exec("UPDATE nfsGroupMembers SET ngmUser = 'a;id' WHERE ngmID = 1");
$world(['/data/new' => ['owned' => 'no']]);
$is('no command with an account that is no plain name', '', $post('poolcheck', ['poolpath' => '/data/new'])[1]['command'] ?? null);
$pdo->exec("UPDATE nfsGroupMembers SET ngmUser = 'fogproject' WHERE ngmID = 1");
$t->check('the card Commands to run on the node names the storage account', $has($render(), 'give them to the storage account <strong>fogproject</strong>:'));
$world(['/data/new' => ['mount' => 'UUID="abcd-1234" TARGET="/data" FSTYPE="ext4"']]);
$asked();
$answer = $post('poolcheck', ['poolpath' => '/data/"quote'])[1];
$is('a path that the installer refuses', [false, 1], [$answer['passed'] ?? null, count($answer['problems'] ?? [])]);
$world(['/data/new' => ['mount' => 'UUID="9999-0000" TARGET="/" FSTYPE="xfs"']]);
$answer = $post('poolcheck', ['poolpath' => '/data/new'])[1];
$is('a folder on the disk of / passes when the user confirms it', [true, true, 1], [
    $answer['passed'] ?? null, $answer['needsShared'] ?? null, count($answer['problems'] ?? [])
]);
$world(['/data/new' => ['mount' => 'UUID="9999-0000" TARGET="/" FSTYPE="xfs"', 'owned' => 'no']]);
$answer = $post('poolcheck', ['poolpath' => '/data/new'])[1];
$is('but not with another problem', [false, true, 2], [
    $answer['passed'] ?? null, $answer['needsShared'] ?? null, count($answer['problems'] ?? [])
]);

// ---- pooladd ------------------------------------------------------------------
$add = ['poolpath' => '/data/new', 'minfree' => '', 'unit' => 'GB', 'poolshared' => '0'];
$pathOf = static function () use ($pdo): array {
    return $pdo->query('SELECT `snpPath`, `snpMinFree` FROM `storageNodePaths` WHERE `snpID` > 1')->fetchAll(\PDO::FETCH_NUM);
};
$is('a folder with a problem is not added, whatever the page says', [409, []], [$post('pooladd', $add)[0], $pathOf()]);
$world(['/data/new' => ['mount' => 'UUID="9999-0000" TARGET="/" FSTYPE="xfs"']]);
$is('a shared disk that nobody confirmed', [409, []], [$post('pooladd', $add)[0], $pathOf()]);
list($status, $answer) = $post('pooladd', ['poolshared' => '1'] + $add);
$is('a confirmed one is added, and an empty minimum is 0', [200, 'Storage pool added.', [['/data/new', '0']]], [
    $status, $answer['msg'] ?? null, array_map(static function (array $row): array {
        return array_map('strval', $row);
    }, $pathOf())
]);

// ---- the minimum --------------------------------------------------------------
$pools([1 => $own, 2 => [4 => 7] + $data]);
$min = static function (string $number, string $unit = 'GB') use ($post, $stored): array {
    return [$post('pooledit', ['pool' => '2', 'minfree' => $number, 'unit' => $unit])[0], $stored('snpMinFree', 2)];
};
foreach ([
    ['0', 'GB', 200, '0'],
    ['50', 'GB', 200, '53687091200'],
    ['', 'TB', 200, '0'],
    ['1.5', 'TB', 200, '1649267441664'],
    ['8388607', 'TB', 200, '9223370937343148032'],
    // Refused: each keeps the value before it.
    ['8388608', 'TB', 400, '9223370937343148032'],
    ['99999999999999999999999', 'GB', 400, '9223370937343148032'],
    ['-1', 'GB', 400, '9223370937343148032'],
    ['1e3', 'GB', 400, '9223370937343148032'],
    ['many', 'GB', 400, '9223370937343148032'],
    ['5', 'PB', 400, '9223370937343148032']
] as list($number, $unit, $status, $value)) {
    $is("a minimum of '$number' $unit", [$status, $value], $min($number, $unit));
}

// ---- pooledit and poolremove ----------------------------------------------------
$pools([1 => $own, 2 => [4 => 7] + $data]);
$answer = $post('pooledit', ['pool' => '2', 'enabled' => '0']);
$is('Enabled off changes nothing else', [200, '0', '7'], [$answer[0], $stored('snpEnabled', 2), $stored('snpMinFree', 2)]);
$t->check('and it says that the export stays', $has((string)($answer[1]['warning'] ?? ''), 'stays exported over NFS'));
$is('on again, and the default', [200, '1', '1', null], [
    $post('pooledit', ['pool' => '2', 'enabled' => '1', 'default' => '1'])[0], $stored('snpEnabled', 2), $stored('snpDefault', 2), $stored('snpDefault', 1)
]);
$is('a value that is no switch', 400, $post('pooledit', ['pool' => '2', 'enabled' => 'maybe'])[0]);
$post('pooledit', ['pool' => '1', 'default' => '1']);
list($status, $answer) = $post('poolremove', ['pool' => '2']);
$is('a pool with images stays, with the reason', [409, '/data/images'], [$status, $stored('snpPath', 2)]);
$t->check('the reason has the number of images: ' . ($answer['error'] ?? ''), $has((string)($answer['error'] ?? ''), '2 images use this pool'));
$pdo->exec('DELETE FROM `imageOnNode`');
$pdo->exec('DELETE FROM `images`');
list($status, $answer) = $post('poolremove', ['pool' => '2']);
$is('an empty pool goes', [200, null], [$status, $stored('snpPath', 2)]);
$t->check('and it says that the export stays', $has((string)($answer['warning'] ?? ''), 'stays exported over NFS'));
foreach (['pooledit' => ['enabled' => '0'], 'poolremove' => []] as $name => $more) {
    list($status, $answer) = $post($name, ['pool' => '2'] + $more);
    $is("$name of a pool that another user removed", [404, true], [$status, $has((string)($answer['error'] ?? ''), 'not found')]);
}
// ---- a table that cannot be read (#4630) ----------------------------------------
// sendFail() attaches the reference before the stub receives the reply.
$logged = static function (callable $work) use ($dir): array {
    $was = (string)ini_set('error_log', $dir . '/log');
    try {
        $answer = $work();
    } finally {
        ini_set('error_log', $was);
        $log = (string)@file_get_contents($dir . '/log');
        @unlink($dir . '/log');
    }
    return [$answer, $log];
};
$plain = 'The database reported an error. The fault log has the details.';
foreach (['poolstate', 'poolremove'] as $name) {
    $pdo->exec('RENAME TABLE `storageNodePaths` TO `storageNodePathsAway`');
    try {
        list($answer, $log) = $logged(static function () use ($post, $name): array {
            return $post($name, ['pool' => '2']);
        });
    } finally {
        $pdo->exec('RENAME TABLE `storageNodePathsAway` TO `storageNodePaths`');
    }
    $is("$name with no table: a 500 with a plain text", [500, $plain], [$answer[0], $answer[1]['error'] ?? null]);
    $hasId = 1 === preg_match('/^urn:fog:request:([0-9a-f]{32})$/D', $answer[1]['instance'] ?? '', $match);
    $t->check(
        "$name with no table: one entry of the server log has the cause: $log",
        $hasId && 'server.internal' === ($answer[1]['code'] ?? '')
        && 1 === substr_count($log, 'FOG API ')
        && 1 === preg_match('/FOG API ' . $match[1] . '\b.* sendFail: .*storageNodePaths/', $log)
    );
}
/** Gives sendFail() this exception. */
$fail = static function (\Exception $e) use ($newPage, $logged): array {
    return $logged(static function () use ($newPage, $e): array {
        try {
            FogTestHarness::callStatic(get_class($newPage()), 'sendFail', [$e, 'Fail']);
        } catch (EfdSent $sent) {
            return [(int)$sent->status, $sent->body];
        }
        return [0, []];
    });
};
list($answer, $log) = $fail(new \Exception("SQLSTATE[23000]: Duplicate entry 'secret' for key 'x'\nSQL: INSERT\nParams: secret"));
$hasId = 1 === preg_match('/^urn:fog:request:([0-9a-f]{32})$/D', $answer[1]['instance'] ?? '', $match);
$is('a plain exception with the text of the driver does not reach the page', [
    500, ['error' => $plain, 'title' => 'Fail', 'code' => 'server.internal', 'instance' => 'urn:fog:request:' . ($match[1] ?? '')]
], $answer);
$t->check(
    "its log entry has the cause on one line, without the values: $log",
    $hasId && 1 === preg_match(
        "/FOG API $match[1]\b.* sendFail: SQLSTATE\\[23000\\]: Duplicate entry '\\.\\.\\.' for key 'x'\r?$/m",
        $log
    ) && !$has($log, 'secret')
);
list($answer, $log) = $fail(new \Exception('The pool was not found.', 404));
$is('a refusal keeps its status and text, and writes no entry', [404, 'The pool was not found.', ''], [$answer[0], $answer[1]['error'] ?? null, $log]);
$is('each change has its audit row', ['added' => 1, 'removed' => 1], array_map('intval', $pdo->query(
    "SELECT SUBSTRING_INDEX(`alType`, '.', -1), COUNT(*) FROM `auditLog`"
    . " WHERE `alType` IN ('storagenode.pool.added', 'storagenode.pool.removed') AND `alOutcome` = 'allowed' GROUP BY 1 ORDER BY 1"
)->fetchAll(\PDO::FETCH_KEY_PAIR)));

// ---- values with a tag or a quote -----------------------------------------------
// The rules refuse such a path. The page must not depend on that.
$evil = '/data/<b>x</b></script>&lt;i&gt;';
$pools([1 => $own, 2 => [$evil, null, 1, '<b>u', 0], 3 => ["/data/it's", null, 1, 'abcd-1234', 0]]);
$world(['/data/new' => ['mount' => 'UUID="abcd-1234" TARGET="/da<b>ta" FSTYPE="ext4"']]);
$tab = $render();
$shown = $view($tab);
$t->check('a path with a tag cannot end the data of the script', !$has($tab, '<b>') && !$has($tab, '</b>') && 3 === count($shown['rows']));
$t->check('and is text in the row', $has($shown['rows'][1]['path'], '/data/&lt;b&gt;x') && $has($shown['rows'][1]['path'], '&lt;b&gt;u') && !$has($shown['rows'][1]['path'], '<b>'));
$t->check(
    'neither path gets into a command',
    2 === substr_count($shown['commands'], 'No command for') && 1 === substr_count($shown['commands'], '<pre') && !$has($shown['commands'], '<b>')
);
$post('poolstate');
$shown = $view($render());
$t->check('also not into the command of a state', !$has(implode(array_column($shown['rows'], 'state')), "it&#039;s", '<code'));
$is('the mount folder comes back as it is, and the script writes it as text', '/da<b>ta', $post('poolcheck', ['poolpath' => '/data/new'])[1]['mount'] ?? null);
$pools([1 => $own]);
foreach (['fog project', 'fog;id', '$(id)', '-R'] as $account) {
    $pdo->prepare('UPDATE `nfsGroupMembers` SET `ngmUser` = ? WHERE `ngmID` = 1')->execute([$account]);
    $t->check("the account '$account' gets into no command", !$has($view($render())['commands'], '<pre'));
}

// ---- a node with an empty required setting --------------------------------------
// Its page opens, so that a person can repair it (#4571). StoragePools refuses
// such a node, so the page has no Storage Pools tab, and the rest must render.
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmPass` = '' WHERE `ngmID` = 1");
$pdo->exec("INSERT INTO `nodeShares` (`nshNodeID`, `nshName`, `nshKind`, `nshAccess`, `nshPath`, `nshWho`, `nshState`, `nshRev`, `nshReported`, `nshMachine`)"
    . " VALUES (1, 'share1', 'nfs', 'read-only', '/share1', '{}', 'on', 'r', NOW(), '')");
efdRequest('storagenode', '', []);
$GLOBALS['id'] = 1;
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();
$got = '';
try {
    $newPage()->edit();
} catch (\Throwable $e) {
    $got = $e->getMessage();
}
$html = (string)ob_get_clean();
$t->check("the page of a node with no password renders: $got", '' === $got && $has($html, 'id="storagenode-general"', 'id="storagenode-shares"', 'share1'));
$t->check('and has no Storage Pools tab', !$has($html, 'id="storagenode-pools"'));

$t->finish();
