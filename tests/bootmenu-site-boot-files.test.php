<?php
/**
 * IpxeBootMenu and UbootBootMenu with boot files from a site node (#2892
 * phase 2, slice S2).
 *
 * THE RISK. A wrong node costs a client its boot, so the menus must use a
 * node only when SiteBootFiles::pick() names one, and must fall back to this
 * server when the node does not answer. The selector has its own test
 * (tests/site-boot-files-pick.test.php). Here a fixed-answer stand-in
 * (tests/lib/bootmenu-sbf-render.php) gives the answer, and the real menus
 * run in the golden-file harness:
 *
 *  - iPXE, a node picked: the kernel is fetched as fogkern from the node with
 *    a fallback to the relative name, `kernel fogkern` selects it, initrd=
 *    keeps the init name, and the init line has the same fallback;
 *  - no node: the output has no fogkern at all;
 *  - the https scheme and the client address reach the selector;
 *  - a plugin that changed the kernel, init or web server (the shape the
 *    Location plugin writes) gets no selector call and no rewrite;
 *  - the false-tasking paths, an unregistered host and a pending host carry
 *    the node lines too;
 *  - the menu's own kernel entries carry them (the default branch);
 *  - U-Boot: label fog has the node URLs and label fogmaster the same lines
 *    on this server; no node means one label; the TFTP render and a
 *    host with nothing to boot are untouched.
 *
 * Usage: php tests/bootmenu-site-boot-files.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__);
$renderer = __DIR__ . '/lib/bootmenu-sbf-render.php';
$ipxe = $root . '/packages/web/src/Boot/IpxeBootMenu.php';
$uboot = $root . '/packages/web/src/Boot/UbootBootMenu.php';

$fails = [];
$check = function (string $what, bool $ok) use (&$fails) {
    if (!$ok) {
        $fails[] = $what;
    }
};

/**
 * Renders a scenario in a child process.
 *
 * @return array [output without the selector's log lines, the pick() calls,
 *               the "FOG site boot files" log lines]
 */
