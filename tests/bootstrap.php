<?php
/**
 * PHPUnit Bootstrap File
 *
 * This file is loaded before running tests to set up the testing environment.
 *
 * @package TPT
 * @subpackage Tests
 */

// Define application constants for testing
define('APP_ROOT', dirname(__DIR__));
define('TESTS_ROOT', __DIR__);

// The same path constants public/index.php defines. Writable ones go to a temp
// directory so that tests never write into the project.
$testRuntime = sys_get_temp_dir() . '/tpt-tests-' . getmypid();
foreach (['sessions', 'cache', 'logs'] as $dir) {
    @mkdir($testRuntime . '/' . $dir, 0777, true);
}
define('ROOT_PATH', APP_ROOT);
define('SRC_PATH', APP_ROOT . '/src');
define('CONFIG_PATH', APP_ROOT . '/config');
define('PUBLIC_PATH', APP_ROOT . '/public');
define('LOGS_PATH', $testRuntime . '/logs');
define('CACHE_PATH', $testRuntime . '/cache');
define('SESSIONS_PATH', $testRuntime . '/sessions');

// Set error reporting
error_reporting(E_ALL);
// Off, so that deprecation notices printed while Composer loads vendor code (thecodingmachine/safe
// 2.x on PHP 8.4) do not reach stdout. Stdout must stay empty until a test starts a session: once
// output has begun, PHP refuses to start the session and cookies cannot be set. PHPUnit still
// records every deprecation through its own error handler and reports the count.
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');

// Composer dependencies (PSR-4 TPT\ and TPT\Tests\ mappings), when installed
if (is_file(APP_ROOT . '/vendor/autoload.php')) {
    require_once APP_ROOT . '/vendor/autoload.php';
}

// Project autoloader: classes live under Core\ and src/php/. It is loaded once
// here; the application entry point loads it the same way.
if (!class_exists(\Core\Autoloader::class, false)) {
    require_once APP_ROOT . '/src/php/core/Autoloader.php';
}

// Pass the base directory explicitly: the default argument uses SRC_PATH,
// which only the web entry point defines.
$autoloader = new \Core\Autoloader(APP_ROOT . '/src/php');
$autoloader->register();

// Set up test database if needed
if (!defined('TEST_DB_SETUP')) {
    define('TEST_DB_SETUP', true);

    // Create in-memory SQLite database for testing
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Create test tables
    $schema = file_get_contents(TESTS_ROOT . '/schema/test_schema.sql');
    if ($schema) {
        $pdo->exec($schema);
    }

    // Store PDO instance for tests
    global $testDb;
    $testDb = $pdo;
}

/**
 * Get test database connection
 *
 * @return PDO
 */
function getTestDatabase(): PDO
{
    global $testDb;
    return $testDb;
}

/**
 * Clean up test data
 *
 * @param PDO $pdo
 * @return void
 */
function cleanupTestData(PDO $pdo): void
{
    $tables = [
        'users',
        'sessions',
        'audit_logs',
        'notifications',
        'webhooks',
        'workflow_instances',
        'erp_connections',
        'plugins'
    ];

    foreach ($tables as $table) {
        $pdo->exec("DELETE FROM {$table}");
    }

    // Reset auto-increment counters
    $pdo->exec("DELETE FROM sqlite_sequence");
}

/**
 * Create test user
 *
 * @param PDO $pdo
 * @param array $userData
 * @return int User ID
 */
function createTestUser(PDO $pdo, array $userData = []): int
{
    $defaults = [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password_hash' => password_hash('password123', PASSWORD_DEFAULT),
        'role' => 'user',
        'roles' => json_encode(['user']),
        'active' => 1,
        'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s')
    ];

    $data = array_merge($defaults, $userData);

    $stmt = $pdo->prepare("
        INSERT INTO users (name, email, password_hash, role, roles, active, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");

    $stmt->execute([
        $data['name'],
        $data['email'],
        $data['password_hash'],
        $data['role'],
        $data['roles'],
        $data['active'],
        $data['created_at'],
        $data['updated_at']
    ]);

    return $pdo->lastInsertId();
}

/**
 * Create test session
 *
 * @param PDO $pdo
 * @param int $userId
 * @param array $sessionData
 * @return string Session ID
 */
function createTestSession(PDO $pdo, int $userId, array $sessionData = []): string
{
    $defaults = [
        'session_id' => bin2hex(random_bytes(32)),
        'user_id' => $userId,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'Test Browser',
        'expires_at' => date('Y-m-d H:i:s', strtotime('+1 hour')),
        'created_at' => date('Y-m-d H:i:s')
    ];

    $data = array_merge($defaults, $sessionData);

    $stmt = $pdo->prepare("
        INSERT INTO sessions (session_id, user_id, ip_address, user_agent, expires_at, created_at)
        VALUES (?, ?, ?, ?, ?, ?)
    ");

    $stmt->execute([
        $data['session_id'],
        $data['user_id'],
        $data['ip_address'],
        $data['user_agent'],
        $data['expires_at'],
        $data['created_at']
    ]);

    return $data['session_id'];
}
