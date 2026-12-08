<?php
/**
 * Unit tests for the notification delivery worker.
 */

namespace TPT\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Core\Database;
use Core\NotificationOutbox;
use Core\Notifications\MailTransport;
use Core\Notifications\NotificationWorker;
use PDO;
use TPT\Tests\Support\SqliteDatabase;

/** Records what it was asked to send. Fails on demand. */
class RecordingTransport implements MailTransport
{
    /** @var array<int, array{0: string, 1: string, 2: string}> */
    public array $sent = [];
    public bool $fail = false;

    public function send(string $to, string $subject, string $body): void
    {
        if ($this->fail) {
            throw new \RuntimeException('provider unavailable');
        }
        $this->sent[] = [$to, $subject, $body];
    }
}

class NotificationWorkerTest extends TestCase
{
    private PDO $pdo;
    private NotificationOutbox $outbox;
    private RecordingTransport $transport;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT)');
        $this->pdo->exec("INSERT INTO users (id, email) VALUES (1, 'applicant@example.test'), (2, '')");
        $this->pdo->exec(file_get_contents(TESTS_ROOT . '/schema/notification_outbox_schema.sql'));
        Database::setInstance(new SqliteDatabase($this->pdo));

        $this->outbox = new NotificationOutbox();
        $this->transport = new RecordingTransport();
    }

    protected function tearDown(): void
    {
        Database::setInstance(null);
    }

    private function worker(int $maxAttempts = 5): NotificationWorker
    {
        return new NotificationWorker($this->outbox, Database::getInstance(), $this->transport, $maxAttempts);
    }

    private function rowState(int $id): array
    {
        return Database::getInstance()->selectOne(
            'SELECT status, attempts, last_error FROM notification_outbox WHERE id = ?',
            [$id]
        );
    }

    public function testDeliversToTheUsersAddressAndMarksSent(): void
    {
        $id = $this->outbox->enqueue('consent_approved', 'building_consents', 1, ['application_id' => 'BC1']);

        $counts = $this->worker()->run();

        $this->assertSame(['sent' => 1, 'retry' => 0, 'failed' => 0, 'skipped' => 0], $counts);
        $this->assertSame('applicant@example.test', $this->transport->sent[0][0]);
        $this->assertSame('sent', $this->rowState($id)['status']);
        $this->assertStringContainsString('Application id: BC1', $this->transport->sent[0][2]);
    }

    public function testFailedSendStaysPendingUntilTheAttemptLimit(): void
    {
        $id = $this->outbox->enqueue('consent_approved', 'building_consents', 1, []);
        $this->transport->fail = true;
        $worker = $this->worker(2);

        $first = $worker->run();
        $this->assertSame(1, $first['retry']);
        $this->assertSame('pending', $this->rowState($id)['status']);

        $second = $worker->run();
        $this->assertSame(1, $second['failed']);
        $row = $this->rowState($id);
        $this->assertSame('failed', $row['status']);
        $this->assertSame(2, (int) $row['attempts']);
        $this->assertSame('provider unavailable', $row['last_error']);
    }

    public function testRowWithoutAUserIsSkippedAndKeptPending(): void
    {
        $id = $this->outbox->enqueue('ticket_issued', 'traffic_parking', null, ['ticket_number' => 'TKT1']);

        $counts = $this->worker()->run();

        $this->assertSame(1, $counts['skipped']);
        $this->assertSame([], $this->transport->sent);
        $this->assertSame('pending', $this->rowState($id)['status']);
    }

    public function testUserWithoutAValidAddressIsSkipped(): void
    {
        $this->outbox->enqueue('consent_approved', 'building_consents', 2, []);

        $counts = $this->worker()->run();

        $this->assertSame(1, $counts['skipped']);
        $this->assertSame([], $this->transport->sent);
    }

    public function testRowWithoutAUserIsDeliveredToThePayloadRecipient(): void
    {
        $id = $this->outbox->enqueue('ticket_issued', 'traffic_parking', null, [
            'ticket_number' => 'TKT2',
            'recipient_email' => 'owner@example.test',
        ]);

        $counts = $this->worker()->run();

        $this->assertSame(1, $counts['sent']);
        $this->assertSame('owner@example.test', $this->transport->sent[0][0]);
        $this->assertSame('sent', $this->rowState($id)['status']);
        $this->assertStringNotContainsString('owner@example.test', $this->transport->sent[0][2]);
    }

    public function testInvalidPayloadRecipientIsSkipped(): void
    {
        $this->outbox->enqueue('ticket_issued', 'traffic_parking', null, ['recipient_email' => 'not an address']);

        $counts = $this->worker()->run();

        $this->assertSame(1, $counts['skipped']);
        $this->assertSame([], $this->transport->sent);
    }

    public function testComposeNamesTheNotificationAndListsScalarDetails(): void
    {
        [$subject, $body] = NotificationWorker::compose(
            'ticket_issued',
            json_encode(['ticket_number' => 'TKT9', 'fine_amount' => 150, 'nested' => ['x' => 1]])
        );

        $this->assertSame('Ticket issued', $subject);
        $this->assertStringContainsString('Ticket number: TKT9', $body);
        $this->assertStringContainsString('Fine amount: 150', $body);
        $this->assertStringNotContainsString('Nested', $body);
    }
}
