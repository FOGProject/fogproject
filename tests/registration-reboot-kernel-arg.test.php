<?php
/**
 * Check the generated iPXE kernel arguments for registration reboot confirmation.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

$t = new \FogChecks();
$key = 'FOG_REGISTRATION_SB_CONFIRM_REBOOT';
$scenario = [
    'request' => ['arch' => 'x86_64', 'platform' => 'efi'],
    'mok' => true,
    'authvars' => true,
    'menuRows' => [
        ['id' => 80, 'name' => 'fog.regprofile.example', 'args' => 'mode=autoreg regprofile=example'],
    ],
];

foreach (['empty' => '', 'off' => '0', 'on' => '1', 'invalid' => 'yes'] as $name => $value) {
    $input = $scenario + ['settings' => [$key => $value]];
    $command = sprintf(
        '%s %s %s %s',
        escapeshellarg(PHP_BINARY),
        escapeshellarg(__DIR__ . '/lib/bootmenu-render.php'),
        escapeshellarg((string)json_encode($input)),
        escapeshellarg(dirname(__DIR__) . '/packages/web/src/Boot/IpxeBootMenu.php')
    );
    $menu = (string)shell_exec($command);
    foreach (['mode=manreg', 'mode=autoreg', 'mode=autoreg regprofile=example', 'mode=enrollsb'] as $args) {
        $pattern = '/^kernel .*\b' . preg_quote($args, '/') . '(?=\s|$)'
            . ($args === 'mode=autoreg' ? '(?! regprofile=)' : '') . '.*$/m';
        $found = preg_match($pattern, $menu, $match);
        $expected = $name === 'on' && $args !== 'mode=enrollsb' ? 1 : 0;
        $t->check("$name/$args: kernel line rendered", $found === 1);
        $t->check(
            "$name/$args: reboot argument count is $expected",
            substr_count($match[0] ?? '', 'sbregconfirmreboot=1') === $expected
        );
        $general = $name === 'on' ? 1 : 0;
        $t->check(
            "$name/$args: general reboot argument count is $general",
            preg_match_all('/(?:^|\s)confirmreboot=1(?=\s|$)/', $match[0] ?? '') === $general
        );
    }
}

$schema = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/commons/schema-named/gh3053-registration-secure-boot-confirm-reboot.php'
);
$t->check(
    'the named step seeds an off-by-default Boot Setting without overwriting existing values',
    1 === preg_match(
        "/'id' => 'gh3053-registration-secure-boot-confirm-reboot'.*?INSERT IGNORE"
        . ".*?'FOG_REGISTRATION_SB_CONFIRM_REBOOT'.*?'0', 'FOG Boot Settings'/s",
        $schema
    )
);
$descriptionStep = require dirname(__DIR__)
    . '/packages/web/commons/schema-named/gh3708-confirm-intermediate-reboot.php';
$statements = $descriptionStep['run']();
$t->check(
    'the follow-up updates the description without writing the administrator value',
    $descriptionStep['requires'] === ['gh3053-registration-secure-boot-confirm-reboot']
        && count($statements) === 1
        && strpos($statements[0], 'UPDATE globalSettings SET settingDesc = ') === 0
        && strpos($statements[0], 'settingValue') === false
        && strpos($statements[0], "WHERE settingKey = '$key'") !== false
);
$t->check(
    'the description explains the per-client scope and opt-in upgrade behavior',
    strpos($statements[0], 'on every computer. Scheduled and group tasks wait at each affected client.') !== false
        && strpos($statements[0], 'If registration confirmation was already enabled, firmware tasks now wait too.') !== false
);
$t->finish();
