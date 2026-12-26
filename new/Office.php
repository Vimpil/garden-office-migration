<?php

declare(strict_types=1);

namespace Garden;

use PDO;

/**
 * Reads only the new columns and tables. Where it writes depends on the stage of the migration,
 * because at any time exactly one side is written and triggers copy to the other.
 */
final readonly class Office
{
    public const OLD_FORMAT = '%d.%m.%Y';

    public function __construct(private PDO $db)
    {
    }

    /** @return array{id: int, name: string, joinedYear: int|null}|null */
    public function member(int $id): ?array
    {
        $row = $this->run('SELECT name, YEAR(joined_on) AS joined FROM members WHERE id = ?', [$id])->fetch();

        return $row === false ? null : ['id' => $id, 'name' => $row['name'], 'joinedYear' => $row['joined'] === null ? null : (int) $row['joined']];
    }

    /** @return list<array{nr: int, area: int, extras: list<string>}> */
    public function plotsOf(int $member): array
    {
        $plots = [];
        $rows = $this->run(
            'SELECT p.nr, ROUND(p.area * 10) AS area, e.extra FROM plots p LEFT JOIN plot_extras e ON e.plot = p.nr WHERE p.member = ? ORDER BY p.nr, e.position',
            [$member],
        );
        foreach ($rows as $row) {
            $plots[$row['nr']] ??= ['nr' => (int) $row['nr'], 'area' => (int) $row['area'], 'extras' => []];
            if ($row['extra'] !== null) {
                $plots[$row['nr']]['extras'][] = (string) $row['extra'];
            }
        }

        return array_values($plots);
    }

    /** @return list<array{nr: int, area: float, member: int, name: string, since: string, extras: string}> */
    public function search(string $text): array
    {
        $rows = $this->run(
            "SELECT * FROM (
                SELECT p.nr, p.area, p.member, COALESCE(m.name, '') AS name, COALESCE(DATE_FORMAT(p.rented_on, '" . self::OLD_FORMAT . "'), '') AS since,
                       COALESCE((SELECT CONVERT(GROUP_CONCAT(e.extra ORDER BY e.position SEPARATOR ',') USING utf8mb4) FROM plot_extras e WHERE e.plot = p.nr), '') AS extras
                  FROM plots p LEFT JOIN members m ON m.id = p.member
             ) found WHERE ? = '' OR name LIKE ? OR extras LIKE ? ORDER BY nr",
            [$text, "%$text%", "%$text%"],
        );
        $found = [];
        foreach ($rows as $row) {
            $found[] = [
                'nr' => (int) $row['nr'], 'area' => (float) $row['area'], 'member' => (int) $row['member'],
                'name' => (string) $row['name'], 'since' => (string) $row['since'], 'extras' => (string) $row['extras'],
            ];
        }

        return $found;
    }

    /**
     * Returns null when saved, or the reason why not.
     *
     * @param list<string> $extras
     */
    public function rent(int $nr, int $member, \DateTimeImmutable $since, array $extras): ?string
    {
        for ($try = 1; ; ++$try) {
            $this->db->beginTransaction();
            try {
                $reason = $this->rentLocked($nr, $member, $since, $extras);
                $reason === null ? $this->db->commit() : $this->db->rollBack();

                return $reason;
            } catch (\Throwable $error) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                // The server may sacrifice this transaction to end a deadlock, for example with an old page that changes
                // a neighboring plot. Then it has undone everything, and it is safe to start again.
                $deadlock = $error instanceof \PDOException && ($error->errorInfo[1] ?? 0) === 1213;
                if (!$deadlock || $try === 5) {
                    throw $error;
                }
                usleep(random_int(5_000, 30_000));
            }
        }
    }

    /** @param list<string> $extras */
    private function rentLocked(int $nr, int $member, \DateTimeImmutable $since, array $extras): ?string
    {
        // The shared lock keeps the stage from changing under this transaction.
        $newIsWritten = $this->run('SELECT writes_go_to FROM migration LOCK IN SHARE MODE')->fetchColumn() === 'new';

        $plot = $this->run('SELECT member FROM plots WHERE nr = ? FOR UPDATE', [$nr])->fetch();
        if ($plot === false) {
            return 'No such plot';
        }
        if ($this->run('SELECT 1 FROM members WHERE id = ?', [$member])->fetchColumn() === false) {
            return 'No such member';
        }
        if (!in_array((int) $plot['member'], [0, $member], true)) {
            return 'This plot is rented by another member';
        }

        if (!$newIsWritten) {
            $this->run('UPDATE plots SET member = ?, since = ?, extras = ? WHERE nr = ?', [$member, $since->format('d.m.Y'), implode(',', $extras), $nr]);

            return null;
        }
        $this->run('UPDATE plots SET member = ?, rented_on = ? WHERE nr = ?', [$member, $since->format('Y-m-d'), $nr]);
        $this->run('DELETE FROM plot_extras WHERE plot = ?', [$nr]);
        foreach ($extras as $position => $extra) {
            $this->run('INSERT INTO plot_extras (plot, extra, position) VALUES (?, ?, ?)', [$nr, $extra, $position + 1]);
        }

        return null;
    }

    /** @param list<scalar> $values */
    private function run(string $sql, array $values = []): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($values);

        return $statement;
    }
}
