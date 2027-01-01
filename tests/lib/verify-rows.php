<?php
/**
 * The one builder of the rows DeployPolicy::nodeStates() reads (#2429).
 *
 * nodeStates() asks one query and reads each row as
 * ['imggen' => ..., 'nid' => ..., 'state' => ..., 'gen' => ...]. A test that
 * stands in for the database answers that query. Every such test builds its
 * rows here, so a change to the row shape is made in one place, and a test
 * that built its own copy cannot keep passing against a shape the policy no
 * longer reads.
 *
 * Plain global functions and classes with no namespace, so a test in any
 * namespace calls them as \verifyRowsForBinds() or extends \VerifyRowsDb.
 * \VerifiedSetDb is the stand-in most tests want: a set of verified nodes.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

if (!function_exists('verifyRowsForBinds')) {
    /**
     * The rows of the verification query for the node ids it was bound to.
     *
     * A node with no entry in $copies has no row. When no bound node has a
     * row, the answer is the one row the LEFT JOIN gives: the image's
     * generation with null node columns.
     *
     * @param array $binds    The bound values; :n0, :n1 ... are node ids.
     * @param array $copies   nodeID => [ivState, ivGeneration].
     * @param int   $imageGen The image's current generation.
     *
     * @return array
     */
    function verifyRowsForBinds(array $binds, array $copies, $imageGen = 3)
    {
        $out = [];
        foreach ($binds as $name => $id) {
            if (0 !== strpos((string)$name, ':n') || !isset($copies[(int)$id])) {
                continue;
            }
            $out[] = [
                'imggen' => (string)$imageGen,
                'nid' => (string)$id,
                'state' => $copies[(int)$id][0],
                'gen' => (string)$copies[(int)$id][1],
                // ivReadAt: an optional third element, null when not given.
                'readat' => $copies[(int)$id][2] ?? null
            ];
        }
        return $out ?: [
            [
                'imggen' => (string)$imageGen,
                'nid' => null,
                'state' => null,
                'gen' => null,
                'readat' => null
            ]
        ];
    }
}

if (!function_exists('verifiedCopies')) {
    /**
     * Copies that are verified, from a map of node id to the generation each
     * was verified at.
     *
     * @param array $idToGeneration nodeID => ivGeneration.
     *
     * @return array nodeID => ['verified', ivGeneration]
     */
    function verifiedCopies(array $idToGeneration)
    {
        $out = [];
        foreach ($idToGeneration as $id => $generation) {
            $out[(int)$id] = ['verified', $generation];
        }
        return $out;
    }
}

if (!class_exists('VerifyRowsDb', false)) {
    /**
     * The one stand-in for the database that answers DeployPolicy::nodeStates().
     *
     * It plays the PDODB chain query()->fetch()->get(). A direct subclass says
     * which copies exist (knownCopies()) and redeclares `$queries`, so it
     * keeps its own data, and the call shape lives in one place. Subclasses of
     * \VerifiedSetDb share its statics; each test runs in its own process.
     */
    abstract class VerifyRowsDb
    {
        /** @var array the node ids of each query; redeclare in a subclass */
        public static $queries = [];
        /** @var array the rows of the last query */
        private $_rows = [];
        /**
         * The copies to answer with.
         *
         * @return array nodeID => [ivState, ivGeneration]
         */
        abstract protected static function knownCopies();
        /**
         * Answers DeployPolicy::nodeStates()'s query.
         *
         * @param string $sql   The statement.
         * @param array  $flags Unused.
         * @param array  $binds The bound values; :n0, :n1 ... are node ids.
         *
         * @return static
         */
        public function query($sql, $flags = [], $binds = [])
        {
            $ids = [];
            foreach ($binds as $name => $value) {
                if (0 === strpos((string)$name, ':n')) {
                    $ids[] = (int)$value;
                }
            }
            // The master count of a refusal (#4582) answers no row: one master.
            // Every other query keeps its answer.
            if (false !== strpos((string)$sql, '`ngmIsMasterNode` = ')) {
                $this->_rows = [];
                return $this;
            }
            static::$queries[] = $ids;
            $this->_rows = verifyRowsForBinds($binds, static::knownCopies());
            return $this;
        }
        /**
         * The PDODB chain's fetch(); the rows are already shaped.
         *
         * @param mixed $mode Unused.
         * @param mixed $type Unused.
         *
         * @return static
         */
        public function fetch($mode = null, $type = null)
        {
            return $this;
        }
        /**
         * The rows of the last query.
         *
         * @return array
         */
        public function get()
        {
            return $this->_rows;
        }
    }
}

if (!class_exists('VerifiedSetDb', false)) {
    /**
     * Answers with a verified copy, at the image's generation 3, on each node
     * in `$verified`, and no row for any other node.
     */
    class VerifiedSetDb extends VerifyRowsDb
    {
        /** @var array the node ids with a verified copy */
        public static $verified = [];
        /** @var array the node ids of each verification query, in order */
        public static $queries = [];
        /**
         * Copies from `$verified`.
         *
         * @return array
         */
        protected static function knownCopies()
        {
            return verifiedCopies(array_fill_keys(self::$verified, 3));
        }
    }
}
