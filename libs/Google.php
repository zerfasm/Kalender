<?php

declare(strict_types=1);

namespace KalenderPlus;

require_once __DIR__ . '/ICS.php';
require_once __DIR__ . '/Planner.php';

class GoogleException extends \RuntimeException
{
}

/**
 * Zugriff auf einen Google-Kalender über ein Dienstkonto (Service Account).
 * Der Kalender muss für die E-Mail-Adresse des Dienstkontos freigegeben sein.
 */
class Google
{
    private const WRITERS = ['writer', 'owner', 'writerWithoutPrivateAccess'];

    public static string $api = 'https://www.googleapis.com/calendar/v3/calendars/';
    public static string $auth = 'https://oauth2.googleapis.com/token';

    private string $email;
    private string $key;
    private string $calendar;
    private string $token;
    private string $timezone;
    /** @var callable(string,string,array,?string):array{0:int,1:string} Methode, Adresse, Kopfzeilen, Inhalt => Status, Antwort */
    private $http;

    public function __construct(string $keyJson, string $calendar, string $timezone, callable $http, string $token = '')
    {
        $key = json_decode($keyJson, true);
        if (!is_array($key) || ($key['type'] ?? '') !== 'service_account' || empty($key['client_email']) || empty($key['private_key'])) {
            throw new GoogleException('Die Schlüsseldatei ist kein JSON-Schlüssel eines Google-Dienstkontos');
        }
        $this->email = (string) $key['client_email'];
        $this->key = (string) $key['private_key'];
        $this->calendar = trim($calendar);
        $this->timezone = $timezone;
        $this->http = $http;
        $this->token = $token;
    }

    /** Adresse des Dienstkontos aus der Schlüsseldatei, für die der Kalender freigegeben werden muss */
    public static function account(string $keyJson): string
    {
        $key = json_decode($keyJson, true);
        return is_array($key) && ($key['type'] ?? '') === 'service_account' ? (string) ($key['client_email'] ?? '') : '';
    }

    /** Aktuelles Zugriffstoken zum Zwischenspeichern */
    public function token(): string
    {
        return $this->token;
    }

    // --- Vorhandene Termine des Kalenders --------------------------------------------------------

    /** Kalender-ID aus einer iCal-Adresse von Google, sonst ein leerer Text */
    public static function calendarId(string $url): string
    {
        return preg_match('#^(?:https|webcals?)://(?:calendar|www)\.google\.com/calendar/ical/([^/?\#]+)/#i', trim($url), $m) ? rawurldecode($m[1]) : '';
    }

    /**
     * Alle Termine des Kalenders, Serien als einzelne Termine. null, wenn der Kalender nicht zum Bearbeiten freigegeben ist.
     * Format wie ICS::expand, zusätzlich g (Kennung), h (Kennung im Link), r (Kennung der Serie) und w (Grund, warum nicht bearbeitbar).
     */
    public function events(int $from, int $to): ?array
    {
        $r = [];
        $query = ['singleEvents' => 'true', 'orderBy' => 'startTime', 'timeMin' => gmdate('Y-m-d\TH:i:s\Z', $from), 'timeMax' => gmdate('Y-m-d\TH:i:s\Z', $to),
            'fields' => 'accessRole,nextPageToken,items(id,status,htmlLink,summary,location,start,end,recurringEventId,organizer/self,attendees/self,guestsCanModify,locked,eventType)'];
        foreach ($this->pages('/events', $query, $role) as $e) {
            if (!in_array($role, self::WRITERS, true)) {
                return null;
            }
            if (($e['status'] ?? '') === 'cancelled' || !isset($e['id'])) {
                continue;
            }
            $x = self::fromEvent($e);
            $item = $x['time'] === ''
                ? ['a' => 1, 's' => $x['from'], 'e' => $x['to']]
                : ['a' => 0, 's' => strtotime($e['start']['dateTime']), 'e' => max(strtotime($e['start']['dateTime']), (int) strtotime($e['end']['dateTime'] ?? ''))];
            $item['t'] = $x['title'];
            if ($x['location'] !== '') {
                $item['l'] = $x['location'];
            }
            $item['g'] = (string) $e['id'];
            if (preg_match('#^https://www\.google\.com/calendar/event\?eid=([\w-]+)#', (string) ($e['htmlLink'] ?? ''), $m)) {
                $item['h'] = $m[1];
            }
            if (isset($e['recurringEventId'])) {
                $item['r'] = (string) $e['recurringEventId'];
            }
            $why = self::readOnly($e);
            if ($why !== '') {
                $item['w'] = $why;
            }
            $r[] = $item;
            if (count($r) >= ICS::MAX_EVENTS) {
                break;
            }
        }
        return in_array($role, self::WRITERS, true) ? $r : null;
    }

