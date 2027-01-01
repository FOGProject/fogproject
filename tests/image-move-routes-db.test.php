<?php
/**
 * The storage pools of an image on the REST API (#3128): read them, start a
 * move, retry it, cancel it.
 *
 * THE RISK. A move takes an image away from deploys for a while, so a token
 * without image.edit, or outside the scope of the image, the storage node or a
 * storage group of the image, must start and end nothing. And a user must not
 * learn from an answer what a site hides, nor a fact of a pool that is not theirs
 * to know: its free space, its minimum, its UUID or its state.
 *
 * Each request runs in its own process, through the real router, sign-in and
 * ImageMoveJob. The storage node accepts each move: tests/lib/image-move-ssh.php.
 *
 *  1. The permission of each route.
 *  2. The read, with and without a move, in each state.
 *  3. What a site hides.
 *  4. The start, the retry and the cancel, and each refusal.
 *  5. The documents say what the answers have.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-move-routes-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * The rig of a request in a child process. IMR_NODE is the folder of the stub
 * that answers for the storage node, and IMR_DENY has the objects that the user
 * may not see, each as node:ID.
 *
 * @return void
 */
function apiRouteRigHook()
{
    require_once __DIR__ . '/lib/image-move-ssh.php';
    require_once __DIR__ . '/lib/pool-ssh-stub.php';
    PoolSshStub::useWorld((string)getenv('IMR_NODE'));
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', new MoveYesSsh());
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new IejProbe());
    // No node is this server, so each one is asked for its SSH port.
    FogTestHarness::setStatic('FOGBase', 'ips', []);
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'OBJECT_SCOPE_CHECK',
        static function ($arguments) {
            if (in_array($arguments['node'] . ':' . $arguments['id'], explode(',', (string)getenv('IMR_DENY')), true)) {
                $arguments['allowed'] = false;
            }
        }
    );
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image move routes DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/image-move-rig.php';

use FOG\Base\FOGBase;
use FOG\Router\OpenAPI;
use FOG\Router\V2OpenAPI;
use FOG\Util\ImageMoveJob;

$rig = new IejRig('imagemoveroutes');
$m = new MoveRig($rig);
$t = new FogChecks();
require_once __DIR__ . '/lib/image-move-ssh.php';
FogTestHarness::setStatic('FOGBase', 'FOGSSH', new MoveYesSsh());
// MoveRig put the stub of the node first in the path.
$node = dirname(explode(':', (string)getenv('PATH'))[0]);

/**
 * A new world, and a move in this state, '' for none.
 *
 * The start is a real one. A failed move has no copy left to delete.
 */
