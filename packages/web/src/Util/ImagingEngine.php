<?php
/**
 * The server's imaging-engine admission rules.
 *
 * PHP version 7.4+
 *
 * @category ImagingEngine
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Boot\FosTlsPin;
use FOG\Items\Image;
use FOG\Items\TaskType;
use FOG\Managers\ImageVerificationManager;
use FOG\Net\ContentToken;
use FOG\Net\UploadToken;

/**
 * Image engine and task compatibility.
 */
final class ImagingEngine
{
    const PARTCLONE = 'partclone';
    const WIM = 'wim';
    /**
     * The client that runs a task: FOS for Partclone, the FOG WinPE script
     * for WIM (#3029 phase 2).
     */
    const RUNNER_FOS = 'fos';
    const RUNNER_WINPE = 'winpe';
    /**
     * The WinPE script protocol versions this server speaks (`winpever`).
     */
    const WINPE_PROTOCOLS = ['1'];
    /**
     * The DISM /Compress levels a WIM capture can use (#3384): none, fast
     * (XPRESS) and max (LZX). DISM takes recovery (LZMS) only on
     * /Export-Image, so it is not here.
     */
    const WIM_COMPRESS_LEVELS = ['none', 'fast', 'max'];
    const WIM_COMPRESS_DEFAULT = 'max';
    /**
     * Image::$cleanBootEntries (#3989): 0 is off, 1 removes dead UEFI boot
     * entries, 2 also those of known systems on no connected disk.
     */
    const CLEAN_BOOT_ENTRIES = [0, 1, 2];
    /**
     * The task types that a WIM image can run (taskRefusal()).
     */
    const WIM_TASKS = [TaskType::DEPLOY, TaskType::DEPLOY_NO_SNAPINS, TaskType::CAPTURE];
    /**
     * Image::$dataState (#3690). READY is normal. AWAITING: the engine was
     * changed (ImageEngineChange), or that change was canceled after FOG began
     * to delete the files (ImageEngineJob::cancel()), and no capture, WIM
     * import or remote pull is complete since then. CHANGING (#3643): FOG
     * deletes the files of the image, and then changes its engine. An image in CHANGING, or in a value
     * that is not here, cannot be used.
     */
    const DATA_READY = 0;
    const DATA_AWAITING = 1;
    const DATA_CHANGING = 2;

    /**
     * The runner a machine request declares.
     *
     * WinPE only for a POST `engine` that is exactly "wim". Anything else,
     * the query string included, is FOS, which is what FOS sends: no engine.
     * A declared WinPE must also name a protocol this server speaks, or the
     * request is refused, so the script can report why.
     *
     * @param array|null $post The POST body; null reads the boot-sanitized
     *                         $_POST
     *
     * @throws \InvalidArgumentException A WinPE protocol this server lacks
     * @return string RUNNER_FOS or RUNNER_WINPE
     */
    public static function runnerFromRequest(?array $post = null): string
    {
        $post = $post ?? $_POST;
        if (self::WIM !== ($post['engine'] ?? null)) {
            return self::RUNNER_FOS;
        }
        $version = $post['winpever'] ?? null;
        if (!is_string($version) || !in_array($version, self::WINPE_PROTOCOLS, true)) {
            throw new \InvalidArgumentException(
                _('This server does not support the WinPE script protocol version sent.'),
                400
            );
        }
        return self::RUNNER_WINPE;
    }

    /**
     * Validate an explicitly supplied engine before applying defaults.
     *
     * @param mixed $engine The supplied value
     *
     * @return void
     */
    public static function assertValue($engine): void
    {
        if (!in_array($engine, [self::PARTCLONE, self::WIM], true)) {
            throw new \InvalidArgumentException(
                _('Imaging engine must be partclone or wim.'),
                400
            );
        }
    }

    /**
     * Validate an explicitly supplied WIM compression level (#3384). The
     * level goes to DISM, so only the fixed list is accepted.
     *
     * @param mixed $level The supplied value
     *
     * @return void
     */
    public static function assertWimCompress($level): void
    {
        if (!in_array($level, self::WIM_COMPRESS_LEVELS, true)) {
            throw new \InvalidArgumentException(
                _('WIM compression must be none, fast or max.'),
                400
            );
        }
    }

