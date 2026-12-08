<?php
/**
 * Unit tests for Core\Retention\RetentionRunner (I9).
 */

namespace TPT\Tests\Unit\Retention;

use Core\Database;
use Core\Retention\RetentionRunner;
use PDO;
use PHPUnit\Framework\TestCase;
use TPT\Tests\Support\SqliteDatabase;

class RetentionRunnerTest extends TestCase
{
    private Database $db;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec(file_get_contents(TESTS_ROOT . '/schema/retention_sqlite.sql'));
        $pdo->exec('CREATE TABLE enquiries (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            case_ref TEXT,
            created_at TEXT NOT NULL,
            applicant_name TEXT,
            applicant_email TEXT,
            summary TEXT
        )');
        $this->db = new SqliteDatabase($pdo);
        Database::setInstance($this->db);
        $this->now = new \DateTimeImmutable('2026-12-08 12:00:00');

        // 90-day keep period. Rows 1-3 are old; row 4 is recent; row 2 is under legal hold.
        $rows = [
            [1, 'CASE-1', '2026-06-01 09:00:00', 'Ann Old', 'ann@example.test', 'old one'],
            [2, 'HELD-2', '2026-05-01 09:00:00', 'Bob Held', 'bob@example.test', 'held one'],
            [3, 'CASE-3', '2026-01-01 09:00:00', 'Cy Old', 'cy@example.test', 'old three'],
            [4, 'CASE-4', '2026-12-01 09:00:00', 'Di New', 'di@example.test', 'recent'],
        ];
        $stmt = $pdo->prepare('INSERT INTO enquiries (id, case_ref, created_at, applicant_name, applicant_email, summary) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($rows as $row) {
            $stmt->execute($row);
        }
    }

    protected function tearDown(): void
    {
        Database::setInstance(null);
    }

    private function runner(): RetentionRunner
    {
        return new RetentionRunner($this->db, fn() => ['HELD-2']);
    }

    private function deletePolicy(): array
    {
        return ['table' => 'enquiries', 'date_column' => 'created_at', 'keep_days' => 90, 'action' => 'delete'];
    }

    public function testDryRunListsOldUnheldRowsAndWritesNothing(): void
    {
        $plan = $this->runner()->dryRun($this->deletePolicy(), $this->now);

        $this->assertSame([1, 3], $plan['ids'], 'rows 1 and 3 are older than 90 days and not held');
        $this->assertSame(1, $plan['held_skipped'], 'row 2 is old but held');
        $this->assertSame(4, (int) $this->db->selectOne('SELECT COUNT(*) AS n FROM enquiries')['n'], 'dry run deletes nothing');
        $this->assertSame(0, (int) $this->db->selectOne('SELECT COUNT(*) AS n FROM retention_runs')['n'], 'dry run is not logged as a run');
    }

    public function testLiveRunDeletesExactlyThePlannedRows(): void
    {
        $runner = $this->runner();
        $plan = $runner->dryRun($this->deletePolicy(), $this->now);
        $result = $runner->execute($plan, 42);

        $this->assertSame(2, $result['affected']);
        $remaining = array_map('intval', array_column($this->db->select('SELECT id FROM enquiries ORDER BY id'), 'id'));
        $this->assertSame([2, 4], $remaining);
    }

    public function testRowPlacedOnHoldAfterThePlanIsKept(): void
    {
        $plan = $this->runner()->dryRun($this->deletePolicy(), $this->now);

        // a hold is placed on CASE-3 between the dry run and the live run
        $runner = new RetentionRunner($this->db, fn() => ['HELD-2', 'CASE-3']);
        $result = $runner->execute($plan, 42);

        $this->assertSame(1, $result['affected']);
        $this->assertSame(2, $result['held_skipped']);
        $remaining = array_map('intval', array_column($this->db->select('SELECT id FROM enquiries ORDER BY id'), 'id'));
        $this->assertSame([2, 3, 4], $remaining);
    }

    public function testEveryLiveRunIsRecorded(): void
    {
        $runner = $this->runner();
        $runner->execute($runner->dryRun($this->deletePolicy(), $this->now), 42);

        $log = $this->db->select('SELECT policy_table, action, mode, affected, held_skipped, run_by FROM retention_runs');
        $this->assertCount(1, $log);
        $this->assertSame('enquiries', $log[0]['policy_table']);
        $this->assertSame('live', $log[0]['mode']);
        $this->assertSame(2, (int) $log[0]['affected']);
        $this->assertSame(1, (int) $log[0]['held_skipped']);
        $this->assertSame(42, (int) $log[0]['run_by']);
    }

    public function testAnonymiseBlanksOnlyTheNamedColumns(): void
    {
        $policy = [
            'table' => 'enquiries',
            'date_column' => 'created_at',
            'keep_days' => 90,
            'action' => 'anonymise',
            'anonymise_columns' => ['applicant_name', 'applicant_email'],
        ];
        $runner = $this->runner();
        $runner->execute($runner->dryRun($policy, $this->now), 42);

        $row = $this->db->selectOne('SELECT * FROM enquiries WHERE id = 1');
        $this->assertNull($row['applicant_name']);
        $this->assertNull($row['applicant_email']);
        $this->assertSame('old one', $row['summary'], 'non-personal columns are kept');
        $this->assertSame('CASE-1', $row['case_ref']);

        $held = $this->db->selectOne('SELECT * FROM enquiries WHERE id = 2');
        $this->assertSame('Bob Held', $held['applicant_name'], 'held rows are not anonymised');
    }

    public function testInvalidIdentifiersAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->runner()->dryRun(['table' => 'enquiries; DROP TABLE enquiries', 'date_column' => 'created_at', 'keep_days' => 90]);
    }

    public function testAnonymiseNeedsColumns(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->runner()->dryRun(['table' => 'enquiries', 'date_column' => 'created_at', 'keep_days' => 90, 'action' => 'anonymise']);
    }

    public function testUnknownActionIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->runner()->dryRun(['table' => 'enquiries', 'date_column' => 'created_at', 'keep_days' => 90, 'action' => 'archive']);
    }
}
