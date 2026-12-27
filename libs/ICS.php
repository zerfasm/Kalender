<?php

declare(strict_types=1);

namespace KalenderPlus;

/**
 * iCalendar-Leser (RFC 5545) mit Auflösung von Serienterminen.
 *
 * Ergebnis je Termin:
 *   ganztägig: ['a' => 1, 's' => 'Y-m-d', 'e' => 'Y-m-d' (einschließlich), 't' => Titel, 'l' => Ort]
 *   mit Uhrzeit: ['a' => 0, 's' => Unixzeit, 'e' => Unixzeit, 't' => Titel, 'l' => Ort]
 */
class ICS
{
    public const MAX_EVENTS = 10000;

    /** Gemeinsame Grenzen für die ganze Datei, damit ein einzelner Kalender Symcon nicht aufhält */
    private const MAX_SECONDS = 10.0;
    private const MAX_STEPS = 1000000;
    private const MAX_RULE = 2000;
    private const MAX_DATES = 5000;

    /** Summe der Tage, die alle Termine eines Kalenders zusammen belegen dürfen */
    public const MAX_DAYS = 50000;

    private const DAYS = ['MO' => 0, 'TU' => 1, 'WE' => 2, 'TH' => 3, 'FR' => 4, 'SA' => 5, 'SU' => 6];

    private const WINDOWS_ZONES = [
        'W. Europe Standard Time'        => 'Europe/Berlin', 'Central Europe Standard Time' => 'Europe/Budapest',
        'Central European Standard Time' => 'Europe/Warsaw', 'Romance Standard Time' => 'Europe/Paris',
        'GMT Standard Time'              => 'Europe/London', 'Greenwich Standard Time' => 'Atlantic/Reykjavik',
        'E. Europe Standard Time'        => 'Europe/Chisinau', 'FLE Standard Time' => 'Europe/Kiev',
        'GTB Standard Time'              => 'Europe/Bucharest', 'Turkey Standard Time' => 'Europe/Istanbul',
        'SE Asia Standard Time'          => 'Asia/Bangkok', 'Singapore Standard Time' => 'Asia/Singapore',
        'China Standard Time'            => 'Asia/Shanghai', 'Tokyo Standard Time' => 'Asia/Tokyo',
        'Eastern Standard Time'          => 'America/New_York', 'Central Standard Time' => 'America/Chicago',
        'Pacific Standard Time'          => 'America/Los_Angeles'
    ];

    private \DateTimeZone $tz;
    private int $from;
    private int $to;
    private float $deadline;
    private int $steps = 0;

    private function __construct(int $from, int $to, \DateTimeZone $tz)
    {
        $this->from = $from;
        $this->to = $to;
        $this->tz = $tz;
        $this->deadline = microtime(true) + self::MAX_SECONDS;
    }

    private function checkTime(): void
    {
        if ($this->steps > self::MAX_STEPS || microtime(true) > $this->deadline) {
            throw new \RuntimeException('Zu viele oder zu aufwendige Serientermine. Der Kalender wurde nicht übernommen, die letzten gültigen Termine bleiben');
        }
    }

    /** Lehnt Kalender ab, deren Termine zusammen so viele Tage belegen, dass jede Berechnung Symcon aufhalten würde. */
    public static function checkDays(array $events, int $from, int $to): void
    {
        $first = date('Y-m-d', $from);
        $last = date('Y-m-d', $to);
        $sum = 0;
        foreach ($events as $ev) {
            $start = max($first, $ev['a'] ? $ev['s'] : date('Y-m-d', $ev['s']));
            $end = min($last, $ev['a'] ? $ev['e'] : date('Y-m-d', max($ev['s'], $ev['e'] - 1)));
            $sum += $start === $end ? 1 : max(0, (int) round((strtotime($end) - strtotime($start)) / 86400) + 1);
            if ($sum > self::MAX_DAYS) {
                throw new \RuntimeException('Zu viele sehr lange Termine. Zusammen belegen sie mehr als ' . number_format(self::MAX_DAYS, 0, ',', '.') . ' Tage. Der Kalender wurde nicht übernommen, die letzten gültigen Termine bleiben');
            }
        }
    }

    public static function isCalendar(string $data): bool
    {
        return stripos(substr($data, 0, 2000), 'BEGIN:VCALENDAR') !== false;
    }

