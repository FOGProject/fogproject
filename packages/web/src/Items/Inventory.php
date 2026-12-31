<?php
/**
 * The inventory class.
 *
 * PHP version 7.4+
 *
 * @category Inventory
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Db\DatabaseManager;
use FOG\Router\V2PeerExport;
use FOG\Router\V2Name;

/**
 * The inventory class.
 *
 * @category Inventory
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Inventory extends FOGController
{
    /**
     * The inventory table.
     *
     * @var string
     */
    protected $databaseTable = 'inventory';
    /**
     * The inventory field and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'iID',
        'hostID' => 'iHostID',
        'primaryUser' => 'iPrimaryUser',
        'other1' => 'iOtherTag',
        'other2' => 'iOtherTag1',
        'createdTime' => 'iCreateDate',
        'deleteDate' => 'iDeleteDate',
        'sysman' => 'iSysman',
        'sysproduct' => 'iSysproduct',
        'sysversion' => 'iSysversion',
        'sysserial' => 'iSysserial',
        'sysuuid' => 'iSystemUUID',
        'systype' => 'iSystype',
        'biosversion' => 'iBiosversion',
        'biosvendor' => 'iBiosvendor',
        'biosdate' => 'iBiosdate',
        'mbman' => 'iMbman',
        'mbproductname' => 'iMbproductname',
        'mbversion' => 'iMbversion',
        'mbserial' => 'iMbserial',
        'mbasset' => 'iMbasset',
        'cpuman' => 'iCpuman',
        'cpuversion' => 'iCpuversion',
        'cpucurrent' => 'iCpucurrent',
        'cpumax' => 'iCpumax',
        'mem' => 'iMem',
        'hdmodel' => 'iHdmodel',
        'hdserial' => 'iHdserial',
        'hdfirmware' => 'iHdfirmware',
        'caseman' => 'iCaseman',
        'casever' => 'iCasever',
        'caseserial' => 'iCaseserial',
        'caseasset' => 'iCaseasset',
        'memserials' => 'iMemSerials',
        'gpuvendors' => 'iGpuvendors',
        'gpuproducts' => 'iGpuproducts'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'hostID'
    ];
    /**
     * Ends in "id" but is not one: iSystemUUID is varchar(255) holding the
     * SMBIOS UUID. Without this, save() read the name as a foreign key and
     * rewrote every UUID it stored to 0.
     *
     * @var array
     */
    protected $databaseFieldsNotInt = [
        'sysuuid'
    ];
    /**
     * Additional fields
     *
     * @var array
     */
    protected $additionalFields = [
        'host'
    ];
    protected $sqlQueryStr = "SELECT `%s`
        FROM `%s`
        LEFT OUTER JOIN `hosts`
        ON `inventory`.`iHostID` = `hosts`.`hostID`
        %s
        %s
        %s";
    protected $sqlFilterStr = "SELECT COUNT(`%s`)
        FROM `%s`
        LEFT OUTER JOIN `hosts`
        ON `inventory`.`iHostID` = `hosts`.`hostID`
        %s";
    protected $sqlTotalStr = "SELECT COUNT(`%s`)
        FROM `%s`
        LEFT OUTER JOIN `hosts`
        ON `inventory`.`iHostID` = `hosts`.`hostID`";
    /**
     * Records when the hardware of a host was reported (#3089).
     *
     * Call it only where a computer reports its hardware. A tag, a primary
     * user and the firmware identity of a boot or a registration are no
     * hardware report. The column is not in $databaseFields, so no form, API
     * body or import can set it. A database whose schema update still waits
     * has no column, and then this writes nothing. An empty column list means
     * that the read failed, so this writes nothing and answers false.
     *
     * @param int  $hostID   the host
     * @param bool $reported false to clear the time, when the hardware it
     *                       belongs to is gone
     * @param array $hardware normalized hardware values supplied by this report
     *
     * @return bool false when the write failed
     */
    public static function recordCollected($hostID, $reported = true, array $hardware = [])
    {
        $columns = DatabaseManager::tableColumns('inventory');
        if (!$columns) {
            return false;
        }
        if (!in_array('iobservedat', $columns, true)) {
            return true;
        }
        $set = [];
        $params = [':collected' => $reported ? self::storageNow() : null, ':host' => (int)$hostID];
        if (in_array('iobserverserverid', $columns, true) && in_array('iobservation', $columns, true)) {
            $local = "COALESCE((SELECT peiServerID FROM peerExportIdentity WHERE peiSlot=1), '')";
            $snapshot = [];
            $fields = V2PeerExport::hardwareFields();
            foreach ($hardware as $field => $value) {
                $field = V2Name::field($field);
                if (!isset($fields[$field])) {
                    continue;
                }
                $snapshot[$field] = (string)$value;
                $column = $fields[$field];
                $parameter = ':observed_' . count($snapshot);
                // A report with the same agent hash can follow a received
                // observation. Restore its own fields if they still have
                // the received value. A manual edit remains local.
                $set[] = "`$column` = IF(iObserverServerID <> $local AND iObservation IS NOT NULL"
                    . " AND BINARY JSON_UNQUOTE(JSON_EXTRACT(iObservation, '$.\"$field\"')) = BINARY `$column`, $parameter, `$column`)";
                $params[$parameter] = $snapshot[$field];
            }
            $set[] = $reported ? "iObserverServerID = $local" : "iObserverServerID = ''";
            $set[] = 'iObservation = :snapshot';
            $params[':snapshot'] = $reported && $snapshot
                ? json_encode($snapshot + ['_collected' => $params[':collected']], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) : null;
        }
        $set[] = 'iObservedAt = :collected';
        $result = self::$DB->query(
            'UPDATE `inventory` SET ' . implode(', ', $set) . ' WHERE `iHostID` = :host',
            [],
            $params
        );
        return false === $result->error;
    }
    /**
     * Return the associated host object.
     *
     * @return object
     */
    public function getHost()
    {
        if (!array_key_exists('host', $this->data)) {
            $this->set('host', new Host($this->get('hostID')));
        }
        return $this->get('host');
    }
    /**
     * Whether a computer reported the values, and no person edited them.
     *
     * @var bool
     */
    private $_reported = false;
    /**
     * Marks the next saves of this object as a report from a computer.
     *
     * Only the inventory post and the agent call it. An edit on the page or
     * through the API must not: it always gets its audit row.
     *
     * @return self
     */
    public function reported(): self
    {
        $this->_reported = true;

        return $this;
    }
    /**
     * An earlier version stored the HTML-escaped form of a value (#4546). The
     * plain value that a computer reports in its place is the same value.
     *
     * @param string $old the stored text
     * @param string $new the text that the save wrote
     *
     * @return bool
     */
    protected function onlyFormChanged(string $old, string $new): bool
    {
        return $this->_reported && $old !== $new && $old === \Initiator::e($new);
    }
    /**
     * Cleanly represent the memory.
     *
     * @return string
     */
    public function getMem($val = '')
    {
        if (!$val) {
            $val = $this->get('mem');
        }
        return self::formatByteSize(self::memBytes($val));
    }
    /**
     * Cleanly represent the memory.
     *
     * Float only for the empty case, which predates the formatter and is
     * left alone deliberately: 0.00 echoes as "0" and '0.00' would echo as
     * "0.00", so narrowing it here would change what the Inventory tab
     * prints for a host that reported no memory.
     *
     * @return string|float
     */
    public static function getMemory($val)
    {
        if (!$val) {
            return 0.00;
        }
        return self::formatByteSize(self::memBytes($val));
    }
    /**
     * Total physical memory in bytes, from either the legacy client's
     * format or the fog-agent client's.
     *
     * The legacy base64 client posts a multi-token string (e.g. the tail of
     * a dmidecode/wmic line) with the size in KB at index 1 -- that shape is
     * what the original single-token parse below always assumed. The
     * fog-agent client (internal/inventory.Inventory.Mem, design 0006)
     * reports a bare decimal string in MB instead, so a single-token value
     * with no whitespace to split on used to fall through to 0 here every
     * time. Token count is what tells the two apart.
     *
     * @param string $val the raw `mem` field, either format
     *
     * @return int
     */
    private static function memBytes($val)
    {
        $memar = preg_split('/\s+/', trim((string)$val));
        if (count($memar) > 1) {
            $kb = isset($memar[1]) ? (int)$memar[1] : 0;
            return $kb * 1024;
        }
        $mb = (int)$memar[0];
        return $mb * 1024 * 1024;
    }
    /**
     * The graphics cards of a host, one entry per card.
     *
     * The names of the cards are joined with a comma and no space. A comma
     * with a space after it is part of a name: "Red Hat, Inc." is one vendor
     * (#3539). The FOG Agent stores whole names.
     *
     * FOS cut a vendor at its first comma and put the rest in front of the
     * product: vendor "Red Hat", product " Inc.,Virtio 1.0 GPU". Those rows
     * stay until the next inventory, so the rest is moved back here.
     *
     * @param mixed $vendors  The raw `gpuvendors` field.
     * @param mixed $products The raw `gpuproducts` field.
     *
     * @return array A list of [vendor, product]. At least one entry, and an
     *               empty string where one of the two fields has fewer names.
     */
    public static function getGpus($vendors, $products)
    {
        $vendors = preg_split('/,(?! )/', (string)$vendors);
        $cut = [];
        // A vendor with a comma is not from the FOS that cut them.
        if (false === strpos(implode('', $vendors), ',')) {
            $products = preg_replace_callback(
                '/(^|,)( (?:Inc|Ltd|LLC|Corp|Co)\b[^,]*),(?! )/',
                static function ($match) use (&$cut) {
                    $cut[] = $match[2];
                    // Marks the product that follows as the one of this vendor.
                    return $match[1] . "\0";
                },
                (string)$products
            );
        }
        $products = preg_split('/,(?! )/', (string)$products);
        foreach ($products as $i => $product) {
            if (0 === strpos($product, "\0")) {
                $products[$i] = substr($product, 1);
                $vendors[$i] = ($vendors[$i] ?? '') . ',' . array_shift($cut);
            }
        }
        $count = max(count($vendors), count($products));
        return array_map(
            null,
            array_pad($vendors, $count, ''),
            array_pad($products, $count, '')
        );
    }
}
