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

    public function testNextBridge(): void
    {
        IPS_ApplyChanges($this->id);
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $next = static fn (string $today): array => (new ReflectionMethod($module, 'NextBridge'))->invoke($module, $today);
        $this->assertSame(['date' => '2027-05-07', 'end' => '2027-05-07', 'days' => 6, 'need' => 1, 'total' => 4], $next('2027-05-01'));
        $this->assertSame(['2027-03-22', '2027-03-25', 4, 10], array_values(array_diff_key($next('2027-01-10'), ['days' => 1])));
        $this->assertSame('2027-05-28', $next('2027-05-19')['date']); // nach Fronleichnam
        $this->assertStringStartsWith('2028', $next('2027-12-30')['date'], 'Über den Jahreswechsel');
        // Schon eingetragener Urlaub ist kein Vorschlag mehr
        PKAL_AddVacation($this->id, 'Frei', '2027-05-07', '2027-05-07');
        $this->assertNotContains('2027-05-07', [$next('2027-05-01')['date'], $next('2027-05-07')['date']]);

        // Ohne Wochenende gibt es keinen Brückentag, die Kachel nennt den Grund
        $get = fn (string $i) => GetValue(IPS_GetObjectIDByIdent($i, $this->id));
        $this->assertGreaterThanOrEqual(0, $get('NextBridgeDays'));
        $this->assertMatchesRegularExpression('/\d Urlaubstage? für \d+ freie Tage$/', $get('NextBridge'));
        IPS_SetProperty($this->id, 'EnableTH', false);
        IPS_SetProperty($this->id, 'Work6', true);
        IPS_SetProperty($this->id, 'Work7', true);
        IPS_ApplyChanges($this->id);
        $this->assertStringContainsString('Samstag und Sonntag', $next('2027-06-01')['why']);
    }

    public function testNextVacationLength(): void
    {
        IPS_ApplyChanges($this->id);
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $map = (new ReflectionMethod($module, 'DayMap'));
        PKAL_AddVacation($this->id, 'Reise', '2027-05-03', '2027-05-16');
        $length = (new ReflectionMethod($module, 'VacationLength'))->invoke($module, $map->invoke($module, '2027-05-03', '2027-05-03'), '2027-05-03', 'vacation');
        $this->assertSame(['end' => '2027-05-16', 'need' => 9], $length); // zehn Werktage ohne Christi Himmelfahrt
        IPS_SetProperty($this->id, 'ShowNext', false);
        IPS_ApplyChanges($this->id);
        $this->assertSame([], (new ReflectionMethod($module, 'MonthPayload'))->invoke($module, date('Y-m'))['next']);
    }

    public function testNextStartsTomorrow(): void
    {
        $rows = static fn (string $name, int $ts): array => ['Name' => $name, 'Date' => date('d.m.', $ts)];
        IPS_SetProperty($this->id, 'SchoolDE', false);
        IPS_SetProperty($this->id, 'Birthdays', json_encode([$rows('Heute', time()), $rows('Bald', strtotime('+10 days'))]));
        $file = self::fileRow('Familie', 'birthday', self::calendar('DTSTART:' . date('Ymd') . "T080000\r\nDTEND:" . date('Ymd') . "T090000\r\nRRULE:FREQ=YEARLY\r\nSUMMARY:Jemand", 'DTSTART;VALUE=DATE:' . date('Ymd', strtotime('+5 days')) . "\r\nSUMMARY:Andere"));
        IPS_SetProperty($this->id, 'Files', json_encode([['Color' => 0x22AA77] + $file]));
        IPS_ApplyChanges($this->id);
        PKAL_Synchronize($this->id);
        PKAL_AddVacation($this->id, 'Ab heute', date('Y-m-d'), date('Y-m-d', strtotime('+2 days')));
        PKAL_AddVacation($this->id, 'Später', date('Y-m-d', strtotime('+20 days')), date('Y-m-d', strtotime('+22 days')));
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $up = (new ReflectionMethod($module, 'MonthPayload'))->invoke($module, date('Y-m'))['up'];
        $this->assertGreaterThan(0, min(array_column($up, 'days')));
        $titles = array_column($up, 'color', 'title');
        $this->assertSame([], array_intersect(['Heute', 'Jemand', 'Ab heute'], array_keys($titles)), 'Heutiges steht nur in der Tagesliste');
        $this->assertSame('#22AA77', $titles['Andere'], 'Farbe des Kalenders');
        $this->assertArrayHasKey('Bald', $titles);
        $this->assertArrayHasKey('Später', $titles);
        // Die Variablen zählen den heutigen Tag weiter mit
        $this->assertSame(0, GetValue(IPS_GetObjectIDByIdent('NextBirthdayDays', $this->id)));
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

    public function testRulesIgnoreCalendarsWithoutName(): void
    {
        $light = IPS_CreateVariable(0);
        $rule = static fn (string $source): string => json_encode([['Active' => true, 'Text' => 'homeoffice', 'Category' => 'event', 'Source' => $source, 'Variable' => $light, 'ValueOn' => 'an', 'ValueOff' => 'aus', 'Lead' => 0, 'DayFrom' => '00:00', 'DayTo' => '24:00']]);
        $file = static fn (string $name, string $uid): array => self::fileRow($name, 'event', self::calendar('DTSTART;VALUE=DATE:' . date('Ymd') . "\r\nSUMMARY:Homeoffice $uid"));
        $warning = function (array $files): string
        {
            IPS_SetProperty($this->id, 'Files', json_encode($files));
            IPS_ApplyChanges($this->id);
            PKAL_Synchronize($this->id);
            $label = array_values(array_filter(json_decode(IPS_GetConfigurationForm($this->id), true)['elements'], static fn (array $e): bool => ($e['name'] ?? '') === 'NameWarning'))[0];
            $this->assertSame($label['caption'] !== '', $label['visible']);
            return $label['caption'];
        };
        IPS_SetProperty($this->id, 'SchoolDE', false);
        IPS_SetProperty($this->id, 'RulesEnabled', true);
        IPS_SetProperty($this->id, 'Rules', $rule(''));
        foreach (['', ' '] as $name) {
            $this->assertStringContainsString('keinen Namen', $warning([$file($name, 'a')]));
            $this->assertFalse(GetValue($light), 'Kalender ohne Namen schaltet nicht');
        }
        $id = PKAL_AddEvent($this->id, 'Homeoffice', date('Y-m-d'), date('Y-m-d'), '', '');
        $this->assertTrue(GetValue($light), 'Eigene Einträge schalten weiter');
        PKAL_DeleteEntry($this->id, $id);
        $this->assertFalse(GetValue($light));

        $this->assertStringContainsString('denselben Namen: Arbeit', $warning([$file('Arbeit', 'a'), $file('arbeit ', 'b')]));
        $this->assertSame('', $warning([$file('Arbeit', 'a'), $file('Privat', 'b')]));
        $this->assertSame('', $warning([$file('Arbeit', 'a'), ['Active' => false] + $file('Arbeit', 'b')]), 'Abgeschaltete Kalender zählen nicht');

        IPS_SetProperty($this->id, 'Rules', $rule('*'));
        $warning([$file('', 'a')]);
        $this->assertTrue(GetValue($light), 'Der Stern lässt weiter alle zu');
    }

    public function testLimitForVeryLongEvents(): void
    {
        IPS_SetProperty($this->id, 'SchoolDE', false);
        $year = (int) date('Y');
        [$from, $to] = [strtotime(($year - 1) . '-01-01'), strtotime(($year + 3) . '-01-01')];
        $long = static fn (int $n, string $type): string => self::calendar(...array_map(static fn (int $i): string => $type === 'day'
            ? 'DTSTART;VALUE=DATE:' . ($year - 5) . "0101\r\nDTEND;VALUE=DATE:" . ($year + 9) . "0101\r\nSUMMARY:Lang $i"
            : 'DTSTART:' . ($year - 5) . "0101T100000Z\r\nDTEND:" . ($year + 9) . "0101T100000Z\r\nSUMMARY:Lang $i", range(1, $n)));
        $load = function (string $ics): bool
        {
            IPS_SetProperty($this->id, 'Files', json_encode([self::fileRow('Lang', 'event', $ics)]));
            IPS_ApplyChanges($this->id);
            return PKAL_Synchronize($this->id);
        };
        // Gewöhnlich: 34 Termine über den ganzen Zeitraum oder 10.000 kurze
        $this->assertTrue($load($long(34, 'day')));
        ICS::checkDays(array_fill(0, 10000, ['a' => 0, 's' => $from + 36000, 'e' => $from + 39600]), $from, $to);

        foreach (['day', 'time'] as $type) {
            $start = microtime(true);
            $this->assertFalse($load($long(3000, $type)));
            $this->assertLessThan(4, microtime(true) - $start);
            $this->assertStringContainsString('Zu viele sehr lange Termine', $this->log());
            $this->assertSame(201, IPS_GetInstance($this->id)['InstanceStatus']);
        }

        // Ein zu großer Zwischenspeicher aus einer älteren Version wird beim nächsten Abruf verworfen
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $cache = new ReflectionMethod($module, 'Cache');
        $x = $cache->invoke($module);
        $key = array_key_first($x['cals']);
        $x['cals'][$key]['ev'] = array_fill(0, 3000, ['a' => 1, 's' => $year . '-01-01', 'e' => $year . '-12-31', 't' => 'Alt']);
        (new ReflectionMethod($module, 'StoreCache'))->invoke($module, $x);
        $this->assertFalse(PKAL_Synchronize($this->id));
        $this->assertSame([], $cache->invoke($module)['cals'][$key]['ev']);
    }

    public function testLimitKeepsLastGoogleEvents(): void
    {
        $day = date('Y-m-d');
        $this->WithGoogle(['eins@group.calendar.google.com' => ['name' => 'Privat', 'role' => 'writer', 'events' => ['a' => self::Timed('a', 'Bleibt', "$day 10:00", "$day 11:00")]]], function (callable $db) use ($day): void
        {
            $this->assertTrue(PKAL_Synchronize($this->id));
            $db(static function (array &$x): void
            {
                for ($i = 0; $i < 100; $i++) {
                    $x['cals']['eins@group.calendar.google.com']['events']["l$i"] = ['id' => "l$i", 'summary' => 'Lang', 'start' => ['date' => '2020-01-01'], 'end' => ['date' => '2040-01-01']];
                }
            });
            $this->assertFalse(PKAL_Synchronize($this->id));
            $this->assertStringContainsString('Zu viele sehr lange Termine', $this->log());
            $this->assertSame(['Bleibt'], array_values(array_intersect(['Bleibt', 'Lang'], array_keys($this->Tile($day)))));
        });
    }

    public function testCalendarSelection(): void
    {
        $day = date('Y-m-d', strtotime('tomorrow'));
        $file = static fn (string $name, string $title): array => self::fileRow($name, 'vacation', self::calendar('DTSTART;VALUE=DATE:' . str_replace('-', '', $day) . "\r\nSUMMARY:$title"));
        IPS_SetProperty($this->id, 'SchoolDE', false);
        IPS_SetProperty($this->id, 'Files', json_encode([$file('Eins', 'A'), $file('', 'B')]));
        IPS_ApplyChanges($this->id);
        PKAL_Synchronize($this->id);
        PKAL_AddVacation($this->id, 'C', $day, $day);
        PKAL_AddEvent($this->id, 'D', $day, $day, '', '');
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $m = json_decode(json_encode((new ReflectionMethod($module, 'MonthPayload'))->invoke($module, substr($day, 0, 7))), true);
        $names = array_column($m['groups'], 'name', 'id');
        $this->assertSame(['Eins', 'Ohne Namen', 'Urlaub', 'Feiertage', 'Eigene Termine', 'Jahreszeiten und besondere Tage'], array_values($names));
        $this->assertStringNotContainsString(sha1($file('Eins', 'A')['Data']), json_encode($m));
        $seen = [];
        foreach ($m['days'] as $d) {
            foreach ($d['e'] as $e) {
                $this->assertArrayHasKey($e['g'], $names, 'Jeder Eintrag lässt sich ausblenden');
                $d['d'] === $day && $seen[$e['t']] = $names[$e['g']];
            }
        }
        $this->assertEquals(['A' => 'Eins', 'B' => 'Ohne Namen', 'C' => 'Urlaub', 'D' => 'Eigene Termine'], array_intersect_key($seen, ['A' => 1, 'B' => 1, 'C' => 1, 'D' => 1]));
        // Zu jedem Kalender der nächste Urlaub, damit einer übrig bleibt, wenn andere ausgeblendet sind
        $this->assertEqualsCanonicalizing(['A', 'B', 'C'], array_column(array_filter($m['up'], static fn (array $u): bool => $u['of'] === 'vacation'), 'title'));
        $year = json_decode(json_encode((new ReflectionMethod($module, 'YearPayload'))->invoke($module, (int) substr($day, 0, 4))), true);
        $this->assertContains(['vacation', array_search('Eins', $names, true), 'A'], $year['days'][$day]['e']);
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

    private static function Timed(string $id, string $title, string $from, string $to, array $more = []): array
    {
        return ['id' => $id, 'summary' => $title, 'organizer' => ['self' => true], 'htmlLink' => 'https://www.google.com/calendar/event?eid=' . $id,
            'start' => ['dateTime' => date(DATE_RFC3339, strtotime($from)), 'timeZone' => 'Europe/Berlin'], 'end' => ['dateTime' => date(DATE_RFC3339, strtotime($to)), 'timeZone' => 'Europe/Berlin']] + $more;
    }

    /** Startet die Google-Nachbildung mit den angegebenen Kalendern und führt den Test aus. */
    private function WithGoogle(array $cals, callable $test): void
    {
        $dir = sys_get_temp_dir() . '/pkalg' . getmypid();
        mkdir($dir);
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        file_put_contents("$dir/pub", openssl_pkey_get_details($key)['key']);
        file_put_contents("$dir/db", json_encode(['cals' => $cals, 'log' => []]));
        $port = random_int(20000, 40000);
        $p = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/fixtures/google.php'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, null, ['MOCK_FILE' => "$dir/db", 'MOCK_PUB' => "$dir/pub"]);
        usleep(400000);
        [$api, $auth] = [Google::$api, Google::$auth];
        Google::$api = "http://127.0.0.1:$port/cal/";
        Google::$auth = "http://127.0.0.1:$port/token";
        $db = static function (?callable $change = null) use ($dir): array
        {
            $x = json_decode(file_get_contents("$dir/db"), true);
            if ($change) {
                $change($x);
                file_put_contents("$dir/db", json_encode($x));
            }
            return $x;
        };
        try {
            IPS_SetProperty($this->id, 'SchoolDE', false);
            IPS_SetProperty($this->id, 'GoogleKey', base64_encode(json_encode(['type' => 'service_account', 'client_email' => 'symcon@test.iam.gserviceaccount.com', 'private_key' => $pem])));
            // Fehlt die Freigabe, liest das Modul die iCal-Adresse. Im Test liegt sie im Zwischenspeicher eines vorherigen Abrufs
            IPS_SetProperty($this->id, 'Calendars', json_encode(array_map(static fn (string $id, array $c): array => ['Active' => true, 'Name' => $c['name'], 'Category' => 'event', 'Color' => 1, 'Busy' => $c['busy'] ?? false,
                'URL' => 'https://calendar.google.com/calendar/ical/' . rawurlencode($id) . '/private-0/basic.ics'], array_keys($cals), $cals)));
            IPS_ApplyChanges($this->id);
            $test($db, $dir);
        } finally {
            [Google::$api, Google::$auth] = [$api, $auth];
            proc_terminate($p);
            array_map('unlink', glob("$dir/*"));
            rmdir($dir);
        }
    }

    /** Einträge eines Tages, so wie sie die Kachel bekommt: Titel => [Eintrag, Angaben aus Google] */
    private function Tile(string $date): array
    {
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $m = json_decode(json_encode((new ReflectionMethod($module, 'MonthPayload'))->invoke($module, substr($date, 0, 7))), true);
        $r = ['cals' => $m['cals']];
        foreach ($m['days'] as $day) {
            foreach ($day['d'] === $date ? $day['e'] : [] as $e) {
                $r[$e['t']] = [$e, $m['ext'][$e['x'] ?? ''] ?? null];
            }
        }
        return $r;
    }

    /** Führt eine Aktion der Kachel aus. Liefert die Fehlermeldung oder einen leeren Text. */
    private function Google(string $action, array $in): string
    {
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        try {
            (new ReflectionMethod($module, 'EditGoogle'))->invoke($module, $in, $action);
        } catch (Throwable $e) {
            return $e->getMessage();
        }
        return '';
    }

    private function Change(string $date, string $title, array $new, string $scope = 'one'): string
    {
        [$e, $ext] = $this->Tile($date)[$title];
        $was = array_diff_key($ext, ['series' => 1, 'link' => 1]);
        return $this->Google('SaveGoogle', ['ref' => $e['x'], 'was' => $was, 'scope' => $scope] + $new + $was);
    }

    public function testMyVacations(): void
    {
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $list = static fn (string $today): array => (new ReflectionMethod($module, 'MyVacations'))->invoke($module, $today);
        $this->assertSame([], $list('2027-01-01'));
        IPS_SetProperty($this->id, 'Vacations', json_encode([
            ['Name' => 'Sommer', 'From' => '28.06.2027', 'To' => '16.07.2027', 'Away' => true],
            ['Name' => 'Alt', 'From' => '01.12.2026', 'To' => '31.12.2026'],
            ['Name' => 'Winter', 'From' => '28.12.2026', 'To' => '08.01.2027']
        ]));
        IPS_SetProperty($this->id, 'Files', json_encode([self::fileRow('Fremd', 'vacation', self::calendar("DTSTART;VALUE=DATE:20270201\r\nSUMMARY:Fremder Urlaub"))]));
        IPS_ApplyChanges($this->id);
        foreach ([['title' => 'Ostern', 'from' => '2027-03-30', 'to' => '2027-04-02'], ['title' => 'Jubiläum', 'from' => '2020-05-03', 'to' => '2020-05-04', 'repeat' => 'year'], ['title' => 'Termin', 'cat' => 'event', 'from' => '2027-02-02', 'to' => '2027-02-02']] as $e) {
            $module->RequestAction('SaveEntry', json_encode($e + ['cat' => 'vacation', 'home' => true]));
        }
        PKAL_Synchronize($this->id);
        $r = $list('2027-01-01');
        // 1. Januar ist Feiertag, 29. März Ostermontag liegt vor dem Urlaub, 3. Mai 2027 ist ein Montag
        // Vor dem Winterurlaub liegt direkt der Urlaub vom Dezember, frei ist damit 1.12. bis 10.1.
        $this->assertSame([['Winter', '2026-12-28', '2027-01-08', 9, 41, false, -4], ['Ostern', '2027-03-30', '2027-04-02', 4, 10, false, 88], ['Jubiläum', '2027-05-03', '2027-05-04', 2, 4, false, 122], ['Sommer', '2027-06-28', '2027-07-16', 15, 23, true, 178]],
            array_map(static fn (array $v): array => [$v['t'], $v['s'], $v['z'], $v['n'], $v['free'], $v['v'], $v['days']], $r));
        $this->assertSame('Ostern', $list('2027-01-09')[0]['t'], 'Vergangener Urlaub entfällt');
    }

    public function testSideList(): void
    {
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $list = static fn (string $today): ?array => (new ReflectionMethod($module, 'SideList'))->invoke($module, $today);
        $this->assertNull($list('2027-06-01'));
        $cals = [
            'a@group.calendar.google.com' => ['name' => 'Liga', 'role' => 'writer', 'events' => [
                'eins' => self::Timed('eins', 'Spiel 2', '2027-06-12 15:00', '2027-06-12 17:00', ['location' => 'Platz 1']),
                'zwei' => self::Timed('zwei', 'Vorbei', '2027-06-01 15:00', '2027-06-01 17:00')]],
            'b@group.calendar.google.com' => ['name' => 'Turniere', 'role' => 'writer', 'events' => [
                'drei' => self::Timed('drei', 'Spiel 1', '2027-06-12 10:00', '2027-06-12 12:00'),
                'vier' => ['id' => 'vier', 'summary' => 'Turnier', 'start' => ['date' => '2027-06-04'], 'end' => ['date' => '2027-06-07']]]],
            'c@group.calendar.google.com' => ['name' => 'Anderer', 'role' => 'writer', 'events' => ['sechs' => self::Timed('sechs', 'Arzt', '2027-06-08 10:00', '2027-06-08 12:00')]]
        ];
        $this->WithGoogle($cals, function () use ($list): void
        {
            PKAL_Synchronize($this->id);
            $this->assertNull($list('2027-06-05'), 'Vorhandene Kalender ohne den Haken');
            $rows = json_decode(IPS_GetProperty($this->id, 'Calendars'), true);
            $rows[0]['Side'] = $rows[1]['Side'] = true;
            IPS_SetProperty($this->id, 'Calendars', json_encode($rows));
            IPS_SetProperty($this->id, 'SideTitle', 'Fußballspiele');
            IPS_ApplyChanges($this->id);
            $r = $list('2027-06-05');
            $this->assertSame('Fußballspiele', $r['title']);
            $this->assertSame([['Turnier', '2027-06-04', '2027-06-06', '', '', -1], ['Spiel 1', '2027-06-12', '2027-06-12', '10:00', '', 7], ['Spiel 2', '2027-06-12', '2027-06-12', '15:00', 'Platz 1', 7]],
                array_map(static fn (array $e): array => [$e['t'], $e['s'], $e['z'], $e['h'], $e['l'], $e['days']], $r['list']));
            $rows[0]['Busy'] = true;
            IPS_SetProperty($this->id, 'Calendars', json_encode($rows));
            IPS_SetProperty($this->id, 'SideTitle', ' ');
            IPS_ApplyChanges($this->id);
            $r = $list('2027-06-10');
            $this->assertSame(['Spiel 1', 'Belegt'], array_column($r['list'], 't'));
            $this->assertSame('', $r['list'][1]['l']);
            $this->assertSame('Ausgewählte Termine', $r['title']);
        });
    }

    public function testSoon(): void
    {
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $list = static fn (string $today): array => array_map(static fn (array $e): array => [$e['title'], $e['date'], $e['h'], $e['days']], (new ReflectionMethod($module, 'Soon'))->invoke($module, $today));
        $files = [
            self::fileRow('Privat', 'event', self::calendar("DTSTART:20270610T080000Z\r\nDTEND:20270610T090000Z\r\nSUMMARY:Arzt")),
            self::fileRow('Training', 'event', self::calendar("DTSTART;TZID=Europe/Berlin:20270601T180000\r\nDTEND;TZID=Europe/Berlin:20270601T190000\r\nRRULE:FREQ=WEEKLY\r\nSUMMARY:Training")),
            self::fileRow('Abfall', 'waste', self::calendar("DTSTART;VALUE=DATE:20270609\r\nSUMMARY:Tonne"))
        ];
        $set = function (array $files): void
        {
            IPS_SetProperty($this->id, 'Files', json_encode($files));
            IPS_ApplyChanges($this->id);
            PKAL_Synchronize($this->id);
        };
        $set($files);
        $module->RequestAction('SaveEntry', json_encode(['cat' => 'event', 'title' => 'Eigener', 'from' => '2027-06-10', 'to' => '2027-06-11']));
        $r = $list('2027-06-08');
        $this->assertSame([['Training', '2027-06-08', '18:00', 0], ['Eigener', '2027-06-10', '', 2], ['Arzt', '2027-06-10', '10:00', 2], ['Training', '2027-06-15', '18:00', 7]], array_slice($r, 0, 4));
        $this->assertCount(10, $r, 'Höchstens acht je Kalender, keine Müllabfuhr');
        $this->assertSame('Training', $list('2027-06-11')[0][0], 'Bereits Begonnenes fehlt');
        $files[1]['NotNext'] = true;
        IPS_SetProperty($this->id, 'Pages', json_encode([['Title' => 'Wichtiges', self::pageKey('f', $files[0]['Data']) => true]]));
        $set($files);
        $this->assertNull((new ReflectionMethod($module, 'SideList'))->invoke($module, '2027-06-08'), 'Seite und Liste rechts sind unabhängig');
        $this->assertSame(['Eigener'], array_column($list('2027-06-08'), 0), 'Kalender mit eigener Seite stehen nicht doppelt');
    }

    public function testPageColors(): void
    {
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $titles = ['Altpapier', 'Bioabfall', 'Restabfall', 'Gelber Sack', 'Grünabfall', 'Sonderabfall', 'Sperrmüll', 'Weihnachtsbäume', 'Altkleider'];
        $ics = "BEGIN:VCALENDAR\n";
        foreach ($titles as $i => $title) {
            $ics .= "BEGIN:VEVENT\nUID:$i\nDTSTART;VALUE=DATE:2027060" . ($i + 1) . "\nSUMMARY:$title\nEND:VEVENT\n";
        }
        $data = base64_encode($ics . 'END:VCALENDAR');
        IPS_SetProperty($this->id, 'Files', json_encode([['Active' => true, 'Name' => 'Müll', 'Category' => 'waste', 'Color' => 0xC26A00, 'Data' => $data]]));
        IPS_SetProperty($this->id, 'Birthdays', json_encode([['Name' => 'Anna', 'Date' => '10.06.']]));
        IPS_SetProperty($this->id, 'Memorials', json_encode([['Name' => 'Hans', 'Date' => '11.06.']]));
        IPS_SetProperty($this->id, 'Pages', json_encode([['Title' => 'Alles', self::pageKey('f', $data) => true, 'k_birthday' => true, 'k_memorial' => true]]));
        IPS_ApplyChanges($this->id);
        PKAL_Synchronize($this->id);
        $colors = fn (): array => array_column((new ReflectionMethod($module, 'PagePayload'))->invoke($module, 0, 2027)['list'], 'f', 't');
        $c = $colors();
        $this->assertSame(['#2E9E4F', '#8B5A2B', '#111111', '#FACC15', '#A3D65C', '#DC2626', '#2563EB', '#22C7D6', '#C26A00'], array_map(static fn (string $t): string => $c[$t], $titles));
        $kinds = array_column((new ReflectionMethod($module, 'PagePayload'))->invoke($module, 0, 2027)['list'], 'k', 't');
        $this->assertSame(['Papier', 'Gelber Sack', 'Geburtstag', 'Todestag'], [$kinds['Altpapier'], $kinds['Gelber Sack'], $kinds['Anna'], $kinds['Hans']], 'Gruppe zum Ausblenden');
        $this->assertArrayNotHasKey('Altkleider', $kinds);
        $this->assertSame(['#DB2777', '#64748B'], [$c['Anna'], $c['Hans']], 'Ohne das Wort im Titel');
        // Überall sonst bleibt die Farbe des Kalenders
        $month = (new ReflectionMethod($module, 'MonthPayload'))->invoke($module, '2027-06');
        $waste = array_filter(array_merge(...array_column($month['days'], 'e')), static fn (array $e): bool => $e['c'] === 'waste');
        $this->assertSame(['#C26A00'], array_values(array_unique(array_column($waste, 'f'))));
        // Die oberste passende Zeile gilt, leere und ungültige Zeilen färben nichts
        IPS_SetProperty($this->id, 'PageColors', json_encode([['Text' => ' , ', 'Color' => 1], ['Text' => 'abfall', 'Color' => -1], ['Text' => 'sack, BIO', 'Color' => 0x0000FF], ['Text' => 'Bioabfall', 'Color' => 2], 'x']));
        IPS_ApplyChanges($this->id);
        $c = $colors();
        $this->assertSame(['#0000FF', '#0000FF', '#C26A00'], [$c['Bioabfall'], $c['Gelber Sack'], $c['Restabfall']]);
        IPS_SetProperty($this->id, 'PageColors', '[]');
        IPS_ApplyChanges($this->id);
        $this->assertSame('#C26A00', $colors()['Bioabfall']);
    }

    public function testPages(): void
    {
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $call = static fn (string $name, mixed ...$args): mixed => (new ReflectionMethod($module, $name))->invoke($module, ...$args);
        $this->assertSame([], $call('PageTabs', '2027-06-08'));
        $files = [
            self::fileRow('Liga', 'event', self::calendar("DTSTART:20270610T080000Z\r\nDTEND:20270610T090000Z\r\nSUMMARY:Spiel 2\r\nLOCATION:Platz 1")),
            self::fileRow('Abfall', 'waste', self::calendar("DTSTART;VALUE=DATE:20270105\r\nRRULE:FREQ=MONTHLY\r\nSUMMARY:Tonne"))
        ];
        IPS_SetProperty($this->id, 'Files', json_encode($files));
        IPS_SetProperty($this->id, 'Birthdays', json_encode([['Name' => 'Ben', 'Date' => '09.01.2015']]));
        IPS_SetProperty($this->id, 'Memorials', json_encode([['Name' => 'Opa', 'Date' => '10.01.2009']]));
        $liga = self::pageKey('f', $files[0]['Data']);
        $waste = self::pageKey('f', $files[1]['Data']);
        IPS_SetProperty($this->id, 'Pages', json_encode([
            ['Title' => 'Fußball', 'Format' => 'list', 'Weeks' => true, 'Card' => true, $liga => true],
            ['Title' => ' ', 'Format' => 'quatsch', 'Weeks' => false, $waste => true, 'k_birthday' => true, 'k_memorial' => false],
            ['Title' => 'Leer', 'Format' => 'plan'], 'kaputt'
        ]));
        IPS_ApplyChanges($this->id);
        PKAL_Synchronize($this->id);
        $tabs = $call('PageTabs', '2027-06-08');
        $this->assertSame([['Fußball', 'list', true, ['Spiel 2']], ['Meine Seite', 'list', false, []], ['Leer', 'plan', true, []]],
            array_map(static fn (array $t): array => [$t['title'], $t['format'], $t['weeks'], array_column($t['next'], 't')], $tabs));
        $plan = $call('PagePayload', 1, 2027);
        $this->assertSame('S1-2027', $plan['id']);
        $this->assertCount(13, $plan['list'], 'Zwölf Abholungen und ein Geburtstag, kein Todestag');
        $this->assertSame(['2027-01-09', 'birthday', 'people'], [$plan['list'][1]['s'], $plan['list'][1]['c'], $plan['list'][1]['g']]);
        $this->assertSame(['S2', true, []], [$call('PagePayload', 2, 0)['id'], $call('PagePayload', 2, 0)['empty'], $call('PagePayload', 2, 0)['list']]);
        // Die Kachel bekommt nur vorhandene Seiten
        foreach (['S0', 'S1-2027'] as $good) {
            $module->RequestAction('Load', $good);
        }
        foreach (['S9', 'S0-9999', 'S-1', "S0\n-2027"] as $bad) {
            $module->RequestAction('Load', $bad);
        }
        // Formular: je Kalender und Eintragsart eine gespeicherte Spalte und ein Haken im Bearbeiten-Fenster
        IPS_SetProperty($this->id, 'Files', json_encode([['Active' => false] + $files[0], $files[1]]));
        IPS_ApplyChanges($this->id);
        $form = json_decode($module->GetConfigurationForm(), true);
        $panel = array_values(array_filter($form['elements'], static fn (array $e): bool => ($e['caption'] ?? '') === 'Eigene Seiten'))[0];
        $list = array_values(array_filter($panel['items'], static fn (array $e): bool => ($e['name'] ?? '') === 'Pages'))[0];
        $columns = array_column($list['columns'], null, 'name');
        $boxes = array_column(array_filter($list['form'], static fn (array $e): bool => isset($e['name'])), 'caption', 'name');
        $this->assertSame(array_keys($columns), array_values(array_intersect(array_keys($columns), array_keys($boxes))));
        $this->assertSame('Abfall', $boxes[$waste]);
        $this->assertSame('Zurzeit abgeschalteter Kalender', $boxes[$liga], 'Auswahl geht nicht verloren');
        $this->assertSame([false, false, 'CheckBox'], [$columns[$waste]['add'], $columns[$waste]['visible'], $columns[$waste]['edit']['type']]);
    }

    public function testBackup(): void
    {
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $secret = 'https://example.org/geheim-123/basic.ics';
        $set = function (array $values): void
        {
            foreach ($values as $name => $value) {
                IPS_SetProperty($this->id, $name, is_array($value) ? json_encode($value) : $value);
            }
            IPS_ApplyChanges($this->id);
        };
        $set(['Calendars' => [['Active' => true, 'Name' => 'Privat', 'URL' => $secret, 'Color' => 5]], 'GoogleKey' => base64_encode('{"private_key":"x"}'), 'VacationDays' => 27.5, 'TileEdit' => true,
            'Birthdays' => [['Name' => 'Ben', 'Date' => '09.01.2015']], 'RulesEnabled' => true, 'Rules' => [['Active' => false, 'Variable' => 0]],
            'Pages' => [['Title' => 'Eins', self::pageKey('u', $secret) => true]], 'ColorVacation' => 0x112233]);
        $module->RequestAction('SaveEntry', json_encode(['cat' => 'vacation', 'title' => 'Öl & "Meer"', 'from' => '2027-06-10', 'to' => '2027-06-14', 'home' => false, 'awayFrom' => '2027-06-11']));
        $before = json_decode(IPS_GetConfiguration($this->id), true);
        $entries = fn (): array => (new ReflectionMethod($module, 'Entries'))->invoke($module);
        $was = $entries();

        $plain = PKAL_ExportSettings($this->id, false);
        $full = PKAL_ExportSettings($this->id, true);
        foreach (['geheim-123', $before['GoogleKey'], 'private_key'] as $word) {
            $this->assertStringNotContainsString($word, $plain);
        }
        $this->assertStringContainsString('geheim-123', $full);

        // Auf einer geleerten Instanz: ohne Adressen mit Hinweis, mit Adressen vollständig
        $empty = ['Calendars' => [], 'GoogleKey' => '', 'VacationDays' => 30.0, 'TileEdit' => false, 'Birthdays' => [], 'RulesEnabled' => false, 'Rules' => [], 'Pages' => [], 'ColorVacation' => 0x059669];
        $set($empty);
        $module->RequestAction('Load', '2027-06');
        $text = PKAL_RestoreSettings($this->id, base64_encode($plain));
        $this->assertStringContainsString('fehlt noch die Adresse: Privat', $text);
        $this->assertStringContainsString('Regeln', $text);
        $this->assertSame([27.5, true, false, '', 0x112233], [IPS_GetProperty($this->id, 'VacationDays'), IPS_GetProperty($this->id, 'TileEdit'), IPS_GetProperty($this->id, 'RulesEnabled'), IPS_GetProperty($this->id, 'GoogleKey'), IPS_GetProperty($this->id, 'ColorVacation')]);
        $set($empty);
        $this->assertStringNotContainsString('Adresse', PKAL_RestoreSettings($this->id, $full));
        $this->assertSame(['RulesEnabled' => true], array_diff_assoc($before, json_decode(IPS_GetConfiguration($this->id), true)));
        $this->assertEquals($was, $entries());

        // Auf derselben Instanz bleiben Adresse, Schlüssel und unveränderte Regeln erhalten
        $set(['RulesEnabled' => true]);
        $this->assertStringNotContainsString("\n", PKAL_RestoreSettings($this->id, $plain));
        $this->assertSame($before, json_decode(IPS_GetConfiguration($this->id), true));
        $this->assertStringNotContainsString('geheim-123', $this->log());

        // Ungültige Dateien ändern nichts
        $change = static function (callable $f) use ($full): string
        {
            $x = json_decode($full, true);
            $f($x);
            return json_encode($x);
        };
        $id = (string) array_key_first($was);
        $bad = ['', 'x', '{}', '[]', '{"type":', base64_encode('<?php echo 1;'),
            $change(function (array &$x): void { $x['type'] = 'anders'; }),
            $change(function (array &$x): void { $x['config'] = 99; }),
            $change(function (array &$x): void { $x['settings']['TileEdit'] = 'ja'; }),
            $change(function (array &$x): void { $x['settings']['VacationDays'] = [1]; }),
            $change(function (array &$x): void { $x['settings']['Birthdays'] = 'kein JSON'; }),
            $change(function (array &$x): void { $x['settings']['Birthdays'] = '{"a":[1]}'; }),
            $change(function (array &$x): void { $x['settings']['Rules'] = '[{"Variable":[1]}]'; }),
            $change(function (array &$x) use ($id): void { $x['entries'][$id]['from'] = '2027-02-31'; }),
            $change(function (array &$x) use ($id): void { $x['entries'][$id]['cat'] = 'school'; }),
            $change(function (array &$x) use ($id): void { $x['entries'][$id]['title'] = ['x']; }),
            $change(function (array &$x) use ($id): void { $x['entries'] = ["<b>\n" => $x['entries'][$id]]; })];
        foreach ($bad as $i => $file) {
            $this->assertStringStartsWith('Es wurde nichts geändert.', PKAL_RestoreSettings($this->id, $file), "Datei $i");
        }
        $this->assertSame($before, json_decode(IPS_GetConfiguration($this->id), true));
        $this->assertEquals($was, $entries());
        // Unbekannte Einstellungen werden übergangen
        $this->assertStringStartsWith('Die Einstellungen', PKAL_RestoreSettings($this->id, $change(function (array &$x): void { $x['settings']['Gibtsnicht'] = 1; })));
        // Aus der Kachel ist die Sicherung nicht erreichbar
        foreach (['ExportSettings', 'RestoreSettings'] as $ident) {
            try {
                $module->RequestAction($ident, $full);
                $this->fail();
            } catch (Exception $e) {
                $this->assertStringContainsString('Unbekannte Aktion', $e->getMessage());
            }
        }
    }

    public function testBirthYearInTitle(): void
    {
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $title = static fn (string $title, string $cat = 'birthday'): string => (new ReflectionMethod($module, 'TitleWithAge'))->invoke($module, $cat, $title, 2027);
        foreach (['Geburtstag Anna Muster (1980)', 'Geburtstag Anna Muster 1980', 'Geburtstag von Anna Muster (1980)', 'Anna Muster (1980)', 'Anna Muster, 1980', 'Anna Muster (* 1980)', 'Geburtstag: Anna Muster (geb. 3.5.1980)', 'Anna Muster *03.05.1980', '🎂 Geburtstag Anna Muster ( 1980 ) ', 'Anna Muster hat Geburtstag (1980)'] as $text) {
            $this->assertSame('Anna Muster (47. Geburtstag)', $title($text), $text);
        }
        $this->assertSame('Jörg Beispiel (100. Geburtstag)', $title('geburtstag Jörg Beispiel (1927)'));
        $this->assertSame('Neu (Geburt)', $title('Neu (2027)'));
        $this->assertSame('Opa Muster (18. Todestag)', $title('Todestag Opa Muster († 2009)', 'memorial'));
        foreach (['Geburtstag Anna Muster', 'Geburtstag (1980)', 'Anna (2030)', 'Anna (1805)', 'Anna 12345', 'Haus 31980', 'Anna (1980) Feier', "\xff 1980"] as $text) {
            $this->assertSame($text, $title($text));
        }

        $cat = static fn (string $title, string $cat): string => (new ReflectionMethod($module, 'TitleKind'))->invoke($module, $cat, $title);
        $this->assertSame('memorial', $cat('Todestag Hans Muster (2024)', 'birthday'));
        $this->assertSame('birthday', $cat('Geburtstag Anna Muster (1980)', 'memorial'));
        $this->assertSame('memorial', $cat('Hans Muster (2024)', 'memorial'));
        $this->assertSame('birthday', $cat('Todestagung (2024)', 'birthday'));
        $this->assertSame('wedding', $cat('Hochzeitstag (2007)', 'birthday'));
        foreach (['Hochzeitstag Anna und Max (2007)' => 'Hochzeitstag Anna und Max (20. Hochzeitstag)', 'Hochzeitstag (2007)' => 'Hochzeitstag (20. Hochzeitstag)', 'Hochzeitstag 2007' => 'Hochzeitstag (20. Hochzeitstag)',
            'Hochzeitstag Anna und Max (2027)' => 'Hochzeitstag Anna und Max (Hochzeit)', 'Hochzeitstag Anna und Max' => 'Hochzeitstag Anna und Max', 'Hochzeitstag (2030)' => 'Hochzeitstag (2030)'] as $text => $expected) {
            $this->assertSame($expected, $title($text, 'wedding'), $text);
        }

        $cals = ['a@group.calendar.google.com' => ['name' => 'Geburtstage', 'role' => 'writer', 'events' => ['anna' => ['id' => 'anna', 'summary' => 'Geburtstag Anna Muster (1980)', 'start' => ['date' => '2027-06-10'], 'end' => ['date' => '2027-06-11']],
            'hans' => ['id' => 'hans', 'summary' => 'Todestag Hans Muster (2024)', 'start' => ['date' => '2027-06-12'], 'end' => ['date' => '2027-06-13']],
            'paar' => ['id' => 'paar', 'summary' => 'Hochzeitstag Anna und Max (2007)', 'start' => ['date' => '2027-06-14'], 'end' => ['date' => '2027-06-15']]]]];
        $this->WithGoogle($cals, function () use ($module): void
        {
            $rows = json_decode(IPS_GetProperty($this->id, 'Calendars'), true);
            $rows[0]['Category'] = 'birthday';
            IPS_SetProperty($this->id, 'Calendars', json_encode($rows));
            IPS_ApplyChanges($this->id);
            PKAL_Synchronize($this->id);
            $m = (new ReflectionMethod($module, 'MonthPayload'))->invoke($module, '2027-06');
            $e = array_values(array_filter(array_merge(...array_column($m['days'], 'e')), static fn (array $e): bool => $e['c'] === 'birthday'))[0];
            $this->assertSame('Anna Muster (47. Geburtstag)', $e['t']);
            $this->assertSame('Geburtstag Anna Muster (1980)', ((array) $m['ext'])[$e['x']]['title'], 'Zum Bearbeiten der Titel aus Google');
            $titles = fn (): array => array_column(json_decode(PKAL_GetEvents($this->id, '2027-06-10', '2027-06-10'), true), 'title');
            IPS_SetProperty($this->id, 'TitleYear', false);
            IPS_ApplyChanges($this->id);
            $this->assertSame(['Geburtstag Anna Muster (1980)'], $titles(), 'Abschaltbar');
            IPS_SetProperty($this->id, 'TitleYear', true);
            IPS_ApplyChanges($this->id);
            $collect = fn (string $d, bool $internal = false): array => (new ReflectionMethod($module, 'Collect'))->invoke($module, $d, $d, $internal);
            $hans = array_values(array_filter($collect('2027-06-12', true), static fn (array $e): bool => isset($e['calendar'])))[0];
            $this->assertSame(['memorial', 'Hans Muster (3. Todestag)', 'Todestag Hans Muster (2024)'], [$hans['cat'], $hans['title'], $hans['match']]);
            $this->assertArrayNotHasKey('color', $hans, 'Farbe der Todestage statt der Kalenderfarbe');
            $this->assertSame('birthday', array_values(array_filter($collect('2027-06-10'), static fn (array $e): bool => isset($e['calendar'])))[0]['cat']);
            $paar = array_values(array_filter($collect('2027-06-14', true), static fn (array $e): bool => isset($e['calendar'])))[0];
            $this->assertSame(['event', 'Hochzeitstag Anna und Max (20. Hochzeitstag)'], [$paar['cat'], $paar['title']]);
            $this->assertArrayNotHasKey('color', $paar);
            $up = (new ReflectionMethod($module, 'MonthPayload'))->invoke($module, '2027-06')['up'];
            $this->assertStringNotContainsString('Hochzeitstag', json_encode(array_filter($up, static fn (array $u): bool => $u['of'] === 'birthday')), 'Nicht auf der Karte Geburtstag');
            // Ein Eintrag mit "Nur belegt" verrät auch kein Alter
            $rows[0]['Busy'] = true;
            IPS_SetProperty($this->id, 'Calendars', json_encode($rows));
            IPS_ApplyChanges($this->id);
            $this->assertSame(['Belegt'], $titles());
        });
    }

    public function testColors(): void
    {
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $colors = static fn (): array => (array) (new ReflectionMethod($module, 'Colors'))->invoke($module);
        $this->assertSame([], $colors());
        foreach (['ColorVacation' => 0xABCDEF, 'ColorSchoolDE' => -1, 'ColorEvent' => 0x1000000] as $name => $value) {
            IPS_SetProperty($this->id, $name, $value);
        }
        IPS_ApplyChanges($this->id);
        $this->assertSame(['vacation' => '#ABCDEF'], $colors());
        // Vorgaben im Modul und im Stil der Kachel stimmen überein, jede Farbe ist einstellbar
        $html = file_get_contents(__DIR__ . '/../KalenderPlus/module.html');
        $form = file_get_contents(__DIR__ . '/../KalenderPlus/form.json');
        foreach ((new ReflectionClassConstant($module, 'COLORS'))->getValue() as $name => [$cat, $default]) {
            $this->assertStringContainsString(sprintf('--%s: #%06x;', $cat, $default), $html);
            $this->assertStringContainsString('"name": "' . $name . '"', $form);
        }
    }

    public function testDoubleWarning(): void
    {
        $set = function (array $rows): array
        {
            IPS_SetProperty($this->id, 'Calendars', json_encode(array_map(static fn (array $r): array => ['Active' => $r[2] ?? true, 'Name' => $r[0], 'URL' => $r[1]], $rows)));
            IPS_ApplyChanges($this->id);
            return $this->element('DoubleWarning');
        };
        $a = 'https://calendar.google.com/calendar/ical/eins%40example.org/private-abc/basic.ics';
        $this->assertFalse($set([['Eins', $a], ['Zwei', str_replace('eins', 'zwei', $a)]])['visible']);
        $this->assertFalse($set([['Eins', $a], ['Zwei', $a, false]])['visible'], 'Abgeschaltete Zeilen zählen nicht');
        $warning = $set([['Eins', $a], ['Zwei', " $a "]]);
        $this->assertTrue($warning['visible']);
        $this->assertStringContainsString('Eins, Zwei', $warning['caption']);
        $this->assertStringNotContainsString('private-abc', $warning['caption']);
        $this->assertStringContainsString('verschiedenen Adressen', $set([['Eins', $a], ['Zwei', str_replace('private-abc', 'public', $a)]])['caption']);
    }

    public function testMigratePage(): void
    {
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $url = 'https://example.org/liga.ics';
        $old = ['configuration' => ['PageTitle' => 'Fußballspiele', 'GoogleKey' => 'geheim', 'TileEdit' => false, 'Calendars' => json_encode([['Active' => true, 'Name' => 'Liga', 'URL' => $url, 'Page' => true, 'Side' => true], ['Active' => true, 'Name' => 'Privat', 'URL' => 'https://example.org/p.ics', 'Page' => false]])],
            'attributes' => ['ConfigVersion' => 7]];
        $new = json_decode($module->Migrate(json_encode($old)), true);
        $this->assertSame([['Title' => 'Fußballspiele', 'Format' => 'list', 'Weeks' => true, 'Card' => true, self::pageKey('u', $url) => true]], json_decode($new['configuration']['Pages'], true));
        $this->assertSame(['geheim', false, 8], [$new['configuration']['GoogleKey'], $new['configuration']['TileEdit'], $new['attributes']['ConfigVersion']]);
        $this->assertArrayNotHasKey('PageTitle', $new['configuration']);
        $rows = json_decode($new['configuration']['Calendars'], true);
        $this->assertTrue($rows[0]['Side']);
        $this->assertArrayNotHasKey('Page', $rows[0]);
        $this->assertSame('', $module->Migrate(json_encode($new)));
        unset($old['configuration']['Calendars']);
        $this->assertArrayNotHasKey('Pages', json_decode($module->Migrate(json_encode($old)), true)['configuration']);
    }

    private static function pageKey(string $type, string $data): string
    {
        return 'k_' . substr(sha1($type . sha1($data)), 0, 16);
    }

    public function testCards(): void
    {
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $cards = fn (): array => (new ReflectionMethod($module, 'MonthPayload'))->invoke($module, '2027-01')['next'];
        $this->assertSame(['holiday', 'bridge', 'vacation', 'birthday', 'waste', 'side'], $cards());
        IPS_SetProperty($this->id, 'CardVacation', false);
        IPS_ApplyChanges($this->id);
        $this->assertSame(['holiday', 'bridge', 'birthday', 'waste', 'side'], $cards());
        IPS_SetProperty($this->id, 'ShowNext', false);
        IPS_ApplyChanges($this->id);
        $this->assertSame([], $cards());
    }

    public function testEntryHeight(): void
    {
        $module = IPS\InstanceManager::getInstanceInterface($this->id);
        $height = fn (): int => (new ReflectionMethod($module, 'MonthPayload'))->invoke($module, '2027-01')['height'];
        $this->assertSame(22, $height());
        foreach ([18 => 18, 20 => 20, 5 => 18, 500 => 22] as $set => $expected) {
            IPS_SetProperty($this->id, 'EntryHeight', $set);
            IPS_ApplyChanges($this->id);
            $this->assertSame($expected, $height());
        }
    }

    public function testGoogleKeyFromFolder(): void
    {
        $cals = ['eins@group.calendar.google.com' => ['name' => 'Privat', 'role' => 'writer', 'events' => ['arzt' => self::Timed('arzt', 'Zahnarzt', '2027-06-10 10:00', '2027-06-10 11:00')]]];
        $this->WithGoogle($cals, function (): void
        {
            $base = IPS_GetKernelDir();
            $own = "$base/pkal-eigen-" . getmypid();
            $web = "$base/webfront/user/pkal-" . getmypid();
            $key = base64_decode(IPS_GetProperty($this->id, 'GoogleKey'));
            $set = function (string $file, string $path): string
            {
                IPS_SetProperty($this->id, 'GoogleKey', $file);
                IPS_SetProperty($this->id, 'GoogleKeyPath', $path);
                IPS_ApplyChanges($this->id);
                ob_start();
                PKAL_TestGoogle($this->id);
                return ob_get_clean();
            };
            $made = [];
            $user = "$base/user/pkal-" . getmypid();
            try {
                $this->assertDirectoryExists("$base/kalender-plus", 'Der Ordner wird angelegt');
                $this->assertSame([], glob("$base/kalender-plus/*"), 'Der Testordner muss leer sein');
                mkdir($own);
                mkdir($web, 0777, true);
                mkdir($user, 0777, true);

                // Kein Schlüssel: überall ein klarer Hinweis, Termine bleiben sichtbar
                $this->assertStringContainsString('keine Schlüsseldatei', $set('', ''));
                $this->assertTrue($this->element('KeyWarning')['visible']);
                $this->assertStringContainsString('kalender-plus', $this->element('KeyWarning')['caption']);
                $module = IPS\InstanceManager::getInstanceInterface($this->id);
                $groups = fn (): array => (new ReflectionMethod($module, 'Groups'))->invoke($module);
                $this->assertSame(1, $groups()[0]['nokey']);

                file_put_contents($made[] = "$base/kalender-plus/schluessel.json", $key);
                file_put_contents($made[] = "$base/kalender-plus/andere.json", '{"type":"x"}');
                $this->assertStringContainsString('Privat: Termine sind änderbar.', $set('', ''));
                $this->assertNotNull($this->Tile('2027-06-10')['Zahnarzt'][1]);
                $this->assertFalse($this->element('KeyWarning')['visible']);
                $this->assertArrayNotHasKey('nokey', $groups()[0]);
                $this->assertStringNotContainsString('PRIVATE KEY', IPS_GetConfigurationForm($this->id) . $this->log());

                // Eine neu angelegte Instanz findet ihn ebenfalls
                $new = IPS_CreateInstance(json_decode(file_get_contents(__DIR__ . '/../KalenderPlus/module.json'), true)['id']);
                $other = IPS\InstanceManager::getInstanceInterface($new);
                $this->assertSame($key, (new ReflectionMethod($other, 'GoogleKey'))->invoke($other)['key']);

                file_put_contents($made[] = "$base/kalender-plus/zweiter.json", $key);
                $this->assertStringContainsString('mehrere', $set('', ''));
                $this->assertStringContainsString('änderbar', $set('', "$base/kalender-plus/zweiter.json"), 'Voller Pfad');
                $this->assertStringContainsString('kein JSON-Schlüssel', $set(base64_encode('{}'), ''), 'Die ausgewählte Datei hat Vorrang');

                file_put_contents($made[] = "$own/k.json", $key);
                $this->assertStringContainsString('änderbar', $set('', basename($own)), 'Ordner im Symcon-Verzeichnis');
                $this->assertStringContainsString('änderbar', $set('', $own));
                file_put_contents($made[] = "$web/k.json", $key);
                symlink($web, $link = "$own/verweis");
                $made[] = $link;
                file_put_contents($made[] = "$user/k.json", $key);
                foreach ([$web, "$web/k.json", $link, $user, "$user/k.json", 'user/' . basename($user)] as $path) {
                    $this->assertStringContainsString('Webserver', $set('', $path));
                }
                file_put_contents($made[] = __DIR__ . '/fixtures/pkal-test.json', $key);
                $this->assertStringContainsString('GitHub', $set('', __DIR__ . '/fixtures'));
                $this->assertStringContainsString('diesen Ort gibt es nicht', $set('', '/gibt/es/nicht'));
                $this->assertStringContainsString('nur ein Ordner', $set('', 'https://localhost/k.json'));
            } finally {
                array_map('unlink', $made);
                @rmdir($own);
                @rmdir($web);
                @rmdir($user);
                @rmdir("$base/user");
                @rmdir("$base/webfront/user");
                @rmdir("$base/webfront");
                @rmdir("$base/kalender-plus");
            }
        });
    }

    public function testGoogleEditing(): void
    {
        $guest = ['attendees' => [['email' => 'a', 'self' => true], ['email' => 'b']]];
        $cals = [
            'eins@group.calendar.google.com' => ['name' => 'Privat', 'role' => 'writer', 'events' => [
                'arzt'     => self::Timed('arzt', 'Zahnarzt', '2027-06-10 10:00', '2027-06-10 11:00', ['location' => 'Praxis']),
                'gast'     => self::Timed('gast', 'Essen', '2027-06-10 19:00', '2027-06-10 21:00', $guest),
                'fremd'    => ['organizer' => ['email' => 'x']] + self::Timed('fremd', 'Einladung', '2027-06-10 12:00', '2027-06-10 13:00'),
                'training' => self::Timed('training', 'Training', '2027-09-06 18:00', '2027-09-06 19:30', ['recurrence' => ['RRULE:FREQ=WEEKLY;UNTIL=20271108T170000Z']]),
                'reise'    => ['id' => 'reise', 'summary' => 'Reise', 'start' => ['date' => '2027-07-01'], 'end' => ['date' => '2027-07-04']]
            ]],
            'zwei@group.calendar.google.com' => ['name' => 'Arbeit', 'role' => 'owner', 'busy' => true, 'events' => ['geheim' => self::Timed('geheim', 'Geheimes', '2027-06-10 08:00', '2027-06-10 09:00', ['location' => 'Ort'])]],
            'drei@group.calendar.google.com' => ['name' => 'Verein', 'role' => 'writer', 'events' => ['sitzung' => self::Timed('sitzung', 'Sitzung', '2027-06-10 20:00', '2027-06-10 21:00')]]
        ];
        $this->WithGoogle($cals, function (callable $db): void
        {
            $eins = 'eins@group.calendar.google.com';
            $this->assertTrue(PKAL_Synchronize($this->id));
            $this->expectOutputRegex('/Privat: Termine sind änderbar.*Verein: Termine sind änderbar\.\nAlle Kalender wurden neu geladen/s');
            $this->assertTrue(PKAL_TestGoogle($this->id));

            $day = $this->Tile('2027-06-10');
            $this->assertSame(['Privat', 'Verein'], array_column($day['cals'], 'name'));
            $this->assertSame(['title' => 'Zahnarzt', 'location' => 'Praxis', 'from' => '2027-06-10', 'to' => '2027-06-10', 'time' => '10:00', 'timeEnd' => '11:00'], array_diff_key($day['Zahnarzt'][1], ['link' => 1, 'series' => 1]));
            $this->assertStringContainsString('Gästen', $day['Essen'][1]['why']);
            $this->assertStringContainsString('Einladung', $day['Einladung'][1]['why']);
            $this->assertArrayNotHasKey('x', $day['Belegt'][0]);
            $this->assertStringNotContainsString('Geheimes', json_encode($day));

            // Einzelner Termin, es wird nur das Geänderte gesendet und niemand benachrichtigt
            $this->assertSame('', $this->Change('2027-06-10', 'Zahnarzt', ['time' => '14:00', 'timeEnd' => '15:00']));
            $log = $db()['log'];
            $this->assertSame(['start', 'end'], array_keys(end($log)[2]));
            $this->assertSame('none', end($log)[3]['sendUpdates']);
            $this->assertSame('14:00–15:00', $this->Tile('2027-06-10')['Zahnarzt'][0]['h']);
            $this->assertSame('', $this->Change('2027-06-10', 'Zahnarzt', ['title' => 'Arzt', 'location' => '']));
            $this->assertSame('', $this->Change('2027-06-10', 'Arzt', ['from' => '2027-06-11', 'to' => '2027-06-12', 'time' => '', 'timeEnd' => '']));
            $this->assertSame(['date' => '2027-06-13'], $db()['cals'][$eins]['events']['arzt']['end']);
            $this->assertSame('', $this->Change('2027-06-11', 'Arzt', ['to' => '2027-06-11', 'time' => '08:00', 'timeEnd' => '09:00']));
            $this->assertSame('08:00–09:00', $this->Tile('2027-06-11')['Arzt'][0]['h']);
            $this->assertSame('', $this->Change('2027-07-01', 'Reise', ['to' => '2027-07-02']));

            // Zweiter Kalender
            $this->assertSame('', $this->Change('2027-06-10', 'Sitzung', ['title' => 'Vorstand']));
            $this->assertSame('Vorstand', $db()['cals']['drei@group.calendar.google.com']['events']['sitzung']['summary']);

            // Nur ein Termin der Serie
            $this->assertSame('', $this->Change('2027-09-13', 'Training', ['from' => '2027-09-14', 'to' => '2027-09-14']));
            $this->assertArrayNotHasKey('Training', $this->Tile('2027-09-13'));
            $this->assertArrayHasKey('Training', $this->Tile('2027-09-14'));
            $this->assertSame('18:00–19:30', $this->Tile('2027-09-20')['Training'][0]['h']);

            // Ganze Serie über die Zeitumstellung, der letzte Termin am 8. November bleibt
            $this->assertStringContainsString('nur Uhrzeit und Dauer', $this->Change('2027-11-01', 'Training', ['from' => '2027-11-02', 'to' => '2027-11-02'], 'all'));
            $this->assertSame('', $this->Change('2027-11-01', 'Training', ['time' => '20:00', 'timeEnd' => '21:00'], 'all'));
            $this->assertSame(['RRULE:FREQ=WEEKLY;UNTIL=20271108T225959Z'], $db()['cals'][$eins]['events']['training']['recurrence']);
            foreach (['2027-09-06', '2027-10-25', '2027-11-08'] as $d) {
                $this->assertSame('20:00–21:00', $this->Tile($d)['Training'][0]['h'], $d);
            }

            // Löschen, einzeln und ganz
            $delete = function (string $date, string $title, string $scope): string
            {
                [$e, $ext] = $this->Tile($date)[$title];
                return $this->Google('DeleteGoogle', ['ref' => $e['x'], 'was' => $ext, 'scope' => $scope]);
            };
            $this->assertSame('', $delete('2027-09-27', 'Training', 'one'));
            $this->assertArrayNotHasKey('Training', $this->Tile('2027-09-27'));
            $this->assertArrayHasKey('Training', $this->Tile('2027-10-04'));
            $this->assertSame('', $delete('2027-10-04', 'Training', 'all'));
            $this->assertArrayNotHasKey('Training', $this->Tile('2027-10-11'));
            $this->assertArrayNotHasKey('training', $db()['cals'][$eins]['events']);
            $this->assertSame('', $delete('2027-07-01', 'Reise', 'one'));

            // In Google inzwischen geändert: nichts überschreiben, danach neuer Stand
            $db(static function (array &$x) use ($eins): void
            {
                $x['cals'][$eins]['events']['arzt']['summary'] = 'Hautarzt';
            });
            [$e, $ext] = $this->Tile('2027-06-11')['Arzt'];
            $this->assertStringContainsString('inzwischen geändert', $this->Google('SaveGoogle', ['ref' => $e['x'], 'was' => $ext, 'title' => 'X'] + $ext));
            $this->assertArrayHasKey('Hautarzt', $this->Tile('2027-06-11'));
            $this->assertStringContainsString('inzwischen geändert', $this->Google('DeleteGoogle', ['ref' => $e['x'], 'was' => $ext]));

            // Termine mit Gästen und fremde Kennungen lehnt auch das Modul ab, nicht nur die Kachel
            $n = count($db()['log']);
            $this->assertStringContainsString('Gästen', $this->Google('DeleteGoogle', ['ref' => $this->Tile('2027-06-10')['Essen'][0]['x']]));
            $this->assertStringContainsString('nicht mehr vorhanden', $this->Google('DeleteGoogle', ['ref' => 'arzt']));
            $this->assertStringContainsString('nicht mehr vorhanden', $this->Google('NewGoogle', ['cal' => substr(sha1('x'), 0, 16), 'title' => 'x', 'from' => '2027-06-01', 'to' => '2027-06-01']));
            $this->assertStringContainsString('Ende', $this->Google('SaveGoogle', ['ref' => $e['x'], 'title' => 'x', 'from' => '2027-06-02', 'to' => '2027-06-01']));
            $this->assertStringContainsString('Uhrzeit', $this->Google('SaveGoogle', ['ref' => $e['x'], 'title' => 'x', 'from' => '2027-06-01', 'to' => '2027-06-01', 'time' => '25:00', 'timeEnd' => '26:00']));
            $this->assertCount($n, $db()['log']);

            // Neue Termine, ein wiederholter Versuch legt nichts doppelt an
            $new = ['form' => 'a1', 'cal' => $this->Tile('2027-06-10')['cals'][1]['id'], 'title' => 'Chor', 'location' => '', 'from' => '2027-09-06', 'to' => '2027-09-06', 'time' => '18:00', 'timeEnd' => '19:00', 'repeat' => 'week', 'until' => '2027-09-20'];
            $this->assertSame(['', ''], [$this->Google('NewGoogle', $new), $this->Google('NewGoogle', $new)]);
            $this->assertCount(2, $db()['cals']['drei@group.calendar.google.com']['events']);
            $this->assertArrayHasKey('Chor', $this->Tile('2027-09-20'));
            $this->assertArrayNotHasKey('Chor', $this->Tile('2027-09-27'));
            $this->assertSame('', $this->Google('NewGoogle', ['form' => 'a2', 'title' => 'Messe', 'from' => '2027-09-07', 'to' => '2027-09-08', 'repeat' => ''] + ['cal' => $new['cal']]));
            $this->assertArrayHasKey('Messe', $this->Tile('2027-09-08'));

            // Störung bei Google: letzter Stand bleibt sichtbar und änderbar
            $db(static function (array &$x): void
            {
                $x['fail'] = 503;
            });
            $this->assertFalse(PKAL_Synchronize($this->id));
            $this->assertNotNull($this->Tile('2027-06-11')['Hautarzt'][1]);
            $this->assertStringContainsString('503', $this->Change('2027-06-11', 'Hautarzt', ['title' => 'Y']));
            $this->assertArrayHasKey('Hautarzt', $this->Tile('2027-06-11'));
            $db(static function (array &$x): void
            {
                $x['fail'] = 0;
            });

            // Ohne Freigabe zum Bearbeiten in der Kachel geht nichts
            IPS_SetProperty($this->id, 'TileEdit', false);
            IPS_ApplyChanges($this->id);
            $day = $this->Tile('2027-06-11');
            $this->assertSame([], $day['cals']);
            $this->assertNull($day['Hautarzt'][1]);
            $this->assertStringContainsString('ausgeschaltet', $this->Google('DeleteGoogle', ['ref' => $e['x']]));
        });
    }

    public function testGoogleWithoutPermission(): void
    {
        $url = 'https://calendar.google.com/calendar/ical/test%2Bx%40example.com/private-0/basic.ics';
        $this->assertSame('test+x@example.com', Google::calendarId($url));
        $this->assertSame('', Google::calendarId('https://example.com/calendar/ical/x/basic.ics'));
        $this->assertSame('', Google::account('{"type":"authorized_user"}'));
        $this->WithGoogle(['nur@group.calendar.google.com' => ['name' => 'Lesen', 'role' => 'reader', 'events' => []]], function (callable $db): void
        {
            $this->expectOutputRegex('/Lesen: Nur zum Lesen freigegeben.*Lesen: Noch nicht freigegeben für symcon@test/s');
            $this->assertFalse(PKAL_TestGoogle($this->id));
            $this->assertSame([], $this->Tile('2027-06-10')['cals']);
            $db(static function (array &$x): void
            {
                $x['cals'] = [];
            });
            $this->assertFalse(PKAL_TestGoogle($this->id));
            $form = json_encode(json_decode(IPS_GetConfigurationForm($this->id)), JSON_UNESCAPED_UNICODE);
            $this->assertStringContainsString('frei für: symcon@test.iam.gserviceaccount.com', $form);
            $this->assertStringNotContainsString('PRIVATE KEY', $form);
        });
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
        $old = ['configuration' => ['VacationDays' => 28.0, 'GoogleEnabled' => true, 'GoogleKey' => 'geheim', 'GoogleCalendar' => 'x',
            'Calendars' => json_encode([['Name' => 'Alt', 'URL' => 'http://nas.local/a.ics', 'Active' => true, 'Category' => 'vacation_home', 'Presence' => true], ['Name' => 'G', 'URL' => 'https://localhost:1/b.ics', 'Active' => true]]),
            'Vacations' => json_encode([['Name' => 'Alt', 'From' => '01.07.2027', 'To' => '02.07.2027'], ['Name' => 'Zu Hause', 'From' => '01.08.2027', 'To' => '02.08.2027', 'Away' => false]]),
            'Files' => json_encode([['Name' => 'F', 'Data' => 'x', 'Color' => 5]])], 'attributes' => ['Entries' => '[]', 'GoogleMarker' => 'x']];
        $new = json_decode($module->Migrate(json_encode($old)), true);
        $c = json_decode($new['configuration']['Calendars'], true);
        $this->assertSame('geheim', $new['configuration']['GoogleKey'], 'Benutzter Schlüssel bleibt');
        $this->assertSame(['GoogleKey'], array_values(preg_grep('/^Google/', array_keys($new['configuration'] + $new['attributes']))));
        $unused = $old;
        $unused['configuration']['GoogleEnabled'] = false;
        $this->assertArrayNotHasKey('GoogleKey', json_decode(IPS\InstanceManager::getInstanceInterface($this->id)->Migrate(json_encode($unused)), true)['configuration']);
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