    /** Grund, warum ein Termin nur in Google geändert werden kann, sonst ein leerer Text */
    private static function readOnly(array $e): string
    {
        return match (true) {
            !in_array($e['eventType'] ?? 'default', ['default', ''], true) => 'Besonderer Termin von Google, bitte dort ändern',
            isset($e['organizer']) && empty($e['organizer']['self'])       => 'Einladung von jemand anderem, bitte in Google ändern',
            !empty($e['locked'])                                           => 'Von Google gesperrt',
            // Gäste würden von einer Änderung über diese Schnittstelle nichts erfahren
            count(array_filter($e['attendees'] ?? [], static fn (array $a): bool => empty($a['self']))) > 0 => 'Termin mit Gästen, bitte in Google ändern',
            default => ''
        };
    }

    /**
     * Ändert einen vorhandenen Termin. $old ist der Stand, den der Benutzer gesehen hat, $new die gewünschten Angaben
     * (title, location, from, to, time, timeEnd). $series ändert die ganze Serie. Unveränderte Felder werden nicht gesendet.
     */
    public function change(string $id, array $old, array $new, bool $series): void
    {
        $event = $this->current($id, $old);
        $target = $event;
        if ($series) {
            $target = $this->call('GET', '/events/' . rawurlencode((string) ($event['recurringEventId'] ?? '')), null, [404, 410]) ?? throw new GoogleException('Die Serie gibt es in Google nicht mehr');
        }
        $body = [];
        foreach (['title' => 'summary', 'location' => 'location'] as $key => $field) {
            if ($new[$key] !== $old[$key]) {
                $body[$field] = $new[$key];
            }
        }
        $times = ['from' => 1, 'to' => 1, 'time' => 1, 'timeEnd' => 1];
        if (array_intersect_key($new, $times) != array_intersect_key($old, $times)) {
            $body += $series ? $this->seriesTimes($target, $event, $new) : $this->times($event, $new);
        }
        if ($body) {
            $this->call('PATCH', '/events/' . rawurlencode($target['id']) . '?sendUpdates=none', json_encode($body, JSON_UNESCAPED_UNICODE));
        }
    }

    public function remove(string $id, array $old, bool $series): void
    {
        $event = $this->current($id, $old);
        $this->call('DELETE', '/events/' . rawurlencode($series ? (string) ($event['recurringEventId'] ?? $id) : $id) . '?sendUpdates=none', null, [404, 410]);
    }

    /** Lädt den Termin frisch und stellt sicher, dass er noch so ist, wie er angezeigt wurde. */
    private function current(string $id, array $old): array
    {
        $event = $this->call('GET', '/events/' . rawurlencode($id), null, [404, 410]);
        if ($event === null || ($event['status'] ?? '') === 'cancelled') {
            throw new GoogleException('Der Termin wurde in Google inzwischen gelöscht');
        }
        $why = self::readOnly($event);
        if ($why !== '') {
            throw new GoogleException($why);
        }
        if (self::fromEvent($event) !== $old) {
            throw new GoogleException('Der Termin wurde in Google inzwischen geändert. Bitte das Fenster schließen und den Termin neu öffnen');
        }
        return $event;
    }

    private function times(array $event, array $new): array
    {
        if ($new['time'] === '') {
            $day = static fn (string $d): array => ['date' => $d, 'dateTime' => null, 'timeZone' => null];
            return ['start' => $day($new['from']), 'end' => $day(Holidays::addDays($new['to'], 1))];
        }
        $moment = fn (string $d, string $t, array $was): array => ['date' => null, 'dateTime' => date(DATE_RFC3339, Planner::at($d, Planner::minutes($t))), 'timeZone' => $was['timeZone'] ?? $this->timezone];
        return ['start' => $moment($new['from'], $new['time'], $event['start']), 'end' => $moment($new['to'], $new['timeEnd'], $event['end'])];
    }

