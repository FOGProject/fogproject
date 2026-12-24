<?php
/**
 * The directory page of the sign-in form, and what a chosen domain does.
 *
 * WHAT A CHOICE MEANS. A person who chooses a domain means the account of that
 * directory. So a local account with the same name never answers, whatever the
 * password is: only a plugin that vouches for an account of a directory does.
 * The page for local accounts means a local account: a plugin can refuse the
 * sign-in then, and cannot vouch for it. A caller without a choice (iPXE, FOS,
 * the API, a form while no plugin gives a domain) signs in as before.
 *
 * WHAT IS CHECKED.
 *  - passwordValidate() for each kind of choice: the answer, whether the
 *    plugin was asked and with what, one password check, one audit row
 *    without a reason;
 *  - attemptLogin() hands the choice on;
 *  - loginPost() in a child process: the answer to the browser, also for an
 *    array;
 *  - the list: 0, 1 and 2 domains, hostile names, a plugin that fails.
 *
 * password_verify() and filter_input() have no namespace in the sources, so
 * the functions below are the ones that run.
 *
 * Usage: php tests/sign-in-domain.test.php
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
            $GLOBALS['passwordChecks']++;
        }
        return \password_verify((string)$password, (string)$hash);
    }
}

namespace FOG\Pages {
    /**
     * The field of the request, as PHP reads it: null without one, false for an array.
     *
     * @param int    $type the input
     * @param string $name the field
     *
     * @return mixed
     */
    function filter_input($type, $name)
    {
        $value = ([INPUT_POST => $_POST, INPUT_GET => $_GET][$type] ?? [])[$name] ?? null;
        return is_array($value) ? false : $value;
    }

    /**
     * Keeps the log line for the test.
     *
     * @param string $line the line
     *
     * @return bool
     */
    function error_log($line)
    {
        $GLOBALS['logged'][] = $line;
        return true;
    }
}

namespace {
    use FOG\Base\FOGCore;
    use FOG\Items\User;
    use FOG\Pages\ProcessLogin;

    require_once __DIR__ . '/lib/fog-test-harness.php';

    \FogTestHarness::boot('sign-in-domain');

    $db = \FogTestHarness::fakeDb();
    $passwordChecks = 0;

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
    // The rows of the directory hold the hash too: it must never count.
    $users = [
        'kim' => $row(10, 'kim'),
        'kim@example1' => $row(11, 'kim@example1', ['uAuthSource' => 'ldap']),
        'lee' => $row(12, 'lee', ['uAuthSource' => 'ldap']),
        'old' => $row(13, 'old', ['uPass' => md5('right')]),
        'off' => $row(14, 'off', ['uAuthSource' => 'ldap', 'uDisabled' => '1'])
    ];
    $db->responder = static function ($sql, $params) use ($users) {
        if (!preg_match('/^\s*SELECT\b.*\bFROM\s+`users`/s', $sql)) {
            return null;
        }
        $asked = (string)reset($params);
        return $users[$asked] ?? array_column($users, null, 'uId')[$asked] ?? [];
    };

    /*
     * The plugin. 'vouch' is the password of the directory. The other
     * passwords are for a plugin that does something wrong.
     */
    $asked = [];
    $hooks = \FogTestHarness::getStatic('FOGBase', 'HookManager');
    $hooks->register('USER_LOGGING_IN', static function ($arguments) use (&$asked) {
        $asked[] = $arguments;
        switch ($arguments['password']) {
            case 'vouch':
                $accounts = ['kim' => 11, 'lee' => 12, 'off' => 14];
                $arguments['user'] = new User($accounts[$arguments['username']] ?? -1);
                $arguments['authenticated'] = true;
                break;
            case 'vouch for nobody':
                $arguments['authenticated'] = true;
                break;
            case 'vouch for an invalid account':
                $arguments['user'] = (new User(-1))->set('authsource', 'ldap');
                $arguments['authenticated'] = true;
                break;
            case 'vouch for no object':
                $arguments['user'] = null;
                $arguments['authenticated'] = true;
                break;
            case 'vouch for a local account':
                $arguments['user'] = new User(10);
                $arguments['authenticated'] = true;
                break;
            case 'right':
                if ('refuse' === ($GLOBALS['mode'] ?? '')) {
                    $arguments['user'] = new User(-1);
                } elseif ('throw' === ($GLOBALS['mode'] ?? '')) {
                    throw new \Exception('too many attempts');
                } elseif ('given' === ($GLOBALS['mode'] ?? '')) {
                    // An account, and nobody says who the person is.
                    $arguments['user'] = new User(11);
                } elseif ('local' === ($GLOBALS['mode'] ?? '')) {
                    $arguments['user'] = new User(10);
                    $arguments['authenticated'] = true;
                }
                break;
        }
    });

