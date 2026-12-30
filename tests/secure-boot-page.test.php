<?php
/**
 * The Secure Boot page (#4229): the state of the server and the steps first,
 * the background in closed sections.
 *
 * DRIVES SecureBootPage::secureBoot() with FOG_WEB_DIR and the TFTP folder in a
 * temporary folder, once for each state, and reads what it draws:
 *
 *   A  no signing key: one card and nothing else
 *   B  a normal server: each text is in the part of the page where the reader
 *      looks for it, each warning is outside of <details>, every section is
 *      closed, and the open part is short
 *   C  a missing .auth file: no Setup Mode steps, and the reasons in a section
 *   D  the boot files for a private CA, for each shape of secureboot-local/
 *   E  the fingerprints, the downloads and the Copy buttons
 *   F  the two facts that the page had wrong do not come back
 *
 * Usage: php tests/secure-boot-page.test.php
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

use FOG\Pages\SecureBootPage;

require __DIR__ . '/lib/fog-test-harness.php';

$root = (string)tempnam(sys_get_temp_dir(), 'fog-sb-page-');
if ('' === $root || !unlink($root) || !mkdir($root . '/web/service/secureboot', 0700, true) || !mkdir($root . '/tftp', 0700)) {
    fwrite(STDERR, "FAIL: cannot make the temporary folder\n");
    exit(1);
}
/**
 * Deletes a folder and all that is in it.
 *
 * @param string $dir the folder
 *
 * @return void
 */
function sbRemoveTree(string $dir): void
{
    foreach (array_diff((array)scandir($dir), ['.', '..']) as $name) {
        is_dir($dir . '/' . $name) ? sbRemoveTree($dir . '/' . $name) : unlink($dir . '/' . $name);
    }
    rmdir($dir);
}
register_shutdown_function(static function () use ($root): void {
    sbRemoveTree($root);
});
// Before boot(): init.php keeps a FOG_WEB_DIR that is already there.
define('FOG_WEB_DIR', $root . '/web');

FogTestHarness::boot('secure-boot-page');
// The & shows that the page escapes the address of the kit.
FogTestHarness::fakeDb()->responder = static function ($sql) use ($root) {
    return false === strpos($sql, 'FROM `globalSettings`') ? null : [
        ['settingKey' => 'FOG_WEB_ROOT', 'settingValue' => '/fog&co/'],
        ['settingKey' => 'FOG_TFTP_ROOT_DIR', 'settingValue' => $root . '/tftp/'],
    ];
};
$t = new FogChecks();

const SB_CERT = "not a certificate, only bytes to hash\n";
const SB_KIT = ['MOK.der', 'fog-enroll-mok.sh', 'fog-enroll-mok.desktop'];
const SB_AUTH = ['PK.auth', 'KEK.auth', 'db.auth'];

/**
 * The text a reader sees, on one line. sbDraw() puts a space before each tag, so
 * the space before a punctuation mark goes.
 *
 * @param \DOMNode $node the part of the page
 *
 * @return string
 */
function sbTextOf(\DOMNode $node): string
{
    return trim((string)preg_replace(['/\s+/', '/ (?=[.,:;)])/'], [' ', ''], $node->textContent));
}
/**
 * Draws the page for one state.
 *
 * @param array $kit   the files in service/secureboot/
 * @param array $local the files in secureboot-local/
 *
 * @return array html, open (the text outside of the closed sections, with the
 *               titles of the sections), cards (title => text), sections
 *               (title => text), rows (the cells of the table) and dom
 */