    /** Liefert alle Termine, die den Zeitraum [$from, $to) berühren. */
    public static function expand(string $data, int $from, int $to, \DateTimeZone $tz): array
    {
        if (!preg_match('//u', $data)) {
            $data = mb_convert_encoding($data, 'UTF-8', 'Windows-1252');
        }
        return (new self($from, $to, $tz))->run($data);
    }

    private function run(string $data): array
    {
        $masters = [];
        $singles = [];
        $exceptions = [];
        $pos = 0;
        // Suchmuster statt stripos, das bei jedem Aufruf die ganze Datei umwandeln würde
        while (preg_match('/BEGIN:VEVENT/i', $data, $m, PREG_OFFSET_CAPTURE, $pos)) {
            $start = $m[0][1];
            if (!preg_match('/END:VEVENT/i', $data, $m, PREG_OFFSET_CAPTURE, $start)) {
                break;
            }
            $end = $m[0][1];
            $this->checkTime();
            $ev = $this->parseEvent(substr($data, $start + 12, $end - $start - 12));
            $pos = $end + 10;
            if ($ev === null) {
                continue;
            }
            if ($ev['recId'] !== null) {
                $exceptions[$ev['uid']][$ev['recId']] = true;
                if (!$ev['cancelled']) {
                    $singles[] = $ev;
                }
            } elseif (!$ev['cancelled']) {
                if ($ev['rrule'] !== '' || $ev['rdate']) {
                    $masters[] = $ev;
                } else {
                    $singles[] = $ev;
                }
            }
        }

        $out = [];
        foreach ($singles as $ev) {
            $this->emit($out, $ev, $ev['start']);
        }
        foreach ($masters as $ev) {
            $skip = $ev['exdate'] + ($exceptions[$ev['uid']] ?? []);
            $seen = [];
            foreach ($this->occurrences($ev) as $occ) {
                $this->steps++;
                $this->checkTime();
                $key = $this->key($occ, $ev['allDay']);
                if (!isset($skip[$key]) && !isset($seen[$key])) {
                    $seen[$key] = true;
                    $this->emit($out, $ev, $occ);
                }
            }
        }
        usort($out, fn (array $a, array $b): int => $this->sortKey($a) <=> $this->sortKey($b));
        return $out;
    }

    private function sortKey(array $e): int
    {
        return $e['a'] ? (new \DateTimeImmutable($e['s'], $this->tz))->getTimestamp() : $e['s'];
    }

    /** Ganztägige Termine werden über das Datum verglichen, alle anderen über den Zeitpunkt. */
    private function key(\DateTimeImmutable $d, bool $allDay): string
    {
        return $allDay ? $d->format('Ymd') : (string) $d->getTimestamp();
    }

    private function emit(array &$out, array $ev, \DateTimeImmutable $start): void
    {
        if (count($out) >= self::MAX_EVENTS) {
            return;
        }
        if ($ev['allDay']) {
            $end = $start->modify('+' . $ev['days'] . ' days');
        } elseif ($ev['wallEnd'] !== null) {
            $end = $start->add($ev['wallEnd']);
        } else {
            $end = $start->setTimestamp($start->getTimestamp() + $ev['seconds']);
        }
        $s = $start->getTimestamp();
        $e = $end->getTimestamp();
        if ($s >= $this->to || max($e, $s + 1) <= $this->from) {
            return;
        }
        $item = $ev['allDay']
            ? ['a' => 1, 's' => $start->format('Y-m-d'), 'e' => $end->modify('-1 day')->format('Y-m-d')]
            : ['a' => 0, 's' => $s, 'e' => $e];
        $item['t'] = $ev['title'];
        if ($ev['location'] !== '') {
            $item['l'] = $ev['location'];
        }
        $out[] = $item;
    }

