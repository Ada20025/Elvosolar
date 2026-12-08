<?php
// okte_api.php - ceny OKTE (JSON)
// Vždy sťahuje DNES + ZAJTRA a ukladá ich do JEDNÉHO súboru
// OKTE/cache_okte_DNES_ZAJTRA.json. Keď sú dostupné oba dni, ostatné
// cache súbory sa zmažú — šetrí to miesto a nezostávajú duplikáty.
error_reporting(0);
ini_set('display_errors', 0);

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');

date_default_timezone_set('Europe/Bratislava');

// Dátum z URL (bez neho berieme dnešok)
$today = isset($_GET['date']) ? $_GET['date'] : date('Y-m-d');
if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $today)) {
    $today = date('Y-m-d');
}
$tomorrow = date('Y-m-d', strtotime($today . ' +1 day'));

// Ceny patria do priecinka OKTE v koreni webu (ziadne cache/okte).
$cacheDir = __DIR__ . '/OKTE';
if (!is_dir($cacheDir)) @mkdir($cacheDir, 0755, true);
if (!is_dir($cacheDir) || !is_writable($cacheDir)) $cacheDir = __DIR__;
$cacheFile = $cacheDir . '/cache_okte_' . $today . '_' . $tomorrow . '.json';

// Stare cache subory (oba dni uz uplynuli) su zbytocne — zmaz ich, nech
// v priecinku OKTE nezostavaju mesiace stare JSONy a duplikaty.
$todayKey = date('Y-m-d');
foreach ((array)glob($cacheDir . '/cache_okte_*.json') as $staleFile) {
    if (!preg_match('/cache_okte_(\d{4}-\d{2}-\d{2})_(\d{4}-\d{2}-\d{2})\.json$/', $staleFile, $staleM)) continue;
    if ($staleM[2] < $todayKey) @unlink($staleFile);
}

// Presun stareho cache suboru (koren webu alebo povodne cache/okte) do OKTE
foreach ([__DIR__ . '/cache_okte_' . $today . '.json',
          __DIR__ . '/cache/okte/cache_okte_' . $today . '.json'] as $legacyCache) {
    if ($cacheDir !== __DIR__ && file_exists($legacyCache) && !file_exists($cacheFile)) {
        @rename($legacyCache, $cacheFile);
    }
}

// 1. Cache: platí 15 min, alebo keď už obsahuje OBA dni (vtedy sa nemá čo doplniť)
if (file_exists($cacheFile)) {
    $cacheData = @file_get_contents($cacheFile);
    $cached = $cacheData ? json_decode($cacheData, true) : null;
    if (is_array($cached) && !empty($cached['prices'])) {
        $perDay = is_array($cached['days'] ?? null) ? $cached['days'] : [];
        $bothDays = (($perDay[$today] ?? 0) >= 24) && (($perDay[$tomorrow] ?? 0) >= 24);
        if ($bothDays || (time() - (int)@filemtime($cacheFile)) < 900) {
            // Zajtrajší deň ešte nie je → aspoň vymaž staré súbory, nech sa nekopí
            echo $cacheData;
            exit;
        }
    }
}

// 2. Keď cache nie je (alebo je neúplná), stiahneme reálne dáta z OKTE
// Zalozny zdroj cien, ked isot.okte.sk neodpovie: energy-charts.info (zona SK).
function fetchOkteDayFromInternet($day, $userAgent = '') {
    $url = 'https://api.energy-charts.info/price?bzn=SK&start=' . $day . '&end=' . $day;
    $body = null;
    if (function_exists('curl_init')) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 8);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        if ($userAgent !== '') curl_setopt($ch, CURLOPT_USERAGENT, $userAgent);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: application/json']);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code !== 200) $body = null;
    }
    if (!$body && ini_get('allow_url_fopen')) {
        $ctx = stream_context_create([
            'http' => ['method' => 'GET', 'header' => 'Accept: application/json\r\n', 'timeout' => 8],
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
        ]);
        $body = @file_get_contents($url, false, $ctx);
    }
    if (!$body) return null;
    $d = json_decode($body, true);
    if (!is_array($d) || empty($d['unix_seconds']) || empty($d['price'])) return null;
    $rows = [];
    $tsList = (array)$d['unix_seconds'];
    $prList = (array)$d['price'];
    foreach ($tsList as $i => $ts) {
        $p = $prList[$i] ?? null;
        if ($p === null || $p === '') continue;
        $ts = (int)$ts;
        if (date('Y-m-d', $ts) !== $day) continue;
        $period = (int)date('G', $ts) * 4 + intdiv((int)date('i', $ts), 15) + 1;
        $rows[$period] = ['deliveryDay' => $day, 'period' => $period, 'price' => round((float)$p, 2)];
    }
    return empty($rows) ? null : array_values($rows);
}

