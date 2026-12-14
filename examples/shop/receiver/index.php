<?php

declare(strict_types=1);

// A customer's receiver. Each path is one way an endpoint behaves:
//
//   /ok        answers 200
//   /slow      answers 200 after 1 second, inside the relay's timeout
//   /flaky     answers 500 to the first two attempts of a message, then 200
//   /timeout   answers after 5 seconds, past the relay's timeout
//   /down      always answers 500
//   /gone      answers 410: the customer removed the endpoint
//   /throttled answers 429 with Retry-After: 3 to the first attempt of a message, then 200
//   /crowded   answers 200 after half a second; served by its own copy, see compose.yaml
//
// Every request is checked with Webhook::verify() and logged; GET /log returns the log.

use IanFoxDev\WebhookOutbox\Exception\VerificationFailed;
use IanFoxDev\WebhookOutbox\Webhook;

require __DIR__.'/../vendor/autoload.php';

const LOG = '/tmp/receiver.log';

$path = trim((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
if ($path === 'health') {
    echo 'ok';

    return;
}
if ($path === 'log') {
    header('Content-Type: application/json');
    $lines = is_file(LOG) ? file(LOG, FILE_IGNORE_NEW_LINES) : [];
    echo '[', implode(',', $lines), "]\n";

    return;
}

$secrets = json_decode((string) file_get_contents('/secrets/secrets.json'), true, flags: JSON_THROW_ON_ERROR);
if (!isset($secrets[$path])) {
    http_response_code(404);

    return;
}

$body = (string) file_get_contents('php://input');
$headers = getallheaders();
$started = microtime(true);
$entry = [
    'scenario' => $path,
    'id' => $headers['Webhook-Id'] ?? $headers['webhook-id'] ?? null,
    // Two while the endpoint's secret rotates: the new one and the old one.
    'signatures' => count(preg_split('/\s+/', trim((string) ($headers['Webhook-Signature'] ?? $headers['webhook-signature'] ?? '')), -1, PREG_SPLIT_NO_EMPTY)),
];
try {
    $entry['event'] = (new Webhook($secrets[$path]))->verify($body, $headers);
    $entry['verified'] = true;
} catch (VerificationFailed $e) {
    $entry['verified'] = false;
    $entry['error'] = $e->getMessage();
}

match ($path) {
    'slow' => sleep(1),
    'timeout' => sleep(5),
    'crowded' => usleep(500_000),
    default => null,
};
$status = match ($path) {
    'ok', 'slow', 'timeout', 'crowded' => 200,
    'flaky' => attempt((string) $entry['id']) <= 2 ? 500 : 200,
    'throttled' => attempt((string) $entry['id']) === 1 ? 429 : 200,
    'down' => 500,
    'gone' => 410,
};
if (!$entry['verified']) {
    $status = 400;
}
$entry['status'] = $status;
$entry['started'] = $started;
$entry['finished'] = microtime(true);
file_put_contents(LOG, json_encode($entry, JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);

http_response_code($status);
if ($status === 429) {
    header('Retry-After: 3');
}
echo $status < 300 ? "thanks\n" : "no\n";

// attempt counts the requests seen for one message id, across server workers.
function attempt(string $id): int
{
    $file = '/tmp/attempts-'.hash('sha256', $id);
    $f = fopen($file, 'c+');
    flock($f, LOCK_EX);
    $n = (int) stream_get_contents($f) + 1;
    ftruncate($f, 0);
    rewind($f);
    fwrite($f, (string) $n);
    flock($f, LOCK_UN);
    fclose($f);

    return $n;
}
