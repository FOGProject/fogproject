<?php

namespace FOG\Service;

use FOG\Boot\FosTlsPin;
use FOG\Net\SnapinTransfer;
use FOG\Util\RemoteSecret;

/** Source protocol from ADR 0055 and the snapin transfer API. */
final class RemoteSnapinSource
{
    private $base;
    private $options;

    public function __construct(array $server)
    {
        $this->base = rtrim((string)($server['rsURL'] ?? ''), '/');
        $checked = RemotePull::urlAllowed($this->base);
        $token = RemoteSecret::decrypt($server['rsTokenCipher'] ?? null);
        if (empty($server['rsEnabled']) || $checked === null || !$token || !FosTlsPin::isPin($server['rsPin'] ?? '')) {
            throw new \RuntimeException(_('The remote server does not have a confirmed HTTPS pairing.'));
        }
        $this->options = RemotePull::curlOptions($server['rsPin'], $checked, $token, ['Accept: application/json']);
    }

    /**
     * What a 401 of a source says, in each of its lists. A source answers the
     * same for a token it does not know and for one whose user is disabled, so
     * no permission helps (#4405).
     */
    public static function tokenRefused(): string
    {
        return _('The source server refused the token (HTTP 401). The token is revoked, expired or disabled, or its user is disabled. Check both on the source, or save a new token on this server\'s card.');
    }

    private function request(string $suffix, bool $post = false): array
    {
        $body = '';
        $expected = $post ? 201 : 200;
        $reply = ImagePull::fetch(
            $this->base . '/api/v1/snapintransfer' . $suffix,
            $this->options + [CURLOPT_TIMEOUT => 30]
                + ($post ? [CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_POSTFIELDS => ''] : []),
            static function (string $chunk, int $status) use (&$body, $expected): bool {
                if ($status !== $expected || strlen($body) + strlen($chunk) > 1024 * 1024) {
                    return false;
                }
                $body .= $chunk;
                return true;
            }
        );
        $data = json_decode($body, true);
        $status = (int)($reply['status'] ?? 0);
        // 409, not the source's code: a 401 or a 403 here would read as this
        // server refusing the administrator.
        if ($status === 401) {
            throw new \RuntimeException(self::tokenRefused(), 409);
        }
        if ($status === 403) {
            throw new \RuntimeException(sprintf(
                _('The remote server refused the token (HTTP %1$d). On the remote server, the token and its user need the permission %2$s. To save another token here, select Replace token on this server\'s card.'),
                $status,
                SnapinTransfer::PERMISSION
            ), 409);
        }
        // A grant also answers 404 when the snapin is gone.
        if ($status === 404 && !$post) {
            throw new \RuntimeException(_('The remote server is too old to offer its snapins. Update it to use this.'), 409);
        }
        if ($status !== $expected || !empty($reply['error']) || !is_array($data)) {
            throw new \RuntimeException(_('The remote snapin catalog or transfer grant is unavailable.'));
        }
        return $data;
    }

    private static function summary(array $row): array
    {
        if (!is_int($row['id'] ?? null) || $row['id'] < 1 || !is_string($row['name'] ?? null)
            || strlen($row['name']) > 1020 || !is_int($row['size'] ?? null) || $row['size'] < 0
            || !is_string($row['sha512'] ?? null) || !preg_match('/\A[0-9a-f]{128}\z/i', $row['sha512'])
            || !is_bool($row['hasArguments'] ?? null)
        ) {
            throw new \RuntimeException(_('The remote snapin entry is invalid.'));
        }
        return [
            'id' => $row['id'],
            'name' => $row['name'],
            'size' => $row['size'],
            'sha512' => strtolower($row['sha512']),
            'hasArguments' => $row['hasArguments'],
        ];
    }

    public function catalog(int $after): array
    {
        return self::catalogPage($this->request($after > 0 ? '?after=' . $after : ''), $after);
    }

    /** Validate a page read through a confirmed peer connection. */
    public static function catalogPage(?array $page, int $after): array
    {
        if (!is_array($page['data'] ?? null) || count($page['data']) > 100 || !array_key_exists('next', $page)) {
            throw new \RuntimeException(_('The remote snapin catalog is invalid.'));
        }
        $rows = [];
        foreach ($page['data'] as $row) {
            $rows[] = self::summary($row) + ['transferable' => true === ($row['transferable'] ?? false)];
        }
        $next = $page['next'] ?? null;
        if ($next !== null && (!is_int($next) || $next <= $after)) {
            throw new \RuntimeException(_('The remote snapin catalog returned an invalid cursor.'));
        }
        return ['data' => $rows, 'next' => $next];
    }

    public function grant(int $id): array
    {
        $grant = $this->request('/' . $id, true);
        $entry = self::summary((array)($grant['snapin'] ?? []));
        $url = $grant['url'] ?? '';
        $pin = $grant['pin'] ?? '';
        $token = $grant['token'] ?? '';
        if ($entry['id'] !== $id || !is_string($url) || !FosTlsPin::isPin($pin)
            || !is_string($token) || !SnapinTransfer::isToken($token)
            || !preg_match('~/service/content\.php\?kind=peer-snapin\z~', $url)
            || RemotePull::urlAllowed($url) === null
        ) {
            throw new \RuntimeException(_('The remote snapin transfer grant is invalid.'));
        }
        return ['snapin' => $entry, 'url' => $url, 'pin' => $pin, 'token' => $token];
    }

    /**
     * Hands the bytes to $write and checks them. The caller discards what it
     * wrote on every failure. The transfer has no total time limit: a slow
     * link with a large file ends only at the low-speed limit of curlOptions().
     */
    public static function download(array $grant, callable $write): void
    {
        $checked = RemotePull::urlAllowed($grant['url']);
        if ($checked === null) {
            throw new \RuntimeException(_('The remote snapin storage address is unavailable.'));
        }
        $expected = $grant['snapin'];
        $hash = hash_init('sha512');
        $size = 0;
        $reply = ImagePull::fetch(
            $grant['url'],
            RemotePull::curlOptions($grant['pin'], $checked, $grant['token']),
            static function (string $chunk, int $status) use ($write, $hash, &$size, $expected): bool {
                $bytes = strlen($chunk);
                if ($status !== 200 || $bytes > $expected['size'] - $size) {
                    return false;
                }
                $write($chunk);
                $size += $bytes;
                hash_update($hash, $chunk);
                return true;
            }
        );
        if (($reply['status'] ?? 0) !== 200 || !empty($reply['error']) || $size !== $expected['size']
            || !hash_equals($expected['sha512'], hash_final($hash))) {
            throw new \RuntimeException(_('The snapin download failed its size or SHA-512 check.'));
        }
    }
}
