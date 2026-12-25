<?php
/**
 * The shared world of the WIM readiness database tests (#3670).
 *
 * Included by tests/wim-readiness-box-db.test.php and
 * tests/wim-readiness-button-db.test.php after they have checked
 * FOG_TEST_DSN. The pages, the audit log and the database are the real ones.
 * The auth gate of a page is off, every node answers the online probe, and
 * the terminal answer of a page is captured.
 *
 * Not a test: tests/run-all.sh runs only tests/*.test.*.
 */

use FOG\Audit\Audit;
use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;
use FOG\Items\User;

require_once __DIR__ . '/edit-field-db.php';
require_once __DIR__ . '/filter-input-fixture.php';

/** The name of node 5. */
const WRW_IMG = '<img src=x onerror=alert(1)>';
/** serveHttps and acceptUpload of nodes 1 to 5, as wrwSeed() leaves them. */
const WRW_START = '00,00,00,00,11';
/** What the button would change for a user who may do anything. */
const WRW_PLAN = '1:serveHttps+acceptUpload,2:serveHttps';

/**
 * Builds the scratch database, and stubs what is outside of it.
 *
 * @param string $label the test's own name, used in the database name
 *
 * @return \PDO
 */
function wrwBoot($label)
{
    $pdo = efdBoot($label);
    // The seed rows name only the columns the tests read.
    $pdo->exec("SET SESSION sql_mode = ''");
    // Some reads and writes fail on purpose, and each one is logged.
    ini_set('error_log', '/dev/null');
    @mkdir(FOG_LOG_DIR . '/' . FOGBase::FAULT_LOG_SUBDIR, 0700, true);
    require_once __DIR__ . '/wim-readiness-pages.php';
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new WrwOnline());
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    FogTestHarness::setStatic('FOGBase', 'ips', ['127.0.0.1']);
    // A plugin that hides rows: $GLOBALS['wrw_hidden'] is class => IDs.
    $GLOBALS['wrw_hidden'] = [];
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'API_SCOPE_WHERE',
        static function ($arguments) {
            $hidden = $GLOBALS['wrw_hidden'][$arguments['classname']] ?? [];
            if ($hidden) {
                $arguments['where'] = $arguments['idExpr'] . ' NOT IN (' . implode(',', $hidden) . ')';
            }
        }
    );
    return $pdo;
}

/**
 * A pin of the right shape.
 *
 * @param string $letter one base64 letter
 *
 * @return string
 */
function wrwPin($letter)
{
    return str_repeat($letter, 43) . '=';
}

/**
 * Puts the world back.
 *
 * Group 1 has the master 1, node 2, node 3 with no pin and node 4, disabled.
 * Group 2 has the master 5, which is ready. Node 1 is also the web host, on
 * an address that is not this machine, so no TLS connection is made.
 *
 * Image 1 is Partclone. Image 2 is WIM in group 1. Image 3 is WIM in groups 1
 * and 2, and 1 is its primary group. Image 4 is an edition of image 2, which
 * has an imported file. Image 4 is in no group.
 *
 * @param \PDO $pdo the connection
 *
 * @return void
 */
