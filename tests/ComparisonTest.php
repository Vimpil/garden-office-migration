<?php

declare(strict_types=1);

namespace Garden\Tests;

use Garden\Migration;
use PHPUnit\Framework\Attributes\Depends;

/**
 * Sends the same requests to the old and the new code, on the same random data, and compares what a
 * person sees and what is stored. A difference is allowed only where a decision explains exactly this
 * case, and every decision must be needed at least once, so the list cannot become outdated.
 */
final class ComparisonTest extends DatabaseTestCase
{
    private const MEMBERS = 150;
    private const PLOTS = 300;

    private static int $seed;
    /** @var array<string, int> */
    private static array $used = [];
    /** @var array<int, array{name: string, joined: string}> */
    private static array $members = [];
    /** @var array<int, array{area: float, member: int, since: string, extras: string}> */
    private static array $plots = [];
    private static Site $old;
    private static Site $new;

    public static function setUpBeforeClass(): void
    {
        self::$seed = (int) (getenv('SEED') ?: random_int(1, 1_000_000));
        mt_srand(self::$seed);
        self::resetDatabase();
        self::randomOffice();
        $migration = new Migration(self::$db);
        $migration->expand();
        $migration->backfill();
        self::$old = new Site('');
        self::$new = new Site('plots,bill,rent');
    }

    public function testBills(): void
    {
        foreach (range(1, self::MEMBERS + 1) as $id) {
            foreach ([2024, 2026] as $year) {
                $request = ['member' => (string) $id, 'year' => (string) $year];
                $old = self::$old->get('bill', $request);
                $new = self::$new->get('bill', $request);
                if ($old->status === $new->status && $old->text() === $new->text()) {
                    continue;
                }
                $this->explain($this->whyBillsDiffer($id, $old, $new), "bill of member $id in $year", $old, $new);
            }
        }
        $this->addToAssertionCount(1);
    }

    public function testSearches(): void
    {
        $words = ['', 'a', 'E', 'water', 'SHED', 'water,shed', 'a%a', '_o', 'x y', '100%', 'nobody', "O'Hara", '<b>'];
        foreach ($words as $word) {
            $old = self::$old->get('plots', ['q' => $word]);
            $new = self::$new->get('plots', ['q' => $word]);
            $oldLines = explode("\n", $old->text());
            $newLines = explode("\n", $new->text());
            if (count($oldLines) !== count($newLines)) {
                $why = str_contains($word, "'") ? Decision::SpecialCharacters : (str_contains($word, ',') ? Decision::SpacesInExtras : null);
                $this->explain($why, "search \"$word\"", $old, $new);
                continue;
            }
            foreach ($oldLines as $i => $line) {
                if ($line !== $newLines[$i]) {
                    $nr = (int) trim(explode('|', $line)[1] ?? '');
                    $this->explain($this->whyRowsDiffer($nr), "search \"$word\", plot $nr", $old, $new);
                }
            }
        }
        $this->addToAssertionCount(1);
    }

    public function testRentingStoresTheSame(): void
    {
        $dates = ['01.04.2026', '1.4.2026', '30.02.2026', '15.10.2025', 'soon'];
        $extras = ['', 'water', 'water,shed', 'power', 'water, shed', 'bees'];
        for ($i = 0; $i < 250; ++$i) {
            $nr = mt_rand(1, self::PLOTS + 2);
            $form = [
                'nr' => (string) $nr,
                'member' => (string) mt_rand(1, self::MEMBERS + 5),
                'since' => $dates[mt_rand(0, 9) < 7 ? 0 : mt_rand(1, 4)],
                'extras' => $extras[mt_rand(0, 9) < 8 ? mt_rand(0, 3) : mt_rand(4, 5)],
            ];
            [$oldAnswer, $oldRow] = $this->rentAndUndo(self::$old, $form);
            [$newAnswer, $newRow] = $this->rentAndUndo(self::$new, $form);
            if ($oldAnswer->status === $newAnswer->status && $oldAnswer->text() === $newAnswer->text() && $oldRow === $newRow) {
                continue;
            }
            $current = self::$plots[$nr]['member'] ?? 0;
            $why = match (true) {
                in_array($form['since'], ['30.02.2026', 'soon'], true) || $form['extras'] === 'bees' => Decision::InvalidInput,
                (int) $form['member'] > self::MEMBERS => Decision::UnknownMember,
                $current !== 0 && $current !== (int) $form['member'] => Decision::TakenPlots,
                $form['since'] === '1.4.2026' => Decision::ShortDates,
                $form['extras'] === 'water, shed' => Decision::SpacesInExtras,
                default => null,
            };
            $this->explain($why, 'rent ' . json_encode($form), $oldAnswer, $newAnswer);
        }
        $this->addToAssertionCount(1);
    }

