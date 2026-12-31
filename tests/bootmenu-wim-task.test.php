<?php
/**
 * A WIM task boots WinPE, or says why it cannot (#3029 phase 2, U2).
 *
 * THE RISK. The WinPE script that a WIM task boots wipes a disk. So the boot
 * must refuse early, with the reason on screen, when anything the script
 * needs later is missing, and it must never fall back to a FOS boot. The
 * checks render the real IpxeBootMenu (and UbootBootMenu) in the boot-menu
 * harness (tests/lib/bootmenu-render.php, one process for each scenario):
 *
 *  - a WIM deploy and a WIM capture render wimboot, the three media lines
 *    and the three injected files, each as `initrd -n <name> <url> <name>`
 *    (the trailing name is the BIOS CPIO name)
 *    (the U0 finding: on UEFI the trailing name does not rename a file, and
 *    WinPE then stops with 0xc000000f), and no FOS kernel line;
 *  - the boot records the node and arms the task once, like a FOS boot;
 *  - who asks: ARM, 32-bit UEFI and the U-Boot menu refuse; a WIM task with
 *    no flagged media, or only incomplete flagged media, refuses; another
 *    host, a pending host, a hostless task, a firmware-first task, a debug
 *    task, a disabled image and an unknown engine refuse; a multicast WIM
 *    task refuses; a task that asks for the target disk boots WinPE (#3575);
 *  - the transport guard, one refusal for each precondition: an http web
 *    address with no pin, a node without "Serve images over HTTPS", a capture
 *    node without "Accept captures over HTTPS", an FTP path that is not the
 *    root path, a deploy with no verified copy on the node;
 *  - Require Verified (#3323): an open verification request on the selected
 *    node, or on a node of the group when the group pick refuses, shows the
 *    wait screen; no open request, or a Partclone deploy, keeps the refusal;
 *  - two at once: two failing preconditions give the first; two flagged
 *    media give the lowest complete one;
 *  - fails open: a verified-copy read that fails refuses, and a node save
 *    that fails refuses; neither arms the task;
 *  - edge input: an FTP path with a trailing slash is the root path; a
 *    Partclone task with flagged media present still boots FOS;
 *  - a computer with no host record, after a login or a boot PIN (#3576): the
 *    same lines, and the boot token in the one request of fog.ini. Every
 *    refusal comes before the task is made, and no saved token boots nothing.
 *
 * Usage: php tests/bootmenu-wim-task.test.php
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

$root = dirname(__DIR__);
$renderer = __DIR__ . '/lib/bootmenu-render.php';
$ipxe = $root . '/packages/web/src/Boot/IpxeBootMenu.php';
$uboot = $root . '/packages/web/src/Boot/UbootBootMenu.php';

$fails = [];
$checks = 0;
$check = function (string $what, bool $ok) use (&$fails, &$checks) {
    $checks++;
    if (!$ok) {
        $fails[] = $what;
    }
};

/**
 * Renders one scenario in a child process and returns its output.
 *
 * @param array  $scenario  the scenario
 * @param string $classFile the menu class under test
 *
 * @return string
 */
