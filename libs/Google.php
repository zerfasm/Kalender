<?php

declare(strict_types=1);

namespace KalenderPlus;

require_once __DIR__ . '/Planner.php';

class GoogleException extends \RuntimeException
{
}

/**
 * Schreibzugriff auf einen Google-Kalender über ein Dienstkonto (Service Account).
 * Der Kalender muss für die E-Mail-Adresse des Dienstkontos freigegeben sein.
 */
class Google
{
    public const PREFIX = 'pkal';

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
        if (trim($calendar) === '') {
            throw new GoogleException('Die Kalender-ID fehlt');
        }
        $this->email = (string) $key['client_email'];
        $this->key = (string) $key['private_key'];
        $this->calendar = trim($calendar);
        $this->timezone = $timezone;
        $this->http = $http;
        $this->token = $token;
    }

    /** Aktuelles Zugriffstoken zum Zwischenspeichern */
    public function token(): string
    {
        return $this->token;
    }

    /** Prüft Zugang und Schreibrecht. */
    public function check(): void
    {
        $role = $this->call('GET', '/events?maxResults=1&fields=accessRole')['accessRole'] ?? '';
        if (!in_array($role, ['writer', 'owner', 'writerWithoutPrivateAccess'], true)) {
            throw new GoogleException('Der Kalender ist nur zum Lesen freigegeben. Nötig ist "Termine ändern" für ' . $this->email);
        }
    }

    /** Legt einen Eintrag an oder ändert ihn. Liefert die Antwort von Google. */
    public function save(string $id, array $entry, string $marker, bool $exists): array
    {
        $body = json_encode($this->toEvent($entry, $marker) + ['id' => self::PREFIX . $id], JSON_UNESCAPED_UNICODE);
        // Gelöschte Termine behalten ihre Kennung, deshalb kann beides nötig sein
        foreach ($exists ? ['PUT', 'POST'] : ['POST', 'PUT'] as $method) {
            $r = $this->call($method, $method === 'PUT' ? '/events/' . self::PREFIX . $id : '/events', $body, [404, 409, 410]);
            if ($r !== null) {
                return $r;
            }
        }
        throw new GoogleException('Google hat den Eintrag nicht angenommen');
    }

    public function delete(string $id): void
    {
        $this->call('DELETE', '/events/' . self::PREFIX . $id, null, [404, 410]);
    }

    /** Liefert den Termin oder null, wenn er in Google gelöscht wurde. */
    public function get(string $id): ?array
    {
        $r = $this->call('GET', '/events/' . self::PREFIX . $id, null, [404, 410]);
        return $r === null || ($r['status'] ?? '') === 'cancelled' ? null : $r;
    }

    /** Alle von diesem Modul geschriebenen Termine. @return array<string,array> Kennung => Termin */
    public function own(string $marker): array
    {
        $r = [];
        foreach ($this->pages('/events', ['privateExtendedProperty' => 'kalenderplus=' . $marker]) as $e) {
            $id = (string) ($e['id'] ?? '');
            if (str_starts_with($id, self::PREFIX) && !isset($e['recurringEventId']) && ($e['status'] ?? '') !== 'cancelled') {
                $r[substr($id, strlen(self::PREFIX))] = $e;
            }
        }
        return $r;
    }

    /** Einzelne Vorkommen einer Serie, inklusive in Google verschobener, ohne dort gelöschte. */
    public function instances(string $id, int $from, int $to): array
    {
        $r = [];
        foreach ($this->pages('/events/' . self::PREFIX . $id . '/instances', ['timeMin' => gmdate('Y-m-d\TH:i:s\Z', $from), 'timeMax' => gmdate('Y-m-d\TH:i:s\Z', $to)]) as $e) {
            if (($e['status'] ?? '') !== 'cancelled') {
                $r[] = self::fromEvent($e);
            }
        }
        usort($r, static fn (array $a, array $b): int => [$a['from'], $a['time']] <=> [$b['from'], $b['time']]);
        return $r;
    }

    /** Google-Termin zu den Feldern title, from, to, time, timeEnd, location */
    public static function fromEvent(array $e): array
    {
        $r = ['title' => mb_substr(trim((string) ($e['summary'] ?? '')), 0, 120), 'location' => mb_substr(trim((string) ($e['location'] ?? '')), 0, 120)];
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

    public function toEvent(array $e, string $marker): array
    {
        $r = [
            'summary'            => $e['title'],
            'location'           => $e['location'],
            'status'             => 'confirmed',
            'extendedProperties' => ['private' => ['kalenderplus' => $marker]]
        ];
        if ($e['time'] === '') {
            $r['start'] = ['date' => $e['from']];
            $r['end'] = ['date' => Holidays::addDays($e['to'], 1)];
        } else {
            $r['start'] = ['dateTime' => $e['from'] . 'T' . $e['time'] . ':00', 'timeZone' => $this->timezone];
            $r['end'] = ['dateTime' => $e['to'] . 'T' . $e['timeEnd'] . ':00', 'timeZone' => $this->timezone];
        }
        $rule = ['week' => 'WEEKLY', '2week' => 'WEEKLY;INTERVAL=2', '4week' => 'WEEKLY;INTERVAL=4', 'month' => 'MONTHLY', 'year' => 'YEARLY'][$e['repeat']] ?? '';
        if ($rule !== '') {
            if ($e['until'] !== '') {
                // Bei Uhrzeiten verlangt der Standard UTC, bei ganztägigen Terminen ein Datum
                $rule .= ';UNTIL=' . ($e['time'] === '' ? str_replace('-', '', $e['until']) : gmdate('Ymd\THis\Z', Planner::at($e['until'], 1440) - 1));
            }
            $r['recurrence'] = ['RRULE:FREQ=' . $rule];
        }
        return $r;
    }

    private function pages(string $path, array $query): \Generator
    {
        $page = '';
        for ($i = 0; $i < 20; $i++) {
            $q = $query + ['maxResults' => 2500] + ($page === '' ? [] : ['pageToken' => $page]);
            $r = $this->call('GET', $path . '?' . http_build_query($q));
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
            $code === 404 => 'Kalender nicht gefunden. Bitte Kalender-ID prüfen und den Kalender für ' . $this->email . ' freigeben',
            $code === 403 => 'Keine Berechtigung. Bitte den Kalender mit "Termine ändern" für ' . $this->email . ' freigeben',
            default       => 'Google antwortet mit HTTP ' . $code
        });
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
