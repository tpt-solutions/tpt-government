<?php
/**
 * Unit tests for Core\Auth against the users and audit_logs schema of the migrations.
 *
 * Session-based behaviour (isAuthenticated, logout, current user) needs a live
 * PHP session and is covered by scripts/smoke-test.php instead.
 *
 * @package TPT
 * @subpackage Tests
 */

namespace TPT\Tests\Unit\Core;

use Core\Auth;
use PDO;
use PHPUnit\Framework\TestCase;
use TPT\Tests\Support\SqliteDatabase;

class AuthTest extends TestCase
{
    private ?PDO $pdo = null;
    private ?Auth $auth = null;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // users: the columns of src/php/migrations/0000_users.sql, in SQLite syntax
        $this->pdo->exec(<<<SQL
            CREATE TABLE users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email VARCHAR(255) NOT NULL UNIQUE,
                password_hash VARCHAR(255) NOT NULL,
                name VARCHAR(255) NOT NULL,
                first_name VARCHAR(100) NULL,
                last_name VARCHAR(100) NULL,
                role VARCHAR(20) NOT NULL DEFAULT 'user',
                roles TEXT NULL,
                department VARCHAR(100) NULL,
                active INTEGER NOT NULL DEFAULT 1,
                email_verified INTEGER NOT NULL DEFAULT 0,
                last_login DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        SQL);

        // audit_logs: the columns Core\Auth::logAction writes, from audit_schema.sql
        $this->pdo->exec(<<<SQL
            CREATE TABLE audit_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                event_type VARCHAR(100) NOT NULL,
                event_description VARCHAR(255) NOT NULL,
                risk_level VARCHAR(20) NOT NULL DEFAULT 'low',
                risk_score INTEGER NOT NULL DEFAULT 1,
                user_id INTEGER NULL,
                user_email VARCHAR(255) NULL,
                user_role VARCHAR(100) NULL,
                session_id VARCHAR(255) NULL,
                ip_address VARCHAR(45) NOT NULL,
                user_agent TEXT NULL,
                request_method VARCHAR(10) NULL,
                request_uri TEXT NULL,
                data TEXT NULL,
                metadata TEXT NULL,
                timestamp DATETIME DEFAULT CURRENT_TIMESTAMP,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        SQL);

        // password_reset_tokens: from src/php/migrations/password_reset_schema.sql
        $this->pdo->exec(<<<SQL
            CREATE TABLE password_reset_tokens (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                token_hash CHAR(64) NOT NULL UNIQUE,
                expires_at DATETIME NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        SQL);

        $this->auth = new Auth(new SqliteDatabase($this->pdo));
    }

    protected function tearDown(): void
    {
        $this->auth = null;
        $this->pdo = null;
    }

    private function registerUser(string $email = 'test@example.com', string $password = 'password123', array $extra = []): array
    {
        return $this->auth->register(array_merge([
            'email' => $email,
            'password' => $password,
            'name' => 'Test User',
        ], $extra));
    }

    private function auditRows(string $eventType): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM audit_logs WHERE event_type = ?');
        $stmt->execute([$eventType]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testRegisterCreatesUserWithDefaultRole(): void
    {
        $result = $this->registerUser();

        $this->assertTrue($result['success']);
        $this->assertIsInt($result['user_id']);

        $row = $this->pdo->query('SELECT roles, password_hash FROM users WHERE id = ' . (int) $result['user_id'])->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['user'], json_decode($row['roles'], true));
        $this->assertNotSame('password123', $row['password_hash']);
        $this->assertTrue(password_verify('password123', $row['password_hash']));
    }

    public function testRegisterRejectsMissingName(): void
    {
        $result = $this->auth->register(['email' => 'a@example.com', 'password' => 'password123']);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('name', $result['error']);
    }

    public function testRegisterRejectsShortPassword(): void
    {
        $result = $this->registerUser('short@example.com', 'short');

        $this->assertFalse($result['success']);
    }

    public function testRegisterRejectsInvalidEmail(): void
    {
        $result = $this->registerUser('not-an-email');

        $this->assertFalse($result['success']);
        $this->assertSame('Invalid email format', $result['error']);
    }

    public function testRegisterRejectsDuplicateEmail(): void
    {
        $this->assertTrue($this->registerUser()['success']);

        $second = $this->registerUser();

        $this->assertFalse($second['success']);
        $this->assertSame('Email address already registered', $second['error']);
    }

