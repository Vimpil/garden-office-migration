<?php

declare(strict_types=1);

namespace Garden\Tests;

use Garden\Migration;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The old application, recorded before anything was changed: also its mistakes, because people may rely on them.
 * RECORD=1 writes the recordings again; the difference then shows in version control.
 *
 * Recorded with PHP 8.3. On PHP 8.4 the unchanged old code prints one amount differently: 75.5 m² at 0.35 are 26.425,
 * and number_format() no longer rounds the half cent up, because the floating point number is a little smaller. See D8.
 *
 * The same recordings are checked again in every stage of the migration that the old code must survive.
 */
final class OldBehaviorTest extends DatabaseTestCase
{
    /** @return iterable<string, array{string, array<string, string>}> */
    private static function requests(): iterable
    {
        yield 'all plots' => ['GET plots', []];
        yield 'search by name' => ['GET plots', ['q' => 'ada']];
        yield 'search by extra' => ['GET plots', ['q' => 'shed']];
        yield 'search with a wildcard' => ['GET plots', ['q' => 'e%o']];
        yield 'search with an apostrophe' => ['GET plots', ['q' => "O'Hara"]];
        yield 'bill with discount' => ['GET bill', ['member' => '1', 'year' => '2026']];
        yield 'bill in the first year with discount' => ['GET bill', ['member' => '1', 'year' => '2021']];
        yield 'bill in the last year without discount' => ['GET bill', ['member' => '1', 'year' => '2020']];
        yield 'bill for a date without leading zeros' => ['GET bill', ['member' => '2', 'year' => '2026']];
        yield 'bill for two plots' => ['GET bill', ['member' => '6', 'year' => '2026']];
        yield 'bill for a member who typed only a year' => ['GET bill', ['member' => '4', 'year' => '2026']];
        yield 'bill without plots' => ['GET bill', ['member' => '5', 'year' => '2026']];
        yield 'bill for nobody' => ['GET bill', ['member' => '99', 'year' => '2026']];
        yield 'rent a free plot' => ['POST rent', ['nr' => '4', 'member' => '5', 'since' => '01.04.2026', 'extras' => 'water']];
        yield 'rent a plot that is taken' => ['POST rent', ['nr' => '5', 'member' => '1', 'since' => '1.4.2026', 'extras' => 'power']];
        yield 'rent an unknown plot' => ['POST rent', ['nr' => '77', 'member' => '1', 'since' => '01.04.2026', 'extras' => '']];
        yield 'all plots afterwards' => ['GET plots', []];
    }

    #[TestWith(['original'])]
    #[TestWith(['expanded'])]
    #[TestWith(['backfilled'])]
    #[TestWith(['switched and back'])]
    public function testTheOldApplicationBehavesAsRecorded(string $stage): void
    {
        self::resetDatabase();
        self::smallExample();
        $migration = new Migration(self::$db);
        $steps = ['original' => [], 'expanded' => ['expand'], 'backfilled' => ['expand', 'backfill'], 'switched and back' => ['expand', 'backfill', 'switch', 'back']];
        foreach ($steps[$stage] as $step) {
            $migration->$step();
        }

        $site = new Site('');
        $seen = '';
        foreach (self::requests() as $name => [$request, $values]) {
            [$method, $page] = explode(' ', $request);
            $answer = $method === 'GET' ? $site->get($page, $values) : $site->post($page, $values);
            $seen .= "=== $name\n{$answer->status}\n{$answer->text()}\n";
        }

        $file = __DIR__ . '/recorded/old-application.txt';
        if ($stage === 'original' && getenv('RECORD') === '1') {
            self::assertLessThan(80400, PHP_VERSION_ID, 'record with PHP 8.3, see above');
            file_put_contents($file, $seen);
        }
        $recorded = (string) file_get_contents($file);
        if (PHP_VERSION_ID >= 80400) {
            $recorded = str_replace('| Plot 7 | 26.43', '| Plot 7 | 26.42', $recorded, $changed);
            self::assertSame(1, $changed);
        }
        self::assertSame($recorded, $seen);
    }
}
