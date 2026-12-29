<?php
/**
 * Presents server information when clicked.
 *
 * PHP version 7.4+
 *
 * @category ServerInfo
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Pages;

use FOG\Base\FOGPage;
use FOG\Items\MACAddress;
use FOG\Items\StorageNode;
use FOG\Util\VersionLabel;

/**
 * Presents server information when clicked.
 *
 * @category ServerInfo
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ServerInfo extends FOGPage
{
    /**
     * The node this works off of.
     *
     * @var string
     */
    public $node = 'hwinfo';
    /**
     * Initializes the server information.
     *
     * @param string $name The name this initializes with.
     *
     * @return void
     */
    public function __construct($name = '')
    {
        $this->name = _('Hardware Information');
        parent::__construct($this->name);
        global $id;
        $this->obj = new StorageNode($id);
    }
    /**
     * The index page.
     *
     * @return void
     */
    public function index(...$args)
    {
        $this->title = _('Server Information');
        if (!$this->obj->isValid()) {
            $this->_messageCard(_('Invalid Server Information!'));
            return;
        }
        $answer = '';
        if ($this->obj->get('online')) {
            $url = sprintf(
                '%s://%s/%s/status/hw.php',
                self::$httpproto,
                // Bracket an IPv6 literal: URL host part.
                self::urlHost($this->obj->get('ip')),
                self::webrootPath($this->obj->get('webroot'))
            );
            $ret = self::$FOGURLRequests->process($url);
            $answer = is_string($ret[0] ?? null) ? trim($ret[0]) : '';
        }
        if ('' === $answer) {
            $this->_messageCard(_('Server appears to be offline or unavailable!'));
            return;
        }
        $answer = json_decode($answer);
        if (!is_object($answer)) {
            // For example the HTML error page of a web server.
            $this->_messageCard(_('Invalid Server Information!'));
            return;
        }
        $this->_serverCard($answer);
        $this->_interfacesCard($answer->nic ?? []);
    }
    /**
     * The one card of a node that gives no information.
     *
     * @param string $message What to tell the user.
     *
     * @return void
     */
    private function _messageCard(string $message)
    {
        echo '<div class="card card-warning card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . $this->title . '</h4>';
        echo '</div>';
        echo '<div class="card-body">' . $message . '</div>';
        echo '</div>';
    }
    /**
     * The facts of the server: names on the left, hardware on the right.
     *
     * @param object $answer The answer of the node.
     *
     * @return void
     */
    private function _serverCard(object $answer)
    {
        $general = static function (string $key) use ($answer): ?string {
            return self::_text($answer->general->$key ?? null);
        };
        $filesys = static function (string $key) use ($answer): ?string {
            return self::_text($answer->filesys->$key ?? null);
        };
        // A node on an older release sends no commit. Its full number is then
        // the only thing that names its build.
        $commit = $general('fogcommit');
        $version = null === $commit
            ? \Initiator::e($general('fogversion'))
            : VersionLabel::html(
                (string)$general('fogversion'),
                (string)$general('fogchannel'),
                $commit,
                (string)$general('fogcommittime')
            );
        // "Up: 3 days 4 hrs 5 mins Load: 0.10, 0.20, 0.30"
        $uptime = explode(' Load: ', (string)$general('uptimeload'), 2);
        if (isset($uptime[1])) {
            $uptime[0] = preg_replace('/\AUp: /', '', $uptime[0]);
        }
        $left = [
            _('Storage Node') => \Initiator::e($this->obj->get('name')),
            _('FOG Version') => $version,
            _('Hostname') => \Initiator::e($general('hostname')),
            _('IP') => \Initiator::e(self::resolveHostname($this->obj->get('ip'))),
            _('Kernel') => \Initiator::e($general('kernel')),
            _('Uptime') => \Initiator::e($uptime[0])
        ];
        if (isset($uptime[1])) {
            $left[_('Load')] = \Initiator::e($uptime[1]);
        }
        $right = [
            _('Processor') => \Initiator::e(
                self::_processor(
                    (string)$general('cpumodel'),
                    (string)$general('cpucount'),
                    (string)$general('cpuspeed'),
                    (string)$general('cpucache'),
                    (string)$general('cputype')
                )
            ),
            _('Memory') => self::_usageText(
                (string)$general('usedmem'),
                (string)$general('totmem'),
                (string)$general('freemem')
            ) . self::_usageBar(
                _('Memory usage'),
                $general('usedmembytes'),
                $general('totmembytes'),
                // High use of memory is normal: Linux keeps files in it.
                false
            ),
            _('Disk') => self::_usageText(
                (string)$filesys('usedspace'),
                (string)$filesys('totalspace'),
                (string)$filesys('freespace')
            ) . self::_usageBar(
                _('Disk usage'),
                $filesys('usedbytes'),
                $filesys('totalbytes'),
                true
            )
        ];
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . $this->title . '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        echo '<div class="row">';
        foreach ([$left, $right] as $facts) {
            // A plain dl: the style sheet of FOG puts each value beside its label.
            echo '<div class="col-lg-6"><dl class="mb-0">';
            foreach ($facts as $label => $html) {
                echo '<dt>' . $label . '</dt>';
                echo '<dd>' . $html . '</dd>';
            }
            echo '</dl></div>';
        }
        echo '</div>';
        echo '</div>';
        echo '</div>';
    }
    /**
     * The table of the network interfaces. fog.hwinfo.list.js draws the rows.
     *
     * @param mixed $nics The interfaces of the answer: name => values, and the
     *                    values are "name$$received$$sent$$errors$$dropped$$MAC".
     *
     * @return void
     */
    private function _interfacesCard($nics)
    {
        $rows = [];
        foreach ((array)$nics as $values) {
            $parts = array_map('trim', explode('$$', (string)self::_text($values)));
            if (count($parts) < 5) {
                continue;
            }
            list($name, $received, $sent, $errors, $dropped) = $parts;
            // An older node sends no MAC. The vendor comes from the table of
            // this server, because a node can have none.
            $mac = $parts[5] ?? '';
            $receivedNumber = self::_number($received);
            $sentNumber = self::_number($sent);
            $rows[] = [
                'name' => $name,
                'mac' => $mac,
                'vendor' => '' === $mac ? '' : MACAddress::getVendor($mac),
                'received' => null === $receivedNumber ? $received : self::formatByteSize($receivedNumber),
                'receivedNumber' => $receivedNumber,
                'sent' => null === $sentNumber ? $sent : self::formatByteSize($sentNumber),
                'sentNumber' => $sentNumber,
                'errors' => $errors,
                'errorsNumber' => self::_number($errors),
                'dropped' => $dropped,
                'droppedNumber' => self::_number($dropped)
            ];
        }
        echo '<div class="card card-primary card-outline">';
        echo '<div class="card-header">';
        echo '<h4 class="card-title">' . _('Network Interfaces') . '</h4>';
        echo '</div>';
        echo '<div class="card-body">';
        // JSON_HEX_AMP: e() keeps an entity that is there already, so a value
        // with "&quot;" in it would end its JSON text.
        echo '<table id="hwinfo-nic-table" class="table table-bordered table-striped" data-rows="'
            . \Initiator::e((string)json_encode($rows, JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE))
            . '" data-empty="'
            . \Initiator::e(_('This server reported no network interfaces.'))
            . '"><thead><tr>';
        foreach (
            [
                _('Interface'),
                _('MAC Address'),
                _('Received'),
                _('Sent'),
                _('Errors'),
                _('Dropped')
            ] as $heading
        ) {
            echo '<th>' . $heading . '</th>';
        }
        echo '</tr></thead><tbody></tbody></table>';
        echo '</div>';
        echo '</div>';
    }
    /**
     * One value of the answer as trimmed text. The node can send anything.
     *
     * @param mixed $value The value.
     *
     * @return string|null Null when it is missing, or is no text and no number.
     */
    private static function _text($value): ?string
    {
        return is_string($value) || is_int($value) || is_float($value)
            ? trim((string)$value)
            : null;
    }
    /**
     * A text of the answer as a number.
     *
     * @param string|null $text The text.
     *
     * @return float|null Null when it is no number, or one that is too large.
     */
    private static function _number(?string $text): ?float
    {
        return is_numeric($text) && is_finite((float)$text) ? (float)$text : null;
    }
    /**
     * The processor in one line, without the parts that have no value.
     *
     * @param string $model The model.
     * @param string $count How many the server has.
     * @param string $speed The speed in MHz.
     * @param string $cache The size of the cache.
     * @param string $type  The vendor.
     *
     * @return string
     */
    private static function _processor(
        string $model,
        string $count,
        string $speed,
        string $cache,
        string $type
    ): string {
        return implode(' · ', array_filter([
            $model,
            '' === $count ? '' : sprintf(ngettext('%s CPU', '%s CPUs', (int)$count), $count),
            // A machine that is not x86 can send another text here.
            is_numeric($speed) ? $speed . ' MHz' : $speed,
            '' === $cache ? '' : sprintf(_('%s cache'), $cache),
            $type
        ], static function (string $part): bool {
            return '' !== $part;
        }));
    }
    /**
     * The sizes of the memory or the disk, as the node wrote them.
     *
     * @param string $used  The used size.
     * @param string $total The total size.
     * @param string $free  The free size.
     *
     * @return string HTML
     */
    private static function _usageText(string $used, string $total, string $free): string
    {
        if ('' !== $used && '' !== $total && '' !== $free) {
            return \Initiator::e(sprintf(_('%1$s used of %2$s, %3$s free'), $used, $total, $free));
        }
        return \Initiator::e(implode(', ', array_filter([
            '' === $used ? '' : sprintf(_('%s used'), $used),
            '' === $total ? '' : sprintf(_('%s total'), $total),
            '' === $free ? '' : sprintf(_('%s free'), $free)
        ])));
    }
    /**
     * The bar of the used part.
     *
     * @param string      $label    What the bar shows, for a screen reader.
     * @param string|null $used     The used bytes.
     * @param string|null $total    The total bytes.
     * @param bool        $warnHigh Whether a high use has another color.
     *
     * @return string HTML. Empty when the node sent no usable number.
     */
    private static function _usageBar(string $label, ?string $used, ?string $total, bool $warnHigh): string
    {
        $used = self::_number($used);
        $total = self::_number($total);
        if (null === $used || null === $total || $total <= 0) {
            return '';
        }
        $percent = (int)max(0, min(100, floor($used * 100 / $total)));
        $color = 'primary';
        if ($warnHigh) {
            $color = $percent >= 90 ? 'danger' : ($percent >= 75 ? 'warning' : 'success');
        }
        return '<div class="progress" role="progressbar" aria-label="' . \Initiator::e($label)
            . '" aria-valuenow="' . $percent . '" aria-valuemin="0" aria-valuemax="100">'
            . '<div class="progress-bar bg-' . $color . '" style="width: ' . $percent . '%"></div></div>';
    }
}
