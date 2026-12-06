<?php
/**
 * TPT Government Platform - Database Configuration
 *
 * Connection settings are read from the environment (see .env.example).
 * MySQL 8.0 is the supported driver: the migrations in src/php/migrations
 * and docker-compose.yml both target it.
 */

return [
    'driver' => getenv('DB_CONNECTION') ?: 'mysql',
    'host' => getenv('DB_HOST') ?: 'localhost',
    'port' => (int) (getenv('DB_PORT') ?: 3306),
    'database' => getenv('DB_NAME') ?: getenv('DB_DATABASE') ?: 'tpt_government',
    'username' => getenv('DB_USER') ?: getenv('DB_USERNAME') ?: 'tpt_gov_user',
    'password' => getenv('DB_PASSWORD') ?: '',
    'charset' => 'utf8mb4',
    'options' => [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_PERSISTENT => false,
    ],
    'pool_size' => 10
];
