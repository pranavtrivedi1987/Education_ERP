<?php

declare(strict_types=1);

namespace EducationERP\Tests\Unit;

use EducationERP\Infrastructure\Database\SqlStatementParser;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SqlStatementParserTest extends TestCase
{
    public function testSplitsStatementsAndIgnoresSemicolonsInsideStrings(): void
    {
        $sql = "SELECT 'one;two'; SELECT \"three;four\";";

        self::assertSame([
            "SELECT 'one;two'",
            'SELECT "three;four"',
        ], SqlStatementParser::split($sql));
    }

    public function testRemovesLineAndBlockComments(): void
    {
        $sql = "-- leading comment\nSELECT 1; /* middle; comment */ SELECT 2; # trailing comment\nSELECT 3;";

        self::assertSame([
            'SELECT 1',
            'SELECT 2',
            'SELECT 3',
        ], SqlStatementParser::split($sql));
    }

    public function testPreservesEscapedQuotesAndDoubledQuotes(): void
    {
        $sql = "INSERT INTO demo VALUES ('it\\'s; fine'), ('it''s; also fine');";

        self::assertCount(1, SqlStatementParser::split($sql));
    }

    public function testRejectsUnterminatedQuotedString(): void
    {
        $this->expectException(InvalidArgumentException::class);

        SqlStatementParser::split("SELECT 'unfinished;");
    }

    public function testReturnsEmptyListForCommentOnlyFile(): void
    {
        self::assertSame([], SqlStatementParser::split("-- only a comment\n/* another comment */"));
    }
}
