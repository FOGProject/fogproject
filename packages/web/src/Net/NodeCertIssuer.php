<?php
/**
 * The retry decision behind service/nodecert.php.
 *
 * PHP version 7.4+
 *
 * @category NodeCertIssuer
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Net;

/**
 * Runs the signing helper, and once more with the node's Name when the Web CA
 * refuses the reverse DNS name.
 *
 * The web user cannot read the Web CA certificate, so service/nodecert.php
 * cannot tell which names the CA permits. fog-sign-node-cert can, and refuses
 * a name outside the CA before it signs, with exit 5 and two lines:
 *
 *   refused: the CA does not permit DNS name(s): <name> [<name> ...]
 *   permitted: <base> [<base> ...]
 *
 * A reverse DNS name is whatever the network's DNS says, so it is the name an
 * admin cannot control. When that is the refused name, the node's own Name is
 * tried instead. Never more than two helper runs.
 *
 * @category NodeCertIssuer
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NodeCertIssuer
{
    /**
     * What a root helper printed, without sudo's host name warning.
     *
     * sudo warns "unable to resolve host" first on a server whose own name is
     * not in DNS or /etc/hosts, and then runs the helper (#3905). The warning
     * is left out unless it is all there is.
     *
     * @param string|null $output What sudo and the helper printed, line
     *                            breaks included.
     *
     * @return string The trimmed output, '' when nothing was printed.
     */
    public static function withoutSudoWarning($output)
    {
        $output = trim((string) $output);
        $rest = preg_replace('/^sudo: unable to resolve host .*$\R?/m', '', $output);
        return trim((string) $rest) ?: $output;
    }

    /**
     * The reason a storage node prints when the helper failed.
     *
     * @param string|null $output What sudo and the helper printed.
     *
     * @return string The reason, '' when nothing was printed.
     */
    public static function reason($output)
    {
        return self::withoutSudoWarning($output);
    }

    /**
     * Read the helper's refusal out of its output.
     *
     * @param string $output What the helper printed.
     *
     * @return array|null ['refused' => string[], 'permitted' => string[]], or
     *                    null when the output is not a refusal.
     */
    public static function parseRefusal($output)
    {
        $found = preg_match(
            '/^refused: the CA does not permit DNS name\(s\): (.+)$/m',
            (string) $output,
            $refused
        );
        if (!$found) {
            return null;
        }
        $permitted = [];
        if (preg_match('/^permitted: (.*)$/m', (string) $output, $bases)) {
            $permitted = preg_split('/\s+/', trim($bases[1]), -1, PREG_SPLIT_NO_EMPTY);
        }
        return [
            'refused' => preg_split('/\s+/', trim($refused[1]), -1, PREG_SPLIT_NO_EMPTY),
            'permitted' => $permitted,
        ];
    }

    /**
     * Sign, and fall back from a refused reverse DNS name to the node's Name.
     *
     * @param callable    $sign      fn(array $names): array{leaf, chain, output}
     * @param array       $names     The SAN entries, 'DNS:x' and 'IP:x'.
     * @param string|null $ptrEntry  The entry that came from reverse DNS.
     * @param callable    $nameEntry fn(): ?string, 'DNS:<Name>' or null.
     * @param callable    $log       fn(string $line): void
     * @param string      $ip        The node's address, for the log line.
     *
     * @return array code 200 with leaf, chain, names, output; 409 with error;
     *               or 500 with output, for any other failure.
     */
    public static function issue(
        callable $sign,
        array $names,
        $ptrEntry,
        callable $nameEntry,
        callable $log,
        $ip
    ) {
        $result = $sign($names);
        if ($result['leaf'] && $result['chain']) {
            return $result + ['code' => 200, 'names' => $names];
        }
        $refusal = self::parseRefusal($result['output']);
        if ($refusal && null !== $ptrEntry) {
            $ptr = substr($ptrEntry, strlen('DNS:'));
            $refusedLower = array_map('strtolower', $refusal['refused']);
            if (in_array(strtolower($ptr), $refusedLower, true)) {
                $names = array_values(array_diff($names, [$ptrEntry]));
                $log(
                    sprintf(
                        "FOG nodecert: reverse DNS name %s for %s is outside "
                        . "the Web CA's names; using the node's Name instead",
                        $ptr,
                        $ip
                    )
                );
                $entry = $nameEntry();
                if (null !== $entry) {
                    $names[] = $entry;
                    $result = $sign($names);
                    if ($result['leaf'] && $result['chain']) {
                        return $result + ['code' => 200, 'names' => $names];
                    }
                    // The last run decides: a failure that is not a refusal
                    // falls through to the 500, not to the PTR's 409.
                    $refusal = self::parseRefusal($result['output']);
                }
            }
        }
        if ($refusal) {
            return [
                'code' => 409,
                'error' => sprintf(
                    'the FOG Web CA does not permit the name(s) %s. It permits '
                    . 'names under: %s. Rename this storage node to a hostname '
                    . 'under one of them in Storage Management, or give it a '
                    . 'PTR record under one of them, then retry.',
                    implode(', ', $refusal['refused']),
                    implode(', ', $refusal['permitted'])
                ),
            ];
        }
        return ['code' => 500, 'output' => $result['output']];
    }
}
