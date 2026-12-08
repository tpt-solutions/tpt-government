<?php
/**
 * Building Consents and Traffic and Parking against a real MySQL database.
 *
 * Runs the main flows through the modules and checks the rows that were actually stored. The
 * modules catch some write errors, so a return value alone is not evidence. Exits 1 on any failure.
 *
 * Usage (disposable database only; the name must contain 'verify' or 'test'):
 *   DB_HOST=127.0.0.1 DB_PORT=33306 DB_NAME=tpt_verify DB_USER=root DB_PASSWORD=... \
 *       php scripts/mysql-module-check.php
 *
 * Run the migrations first (php src/php/migrations/migrate.php).
 */

require dirname(__DIR__) . '/tests/bootstrap.php';

use Core\Database;
use Modules\BuildingConsents\BuildingConsentsModule;
use Modules\TrafficParking\TrafficParkingModule;

$name = getenv('DB_NAME') ?: getenv('DB_DATABASE') ?: '';
if ($name === '' || (!str_contains($name, 'verify') && !str_contains($name, 'test'))) {
    fwrite(STDERR, "Refusing to run: DB_NAME must be a disposable database whose name contains 'verify' or 'test'.\n");
    exit(2);
}

$db = Database::getInstance();
$failures = 0;
$passes = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $failures, $passes;
    if ($ok) {
        $passes++;
        echo "PASS  $label\n";
    } else {
        $failures++;
        echo "FAIL  $label" . ($detail !== '' ? " ($detail)" : '') . "\n";
    }
}

// Building Consents: application lifecycle, certificate and inspections.
$bc = new BuildingConsentsModule([]);
$application = [
    'project_name' => 'MySQL check extension', 'project_type' => 'addition',
    'property_address' => '1 Check St', 'property_type' => 'residential',
    'building_consent_type' => 'full', 'estimated_cost' => 75000.0, 'floor_area' => 45.5,
    'storeys' => 1, 'owner_id' => 1, 'applicant_id' => 1,
    'documents' => [
        'site_plan' => 'a.pdf', 'floor_plans' => 'b.pdf', 'elevations' => 'c.pdf',
        'specifications' => 'd.pdf', 'engineer_reports' => 'e.pdf', 'resource_consent' => 'f.pdf',
    ],
];

$created = $bc->createBuildingConsentApplication($application);
check('BC create returns success', ($created['success'] ?? false) === true);
$appId = $created['application_id'] ?? '';
check('BC application row stored', $db->selectOne('SELECT application_id FROM building_consent_applications WHERE application_id = ?', [$appId]) !== null);

check('BC submit', ($bc->submitBuildingConsentApplication($appId)['success'] ?? false) === true);
check('BC review', ($bc->reviewBuildingConsentApplication($appId, ['notes' => 'ok'])['success'] ?? false) === true);
$approved = $bc->approveBuildingConsentApplication($appId, ['conditions' => [], 'notes' => 'ok']);
check('BC approve returns success', ($approved['success'] ?? false) === true);

$row = $db->selectOne('SELECT status, consent_number FROM building_consent_applications WHERE application_id = ?', [$appId]);
check('BC status stored as approved', ($row['status'] ?? '') === 'approved', json_encode($row));
check('BC consent number stored', !empty($row['consent_number']));

$queued = $db->selectOne(
    "SELECT status FROM notification_outbox WHERE notification_type = 'consent_approved' AND payload LIKE ?",
    ['%' . $appId . '%']
);
check('BC approval notification queued as pending', ($queued['status'] ?? '') === 'pending', json_encode($queued));

$workflow = $db->selectOne('SELECT current_state FROM workflow_states WHERE workflow_type = ? AND instance_id = ?', ['building_consent', $appId]);
check('BC workflow stored as approved', ($workflow['current_state'] ?? '') === 'approved', json_encode($workflow));

$cert = $bc->issueBuildingCertificate($appId, 'code_compliance', [
    'conditions' => ['Annual inspection'], 'limitations' => '10 years', 'issued_by' => 1,
]);
check('BC certificate returns success', ($cert['success'] ?? false) === true, json_encode($cert));
$certRow = $db->selectOne('SELECT certificate_number, issued_by FROM building_certificates WHERE application_id = ?', [$appId]);
check('BC certificate row stored with issued_by', ($certRow['issued_by'] ?? null) == 1, json_encode($certRow));

$without = $bc->issueBuildingCertificate($appId, 'completion', []);
check('BC certificate without issued_by is refused', ($without['success'] ?? true) === false);