function sbDraw(array $kit, array $local = []): array
{
    foreach (['web/service/secureboot', 'tftp'] as $dir) {
        sbRemoveTree($GLOBALS['root'] . '/' . $dir);
        mkdir($GLOBALS['root'] . '/' . $dir, 0700);
    }
    foreach ($kit as $file) {
        file_put_contents(FOG_WEB_DIR . '/service/secureboot/' . $file, SB_CERT);
    }
    foreach ($local as $file) {
        $path = $GLOBALS['root'] . '/tftp/secureboot-local/' . $file;
        is_dir(dirname($path)) || mkdir(dirname($path), 0700, true);
        file_put_contents($path, 'x');
    }
    clearstatcache();
    ob_start();
    (new \ReflectionClass(SecureBootPage::class))->newInstanceWithoutConstructor()->secureBoot();
    $html = (string)ob_get_clean();

    $dom = new \DOMDocument();
    libxml_use_internal_errors(true);
    // Block elements end a word, as they do on the screen.
    $dom->loadHTML('<?xml encoding="UTF-8"><body>' . str_replace('<', ' <', $html) . '</body>');
    libxml_clear_errors();
    $xpath = new \DOMXPath($dom);
    $page = ['html' => $html, 'dom' => $xpath, 'cards' => [], 'sections' => [], 'rows' => []];
    foreach ($xpath->query('//tbody/tr') as $row) {
        $cells = [];
        foreach ($xpath->query('td', $row) as $cell) {
            $cells[] = sbTextOf($cell);
        }
        $page['rows'][] = $cells;
    }
    foreach (iterator_to_array($xpath->query('//details')) as $details) {
        $summary = $xpath->query('summary', $details)->item(0);
        $title = sbTextOf($summary);
        foreach (iterator_to_array($details->childNodes) as $child) {
            if (!$child->isSameNode($summary)) {
                $page['sections'][$title] = ($page['sections'][$title] ?? '') . sbTextOf($child);
                $details->removeChild($child);
            }
        }
    }
    $page['open'] = sbTextOf($dom->getElementsByTagName('body')->item(0));
    foreach ($xpath->query('//div[contains(@class, "card-header")]') as $header) {
        $page['cards'][sbTextOf($header)] = sbTextOf($xpath->query('following-sibling::div', $header)->item(0));
    }

    return $page;
}
/**
 * Checks that a part of the page has each of the texts.
 *
 * @param string $where the name of the part, for the message
 * @param string $part  the text of the part
 * @param array  $texts the texts
 *
 * @return void
 */
function sbHas(string $where, string $part, array $texts): void
{
    foreach ($texts as $text) {
        $GLOBALS['t']->check($where . ' says: ' . $text, false !== strpos($part, $text));
    }
}

