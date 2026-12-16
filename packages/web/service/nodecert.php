<?php
/**
 * Issues web and code-signing certificates to registered storage nodes.
 *
 * PHP version 7.4+
 *
 * @category NodeCert
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGCore;
use FOG\Boot\FosTlsPin;
use FOG\Items\StorageNode;
use FOG\Net\NodeCertIssuer;
use FOG\Net\NodeIdentity;
use FOG\Router\Route;

/**
 * Issues web and code-signing certificates to registered storage nodes.
 *
 * A storage node used to generate its own independent, self-signed
 * "FOG Server CA" during installation, so a fleet of five nodes had six
 * unrelated CAs and no browser or client could be made to trust all of them
 * without being told about each one. This lets the master issue them instead,
 * from the Web CA everything already chains to.
 *
 * Why this lives under service/ and not maintenance/: the maintenance
 * directory holds command-line scripts the installer runs, and the web server
 * refuses every request to it. A request from another machine cannot reach it,
 * which is exactly what this is.
 *
 * How a node proves it is one. It already holds the fogstorage database
 * password -- that is how it reaches the master's database at all -- and the
 * master holds the same value in FOG_STORAGENODE_MYSQLPASS. The node signs its
 * request with it, so nothing new has to be distributed to make this work, and
 * the secret itself never crosses the wire. TLS is not load-bearing here: the
 * node bootstraps before it has a certificate anything would trust, so it
 * connects with verification off and the signature is what authenticates.
 *
 * What it will issue. The names come from THIS server's record of the node,
 * never from the request. A node cannot ask for a certificate covering the
 * master, or another node, or a name it does not own, because it is not asked
 * what names it wants -- the CSR supplies a public key and nothing else. The
 * CA's own name constraints then bound the result a second time.
 *
 * @category NodeCert
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
/*
 * A machine entry point: the caller is a booting NIC, FOS, the fog-client
 * or a storage node, none of which can present a credential. Declared per
 * file rather than inferred from the absence of one -- see
 * Authorization::_hasNoPrincipal() for what it licenses and why the
 * distinction matters.
 */
define('FOG_MACHINE_REQUEST', true);

require '../commons/base.inc.php';

header('Content-Type: application/json');

/**
 * Emit a JSON result and stop.
 *
 * @param int    $code    HTTP status code.
 * @param array  $payload Body to encode.
 *
 * @return void
 */
function nodecertRespond($code, $payload)
{
    http_response_code($code);
    echo json_encode($payload);
    exit;
}

$remoteIP = filter_input(INPUT_SERVER, 'REMOTE_ADDR');
$remoteIP = filter_var($remoteIP, FILTER_VALIDATE_IP) ? $remoteIP : '';

$type = filter_input(INPUT_POST, 'type');
$csrB64 = filter_input(INPUT_POST, 'csr');
$mac = filter_input(INPUT_POST, 'hmac');

// 'identity' (#2974) is not a certificate. The request carries a node's
// public key in the csr field (base64 of the PEM), and the master records it
// as the key the node signs its archive reports with (service/nodereport.php).
if (!in_array($type, ['web', 'signing', 'identity'], true)) {
    nodecertRespond(400, ['error' => 'unknown certificate type']);
}
if (!$csrB64 || !$mac || !$remoteIP) {
    nodecertRespond(400, ['error' => 'incomplete request']);
}

// The shared secret. Absent means this master has no storage node password
// configured, in which case there is nothing a node could have signed with and
// no request can be genuine.
$secret = FOGCore::getSetting('FOG_STORAGENODE_MYSQLPASS');
if (!$secret) {
    nodecertRespond(503, ['error' => 'node certificate issuance is not configured']);
}

// hash_equals, not ==. A timing-variable comparison on a MAC is the standard
// way this kind of endpoint is broken open one byte at a time.
$expect = hash_hmac('sha256', $type . "\n" . $csrB64, $secret);
if (!hash_equals($expect, (string) $mac)) {
    error_log(
        sprintf(
            'FOG nodecert: request from %s rejected, bad signature',
            $remoteIP
        )
    );
    nodecertRespond(403, ['error' => 'authentication failed']);
}

