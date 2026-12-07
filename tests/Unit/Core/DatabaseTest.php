<?php
/**
 * Unit tests for Core\Database, run against the real query code on SQLite.
 *
 * Only the PDO connection is replaced (see TPT\Tests\Support\SqliteDatabase).
 *
 * @package TPT
 * @subpackage Tests
 */

namespace TPT\Tests\Unit\Core;

use Core\Database;
use PDO;
use PHPUnit\Framework\TestCase;
use TPT\Tests\Support\SqliteDatabase;

class DatabaseTest extends TestCase
{
    private ?PDO $pdo = null;
    private ?Database $database = null;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $this->pdo->exec(<<<SQL
            CREATE TABLE test_users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name VARCHAR(100) NOT NULL,
                email VARCHAR(255) NOT NULL UNIQUE,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        SQL);

        $this->database = new SqliteDatabase($this->pdo);
    }

    protected function tearDown(): void
    {
        $this->database = null;
        $this->pdo = null;
    }

    private function countUsers(): int
    {
        return (int) $this->database->selectOne('SELECT COUNT(*) AS count FROM test_users')['count'];
    }

    public function testGetPdoReturnsExceptionModePdo(): void
    {
        $pdo = $this->database->getPdo();

        $this->assertInstanceOf(PDO::class, $pdo);
        $this->assertSame(PDO::ERRMODE_EXCEPTION, $pdo->getAttribute(PDO::ATTR_ERRMODE));
    }

    public function testInsertReturnsNewId(): void
    {
        $id = $this->database->insert('test_users', ['name' => 'John Doe', 'email' => 'john@example.com']);

        $this->assertGreaterThan(0, $id);
        $this->assertSame(1, $this->countUsers());
    }

    public function testSelectWithParametersReturnsAssociativeRows(): void
    {
        $this->database->insert('test_users', ['name' => 'Jane Smith', 'email' => 'jane@example.com']);

        $rows = $this->database->select('SELECT name, email FROM test_users WHERE email = ?', ['jane@example.com']);

        $this->assertSame([['name' => 'Jane Smith', 'email' => 'jane@example.com']], $rows);
    }

    public function testSelectOneReturnsNullWhenNoRows(): void
    {
        $this->assertNull($this->database->selectOne('SELECT * FROM test_users WHERE id = ?', [999]));
    }

    public function testUpdateReturnsAffectedRowCount(): void
    {
        $id = $this->database->insert('test_users', ['name' => 'Old Name', 'email' => 'old@example.com']);

        $affected = $this->database->update('test_users', ['name' => 'New Name'], ['id' => $id]);

        $this->assertSame(1, $affected);
        $this->assertSame('New Name', $this->database->selectOne('SELECT name FROM test_users WHERE id = ?', [$id])['name']);
    }

    public function testDeleteReturnsAffectedRowCount(): void
    {
        $this->database->insert('test_users', ['name' => 'A', 'email' => 'a@example.com']);
        $this->database->insert('test_users', ['name' => 'B', 'email' => 'b@example.com']);

        $this->assertSame(1, $this->database->delete('test_users', ['email' => 'a@example.com']));
        $this->assertSame(1, $this->countUsers());
    }

    public function testTransactionCommitPersistsRows(): void
    {
        $this->database->beginTransaction();
        $this->assertTrue($this->database->inTransaction());

        $this->database->insert('test_users', ['name' => 'User 1', 'email' => 'user1@example.com']);
        $this->database->insert('test_users', ['name' => 'User 2', 'email' => 'user2@example.com']);
        $this->database->commit();

        $this->assertFalse($this->database->inTransaction());
        $this->assertSame(2, $this->countUsers());
    }

    public function testTransactionRollbackDiscardsRows(): void
    {
        $this->database->beginTransaction();
        $this->database->insert('test_users', ['name' => 'User 1', 'email' => 'user1@example.com']);
        $this->database->rollback();

        $this->assertFalse($this->database->inTransaction());
        $this->assertSame(0, $this->countUsers());
    }

    public function testDuplicateUniqueValueThrows(): void
    {
        $this->database->insert('test_users', ['name' => 'John Doe', 'email' => 'john@example.com']);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Database query failed');

        $this->database->insert('test_users', ['name' => 'Jane Doe', 'email' => 'john@example.com']);
    }

    public function testNotNullViolationThrows(): void
    {
        $this->expectException(\Exception::class);

        $this->database->insert('test_users', ['email' => 'test@example.com']); // name is NOT NULL
    }

    public function testSelectReturnsRowsInRequestedOrder(): void
    {
        $this->database->insert('test_users', ['name' => 'Charlie Brown', 'email' => 'charlie@example.com']);
        $this->database->insert('test_users', ['name' => 'Alice Johnson', 'email' => 'alice@example.com']);
        $this->database->insert('test_users', ['name' => 'Bob Wilson', 'email' => 'bob@example.com']);

        $names = array_column($this->database->select('SELECT name FROM test_users ORDER BY name'), 'name');

        $this->assertSame(['Alice Johnson', 'Bob Wilson', 'Charlie Brown'], $names);
    }

    public function testSelectRowsHaveNoNumericKeys(): void
    {
        $this->database->insert('test_users', ['name' => 'A', 'email' => 'a@example.com']);

        $row = $this->database->select('SELECT name FROM test_users')[0];

        $this->assertSame(['name'], array_keys($row));
    }

    public function testQuoteIdentifierEscapesDoubleQuotes(): void
    {
        $this->assertSame('"users"', $this->database->quoteIdentifier('users'));
        $this->assertSame('"a""b"', $this->database->quoteIdentifier('a"b'));
    }

    public function testQuoteIdentifierUsesBackticksForMysql(): void
    {
        $mysql = new Database(['driver' => 'mysql', 'database' => 'x']);

        $this->assertSame('`users`', $mysql->quoteIdentifier('users'));
        $this->assertSame('`a``b`', $mysql->quoteIdentifier('a`b'));
    }

    public function testGetStatsReportsLastQuery(): void
    {
        $this->database->select('SELECT COUNT(*) AS count FROM test_users');

        $stats = $this->database->getStats();

        $this->assertTrue($stats['connected']);
        $this->assertSame('SELECT COUNT(*) AS count FROM test_users', $stats['last_query']);
    }

    public function testBuildDsnDefaultsToMysqlWithUtf8mb4(): void
    {
        $dsn = Database::buildDsn(['host' => 'db', 'port' => 3306, 'database' => 'tpt']);

        $this->assertSame('mysql:host=db;port=3306;dbname=tpt;charset=utf8mb4', $dsn);
    }

    public function testBuildDsnSupportsPgsql(): void
    {
        $dsn = Database::buildDsn(['driver' => 'pgsql', 'host' => 'pg', 'database' => 'tpt']);

        $this->assertSame('pgsql:host=pg;port=5432;dbname=tpt', $dsn);
    }

    public function testBuildDsnRejectsUnknownDriver(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Database::buildDsn(['driver' => 'oracle']);
    }

    /**
     * Regression: array_merge() renumbered PDO's integer attribute keys, so the
     * exception error mode and emulation settings were never applied.
     */
    public function testPdoOptionsKeepExceptionModeAndNoEmulation(): void
    {
        $options = Database::buildPdoOptions();

        $this->assertSame(PDO::ERRMODE_EXCEPTION, $options[PDO::ATTR_ERRMODE]);
        $this->assertFalse($options[PDO::ATTR_EMULATE_PREPARES]);
        $this->assertSame(PDO::FETCH_ASSOC, $options[PDO::ATTR_DEFAULT_FETCH_MODE]);
    }

    /**
     * Regression: callers declared `: bool` and returned query()'s PDOStatement,
     * which is a TypeError. run() returns true for a statement with no result rows.
     */
    public function testRunReturnsBoolAndExecutesStatement(): void
    {
        $result = $this->database->run('INSERT INTO test_users (name, email) VALUES (?, ?)', ['Jane', 'jane@example.com']);

        $this->assertTrue($result);
        $this->assertSame(1, $this->countUsers());
    }

    public function testPdoOptionOverridesWinOverDefaults(): void
    {
        $options = Database::buildPdoOptions([PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);

        $this->assertSame(PDO::ERRMODE_SILENT, $options[PDO::ATTR_ERRMODE]);
        $this->assertFalse($options[PDO::ATTR_EMULATE_PREPARES]);
    }
}