$insp = $bc->scheduleBuildingInspection([
    'application_id' => $appId, 'inspection_type' => 'foundation',
    'preferred_date' => '2026-12-20', 'preferred_time' => '09:00:00',
    'contact_person' => 'A', 'contact_phone' => '021',
]);
check('BC inspection scheduled', ($insp['success'] ?? false) === true, json_encode($insp));
$inspRow = $db->selectOne(
    "SELECT id FROM building_inspections WHERE application_id = ? AND inspection_type = 'foundation' ORDER BY id DESC",
    [$appId]
);
check('BC inspection row stored', $inspRow !== null);

$feeInvoice = 'CHKINV' . random_int(100000, 999999);
$db->run(
    'INSERT INTO building_fees (application_id, fee_type, amount, description, due_date, invoice_number) VALUES (?, ?, ?, ?, ?, ?)',
    [$appId, 'lodgement', 500.00, 'Lodgement fee', '2026-12-31', $feeInvoice]
);
$feePay = $bc->processFeePayment($feeInvoice, ['method' => 'card']);
check('BC fee payment refused without a provider', ($feePay['success'] ?? true) === false, json_encode($feePay));
$feeRow = $db->selectOne('SELECT status, payment_date FROM building_fees WHERE invoice_number = ?', [$feeInvoice]);
check('BC fee still unpaid after refused payment', ($feeRow['status'] ?? '') === 'unpaid' && $feeRow['payment_date'] === null, json_encode($feeRow));

// Traffic and Parking: ticket, points, payment refusal, appeal decision.
$tp = new TrafficParkingModule([]);
$plate = 'CHK' . str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
$ticket = $tp->createTrafficTicket([
    'license_plate' => $plate, 'vehicle_make' => 'Toyota', 'vehicle_model' => 'Camry', 'vehicle_year' => 2020,
    'violation_type' => 'Speeding (1-10 mph over limit)', 'violation_code' => 'SPD001', 'location' => 'Main St',
    'date_time' => '2026-11-15 14:30:00', 'officer_id' => 1, 'officer_name' => 'Officer Smith',
    'evidence_photos' => ['photo1.jpg'], 'notes' => 'check',
]);
check('TP ticket create returns success', ($ticket['success'] ?? false) === true, json_encode($ticket));
$tn = $ticket['ticket_number'] ?? '';
check('TP ticket row stored as issued', ($db->selectOne('SELECT status FROM traffic_tickets WHERE ticket_number = ?', [$tn])['status'] ?? '') === 'issued');

$points = $tp->getDriverPoints($plate);
check('TP points stored (SPD001 = 2 points)', (int) ($points['data']['total_points'] ?? 0) === 2, json_encode($points));

$parking = $tp->createParkingViolation([
    'license_plate' => $plate, 'violation_type' => 'Expired meter', 'violation_code' => 'PRK001',
    'location' => 'Main St', 'zone_type' => 'commercial', 'date_time' => '2026-11-15 09:00:00',
    'officer_id' => 1, 'evidence_photos' => ['meter.jpg'], 'notes' => 'check',
]);
check('TP parking violation create returns success', ($parking['success'] ?? false) === true, json_encode($parking));

$pay = $tp->processTicketPayment($tn, 'traffic', ['method' => 'card']);
check('TP payment refused without a provider', ($pay['success'] ?? true) === false);
check('TP ticket still unpaid after refused payment', ($db->selectOne('SELECT status FROM traffic_tickets WHERE ticket_number = ?', [$tn])['status'] ?? '') === 'issued');

$appeal = $tp->submitTicketAppeal($tn, 'traffic', [
    'appellant_name' => 'Check Driver', 'appellant_email' => 'check@example.com',
    'appellant_phone' => '021000000', 'appeal_reason' => 'Signage unclear', 'appeal_evidence' => ['sign.jpg'],
]);
check('TP appeal submitted', ($appeal['success'] ?? false) === true, json_encode($appeal));
$appealRow = $db->selectOne('SELECT id FROM ticket_appeals WHERE ticket_number = ? ORDER BY id DESC', [$tn]);
check('TP appeal row stored', $appealRow !== null);

if ($appealRow) {
    $decision = $tp->processTicketAppeal((int) $appealRow['id'], 'approved', ['decision_notes' => 'upheld', 'reviewed_by' => 1]);
    check('TP appeal decision returns success', ($decision['success'] ?? false) === true, json_encode($decision));
    $stored = $db->selectOne('SELECT status, reviewed_by FROM ticket_appeals WHERE id = ?', [$appealRow['id']]);
    check('TP appeal decision stored', ($stored['status'] ?? '') === 'approved' && (int) ($stored['reviewed_by'] ?? 0) === 1, json_encode($stored));
}

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
