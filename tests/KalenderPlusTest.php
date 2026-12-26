<?php

declare(strict_types=1);

// Aufruf: SYMCON_STUBS=/pfad/zu/SymconStubs phpunit tests
$stubs = getenv('SYMCON_STUBS') ?: __DIR__ . '/stubs';
include_once $stubs . '/autoload.php';
include_once $stubs . '/Validator.php';
include_once __DIR__ . '/../KalenderPlus/module.php';

use KalenderPlus\Holidays;
use KalenderPlus\ICS;

class KalenderPlusTest extends TestCaseSymconValidation
{
    private int $id;

    protected function setUp(): void
    {
        date_default_timezone_set('Europe/Berlin');
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        $module = json_decode(file_get_contents(__DIR__ . '/../KalenderPlus/module.json'), true);
        $this->id = IPS_CreateInstance($module['id']);
        IPS_SetProperty($this->id, 'SchoolDE', true);
    }

    public function testValidate(): void
    {
        $this->validateLibrary(__DIR__ . '/..');
        $this->validateModule(__DIR__ . '/../KalenderPlus');
    }

    public function testFormMatchesProperties(): void
    {
        $config = json_decode(IPS_GetConfiguration($this->id), true);
        $form = json_decode(IPS_GetConfigurationForm($this->id), true);
        $names = [];
        $walk = static function (array $items) use (&$walk, &$names): void
        {
            foreach ($items as $i) {
                if (isset($i['name'])) {
                    $names[] = $i['name'];
                }
                $walk($i['items'] ?? []);
            }
        };
        $walk($form['elements']);
        sort($names);
        $keys = array_keys($config);
        sort($keys);
        $this->assertSame($keys, $names);
    }

    public function testRheinlandPfalz2026(): void
    {
        IPS_ApplyChanges($this->id);
        $this->assertTrue(PKAL_IsHoliday($this->id, '2026-06-04', 'DE'));  // Fronleichnam
        $this->assertTrue(PKAL_IsHoliday($this->id, '2026-11-01', 'DE'));  // Allerheiligen
        $this->assertFalse(PKAL_IsHoliday($this->id, '2026-10-31', 'DE')); // Reformationstag gilt hier nicht
        $this->assertTrue(PKAL_IsHoliday($this->id, '2026-04-13', 'TH'));
        $this->assertTrue(PKAL_IsWorkday($this->id, '2026-04-13'));        // Songkran mindert deutsche Arbeitstage nicht
        $this->assertTrue(PKAL_IsSchoolHoliday($this->id, '2026-07-15'));
        $this->assertFalse(PKAL_IsSchoolHoliday($this->id, '2026-09-15'));
        $this->assertSame(19, PKAL_GetWorkdays($this->id, 2026, 5) + 1);   // 21 Werktage minus 1.5., 14.5., 25.5.
    }

    public function testCountriesCanBeSwitchedOff(): void
    {
        IPS_SetProperty($this->id, 'EnableTH', false);
        IPS_ApplyChanges($this->id);
        $this->assertFalse(PKAL_IsHoliday($this->id, '2026-04-13', ''));
        $this->assertFalse(@IPS_GetObjectIDByIdent('HolidayTH', $this->id));
        $this->assertTrue(PKAL_IsHoliday($this->id, '2026-10-03', ''));
        IPS_SetProperty($this->id, 'EnableTH', true);
        IPS_SetProperty($this->id, 'EnableDE', false);
        IPS_ApplyChanges($this->id);
        $this->assertFalse(PKAL_IsHoliday($this->id, '2026-10-03', ''));
        $this->assertFalse(PKAL_IsSchoolHoliday($this->id, '2026-07-15'));
        $this->assertTrue(PKAL_IsHoliday($this->id, '2026-04-13', ''));
    }

