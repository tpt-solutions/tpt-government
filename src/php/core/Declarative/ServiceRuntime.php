<?php
/**
 * Runs declared services (I1): stores cases, checks submissions against the field rules, moves cases
 * through the workflow, and records every change.
 *
 * Each step (submit, or move) runs in one transaction with its audit event and its notification, so
 * a failure leaves no half-done case. Notifications are queued in the outbox; nothing is sent here.
 */

namespace Core\Declarative;

use Core\Database;
use Core\NotificationOutbox;

class ServiceRuntime
{
    private Database $db;
    private NotificationOutbox $outbox;

    public function __construct(?Database $db = null, ?NotificationOutbox $outbox = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->outbox = $outbox ?? new NotificationOutbox($this->db);
    }

    /**
     * Validate the input against the definition's fields. Returns the cleaned values.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     * @throws \InvalidArgumentException with the list of problems in the message and in errors()
     */
    public function validate(ServiceDefinition $definition, array $input): array
    {
        $clean = [];
        $errors = [];
        foreach ($definition->fields() as $field) {
            $name = $field['name'];
            $value = $input[$name] ?? null;
            $present = $value !== null && $value !== '';

            if (($field['required'] ?? false) && !$present) {
                $errors[$name] = "{$field['label']} is required";
                continue;
            }
            if (!$present) {
                $clean[$name] = null;
                continue;
            }

            $problem = $this->checkValue($field, $value);
            if ($problem !== null) {
                $errors[$name] = $problem;
                continue;
            }
            $clean[$name] = $this->normalise($field, $value);
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        return $clean;
    }

    /**
     * Start a case in the initial state.
     *
     * @param array<string, mixed> $input
     * @return array{case_ref: string, state: string}
     */
    public function submit(ServiceDefinition $definition, array $input, int $actorId): array
    {
        $data = $this->validate($definition, $input);
        $caseRef = strtoupper($definition->id()) . '-' . strtoupper(bin2hex(random_bytes(4)));
        $state = $definition->initialState();
        $now = date('Y-m-d H:i:s');

        $this->transaction(function () use ($definition, $caseRef, $state, $data, $actorId, $now) {
            $this->db->insert('service_cases', [
                'case_ref' => $caseRef,
                'service_id' => $definition->id(),
                'state' => $state,
                'data_json' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_by' => $actorId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->recordEvent($caseRef, null, $state, $actorId, '', $now);
            $this->queueNotification($definition, $caseRef, $state, $data, $actorId);
        });

        return ['case_ref' => $caseRef, 'state' => $state];
    }

    /**
     * Move a case along a transition. Refused unless the workflow allows it and the actor holds a role
     * the transition requires.
     *
     * @param string[] $actorRoles
     */
    public function move(
        ServiceDefinition $definition,
        string $caseRef,
        string $to,
        int $actorId,
        array $actorRoles,
        string $reason = ''
    ): void {
        $case = $this->find($caseRef);
        if ($case === null || $case['service_id'] !== $definition->id()) {
            throw new \RuntimeException("case {$caseRef} is not a {$definition->id()} case");
        }
        $from = (string) $case['state'];

        if (!$definition->allows($from, $to)) {
            throw new \RuntimeException("'{$from}' cannot move to '{$to}' in this workflow");
        }
        $required = $definition->rolesFor($from, $to);
        if ($required !== [] && array_intersect($required, $actorRoles) === []) {
            throw new \RuntimeException("moving to '{$to}' needs one of: " . implode(', ', $required));
        }
        if ($definition->requiresReason($to) && trim($reason) === '') {
            throw new \InvalidArgumentException("a reason is needed to move a case to '{$to}'");
        }

        $now = date('Y-m-d H:i:s');
        $this->transaction(function () use ($definition, $caseRef, $from, $to, $actorId, $reason, $now, $case) {
            // the WHERE on the old state means a concurrent move cannot be applied twice
            $stmt = $this->db->query(
                'UPDATE service_cases SET state = ?, updated_at = ? WHERE case_ref = ? AND state = ?',
                [$to, $now, $caseRef, $from]
            );
            if ($stmt->rowCount() !== 1) {
                throw new \RuntimeException("case {$caseRef} changed while it was being moved; try again");
            }
            $this->recordEvent($caseRef, $from, $to, $actorId, $reason, $now);
            $data = json_decode((string) $case['data_json'], true) ?: [];
            $this->queueNotification($definition, $caseRef, $to, $data, $actorId);
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $caseRef): ?array
    {
        return $this->db->selectOne('SELECT * FROM service_cases WHERE case_ref = ?', [$caseRef]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function events(string $caseRef): array
    {
        return $this->db->select(
            'SELECT from_state, to_state, actor_id, reason, occurred_at FROM service_case_events WHERE case_ref = ? ORDER BY id',
            [$caseRef]
        );
    }

    /**
     * @param array<string, mixed> $field
     */
    private function checkValue(array $field, mixed $value): ?string
    {
        $label = (string) $field['label'];
        switch ($field['type']) {
            case 'email':
                return filter_var((string) $value, FILTER_VALIDATE_EMAIL) === false ? "{$label} must be an email address" : null;
            case 'number':
                if (!is_numeric($value)) {
                    return "{$label} must be a number";
                }
                $number = (float) $value;
                if (isset($field['min']) && $number < (float) $field['min']) {
                    return "{$label} must be at least {$field['min']}";
                }
                if (isset($field['max']) && $number > (float) $field['max']) {
                    return "{$label} must be at most {$field['max']}";
                }
                return null;
            case 'date':
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);
                return ($date === false || $date->format('Y-m-d') !== (string) $value) ? "{$label} must be a date (YYYY-MM-DD)" : null;
            case 'select':
                return in_array((string) $value, array_map('strval', $field['options']), true) ? null : "{$label} is not one of the options";
            case 'checkbox':
                return in_array($value, [true, false, 1, 0, '1', '0', 'true', 'false'], true) ? null : "{$label} must be yes or no";
            case 'text':
            case 'textarea':
                $length = mb_strlen((string) $value);
                if (isset($field['max_length']) && $length > (int) $field['max_length']) {
                    return "{$label} must be at most {$field['max_length']} characters";
                }
                return null;
        }
        return null;
    }

    /**
     * @param array<string, mixed> $field
     */
    private function normalise(array $field, mixed $value): mixed
    {
        return match ($field['type']) {
            'number' => $value + 0,
            'checkbox' => in_array($value, [true, 1, '1', 'true'], true),
            default => is_string($value) ? trim($value) : $value,
        };
    }

    private function recordEvent(string $caseRef, ?string $from, string $to, int $actorId, string $reason, string $at): void
    {
        $this->db->insert('service_case_events', [
            'case_ref' => $caseRef,
            'from_state' => $from,
            'to_state' => $to,
            'actor_id' => $actorId,
            'reason' => $reason,
            'occurred_at' => $at,
        ]);
    }

    /**
     * Queue the message for entering a state, if the definition has one. The recipient is the email
     * given on the form, when there is one. Without an address the row is still queued, so it is not lost.
     *
     * @param array<string, mixed> $data
     */
    private function queueNotification(ServiceDefinition $definition, string $caseRef, string $state, array $data, int $actorId): void
    {
        $message = $definition->notificationFor($state);
        if ($message === null) {
            return;
        }
        $replace = ['{case_ref}' => $caseRef, '{service}' => $definition->name(), '{state}' => $state];
        $this->outbox->enqueue(
            "{$definition->id()}.{$state}",
            'declarative_service',
            null,
            [
                'case_ref' => $caseRef,
                'recipient_email' => isset($data['email']) && is_string($data['email']) ? $data['email'] : null,
                'subject' => strtr($message['subject'], $replace),
                'body' => strtr($message['body'], $replace),
                'actor_id' => $actorId,
            ]
        );
    }

    private function transaction(callable $work): void
    {
        $owns = !$this->db->inTransaction();
        if ($owns) {
            $this->db->beginTransaction();
        }
        try {
            $work();
            if ($owns) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($owns && $this->db->inTransaction()) {
                $this->db->rollback();
            }
            throw $e;
        }
    }
}
