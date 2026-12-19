<?php

declare(strict_types=1);

namespace App\Tests\Service\Calendar;

use App\Service\Calendar\FrenchPublicHolidays;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FrenchPublicHolidaysTest extends TestCase
{
    /** @return iterable<string, array{int, string}> */
    public static function easterSundays(): iterable
    {
        yield '2024' => [2024, '2024-03-31'];
        yield '2025' => [2025, '2025-04-20'];
        yield '2026' => [2026, '2026-04-05'];
        yield '2027' => [2027, '2027-03-28'];
        yield '2038, Pâques le plus tardif du siècle' => [2038, '2038-04-25'];
    }

    #[DataProvider('easterSundays')]
    public function testEasterSunday(int $year, string $easter): void
    {
        self::assertSame($easter, new FrenchPublicHolidays()->easter($year)->format('Y-m-d'));
    }

    public function testElevenHolidaysOfTheYear(): void
    {
        self::assertSame([
            '2027-01-01', '2027-03-29', '2027-05-01', '2027-05-06', '2027-05-08', '2027-05-17',
            '2027-07-14', '2027-08-15', '2027-11-01', '2027-11-11', '2027-12-25',
        ], new FrenchPublicHolidays()->forYear(2027));
    }

    public function testIsHoliday(): void
    {
        $holidays = new FrenchPublicHolidays();

        self::assertTrue($holidays->isHoliday(new \DateTimeImmutable('2027-03-29 23:59:59', new \DateTimeZone('Europe/Paris'))));
        self::assertFalse($holidays->isHoliday(new \DateTimeImmutable('2027-03-30')));
        // Vendredi saint et 26 décembre : fériés en Alsace-Moselle seulement
        self::assertFalse($holidays->isHoliday(new \DateTimeImmutable('2027-03-26')));
        self::assertFalse($holidays->isHoliday(new \DateTimeImmutable('2027-12-26')));
    }
}
