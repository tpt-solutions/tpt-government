<?php
/**
 * TPT Government Platform - Database migration runner
 *
 * Applies every *.sql file in this directory, in file-name order, that has not
 * been applied before. Applied files are recorded in the schema_migrations table.
 *
 * Usage:   php src/php/migrations/migrate.php
 * Docker:  the "migrator" stage runs this script
 *
 * Environment (same names as .env.example; DB_DATABASE and DB_USERNAME are accepted too):
 *   DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASSWORD
 */

// Read the project's .env (values already set in the environment win)
require_once dirname(__DIR__) . '/bootstrap/env.php';
tpt_load_env(dirname(__DIR__, 3) . '/.env');

$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = getenv('DB_PORT') ?: '3306';
$name = getenv('DB_NAME') ?: getenv('DB_DATABASE') ?: 'tpt_government';
$user = getenv('DB_USER') ?: getenv('DB_USERNAME') ?: 'root';
$pass = getenv('DB_PASSWORD') ?: '';

$dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";

try {
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    fwrite(STDERR, 'Database connection failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

$pdo->exec(
    'CREATE TABLE IF NOT EXISTS schema_migrations (
        filename VARCHAR(255) NOT NULL PRIMARY KEY,
        applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);

$applied = $pdo->query('SELECT filename FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);

$files = glob(__DIR__ . '/*.sql') ?: [];
sort($files, SORT_STRING);

$count = 0;
foreach ($files as $file) {
    $base = basename($file);
    if (in_array($base, $applied, true)) {
        continue;
    }

    echo "Applying {$base} ... ";
    try {
        // MySQL DDL commits implicitly, so the record is written straight after the file runs
        $pdo->exec(file_get_contents($file));
        $pdo->prepare('INSERT INTO schema_migrations (filename) VALUES (?)')->execute([$base]);
        echo "done\n";
        $count++;
    } catch (PDOException $e) {
        echo "FAILED\n";
        fwrite(STDERR, "{$base}: " . $e->getMessage() . PHP_EOL);
        exit(1);
    }
}

echo $count > 0 ? "Applied {$count} migration(s).\n" : "Database is up to date.\n";
exit(0);
