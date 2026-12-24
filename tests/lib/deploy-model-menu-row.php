<?php
/**
 * The parameters of the fog.deploymodel menu row (#3584), as the schema steps
 * write them. The steps run against a database that holds nothing and only
 * records the row, so a test renders the real parameters and not a copy.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

/**
 * Runs the steps and answers the pxeParams of their menu row.
 *
 * @return string|null null when the steps write no such row
 */
function deployModelParams()
{
    $db = new class () {
        public $error = false;
        public $params = null;

        public function query($sql, $flags = [], $binds = [])
        {
            // The later step changes the row only while it holds the stock
            // text, so a stock text that differs from the first step's is
            // seen here: the row stays as it was.
            if (isset($binds[':params'])
                && (!isset($binds[':stock']) || $binds[':stock'] === $this->params)
            ) {
                $this->params = $binds[':params'];
            }
            return $this;
        }

        public function fetch($type = null, $fetch = null)
        {
            return $this;
        }

        public function get($key = null)
        {
            return 'c' === $key ? 0 : [];
        }

        public function insertId()
        {
            return 1;
        }
    };
    // The step reads self::$DB, as inside Schema.
    $loader = new class () {
        public static $DB;

        public function load($file)
        {
            return require $file;
        }
    };
    $loader::$DB = $db;
    $steps = dirname(__DIR__, 2) . '/packages/web/commons/schema-named/';
    $statements = $loader->load($steps . 'gh3584-hardware-model-images.php')['run']();
    $statements[0]();
    // The step that adds the serial number and the asset tag.
    $statements = $loader->load($steps . 'gh3584-rule-any-manufacturer.php')['run']();
    $statements[1]();

    return $db->params;
}
