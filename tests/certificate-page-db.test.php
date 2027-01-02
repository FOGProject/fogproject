<?php
/**
 * The Client Certificates page against a real scratch database (#4440).
 *
 * WHAT THIS PINS, through the real page:
 *  - an upload stores what FOG read from the file, and a refused file stores
 *    nothing and says why;
 *  - the list has the name, the kind, the subject and the end, marks one that
 *    ends within 60 days and one that ended, and does not hold the
 *    certificate;
 *  - the edit page shows the fields of the certificate as text, and its post
 *    changes the name and the description only, also when the request names
 *    other fields;
 *  - the names in a certificate are escaped.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/certificate-page-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

namespace FOG\Pages {
    /**
     * PHP fills its list of uploads from a web request only.
     */
    function is_uploaded_file($path)
    {
        return '' !== $path && is_file($path);
    }
}

namespace {
    use FOG\Items\Certificate;
    use FOG\Pages\CertificateManagement;

    if (!getenv('FOG_TEST_DSN')) {
        echo "SKIP certificate page db: FOG_TEST_DSN not set\n";
        exit(0);
    }
    require_once __DIR__ . '/lib/edit-field-db.php';
    require_once __DIR__ . '/lib/certificate-maker.php';
    $pdo = efdBoot('certificate');
    $t = new FogChecks();

    /**
     * The real page, stubbed as EfdPageStub says.
     */
    class CertPage extends CertificateManagement
    {
        use EfdPageStub;
    }

    $call = static function ($method, $id = 0, array $post = [], $file = null, $tab = '') {
        efdRequest('certificate', $tab, $post);
        $GLOBALS['sub'] = $id > 0 ? 'edit' : 'add';
        $GLOBALS['id'] = $id > 0 ? $id : null;
        $_FILES = [];
        $path = '';
        if (null !== $file) {
            $path = (string)tempnam(sys_get_temp_dir(), 'fogup');
            file_put_contents($path, $file);
            $_FILES['certificatefile'] = ['name' => 'ca.pem', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => strlen($file)];
        }
        $page = new CertPage();
        ob_start();
        try {
            $page->$method();
            $sent = [0, [], ob_get_contents()];
        } catch (EfdSent $e) {
            $sent = [$e->status, $e->body, ''];
        }
        ob_end_clean();
        if ('' !== $path) {
            unlink($path);
        }

        return $sent;
    };
    $rows = static function () use ($pdo) {
        return $pdo->query('SELECT * FROM `certificates` ORDER BY `certID`')->fetchAll(\PDO::FETCH_ASSOC);
    };

    // --- upload -----------------------------------------------------------------
    $root = certMake('Page Root');
    list($status, $body) = $call('addPost', 0, ['certificate' => 'Root', 'description' => 'text'], $root['pem']);
    $t->check("an upload is stored ($status)", 201 === $status && 1 === count($rows()));
    $row = $rows()[0] ?? [];
    $t->check(
        'the row has the fields of the certificate',
        'Root' === $row['certName'] && 'text' === $row['certDescription'] && 'root' === $row['certKind']
        && hash('sha256', $root['der']) === $row['certSha256'] && 'field-tester' === $row['certCreatedBy']
    );
    openssl_pkey_export($root['key'], $keyPem, null, certConfig());
    foreach (
        [
            'a private key' => [$keyPem, 'holds a private key'],
            'the same certificate' => [$root['der'], 'already has this certificate'],
            'a text' => ['hello', 'no certificate'],
            'no file' => [null, 'Choose a certificate file']
        ] as $what => $case
    ) {
        list($status, $body) = $call('addPost', 0, ['certificate' => 'Second'], $case[0]);
        $t->check(
            "$what is refused ($status)",
            400 === $status && false !== strpos((string)($body['error'] ?? ''), $case[1]) && 1 === count($rows())
        );
    }
    $second = certMake('Page Second', $root, true, 30);
    list($status, $body) = $call('addPost', 0, ['certificate' => 'Root'], $second['pem']);
    $t->check("a name that is taken is refused ($status)", 400 === $status && 1 === count($rows()));
    list($status) = $call('addPost', 0, ['certificate' => ''], $second['pem']);
    $t->check("an empty name is refused ($status)", 400 === $status && 1 === count($rows()));
    list($status) = $call('addPost', 0, ['certificate' => 'Second'], $second['der']);
    $t->check("a DER file is stored ($status)", 201 === $status && 2 === count($rows()));

    // --- list -------------------------------------------------------------------
    $pdo->exec(
        "INSERT INTO `certificates` (`certName`, `certKind`, `certSha256`, `certValidFrom`, `certValidTo`, `certDer`) "
        . "VALUES ('Zold', 'root', REPEAT('a', 64), '2001-01-01 00:00:00', '2002-01-01 00:00:00', 'x')"
    );
    list($status, $body) = $call('getList');
    $list = json_decode((string)json_encode($body['data'] ?? []), true);
    $t->check("the list answers each certificate ($status)", ['Root', 'Second', 'Zold'] === array_column($list, 'name'));
    $t->check('the kinds', ['Root', 'Intermediate', 'Root'] === array_column($list, 'kind'));
    $t->check('the mark for the end', ['', 'soon', 'ended'] === array_column($list, 'endState'));
    $t->check('the list does not hold the certificate', false === strpos((string)json_encode($list), base64_encode($root['der'])) && !isset($list[0]['der']));

    // --- edit -------------------------------------------------------------------
    $id = (int)$row['certID'];
    list(, , $html) = $call('edit', $id);
    $t->check('the edit page shows the SHA-256', false !== strpos($html, $row['certSha256']));
    $t->check(
        'the names in the certificate are escaped',
        false !== strpos($html, 'FOG &lt;b&gt;test&lt;/b&gt;') && false === strpos($html, 'FOG <b>')
    );
    preg_match_all('/<(?:input|textarea|select)[^>]* name="([^"]+)"/', $html, $inputs);
    $t->check(
        'only the name and the description have an input (' . implode(',', $inputs[1]) . ')',
        ['certificate', 'description'] === array_values(array_diff(array_unique($inputs[1]), ['_csrf', 'baseline', '_baseline']))
    );
    $before = $rows()[0];
    list($status) = $call(
        'editPost',
        $id,
        ['certificate' => 'Renamed', 'description' => 'new', 'kind' => 'intermediate', 'sha256' => 'x', 'der' => 'x', 'certificatefile' => 'x'],
        $second['pem'],
        'certificate-general'
    );
    $after = $rows()[0];
    $t->check("the post changes the name and the description ($status)", 2 === intdiv($status, 100) && 'Renamed' === $after['certName'] && 'new' === $after['certDescription']);
    $skip = ['certName' => 1, 'certDescription' => 1];
    $t->check('the post changes nothing else', array_diff_key($before, $skip) === array_diff_key($after, $skip));
    list($status) = $call('editPost', $id, ['certificate' => 'Second', 'description' => ''], null, 'certificate-general');
    $t->check("a rename to a name that is taken is refused ($status)", 4 === intdiv($status, 100) && 'Renamed' === $rows()[0]['certName']);

    $t->finish();
}