const SB_SETUP = [
    'The computer is in Setup Mode',
    'Nobody has to confirm anything at the computer. You need no USB stick and no password, and no blue screen opens.',
    'If the disk uses BitLocker, save the recovery key first. New Secure Boot keys can start BitLocker recovery.',
    'Open the firmware of the computer and put it in Setup Mode. Most firmware calls this "Custom mode". If the firmware can remove only the platform key (PK), for example with "Reset to Setup Mode", use that. "Erase all Secure Boot settings" or "Clear Secure Boot keys" also deletes the keys of the maker, and FOG cannot bring them back.',
    'Schedule the task "Enroll Secure Boot" for the host or the group.',
    'The computer starts FOS, enrolls the keys and finishes. Secure Boot can turn on at the next start. If it does not, turn it on in the firmware.',
    'Secure Boot off is not Setup Mode. A computer with Secure Boot off still has its platform key and refuses the new keys. The task then only makes a request, and someone must confirm it at the computer.',
];
const SB_ATTENDED = [
    'A computer needs this one time. Choose the way by the state of its firmware.',
    'The computer is not in Setup Mode',
    'Someone must be at the computer. Secure Boot can be on or off.',
    'Set the DHCP boot file to the shim first (see below), also when Secure Boot is off. Without the shim, the blue screen does not open after the task.',
    'Start the enrollment in one of these ways:',
    'Secure Boot is off: schedule the task "Enroll Secure Boot" for the host or the group. Write down the one-time password that the computer shows. Let the computer start from the network again.',
    'From the boot menu: open "Secure Boot Enrollment" and choose "Enroll Secure Boot Key (MOK attended setup)". It gets the certificate over the network.',
    'With a USB stick: see "Enroll with a USB stick" below.',
    'The blue MOK Manager screen opens. Press a key at once. Choose "Enroll MOK". After the boot menu, choose "Enroll key from disk" and MOK.der.',
    'Open "View key" and compare the fingerprint with this page.',
    'Choose "Continue" and "Yes". Enter the one-time password if the screen asks for it. Restart.',
    'Be at the computer before you start. The blue screen closes after about 10 seconds with no key, and the computer starts without the new key. The request is then gone, and you must make it again. The screen also restarts the computer after a few minutes with no input. FOG cannot change these times.',
    'Secure Boot is already on, and the computer does not trust this server? The task cannot run there, because the computer does not start FOS. Use the boot menu or the USB stick. For HTTPS netboot with a private CA, only the USB stick works, and only when this server has the folder secureboot-local/. See "HTTPS netboot with a certificate from a private CA" below.',
    'Before you start a computer from the network with Secure Boot on, check the DHCP boot file. It must be the shim, secureboot/snponly-shimx64.efi. The file snponly.efi is signed only by this server, so a computer that does not have this server\'s certificate in db refuses it. When FOG runs your DHCP server, FOG sets the file. For arm64, and for HTTPS netboot with a private CA, see "DHCP boot files for Secure Boot" below.',
    'All steps are in the guide: Secure Boot: signing FOS with your own key',
];
const SB_SERVER = [
    'Signed This server signs its FOS kernels for UEFI Secure Boot. Each computer must trust the certificate of this server one time.',
    'Certificate fingerprint, SHA-256.',
    'The USB script shows this value.',
    'Certificate fingerprint, SHA-1.',
    'The blue MOK Manager screen shows this value under "View key".',
    'Compare the fingerprint before you confirm a key on a computer. If it is not the same as here, do not confirm. This check stops you from trusting the wrong key, from a USB stick and from the network.',
    'Downloads: MOK.der (the certificate), fog-enroll-mok.sh (the USB script), fog-enroll-mok.desktop (starts the script)',
];
const SB_SECTIONS = [
    'Enroll with a USB stick' => [
        'Put a normal Ubuntu or Debian live image on a USB stick. Copy all three files from "Downloads" to the same stick.',
        'Start the computer from the stick. Leave Secure Boot on. You do not have to change the firmware.',
        'Run fog-enroll-mok.desktop from the stick. Compare the fingerprint that it shows with the SHA-256 on this page. Choose a one-time password when the script asks.',
        'Restart, confirm the key on the blue screen, and enter that password. If the blue screen does not open, start from the same stick again, or from the network with the shim. A start of Windows does not open it.',
    ],
    'What Setup Mode is, and which keys FOG enrolls' => [
        'A computer is in Setup Mode when its platform key is cleared. Most firmware shows this as "Custom" or "Custom mode". Only then can FOG write the Secure Boot keys.',
        'You open the firmware one time for each computer. On many computers you can turn Secure Boot on in the same visit. It takes effect after the enrollment.',
        'This server then becomes the owner of the platform. FOG enrolls the certificates of Microsoft together with its own. You cannot leave them out. Microsoft signs the shim, the first file that FOG starts with Secure Boot on. Without these certificates, neither FOG nor Windows can start on the computer with Secure Boot on.',
    ],
    'Why someone must be at the computer' => [
        'The signing on this server is done. What is left is one step for each computer. Someone at the computer must confirm it, so a server cannot make a computer trust a key from a distance. Only a computer in Setup Mode needs no confirmation.',
        'Secure Boot can be off when you enroll the key. So you can enroll all computers first, and turn Secure Boot on later.',
        'Use "Enroll Secure Boot Key (MOK attended setup)" in the boot menu to answer a request that waits, or for a computer that cannot start FOS. It can also read the certificate from a USB stick.',
    ],
    'DHCP boot files for Secure Boot' => [
        'The second file of each pair uses the network drivers of iPXE. The first one uses the network driver of the firmware.',
        'The installer puts these files on each server, also with an HTTPS web interface. The web interface and netboot have separate protocol settings. A public certificate on a full host name needs no other iPXE.',
    ],
    'HTTPS netboot with a certificate from a private CA' => [
        'Do not use the files in secureboot/. Their iPXE cannot trust a private CA. It stops at the boot menu with "Permission denied".',
    ],
];
const SB_WHY = 'Why automatic enrollment is not ready';
const SB_NOT_READY = 'Not ready Automatic enrollment is not ready. You can still enroll a computer by hand. See "Why automatic enrollment is not ready" below.';
const SB_DB_ONLY = ' (only with the certificate of this server in db)';
const SB_PUBLIC_ROWS = [
    ['HTTP netboot, or HTTPS netboot with a public certificate', 'secureboot/snponly-shimx64.efi', 'secureboot/arm64-efi/snponly-shimaa64.efi'],
    ['The same, when the boot file loads but the network does not start', 'secureboot/ipxe-shimx64.efi', 'secureboot/arm64-efi/ipxe-shimaa64.efi'],
];
const SB_PRIVATE_CA = 'HTTPS netboot with a private CA';
const SB_PRIVATE_IPXE = 'The same, when the network does not start';
const SB_CA_SECTION = 'HTTPS netboot with a certificate from a private CA';
const SB_CA_OWN = 'This server has its own files for this case. The shim of Microsoft starts the iPXE that has your CA. The computer needs the key of this server first. It is in the MOK list, or in db when the computer was enrolled in Setup Mode.';
const SB_CA_NO_ARM = 'There is no shim for arm64 here. An arm64 computer with Secure Boot on needs the certificate of this server in db. The MOK list is not enough.';
const SB_CA_NONE = 'This server has no files with a shim for this case. Run the installer with --rebuild-ipxe-with-my-ca. It makes the folder secureboot-local/, or it says why it cannot. Without that folder, only the files in the main TFTP folder can have your CA, and a computer with Secure Boot on starts them only when the certificate of this server is in db. The MOK list is not enough.';

