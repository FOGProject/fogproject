<?php
/**
 * A scratch database, rows and keys for the node report tests (#2974).
 *
 * One database for each run, from the schema manifest. Its name carries the
 * process id (#2532). The application's PDODB is bound to it, so
 * NodeIdentity, NodeReportEndpoint and the managers run their real SQL.
 *
 * Included, never run: run-all.sh globs tests/*.test.php at the top level
 * only, so a helper in tests/lib/ is invisible to it.
 */

require_once __DIR__ . '/fog-test-harness.php';

/**
 * Makes the database and binds PDODB to it. Call it once, first.
 *
 * @param string $tag A short name for the test.
 *
 * @return \PDO
 */
function nodeReportRigOpen($tag)
{
    FogTestHarness::boot('node-report-' . $tag);
    $user = false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER');
    $pass = false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS');
    $db = 'fog_nodereport_' . $tag . '_' . getmypid();
    putenv('FOG_DIRECTORY_TEST_DB=' . $db);
    require_once __DIR__ . '/directory-db-connect.php';
    $server = rtrim((string)preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
    $admin = new \PDO($server, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $admin->exec("DROP DATABASE IF EXISTS `$db`");
    $admin->exec("CREATE DATABASE `$db`");
    $creator = getmypid();
    register_shutdown_function(static function () use ($admin, $db, $creator) {
        if (getmypid() === $creator) {
            $admin->exec("DROP DATABASE IF EXISTS `$db`");
        }
    });
    $pdo = new \PDO(
        $server . ';dbname=' . $db . ';charset=utf8',
        $user,
        $pass,
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false]
    );
    $manifest = require dirname(__DIR__, 2) . '/packages/web/commons/schema-expected.php';
    foreach ($manifest['tables'] as $table) {
        $pdo->exec(portableCreate($pdo, $table['create']));
    }
    // The foreign key of the named step: a deleted node record takes its key.
    $pdo->exec(
        'ALTER TABLE `nodeIdentities` ADD CONSTRAINT `fk_nodeIdentities_niNodeID`'
        . ' FOREIGN KEY (`niNodeID`) REFERENCES `nfsGroupMembers` (`ngmID`) ON DELETE CASCADE'
    );
    // The application's link is unbuffered, as PDODB opens it in production: a
    // statement fetched once and not drained fails the next query with 2014.
    // The rig binds PDODB to its own unbuffered link; the PDO it returns is a
    // buffered one that the test uses to write rows and read them back.
    directoryTestBindPdodb(
        new \PDO(
            $server . ';dbname=' . $db . ';charset=utf8',
            $user,
            $pass,
            [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_EMULATE_PREPARES => false,
                \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false,
            ]
        )
    );
    return $pdo;
}

/**
 * A node record.
 *
 * @param \PDO $pdo     The database.
 * @param int  $id      The node id.
 * @param int  $group   The storage group.
 * @param bool $master  Is it the master of the group?
 * @param string $ip    The address.
 *
 * @return void
 */
function nodeReportRigNode(\PDO $pdo, $id, $group, $master, $ip = '10.0.0.1')
{
    $pdo->prepare(
        "INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`,"
        . " `ngmIsEnabled`, `ngmRootPath`, `ngmFTPPath`, `ngmHostname`, `ngmUser`, `ngmPass`)"
        . " VALUES (?, ?, ?, ?, '1', '/images', '/images', ?, 'u', 'p')"
    )->execute([$id, 'node' . $id, $group, $master ? '1' : '0', $ip]);
}

/**
 * An image.
 *
 * @param \PDO $pdo        The database.
 * @param int  $id         The image id.
 * @param int  $generation Its generation.
 * @param int  $enabled    imageEnabled.
 *
 * @return void
 */
function nodeReportRigImage(\PDO $pdo, $id, $generation = 1, $enabled = 1)
{
    $pdo->prepare(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`,'
        . ' `imagePartitionTypeID`, `imageGeneration`, `imageEnabled`) VALUES (?, ?, ?, 1, 1, ?, ?)'
    )->execute([$id, 'image' . $id, 'path' . $id, $generation, $enabled]);
}

/**
 * Makes a key file in a folder.
 *
 * @param string $dir  The folder.
 * @param string $name The file name.
 *
 * @return array [file, public key PEM, fingerprint]
 */
function nodeReportRigKey($dir, $name)
{
    $file = $dir . '/' . $name;
    $pem = \FOG\Net\NodeIdentity::ensureKey($file);
    return [$file, $pem, \FOG\Net\NodeIdentity::fingerprint($pem)];
}

/**
 * One signed request, ready for NodeReportEndpoint::handle().
 *
 * @param string $file  The key file.
 * @param string $fp    The fingerprint for the header.
 * @param string $path  The signed path.
 * @param array  $doc   The JSON document.
 * @param int    $time  The signed time.
 * @param string $nonce The nonce, or '' for a new one.
 *
 * @return array [headers, body]
 */
function nodeReportRigRequest($file, $fp, $path, array $doc, $time, $nonce = '')
{
    $nonce = '' === $nonce ? \FOG\Net\NodeIdentity::newNonce() : $nonce;
    $body = (string)json_encode($doc, JSON_UNESCAPED_SLASHES);
    return [
        [
            'x-fog-node-key' => $fp,
            'x-fog-node-time' => (string)$time,
            'x-fog-node-nonce' => $nonce,
            'x-fog-node-sig' => (string)\FOG\Net\NodeIdentity::sign($file, $path, $time, $nonce, $body),
        ],
        $body
    ];
}
