<?php
/**
 * The notice for the served HTTPS certificate (#2590).
 *
 * CertExpiry::banner(), daysLeft() and cached() hold the rules, so they run
 * here with plain values and a temporary cache file. The wiring half checks
 * that the Network page and the notice (#3974) read the one reader.
 *
 * Usage: php tests/cert-expiry-banner.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Net\CertExpiry as C;
use FOG\Net\PxeHealth;
use FOG\Util\OwnedFile;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once dirname(__DIR__) . '/packages/web/src/Net/PxeHealth.php';
require_once dirname(__DIR__) . '/packages/web/src/Util/OwnedFile.php';
require_once dirname(__DIR__) . '/packages/web/src/Net/CertExpiry.php';

FogTestHarness::boot('cert-expiry-banner');

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web/src/';

$lvl = function ($days) {
    $b = C::banner($days);
    return null === $b ? null : $b['level'];
};
$t->check('unknown days: no banner', null === C::banner(null));
$t->check('31 days: no banner', null === C::banner(31));
$t->check('30 days: warning', 'warning' === $lvl(30));
$t->check('1 day: warning', 'warning' === $lvl(1));
$t->check('0 days: danger', 'danger' === $lvl(0));
$t->check('-1 days: danger', 'danger' === $lvl(-1));
$t->check('the banner carries the days', 30 === C::banner(30)['days']);
$t->check(
    'the warning starts at PxeHealth::CERT_WARN_DAYS',
    'warning' === $lvl(PxeHealth::CERT_WARN_DAYS)
    && null === C::banner(PxeHealth::CERT_WARN_DAYS + 1)
);
$t->check('no end time: null days', null === C::daysLeft(null, 1000));
$t->check('one second left: 1 day', 1 === C::daysLeft(1001, 1000));
$t->check('exactly 30 days left: 30', 30 === C::daysLeft(1000 + 30 * 86400, 1000));
$t->check('ended a day ago: -1', -1 === C::daysLeft(1000 - 86400, 1000));

$dir = tempnam(sys_get_temp_dir(), 'cert-expiry-');
unlink($dir);
mkdir($dir, 0700);
$file = $dir . '/c.json';
$ttl = C::CACHE_TTL;
$calls = 0;
$fetch = function () use (&$calls) {
    $calls++;
    return 5000000;
};
$none = null;
$a = C::cached($fetch, $file, 100, $none);
$b = C::cached($fetch, $file, 100 + $ttl - 1, $none);
$t->check('first call reads once', 5000000 === $a && 1 === $calls);
$t->check('a second call inside the lifetime does not fetch', 5000000 === $b && 1 === $calls);
$c = C::cached($fetch, $file, 100 + $ttl, $none);
$t->check('a call after the lifetime fetches again', 5000000 === $c && 2 === $calls);
// While the certificate shows a notice, its end time is kept a minute.
$short = C::CACHE_TTL_PROBLEM;
$end = 5000000 - 86400;
$before = $calls;
C::cached($fetch, $file, $end, $none);
C::cached($fetch, $file, $end + $short - 1, $none);
$t->check('an end time that shows a notice is kept for a minute', 1 === $calls - $before);
C::cached($fetch, $file, $end + $short, $none);
$t->check('and is read again after it', 2 === $calls - $before);
$nul = function () use (&$calls) {
    $calls++;
    return null;
};
$file2 = $dir . '/n.json';
$before = $calls;
C::cached($nul, $file2, 100, $none);
C::cached($nul, $file2, 200, $none);
$t->check('an unknown answer is cached too', 1 === $calls - $before);
file_put_contents($file2, 'not json');
$before = $calls;
C::cached($nul, $file2, 300, $none);
$t->check('a damaged file is read again', 1 === $calls - $before);

// The owner check: a file of another user is not trusted.
$t->check('a file of this user is trusted', null !== OwnedFile::read($file));
$t->check('a missing file is not trusted', null === OwnedFile::read($dir . '/missing.json'));
if (0 !== posix_geteuid() && is_file('/etc/passwd')) {
    $t->check('a file of another user is not trusted', null === OwnedFile::read('/etc/passwd'));
}

// A directory the process cannot write to: the session serves the second call.
if (0 !== posix_geteuid()) {
    $ro = $dir . '/ro';
    mkdir($ro, 0500);
    $sess = [];
    $before = $calls;
    $x = C::cached($fetch, $ro . '/c.json', 100, $sess);
    $y = C::cached($fetch, $ro . '/c.json', 200, $sess);
    $t->check(
        'with an unwritable directory, a second call inside the lifetime is served from the session',
        5000000 === $x && 5000000 === $y && 1 === $calls - $before
        && 100 === ($sess['cert_expiry']['ts'] ?? null)
    );
    $before = $calls;
    C::cached($fetch, $ro . '/c.json', 100 + $ttl, $sess);
    $t->check('the session tier expires with the lifetime', 1 === $calls - $before);
    chmod($ro, 0700);
    rmdir($ro);
}
foreach (glob($dir . '/*') as $f) {
    unlink($f);
}
rmdir($dir);

$nm = file_get_contents($web . 'Pages/NetworkManagement.php');
$dash = file_get_contents($web . 'Pages/DashboardPage.php');
$notices = file_get_contents($web . 'Util/Notices.php');
$t->check(
    'the Network page reads the served expiry through CertExpiry',
    false !== strpos($nm, 'CertExpiry::servedExpiry(')
    && 2 === preg_match_all('/NetworkServices::servedCertificates?\(/', $nm)
);
$t->check(
    'the notices show the banner through the cache',
    false !== strpos($dash, 'Notices::visible(')
    && false !== strpos($notices, 'return self::_checkHttpsCertificate($session);')
    && false !== strpos($notices, 'CertExpiry::cached(')
);

$t->finish();
