<?php

namespace App\Services\ExternalDatabase\Drivers;

use App\Models\DatabaseConnection;
use App\Services\ExternalDatabase\ExternalDatabaseDriver;
use App\Services\ExternalDatabase\ExternalDatabaseException;
use App\Services\ExternalDatabase\QueryResult;

/**
 * Oracle through the PHP oci8 extension (and Oracle Instant Client).
 *
 * Every call opens its own connection and closes it afterwards, so long-running
 * queue workers never share sessions between users. Queries run in a read-only
 * transaction, with fixed date and number formats so values look the same
 * whatever the server's NLS settings are:
 *   DATE / TIMESTAMP  -> 2026-12-31 14:05:00
 *   NUMBER            -> 1234.5 (dot as decimal separator)
 * Use TO_CHAR in the query for other formats.
 */
class OracleDriver implements ExternalDatabaseDriver
{
    public const DATE_FORMAT = 'YYYY-MM-DD HH24:MI:SS';

    public function test(DatabaseConnection $connection): string
    {
        $conn = $this->connect($connection);

        try {
            $this->execute($conn, 'SELECT 1 FROM DUAL');

            return trim((string) (oci_server_version($conn) ?: 'Connected.'));
        } finally {
            @oci_close($conn);
        }
    }

    public function select(DatabaseConnection $connection, string $sql, array $bindings, int $maxRows): QueryResult
    {
        $conn = $this->connect($connection);

        try {
            $this->execute($conn, 'SET TRANSACTION READ ONLY');

            $statement = @oci_parse($conn, $sql);
            if ($statement === false) {
                throw $this->error(oci_error($conn), 'Could not parse the query');
            }

            oci_set_prefetch($statement, min($maxRows + 1, 500));

            // oci_bind_by_name binds by reference: keep the values in an array that outlives the loop.
            $values = $bindings;
            foreach (array_keys($values) as $name) {
                if (! @oci_bind_by_name($statement, ':'.$name, $values[$name], -1)) {
                    throw $this->error(oci_error($statement), "Could not bind :{$name}");
                }
            }

            if (! @oci_execute($statement, OCI_NO_AUTO_COMMIT)) {
                throw $this->error(oci_error($statement), 'The query failed');
            }

            $columns = [];
            $count = oci_num_fields($statement);
            for ($i = 1; $i <= $count; $i++) {
                $columns[] = (string) oci_field_name($statement, $i);
            }

            $rows = [];
            $truncated = false;
            while (($row = @oci_fetch_array($statement, OCI_ASSOC | OCI_RETURN_NULLS | OCI_RETURN_LOBS)) !== false) {
                if (count($rows) >= $maxRows) {
                    $truncated = true;
                    break;
                }
                $rows[] = $row;
            }

            $error = oci_error($statement);
            if ($error !== false) {
                throw $this->error($error, 'Reading the query result failed');
            }

            oci_free_statement($statement);

            return new QueryResult($columns, $rows, $truncated);
        } finally {
            @oci_rollback($conn);
            @oci_close($conn);
        }
    }

    /**
     * The Oracle connect descriptor for a connection.
     */
    public function connectString(DatabaseConnection $connection): string
    {
        $connectBy = $connection->option('connect_by', 'service_name');

        if ($connectBy === 'connect_string') {
            $connectString = trim((string) $connection->option('connect_string', ''));
            if ($connectString === '') {
                throw new ExternalDatabaseException('The connect string is empty.');
            }

            return $connectString;
        }

        $host = (string) $connection->host;
        $database = (string) $connection->database;

        // These values go into the descriptor: no parentheses, "=" or spaces.
        if (! preg_match('/^[A-Za-z0-9.\-]+$/', $host)) {
            throw new ExternalDatabaseException('The host name is not valid.');
        }
        if (! preg_match('/^[A-Za-z0-9_.$#\-]+$/', $database)) {
            throw new ExternalDatabaseException('The service name / SID is not valid.');
        }

        $port = (int) ($connection->port ?: 1521);
        $timeout = max(1, min(60, (int) config('massmess.external_databases.query_timeout', 60)));
        $target = $connectBy === 'sid' ? "(SID={$database})" : "(SERVICE_NAME={$database})";

        return "(DESCRIPTION=(CONNECT_TIMEOUT={$timeout})(TRANSPORT_CONNECT_TIMEOUT={$timeout})"
            ."(ADDRESS=(PROTOCOL=TCP)(HOST={$host})(PORT={$port}))(CONNECT_DATA={$target}))";
    }

    /**
     * Whether the loaded Oracle client library is 18 or newer.
     */
    public static function clientSupportsCallTimeout(?string $clientVersion = null): bool
    {
        $clientVersion ??= function_exists('oci_client_version') ? (string) oci_client_version() : '';

        return (int) strtok($clientVersion, '.') >= 18;
    }

    /**
     * @return resource
     */
    private function connect(DatabaseConnection $connection)
    {
        if (! function_exists('oci_new_connect')) {
            throw new ExternalDatabaseException(
                'The PHP oci8 extension is not installed on this server, so Oracle databases cannot be reached. '
                .'See docs/SCHEDULED_NOTIFICATIONS.md.'
            );
        }

        $conn = @oci_new_connect(
            (string) $connection->username,
            (string) $connection->password,
            $this->connectString($connection),
            'AL32UTF8'
        );

        if (! $conn) {
            throw $this->error(oci_error(), 'Could not connect');
        }

        // Call timeouts need Oracle Client 18 or newer; older clients raise ORA-24315.
        if (function_exists('oci_set_call_timeout') && self::clientSupportsCallTimeout()) {
            oci_set_call_timeout($conn, 1000 * max(1, (int) config('massmess.external_databases.query_timeout', 60)));
        }

        $this->execute($conn, "ALTER SESSION SET NLS_DATE_FORMAT = '".self::DATE_FORMAT."'"
            ." NLS_TIMESTAMP_FORMAT = '".self::DATE_FORMAT."'"
            ." NLS_TIMESTAMP_TZ_FORMAT = '".self::DATE_FORMAT." TZR'"
            ." NLS_NUMERIC_CHARACTERS = '.,'");

        return $conn;
    }

    /**
     * @param  resource  $conn
     */
    private function execute($conn, string $sql): void
    {
        $statement = @oci_parse($conn, $sql);

        if ($statement === false || ! @oci_execute($statement, OCI_NO_AUTO_COMMIT)) {
            throw $this->error(oci_error($statement ?: $conn), 'Database error');
        }

        oci_free_statement($statement);
    }

    private function error(array|false $error, string $context): ExternalDatabaseException
    {
        $message = is_array($error) ? trim((string) ($error['message'] ?? '')) : '';

        return new ExternalDatabaseException($message !== '' ? "{$context}: {$message}" : "{$context}.");
    }
}
