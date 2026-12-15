<?php
/**
 * Quick registration must register the host once (#2572).
 *
 * Registration::_quickRegAuto() calls _quickReg() when no registration
 * profile applies and FOG_QUICKREG_AUTOPOP is off. _quickReg() creates the
 * host and answers "Done, without imaging!". _quickRegAuto() used to carry
 * on after that call and build a second host from the same MAC, so
 * Host::addPriMAC() refused the MAC, now owned by the first host, and the
 * reply read "Done, without imaging!MAC address is already in use by another
 * host: ...". The registration worked; the message was wrong, and the second
 * pass was one more attempt to create the same host.
 *
 * The profile and AUTOPOP path of the same function also never called
 * addMAC(), so a host registered that way lost its secondary MACs, unlike
 * _quickReg() and _fullReg(). It calls it now, after the save.
 *
 * WHAT THIS PINS, through the real caller _quickRegAuto():
 *
 *  1. The reply is exactly "Done, without imaging!". This is the check that
 *     fails on the old code: the second pass appended the refusal.
 *  2. One host row is inserted. This is NOT a gate for the fall-through: the
 *     old second pass threw in addPriMAC() before it reached save(), so one
 *     row was inserted then too. It guards against a duplicate insert.
 *  3. A registration through the AUTOPOP path writes its secondary MAC to
 *     hostMAC. This fails without the addMAC() call.
 *  4. Host::addPriMAC() still refuses a MAC that another host owns. The
 *     guard is correct and stays.
 *
 * DB-free: the harness's fake connection. A host INSERT flips the fake to
 * "the MAC now belongs to host 1", which is what the real tables say after
 * a save.
 *
 * Usage: php tests/quickreg-auto-no-fallthrough.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('quickreg-auto-no-fallthrough');
$db = FogTestHarness::fakeDb();
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$db->pdo->rowCount = 0;
$db->pdo->countValue = 0;

$t = new FogChecks();

$mac = '52:54:00:24:98:a1';
$mac2 = '52:54:00:24:98:a2';
$world = new class {
    /** @var int host INSERTs seen */
    public $hostInserts = 0;
    /** @var bool whether the MAC belongs to a host yet */
    public $macOwned = false;
    /** @var string[] every statement with its values */
    public $sql = [];
    /** @var array globalSettings the fake answers */
    public $settings = [];
    /** @var string[] MACs another host owns (Host::macsOwnedElsewhere()) */
    public $ownedElsewhere = [];
};

$db->responder = function ($sql, $params = []) use ($world, $mac) {
    $world->sql[] = (string)$sql . ' ' . json_encode($params);
    if (0 === stripos(ltrim($sql), 'INSERT INTO `hosts`')) {
        ++$world->hostInserts;
        $world->macOwned = true;
        return null;
    }
    if (0 === stripos(ltrim($sql), 'SELECT `hmMAC` FROM `hostMAC`')
        && false !== strpos($sql, '`hmHostID` <> :id')
    ) {
        // Host::macsOwnedElsewhere(): answer the MACs bound that another
        // host owns.
        $rows = [];
        foreach ($params as $value) {
            if (in_array($value, $world->ownedElsewhere, true)) {
                $rows[] = ['hmMAC' => $value];
            }
        }
        return $rows;
    }
    if (false !== strpos($sql, '`globalSettings`')) {
        // getSetting() asks for `settingKey IN ('A','B')`; answer the keys
        // this test sets and nothing for the rest.
        preg_match_all("/'([A-Z_]+)'/", $sql, $m);
        $rows = [];
        foreach ($m[1] as $key) {
            if (array_key_exists($key, $world->settings)) {
                $rows[] = [
                    'settingKey' => $key,
                    'settingValue' => $world->settings[$key],
                ];
            }
        }
        return $rows;
    }
    if ($world->macOwned
        && false !== strpos($sql, 'FROM `hosts`')
        && 0 === stripos(ltrim($sql), 'SELECT')
    ) {
        return ['hostID' => 1, 'hostName' => '5254002498a1'];
    }
    if ($world->macOwned
        && false !== strpos($sql, '`hostMAC`')
        && 0 === stripos(ltrim($sql), 'SELECT `hostMAC`.* FROM `hostMAC`')
    ) {
        return [
            'hmID' => 1, 'hmHostID' => 1, 'hmMAC' => $mac,
            'hmIgnoreClient' => 0, 'hmIgnoreImaging' => 0,
            'hmPending' => 0, 'hmPrimary' => 1,
        ];
    }
    return null;
};

/**
 * Drives Registration::_quickRegAuto() for one machine.
 *
 * @param array $macs     the secondary MACs
 * @param array $settings the globalSettings the fake answers
 *
 * @return string what the registration echoed
 */