$at = static function (string $state, string $set = '') use ($rig, $m): void {
    $m->seed();
    foreach (['users', 'os', 'apiTokens'] as $table) {
        $rig->sql("DELETE FROM `$table`");
    }
    wsafeSeed($rig->db);
    $issue = $rig->db->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (1, ?, ?, 1, ?)');
    foreach (['edit' => ['image.view', 'image.edit'], 'view' => ['image.view'], 'sees' => ['image.view', 'storagenode.view'], 'none' => ['host.view']] as $who => $scopes) {
        $issue->execute([$who, hash('sha256', "fog_imr_$who"), json_encode($scopes)]);
    }
    if ('' !== $state) {
        ImageMoveJob::request(1, 1, MoveRig::TO);
        $rig->sql("UPDATE imageMoveJobs SET imjState = '$state', imjUser = 'admin', imjNewGone = " . (int)('failed' === $state) . ('' === $set ? '' : ", $set"));
    }
    if ('failed' === $state) {
        $rig->sql('UPDATE imageOnNode SET ionMoving = 0');
    }
    // A site that hides the master node of a group hides the group too.
    $rig->sql("UPDATE nfsGroupMembers SET ngmIsMasterNode = '0' WHERE ngmID = 1", "UPDATE nfsGroupMembers SET ngmIsMasterNode = '1' WHERE ngmID = 2");
};
/** @return array [status, body, the raw body] */
$http = static function (string $method, string $uri, string $body, string $who, string $deny) use ($rig, $node): array {
    $r = wsafeRequest(__FILE__, $rig->database, $method, $uri, $body, [
        'HTTPS' => 'on', 'IMR_NODE' => $node, 'IMR_DENY' => $deny, 'HTTP_AUTHORIZATION' => "Bearer fog_imr_$who"
    ], false);
    return [$r['status'], json_decode($r['body'], true) ?: [], $r['body']];
};
$ask = static function (string $api, string $what, $body = '', string $who = 'edit', string $deny = '', int $id = 1) use ($http): array {
    $paths = 'v2' === $api
        ? ['read' => 'pools', 'move' => 'actions/move-to-pool', 'retry' => 'actions/retry-pool-move', 'cancel' => 'actions/cancel-pool-move']
        : ['read' => 'pools', 'move' => 'pools/move', 'retry' => 'pools/retry', 'cancel' => 'pools/cancel'];
    $base = ['unversioned' => '/fog/image', 'v1' => '/fog/api/v1/image', 'v2' => '/fog/api/v2/images'][$api];
    return $http('read' === $what ? 'GET' : 'POST', "$base/$id/$paths[$what]", is_string($body) ? $body : (string)json_encode($body), $who, $deny);
};
$pair = static function (string $api, $nodeID = 1, $poolID = MoveRig::TO): array {
    return 'v2' === $api ? ['nodeId' => $nodeID, 'poolId' => $poolID] : ['nodeID' => $nodeID, 'poolID' => $poolID];
};
$why = static function (array $body): string {
    return (string)($body['errors'][0]['message'] ?? $body['error'] ?? $body['detail'] ?? '');
};
/** Has a text a fact of a pool that the API does not give? */
$leaks = static function (string $raw): array {
    return array_values(array_filter(['aaaa-1111', 'bbbb-2222', 'uuid', 'UUID', 'free', 'Free', 'minimum', 'ready', '8000000000'], static function (string $fact) use ($raw): bool {
        return false !== strpos($raw, $fact);
    }));
};
/** @phpstan-impure */
$world = static function () use ($rig, $m): array {
    return [$rig->db->query('SELECT * FROM imageMoveJobs')->fetchAll(\PDO::FETCH_ASSOC), $m->pool(), $m->isFenced(), $m->audit()];
};
$apis = ['unversioned', 'v1', 'v2'];
$from = ['id' => MoveRig::FROM, 'path' => $m->from];
$to = ['id' => MoveRig::TO, 'path' => $m->to];
// Node 4 is turned off. Only node 1 has pools with a record.
$nodes = [['id' => 1, 'name' => 'node1', 'pool' => $from, 'targets' => [$to]]];
foreach ([2, 3, 4] as $id) {
    $nodes[] = ['id' => $id, 'name' => "node$id", 'pool' => ['id' => null, 'path' => $rig->root . "/n$id"], 'targets' => []];
}
$noMove = 'This image has no move.';

// ---------------------------------------------------------- 1. the permissions
$at('');
$before = $world();
foreach ($apis as $api) {
    foreach (['read' => 'none', 'move' => 'view', 'retry' => 'view', 'cancel' => 'view'] as $what => $who) {
        $body = 'move' === $what ? $pair($api) : '';
        [$status, , $raw] = $ask($api, $what, $body, $who);
        $t->check("$api, the $what with a token of '$who' is a 403: $status $raw", 403 === $status);
        [$status] = $ask($api, $what, $body, 'edit', '', 99);
        $t->check("$api, the $what of a missing image is a 404: $status", 404 === $status);
        [$status, , $raw] = $ask($api, $what, $body, 'edit', 'image:1');
        $t->check("$api, the $what of an image of another site: $status $raw", ('unversioned' === $api ? 403 : 404) === $status && false === strpos($raw, 'Win11'));
    }
}
$t->check('...and nothing changed', $before === $world());

