<?php
/**
 * Unit tests for Core\Plain\PlainLanguageChecker (I2).
 */

namespace TPT\Tests\Unit\Plain;

use Core\Plain\PlainLanguageChecker;
use PHPUnit\Framework\TestCase;

class PlainLanguageCheckerTest extends TestCase
{
    public function testSyllableCountingHandlesCommonCases(): void
    {
        $this->assertSame(1, PlainLanguageChecker::syllables('cat'));
        $this->assertSame(2, PlainLanguageChecker::syllables('water'));
        $this->assertSame(1, PlainLanguageChecker::syllables('make'));      // silent e
        $this->assertSame(3, PlainLanguageChecker::syllables('utilize'));
        $this->assertSame(0, PlainLanguageChecker::syllables('123'));
    }

    public function testSimpleTextHasLowGrade(): void
    {
        $result = (new PlainLanguageChecker())->check('Apply for a permit. Pay the fee. We will reply in ten days.');
        $this->assertLessThan(5.0, $result['grade']);
        $this->assertFalse($result['too_hard']);
        $this->assertSame(3, $result['sentences']);
    }

    public function testDenseLegalTextIsFlaggedAboveThreshold(): void
    {
        $text = 'Notwithstanding the aforementioned provisions, the applicant shall ascertain that all '
            . 'documentation pursuant to the regulatory framework is furnished prior to the commencement '
            . 'of any inspection activities undertaken in accordance with applicable administrative requirements.';
        $result = (new PlainLanguageChecker(8.0))->check($text);

        $this->assertTrue($result['too_hard']);
        $this->assertGreaterThan(8.0, $result['grade']);
        $this->assertNotEmpty($result['long_sentences']);
    }

    public function testThresholdIsConfigurable(): void
    {
        $text = 'Notwithstanding the aforementioned provisions, documentation must be furnished.';
        $this->assertTrue((new PlainLanguageChecker(3.0))->check($text)['too_hard']);
        $this->assertFalse((new PlainLanguageChecker(30.0))->check($text)['too_hard']);
    }

    public function testSuggestionsAreProposedWithPositions(): void
    {
        $text = 'Please commence your application prior to the deadline.';
        $result = (new PlainLanguageChecker())->check($text);

        $this->assertCount(2, $result['suggestions']);
        $found = array_column($result['suggestions'], 'found');
        $this->assertContains('commence', $found);
        $this->assertContains('prior to', $found);
        foreach ($result['suggestions'] as $s) {
            $this->assertSame($s['found'], substr($text, $s['position'], strlen($s['found'])));
        }
    }

    public function testOverlappingSuggestionsKeepTheLongerPhrase(): void
    {
        $result = (new PlainLanguageChecker())->check('The applicant shall pay.');
        $this->assertCount(1, $result['suggestions']);
        $this->assertSame('the applicant shall', strtolower($result['suggestions'][0]['found']));
    }

    public function testNothingChangesWithoutApproval(): void
    {
        $checker = new PlainLanguageChecker();
        $text = 'Please commence your application prior to the deadline.';
        $suggestions = $checker->check($text)['suggestions'];

        $this->assertSame($text, $checker->applyApproved($text, $suggestions, []));
    }

    public function testOnlyApprovedSuggestionsAreApplied(): void
    {
        $checker = new PlainLanguageChecker();
        $text = 'Please commence your application prior to the deadline.';
        $suggestions = $checker->check($text)['suggestions'];
        $commenceId = $suggestions[0]['id'];

        $result = $checker->applyApproved($text, $suggestions, [$commenceId]);

        $this->assertSame('Please start your application prior to the deadline.', $result);
    }

    public function testApprovingAllSuggestionsRewritesTheText(): void
    {
        $checker = new PlainLanguageChecker();
        $text = 'Please commence your application prior to the deadline.';
        $suggestions = $checker->check($text)['suggestions'];
        $ids = array_column($suggestions, 'id');

        $this->assertSame('Please start your application before the deadline.', $checker->applyApproved($text, $suggestions, $ids));
    }

    public function testInvalidThresholdIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PlainLanguageChecker(0.0);
    }
}
