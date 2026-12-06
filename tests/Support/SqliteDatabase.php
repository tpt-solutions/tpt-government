<?php
/**
 * Database test double: a real Core\Database backed by an in-memory SQLite PDO.
 *
 * Used by unit tests so that the real query code runs. Only the connection is
 * replaced.
 *
 * @package TPT
 * @subpackage Tests
 */

namespace TPT\Tests\Support;

use Core\Database;
use PDO;

final class SqliteDatabase extends Database
{
    public function __construct(PDO $pdo)
    {
        parent::__construct(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->pdo = $pdo;
        $this->connected = true;
    }
}
