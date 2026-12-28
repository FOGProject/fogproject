<?php
/**
 * Creates or updates nodes.
 *
 * PHP version 7.4+
 *
 * @category Create_Update_Node
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Boot\FosTlsPin;
use FOG\Exception\DuplicateKey;
use FOG\Items\StorageNode;
use FOG\Managers\StorageNodeManager;
use FOG\Net\NodeRecordRules;
use FOG\Router\Route;
use FOG\Service\FOGService;
use FOG\Service\NodeRegisterClient;
use FOG\Util\StoragePaths;

/**
 * Creates or updates nodes.
 *
 * PHP version 7.4+
 *
 * @category Create_Update_Node
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
// GH-2529: this was a web endpoint behind a same-machine check on
// REMOTE_ADDR and a "fogverified" sentinel. Any local user, or a reverse proxy
// on the same box, passed both. It is now a command-line script that the
// installer runs as the web user:
//
//   php create_update_node.php <command> [--field=value ...]
//
// Commands and their fields (the names are the storageNode columns, as the
// installer has always sent them, now plain text with no base64):
//
//   newNode    name path ftppath snapinpath sslpath ip maxClients user pass
//              interface bandwidth webroot storagegroupID filesystemUUID
//   nodePass   ip user pass
//   nodeIp     oldip ip interface
//   listGroups (no fields)
//   poolPlan   ip mode (local installer export and send configuration)
//   replacePoolUuid nodeID poolID expectedUUID filesystemUUID (root on main server)
//
// poolPlan prints one line for each additional pool, and the installer checks
// each line again:
//   <id><TAB><path>                      a pool that is ready
//   skip<TAB><id><TAB><code><TAB><path>  one that is not. The code is path,
//                                        folder, uuid, mount or name. The path
//                                        is empty for the code path.
//
// --pass=- takes the password from stdin (all of it, trimmed) instead of the
// argument list.
//
// Exit status: 0 done, 1 refused or failed (the reason is the one line on
// stdout), 2 bad usage. Over a web SAPI it answers 404 and does nothing else.
// This runs before anything is loaded, so a web request does no work.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

// The boot can end the process by itself. On a database schema that is not
// current it redirects and exits, which is a 308 on the web and a silent
// "exit 0" here -- and the installer reads exit 0 as done. So a run that never
// got past the boot says so and exits 1.
register_shutdown_function(function () {
    if (!defined('FOG_MAINTENANCE_BOOTED')) {
        echo 'failed: FOG stopped while starting (database schema not'
            . ' current, or database unreachable); see the error log';
        exit(1);
    }
});
require __DIR__ . '/../commons/base.inc.php';
define('FOG_MAINTENANCE_BOOTED', true);

$usage = "usage: create_update_node.php newNode|nodePass|nodeIp|listGroups|poolPlan|replacePoolUuid"
    . " [--field=value ...]\n";
$command = $argv[1] ?? '';
if (!in_array($command, ['newNode', 'nodePass', 'nodeIp', 'listGroups', 'poolPlan', 'replacePoolUuid'], true)) {
    fwrite(STDERR, $usage);
    exit(2);
}
// Initialized here: registerNewNode() takes an array, and a call with no
// fields would otherwise leave it undefined.
$stripped = [];
foreach (array_slice($argv, 2) as $arg) {
    if (!preg_match('/^--([A-Za-z]+)=(.*)$/s', $arg, $m)) {
        fwrite(STDERR, $usage);
        exit(2);
    }
    $stripped[$m[1]] = trim($m[2]);
}
// --pass=- reads the password from stdin, so it never sits in the argument
// list, which any local user can read in ps and /proc. All of stdin, not the
// first line, so a password containing a newline arrives whole, as it did on
// the old argv path. trim() drops the newline a here-string adds, and the
// edge whitespace the argv path also trimmed.
if (($stripped['pass'] ?? '') === '-') {
    $stripped['pass'] = trim((string) stream_get_contents(STDIN));
}
/**
 * Decides what a self-registering node is called in Storage Management.
 *
 * The posted name used to be discarded outright -- this file did
 * `$name = $ip = $stripped['ip']`, so the installer's `name=` field had no
 * effect and every node was called after its own address. That is the reason a
 * storage node could not be issued a certificate: nodecert.php builds the SAN
 * from this record, and a Name that is an IP literal produces "DNS:10.0.0.5",
 * which matches no DNS subtree in the Web CA's name constraints.
 *
 * The address stays the fallback, so a node that offers nothing usable ends up
 * exactly where it used to be rather than unregistered.
 *
 * ngmMemberName is UNIQUE (schema step 1551) and FOGController::save() inserts
 * with ON DUPLICATE KEY UPDATE, so accepting a name another node already holds
 * would not fail -- it would quietly rewrite that node's row with this one's
 * address and paths. Hostnames are not unique across a fleet the way addresses
 * are (two default RHEL installs are both `localhost.localdomain`), so the name
 * is checked for a collision before it is taken, not assumed to be free.
 *
 * @param string $posted Name the node asked to be registered under.
 * @param string $ip     The node's address, used when the name is unusable.
 *
 * @return string
 */
