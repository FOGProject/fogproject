<?php
/**
 * Trades the boot token of a WIM task for its values and one read token
 *
 * PHP version 7.4+
 *
 * @category WinpeTaskInfo
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Boot;

use FOG\Base\FOGBase;
use FOG\Items\Image;
use FOG\Items\MACAddress;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Net\ContentToken;
use FOG\Service\NodeWrites;
use FOG\TaskHandling\BootToken;
use FOG\Util\ArchiveUnicast;
use FOG\Util\ImagingEngine;
use FOG\Util\StoragePaths;
use FOG\Util\WimEdition;

/**
 * Trades the boot token of a WIM task for its values and one read token
 * (#3576).
 *
 * service/winpe/taskinfo.php serves it. A registered host gets its task from
 * status/hostgetkey.php and service/hostinfo.php. A computer with no host
 * record has no host key, so the FOG WinPE script posts the boot token of its
 * task (BootToken, ADR 0044) and its MACs here instead.
 *
 * The reply holds no host, domain, inventory or key data, and no plugin event
 * runs, because HOST_INFO_EXPOSE can add such data. The read token
 * (ContentToken) opens the files of one image on one storage node.
 *
 * The trade ends at the check-in: only a Queued task passes, and the write of
 * the read token has the same condition in its UPDATE. So a late call never
 * replaces the token of a deploy that runs. A second call before the check-in
 * replaces the first token, for a computer that lost the answer.
 *
 * One text answers every wrong token, MAC, source or task, so a caller cannot
 * learn which test failed. The log has a word for it, and never the token,
 * its hash or what was posted.
 *
 * @category WinpeTaskInfo
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class WinpeTaskInfo extends FOGBase
{
    /**
     * The most bytes the MAC field can have.
     *
     * @var int
     */
    private const MAX_MAC_BYTES = 1023;
    /**
     * The most MACs one computer can name.
     *
     * @var int
     */
    private const MAX_MACS = 32;

    /**
     * Answers service/winpe/taskinfo.php.
     *
     * The two fields are read with filter_input(), POST only: a token must
     * never be in a URL, and filter_input() gives what was sent, untrimmed.
     * INPUT_SERVER gives null on some CGI servers, so the rest is $_SERVER.
     *
     * @return void
     */
    public static function serve(): void
    {
        list($code, $body) = self::answer([
            'method' => $_SERVER['REQUEST_METHOD'] ?? null,
            'fogtoken' => filter_input(INPUT_POST, 'fogtoken'),
            'mac' => filter_input(INPUT_POST, 'mac'),
            'remote' => $_SERVER['REMOTE_ADDR'] ?? '',
        ]);
        http_response_code($code);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        if (405 === $code) {
            header('Allow: POST');
        }
        echo $body;
    }

    /**
     * The HTTP status and the body for one request.
     *
     * @param array $in method, fogtoken, mac and remote: what serve() reads.
     *                  A field that was not sent is null, an array is false
     * @param array $io the seams of ContentToken: rows, exec, isLocal, livePin
     *
     * @return array [int status, string body]
     */
    public static function answer(array $in, array $io = []): array
    {
        $remote = (string)($in['remote'] ?? '');
        if ('POST' !== ($in['method'] ?? null)) {
            return self::_refuse(405, _('This address accepts only POST.'), $remote, 'method');
        }
        $test = 'input';
        try {
            return self::_trade($in, $remote, $io, $test);
        } catch (\Throwable $e) {
            // Only the class: the message of a database error has values.
            return self::_unread($remote, $test . ' ' . self::shortName($e));
        }
    }

    /**
     * The tests, in order, and the trade. What throws here is a 503.
     *
     * @param array  $in     what answer() got
     * @param string $remote the address of the caller
     * @param array  $io     the seams
     * @param string $test   set to a word for the test that runs, for the log
     *
     * @return array [int status, string body]
     */
    private static function _trade(array $in, string $remote, array $io, string &$test): array
    {
        // Before any lookup: BootToken trims and lowercases what it gets.
        $token = WinpeConfig::postedToken($in['fogtoken'] ?? null);
        $macs = self::_macs($in['mac'] ?? null);
        if ('' === $token || [] === $macs) {
            return self::_deny($remote, $test);
        }
        // A read that fails gives null and does not throw. An empty device
        // makes the script take the first disk, and an empty list allows
        // every source, so null must not pass for empty.
        $test = 'setting';
        list($device, $sources) = self::getSetting(
            ['FOG_NONREG_DEVICE', 'FOG_HOSTKEY_ALLOWED_SOURCES']
        );
        if (null === $device || null === $sources) {
            return self::_unread($remote, $test);
        }
        // A storage node cannot store the read token.
        $test = 'node';
        if (NodeWrites::active()) {
            return self::_deny($remote, $test);
        }
        $test = 'source';
        if (!self::hostKeySourceAllowed($remote)) {
            return self::_deny($remote, $test);
        }
        $test = 'task';
        $Task = BootToken::taskFor($macs, $token);
        if (!self::_isWaitingDeploy($Task)) {
            return self::_deny($remote, $test);
        }
        $test = 'edition';
        $Shown = WimEdition::shownImage($Task);
        // A deleted edition is no refusal, and a read that fails looks like
        // one. The foreign key clears the ID of a deleted one.
        if (WimEdition::isTask($Task)
            && (int)$Task->get('wimEditionID') > 0
            && !$Shown->wasFound()
        ) {
            return self::_unread($remote, $test);
        }
        $test = 'image';
        $Image = $Task->getImage();
        $reason = self::_imageRefusal($Task, $Image, $Shown);
        if ('' !== $reason) {
            return self::_refuse(409, $reason, $remote, $test);
        }
        $test = 'storage';
        $unread = $raced = false;
        $io += [
            'rows' => static function (string $sql, array $binds) use (&$unread): array {
                $rows = ContentToken::rows($sql, $binds);
                // No rows is also what a query that failed gives.
                if (self::$DB->error) {
                    $unread = true;
                    throw new \RuntimeException('A read failed');
                }
                return $rows;
            },
            // ContentToken writes the hash with no condition of its own. The
            // task can check in, end or get a host after the tests above.
            'exec' => static function (string $sql, array $binds) use ($token, &$raced, &$test): bool {
                $test = 'write';
                self::$DB->query(
                    $sql . ' AND `taskStateID` = :queued AND `taskTokenHash` = :boot AND `taskHostID` IS NULL',
                    [],
                    $binds + [
                        ':queued' => (int)TaskState::getQueuedState(),
                        ':boot' => hash('sha256', $token),
                    ]
                );
                if (self::$DB->error) {
                    throw new \RuntimeException('A write failed');
                }
                $raced = 1 !== self::$DB->affectedRows();
                return !$raced;
            },
        ];
        // The node of the task, never another one.
        $StorageNode = $Task->getStorageNode();
        $reason = self::_storageRefusal($Task, $Image, $StorageNode, $io);
        // wimTransportRefusal() turns a read that throws into a reason.
        if ($unread) {
            return self::_unread($remote, $test);
        }
        if ('' !== $reason) {
            return self::_refuse(409, $reason, $remote, $test);
        }
        $test = 'manifest';
        // Before the write: what fails here must not replace a token.
        $values = self::_values($Task, $Image, (string)$Shown->get('name'), $device);
        $content = ContentToken::forTask($Task, $Task->getTaskType(), $Image, $StorageNode, true, $io);
        if ($raced) {
            return self::_deny($remote, 'race');
        }
        if (in_array('', $content, true)) {
            return self::_refuse(
                409,
                _('The server has no list of the files of this image.'),
                $remote,
                'manifest'
            );
        }
        $body = '';
        foreach ($values + $content as $name => $value) {
            // The format of service/hostinfo.php, which the script parses.
            // As in service/hostinfo.php: with the C locale, escapeshellarg()
            // drops every letter that is not ASCII.
            $body .= sprintf("[[ -z \$%s ]] && export %s='%s'\n", $name, $name, str_replace("'", "'\\''", (string)$value));
        }
        return [200, $body];
    }

    /**
     * The MACs of the posted field, lowercase with colons.
     *
     * No host is looked up: a registered or pending host can have the MAC,
     * and the task has none.
     *
     * @param mixed $raw the posted value
     *
     * @return string[] empty when the field is not usable
     */
    private static function _macs($raw): array
    {
        if (!is_string($raw) || '' === $raw || strlen($raw) > self::MAX_MAC_BYTES) {
            return [];
        }
        $macs = [];
        foreach (explode('|', $raw) as $mac) {
            if (1 === preg_match(MACAddress::PATTERN, $mac)) {
                $digits = strtolower((string)preg_replace('/[^[:xdigit:]]/', '', $mac));
                $macs[] = implode(':', str_split($digits, 2));
            }
        }
        return count($macs) > self::MAX_MACS ? [] : $macs;
    }

    /**
     * Is this a deploy of an unregistered computer that did not check in yet?
     *
     * @param Task $Task the task of the token, not valid when there is none
     *
     * @return bool
     */
    private static function _isWaitingDeploy(Task $Task): bool
    {
        // The script does not get isdebug here, so it would not stop for the
        // person before the first disk write.
        return $Task->isValid()
            && $Task->isHostless()
            && (int)$Task->get('stateID') === (int)TaskState::getQueuedState()
            && TaskType::DEPLOY === (int)$Task->get('typeID')
            && !ArchiveUnicast::selected($Task)
            && !$Task->get('firmwareFirst')
            && !$Task->isDebug();
    }

    /**
     * Why the image of the task cannot be deployed now, '' when it can.
     *
     * @param Task  $Task  the task
     * @param Image $Image its image, which holds the file
     * @param Image $Shown the edition of the task, or $Image when it has none.
     *                     Not valid when the edition is deleted
     *
     * @return string
     */
    private static function _imageRefusal(Task $Task, Image $Image, Image $Shown): string
    {
        // taskRefusal() tests the edition too, but it reads it again, and a
        // read that fails there refuses nothing.
        if (!$Image->isValid()
            || !$Image->get('isEnabled')
            || ($Shown->isValid() && !$Shown->get('isEnabled'))
        ) {
            return _('Image is not enabled');
        }
        // refusal() takes only a WIM image for this runner.
        foreach ([
            ImagingEngine::refusal($Image, false, ImagingEngine::RUNNER_WINPE, false),
            ImagingEngine::dataRefusal($Image, false),
            WimEdition::taskRefusal($Task, $Image),
        ] as $reason) {
            if ('' !== $reason) {
                return $reason;
            }
        }
        // taskRefusal() compares only the file. The edition can have another
        // index of the same file now.
        if (WimEdition::isTask($Task)
            && $Shown->isValid()
            && (int)$Shown->get('wimIndex') !== (int)$Task->get('wimIndex')
        ) {
            return _('The edition of this image changed after this task was created. Create the task again.');
        }
        return '';
    }

    /**
     * Why the storage node of the task cannot send the image, '' when it can.
     *
     * @param Task        $Task        the task
     * @param Image       $Image       its image
     * @param StorageNode $StorageNode its node
     * @param array       $io          the seams
     *
     * @throws \PDOException when the storage paths cannot be read
     *
     * @return string
     */
    private static function _storageRefusal(Task $Task, Image $Image, StorageNode $StorageNode, array $io): string
    {
        try {
            // Only the machine of the node can check its mount.
            StoragePaths::resolve(
                $Image,
                $StorageNode,
                FosTlsPin::ownsHost((string)$StorageNode->get('ip'))
            );
        } catch (\PDOException $e) {
            // A \RuntimeException too, but it is no reason to show.
            throw $e;
        } catch (\RuntimeException $e) {
            return StoragePaths::screenText($e, $StorageNode);
        }
        $config = WinpeConfig::values(WinpeConfig::requestWeb());
        return ImagingEngine::wimTransportRefusal(
            $Task,
            $Task->getTaskType(),
            $Image,
            $StorageNode,
            (string)($config['web'] ?? ''),
            (string)($config['pin'] ?? ''),
            $io
        );
    }

    /**
     * What the script gets with the read token, by the name it reads. A value
     * that does not apply is ''.
     *
     * @param Task   $Task   the task
     * @param Image  $Image  its image
     * @param string $name   the image name that a person sees
     * @param string $device the setting FOG_NONREG_DEVICE
     *
     * @return array<string, string>
     */
    private static function _values(Task $Task, Image $Image, string $name, string $device): array
    {
        return [
            'type' => 'down',
            // The script posts it at the check-in.
            'fogtaskid' => (string)$Task->get('id'),
            'imgid' => (string)$Task->get('imageID'),
            'imagename' => $name,
        ] + BootMenuBase::wimApplyValues($Task, $Image) + [
            'diskselect' => 2 === (int)$Task->get('diskselect') ? 'multi' : '',
            'fdrive' => $device,
            'shutdown' => $Task->get('shutdown') ? '1' : '',
        ];
    }

    /**
     * The one answer to a wrong token, MAC, source or task.
     *
     * @param string $remote the address of the caller
     * @param string $test   a word for the test that failed, for the log
     *
     * @return array [int status, string body]
     */
    private static function _deny(string $remote, string $test): array
    {
        return self::_refuse(
            403,
            _('The server refused the task token of this computer. Start the deploy again from the boot menu.'),
            $remote,
            $test
        );
    }

    /**
     * The answer when a read or a write failed.
     *
     * @param string $remote the address of the caller
     * @param string $test   a word for what failed, for the log
     *
     * @return array [int status, string body]
     */
    private static function _unread(string $remote, string $test): array
    {
        return self::_refuse(503, _('The server could not read this task.'), $remote, $test);
    }

    /**
     * A refusal, with its log line.
     *
     * @param int    $code   the HTTP status
     * @param string $text   the text for the person at the computer
     * @param string $remote the address of the caller
     * @param string $test   a word for the test that failed
     *
     * @return array [int status, string body]
     */
    private static function _refuse(int $code, string $text, string $remote, string $test): array
    {
        error_log("FOG WinPE task info: refused $remote: $test");
        return [$code, $text];
    }
}
