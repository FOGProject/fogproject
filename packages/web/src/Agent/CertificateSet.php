<?php
/**
 * Client certificates for an enrolled agent: the list and the results.
 *
 * PHP version 7.4+
 *
 * @category CertificateSet
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Agent;

use FOG\Assign\Resolver;
use FOG\Audit\Audit;
use FOG\Base\FOGBase;
use FOG\Items\Certificate;
use FOG\Items\Host;
use FOG\Util\HardwareCatalogJson;

/**
 * The certificates capability (ADR 0073, fog-agent design 0023): the CA
 * certificates that the computer has to trust, and what it did with each.
 *
 * The agent removes a certificate that it installed and that is not in the
 * list. A short list therefore removes certificates, and that can cut a
 * computer off its network. So the list is complete or it is not sent: every
 * error ends in no block, and an empty list means that nothing is granted.
 *
 * @category CertificateSet
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class CertificateSet extends FOGBase
{
    /**
     * What the agent may report for one certificate.
     */
    const STATUS_CONVERGED = 'converged';
    const STATUS_REMOVED = 'removed';
    const STATUSES = [
        'converged', 'installed', 'removed', 'held', 'unsupported', 'failed'
    ];

    /**
     * The statuses that have a reason.
     */
    const REASON_STATUSES = ['held', 'unsupported', 'failed'];

    /**
     * The statuses that are still answered with ok for a certificate that the
     * host does not have: the agent has it in its own record.
     */
    const UNMATCHED_STATUSES = ['removed', 'held'];

    /**
     * Longest reason kept, in characters.
     */
    const MAX_REASON = 255;

    /**
     * Most bytes of DER in the list of one host. The agent reads 1 MiB of an
     * answer, and a larger one would cost the host its tasks too.
     */
    const MAX_LIST_BYTES = 262144;

    /**
     * How long the same reason for no list stays out of the log.
     */
    const LOG_SECONDS = 86400;

    /**
     * The block of the state, or null to send none.
     *
     * @param Host $Host the principal
     *
     * @return array|null
     */
    public static function desired(Host $Host)
    {
        $hostID = (int)$Host->get('id');
        try {
            return ['certificates' => self::certificatesOf($hostID)];
        } catch (\Throwable $e) {
            // Only this block is lost. The rest of the state still goes. The
            // line names no host: one cause can hold for hundreds of them, and
            // logFaultOnce() finds a line only near the end of the log. The
            // Certificates tab of a host shows its reason.
            self::logFaultOnce(
                'FOG agent certificates: a host gets no list: ' . $e->getMessage(),
                self::LOG_SECONDS
            );
            return null;
        }
    }

    /**
     * Every certificate of a host, as the agent gets them, by ID.
     *
     * The host tab calls this too, to say why a host gets no list.
     *
     * @param int $hostID the host
     *
     * @throws \RuntimeException when a certificate cannot be read, when the
     *                           list is too large, or when a read fails
     *
     * @return array
     */
    public static function certificatesOf(int $hostID): array
    {
        $resolved = Resolver::resolveCertificates([$hostID]);
        if (!isset($resolved[$hostID])) {
            throw new \RuntimeException(_('The certificates of the host could not be read.'));
        }
        $ids = array_map('intval', $resolved[$hostID]);
        if (!$ids) {
            return [];
        }
        sort($ids);
        $rows = [];
        foreach (
            HardwareCatalogJson::rows(
                'SELECT `certID`, `certName`, `certKind`, `certSha256`, `certDer` '
                . 'FROM `certificates` WHERE `certID` IN (' . implode(',', $ids) . ')'
            ) as $row
        ) {
            $rows[(int)$row['certID']] = $row;
        }
        $out = [];
        $bytes = 0;
        foreach ($ids as $id) {
            // A bundle item has no foreign key, so a certificate can be gone.
            $row = $rows[$id] ?? null;
            $der = null === $row ? false : base64_decode((string)$row['certDer'], true);
            if (false === $der
                || '' === $der
                || !hash_equals((string)$row['certSha256'], hash('sha256', $der))
                || !in_array($row['certKind'], [Certificate::ROOT, Certificate::INTERMEDIATE], true)
                // One bad byte here would cost the host its whole state.
                || !mb_check_encoding((string)$row['certName'], 'UTF-8')
            ) {
                throw new \RuntimeException(
                    sprintf(_('Certificate %d cannot be read.'), $id)
                );
            }
            $bytes += strlen($der);
            $out[] = [
                'id' => $id,
                'name' => (string)$row['certName'],
                'kind' => (string)$row['certKind'],
                'sha256' => (string)$row['certSha256'],
                'der' => (string)$row['certDer']
            ];
        }
        if ($bytes > self::MAX_LIST_BYTES) {
            throw new \RuntimeException(
                sprintf(
                    _('The certificates of the host are too large together. The limit is %d bytes.'),
                    self::MAX_LIST_BYTES
                )
            );
        }

        return $out;
    }

    /**
     * Records what the agent did with one certificate (ADR 0073).
     *
     * A report is stored for a certificate that the host gets, or for one that
     * has a result row of this host, when the ID and the SHA-256 name the
     * same certificate. Any other removed or held report gets an audit line
     * only.
     *
     * @param Host  $Host          the host the certificate of the agent bound
     * @param int   $certificateID the certificate reported on
     * @param array $body          the reported result
     *
     * @throws \RuntimeException with an HTTP code when refused or not stored
     *
     * @return string the status
     */
    public static function report(Host $Host, $certificateID, array $body)
    {
        $hostID = (int)$Host->get('id');
        $certificateID = (int)$certificateID;
        $status = self::_text($body['status'] ?? '');
        $sha256 = strtolower(self::_text($body['sha256'] ?? ''));
        // One line, and no character that the utf8mb3 column cannot hold.
        $reason = mb_substr(
            trim(
                (string)preg_replace(
                    '/[\x00-\x1F\x7F]+|[^\x00-\x{FFFF}]/u',
                    ' ',
                    self::_text($body['details'] ?? '')
                )
            ),
            0,
            self::MAX_REASON
        );
        if (!in_array($status, self::REASON_STATUSES, true)) {
            $reason = '';
        }

        $resolved = Resolver::resolveCertificates([$hostID])[$hostID] ?? [];
        $certificate = HardwareCatalogJson::rows(
            'SELECT `certName`, `certSha256` FROM `certificates` WHERE `certID` = ?',
            [$certificateID]
        )[0] ?? null;
        $known = in_array($certificateID, array_map('intval', $resolved), true)
            || HardwareCatalogJson::rows(
                'SELECT `cstID` FROM `certificateStatus` '
                . 'WHERE `cstHostID` = ? AND `cstCertificateID` = ? LIMIT 1',
                [$hostID, $certificateID]
            );
        if (!$known
            || null === $certificate
            || !hash_equals((string)$certificate['certSha256'], $sha256)
        ) {
            if (!in_array($status, self::UNMATCHED_STATUSES, true)) {
                throw new \RuntimeException('not in this host\'s certificate list', 404);
            }
            // The fingerprint is the reporter's own text.
            self::_audit(
                $Host,
                sprintf(
                    'client certificate %d with SHA-256 "%s" %s, not a certificate of this host%s',
                    $certificateID,
                    substr((string)preg_replace('/[^a-f0-9]/', '', $sha256), 0, 64),
                    $status,
                    '' === $reason ? '' : ': ' . $reason
                )
            );
            return $status;
        }
        if (!in_array($status, self::STATUSES, true)) {
            throw new \RuntimeException('unknown status', 400);
        }

        // Each system of a computer has its own result.
        $row = [$hostID, $certificateID, Seat::currentOS()];
        if (self::STATUS_REMOVED === $status) {
            self::_write(
                'DELETE FROM `certificateStatus` '
                . 'WHERE `cstHostID` = ? AND `cstCertificateID` = ? AND `cstOS` = ?',
                $row
            );
        } else {
            $now = self::niceDate()->setTimezone(self::storageTimeZone())
                ->format('Y-m-d H:i:s');
            self::_write(
                'INSERT INTO `certificateStatus` (`cstHostID`, `cstCertificateID`, '
                . '`cstOS`, `cstStatus`, `cstReason`, `cstSha256`, `cstChecked`) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE '
                . '`cstStatus` = VALUES(`cstStatus`), `cstReason` = VALUES(`cstReason`), '
                . '`cstSha256` = VALUES(`cstSha256`), `cstChecked` = VALUES(`cstChecked`)',
                array_merge($row, [$status, $reason, $sha256, $now])
            );
        }
        // A converged certificate is not news.
        if (self::STATUS_CONVERGED !== $status) {
            self::_audit(
                $Host,
                sprintf(
                    'client certificate "%s" (SHA-256 %s) %s%s',
                    (string)$certificate['certName'],
                    $sha256,
                    $status,
                    '' === $reason ? '' : ': ' . $reason
                )
            );
        }

        return $status;
    }

    /**
     * A reported value as text. Any other type is no value.
     *
     * @param mixed $value the value of the request body
     *
     * @return string
     */
    private static function _text($value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * Runs one write, and fails the report when it is refused, so that the
     * agent sends it again.
     *
     * @param string $sql    the statement
     * @param array  $params the values to bind
     *
     * @throws \RuntimeException 500
     *
     * @return void
     */
    private static function _write(string $sql, array $params): void
    {
        $q = self::$DB->link()->prepare($sql);
        if (!$q || !$q->execute($params)) {
            throw new \RuntimeException('the result could not be stored', 500);
        }
    }

    /**
     * One audit line on the host.
     *
     * @param Host   $Host the host
     * @param string $text what happened
     *
     * @return void
     */
    private static function _audit(Host $Host, string $text): void
    {
        Audit::record(
            [
                'type' => 'agent.result',
                'subjectType' => 'host',
                'subjectID' => (int)$Host->get('id'),
                'subjectLabel' => (string)$Host->get('name'),
                'renderable' => 1,
                'text' => mb_substr($text, 0, Audit::MAX_DETAIL),
                'authSource' => Principal::AUTH_SOURCE
            ]
        );
    }
}
