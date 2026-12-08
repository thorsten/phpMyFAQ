<?php

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(InsertStatement::class)]
#[UsesClass(BackupException::class)]
final class InsertStatementTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function acceptedProvider(): iterable
    {
        yield 'null' => ['INSERT INTO t (a) VALUES (NULL)', false];
        yield 'ints' => ['INSERT INTO t (a,b_2) VALUES (1,-20)', false];
        yield 'floats' => ['INSERT INTO t (a,b,c) VALUES (1.5,-2.25,1.0E+25)', false];
        yield 'exponent' => ['INSERT INTO t (a,b) VALUES (1e5,-3.5E-7)', false];
        yield 'empty string' => ["INSERT INTO t (a) VALUES ('')", false];
        yield 'doubled quote' => ["INSERT INTO t (a) VALUES ('it''s')", false];
        yield 'line breaks' => ["INSERT INTO t (a) VALUES ('one\ntwo\r\n')", false];
        yield 'semicolon' => ["INSERT INTO t (a) VALUES ('x; DROP TABLE y;')", false];
        yield 'comment markers' => ["INSERT INTO t (a) VALUES ('-- x # y /* z */')", false];
        yield 'double quote' => ['INSERT INTO t (a) VALUES (\'say "hi"\')', false];
        yield 'trailing backslash plain' => ["INSERT INTO t (a) VALUES ('ends\\')", false];
        yield 'escaped quote' => ["INSERT INTO t (a,b) VALUES ('it\\'s','x')", true];
        yield 'escaped backslash' => ["INSERT INTO t (a,b) VALUES ('c:\\\\','x')", true];
        yield 'escaped quote hides semicolon' => ["INSERT INTO t (a) VALUES ('a\\'; DROP TABLE x; --')", true];
        yield 'mixed' => ["INSERT INTO t (a,b,c,d) VALUES (NULL,7,'x',2.5)", false];
        yield 'two megabytes' => ["INSERT INTO t (a) VALUES ('" . str_repeat('ä;', 1_000_000) . "')", false];
    }

    #[DataProvider('acceptedProvider')]
    public function testTheDumpersGrammarIsAccepted(string $sql, bool $backslashEscapes): void
    {
        $parsed = InsertStatement::parse($sql, $backslashEscapes);

        $this->assertSame('t', $parsed->table);
        $this->assertSame('INSERT INTO t' . $parsed->afterTable, $sql);
        $this->assertStringStartsWith(' (', $parsed->afterTable);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function rejectedProvider(): iterable
    {
        yield 'comment desync' => ["INSERT INTO t (id) VALUES (1) -- '\n; DROP TABLE faquser; -- '", false];
        yield 'double quoted string' => ['INSERT INTO t (id,body) VALUES (1,"\'"); DROP TABLE faquser; -- \'', false];
        yield 'exec' => ["INSERT INTO t (c) EXEC('DROP TABLE faquser')", false];
        yield 'select' => ['INSERT INTO t (c) SELECT x FROM faquserlogin', false];
        yield 'load_file' => ["INSERT INTO t (c) VALUES (LOAD_FILE('/etc/passwd'))", false];
        yield 'pg_read_file' => ["INSERT INTO t (c) VALUES (pg_read_file('/etc/passwd'))", false];
        yield 'on duplicate' => ['INSERT INTO t (c) VALUES (1) ON DUPLICATE KEY UPDATE c = 2', false];
        yield 'second statement' => ['INSERT INTO t (c) VALUES (1); DROP TABLE x', false];
        yield 'trailing tokens' => ['INSERT INTO t (c) VALUES (1) RETURNING c', false];
        yield 'trailing space' => ['INSERT INTO t (c) VALUES (1) ', false];
        yield 'trailing comment' => ['INSERT INTO t (c) VALUES (1)-- x', false];
        yield 'block comment' => ['INSERT INTO t (c) VALUES (1/* x */)', false];
        yield 'block comment before' => ['INSERT INTO t /* x */ (c) VALUES (1)', false];
        yield 'backtick identifier' => ['INSERT INTO `t` (c) VALUES (1)', false];
        yield 'backtick column' => ['INSERT INTO t (`c`) VALUES (1)', false];
        yield 'quoted identifier' => ['INSERT INTO "t" (c) VALUES (1)', false];
        yield 'E string' => ["INSERT INTO t (c) VALUES (E'a')", false];
        yield 'N string' => ["INSERT INTO t (c) VALUES (N'a')", false];
        yield 'hex' => ['INSERT INTO t (c) VALUES (0x41)', false];
        yield 'identifier value' => ['INSERT INTO t (c) VALUES (faquser)', false];
        yield 'function value' => ['INSERT INTO t (c) VALUES (NOW())', false];
        yield 'lowercase null' => ['INSERT INTO t (c) VALUES (null)', false];
        yield 'too few values' => ['INSERT INTO t (a,b) VALUES (1)', false];
        yield 'too many values' => ['INSERT INTO t (a) VALUES (1,2)', false];
        yield 'space after comma' => ['INSERT INTO t (a, b) VALUES (1,2)', false];
        yield 'two rows' => ['INSERT INTO t (a) VALUES (1),(2)', false];
        yield 'unterminated string' => ["INSERT INTO t (a) VALUES ('abc)", false];
        yield 'unterminated escape' => ["INSERT INTO t (a) VALUES ('abc\\')", true];
        yield 'plain backslash ends string' => ["INSERT INTO t (a) VALUES ('a\\'; DROP TABLE x; --')", false];
        yield 'empty column list' => ['INSERT INTO t () VALUES ()', false];
        yield 'not an insert' => ['DROP TABLE t', false];
        yield 'lowercase insert' => ['insert into t (a) VALUES (1)', false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('rejectedProvider')]
    public function testAnythingElseIsRejected(string $sql, bool $backslashEscapes): void
    {
        $this->expectException(BackupException::class);

        InsertStatement::parse($sql, $backslashEscapes);
    }
}
