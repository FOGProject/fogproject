<?php
/**
 * The parameters of the fog.deploymodel menu row (#3584), as the schema step
 * writes them. The step runs against a database that holds nothing and only
 * records the INSERT, so a test renders the real parameters and not a copy.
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
 * Runs the step and answers the pxeParams of its menu row.
 *
 * @return string|null null when the step writes no such row
 */
function deployModelParams()
{
    $db = new class () {
        public $error = false;
        public $params = null;

        public function query($sql, $flags = [], $binds = [])
        {
            if (isset($binds[':params'])) {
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
    $step = $loader->load(
        dirname(__DIR__, 2)
        . '/packages/web/commons/schema-named/gh3584-hardware-model-images.php'
    );
    $statements = $step['run']();
    $statements[0]();

    return $db->params;
}
