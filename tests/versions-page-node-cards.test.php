<?php
/**
 * Each storage node has its own card on the Versions page (#4385).
 *
 * THE RISK. The branch for an online node opened four div elements and closed
 * three, so the card of each later node sat inside the card before it. The
 * browser repairs the page, so nothing reports it.
 *
 * The page is drawn by its own method. Only the rows of the database and the
 * port test of the nodes are stubs.
 *
 * Usage: php tests/versions-page-node-cards.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\StorageNode;
use FOG\Items\User;
use FOG\Net\FOGURLRequests;
use FOG\Pages\FOGConfigurationPage;

require __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('versions-page-node-cards');
$db = FogTestHarness::fakeDb();
FogTestHarness::setStatic('FOGBase', 'httpproto', 'https');
// A user who may see every node.
foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', (new User())->set('id', 1)->set('name', 'fog'));
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$t = new FogChecks();

// The unavailable node is between the two online ones, so each branch has a
// card after it.
const VPC_OFFLINE = '192.0.2.2';
const VPC_NODES = [1 => '192.0.2.1', 2 => VPC_OFFLINE, 3 => '192.0.2.3'];

/**
 * Answers the port test: every address but one is up.
 */
class VpcRequests extends FOGURLRequests
{
    public function __construct()
    {
    }

    public function isAvailable($urls, $timeout = 30, $port = -1)
    {
        $up = [];
        foreach ((array)$urls as $url) {
            $up[] = false === strpos((string)$url, VPC_OFFLINE);
        }
        return $up;
    }
}
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new VpcRequests());

// The page also prints this server's own version.
foreach (['FOG_VERSION' => '1.8.0', 'FOG_CHANNEL' => 'Stable', 'FOG_COMMIT' => '', 'FOG_COMMIT_TIME' => ''] as $constant => $value) {
    if (!defined($constant)) {
        define($constant, $value);
    }
}

$fields = new \ReflectionProperty(StorageNode::class, 'databaseFields');
if (PHP_VERSION_ID < 80100) {
    $fields->setAccessible(true);
}
$allColumns = array_values($fields->getValue(new StorageNode()));
$nodeRow = static function (int $id, array $columns) use ($allColumns): array {
    return [
        'ngmID' => $id,
        'ngmMemberName' => 'node' . $id,
        'ngmHostname' => VPC_NODES[$id],
        'ngmWebroot' => '/fog/',
        // Not a NAS: that has no web server to ask.
        'ngmIsExternal' => '0'
    ] + array_fill_keys(array_merge($allColumns, $columns), '1');
};
$db->responder = static function ($sql, $params) use ($nodeRow) {
    if (false !== strpos($sql, 'FROM `nfsGroups`')) {
        return ['ngID' => '1', 'ngName' => 'group', 'ngDesc' => '', 'ngTrustedCIDRs' => ''];
    }
    if (false === strpos($sql, 'FROM `nfsGroupMembers`')) {
        return null;
    }
    $columns = FogFakePdo::selectedColumns($sql);
    // load() reads one row, a list query reads a list of rows.
    if (false !== strpos($sql, '`ngmID`=:id')) {
        return $nodeRow((int)reset($params), $columns);
    }
    $rows = [];
    foreach (array_keys(VPC_NODES) as $id) {
        $rows[] = $nodeRow($id, $columns);
    }
    return $rows;
};
$db->pdo->rowCount = count(VPC_NODES);
$db->pdo->countValue = count(VPC_NODES);
$db->pdo->rowFactory = static function (array $columns, $n) use ($nodeRow) {
    return in_array('ngmID', $columns, true) ? $nodeRow($n, $columns) : null;
};

$page = new FOGConfigurationPage();
ob_start();
$page->version();
$html = (string)ob_get_clean();

$t->check(
    'two nodes are online and one is not',
    2 === substr_count($html, 'class="kernvers"')
    && 1 === substr_count($html, 'Storage Node is currently unavailable')
);
$opened = substr_count($html, '<div');
$closed = substr_count($html, '</div>');
$t->check(
    "the page closes each div that it opens: $opened opened, $closed closed",
    $opened === $closed
);

// The depth at which the card of each node starts.
$depths = [];
$depth = 0;
preg_match_all('#<div\b[^>]*>|</div>|href="\#nodekernvers-\d+"#', $html, $tokens);
foreach ($tokens[0] as $token) {
    if ('</div>' === $token) {
        $depth--;
    } elseif (0 === strpos($token, '<div')) {
        $depth++;
    } else {
        $depths[] = $depth;
    }
}
$t->check(
    'the card of each node is at the same depth: ' . json_encode($depths),
    count(VPC_NODES) === count($depths) && 1 === count(array_unique($depths))
);

$t->finish();
