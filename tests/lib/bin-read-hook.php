<?php
/**
 * What another request does between two reads of one check (#3735).
 *
 * FOG asks the live images, then Recently Deleted, then the live images
 * again. A test runs a function just before one of the reads of Recently
 * Deleted, on the real query: a restore that ends there, or a read that
 * fails. binImage() puts an image in Recently Deleted.
 */

/**
 * A statement that runs a function once, before a read of Recently Deleted.
 */
class BinReadStatement extends \PDOStatement
{
    /** @var callable|null what to run; null again when it ran */
    private static $before;
    /** @var int the reads to let pass first */
    private static $skip = 0;
    /** @var string a part of the text of the statement to wait for */
    private static $match = '';

    /**
     * Uses this class for every statement of a connection from now on.
     *
     * @param \PDO     $pdo    the connection of the framework
     * @param int      $skip   the reads of Recently Deleted to let pass first
     * @param callable $before what to run before the next one
     * @param string   $match  another statement to wait for, as a part of its
     *                         text. The default is the list of the entries,
     *                         not the copy of one entry
     *
     * @return void
     */
    public static function arm(
        \PDO $pdo,
        int $skip,
        callable $before,
        string $match = 'FROM `deletedObjects` WHERE `doType`'
    ): void {
        $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [self::class]);
        self::$match = $match;
        self::$skip = $skip;
        self::$before = $before;
    }

    /**
     * Takes the function away.
     *
     * @return bool whether it ran
     */
    public static function disarm(): bool
    {
        $ran = null === self::$before;
        self::$before = null;
        return $ran;
    }

    /**
     * Runs the armed function before the read that it waits for.
     *
     * @param array|null $params the values to bind
     *
     * @return bool
     */
    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        if (self::$before && false !== strpos($this->queryString, self::$match) && self::$skip-- < 1) {
            $run = self::$before;
            self::$before = null;
            $run();
        }
        return parent::execute($params);
    }
}

/**
 * Puts an image in Recently Deleted.
 *
 * @param \PDO   $pdo  the connection
 * @param int    $id   the image ID
 * @param string $name the image name
 * @param string $path the image path
 * @param int    $group its storage group
 *
 * @return void
 */
function binImage(\PDO $pdo, int $id, string $name, string $path, int $group = 1): void
{
    $pdo->prepare(
        'INSERT INTO `deletedObjects` (`doType`, `doObjectID`, `doName`, `doDeletedAt`, `doSnapshot`)'
        . " VALUES ('image', ?, ?, '2000-01-01 00:00:00', ?)"
    )->execute([
        $id,
        $name,
        json_encode([
            'root' => ['row' => ['imagePath' => $path]],
            'tables' => ['imageGroupAssoc' => [['igaStorageGroupID' => $group]]]
        ])
    ]);
}
