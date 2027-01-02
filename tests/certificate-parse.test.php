<?php
/**
 * What FOG reads from an uploaded certificate, and what it refuses (#4440,
 * ADR 0073).
 *
 * THE RISK. The result decides which store of a computer a certificate goes
 * in. A file with a private key that passes would be stored and sent to
 * every computer. So each kind of file has a case here, with certificates and
 * keys that the test makes.
 *
 * Usage: php tests/certificate-parse.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Certificate;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/certificate-maker.php';

FogTestHarness::boot('certificate-parse');
$t = new FogChecks();
$same = static function ($label, $want, $got) use ($t) {
    $t->check($label . ($want === $got ? '' : ': got ' . json_encode($got)), $want === $got);
};

$root = certMake('Test Root');
$sub = certMake('Test Sub CA', $root);
$server = certMake('server.example', $root, false);
$selfServer = certMake('self.example', null, false);
$read = static function ($bytes) {
    return Certificate::parse($bytes);
};
$kind = static function ($bytes) {
    $read = Certificate::parse($bytes);

    return $read['kind'] ?? 'refused: ' . $read['refusal'];
};
$refused = static function ($bytes, $words) {
    $read = Certificate::parse($bytes);

    return ['refusal'] === array_keys($read) && false !== strpos($read['refusal'], $words);
};

// --- accepted ---------------------------------------------------------------
$same('PEM: signed by its own key is a root', 'root', $kind($root['pem']));
$same('DER is read', 'root', $kind($root['der']));
$same('DER in base64 is read', 'root', $kind(base64_encode($root['der'])));
$same('a CA that another CA signed is an intermediate', 'intermediate', $kind($sub['pem']));
$same('a server certificate signed by its own key is a root', 'root', $kind($selfServer['pem']));
$same('text around the block is ignored', 'root', $kind("subject=x\n" . $root['pem'] . "\nend\n"));
$same('Windows line ends are read', 'root', $kind(str_replace("\n", "\r\n", $root['pem'])));
$same('an elliptic curve root is read', 'root', $kind(certMake('EC', null, true, 400, ['ec' => true])['pem']));
$same(
    'an elliptic curve CA below an RSA root is an intermediate',
    'intermediate',
    $kind(certMake('EC sub', $root, true, 400, ['ec' => true])['pem'])
);
$same('a root with a SHA-1 signature is read', 'root', $kind(certSha1Root($root)));
$broken = certSha1Root($root);
$broken[strlen($broken) - 1] = chr(ord($broken[strlen($broken) - 1]) ^ 1);
$t->check('a damaged SHA-1 signature is not one of its own key', 'root' !== $kind($broken));
$same('a certificate just below 16 KiB is read', 'root', $kind(certMake('Big', null, true, 400, ['comment' => str_repeat('a', 15000)])['pem']));

$fields = $read($sub['pem']);
$info = openssl_x509_parse($sub['pem']);
$same('the fields', ['kind', 'subject', 'issuer', 'serial', 'sha256', 'validFrom', 'validTo', 'der'], array_keys($fields));
$same('the subject', 'CN=Test Sub CA, O=FOG <b>test</b>', $fields['subject']);
$same('the issuer', 'CN=Test Root, O=FOG <b>test</b>', $fields['issuer']);
$same('the serial', $info['serialNumberHex'], $fields['serial']);
$same('the SHA-256 is the one of openssl', openssl_x509_fingerprint($sub['pem'], 'sha256'), $fields['sha256']);
$same('the start', $info['validFrom_time_t'], $fields['validFrom']);
$same('the end', $info['validTo_time_t'], $fields['validTo']);
$same('the certificate, as DER in base64', base64_encode($sub['der']), $fields['der']);

// The same certificate with a longer spelling of its length.
$loose = "\x30\x83\x00" . substr($root['der'], 2);
$same('a loose encoding is stored as the strict one', hash('sha256', $root['der']), Certificate::parse($loose)['sha256'] ?? null);

// --- refused ----------------------------------------------------------------
// The subject as a PrintableString, the issuer as a UTF8String, signed again.
$text = "\x0c\x09Test Root";
$mixed = substr_replace($root['der'], "\x13", (int)strrpos($root['der'], $text), 1);
$body = substr($mixed, 4, 4 + unpack('n', substr($mixed, 6, 2))[1]);
openssl_sign($body, $signature, $root['key'], OPENSSL_ALGO_SHA256);
$mixed = substr($mixed, 0, -strlen($signature)) . $signature;
$t->check('the two names differ only in the string type', 2 === substr_count($root['der'], $text));
$t->check('a root with the same name in two string types', $refused($mixed, 'names another issuer'));
$twoNames = certMake('Another name', $root, true, 400, ['key' => $root['key']]);
$t->check('a root that names another issuer: the agent refuses it', $refused($twoNames['pem'], 'names another issuer'));
openssl_pkey_export($root['key'], $keyPem, null, certConfig());
openssl_pkey_export($root['key'], $lockedPem, 'not a secret', certConfig());
openssl_pkcs12_export($root['x509'], $p12, $root['key'], 'not a secret');
openssl_pkey_export(certMake('EC key', null, true, 400, ['ec' => true])['key'], $ecPem, null, certConfig());
$key = 'holds a private key';
$t->check('a private key as PEM', $refused($keyPem, $key));
$t->check('an encrypted private key as PEM', $refused($lockedPem, $key));
$t->check('an elliptic curve key as PEM', $refused($ecPem, $key));
$t->check('an old RSA key as PEM', $refused("-----BEGIN RSA PRIVATE KEY-----\nAAAA\n-----END RSA PRIVATE KEY-----\n", $key));
$t->check('an OpenSSH key', $refused("-----BEGIN OPENSSH PRIVATE KEY-----\nAAAA\n-----END OPENSSH PRIVATE KEY-----\n", $key));
$t->check('a PuTTY key', $refused("PuTTY-User-Key-File-3: ssh-rsa\n", $key));
$t->check('a certificate before a private key', $refused($root['pem'] . $keyPem, $key));
$t->check('a private key before a certificate', $refused($keyPem . $root['pem'], $key));
$t->check('a private key as DER', $refused(certDer($keyPem), $key));
$t->check('an encrypted private key as DER', $refused(certDer($lockedPem), $key));
$t->check('an elliptic curve key as DER', $refused(certDer($ecPem), $key));
$t->check('a private key as base64', $refused(base64_encode(certDer($keyPem)), $key));
$t->check('a PKCS#12 file', '' !== $p12 && $refused($p12, $key));
$t->check('a PKCS#12 file as base64', $refused(base64_encode($p12), $key));
$leaks = false;
foreach ([$keyPem, $lockedPem, certDer($keyPem), $p12] as $secret) {
    $leaks = $leaks || false !== strpos((string)json_encode($read($secret), JSON_INVALID_UTF8_SUBSTITUTE), 'MII');
}
$t->check('the refusal holds no part of the file', !$leaks);

$many = 'more than one certificate';
foreach (['TRUSTED CERTIFICATE', 'PKCS7'] as $type) {
    $other = str_replace('CERTIFICATE', $type, $sub['pem']);
    $t->check("a certificate and a $type block", $refused($root['pem'] . $other, $many));
}
$t->check('a certificate as PEM and another as DER', $refused($root['pem'] . $sub['der'], $many));
$t->check('two certificates as PEM', $refused($root['pem'] . $sub['pem'], $many));
$t->check('two certificates as DER', $refused($root['der'] . $sub['der'], $many));
$t->check('an ended certificate', $refused(certMake('Old', null, true, 0)['pem'], 'has ended'));
$t->check('a server certificate that a CA signed', $refused($server['pem'], 'the computers need that one'));
$t->check(
    'a certificate above 16 KiB',
    $refused(certMake('Huge', null, true, 400, ['comment' => str_repeat('a', 17000)])['pem'], 'larger than 16 KiB')
);
$t->check('a file that is far too large', $refused(str_repeat('a', 300000), 'larger than 16 KiB'));
$none = 'no certificate';
$t->check('an empty file', $refused('', $none));
$t->check('a text', $refused('hello', $none));
$t->check('a path is not opened', $refused('file:///etc/hostname', $none));
$t->check('a cut certificate', $refused(substr($root['der'], 0, 300), $none));
$t->check('a cut PEM block', $refused(substr($root['pem'], 0, 300), $none));
$t->check('other DER', $refused("\x30\x03\x02\x01\x05", $key) && $refused("\x30\x02\x05\x00", $none));
$t->check('a block that is no certificate', $refused("-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n", $none));
openssl_csr_export(openssl_csr_new(['commonName' => 'x'], $root['key'], certConfig()), $csrPem);
$t->check('a signing request', $refused($csrPem, $none) && $refused(certDer($csrPem), $none));

// --- the end ----------------------------------------------------------------
$at = static function ($days) {
    return (new \DateTime('@' . (time() + $days * 86400)))->setTimezone(Certificate::storageTimeZone())->format('Y-m-d H:i:s');
};
$same('a certificate that ended', 'ended', Certificate::endState($at(-1)));
$same('a certificate that ends in 59 days', 'soon', Certificate::endState($at(59)));
$same('a certificate that ends in 61 days', '', Certificate::endState($at(61)));

$t->finish();
