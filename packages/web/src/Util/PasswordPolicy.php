<?php
/**
 * The password rules the server enforces for a FOG password.
 *
 * PHP version 7.4+
 *
 * @category PasswordPolicy
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

use FOG\Base\FOGBase;

/**
 * The password rules the server enforces for a FOG password (#2514).
 *
 * FOG_USER_MINPASSLENGTH and FOG_USER_VALIDPASSCHARS used to be checked only
 * by the browser on the User page. A direct form post, or the REST API
 * (POST /fog/user, PUT /fog/user/{id}/edit), set any password. Every path
 * where a person chooses a password now calls error() first:
 *
 * - UserManagement::addPost(), the add form
 * - UserManagement::userChangePWPost(), the Password tab
 * - Route::create(), and RouteEntityWrite::_applyEditFields() for edit() and the bulk
 *   edit, for the user class
 * - the import (FOGPage), for a typed password; a hash is what the
 *   account already had
 *
 * A password FOG generates is not checked: the random password of an
 * API-only account, the random backstop for an imported row with no
 * password, the tokens the LDAP and OIDC plugins set, and the md5 rehash
 * at sign-in, which stores the password the user already had.
 *
 * patternError() checks the pattern setting itself (#2513), for FOG
 * Settings (settingsPost()) and for Setting::save(), the REST settings
 * writer.
 */
final class PasswordPolicy
{
    /**
     * The minimum length setting.
     *
     * @var string
     */
    const MIN_LENGTH = 'FOG_USER_MINPASSLENGTH';
    /**
     * The pattern setting: a JavaScript regular expression.
     *
     * @var string
     */
    const PATTERN = 'FOG_USER_VALIDPASSCHARS';
    /**
     * The text the browser shows after "Does not meet the requirements."
     *
     * @var string
     */
    const HELP = 'FOG_USER_VALIDPASSHELPMSG';

    /**
     * PCRE syntax that the browser reads differently.
     *
     * - A backslash before a letter that JavaScript gives no meaning (\A, \z,
     *   \p, \h, \C, \F, \k). PCRE reads an anchor or a class, or refuses
     *   it. JavaScript, with no flags, reads the plain letter, so
     *   "\A.{8,}\z" asks for a password that starts with "A" and ends with
     *   "z". An escaped backslash ("\\A") is skipped.
     * - A POSIX class ("[[:alpha:]]"). JavaScript reads a set of characters.
     * - An inline flag group ("(?i)"). JavaScript refuses to compile it.
     *
     * fog.about.settings.js carries the same rule.
     *
     * @var string
     */
    const PCRE_ONLY = '/(?<!\\\\)(?:\\\\\\\\)*\\\\[AaCeEFgGhHiIjJkKlLmMNoOpPqQRTUVXyYzZ]|\\[\\[:|\\(\\?[a-zA-Z-]+\\)/';
    /**
     * Why a FOG_USER_VALIDPASSCHARS value cannot be used, or null if it can.
     *
     * Each answer is one whole sentence that names the setting, so a caller
     * shows it as it is and never builds a message from translated pieces.
     *
     * The forms render the value into beRegexTo, and the browser tests every
     * password against it. The name reads like a list of characters, and a
     * list typed there is a pattern that no password matches (forum 18349,
     * #2513). Every local password change then fails with "Does not meet the
     * requirements." So FOG Settings refuses a value that does not compile,
     * or that matches none of the probe passwords from
     * patternProbes(). An empty value matches every password, so it
     * is allowed.
     *
     * This runs PCRE. The browser runs JavaScript, and a few constructs
     * differ ([[:alpha:]], \A, \p{L}). fog.about.settings.js therefore runs
     * the same check in JavaScript before it posts. This one is the check
     * for a post that does not come from that page.
     *
     * @param string $pattern The value posted for the setting.
     *
     * @return string|null
     */
    public static function patternError(string $pattern): ?string
    {
        if ('' === $pattern) {
            return null;
        }
        if (preg_match(self::PCRE_ONLY, $pattern)) {
            return _('FOG_USER_VALIDPASSCHARS uses syntax that the browser reads differently, such as \A, \z, \p, [[:alpha:]] or (?i).');
        }
        // Syntax PCRE compiles and JavaScript refuses: a possessive
        // quantifier (a++), an atomic group, a comment group (?#...), a
        // branch reset (?|...), a Python-style or quoted name (?P<n>...),
        // (?'n'...), and a verb or option such as (*SKIP) or (*UTF). The
        // atomic group is not written out here: its opening "?" and ">"
        // would end PHP mode inside this // comment. Stored,
        // it would make the User page refuse every password, the lockout
        // #2513 fixed. The settings page sees the same patterns fail to
        // compile; this covers a post that does not come from that page.
        // Escapes and
        // character classes are blanked first, so "\++" and "[*+]" are not
        // read as a possessive quantifier.
        $bare = (string)preg_replace('/\\\\./s', 'e', $pattern);
        $bare = (string)preg_replace('/\[\^?\]?[^\]]*\]/', 'c', $bare);
        if (preg_match('/[*+?}]\+|\(\?[>#|P\']|\(\*/', $bare)) {
            return _('FOG_USER_VALIDPASSCHARS uses syntax that the browser cannot compile, such as a++ or (?>...).');
        }
        // The same PCRE form error() enforces passwords with (#2514).
        $regex = self::_toPcre($pattern);
        if (null === $regex) {
            return _('FOG_USER_VALIDPASSCHARS is not a valid regular expression.');
        }
        foreach (self::patternProbes() as $probe) {
            if (1 === @preg_match($regex, $probe)) {
                return null;
            }
        }
        return _('FOG_USER_VALIDPASSCHARS matches no password. It is a regular expression, not a list of allowed characters. The default (?=.*){4,} accepts any password.');
    }
    /**
     * The probe passwords patternError() tests a pattern against.
     *
     * The classes are lowercase, uppercase, digits, and the printable ASCII
     * symbols. The symbols run from the most used (!@#$%^&*) to the space,
     * last, so a policy that allows only common symbols, or no whitespace,
     * still finds a probe. A probe takes the characters of a set of
     * classes in turn ("a0b1c2" for lowercase and digits). Every set of
     * classes is used, each class of the set takes a turn as the first
     * character, and each probe is cut at every length from 1 to 128. So
     * "digits only", "starts with an uppercase letter" and "at least 80
     * characters" all find a probe. fog.about.settings.js builds the same
     * list; keep the two in step.
     *
     * @return string[]
     */
    public static function patternProbes(): array
    {
        $classes = [
            range('a', 'z'),
            range('A', 'Z'),
            range('0', '9'),
            str_split('!@#$%^&*()-_=+[]{};:\'",.<>/?\\|`~ '),
        ];
        $probes = [];
        for ($mask = 1; $mask < 16; $mask++) {
            $set = [];
            foreach ($classes as $bit => $class) {
                if ($mask & (1 << $bit)) {
                    $set[] = $class;
                }
            }
            foreach (array_keys($set) as $first) {
                $order = array_merge(
                    array_slice($set, $first),
                    array_slice($set, 0, $first)
                );
                $probe = '';
                for ($i = 0; strlen($probe) < 128; $i++) {
                    foreach ($order as $class) {
                        $probe .= $class[$i % count($class)];
                    }
                }
                for ($len = 1; $len <= 128; $len++) {
                    $probes[] = substr($probe, 0, $len);
                }
            }
        }
        return $probes;
    }

