<?php

declare(strict_types=1);

namespace KalenderPlus;

require_once __DIR__ . '/Astro.php';

/** Gesetzliche Feiertage, besondere Tage und Jahreszeiten. Alle Datumsangaben als "Y-m-d". */
class Holidays
{
    public const STATES = [
        'BW' => 'Baden-Württemberg', 'BY' => 'Bayern (mit Mariä Himmelfahrt)', 'BY-E' => 'Bayern (ohne Mariä Himmelfahrt)',
        'BY-A' => 'Bayern (Stadt Augsburg)', 'BE' => 'Berlin', 'BB' => 'Brandenburg', 'HB' => 'Bremen', 'HH' => 'Hamburg',
        'HE' => 'Hessen', 'MV' => 'Mecklenburg-Vorpommern', 'NI' => 'Niedersachsen', 'NW' => 'Nordrhein-Westfalen',
        'RP' => 'Rheinland-Pfalz', 'SL' => 'Saarland', 'SN' => 'Sachsen', 'ST' => 'Sachsen-Anhalt',
        'SH' => 'Schleswig-Holstein', 'TH' => 'Thüringen'
    ];

    /** Amtlich festgelegte buddhistische Feiertage: Makha Bucha, Visakha Bucha, Asanha Bucha */
    private const TH_LUNAR = [
        2024 => ['2024-02-24', '2024-05-22', '2024-07-20'],
        2025 => ['2025-02-12', '2025-05-11', '2025-07-10'],
        2026 => ['2026-03-03', '2026-05-31', '2026-07-29'],
        2027 => ['2027-02-21', '2027-05-20', '2027-07-18']
    ];

    /** Einmalige bzw. jährlich neu festgelegte Tage */
    private const TH_EXTRA = [
        2025 => ['2025-05-09' => 'Königliche Pflugzeremonie (Behörden)', '2025-06-02' => 'Zusätzlicher Feiertag', '2025-08-11' => 'Zusätzlicher Feiertag'],
        2026 => ['2026-01-02' => 'Zusätzlicher Neujahrsfeiertag', '2026-05-13' => 'Königliche Pflugzeremonie (Behörden)']
    ];

    public static function addDays(string $date, int $days): string
    {
        return gmdate('Y-m-d', gmmktime(0, 0, 0, (int) substr($date, 5, 2), (int) substr($date, 8, 2) + $days, (int) substr($date, 0, 4)));
    }

    /** ISO-Wochentag, 1 = Montag bis 7 = Sonntag */
    public static function weekday(string $date): int
    {
        return (int) gmdate('N', gmmktime(0, 0, 0, (int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)));
    }

