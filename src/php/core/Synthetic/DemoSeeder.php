<?php
/**
 * Loads generated demo data into a database through the real modules (I10 / U1).
 *
 * Going through the modules means the demo rows pass the same validation as production rows, and
 * a broken module shows up here rather than in a demo. Citizen accounts are created in the users
 * table with a random password that is never shown, so the demo citizens cannot be signed into.
 *
 * Module operations return success or failure, and the seeder reports every failure. A row that
 * failed is not counted as created.
 */

namespace Core\Synthetic;

use Modules\BuildingConsents\BuildingConsentsModule;
use Modules\TrafficParking\TrafficParkingModule;
use PDO;

class DemoSeeder
{
    /** The demo officer account. Its presence marks a database that already has demo data. */
    public const OFFICER_EMAIL = 'demo-officer@example.test';

    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Whether demo data was already loaded into this database.
     */
    public function isLoaded(): bool
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM users WHERE email = ?');
        $stmt->execute([self::OFFICER_EMAIL]);
        return (int) $stmt->fetchColumn() > 0;
    }

    /**
     * @param array{citizens: array<int, array<string, mixed>>, applications: array<int, array<string, mixed>>, tickets: array<int, array<string, mixed>>} $data
     * @return array{citizens: int, applications: int, tickets: int, errors: string[]}
     */
    public function load(array $data): array
    {
        $report = ['citizens' => 0, 'applications' => 0, 'tickets' => 0, 'errors' => []];

        $userIds = [];
        foreach ($data['citizens'] as $citizen) {
            $id = $this->citizenUserId($citizen, $report);
            if ($id !== null) {
                $userIds[$citizen['key']] = $id;
            }
        }

        $bc = new BuildingConsentsModule([]);
        foreach ($data['applications'] as $application) {
            $ownerId = $userIds[$application['owner_key']] ?? null;
            if ($ownerId === null) {
                $report['errors'][] = "application '{$application['project_name']}': owner missing";
                continue;
            }
            unset($application['owner_key']);
            $application['owner_id'] = $ownerId;
            $application['applicant_id'] = $ownerId;
            $application['documents'] = [
                'site_plan' => 'site-plan.pdf',
                'floor_plans' => 'floor-plans.pdf',
                'elevations' => 'elevations.pdf',
                'specifications' => 'specifications.pdf',
                'engineer_reports' => 'engineer-report.pdf',
                'resource_consent' => 'resource-consent.pdf',
            ];
            $result = $bc->createBuildingConsentApplication($application);
            if (($result['success'] ?? false) === true) {
                $report['applications']++;
            } else {
                $report['errors'][] = "application '{$application['project_name']}': " . json_encode($result['errors'] ?? $result['error'] ?? 'failed');
            }
        }

        // Tickets record the issuing officer. The demo gets one officer account, created like the citizens.
        $officerId = $this->citizenUserId(
            ['email' => self::OFFICER_EMAIL, 'name' => 'Demo Officer'],
            $report
        );

        $tp = new TrafficParkingModule([]);
        foreach ($data['tickets'] as $ticket) {
            unset($ticket['owner_key']);
            $ticket['officer_id'] = $officerId ?? 0;
            $ticket['evidence_photos'] = ['photo.jpg'];
            $result = $tp->createTrafficTicket($ticket);
            if (($result['success'] ?? false) === true) {
                $report['tickets']++;
            } else {
                $report['errors'][] = "ticket {$ticket['license_plate']}: " . json_encode($result['errors'] ?? $result['error'] ?? 'failed');
            }
        }

        return $report;
    }

    /**
     * Find or create the users row for a citizen.
     *
     * @param array<string, mixed> $citizen
     * @param array{citizens: int, applications: int, tickets: int, errors: string[]} $report
     */
    private function citizenUserId(array $citizen, array &$report): ?int
    {
        $existing = $this->pdo->prepare('SELECT id FROM users WHERE email = ?');
        $existing->execute([$citizen['email']]);
        $id = $existing->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO users (email, password_hash, name, role, roles, active, email_verified)
             VALUES (?, ?, ?, ?, ?, 1, 1)'
        );
        try {
            $stmt->execute([
                $citizen['email'],
                password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
                $citizen['name'],
                'user',
                json_encode(['user']),
            ]);
        } catch (\PDOException $e) {
            $report['errors'][] = "citizen {$citizen['email']}: " . $e->getMessage();
            return null;
        }
        $report['citizens']++;
        return (int) $this->pdo->lastInsertId();
    }
}
