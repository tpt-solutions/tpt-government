<?php
/**
 * Synthetic data for demos, tests and training (I10).
 *
 * Every value is fake and clearly marked: names are drawn from short lists, emails use the
 * reserved example.test domain, phone numbers use the fictional 555-01xx range, and plates and
 * addresses are not real. Output depends only on the seed, so the same seed produces byte-identical
 * data on every run and machine. Randomness comes from hashing the seed with a counter, not from
 * PHP's global random state.
 */

namespace Core\Synthetic;

class DemoDataGenerator
{
    private const FIRST_NAMES = [
        'Aroha', 'Ben', 'Carla', 'Dev', 'Eli', 'Farah', 'Gus', 'Hana', 'Ivan', 'Jun',
        'Kiri', 'Leo', 'Maya', 'Nico', 'Olu', 'Pania', 'Quinn', 'Rosa', 'Sami', 'Tane',
    ];
    private const LAST_NAMES = [
        'Archer', 'Blake', 'Chen', 'Dunn', 'Ellis', 'Fox', 'Grant', 'Hale', 'Iles', 'Jones',
        'Khan', 'Lowe', 'Marsh', 'Nash', 'Ortiz', 'Park', 'Reid', 'Shaw', 'Tate', 'Vance',
    ];
    private const STREETS = ['Demo Street', 'Sample Road', 'Example Avenue', 'Test Terrace', 'Placeholder Lane'];
    private const PROJECT_TYPES = ['addition', 'renovation', 'deck', 'fence', 'pool', 'new_construction', 'signage'];
    private const PROPERTY_TYPES = ['residential', 'commercial'];
    /** Violation codes and labels that exist in TrafficParkingModule. Checked by the generator test. */
    public const VIOLATION_TYPES = [
        'SPD001' => 'Speeding (1-10 mph over limit)',
        'SPD002' => 'Speeding (11-20 mph over limit)',
    ];

    private SeededRandom $random;

    public function __construct(int $seed)
    {
        $this->random = new SeededRandom($seed);
    }

    /**
     * @return array{
     *     citizens: array<int, array{key: int, name: string, email: string, phone: string}>,
     *     applications: array<int, array<string, mixed>>,
     *     tickets: array<int, array<string, mixed>>
     * }
     */
    public function generate(int $citizenCount, int $applicationCount, int $ticketCount): array
    {
        if ($citizenCount < 1 || $applicationCount < 0 || $ticketCount < 0) {
            throw new \InvalidArgumentException('counts must be positive (citizens) or zero or more');
        }

        $citizens = [];
        for ($i = 1; $i <= $citizenCount; $i++) {
            $first = $this->pick(self::FIRST_NAMES);
            $last = $this->pick(self::LAST_NAMES);
            $citizens[] = [
                'key' => $i,
                'name' => "{$first} {$last}",
                'email' => sprintf('citizen%02d@example.test', $i),
                'phone' => sprintf('+1 555 01%02d', $i),
            ];
        }

        $applications = [];
        for ($i = 1; $i <= $applicationCount; $i++) {
            $owner = $citizens[$this->int(0, $citizenCount - 1)];
            $applications[] = [
                'project_name' => 'Demo project ' . $i,
                'project_type' => $this->pick(self::PROJECT_TYPES),
                'property_address' => $this->int(1, 99) . ' ' . $this->pick(self::STREETS),
                'property_type' => $this->pick(self::PROPERTY_TYPES),
                'building_consent_type' => 'full',
                'estimated_cost' => (float) $this->int(5, 400) * 1000.0,
                'floor_area' => (float) $this->int(20, 300),
                'storeys' => $this->int(1, 2),
                'owner_key' => $owner['key'],
            ];
        }

        $tickets = [];
        for ($i = 1; $i <= $ticketCount; $i++) {
            $owner = $citizens[$this->int(0, $citizenCount - 1)];
            $code = $this->pick(array_keys(self::VIOLATION_TYPES));
            $tickets[] = [
                'license_plate' => 'ZZ' . sprintf('%04d', $this->int(0, 9999)),
                'vehicle_make' => 'DemoMake',
                'vehicle_model' => 'Sample',
                'vehicle_year' => $this->int(2005, 2025),
                'violation_code' => $code,
                'violation_type' => self::VIOLATION_TYPES[$code],
                'location' => $this->int(1, 99) . ' ' . $this->pick(self::STREETS),
                'date_time' => sprintf('2026-%02d-%02d 10:%02d:00', $this->int(1, 12), $this->int(1, 28), $this->int(0, 59)),
                'officer_name' => 'Demo Officer ' . $this->int(1, 20),
                'owner_key' => $owner['key'],
                'owner_email' => $owner['email'],
            ];
        }

        return ['citizens' => $citizens, 'applications' => $applications, 'tickets' => $tickets];
    }

    /** @param string[] $items */
    private function pick(array $items): string
    {
        return $items[$this->int(0, count($items) - 1)];
    }

    private function int(int $min, int $max): int
    {
        return $this->random->int($min, $max);
    }
}
