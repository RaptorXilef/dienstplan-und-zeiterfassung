<?php

declare(strict_types=1);

namespace App\Tests\Support\Doctrine;

final class SqlQueryCounter
{
    private static bool $active = false;
    private static int $count = 0;

    /** @var list<string> */
    private static array $queries = [];

    public function start(): void
    {
        self::$active = true;
        self::$count = 0;
        self::$queries = [];
    }

    public function stop(): void
    {
        self::$active = false;
    }

    public static function isActive(): bool
    {
        return self::$active;
    }

    public static function record(string $sql): void
    {
        if (!self::$active) {
            return;
        }

        ++self::$count;
        self::$queries[] = $sql;
    }

    public function getCount(): int
    {
        return self::$count;
    }

    /**
     * @return list<string>
     */
    public function getQueries(): array
    {
        return self::$queries;
    }
}