    /*
     * The child: one post of the sign-in form. It prints the answer, and then
     * how much the server did for it.
     */
    if ('post' === ($argv[1] ?? '')) {
        $_POST = json_decode($argv[2], true);
        register_shutdown_function(static function () use (&$asked, $db) {
            echo "\n" . json_encode([
                http_response_code(),
                count($asked),
                $GLOBALS['passwordChecks'],
                count(preg_grep('/^\s*INSERT\b.*`auditLog`/s', $db->log))
            ]);
        });
        // The third argument is the list that the form has.
        $hooks->register('LOGIN_PAGE_DOMAINS', static function ($arguments) use ($argv) {
            $arguments['domains'] = json_decode($argv[3], true);
        });
        \FogTestHarness::markVerdict();
        ProcessLogin::loginPost();
        exit(1);
    }

    $t = new \FogChecks();

    /**
     * One sign-in.
     *
     * @return array the id of the account or 0, how often the plugin was
     *               asked, the password checks, the audit rows
     */
    $signIn = static function ($name, $password, ...$domain) use ($db, &$asked) {
        $asked = $db->log = [];
        $GLOBALS['passwordChecks'] = 0;
        $user = new User();
        $good = $domain
            ? $user->passwordValidate($name, $password, false, ...$domain)
            : $user->passwordValidate($name, $password);
        return [
            $good ? (int)$user->get('id') : 0,
            count($asked),
            $GLOBALS['passwordChecks'],
            count(preg_grep('/^\s*INSERT\b.*`auditLog`/s', $db->log))
        ];
    };
    $is = static function ($label, array $want, array $got) use ($t) {
        $t->check("$label: want " . json_encode($want) . ', got ' . json_encode($got), $want === $got);
    };
    // Refused: one password check and one audit row, as for a wrong password.
    $refused = [0, 1, 1, 1];
    $notAsked = [0, 0, 1, 1];

    /*
     * No choice: null, '' and blanks are the sign-in without the parameter.
     */
    foreach (
        [
            ['kim', 'right', [10, 1, 1, 0]],
            ['kim', 'wrong', $refused],
            ['kim', 'vouch', [11, 1, 0, 0]],
            ['lee', 'right', $refused],
            ['nobody', 'right', $refused],
            ['old', 'wrong', $refused],
            ['', '', [0, 1, 0, 0]]
        ] as list($name, $password, $want)
    ) {
        $is("no parameter, '$name' and '$password'", $want, $signIn($name, $password));
        foreach (['null' => null, 'an empty text' => '', 'blanks' => "  \t"] as $label => $none) {
            $is("$label, '$name' and '$password'", $want, $signIn($name, $password, $none));
            $t->check("$label: the plugin gets no domain", '' === $asked[0]['domain']);
        }
    }

