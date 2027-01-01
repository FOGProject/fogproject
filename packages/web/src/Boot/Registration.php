<?php
/**
 * Performs host registration
 *
 * PHP version 7.4+
 *
 * @category Registration
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Boot;

use FOG\Agent\MachineIdentity;
use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Auth\LoginRateLimit;
use FOG\Base\FOGBase;
use FOG\Base\FOGPage;
use FOG\Base\SmbiosIdentity;
use FOG\Db\PDODB;
use FOG\Exception\DuplicateKey;
use FOG\Exception\MacTie;
use FOG\Items\BootPin;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\Inventory;
use FOG\Items\MACAddress;
use FOG\Items\RegProfile;
use FOG\Items\TaskType;
use FOG\Items\User;
use FOG\Managers\HostManager;
use FOG\Managers\NetworkScopeManager;
use FOG\Net\NetworkScopes;
use FOG\Router\Route;
use FOG\Util\WimEdition;

/**
 * Performs host registration
 *
 * @category Registration
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Registration extends FOGBase
{
    /**
     * The MACs to register with.
     *
     * @var array
     */
    protected $MACs = [];

    // Inventory, enrollment and a retry normally finish in one boot.
    private const SB_REGISTRATION_MINUTES = 15;

    private bool $_registrationAccepted = false;
    /**
     * The host's primary mac.
     *
     * @var string
     */
    protected $PriMAC;
    /**
     * The simplified mac as a name
     *
     * @var string
     */
    protected $macsimple;
    /**
     * The firmware fields of a machine that register mode registers as new
     * on a MAC another host owns (SmbiosIdentity 'new'), or null.
     * They are stored on the new host, so the firmware finds it from then on.
     *
     * @var array|null
     */
    private $_newMachine = null;
    /**
     * The host description if needed.
     *
     * @var string
     */
    protected $description;
    /**
     * The account that the posted FOG login signed in to, checked once per
     * request. Not valid when the login is refused.
     *
     * A full registration that asks for both domain join and imaging needs
     * the answer twice. Each passwordValidate() call writes its own sign-in
     * audit row and binds once more to an external directory, so one
     * attempt must not count as two.
     *
     * @var User|null
     */
    private static $_registrant = null;
    /**
     * Lowest number the fallback path of _claimSysNumber() may hand out next.
     *
     * Request-local and never stored: it only keeps the fallback's numbers
     * rising within one registration, so the name loop ends.
     *
     * @var int
     */
    private static $_sysNumberFloor = 0;
    /**
     * Initialize the registration class.
     *
     * @param bool $check to check if exists.
     *
     * @return void
     */
    public function __construct($check = false)
    {
        parent::__construct();
        if (!self::getSetting('FOG_REGISTRATION_ENABLED')) {
            return;
        }
        if (!$check) {
            // No host until one is made or found below.
            self::_nameHost('none');
        }
        $completion = filter_input(INPUT_POST, 'regcomplete');
        if (!$check && '1' === filter_input(INPUT_POST, 'regsbnonce')) {
            header('Cache-Control: no-store');
        }
        $settled = false;
        try {
            try {
                $this->MACs = self::getHostItem(
                    false,
                    true,
                    true,
                    true,
                    false,
                    false,
                    true
                );
            } catch (MacTie $tie) {
                if (null !== $completion && $tie->additional) {
                    // A completion makes no host and moves no MAC. Its own
                    // rules find the host that the nonce belongs to, also a
                    // new one with a generated MAC on shared adapters.
                    $this->MACs = $tie->macs;
                } else {
                    $answer = $this->_macTieAnswer($tie, (bool)$check);
                    if ('' !== $answer) {
                        throw new \Exception($answer);
                    }
                    // The MACs that hosts have stay with them.
                    $this->MACs = $tie->free;
                    $settled = true;
                    if ($tie->proven) {
                        $this->_newMachine = self::smbiosFromRequest();
                    }
                }
            }
            $this->PriMAC = array_shift($this->MACs);
            /** @var Host|null $host */
            $host = self::$Host;
            if ($host && $host->isMaintenanceOnly()) {
                // The catch below prints this for the technician, and
                // ##refused for the completion protocol.
                throw new \Exception(
                    _('This computer is reserved for firmware maintenance. Register it when the reservation ends.')
                );
            }
            if (null !== $completion) {
                echo !$check && 'sb-v1' === $completion
                    ? $this->_completeSecureBootRegistration()
                    : '##refused';
                return;
            }
            // A settled tie is a new computer. regExists() would ask the
            // hardware again, and could attach the free MACs to its host.
            if ($settled) {
                if (!$this->PriMAC) {
                    $this->_useSyntheticMac(self::smbiosFromRequest());
                }
                if ($check) {
                    throw new \Exception('#!ok');
                }
            } elseif ($this->regExists($check)) {
                throw new \Exception();
            }
            $this->macsimple = strtolower(
                str_replace(
                    [':', '-'],
                    '',
                    $this->PriMAC
                )
            );
            $this->description = sprintf(
                '%s %s',
                _('Created by FOG Reg on'),
                self::formatTime('now', self::displayFormat('datetime-short'))
            );
            // The header goes in BEFORE the host is created, so the
            // create's own auditChange rows have something to attach to --
            // a registration is the one machine path where the whole
            // starting configuration of a new object is worth reading back.
            // identify() fills in the id and name once the INSERT returns.
            Audit::record([
                'type' => 'host.register',
                'authSource' => Audit::SOURCE_ANONYMOUS,
                'subjectType' => 'host',
                'renderable' => 1
            ]);
            if (isset($_POST['advanced'])) {
                $this->_fullReg();
            } else {
                $this->_quickRegAuto();
            }
            $this->_recordNewMachineFirmware();
            if ($this->_registrationAccepted) {
                self::_acknowledgeRegistration();
            }
        } catch (\Exception $e) {
            echo null === $completion ? $e->getMessage() : '##refused';
        } finally {
            if (!$check
                && null === $completion
                && !$this->_registrationAccepted
                && in_array(filter_input(INPUT_POST, 'regsb'), ['0', '1'], true)
                && self::_registrationEnrollmentEnabled()
            ) {
                // A capable client can distinguish this refusal from the
                // human-readable reply of an older server.
                echo "\n#!register-refused-v1\n";
            }
        }
    }
    /**
     * Tells FOS by which MAC it asks for the task of this registration (#4550).
     *
     * FOS can go on into the task in the same boot. With the MACs of its
     * network cards it could get the task of another host, the owner of a
     * shared adapter. 'none' means that FOS restarts, and the boot menu then
     * selects the host. It is a header, because FOS prints the lines of the
     * body, and reads only the headers that it knows.
     *
     * @param string $mac the MAC, or 'none'
     *
     * @return void
     */
    private static function _nameHost($mac)
    {
        if (!headers_sent()) {
            header('X-FOG-Host-MAC: ' . $mac);
        }
    }
    /**
     * Names a host which had its record before this request.
     *
     * Only by an approved MAC that the caller sent: any other would tell a
     * stranger a MAC of the host. Not when the boot menu would select another
     * host by its hardware.
     *
     * @param int    $hostID   the host, 0 for none
     * @param array  $sent     the MACs that the caller sent
     * @param string $mode     the FOG_HOST_IDENTIFY_SMBIOS setting
     * @param int    $smbiosID host the firmware resolved to, 0 for none
     *
     * @return void
     */
    private static function _nameKnownHost($hostID, array $sent, $mode, $smbiosID)
    {
        if ($hostID < 1
            || ($smbiosID > 0 && $smbiosID !== $hostID && SmbiosIdentity::enforces($mode))
        ) {
            return;
        }
        $sent = array_map('strtolower', $sent);
        $own = array_map('strtolower', (array)Route::getIds(
            'macaddressassociation',
            ['hostID' => $hostID, 'mac' => $sent, 'pending' => [0, '']],
            'mac'
        ));
        $own = array_values(array_intersect($sent, $own));
        if ($own) {
            self::_nameHost($own[0]);
        }
    }
    /**
     * The answer to a computer whose MAC addresses tie between hosts (#4506).
     *
     * A refusal, so no host is made and no MAC moves. When the hardware
     * identity settles the tie, it is the answer that a known MAC gets. In
     * enforce and register mode that host then gets the free MACs, when the
     * first MAC is one of them: the attach of regExists(). FOS is told by
     * which MAC to ask for that host, as for a known MAC (#4550).
     *
     * Empty when the computer is a new one on shared adapters. It then
     * registers with $tie->free, or with a generated MAC when that is empty.
     * The MACs that hosts have stay with them.
     *
     * @param MacTie $tie   the tie
     * @param bool   $check whether this only checks, and names no host to FOS
     *
     * @return string
     */
    private function _macTieAnswer(MacTie $tie, bool $check): string
    {
        $smbios = self::smbiosFromRequest();
        $hostID = HostManager::settleMacTie($tie, $smbios, 'registration');
        if (null === $hostID) {
            return '';
        }
        if ($hostID > 0) {
            $mode = SmbiosIdentity::mode(self::getSetting('FOG_HOST_IDENTIFY_SMBIOS'));
            if ($tie->firstIsFree() && SmbiosIdentity::enforces($mode)) {
                $this->MACs = $tie->free;
                $this->PriMAC = array_shift($this->MACs);
                $this->_smbiosOutcome($mode, $smbios, $hostID, 0);
            }
            if (!$check) {
                self::_nameKnownHost($hostID, $tie->macs, $mode, $hostID);
            }
            return sprintf(
                _('This machine already registered as %s'),
                (new Host($hostID))->get('name')
            );
        }
        return implode(' ', MacTie::publicText());
    }
    /**
     * Emit a versioned acknowledgement only for an accepted registration.
     * The hashes bind the downloaded files to this registration response.
     */
    private static function _acknowledgeRegistration(): void
    {
        $readyForSetup = filter_input(INPUT_POST, 'regsb');
        if (!in_array($readyForSetup, ['0', '1'], true)) {
            return;
        }
        $reply = '#!register-ok-v1 ' . (int) self::$Host->get('id');
        $setup = self::_registrationEnrollmentEnabled() ? ' setup-unavailable' : '';
        if ('' !== $setup && '1' === $readyForSetup && '1' === filter_input(INPUT_POST, 'regsbnonce')) {
            $hashes = [];
            $cert = SecureBootState::certPath();
            foreach (['MOK.der', 'db.auth', 'KEK.auth', 'PK.auth'] as $name) {
                $path = dirname($cert) . DS . $name;
                if (!is_readable($path) || !($hash = hash_file('sha256', $path))) {
                    $hashes = [];
                    break;
                }
                $hashes[] = $hash;
            }
            if (!$hashes) {
                echo "\n" . _('Secure Boot enrollment skipped: the server is missing an enrollment file.') . "\n";
            } else {
                $nonce = bin2hex(random_bytes(32));
                $ready = self::$DB->query(
                    "UPDATE hosts SET hostSbRegistrationPending = CONCAT(UNIX_TIMESTAMP() + "
                    . (60 * self::SB_REGISTRATION_MINUTES) . ", ':', :hash) WHERE hostID = :id",
                    [],
                    [
                        ':id' => (int) self::$Host->get('id'),
                        ':hash' => hash('sha256', $nonce),
                    ]
                );
                if (false === $ready->error && $ready->affectedRows() === 1) {
                    $setup = ' setup ' . implode(' ', $hashes) . ' ' . $nonce;
                }
            }
        }
        echo "\n" . $reply . $setup . "\n";
    }

    private static function _registrationEnrollmentEnabled(): bool
    {
        return '1' === self::getSetting('FOG_REGISTRATION_SB_SETUP');
    }

    /**
     * Record a client report through the registration endpoint, before any
     * host creation, MAC attachment, counter claim or task creation.
     */
    private function _completeSecureBootRegistration(): string
    {
        $expectedID = filter_input(INPUT_POST, 'registeredid', FILTER_VALIDATE_INT);
        $outcome = filter_input(INPUT_POST, 'result');
        $nonce = filter_input(INPUT_POST, 'nonce');
        if (!$expectedID || !$this->PriMAC || !in_array($outcome, ['db', 'none'], true)
            || !is_string($nonce) || !preg_match('/\A[0-9a-f]{64}\z/', $nonce)
            || !self::_registrationEnrollmentEnabled()
        ) {
            return '##refused';
        }
        $cert = '';
        if ($outcome === 'db') {
            $cert = SecureBootState::normalizeFingerprint(filter_input(INPUT_POST, 'cert'));
            if ('' === $cert || $cert !== SecureBootState::serverFingerprint()) {
                return '##refused';
            }
        }

        // Resolve through registration's MAC and SMBIOS rules without calling
        // regExists(), which can attach a previously unknown adapter.
        $failedReads = PDODB::$failedQueries;
        $smbios = self::smbiosFromRequest();
        $macHosts = MachineIdentity::macHostIDs([$this->PriMAC]);
        $mode = SmbiosIdentity::mode(self::getSetting('FOG_HOST_IDENTIFY_SMBIOS'));
        $smbiosID = 'off' !== $mode
            ? (int) HostManager::resolveHostBySmbios($smbios)
            : 0;
        $hostID = count($macHosts ?? []) === 1 ? (int) reset($macHosts) : 0;
        if ($hostID && MachineIdentity::hardwareClash($hostID, $smbios, $mode) !== null) {
            $hostID = $mode === 'register' ? $smbiosID : 0;
        }
        // A failed read does not throw. It looks like a host that nothing
        // contradicts.
        if ($failedReads !== PDODB::$failedQueries
            || $hostID !== $expectedID || ($smbiosID && $smbiosID !== $hostID)
        ) {
            return '##refused';
        }

        $pending = self::_secureBootRegistrationState($hostID);
        if (!preg_match('/\A([0-9]{1,19}):([0-9a-f]{64})\z/', $pending, $parts)) {
            return '##refused';
        }
        [, $deadline, $digest] = $parts;
        // The receipt commits to the exact accepted result. It cannot
        // authenticate a new update, even with the original nonce.
        $receipt = hash_hmac('sha256', "registration-completion\0$outcome\0$cert", $nonce);
        if (hash_equals($digest, $receipt)) {
            return '##ok';
        }
        if (!hash_equals($digest, hash('sha256', $nonce))) {
            return '##refused';
        }

        $write = 'hostSbRegistrationPending = :receipt';
        $guard = '';
        $params = [
            ':receipt' => "$deadline:$receipt",
            ':id' => $hostID,
            ':pending' => $pending,
            ':deadline' => (int) $deadline,
        ];
        if ($outcome === 'db') {
            $write .= ", hostSbEnrolled = :stamp, hostSbEnrollVia = 'registration', hostSbEnrollCert = :cert";
            $guard = " AND COALESCE(hostSbEnrollVia, '') = '' AND hostSbEnrolled IS NULL "
                . "AND COALESCE(hostSbEnrollCert, '') = ''";
            $params[':cert'] = $cert;
            $params[':stamp'] = self::niceDate()->format('Y-m-d H:i:s');
        }
        // Compare and set the receipt together with the enrollment fields.
        // The raw nonce never reaches SQL or the audit trail.
        $result = self::$DB->query(
            'UPDATE hosts SET ' . $write . ' WHERE hostID = :id AND hostPending = 0 '
            . 'AND BINARY hostSbRegistrationPending = :pending AND UNIX_TIMESTAMP() < :deadline '
            . "AND EXISTS (SELECT 1 FROM globalSettings WHERE settingKey = 'FOG_REGISTRATION_SB_SETUP' "
            . "AND settingValue = '1')" . $guard,
            [],
            $params
        );
        if (false !== $result->error) {
            return '##refused';
        }
        // A concurrent identical request may already have won the update.
        return $result->affectedRows() === 1
            || hash_equals("$deadline:$receipt", self::_secureBootRegistrationState($hostID))
            ? '##ok' : '##refused';
    }

    /**
     * Read the unexpired nonce hash or receipt using the database clock.
     */
    private static function _secureBootRegistrationState(int $hostID): string
    {
        $result = self::$DB->query(
            "SELECT hostSbRegistrationPending AS pending FROM hosts WHERE hostID = :id AND hostPending = 0 "
            . "AND CAST(SUBSTRING_INDEX(hostSbRegistrationPending, ':', 1) AS UNSIGNED) > UNIX_TIMESTAMP()",
            [],
            [':id' => $hostID]
        );
        return false === $result->error ? (string) $result->fetch()->get('pending') : '';
    }

    /**
     * Checks if the host exists or not.
     *
     * @param bool $check whether to really check.
     *
     * @return bool
     */
    public function regExists($check = false)
    {
        // The firmware is asked first and acted on last (#198). Resolving
        // it before the MAC costs one indexed query and lets a disagreement
        // be logged whichever way the MAC goes; SmbiosIdentity::
        // registrationAction() says what the answer is worth.
        $failedReads = PDODB::$failedQueries;
        $mode = SmbiosIdentity::mode(self::getSetting('FOG_HOST_IDENTIFY_SMBIOS'));
        $smbios = self::smbiosFromRequest();
        $smbiosID = 0;
        if ('off' !== $mode
            && strlen(implode('', $smbios))
        ) {
            $smbiosID = (int)HostManager::resolveHostBySmbios($smbios);
        }
        try {
            (new HostManager())->getHostByMacAddresses($this->PriMAC);
            if (!self::$Host->isValid()) {
                (new HostManager())->getHostByMacAddresses($this->MACs);
            } elseif (self::$Host->isMaintenanceOnly()) {
                // The first MAC is a shared adapter that is reserved for
                // firmware maintenance (#3146). The constructor found a
                // registered host with all of the MACs.
                (new HostManager())->getHostByMacAddresses(array_merge([$this->PriMAC], $this->MACs));
            }
            if (self::$Host->isValid()) {
                $macID = (int)self::$Host->get('id');
                // Register mode only: does this machine contradict the
                // MAC host's stored hardware (a shared USB adapter)? The
                // boot menu asks the same question.
                $contradicted = $mode === 'register'
                    && null !== MachineIdentity::hardwareClash($macID, $smbios, $mode);
                $action = $this->_smbiosOutcome(
                    $mode,
                    $smbios,
                    $smbiosID,
                    $macID,
                    $contradicted
                );
                // A failed read can hide the host that the firmware names, and
                // 'new' would then make a second host of this machine.
                if ($action === 'new' && $failedReads !== PDODB::$failedQueries) {
                    throw new \Exception(_('Invalid Host'));
                }
                // 'new': not the MAC host, so it registers like a machine
                // the MAC never found.
                if ($action !== 'new') {
                    throw new \Exception(
                        sprintf(
                            _('This machine already registered as %s'),
                            self::$Host->get('name')
                        )
                    );
                }
            } elseif ($this->_smbiosOutcome($mode, $smbios, $smbiosID, 0) === 'attach') {
                throw new \Exception(
                    sprintf(
                        _('This machine already registered as %s'),
                        self::$Host->get('name')
                    )
                );
            }
        } catch (\Exception $e) {
            // A failed read can hide that the hardware is of another host.
            if (!$check && $failedReads === PDODB::$failedQueries) {
                /** @var Host|null $host */
                $host = self::$Host;
                self::_nameKnownHost(
                    $host ? (int)$host->get('id') : 0,
                    array_merge([(string)$this->PriMAC], (array)$this->MACs),
                    $mode,
                    $smbiosID
                );
            }
            echo $e->getMessage();
            return true;
        }
        if ($check === true) {
            throw new \Exception('#!ok');
        }
        return false;
    }
    /**
     * The firmware fields FOS sent with the registration (#198).
     *
     * FOS base64-encodes every registration field, so these are decoded
     * here rather than through stripAndDecode(), which HTML-escapes what
     * it decodes -- the same trap as a credential escaped before its hash
     * compare. An older FOS sends only the UUID, and a value that is not
     * base64 at all is kept as sent; SmbiosIdentity drops what is empty.
     *
     * Public and static so the replace-host endpoint (#3049) reads the same
     * fields the same way.
     *
     * @return array field => canonicalized value, every field present
     */
    public static function smbiosFromRequest()
    {
        $smbios = [];
        foreach (SmbiosIdentity::FIELDS as $field) {
            $raw = (string)(filter_input(INPUT_POST, $field) ?: '');
            $decoded = base64_decode(str_replace(' ', '+', $raw), true);
            // `memserials` is the memory serials, one per line (#2329).
            $smbios[$field] = SmbiosIdentity::canonicalize(
                SmbiosIdentity::reported(
                    $field,
                    $decoded === false ? $raw : $decoded
                )
            );
        }
        return $smbios;
    }
    /**
     * Log, and in enforce mode act on, the firmware's answer (#198).
     *
     * 'attach' is the only outcome with a side effect: the registering
     * machine's MACs are added to the host the firmware named, that host
     * becomes self::$Host, and an audit header records it under the same
     * host.register type a new host gets, because from the administrator's
     * side it is the same event -- a machine came in through registration
     * and left with a record. The MACs are known to belong to no host at
     * this point, or the MAC lookup would have found one.
     *
     * Register mode adds two outcomes for a machine whose hardware
     * contradicts the MAC host (a shared USB adapter, forum 18319).
     * 'other' makes the host the firmware named self::$Host, so the
     * answer is "already registered" as that host. 'new' picks the MACs
     * the new host registers with (_useSyntheticMac()) and empties self::$Host,
     * so nothing below can write to the MAC host.
     *
     * @param string $mode         the setting, lowercased
     * @param array  $smbios       the fields as sent
     * @param int    $smbiosID     host the firmware resolved to, 0 for none
     * @param int    $macID        host the MACs resolved to, 0 for none
     * @param bool   $contradicted the hardware contradicts the MAC host
     *
     * @throws \Exception when 'new' cannot generate a unique MAC
     *
     * @return string the SmbiosIdentity::registrationAction() taken
     */
    private function _smbiosOutcome(
        $mode,
        array $smbios,
        $smbiosID,
        $macID,
        $contradicted = false
    ) {
        $action = SmbiosIdentity::registrationAction(
            $mode,
            $macID,
            $smbiosID,
            $contradicted
        );
        if ($action === 'none') {
            return $action;
        }
        $SmbiosHost = new Host($smbiosID);
        $fields = [];
        foreach (SmbiosIdentity::usable($smbios) as $k => $v) {
            $fields[] = "$k=$v";
        }
        $macs = array_merge([$this->PriMAC], (array)$this->MACs);
        $outcomes = [
            'attach' => 'MACs attached to it, registration answered as existing',
            'other' => 'hardware contradicts the MAC host; answered as the '
                . 'SMBIOS host, MAC kept',
            'new' => 'hardware contradicts the MAC host; registering a new '
                . 'host without its MACs'
        ];
        error_log(
            sprintf(
                'FOG host identity (registration, %s): MAC %s resolved %s; '
                . 'SMBIOS resolved "%s" (id %d) on %s; %s',
                $mode,
                implode(',', $macs),
                $macID
                    ? sprintf('"%s" (id %d)', self::$Host->get('name'), $macID)
                    : 'no host',
                $SmbiosHost->get('name'),
                $smbiosID,
                implode(', ', $fields),
                $outcomes[$action] ?? ($macID
                    ? 'MAC kept'
                    : 'registering as a new host (log mode)')
            )
        );
        if ($action === 'other') {
            self::$Host = $SmbiosHost;
        }
        if ($action === 'new') {
            self::$Host = new Host();
            $this->_useSyntheticMac($smbios);
        }
        if ($action === 'attach') {
            $audit = [
                'type' => 'host.register',
                'authSource' => Audit::SOURCE_ANONYMOUS,
                'subjectType' => 'host',
                'subjectID' => $smbiosID,
                'subjectLabel' => (string)$SmbiosHost->get('name'),
                'renderable' => 1
            ];
            // Only a MAC that no host has: keepMacOwners() leaves the rest
            // where they are. Written before the audit row, so the row names
            // what was stored.
            try {
                $macs = $SmbiosHost->keepMacOwners()->addUnreservedMacs($macs);
            } catch (\Exception $e) {
                Audit::record($audit + [
                    'outcome' => Audit::FAILED,
                    'text' => 'firmware identity: attach failed'
                ]);
                throw $e;
            }
            Audit::record($audit + [
                'text' => $macs
                    ? sprintf('firmware identity: attached %s', implode(',', $macs))
                    : 'firmware identity: attached none (a host already has every MAC)'
            ]);
            self::$Host = $SmbiosHost;
        }
        return $action;
    }
    /**
     * Saves the new host in self::$Host.
     *
     * A temporary maintenance host can reserve the primary MAC after the
     * lookup (#3146). The save then answers 409 and writes no host row, and
     * the audit header says that the registration failed.
     *
     * @param string $nameTaken the answer when a host has its name
     *
     * @throws DuplicateKey when another host has its primary MAC
     * @throws \Exception   when it did not store, 409 for a reserved MAC
     *
     * @return void
     */
    private static function _saveNewHost($nameTaken)
    {
        try {
            $hostSaved = self::$Host->save();
        } catch (DuplicateKey $e) {
            if ($e->isHostMac()) {
                throw $e;
            }
            // A host has this name: refuse it rather than merge the MAC, the
            // image and the groups of the caller into that host (#2928).
            Audit::markOutcome(Audit::FAILED, 'host name taken');
            throw new \Exception($nameTaken);
        } catch (\RuntimeException $e) {
            if (409 === $e->getCode()) {
                Audit::markOutcome(Audit::FAILED, 'primary MAC in use');
            }
            throw $e;
        }
        if (!$hostSaved) {
            // The header is already written, so say it did not take.
            // "A registration was attempted and failed" is invisible
            // today, and it is the shape of both a misconfiguration and
            // a probe.
            Audit::markOutcome(Audit::FAILED, 'host save failed');
            throw new \Exception(
                _('Failed to create Host!')
            );
        }
        self::$Host->load();
    }
    /**
     * Stores the additional MACs of the new host.
     *
     * Only after the save: addMAC() writes the hostMAC rows at once with the
     * id the object holds, and before save() a new host holds none. The
     * primary is unaffected -- addPriMAC() stages it and save() writes it
     * once the id exists. A MAC that another host has stays there, also one
     * that a temporary maintenance host reserved after the lookup (#3146).
     *
     * A failure removes the host, so the computer can register again (#4508).
     *
     * @throws \Exception when a write fails
     *
     * @return void
     */
    private function _addOtherMacs()
    {
        try {
            self::$Host->addUnreservedMacs((array)$this->MACs);
        } catch (\Exception $e) {
            Audit::markOutcome(Audit::FAILED, 'MAC insert failed');
            self::$Host->removeHalfMade();
            throw $e;
        }
        // This request made the host, so its caller may read the MAC, also a
        // generated one.
        self::_nameHost($this->PriMAC);
    }
    /**
     * What the person at the computer reads when a registration ends.
     *
     * A primary MAC that another host has is a refusal of its own (#4508). A
     * host that Host::removeHalfMade() left is named in the audit row, and the
     * person reads that it is there.
     *
     * @param \Exception $e what ended it
     *
     * @return string
     */
    private static function _failureText(\Exception $e)
    {
        $text = FOGPage::errorSentence($e);
        if ($e instanceof DuplicateKey && $e->isHostMac()) {
            Audit::markOutcome(Audit::FAILED, 'primary MAC in use');
            $text = _('Registration stopped: another host has the MAC address of this computer.');
        }
        if (self::$Host->isKeptHalfMade()) {
            Audit::identify(
                'host',
                (int)self::$Host->get('id'),
                (string)self::$Host->get('name')
            );
            $text .= ' ' . self::$Host->keptHalfMadeText();
        }
        return $text;
    }
    /**
     * Give a new machine on a shared adapter its one MAC.
     *
     * FOS names itself to the server by the host's stored MAC, so every
     * host needs a MAC of its own. The new host gets only
     * SmbiosIdentity::syntheticMac(). FOS never reports that MAC. So a
     * request that carries the adapter MAC finds only the MAC host. The
     * firmware check then moves the request to the new host.
     *
     * The reported MACs are not added, even a MAC that no host owns. The
     * inventory post after registration carries them all. If one of them
     * were on the new host, that post would match two hosts and fail.
     * A later boot through such a NIC finds the new host by firmware.
     *
     * @param array $smbios the fields as sent
     *
     * @throws \Exception when the generated MAC is not usable
     *
     * @return void
     */
    private function _useSyntheticMac(array $smbios)
    {
        $MAC = new MACAddress((string)SmbiosIdentity::syntheticMac($smbios));
        if (!$MAC->isValid() || $MAC->getHost()->isValid()) {
            throw new \Exception(
                _('No unique MAC address could be generated for this machine')
            );
        }
        $this->PriMAC = (string)$MAC;
        $this->MACs = [];
        $this->_newMachine = $smbios;
    }
    /**
     * Store the firmware of a machine that register mode proved to be new.
     *
     * A MAC it uses belongs to another host. So the firmware must find it.
     * The next boot finds it by firmware. So does the inventory post that
     * FOS sends with the adapter's MAC after registration
     * (service/inventory.php).
     *
     * @return void
     */
    private function _recordNewMachineFirmware()
    {
        if (null === $this->_newMachine || !self::$Host->isValid()) {
            return;
        }
        // Read the row from the table, not from self::$Host->get('inventory').
        // The full registration saves its inventory row after it loads the
        // host. So the host's copy has no row, and a second row would follow.
        $hostID = (int)self::$Host->get('id');
        $Inventory = (new Inventory())
            ->set('hostID', $hostID)
            ->load('hostID');
        if (!$Inventory->isValid()) {
            $Inventory = (new Inventory())->set('hostID', $hostID);
        }
        foreach (SmbiosIdentity::storable($this->_newMachine) as $k => $v) {
            $Inventory->set($k, $v);
        }
        $Inventory->save();
    }
    /**
     * Perform the registration.
     *
     * @return void
     */
    private function _fullReg()
    {
        try {
            // Plain, as the host page and the inventory post store them
            // (#4546). Read first: stripAndDecode() rewrites $_POST.
            $plain = array_map(
                [self::class, 'decodeItem'],
                array_intersect_key($_POST, ['primaryuser' => 1, 'other1' => 1, 'other2' => 1])
            );
            $stripped = array_merge(self::stripAndDecode($_POST), $plain);
            $productKey = trim((string)filter_var($stripped['productKey'] ?? '', FILTER_UNSAFE_RAW));
            if ($productKey !== '' && !preg_match('/^[A-Za-z0-9\\-]{1,29}$/', $productKey)) {
                throw new \Exception(_('Invalid product key supplied'));
            }
            $host = filter_var($stripped['host'] ?? '');
            $hostnameSafe = (new Host())->isHostnameSafe($host);
            if (!$hostnameSafe) {
                throw new \Exception(
                    sprintf(
                        _('Unsafe hostname entered, please try again: %s'),
                        $host
                    )
                );
            }
            $hostnameExists = (new HostManager())->exists($host);
            if ($hostnameExists) {
                throw new \Exception(
                    _(
                        'Hostname already used, please try again'
                    )
                );
            }
            $imageid = filter_var($stripped['imageid'] ?? '');
            $imageid = (
                (new Image($imageid))->isValid() ?
                $imageid :
                0
            );
            $imageRefused = !self::_registrantMayUseImage((int)$imageid);
            if ($imageRefused) {
                $imageid = 0;
            }
            $primaryuser = filter_var($stripped['primaryuser'] ?? '');
            $other1 = filter_var($stripped['other1'] ?? '');
            $other2 = filter_var($stripped['other2'] ?? '');
            $doimage = filter_var($stripped['doimage'] ?? '') == '1';
            // The AD defaults carry the domain join password, and the host
            // created here hands it to whoever completes the client
            // handshake for this MAC. This endpoint takes no session, so
            // copying them used to need nothing at all (GHSA-97vv-f7hc-rp5m).
            // Now it needs the same FOG login imaging already asks for, held
            // by an account that may create hosts. Without one the host is
            // still registered, just without the domain settings.
            // Raw on purpose: this is the truthiness test doad always had,
            // and $stripped holds a base64-decoded copy that a client
            // sending a bare doad=1 would fail.
            $wantAD = !empty($_POST['doad']);
            $adRefused = $wantAD && !self::_registrantMayJoinDomain();
            // The no-AD values, what a quick registration stores (#2955).
            // The AD branch below overwrites them; without them a host
            // registered with no doad read six undefined variables.
            $enforce = 0;
            $useAD = '';
            $ADDomain = $ADOU = $ADUser = $ADPass = '';
            if ($wantAD && !$adRefused) {
                $serviceNames = [
                    'FOG_AD_DEFAULT_DOMAINNAME',
                    'FOG_AD_DEFAULT_OU',
                    'FOG_AD_DEFAULT_PASSWORD',
                    'FOG_AD_DEFAULT_USER',
                    'FOG_ENFORCE_HOST_CHANGES'
                ];
                list(
                    $ADDomain,
                    $OUs,
                    $ADPass,
                    $ADUser,
                    $enforce
                ) = self::getSetting($serviceNames);
                $OUs = explode(
                    '|',
                    $OUs
                );
                foreach ((array)$OUs as &$OU) {
                    $OUOptions[] = $OU;
                    unset($OU);
                }
                $OUOptions = array_unique((array)$OUOptions);
                $OUOptions = array_values((array)$OUOptions);
                $opt = false;
                if (count($OUOptions) > 1) {
                    $OUs = $OUOptions;
                    foreach ($OUs as &$OU) {
                        $opt = preg_replace('#;#', '', $OU);
                        if ($opt) {
                            break;
                        }
                        unset($OU);
                    }
                }
                if (!$opt) {
                    $opt = preg_replace('#;#', '', $OUs[0]);
                }
                $useAD = 1;
                $ADOU = $opt;
            }
            $gID = filter_var($stripped['groupid'] ?? '');
            $groupsToJoin = explode(',', $gID);
            $sID = filter_var($stripped['snapinid'] ?? '');
            $snapinsToJoin = explode(',', $sID);
            self::$Host = (new Host())
                ->set('name', $host)
                ->set('description', $this->description)
                ->set('imageID', $imageid)
                ->set('enforce', $enforce)
                ->addGroup($groupsToJoin)
                ->addSnapin($snapinsToJoin)
                ->addPriMAC($this->PriMAC)
                ->setAD(
                    $useAD,
                    $ADDomain,
                    $ADOU,
                    $ADUser,
                    $ADPass,
                    false,
                    true,
                    $productKey
                )
                ->keepMacOwners()
                ->plainInsert();
            // Before the save, so the deploy below already uses the site's
            // node.
            $siteID = self::_postedSiteID($stripped['location'] ?? '');
            if ($siteID > 0) {
                self::$Host->set('siteScopeID', $siteID);
            }
            // A host can take the name after the check above. The name is the
            // caller's own, so the existing text is the answer.
            self::_saveNewHost(_('Hostname already used, please try again'));
            $this->_addOtherMacs();
            Audit::identify(
                'host',
                (int)self::$Host->get('id'),
                (string)self::$Host->get('name')
            );
            self::$HookManager->processEvent(
                'HOST_REGISTER',
                ['Host' => &self::$Host]
            );
            if ($adRefused) {
                // Said before the imaging outcome so the operator at the FOS
                // console sees why the host will not join the domain.
                echo _('Domain join skipped: it needs a FOG login that may create hosts.')
                    . ' ';
            }
            if ($imageRefused) {
                echo _(
                    'Image skipped: it needs a FOG login that may use this image and the image that holds its WIM file.'
                ) . ' ';
            }
            try {
                if (!$doimage) {
                    throw new \Exception(
                        _('Done, without imaging!')
                    );
                }
                self::_deployHost();
            } catch (\Exception $e) {
                echo $e->getMessage();
            }
            (new Inventory())
                ->set('hostID', self::$Host->get('id'))
                ->set('primaryUser', $primaryuser)
                ->set('other1', $other1)
                ->set('other2', $other2)
                ->save();
            $this->_registrationAccepted = true;
        } catch (\Exception $e) {
            echo self::_failureText($e);
        }
    }
    /**
     * The site chosen at the FOS prompt, which FOS posts as `location`.
     *
     * Only a site with no network can be chosen (#3688), the ones that
     * service/locationlisting.php lists. A site with a network is chosen by
     * address. Any other value is ignored, so the registration goes on.
     *
     * @param mixed $posted the decoded value
     *
     * @return int the scope id, or 0 for none
     */
    private static function _postedSiteID($posted): int
    {
        if (!is_string($posted) || !ctype_digit($posted)) {
            return 0;
        }
        $ids = array_column((new NetworkScopeManager())->withoutNetwork(), 'id');
        return in_array((int)$posted, $ids, true) ? (int)$posted : 0;
    }
    /**
     * The FOG username and password the registering operator typed.
     *
     * @return array [username, password], '' for one that did not decode
     */
    private static function _postedCredentials()
    {
        /*
         * decodeCredential(), NOT stripAndDecode(). stripAndDecodeItem() ends
         * in \Initiator::e() -- HTML escaping -- so a password containing
         * & < > " or ' reached passwordValidate() as its entity form and could
         * never match, which is why an account could sign in from the web UI,
         * answer '#!ok' at service/checkcredentials.php, and still be told
         * "Invalid Login" here. This is the same decoder that endpoint uses,
         * so the two cannot answer differently again. Forums topic 18228.
         */
        // Full registration rewrites $_POST before it checks the login.
        $username = self::decodeCredential(
            filter_input(INPUT_POST, 'username', FILTER_UNSAFE_RAW)
        );
        $password = self::decodeCredential(
            filter_input(INPUT_POST, 'password', FILTER_UNSAFE_RAW)
        );
        return [
            (false === $username) ? '' : $username,
            (false === $password) ? '' : $password,
        ];
    }
    /**
     * Whether the registering operator may give the new host the AD
     * defaults: a valid FOG login whose account may create hosts.
     *
     * @return bool
     */
    private static function _registrantMayJoinDomain()
    {
        $registrant = self::_registrant();
        if (!$registrant->isValid()) {
            return false;
        }
        return $registrant->can('host.create');
    }
    /**
     * Whether the registering operator may give the new host this image.
     *
     * Only an image that uses the WIM file of another image needs a FOG
     * login (#3571): its account must see both images. The login is not read
     * for any other image.
     *
     * @param int $imageID The image, or 0 for none.
     *
     * @return bool
     */
    private static function _registrantMayUseImage($imageID)
    {
        $imageIDs = WimEdition::scopeImageIDs([$imageID]);
        if (count($imageIDs) < 1) {
            return true;
        }
        $registrant = self::_registrant();
        if (!$registrant->isValid()) {
            return false;
        }
        foreach ($imageIDs as $id) {
            if (!BootPin::imageInScope($id, (int)$registrant->get('id'))) {
                return false;
            }
        }
        return true;
    }
    /**
     * The account of the posted FOG login. The typed name does not say it:
     * a directory plugin can sign a person in to an account that has another
     * name.
     *
     * Throttled with the same LoginRateLimit as checkcredentials.php and
     * replacehost.php, so full registration is not a third endpoint that
     * answers unlimited password guesses. No username is no guess: quick
     * registration sends none and must not count toward the lockout.
     *
     * @return User not valid when the login is refused
     */
    private static function _registrant()
    {
        if (null === self::$_registrant) {
            list($username, $password) = self::_postedCredentials();
            $remoteIP = LoginRateLimit::remoteIP();
            if ('' === $username || LoginRateLimit::locked($remoteIP)) {
                self::$_registrant = new User();
            } else {
                self::$_registrant = (new User())
                    ->authenticate($username, $password);
                if (self::$_registrant->isValid()) {
                    LoginRateLimit::clear($remoteIP, (string)$username);
                } else {
                    LoginRateLimit::recordBad($remoteIP, (string)$username);
                }
            }
        }
        return self::$_registrant;
    }
    /**
     * Commonize method to deploy tasks for either
     * quickreg or full reg.
     *
     * @param $quickReg bool Is this from quick registration
     * @param $shutdown bool Whether the task ends with a shutdown (#4609)
     *
     * @throws Exception
     * @return void
     */
    private static function _deployHost($quickReg = false, $shutdown = false)
    {
        $registrant = self::_registrant();
        if (!$registrant->isValid() && !$quickReg) {
            throw new \Exception(
                _('Done, without imaging: Invalid Login.')
            );
        }
        // Full registration deploys as the account that signed in, so it
        // needs the Deploy task type (GH-1878). Quick registration has no
        // account: the administrator turned it on in settings.
        // An image that uses the WIM file of another image also needs both
        // images in the scope of a signed-in account (#3571).
        if ((!$quickReg
            && !Authorization::canTaskType(
                TaskType::DEPLOY,
                (int)$registrant->get('id')
            ))
            || ($registrant->isValid()
            && !WimEdition::mayGive((int)self::$Host->get('imageID'), (int)$registrant->get('id')))
        ) {
            throw new \Exception(
                _('Done, without imaging: that account may not deploy.')
            );
        }
        // Quick registration needs no account. Without a sign-in the task's
        // creator is the server itself -- the machine actor, not the `fog`
        // admin account, and not a name that was only typed.
        $creator = $registrant->isValid()
            ? $registrant->get('name')
            : Audit::MACHINE_ACTOR;
        self::queueDeploy(self::$Host, $creator, 'AutoRegTask', $shutdown);
    }
    /**
     * Queue the deploy task of a host that was just registered or replaced.
     *
     * Not a trust check: it authorizes nothing. The caller has already
     * proved the login, the Deploy task type permission and, for an edition
     * (#3571), the scope on both images.
     *
     * @param Host   $Host     the host to image
     * @param string $username the task's creator
     * @param string $taskName the task's name, before the host and the time
     * @param bool   $shutdown whether the task ends with a shutdown, for a
     *                         registration profile that says so (#4609)
     *
     * @throws \Exception always; the message is the outcome
     * @return void
     */
    public static function queueDeploy(
        Host $Host,
        $username,
        $taskName = 'AutoRegTask',
        $shutdown = false
    ) {
        if (!$Host->get('token')) {
            $Host->getManager()->update(
                ['id' => $Host->get('id')],
                '',
                ['token' => self::createSecToken()]
            );
        }
        $Image = $Host->getImage();
        if (!$Image->isValid()) {
            throw new \Exception(
                _('Done, without imaging! No image assigned.')
            );
        }
        if (!$Image->get('isEnabled')) {
            throw new \Exception(
                _('Done, without imaging! Image is not enabled.')
            );
        }
        if (!$Image->getStorageGroup()->isValid()) {
            throw new \Exception(
                _('Done, without imaging! Image not in storage group.')
            );
        }
        // getItem(), not indiv(): a missing task type answers null rather
        // than ending the registration response with a 404 the client cannot
        // see. Refs #907, ADR 0011.
        $tasktype = Route::getItem('tasktype', TaskType::DEPLOY);
        if (!$tasktype) {
            throw new \Exception(
                sprintf(
                    _('Task type %d is missing from this server.'),
                    TaskType::DEPLOY
                )
            );
        }
        $task = $Host->createImagePackage(
            $tasktype,
            $taskName,
            $shutdown,
            false,
            true,
            false,
            $username
        );
        if (!$task) {
            throw new \Exception(
                _('Done, without imaging! Failed to create tasking.')
            );
        }
        throw new \Exception(_('Done, with imaging'));
    }
    /**
     * How many `*` number placeholders a quick registration mask holds.
     *
     * The one reading of the mask syntax: the global FOG_QUICKREG_SYS_NAME,
     * a registration profile's mask and RegProfile::save() all ask here.
     * Each `*` is one digit of the claimed number, zero padded.
     *
     * @param string $mask the hostname mask
     *
     * @return int
     */
    public static function maskPaddingLength($mask)
    {
        return substr_count((string) $mask, '*');
    }
    /**
     * Claim the next quick registration number, atomically.
     *
     * Reading the counter, then saving the host, then writing the counter
     * back let two machines that register together read the same number and
     * create two hosts with one name (hostName has no unique index). The
     * single-row UPDATE takes the row lock, and LAST_INSERT_ID(expr) hands
     * the new value back on this connection only, so no two requests get the
     * same number. The stored value is the next free number, so the claimed
     * number is the new value minus one.
     *
     * With a profile id the counter is that profile's `rpNextNumber`; with 0
     * it is the global FOG_QUICKREG_SYS_NUMBER. One helper serves both.
     *
     * @param int $profileID the registration profile's id, or 0 for global
     *
     * @return int
     */
    private static function _claimSysNumber($profileID = 0)
    {
        $key = 'FOG_QUICKREG_SYS_NUMBER';
        if ($profileID > 0) {
            // An INT column, so no REGEXP guard is needed.
            $what = 'regProfiles.rpNextNumber';
            $res = self::$DB->query(
                'UPDATE `regProfiles` SET `rpNextNumber`='
                . 'LAST_INSERT_ID(`rpNextNumber` + 1) '
                . 'WHERE `rpID`=:id',
                [],
                [':id' => $profileID]
            );
        } else {
            $what = $key;
            // The settings page checks this value is numeric, but a direct DB
            // edit can store anything. CAST('abc' AS UNSIGNED) raises 1292
            // under strict sql_mode (GH-1245), which would fail every claim,
            // so only an all-digit value is used and anything else counts as
            // 0 (the old code stored 1 for an empty value too). Plain REGEXP
            // on a VARCHAR works on MySQL 5.7/8 and MariaDB 10.x.
            $res = self::$DB->query(
                'UPDATE `globalSettings` SET `settingValue`='
                . "LAST_INSERT_ID(IF(`settingValue` REGEXP '^[0-9]+\$', "
                . '`settingValue`, 0) + 1) '
                . 'WHERE `settingKey`=:key',
                [],
                [':key' => $key]
            );
            // The raw UPDATE bypassed setSetting(), so drop the cached value
            // or later readers (the settings page, the fallback below) see a
            // stale one.
            self::forgetSetting($key);
        }
        if (false === $res->error && $res->affectedRows() > 0) {
            $rows = self::$DB->query('SELECT LAST_INSERT_ID() AS `claimed`')
                ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
            if (is_array($rows) && isset($rows[0]['claimed'])) {
                // The stored value is the next free number, so the number
                // just claimed is one below it.
                $nextFree = (int) $rows[0]['claimed'];
                return $nextFree - 1;
            }
        }
        // A log line, not a UI string, so it is not translated.
        self::logFault(
            'Quick registration could not claim ' . $what
            . ' atomically; host names may collide'
        );
        // The setting is missing or the write failed. Hand out the stored
        // value, and one more each call so a collision cannot loop forever.
        $stored = $profileID > 0
            ? (int) (new RegProfile($profileID))->get('nextNumber')
            : (int) self::getSetting($key);
        $number = max($stored, self::$_sysNumberFloor);
        self::$_sysNumberFloor = $number + 1;
        return $number;
    }
    /**
     * Build a quick registration name from the `*` mask with a free number.
     *
     * @param string $mask       the FOG_QUICKREG_SYS_NAME value, or a
     *                           profile's mask
     * @param int    $paddingLen how many `*` the mask holds
     * @param int    $profileID  the profile whose counter to claim, 0 = global
     *
     * @return string
     */
    private static function _quickRegMaskName($mask, $paddingLen, $profileID = 0)
    {
        $paddingString = str_repeat('*', $paddingLen);
        do {
            $paddedInsert = str_pad(
                (string) self::_claimSysNumber($profileID),
                $paddingLen,
                '0',
                STR_PAD_LEFT
            );
            $hostname = str_replace($paddingString, $paddedInsert, $mask);
            // Each pass claims a fresh number, so a taken name is never
            // reused and never retried by a second request.
        } while ((new HostManager())->exists($hostname));
        return $hostname;
    }
    /**
     * The enabled registration profile with this slug.
     *
     * @param string $slug the slug the boot option named
     *
     * @return RegProfile|null null when it is unknown or disabled
     */
    private static function _profileForSlug($slug)
    {
        $profile = (new RegProfile())->set('slug', $slug)->load('slug');
        if (!$profile->isValid() || !$profile->get('enabled')) {
            return null;
        }
        return $profile;
    }
    /**
     * Quick registration handler.
     *
     * @return void
     */
    private function _quickRegAuto()
    {
        // `regprofile` names a Quick Registration Profile. Read as plain
        // text: stripAndDecode() below base64-decodes anything that looks
        // like base64, and a slug such as "lab" does.
        $slug = trim((string) self::requestParam('regprofile', ''));
        $profile = null;
        // The scopes that name a profile (#2313), matched on the address of
        // this request: the FOS client holds a lease on its own network.
        $bound = (new NetworkScopeManager())->bound();
        if ('' !== $slug) {
            $profile = self::_profileForSlug($slug);
            if (null === $profile) {
                // Never fall back to the global settings: the boot option
                // asked for this profile, and a machine named and imaged by
                // other rules is worse than a refusal.
                Audit::markOutcome(Audit::FAILED, 'registration profile refused');
                echo sprintf(
                    _('Registration profile "%s" does not exist or is disabled.'),
                    \Initiator::e($slug)
                );
                return;
            }
            // A profile that a scope names is for the clients of that scope.
            // Any client can post any slug, so the menu is not the control.
            if (!NetworkScopes::profileAllowed(
                (int) $profile->get('id'),
                (string) self::$remoteaddr,
                $bound
            )) {
                Audit::markOutcome(
                    Audit::FAILED,
                    'registration profile not available on this network'
                );
                echo sprintf(
                    _('Registration profile "%s" is not available on this network.'),
                    \Initiator::e($slug)
                );
                return;
            }
        } else {
            // No slug: the scope of this address may name the profile. A
            // disabled profile is skipped, as a disabled slug is not used.
            $scope = NetworkScopes::scopeForAddress(
                (string) self::$remoteaddr,
                $bound
            );
            if (null !== $scope) {
                $named = new RegProfile((int) $scope['regProfileID']);
                if ($named->isValid() && $named->get('enabled')) {
                    $profile = $named;
                }
            }
            if (null === $profile && !self::getSetting('FOG_QUICKREG_AUTOPOP')) {
                $this->_quickReg();
                // _quickReg() created the host and answered. Falling on
                // would register the same MAC a second time, and addPriMAC()
                // then rightly refuses it as in use (#2572).
                return;
            }
        }
        try {
            $stripped = self::stripAndDecode($_POST);
            if (null !== $profile) {
                // The profile's values stand where the FOG_QUICKREG_* ones do.
                $groupsToJoin = (array) $profile->get('groups');
                $imageid = $profile->get('imageID');
                $performimg = $profile->get('deploy');
                $prodkeyget = $profile->get('productKey');
                $autoRegSysName = $profile->get('mask');
            } else {
                $serviceNames = [
                    'FOG_QUICKREG_GROUP_ASSOC',
                    'FOG_QUICKREG_IMG_ID',
                    'FOG_QUICKREG_IMG_WHEN_REG',
                    'FOG_QUICKREG_PROD_KEY_BIOS',
                    'FOG_QUICKREG_SYS_NAME'
                ];
                list(
                    $groupsToJoin,
                    $imageid,
                    $performimg,
                    $prodkeyget,
                    $autoRegSysName
                ) = self::getSetting($serviceNames);
            }
            $autoRegSysName = trim($autoRegSysName);
            if (strtoupper($autoRegSysName) == 'MAC') {
                $hostname = $this->macsimple;
            } else {
                $hostname = $autoRegSysName;
                $sysserial = filter_var($stripped['sysserial'] ?? '');
                $sysserial = strtoupper($sysserial);
                $hostname = str_replace('{SYSSERIAL}', $sysserial, $hostname);
            }
            $hostname = trim($hostname);
            if (!(new Host())->isHostnameSafe($hostname)) {
                $hostname = $this->macsimple;
            }
            $paddingLen = self::maskPaddingLength($autoRegSysName);
            if ($paddingLen > 0) {
                if (strtoupper($autoRegSysName) == 'MAC') {
                    $hostname = $this->macsimple;
                } else {
                    $hostname = self::_quickRegMaskName(
                        $autoRegSysName,
                        $paddingLen,
                        null !== $profile ? (int) $profile->get('id') : 0
                    );
                }
            }
            if (!(new Host())->isHostnameSafe($hostname)) {
                $hostname = $this->macsimple;
            }
            self::$Host = (new Host())
                ->set('name', $hostname)
                ->set('description', $this->description)
                ->set('imageID', $imageid)
                // No AD join here, so no enforcement -- what a full
                // registration without AD stores. Unset, it would now take
                // hostEnforce's DEFAULT 1 (GH-1946).
                ->set('enforce', 0)
                ->addGroup($groupsToJoin)
                ->addPriMAC($this->PriMAC)
                ->keepMacOwners()
                ->plainInsert();
            if ($prodkeyget > 0) {
                $productKey = trim((string)filter_var($stripped['productKey'] ?? '', FILTER_UNSAFE_RAW));
                if ($productKey !== '' && !preg_match('/^[A-Za-z0-9\\-]{1,29}$/', $productKey)) {
                    throw new \Exception(_('Invalid product key supplied'));
                }
                self::$Host->set('productKey', $productKey);
            }
            // The answer names no value.
            self::_saveNewHost(
                _('Quick registration stopped: a host with this name already exists. Rename that host or change the quick registration name pattern.')
            );
            $this->_addOtherMacs();
            Audit::identify(
                'host',
                (int)self::$Host->get('id'),
                (string)self::$Host->get('name')
            );
            self::$HookManager->processEvent(
                'HOST_REGISTER',
                ['Host' => &self::$Host]
            );
            try {
                if (!$performimg) {
                    throw new \Exception(
                        _('Done, without imaging!')
                    );
                }
                // Only this task: the host and its later tasks do not change.
                self::_deployHost(
                    true,
                    null !== $profile && (bool)$profile->get('shutdown')
                );
            } catch (\Exception $e) {
                echo $e->getMessage();
            }
            $this->_registrationAccepted = true;
        } catch (\Exception $e) {
            echo self::_failureText($e);
        }
    }
    /**
     * The quick registration, non-auto
     *
     * @return void
     */
    private function _quickReg()
    {
        try {
            $stripped = self::stripAndDecode($_POST);
            $prodkeyget = self::getSetting('FOG_QUICKREG_PROD_KEY_BIOS');
            self::$Host = (new Host())
                ->set('name', $this->macsimple)
                ->set('description', $this->description)
                ->addPriMAC($this->PriMAC)
                ->keepMacOwners()
                ->plainInsert();
            if ($prodkeyget > 0) {
                $productKey = trim((string)filter_var($stripped['productKey'] ?? '', FILTER_UNSAFE_RAW));
                if ($productKey !== '' && !preg_match('/^[A-Za-z0-9\\-]{1,29}$/', $productKey)) {
                    throw new \Exception(_('Invalid product key supplied'));
                }
                self::$Host->set('productKey', $productKey);
            }
            // A host can be named after this MAC already. The same text as in
            // _quickRegAuto().
            self::_saveNewHost(
                _('Quick registration stopped: a host with this name already exists. Rename that host or change the quick registration name pattern.')
            );
            $this->_addOtherMacs();
            Audit::identify(
                'host',
                (int)self::$Host->get('id'),
                (string)self::$Host->get('name')
            );
            self::$HookManager->processEvent(
                'HOST_REGISTER',
                ['Host' => &self::$Host]
            );
            $this->_registrationAccepted = true;
            echo _('Done, without imaging!');
        } catch (\Exception $e) {
            echo self::_failureText($e);
        }
    }
}
