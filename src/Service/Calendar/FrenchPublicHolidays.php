<?php

declare(strict_types=1);

namespace App\Service\Calendar;

/**
 * Les onze jours fériés légaux de France métropolitaine (article L3133-1 du Code du travail) : huit à date fixe, et
 * trois qui suivent Pâques (lundi de Pâques, Ascension, lundi de Pentecôte). Pâques est calculé par l'algorithme de
 * Meeus, Jones et Butcher, sans l'extension calendar de PHP. Les jours propres à l'Alsace-Moselle (Vendredi saint,
 * 26 décembre) ne sont pas comptés.
 */
final readonly class FrenchPublicHolidays
{
    private const array FIXED = ['01-01', '05-01', '05-08', '07-14', '08-15', '11-01', '11-11', '12-25'];

    /** Jours après Pâques : lundi de Pâques, Ascension, lundi de Pentecôte. */
    private const array AFTER_EASTER = [1, 39, 50];

    public function isHoliday(\DateTimeInterface $day): bool
    {
        return \in_array($day->format('Y-m-d'), $this->forYear((int) $day->format('Y')), true);
    }

    /** @return list<string> les jours fériés de l'année, au format Y-m-d, dans l'ordre */
    public function forYear(int $year): array
    {
        $easter = $this->easter($year);
        $days = array_map(static fn (string $monthDay): string => \sprintf('%d-%s', $year, $monthDay), self::FIXED);
        foreach (self::AFTER_EASTER as $offset) {
            $days[] = $easter->modify(\sprintf('+%d days', $offset))->format('Y-m-d');
        }
        sort($days);

        return $days;
    }

    /** Dimanche de Pâques du calendrier grégorien. */
    public function easter(int $year): \DateTimeImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = ($h + $l - 7 * $m + 114) % 31 + 1;

        return new \DateTimeImmutable(\sprintf('%d-%02d-%02d', $year, $month, $day));
    }
}