    /**
     * Validate an explicitly supplied boot entry cleanup (#3989). The API
     * sends a number, a CSV file sends text.
     *
     * @param mixed $value The supplied value
     *
     * @return void
     */
    public static function assertCleanBootEntries($value): void
    {
        $texts = array_map('strval', self::CLEAN_BOOT_ENTRIES);
        if (!in_array($value, array_merge(self::CLEAN_BOOT_ENTRIES, $texts), true)) {
            throw new \InvalidArgumentException(
                _('The boot entry cleanup must be 0, 1 or 2.'),
                400
            );
        }
    }

    /**
     * Validate an explicitly supplied recovery partition option (#3578).
     * The API v1 sends a JSON boolean, a form and a CSV file send text.
     *
     * @param mixed $value The supplied value
     *
     * @return void
     */
    public static function assertWimRecovery($value): void
    {
        self::_assertZeroOrOne($value, _('The recovery partition option must be 0 or 1.'));
    }

    /**
     * Validate an explicitly supplied Fast Startup option (#3790), as
     * assertWimRecovery() does. Both engines use it (#4014). The name keeps
     * "wim" because the API field has it.
     *
     * @param mixed $value The supplied value
     *
     * @return void
     */
    public static function assertWimFastStartupOff($value): void
    {
        self::_assertZeroOrOne($value, _('The Fast Startup option must be 0 or 1.'));
    }

    /**
     * Refuse a value that is not a form of 0 or 1.
     *
     * @param mixed  $value   The supplied value
     * @param string $message The refusal
     *
     * @return void
     */
    private static function _assertZeroOrOne($value, string $message): void
    {
        if (!in_array($value, [0, 1, '0', '1', true, false], true)) {
            throw new \InvalidArgumentException($message, 400);
        }
    }

    /**
     * The common admission decision for imaging paths.
     *
     * The FOS paths pass no runner, so they keep the FOS rule, which
     * refuses every WIM task: a FOS never runs one. The machine endpoints
     * the WinPE script calls pass the runner its request declared. Task
     * creation asks taskRefusal() instead.
     *
     * An image that waits for data takes only a capture (#3690). $capture is
     * false by default, so a caller that does not name the task is refused.
     *
     * @param mixed  $image     The effective image
     * @param bool   $multicast Whether this is a multicast path
     * @param string $runner    RUNNER_FOS or RUNNER_WINPE
     * @param bool   $capture   Whether the task captures
     *
     * @return string An empty string when the engine can run
     */
    public static function refusal(
        $image,
        bool $multicast = false,
        string $runner = self::RUNNER_FOS,
        bool $capture = false
    ): string {
        if (!in_array($runner, [self::RUNNER_FOS, self::RUNNER_WINPE], true)) {
            return _('Unknown imaging runner.');
        }
        if (!is_object($image)) {
            return _('Image is not valid');
        }
        $engine = $image->get('engine');
        // Partial legacy image objects have no engine field. A full row has
        // the non-null schema default, and explicit writes are validated.
        if (in_array($engine, [self::PARTCLONE, '', null], true)) {
            return self::RUNNER_WINPE === $runner
                ? _('This task is a Partclone image; it boots FOS, not WinPE.')
                : self::dataRefusal($image, $capture);
        }
        if (self::WIM !== $engine) {
            return _('Unknown imaging engine.');
        }
        if ($multicast) {
            return _('WIM images do not support multicast.');
        }
        if (WimEdition::isEdition($image)) {
            return WimEdition::filesRefusal($image);
        }
        // A WIM task boots WinPE (#3029 U5). A FOS that asks for one, such
        // as an older FOS or a USB boot, is refused.
        return self::RUNNER_WINPE === $runner
            ? self::dataRefusal($image, $capture)
            : _('This task is a WIM image; it boots WinPE, not FOS.');
    }

