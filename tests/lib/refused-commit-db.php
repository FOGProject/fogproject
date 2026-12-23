<?php
/**
 * A PDODB whose COMMIT the server refuses, for the tests of code that writes
 * its own START TRANSACTION and COMMIT.
 *
 * The connection is killed just before the COMMIT is sent, so the refusal
 * and the rollback are the server's own.
 */

class RefusedCommitDb extends \FOG\Db\PDODB
{
    /** @var \PDO|null the connection that does the kill; null refuses nothing */
    public static $killer = null;

    public function query($sql, $data = [], $paramvals = [])
    {
        if ('COMMIT' === $sql && null !== self::$killer) {
            $id = (int)parent::query('SELECT CONNECTION_ID() AS `id`')->fetch()->get('id');
            self::$killer->exec('KILL ' . $id);
            self::$killer = null;
            // PHP warns about the packet it could not send.
            return @parent::query($sql, $data, $paramvals);
        }
        return @parent::query($sql, $data, $paramvals);
    }
}
