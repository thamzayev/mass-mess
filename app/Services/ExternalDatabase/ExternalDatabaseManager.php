<?php

namespace App\Services\ExternalDatabase;

use App\Models\DatabaseConnection;

/**
 * Entry point for querying external databases: checks the SQL and the host,
 * then hands over to the connection's driver.
 */
class ExternalDatabaseManager
{
    public function driver(string $key): ExternalDatabaseDriver
    {
        $class = config("massmess.external_databases.drivers.{$key}");

        if (! is_string($class) || ! class_exists($class)) {
            throw new ExternalDatabaseException("Database type \"{$key}\" is not supported.");
        }

        $driver = app($class);

        if (! $driver instanceof ExternalDatabaseDriver) {
            throw new ExternalDatabaseException("Database type \"{$key}\" is not configured correctly.");
        }

        return $driver;
    }

    public function test(DatabaseConnection $connection): string
    {
        $this->assertHostAllowed($connection);

        return $this->driver($connection->driver)->test($connection);
    }

    /**
     * @param  array<string, string|null>  $bindings  values for bind variables; only those used in the query are passed on
     *
     * @throws ExternalDatabaseException
     */
    public function select(DatabaseConnection $connection, string $sql, array $bindings, int $maxRows): QueryResult
    {
        $sql = SqlGuard::normalize($sql);
        SqlGuard::assertReadOnly($sql);
        $this->assertHostAllowed($connection);

        $bindings = array_change_key_case($bindings, CASE_LOWER);
        $used = SqlGuard::bindNames($sql);
        $unknown = array_diff($used, array_keys($bindings));

        if ($unknown !== []) {
            throw new ExternalDatabaseException(sprintf(
                'Unknown bind variable %s. Available: %s.',
                ':'.implode(', :', $unknown),
                $bindings === [] ? 'none' : ':'.implode(', :', array_keys($bindings)),
            ));
        }

        return $this->driver($connection->driver)
            ->select($connection, $sql, array_intersect_key($bindings, array_flip($used)), max(1, $maxRows));
    }

    /**
     * @throws ExternalDatabaseException
     */
    public function assertHostAllowed(DatabaseConnection $connection): void
    {
        $allowed = array_map('strtolower', config('massmess.external_databases.allowed_hosts', []));

        if ($allowed === []) {
            return;
        }

        foreach (self::hostsOf($connection) as $host) {
            if (! in_array(strtolower($host), $allowed, true)) {
                throw new ExternalDatabaseException("Connections to host \"{$host}\" are not allowed on this server (EXTERNAL_DB_ALLOWED_HOSTS).");
            }
        }
    }

    /**
     * Hosts a connection points to, including those inside a custom connect string.
     *
     * @return list<string>
     */
    public static function hostsOf(DatabaseConnection $connection): array
    {
        $connectString = (string) $connection->option('connect_string', '');

        if ($connection->option('connect_by') !== 'connect_string' || $connectString === '') {
            return array_values(array_filter([$connection->host]));
        }

        // (DESCRIPTION=(ADDRESS=(HOST=...)...)...)
        if (preg_match_all('/\(\s*HOST\s*=\s*([^)\s]+)\s*\)/i', $connectString, $matches)) {
            return $matches[1];
        }

        // Easy Connect: [//]host[:port][/service]
        if (preg_match('#^(?:[a-z]+://)?(?://)?(\[[^\]]+\]|[^:/\s?]+)[:/]#i', trim($connectString), $match)) {
            return [trim($match[1], '[]')];
        }

        // A TNS alias: resolved from the server's tnsnames.ora, which the administrator controls.
        return [];
    }
}