    /**
     * Why the data state of this image refuses a task, '' when it does not
     * (#3690).
     *
     * After a change of the imaging engine the image has no files that the
     * engine can deploy, so only a capture can run. Any other state refuses
     * both, a value that this version does not know too: it is compared, not
     * cast. An image object with no such field is normal.
     *
     * @param object $image   The image
     * @param bool   $capture Whether the task captures
     *
     * @return string
     */
    public static function dataRefusal($image, bool $capture): string
    {
        $state = $image->get('dataState');
        if (in_array($state, [null, '', self::DATA_READY, (string)self::DATA_READY], true)) {
            return '';
        }
        if (!in_array($state, [self::DATA_AWAITING, (string)self::DATA_AWAITING], true)) {
            return _('This image cannot be used now. Its imaging engine is being changed.');
        }
        if ($capture) {
            return '';
        }
        return self::WIM === $image->get('engine')
            ? _('This image has no data. Capture or import it before you deploy it.')
            : _('This image has no data. Capture it before you deploy it. For files that you copied by hand, make a new image with this path.');
    }

    /**
     * Why a stored data state lets no process write to its image, '' when it
     * lets one (#3643).
     *
     * The rule and the text of dataRefusal() for a capture, for a caller that
     * read only the column.
     *
     * @param mixed $state The value of images.imageDataState
     *
     * @return string
     */
    public static function stateRefusal($state): string
    {
        return self::dataRefusal((new Image())->set('dataState', $state), true);
    }

    /**
     * Why a task for this image cannot be created, '' when it can.
     *
     * A Partclone image keeps the FOS rule of refusal(). A WIM image runs in
     * the FOG WinPE script, which finds its task by the MAC of a registered
     * host, as FOS does (#3029 U5). So a WIM task is created only when the
     * boot menu can boot it: a unicast deploy or capture of a registered
     * host, with no firmware-first step. The one other WIM task is the plain
     * Deploy of a computer with no host record: its boot token is in fog.ini,
     * and the script trades it for the task (#3576, ADR 0044). The WinPE
     * script asks for the target disk itself (#3575), so a disk menu is no
     * reason to refuse. The boot menu asks this too
     * (BootMenuBase::_winpeTaskRefusal()), so a task stored by any path is
     * refused at boot with the same text. A unicast deploy of an edition
     * (#3571) asks about the image that holds its file
     * (WimEdition::forTask()). An edition that reaches this rule is refused
     * with the text of WimEdition, after the text for a multicast. An image of
     * either engine that waits for data takes only a capture (#3690).
     * The first failing test, in that order, is the answer.
     *
     * @param mixed     $image          The effective image
     * @param int       $typeID         The task type id
     * @param bool      $multicast      Whether the task is multicast
     * @param bool      $registeredHost A registered, approved host, not a
     *                                  hostless or boot PIN task
     * @param bool      $firmwareFirst  Whether the deploy updates firmware
     *                                  first
     * @param bool|null $capture        Whether the task captures. A caller
     *                                  that has the type passes its
     *                                  isCapture(), which knows a custom
     *                                  type too. null reads the type id.
     * @param bool      $bootToken      A new task with no host that its boot
     *                                  token authorizes (#3576). It counts
     *                                  only for TaskType::DEPLOY.
     * @param int       $modelID        The host's current hardware model, or 0
     *
     * @return string An empty string when the task can be created
     */
    public static function taskRefusal(
        $image,
        int $typeID,
        bool $multicast,
        bool $registeredHost,
        bool $firmwareFirst = false,
        ?bool $capture = null,
        bool $bootToken = false,
        int $modelID = 0
    ): string {
        $capture = $capture ?? in_array($typeID, TaskType::CAPTURETASKS, true);
        if (!is_object($image) || self::WIM !== $image->get('engine')) {
            return self::refusal($image, $multicast, self::RUNNER_FOS, $capture);
        }
        if ($multicast) {
            return _('WIM images do not support multicast.');
        }
        if (WimEdition::isEdition($image)) {
            return WimEdition::filesRefusal($image);
        }
        if (!in_array($typeID, self::WIM_TASKS, true)) {
            return _('WIM images support only deploy and capture tasks.');
        }
        if (!$registeredHost && !($bootToken && TaskType::DEPLOY === $typeID)) {
            return _('A WIM task needs a registered host.');
        }
        if ($firmwareFirst) {
            return _('WIM tasks do not support firmware-first deploys.');
        }
        if (!$capture) {
            $firmware = self::wimFirmwareRefusal($modelID);
            if ('' !== $firmware) {
                return $firmware;
            }
        }
        return self::dataRefusal($image, $capture);
    }

