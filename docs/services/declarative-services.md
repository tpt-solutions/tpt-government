Written for: council staff and developers who want to add a service without writing a PHP module.

# Declarative services

A declarative service is a case-handling service described in a JSON file. The file says what the
citizen fills in, which states a case can move through, who may make each move, and what email and
SMS text is sent at each stage. `Core\Declarative` loads the file, checks it, and runs the cases.

Starter definitions live in `templates/<name>/service.json`. Each folder also has a `sample.json` that
the tests check against the definition.

## File format

The file is JSON. YAML is not read. The top level has the keys `id`, `name`, `description`, `fields`,
`workflow` and `notifications`.

```json
{
  "id": "service_request",
  "name": "Complaint or service request",
  "description": "Report a problem.",
  "fields": [
    {"name": "email", "type": "email", "label": "Email address", "required": true}
  ],
  "workflow": {
    "initial": "submitted",
    "roles": {"triage": "Customer service"},
    "states": {
      "submitted": {"label": "Received", "sla_days": 1},
      "closed_no_action": {"label": "Closed with no action", "requires_reason": true}
    },
    "transitions": {"submitted": ["closed_no_action"]},
    "transitions_roles": {"submitted>closed_no_action": ["triage"]}
  },
  "notifications": {
    "submitted": {"subject": "We have your request {case_ref}", "body": "Your reference is {case_ref}.", "sms": "Request {case_ref} received."},
    "closed_no_action": {"subject": "{case_ref} is closed", "body": "We have closed {case_ref}.", "sms": "{case_ref} closed."}
  }
}
```

### `id`

Required. Lower snake case, 3 to 41 characters. It is stored on every case as `service_id`.

### `fields`

Each field is an object with `name`, `type` and `label`. `required` is optional (default false).

| type       | Notes                                                        |
|------------|--------------------------------------------------------------|
| `text`     | Optional `max_length`.                                       |
| `textarea` | Optional `max_length`.                                       |
| `email`    | Must pass `FILTER_VALIDATE_EMAIL`.                           |
| `number`   | Optional `min` and `max`. Stored as a number.                |
| `date`     | `YYYY-MM-DD`, and a real calendar date.                      |
| `select`   | Requires `options`, a list of allowed values.                |
| `checkbox` | Stored as true or false.                                     |

Field names are lower snake case. A field named `email` is the address that notifications are sent to.

### `workflow`

- `initial`: the state a new case starts in. It must appear in `states`.
- `states`: each state has a `label`. Optional `sla_days` (a number of days the case should be dealt
  with in) and `requires_reason` (a move into this state must include a written reason).
- `transitions`: for each state, the list of states a case may move to from it.
- `transitions_roles`: for a move written `from>to`, the roles that may make it. A move with no entry
  here can be made by anyone who can reach the runtime, so add an entry for every move that needs a role.

A move that is not in `transitions` is refused, whatever the role.

### `notifications`

Keyed by state. Each entry needs `subject` and `body`. `sms` is optional but the templates include it.
Text may use `{case_ref}` and other placeholders filled from the case. A notification is queued in the
notification outbox when the case enters that state. States without an entry send nothing.

## Validation

`ServiceDefinition::fromFile()` checks the file when it is loaded and throws
`InvalidArgumentException` on the first problem it finds (`RuntimeException` if the file is missing or
is not a JSON object). Checks include a missing top-level key, a bad `id`, a field with no name, and an
unknown field type. Field input is checked separately by `ServiceRuntime::validate()`, which throws
`Core\Declarative\ValidationException` with one message per field (`errors()`).

Run the template tests after changing a definition:

```
php -d extension=pdo_sqlite vendor/bin/phpunit tests/Unit/Declarative
```

## Running a service

```php
use Core\Declarative\ServiceDefinition;
use Core\Declarative\ServiceRuntime;

$definition = ServiceDefinition::fromFile(ROOT_PATH . '/templates/service-request/service.json');
$runtime = new ServiceRuntime();

// Submit: validates the input, creates the case in the initial state and queues its notification.
$case = $runtime->submit($definition, $input, $actorId);

// Move: checks the transition exists, the actor has one of the roles, and a reason if required.
$runtime->move($definition, $case['case_ref'], 'in_progress', $actorId, ['triage']);
$runtime->move($definition, $case['case_ref'], 'closed_no_action', $actorId, ['triage'], 'Duplicate of CASE-1');

$runtime->find($case['case_ref']);
$runtime->events($case['case_ref']); // every state change, in order
```

Each move runs in a transaction. The update is guarded by the state the case was in when it was read,
so two staff members cannot both move the same case from the same state.

## Storage

Two tables, created by `src/php/migrations/declarative_services_schema.sql`:

- `service_cases`: one row per case, with the submitted data as JSON.
- `service_case_events`: the audit trail of submit and move events. The submit event has an empty reason.

## Limits

- Only JSON is read. YAML is not supported until a YAML parser is added to the project (see the
  open decision on `symfony/yaml` in `todo.md`).
- Definitions cannot run code. A rule that needs a calculation (for example a fee) still needs a module.
- A case's state is stored as text. Removing a state from the file while cases are in it leaves those
  cases stuck; keep the state until none are left in it.
