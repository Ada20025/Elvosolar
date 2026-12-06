<?php
// cron_worker.php — plánovač notifikácií pre ElvoControll
// ---------------------------------------------------------------------------
// Prečo: alerty (offline zariadenie, nízke SOC, vysoká teplota, chyba striedača,
// denný súhrn, záporná cena) sa vyhodnocujú len vtedy, keď niekto otvorí appku.
// Keď je appka zatvorená, nikto /api/cron/notifications nezavolá → žiadny push.
// Tento worker beží ako samostatný proces vedľa web servera a volá cron endpoint
// každých CRON_INTERVAL sekúnd (default 300 s). Push tak príde aj vtedy, keď je
// appka (aj prehliadač) zatvorená.
//
// Dva režimy:
//   1) php cron_worker.php            → nekonečná slučka (Docker/Railway, štartuje
//                                       sa automaticky z Dockerfile)
//   2) php cron_worker.php --once     → jeden beh a koniec (cron na hostingu,
//                                       napr. WebSupport: nastav ho na každých 5 min)
//
// Premenné prostredia:
//   CRON_INTERVAL  – interval v sekundách (min 60, default 300) — len pre slučku
//   CRON_SECRET    – ak je nastavený, pošle sa v hlavičke X-Cron-Key
//   PORT           – port lokálneho web servera pre slučku (default 8080)
//   APP_BASE_PATH  – ak appka nebeží v koreni domény (napr. /app)
// ---------------------------------------------------------------------------

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$once = in_array('--once', $argv ?? [], true);
$base = rtrim(trim((string)(getenv('APP_BASE_PATH') ?: '')), '/');
$secret = trim((string)(getenv('CRON_SECRET') ?: ''));

function elvo_cron_log($msg)
{
    fwrite(STDERR, '[CRON ' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL);
}

// ── Režim --once: spustí cron endpoint priamo v tomto procese ───────────────
// (bez HTTP a bez potreby poznať verejnú adresu — funguje aj na shared hostingu)
if ($once) {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = ($base !== '' ? $base : '') . '/api/cron/notifications';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';   // lokálne spustenie → prejde cron auth
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['SERVER_NAME'] = 'localhost';
    $_GET = ['key' => $secret];
    $_POST = [];
    $_REQUEST = $_GET;
    if ($secret !== '') $_SERVER['HTTP_X_CRON_KEY'] = $secret;
    require __DIR__ . '/index.php';
    exit;
}

// ── Režim slučka: periodicky volá lokálny web server ────────────────────────
$interval = (int)(getenv('CRON_INTERVAL') ?: 300);
if ($interval < 60) $interval = 60;

$port = trim((string)(getenv('PORT') ?: '8080'));
$url = 'http://127.0.0.1:' . $port . $base . '/api/cron/notifications';

function elvo_cron_run($url, $secret)
{
    $headers = "Accept: application/json\r\nUser-Agent: ElvoControll-Cron/1.0\r\n";
    if ($secret !== '') $headers .= "X-Cron-Key: " . $secret . "\r\n";
    $ctx = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => $headers,
        'content' => '',
        'timeout' => 60,
        'ignore_errors' => true,
    ]]);
    $resp = @file_get_contents($url, false, $ctx);
    $code = 0;
    if (isset($http_response_header) && is_array($http_response_header)) {
        foreach ($http_response_header as $h) {
            if (preg_match('#HTTP/\S+\s+(\d+)#', $h, $m)) { $code = (int)$m[1]; break; }
        }
    }
    return [$code, (string)$resp];
}

elvo_cron_log('worker štart, interval ' . $interval . ' s, cieľ ' . $url);

// Prvý beh až keď web server odpovie (kontajner často štartuje oba procesy naraz).
$ready = false;
for ($i = 0; $i < 30; $i++) {
    [$code] = elvo_cron_run($url, $secret);
    if ($code > 0) { $ready = true; break; }
    sleep(2);
}
if (!$ready) elvo_cron_log('web server zatiaľ neodpovedá — skúšam ďalej v cykle');

while (true) {
    try {
        [$code, $body] = elvo_cron_run($url, $secret);
        if ($code >= 200 && $code < 300) {
            elvo_cron_log('OK ' . substr($body, 0, 400));
        } elseif ($code === 403) {
            elvo_cron_log('HTTP 403 — CRON_SECRET sa nezhoduje so serverom (nastav rovnakú hodnotu v oboch)');
        } elseif ($code === 0) {
            elvo_cron_log('server neodpovedá, skúsim o ' . $interval . ' s');
        } else {
            elvo_cron_log('HTTP ' . $code . ' ' . substr($body, 0, 200));
        }
    } catch (Throwable $e) {
        elvo_cron_log('chyba: ' . $e->getMessage());
    }
    sleep($interval);
}
