<?php
/**
 * The group master as the source of a node's image pull.
 *
 * PHP version 7.4+
 *
 * @category ImagePullNodeSource
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Service;

use FOG\Items\NodeAddress;
use FOG\Items\StorageNode;
use FOG\Net\ContentEndpoint;
use FOG\Net\ContentToken;
use FOG\Net\NodeIdentity;
use FOG\Util\ImageIntegrity;

/**
 * The source of ADR 0046, step 2: a storage node pulls an image of its group
 * from the group's master. Every request carries the node's HMAC and goes out
 * from the node's registered address, or from its replication address when the
 * master has one too (ADR 0076). The results are the node's imageVerifications
 * row.
 *
 * @category ImagePullNodeSource
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImagePullNodeSource implements ImagePullSource
{
    /**
     * How long a reason why the replication network is not used stays out of
     * the log, in seconds.
     *
     * @var int
     */
    const LOG_AGAIN_SECONDS = 86400;
    /**
     * When such a reason was logged: "node ID|reason" => Unix time. Static,
     * because each pass and each image build new objects.
     *
     * @var array
     */
    private static $_loggedAt = [];
    /**
     * The record that pulls.
     *
     * @var object
     */
    private $_node;
    /**
     * The group's master (StorageNode::groupMasterRow()).
     *
     * @var array
     */
    private $_master;
    /**
     * The image.
     *
     * @var int
     */
    private $_imageID;
    /**
     * The seams ImagePull hands over: now(), secret(), eligible(nodeID,
     * imageID), record(imageID, nodeID, values) and log(line). They are
     * ImagePull's own methods, so a test replaces them there.
     *
     * @var array
     */
    private $_seams;
    /**
     * The replication addresses this image uses: master and node. [] for the
     * normal network, null before the first request.
     *
     * @var array|null
     */
    private $_replication = null;
    /**
     * Whether the rest of the image may use the normal network when no
     * connection can be made on the replication network.
     *
     * @var bool
     */
    private $_mayFallBack = false;
    /** @var string why the pull may use no network, when _findReplication() gave null */
    private $_noNetwork = '';

    /** @var callable|null */
    private $_receiverIsCurrent = null;

    /** Check the receiver placement after the live eligibility check. */
    public function setReceiverCheck(callable $isCurrent): void
    {
        $this->_receiverIsCurrent = $isCurrent;
    }
    /**
     * Whether the pull still writes to the image's selected pool. A pool that
     * cannot be read now is a no: a throw would end the pass for every image.
     * A database error is a no too (a PDOException is a RuntimeException).
     *
     * @return bool
     */
    private function _receiverCurrent(): bool
    {
        if (null === $this->_receiverIsCurrent) {
            return true;
        }
        try {
            return (bool)($this->_receiverIsCurrent)();
        } catch (\RuntimeException $error) {
            return false;
        }
    }
    /**
     * Builds the source of one image.
     *
     * @param object $node    The record that pulls.
     * @param array  $master  The group's master.
     * @param int    $imageID The image.
     * @param array  $seams   now, secret, eligible, record, log: callables.
     */
    public function __construct($node, array $master, int $imageID, array $seams)
    {
        $this->_node = $node;
        $this->_master = $master;
        $this->_imageID = $imageID;
        $this->_seams = $seams;
    }
    /**
     * The record of the group's master.
     *
     * @return int
     */
    public function masterID(): int
    {
        return (int)$this->_master['ngmID'];
    }
    /**
     * One signed request to the master's content.php, on the replication
     * network when both nodes have an address of one family there.
     *
     * When no connection can be made there, and the node may fall back, the
     * request goes once more over the normal network, as the rest of the
     * image does. An answer of the master, a wrong certificate and a cut
     * never fall back.
     *
     * @param string   $op     manifest, file, index or probe.
     * @param string   $path   The file path; '' for the manifest.
     * @param callable $onBody fn(string $chunk, int $status): bool.
     * @param array    $extra  More curl options, such as CURLOPT_RANGE.
     *
     * @return array status, error, errno, headers, connected
     */
    public function request(string $op, string $path, callable $onBody, array $extra = []): array
    {
        if (null === $this->_replication) {
            $this->_replication = $this->_findReplication();
        }
        if (null === $this->_replication) {
            // Nothing is sent. The next request reads the settings again.
            return [
                'status' => 0,
                'error' => $this->_noNetwork,
                'errno' => 0,
                'headers' => [],
                'connected' => false
            ];
        }
        $answer = $this->_send($op, $path, $onBody, $extra, $this->_replication);
        if ([] === $this->_replication
            || $answer['connected']
            || !in_array(
                $answer['errno'],
                [CURLE_COULDNT_CONNECT, ImagePull::CURL_BIND_FAILED, CURLE_OPERATION_TIMEOUTED],
                true
            )
        ) {
            return $answer;
        }
        if (!$this->_mayFallBack) {
            // The failure of the image names the network, not only an address.
            $answer['error'] = sprintf(_('no connection on the replication network: %s'), $answer['error']);
            return $answer;
        }
        ($this->_seams['log'])(
            sprintf(
                _('Storage node %1$s: no connection to the master at %2$s on the replication network (%3$s). The rest of this image uses the normal network.'),
                $this->_nodeName(),
                $this->_replication['master'],
                addcslashes($answer['error'], "\0..\37\177")
            )
        );
        $this->_replication = [];
        return $this->_send($op, $path, $onBody, $extra, []);
    }
    /**
     * The name of the node that pulls, for a log line.
     *
     * @return string
     */
    private function _nodeName(): string
    {
        return addcslashes((string)$this->_node->name, "\0..\37\177");
    }
    /**
     * The addresses of the two nodes on the replication network. When only the
     * node that pulls has one that it can use, the log says why once a day.
     *
     * @return array|null master and node; [] for the normal network; null when
     *                    no network may be used: $_noNetwork says why
     */
    private function _findReplication(): ?array
    {
        $nodeID = (int)$this->_node->id;
        $masterID = (int)$this->_master['ngmID'];
        $settings = StorageNode::replicationSettings([$nodeID, $masterID]);
        if (null === $settings) {
            $this->_noNetwork = _('the replication settings of the storage nodes could not be read from the database, so no network was used');
            return null;
        }
        $node = $settings[$nodeID]['ip'] ?? '';
        $master = $settings[$masterID]['ip'] ?? '';
        if ('' === $node) {
            return [];
        }
        $mayFallBack = $settings[$nodeID]['fallback'];
        if ('' === $master) {
            return $this->_withoutPair(
                $mayFallBack,
                'no master address',
                _('Storage node %s has a replication address, but the master of its storage group has none.')
            );
        }
        if (NodeAddress::familyOf($node) !== NodeAddress::familyOf($master)) {
            return $this->_withoutPair(
                $mayFallBack,
                'two families',
                _('The replication addresses of storage node %s and of the master of its storage group are not both IPv4 or both IPv6.')
            );
        }
        $this->_mayFallBack = $mayFallBack;
        return ['master' => $master, 'node' => $node];
    }
    /**
     * The network of a node that has a replication address, when the two nodes
     * cannot use it. Only the setting of the node allows the normal one.
     *
     * @param bool   $mayFallBack Whether the node may use the normal network.
     * @param string $reason      The reason, for the memo of the log.
     * @param string $format      The translated reason, with %s for the node.
     *
     * @return array|null [] for the normal network; null when no network is allowed
     */
    private function _withoutPair(bool $mayFallBack, string $reason, string $format): ?array
    {
        if ($mayFallBack) {
            $this->_logDaily($reason, $format . ' ' . _('The pull uses the normal network.'));
            return [];
        }
        $this->_noNetwork = sprintf($format, $this->_nodeName())
            . ' ' . _('The fallback to the normal network is off, so nothing was copied.');
        return null;
    }
    /**
     * Logs why the replication network is not used, once in
     * LOG_AGAIN_SECONDS for each node and reason.
     *
     * @param string $reason The reason, for the memo.
     * @param string $format The translated line, with %s for the node name.
     *
     * @return void
     */
    private function _logDaily(string $reason, string $format): void
    {
        $now = (int)($this->_seams['now'])();
        $key = (int)$this->_node->id . '|' . $reason;
        // abs(): a clock that was set back does not silence the line.
        if (isset(self::$_loggedAt[$key]) && abs($now - self::$_loggedAt[$key]) < self::LOG_AGAIN_SECONDS) {
            return;
        }
        self::$_loggedAt[$key] = $now;
        ($this->_seams['log'])(sprintf($format, $this->_nodeName()));
    }
    /**
     * Sends one request over one network. The MAC is made just before the
     * request is sent.
     *
     * @param string   $op          manifest, file, index or probe.
     * @param string   $path        The file path; '' for the manifest.
     * @param callable $onBody      fn(string $chunk, int $status): bool.
     * @param array    $extra       More curl options, such as CURLOPT_RANGE.
     * @param array    $replication master and node: their addresses on the
     *                              replication network; [] for the normal one.
     *
     * @return array status, error, errno, headers, connected
     */
    private function _send(string $op, string $path, callable $onBody, array $extra, array $replication): array
    {
        $master = $this->_master;
        $query = [
            'op' => $op,
            'imageid' => (string)$this->_imageID,
            'nodeid' => (string)(int)$master['ngmID']
        ];
        if ('manifest' !== $op) {
            $query['path'] = $path;
        }
        $url = ContentToken::urlFor(
            $replication['master'] ?? trim((string)$master['ngmHostname']),
            (string)$master['ngmWebroot']
        ) . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $time = (string)($this->_seams['now'])();
        $id = (string)(int)$this->_node->id;
        // The master answers 403 to a source address that it does not accept
        // for this record (ContentEndpoint::_nodeRequest()). So the source
        // address is always named, also on a node with more than one.
        $sourceIP = $replication['node'] ?? trim((string)$this->_node->ip);
        $headers = [
            'X-FOG-Node-Id: ' . $id,
            'X-FOG-Node-Time: ' . $time
        ];
        // The pull is signed with this node's own report key (#2998, ADR
        // 0063): the serving side checks it against the key of this record.
        $sig = NodeIdentity::signText(
            NodeIdentity::keyFile(),
            ContentEndpoint::nodeText($op, $query['imageid'], $query['nodeid'], $path, $id, $time)
        );
        if (null !== $sig) {
            $headers[] = 'X-FOG-Node-Sig: ' . $sig;
        }
        // The old shared-secret MAC goes along when this install has the
        // secret (the main server only), for a serving main server that does
        // not know the key of this record yet. A storage node has none.
        $secret = (string)($this->_seams['secret'])();
        if ('' !== $secret) {
            $headers[] = 'X-FOG-Node-Mac: ' . ContentEndpoint::nodeMac(
                $secret,
                $op,
                $query['imageid'],
                $query['nodeid'],
                $path,
                $id,
                $time
            );
        }
        $options = [
            CURLOPT_PINNEDPUBLICKEY => 'sha256//' . trim((string)$master['ngmTlsPin']),
            // The pin is the check (ADR 0046): a node's certificate is
            // signed by the installer's CA, which no CA bundle carries.
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_CONNECTTIMEOUT => ImagePull::CONNECT_TIMEOUT,
            CURLOPT_LOW_SPEED_LIMIT => ImagePull::LOW_SPEED_LIMIT,
            CURLOPT_LOW_SPEED_TIME => ImagePull::LOW_SPEED_TIME,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_INTERFACE => $sourceIP,
            CURLOPT_HTTPHEADER => $headers
        ] + $extra;
        $answer = ImagePull::fetch($url, $options, $onBody);
        $error = (string)($answer['error'] ?? '');
        // curl cannot bind: the source address is not on this machine.
        // The reason stays untranslated, as curl's own errors do: it goes
        // inside one translated sentence of ImagePull's request messages.
        if (ImagePull::CURL_BIND_FAILED === (int)($answer['errno'] ?? 0)) {
            $error = sprintf(
                'cannot send from %1$s, the %2$s address of this node, because it is not an address of this machine (%3$s)',
                addcslashes($sourceIP, "\0..\37\177"),
                [] === $replication ? 'registered' : 'replication',
                $error
            );
        }
        return [
            'status' => (int)($answer['status'] ?? 0),
            'error' => $error,
            'errno' => (int)($answer['errno'] ?? 0),
            'headers' => (array)($answer['headers'] ?? []),
            'connected' => (bool)($answer['connected'] ?? true)
        ];
    }
    /**
     * The master signs nothing over the manifest, so nothing is checked.
     *
     * @param string $body The manifest body.
     *
     * @return string|null null
     */
    public function checkManifest(string $body): ?string
    {
        return null;
    }
    /**
     * Whether the node pulls the image now (StorageNode::pullEligible()).
     *
     * @return bool
     */
    public function eligible(): bool
    {
        return (bool)($this->_seams['eligible'])((int)$this->_node->id, $this->_imageID);
    }
    /**
     * A node holds copies of the master: the pull replaces what is there.
     *
     * @return bool false
     */
    public function keepsLocalFiles(): bool
    {
        return false;
    }
    /**
     * Never called: keepsLocalFiles() is false.
     *
     * @return void
     */
    public function foundLocalFiles(): void
    {
    }
    /**
     * Nothing to write here: the log has the reason. The row of the node keeps
     * its last result, or has the refusal of ImagePull::showRefused().
     *
     * @param string $message Why, one line.
     *
     * @return void
     */
    public function waiting(string $message): void
    {
    }
    /**
     * A node copies the master's files of the same image, so there is no
     * index from another server to check.
     *
     * @return array|null null
     */
    public function wimEdition(): ?array
    {
        return null;
    }
    /**
     * The step-2 gate (ADR 0055 D8, amended): no disable and no task check.
     * The node's row says the files are moving.
     *
     * @param bool $changes True when the move changes the image folder.
     *
     * @return bool false when the image is not eligible any more, such as
     *              when FOG changes its engine (#3643)
     */
    public function beforeMove(bool $changes): bool
    {
        // The state is read again before anything is written: FOG deletes the
        // files of an image whose engine it changes, and no file may come in
        // (#3806). A read that fails is not eligible, so it refuses too.
        if (!$this->eligible() || !$this->_receiverCurrent()) {
            return false;
        }
        // Nothing to move and nothing to delete: no row.
        if ($changes) {
            ($this->_seams['record'])(
                $this->_imageID,
                (int)$this->_node->id,
                ['state' => ImageIntegrity::PULLING, 'lastAttempt' => ImagePull::storageNow()]
            );
        }
        return true;
    }
    /**
     * Records Verified at the manifest's generation.
     *
     * @param int   $generation The manifest's generation.
     * @param array $files      The manifest files; unused.
     * @param array $stats      started, readAt.
     *
     * @return string done, or stopped
     */
    public function done(int $generation, array $files, array $stats): string
    {
        if (!$this->eligible() || !$this->_receiverCurrent()) {
            return 'stopped';
        }
        ($this->_seams['record'])(
            $this->_imageID,
            (int)$this->_node->id,
            ImagePull::verifiedValues(
                $generation,
                (int)$stats['started'],
                (int)($this->_seams['now'])(),
                $stats['readAt'] ?? null
            )
        );
        return 'done';
    }
    /**
     * Records Failed, while the image is still eligible.
     *
     * @param string $message    Why, one line.
     * @param int    $generation The generation.
     * @param int    $started    When the image started.
     *
     * @return string failed, or stopped
     */
    public function failed(string $message, int $generation, int $started): string
    {
        return $this->_fail('failed', $message, $generation, $started);
    }
    /**
     * Records Failed with the message of a cut: step 2 writes the same row,
     * and the result differs so the staged files stay.
     *
     * @param string $message    Why, one line.
     * @param int    $generation The generation.
     * @param int    $started    When the image started.
     *
     * @return string cut, or stopped
     */
    public function cut(string $message, int $generation, int $started): string
    {
        return $this->_fail('cut', $message, $generation, $started);
    }
    /**
     * The node pull keeps its Failed row text on a cut.
     *
     * @return bool false
     */
    public function pausesOnCut(): bool
    {
        return false;
    }
    /**
     * The one Failed row.
     *
     * @param string $result     failed or cut.
     * @param string $message    Why, one line.
     * @param int    $generation The generation.
     * @param int    $started    When the image started.
     *
     * @return string $result, or stopped
     */
    private function _fail(string $result, string $message, int $generation, int $started): string
    {
        if (!$this->eligible() || !$this->_receiverCurrent()) {
            return 'stopped';
        }
        ($this->_seams['record'])(
            $this->_imageID,
            (int)$this->_node->id,
            [
                'generation' => $generation,
                'state' => ImageIntegrity::FAILED,
                'lastAttempt' => ImagePull::storageNow(),
                'duration' => max(0, (int)($this->_seams['now'])() - $started),
                'failures' => ImageIntegrity::encodeFailures([]),
                'message' => mb_substr($message, 0, 1000)
            ]
        );
        return $result;
    }
}
