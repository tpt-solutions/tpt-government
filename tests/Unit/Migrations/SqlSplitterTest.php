<?php
/**
 * Unit tests for the migration statement splitter (src/php/migrations/sql_splitter.php).
 */

namespace TPT\Tests\Unit\Migrations;

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/src/php/migrations/sql_splitter.php';

class SqlSplitterTest extends TestCase
{
    public function testSplitsSimpleStatements(): void
    {
        $sql = "CREATE TABLE a (id INT);\nCREATE TABLE b (id INT);\n";
        $this->assertSame(
            ['CREATE TABLE a (id INT)', 'CREATE TABLE b (id INT)'],
            tpt_split_sql($sql)
        );
    }

    public function testSemicolonInsideStringLiteralDoesNotSplit(): void
    {
        $sql = "INSERT INTO t (v) VALUES ('a;b'); INSERT INTO t (v) VALUES ('it''s;ok');";
        $this->assertSame(
            ["INSERT INTO t (v) VALUES ('a;b')", "INSERT INTO t (v) VALUES ('it''s;ok')"],
            tpt_split_sql($sql)
        );
    }

    public function testSemicolonInsideCommentsDoesNotSplit(): void
    {
        $sql = "-- note; with semicolon\nCREATE TABLE a (id INT) /* x; y */;\n# hash; comment\nCREATE TABLE b (id INT);";
        $statements = tpt_split_sql($sql);
        $this->assertCount(2, $statements);
        $this->assertStringContainsString('CREATE TABLE a', $statements[0]);
        $this->assertStringContainsString('CREATE TABLE b', $statements[1]);
    }

    public function testCommentOnlyFragmentsAreDropped(): void
    {
        $sql = "CREATE TABLE a (id INT);\n-- trailing comment\n";
        $this->assertSame(['CREATE TABLE a (id INT)'], tpt_split_sql($sql));
    }

    public function testRoutineBodyIsKeptWhole(): void
    {
        $sql = <<<SQL
CREATE PROCEDURE p()
BEGIN
    DELETE FROM t WHERE x = 1;
    DELETE FROM u WHERE y = 2;
END;
CREATE TABLE after (id INT);
SQL;
        $statements = tpt_split_sql($sql);
        $this->assertCount(2, $statements);
        $this->assertStringContainsString('DELETE FROM u', $statements[0]);
        $this->assertStringEndsWith('END', $statements[0]);
        $this->assertSame('CREATE TABLE after (id INT)', $statements[1]);
    }

    public function testSingleStatementEventIsNotMergedWithNext(): void
    {
        $sql = "CREATE EVENT e ON SCHEDULE EVERY 1 DAY DO CALL p();\nCREATE TABLE after (id INT);";
        $statements = tpt_split_sql($sql);
        $this->assertCount(2, $statements);
        $this->assertStringContainsString('DO CALL p()', $statements[0]);
        $this->assertSame('CREATE TABLE after (id INT)', $statements[1]);
    }

    public function testEmptyInputYieldsNoStatements(): void
    {
        $this->assertSame([], tpt_split_sql("  \n-- only a comment\n"));
    }

    public function testRealMigrationFilesSplitIntoStatements(): void
    {
        $dir = APP_ROOT . '/src/php/migrations';
        foreach (glob($dir . '/*.sql') ?: [] as $file) {
            $statements = tpt_split_sql((string) file_get_contents($file));
            $this->assertNotEmpty($statements, basename($file) . ' produced no statements');
            foreach ($statements as $statement) {
                $this->assertDoesNotMatchRegularExpression('/^\s*$/', basename($file));
            }
        }
    }
}