function nodeRegistrationName($posted, $ip)
{
    // The rules are shared with the main server's endpoint for a node that
    // registers through it (NodeRecordRules).
    return NodeRecordRules::name(
        $posted,
        $ip,
        function ($name) {
            return !(new StorageNodeManager())->exists($name, 0, 'name');
        }
    );
}

/**
 * Moves this server's own storage node record to the address it now has.
 *
 * Forum 18327. A server whose address changed kept its old one in Storage
 * Management, because nothing here could change ngmHostname: newNode only
 * inserts a node at an address nobody holds yet, and nodePass matches by the
 * address. The installer now notices the change (checkServerAddress in
 * lib/common/functions.sh) and posts the old and the new address here.
 *
 * Only the row at the old address changes, and only its address and NIC. Its
 * ID, group, master flag, credentials and paths stay, so image and snapin
 * assignments keep pointing at it. A new address another node already holds
 * is refused: ngmHostname is how every node lookup in this file identifies a
 * node, so two rows at one address would make each later install update both.
 *
 * The new address must be one this machine holds. Without that, a caller
 * could point ANY node's record at a host it chose, and the master would then
 * replicate to that host with that node's FTP credentials. The installer
 * moves the record to the address of the box it runs on, so a genuine move
 * always passes, and a record can only be moved to the box moving it.
 * GH-2529: on the web this was "the address the request arrived on"
 * (SERVER_ADDR); a CLI run has no arrival address, so the caller asks the
 * machine itself (holdsAddress()) and passes the answer in.
 *
 * @param string $oldip     The address the node is registered under.
 * @param string $ip        The address it has now.
 * @param string $interface The NIC that now holds $ip, or '' to keep it.
 * @param bool   $holdsIp   Whether this machine holds $ip.
 *
 * @return array{0: int, 1: string} Result status (200 done), and a plain-text
 *                                  reason on a refusal ('' on success).
 */
function moveNodeAddress($oldip, $ip, $interface, $holdsIp)
{
    if (!filter_var($oldip, FILTER_VALIDATE_IP)
        || !filter_var($ip, FILTER_VALIDATE_IP)
    ) {
        return [400, 'refused: both addresses must be IP addresses'];
    }
    // Loopback, reserved and IPv4-mapped addresses are never a storage node's
    // address. This machine holds 127.0.0.1 and ::1, and holdsAddress() maps
    // ::ffff:127.0.0.1 to 127.0.0.1, so without this a move to either would
    // pass the check below. The rule and its PHP 7.4 notes are in
    // NodeRecordRules::addressRefusal(), shared with the endpoint.
    $unusable = NodeRecordRules::addressRefusal($ip);
    if (null !== $unusable) {
        return [400, "refused: $unusable"];
    }
    if (!$holdsIp) {
        return [403, "refused: $ip is not an address this machine holds"];
    }
    // The consumers escape the interface; this keeps the stored value an
    // interface name.
    if (!NodeRecordRules::interfaceOk($interface)) {
        return [400, 'refused: the interface is not an interface name'];
    }
    if ($oldip !== $ip
        && (new StorageNodeManager())->exists($ip, 0, 'ip')
    ) {
        return [
            409,
            "refused: another storage node is already registered at $ip",
        ];
    }
    // All records move, or none (#3995). With one at the new address, the check
    // above would refuse every later try.
    try {
        StoragePaths::asOneChange(static function () use ($oldip, $ip, $interface) {
            foreach (Route::getList('storagenode', ['ip' => $oldip]) as $StorageNode) {
                $node = (new StorageNode($StorageNode->id))->set('ip', $ip);
                if ($interface !== '') {
                    $node->set('interface', $interface);
                }
                // GH-2523: a refused save used to answer 200 like a move that landed.
                if (!$node->save()) {
                    throw new \RuntimeException("failed: the node record at $oldip was not saved", 500);
                }
            }
        }, $ip);
    } catch (\RuntimeException $e) {
        if (500 === $e->getCode()) {
            return [500, $e->getMessage()];
        }
        if (409 !== $e->getCode()) {
            throw $e;
        }
        // A folder of this node overlaps a storage pool at the new address.
        return [409, 'refused: ' . $e->getMessage()];
    }
    return [200, ''];
}

