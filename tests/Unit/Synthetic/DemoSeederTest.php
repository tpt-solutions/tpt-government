<?php
/**
 * Loads generated demo data through the real modules into SQLite (I10 / U1).
 */

namespace TPT\Tests\Unit\Synthetic;

use Core\Database;
use Core\Synthetic\DemoDataGenerator;
use Core\Synthetic\DemoSeeder;
use PDO;
use PHPUnit\Framework\TestCase;
use TPT\Tests\Support\SqliteDatabase;

class DemoSeederTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'), 0);
        $this->pdo->exec('CREATE TABLE users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            email TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL,
            name TEXT,
            role TEXT,
            roles TEXT,
            active INTEGER DEFAULT 1,
            email_verified INTEGER DEFAULT 1
        )');
        $this->pdo->exec(file_get_contents(TESTS_ROOT . '/schema/building_consents_schema.sql'));
        $this->pdo->exec(file_get_contents(TESTS_ROOT . '/schema/traffic_parking_schema.sql'));
        $this->pdo->exec(file_get_contents(TESTS_ROOT . '/schema/workflow_schema.sql'));
        $this->pdo->exec(file_get_contents(TESTS_ROOT . '/schema/notification_outbox_schema.sql'));
        Database::setInstance(new SqliteDatabase($this->pdo));
    }

    protected function tearDown(): void
    {
        Database::setInstance(null);
    }

    public function testLoadsCitizensApplicationsAndTicketsThroughTheModules(): void
    {
        $data = (new DemoDataGenerator(42))->generate(3, 2, 3);
        $report = (new DemoSeeder($this->pdo))->load($data);

        $this->assertSame([], $report['errors']);
        // three citizens plus the demo officer account the tickets are issued by
        $this->assertSame(4, $report['citizens']);
        $this->assertSame(2, $report['applications']);
        $this->assertSame(3, $report['tickets']);

        $this->assertSame(4, (int) $this->pdo->query("SELECT COUNT(*) FROM users WHERE role = 'user'")->fetchColumn());
        $this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM building_consent_applications')->fetchColumn());
        $this->assertSame(3, (int) $this->pdo->query('SELECT COUNT(*) FROM traffic_tickets')->fetchColumn());
    }

    public function testDemoCitizensCannotBeSignedInto(): void
    {
        $data = (new DemoDataGenerator(1))->generate(1, 0, 0);
        (new DemoSeeder($this->pdo))->load($data);

        $hash = (string) $this->pdo->query('SELECT password_hash FROM users')->fetchColumn();
        $this->assertStringStartsWith('$2y$', $hash);
        // the password is random and never stored or printed, so no known password verifies
        $this->assertFalse(password_verify('password', $hash));
        $this->assertFalse(password_verify('demo', $hash));
    }

    public function testRerunningDoesNotDuplicateCitizens(): void
    {
        $data = (new DemoDataGenerator(7))->generate(2, 0, 0);
        $seeder = new DemoSeeder($this->pdo);
        $seeder->load($data);
        $second = $seeder->load($data);

        $this->assertSame(0, $second['citizens'], 'existing citizens and the officer are found, not created again');
        // two citizens plus the officer, once
        $this->assertSame(3, (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
    }

    public function testAFailedModuleRowIsReportedNotCounted(): void
    {
        $data = (new DemoDataGenerator(3))->generate(1, 0, 1);
        $data['tickets'][0]['violation_code'] = 'NOPE999';

        $report = (new DemoSeeder($this->pdo))->load($data);

        $this->assertSame(0, $report['tickets']);
        $this->assertCount(1, $report['errors']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM traffic_tickets')->fetchColumn());
    }
}
