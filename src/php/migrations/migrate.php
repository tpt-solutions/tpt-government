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
require_once __DIR__ . '/sql_splitter.php';

// MIGRATIONS_DIR exists so tests can run the runner against a fixture directory
const MIGRATIONS_DIR_DEFAULT = __DIR__;
if (!defined('MIGRATIONS_DIR')) {
    define('MIGRATIONS_DIR', getenv('MIGRATIONS_DIR') ?: MIGRATIONS_DIR_DEFAULT);
}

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
// One row per statement that ran. A file that fails part-way resumes at its
// first statement without a row here, so completed DDL is never run twice.
$pdo->exec(
    'CREATE TABLE IF NOT EXISTS schema_migration_steps (
        filename VARCHAR(255) NOT NULL,
        step_no INT UNSIGNED NOT NULL,
        applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (filename, step_no)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);

$applied = $pdo->query('SELECT filename FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
$doneSteps = [];
foreach ($pdo->query('SELECT filename, step_no FROM schema_migration_steps')->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $doneSteps[$row['filename']][(int) $row['step_no']] = true;
}

$files = glob(MIGRATIONS_DIR . '/*.sql') ?: [];
sort($files, SORT_STRING);

$count = 0;
foreach ($files as $file) {
    $base = basename($file);
    if (in_array($base, $applied, true)) {
        continue;
    }

    $statements = tpt_split_sql((string) file_get_contents($file));
    $stepDone = $doneSteps[$base] ?? [];
    $resumed = $stepDone !== [];
    echo "Applying {$base}" . ($resumed ? ' (resuming)' : '') . ' ... ';

    foreach ($statements as $stepNo => $statement) {
        if (isset($stepDone[$stepNo])) {
            continue;
        }
        try {
            // MySQL commits each DDL statement as it runs, so the step row is written right after it
            $pdo->exec($statement);
            $pdo->prepare('INSERT INTO schema_migration_steps (filename, step_no) VALUES (?, ?)')
                ->execute([$base, $stepNo]);
        } catch (PDOException $e) {
            echo "FAILED at statement " . ($stepNo + 1) . " of " . count($statements) . "\n";
            fwrite(STDERR, "{$base}, statement " . ($stepNo + 1) . ': ' . $e->getMessage() . PHP_EOL);
            fwrite(STDERR, "Completed statements are recorded. Fix the cause and run the migrator again.\n");
            exit(1);
        }
    }

    $pdo->prepare('INSERT INTO schema_migrations (filename) VALUES (?)')->execute([$base]);
    $pdo->prepare('DELETE FROM schema_migration_steps WHERE filename = ?')->execute([$base]);
    echo "done\n";
    $count++;
}

echo $count > 0 ? "Applied {$count} migration(s).\n" : "Database is up to date.\n";
exit(0);
