<?php
/**
 * A refused sign-in does the same password work for every kind of name.
 *
 * A wrong password for a local account costs one bcrypt check. A refusal that
 * makes no check answers faster, and the difference tells a stranger which
 * names exist. So User::passwordValidate() makes one check against a fixed
 * hash when it refuses a person without a check of their own.
 *
 * The checks are COUNTED, not timed: a time depends on the load of the box.
 * password_verify() has no namespace in User.php, so the function below, in
 * FOG\Items, is the one that runs. It counts a call only when the hash is a
 * real one: PHP does no work for an empty value or an MD5, so such a call is
 * no check.
 *
 * Each case also pins the return value and the audit row, which must not
 * change.
 *
 * Usage: php tests/sign-in-same-work.test.php
 * Exit status 0 = pass, 1 = fail.
 */

namespace FOG\Items {
    /**
     * Counts the checks that do work, then runs the real function.
     *
     * @param string $password the password
     * @param string $hash     the hash
     *
     * @return bool
     */
    function password_verify($password, $hash)
    {
        if (!empty(\password_get_info((string)$hash)['algo'])) {
            $GLOBALS['sameWorkHashes'][] = (string)$hash;
        }
        return !empty($GLOBALS['sameWorkMatch'])
            || \password_verify((string)$password, (string)$hash);
    }

    /**
     * Gives the hashes checked since the last call, and starts again.
     *
     * @return string[]
     */
    function takeCheckedHashes()
    {
        $hashes = $GLOBALS['sameWorkHashes'] ?? [];
        $GLOBALS['sameWorkHashes'] = [];
        return $hashes;
    }
}

namespace {
    use FOG\Items\User;

    require_once __DIR__ . '/lib/fog-test-harness.php';

    \FogTestHarness::boot('sign-in-same-work');

    $t = new \FogChecks();
    $db = \FogTestHarness::fakeDb();

    $hash = User::generateHash('right');
    $row = static function ($id, $name, array $more = []) use ($hash) {
        return $more + [
            'uId' => $id,
            'uName' => $name,
            'uPass' => $hash,
            'uCreateDate' => '2026-01-01 00:00:00',
            'uCreateBy' => 'fog',
            'uDisplay' => '',
            'uType' => '0',
            'uAllowAPI' => '0',
            'uAPIToken' => '',
            'uAuthSource' => '',
            'uAPIOnly' => '0',
            'uDisabled' => '0'
        ];
    };
    $users = [
        'local' => $row(10, 'local'),
        'badtype' => $row(11, 'badtype', ['uType' => '2']),
        'disabled' => $row(18, 'disabled', ['uDisabled' => '1']),
        'service' => $row(12, 'service', ['uAPIOnly' => '1']),
        'directory' => $row(13, 'directory', ['uAuthSource' => 'ldap']),
        'legacy' => $row(14, 'legacy', ['uPass' => md5('right')]),
        'nopass' => $row(15, 'nopass', ['uPass' => '']),
        'dirservice' => $row(16, 'dirservice', ['uAuthSource' => 'ldap', 'uAPIOnly' => '1']),
        'dirbadtype' => $row(17, 'dirbadtype', ['uAuthSource' => 'ldap', 'uType' => '2']),
        'dirdisabled' => $row(19, 'dirdisabled', ['uAuthSource' => 'ldap', 'uDisabled' => '1'])
    ];
    $db->responder = static function ($sql, $params) use ($users) {
        if (!preg_match('/^\s*SELECT\b.*\bFROM\s+`users`/s', $sql)) {
            return null;
        }
        // By name at first, and by id when storedDisabled() reads it again.
        $asked = (string)reset($params);
        return $users[$asked] ?? array_column($users, null, 'uId')[$asked] ?? [];
    };

    // The plugin confirms whoever types this password.
    \FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'USER_LOGGING_IN',
        static function ($arguments) {
            if ('confirmed' === $arguments['password']) {
                $arguments['authenticated'] = true;
            }
        }
    );

    /**
     * Runs one sign-in.
     *
     * @return array the return value, the hashes checked, the audit inserts
     */
    $signIn = static function ($name, $password) use ($db) {
        \FOG\Items\takeCheckedHashes();
        $db->log = [];
        $result = (new User())->passwordValidate($name, $password);
        $audits = preg_grep('/^\s*INSERT\b.*`auditLog`/s', $db->log);
        return [$result, \FOG\Items\takeCheckedHashes(), count($audits)];
    };

    /**
     * Label, name, password, accepted, checks, audit rows.
     *
     * @var array<int, array{string, string, string, bool, int, int}> $cases
     */
    $cases = [
        ['a wrong local password', 'local', 'wrong', false, 1, 1],
        ['a right local password', 'local', 'right', true, 1, 0],
        ['an unknown name', 'nobody', 'wrong', false, 1, 1],
        ['an unknown name that the pattern refuses', 'no--body', 'wrong', false, 1, 1],
        ['an account type that may not sign in, wrong password', 'badtype', 'wrong', false, 1, 1],
        ['an account type that may not sign in, right password', 'badtype', 'right', false, 1, 1],
        ['a disabled account, wrong password', 'disabled', 'wrong', false, 1, 1],
        ['a disabled account, right password', 'disabled', 'right', false, 1, 1],
        ['an API-only account, wrong password', 'service', 'wrong', false, 1, 1],
        ['an API-only account, right password', 'service', 'right', false, 1, 1],
        ['an external account that nobody confirmed', 'directory', 'wrong', false, 1, 1],
        ['the same, with the password in its row', 'directory', 'right', false, 1, 1],
        ['an MD5 account, wrong password', 'legacy', 'wrong', false, 1, 1],
        ['an account with no stored password', 'nopass', 'wrong', false, 1, 1],
        ['a name with an empty password', 'nobody', '', false, 1, 1],
        ['a password with no name', '', 'wrong', false, 1, 0],
        ['an API request with no credentials', '', '', false, 0, 0],
        ['an external account that a plugin confirmed', 'directory', 'confirmed', true, 0, 0],
        ['a confirmed API-only account', 'dirservice', 'confirmed', false, 0, 1],
        ['a confirmed account type that may not sign in', 'dirbadtype', 'confirmed', false, 0, 1],
        ['a confirmed disabled account', 'dirdisabled', 'confirmed', false, 0, 1],
        ['a confirmed name with no account', 'nobody', 'confirmed', false, 0, 1]
    ];
    foreach ($cases as list($label, $name, $password, $accepted, $checks, $audits)) {
        list($result, $hashes, $rows) = $signIn($name, $password);
        $t->check("$label: " . ($accepted ? 'accepted' : 'refused'), $accepted === $result);
        $t->check("$label: $checks password check(s), got " . count($hashes), $checks === count($hashes));
        $t->check("$label: $audits audit row(s), got $rows", $audits === $rows);
    }

    // The fixed hash costs what a stored password costs.
    list(, $hashes) = $signIn('nobody', 'wrong');
    $fixed = $hashes[0] ?? '';
    $t->check('the fixed hash is not the hash of an account', '' !== $fixed && $hash !== $fixed);
    $t->check(
        'the fixed hash has the algorithm and cost of generateHash()',
        password_get_info($hash) === password_get_info($fixed)
    );

    // Even a match with the fixed hash accepts nobody.
    $GLOBALS['sameWorkMatch'] = true;
    foreach (['nobody', 'service', 'directory'] as $name) {
        list($result) = $signIn($name, 'wrong');
        $t->check("$name: a match with the fixed hash is still refused", false === $result);
    }
    $GLOBALS['sameWorkMatch'] = false;

    $t->finish();
}
