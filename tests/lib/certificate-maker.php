<?php
/**
 * Makes certificates with openssl for the certificate tests (#4440). Each key
 * is made when the test runs and is never printed.
 */

/**
 * The openssl config of the tests, in a file of this process.
 *
 * @param string $comment a text that makes a certificate larger
 *
 * @return array the options for openssl_csr_new() and openssl_csr_sign()
 */
function certConfig($comment = 'x')
{
    static $files = [];
    if (!isset($files[$comment])) {
        $file = (string)tempnam(sys_get_temp_dir(), 'fogcert');
        file_put_contents(
            $file,
            "[req]\ndistinguished_name = dn\n[dn]\n"
            . "[ca]\nbasicConstraints = critical,CA:TRUE,pathlen:1\nnsComment = \"$comment\"\n"
            . "[leaf]\nbasicConstraints = CA:FALSE\n"
        );
        register_shutdown_function('unlink', $file);
        $files[$comment] = $file;
    }
    return ['config' => $files[$comment], 'digest_alg' => 'sha256', 'private_key_bits' => 2048];
}

/**
 * One certificate.
 *
 * @param string     $name    the common name
 * @param array|null $signer  the answer of this function for the CA that
 *                            signs it. null signs it with its own key
 * @param bool       $ca      whether it is a CA
 * @param int        $days    the days until it ends, 0 for an ended one
 * @param array      $options `comment`, `ec` for an elliptic curve key, and
 *                            `key` for a key that exists
 *
 * @return array pem, der, key and x509
 */
function certMake($name, $signer = null, $ca = true, $days = 400, array $options = [])
{
    $config = certConfig($options['comment'] ?? 'x');
    $keyOptions = $config;
    if (!empty($options['ec'])) {
        $keyOptions += ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
    }
    $key = $options['key'] ?? openssl_pkey_new($keyOptions);
    $csr = openssl_csr_new(
        ['commonName' => $name, 'organizationName' => 'FOG <b>test</b>'],
        $key,
        $config
    );
    $x509 = openssl_csr_sign(
        $csr,
        $signer['x509'] ?? null,
        $signer['key'] ?? $key,
        $days,
        $config + ['x509_extensions' => $ca ? 'ca' : 'leaf'],
        random_int(1, 2147483647)
    );
    openssl_x509_export($x509, $pem);

    return ['pem' => $pem, 'der' => certDer($pem), 'key' => $key, 'x509' => $x509];
}

/**
 * The bytes in a PEM text.
 *
 * @param string $pem the text, with one block
 *
 * @return string
 */
function certDer($pem)
{
    return (string)base64_decode((string)preg_replace('/-----[^-]+-----|\s/', '', $pem));
}

/**
 * A root with a SHA-1 signature, from a root with a SHA-256 one. A crypto
 * policy can stop openssl from making one, so this writes the signature.
 *
 * @param array $root the answer of certMake() for a root
 *
 * @return string DER
 */
function certSha1Root(array $root)
{
    $sha256 = hex2bin('2a864886f70d01010b');
    $sha1 = hex2bin('2a864886f70d010105');
    $der = str_replace($sha256, $sha1, $root['der']);
    // The certificate and its body both have a length of two bytes.
    $body = substr($der, 4, 4 + unpack('n', substr($der, 6, 2))[1]);
    openssl_private_encrypt(
        hex2bin('3021300906052b0e03021a05000414') . sha1($body, true),
        $signature,
        $root['key']
    );

    return substr($der, 0, -strlen($signature)) . $signature;
}