    public function testVariables(): void
    {
        IPS_ApplyChanges($this->id);
        $get = fn (string $i) => GetValue(IPS_GetObjectIDByIdent($i, $this->id));
        $this->assertSame((int) date('W'), $get('Week'));
        $this->assertSame((int) date('z') + 1, $get('DayOfYear'));
        $this->assertSame((int) date('t'), $get('DaysInMonth'));
        $this->assertSame(102, IPS_GetInstance($this->id)['InstanceStatus']);
    }

    public function testPeople(): void
    {
        IPS_SetProperty($this->id, 'Birthdays', json_encode([['Name' => 'Anna', 'Date' => '29.02.1984'], ['Name' => 'Ben', 'Date' => '5.3.']]));
        IPS_SetProperty($this->id, 'Memorials', json_encode([['Name' => 'Opa', 'Date' => '01.03.2001']]));
        IPS_ApplyChanges($this->id);
        $titles = array_column(json_decode(PKAL_GetEvents($this->id, '2027-02-28', '2027-03-05'), true), 'title');
        $this->assertContains('Anna (43. Geburtstag)', $titles);
        $this->assertContains('Opa (26. Todestag)', $titles);
        $this->assertContains('Ben', $titles);
        IPS_SetProperty($this->id, 'Birthdays', json_encode([['Name' => 'X', 'Date' => '31.02.1984']]));
        IPS_ApplyChanges($this->id);
        $this->assertSame(202, IPS_GetInstance($this->id)['InstanceStatus']);
    }

    public function testPresence(): void
    {
        $var = IPS_CreateVariable(0);
        SetValue($var, true);
        $today = date('d.m.Y');
        IPS_SetProperty($this->id, 'PresenceEnabled', true);
        IPS_SetProperty($this->id, 'PresenceVariable', $var);
        IPS_ApplyChanges($this->id);
        $this->assertTrue(GetValue($var));
        IPS_SetProperty($this->id, 'Vacations', json_encode([['Name' => 'Urlaub', 'From' => $today, 'To' => $today]]));
        IPS_ApplyChanges($this->id);
        $this->assertFalse(GetValue($var), 'Im Urlaub nicht anwesend');
        SetValue($var, true);
        PKAL_Update($this->id);
        $this->assertTrue(GetValue($var), 'Manuelle Änderung bleibt bestehen');
        SetValue($var, false);
        IPS_SetProperty($this->id, 'Vacations', '[]');
        IPS_ApplyChanges($this->id);
        $this->assertTrue(GetValue($var), 'Nach dem Urlaub wieder anwesend');

        // Umgekehrte Logik für Abwesenheitsvariablen
        IPS_SetProperty($this->id, 'PresenceValue', 1);
        IPS_SetProperty($this->id, 'PresenceReset', false);
        IPS_ApplyChanges($this->id);
        SetValue($var, false);
        $v = PKAL_AddVacation($this->id, '', date('Y-m-d'), date('Y-m-d'));
        $this->assertTrue(GetValue($var));
        $this->assertTrue(PKAL_DeleteVacation($this->id, $v));
        $this->assertTrue(GetValue($var), 'Ohne Zurücksetzen bleibt der Wert');

        IPS_SetProperty($this->id, 'PresenceVariable', 0);
        IPS_ApplyChanges($this->id);
        $this->assertSame(203, IPS_GetInstance($this->id)['InstanceStatus']);
    }

    public function testTile(): void
    {
        IPS_ApplyChanges($this->id);
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $module->RequestAction('AddVacation', json_encode(['name' => '</script><b>x', 'from' => date('Y-m-d'), 'to' => date('Y-m-d')]));
        $html = $module->GetVisualizationTile();
        $this->assertSame(2, substr_count($html, '</script>'), 'Fremde Texte dürfen das Skript nicht beenden');
        $this->assertFalse(PKAL_IsWorkday($this->id, date('Y-m-d')));
        IPS_SetProperty($this->id, 'DefaultView', 'year');
        IPS_ApplyChanges($this->id);
        $this->assertStringContainsString('\\u0022view\\u0022:\\u0022year\\u0022', $module->GetVisualizationTile());
        IPS_SetProperty($this->id, 'TileEdit', false);
        IPS_ApplyChanges($this->id);
        $this->expectException(Exception::class);
        $module->RequestAction('AddVacation', '{}');
    }

