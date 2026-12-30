<?php
/**
 * The printer class
 *
 * PHP version 7.4+
 *
 * @category Printer
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Managers\PrinterAssociationManager;
use FOG\Router\Route;

/**
 * The printer class
 *
 * @category Printer
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Printer extends FOGController
{
    /**
     * The printer types buildPrinterTypeSelector() offers. A row of another
     * type does not load; the compare ignores case.
     */
    const TYPES = ['Local', 'iPrint', 'Network', 'Cups'];

    /**
     * The entry of TYPES that a stored or typed value means, or null. The
     * column can hold a space at the end, or another case.
     *
     * @param string $value The value.
     *
     * @return string|null
     */
    public static function knownType(string $value): ?string
    {
        foreach (self::TYPES as $type) {
            if (strcasecmp($type, trim($value)) === 0) {
                return $type;
            }
        }
        return null;
    }

    /**
     * The entry of TYPES that a submitted value means.
     *
     * @param string $value The value.
     *
     * @throws \InvalidArgumentException 400 when the type is empty or unknown
     *
     * @return string
     */
    public static function normalizeType(string $value): string
    {
        $type = self::knownType($value);
        if (null === $type) {
            throw new \InvalidArgumentException(_('Please select a valid printer type.'), 400);
        }
        return $type;
    }

    /**
     * The name of each type, as the printer page shows it.
     *
     * @return array type => name
     */
    public static function typeNames(): array
    {
        return [
            'Local' => _('TCP/IP Port Printer'),
            'iPrint' => _('iPrint Printer'),
            'Network' => _('Network Printer'),
            'Cups' => _('CUPS Printer'),
        ];
    }

    /**
     * The port to store: the default RAW port (9100) for a type that needs a
     * port and has none.
     *
     * @param string $type The entry of TYPES.
     * @param string $port The submitted port.
     *
     * @return string
     */
    public static function defaultPort(string $type, string $port): string
    {
        return $port === '' && in_array($type, ['Local', 'iPrint'], true) ? '9100' : $port;
    }
    /**
     * The printer table
     *
     * @var string
     */
    protected $databaseTable = 'printers';
    /**
     * The Printer fields and common names
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'pID',
        'name' => 'pAlias',
        'description' => 'pDesc',
        'port' => 'pPort',
        'file' => 'pDefFile',
        'model' => 'pModel',
        'config' => 'pConfig',
        'configFile' => 'pConfigFile',
        'ip' => 'pIP',
        'uri' => 'pURI'
    ];
    /**
     * The required fields
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'name'
    ];
    /**
     * The additional fields
     *
     * @var array
     */
    protected $additionalFields = [
        'hosts'
    ];
    /**
     * Stores/updates the printer
     *
     * @return bool|object false when the row itself could not be written
     */
    public function save()
    {
        // Propagate a failed write rather than reporting success; the
        // association work below has no row to attach to either. See
        // tests/save-propagates-failure.test.php.
        if (!parent::save()) {
            return false;
        }
        return $this
            ->assocSetter('Printer', 'host')
            ->load();
    }
    /**
     * Adds the host to the printer.
     *
     * @param array $addArray the hosts to add.
     *
     * @return object
     */
    public function addHost($addArray)
    {
        return $this->addRemItem(
            'hosts',
            (array)$addArray,
            'merge'
        );
    }
    /**
     * Removes hosts from the printer.
     *
     * @param array $removeArray the hosts to remove.
     *
     * @return object
     */
    public function removeHost($removeArray)
    {
        return $this->addRemItem(
            'hosts',
            (array)$removeArray,
            'diff'
        );
    }
    /**
     * Loads the hosts assigned
     *
     * @return void
     */
    protected function loadHosts()
    {
        $this->_loadHostIds(
            'printerassociation',
            ['printerID' => $this->get('id')],
            'hostID'
        );
    }
    /**
     * Update the default printer for the host.
     *
     * @param int  $hostid the host id to update for.
     * @param bool $onoff  if the printer is on or off.
     *
     * @return object
     */
    public function updateDefault($hostid, $onoff)
    {
        $find = ['printerID' => $this->get('id')];
        $AllHostsPrinter = Route::getIds(
            'printerassociation',
            $find
        );
        (new PrinterAssociationManager())
            ->update(
                [
                    'id' => $AllHostsPrinter,
                    'isDefault' => 0
                ]
            );
        (new PrinterAssociationManager())
            ->update(
                [
                    'hostID' => $onoff,
                    'printerID' => $this->get('id')
                ],
                '',
                ['isDefault' => 1]
            );
        return $this;
    }
    /**
     * Whether the type is one of TYPES.
     *
     * @return bool
     */
    public function hasKnownType()
    {
        return null !== self::knownType((string)$this->get('config'));
    }
    /**
     * Returns if the printer is valid
     *
     * @return bool
     */
    public function isValid()
    {
        if (!$this->hasKnownType()) {
            return false;
        }
        return parent::isValid();
    }
    /**
     * The device URI this printer is reached at (design 0010 section 2).
     *
     * Both print subsystems already describe a printer this way: CUPS takes
     * a device URI directly, and a Windows Standard TCP/IP port is the same
     * information written differently. One URI therefore serves both
     * platforms, where `pConfig` could serve only one -- it named a code
     * path, and three of its four values throw on whichever platform the
     * machine happens to be running.
     *
     * DERIVED ON READ when nothing was explicitly set, rather than
     * backfilled once on upgrade. `pPort` is a longtext that has held
     * whatever an admin typed for a decade, so a derivation WILL be wrong
     * for some rows -- and a wrong answer written into a column has to be
     * found and corrected by hand on every install, where a wrong answer
     * computed here is fixed for everybody by fixing this method. An admin
     * who sets `pURI` overrides it and is never second-guessed.
     *
     * Empty when nothing can be derived, which is an honest answer: a Local
     * printer with no address recorded has no URI, and inventing one would
     * send the agent at a machine nobody named.
     *
     * @return string
     */
    public function uri()
    {
        $explicit = trim((string)$this->get('uri'));
        if ('' !== $explicit) {
            return $explicit;
        }
        $ip = trim((string)$this->get('ip'));
        $port = trim((string)$this->get('port'));
        switch (strtolower(trim((string)$this->get('config')))) {
            case 'local':
                // A TCP/IP port printer. 9100 is the RAW default and what every
                // port monitor uses when no port number was recorded.
                return '' === $ip ? '' : 'socket://' . $ip . ':9100';
            case 'network':
                // pPort holds a UNC path: \\server\share.
                $unc = str_replace('\\', '/', $port);
                $unc = ltrim($unc, '/');
                return '' === $unc ? '' : 'smb://' . $unc;
            case 'cups':
                // The CUPS branch pointed lpadmin at lpd://<ip>/<queue>, with
                // the printer's own alias as the queue name.
                $name = trim((string)$this->get('name'));
                return '' === $ip ? '' : 'lpd://' . $ip . '/' . $name;
            case 'iprint':
                // Novell/Micro Focus iPrint, driven by iprntcmd.exe and Windows
                // only. Given a scheme of its own rather than forced into one of
                // the others, so a provider that cannot handle it can say so
                // (design 0010 section 2).
                return '' === $port ? '' : 'iprint://' . $port;
            default:
                return '';
        }
    }
    /**
     * The driver to print with, or empty for driverless.
     *
     * Empty is a VALUE here, not a missing field: modern CUPS and Windows
     * both support IPP Everywhere, where the printer describes its own
     * capabilities and no driver file is involved. FOG's model assumed a
     * driver always exists, which is why this needs saying out loud.
     *
     * @return string
     */
    public function driver()
    {
        $model = trim((string)$this->get('model'));
        if ('' !== $model) {
            return $model;
        }
        return trim((string)$this->get('file'));
    }
    /**
     * Builds the printer type selector
     *
     * @return string
     */
    public static function buildPrinterTypeSelector()
    {
        $printerTypes = self::typeNames();
        ob_start();
        foreach ((array)$printerTypes as $short => &$long) {
            printf(
                '<option value="%s"%s>%s</option>',
                \Initiator::e($short),
                (
                    filter_input(INPUT_POST, 'printertype') === $short ?
                    ' selected' :
                    ''
                ),
                \Initiator::e($long)
            );
            unset($short, $long);
        }
        $optionPrinter = '<select class="form-control" name="printertype" '
            . 'id="printertype">'
            . '<option value="">- '
            . _('Please select an option')
            . ' -</option>'
            . ob_get_clean()
            . '</select>';
        self::$HookManager->processEvent(
            'PRINTER_TYPE_SELECTOR',
            ['optionPrinter' => &$optionPrinter]
        );
        return $optionPrinter;
    }
    /**
     * Locks an existing printer for a polymorphic bundle assignment.
     *
     * The assignment writer holds this lock through its write because
     * bundleItems cannot declare a foreign key to printers.
     *
     * @param int $id the managed printer ID
     *
     * @return void
     */
    public static function lockForBundleAssignment($id)
    {
        $row = self::$DB->query(
            'SELECT `pID` FROM `printers` WHERE `pID` = :id FOR UPDATE',
            [],
            [':id' => (int)$id]
        )->fetch()->get();
        if (empty($row['pID'])) {
            throw new \RuntimeException(_('The printer no longer exists.'), 409);
        }
    }

    /**
     * Destroy this particular object.
     *
     * @param string $key the key to destroy for match
     *
     * @return bool|object
     */
    public function destroy($key = 'id')
    {
        // The shared path deletes and audits the exact same locked rows.
        // A second DELETE here could remove a concurrently restored printer.
        $key = $key ?: 'id';
        if (!$this->key($key) || !isset($this->databaseFields[$key])) {
            return false;
        }
        $value = $this->get($key);
        if (null === $value || '' === $value) {
            return false;
        }
        // A failed delete writes its own "has failed to destroy" History row
        // in Route::deletemass(), which ends the request on failure.
        return Route::deletemass('printer', [$key => [$value]]) ? $this : false;
    }

    /**
     * The History sentence for a failed destroy of this printer.
     *
     * Route::deletemass() deletes printers without calling destroy(), so it
     * writes the row itself. This reaches FOGController::_historyText(), the
     * builder destroy() uses, so the two sentences cannot differ.
     *
     * @param string $error the failure message
     *
     * @return string
     */
    public function failedDestroyText($error)
    {
        return $this->_historyText('has failed to destroy', $error);
    }
}
