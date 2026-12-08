<?php
/**
 * Tests for Core\Declarative\CsvImporter: a dry run reports every problem and writes nothing; an
 * import writes only when the whole file is clean.
 */
namespace TPT\Tests\Unit\Declarative;

use Core\Database;
use Core\Declarative\CsvImporter;
use Core\Declarative\ServiceDefinition;
use Core\Declarative\ServiceRuntime;
use Core\NotificationOutbox;
use PDO;
use PHPUnit\Framework\TestCase;
use TPT\Tests\Support\SqliteDatabase;

class CsvImporterTest extends TestCase
{
    private Database $db;
    private ServiceRuntime $runtime;
    private ServiceDefinition $definition;

    private const HEADER = 'name,email,phone,category,location,description,urgent';

    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec(file_get_contents(TESTS_ROOT . '/schema/declarative_services_sqlite.sql'));
        $pdo->exec(file_get_contents(TESTS_ROOT . '/schema/notification_outbox_schema.sql'));
        $this->db = new SqliteDatabase($pdo);
        Database::setInstance($this->db);
        $this->runtime = new ServiceRuntime($this->db, new NotificationOutbox($this->db));
        $this->definition = ServiceDefinition::fromFile(ROOT_PATH . '/templates/service-request/service.json');
    }

    protected function tearDown(): void
    {
        Database::setInstance(null);
    }

    private function importer(int $maxRows = CsvImporter::MAX_ROWS): CsvImporter
    {
        return new CsvImporter($this->definition, $this->runtime, $maxRows);
    }

    private function casesCount(): int
    {
        return (int) $this->db->selectOne('SELECT COUNT(*) AS n FROM service_cases')['n'];
    }

    private function row(string $name = 'Alex Example', string $email = 'alex@example.test'): string
    {
        return "{$name},{$email},,missed_collection,\"12 Test Road, Unit 3\",Bin not collected,no";
    }

    public function testAValidFileIsCountedAndNothingIsWrittenByADryRun(): void
    {
        $csv = self::HEADER . "\n" . $this->row() . "\n" . $this->row('Sam Example', 'sam@example.test') . "\n";

        $report = $this->importer()->dryRun($csv);

        $this->assertSame(2, $report['rows']);
        $this->assertSame(2, $report['valid']);
        $this->assertSame([], $report['errors']);
        $this->assertSame([], $report['header_errors']);
        $this->assertSame(0, $this->casesCount());
    }

    public function testEveryBadRowIsReportedWithItsRowNumberAndField(): void
    {
        $csv = self::HEADER . "\n"
            . $this->row() . "\n"
            . $this->row('Bad Email', 'not-an-email') . "\n"
            . ",alex@example.test,,missed_collection,Somewhere,Text,no\n";

        $report = $this->importer()->dryRun($csv);

        $this->assertSame(3, $report['rows']);
        $this->assertSame(1, $report['valid']);
        $fields = array_map(fn($e) => [$e['row'], $e['field']], $report['errors']);
        $this->assertContains([2, 'email'], $fields);
        $this->assertContains([3, 'name'], $fields);
    }

    public function testAnUnknownColumnIsAHeaderErrorSoDataIsNotSilentlyDropped(): void
    {
        $csv = "name,email,phone,category,location,description,urgent,nickname\n" . $this->row() . ",Al\n";

        $report = $this->importer()->dryRun($csv);

        $this->assertContains("Column 'nickname' is not a field of this service", $report['header_errors']);
    }

    public function testAMissingRequiredColumnIsAHeaderErrorButAnOptionalOneIsNot(): void
    {
        // location is required in the template; phone is optional
        $report = $this->importer()->dryRun("name,email,category,description\n");

        $this->assertSame(["Required column 'location' is missing"], $report['header_errors']);
    }
    public function testAnOptionalColumnMayBeLeftOut(): void
    {
        $csv = "name,email,category,location,description\nAlex Example,alex@example.test,noise,Park,Loud music\n";

        $report = $this->importer()->dryRun($csv);

        $this->assertSame([], $report['header_errors']);
        $this->assertSame(1, $report['valid']);
    }

    public function testCheckboxWordsAreReadAsYesAndNo(): void
    {
        $csv = self::HEADER . "\n"
            . "Alex Example,alex@example.test,,noise,Park,Loud,YES\n"
            . "Sam Example,sam@example.test,,noise,Park,Loud,n\n"
            . "Pat Example,pat@example.test,,noise,Park,Loud,maybe\n";

        $report = $this->importer()->dryRun($csv);

        $this->assertSame(2, $report['valid']);
        $this->assertSame(3, $report['errors'][0]['row']);
        $this->assertSame('urgent', $report['errors'][0]['field']);
    }

    public function testTooManyRowsIsRefused(): void
    {
        $csv = self::HEADER . "\n" . $this->row() . "\n" . $this->row() . "\n";

        $report = $this->importer(maxRows: 1)->dryRun($csv);

        $this->assertNotEmpty($report['header_errors']);
        $this->assertSame(0, $report['valid']);
    }

    public function testAnEmptyFileIsRefused(): void
    {
        $report = $this->importer()->dryRun('');
        $this->assertSame(['The file is empty'], $report['header_errors']);
    }

    public function testAByteOrderMarkAndBlankLinesAreTolerated(): void
    {
        $csv = "\xEF\xBB\xBF" . self::HEADER . "\n\n" . $this->row() . "\n";

        $report = $this->importer()->dryRun($csv);

        $this->assertSame([], $report['header_errors']);
        $this->assertSame(1, $report['valid']);
    }

    public function testAFileWithAnyBadRowWritesNothing(): void
    {
        $csv = self::HEADER . "\n" . $this->row() . "\n" . $this->row('Bad', 'bad-email') . "\n";

        $report = $this->importer()->import($csv, 7);

        $this->assertSame(0, $report['imported']);
        $this->assertSame(0, $this->casesCount());
    }

    public function testAGoodFileCreatesOneCasePerRow(): void
    {
        $csv = self::HEADER . "\n"
            . $this->row() . "\n"
            . $this->row('Sam Example', 'sam@example.test') . "\n";

        $report = $this->importer()->import($csv, 7);

        $this->assertSame(2, $report['imported']);
        $this->assertSame(2, $this->casesCount());
        $this->assertSame(
            ['submitted', 'submitted'],
            array_column($this->db->select('SELECT state FROM service_cases ORDER BY case_ref'), 'state')
        );
    }

    public function testAFailureMidWayReportsHowManyRowsWereWritten(): void
    {
        $csv = self::HEADER . "\n" . $this->row() . "\n" . $this->row('Sam Example', 'sam@example.test') . "\n";

        $runtime = $this->createMock(ServiceRuntime::class);
        $runtime->method('validate')->willReturn([]);
        $calls = 0;
        $runtime->expects($this->exactly(2))->method('submit')->willReturnCallback(
            function () use (&$calls) {
                if (++$calls === 2) {
                    throw new \RuntimeException('connection lost');
                }
                return ['case_ref' => 'X', 'state' => 'submitted'];
            }
        );

        $report = (new CsvImporter($this->definition, $runtime))->import($csv, 7);

        $this->assertSame(1, $report['imported'], 'the first row was written before the failure');
        $this->assertCount(1, $report['errors']);
        $this->assertSame(2, $report['errors'][0]['row'], 'the failing row is the second data row');
        $this->assertStringContainsString('connection lost', $report['errors'][0]['message']);
    }
}
