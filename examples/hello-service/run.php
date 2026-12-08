<?php
/**
 * Walks the hello-service workflow in memory, with no database.
 * Usage: php examples/hello-service/run.php
 */
require __DIR__ . '/../../src/php/bootstrap/cli.php';

use Core\Declarative\ServiceDefinition;

$service = ServiceDefinition::fromFile(__DIR__ . '/service.json');
$state = $service->initialState();
echo "{$service->name()} starts in '{$state}'\n";

// Each step: [target state, role of the person making the move, reason]
$steps = [
    ['answered', 'staff', ''],
    ['withdrawn', 'staff', 'Answered by phone'],
];

foreach ($steps as [$to, $role, $reason]) {
    if (!$service->allows($state, $to)) {
        echo "Refused: '{$state}' cannot move to '{$to}'\n";
        break;
    }
    $needed = $service->rolesFor($state, $to);
    if ($needed !== [] && !in_array($role, $needed, true)) {
        echo "Refused: moving to '{$to}' needs one of: " . implode(', ', $needed) . "\n";
        break;
    }
    if ($service->requiresReason($to) && trim($reason) === '') {
        echo "Refused: a reason is needed to move to '{$to}'\n";
        break;
    }
    $state = $to;
    $note = $service->notificationFor($to);
    echo "Moved to '{$state}'. Email: " . str_replace('{case_ref}', 'HELLO-1', $note['subject'] ?? '(none)') . "\n";
}

echo "Final state: {$state}\n";
