<?php

declare(strict_types=1);

namespace Garden\Tests;

use Garden\Connection;
use Garden\Migration;
use Garden\Office;
use PHPUnit\Framework\Attributes\TestWith;

final class MigrationTest extends DatabaseTestCase
{
    private Migration $migration;

    /** @var list<string> */
    private array $stopFiles = [];

    protected function setUp(): void
    {
        self::resetDatabase();
        self::smallExample();
        $this->migration = new Migration(self::$db);
    }

    /** Also after a failure: PHP waits for its child processes, and the writers would never end. */
    protected function tearDown(): void
    {
        array_map(touch(...), $this->stopFiles);
        usleep($this->stopFiles === [] ? 0 : 200_000);
        array_map(unlink(...), $this->stopFiles);
        $this->stopFiles = [];
    }

    public function testNothingIsLostWhileBothVersionsAreInUse(): void
    {
        // Enough rows for many batches, and 60 plots which the writers change all the time.
        self::$db->beginTransaction();
        for ($n = 1; $n <= 3000; ++$n) {
            self::$db->exec("INSERT INTO members (name, joined) VALUES ('x', '01.02.2003')");
            self::$db->exec("INSERT INTO plots (nr, area, extras) VALUES (100 + $n, 100, 'water,shed')");
        }
        self::$db->commit();
        $pause = static fn () => usleep(300_000);

        // Old and new code write side by side while the structure grows and old rows are filled.
        $writers = [$this->writer('', 101), $this->writer('', 121)];
        $pause();
        $this->migration->expand();
        $writers[] = $this->writer('plots,bill,rent', 141);
        $this->migration->backfill(50, static fn () => usleep(2_000));
        $pause();
        $promised = $this->stop(...array_splice($writers, 0, 2));

        // The old code is no longer used for writing. The new code continues while the direction changes again and again.
        $writers[] = $this->writer('plots,bill,rent', 161);
        for ($i = 0; $i < 15; ++$i) {
            $this->migration->switch();
            $this->migration->back();
        }
        $this->migration->switch();
        $pause();
        self::assertSame([], $this->migration->verify()['differences']);
        $promised += $this->stop(...$writers);

        self::assertSame([], $this->migration->verify()['differences']);
        foreach ($promised as $nr => $form) {
            $row = self::plot($nr);
            self::assertSame([(int) $form['member'], $form['since'], $form['extras']], [$row['member'], $row['since'], $row['extras']], "plot $nr, old columns");
        }
        $this->migration->contract();
        $found = array_column((new Office(self::$db))->search(''), null, 'nr');
        foreach ($promised as $nr => $form) {
            self::assertSame([(int) $form['member'], $form['since'], $form['extras']], [$found[$nr]['member'], $found[$nr]['since'], $found[$nr]['extras']], "plot $nr, new columns");
        }
    }

    public function testAnInterruptedBackfillIsSimplyRepeated(): void
    {
        $this->migration->expand();
        try {
            $this->migration->backfill(2, static fn () => throw new \RuntimeException('connection lost'));
            self::fail('the interruption did not happen');
        } catch (\RuntimeException) {
        }
        self::assertSame('expanded', $this->migration->stage());
        self::assertNotSame([], $this->migration->verify()['differences']);

        $this->migration->backfill(2);
        self::assertSame([], $this->migration->verify()['differences']);
    }

    /** @param list<string> $before */
    #[TestWith([[], 'expand', 'expanded'])]
    #[TestWith([['expand', 'backfill'], 'switch', 'switched'])]
    #[TestWith([['expand', 'backfill', 'switch'], 'back', 'backfilled'])]
    #[TestWith([['expand', 'backfill', 'switch'], 'contract', 'contracted'])]
    public function testEveryStepMayDieAnywhereAndIsSimplyRepeated(array $before, string $step, string $after): void
    {
        $deaths = 0;
        for ($statements = 0; ; ++$statements) {
            $this->setUp();
            foreach ($before as $earlier) {
                $this->migration->$earlier();
            }
            $stage = $this->migration->stage();
            try {
                (new Migration(DyingConnection::cutBefore($statements)))->$step();
                break;
            } catch (ConnectionLost) {
                ++$deaths;
            }

            // The office goes on working with whatever the dead process has left behind.
            if ($stage !== 'original') {
                self::assertNull((new Office(self::$db))->rent(4, 1, new \DateTimeImmutable('2026-04-01'), ['shed', 'water']));
            }
            if (in_array($this->migration->stage(), ['backfilled', 'switched'], true)) {
                self::assertSame([], $this->migration->verify()['differences'], "both sides must stay connected after $statements statements");
            }

            $this->migration->$step();
            self::assertSame($after, $this->migration->stage(), "died after $statements statements");
            if ($step === 'expand') {
                $this->migration->backfill();
            }
            if ($step === 'contract') {
                self::assertSame(3, self::$db->query('SELECT COUNT(*) FROM unreadable_dates')->fetchColumn());
                self::assertSame('water,shed', (new Office(self::$db))->search('Ada')[0]['extras']);
            } else {
                self::assertSame([], $this->migration->verify()['differences']);
            }
        }
        self::assertSame($after, $this->migration->stage());
        self::assertGreaterThan(0, $deaths);
    }

