<?php

// Nachbildung der benutzten Teile von Google Calendar für die Tests (PHP-Webserver, Zustand in einer Datei).
// Aufbau der Datei: cals => Kalender-ID => [role, events => ID => Termin], fail => HTTP-Code, log => Anfragen
$file = getenv('MOCK_FILE');
$db = json_decode((string) file_get_contents($file), true);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
$body = file_get_contents('php://input');
$reply = static function (int $code, array $data) use (&$db, $file): never
{
    file_put_contents($file, json_encode($db), LOCK_EX);
    http_response_code($code);
    header('Content-Type: application/json');
    echo $code === 204 ? '' : json_encode($data);
    exit;
};
$error = static fn (int $code, string $reason) => $reply($code, ['error' => ['code' => $code, 'errors' => [['reason' => $reason]]]]);

if ($path === '/token') {
    parse_str($body, $form);
    [$h, $c, $s] = explode('.', $form['assertion']);
    $dec = static fn (string $x): string => base64_decode(strtr($x, '-_', '+/'));
    $ok = openssl_verify("$h.$c", $dec($s), file_get_contents(getenv('MOCK_PUB')), OPENSSL_ALGO_SHA256) === 1;
    $claims = json_decode($dec($c), true);
    $ok && $claims['exp'] - $claims['iat'] <= 3600 && $claims['iss'] === 'symcon@test.iam.gserviceaccount.com'
        ? $reply(200, ['access_token' => 'T1', 'expires_in' => 3599]) : $reply(400, ['error' => 'invalid_grant']);
}
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer T1') {
    $error(401, 'authError');
}
if (!empty($db['fail'])) {
    $error($db['fail'], 'backendError');
}
if (!preg_match('#^/cal/([^/]+)/events(?:/([^/]+))?$#', $path, $m) || !isset($db['cals'][rawurldecode($m[1])])) {
    $error(404, 'notFound');
}
$cal = &$db['cals'][rawurldecode($m[1])];
$id = rawurldecode($m[2] ?? '');
if ($method !== 'GET') {
    $db['log'][] = [$method, $id, json_decode($body, true), $_GET];
    if ($cal['role'] === 'reader') {
        $error(403, 'requiredAccessLevel');
    }
}

// Wöchentliche Serien in einzelne Termine auflösen, geänderte Einzeltermine haben Vorrang
$all = [];
foreach ($cal['events'] as $key => $e) {
    if (!isset($e['recurrence'])) {
        $all[$key] = $e;
        continue;
    }
    $timed = isset($e['start']['dateTime']);
    $zone = new DateTimeZone($e['start']['timeZone'] ?? 'Europe/Berlin');
    $start = (new DateTimeImmutable($e['start']['dateTime'] ?? $e['start']['date'], $zone))->setTimezone($zone);
    $length = strtotime($e['end']['dateTime'] ?? $e['end']['date']) - strtotime($e['start']['dateTime'] ?? $e['start']['date']);
    $until = preg_match('/UNTIL=(\w+)/', implode(' ', $e['recurrence']), $u) ? strtotime($u[1]) : $start->getTimestamp() + 86400 * 100;
    for ($d = $start; $d->getTimestamp() <= $until; $d = $d->modify('+7 days')) {
        $one = $key . '_' . gmdate('Ymd\THis\Z', $d->getTimestamp());
        $end = $timed ? (new DateTimeImmutable('@' . ($d->getTimestamp() + $length)))->setTimezone($zone) : $d->modify('+' . round($length / 86400) . ' days');
        $format = static fn (DateTimeImmutable $x): array => $timed ? ['dateTime' => $x->format(DATE_RFC3339), 'timeZone' => $zone->getName()] : ['date' => $x->format('Y-m-d')];
        $all[$one] = $cal['events'][$one] ?? array_diff_key(['id' => $one, 'recurringEventId' => $key, 'start' => $format($d), 'end' => $format($end)] + $e, ['recurrence' => 1]);
    }
}

if ($method === 'POST') {
    $e = json_decode($body, true);
    if (!preg_match('/^[a-v0-9]{5,1024}$/', $e['id'])) {
        $error(400, 'invalid');
    }
    if (isset($cal['events'][$e['id']])) {
        $error(409, 'duplicate');
    }
    $cal['events'][$e['id']] = $e;
    $reply(200, $e);
}
$known = $cal['events'][$id] ?? $all[$id] ?? null;
if ($id !== '' && ($known === null || ($method !== 'GET' && ($known['status'] ?? '') === 'cancelled'))) {
    $error($known === null ? 404 : 410, 'notFound');
}
if ($method === 'PATCH') {
    $merge = static function (array $a, array $b) use (&$merge): array
    {
        foreach ($b as $k => $v) {
            if ($v === null) {
                unset($a[$k]);
            } else {
                $a[$k] = is_array($v) && !array_is_list($v) ? $merge($a[$k] ?? [], $v) : $v;
            }
        }
        return $a;
    };
    $cal['events'][$id] = $merge($known, json_decode($body, true));
    $reply(200, $cal['events'][$id]);
}
if ($method === 'DELETE') {
    if (isset($known['recurringEventId'])) {
        $cal['events'][$id] = ['status' => 'cancelled'] + $known;
    } else {
        $cal['events'] = array_filter($cal['events'], static fn (array $e): bool => $e['id'] !== $id && ($e['recurringEventId'] ?? '') !== $id);
    }
    $reply(204, []);
}
if ($id !== '') {
    $reply(200, $known);
}
$reply(200, ['accessRole' => $cal['role'], 'items' => array_values(array_filter($all, static fn (array $e): bool => ($e['status'] ?? '') !== 'cancelled'
    && strtotime($e['start']['dateTime'] ?? $e['start']['date']) < strtotime($_GET['timeMax'])))]);