    public static function tearDownAfterClass(): void
    {
        ksort(self::$used);
        fwrite(STDERR, sprintf("\n[comparison] seed %d, explained differences: %s\n", self::$seed, http_build_query(self::$used, '', ', ')));
        self::$members = self::$plots = [];
    }

    #[Depends('testBills')]
    #[Depends('testSearches')]
    #[Depends('testRentingStoresTheSame')]
    public function testNoDecisionIsOutdated(): void
    {
        $unused = array_diff(array_column(Decision::expected(), 'value'), array_keys(self::$used));
        self::assertSame([], array_values($unused), 'these decisions explained nothing. SEED=' . self::$seed);
    }

    private function explain(?Decision $why, string $what, Answer $old, Answer $new): void
    {
        self::assertNotNull($why, "Unexplained difference: $what (SEED=" . self::$seed . ")\n--- old {$old->status}\n{$old->text()}\n--- new {$new->status}\n{$new->text()}");
        self::$used[$why->value] = (self::$used[$why->value] ?? 0) + 1;
    }

    private function whyBillsDiffer(int $id, Answer $old, Answer $new): ?Decision
    {
        $member = self::$members[$id] ?? null;
        if ($member === null) {
            return $new->status === 404 ? Decision::UnknownMember : null;
        }
        // The strict part: type the data correctly, ask the old code again, and it must agree with the new one.
        $corrected = $this->oldBillAfterCorrection($id, substr($old->text(), 5, 4));
        $differentCents = self::differentCents($corrected, $new);
        if ($differentCents === null || $differentCents > 0 && PHP_VERSION_ID < 80400) {
            return null;
        }
        $spaces = array_filter(self::$plots, static fn (array $plot): bool => $plot['member'] === $id && str_contains($plot['extras'], ' '));

        return match (true) {
            $differentCents > 0 => Decision::HalfCents,
            $spaces !== [] => Decision::SpacesInExtras,
            self::isUnreadable($member['joined']) => Decision::UnreadableDates,
            strlen($member['joined']) < 10 => Decision::ShortDates,
            str_contains($member['name'], '<') => Decision::SpecialCharacters,
            default => null,
        };
    }

    /** How many amounts differ by exactly one cent, or null if anything else differs. */
    private static function differentCents(Answer $old, Answer $new): ?int
    {
        [$oldLines, $newLines] = array_map(static fn (Answer $a): array => array_values(preg_grep('/^\|/', explode("\n", $a->text())) ?: []), [$old, $new]);
        $different = 0;
        foreach ($oldLines + $newLines as $i => $line) {
            [$oldParts, $newParts] = [explode('|', $oldLines[$i] ?? ''), explode('|', $newLines[$i] ?? '')];
            if ($oldParts === $newParts) {
                continue;
            }
            [$a, $b] = array_map(static fn (array $parts): int => (int) preg_replace('/[^0-9-]/', '', (string) end($parts)), [$oldParts, $newParts]);
            if (array_slice($oldParts, 0, -1) !== array_slice($newParts, 0, -1) || abs($a - $b) !== 1) {
                return null;
            }
            ++$different;
        }

        return $different;
    }

