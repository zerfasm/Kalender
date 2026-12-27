<?php

// Nachbildung der benutzten Teile von Google Calendar für die Tests (PHP-Webserver, Zustand in einer Datei)
$file = getenv('MOCK_FILE');
$db = json_decode((string) @file_get_contents($file), true) ?: ['events' => [], 'log' => [], 'role' => 'writer', 'tick' => 0];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
$body = file_get_contents('php://input');
$reply = static function (int $code, array $data) use (&$db, $file): never
{
    file_put_contents($file, json_encode($db));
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
    $db['log'][] = 'token';
    $ok && $claims['exp'] - $claims['iat'] <= 3600 && $claims['iss'] === 'symcon@test.iam.gserviceaccount.com'
        ? $reply(200, ['access_token' => 'T1', 'expires_in' => 3599]) : $reply(400, ['error' => 'invalid_grant']);
}
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer T1') {
    $error(401, 'authError');
}
if (!preg_match('#^/cal/([^/]+)/events(?:/([^/]+))?(/instances)?$#', $path, $m) || rawurldecode($m[1]) !== 'test+x@example.com') {
    $error(404, 'notFound');
}
$id = $m[2] ?? '';
$db['log'][] = $method . ($id === '' ? '' : ' id') . (isset($m[3]) ? ' instances' : '');
$db['tick']++;
if ($method === 'POST' || $method === 'PUT') {
    if ($db['role'] === 'reader') {
        $error(403, 'requiredAccessLevel');
    }
    $e = json_decode($body, true);
    $id = $method === 'PUT' ? $id : $e['id'];
    if (!preg_match('/^[a-v0-9]{5,1024}$/', $id)) {
        $error(400, 'invalid');
    }
    if ($method === 'POST' && isset($db['events'][$id])) {
        $error(409, 'duplicate');
    }
    if ($method === 'PUT' && !isset($db['events'][$id])) {
        $error(404, 'notFound');
    }
    $e['updated'] = 'u' . $db['tick'];
    $db['events'][$id] = $e;
    $reply(200, $e);
}
if ($method === 'DELETE') {
    if (($db['events'][$id]['status'] ?? 'cancelled') === 'cancelled') {
        $error(410, 'deleted');
    }
    $db['events'][$id]['status'] = 'cancelled';
    $reply(204, []);
}
if (isset($m[3])) {
    $reply(200, ['items' => $db['instances'] ?? []]);
}
if ($id !== '') {
    isset($db['events'][$id]) ? $reply(200, $db['events'][$id]) : $error(404, 'notFound');
}
$items = array_values(array_filter($db['events'], static fn (array $e): bool => $e['status'] !== 'cancelled'
    && (!isset($_GET['privateExtendedProperty']) || $_GET['privateExtendedProperty'] === 'kalenderplus=' . $e['extendedProperties']['private']['kalenderplus'])));
$reply(200, ['accessRole' => $db['role'], 'items' => $items]);
