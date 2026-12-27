<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/Holidays.php';
require_once __DIR__ . '/../libs/ICS.php';
require_once __DIR__ . '/../libs/Planner.php';
require_once __DIR__ . '/../libs/Google.php';

use KalenderPlus\Google;
use KalenderPlus\Holidays;
use KalenderPlus\ICS;
use KalenderPlus\Planner;

class KalenderPlus extends IPSModuleStrict
{
    private const STATUS_SOURCE = 201;
    private const STATUS_DATE = 202;
    private const STATUS_PRESENCE = 203;

    private const STATUS_RULE = 204;
    private const STATUS_REMINDER = 205;
    private const STATUS_GOOGLE = 206;

    private const MODULE_TILE = '{B5B875BB-9B76-45FD-4E67-2607E45B3AC4}';
    private const MODULE_WEBFRONT = '{3565B1F2-8F7B-4311-A4B6-1BF1D868F39E}';

    private const DEFAULT_REMINDERS = [
        ['Active' => true, 'Category' => 'birthday', 'Text' => '', 'Amount' => 3, 'Unit' => 'days', 'Time' => '09:00'],
        ['Active' => true, 'Category' => 'event', 'Text' => '', 'Amount' => 30, 'Unit' => 'minutes', 'Time' => '09:00'],
        ['Active' => true, 'Category' => 'waste', 'Text' => '', 'Amount' => 1, 'Unit' => 'days', 'Time' => '18:00']
    ];

    private const MAX_DOWNLOAD = 8 * 1024 * 1024;

    /** Ab diesem Stand sind die Freigaben je Kalender in der Konfiguration enthalten */
    private const CONFIG_VERSION = 5;

    private ?array $cache = null;

    public function Create(): void
    {
        parent::Create();

        foreach (['EnableDE' => true, 'SchoolDE' => true, 'EnableTH' => true, 'SchoolTH' => false, 'ShowSpecial' => true,
            'Work1' => true, 'Work2' => true, 'Work3' => true, 'Work4' => true, 'Work5' => true, 'Work6' => false, 'Work7' => false,
            'FreeDE' => true, 'FreeTH' => false, 'FreeXmas' => false, 'TileEdit' => false,
            'PresenceEnabled' => false, 'PresenceReset' => true, 'ReminderEnabled' => false, 'RulesEnabled' => false, 'GoogleEnabled' => false] as $name => $default) {
            $this->RegisterPropertyBoolean($name, $default);
        }
        foreach (['SeasonMode' => 0, 'SyncInterval' => 60, 'PresenceVariable' => 0, 'PresenceValue' => 0] as $name => $default) {
            $this->RegisterPropertyInteger($name, $default);
        }
        $this->RegisterPropertyFloat('VacationDays', 30);
        $this->RegisterPropertyString('ReminderFrom', '07:00');
        $this->RegisterPropertyString('ReminderTo', '22:00');
        $this->RegisterPropertyString('Reminders', json_encode(self::DEFAULT_REMINDERS));
        $this->RegisterPropertyString('GoogleKey', '');
        $this->RegisterPropertyString('GoogleCalendar', '');
        $this->RegisterPropertyString('State', 'RP');
        $this->RegisterPropertyString('DefaultView', 'month');
        $this->RegisterPropertyString('MarkStyle', 'bar');
        foreach (['Vacations', 'VacationAdjust', 'Birthdays', 'Memorials', 'Calendars', 'Files', 'ReminderTargets', 'Rules'] as $name) {
            $this->RegisterPropertyString($name, '[]');
        }

        $this->RegisterAttributeString('Cache', '');
        $this->RegisterAttributeString('TileVacations', '[]');
        $this->RegisterAttributeString('PresenceState', '');
        $this->RegisterAttributeString('PresenceSource', '');
        $this->RegisterAttributeInteger('ConfigVersion', 0);
        $this->RegisterAttributeString('Entries', '[]');
        $this->RegisterAttributeString('ReminderSent', '{}');
        $this->RegisterAttributeString('ReminderConfig', '');
        $this->RegisterAttributeString('ReminderError', '');
        $this->RegisterAttributeString('RuleState', '{}');
        $this->RegisterAttributeString('GoogleDeleted', '{}');
        $this->RegisterAttributeString('GoogleMarker', '');
        $this->RegisterAttributeString('GoogleError', '');

        $this->RegisterTimer('DayTimer', 0, 'PKAL_Update($_IPS[\'TARGET\']);');
        $this->RegisterTimer('SyncTimer', 0, 'PKAL_Synchronize($_IPS[\'TARGET\']);');

        $this->RegisterTimer('ScheduleTimer', 0, 'PKAL_CheckSchedule($_IPS[\'TARGET\']);');

        $this->SetVisualizationType(1);
    }

    /**
     * Ergänzt nach einem Update die neuen Einstellungen so, dass sich bestehende Instanzen wie bisher verhalten.
     * Symcon ruft dies nur für vorhandene Instanzen auf, neue erhalten die strengeren Vorgaben.
     */
    public function Migrate(string $JSONData): string
    {
        parent::Migrate($JSONData);

        $data = json_decode($JSONData);
        if (!isset($data->configuration, $data->attributes) || !is_object($data->configuration) || !is_object($data->attributes)
            || ($data->attributes->ConfigVersion ?? 0) >= self::CONFIG_VERSION) {
            return '';
        }
        $data->configuration->TileEdit ??= true;
        foreach (['Calendars', 'Files'] as $property) {
            $rows = json_decode((string) ($data->configuration->$property ?? ''), true);
            if (!is_array($rows)) {
                continue;
            }
            foreach ($rows as &$row) {
                $row += ['Presence' => true, 'Busy' => false];
                if ($property === 'Calendars') {
                    $row += ['Insecure' => self::IsPlainHttp((string) ($row['URL'] ?? ''))];
                }
            }
            unset($row);
            $data->configuration->$property = json_encode($rows);
        }
        $data->attributes->ConfigVersion = self::CONFIG_VERSION;
        return json_encode($data, JSON_PRESERVE_ZERO_FRACTION);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        if ($this->ReadAttributeInteger('ConfigVersion') < self::CONFIG_VERSION) {
            $this->WriteAttributeInteger('ConfigVersion', self::CONFIG_VERSION);
        }

        $this->RegisterVariables();

        foreach ($this->GetReferenceList() as $id) {
            $this->UnregisterReference($id);
        }
        $used = array_merge(
            [$this->ReadPropertyInteger('PresenceVariable')],
            array_column($this->Rows('ReminderTargets'), 'Instance'),
            array_column($this->Rows('Rules'), 'Variable')
        );
        foreach (array_unique(array_map('intval', $used)) as $id) {
            if ($id > 0 && IPS_ObjectExists($id)) {
                $this->RegisterReference($id);
            }
        }

        if (IPS_GetKernelRunlevel() !== KR_READY) {
            $this->RegisterMessage(0, IPS_KERNELSTARTED);
            return;
        }

        $this->MigrateTileVacations();
        // Nach geänderten Einstellungen nicht rückwirkend für bereits fällige Einträge erinnern
        $config = sha1(json_encode([$this->ReadPropertyBoolean('ReminderEnabled'), $this->ReadPropertyString('Reminders'), $this->ReadPropertyString('ReminderFrom'), $this->ReadPropertyString('ReminderTo')]));
        if ($config !== $this->ReadAttributeString('ReminderConfig')) {
            $this->WriteAttributeString('ReminderConfig', $config);
            $this->WriteAttributeString('ReminderError', '');
            $this->SkipDueReminders('');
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
        unset($action);
        $plain = array_column(array_filter($this->Sources(), static fn (array $s): bool => !$s['file'] && self::IsPlainHttp($s['data'])), 'name');
        foreach ($form['elements'] as &$element) {
            if (($element['name'] ?? '') === 'PresenceWarning') {
                $element['visible'] = $this->ReadPropertyBoolean('PresenceEnabled') && $this->ReadPropertyBoolean('TileEdit');
            } elseif (($element['name'] ?? '') === 'InsecureWarning' && $plain) {
                $element['visible'] = true;
                $element['caption'] .= ' Betroffen: ' . implode(', ', $plain);
            }
        }
        unset($element);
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
        $away = $this->IsAway($day);
        $this->SetValue('Away', $away);
        $this->SetValue('VacationName', $this->Titles($day, ['vacation']));
        $this->SetValue('WasteToday', $this->Titles($day, ['waste']));
        $this->SetValue('WasteTomorrow', $this->Titles($tomorrow, ['waste']));
        $balance = $this->VacationBalance($year);
        $this->SetValueIfExists('VacationTaken', $balance['taken']);
        $this->SetValueIfExists('VacationPlanned', $balance['planned']);
        $this->SetValueIfExists('VacationLeft', $balance['left']);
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
            'NextBirthday' => ['birthday'],
            'NextWaste'    => ['waste']
        ] as $ident => $cats) {
            $next = $this->NextStart($map, $today, $cats);
            $this->SetValue($ident, $next === null ? '' : $next['title'] . ', ' . $this->German($next['date']));
            $this->SetValue($ident . 'Days', $next === null ? -1 : $next['days']);
        }

