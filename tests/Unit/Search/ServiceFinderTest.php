<?php
/**
 * Unit tests for Core\Search\ServiceFinder (I5).
 *
 * The labelled phrases below were written by the implementer to exercise the ranker. They are NOT
 * citizen queries, so the accuracy they show is a check on the design, not a measure of real use.
 * Real accuracy needs logged queries reviewed by staff (the query log hook).
 */

namespace TPT\Tests\Unit\Search;

use Core\Search\ServiceFinder;
use PHPUnit\Framework\TestCase;

class ServiceFinderTest extends TestCase
{
    /** @return array<int, array{id: string, name: string, description: string, keywords: string[], fee: float|null}> */
    public static function registry(): array
    {
        return [
            ['id' => 'building_consent', 'name' => 'Building consent',
                'description' => 'Permission to build, extend, renovate or alter a building such as a garage, shed or house extension.',
                'keywords' => ['building', 'consent', 'extension', 'renovation', 'garage', 'shed', 'build', 'construct', 'house', 'bathroom', 'kitchen', 'wall', 'alteration', 'storey', 'deck'], 'fee' => 1200.0],
            ['id' => 'traffic_appeal', 'name' => 'Parking or traffic ticket appeal',
                'description' => 'Challenge a parking or traffic infringement ticket you received.',
                'keywords' => ['ticket', 'fine', 'infringement', 'parking', 'appeal', 'penalty', 'speeding'], 'fee' => 0.0],
            ['id' => 'tree_work', 'name' => 'Tree work on council or protected trees',
                'description' => 'Ask permission to trim, remove or prune a tree, including branches that overhang your property.',
                'keywords' => ['tree', 'trim', 'prune', 'branches', 'hedge', 'remove', 'overhanging', 'view'], 'fee' => 80.0],
            ['id' => 'noise_complaint', 'name' => 'Noise complaint',
                'description' => 'Report loud music, parties, barking dogs or noise from a neighbour or business.',
                'keywords' => ['noise', 'loud', 'music', 'party', 'neighbour', 'complaint', 'barking', 'bark', 'shouting', 'construction'], 'fee' => 0.0],
            ['id' => 'dog_registration', 'name' => 'Dog registration',
                'description' => 'Register or renew a dog and its microchip.',
                'keywords' => ['dog', 'puppy', 'registration', 'microchip', 'pet', 'animal'], 'fee' => 45.0],
            ['id' => 'business_licence', 'name' => 'Food or liquor business licence',
                'description' => 'Licence for a shop, cafe, restaurant, food stall or bar that sells food or alcohol.',
                'keywords' => ['licence', 'business', 'food', 'alcohol', 'liquor', 'shop', 'cafe', 'restaurant', 'stall'], 'fee' => 300.0],
            ['id' => 'event_permit', 'name' => 'Event permit',
                'description' => 'Permit for a street party, festival, parade or public event.',
                'keywords' => ['event', 'permit', 'festival', 'parade', 'street', 'party', 'closure'], 'fee' => 150.0],
            ['id' => 'waste_collection', 'name' => 'Rubbish and recycling collection',
                'description' => 'Report a missed rubbish or recycling collection, or request a new bin.',
                'keywords' => ['rubbish', 'waste', 'recycling', 'bin', 'collection', 'garbage'], 'fee' => 0.0],
            ['id' => 'property_rates', 'name' => 'Property rates and valuation',
                'description' => 'Questions and objections about rates, property valuations and rates payments.',
                'keywords' => ['rates', 'valuation', 'property', 'payment', 'rating'], 'fee' => 0.0],
            ['id' => 'information_request', 'name' => 'Official information request',
                'description' => 'Ask for official documents or information held by the council.',
                'keywords' => ['information', 'documents', 'records', 'request', 'foi', 'official'], 'fee' => 0.0],
        ];
    }

