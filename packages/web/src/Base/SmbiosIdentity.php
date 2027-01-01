<?php
/**
 * The rules for identifying a machine by what its firmware reports.
 *
 * PHP version 7.4+
 *
 * @category SmbiosIdentity
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Base;

/**
 * The rules for identifying a machine by what its firmware reports (#198).
 *
 * Pure functions over strings and arrays: no database, no globals, nothing
 * inherited. That is deliberate twice over. tests/smbios-host-identity.test.php
 * drives the whole decision with arrays, and the boot-menu render harness
 * (tests/lib/bootmenu-harness.php), which stubs FOGBase and loads no manager,
 * can require this file as-is. HostManager::resolveHostBySmbios() adds the
 * inventory query and the pending check around pick().
 *
 * @category SmbiosIdentity
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class SmbiosIdentity
{
    /**
     * The inventory fields a booting machine can be identified by, and the
     * order they are reported in. iPXE reads the first four straight out of
     * SMBIOS (${uuid}, ${serial}, ${board-serial}, ${asset}) and FOS stores
     * the same four from dmidecode, so a value seen at boot and a value
     * stored from inventory are the same bytes once canonicalized. The fifth
     * field, `memserials`, is built from several values (see below).
     *
     * `caseasset` is the CHASSIS asset tag (SMBIOS type 3). That is what
     * iPXE's ${asset} reads, not the baseboard tag FOS stores as `mbasset`.
     * On the Dell this was written on, the chassis tag is set and the board
     * tag is empty. It is the one value an administrator can set by hand in
     * firmware, which is why it is scored at all: it is the human-settable
     * tiebreaker for machines whose other three fields are placeholders.
     *
     * `memserials` is the fifth field. It is a fingerprint of the SMBIOS
     * type 17 memory-device serial numbers, computed by the server, see
     * memoryFingerprint() (#2329). No client sends it as one value: iPXE
     * sends the serials one by one (memserial0 ...), and FOS sends them one
     * per line.
     *
     * @var array
     */
    const FIELDS = [
        'sysuuid',
        'sysserial',
        'mbserial',
        'caseasset',
        'memserials'
    ];
    /**
     * How many SMBIOS type 17 (memory device) instances iPXE sends, as
     * memserial0 .. memserial7 (#2329).
     *
     * @var int
     */
    const MEMORY_INSTANCES = 8;
    /**
     * The name of the memory fingerprint in FIELDS (#2329).
     *
     * @var string
     */
    const MEMORY_FIELD = 'memserials';
    /**
     * The fields the memory fingerprint needs beside it before it scores
     * (#1902), as keys so they work with array_intersect_key().
     *
     * @var array
     */
    const PRIMARY = ['sysuuid' => true, 'sysserial' => true, 'mbserial' => true];
    /**
     * The fields that say whether a booting machine is the stored host,
     * in rank order (see contradicts()).
     *
     * @var array
     */
    const SERIALS = [
        'sysserial',
        'mbserial'
    ];
    /**
     * The FOG_HOST_IDENTIFY_SMBIOS values that read the firmware at all.
     * Anything else, a missing setting included, is `off`.
     *
     * @var array
     */
    const MODES = [
        'log',
        'enforce',
        'register'
    ];
    /**
     * Values firmware ships when a field was never programmed. Compared
     * case-insensitively after canonicalization. Every entry here was seen
     * on real hardware -- most are from issue #198's thread -- and each
     * one, left in, would match every unit of that make and model to one
     * host. Values made of ONE REPEATED CHARACTER ('0', '000000000',
     * 'FFFFFFFF-FFFF-FFFF-FFFF-FFFFFFFFFFFF', the MSI UUID that got the
     * first attempt at this reverted) are caught by a rule in isUsable(),
     * not listed.
     *
     * @var array
     */
    const PLACEHOLDERS = [
        '00020003-0004-0005-0006-000700080009',
        '12345678-1234-5678-90AB-CDDEEFAABBCC',
        '123456789',
        'Not Present',
        'Not Settable',
        'Not Specified',
        'Not Applicable',
        'Not Available',
        'None',
        'N/A',
        'Unknown',
        'Default string',
        'To be filled by O.E.M.',
        'To Be Set By OEM',
        'Enter Serial',
        'Type2 - Board Serial Number',
        'Base Board Serial Number',
        'System Serial Number',
        'Chassis Serial Number',
        'Chassis Asset Tag',
        'Asset Tag',
        'No Asset Tag',
        'No Asset Information',
        // A well-known empty memory slot value (#2329).
        'NO DIMM',
        // A firmware default chassis asset tag, seen on many machines (#2323).
        'Asset-1234567890',
        '.PCIE2'
    ];
    /**
     * Where the administrator's own placeholder list comes from, or null.
     *
     * PLACEHOLDERS holds only the values FOG has seen. A site can meet a
     * new one before FOG ships it (#2323). The setting
     * FOG_HOST_IDENTIFY_SMBIOS_IGNORE lets the administrator add it at
     * once. LoadGlobals registers the reader here, so this class still reads
     * no database. The boot-menu harness registers nothing and sees only
     * PLACEHOLDERS.
     *
     * @var callable|null
     */
    private static $_ignoreSource = null;
    /**
     * The administrator's list, read once per request. Null until read.
     *
     * @var array|null
     */
    private static $_ignore = null;
    /**
     * Register the reader of the administrator's placeholder list.
     *
     * The reader returns the raw setting: one value per line. It runs on
     * the first isUsable() call, not here, so a request that never checks
     * an identity reads no setting. Null removes the reader.
     *
     * @param callable|null $source returns the raw list as a string
     *
     * @return void
     */
    public static function ignoreFrom($source)
    {
        self::$_ignoreSource = $source;
        self::$_ignore = null;
    }
    /**
     * The administrator's placeholder values, canonicalized, empty lines
     * dropped.
     *
     * @return array
     */
    private static function _ignored()
    {
        if (null === self::$_ignore) {
            $raw = self::$_ignoreSource
                ? (string)call_user_func(self::$_ignoreSource)
                : '';
            self::$_ignore = array_values(
                array_filter(
                    array_map(
                        [self::class, 'canonicalize'],
                        preg_split('/\R/', $raw) ?: []
                    ),
                    // Not 'strlen': array_filter() wants a bool, and
                    // PHPStan refuses the int that strlen() returns.
                    function ($v) {
                        return $v !== '';
                    }
                )
            );
        }
        return self::$_ignore;
    }
    /**
     * Canonicalize a hardware identifier so a value read by iPXE and the
     * value stored from dmidecode compare reliably.
     *
     * Trims surrounding whitespace and collapses internal runs of
     * whitespace to a single space. Case is intentionally left untouched:
     * the DB uses a case-insensitive collation and every comparison here
     * folds case itself, so the stored value stays faithful for display.
     *
     * @param string|null $value The raw identifier value.
     *
     * @return string
     */
    public static function canonicalize($value)
    {
        return trim(preg_replace('/\s+/', ' ', (string)($value ?? '')));
    }
    /**
     * The HTML-escaped form of a reported value (#4546).
     *
     * The inventory endpoint stored `A&B-9` as `A&amp;B-9` in earlier
     * versions. The flags are the ones of Initiator::e(), except that a value
     * with invalid UTF-8 has no such form: the substitute character would make
     * two different values equal.
     *
     * @param string $value the CANONICALIZED reported value
     *
     * @return string '' when the value has no such form
     */
    private static function _escapedForm($value)
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8', false);
    }
    /**
     * Whether a stored value is the one that a machine reports (#4546).
     *
     * Case is ignored. The stored value is plain, or HTML-escaped by an
     * earlier version. Only the reported value is escaped, and the stored one
     * is never decoded. So a machine that reports `A&amp;B` does not match a
     * stored `A&B`.
     *
     * Two hosts that hold one serial, one plain and one escaped, both match.
     * They are a tie for pick(), as two equal rows are.
     *
     * @param mixed $stored   the value from the inventory row
     * @param mixed $reported the value the machine reported
     *
     * @return bool
     */
    public static function same($stored, $reported)
    {
        $stored = self::canonicalize($stored);
        $reported = self::canonicalize($reported);
        if (strcasecmp($stored, $reported) === 0) {
            return true;
        }
        $escaped = self::_escapedForm($reported);
        return $escaped !== '' && strcasecmp($stored, $escaped) === 0;
    }
    /**
     * A filter that finds the inventory rows of the reported values, plain
     * or HTML-escaped by an earlier version (#4546). same() decides after it.
     *
     * @param array $filter field => canonical value, from usable()
     *
     * @return array field => value, or both forms where they differ
     */
    public static function storedForms(array $filter)
    {
        foreach ($filter as $field => $value) {
            $escaped = self::_escapedForm($value);
            if ($escaped !== '' && $escaped !== $value) {
                $filter[$field] = [$value, $escaped];
            }
        }
        return $filter;
    }
    /**
     * Whether one SMBIOS value is worth matching on.
     *
     * Empty, a known placeholder, or a single character repeated (with the
     * UUID's dashes and Dell's slashes removed first, so '00000000-0000-...'
     * and '/0000000/' both fall out) are all "the firmware did not say".
     * A known placeholder is one in PLACEHOLDERS or in the administrator's
     * list (ignoreFrom()). A UUID also matches a listed UUID in the other
     * byte order (_uuidByteSwap(), #2625).
     *
     * @param string $value the CANONICALIZED value
     *
     * @return bool
     */
    public static function isUsable($value)
    {
        $value = (string)$value;
        if ($value === '') {
            return false;
        }
        $forms = array_unique([$value, self::_uuidByteSwap($value)]);
        foreach (array_merge(self::PLACEHOLDERS, self::_ignored()) as $bad) {
            foreach ($forms as $form) {
                if (strcasecmp($form, $bad) === 0) {
                    return false;
                }
            }
        }
        $bare = str_replace(['-', '/', ' '], '', $value);
        if ($bare === '' || preg_match('/^(.)\1*$/i', $bare)) {
            return false;
        }
        return true;
    }
    /**
     * A UUID with its first three fields in the other byte order, or the
     * value unchanged when it is not a UUID (#2625).
     *
     * SMBIOS 2.6 stores the first three UUID fields little-endian. A reader
     * (dmidecode, iPXE) swaps them only when the firmware claims 2.6 or
     * later. So one factory UUID prints two ways: AMI's unprogrammed
     * 00020003-0004-0005-0006-000700080009 also arrives as
     * 03000200-0400-0500-0006-000700080009. isUsable() checks both forms,
     * so each UUID in PLACEHOLDERS or the administrator's list covers both.
     *
     * @param string $value the CANONICALIZED value
     *
     * @return string
     */
    private static function _uuidByteSwap($value)
    {
        $value = (string)$value;
        $m = [];
        if (!preg_match(
            '/^([0-9a-f]{8})-([0-9a-f]{4})-([0-9a-f]{4})(-[0-9a-f]{4}-[0-9a-f]{12})$/i',
            $value,
            $m
        )) {
            return $value;
        }
        $swap = function ($hex) {
            return implode('', array_reverse(str_split($hex, 2)));
        };
        return $swap($m[1]) . '-' . $swap($m[2]) . '-' . $swap($m[3]) . $m[4];
    }
    /**
     * A reported value, converted to what the identity code compares.
     *
     * Every field arrives as the value to compare, except `memserials`. A
     * client sends that one as the memory serials, so it becomes their
     * fingerprint. This is the one place that conversion is written (#2329).
     *
     * @param string       $field the SmbiosIdentity::FIELDS name
     * @param array|string $raw   the value as the client sent it
     *
     * @return array|string the fingerprint for `memserials`, else $raw
     */
    public static function reported($field, $raw)
    {
        return $field === self::MEMORY_FIELD ? self::memoryFingerprint($raw) : $raw;
    }
    /**
     * The fingerprint of a machine's memory-module serial numbers (#2329).
     *
     * Each serial is canonicalized, and the ones isUsable() rejects are
     * dropped. The rest are de-duplicated without regard to case and sorted,
     * so the order the slots are read in does not matter. The fingerprint is
     * the SHA-1 of the serials joined with newlines. A machine with no usable
     * serial has no fingerprint.
     *
     * The input contract, for iPXE, FOS and the agent alike: one serial per
     * entry (a string holds one serial per line), the SMBIOS type 17
     * structures in table order. Only the first MEMORY_INSTANCES entries
     * count, and they are counted BEFORE the unusable ones are dropped, so a
     * list of 12 slots gives the same fingerprint as the 8 iPXE reads. Extra
     * entries are ignored. A byte outside 0x20-0x7E becomes '.', as dmidecode
     * prints it, so the raw byte iPXE sends and the text FOS reads agree.
     *
     * @param array|string $serials raw serials, or one serial per line
     *
     * @return string 40 lowercase hex characters, or '' for none
     */
    public static function memoryFingerprint($serials)
    {
        if (!is_array($serials)) {
            $serials = preg_split('/\R/', (string)$serials) ?: [];
        }
        $keep = [];
        foreach (array_slice(array_values($serials), 0, self::MEMORY_INSTANCES) as $serial) {
            $serial = self::canonicalize(
                preg_replace('/[^\x20-\x7E]/', '.', (string)$serial)
            );
            if (self::isUsable($serial)) {
                $keep[strtoupper($serial)] = true;
            }
        }
        if (!$keep) {
            return '';
        }
        $keep = array_map('strval', array_keys($keep));
        usort($keep, 'strcmp');
        return sha1(implode("\n", $keep));
    }
    /**
     * Canonicalize the identifiers a machine reported and drop the ones
     * that cannot identify anything.
     *
     * @param array $ids field => raw value, keyed by FIELDS
     *
     * @return array field => canonical value, usable entries only
     */
    public static function usable(array $ids)
    {
        $filter = [];
        foreach (self::FIELDS as $field) {
            $value = self::canonicalize($ids[$field] ?? '');
            if (self::isUsable($value)) {
                $filter[$field] = $value;
            }
        }
        return $filter;
    }
    /**
     * The serial that shows a booting machine is not the stored host, or
     * null. The highest-ranked serial both sides know decides alone.
     *
     * Boot records the firmware onto whichever host the boot resolved to.
     * A USB Ethernet adapter moved between laptops (forum 18319) resolves
     * by its MAC to the host it was last on, so a DIFFERENT machine reports
     * there -- and its UUID used to replace that host's, because a changed
     * UUID was read as a motherboard swap. A system serial that both
     * sides know and that differs says the machine is not this host, so the
     * caller writes nothing. The board serial says it only when one side
     * has no usable system serial.
     *
     * Only the two serials decide, the system serial first. The UUID is
     * the value in question, and the asset tag is set by people. A
     * placeholder on either side is "the firmware did not say", never a
     * contradiction.
     *
     * @param array $stored   field => value from the host's inventory
     * @param array $reported field => value the booting machine sent
     *
     * @return string|null 'sysserial' or 'mbserial', or null
     */
    public static function contradicts(array $stored, array $reported)
    {
        $stored = self::usable($stored);
        $reported = self::usable($reported);
        // The system serial outranks the board serial: a board swap keeps
        // the service tag (vendors re-program it onto the new board) but
        // changes the board serial, and that is exactly the case the UUID
        // replace exists for. The board serial decides only when one side
        // has no usable system serial.
        foreach (self::SERIALS as $field) {
            if (isset($stored[$field], $reported[$field])) {
                return self::same($stored[$field], $reported[$field])
                    ? null
                    : $field;
            }
        }
        return null;
    }
    /**
     * Whether a machine that only its MAC ties to a host is that host (#4585).
     *
     * A shared adapter brings the UUID of another machine, and so does a new
     * mainboard. Only a serial that both sides know tells the two apart, by
     * the rules of contradicts(). Without one, only an equal UUID, or a row
     * that names no machine yet, lets the caller fill a gap. Case and byte
     * order (_uuidByteSwap()) are no difference.
     *
     * @param array $stored   field => value from the host's inventory
     * @param array $reported field => value the machine sent
     *
     * @return bool|null true: a serial agrees. false: it can be another
     *                   machine, so store nothing. null: only fill a gap
     */
    public static function sameMachine(array $stored, array $reported)
    {
        if (null !== self::contradicts($stored, $reported)) {
            return false;
        }
        $serials = array_intersect_key(self::usable($stored), array_flip(self::SERIALS));
        if (array_intersect_key($serials, self::usable($reported))) {
            return true;
        }
        $old = self::storable($stored)['sysuuid'] ?? '';
        $new = self::storable($reported)['sysuuid'] ?? '';
        if ($old === '') {
            // A serial names the machine of this row, and nothing agrees.
            return $serials ? false : null;
        }
        return strcasecmp($old, $new) === 0
            || strcasecmp(self::_uuidByteSwap($old), $new) === 0
            ? null
            : false;
    }
    /**
     * Whether register mode takes a machine that only its MAC ties to a host
     * for another machine (#4642).
     *
     * sameMachine() says false, and the machine reported a usable UUID. So
     * the two UUIDs differ, or a serial differs, or the row names a machine
     * by a serial that this one does not have. A machine with no usable UUID
     * gives no such proof: only a serial that differs speaks against it.
     *
     * Limit: sameMachine() takes a UUID in the other byte order for the same
     * one, but the resolver (same()) does not. So a machine whose boot loader
     * and FOS report two byte orders is not found by its UUID. No such machine
     * is known.
     *
     * @param array $stored   field => value from the host's inventory
     * @param array $reported field => value the machine sent
     *
     * @return bool
     */
    public static function otherUuidMachine(array $stored, array $reported)
    {
        return false === self::sameMachine($stored, $reported)
            && isset(self::storable($reported)['sysuuid']);
    }
    /**
     * Whether a stored host is provably another machine than the reporting
     * one, for the memory fingerprint (#2329): its system serial or its board
     * serial differs from the reported one, both usable.
     *
     * Stricter than contradicts(), where the system serial decides alone. A
     * board serial that differs while a shared system serial matches is still
     * another machine for this purpose: the fingerprint is the field that
     * would otherwise tell such hosts apart, so it must not do it for a host
     * the board serial already rules out.
     *
     * @param array $stored   field => value, as stored
     * @param array $reported field => value, as the machine reported
     *
     * @return bool
     */
    public static function movedModules(array $stored, array $reported)
    {
        $stored = self::usable($stored);
        $reported = self::usable($reported);
        foreach (self::SERIALS as $field) {
            if (isset($stored[$field], $reported[$field])
                && !self::same($stored[$field], $reported[$field])
            ) {
                return true;
            }
        }
        return false;
    }
    /**
     * Whether a row matches the reported UUID, system serial or board serial.
     *
     * Only such a row is a candidate. A row that matches only the asset tag
     * or the memory fingerprint cannot identify a host (pick() never lets
     * either win alone), so a caller that treats "rows found, no pick" as
     * ambiguous must not count it, or a stray tag or moved modules would
     * block a machine that its MAC identifies cleanly (#1902).
     *
     * @param array        $filter field => canonical value, from usable()
     * @param array|object $row    an inventory row
     *
     * @return bool
     */
    public static function primaryMatch(array $filter, $row)
    {
        $row = (array)$row;
        foreach (array_keys(self::PRIMARY) as $field) {
            if (isset($filter[$field])
                && self::same($row[$field] ?? '', $filter[$field])
            ) {
                return true;
            }
        }
        return false;
    }
    /**
     * A FOG_HOST_IDENTIFY_SMBIOS value as one of MODES, or `off`.
     *
     * @param mixed $setting the stored value
     *
     * @return string
     */
    public static function mode($setting)
    {
        $mode = strtolower(trim((string)$setting));
        return in_array($mode, self::MODES, true) ? $mode : 'off';
    }
    /**
     * Whether a FOG_HOST_IDENTIFY_SMBIOS value lets a unique firmware match
     * win over the MAC. `register` is `enforce` plus the shared-adapter
     * rule in registrationAction(), so both answer yes.
     *
     * @param string $mode the setting, lowercased
     *
     * @return bool
     */
    public static function enforces($mode)
    {
        return in_array($mode, ['enforce', 'register'], true);
    }
    /**
     * What registration does with a firmware match (#198).
     *
     * Registration used to know only the MAC, so a machine whose NIC was
     * replaced came back as a brand-new host and its old record -- image,
     * groups, snapins, AD join -- became a leftover. Now the firmware is
     * asked as well. This decides what its answer is worth, on its own so
     * the gating can be proven with integers and no database:
     *
     *   'none'   nothing to say: the mode is off, the firmware found no
     *            host, or it found the same host the MAC found.
     *   'log'    write the disagreement and let the MAC decide, as before.
     *            Every outcome in log mode, and an enforce-mode disagreement
     *            where the MAC DID find a host: a known MAC is never
     *            overruled at registration, because "already registered as
     *            Y" is at worst an inconvenience while re-pointing Y's MACs
     *            is not.
     *   'attach' enforce or register mode. The MAC found nothing, and the
     *            firmware found exactly one host. This machine IS that host
     *            with a new NIC. Its MACs are added to the host. The
     *            answer is "already registered", as for a known MAC.
     *
     * Register mode adds two outcomes for a MAC that the machine does not
     * own. Example: a USB adapter shared between laptops (forum 18319).
     * They apply only when the MAC found a host and the reported hardware
     * contradicts that host (MachineIdentity::hardwareClash()): a serial
     * differs, or no serial can be compared and the UUID shows another
     * machine (#4642).
     *
     *   'other'  the firmware found a different host. The machine is that
     *            host. The answer is "already registered" as that host.
     *            No MAC moves.
     *   'new'    the firmware found nothing. The machine is new. It
     *            registers as a new host. The new host does not get the
     *            MACs of the MAC host.
     *
     * @param string $mode         the FOG_HOST_IDENTIFY_SMBIOS value,
     *                             lowercased
     * @param int    $macID        host the MACs resolved to, 0 for none
     * @param int    $smbiosID     host the firmware resolved to, 0 for none
     * @param bool   $contradicted the reported hardware contradicts the
     *                             MAC host
     *
     * @return string 'none', 'log', 'attach', 'other' or 'new'
     */
    public static function registrationAction(
        $mode,
        $macID,
        $smbiosID,
        $contradicted = false
    ) {
        $macID = (int)$macID;
        $smbiosID = (int)$smbiosID;
        if ($mode === 'register' && $macID > 0 && $contradicted) {
            if ($smbiosID < 1) {
                return 'new';
            }
            if ($smbiosID !== $macID) {
                return 'other';
            }
        }
        if (!in_array($mode, self::MODES, true)
            || $smbiosID < 1
        ) {
            return 'none';
        }
        if ($macID > 0) {
            return $macID === $smbiosID ? 'none' : 'log';
        }
        return self::enforces($mode) ? 'attach' : 'log';
    }
    /**
     * The reported identifiers that are safe to store, field => value.
     *
     * These are the rules that boot applies before it writes (Aisle 019).
     * The values come from an unauthenticated request. The UUID must be a
     * UUID. Every other field must be printable ASCII that fits the column.
     *
     * @param array $ids field => raw value, keyed by FIELDS
     *
     * @return array field => canonical value
     */
    public static function storable(array $ids)
    {
        $keep = [];
        foreach (self::usable($ids) as $field => $value) {
            if ($field === 'sysuuid') {
                $ok = preg_match(
                    '/^[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-'
                    . '[0-9A-F]{12}$/i',
                    $value
                );
            } elseif ($field === self::MEMORY_FIELD) {
                // A fingerprint is a SHA-1 in lowercase hex (#2329).
                $ok = preg_match('/^[0-9a-f]{40}$/', $value);
            } else {
                $ok = preg_match('/^[\x20-\x7E]{1,250}$/', $value);
            }
            if ($ok) {
                $keep[$field] = $value;
            }
        }
        return $keep;
    }
    /**
     * A MAC address for a machine that has no NIC of its own, or null.
     *
     * For a whole task, FOS names itself to the server by the host's
     * stored MAC (the kernel's mac= argument). The server finds the host by
     * that MAC. A laptop that boots only through a shared USB adapter
     * (forum 18319) has no MAC that another host does not already own.
     * Register mode gives it this MAC. The MAC is locally administered
     * (02:...), so no vendor ships it. The MAC comes from the firmware, so
     * a machine that registers again gets the same value. The network
     * never sees it. FOS sets the booting NIC to the MAC that iPXE booted
     * with (setmacto).
     *
     * The asset tag is left out because people change it.
     *
     * @param array $ids field => raw value, keyed by FIELDS
     *
     * @return string|null
     */
    public static function syntheticMac(array $ids)
    {
        $usable = self::usable($ids);
        $parts = [];
        foreach (['sysuuid', 'sysserial', 'mbserial'] as $field) {
            if (isset($usable[$field])) {
                $parts[] = strtolower($usable[$field]);
            }
        }
        if (!$parts) {
            return null;
        }
        $hash = substr(md5(implode('|', $parts)), 0, 10);
        return '02:' . implode(':', str_split($hash, 2));
    }
    /**
     * Pick the one host the reported identifiers point at, or nothing.
     *
     * The rules, each of which exists because its absence has already
     * misidentified a machine:
     *
     *  - Every field is scored INDEPENDENTLY, one point per match, compared
     *    per field (same()): a vendor that writes the same
     *    string into the system and board serials scores once, not twice,
     *    and a system serial can never satisfy a board-serial match.
     *  - The winner must hold the top score ALONE. A tie is two machines
     *    the firmware cannot tell apart -- cloned VMs sharing a UUID, a batch
     *    of boards with one serial -- and the answer is "no opinion", so
     *    the caller falls back to the MAC. This guard is what the reverted
     *    UUID-only attempt lacked.
     *  - The asset tag cannot win on its own. It is set by people, so it is
     *    the tiebreaker between hosts that already share a firmware field,
     *    never an identity by itself.
     *  - The asset tag breaks a tie only when one stored host holds it. A
     *    tag that two hosts hold is a firmware default or a site-wide value.
     *    An example is a company name typed into every machine. Such a tag
     *    cannot tell machines apart, so it scores nothing (#2323).
     *  - The memory fingerprint is a tiebreaker only. It scores one point,
     *    but only for a host that already matches on the system UUID, the
     *    system serial or the board serial. A memory match alone selects no
     *    host, so the caller falls back to the MAC (#1902). Modules move
     *    between machines, and a machine with blank serials gives
     *    movedModules() nothing to see the move by. A set that two hosts
     *    share is a tie (#2329).
     *  - The memory fingerprint scores nothing for a host whose stored
     *    system serial or board serial differs from the reported one
     *    (movedModules()). Memory modules move between machines, so a
     *    fingerprint match on a host that is provably another machine must
     *    not bind the new machine to it. A placeholder or empty serial on
     *    either side is no contradiction. The four other fields score as
     *    before.
     *
     * @param array $filter field => canonical value, from usable()
     * @param array $rows   inventory rows: each an array with hostID and the
     *                      identity fields (objects are accepted too). The
     *                      callers search every field with OR, so the rows
     *                      hold every host that has the reported asset tag.
     *
     * @return int|null the host id, or null for none or ambiguous
     */
    public static function pick(array $filter, array $rows)
    {
        if (empty($filter) || empty($rows)) {
            return null;
        }
        if (isset($filter['caseasset'])) {
            $tagHosts = [];
            foreach ($rows as $row) {
                $row = (array)$row;
                if (self::same($row['caseasset'] ?? '', $filter['caseasset'])) {
                    $tagHosts[(int)($row['hostID'] ?? 0)] = true;
                }
            }
            if (count($tagHosts) > 1) {
                unset($filter['caseasset']);
            }
        }
        $best = 0;
        $bestHost = null;
        $holders = 0;
        foreach ($rows as $row) {
            $row = (array)$row;
            $matched = [];
            foreach ($filter as $field => $value) {
                if (self::same($row[$field] ?? '', $value)) {
                    $matched[$field] = true;
                }
            }
            $tagMatched = isset($matched['caseasset']);
            unset($matched['caseasset']);
            // Moved modules: the fingerprint says nothing about a host that
            // a serial proves is another machine.
            if (isset($matched[self::MEMORY_FIELD])
                && self::movedModules($row, $filter)
            ) {
                unset($matched[self::MEMORY_FIELD]);
            }
            // The fingerprint is a tiebreaker: it scores only beside a
            // primary firmware field (#1902).
            if (isset($matched[self::MEMORY_FIELD])
                && !array_intersect_key($matched, self::PRIMARY)
            ) {
                unset($matched[self::MEMORY_FIELD]);
            }
            // A firmware field has to match before the asset tag counts.
            if (empty($matched)) {
                continue;
            }
            $score = count($matched) + ($tagMatched ? 1 : 0);
            if ($score > $best) {
                $best = $score;
                $bestHost = (int)($row['hostID'] ?? 0);
                $holders = 1;
            } elseif ($score === $best) {
                $holders++;
            }
        }
        if ($best < 1 || $holders !== 1 || $bestHost < 1) {
            return null;
        }
        return $bestHost;
    }
}
