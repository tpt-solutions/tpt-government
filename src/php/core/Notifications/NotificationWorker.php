<?php
/**
 * Delivers pending rows from the notification outbox through a MailTransport.
 *
 * Outcomes per row:
 * - sent: the transport accepted the message; the row is marked sent.
 * - retry: the transport failed; the row stays pending until it has used its attempts.
 * - failed: attempts used up; the row is marked failed with the last error.
 * - skipped: the row has no user or the user has no email address. It is left pending, so it is
 *   picked up again once a contact address exists.
 */

namespace Core\Notifications;

use Core\Database;
use Core\NotificationOutbox;

class NotificationWorker
{
    private NotificationOutbox $outbox;
    private Database $db;
    private MailTransport $transport;
    private int $maxAttempts;

    public function __construct(NotificationOutbox $outbox, Database $db, MailTransport $transport, int $maxAttempts = 5)
    {
        $this->outbox = $outbox;
        $this->db = $db;
        $this->transport = $transport;
        $this->maxAttempts = max(1, $maxAttempts);
    }

    /**
     * @return array{sent: int, retry: int, failed: int, skipped: int}
     */
    public function run(int $limit = 50): array
    {
        $counts = ['sent' => 0, 'retry' => 0, 'failed' => 0, 'skipped' => 0];

        foreach ($this->outbox->pending($limit) as $row) {
            $id = (int) $row['id'];
            $address = $this->recipientAddress(
                $row['user_id'] !== null ? (int) $row['user_id'] : null,
                (string) $row['payload']
            );
            if ($address === null) {
                $counts['skipped']++;
                continue;
            }

            [$subject, $body] = self::compose((string) $row['notification_type'], (string) $row['payload']);

            try {
                $this->transport->send($address, $subject, $body);
                $this->outbox->markSent($id);
                $counts['sent']++;
            } catch (\Throwable $e) {
                $status = $this->outbox->recordFailure($id, $e->getMessage(), $this->maxAttempts);
                $counts[$status === NotificationOutbox::STATUS_FAILED ? 'failed' : 'retry']++;
            }
        }

        return $counts;
    }

    /**
     * The user's account address when the row names a user. Otherwise the payload's recipient_email,
     * which is set when the issuer knows the owner's address (for example, on a traffic ticket).
     */
    private function recipientAddress(?int $userId, string $payloadJson): ?string
    {
        if ($userId !== null) {
            $user = $this->db->selectOne('SELECT email FROM users WHERE id = ?', [$userId]);
            return self::validAddress($user['email'] ?? null);
        }

        $data = json_decode($payloadJson, true);
        return is_array($data) ? self::validAddress($data['recipient_email'] ?? null) : null;
    }

    private static function validAddress(mixed $value): ?string
    {
        $email = is_string($value) ? trim($value) : '';
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }

    /**
     * Subject and plain-text body for a notification. Only the stored payload is used, so the message
     * carries the same reference details the module recorded.
     *
     * @return array{0: string, 1: string}
     */
    public static function compose(string $type, string $payloadJson): array
    {
        $data = json_decode($payloadJson, true);
        $data = is_array($data) ? $data : [];

        $subject = ucfirst(str_replace('_', ' ', $type));
        $lines = ["This is an automated notification about: {$subject}.", ''];
        foreach ($data as $key => $value) {
            if ($key === 'recipient_email') {
                continue; // routing data, not part of the message
            }
            if (is_scalar($value) || $value === null) {
                $lines[] = ucfirst(str_replace('_', ' ', (string) $key)) . ': ' . (string) $value;
            }
        }
        $lines[] = '';
        $lines[] = 'Please do not reply to this message.';

        return [$subject, implode("\n", $lines)];
    }
}
