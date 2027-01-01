<?php
/**
 * The version page shows the update command of each channel, the installed FOS
 * files beside the FOS Release and Latest builds, with the backups of a file in
 * its row (#4227), and the backup boot files of a storage node in a section of
 * their own (#3668).
 *
 *  - UpdateInformation::updateCommand() for each channel;
 *  - FOGPage::backupBootFiles(): a copy that a setting or a host names is
 *    active, and a failed read sets nothing apart;
 *  - the real "Installed FOS boot files" box, from files on disk;
 *  - the real status/kernelvers.php in a child, as JSON and as HTML;
 *  - the FOG Configuration menu name, with the old address;
 *  - a file with no row and with an old row: the page reads and stores the
 *    release tag, the answer to a paired server stores nothing (#3729);
 *  - tests/lib/version-page-updates.js loads the markup into jsdom with the
 *    real page script, fog.common.js and DataTables: the Copy button with no
 *    navigator.clipboard, the FOS table and the storage node table. It skips when node or jsdom is
 *    missing, and fails then when CI is set.
 *
 * DB-free. Usage: php tests/version-page-updates.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

$vpuCase = json_decode((string)getenv('FOG_VPU_CASE'), true);
FogTestHarness::boot('version-page-updates');
foreach ([
    'FOG_VERSION' => '1.9.0-beta.5', 'FOG_CHANNEL' => 'Beta', 'FOG_COMMIT' => '', 'FOG_COMMIT_TIME' => '',
] as $name => $value) {
    define($name, $value);
}
$db = FogTestHarness::fakeDb();

$dir = $vpuCase ? $vpuCase['dir'] : dirname(FOG_CACHE_DIR) . '/ipxe';
// What the boot file inventory holds for each file: role, version, tag.
$files = [
    // Its file is not there.
    'arm_Image.prev' => ['kernel', '6.12.35 (fos@buildroot) #1 SMP', '1.7.0'],
    'bzImage' => ['kernel', '6.18.60 (fos@buildroot) #1 SMP', '20261201-000000'],
    'bzImage.1.8.0' => ['kernel', '6.6.40 (fos@buildroot) #1 SMP', '1.8.0'],
    'bzImage.20260806-111046' => ['kernel', '6.6.30 (fos@buildroot) #1 SMP', '20260806-111046'],
    'bzImage.prev' => ['kernel', '6.1.20 (fos@buildroot) #1 SMP', ''],
    'bzImage32' => ['kernel', '6.18.60', '1.8.1'],
    'bzImage32.1.8.0' => ['kernel', '6.6.40', '1.8.0'],
    'bzImage_<b>&lt;' => ['kernel', '6.6.9', ''],
    'bzImage_Custom' => ['kernel', '6.1.99-custom', ''],
    'init.xz' => ['init', '', ''],
    'init_32.xz' => ['init', '2026.02.3', '1.8.1'],
    'init_32.xz.1.8.0' => ['init', '2026.02.3', '1.8.0'],
    'init.xz.prev' => ['init', '', ''],
];
$GLOBALS['vpu_hosts_fail'] = false;
// null: a fresh row for each file. 'none': no row. 'old': the file is newer.
$GLOBALS['vpu_rows'] = null;
$GLOBALS['vpu_writes'] = [];
$db->responder = function ($sql, $params) use ($dir, $files) {
    if (1 === preg_match('/^\s*(INSERT|UPDATE)\b.*`bootFile`/is', $sql)) {
        $GLOBALS['vpu_writes'][] = $params;
        return null;
    }
    if (false !== stripos($sql, 'FROM `globalSettings`')) {
        $rows = [];
        foreach ([
            'FOG_TFTP_PXE_KERNEL_DIR' => $dir . '/',
            'FOG_TFTP_PXE_KERNEL' => 'bzImage',
        ] as $key => $value) {
            $rows[] = ['settingKey' => $key, 'settingValue' => $value];
        }
        return $rows;
    }
    if (false !== strpos($sql, 'SELECT DISTINCT `hostKernel`')) {
        if ($GLOBALS['vpu_hosts_fail']) {
            throw new \RuntimeException('the hosts read failed');
        }
        return [['n' => 'bzImage32.1.8.0']];
    }
    if (false !== strpos($sql, 'SELECT DISTINCT `hostInit`')) {
        return [['n' => 'init_32.xz.1.8.0']];
    }
    if (false !== stripos($sql, 'FROM `bootFile`')) {
        if ('none' === $GLOBALS['vpu_rows']) {
            return [];
        }
        $age = 'old' === $GLOBALS['vpu_rows'] ? 3600 : 0;
        $rows = [];
        foreach ($files as $name => list($role, $version, $tag)) {
            $path = $dir . '/' . $name;
            $rows[] = [
                'bfID' => count($rows) + 1, 'bfName' => $name, 'bfSize' => filesize($path),
                'bfMtime' => gmdate('Y-m-d H:i:s', filemtime($path) - $age), 'bfChecksum' => 'x', 'bfRole' => $role,
                'bfKernelVersion' => $version, 'bfReleaseTag' => $tag,
                'bfInspected' => gmdate('Y-m-d H:i:s'), 'bfPinned' => 0,
            ];
        }
        // A load by id wants one flat row, a listing wants a list of rows.
        return preg_match('/WHERE `bfID`=:id\b/', $sql) ? $rows[(int)reset($params) - 1] : $rows;
    }
    return null;
};

// ---------------------------------------------------------------- child mode

if ($vpuCase) {
    error_reporting(E_ERROR | E_PARSE);
    if ($vpuCase['html']) {
        $_POST['ko'] = 1;
    }
    $source = (string)file_get_contents(dirname(__DIR__) . '/packages/web/status/kernelvers.php');
    $source = str_replace("require '../commons/base.inc.php';", '', $source, $count);
    // The endpoint exits. The parent reads the body.
    FogTestHarness::markVerdict();
    echo 1 === $count ? 'BODY' : 'NO SUCH REQUIRE';
    eval('?>' . $source);
    exit;
}

// --------------------------------------------------------------- parent mode

$t = new FogChecks();

foreach ([
    'Stable' => './updatefog.sh --channel stable --fos-channel release -y',
    'Patches' => './updatefog.sh --channel patches --fos-channel latest -y',
    'Release Candidate' => './updatefog.sh --channel rc --fos-channel latest -y',
    'Beta' => './updatefog.sh --channel beta --fos-channel latest -y',
] as $channel => $command) {
    $t->check(
        "the update command of $channel",
        $command === \FOG\Util\UpdateInformation::updateCommand($channel)
    );
}

mkdir($dir, 0755, true);
// The header magic of a kernel: MZ, PE, HdrS and a current boot protocol.
$kernel = str_repeat("\x00", 4096);
foreach ([
    0 => 'MZ', 0x3c => pack('V', 0x40), 0x40 => "PE\x00\x00", 0x202 => 'HdrS', 0x206 => pack('v', 0x020f),
] as $offset => $bytes) {
    $kernel = substr_replace($kernel, $bytes, $offset, strlen($bytes));
}
foreach ($files as $name => $file) {
    file_put_contents("$dir/$name", 'kernel' === $file[0] ? $kernel : "\xfd7zXZ\x00" . str_repeat('z', 512));
    // Two of the three backups of bzImage have one time.
    touch("$dir/$name", 'bzImage.prev' === $name ? 1785000000 : 1784000000);
}

$page = \FOG\Base\FOGPage::class;
$backups = ['arm_Image.prev', 'bzImage.1.8.0', 'bzImage.20260806-111046', 'bzImage.prev', 'init.xz.prev'];
$t->check(
    'the backup copies are the ones that no setting and no host names',
    $backups === $page::backupBootFiles(array_keys($files))
);
$GLOBALS['vpu_hosts_fail'] = true;
$t->check(
    'a failed read of the files in use sets nothing apart',
    [] === $page::backupBootFiles(array_keys($files))
);
$GLOBALS['vpu_hosts_fail'] = false;

// ------------------------------------------------------------- the FOS table
$config = (new \ReflectionClass(\FOG\Pages\FOGConfigurationPage::class))->newInstanceWithoutConstructor();
$render = static function ($name) use ($config) {
    $method = new \ReflectionMethod($config, $name);
    $method->setAccessible(true);
    return (string)$method->invoke($config);
};
$fos = $render('_installedFosTable');
$split = static function ($html) {
    $parts = explode('<details><summary>Backup boot files</summary>', $html);
    return [$parts[0], $parts[1] ?? ''];
};
$has = static function ($html, $name) {
    return 1 === preg_match('#<t[hd][^>]*>' . preg_quote(htmlspecialchars($name, ENT_QUOTES, 'UTF-8', false), '#') . '</t[hd]>#', $html);
};
$inRightSection = static function ($html) use ($split, $has, $files, $backups) {
    list($active, $old) = $split($html);
    foreach (array_keys($files) as $name) {
        $isBackup = in_array($name, $backups, true);
        if ($has($active, $name) === $isBackup || $has($old, $name) !== $isBackup) {
            return false;
        }
    }
    return true;
};
// The rows of the table, by file.
$fosRows = static function ($html) {
    preg_match('/ data-rows="([^"]*)"/', $html, $json);
    return array_column((array)json_decode(html_entity_decode($json[1] ?? '', ENT_QUOTES, 'UTF-8'), true), null, 'name');
};
$rows = $fosRows($fos);
$t->check(
    'the FOS table has a row for each active file, then for the backup whose file is missing: ' . json_encode($rows),
    array_merge(array_values(array_diff(array_keys($files), $backups)), ['arm_Image.prev']) === array_keys($rows)
);
$t->check(
    'only the backup whose file is missing is marked as a backup, with its full version',
    ['arm_Image.prev'] === array_keys(array_filter(array_column($rows, 'backup', 'name')))
    && $files['arm_Image.prev'] === [$rows['arm_Image.prev']['role'], $rows['arm_Image.prev']['version'], $rows['arm_Image.prev']['tag']]
);
$t->check(
    'the version of an active file is its first word',
    '6.18.60' === ($rows['bzImage']['version'] ?? null)
);
$t->check(
    'the backups of a file are in its row, the newest first and then by name',
    array_map(static function ($name) use ($files) {
        return ['name' => $name, 'version' => $files[$name][1], 'tag' => $files[$name][2]];
    }, ['bzImage.prev', 'bzImage.1.8.0', 'bzImage.20260806-111046']) === ($rows['bzImage']['backups'] ?? null)
    && ['init.xz.prev'] === array_column($rows['init.xz']['backups'] ?? [], 'name')
);
$t->check(
    'a copy that a host uses is a row, and not a backup of its file',
    false === ($rows['bzImage32.1.8.0']['backup'] ?? null) && [] === ($rows['bzImage32']['backups'] ?? null)
);
$help = '<p class="form-text">A backup is the file from before an update. To go back to it, open '
    . '<a href="?node=kernels&amp;sub=kernel">Kernels &amp; Inits</a>, tab Local files.</p>';
$t->check(
    'the box has no closed section, and one line of help',
    false === strpos($fos, '<details') && 1 === substr_count($fos, $help)
);
$GLOBALS['vpu_hosts_fail'] = true;
$unread = $render('_installedFosTable');
$unreadRows = $fosRows($unread);
$t->check(
    'a failed read of the files in use gives each copy a row of its own, and no help',
    count($files) === count($unreadRows) && [] === array_diff_key($files, $unreadRows)
    && [] === array_filter(array_column($unreadRows, 'backup'))
    && [] === array_filter(array_column($unreadRows, 'backups'))
    && false === strpos($unread, 'A backup is')
);
$GLOBALS['vpu_hosts_fail'] = false;

// ------------------------------------------------------ status/kernelvers.php
$child = static function ($html) use ($dir) {
    $env = 'FOG_VPU_CASE=' . escapeshellarg((string)json_encode(['dir' => $dir, 'html' => $html]));
    $out = (string)shell_exec(
        $env . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' 2>/dev/null'
    );
    return explode('BODY', $out, 2)[1] ?? '';
};
$node = (array)json_decode($child(false), true);
$flags = array_column($node['rows'] ?? [], 'backup', 'name');
$marked = array_keys(array_filter($flags));
sort($marked);
$t->check(
    'the storage node marks its backup copies: ' . json_encode($flags),
    count($files) === count($flags) && $backups === $marked
);
$t->check('the storage node tab has each file in the right section', $inRightSection($child(true)));

// --------------------------------------------------------------- the menu name
$menu = new \ReflectionMethod($page, '_buildSubMenuItems');
$menu->setAccessible(true);
$t->check(
    'the entry of the old address is "Versions & Updates"',
    'Versions & Updates' === ($menu->invoke(null, 'about', true)['home'] ?? null)
);
$hook = new \ArrayObject(['node' => 'about', 'menu' => []]);
(new \FOG\Hooks\SubMenuData())->subMenu($hook);
$t->check(
    'the hook copy of the menu has the same name',
    false !== strpos((string)json_encode($hook), '"home":"Versions & Updates"')
);

// ------------------------------------------- a file with no row, or an old one
// An `attr` that answers on any filesystem, first in PATH.
$bin = dirname(FOG_CACHE_DIR) . '/bin';
mkdir($bin, 0755, true);
file_put_contents("$bin/attr", "#!/bin/sh\necho 20261224-000000\n");
chmod("$bin/attr", 0755);
$path = (string)getenv('PATH');
putenv("PATH=$bin:$path");
$stored = static function () {
    foreach ($GLOBALS['vpu_writes'] as $params) {
        if (in_array('20261224-000000', (array)$params, true)) {
            return true;
        }
    }
    return false;
};
foreach (['none' => 'no row', 'old' => 'an old row'] as $mode => $label) {
    $GLOBALS['vpu_rows'] = $mode;

    $GLOBALS['vpu_writes'] = [];
    FogTestHarness::setStatic($page, '_bootFileRows', null);
    $peer = \FOG\Util\UpdateInformation::localVersions($dir);
    $t->check(
        "a paired server with $label: no tag is read and nothing is stored",
        count($files) === count($peer['files'])
        && [''] === array_values(array_unique(array_column($peer['files'], 'release')))
        && [] === $GLOBALS['vpu_writes']
    );

    FogTestHarness::setStatic($page, '_bootFileRows', null);
    $first = $fosRows($render('_installedFosTable'));
    $t->check("the first view with $label shows the release tag", '20261224-000000' === ($first['bzImage']['tag'] ?? null));
    $t->check("the first view with $label stores the release tag", $stored());
}
putenv("PATH=$path");
$GLOBALS['vpu_rows'] = null;
FogTestHarness::setStatic($page, '_bootFileRows', null);

// --------------------------------------------------------------- the page half
$nodeBin = trim((string)shell_exec('command -v node 2>/dev/null'));
if ('' === $nodeBin) {
    if (getenv('CI')) {
        $t->check('node is installed', false);
    } else {
        echo "SKIP: node is not installed; the page half did not run\n";
    }
    $t->finish();
}
$rows = [];
$published = [
    'Stable' => '1.8.1.30', 'Patches' => '1.8.1.85', 'Release Candidate' => '1.9.0-RC-2', 'Beta' => '1.9.0-beta.7',
];
foreach ($published as $channel => $version) {
    $rows[] = [
        'channel' => $channel, 'version' => $version,
        'key' => \FOG\Util\UpdateInformation::comparisonKey($version, $channel), 'commit' => '', 'status' => '',
        'command' => \FOG\Util\UpdateInformation::updateCommand($channel),
    ];
}
// The catalog as the real parser writes it.
$catalog = static function ($tag, $kernelVersion, $buildroot, $created) {
    $assets = [];
    foreach (['bzImage', 'bzImage32', 'init.xz', 'init_32.xz'] as $name) {
        $assets[] = (object)[
            'name' => $name, 'created_at' => $created,
            'browser_download_url' => "https://github.com/FOGProject/fos/releases/download/$tag/$name",
        ];
    }
    $release = (object)[
        'name' => 'FOS', 'tag_name' => $tag, 'assets' => $assets,
        'body' => "Linux kernel $kernelVersion\nBuildroot $buildroot\n",
    ];
    return [
        'status' => 'ready',
        'tag' => $tag,
        'data' => \FOG\Router\RouteSystem::kernelOrInitJson([$release], 'kernel', true),
        'companions' => \FOG\Router\RouteSystem::kernelOrInitJson([$release], 'initrd', true),
    ];
};
// Remote servers, by the updates that the page must name for each (#4491).
$peers = [];
foreach ([
    ['1.9.0-RC-1', 'Release Candidate', '1.9.0-RC-2'],
    ['1.9.0-RC-2', 'Release Candidate', 'None newer'],
    ['1.7.0-RC-1', 'Release Candidate', '1.8.1.301.8.1.851.9.0-RC-2'],
    ['1.8.1.2', 'Stable', '1.8.1.301.8.1.85'],
    ['1.8.1.85', 'Patches', 'None newer'],
    ['1.9.0-beta.5', 'Beta', '1.9.0-beta.7'],
] as [$version, $channel, $shown]) {
    $peers[] = ['shown' => $shown, 'versions' => \FOG\Util\UpdateInformation::peerVersions((string)json_encode(
        ['version' => $version, 'channel' => $channel, 'hasBuild' => true]
    ))];
}
$file = (string)tempnam(sys_get_temp_dir(), 'versionpage');
file_put_contents($file, json_encode([
    'html' => $render('_localVersionPanel') . $fos
        . '<div class="kernvers" urlcall="http://localhost/fog/status/kernelvers.php"></div>'
        . '<textarea id="fog-update-log">the log</textarea><span id="fog-update-log-copy-status"></span>'
        . '<button id="fog-update-log-copy" data-copied="Copied." data-copy-failed="Failed."></button>',
    'updates' => ['rows' => $rows],
    'peers' => $peers,
    'node' => $node,
    'backups' => $backups,
    'files' => array_keys($files),
    'release' => $catalog('1.8.1', '6.18.60', '2026.02.3', '2026-12-11T06:00:00Z'),
    'latest' => $catalog('20261219-124953', '6.18.65', '2026.02.3', '2026-12-19T12:50:00Z'),
]));
passthru(
    escapeshellarg($nodeBin) . ' ' . escapeshellarg(__DIR__ . '/lib/version-page-updates.js')
    . ' ' . escapeshellarg($file) . ' ' . escapeshellarg(dirname(__DIR__)),
    $status
);
unlink($file);
$t->check('the page half passed in jsdom (see its FAIL lines)', 0 === $status);
$t->finish();