$render = function (array $scenario, string $classFile) use ($renderer) {
    $log = tempnam(sys_get_temp_dir(), 'sbf');
    $scenario['sbfLog'] = $log;
    // An argv array, so no shell parses the scenario JSON.
    $proc = proc_open(
        [PHP_BINARY, $renderer, json_encode($scenario), $classFile],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    $out = '';
    if (is_resource($proc)) {
        // Both streams, as the old `2>&1`: the log lines arrive on stderr.
        $stdout = (string)stream_get_contents($pipes[1]);
        $stderr = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        $out = $stdout . $stderr;
    }
    $calls = [];
    foreach (file($log, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $calls[] = json_decode($line, true);
    }
    unlink($log);
    $logged = [];
    $keep = [];
    foreach (explode("\n", $out) as $line) {
        if (0 === strpos($line, 'FOG site boot files')) {
            $logged[] = $line;
        } else {
            $keep[] = $line;
        }
    }
    return [implode("\n", $keep), $calls, $logged];
};

$task = [
    'id' => 1,
    'typeID' => 1,
    'tasktype' => ['id' => 1, 'imaging' => true, 'initneeded' => true, 'kernelArgs' => 'type=down'],
    'image' => [
        'id' => 1, 'osID' => 50, 'path' => 'testimage', 'format' => 5,
        'imagetype' => 'mps', 'partitiontype' => 'all',
    ],
];
$NODE = 'http://172.30.0.2/fog/service/ipxe/';
$pick = [4, $NODE];
$deploy = [
    'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
    'remoteaddr' => '172.30.0.9',
    'host' => ['id' => 1, 'name' => 'testhost', 'task' => $task],
];
$lines = function (string $out): array {
    return explode("\n", $out);
};

// --- iPXE: a node picked -------------------------------------------------
[$base, $baseCalls] = $render($deploy, $ipxe);
$check('iPXE baseline: the selector is asked once', 1 === count($baseCalls));
$check('iPXE baseline (no node): no fogkern anywhere', false === strpos($base, 'fogkern'));
$check('iPXE baseline: the relative kernel line is as before', 1 === preg_match('/^kernel bzImage /m', $base));
$check('iPXE baseline: imgfetch init.xz is as before', in_array('imgfetch init.xz', $lines($base), true));

[$out, $calls, $logged] = $render($deploy + ['sbfPick' => $pick], $ipxe);
$L = $lines($out);
$check(
    'iPXE: the selector gets the client address, http, and the bare kernel and init names',
    [['ip' => '172.30.0.9', 'scheme' => 'http', 'files' => ['bzImage', 'init.xz']]] === $calls
);
$check(
    'iPXE: the kernel fetch has the node first and the relative fallback',
    in_array(
        'imgfetch --name fogkern --timeout 10000 ' . $NODE . 'bzImage || imgfetch --name fogkern bzImage',
        $L,
        true
    )
);
$check('iPXE: kernel selects fogkern', 1 === preg_match('/^kernel fogkern /m', $out));
$check('iPXE: no kernel line names the relative file', 0 === preg_match('/^kernel bzImage /m', $out));
$check('iPXE: initrd= keeps the init name', false !== strpos($out, 'initrd=init.xz'));
$check(
    'iPXE: the init fetch has the node first and the relative fallback',
    in_array('imgfetch --timeout 10000 ' . $NODE . 'init.xz || imgfetch init.xz', $L, true)
);
$check('iPXE: the fetch line comes right before the kernel line', (function () use ($L) {
    foreach ($L as $i => $line) {
        if (0 === strpos($line, 'kernel fogkern ')) {
            return 0 === strpos($L[$i - 1] ?? '', 'imgfetch --name fogkern ');
        }
    }
    return false;
})());
$check('iPXE: the order is fetch, kernel, init, boot', (function () use ($L) {
    $at = [];
    foreach ($L as $i => $line) {
        foreach (['imgfetch --name fogkern' => 'f', 'kernel fogkern' => 'k', 'imgfetch --timeout 10000' => 'i', 'boot' => 'b'] as $needle => $tag) {
            if (0 === strpos($line, $needle) && !isset($at[$tag])) {
                $at[$tag] = $i;
            }
        }
    }
    return 4 === count($at) && $at['f'] < $at['k'] && $at['k'] < $at['i'] && $at['i'] < $at['b'];
})());
// A plugin on IPXE_EDIT receives `kernel` as the one `kernel ...` line: the
// site node fetch is a separate line, not part of the plugin's string.
[$hookOut] = $render(
    [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'remoteaddr' => '172.30.0.9',
        'host' => ['id' => 1, 'name' => 'testhost'],
        'sbfPick' => $pick,
        'hooks' => true,
    ],
    $ipxe
);
$events = json_decode($hookOut, true) ?: [];
$kernels = [];
$initrds = [];
foreach ($events as $event) {
    // The first IPXE_EDIT fires before the kernel line is built (null).
    if ('IPXE_EDIT' === ($event['event'] ?? '') && '' !== (string)($event['scalars']['kernel'] ?? '')) {
        $kernels[] = (string)$event['scalars']['kernel'];
        $initrds[] = (string)($event['scalars']['initrd'] ?? '');
    }
}
// The same for `initrd`: the one plain `imgfetch <name>` line it has always
// been, with no node URL, no `||` and no second command.
$check(
    'iPXE hook: the IPXE_EDIT initrd is the one plain `imgfetch init.xz` line',
    [] !== $initrds && 'imgfetch init.xz' === $initrds[0]
);
// With the init untouched, exactly one line fetches it.
$check(
    'iPXE: with no rewrite exactly one line fetches the init',
    1 === count(array_filter($lines($out), function ($l) {
        return false !== strpos($l, 'init.xz') && 0 === strpos($l, 'imgfetch');
    }))
);
$check('iPXE hook: IPXE_EDIT fired and carried a kernel', [] !== $kernels);
$check(
    'iPXE hook: the IPXE_EDIT kernel is one line that starts with `kernel fogkern`',
    [] !== $kernels && 1 === preg_match('/^kernel fogkern [^\n]*$/', $kernels[0])
    && false === strpos($kernels[0], 'imgfetch')
);
$check('iPXE: the master web= stays on the master',false !== strpos($out, 'web=http://10.0.0.1/fog/'));
$check('iPXE: one log line names the node and the client', 1 === count($logged) && false !== strpos($logged[0], 'node 4') && false !== strpos($logged[0], '172.30.0.9'));

// Both menus write the per-boot line through the one helper.
$check(
    'both menus log through SiteBootFiles::logPick and neither words the line itself',
    false !== strpos((string)file_get_contents($ipxe), 'SiteBootFiles::logPick(')
    && false !== strpos((string)file_get_contents($uboot), 'SiteBootFiles::logPick(')
    && false === strpos((string)file_get_contents($ipxe), 'serves %s over')
    && false === strpos((string)file_get_contents($uboot), 'serves %s over')
);

// --- the scheme reaches the selector -------------------------------------
[$out, $calls] = $render($deploy + ['httpproto' => 'https', 'sbfPick' => [4, 'https://172.30.0.2/fog/service/ipxe/']], $ipxe);
$check('iPXE over https: the selector gets https', 1 === count($calls) && 'https' === $calls[0]['scheme']);
$check(
    'iPXE over https: the node URLs are https',
    false !== strpos($out, 'imgfetch --name fogkern --timeout 10000 https://172.30.0.2/fog/service/ipxe/bzImage || imgfetch --name fogkern bzImage')
);

// --- a plugin chose the source (D7) --------------------------------------
foreach ([
    'bzImage' => 'http://172.30.0.3/fog/service/ipxe/bzImage',
    'imagefile' => 'http://172.30.0.3/fog/service/ipxe/init.xz',
    'initrd' => 'http://172.30.0.3/fog/service/ipxe/init.xz',
    'webserver' => '172.30.0.3',
] as $key => $value) {
    [$out, $calls, $logged] = $render(
        $deploy + ['sbfPick' => $pick, 'hookMutations' => ['BOOT_ITEM_NEW_SETTINGS' => [$key => $value]]],
        $ipxe
    );
    $check("iPXE: a plugin that changes $key gets no selector call", [] === $calls);
    $check("iPXE: a plugin that changes $key gets no fogkern", false === strpos($out, 'fogkern') && [] === $logged);
}
// A hook that sets a value to what it already was changes nothing.
[$out, $calls] = $render(
    $deploy + ['sbfPick' => $pick, 'hookMutations' => ['BOOT_ITEM_NEW_SETTINGS' => ['bzImage' => 'bzImage']]],
    $ipxe
);
$check('iPXE: a hook that rewrites the same kernel name changes nothing', 1 === count($calls) && false !== strpos($out, 'fogkern'));

// --- who asks (G1) -------------------------------------------------------
$falseTask = [
    'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
    'remoteaddr' => '172.30.0.9',
    'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
    'falseTasking' => [
        'id' => 1, 'osID' => 50, 'path' => 'testimage', 'format' => 5,
        'imagetype' => 'mps', 'partitiontype' => 'all',
    ],
    'sbfPick' => $pick,
];
foreach ([
    'an unregistered host (falseTasking)' => $falseTask,
    'a registered host with no task (falseTasking)' => $falseTask + ['host' => ['id' => 1, 'name' => 'testhost']],
    'a pending host (falseTasking)' => ['host' => ['id' => 1, 'name' => 'testhost', 'pending' => 1]] + $falseTask,
] as $who => $scenario) {
    [$out, $calls] = $render($scenario, $ipxe);
    $check("iPXE, $who: the selector is asked", 1 === count($calls) && '172.30.0.9' === $calls[0]['ip']);
    $check(
        "iPXE, $who: the kernel and init carry the node lines",
        false !== strpos($out, 'imgfetch --name fogkern --timeout 10000 ' . $NODE . 'bzImage || imgfetch --name fogkern bzImage')
        && 1 === preg_match('/^kernel fogkern /m', $out)
        && false !== strpos($out, 'imgfetch --timeout 10000 ' . $NODE . 'init.xz || imgfetch init.xz')
    );
}
// The menu: an unregistered and a registered host get the node lines on the
// entries that boot FOS (the menu's default branch).
foreach ([
    'an unregistered host' => [],
    'a registered host' => ['host' => ['id' => 1, 'name' => 'testhost']],
] as $who => $extra) {
    [$out, $calls] = $render(
        $extra + ['request' => ['arch' => 'x86_64', 'platform' => 'bios'], 'remoteaddr' => '172.30.0.9', 'sbfPick' => $pick],
        $ipxe
    );
    $check("iPXE menu, $who: the selector is asked", 1 === count($calls));
    $check(
        "iPXE menu, $who: a FOS entry carries the node lines",
        false !== strpos($out, 'imgfetch --name fogkern --timeout 10000 ' . $NODE . 'bzImage || imgfetch --name fogkern bzImage')
        && false !== strpos($out, 'imgfetch --timeout 10000 ' . $NODE . 'init.xz || imgfetch init.xz')
    );
}
// An empty client address still asks, and the real selector answers null.
[$out, $calls] = $render(['remoteaddr' => '', 'sbfPick' => $pick] + $deploy, $ipxe);
$check('iPXE: an empty address reaches the selector as an empty string', 1 === count($calls) && '' === $calls[0]['ip']);

// A host's own kernel and init are asked for by name: the selector offers a
// node only when the master has a proven row for that file.
[$out, $calls] = $render(
    [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'remoteaddr' => '172.30.0.9',
        'sbfPick' => $pick,
        'host' => ['id' => 1, 'name' => 'testhost', 'kernel' => 'custom-bzImage', 'init' => 'custom-init.xz', 'task' => $task],
    ],
    $ipxe
);
$check(
    'iPXE: a host override is asked for by its own names',
    1 === count($calls) && ['custom-bzImage', 'custom-init.xz'] === $calls[0]['files']
);

// A host kernel or init written as a path or a URL is a source the admin
// chose: no selector call, no rewrite.
foreach (['kernel' => 'custom/bzImage', 'init' => 'http://x.example/custom-init.xz'] as $field => $value) {
    [$out, $calls] = $render(
        [
            'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
            'remoteaddr' => '172.30.0.9',
            'sbfPick' => $pick,
            'host' => ['id' => 1, 'name' => 'testhost', $field => $value, 'task' => $task],
        ],
        $ipxe
    );
    $check("iPXE: a host $field of '$value' gets no selector call", [] === $calls && false === strpos($out, 'fogkern'));
}

// --- U-Boot ---------------------------------------------------------------
$ubootDeploy = [
    'remoteaddr' => '172.30.0.9',
    'host' => ['id' => 1, 'name' => 'pi4', 'task' => $task],
];
[$base, $baseCalls] = $render($ubootDeploy, $uboot);
$check('U-Boot baseline: one label and no fogmaster', 1 === substr_count($base, "\nlabel ") && false === strpos($base, 'fogmaster'));
$check('U-Boot baseline: the selector is asked for the ARM pair', 1 === count($baseCalls) && ['arm_Image', 'arm_init.cpio.gz'] === $baseCalls[0]['files']);
[$out, $calls, $logged] = $render($ubootDeploy + ['sbfPick' => $pick], $uboot);
$parts = explode("\nlabel fogmaster\n", $out);
$check('U-Boot: label fog then label fogmaster', 2 === count($parts) && false !== strpos($parts[0], "\nlabel fog\n"));
$check(
    'U-Boot: label fog has the node URLs',
    2 === count($parts)
    && false !== strpos($parts[0], '    kernel ' . $NODE . "arm_Image\n")
    && false !== strpos($parts[0], '    initrd ' . $NODE . "arm_init.cpio.gz\n")
);
$check(
    'U-Boot: label fogmaster has this server',
    2 === count($parts)
    && false !== strpos($parts[1], '    kernel http://10.0.0.1/fog/service/ipxe/arm_Image' . "\n")
    && false !== strpos($parts[1], '    initrd http://10.0.0.1/fog/service/ipxe/arm_init.cpio.gz' . "\n")
);
$check('U-Boot: default is still fog', false !== strpos($out, "\ndefault fog\n"));
$append = function (string $text): array {
    preg_match_all('/^    append (.*)$/m', $text, $m);
    return $m[1];
};
$check(
    'U-Boot: both labels carry the same append line',
    2 === count($append($out)) && $append($out)[0] === $append($out)[1] && $append($base)[0] === $append($out)[0]
);
$check('U-Boot: one log line', 1 === count($logged));
[$out, $calls] = $render($ubootDeploy + ['httpproto' => 'https', 'sbfPick' => $pick], $uboot);
$check('U-Boot over https: the selector gets https', 1 === count($calls) && 'https' === $calls[0]['scheme']);

// The offline TFTP render has no client: no selector call, no change.
[$tftpBase] = $render($ubootDeploy + ['tftp' => true], $uboot);
[$out, $calls, $logged] = $render($ubootDeploy + ['tftp' => true, 'sbfPick' => $pick], $uboot);
$check('U-Boot TFTP: no selector call', [] === $calls && [] === $logged);
$check('U-Boot TFTP: the output is unchanged by a node answer', $out === $tftpBase);
$check('U-Boot TFTP: no fogmaster label', false === strpos($out, 'fogmaster'));

// A host with nothing to boot gets no second label, whatever the answer.
[$out] = $render(['remoteaddr' => '172.30.0.9', 'host' => ['id' => 1, 'name' => 'pi4'], 'sbfPick' => $pick], $uboot);
$check('U-Boot: a host with no task boots from disk with one label', false !== strpos($out, 'localboot 0') && false === strpos($out, 'fogmaster'));

if ($fails) {
    foreach ($fails as $f) {
        fwrite(STDERR, "FAIL: $f\n");
    }
    exit(1);
}
echo "bootmenu-site-boot-files: all checks passed\n";