    public function testSeveralCalendarsAndFile(): void
    {
        $dir = sys_get_temp_dir() . '/pkal' . getmypid();
        mkdir($dir);
        $y = (int) date('Y') + 1;
        $ics = static fn (string $body): string => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n$body\r\nEND:VCALENDAR\r\n";
        file_put_contents("$dir/a.ics", $ics("BEGIN:VEVENT\r\nUID:a\r\nDTSTART:{$y}0610T080000Z\r\nDTEND:{$y}0610T090000Z\r\nSUMMARY:Zahnarzt\\, Dr.\r\n  M\xC3\xBCller\r\nBEGIN:VALARM\r\nSUMMARY:falsch\r\nEND:VALARM\r\nEND:VEVENT"));
        file_put_contents("$dir/b.ics", $ics("BEGIN:VEVENT\r\nUID:b\r\nDTSTART;VALUE=DATE:{$y}0810\r\nDTEND;VALUE=DATE:{$y}0815\r\nSUMMARY:Phuket\r\nEND:VEVENT"));
        $port = random_int(20000, 40000);
        $p = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $dir], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        usleep(500000);
        try {
            $row = static fn (string $n, string $u, string $c): array => ['Active' => true, 'Name' => $n, 'URL' => $u, 'Category' => $c, 'Color' => 255];
            $rows = [$row('Familie', "http://127.0.0.1:$port/a.ics", 'event'), $row('Arbeit', "http://127.0.0.1:$port/b.ics", 'vacation')];
            IPS_SetProperty($this->id, 'Calendars', json_encode($rows));
            IPS_SetProperty($this->id, 'Files', json_encode([['Active' => true, 'Name' => 'Datei', 'Category' => 'event', 'Color' => 255,
                'Data' => base64_encode($ics("BEGIN:VEVENT\r\nUID:c\r\nDTSTART;VALUE=DATE:{$y}0610\r\nSUMMARY:Aus Datei\r\nEND:VEVENT"))]]));
            IPS_SetProperty($this->id, 'SchoolDE', false);
            IPS_ApplyChanges($this->id);
            $this->assertTrue(PKAL_Synchronize($this->id));
            $events = array_column(json_decode(PKAL_GetEvents($this->id, "$y-06-10", "$y-06-10"), true), null, 'title');
            $this->assertSame('10:00', $events['Zahnarzt, Dr. Müller']['time']);
            $this->assertArrayHasKey('Aus Datei', $events);
            $this->assertTrue(PKAL_IsVacation($this->id, "$y-08-14"));
            $this->assertFalse(PKAL_IsVacation($this->id, "$y-08-15"));

            // Bei einem Ausfall bleiben die letzten Termine erhalten und der Status zeigt den Fehler
            unlink("$dir/a.ics");
            $this->assertFalse(PKAL_Synchronize($this->id));
            $this->assertStringContainsString('Zahnarzt', PKAL_GetEvents($this->id, "$y-06-10", "$y-06-10"));
            $this->assertSame(201, IPS_GetInstance($this->id)['InstanceStatus']);
        } finally {
            proc_terminate($p);
            array_map('unlink', glob("$dir/*"));
            rmdir($dir);
        }
    }

    public function testIcsDetails(): void
    {
        $tz = new DateTimeZone('Europe/Berlin');
        $run = static fn (string $e): array => ICS::expand("BEGIN:VCALENDAR\r\n$e\r\nEND:VCALENDAR", strtotime('2026-01-01'), strtotime('2027-01-01'), $tz);
        // Serie über die Zeitumstellung, mit Ausfall, Verschiebung und Outlook-Zeitzone
        $r = $run("BEGIN:VEVENT\nUID:1\nDTSTART;TZID=\"W. Europe Standard Time\":20260320T090000\nDURATION:PT1H\nRRULE:FREQ=WEEKLY;COUNT=4\nEXDATE;TZID=Europe/Berlin:20260327T090000\nSUMMARY:S\nEND:VEVENT\n"
            . "BEGIN:VEVENT\nUID:1\nRECURRENCE-ID;TZID=Europe/Berlin:20260403T090000\nDTSTART;TZID=Europe/Berlin:20260404T110000\nDTEND;TZID=Europe/Berlin:20260404T120000\nSUMMARY:S neu\nEND:VEVENT");
        $this->assertSame(['20.03. 09:00 S', '04.04. 11:00 S neu', '10.04. 09:00 S'], array_map(static fn (array $e): string => date('d.m. H:i ', $e['s']) . $e['t'], $r));
        // Mehrtägiger Jahrestermin
        $r = $run("BEGIN:VEVENT\nUID:2\nDTSTART;VALUE=DATE:20101230\nDTEND;VALUE=DATE:20110103\nRRULE:FREQ=YEARLY\nSUMMARY:J\nEND:VEVENT");
        $this->assertSame([['2025-12-30', '2026-01-02'], ['2026-12-30', '2027-01-02']], array_map(static fn (array $e): array => [$e['s'], $e['e']], $r));
        // Abgesagte und defekte Einträge
        $this->assertSame([], $run("BEGIN:VEVENT\nUID:3\nSTATUS:CANCELLED\nDTSTART:20260101T100000\nEND:VEVENT\nBEGIN:VEVENT\nSUMMARY:ohne Start\nEND:VEVENT\nBEGIN:VEVENT\nDTSTART:20261399\nEND:VEVENT"));
    }

    public function testYearAndMinutes(): void
    {
        $ics = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:n\r\nDTSTART:20270610T200000Z\r\nDTEND:20270611T010000Z\r\nSUMMARY:Nachtschicht\r\nEND:VEVENT\r\nBEGIN:VEVENT\r\nUID:m\r\nDTSTART:20270612T200000Z\r\nDTEND:20270612T220000Z\r\nSUMMARY:Bis Mitternacht\r\nEND:VEVENT\r\nEND:VCALENDAR";
        IPS_SetProperty($this->id, 'Files', json_encode([['Active' => true, 'Name' => 'x', 'Category' => 'event', 'Color' => 1, 'Data' => base64_encode($ics)]]));
        IPS_ApplyChanges($this->id);
        PKAL_Synchronize($this->id);
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $call = static fn (string $name, mixed $arg): array => (new ReflectionMethod($module, $name))->invoke($module, $arg);
        $minutes = [];
        foreach ($call('MonthPayload', '2027-06')['days'] as $day) {
            foreach ($day['e'] as $e) {
                if (isset($e['m'])) {
                    $minutes[$day['d']] = $e['m'];
                }
            }
        }
        $this->assertSame(['2027-06-10' => [1320, 1440], '2027-06-11' => [0, 180], '2027-06-12' => [1320, 1440]], $minutes);
        $year = $call('YearPayload', 2028);
        $this->assertCount(366, $year['days']);
        $this->assertSame(array_sum(array_map(fn (int $m): int => PKAL_GetWorkdays($this->id, 2028, $m), range(1, 12))), $year['stats']['work']);
    }

    public function testThailandSubstitutes2027(): void
    {
        $subs = array_keys(array_filter(Holidays::thailand(2027), static fn (array $n): bool => str_starts_with($n[0], 'Ersatz')));
        $this->assertSame(['2027-02-22', '2027-05-03', '2027-07-20', '2027-10-25', '2027-12-06'], $subs);
    }
}