/**
 * Registers a new storage node from the installer's newNode post.
 *
 * GH-2523. The node was saved with no storage group. ngmGroupID is NOT NULL
 * with no default, so the ORM wrote 0, and schema step 388's foreign key
 * refuses a group that does not exist. The save failed, nothing checked it,
 * and the installer read the empty 200 as a registered node.
 *
 * The installer may send the group the administrator chose (storagegroupID,
 * from the listGroups read below). A group that does not exist, or no group at
 * all, gets the lowest storage group id: the same fallback the Storage
 * Management create and edit paths use when no group is posted
 * (StorageNodeManagement). On a fresh install that is the 'default' group the
 * schema seeds. An administrator moves it from there.
 *
 * An address already registered is not an error: the installer checks first,
 * and a re-run has nothing to add. Its group is not changed.
 *
 * @param array $stripped The decoded POST fields.
 *
 * @return array{0: int, 1: string} HTTP status, and a plain-text reason
 *                                  on a failure ('' on success).
 */
function registerNewNode(array $stripped)
{
    $ip = $stripped['ip'] ?? '';
    $uuid = (string)($stripped['filesystemUUID'] ?? '');
    $path = (string)($stripped['path'] ?? '');
    if ((new StorageNodeManager())->exists($ip, '', 'ip')) {
        if ('' !== $uuid) {
            StoragePaths::recordInstallerUuid($ip, $path, $uuid);
        }
        return [200, ''];
    }
    $groupIDs = array_map('intval', (array) Route::getIds('storagegroup', false));
    $groupID = NodeRecordRules::groupId($groupIDs, $stripped['storagegroupID'] ?? '');
    if ($groupID < 1) {
        return [409, 'refused: no storage group exists to put this node in'];
    }
    // A plain INSERT (#2928): the fallback name is the IP, and a node the
    // installer once registered under that IP keeps the name after a move.
    // The upsert overwrote that node's IP, paths and credentials.
    $saving = NodeRecordRules::newRecord(
        $stripped,
        $ip,
        nodeRegistrationName($stripped['name'] ?? '', $ip),
        $groupID
    )->plainInsert();
    try {
        $saved = $saving->save();
    } catch (DuplicateKey $e) {
        // No posted value in the reason, as below.
        return [409, 'refused: another storage node already has the name this node would register under; rename that node in Storage Management, then re-run the installer'];
    } catch (\Exception $e) {
        // The model refused the record (StorageNode::assertAssignable()).
        return [400, 'refused: ' . $e->getMessage()];
    }
    if (!$saved) {
        // No posted value in the reason: $ip is not validated here, and a
        // '<' in the body reads to the installer as an interception.
        return [500, 'failed: the master did not save the new node record'];
    }
    if ('' !== $uuid) {
        StoragePaths::recordInstallerUuid($ip, $path, $uuid);
    }
    return [200, ''];
}

/**
 * Lists the storage groups a new node can join, for the installer's question.
 *
 * Only the id and the name of each group, lowest id first, one group per line
 * as "<id> <base64 name>". The name is base64 so that no character in it can
 * break the line format or read to the installer as markup ('<'). One space
 * and one newline survive sanitizeOutput(), which collapses runs of
 * whitespace.
 *
 * The same getIds() read registerNewNode() takes its fallback from, so the
 * first line is the group a node gets when it asks for none.
 *
 * @return array{0: int, 1: string} HTTP status, and the list ('' when the
 *                                  master has no storage group).
 */
function listStorageGroups()
{
    $lines = [];
    foreach ((array) Route::getIds('storagegroup', false, ['id', 'name']) as $row) {
        $row = (array) $row;
        $id = (int) ($row['id'] ?? 0);
        if ($id < 1) {
            continue;
        }
        $lines[$id] = $id . ' ' . base64_encode((string) ($row['name'] ?? ''));
    }
    ksort($lines);
    return [200, implode("\n", $lines)];
}

/**
 * Writes the installer's storage credentials to every node record of this
 * machine (FOGService::installerNodeFilter()).
 *
 * GH-2523: a refused save used to answer 200, so the installer reported
 * credentials the master never stored.
 *
 * @param string $ip   The node's address.
 * @param string $user The storage user.
 * @param string $pass The storage password.
 *
 * @return array{0: int, 1: string} HTTP status, and a plain-text reason
 *                                  on a failure ('' on success).
 */