    public function testRegisterWritesAuditRow(): void
    {
        $this->registerUser();

        $rows = $this->auditRows('user_registered');
        $this->assertCount(1, $rows);
        $this->assertSame('test@example.com', $rows[0]['user_email']);
        $this->assertSame('low', $rows[0]['risk_level']);
    }

    public function testLoginReturnsUserWithoutPasswordHash(): void
    {
        $this->registerUser();

        $user = $this->auth->login('test@example.com', 'password123');

        $this->assertIsArray($user);
        $this->assertSame('test@example.com', $user['email']);
        $this->assertSame(['user'], $user['roles']);
        $this->assertArrayNotHasKey('password_hash', $user);
    }

    public function testLoginWithWrongPasswordReturnsNullAndAuditsAsMediumRisk(): void
    {
        $this->registerUser();

        $this->assertNull($this->auth->login('test@example.com', 'wrong-password'));

        $rows = $this->auditRows('login_failed');
        $this->assertCount(1, $rows);
        $this->assertSame('medium', $rows[0]['risk_level']);
        $this->assertSame(5, (int) $rows[0]['risk_score']);
    }

    public function testLoginWithUnknownEmailReturnsNull(): void
    {
        $this->assertNull($this->auth->login('nobody@example.com', 'password123'));
    }

    public function testLoginRejectsInactiveUser(): void
    {
        $result = $this->registerUser();
        $this->pdo->exec('UPDATE users SET active = 0 WHERE id = ' . (int) $result['user_id']);

        $this->assertNull($this->auth->login('test@example.com', 'password123'));
    }

    public function testSuccessfulLoginIsAudited(): void
    {
        $this->registerUser();
        $this->auth->login('test@example.com', 'password123');

        $this->assertCount(1, $this->auditRows('login'));
    }

    public function testRoleChecksReadTheRolesList(): void
    {
        $result = $this->registerUser('admin@example.com', 'password123', ['roles' => ['admin', 'user']]);
        $id = (int) $result['user_id'];

        $this->assertTrue($this->auth->hasRole('admin', $id));
        $this->assertFalse($this->auth->hasRole('auditor', $id));
        $this->assertTrue($this->auth->hasAnyRole(['auditor', 'admin'], $id));
        $this->assertFalse($this->auth->hasAnyRole(['auditor'], $id));
        $this->assertTrue($this->auth->hasAllRoles(['admin', 'user'], $id));
        $this->assertFalse($this->auth->hasAllRoles(['admin', 'auditor'], $id));
    }

    public function testUpdatePasswordRequiresCurrentPassword(): void
    {
        $id = (int) $this->registerUser()['user_id'];

        $this->assertFalse($this->auth->updatePassword($id, 'wrong-password', 'brand-new-password')['success']);
        $this->assertTrue($this->auth->updatePassword($id, 'password123', 'brand-new-password')['success']);

        $this->assertNull($this->auth->login('test@example.com', 'password123'));
        $this->assertIsArray($this->auth->login('test@example.com', 'brand-new-password'));
    }

    public function testPasswordResetWithValidTokenChangesPasswordOnce(): void
    {
        $this->registerUser();
        $token = $this->auth->generatePasswordResetToken('test@example.com')['token'];

        $this->assertTrue($this->auth->resetPassword($token, 'a-new-password')['success']);
        $this->assertIsArray($this->auth->login('test@example.com', 'a-new-password'));

        // The token is single use
        $this->assertFalse($this->auth->resetPassword($token, 'another-password')['success']);
    }

    public function testStoredResetTokenIsHashedNotPlaintext(): void
    {
        $this->registerUser();
        $token = $this->auth->generatePasswordResetToken('test@example.com')['token'];

        $stored = $this->pdo->query('SELECT token_hash FROM password_reset_tokens')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([hash('sha256', $token)], $stored);
        $this->assertNotContains($token, $stored);
    }

    public function testExpiredResetTokenIsRejected(): void
    {
        $this->registerUser();
        $token = $this->auth->generatePasswordResetToken('test@example.com')['token'];
        $this->pdo->exec("UPDATE password_reset_tokens SET expires_at = '2000-01-01 00:00:00'");

        $this->assertFalse($this->auth->resetPassword($token, 'a-new-password')['success']);
    }

    public function testPasswordResetRequestDoesNotRevealWhetherEmailExists(): void
    {
        $this->registerUser();

        $known = $this->auth->generatePasswordResetToken('test@example.com');
        $unknown = $this->auth->generatePasswordResetToken('nobody@example.com');

        $this->assertArrayHasKey('success', $known);
        $this->assertArrayHasKey('success', $unknown);
        $this->assertSame(array_keys($known), array_keys($unknown));
    }
}