    /*
     * A domain.
     */
    $is('the plugin vouches', [11, 1, 0, 0], $signIn('kim', 'vouch', 'example1'));
    $t->check(
        'the plugin gets the name, the password and the domain',
        ['kim', 'vouch', 'example1'] === [$asked[0]['username'], $asked[0]['password'], $asked[0]['domain']]
    );
    $signIn('kim', 'vouch', " Example1.COM\n");
    $t->check('the domain has one spelling', 'example1.com' === $asked[0]['domain']);
    $is('the right password of the local account', $refused, $signIn('kim', 'right', 'example1'));
    $is('the right password of the local account, with an MD5', $refused, $signIn('old', 'right', 'example1'));
    $t->check('that MD5 was not replaced', [] === preg_grep('/^\s*(UPDATE|INSERT)\b.*`users`/s', $db->log));
    $is('a local account and a wrong password', $refused, $signIn('kim', 'wrong', 'example1'));
    $is('an account of the directory that nobody vouches for', $refused, $signIn('lee', 'right', 'example1'));
    $is('an unknown name', $refused, $signIn('nobody', 'right', 'example1'));
    $is('vouched for, without an account', $refused, $signIn('kim', 'vouch for nobody', 'example1'));
    $is('vouched for, without an account, and the name is in the directory', $refused, $signIn('lee', 'vouch for nobody', 'example1'));
    $is('vouched for, with an account that is not valid', $refused, $signIn('lee', 'vouch for an invalid account', 'example1'));
    $is('vouched for, with no object', $refused, $signIn('lee', 'vouch for no object', 'example1'));
    $mode = 'given';
    $is('an account, and nobody vouches', $refused, $signIn('kim', 'right', 'example1'));
    $mode = 'local';
    $is('vouched for, with a local account', $refused, $signIn('kim', 'right', 'example1'));
    $mode = '';
    $is('a disabled account stays refused', [0, 1, 0, 1], $signIn('off', 'vouch', 'example1'));

    /*
     * The page for local accounts.
     */
    foreach ([':local', ':LOCAL', ' :local '] as $local) {
        $is("'$local' and the right password", [10, 1, 1, 0], $signIn('kim', 'right', $local));
        $t->check("'$local': the plugin gets it in one spelling", ':local' === $asked[0]['domain']);
        $is("'$local' and a wrong password", $refused, $signIn('kim', 'wrong', $local));
        $is("'$local' and an account of a directory", $refused, $signIn('lee', 'right', $local));
        $is("'$local' and an unknown name", $refused, $signIn('nobody', 'right', $local));
        // A plugin cannot vouch here.
        $is("'$local' and a plugin that vouches for an account of a directory", $refused, $signIn('lee', 'vouch', $local));
        $is("'$local', the same for the name of a local account", $refused, $signIn('kim', 'vouch', $local));
        $is("'$local' and a plugin that vouches for a local account", $refused, $signIn('kim', 'vouch for a local account', $local));
        // A plugin can refuse, for example after too many attempts.
        $mode = 'refuse';
        $is("'$local', the right password and a plugin that refuses", $refused, $signIn('kim', 'right', $local));
        $mode = 'throw';
        $text = '';
        try {
            $signIn('kim', 'right', $local);
        } catch (\Exception $e) {
            $text = $e->getMessage();
        }
        $t->check("'$local', the right password and a plugin that throws", 'too many attempts' === $text);
        $mode = '';
    }
    $is('no choice and a plugin that vouches for a local account', $refused, $signIn('kim', 'vouch for a local account'));

    /*
     * A value that the form never has.
     */
    foreach (
        [
            '10,000 characters' => str_repeat('a', 10000),
            '65 characters' => str_repeat('a', 65),
            'another choice with a colon' => ':remote',
            'a space inside' => 'example 1',
            'a dot at the end' => 'example1.',
            'a hyphen at the start' => '-example1',
            'a line break inside' => "example1\nexample2",
            'markup' => '<b>example1</b>',
            'an accent' => "ex\u{E9}mple",
            'false' => false,
            'an array' => ['example1'],
            'a number' => 1
        ] as $label => $value
    ) {
        $is("$label, and the right local password", $notAsked, $signIn('kim', 'right', $value));
        $is("$label, and a password of the directory", $notAsked, $signIn('kim', 'vouch', $value));
    }
    $is('64 characters are a domain', $refused, $signIn('kim', 'right', str_repeat('a', 64)));

