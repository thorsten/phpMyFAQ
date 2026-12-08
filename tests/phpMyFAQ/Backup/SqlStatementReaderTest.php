<?php

declare(strict_types=1);

namespace phpMyFAQ\Backup;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SqlStatementReader::class)]
final class SqlStatementReaderTest extends TestCase
{
    /** @return list<string> */
    private function read(string $sql, bool $backslashEscapes = false): array
    {
        $stream = fopen('php://memory', 'rb+');
        fwrite($stream, $sql);
        rewind($stream);
        $statements = iterator_to_array(new SqlStatementReader($backslashEscapes)->statements($stream), false);
        fclose($stream);

        return $statements;
    }

    public function testCommentsAndBlankLinesBetweenStatementsAreSkipped(): void
    {
        $sql = "-- Table: t\n\nINSERT INTO t (a) VALUES (1);\n# note\nINSERT INTO t (a) VALUES (2);\n";

        $this->assertSame(['INSERT INTO t (a) VALUES (1)', 'INSERT INTO t (a) VALUES (2)'], $this->read($sql));
    }

    public function testAStringLiteralMayContainLineBreaksSemicolonsAndCommentMarkers(): void
    {
        $sql = "INSERT INTO t (a) VALUES ('one;\n-- two\n\n# three');\nINSERT INTO t (a) VALUES ('it''s');\n";

        $this->assertSame(
            ["INSERT INTO t (a) VALUES ('one;\n-- two\n\n# three')", "INSERT INTO t (a) VALUES ('it''s')"],
            $this->read($sql),
        );
    }

    public function testABackslashOnlyEscapesWhereTheDatabaseSaysSo(): void
    {
        $sql = "INSERT INTO t (a) VALUES ('ends\\');\nINSERT INTO t (a) VALUES ('x');\n";

        // Plain data elsewhere: the quote after the backslash closes the literal.
        $this->assertCount(2, $this->read($sql, backslashEscapes: false));
        // MySQL: backslash-quote keeps the literal open, so both lines are one unfinished statement.
        $this->assertCount(1, $this->read($sql, backslashEscapes: true));
    }

    public function testAStatementWithoutATerminatorAtTheEndIsStillReturned(): void
    {
        $this->assertSame(['INSERT INTO t (a) VALUES (1)'], $this->read('INSERT INTO t (a) VALUES (1)'));
        $this->assertSame([], $this->read(''));
        $this->assertSame([], $this->read("-- only a comment\n"));
    }

    public function testALineLongerThanOneReadBufferStaysOneStatement(): void
    {
        $long = str_repeat('ä', 200_000);

        $this->assertSame(["INSERT INTO t (a) VALUES ('" . $long . "')"], $this->read("INSERT INTO t (a) VALUES ('" . $long . "');\n"));
    }
}
