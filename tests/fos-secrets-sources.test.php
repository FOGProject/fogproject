<?php
/**
 * FosSecretsEndpoint::handle() sends a value only inside the declared sources,
 * and only for the MAC's own active task (#2607).
 *
 * THE RISK. The task token comes from status/hostgetkey.php, which is
 * MAC-resolved and open. So the token alone does not prove the caller is a
 * booting machine. The endpoint applies the source rule of the join password
 * (service/hostinfo.php): an empty FOG_HOSTKEY_ALLOWED_SOURCES means no value,
 * and a caller outside the list, or with no address, gets none.
 *
 * WHAT THIS PINS. handle() runs with its own `remote` input, so no SAPI is
 * needed (php-cgi answers null to filter_input(INPUT_SERVER)). The setting is
 * read by the real FOGBase::getSetting() and checked by the real
 * FOGBase::hostKeySourceAllowed(). The host lookup and the secret rows go
 * through seams. The report token is checked by the real ReportToken::refusal()
 * against stub hosts:
 *   - inside a CIDR range and an exact address: the values;
 *   - outside, no address, an empty address, and an empty setting: nothing;
 *   - a report token posted with another host's MAC: nothing;
 *   - a report token of a task that is finished (no active task): nothing;
 *   - a boot token: the values only when the seam says the token and MAC match.
 *
 * Usage: php tests/fos-secrets-sources.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\FosSecret;
use FOG\Net\FosSecretsEndpoint;

$keyRoot = sys_get_temp_dir() . '/fog-fossecret-sources-' . getmypid();
mkdir($keyRoot . '/secrets', 0700, true);
file_put_contents(
    $keyRoot . '/secrets/bootpin.key',
    str_repeat('0123456789abcdef', 4) . "\n"
);
register_shutdown_function(function () use ($keyRoot) {
    @unlink($keyRoot . '/secrets/bootpin.key');
    @rmdir($keyRoot . '/secrets');
    @rmdir($keyRoot);
});
define('FOG_PKI_DIR', $keyRoot);

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('fos-secrets-sources');
FogTestHarness::fakeDb();
$t = new FogChecks();

const FSS_TOKEN = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

/**
 * A task stub: valid with a report token hash, or invalid when finished.
 */
class FssTask
{
    /** @var string */
    public $hash;
    /** @var bool */
    public $valid;
    public function __construct($hash, $valid)
    {
        $this->hash = $hash;
        $this->valid = $valid;
    }
    public function isValid()
    {
        return $this->valid;
    }
    public function get($key)
    {
        return 'reportTokenHash' === $key ? $this->hash : '';
    }
}

/**
 * A host stub holding one task.
 */
class FssHost
{
    /** @var FssTask */
    public $task;
    public function __construct(FssTask $task)
    {
        $this->task = $task;
    }
    public function isValid()
    {
        return true;
    }
    public function get($key)
    {
        return 'task' === $key ? $this->task : '';
    }
}

/**
 * Sets FOG_HOSTKEY_ALLOWED_SOURCES in the settings cache.
 *
 * @param string $value the setting
 *
 * @return void
 */
function fssSources($value)
{
    FogTestHarness::setStatic(
        'FOGBase',
        '_settingsCache',
        [
            'FOG_HOSTKEY_ALLOWED_SOURCES' => [
                'value' => $value,
                'ts' => time() + 3600,
            ],
        ]
    );
}

$sealed = ['SMB_PASS' => FosSecret::seal("p\nw ")];
// Host A (mac aa) holds an active task with the token. Host B (mac bb) holds
// an active task with another token. Host C (mac cc) has a finished task.
$hosts = [
    'aa:aa:aa:aa:aa:aa' => new FssHost(new FssTask(hash('sha256', FSS_TOKEN), true)),
    'bb:bb:bb:bb:bb:bb' => new FssHost(new FssTask(hash('sha256', str_repeat('b', 64)), true)),
    'cc:cc:cc:cc:cc:cc' => new FssHost(new FssTask(hash('sha256', FSS_TOKEN), false)),
];
$io = [
    'resolve' => function (string $mac) use ($hosts): array {
        return [$hosts[$mac] ?? null, [$mac]];
    },
    'bootTask' => function (array $macs, string $raw): int {
        return ['dd:dd:dd:dd:dd:dd'] === $macs && 'boot' === $raw ? 8 : 0;
    },
    'secrets' => function () use ($sealed): array {
        return $sealed;
    },
    // The boot-IP release is tested in tests/fos-secrets-release-cgi.test.php;
    // this test is about the source rule and the token.
    'release' => function (int $taskId, string $ip): string {
        return '';
    },
    'log' => function (string $line): void {
    },
];
$want = FosSecret::wireLine('SMB_PASS', "p\nw ");

/**
 * Runs handle() and returns the body.
 */
$run = function (array $in) use ($io): string {
    return FosSecretsEndpoint::handle($in, $io)['body'];
};
$good = [
    'mac' => 'aa:aa:aa:aa:aa:aa',
    'reporttoken' => FSS_TOKEN,
    'remote' => '10.1.2.3',
];

fssSources('10.0.0.0/8');
$t->check('inside a CIDR range: the values', $want === $run($good));
$t->check(
    'a CIDR range does not match an address outside it',
    '' === $run(['remote' => '192.0.2.9'] + $good)
);
$t->check(
    'no remote address with a policy set: nothing',
    '' === $run(['remote' => ''] + $good)
    && '' === $run(array_diff_key($good, ['remote' => 1]))
);
$t->check(
    'a report token with another host\'s MAC: nothing',
    '' === $run(['mac' => 'bb:bb:bb:bb:bb:bb'] + $good)
);
$t->check(
    'a report token with a MAC that names no host: nothing',
    '' === $run(['mac' => '11:22:33:44:55:66'] + $good)
);
$t->check(
    'a report token of a finished task (no active task): nothing',
    '' === $run(['mac' => 'cc:cc:cc:cc:cc:cc'] + $good)
);
$boot = ['mac' => 'dd:dd:dd:dd:dd:dd', 'boottoken' => 'boot', 'remote' => '10.1.2.3'];
$t->check('a boot token for its MAC inside the sources: the values', $want === $run($boot));
$t->check(
    'a boot token for its MAC outside the sources: nothing',
    '' === $run(['remote' => '192.0.2.9'] + $boot)
);
$t->check(
    'a boot token with another MAC: nothing',
    '' === $run(['mac' => 'ee:ee:ee:ee:ee:ee'] + $boot)
);

fssSources('192.0.2.9, 2001:db8::1');
$t->check(
    'an exact IPv4 entry matches that address',
    $want === $run(['remote' => '192.0.2.9'] + $good)
);
$t->check(
    'an exact IPv6 entry matches that address',
    $want === $run(['remote' => '2001:db8::1'] + $good)
);
$t->check(
    'an address next to an exact entry does not match',
    '' === $run(['remote' => '192.0.2.10'] + $good)
);

fssSources('');
$t->check(
    'an empty setting: nothing, even for a valid token inside any range',
    '' === $run($good) && '' === $run($boot)
);
$t->check(
    'a setting of white space only is empty: nothing',
    (function () use ($run, $good) {
        fssSources('   ');
        return '' === $run($good);
    })()
);

$t->finish();
