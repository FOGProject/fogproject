<?php
/**
 * FOGWebhookSender is installed, enabled and non-root on every init system.
 *
 * ADR 0051 section 6. The sender is a daemon of its own, like
 * FOGRetentionRunner (tests/retention-runner-daemon.test.php, whose shape this
 * mirrors). FOG installs services from FOUR trees -- systemd, and OpenRC/sysv
 * variants for Alpine, Red Hat and Debian -- chosen by $systemctl and
 * $linuxReleaseName_lower in lib/common/config.sh. A unit added to three of
 * the four produces an install that reports every step OK and never sends a
 * webhook on the fourth: events and deliveries queue with no error.
 *
 * What is pinned:
 *
 *   A  a unit/init script exists in all four trees, and is executable in the
 *      three where the installer copies a script rather than a unit file
 *   B  $serviceList carries it, so enableInitScript() enrolls it
 *   C  it runs as the web user, via the FOGWEBUSER placeholder the installer
 *      rewrites. A missing placeholder means the daemon runs as root
 *   D  Alpine's copy names FOGPHPBIN and uses supervise-daemon, per #863
 *   E  the ExecStart/DAEMON/command_args path names the right daemon file
 *   F  the service wrapper and service class exist and agree on the class
 *   G  the log directory is created and chowned by the installer, is in
 *      FOGLogPaths::FOG_SUBDIRS and is in the hardened-umask repair list
 *   H  the installer makes the webhook key file the daemon and the web tier
 *      read (_ensureWebhookKey), and never overwrites it
 *
 * Textual and filesystem checks only: these live in functions that rewrite
 * /etc and enroll system services, so running them would mean writing to the
 * developer's own box.
 *
 * Usage: php tests/webhook-sender-daemon.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__);
$failures = [];
$checks = 0;

function check($label, $cond, array &$failures, &$checks)
{
    $checks++;
    if (!$cond) {
        $failures[] = $label;
    }
}

function readOrEmpty($path)
{
    return is_readable($path) ? (string) file_get_contents($path) : '';
}

$name = 'FOGWebhookSender';
$daemonPath = '/opt/fog/service/' . $name . '/' . $name;

/*
 * A. Present in all four trees. The third element is the DIRECTIVE that has
 *    to carry the placeholder, not merely the word: every file also names
 *    FOGWEBUSER in a comment, so searching for the bare word passes on a unit
 *    whose User= has been changed to root.
 */
$trees = [
    'systemd' => [
        $root . '/packages/systemd/' . $name . '.service',
        false,
        ['User=FOGWEBUSER', 'Group=FOGWEBUSER'],
    ],
    'alpine' => [
        $root . '/packages/init.d/alpine/' . $name,
        true,
        ['command_user="FOGWEBUSER"'],
    ],
    'redhat' => [
        $root . '/packages/init.d/redhat/' . $name,
        true,
        ['RUNASUSER=FOGWEBUSER'],
    ],
    'ubuntu' => [
        $root . '/packages/init.d/ubuntu/' . $name,
        true,
        ['RUNASUSER=FOGWEBUSER'],
    ],
];
$sources = [];
foreach ($trees as $tree => $spec) {
    list($path, $mustExec, $userDirectives) = $spec;
    $there = is_file($path);
    check("the $tree tree ships $name", $there, $failures, $checks);
    if (!$there) {
        continue;
    }
    $sources[$tree] = readOrEmpty($path);
    if ($mustExec) {
        check(
            "the $tree copy is executable",
            is_executable($path),
            $failures,
            $checks
        );
    }
    foreach ($userDirectives as $directive) {
        check(
            "the $tree copy carries $directive, so it is not root",
            false !== strpos($sources[$tree], $directive),
            $failures,
            $checks
        );
    }
    check(
        "the $tree copy points at $daemonPath",
        false !== strpos($sources[$tree], $daemonPath),
        $failures,
        $checks
    );
}

/*
 * D. Alpine's two #863 properties: no unversioned "php", and no supervision
 *    unless asked for.
 */
if (isset($sources['alpine'])) {
    check(
        'the Alpine copy names FOGPHPBIN rather than a bare php',
        false !== strpos($sources['alpine'], 'FOGPHPBIN'),
        $failures,
        $checks
    );
    check(
        'the Alpine copy uses supervise-daemon',
        false !== strpos($sources['alpine'], 'supervisor=supervise-daemon'),
        $failures,
        $checks
    );
}

/*
 * B. Enrolled, not merely copied. A unit in the tree and absent from
 *    $serviceList installs, never starts, and never comes back after a
 *    reboot -- and the install still reports OK.
 */
