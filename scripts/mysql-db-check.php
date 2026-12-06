<?php
/**
 * MySQL check for Core\Database and Core\Auth against a real server.
 *
 * Covers what the SQLite unit tests cannot: identifier quoting, PDO options,
 * boolean binding, unique-key errors, transactions, and the auth flows that write
 * to audit_logs and password_reset_tokens.
 *
 * Run against a disposable database only. It deletes rows from users, audit_logs
 * and password_reset_tokens.
 *
 *   DB_HOST=127.0.0.1 DB_PORT=3306 DB_NAME=tpt_verify DB_USER=root DB_PASSWORD=... \
 *     php scripts/mysql-db-check.php
 *
 * Needs all migrations applied (src/php/migrations/migrate.php). Exit 0 on pass.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);

// Application constants that the core classes expect
$tmp = sys_get_temp_dir();
define('LOGS_PATH', $tmp);
define('CACHE_PATH', $tmp);
define('SESSIONS_PATH', $tmp);

require $root . '/vendor/autoload.php';
require $root . '/src/php/core/Autoloader.php';
(new \Core\Autoloader($root . '/src/php'))->register();

use Core\Auth;
use Core\Database;

$name = getenv('DB_NAME') ?: getenv('DB_DATABASE') ?: '';
if ($name === '' || !str_contains($name, 'verify') && !str_contains($name, 'test')) {
    fwrite(STDERR, "Refusing to run: DB_NAME must be a disposable database whose name contains 'verify' or 'test'.\n");
    exit(2);
}

$db = new Database([
    'driver' => 'mysql',
    'host' => getenv('DB_HOST') ?: '127.0.0.1',
    'port' => (int) (getenv('DB_PORT') ?: 3306),
    'database' => $name,
    'username' => getenv('DB_USER') ?: getenv('DB_USERNAME') ?: 'root',
    'password' => getenv('DB_PASSWORD') ?: '',
]);
$db->connect();
$pdo = $db->getPdo();

$results = [];
$check = function (string $label, bool $ok) use (&$results): void {
    $results[] = [$label, $ok];
};

// ---- Database ---------------------------------------------------------------
foreach (['password_reset_tokens', 'audit_logs', 'users'] as $table) {
    $pdo->exec("DELETE FROM {$table}");
}

$id = $db->insert('users', ['email' => 'crud@example.com', 'password_hash' => 'h', 'name' => 'Crud', 'active' => false]);
$check('insert returns an id', $id > 0);

$row = $db->selectOne('SELECT * FROM users WHERE id = ?', [$id]);
$check('select returns the row', ($row['email'] ?? null) === 'crud@example.com');
$check('boolean false is stored as 0', isset($row['active']) && (int) $row['active'] === 0);
$check('select rows have no integer keys', array_keys($row) === array_values(array_filter(array_keys($row), 'is_string')));
$check('update reports one affected row', $db->update('users', ['name' => 'Crud2', 'active' => true], ['id' => $id]) === 1);

$db->beginTransaction();
$db->insert('users', ['email' => 'tx1@example.com', 'password_hash' => 'h', 'name' => 'T1']);
$db->rollback();
$check('rollback discards the insert', (int) $db->selectOne('SELECT COUNT(*) AS c FROM users WHERE email = ?', ['tx1@example.com'])['c'] === 0);

$db->beginTransaction();
$db->insert('users', ['email' => 'tx2@example.com', 'password_hash' => 'h', 'name' => 'T2']);
$db->commit();
$check('commit keeps the insert', (int) $db->selectOne('SELECT COUNT(*) AS c FROM users WHERE email = ?', ['tx2@example.com'])['c'] === 1);

$duplicateThrew = false;
try {
    $db->insert('users', ['email' => 'crud@example.com', 'password_hash' => 'h', 'name' => 'dup']);
} catch (\Exception $e) {
    $duplicateThrew = true;
}
$check('duplicate unique key throws', $duplicateThrew);
$check('delete reports one affected row', $db->delete('users', ['email' => 'tx2@example.com']) === 1);

// ---- Auth -------------------------------------------------------------------
$auth = new Auth($db);
$email = 'mysql.check@example.com';

$reg = $auth->register(['email' => $email, 'password' => 'password123', 'name' => 'Check User']);
$check('register succeeds', ($reg['success'] ?? false) === true);
$check('register returns a user id', (int) ($reg['user_id'] ?? 0) > 0);

$user = $auth->login($email, 'password123');
$check('login returns the user', is_array($user));
$check('login does not return password_hash', is_array($user) && !array_key_exists('password_hash', $user));
$check('login with wrong password returns null', $auth->login($email, 'wrong-password-here') === null);

$types = array_column($pdo->query('SELECT event_type FROM audit_logs')->fetchAll(\PDO::FETCH_ASSOC), 'event_type');
$check('audit row: user_registered', in_array('user_registered', $types, true));
$check('audit row: login', in_array('login', $types, true));
$check('audit row: login_failed', in_array('login_failed', $types, true));

$reset = $auth->generatePasswordResetToken($email);
$token = $reset['token'] ?? null;
$check('reset token issued for a known email', is_string($token) && $token !== '');

$unknown = $auth->generatePasswordResetToken('nobody.here@example.com');
$check('reset response has the same shape for an unknown email', array_keys($reset) === array_keys($unknown));

$stored = $pdo->query('SELECT token_hash FROM password_reset_tokens')->fetchAll(\PDO::FETCH_COLUMN);
$check('stored token is the SHA-256 of the token', is_string($token) && $stored === [hash('sha256', $token)]);

$check('reset with the valid token succeeds', ($auth->resetPassword((string) $token, 'a-brand-new-pass')['success'] ?? false) === true);
$check('login works with the new password', is_array($auth->login($email, 'a-brand-new-pass')));
$check('reset token is single use', ($auth->resetPassword((string) $token, 'another-pass-1234')['success'] ?? true) === false);

$second = $auth->generatePasswordResetToken($email);
$pdo->exec("UPDATE password_reset_tokens SET expires_at = '2000-01-01 00:00:00'");
$check('expired reset token is rejected', ($auth->resetPassword((string) ($second['token'] ?? ''), 'expired-pass-1234')['success'] ?? true) === false);

// ---- Report -----------------------------------------------------------------
$failures = 0;
foreach ($results as [$label, $ok]) {
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $label . PHP_EOL;
    if (!$ok) {
        $failures++;
    }
}
echo count($results) - $failures . '/' . count($results) . ' checks passed' . PHP_EOL;

exit($failures === 0 ? 0 : 1);