    private function parseEvent(string $block): ?array
    {
        $block = preg_replace('/\r?\n[ \t]/', '', $block);
        $ev = ['uid' => '', 'title' => '', 'location' => '', 'rrule' => '', 'rdate' => [], 'exdate' => [], 'recId' => null, 'cancelled' => false, 'wallEnd' => null, 'seconds' => 0, 'days' => 1];
        $start = $end = null;
        $duration = '';
        $nested = 0;
        $exRaw = [];
        $recRaw = null;
        foreach (preg_split('/\r?\n/', $block) as $line) {
            // Doppelpunkte in Anführungszeichen gehören zu Parametern
            if (!preg_match('/^([A-Za-z0-9-]+)((?:;[^:;="]+=(?:"[^"]*"|[^",:;]*)(?:,(?:"[^"]*"|[^",:;]*))*)*):(.*)$/s', $line, $m)) {
                continue;
            }
            $name = strtoupper($m[1]);
            if ($name === 'BEGIN') {
                $nested++;
                continue;
            }
            if ($name === 'END') {
                $nested--;
                continue;
            }
            if ($nested > 0) {
                continue; // z. B. VALARM
            }
            $value = $m[3];
            switch ($name) {
                case 'UID':
                    $ev['uid'] = $value;
                    break;
                case 'SUMMARY':
                    $ev['title'] = self::text($value);
                    break;
                case 'LOCATION':
                    $ev['location'] = self::text($value);
                    break;
                case 'STATUS':
                    $ev['cancelled'] = strtoupper(trim($value)) === 'CANCELLED';
                    break;
                case 'RRULE':
                    $ev['rrule'] = strlen($value) > self::MAX_RULE ? '' : strtoupper(trim($value));
                    break;
                case 'DTSTART':
                    $start = $this->date($value, $m[2]);
                    break;
                case 'DTEND':
                    $end = $this->date($value, $m[2]);
                    break;
                case 'DURATION':
                    $duration = trim($value);
                    break;
                case 'RECURRENCE-ID':
                    $recRaw = [$value, $m[2]];
                    break;
                case 'EXDATE':
                    $exRaw[] = [$value, $m[2]];
                    break;
                case 'RDATE':
                    foreach (array_slice(explode(',', $value), 0, max(0, self::MAX_DATES - count($ev['rdate']))) as $v) {
                        $d = $this->date(explode('/', $v)[0], $m[2]);
                        if ($d !== null) {
                            $ev['rdate'][] = $d[0];
                        }
                    }
                    break;
            }
        }
        if ($start === null) {
            return null;
        }
        [$ev['start'], $ev['allDay']] = $start;
        if ($recRaw !== null) {
            $d = $this->date(...$recRaw);
            // Verschiebt eine Ausnahme einen ganztägigen Termin auf eine Uhrzeit, zählt der Typ der RECURRENCE-ID
            $ev['recId'] = $d === null ? '' : $this->key($d[0], $d[1]);
        }
        foreach ($exRaw as [$value, $params]) {
            foreach (explode(',', $value) as $v) {
                $d = $this->date($v, $params);
                if ($d !== null) {
                    $ev['exdate'][$this->key($d[0], $ev['allDay'])] = true;
                }
            }
        }
        if ($duration !== '' && preg_match('/^\+?P(?:(\d{1,4})W)?(?:(\d{1,5})D)?(?:T(?:(\d{1,6})H)?(?:(\d{1,8})M)?(?:(\d{1,9})S)?)?$/i', $duration, $d)) {
            $days = 7 * (int) ($d[1] ?? 0) + (int) ($d[2] ?? 0);
            $ev['days'] = max(1, $days);
            $ev['wallEnd'] = new \DateInterval(sprintf('P%dDT%dH%dM%dS', $days, (int) ($d[3] ?? 0), (int) ($d[4] ?? 0), (int) ($d[5] ?? 0)));
        } elseif ($end !== null) {
            $ev['days'] = max(1, (int) $ev['start']->diff($end[0])->format('%r%a'));
            $ev['seconds'] = max(0, $end[0]->getTimestamp() - $ev['start']->getTimestamp());
        }
        return $ev;
    }

    private static function text(string $v): string
    {
        $v = preg_replace_callback('/\\\\(.)/s', static fn (array $m): string => ($m[1] === 'n' || $m[1] === 'N') ? ' ' : $m[1], $v);
        $v = trim(preg_replace('/\s+/u', ' ', $v) ?? '');
        return mb_substr($v, 0, 200);
    }

