<?php
/**
 * Plain-language "find the right service" search (I5).
 *
 * A citizen types what is happening in their own words and gets the matching services. Ranking
 * uses keywords, a small synonym list and light stemming, weighted by how rare each term is across
 * the registry. It is deliberately simple and does not use embeddings. Results are logged for
 * review. Nothing is acted on automatically: the citizen chooses a service.
 *
 * Services are arrays: ['id' => string, 'name' => string, 'description' => string,
 * 'keywords' => string[], 'fee' => float|null].
 */

namespace Core\Search;

class ServiceFinder
{
    /** Words citizens use that the registry does not, mapped to the registry's term. */
    public const SYNONYMS = [
        'neighbour' => 'neighbor',
        'neighbours' => 'neighbor',
        'neighbors' => 'neighbor',
        'rubbish' => 'waste',
        'garbage' => 'waste',
        'trash' => 'waste',
        'bin' => 'waste',
        'dog' => 'dog',
        'puppy' => 'dog',
        'car' => 'vehicle',
        'vehicle' => 'vehicle',
        'ticket' => 'fine',
        'penalty' => 'fine',
        'loud' => 'noise',
        'music' => 'noise',
        'party' => 'event',
        'festival' => 'event',
        'parade' => 'event',
        'shed' => 'building',
        'extension' => 'building',
        'garage' => 'building',
        'renovate' => 'building',
        'renovation' => 'building',
        'build' => 'building',
        'building' => 'building',
        'cut' => 'trim',
        'trimming' => 'trim',
        'prune' => 'trim',
        'branches' => 'tree',
        'hedge' => 'tree',
        'shop' => 'business',
        'stall' => 'business',
        'cafe' => 'business',
        'restaurant' => 'business',
        'alcohol' => 'liquor',
        'bar' => 'liquor',
        'rates' => 'property',
        'valuation' => 'property',
        'information' => 'information',
        'records' => 'information',
        'documents' => 'information',
    ];

    /** Word endings removed so "bins", "trimmed" and "trimming" meet "trim". */
    private const SUFFIXES = ['ing', 'ed', 'es', 's'];

    /** @var array<int, array{id: string, name: string, description: string, keywords: string[], fee: float|null}> */
    private array $services;

    /** @var array<string, array<string, float>> term weights per service id */
    private array $weights = [];

    /** @var array<string, int> number of services each term appears in */
    private array $documentFrequency = [];

    /** @var callable|null receives ($query, $results) for review */
    private $queryLog;

    /**
     * @param array<int, array{id: string, name: string, description: string, keywords: string[], fee: float|null}> $services
     */
    public function __construct(array $services, ?callable $queryLog = null)
    {
        if ($services === []) {
            throw new \InvalidArgumentException('the registry is empty');
        }
        $this->services = $services;
        $this->queryLog = $queryLog;
        $this->index();
    }

    /**
     * @return array<int, array{id: string, name: string, score: float, fee: float|null}>
     */
    public function search(string $query, int $limit = 3): array
    {
        $terms = $this->terms($query);
        $scores = [];
        foreach ($this->services as $service) {
            $id = $service['id'];
            $score = 0.0;
            foreach ($terms as $term) {
                $score += $this->weights[$id][$term] ?? 0.0;
            }
            if ($score > 0.0) {
                $scores[$id] = $score;
            }
        }
        arsort($scores);

        $results = [];
        $byId = [];
        foreach ($this->services as $service) {
            $byId[$service['id']] = $service;
        }
        foreach (array_slice($scores, 0, $limit, true) as $id => $score) {
            $results[] = [
                'id' => $id,
                'name' => $byId[$id]['name'],
                'score' => round($score, 3),
                'fee' => $byId[$id]['fee'] ?? null,
            ];
        }

        if ($this->queryLog !== null) {
            ($this->queryLog)($query, $results);
        }
        return $results;
    }

    private function index(): void
    {
        $n = count($this->services);
        $termsByService = [];
        foreach ($this->services as $service) {
            $fields = [
                'name' => [$service['name'], 3.0],
                'keywords' => [implode(' ', $service['keywords'] ?? []), 3.0],
                'description' => [$service['description'], 1.0],
            ];
            $weighted = [];
            foreach ($fields as [$text, $fieldWeight]) {
                foreach ($this->terms($text) as $term) {
                    $weighted[$term] = ($weighted[$term] ?? 0.0) + $fieldWeight;
                }
            }
            $termsByService[$service['id']] = $weighted;
            foreach (array_keys($weighted) as $term) {
                $this->documentFrequency[$term] = ($this->documentFrequency[$term] ?? 0) + 1;
            }
        }

        foreach ($termsByService as $id => $weighted) {
            foreach ($weighted as $term => $fieldWeight) {
                // rarer terms count for more: a term in every service says little about which one
                $idf = log(1.0 + $n / $this->documentFrequency[$term]);
                $this->weights[$id][$term] = $fieldWeight * $idf;
            }
        }
    }

    /**
     * Lower-case words, with synonyms applied and common endings removed. Stop words are dropped.
     *
     * @return string[]
     */
    public function terms(string $text): array
    {
        preg_match_all('/[a-z]+/', strtolower($text), $matches);
        $terms = [];
        $canonical = self::canonicalSynonyms();
        foreach ($matches[0] as $word) {
            if (in_array($word, self::STOP_WORDS, true)) {
                continue;
            }
            $stem = self::stem($word);
            $terms[] = $canonical[$stem] ?? $stem;
        }
        return array_values(array_unique($terms));
    }

    /**
     * The synonym list with keys and values both reduced to stems, so that "bins", "bin" and
     * "waste bins" all reach the same term whatever their ending.
     *
     * @return array<string, string>
     */
    private static function canonicalSynonyms(): array
    {
        if (self::$canonicalSynonyms === null) {
            self::$canonicalSynonyms = [];
            foreach (self::SYNONYMS as $word => $target) {
                self::$canonicalSynonyms[self::stem($word)] = self::stem($target);
            }
        }
        return self::$canonicalSynonyms;
    }

    /** @var array<string, string>|null */
    private static ?array $canonicalSynonyms = null;

    /**
     * Remove a common ending, and a doubled final consonant left behind ("trimming" -> "trim").
     */
    public static function stem(string $word): string
    {
        foreach (self::SUFFIXES as $suffix) {
            if (strlen($word) > strlen($suffix) + 3 && str_ends_with($word, $suffix)) {
                $stem = substr($word, 0, -strlen($suffix));
                if (preg_match('/([^aeiou])\1$/', $stem)) {
                    $stem = substr($stem, 0, -1);
                }
                return $stem;
            }
        }
        return $word;
    }

    private const STOP_WORDS = [
        'a', 'an', 'and', 'are', 'at', 'be', 'by', 'can', 'do', 'for', 'from', 'get', 'has', 'have',
        'how', 'i', 'in', 'is', 'it', 'me', 'my', 'of', 'on', 'or', 'our', 'the', 'to', 'us', 'want',
        'what', 'when', 'where', 'who', 'with', 'would', 'you', 'your', 'that', 'this', 'there', 'their',
        'been', 'being', 'does', 'so', 'but', 'not', 'will', 'just', 'some', 'out', 'up', 'down',
    ];
}