    // The row of a refused sign-in does not say why.
    foreach (['example1', ':local', ':remote'] as $domain) {
        $written = [];
        $responder = $db->responder;
        $db->responder = static function ($sql, $params) use ($responder, &$written) {
            if (preg_match('/^\s*INSERT\b.*`auditLog`/s', $sql)) {
                $written[] = json_encode($params);
            }
            return $responder($sql, $params);
        };
        $signIn('nobody', 'wrong', $domain);
        $db->responder = $responder;
        $t->check("$domain: the audit row has no reason", 1 === count($written)
            && false === strpos($written[0], $domain)
            && false === stripos($written[0], 'domain')
            && false !== strpos($written[0], 'nobody'));
    }

    // The way of the sign-in form. Gives the domains that the plugin got.
    $attempt = static function ($password, ...$more) use (&$asked) {
        $asked = [];
        $user = FOGCore::attemptLogin('kim', $password, ...$more);
        return [$user->isValid(), array_column($asked, 'domain')];
    };
    $is('attemptLogin() hands the domain on', [false, ['example1']], $attempt('right', false, 'example1'));
    $is('attemptLogin() hands :local on', [false, [':local']], $attempt('wrong', false, ':local'));
    $is('attemptLogin() without a domain', [false, ['']], $attempt('wrong'));

    /*
     * The answer to the browser.
     */
    $post = static function (array $more, array $domains = []) {
        exec(
            implode(' ', array_map('escapeshellarg', [
                PHP_BINARY,
                __FILE__,
                'post',
                json_encode($more + ['uname' => 'kim', 'upass' => 'right', 'login' => '1']),
                json_encode($domains)
            ])) . ' 2>/dev/null </dev/null',
            $out
        );
        $did = json_decode((string)array_pop($out), true);
        return [json_decode((string)end($out), true)['error'] ?? null, $did];
    };
    foreach (
        [
            'a domain and the right local password' => [['domain' => 'example1'], [403, 1, 1, 1]],
            'a value that no form has' => [['domain' => ':remote'], [403, 0, 1, 1]],
            'this server and an account of a directory' => [['domain' => ':local', 'uname' => 'lee'], [403, 1, 1, 1]],
            'no choice and a wrong password' => [['domain' => '', 'upass' => 'wrong'], [403, 1, 1, 1]],
            'no list and a wrong password' => [['upass' => 'wrong'], [403, 1, 1, 1]],
            'an array' => [['domain' => ['example1']], [403, 0, 1, 1]],
            'an array with the choice of this server' => [['domain' => [':local']], [403, 0, 1, 1]]
        ] as $label => list($fields, $did)
    ) {
        $is("the form, $label", ['Invalid Login', $did], $post($fields));
    }
    // The audit row is the one of a sign-in.
    $is('the form, a domain that the plugin vouches for', [null, [202, 1, 0, 1]], $post(['domain' => 'example1', 'upass' => 'vouch']));

    // With a directory page, no domain is a local account: a directory cannot
    // let anybody in.
    foreach (['no field' => [], 'a blank choice' => ['domain' => ''], 'blanks' => ['domain' => ' ']] as $label => $fields) {
        $is("a list and $label: an account of a directory", ['Invalid Login', [403, 1, 1, 1]], $post($fields + ['upass' => 'vouch'], ['example1']));
        $is("a list and $label: a local account", [null, [202, 1, 1, 1]], $post($fields, ['example1']));
        $is("no list and $label: an account of a directory", [null, [202, 1, 0, 1]], $post($fields + ['upass' => 'vouch']));
    }
    $is('a list and an array', ['Invalid Login', [403, 0, 1, 1]], $post(['domain' => ['example1']], ['example1']));
    $is('a list and its domain', [null, [202, 1, 0, 1]], $post(['domain' => 'example1', 'upass' => 'vouch'], ['example1']));

