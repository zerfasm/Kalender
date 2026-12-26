<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/Holidays.php';
require_once __DIR__ . '/../libs/ICS.php';

use KalenderPlus\Holidays;
use KalenderPlus\ICS;

class KalenderPlus extends IPSModuleStrict
{
    private const STATUS_SOURCE = 201;
    private const STATUS_DATE = 202;
    private const STATUS_PRESENCE = 203;

    private const MAX_DOWNLOAD = 8 * 1024 * 1024;

    private ?array $cache = null;

    public function Create(): void
    {
        parent::Create();

        foreach (['EnableDE' => true, 'SchoolDE' => true, 'EnableTH' => true, 'SchoolTH' => false, 'ShowSpecial' => true,
            'Work1' => true, 'Work2' => true, 'Work3' => true, 'Work4' => true, 'Work5' => true, 'Work6' => false, 'Work7' => false,
            'FreeDE' => true, 'FreeTH' => false, 'FreeXmas' => false, 'TileEdit' => true,
            'PresenceEnabled' => false, 'PresenceReset' => true] as $name => $default) {
            $this->RegisterPropertyBoolean($name, $default);
        }
        foreach (['SeasonMode' => 0, 'SyncInterval' => 60, 'PresenceVariable' => 0, 'PresenceValue' => 0] as $name => $default) {
            $this->RegisterPropertyInteger($name, $default);
        }
        $this->RegisterPropertyString('State', 'RP');
        $this->RegisterPropertyString('DefaultView', 'month');
        foreach (['Vacations', 'Birthdays', 'Memorials', 'Calendars', 'Files'] as $name) {
            $this->RegisterPropertyString($name, '[]');
        }

        $this->RegisterAttributeString('Cache', '');
        $this->RegisterAttributeString('TileVacations', '[]');
        $this->RegisterAttributeString('PresenceState', '');

        $this->RegisterTimer('DayTimer', 0, 'PKAL_Update($_IPS[\'TARGET\']);');
        $this->RegisterTimer('SyncTimer', 0, 'PKAL_Synchronize($_IPS[\'TARGET\']);');

        $this->SetVisualizationType(1);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $this->RegisterVariables();

        foreach ($this->GetReferenceList() as $id) {
            $this->UnregisterReference($id);
        }
        $presence = $this->ReadPropertyInteger('PresenceVariable');
        if ($presence > 0 && IPS_VariableExists($presence)) {
            $this->RegisterReference($presence);
        }

        if (IPS_GetKernelRunlevel() !== KR_READY) {
            $this->RegisterMessage(0, IPS_KERNELSTARTED);
            return;
        }

        $this->SetTimerInterval('SyncTimer', max(5, $this->ReadPropertyInteger('SyncInterval')) * 60000);
        $this->Update();
        // Der Abruf läuft im Hintergrund, damit das Speichern nicht auf das Internet wartet
        $this->RegisterOnceTimer('InitialSync', 'PKAL_Synchronize(' . $this->InstanceID . ');');
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
        }
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        foreach ($form['actions'] as &$action) {
            if (($action['name'] ?? '') === 'SyncStatus') {
                $action['values'] = $this->SourceStatus();
            }
        }
        return json_encode($form);
    }

    // --- Öffentliche Funktionen (PKAL_...) -----------------------------------------------------

    /** Berechnet alle Statusvariablen neu und schaltet bei Bedarf die Anwesenheit. */
    public function Update(): void
    {
        $this->SetTimerInterval('DayTimer', (strtotime('tomorrow') - time() + 5) * 1000);

        $today = date('Y-m-d');
        $year = (int) substr($today, 0, 4);
        $map = $this->DayMap($today, Holidays::addDays($today, 400));
        $day = $map[$today];
        $tomorrow = $map[Holidays::addDays($today, 1)];

        $this->SetValue('Workday', $this->IsWork($today, $day));
        $this->SetValue('WorkdayTomorrow', $this->IsWork(Holidays::addDays($today, 1), $tomorrow));
        $this->SetValue('Vacation', isset($day['vacation']));
        $this->SetValue('VacationName', $this->Titles($day, ['vacation']));
        $this->SetValue('Holiday', isset($day['holiday_de']) || isset($day['holiday_th']) || isset($day['holiday_own']));
        $this->SetValueIfExists('HolidayDE', $this->Titles($day, ['holiday_de']));
        $this->SetValueIfExists('HolidayTH', $this->Titles($day, ['holiday_th']));
        $this->SetValue('SchoolHoliday', isset($day['school']) || isset($day['school_th']));
        $this->SetValue('SchoolHolidayName', $this->Titles($day, ['school', 'school_th']));
        $this->SetValue('Birthdays', $this->Titles($day, ['birthday']));
        $this->SetValue('Memorials', $this->Titles($day, ['memorial']));
        $this->SetValue('EventsToday', $this->Titles($day, ['event', 'special'], true));

        $this->SetValue('Season', Holidays::season($today, $this->ReadPropertyInteger('SeasonMode') === 1, $this->Zone()));
        $this->SetValueIfExists('SeasonTH', Holidays::thaiSeason($today));
        $this->SetValue('Week', (int) date('W'));
        $this->SetValue('DayOfYear', (int) date('z') + 1);
        $this->SetValue('DaysInMonth', (int) date('t'));
        $stats = $this->MonthStats($year, (int) date('n'));
        $this->SetValue('WorkdaysMonth', $stats['work']);
        $this->SetValue('WorkdaysPersonal', $stats['personal']);
        $this->SetValue('WorkdaysLeft', $stats['left']);

        foreach ([
            'NextHoliday'  => ['holiday_de', 'holiday_th', 'holiday_own'],
            'NextSchool'   => ['school', 'school_th'],
            'NextVacation' => ['vacation'],
            'NextBirthday' => ['birthday']
        ] as $ident => $cats) {
            $next = $this->NextStart($map, $today, $cats);
            $this->SetValue($ident, $next === null ? '' : $next['title'] . ', ' . $this->German($next['date']));
            $this->SetValue($ident . 'Days', $next === null ? -1 : $next['days']);
        }

        $presenceOk = $this->ApplyPresence(isset($day['vacation']));
        if (!$presenceOk) {
            $this->SetStatus(self::STATUS_PRESENCE);
        } elseif ($this->HasInvalidDates()) {
            $this->SetStatus(self::STATUS_DATE);
        } else {
            $this->SetStatus($this->HasSourceErrors() ? self::STATUS_SOURCE : 102);
        }
        $this->UpdateVisualizationValue(json_encode(['type' => 'refresh', 'today' => $today]));
    }

    /** Lädt Schulferien, Online-Kalender und .ics-Dateien neu. Liefert false, wenn eine Quelle fehlschlug. */
    public function Synchronize(): bool
    {
        $lock = 'PKAL_Sync_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 100)) {
            $this->SendDebug('Synchronize', 'Ein Abruf läuft bereits', 0);
            return false;
        }
        try {
            $old = $this->Cache();
            $new = ['school' => $this->FetchSchool($old['school'] ?? []), 'cals' => []];
            $year = (int) date('Y');
            $from = mktime(0, 0, 0, 1, 1, $year - 1);
            $to = mktime(0, 0, 0, 1, 1, $year + 3);
            foreach ($this->Sources() as $key => $source) {
                $entry = $old['cals'][$key] ?? ['ts' => 0, 'ev' => []];
                $entry['err'] = '';
                try {
                    $data = $source['file'] ? base64_decode($source['data'], true) : $this->Download($source['data'], self::MAX_DOWNLOAD);
                    if (!is_string($data) || !ICS::isCalendar($data)) {
                        throw new RuntimeException('Der Inhalt ist keine iCalendar-Datei');
                    }
                    $entry['ev'] = ICS::expand($data, $from, $to, $this->Zone());
                    $entry['ts'] = time();
                } catch (Throwable $e) {
                    // Die letzten gültigen Termine bleiben erhalten
                    $entry['err'] = $e->getMessage();
                    $this->LogMessage('Kalender "' . $source['name'] . '": ' . $e->getMessage(), KL_WARNING);
                }
                unset($data);
                $new['cals'][$key] = $entry;
            }
            $this->StoreCache($new);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
        $this->Update();
        $this->UpdateFormField('SyncStatus', 'values', json_encode($this->SourceStatus()));
        return !$this->HasSourceErrors();
    }

    /** Alle Angaben zu einem Tag ("YYYY-MM-DD", leer = heute) als JSON. */
    public function GetDayInfo(string $Date): string
    {
        $date = $this->CheckDate($Date);
        $day = $this->DayMap($date, $date)[$date];
        $ts = strtotime($date);
        $work = $this->IsWork($date, $day);
        return json_encode([
            'date'          => $date,
            'week'          => (int) date('W', $ts),
            'dayOfYear'     => (int) date('z', $ts) + 1,
            'daysInMonth'   => (int) date('t', $ts),
            'season'        => Holidays::season($date, $this->ReadPropertyInteger('SeasonMode') === 1, $this->Zone()),
            'workday'       => $work,
            'vacation'      => isset($day['vacation']),
            'schoolHoliday' => isset($day['school']) || isset($day['school_th']),
            'entries'       => array_merge(...array_values($day), ...[[]])
        ], JSON_UNESCAPED_UNICODE);
    }

    /** Feiertag? $Country: "DE", "TH" oder "" für alle aktivierten Länder. */
    public function IsHoliday(string $Date, string $Country): bool
    {
        $date = $this->CheckDate($Date);
        $day = $this->DayMap($date, $date)[$date];
        return match (strtoupper($Country)) {
            'DE'    => isset($day['holiday_de']),
            'TH'    => isset($day['holiday_th']),
            default => isset($day['holiday_de']) || isset($day['holiday_th']) || isset($day['holiday_own'])
        };
    }

    /** Arbeitstag nach Wochentagen, Feiertagen und eigenem Urlaub? */
    public function IsWorkday(string $Date): bool
    {
        $date = $this->CheckDate($Date);
        return $this->IsWork($date, $this->DayMap($date, $date)[$date]);
    }

    public function IsVacation(string $Date): bool
    {
        $date = $this->CheckDate($Date);
        return isset($this->DayMap($date, $date)[$date]['vacation']);
    }

    public function IsSchoolHoliday(string $Date): bool
    {
        $date = $this->CheckDate($Date);
        $day = $this->DayMap($date, $date)[$date];
        return isset($day['school']) || isset($day['school_th']);
    }

    /** Arbeitstage eines Monats ohne Berücksichtigung des eigenen Urlaubs. */
    public function GetWorkdays(int $Year, int $Month): int
    {
        if ($Month < 1 || $Month > 12) {
            throw new InvalidArgumentException('Monat muss zwischen 1 und 12 liegen');
        }
        return $this->MonthStats($Year, $Month)['work'];
    }

    /** Alle Einträge eines Zeitraums (höchstens zwei Jahre) als JSON. */
    public function GetEvents(string $From, string $To): string
    {
        $from = $this->CheckDate($From);
        $to = min($this->CheckDate($To), Holidays::addDays($from, 731));
        return json_encode($this->Collect($from, $to), JSON_UNESCAPED_UNICODE);
    }

    /** Trägt Urlaub ein (Datum "YYYY-MM-DD") und liefert die Kennung zum Löschen. */
    public function AddVacation(string $Name, string $From, string $To): string
    {
        $from = $this->CheckDate($From);
        $to = $this->CheckDate($To);
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        $id = bin2hex(random_bytes(6));
        $name = mb_substr(trim($Name), 0, 80);
        $this->EditTileVacations(static function (array $list) use ($id, $name, $from, $to): array
        {
            $list[] = ['id' => $id, 'name' => $name === '' ? 'Urlaub' : $name, 'from' => $from, 'to' => $to];
            return $list;
        });
        $this->Update();
        return $id;
    }

    /** Löscht einen über Kachel oder AddVacation eingetragenen Urlaub. */
    public function DeleteVacation(string $ID): bool
    {
        $found = false;
        $this->EditTileVacations(static function (array $list) use ($ID, &$found): array
        {
            $rest = array_values(array_filter($list, static fn (array $v): bool => $v['id'] !== $ID));
            $found = count($rest) !== count($list);
            return $rest;
        });
        if ($found) {
            $this->Update();
        }
        return $found;
    }

    // --- Kachel --------------------------------------------------------------------------------

    public function GetVisualizationTile(): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        $view = $this->ReadPropertyString('DefaultView');
        $messages = [['type' => 'init', 'view' => $view]];
        if ($view === 'year') {
            $messages[] = $this->YearPayload((int) date('Y'));
        }
        $messages[] = $this->MonthPayload(date('Y-m'));
        $calls = '';
        foreach ($messages as $message) {
            $calls .= 'handleMessage(' . json_encode(json_encode($message, JSON_UNESCAPED_UNICODE), $flags) . ');';
        }
        return file_get_contents(__DIR__ . '/module.html') . '<script>' . $calls . '</script>';
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        switch ($Ident) {
            case 'Load':
                if (preg_match('/^(19|20|21)\d\d-(0[1-9]|1[0-2])$/', (string) $Value)) {
                    $this->UpdateVisualizationValue(json_encode($this->MonthPayload((string) $Value), JSON_UNESCAPED_UNICODE));
                } elseif (preg_match('/^(19|20|21)\d\d$/', (string) $Value)) {
                    $this->UpdateVisualizationValue(json_encode($this->YearPayload((int) $Value), JSON_UNESCAPED_UNICODE));
                }
                break;
            case 'AddVacation':
            case 'DeleteVacation':
                if (!$this->ReadPropertyBoolean('TileEdit')) {
                    throw new Exception('Das Bearbeiten über die Kachel ist deaktiviert');
                }
                if ($Ident === 'DeleteVacation') {
                    $this->DeleteVacation((string) $Value);
                    break;
                }
                $v = json_decode((string) $Value, true);
                $this->AddVacation((string) ($v['name'] ?? ''), (string) ($v['from'] ?? '-'), (string) ($v['to'] ?? '-'));
                break;
            default:
                throw new Exception('Unbekannte Aktion: ' . $Ident);
        }
    }

    protected function getTime(): int
    {
        return time();
    }

    private function MonthPayload(string $month): array
    {
        $first = $month . '-01';
        $start = Holidays::addDays($first, 1 - Holidays::weekday($first));
        $today = date('Y-m-d');
        $map = $this->DayMap($start, Holidays::addDays($start, 41));
        $days = [];
        foreach ($map as $date => $day) {
            $ts = strtotime($date);
            $entries = [];
            foreach ($day as $list) {
                foreach ($list as $e) {
                    $entries[] = array_filter([
                        'c'  => $e['cat'],
                        't'  => $e['title'],
                        'h'  => $e['time'] ?? null,
                        'l'  => $e['location'] ?? null,
                        'f'  => $e['color'] ?? null,
                        'id' => $e['id'] ?? null,
                        'm'  => $e['minutes'] ?? null,
                        's'  => $e['start'] === $e['end'] ? null : $e['start'],
                        'z'  => $e['start'] === $e['end'] ? null : $e['end']
                    ], static fn ($v): bool => $v !== null);
                }
            }
            $days[] = ['d' => $date, 'w' => (int) date('W', $ts), 'n' => (int) date('z', $ts) + 1, 'a' => $this->IsWork($date, $day), 'e' => $entries];
        }
        $stats = $this->MonthStats((int) substr($month, 0, 4), (int) substr($month, 5, 2));
        $ahead = $this->DayMap($today, Holidays::addDays($today, 180));
        $up = [];
        foreach ([['holiday_de', 'holiday_th', 'holiday_own'], ['school', 'school_th'], ['vacation'], ['birthday'], ['memorial'], ['season']] as $cats) {
            $next = $this->NextStart($ahead, $today, $cats);
            if ($next !== null) {
                $up[] = $next;
            }
        }
        usort($up, static fn (array $a, array $b): int => $a['days'] <=> $b['days']);
        return [
            'type'   => 'month',
            'month'  => $month,
            'today'  => $today,
            'edit'   => $this->ReadPropertyBoolean('TileEdit'),
            'season' => Holidays::season($today, $this->ReadPropertyInteger('SeasonMode') === 1, $this->Zone()),
            'stats'  => $stats,
            'days'   => $days,
            'up'     => $up
        ];
    }

    /** Jahresübersicht: je Tag nur die Kategorien und die Namen für den Hinweistext */
    private function YearPayload(int $year): array
    {
        $days = [];
        $work = 0;
        $personal = 0;
        foreach ($this->DayMap("$year-01-01", "$year-12-31") as $date => $day) {
            $work += (int) $this->IsRegularWork($date, $day);
            $isWork = $this->IsWork($date, $day);
            $personal += (int) $isWork;
            $cats = array_values(array_diff(array_keys($day), ['season', 'special']));
            $days[$date] = ['a' => $isWork] + ($cats ? ['c' => $cats, 't' => $this->Titles($day, $cats)] : []);
        }
        return ['type' => 'year', 'year' => (string) $year, 'today' => date('Y-m-d'), 'days' => $days,
            'stats'  => ['days' => count($days), 'work' => $work, 'personal' => $personal]];
    }

    // --- Datensammlung -------------------------------------------------------------------------

    /**
     * Alle Einträge zwischen $from und $to (einschließlich).
     * Felder: cat, title, start, end (Y-m-d, einschließlich), optional time, location, color, id
     */
    private function Collect(string $from, string $to): array
    {
        $r = [];
        $add = static function (string $cat, string $title, string $s, string $e, array $extra = []) use (&$r, $from, $to): void
        {
            if ($s <= $to && $e >= $from) {
                $r[] = ['cat' => $cat, 'title' => $title, 'start' => $s, 'end' => $e] + $extra;
            }
        };
        $de = $this->ReadPropertyBoolean('EnableDE');
        $th = $this->ReadPropertyBoolean('EnableTH');
        $meteo = $this->ReadPropertyInteger('SeasonMode') === 1;
        $people = ['birthday' => $this->People('Birthdays'), 'memorial' => $this->People('Memorials')];

        for ($y = (int) substr($from, 0, 4); $y <= (int) substr($to, 0, 4); $y++) {
            $german = $de ? Holidays::germany($y, $this->ReadPropertyString('State')) : [];
            foreach ($german as $d => $names) {
                $add('holiday_de', implode(' / ', $names), $d, $d);
            }
            if ($th) {
                foreach (Holidays::thailand($y) as $d => $names) {
                    $add('holiday_th', implode(' / ', $names), $d, $d);
                }
                if ($this->ReadPropertyBoolean('SchoolTH')) {
                    foreach (Holidays::thaiSchoolHolidays($y) as [$s, $e, $name]) {
                        $add('school_th', $name . ' (Thailand)', $s, $e);
                    }
                }
            }
            if ($this->ReadPropertyBoolean('ShowSpecial')) {
                foreach (Holidays::special($y) as $d => $names) {
                    $names = array_diff($names, $german[$d] ?? []);
                    if ($names) {
                        $add('special', implode(' / ', $names), $d, $d);
                    }
                }
            }
            foreach (Holidays::seasons($y, $meteo, $this->Zone()) as $d => $name) {
                $add('season', $name . 'sanfang', $d, $d);
            }
            foreach ($people as $cat => $list) {
                foreach ($list as $p) {
                    if ($p['year'] > $y) {
                        continue;
                    }
                    // Der 29. Februar wird in Nicht-Schaltjahren am 28. Februar geführt
                    $dayOfMonth = checkdate($p['month'], $p['day'], $y) ? $p['day'] : 28;
                    $d = sprintf('%04d-%02d-%02d', $y, $p['month'], $dayOfMonth);
                    $age = $y - $p['year'];
                    $title = $p['name'];
                    if ($p['year'] > 0 && $age > 0) {
                        $title .= $cat === 'birthday' ? " ($age. Geburtstag)" : " ($age. Todestag)";
                    } elseif ($p['year'] > 0) {
                        $title .= $cat === 'birthday' ? ' (Geburt)' : ' (verstorben)';
                    }
                    $add($cat, $title, $d, $d);
                }
            }
        }

        if ($de && $this->ReadPropertyBoolean('SchoolDE')) {
            foreach ($this->SchoolEntries() as [$s, $e, $name]) {
                $add('school', $name, $s, $e);
            }
        }
        foreach ($this->ConfiguredVacations() as $v) {
            $add('vacation', $v['name'], $v['from'], $v['to']);
        }
        foreach (json_decode($this->ReadAttributeString('TileVacations'), true) ?: [] as $v) {
            $add('vacation', $v['name'], $v['from'], $v['to'], ['id' => $v['id']]);
        }

        $cache = $this->Cache()['cals'] ?? [];
        foreach ($this->Sources() as $key => $source) {
            foreach ($cache[$key]['ev'] ?? [] as $ev) {
                $extra = ['color' => $source['color'], 'source' => $source['name']];
                if (isset($ev['l'])) {
                    $extra['location'] = $ev['l'];
                }
                $title = $ev['t'] === '' ? '(ohne Titel)' : $ev['t'];
                $cat = $source['cat'];
                if ($ev['a']) {
                    $add($cat, $title, $ev['s'], $ev['e'], $extra);
                    continue;
                }
                // Kürzere Termine mit Uhrzeit machen noch keinen Urlaubs- oder freien Tag
                if ($ev['e'] - $ev['s'] < 86400 && in_array($cat, ['vacation', 'holiday_own', 'school'], true)) {
                    $cat = 'event';
                }
                $s = date('Y-m-d', $ev['s']);
                $e = date('Y-m-d', max($ev['s'], $ev['e'] - 1));
                $extra['time'] = date('H:i', $ev['s']);
                $extra['timeEnd'] = date('H:i', $ev['e']);
                $add($cat, $title, $s, $e, $extra);
            }
        }
        return $r;
    }

    /** @return array<string,array<string,array>> Datum => Kategorie => Einträge */
    private function DayMap(string $from, string $to): array
    {
        $map = [];
        for ($d = $from; $d <= $to; $d = Holidays::addDays($d, 1)) {
            $map[$d] = [];
        }
        foreach ($this->Collect($from, $to) as $e) {
            for ($d = max($from, $e['start']); $d <= min($to, $e['end']); $d = Holidays::addDays($d, 1)) {
                $entry = $e;
                if (isset($e['time'])) {
                    $minutes = static fn (string $t): int => 60 * (int) substr($t, 0, 2) + (int) substr($t, 3, 2);
                    if ($d === $e['start'] || $d === $e['end']) {
                        $begin = $d === $e['start'] ? $minutes($e['time']) : 0;
                        $end = $d === $e['end'] ? $minutes($e['timeEnd']) : 1440;
                        // Mitternacht als Ende ist das Tagesende, außer der Termin hat keine Dauer
                        $entry['minutes'] = [$begin, $end === 0 && $e['time'] !== $e['timeEnd'] ? 1440 : $end];
                    }
                    if ($e['start'] === $e['end']) {
                        $entry['time'] = $e['time'] === $e['timeEnd'] ? $e['time'] : $e['time'] . '–' . $e['timeEnd'];
                    } elseif ($d === $e['start']) {
                        $entry['time'] = 'ab ' . $e['time'];
                    } elseif ($d === $e['end']) {
                        $entry['time'] = 'bis ' . ($e['timeEnd'] === '00:00' ? '24:00' : $e['timeEnd']);
                    } else {
                        unset($entry['time']);
                    }
                }
                $map[$d][$e['cat']][] = $entry;
            }
        }
        $order = array_flip(['holiday_de', 'holiday_th', 'holiday_own', 'vacation', 'school', 'school_th', 'birthday', 'memorial', 'season', 'special', 'event']);
        foreach ($map as &$day) {
            uksort($day, static fn (string $a, string $b): int => $order[$a] <=> $order[$b]);
            if (isset($day['event'])) {
                $rank = static fn (array $e): string => !isset($e['time']) || str_starts_with($e['time'], 'bis') ? '' : str_replace('ab ', '', $e['time']);
                usort($day['event'], static fn (array $a, array $b): int => $rank($a) <=> $rank($b));
            }
        }
        return $map;
    }

    /** Arbeitstag laut Woche und Feiertagen, ohne eigenen Urlaub */
    private function IsRegularWork(string $date, array $day): bool
    {
        if (!$this->ReadPropertyBoolean('Work' . Holidays::weekday($date))) {
            return false;
        }
        if (isset($day['holiday_own'])
            || (isset($day['holiday_de']) && $this->ReadPropertyBoolean('FreeDE'))
            || (isset($day['holiday_th']) && $this->ReadPropertyBoolean('FreeTH'))) {
            return false;
        }
        return !(in_array(substr($date, 5), ['12-24', '12-31'], true) && $this->ReadPropertyBoolean('FreeXmas'));
    }

    private function IsWork(string $date, array $day): bool
    {
        return !isset($day['vacation']) && $this->IsRegularWork($date, $day);
    }

    private function MonthStats(int $year, int $month): array
    {
        $first = sprintf('%04d-%02d-01', $year, $month);
        $length = (int) date('t', strtotime($first));
        $today = date('Y-m-d');
        $r = ['days' => $length, 'work' => 0, 'personal' => 0, 'left' => 0];
        foreach ($this->DayMap($first, Holidays::addDays($first, $length - 1)) as $date => $day) {
            $r['work'] += (int) $this->IsRegularWork($date, $day);
            $work = (int) $this->IsWork($date, $day);
            $r['personal'] += $work;
            $r['left'] += $date >= $today ? $work : 0;
        }
        return $r;
    }

    /** Nächster Eintrag, der heute oder später beginnt. */
    private function NextStart(array $map, string $today, array $cats): ?array
    {
        foreach ($map as $date => $day) {
            $titles = [];
            foreach ($cats as $cat) {
                foreach ($day[$cat] ?? [] as $e) {
                    if ($e['start'] === $date) {
                        $titles[] = $e['title'];
                        $first ??= $cat;
                    }
                }
            }
            if ($titles) {
                $days = (int) round((strtotime($date . ' 12:00') - strtotime($today . ' 12:00')) / 86400);
                return ['cat' => $first, 'title' => implode(', ', array_unique($titles)), 'date' => $date, 'days' => $days];
            }
        }
        return null;
    }

    private function Titles(array $day, array $cats, bool $withTime = false): string
    {
        $r = [];
        foreach ($cats as $cat) {
            foreach ($day[$cat] ?? [] as $e) {
                $r[] = ($withTime && isset($e['time']) ? $e['time'] . ' ' : '') . $e['title'];
            }
        }
        return implode(', ', array_unique($r));
    }

    // --- Anwesenheit ---------------------------------------------------------------------------

    /** Schaltet nur beim Wechsel, damit manuelle Änderungen während des Urlaubs bestehen bleiben. */
    private function ApplyPresence(bool $vacation): bool
    {
        if (!$this->ReadPropertyBoolean('PresenceEnabled')) {
            $this->WriteAttributeString('PresenceState', '');
            return true;
        }
        $id = $this->ReadPropertyInteger('PresenceVariable');
        if ($id <= 0 || !IPS_VariableExists($id) || IPS_GetVariable($id)['VariableType'] !== 0) {
            return false;
        }
        $value = $this->ReadPropertyInteger('PresenceValue') === 1;
        $state = $this->ReadAttributeString('PresenceState');
        $active = $id . ':' . (int) $value;
        if ($vacation && $state !== $active) {
            if ($this->SwitchPresence($id, $value)) {
                $this->WriteAttributeString('PresenceState', $active);
            }
        } elseif (!$vacation && $state !== '') {
            if ($state !== $active || !$this->ReadPropertyBoolean('PresenceReset') || $this->SwitchPresence($id, !$value)) {
                $this->WriteAttributeString('PresenceState', '');
            }
        }
        return true;
    }

    private function SwitchPresence(int $id, bool $value): bool
    {
        try {
            $ok = HasAction($id) ? RequestAction($id, $value) : SetValue($id, $value);
            if ($ok === false) {
                throw new RuntimeException('Schalten wurde abgelehnt');
            }
            $this->SendDebug('Anwesenheit', $id . ' = ' . ($value ? 'true' : 'false'), 0);
            return true;
        } catch (Throwable $e) {
            // Beim nächsten Durchlauf wird es erneut versucht
            $this->LogMessage('Anwesenheitsvariable ' . $id . ' konnte nicht geschaltet werden: ' . $e->getMessage(), KL_WARNING);
            return false;
        }
    }

    // --- Konfiguration lesen -------------------------------------------------------------------

    private function Rows(string $property): array
    {
        $rows = json_decode($this->ReadPropertyString($property), true);
        return is_array($rows) ? $rows : [];
    }

    /** "TT.MM.JJJJ" oder "TT.MM." zu [Jahr|0, Monat, Tag] */
    private static function ParseGerman(string $text, bool $needYear): ?array
    {
        if (!preg_match('/^\s*(\d{1,2})\.(\d{1,2})\.(\d{4})?\s*$/', $text, $m)) {
            return null;
        }
        $year = (int) ($m[3] ?? 0);
        if (($needYear && $year === 0) || !checkdate((int) $m[2], (int) $m[1], $year ?: 2000)) {
            return null;
        }
        return [$year, (int) $m[2], (int) $m[1]];
    }

    private function People(string $property): array
    {
        $r = [];
        foreach ($this->Rows($property) as $row) {
            $d = self::ParseGerman((string) ($row['Date'] ?? ''), false);
            if ($d !== null) {
                $r[] = ['name' => (string) ($row['Name'] ?? ''), 'year' => $d[0], 'month' => $d[1], 'day' => $d[2]];
            }
        }
        return $r;
    }

    private function ConfiguredVacations(): array
    {
        $r = [];
        foreach ($this->Rows('Vacations') as $row) {
            $from = self::ParseGerman((string) ($row['From'] ?? ''), true);
            $to = self::ParseGerman((string) ($row['To'] ?? ''), true);
            if ($from !== null && $to !== null) {
                $from = vsprintf('%04d-%02d-%02d', $from);
                $to = vsprintf('%04d-%02d-%02d', $to);
                if ($to >= $from) {
                    $r[] = ['name' => (string) ($row['Name'] ?? 'Urlaub'), 'from' => $from, 'to' => $to];
                }
            }
        }
        return $r;
    }

    private function HasInvalidDates(): bool
    {
        return count($this->ConfiguredVacations()) !== count($this->Rows('Vacations'))
            || count($this->People('Birthdays')) !== count($this->Rows('Birthdays'))
            || count($this->People('Memorials')) !== count($this->Rows('Memorials'));
    }

    /** Aktive Online-Kalender und Dateien */
    private function Sources(): array
    {
        $r = [];
        foreach (['Calendars' => 'URL', 'Files' => 'Data'] as $property => $field) {
            foreach ($this->Rows($property) as $row) {
                $data = trim((string) ($row[$field] ?? ''));
                if (!($row['Active'] ?? true) || $data === '') {
                    continue;
                }
                $r[($field === 'URL' ? 'u' : 'f') . sha1($data)] = [
                    'name'  => (string) ($row['Name'] ?? ''),
                    'file'  => $field === 'Data',
                    'data'  => $data,
                    'cat'   => (string) ($row['Category'] ?? 'event'),
                    'color' => sprintf('#%06X', max(0, (int) ($row['Color'] ?? 0x3B82F6)) & 0xFFFFFF)
                ];
            }
        }
        return $r;
    }

    // --- Abruf und Zwischenspeicher ------------------------------------------------------------

    private function Cache(): array
    {
        if ($this->cache === null) {
            $raw = $this->ReadAttributeString('Cache');
            $json = $raw === '' ? '' : gzuncompress((string) base64_decode($raw));
            $this->cache = $json ? (json_decode($json, true) ?: []) : [];
        }
        return $this->cache;
    }

    private function StoreCache(array $cache): void
    {
        $this->cache = $cache;
        $this->WriteAttributeString('Cache', base64_encode(gzcompress(json_encode($cache, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE))));
    }

    private function SchoolEntries(): array
    {
        $state = substr($this->ReadPropertyString('State'), 0, 2);
        $school = $this->Cache()['school'] ?? [];
        if (($school['state'] ?? '') === $state && !empty($school['ev'])) {
            return $school['ev'];
        }
        // Mitgelieferter Stand, falls (noch) kein Abruf möglich war
        return json_decode(file_get_contents(__DIR__ . '/../libs/schulferien.json'), true)[$state] ?? [];
    }

    private function FetchSchool(array $old): array
    {
        $state = substr($this->ReadPropertyString('State'), 0, 2);
        if (!$this->ReadPropertyBoolean('EnableDE') || !$this->ReadPropertyBoolean('SchoolDE')) {
            return [];
        }
        $same = ($old['state'] ?? '') === $state;
        if ($same && ($old['err'] ?? '') === '' && time() - ($old['ts'] ?? 0) < 86400) {
            return $old;
        }
        $year = (int) date('Y');
        $r = ['state' => $state, 'ts' => time(), 'err' => '', 'ev' => []];
        try {
            // Die Schnittstelle liefert höchstens drei Jahre je Abfrage
            foreach ([[$year - 1, $year], [$year + 1, $year + 2]] as [$a, $b]) {
                $json = $this->Download("https://openholidaysapi.org/SchoolHolidays?countryIsoCode=DE&subdivisionCode=DE-$state&languageIsoCode=DE&validFrom=$a-01-01&validTo=$b-12-31", 1024 * 1024);
                $list = json_decode($json, true);
                if (!is_array($list) || !array_is_list($list)) {
                    throw new RuntimeException('Unerwartete Antwort');
                }
                foreach ($list as $h) {
                    // Abweichende Regelungen (Nordseeinseln, Berufsschulen) gelten nicht allgemein
                    $groups = array_column($h['groups'] ?? [], 'code');
                    if (!empty($h['comment']) || ($groups && !preg_grep('/ABS$/', $groups))) {
                        continue;
                    }
                    if (isset($h['startDate'], $h['endDate'], $h['name'][0]['text'])) {
                        $r['ev'][$h['startDate'] . $h['name'][0]['text']] = [$h['startDate'], $h['endDate'], $h['name'][0]['text']];
                    }
                }
            }
            $r['ev'] = array_values($r['ev']);
            if (!$r['ev']) {
                throw new RuntimeException('Keine Daten erhalten');
            }
        } catch (Throwable $e) {
            $this->LogMessage('Schulferien: ' . $e->getMessage(), KL_WARNING);
            $r = ($same ? $old : ['state' => $state, 'ts' => 0, 'ev' => []]);
            $r['err'] = $e->getMessage();
        }
        return $r;
    }

    private function Download(string $url, int $limit): string
    {
        $url = preg_replace('#^webcals?://#i', 'https://', $url);
        if (!preg_match('#^https?://#i', $url)) {
            throw new RuntimeException('Die Adresse muss mit https:// beginnen');
        }
        $body = '';
        $tooBig = false;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_ENCODING       => '',
            CURLOPT_USERAGENT      => 'Symcon KalenderPlus',
            CURLOPT_WRITEFUNCTION  => static function ($ch, string $chunk) use (&$body, &$tooBig, $limit): int
            {
                if (strlen($body) + strlen($chunk) > $limit) {
                    $tooBig = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            }
        ]);
        $ok = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($ch);
        if ($tooBig) {
            throw new RuntimeException('Der Kalender ist größer als ' . intdiv($limit, 1048576) . ' MB');
        }
        if ($ok === false) {
            // curl_strerror statt curl_error, damit die geheime Adresse nie im Log landet
            throw new RuntimeException('Verbindung fehlgeschlagen: ' . curl_strerror($errno));
        }
        if ($code !== 200) {
            throw new RuntimeException('Server antwortet mit HTTP ' . $code . ($code === 404 ? ' (Adresse prüfen)' : ''));
        }
        return $body;
    }

    private function HasSourceErrors(): bool
    {
        $cache = $this->Cache();
        foreach ($this->Sources() as $key => $source) {
            if (($cache['cals'][$key]['err'] ?? '') !== '') {
                return true;
            }
        }
        return false;
    }

    private function SourceStatus(): array
    {
        $cache = $this->Cache();
        $row = static fn (string $name, array $c): array => [
            'Name'     => $name,
            'Count'    => count($c['ev'] ?? []),
            'Time'     => empty($c['ts']) ? '-' : date('d.m.Y H:i', $c['ts']),
            'State'    => $c === [] ? 'Noch nicht abgerufen' : (($c['err'] ?? '') === '' ? 'OK' : $c['err']),
            'rowColor' => ($c['err'] ?? '') === '' ? '' : '#FFC0C0'
        ];
        $r = [];
        if ($this->ReadPropertyBoolean('EnableDE') && $this->ReadPropertyBoolean('SchoolDE')) {
            $r[] = $row('Schulferien (OpenHolidays)', $cache['school'] ?? []);
        }
        foreach ($this->Sources() as $key => $source) {
            $r[] = $row($source['name'], $cache['cals'][$key] ?? []);
        }
        return array_map(static function (array $x): array
        {
            if ($x['rowColor'] === '') {
                unset($x['rowColor']);
            }
            return $x;
        }, $r);
    }

    // --- Hilfsfunktionen -----------------------------------------------------------------------

    private function EditTileVacations(callable $change): void
    {
        $lock = 'PKAL_Vacation_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 3000)) {
            throw new Exception('Urlaubsliste ist gerade gesperrt, bitte erneut versuchen');
        }
        try {
            $list = json_decode($this->ReadAttributeString('TileVacations'), true) ?: [];
            $this->WriteAttributeString('TileVacations', json_encode($change($list)));
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function CheckDate(string $date): string
    {
        if ($date === '') {
            return date('Y-m-d');
        }
        if (!preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $date, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidArgumentException('Datum bitte als YYYY-MM-DD angeben');
        }
        return $date;
    }

    private function German(string $date): string
    {
        return substr($date, 8, 2) . '.' . substr($date, 5, 2) . '.' . substr($date, 0, 4);
    }

    private function Zone(): DateTimeZone
    {
        return new DateTimeZone(date_default_timezone_get());
    }

    private function SetValueIfExists(string $ident, mixed $value): void
    {
        if (@$this->GetIDForIdent($ident) !== false) {
            $this->SetValue($ident, $value);
        }
    }

    private function RegisterVariables(): void
    {
        $bool = static fn (string $icon): array => [
            'PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
            'ICON'         => $icon,
            'OPTIONS'      => json_encode([
                ['Value' => false, 'Caption' => 'Nein', 'IconActive' => false, 'IconValue' => '', 'ColorActive' => false, 'ColorValue' => -1],
                ['Value' => true, 'Caption' => 'Ja', 'IconActive' => false, 'IconValue' => '', 'ColorActive' => false, 'ColorValue' => -1]
            ])
        ];
        $value = static fn (string $icon, string $suffix = ''): array => [
            'PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
            'ICON'         => $icon,
            'SUFFIX'       => $suffix
        ];
        $de = $this->ReadPropertyBoolean('EnableDE');
        $th = $this->ReadPropertyBoolean('EnableTH');
        $list = [
            ['Workday', 'Arbeitstag heute', 0, $bool('briefcase'), true],
            ['WorkdayTomorrow', 'Arbeitstag morgen', 0, $bool('briefcase'), true],
            ['Vacation', 'Urlaub heute', 0, $bool('umbrella-beach'), true],
            ['VacationName', 'Urlaub Bezeichnung', 3, $value('umbrella-beach'), true],
            ['Holiday', 'Feiertag heute', 0, $bool('star'), true],
            ['HolidayDE', 'Feiertag Deutschland', 3, $value('star'), $de],
            ['HolidayTH', 'Feiertag Thailand', 3, $value('star'), $th],
            ['SchoolHoliday', 'Schulferien heute', 0, $bool('school'), true],
            ['SchoolHolidayName', 'Schulferien Bezeichnung', 3, $value('school'), true],
            ['Birthdays', 'Geburtstage heute', 3, $value('cake-candles'), true],
            ['Memorials', 'Todestage heute', 3, $value('candle-holder'), true],
            ['EventsToday', 'Termine heute', 3, $value('calendar-day'), true],
            ['Season', 'Jahreszeit', 3, $value('leaf'), true],
            ['SeasonTH', 'Jahreszeit Thailand', 3, $value('leaf'), $th],
            ['Week', 'Kalenderwoche', 1, $value('calendar-week'), true],
            ['DayOfYear', 'Tag im Jahr', 1, $value('calendar'), true],
            ['DaysInMonth', 'Tage im Monat', 1, $value('calendar'), true],
            ['WorkdaysMonth', 'Arbeitstage im Monat', 1, $value('briefcase'), true],
            ['WorkdaysPersonal', 'Arbeitstage im Monat abzüglich Urlaub', 1, $value('briefcase'), true],
            ['WorkdaysLeft', 'Verbleibende Arbeitstage im Monat', 1, $value('briefcase'), true],
            ['NextHoliday', 'Nächster Feiertag', 3, $value('star'), true],
            ['NextHolidayDays', 'Tage bis Feiertag', 1, $value('star', ' Tage'), true],
            ['NextSchool', 'Nächste Schulferien', 3, $value('school'), true],
            ['NextSchoolDays', 'Tage bis Schulferien', 1, $value('school', ' Tage'), true],
            ['NextVacation', 'Nächster Urlaub', 3, $value('umbrella-beach'), true],
            ['NextVacationDays', 'Tage bis Urlaub', 1, $value('umbrella-beach', ' Tage'), true],
            ['NextBirthday', 'Nächster Geburtstag', 3, $value('cake-candles'), true],
            ['NextBirthdayDays', 'Tage bis Geburtstag', 1, $value('cake-candles', ' Tage'), true]
        ];
        foreach ($list as $i => [$ident, $name, $type, $presentation, $keep]) {
            $this->MaintainVariable($ident, $name, $type, $presentation, ($i + 1) * 10, $keep);
        }
    }
}
