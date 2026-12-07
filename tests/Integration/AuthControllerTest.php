<?php
/**
 * Integration tests for the authentication controller.
 *
 * Uses the real Request, Response, Session and Core\Database (on in-memory SQLite). Only the
 * database engine differs from production. Each test builds a controller from a fresh container,
 * so no state is shared between tests.
 *
 * @package TPT
 * @subpackage Tests
 */

namespace TPT\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Core\AuthController;
use Core\Database;
use Core\DependencyInjection\Container;
use Core\Request;
use Core\Response;
use Core\Session;
use PDO;
use TPT\Tests\Support\CapturingResponse;
use TPT\Tests\Support\SqliteDatabase;

class AuthControllerTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        // Session functions need an active session in CLI. Keep session files out of the project.
        $_SESSION = [];
        $_POST = [];

        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec(<<<SQL
            CREATE TABLE users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email TEXT NOT NULL UNIQUE,
                password_hash TEXT NOT NULL,
                name TEXT NOT NULL,
                roles TEXT NULL,
                department TEXT NULL,
                active INTEGER NOT NULL DEFAULT 1
            )
        SQL);
        $this->pdo->exec(<<<SQL
            CREATE TABLE audit_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NULL,
                action TEXT NOT NULL,
                ip_address TEXT NULL,
                user_agent TEXT NULL,
                timestamp TEXT NOT NULL,
                data TEXT NULL
            )
        SQL);
        Database::setInstance(new SqliteDatabase($this->pdo));

        $this->addUser('admin@example.com', 'correct-horse', ['admin', 'user'], 1);
    }

    protected function tearDown(): void
    {
        Database::setInstance(null);
        $_POST = [];
        $_SESSION = [];
    }

    /**
     * Build a controller whose request carries $post, and return it with the response it writes to.
     *
     * @return array{0: AuthController, 1: Response}
     */
    private function controllerFor(array $post): array
    {
        $_POST = $post;
        $request = new Request();
        $response = new CapturingResponse();

        $container = new Container();
        $container->singleton(Request::class, fn () => $request);
        $container->singleton(Response::class, fn () => $response);
        $container->singleton('database', fn () => Database::getInstance());

        return [new AuthController($container), $response];
    }

    private function addUser(string $email, string $password, array $roles, int $active): void
    {
        $this->pdo->prepare(
            'INSERT INTO users (email, password_hash, name, roles, department, active) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $email,
            password_hash($password, PASSWORD_DEFAULT),
            'Test User',
            json_encode($roles),
            'Test Department',
            $active,
        ]);
    }

    public function testValidLoginSucceedsAndStartsSession(): void
    {
        [$controller, $response] = $this->controllerFor([
            'email' => 'admin@example.com',
            'password' => 'correct-horse',
        ]);

        $controller->login();

        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getContent(), true);
        $this->assertTrue($body['success']);
        $this->assertSame('admin@example.com', $body['data']['user']['email']);
        $this->assertSame(['admin', 'user'], $body['data']['user']['roles']);

        $this->assertTrue(Session::isAuthenticated());
        $this->assertSame(1, $_SESSION['user_id']);
    }

    public function testLoginNeverReturnsThePasswordHash(): void
    {
        [$controller, $response] = $this->controllerFor([
            'email' => 'admin@example.com',
            'password' => 'correct-horse',
        ]);

        $controller->login();

        $this->assertStringNotContainsString('password_hash', $response->getContent());
        $this->assertStringNotContainsString('$2y$', $response->getContent());
    }

    public function testWrongPasswordIsRefusedWithoutStartingASession(): void
    {
        [$controller, $response] = $this->controllerFor([
            'email' => 'admin@example.com',
            'password' => 'wrong-password',
        ]);

        $controller->login();

        $this->assertSame(401, $response->getStatusCode());
        $this->assertStringContainsString('Invalid email or password', $response->getContent());
        $this->assertFalse(Session::isAuthenticated());
    }

    public function testUnknownEmailIsRefusedWithTheSameMessageAsWrongPassword(): void
    {
        [$controller, $response] = $this->controllerFor([
            'email' => 'nobody@example.com',
            'password' => 'correct-horse',
        ]);

        $controller->login();

        $this->assertSame(401, $response->getStatusCode());
        $this->assertStringContainsString('Invalid email or password', $response->getContent());
        $this->assertFalse(Session::isAuthenticated());
    }

    public function testDeactivatedAccountCannotLogIn(): void
    {
        $this->addUser('former@example.com', 'correct-horse', ['user'], 0);
        [$controller, $response] = $this->controllerFor([
            'email' => 'former@example.com',
            'password' => 'correct-horse',
        ]);

        $controller->login();

        $this->assertSame(401, $response->getStatusCode());
        $this->assertFalse(Session::isAuthenticated());
    }

    public function testMissingPasswordFailsValidationBeforeAnyLookup(): void
    {
        [$controller, $response] = $this->controllerFor(['email' => 'admin@example.com']);

        $controller->login();

        $this->assertSame(422, $response->getStatusCode());
        $this->assertFalse(Session::isAuthenticated());
    }

    public function testMalformedEmailFailsValidation(): void
    {
        [$controller, $response] = $this->controllerFor([
            'email' => 'not-an-email',
            'password' => 'correct-horse',
        ]);

        $controller->login();

        $this->assertSame(422, $response->getStatusCode());
    }

    public function testSessionEndpointReportsUnauthenticatedVisitors(): void
    {
        [$controller, $response] = $this->controllerFor([]);

        $controller->session();

        $this->assertSame(401, $response->getStatusCode());
    }

    public function testSessionEndpointReturnsTheLoggedInUser(): void
    {
        [$login] = $this->controllerFor(['email' => 'admin@example.com', 'password' => 'correct-horse']);
        $login->login();

        [$controller, $response] = $this->controllerFor([]);
        $controller->session();

        $body = json_decode($response->getContent(), true);
        $this->assertTrue($body['authenticated']);
        $this->assertSame('admin@example.com', $body['user']['email']);
    }

    public function testLogoutClearsTheSession(): void
    {
        [$login] = $this->controllerFor(['email' => 'admin@example.com', 'password' => 'correct-horse']);
        $login->login();
        $this->assertTrue(Session::isAuthenticated());

        [$controller] = $this->controllerFor([]);
        $controller->logout();

        $this->assertFalse(Session::isAuthenticated());
    }
}
