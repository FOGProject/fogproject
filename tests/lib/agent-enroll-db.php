<?php
/**
 * What the agent enroll tests share: the application's connection with a
 * hook, a stored host, and an agent with a fresh key.
 *
 * A test that requires this file names FOG_TEST_DSN in its own source and
 * skips without it. The database is the one wsafeSetup() made.
 */

require_once __DIR__ . '/api-write-safety-db.php';
require_once __DIR__ . '/directory-db-connect.php';

use FOG\Agent\Enrollment;

/**
 * The application's connection, with one hook that runs once, just before the
 * first statement that matches.
 */
class EnrollMacPdo extends \PDO
{
    /**
     * [PCRE, callable], or null.
     *
     * @var array|null
     */
    public static $before;

    /**
     * @param string $statement The SQL.
     * @param array  $options   The driver options.
     *
     * @return \PDOStatement|false
     */
    #[\ReturnTypeWillChange]
    public function prepare($statement, $options = [])
    {
        if (null !== self::$before && 1 === preg_match(self::$before[0], (string)$statement)) {
            $run = self::$before[1];
            self::$before = null;
            $run();
        }

        return parent::prepare($statement, $options);
    }
}

/**
 * Boots FOG on the scratch database.
 *
 * @param string $db the database that wsafeSetup() made
 *
 * @return void
 */
function enrollBoot($db)
{
    FogTestHarness::boot('agent-enroll-db');
    if (!defined('FOG_VERSION')) {
        define('FOG_VERSION', '1.6.0-snapshot');
    }
    if (!defined('FOG_CHANNEL')) {
        define('FOG_CHANNEL', 'snapshot');
    }
    putenv('FOG_DIRECTORY_TEST_DB=' . $db);
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    directoryTestBindPdodb(
        new EnrollMacPdo(
            directoryTestDsn($db),
            false === $user ? 'root' : $user,
            false === $pass ? '' : $pass,
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false]
        )
    );
    // Creating a pending host reaches MACAddress, which logs through FOGCore.
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
}

/**
 * The real foreign keys: a deleted host takes its rows with it.
 *
 * @param \PDO $pdo the scratch database
 *
 * @return void
 */
function enrollForeignKeys(\PDO $pdo)
{
    foreach (
        [
            'agentEnrollment' => 'aeHostID',
            'hostMAC' => 'hmHostID',
            'inventory' => 'iHostID',
            'hostAgents' => 'haHostID'
        ] as $table => $column
    ) {
        $pdo->exec(
            "ALTER TABLE `$table` ADD CONSTRAINT `fk_{$table}_$column` "
            . "FOREIGN KEY (`$column`) REFERENCES `hosts` (`hostID`) ON DELETE CASCADE"
        );
    }
}

/**
 * Stores a host, deployed just now, with its MACs. The first is its primary.
 *
 * @param \PDO   $pdo     the scratch database
 * @param string $name    the host name
 * @param int    $pending 1 for a host that waits for an admin
 * @param array  $macs    the MACs
 *
 * @return int
 */
function enrollMacHost(\PDO $pdo, $name, $pending, array $macs)
{
    $pdo->prepare('INSERT INTO `hosts` (`hostName`, `hostPending`, `hostLastDeploy`) VALUES (?, ?, NOW())')
        ->execute([$name, $pending]);
    $id = (int)$pdo->lastInsertId();
    foreach ($macs as $i => $mac) {
        $pdo->prepare('INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (?, ?, ?)')
            ->execute([$id, $mac, 0 === $i ? 1 : 0]);
    }

    return $id;
}
/**
 * One agent with a fresh key.
 *
 * @param string $name    the hostname it sends
 * @param array  $macs    the MACs it sends
 * @param bool   $feature whether it declares directory-join-target-v1
 * @param string $token   the token it sends
 *
 * @return array [closure that polls, with fields to replace, and answers "<code> <JSON body>", fingerprint, body]
 */
function enrollMacAgent($name, array $macs, $feature = false, $token = '')
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_csr_export(openssl_csr_new(['commonName' => $name], $key, ['digest_alg' => 'sha256']), $csr);
    $body = [
        'protocol' => 1,
        'csr_pem' => $csr,
        'identity' => ['system_uuid' => '', 'system_serial' => 'SER-' . $name, 'macs' => $macs],
        'hostname' => $name,
        'os' => 'linux',
        'token' => $token,
    ];
    if ($feature) {
        $body['features'] = ['directory-join-target-v1'];
    }

    return [
        static function (array $more = []) use ($body) {
            try {
                list($code, $payload) = Enrollment::handle($more + $body, '203.0.113.9');

                return $code . ' ' . json_encode($payload);
            } catch (\RuntimeException $e) {
                return $e->getCode() . ' ' . $e->getMessage();
            } catch (\Throwable $e) {
                return '500 ' . get_class($e);
            }
        },
        Enrollment::fingerprint($csr),
        $body,
    ];
}
