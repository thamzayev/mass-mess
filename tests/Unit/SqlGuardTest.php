<?php

namespace Tests\Unit;

use App\Services\ExternalDatabase\ExternalDatabaseException;
use App\Services\ExternalDatabase\SqlGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SqlGuardTest extends TestCase
{
    public function test_normalize_removes_trailing_terminators(): void
    {
        $this->assertSame('SELECT 1 FROM dual', SqlGuard::normalize("  SELECT 1 FROM dual ;\n"));
        $this->assertSame('SELECT 1 FROM dual', SqlGuard::normalize("SELECT 1 FROM dual\n/"));
    }

    public static function allowedQueries(): array
    {
        return [
            ['SELECT * FROM po_headers'],
            ['with x as (select 1 a from dual) select * from x'],
            ["-- pending documents\nSELECT doc_id FROM docs WHERE note = 'a; b'"],
            ['(SELECT 1 FROM dual) UNION (SELECT 2 FROM dual)'],
            ["SELECT 'DELETE FROM x; DROP TABLE y' AS text FROM dual"],
        ];
    }

    #[DataProvider('allowedQueries')]
    public function test_accepts_single_selects(string $sql): void
    {
        SqlGuard::assertReadOnly($sql);
        $this->addToAssertionCount(1);
    }

    public static function rejectedQueries(): array
    {
        return [
            ['DELETE FROM docs'],
            ['UPDATE docs SET status = 1'],
            ['BEGIN delete_all; END'],
            ['SELECT 1 FROM dual; DELETE FROM docs'],
            ['/* SELECT */ DROP TABLE docs'],
            ['SELECT * FROM docs FOR UPDATE'],
            ['   '],
        ];
    }

    #[DataProvider('rejectedQueries')]
    public function test_rejects_anything_else(string $sql): void
    {
        $this->expectException(ExternalDatabaseException::class);
        SqlGuard::assertReadOnly($sql);
    }

    public function test_bind_names_ignore_literals_and_comments(): void
    {
        $sql = "SELECT TO_CHAR(created_at, 'HH24:MI:SS') t, ':not_a_bind' x -- :nor_this\n"
            .'FROM docs WHERE created_at > :last_run_at AND created_at <= :RUN_AT AND x = :last_run_at';

        $this->assertSame(['last_run_at', 'run_at'], SqlGuard::bindNames($sql));
    }
}