$register = function (array $macs, array $settings) use ($world, $mac) {
    $world->hostInserts = 0;
    $world->macOwned = false;
    $world->sql = [];
    $world->settings = $settings;
    $reg = (new \ReflectionClass(\FOG\Boot\Registration::class))
        ->newInstanceWithoutConstructor();
    foreach (
        [
            'PriMAC' => $mac,
            'MACs' => $macs,
            'macsimple' => '5254002498a1',
            'description' => 'test',
        ] as $prop => $value
    ) {
        $p = new \ReflectionProperty($reg, $prop);
        $p->setAccessible(true);
        $p->setValue($reg, $value);
    }
    $_POST = [];
    $run = new \ReflectionMethod($reg, '_quickRegAuto');
    $run->setAccessible(true);
    ob_start();
    try {
        $run->invoke($reg);
    } catch (\Throwable $e) {
        echo 'THREW: ' . $e->getMessage();
    }
    return ob_get_clean();
};

// AUTOPOP off, no profile: _quickReg() answers, and nothing runs after it.
$out = $register([], []);
$t->check(
    'the reply is only "Done, without imaging!" (got: ' . $out . ')',
    'Done, without imaging!' === $out
);
$t->check(
    'one host row is inserted (got ' . $world->hostInserts . ')',
    1 === $world->hostInserts
);

// AUTOPOP on: the host is built in _quickRegAuto() itself and must keep its
// secondary MAC.
$out = $register(
    [$mac2],
    [
        'FOG_QUICKREG_AUTOPOP' => '1',
        'FOG_QUICKREG_SYS_NAME' => 'MAC',
        'FOG_QUICKREG_IMG_WHEN_REG' => '0',
        'FOG_QUICKREG_PROD_KEY_BIOS' => '0',
    ]
);
$t->check(
    'AUTOPOP registration replies "Done, without imaging!" (got: ' . $out . ')',
    'Done, without imaging!' === $out
);
$t->check(
    'AUTOPOP registration inserts one host row (got ' . $world->hostInserts . ')',
    1 === $world->hostInserts
);
$wrote = false;
foreach ($world->sql as $q) {
    // addMAC() is the only writer of this column list (the primary also
    // sets hmPrimary); the MAC value is an object, so it is not in the text.
    if (0 === stripos(ltrim($q), 'INSERT INTO `hostMAC` (`hmHostID`,`hmMAC`)')
        && false !== strpos($q, '"hostID_0":1')
    ) {
        $wrote = true;
    }
}
$t->check('AUTOPOP registration writes the secondary MAC to hostMAC', $wrote);

// Row 45: an additional MAC another host owns is dropped, not moved. The
// reply and the one host insert are as before.
$autopop = [
    'FOG_QUICKREG_AUTOPOP' => '1',
    'FOG_QUICKREG_SYS_NAME' => 'MAC',
    'FOG_QUICKREG_IMG_WHEN_REG' => '0',
    'FOG_QUICKREG_PROD_KEY_BIOS' => '0',
];
$mac3 = '52:54:00:24:98:a3';
$addMacInserts = function () use ($world) {
    $n = 0;
    foreach ($world->sql as $q) {
        if (0 === stripos(ltrim($q), 'INSERT INTO `hostMAC` (`hmHostID`,`hmMAC`)')) {
            $n += substr_count($q, '"hostID_');
        }
    }
    return $n;
};
$world->ownedElsewhere = [$mac2];
$out = $register([$mac2], $autopop);
$t->check(
    'an owned additional MAC: the usual reply (got: ' . $out . ')',
    'Done, without imaging!' === $out
);
$t->check(
    'an owned additional MAC: one host insert (got ' . $world->hostInserts . ')',
    1 === $world->hostInserts
);
$t->check(
    'an owned additional MAC: no hostMAC insert for it (got ' . $addMacInserts() . ')',
    0 === $addMacInserts()
);
$out = $register([$mac2, $mac3], $autopop);
$t->check(
    'owned plus free: the free MAC alone is inserted (got ' . $addMacInserts() . ')',
    1 === $addMacInserts()
);
$world->ownedElsewhere = [];

// The guard stays: a MAC another host owns is still refused.
$world->macOwned = true;
$refused = false;
try {
    (new \FOG\Items\Host())->addPriMAC($mac);
} catch (\FOG\Exception\DuplicateKey $e) {
    // #2763: a DuplicateKey (still an \Exception), so Route answers 409 and
    // the text names the key, never the MAC.
    $refused = ['mac'] === $e->fields();
}
$t->check('addPriMAC() still refuses a MAC another host owns', $refused);

$t->finish();