    /** Überträgt neue Uhrzeit und Dauer auf den ersten Termin der Serie. Die Wochentage bleiben. */
    private function seriesTimes(array $master, array $event, array $new): array
    {
        if (isset($master['start']['date']) !== ($new['time'] === '') || isset($event['start']['date']) !== ($new['time'] === '')) {
            throw new GoogleException('Eine ganze Serie lässt sich nur in Google zwischen ganztägig und Uhrzeit umstellen');
        }
        $otherDay = 'Für die ganze Serie lassen sich hier nur Uhrzeit und Dauer ändern. Den Tag bitte in Google ändern oder nur diesen Termin verschieben';
        if ($new['time'] === '') {
            if ($new['from'] !== $event['start']['date']) {
                throw new GoogleException($otherDay);
            }
            return ['end' => ['date' => Holidays::addDays($master['start']['date'], Planner::daysBetween($new['from'], $new['to']) + 1)]];
        }
        $lines = $master['recurrence'] ?? [];
        if (preg_grep('/^(EXDATE|RDATE)/i', $lines)) {
            throw new GoogleException('Diese Serie enthält Ausnahmen und lässt sich nur in Google ändern');
        }
        // Gerechnet wird in der Zeitzone der Serie, damit die Uhrzeit auch nach der Zeitumstellung stimmt
        $zone = new \DateTimeZone($master['start']['timeZone'] ?? $this->timezone);
        $local = static fn (int $ts): \DateTimeImmutable => (new \DateTimeImmutable('@' . $ts))->setTimezone($zone);
        $begin = Planner::at($new['from'], Planner::minutes($new['time']));
        $end = Planner::at($new['to'], Planner::minutes($new['timeEnd']));
        if ($local($begin)->format('Y-m-d') !== $local(strtotime($event['start']['dateTime']))->format('Y-m-d')) {
            throw new GoogleException($otherDay);
        }
        $was = $local(strtotime($master['start']['dateTime']));
        $start = $was->setTime((int) $local($begin)->format('G'), (int) $local($begin)->format('i'));
        $moment = static fn (\DateTimeImmutable $d): array => ['dateTime' => $d->format(DATE_RFC3339), 'timeZone' => $zone->getName()];
        $r = ['start' => $moment($start), 'end' => $moment($local($start->getTimestamp() + $end - $begin))];
        // Das Ende der Serie gilt bis zum Tagesende, sonst fiele bei späterer Uhrzeit der letzte Termin weg
        $fixed = preg_replace_callback('/UNTIL=(\d{8}T\d{6}Z)/i', static function (array $m) use ($zone, $was): string
        {
            $until = (new \DateTimeImmutable($m[1]))->setTimezone($zone);
            if ($until->format('His') < $was->format('His')) {
                $until = $until->modify('-1 day');
            }
            return 'UNTIL=' . $until->setTime(23, 59, 59)->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
        }, $lines);
        return $fixed === $lines ? $r : $r + ['recurrence' => $fixed];
    }

    /** Google-Termin zu den Feldern title, from, to, time, timeEnd, location */
    public static function fromEvent(array $e, int $max = 200): array
    {
        $r = ['title' => mb_substr(trim((string) ($e['summary'] ?? '')), 0, $max), 'location' => mb_substr(trim((string) ($e['location'] ?? '')), 0, $max)];
        if (isset($e['start']['date'])) {
            return $r + ['from' => $e['start']['date'], 'to' => max($e['start']['date'], Holidays::addDays($e['end']['date'] ?? $e['start']['date'], -1)), 'time' => '', 'timeEnd' => ''];
        }
        $s = strtotime((string) ($e['start']['dateTime'] ?? ''));
        $t = strtotime((string) ($e['end']['dateTime'] ?? ''));
        if ($s === false) {
            throw new GoogleException('Unerwartete Antwort von Google');
        }
        $t = $t === false ? $s : max($s, $t);
        return $r + ['from' => date('Y-m-d', $s), 'to' => date('Y-m-d', $t), 'time' => date('H:i', $s), 'timeEnd' => date('H:i', $t)];
    }

    /** Legt einen Termin an. $id verhindert, dass ein wiederholter Versuch ihn doppelt anlegt. */
    public function insert(string $id, array $new, string $repeat, string $until): void
    {
        $body = ['id' => $id, 'summary' => $new['title'], 'location' => $new['location']];
        if ($new['time'] === '') {
            $body += ['start' => ['date' => $new['from']], 'end' => ['date' => Holidays::addDays($new['to'], 1)]];
        } else {
            $body += ['start' => ['dateTime' => $new['from'] . 'T' . $new['time'] . ':00', 'timeZone' => $this->timezone],
                'end' => ['dateTime' => $new['to'] . 'T' . $new['timeEnd'] . ':00', 'timeZone' => $this->timezone]];
        }
        $rule = ['week' => 'WEEKLY', '2week' => 'WEEKLY;INTERVAL=2', '4week' => 'WEEKLY;INTERVAL=4', 'month' => 'MONTHLY', 'year' => 'YEARLY'][$repeat] ?? '';
        if ($rule !== '') {
            if ($until !== '') {
                // Bei Uhrzeiten verlangt der Standard UTC, bei ganztägigen Terminen ein Datum
                $rule .= ';UNTIL=' . ($new['time'] === '' ? str_replace('-', '', $until) : gmdate('Ymd\THis\Z', Planner::at($until, 1440) - 1));
            }
            $body['recurrence'] = ['RRULE:FREQ=' . $rule];
        }
        $this->call('POST', '/events?sendUpdates=none', json_encode($body, JSON_UNESCAPED_UNICODE), [409]);
    }

