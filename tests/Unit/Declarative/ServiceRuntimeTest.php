<?php
/**
 * Unit tests for Core\Declarative (I1): definitions are checked at load time, submissions are
 * checked against the field rules, and every case change is recorded.
 */

namespace TPT\Tests\Unit\Declarative;

use Core\Database;
use Core\Declarative\ServiceDefinition;
use Core\Declarative\ServiceRuntime;
use Core\Declarative\ValidationException;
use Core\NotificationOutbox;
use PDO;
use PHPUnit\Framework\TestCase;
use TPT\Tests\Support\SqliteDatabase;

class ServiceRuntimeTest extends TestCase
{
    private Database $db;
    private ServiceRuntime $runtime;
    private NotificationOutbox $outbox;

    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec(file_get_contents(TESTS_ROOT . '/schema/declarative_services_sqlite.sql'));
        $pdo->exec(file_get_contents(TESTS_ROOT . '/schema/notification_outbox_schema.sql'));
        $this->db = new SqliteDatabase($pdo);
        Database::setInstance($this->db);
        $this->outbox = new NotificationOutbox($this->db);
        $this->runtime = new ServiceRuntime($this->db, $this->outbox);
    }

    protected function tearDown(): void
    {
        Database::setInstance(null);
    }

    /** @param array<string, mixed> $overrides */
    public static function minimalDefinition(array $overrides = []): array
    {
        return array_replace_recursive([
            'id' => 'sample_service',
            'name' => 'Sample service',
            'fields' => [
                ['name' => 'applicant', 'type' => 'text', 'label' => 'Name', 'required' => true],
                ['name' => 'email', 'type' => 'email', 'label' => 'Email', 'required' => true],
                ['name' => 'amount', 'type' => 'number', 'label' => 'Amount', 'min' => 1, 'max' => 100],
                ['name' => 'when', 'type' => 'date', 'label' => 'Date'],
                ['name' => 'kind', 'type' => 'select', 'label' => 'Kind', 'options' => ['a', 'b']],
                ['name' => 'agree', 'type' => 'checkbox', 'label' => 'Agree'],
            ],
            'workflow' => [
                'initial' => 'new',
                'roles' => ['clerk' => 'Clerk', 'boss' => 'Boss'],
                'states' => [
                    'new' => ['label' => 'New'],
                    'review' => ['label' => 'Review'],
                    'done' => ['label' => 'Done'],
                    'refused' => ['label' => 'Refused', 'requires_reason' => true],
                ],
                'transitions' => ['new' => ['review'], 'review' => ['done', 'refused']],
                'transitions_roles' => ['new>review' => ['clerk'], 'review>done' => ['boss']],
            ],
            'notifications' => [
                'new' => ['subject' => 'Got {case_ref}', 'body' => 'Reference {case_ref}'],
                'done' => ['subject' => 'Done {case_ref}', 'body' => 'Finished {case_ref}'],
            ],
        ], $overrides);
    }

    private function definition(array $overrides = []): ServiceDefinition
    {
        return new ServiceDefinition(self::minimalDefinition($overrides));
    }

    private function validInput(): array
    {
        return ['applicant' => 'Ann', 'email' => 'ann@example.test', 'amount' => 10, 'when' => '2027-01-15', 'kind' => 'a', 'agree' => true];
    }

    // --- definition checks ----------------------------------------------

    public function testAValidDefinitionLoads(): void
    {
        $def = $this->definition();
        $this->assertSame('sample_service', $def->id());
        $this->assertSame('new', $def->initialState());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function invalidDefinitions(): array
    {
        return [
            'unknown field type' => [['fields' => [['name' => 'x', 'type' => 'colour', 'label' => 'X']]], 'unknown type'],
            'duplicate field' => [['fields' => [['name' => 'x', 'type' => 'text', 'label' => 'X'], ['name' => 'x', 'type' => 'text', 'label' => 'X']]], 'defined twice'],
            'field without label' => [['fields' => [['name' => 'x', 'type' => 'text', 'label' => '']]], 'needs a label'],
            'select without options' => [['fields' => [['name' => 'x', 'type' => 'select', 'label' => 'X']]], 'needs options'],
            'unreachable state' => [['workflow' => ['states' => ['new' => [], 'review' => [], 'orphan' => []]]], 'cannot be reached'],
            'transition to unknown state' => [['workflow' => ['transitions' => ['new' => ['nowhere']]]], 'unknown state'],
            'undefined role' => [['workflow' => ['transitions_roles' => ['new>review' => ['ghost']]]], "role 'ghost'"],
            'role rule not a transition' => [['workflow' => ['transitions_roles' => ['done>new' => ['clerk']]]], 'not a transition'],
            'notification for unknown state' => [['notifications' => ['missing' => ['subject' => 's', 'body' => 'b']]], 'unknown state'],
            'notification with blank subject' => [['notifications' => ['new' => ['subject' => '', 'body' => 'b']]], 'needs a subject and a body'],
            'bad service id' => [['id' => 'Has Spaces'], 'lower_snake_case'],
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     * @dataProvider invalidDefinitions
     */
    public function testInvalidDefinitionsAreRefusedAtLoad(array $overrides, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote($message, '/') . '/');
        $this->definition($overrides);
    }

    // --- submission -------------------------------------------------------

    public function testValidSubmissionStartsACaseInTheInitialState(): void
    {
        $result = $this->runtime->submit($this->definition(), $this->validInput(), 9);

        $this->assertSame('new', $result['state']);
        $case = $this->runtime->find($result['case_ref']);
        $this->assertSame('sample_service', $case['service_id']);

        $events = $this->runtime->events($result['case_ref']);
        $this->assertCount(1, $events);
        $this->assertNull($events[0]['from_state']);
        $this->assertSame('new', $events[0]['to_state']);
    }

    public function testSubmissionIsCheckedAgainstEveryFieldRule(): void
    {
        $bad = ['applicant' => '', 'email' => 'not-an-email', 'amount' => 500, 'when' => '2027-02-30', 'kind' => 'z', 'agree' => 'maybe'];

        try {
            $this->runtime->submit($this->definition(), $bad, 9);
            $this->fail('invalid submission was accepted');
        } catch (ValidationException $e) {
            $errors = $e->errors();
            $this->assertArrayHasKey('applicant', $errors);
            $this->assertArrayHasKey('email', $errors);
            $this->assertArrayHasKey('amount', $errors);
            $this->assertArrayHasKey('when', $errors);
            $this->assertArrayHasKey('kind', $errors);
            $this->assertArrayHasKey('agree', $errors);
        }
        $this->assertSame(0, (int) $this->db->selectOne('SELECT COUNT(*) AS n FROM service_cases')['n']);
    }

    public function testOptionalFieldsMayBeLeftEmpty(): void
    {
        $input = $this->validInput();
        unset($input['when'], $input['kind']);
        $clean = $this->runtime->validate($this->definition(), $input);
        $this->assertNull($clean['when']);
    }

    public function testNumbersAndBooleansAreNormalised(): void
    {
        $clean = $this->runtime->validate($this->definition(), array_merge($this->validInput(), ['amount' => '12.5', 'agree' => '1']));
        $this->assertSame(12.5, $clean['amount']);
        $this->assertTrue($clean['agree']);
    }

    // --- workflow ---------------------------------------------------------

    public function testMovingAlongTheWorkflowRecordsEveryStep(): void
    {
        $def = $this->definition();
        $case = $this->runtime->submit($def, $this->validInput(), 9)['case_ref'];

        $this->runtime->move($def, $case, 'review', 4, ['clerk']);
        $this->runtime->move($def, $case, 'done', 5, ['boss']);

        $this->assertSame('done', $this->runtime->find($case)['state']);
        $events = $this->runtime->events($case);
        $this->assertSame([null, 'new', 'review'], array_column($events, 'from_state'));
        $this->assertSame(['new', 'review', 'done'], array_column($events, 'to_state'));
        $this->assertSame([9, 4, 5], array_map('intval', array_column($events, 'actor_id')));
    }

    public function testATransitionTheWorkflowDoesNotAllowIsRefused(): void
    {
        $def = $this->definition();
        $case = $this->runtime->submit($def, $this->validInput(), 9)['case_ref'];

        $this->expectException(\RuntimeException::class);
        $this->runtime->move($def, $case, 'done', 5, ['boss']);
    }

    public function testTheWrongRoleIsRefused(): void
    {
        $def = $this->definition();
        $case = $this->runtime->submit($def, $this->validInput(), 9)['case_ref'];

        try {
            $this->runtime->move($def, $case, 'review', 4, ['boss']);
            $this->fail('boss should not move a new case to review');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('needs one of: clerk', $e->getMessage());
        }
        $this->assertSame('new', $this->runtime->find($case)['state']);
    }

    public function testARefusalNeedsAReason(): void
    {
        $def = $this->definition(['workflow' => ['transitions' => ['new' => ['review'], 'review' => ['done', 'refused']], 'transitions_roles' => []]]);
        $case = $this->runtime->submit($def, $this->validInput(), 9)['case_ref'];
        $this->runtime->move($def, $case, 'review', 4, ['clerk']);

        try {
            $this->runtime->move($def, $case, 'refused', 5, ['boss'], '   ');
            $this->fail('refusal without a reason was accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('reason', $e->getMessage());
        }

        $this->runtime->move($def, $case, 'refused', 5, ['boss'], 'Incomplete plans');
        $this->assertSame('Incomplete plans', $this->runtime->events($case)[2]['reason']);
    }

    public function testACaseCannotBeMovedByAnotherServicesDefinition(): void
    {
        $def = $this->definition();
        $case = $this->runtime->submit($def, $this->validInput(), 9)['case_ref'];
        $other = $this->definition(['id' => 'other_service']);

        $this->expectException(\RuntimeException::class);
        $this->runtime->move($other, $case, 'review', 4, ['clerk']);
    }

    // --- notifications ----------------------------------------------------

    public function testEachStateChangeQueuesItsNotification(): void
    {
        $def = $this->definition();
        $case = $this->runtime->submit($def, $this->validInput(), 9)['case_ref'];
        $this->runtime->move($def, $case, 'review', 4, ['clerk']);
        $this->runtime->move($def, $case, 'done', 5, ['boss']);

        $pending = $this->outbox->pending(10);
        $this->assertCount(2, $pending, 'review has no message; new and done do');

        $payload = json_decode($pending[1]['payload'], true);
        $this->assertSame('ann@example.test', $payload['recipient_email']);
        $this->assertSame('Done ' . $case, $payload['subject']);
        $this->assertStringNotContainsString('{case_ref}', $payload['body']);
    }

    public function testNotificationWithoutAnEmailAddressIsQueuedNotDropped(): void
    {
        // a definition with no email field: the message is still queued, with no recipient
        $raw = self::minimalDefinition();
        $raw['fields'] = [['name' => 'applicant', 'type' => 'text', 'label' => 'Name', 'required' => true]];
        $def = new ServiceDefinition($raw);
        $this->runtime->submit($def, ['applicant' => 'Ann'], 9);

        $pending = $this->outbox->pending(10);
        $this->assertCount(1, $pending);
        $this->assertNull(json_decode($pending[0]['payload'], true)['recipient_email']);
    }
}
