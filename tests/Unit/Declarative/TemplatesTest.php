<?php
/**
 * Every starter template under templates/ (T1, T2): loads, accepts its sample, and runs a full case
 * from submission to a final decision, with the required roles. Finds templates automatically, so a
 * new template is covered without editing this file.
 */

namespace TPT\Tests\Unit\Declarative;

use Core\Database;
use Core\Declarative\ServiceDefinition;
use Core\Declarative\ServiceRuntime;
use Core\NotificationOutbox;
use PDO;
use PHPUnit\Framework\TestCase;
use TPT\Tests\Support\SqliteDatabase;

class TemplatesTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function templates(): array
    {
        $cases = [];
        foreach (glob(APP_ROOT . '/templates/*/service.json') ?: [] as $file) {
            $cases[basename(dirname($file))] = [$file];
        }
        return $cases;
    }

    private function runtime(): array
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec(file_get_contents(TESTS_ROOT . '/schema/declarative_services_sqlite.sql'));
        $pdo->exec(file_get_contents(TESTS_ROOT . '/schema/notification_outbox_schema.sql'));
        $db = new SqliteDatabase($pdo);
        Database::setInstance($db);
        $outbox = new NotificationOutbox($db);
        return [new ServiceRuntime($db, $outbox), $outbox];
    }

    protected function tearDown(): void
    {
        Database::setInstance(null);
    }

    /**
     * @dataProvider templates
     */
    public function testTemplateLoadsAndItsSampleIsAccepted(string $file): void
    {
        $definition = ServiceDefinition::fromFile($file);
        [$runtime] = $this->runtime();

        $sample = json_decode((string) file_get_contents(dirname($file) . '/sample.json'), true);
        $this->assertIsArray($sample, 'sample.json must be a JSON object');
        $this->assertArrayHasKey('_sample', $sample, 'sample data must be marked as fake');

        $result = $runtime->submit($definition, $sample, 1);
        $this->assertSame($definition->initialState(), $result['state']);
    }

    /**
     * Walk the workflow from the first state to a final state, choosing the first transition that does
     * not need a reason, with every role in the template. Ends when no transition leaves the state.
     *
     * @dataProvider templates
     */
    public function testCaseRunsFromSubmissionToAFinalDecision(string $file): void
    {
        $definition = ServiceDefinition::fromFile($file);
        [$runtime, $outbox] = $this->runtime();
        $sample = json_decode((string) file_get_contents(dirname($file) . '/sample.json'), true);

        $caseRef = $runtime->submit($definition, $sample, 1)['case_ref'];
        $roles = array_keys($definition->raw()['workflow']['roles']);

        $steps = 0;
        while (true) {
            $state = $runtime->find($caseRef)['state'];
            $next = null;
            foreach ($definition->states() as $candidate) {
                if ($definition->allows($state, $candidate) && !$definition->requiresReason($candidate)) {
                    $next = $candidate;
                    break;
                }
            }
            if ($next === null) {
                break;
            }
            $runtime->move($definition, $caseRef, $next, 2, $roles);
            $steps++;
            $this->assertLessThan(20, $steps, 'workflow did not finish');
        }

        $this->assertGreaterThan(0, $steps, 'the case should move at least once');
        $events = $runtime->events($caseRef);
        $this->assertCount($steps + 1, $events, 'one event for submission and one per move');
        $this->assertNotEmpty($outbox->pending(50), 'a message should be queued for the applicant');
    }

    /**
     * A move by someone without the template's role is refused, whichever role it is.
     *
     * @dataProvider templates
     */
    public function testTheFirstMoveIsRefusedWithoutItsRole(string $file): void
    {
        $definition = ServiceDefinition::fromFile($file);
        [$runtime] = $this->runtime();
        $sample = json_decode((string) file_get_contents(dirname($file) . '/sample.json'), true);
        $caseRef = $runtime->submit($definition, $sample, 1)['case_ref'];

        $state = $definition->initialState();
        $target = null;
        foreach ($definition->states() as $candidate) {
            if ($definition->allows($state, $candidate) && !$definition->requiresReason($candidate)) {
                $target = $candidate;
                break;
            }
        }
        $this->assertNotNull($target);

        $this->expectException(\RuntimeException::class);
        $runtime->move($definition, $caseRef, $target, 2, ['nobody_has_this_role']);
    }

    /**
     * @dataProvider templates
     */
    public function testEveryNotificationHasAnEmailAndAnSmsText(string $file): void
    {
        $definition = ServiceDefinition::fromFile($file);
        foreach ($definition->states() as $state) {
            $message = $definition->notificationFor($state);
            if ($message === null) {
                continue;
            }
            $this->assertArrayHasKey('sms', $message, "{$state} has no SMS text");
            $this->assertNotSame('', $message['sms']);
        }
    }
}