    /**
     * Why a WIM deployment cannot satisfy a model's firmware policy.
     * WinPE has no pre-deployment firmware verification step.
     *
     * @param int $modelID the current hardware model, or 0 when unassigned
     *
     * @return string the refusal, or an empty string without a minimum
     */
    public static function wimFirmwareRefusal(int $modelID): string
    {
        return $modelID > 0 && FirmwareCompliance::NO_REQUIREMENT !== FirmwareCompliance::forModel($modelID, null)['status']
            ? _('WinPE cannot verify the firmware minimums for this hardware model.')
            : '';
    }

    /**
     * Why WinPE cannot run this host's waiting WIM task, before any node is
     * chosen; '' when it can. The boot menu asks this, and so do the agent's
     * local WinPE media and the hostinfo.php of a local WinPE (#3388).
     *
     * A hostless or boot PIN task, a pending host, or another host's task:
     * the WinPE script finds its task by the MAC of a registered host, as
     * FOS does. The type, host and firmware-first tests are the creation
     * rule, taskRefusal() (#3029 U5), so a task stored by any path is refused
     * here with the same text. Last: the file of a task of an edition can
     * change after the task was made (#3571).
     *
     * @param object $Task     the task
     * @param object $TaskType its type
     * @param object $Image    its image
     * @param object $Host     the host
     *
     * @return string
     */
    public static function hostTaskRefusal($Task, $TaskType, $Image, $Host): string
    {
        $hostID = (int)$Host->get('id');
        $reason = self::taskRefusal(
            $Image,
            (int)$TaskType->get('id'),
            false,
            $hostID > 0
                && !$Host->get('pending')
                && $hostID === (int)$Task->get('hostID')
                && '' === trim((string)$Task->get('tokenHash')),
            (bool)$Task->get('firmwareFirst'),
            (bool)$TaskType->isCapture(),
            false,
            (int)$Host->get('hardwareModelID')
        );
        if ('' !== $reason) {
            return $reason;
        }
        if (!$Image->isValid() || !$Image->get('isEnabled')) {
            return _('Image is not enabled');
        }
        return WimEdition::taskRefusal($Task, $Image);
    }

    /**
     * Refuse to create a task that taskRefusal() refuses.
     *
     * @param mixed     $image          The effective image
     * @param int       $typeID         The task type id
     * @param bool      $multicast      Whether the task is multicast
     * @param bool      $registeredHost A registered, approved host
     * @param bool      $firmwareFirst  Whether the deploy updates firmware
     *                                  first
     * @param bool|null $capture        Whether the task captures, null reads
     *                                  the type id
     * @param bool      $bootToken      As taskRefusal()
     * @param int       $modelID        The host's current hardware model, or 0
     *
     * @return void
     */
    public static function assertTaskAllowed(
        $image,
        int $typeID,
        bool $multicast,
        bool $registeredHost,
        bool $firmwareFirst = false,
        ?bool $capture = null,
        bool $bootToken = false,
        int $modelID = 0
    ): void {
        $reason = self::taskRefusal(
            $image,
            $typeID,
            $multicast,
            $registeredHost,
            $firmwareFirst,
            $capture,
            $bootToken,
            $modelID
        );
        if ('' !== $reason) {
            throw new \InvalidArgumentException($reason, 400);
        }
    }

    /**
     * Refuse to create a WIM task when no WinPE media can boot it (#3973).
     *
     * Not a part of taskRefusal(): a schedule can be saved before the media
     * exists, and the boot menu makes its own test of the media.
     *
     * @param mixed $image The image that the task row names
     *
     * @throws \InvalidArgumentException code 400 when there is no media
     * @throws \PDOException when the media cannot be read
     *
     * @return void
     */
    public static function assertWimMedia($image): void
    {
        if (!is_object($image) || self::WIM !== $image->get('engine')) {
            return;
        }
        $reason = WimReadiness::mediaRefusal();
        if ('' !== $reason) {
            throw new \InvalidArgumentException($reason, 400);
        }
    }

    /**
     * Refuse a task before creating or executing it.
     *
     * @param mixed  $image     The effective image
     * @param bool   $multicast Whether this is a multicast path
     * @param string $runner    RUNNER_FOS or RUNNER_WINPE
     * @param bool   $capture   Whether the task captures
     *
     * @return void
     */
    public static function assertAllowed(
        $image,
        bool $multicast = false,
        string $runner = self::RUNNER_FOS,
        bool $capture = false
    ): void {
        $reason = self::refusal($image, $multicast, $runner, $capture);
        if ('' !== $reason) {
            throw new \InvalidArgumentException($reason, 400);
        }
    }

