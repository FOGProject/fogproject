<?php
/**
 * Finds the native Hostinfo statements that the fixture evaluates with stubs.
 */

/**
 * Returns a slice of the endpoint's outer try block, identified by assignments.
 *
 * The last assignment is excluded unless requested. Matching PHP tokens
 * keeps whitespace, comments, and changes to the assigned expressions out
 * of the fixture contract. Assignments in nested conditions are ignored.
 *
 * @param string $source      the service/hostinfo.php source
 * @param string $first       name of the first assigned variable, including $
 * @param string $last        name of the last assigned variable, including $
 * @param bool   $includeLast whether to include the last assignment
 *
 * @return string the native code to run in the fixture
 */
function hostinfoSourceBlock(string $source, string $first, string $last, bool $includeLast = false): string
{
    $tokens = token_get_all($source);
    $depth = 0;
    $offset = 0;
    $start = null;
    $lastAssignment = false;
    foreach ($tokens as $index => $token) {
        if (is_array($token)) {
            [$kind, $value] = $token;
            if ($kind === T_CURLY_OPEN || $kind === T_DOLLAR_OPEN_CURLY_BRACES) {
                ++$depth;
            }
            if ($depth === 1 && $kind === T_VARIABLE && ($value === $first || $value === $last)) {
                $next = $index + 1;
                while (is_array($tokens[$next] ?? null)
                    && in_array($tokens[$next][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
                ) {
                    ++$next;
                }
                if (($tokens[$next] ?? null) === '=') {
                    if ($value === $first) {
                        $start = $offset;
                    } elseif (null !== $start) {
                        if (!$includeLast) {
                            return substr($source, $start, $offset - $start);
                        }
                        $lastAssignment = true;
                    }
                }
            }
            $offset += strlen($value);
            continue;
        }
        ++$offset;
        if ($token === '{') {
            ++$depth;
        } elseif ($token === '}') {
            --$depth;
        } elseif ($lastAssignment && $depth === 1 && $token === ';' && null !== $start) {
            return substr($source, $start, $offset - $start);
        }
    }

    throw new \RuntimeException("Hostinfo fixture could not find assignments from $first through $last");
}
