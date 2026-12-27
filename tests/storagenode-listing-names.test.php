<?php
/**
 * A node's file lists leave out the folders of FOG, and nothing else (#3695).
 *
 * THE RISK. The filter of StorageNode::_getData() had no start and no end, so
 * it left out every path that contained `dev`, `postdownloadscripts` or
 * `ssl`: the images `win-dev` and `ssl-kiosk`, the log `ssl_error_log`, and
 * every image of a node whose own folder had one of these words.
 *
 * AN OBJECT WHERE A LIST BELONGS (GH-1312). preg_grep() keeps the keys, so
 * each path it leaves out makes a gap, and json_encode() writes a gapped array
 * as an object. `snapinfiles` then reached the API as {"0":"a","2":"b"}. The
 * sort of `logfiles` keeps the keys too.
 *
 * The three lists of a node come from the real getters here. Only the answer
 * of the node's status/getfiles.php is a stub.
 *
 * Usage: php tests/storagenode-listing-names.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\StorageNode;
use FOG\Net\FOGURLRequests;

require __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('listing-names');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

/**
 * Answers every request with one file list, as status/getfiles.php prints it.
 */
class SlnRequests extends FOGURLRequests
{
    private $_paths;

    public function __construct(array $paths)
    {
        $this->_paths = $paths;
    }

    public function process(
        $urls,
        $method = 'GET',
        $data = null,
        $sendAsJSON = false,
        $auth = false,
        $callback = false,
        $file = false,
        $timeout = false,
        $headers = []
    ) {
        return [json_encode($this->_paths)];
    }
}

/**
 * One list of a node, as the node's own getter reads it.
 *
 * @param string $list  snapinfiles, logfiles or images
 * @param string $root  the image folder and the snapin folder of the node
 * @param array  $paths the paths that the node answers
 *
 * @return mixed
 */
function slnList($list, $root, array $paths)
{
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new SlnRequests($paths));
    return (new StorageNode())
        ->set('ip', '192.0.2.1')
        ->set('path', $root)
        ->set('snapinpath', $root)
        ->set('online', true)
        ->get($list);
}

/**
 * The paths of some names in one folder.
 *
 * @param string $root  the folder
 * @param array  $names the names
 *
 * @return array
 */
function slnPaths($root, array $names)
{
    return array_map(static function ($name) use ($root) {
        return $root . '/' . $name;
    }, $names);
}

FogTestHarness::setStatic('FOGBase', 'httpproto', 'https');

// Each name that is left out is between two that stay, so it leaves a gap.
$out = ['dev', 'postdownloadscripts', 'postinitscripts', 'ssl'];
$stay = [
    'win-dev', 'dev2', 'developer', 'ssl-kiosk', 'openssl.msi', 'my-postdownloadscripts',
    'postinitscripts.old', 'Dev', 'win10'
];
$all = [];
foreach ($stay as $i => $name) {
    $all[] = $name;
    if (isset($out[$i])) {
        $all[] = $out[$i];
    }
}

$got = slnList('snapinfiles', '/opt/fog/snapins', slnPaths('/opt/fog/snapins', $all));
$t->check(
    'snapin files: only the exact names are left out: ' . json_encode($got),
    $stay === $got && '[' === substr((string)json_encode($got), 0, 1)
);

$got = slnList(
    'logfiles',
    '/images',
    ['/var/log/httpd/ssl', '/var/log/httpd/ssl_error_log', '/var/log/httpd/error_log', '/var/log/fog/dev-tools.log']
);
$t->check(
    'logs: a sorted list, and only the exact names are left out: ' . json_encode($got),
    ['/var/log/fog/dev-tools.log', '/var/log/httpd/error_log', '/var/log/httpd/ssl_error_log'] === $got
);

// getImages() looks the folder names up as image paths. The binds of that
// query are the names that the filter kept.
/** @var \ArrayObject<int, string> $asked */
$asked = new \ArrayObject();
$db->responder = static function ($sql, $params) use ($asked) {
    if (false !== strpos($sql, '`images`')) {
        $asked->exchangeArray(array_values($params));
    }
    return null;
};
foreach (['/images', '/srv/dev/ssl-store'] as $root) {
    $asked->exchangeArray([]);
    slnList('images', $root, slnPaths($root, $all));
    $got = $asked->getArrayCopy();
    $t->check("images in $root: only the exact names are left out: " . json_encode($got), $stay === $got);
}

$t->finish();