    /**
     * phrase => expected service id
     * @return array<string, string>
     */
    public static function labelledPhrases(): array
    {
        return [
            "my neighbour's tree is blocking my view" => 'tree_work',
            'I want to build a garage at the back of my house' => 'building_consent',
            'the council gave me a parking ticket I think is wrong' => 'traffic_appeal',
            'my neighbours have loud music every night' => 'noise_complaint',
            'I need to register my new puppy' => 'dog_registration',
            'I want to open a cafe and sell coffee and food' => 'business_licence',
            'we are holding a street party and need to close the road' => 'event_permit',
            'the rubbish truck missed our street this week' => 'waste_collection',
            'why did my property valuation go up so much' => 'property_rates',
            'can I get copies of council documents about my street' => 'information_request',
            'I want to extend my kitchen into the backyard' => 'building_consent',
            'a branch from the tree next door hangs over my fence' => 'tree_work',
            'I got a speeding fine in the mail' => 'traffic_appeal',
            'the dog next door barks all day' => 'noise_complaint',
            'my dog needs its microchip recorded' => 'dog_registration',
            'I run a food stall at the market and need a licence' => 'business_licence',
            'a festival in the park on Saturday needs approval' => 'event_permit',
            'I need a new recycling bin' => 'waste_collection',
            'I want to object to my rates bill' => 'property_rates',
            'how do I request official records under the act' => 'information_request',
            'building a shed in the corner of my section' => 'building_consent',
            'I want to prune the hedge branches that block light' => 'tree_work',
            'I was parked in a loading zone and got an infringement' => 'traffic_appeal',
            'loud party next door until 3am' => 'noise_complaint',
            'renew my dog licence before it expires' => 'dog_registration',
            'I want to sell liquor at my bar' => 'business_licence',
            'organising a parade through town centre' => 'event_permit',
            'the garbage has not been collected since Monday' => 'waste_collection',
            'can I pay my rates by instalments' => 'property_rates',
            'I want information about what the council holds on my property' => 'information_request',
            'renovating the bathroom and moving a wall' => 'building_consent',
            'the tree in the reserve across the road is dangerous' => 'tree_work',
            'I think my speeding ticket was issued by mistake' => 'traffic_appeal',
            'construction noise starts at 6am every day' => 'noise_complaint',
            'my pet dog is missing its registration tag' => 'dog_registration',
            'opening a restaurant and need approval for alcohol' => 'business_licence',
            'a festival with food trucks in the square' => 'event_permit',
            'the recycling was not picked up' => 'waste_collection',
            'my property value is wrong on the rating notice' => 'property_rates',
            'I need an official document from the council archive' => 'information_request',
            'add a second storey to my house' => 'building_consent',
            'remove the overhanging branches of a macrocarpa' => 'tree_work',
            'paying a parking fine late' => 'traffic_appeal',
            'the neighbours shouting and noise late at night' => 'noise_complaint',
            'register a dog for the first time' => 'dog_registration',
            'I sell takeaway food from a van' => 'business_licence',
            'street closure for a community event' => 'event_permit',
            'waste bins are overflowing and collection is late' => 'waste_collection',
            'questions about property rates for my flat' => 'property_rates',
            'the council rubbish bin lid is broken' => 'waste_collection',
        ];
    }

    private function finder(?callable $log = null): ServiceFinder
    {
        return new ServiceFinder(self::registry(), $log);
    }

    public function testEmptyRegistryIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ServiceFinder([]);
    }

    public function testStemmingAndSynonymsReachTheSameTerm(): void
    {
        $finder = $this->finder();
        $this->assertSame(ServiceFinder::stem('trimming'), ServiceFinder::stem('trim'));
        $this->assertContains('tree', $finder->terms("neighbours' trees"));
        $this->assertContains('waste', $finder->terms('rubbish bins'));
        $this->assertContains('noise', $finder->terms('loud music'));
    }

    public function testStopWordsAreDropped(): void
    {
        $terms = $this->finder()->terms('I want to know what is on the form');
        $this->assertSame([], array_values(array_intersect($terms, ['the', 'to', 'what', 'is', 'on'])));
    }

    public function testTopThreeAccuracyOnTheLabelledPhrases(): void
    {
        $finder = $this->finder();
        $phrases = self::labelledPhrases();
        $hits = 0;
        $misses = [];
        foreach ($phrases as $phrase => $expected) {
            $ids = array_column($finder->search($phrase, 3), 'id');
            if (in_array($expected, $ids, true)) {
                $hits++;
            } else {
                $misses[] = $phrase . ' -> expected ' . $expected . ', got ' . implode(',', $ids);
            }
        }
        $accuracy = $hits / count($phrases);
        $this->assertGreaterThanOrEqual(
            0.80,
            $accuracy,
            sprintf("top-3 accuracy %.0f%% over %d phrases\n%s", $accuracy * 100, count($phrases), implode("\n", $misses))
        );
    }

    public function testResultsCarryTheFeeAndAreRankedByScore(): void
    {
        $results = $this->finder()->search('I want to build a garage', 3);
        $this->assertNotEmpty($results);
        $this->assertSame('building_consent', $results[0]['id']);
        $this->assertEqualsWithDelta(1200.0, $results[0]['fee'], 0.001);
        foreach (array_slice($results, 1) as $later) {
            $this->assertGreaterThanOrEqual($later['score'], $results[0]['score']);
        }
    }

    public function testNoMatchReturnsNothing(): void
    {
        $this->assertSame([], $this->finder()->search('xylophone quasar'));
    }

    public function testEveryQueryIsSentToTheReviewLogAndNothingIsActedOn(): void
    {
        $logged = [];
        $finder = $this->finder(function (string $query, array $results) use (&$logged) {
            $logged[] = ['query' => $query, 'results' => $results];
        });

        $results = $finder->search('loud music next door');

        $this->assertCount(1, $logged);
        $this->assertSame('loud music next door', $logged[0]['query']);
        $this->assertSame($results, $logged[0]['results']);
        // the finder returns suggestions only; it has no way to submit an application
        $this->assertSame('noise_complaint', $results[0]['id']);
    }
}