    /**
     * Why a password breaks the stored rules, or null if it keeps them.
     *
     * @param string $password The password as the person chose it.
     *
     * @return string|null
     */
    public static function error(string $password): ?string
    {
        return self::errorFor(
            $password,
            (int)FOGBase::getSetting(self::MIN_LENGTH),
            (string)FOGBase::getSetting(self::PATTERN),
            (string)FOGBase::getSetting(self::HELP)
        );
    }

    /**
     * Why a password breaks the given rules, or null if it keeps them.
     *
     * A pattern PCRE cannot compile is not applied. FOG Settings refuses to
     * store one (#2513), so this is a value saved before that check, or a
     * JavaScript-only construct. Refusing every password over it would
     * lock out every password change, which is the failure #2513 fixed.
     * The browser still applies it.
     *
     * @param string $password  The password as the person chose it.
     * @param int    $minLength The minimum length; 0 or less is no minimum.
     * @param string $pattern   The pattern, JavaScript syntax; '' is none.
     * @param string $help      The text that describes the pattern.
     *
     * @return string|null
     */
    public static function errorFor(
        string $password,
        int $minLength,
        string $pattern,
        string $help
    ): ?string {
        // UTF-16 code units, as the browser's minlength counts: "é" is one
        // unit but two bytes, and an emoji is two units but one character.
        $length = intdiv(
            strlen((string)mb_convert_encoding($password, 'UTF-16LE', 'UTF-8')),
            2
        );
        if ($minLength > 0 && $length < $minLength) {
            return sprintf(
                _('Password must be at least %d characters.'),
                $minLength
            );
        }
        $regex = self::_toPcre($pattern);
        if (null !== $regex && 1 !== @preg_match($regex, $password)) {
            return trim(
                _('Password does not meet the requirements.') . ' ' . _($help)
            );
        }
        return null;
    }

    /**
     * The PCRE form of a JavaScript pattern, or null if PCRE cannot compile it.
     *
     * JavaScript writes a code point as \uXXXX, which PCRE does not know.
     * \x{XXXX} under the u flag is the same character, so a valid range
     * such as [\u00C0-\u017F] compiles. D makes $ match only at the very end,
     * as in JavaScript; PCRE's $ also matches before a final newline. 0x01
     * is the delimiter: the pattern is a bare source with no delimiters, so
     * any printable delimiter could appear inside it.
     *
     * @param string $pattern The pattern in JavaScript syntax.
     *
     * @return string|null
     */
    private static function _toPcre(string $pattern): ?string
    {
        if ('' === $pattern) {
            return null;
        }
        $regex = "\x01"
            . preg_replace(
                '/(?<!\\\\)((?:\\\\\\\\)*)\\\\u([0-9A-Fa-f]{4})/',
                '$1\\x{$2}',
                $pattern
            )
            . "\x01uD";
        return false === @preg_match($regex, '') ? null : $regex;
    }
}