    private function pages(string $path, array $query, ?string &$role = null): \Generator
    {
        $page = '';
        for ($i = 0; $i < 20; $i++) {
            $q = $query + ['maxResults' => 2500] + ($page === '' ? [] : ['pageToken' => $page]);
            $r = $this->call('GET', $path . '?' . http_build_query($q));
            $role = (string) ($r['accessRole'] ?? '');
            yield from $r['items'] ?? [];
            $page = (string) ($r['nextPageToken'] ?? '');
            if ($page === '') {
                return;
            }
        }
        // Eine unvollständige Liste dürfte sonst wie gelöschte Termine aussehen
        throw new GoogleException('Google liefert zu viele Termine');
    }

    /** null bei einem der erwarteten Fehlercodes */
    private function call(string $method, string $path, ?string $body = null, array $expected = []): ?array
    {
        $url = self::$api . rawurlencode($this->calendar) . $path;
        for ($try = 0; ; $try++) {
            if ($this->token === '') {
                $this->token = $this->authorize();
            }
            $headers = ['Authorization: Bearer ' . $this->token];
            if ($body !== null) {
                $headers[] = 'Content-Type: application/json';
            }
            [$code, $answer] = ($this->http)($method, $url, $headers, $body);
            if ($code === 401 && $try === 0) {
                $this->token = '';
                continue;
            }
            break;
        }
        if ($code >= 200 && $code < 300) {
            return json_decode($answer, true) ?: [];
        }
        if (in_array($code, $expected, true)) {
            return null;
        }
        $error = json_decode($answer, true)['error'] ?? [];
        $reason = is_array($error) ? (string) ($error['errors'][0]['reason'] ?? '') : '';
        throw new GoogleException(match (true) {
            $reason === 'accessNotConfigured' => 'Die Google Calendar API ist im Google-Projekt noch nicht aktiviert',
            in_array($reason, ['rateLimitExceeded', 'userRateLimitExceeded', 'quotaExceeded'], true) || $code === 429 => 'Google nimmt gerade keine weiteren Anfragen an, der nächste Abruf versucht es erneut',
            $code === 404 => 'Noch nicht freigegeben für ' . $this->email,
            $code === 403 => 'Google erlaubt das nicht. Bitte den Kalender mit "Termine ändern" für ' . $this->email . ' freigeben',
            default       => 'Google antwortet mit HTTP ' . $code
        }, in_array($code, [403, 404], true) && !str_contains($reason, 'Exceeded') ? $code : 0);
    }

    private function authorize(): string
    {
        $b64 = static fn (string $x): string => rtrim(strtr(base64_encode($x), '+/', '-_'), '=');
        $now = time();
        $jwt = $b64('{"alg":"RS256","typ":"JWT"}') . '.' . $b64(json_encode([
            'iss'   => $this->email,
            'scope' => 'https://www.googleapis.com/auth/calendar.events',
            'aud'   => 'https://oauth2.googleapis.com/token',
            'iat'   => $now - 30,
            'exp'   => $now + 3300
        ], JSON_UNESCAPED_SLASHES));
        $signature = '';
        if (!@openssl_sign($jwt, $signature, $this->key, OPENSSL_ALGO_SHA256)) {
            throw new GoogleException('Der private Schlüssel in der Schlüsseldatei ist beschädigt');
        }
        [$code, $answer] = ($this->http)('POST', self::$auth, ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $jwt . '.' . $b64($signature)
        ]));
        $token = (string) (json_decode($answer, true)['access_token'] ?? '');
        if ($code !== 200 || $token === '') {
            throw new GoogleException($code === 400 || $code === 401
                ? 'Google lehnt den Schlüssel ab. Er wurde gelöscht oder die Uhrzeit des Symcon-Servers ist falsch'
                : 'Anmeldung bei Google fehlgeschlagen (HTTP ' . $code . ')');
        }
        return $token;
    }
}