    private function oldBillAfterCorrection(int $id, string $year): Answer
    {
        $joined = self::$members[$id]['joined'];
        // D6: a member with an unreadable date keeps the discount, like somebody who joined long ago.
        $correct = self::isUnreadable($joined) ? '01.01.1900' : vsprintf('%02d.%02d.%04d', explode('.', $joined));
        self::$db->prepare('UPDATE members SET joined = ? WHERE id = ?')->execute([$correct, $id]);
        self::$db->exec("UPDATE plots SET extras = REPLACE(extras, ' ', '') WHERE member = $id");
        try {
            return self::$old->get('bill', ['member' => (string) $id, 'year' => $year]);
        } finally {
            self::$db->prepare('UPDATE members SET joined = ? WHERE id = ?')->execute([$joined, $id]);
            foreach (self::$plots as $nr => $plot) {
                if ($plot['member'] === $id) {
                    self::$db->prepare('UPDATE plots SET extras = ? WHERE nr = ?')->execute([$plot['extras'], $nr]);
                }
            }
        }
    }

    private static function isUnreadable(string $date): bool
    {
        return strlen($date) < 7 || str_starts_with($date, '31.02');
    }

    private function whyRowsDiffer(int $nr): ?Decision
    {
        $plot = self::$plots[$nr] ?? null;

        return match (true) {
            $plot === null => null,
            str_contains($plot['extras'], ' ') => Decision::SpacesInExtras,
            str_contains(self::$members[$plot['member']]['name'] ?? '', '<') => Decision::SpecialCharacters,
            $plot['since'] === 'spring' => Decision::UnreadableDates,
            strlen($plot['since']) < 10 => Decision::ShortDates,
            default => null,
        };
    }

    /**
     * @param array<string, string> $form
     *
     * @return array{Answer, array<string, mixed>}
     */
    private function rentAndUndo(Site $site, array $form): array
    {
        $before = self::plot((int) $form['nr']);
        $answer = $site->post('rent', $form);
        $after = self::plot((int) $form['nr']);
        if ($before !== []) {
            self::$db->prepare('UPDATE plots SET member = ?, since = ?, extras = ? WHERE nr = ?')
                ->execute([$before['member'], $before['since'], $before['extras'], $form['nr']]);
        }

        return [$answer, $after];
    }

    private static function randomOffice(): void
    {
        $names = ['Ada', 'Ben', 'Cleo', 'Dora', 'Emil', 'Finn', 'Greta', "Hugh O'Hara", 'Ines <b>Inc</b>', 'Jörg'];
        $date = static fn (): string => match (mt_rand(1, 12)) {
            1 => sprintf('%d.%d.%d', mt_rand(1, 9), mt_rand(1, 9), mt_rand(2005, 2025)),
            2 => ['1998', '', '31.02.2015'][mt_rand(0, 2)],
            default => sprintf('%02d.%02d.%d', mt_rand(1, 28), mt_rand(1, 12), mt_rand(2000, 2025)),
        };
        $extras = ['', '', 'water', 'water,shed', 'water,shed,power', 'power,water', 'water, shed', 'shed', 'Water,water', 'é,e,🌻,🌼'];

        self::$db->beginTransaction();
        $insert = self::$db->prepare('INSERT INTO members (id, name, joined) VALUES (?, ?, ?)');
        for ($id = 1; $id <= self::MEMBERS; ++$id) {
            self::$members[$id] = ['name' => $names[mt_rand(0, 9)] . " $id", 'joined' => $date()];
            $insert->execute([$id, ...array_values(self::$members[$id])]);
        }
        $insert = self::$db->prepare('INSERT INTO plots (nr, area, member, since, extras) VALUES (?, ?, ?, ?, ?)');
        for ($nr = 1; $nr <= self::PLOTS; ++$nr) {
            $member = mt_rand(1, 10) <= 2 ? 0 : mt_rand(1, self::MEMBERS);
            $since = mt_rand(1, 15) === 1 ? 'spring' : $date();
            self::$plots[$nr] = [
                'area' => mt_rand(500, 6000) / 10,
                'member' => $member,
                'since' => $member === 0 ? '' : ($since === '1998' || $since === '' || $since === '31.02.2015' ? 'spring' : $since),
                'extras' => $member === 0 ? '' : $extras[mt_rand(0, 9)],
            ];
            $insert->execute([$nr, ...array_values(self::$plots[$nr])]);
        }
        self::$db->commit();
    }
}
