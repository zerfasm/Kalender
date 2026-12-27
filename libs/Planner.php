<?php

declare(strict_types=1);

namespace KalenderPlus;

require_once __DIR__ . '/Holidays.php';

/** Reine Berechnungen ohne Symcon: Wiederholungen, Erinnerungszeitpunkte, Brückentage. */
class Planner
{
    public const REPEATS = ['', 'week', '2week', '4week', 'month', 'year'];

    /** "HH:MM" zu Minuten, 24:00 ist erlaubt */
    public static function minutes(string $time): ?int
    {
        if (!preg_match('/^\s*(\d{1,2}):(\d\d)\s*$/', $time, $m)) {
            return null;
        }
        $r = 60 * (int) $m[1] + (int) $m[2];
        return (int) $m[2] < 60 && $r <= 1440 ? $r : null;
    }

    /** Zeitpunkt eines Kalendertags, auch an Tagen mit Zeitumstellung in Ortszeit */
    public static function at(string $date, int $minutes): int
    {
        return mktime(0, $minutes, 0, (int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }

    public static function daysBetween(string $from, string $to): int
    {
        return (int) round((strtotime($to . ' UTC') - strtotime($from . ' UTC')) / 86400);
    }

    /**
     * Verreist-Zeitraum eines Urlaubs, übertragen auf das Vorkommen von $start bis $end.
     * Ohne eigene Angabe ist es der ganze Urlaub, zu Hause ein leeres Array.
     */
    public static function away(array $entry, string $start, string $end): array
    {
        if ($entry['home']) {
            return [];
        }
        $a = ($entry['awayFrom'] ?? '') === '' ? $start : max($start, Holidays::addDays($start, self::daysBetween($entry['from'], $entry['awayFrom'])));
        $b = ($entry['awayTo'] ?? '') === '' ? $end : min($end, Holidays::addDays($start, self::daysBetween($entry['from'], $entry['awayTo'])));
        return $a <= $b ? ['awayFrom' => $a, 'awayTo' => $b] : [];
    }

    /** Hält den Verreist-Zeitraum im Urlaub, wenn dieser in Google verschoben oder gekürzt wurde. */
    public static function moveAway(array $old, array $new): array
    {
        if (($old['awayFrom'] ?? '') === '' && ($old['awayTo'] ?? '') === '') {
            return $new;
        }
        // Verschoben wandert der Zeitraum mit, bei geänderter Länge bleiben die Tage und werden beschnitten
        $moved = self::daysBetween($old['from'], $old['to']) === self::daysBetween($new['from'], $new['to']) ? self::daysBetween($old['from'], $new['from']) : 0;
        $a = max($new['from'], Holidays::addDays($old['awayFrom'] ?: $old['from'], $moved));
        $b = min($new['to'], Holidays::addDays($old['awayTo'] ?: $old['to'], $moved));
        if ($a > $b) {
            return ['home' => true, 'awayFrom' => '', 'awayTo' => ''] + $new;
        }
        return ['awayFrom' => $a === $new['from'] ? '' : $a, 'awayTo' => $b === $new['to'] ? '' : $b] + $new;
    }

    /**
     * Beginn-Daten eines (wiederholten) Eintrags, die den Zeitraum berühren.
     * Monate ohne den passenden Tag, z. B. den 31., werden ausgelassen.
     */
    public static function occurrences(string $start, string $end, string $repeat, string $until, string $from, string $to): array
    {
        $span = self::daysBetween($start, $end);
        $last = $until !== '' && $until < $to ? $until : $to;
        $first = Holidays::addDays($from, -$span);
        $r = [];
        if ($repeat === '' || !in_array($repeat, self::REPEATS, true)) {
            return $start <= $to && $start >= $first ? [$start] : [];
        }
        $step = ['week' => 7, '2week' => 14, '4week' => 28][$repeat] ?? 0;
        if ($step > 0) {
            $skip = max(0, (int) ceil(self::daysBetween($start, $first) / $step));
            for ($d = Holidays::addDays($start, $skip * $step); $d <= $last; $d = Holidays::addDays($d, $step)) {
                $r[] = $d;
            }
            return $r;
        }
        [$y, $m, $day] = array_map('intval', explode('-', $start));
        $months = $repeat === 'year' ? 12 : 1;
        for ($i = 0; $y + intdiv($m - 1 + $i, 12) <= (int) substr($last, 0, 4); $i += $months) {
            $yy = $y + intdiv($m - 1 + $i, 12);
            $mm = ($m - 1 + $i) % 12 + 1;
            if (!checkdate($mm, $day, $yy)) {
                continue;
            }
            $d = sprintf('%04d-%02d-%02d', $yy, $mm, $day);
            if ($d >= $first && $d <= $last) {
                $r[] = $d;
            }
        }
        return $r;
    }

    /**
     * Zeitpunkt einer Erinnerung.
     * Minuten/Stunden zählen ab Beginn, Tage gelten für die angegebene Uhrzeit.
     * Außerhalb des erlaubten Fensters wird auf dessen nächsten Beginn verschoben. Käme die Erinnerung
     * dann zu spät, wird sie auf das vorherige Ende vorgezogen.
     */
    public static function reminderAt(string $date, ?int $startMinutes, int $amount, string $unit, int $time, int $windowFrom, int $windowTo): int
    {
        $start = self::at($date, $startMinutes ?? 0);
        $at = $unit === 'days'
            ? self::at(Holidays::addDays($date, -$amount), $time)
            : $start - $amount * ($unit === 'hours' ? 3600 : 60);
        if ($windowFrom === $windowTo || ($windowFrom === 0 && $windowTo === 1440)) {
            return $at;
        }
        $day = date('Y-m-d', $at);
        $minute = 60 * (int) date('G', $at) + (int) date('i', $at);
        $open = $windowFrom < $windowTo
            ? $minute >= $windowFrom && $minute <= $windowTo
            : $minute >= $windowFrom || $minute <= $windowTo;
        if ($open) {
            return $at;
        }
        $next = self::at($minute < $windowFrom ? $day : Holidays::addDays($day, 1), $windowFrom);
        $latest = $startMinutes === null ? self::at($date, 1439) : $start;
        if ($next <= $latest) {
            return $next;
        }
        return self::at($minute > $windowTo ? $day : Holidays::addDays($day, -1), $windowTo);
    }

    /**
     * Brückentage: Lücken von höchstens vier Arbeitstagen zwischen zwei freien Blöcken,
     * von denen mindestens einer einen Feiertag an einem sonstigen Arbeitstag enthält.
     *
     * @param array<string,array{work:bool,holiday:bool,vacation:bool,school:bool}> $days lückenlos aufsteigend
     */
    public static function bridges(array $days): array
    {
        $blocks = [];
        foreach ($days as $date => $d) {
            $off = !$d['work'] || $d['vacation'];
            $n = count($blocks) - 1;
            if ($n < 0 || $blocks[$n]['off'] !== $off) {
                $blocks[] = ['off' => $off, 'from' => $date, 'to' => $date, 'len' => 0, 'holiday' => false, 'school' => true];
                $n++;
            }
            $blocks[$n]['to'] = $date;
            $blocks[$n]['len']++;
            $blocks[$n]['holiday'] = $blocks[$n]['holiday'] || $d['holiday'];
            $blocks[$n]['school'] = $blocks[$n]['school'] && $d['school'];
        }
        $r = [];
        for ($i = 1; $i < count($blocks) - 1; $i++) {
            [$a, $gap, $b] = [$blocks[$i - 1], $blocks[$i], $blocks[$i + 1]];
            $total = $a['len'] + $gap['len'] + $b['len'];
            if ($gap['off'] || $gap['len'] > 4 || !($a['holiday'] || $b['holiday']) || $total < 2.25 * $gap['len']) {
                continue;
            }
            $r[] = ['from' => $gap['from'], 'to' => $gap['to'], 'need' => $gap['len'], 'start' => $a['from'], 'end' => $b['to'], 'total' => $total, 'school' => $gap['school']];
        }
        return $r;
    }
}