function updateNodeCredentials($ip, $user, $pass)
{
    foreach (Route::getList('storagenode', FOGService::installerNodeFilter((string)$ip)) as $StorageNode) {
        if ($StorageNode->user === trim($user)
            && $StorageNode->pass === trim($pass)
        ) {
            continue;
        }
        $saved = (new StorageNode($StorageNode->id))
            ->set('user', $user)
            ->set('pass', $pass)
            ->save();
        if (!$saved) {
            return [500, 'failed: the master did not save the node credentials'];
        }
    }
    return [200, ''];
}

/**
 * Whether this machine holds an address: it is on one of the local interfaces.
 *
 * Read from the interface list (net_get_interfaces(), PHP 7.3+), not by
 * binding a socket to it: a bind succeeds for ANY IPv4 address when
 * net.ipv4.ip_nonlocal_bind is 1, which keepalived and HAProxy hosts set.
 * Addresses are compared in packed form, so 2001:db8::1 and
 * 2001:0db8:0:0:0:0:0:1 match, and an IPv4-mapped ::ffff:a.b.c.d matches a.b.c.d.
 * moveNodeAddress() refuses a mapped address before it asks, so that mapping is
 * defense in depth for any later caller.
 *
 * @param string $ip The address.
 *
 * @return bool
 */
function holdsAddress($ip)
{
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        return false;
    }
    $pack = function ($address) {
        // An IPv6 link-local address carries a zone, as fe80::1%eth0.
        $packed = @inet_pton(explode('%', (string) $address)[0]);
        if (false === $packed) {
            return false;
        }
        // ::ffff:a.b.c.d is the IPv4 address a.b.c.d.
        if (16 === strlen($packed) && 0 === strncmp($packed, str_repeat("\0", 10) . "\xff\xff", 12)) {
            return substr($packed, 12);
        }
        return $packed;
    };
    $want = $pack($ip);
    // Fails closed where disable_functions removes it: the address reads as
    // not held, so the move is refused.
    if (!function_exists('net_get_interfaces')) {
        return false;
    }
    $interfaces = net_get_interfaces();
    if (false === $want || !is_array($interfaces)) {
        return false;
    }
    foreach ($interfaces as $interface) {
        foreach ((array) ($interface['unicast'] ?? []) as $entry) {
            if (isset($entry['address']) && $pack($entry['address']) === $want) {
                return true;
            }
        }
    }
    return false;
}

/**
 * Asks the main server to do a command, when this is a storage node install.
 *
 * #2987, ADR 0061. A storage node has no right to write its own record in
 * nfsGroupMembers, so its installer asks the main server, which checks the
 * proof and the source address (service/noderegister.php). The main server
 * itself writes the database directly, as it always did: null is returned and
 * the caller writes.
 *
 * A 404 from the main server also returns null. That main server is older
 * than this node and has no endpoint, so the node writes the database
 * directly, as it did before. This fallback is for one release, while masters
 * update before their nodes (#2987). Any other answer is final: a refusal
 * never falls back to the direct write, and the failure is reported.
 *
 * @param string $command newNode, nodePass or nodeIp.
 * @param array  $fields  The fields the command sends.
 *
 * @return array{0: int, 1: string}|null HTTP-like status and reason, or null
 *                                       when the caller writes directly.
 */
function askMaster($command, array $fields)
{
    if (!FOGService::onStorageNodeInstall()) {
        return null;
    }
    return NodeRegisterClient::call($command, $fields);
}