$render = function (array $scenario, string $classFile) use ($renderer) {
    $proc = proc_open(
        [PHP_BINARY, $renderer, json_encode($scenario), $classFile],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    $out = '';
    if (is_resource($proc)) {
        $out = (string)stream_get_contents($pipes[1])
            . (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
    }
    return $out;
};

// A TEST-NET address: never an address of the machine that runs the test,
// so FosTlsPin::kernelWeb() reads the node's stored pin for it, as it does
// for a storage node that renders the menu for the main server (#2906).
$web = '192.0.2.7';
$pin = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';
$node = [
    'tlsPin' => $pin,
    'serveHttps' => 1,
    'acceptUpload' => 1,
    'ftppath' => '/images',
    'webroot' => 'fog',
];
$deploy = [
    'request' => ['arch' => 'x86_64', 'platform' => 'efi'],
    // A WIM task boots only from a pinned https origin (#3280).
    'httpproto' => 'https',
    'settings' => ['FOG_WEB_HOST' => $web],
    'storageNodeIp' => $web,
    'storageNodeFields' => $node,
    'verifiedNodes' => [1],
    'winpeMedia' => [5 => ['pe-wim', true, true], 6 => ['pe-plain', true]],
    'printTaskNode' => true,
    'printTaskWrites' => true,
    'host' => [
        'id' => 1,
        'name' => 'testhost',
        'task' => [
            'id' => 1,
            'hostID' => 1,
            'typeID' => 1,
            'tasktype' => [
                'id' => 1,
                'imaging' => true,
                'initneeded' => true,
                'kernelArgs' => 'type=down',
            ],
            'image' => [
                'id' => 1,
                'path' => 'wimimage',
                'engine' => 'wim',
                'isEnabled' => 1,
            ],
        ],
    ],
];
$capture = $deploy;
unset($capture['verifiedNodes']);
$capture['host']['task']['typeID'] = 2;
$capture['host']['task']['tasktype'] = [
    'id' => 2,
    'imaging' => true,
    'initneeded' => true,
    'capture' => true,
    'kernelArgs' => 'type=up',
];

// Every line comes from the pinned https boot origin: the injected files
// carry the pin and the script (T2).
$svc = "https://$web/fog/service";
$tls = $svc;
$block = function (int $media, string $token = '') use ($svc, $tls) {
    $fail = ' || goto winpetaskfailed';
    // The host and the task that the boot is for (#4563), or the boot token.
    $params = "params$fail\n" . ('' === $token
        ? "param fogmac 00:11:22:33:44:55$fail\nparam fogtaskid 1$fail\n"
        : "param fogtoken $token$fail\n");
    $post = '##params';
    return "kernel $svc/ipxe/wimboot$fail\n"
        . "initrd $svc/ipxe/winpe/$media/bcd BCD$fail\n"
        . "initrd $svc/ipxe/winpe/$media/boot.sdi boot.sdi$fail\n"
        . "initrd $svc/ipxe/winpe/$media/boot.wim boot.wim$fail\n"
        . "initrd -n fogwinpe.ps1 $tls/winpe/fogwinpe.ps1 fogwinpe.ps1$fail\n"
        . "initrd -n winpeshl.ini $tls/winpe/winpeshl.ini winpeshl.ini$fail\n"
        . $params
        . "initrd -n fog.ini $tls/winpe/config.php$post fog.ini$fail\n"
        . "boot$fail\n"
        . ":winpetaskfailed\n"
        . "echo Could not boot the WinPE task media.\n"
        . "sleep 15\n"
        . "exit\n";
};
$noFos = ['kernel bzImage', 'type=down', 'type=up', 'storage=', 'img=wimimage'];
// A refusal shows the default menu, whose Client System Information entry
// has its own `kernel bzImage ... mode=sysinfo` line, so a refusal is checked
// for the task's FOS arguments instead.
$taskFos = ['type=down', 'type=up', 'storage=', 'img=wimimage'];
$refused = function (string $out, string $reason) use ($taskFos) {
    if (false === strpos($out, $reason)
        || false !== strpos($out, '/ipxe/wimboot')
        || false === strpos($out, "#harness-task-saves 0\n")
        || false === strpos($out, "#harness-arms 0\n")
    ) {
        return false;
    }
    foreach ($taskFos as $line) {
        if (false !== strpos($out, $line)) {
            return false;
        }
    }
    return true;
};

// ----- the boot ------------------------------------------------------------

$out = $render($deploy, $ipxe);
$check('deploy: the exact WinPE task lines, injected files with initrd -n', false !== strpos($out, $block(5)));
foreach ($noFos as $line) {
    $check("deploy: no FOS line ($line)", false === strpos($out, $line));
}
$check('deploy: no injected file uses the trailing-name form', !preg_match('#^initrd http\S+/winpe/\S+ (fog\.ini|winpeshl\.ini|fogwinpe\.ps1)#m', $out));
$check('deploy: no injected file is fetched over plain http', !preg_match('#^initrd -n \S+ http://#m', $out));
$check('deploy: the task records its node once and is armed once', false !== strpos($out, "#harness-task-node 1\n#harness-task-group 1\n") && false !== strpos($out, "#harness-task-saves 1\n") && false !== strpos($out, "#harness-arms 1\n"));

$out = $render($capture, $ipxe);
$check('capture: the exact WinPE task lines', false !== strpos($out, $block(5)));
$check('capture: no FOS line', false === strpos($out, 'kernel bzImage') && false === strpos($out, 'type=up'));
$check('capture: armed once', false !== strpos($out, "#harness-arms 1\n"));

$bios = $deploy;
$bios['request']['platform'] = 'bios';
$check('BIOS x86_64 boots WinPE too', false !== strpos($render($bios, $ipxe), $block(5)));

// Two flagged media: the lowest id that is complete.
$two = $deploy;
$two['winpeMedia'] = [3 => ['pe-partial', false, true], 8 => ['pe-b', true, true], 9 => ['pe-c', true, true]];
$check('two at once: two flagged media boot the lowest complete one', false !== strpos($render($two, $ipxe), $block(8)));

$trailing = $capture;
$trailing['storageNodeFields']['ftppath'] = '/images/';
$check('edge: an FTP path with a trailing slash is the root path', false !== strpos($render($trailing, $ipxe), $block(5)));

// ----- who asks ------------------------------------------------------------

$x86 = 'WIM imaging needs an x86_64 client';
$arm = $deploy;
$arm['request'] = ['arch' => 'arm64', 'platform' => 'efi'];
$check('ARM refuses before any node or arm', $refused($render($arm, $ipxe), $x86));
$efi32 = $deploy;
$efi32['request'] = ['arch' => 'x86_64', 'platform' => 'efi', 'buildarch' => 'i386'];
$check('32-bit UEFI refuses', $refused($render($efi32, $ipxe), $x86));

$out = $render($deploy, $uboot);
$check('the U-Boot menu refuses a WIM task and boots no FOS', false !== strpos($out, $x86) && false !== strpos($out, 'localboot 0') && false === strpos($out, 'type=down') && false !== strpos($out, "#harness-arms 0\n"));
$out = $render($deploy + ['renderOnly' => true], $uboot);
$check('a U-Boot TFTP render of a WIM task refuses, saves nothing and arms nothing', false !== strpos($out, $x86) && false === strpos($out, 'type=down') && false !== strpos($out, "#harness-task-saves 0\n") && false !== strpos($out, "#harness-arms 0\n"));

$noFlag = $deploy;
$noFlag['winpeMedia'] = [5 => ['pe-plain', true]];
$check('no flagged media refuses', $refused($render($noFlag, $ipxe), 'No complete WinPE media is set to "Use for WIM imaging".'));
$partial = $deploy;
$partial['winpeMedia'] = [5 => ['pe-partial', false, true]];
$check('flagged but incomplete media refuses', $refused($render($partial, $ipxe), 'No complete WinPE media is set to "Use for WIM imaging".'));

$host = 'A WIM task needs a registered host.';
$other = $deploy;
$other['host']['task']['hostID'] = 2;
$check('a task of another host refuses', $refused($render($other, $ipxe), $host));
$pending = $deploy;
$pending['host']['pending'] = true;
$check('a pending host refuses', $refused($render($pending, $ipxe), $host));
$token = $deploy;
$token['host']['task']['tokenHash'] = str_repeat('a', 64);
$check('a boot PIN (token) task refuses', $refused($render($token, $ipxe), $host));
$ff = $deploy;
$ff['host']['task']['firmwareFirst'] = 1;
$check('a firmware-first task refuses', $refused($render($ff, $ipxe), 'WIM tasks do not support firmware-first deploys.'));
// The WinPE script asks for the target disk (#3575). It reads the mode from
// hostinfo.php, so the boot lines are the ones of any WIM deploy.
foreach ([1, 2] as $mode) {
    $ds = $deploy;
    $ds['host']['task']['diskselect'] = $mode;
    $check("a target-disk menu task (mode $mode) boots WinPE", false !== strpos($render($ds, $ipxe), $block(5)));
}
$debug = $deploy;
$debug['host']['task']['typeID'] = 15;
$debug['host']['task']['tasktype']['id'] = 15;
$debug['host']['task']['tasktype']['debug'] = true;
$check('a debug deploy refuses', $refused($render($debug, $ipxe), 'WIM images support only deploy and capture tasks.'));
$disabled = $deploy;
$disabled['host']['task']['image']['isEnabled'] = 0;
$check('a disabled image refuses', $refused($render($disabled, $ipxe), 'Image is not enabled'));
$unknown = $deploy;
$unknown['host']['task']['image']['engine'] = 'other';
$check('an unknown engine refuses and never boots FOS', $refused($render($unknown, $ipxe), 'Unknown imaging engine.'));
$mcast = $deploy;
$mcast['host']['task']['typeID'] = 8;
$mcast['host']['task']['tasktype'] = ['id' => 8, 'imaging' => true, 'initneeded' => true, 'multicast' => true, 'kernelArgs' => 'type=down'];
$check('a multicast WIM task refuses', $refused($render($mcast, $ipxe), 'WIM images do not support multicast.'));
$noMac = $deploy;
$noMac['host']['mac'] = '';
// Refused before a node is picked, so `storage=` is the one of the default menu.
$out = $render($noMac, $ipxe);
$check(
    'a host with no MAC refuses: WinPE could not name it (#4563)',
    false !== strpos($out, 'The task does not start: this host has no MAC address that FOG can use.')
        && false === strpos($out, '/ipxe/wimboot') && false === strpos($out, 'type=down') && false === strpos($out, 'img=wimimage')
        && false !== strpos($out, "#harness-task-saves 0\n") && false !== strpos($out, "#harness-arms 0\n")
);
$ignored = $deploy;
$ignored['host']['imageignored'] = true;
$out = $render($ignored, $ipxe);
$check('an image-ignored MAC boots neither WinPE nor FOS', false !== strpos($out, 'set to be ignored') && false === strpos($out, 'wimboot') && false === strpos($out, 'type=down') && false !== strpos($out, "#harness-arms 0\n"));

// ----- the transport guard -------------------------------------------------

$httpsBoot = 'WIM imaging needs an https boot address with a TLS pin for the FOG server.';
$noPin = $deploy;
unset($noPin['storageNodeFields']['tlsPin']);
$check('an https boot with no pin refuses', $refused($render($noPin, $ipxe), $httpsBoot));
$httpBoot = $deploy;
$httpBoot['httpproto'] = 'http';
$check('an http boot with a pin refuses', $refused($render($httpBoot, $ipxe), $httpsBoot));
$noServe = $deploy;
$noServe['storageNodeFields']['serveHttps'] = 0;
$check('deploy: a node without Serve images over HTTPS refuses', $refused($render($noServe, $ipxe), 'WIM imaging needs "Serve images over HTTPS" on the storage node DefaultMember.'));
$noServeCap = $capture;
$noServeCap['storageNodeFields']['serveHttps'] = 0;
$check('capture: a node without Serve images over HTTPS refuses', $refused($render($noServeCap, $ipxe), 'WIM imaging needs "Serve images over HTTPS" on the storage node DefaultMember.'));
$noAccept = $capture;
$noAccept['storageNodeFields']['acceptUpload'] = 0;
$check('capture: a node without Accept captures over HTTPS refuses', $refused($render($noAccept, $ipxe), 'WIM capture needs "Accept captures over HTTPS" on the storage node DefaultMember.'));
$ftp = $capture;
$ftp['storageNodeFields']['ftppath'] = '/images/dev';
$check('capture: an FTP path that is not the root path refuses', $refused($render($ftp, $ipxe), 'WIM capture needs the FTP path of the storage node DefaultMember to be its image path.'));
$unverified = $deploy;
unset($unverified['verifiedNodes']);
$check('deploy: no verified copy of the current generation refuses', $refused($render($unverified, $ipxe), 'WIM deploy needs a verified copy of the image on the storage node DefaultMember.'));
$waiting = $unverified;
$waiting['host']['task']['image']['generation'] = 1;
$waiting['host']['task']['storagenodeID'] = 2;
$waiting['host']['task']['storagegroupID'] = 2;
$waiting['openVerifyNodes'] = [1];
$out = $render($waiting, $ipxe);
$check('an open verification request renders a manual retry on the live boot endpoint',
    false !== strpos($out, 'menu Waiting for WIM image verification')
        && false !== strpos($out, 'choose --default wimverifyretry --timeout 15000 wimverifychoice || goto wimverifyexit')
        && false !== strpos($out, 'param mac0 ${net0/mac}')
        && false !== strpos($out, 'param platform ${platform}')
        && false !== strpos($out, "chain -ar https://$web/fog/service/ipxe/boot.php##params || goto wimverifyerror")
        && false === strpos($out, ':MENU')
        && false === strpos($out, 'wimboot')
        && false === strpos($out, 'type=down'));
// The bold title is not readable on a middle color (#4175).
$middle = $waiting;
$middle['settings'] = ['FOG_IPXE_USE_SERVER_COLOR' => '1', 'FOG_SERVER_COLOR' => '#808080'] + $waiting['settings'];
$check('the wait screen has its title as a line on a middle server color', false !== strpos(
    $render($middle, $ipxe),
    "\nmenu\nitem --gap -- Waiting for WIM image verification\nitem --key r "
));
$check('waiting preserves the task assignment and does not save or arm',
    false !== strpos($out, "#harness-task-node 2\n")
        && false !== strpos($out, "#harness-task-group 2\n")
        && false !== strpos($out, "#harness-task-saves 0\n")
        && false !== strpos($out, "#harness-arms 0\n"));
$verifiedAfterWait = $waiting;
$verifiedAfterWait['settings']['IMAGEVERIFYDEPLOYPOLICY'] = 'off';
$verifiedAfterWait['verifiedNodes'] = [1];
$out = $render($verifiedAfterWait, $ipxe);
$check('a fresh boot of the same task after verification boots native WinPE',
    false !== strpos($out, '/ipxe/wimboot')
        && false !== strpos($out, "#harness-task-node 1\n")
        && false !== strpos($out, "#harness-task-saves 1\n")
        && false !== strpos($out, "#harness-arms 1\n")
        && false === strpos($out, 'wimverifyretry'));
$otherNode = $waiting;
$otherNode['openVerifyNodes'] = [2];
$check('a verification request for another node still refuses',
    $refused($render($otherNode, $ipxe), 'WIM deploy needs a verified copy'));
$waitingDisabled = $waiting;
$waitingDisabled['settings']['IMAGEVERIFYGLOBALENABLED'] = '0';
$check('a request with verification disabled still refuses',
    $refused($render($waitingDisabled, $ipxe), 'WIM deploy needs a verified copy'));
$waitingNoHttps = $waiting;
$waitingNoHttps['storageNodeFields']['serveHttps'] = 0;
$check('a request with bad transport configuration still refuses',
    $refused($render($waitingNoHttps, $ipxe), 'WIM imaging needs "Serve images over HTTPS"'));
// Require Verified refuses before the WIM guard runs (#3323). A refusal
// that is only an open verification request for the current generation
// shows the same wait; any other refusal keeps its text.
$waitScreen = function (string $out): bool {
    return false !== strpos($out, 'menu Waiting for WIM image verification')
        && false !== strpos($out, 'choose --default wimverifyretry --timeout 15000 wimverifychoice || goto wimverifyexit')
        && false === strpos($out, 'policy Require Verified')
        && false === strpos($out, 'wimboot')
        && false !== strpos($out, "#harness-task-saves 0\n")
        && false !== strpos($out, "#harness-arms 0\n");
};
$required = $waiting;
$required['verifiedNodes'] = [];
$check('Require Verified: an open request on the selected node shows the wait screen',
    $waitScreen($render($required, $ipxe)));
$requiredNoRequest = $required;
$requiredNoRequest['openVerifyNodes'] = [];
$check('Require Verified: no verified copy and no open request keeps the refusal',
    $refused($render($requiredNoRequest, $ipxe), 'is not verified (Not Verified); the deploy is refused (policy Require Verified)'));
$requiredOtherNode = $required;
$requiredOtherNode['openVerifyNodes'] = [2];
$check('Require Verified: an open request on another node keeps the hand-off refusal',
    $refused($render($requiredOtherNode, $ipxe), 'the deploy is refused (policy Require Verified)'));
$groupMessage = 'Image wimimage has no verified copy on any node in storage group G (policy Require Verified)';
$requiredGroup = $required;
$requiredGroup['groupRefusal'] = $groupMessage;
$requiredGroup['groupDeployNodes'] = [1, 3];
$requiredGroup['openVerifyNodes'] = [3];
$check('Require Verified: an open request on a node of the group shows the wait screen',
    $waitScreen($render($requiredGroup, $ipxe)));
$requiredGroupNoRequest = $requiredGroup;
$requiredGroupNoRequest['openVerifyNodes'] = [];
$check('Require Verified: no node of the group with an open request keeps the group refusal',
    $refused($render($requiredGroupNoRequest, $ipxe), $groupMessage));
$requiredGroupOutside = $requiredGroup;
$requiredGroupOutside['openVerifyNodes'] = [4];
$check('Require Verified: an open request on a node outside the group keeps the group refusal',
    $refused($render($requiredGroupOutside, $ipxe), $groupMessage));
// A location with a group and no node: its pick has a pool that is off, and
// the second pick finds no verified node (#4172).
$requiredRepick = $requiredGroup;
$requiredRepick['hookMutations'] = ['BOOT_TASK_NEW_SETTINGS' => ['StorageNode' => ['storagenode' => 1]]];
$requiredRepick['groupPicks'] = [1];
$requiredRepick['storagePoolRoots'] = [1 => null];
$check('Require Verified: a second pick for a location, with an open request in its group, shows the wait screen',
    $waitScreen($render($requiredRepick, $ipxe)));
$requiredRepick['openVerifyNodes'] = [];
$check('Require Verified: a second pick with no open request keeps the group refusal',
    $refused($render($requiredRepick, $ipxe), $groupMessage));
$requiredPartclone = $required;
$requiredPartclone['host']['task']['image']['engine'] = 'partclone';
$out = $render($requiredPartclone, $ipxe);
$check('Require Verified: a Partclone deploy with an open request keeps the refusal',
    false !== strpos($out, 'the deploy is refused (policy Require Verified)')
        && false === strpos($out, 'wimverifyretry'));
$both = $noServe;
unset($both['storageNodeFields']['tlsPin']);
$check('two at once: no pin and no HTTPS node give the first, the boot address', $refused($render($both, $ipxe), $httpsBoot));

// ----- fails open ----------------------------------------------------------

$readFails = $deploy;
unset($readFails['verifiedNodes']);
$readFails['verifyReadThrows'] = true;
$check('a verified-copy read that fails refuses', $refused($render($readFails, $ipxe), 'WIM imaging could not read the storage node settings.'));
$out = $render($deploy + ['taskSaveFails' => true], $ipxe);
$check('a node save that fails refuses and arms nothing', false !== strpos($out, 'Could not bind the WinPE task to its storage node.') && false === strpos($out, 'wimboot') && false !== strpos($out, "#harness-arms 0\n"));

// ----- a Partclone task is unchanged ---------------------------------------

$partclone = $deploy;
$partclone['host']['task']['image']['engine'] = 'partclone';
$out = $render($partclone, $ipxe);
$check('a Partclone task with flagged media present boots FOS', false !== strpos($out, 'type=down') && false === strpos($out, 'wimboot'));
// The two values of an imported file (#3574) go to WinPE in the hostinfo
// reply, never in a boot menu.
$partclone['host']['task']['image'] = ['wimIndex' => 6, 'wimAppliedBytes' => 500] + $partclone['host']['task']['image'];
$same = $render($partclone, $ipxe);
$check('its kernel line does not change with wimIndex and wimAppliedBytes', $out === $same);
$imported = $deploy;
$imported['host']['task']['image'] = ['wimIndex' => 6, 'wimAppliedBytes' => 500] + $imported['host']['task']['image'];
$out = $render($imported, $ipxe);
$check('an imported WIM file boots WinPE as a captured one does', false !== strpos($out, 'wimboot') && $out === $render($deploy, $ipxe));
// A task of one edition of that file (#3571). Its generation is that of the
// file when the task was made.
$edition = $deploy;
$edition['host']['task']['image'] = ['wimIndex' => 1, 'wimAppliedBytes' => 500, 'generation' => 4] + $edition['host']['task']['image'];
$owner = $render($edition, $ipxe);
$edition['host']['task'] = ['wimIndex' => 6, 'wimAppliedBytes' => 20000000000, 'wimGeneration' => 4] + $edition['host']['task'];
$check('a task of an edition boots WinPE as a task of its file does', false !== strpos($owner, 'wimboot') && $owner === $render($edition, $ipxe));
foreach ([3, 5] as $generation) {
    $edition['host']['task']['wimGeneration'] = $generation;
    $check(
        "the file changed after the task was made ($generation): the boot is refused and nothing is armed",
        $refused($render($edition, $ipxe), 'The WIM file changed after this task was created. Create the task again.')
    );
}

// ----- a computer with no host record (#3576) ------------------------------

$fixed = 'fixedtoken0123456789abcdef0123456789abcdef0123456789abcdef01';
$first = 'aa:bb:cc:dd:ee:01';
$booted = 'aa:bb:cc:dd:ee:02';
$hostless = $deploy;
unset($hostless['host'], $hostless['printTaskNode'], $hostless['printTaskWrites']);
// boot.php puts mac0 first in the list of cards. The computer booted from the
// second one.
$hostless['request'] += ['mac0' => $first, 'macboot' => $booted];
$hostless['requestMacs'] = [$first, $booted];
$hostless['falseTasking'] = ['id' => 1, 'name' => 'win', 'imagetype' => 'n'] + $deploy['host']['task']['image'];
$hostless['falseTaskingUser'] = 'menuuser';
$hostless += ['remoteaddr' => '198.51.100.40', 'printBootTokenTask' => true, 'printArm' => true];
$issuedFor = function (string $mac): string {
    return "\n#boottoken [{\"taskType\":\"Deploy\",\"image\":\"win\",\"mac\":\"$mac\",\"createdBy\":\"menuuser\"}]\n";
};
// The default menu has FOS lines of its own, so only the ones of a deploy.
$noDeploy = function (string $out) use ($fixed): bool {
    foreach (['/ipxe/wimboot', 'type=down', 'img=wimimage', 'winpetaskfailed', $fixed, 'wimverifyretry'] as $line) {
        if (false !== strpos($out, $line)) {
            return false;
        }
    }
    return true;
};
$refusedHostless = function (string $out, string $reason) use ($noDeploy): bool {
    return $noDeploy($out)
        && false !== strpos($out, $reason)
        && false !== strpos($out, "\n#boottoken []\n")
        && false !== strpos($out, "#arm []\n#arm-issue []\n");
};

$out = $render($hostless, $ipxe);
$check('no host: the exact WinPE lines, with the token directly before fog.ini', false !== strpos($out, $block(5, $fixed)));
$winpe = (string)strstr($out, "kernel $svc/ipxe/wimboot");
$check('no host: one ##params and one token in the lines of the deploy', 1 === substr_count($winpe, '##params') && 1 === substr_count($out, $fixed));
$check('no host: no FOS line of the deploy', false === strpos($out, 'type=down') && false === strpos($out, 'img=wimimage'));
$check('no host: one token, for the card that booted', false !== strpos($out, $issuedFor($booted)));
$check('no host: the task has the node, and the fields of a plain WIM image',
    false !== strpos($out, '#boottoken-task [{"nodeID":1,"shutdown":false,"wim":{"diskselect":0,"wimIndex":0,"wimAppliedBytes":0,"wimGeneration":0,"wimEditionID":null}}]'));
$check('no host: the task gets no boot address and is not armed', false !== strpos($out, "#arm []\n#arm-issue [\"\"]\n"));

$case = $hostless;
$case['request']['platform'] = 'bios';
$check('no host: BIOS boots WinPE too', false !== strpos($render($case, $ipxe), $block(5, $fixed)));
$case = $hostless;
$case['host'] = ['id' => 1, 'name' => 'testhost', 'pending' => 1];
$out = $render($case, $ipxe);
$check('a pending host boots as a computer with no record', false !== strpos($out, $block(5, $fixed)) && false !== strpos($out, $issuedFor($booted)));
$case = $hostless;
unset($case['request']['macboot']);
$check('no host: a loader that sends no macboot gives mac0', false !== strpos($render($case, $ipxe), $issuedFor($first)));
$case['request']['mac0'] = 'AA:BB:CC:DD:EE:03|aa:bb:cc:dd:ee:04';
$check('no host: the address is lower case, and one address', false !== strpos($render($case, $ipxe), $issuedFor('aa:bb:cc:dd:ee:03')));

// Shutdown: WinPE has no kernel line, so the task holds each source of it.
foreach (['shutdown=1' => 'true', 'shutdown=0' => 'false'] as $args => $want) {
    $out = $render(['request' => ['extraargs' => $args] + $hostless['request']] + $hostless, $ipxe);
    $check("no host: extraargs $args give the task shutdown $want", false !== strpos($out, "\"shutdown\":$want,"));
}

$pending = ['id' => 1, 'name' => 'testhost', 'pending' => 1];
$sources = [
    'FOG_KERNEL_ARGS' => function (string $args) use ($hostless): array {
        return ['settings' => ['FOG_KERNEL_ARGS' => $args] + $hostless['settings']];
    },
    'a pending host' => function (string $args) use ($pending): array {
        return ['host' => $pending + ['kernelArgs' => $args]];
    },
    'extraargs' => function (string $args) use ($hostless): array {
        return ['request' => ['extraargs' => $args] + $hostless['request']];
    },
];
foreach ($sources as $source => $with) {
    $out = $render($with('quiet shutdown=1') + $hostless, $ipxe);
    $check("no host: shutdown=1 of $source goes to the task", false !== strpos($out, '"shutdown":true,'));
}

// Every refusal, with no task made.
$main = 'A WIM deploy to an unregistered computer must start from the main FOG server.';
$noMac = 'This computer sent no valid network address.';
$noMedia = 'No complete WinPE media is set to "Use for WIM imaging".';
$request = $hostless['request'];
$nodeFields = $hostless['storageNodeFields'];
$policyOff = ['IMAGEVERIFYDEPLOYPOLICY' => 'off'] + $hostless['settings'];
$refusals = [
    'a storage node' => [['onNode' => true], $main],
    // Only a pending host has a record that a plugin can read.
    'a plugin that moved the web address' => [
        [
            'host' => ['id' => 1, 'name' => 'testhost', 'pending' => 1],
            'hookMutations' => ['BOOT_ITEM_NEW_SETTINGS' => ['webserver' => '192.0.2.8']],
        ],
        $main,
    ],
    'no network address' => [['request' => ['macboot' => '', 'mac0' => ''] + $request], $noMac],
    'an address that is none' => [['request' => ['macboot' => 'aa:bb:cc:dd:ee'] + $request], $noMac],
    'an address with a line after it' => [['request' => ['macboot' => "$booted\nshell"] + $request], $noMac],
    'a debug deploy' => [['request' => ['extraargs' => 'mode=debug'] + $request], 'WIM images support only deploy and capture tasks.'],
    'an image that is disabled' => [['falseTasking' => ['isEnabled' => 0] + $hostless['falseTasking']], 'Image is not enabled'],
    'ARM' => [['request' => ['arch' => 'arm64'] + $request], $x86],
    '32-bit UEFI' => [['request' => ['buildarch' => 'i386'] + $request], $x86],
    'an http boot' => [['httpproto' => 'http'], $httpsBoot],
    'no TLS pin' => [['storageNodeFields' => ['tlsPin' => ''] + $nodeFields], $httpsBoot],
    'no flagged media' => [['winpeMedia' => [5 => ['pe-plain', true]]], $noMedia],
    'incomplete media' => [['winpeMedia' => [5 => ['pe-partial', false, true]]], $noMedia],
    'a node without Serve images over HTTPS' => [
        ['storageNodeFields' => ['serveHttps' => 0] + $nodeFields],
        'WIM imaging needs "Serve images over HTTPS" on the storage node DefaultMember.',
    ],
    'no verified copy, with the policy off' => [
        ['verifiedNodes' => [], 'settings' => $policyOff],
        'WIM deploy needs a verified copy of the image on the storage node DefaultMember.',
    ],
    'a copy that waits for its verification' => [
        ['verifiedNodes' => [], 'openVerifyNodes' => [1], 'settings' => $policyOff],
        'WIM deploy needs a verified copy of the image on the storage node DefaultMember.',
    ],
    'Require Verified, a copy that waits' => [
        ['verifiedNodes' => [], 'openVerifyNodes' => [1]],
        'the deploy is refused (policy Require Verified)',
    ],
    'Require Verified, no node of the group' => [['groupRefusal' => $groupMessage], $groupMessage],
    'a node read that fails' => [
        ['verifyReadThrows' => true, 'settings' => $policyOff],
        'WIM imaging could not read the storage node settings.',
    ],
    'a disabled pool or an image that moves' => [['storagePoolRoots' => [1 => null]], 'Assigned storage path is unavailable'],
    'a storage query that fails' => [['storagePoolRoots' => [1 => false]], 'The server could not resolve the image storage.'],
    'a multicast join' => [
        ['falseTaskingSession' => ['id' => 5, 'port' => 9000, 'maxwait' => 5]],
        'WIM images do not support multicast.',
    ],
    // Two at once: the first reason in the order of the checks.
    'a node, and no address' => [['onNode' => true, 'request' => ['macboot' => '', 'mac0' => ''] + $request], $main],
    'no address, and ARM' => [['request' => ['macboot' => 'x', 'arch' => 'arm64'] + $request], $noMac],
    'ARM, and no media' => [['request' => ['arch' => 'arm64'] + $request, 'winpeMedia' => []], $x86],
    'no media, and a node without HTTPS' => [
        ['winpeMedia' => [], 'storageNodeFields' => ['serveHttps' => 0] + $nodeFields],
        $noMedia,
    ],
];
foreach ($refusals as $what => list($extra, $reason)) {
    $check("no host: $what is refused before a task is made", $refusedHostless($render($extra + $hostless, $ipxe), $reason));
}

// An argument that names the disk, asks for it, or stops for a person. WinPE
// does not get it, so the deploy would erase a disk that nobody chose.
$lost = [
    'fdrive=/dev/nvme0n1' => 'fdrive',
    'quiet FDRIVE=SERIAL2' => 'fdrive',
    'diskselect=1' => 'diskselect',
    'isdebug=yes' => 'isdebug',
    'mode=onlydebug' => 'mode',
];
foreach ($sources as $source => $with) {
    foreach ($lost as $args => $name) {
        if ('extraargs' === $source && in_array($name, ['isdebug', 'mode'], true)) {
            continue;
        }
        $check("no host: $args in $source is refused before a task is made", $refusedHostless(
            $render($with($args) + $hostless, $ipxe),
            "A WIM deploy to an unregistered computer cannot use the kernel argument $name."
        ));
    }
    foreach (['fdrive= quiet', 'xfdrive=1', 'isdebug=no', 'mode=quick'] as $args) {
        $check("no host: $args in $source deploys", false !== strpos($render($with($args) + $hostless, $ipxe), $block(5, $fixed)));
    }
}

// The task cannot be saved. FOS boots without one, WinPE does not.
$out = $render($hostless + ['bootTokenFails' => true], $ipxe);
$check('no host: a task that is not saved is refused, with no WinPE line and no token',
    $noDeploy($out) && false !== strpos($out, 'The deploy task could not be saved.') && false !== strpos($out, $issuedFor($booted)));
$plain = $hostless;
$plain['falseTasking']['engine'] = 'partclone';
$out = $render($plain, $ipxe);
$check('no host: a Partclone image boots FOS as before, for the first card and with a boot address',
    false !== strpos($out, " fogtoken=$fixed") && false === strpos($out, '/ipxe/wimboot')
        && false !== strpos($out, $issuedFor($first)) && false !== strpos($out, '#arm-issue ["198.51.100.40"]'));
$out = $render($plain + ['bootTokenFails' => true], $ipxe);
$check('no host: a Partclone image with no saved task still boots FOS', false !== strpos($out, 'img=wimimage') && false === strpos($out, 'fogtoken='));

if ($fails) {
    echo "FAIL (" . count($fails) . " of $checks):\n  - " . implode("\n  - ", $fails) . "\n";
    exit(1);
}
echo "ok  bootmenu-wim-task: $checks checks passed\n";
exit(0);
