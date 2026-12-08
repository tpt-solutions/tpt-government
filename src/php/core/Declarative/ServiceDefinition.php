<?php
/**
 * A service described as data (I1): fields, validation, a workflow with roles and SLAs, and notifications.
 *
 * The definition is checked when it is loaded. A definition that names an unknown field type, a state
 * that no transition reaches, a role that is not defined, or a notification for a state that does not
 * exist is refused, so a bad template fails at load time and never at a citizen's submission.
 *
 * Format: JSON (a subset of YAML). See docs/services/declarative-services.md.
 */

namespace Core\Declarative;

class ServiceDefinition
{
    public const FIELD_TYPES = ['text', 'textarea', 'email', 'number', 'date', 'select', 'checkbox'];

    /** @var array<string, mixed> */
    private array $raw;

    /**
     * @param array<string, mixed> $raw
     */
    public function __construct(array $raw)
    {
        $this->raw = $raw;
        $this->validate();
    }

    /**
     * @throws \RuntimeException when the file is missing or is not a JSON object
     * @throws \InvalidArgumentException when the definition is invalid
     */
    public static function fromFile(string $path): self
    {
        if (!is_file($path)) {
            throw new \RuntimeException("service definition not found: {$path}");
        }
        $data = json_decode((string) file_get_contents($path), true);
        if (!is_array($data)) {
            throw new \RuntimeException("service definition is not a JSON object: {$path}");
        }
        return new self($data);
    }

    public function id(): string
    {
        return (string) $this->raw['id'];
    }

    public function name(): string
    {
        return (string) $this->raw['name'];
    }

    /** @return array<int, array<string, mixed>> */
    public function fields(): array
    {
        return $this->raw['fields'];
    }

    public function initialState(): string
    {
        return (string) $this->raw['workflow']['initial'];
    }

    /** @return string[] */
    public function states(): array
    {
        return array_keys($this->raw['workflow']['states']);
    }

    /**
     * Whether the transition is in the workflow at all.
     */
    public function allows(string $from, string $to): bool
    {
        return in_array($to, $this->raw['workflow']['transitions'][$from] ?? [], true);
    }

    /**
     * Roles that may move a case along a transition. An empty list means any signed-in staff member.
     *
     * @return string[]
     */
    public function rolesFor(string $from, string $to): array
    {
        return $this->raw['workflow']['transitions_roles']["{$from}>{$to}"] ?? [];
    }

    /** Whether moving a case into this state needs a written reason (for example, a refusal). */
    public function requiresReason(string $state): bool
    {
        return (bool) ($this->raw['workflow']['states'][$state]['requires_reason'] ?? false);
    }

    /** SLA in days for a state, or null when none is set. */
    public function slaDays(string $state): ?int
    {
        $sla = $this->raw['workflow']['states'][$state]['sla_days'] ?? null;
        return $sla === null ? null : (int) $sla;
    }

    /**
     * @return array{subject: string, body: string}|null the notification to send on entering a state
     */
    public function notificationFor(string $state): ?array
    {
        return $this->raw['notifications'][$state] ?? null;
    }

    /** @return array<string, mixed> */
    public function raw(): array
    {
        return $this->raw;
    }

    private function validate(): void
    {
        foreach (['id', 'name', 'fields', 'workflow'] as $key) {
            if (!array_key_exists($key, $this->raw)) {
                throw new \InvalidArgumentException("service definition is missing '{$key}'");
            }
        }
        if (!preg_match('/^[a-z][a-z0-9_]{2,40}$/', (string) $this->raw['id'])) {
            throw new \InvalidArgumentException("service id must be lower_snake_case, 3 to 41 characters");
        }

        $this->validateFields();
        $this->validateWorkflow();
        $this->validateNotifications();
    }

    private function validateFields(): void
    {
        if (!is_array($this->raw['fields']) || $this->raw['fields'] === []) {
            throw new \InvalidArgumentException('a service needs at least one field');
        }
        $names = [];
        foreach ($this->raw['fields'] as $field) {
            $name = $field['name'] ?? '';
            if (!preg_match('/^[a-z][a-z0-9_]*$/', (string) $name)) {
                throw new \InvalidArgumentException("field name '{$name}' must be lower_snake_case");
            }
            if (isset($names[$name])) {
                throw new \InvalidArgumentException("field '{$name}' is defined twice");
            }
            $names[$name] = true;

            $type = $field['type'] ?? '';
            if (!in_array($type, self::FIELD_TYPES, true)) {
                throw new \InvalidArgumentException("field '{$name}' has unknown type '{$type}'");
            }
            if (($field['label'] ?? '') === '') {
                throw new \InvalidArgumentException("field '{$name}' needs a label");
            }
            if ($type === 'select' && empty($field['options'])) {
                throw new \InvalidArgumentException("select field '{$name}' needs options");
            }
        }
    }

    private function validateWorkflow(): void
    {
        $workflow = $this->raw['workflow'];
        $states = $workflow['states'] ?? [];
        if (!is_array($states) || $states === []) {
            throw new \InvalidArgumentException('the workflow needs states');
        }
        $initial = $workflow['initial'] ?? '';
        if (!isset($states[$initial])) {
            throw new \InvalidArgumentException("initial state '{$initial}' is not a state");
        }

        $transitions = $workflow['transitions'] ?? [];
        $reached = [$initial => true];
        foreach ($transitions as $from => $targets) {
            if (!isset($states[$from])) {
                throw new \InvalidArgumentException("transition from unknown state '{$from}'");
            }
            foreach ($targets as $to) {
                if (!isset($states[$to])) {
                    throw new \InvalidArgumentException("transition to unknown state '{$to}'");
                }
                $reached[$to] = true;
            }
        }
        foreach (array_keys($states) as $state) {
            if (!isset($reached[$state])) {
                throw new \InvalidArgumentException("state '{$state}' cannot be reached from '{$initial}'");
            }
        }

        $roles = array_keys($workflow['roles'] ?? []);
        foreach (($workflow['transitions_roles'] ?? []) as $key => $allowed) {
            if (!preg_match('/^(.+)>(.+)$/', (string) $key, $m) || !isset($states[$m[1]], $states[$m[2]])) {
                throw new \InvalidArgumentException("role rule '{$key}' does not name a transition");
            }
            if (!$this->transitionExists($transitions, $m[1], $m[2])) {
                throw new \InvalidArgumentException("role rule '{$key}' is not a transition in the workflow");
            }
            foreach ($allowed as $role) {
                if (!in_array($role, $roles, true)) {
                    throw new \InvalidArgumentException("role '{$role}' is not defined under workflow.roles");
                }
            }
        }
    }

    private function validateNotifications(): void
    {
        $states = array_keys($this->raw['workflow']['states']);
        foreach (($this->raw['notifications'] ?? []) as $state => $message) {
            if (!in_array($state, $states, true)) {
                throw new \InvalidArgumentException("notification for unknown state '{$state}'");
            }
            if (($message['subject'] ?? '') === '' || ($message['body'] ?? '') === '') {
                throw new \InvalidArgumentException("notification for '{$state}' needs a subject and a body");
            }
        }
    }

    /**
     * @param array<string, string[]> $transitions
     */
    private function transitionExists(array $transitions, string $from, string $to): bool
    {
        return in_array($to, $transitions[$from] ?? [], true);
    }
}
