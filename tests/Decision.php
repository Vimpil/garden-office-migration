<?php

declare(strict_types=1);

namespace Garden\Tests;

/** Every deliberate difference between the old and the new code. DECISIONS.md explains them. */
enum Decision: string
{
    case ShortDates = 'D1';
    case SpacesInExtras = 'D2';
    case TakenPlots = 'D3';
    case UnknownMember = 'D4';
    case SpecialCharacters = 'D5';
    case UnreadableDates = 'D6';
    case InvalidInput = 'D7';
    case HalfCents = 'D8';

    /** @return array<int, self> what must differ on the PHP version that runs the old application now */
    public static function expected(): array
    {
        return array_filter(self::cases(), static fn (self $case): bool => $case !== self::HalfCents || PHP_VERSION_ID >= 80400);
    }
}
