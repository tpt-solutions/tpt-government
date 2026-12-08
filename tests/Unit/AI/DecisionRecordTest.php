<?php
/**
 * Unit tests for Core\AI\DecisionRecord (I3): no AI output changes a case without a recorded human action.
 */

namespace TPT\Tests\Unit\AI;

use Core\AI\DecisionRecord;
use Core\Database;
use PDO;
use PHPUnit\Framework\TestCase;
use TPT\Tests\Support\SqliteDatabase;

class DecisionRecordTest extends TestCase
{
    private DecisionRecord $decisions;

    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec(file_get_contents(TESTS_ROOT . '/schema/ai_decisions_sqlite.sql'));
        Database::setInstance(new SqliteDatabase($pdo));
        $this->decisions = new DecisionRecord();
    }

    protected function tearDown(): void
    {
        Database::setInstance(null);
    }

    private function propose(string $caseRef = 'BC-1'): int
    {
        return $this->decisions->propose(
            $caseRef,
            'classifier',
            '2026.12.1',
            ['text' => 'extension to a garage', 'applicant_note' => 'x'],
            ['category' => 'minor_works', 'fee_band' => 'B'],
            'Matches the minor works keywords and the fee band for garages.',
            0.82
        );
    }

    public function testProposalStoresHashNotInputAndChangesNothing(): void
    {
        $id = $this->propose();
        $row = $this->decisions->find($id);

        $this->assertSame('proposed', $row['status']);
        $this->assertSame(64, strlen($row['input_hash']));
        $this->assertStringNotContainsString('garage', (string) json_encode($row['input_hash']));
        $this->assertNull($row['decided_by']);
        $this->assertNull($row['applied_at']);
    }

    public function testCannotApplyBeforeAPersonDecides(): void
    {
        $id = $this->propose();
        $applied = false;

        $this->expectException(\RuntimeException::class);
        try {
            $this->decisions->applyToCase($id, 7, function () use (&$applied) {
                $applied = true;
            });
        } finally {
            $this->assertFalse($applied, 'applier must not run for an undecided AI output');
        }
    }

    public function testAiCannotDecideItself(): void
    {
        $id = $this->propose();
        $this->expectException(\InvalidArgumentException::class);
        $this->decisions->decide($id, 0, 'accept');
    }

    public function testAcceptedDecisionIsAppliedWithTheAiOutput(): void
    {
        $id = $this->propose();
        $this->decisions->decide($id, 7, 'accept');

        $received = null;
        $this->decisions->applyToCase($id, 7, function (array $output) use (&$received) {
            $received = $output;
        });

        $this->assertSame(['category' => 'minor_works', 'fee_band' => 'B'], $received);
        $row = $this->decisions->find($id);
        $this->assertSame(7, (int) $row['applied_by']);
        $this->assertNotNull($row['applied_at']);
    }

    public function testOverrideAppliesTheReviewersOutputNotTheAiOutput(): void
    {
        $id = $this->propose();
        $this->decisions->decide($id, 7, 'override', 'The garage is attached: this is major works.', ['category' => 'major_works', 'fee_band' => 'D']);

        $received = null;
        $this->decisions->applyToCase($id, 7, function (array $output) use (&$received) {
            $received = $output;
        });

        $this->assertSame('major_works', $received['category']);
    }

    public function testOverrideNeedsAReasonAndAnOutput(): void
    {
        $id = $this->propose();
        $this->expectException(\InvalidArgumentException::class);
        $this->decisions->decide($id, 7, 'override', '', ['category' => 'major_works']);
    }

    public function testDecidingTwiceIsRefused(): void
    {
        $id = $this->propose();
        $this->decisions->decide($id, 7, 'accept');

        $this->expectException(\RuntimeException::class);
        $this->decisions->decide($id, 8, 'override', 'changed my mind', ['category' => 'major_works']);
    }

    public function testApplyingTwiceIsRefused(): void
    {
        $id = $this->propose();
        $this->decisions->decide($id, 7, 'accept');
        $this->decisions->applyToCase($id, 7, fn() => null);

        $this->expectException(\RuntimeException::class);
        $this->decisions->applyToCase($id, 7, fn() => null);
    }

    public function testFailedChangeLeavesNoAppliedRecord(): void
    {
        $id = $this->propose();
        $this->decisions->decide($id, 7, 'accept');

        try {
            $this->decisions->applyToCase($id, 7, function () {
                throw new \RuntimeException('case update failed');
            });
            $this->fail('expected the applier failure to propagate');
        } catch (\RuntimeException $e) {
            $this->assertSame('case update failed', $e->getMessage());
        }

        $row = $this->decisions->find($id);
        $this->assertNull($row['applied_at'], 'a failed change must not be recorded as applied');
    }

    public function testAuditExportShowsEveryDecisionForTheCase(): void
    {
        $first = $this->propose('BC-9');
        $this->decisions->decide($first, 7, 'override', 'attached garage', ['category' => 'major_works']);
        $this->propose('BC-OTHER');

        $export = $this->decisions->exportForAudit('BC-9');

        $this->assertCount(1, $export);
        $this->assertSame('overridden', $export[0]['status']);
        $this->assertSame(7, $export[0]['decided_by']);
        $this->assertSame('major_works', $export[0]['final_output']['category']);
        $this->assertSame(64, strlen($export[0]['input_sha256']));
        $this->assertArrayNotHasKey('text', $export[0]);
    }

    public function testConfidenceOutsideZeroToOneIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->decisions->propose('BC-1', 'm', '1', [], [], 'why', 1.5);
    }
}