    public function testTheSwitchWaitsForChangesThatAreUnderWay(): void
    {
        $this->migration->expand();
        $this->migration->backfill();
        $clerk = Connection::fromEnvironment();
        $clerk->beginTransaction();
        $clerk->exec("UPDATE plots SET extras = 'power' WHERE nr = 5");

        self::$db->exec('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $this->migration->switch();
            self::fail('the direction changed in the middle of a change');
        } catch (\PDOException $error) {
            self::assertSame(1205, $error->errorInfo[1] ?? null);
        }
        self::assertSame('backfilled', $this->migration->stage());

        $clerk->commit();
        $this->migration->switch();
        self::assertSame([], $this->migration->verify()['differences']);
    }

    /** Plots 4 and 5 have no extras, so their triggers work in the same gap of the new table. */
    public function testTwoPeopleWhoChangeNeighboringPlotsDoNotBlockEachOther(): void
    {
        $this->migration->expand();
        [$first, $second] = [Connection::fromEnvironment(), Connection::fromEnvironment()];
        foreach ([$first, $second] as $clerk) {
            $clerk->exec('SET SESSION innodb_lock_wait_timeout = 1');
            $clerk->beginTransaction();
        }
        $first->exec("UPDATE plots SET extras = ' ' WHERE nr = 4");
        try {
            $second->exec("UPDATE plots SET extras = 'power' WHERE nr = 5");
            self::fail('the second clerk did not wait');
        } catch (\PDOException $error) {
            self::assertSame(1205, $error->errorInfo[1] ?? null);
        }

        // Without turns, the second clerk would already hold a lock that the first one needs now. That is a deadlock.
        $first->exec("UPDATE plots SET extras = 'water' WHERE nr = 4");
        $first->commit();
        $second->exec("UPDATE plots SET extras = 'power' WHERE nr = 5");
        $second->commit();
        self::assertSame(['water', 'power'], [self::plot(4)['extras'], self::plot(5)['extras']]);
    }

    public function testAForgottenOldPageFailsVisiblyAfterTheSwitch(): void
    {
        $this->migration->expand();
        $this->migration->backfill();
        $this->migration->switch();
        $site = new Site('');

        $form = ['nr' => '5', 'member' => '6', 'since' => '02.01.2020', 'extras' => ''];
        self::assertStringContainsString('saved', $site->post('rent', $form)->text(), 'nothing changes, so nothing gets lost');
        foreach ([['since' => '03.03.2026'], ['extras' => 'power']] as $change) {
            self::assertStringContainsString('Database error', $site->post('rent', $change + $form)->text());
        }
        self::assertSame(['02.01.2020', ''], [self::plot(5)['since'], self::plot(5)['extras']]);
        self::assertStringContainsString('Finn', $site->get('plots')->text(), 'reading still works');
    }