    /*
     * The list.
     */
    $given = [];
    $hooks->register('LOGIN_PAGE_PROVIDERS', static function () {
        if (isset($GLOBALS['broken'])) {
            throw $GLOBALS['broken'];
        }
    });
    $hooks->register('LOGIN_PAGE_DOMAINS', static function ($arguments) use (&$given) {
        $arguments['domains'] = $given;
        if (isset($GLOBALS['fail'])) {
            throw $GLOBALS['fail'];
        }
    });
    $list = static function ($domains) use (&$given) {
        $given = $domains;
        return ProcessLogin::loginDomains();
    };
    $both = ['example1', 'example2'];
    $t->check('two domains, in order', $both === $list(['example2', 'example1']));
    $t->check('one domain is enough', ['example1'] === $list(['example1']));
    $t->check('no domain', [] === $list([]));
    $t->check('one domain in two spellings', ['example1'] === $list(['example1', 'EXAMPLE1', 'example1']));
    $t->check('no array at all', [] === $list('example1') && [] === $list(null));
    $t->check('names in lower case, each once', $both === $list(['Example2', 'example1', 'example2']));
    $t->check('nothing else than names', $both === $list([
        'example1',
        'example2',
        '',
        ':local',
        'a b',
        "example3\n",
        '<script>alert(1)</script>',
        '" onfocus="alert(1)',
        '.example4',
        str_repeat('a', 65),
        5,
        null,
        ['example5'],
        new \stdClass()
    ]));

    /*
     * The two pages.
     */
    $form = static function ($directory = null) {
        $_GET = null === $directory ? [] : ['directory' => $directory];
        ob_start();
        ProcessLogin::mainLoginForm();
        return ob_get_clean();
    };
    $button = 'href="../management/login.php?directory=1"';
    $given = [];
    $t->check('no domain: no button and no select', false === strpos($form(), $button) && false === strpos($form('1'), 'name="domain"'));
    $given = ['example1', 'example2'];
    $page = $form();
    $t->check('the page for local accounts has the button', 1 === substr_count($page, $button) && false !== strpos($page, 'Directory sign-in'));
    $t->check('and no select', false === strpos($page, 'name="domain"'));
    $t->check('another value of the parameter is that page too', $page === $form('2') && $page === $form(['1']));
    $page = $form('1');
    $t->check(
        'the directory page has the select, after the password and before the button',
        strpos($page, 'id="upass"') < strpos($page, '<select class="form-select" name="domain" id="domain" required>')
            && strpos($page, 'name="domain"') < strpos($page, 'loginSubmit')
    );
    $t->check('with a label', false !== strpos($page, '<label class="form-label" for="domain">Domain</label>'));
    $t->check('nothing is chosen', false !== strpos($page, '<option value="">Choose a domain</option><option value="example1">example1</option><option value="example2">example2</option></select>'));
    $t->check('and a way back', false !== strpos($page, '<a href="../management/login.php">') && false === strpos($page, $button));
    $given = ['example1'];
    $t->check('one domain is chosen', false !== strpos($form('1'), 'required><option value="example1">example1</option></select>'));

    $warning = 'FOG did not redirect you';
    $t->check('no message without a conflict', false === strpos($form(), $warning));
    ProcessLogin::$redirectConflict = true;
    $t->check('two plugins that redirect: the page says so', 1 === substr_count($form(), $warning));
    ProcessLogin::$redirectConflict = false;

    $given = ['example1', 'example2'];
    foreach ([new \Exception('gone away'), new \Error('broken')] as $fail) {
        $GLOBALS['logged'] = [];
        $page = $form();
        $logged = $GLOBALS['logged'];
        $label = get_class($fail) . ' in a plugin';
        $t->check("$label: the form is there, without a list", false !== strpos($page, 'loginSubmit') && false === strpos($page, 'name="domain"'));
        $t->check("$label: one log line", 1 === count($logged) && false !== strpos($logged[0], $fail->getMessage()));
    }

    unset($fail);
    $broken = new \Exception('no provider');
    $GLOBALS['logged'] = [];
    $page = $form();
    $t->check('a plugin that fails to give its button: the form is there', false !== strpos($page, 'loginSubmit') && false !== strpos($page, $button));
    $t->check('and one log line', 1 === count($GLOBALS['logged']) && false !== strpos($GLOBALS['logged'][0], 'no provider'));
    unset($broken);

    $t->finish();
}