// Authenticated, but not yet authorized: holding the storage password proves
// membership of this FOG installation, not which node is calling. The source
// address decides that, and it must match a node this master already knows --
// which is why a node registers before it asks for a certificate.
//
// Route::getIds is the same lookup FOGBase::certDecrypt() uses to find the
// communication key, rather than a second way of asking the same question.
$nodeIds = Route::getIds('storagenode', ['ip' => $remoteIP], 'id');
// Every record at this address, kept for the pin below.
$allNodeIds = $nodeIds;
$node = count($nodeIds) > 0 ? new StorageNode(array_shift($nodeIds)) : null;
if (!$node || !$node->isValid()) {
    nodecertRespond(
        403,
        [
            'error' => sprintf(
                'no storage node is registered at %s -- register the node first',
                $remoteIP
            )
        ]
    );
}

// A node's report key (#2974). It rides on the authorization above and adds
// none: the storage password and the source address. The first key of a
// record is approved (trust on first use). A different key waits as pending
// until an admin approves it on the storage node page. The same key again
// changes nothing. Every record at this address gets the key, as it gets the
// web pin: one machine, one key.
if ('identity' === $type) {
    $pem = base64_decode($csrB64, true);
    $state = false === $pem ? '' : NodeIdentity::enroll($allNodeIds, $pem);
    if ('' === $state) {
        nodecertRespond(400, ['error' => 'the key is not an EC P-256 public key']);
    }
    error_log(
        sprintf(
            'FOG nodecert: report key of storage node %s is %s (%s)',
            $remoteIP,
            $state,
            substr(NodeIdentity::fingerprint($pem), 0, 16)
        )
    );
    // Signed like the certificate answers, so a node that ignores TLS can
    // tell who answered. The state and the key it is about are in the mac.
    $fingerprint = NodeIdentity::fingerprint($pem);
    nodecertRespond(
        200,
        [
            'identity' => $state,
            'fingerprint' => $fingerprint,
            'mac' => hash_hmac(
                'sha256',
                "nodecert-response\nidentity\n" . hash('sha256', $csrB64)
                . "\n" . $state . "\n" . $fingerprint,
                $secret
            ),
        ]
    );
}

$csr = base64_decode($csrB64, true);
if ($csr === false || strpos($csr, '-----BEGIN CERTIFICATE REQUEST-----') === false) {
    nodecertRespond(400, ['error' => 'malformed certificate request']);
}
// Parsed before it is written anywhere, so a request that is not a CSR at all
// never reaches the signing helper.
if (openssl_csr_get_public_key($csr) === false) {
    nodecertRespond(400, ['error' => 'certificate request does not carry a usable public key']);
}

