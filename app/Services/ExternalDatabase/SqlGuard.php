<?php

namespace App\Services\ExternalDatabase;

/**
 * Checks the SQL users write for scheduled notifications.
 *
 * Only a single SELECT (or WITH ... SELECT) statement is accepted. This is a
 * guard against mistakes, not the security boundary: drivers also run the query
 * in a read-only transaction, and connections should use a read-only database
 * account (see docs/SCHEDULED_NOTIFICATIONS.md).
 */
class SqlGuard
{
    /**
     * Trims whitespace and the trailing ";" or "/" that SQL tools add.
     */
    public static function normalize(string $sql): string
    {
        $sql = trim($sql);

        while ($sql !== '' && (str_ends_with($sql, ';') || preg_match('/\n\s*\/$/', $sql))) {
            $sql = rtrim(preg_replace('/(;|\n\s*\/)$/', '', $sql));
        }

        return $sql;
    }

    /**
     * @throws ExternalDatabaseException
     */
    public static function assertReadOnly(string $sql): void
    {
        $code = trim(self::stripLiteralsAndComments($sql));

        if ($code === '') {
            throw new ExternalDatabaseException('The query is empty.');
        }

        if (! preg_match('/^\(*\s*(SELECT|WITH)\b/i', $code)) {
            throw new ExternalDatabaseException('Only SELECT queries are allowed (the query must start with SELECT or WITH).');
        }

        if (str_contains($code, ';')) {
            throw new ExternalDatabaseException('Write a single SELECT statement: the query must not contain ";" between statements.');
        }

        if (preg_match('/\bFOR\s+UPDATE\b/i', $code)) {
            throw new ExternalDatabaseException('SELECT ... FOR UPDATE is not allowed: it locks rows.');
        }
    }

    /**
     * Bind variables (":name") used in the query, lower-cased and without duplicates.
     *
     * @return list<string>
     */
    public static function bindNames(string $sql): array
    {
        preg_match_all('/(?<![:\w]):([A-Za-z][A-Za-z0-9_]*)/', self::stripLiteralsAndComments($sql), $matches);

        return array_values(array_unique(array_map('strtolower', $matches[1])));
    }

    /**
     * Replaces string literals, quoted identifiers and comments with neutral text,
     * so keywords, ";" and ":name" inside them are ignored.
     */
    public static function stripLiteralsAndComments(string $sql): string
    {
        $out = '';
        $length = strlen($sql);

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            if ($char === '-' && $next === '-') {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end - 1;
                $out .= ' ';
            } elseif ($char === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $length : $end + 1;
                $out .= ' ';
            } elseif ($char === "'" || $char === '"') {
                // Quotes are escaped by doubling them ('' or "").
                $i++;
                while ($i < $length) {
                    if ($sql[$i] === $char) {
                        if (($sql[$i + 1] ?? '') === $char) {
                            $i += 2;

                            continue;
                        }
                        break;
                    }
                    $i++;
                }
                $out .= $char === "'" ? "''" : '"x"';
            } else {
                $out .= $char;
            }
        }

        return $out;
    }
}
