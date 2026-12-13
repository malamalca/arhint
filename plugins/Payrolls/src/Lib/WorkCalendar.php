<?php
declare(strict_types=1);

namespace Payrolls\Lib;

use Cake\I18n\Date;

/**
 * Working days and paid public holidays in Slovenia (Zakon o praznikih in dela prostih dnevih).
 */
class WorkCalendar
{
    /**
     * Work-free days on fixed dates (month-day).
     *
     * @var array<string>
     */
    public const FIXED_HOLIDAYS = [
        '01-01', '01-02', '02-08', '04-27', '05-01', '05-02', '06-25', '08-15', '10-31', '11-01', '12-25', '12-26',
    ];

    /**
     * Work-free days of the year, including Easter Sunday and Monday and Whit Sunday.
     *
     * @param int $year Year.
     * @return array<string> Dates as Y-m-d.
     */
    public static function holidays(int $year): array
    {
        $days = array_map(fn(string $md): string => $year . '-' . $md, self::FIXED_HOLIDAYS);
        $easter = self::easter($year);
        $days[] = $easter->format('Y-m-d');
        $days[] = $easter->addDays(1)->format('Y-m-d');
        $days[] = $easter->addDays(49)->format('Y-m-d');
        sort($days);

        return $days;
    }

    /**
     * Easter Sunday (Gregorian computus; no dependency on ext-calendar).
     *
     * @param int $year Year.
     * @return \Cake\I18n\Date
     */
    public static function easter(int $year): Date
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return new Date(sprintf('%04d-%02d-%02d', $year, $month, $day));
    }

    /**
     * Working days (Monday to Friday) of the month and the holidays among them.
     *
     * @param \Cake\I18n\Date $month Any day of the month.
     * @return array{weekdays: int, holidays: int, working: int}
     */
    public static function month(Date $month): array
    {
        return self::range($month->startOfMonth(), $month->endOfMonth());
    }

    /**
     * Working days (Monday to Friday) between two dates, inclusive, and the holidays among them.
     *
     * @param \Cake\I18n\Date $from First day.
     * @param \Cake\I18n\Date $to Last day.
     * @return array{weekdays: int, holidays: int, working: int}
     */
    public static function range(Date $from, Date $to): array
    {
        $holidays = [];
        $lastYear = (int)$to->format('Y');
        for ($year = (int)$from->format('Y'); $year <= $lastYear; $year++) {
            $holidays = array_merge($holidays, self::holidays($year));
        }
        $weekdays = 0;
        $onWeekdays = 0;
        $day = $from;
        $last = $to->format('Y-m-d');
        while ($day->format('Y-m-d') <= $last) {
            if ((int)$day->format('N') <= 5) {
                $weekdays++;
                if (in_array($day->format('Y-m-d'), $holidays, true)) {
                    $onWeekdays++;
                }
            }
            $day = $day->addDays(1);
        }

        return ['weekdays' => $weekdays, 'holidays' => $onWeekdays, 'working' => $weekdays - $onWeekdays];
    }
}
