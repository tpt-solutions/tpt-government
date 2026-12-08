<?php
/**
 * Plain-language checker for form labels, help text and outgoing letters (I2).
 *
 * It reports the Flesch-Kincaid grade level of a text, flags text above a configurable
 * grade, and flags unclear wording with a suggested rewrite. It never changes text
 * by itself: applyApproved() changes only the suggestions a person has approved.
 */

namespace Core\Plain;

class PlainLanguageChecker
{
    /**
     * Unclear phrases and their plain alternatives. Matched as whole words, case-insensitive.
     *
     * @var array<string, string>
     */
    public const SUGGESTIONS = [
        'utilize' => 'use',
        'utilise' => 'use',
        'commence' => 'start',
        'terminate' => 'end',
        'ascertain' => 'find out',
        'endeavour' => 'try',
        'endeavor' => 'try',
        'prior to' => 'before',
        'subsequent to' => 'after',
        'in the event that' => 'if',
        'in accordance with' => 'under',
        'pursuant to' => 'under',
        'with regard to' => 'about',
        'in order to' => 'to',
        'a sufficient number of' => 'enough',
        'at this point in time' => 'now',
        'herein' => 'in this document',
        'hereby' => '',
        'aforementioned' => 'named above',
        'notwithstanding' => 'despite',
        'the applicant shall' => 'you must',
        'shall' => 'must',
    ];

    public const DEFAULT_MAX_GRADE = 8.0;
    public const DEFAULT_MAX_SENTENCE_WORDS = 25;

    private float $maxGrade;
    private int $maxSentenceWords;

    public function __construct(float $maxGrade = self::DEFAULT_MAX_GRADE, int $maxSentenceWords = self::DEFAULT_MAX_SENTENCE_WORDS)
    {
        if ($maxGrade <= 0) {
            throw new \InvalidArgumentException('maxGrade must be positive');
        }
        $this->maxGrade = $maxGrade;
        $this->maxSentenceWords = $maxSentenceWords;
    }

    /**
     * Check one text.
     *
     * @return array{
     *     grade: float,
     *     words: int,
     *     sentences: int,
     *     too_hard: bool,
     *     long_sentences: string[],
     *     suggestions: array<int, array{id: int, found: string, replace: string, position: int}>
     * }
     */
    public function check(string $text): array
    {
        $sentences = $this->sentences($text);
        $words = $this->words($text);
        $wordCount = count($words);
        $sentenceCount = max(1, count($sentences));

        $grade = $this->fleschKincaidGrade($words, $sentenceCount);

        $longSentences = [];
        foreach ($sentences as $sentence) {
            if (count($this->words($sentence)) > $this->maxSentenceWords) {
                $longSentences[] = $sentence;
            }
        }

        return [
            'grade' => round($grade, 1),
            'words' => $wordCount,
            'sentences' => count($sentences),
            'too_hard' => $grade > $this->maxGrade,
            'long_sentences' => $longSentences,
            'suggestions' => $this->suggestions($text),
        ];
    }

    /**
     * Apply only the suggestions whose ids the reviewer approved. Anything else stays as written.
     *
     * @param array<int, array{id: int, found: string, replace: string, position: int}> $suggestions
     * @param int[] $approvedIds
     */
    public function applyApproved(string $text, array $suggestions, array $approvedIds): string
    {
        $approved = array_flip(array_map('intval', $approvedIds));
        // replace from the end so earlier positions stay valid
        usort($suggestions, fn($a, $b) => $b['position'] <=> $a['position']);
        foreach ($suggestions as $suggestion) {
            if (!isset($approved[$suggestion['id']])) {
                continue;
            }
            $text = substr_replace($text, $suggestion['replace'], $suggestion['position'], strlen($suggestion['found']));
        }
        return preg_replace('/ {2,}/', ' ', $text) ?? $text;
    }

    /**
     * @return array<int, array{id: int, found: string, replace: string, position: int}>
     */
    private function suggestions(string $text): array
    {
        $found = [];
        foreach (self::SUGGESTIONS as $unclear => $plain) {
            $pattern = '/\b' . preg_quote($unclear, '/') . '\b/i';
            if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as [$match, $offset]) {
                    $found[] = [
                        'found' => $match,
                        'replace' => $plain,
                        'position' => $offset,
                    ];
                }
            }
        }
        // Overlapping matches ("the applicant shall" and "shall") would corrupt the text if both were
        // applied. Keep the earlier and, at the same position, the longer phrase.
        usort($found, fn($a, $b) => [$a['position'], -strlen($a['found'])] <=> [$b['position'], -strlen($b['found'])]);
        $kept = [];
        $end = -1;
        foreach ($found as $item) {
            if ($item['position'] < $end) {
                continue;
            }
            $kept[] = $item;
            $end = $item['position'] + strlen($item['found']);
        }
        $found = $kept;
        foreach ($found as $i => &$item) {
            $item['id'] = $i + 1;
        }
        unset($item);
        return $found;
    }

    /**
     * @return string[]
     */
    private function sentences(string $text): array
    {
        $parts = preg_split('/(?<=[.!?])\s+|\n+/', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return array_values(array_filter(array_map('trim', $parts), fn($s) => $this->words($s) !== []));
    }

    /**
     * @return string[]
     */
    private function words(string $text): array
    {
        preg_match_all("/[\p{L}\p{N}]+(?:['’][\p{L}]+)?/u", $text, $matches);
        return $matches[0];
    }

    /**
     * Flesch-Kincaid grade level: 0.39 * words/sentences + 11.8 * syllables/words - 15.59.
     *
     * @param string[] $words
     */
    private function fleschKincaidGrade(array $words, int $sentences): float
    {
        $wordCount = count($words);
        if ($wordCount === 0) {
            return 0.0;
        }
        $syllables = 0;
        foreach ($words as $word) {
            $syllables += self::syllables($word);
        }
        return 0.39 * ($wordCount / $sentences) + 11.8 * ($syllables / $wordCount) - 15.59;
    }

    /**
     * Estimate syllables in one word by counting vowel groups, less a silent final "e".
     */
    public static function syllables(string $word): int
    {
        $word = strtolower(preg_replace('/[^a-z]/i', '', $word) ?? '');
        if ($word === '') {
            return 0;
        }
        if (strlen($word) <= 3) {
            return 1;
        }
        $word = preg_replace('/(?:[^laeiouy]es|ed|[^laeiouy]e)$/', '', $word) ?? $word;
        $word = preg_replace('/^y/', '', $word) ?? $word;
        preg_match_all('/[aeiouy]{1,2}/', $word, $groups);
        return max(1, count($groups[0]));
    }
}