    /** @param list<string> $stored */
    #[TestWith(['Water,water', ['Water', 'water']])]
    #[TestWith(['é,e,E', ['é', 'e', 'E']])]
    #[TestWith(['ß,ss', ['ß', 'ss']])]
    #[TestWith(['🌻,🌼', ['🌻', '🌼']])]
    #[TestWith(["water,\tshed", ['water', "\tshed"]])]
    #[TestWith([',,water, ,water ,', ['water']])]
    #[TestWith(['wa"ter,[b\\,', ['wa"ter', '[b\\']])]
    public function testStrangeExtrasNeitherBreakTheOldFormNorBlockTheSwitch(string $typed, array $stored): void
    {
        $this->migration->expand();
        $this->migration->backfill();
        self::$db->prepare("UPDATE plots SET extras = ?, since = '1.1.2019\n' WHERE nr = 4")->execute([$typed]);

        self::assertSame($stored, self::$db->query('SELECT extra FROM plot_extras WHERE plot = 4 ORDER BY position')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertContains("plot 4: \"1.1.2019\n\"", $this->migration->verify()['unreadable']);
        $this->migration->switch();
    }

    public function testUnreadableDatesAreReportedAndSurvive(): void
    {
        $this->migration->expand();
        $this->migration->backfill();
        self::assertSame(
            ['member 3: "31.02.2015"', 'member 4: "1998"', 'plot 3: "spring"'],
            $this->migration->verify()['unreadable'],
        );

        $this->migration->switch();
        self::$db->exec("UPDATE members SET name = 'Cleo Marsh-Lind' WHERE id = 3");
        self::assertSame('31.02.2015', self::$db->query('SELECT joined FROM members WHERE id = 3')->fetchColumn(), 'an unrelated change must not erase the text');

        $this->migration->contract();
        self::assertSame(
            ['31.02.2015', '1998', 'spring'],
            self::$db->query('SELECT text FROM unreadable_dates ORDER BY source, id')->fetchAll(\PDO::FETCH_COLUMN),
        );
    }

    public function testATypingErrorInTheOldFormDoesNotBreakItDuringTheMigration(): void
    {
        $this->migration->expand();
        $site = new Site('');

        self::assertStringContainsString('saved', $site->post('rent', ['nr' => '4', 'member' => '1', 'since' => '31.02.2026', 'extras' => 'wa"ter,[b\\\\,,'])->text());
        self::assertSame('31.02.2026', self::plot(4)['since']);
        self::assertNull(self::plot(4)['rented_on']);
        self::assertSame(['wa"ter', '[b\\'], self::$db->query('SELECT extra FROM plot_extras WHERE plot = 4 ORDER BY position')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testTheSwitchIsRefusedWhenTheTwoSidesDiffer(): void
    {
        $this->migration->expand();
        $this->migration->backfill();
        self::$db->exec("DELETE FROM plot_extras WHERE plot = 1 AND extra = 'shed'");

        $this->expectExceptionMessage('plot 1: extras "water,shed" became "water"');
        $this->migration->switch();
    }

    /** @param list<string> $before */
    #[TestWith([[], 'expand', 'expand'])]
    #[TestWith([['expand', 'backfill'], 'switch', 'backfill'])]
    #[TestWith([['expand', 'backfill', 'switch'], 'contract', 'back'])]
    public function testTwoStepsNeverRunAtTheSameTime(array $before, string $running, string $second): void
    {
        foreach ($before as $earlier) {
            $this->migration->$earlier();
        }
        $refused = null;
        $slow = DyingConnection::cutBefore(0, function () use ($second, &$refused): void {
            try {
                (new Migration(Connection::fromEnvironment()))->$second();
            } catch (\LogicException $error) {
                $refused = $error->getMessage();
            }
        });
        (new Migration($slow))->$running();

        self::assertSame('Another step of the migration is running', $refused);
        self::assertContains($this->migration->stage(), ['expanded', 'switched', 'contracted'], 'the first one was not disturbed');
    }

    public function testStepsOnlyWorkInTheirOrder(): void
    {
        foreach (['backfill', 'switch', 'back', 'contract'] as $step) {
            try {
                $this->migration->$step();
                self::fail("$step was possible at the start");
            } catch (\LogicException $refused) {
                self::assertStringContainsString('"original"', $refused->getMessage());
            }
        }
        $this->migration->expand();
        $this->expectException(\LogicException::class);
        $this->migration->switch();
    }

    /** @return array{resource, resource, string} */
    private function writer(string $newPages, int $firstPlot): array
    {
        $this->stopFiles[] = $stopFile = sys_get_temp_dir() . '/garden-stop-' . bin2hex(random_bytes(6));
        $process = proc_open([PHP_BINARY, __DIR__ . '/writer.php', $newPages, (string) $firstPlot, $stopFile], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
        self::assertIsResource($process);

        return [$process, $pipes[1], $stopFile];
    }

    /**
     * @param array{resource, resource, string} ...$writers
     *
     * @return array<int, array<string, string>>
     */
    private function stop(array ...$writers): array
    {
        $promised = [];
        foreach ($writers as [$process, $output, $stopFile]) {
            touch($stopFile);
            $result = json_decode((string) stream_get_contents($output), true);
            self::assertSame(0, proc_close($process), 'a writer got an error');
            self::assertGreaterThan(20, $result['writes']);
            $promised += $result['promised'];
        }

        return $promised;
    }
}