$config = readOrEmpty($root . '/lib/common/config.sh');
check(
    'config.sh names the unit in the systemd branch',
    false !== strpos($config, 'initdWSfullname="' . $name . '.service"'),
    $failures,
    $checks
);
check(
    'config.sh names the script in the sysv/OpenRC branch',
    false !== strpos($config, 'initdWSfullname="' . $name . '"'),
    $failures,
    $checks
);
if (preg_match('#^serviceList=.*$#m', $config, $m)) {
    check(
        '$serviceList carries the webhook sender',
        false !== strpos($m[0], '$initdWSfullname'),
        $failures,
        $checks
    );
} else {
    check('$serviceList is assigned in config.sh', false, $failures, $checks);
}

/*
 * G. The log directory, created and chowned by the installer (the daemon is
 *    the web user and cannot create it as root), listed in FOGLogPaths so the
 *    log viewer can enumerate it, and in the hardened-umask repair list. The
 *    word boundary stops a typo'd path from matching as a prefix.
 */
$functions = readOrEmpty($root . '/lib/common/functions.sh');
check(
    'the installer creates $servicelogs/webhooksender',
    1 === preg_match(
        '#mkdir -p \$servicelogs/webhooksender(?![A-Za-z0-9_])#',
        $functions
    ),
    $failures,
    $checks
);
check(
    'and chowns it to the web user',
    1 === preg_match(
        '#chown \$\{apacheuser\}:\$\{apacheuser\} '
        . '\$servicelogs/webhooksender(?![A-Za-z0-9_])#',
        $functions
    ),
    $failures,
    $checks
);
check(
    'the hardened-umask repair list carries webhooksender',
    1 === preg_match(
        '#"\$\{servicelogs\}"/\{[^}]*\bwebhooksender\b[^}]*\}#',
        $functions
    ),
    $failures,
    $checks
);
$logPaths = readOrEmpty($root . '/packages/web/src/Util/FOGLogPaths.php');
check(
    "FOGLogPaths::FOG_SUBDIRS carries 'webhooksender'",
    1 === preg_match(
        '#const FOG_SUBDIRS = \[[^\]]*\'webhooksender\'#s',
        $logPaths
    ),
    $failures,
    $checks
);
$viewer = readOrEmpty($root . '/packages/web/src/Pages/LogViewerManagement.php');
check(
    'the log viewer lists the webhook sender log',
    false !== strpos($viewer, "'WEBHOOKSENDERLOGFILENAME'")
    && false !== strpos($viewer, "_('Webhook Sender')"),
    $failures,
    $checks
);

/*
 * H. The key file. A function that never overwrites (replacing the key makes
 *    every stored endpoint secret unusable), called from the PKI step, and
 *    named in the paths file comment because PHP reads FOG_PKI_DIR for it.
 */
check(
    '_ensureWebhookKey is defined and writes secrets/webhook.key',
    1 === preg_match(
        '#_ensureWebhookKey\(\) \{\s*_ensureSecretKey webhook\.key #',
        $functions
    ) && 1 === preg_match(
        '#_ensureSecretKey\(\) \{.*?key="\$\{dir\}/\$1".*?\n\}#s',
        $functions
    ),
    $failures,
    $checks
);
check(
    '_ensureSecretKey never overwrites an existing key',
    1 === preg_match(
        '#_ensureSecretKey\(\) \{.*?if \[\[ ! -e \$key \]\]; then.*?'
        . 'openssl rand -hex 32.*?\n\}#s',
        $functions
    ),
    $failures,
    $checks
);
check(
    '_ensureSecretKey makes the key 0640 root:web user',
    1 === preg_match(
        '#_ensureSecretKey\(\) \{.*?chown root:\$\{apacheuser\} "\$key".*?'
        . 'chmod 0640 "\$key".*?\n\}#s',
        $functions
    ),
    $failures,
    $checks
);
check(
    'the installer calls _ensureWebhookKey beside _ensureBootPinKey',
    1 === preg_match(
        '~^\s*_ensureBootPinKey\n(?:\s*#[^\n]*\n)*\s*_ensureWebhookKey\n~m',
        $functions
    ),
    $failures,
    $checks
);

/*
 * F. The wrapper, the class, and the settings the two share. The wrapper
 *    resolves its class by NAME, so a rename on either side is a runtime
 *    "Class not found" inside a daemon rather than anything a linter catches.
 */