    public static function easter(int $y): string
    {
        $a = $y % 19;
        $b = intdiv($y, 100);
        $c = $y % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $g = intdiv(8 * $b + 13, 25);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 19 * $l, 433);
        $month = intdiv($h + $l - 7 * $m + 90, 25);
        $day = ($h + $l - 7 * $m + 33 * $month + 19) % 32;
        return sprintf('%04d-%02d-%02d', $y, $month, $day);
    }

    /** @return array<string,string[]> Datum => Namen */
    public static function germany(int $year, string $state): array
    {
        $variant = $state;
        $state = substr($state, 0, 2);
        $in = static fn (string ...$list): bool => in_array($state, $list, true);
        $easter = self::easter($year);
        $r = [];
        $add = static function (string $date, string $name) use (&$r): void
        {
            $r[$date][] = $name;
        };

        $add("$year-01-01", 'Neujahr');
        if ($in('BW', 'BY', 'ST')) {
            $add("$year-01-06", 'Heilige Drei Könige');
        }
        if (($state === 'BE' && $year >= 2019) || ($state === 'MV' && $year >= 2023)) {
            $add("$year-03-08", 'Internationaler Frauentag');
        }
        $add(self::addDays($easter, -2), 'Karfreitag');
        if ($state === 'BB') {
            $add($easter, 'Ostersonntag');
            $add(self::addDays($easter, 49), 'Pfingstsonntag');
        }
        $add(self::addDays($easter, 1), 'Ostermontag');
        $add("$year-05-01", 'Tag der Arbeit');
        if ($state === 'BE' && $year === 2025) {
            $add('2025-05-08', 'Tag der Befreiung');
        }
        if ($state === 'BE' && $year === 2028) {
            $add('2028-06-17', '75. Jahrestag des 17. Juni 1953');
        }
        $add(self::addDays($easter, 39), 'Christi Himmelfahrt');
        $add(self::addDays($easter, 50), 'Pfingstmontag');
        if ($in('BW', 'BY', 'HE', 'NW', 'RP', 'SL')) {
            $add(self::addDays($easter, 60), 'Fronleichnam');
        }
        if ($variant === 'BY-A') {
            $add("$year-08-08", 'Augsburger Friedensfest');
        }
        if ($state === 'SL' || $variant === 'BY' || $variant === 'BY-A') {
            $add("$year-08-15", 'Mariä Himmelfahrt');
        }
        if ($state === 'TH' && $year >= 2019) {
            $add("$year-09-20", 'Weltkindertag');
        }
        $add("$year-10-03", 'Tag der Deutschen Einheit');
        if ($in('BB', 'MV', 'SN', 'ST', 'TH') || ($in('HB', 'HH', 'NI', 'SH') && $year >= 2018)) {
            $add("$year-10-31", 'Reformationstag');
        }
        if ($in('BW', 'BY', 'NW', 'RP', 'SL')) {
            $add("$year-11-01", 'Allerheiligen');
        }
        if ($state === 'SN') {
            $add(self::addDays("$year-11-22", -((self::weekday("$year-11-22") + 4) % 7)), 'Buß- und Bettag');
        }
        $add("$year-12-25", '1. Weihnachtstag');
        $add("$year-12-26", '2. Weihnachtstag');
        return $r;
    }

    /** Ob die mondabhängigen Termine dieses Jahres amtlich hinterlegt sind (sonst Berechnung). */
    public static function thailandIsOfficial(int $year): bool
    {
        return isset(self::TH_LUNAR[$year]);
    }

    /** @return string[] Makha Bucha, Visakha Bucha, Asanha Bucha */
    public static function thaiLunar(int $year): array
    {
        return self::TH_LUNAR[$year] ?? self::thaiLunarCalculated($year);
    }

    /**
     * Näherung: Asanha Bucha liegt auf dem ersten Vollmond ab 4. Juli (Ortszeit Bangkok),
     * Visakha Bucha zwei und Makha Bucha fünf Mondmonate davor. Abweichungen von einem Tag sind möglich.
     */
    public static function thaiLunarCalculated(int $year): array
    {
        $asanha = Astro::nextFullMoon(gmmktime(0, 0, 0, 7, 4, $year) - 7 * 3600);
        $r = [];
        foreach ([5, 2, 0] as $months) {
            $moon = $months === 0 ? $asanha : Astro::nextFullMoon($asanha - (int) (($months * 29.530588 + 5) * 86400));
            // Empirisch an den amtlichen Terminen 2018 bis 2027 ausgerichtet (22 von 30 exakt, sonst ein Tag Differenz)
            $r[] = gmdate('Y-m-d', $moon - 11 * 3600);
        }
        return $r;
    }

    /** @return array<string,string[]> Datum => Namen, inklusive Ersatzfeiertagen */
    public static function thailand(int $year): array
    {
        // Das Vorjahr wird mitgerechnet, weil ein Ersatztag für den 31.12. in den Januar fallen kann
        $raw = self::thailandRaw($year - 1) + self::thailandRaw($year);
        ksort($raw);
        $all = $raw;
        $lastSubstituted = '';
        foreach ($raw as $date => $names) {
            if (self::weekday($date) < 6 || str_contains($names[0], 'Pflugzeremonie')) {
                continue;
            }
            // Für einen zusammenhängenden Block am Wochenende gibt es nur einen Ersatztag
            if ($lastSubstituted !== self::addDays($date, -1)) {
                $sub = $date;
                do {
                    $sub = self::addDays($sub, 1);
                } while (self::weekday($sub) > 5 || isset($all[$sub]));
                $all[$sub] = ['Ersatzfeiertag: ' . $names[0]];
            }
            $lastSubstituted = $date;
        }
        $all = array_filter($all, static fn (string $d): bool => (int) substr($d, 0, 4) === $year, ARRAY_FILTER_USE_KEY);
        ksort($all);
        return $all;
    }

    private static function thailandRaw(int $year): array
    {
        [$makha, $visakha, $asanha] = self::thaiLunar($year);
        $mark = self::thailandIsOfficial($year) ? '' : ' (berechnet)';
        $r = [
            "$year-01-01" => 'Neujahr',
            $makha        => 'Makha Bucha' . $mark,
            "$year-04-06" => 'Chakri-Tag',
            "$year-04-13" => 'Songkran',
            "$year-04-14" => 'Songkran',
            "$year-04-15" => 'Songkran',
            "$year-05-01" => 'Tag der Arbeit (Banken/Privatwirtschaft)',
            "$year-05-04" => 'Krönungstag',
            "$year-06-03" => 'Geburtstag Königin Suthida',
            "$year-07-28" => 'Geburtstag König Vajiralongkorn',
            "$year-08-12" => 'Muttertag / Geburtstag Königin Sirikit',
            "$year-10-13" => 'Gedenktag König Bhumibol',
            "$year-10-23" => 'Chulalongkorn-Tag',
            "$year-12-05" => 'Vatertag / Nationalfeiertag',
            "$year-12-10" => 'Tag der Verfassung',
            "$year-12-31" => 'Silvester'
        ];
        $lists = [];
        foreach ($r as $date => $name) {
            $lists[$date][] = $name;
        }
        $lists[$visakha][] = 'Visakha Bucha' . $mark;
        $lists[$asanha][] = 'Asanha Bucha' . $mark;
        $lists[self::addDays($asanha, 1)][] = 'Khao Phansa (Behörden)' . $mark;
        foreach (self::TH_EXTRA[$year] ?? [] as $date => $name) {
            $lists[$date][] = $name;
        }
        return $lists;
    }

    /** Regeltermine staatlicher Schulen in Thailand. @return array<int,array{0:string,1:string,2:string}> */
    public static function thaiSchoolHolidays(int $year): array
    {
        return [
            ["$year-04-02", "$year-05-15", 'Sommerferien'],
            ["$year-10-12", "$year-10-31", 'Oktoberferien']
        ];
    }

    /** Bekannte, nicht gesetzlich freie Tage. @return array<string,string[]> */
    public static function special(int $year): array
    {
        $easter = self::easter($year);
        $advent4 = self::addDays("$year-12-24", -(self::weekday("$year-12-24") % 7));
        $mothers = self::addDays("$year-05-01", (7 - self::weekday("$year-05-01")) + 7);
        $r = [];
        foreach ([
            ["$year-02-14", 'Valentinstag'],
            [self::addDays($easter, -52), 'Weiberfastnacht'],
            [self::addDays($easter, -48), 'Rosenmontag'],
            [self::addDays($easter, -47), 'Fastnacht'],
            [self::addDays($easter, -46), 'Aschermittwoch'],
            [$easter, 'Ostersonntag'],
            [$mothers, 'Muttertag'],
            [self::addDays($easter, 49), 'Pfingstsonntag'],
            ["$year-10-31", 'Halloween'],
            ["$year-11-11", 'Martinstag'],
            [self::addDays($advent4, -21), '1. Advent'],
            [self::addDays($advent4, -14), '2. Advent'],
            [self::addDays($advent4, -7), '3. Advent'],
            [$advent4, '4. Advent'],
            ["$year-12-06", 'Nikolaus'],
            ["$year-12-24", 'Heiligabend'],
            ["$year-12-31", 'Silvester']
        ] as [$date, $name]) {
            $r[$date][] = $name;
        }
        return $r;
    }

    /** Beginn der Jahreszeiten (Nordhalbkugel). @return array<string,string> Datum => Name */
    public static function seasons(int $year, bool $meteorological, \DateTimeZone $tz): array
    {
        $names = ['Frühling', 'Sommer', 'Herbst', 'Winter'];
        $r = [];
        foreach ($names as $i => $name) {
            if ($meteorological) {
                $r[sprintf('%04d-%02d-01', $year, 3 * ($i + 1))] = $name;
            } else {
                $r[(new \DateTimeImmutable('@' . Astro::seasonStart($year, $i)))->setTimezone($tz)->format('Y-m-d')] = $name;
            }
        }
        return $r;
    }

    public static function season(string $date, bool $meteorological, \DateTimeZone $tz): string
    {
        $current = 'Winter';
        foreach (self::seasons((int) substr($date, 0, 4), $meteorological, $tz) as $start => $name) {
            if ($date >= $start) {
                $current = $name;
            }
        }
        return $current;
    }

    /** Thailändische Jahreszeit nach üblicher Einteilung (jeweils Monatsmitte). */
    public static function thaiSeason(string $date): string
    {
        $md = substr($date, 5);
        if ($md >= '02-16' && $md < '05-16') {
            return 'Heiße Zeit';
        }
        return ($md >= '05-16' && $md < '10-16') ? 'Regenzeit' : 'Kühle Zeit';
    }
}
