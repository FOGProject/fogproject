<?php
/**
 * Base element for client services
 *
 * PHP version 7.4+
 *
 * @category FOGClient
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Client;

use FOG\Base\FOGBase;
use FOG\Base\FOGPage;
use FOG\Items\Host;
use FOG\Managers\HostManager;
use FOG\Router\Route;

/**
 * Base element for client services
 *
 * @category FOGClient
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
abstract class FOGClient extends FOGBase
{
    /**
     * Module associated shortname
     *
     * @var string
     */
    public $shortName;
    /**
     * Stores the string data to send
     *
     * @var string
     */
    protected $send;

    /**
     * Initialize the client items
     *
     * @param bool $service if the check is from service directory
     * @param bool $encoded if the data is base64 encoded
     * @param bool $hostnotrequired if the host object is required
     * @param bool $returnmacs if we should only return macs
     * @param bool $override if we are being overriden
     *
     * @return void|false|string
     * @throws Exception
     */
    public function __construct(
        bool $service = true,
        bool $encoded = false,
        bool $hostnotrequired = false,
        bool $returnmacs = false,
        bool $override = false
    ) {
        try {
            parent::__construct();
            global $sub;
            $method = 'json';
            self::getHostItem(
                $service,
                $encoded,
                $hostnotrequired,
                $returnmacs,
                $override
            );
            if (!self::$Host instanceof Host) {
                self::$Host = new Host(0);
            }
            if (self::$Host->isValid()) {
                // The client just spoke to us, so by definition the host is
                // up. Host::checkinFields() holds that rule and why: the
                // pingstatus reset and the peer address.
                //
                // hostLastCheckin rides the SAME update rather than getting
                // one of its own: this constructor runs on every module
                // request, so a second statement here would double the write
                // rate of the busiest query in the client protocol for a
                // value the first statement can carry for free.
                $update = [
                    'lastcheckin' => self::niceDate()->format('Y-m-d H:i:s')
                ] + Host::checkinFields();
                (new HostManager())->update(
                    ['id' => self::$Host->get('id')],
                    '',
                    $update
                );
            }
            $moduleid = filter_input(INPUT_POST, 'moduleid');
            if (!$moduleid) {
                $moduleid = filter_input(INPUT_GET, 'moduleid');
            }
            if ($moduleid) {
                $this->shortName = \Initiator::sanitizeItems(
                    $moduleid
                );
                switch ($this->shortName) {
                    case 'snapin':
                        $this->shortName = 'snapinclient';
                        break;
                }
            }
            $globalInfo = array_intersect_key(
                self::getGlobalModuleStatus(),
                [$this->shortName => '']
            );
            if (!(isset($globalInfo[$this->shortName])
                && $globalInfo[$this->shortName])
            ) {
                throw new \Exception('#!ng');
            }
            // RESOLVED, not host-direct -- see ServiceModule. A module a
            // group grants must let the client reach its endpoint, or the
            // grant is one the server honors and the gate refuses.
            $find = [
                'id' => self::$Host->resolvedModules(),
                'shortName' => $this->shortName
            ];
            $hostModInfo = Route::getIds(
                'module',
                $find,
                'shortName'
            );
            if (!in_array($this->shortName, $hostModInfo)) {
                if (!self::$Host->isValid()
                    && false === $hostnotrequired
                ) {
                    throw new \Exception('#!nh');
                }
            }
            $validClientBrowserFiles = [
                'jobs.php',
                'servicemodule-active.php',
                'snapins.checkin.php',
                'usertracking.report.php',
                'snapins.file.php',
                'register.php',
            ];
            $scriptCheck = basename(self::$scriptname);
            $new = (self::$json || self::$newService);
            if ($new && !in_array($scriptCheck, $validClientBrowserFiles)) {
                throw new \Exception(_('Not allowed here'));
            }
            $jsonSub = (!isset($sub) || $sub !== 'requestClientInfo');
            if ($jsonSub && self::$json) {
                $script = strtolower(self::$scriptname);
                $script = trim($script);
                $script = basename($script);
                if ($script !== 'jobs.php') {
                    throw new \Exception(
                        json_encode(
                            $this->{$method}()
                        )
                    );
                } else {
                    echo json_encode(
                        $this->{$method}()
                    );
                    exit;
                }
            }
            if (self::$json) {
                return json_encode(
                    $this->{$method}()
                );
            }
            $this->{$method}();
            $nonJsonEncode = [
                'autologout',
                'printerclient',
                'servicemodule',
            ];
            // Short name: matched against the bare module names above, which
            // decide whether this module answers JSON or a raw body.
            $lowclass = strtolower(
                self::shortName($this)
            );
            $this->send = trim($this->send);
            if (in_array($lowclass, $nonJsonEncode)) {
                throw new \Exception($this->send);
            }
            $this->sendData($this->send);
        } catch (\Exception $e) {
            global $json;
            global $newService;
            if (!$json && $newService) {
                echo $this->send;
                exit;
            }
            // Any other message is the answer of a module, or a refusal.
            $message = $e instanceof \PDOException
                ? FOGPage::errorSentence($e)
                : $e->getMessage();
            if (!self::$json) {
                return print $message;
            }
            $msg = preg_replace('/^#!?/', '', $message);
            $message = json_encode(
                ['error' => $msg]
            );
            $jsonSub = (!isset($sub) || $sub !== 'requestClientInfo');
            if ($jsonSub && self::$json) {
                $sent = $this->sendData($message);
                // sendData() exits on every path it can actually print on.
                // It *returns* when it could not -- an invalid host, so
                // nothing to encrypt for -- and this is a constructor, so a
                // returned body goes nowhere and the client gets 200 with
                // Content-Length: 0. A silent empty 200 is unreadable to the
                // client and invisible in the logs; print the error instead.
                // See issue #1725, where it hid a failed registration.
                echo is_array($sent) ? json_encode($sent) : $message;
                exit;
            }
            // Only reachable as the requestClientInfo path, which is the
            // one caller that must NOT exit: FOGPage::requestClientInfo()
            // constructs a client inside ob_start()/ob_end_clean() and keeps
            // going, so exiting here would truncate the combined check-in.
            return $message;
        }
    }
}
