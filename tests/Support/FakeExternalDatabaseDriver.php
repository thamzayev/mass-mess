<?php

namespace Tests\Support;

use App\Models\DatabaseConnection;
use App\Services\ExternalDatabase\ExternalDatabaseDriver;
use App\Services\ExternalDatabase\ExternalDatabaseException;
use App\Services\ExternalDatabase\QueryResult;

/**
 * Stands in for Oracle in tests: returns the rows set with willReturn().
 */
class FakeExternalDatabaseDriver implements ExternalDatabaseDriver
{
    /** @var list<array<string, mixed>> */
    public static array $rows = [];

    public static ?array $columns = null;

    public static ?string $error = null;

    /** @var list<array{sql: string, bindings: array, maxRows: int}> */
    public static array $queries = [];

    public static function reset(): void
    {
        self::$rows = [];
        self::$columns = null;
        self::$error = null;
        self::$queries = [];
    }

    public static function willReturn(array $rows, ?array $columns = null): void
    {
        self::$rows = $rows;
        self::$columns = $columns;
    }

    public function test(DatabaseConnection $connection): string
    {
        if (self::$error) {
            throw new ExternalDatabaseException(self::$error);
        }

        return 'Fake database 1.0';
    }

    public function select(DatabaseConnection $connection, string $sql, array $bindings, int $maxRows): QueryResult
    {
        self::$queries[] = ['sql' => $sql, 'bindings' => $bindings, 'maxRows' => $maxRows];

        if (self::$error) {
            throw new ExternalDatabaseException(self::$error);
        }

        $columns = self::$columns ?? array_keys(self::$rows[0] ?? []);

        return new QueryResult($columns, array_slice(self::$rows, 0, $maxRows), count(self::$rows) > $maxRows);
    }
}
