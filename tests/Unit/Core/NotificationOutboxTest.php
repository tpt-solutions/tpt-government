<?php
/**
 * Unit tests for Core\NotificationOutbox.
 */

namespace TPT\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Core\Database;
use Core\NotificationOutbox;
use PDO;
use TPT\Tests\Support\SqliteDatabase;

class NotificationOutboxTest extends TestCase
{
    private NotificationOutbox $outbox;

    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec(file_get_contents(TESTS_ROOT . '/schema/notification_outbox_schema.sql'));
        Database::setInstance(new SqliteDatabase($pdo));

        $this->outbox = new NotificationOutbox();
    }

    protected function tearDown(): void
    {
        Database::setInstance(null);
    }

    public function testEnqueueStoresAPendingRowWithThePayload(): void
    {
        $id = $this->outbox->enqueue('ticket_issued', 'traffic_parking', 7, ['ticket_number' => 'TKT1']);

        $this->assertGreaterThan(0, $id);
        $pending = $this->outbox->pending();
        $this->assertCount(1, $pending);
        $this->assertSame('ticket_issued', $pending[0]['notification_type']);
        $this->assertSame(7, (int) $pending[0]['user_id']);
        $this->assertSame(['ticket_number' => 'TKT1'], json_decode($pending[0]['payload'], true));
    }

    public function testMarkingSentRemovesTheRowFromPending(): void
    {
        $id = $this->outbox->enqueue('ticket_paid', 'traffic_parking', null, []);

        $this->outbox->markSent($id);

        $this->assertSame([], $this->outbox->pending());
        $row = Database::getInstance()->selectOne('SELECT status, attempts FROM notification_outbox WHERE id = ?', [$id]);
        $this->assertSame('sent', $row['status']);
        $this->assertSame(1, (int) $row['attempts']);
    }

    public function testMarkingFailedKeepsTheErrorAndLeavesThePendingQueue(): void
    {
        $id = $this->outbox->enqueue('ticket_issued', 'traffic_parking', null, []);

        $this->outbox->markFailed($id, 'provider timeout');

        $this->assertSame([], $this->outbox->pending());
        $row = Database::getInstance()->selectOne('SELECT status, last_error FROM notification_outbox WHERE id = ?', [$id]);
        $this->assertSame('failed', $row['status']);
        $this->assertSame('provider timeout', $row['last_error']);
    }

    public function testPendingIsOldestFirstAndRespectsTheLimit(): void
    {
        $first = $this->outbox->enqueue('a', 'm', null, []);
        $this->outbox->enqueue('b', 'm', null, []);
        $this->outbox->enqueue('c', 'm', null, []);

        $pending = $this->outbox->pending(2);

        $this->assertCount(2, $pending);
        $this->assertSame($first, (int) $pending[0]['id']);
    }
}
