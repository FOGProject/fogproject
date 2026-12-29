<?php
/**
 * FOG_WEB_DIR names the web folder apart from BASEPATH, the folder the code
 * runs from (#3925). No database.
 *
 * The real installer block writes fogpaths.php, and a child process boots the
 * real commons/init.php from another folder, as a root service with its own
 * copy of the code would (#3819). In the first child that folder is owned by
 * root, and the web folder by the web server:
 *
 *   - FOG_WEB_DIR is the web folder of the installer, not BASEPATH;
 *   - NodeCredsCache gives its file the owner and group of the web folder, and
 *     keeps the modes 0640 and 0750;
 *   - StorageNode refuses a snapin path in the web folder, and in the folder
 *     of the code;
 *   - the boot files, the published CA and the Secure Boot certificate are the
 *     ones in the web folder;
 *   - Plugin::syncAssetLinks() links the assets of an external plugin there.
 *
 * The second child has a fogpaths.php of an older installer, with no
 * FOG_WEB_DIR: BASEPATH is the web folder, for each of the above.
 *
 * Last, no statement in packages/web or packages/service builds the path of a
 * published folder from BASEPATH.
 *
 * Usage: php tests/web-folder-constant.test.php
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

namespace FOG\Service {
    // The accounts of the machine, for NodeCredsCache in the child: this
    // process is root, and WFC_OWNERS gives the owner of a folder. The calls
    // that change an owner are recorded, so the test does not need root.
    function posix_geteuid()
    {
        return 0;
    }
    function stat($path)
    {
        $owners = json_decode((string)getenv('WFC_OWNERS'), true);
        $id = $owners[rtrim((string)$path, '/')] ?? null;
        return null === $id ? \stat($path) : ['uid' => $id, 'gid' => $id];
    }
    function chown($path, $user)
    {
        $GLOBALS['wfcOwned'][] = (is_dir($path) ? 'folder' : 'file') . ' uid ' . $user;
        return true;
    }
    function chgrp($path, $group)
    {
        $GLOBALS['wfcOwned'][] = (is_dir($path) ? 'folder' : 'file') . ' gid ' . $group;
        return true;
    }
}

namespace {
    use FOG\Boot\SecureBootState;
    use FOG\Items\Plugin;
    use FOG\Items\StorageNode;
    use FOG\Service\BootFileMirror;
    use FOG\Service\BootFileProbe;
    use FOG\Service\NodeCredsCache;

    if ('child' === ($argv[1] ?? '')) {
        // The log reads it. System defines it, and nothing here loads System.
        define('FOG_SCHEMA', 0);
        require (string)$argv[2];
        $initiator = new \Initiator();
        $refused = [];
        foreach (array_slice($argv, 3) as $path) {
            try {
                (new StorageNode())->set('snapinpath', $path)->assertAssignable();
                $refused[$path] = 0;
            } catch (\Exception $e) {
                $refused[$path] = (int)$e->getCode();
            }
        }
        $seam = static function (string $class, string $name): string {
            $io = new \ReflectionMethod($class, '_io');
            // Needed below PHP 8.1, deprecated in PHP 8.5.
            if (PHP_VERSION_ID < 80100) {
                $io->setAccessible(true);
            }
            return (string)$io->invoke(null)[$name]();
        };
        $wrote = NodeCredsCache::write(['nodes' => [], 'targets' => []], 1000);
        $file = NodeCredsCache::file();
        Plugin::syncAssetLinks();
        clearstatcache();
        echo json_encode([
            'base' => BASEPATH,
            'web' => defined('FOG_WEB_DIR') ? FOG_WEB_DIR : null,
            'refused' => $refused,
            'wrote' => $wrote,
            'owned' => $GLOBALS['wfcOwned'] ?? [],
            'modes' => [
                decoct(fileperms($file) & 0777),
                decoct(fileperms(dirname($file)) & 0777)
            ],
            'published' => [
                SecureBootState::certPath(),
                $seam(BootFileMirror::class, 'dir'),
                $seam(BootFileProbe::class, 'ca')
            ]
        ]);
        exit(0);
    }

    $root = dirname(__DIR__);
    $tmp = (string)tempnam(sys_get_temp_dir(), 'fog-webdir-');
    unlink($tmp);
    foreach ([
        'web/commons', 'web/lib/plugins', 'code/commons', 'code/lib/plugins',
        'fog/cache', 'fog/log', 'fog/plugins/wfcplug/config', 'pki'
    ] as $dir) {
        mkdir($tmp . '/' . $dir, 0700, true);
    }
    touch($tmp . '/fog/plugins/wfcplug/config/plugin.config.php');
    $removeTree = static function (string $dir) use (&$removeTree): void {
        foreach (array_diff((array)scandir($dir), ['.', '..']) as $name) {
            $path = $dir . '/' . $name;
            is_dir($path) && !is_link($path) ? $removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    };
    register_shutdown_function(static function () use ($tmp, $removeTree) {
        $removeTree($tmp);
    });

    $fails = [];
    $eq = static function (string $what, $want, $got) use (&$fails): void {
        if ($want !== $got) {
            $fails[] = "$what: expected " . json_encode($want, JSON_UNESCAPED_SLASHES)
                . ', got ' . json_encode($got, JSON_UNESCAPED_SLASHES);
        }
    };

    // The code folder: the real tree, with a commons/ of its own, because
    // init.php takes BASEPATH from where it lies, and a lib/ of its own, so
    // that no plugin link lands in the repository.
    foreach ((array)glob($root . '/packages/web/*', GLOB_ONLYDIR) as $dir) {
        if (!in_array(basename((string)$dir), ['commons', 'lib'], true)) {
            symlink((string)$dir, $tmp . '/code/' . basename((string)$dir));
        }
    }
    copy($root . '/packages/web/commons/init.php', $tmp . '/code/commons/init.php');

    // fogpaths.php, from the function of the installer that writes it.
    $written = preg_match(
        '#^writeFogPaths\(\) \{\n.*?\n\}$#ms',
        (string)file_get_contents($root . '/lib/common/functions.sh'),
        $block
    );
    if (1 !== $written) {
        fwrite(STDERR, "FAIL: the installer function that writes fogpaths.php was not found\n");
        exit(1);
    }
    file_put_contents(
        $tmp . '/write.sh',
        'fogprogramdir=' . escapeshellarg($tmp . '/fog') . "\n"
        . 'PKI_root_dir=' . escapeshellarg($tmp . '/pki') . "\n"
        // lib/*/config.sh gives it one trailing slash, or two when the
        // document root itself holds "fog".
        . 'webdirdest=' . escapeshellarg($tmp . '/web//') . "\n"
        . $block[0] . "\n"
        . 'writeFogPaths "${webdirdest}/commons/fogpaths.php"' . "\n"
    );
    exec('bash ' . escapeshellarg($tmp . '/write.sh') . ' 2>&1', $said, $status);
    $eq('the installer block runs', [0, []], [$status, $said]);
    $paths = (string)@file_get_contents($tmp . '/web/commons/fogpaths.php');

    $boot = static function (string $paths, array $owners, array $snapins) use ($tmp, $eq): array {
        file_put_contents($tmp . '/code/commons/fogpaths.php', $paths);
        foreach (['web', 'code'] as $dir) {
            @unlink($tmp . '/' . $dir . '/lib/plugins/wfcplug');
        }
        $pipes = [];
        $proc = proc_open(
            array_merge(
                [PHP_BINARY, '-d', 'display_errors=stderr', __FILE__, 'child', $tmp . '/code/commons/init.php'],
                $snapins
            ),
            [1 => ['pipe', 'w'], 2 => ['file', $tmp . '/child.err', 'w']],
            $pipes,
            null,
            array_merge(getenv(), ['WFC_OWNERS' => (string)json_encode($owners)])
        );
        $out = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $eq('the child exits 0', 0, proc_close($proc));
        $got = json_decode($out, true);
        if (!is_array($got)) {
            fwrite(STDERR, "FAIL: no answer from the child: $out\n" . file_get_contents($tmp . '/child.err'));
            exit(1);
        }
        return $got;
    };
    $web = $tmp . '/web';
    $code = $tmp . '/code';
    $owned = ['folder uid 48', 'folder gid 48', 'file uid 48', 'file gid 48'];
    // Whether the asset link of the plugin is in the web and the code folder.
    $links = static function () use ($web, $code): array {
        clearstatcache();
        return [is_link($web . '/lib/plugins/wfcplug'), is_link($code . '/lib/plugins/wfcplug')];
    };

    // --- the code runs from a folder of root -----------------------------------
    $got = $boot(
        $paths,
        [$code => 0, $web => 48],
        [$web, $web . '/commons/new', $code, '/images/snapins']
    );
    $eq('copy: BASEPATH is the folder of the code', $code . '/', $got['base']);
    $eq('copy: FOG_WEB_DIR is the web folder', $web, $got['web']);
    $eq(
        'copy: the refused snapin paths',
        [$web => 400, $web . '/commons/new' => 400, $code => 400, '/images/snapins' => 0],
        $got['refused']
    );
    $eq('copy: the credentials are written', true, $got['wrote']);
    $eq('copy: they get the owner and group of the web folder', $owned, $got['owned']);
    $eq('copy: they are 0640 in a 0750 folder', ['640', '750'], $got['modes']);
    $eq(
        'copy: the published files are the ones in the web folder',
        [$web . '/service/secureboot/MOK.der', $web . '/service/ipxe', $web . '/management/other/ca.cert.pem'],
        $got['published']
    );

    $eq('copy: the plugin link is in the web folder only', [true, false], $links());

    // --- an install that has not run the new installer -------------------------
    $older = (string)preg_replace("#^define\('FOG_WEB_DIR'.*\n#m", '', $paths);
    $got = $boot(
        $older,
        [$code => 48],
        [$code, $code . '/commons/new', $web, '/images/snapins']
    );
    $eq('no constant: FOG_WEB_DIR is BASEPATH', rtrim($got['base'], '/'), $got['web']);
    $eq(
        'no constant: the refused snapin paths',
        [$code => 400, $code . '/commons/new' => 400, $web => 0, '/images/snapins' => 0],
        $got['refused']
    );
    $eq('no constant: the credentials are written', true, $got['wrote']);
    $eq('no constant: they get the owner and group of BASEPATH', $owned, $got['owned']);
    $eq('no constant: they are 0640 in a 0750 folder', ['640', '750'], $got['modes']);
    $eq(
        'no constant: the published files are the ones under BASEPATH',
        [$code . '/service/secureboot/MOK.der', $code . '/service/ipxe', $code . '/management/other/ca.cert.pem'],
        $got['published']
    );

    $eq('no constant: the plugin link is under BASEPATH', [false, true], $links());

    // --- no published folder is named from BASEPATH ----------------------------
    // The strings of one statement, with DS and a sprintf() '%s' as '/'.
    // management/other/index.php is code, the other files there are not.
    $published = '#service/(ipxe|secureboot)|management/other/(?!index\.php)#';
    $scanned = 0;
    foreach (['packages/web', 'packages/service'] as $dir) {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            $name = substr($file->getPathname(), strlen($root) + 1);
            // vendor/ is third-party, and lib/plugins/ holds installed
            // plugins. Step 98 of schema.php does name the boot folder from
            // BASEPATH. It is frozen: databases hold the hash of its text.
            if (!$file->isFile()
                || preg_match('#^packages/web/(vendor|lib/plugins)/#', $name)
                || 'packages/web/commons/schema.php' === $name
            ) {
                continue;
            }
            $source = (string)file_get_contents($file->getPathname());
            if (false === strpos($source, '<?php')) {
                continue;
            }
            $scanned++;
            $uses = false;
            $text = '';
            foreach (token_get_all($source) as $token) {
                if (';' === $token) {
                    if ($uses && preg_match($published, str_replace('%s', '/', $text))) {
                        $fails[] = "$name builds the path of a published folder from BASEPATH; use FOG_WEB_DIR";
                    }
                    $uses = false;
                    $text = '';
                } elseif (is_array($token) && T_STRING === $token[0]) {
                    $uses = $uses || 'BASEPATH' === $token[1];
                    $text .= 'DS' === $token[1] ? '/' : '';
                } elseif (is_array($token) && T_CONSTANT_ENCAPSED_STRING === $token[0]) {
                    $text .= substr($token[1], 1, -1);
                }
            }
        }
    }
    if ($scanned < 400) {
        $fails[] = "only $scanned PHP files scanned; the scan does not reach the tree";
    }

    if (count($fails) > 0) {
        fwrite(STDERR, 'FAIL: ' . count($fails) . " problem(s):\n");
        foreach ($fails as $f) {
            fwrite(STDERR, "  - $f\n");
        }
        exit(1);
    }
    echo "ok: the web folder has its own name, and BASEPATH stands in for it when the installer did not write one\n";
    exit(0);
}
