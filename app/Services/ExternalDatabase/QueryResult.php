<?php

namespace App\Services\ExternalDatabase;

final class QueryResult
{
    /**
     * @param  list<string>  $columns
     * @param  list<array<string, mixed>>  $rows
     * @param  bool  $truncated  true when the query had more rows than were fetched
     */
    public function __construct(
        public readonly array $columns,
        public readonly array $rows,
        public readonly bool $truncated = false,
    ) {}
}