// The names, built here from what this master knows. Deliberately NOT read
// from the CSR: openssl x509 -req ignores a request's extensions unless told
// to copy them, and this endpoint never tells it to, so the only names that
// can appear are the ones written below.
$names = [];
$names[] = (filter_var($remoteIP, FILTER_VALIDATE_IP) ? 'IP:' : 'DNS:') . $remoteIP;
$recorded = trim((string) $node->get('ip'));
if ($recorded && $recorded !== $remoteIP) {
    $names[] = (filter_var($recorded, FILTER_VALIDATE_IP) ? 'IP:' : 'DNS:') . $recorded;
}
// A DNS name is required -- see the note in fog-sign-node-cert about OpenSSL
// falling back to the subject CN when a certificate carries none. A node
// registered only by IP has no hostname on record, so derive one: reverse DNS
// first, then the node's own Name.
//
// The Name fallback is what the 409 below has always told admins to do, but
// until now nothing read that field -- only $node->get('ip') was consulted, so
// following the advice changed nothing and the request 409'd again. Taking the
// hint literally is the smaller fix: a lab or an air-gapped segment often has
// no PTR records at all, and requiring reverse DNS there means node
// certificates simply cannot be issued.
//
// Name is the fallback rather than the primary source because it is free text
// an admin can set to anything, where a PTR is at least asserted by whoever
// runs DNS. It is bounded twice regardless: FILTER_VALIDATE_DOMAIN here, and
// the issuing CA's own nameConstraints, which make fog-sign-node-cert reject a
// name outside its permitted subtrees rather than issue for it.
$haveDns = false;
foreach ($names as $entry) {
    if (strpos($entry, 'DNS:') === 0) {
        $haveDns = true;
        break;
    }
}
// The entry that came from reverse DNS, if one did. The signing helper can
// refuse exactly this name (it is outside the Web CA), and then the Name below
// is used instead.
$ptrEntry = null;
if (!$haveDns) {
    $ptr = gethostbyaddr($remoteIP);
    if ($ptr && $ptr !== $remoteIP && filter_var($ptr, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
        $ptrEntry = 'DNS:' . $ptr;
        $names[] = $ptrEntry;
        $haveDns = true;
    }
}

/**
 * The node's Name as a DNS entry, or null when it is not usable as one.
 *
 * @param string $nodeName The node's trimmed Name.
 *
 * @return string|null 'DNS:<name>' or null.
 */
function nodecertNameEntry($nodeName)
{
    // An IP literal is excluded explicitly, and is the case that matters: every
    // node registered by an installer older than the fix in
    // create_update_node.php is named after its own address. FILTER_VALIDATE_DOMAIN
    // accepts "10.0.0.5" as a hostname -- the labels are legal -- so without this
    // test the Name would go on to fog-sign-node-cert as DNS:10.0.0.5, which the
    // helper refuses before signing (exit 5) as outside the CA. This returns null
    // instead, and the caller answers 409 with the one instruction that fixes it.
    if ($nodeName
        && !filter_var($nodeName, FILTER_VALIDATE_IP)
        && filter_var($nodeName, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
    ) {
        return 'DNS:' . $nodeName;
    }
    return null;
}

$nodeName = trim((string) $node->get('name'));
if (!$haveDns) {
    // Deliberately not folded into the reverse DNS block above: a second IP SAN
    // from the recorded address would make a count()-based test read as "we
    // have a name" when every entry is still an address.
    $nameEntry = nodecertNameEntry($nodeName);
    if (null !== $nameEntry) {
        $names[] = $nameEntry;
    } else {
        nodecertRespond(
            409,
            [
                'error' => sprintf(
                    'this node has no resolvable hostname, and its Storage Node '
                    . 'name (%s) is not usable as one. Give it a PTR record in '
                    . 'DNS, or rename it to a hostname in Storage Management, '
                    . 'then retry.',
                    $nodeName === '' ? 'unset' : '"' . $nodeName . '"'
                )
            ]
        );
    }
}

$staging = FOG_BASE_DIR . DS . 'nodecert-staging';
if (!is_dir($staging) || !is_writable($staging)) {
    nodecertRespond(503, ['error' => 'node certificate issuance is not configured']);
}

// One helper run for one name list. A function because a refused reverse DNS
// name means a second run with the node's Name (NodeCertIssuer::issue).
$signNames = function ($names) use ($staging, $csr, $type) {
    // The id is the only caller-influenced value the helper sees, so it is
    // generated here rather than accepted, and in the exact shape the helper
    // validates.
    $reqid = bin2hex(openssl_random_pseudo_bytes(16));
    $csrfile = $staging . DS . $reqid . '.csr';
    $sanfile = $staging . DS . $reqid . '.san';
    $outfile = $staging . DS . $reqid . '.pem';
    $chainfile = $staging . DS . $reqid . '.chain';

    file_put_contents($csrfile, $csr);
    file_put_contents($sanfile, implode("\n", $names) . "\n");

    // Both arguments are quoted even though both were generated here rather
    // than received: $type is one of two literals and $reqid is hex from
    // openssl_random_pseudo_bytes. Quoting them anyway costs nothing and means
    // a later change that lets either become caller-influenced does not
    // silently become a shell injection. The helper re-validates both
    // regardless.
    $cmd = 'sudo -n '
        . escapeshellarg(rtrim(FOG_BASE_DIR, DS) . '/bin/fog-sign-node-cert')
        . ' ' . escapeshellarg($type)
        . ' ' . escapeshellarg($reqid) . ' 2>&1';
    $output = shell_exec($cmd);

    $leaf = file_exists($outfile) ? file_get_contents($outfile) : '';
    $chain = file_exists($chainfile) ? file_get_contents($chainfile) : '';
    foreach ([$csrfile, $sanfile, $outfile, $chainfile] as $tmp) {
        if (file_exists($tmp)) {
            unlink($tmp);
        }
    }
    return ['leaf' => $leaf, 'chain' => $chain, 'output' => $output];
};

$issued = NodeCertIssuer::issue(
    $signNames,
    $names,
    $ptrEntry,
    function () use ($nodeName) {
        return nodecertNameEntry($nodeName);
    },
    function ($line) {
        error_log($line);
    },
    $remoteIP
);
if (409 === $issued['code']) {
    nodecertRespond(409, ['error' => $issued['error']]);
}
$output = $issued['output'] ?? '';
if (200 !== $issued['code']) {
    error_log(
        sprintf(
            'FOG nodecert: request from %s failed: %s',
            $remoteIP,
            trim((string) $output)
        )
    );
    nodecertRespond(500, ['error' => trim((string) $output) ?: 'signing failed']);
}
$leaf = $issued['leaf'];
$chain = $issued['chain'];
// The names actually issued: the Name replaces a refused reverse DNS name.
$names = $issued['names'];

// Every issuance is recorded. A CA that signs without leaving a trail cannot
// answer the one question that matters after an incident: what did it sign.
// error_log rather than FOGBase::log, which is protected and takes a log
// level, a browser flag and an object this script does not have.
error_log(
    sprintf(
        'FOG nodecert: issued a %s certificate to storage node %s for %s',
        $type,
        $remoteIP,
        implode(', ', $names)
    )
);

// ADR 0046: FOS pins this node's web certificate key, so the master records
// the pin of the key it just certified. The CSR's key is the key the issued
// certificate carries. A code-signing certificate is never served over TLS,
// so only a web certificate sets it. Several records can share this machine
// and it serves one web certificate, so every record at its address (the
// match that authenticated it above) gets the pin.
if ('web' === $type) {
    FosTlsPin::saveForNodes(
        array_filter(
            array_map(
                function ($id) {
                    return new StorageNode($id);
                },
                $allNodeIds
            ),
            function ($record) {
                return $record->isValid();
            }
        ),
        $csr
    );
}

$root = BASEPATH . 'management' . DS . 'other' . DS . 'ca.cert.pem';
// The node asks with curl -k, so TLS does not tell it who answered. This mac
// does (#2916): the node recomputes it with the same shared secret and refuses
// an answer that does not match, before it writes the leaf and chain or
// anchors the chain's root. The prefix keeps it distinct from the request's
// HMAC; the CSR hash binds it to this request, so it cannot be replayed to
// another one. packages/pki/node-cert-request.sh (_nodeCertResponseOk)
// computes the same bytes.
$leaf = (string) $leaf;
$chain = (string) $chain;
$responseMac = hash_hmac(
    'sha256',
    "nodecert-response\n" . $type . "\n" . hash('sha256', $csrB64)
    . "\n" . $leaf . "\n" . $chain,
    $secret
);
nodecertRespond(
    200,
    [
        'leaf' => $leaf,
        'chain' => $chain,
        'root' => file_exists($root) ? file_get_contents($root) : '',
        'names' => $names,
        'mac' => $responseMac,
    ]
);
