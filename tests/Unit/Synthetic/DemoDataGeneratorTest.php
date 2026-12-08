<?php
/**
 * Unit tests for Core\Synthetic (I10): repeatable, clearly fake data.
 */

namespace TPT\Tests\Unit\Synthetic;

use Core\Synthetic\DemoDataGenerator;
use Core\Synthetic\SeededRandom;
use PHPUnit\Framework\TestCase;

class DemoDataGeneratorTest extends TestCase
{
    public function testSameSeedGivesIdenticalData(): void
    {
        $a = json_encode((new DemoDataGenerator(42))->generate(10, 12, 15));
        $b = json_encode((new DemoDataGenerator(42))->generate(10, 12, 15));
        $this->assertSame($a, $b);
    }

    public function testDifferentSeedsGiveDifferentData(): void
    {
        $a = json_encode((new DemoDataGenerator(42))->generate(10, 12, 15));
        $b = json_encode((new DemoDataGenerator(43))->generate(10, 12, 15));
        $this->assertNotSame($a, $b);
    }

    public function testRandomSequenceIsStableAcrossInstances(): void
    {
        $first = [];
        $r = new SeededRandom(7);
        for ($i = 0; $i < 5; $i++) {
            $first[] = $r->int(1, 1000);
        }
        $again = [];
        $r = new SeededRandom(7);
        for ($i = 0; $i < 5; $i++) {
            $again[] = $r->int(1, 1000);
        }
        $this->assertSame($first, $again);
        foreach ($first as $value) {
            $this->assertGreaterThanOrEqual(1, $value);
            $this->assertLessThanOrEqual(1000, $value);
        }
    }

    public function testEveryPersonalValueIsClearlyFake(): void
    {
        $data = (new DemoDataGenerator(99))->generate(20, 20, 20);

        foreach ($data['citizens'] as $citizen) {
            $this->assertStringEndsWith('@example.test', $citizen['email']);
            $this->assertStringStartsWith('+1 555 01', $citizen['phone']);
        }
        foreach ($data['tickets'] as $ticket) {
            $this->assertStringEndsWith('@example.test', $ticket['owner_email']);
            $this->assertStringStartsWith('ZZ', $ticket['license_plate']);
        }
    }

    public function testEveryReferenceResolvesToACitizen(): void
    {
        $data = (new DemoDataGenerator(5))->generate(4, 10, 10);
        $keys = array_column($data['citizens'], 'key');

        foreach (array_merge($data['applications'], $data['tickets']) as $row) {
            $this->assertContains($row['owner_key'], $keys);
        }
    }

    public function testViolationCodesExistInTheTrafficModule(): void
    {
        $source = file_get_contents(APP_ROOT . '/src/php/modules/TrafficParking/TrafficParkingModule.php');
        foreach (DemoDataGenerator::VIOLATION_TYPES as $code => $label) {
            $this->assertStringContainsString("'{$code}' => [", (string) $source, "{$code} is not a known violation code");
            $this->assertStringContainsString("'description' => '{$label}'", (string) $source, "{$code} label differs from the module");
        }
    }

    public function testRejectsInvalidCounts(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new DemoDataGenerator(1))->generate(0, 1, 1);
    }
}
