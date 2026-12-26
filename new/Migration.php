<?php

declare(strict_types=1);

namespace Garden;

use PDO;

/**
 * Moves hand-typed dates and comma lists into proper columns and tables while the old code keeps running.
 *
 *   original ─expand▶ expanded ─backfill▶ backfilled ─switch▶ switched ─contract▶ contracted
 *                                              ◀──back───
 *
 * At every moment exactly one side is written by the applications. Triggers copy to the other side,
 * so the old code needs no change and does not know that anything is happening.
 *
 * Every step may die at any point. Running it again finishes it.
 */
final readonly class Migration
{
    /**
     * Triggers keep the SQL mode in which they were created. The old application relies on the
     * forgiving mode, and a typing error in a date must not start to break its forms now.
     */
    private const TRIGGER_MODE = "SET SESSION sql_mode = 'NO_ZERO_DATE,NO_ZERO_IN_DATE'";

    /**
     * Each trigger knows both directions and asks one row which of them is valid. So changing the direction is one
     * UPDATE: it happens or it does not. Replacing the triggers instead would take many statements, and dying between
     * them would leave the two sides unconnected without anybody noticing.
     *
     * New to old: an unreadable text stays as it is until somebody enters a real date.
     */
    private const TRIGGERS = [
        'members_before_insert' => ['on' => 'BEFORE INSERT ON members',
            'old' => 'SET NEW.joined_on = {date:NEW.joined};',
            'new' => 'SET NEW.joined = {text:NEW.joined_on};'],
        'members_before_update' => ['on' => 'BEFORE UPDATE ON members',
            'old' => 'SET NEW.joined_on = {date:NEW.joined};',
            'new' => 'IF NOT NEW.joined_on <=> OLD.joined_on THEN SET NEW.joined = {text:NEW.joined_on};
                      ELSEIF NEW.joined <> OLD.joined THEN {refuse} END IF;'],
        'plots_before_insert' => ['on' => 'BEFORE INSERT ON plots',
            'old' => 'SET NEW.rented_on = {date:NEW.since};',
            'new' => 'SET NEW.since = {text:NEW.rented_on};'],
        'plots_before_update' => ['on' => 'BEFORE UPDATE ON plots',
            'old' => 'SET NEW.rented_on = {date:NEW.since};',
            'new' => 'IF NOT NEW.rented_on <=> OLD.rented_on THEN SET NEW.since = {text:NEW.rented_on};
                      ELSEIF NEW.since <> OLD.since OR NEW.extras <> OLD.extras AND NEW.extras <> {joined:NEW.nr} THEN {refuse} END IF;'],
        'plots_after_insert' => ['on' => 'AFTER INSERT ON plots', 'old' => '{turn} {list}', 'new' => ''],
        'plots_after_update' => ['on' => 'AFTER UPDATE ON plots', 'old' => '{turn} DELETE FROM plot_extras WHERE plot = NEW.nr; {list}', 'new' => ''],
        'extras_after_insert' => ['on' => 'AFTER INSERT ON plot_extras', 'old' => '', 'new' => 'UPDATE plots SET extras = {joined:NEW.plot} WHERE nr = NEW.plot;'],
        'extras_after_delete' => ['on' => 'AFTER DELETE ON plot_extras', 'old' => '', 'new' => 'UPDATE plots SET extras = {joined:OLD.plot} WHERE nr = OLD.plot;'],
    ];

    public function __construct(private PDO $db)
    {
    }

    public function stage(): string
    {
        $exists = $this->db->query("SHOW TABLES LIKE 'migration'")->fetchColumn();

        return ($exists === false ? false : $this->db->query('SELECT stage FROM migration')->fetchColumn()) ?: 'original';
    }

    /** New places appear beside the old ones, and every write from now on fills both. */
    public function expand(): void
    {
        $this->alone(function (): void {
            $this->expect('original', 'expanding');
            $this->db->exec(
                "CREATE TABLE IF NOT EXISTS migration (
                    only_row TINYINT NOT NULL PRIMARY KEY DEFAULT 1,
                    stage ENUM ('expanding', 'expanded', 'backfilled', 'switched', 'contracting', 'contracted') NOT NULL,
                    writes_go_to ENUM ('old', 'new') NOT NULL
                 ) ENGINE = InnoDB",
            );
            $this->db->exec("INSERT IGNORE INTO migration (stage, writes_go_to) VALUES ('expanding', 'old')");
            // At the end, because old code may read columns by position. INSTANT makes the server refuse instead of copying the table.
            $this->addDate('members', 'joined_on');
            $this->addDate('plots', 'rented_on');
            // Compared byte by byte, like in_array() of the old code: for other collations "Water" and "water" are the same extra.
            $this->db->exec(
                'CREATE TABLE IF NOT EXISTS plot_extras (
                    plot INT NOT NULL,
                    extra VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
                    position SMALLINT NOT NULL,
                    PRIMARY KEY (plot, extra),
                    FOREIGN KEY (plot) REFERENCES plots (nr) ON DELETE CASCADE
                 ) ENGINE = InnoDB',
            );
            $this->db->exec('CREATE TABLE IF NOT EXISTS extras_turn (only_row TINYINT NOT NULL PRIMARY KEY DEFAULT 1, n INT NOT NULL) ENGINE = InnoDB');
            $this->db->exec('INSERT IGNORE INTO extras_turn (n) VALUES (0)');
            $this->createTriggers();
            $this->proceed('expanding', 'expanded', 'old');
        });
    }

    /**
     * Fills the new places for old rows by touching them: the triggers do the work, so there is only
     * one conversion rule. Small batches keep locks short. After an interruption, simply run it again.
     *
     * @param \Closure(): void|null $afterBatch
     */
    public function backfill(int $batch = 500, ?\Closure $afterBatch = null): int
    {
        return $this->alone(function () use ($batch, $afterBatch): int {
            $this->expect('expanded', 'backfilled');
            $touched = 0;
            foreach (['members' => ['id', 'joined'], 'plots' => ['nr', 'since']] as $table => [$key, $column]) {
                $from = PHP_INT_MIN;
                while (($to = $this->endOfBatch($table, $key, $from, $batch)) !== null) {
                    $touched += $this->touch($table, $key, $column, $from, $to);
                    $from = $to;
                    $afterBatch?->__invoke();
                }
            }
            if ($this->stage() === 'expanded') {
                $this->proceed('expanded', 'backfilled', 'old');
            }

            return $touched;
        });
    }

    /**
     * From here the new code writes the new places. The old columns are still maintained, so going back is possible.
     *
     * Every write reads the direction with a shared lock. The UPDATE waits until the writes under way are finished,
     * and later writes wait for the UPDATE, so no write sees half of each direction.
     */
    public function switch(): void
    {
        $this->alone(function (): void {
            $this->expect('backfilled');
            $this->requireNoDifferences();
            $this->proceed('backfilled', 'switched', 'new');
        });
    }

    public function back(): void
    {
        $this->alone(function (): void {
            $this->expect('switched');
            $this->requireNoDifferences();
            $this->proceed('switched', 'backfilled', 'old');
        });
    }

    /** The only step that cannot be undone. Texts that were never readable as dates are kept in a table of their own. */
    public function contract(): void
    {
        $this->alone(function (): void {
            $this->expect('switched', 'contracting');
            if ($this->stage() === 'switched') {
                $this->requireNoDifferences();
                $this->db->exec(
                    'CREATE TABLE IF NOT EXISTS unreadable_dates (
                        source VARCHAR(20) NOT NULL, id INT NOT NULL, text VARCHAR(10) NOT NULL, PRIMARY KEY (source, id)
                     ) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4',
                );
                $this->db->exec("REPLACE INTO unreadable_dates SELECT 'members', id, joined FROM members WHERE joined_on IS NULL AND joined <> ''");
                $this->db->exec("REPLACE INTO unreadable_dates SELECT 'plots', nr, since FROM plots WHERE rented_on IS NULL AND since <> ''");
                $this->proceed('switched', 'contracting', 'new');
            }
            foreach (array_keys(self::TRIGGERS) as $name) {
                $this->db->exec("DROP TRIGGER IF EXISTS $name");
            }
            foreach (['members' => 'joined', 'plots' => 'since'] as $table => $column) {
                if ($this->hasColumn($table, $column)) {
                    $this->db->exec("ALTER TABLE $table DROP COLUMN $column" . ($table === 'plots' ? ', DROP COLUMN extras' : ''));
                }
            }
            $this->db->exec('DROP TABLE IF EXISTS extras_turn');
            $this->proceed('contracting', 'contracted', 'new');
        });
    }

    /**
     * Compares old and new places with a second implementation of the conversion, written in PHP,
     * so a mistake in the triggers cannot confirm itself.
     *
     * @phpstan-impure the applications write while we look
     *
     * @return array{differences: list<string>, unreadable: list<string>}
     */
    public function verify(): array
    {
        $this->expect('expanded', 'backfilled', 'switched');
        $differences = $unreadable = [];
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->beginTransaction();

        $dates = $this->db->query(
            "SELECT 'member' AS what, id, joined AS text, joined_on AS value FROM members UNION ALL SELECT 'plot', nr, since, rented_on FROM plots",
        );
        foreach ($dates as $row) {
            $expected = self::readDate($row['text']);
            if ($expected !== $row['value']) {
                $differences[] = "{$row['what']} {$row['id']}: \"{$row['text']}\" became " . ($row['value'] ?? 'empty');
            } elseif ($expected === null && $row['text'] !== '') {
                $unreadable[] = "{$row['what']} {$row['id']}: \"{$row['text']}\"";
            }
        }

        $lists = [];
        foreach ($this->db->query('SELECT plot, extra FROM plot_extras ORDER BY plot, position') as $row) {
            $lists[$row['plot']][] = $row['extra'];
        }
        foreach ($this->db->query('SELECT nr, extras FROM plots') as $row) {
            $expected = array_values(array_unique(array_filter(array_map(static fn (string $s): string => trim($s, ' '), explode(',', $row['extras'])), static fn (string $s): bool => $s !== '')));
            if ($expected !== ($lists[$row['nr']] ?? [])) {
                $differences[] = "plot {$row['nr']}: extras \"{$row['extras']}\" became \"" . implode(',', $lists[$row['nr']] ?? []) . '"';
            }
        }
        $this->db->commit();

        return ['differences' => $differences, 'unreadable' => $unreadable];
    }

    private static function readDate(string $text): ?string
    {
        if (!preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/D', $text, $m) || !checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    }

    /**
     * Two people, or a person and a release script, may start a step at the same time. The slower one would create the
     * triggers again while the faster one has already gone on, and dying there would leave the two sides unconnected.
     * The lock belongs to the connection, so it does not survive the process that holds it.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    private function alone(\Closure $work): mixed
    {
        $lock = "CONCAT('migration of ', MD5(DATABASE()))";
        // Two seconds, because the server may need a moment to notice that an earlier process has died.
        if ((int) $this->db->query("SELECT GET_LOCK($lock, 2)")->fetchColumn() !== 1) {
            throw new \LogicException('Another step of the migration is running');
        }
        try {
            return $work();
        } finally {
            $this->db->query("SELECT RELEASE_LOCK($lock)")->fetchAll();
        }
    }

    private function requireNoDifferences(): void
    {
        $differences = $this->verify()['differences'];
        if ($differences !== []) {
            throw new \RuntimeException(count($differences) . ' differences between old and new places, for example ' . $differences[0]);
        }
    }

    private function expect(string ...$stages): void
    {
        $stage = $this->stage();
        if (!in_array($stage, $stages, true)) {
            throw new \LogicException("This step is not possible in stage \"$stage\", only in: " . implode(', ', $stages));
        }
    }

    /** One statement, so the stage and the direction change together or not at all. */
    private function proceed(string $from, string $to, string $side): void
    {
        if ($this->db->exec("UPDATE migration SET stage = '$to', writes_go_to = '$side' WHERE stage = '$from'") !== 1) {
            throw new \LogicException("Somebody else has changed the stage. It is \"{$this->stage()}\" now");
        }
    }

    private function hasColumn(string $table, string $column): bool
    {
        return $this->db->query("SHOW COLUMNS FROM $table LIKE '$column'")->fetch() !== false;
    }

    private function addDate(string $table, string $column): void
    {
        if (!$this->hasColumn($table, $column)) {
            $this->db->exec("ALTER TABLE $table ADD COLUMN $column DATE NULL, ALGORITHM = INSTANT");
        }
    }

    private function createTriggers(): void
    {
        $mode = (string) $this->db->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $this->db->exec(self::TRIGGER_MODE);
        foreach (self::TRIGGERS as $name => ['on' => $on, 'old' => $old, 'new' => $new]) {
            $body = "$on FOR EACH ROW BEGIN DECLARE side VARCHAR(3);
                SELECT writes_go_to INTO side FROM migration LOCK IN SHARE MODE;
                IF side = 'old' THEN BEGIN $old END; ELSE BEGIN $new END; END IF; END";
            $body = preg_replace_callback('/{(\w+)(?::([\w.]+))?}/', static fn (array $m): string => self::sql($m[1], $m[2] ?? ''), $body);
            $this->db->exec("DROP TRIGGER IF EXISTS $name");
            $this->db->exec("CREATE TRIGGER $name $body");
        }
        $this->db->exec('SET SESSION sql_mode = ' . $this->db->quote($mode));
    }

    private static function sql(string $what, string $value): string
    {
        return match ($what) {
            // MariaDB would store 31.02.2015 as 0000-00-00. Calculating with it gives NULL, as in MySQL.
            // The second pattern refuses a line break at the end, which $ allows.
            'date' => "IF($value REGEXP '^[0-9]{1,2}[.][0-9]{1,2}[.][0-9]{4}\$' AND $value NOT REGEXP '[^0-9.]', STR_TO_DATE($value, '%d.%m.%Y') + INTERVAL 0 DAY, NULL)",
            'text' => "COALESCE(DATE_FORMAT($value, '%d.%m.%Y'), '')",
            'joined' => "COALESCE((SELECT GROUP_CONCAT(extra ORDER BY position SEPARATOR ',') FROM plot_extras WHERE plot = $value), '')",
            // A page of the old code that was forgotten must fail visibly. Otherwise its change would silently have no effect.
            'refuse' => "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The old columns are read only since the switch';",
            // DELETE and INSERT lock the gaps between rows at the default isolation level, so two people who change
            // neighboring plots would deadlock. The old code cannot be changed; instead its triggers take turns.
            'turn' => 'UPDATE extras_turn SET n = 1 - n;',
            // JSON_QUOTE first: a quotation mark typed into the field must not break the old form.
            'list' => "INSERT INTO plot_extras (plot, extra, position)
                       SELECT NEW.nr, TRIM(part) COLLATE utf8mb4_bin, MIN(n)
                         FROM JSON_TABLE(CONCAT('[', REPLACE(JSON_QUOTE(NEW.extras), ',', '\",\"'), ']'), '\$[*]' COLUMNS (n FOR ORDINALITY, part VARCHAR(100) PATH '\$')) parts
                        WHERE TRIM(part) <> '' GROUP BY TRIM(part) COLLATE utf8mb4_bin;",
            default => throw new \LogicException($what),
        };
    }

    private function endOfBatch(string $table, string $key, int $after, int $size): ?int
    {
        $statement = $this->db->prepare("SELECT MAX($key) FROM (SELECT $key FROM $table WHERE $key > ? ORDER BY $key LIMIT $size) batch");
        $statement->execute([$after]);
        $end = $statement->fetchColumn();

        return $end === null ? null : (int) $end;
    }

    /** Locks all rows of the batch before the first trigger runs, in the same order as every other writer: plot, then turn. */
    private function touch(string $table, string $key, string $column, int $from, int $to): int
    {
        $this->db->beginTransaction();
        $rows = $this->db->prepare("SELECT $key FROM $table WHERE $key > ? AND $key <= ? ORDER BY $key FOR UPDATE");
        $rows->execute([$from, $to]);
        $count = count($rows->fetchAll());
        $this->db->prepare("UPDATE $table SET $column = $column WHERE $key > ? AND $key <= ?")->execute([$from, $to]);
        $this->db->commit();

        return $count;
    }
}
