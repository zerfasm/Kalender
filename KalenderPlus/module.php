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

    private const STATUS_RULE = 204;
    private const STATUS_REMINDER = 205;

    private const MODULE_TILE = '{B5B875BB-9B76-45FD-4E67-2607E45B3AC4}';
    private const MODULE_WEBFRONT = '{3565B1F2-8F7B-4311-A4B6-1BF1D868F39E}';

    private const DEFAULT_REMINDERS = [
        ['Active' => true, 'Category' => 'birthday', 'Text' => '', 'Amount' => 3, 'Unit' => 'days', 'Time' => '09:00'],
        ['Active' => true, 'Category' => 'event', 'Text' => '', 'Amount' => 30, 'Unit' => 'minutes', 'Time' => '09:00'],
        ['Active' => true, 'Category' => 'waste', 'Text' => '', 'Amount' => 1, 'Unit' => 'days', 'Time' => '18:00']
    ];

    /** Farben nach Titel, gelten nur auf eigenen Seiten */
    private const DEFAULT_PAGE_COLORS = [
        ['Text' => 'Papier, Blaue Tonne', 'Color' => 0x2E9E4F],
        ['Text' => 'Bioabfall, Biomüll, Biotonne', 'Color' => 0x8B5A2B],
        ['Text' => 'Restabfall, Restmüll', 'Color' => 0x111111],
        ['Text' => 'Gelber Sack, Gelbe Säcke, Gelbe Tonne', 'Color' => 0xFACC15],
        ['Text' => 'Grünabfall, Grünschnitt, Gartenabfall', 'Color' => 0xA3D65C],
        ['Text' => 'Sonderabfall, Sondermüll, Schadstoff', 'Color' => 0xDC2626],
        ['Text' => 'Sperrmüll, Sperrabfall', 'Color' => 0x2563EB],
        ['Text' => 'Weihnachtsbaum, Weihnachtsbäume, Christbaum, Christbäume', 'Color' => 0x22C7D6],
        ['Text' => 'Geburtstag', 'Color' => 0xDB2777],
        ['Text' => 'Hochzeitstag', 'Color' => 0x7C3AED],
        ['Text' => 'Todestag', 'Color' => 0x64748B]
    ];

    private const MAX_DOWNLOAD = 8 * 1024 * 1024;

    /** Stand der Konfiguration, siehe Migrate() */
    private const CONFIG_VERSION = 8;
    private const CARDS = ['holiday' => 'CardHoliday', 'bridge' => 'CardBridge', 'vacation' => 'CardVacation', 'birthday' => 'CardBirthday', 'waste' => 'CardWaste', 'side' => 'CardSide'];
    /** Farben der eingebauten Bereiche mit ihren Vorgaben, wie sie auch in module.html stehen */
    private const COLORS = [
        'ColorHolidayDE' => ['holiday_de', 0xDC2626],
        'ColorHolidayTH' => ['holiday_th', 0x7C3AED],
        'ColorFree' => ['holiday_own', 0xBE185D],
        'ColorVacation' => ['vacation', 0x059669],
        'ColorSchoolDE' => ['school', 0xD97706],
        'ColorSchoolTH' => ['school_th', 0xB45309],
        'ColorEvent' => ['event', 0x3B82F6],
        'ColorWaste' => ['waste', 0x92400E],
        'ColorBirthday' => ['birthday', 0xDB2777],
        'ColorMemorial' => ['memorial', 0x64748B],
        'ColorSeason' => ['season', 0x65A30D],
        'ColorSpecial' => ['special', 0x0891B2]
    ];
    private const LISTS = ['Vacations', 'VacationAdjust', 'Birthdays', 'Memorials', 'Calendars', 'Files', 'ReminderTargets', 'Reminders', 'Rules', 'Pages', 'PageColors'];
    private const BACKUP = 'kalender-plus-sicherung';

    /** Einträge aus dem Modul, die sich für eigene Seiten wählen lassen, dazu kommt jeder verknüpfte Kalender */
    private const PAGE_KINDS = ['event' => 'Eigene Termine', 'vacation' => 'Eigener Urlaub', 'birthday' => 'Geburtstage', 'memorial' => 'Todestage', 'waste' => 'Eigene Müllabfuhr',
        'holiday' => 'Feiertage', 'school' => 'Schulferien', 'special' => 'Jahreszeiten und besondere Tage'];
    private const KEY_FOLDER = 'kalender-plus';

    private ?array $cache = null;
    private ?array $googleKey = null;

    public function Create(): void
    {
        parent::Create();

        foreach (['EnableDE' => true, 'SchoolDE' => true, 'EnableTH' => true, 'SchoolTH' => false, 'ShowSpecial' => true,
            'Work1' => true, 'Work2' => true, 'Work3' => true, 'Work4' => true, 'Work5' => true, 'Work6' => false, 'Work7' => false,
            'FreeDE' => true, 'FreeTH' => false, 'FreeXmas' => false, 'TileEdit' => false,
            'ReminderEnabled' => false, 'RulesEnabled' => false] as $name => $default) {
            $this->RegisterPropertyBoolean($name, $default);
        }
        foreach (['SeasonMode' => 0, 'SyncInterval' => 60] as $name => $default) {
            $this->RegisterPropertyInteger($name, $default);
        }
        foreach (self::COLORS as $name => [, $default]) {
            $this->RegisterPropertyInteger($name, $default);
        }
        $this->RegisterPropertyFloat('VacationDays', 30);
        $this->RegisterPropertyString('ReminderFrom', '07:00');
        $this->RegisterPropertyString('ReminderTo', '22:00');
        $this->RegisterPropertyString('Reminders', json_encode(self::DEFAULT_REMINDERS));
        $this->RegisterPropertyString('PageColors', json_encode(self::DEFAULT_PAGE_COLORS));
        $this->RegisterPropertyString('GoogleKey', '');
        $this->RegisterPropertyString('GoogleKeyPath', '');
        $this->RegisterPropertyString('State', 'RP');
        $this->RegisterPropertyString('DefaultView', 'month');
        $this->RegisterPropertyBoolean('ShowNext', true);
        $this->RegisterPropertyBoolean('TitleYear', true);
        foreach (self::CARDS as $name) {
            $this->RegisterPropertyBoolean($name, true);
        }
        $this->RegisterPropertyString('MarkStyle', 'bar');
        $this->RegisterPropertyInteger('EntryHeight', 22);
        $this->RegisterPropertyString('SideTitle', 'Ausgewählte Termine');
        foreach (array_diff(self::LISTS, ['Reminders', 'PageColors']) as $name) {
            $this->RegisterPropertyString($name, '[]');
        }

        $this->RegisterAttributeString('Cache', '');
        $this->RegisterAttributeString('TileVacations', '[]');
        $this->RegisterAttributeInteger('ConfigVersion', 0);
        $this->RegisterAttributeString('Entries', '[]');
        $this->RegisterAttributeString('ReminderSent', '{}');
        $this->RegisterAttributeString('ReminderConfig', '');
        $this->RegisterAttributeString('ReminderError', '');
        $this->RegisterAttributeString('RuleState', '{}');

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
        if (($data->attributes->ConfigVersion ?? 0) < 5) {
            $data->configuration->TileEdit ??= true;
        }
        $page = [];
        foreach (['Calendars', 'Files', 'Vacations'] as $property) {
            $rows = json_decode((string) ($data->configuration->$property ?? ''), true);
            if (!is_array($rows)) {
                continue;
            }
            foreach ($rows as &$row) {
                if (!empty($row['Page'])) {
                    $page['k_' . self::CalendarId(self::SourceKey($property, trim((string) ($row['URL'] ?? $row['Data'] ?? ''))))] = true;
                }
                unset($row['Page']);
                if ($property === 'Vacations') {
                    // Bis Version 1.3 gab es keinen Haken, dieser Urlaub gilt weiter als verreist
                    $row += ['Away' => true, 'AwayFrom' => '', 'AwayTo' => ''];
                    continue;
                }
                $row += ['Busy' => false];
                // Verknüpfte Kalender unterscheiden seit 1.7 nicht mehr zwischen verreist und zu Hause
                unset($row['Presence']);
                if (($row['Category'] ?? '') === 'vacation_home') {
                    $row['Category'] = 'vacation';
                }
                if ($property === 'Calendars') {
                    $row += ['Insecure' => self::IsPlainHttp((string) ($row['URL'] ?? ''))];
                }
            }
            unset($row);
            $data->configuration->$property = json_encode($rows);
        }
        // Vor 1.8 gab es einen eigenen Schalter. Ein damals nicht benutzter Schlüssel soll nicht zurückbleiben, spätere nie anfassen
        if (($data->attributes->ConfigVersion ?? 0) < 7 && empty($data->configuration->GoogleEnabled)) {
            unset($data->configuration->GoogleKey);
        }
        unset($data->configuration->GoogleEnabled, $data->configuration->GoogleCalendar,
            $data->attributes->GoogleDeleted, $data->attributes->GoogleMarker, $data->attributes->GoogleError);
        // Bis 1.20 gab es eine einzige eigene Seite mit einem Haken je Kalender
        if ($page && !isset($data->configuration->Pages)) {
            $data->configuration->Pages = json_encode([['Title' => (string) ($data->configuration->PageTitle ?? 'Meine Seite'), 'Format' => 'list', 'Weeks' => true, 'Card' => true] + $page]);
        }
        unset($data->configuration->PageTitle);
        $data->attributes->ConfigVersion = self::CONFIG_VERSION;
        return json_encode($data, JSON_PRESERVE_ZERO_FRACTION);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();
        $this->googleKey = null;

        if ($this->ReadAttributeInteger('ConfigVersion') < self::CONFIG_VERSION) {
            $this->WriteAttributeInteger('ConfigVersion', self::CONFIG_VERSION);
        }

        $this->RegisterVariables();
        if ($this->WantsGoogle() && $this->ReadPropertyString('GoogleKeyPath') === '' && !is_dir(self::KeyFolder())) {
            @mkdir(self::KeyFolder());
        }

        foreach ($this->GetReferenceList() as $id) {
            $this->UnregisterReference($id);
        }
        $used = array_merge(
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
        $this->googleKey = null;
        foreach ($form['actions'] as &$action) {
            if (($action['name'] ?? '') === 'SyncStatus') {
                $action['values'] = $this->SourceStatus();
            }
        }
        unset($action);
        $google = $this->GoogleKey();
        $account = Google::account($google['key']);
        $plain = array_column(array_filter($this->Sources(), static fn (array $s): bool => !$s['file'] && self::IsPlainHttp($s['data'])), 'name');
        $names = $this->NameWarning();
        $double = $this->DoubleWarning();
        foreach ($form['elements'] as &$element) {
            foreach ($element['items'] ?? [] as $i => $item) {
                if (($item['name'] ?? '') === 'Pages') {
                    $element['items'][$i] = $this->PageForm($item);
                }
                if (($item['name'] ?? '') === 'GoogleAccount') {
                    $element['items'][$i]['caption'] = $account !== ''
                        ? $google['from'] . '. Gib jeden Kalender, den du ändern möchtest, in Google mit dem Recht "Termine ändern" frei für: ' . $account
                        : $google['error'];
                }
            }
            if (($element['name'] ?? '') === 'InsecureWarning' && $plain) {
                $element['visible'] = true;
                $element['caption'] .= ' Betroffen: ' . implode(', ', $plain);
            }
            if (($element['name'] ?? '') === 'KeyWarning' && $account === '' && $this->WantsGoogle()) {
                $element['visible'] = true;
                $element['caption'] .= ' ' . $google['error'];
            }
            if (($element['name'] ?? '') === 'DoubleWarning' && $double !== '') {
                $element['visible'] = true;
                $element['caption'] = $double;
            }
            if (($element['name'] ?? '') === 'NameWarning' && $names !== '') {
                $element['visible'] = true;
                $element['caption'] = $names;
            }
        }
        unset($element);
        return json_encode($form);
    }

    // --- Öffentliche Funktionen (PKAL_...) -----------------------------------------------------

    /** Berechnet alle Statusvariablen neu und führt fällige Erinnerungen und Schaltregeln aus. */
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
        $this->SetValue('Away', $this->IsAway($today));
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
        $bridge = $this->NextBridge($today);
        $this->SetValue('NextBridge', isset($bridge['date']) ? $this->German($bridge['date']) . ', ' . $bridge['need'] . ($bridge['need'] === 1 ? ' Urlaubstag' : ' Urlaubstage') . ' für ' . $bridge['total'] . ' freie Tage' : '');
        $this->SetValue('NextBridgeDays', $bridge['days'] ?? -1);

        $this->CheckSchedule();
        if ($this->HasInvalidDates()) {
            $this->SetStatus(self::STATUS_DATE);
        } elseif ($this->HasInvalidRules()) {
            $this->SetStatus(self::STATUS_RULE);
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
        $this->googleKey = null;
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
                    [$google, $entry['note']] = $this->GoogleEvents($key, $source, $from, $to, !empty($entry['api']));
                    $entry['api'] = $google !== null;
                    if ($google !== null) {
                        $entry['ev'] = $google;
                        $entry['ts'] = time();
                        $new['cals'][$key] = $entry;
                        continue;
                    }
                    $data = $source['file'] ? base64_decode($source['data'], true) : $this->Download($source['data'], self::MAX_DOWNLOAD, $source['insecure']);
                    if (!is_string($data) || !ICS::isCalendar($data)) {
                        throw new RuntimeException('Der Inhalt ist keine iCalendar-Datei');
                    }
                    $events = ICS::expand($data, $from, $to, $this->Zone());
                    ICS::checkDays($events, $from, $to);
                    $entry['ev'] = $events;
                    $entry['ts'] = time();
                } catch (Throwable $e) {
                    // Die letzten gültigen Termine bleiben erhalten, außer sie stammen aus einer Version ohne diese Grenze
                    $entry['err'] = $e->getMessage();
                    try {
                        ICS::checkDays($entry['ev'], $from, $to);
                    } catch (RuntimeException) {
                        $entry['ev'] = [];
                    }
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
            'away'          => $this->IsAway($date),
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

    /** Trägt Urlaub ein (Datum "YYYY-MM-DD") und liefert die Kennung. Er setzt "Verreist" nicht. */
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
            unset($list[$ID]);
            return $list;
        });
        if ($found) {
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

    /** Zeigt je Google-Kalender, ob Termine geändert werden können, und lädt die Kalender danach neu. */
    public function TestGoogle(): bool
    {
        $this->googleKey = null;
        $google = $this->GoogleKey();
        if ($google['key'] === '') {
            echo $google['error'];
            return false;
        }
        $all = true;
        $lines = [];
        foreach ($this->Sources() as $key => $source) {
            if ($source['gid'] !== '') {
                [$events, $note] = $this->GoogleEvents($key, $source, time(), time() + 86400, false);
                $lines[] = $source['name'] . ': ' . ($events !== null ? 'Termine sind änderbar.' : $note);
                $all = $all && $events !== null;
            }
        }
        if ($lines) {
            $lines[] = $this->Synchronize() ? 'Alle Kalender wurden neu geladen.' : 'Nicht alle Kalender konnten neu geladen werden, siehe Status der Quellen.';
        }
        echo $lines ? implode("\n", $lines) : 'Es ist noch kein Google-Kalender mit seiner iCal-Adresse eingetragen.';
        return $lines && $all;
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

    // --- Sicherung ------------------------------------------------------------------------------

    /**
     * Alle Einstellungen und die in der Kachel angelegten Einträge als JSON.
     * Ohne $WithSecrets fehlen Kalenderadressen und Google-Schlüssel, die Adressen sind durch eine Kennung ersetzt.
     */
    public function ExportSettings(bool $WithSecrets): string
    {
        $settings = json_decode(IPS_GetConfiguration($this->InstanceID), true);
        if (!$WithSecrets) {
            unset($settings['GoogleKey']);
            $rows = $this->Rows('Calendars');
            foreach ($rows as &$row) {
                $url = trim((string) ($row['URL'] ?? ''));
                $row['URL'] = '';
                $row['Id'] = $url === '' ? '' : self::CalendarId(self::SourceKey('Calendars', $url));
            }
            unset($row);
            $settings['Calendars'] = json_encode($rows);
        }
        return json_encode(['type' => self::BACKUP, 'config' => self::CONFIG_VERSION, 'created' => date('Y-m-d H:i'), 'secrets' => $WithSecrets,
            'settings' => $settings, 'entries' => (object) $this->Entries()], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** Stellt eine Sicherung wieder her. $Data ist der Inhalt der Datei, auch base64-kodiert aus dem Formular. Liefert eine Meldung für den Benutzer. */
    public function RestoreSettings(string $Data): string
    {
        try {
            [$settings, $entries, $notes] = $this->ReadBackup($Data);
        } catch (Throwable $e) {
            return 'Es wurde nichts geändert. ' . ($e instanceof RuntimeException || $e instanceof InvalidArgumentException ? $e->getMessage() : 'Die Datei ist beschädigt.');
        }
        // Erst wenn alles geprüft ist, wird etwas geschrieben
        $this->EditEntries(static fn (array $list): array => $entries);
        foreach ($settings as $name => $value) {
            IPS_SetProperty($this->InstanceID, $name, $value);
        }
        IPS_ApplyChanges($this->InstanceID);
        $this->LogMessage('Einstellungen aus einer Sicherung wiederhergestellt', KL_NOTIFY);
        $this->ReloadForm();
        return implode("\n", ['Die Einstellungen und ' . count($entries) . ' Einträge aus der Kachel sind wiederhergestellt.', ...$notes]);
    }

    /** @return array{0:array,1:array,2:array} geprüfte Einstellungen, Einträge und Hinweise */
    private function ReadBackup(string $data): array
    {
        if (strlen($data) > 4 * self::MAX_DOWNLOAD) {
            throw new RuntimeException('Die Datei ist zu groß.');
        }
        $data = trim($data);
        if ($data !== '' && $data[0] !== '{') {
            $data = (string) base64_decode($data, true);
        }
        $file = json_decode($data, true, 8);
        if (!is_array($file) || ($file['type'] ?? '') !== self::BACKUP || !is_array($file['settings'] ?? null) || !is_array($file['entries'] ?? null) || !is_int($file['config'] ?? null)) {
            throw new RuntimeException('Bitte eine Datei auswählen, die mit "Einstellungen sichern" erstellt wurde.');
        }
        if ($file['config'] > self::CONFIG_VERSION) {
            throw new RuntimeException('Die Sicherung stammt aus einer neueren Version des Moduls. Bitte zuerst das Modul aktualisieren.');
        }
        $new = $this->Migrate(json_encode(['configuration' => (object) $file['settings'], 'attributes' => ['ConfigVersion' => $file['config']]], JSON_PRESERVE_ZERO_FRACTION));
        $read = $new === '' ? $file['settings'] : json_decode($new, true)['configuration'];

        $now = json_decode(IPS_GetConfiguration($this->InstanceID), true);
        $settings = [];
        foreach ($now as $name => $old) {
            if (!array_key_exists($name, $read)) {
                continue;
            }
            // Symcon schreibt ganze Kommazahlen je nach Version mit oder ohne Nachkommastelle
            [$value, $old] = $name === 'VacationDays' && (is_int($read[$name]) || is_float($read[$name])) ? [(float) $read[$name], (float) $old] : [$read[$name], $old];
            if (gettype($value) !== gettype($old)) {
                throw new RuntimeException('Die Einstellung ' . $name . ' in der Datei ist ungültig.');
            }
            if (in_array($name, self::LISTS, true)) {
                $value = $this->CleanList($name, $value);
            }
            $settings[$name] = $value;
        }
        $entries = [];
        foreach (array_slice($file['entries'], 0, 5000, true) as $id => $entry) {
            if (!is_array($entry) || array_filter($entry, 'is_array') || !preg_match('/^e[0-9a-zA-Z]{1,40}$/D', (string) $id)) {
                throw new RuntimeException('Ein Eintrag in der Datei ist ungültig.');
            }
            $entries[$id] = $this->CleanEntry($entry);
        }

        $notes = [];
        if (isset($settings['Calendars'])) {
            [$settings['Calendars'], $missing] = $this->FillAddresses($settings['Calendars']);
            if ($missing) {
                $notes[] = 'Bei diesen Kalendern fehlt noch die Adresse: ' . implode(', ', $missing) . '.';
            }
        }
        // Nummern von Variablen können auf einem anderen System etwas ganz anderes schalten
        if (($settings['RulesEnabled'] ?? false) && json_decode($settings['Rules'] ?? '[]', true) != $this->Rows('Rules')) {
            $settings['RulesEnabled'] = false;
            $notes[] = 'Die Regeln unter "Termine schalten Geräte" sind zur Sicherheit ausgeschaltet. Bitte die Variablen prüfen und "Regeln ausführen" wieder anhaken.';
        }
        return [$settings, $entries, $notes];
    }

    /** Listen dürfen nur Zeilen mit einfachen Werten enthalten. */
    private function CleanList(string $name, string $json): string
    {
        $rows = json_decode($json, true, 4);
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > 2000) {
            throw new RuntimeException('Die Liste ' . $name . ' in der Datei ist ungültig.');
        }
        foreach ($rows as $row) {
            if (!is_array($row) || array_filter($row, 'is_array')) {
                throw new RuntimeException('Die Liste ' . $name . ' in der Datei ist ungültig.');
            }
        }
        return json_encode($rows, JSON_PRESERVE_ZERO_FRACTION);
    }

    /** Setzt bei einer Sicherung ohne Adressen die hier noch eingetragenen wieder ein. @return array{0:string,1:array} */
    private function FillAddresses(string $json): array
    {
        $known = [];
        foreach ($this->Rows('Calendars') as $row) {
            $url = trim((string) ($row['URL'] ?? ''));
            if ($url !== '') {
                $known[self::CalendarId(self::SourceKey('Calendars', $url))] = $url;
            }
        }
        $missing = [];
        $rows = json_decode($json, true);
        foreach ($rows as &$row) {
            if (trim((string) ($row['URL'] ?? '')) === '') {
                $row['URL'] = $known[(string) ($row['Id'] ?? '')] ?? '';
                if ($row['URL'] === '') {
                    $missing[] = trim((string) ($row['Name'] ?? '')) ?: 'Ohne Namen';
                }
            }
            unset($row['Id']);
        }
        unset($row);
        return [json_encode($rows), $missing];
    }

    /** Selbst gewählte Farben der eingebauten Bereiche, nur was von der Vorgabe abweicht. Transparent steht für die Vorgabe. */
    private function Colors(): object
    {
        $r = [];
        foreach (self::COLORS as $name => [$cat, $default]) {
            $color = $this->ReadPropertyInteger($name);
            if ($color >= 0 && $color <= 0xFFFFFF && $color !== $default) {
                $r[$cat] = sprintf('#%06X', $color);
            }
        }
        return (object) $r;
    }

    // --- Kachel --------------------------------------------------------------------------------

    public function GetVisualizationTile(): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        $view = $this->ReadPropertyString('DefaultView');
        $messages = [['type' => 'init', 'view' => $view, 'id' => $this->InstanceID, 'colors' => $this->Colors()]];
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
                } elseif (preg_match('/^S(\d{1,2})(?:-((?:19|20|21)\d\d))?$/', (string) $Value, $m) && isset($this->Pages()[(int) $m[1]])) {
                    $this->UpdateVisualizationValue(json_encode($this->PagePayload((int) $m[1], (int) ($m[2] ?? 0)), JSON_UNESCAPED_UNICODE));
                }
                break;
            case 'NewGoogle':
            case 'SaveGoogle':
            case 'DeleteGoogle':
                $in = json_decode((string) $Value, true);
                $in = is_array($in) ? $in : [];
                $error = '';
                try {
                    $this->EditGoogle($in, $Ident);
                } catch (Error $e) {
                    // Meldungen von PHP können Pfade enthalten und gehören nicht in die Kachel
                    $error = 'Unerwarteter Fehler, Einzelheiten stehen im Meldungsfenster von Symcon';
                    $this->LogMessage('Google-Termin: ' . $e->getMessage(), KL_ERROR);
                } catch (Throwable $e) {
                    $error = $e->getMessage();
                }
                // Die Kennung sorgt dafür, dass nur das Gerät die Antwort zeigt, von dem die Änderung kam
                $this->UpdateVisualizationValue(json_encode(['type' => 'result', 'n' => mb_substr((string) ($in['n'] ?? ''), 0, 40), 'error' => $error], JSON_UNESCAPED_UNICODE));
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
        $refs = [];
        $rules = $this->ReadPropertyBoolean('ReminderEnabled') ? $this->ReminderRules() : [];
        $remind = static function (array $e) use ($rules): string
        {
            $r = [];
            foreach ($rules as $x) {
                if (self::CategoryMatches($x['cat'], $e['cat']) && self::TextMatches($x['text'], $e['title'])) {
                    $r[] = ($x['unit'] === 'days' && $x['amount'] === 0 ? 'am selben Tag' : $x['amount'] . ' '
                        . ['minutes' => ['Minuten', 'Minute'], 'hours' => ['Stunden', 'Stunde'], 'days' => ['Tage', 'Tag']][$x['unit']][(int) ($x['amount'] === 1)] . ' vorher')
                        . ($x['unit'] === 'days' ? sprintf(' um %02d:%02d', intdiv($x['time'], 60), $x['time'] % 60) : '');
                }
            }
            return implode(', ', array_unique($r));
        };
        foreach ($map as $date => $day) {
            $ts = strtotime($date);
            $entries = [];
            foreach ($day as $list) {
                foreach ($list as $e) {
                    if (isset($e['id'])) {
                        $own[$e['id']] = true;
                    }
                    if (isset($e['ref'])) {
                        $refs[$e['ref']] = true;
                    }
                    $entries[] = array_filter([
                        'c'  => $e['cat'],
                        't'  => $e['title'],
                        'h'  => $e['time'] ?? null,
                        'l'  => $e['location'] ?? null,
                        'f'  => $e['color'] ?? null,
                        'id' => $e['id'] ?? null,
                        'x'  => $e['ref'] ?? null,
                        'k'  => $e['source'] ?? null,
                        'g'  => self::Group($e),
                        'm'  => $e['minutes'] ?? null,
                        'b'  => isset($e['begin']) ? [$e['begin'], $e['timeEnd']] : null,
                        'r'  => $remind($e) ?: null,
                        'v'  => ($e['awayFrom'] ?? '9') <= $date && $date <= ($e['awayTo'] ?? '') ? 1 : null,
                        's'  => $e['start'] === $e['end'] ? null : $e['start'],
                        'z'  => $e['start'] === $e['end'] ? null : $e['end']
                    ], static fn ($v): bool => $v !== null);
                }
            }
            $days[] = ['d' => $date, 'w' => (int) date('W', $ts), 'n' => (int) date('z', $ts) + 1, 'a' => $this->IsWork($date, $day), 'e' => $entries];
        }
        $stats = $this->MonthStats((int) substr($month, 0, 4), (int) substr($month, 5, 2));
        // Heutiges steht schon in der Tagesliste, hier geht es erst morgen los
        $ahead = $this->DayMap(Holidays::addDays($today, 1), Holidays::addDays($today, 400));
        $up = [];
        $groups = $this->Groups();
        $ids = array_column($groups, 'id');
        foreach ([['holiday_de', 'holiday_own'], ['holiday_th'], ['school', 'school_th'], ['vacation'], ['birthday'], ['memorial'], ['waste'], ['season']] as $cats) {
            // Je Kalender der nächste Eintrag, damit die Kachel ausgeblendete überspringen kann
            foreach ($ids as $group) {
                $next = $this->NextStart($ahead, $today, $cats, $group);
                // Urlaub wird oft lange im Voraus geplant, alles andere nur für das nächste halbe Jahr gezeigt
                if ($next !== null && ($next['days'] <= 180 || $cats[0] === 'vacation')) {
                    $up[] = $next + ['g' => $group, 'of' => $cats[0]] + ($cats[0] === 'vacation' ? $this->VacationLength($ahead, $next['date'], $group) : []);
                }
            }
        }
        usort($up, static fn (array $a, array $b): int => $a['days'] <=> $b['days']);
        return [
            'type'   => 'month',
            'month'  => $month,
            'today'  => $today,
            'edit'   => $this->ReadPropertyBoolean('TileEdit'),
            'mark'   => $this->ReadPropertyString('MarkStyle'),
            'height' => max(18, min(22, $this->ReadPropertyInteger('EntryHeight'))),
            'colors' => $this->Colors(),
            'season' => Holidays::season($today, $this->ReadPropertyInteger('SeasonMode') === 1, $this->Zone()),
            'stats'  => $stats,
            'days'   => $days,
            'up'     => $up,
            'soon'   => $this->Soon($today),
            'next'   => $this->ReadPropertyBoolean('ShowNext') ? array_keys(array_filter(self::CARDS, fn (string $name): bool => $this->ReadPropertyBoolean($name))) : [],
            'bridge' => $this->NextBridge($today),
            'mine'   => $this->MyVacations($today),
            'side'   => $this->SideList($today),
            'pages'  => $this->PageTabs($today),
            'cals'   => $this->GoogleTargets(),
            'groups' => $groups,
            'ext'    => (object) $this->GoogleDetails($refs),
            'own'    => (object) array_intersect_key($this->Entries(), $own)
        ];
    }

    /** Kennung eines Kalenders für die Kachel. Die geheime Adresse lässt sich daraus nicht ablesen. */
    private static function SourceKey(string $property, string $data): string
    {
        return ($property === 'Calendars' ? 'u' : 'f') . sha1($data);
    }

    private static function CalendarId(string $key): string
    {
        return substr(sha1($key), 0, 16);
    }

    /** Zeile der Kalenderauswahl, zu der ein Eintrag gehört */
    private static function Group(array $entry): string
    {
        return $entry['calendar'] ?? match ($entry['cat']) {
            'vacation'                                => 'vacation',
            'holiday_de', 'holiday_th', 'holiday_own' => 'holiday',
            'school', 'school_th'                     => 'school',
            'birthday', 'memorial'                    => 'people',
            'season', 'special'                       => 'special',
            default                                   => 'own'
        };
    }

    /** Alles, was sich in der Kachel ein- und ausblenden lässt: erst die Kalender, dann die Bereiche des Moduls */
    private function Groups(): array
    {
        $r = [];
        $noKey = $this->WantsGoogle() && $this->GoogleKey()['key'] === '';
        foreach ($this->Sources() as $key => $source) {
            $r[] = ['id' => self::CalendarId($key), 'name' => trim($source['name']) === '' ? 'Ohne Namen' : $source['name'], 'color' => $source['color'], 'cal' => $source['gid'] !== '' ? 'google' : 'other']
                + ($noKey && $source['gid'] !== '' && !$source['busy'] ? ['nokey' => 1] : []);
        }
        $de = $this->ReadPropertyBoolean('EnableDE');
        $th = $this->ReadPropertyBoolean('EnableTH');
        foreach ([
            ['vacation', 'Urlaub', 'vacation', true],
            ['holiday', 'Feiertage', 'holiday_de', true],
            ['school', 'Schulferien', 'school', ($de && $this->ReadPropertyBoolean('SchoolDE')) || ($th && $this->ReadPropertyBoolean('SchoolTH'))],
            ['own', 'Eigene Termine', 'event', true],
            ['people', 'Geburts- und Todestage', 'birthday', $this->Rows('Birthdays') || $this->Rows('Memorials')],
            ['special', 'Jahreszeiten und besondere Tage', 'special', true]
        ] as [$id, $name, $cat, $used]) {
            if ($used) {
                $r[] = ['id' => $id, 'name' => $name, 'cat' => $cat];
            }
        }
        return $r;
    }

    /** Jahresübersicht: je Tag Kategorie, Zeile der Kalenderauswahl und Titel */
    private function YearPayload(int $year): array
    {
        $days = [];
        $work = 0;
        $personal = 0;
        foreach ($this->DayMap("$year-01-01", "$year-12-31") as $date => $day) {
            $work += (int) $this->IsRegularWork($date, $day);
            $isWork = $this->IsWork($date, $day);
            $personal += (int) $isWork;
            $entries = [];
            foreach (array_diff_key($day, ['season' => 1, 'special' => 1]) as $list) {
                foreach ($list as $e) {
                    $entries[] = [$e['cat'], self::Group($e), $e['title']];
                }
            }
            $days[$date] = ['a' => $isWork] + ($entries ? ['e' => $entries] : []);
        }
        return ['type' => 'year', 'year' => (string) $year, 'today' => date('Y-m-d'), 'days' => $days, 'groups' => $this->Groups(),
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
            $vacations[] = ['t' => $e['title'], 's' => $e['start'], 'z' => $e['end'], 'n' => $days, 'v' => isset($e['awayFrom']) ? [$e['awayFrom'], $e['awayTo']] : null];
        }
        usort($vacations, static fn (array $a, array $b): int => $a['s'] <=> $b['s']);
        return ['type' => 'plan', 'year' => (string) $year, 'today' => $today, 'edit' => $this->ReadPropertyBoolean('TileEdit'),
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
     * Felder: cat, title, start, end (Y-m-d, einschließlich), optional time, timeEnd, location, color, id, source, calendar, ref,
     * bei eigenem Urlaub awayFrom und awayTo, wenn man dabei verreist ist
     *
     * Mit $internal zusätzlich match (echter Titel eines Kalenders, der nur "Belegt" anzeigt).
     * Diese Angabe darf nie angezeigt, gesendet oder ins Protokoll geschrieben werden.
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
                    $add($cat, $p['year'] > 0 ? self::AgeTitle($cat, $p['name'], $age) : $p['name'], $d, $d);
                }
            }
        }

        if ($de && $this->ReadPropertyBoolean('SchoolDE')) {
            foreach ($this->SchoolEntries() as [$s, $e, $name]) {
                $add('school', $name, $s, $e);
            }
        }
        foreach ($this->ConfiguredVacations() as $v) {
            $add('vacation', $v['name'], $v['from'], $v['to'], Planner::away($v, $v['from'], $v['to']));
        }
        foreach ($this->Entries() as $id => $v) {
            $extra = ['id' => $id];
            if ($v['time'] !== '') {
                $extra += ['time' => $v['time'], 'timeEnd' => $v['timeEnd']];
            }
            if ($v['location'] !== '') {
                $extra['location'] = $v['location'];
            }
            // Ein Ende um 00:00 gehört zum Vortag
            $end = $v['timeEnd'] === '00:00' && $v['to'] > $v['from'] ? Holidays::addDays($v['to'], -1) : $v['to'];
            $span = Planner::daysBetween($v['from'], $end);
            foreach (Planner::occurrences($v['from'], $end, $v['repeat'], $v['until'], $from, $to) as $d) {
                $last = Holidays::addDays($d, $span);
                $add($v['cat'], $v['title'], $d, $last, $extra + ($v['cat'] === 'vacation' ? Planner::away($v, $d, $last) : []));
            }
        }

        $cache = $this->Cache()['cals'] ?? [];
        $editable = $this->ReadPropertyBoolean('TileEdit') && $this->GoogleKey()['key'] !== '';
        $titleYear = $this->ReadPropertyBoolean('TitleYear');
        foreach ($this->Sources() as $key => $source) {
            foreach ($cache[$key]['ev'] ?? [] as $ev) {
                $extra = ['color' => $source['color'], 'source' => $source['name'], 'calendar' => self::CalendarId($key)];
                if (isset($ev['x']) && !$source['busy'] && $editable) {
                    $extra['ref'] = $ev['x'];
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
                if ($titleYear && in_array($cat, ['birthday', 'memorial'], true) && !$source['busy']) {
                    // Geburts-, Todes- und Hochzeitstage dürfen im selben Kalender stehen, das Wort im Titel entscheidet
                    $kind = self::TitleKind($cat, $title);
                    // Ein Hochzeitstag zählt als Termin, nicht als Geburtstag
                    $cat = $kind === 'wedding' ? 'event' : $kind;
                    if ($cat !== $source['cat']) {
                        unset($extra['color']);
                    }
                    $aged = self::TitleWithAge($kind, $title, (int) ($ev['a'] ? substr($ev['s'], 0, 4) : date('Y', $ev['s'])));
                    if ($aged !== $title && $internal) {
                        // Regeln und Erinnerungen suchen weiter im ursprünglichen Titel
                        $extra['match'] = $title;
                    }
                    $title = $aged;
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

    private static function AgeTitle(string $cat, string $name, int $age): string
    {
        return $name . ($cat === 'birthday' ? ($age > 0 ? " ($age. Geburtstag)" : ' (Geburt)') : ($age > 0 ? " ($age. Todestag)" : ' (verstorben)'));
    }

    /** birthday, memorial oder wedding, je nach Wort im Titel. Ohne eines davon gilt der Inhalt des Kalenders. */
    private static function TitleKind(string $cat, string $title): string
    {
        if (!preg_match('/(?<!\p{L})(Geburtstag|Todestag|Hochzeitstag)(?!\p{L})/iu', $title, $m)) {
            return $cat;
        }
        return ['todestag' => 'memorial', 'hochzeitstag' => 'wedding'][strtolower($m[1])] ?? 'birthday';
    }

    /** Aus "Geburtstag Anna Muster (1980)" wird im Jahr 2027 "Anna Muster (47. Geburtstag)". Ohne passende Jahreszahl am Ende bleibt der Titel. */
    private static function TitleWithAge(string $kind, string $title, int $year): string
    {
        if (!preg_match('/^(.*?)[\s,;]*(?<![\d.\/-])[(\[]?\s*(?:\*|†|geb\.?|geboren|gest\.?|gestorben|Jahrgang)?\s*(?:\d{1,2}\.\s?\d{1,2}\.\s?)?((?:18|19|20)\d\d)\s*[)\]]?\s*$/iu', $title, $m)) {
            return $title;
        }
        $age = $year - (int) $m[2];
        if ($kind === 'wedding') {
            // Hier bleibt das Wort vorn stehen, denn der Name darf fehlen
            return $age < 0 || $age > 130 ? $title : trim($m[1], " \t,;:-") . ($age > 0 ? " ($age. Hochzeitstag)" : ' (Hochzeit)');
        }
        $name = (string) preg_replace(['/^\P{L}*(?:Geburtstag|Todestag)(?:\s+von)?(?![\p{L}\d])[\s:–-]*/iu', '/\s+hat\s+Geburtstag$/iu'], '', $m[1]);
        $name = trim($name, " \t,;:-");
        return $age < 0 || $age > 130 || !preg_match('/\p{L}/u', $name) ? $title : self::AgeTitle($kind, $name, $age);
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
                    $entry['begin'] = $e['time'];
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

    /** Verreist: nur eigener Urlaub mit diesem Haken. Verknüpfte Kalender und Dateien haben darauf keinen Einfluss. */
    private function IsAway(string $date): bool
    {
        foreach ($this->Collect($date, $date) as $e) {
            if (isset($e['awayFrom']) && $e['awayFrom'] <= $date && $date <= $e['awayTo']) {
                return true;
            }
        }
        return false;
    }

    /** Arbeitstag laut Woche und Feiertagen, ohne eigenen Urlaub */
    /** Ende und benötigte Urlaubstage des Urlaubs, der an $start beginnt */
    private function VacationLength(array $map, string $start, string $group): array
    {
        $end = $start;
        foreach ($map[$start]['vacation'] ?? [] as $e) {
            if ($e['start'] === $start && self::Group($e) === $group) {
                $end = max($end, $e['end']);
            }
        }
        // Verknüpfte Kalender können beliebig lange Termine enthalten
        $last = min($end, Holidays::addDays($start, 366));
        $need = 0;
        foreach ($this->DayMap($start, $last) as $date => $day) {
            $need += (int) $this->IsRegularWork($date, $day);
        }
        return ['end' => $end, 'need' => $need];
    }

    /**
     * Termine für "Als Nächstes", je Kalender bis zu acht, die ab heute beginnen. Die Kachel zeigt davon die nächsten fünf.
     * Kalender mit eigener Liste rechts, mit eigener Seite oder dem Haken "Nicht unter Als Nächstes" fehlen.
     */
    private function Soon(string $today): array
    {
        $skip = [];
        $paged = array_merge([], ...array_column($this->Pages(), 'keys'));
        foreach ($this->Sources() as $key => $source) {
            if ($source['side'] || $source['notnext'] || in_array(self::CalendarId($key), $paged, true)) {
                $skip[self::CalendarId($key)] = true;
            }
        }
        $now = $today === date('Y-m-d') ? date('H:i') : '00:00';
        $list = array_filter($this->Collect($today, Holidays::addDays($today, 180)), static fn (array $e): bool => $e['cat'] === 'event' && !isset($skip[self::Group($e)])
            && $e['start'] >= $today && !($e['start'] === $today && isset($e['time']) && $e['time'] <= $now));
        usort($list, static fn (array $a, array $b): int => [$a['start'], $a['time'] ?? '', $a['title']] <=> [$b['start'], $b['time'] ?? '', $b['title']]);
        $count = [];
        $r = [];
        foreach ($list as $e) {
            $group = self::Group($e);
            $count[$group] = ($count[$group] ?? 0) + 1;
            if ($count[$group] <= 8) {
                $r[] = ['cat' => 'event', 'color' => $e['color'] ?? null, 'title' => $e['title'], 'date' => $e['start'], 'end' => $e['end'], 'h' => $e['time'] ?? '',
                    'g' => $group, 'days' => Planner::daysBetween($today, $e['start'])];
            }
        }
        return $r;
    }

    /** Kommende Termine der Kalender mit dem Haken "Rechts auflisten", der nächste zuerst. null ohne solche Kalender. */
    private function SideList(string $today): ?array
    {
        $ids = [];
        foreach ($this->Sources() as $key => $source) {
            if ($source['side']) {
                $ids[] = self::CalendarId($key);
            }
        }
        if (!$ids) {
            return null;
        }
        $count = [];
        $r = [];
        foreach ($this->Pick($ids, $today, Holidays::addDays($today, 400), $today) as $e) {
            // Je Kalender begrenzt, damit ein ausgeblendeter die anderen nicht verdrängt
            $count[$e['g']] = ($count[$e['g']] ?? 0) + 1;
            if ($count[$e['g']] <= 30) {
                $r[] = $e;
            }
        }
        $title = trim($this->ReadPropertyString('SideTitle'));
        return ['title' => $title === '' ? 'Ausgewählte Termine' : $title, 'list' => $r];
    }

    /** Einträge der gewählten Kalender und Arten in einem Zeitraum, nach Beginn sortiert */
    private function Pick(array $keys, string $from, string $to, string $today): array
    {
        $now = $today === date('Y-m-d') ? date('H:i') : '00:00';
        $keys = array_fill_keys($keys, true);
        $list = array_filter($this->Collect($from, $to), static fn (array $e): bool => isset($keys[self::PageKey($e)])
            // Ab heute entfallen bereits beendete Termine. Endet einer um Mitternacht, läuft er bis zum Tagesende
            && !($from === $today && $e['end'] === $today && isset($e['timeEnd']) && $e['timeEnd'] !== '00:00' && $e['timeEnd'] <= $now));
        usort($list, static fn (array $a, array $b): int => [$a['start'], $a['time'] ?? '', $a['title']] <=> [$b['start'], $b['time'] ?? '', $b['title']]);
        return array_map(static fn (array $e): array => ['g' => self::Group($e), 'c' => $e['cat'], 'f' => $e['color'] ?? null, 't' => $e['title'], 's' => $e['start'], 'z' => $e['end'],
            'h' => $e['time'] ?? '', 'l' => $e['location'] ?? '', 'days' => Planner::daysBetween($today, $e['start'])], $list);
    }

    // --- Eigene Seiten -------------------------------------------------------------------------

    /** Kennung eines Eintrags bei der Auswahl für eigene Seiten */
    private static function PageKey(array $entry): string
    {
        return $entry['calendar'] ?? match ($entry['cat']) {
            'holiday_de', 'holiday_th', 'holiday_own' => 'holiday',
            'school', 'school_th'                     => 'school',
            'season', 'special'                       => 'special',
            default                                   => $entry['cat']
        };
    }

    private function Pages(): array
    {
        $r = [];
        foreach (array_slice($this->Rows('Pages'), 0, 20) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $title = trim((string) ($row['Title'] ?? ''));
            $keys = [];
            foreach ($row as $name => $on) {
                if ($on === true && str_starts_with((string) $name, 'k_')) {
                    $keys[] = substr($name, 2);
                }
            }
            $r[] = ['title' => $title === '' ? 'Meine Seite' : $title, 'format' => ($row['Format'] ?? '') === 'plan' ? 'plan' : 'list',
                'weeks' => (bool) ($row['Weeks'] ?? true), 'card' => (bool) ($row['Card'] ?? false), 'keys' => $keys];
        }
        return $r;
    }

    /** Reiter der eigenen Seiten. Mit Karte kommt je Kalender der nächste Termin mit, damit die Kachel ausgeblendete überspringen kann. */
    private function PageTabs(string $today): array
    {
        $r = [];
        foreach ($this->Pages() as $page) {
            $next = [];
            if ($page['card'] && $page['keys']) {
                foreach ($this->Pick($page['keys'], $today, Holidays::addDays($today, 400), $today) as $e) {
                    if ($e['days'] >= 0) {
                        $next[$e['g']] ??= $e;
                    }
                }
            }
            $r[] = ['title' => $page['title'], 'format' => $page['format'], 'weeks' => $page['weeks'], 'next' => array_values($next)];
        }
        return $r;
    }

    /** Gibt Einträgen einer eigenen Seite die Farbe der ersten passenden Zeile aus "Farben auf eigenen Seiten". */
    private function PaintPage(array $list): array
    {
        $colors = [];
        foreach (array_slice($this->Rows('PageColors'), 0, 100) as $row) {
            $color = is_array($row) ? ($row['Color'] ?? -1) : -1;
            if (!is_int($color) || $color < 0 || $color > 0xFFFFFF) {
                continue;
            }
            $words = array_values(array_filter(array_map('trim', explode(',', (string) ($row['Text'] ?? ''))), static fn (string $text): bool => $text !== ''));
            foreach ($words as $text) {
                $colors[] = [$text, sprintf('#%06X', $color), $words[0]];
            }
        }
        foreach ($list as &$e) {
            // Geburts- und Todestage zählen auch ohne das Wort im Titel dazu
            $title = $e['t'] . (['birthday' => ' Geburtstag', 'memorial' => ' Todestag'][$e['c']] ?? '');
            foreach ($colors as [$text, $color, $name]) {
                if (self::TextMatches($text, $title)) {
                    $e['f'] = $color;
                    // Nach dem ersten Wort der Zeile fasst die Kachel Einträge zum Ausblenden zusammen
                    $e['k'] = $name;
                    break;
                }
            }
        }
        unset($e);
        return $list;
    }

    /** Inhalt einer Seite: ohne Jahr die nächsten 400 Tage für die Liste, mit Jahr alles darin für den Planer */
    private function PagePayload(int $index, int $year): array
    {
        $today = date('Y-m-d');
        $keys = $this->Pages()[$index]['keys'];
        $list = $year ? $this->Pick($keys, $year . '-01-01', $year . '-12-31', $today) : $this->Pick($keys, $today, Holidays::addDays($today, 400), $today);
        return ['type' => 'page', 'id' => 'S' . $index . ($year ? '-' . $year : ''), 'today' => $today, 'empty' => !$keys, 'list' => $this->PaintPage(array_slice($list, 0, 1000)), 'groups' => $this->Groups()];
    }

    /** Ergänzt die Liste der Seiten um einen Haken je Kalender. Im Bearbeiten-Fenster stehen sie untereinander. */
    private function PageForm(array $list): array
    {
        $calendars = [];
        foreach ($this->Sources() as $key => $source) {
            $calendars['k_' . self::CalendarId($key)] = trim($source['name']) === '' ? 'Ohne Namen' : $source['name'];
        }
        $kinds = [];
        foreach (self::PAGE_KINDS as $kind => $name) {
            $kinds['k_' . $kind] = $name;
        }
        // Auswahl abgeschalteter Kalender behalten, sonst ginge sie beim nächsten Speichern verloren
        $rest = [];
        foreach ($this->Rows('Pages') as $row) {
            foreach (is_array($row) ? $row : [] as $name => $on) {
                if ($on === true && preg_match('/^k_[0-9a-f]{16}$/', (string) $name) && !isset($calendars[$name])) {
                    $rest[$name] = 'Zurzeit abgeschalteter Kalender';
                }
            }
        }
        foreach ($calendars + $kinds + $rest as $name => $caption) {
            $list['columns'][] = ['name' => $name, 'caption' => $caption, 'width' => '100px', 'add' => false, 'visible' => false, 'edit' => ['type' => 'CheckBox']];
        }
        $boxes = static fn (array $names): array => array_map(static fn (string $name, string $caption): array => ['type' => 'CheckBox', 'name' => $name, 'caption' => $caption], array_keys($names), $names);
        array_push($list['form'], ['type' => 'Label', 'caption' => 'Verknüpfte Kalender und Dateien', 'bold' => true], ...($calendars ? $boxes($calendars) : [['type' => 'Label', 'caption' => 'Noch keine. Neue Kalender erscheinen hier nach "Änderungen übernehmen".']]));
        array_push($list['form'], ['type' => 'Label', 'caption' => 'Einträge aus dem Modul', 'bold' => true], ...$boxes($kinds));
        if ($rest) {
            array_push($list['form'], ['type' => 'Label', 'caption' => 'Abgeschaltet', 'bold' => true], ...$boxes($rest));
        }
        return $list;
    }

    /**
     * Im Modul und in der Kachel eingetragener Urlaub, der noch läuft oder bevorsteht, ohne verknüpfte Kalender.
     * Von einer Wiederholung steht nur der nächste Urlaub in der Liste.
     */
    private function MyVacations(string $today): array
    {
        $limit = Holidays::addDays($today, 1100);
        $r = [];
        $add = static function (array $v, string $title, string $from, string $to) use (&$r, $today): void
        {
            if ($to >= $today) {
                $r[] = ['t' => $title, 's' => $from, 'z' => $to, 'v' => Planner::away($v, $from, $to) !== []];
            }
        };
        foreach ($this->ConfiguredVacations() as $v) {
            $add($v, $v['name'], $v['from'], $v['to']);
        }
        foreach ($this->Entries() as $v) {
            if ($v['cat'] !== 'vacation') {
                continue;
            }
            $end = $v['timeEnd'] === '00:00' && $v['to'] > $v['from'] ? Holidays::addDays($v['to'], -1) : $v['to'];
            $start = $v['repeat'] === '' ? $v['from'] : (Planner::occurrences($v['from'], $end, $v['repeat'], $v['until'], $today, $limit)[0] ?? '');
            if ($start !== '') {
                $add($v, $v['title'], $start, Holidays::addDays($start, Planner::daysBetween($v['from'], $end)));
            }
        }
        usort($r, static fn (array $a, array $b): int => [$a['s'], $a['z']] <=> [$b['s'], $b['z']]);
        $r = array_slice($r, 0, 30);
        if (!$r) {
            return [];
        }
        // Mit Rand, damit angrenzende freie Tage mitzählen
        $map = $this->DayMap(Holidays::addDays(max($r[0]['s'], Holidays::addDays($today, -366)), -31), Holidays::addDays(min(max(array_column($r, 'z')), $limit), 31));
        foreach ($r as &$v) {
            $v['n'] = 0;
            for ($d = $v['s']; $d <= min($v['z'], $limit); $d = Holidays::addDays($d, 1)) {
                $v['n'] += (int) (isset($map[$d]) && $this->IsRegularWork($d, $map[$d]));
            }
            // Freie Tage am Stück, gezählt wie bei den Brückentagen
            $v['free'] = Planner::daysBetween($v['s'], $v['z']) + 1;
            foreach ([[$v['s'], -1], [$v['z'], 1]] as [$d, $step]) {
                for ($d = Holidays::addDays($d, $step); isset($map[$d]) && !$this->IsWork($d, $map[$d]); $d = Holidays::addDays($d, $step)) {
                    $v['free']++;
                }
            }
            $v['days'] = Planner::daysBetween($today, $v['s']);
        }
        return $r;
    }

    /** Nächster Brückentag wie im Planer, sonst der Grund, warum es keinen gibt */
    private function NextBridge(string $today): array
    {
        $year = (int) substr($today, 0, 4);
        foreach ([$year, $year + 1] as $y) {
            foreach ($this->Bridges($y, $today) as $b) {
                return ['date' => $b['from'], 'end' => $b['to'], 'days' => Planner::daysBetween($today, $b['from']), 'need' => $b['need'], 'total' => $b['total']];
            }
        }
        return ['why' => $this->ReadPropertyBoolean('Work6') && $this->ReadPropertyBoolean('Work7') ? 'Samstag und Sonntag sind Arbeitstage' : 'Kein Vorschlag'];
    }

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
    private function NextStart(array $map, string $today, array $cats, string $group = ''): ?array
    {
        foreach ($map as $date => $day) {
            $titles = [];
            foreach ($cats as $cat) {
                foreach ($day[$cat] ?? [] as $e) {
                    if ($e['start'] === $date && ($group === '' || self::Group($e) === $group)) {
                        $titles[] = $e['title'];
                        $first ??= $e;
                    }
                }
            }
            if ($titles) {
                $days = (int) round((strtotime($date . ' 12:00') - strtotime($today . ' 12:00')) / 86400);
                return ['cat' => $first['cat'], 'color' => $first['color'] ?? null, 'title' => implode(', ', array_unique($titles)), 'date' => $date, 'days' => $days];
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
    /** Prüft einen Eintrag aus der Kachel oder einer Sicherung und bringt ihn in die gespeicherte Form. */
    private function CleanEntry(array $in): array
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
        $home = $cat !== 'vacation' || (bool) ($in['home'] ?? true);
        $awayFrom = !$home && $text('awayFrom', 10) !== '' ? $this->CheckDate($text('awayFrom', 10)) : $from;
        $awayTo = !$home && $text('awayTo', 10) !== '' ? $this->CheckDate($text('awayTo', 10)) : $to;
        if ($awayFrom < $from || $awayTo > $to || $awayTo < $awayFrom) {
            throw new InvalidArgumentException('Der Verreist-Zeitraum muss innerhalb des Urlaubs liegen');
        }
        $title = $text('title', 120);
        $clock = static fn (int $m): string => sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
        return [
            'cat'      => $cat,
            'title'    => $title !== '' ? $title : ['event' => 'Termin', 'vacation' => 'Urlaub', 'waste' => 'Müllabfuhr', 'holiday_own' => 'Freier Tag'][$cat],
            'from'     => $from,
            'to'       => $to,
            'time'     => $timed ? $clock($time) : '',
            'timeEnd'  => $timed ? $clock($timeEnd) : '',
            'repeat'   => $repeat,
            'until'    => $until,
            'home'     => $cat === 'vacation' && $home,
            // Leer bedeutet: den ganzen Urlaub
            'awayFrom' => $awayFrom === $from ? '' : $awayFrom,
            'awayTo'   => $awayTo === $to ? '' : $awayTo,
            'location' => $cat === 'event' ? $text('location', 120) : ''
        ];
    }

    private function SaveEntry(array $in): string
    {
        $entry = $this->CleanEntry($in);
        $id = mb_substr(trim((string) ($in['id'] ?? '')), 0, 20);
        $this->EditEntries(function (array $list) use (&$id, $entry): array
        {
            if ($id === '') {
                $id = 'e' . bin2hex(random_bytes(6));
            } elseif (!isset($list[$id])) {
                throw new InvalidArgumentException('Der Eintrag wurde inzwischen gelöscht');
            }
            $list[$id] = $entry;
            return $list;
        });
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
                $list['e' . $v['id']] = ['cat' => 'vacation', 'title' => $v['name'], 'from' => $v['from'], 'to' => $v['to'], 'time' => '', 'timeEnd' => '', 'repeat' => '', 'until' => '', 'home' => false, 'location' => ''];
            }
            return $list;
        });
        $this->WriteAttributeString('TileVacations', '[]');
    }

    // --- Google-Termine bearbeiten -------------------------------------------------------------

    /** Sollen Google-Kalender in der Kachel änderbar sein? */
    private function WantsGoogle(): bool
    {
        return $this->ReadPropertyBoolean('TileEdit')
            && array_filter($this->Sources(), static fn (array $s): bool => $s['gid'] !== '' && !$s['busy']) !== [];
    }

    /** Ordner, der Updates und eine neu angelegte Instanz übersteht */
    private static function KeyFolder(): string
    {
        return rtrim(IPS_GetKernelDir(), '/\\') . DIRECTORY_SEPARATOR . self::KEY_FOLDER;
    }

    /**
     * Schlüssel des Dienstkontos: zuerst die in der Instanz gewählte Datei, sonst die aus dem Ordner.
     *
     * @return array{key:string,from:string,error:string} error nennt nie den Inhalt einer Datei
     */
    private function GoogleKey(): array
    {
        if ($this->googleKey !== null) {
            return $this->googleKey;
        }
        $key = (string) base64_decode($this->ReadPropertyString('GoogleKey'));
        if ($key !== '') {
            return $this->googleKey = Google::account($key) !== ''
                ? ['key' => $key, 'from' => 'Verwendet wird die oben ausgewählte Datei', 'error' => '']
                : ['key' => '', 'from' => '', 'error' => 'Die ausgewählte Datei ist kein JSON-Schlüssel eines Google-Dienstkontos.'];
        }
        try {
            [$key, $file] = $this->FindKeyFile();
            return $this->googleKey = ['key' => $key, 'from' => 'Verwendet wird die Datei ' . $file, 'error' => ''];
        } catch (RuntimeException $e) {
            return $this->googleKey = ['key' => '', 'from' => '', 'error' => $e->getMessage()];
        }
    }

    /** @return array{0:string,1:string} Inhalt und Pfad der Schlüsseldatei */
    private function FindKeyFile(): array
    {
        $path = trim($this->ReadPropertyString('GoogleKeyPath'));
        if (str_contains($path, '://') || str_contains($path, "\0")) {
            throw new RuntimeException('Als Ort der Schlüsseldatei ist nur ein Ordner oder eine Datei auf dem Symcon-Rechner möglich.');
        }
        if ($path === '') {
            $path = self::KeyFolder();
        } elseif (!preg_match('#^([a-z]:)?[\\\\/]#i', $path)) {
            $path = rtrim(IPS_GetKernelDir(), '/\\') . DIRECTORY_SEPARATOR . $path;
        }
        $real = @realpath($path);
        if ($real === false) {
            throw new RuntimeException('Es ist keine Schlüsseldatei ausgewählt, und diesen Ort gibt es nicht: ' . $path);
        }
        $found = [];
        foreach (is_dir($real) ? (@scandir($real) ?: []) : [''] as $name) {
            $file = $name === '' ? $real : @realpath($real . DIRECTORY_SEPARATOR . $name);
            if ($file === false || strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'json' || !is_file($file) || filesize($file) > 65536) {
                continue;
            }
            $key = (string) @file_get_contents($file);
            if (Google::account($key) !== '') {
                $this->CheckKeyPlace($file);
                $found[$file] = $key;
            }
        }
        if (count($found) > 1) {
            throw new RuntimeException('In diesem Ordner liegen mehrere Schlüsseldateien. Bitte nur eine behalten oder den vollen Pfad eintragen: ' . $real);
        }
        if (!$found) {
            throw new RuntimeException('Es ist keine Schlüsseldatei ausgewählt, und hier liegt keine lesbare Schlüsseldatei (.json) eines Google-Dienstkontos: ' . $real);
        }
        return [(string) reset($found), (string) array_key_first($found)];
    }

    /** Aus Ordnern, die der Webserver ausliefert oder ein Update überschreibt, wird kein Schlüssel verwendet. */
    private function CheckKeyPlace(string $file): void
    {
        $inside = static function (string $folder) use ($file): bool
        {
            $folder = @realpath($folder);
            return $folder !== false && stripos($file, rtrim($folder, '/\\') . DIRECTORY_SEPARATOR) === 0;
        };
        $base = rtrim(IPS_GetKernelDir(), '/\\') . DIRECTORY_SEPARATOR;
        $advice = ' Bitte verschiebe sie nach ' . self::KeyFolder() . '. Gefunden wurde: ' . $file;
        // Seit Symcon 7.0 liegen user und skins direkt im Symcon-Verzeichnis, vorher in webfront
        $served = [];
        foreach ([$base, rtrim(IPS_GetKernelDirEx(), '/\\') . DIRECTORY_SEPARATOR] as $dir) {
            array_push($served, $dir . 'webfront', $dir . 'web', $dir . 'user', $dir . 'skins');
        }
        if (array_filter($served, $inside)) {
            throw new RuntimeException('Die Schlüsseldatei liegt in einem Ordner, den der Webserver ausliefert, und wird deshalb nicht verwendet. Erstelle sicherheitshalber einen neuen Schlüssel.' . $advice);
        }
        if ($inside($base . 'modules') || $inside(__DIR__ . '/..')) {
            throw new RuntimeException('Die Schlüsseldatei liegt im Ordner der Module und wird deshalb nicht verwendet. Ein Update kann sie dort löschen, und sie könnte auf GitHub landen.' . $advice);
        }
    }

    private function GoogleClient(string $calendar): Google
    {
        $key = $this->GoogleKey()['key'];
        $id = sha1($key);
        $cached = json_decode($this->GetBuffer('GoogleToken'), true) ?: [];
        $token = ($cached['id'] ?? '') === $id && ($cached['until'] ?? 0) > time() ? $cached['token'] : '';
        return new Google($key, $calendar, date_default_timezone_get(), fn (string $method, string $url, array $headers, ?string $body): array => $this->Request($method, $url, $headers, $body), $token);
    }

    private function KeepToken(Google $google): void
    {
        $id = sha1($this->GoogleKey()['key']);
        $cached = json_decode($this->GetBuffer('GoogleToken'), true) ?: [];
        if ($google->token() !== '' && $google->token() !== ($cached['token'] ?? '')) {
            $this->SetBuffer('GoogleToken', json_encode(['id' => $id, 'token' => $google->token(), 'until' => time() + 2700]));
        }
    }

    /**
     * Liest einen als iCal eingetragenen Google-Kalender über die Schnittstelle, wenn er dem Dienstkonto zum Ändern
     * freigegeben ist. Nur dann sind die Kennungen bekannt, die zum Bearbeiten nötig sind.
     *
     * @return array{0:?array,1:string} Termine, sonst null und der Grund, warum der Kalender nur gelesen wird
     */
    private function GoogleEvents(string $key, array $source, int $from, int $to, bool $before): array
    {
        if ($source['gid'] === '') {
            return [null, ''];
        }
        $google = $this->GoogleKey();
        if ($google['key'] === '') {
            return [null, $this->WantsGoogle() && !$source['busy'] ? $google['error'] : ''];
        }
        try {
            $google = $this->GoogleClient($source['gid']);
            $events = $google->events($from, $to);
            ICS::checkDays($events ?? [], $from, $to);
            $this->KeepToken($google);
        } catch (Throwable $e) {
            // Bei einer kurzen Störung den letzten Stand behalten, statt auf das langsamere iCal-Abo zurückzufallen
            if ($before && $e->getCode() === 0) {
                throw $e;
            }
            return [null, $e->getMessage()];
        }
        if ($events === null) {
            return [null, 'Nur zum Lesen freigegeben. Nötig ist das Recht "Termine ändern"'];
        }
        return [array_map(static fn (array $ev): array => $ev + ['x' => substr(sha1($key . '|' . $ev['g']), 0, 16)], $events), ''];
    }

    /** Kalender, in denen die Kachel neue Termine anlegen kann */
    private function GoogleTargets(): array
    {
        $r = [];
        if ($this->ReadPropertyBoolean('TileEdit') && $this->GoogleKey()['key'] !== '') {
            foreach ($this->Sources() as $key => $source) {
                if ($source['gid'] !== '' && !$source['busy'] && !empty($this->Cache()['cals'][$key]['api'])) {
                    $r[] = ['id' => self::CalendarId($key), 'name' => $source['name']];
                }
            }
        }
        return $r;
    }

    /** Angaben eines gelesenen Google-Termins im Format von Google::fromEvent */
    private static function GoogleFields(array $ev): array
    {
        return ['title' => $ev['t'], 'location' => $ev['l'] ?? ''] + ($ev['a']
            ? ['from' => $ev['s'], 'to' => $ev['e'], 'time' => '', 'timeEnd' => '']
            : ['from' => date('Y-m-d', $ev['s']), 'to' => date('Y-m-d', $ev['e']), 'time' => date('H:i', $ev['s']), 'timeEnd' => date('H:i', $ev['e'])]);
    }

    /** Angaben für das Formular in der Kachel. @param array<string,bool> $refs */
    private function GoogleDetails(array $refs): array
    {
        $r = [];
        if ($refs) {
            foreach ($this->Sources() as $key => $source) {
                foreach ($source['busy'] ? [] : $this->Cache()['cals'][$key]['ev'] ?? [] as $ev) {
                    if (isset($ev['x'], $refs[$ev['x']])) {
                        $r[$ev['x']] = ['link' => $ev['h'] ?? '', 'series' => isset($ev['r'])] + (isset($ev['w']) ? ['why' => $ev['w']] : self::GoogleFields($ev));
                    }
                }
            }
        }
        return $r;
    }

    /** Legt einen Google-Termin aus der Kachel an, ändert oder löscht ihn. */
    private function EditGoogle(array $in, string $action): void
    {
        if (!$this->ReadPropertyBoolean('TileEdit') || $this->GoogleKey()['key'] === '') {
            throw new Exception('Das Bearbeiten von Google-Terminen ist ausgeschaltet');
        }
        $new = $action === 'DeleteGoogle' ? [] : $this->GoogleInput($in);
        $repeat = (string) ($in['repeat'] ?? '');
        $until = $repeat !== '' && ($in['until'] ?? '') !== '' ? $this->CheckDate((string) $in['until']) : '';
        if (!in_array($repeat, Planner::REPEATS, true) || ($until !== '' && $until < $new['from'])) {
            throw new InvalidArgumentException('Wiederholung ist ungültig');
        }
        $lock = 'PKAL_Sync_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 10000)) {
            throw new Exception('Die Kalender werden gerade abgerufen, bitte gleich noch einmal versuchen');
        }
        try {
            // Nur Kalender und Termine, die das Modul selbst anzeigt, lassen sich ansprechen
            $sources = array_filter($this->Sources(), static fn (array $s): bool => $s['gid'] !== '' && !$s['busy']);
            $key = '';
            $ev = null;
            if ($action === 'NewGoogle') {
                foreach (array_keys($sources) as $k) {
                    if (self::CalendarId($k) === ($in['cal'] ?? '')) {
                        $key = $k;
                    }
                }
            } else {
                foreach (array_keys($sources) as $k) {
                    foreach ($this->Cache()['cals'][$k]['ev'] ?? [] as $x) {
                        if (isset($x['x']) && $x['x'] === ($in['ref'] ?? '')) {
                            [$key, $ev] = [$k, $x];
                        }
                    }
                }
            }
            if ($key === '') {
                throw new Exception($action === 'NewGoogle' ? 'Der Kalender ist nicht mehr vorhanden' : 'Der Termin ist nicht mehr vorhanden');
            }
            try {
                $google = $this->GoogleClient($sources[$key]['gid']);
                $series = ($in['scope'] ?? '') === 'all' && isset($ev['r']);
                // Verglichen wird mit dem Stand, den der Benutzer vor sich hatte
                $was = [];
                foreach (['title', 'location', 'from', 'to', 'time', 'timeEnd'] as $name) {
                    $was[$name] = (string) ($in['was'][$name] ?? '');
                }
                match ($action) {
                    'NewGoogle'    => $google->insert('pkal' . sha1(json_encode([$in['form'] ?? '', $new, $repeat, $until, $this->InstanceID])), $new, $repeat, $until),
                    'SaveGoogle'   => $google->change($ev['g'], $was, $new, $series),
                    'DeleteGoogle' => $google->remove($ev['g'], $was, $series)
                };
                $this->KeepToken($google);
            } finally {
                // Auch nach einem Fehler den Stand von Google zeigen
                $this->ReloadGoogle($key, $sources[$key]);
            }
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    /** Prüft die Eingaben aus der Kachel und liefert sie im Format von Google::fromEvent. */
    private function GoogleInput(array $in): array
    {
        $text = static fn (string $name, int $max): string => mb_substr(trim((string) ($in[$name] ?? '')), 0, $max);
        $new = ['title' => $text('title', 200), 'location' => $text('location', 200), 'from' => $text('from', 10), 'to' => $text('to', 10), 'time' => $text('time', 5), 'timeEnd' => $text('timeEnd', 5)];
        if ($new['from'] === '' || $new['to'] === '') {
            throw new InvalidArgumentException('Datum fehlt');
        }
        $this->CheckDate($new['from']);
        $this->CheckDate($new['to']);
        if ($new['time'] === '') {
            $new['timeEnd'] = '';
        } elseif (preg_grep('/^([01]\d|2[0-3]):[0-5]\d$/', [$new['time'], $new['timeEnd']], PREG_GREP_INVERT)) {
            throw new InvalidArgumentException('Uhrzeit ist ungültig');
        }
        if ($new['from'] . $new['time'] > $new['to'] . $new['timeEnd'] || Planner::daysBetween($new['from'], $new['to']) > 731) {
            throw new InvalidArgumentException('Das Ende liegt vor dem Beginn oder zu weit entfernt');
        }
        return $new;
    }

    private function ReloadGoogle(string $key, array $source): void
    {
        $year = (int) date('Y');
        try {
            [$events] = $this->GoogleEvents($key, $source, mktime(0, 0, 0, 1, 1, $year - 1), mktime(0, 0, 0, 1, 1, $year + 3), true);
        } catch (Throwable $e) {
            $events = null;
        }
        if ($events !== null) {
            $cache = $this->Cache();
            $cache['cals'][$key] = ['ts' => time(), 'ev' => $events, 'err' => '', 'note' => '', 'api' => true];
            $this->StoreCache($cache);
        }
        $this->Update();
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

    /** Ohne Angabe nur Einträge aus dem Modul. Sie haben im Gegensatz zu denen aus Kalendern kein Feld source. */
    private static function RuleAllowsSource(string $wanted, array $entry): bool
    {
        return match ($wanted) {
            '*'     => true,
            ''      => !isset($entry['source']),
            default => isset($entry['source']) && mb_strtolower($wanted) === mb_strtolower($entry['source'])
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
                    || !self::RuleAllowsSource($rule['source'], $e)) {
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

    // --- Schalten ------------------------------------------------------------------------------

    /** Herkunft eines Eintrags für das Protokoll, bewusst ohne Termintitel */
    private static function SourceName(array $e): string
    {
        if (isset($e['source'])) {
            return 'Kalender "' . $e['source'] . '"';
        }
        return isset($e['id']) ? 'eigener Eintrag (Kachel oder Skript)' : 'Einstellungen des Moduls';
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
                $away = ['awayFrom' => $from, 'awayTo' => $to];
                foreach (['awayFrom' => 'AwayFrom', 'awayTo' => 'AwayTo'] as $key => $column) {
                    if (($row['Away'] ?? false) && trim((string) ($row[$column] ?? '')) !== '') {
                        $d = self::ParseGerman((string) $row[$column], true);
                        $away[$key] = $d === null ? '' : vsprintf('%04d-%02d-%02d', $d);
                    }
                }
                if ($to >= $from && $away['awayFrom'] >= $from && $away['awayTo'] <= $to && $away['awayTo'] >= $away['awayFrom']) {
                    $r[] = ['name' => (string) ($row['Name'] ?? 'Urlaub'), 'from' => $from, 'to' => $to, 'home' => !($row['Away'] ?? false)] + $away;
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

    /** Hinweis, wenn Schaltregeln aktive Kalender nicht am Namen unterscheiden können, sonst ein leerer Text */
    private function NameWarning(): string
    {
        $names = array_map(static fn (array $s): string => trim($s['name']), array_values($this->Sources()));
        $count = array_count_values(array_map('mb_strtolower', array_filter($names, static fn (string $n): bool => $n !== '')));
        $double = array_unique(array_filter($names, static fn (string $n): bool => ($count[mb_strtolower($n)] ?? 0) > 1));
        $r = [];
        if (in_array('', $names, true)) {
            $r[] = 'Mindestens ein aktiver Kalender hat keinen Namen. Eine Schaltregel kann ihn nicht gezielt auswählen.';
        }
        if ($double) {
            $r[] = 'Mehrere aktive Kalender haben denselben Namen: ' . implode(', ', $double) . '. Eine Schaltregel kann sie nicht unterscheiden.';
        }
        return $r ? implode(' ', $r) . ' Bitte jedem Kalender und jeder .ics-Datei einen eigenen Namen geben.' : '';
    }

    /** Hinweis auf Kalender, die mehrfach eingetragen sind. Nennt nur Namen, nie die geheime Adresse. */
    private function DoubleWarning(): string
    {
        $same = [];
        $google = [];
        foreach (['Calendars' => 'URL', 'Files' => 'Data'] as $property => $field) {
            foreach ($this->Rows($property) as $row) {
                $data = trim((string) ($row[$field] ?? ''));
                if (!($row['Active'] ?? true) || $data === '') {
                    continue;
                }
                $name = trim((string) ($row['Name'] ?? '')) ?: 'Ohne Namen';
                $same[self::SourceKey($property, $data)][] = $name;
                $gid = $field === 'URL' ? mb_strtolower(Google::calendarId($data)) : '';
                if ($gid !== '') {
                    $google[$gid][self::SourceKey($property, $data)] = $name;
                }
            }
        }
        $r = [];
        foreach ($same as $names) {
            if (count($names) > 1) {
                $r[] = 'Dieselbe Adresse oder Datei steht in mehreren Zeilen: ' . implode(', ', $names) . '. Angezeigt wird nur die letzte Zeile mit ihrem Namen und ihrer Farbe (' . end($names) . ').';
            }
        }
        foreach ($google as $names) {
            if (count($names) > 1) {
                $r[] = 'Derselbe Google-Kalender ist mit verschiedenen Adressen eingetragen: ' . implode(', ', $names) . '. Seine Termine erscheinen dadurch mehrfach.';
            }
        }
        return $r ? implode(' ', $r) . ' Bitte die überzählige Zeile löschen oder ihre Adresse berichtigen.' : '';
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
                $r[self::SourceKey($property, $data)] = [
                    'name'  => (string) ($row['Name'] ?? ''),
                    'file'  => $field === 'Data',
                    'gid'   => $field === 'URL' ? Google::calendarId($data) : '',
                    'data'  => $data,
                    // Fehlt eine Freigabe, gilt sie als nicht erteilt
                    'insecure' => (bool) ($row['Insecure'] ?? false),
                    'busy'     => (bool) ($row['Busy'] ?? false),
                    'side'     => $field === 'URL' && ($row['Side'] ?? false),
                    'notnext'  => (bool) ($row['NotNext'] ?? false),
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
            if ($line['State'] === 'OK' && !empty($cache['cals'][$key]['api'])) {
                $line['State'] = 'OK, Termine änderbar';
            } elseif ($line['State'] === 'OK' && ($cache['cals'][$key]['note'] ?? '') !== '') {
                $line['State'] = 'Wird nur gelesen. ' . $cache['cals'][$key]['note'];
            }
            if (!$source['file'] && $source['insecure'] && self::IsPlainHttp($source['data']) && $line['rowColor'] === '') {
                $line['State'] .= ', aber unverschlüsselt. Bitte auf https:// umstellen';
                $line['rowColor'] = '#FFE9A8';
            }
            $r[] = $line;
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
            ['LastReminder', 'Letzte Erinnerung', 3, $value('bell'), $this->ReadPropertyBoolean('ReminderEnabled')],
            ['NextBridge', 'Nächster Brückentag', 3, $value('bridge'), true],
            ['NextBridgeDays', 'Tage bis Brückentag', 1, $value('bridge', ' Tage'), true]
        ];
        foreach ($list as $i => [$ident, $name, $type, $presentation, $keep]) {
            $this->MaintainVariable($ident, $name, $type, $presentation, ($i + 1) * 10, $keep);
        }
    }
}
