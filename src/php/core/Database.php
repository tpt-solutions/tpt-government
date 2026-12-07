<?php
/**
 * TPT Government Platform - Database Handler
 *
 * Secure database abstraction layer for PostgreSQL.
 * Supports prepared statements, transactions, and connection pooling.
 */

namespace Core;

class Database
{
    /**
     * PDO instance
     */
    protected ?\PDO $pdo = null;

    /**
     * Database configuration
     */
    protected array $config;

    /**
     * Connection status
     */
    protected bool $connected = false;

    /**
     * Last query executed
     */
    private ?string $lastQuery = null;

    /**
     * Query execution time
     */
    private float $queryTime = 0.0;

    /**
     * Constructor
     *
     * @param array $config Database configuration
     */
    public function __construct(array $config)
    {
        $this->config = array_merge([
            'host' => 'localhost',
            'port' => 5432,
            'database' => 'tpt_gov',
            'username' => 'postgres',
            'password' => '',
            'charset' => 'utf8',
            'options' => [],
            'pool_size' => 10
        ], $config);
    }

    /**
     * Connect to database
     *
     * @return bool True if connected successfully
     * @throws \Exception If connection fails
     */
    /**
     * Build a PDO DSN from the connection config.
     *
     * Credentials are NOT placed in the DSN: they are passed to the PDO
     * constructor separately so they do not appear in error messages or logs.
     *
     * Supported drivers: 'mysql' (default, matches the migrations and
     * docker-compose) and 'pgsql'.
     *
     * @param array $config Connection settings (driver, host, port, database)
     * @return string
     */
    public static function buildDsn(array $config): string
    {
        $driver = strtolower($config['driver'] ?? 'mysql');
        $host = $config['host'] ?? 'localhost';
        $port = $config['port'] ?? ($driver === 'pgsql' ? 5432 : 3306);
        $database = $config['database'] ?? 'tpt_government';

        return match ($driver) {
            'mysql' => sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $database),
            'pgsql' => sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $database),
            default => throw new \InvalidArgumentException("Unsupported database driver '{$driver}'"),
        };
    }

    /**
     * Shared instance for code that has no container (modules, services).
     *
     * Built from config/database.php, which reads DB_* from the environment.
     * Connection is made on first query, not here.
     */
    private static ?self $sharedInstance = null;

    public static function getInstance(): self
    {
        if (self::$sharedInstance === null) {
            $configFile = (defined('CONFIG_PATH') ? CONFIG_PATH : dirname(__DIR__, 3) . '/config') . '/database.php';
            $config = is_file($configFile) ? require $configFile : [];
            self::$sharedInstance = new self(is_array($config) ? $config : []);
        }

        return self::$sharedInstance;
    }

    /**
     * Replace the shared instance (tests, or code that builds its own connection).
     */
    public static function setInstance(?self $database): void
    {
        self::$sharedInstance = $database;
    }

    /**
     * PDO options for a connection: exceptions on error, emulation off.
     *
     * array_replace() is used, not array_merge(): array_merge() renumbers integer
     * keys, and PDO attributes are integers, so the options were silently dropped
     * and errors were not raised.
     *
     * @param array $overrides Extra options from the connection config
     * @return array
     */
    public static function buildPdoOptions(array $overrides = []): array
    {
        return array_replace([
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::ATTR_PERSISTENT => false,
            \PDO::ATTR_STRINGIFY_FETCHES => false,
        ], $overrides);
    }

    public function connect(): bool
    {
        if ($this->connected) {
            return true;
        }

        try {
            $dsn = self::buildDsn($this->config);

            $this->pdo = new \PDO(
                $dsn,
                $this->config['username'],
                $this->config['password'],
                self::buildPdoOptions($this->config['options'])
            );
            $this->connected = true;

            // Set charset
            $this->pdo->exec("SET NAMES '{$this->config['charset']}'");

            return true;

        } catch (\PDOException $e) {
            $this->connected = false;
            throw new \Exception('Database connection failed: ' . $e->getMessage());
        }
    }

    /**
     * Disconnect from database
     *
     * @return void
     */
    public function disconnect(): void
    {
        $this->pdo = null;
        $this->connected = false;
    }

    /**
     * Check if connected
     *
     * @return bool True if connected
     */
    public function isConnected(): bool
    {
        return $this->connected && $this->pdo !== null;
    }

    /**
     * Execute a query
     *
     * @param string $query The SQL query
     * @param array $params The query parameters
     * @return \PDOStatement The PDO statement
     * @throws \Exception If query fails
     */
    public function query(string $query, array $params = []): \PDOStatement
    {
        $this->ensureConnection();

        $startTime = microtime(true);

        try {
            $stmt = $this->pdo->prepare($query);
            $stmt->execute($this->normalizeParams($params));

            $this->lastQuery = $query;
            $this->queryTime = microtime(true) - $startTime;

            return $stmt;

        } catch (\PDOException $e) {
            $this->logError($query, $params, $e);
            throw new \Exception('Database query failed: ' . $e->getMessage());
        }
    }

    /**
     * PDO binds false as '' and true as '1'. MySQL rejects '' for integer columns,
     * so booleans are passed as 1 and 0.
     *
     * @param array $params
     * @return array
     */
    private function normalizeParams(array $params): array
    {
        return array_map(static fn($value) => is_bool($value) ? (int) $value : $value, $params);
    }

    /**
     * Execute a SELECT query and return all results
     *
     * @param string $query The SQL query
     * @param array $params The query parameters
     * @return array The results
     */
    public function select(string $query, array $params = []): array
    {
        $stmt = $this->query($query, $params);
        // Explicit fetch mode: PDO's default (FETCH_BOTH) adds numeric keys, which
        // would let a value unset by name (e.g. password_hash) survive in the result.
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Execute a SELECT query and return first result
     *
     * @param string $query The SQL query
     * @param array $params The query parameters
     * @return array|null The first result or null
     */
    public function selectOne(string $query, array $params = []): ?array
    {
        $stmt = $this->query($query, $params);
        $result = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $result ?: null;
    }

    /**
     * PDO-style alias for selectOne(). Modules were written against PDO's names;
     * new code should call selectOne().
     */
    public function fetch(string $query, array $params = []): ?array
    {
        return $this->selectOne($query, $params);
    }

    /**
     * PDO-style alias for select(). New code should call select().
     */
    public function fetchAll(string $query, array $params = []): array
    {
        return $this->select($query, $params);
    }

    /**
     * PDO-style alias for query(), which executes a statement and returns it.
     */
    public function execute(string $query, array $params = []): \PDOStatement
    {
        return $this->query($query, $params);
    }

    /**
     * Prepare a statement on the underlying connection. Parameters bound through
     * the returned statement's execute() are not normalised (see normalizeParams).
     */
    public function prepare(string $query): \PDOStatement
    {
        return $this->getPdo()->prepare($query);
    }

    /**
     * Execute a statement without parameters and return the affected row count.
     */
    public function exec(string $query): int|false
    {
        return $this->getPdo()->exec($query);
    }

    /**
     * Execute an INSERT query
     *
     * @param string $table The table name
     * @param array $data The data to insert
     * @return int The inserted ID
     */
    public function insert(string $table, array $data): int
    {
        $columns = array_keys($data);
        $placeholders = array_fill(0, count($columns), '?');

        $query = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->quoteIdentifier($table),
            implode(', ', array_map([$this, 'quoteIdentifier'], $columns)),
            implode(', ', $placeholders)
        );

        $this->query($query, array_values($data));
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Execute an UPDATE query
     *
     * @param string $table The table name
     * @param array $data The data to update
     * @param array $conditions The WHERE conditions
     * @return int The number of affected rows
     */
    public function update(string $table, array $data, array $conditions): int
    {
        $setParts = [];
        $params = array_values($data);

        foreach (array_keys($data) as $column) {
            $setParts[] = $this->quoteIdentifier($column) . ' = ?';
        }

        $whereParts = [];
        foreach ($conditions as $column => $value) {
            $whereParts[] = $this->quoteIdentifier($column) . ' = ?';
            $params[] = $value;
        }

        $query = sprintf(
            'UPDATE %s SET %s WHERE %s',
            $this->quoteIdentifier($table),
            implode(', ', $setParts),
            implode(' AND ', $whereParts)
        );

        $stmt = $this->query($query, $params);
        return $stmt->rowCount();
    }

    /**
     * Execute a DELETE query
     *
     * @param string $table The table name
     * @param array $conditions The WHERE conditions
     * @return int The number of affected rows
     */
    public function delete(string $table, array $conditions): int
    {
        $whereParts = [];
        $params = [];

        foreach ($conditions as $column => $value) {
            $whereParts[] = $this->quoteIdentifier($column) . ' = ?';
            $params[] = $value;
        }

        $query = sprintf(
            'DELETE FROM %s WHERE %s',
            $this->quoteIdentifier($table),
            implode(' AND ', $whereParts)
        );

        $stmt = $this->query($query, $params);
        return $stmt->rowCount();
    }

    /**
     * Start a transaction
     *
     * @return bool True if transaction started
     */
    public function beginTransaction(): bool
    {
        $this->ensureConnection();
        return $this->pdo->beginTransaction();
    }

    /**
     * Commit a transaction
     *
     * @return bool True if committed
     */
    public function commit(): bool
    {
        return $this->pdo->commit();
    }

    /**
     * Rollback a transaction
     *
     * @return bool True if rolled back
     */
    public function rollback(): bool
    {
        return $this->pdo->rollBack();
    }

    /**
     * Check if in transaction
     *
     * @return bool True if in transaction
     */
    public function inTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }

    /**
     * Get last insert ID
     *
     * @param string|null $name The sequence name
     * @return string The last insert ID
     */
    public function lastInsertId(?string $name = null): string
    {
        return $this->pdo->lastInsertId($name);
    }

    /**
     * Quote an identifier (table/column name)
     *
     * @param string $identifier The identifier
     * @return string The quoted identifier
     */
    public function quoteIdentifier(string $identifier): string
    {
        // MySQL treats double quotes as string literals (unless ANSI_QUOTES is set),
        // so it needs backticks. PostgreSQL and SQLite use standard double quotes.
        $driver = strtolower($this->config['driver'] ?? 'mysql');

        if ($driver === 'mysql') {
            return '`' . str_replace('`', '``', $identifier) . '`';
        }

        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    /**
     * Get table information
     *
     * @param string $table The table name
     * @return array The table information
     */
    public function getTableInfo(string $table): array
    {
        $query = "SELECT column_name, data_type, is_nullable, column_default
                  FROM information_schema.columns
                  WHERE table_name = ?
                  ORDER BY ordinal_position";

        return $this->select($query, [$table]);
    }

    /**
     * Get database statistics
     *
     * @return array The database statistics
     */
    public function getStats(): array
    {
        return [
            'connected' => $this->connected,
            'last_query' => $this->lastQuery,
            'query_time' => $this->queryTime,
            'server_info' => $this->serverInfo()
        ];
    }

    /**
     * Server version string, or null when the driver does not report one (e.g. SQLite)
     */
    private function serverInfo(): ?string
    {
        if ($this->pdo === null) {
            return null;
        }

        try {
            return (string) $this->pdo->getAttribute(\PDO::ATTR_SERVER_INFO);
        } catch (\PDOException) {
            return null;
        }
    }

    /**
     * Ensure database connection
     *
     * @return void
     * @throws \Exception If not connected
     */
    private function ensureConnection(): void
    {
        if (!$this->isConnected()) {
            $this->connect();
        }
    }

    /**
     * Log database errors
     *
     * @param string $query The query
     * @param array $params The parameters
     * @param \PDOException $e The exception
     * @return void
     */
    private function logError(string $query, array $params, \PDOException $e): void
    {
        $logMessage = sprintf(
            "[%s] Database Error: %s\nQuery: %s\nParams: %s\n",
            date('Y-m-d H:i:s'),
            $e->getMessage(),
            $query,
            json_encode($params)
        );

        error_log($logMessage);

        // Log to file if configured
        if (defined('LOGS_PATH')) {
            file_put_contents(
                LOGS_PATH . '/database.log',
                $logMessage,
                FILE_APPEND | LOCK_EX
            );
        }
    }

    /**
     * Get PDO instance (for advanced usage)
     *
     * @return \PDO The PDO instance
     */
    public function getPdo(): \PDO
    {
        $this->ensureConnection();
        return $this->pdo;
    }
}
