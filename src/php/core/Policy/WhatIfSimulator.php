<?php
/**
 * Policy what-if simulator (I8).
 *
 * Before a fee changes, runs the change against past cases (anonymised: no names or identifiers)
 * and reports the effect on volume, revenue and service-level breaches, as a one-page summary.
 *
 * The volume effect is an assumption, not a forecast. The caller states a price elasticity
 * (for example -0.3 means a 10% fee rise cuts volume by 3%), and the summary says so.
 */

namespace Core\Policy;

class WhatIfSimulator
{
    /**
     * @param array<int, array{service: string, fee: float, paid: bool, processing_days: int}> $cases
     *        past cases, one row each. Only these fields are read.
     * @param array{service: string, fee?: float, fee_change_percent?: float, sla_days?: int} $change
     * @param float $elasticity price elasticity of demand (usually negative); 0 means volume is unchanged
     * @return array<string, mixed>
     */
    public function run(array $cases, array $change, float $elasticity = 0.0): array
    {
        $service = $change['service'] ?? '';
        if ($service === '') {
            throw new \InvalidArgumentException('the change must name a service');
        }
        if (isset($change['fee']) && isset($change['fee_change_percent'])) {
            throw new \InvalidArgumentException('give a new fee or a percentage change, not both');
        }

        $sla = $change['sla_days'] ?? null;
        $relevant = array_values(array_filter($cases, fn(array $c) => ($c['service'] ?? '') === $service));

        $currentFee = $this->currentFee($relevant);
        $newFee = $this->newFee($currentFee, $change);
        $changePercent = $currentFee > 0.0 ? (($newFee - $currentFee) / $currentFee) * 100.0 : 0.0;

        $volumeBefore = count($relevant);
        $volumeFactor = max(0.0, 1.0 + $elasticity * ($changePercent / 100.0));
        $volumeAfter = $volumeBefore * $volumeFactor;

        $paidBefore = 0;
        $paidAfter = 0;
        $breachesBefore = 0;
        $breachesAfter = 0;
        $slaAfterDays = $sla;
        foreach ($relevant as $case) {
            $days = (int) ($case['processing_days'] ?? 0);
            if (!empty($case['paid'])) {
                $paidBefore++;
            }
            if ($sla !== null && $days > $sla) {
                $breachesBefore++;
            }
        }
        // Volume after the change, counted in proportion to the sample.
        $paidShare = $volumeBefore > 0 ? $paidBefore / $volumeBefore : 0.0;
        $paidAfter = $paidShare * $volumeAfter;
        $breachShare = $volumeBefore > 0 ? $breachesBefore / $volumeBefore : 0.0;
        $breachesAfter = $breachShare * $volumeAfter;

        $revenueBefore = $paidBefore * $currentFee;
        $revenueAfter = $paidAfter * $newFee;

        return [
            'service' => $service,
            'cases_in_sample' => $volumeBefore,
            'fee_before' => round($currentFee, 2),
            'fee_after' => round($newFee, 2),
            'fee_change_percent' => round($changePercent, 2),
            'elasticity_assumed' => $elasticity,
            'volume_before' => $volumeBefore,
            'volume_after' => round($volumeAfter, 1),
            'revenue_before' => round($revenueBefore, 2),
            'revenue_after' => round($revenueAfter, 2),
            'revenue_change' => round($revenueAfter - $revenueBefore, 2),
            'sla_days' => $slaAfterDays,
            'sla_breaches_before' => $breachesBefore,
            'sla_breaches_after' => round($breachesAfter, 1),
        ];
    }

    /**
     * One-page summary of a run, in plain language.
     *
     * @param array<string, mixed> $result from run()
     */
    public function summary(array $result): string
    {
        $direction = $result['revenue_change'] >= 0 ? 'rise' : 'fall';
        $lines = [
            "# What-if: {$result['service']}",
            '',
            sprintf('Fee: %.2f now, %.2f proposed (%+.1f%%).', $result['fee_before'], $result['fee_after'], $result['fee_change_percent']),
            sprintf(
                'Volume: %d cases in the sample now; about %.1f after the change, assuming an elasticity of %.2f.',
                $result['volume_before'],
                $result['volume_after'],
                $result['elasticity_assumed']
            ),
            sprintf(
                'Revenue: %.2f now, %.2f after (a %s of %.2f).',
                $result['revenue_before'],
                $result['revenue_after'],
                $direction,
                abs($result['revenue_change'])
            ),
        ];
        if ($result['sla_days'] !== null) {
            $lines[] = sprintf(
                'Service level (%d days): %d breaches now; about %.1f after the change.',
                $result['sla_days'],
                $result['sla_breaches_before'],
                $result['sla_breaches_after']
            );
        }
        $lines[] = '';
        $lines[] = 'This is a simulation on past cases. Volume after the change is an assumption, not a forecast.';
        return implode("\n", $lines) . "\n";
    }

    /**
     * @param array<int, array<string, mixed>> $relevant
     */
    private function currentFee(array $relevant): float
    {
        if ($relevant === []) {
            return 0.0;
        }
        $total = 0.0;
        foreach ($relevant as $case) {
            $total += (float) ($case['fee'] ?? 0.0);
        }
        return $total / count($relevant);
    }

    /**
     * @param array<string, mixed> $change
     */
    private function newFee(float $currentFee, array $change): float
    {
        if (isset($change['fee'])) {
            return max(0.0, (float) $change['fee']);
        }
        if (isset($change['fee_change_percent'])) {
            return max(0.0, $currentFee * (1.0 + ((float) $change['fee_change_percent']) / 100.0));
        }
        return $currentFee;
    }
}
