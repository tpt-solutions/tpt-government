<?php
/**
 * Notification outbox.
 *
 * Modules record each notification here as a 'pending' row instead of sending it. A delivery
 * worker (not yet written) sends pending rows through a real provider and marks them sent or failed.
 * Recording first means a notification is never silently dropped, even before a provider exists.
 */

namespace Core;

class NotificationOutbox
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';

    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    /**
     * Record a notification for later delivery.
     *
     * @throws \Exception if the row cannot be written. Callers must not treat that as sent.
     * @return int The outbox row id
     */
    public function enqueue(string $type, string $sourceModule, ?int $userId, array $data): int
    {
        return $this->db->insert('notification_outbox', [
            'notification_type' => $type,
            'source_module' => $sourceModule,
            'user_id' => $userId,
            'payload' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => self::STATUS_PENDING,
            'attempts' => 0,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Pending notifications, oldest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function pending(int $limit = 100): array
    {
        return $this->db->select(
            'SELECT id, notification_type, source_module, user_id, payload, attempts, created_at
             FROM notification_outbox WHERE status = ? ORDER BY id LIMIT ' . max(1, $limit),
            [self::STATUS_PENDING]
        );
    }

    public function markSent(int $id): void
    {
        $this->db->run(
            'UPDATE notification_outbox SET status = ?, attempts = attempts + 1, last_error = NULL WHERE id = ?',
            [self::STATUS_SENT, $id]
        );
    }

    public function markFailed(int $id, string $error): void
    {
        $this->db->run(
            'UPDATE notification_outbox SET status = ?, attempts = attempts + 1, last_error = ? WHERE id = ?',
            [self::STATUS_FAILED, $error, $id]
        );
    }
}
