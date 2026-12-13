<?php
namespace Kanboard\Plugin\Quorum\Test;

use PDOStatement;

/**
 * A statement class that runs a callback once, just before the first statement whose SQL starts with a prefix
 * executes. Tests use it to land a second request's write between Quorum's check and its own write.
 */
final class RaceStatement extends PDOStatement
{
    /** @var null|array{0:string,1:callable} */
    public static ?array $next = null;

    protected function __construct() {}

    public function execute(?array $params = null): bool
    {
        if (self::$next !== null && stripos(ltrim($this->queryString), self::$next[0]) === 0) {
            [, $other] = self::$next;
            self::$next = null;
            $other();
        }
        return parent::execute($params);
    }
}