// ----------------------------------------------------------------- 2. the read
foreach ($apis as $api) {
    [$status, $body, $raw] = $ask($api, 'read', '', 'view');
    $t->check("$api, the read with no move, with image.view only: $status $raw", 200 === $status && ['nodes' => $nodes, 'job' => null] === $body && [] === $leaks($raw));
}
$utc = static function (string $stored): string {
    return gmdate('Y-m-d\TH:i:s\Z', (new \DateTime($stored, FOGBase::storageTimeZone()))->getTimestamp());
};
$moved = $nodes;
$moved[0] = ['id' => 1, 'name' => 'node1', 'pool' => $to, 'targets' => [$from]];
foreach ([
    'queued' => ['', []], 'copying' => ['', ['new']], 'staged' => ['', ['new', 'target']], 'failed' => ["imjReason = 'Disk X is off.', imjPlan = JSON_SET(imjPlan, '$.short', 'It stopped.')", ['target']],
    'switched' => ["imjReason = 'Disk X is off.', imjPlan = JSON_SET(imjPlan, '$.short', 'It waits.')", ['old']], 'retiring' => ['imjDeleting = 1', ['aside']]
] as $state => [$set, $names]) {
    $at($state, $set);
    $isMoved = in_array($state, ['switched', 'retiring'], true);
    $isMoved && $rig->sql('REPLACE INTO imageOnNode (ionImageID, ionNodeID, ionPathID, ionMoving) VALUES (1, 1, ' . MoveRig::TO . ', 0)');
    $paths = ['new' => $m->aside('new'), 'target' => $m->to . '/win11', 'old' => $m->from . '/win11', 'aside' => $m->aside('old')];
    $row = $rig->db->query('SELECT imjCreated, imjUpdated FROM imageMoveJobs')->fetch(\PDO::FETCH_NUM);
    foreach ($apis as $api) {
        [$status, $body, $raw] = $ask($api, 'read', '', 'view');
        $message = $body['job']['message'] ?? '';
        $want = [
            'v2' === $api ? 'nodeId' : 'nodeID' => 1, 'from' => $from, 'to' => $to, 'state' => $state, 'message' => $message, 'needsHelp' => 'failed' === $state,
            'folders' => array_map(static function (string $name) use ($paths, $state): array {
                return ['path' => $paths[$name], 'incomplete' => 'retiring' === $state];
            }, $names),
            'createdBy' => 'admin', 'created' => $utc($row[0]), 'updated' => $utc($row[1]), 'canRetry' => 'failed' === $state, 'canCancel' => true
        ];
        $t->check("$api, the read of a move that is $state: $status $raw", 200 === $status && ['nodes' => $isMoved ? $moved : $nodes, 'job' => $want] === $body
            && [] === $leaks($raw) && '' !== $message
            && (['failed' => 'It stopped.', 'switched' => 'FOG tries again in a minute. It waits.'][$state] ?? $message) === $message);
        $full = $ask($api, 'read', '', 'sees')[1]['job']['message'] ?? '';
        $t->check("$api, $state: a user who may see the storage node reads the whole reason: $full",
            (['failed' => 'Disk X is off.', 'switched' => 'FOG tries again in a minute. Disk X is off.'][$state] ?? $message) === $full);
    }
}
$at('failed', "imjReason = 'Disk X is off.'");
foreach ($apis as $api) {
    $said = $ask($api, 'read', '', 'view')[1]['job']['message'] ?? '';
    $t->check("$api, a stored reason with no short text: $said", 'The storage pool cannot be used now.' === $said);
}
$at('');
$rig->sql("UPDATE nfsGroupMembers SET ngmIsExternal = '1' WHERE ngmID = 2", "UPDATE nfsGroupMembers SET ngmIsEnabled = '0' WHERE ngmID = 1");
[$status, $body, $raw] = $ask('v1', 'read');
$t->check("an external storage node is not there, and one that is turned off has no targets: $status $raw", [1, 3, 4] === array_column($body['nodes'], 'id')
    && $from === $body['nodes'][0]['pool'] && [] === $body['nodes'][0]['targets']);
$at('');
$rig->sql('UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpID = ' . MoveRig::TO);
[, $body, $raw] = $ask('v1', 'read');
$t->check("a pool that is turned off is no target: $raw", [] === $body['nodes'][0]['targets']);
$rig->sql('DELETE FROM storageNodePaths WHERE snpID = ' . MoveRig::FROM);
[, $body, $raw] = $ask('v1', 'read');
$t->check("the own folder with no record has no ID and no targets: $raw", ['id' => null, 'path' => $m->from] === $body['nodes'][0]['pool'] && [] === $body['nodes'][0]['targets']);
$at('queued', "imjUser = ''");
[, $body, $raw] = $ask('v1', 'read');
$t->check("a move with no user: createdBy is null: $raw", null === $body['job']['createdBy']);

