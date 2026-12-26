<?php

declare(strict_types=1);

namespace Garden;

/**
 * The yearly bill. The rules are those of the old application, calculated in whole numbers.
 *
 * Amounts inside are in hundredths of a cent. Like the old application, the total is made from
 * the exact values and not from the rounded lines, so the lines may differ from it by a cent.
 */
final readonly class Bill
{
    private const RATE = 35;            // cents per square meter
    private const RATE_BIG = 28;        // cents per square meter above BIG
    private const BIG = 3000;           // tenths of a square meter
    private const EXTRAS = ['water' => 1850, 'shed' => 1200, 'power' => 2490];
    private const YEARS_FOR_DISCOUNT = 10;

    /**
     * @param list<array{nr: int, area: int, extras: list<string>}> $plots area in tenths of a square meter
     *
     * @return list<array{string, string}>
     */
    public static function lines(array $plots, ?int $joinedYear, int $year): array
    {
        $lines = [];
        $sum = 0;
        foreach ($plots as $plot) {
            $price = (min($plot['area'], self::BIG) * self::RATE + max($plot['area'] - self::BIG, 0) * self::RATE_BIG) * 10;
            $lines[] = ["Plot {$plot['nr']}", self::euros($price)];
            $sum += $price;
            foreach (self::EXTRAS as $extra => $cents) {
                if (in_array($extra, $plot['extras'], true)) {
                    $lines[] = [$extra, self::euros($cents * 100)];
                    $sum += $cents * 100;
                }
            }
        }
        // An unreadable date gave the discount before, and it still does until the office corrects the date.
        if ($joinedYear === null || $year - $joinedYear >= self::YEARS_FOR_DISCOUNT) {
            $discount = intdiv($sum, 10);
            $lines[] = ['Long membership', '-' . self::euros($discount)];
            $sum -= $discount;
        }
        $lines[] = ['Total', self::euros($sum)];

        return $lines;
    }

    private static function euros(int $hundredthsOfCents): string
    {
        $cents = intdiv($hundredthsOfCents + 50, 100);

        return number_format(intdiv($cents, 100)) . sprintf('.%02d', $cents % 100);
    }
}
