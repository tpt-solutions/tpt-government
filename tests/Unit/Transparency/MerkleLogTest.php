<?php
/**
 * Unit tests for Core\Transparency\MerkleLog (I4).
 */

namespace TPT\Tests\Unit\Transparency;

use Core\Transparency\MerkleLog;
use PHPUnit\Framework\TestCase;

class MerkleLogTest extends TestCase
{
    /** @return array<int, array<string, mixed>> */
    private function records(int $n): array
    {
        $records = [];
        for ($i = 1; $i <= $n; $i++) {
            $records[] = [
                'service' => 'building_consent',
                'day' => '2026-12-08',
                'decisions' => ['approved' => $i, 'refused' => $i % 3],
                'median_days' => 10 + $i,
            ];
        }
        return $records;
    }

    public function testEveryRecordVerifiesForTreesOfEverySmallSize(): void
    {
        // sizes 1 to 9 cover odd levels at every depth
        for ($n = 1; $n <= 9; $n++) {
            $records = $this->records($n);
            $tree = MerkleLog::build($records);
            $this->assertSame($n, $tree['count']);
            foreach ($records as $i => $record) {
                $proof = MerkleLog::proof($tree, $i);
                $this->assertTrue(
                    MerkleLog::verify($record, $proof, $tree['root']),
                    "record {$i} of {$n} did not verify"
                );
            }
        }
    }

    public function testTamperedRecordFailsToVerify(): void
    {
        $records = $this->records(5);
        $tree = MerkleLog::build($records);
        $proof = MerkleLog::proof($tree, 2);

        $tampered = $records[2];
        $tampered['decisions']['approved'] = 999;

        $this->assertFalse(MerkleLog::verify($tampered, $proof, $tree['root']));
    }

    public function testProofForAnotherRecordFails(): void
    {
        $records = $this->records(4);
        $tree = MerkleLog::build($records);

        $this->assertFalse(MerkleLog::verify($records[1], MerkleLog::proof($tree, 0), $tree['root']));
    }

    public function testWrongRootFails(): void
    {
        $records = $this->records(3);
        $tree = MerkleLog::build($records);
        $otherRoot = MerkleLog::build($this->records(2))['root'];

        $this->assertFalse(MerkleLog::verify($records[0], MerkleLog::proof($tree, 0), $otherRoot));
    }

    public function testMalformedProofFails(): void
    {
        $records = $this->records(3);
        $tree = MerkleLog::build($records);

        $this->assertFalse(MerkleLog::verify($records[0], [['hash' => 'abc', 'side' => 'up']], $tree['root']));
        $this->assertFalse(MerkleLog::verify($records[0], [['side' => 'left']], $tree['root']));
    }

    public function testKeyOrderDoesNotChangeTheHash(): void
    {
        $a = ['service' => 'x', 'count' => 3];
        $b = ['count' => 3, 'service' => 'x'];

        $this->assertSame(MerkleLog::canonicalize($a), MerkleLog::canonicalize($b));
    }

    public function testPersonalDataKeysAreRefusedAtAnyDepth(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MerkleLog::canonicalize(['summary' => ['applicant' => ['email' => 'a@example.test']]]);
    }

    public function testPersonalDataKeyIsRefusedInsideBuild(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MerkleLog::build([['count' => 1, 'owner_email' => 'x@example.test']]);
    }

    public function testEmptyDayHasAStableRoot(): void
    {
        $tree = MerkleLog::build([]);
        $this->assertSame(0, $tree['count']);
        $this->assertSame(hash('sha256', ''), $tree['root']);
    }

    public function testProofForMissingIndexThrows(): void
    {
        $tree = MerkleLog::build($this->records(2));
        $this->expectException(\OutOfRangeException::class);
        MerkleLog::proof($tree, 5);
    }

    public function testLeafCannotBeReplayedAsInteriorNode(): void
    {
        // Domain separation: a two-record tree's root must not equal the hash of the concatenated leaves.
        $records = $this->records(2);
        $tree = MerkleLog::build($records);
        $forged = hash('sha256', $tree['leaves'][0] . $tree['leaves'][1]);

        $this->assertNotSame($forged, $tree['root']);
    }
}
