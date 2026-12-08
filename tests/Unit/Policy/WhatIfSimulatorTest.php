<?php
/**
 * Unit tests for Core\Policy\WhatIfSimulator (I8).
 */

namespace TPT\Tests\Unit\Policy;

use Core\Policy\WhatIfSimulator;
use PHPUnit\Framework\TestCase;

class WhatIfSimulatorTest extends TestCase
{
    /** @return array<int, array<string, mixed>> */
    private function sample(): array
    {
        return [
            ['service' => 'licence', 'fee' => 100.0, 'paid' => true, 'processing_days' => 5],
            ['service' => 'licence', 'fee' => 100.0, 'paid' => true, 'processing_days' => 12],
            ['service' => 'licence', 'fee' => 100.0, 'paid' => true, 'processing_days' => 20],
            ['service' => 'licence', 'fee' => 100.0, 'paid' => false, 'processing_days' => 3],
            ['service' => 'permit', 'fee' => 50.0, 'paid' => true, 'processing_days' => 1],
        ];
    }

    public function testFeeRiseWithNoElasticityKeepsVolumeAndRaisesRevenue(): void
    {
        $r = (new WhatIfSimulator())->run($this->sample(), ['service' => 'licence', 'fee_change_percent' => 10.0]);

        $this->assertSame(4, $r['cases_in_sample'], 'only licence cases are counted');
        $this->assertEqualsWithDelta(110.0, $r['fee_after'], 0.001);
        $this->assertSame(4, (int) $r['volume_before']);
        $this->assertEqualsWithDelta(4.0, $r['volume_after'], 0.001);
        // three paid cases at 100 before; three paid at 110 after
        $this->assertEqualsWithDelta(300.0, $r['revenue_before'], 0.001);
        $this->assertEqualsWithDelta(330.0, $r['revenue_after'], 0.001);
        $this->assertEqualsWithDelta(30.0, $r['revenue_change'], 0.001);
    }

    public function testElasticityReducesVolumeAndRevenueEffect(): void
    {
        // -1.0 elasticity: a 10% rise cuts volume by 10%
        $r = (new WhatIfSimulator())->run($this->sample(), ['service' => 'licence', 'fee_change_percent' => 10.0], -1.0);

        $this->assertEqualsWithDelta(3.6, $r['volume_after'], 0.001);
        $this->assertEqualsWithDelta(297.0, $r['revenue_after'], 0.001);
        $this->assertLessThan(0.0, $r['revenue_change']);
    }

    public function testExplicitNewFeeSetsTheChange(): void
    {
        $r = (new WhatIfSimulator())->run($this->sample(), ['service' => 'licence', 'fee' => 80.0]);
        $this->assertEqualsWithDelta(-20.0, $r['fee_change_percent'], 0.001);
        $this->assertEqualsWithDelta(240.0, $r['revenue_after'], 0.001);
    }

    public function testSlaBreachesAreCountedAgainstTheTarget(): void
    {
        $r = (new WhatIfSimulator())->run($this->sample(), ['service' => 'licence', 'fee_change_percent' => 0.0, 'sla_days' => 10]);
        // against a 10-day target, the cases taking 12 and 20 days are breaches
        $this->assertSame(2, $r['sla_breaches_before']);
    }

    public function testSummaryStatesTheElasticityAssumption(): void
    {
        $sim = new WhatIfSimulator();
        $r = $sim->run($this->sample(), ['service' => 'licence', 'fee_change_percent' => 10.0, 'sla_days' => 10], -0.5);
        $summary = $sim->summary($r);

        $this->assertStringContainsString('# What-if: licence', $summary);
        $this->assertStringContainsString('elasticity of -0.50', $summary);
        $this->assertStringContainsString('not a forecast', $summary);
        $this->assertStringContainsString('Service level (10 days)', $summary);
    }

    public function testSimulatesAFeeChangeOverAHundredThousandCasesQuickly(): void
    {
        $cases = [];
        for ($i = 0; $i < 100000; $i++) {
            $cases[] = [
                'service' => 'licence',
                'fee' => 100.0,
                'paid' => $i % 4 !== 0,
                'processing_days' => $i % 30,
            ];
        }
        $start = microtime(true);
        $r = (new WhatIfSimulator())->run($cases, ['service' => 'licence', 'fee_change_percent' => 5.0, 'sla_days' => 14], -0.2);
        $elapsed = microtime(true) - $start;

        $this->assertSame(100000, $r['cases_in_sample']);
        $this->assertLessThan(60.0, $elapsed, 'acceptance: under 60 seconds');
    }

    public function testRequiresAServiceAndOneKindOfChange(): void
    {
        $sim = new WhatIfSimulator();
        $this->expectException(\InvalidArgumentException::class);
        $sim->run($this->sample(), ['service' => 'licence', 'fee' => 1.0, 'fee_change_percent' => 1.0]);
    }
}
