<?php
/**
 * Validates a server name that the DNS Names page adds or removes.
 *
 * PHP version 7.4+
 *
 * @category NetworkNames
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

/**
 * Validates a server name that the DNS Names page adds or removes.
 *
 * The admin adds an extra name (an alias) that this server answers to (#2313).
 * The name goes into the web leaf as a DNS SAN and into the vhost. The page
 * stores a validated request. FOGNetworkServices, a root daemon, validates it
 * again with this same class, writes NET_extra_server_names in .fognetwork,
 * and runs lib/common/apply-names.sh, which issues the leaf again. A name has
 * no address family: the certificate and the vhost carry the name, and the
 * administrator's DNS maps it to A and AAAA records.
 *
 * The threat is the one NetworkVlans names. A name becomes a line of a
 * root-owned file and a SAN of a certificate. Nothing here sanitizes: a name
 * is accepted whole, in one canonical form, or refused.
 *
 * THE WEB CA. FOG's Web CA keeps the nameConstraints it was issued with. A leaf
 * that carries a name outside them is a well-formed certificate that no client
 * accepts. So validate() also refuses a name the CA does not permit. The
 * constraints are read from the CA certificates that the server sends with its
 * leaf (NetworkServices::servedCertificates()), because the web user cannot
 * read the CA directory. apply-names.sh makes the final check, with
 * `openssl verify` of the new leaf, so this is the early and readable refusal.
 *
 * validate() is pure: no database, no file, no clock, no host. The caller
 * passes everything it reads. This class returns codes, never sentences. The
 * page turns a code into a translated string.
 *
 * @category NetworkNames
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkNames
{
    /**
     * The requests the DNS Names page takes.
     *
     * @var array
     */
    const ACTIONS = ['add', 'remove'];
    /**
     * The longest name: the DNS limit.
     *
     * @var int
     */
    const MAX_LENGTH = 253;
    /**
     * The names every FOG certificate carries, which the page never adds or
     * removes (_defaultServerNames in lib/common/functions.sh).
     *
     * @var array
     */
    const DEFAULTS = ['fogserver', 'fog-server'];
    /**
     * Whether a name is one the page may add: the codes of validateName().
     *
     * RFC 1123 labels in lowercase (letters, digits and hyphen, no hyphen at
     * either end, 63 characters at the most), joined by dots, 253 characters at
     * the most. The installer's _extraServerNameValid() holds the same rule,
     * and tests/network-names.test.php runs both over one list of names.
     *
     * @param string $name the name
     *
     * @return string '' when the name is valid, else a code: missing,
     *                too_long, wildcard, ip_literal or bad_name
     */
    public static function validateName(string $name): string
    {
        if ('' === $name) {
            return 'missing';
        }
        if (strlen($name) > self::MAX_LENGTH) {
            return 'too_long';
        }
        if (false !== strpos($name, '*')) {
            return 'wildcard';
        }
        // An address is not a name. The page shows the addresses already, and
        // they come from the interfaces. A dotted quad, and anything with a
        // colon (an IPv6 literal), are addresses.
        if (1 === preg_match('/^[0-9]{1,3}(\.[0-9]{1,3}){3}$/D', $name)
            || false !== strpos($name, ':')
        ) {
            return 'ip_literal';
        }
        if (1 !== preg_match(
            '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/D',
            $name
        )) {
            return 'bad_name';
        }
        return '';
    }
    /**
     * Whether a stored list of added names is valid, by the installer's rule.
     *
     * The same rule as _extraServerNamesValid() in lib/common/functions.sh,
     * which refuses the WHOLE list on one bad entry: names separated by one
     * space, no tab or newline, no edge or doubled space, no repeat, and each
     * name passes validateName() (lowercase RFC 1123, no wildcard, no address).
     * The empty list is valid. NetworkServices reads NET_extra_server_names
     * through this, so the page never lists a name that the installer's loader
     * would refuse, and "Applied" cannot rest on a list the installer drops.
     *
     * @param string $list the value of NET_extra_server_names
     *
     * @return bool
     */
    public static function validList(string $list): bool
    {
        if ('' === $list) {
            return true;
        }
        if (1 === preg_match('/[\t\n\r]|^ | $|  /', $list)) {
            return false;
        }
        $seen = [];
        foreach (explode(' ', $list) as $name) {
            if ('' !== self::validateName($name) || isset($seen[$name])) {
                return false;
            }
            $seen[$name] = true;
        }
        return true;
    }
    /**
     * The DNS name constraints of a CA certificate.
     *
     * Read from the text OpenSSL gives for the extension, which lists the
     * subtrees under "Permitted:" and "Excluded:". Only DNS subtrees matter
     * to a name: RFC 5280 constrains each name type on its own, so a CA that
     * lists only IP subtrees puts no limit on a DNS name.
     *
     * @param string $pem the CA certificate, PEM text
     *
     * @return array|null permitted, excluded (lowercase subtrees); null when
     *                    the text is not a certificate
     */
    public static function constraints(string $pem): ?array
    {
        $x = @openssl_x509_parse($pem);
        if (!is_array($x)) {
            return null;
        }
        $out = ['permitted' => [], 'excluded' => []];
        $section = '';
        $text = (string)($x['extensions']['nameConstraints'] ?? '');
        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            $line = trim($line);
            if (0 === strcasecmp($line, 'Permitted:')) {
                $section = 'permitted';
            } elseif (0 === strcasecmp($line, 'Excluded:')) {
                $section = 'excluded';
            } elseif ('' !== $section && 1 === preg_match('/^DNS:(.*)$/i', $line, $m)) {
                $out[$section][] = strtolower(trim($m[1]));
            }
        }
        return $out;
    }
    /**
     * Whether a DNS subtree contains a name.
     *
     * The base matches itself and every name to its left: "example.com"
     * contains "example.com" and "www.example.com", and not "badexample.com".
     * A base that starts with a dot matches only the names to its left. An
     * empty base matches every name.
     *
     * @param string $base the subtree
     * @param string $name the name
     *
     * @return bool
     */
    public static function subtreeContains(string $base, string $name): bool
    {
        $base = strtolower($base);
        $name = strtolower($name);
        if ('' === $base) {
            return true;
        }
        if ('.' === $base[0]) {
            return strlen($name) > strlen($base)
                && substr($name, -strlen($base)) === $base;
        }
        return $name === $base
            || (strlen($name) > strlen($base) + 1
                && substr($name, -(strlen($base) + 1)) === '.' . $base);
    }
    /**
     * Whether every CA of a chain permits a name.
     *
     * A name must pass each CA that lists DNS subtrees: it is inside one
     * permitted subtree, and inside no excluded one. A CA with no DNS subtree
     * puts no limit on it.
     *
     * @param array  $sets constraints() of each CA of the chain
     * @param string $name the name
     *
     * @return bool
     */
    public static function permits(array $sets, string $name): bool
    {
        foreach ($sets as $set) {
            foreach ($set['excluded'] as $base) {
                if (self::subtreeContains($base, $name)) {
                    return false;
                }
            }
            if ([] === $set['permitted']) {
                continue;
            }
            $inside = false;
            foreach ($set['permitted'] as $base) {
                if (self::subtreeContains($base, $name)) {
                    $inside = true;
                    break;
                }
            }
            if (!$inside) {
                return false;
            }
        }
        return true;
    }
    /**
     * The DNS bases the Web CA permits, for the refusal text.
     *
     * The union of the permitted DNS subtrees of every CA in the chain that
     * lists any, without repeats, in the order read. A name must pass every CA
     * (permits()), so a name under a base listed here can still be refused by
     * another CA: the list is the administrator's guide, not the decision.
     *
     * @param array $sets constraints() of each CA of the chain
     *
     * @return array the bases, lowercase
     */
    public static function permittedBases(array $sets): array
    {
        $bases = [];
        foreach ($sets as $set) {
            foreach ($set['permitted'] as $base) {
                if ('' !== $base && !in_array($base, $bases, true)) {
                    $bases[] = $base;
                }
            }
        }
        return $bases;
    }
    /**
     * The English refusal text for a name the Web CA does not permit, for the
     * daemon's stored message (the page translates its own copy).
     *
     * It names the name, says the certificate would not verify, lists the DNS
     * bases the CA permits, and says that another domain needs a new Web CA,
     * which only the installer can create. It names no installer flag.
     *
     * @param string $name  the name
     * @param array  $bases permittedBases()
     *
     * @return string
     */
    public static function caForbidsText(string $name, array $bases): string
    {
        return 'The FOG Web CA does not permit ' . $name
            . ', so the certificate would not verify. '
            . ([] === $bases
                ? ''
                : 'The CA permits names under: ' . implode(', ', $bases) . '. Use a name under one of them. ')
            . 'A different domain needs a new Web CA, which only the installer can create.';
    }
    /**
     * The context validate() takes, from what the server reads.
     *
     * The page and the daemon build it the same way, so it is built here. The
     * constraints come from the CA certificates the server sends: every
     * certificate of the chain after the leaf. A chain with the leaf alone, or
     * no chain, gives none (null), and apply-names.sh makes the check then.
     *
     * @param array      $serverNames NetworkServices::serverNames()
     * @param array|null $chain       NetworkServices::servedCertificates(), PEM
     *                                texts with the leaf first
     * @param bool       $busy        whether another change is not finished
     *
     * @return array the context of validate()
     */
    public static function context(array $serverNames, ?array $chain, bool $busy): array
    {
        $sets = [];
        foreach (array_slice((array)$chain, 1) as $pem) {
            $one = self::constraints((string)$pem);
            if (null !== $one) {
                $sets[] = $one;
            }
        }
        return [
            'hostname' => $serverNames['hostname'],
            'aliases' => $serverNames['aliases'],
            'extra' => $serverNames['extra'],
            'constraints' => [] === $sets ? null : $sets,
            'external' => $serverNames['external'],
            'busy' => $busy,
        ];
    }
    /**
     * Checks one request of the DNS Names page.
     *
     * $context holds what the caller reads:
     *   hostname     the server name (NET_hostname)
     *   aliases      the names the installer added (PKI_san_dns_names)
     *   extra        the names this page added (NET_extra_server_names)
     *   constraints  constraints() of each CA the server sends, or null when
     *                the CA is not known; apply-names.sh checks it then
     *   external     true when the served leaf is managed outside FOG
     *   busy         true when another change has not finished
     *
     * @param string $action  add or remove
     * @param string $name    the name, lowercase
     * @param array  $context what the caller reads, above
     *
     * @return array errors (field => code; empty when the request passes). A
     *               code: unknown_action, missing, too_long, wildcard,
     *               ip_literal, bad_name, exists, not_removable, external,
     *               busy, ca_forbids
     */
    public static function validate(string $action, string $name, array $context): array
    {
        $errors = [];
        if (!in_array($action, self::ACTIONS, true)) {
            return ['action' => 'unknown_action'];
        }
        $bad = self::validateName($name);
        if ('' !== $bad) {
            $errors['name'] = $bad;
        }
        // A certificate FOG does not issue cannot take a name from FOG.
        if (!empty($context['external'])) {
            $errors['external'] = 'external';
        }
        if (!empty($context['busy'])) {
            $errors['busy'] = 'busy';
        }
        if (isset($errors['name'])) {
            return $errors;
        }
        $lower = strtolower($name);
        $same = function (string $other) use ($lower): bool {
            return 0 === strcasecmp($other, $lower);
        };
        $extra = array_map('strval', (array)($context['extra'] ?? []));
        if ('remove' === $action) {
            // Only a name the page added. The server name, the defaults, an
            // installer alias and every address stay.
            if ([] === array_filter($extra, $same)) {
                $errors['name'] = 'not_removable';
            }
            return $errors;
        }
        $present = array_merge(
            [(string)($context['hostname'] ?? '')],
            self::DEFAULTS,
            array_map('strval', (array)($context['aliases'] ?? [])),
            $extra
        );
        if ([] !== array_filter($present, $same)) {
            $errors['name'] = 'exists';
            return $errors;
        }
        $sets = $context['constraints'] ?? null;
        if (is_array($sets) && !self::permits($sets, $lower)) {
            $errors['name'] = 'ca_forbids';
        }
        return $errors;
    }
}
