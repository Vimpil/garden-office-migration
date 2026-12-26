<?php

declare(strict_types=1);

namespace Garden;

use PDO;

final class Connection
{
    public static function fromEnvironment(): PDO
    {
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', getenv('DB_HOST'), getenv('DB_PORT'), getenv('DB_NAME'));

        $db = new PDO($dsn, getenv('DB_USER') ?: '', getenv('DB_PASSWORD') ?: '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        // No locks on gaps between rows, so people who change different plots do not block each other.
        $db->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');

        return $db;
    }
}
