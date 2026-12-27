<?php

declare(strict_types=1);

// Aufruf: SYMCON_STUBS=/pfad/zu/SymconStubs phpunit tests
$stubs = getenv('SYMCON_STUBS') ?: __DIR__ . '/stubs';
include_once $stubs . '/autoload.php';
include_once $stubs . '/Validator.php';
include_once __DIR__ . '/../KalenderPlus/module.php';

use KalenderPlus\Google;
use KalenderPlus\Holidays;
use KalenderPlus\ICS;
use KalenderPlus\Planner;

class KalenderPlusTest extends TestCaseSymconValidation
{
    private int $id;

    protected function setUp(): void
    {
        date_default_timezone_set('Europe/Berlin');
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(getenv('SYMCON_STUBS') . '/CoreStubs/library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        $module = json_decode(file_get_contents(__DIR__ . '/../KalenderPlus/module.json'), true);
        $this->id = IPS_CreateInstance($module['id']);
        IPS_SetProperty($this->id, 'SchoolDE', true);
        IPS_SetProperty($this->id, 'TileEdit', true);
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
                if (isset($i['name']) && $i['type'] !== 'Label') {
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

    public function testAwayVariable(): void
    {
        $away = fn (): bool => GetValue(IPS_GetObjectIDByIdent('Away', $this->id));
        $today = date('Y-m-d');
        IPS_ApplyChanges($this->id);
        $this->assertFalse($away());
        $id = PKAL_AddVacation($this->id, 'Reise', $today, $today);
        $this->assertFalse($away(), 'Nur auf ausdrücklichen Wunsch');
        $this->assertTrue(PKAL_IsVacation($this->id, ''));
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $module->RequestAction('SaveEntry', json_encode(['id' => $id, 'cat' => 'vacation', 'title' => 'Reise', 'from' => $today, 'to' => $today, 'home' => false]));
        $this->assertTrue($away());
        $this->assertTrue(json_decode(PKAL_GetDayInfo($this->id, ''), true)['away']);
        PKAL_DeleteEntry($this->id, $id);
        $this->assertFalse($away(), 'Nach dem Urlaub');
        $tomorrow = date('Y-m-d', strtotime('tomorrow'));
        $module->RequestAction('SaveEntry', json_encode(['cat' => 'vacation', 'title' => 'Später', 'from' => $tomorrow, 'to' => $tomorrow, 'home' => false]));
        $this->assertFalse($away(), 'Erst ab dem ersten Urlaubstag');
    }

    public function testTile(): void
    {
        IPS_ApplyChanges($this->id);
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $module->RequestAction('SaveEntry', json_encode(['cat' => 'vacation', 'title' => '</script><b>x', 'from' => date('Y-m-d'), 'to' => date('Y-m-d')]));
        $html = $module->GetVisualizationTile();
        $this->assertSame(2, substr_count($html, '</script>'), 'Fremde Texte dürfen das Skript nicht beenden');
        $this->assertFalse(PKAL_IsWorkday($this->id, date('Y-m-d')));
        IPS_SetProperty($this->id, 'DefaultView', 'year');
        IPS_ApplyChanges($this->id);
        $this->assertStringContainsString('\\u0022view\\u0022:\\u0022year\\u0022', $module->GetVisualizationTile());
        IPS_SetProperty($this->id, 'TileEdit', false);
        IPS_ApplyChanges($this->id);
        $this->expectException(Exception::class);
        $module->RequestAction('SaveEntry', json_encode(['cat' => 'event', 'from' => date('Y-m-d'), 'to' => date('Y-m-d')]));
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
            $row = static fn (string $n, string $u, string $c): array => ['Active' => true, 'Name' => $n, 'URL' => $u, 'Category' => $c, 'Color' => 255, 'Insecure' => true];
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

    public function testOversizedCalendars(): void
    {
        $run = static fn (string $lines): int => count(ICS::expand("BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:1\nDTSTART:20260101T100000Z\n$lines\nSUMMARY:x\nEND:VEVENT\nEND:VCALENDAR", strtotime('2026-01-01'), strtotime('2029-01-01'), new DateTimeZone('Europe/Berlin')));
        $start = microtime(true);
        $this->assertSame(1, $run('RRULE:FREQ=MONTHLY;COUNT=99999;BYDAY=' . str_repeat('MO,', 200000) . 'MO'));
        $this->assertSame(1, $run('RRULE:FREQ=DAILY;BYSETPOS=' . str_repeat('1,', 500000) . '1'));
        $this->assertSame(1, $run('DURATION:P99999999999999999999D'));
        $this->assertSame(1, $run('RRULE:FREQ=DAILY;INTERVAL=9223372036854775807'));
        $this->assertSame(2, $run('RDATE:' . str_repeat('20270101,', 300000) . '20270101'));
        $this->assertSame(1, $run(str_repeat('X;a=' . str_repeat(',', 60) . "\"\n", 200)));
        $this->assertLessThan(5, microtime(true) - $start);
    }

    public function testReminderTimes(): void
    {
        $at = static fn (...$a): string => date('Y-m-d H:i', Planner::reminderAt(...$a));
        $day = 1440;
        $this->assertSame('2027-03-07 09:00', $at('2027-03-10', null, 3, 'days', 540, 420, 1320));
        $this->assertSame('2027-03-10 09:30', $at('2027-03-10', 600, 30, 'minutes', 0, 420, 1320));
        // Ruhezeit: danach, oder bei frühen Terminen am Vorabend
        $this->assertSame('2027-03-10 07:00', $at('2027-03-10', 540, 4, 'hours', 0, 420, 1320));
        $this->assertSame('2027-03-09 22:00', $at('2027-03-10', 360, 30, 'minutes', 0, 420, 1320));
        $this->assertSame('2027-03-10 05:30', $at('2027-03-10', 360, 30, 'minutes', 0, 0, $day));
        // Zeitumstellung am 28.03.2027
        $this->assertSame('2027-03-27 18:00', $at('2027-03-28', null, 1, 'days', 1080, 0, $day));
        $this->assertSame('2027-03-28 09:30', $at('2027-03-28', 600, 30, 'minutes', 0, 0, $day));
        // Sendezeitraum über Mitternacht
        $this->assertSame('2027-03-10 20:00', $at('2027-03-11', 600, 20, 'hours', 0, 1200, 360));
    }

    public function testOccurrences(): void
    {
        $this->assertSame(['2027-01-11', '2027-01-25'], Planner::occurrences('2026-12-28', '2026-12-28', '2week', '', '2027-01-05', '2027-02-05'));
        $this->assertSame(['2027-01-31', '2027-03-31'], Planner::occurrences('2026-12-31', '2026-12-31', 'month', '', '2027-01-01', '2027-04-15'));
        $this->assertSame(['2028-02-29'], Planner::occurrences('2024-02-29', '2024-02-29', 'year', '', '2025-01-01', '2031-01-01'));
        $this->assertSame(['2026-12-30'], Planner::occurrences('2026-12-30', '2027-01-02', '', '', '2027-01-01', '2027-01-31'));
        $this->assertSame(['2027-01-04'], Planner::occurrences('2027-01-04', '2027-01-04', 'week', '2027-01-10', '2027-01-01', '2027-12-31'));
    }

    public function testBridgesAndBalance(): void
    {
        IPS_SetProperty($this->id, 'VacationDays', 28.5);
        IPS_SetProperty($this->id, 'VacationAdjust', json_encode([['Year' => 2027, 'Days' => 3]]));
        IPS_ApplyChanges($this->id);
        $bridges = array_column(json_decode(PKAL_GetBridgeDays($this->id, 2027), true), null, 'from');
        $this->assertSame([1, '2027-05-06', '2027-05-09', 4], [$bridges['2027-05-07']['need'], $bridges['2027-05-07']['start'], $bridges['2027-05-07']['end'], $bridges['2027-05-07']['total']]);
        $this->assertSame(10, $bridges['2027-03-22']['total']);
        $id = PKAL_AddVacation($this->id, 'Brücke', '2027-05-06', '2027-05-09');
        $balance = json_decode(PKAL_GetVacationBalance($this->id, 2027), true);
        $this->assertEquals(['total' => 31.5, 'taken' => 0, 'planned' => 1, 'left' => 30.5], $balance);
        $this->assertNotContains('2027-05-07', array_column(json_decode(PKAL_GetBridgeDays($this->id, 2027), true), 'from'));
        $this->assertTrue(PKAL_DeleteEntry($this->id, $id));
    }

    public function testVacationAtHome(): void
    {
        $today = date('d.m.Y');
        IPS_SetProperty($this->id, 'Vacations', json_encode([['Name' => 'Balkon', 'From' => $today, 'To' => $today, 'Away' => false]]));
        IPS_ApplyChanges($this->id);
        $this->assertTrue(PKAL_IsVacation($this->id, ''));
        $this->assertFalse(GetValue(IPS_GetObjectIDByIdent('Away', $this->id)));
        IPS_SetProperty($this->id, 'Vacations', json_encode([['Name' => 'Neu', 'From' => $today, 'To' => $today, 'Away' => true]]));
        IPS_ApplyChanges($this->id);
        $this->assertTrue(GetValue(IPS_GetObjectIDByIdent('Away', $this->id)), 'Mit Haken');
    }

    public function testReminders(): void
    {
        $visu = IPS_CreateInstance('{B5B875BB-9B76-45FD-4E67-2607E45B3AC4}');
        $sent = fn (): int => IPS\InstanceManager::getInstanceInterface($visu)->PostNotificationEx('', '', '', '', 0);
        $rule = static fn (string $cat, int $n, string $unit): array => ['Active' => true, 'Category' => $cat, 'Text' => '', 'Amount' => $n, 'Unit' => $unit, 'Time' => '00:00'];
        IPS_SetProperty($this->id, 'EnableDE', false);
        IPS_SetProperty($this->id, 'EnableTH', false);
        IPS_SetProperty($this->id, 'ReminderFrom', '00:00');
        IPS_SetProperty($this->id, 'ReminderTo', '24:00');
        IPS_SetProperty($this->id, 'ReminderTargets', json_encode([['Active' => true, 'Instance' => $visu, 'Sound' => 'bell']]));
        IPS_SetProperty($this->id, 'Reminders', json_encode([$rule('waste', 1, 'days')]));
        IPS_SetProperty($this->id, 'ReminderEnabled', true);
        $tomorrow = date('Ymd', strtotime('tomorrow'));
        $file = static fn (string $uid): array => ['Active' => true, 'Name' => 'Müll', 'Category' => 'waste', 'Color' => 1,
            'Data' => base64_encode("BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:$uid\r\nDTSTART;VALUE=DATE:$tomorrow\r\nSUMMARY:$uid\r\nEND:VEVENT\r\nEND:VCALENDAR")];
        IPS_ApplyChanges($this->id);
        $this->assertSame(1, $sent());
        IPS_SetProperty($this->id, 'Files', json_encode([$file('Biotonne'), $file('Papier')]));
        IPS_ApplyChanges($this->id);
        PKAL_Synchronize($this->id);
        $this->assertSame(3, $sent(), 'Zwei fällige Einträge ergeben eine gemeinsame Nachricht');
        PKAL_CheckSchedule($this->id);
        $this->assertSame(4, $sent(), 'Keine doppelte Nachricht');
        $this->assertStringContainsString('Morgen: Biotonne', GetValue(IPS_GetObjectIDByIdent('LastReminder', $this->id)));
        $this->assertStringContainsString('Biotonne', GetValue(IPS_GetObjectIDByIdent('WasteTomorrow', $this->id)));
        IPS_SetProperty($this->id, 'ReminderEnabled', false);
        IPS_SetProperty($this->id, 'Files', json_encode([$file('Restmüll')]));
        IPS_ApplyChanges($this->id);
        PKAL_Synchronize($this->id);
        $this->assertSame(5, $sent(), 'Abgeschaltet wird nichts gesendet');
        IPS_SetProperty($this->id, 'ReminderEnabled', true);
        IPS_SetProperty($this->id, 'Reminders', json_encode([['Time' => '9 Uhr'] + $rule('waste', 1, 'days')]));
        IPS_ApplyChanges($this->id);
        $this->assertSame(204, IPS_GetInstance($this->id)['InstanceStatus']);
    }

    public function testRules(): void
    {
        $heat = IPS_CreateVariable(2);
        $light = IPS_CreateVariable(0);
        $rule = static fn (array $x): string => json_encode([$x + ['Active' => true, 'Text' => 'homeoffice', 'Category' => 'event', 'Source' => '', 'Variable' => $heat, 'ValueOn' => '21,5', 'ValueOff' => '18', 'Lead' => 0, 'DayFrom' => '00:00', 'DayTo' => '24:00']]);
        IPS_SetProperty($this->id, 'RulesEnabled', true);
        IPS_SetProperty($this->id, 'Rules', $rule([]));
        IPS_ApplyChanges($this->id);
        $day = date('Y-m-d');
        $id = PKAL_AddEvent($this->id, 'Homeoffice Büro', $day, $day, '', '');
        $this->assertSame(21.5, GetValue($heat));
        SetValue($heat, 20.0);
        PKAL_CheckSchedule($this->id);
        $this->assertSame(20.0, GetValue($heat), 'Manuelle Änderung bleibt');
        PKAL_DeleteEntry($this->id, $id);
        $this->assertSame(18.0, GetValue($heat));
        // Fremde Kalender schalten nur, wenn sie in der Regel genannt sind
        $ics = 'BEGIN:VCALENDAR' . "\nBEGIN:VEVENT\nUID:f\nDTSTART;VALUE=DATE:" . date('Ymd') . "\nSUMMARY:Homeoffice\nEND:VEVENT\nEND:VCALENDAR";
        IPS_SetProperty($this->id, 'Files', json_encode([['Active' => true, 'Name' => 'Fremd', 'Category' => 'event', 'Color' => 1, 'Data' => base64_encode($ics)]]));
        IPS_ApplyChanges($this->id);
        PKAL_Synchronize($this->id);
        $this->assertSame(18.0, GetValue($heat));
        IPS_SetProperty($this->id, 'Rules', $rule(['Source' => 'fremd']));
        IPS_ApplyChanges($this->id);
        PKAL_CheckSchedule($this->id);
        $this->assertSame(21.5, GetValue($heat));
        IPS_SetProperty($this->id, 'Rules', $rule(['Source' => 'Privat', 'Variable' => $light, 'ValueOn' => 'an', 'ValueOff' => '']));
        IPS_ApplyChanges($this->id);
        PKAL_AddEvent($this->id, 'Homeoffice', $day, $day, '', '');
        $this->assertFalse(GetValue($light));
        IPS_SetProperty($this->id, 'Rules', $rule(['Variable' => $light, 'ValueOn' => 'vielleicht']));
        IPS_ApplyChanges($this->id);
        $this->assertSame(204, IPS_GetInstance($this->id)['InstanceStatus']);
    }

    public function testEntryValidation(): void
    {
        IPS_ApplyChanges($this->id);
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $bad = 0;
        $base = ['cat' => 'event', 'title' => 'x', 'from' => '2027-05-01', 'to' => '2027-05-01'];
        foreach ([['cat' => 'holiday_de'], ['from' => ''], ['to' => '2027-02-30'], ['time' => '25:00'], ['time' => '10:00', 'timeEnd' => '09:00'], ['repeat' => 'day'], ['repeat' => 'week', 'to' => '2027-05-20'], ['id' => 'gibtsnicht']] as $x) {
            try {
                $module->RequestAction('SaveEntry', json_encode($x + $base));
            } catch (Exception $e) {
                $bad++;
            }
        }
        $this->assertSame(8, $bad);
        $module->RequestAction('SaveEntry', json_encode($base + ['time' => '22:00', 'timeEnd' => '23:30', 'repeat' => 'week']));
        $e = json_decode(PKAL_GetEvents($this->id, '2027-05-08', '2027-05-08'), true);
        $this->assertContains('22:00', array_column($e, 'time'));
    }

    public function testMigrationFromTileVacations(): void
    {
        IPS_ApplyChanges($this->id);
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        (new ReflectionMethod($module, 'WriteAttributeString'))->invoke($module, 'TileVacations', json_encode([['id' => '123456789012', 'name' => 'Alt', 'from' => '2027-07-01', 'to' => '2027-07-10']]));
        IPS_ApplyChanges($this->id);
        IPS_ApplyChanges($this->id);
        $this->assertTrue(PKAL_IsVacation($this->id, '2027-07-05'));
        $this->assertTrue(PKAL_DeleteEntry($this->id, 'e123456789012'));
    }

    public function testGoogle(): void
    {
        $dir = sys_get_temp_dir() . '/pkalg' . getmypid();
        mkdir($dir);
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        file_put_contents("$dir/pub", openssl_pkey_get_details($key)['key']);
        $port = random_int(20000, 40000);
        $p = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/fixtures/google.php'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, null, ['MOCK_FILE' => "$dir/db", 'MOCK_PUB' => "$dir/pub"]);
        usleep(400000);
        [$api, $auth] = [Google::$api, Google::$auth];
        Google::$api = "http://127.0.0.1:$port/cal/";
        Google::$auth = "http://127.0.0.1:$port/token";
        $db = static fn (): array => json_decode(file_get_contents("$dir/db"), true);
        $change = static function (callable $f) use ($db, $dir): void
        {
            $x = $db();
            $f($x);
            file_put_contents("$dir/db", json_encode($x));
        };
        $titles = fn (string $d): array => array_column(array_filter(json_decode(PKAL_GetEvents($this->id, $d, $d), true), static fn (array $e): bool => in_array($e['cat'], ['event', 'vacation'], true)), 'title');
        try {
            IPS_SetProperty($this->id, 'SchoolDE', false);
            IPS_SetProperty($this->id, 'GoogleEnabled', true);
            IPS_SetProperty($this->id, 'GoogleCalendar', 'test+x@example.com');
            IPS_SetProperty($this->id, 'GoogleKey', base64_encode(json_encode(['type' => 'service_account', 'client_email' => 'symcon@test.iam.gserviceaccount.com', 'private_key' => $pem])));
            IPS_ApplyChanges($this->id);
            $this->expectOutputRegex('/Verbindung steht/');
            $this->assertTrue(PKAL_TestGoogle($this->id));

            // Anlegen
            $a = PKAL_AddEvent($this->id, 'Zahnarzt', '2027-06-10', '2027-06-10', '10:00', '11:00');
            $b = PKAL_AddVacation($this->id, 'Phuket', '2027-08-02', '2027-08-13');
            PKAL_PushGoogle($this->id);
            $e = $db()['events'];
            $this->assertSame(['dateTime' => '2027-06-10T10:00:00', 'timeZone' => 'Europe/Berlin'], $e["pkal$a"]['start']);
            $this->assertSame(['date' => '2027-08-14'], $e["pkal$b"]['end']);
            $n = count($db()['log']);
            PKAL_PushGoogle($this->id);
            $this->assertCount($n, $db()['log'], 'Ohne Änderung keine Anfrage');

            // Dieselben Termine aus dem iCal-Abo erscheinen nicht doppelt
            $ics = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:pkal$a@google.com\r\nDTSTART:20270610T080000Z\r\nDTEND:20270610T090000Z\r\nSUMMARY:Zahnarzt\r\nEND:VEVENT\r\nEND:VCALENDAR";
            IPS_SetProperty($this->id, 'Files', json_encode([['Active' => true, 'Name' => 'G', 'Category' => 'event', 'Color' => 1, 'Data' => base64_encode($ics)]]));
            IPS_ApplyChanges($this->id);
            $this->assertTrue(PKAL_Synchronize($this->id));
            $this->assertSame(['Zahnarzt'], $titles('2027-06-10'));

            // Änderung in Google kommt zurück
            $change(static function (array &$x) use ($a): void
            {
                $x['events']["pkal$a"] = array_merge($x['events']["pkal$a"], ['summary' => 'Zahnarzt neu', 'updated' => 'x', 'start' => ['dateTime' => '2027-06-11T12:00:00Z'], 'end' => ['dateTime' => '2027-06-11T13:00:00Z']]);
            });
            PKAL_Synchronize($this->id);
            $this->assertSame([], $titles('2027-06-10'));
            $this->assertSame(['Zahnarzt neu'], $titles('2027-06-11'));
            $this->assertStringContainsString('"time":"14:00"', PKAL_GetEvents($this->id, '2027-06-11', '2027-06-11'));

            // Löschen in beide Richtungen
            $change(static function (array &$x) use ($b): void
            {
                $x['events']["pkal$b"]['status'] = 'cancelled';
            });
            PKAL_Synchronize($this->id);
            $this->assertFalse(PKAL_IsVacation($this->id, '2027-08-05'));
            PKAL_DeleteEntry($this->id, $a);
            PKAL_PushGoogle($this->id);
            $this->assertSame('cancelled', $db()['events']["pkal$a"]['status']);
            $this->assertSame([], $titles('2027-06-10'), 'Das veraltete iCal-Abo zeigt den gelöschten Termin nicht weiter an');

            // Serie mit in Google verschobenem Termin
            $module = IPS\InstanceManager::getInstanceInterface($this->id);
            $module->RequestAction('SaveEntry', json_encode(['cat' => 'event', 'title' => 'Chor', 'from' => '2027-09-06', 'to' => '2027-09-06', 'time' => '18:00', 'timeEnd' => '19:00', 'repeat' => 'week', 'until' => '2027-09-20']));
            $module->RequestAction('SaveEntry', json_encode(['cat' => 'event', 'title' => 'Geheim', 'from' => '2027-09-06', 'to' => '2027-09-06', 'google' => false]));
            PKAL_PushGoogle($this->id);
            $series = array_values(array_filter($db()['events'], static fn (array $e): bool => isset($e['recurrence'])));
            $this->assertSame(['RRULE:FREQ=WEEKLY;UNTIL=20270920T215959Z'], $series[0]['recurrence']);
            $this->assertNotContains('Geheim', array_column($db()['events'], 'summary'));
            $one = static fn (string $d): array => ['summary' => 'Chor', 'start' => ['dateTime' => $d . 'T18:00:00+02:00'], 'end' => ['dateTime' => $d . 'T19:00:00+02:00']];
            $change(static function (array &$x) use ($one): void
            {
                $x['instances'] = [$one('2027-09-06'), $one('2027-09-14')];
            });
            PKAL_Synchronize($this->id);
            $this->assertSame([[], ['Chor'], []], [$titles('2027-09-13'), $titles('2027-09-14'), $titles('2027-09-20')]);

            // Fehlendes Schreibrecht: Eintrag bleibt lokal erhalten und wird später übertragen
            $change(static function (array &$x): void
            {
                $x['role'] = 'reader';
            });
            $c = PKAL_AddEvent($this->id, 'Später', '2027-10-05', '2027-10-05', '', '');
            PKAL_PushGoogle($this->id);
            $this->assertSame(206, IPS_GetInstance($this->id)['InstanceStatus']);
            $this->assertSame(['Später'], $titles('2027-10-05'));
            $change(static function (array &$x): void
            {
                $x['role'] = 'writer';
            });
            PKAL_Synchronize($this->id);
            $this->assertArrayHasKey("pkal$c", $db()['events']);
            $this->assertNotSame(206, IPS_GetInstance($this->id)['InstanceStatus']);
        } finally {
            [Google::$api, Google::$auth] = [$api, $auth];
            proc_terminate($p);
            array_map('unlink', glob("$dir/*"));
            rmdir($dir);
        }
    }

    private static function calendar(string ...$events): string
    {
        $r = "BEGIN:VCALENDAR\r\n";
        foreach ($events as $i => $e) {
            $r .= "BEGIN:VEVENT\r\nUID:t$i\r\n$e\r\nEND:VEVENT\r\n";
        }
        return $r . 'END:VCALENDAR';
    }

    private static function fileRow(string $name, string $category, string $ics, array $more = []): array
    {
        return $more + ['Active' => true, 'Name' => $name, 'Category' => $category, 'Color' => 1, 'Data' => base64_encode($ics)];
    }

    private function log(): string
    {
        return implode("\n", array_column(IPS\LogServer::getLogMessages((string) $this->id), 'Message'));
    }

    private function element(string $name): array
    {
        return array_column(json_decode(IPS_GetConfigurationForm($this->id), true)['elements'], null, 'name')[$name];
    }

    public function testCalendarsNeverSetAway(): void
    {
        $ics = self::calendar('DTSTART;VALUE=DATE:' . date('Ymd') . "\r\nSUMMARY:Reise");
        foreach ([[], ['Presence' => true]] as $more) {
            IPS_SetProperty($this->id, 'Files', json_encode([self::fileRow('Familie', 'vacation', $ics, $more)]));
            IPS_ApplyChanges($this->id);
            PKAL_Synchronize($this->id);
            $this->assertTrue(PKAL_IsVacation($this->id, ''));
            $this->assertFalse(GetValue(IPS_GetObjectIDByIdent('Away', $this->id)));
        }
        $this->assertStringNotContainsString('"match"', PKAL_GetEvents($this->id, '', '') . PKAL_GetDayInfo($this->id, ''));
    }

    public function testAwayForPartOfVacation(): void
    {
        IPS_ApplyChanges($this->id);
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $days = function (): array
        {
            $r = [];
            for ($d = '2027-06-28'; $d <= '2027-07-25'; $d = Holidays::addDays($d, 1)) {
                $info = json_decode(PKAL_GetDayInfo($this->id, $d), true);
                $r['vacation'][] = $info['vacation'] ? $d : null;
                $r['away'][] = $info['away'] ? $d : null;
            }
            return array_map(static fn (array $x): array => [count(array_filter($x)), array_values(array_filter($x))[0] ?? '', array_reverse(array_filter($x))[0] ?? ''], $r);
        };
        $entry = ['cat' => 'vacation', 'title' => 'Sommer', 'from' => '2027-07-01', 'to' => '2027-07-21', 'home' => false, 'awayFrom' => '2027-07-08', 'awayTo' => '2027-07-14'];
        $module->RequestAction('SaveEntry', json_encode($entry));
        $expected = ['vacation' => [21, '2027-07-01', '2027-07-21'], 'away' => [7, '2027-07-08', '2027-07-14']];
        $this->assertSame($expected, $days());
        $this->assertSame(15.0, (float) json_decode(PKAL_GetVacationBalance($this->id, 2027), true)['planned'], 'Der ganze Urlaub zählt');
        $plan = (new ReflectionMethod($module, 'PlanPayload'))->invoke($module, 2027);
        $this->assertSame(['2027-07-08', '2027-07-14'], $plan['vacations'][0]['v']);
        foreach ([['awayFrom' => '2027-06-30'], ['awayTo' => '2027-07-22'], ['awayFrom' => '2027-07-15']] as $bad) {
            try {
                $module->RequestAction('SaveEntry', json_encode($bad + $entry));
                $this->fail('Zeitraum außerhalb des Urlaubs');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('innerhalb', $e->getMessage());
            }
        }
        PKAL_DeleteEntry($this->id, json_decode(PKAL_GetEvents($this->id, '2027-07-05', '2027-07-05'), true)[0]['id'] ?? array_column(json_decode(PKAL_GetEvents($this->id, '2027-07-05', '2027-07-05'), true), 'id')[0]);
        $this->assertSame(0, $days()['vacation'][0]);

        // Dasselbe in der Konfiguration
        $row = ['Name' => 'Sommer', 'From' => '01.07.2027', 'To' => '21.07.2027', 'Away' => true, 'AwayFrom' => '8.7.2027', 'AwayTo' => '14.07.2027'];
        IPS_SetProperty($this->id, 'Vacations', json_encode([$row]));
        IPS_ApplyChanges($this->id);
        $this->assertSame($expected, $days());
        IPS_SetProperty($this->id, 'Vacations', json_encode([['Away' => false] + $row]));
        IPS_ApplyChanges($this->id);
        $this->assertSame(0, $days()['away'][0]);
        IPS_SetProperty($this->id, 'Vacations', json_encode([['AwayTo' => '30.07.2027'] + $row]));
        IPS_ApplyChanges($this->id);
        $this->assertSame(202, IPS_GetInstance($this->id)['InstanceStatus']);
    }

    public function testAwayPeriodFollowsVacation(): void
    {
        $e = ['home' => false, 'from' => '2027-07-01', 'to' => '2027-07-21', 'awayFrom' => '2027-07-08', 'awayTo' => '2027-07-14'];
        $this->assertSame(['awayFrom' => '2028-07-08', 'awayTo' => '2028-07-14'], Planner::away($e, '2028-07-01', '2028-07-21'));
        $move = static fn (string $from, string $to): array => array_intersect_key(Planner::moveAway($e, ['from' => $from, 'to' => $to] + $e), ['home' => 1, 'awayFrom' => 1, 'awayTo' => 1]);
        $this->assertEquals(['home' => false, 'awayFrom' => '2027-07-10', 'awayTo' => '2027-07-16'], $move('2027-07-03', '2027-07-23'));
        $this->assertEquals(['home' => false, 'awayFrom' => '2027-07-08', 'awayTo' => ''], $move('2027-07-01', '2027-07-10'));
        $this->assertEquals(['home' => true, 'awayFrom' => '', 'awayTo' => ''], $move('2027-07-01', '2027-07-05'));
    }

    public function testNewInstanceIsStrict(): void
    {
        $id = IPS_CreateInstance(IPS_GetInstance($this->id)['ModuleInfo']['ModuleID']);
        $this->assertFalse(IPS_GetProperty($id, 'TileEdit'));
        IPS_ApplyChanges($id);
        // Beim nächsten Start von Symcon darf eine neue Instanz nicht als alte behandelt werden
        IPS\InstanceManager::migrateInstance($id);
        $this->assertFalse(IPS_GetProperty($id, 'TileEdit'));
    }

    public function testMigrationKeepsBehaviour(): void
    {
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $old = ['configuration' => ['VacationDays' => 28.0,
            'Calendars' => json_encode([['Name' => 'Alt', 'URL' => 'http://nas.local/a.ics', 'Active' => true, 'Category' => 'vacation_home', 'Presence' => true], ['Name' => 'G', 'URL' => 'https://localhost:1/b.ics', 'Active' => true]]),
            'Vacations' => json_encode([['Name' => 'Alt', 'From' => '01.07.2027', 'To' => '02.07.2027'], ['Name' => 'Zu Hause', 'From' => '01.08.2027', 'To' => '02.08.2027', 'Away' => false]]),
            'Files' => json_encode([['Name' => 'F', 'Data' => 'x', 'Color' => 5]])], 'attributes' => ['Entries' => '[]']];
        $new = json_decode($module->Migrate(json_encode($old)), true);
        $c = json_decode($new['configuration']['Calendars'], true);
        $this->assertSame([true, false, 'vacation'], [$c[0]['Insecure'], $c[0]['Busy'], $c[0]['Category']]);
        $this->assertSame([false, false], [$c[1]['Insecure'], $c[1]['Busy']]);
        $this->assertSame('http://nas.local/a.ics', $c[0]['URL']);
        $this->assertArrayNotHasKey('Presence', $c[0]);
        $this->assertSame([true, false], array_column(json_decode($new['configuration']['Vacations'], true), 'Away'), 'Alter Urlaub gilt als verreist');
        $this->assertTrue($new['configuration']['TileEdit']);
        $this->assertSame('[]', $new['attributes']['Entries']);
        $this->assertSame('', $module->Migrate(json_encode($new)), 'Nur einmal');
        $old['configuration']['TileEdit'] = false;
        $this->assertFalse(json_decode($module->Migrate(json_encode($old)), true)['configuration']['TileEdit']);
        $this->assertSame('', $module->Migrate('kaputt'));

        IPS_SetProperty($this->id, 'Calendars', $new['configuration']['Calendars']);
        IPS_ApplyChanges($this->id);
        $this->assertTrue($this->element('InsecureWarning')['visible']);
        $this->assertStringEndsWith('Betroffen: Alt', $this->element('InsecureWarning')['caption']);
    }

    public function testOnlyHttps(): void
    {
        $dir = sys_get_temp_dir() . '/pkalh' . getmypid();
        mkdir($dir);
        file_put_contents("$dir/r.php", '<?php file_put_contents(__DIR__ . "/hits", $_SERVER["REQUEST_URI"] . "\n", FILE_APPEND); if ($_SERVER["REQUEST_URI"] === "/weiter") { header("Location: /ziel"); exit; } echo base64_decode("' . base64_encode(self::calendar("DTSTART:20270610T080000Z\r\nSUMMARY:Lokal")) . '");');
        $port = random_int(20000, 40000);
        $p = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$dir/r.php"], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        usleep(400000);
        try {
            IPS_SetProperty($this->id, 'SchoolDE', false);
            $set = function (array $more) use ($port): bool
            {
                IPS_SetProperty($this->id, 'Calendars', json_encode([$more + ['Active' => true, 'Name' => 'NAS', 'URL' => "http://127.0.0.1:$port/geheim", 'Category' => 'event', 'Color' => 1]]));
                IPS_ApplyChanges($this->id);
                return PKAL_Synchronize($this->id);
            };
            $this->assertFalse($set([]));
            $this->assertFileDoesNotExist("$dir/hits", 'Ohne Freigabe darf keine Anfrage hinausgehen');
            $this->assertStringContainsString('unverschlüsselt', $this->log());
            $this->assertStringNotContainsString('geheim', $this->log());
            $this->assertTrue($set(['Insecure' => true]));
            $this->assertStringContainsString('Lokal', PKAL_GetEvents($this->id, '2027-06-10', '2027-06-10'));

            $module = IPS\InstanceManager::getInstanceInterface($this->id);
            $request = new ReflectionMethod($module, 'Request');
            $this->assertSame(200, $request->invoke($module, 'GET', "http://127.0.0.1:$port/weiter", [], null, 9999, true)[0]);
            unlink("$dir/hits");
            try {
                $request->invoke($module, 'GET', "http://127.0.0.1:$port/weiter", [], null, 9999, false);
                $this->fail('Umleitung auf http muss abgelehnt werden');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('umleitet', $e->getMessage());
            }
            $this->assertSame("/weiter\n", file_get_contents("$dir/hits"));
        } finally {
            proc_terminate($p);
            array_map('unlink', glob("$dir/*"));
            rmdir($dir);
        }
    }

    public function testSharedBudgetForSeries(): void
    {
        IPS_SetProperty($this->id, 'SchoolDE', false);
        $load = function (string $ics): bool
        {
            IPS_SetProperty($this->id, 'Files', json_encode([self::fileRow('Serien', 'event', $ics)]));
            IPS_ApplyChanges($this->id);
            return PKAL_Synchronize($this->id);
        };
        $year = (int) date('Y');
        // Viele gewöhnliche Serien, die schon seit Jahren laufen
        $normal = [];
        for ($i = 0; $i < 60; $i++) {
            $normal[] = 'DTSTART:' . ($year - 10) . "0104T080000Z\r\nDTEND:" . ($year - 10) . "0104T090000Z\r\nRRULE:FREQ=DAILY;COUNT=5000\r\nSUMMARY:Serie $i";
        }
        $this->assertTrue($load(self::calendar(...$normal)));
        $this->assertGreaterThanOrEqual(5, count(json_decode(PKAL_GetEvents($this->id, "$year-06-10", "$year-06-10"), true)), "Termine der Serien sind da");

        // Zu viel für eine Datei: ablehnen, melden, vorherige Termine derselben Adresse behalten
        $heavy = self::calendar(...array_fill(0, 60, "DTSTART:19700101T080000Z\r\nRRULE:FREQ=DAILY;BYMONTH=1;BYMONTHDAY=31;COUNT=9999\r\nSUMMARY:x"));
        $start = microtime(true);
        $this->assertFalse($load($heavy));
        $this->assertLessThan(5, microtime(true) - $start);
        $this->assertStringContainsString('aufwendige Serientermine', $this->log());
        $this->assertSame(201, IPS_GetInstance($this->id)['InstanceStatus']);
    }

    public function testRejectedCalendarKeepsLastEvents(): void
    {
        $dir = sys_get_temp_dir() . '/pkalb' . getmypid();
        mkdir($dir);
        $port = random_int(20000, 40000);
        $p = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $dir], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        usleep(400000);
        try {
            IPS_SetProperty($this->id, 'SchoolDE', false);
            IPS_SetProperty($this->id, 'Calendars', json_encode([['Active' => true, 'Name' => 'K', 'URL' => "http://127.0.0.1:$port/k.ics", 'Category' => 'event', 'Color' => 1, 'Insecure' => true]]));
            IPS_ApplyChanges($this->id);
            file_put_contents("$dir/k.ics", self::calendar("DTSTART:20270610T080000Z\r\nSUMMARY:Bleibt"));
            $this->assertTrue(PKAL_Synchronize($this->id));
            file_put_contents("$dir/k.ics", self::calendar(...array_fill(0, 60, "DTSTART:19700101T080000Z\r\nRRULE:FREQ=DAILY;BYMONTH=1;BYMONTHDAY=31;COUNT=9999\r\nSUMMARY:x")));
            $this->assertFalse(PKAL_Synchronize($this->id));
            $this->assertStringContainsString('Bleibt', PKAL_GetEvents($this->id, '2027-06-10', '2027-06-10'));
        } finally {
            proc_terminate($p);
            array_map('unlink', glob("$dir/*"));
            rmdir($dir);
        }
    }

    public function testBusyHidesTitleEverywhere(): void
    {
        $day = date('Ymd');
        $row = static fn (string $cat): array => self::fileRow('Privat', $cat, self::calendar("DTSTART;TZID=Europe/Berlin:{$day}T100000\r\nDTEND;TZID=Europe/Berlin:{$day}T110000\r\nSUMMARY:Vertraulich\r\nLOCATION:Klinik\r\nDESCRIPTION:Befund"), ['Busy' => true]);
        $heat = IPS_CreateVariable(0);
        IPS_SetProperty($this->id, 'SchoolDE', false);
        IPS_SetProperty($this->id, 'RulesEnabled', true);
        IPS_SetProperty($this->id, 'Rules', json_encode([['Active' => true, 'Text' => 'vertraulich', 'Category' => 'any', 'Source' => 'Privat', 'Variable' => $heat, 'ValueOn' => 'an', 'ValueOff' => 'aus', 'Lead' => 1440, 'DayFrom' => '00:00', 'DayTo' => '24:00']]));
        IPS_SetProperty($this->id, 'ReminderEnabled', true);
        IPS_SetProperty($this->id, 'ReminderFrom', '00:00');
        IPS_SetProperty($this->id, 'ReminderTo', '24:00');
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $payload = static fn (string $name, mixed $arg): string => json_encode((new ReflectionMethod($module, $name))->invoke($module, $arg), JSON_UNESCAPED_UNICODE);
        foreach (['event', 'birthday', 'memorial', 'waste'] as $cat) {
            $rows = [$row($cat)];
            IPS_SetProperty($this->id, 'Files', json_encode($rows));
            IPS_ApplyChanges($this->id);
            PKAL_Synchronize($this->id);
            $all = PKAL_GetEvents($this->id, '', '') . PKAL_GetDayInfo($this->id, '') . $module->GetVisualizationTile()
                . $payload('MonthPayload', date('Y-m')) . $payload('YearPayload', (int) date('Y')) . $payload('PlanPayload', (int) date('Y')) . $this->log();
            foreach (IPS_GetChildrenIDs($this->id) as $v) {
                $all .= json_encode(GetValue($v), JSON_UNESCAPED_UNICODE);
            }
            foreach (['Vertraulich', 'Klinik', 'Befund'] as $secret) {
                $this->assertStringNotContainsStringIgnoringCase($secret, $all, $cat);
            }
        }
        IPS_SetProperty($this->id, 'Files', json_encode([$row('event')]));
        IPS_ApplyChanges($this->id);
        PKAL_Synchronize($this->id);
        $this->assertStringContainsString('10:00–11:00 Belegt', GetValue(IPS_GetObjectIDByIdent('EventsToday', $this->id)));
        // Erinnerungen zeigen ebenfalls nur "Belegt"
        foreach ((new ReflectionMethod($module, 'PendingReminders'))->invoke($module, strtotime('today 01:00')) as $r) {
            $text = (new ReflectionMethod($module, 'ReminderText'))->invoke($module, $r['entry'], strtotime('today 01:00'));
            $this->assertSame('Heute 10:00: Belegt', $text);
        }
        if (date('H') < 11) {
            $this->assertTrue(GetValue($heat), 'Schaltregeln kennen den Titel weiterhin');
        }
    }
}