    /**
     * Why a WIM task cannot boot WinPE over this transport, '' when it can.
     *
     * WIM has no NFS fallback, and the WinPE script wipes a disk before a
     * transfer can fail. So the boot menu asks this before anything is
     * written, with the same tests that service/hostinfo.php makes later
     * before it gives the script a token (#3029 phase 2, U2):
     *
     *  - the boot has an https web address and a pin, the test FOS makes
     *    before it asks for content (contentUpWanted());
     *  - the node is enabled and is the task's node;
     *  - the node has "Serve images over HTTPS";
     *  - capture: "Accept captures over HTTPS", and the FTP path is the root
     *    path, then UploadToken::offer();
     *  - deploy: a pin (ContentToken::nodeConnection()) and a verified copy
     *    of the image's current generation (ContentToken::nodeOffer()).
     *
     * The first failing test, in that order, is the answer. It is a pure
     * read: a refusal writes nothing. A read that throws refuses (fails
     * closed), so a node setting that cannot be read never admits a task.
     * hostinfo.php still makes its own tests, so a setting that changes
     * after the boot stops the script before it writes.
     *
     * @param object      $Task        the task, with the boot's node set
     * @param object      $TaskType    isCapture(), isMulticast()
     * @param object      $Image       the image: id, generation
     * @param object|null $StorageNode the node the boot chose
     * @param string      $web         the web address the boot gives WinPE
     * @param string      $pin         the bare pin of that address
     * @param array       $io          seams: rows, isLocal, livePin
     * @param bool|null   $verificationPending Pass false to also report an open verification request
     *
     * @return string
     */
    public static function wimTransportRefusal(
        $Task,
        $TaskType,
        $Image,
        $StorageNode,
        string $web,
        string $pin,
        array $io = [],
        ?bool &$verificationPending = null
    ): string {
        try {
            if (null !== $verificationPending) {
                $verificationPending = false;
            }
            return self::_wimTransportRefusal(
                $Task,
                $TaskType,
                $Image,
                $StorageNode,
                $web,
                $pin,
                $io + ContentToken::defaultIo(),
                $verificationPending
            );
        } catch (\Throwable $e) {
            // Fail closed, and leave the cause where an admin can find it.
            error_log('FOG WIM boot guard: ' . FOGBase::shortName($e) . ': ' . $e->getMessage());
            return _('WIM imaging could not read the storage node settings.');
        }
    }

    /**
     * The body of wimTransportRefusal(), without the failure guard.
     *
     * @param object      $Task        the task
     * @param object      $TaskType    the task type
     * @param object      $Image       the image
     * @param object|null $StorageNode the node
     * @param string      $web         the web address
     * @param string      $pin         the pin
     * @param array       $io          the seams, defaults filled
     * @param bool|null   $verificationPending Whether the copy has open verification work, or null to skip the read
     *
     * @return string
     */
    private static function _wimTransportRefusal(
        $Task,
        $TaskType,
        $Image,
        $StorageNode,
        string $web,
        string $pin,
        array $io,
        ?bool &$verificationPending
    ): string {
        if ($TaskType->isMulticast()) {
            return _('WIM images do not support multicast.');
        }
        $reason = self::wimWebRefusal($web, $pin);
        if ('' !== $reason) {
            return $reason;
        }
        if (!is_object($StorageNode)
            || (int)$StorageNode->get('id') < 1
            || 1 !== (int)$StorageNode->get('isEnabled')
            || (int)$StorageNode->get('id') !== (int)$Task->get('storagenodeID')
        ) {
            return _('WIM imaging found no usable storage node for this task.');
        }
        $capture = (bool)$TaskType->isCapture();
        $tests = self::wimNodeTests($StorageNode, $capture, $io);
        if ($capture) {
            // The offer below makes this test. The pin of this machine is a
            // TLS connection to itself, so it is read once.
            unset($tests['pin']);
            // A pinned capture verifies the root and its SFTP alias on
            // the node before upload staging is prepared.
            if ((int)$Task->get('capturePathID') > 0) {
                unset($tests['ftppath']);
            }
        }
        foreach ($tests as $test) {
            $reason = $test();
            if ('' !== $reason) {
                return $reason;
            }
        }
        $name = (string)$StorageNode->get('name');
        if ($capture) {
            // The offer hostinfo.php makes later. The tests above are its
            // tests too, so it refuses here only for the pin.
            return null === UploadToken::offer($Task, $TaskType, $StorageNode, $io)
                ? self::_noPinText($name)
                : '';
        }
        if (null === ContentToken::nodeOffer($Image, $StorageNode, $io)) {
            if (null !== $verificationPending) {
                $verificationPending = ImageVerificationManager::hasOpenRequestForCopy(
                    (int)$Image->get('id'),
                    (int)$StorageNode->get('id'),
                    (int)$Image->get('generation'),
                    $io['rows']
                );
            }
            return sprintf(
                _('WIM deploy needs a verified copy of the image on the storage node %s.'),
                $name
            );
        }
        return '';
    }