function fetchOkteDay($day) {
    $url = "https://isot.okte.sk/api/v1/dam/results?deliveryDayFrom=" . $day . "&deliveryDayTo=" . $day;
    $userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

    // cURL metóda dopytovania (HTTP/2 aj HTTP/1.1 — zdieľaný hosting je citlivý)
    if (function_exists('curl_init')) {
        foreach ([CURL_HTTP_VERSION_2_0, CURL_HTTP_VERSION_1_1] as $httpVer) {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
            curl_setopt($ch, CURLOPT_HTTP_VERSION, $httpVer);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_USERAGENT, $userAgent);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Accept: application/json',
                'Accept-Language: sk,cs;q=0.9,en;q=0.8'
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($httpCode === 200 && $response) {
                $rawData = json_decode($response, true);
                if (is_array($rawData)) {
                    $rows = isset($rawData['results']) ? $rawData['results'] : $rawData;
                    if (is_array($rows) && count($rows) > 0) return $rows;
                }
            }
        }
    }

    // Záložná metóda cez súborový stream
    if (ini_get('allow_url_fopen')) {
        $opts = [
            "http" => [
                "method" => "GET",
                "header" => "User-Agent: " . $userAgent . "\r\nAccept: application/json\r\nAccept-Language: sk,cs;q=0.9,en;q=0.8\r\n",
                "timeout" => 10
            ],
            "ssl" => [
                "verify_peer" => false,
                "verify_peer_name" => false,
            ]
        ];
        $context = stream_context_create($opts);
        $response = @file_get_contents($url, false, $context);
        if ($response) {
            $rawData = json_decode($response, true);
            if (is_array($rawData)) {
                $rows = isset($rawData['results']) ? $rawData['results'] : $rawData;
                if (is_array($rows) && count($rows) > 0) return $rows;
            }
        }
    }

    // OKTE neodpovedá → skús ceny zistiť na internete
    $altRows = fetchOkteDayFromInternet($day, $userAgent);
    if (is_array($altRows) && !empty($altRows)) return $altRows;

    return null;
}

$allResults = [];
$todayData = fetchOkteDay($today);
if (is_array($todayData) && !empty($todayData)) {
    $allResults = $todayData;
}
// Zajtrajšie ceny OKTE zverejňuje počas dňa → pýtame ich VŽDY, nie až po 13:00
$tomorrowData = fetchOkteDay($tomorrow);
if (is_array($tomorrowData) && !empty($tomorrowData)) {
    $allResults = array_merge($allResults, $tomorrowData);
}

if (!empty($allResults)) {
    // Chronologické radenie podľa dní a 15-minútových periód, bez duplikátov
    $byKey = [];
    foreach ($allResults as $item) {
        if (!isset($item['price']) || $item['price'] === null || $item['price'] === '') continue;
        $day = substr((string)($item['deliveryDay'] ?? $today), 0, 10);
        $period = (int)($item['period'] ?? 0);
        if ($period < 1 || $period > 96) continue;
        $byKey[$day . '|' . $period] = ['day' => $day, 'period' => $period, 'price' => (float)$item['price']];
    }
    $rows = array_values($byKey);
    usort($rows, function($a, $b) {
        if ($a['day'] === $b['day']) return $a['period'] - $b['period'];
        return strcmp($a['day'], $b['day']);
    });

    if (!empty($rows)) {
        $perDay = [];
        $total = 0; $min = PHP_INT_MAX; $max = PHP_INT_MIN;
        foreach ($rows as $r) {
            $perDay[$r['day']] = ($perDay[$r['day']] ?? 0) + 1;
            $total += $r['price'];
            if ($r['price'] < $min) $min = $r['price'];
            if ($r['price'] > $max) $max = $r['price'];
        }
        $output = [
            'success' => true,
            'date_from' => $today,
            'date_to' => $tomorrow,
            'prices' => array_map(function($r) { return $r['price']; }, $rows),
            'avg' => round($total / count($rows), 2),
            'min' => $min,
            'max' => $max,
            'days' => $perDay,
            'timestamp' => time()
        ];

        $jsonOutput = json_encode($output);

        // Uloženie do jedného JSON súboru pre budúce dopyty
        @file_put_contents($cacheFile, $jsonOutput, LOCK_EX);

        // Oba dni sú v jednom súbore → ostatné (jednodňové, staršie) cache zmaž
        $bothDays = (($perDay[$today] ?? 0) >= 24) && (($perDay[$tomorrow] ?? 0) >= 24);
        if ($bothDays) {
            foreach (array_merge((array)glob($cacheDir . '/cache_okte_*.json'),
                                 (array)glob(__DIR__ . '/cache_okte_*.json')) as $oldFile) {
                if ($oldFile !== $cacheFile) {
                    @unlink($oldFile);
                }
            }
        }

        echo $jsonOutput;
        exit;
    }
}

// Chybový návratový JSON
http_response_code(502);
echo json_encode([
    'success' => false,
    'error' => 'Chyba spojenia s OKTE serverom.'
]);
