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

use FOG\Base\FOGCore;
use FOG\Items\StorageNode;
use FOG\Managers\StorageNodeManager;
use FOG\Router\Route;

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
require '../commons/base.inc.php';

// Restrict to same-machine requests only — installer always calls via the
// server's own IP address, never from a remote host.
$_remoteIp = $_SERVER['REMOTE_ADDR'] ?? '';
$_serverIp = $_SERVER['SERVER_ADDR'] ?? '';
if ($_remoteIp !== '127.0.0.1'
    && $_remoteIp !== '::1'
    && $_remoteIp !== $_serverIp
) {
    http_response_code(403);
    exit;
}
unset($_remoteIp, $_serverIp);

// Require the fogverified sentinel before doing any work.
if (!isset($_POST['fogverified'])) {
    exit;
}

// Initialized here: registerNewNode() takes an array, and a POST whose
// fields are all null would otherwise leave it undefined.
$stripped = [];
foreach ((array)$_POST as $key => &$val) {
    if (!isset($val)) {
        continue;
    }
    $stripped[$key] = trim(
        base64_decode((string)filter_input(INPUT_POST, $key))
    );
    unset($val);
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
    $posted = trim((string) $posted);
    if ($posted === ''
        || filter_var($posted, FILTER_VALIDATE_IP)
        || !filter_var($posted, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
        || preg_match('/^localhost(\..*)?$/i', $posted)
    ) {
        return $ip;
    }
    if ((new StorageNodeManager())->exists($posted, 0, 'name')) {
        return $ip;
    }
    return $posted;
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
 * The new address must be the one this request arrived on. Without that, any
 * process on the box could point ANY node's record at a host it chose, and
 * the master would then replicate to that host with that node's FTP
 * credentials. The installer posts to the new address itself, so a genuine
 * move always passes, and a record can only be moved to the box moving it.
 *
 * @param string $oldip      The address the node is registered under.
 * @param string $ip         The address it has now.
 * @param string $interface  The NIC that now holds $ip, or '' to keep it.
 * @param string $serverAddr The address this request arrived on.
 *
 * @return array{0: int, 1: string} HTTP status, and a plain-text reason
 *                                  on a refusal ('' on success).
 */
function moveNodeAddress($oldip, $ip, $interface, $serverAddr)
{
    if (!filter_var($oldip, FILTER_VALIDATE_IP)
        || !filter_var($ip, FILTER_VALIDATE_IP)
    ) {
        return [400, 'refused: both addresses must be IP addresses'];
    }
    // Loopback, link-local and other reserved ranges are never a storage
    // node's address. The same-machine gate admits 127.0.0.1 and ::1, so
    // without this a post to loopback would pass the arrival check below.
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE)) {
        return [400, "refused: $ip is a loopback or reserved address"];
    }
    // A dual-stack listener reports an IPv4 arrival as ::ffff:a.b.c.d.
    if (0 === stripos($serverAddr, '::ffff:')
        && filter_var(substr($serverAddr, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
    ) {
        $serverAddr = substr($serverAddr, 7);
    }
    if ($ip !== $serverAddr) {
        return [403, "refused: $ip is not the address this request arrived on"];
    }
    // A Linux interface name: at most 15 characters, none of them a shell or
    // SQL metacharacter. The consumers escape it; this keeps the stored
    // value an interface name.
    if ($interface !== ''
        && !preg_match('/^[A-Za-z0-9_.:@-]{1,15}$/', $interface)
    ) {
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
    foreach (Route::getList('storagenode', ['ip' => $oldip]) as $StorageNode) {
        $node = (new StorageNode($StorageNode->id))->set('ip', $ip);
        if ($interface !== '') {
            $node->set('interface', $interface);
        }
        // GH-2523: a refused save used to answer 200 like a move that landed.
        if (!$node->save()) {
            return [500, "failed: the node record at $oldip was not saved"];
        }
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
    if ((new StorageNodeManager())->exists($ip, '', 'ip')) {
        return [200, ''];
    }
    $groupIDs = array_map('intval', (array) Route::getIds('storagegroup', false));
    $groupID = FOGCore::minId($groupIDs);
    if ($groupID < 1) {
        return [409, 'refused: no storage group exists to put this node in'];
    }
    // Digits only: (int) would read "3abc" as group 3.
    $asked = (string) ($stripped['storagegroupID'] ?? '');
    if (ctype_digit($asked) && in_array((int) $asked, $groupIDs, true)) {
        $groupID = (int) $asked;
    }
    $saved = (new StorageNode())
        ->set('name', nodeRegistrationName($stripped['name'] ?? '', $ip))
        ->set('path', $stripped['path'] ?? '')
        ->set('ftppath', $stripped['ftppath'] ?? '')
        ->set('snapinpath', $stripped['snapinpath'] ?? '')
        ->set('sslpath', $stripped['sslpath'] ?? '')
        ->set('ip', $ip)
        ->set('maxClients', $stripped['maxClients'] ?? 10)
        ->set('user', $stripped['user'] ?? '')
        ->set('pass', $stripped['pass'] ?? '')
        ->set('interface', $stripped['interface'] ?? '')
        ->set('bandwidth', $stripped['bandwidth'] ?? 1)
        ->set('webroot', $stripped['webroot'] ?? '/')
        ->set('storagegroupID', $groupID)
        ->set('isEnabled', '1')
        ->save();
    if (!$saved) {
        // No posted value in the reason: $ip is not validated here, and a
        // '<' in the body reads to the installer as an interception.
        return [500, 'failed: the master did not save the new node record'];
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
 * Writes the installer's storage credentials to every node at $ip.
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
    foreach (Route::getList('storagenode', ['ip' => $ip]) as $StorageNode) {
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

$ip = $stripped['ip'] ?? '';
$user = $stripped['user'] ?? '';
$pass = $stripped['pass'] ?? '';
$result = null;
if (isset($_POST['newNode'])) {
    $result = registerNewNode($stripped);
} elseif (isset($_POST['nodePass'])) {
    // $ip, $user, $pass are already base64_decoded via the $stripped loop above.
    // Do NOT call base64_decode() again here.
    $result = updateNodeCredentials($ip, $user, $pass);
} elseif (isset($_POST['nodeIp'])) {
    $result = moveNodeAddress(
        $stripped['oldip'] ?? '',
        $ip,
        $stripped['interface'] ?? '',
        (string)($_SERVER['SERVER_ADDR'] ?? '')
    );
} elseif (isset($_POST['listGroups'])) {
    // Behind the same two gates as the writes above, and no wider.
    $result = listStorageGroups();
}
if (null !== $result) {
    // Silent on success, except the group list, which carries no '<': the
    // installer reads any '<' in the body as something else answering in
    // this file's place.
    [$status, $reason] = $result;
    http_response_code($status);
    echo $reason;
}
