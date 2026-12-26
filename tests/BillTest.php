<?php

declare(strict_types=1);

namespace Garden\Tests;

use Garden\Bill;
use PHPUnit\Framework\TestCase;

final class BillTest extends TestCase
{
    public function testAnExampleByHand(): void
    {
        // 300 m² at 0.35 and 10.5 m² at 0.28 are 107.94; with water 126.44; minus 10 % is 113.796.
        self::assertSame(
            [['Plot 2', '107.94'], ['water', '18.50'], ['Long membership', '-12.64'], ['Total', '113.80']],
            Bill::lines([['nr' => 2, 'area' => 3105, 'extras' => ['water']]], 2016, 2026),
        );
    }

    public function testTheDiscountStartsInTheTenthYear(): void
    {
        $plot = [['nr' => 1, 'area' => 1000, 'extras' => []]];

        self::assertSame(['Total', '35.00'], Bill::lines($plot, 2017, 2026)[1]);
        self::assertSame(['Total', '31.50'], Bill::lines($plot, 2016, 2026)[2]);
        self::assertSame(['Total', '31.50'], Bill::lines($plot, null, 2026)[2], 'unreadable date, see D6');
    }

    /**
     * The old code calculates with floating point numbers. Whole numbers give the same cents as it did up to PHP 8.3.
     * Since PHP 8.4, number_format() rounds some half cents down, so there the old code may be one cent lower. Decision D8.
     */
    public function testWholeNumbersGiveTheSameCentsAsTheOldFormula(): void
    {
        $prices = ['water' => 18.5, 'shed' => 12, 'power' => 24.9];
        $rounded = 0;
        for ($area = 1; $area <= 10_000; ++$area) {
            $meters = (float) (string) ($area / 10);
            $sum = $meters > 300 ? 300 * 0.35 + ($meters - 300) * 0.28 : $meters * 0.35;
            $extras = array_keys(array_filter($prices, static fn (string $name): bool => ($area + strlen($name)) % 3 !== 0, ARRAY_FILTER_USE_KEY));
            foreach ($extras as $name) {
                $sum += $prices[$name];
            }
            $lines = Bill::lines([['nr' => 1, 'area' => $area, 'extras' => $extras]], 2000, 2026);

            $old = number_format($sum * 0.9, 2);
            $exactHalfCent = (int) round($sum * 9_000) % 100 === 50;
            if (PHP_VERSION_ID >= 80400 && $exactHalfCent && $old !== end($lines)[1]) {
                $old = number_format((float) $old + 0.01, 2);
                ++$rounded;
            }
            self::assertSame($old, end($lines)[1], "area $area");
        }
        self::assertSame(PHP_VERSION_ID >= 80400, $rounded > 0, 'the exception above is needed');
    }
}
