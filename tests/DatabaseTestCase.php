<?php

declare(strict_types=1);

namespace Garden\Tests;

use Garden\Connection;
use PDO;
use PHPUnit\Framework\TestCase;

abstract class DatabaseTestCase extends TestCase
{
    protected static PDO $db;

    /** Every test begins with the database exactly as the old application knows it. */
    protected static function resetDatabase(): void
    {
        self::$db = Connection::fromEnvironment();
        $name = (string) self::$db->query('SELECT DATABASE()')->fetchColumn();
        if (!str_ends_with($name, '_test')) {
            self::fail("Refusing to empty database \"$name\": its name must end in _test.");
        }
        self::$db->exec('DROP TABLE IF EXISTS unreadable_dates, plot_extras, extras_turn, plots, members, migration');
        self::$db->exec((string) file_get_contents(__DIR__ . '/../schema/original.sql'));
    }

    protected static function smallExample(): void
    {
        self::$db->exec(
            "INSERT INTO members (id, name, joined) VALUES
                (1, 'Ada Vogel', '24.03.2011'), (2, 'Ben Oduya', '1.5.2019'), (3, 'Cleo Marsh', '31.02.2015'),
                (4, 'Dora Lind', '1998'), (5, 'Emil Roth', ''), (6, 'Finn O''Hara', '02.01.2020')",
        );
        self::$db->exec(
            "INSERT INTO plots (nr, area, member, since, extras) VALUES
                (1, 251.3, 1, '24.03.2011', 'water,shed'), (2, 310.5, 2, '1.5.2019', 'water, shed'),
                (3, 100, 3, 'spring', 'power,power'), (4, 99.9, 0, '', ''), (5, 180, 6, '02.01.2020', ''),
                (6, 420, 6, '15.06.2021', 'water,shed,power'), (7, 75.5, 4, '01.01.1998', 'bees')",
        );
    }

    /** @return array<string, mixed> */
    protected static function plot(int $nr): array
    {
        return self::$db->query("SELECT * FROM plots WHERE nr = $nr")->fetch() ?: [];
    }
}