function wrwSeed(\PDO $pdo)
{
    $pdo->exec('DROP TRIGGER IF EXISTS `refuse`');
    foreach ([
        'nfsGroups', 'nfsGroupMembers', 'images', 'imageGroupAssoc', 'winpeMedia', 'globalSettings', 'auditLog',
        'auditChange', 'networkScopes', 'networkScopeNodes', 'hosts', 'groups', 'groupMembers', 'tasks',
        'taskTypes', 'imageTypes', 'users'
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $rows = [
        'users (uId, uName, uPass)' => "(1, 'field-tester', 'x'), (2, 'limited', 'x')",
        'globalSettings (settingKey, settingValue)' => "('FOG_WEB_HOST', '10.254.254.1'), ('FOG_WEB_ROOT', '/fog/')",
        'nfsGroups (ngID, ngName)' => "(1, 'g1'), (2, 'g2')",
        'imageTypes (imageTypeID, imageTypeName, imageTypeValue)' => "(1, 'Single Disk', 'n')",
        'images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID, imageOSID, imageEnabled, imageEngine, imageGeneration, imageWimSourceID, imageWimIndex, imageWimAppliedBytes)'
            => "(1, 'pc', 'pc', 1, 1, 9, 1, 'partclone', 4, NULL, 0, 0), (2, 'w2', 'w2', 1, 1, 9, 1, 'wim', 4, NULL, 1, 1000),"
            . " (3, 'w3', 'w3', 1, 1, 9, 1, 'wim', 4, NULL, 0, 0), (4, 'w4', 'w4', 1, 1, 9, 1, 'wim', 4, 2, 2, 2000)",
        'imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary)' => '(1, 1, 1), (2, 1, 1), (3, 2, 0), (3, 1, 1)',
        'winpeMedia (wpmID, wpmName, wpmBcdSHA256, wpmBcdSize, wpmSdiSHA256, wpmSdiSize, wpmWimSHA256, wpmWimSize, wpmWimImaging)'
            => "(1, 'pe', '" . str_repeat('1', 64) . "', 1, '" . str_repeat('2', 64) . "', 2, '" . str_repeat('3', 64) . "', 3, 1)",
        'hosts (hostID, hostName, hostImage, hostPending)' => "(1, 'h1', 1, '0'), (2, 'h2', 2, '0'), (3, 'h3', 3, '0'), (4, 'h4', 4, '0')",
        '`groups` (groupID, groupName)' => "(1, 'hg')",
        'groupMembers (gmHostID, gmGroupID)' => '(1, 1), (2, 1)',
        'taskTypes (ttID, ttName, ttIcon, ttType, ttIsAccess, ttInitrd, ttKernelArgs, ttKernel, ttIsAdvanced)'
            => "(1, 'Deploy', 'i', 'fog', 'both', '', 'type=down', '', '0'),"
            . " (2, 'Capture', 'i', 'fog', 'host', '', 'type=up', '', '0'),"
            . " (10, 'Hardware Inventory', 'i', 'fog', 'both', '', 'mode=autoreg', '', '1')",
    ];
    foreach ($rows as $into => $values) {
        $pdo->exec("INSERT INTO $into VALUES $values");
    }
    $node = $pdo->prepare(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`,'
        . ' `ngmHostname`, `ngmTlsPin`, `ngmServeHttps`, `ngmAcceptUpload`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`,'
        . " `ngmPass`, `ngmMaxClients`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, '/images', '/images', 'fog', 'x', 10)"
    );
    foreach ([
        [1, 'node-one', 1, '1', '1', '10.254.254.1', wrwPin('A'), 0, 0],
        [2, 'node-two', 1, '0', '1', '10.254.254.2', wrwPin('B'), 0, 0],
        [3, 'node-nopin', 1, '0', '1', '10.254.254.3', '', 0, 0],
        [4, 'node-off', 1, '0', '0', '10.254.254.4', wrwPin('D'), 0, 0],
        [5, WRW_IMG, 2, '1', '1', '10.254.254.5', wrwPin('E'), 1, 1],
    ] as $row) {
        $node->execute($row);
    }
    $GLOBALS['wrw_hidden'] = [];
    FOGBase::clearSettingsCache();
    Audit::restoreCurrent(null);
}

/**
 * Makes every node ready.
 *
 * @param \PDO $pdo the connection
 *
 * @return void
 */
function wrwReady(\PDO $pdo)
{
    $pdo->exec(
        'UPDATE `nfsGroupMembers` SET `ngmServeHttps` = 1, `ngmAcceptUpload` = `ngmIsMasterNode`,'
        . " `ngmTlsPin` = IF(`ngmTlsPin` = '', '" . wrwPin('C') . "', `ngmTlsPin`)"
    );
}

/**
 * Signs in user 1, who may do anything, or user 2 with these permissions.
 *
 * @param array|null $perms null for user 1
 *
 * @return void
 */
function wrwUser(?array $perms = null)
{
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => (array)$perms]);
    foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', new User(null === $perms ? 1 : 2));
    }
    SiteScope::forgetCaches();
}

/**
 * The page class of a node.
 *
 * @param string $node winpe, image, host or group
 *
 * @return WrwWinpePage|WrwImagePage|WrwHostPage|WrwGroupPage
 */
function wrwPage($node)
{
    switch ($node) {
        case 'winpe':
            return new WrwWinpePage();
        case 'image':
            return new WrwImagePage();
        case 'host':
            return new WrwHostPage();
        default:
            return new WrwGroupPage();
    }
}

/**
 * One request to a page.
 *
 * @param string $node   the page's node
 * @param string $method the page's method
 * @param int    $id     the object of the page, 0 for a request with no id
 * @param array  $post   the POST fields
 *
 * @return array [int status, array body]
 */
function wrwAsk($node, $method, $id, array $post = [])
{
    efdRequest($node, '', $post);
    $GLOBALS['sub'] = preg_replace('/Post$/', '', $method);
    if ($id > 0) {
        $GLOBALS['id'] = $id;
    } else {
        unset($GLOBALS['id']);
    }
    ob_start();
    try {
        wrwPage($node)->{$method}();
    } catch (EfdSent $sent) {
        return [(int)$sent->status, (array)$sent->body];
    } finally {
        ob_end_clean();
    }
    return [0, []];
}

/**
 * The first column of a query, joined with commas.
 *
 * @param \PDO   $pdo the connection
 * @param string $sql the query
 *
 * @return string
 */
function wrwOne(\PDO $pdo, $sql)
{
    return implode(',', array_map('strval', $pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN)));
}

/**
 * serveHttps and acceptUpload of nodes 1 to 5.
 *
 * @param \PDO $pdo the connection
 *
 * @return string
 */
function wrwSwitches(\PDO $pdo)
{
    return wrwOne($pdo, 'SELECT CONCAT(`ngmServeHttps`, `ngmAcceptUpload`) FROM `nfsGroupMembers` WHERE `ngmID` < 6 ORDER BY `ngmID`');
}

/**
 * A text as a page must escape it for HTML.
 *
 * @param string $text the text
 *
 * @return string
 */
function wrwEscaped($text)
{
    return htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
}

/**
 * Whether the box holds a text, as the page escapes it.
 *
 * @param array  $body the answer of getWimReadiness
 * @param string $text the text
 *
 * @return bool
 */
function wrwHas(array $body, $text)
{
    return false !== strpos((string)($body['content'] ?? ''), wrwEscaped($text));
}
