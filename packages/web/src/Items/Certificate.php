<?php
/**
 * A CA certificate for the computers (#4440).
 *
 * PHP version 7.4+
 *
 * @category Certificate
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Items;

use FOG\Assign\Resolver;
use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGController;
use FOG\Router\HTTPResponseCodes;
use FOG\Util\HardwareCatalogJson;

/**
 * A CA certificate for the computers (ADR 0073).
 *
 * An administrator gives the file, the name and the description. FOG reads
 * the other fields from the certificate, and nothing changes them later: a
 * renewed CA is a new entry. A private key is refused before anything is
 * stored, and no message of this class holds a part of the file.
 *
 * @category Certificate
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Certificate extends FOGController
{
    /**
     * A certificate that its own key signed. It goes in the root store.
     */
    const ROOT = 'root';
    /**
     * A CA certificate that another CA signed.
     */
    const INTERMEDIATE = 'intermediate';
    /**
     * The largest certificate, in bytes of DER (the agent design, #114).
     */
    const MAX_BYTES = 16384;
    /**
     * The largest file that FOG reads. A PEM file can hold text around the
     * certificate.
     */
    const MAX_FILE_BYTES = 262144;
    /**
     * The days before the end in which the list marks a certificate.
     */
    const ENDS_SOON_DAYS = 60;
    /**
     * The fields that FOG reads from the certificate.
     */
    const READ_FIELDS = ['kind', 'subject', 'issuer', 'serial', 'sha256', 'validFrom', 'validTo', 'der'];
    /**
     * The start of an RSA signature value, before the digest, for the two
     * digests that a crypto policy can refuse.
     */
    const OLD_DIGESTS = [
        // sha1WithRSAEncryption
        '2a864886f70d010105' => ['sha1', '3021300906052b0e03021a05000414'],
        // md5WithRSAEncryption
        '2a864886f70d010104' => ['md5', '3020300c06082a864886f70d020505000410'],
    ];
    /**
     * The certificates table.
     *
     * @var string
     */
    protected $databaseTable = 'certificates';
    /**
     * The fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'certID',
        'name' => 'certName',
        'description' => 'certDescription',
        'kind' => 'certKind',
        'subject' => 'certSubject',
        'issuer' => 'certIssuer',
        'serial' => 'certSerial',
        'sha256' => 'certSha256',
        'validFrom' => 'certValidFrom',
        'validTo' => 'certValidTo',
        'der' => 'certDer',
        'createdBy' => 'certCreatedBy',
        'createdTime' => 'certCreatedTime'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'name',
        'der'
    ];

    /**
     * Locks a certificate that goes into a bundle, until the write ends.
     *
     * bundleItems has no foreign key to certificates. Without the lock, a
     * delete at the same time leaves an item with no certificate, and the
     * hosts of the bundle then get no list at all (ADR 0073).
     *
     * @param int $id the certificate
     *
     * @throws \RuntimeException code 409 when it is deleted
     *
     * @return void
     */
    public static function lockForBundleAssignment(int $id): void
    {
        $row = self::$DB->query(
            'SELECT `certID` FROM `certificates` WHERE `certID` = :id FOR UPDATE',
            [],
            [':id' => $id]
        )->fetch()->get();
        if (empty($row['certID'])) {
            throw new \RuntimeException(_('The certificate no longer exists.'), 409);
        }
    }

    /**
     * The one check of a change to who gets a certificate (ADR 0073).
     *
     * A grant to a host or a group, a certificate put into a bundle, and a
     * grant of a bundle that holds one need certificate.edit, and so does
     * each removal. A write that changes no grant passes. Registration and
     * the services have no signed-in user, and change membership only.
     *
     * @param array $added   the certificate ids that the write grants
     * @param array $removed the certificate ids that the write takes away
     *
     * @throws \Exception code 403 when a signed-in user lacks the right
     *
     * @return void
     */
    public static function assertGrantable(array $added, array $removed = []): void
    {
        if (!$added && !$removed) {
            return;
        }
        Authorization::assertActorPermission('certificate.edit', self::grantRefusal());
    }

    /**
     * Refuses deleting a certificate that a host or a group outside the
     * user's sites gets, by its own grant or through a bundle, as for a
     * printer (ADR 0073).
     *
     * @param array $ids the certificate ids about to be deleted
     *
     * @throws \Exception code 403 for a grant outside the user's sites
     *
     * @return void
     */
    public static function assertDeleteInScope(array $ids): void
    {
        $ids = self::positiveIntIds($ids);
        if (!$ids) {
            return;
        }
        $refuse = static function () {
            throw new \Exception(
                _('A host or a group outside your sites gets this certificate, so you cannot delete it.'),
                HTTPResponseCodes::HTTP_FORBIDDEN
            );
        };
        $in = implode(',', $ids);
        foreach (self::_idColumn("SELECT `caHostID` AS `id` FROM `certificateAssoc` WHERE `caCertificateID` IN ($in)") as $id) {
            if (!Authorization::objectInScope('host', $id)) {
                $refuse();
            }
        }
        foreach (
            self::_idColumn(
                "SELECT `gcaGroupID` AS `id` FROM `groupCertificateAssoc` WHERE `gcaCertificateID` IN ($in)"
            ) as $id
        ) {
            if (!Authorization::objectInScope('group', $id) || (new Group($id))->hasMembersOutsideScope()) {
                $refuse();
            }
        }
        foreach (
            self::_idColumn(
                'SELECT `biBundleID` AS `id` FROM `bundleItems` WHERE `biType` = \''
                . BundleItem::TYPE_CERTIFICATE . "' AND `biItemID` IN ($in)"
            ) as $id
        ) {
            if ((new Bundle($id))->hasGrantorsOutsideScope()) {
                $refuse();
            }
        }
    }

    /**
     * The certificates that the delete of a host, a group, a bundle or a
     * hardware model takes away, as their names.
     *
     * @param string $type host, group, bundle or hardwaremodel
     * @param int    $id   the object
     *
     * @return string[] by name
     */
    public static function namesGivenBy(string $type, int $id): array
    {
        $bundles = 'SELECT `biItemID` FROM `bundleItems` WHERE `biType` = \''
            . BundleItem::TYPE_CERTIFICATE . '\' AND `biBundleID` ';
        switch ($type) {
            case 'host':
                $ids = Resolver::resolveCertificates([$id])[$id] ?? [];
                if (!$ids) {
                    return [];
                }
                $where = implode(',', self::positiveIntIds($ids));
                break;
            case 'group':
                $where = "SELECT `gcaCertificateID` FROM `groupCertificateAssoc` WHERE `gcaGroupID` = $id"
                    . " UNION $bundles IN (SELECT `gbaBundleID` FROM `groupBundleAssoc` WHERE `gbaGroupID` = $id)";
                break;
            case 'bundle':
                $where = "$bundles = $id";
                break;
            case 'hardwaremodel':
                $where = "$bundles IN (SELECT `hmbaBundleID` FROM `hardwareModelBundleAssoc`"
                    . " WHERE `hmbaModelID` = $id)";
                break;
            default:
                return [];
        }
        $names = [];
        foreach (
            HardwareCatalogJson::rows(
                "SELECT `certName` FROM `certificates` WHERE `certID` IN ($where) ORDER BY `certName`"
            ) as $row
        ) {
            $names[] = (string)$row['certName'];
        }
        return $names;
    }

    /**
     * How many hosts get at least one of these certificates, by their own
     * grant, a group or a bundle. A bounded user counts their own hosts: a
     * delete is refused anyway when another host or group has one.
     *
     * @param int[] $ids the certificates
     *
     * @return int
     */
    public static function hostsReached(array $ids): int
    {
        $hosts = self::_idColumn('SELECT `hostID` AS `id` FROM `hosts`');
        $scope = Authorization::scopedObjectIDs('host');
        if (null !== $scope) {
            $hosts = array_intersect($hosts, array_map('intval', (array)$scope));
        }
        $ids = self::positiveIntIds($ids);
        $count = 0;
        foreach (Resolver::resolveCertificates(array_values($hosts)) as $held) {
            $count += array_intersect($held, $ids) ? 1 : 0;
        }
        return $count;
    }

    /**
     * The ids of a read, or an exception: a failed read must not pass a
     * check.
     *
     * @param string $sql a statement that selects `id`
     *
     * @return int[]
     */
    private static function _idColumn(string $sql): array
    {
        return array_values(
            array_unique(self::positiveIntIds(array_column(HardwareCatalogJson::rows($sql), 'id')))
        );
    }

    /**
     * Why a user cannot change who gets a certificate.
     *
     * @return string
     */
    public static function grantRefusal(): string
    {
        return _(
            'You cannot change which computers get a client certificate. '
            . 'This needs the right to edit client certificates.'
        );
    }

    /**
     * Reads one certificate from an uploaded file.
     *
     * The bytes are PEM, DER, or DER in base64 (the API and the table hold
     * it that way). The answer has the key `refusal` and nothing else when
     * the file is refused. Else it has the READ_FIELDS, with validFrom and
     * validTo as Unix seconds.
     *
     * @param string $bytes the bytes of the file
     *
     * @return array
     */
    public static function parse(string $bytes): array
    {
        // First, so that a file with a private key is always named as one.
        if (preg_match('/-----BEGIN [^-\r\n]*PRIVATE KEY|PuTTY-User-Key-File/i', $bytes)) {
            return self::_refused(self::_keyText());
        }
        if (strlen($bytes) > self::MAX_FILE_BYTES) {
            return self::_refused(self::_sizeText());
        }
        $block = '/-----BEGIN (?:X509 )?CERTIFICATE-----([^-]*)-----END /';
        if (1 === preg_match($block, $bytes, $m)) {
            // A block of any kind, or bytes that are no text, can hold another
            // certificate. Text around the block is usual.
            if (substr_count($bytes, '-----BEGIN ') > 1
                || preg_match('/[\x00-\x08\x0e-\x1f]/', $bytes)
            ) {
                return self::_refused(self::_manyText());
            }
            $der = self::_fromBase64($m[1]);
        } elseif ("\x30" === substr($bytes, 0, 1)) {
            $der = $bytes;
        } else {
            $der = self::_fromBase64($bytes);
        }
        $outer = self::_element($der, 0);
        if (null === $outer || 0x30 !== $outer['tag']) {
            return self::_refused(self::_noneText());
        }
        if (self::_isPrivateKey($der, $outer)) {
            return self::_refused(self::_keyText());
        }
        $length = $outer['start'] + $outer['length'];
        if ($length > strlen($der)) {
            return self::_refused(self::_noneText());
        }
        if ($length < strlen($der)) {
            // A second certificate, or other data, follows the first one.
            return self::_refused(
                null === self::_read(substr($der, 0, $length))
                    ? self::_noneText()
                    : self::_manyText()
            );
        }
        if ($length > self::MAX_BYTES) {
            return self::_refused(self::_sizeText());
        }
        $info = self::_read($der);
        if (null === $info) {
            return self::_refused(self::_noneText());
        }
        // openssl also reads a looser form, which the agent refuses, and which
        // gives one certificate two fingerprints. What it writes is strict.
        $written = @openssl_x509_export(self::_pem($der), $pem) && preg_match($block, $pem, $m)
            ? self::_fromBase64($m[1])
            : '';
        self::_forgetErrors();
        if ('' === $written) {
            return self::_refused(self::_noneText());
        }
        $der = $written;
        if ((int)$info['validTo_time_t'] <= time()) {
            return self::_refused(_('This certificate has ended. Upload the certificate that replaces it.'));
        }
        $signedByItself = self::_signedByItself($der, $info);
        if (null === $signedByItself) {
            return self::_refused(_('FOG cannot check the signature of this certificate.'));
        }
        if (!$signedByItself
            && 0 !== strpos((string)($info['extensions']['basicConstraints'] ?? ''), 'CA:TRUE')
        ) {
            return self::_refused(
                _('This is not a CA certificate. Upload the CA certificate that signed it: the computers need that one.')
            );
        }
        // The agent compares the two names of a root, and refuses this one.
        if ($signedByItself && !self::_sameNames($der)) {
            return self::_refused(
                _('This certificate is signed by its own key, but it names another issuer. Computers do not trust it.')
            );
        }
        return [
            'kind' => $signedByItself ? self::ROOT : self::INTERMEDIATE,
            'subject' => self::_nameText((array)($info['subject'] ?? [])),
            'issuer' => self::_nameText((array)($info['issuer'] ?? [])),
            'serial' => substr((string)($info['serialNumberHex'] ?? ''), 0, 250),
            'sha256' => hash('sha256', $der),
            'validFrom' => max(0, (int)$info['validFrom_time_t']),
            'validTo' => (int)$info['validTo_time_t'],
            'der' => base64_encode($der)
        ];
    }

    /**
     * The certificate of an uploaded file, as the table holds it.
     *
     * Every writer calls this before it gives the value to set(): a debug
     * log writes each value that set() takes, and a refused file can hold a
     * private key.
     *
     * @param mixed $bytes the file, or the `der` of an API request
     *
     * @throws \InvalidArgumentException with code 400 for a refused file
     *
     * @return string
     */
    public static function accept($bytes): string
    {
        $read = self::parse(is_string($bytes) ? $bytes : '');
        if (isset($read['refusal'])) {
            throw new \InvalidArgumentException($read['refusal'], HTTPResponseCodes::HTTP_BAD_REQUEST);
        }
        return $read['der'];
    }

    /**
     * Whether a certificate ended, or ends within ENDS_SOON_DAYS.
     *
     * @param string $validTo the stored end
     *
     * @return string 'ended', 'soon' or ''
     */
    public static function endState(string $validTo): string
    {
        if (!self::validDate($validTo)) {
            return '';
        }
        $left = self::niceDate($validTo)->getTimestamp() - time();
        if ($left <= 0) {
            return 'ended';
        }
        return $left <= self::ENDS_SOON_DAYS * 86400 ? 'soon' : '';
    }

    /**
     * The words for a kind.
     *
     * @param string $kind the stored kind
     *
     * @return string
     */
    public static function kindLabel(string $kind): string
    {
        return self::ROOT === $kind ? _('Root') : _('Intermediate');
    }

    /**
     * Stores the certificate.
     *
     * A new entry takes every certificate field from the certificate. An
     * existing entry keeps them: a writer that changes one is refused, also a
     * writer that reaches no page and no route.
     *
     * @return bool|object
     */
    public function save()
    {
        $name = $this->_assertName();
        $stored = $this->_stored();
        if (null === $stored) {
            $this->_fill();
            $this->plainInsert();
        } else {
            $this->_assertSame($stored);
        }
        $saved = parent::save();
        if ($saved && null === $stored) {
            $this->_audit(Audit::CERTIFICATE_UPLOADED, '');
        } elseif ($saved && $name !== $stored['certName']) {
            $this->_audit(
                Audit::CERTIFICATE_RENAMED,
                sprintf('name "%s" -> "%s", ', $stored['certName'], $name)
            );
        }
        return $saved;
    }

    /**
     * Refuses a name that cannot be stored.
     *
     * @throws \InvalidArgumentException with code 400
     *
     * @return string the name
     */
    private function _assertName(): string
    {
        $name = trim((string)$this->get('name'));
        if ('' === $name) {
            throw new \InvalidArgumentException(_('A name is required.'), HTTPResponseCodes::HTTP_BAD_REQUEST);
        }
        if (mb_strlen($name, 'UTF-8') > 250) {
            throw new \InvalidArgumentException(
                _('The name is longer than 250 characters.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        if ($name !== (string)$this->get('name')) {
            $this->set('name', $name);
        }
        return $name;
    }

    /**
     * The row of this entry as the table has it, or null for a new entry.
     *
     * @return array|null
     */
    private function _stored(): ?array
    {
        if ((int)$this->get('id') < 1) {
            return null;
        }
        $q = self::$DB->link()->prepare('SELECT * FROM `certificates` WHERE `certID` = ?');
        $q->execute([(int)$this->get('id')]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);
        $q->closeCursor();
        return is_array($row) ? $row : null;
    }

    /**
     * Reads the certificate of a new entry into its fields.
     *
     * @throws \InvalidArgumentException with code 400 for a refused
     *                                   certificate, 409 for a stored one
     *
     * @return void
     */
    private function _fill(): void
    {
        $read = self::parse((string)$this->get('der'));
        if (isset($read['refusal'])) {
            throw new \InvalidArgumentException($read['refusal'], HTTPResponseCodes::HTTP_BAD_REQUEST);
        }
        $q = self::$DB->link()->prepare('SELECT COUNT(*) FROM `certificates` WHERE `certSha256` = ?');
        $q->execute([$read['sha256']]);
        $held = (int)$q->fetchColumn();
        $q->closeCursor();
        if ($held > 0) {
            throw new \InvalidArgumentException(
                _('FOG already has this certificate.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
        foreach (['validFrom', 'validTo'] as $field) {
            // The year 9999 is the largest that a datetime holds, in any zone.
            $read[$field] = (new \DateTime('@' . min($read[$field], 253402214400)))
                ->setTimezone(self::storageTimeZone())
                ->format('Y-m-d H:i:s');
        }
        foreach (self::READ_FIELDS as $field) {
            $this->set($field, $read[$field]);
        }
    }

    /**
     * Refuses a change of anything but the name and the description.
     *
     * @param array $stored the row as the table has it
     *
     * @throws \InvalidArgumentException with code 400
     *
     * @return void
     */
    private function _assertSame(array $stored): void
    {
        foreach (array_merge(self::READ_FIELDS, ['createdBy', 'createdTime']) as $field) {
            if ((string)$this->get($field) !== (string)$stored[$this->databaseFields[$field]]) {
                throw new \InvalidArgumentException(
                    _('Only the name and the description of a certificate can change. Upload a renewed certificate as a new one.'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
        }
    }

    /**
     * Records an upload or a rename, with the fingerprint.
     *
     * @param string $type the Audit type
     * @param string $text what changed, before the fingerprint
     *
     * @return void
     */
    private function _audit(string $type, string $text): void
    {
        Audit::recordAside(
            [
                'type' => $type,
                'subjectType' => 'certificate',
                'subjectID' => (int)$this->get('id'),
                'subjectLabel' => (string)$this->get('name'),
                'permission' => Audit::CERTIFICATE_UPLOADED === $type ? 'certificate.create' : 'certificate.edit',
                'text' => $text . self::auditText((string)$this->get('sha256')),
                'affectedCount' => 1,
                'renderable' => 1
            ]
        );
    }

    /**
     * The fingerprint, as an audit row shows it.
     *
     * @param string $sha256 the SHA-256 of the certificate
     *
     * @return string
     */
    public static function auditText(string $sha256): string
    {
        return 'SHA-256 ' . $sha256;
    }

    /**
     * The answer for a refused file.
     *
     * @param string $why the reason
     *
     * @return array
     */
    private static function _refused(string $why): array
    {
        return ['refusal' => $why];
    }

    /**
     * The refusal of a private key.
     *
     * @return string
     */
    private static function _keyText(): string
    {
        return _('This file holds a private key. FOG stored nothing. Upload the certificate only.');
    }

    /**
     * The refusal of a file with more than one certificate.
     *
     * @return string
     */
    private static function _manyText(): string
    {
        return _('This file holds more than one certificate. Upload each certificate in its own file.');
    }

    /**
     * The refusal of a file with no certificate.
     *
     * @return string
     */
    private static function _noneText(): string
    {
        return _('This file holds no certificate that FOG can read. Upload one certificate as PEM or DER.');
    }

    /**
     * The refusal of a certificate that is too large.
     *
     * @return string
     */
    private static function _sizeText(): string
    {
        return _('This certificate is larger than 16 KiB.');
    }

    /**
     * The bytes of a base64 text, or '' when it is not one.
     *
     * @param string $text the text
     *
     * @return string
     */
    private static function _fromBase64(string $text): string
    {
        return (string)base64_decode((string)preg_replace('/\s+/', '', $text), true);
    }

    /**
     * One DER element.
     *
     * @param string $der the data
     * @param int    $at  where the element starts
     *
     * @return array|null tag, start and length of its content. null when
     *                    there is none
     */
    private static function _element(string $der, int $at): ?array
    {
        if (strlen($der) < $at + 2) {
            return null;
        }
        $length = ord($der[$at + 1]);
        $start = $at + 2;
        if ($length > 0x80) {
            $count = $length & 0x7f;
            if ($count > 4 || strlen($der) < $start + $count) {
                return null;
            }
            $length = (int)hexdec(bin2hex(substr($der, $start, $count)));
            $start += $count;
        }
        return ['tag' => ord($der[$at]), 'start' => $start, 'length' => $length];
    }

    /**
     * Whether the issuer and the subject are the same bytes, as the agent
     * compares them. The same text in another string type is another name.
     *
     * @param string $der the certificate
     *
     * @return bool
     */
    private static function _sameNames(string $der): bool
    {
        $outer = self::_element($der, 0);
        $body = self::_element($der, $outer['start'] ?? 0);
        $at = $body['start'] ?? 0;
        $parts = [];
        // The serial number, the algorithm, the issuer, the dates, the subject.
        while (null !== $body && count($parts) < 5) {
            $part = self::_element($der, $at);
            if (null === $part) {
                return false;
            }
            $end = $part['start'] + $part['length'];
            // The version, which an old certificate does not have.
            if (0xa0 !== $part['tag']) {
                $parts[] = substr($der, $at, $end - $at);
            }
            $at = $end;
        }
        return 5 === count($parts) && $parts[2] === $parts[4];
    }

    /**
     * Whether DER data is a private key, or a PKCS#12 file, which holds one.
     *
     * Both start with a version number of one byte. An encrypted PKCS#8 key
     * starts with an algorithm, and then has the encrypted bytes.
     *
     * @param string $der   the data
     * @param array  $outer its first element
     *
     * @return bool
     */
    private static function _isPrivateKey(string $der, array $outer): bool
    {
        $first = self::_element($der, $outer['start']);
        if (null === $first) {
            return false;
        }
        if (0x02 === $first['tag']) {
            return 1 === $first['length'];
        }
        $second = self::_element($der, $first['start'] + $first['length']);
        return 0x30 === $first['tag'] && null !== $second && 0x04 === $second['tag'];
    }

    /**
     * What openssl reads from a certificate.
     *
     * @param string $der the certificate
     *
     * @return array|null null when it is no certificate
     */
    private static function _read(string $der): ?array
    {
        $info = @openssl_x509_parse(self::_pem($der));
        self::_forgetErrors();
        return is_array($info) && isset($info['validFrom_time_t'], $info['validTo_time_t']) ? $info : null;
    }

    /**
     * A certificate as PEM. openssl reads a file when a text starts with
     * file://, so it gets this text and never the uploaded one.
     *
     * @param string $der the certificate
     *
     * @return string
     */
    private static function _pem(string $der): string
    {
        return "-----BEGIN CERTIFICATE-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END CERTIFICATE-----\n";
    }

    /**
     * Whether the key of the certificate made its signature.
     *
     * @param string $der  the certificate
     * @param array  $info what openssl reads from it
     *
     * @return bool|null null when FOG cannot tell
     */
    private static function _signedByItself(string $der, array $info): ?bool
    {
        $pem = self::_pem($der);
        $key = @openssl_pkey_get_public($pem);
        // The second text names its public key.
        $answer = false === $key ? -1 : @openssl_x509_verify($pem, $pem);
        if (1 !== $answer && false !== $key && self::_oldSignature($der, $key)) {
            $answer = 1;
        }
        self::_forgetErrors();
        if (1 === $answer) {
            return true;
        }
        // A key of another type cannot have made the signature, and openssl
        // reports that as an error. The names tell it from a signature that
        // openssl does not know.
        return 0 === $answer || ($info['subject'] ?? null) !== ($info['issuer'] ?? null) ? false : null;
    }

    /**
     * Whether the key made an RSA signature with SHA-1 or MD5.
     *
     * The crypto policy of a distribution can refuse these digests. An old
     * root has one, and nobody relies on the signature of a root.
     *
     * @param string $der the certificate
     * @param mixed  $key its public key
     *
     * @return bool
     */
    private static function _oldSignature(string $der, $key): bool
    {
        $outer = self::_element($der, 0);
        $body = self::_element($der, $outer['start'] ?? 0);
        if (null === $body) {
            return false;
        }
        $bodyEnd = $body['start'] + $body['length'];
        $algorithm = self::_element($der, $bodyEnd);
        $oid = null === $algorithm ? null : self::_element($der, $algorithm['start']);
        if (null === $oid) {
            return false;
        }
        $known = self::OLD_DIGESTS[bin2hex(substr($der, $oid['start'], $oid['length']))] ?? null;
        $signature = self::_element($der, $algorithm['start'] + $algorithm['length']);
        if (null === $known || null === $signature || $signature['length'] < 2) {
            return false;
        }
        $signed = substr($der, $outer['start'], $bodyEnd - $outer['start']);
        $value = '';
        // The first byte of a bit string counts its unused bits.
        $open = @openssl_public_decrypt(
            substr($der, $signature['start'] + 1, $signature['length'] - 1),
            $value,
            $key
        );
        return $open && hash_equals(hex2bin($known[1]) . hash($known[0], $signed, true), (string)$value);
    }

    /**
     * Empties the error list of openssl, which lasts for the process.
     *
     * @return void
     */
    private static function _forgetErrors(): void
    {
        while (false !== openssl_error_string()) {
            continue;
        }
    }

    /**
     * A subject or an issuer as one line, such as `C=US, O=Example, CN=CA`.
     *
     * @param array $name the parts as openssl reads them
     *
     * @return string
     */
    private static function _nameText(array $name): string
    {
        $parts = [];
        foreach ($name as $key => $values) {
            foreach ((array)$values as $value) {
                $parts[] = $key . '=' . $value;
            }
        }
        $text = mb_scrub(implode(', ', $parts), 'UTF-8');
        // No control character, and no character that utf8mb3 cannot hold.
        $text = (string)preg_replace(['/[\x00-\x1f\x7f]+/', '/[\x{10000}-\x{10ffff}]/u'], [' ', '?'], $text);
        return mb_substr($text, 0, 1000, 'UTF-8');
    }
}
