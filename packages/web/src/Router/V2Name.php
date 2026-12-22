<?php
/**
 * The names of the fields of /api/v2.
 *
 * PHP version 7.4+
 *
 * @category V2Name
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

/**
 * Turns a v1 name into its v2 name (ADR 0050, "Names").
 *
 * camelCase, with an acronym as a word: imageID is imageId, ADDomain is
 * adDomain. The case and the word breaks change, never the words, so a reader
 * maps one name to the other by eye. The rule finds the breaks a name shows (a
 * capital, an underscore). WORDS holds the names that show none.
 *
 * tests/api-v2-routes.test.php pins every core name.
 *
 * @category V2Name
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class V2Name
{
    /**
     * Run-together words, lowercase, and the same letters with the breaks.
     * Matched on a whole word of the name, so the entry for storagegroup also
     * serves storagegroupID.
     */
    const WORDS = [
        'adou' => 'ad_ou',
        'allowednetworks' => 'allowed_networks',
        'apionly' => 'api_only',
        'authsource' => 'auth_source',
        'biosdate' => 'bios_date',
        'biosexit' => 'bios_exit',
        'biosvendor' => 'bios_vendor',
        'biosversion' => 'bios_version',
        'bypassbitlocker' => 'bypass_bitlocker',
        'caseasset' => 'case_asset',
        'caseman' => 'case_man',
        'caseserial' => 'case_serial',
        'casever' => 'case_ver',
        'completetime' => 'complete_time',
        'cpucurrent' => 'cpu_current',
        'cpuman' => 'cpu_man',
        'cpumax' => 'cpu_max',
        'cpuversion' => 'cpu_version',
        'diskselect' => 'disk_select',
        'efiexit' => 'efi_exit',
        'ftppath' => 'ftp_path',
        'ftpport' => 'ftp_port',
        'gpuproducts' => 'gpu_products',
        'gpuvendors' => 'gpu_vendors',
        'graphcolor' => 'graph_color',
        'hdfirmware' => 'hd_firmware',
        'hdmodel' => 'hd_model',
        'hdserial' => 'hd_serial',
        'keysequence' => 'key_sequence',
        'lastcheckin' => 'last_checkin',
        'lastping' => 'last_ping',
        'logpath' => 'log_path',
        'maxwait' => 'max_wait',
        'mbasset' => 'mb_asset',
        'mbman' => 'mb_man',
        'mbproductname' => 'mb_product_name',
        'mbserial' => 'mb_serial',
        'mbversion' => 'mb_version',
        'memserials' => 'mem_serials',
        'packtype' => 'pack_type',
        'passreset' => 'pass_reset',
        'pathtype' => 'path_type',
        'pingmethod' => 'ping_method',
        'pingstatus' => 'ping_status',
        'runfile' => 'run_file',
        'sbenrollcert' => 'sb_enroll_cert',
        'sbenrolled' => 'sb_enrolled',
        'sbenrollvia' => 'sb_enroll_via',
        'sbstate' => 'sb_state',
        'sbstatetime' => 'sb_state_time',
        'sectorsize' => 'sector_size',
        'sendernode' => 'sender_node',
        'senderpid' => 'sender_pid',
        'senderstart' => 'sender_start',
        'sessclients' => 'sess_clients',
        'sessionjoin' => 'session_join',
        'snapinpath' => 'snapin_path',
        'srvsize' => 'srv_size',
        'sshport' => 'ssh_port',
        'sslpath' => 'ssl_path',
        'starttime' => 'start_time',
        'storagegroup' => 'storage_group',
        'storagenode' => 'storage_node',
        'syncpath' => 'sync_path',
        'sysman' => 'sys_man',
        'sysproduct' => 'sys_product',
        'sysserial' => 'sys_serial',
        'systype' => 'sys_type',
        'sysuuid' => 'sys_uuid',
        'sysversion' => 'sys_version',
        'tokenlock' => 'token_lock',
        'tokenlocktime' => 'token_lock_time',
        'transferstart' => 'transfer_start',
        'trustedcidrs' => 'trusted_cidrs',
        'usergroup' => 'user_group',
    ];
    /**
     * The v2 name of a field.
     *
     * @param string $name The v1 name.
     *
     * @return string
     */
    public static function field($name)
    {
        $name = (string)$name;
        $words = [];
        foreach (self::_split($name) as $word) {
            $word = strtolower($word);
            foreach (explode('_', self::WORDS[$word] ?? $word) as $part) {
                $words[] = $words ? ucfirst($part) : $part;
            }
        }

        return $words ? implode('', $words) : $name;
    }
    /**
     * The words a name shows: broken at an underscore, at a capital after a
     * lowercase letter or a digit, and before the last capital of a run
     * (NFSFailures is NFS, Failures).
     *
     * @param string $name The name.
     *
     * @return array
     */
    private static function _split($name)
    {
        return preg_split(
            '/_+|(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/',
            $name,
            -1,
            PREG_SPLIT_NO_EMPTY
        ) ?: [];
    }
}
