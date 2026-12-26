<?php

declare(strict_types=1);

namespace Garden\Tests;

use PDO;

/** A connection that is cut before a chosen statement, as if somebody had pulled the plug. */
final class DyingConnection extends PDO
{
    private int $left = PHP_INT_MAX;
    /** @var \Closure(): mixed|null */
    private ?\Closure $instead = null;

    /** @param \Closure(): mixed|null $instead what happens at this point, if the connection is not to die */
    public static function cutBefore(int $statements, ?\Closure $instead = null): self
    {
        $db = new self(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', getenv('DB_HOST'), getenv('DB_PORT'), getenv('DB_NAME')), getenv('DB_USER') ?: '', getenv('DB_PASSWORD') ?: '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $db->left = $statements;
        $db->instead = $instead;

        return $db;
    }

    public function exec(string $statement): int|false
    {
        if ($this->left-- === 0) {
            $this->instead === null ? throw new ConnectionLost("before: $statement") : ($this->instead)();
        }

        return parent::exec($statement);
    }
}