    /** @return array{0:\DateTimeImmutable,1:bool}|null Zeitpunkt und Ganztägig-Kennung */
    private function date(string $value, string $params): ?array
    {
        if (!preg_match('/^\s*(\d{4})(\d\d)(\d\d)(?:T(\d\d)(\d\d)(\d\d)?(Z)?)?\s*$/i', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        if (!isset($m[4]) || $m[4] === '') {
            return [new \DateTimeImmutable("$m[1]-$m[2]-$m[3] 00:00:00", $this->tz), true];
        }
        $tz = $this->tz;
        if (!empty($m[7])) {
            $tz = new \DateTimeZone('UTC');
        } elseif (preg_match('/;TZID=("[^"]*"|[^;:]*)/i', $params, $p)) {
            $tz = $this->zone(trim($p[1], '"'));
        }
        $sec = ($m[6] ?? '') === '' ? '00' : $m[6];
        return [new \DateTimeImmutable("$m[1]-$m[2]-$m[3] $m[4]:$m[5]:" . ($sec === '60' ? '59' : $sec), $tz), false];
    }

    private function zone(string $id): \DateTimeZone
    {
        $candidates = [self::WINDOWS_ZONES[$id] ?? $id];
        if (preg_match('#([A-Za-z_]+/[A-Za-z_+-]+(?:/[A-Za-z_]+)?)$#', $id, $m)) {
            $candidates[] = $m[1];
        }
        foreach ($candidates as $c) {
            try {
                return new \DateTimeZone($c);
            } catch (\Throwable $e) {
                // nächster Kandidat
            }
        }
        return $this->tz;
    }

    // --- Serientermine -------------------------------------------------------------------------

    private static function dayNumber(int $y, int $m, int $d): int
    {
        return intdiv(gmmktime(0, 0, 0, $m, $d, $y), 86400);
    }

    private static function weekdayOf(int $n): int
    {
        return ((($n + 3) % 7) + 7) % 7;
    }

    /** @return iterable<\DateTimeImmutable> */
    private function occurrences(array $ev): iterable
    {
        $start = $ev['start'];
        $rule = [];
        foreach (array_filter(explode(';', $ev['rrule'])) as $part) {
            [$k, $v] = array_pad(explode('=', $part, 2), 2, '');
            $rule[$k] = $v;
        }
        yield $start;
        foreach ($ev['rdate'] as $d) {
            yield $d;
        }
        $freq = $rule['FREQ'] ?? '';
        if (!in_array($freq, ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true)) {
            return;
        }

        $interval = min(10000, max(1, (int) ($rule['INTERVAL'] ?? 1)));
        $count = isset($rule['COUNT']) ? (int) $rule['COUNT'] : PHP_INT_MAX;
        $limit = $this->to;
        if (isset($rule['UNTIL']) && ($u = $this->date($rule['UNTIL'], '')) !== null) {
            // UNTIL ist einschließlich. Ein reines Datum gilt bis zum Tagesende.
            $limit = min($limit, $u[1] ? $u[0]->modify('+1 day')->getTimestamp() : $u[0]->getTimestamp() + 1);
        }

        $y0 = (int) $start->format('Y');
        $m0 = (int) $start->format('n');
        $d0 = (int) $start->format('j');
        $n0 = self::dayNumber($y0, $m0, $d0);
        $ints = static fn (string $k): array => isset($rule[$k]) ? array_values(array_unique(array_map('intval', explode(',', $rule[$k])))) : [];
        $wkst = self::DAYS[$rule['WKST'] ?? 'MO'] ?? 0;
        $by = ['month' => $ints('BYMONTH'), 'mday' => $ints('BYMONTHDAY'), 'yday' => $ints('BYYEARDAY'), 'day' => []];
        foreach (array_unique(array_filter(explode(',', $rule['BYDAY'] ?? ''))) as $v) {
            if (preg_match('/^([+-]?\d+)?(MO|TU|WE|TH|FR|SA|SU)$/', $v, $m)) {
                $by['day'][] = [(int) $m[1], self::DAYS[$m[2]]];
            }
        }
        $setpos = $ints('BYSETPOS');

        // Ohne COUNT können Perioden vor dem Zeitraum übersprungen werden
        $first = 0;
        if ($count === PHP_INT_MAX) {
            $len = ['DAILY' => 1, 'WEEKLY' => 7, 'MONTHLY' => 31, 'YEARLY' => 366][$freq] * $interval;
            $first = max(0, intdiv(intdiv($this->from, 86400) - $ev['days'] - intdiv($ev['seconds'], 86400) - $n0, $len) - 2);
        }

        $time = [(int) $start->format('G'), (int) $start->format('i'), (int) $start->format('s')];
        $found = 0;
        for ($i = $first; $i < $first + 50000; $i++) {
            if (++$this->steps % 100 === 0) {
                $this->checkTime();
            }
            $days = $this->period($freq, $i * $interval, $n0, $y0, $m0, $d0, $wkst, $by);
            if ($days === null) {
                return;
            }
            sort($days);
            if ($setpos) {
                $pick = [];
                foreach ($setpos as $p) {
                    $idx = $p > 0 ? $p - 1 : count($days) + $p;
                    if (isset($days[$idx])) {
                        $pick[$days[$idx]] = $days[$idx];
                    }
                }
                $days = array_values($pick);
                sort($days);
            }
            foreach ($days as $n) {
                if ($n < $n0) {
                    continue;
                }
                $occ = $start->setDate((int) gmdate('Y', $n * 86400), (int) gmdate('n', $n * 86400), (int) gmdate('j', $n * 86400))->setTime(...$time);
                if ($occ->getTimestamp() >= $limit || ++$found > $count) {
                    return;
                }
                yield $occ;
            }
        }
    }

    /** Tage einer Periode als Tagesnummern, null sobald das Jahr außerhalb jedes Zeitraums liegt. */
    private function period(string $freq, int $offset, int $n0, int $y0, int $m0, int $d0, int $wkst, array $by): ?array
    {
        $weekdays = array_column($by['day'], 1);
        if ($freq === 'DAILY' || $freq === 'WEEKLY') {
            if ($freq === 'DAILY') {
                $days = [$n0 + $offset];
            } else {
                $monday = $n0 - ((self::weekdayOf($n0) - $wkst + 7) % 7) + 7 * $offset;
                $days = [];
                foreach (array_unique($weekdays ?: [self::weekdayOf($n0)]) as $w) {
                    $days[] = $monday + (($w - $wkst + 7) % 7);
                }
            }
            if ($days[0] * 86400 > $this->to + 8 * 86400) {
                return null;
            }
            return array_values(array_filter($days, static function (int $n) use ($by, $weekdays): bool
            {
                $ts = $n * 86400;
                $mday = (int) gmdate('j', $ts);
                return (!$by['month'] || in_array((int) gmdate('n', $ts), $by['month'], true))
                    && (!$by['mday'] || in_array($mday, $by['mday'], true) || in_array($mday - (int) gmdate('t', $ts) - 1, $by['mday'], true))
                    && (!$weekdays || in_array(self::weekdayOf($n), $weekdays, true));
            }));
        }

        if ($freq === 'MONTHLY') {
            $idx = $y0 * 12 + $m0 - 1 + $offset;
            $y = intdiv($idx, 12);
            $months = [$idx % 12 + 1];
            if ($by['month'] && !in_array($months[0], $by['month'], true)) {
                $months = [];
            }
        } else {
            $y = $y0 + $offset;
            $months = $by['month'] ?: (($by['day'] || $by['mday']) ? range(1, 12) : [$m0]);
        }
        if ($y > (int) gmdate('Y', $this->to) + 1) {
            return null;
        }
        if ($by['yday']) {
            $len = (int) gmdate('z', gmmktime(0, 0, 0, 12, 31, $y)) + 1;
            $days = [];
            foreach ($by['yday'] as $d) {
                $d = $d < 0 ? $len + $d + 1 : $d;
                if ($d >= 1 && $d <= $len) {
                    $days[] = self::dayNumber($y, 1, 1) + $d - 1;
                }
            }
            return $days;
        }

        // Jährlich ohne BYMONTH zählt z. B. 20MO über das ganze Jahr
        if ($freq === 'YEARLY' && !$by['month'] && $by['day']) {
            $spans = [[self::dayNumber($y, 1, 1), self::dayNumber($y, 12, 31)]];
        } else {
            $spans = [];
            foreach ($months as $m) {
                $a = self::dayNumber($y, $m, 1);
                $spans[] = [$a, $a + (int) gmdate('t', $a * 86400) - 1];
            }
        }
        $days = [];
        foreach ($spans as [$a, $b]) {
            if (!$by['day']) {
                foreach ($by['mday'] ?: [$d0] as $d) {
                    $n = $d < 0 ? $b + $d + 1 : $a + $d - 1;
                    if ($n >= $a && $n <= $b) {
                        $days[$n] = $n;
                    }
                }
                continue;
            }
            foreach ($by['day'] as [$ord, $w]) {
                $f = $a + (($w - self::weekdayOf($a) + 7) % 7);
                $l = $b - ((self::weekdayOf($b) - $w + 7) % 7);
                if ($ord === 0) {
                    $list = range($f, $l, 7);
                } else {
                    $list = [$ord > 0 ? $f + 7 * ($ord - 1) : $l + 7 * ($ord + 1)];
                }
                foreach ($list as $n) {
                    $mday = (int) gmdate('j', $n * 86400);
                    $neg = $mday - (int) gmdate('t', $n * 86400) - 1;
                    if ($n >= $a && $n <= $b && (!$by['mday'] || in_array($mday, $by['mday'], true) || in_array($neg, $by['mday'], true))) {
                        $days[$n] = $n;
                    }
                }
            }
        }
        return array_values($days);
    }
}
