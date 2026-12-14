<?php

declare(strict_types=1);

// End-to-end check of the example: places orders through the shop, waits for the
// relay, then compares what each receiver endpoint got with the delivery log.
// Run with `docker compose run --rm e2e`; exits 1 on the first failed check.

const SHOP = 'http://shop:8000';
const RECEIVER = 'http://receiver:8000';
const CROWD = 'http://crowd:8000';
const RELAY = 'http://relay:8080';

$pdo = new PDO((string) getenv('DATABASE_DSN'), options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

/** @return array{int, array<string, mixed>} */
function post(string $url, array $form): array
{
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => 'Content-Type: application/x-www-form-urlencoded',
        'content' => http_build_query($form),
        'ignore_errors' => true,
    ]]);
    $body = file_get_contents($url, false, $context);
    preg_match('{^HTTP/\S+ (\d+)}', $http_response_header[0], $m);

    return [(int) $m[1], json_decode((string) $body, true, flags: JSON_THROW_ON_ERROR)];
}

function check(bool $ok, string $what): void
{
    echo ($ok ? 'ok   ' : 'FAIL ').$what."\n";
    if (!$ok) {
        exit(1);
    }
}

/** @return array<string, mixed>|false */
function delivery(PDO $pdo, string $message): array|false
{
    $q = $pdo->prepare('SELECT d.id, d.status, d.attempts, e.disabled_at, e.disabled_reason
        FROM webhook_deliveries d JOIN webhook_endpoints e ON e.id = d.endpoint_id
        WHERE d.message_id = ?');
    $q->execute([$message]);

    return $q->fetch(PDO::FETCH_ASSOC);
}

/** @return list<array<string, mixed>> */
function attempts(PDO $pdo, int $delivery): array
{
    $q = $pdo->prepare('SELECT status_code, error, duration_ms, extract(epoch FROM started_at)::float8 AS started
        FROM webhook_attempts WHERE delivery_id = ? ORDER BY id');
    $q->execute([$delivery]);

    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** Waits until every message is delivered or given up on, or the endpoint is disabled. */
function settle(PDO $pdo, array $messages, int $seconds): bool
{
    $settled = static function () use ($pdo, $messages): bool {
        foreach ($messages as $message) {
            $d = delivery($pdo, $message);
            if ($d === false || ($d['status'] === 'pending' && $d['disabled_at'] === null)) {
                return false;
            }
        }

        return true;
    };
    for ($deadline = time() + $seconds; !$settled() && time() < $deadline;) {
        usleep(250_000);
    }

    return $settled();
}

/** @return list<array<string, mixed>> what one receiver got, in the order it answered */
function received(string $receiver): array
{
    return json_decode((string) file_get_contents($receiver.'/log'), true, flags: JSON_THROW_ON_ERROR);
}

/** Runs the relay's CLI, as an operator would, and returns its output. */
function relay(string ...$args): string
{
    $p = proc_open(['webhook-outbox-relay', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    if (proc_close($p) !== 0) {
        echo $err;
        check(false, 'webhook-outbox-relay '.implode(' ', $args));
    }

    return (string) $out;
}

$count = static fn (string $table): int => (int) $pdo->query("SELECT count(*) FROM $table")->fetchColumn();
// The checks count attempts and metrics from zero, and /gone stays disabled after a run.
check($count('orders') === 0, 'a fresh stack (docker compose down -v, then up)');

// One order per scenario. The customer is the scenario, see shop/setup.php.
$messages = [];
foreach (['ok', 'slow', 'flaky', 'timeout', 'down', 'gone', 'throttled'] as $scenario) {
    [$status, $body] = post(SHOP.'/orders', ['customer' => $scenario, 'total' => 1999]);
    check($status === 201, "order for $scenario accepted");
    $messages[$scenario] = $body['message'];
}

// A checkout that fails after the insert leaves neither the order nor the message.
[$orders, $queued] = [$count('orders'), $count('webhook_messages')];
[$status] = post(SHOP.'/orders', ['customer' => 'ok', 'total' => 500, 'fail' => 1]);
check($status === 503, 'failed checkout answers 503');
check($count('orders') === $orders && $count('webhook_messages') === $queued, 'failed checkout left no order and no message');

// With a 1s,3s schedule and a 2s timeout the slowest, /timeout, takes three timeouts
// and two pauses: about 10 seconds.
check(settle($pdo, $messages, 30), 'every delivery settled within 30 seconds');

$received = received(RECEIVER);
$got = static fn (string $scenario): array => array_values(array_filter($received, static fn (array $r): bool => $r['scenario'] === $scenario));
$codes = static fn (array $attempts): array => array_map(static fn (array $a): ?int => $a['status_code'], $attempts);

check(array_filter($received, static fn (array $r): bool => !$r['verified']) === [], 'receiver verified the signature of every request');
check(array_filter($received, static fn (array $r): bool => $r['id'] !== $messages[$r['scenario']]) === [], 'every request carried the message id from send() as webhook-id');

$ok = $got('ok');
check(count($ok) === 1 && $ok[0]['event']['type'] === 'order.placed' && $ok[0]['event']['data']['total'] === 1999, 'ok: order.placed arrived once with the order');
check(delivery($pdo, $messages['ok'])['status'] === 'succeeded', 'ok: delivery succeeded');

$d = delivery($pdo, $messages['slow']);
$a = attempts($pdo, $d['id']);
check($d['status'] === 'succeeded' && count($a) === 1 && $a[0]['duration_ms'] >= 1000, 'slow: one attempt of a second or more, succeeded');

$d = delivery($pdo, $messages['flaky']);
check($d['status'] === 'succeeded' && $codes(attempts($pdo, $d['id'])) === [500, 500, 200], 'flaky: 500, 500, then 200');

$d = delivery($pdo, $messages['timeout']);
$a = attempts($pdo, $d['id']);
check($d['status'] === 'failed' && $codes($a) === [null, null, null], 'timeout: three attempts without a response, failed');
check(str_contains((string) $a[0]['error'], 'Timeout') || str_contains((string) $a[0]['error'], 'deadline'), 'timeout: attempt error names the timeout');

$d = delivery($pdo, $messages['down']);
check($d['status'] === 'failed' && $codes(attempts($pdo, $d['id'])) === [500, 500, 500], 'down: 500 three times, failed');

$d = delivery($pdo, $messages['gone']);
check($d['status'] === 'pending' && $codes(attempts($pdo, $d['id'])) === [410], 'gone: one attempt, delivery waits');
check(str_contains((string) $d['disabled_reason'], '410'), 'gone: endpoint disabled for the 410');

$d = delivery($pdo, $messages['throttled']);
$a = attempts($pdo, $d['id']);
check($d['status'] === 'succeeded' && $codes($a) === [429, 200], 'throttled: 429, then 200');
check(str_contains((string) $a[0]['error'], 'Retry-After: 3'), 'throttled: attempt error records the Retry-After header');
$pause = (float) $a[1]['started'] - (float) $a[0]['started'] - $a[0]['duration_ms'] / 1000;
check($pause >= 2.9, sprintf('throttled: waited %.1fs as Retry-After asked, not the 1s of the schedule', $pause));

// A burst for one slow endpoint, then an order for another. The relay has 4 request
// slots and gives one endpoint at most 2, so ok does not wait behind the burst.
$burst = [];
for ($i = 0; $i < 12; ++$i) {
    [$status, $body] = post(SHOP.'/orders', ['customer' => 'crowded', 'total' => 100 + $i]);
    if ($status === 201) {
        $burst[] = $body['message'];
    }
}
check(count($burst) === 12, '12 orders for crowded accepted');
[, $body] = post(SHOP.'/orders', ['customer' => 'ok', 'total' => 2500]);
$after = $body['message'];
check(settle($pdo, [...$burst, $after], 30), 'crowded: the burst of 12 settled within 30 seconds');

$starts = [];
foreach ($burst as $message) {
    $d = delivery($pdo, $message);
    $a = attempts($pdo, $d['id']);
    if ($d['status'] === 'succeeded' && count($a) === 1) {
        $starts[] = (float) $a[0]['started'];
    }
}
check(count($starts) === 12, 'crowded: all 12 succeeded at the first attempt');
$events = [];
foreach (received(CROWD) as $r) {
    $events[] = [$r['started'], 1];
    $events[] = [$r['finished'], -1];
}
sort($events); // at the same instant an end sorts before a start
$inFlight = $most = 0;
foreach ($events as [, $step]) {
    $most = max($most, $inFlight += $step);
}
check(count($events) === 24 && $most <= 2, "crowded: at most 2 requests at once (saw $most)");
$d = delivery($pdo, $after);
check($d['status'] === 'succeeded' && (float) attempts($pdo, $d['id'])[0]['started'] < max($starts), 'ok: sent while the burst for crowded still waited');

// Rotation: the relay signs with the new and the old secret for an hour, so the
// receiver keeps verifying with the old one until it switches.
$secrets = json_decode((string) file_get_contents('/secrets/secrets.json'), true, flags: JSON_THROW_ON_ERROR);
$out = relay('endpoints', 'rotate', 'ep_ok', '-keep', '1h');
check(preg_match('/^secret (whsec_\S+)$/m', $out, $m) === 1 && $m[1] !== $secrets['ok'], 'rotate: printed a new secret');
check(str_contains($out, 'old secret signs until'), 'rotate: the old secret keeps signing');
$byMessage = static fn (string $message): array => array_values(array_filter(received(RECEIVER), static fn (array $r): bool => $r['id'] === $message));

[, $body] = post(SHOP.'/orders', ['customer' => 'ok', 'total' => 3000]);
check(settle($pdo, [$body['message']], 10), 'rotate: order after the rotation delivered');
$r = $byMessage($body['message']);
check(count($r) === 1 && $r[0]['verified'] && $r[0]['signatures'] === 2, 'rotate: two signatures, receiver verified with the old secret');

$secrets['ok'] = $m[1];
file_put_contents('/secrets/secrets.json', json_encode($secrets, JSON_THROW_ON_ERROR));
[, $body] = post(SHOP.'/orders', ['customer' => 'ok', 'total' => 3100]);
check(settle($pdo, [$body['message']], 10), 'rotate: order after the switch delivered');
$r = $byMessage($body['message']);
check(count($r) === 1 && $r[0]['verified'] && $r[0]['signatures'] === 2, 'rotate: receiver verified with the new secret');

// ok, slow, flaky, throttled, the 12 of the burst, ok after it and two after the rotation.
$metrics = (string) file_get_contents(RELAY.'/metrics');
check(str_contains($metrics, 'webhook_outbox_attempts_total{code="2xx",result="succeeded"} 19'), 'relay counts the 19 successful attempts on /metrics');
check(str_contains($metrics, 'webhook_outbox_endpoints_disabled_total{reason="gone"} 1'), 'relay counts the disabled endpoint on /metrics');

echo "all checks passed\n";