$ip = $stripped['ip'] ?? '';
$user = $stripped['user'] ?? '';
$pass = $stripped['pass'] ?? '';
if ('poolPlan' === $command || 'replacePoolUuid' === $command) {
    // base.inc.php buffers the output through Initiator::sanitizeOutput(),
    // which makes one space of two. Root would then export another folder than
    // the one checked here, so every buffer is closed before the answer.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    try {
        if ('poolPlan' === $command) {
            if (!holdsAddress($ip)) {
                throw new \RuntimeException(_('The storage address is not local to this machine'));
            }
            $paths = [];
            $skips = [];
            $mode = $stripped['mode'] ?? '';
            $manual = $mode === 'manual';
            $aliases = $mode === 'aliases';
            foreach (StoragePaths::installerPools($ip, true) as $pool) {
                $id = (int)$pool['snpID'];
                $path = rtrim($pool['snpPath'], '/');
                if ($path === rtrim($pool['ngmRootPath'], '/')) {
                    continue;
                }
                $isUnknown = !empty($pool['unknown']);
                // The same rule as _storagePoolPlanLineValid() in the
                // installer. A path that fails it is never printed: a line
                // break in it would make a second line, and root would
                // export the folder that line names.
                if (!StoragePaths::isPoolPath($path)) {
                    if (!$isUnknown && !$aliases) {
                        printf("skip\t%d\tpath\t\n", $id);
                    }
                    continue;
                }
                // Mostly the pool of another node. The installer drops the
                // line unless it exported this folder before.
                if ($isUnknown) {
                    if (!$manual) {
                        $skips[$path] = $skips[$path] ?? [$id, 'name'];
                    }
                    continue;
                }
                if (!$manual) {
                    $uuid = (string)$pool['snpFilesystemUUID'];
                    // The disk comes before the folder: a dead disk takes its
                    // folder with it, and the disk is what needs the repair.
                    // So ask the nearest folder that is still there. Through a
                    // symbolic link that is another disk, and then the link is
                    // what needs the repair.
                    $there = $path;
                    while ('/' !== $there && !is_dir($there)) {
                        $there = dirname($there);
                    }
                    $code = '';
                    if ('' === $uuid) {
                        $code = 'uuid';
                    } elseif (realpath($there) === $there && StoragePaths::filesystemUuid($there) !== $uuid) {
                        $code = 'mount';
                    } elseif (realpath($path) !== $path || realpath($path . '/dev') !== $path . '/dev'
                        || !is_dir($path . '/dev') || StoragePaths::filesystemUuid($path . '/dev') !== $uuid
                    ) {
                        $code = 'folder';
                    }
                    if ('' !== $code) {
                        $skips[$path] = [$id, $code];
                        continue;
                    }
                }
                $paths[$path] = $paths[$path] ?? [$id, $pool['snpFilesystemUUID']];
            }
            // Two records of one machine can name one folder. It is not
            // skipped when one of them exports it.
            if (!$aliases) {
                foreach (array_diff_key($skips, $paths) as $path => [$id, $code]) {
                    printf("skip\t%d\t%s\t%s\n", $id, $code, $path);
                }
            }
            foreach ($paths as $path => [$id, $uuid]) {
                if ($aliases) {
                    printf("%d\t%s\t%s\n", $id, $path, $uuid);
                } else {
                    printf("%d\t%s\n", $id, $path);
                }
            }
        } else {
            if (!function_exists('posix_geteuid') || 0 !== posix_geteuid() || FOGService::onStorageNodeInstall()) {
                throw new \RuntimeException(_('Replace a storage pool UUID as root on the main server'));
            }
            $nodeID = (int)($stripped['nodeID'] ?? 0);
            $poolID = (int)($stripped['poolID'] ?? 0);
            $expected = $stripped['expectedUUID'] ?? '';
            $observed = $stripped['filesystemUUID'] ?? '';
            $node = new StorageNode($nodeID);
            if (!$node->wasFound() || $poolID < 1) {
                throw new \RuntimeException(_('The selected storage pool could not be found'));
            }
            if (FosTlsPin::isLocalHost((string)$node->get('ip'))) {
                $matches = array_filter(
                    StoragePaths::installerPools((string)$node->get('ip')),
                    static function (array $pool) use ($poolID) {
                        return (int)$pool['snpID'] === $poolID;
                    }
                );
                if (!$matches) {
                    throw new \RuntimeException(_('The selected local storage pool is unavailable'));
                }
                $path = (string)reset($matches)['snpPath'];
                StoragePaths::assertFilesystem($path, strtolower($observed));
            }
            StoragePaths::replaceFilesystemUuid($nodeID, $poolID, $expected, $observed);
        }
    } catch (\Exception $e) {
        echo $e->getMessage();
        exit(1);
    }
    exit(0);
} elseif ('newNode' === $command) {
    $result = askMaster('newNode', $stripped) ?? registerNewNode($stripped);
} elseif ('nodePass' === $command) {
    $result = askMaster('nodePass', ['ip' => $ip, 'user' => $user, 'pass' => $pass])
        ?? updateNodeCredentials($ip, $user, $pass);
} elseif ('nodeIp' === $command) {
    $result = askMaster(
        'nodeIp',
        [
            'oldip' => $stripped['oldip'] ?? '',
            'ip' => $ip,
            'interface' => $stripped['interface'] ?? '',
        ]
    ) ?? moveNodeAddress(
        $stripped['oldip'] ?? '',
        $ip,
        $stripped['interface'] ?? '',
        holdsAddress($ip)
    );
} else {
    $result = listStorageGroups();
}
// The status each function returns is a result code: 200 done, anything else
// a refusal or a failure. Silent on success, except the group list. The reason
// goes to stdout, where the installer reads it.
[$status, $reason] = $result;
echo $reason;
exit(200 === $status ? 0 : 1);