$wrapperPath = $root . '/packages/service/' . $name . '/' . $name;
$wrapper = readOrEmpty($wrapperPath);
check("packages/service/$name/$name exists", '' !== $wrapper, $failures, $checks);
check('the wrapper is executable', is_executable($wrapperPath), $failures, $checks);
check(
    'the wrapper instantiates WebhookSender',
    false !== strpos($wrapper, "getClass('WebhookSender')"),
    $failures,
    $checks
);
check(
    'and registers itself with service_persist under its own name',
    false !== strpos($wrapper, "service_persist('" . $name . "')"),
    $failures,
    $checks
);
$class = readOrEmpty($root . '/packages/web/src/Service/WebhookSender.php');
check(
    'the service class exists and extends FOGService',
    false !== strpos($class, 'class WebhookSender extends FOGService'),
    $failures,
    $checks
);
check(
    'and declares itself in the FOG\\Service namespace, with no global alias',
    false !== strpos($class, 'namespace FOG\\Service;')
    && false === strpos($class, 'class_alias('),
    $failures,
    $checks
);

/*
 * The settings. A key the class reads and no schema step inserts resolves to
 * '' -- so the log filename silently falls back, and the sleep time silently
 * becomes the default, with nothing logged.
 */
$schema = readOrEmpty($root . '/packages/web/commons/schema.php');
foreach ([
    'WEBHOOKSENDERGLOBALENABLED',
    'WEBHOOKSENDERSLEEPTIME',
    'WEBHOOKSENDERLOGFILENAME',
    'WEBHOOKSENDERDEVICEOUTPUT',
    'FOG_WEBHOOK_RETENTION_DAYS',
    'FOG_WEBHOOK_ALLOW_SELF',
    'FOG_WEBHOOK_ALLOW_PRIVATE',
] as $key) {
    check(
        "schema.php inserts $key",
        false !== strpos($schema, "'" . $key . "'"),
        $failures,
        $checks
    );
}
foreach ([
    'WEBHOOKSENDERSLEEPTIME',
    'WEBHOOKSENDERLOGFILENAME',
    'WEBHOOKSENDERDEVICEOUTPUT',
] as $key) {
    check(
        "and the sender reads $key",
        false !== strpos($class, "'" . $key . "'"),
        $failures,
        $checks
    );
}

/*
 * The first retry is 30 seconds (ADR 0051 Decision 2), so the loop must come
 * round faster than that or the schedule is rounded up. The default and the
 * schema value are both pinned under 30.
 */
check(
    'the sender takes its cycle from WEBHOOKSENDERSLEEPTIME',
    false !== strpos(
        $class,
        "public static \$sleeptime = 'WEBHOOKSENDERSLEEPTIME';"
    ),
    $failures,
    $checks
);
check(
    'the sleep default is under the 30 second first retry',
    1 === preg_match('#\$sleepdefault = (\d+);#', $class, $m)
    && (int) $m[1] > 0 && (int) $m[1] < 30,
    $failures,
    $checks
);
check(
    'and schema.php seeds a sleep under 30 seconds',
    1 === preg_match(
        "#'WEBHOOKSENDERSLEEPTIME'.{0,400}?'(\\d+)','FOG Linux Service Sleep Times'#s",
        preg_replace('#"\s*\.\s*"#', '', $schema),
        $m
    ) && (int) $m[1] > 0 && (int) $m[1] < 30,
    $failures,
    $checks
);

/*
 * The mode bit, as GIT records it. core.fileMode is false in this repo, so a
 * chmod +x made locally is invisible to git. Untracked files are skipped: the
 * files are checked on disk above, and this half can only be asserted once
 * they are staged.
 */
$mustBeExec = [
    'packages/service/' . $name . '/' . $name,
    'packages/init.d/alpine/' . $name,
    'packages/init.d/redhat/' . $name,
    'packages/init.d/ubuntu/' . $name,
];
$index = [];
$out = [];
$rc = 0;
exec(
    'git -C ' . escapeshellarg($root) . ' ls-files -s '
    . implode(' ', array_map('escapeshellarg', $mustBeExec)) . ' 2>/dev/null',
    $out,
    $rc
);
foreach ($out as $line) {
    if (preg_match('#^(\d{6})\s+\S+\s+\d+\s+(.+)$#', $line, $m)) {
        $index[$m[2]] = $m[1];
    }
}
foreach ($mustBeExec as $rel) {
    if (!isset($index[$rel])) {
        continue;
    }
    check(
        "$rel is committed executable (100755), not 100644",
        '100755' === $index[$rel],
        $failures,
        $checks
    );
}

if (count($failures)) {
    fwrite(STDERR, 'FAIL (' . count($failures) . " of $checks):\n");
    foreach ($failures as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}

fwrite(STDOUT, "ok  $checks checks passed\n");
exit(0);