// ------------------------------------------------------- 3. what a site hides
foreach ($apis as $api) {
    foreach (['storagenode:1' => 3, 'storagegroup:2' => 0] as $deny => $seen) {
        $at('');
        $none = [];
        foreach (['read', 'retry', 'cancel'] as $what) {
            [$status, $body] = $ask($api, $what, '', 'edit', $deny);
            unset($body['instance']);
            $none[$what] = [$status, $body];
        }
        $t->check("$api, $deny is hidden: the read has $seen nodes: " . json_encode($none['read']), $seen === count($none['read'][1]['nodes']) && !in_array(1, array_column($none['read'][1]['nodes'], 'id'), true));
        [$status, $body, $raw] = $ask($api, 'move', $pair($api), 'edit', $deny);
        $t->check("$api, $deny is hidden: the start names nothing: $status $raw", ('v2' === $api ? 422 : 404) === $status && false === strpos($raw, 'node1') && false === strpos($raw, $rig->root));
        $at('failed', "imjReason = 'Look at $m->from'");
        $before = $world();
        foreach ($none as $what => $want) {
            [$status, $body, $raw] = $ask($api, $what, '', 'edit', $deny);
            unset($body['instance']);
            $t->check("$api, $deny is hidden: the $what answers as with no move: $status $raw", $want === [$status, $body]);
        }
        $t->check("$api, $deny is hidden: the retry and the cancel changed nothing", $before === $world());
    }
    // The user sees node 2 and not the node of the job.
    foreach (['queued', 'failed'] as $state) {
        $at($state);
        $before = $world();
        [$status, $body, $raw] = $ask($api, 'move', $pair($api, 2), 'edit', 'storagenode:1');
        $t->check("$api, a start beside a hidden move that is $state tells nothing of it: $status $raw", 409 === $status
            && 'This image cannot be moved now.' === $why($body) && false === strpos($raw, 'node1') && $before === $world());
    }
}

// ------------------------------------------- 4. the start, the retry, the cancel
foreach ($apis as $api) {
    $at('');
    $before = $world();
    $bad = 'v2' === $api ? 422 : 400;
    foreach (['no node' => array_slice($pair($api), 1), 'a text' => $pair($api, 1, (string)MoveRig::TO), 'zero' => $pair($api, 0), 'nothing' => '{}'] as $what => $body) {
        [$status, , $raw] = $ask($api, 'move', $body);
        $t->check("$api, a start with $what is a $bad: $status $raw", $bad === $status);
    }
    foreach (['the pool of now' => $pair($api, 1, MoveRig::FROM), 'a pool of no node' => $pair($api, 1, 999)] as $what => $body) {
        [$status, $body, $raw] = $ask($api, 'move', $body);
        $t->check("$api, a start to $what is a 409 with a sentence: $status $raw", 409 === $status && '.' === substr($why($body), -1) && [] === $leaks($raw));
    }
    $t->check("$api, no refused start changed a thing", $before === $world());
    foreach (['retry', 'cancel'] as $what) {
        [$status, $body, $raw] = $ask($api, $what);
        $t->check("$api, the $what with no move: $status $raw", 409 === $status && $noMove === $why($body));
    }

    [$status, $body, $raw] = $ask($api, 'move', $pair($api));
    [, $read] = $ask($api, 'read');
    $t->check("$api, the start is a 202 with the job of the read: $status $raw", 202 === $status && 'queued' === $m->state() && ['job' => $read['job']] === $body
        && ['queued', 'snapshot', [], false] === [$body['job']['state'], $body['job']['createdBy'], $body['job']['folders'], $body['job']['canRetry']]
        && 0 === strpos($m->audit(), 'image.move.requested'));
    $before = $world();
    [$status, , $raw] = $ask($api, 'move', $pair($api));
    $t->check("$api, a second start is a 409: $status $raw", 409 === $status && $before === $world());
    [$status, , $raw] = $ask($api, 'retry');
    $t->check("$api, a retry of a move that is not stopped is a 409: $status $raw", 409 === $status && $before === $world());
    [$status, $body, $raw] = $ask($api, 'cancel');
    $t->check("$api, a cancel before the copy leaves no folder: $status $raw", 200 === $status && ['folders' => []] === $body && '' === $m->state());

    $at('failed');
    [$status, $body, $raw] = $ask($api, 'retry');
    $t->check("$api, a retry of a stopped move is a 202 with the job: $status $raw", 202 === $status && 'queued' === $m->state() && 'queued' === ($body['job']['state'] ?? ''));

    $at('retiring', 'imjDeleting = 1');
    $aside = $m->aside('old');
    $other = efdConnect($rig->database);
    $lock = $other->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute(['fog_landing_' . md5($rig->database . '|image|1')]);
    if ($t->check('the test holds the lock of the image', 1 === (int)$lock->fetchColumn())) {
        [$status, $body, $raw] = $ask($api, 'cancel');
        $t->check("$api, a cancel while FOG works on the files: $status $raw", 409 === $status && false !== strpos($why($body), 'Try again') && 'retiring' === $m->state());
        [, $body, $raw] = $ask($api, 'read');
        $t->check("$api, ...and the read says so: $raw", false === $body['job']['canCancel'] && false !== strpos($body['job']['message'], 'you cannot cancel'));
    }
    $lock = $other = null;
    [, $body, $raw] = $ask($api, 'read');
    $t->check("$api, FOG is ready with the files, and the read says so: $raw", true === $body['job']['canCancel'] && false === strpos($body['job']['message'], 'you cannot cancel'));
    [$status, $body, $raw] = $ask($api, 'cancel');
    $t->check("$api, a cancel names the folder that can stay: $status $raw", 200 === $status && ['folders' => [['path' => $aside, 'incomplete' => true]]] === $body && '' === $m->state());
}

