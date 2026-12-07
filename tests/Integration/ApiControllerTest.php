<?php
/**
 * Integration tests for the API controller.
 *
 * Uses the real Request, Response, Session and Core\Database (on in-memory SQLite). Only the
 * database engine differs from production.
 *
 * @package TPT
 * @subpackage Tests
 */

namespace TPT\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Core\ApiController;
use Core\Database;
use Core\DependencyInjection\Container;
use Core\Request;
use Core\Session;
use PDO;
use TPT\Tests\Support\CapturingResponse;
use TPT\Tests\Support\SqliteDatabase;

class ApiControllerTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $_SESSION = [];
        $_POST = [];

        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL)');
        $this->pdo->exec("INSERT INTO users (email) VALUES ('a@example.com'), ('b@example.com')");
        Database::setInstance(new SqliteDatabase($this->pdo));
    }

    protected function tearDown(): void
    {
        Database::setInstance(null);
        $_SESSION = [];
    }

    /**
     * @return array{0: ApiController, 1: CapturingResponse}
     */
    private function controller(bool $withDatabase = true): array
    {
        $response = new CapturingResponse();
        $container = new Container();
        $container->singleton(Request::class, fn () => new Request());
        $container->singleton(\Core\Response::class, fn () => $response);
        if ($withDatabase) {
            $container->singleton('database', fn () => Database::getInstance());
        }
        return [new ApiController($container), $response];
    }

    private function loginAs(array $roles): void
    {
        Session::authenticate(1, ['id' => 1, 'email' => 'a@example.com', 'roles' => $roles]);
    }

    public function testHealthReportsConnectedDatabaseAndAnonymousSession(): void
    {
        [$controller, $response] = $this->controller();

        $controller->health();

        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getContent(), true);
        $this->assertSame('healthy', $body['status']);
        $health = $body;
        $this->assertSame('connected', $health['services']['database']);
        $this->assertSame('anonymous', $health['services']['session']);
    }

    public function testHealthReportsDisconnectedWhenNoDatabaseIsConfigured(): void
    {
        [$controller, $response] = $this->controller(false);

        $controller->health();

        $body = json_decode($response->getContent(), true);
        $health = $body;
        $this->assertSame('disconnected', $health['services']['database']);
    }

    public function testHealthReportsAuthenticatedSession(): void
    {
        $this->loginAs(['user']);
        [$controller, $response] = $this->controller();

        $controller->health();

        $body = json_decode($response->getContent(), true);
        $health = $body;
        $this->assertSame('authenticated', $health['services']['session']);
    }

    public function testCsrfEndpointIssuesATokenThatIsStableWithinASession(): void
    {
        [$first, $firstResponse] = $this->controller();
        $first->csrfToken();
        [$second, $secondResponse] = $this->controller();
        $second->csrfToken();

        $a = json_decode($firstResponse->getContent(), true);
        $b = json_decode($secondResponse->getContent(), true);
        $this->assertSame(64, strlen($a['csrf_token']));
        $this->assertSame($a['csrf_token'], $b['csrf_token']);
    }

    public function testInfoDocumentsTheEndpointsThatExist(): void
    {
        [$controller, $response] = $this->controller();

        $controller->info();

        $body = json_decode($response->getContent(), true);
        $info = $body;
        $this->assertSame('TPT Government Platform API', $info['name']);
        $this->assertArrayHasKey('GET /api/health', $info['endpoints']);
        $this->assertArrayHasKey('POST /api/auth/login', $info['endpoints']);
    }

    public function testServicesListsFiveUniqueServicesWithRequiredFields(): void
    {
        [$controller, $response] = $this->controller();

        $controller->services();

        $body = json_decode($response->getContent(), true);
        $services = $body['services'];
        $this->assertCount(5, $services);

        $ids = array_column($services, 'id');
        $this->assertSame($ids, array_unique($ids));
        foreach ($services as $service) {
            foreach (['id', 'name', 'description', 'category'] as $field) {
                $this->assertArrayHasKey($field, $service);
                $this->assertNotSame('', $service[$field]);
            }
        }
    }

    public function testStatsReturnsUserCountForAdmins(): void
    {
        $this->loginAs(['admin', 'user']);
        [$controller, $response] = $this->controller();

        $controller->stats();

        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getContent(), true);
        $stats = $body;
        $this->assertSame(2, (int) $stats['total_users']);
        $this->assertSame(1, $stats['database_connections']);
    }

    public function testStatsIsRefusedToNonAdmins(): void
    {
        $this->loginAs(['user']);
        [$controller, $response] = $this->controller();

        $controller->stats();

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringNotContainsString('total_users', $response->getContent());
    }

    public function testStatsIsRefusedToAnonymousVisitors(): void
    {
        [$controller, $response] = $this->controller();

        $controller->stats();

        $this->assertSame(403, $response->getStatusCode());
    }
}
