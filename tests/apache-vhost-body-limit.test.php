<?php
/**
 * Every Apache vhost the installer writes raises LimitRequestBody (#2914).
 *
 * THE RISK. Apache 2.4.54+ refuses a request body over 1 GiB. nginx
 * (client_max_body_size 3000m) and PHP (3000M) accept the WinPE boot.wim
 * upload, so on Apache alone a boot.wim over 1 GiB fails.
 *
 * WHAT THIS PINS, by reading lib/common/functions.sh as text: each vhost the
 * installer opens (<VirtualHost *:80> and both <VirtualHost *:443>) writes
 * `LimitRequestBody 3145728000` (3000 MiB, the nginx value) before it closes,
 * and nginx still allows 3000m.
 *
 * Usage: php tests/apache-vhost-body-limit.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('apache-vhost-body-limit');
$t = new FogChecks();

$text = (string)file_get_contents(dirname(__DIR__) . '/lib/common/functions.sh');
$lines = preg_split('/\R/', $text);
$blocks = [];
$open = null;
foreach ($lines as $line) {
    if (preg_match('/echo "<VirtualHost \*:(80|443)>" >+ "\$etcconf"/', $line, $m)) {
        $open = ['port' => $m[1], 'limit' => false];
        continue;
    }
    if (null !== $open) {
        if (false !== strpos($line, 'echo "    LimitRequestBody 3145728000"')) {
            $open['limit'] = true;
        }
        if (false !== strpos($line, 'echo "</VirtualHost>"')) {
            $blocks[] = $open;
            $open = null;
        }
    }
}
$t->check('the installer writes three Apache vhosts', 3 === count($blocks));
foreach ($blocks as $i => $b) {
    $t->check("vhost #$i (*:{$b['port']}) carries LimitRequestBody 3145728000", true === $b['limit']);
}
$t->check('nginx still allows 3000m', substr_count($text, 'client_max_body_size 3000m;') >= 1);

$t->finish();