// ---- A: no signing key ----------------------------------------------------
$page = sbDraw(array_merge(SB_AUTH, ['fog-enroll-mok.sh']));
$t->check('no key: one card, This server', ['This server'] === array_keys($page['cards']));
sbHas('no key: the card', $page['open'], [
    'Not signed. This server does not sign its FOS kernels for Secure Boot. Unless you chose --no-secure-boot, run the installer again. Then look in the installation log for a key generation error or a signing error.',
]);
$t->check('no key: no section, no field and no link', !preg_match('/<(details|input|a) /', $page['html']));

// ---- B: a normal server ---------------------------------------------------
$normal = $page = sbDraw(array_merge(SB_KIT, SB_AUTH));
$t->check('the three cards, in order', ['This server', 'Enroll a computer', 'More information'] === array_keys($page['cards']));
sbHas('ready: card 1', $page['cards']['This server'] ?? '', array_merge(SB_SERVER, ['Ready Automatic enrollment is ready.']));
sbHas('ready: card 2', $page['cards']['Enroll a computer'] ?? '', array_merge(SB_SETUP, SB_ATTENDED));
$t->check('ready: the sections, in order', array_keys(SB_SECTIONS) === array_keys($page['sections']));
foreach (SB_SECTIONS as $title => $texts) {
    sbHas('ready: section "' . $title . '"', $page['sections'][$title] ?? '', $texts);
}
$t->check('ready: nothing says Not ready', false === stripos($page['html'], 'not ready'));
$t->check('every section is closed', !preg_match('/<details[^>]*\sopen\b/', $page['html']));
$words = count(explode(' ', $page['open']));
$t->check('the open part has at most 750 words, and it has ' . $words, $words <= 750 && $words > 100);
$alerts = $page['dom']->query('//div[contains(@class, "alert-warning")]');
$t->check('five warnings, all outside of the sections', 5 === $alerts->length && 5 === substr_count($page['html'], 'alert-warning'));

// ---- C: a missing .auth file ----------------------------------------------
foreach (SB_AUTH as $missing) {
    $page = sbDraw(array_merge(SB_KIT, array_diff(SB_AUTH, [$missing])));
    sbHas("no $missing: card 1", $page['cards']['This server'] ?? '', array_merge(SB_SERVER, [SB_NOT_READY]));
    sbHas("no $missing: card 2", $page['cards']['Enroll a computer'] ?? '', SB_ATTENDED);
    $t->check("no $missing: the reasons are the first section", [SB_WHY] === array_slice(array_keys($page['sections']), 0, 1));
    sbHas("no $missing: the reasons", $page['sections'][SB_WHY] ?? '', [
        'The files PK.auth, KEK.auth and db.auth are not on this server. There are three possible reasons:',
        'The enrollment material is off for this installation, or there is no signing key. So the installer made no platform keys.',
        'The package efitools is not installed, and the installer could not build it from source.',
        'The installer could not build the files.',
        'Run the installer again. Read what it prints under "Publishing Secure Boot variable updates". It names the reason.',
    ]);
    foreach (SB_SETUP as $text) {
        $t->check("no $missing: card 2 does not say: $text", '' !== $page['open'] && false === strpos($page['open'], $text));
    }
}