        $presenceOk = $this->ApplyPresence($this->PresenceSource($today));
        $this->CheckSchedule();
        if (!$presenceOk) {
            $this->SetStatus(self::STATUS_PRESENCE);
        } elseif ($this->HasInvalidDates()) {
            $this->SetStatus(self::STATUS_DATE);
        } elseif ($this->HasInvalidRules()) {
            $this->SetStatus(self::STATUS_RULE);
        } elseif ($this->ReadPropertyBoolean('GoogleEnabled') && $this->ReadAttributeString('GoogleError') !== '') {
            $this->SetStatus(self::STATUS_GOOGLE);
        } elseif ($this->ReadAttributeString('ReminderError') !== '') {
            $this->SetStatus(self::STATUS_REMINDER);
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
                    $data = $source['file'] ? base64_decode($source['data'], true) : $this->Download($source['data'], self::MAX_DOWNLOAD, $source['insecure']);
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
        $this->RunGoogle(true);
        $this->Update();
        $this->UpdateFormField('SyncStatus', 'values', json_encode($this->SourceStatus()));
        return !$this->HasSourceErrors() && $this->ReadAttributeString('GoogleError') === '';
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
            'away'          => $this->IsAway($day),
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

    /** Trägt Urlaub ein (Datum "YYYY-MM-DD") und liefert die Kennung. Er gilt als verreist. */
    public function AddVacation(string $Name, string $From, string $To): string
    {
        return $this->SaveEntry(['cat' => 'vacation', 'title' => $Name, 'from' => $this->CheckDate($From), 'to' => $this->CheckDate($To)]);
    }

    /** Legt einen Termin an. Leere Uhrzeiten ("HH:MM") bedeuten ganztägig. Liefert die Kennung. */
    public function AddEvent(string $Title, string $From, string $To, string $TimeFrom, string $TimeTo): string
    {
        return $this->SaveEntry(['cat' => 'event', 'title' => $Title, 'from' => $this->CheckDate($From), 'to' => $this->CheckDate($To), 'time' => $TimeFrom, 'timeEnd' => $TimeTo]);
    }

    /** Löscht einen über Kachel oder Skript angelegten Eintrag, bei Serien die ganze Serie. */
    public function DeleteEntry(string $ID): bool
    {
        $found = false;
        $this->EditEntries(function (array $list) use ($ID, &$found): array
        {
            $found = isset($list[$ID]);
            if ($found && !empty($list[$ID]['g'])) {
                $this->Tombstone($ID, false, $list[$ID]['gcal'] ?? '');
            }
            unset($list[$ID]);
            return $list;
        });
        if ($found) {
            $this->ScheduleGoogle();
            $this->Update();
        }
        return $found;
    }

    /** Bisheriger Name von DeleteEntry */
    public function DeleteVacation(string $ID): bool
    {
        return $this->DeleteEntry($ID);
    }

    /** Urlaubskonto eines Jahres als JSON: total, taken, planned, left */
    public function GetVacationBalance(int $Year): string
    {
        return json_encode($this->VacationBalance($Year));
    }

    /** Brückentage eines Jahres als JSON-Liste */
    public function GetBridgeDays(int $Year): string
    {
        return json_encode($this->Bridges($Year, "$Year-01-01"));
    }

    /** Überträgt neue, geänderte und gelöschte Einträge sofort nach Google. */
    public function PushGoogle(): void
    {
        $this->RunGoogle(false);
        $this->Update();
    }

    /** Prüft Schlüssel, Freigabe und Schreibrecht für Google. */
    public function TestGoogle(): bool
    {
        try {
            $this->GoogleClient()->check();
        } catch (Throwable $e) {
            echo $e->getMessage();
            return false;
        }
        echo 'Verbindung steht. Einträge können in den Google-Kalender geschrieben werden.';
        return true;
    }

    /** Sendet eine Testnachricht an alle Ziele. */
    public function SendTestReminder(): bool
    {
        if (!$this->Targets()) {
            echo 'Bitte zuerst eine Visualisierung als Ziel eintragen und die Änderungen übernehmen.';
            return false;
        }
        $error = $this->Notify('Kalender', 'Testnachricht: Erinnerungen kommen an.');
        $this->WriteAttributeString('ReminderError', $error);
        echo $error === '' ? 'Die Testnachricht wurde an Symcon übergeben.' : $error;
        $this->Update();
        return $error === '';
    }

    /** Verschickt fällige Erinnerungen, wertet die Schaltregeln aus und plant den nächsten Zeitpunkt. */
    public function CheckSchedule(): void
    {
        $lock = 'PKAL_Schedule_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 2000)) {
            $this->SetTimerInterval('ScheduleTimer', 15000);
            return;
        }
        try {
            $now = $this->getTime();
            $next = min($this->ProcessReminders($now), $this->ProcessRules($now), $now + 3600);
            $this->SetTimerInterval('ScheduleTimer', max(1, $next - $now) * 1000);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    // --- Kachel --------------------------------------------------------------------------------

    public function GetVisualizationTile(): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        $view = $this->ReadPropertyString('DefaultView');
        $messages = [['type' => 'init', 'view' => $view]];
        if ($view === 'year') {
            $messages[] = $this->YearPayload((int) date('Y'));
        } elseif ($view === 'plan') {
            $messages[] = $this->PlanPayload((int) date('Y'));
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
                } elseif (preg_match('/^P((?:19|20|21)\d\d)$/', (string) $Value, $m)) {
                    $this->UpdateVisualizationValue(json_encode($this->PlanPayload((int) $m[1]), JSON_UNESCAPED_UNICODE));
                }
                break;
            case 'PresenceWarning':
                // Nur die Anzeige im geöffneten Formular, sobald dort ein Haken geändert wird
                $this->UpdateFormField('PresenceWarning', 'visible', (bool) $Value);
                break;
            case 'SaveEntry':
            case 'DeleteEntry':
                if (!$this->ReadPropertyBoolean('TileEdit')) {
                    throw new Exception('Das Bearbeiten über die Kachel ist deaktiviert');
                }
                if ($Ident === 'DeleteEntry') {
                    $this->DeleteEntry((string) $Value);
                    break;
                }
                $entry = json_decode((string) $Value, true);
                $this->SaveEntry(is_array($entry) ? $entry : []);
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
        $own = [];
        foreach ($map as $date => $day) {
            $ts = strtotime($date);
            $entries = [];
            foreach ($day as $list) {
                foreach ($list as $e) {
                    if (isset($e['id'])) {
                        $own[$e['id']] = true;
                    }
                    $entries[] = array_filter([
                        'c'  => $e['cat'],
                        't'  => $e['title'],
                        'h'  => $e['time'] ?? null,
                        'l'  => $e['location'] ?? null,
                        'f'  => $e['color'] ?? null,
                        'id' => $e['id'] ?? null,
                        'm'  => $e['minutes'] ?? null,
                        'o'  => empty($e['home']) ? null : 1,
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
        foreach ([['holiday_de', 'holiday_th', 'holiday_own'], ['school', 'school_th'], ['vacation'], ['birthday'], ['memorial'], ['waste'], ['season']] as $cats) {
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
            'mark'   => $this->ReadPropertyString('MarkStyle'),
            'season' => Holidays::season($today, $this->ReadPropertyInteger('SeasonMode') === 1, $this->Zone()),
            'stats'  => $stats,
            'days'   => $days,
            'up'     => $up,
            'google' => $this->ReadPropertyBoolean('GoogleEnabled'),
            'own'    => (object) array_map(static function (array $e): array
            {
                $e['g'] = !empty($e['google']) ? (($e['ghash'] ?? '') === self::EntryHash($e) ? 'ok' : 'wait') : '';
                return array_diff_key($e, ['gcal' => 1, 'gup' => 1, 'ghash' => 1, 'inst' => 1]);
            }, array_intersect_key($this->Entries(), $own))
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

    /** Planer: Urlaubskonto, eingetragener Urlaub und Brückentage */
    private function PlanPayload(int $year): array
    {
        $today = date('Y-m-d');
        $map = $this->DayMap("$year-01-01", "$year-12-31");
        $vacations = [];
        foreach ($this->Collect("$year-01-01", "$year-12-31") as $e) {
            if ($e['cat'] !== 'vacation') {
                continue;
            }
            $days = 0;
            for ($d = max($e['start'], "$year-01-01"); $d <= min($e['end'], "$year-12-31"); $d = Holidays::addDays($d, 1)) {
                $days += (int) $this->IsRegularWork($d, $map[$d]);
            }
            $vacations[] = ['t' => $e['title'], 's' => $e['start'], 'z' => $e['end'], 'n' => $days, 'o' => !empty($e['home'])];
        }
        usort($vacations, static fn (array $a, array $b): int => $a['s'] <=> $b['s']);
        return ['type' => 'plan', 'year' => (string) $year, 'today' => $today, 'edit' => $this->ReadPropertyBoolean('TileEdit'), 'google' => $this->ReadPropertyBoolean('GoogleEnabled'),
            'balance' => $this->ReadPropertyFloat('VacationDays') > 0 ? $this->VacationBalance($year) : null,
            'vacations' => $vacations, 'bridges' => $this->Bridges($year, $today)];
    }

    private function VacationBalance(int $year): array
    {
        $today = date('Y-m-d');
        $total = $this->ReadPropertyFloat('VacationDays');
        foreach ($this->Rows('VacationAdjust') as $row) {
            if ((int) ($row['Year'] ?? 0) === $year) {
                $total += (float) ($row['Days'] ?? 0);
            }
        }
        $r = ['total' => $total, 'taken' => 0.0, 'planned' => 0.0];
        foreach ($this->DayMap("$year-01-01", "$year-12-31") as $date => $day) {
            if (isset($day['vacation']) && $this->IsRegularWork($date, $day)) {
                $r[$date < $today ? 'taken' : 'planned']++;
            }
        }
        $r['left'] = $total - $r['taken'] - $r['planned'];
        return $r;
    }

    private function Bridges(int $year, string $from): array
    {
        $days = [];
        foreach ($this->DayMap(($year - 1) . '-12-15', ($year + 1) . '-01-15') as $date => $day) {
            $work = $this->IsRegularWork($date, $day);
            $days[$date] = [
                'work'     => $work,
                'holiday'  => !$work && $this->ReadPropertyBoolean('Work' . Holidays::weekday($date)),
                'vacation' => isset($day['vacation']),
                'school'   => isset($day['school'])
            ];
        }
        return array_values(array_filter(Planner::bridges($days), static fn (array $b): bool => (int) substr($b['from'], 0, 4) === $year && $b['from'] >= $from));
    }

    // --- Datensammlung -------------------------------------------------------------------------

    /**
     * Alle Einträge zwischen $from und $to (einschließlich).
     * Felder: cat, title, start, end (Y-m-d, einschließlich), optional time, timeEnd, location, color, id, home, source
     *
     * Mit $internal zusätzlich match (echter Titel eines Kalenders, der nur "Belegt" anzeigt) und presence (darf
     * die Anwesenheit schalten). Diese Angaben dürfen nie angezeigt, gesendet oder ins Protokoll geschrieben werden.
     */
    private function Collect(string $from, string $to, bool $internal = false): array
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
            $add('vacation', $v['name'], $v['from'], $v['to'], $v['home'] ? ['home' => true] : []);
        }
        foreach ($this->Entries() as $id => $v) {
            $extra = ['id' => $id];
            if ($v['home']) {
                $extra['home'] = true;
            }
            if ($v['time'] !== '') {
                $extra += ['time' => $v['time'], 'timeEnd' => $v['timeEnd']];
            }
            if ($v['location'] !== '') {
                $extra['location'] = $v['location'];
            }
            // Ein Ende um 00:00 gehört zum Vortag
            $end = $v['timeEnd'] === '00:00' && $v['to'] > $v['from'] ? Holidays::addDays($v['to'], -1) : $v['to'];
            $span = Planner::daysBetween($v['from'], $end);
            if (isset($v['inst'])) {
                // In Google wurden einzelne Termine der Serie verschoben oder gelöscht
                foreach ($v['inst'] as [$s, $e, $time, $timeEnd, $title, $location]) {
                    $last = $timeEnd === '00:00' && $e > $s ? Holidays::addDays($e, -1) : $e;
                    $add($v['cat'], $title, $s, $last, ['id' => $id] + ($v['home'] ? ['home' => true] : [])
                        + ($time === '' ? [] : ['time' => $time, 'timeEnd' => $timeEnd]) + ($location === '' ? [] : ['location' => $location]));
                }
                continue;
            }
            foreach (Planner::occurrences($v['from'], $end, $v['repeat'], $v['until'], $from, $to) as $d) {
                $add($v['cat'], $v['title'], $d, Holidays::addDays($d, $span), $extra);
            }
        }

        $cache = $this->Cache()['cals'] ?? [];
        // Eigene Termine kommen über das iCal-Abo ein zweites Mal zurück, gelöschte oft noch Stunden später
        $known = $this->Entries() + (json_decode($this->ReadAttributeString('GoogleDeleted'), true) ?: []);
        foreach ($this->Sources() as $key => $source) {
            foreach ($cache[$key]['ev'] ?? [] as $ev) {
                if (isset($ev['u'], $known[$ev['u']])) {
                    continue;
                }
                $extra = ['color' => $source['color'], 'source' => $source['name']];
                if ($internal && $source['presence']) {
                    $extra['presence'] = true;
                }
                if (isset($ev['l']) && !$source['busy']) {
                    $extra['location'] = $ev['l'];
                }
                $title = $ev['t'] === '' ? '(ohne Titel)' : $ev['t'];
                if ($source['busy']) {
                    if ($internal) {
                        $extra['match'] = $title;
                    }
                    $title = 'Belegt';
                }
                $cat = $source['cat'];
                if ($cat === 'vacation_home') {
                    $cat = 'vacation';
                    $extra['home'] = true;
                }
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
        $order = array_flip(['holiday_de', 'holiday_th', 'holiday_own', 'vacation', 'school', 'school_th', 'waste', 'birthday', 'memorial', 'season', 'special', 'event']);
        foreach ($map as &$day) {
            uksort($day, static fn (string $a, string $b): int => $order[$a] <=> $order[$b]);
            if (isset($day['event'])) {
                $rank = static fn (array $e): string => !isset($e['time']) || str_starts_with($e['time'], 'bis') ? '' : str_replace('ab ', '', $e['time']);
                usort($day['event'], static fn (array $a, array $b): int => $rank($a) <=> $rank($b));
            }
        }
        return $map;
    }

    /** Verreist, also mindestens ein Urlaub, der nicht zu Hause stattfindet */
    private function IsAway(array $day): bool
    {
        foreach ($day['vacation'] ?? [] as $e) {
            if (empty($e['home'])) {
                return true;
            }
        }
        return false;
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

    // --- Eigene Einträge -----------------------------------------------------------------------

    /** @return array<string,array> Kennung => Eintrag */
    private function Entries(): array
    {
        return json_decode($this->ReadAttributeString('Entries'), true) ?: [];
    }

    /** Prüft und speichert einen Eintrag. Mit bekannter "id" wird er geändert. */
    private function SaveEntry(array $in): string
    {
        $text = static fn (string $key, int $max): string => mb_substr(trim((string) ($in[$key] ?? '')), 0, $max);
        $cat = $text('cat', 20);
        if (!in_array($cat, ['event', 'vacation', 'waste', 'holiday_own'], true)) {
            throw new InvalidArgumentException('Unbekannte Art');
        }
        if ($text('from', 10) === '' || $text('to', 10) === '') {
            throw new InvalidArgumentException('Datum fehlt');
        }
        $from = $this->CheckDate($text('from', 10));
        $to = $this->CheckDate($text('to', 10));
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        $timed = in_array($cat, ['event', 'waste'], true) && $text('time', 5) !== '';
        $time = $timed ? Planner::minutes($text('time', 5)) : null;
        $timeEnd = $timed ? (Planner::minutes($text('timeEnd', 5)) ?? $time) : null;
        if ($timed && ($time === null || $time >= 1440 || $timeEnd >= 1440 || ($from === $to && $timeEnd < $time))) {
            throw new InvalidArgumentException('Uhrzeit ist ungültig');
        }
        $repeat = $text('repeat', 10);
        if (!in_array($repeat, Planner::REPEATS, true)) {
            throw new InvalidArgumentException('Wiederholung ist ungültig');
        }
        if (Planner::daysBetween($from, $to) >= (['week' => 7, '2week' => 14, '4week' => 28, 'month' => 28, 'year' => 365][$repeat] ?? 731)) {
            throw new InvalidArgumentException('Der Zeitraum ist zu lang');
        }
        $until = $repeat !== '' && $text('until', 10) !== '' ? $this->CheckDate($text('until', 10)) : '';
        $title = $text('title', 120);
        $clock = static fn (int $m): string => sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
        $entry = [
            'cat'      => $cat,
            'title'    => $title !== '' ? $title : ['event' => 'Termin', 'vacation' => 'Urlaub', 'waste' => 'Müllabfuhr', 'holiday_own' => 'Freier Tag'][$cat],
            'from'     => $from,
            'to'       => $to,
            'time'     => $timed ? $clock($time) : '',
            'timeEnd'  => $timed ? $clock($timeEnd) : '',
            'repeat'   => $repeat,
            'until'    => $until,
            'home'     => $cat === 'vacation' && !empty($in['home']),
            'location' => $cat === 'event' ? $text('location', 120) : '',
            'google'   => $this->ReadPropertyBoolean('GoogleEnabled') && (bool) ($in['google'] ?? true)
        ];
        $id = $text('id', 20);
        $this->EditEntries(function (array $list) use (&$id, $entry): array
        {
            if ($id === '') {
                $id = 'e' . bin2hex(random_bytes(6));
            } elseif (!isset($list[$id])) {
                throw new InvalidArgumentException('Der Eintrag wurde inzwischen gelöscht');
            }
            $old = $list[$id] ?? [];
            if (!empty($old['g'])) {
                if ($entry['google']) {
                    $entry += ['g' => true, 'gcal' => $old['gcal'] ?? ''];
                } else {
                    $this->Tombstone($id, false, $old['gcal'] ?? '');
                }
            }
            $list[$id] = $entry;
            return $list;
        });
        $this->ScheduleGoogle();
        // Wer gerade etwas einträgt, braucht dafür keine sofortige Erinnerung
        $this->SkipDueReminders($id);
        $this->Update();
        return $id;
    }

    private function EditEntries(callable $change): void
    {
        $lock = 'PKAL_Entries_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 3000)) {
            throw new Exception('Die Einträge sind gerade gesperrt, bitte erneut versuchen');
        }
        try {
            $this->WriteAttributeString('Entries', json_encode((object) $change($this->Entries()), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    /** Übernimmt die bis Version 1.3 in der Kachel eingetragenen Urlaube. */
    private function MigrateTileVacations(): void
    {
        $old = json_decode($this->ReadAttributeString('TileVacations'), true) ?: [];
        if (!$old) {
            return;
        }
        $this->EditEntries(static function (array $list) use ($old): array
        {
            foreach ($old as $v) {
                // Der Buchstabe verhindert, dass PHP eine rein numerische Kennung in eine Zahl umwandelt
                $list['e' . $v['id']] = ['cat' => 'vacation', 'title' => $v['name'], 'from' => $v['from'], 'to' => $v['to'], 'time' => '', 'timeEnd' => '', 'repeat' => '', 'until' => '', 'home' => false, 'location' => '', 'google' => false];
            }
            return $list;
        });
        $this->WriteAttributeString('TileVacations', '[]');
    }

    // --- Google schreiben ----------------------------------------------------------------------

    private function GoogleClient(): Google
    {
        $calendar = trim($this->ReadPropertyString('GoogleCalendar'));
        $key = (string) base64_decode($this->ReadPropertyString('GoogleKey'));
        $id = sha1($key);
        $cached = json_decode($this->GetBuffer('GoogleToken'), true) ?: [];
        $token = ($cached['id'] ?? '') === $id && ($cached['until'] ?? 0) > time() ? $cached['token'] : '';
        return new Google($key, $calendar, date_default_timezone_get(), fn (string $method, string $url, array $headers, ?string $body): array => $this->Request($method, $url, $headers, $body), $token);
    }

    private function ScheduleGoogle(): void
    {
        if ($this->ReadPropertyBoolean('GoogleEnabled')) {
            // Im Hintergrund, damit die Kachel sofort reagiert
            $this->RegisterOnceTimer('GooglePush', 'PKAL_PushGoogle(' . $this->InstanceID . ');');
        }
    }

    /** Merkt einen gelöschten Eintrag vor. Der Vermerk bleibt, bis auch das iCal-Abo aktuell ist. */
    private function Tombstone(string $id, bool $done, string $calendar): void
    {
        $list = json_decode($this->ReadAttributeString('GoogleDeleted'), true) ?: [];
        $list = array_filter($list, static fn (array $x): bool => !$x['done'] || $x['ts'] > time() - 14 * 86400);
        $list[$id] = ['ts' => time(), 'done' => $done, 'cal' => $calendar];
        $this->WriteAttributeString('GoogleDeleted', json_encode((object) $list));
    }

    private function RunGoogle(bool $pull): void
    {
        if (!$this->ReadPropertyBoolean('GoogleEnabled')) {
            $this->WriteAttributeString('GoogleError', '');
            return;
        }
        $lock = 'PKAL_Google_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 30000)) {
            return;
        }
        $error = '';
        try {
            if ($this->ReadAttributeString('GoogleMarker') === '') {
                $this->WriteAttributeString('GoogleMarker', bin2hex(random_bytes(8)));
            }
            $google = $this->GoogleClient();
            $this->GoogleSend($google);
            if ($pull) {
                $this->GoogleReceive($google);
            }
            $this->SetBuffer('GoogleToken', json_encode(['id' => sha1((string) base64_decode($this->ReadPropertyString('GoogleKey'))), 'token' => $google->token(), 'until' => time() + 2700]));
        } catch (Throwable $e) {
            $error = $e->getMessage();
            $this->LogMessage('Google: ' . $error, KL_WARNING);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
        $this->WriteAttributeString('GoogleError', $error);
    }

    private static function EntryHash(array $entry): string
    {
        return sha1(json_encode(array_diff_key($entry, ['g' => 1, 'gcal' => 1, 'gup' => 1, 'ghash' => 1, 'inst' => 1])));
    }

    private function GoogleSend(Google $google): void
    {
        $calendar = trim($this->ReadPropertyString('GoogleCalendar'));
        $marker = $this->ReadAttributeString('GoogleMarker');
        foreach (json_decode($this->ReadAttributeString('GoogleDeleted'), true) ?: [] as $id => $x) {
            if (!$x['done'] && $x['cal'] === $calendar) {
                $google->delete($id);
                $this->Tombstone($id, true, $calendar);
            }
        }
        $failed = [];
        foreach ($this->Entries() as $id => $entry) {
            $hash = self::EntryHash($entry);
            $same = ($entry['gcal'] ?? '') === $calendar;
            if (empty($entry['google']) || (!empty($entry['g']) && $same && ($entry['ghash'] ?? '') === $hash)) {
                continue;
            }
            try {
                $answer = $google->save($id, $entry, $marker, !empty($entry['g']) && $same);
            } catch (RuntimeException $e) {
                // Ein einzelner abgelehnter Eintrag soll die übrigen nicht aufhalten
                $failed[] = $e;
                if (count($failed) >= 3) {
                    break;
                }
                continue;
            }
            $missing = false;
            $this->EditEntries(static function (array $list) use ($id, $hash, $answer, $calendar, &$missing): array
            {
                if (!isset($list[$id])) {
                    $missing = true;
                    return $list;
                }
                // Wurde währenddessen weiter geändert, passt der Prüfwert nicht und der nächste Lauf überträgt erneut
                unset($list[$id]['inst']);
                $list[$id] = array_merge($list[$id], ['g' => true, 'gcal' => $calendar, 'gup' => (string) ($answer['updated'] ?? ''), 'ghash' => $hash]);
                return $list;
            });
            if ($missing) {
                $google->delete($id);
                $this->Tombstone($id, true, $calendar);
            }
        }
        if ($failed) {
            throw $failed[0];
        }
    }

    /** Übernimmt Änderungen und Löschungen, die in Google an unseren Einträgen gemacht wurden. */
    private function GoogleReceive(Google $google): void
    {
        $calendar = trim($this->ReadPropertyString('GoogleCalendar'));
        $sent = array_filter($this->Entries(), static fn (array $e): bool => !empty($e['google']) && !empty($e['g']) && ($e['gcal'] ?? '') === $calendar && ($e['ghash'] ?? '') === self::EntryHash($e));
        if (!$sent) {
            return;
        }
        $own = $google->own($this->ReadAttributeString('GoogleMarker'));
        $year = (int) date('Y');
        foreach ($sent as $id => $entry) {
            // Fehlt ein Termin in der Liste, entscheidet erst die Einzelabfrage über das Löschen
            $event = $own[$id] ?? $google->get($id);
            $new = null;
            if ($event !== null) {
                $new = $entry;
                if (($event['updated'] ?? '') !== ($entry['gup'] ?? '')) {
                    $new = array_merge($new, Google::fromEvent($event), ['gup' => (string) ($event['updated'] ?? '')]);
                    if (empty($event['recurrence'])) {
                        $new = array_merge($new, ['repeat' => '', 'until' => '']);
                    }
                }
                unset($new['inst']);
                if (!empty($event['recurrence'])) {
                    $new = $this->CompareInstances($new, $google->instances($id, mktime(0, 0, 0, 1, 1, $year - 1), mktime(0, 0, 0, 1, 1, $year + 3)), $year);
                }
                $new['ghash'] = self::EntryHash($new);
                if ($new === $entry) {
                    continue;
                }
            }
            $before = self::EntryHash($entry);
            $this->EditEntries(function (array $list) use ($id, $new, $before, $calendar): array
            {
                if (!isset($list[$id]) || self::EntryHash($list[$id]) !== $before) {
                    return $list; // inzwischen in der Kachel geändert
                }
                if ($new === null) {
                    unset($list[$id]);
                    $this->Tombstone($id, true, $calendar);
                } else {
                    $list[$id] = $new;
                }
                return $list;
            });
        }
    }

    /** Speichert die einzelnen Termine einer Serie nur, wenn sie von der einfachen Wiederholung abweichen. */
    private function CompareInstances(array $entry, array $instances, int $year): array
    {
        $list = array_map(static fn (array $i): array => [$i['from'], $i['to'], $i['time'], $i['timeEnd'], $i['title'], $i['location']], $instances);
        $span = Planner::daysBetween($entry['from'], $entry['to']);
        $from = ($year - 1) . '-01-01';
        $to = ($year + 2) . '-12-31';
        $expected = [];
        foreach (Planner::occurrences($entry['from'], $entry['to'], $entry['repeat'], $entry['until'], $from, $to) as $d) {
            $expected[] = [$d, Holidays::addDays($d, $span), $entry['time'], $entry['timeEnd'], $entry['title'], $entry['location']];
        }
        // Am Rand des Zeitraums zählen Google und Modul angeschnittene Termine unterschiedlich
        $inner = static fn (array $x): bool => $x[0] > $from && $x[1] < $to;
        if (array_values(array_filter($list, $inner)) !== array_values(array_filter($expected, $inner))) {
            $entry['inst'] = $list;
        }
        return $entry;
    }

    // --- Erinnerungen --------------------------------------------------------------------------

    private static function CategoryMatches(string $wanted, string $cat): bool
    {
        return match ($wanted) {
            'any'     => !in_array($cat, ['season', 'special'], true),
            'holiday' => str_starts_with($cat, 'holiday_'),
            'school'  => $cat === 'school' || $cat === 'school_th',
            default   => $wanted === $cat
        };
    }

    private static function TextMatches(string $wanted, string $title): bool
    {
        return trim($wanted) === '' || mb_stripos($title, trim($wanted)) !== false;
    }

    /** @return array[] gültige, aktive Erinnerungsregeln */
    private function ReminderRules(): array
    {
        $r = [];
        foreach ($this->Rows('Reminders') as $row) {
            $time = Planner::minutes((string) ($row['Time'] ?? ''));
            $unit = (string) ($row['Unit'] ?? '');
            $amount = (int) ($row['Amount'] ?? 0);
            if (($row['Active'] ?? true) && $time !== null && $time < 1440 && in_array($unit, ['minutes', 'hours', 'days'], true) && $amount >= 0) {
                $r[] = ['cat' => (string) ($row['Category'] ?? 'any'), 'text' => (string) ($row['Text'] ?? ''), 'amount' => min($amount, $unit === 'days' ? 365 : 8760), 'unit' => $unit, 'time' => $time];
            }
        }
        return $r;
    }

    /** Alle Erinnerungen, deren Eintrag noch bevorsteht. Schlüssel => at, expires, entry */
    private function PendingReminders(int $now): array
    {
        $rules = $this->ReadPropertyBoolean('ReminderEnabled') ? $this->ReminderRules() : [];
        if (!$rules) {
            return [];
        }
        $lead = 1;
        foreach ($rules as $rule) {
            $lead = max($lead, (int) ceil($rule['amount'] / ['minutes' => 1440, 'hours' => 24, 'days' => 1][$rule['unit']]));
        }
        $from = Planner::minutes($this->ReadPropertyString('ReminderFrom')) ?? 0;
        $to = Planner::minutes($this->ReadPropertyString('ReminderTo')) ?? 1440;
        $today = date('Y-m-d', $now);
        $r = [];
        foreach ($this->Collect($today, Holidays::addDays($today, $lead + 2), true) as $e) {
            $title = $e['match'] ?? $e['title'];
            $start = isset($e['time']) ? Planner::minutes($e['time']) : null;
            $expires = $start === null ? Planner::at($e['start'], 1439) : Planner::at($e['start'], $start) + 600;
            if ($expires <= $now) {
                continue;
            }
            foreach ($rules as $rule) {
                if (!self::CategoryMatches($rule['cat'], $e['cat']) || !self::TextMatches($rule['text'], $title)) {
                    continue;
                }
                $key = substr(sha1(implode('|', [$e['cat'], $title, $e['start'], $e['time'] ?? '', $rule['amount'], $rule['unit'], $rule['unit'] === 'days' ? $rule['time'] : ''])), 0, 16);
                $r['r' . $key] = ['at' => Planner::reminderAt($e['start'], $start, $rule['amount'], $rule['unit'], $rule['time'], $from, $to), 'expires' => $expires, 'entry' => $e];
            }
        }
        return $r;
    }

    /** Markiert fällige Erinnerungen als erledigt, für alle Einträge oder nur für eine Kennung. */
    private function SkipDueReminders(string $id): void
    {
        $now = $this->getTime();
        $sent = json_decode($this->ReadAttributeString('ReminderSent'), true) ?: [];
        foreach ($this->PendingReminders($now) as $key => $r) {
            if ($r['at'] <= $now && ($id === '' || ($r['entry']['id'] ?? '') === $id)) {
                $sent[$key] = $r['expires'];
            }
        }
        $this->WriteAttributeString('ReminderSent', json_encode((object) $sent));
    }

    /** Liefert den nächsten Zeitpunkt, an dem etwas zu tun ist. */
    private function ProcessReminders(int $now): int
    {
        $next = PHP_INT_MAX;
        $due = [];
        $sent = array_filter(json_decode($this->ReadAttributeString('ReminderSent'), true) ?: [], static fn (int $expires): bool => $expires > $now - 86400);
        foreach ($this->PendingReminders($now) as $key => $r) {
            if (isset($sent[$key])) {
                continue;
            }
            if ($r['at'] <= $now) {
                $due[] = $r['entry'];
                $sent[$key] = $r['expires'];
            } else {
                $next = min($next, $r['at']);
            }
        }
        $this->WriteAttributeString('ReminderSent', json_encode((object) $sent));
        if ($due) {
            // Vor dem Senden gespeichert, damit nach einem Fehler nichts doppelt ankommt
            usort($due, static fn (array $a, array $b): int => [$a['start'], $a['time'] ?? ''] <=> [$b['start'], $b['time'] ?? '']);
            $lines = array_values(array_unique(array_map(fn (array $e): string => $this->ReminderText($e, $now), $due)));
            $text = implode("\n", $lines);
            $this->SetValueIfExists('LastReminder', $text);
            $error = $this->Targets() ? $this->Notify(count($lines) === 1 ? 'Kalender' : count($lines) . ' Erinnerungen', $text) : '';
            if ($error !== $this->ReadAttributeString('ReminderError')) {
                $this->WriteAttributeString('ReminderError', $error);
            }
        }
        return $next;
    }

    private function ReminderText(array $e, int $now): string
    {
        $days = Planner::daysBetween(date('Y-m-d', $now), $e['start']);
        $when = match (true) {
            $days <= 0  => 'Heute',
            $days === 1 => 'Morgen',
            default     => "In $days Tagen (" . $this->German($e['start']) . ')'
        };
        if (isset($e['time'])) {
            $when .= ' ' . $e['time'];
        }
        return $when . ': ' . $e['title'] . (isset($e['location']) ? ', ' . $e['location'] : '');
    }

    private function Targets(): array
    {
        $r = [];
        foreach ($this->Rows('ReminderTargets') as $row) {
            $id = (int) ($row['Instance'] ?? 0);
            if ($id > 0 && ($row['Active'] ?? true)) {
                $r[$id] = (string) ($row['Sound'] ?? '');
            }
        }
        return $r;
    }

    /** Sendet an alle Ziele. Liefert eine Fehlermeldung oder einen leeren Text. */
    private function Notify(string $title, string $text): string
    {
        // Grenzen von Symcon: 32 Zeichen im Titel, 256 im Text
        $title = mb_substr($title, 0, 32);
        $text = mb_strlen($text) > 256 ? mb_substr($text, 0, 255) . '…' : $text;
        $failed = [];
        foreach ($this->Targets() as $id => $sound) {
            $ok = false;
            $module = IPS_InstanceExists($id) ? IPS_GetInstance($id)['ModuleInfo']['ModuleID'] : '';
            // Erst mit Sprung zum Kalender, sonst ohne, falls er in dieser Visualisierung nicht eingebunden ist
            foreach ([$this->InstanceID, 0] as $target) {
                try {
                    if ($module === self::MODULE_TILE) {
                        $ok = @VISU_PostNotificationEx($id, $title, $text, 'calendar', $sound, $target) !== false;
                    } elseif ($module === self::MODULE_WEBFRONT) {
                        $ok = @WFC_PushNotification($id, $title, $text, $sound, $target) !== false;
                    }
                } catch (Throwable $e) {
                    $this->SendDebug('Erinnerung', $e->getMessage(), 0);
                }
                if ($ok) {
                    break;
                }
            }
            if (!$ok) {
                $failed[] = $id;
            }
        }
        if (!$failed) {
            return '';
        }
        $error = 'Erinnerung konnte nicht gesendet werden an: ' . implode(', ', $failed) . '. Bitte Subskription und angemeldete Geräte prüfen.';
        $this->LogMessage($error, KL_WARNING);
        return $error;
    }

    // --- Termine schalten Geräte ---------------------------------------------------------------

    /** Wandelt den eingegebenen Text passend zum Variablentyp um, null bei ungültiger Eingabe. */
    private static function ParseValue(string $text, int $type): bool|int|float|string|null
    {
        $t = mb_strtolower(trim($text));
        $number = str_replace(',', '.', $t);
        return match ($type) {
            0 => in_array($t, ['true', '1', 'an', 'ein', 'ja'], true) ? true : (in_array($t, ['false', '0', 'aus', 'nein'], true) ? false : null),
            1 => preg_match('/^-?\d+$/', $number) ? (int) $number : null,
            2 => is_numeric($number) ? (float) $number : null,
            default => $text
        };
    }

    /** @return array{0:array[],1:bool} gültige Regeln und ob ungültige dabei sind */
    private function SwitchRules(): array
    {
        $rules = [];
        $invalid = false;
        foreach ($this->Rows('Rules') as $row) {
            if (!($row['Active'] ?? true)) {
                continue;
            }
            $id = (int) ($row['Variable'] ?? 0);
            $rule = [
                'text' => trim((string) ($row['Text'] ?? '')), 'cat' => (string) ($row['Category'] ?? 'event'), 'source' => trim((string) ($row['Source'] ?? '')),
                'var'  => $id, 'lead' => max(0, (int) ($row['Lead'] ?? 0)),
                'from' => Planner::minutes((string) ($row['DayFrom'] ?? '00:00')), 'to' => Planner::minutes((string) ($row['DayTo'] ?? '24:00')),
                'on'   => null, 'off' => null
            ];
            $ok = $id > 0 && IPS_VariableExists($id) && $rule['from'] !== null && $rule['to'] !== null && $rule['from'] < $rule['to']
                && ($rule['text'] !== '' || $rule['cat'] !== 'any');
            if ($ok) {
                $type = IPS_GetVariable($id)['VariableType'];
                $rule['on'] = self::ParseValue((string) ($row['ValueOn'] ?? ''), $type);
                $off = (string) ($row['ValueOff'] ?? '');
                $rule['off'] = trim($off) === '' ? null : self::ParseValue($off, $type);
                $ok = $rule['on'] !== null && (trim($off) === '' || $rule['off'] !== null);
            }
            if ($ok) {
                $rules['s' . substr(sha1(json_encode($rule)), 0, 16)] = $rule;
            } else {
                $invalid = true;
            }
        }
        return [$rules, $invalid];
    }

    /** Schaltet nur beim Beginn und Ende. Liefert den nächsten Zeitpunkt einer Änderung. */
    private function ProcessRules(int $now): int
    {
        $state = json_decode($this->ReadAttributeString('RuleState'), true) ?: [];
        $rules = $this->ReadPropertyBoolean('RulesEnabled') ? $this->SwitchRules()[0] : [];
        if (!$rules && !$state) {
            return PHP_INT_MAX;
        }
        $next = PHP_INT_MAX;
        $active = [];
        $lead = $rules ? intdiv(max(array_column($rules, 'lead')), 1440) + 2 : 2;
        $today = date('Y-m-d', $now);
        $from = Holidays::addDays($today, -1);
        $to = Holidays::addDays($today, $lead);
        $events = $rules ? $this->Collect($from, $to, true) : [];
        foreach ($rules as $key => $rule) {
            foreach ($events as $e) {
                if (!self::CategoryMatches($rule['cat'], $e['cat']) || !self::TextMatches($rule['text'], $e['match'] ?? $e['title'])
                    || ($rule['source'] !== '*' && mb_strtolower($rule['source']) !== mb_strtolower($e['source'] ?? ''))) {
                    continue;
                }
                $spans = [];
                if (isset($e['time'])) {
                    $end = Planner::minutes($e['timeEnd']);
                    $spans[] = [Planner::at($e['start'], Planner::minutes($e['time'])), Planner::at($e['end'], $end === 0 && $e['time'] !== $e['timeEnd'] ? 1440 : $end)];
                } else {
                    for ($d = max($from, $e['start']); $d <= min($to, $e['end']); $d = Holidays::addDays($d, 1)) {
                        $spans[] = [Planner::at($d, $rule['from']), Planner::at($d, $rule['to'])];
                    }
                }
                foreach ($spans as [$a, $b]) {
                    $a -= $rule['lead'] * 60;
                    if ($a <= $now && $now < $b) {
                        $active[$key] ??= self::SourceName($e);
                    }
                    foreach ([$a, $b] as $t) {
                        if ($t > $now) {
                            $next = min($next, $t);
                        }
                    }
                }
            }
        }
        // Erst Beendetes zurückschalten, dann Neues einschalten
        foreach ($state as $key => $s) {
            if (isset($active[$key])) {
                continue;
            }
            $shared = array_filter(array_keys($active), static fn (string $k): bool => $rules[$k]['var'] === $s['var']);
            if ($s['off'] === null || $shared || !IPS_VariableExists($s['var']) || $this->SwitchVariable($s['var'], $s['off'], 'Schaltregel beendet, ' . ($s['src'] ?? 'Quelle unbekannt'))) {
                unset($state[$key]);
            } else {
                $next = min($next, $now + 300);
            }
        }
        foreach (array_keys($active) as $key) {
            if (isset($state[$key])) {
                continue;
            }
            if ($this->SwitchVariable($rules[$key]['var'], $rules[$key]['on'], 'Schaltregel, ' . $active[$key])) {
                $state[$key] = ['var' => $rules[$key]['var'], 'off' => $rules[$key]['off'], 'src' => $active[$key]];
            } else {
                $next = min($next, $now + 300);
            }
        }
        $this->WriteAttributeString('RuleState', json_encode((object) $state, JSON_PRESERVE_ZERO_FRACTION));
        return $next;
    }

    private function HasInvalidRules(): bool
    {
        if ($this->ReadPropertyBoolean('RulesEnabled') && $this->SwitchRules()[1]) {
            return true;
        }
        if (!$this->ReadPropertyBoolean('ReminderEnabled')) {
            return false;
        }
        $active = array_filter($this->Rows('Reminders'), static fn (array $row): bool => (bool) ($row['Active'] ?? true));
        return count($active) !== count($this->ReminderRules())
            || Planner::minutes($this->ReadPropertyString('ReminderFrom')) === null
            || Planner::minutes($this->ReadPropertyString('ReminderTo')) === null;
    }

    // --- Anwesenheit ---------------------------------------------------------------------------

    /** Woher der Urlaub stammt, der heute die Anwesenheit schalten darf, sonst ein leerer Text */
    private function PresenceSource(string $today): string
    {
        foreach ($this->Collect($today, $today, true) as $e) {
            if ($e['cat'] === 'vacation' && empty($e['home']) && (!isset($e['source']) || isset($e['presence']))) {
                return self::SourceName($e);
            }
        }
        return '';
    }

    /** Herkunft eines Eintrags für das Protokoll, bewusst ohne Termintitel */
    private static function SourceName(array $e): string
    {
        if (isset($e['source'])) {
            return 'Kalender "' . $e['source'] . '"';
        }
        return isset($e['id']) ? 'eigener Eintrag (Kachel oder Skript)' : 'Einstellungen des Moduls';
    }

    /** Schaltet nur beim Wechsel, damit manuelle Änderungen während des Urlaubs bestehen bleiben. */
    private function ApplyPresence(string $source): bool
    {
        $vacation = $source !== '';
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
            if ($this->SwitchVariable($id, $value, 'Anwesenheit bei Urlaubsbeginn, ' . $source)) {
                $this->WriteAttributeString('PresenceState', $active);
                $this->WriteAttributeString('PresenceSource', $source);
            }
        } elseif (!$vacation && $state !== '') {
            if ($state !== $active || !$this->ReadPropertyBoolean('PresenceReset') || $this->SwitchVariable($id, !$value, 'Anwesenheit bei Urlaubsende, ' . ($this->ReadAttributeString('PresenceSource') ?: 'Quelle unbekannt'))) {
                $this->WriteAttributeString('PresenceState', '');
            }
        }
        return true;
    }

    /** $reason nennt Anlass und Kalender für das Protokoll, nie den Titel eines Termins. */
    private function SwitchVariable(int $id, bool|int|float|string $value, string $reason): bool
    {
        try {
            $ok = HasAction($id) ? RequestAction($id, $value) : SetValue($id, $value);
            if ($ok === false) {
                throw new RuntimeException('Schalten wurde abgelehnt');
            }
            $this->LogMessage($reason . ': Variable ' . $id . ' auf ' . var_export($value, true) . ' geschaltet', KL_MESSAGE);
            return true;
        } catch (Throwable $e) {
            // Beim nächsten Durchlauf wird es erneut versucht
            $this->LogMessage($reason . ': Variable ' . $id . ' konnte nicht geschaltet werden: ' . $e->getMessage(), KL_WARNING);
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
                    $r[] = ['name' => (string) ($row['Name'] ?? 'Urlaub'), 'from' => $from, 'to' => $to, 'home' => !($row['Away'] ?? true)];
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
                    // Fehlt eine Freigabe, gilt sie als nicht erteilt
                    'presence' => (bool) ($row['Presence'] ?? false),
                    'insecure' => (bool) ($row['Insecure'] ?? false),
                    'busy'     => (bool) ($row['Busy'] ?? false),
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

    private static function IsPlainHttp(string $url): bool
    {
        return stripos(trim($url), 'http://') === 0;
    }

    private function Download(string $url, int $limit, bool $insecure = false): string
    {
        $url = preg_replace('#^webcals?://#i', 'https://', $url);
        if (!preg_match('#^https?://#i', $url)) {
            throw new RuntimeException('Die Adresse muss mit https:// beginnen');
        }
        if (!$insecure && self::IsPlainHttp($url)) {
            throw new RuntimeException('Nicht abgerufen, weil die Adresse unverschlüsselt ist. Bitte https:// verwenden oder "Unverschlüsselt erlauben" setzen');
        }
        [$code, $body] = $this->Request('GET', $url, [], null, $limit, $insecure);
        if ($code !== 200) {
            throw new RuntimeException('Server antwortet mit HTTP ' . $code . ($code === 404 ? ' (Adresse prüfen)' : ''));
        }
        return $body;
    }

    /** @return array{0:int,1:string} Status und Inhalt */
    private function Request(string $method, string $url, array $headers, ?string $data, int $limit = self::MAX_DOWNLOAD, bool $insecure = false): array
    {
        $body = '';
        $tooBig = false;
        $ch = curl_init($url);
        $options = [
            CURLOPT_CUSTOMREQUEST   => $method,
            CURLOPT_HTTPHEADER      => $headers,
            CURLOPT_FOLLOWLOCATION  => $method === 'GET' && !$headers, // Zugangsdaten nie an andere Server weiterreichen
            CURLOPT_MAXREDIRS       => 5,
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            // Ohne ausdrückliche Freigabe nie auf unverschlüsselte Adressen umleiten lassen
            CURLOPT_REDIR_PROTOCOLS => $insecure ? CURLPROTO_HTTP | CURLPROTO_HTTPS : CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT  => 10,
            CURLOPT_TIMEOUT         => 30,
            CURLOPT_ENCODING        => '',
            CURLOPT_USERAGENT       => 'Symcon KalenderPlus',
            CURLOPT_WRITEFUNCTION   => static function ($ch, string $chunk) use (&$body, &$tooBig, $limit): int
            {
                if (strlen($body) + strlen($chunk) > $limit) {
                    $tooBig = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            }
        ];
        if ($data !== null) {
            $options[CURLOPT_POSTFIELDS] = $data;
        }
        curl_setopt_array($ch, $options);
        $ok = curl_exec($ch);
        if ($tooBig) {
            throw new RuntimeException('Der Kalender ist größer als ' . intdiv($limit, 1048576) . ' MB');
        }
        if (curl_errno($ch) === CURLE_UNSUPPORTED_PROTOCOL) {
            throw new RuntimeException('Nicht abgerufen, weil der Server auf eine unverschlüsselte Adresse umleitet');
        }
        if ($ok === false) {
            // curl_strerror statt curl_error, damit die geheime Adresse nie im Log landet
            throw new RuntimeException('Verbindung fehlgeschlagen: ' . curl_strerror(curl_errno($ch)));
        }
        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body];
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
            $line = $row($source['name'], $cache['cals'][$key] ?? []);
            if (!$source['file'] && $source['insecure'] && self::IsPlainHttp($source['data']) && $line['rowColor'] === '') {
                $line['State'] .= ', aber unverschlüsselt. Bitte auf https:// umstellen';
                $line['rowColor'] = '#FFE9A8';
            }
            $r[] = $line;
        }
        if ($this->ReadPropertyBoolean('GoogleEnabled')) {
            $written = array_filter($this->Entries(), static fn (array $e): bool => !empty($e['g']));
            $error = $this->ReadAttributeString('GoogleError');
            $r[] = ['Name' => 'Schreiben nach Google', 'Count' => count($written), 'Time' => '-', 'State' => $error === '' ? 'OK' : $error, 'rowColor' => $error === '' ? '' : '#FFC0C0'];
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
        $budget = $this->ReadPropertyFloat('VacationDays') > 0;
        $list = [
            ['Workday', 'Arbeitstag heute', 0, $bool('briefcase'), true],
            ['WorkdayTomorrow', 'Arbeitstag morgen', 0, $bool('briefcase'), true],
            ['Vacation', 'Urlaub heute', 0, $bool('umbrella-beach'), true],
            ['VacationName', 'Urlaub Bezeichnung', 3, $value('umbrella-beach'), true],
            ['Away', 'Verreist heute', 0, $bool('plane'), true],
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
            ['NextBirthdayDays', 'Tage bis Geburtstag', 1, $value('cake-candles', ' Tage'), true],
            ['WasteToday', 'Müllabfuhr heute', 3, $value('trash-can'), true],
            ['WasteTomorrow', 'Müllabfuhr morgen', 3, $value('trash-can'), true],
            ['NextWaste', 'Nächste Müllabfuhr', 3, $value('trash-can'), true],
            ['NextWasteDays', 'Tage bis Müllabfuhr', 1, $value('trash-can', ' Tage'), true],
            ['VacationLeft', 'Resturlaub', 2, $value('umbrella-beach', ' Tage') + ['DIGITS' => 1], $budget],
            ['VacationTaken', 'Urlaub genommen', 2, $value('umbrella-beach', ' Tage') + ['DIGITS' => 1], $budget],
            ['VacationPlanned', 'Urlaub geplant', 2, $value('umbrella-beach', ' Tage') + ['DIGITS' => 1], $budget],
            ['LastReminder', 'Letzte Erinnerung', 3, $value('bell'), $this->ReadPropertyBoolean('ReminderEnabled')]
        ];
        foreach ($list as $i => [$ident, $name, $type, $presentation, $keep]) {
            $this->MaintainVariable($ident, $name, $type, $presentation, ($i + 1) * 10, $keep);
        }
    }
}
