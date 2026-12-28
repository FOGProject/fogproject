<?php
/**
 * A boot that captures over NFS ends the upload token of an earlier boot (#4130).
 *
 * TaskQueue::_moveUpload() takes the HTTPS folder while the task stores an
 * upload token hash. A USB boot, an http:// boot and a boot with no fogpin=
 * capture over NFS and ask hostinfo.php for no token. When an earlier boot of
 * the task had one, a partial upload could replace the good image.
 *
 * Any computer that knows the MAC of a host can make the same request. So the
 * token ends only for the address that it was sent to. This runs the real
 * UploadToken::forTask() on a real database, because the rule is in the WHERE
 * of one UPDATE.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/upload-token-new-boot-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP upload token of an earlier boot: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';

use FOG\Base\FOGBase;
use FOG\Net\UploadToken;

FogTestHarness::boot('upload-token-new-boot-db');
$pdo = namedDbOpen();
$t = new FogChecks();

/**
 * A model stand-in: get() and set() over an array.
 */
class NewBootFakeModel
{
    /** @var array */
    public $f;

    public function __construct(array $f)
    {
        $this->f = $f;
    }

    public function get($k)
    {
        return $this->f[$k] ?? null;
    }

    public function set($k, $v)
    {
        $this->f[$k] = $v;
        return $this;
    }
}

$pdo->exec(
    'CREATE TABLE `tasks` (`taskID` int PRIMARY KEY, '
    . "`taskUploadTokenHash` char(64) NOT NULL DEFAULT '', "
    . "`taskUploadIP` varchar(45) NOT NULL DEFAULT '')"
);
$stored = function (int $id) use ($pdo): string {
    return (string)$pdo->query("SELECT `taskUploadTokenHash` FROM `tasks` WHERE `taskID` = $id")->fetchColumn();
};
$type = new class {
    public function isCapture()
    {
        return true;
    }

    public function isMulticast()
    {
        return false;
    }
};
$node = new NewBootFakeModel([
    'id' => 7, 'ip' => '10.0.0.5', 'webroot' => 'fog', 'path' => '/images',
    'ftppath' => '/images', 'serveHttps' => 1, 'acceptUpload' => 1,
    'tlsPin' => base64_encode(hash('sha256', 'node key', true)),
]);
// One hostinfo.php request: it loads the task, then calls forTask(). The
// UPDATE and the address of the requester are the real ones.
$request = function (int $id, string $ip, bool $asked, ?string $loaded = null, bool $offer = true) use ($stored, $type, $node): array {
    FogTestHarness::setStatic(FOGBase::class, 'remoteaddr', $ip);
    $task = new NewBootFakeModel([
        'id' => $id, 'hostID' => 4, 'storagenodeID' => 7,
        'uploadTokenHash' => $loaded ?? $stored($id),
    ]);
    return UploadToken::forTask($task, $type, $node, $asked, [
        'mac' => function () {
            return '00:11:22:33:44:55';
        },
        'isLocal' => function () {
            return false;
        },
        'prepare' => function () use ($offer) {
            return $offer;
        },
    ]);
};
$pc = '10.0.0.50';
$other = '10.0.0.66';
$pdo->exec('INSERT INTO `tasks` (`taskID`) VALUES (1), (2), (3), (4), (5), (6)');

// The bug: HTTPS first, then a boot of the same PC that uses NFS.
$first = $request(1, $pc, true);
$t->check('the first boot gets a token', '' !== $first['fogcontentuptoken'] && hash('sha256', $first['fogcontentuptoken']) === $stored(1));
$request(2, $other, true);
$none = $request(1, $pc, false);
$t->check('a later boot of the PC that does not ask ends the token, so checkout takes the NFS folder', '' === $stored(1));
$t->check('that boot gets no upload values', array_fill_keys(UploadToken::NAMES, '') === $none);
$t->check('the token of another task stays', '' !== $stored(2));
$request(1, $pc, false);
$t->check('a repeat of that boot changes nothing', '' === $stored(1));

// The same request from another computer.
$held = $request(3, $pc, true);
$heldHash = hash('sha256', $held['fogcontentuptoken']);
$request(3, $other, false);
$t->check('another computer that does not ask cannot end a running capture', $heldHash === $stored(3));
$request(3, '', false);
$t->check('a request with no address cannot end it', $heldHash === $stored(3));

// A second try over HTTPS.
$again = $request(3, $pc, true);
$t->check('a second boot over HTTPS replaces the token', $held['fogcontentuptoken'] !== $again['fogcontentuptoken'] && hash('sha256', $again['fogcontentuptoken']) === $stored(3));

// The address belongs to the newest token.
$moved = $request(3, '2001:db8::50', true);
$request(3, $pc, false);
$t->check('the address of an earlier token cannot end a newer one', hash('sha256', $moved['fogcontentuptoken']) === $stored(3));
$request(3, '2001:db8::50', false);
$t->check('the address of the newest token ends it', '' === $stored(3));

// A request that loaded the task before a new token was stored.
$old = hash('sha256', $request(4, $pc, true)['fogcontentuptoken']);
$new = hash('sha256', $request(4, $pc, true)['fogcontentuptoken']);
$request(4, $pc, false, $old);
$t->check('a request that read an older token leaves the new one', $new === $stored(4));

// A token from before this column existed has no address.
$pdo->exec("UPDATE `tasks` SET `taskUploadTokenHash` = '$old' WHERE `taskID` = 5");
$request(5, $pc, false);
$request(5, '', false);
$t->check('a token with no stored address stays, as before', $old === $stored(5));

// NFS from the start, and a server that has no offer.
$request(6, $pc, false);
$t->check('a capture over NFS from the start stores no token', '' === $stored(6));
$request(6, $pc, true);
$request(6, $pc, true, null, false);
$t->check('a boot that asks and gets no offer clears the token, as before', '' === $stored(6));

$t->finish();