// ---- D: the boot files for a private CA -----------------------------------
$x64 = 'snponly-shimx64.efi';
$arm = 'arm64-efi/snponly-shimaa64.efi';
$ipxe = 'ipxe-shimx64.efi';
$ipxearm = 'arm64-efi/ipxe-shimaa64.efi';
$withArm = [SB_PRIVATE_CA, 'secureboot-local/' . $x64, 'secureboot-local/' . $arm];
$noArm = [SB_PRIVATE_CA, 'secureboot-local/' . $x64, 'arm64-efi/snponly.efi'];
$states = [
    'no secureboot-local/' => [
        [],
        [[SB_PRIVATE_CA, 'snponly.efi' . SB_DB_ONLY, 'arm64-efi/snponly.efi' . SB_DB_ONLY]],
        [SB_CA_NONE],
    ],
    'secureboot-local/ with no x64 shim' => [
        [$arm, $ipxe, $ipxearm],
        [[SB_PRIVATE_CA, 'snponly.efi' . SB_DB_ONLY, 'arm64-efi/snponly.efi' . SB_DB_ONLY]],
        [SB_CA_NONE],
    ],
    'secureboot-local/ with every shim' => [
        [$x64, $arm, $ipxe, $ipxearm],
        [$withArm, [SB_PRIVATE_IPXE, 'secureboot-local/' . $ipxe, 'secureboot-local/' . $ipxearm]],
        [SB_CA_OWN],
    ],
    'secureboot-local/ with no arm64 shim' => [
        [$x64, $ipxe],
        [$noArm, [SB_PRIVATE_IPXE, 'secureboot-local/' . $ipxe, 'arm64-efi/ipxe.efi']],
        [SB_CA_OWN, SB_CA_NO_ARM],
    ],
    'no ipxe shim' => [[$x64, $arm], [$withArm], [SB_CA_OWN]],
    'an ipxe shim for x64 only' => [[$x64, $arm, $ipxe], [$withArm], [SB_CA_OWN]],
    'an ipxe shim for arm64 only' => [[$x64, $ipxe, $ipxearm], [$noArm], [SB_CA_OWN, SB_CA_NO_ARM]],
];
$pages = [];
foreach ($states as $name => $state) {
    list($local, $rows, $says) = $state;
    $pages[$name] = $page = sbDraw(array_merge(SB_KIT, SB_AUTH), $local);
    $t->check($name . ': the rows of the table', array_merge(SB_PUBLIC_ROWS, $rows) === $page['rows']);
    $section = $page['sections'][SB_CA_SECTION] ?? '';
    sbHas($name, $section, $says);
    foreach (array_diff([SB_CA_NONE, SB_CA_OWN, SB_CA_NO_ARM], $says) as $text) {
        $t->check($name . ' does not say: ' . $text, '' !== $section && false === strpos($section, substr($text, 0, 40)));
    }
}

// ---- E: the fingerprints, the downloads and the Copy buttons ---------------
foreach (['sha256', 'sha1'] as $algo) {
    $want = strtoupper(implode(':', str_split(hash($algo, SB_CERT), 2)));
    $field = $normal['dom']->query('//input[@readonly and @value="' . $want . '"]')->item(0);
    $id = $field instanceof \DOMElement ? $field->getAttribute('id') : '';
    $button = $normal['dom']->query('//button[@data-field="' . $id . '"]')->item(0);
    $t->check($algo . ': a read-only field with a label', '' !== $id && 1 === $normal['dom']->query('//label[@for="' . $id . '"]')->length);
    $t->check(
        $algo . ': its Copy button, with both messages',
        $button instanceof \DOMElement
        && 'btn btn-outline-secondary secureboot-copy' === $button->getAttribute('class')
        && 'Copied.' === $button->getAttribute('data-copied')
        && 'Could not copy. Select and copy the value manually.' === $button->getAttribute('data-copy-failed')
    );
    $t->check($algo . ': a status line', 1 === $normal['dom']->query('//*[@id="' . $id . '-status" and @role="status"]')->length);
}
foreach (SB_KIT as $file) {
    $t->check(
        $file . ' is a link, with its address escaped',
        false !== strpos($normal['html'], '<a href="/fog&amp;co/service/secureboot/' . $file . '">')
    );
}
$page = sbDraw(array_merge(['MOK.der', 'fog-enroll-mok.desktop'], SB_AUTH));
sbHas('no script in the kit', $page['cards']['This server'] ?? '', [
    'Downloads: MOK.der (the certificate), fog-enroll-mok.desktop (starts the script)',
]);
$t->check('a file that is not there is no link', false === strpos($page['html'], 'secureboot/fog-enroll-mok.sh'));
$t->check(
    'the link to the guide',
    false !== strpos($normal['html'], '<a href="https://docs.fogproject.org/en/latest/secure-boot-signing" target="_blank">')
);

// ---- F: the two facts that were wrong --------------------------------------
foreach ($pages as $name => $page) {
    $t->check($name . ': nothing is called unsigned', '' !== $page['open'] && !preg_match('/\bunsigned\b|\bnot signed\b/i', $page['html']));
    $t->check(
        $name . ': the MOK list is enough only behind a shim',
        !preg_match('/MOK enrolled/i', $page['html'])
        && (false !== strpos($page['html'], 'It is in the MOK list')) === in_array(SB_CA_OWN, $states[$name][2], true)
    );
}

$t->finish(', ' . $words . ' words in the open part');