    /**
     * Why the web address of this server cannot run a WIM task, '' when it
     * can.
     *
     * The boot guard above and WimReadiness (#3670) both make this test, so
     * the page and the boot cannot disagree.
     *
     * @param string $web the web address the boot gives WinPE
     * @param string $pin the bare pin of that address
     *
     * @return string
     *
     * @internal
     */
    public static function wimWebRefusal(string $web, string $pin): string
    {
        return 'https' === strtolower((string)parse_url($web, PHP_URL_SCHEME))
            && FosTlsPin::isPin($pin)
            ? ''
            : _('WIM imaging needs an https web address with a TLS pin for the FOG server.');
    }

    /**
     * The tests that a WIM task makes on the settings of its node, in the
     * order the boot guard makes them.
     *
     * The boot guard above stops at the first refusal. WimReadiness (#3670)
     * runs every test. A test reads the node only when it is called, so the
     * TLS pin is not read before the tests in front of it.
     *
     * @param object $StorageNode the node
     * @param bool   $capture     whether the node takes the capture
     * @param array  $io          the isLocal and livePin seams
     *
     * @return array<string, callable(): string> the refusal of each test, ''
     *                                           when the node passes it
     *
     * @internal
     */
    public static function wimNodeTests($StorageNode, bool $capture, array $io): array
    {
        $name = static function () use ($StorageNode): string {
            return (string)$StorageNode->get('name');
        };
        $ip = static function () use ($StorageNode): string {
            return trim((string)$StorageNode->get('ip'));
        };
        $tests = [
            'serveHttps' => static function () use ($StorageNode, $name): string {
                return 1 === (int)$StorageNode->get('serveHttps') ? '' : sprintf(
                    _('WIM imaging needs "Serve images over HTTPS" on the storage node %s.'),
                    $name()
                );
            },
            // Both offers need the node's address; name that cause, not the
            // pin.
            'ip' => static function () use ($ip, $name): string {
                return '' !== $ip() ? '' : sprintf(
                    _('WIM imaging needs an IP address for the storage node %s.'),
                    $name()
                );
            },
        ];
        if ($capture) {
            $tests['acceptUpload'] = static function () use ($StorageNode, $name): string {
                return 1 === (int)$StorageNode->get('acceptUpload') ? '' : sprintf(
                    _('WIM capture needs "Accept captures over HTTPS" on the storage node %s.'),
                    $name()
                );
            };
            // Trimmed, as UploadToken::_offer() compares them.
            $tests['ftppath'] = static function () use ($StorageNode, $name): string {
                return rtrim((string)$StorageNode->get('ftppath'), '/')
                    === rtrim((string)$StorageNode->get('path'), '/') ? '' : sprintf(
                        _('WIM capture needs the FTP path of the storage node %s to be its image path.'),
                        $name()
                    );
            };
        }
        $tests['pin'] = static function () use ($StorageNode, $ip, $io, $name): string {
            return null !== ContentToken::nodeConnection($StorageNode, $ip(), $io)
                ? ''
                : self::_noPinText($name());
        };
        return $tests;
    }

    /**
     * The refusal of a node with no TLS pin.
     *
     * @param string $name the name of the node
     *
     * @return string
     */
    private static function _noPinText(string $name): string
    {
        return sprintf(_('WIM imaging needs a TLS pin for the storage node %s.'), $name);
    }
}
