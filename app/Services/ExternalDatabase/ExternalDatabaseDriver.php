<?php

namespace App\Services\ExternalDatabase;

use App\Models\DatabaseConnection;

/**
 * Reads data from one kind of external database (Oracle, ...).
 *
 * Drivers are registered in config/massmess.php (external_databases.drivers).
 * Queries reach a driver only after ExternalDatabaseManager checked them with SqlGuard.
 */
interface ExternalDatabaseDriver
{
    /**
     * Connects and runs a trivial query. Returns a short description of the server.
     *
     * @throws ExternalDatabaseException
     */
    public function test(DatabaseConnection $connection): string;

    /**
     * Runs a SELECT and returns at most $maxRows rows (plus whether more were available).
     * Column names are returned as the database reports them.
     *
     * @param  array<string, string|null>  $bindings  bind variable name (without ":") => value
     *
     * @throws ExternalDatabaseException
     */
    public function select(DatabaseConnection $connection, string $sql, array $bindings, int $maxRows): QueryResult;
}