// ------------------------------------------------------------ 5. the documents
$json = static function (array $operation, string $status): array {
    return $operation['responses'][$status]['content']['application/json']['schema'] ?? [];
};
$at('retiring');
foreach (['unversioned' => false, 'v1' => true] as $which => $versioned) {
    $paths = OpenAPI::document($versioned)['paths'];
    [, $body] = $ask($which, 'read');
    $read = $json($paths['/image/{id}/pools']['get'], '200')['properties'];
    $job = $read['job']['properties'];
    $t->check("the $which document has the fields of the read", array_keys($read) === array_keys($body) && array_keys($job) === array_keys($body['job'])
        && array_keys($read['nodes']['items']['properties']) === array_keys($body['nodes'][0])
        && array_keys($job['folders']['items']['properties']) === array_keys($body['job']['folders'][0]));
    foreach (['move' => ['202', 'job'], 'retry' => ['202', 'job'], 'cancel' => ['200', 'folders']] as $what => [$status, $key]) {
        $post = $paths["/image/{id}/pools/$what"]['post'] ?? [];
        $t->check("the $which document has the $what, with $status and 409", [$key] === array_keys($json($post, $status)['properties'] ?? [])
            && isset($post['responses']['404'], $post['responses']['409']));
    }
}
$document = V2OpenAPI::document();
$schemas = $document['components']['schemas'];
[, $body] = $ask('v2', 'read');
$t->check('the v2 document has the fields of the read', $schemas['ImagePools']['required'] === array_keys($body)
    && array_keys($schemas['ImagePoolNode']['properties']) === array_keys($body['nodes'][0])
    && $schemas['ImagePoolJob']['required'] === array_keys($body['job'])
    && array_keys($schemas['ImagePoolFolder']['properties']) === array_keys($body['job']['folders'][0]));

$at('');
$rig->sql("INSERT INTO imageArchive (iaImageID, iaGeneration, iaNodeID, iaState) VALUES (1, 42, 1, 'archived')");
$archived = ['kind' => 'archives', 'nodeId' => 1, 'poolId' => MoveRig::TO];
[$status] = $ask('v2', 'move', $archived);
$t->check('an archive move needs an explicit source pool', 422 === $status);
[$status] = $ask('v2', 'move', $archived + ['sourcePoolId' => 0], 'view');
$t->check('an image viewer cannot start an archive move', 403 === $status);
[$status, $body] = $ask('v2', 'read');
$t->check('v2 offers a move from the node’s own store', 200 === $status && 0 === ($body['archives'][0]['source']['id'] ?? null));
[$status, $body] = $ask('v2', 'move', $archived + ['sourcePoolId' => 0]);
$t->check('v2 starts an archive move without fencing Current', 202 === $status && 'archives' === ($body['job']['kind'] ?? '') && !$m->isFenced());
[$status, $body] = $ask('v2', 'cancel');
$t->check('v2 can cancel while the node is silent', 200 === $status && ['folders' => []] === $body && '' === $m->state());

$t->finish();
