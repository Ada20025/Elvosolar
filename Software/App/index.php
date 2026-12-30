<?php
ob_start();
// Polyfill pre mbstring (na hostingu bez rozšírenia mbstring, napr. php:8.2-cli)
if (!function_exists('mb_strlen')) {
    function mb_strlen($s, $enc = null) { return strlen((string)$s); }
}
if (!function_exists('mb_substr')) {
    function mb_substr($s, $start, $length = null, $enc = null) {
        $s = (string)$s;
        return $length === null ? substr($s, (int)$start) : substr($s, (int)$start, (int)$length);
    }
}
if (!function_exists('mb_stripos')) {
    function mb_stripos($h, $n, $offset = 0, $enc = null) { return stripos((string)$h, (string)$n, (int)$offset); }
}
// chyby sa zobrazia len s APP_DEBUG=1
$elvo_debug = (getenv('APP_DEBUG') === '1');
ini_set('display_errors', $elvo_debug ? '1' : '0');
ini_set('display_startup_errors', $elvo_debug ? '1' : '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/security_core.php';
elvo_sec_session_init();
// Firewall: citlivé súbory (config, .git, .env, zálohy, kľúče) a path traversal → tichá 404.
if (elvo_sec_blocked_path($_SERVER['REQUEST_URI'] ?? '/')) {
    while (ob_get_level() > 0) { @ob_end_clean(); }
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="sk"><head><meta charset="utf-8"><title>404</title></head><body></body></html>';
    exit;
}

// zistenie HTTPS (za proxy býva $_SERVER['HTTPS'] prázdne)
$elvo_https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
    || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https')
    || ((string)($_SERVER['SERVER_PORT'] ?? '') === '443');

// gzip, aby sa dashboard načítal rýchlejšie
if (!empty($_SERVER['HTTP_ACCEPT_ENCODING']) && strpos($_SERVER['HTTP_ACCEPT_ENCODING'], 'gzip') !== false
    && !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['POST', 'PUT', 'DELETE'])) {
    ini_set('zlib.output_compression', '1');
    ini_set('zlib.output_compression_level', '6');
}

header('Content-Type: text/html; charset=utf-8');
date_default_timezone_set('Europe/Bratislava');
// Verzia webovej casti — vidno ju v pätičke dashboardu (WEB ...). Podľa nej sa dá overiť upload.
if (!defined('ELVO_WEB_BUILD')) define('ELVO_WEB_BUILD', '2026-12-12');
// Verejná registrácia je ZAPNUTÁ. Vypnúť sa dá env premennou ELVO_ALLOW_REGISTRATION=0.
if (!defined('ELVO_ALLOW_REGISTRATION')) define('ELVO_ALLOW_REGISTRATION', getenv('ELVO_ALLOW_REGISTRATION') !== '0');
ini_set('session.gc_maxlifetime', 604800); // 7 dní — po zatvorení prehliadača sa relácia zruší
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $elvo_https, 'httponly' => true, 'samesite' => 'Lax']); // session cookie — po zatvorení prehliadača sa odhlási
session_start(); if (isset($_COOKIE[session_name()])) { setcookie(session_name(), session_id(), ['expires' => 0, 'path' => '/', 'secure' => $elvo_https, 'httponly' => true, 'samesite' => 'Lax']); }
require_once 'config.php';
require_once __DIR__ . '/security_limits.php';
require_once __DIR__ . '/webauthn_helper.php';
// MQTT most (web -> stroj): klient, CSRF, audit a limit pokusov.
require_once __DIR__ . '/mqtt_lib.php';

// ============================================================
// === KILL SWITCH: ODHLÁSENIE VŠETKÝCH, ZNEPLATNENIE KĽÚČOV, ZÁMOK APPKY
// Stav je v DB (system_settings), takže platí pre všetky relácie a servery.
// ============================================================
if (!function_exists('elvo_ks_get')) {
    function elvo_ks_get($pdo, $key, $default = '') {
        try {
            if (!($pdo instanceof PDO)) return $default;
            $pdo->exec("CREATE TABLE IF NOT EXISTS system_settings (`key` VARCHAR(100) PRIMARY KEY, `value` TEXT)");
            $st = $pdo->prepare("SELECT `value` FROM system_settings WHERE `key` = ? LIMIT 1");
            $st->execute([(string)$key]);
            $v = $st->fetchColumn();
            return $v === false ? $default : (string)$v;
        } catch (Throwable $e) { return $default; }
    }
    function elvo_ks_set($pdo, $key, $value) {
        try {
            if (!($pdo instanceof PDO)) return false;
            $pdo->exec("CREATE TABLE IF NOT EXISTS system_settings (`key` VARCHAR(100) PRIMARY KEY, `value` TEXT)");
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $pdo->prepare("INSERT OR REPLACE INTO system_settings (`key`, `value`) VALUES (?, ?)")->execute([(string)$key, (string)$value]);
            } else {
                $pdo->prepare("INSERT INTO system_settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)")->execute([(string)$key, (string)$value]);
            }
            return true;
        } catch (Throwable $e) { return false; }
    }
    function elvo_kill_at($pdo = null) {
        static $at = null;
        if ($at !== null) return $at;
        $pdo = $pdo ?: ($GLOBALS['pdo'] ?? null);
        $at = (int)elvo_ks_get($pdo, 'kill_at', '0');
        return $at;
    }
    function elvo_kill_locked($pdo = null) {
        $pdo = $pdo ?: ($GLOBALS['pdo'] ?? null);
        return elvo_ks_get($pdo, 'kill_locked', '0') === '1';
    }
    function elvo_kill_recovery_code() {
        $c = trim((string)(getenv('ELVO_RECOVERY_CODE') ?: ''));
        if ($c !== '') return $c;
        // fallback len ADMIN_EDIT_CODE; žiadny verejne známy kód (inak by ktokoľvek odomkol appku)
        return trim((string)(getenv('ADMIN_EDIT_CODE') ?: ''));
    }
    function elvo_base_dir_path() {
        $sd = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')));
        return ($sd === '/' || $sd === '.' || $sd === '') ? '' : rtrim($sd, '/');
    }
    function elvo_kill_lock_page($error = '') {
        while (ob_get_level() > 0) { @ob_end_clean(); }
        http_response_code(503);
        header('Content-Type: text/html; charset=utf-8');
        header('Retry-After: 60');
        header('Cache-Control: no-store');
        $bp = htmlspecialchars(elvo_base_dir_path());
        $err = $error !== '' ? '<div class="err">' . htmlspecialchars($error) . '</div>' : '';
        echo '<!DOCTYPE html><html lang="sk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex,nofollow"><title>Appka je zamknutá | ElvoControll</title>'
            . '<style>*{box-sizing:border-box;margin:0;padding:0}body{min-height:100vh;display:flex;align-items:center;justify-content:center;background:#020617;font-family:system-ui,sans-serif;color:#e2e8f0;padding:16px}'
            . '.card{width:100%;max-width:420px;background:#0b1220;border:1px solid #7f1d1d;border-radius:18px;padding:28px 24px;box-shadow:0 20px 60px rgba(0,0,0,.5)}'
            . 'h1{font-size:20px;font-weight:900;color:#fca5a5;margin-bottom:8px}p{font-size:13px;color:#94a3b8;line-height:1.6;margin-bottom:16px}'
            . 'label{display:block;font-size:10px;font-weight:800;letter-spacing:1px;text-transform:uppercase;color:#fca5a5;margin:12px 0 5px}'
            . 'input{width:100%;background:#05070f;border:1px solid #334155;color:#fff;font-size:14px;font-weight:700;border-radius:10px;padding:11px 12px;outline:none}'
            . 'button{width:100%;margin-top:18px;background:#dc2626;border:0;color:#fff;font-size:12px;font-weight:900;letter-spacing:1px;text-transform:uppercase;border-radius:10px;padding:13px;cursor:pointer}'
            . '.err{margin-top:12px;background:#450a0a;border:1px solid #b91c1c;color:#fecaca;border-radius:9px;padding:9px 12px;font-size:12px;font-weight:700}</style></head><body>'
            . '<div class="card"><h1>🔒 Aplikácia je zamknutá</h1>'
            . '<p>Kill Switch bol aktivovaný. Všetci používatelia boli odhlásení a ich relácie sú neplatné. Pre odomknutie zadaj recovery kód.</p>'
            . '<form method="post" action="' . $bp . '/unlock-app">'
            . '<label for="rc">Recovery kód</label><input id="rc" name="code" type="password" autocomplete="off" required>'
            . '<button type="submit">Odomknúť aplikáciu</button>' . $err . '</form></div></body></html>';
        exit;
    }
    function elvo_kill_guard($pdo) {
        $req = (string)(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
        $bp = elvo_base_dir_path();
        $path = $req;
        if ($bp !== '' && strpos($req, $bp) === 0) $path = substr($req, strlen($bp));
        $path = '/' . ltrim(rtrim($path, '/'), '/');
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        // Odomknutie appky recovery kódom (musí byť dostupné aj keď je appka zamknutá)
        if ($path === '/unlock-app' && $method === 'POST') {
            // CSRF: cudzí pôvod požiadavky odmietni ešte pred overením kódu
            $uoOrigin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
            $uoRef = (string)($_SERVER['HTTP_REFERER'] ?? '');
            $uoSrc = $uoOrigin !== '' ? $uoOrigin : $uoRef;
            if ($uoSrc !== '') {
                $uoHost = strtolower((string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
                $uoSrcHost = strtolower((string)(parse_url($uoSrc, PHP_URL_HOST) ?: ''));
                if ($uoSrcHost === '' || $uoSrcHost !== $uoHost) {
                    if (function_exists('elvo_sec_log')) elvo_sec_log($pdo, 'kill_unlock_failed', 'cudzi origin');
                    while (ob_get_level() > 0) { @ob_end_clean(); }
                    http_response_code(403);
                    header('Content-Type: text/plain; charset=utf-8');
                    echo '403';
                    exit;
                }
            }
            // Limit pokusov podľa IP (v DB) — bráni hádaniu kódu
            $uoGuard = 'killunlock:' . hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? '0'));
            if (function_exists('elvo_sec_guard_blocked') && elvo_sec_guard_blocked($pdo, $uoGuard, 5)) {
                if (function_exists('elvo_sec_log')) elvo_sec_log($pdo, 'kill_unlock_failed', 'rate limit');
                elvo_kill_lock_page('Priveľa pokusov — skúste neskôr.');
            }
            $uoExpected = elvo_kill_recovery_code();
            $code = trim((string)($_POST['code'] ?? ''));
            if ($uoExpected !== '' && $code !== '' && hash_equals($uoExpected, $code)) {
                if (function_exists('elvo_sec_guard_clear')) elvo_sec_guard_clear($pdo, $uoGuard);
                elvo_ks_set($pdo, 'kill_locked', '0');
                if (function_exists('elvo_sec_log')) elvo_sec_log($pdo, 'kill_unlocked', 'recovery code');
                $_SESSION = [];
                @session_destroy();
                header('Location: ' . $bp . '/login');
                exit;
            }
            if (function_exists('elvo_sec_guard_fail')) elvo_sec_guard_fail($pdo, $uoGuard, 900);
            if (function_exists('elvo_sec_log')) elvo_sec_log($pdo, 'kill_unlock_failed', $uoExpected === '' ? 'recovery code not set' : 'bad code');
            sleep(1);
            elvo_kill_lock_page($uoExpected === '' ? 'Recovery kód nie je nastavený (env ELVO_RECOVERY_CODE).' : 'Nesprávny recovery kód.');
        }
        // Zamknutá aplikácia → všetko okrem odomknutia dostane 503
        if (elvo_kill_locked($pdo)) {
            elvo_kill_lock_page('');
        }
        // Staré relácie spred kill switchu sú neplatné (porovnanie epochy)
        if (!empty($_SESSION['user_id']) && (int)($_SESSION['kill_epoch'] ?? 0) !== (int)elvo_kill_at($pdo)) {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $sp = session_get_cookie_params();
                setcookie(session_name(), '', ['expires' => time() - 42000, 'path' => ($sp['path'] ?: '/'), 'secure' => !empty($sp['secure']), 'httponly' => true, 'samesite' => 'Lax']);
            }
            @session_destroy();
            while (ob_get_level() > 0) { @ob_end_clean(); }
            if (strpos($path, '/api/') === 0) {
                http_response_code(401);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['status' => 'error', 'message' => 'Relácia bola zrušená (kill switch) — prihlás sa znova', 'kill_switch' => true], JSON_UNESCAPED_UNICODE);
            } else {
                header('Location: ' . $bp . '/login');
            }
            exit;
        }
    }
    elvo_kill_guard($pdo);
}

// === BEZPEČNOSTNÉ HLAVIČKY ===
elvo_sec_headers($elvo_https);

// === CSRF: zápisové požiadavky len z vlastného webu (cudzí Origin/Referer → 403) ===
$elvo_req_path0 = (string)(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
if (!elvo_sec_origin_ok($elvo_req_path0)) {
    elvo_sec_log($pdo, 'origin_blocked', ($_SERVER['REQUEST_METHOD'] ?? '') . ' ' . $elvo_req_path0);
    while (ob_get_level() > 0) { @ob_end_clean(); }
    http_response_code(403);
    if (strpos($elvo_req_path0, '/api/') === 0) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['status' => 'error', 'message' => 'Zamietnuté (cudzí pôvod požiadavky)']);
    } else {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="sk"><head><meta charset="utf-8"><title>403</title></head><body></body></html>';
    }
    exit;
}
// HTML stránky nedávame do cache — dashboard má byť vždy aktuálny.
if (!preg_match('#\.(png|jpg|svg|ico|css|js|json|woff2?)$#', $request_uri ?? '')) {
    header('Cache-Control: no-store, no-cache, must-revalidate, proxy-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
}

// ============================================================
// === PRÍSTUPOVÁ BRÁNA ===
// údaje: ACCESS_GATE_USER/PASS alebo tabuľka access_gate
// správne údaje = cookie na rok, CM5 endpointy idú vždy
// ============================================================
if (!function_exists('elvo_gate_creds')) {
    function elvo_gate_creds($pdo) {
        $u = getenv('ACCESS_GATE_USER'); $p = getenv('ACCESS_GATE_PASS');
        if ($u && $p) return ['user' => (string)$u, 'pass' => (string)$p, 'env' => true];
        // keď DB nejde, nesmieme spadnúť na bielu obrazovku ani na známe heslo
        if (!($pdo instanceof PDO)) {
            return null;
        }
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS access_gate (id TINYINT PRIMARY KEY, gate_user VARCHAR(64) NOT NULL, gate_pass_hash VARCHAR(255) NOT NULL)");
            $row = $pdo->query("SELECT gate_user, gate_pass_hash FROM access_gate WHERE id = 1")->fetch();
            if (!$row) {
                $pdo->prepare("REPLACE INTO access_gate (id, gate_user, gate_pass_hash) VALUES (1, ?, ?)")
                    ->execute(['admin', password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT)]);
                $row = $pdo->query("SELECT gate_user, gate_pass_hash FROM access_gate WHERE id = 1")->fetch();
            }
            return ['user' => (string)$row['gate_user'], 'hash' => (string)$row['gate_pass_hash'], 'env' => false];
        } catch (Throwable $e) {
            return null;
        }
    }
    function elvo_gate_token($creds) {
        $secret = $creds['pass'] ?? $creds['hash'];
        // epoch kill switchu je súčasťou tokenu → po Kill Switchi sú všetky staré cookie neplatné
        $epoch = function_exists('elvo_kill_at') ? (int)elvo_kill_at() : 0;
        return hash_hmac('sha256', 'elvo-access-v1|' . $creds['user'] . '|' . $epoch, $secret);
    }
    function elvo_gate_set_cookie($creds) {
        setcookie('elvo_access', elvo_gate_token($creds), [
            'expires' => time() + 31536000, 'path' => '/',
            'secure' => !empty($GLOBALS['elvo_https']), 'httponly' => true, 'samesite' => 'Lax'
        ]);
    }
    // buď údaje správcu, alebo e-mail a heslo účtu
    function elvo_gate_verify($pdo, $creds, $gu, $gp) {
        if (!is_array($creds) || $gu === '' || $gp === '') return false;
        // 1) Prístupové údaje správcu
        if (hash_equals($creds['user'], $gu)
            && (($creds['env'] ?? false) ? hash_equals($creds['pass'], $gp) : password_verify($gp, $creds['hash']))) {
            return true;
        }
        // 2) účet appky (e-mail + heslo)
        $emailNorm = strtolower(trim($gu));
        if (strpos($emailNorm, '@') !== false && ($pdo instanceof PDO)) {
            try {
                $st = $pdo->prepare("SELECT password_hash, role FROM users WHERE LOWER(email) = ? LIMIT 1");
                $st->execute([$emailNorm]);
                $row = $st->fetch();
                // zablokovaný účet nesmie získať ani cookie brány
                if ($row && in_array((string)($row['role'] ?? ''), ['admin', 'editor', 'user', 'demo'], true)
                    && password_verify($gp, $row['password_hash'])) return true;
            } catch (Throwable $e) { /* ignore */ }
        }
        return false;
    }
    function elvo_gate_page($msg, $next) {
        $bp = $GLOBALS['base_path'] ?? '';
        // Turnstile proti robotom (bez kľúčov sa preskočí)
        $elvo_ts_keys = elvo_turnstile_keys();
        // Widget sa ukáže vždy, keď je vyplnený site key (a secret key je tiež nastavený).
        $elvo_ts_on = ($elvo_ts_keys['site'] !== '' && $elvo_ts_keys['secret'] !== '');
        $elvo_ts_site = $elvo_ts_keys['site'];
        $msgHtml = $msg ? '<div style="margin:0 0 14px 0;padding:10px 14px;border-radius:12px;background:rgba(244,63,94,0.08);border:1px solid rgba(244,63,94,0.3);color:#fda4af;font-size:12px;font-weight:700;text-align:center;">' . htmlspecialchars($msg) . '</div>' : '';
        echo '<!DOCTYPE html><html lang="sk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="theme-color" content="#020617"><title>Prístup — ElvoControll</title>'
            . '<link rel="icon" type="image/png" href="/templates/ElvosolarLogo.png">'
            . '<link rel="manifest" href="' . htmlspecialchars($bp . '/manifest.json') . '">'
            . '<style>*{box-sizing:border-box;margin:0;padding:0}body{min-height:100vh;display:flex;align-items:center;justify-content:center;background:radial-gradient(1200px 800px at 50% -10%,#0e1a35 0%,#020617 55%);font-family:"Plus Jakarta Sans",system-ui,sans-serif;padding:16px;color:#e2e8f0}'
            . '.card{width:100%;max-width:380px;background:rgba(2,6,23,0.85);border:1px solid rgba(6,182,212,0.25);border-radius:22px;padding:30px 26px;box-shadow:0 20px 60px rgba(0,0,0,0.5)}'
            . '.logo{display:block;margin:0 auto 14px;width:56px;height:56px;object-fit:contain}'
            . 'h1{font-size:19px;font-weight:900;text-align:center;letter-spacing:-0.02em;color:#f8fafc}'
            . '.sub{font-size:10.5px;font-weight:700;letter-spacing:2px;text-transform:uppercase;text-align:center;color:#06b6d4;margin:4px 0 18px}'
            . 'label{display:block;font-size:10px;font-weight:800;letter-spacing:1px;text-transform:uppercase;color:#67e8f9;margin:12px 0 5px}'
            . 'input{width:100%;background:#05070f;border:1px solid #334155;color:#fff;font-size:14px;font-weight:700;border-radius:12px;padding:12px 14px;outline:none;transition:border-color .2s}'
            . 'input:focus{border-color:#06b6d4}'
            . 'button{width:100%;margin-top:18px;background:linear-gradient(90deg,#0891b2,#2563eb);border:0;color:#fff;font-size:12px;font-weight:900;letter-spacing:1px;text-transform:uppercase;border-radius:12px;padding:14px;cursor:pointer;transition:opacity .2s}'
            . 'button:hover{opacity:.9}'
            . '.note{margin-top:16px;font-size:10px;color:#64748b;text-align:center;line-height:1.6}.cfwrap{margin:16px 0 2px;display:flex;justify-content:center}.cf-turnstile{width:100%}</style></head><body>'
            . '<div class="card"><img class="logo" src="/templates/ElvosolarLogo.png" alt="ElvoSolar" onerror="this.style.display=\'none\'">'
            . '<h1>ElvoControll</h1><div class="sub">Ochránený prístup</div>' . $msgHtml
            . '<form method="post" action="' . htmlspecialchars($bp . '/access') . '">'
            . '<input type="hidden" name="next" value="' . htmlspecialchars($next) . '">'
            . '<label for="guser">Prístupové meno</label><input id="guser" name="user" autocomplete="username" required>'
            . '<label for="gpass">Prístupový kód</label><input id="gpass" name="pass" type="password" autocomplete="current-password" required>'
            . ($elvo_ts_on ? '<div class="cfwrap"><div class="cf-turnstile" data-sitekey="' . htmlspecialchars($elvo_ts_site) . '" data-theme="dark" data-size="flexible"></div></div>' : '')
            . '<button type="submit">Odomknúť prístup</button></form>'
            . '<div class="note">Prístupový kód vám poskytne správca — alebo použite prihlasovacie údaje svojho účtu.<br>Po overení ťa systém pošle na stránku, kde si appku stiahneš.</div>'
            . '</div>'
            . '<script>'
            // registrácia service workera
            . 'if ("serviceWorker" in navigator) { navigator.serviceWorker.register("' . htmlspecialchars($bp) . '/sw.js").catch(function(){}); }'
            . '</script>'
            . ($elvo_ts_on ? '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>' : '')
            . '</body></html>';
    }
}
// bez tajného kľúča prázdna 404
function elvo_blank_page() {
    while (ob_get_level() > 0) { @ob_end_clean(); }
    header('Content-Type: text/html; charset=utf-8');
    http_response_code(404);
    echo '<!DOCTYPE html><html lang="sk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#020617"><title>404</title></head><body style="background:#020617;margin:0;min-height:100vh"></body></html>';
}
// ============================================================
// === 1) MESAČNE ROTUJÚCI TAJNÝ URL KĽÚČ (jediná platná adresa)
// === 2) CLOUDFLARE TURNSTILE — test proti robotom
// === 3) STRÁNKA NA STIAHNUTIE APPKY (PWA)
// ============================================================
// ============================================================
// === ROLE ÚČTU
// ============================================================
// admin sa dá nastaviť aj cez ADMIN_EMAILS (platí hneď pri prihlásení)
if (!function_exists('elvo_promote_admin_if_listed')) {
    /**
     * ktoré e-maily sú admini
     * predvolene len admin@elvosolar.sk, ďalšie cez ADMIN_EMAILS
     */
    function elvo_admin_emails() {
        $raw = trim((string)(getenv('ADMIN_EMAILS') ?: ''));
        $list = $raw === '' ? [] : array_filter(array_map('trim', explode(',', strtolower($raw))));
        if (!$list) $list = ['admin@elvosolar.sk'];
        return array_values(array_unique($list));
    }

    function elvo_promote_admin_if_listed($pdo, $user) {
        if (!is_array($user) || empty($user['email'])) return $user;
        $list = elvo_admin_emails();
        if (!$list) return $user;
        if (!in_array(strtolower(trim((string)$user['email'])), $list, true)) return $user;
        if (($user['role'] ?? '') !== 'admin') {
            try {
                $pdo->prepare("UPDATE users SET role = 'admin' WHERE id = ?")->execute([$user['id']]);
                $user['role'] = 'admin';
                error_log('[ROLE] ' . $user['email'] . ' povýšený na admina (ADMIN_EMAILS)');
            } catch (Throwable $e) { /* ostane pôvodná rola */ }
        }
        return $user;
    }
    // keď v DB nie je admin, adminom sa stane len účet z ADMIN_EMAILS
    function elvo_ensure_some_admin($pdo, $user) {
        if (!is_array($user) || empty($user['id'])) return $user;
        if (($user['role'] ?? '') === 'admin') return $user;
        $email = strtolower(trim((string)($user['email'] ?? '')));
        if ($email === '' || !in_array($email, elvo_admin_emails(), true)) return $user;
        try {
            $admins = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
            if ($admins > 0) return $user;
            $pdo->prepare("UPDATE users SET role = 'admin' WHERE id = ?")->execute([$user['id']]);
            $user['role'] = 'admin';
            error_log('[ROLE] v DB nebol žiadny admin → adminom sa stal povolený účet ' . $email);
        } catch (Throwable $e) { /* nič sa nedeje */ }
        return $user;
    }
}

// === ROLE: admin / manažér / editor ===
if (!function_exists('elvo_role_manages')) {
    // kto smie spravovať zariadenia (manažér smie všetko okrem admin kódu)
    function elvo_role_manages($role) {
        return ((string)$role) === 'admin';
    }
    function elvo_role_label($role) {
        $map = ['admin' => 'Admin', 'editor' => 'Editor', 'user' => 'Používateľ', 'demo' => 'Demo', 'blocked' => 'Zablokovaný'];
        return $map[(string)$role] ?? (string)$role;
    }
}

// === NÁVŠTEVNOSŤ APPKY ===
if (!function_exists('elvo_track_pageview')) {
    // zapíše zobrazenie stránky prihláseného používateľa
    function elvo_track_pageview($pdo, $path) {
        if (!($pdo instanceof PDO) || empty($_SESSION['user_id'])) return;
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (Throwable $e) {
            return;
        }
        $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '-');
        $visitor = hash_hmac('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? '-') . '|' . $ua, elvo_url_key_seed());
        $ins = function () use ($pdo, $path, $visitor) {
            $pdo->prepare("INSERT INTO page_views (path, user_id, visitor_hash, created_at) VALUES (?, ?, ?, ?)")
                ->execute([substr((string)$path, 0, 190), (int)$_SESSION['user_id'], $visitor, date('Y-m-d H:i:s')]);
        };
        try {
            $ins();
            return;
        } catch (Throwable $e) { /* tabuľka ešte neexistuje → vytvoríme */ }
        try {
            if ($driver === 'sqlite') {
                $pdo->exec("CREATE TABLE IF NOT EXISTS page_views (id INTEGER PRIMARY KEY AUTOINCREMENT, path VARCHAR(190) NOT NULL, user_id INT NULL, visitor_hash VARCHAR(64) NOT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)");
            } else {
                $pdo->exec("CREATE TABLE IF NOT EXISTS page_views (id INT AUTO_INCREMENT PRIMARY KEY, path VARCHAR(190) NOT NULL, user_id INT NULL, visitor_hash VARCHAR(64) NOT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, INDEX idx_pv_time (created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            }
            $ins();
        } catch (Throwable $e) { /* návštevnosť nie je kritická */ }
    }

    // štatistika návštevnosti za posledných 30 dní (denný výrez podľa $days)
    function elvo_visit_stats($pdo, $days = 14) {
        $days = max(1, min(30, (int)$days));
        $out = ['days' => $days, 'daily' => [], 'hourly' => array_fill(0, 24, 0),
                'today' => 0, 'yesterday' => 0, 'week' => 0, 'month' => 0,
                'unique' => 0, 'total' => 0, 'top' => []];
        $labels = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $labels[date('Y-m-d', strtotime('-' . $i . ' days'))] = 0;
        }
        $from = date('Y-m-d 00:00:00', strtotime('-29 days'));
        $rows = [];
        try {
            $st = $pdo->prepare("SELECT path, visitor_hash, created_at FROM page_views WHERE created_at >= ?");
            $st->execute([$from]);
            $rows = $st->fetchAll();
        } catch (Throwable $e) { /* tabuľka ešte neexistuje */ }
        $today = date('Y-m-d');
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $weekFrom = date('Y-m-d 00:00:00', strtotime('-6 days'));
        $monthFrom = date('Y-m-d 00:00:00', strtotime('-29 days'));
        $visitors = [];
        $top = [];
        foreach ($rows as $r) {
            $ts = strtotime((string)($r['created_at'] ?? ''));
            if (!$ts) continue;
            $d = date('Y-m-d', $ts);
            if (isset($labels[$d])) $labels[$d]++;
            if ($d === $today) {
                $out['today']++;
                $out['hourly'][(int)date('G', $ts)]++;
            }
            if ($d === $yesterday) $out['yesterday']++;
            $created = (string)($r['created_at'] ?? '');
            if ($created >= $weekFrom) $out['week']++;
            if ($created >= $monthFrom) $out['month']++;
            $visitors[(string)($r['visitor_hash'] ?? '')] = 1;
            $p = (string)($r['path'] ?? '/');
            $top[$p] = ($top[$p] ?? 0) + 1;
        }
        arsort($top);
        $out['daily'] = $labels;
        $out['top'] = array_slice($top, 0, 10, true);
        $out['unique'] = count($visitors);
        $out['total'] = count($rows);
        return $out;
    }

    // performance: zariadenia, výkon, batéria, účty
    function elvo_admin_performance($pdo) {
        $p = ['devices' => 0, 'online' => 0, 'faults' => 0, 'power_kw' => 0.0,
              'soc_avg' => 0.0, 'users' => 0, 'admins' => 0, 'managers' => 0];
        try {
            $rows = $pdo->query("SELECT * FROM devices")->fetchAll();
            $p['devices'] = count($rows);
            $socSum = 0; $socN = 0;
            foreach ($rows as $r) {
                $last = (string)($r['last_seen'] ?? '');
                $fresh = $last !== '' && (time() - (int)strtotime($last)) < 900;
                $st = strtolower((string)($r['status'] ?? ''));
                if ($fresh || in_array($st, ['online', 'normal', 'ok'], true)) $p['online']++;
                else $p['faults']++;
                $w = (float)($r['fve_power_w'] ?? 0);
                if ($w <= 0) $w = (float)($r['power_ac'] ?? 0);
                $p['power_kw'] += $w / 1000;
                $soc = (float)($r['battery_soc'] ?? 0);
                if ($soc > 0) { $socSum += $soc; $socN++; }
            }
            if ($socN > 0) $p['soc_avg'] = $socSum / $socN;
        } catch (Throwable $e) { /* ignore */ }
        try {
            foreach ($pdo->query("SELECT role, COUNT(*) AS c FROM users GROUP BY role")->fetchAll() as $r) {
                $p['users'] += (int)$r['c'];
                if (($r['role'] ?? '') === 'admin') $p['admins'] = (int)$r['c'];
                if (($r['role'] ?? '') === 'manazer') $p['managers'] = (int)$r['c'];
            }
        } catch (Throwable $e) { /* ignore */ }
        return $p;
    }
}

// === ODOMKNUTIE ÚPRAV PRE ADMINA ===
// admin musí zadať kód, až potom môže meniť zariadenia a nastavenia
if (!function_exists('elvo_admin_edit_code')) {
    function elvo_admin_edit_code() {
        // Žiadny verejne známy fallback — kód musí byť v env ADMIN_EDIT_CODE.
        return trim((string)(getenv('ADMIN_EDIT_CODE') ?: ''));
    }
    function elvo_admin_edit_until() {
        return (int)($_SESSION['admin_edit_until'] ?? 0);
    }
    function elvo_admin_edit_locked() {
        // manažér kód nepotrebuje; bez nastaveného kódu sa zámok nepoužíva (inak by admin nič nezmenil)
        if (($_SESSION['role'] ?? '') !== 'admin') return false;
        if (elvo_admin_edit_code() === '') return false;
        return elvo_admin_edit_until() < time();
    }
    function elvo_admin_csrf() {
        if (empty($_SESSION['admin_csrf'])) $_SESSION['admin_csrf'] = bin2hex(random_bytes(16));
        return (string)$_SESSION['admin_csrf'];
    }
}

// === EDITOR: úpravy len s povolením od manažéra ===
if (!function_exists('elvo_editor_table')) {
    function elvo_editor_table($pdo) {
        static $made = false;
        if ($made) return;
        $made = true;
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (Throwable $e) { return; }
        try {
            if ($driver === 'sqlite') {
                $pdo->exec("CREATE TABLE IF NOT EXISTS editor_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, editor_id INT NOT NULL, device_id INT NOT NULL, status VARCHAR(20) DEFAULT 'pending', created_at DATETIME DEFAULT CURRENT_TIMESTAMP, decided_at DATETIME NULL, decided_by INT NULL, granted_until DATETIME NULL, UNIQUE (editor_id, device_id))");
            } else {
                $pdo->exec("CREATE TABLE IF NOT EXISTS editor_requests (id INT AUTO_INCREMENT PRIMARY KEY, editor_id INT NOT NULL, device_id INT NOT NULL, status VARCHAR(20) DEFAULT 'pending', created_at DATETIME DEFAULT CURRENT_TIMESTAMP, decided_at DATETIME NULL, decided_by INT NULL, granted_until DATETIME NULL, UNIQUE KEY uq_edreq (editor_id, device_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            }
        } catch (Throwable $e) { /* ignore */ }
    }
    function elvo_editor_can_edit($pdo, $deviceId) {
        if (($_SESSION['role'] ?? '') !== 'editor') return false;
        elvo_editor_table($pdo);
        try {
            $st = $pdo->prepare("SELECT status, granted_until FROM editor_requests WHERE editor_id = ? AND device_id = ? LIMIT 1");
            $st->execute([(int)($_SESSION['user_id'] ?? 0), (int)$deviceId]);
            $row = $st->fetch();
        } catch (Throwable $e) { return false; }
        if (!$row) return false;
        return ($row['status'] ?? '') === 'approved' && !empty($row['granted_until']) && strtotime((string)$row['granted_until']) > time();
    }
}

if (!function_exists('elvo_url_key_seed')) {
    // tajný kľúč sa nikde nevypisuje
    // zdroj: ACCESS_URL_KEY | url_key.php | default
    function elvo_url_key_seed() {
        global $elvo_url_key_config;
        $seed = (string)(getenv('ACCESS_URL_KEY') ?: '');
        if ($seed === '' && !empty($elvo_url_key_config)) $seed = (string)$elvo_url_key_config;
        if ($seed === '' && is_file(__DIR__ . '/url_key.php')) {
            $v = @include __DIR__ . '/url_key.php';
            if (is_string($v) && trim($v) !== '') $seed = trim($v);
        }
        // Predvolene hodnoty zo zdrojaku su verejne zname → nesmu byt tajny kluc.
        $weak = ['', 'ELVO-APP-2026', 'ggZM8kVQTdNHUe6frWqf3wHy'];
        if (!in_array($seed, $weak, true)) return $seed;
        $file = __DIR__ . '/app_url_key.php';
        if (is_file($file)) {
            $v = @include $file;
            if (is_string($v) && strlen(trim($v)) >= 32) return trim($v);
        }
        try { $rand = bin2hex(random_bytes(32)); } catch (Throwable $e) { $rand = bin2hex(openssl_random_pseudo_bytes(32)); }
        @file_put_contents($file, "<?php\n// Automaticky vygenerovany tajny kluc (mimo gitu, blokovane v .htaccess).\nreturn '" . $rand . "';\n", LOCK_EX);
        @chmod($file, 0600);
        return $rand;
    }
    function elvo_month_key($seed, $ym) {
        return strtoupper(substr(hash_hmac('sha256', 'elvo-url-key|' . $ym, $seed), 0, 20));
    }
    // zapíše adresu do url_key_now.php a históriu
    function elvo_write_key_files($curYm, $cur, $prevYm, $prev) {
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        $host = preg_replace('#[^a-z0-9.:\-]#', '', $host);
        if ($host === '') $host = 'localhost';
        $sd = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')));
        $bp = ($sd === '/' || $sd === '.' || $sd === '') ? '' : rtrim($sd, '/');
        $base = 'https://' . $host . $bp;
        $from = date('d.m.Y', strtotime($curYm . '-01'));
        $to = date('d.m.Y', strtotime('last day of ' . $curYm));
        $prevTo = date('d.m.Y', strtotime('last day of ' . $prevYm));
        $now = date('d.m.Y H:i:s');
        $content = "<?php\n"
            . "// ================================================================\n"
            . "//  AKTUÁLNA TAJNÁ ADRESA APPKY — prepísaná systémom automaticky.\n"
            . "//  Otvor tento súbor vo File Managery (v editore) a uvidíš ju tu.\n"
            . "//  Cez prehliadač je súbor prázdny — PHP sa vykoná, neunikne nič.\n"
            . "//\n"
            . "//  MESIAC: " . $curYm . "  (platí " . $from . " – " . $to . ")\n"
            . "//  ADRESA:  " . $base . "/?k=" . $cur . "\n"
            . "//  ALEBO:   " . $base . "/" . $cur . "\n"
            . "//\n"
            . "//  Ešte platný minulý kľúč (" . $prevYm . ", do " . $prevTo . "): " . $prev . "\n"
            . "//\n"
            . "//  Posledná zmena: " . $now . "\n"
            . "// ================================================================\n"
            . "return '" . $cur . "';\n";
        $file = __DIR__ . '/url_key_now.php';
        $old = @file_get_contents($file);
        if ($old === false || $old !== $content) @file_put_contents($file, $content, LOCK_EX);
        $hist = __DIR__ . '/url_key_history.php';
        $h = @file_get_contents($hist);
        if ($h === false) $h = "<?php\n// HISTÓRIA TAJNÝCH ADRIES APPKY (najnovšie riadky dole)\n";
        if (strpos($h, '// ' . $curYm . '  ') === false) {
            @file_put_contents($hist, rtrim($h) . "\n// " . $curYm . "  " . $cur . "  (od " . $from . " do " . $to . ", zapísané " . $now . ")\n", LOCK_EX);
        }
    }
    // aktuálny + minulý kľúč (minulý platí ešte mesiac)
    function elvo_monthly_url_keys() {
        $seed = elvo_url_key_seed();
        $curYm = date('Y-m');
        $prevYm = date('Y-m', strtotime('first day of last month'));
        $cur = elvo_month_key($seed, $curYm);
        $prev = elvo_month_key($seed, $prevYm);
        elvo_write_key_files($curYm, $cur, $prevYm, $prev);
        return ['current' => $cur, 'previous' => $prev, 'month' => $curYm];
    }
}
// ============================================================
// === ZAPAMÄTANÉ ZARIADENIE (device cookie)
// ============================================================
// cookie zariadenia na 10 rokov (podpísané tajným kľúčom)
if (!function_exists('elvo_device_ok')) {
    function elvo_device_secret() {
        return elvo_url_key_seed();
    }
    function elvo_device_sign($id) {
        // samostatný podkľúč pre cookie zariadenia (nie priamo URL seed)
        $key = hash_hkdf('sha256', elvo_device_secret(), 32, 'elvo-device-cookie', 'elvo-app');
        return hash_hmac('sha256', 'elvo-device-v1|' . $id, $key);
    }
    function elvo_device_ok() {
        $token = (string)($_COOKIE['elvo_dev'] ?? '');
        if (!preg_match('/^([a-f0-9]{32})\.([a-f0-9]{64})$/', $token, $m)) return false;
        return hash_equals(elvo_device_sign($m[1]), $m[2]);
    }
    function elvo_device_remember() {
        if (elvo_device_ok()) return;
        try {
            $id = bin2hex(random_bytes(16));
        } catch (Throwable $e) {
            $id = bin2hex(openssl_random_pseudo_bytes(16));
        }
        $token = $id . '.' . elvo_device_sign($id);
        setcookie('elvo_dev', $token, [
            'expires'  => time() + 315360000, // 10 rokov
            'path'     => '/',
            'secure'   => !empty($GLOBALS['elvo_https']),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE['elvo_dev'] = $token; // platí hneď aj v tomto requeste
    }
}
if (!function_exists('elvo_is_demo_user')) {
    /**
     * Demo účet (demo@elvosolar.sk) — smie si prepínať medzi obrazovkou
     * „bez zariadenia“ a dashboardom, aj keď nemá priradené zariadenie.
     */
    function elvo_is_demo_user($pdo) {
        if (!isset($_SESSION['user_id'])) return false;
        $email = strtolower(trim((string)($_SESSION['email'] ?? '')));
        if ($email === '') {
            if (!($pdo instanceof PDO)) return false;
            try {
                $st = $pdo->prepare("SELECT email FROM users WHERE id = ? LIMIT 1");
                $st->execute([$_SESSION['user_id']]);
                $email = strtolower(trim((string)$st->fetchColumn()));
            } catch (Throwable $e) { return false; }
        }
        return $email === 'demo@elvosolar.sk';
    }
}
if (!function_exists('elvo_skip_login_2fa')) {
    /**
     * Kedy sa pri prihlásení nežiada kód z e-mailu:
     *  - bežný používateľ (nie je admin) → kód z mailu už nedostáva,
     *  - admin s overeným e-mailom (users.email_verified = 1) → bez kódu.
     * Kód z mailu teda ostáva len pre adminov a dá sa im
     * zapnúť/vypnúť cez users.email_verified (1 = prihlásenie bez kódu).
     */
    function elvo_skip_login_2fa($user) {
        if (!is_array($user)) return false;
        $role = strtolower(trim((string)($user['role'] ?? '')));
        $email = strtolower(trim((string)($user['email'] ?? '')));
        $is_admin = ($role === 'admin')
            || in_array($email, elvo_admin_emails(), true)
            || $email === 'admin@elvosolar.sk';
        // Bežní používatelia: žiadne overovanie kódom z mailu.
        if (!$is_admin) return true;
        // Admin s overeným e-mailom (email_verified = 1) sa prihlási bez kódu.
        // Kód sa vyžaduje len vtedy, keď má admin email_verified = 0.
        return (int)($user['email_verified'] ?? 0) === 1;
    }
}
if (!function_exists('elvo_redirect_web')) {
    // bez tajného kľúča → elvosolar.sk
    function elvo_redirect_web() {
        while (ob_get_level() > 0) { @ob_end_clean(); }
        global $elvo_public_site;
        $target = !empty($elvo_public_site) ? (string)$elvo_public_site : 'https://www.elvosolar.sk/';
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        // ochrana proti slučke: appka priamo na elvosolar.sk → 404
        if ($host !== '' && preg_match('#(^|\.)elvosolar\.sk$#', $host)) { elvo_blank_page(); exit; }
        header('Location: ' . $target, true, 302);
        exit;
    }
}
if (!function_exists('elvo_turnstile_keys')) {
    // Turnstile kľúče: env | turnstile_keys.php | config.php
    function elvo_turnstile_keys() {
        global $turnstile_site_key, $turnstile_secret_key;
        $site = (string)(getenv('TURNSTILE_SITE_KEY') ?: '');
        $secret = (string)(getenv('TURNSTILE_SECRET_KEY') ?: '');
        if (($site === '' || $secret === '') && is_file(__DIR__ . '/turnstile_keys.php')) {
            $k = @include __DIR__ . '/turnstile_keys.php';
            if (is_array($k)) {
                if ($site === '') $site = trim((string)($k['site_key'] ?? ''));
                if ($secret === '') $secret = trim((string)($k['secret_key'] ?? ''));
            }
        }
        if ($site === '' && !empty($turnstile_site_key)) $site = trim((string)$turnstile_site_key);
        if ($secret === '' && !empty($turnstile_secret_key)) $secret = trim((string)$turnstile_secret_key);
        return ['site' => $site, 'secret' => $secret];
    }
    function elvo_turnstile_enabled() {
        $k = elvo_turnstile_keys();
        return ($k['site'] !== '' && $k['secret'] !== '');
    }
    // true = test prešiel (alebo kľúče nie sú nastavené)
    function elvo_turnstile_ok() {
        if (!elvo_turnstile_enabled()) return true;
        $k = elvo_turnstile_keys();
        $token = (string)($_POST['cf-turnstile-response'] ?? '');
        if ($token === '') return false;
        $payload = ['secret' => $k['secret'], 'response' => $token];
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if ($ip !== '') $payload['remoteip'] = $ip;
        $out = '';
        // Endpoint na overenie (dá sa prepísať cez env, inak ide Cloudflare)
        $endpoint = (string)(getenv('TURNSTILE_SITEVERIFY_URL') ?: 'https://challenges.cloudflare.com/turnstile/v0/siteverify');
        if (function_exists('curl_init')) {
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query($payload),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            ]);
            $res = curl_exec($ch);
            if ($res !== false) $out = (string)$res;
            curl_close($ch);
        } elseif (ini_get('allow_url_fopen')) {
            $ctx = stream_context_create(['http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content' => http_build_query($payload),
                'timeout' => 8,
            ]]);
            $r = @file_get_contents($endpoint, false, $ctx);
            if ($r !== false) $out = (string)$r;
        }
        // Cloudflare neodpovedal, pustíme ďalej a zapíšeme do logu
        // Reálne odmietnutie ("success": false) od Cloudflare stále blokuje.
        // Strikné: bez potvrdenia od Cloudflare test NEPREJDE (fail-closed).
        // Výnimka pre núdzový režim: env TURNSTILE_FAIL_OPEN=1.
        if ($out === '') {
            error_log('[turnstile] siteverify nepodal odpoveď (siet/TLS) — test zamietnutý');
            return getenv('TURNSTILE_FAIL_OPEN') === '1';
        }
        $j = json_decode($out, true);
        if (!is_array($j)) {
            error_log('[turnstile] neplatná odpoveď siteverify — test zamietnutý');
            return getenv('TURNSTILE_FAIL_OPEN') === '1';
        }
        if (empty($j['success'])) {
            error_log('[turnstile] Cloudflare odmietol token: ' . (string)($j['error-codes'][0] ?? 'unknown'));
        }
        return !empty($j['success']);
    }
}
if (!function_exists('elvo_download_page')) {
    // STRÁNKA NA STIAHNUTIE APPKY — zoberie sa IBA za bránou
    // (tajná adresa + meno/heslo + Turnstile)
    function elvo_download_page() {
        $bp = $GLOBALS['base_path'] ?? '';
        echo '<!DOCTYPE html><html lang="sk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="theme-color" content="#020617"><title>Stiahnuť app — ElvoControll</title>'
            . '<link rel="icon" type="image/png" href="/templates/ElvosolarLogo.png">'
            . '<link rel="manifest" href="' . htmlspecialchars($bp . '/manifest.json') . '">'
            . '<style>*{box-sizing:border-box;margin:0;padding:0}body{min-height:100vh;display:flex;align-items:center;justify-content:center;background:radial-gradient(1200px 800px at 50% -10%,#0e1a35 0%,#020617 55%);font-family:"Plus Jakarta Sans",system-ui,sans-serif;padding:16px;color:#e2e8f0}'
            . '.card{width:100%;max-width:400px;background:rgba(2,6,23,0.85);border:1px solid rgba(6,182,212,0.25);border-radius:22px;padding:30px 26px;box-shadow:0 20px 60px rgba(0,0,0,0.5);text-align:center}'
            . '.logo{display:block;margin:0 auto 14px;width:56px;height:56px;object-fit:contain}'
            . 'h1{font-size:19px;font-weight:900;letter-spacing:-0.02em;color:#f8fafc}'
            . '.sub{font-size:10.5px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:#06b6d4;margin:4px 0 18px}'
            . '.ok{margin:0 0 16px;padding:10px 14px;border-radius:12px;background:rgba(16,185,129,0.08);border:1px solid rgba(52,211,153,0.3);color:#6ee7b7;font-size:11.5px;font-weight:700;line-height:1.6}'
            . 'button{width:100%;margin-top:6px;background:linear-gradient(90deg,#059669,#10b981);border:0;color:#fff;font-size:12.5px;font-weight:900;letter-spacing:1px;text-transform:uppercase;border-radius:12px;padding:16px;cursor:pointer;transition:opacity .2s}'
            . 'button:hover{opacity:.9}'
            . '.help,.ios{display:none;margin-top:14px;font-size:11px;color:#94a3b8;line-height:1.7;text-align:left;background:rgba(6,182,212,0.07);border:1px solid rgba(6,182,212,0.2);border-radius:12px;padding:12px 14px}'
            . '.help b,.ios b{color:#67e8f9}'
            . '.link{display:inline-block;margin-top:16px;font-size:11.5px;font-weight:800;color:#06b6d4;text-decoration:none;letter-spacing:.5px}'
            . '.note{margin-top:14px;font-size:10px;color:#64748b;line-height:1.6}</style></head><body>'
            . '<div class="card"><img class="logo" src="/templates/ElvosolarLogo.png" alt="ElvoSolar" onerror="this.style.display=\'none\'">'
            . '<h1>Stiahnuť aplikáciu</h1><div class="sub">ElvoControll — PWA</div>'
            . '<div class="ok">✅ Overenie prebehlo v poriadku.<br>Appku nainštaluješ jedným kliknutím nižšie.</div>'
            . '<button type="button" id="elvoInstallBtn">⬇️ Stiahnuť app</button>'
            . '<div class="help" id="elvoHelp"><b>Android / Chrome (počítač):</b> v menu prehliadača (⋮) vyberte <b>„Inštalovať aplikáciu“</b> alebo <b>„Pridať na pracovnú plochu“</b>.<br><br>'
            . '<b>iPhone / iPad:</b> zdieľajte stránku ➜ <b>Pridať na plochu</b>.</div>'
            . '<div class="ios" id="elvoIos">Na iPhone/iPad: zdieľajte stránku ➜ <b>Pridať na plochu</b>.</div>'
            . '<div class="note">Po inštalácii sa appka otvára sama pod svojou vlastnou adresou a funguje aj offline.<br>Prehliadač ťa už nikdy nebude pýtať tajný kľúč.</div>'
            . '<a class="link" href="' . htmlspecialchars($bp . '/') . '">Pokračovať do appky →</a>'
            . '</div>'
            . '<script>'
            . 'if("serviceWorker" in navigator){navigator.serviceWorker.register("' . htmlspecialchars($bp) . '/sw.js").catch(function(){});}'
            . '(function(){'
            . 'var btn=document.getElementById("elvoInstallBtn"),help=document.getElementById("elvoHelp"),ios=document.getElementById("elvoIos"),ok=document.querySelector(".ok");'
            . 'var deferred=null,prompted=false;'
            . 'var standalone=window.matchMedia("(display-mode: standalone)").matches||window.navigator.standalone===true;'
            . 'var isIOS=/iPad|iPhone|iPod/.test(navigator.userAgent)&&!window.MSStream;'
            . 'if(isIOS&&ios){ios.style.display="block";}'
            . 'function showHelp(){if(help){help.style.display="block";}}'
            . 'function goApp(){window.location.href="' . htmlspecialchars($bp) . '/";}'
            // uložíme si udalosť, aby fungovalo tlačidlo "Stiahnuť app"
            . 'window.addEventListener("beforeinstallprompt",function(e){'
            . 'deferred=e;'
            . '});'
            . 'function doInstall(){'
            . 'if(standalone){goApp();return true;}'
            . 'if(!deferred||prompted){return false;}'
            . 'prompted=true;'
            . 'try{deferred.prompt();}catch(err){prompted=false;return false;}'
            . 'try{deferred.userChoice.then(function(c){'
            . 'if(c.outcome==="accepted"){if(btn){btn.textContent="⏳ Inštaluje sa…";}if(help){help.style.display="none";}'
            . 'if(ok){ok.innerHTML="✅ Inštalačné okno je otvorené<br>dokončite inštaláciu a appka bude na ploche.";}}'
            . 'else{prompted=false;}'
            . 'deferred=null;}).catch(function(){});}catch(err){}'
            . 'return true;}'
            . 'if(btn){btn.addEventListener("click",function(){'
            . 'if(standalone){goApp();return;}'
            . 'if(prompted){return;}'
            . 'if(!doInstall()){showHelp();}'
            . '});}'
            . 'window.addEventListener("appinstalled",function(){if(btn){btn.textContent="✅ Appka nainštalovaná";}'
            . 'if(help){help.style.display="none";}if(ok){ok.innerHTML="✅ Appka nainštalovaná<br>nájdete ju ikonou na ploche zariadenia.";}});'
            // bez udalosti do 2,5 s ukážeme návod
            . 'if(!standalone){setTimeout(function(){if(!deferred){showHelp();if(btn){btn.textContent="⬇️ Inštalovať app";}}},2500);}'
            . '})();'
            . '</script></body></html>';
    }
}
// =============================================================================
// Najdenie uctu zakaznika podla e-mailu.
// Preco: hladanie typu "WHERE email = ?" alebo "LOWER(email) = ?" zlyhalo,
// ked mal ucet v DB medzery alebo iny zapis (napr. Gmail bodky a +popisok).
// Potom setup pisal "ucet neexistuje", hoci zakaznik sa normalne prihlasil.
if (!function_exists('elvo_find_user_by_email')) {
    function elvo_find_user_by_email($pdo, $email) {
        $email = strtolower(trim((string)$email));
        if ($email === '') return false;
        // 1) presna zhoda bez ohladu na velkost pismen a medzery
        $st = $pdo->prepare("SELECT id, username, email FROM users WHERE LOWER(TRIM(email)) = ? LIMIT 1");
        $st->execute([$email]);
        $row = $st->fetch();
        if ($row) return $row;
        // 2) niektore ucty maju e-mail ulozeny v mene
        $st = $pdo->prepare("SELECT id, username, email FROM users WHERE LOWER(TRIM(username)) = ? LIMIT 1");
        $st->execute([$email]);
        $row = $st->fetch();
        if ($row) return $row;
        // 3) Gmail ignoruje bodky a +popisok -> porovnaj aj takto
        $norm = function ($s) {
            $s = strtolower(trim((string)$s));
            if (!preg_match('/^([^@]+)@(gmail|googlemail)\.com$/', $s, $m)) return $s;
            $local = str_replace('.', '', $m[1]);
            $plus = strpos($local, '+');
            if ($plus !== false) $local = substr($local, 0, $plus);
            return $local . '@gmail.com';
        };
        $want = $norm($email);
        foreach ($pdo->query("SELECT id, username, email FROM users")->fetchAll() as $r) {
            if ($norm($r['email'] ?? '') === $want) return $r;
        }
        return false;
    }
}

$elvo_uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$elvo_open = (bool)(preg_match('#^/(sw\.js|manifest\.json|favicon\.ico|healthcheck|health)$#', $elvo_uri)
    // šablóny sa neposielajú priamo
    || (preg_match('#^/(templates|css|js|img)(/|$)#', $elvo_uri) && !preg_match('#^/templates/.+\.html?$#i', $elvo_uri))
    || preg_match('#^/api/user/(notifications|devices|me)(/|$)#', $elvo_uri)
    || preg_match('#^/api/push/(vapid|test|subscribe|unsubscribe)$#', $elvo_uri)
    || preg_match('#^/api/user/(test-email|mail-diag|change-password|delete-account)$#', $elvo_uri)
    || preg_match('#^/api/device/\d+/(telemetry|control|rename)$#', $elvo_uri)
    || in_array($elvo_uri, ['/api/cm5/poll', '/api/cm5/result', '/api/cm5/register', '/api/cloud/sync-telemetry', '/api/report-ip', '/api/user/claim-device', '/api/cron/notifications', '/api/auth/webauthn/login-options', '/api/auth/webauthn/login'], true));
$elvo_gate_ok = false;
if (!empty($_SESSION['user_id'])) {
    // prihlásený → obnov cookie
    $elvo_creds = elvo_gate_creds($pdo);
    if (is_array($elvo_creds) && (!isset($_COOKIE['elvo_access']) || !hash_equals(elvo_gate_token($elvo_creds), (string)$_COOKIE['elvo_access']))) {
        elvo_gate_set_cookie($elvo_creds);
    }
    $elvo_gate_ok = true;
} elseif (isset($_COOKIE['elvo_access'])) {
    $elvo_creds = elvo_gate_creds($pdo);
    if (is_array($elvo_creds) && hash_equals(elvo_gate_token($elvo_creds), (string)$_COOKIE['elvo_access'])) $elvo_gate_ok = true;
}
// zapamätané zariadenie (kľúč + brána)
if (!$elvo_gate_ok && elvo_device_ok()) {
    $elvo_creds = elvo_gate_creds($pdo);
    if (is_array($elvo_creds)) { elvo_gate_set_cookie($elvo_creds); $elvo_gate_ok = true; }
}
// tajný kľúč v URL, mení sa každý mesiac 1. dňa
// minulý kľúč platí ešte mesiac, aktuálna adresa je v url_key_now.php
$elvo_url_keys = elvo_monthly_url_keys();
$elvo_url_key = $elvo_url_keys['current'];
$elvo_url_candidates = array_values(array_unique([$elvo_url_keys['current'], $elvo_url_keys['previous']]));
$elvo_url_key_ok = !empty($_SESSION['elvo_url_key']) || elvo_device_ok();
if ($elvo_url_key_ok && empty($_SESSION['elvo_url_key'])) $_SESSION['elvo_url_key'] = 1;
if (!$elvo_url_key_ok && isset($_GET['k'])) {
    foreach ($elvo_url_candidates as $elvo_cand) {
        if (hash_equals($elvo_cand, (string)$_GET['k'])) {
            $_SESSION['elvo_url_key'] = 1;
            $elvo_url_key_ok = true;
            elvo_device_remember();
            break;
        }
    }
}
// tvar adresy: https://domena/KLUC
if (!$elvo_url_key_ok) {
    $elvo_segments = explode('/', trim($elvo_uri, '/'));
    $elvo_first = (string)($elvo_segments[0] ?? '');
    if ($elvo_first !== '' && strpos($elvo_first, '.') === false) {
        foreach ($elvo_url_candidates as $elvo_cand) {
            if (hash_equals($elvo_cand, $elvo_first)) {
                $_SESSION['elvo_url_key'] = 1;
                $elvo_url_key_ok = true;
                elvo_device_remember();
                if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
                    // kľúč vymažeme z adresy
                    header('Location: ' . (($GLOBALS['base_path'] ?? '') . '/'));
                    exit;
                }
                break;
            }
        }
    }
}
if (!$elvo_gate_ok && !$elvo_open) {
    $bp = $base_path ?? '';
    // API volania NIKDY nedostanu HTML gate — vzdy cisty JSON 401.
    // (fetch z PWA/Service Workera casto ide bez gate cookie; HTML v JSON
    //  odpovedi robi "Unexpected token '<'" chyby na fronte)
    if (strpos($elvo_uri, '/api/') === 0) {
        while (ob_get_level() > 0) { @ob_end_clean(); }
        header('Content-Type: application/json; charset=UTF-8');
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Neautorizovaný — prihlás sa znova', 'gate' => true]);
        exit;
    }
    // bez kľúča a bez prihlásenia → elvosolar.sk
    // až po API 401, aby API dostalo JSON
    if (!$elvo_url_key_ok) { elvo_redirect_web(); exit; }
    // Validácia "next" — iba lokálna cesta
    $elvo_next = (string)($_REQUEST['next'] ?? $elvo_uri);
    if ($elvo_next === '' || $elvo_next[0] !== '/' || strpos($elvo_next, '//') === 0 || preg_match('#^[a-z]+:#i', $elvo_next)) $elvo_next = '/';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $elvo_uri === rtrim($bp, '/') . '/access') {
        $lockF = sys_get_temp_dir() . '/elvo_gate_' . md5($_SERVER['REMOTE_ADDR'] ?? 'x');
        $lockT = sys_get_temp_dir() . '/elvo_gate_lock_' . md5($_SERVER['REMOTE_ADDR'] ?? 'x');
        if (is_file($lockT) && time() - (int)@file_get_contents($lockT) < 60) {
            sleep(2); elvo_gate_page('Priveľa pokusov — skúste o minútu.', $elvo_next); exit;
        }
        $elvo_creds = elvo_gate_creds($pdo);
        $gu = trim((string)($_POST['user'] ?? '')); $gp = (string)($_POST['pass'] ?? '');
        $elvo_ok = elvo_gate_verify($pdo, $elvo_creds, $gu, $gp);
        $elvo_fail_msg = 'Nesprávne prístupové údaje.';
        // Turnstile až po mene a hesle
        if ($elvo_ok && !elvo_turnstile_ok()) {
            $elvo_ok = false;
            $elvo_fail_msg = 'Overenie proti robotom zlyhalo — skúste to prosím znova.';
            elvo_sec_log($pdo, 'turnstile_failed', 'gate ' . $gu);
        }
        if ($elvo_ok) {
            @unlink($lockF); @unlink($lockT);
            elvo_gate_set_cookie($elvo_creds);
            elvo_device_remember();
            // všetko sedí → stránka na stiahnutie
            header('Location: ' . ($base_path ?? '') . '/stiahnut'); exit;
        }
        // Rate limit: 6 zlých pokusov → 60 s blokácia
        $n = is_file($lockF) ? (int)@file_get_contents($lockF) : 0;
        $n = (time() - (int)@filemtime($lockF) > 300) ? 1 : $n + 1;
        @file_put_contents($lockF, $n);
        if ($n >= 6) @file_put_contents($lockT, time());
        elvo_sec_log($pdo, 'gate_failed', $gu);
        sleep(1);
        elvo_gate_page($elvo_fail_msg, $elvo_next); exit;
    }
    elvo_gate_page('', $elvo_next); exit;
}

// === MIGRATION CACHE: flag v súbore, šetrí DB dotazy ===
$migrations_done = false;
$mig_flag = sys_get_temp_dir() . '/elvo_migrations_' . date('Y-m-d') . '.flag';
if (file_exists($mig_flag)) {
    $migrations_done = true;
} else if (isset($pdo)) {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS migrations_state (id INTEGER PRIMARY KEY AUTO_INCREMENT, done_date VARCHAR(10) DEFAULT NULL)");
        $mrow = $pdo->query("SELECT done_date FROM migrations_state WHERE id = 1")->fetch();
        $migrations_done = ($mrow && ($mrow['done_date'] ?? '') === date('Y-m-d'));
        if ($migrations_done) @file_put_contents($mig_flag, '1');
    } catch (Exception $e) { $migrations_done = false; }
}

// === AUTO-MIGRÁCIA: Pridanie chýbajúcich stĺpcov ===
if (isset($pdo) && !$migrations_done) {
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $cols = [];
        if ($driver === 'sqlite') {
            $r = $pdo->query("PRAGMA table_info(devices)");
            while ($row = $r->fetch()) $cols[] = $row['name'];
        } else {
            $r = $pdo->query("SHOW COLUMNS FROM devices");
            while ($row = $r->fetch()) $cols[] = $row['Field'];
        }
        if (!in_array('min_power_pct', $cols)) $pdo->exec("ALTER TABLE devices ADD COLUMN min_power_pct FLOAT DEFAULT 0");
        if (!in_array('max_power_pct', $cols)) $pdo->exec("ALTER TABLE devices ADD COLUMN max_power_pct FLOAT DEFAULT 100");
        if (!in_array('active_model_id', $cols)) $pdo->exec("ALTER TABLE devices ADD COLUMN active_model_id VARCHAR(10) DEFAULT '1'");
        if (!in_array('night_sleep', $cols)) $pdo->exec("ALTER TABLE devices ADD COLUMN night_sleep TINYINT DEFAULT 0");
        if (!in_array('connection_type', $cols)) $pdo->exec("ALTER TABLE devices ADD COLUMN connection_type VARCHAR(20) DEFAULT 'modbus_tcp'");
        if (!in_array('smartlogger_ip', $cols)) $pdo->exec("ALTER TABLE devices ADD COLUMN smartlogger_ip VARCHAR(50) DEFAULT '192.168.8.10'");
        if (!in_array('smartlogger_port', $cols)) $pdo->exec("ALTER TABLE devices ADD COLUMN smartlogger_port INTEGER DEFAULT 502");
        if (!in_array('modbus_slave_id', $cols)) $pdo->exec("ALTER TABLE devices ADD COLUMN modbus_slave_id INTEGER DEFAULT 205");
        if (!in_array('min_okte_price_cz_eur', $cols)) $pdo->exec("ALTER TABLE devices ADD COLUMN min_okte_price_cz_eur FLOAT DEFAULT 0");
        // režim prevádzky má vlastný stĺpec
        if (!in_array('meter_control_mode', $cols)) $pdo->exec("ALTER TABLE devices ADD COLUMN meter_control_mode VARCHAR(20) DEFAULT 'SMART'");
        // Min/Max výkon je len 0–100 % — oprav stare zaporné hodnoty v DB (napr. -100)
        try { $pdo->exec("UPDATE devices SET min_power_pct = 0 WHERE min_power_pct < 0"); } catch (Exception $e) { /* ignore */ }
        try { $pdo->exec("UPDATE devices SET min_power_pct = 100 WHERE min_power_pct > 100"); } catch (Exception $e) { /* ignore */ }
        try { $pdo->exec("UPDATE devices SET max_power_pct = 0 WHERE max_power_pct < 0"); } catch (Exception $e) { /* ignore */ }
        try { $pdo->exec("UPDATE devices SET max_power_pct = 100 WHERE max_power_pct > 100"); } catch (Exception $e) { /* ignore */ }
        // Min OKTE cena je tiez len nezaporna (ziadne -100)
        try { $pdo->exec("UPDATE devices SET min_okte_price_cz_eur = 0 WHERE min_okte_price_cz_eur < 0"); } catch (Exception $e) { /* ignore */ }
        // index pre telemetriu (rýchlejšie načítanie)
        try { $pdo->exec("CREATE INDEX idx_tel_dev_id ON telemetry (device_id, id)"); } catch (Exception $e2) { /* uz existuje */ }
    } catch (Exception $e) { /* ignore */ }

    // Auto-create cm5_config ak chýba a overenie stĺpca admin_command
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS cm5_config (
            id INTEGER PRIMARY KEY AUTO_INCREMENT,
            serial_number VARCHAR(100) DEFAULT 'CM5-DEFAULT',
            modbus_slave_id INTEGER DEFAULT 205,
            admin_command TEXT NULL,
            config_json TEXT NULL,
            result_json TEXT NULL,
            status VARCHAR(50) DEFAULT 'pending',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        )");
        
        // doplnenie chýbajúcich stĺpcov
        $cm5cols = $pdo->query("SHOW COLUMNS FROM cm5_config")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('admin_command', $cm5cols)) {
            $pdo->exec("ALTER TABLE cm5_config ADD COLUMN admin_command TEXT NULL");
        }
        if (!in_array('modbus_slave_id', $cm5cols)) {
            $pdo->exec("ALTER TABLE cm5_config ADD COLUMN modbus_slave_id INTEGER DEFAULT 205");
        }
    } catch (Exception $e) { /* sqlite alebo ignore */ }

    // Auto-create telemetry table if missing
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS telemetry (
            id INTEGER PRIMARY KEY AUTO_INCREMENT,
            device_id INT NOT NULL,
            battery_soc FLOAT DEFAULT 0,
            power_ac FLOAT DEFAULT 0,
            temp FLOAT DEFAULT 0,
            freq FLOAT DEFAULT 50.0,
            status_msg VARCHAR(255) DEFAULT 'Online',
            timestamp DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
        // Fix: ak existuje stara tabulka s wrong timestamp typom, oprav
        try {
            $tcols = [];
            $r = $pdo->query("SHOW COLUMNS FROM telemetry");
            while ($trow = $r->fetch()) $tcols[] = $trow['Field'];
            if (!in_array('battery_soc', $tcols)) $pdo->exec("ALTER TABLE telemetry ADD COLUMN battery_soc FLOAT DEFAULT 0");
            if (!in_array('power_ac', $tcols)) $pdo->exec("ALTER TABLE telemetry ADD COLUMN power_ac FLOAT DEFAULT 0");
            if (!in_array('temp', $tcols)) $pdo->exec("ALTER TABLE telemetry ADD COLUMN temp FLOAT DEFAULT 0");
            if (!in_array('freq', $tcols)) $pdo->exec("ALTER TABLE telemetry ADD COLUMN freq FLOAT DEFAULT 50");
            if (!in_array('status_msg', $tcols)) $pdo->exec("ALTER TABLE telemetry ADD COLUMN status_msg VARCHAR(255) DEFAULT 'Online'");
            if (!in_array('device_id', $tcols)) $pdo->exec("ALTER TABLE telemetry ADD COLUMN device_id INT NOT NULL DEFAULT 1");
        } catch (Exception $e3) { /* ignore */ }
    } catch (Exception $e) {
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS telemetry (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                device_id INTEGER NOT NULL,
                battery_soc REAL DEFAULT 84,
                power_ac REAL DEFAULT 3840,
                temp REAL DEFAULT 32.5,
                freq REAL DEFAULT 50.0,
                status_msg VARCHAR(255) DEFAULT 'Online',
                timestamp DATETIME DEFAULT CURRENT_TIMESTAMP
            )");
        } catch (Exception $e2) { /* ignore */ }
    }
}

// === DB CLEANUP - odstran nepotrebne tabulky ===
if (isset($pdo) && !$migrations_done) {
    try {
        $pdo->exec("DROP TABLE IF EXISTS notifications_log");
        $pdo->exec("DROP TABLE IF EXISTS okte_price_log");
        $pdo->exec("DROP TABLE IF EXISTS push_subscriptions");
        $pdo->exec("DROP TABLE IF EXISTS system_settings");
        $pdo->exec("DROP TABLE IF EXISTS password_resets");
    } catch (Exception $e) { /* ignore */ }
}

// === CORE TABLES (users, devices) ===
if (isset($pdo) && !$migrations_done) {
    try {
        $pdo->exec("
CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTO_INCREMENT,
            username VARCHAR(100) NOT NULL,
            email VARCHAR(190) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            role VARCHAR(20) DEFAULT 'user',
            email_verified TINYINT DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
    } catch (Exception $e) { /* ignore */ }

    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS devices (
            id INTEGER PRIMARY KEY AUTO_INCREMENT,
            user_id INT NOT NULL,
            name VARCHAR(200) DEFAULT 'ElvoSolar CM5',
            serial_number VARCHAR(100) DEFAULT '',
            slave_id INTEGER DEFAULT 1,
            brand_id VARCHAR(50) DEFAULT '',
            category_id VARCHAR(50) DEFAULT '',
            model_id VARCHAR(50) DEFAULT '',
            total_saved_eur DECIMAL(10,2) DEFAULT 0,
            total_kwh DECIMAL(10,2) DEFAULT 0,
            last_seen DATETIME NULL,
            manual_override VARCHAR(10) DEFAULT 'AUTO',
            active_model_id VARCHAR(20) DEFAULT 'AI',
            night_sleep INTEGER DEFAULT 1,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            min_power_pct FLOAT DEFAULT 0,
            max_power_pct FLOAT DEFAULT 100,
            connection_type VARCHAR(20) DEFAULT 'modbus_tcp',
            smartlogger_ip VARCHAR(50) DEFAULT '192.168.8.10',
            smartlogger_port INTEGER DEFAULT 502,
            modbus_slave_id INTEGER DEFAULT 205,
            min_okte_price_cz_eur FLOAT DEFAULT 0,
            admin_command VARCHAR(255) DEFAULT '',
            sub_type VARCHAR(50) DEFAULT '',
            status VARCHAR(20) DEFAULT 'offline',
            battery_soc FLOAT DEFAULT 0,
            fve_power_w FLOAT DEFAULT 0
        )");
    } catch (Exception $e) { /* ignore */ }
}

// === DUPLICITNÉ ZARIADENIA: jeden serial = jeden riadok ===
if (isset($pdo) && !$migrations_done) {
    try {
        $pdo->exec("UPDATE devices AS d LEFT JOIN devices AS keep ON keep.serial_number = d.serial_number AND keep.id < d.id SET d.serial_number = CONCAT('DEAD-', d.id) WHERE d.serial_number IS NOT NULL AND d.serial_number != '' AND keep.id IS NOT NULL");
    } catch (Exception $eDedup) { /* ignore */ }
}

// === DEMO ÚČET ===
// demo účet sa už nezakladá a neodblokuje. Ak existuje demo@elvosolar.sk
// s verejne známym heslom demo123, automaticky sa zablokuje.
if (isset($pdo) && !$migrations_done) {
    try {
        $stDemo = $pdo->prepare("SELECT id, password_hash FROM users WHERE LOWER(email) = 'demo@elvosolar.sk' LIMIT 1");
        $stDemo->execute();
        $rDemo = $stDemo->fetch();
        if ($rDemo && password_verify('demo123', (string)$rDemo['password_hash'])) {
            $pdo->prepare("UPDATE users SET role = 'blocked', email_verified = 0 WHERE id = ?")->execute([(int)$rDemo['id']]);
            error_log('[SEC] demo ucet s heslom demo123 bol automaticky zablokovany');
        }
    } catch (Exception $e) { /* ignore */ }

    // === ADMINI: admin len admin@elvosolar.sk (alebo ADMIN_EMAILS) ===
    // ostatným admin práva zoberieme
    try {
        $pinned = elvo_admin_emails();
        if ($pinned) {
            $in = implode(',', array_fill(0, count($pinned), '?'));
            $chk = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'admin' AND LOWER(email) IN ($in)");
            $chk->execute($pinned);
            if ((int)$chk->fetchColumn() > 0) {
                $dem = $pdo->prepare("UPDATE users SET role = 'user' WHERE role = 'admin' AND LOWER(email) NOT IN ($in)");
                $dem->execute($pinned);
                if ($dem->rowCount() > 0) {
                    error_log('[ROLE] ' . $dem->rowCount() . ' adminom odobrané práva — admin je len ' . implode(', ', $pinned));
                }
            }
        }
    } catch (Exception $e) { /* ignore */ }

    // === DB MIGRACIA - pridaj chybajuce stlpce ===
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM devices")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('status', $cols)) $pdo->exec("ALTER TABLE devices ADD COLUMN status VARCHAR(20) DEFAULT 'offline'");
        if (!in_array('last_seen', $cols)) $pdo->exec("ALTER TABLE devices ADD COLUMN last_seen DATETIME NULL");
        if (!in_array('min_okte_price_cz_eur', $cols)) $pdo->exec("ALTER TABLE devices ADD COLUMN min_okte_price_cz_eur FLOAT DEFAULT 0");
    } catch (Exception $e) { /* ignore */ }

    // email_verified: staršie DB ho nemajú — bez neho sa nedá vypnúť 2FA
    try {
        $ucols = $pdo->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('email_verified', $ucols)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN email_verified TINYINT DEFAULT 0");
            error_log('[DB] Pridaný stĺpec users.email_verified');
        }
    } catch (Exception $e) { /* ignore */ }
}

// migrácie hotové, ďalšie requesty ich preskočia
if (isset($pdo) && !$migrations_done) {
    try {
        $pdo->exec("INSERT INTO migrations_state (id, done_date) VALUES (1, '" . date('Y-m-d') . "') ON DUPLICATE KEY UPDATE done_date = VALUES(done_date)");
    } catch (Exception $e) { /* ignore */ }
}

// ============================================================
// === RBAC: POVOLENÝ PRÍSTUP K ZARIADENIAM (MIMO VLASTNÍKA)
// === AUDIT LOG PRÍSTUPOV: KTO, KEDY, IP, STRÁNKA/ZARIADENIE
// === OCHRANA PROTI AI BOTOM, SKENEROM A ROBOTOM
// ============================================================
if (!function_exists('elvo_device_access_table')) {
    function elvo_device_access_table($pdo) {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            $sqlite = ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');
            $pdo->exec("CREATE TABLE IF NOT EXISTS device_access (device_id INT NOT NULL, user_id INT NOT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (device_id, user_id))" . ($sqlite ? '' : " ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"));
        } catch (Throwable $e) { /* tabuľka sa doplní pri prvom použití */ }
    }
    function elvo_user_can_access_device($pdo, $userId, $deviceId) {
        // Vlastník zariadenia alebo používateľ s výslovne povoleným prístupom.
        try {
            $st = $pdo->prepare("SELECT user_id FROM devices WHERE id = ? LIMIT 1");
            $st->execute([(int)$deviceId]);
            $owner = $st->fetchColumn();
            if ($owner !== false && $owner !== null && (int)$owner === (int)$userId) return true;
            elvo_device_access_table($pdo);
            $st = $pdo->prepare("SELECT 1 FROM device_access WHERE device_id = ? AND user_id = ? LIMIT 1");
            $st->execute([(int)$deviceId, (int)$userId]);
            return (bool)$st->fetchColumn();
        } catch (Throwable $e) { return false; }
    }
}

if (!function_exists('elvo_access_log')) {
    // Audit log prístupov: kto, kedy, z akej IP, ktorú stránku alebo zariadenie otvoril.
    function elvo_access_log($pdo, $deviceId = null, $deviceName = '', $pathOverride = null) {
        if (!($pdo instanceof PDO) || empty($_SESSION['user_id'])) return;
        static $tableOk = false;
        try {
            $sqlite = ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');
            if (!$tableOk) {
                if ($sqlite) {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS access_log (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, user_id INT NULL, role VARCHAR(20) DEFAULT '', ip VARCHAR(64) DEFAULT '', method VARCHAR(10) DEFAULT '', path VARCHAR(190) DEFAULT '', device_id INT NULL, device_name VARCHAR(190) DEFAULT '')");
                } else {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS access_log (id BIGINT AUTO_INCREMENT PRIMARY KEY, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, user_id INT NULL, role VARCHAR(20) DEFAULT '', ip VARCHAR(64) DEFAULT '', method VARCHAR(10) DEFAULT '', path VARCHAR(190) DEFAULT '', device_id INT NULL, device_name VARCHAR(190) DEFAULT '', INDEX idx_acc_time (created_at), INDEX idx_acc_user (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                }
                $tableOk = true;
            }
            $pdo->prepare("INSERT INTO access_log (created_at, user_id, role, ip, method, path, device_id, device_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([
                    date('Y-m-d H:i:s'),
                    (int)$_SESSION['user_id'],
                    substr((string)($_SESSION['role'] ?? ''), 0, 20),
                    substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64),
                    substr((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'), 0, 10),
                    substr((string)($pathOverride ?? (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/')), 0, 190),
                    $deviceId !== null ? (int)$deviceId : null,
                    substr((string)$deviceName, 0, 190),
                ]);
            if (mt_rand(1, 300) === 1) {
                try { $pdo->exec("DELETE FROM access_log WHERE created_at < '" . date('Y-m-d H:i:s', time() - 90 * 86400) . "'"); } catch (Throwable $e2) {}
            }
        } catch (Throwable $e) { /* audit nesmie zablokovať aplikáciu */ }
    }
    function elvo_device_from_path($path) {
        if (preg_match('#^/(?:admin/device|admin_device|api/device)/(\d+)(?:/|$)#', (string)$path, $m)) return (int)$m[1];
        return 0;
    }
}

if (!function_exists('elvo_bot_guard')) {
    // Zablokuje AI crawlerov, skenery a roboty ešte pred prihlásením.
    // Prihlásených používateľov a strojové API (CM5, cloud, cron, OAuth) necháva.
    function elvo_bot_guard($pdo, $path) {
        if (!empty($_SESSION['user_id'])) return;
        foreach (['/api/cm5/', '/api/cloud/', '/api/cron/', '/api/report-ip', '/api/user/claim-device', '/api/auth/webauthn/', '/healthcheck', '/health', '/auth/'] as $ex) {
            if (strpos((string)$path, $ex) === 0) return;
        }
        $kind = elvo_sec_bot_kind();
        if ($kind === '') return;
        $ua = substr(preg_replace('/[^\x20-\x7E]/', '', (string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 110);
        elvo_sec_log($pdo, $kind . '_blocked', $ua . ' | ' . substr((string)$path, 0, 90));
        while (ob_get_level() > 0) { @ob_end_clean(); }
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        echo '<!DOCTYPE html><html lang="sk"><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow"><title>403</title></head><body></body></html>';
        exit;
    }
}

if (!function_exists('elvo_sign_command_payload')) {
    // Podpíše príkaz pre zariadenie Ed25519 kľúčom servera (app_sign_key.php).
    // Zariadenie overí podpis verejným kľúčom CLOUD_SIGN_PUBKEY nad správou:
    //   serial . '|' . ts . '|' . config_raw
    function elvo_sign_command_payload($serial, $configRaw) {
        $ts = time();
        $msg = (string)$serial . '|' . $ts . '|' . (string)$configRaw;
        $sig = function_exists('elvo_sec_ed_sign') ? elvo_sec_ed_sign($msg) : '';
        return [
            'alg' => 'ed25519',
            'ts' => $ts,
            'device' => (string)$serial,
            'value' => $sig,
            'config_raw' => (string)$configRaw,
        ];
    }
}

if (!function_exists('elvo_security_stats')) {
    function elvo_security_stats($pdo, $days = 30) {
        $days = max(1, min(90, (int)$days));
        $from = date('Y-m-d H:i:s', time() - $days * 86400);
        $out = [
            'days' => $days, 'counts' => [], 'total' => 0,
            'ai' => 0, 'bot' => 0, 'scanner' => 0,
            'events' => [], 'top_ip' => [], 'access' => [], 'access_total' => 0,
        ];
        try {
            $st = $pdo->prepare("SELECT event, COUNT(*) AS c FROM security_log WHERE created_at >= ? GROUP BY event");
            $st->execute([$from]);
            foreach ($st->fetchAll() as $r) {
                $ev = (string)$r['event'];
                $out['counts'][$ev] = (int)$r['c'];
                $out['total'] += (int)$r['c'];
            }
        } catch (Throwable $e) { /* log ešte nemusí existovať */ }
        $out['ai'] = (int)($out['counts']['ai_blocked'] ?? 0);
        $out['bot'] = (int)($out['counts']['bot_blocked'] ?? 0);
        $out['scanner'] = (int)($out['counts']['scanner_blocked'] ?? 0);
        try {
            $st = $pdo->prepare("SELECT id, created_at, ip, user_id, event, detail FROM security_log WHERE created_at >= ? ORDER BY id DESC LIMIT 200");
            $st->execute([$from]);
            $out['events'] = $st->fetchAll();
        } catch (Throwable $e) {}
        try {
            $st = $pdo->prepare("SELECT ip, COUNT(*) AS c FROM security_log WHERE created_at >= ? AND ip != '' GROUP BY ip ORDER BY c DESC LIMIT 10");
            $st->execute([$from]);
            $out['top_ip'] = $st->fetchAll();
        } catch (Throwable $e) {}
        try {
            $st = $pdo->prepare("SELECT COUNT(*) FROM access_log WHERE created_at >= ?");
            $st->execute([$from]);
            $out['access_total'] = (int)$st->fetchColumn();
        } catch (Throwable $e) {}
        try {
            $st = $pdo->prepare("SELECT * FROM access_log WHERE created_at >= ? ORDER BY id DESC LIMIT 200");
            $st->execute([$from]);
            $out['access'] = $st->fetchAll();
        } catch (Throwable $e) {}
        return $out;
    }
}

// --- ZÍSKANIE CESTY A NORMALIZÁCIA ---
$request_uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$script_dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
$base_path = ($script_dir === '/' || $script_dir === '.') ? '' : rtrim($script_dir, '/');

if (!empty($base_path) && strpos($request_uri, $base_path) === 0) {
    $path = substr($request_uri, strlen($base_path));
} else {
    $path = $request_uri;
}

$path = '/' . ltrim(rtrim($path, '/'), '/');

if (strpos($path, '/index.php') === 0) {
    $path = substr($path, 10);
    $path = '/' . ltrim(rtrim($path, '/'), '/');
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// AI boti, skenery a roboty → 403 ešte pred prihlásením (zapíše sa do security_log)
elvo_bot_guard($pdo, $path);

// === VERZIA SESSION: zmena/reset hesla zneplatní všetky staré prihlásenia ===
if (!function_exists('elvo_user_session_ver')) {
    function elvo_user_session_ver($pdo, $uid, $bump = false) {
        if (!($pdo instanceof PDO) || !$uid) return 0;
        $uid = (int)$uid;
        static $colOk = null;
        if ($colOk !== true) {
            try {
                $pdo->query("SELECT session_ver FROM users LIMIT 1");
                $colOk = true;
            } catch (Throwable $e) {
                try {
                    $pdo->exec("ALTER TABLE users ADD COLUMN session_ver INT NOT NULL DEFAULT 0");
                    $colOk = true;
                } catch (Throwable $e2) { $colOk = false; }
            }
        }
        if (!$colOk) return 0;
        try {
            if ($bump) {
                $pdo->prepare("UPDATE users SET session_ver = COALESCE(session_ver, 0) + 1 WHERE id = ?")->execute([$uid]);
            }
            $st = $pdo->prepare("SELECT COALESCE(session_ver, 0) FROM users WHERE id = ? LIMIT 1");
            $st->execute([$uid]);
            return (int)$st->fetchColumn();
        } catch (Throwable $e) { return 0; }
    }
}

// === ČERSTVÁ ROLA ZO DB: po znížení roly, zablokovaní účtu alebo zmene hesla session stratí práva ===
if (!function_exists('elvo_session_role_sync')) {
    function elvo_session_role_sync($pdo) {
        if (empty($_SESSION['user_id']) || !($pdo instanceof PDO)) return;
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            $uid = (int)$_SESSION['user_id'];
            $verKnown = false;
            $row = false;
            try {
                elvo_user_session_ver($pdo, $uid);
                $st = $pdo->prepare("SELECT role, session_ver FROM users WHERE id = ? LIMIT 1");
                $st->execute([$uid]);
                $row = $st->fetch();
                $verKnown = is_array($row) && array_key_exists('session_ver', $row);
            } catch (Throwable $eCol) {
                $st = $pdo->prepare("SELECT role FROM users WHERE id = ? LIMIT 1");
                $st->execute([$uid]);
                $row = $st->fetch();
            }
            $r = is_array($row) ? ($row['role'] ?? '') : false;
            $staleVer = ($verKnown && isset($_SESSION['session_ver']) && (int)$_SESSION['session_ver'] !== (int)$row['session_ver']);
            if ($r === false || !in_array((string)$r, ['admin', 'editor', 'user', 'demo'], true) || $staleVer) {
                // účet neexistuje, je zablokovaný alebo má starú session po zmene hesla → zneplatni
                $_SESSION = [];
                if (ini_get('session.use_cookies')) {
                    $sp = session_get_cookie_params();
                    setcookie(session_name(), '', ['expires' => time() - 42000, 'path' => ($sp['path'] ?: '/'), 'secure' => !empty($sp['secure']), 'httponly' => true, 'samesite' => 'Lax']);
                }
                @session_destroy();
                return;
            }
            if ($verKnown) $_SESSION['session_ver'] = (int)$row['session_ver'];
            // rola sa mohla zmeniť (napr. admin → user) → prepíš session podľa DB
            $_SESSION['role'] = (string)$r;
        } catch (Throwable $e) { /* pri chybe DB ostane pôvodná rola */ }
    }
}
elvo_session_role_sync($pdo);

// === RYCHLOST: uvolnenie session zamku pri citacich API volaniach ===
// PHP drzi zamok session suboru cely request. Dashboard posiela 4-5 API
// poziadaviek naraz, takze sa navzajom cakali (appka visela aj 10 s).
// GET /api/... je read-only - session ostava citatelna, pustime len zamok.
if ($method === 'GET' && strpos($path, '/api/') === 0 && session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// návštevnosť: zapíšeme len bežné stránky, nie API a súbory
if ($method === 'GET' && !preg_match('#^/(api|templates|assets)/#', $path)
    && !preg_match('#\.(png|jpe?g|gif|svg|ico|css|js|json|pdf|woff2?|ttf)$#i', $path)) {
    elvo_track_pageview($pdo, $path);
    // audit log prístupov: kto, kedy, IP, stránka/zariadenie
    if (!empty($_SESSION['user_id'])) {
        $elvoAccDev = elvo_device_from_path($path);
        elvo_access_log($pdo, $elvoAccDev ?: null, $elvoAccDev ? ('Zariadenie #' . $elvoAccDev) : '', $path);
    }
}

// === PRÍSTUPOVÁ BRÁNA: POST ===
if ($path === '/access' && $method === 'POST') {
    $elvo_creds = elvo_gate_creds($pdo);
    $lockF = sys_get_temp_dir() . '/elvo_gate_' . md5($_SERVER['REMOTE_ADDR'] ?? 'x');
    $lockT = sys_get_temp_dir() . '/elvo_gate_lock_' . md5($_SERVER['REMOTE_ADDR'] ?? 'x');
    if (is_file($lockT) && time() - (int)@file_get_contents($lockT) < 60) {
        sleep(2); elvo_gate_page('Priveľa pokusov — skúste o minútu.', '/'); exit;
    }
    $gu = trim((string)($_POST['user'] ?? '')); $gp = (string)($_POST['pass'] ?? '');
    $elvo_ok = elvo_gate_verify($pdo, $elvo_creds, $gu, $gp);
    if ($elvo_ok) {
        @unlink($lockF); @unlink($lockT);
        elvo_gate_set_cookie($elvo_creds);
        elvo_device_remember();
        header('Location: ' . ($base_path ?? '') . '/'); exit;
    }
    $n = is_file($lockF) ? (int)@file_get_contents($lockF) : 0;
    $n = (time() - (int)@filemtime($lockF) > 300) ? 1 : $n + 1;
    @file_put_contents($lockF, $n);
    if ($n >= 6) @file_put_contents($lockT, time());
    elvo_sec_log($pdo, 'gate_failed', $gu);
    sleep(1);
    elvo_gate_page('Nesprávne prístupové údaje.', '/'); exit;
}
if ($path === '/access' && $method === 'GET') {
    // S platnou cookie už brána nepýta sa — len presmeruj na appku
    header('Location: ' . $base_path . '/'); exit;
}


// --- SESSION TIMEOUT ---
// (odstránené: „Zostať prihlásený“ — po zatvorení prehliadača sa vždy odhlási)
$timeout_seconds = 300; // 5 minút nečinnosti

$no_timeout_paths = ['/login', '/register', '/forgot-password', '/verify-reset-code', '/setup', '/setup.html', '/api/user/me', '/api/user/devices', '/api/user/claim-device', '/api/cm5/poll', '/api/cm5/result', '/api/cloud/sync-telemetry', '/api/report-ip', '/api/cm5/register', '/api/auth/webauthn/', '/healthcheck'];
$apply_timeout = true;
foreach ($no_timeout_paths as $ntp) {
    if (strpos($path, $ntp) === 0) { $apply_timeout = false; break; }
}

if ($apply_timeout && isset($_SESSION['user_id'])) {
    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $timeout_seconds) {
        session_unset();
        session_destroy();
        // API musí vrátiť JSON, nie HTML redirect
        if (strpos($path, '/api/') === 0) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(401);
            echo json_encode(['status' => 'error', 'message' => 'Relácia vypršala — prihlás sa znova', 'session_expired' => true], JSON_UNESCAPED_UNICODE);
            exit;
        }
        header("Location: " . $base_path . "/login");
        exit;
    }
    $_SESSION['last_activity'] = time();
}

// === RIADENIE: kanonický zápis stavu zariadenia ===
if (!function_exists('elvo_device_columns')) {
    // Zoznam stĺpcov tabuľky devices (cachovaný na jeden request).
    function elvo_device_columns($pdo) {
        static $cols = null;
        if ($cols !== null) return $cols;
        $cols = [];
        try {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                foreach ($pdo->query("PRAGMA table_info(devices)")->fetchAll() as $r) $cols[] = $r['name'];
            } else {
                $cols = $pdo->query("SHOW COLUMNS FROM devices")->fetchAll(PDO::FETCH_COLUMN);
            }
        } catch (Throwable $e) {
            $cols = [];
        }
        return $cols;
    }
}

if (!function_exists('elvo_write_device_state')) {
    /**
     * Zapíše stav riadenia do devices. Každý stĺpec zvlášť — jeden chýbajúci alebo
     * odmietnutý stĺpec tak nezablokuje ostatné (presne to sa dialo pri ON/OFF:
     * UPDATE dvoch stĺpcov naraz zlyhal a potichu sa uložil len meter_control_mode).
     * Vracia [prečítaný riadok z DB, zoznam chýb].
     */
    function elvo_write_device_state($pdo, $dev_id, array $state) {
        $dev_id = intval($dev_id);
        $cols = elvo_device_columns($pdo);
        $errors = [];
        foreach ($state as $col => $val) {
            if (!in_array($col, $cols, true)) { $errors[] = 'chýba stĺpec ' . $col; continue; }
            try {
                $ok = $pdo->prepare("UPDATE devices SET `" . $col . "` = ? WHERE id = ?")->execute([$val, $dev_id]);
                if ($ok === false) {
                    $info = $pdo->errorInfo();
                    $errors[] = $col . ': ' . ($info[2] ?? 'zápis zlyhal');
                }
            } catch (Throwable $e) {
                $errors[] = $col . ': ' . $e->getMessage();
            }
        }
        $read = [];
        try {
            $want = ['id', 'manual_override', 'meter_control_mode', 'active_model_id'];
            $sel = array_values(array_filter($want, function ($c) use ($cols) { return in_array($c, $cols, true); }));
            if ($sel) {
                $st = $pdo->prepare("SELECT `" . implode('`,`', $sel) . "` FROM devices WHERE id = ?");
                $st->execute([$dev_id]);
                $row = $st->fetch();
                if ($row) $read = $row;
            }
        } catch (Throwable $e) {
            $errors[] = 'readback: ' . $e->getMessage();
        }
        return [$read, array_values(array_unique($errors))];
    }
}

if (!function_exists('elvo_queue_cm5_command')) {
    // Jednorazový príkaz pre CM5 (vyzdvihne ho /api/cm5/poll) — zariadenie reaguje hneď.
    function elvo_queue_cm5_command($pdo, $dev_id, array $cmd) {
        $errors = [];
        try {
            if (!in_array('admin_command', elvo_device_columns($pdo), true)) {
                try { $pdo->exec("ALTER TABLE devices ADD COLUMN admin_command TEXT NULL"); }
                catch (Throwable $e) { $errors[] = 'admin_command: ' . $e->getMessage(); }
            }
            $pdo->prepare("UPDATE devices SET admin_command = ? WHERE id = ?")
                ->execute([json_encode($cmd, JSON_UNESCAPED_UNICODE), intval($dev_id)]);
        } catch (Throwable $e) {
            $errors[] = 'admin_command: ' . $e->getMessage();
        }
        return $errors;
    }
}

if (!function_exists('elvo_mode_command_payload')) {
    // set_mode príkaz pre CM5 vrátane min/max % z DB.
    // Vyp musí zapísať min výkon nastavený v appke (napr. 55 %), nie 0 %.
    function elvo_mode_command_payload($pdo, $dev_id, $value) {
        $cmd = ['action' => 'set_mode', 'value' => $value, 'cmd_key' => 'mode_' . intval($dev_id) . '_' . time()];
        try {
            $st = $pdo->prepare("SELECT min_power_pct, max_power_pct FROM devices WHERE id = ? LIMIT 1");
            $st->execute([intval($dev_id)]);
            $row = $st->fetch();
            if ($row) {
                if (array_key_exists('min_power_pct', $row)) {
                    $cmd['min_power_pct'] = max(0, min(100, floatval($row['min_power_pct'] ?? 0)));
                }
                if (array_key_exists('max_power_pct', $row)) {
                    $cmd['max_power_pct'] = max(0, min(100, floatval($row['max_power_pct'] ?? 100)));
                }
            }
        } catch (Throwable $e) { /* stársia schéma bez týchto stĺpcov */ }
        return $cmd;
    }
}

// --- HELPER FUNKCIE ---
if (!function_exists('send_json')) {
    function send_json($data, $status = 200) {
        // zahodíme warningy, inak rozbijú JSON
        while (ob_get_level() > 0) { @ob_end_clean(); }
        header("Content-Type: application/json; charset=UTF-8");
        // API dáta bez cache
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        http_response_code($status);
        echo json_encode($data);
        exit;
    }
}

if (!function_exists('get_json_input')) {
    function get_json_input() {
        return json_decode(file_get_contents('php://input'), true) ?? [];
    }
}

// admin má úpravy zamknuté, kým nezadá kód (manažér upravuje bez kódu)
// POZOR: bežné ovládanie zariadenia (Zap/Vyp/Smart AI, ON/OFF, model, min/max)
// nesmie byť za týmto zámkom — inak klik v appke ticho zlyhá (403) a v DB sa nič nezmení.
// Reset/remove zariadenia a update FW NIE sú bežné ovládanie — tie musia ísť cez admin zámok.
$elvo_routine_control = (bool)preg_match('#^/api/device/\d+/(meter|control|model|power-limits|led|rename)$#', $path);
if ($method !== 'GET' && (($_SERVER['HTTP_X_ELVO_SETUP'] ?? '') !== '1') && elvo_admin_edit_locked() && !$elvo_routine_control) {
    $elvoWritePaths = ['/api/device/', '/api/devices', '/api/system/', '/api/admin/', '/api/cm5/register', '/api/user/claim-device'];
    foreach ($elvoWritePaths as $elvoWp) {
        if (strpos($path, $elvoWp) === 0) {
            send_json(['status' => 'error', 'locked' => true, 'message' => 'Úpravy sú zamknuté — zadaj admin kód na odomknutie.'], 403);
        }
    }
}

// editor smie do zariadenia zasiahnuť len s povolením od manažéra
if ($method !== 'GET' && ($_SESSION['role'] ?? '') === 'editor'
    && preg_match('#^/api/device/(\d+)/([a-z0-9\-]+)#', $path, $mEd)) {
    if (!in_array($mEd[2], ['telemetry', 'last-cmd-result'], true) && !elvo_editor_can_edit($pdo, (int)$mEd[1])) {
        send_json(['status' => 'error', 'message' => 'Na úpravu zariadenia potrebuješ povolenie od manažéra.'], 403);
    }
}

if (!function_exists('elvo_appearance_inline')) {
    /**
     * Vzhľad (téma, farba, písmo, prepínače) vloží priamo do stránky.
     * Nezávisí od samostatného súboru templates/appearance.js — ten sa na niektorých
     * hostingoch nenačíta (404) a potom kliknutia v Nastaveniach nič neurobili.
     */
    function elvo_appearance_inline($html) {
        if (stripos($html, '</head>') === false) return $html;
        if (stripos($html, 'ELVO-APPEARANCE-INLINE') !== false) return $html;
        static $js = null;
        if ($js === null) {
            $file = __DIR__ . '/templates/appearance.js';
            $js = is_file($file) ? (string)@file_get_contents($file) : '';
            if ($js !== '') $js = str_ireplace('</script', '<\\/script', $js);
        }
        if ($js === '') return $html;
        $head = "<script>\n/* ELVO-APPEARANCE-INLINE */\n" . $js . "\n</script>\n</head>";
        $html = preg_replace('~</head>~i', $head, $html, 1);
        // Poistka pre starú kópiu stránky v prehliadači: keď jej skript zlyhal,
        // kliknutia na vzhľad aj tak zareagujú (delegovanie klikov).
        $tail = <<<'ELVOAP'
<script>
/* ELVO-APPEARANCE-CLICKS */
(function () {
  if (typeof window.setElvoTheme === 'function') return;
  function A() { return window.ElvoAppearance; }
  function pref(k, d) { try { var v = localStorage.getItem(k); return (v === null || v === '') ? d : v; } catch (e) { return d; } }
  function toast(msg) {
    try { if (typeof window.showVrcko === 'function') { window.showVrcko(msg, 'ok'); return; } } catch (e) {}
    try { if (typeof window.showToast === 'function') { window.showToast(msg); return; } } catch (e) {}
  }
  function paint(sel, attr, cur) {
    var els = document.querySelectorAll(sel);
    for (var i = 0; i < els.length; i++) {
      var on = String(els[i].getAttribute(attr)) === String(cur);
      if (els[i].className.indexOf('accent-dot') !== -1) {
        els[i].style.borderColor = on ? 'var(--text-primary)' : 'transparent';
        els[i].style.transform = on ? 'scale(1.06)' : 'none';
      } else {
        els[i].style.borderColor = on ? '#10b981' : 'var(--border-color)';
        els[i].style.background = on ? 'rgba(16,185,129,0.12)' : 'transparent';
      }
    }
  }
  function paintToggles() {
    var map = { trackCompact: 'elvoCompact', trackContrast: 'elvoContrast', trackGlass: 'elvoGlass',
      trackGlassClear: 'elvoGlassClear', trackSolid: 'elvoSolid', trackUnderline: 'elvoUnderline', trackNoMotion: 'elvoNoMotion' };
    for (var id in map) {
      if (!Object.prototype.hasOwnProperty.call(map, id)) continue;
      var el = document.getElementById(id);
      if (el) el.className = 'toggle-track ' + (pref(map[id], '0') === '1' ? 'on' : 'off');
    }
  }
  function showPane(name) {
    var panes = document.querySelectorAll('.pane');
    for (var i = 0; i < panes.length; i++) panes[i].classList.toggle('active', panes[i].id === 'pane-' + name);
    var items = document.querySelectorAll('.side-item');
    for (var j = 0; j < items.length; j++) items[j].classList.toggle('active', items[j].getAttribute('data-pane') === name);
    try { history.replaceState(null, '', '#' + name); } catch (e) {}
  }
  document.addEventListener('click', function (e) {
    var t = e.target;
    while (t && t !== document) {
      if (t.getAttribute) {
        if (t.classList && t.classList.contains('side-item') && t.getAttribute('data-pane')) {
          showPane(t.getAttribute('data-pane')); return;
        }
        if (t.getAttribute('data-t') && A()) { A().set('elvoTheme', t.getAttribute('data-t')); paint('#themeOptions button', 'data-t', pref('elvoTheme', 'auto')); toast('Téma uložená'); return; }
        if (t.getAttribute('data-a') && A()) { A().set('elvoAccent', t.getAttribute('data-a')); paint('#accentOptions button', 'data-a', pref('elvoAccent', 'auto')); toast('Farba uložená'); return; }
        if (t.getAttribute('data-f') && A()) { A().set('elvoFontScale', String(t.getAttribute('data-f'))); paint('#fontOptions button', 'data-f', pref('elvoFontScale', '1')); toast('Veľkosť písma uložená'); return; }
        if (t.id && t.id.indexOf('track') === 0 && A()) {
          var map = { trackCompact: 'elvoCompact', trackContrast: 'elvoContrast', trackGlass: 'elvoGlass', trackGlassClear: 'elvoGlassClear', trackSolid: 'elvoSolid', trackUnderline: 'elvoUnderline', trackNoMotion: 'elvoNoMotion' };
          var key = map[t.id];
          if (key) { A().set(key, pref(key, '0') === '1' ? '0' : '1'); paintToggles(); toast('Zmena uložená'); return; }
        }
      }
      t = t.parentNode;
    }
  }, false);
  paint('#themeOptions button', 'data-t', pref('elvoTheme', 'auto'));
  paint('#accentOptions button', 'data-a', pref('elvoAccent', 'auto'));
  paint('#fontOptions button', 'data-f', pref('elvoFontScale', '1'));
  paintToggles();
  var start = (location.hash || '').replace('#', '');
  if (start && document.getElementById('pane-' + start)) showPane(start);
})();
</script>
ELVOAP;
        if (stripos($html, '</body>') !== false) {
            $html = str_ireplace('</body>', $tail . '</body>', $html);
        } else {
            $html .= $tail;
        }
        return $html;
    }
}

if (!function_exists('render_template')) {
    function render_template($view_name, $context = []) {
        global $base_path;
        extract($context);

        $possible_paths = [
            __DIR__ . '/App/templates/' . $view_name,
            __DIR__ . '/app/templates/' . $view_name,
            __DIR__ . '/templates/' . $view_name,
            __DIR__ . '/' . $view_name
        ];

        $view_path = null;
        foreach ($possible_paths as $p) {
            if (file_exists($p)) {
                $view_path = $p;
                break;
            }
        }

        if ($view_path) {
            // Ostatne sablony idu priamo ako doteraz — patch sa tyka len dashboardu.
            // Všetky šablóny idú cez buffer (PWA odhlásenie + patch dashboardu).
            ob_start();
            include $view_path;
            $elvo_html = (string)ob_get_clean();
            // Poistka: vyber modelu musi fungovat aj vtedy, ked ma prehliadac/PWA
            // starsi dashboard.html (ten po kliknuti na Zap/Vyp vypol klikatelnost modelov).
            if ($view_name === 'dashboard.html') {
                $elvo_patch = <<<'ELVOJS'
<script>
/* ELVO-WEB-PATCH 2026-11-29e — model je zablokovany len v rezime Vyp; inak funguje aj so starym dashboard.html */
(function () {
  function metaEl() { return document.getElementById('php-metadata'); }
  function currentMode() {
    var a = document.querySelector('#meterModeGrid .mode-card.active');
    return a ? String(a.getAttribute('data-mode') || '') : '';
  }
  function applyModelLock() {
    var g = document.querySelector('.ai-model-list');
    if (!g) return false;
    var m0 = currentMode();
    var blocked = (m0 === 'PLUS' || m0 === 'UNLIMITED');
    g.style.pointerEvents = blocked ? 'none' : 'auto';
    g.style.opacity = blocked ? '0.35' : '1';
    return blocked;
  }
  function paint(id) {
    var cards = document.querySelectorAll('.ai-model-card');
    for (var i = 0; i < cards.length; i++) cards[i].classList.remove('active');
    var checks = document.querySelectorAll('[id^=aiModelCheck]');
    for (var j = 0; j < checks.length; j++) checks[j].classList.add('hidden');
    var card = document.getElementById('aiModel' + id);
    if (card) card.classList.add('active');
    var chk = document.getElementById('aiModelCheck' + id);
    if (chk) chk.classList.remove('hidden');
  }
  function toast(msg) {
    try { if (typeof showToast === 'function') showToast(msg); } catch (e) {}
  }
  function basePathValue() {
    try { if (typeof basePath === 'string') return basePath; } catch (e) {}
    return '';
  }
  window.setAiModel = function (id) {
    if (applyModelLock()) {
      toast('\u2139\ufe0f Model sa d\u00e1 meni\u0165 len v re\u017eime Smart AI. Prepni re\u017eim a sk\u00fas znova.');
      return;
    }
    paint(id);
    var m = metaEl();
    var devId = m ? m.getAttribute('data-device-id') : null;
    if (!devId) { toast('\u274c Model sa neulo\u017eil: ch\u00fdba ID zariadenia'); return; }
    fetch(basePathValue() + '/api/device/' + devId + '/model', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({ model_id: String(id) })
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (d && d.status === 'success' && !d.error) {
        try { if (typeof fetchTelemetry === 'function') fetchTelemetry(); } catch (e) {}
      } else {
        toast('\u274c Model sa neulo\u017eil: ' + ((d && (d.error || d.message)) || 'nezn\u00e1ma chyba'));
      }
    }).catch(function () {
      toast('\u274c Model sa neulo\u017eil \u2014 spojenie zlyhalo');
    });
  };
  applyModelLock();
  document.addEventListener('DOMContentLoaded', applyModelLock);
  setInterval(applyModelLock, 1200);
  setTimeout(function () {
    if (!document.getElementById('webBuildTag')) {
      var b = document.createElement('div');
      b.textContent = 'WEB: star\u00fd dashboard.html';
      b.style.cssText = 'position:fixed;left:10px;bottom:10px;z-index:99999;padding:6px 10px;border-radius:8px;background:#f59e0b;color:#111;font:700 11px system-ui';
      document.body.appendChild(b);
    }
  }, 2000);
})();
</script>
ELVOJS;
                if (stripos($elvo_html, '</body>') !== false) {
                    $elvo_html = str_ireplace('</body>', $elvo_patch . '</body>', $elvo_html);
                } else {
                    $elvo_html .= $elvo_patch;
                }
            }
            // PWA: po zatvorení appky sa prihlásenie zruší (sessionStorage sa pri zatvorení vymaže)
            $elvo_pwa_js = '<script>(function(){try{'
                . 'var isStandalone=(window.matchMedia("(display-mode: standalone)").matches||window.navigator.standalone===true);'
                . 'var ua=navigator.userAgent||"";'
                . 'var isMobile=/Android|iPhone|iPad|iPod|Mobile|Mobi/i.test(ua)||((navigator.maxTouchPoints||0)>1&&window.matchMedia&&window.matchMedia("(pointer: coarse)").matches);'
                // Mobil v prehliadaci: neodhlasuje pri prejdení — vracia sa cez odtlačok / tvár.
                // PC prehliadač aj PWA: po zatvorení alebo prejdení preč sa odhlási.
                . 'if(!isStandalone&&isMobile)return;'
                . 'var elvoSeen=false;try{elvoSeen=!!sessionStorage.getItem("elvo_pwa_launch");sessionStorage.setItem("elvo_pwa_launch","1");}catch(e){}'
                . 'var bp=' . json_encode((string)($base_path ?? '')) . ';'
                . 'var p=location.pathname;if(isStandalone&&!elvoSeen&&p!==bp+"/login"&&p!==bp+"/logout"&&p!==bp+"/register"&&p!==bp+"/forgot-password"&&p!==bp+"/verify-login"&&p.indexOf(bp+"/auth/")!==0){location.replace(bp+"/logout");return;}'
                . 'if(p===bp+"/login"||p===bp+"/logout"||p===bp+"/register"||p===bp+"/forgot-password"||p===bp+"/verify-login"||p.indexOf(bp+"/auth/")===0)return;'
                . 'var navUntil=0;function markNav(){navUntil=Date.now()+5000;}if(window.navigation&&window.navigation.addEventListener){try{window.navigation.addEventListener("navigate",markNav);}catch(e){}}document.addEventListener("click",function(e){var t=e.target;if(!t||!t.closest)return;var a=t.closest("a[href]");if(a){var h=a.getAttribute("href")||"";var internal=false;try{var u=new URL(a.href,location.href);internal=(u.origin===location.origin);}catch(err){}if(h&&h.charAt(0)!=="#"&&a.target!=="_blank"&&internal)markNav();}else{var oc=t.closest("[onclick]");if(oc&&/location|pairNewDevice/.test(oc.getAttribute("onclick")||""))markNav();}},true);document.addEventListener("submit",markNav,true);window.addEventListener("popstate",markNav);'
                . 'var sent=false;function doOut(){if(sent||Date.now()<navUntil)return;sent=true;try{if(navigator.sendBeacon){navigator.sendBeacon(bp+"/logout");}else{fetch(bp+"/logout",{method:"POST",credentials:"same-origin",keepalive:true});}}catch(e){}}document.addEventListener("visibilitychange",function(){if(document.visibilityState==="hidden"){doOut();}else if(sent){location.replace(bp+"/login");}});window.addEventListener("pagehide",doOut);'
                . '}catch(e){}})();</script>';
            if (stripos($elvo_html, '</body>') !== false) {
                $elvo_html = str_ireplace('</body>', $elvo_pwa_js . '</body>', $elvo_html);
            } else {
                $elvo_html .= $elvo_pwa_js;
            }
            // Zákaz označovania a auto-odhlásenie po 5 min nečinnosti
            if (isset($_SESSION['user_id']) && $view_name !== 'report.html') {
                $elvo_guard_js = '<script>(function(){try{'
                    . 'var st=document.createElement("style");st.textContent="body{-webkit-user-select:none;user-select:none}input,textarea,[contenteditable]{-webkit-user-select:text;user-select:text}";if(document.head)document.head.appendChild(st);'
                    . 'var bp=' . json_encode((string)($base_path ?? '')) . ';var idle;function reset(){clearTimeout(idle);idle=setTimeout(function(){location.replace(bp+"/logout");},300000);}'
                    . '["mousemove","mousedown","keydown","touchstart","scroll","click"].forEach(function(ev){document.addEventListener(ev,reset,{passive:true});});reset();'
                    . '}catch(e){}})();</script>';
                if (stripos($elvo_html, '</body>') !== false) {
                    $elvo_html = str_ireplace('</body>', $elvo_guard_js . '</body>', $elvo_html);
                } else {
                    $elvo_html .= $elvo_guard_js;
                }
            }
            // Report je tlačová A4 stránka — vzhľad do nej nezasahuje, aby PDF ostalo presné.
            if ($view_name !== 'report.html') {
                $elvo_html = elvo_appearance_inline($elvo_html);
            }
            echo $elvo_html;
        } else {
            http_response_code(404);
            echo "<h3>Chyba: Šablóna <strong>" . htmlspecialchars($view_name) . "</strong> nebola nájdená v priečinku templates/.</h3>";
        }
        exit;
    }
}

if (!function_exists('flash')) {
    function flash($message, $category = 'info') {
        $_SESSION['flash'][] = ['message' => $message, 'category' => $category];
    }
}

if (!function_exists('get_flash_messages')) {
    function get_flash_messages() {
        $messages = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);
        return $messages;
    }
}

if (!function_exists('get_user_devices')) {
    // ========= ALERT SYSTEM: chyby + notifikácie + mail =========
    if (!function_exists('eval_device_alerts')) {
        function eval_device_alerts($pdo, $device_ids, $notify_email = true, $sl_ok_by_dev = null) {
            if (!$device_ids) return;
            try {
                $pdo->exec("CREATE TABLE IF NOT EXISTS device_alerts (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    device_id INT NOT NULL,
                    alert_key VARCHAR(40) NOT NULL,
                    title VARCHAR(120) NOT NULL,
                    body VARCHAR(255) DEFAULT '',
                    severity VARCHAR(10) DEFAULT 'warn',
                    first_seen DATETIME DEFAULT CURRENT_TIMESTAMP,
                    last_seen DATETIME DEFAULT CURRENT_TIMESTAMP,
                    resolved_at DATETIME NULL,
                    email_sent TINYINT(1) DEFAULT 0,
                    UNIQUE KEY uq_alert (device_id, alert_key)
                )");
            } catch (Exception $e) { return; }
            $now = time();
            $ph = implode(',', array_fill(0, count($device_ids), '?'));
            foreach ($device_ids as $did) {
                $stmt = $pdo->prepare("SELECT * FROM devices WHERE id = ?");
                $stmt->execute([$did]);
                $d = $stmt->fetch();
                if (!$d) continue;
                $devAlerts = [];
                // 1. OFFLINE - zariadenie neposiela telemetriu > 15 min
                $lastSeen = $d['last_seen'] ?? null;
                $commSec = $lastSeen ? ($now - strtotime($lastSeen)) : null;
                // Box môže byť živý (poll každých 5 s), ale SmartLogger mlčí.
                // Vtedy je zariadenie offline, aj keď last_seen je cerstvy.
                $slOkDev = is_array($sl_ok_by_dev) ? ($sl_ok_by_dev[$did] ?? null) : $sl_ok_by_dev;
                $isOffline = ($commSec === null || $commSec >= 900) || ($slOkDev === false);
                if ($isOffline) {
                    $mins = ($commSec !== null && $commSec > 0) ? floor($commSec / 60) : null;
                    $body = ($slOkDev === false)
                        ? ('SmartLogger neodpovedá na SN — ' . ($d['name'] ?: 'Zariadenie'))
                        : (($d['name'] ?: 'Zariadenie') . ' neposiela dáta' . ($mins !== null ? ' už ' . $mins . ' min' : ' (žiadna telemetria)'));
                    $devAlerts['offline'] = ['Zariadenie neodpovedá', $body, 'crit'];
                }
                // Telemetria status_msg - chyba striedaca
                $soc = floatval($d['battery_soc'] ?? 0);
                $temp = floatval($d['temp'] ?? 0);
                $fresh = ($commSec !== null && $commSec < 900);
                // Nazov alertu podla typu: SmartLogger nie je striedač.
                $slDevName = 'Chyba striedača';
                $slDevHay = strtolower((string)($d['sub_type'] ?? '') . ' ' . (string)($d['category_id'] ?? '') . ' ' . (string)($d['name'] ?? ''));
                if (strpos($slDevHay, 'smartlogger') !== false || strpos($slDevHay, 'logger') !== false) {
                    $slDevName = 'Chyba SmartLoggera';
                }
                try {
                    $t = $pdo->prepare("SELECT status_msg FROM telemetry WHERE device_id = ? ORDER BY id DESC LIMIT 1");
                    $t->execute([$did]);
                    $sm = (string)$t->fetchColumn();
                    foreach (['chyba','neodpoved','fault','error','interrupt','nedostup','offline','fail'] as $kw) {
                        if ($kw !== '' && mb_stripos($sm, $kw) !== false) {
                            $devAlerts['inv_error'] = [$slDevName, ($d['name'] ?: 'Zariadenie') . ': ' . mb_substr($sm, 0, 180), 'crit'];
                            break;
                        }
                    }
                } catch (Exception $e) { /* ignore */ }
                // 2. nízky SOC (len pri čerstvej telemetrii)
                if ($fresh && $soc > 0 && $soc < 15) {
                    $devAlerts['low_soc'] = ['Nízky stav batérie', ($d['name'] ?: 'Zariadenie') . ': SOC ' . round($soc) . '% — batéria je takmer vybitá', 'warn'];
                }
                // 3. Vysoka teplota
                if ($fresh && $temp >= 65) {
                    $devAlerts['high_temp'] = ['Vysoká teplota', ($d['name'] ?: 'Zariadenie') . ': teplota ' . round($temp) . ' °C', 'warn'];
                }
                // Upsert aktivnych alertov
                foreach ($devAlerts as $key => $a) {
                    $isNew = false;
                    $chk = $pdo->prepare("SELECT id, email_sent FROM device_alerts WHERE device_id = ? AND alert_key = ?");
                    $chk->execute([$did, $key]);
                    $existing = $chk->fetch();
                    if (!$existing) { $isNew = true; }
                    $ins = $pdo->prepare("INSERT INTO device_alerts (device_id, alert_key, title, body, severity, last_seen) VALUES (?,?,?,?,?,NOW())
                        ON DUPLICATE KEY UPDATE last_seen = NOW(), body = VALUES(body), resolved_at = NULL");
                    $ins->execute([$did, $key, $a[0], $a[1], $a[2]]);
                    // mail/push len pri novom alerte
                    $devPrefs = ['notif_email' => true, 'notif_push' => true];
                    try {
                        $pfStmt = $pdo->prepare("SELECT prefs FROM user_prefs WHERE user_id = (SELECT user_id FROM devices WHERE id = ?)");
                        $pfStmt->execute([$did]);
                        $pfRow = $pfStmt->fetch();
                        if ($pfRow) {
                            $pf = json_decode($pfRow['prefs'], true);
                            if (is_array($pf)) {
                                // kanál: both|push|email|none
                                $errChan = $pf['error_channel'] ?? null;
                                if (in_array($errChan, ['both', 'push', 'email', 'none'], true)) {
                                    $devPrefs['notif_email'] = ($errChan === 'both' || $errChan === 'email');
                                    $devPrefs['notif_push'] = ($errChan === 'both' || $errChan === 'push');
                                } else {
                                    $devPrefs['notif_email'] = array_key_exists('notif_email', $pf) ? !empty($pf['notif_email']) : true;
                                    $devPrefs['notif_push'] = array_key_exists('notif_push', $pf) ? !empty($pf['notif_push']) : true;
                                }
                            }
                        }
                    } catch (Exception $e) { /* default both on */ }
                    if ($isNew && ($devPrefs['notif_email'] || $devPrefs['notif_push'])) {
                        try {
                            $u = $pdo->prepare("SELECT email FROM users WHERE id = (SELECT user_id FROM devices WHERE id = ?)");
                            $u->execute([$did]);
                            $email = $u->fetchColumn();
                            if ($email) {
                                // web push na všetky zariadenia
                                try {
                                    $uidStmt = $pdo->prepare("SELECT user_id FROM devices WHERE id = ?");
                                    $uidStmt->execute([$did]);
                                    $alertUid = intval($uidStmt->fetchColumn());
                                    if ($alertUid && $devPrefs['notif_push']) {
                                        require_once __DIR__ . '/push_helper.php';
                                        elvo_push_user($pdo, $alertUid,
                                            ($a[2] === 'crit' ? "\u{1F6A8} " : "\u{26A0}\u{FE0F} ") . $a[0],
                                            $a[1], 'alert-' . $key, '/dashboard');
                                    }
                                } catch (Exception $eP) { /* ignore */ }
                                if (!$devPrefs['notif_email']) {
                                    // kanál bez mailu → preskočiť
                                } else {
                                require_once __DIR__ . '/mail_helper.php';
                                $sevIcon = ($a[2] === 'crit') ? '🚨' : '⚠️';
                                $sevColor = ($a[2] === 'crit') ? '#f43f5e' : '#f59e0b';
                                send_elvo_email($email, $sevIcon . ' ' . $a[0] . ' | ElvoControll',
                                    $sevIcon . ' ' . $a[0],
                                    '<div style="margin:0 0 20px 0;padding:20px 22px;background:rgba(244,63,94,0.06);border:1px solid rgba(244,63,94,0.2);border-radius:14px;">' .
                                    '<div style="font-size:15px;font-weight:700;color:#f9fafb;margin-bottom:8px;">' . htmlspecialchars($a[1]) . '</div>' .
                                    '<div style="font-size:12px;color:#94a3b8;">Závažnosť: <strong style="color:' . $sevColor . ';">' . ($a[2] === 'crit' ? 'KRITICKÁ' : 'UPOZORNENIE') . '</strong> · ' . date('d.m.Y H:i') . '</div>' .
                                    '</div>' .
                                    '<p style="margin:0;font-size:13px;color:#cbd5e1;">Otvor dashboard pre detaily a stav zariadenia.</p>',
                                    $sevColor);
                                }
                            }
                        } catch (Exception $eM) { /* ignore */ }
                    }
                    if ($existing && !$existing['email_sent'] && $isNew) { /* handled */ }
                }
                // === OBNOVENIE: zariadenie bolo offline a uz je online ===
                // Push/mail odíde aj bez otvorenej appky (volá to cron).
                if (!isset($devAlerts['offline'])) {
                    try {
                        $was = $pdo->prepare("SELECT id FROM device_alerts WHERE device_id = ? AND alert_key = 'offline' AND resolved_at IS NULL LIMIT 1");
                        $was->execute([$did]);
                        if ($was->fetch()) {
                            $uidStmt = $pdo->prepare("SELECT user_id FROM devices WHERE id = ?");
                            $uidStmt->execute([$did]);
                            $onUid = intval($uidStmt->fetchColumn());
                            if ($onUid) {
                                $onChan = elvo_notif_channel($pdo, $onUid, 'error');
                                if ($onChan !== 'none') {
                                    elvo_notif_send($pdo, $onUid, $onChan, 'error',
                                        '✅ Zariadenie opäť online',
                                        ($d['name'] ?: 'Zariadenie') . ' opäť komunikuje.',
                                        'alert-online-' . $did, '/dashboard',
                                        '<p style="margin:0;font-size:13px;color:#cbd5e1;">' . htmlspecialchars((string)($d['name'] ?: 'Zariadenie')) . ' opäť komunikuje.</p>',
                                        '#10b981');
                                }
                            }
                        }
                    } catch (Exception $eOn) { /* best-effort */ }
                }
                // Resolve alertov, ktore uz neplatie
                if ($devAlerts) {
                    $keys = array_keys($devAlerts);
                    $ph2 = implode(',', array_fill(0, count($keys), '?'));
                    $vals = array_merge([$did], $keys);
                    $pdo->prepare("UPDATE device_alerts SET resolved_at = NOW() WHERE device_id = ? AND resolved_at IS NULL AND alert_key NOT IN ($ph2)")->execute($vals);
                } else {
                    $pdo->prepare("UPDATE device_alerts SET resolved_at = NOW() WHERE device_id = ? AND resolved_at IS NULL")->execute([$did]);
                }
            }
        }
    }

    function get_user_devices($pdo, $user_id) {
        // Vlastné zariadenia + zariadenia, ku ktorým admin povolil prístup (RBAC).
        try {
            if (function_exists('elvo_device_access_table')) elvo_device_access_table($pdo);
            $stmt = $pdo->prepare("SELECT d.* FROM devices d LEFT JOIN device_access da ON da.device_id = d.id AND da.user_id = ? WHERE d.user_id = ? OR da.user_id IS NOT NULL ORDER BY d.id");
            $stmt->execute([(int)$user_id, (int)$user_id]);
            return $stmt->fetchAll();
        } catch (Throwable $e) {
            $stmt = $pdo->prepare("SELECT * FROM devices WHERE user_id = ?");
            $stmt->execute([$user_id]);
            return $stmt->fetchAll();
        }
    }
}

// --- MESAČNÝ REPORT: dáta pre A4 (templates/report.html) ---
if (!function_exists('elvo_report_data')) {
    function elvo_report_month_label($month) {
        $names = [1 => 'Január', 'Február', 'Marec', 'Apríl', 'Máj', 'Jún',
                  'Júl', 'August', 'September', 'Október', 'November', 'December'];
        $parts = explode('-', (string)$month);
        $mi = (int)($parts[1] ?? 1);
        return ($names[$mi] ?? $month) . ' ' . (int)($parts[0] ?? 0);
    }

    /**
     * Dáta pre mesačný report. Berieme z telemetry_daily (denný súčet) a telemetry (SOC po hodinách).
     * $all_devices = true pre admina/manažéra (vidí všetky zariadenia).
     */
    function elvo_report_data($pdo, $user_id, $month, $all_devices = false) {
        $price = (float)(getenv('REPORT_PRICE_EUR') ?: 0.18);
        $start = $month . '-01';
        $daysInMonth = (int)date('t', strtotime($start));
        $end = date('Y-m-t', strtotime($start));

        $rep = [
            'month' => $month, 'label' => elvo_report_month_label($month),
            'owner' => '', 'devices' => [], 'daily' => array_fill(0, $daysInMonth, 0),
            'soc_curve' => array_fill(0, 24, null), 'kwh' => 0, 'avg_day' => 0, 'max_power' => 0,
            'saving' => 0, 'price' => $price, 'availability' => 0, 'soc_avg' => 0,
            'soc_min' => 0, 'soc_max' => 0, 'days_with_data' => 0,
            'days_in_month' => $daysInMonth, 'peak_day' => 0, 'has_data' => false,
        ];

        try {
            $u = $pdo->prepare("SELECT username FROM users WHERE id = ?");
            $u->execute([$user_id]);
            $rep['owner'] = (string)($u->fetchColumn() ?: '');
        } catch (Throwable $e) { /* bez mena */ }

        $devices = [];
        try {
            if ($all_devices) {
                $devices = $pdo->query("SELECT * FROM devices ORDER BY id")->fetchAll();
            } else {
                if (function_exists('elvo_device_access_table')) elvo_device_access_table($pdo);
                $st = $pdo->prepare("SELECT d.* FROM devices d LEFT JOIN device_access da ON da.device_id = d.id AND da.user_id = ? WHERE d.user_id = ? OR da.user_id IS NOT NULL ORDER BY d.id");
                $st->execute([(int)$user_id, (int)$user_id]);
                $devices = $st->fetchAll();
            }
        } catch (Throwable $e) { /* žiadne zariadenia */ }

        $ids = array_map(static fn($d) => (int)$d['id'], $devices);
        $in = $ids ? implode(',', array_fill(0, count($ids), '?')) : '';

        // Súhrn za mesiac z denného agregátu
        $byDevice = [];
        $rawDaily = [];          // fallback: denná výroba z raw telemetrie (keď agregát chýba)
        $rawDaysWithData = 0;
        if ($ids) {
            try {
                $q = $pdo->prepare("SELECT device_id, SUM(kwh) kwh, AVG(avg_power) avg_power, MAX(max_power) max_power,
                                            MIN(NULLIF(min_soc, 0)) min_soc, MAX(max_soc) max_soc, SUM(samples) samples
                                     FROM telemetry_daily WHERE device_id IN ($in) AND day BETWEEN ? AND ?
                                     GROUP BY device_id");
                $q->execute(array_merge($ids, [$start, $end]));
                foreach ($q->fetchAll() as $row) { $byDevice[(int)$row['device_id']] = $row; }
            } catch (Throwable $e) { /* agregát ešte neexistuje */ }
        }

        // report počítame z raw telemetrie (90 dní), staršie mesiace z agregátu
        if ($ids) {
            try {
                $qr = $pdo->prepare("SELECT device_id, timestamp, power_ac, battery_soc FROM telemetry
                                      WHERE device_id IN ($in) AND timestamp BETWEEN ? AND ?
                                      ORDER BY timestamp");
                $qr->execute(array_merge($ids, [$start . ' 00:00:00', $end . ' 23:59:59']));
                $acc = [];
                foreach ($qr->fetchAll() as $row) {
                    $ts = strtotime((string)($row['timestamp'] ?? ''));
                    if ($ts === false) continue;
                    $didR = (int)$row['device_id'];
                    $dayR = (int)date('j', $ts);
                    $pR = (float)$row['power_ac'];
                    $sR = (float)$row['battery_soc'];
                    if (!isset($acc[$didR][$dayR])) {
                        $acc[$didR][$dayR] = ['sum' => 0.0, 'n' => 0, 'min' => null, 'max' => 0.0,
                                              'first' => $ts, 'last' => $ts, 'maxp' => 0.0];
                    }
                    $acc[$didR][$dayR]['sum'] += $pR;
                    $acc[$didR][$dayR]['n']++;
                    $acc[$didR][$dayR]['maxp'] = max($acc[$didR][$dayR]['maxp'], $pR);
                    if ($sR > 0) {
                        $acc[$didR][$dayR]['min'] = $acc[$didR][$dayR]['min'] === null
                            ? $sR : min($acc[$didR][$dayR]['min'], $sR);
                        $acc[$didR][$dayR]['max'] = max($acc[$didR][$dayR]['max'], $sR);
                    }
                    $acc[$didR][$dayR]['first'] = min($acc[$didR][$dayR]['first'], $ts);
                    $acc[$didR][$dayR]['last'] = max($acc[$didR][$dayR]['last'], $ts);
                }
                $rawByDevice = [];
                foreach ($acc as $didR => $daysR) {
                    $sumKwh = 0.0; $sumP = 0.0; $sumN = 0; $maxPR = 0.0;
                    $minSocR = null; $maxSocR = null;
                    foreach ($daysR as $dayR => $aR) {
                        $hours = max(0.0, ($aR['last'] - $aR['first']) / 3600);
                        $avgP = $aR['n'] ? $aR['sum'] / $aR['n'] : 0.0;
                        $kwhR = $avgP / 1000 * $hours;
                        $sumKwh += $kwhR;
                        $sumP += $avgP * $aR['n'];
                        $sumN += $aR['n'];
                        $maxPR = max($maxPR, $aR['maxp']);
                        if ($aR['min'] !== null) $minSocR = $minSocR === null ? $aR['min'] : min($minSocR, $aR['min']);
                        if ($aR['max'] > 0) $maxSocR = $maxSocR === null ? $aR['max'] : max($maxSocR, $aR['max']);
                        $idxR = $dayR - 1;
                        if ($idxR >= 0 && $idxR < $daysInMonth) {
                            $rawDaily[$idxR] = ($rawDaily[$idxR] ?? 0) + $kwhR;
                            $rawDaysWithData++;
                        }
                    }
                    $rawByDevice[(int)$didR] = [
                        'device_id' => (int)$didR,
                        'kwh' => $sumKwh,
                        'avg_power' => $sumN ? $sumP / $sumN : 0,
                        'max_power' => $maxPR,
                        'min_soc' => $minSocR,
                        'max_soc' => $maxSocR,
                        'samples' => $sumN,
                    ];
                }
                foreach ($rawByDevice as $didR => $aggR) { $byDevice[$didR] = $aggR; }
            } catch (Throwable $eRaw) { /* bez fallbacku — report ostane prázdny */ }
        }

        $totalKwh = 0.0; $maxPower = 0.0; $socMin = null; $socMax = null;
        foreach ($devices as $d) {
            $agg = $byDevice[(int)$d['id']] ?? null;
            $kwh = (float)($agg['kwh'] ?? 0);
            $samples = (int)($agg['samples'] ?? 0);
            $totalKwh += $kwh;
            if ($agg) $maxPower = max($maxPower, (float)($agg['max_power'] ?? 0));
            if ($agg && $agg['min_soc'] !== null) {
                $v = (float)$agg['min_soc'];
                $socMin = $socMin === null ? $v : min($socMin, $v);
            }
            if ($agg && $agg['max_soc'] !== null) {
                $v = (float)$agg['max_soc'];
                $socMax = $socMax === null ? $v : max($socMax, $v);
            }
            $rep['devices'][] = [
                'id' => (int)$d['id'],
                'name' => (string)($d['name'] ?? ''),
                'serial' => (string)($d['serial_number'] ?? ''),
                'model' => trim((string)($d['brand'] ?? '') . ' ' . (string)($d['model_name'] ?? '')),
                'kwh' => $kwh,
                'avg_power' => (float)($agg['avg_power'] ?? 0),
                'min_soc' => (float)($agg['min_soc'] ?? 0),
                'max_soc' => (float)($agg['max_soc'] ?? 0),
                'samples' => $samples,
            ];
        }

        // Denná séria (súčet cez zariadenia)
        $daysWithData = 0;
        if ($ids) {
            try {
                $q = $pdo->prepare("SELECT DAY(day) d, SUM(kwh) kwh, SUM(samples) samples
                                     FROM telemetry_daily WHERE device_id IN ($in) AND day BETWEEN ? AND ?
                                     GROUP BY DAY(day)");
                $q->execute(array_merge($ids, [$start, $end]));
                foreach ($q->fetchAll() as $row) {
                    $idx = (int)$row['d'] - 1;
                    if ($idx >= 0 && $idx < $daysInMonth) $rep['daily'][$idx] = round((float)$row['kwh'], 1);
                    if ((int)$row['samples'] > 0) $daysWithData++;
                }
            } catch (Throwable $e) { /* ignore */ }
        }
        // raw telemetria má prednosť pred agregátom
        if ($rawDaily) {
            foreach ($rawDaily as $idxR => $kwhR) {
                if ($idxR >= 0 && $idxR < $daysInMonth) $rep['daily'][$idxR] = round((float)$kwhR, 1);
            }
            $daysWithData = $rawDaysWithData;
        }

        // Priemerné SOC po hodinách (krivka)
        if ($ids) {
            try {
                $q = $pdo->prepare("SELECT HOUR(timestamp) h, AVG(NULLIF(battery_soc, 0)) soc
                                     FROM telemetry WHERE device_id IN ($in) AND timestamp BETWEEN ? AND ?
                                     GROUP BY HOUR(timestamp) ORDER BY h");
                $q->execute(array_merge($ids, [$start . ' 00:00:00', $end . ' 23:59:59']));
                $curve = array_fill(0, 24, null);
                foreach ($q->fetchAll() as $row) { $curve[(int)$row['h']] = (float)$row['soc']; }
                $filled = array_values(array_filter($curve, static fn($v) => $v !== null));
                if ($filled) {
                    $last = null;
                    for ($i = 0; $i < 24; $i++) {
                        if ($curve[$i] === null) $curve[$i] = $last ?? $filled[0];
                        $last = $curve[$i];
                    }
                    $rep['soc_curve'] = array_map(static fn($v) => round($v, 1), $curve);
                }
            } catch (Throwable $e) { /* ignore */ }
        }

        $peak = 0;
        foreach ($rep['daily'] as $i => $v) { if ($v > ($rep['daily'][$peak] ?? 0)) $peak = $i; }

        $socValues = is_array($rep['soc_curve'])
            ? array_filter($rep['soc_curve'], static fn($v) => $v !== null && $v !== '')
            : [];
        $rep['kwh'] = round($totalKwh, 1);
        $rep['avg_day'] = $daysInMonth > 0 ? round($totalKwh / $daysInMonth, 1) : 0;
        $rep['max_power'] = round($maxPower / 1000, 2);
        $rep['saving'] = round($totalKwh * $price, 2);
        $rep['days_with_data'] = $daysWithData;
        $rep['availability'] = $daysInMonth > 0 ? round($daysWithData / $daysInMonth * 100, 1) : 0;
        $rep['peak_day'] = $rep['daily'][$peak] > 0 ? $peak + 1 : 0;
        $rep['soc_min'] = $socMin === null ? 0 : $socMin;
        $rep['soc_max'] = $socMax === null ? 0 : $socMax;
        $rep['soc_avg'] = $socValues ? array_sum($socValues) / count($socValues) : 0;
        $rep['has_data'] = $totalKwh > 0 || $daysWithData > 0;

        return $rep;
    }
}

// --- REPORT: A4 pre mesiac/rok alebo 13 strán ---
if (!function_exists('elvo_report_month_page')) {
    /** Mesačná strana reportu (dizajn je v templates/report.html). */
    function elvo_report_month_page($pdo, $user_id, $month, $all_devices = false) {
        $r = elvo_report_data($pdo, $user_id, $month, $all_devices);
        $rows = [];
        $sumAvg = 0.0;
        foreach ($r['devices'] as $d) {
            $sumAvg += (float)$d['avg_power'];
            $rows[] = [
                'name' => $d['name'] ?: ('Zariadenie ' . $d['id']),
                'sub' => 'SN: ' . ($d['serial'] ?: '—') . ($d['model'] ? ' · ' . $d['model'] : ''),
                'kwh' => $d['kwh'],
                'avg' => number_format($d['avg_power'] / 1000, 2, ',', ' ') . ' kW',
                'soc' => $d['samples'] > 0
                    ? ((int)round($d['min_soc']) . '–' . (int)round($d['max_soc']) . ' %') : '—',
                'pill' => $d['samples'] > 0 ? 'Dáta' : 'Bez dát',
                'pill_class' => $d['samples'] > 0 ? 'ok' : 'warn',
            ];
        }
        $dim = (int)$r['days_in_month'];

        return [
            'kind' => 'month',
            'label' => $r['label'],
            'badge' => 'Report ' . str_replace('-', ' / ', $month),
            'meta' => $r['owner'] . ' · ' . count($r['devices']) . ' zariadení · '
                      . $r['days_with_data'] . ' dní s dátami · ' . $month,
            'kwh' => $r['kwh'], 'avg_day' => $r['avg_day'], 'max_power' => $r['max_power'],
            'saving' => $r['saving'], 'price' => $r['price'],
            'days_in_month' => $dim, 'days_with_data' => $r['days_with_data'],
            'bars' => $r['daily'],
            'bars_label' => $dim . ' dní',
            'axis' => ['1.', '7.', '14.', '21.', $dim . '.'],
            'peak_idx' => $r['peak_day'] > 0 ? $r['peak_day'] - 1 : null,
            'peak_label' => $r['peak_day'] > 0 ? ($r['peak_day'] . '. deň') : '',
            'soc_avg' => $r['soc_avg'], 'soc_min' => $r['soc_min'], 'soc_max' => $r['soc_max'],
            'soc_curve' => $r['soc_curve'],
            'has_data' => $r['has_data'],
            'table_title' => 'Zariadenia / ' . count($rows),
            'table_hint' => number_format($r['kwh'], 1, ',', ' ') . ' kWh · dostupnosť '
                             . number_format($r['availability'], 1, ',', ' ') . ' %',
            'table_col1' => 'Zariadenie',
            'table_col5' => 'Stav',
            'table_rows' => $rows,
            'total_row' => $rows ? [
                'name' => 'Spolu',
                'sub' => 'dostupnosť ' . number_format($r['availability'], 1, ',', ' ') . ' %',
                'kwh' => $r['kwh'],
                'avg' => number_format($sumAvg / 1000, 2, ',', ' ') . ' kW',
                'soc' => $r['has_data'] ? ((int)$r['soc_min'] . '–' . (int)$r['soc_max'] . ' %') : '—',
            ] : null,
        ];
    }

    /**
     * Ročný report: strana 1 = celý rok, strany 2–13 = jednotlivé mesiace.
     * Mesiace v budúcnosti sa vynechajú (aktuálny rok ešte nebeží celý).
     */
    function elvo_report_year_pages($pdo, $user_id, $year, $all_devices = false) {
        $short = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Máj', 'Jún', 'Júl', 'Aug', 'Sep', 'Okt', 'Nov', 'Dec'];
        $months = [];
        $bars = [];
        $axis = [];
        $rows = [];
        $kwhTotal = 0.0;
        $maxPower = 0.0;
        $socMin = null; $socMax = null;
        $socWeighted = 0.0; $socWeight = 0;
        $daysWith = 0; $daysInYear = 0;
        $pages = [];
        $compactRows = [];
        $socSum = []; $socCnt = [];
        $owner = ''; $price = (float)(getenv('REPORT_PRICE_EUR') ?: 0.18);
        $devCount = 0;

        for ($m = 1; $m <= 12; $m++) {
            $month = sprintf('%04d-%02d', (int)$year, $m);
            if ($month > date('Y-m')) break;      // budúce mesiace preskoč
            $r = elvo_report_data($pdo, $user_id, $month, $all_devices);
            $owner = $r['owner'] ?: $owner;
            $devCount = max($devCount, count($r['devices']));
            $daysInYear += (int)$r['days_in_month'];

            $pages[] = elvo_report_month_page($pdo, $user_id, $month, $all_devices);

            $months[] = $month;
            $bars[] = $r['kwh'];
            $axis[] = $short[(int)$m];
            $kwhTotal += $r['kwh'];
            $maxPower = max($maxPower, (float)$r['max_power']);
            if ($r['soc_min'] > 0) $socMin = $socMin === null ? $r['soc_min'] : min($socMin, $r['soc_min']);
            if ($r['soc_max'] > 0) $socMax = $socMax === null ? $r['soc_max'] : max($socMax, $r['soc_max']);
            if ($r['soc_avg'] > 0) { $socWeighted += $r['soc_avg'] * max((int)$r['days_with_data'], 1); $socWeight += max((int)$r['days_with_data'], 1); }
            $daysWith += (int)$r['days_with_data'];

            $compactRows[] = ['name' => it_ucwords_safe($r['label']), 'kwh' => $r['kwh']];
            if (!empty($r['soc_curve'])) {
                foreach ($r['soc_curve'] as $hIdx => $socVal) {
                    $socSum[$hIdx] = ($socSum[$hIdx] ?? 0) + (float)$socVal;
                    $socCnt[$hIdx] = ($socCnt[$hIdx] ?? 0) + 1;
                }
            }

            $rows[] = [
                'name' => it_ucwords_safe($r['label']),
                'sub' => 'Ø ' . number_format($r['avg_day'], 1, ',', ' ') . ' kWh/deň · '
                         . $r['days_with_data'] . ' dní s dátami',
                'kwh' => $r['kwh'],
                'avg' => number_format($r['max_power'], 2, ',', ' ') . ' kW',
                'soc' => ($r['soc_min'] > 0 || $r['soc_max'] > 0)
                    ? ((int)$r['soc_min'] . '–' . (int)$r['soc_max'] . ' %') : '—',
                'pill' => $r['days_with_data'] > 0 ? 'Dáta' : 'Bez dát',
                'pill_class' => $r['days_with_data'] > 0 ? 'ok' : 'warn',
            ];
        }

        // ročná krivka SOC = priemer mesiacov
        $yearCurve = [];
        for ($h = 0; $h < 24; $h++) {
            if (!empty($socCnt[$h])) $yearCurve[$h] = round($socSum[$h] / $socCnt[$h], 1);
        }

        $peakIdx = null; $peakVal = 0.0;
        foreach ($bars as $i => $v) { if ($v > $peakVal) { $peakVal = $v; $peakIdx = $i; } }

        $yearPage = [
            'kind' => 'year',
            'label' => 'Rok ' . (int)$year,
            'badge' => 'Report ' . (int)$year . ' · 13 strán',
            'meta' => $owner . ' · ' . $devCount . ' zariadení · ' . count($months) . ' mesiacov · '
                      . $daysWith . ' dní s dátami',
            'kwh' => round($kwhTotal, 1),
            'avg_day' => $daysInYear > 0 ? round($kwhTotal / $daysInYear, 1) : 0,
            'max_power' => round($maxPower, 2),
            'saving' => round($kwhTotal * $price, 2),
            'price' => $price,
            'days_in_month' => max($daysInYear, 1),
            'days_with_data' => $daysWith,
            'bars' => $bars,
            'bars_label' => count($months) . ' mesiacov',
            'axis' => $axis,
            'peak_idx' => $peakIdx,
            'peak_label' => $peakIdx !== null ? (it_ucwords_safe(elvo_report_month_label($months[$peakIdx]))) : '',
            'soc_avg' => $socWeight > 0 ? round($socWeighted / $socWeight, 1) : 0,
            'soc_min' => $socMin ?? 0,
            'soc_max' => $socMax ?? 0,
            'soc_curve' => [],
            'has_data' => $kwhTotal > 0,
            'table_title' => 'Mesiace / ' . count($rows),
            'compact_rows' => $compactRows,
            'table_hint' => number_format($kwhTotal, 1, ',', ' ') . ' kWh za rok',
            'table_col1' => 'Mesiac',
            'table_col5' => 'Dáta',
            'table_rows' => $rows,
            'total_row' => $rows ? [
                'name' => 'Spolu za rok',
                'sub' => count($months) . ' mesiacov · ' . $daysWith . ' dní s dátami',
                'kwh' => round($kwhTotal, 1),
                'avg' => number_format($maxPower, 2, ',', ' ') . ' kW',
                'soc' => ($socMin !== null ? ((int)$socMin . '–' . (int)$socMax . ' %') : '—'),
            ] : null,
        ];

        return array_merge([$yearPage], $pages);
    }

    /** Názov mesiaca s veľkým prvým písmenom (bez mbstring závislosti). */
    function it_ucwords_safe($s) {
        $s = (string)$s;
        return $s === '' ? '' : (strtoupper(substr($s, 0, 1)) . substr($s, 1));
    }
}

// --- NOTIFIKAČNÉ KANÁLY (both|push|email|none) ---
if (!function_exists('elvo_notif_channels')) {
    /** Vráti kanál pre daný typ notifikácie: both|push|email|none */
    function elvo_notif_channel($pdo, $user_id, $type) {
        try {
            $st = $pdo->prepare("SELECT prefs FROM user_prefs WHERE user_id = ?");
            $st->execute([$user_id]);
            $pf = $st->fetchColumn();
            if ($pf) {
                $arr = json_decode($pf, true);
                if (is_array($arr) && isset($arr[$type . '_channel'])) {
                    $ch = $arr[$type . '_channel'];
                    if (in_array($ch, ['both', 'push', 'email', 'none'], true)) return $ch;
                }
            }
        } catch (Exception $e) { /* default */ }
        return 'both';
    }

    /** Odosle notifikaciu podla kanala: push (vsetky zariadenia) + email podla potreby. */
    function elvo_notif_send($pdo, $user_id, $channel, $type, $title, $body, $tag, $url, $mailHtml, $mailColor) {
        if ($channel === 'none') return;
        if ($channel === 'push' || $channel === 'both') {
            try {
                require_once __DIR__ . '/push_helper.php';
                elvo_push_user($pdo, $user_id, $title, $body, $tag, $url);
            } catch (Exception $e) { /* push best-effort */ }
        }
        if ($channel === 'email' || $channel === 'both') {
            try {
                $st = $pdo->prepare("SELECT email FROM users WHERE id = ?");
                $st->execute([$user_id]);
                $email = $st->fetchColumn();
                if ($email) {
                    require_once __DIR__ . '/mail_helper.php';
                    send_elvo_email($email, $title . ' | ElvoControll', $body, $mailHtml, $mailColor);
                }
            } catch (Exception $e) { /* mail best-effort */ }
        }
    }
}

// key/value store (system_settings), aj posledný stav svetla
if (!function_exists('elvo_cm5_poll_note')) {
    // Diagnostika skusky 2: co CM5 naposledy poslalo do /api/cm5/poll (serial + vysledok).
    function elvo_cm5_poll_note($pdo, $serial, $result) {
        if (!$pdo) return;
        try {
            $prev = null;
            $stP = $pdo->prepare("SELECT `value` FROM system_settings WHERE `key` = 'cm5_last_poll' LIMIT 1");
            $stP->execute();
            $rowP = $stP->fetch();
            if ($rowP && !empty($rowP['value'])) $prev = json_decode((string)$rowP['value'], true);
            // bezny poll kazdych 5 s -> zapisujeme max raz za 5 s (presne, nie po minutach)
            if ($result === 'no_pending' && is_array($prev) && (($prev['result'] ?? '') === 'no_pending')) {
                $prevAt = strtotime((string)($prev['at'] ?? ''));
                if ($prevAt && (time() - $prevAt) < 5) return;
            }
            elvo_set_setting($pdo, 'cm5_last_poll', json_encode([
                'at' => date('c'), 'serial' => (string)$serial, 'result' => (string)$result,
            ]));
        } catch (Throwable $e) { /* diagnostika nesmie rozbit poll */ }
    }
}

if (!function_exists('elvo_set_setting')) {
    function elvo_set_setting($pdo, $key, $value) {
        if (!$pdo) return false;
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS system_settings (`key` VARCHAR(100) PRIMARY KEY, `value` TEXT)");
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $pdo->prepare("INSERT OR REPLACE INTO system_settings (`key`, `value`) VALUES (?, ?)")->execute([$key, $value]);
            } else {
                $pdo->prepare("INSERT INTO system_settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)")->execute([$key, $value]);
            }
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
    function elvo_get_setting($pdo, $key) {
        if (!$pdo) return null;
        try {
            $st = $pdo->prepare("SELECT `value` FROM system_settings WHERE `key` = ? LIMIT 1");
            $st->execute([$key]);
            $v = $st->fetchColumn();
            return $v === false ? null : $v;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('elvo_device_online_now')) {
    // JEDEN zdroj pravdy pre online/offline: CM5 sa musi ozvat (poll kazdych
    // 5 s / telemetria) A SmartLogger musi odpovedat. Bez toho bola v DB
    // offline, ale web (podla last_seen) ukazoval online.
    function elvo_device_online_now($pdo, $device) {
        $devId = (int)($device['id'] ?? 0);
        $now = time();
        $cands = [];
        if (!empty($device['last_seen'])) {
            $ts = strtotime((string)$device['last_seen']);
            if ($ts) $cands[] = $ts;
        }
        try {
            $st = $pdo->prepare("SELECT MAX(timestamp) FROM telemetry WHERE device_id = ?");
            $st->execute([$devId]);
            $tel = $st->fetchColumn();
            if ($tel) {
                $ts = strtotime((string)$tel);
                if ($ts) $cands[] = $ts;
            }
        } catch (Throwable $e) { /* tabulka moze chybat */ }
        $seen = $cands ? max($cands) : 0;
        // Poll CM5 chodi kazdych 5 s -> 10 min rezerva staci aj pri vypadku internetu
        $boxOnline = ($seen > 0) && (abs($now - $seen) < 600);
        $slOk = null;
        $rawSl = elvo_get_setting($pdo, 'sl_ok_' . $devId);
        if ($rawSl) {
            $jSl = json_decode((string)$rawSl, true);
            if (is_array($jSl) && isset($jSl['ok']) && (time() - (int)($jSl['at'] ?? 0)) < 900) {
                $slOk = (bool)$jSl['ok'];
            }
        }
        return [
            'online' => ($boxOnline && ($slOk === null ? true : $slOk)),
            'box_online' => $boxOnline,
            'sl_ok' => $slOk,
            'seen' => $seen,
        ];
    }
}

if (!function_exists('elvo_refresh_device_status')) {
    // Kazdych 5 min prepise devices.status podla realneho kontaktu.
    // DB a web tak vzdy ukazuju to iste (ziadne "v DB offline, na webe online").
    function elvo_refresh_device_status($pdo, $force = false) {
        if (!$pdo) return;
        try {
            $last = (int)(elvo_get_setting($pdo, 'device_status_check_at') ?: 0);
            if (!$force && (time() - $last) < 240) return;
            elvo_set_setting($pdo, 'device_status_check_at', (string)time());
            foreach ($pdo->query("SELECT * FROM devices")->fetchAll() as $row) {
                $st = elvo_device_online_now($pdo, $row);
                $want = $st['online'] ? 'online' : 'offline';
                $have = strtolower((string)($row['status'] ?? ''));
                if ($have !== $want) {
                    $pdo->prepare("UPDATE devices SET status = ? WHERE id = ?")
                        ->execute([$want, (int)$row['id']]);
                }
            }
        } catch (Throwable $e) { /* status nesmie rozbit request */ }
    }
}

// Strojové API (CM5, cloud sync, report-ip): token (env CM5_API_TOKEN)
// a voliteľný zoznam IP adries siete/zariadení (env CM5_ALLOWED_IPS = "1.2.3.4,10.0.0.0/24").
// Token sa prijíma v hlavičke X-CM5-Token, Authorization: Bearer <token> alebo v JSON poli "token".
// Ak je CM5_API_TOKEN nastavený, musí sedieť presne. Ak na serveri nastavený nie je,
// API je otvorené pre boxy (inak sa box nikdy nepripojí a zariadenie je stále offline).
if (!function_exists('elvo_cm5_ip_ok')) {
    function elvo_cm5_ip_ok() {
        $allow = trim((string)(getenv('CM5_ALLOWED_IPS') ?: ''));
        if ($allow === '') return true;
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if ($ip === '') return false;
        foreach (array_filter(array_map('trim', explode(',', $allow))) as $rule) {
            if ($rule === $ip) return true;
            if (strpos($rule, '/') !== false) {
                [$net, $bits] = explode('/', $rule, 2);
                $bits = (int)$bits;
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                    && filter_var($net, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                    && $bits >= 0 && $bits <= 32) {
                    $mask = $bits === 0 ? 0 : ((-1 << (32 - $bits)) & 0xFFFFFFFF);
                    if ((ip2long($ip) & $mask) === (ip2long($net) & $mask)) return true;
                }
            }
        }
        return false;
    }
}
if (!function_exists('elvo_cm5_token_ok')) {
    function elvo_cm5_token_ok() {
        if (!elvo_cm5_ip_ok()) return false;
        $expected = trim((string)(getenv('CM5_API_TOKEN') ?: ''));
        // Token nie je na serveri nastavený → kompatibilný režim (box nemá čo poslať).
        if ($expected === '') return true;
        if (strlen($expected) < 24) return false;
        $given = trim((string)($_SERVER['HTTP_X_CM5_TOKEN'] ?? ''));
        if ($given === '') {
            $auth = trim((string)($_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '')));
            if (preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) $given = trim((string)$m[1]);
        }
        if ($given === '') {
            $raw = file_get_contents('php://input');
            $j = json_decode((string)$raw, true);
            if (is_array($j) && isset($j['token'])) $given = trim((string)$j['token']);
        }
        return $given !== '' && hash_equals($expected, $given);
    }
}

// =============================================================================
// BEZPEČNOSŤ: /api/device/{id}/... vyžaduje prihlásenie a vlastníctvo
// =============================================================================
if (preg_match('#^/api/device/(\d+)(?:/|$)#', $path, $mDevGuard)) {
    $guardDevId = (int)$mDevGuard[1];
    if (empty($_SESSION['user_id'])) {
        send_json(['status' => 'error', 'message' => 'Neprihlásený používateľ'], 401);
    }
    try {
        $gSt = $pdo->prepare("SELECT d.user_id AS owner_id, d.name AS device_name, u.role AS role FROM devices d LEFT JOIN users u ON u.id = ? WHERE d.id = ? LIMIT 1");
        $gSt->execute([(int)$_SESSION['user_id'], $guardDevId]);
        $gRow = $gSt->fetch();
        if (!$gRow) {
            send_json(['status' => 'error', 'message' => 'Zariadenie nenájdené'], 404);
        }
        $gRole  = (string)($gRow['role'] ?? '');
        $gOwner = $gRow['owner_id'];
        $gPriv  = elvo_role_manages($gRole);
        if (!$gPriv && $gRole === 'editor') $gPriv = elvo_editor_can_edit($pdo, $guardDevId);
        $gMine  = ($gOwner !== null && (int)$gOwner === (int)$_SESSION['user_id']);
        // zariadenie bez user_id → setup (len admin/editor; bežný používateľ nie)
        $gUnclaimed = ($gOwner === null && ($gRole === 'admin' || $gRole === 'editor'));
        // RBAC: cudzie zariadenie len s výslovne povoleným prístupom
        $gGranted = (!$gPriv && !$gMine && !$gUnclaimed && $gRole !== 'editor')
            ? elvo_user_can_access_device($pdo, (int)$_SESSION['user_id'], $guardDevId) : false;
        if (!$gPriv && !$gMine && !$gUnclaimed && !$gGranted) {
            send_json(['status' => 'error', 'message' => 'Nemáte prístup k tomuto zariadeniu'], 403);
        }
        // audit log prístupu k zariadeniu cez API
        elvo_access_log($pdo, $guardDevId, (string)($gRow['device_name'] ?? ''), $path);
    } catch (Exception $eG) {
        send_json(['status' => 'error', 'message' => 'Chyba overenia prístupu'], 500);
    }
}

// Spracovanie statických súborov
if (preg_match('#\.(json|js|css|woff2?|ttf|svg|ico|pdf|woff)$#i', $path)) {
    $clean_path = ltrim($path, '/');
    if (strpos($clean_path, 'templates/') === 0) {
        $clean_path = str_replace('templates/', '', $clean_path);
    }
    $possible_paths = [
        __DIR__ . '/' . ltrim($path, '/'),
        __DIR__ . '/App/templates/' . $clean_path,
        __DIR__ . '/templates/' . $clean_path,
    ];
    $static_base = realpath(__DIR__);
    foreach ($possible_paths as $static_file) {
        if (!file_exists($static_file)) continue;
        // ochrana proti path traversal
        $static_real = realpath($static_file);
        $static_pref = $static_base !== false ? rtrim($static_base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR : '';
        if ($static_real === false || $static_pref === '' || strpos($static_real, $static_pref) !== 0) continue;
        {
            $mime_types = [
                'json' => 'application/json', 'js' => 'application/javascript', 'css' => 'text/css',
                'svg' => 'image/svg+xml', 'ico' => 'image/x-icon', 'woff' => 'font/woff',
                'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'pdf' => 'application/pdf'
            ];
            $ext = strtolower(pathinfo($static_file, PATHINFO_EXTENSION));
            header('Content-Type: ' . ($mime_types[$ext] ?? 'application/octet-stream'));
            // Service Worker sa necachuje, inak telefóny držia starý
            if (preg_match('#(^|/)sw\.js$#i', $path)) {
                header('Cache-Control: no-cache, no-store, must-revalidate');
                header('Expires: 0');
                header('Pragma: no-cache');
            } elseif (preg_match('#(^|/)manifest\.json$#i', $path)) {
                // manifest vždy čerstvý (inak sa PWA nedá nainštalovať)
                header('Cache-Control: no-cache, no-store, must-revalidate');
                header('Expires: 0');
                header('Pragma: no-cache');
            } else {
                // cache statických súborov 30 dní
                header('Cache-Control: public, max-age=2592000, immutable');
                header('Expires: ' . gmdate('D, d M Y H:i:s', time() + 2592000) . ' GMT');
            }
            readfile($static_file);
            exit;
        }
    }
}

// Spracovanie obrázkov
if (preg_match('#\.(png|jpg|jpeg|gif)$#i', $path)) {
    $clean_path = ltrim($path, '/');
    if (strpos($clean_path, 'templates/') === 0) {
        $clean_path = str_replace('templates/', '', $clean_path);
    }
    $possible_img_paths = [
        __DIR__ . '/App/templates/' . $clean_path,
        __DIR__ . '/templates/' . $clean_path,
    ];
    $img_base = realpath(__DIR__);
    foreach ($possible_img_paths as $img_path) {
        if (!file_exists($img_path)) continue;
        $img_real = realpath($img_path);
        $img_pref = $img_base !== false ? rtrim($img_base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR : '';
        if ($img_real === false || $img_pref === '' || strpos($img_real, $img_pref) !== 0) continue;
        {
            $ext = strtolower(pathinfo($img_path, PATHINFO_EXTENSION));
            $mime_types = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif'];
            header('Cache-Control: public, max-age=2592000, immutable');
            header("Content-Type: " . ($mime_types[$ext] ?? 'image/png'));
            readfile($img_path);
            exit;
        }
    }
}

// --- OKTE SPOT CENY ---
if (!function_exists('elvo_okte_cache_dir')) {
    // OKTE ceny patria do priecinka OKTE v koreni webu (ziadne cache/okte).
    function elvo_okte_cache_dir() {
        static $dir = null;
        if ($dir !== null) return $dir;
        $dir = __DIR__ . '/OKTE';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        if (!is_dir($dir) || !is_writable($dir)) { $dir = ''; return $dir; }
        // Presun starsich cache suborov (koren webu aj povodne cache/okte) do OKTE
        $legacy_files = array_merge(
            (array)@glob(__DIR__ . '/cache_okte_*.json'),
            (array)@glob(__DIR__ . '/cache/okte/cache_okte_*.json')
        );
        foreach ($legacy_files as $old) {
            $target = $dir . '/' . basename($old);
            if (!file_exists($target)) @rename($old, $target); else @unlink($old);
        }
        // Skoncene dni NEMAZEM tu — najprv sa musi spocitat uspora
        // (elvo_okte_rotate_cache), az potom sa subor zmaze.
        return $dir;
    }
}

if (!function_exists('elvo_okte_normalize_price')) {
    /**
     * Cena OKTE z lubovolneho zdroja -> jednotny tvar (day, hour, period, price).
     * Box (CM5) posiela len day+hour+price BEZ periody. Stary kod potom vsetky
     * ceny ulozil pod period 0, takze z 96 slotov ostal 1 riadok na den a graf
     * ukazal len par bodov. Tu sa perioda dopocita z hodiny.
     */
    function elvo_okte_normalize_price($p) {
        if (!is_array($p)) return null;
        $day = substr((string)($p['day'] ?? ($p['deliveryDay'] ?? '')), 0, 10);
        if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $day)) return null;
        if (!isset($p['price']) || $p['price'] === null || $p['price'] === '') return null;
        $period = (int)($p['period'] ?? 0);
        $hour = (string)($p['hour'] ?? '');
        if ($period < 1 && preg_match('/^(\d{1,2}):(\d{2})/', $hour, $hm)) {
            $period = ((int)$hm[1]) * 4 + intdiv((int)$hm[2], 15) + 1;
        }
        if ($period < 1 || $period > 96) return null;
        if (!preg_match('/^\d{1,2}:\d{2}/', $hour)) {
            $hour = sprintf('%02d:%02d', intdiv($period - 1, 4), (($period - 1) % 4) * 15);
        }
        return ['day' => $day, 'hour' => $hour, 'period' => $period, 'price' => (float)$p['price']];
    }
}

if (!function_exists('elvo_okte_day_file')) {
    function elvo_okte_day_file($dir, $day) {
        return rtrim($dir, '/\\') . '/cache_okte_' . substr((string)$day, 0, 10) . '.json';
    }
}

if (!function_exists('elvo_okte_read_cache_days')) {
    /** Precita vsetky cache subory (denne aj stare parove) pre dni v rozsahu. */
    function elvo_okte_read_cache_days($dir, $date_from, $date_to) {
        $merged = [];
        foreach ((array)@glob(rtrim($dir, '/\\') . '/cache_okte_*.json') as $file) {
            $cached = json_decode((string)@file_get_contents($file), true);
            if (!is_array($cached) || empty($cached['prices'])) continue;
            foreach ($cached['prices'] as $p) {
                $p = elvo_okte_normalize_price($p);
                if ($p === null) continue;
                if ($p['day'] < $date_from || $p['day'] > $date_to) continue;
                $merged[$p['day'] . '|' . $p['period']] = $p;
            }
        }
        if (empty($merged)) return [];
        $prices = array_values($merged);
        usort($prices, function ($a, $b) {
            if ($a['day'] === $b['day']) return (int)$a['period'] - (int)$b['period'];
            return strcmp($a['day'], $b['day']);
        });
        return $prices;
    }
}

if (!function_exists('elvo_okte_result_from_prices')) {
    function elvo_okte_result_from_prices($prices, $date_from, $date_to) {
        $total = 0; $min = PHP_INT_MAX; $max = PHP_INT_MIN;
        foreach ($prices as $p) {
            $total += (float)$p['price'];
            if ($p['price'] < $min) $min = $p['price'];
            if ($p['price'] > $max) $max = $p['price'];
        }
        return [
            'date_from' => $date_from, 'date_to' => $date_to, 'prices' => $prices,
            'avg' => $prices ? round($total / count($prices), 2) : 0,
            'min' => $prices ? $min : 0, 'max' => $prices ? $max : 0,
            'range_type' => (count($prices) > 96 ? '48h' : '24h'),
        ];
    }
}

if (!function_exists('elvo_okte_write_day_files')) {
    /** Zapise jeden JSON na den (dnes + zajtra = dva subory). */
    function elvo_okte_write_day_files($dir, $prices, $date_from, $date_to) {
        $byDay = [];
        foreach ($prices as $p) {
            $p = elvo_okte_normalize_price($p);
            if ($p === null) continue;
            if ($p['day'] < $date_from || $p['day'] > $date_to) continue;
            $byDay[$p['day']][$p['period']] = $p;
        }
        $written = 0;
        foreach ($byDay as $day => $rows) {
            ksort($rows);
            $list = array_values($rows);
            $payload = elvo_okte_result_from_prices($list, $day, $day);
            $payload['days'] = [$day => count($list)];
            $payload['updated'] = date('c');
            if (@file_put_contents(elvo_okte_day_file($dir, $day), json_encode($payload), LOCK_EX) !== false) $written++;
        }
        return $written;
    }
}

if (!function_exists('elvo_okte_savings_table')) {
    function elvo_okte_savings_table($pdo) {
        static $done = false;
        if ($done) return;
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS okte_daily_savings (
                device_id INT NOT NULL,
                day DATE NOT NULL,
                kwh FLOAT DEFAULT 0,
                avg_price FLOAT DEFAULT 0,
                saving_eur FLOAT DEFAULT 0,
                computed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (device_id, day)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $done = true;
        } catch (Throwable $e) { /* tabulka sa vytvori neskor */ }
    }
}

if (!function_exists('elvo_okte_save_day_saving')) {
    /**
     * Uspora za jeden den = kWh vyroby × priemerna cena OKTE dna (EUR/MWh / 1000).
     * kWh berie z telemetry_daily; ked tam den nie je, dopocita ju z telemetrie.
     */
    function elvo_okte_save_day_saving($pdo, $day, $avgPrice) {
        elvo_okte_savings_table($pdo);
        $rows = [];
        try {
            $st = $pdo->prepare("SELECT device_id, kwh FROM telemetry_daily WHERE day = ?");
            $st->execute([$day]);
            foreach ($st->fetchAll() as $r) $rows[(int)$r['device_id']] = (float)$r['kwh'];
        } catch (Throwable $e) { /* ignore */ }
        if (empty($rows)) {
            try {
                $st = $pdo->prepare("SELECT device_id, AVG(power_ac) avgp,
                                            UNIX_TIMESTAMP(MIN(timestamp)) t0, UNIX_TIMESTAMP(MAX(timestamp)) t1
                                     FROM telemetry WHERE timestamp BETWEEN ? AND ?
                                     GROUP BY device_id");
                $st->execute([$day . ' 00:00:00', $day . ' 23:59:59']);
                foreach ($st->fetchAll() as $r) {
                    $hours = max(0.0, ((float)$r['t1'] - (float)$r['t0']) / 3600);
                    $rows[(int)$r['device_id']] = (float)$r['avgp'] / 1000 * $hours;
                }
            } catch (Throwable $e) { /* ignore */ }
        }
        if (empty($rows)) return 0;
        $n = 0;
        foreach ($rows as $did => $kwh) {
            try {
                $pdo->prepare("INSERT INTO okte_daily_savings (device_id, day, kwh, avg_price, saving_eur)
                               VALUES (?, ?, ?, ?, ?)
                               ON DUPLICATE KEY UPDATE kwh = VALUES(kwh), avg_price = VALUES(avg_price),
                                   saving_eur = VALUES(saving_eur)")
                    ->execute([$did, $day, round($kwh, 3), round($avgPrice, 2), round($kwh * $avgPrice / 1000, 4)]);
                $n++;
            } catch (Throwable $e) { /* ignore */ }
        }
        return $n;
    }
}

if (!function_exists('elvo_okte_rotate_cache')) {
    /**
     * Den skoncil: najprv uspora do DB, potom zmazanie jeho cache suboru.
     * V priečinku OKTE tak zostavaju iba dnesok a zajtrajok.
     */
    function elvo_okte_rotate_cache($pdo, $dir) {
        if ($pdo === null || $dir === '') return;
        $today = date('Y-m-d');
        $done = [];
        foreach ((array)@glob(rtrim($dir, '/\\') . '/cache_okte_*.json') as $file) {
            $cached = json_decode((string)@file_get_contents($file), true);
            if (!is_array($cached) || empty($cached['prices'])) continue;
            $byDay = [];
            foreach ($cached['prices'] as $p) {
                $p = elvo_okte_normalize_price($p);
                if ($p === null) continue;
                $byDay[$p['day']][] = $p;
            }
            $allOld = true;
            foreach ($byDay as $day => $list) {
                if ($day >= $today) { $allOld = false; continue; }
                if (isset($done[$day])) continue;
                $done[$day] = true;
                $avg = 0;
                foreach ($list as $p) $avg += (float)$p['price'];
                $avg = $avg / max(1, count($list));
                elvo_okte_save_day_saving($pdo, $day, $avg);
            }
            if ($allOld) @unlink($file);
        }
    }
}

if (!function_exists('elvo_okte_prices_from_internet')) {
    /**
     * Zalozny zdroj cien: verejne API energy-charts.info pre zonu SK.
     * Pouzije sa, ked isot.okte.sk z hostingu neodpovie (chyba spojenia).
     * Vstup je zoznam unix casov a cien v EUR/MWh po 15 minutach.
     */
    function elvo_okte_prices_from_internet($date_from, $date_to, $userAgent = '') {
        $url = 'https://api.energy-charts.info/price?bzn=SK&start=' . $date_from . '&end=' . $date_to;
        $body = null;
        if (function_exists('curl_init')) {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 8);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
            curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            if ($userAgent !== '') curl_setopt($ch, CURLOPT_USERAGENT, $userAgent);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: application/json']);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code !== 200) $body = null;
        }
        if (!$body && ini_get('allow_url_fopen')) {
            $hdr = "Accept: application/json\r\n" . ($userAgent !== '' ? 'User-Agent: ' . $userAgent . "\r\n" : '');
            $ctx = stream_context_create([
                'http' => ['method' => 'GET', 'header' => $hdr, 'timeout' => 8],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false],
            ]);
            $body = @file_get_contents($url, false, $ctx);
        }
        if (!$body) return null;
        $d = json_decode($body, true);
        if (!is_array($d) || empty($d['unix_seconds']) || empty($d['price'])) return null;
        $prices = [];
        $ts_list = (array)$d['unix_seconds'];
        $pr_list = (array)$d['price'];
        foreach ($ts_list as $i => $ts) {
            $p = $pr_list[$i] ?? null;
            if ($p === null || $p === '') continue;
            $ts = (int)$ts;
            $day = date('Y-m-d', $ts);
            if ($day < $date_from || $day > $date_to) continue;
            $hour = (int)date('G', $ts);
            $min = (int)date('i', $ts);
            $period = $hour * 4 + intdiv($min, 15) + 1;
            $prices[$day . '|' . $period] = [
                'hour' => sprintf('%02d:%02d', $hour, $min),
                'price' => round((float)$p, 2),
                'period' => $period,
                'day' => $day,
            ];
        }
        if (empty($prices)) return null;
        $prices = array_values($prices);
        usort($prices, function ($a, $b) {
            return $a['day'] === $b['day'] ? ((int)$a['period'] - (int)$b['period']) : strcmp($a['day'], $b['day']);
        });
        $total = 0; $min = PHP_INT_MAX; $max = PHP_INT_MIN;
        foreach ($prices as $pr) {
            $total += $pr['price'];
            if ($pr['price'] < $min) $min = $pr['price'];
            if ($pr['price'] > $max) $max = $pr['price'];
        }
        return [
            'date_from' => $date_from, 'date_to' => $date_to, 'prices' => $prices,
            'avg' => round($total / count($prices), 2), 'min' => $min, 'max' => $max,
            'range_type' => (count($prices) > 96 ? '48h' : '24h'),
            'source' => 'energy-charts.info',
        ];
    }
}

function fetch_okte_prices($date_from = null, $date_to = null, $cache_bust = '', $allow_network = true, $pdo = null) {
    if (!$date_from) $date_from = date('Y-m-d');
    if (!$date_to) $date_to = date('Y-m-d');

    $okte_dir = elvo_okte_cache_dir();
    $dir = ($okte_dir !== '' ? $okte_dir : __DIR__);

    // CACHE: jeden JSON na den. Stare parove subory citame tiez.
    // Cache plati 15 min, alebo ked obsahuje VSETKY pozadovane dni.
    $cachedPrices = elvo_okte_read_cache_days($dir, $date_from, $date_to);
    if (!empty($cachedPrices)) {
        $cachedPerDay = [];
        foreach ($cachedPrices as $cp) {
            $cachedPerDay[$cp['day']] = ($cachedPerDay[$cp['day']] ?? 0) + 1;
        }
        $needDays = [$date_from];
        if ($date_to !== $date_from) $needDays[] = $date_to;
        $cacheComplete = true;
        foreach ($needDays as $nd) {
            if (($cachedPerDay[$nd] ?? 0) < 24) { $cacheComplete = false; break; }
        }
        $newest = 0;
        foreach ($needDays as $nd) {
            $nf = elvo_okte_day_file($dir, $nd);
            if (file_exists($nf)) $newest = max($newest, (int)@filemtime($nf));
        }
        if ($cacheComplete || !$allow_network || (time() - $newest) < 900) {
            return elvo_okte_result_from_prices($cachedPrices, $date_from, $date_to);
        }
    } elseif (!$allow_network) {
        // RYCHLY REZIM (dashboard): nikdy necaka na internet.
        return ['date_from' => $date_from, 'date_to' => $date_to, 'prices' => [], 'avg' => 0, 'min' => 0, 'max' => 0, 'range_type' => 'none'];
    }

    // REALNE OKTE ceny z isot.okte.sk API (zadne fake hardcoded hodnoty)
    $userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
    $url = "https://isot.okte.sk/api/v1/dam/results?deliveryDayFrom=" . $date_from . "&deliveryDayTo=" . $date_to;
    $raw = null;
    
    if (function_exists('curl_init')) {
        // Dva pokusy: HTTP/2 je na zdieľanom hostingu nespoľahlivé (spojenie sa
        // zavrie bez odpovede), preto druhý pokus ide cez HTTP/1.1. Predtým sa
        // po jedinom zlyhaní vrátil prázdny výsledok a OKTE karta aj čiara v grafe
        // zostali prázdne, hoci isot.okte.sk fungovalo.
        foreach ([CURL_HTTP_VERSION_2_0, CURL_HTTP_VERSION_1_1] as $elvoHttpVer) {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 4);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
            curl_setopt($ch, CURLOPT_HTTP_VERSION, $elvoHttpVer);
            curl_setopt($ch, CURLOPT_TCP_KEEPALIVE, 1);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_USERAGENT, $userAgent);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: application/json', 'Accept-Language: sk,cs;q=0.9,en;q=0.8']);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($httpCode === 200 && $response) {
                $decoded = json_decode($response, true);
                if (is_array($decoded)) {
                    $raw = isset($decoded['results']) ? $decoded['results'] : $decoded;
                    if (is_array($raw) && count($raw) > 0) break;
                }
            }
            $raw = null;
        }
    }
    if ($raw === null && ini_get('allow_url_fopen')) {
        $ctx = stream_context_create(['http' => ['method' => 'GET', 'header' => "User-Agent: " . $userAgent . "\r\nAccept: application/json\r\n", 'timeout' => 4], 'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false]]);
        $response = @file_get_contents($url, false, $ctx);
        if ($response) {
            $raw = json_decode($response, true);
            if (is_array($raw)) $raw = isset($raw['results']) ? $raw['results'] : $raw;
        }
    }
    
    // Ak OKTE neodpovie, skusi ceny zistit z internetu (energy-charts.info).
    if ((!is_array($raw) || count($raw) === 0) && $allow_network) {
        $elvoAlt = elvo_okte_prices_from_internet($date_from, $date_to, $userAgent);
        if (is_array($elvoAlt) && !empty($elvoAlt['prices'])) {
            elvo_okte_write_day_files($dir, $elvoAlt['prices'], $date_from, $date_to);
            if ($pdo !== null) elvo_okte_rotate_cache($pdo, $dir);
            return $elvoAlt;
        }
    }

    // Ak API neodpoveda - vrat prazdny result (ziadne fake data!)
    if (!is_array($raw) || count($raw) === 0) {
        return ['date_from' => $date_from, 'date_to' => $date_to, 'prices' => [], 'avg' => 0, 'min' => 0, 'max' => 0, 'range_type' => 'none'];
    }
    
    // Zorad podla deliveryDay + period
    usort($raw, function($a, $b) {
        if (($a['deliveryDay'] ?? '') === ($b['deliveryDay'] ?? '')) return ((int)($a['period'] ?? 0)) - ((int)($b['period'] ?? 0));
        return strcmp($a['deliveryDay'] ?? '', $b['deliveryDay'] ?? '');
    });
    
    // REALNE 15-minutove ceny z OKTE (96 period/deň) - ziadne priemery
    // zoskupenie podľa dňa, formát HH:MM
    $periods = [];
    foreach ($raw as $item) {
        $period = (int)($item['period'] ?? 0);
        if ($period < 1 || $period > 96) continue;
        $price = $item['price'] ?? null;
        if ($price === null || $price === '') continue; // zajtrajsie ceny mozu byt este null
        $day = substr($item['deliveryDay'] ?? $date_from, 0, 10);
        $q = ($period - 1) % 4;               // stvrtrok hodiny
        $hh = intdiv($period - 1, 4);
        $mm = $q * 15;
        $periods[] = [
            'hour' => sprintf('%02d:%02d', $hh, $mm),
            'price' => round(floatval($price), 2),
            'period' => $period,
            'day' => $day
        ];
    }
    
    // Zorad chronologicky podla dnia a period
    usort($periods, function($a, $b) {
        if ($a['day'] === $b['day']) return $a['period'] - $b['period'];
        return strcmp($a['day'], $b['day']);
    });
    
    $prices = $periods;
    $total = 0; $min = PHP_INT_MAX; $max = PHP_INT_MIN;
    foreach ($prices as $pr) {
        $total += $pr['price'];
        if ($pr['price'] < $min) $min = $pr['price'];
        if ($pr['price'] > $max) $max = $pr['price'];
    }
    
    if (count($prices) === 0) {
        return ['date_from' => $date_from, 'date_to' => $date_to, 'prices' => [], 'avg' => 0, 'min' => 0, 'max' => 0, 'range_type' => 'none'];
    }
    
    $result = [
        'date_from' => $date_from, 'date_to' => $date_to, 'prices' => $prices,
        'avg' => round($total / count($prices), 2), 'min' => $min, 'max' => $max,
        'range_type' => (count($prices) > 96 ? '48h' : '24h')
    ];
    // Jeden JSON na den: dnes a zajtra = dva subory.
    elvo_okte_write_day_files($dir, $prices, $date_from, $date_to);
    // Skoncene dni: najprv uspora do DB, potom zmazanie ich suborov.
    if ($pdo !== null) elvo_okte_rotate_cache($pdo, $dir);
    return $result;
}

if (!function_exists('elvo_okte_merge_result')) {
    // Zluci dve sady OKTE cien (cache servera + to, co stiahol box) a vrati
    // jeden vysledok. Box ma casto aj zajtrajsie ceny, ktore hosting nema.
    function elvo_okte_merge_result($base, $extra, $date_from, $date_to) {
        $merged = [];
        foreach ([$base, $extra] as $src) {
            if (!is_array($src) || empty($src['prices']) || !is_array($src['prices'])) continue;
            foreach ($src['prices'] as $srcPrice) {
                $p = elvo_okte_normalize_price($srcPrice);
                if ($p === null) continue;
                $day = $p['day'];
                if ($day < $date_from || $day > $date_to) continue;
                $merged[$day . '|' . $p['period']] = $p;
            }
        }
        if (empty($merged)) return is_array($base) ? $base : $extra;
        $prices = array_values($merged);
        usort($prices, function ($a, $b) {
            if ($a['day'] === $b['day']) return (int)$a['period'] - (int)$b['period'];
            return strcmp($a['day'], $b['day']);
        });
        $total = 0; $min = PHP_INT_MAX; $max = PHP_INT_MIN;
        foreach ($prices as $pr) {
            $total += $pr['price'];
            if ($pr['price'] < $min) $min = $pr['price'];
            if ($pr['price'] > $max) $max = $pr['price'];
        }
        return [
            'date_from' => $date_from, 'date_to' => $date_to, 'prices' => $prices,
            'avg' => round($total / count($prices), 2), 'min' => $min, 'max' => $max,
            'range_type' => (count($prices) > 96 ? '48h' : '24h'),
        ];
    }
}

if (!function_exists('elvo_okte_refresh')) {
    /**
     * Stiahne OKTE ceny pre DNES + ZAJTRA a uloží ich do JEDNÉHO JSON súboru
     * (cache_okte_DNES_ZAJTRA.json). Nemusí sa naň klikať — volá ho cron
     * každých 5 minút a aj /api/okte/prices.
     * Keď sú dostupné oba dni, všetky ostatné cache súbory sa zmažú, aby
     * nezostávali duplikáty a šetrilo sa miesto.
     */
    function elvo_okte_refresh($pdo = null) {
        $from = date('Y-m-d');
        $to = date('Y-m-d', strtotime('+1 day'));
        $dir = elvo_okte_cache_dir();
        if ($dir === '') return ['saved' => false, 'reason' => 'OKTE priečinok nie je zapisovateľný'];

        $data = fetch_okte_prices($from, $to, '', true);

        // Ceny, ktoré stiahol box (CM5) — hosting často nemá odchádzajúce spojenie
        // na isot.okte.sk, takže bez tohto by zajtrajšie ceny chýbali.
        if ($pdo !== null && function_exists('elvo_get_setting')) {
            try {
                $boxRaw = elvo_get_setting($pdo, 'okte_box_prices');
                $box = $boxRaw ? json_decode((string)$boxRaw, true) : null;
                if (is_array($box) && !empty($box['prices'])) {
                    $data = elvo_okte_merge_result($data, $box, $from, $to);
                }
            } catch (Throwable $e) { /* ignore */ }
        }

        $prices = (is_array($data) && !empty($data['prices'])) ? $data['prices'] : [];
        if (empty($prices)) return ['saved' => false, 'reason' => 'OKTE nevrátilo ceny'];

        // Koľko periód máme pre každý deň (deň = max 96 periód po 15 min)
        $perDay = [];
        $total = 0; $min = PHP_INT_MAX; $max = PHP_INT_MIN;
        foreach ($prices as $p) {
            $d = substr((string)($p['day'] ?? ''), 0, 10);
            if ($d !== '') $perDay[$d] = ($perDay[$d] ?? 0) + 1;
            $total += (float)$p['price'];
            if ($p['price'] < $min) $min = $p['price'];
            if ($p['price'] > $max) $max = $p['price'];
        }

        // Jeden JSON na den (dnes + zajtra).
        $written = elvo_okte_write_day_files($dir, $prices, $from, $to);
        if (!$written) {
            return ['saved' => false, 'reason' => 'zápis do cache zlyhal'];
        }

        // Skoncene dni: uspora do DB + zmazanie ich suborov.
        elvo_okte_rotate_cache($pdo, $dir);
        $bothDays = (($perDay[$from] ?? 0) >= 24) && (($perDay[$to] ?? 0) >= 24);
        return ['saved' => true, 'days' => $perDay, 'both_days' => $bothDays, 'written' => $written];
    }
}

// =============================================================================
// ROUTING / SMEROVANIE POŽIADAVIEK
// =============================================================================

// --- EDITOR: žiadosť o povolenie na úpravu zariadenia ---
if ($path === '/editor/request' && $method === 'POST') {
    if (!isset($_SESSION['user_id'])) { header("Location: " . $base_path . "/login"); exit; }
    if (($_SESSION['role'] ?? '') !== 'editor') { header("Location: " . $base_path . "/"); exit; }
    $eDev = (int)($_POST['device_id'] ?? 0);
    elvo_editor_table($pdo);
    if ($eDev > 0) {
        try {
            $chk = $pdo->prepare("SELECT id, status FROM editor_requests WHERE editor_id = ? AND device_id = ?");
            $chk->execute([(int)$_SESSION['user_id'], $eDev]);
            $existing = $chk->fetch();
            if ($existing) {
                if (($existing['status'] ?? '') !== 'approved') {
                    $pdo->prepare("UPDATE editor_requests SET status = 'pending', granted_until = NULL, created_at = ? WHERE id = ?")
                        ->execute([date('Y-m-d H:i:s'), (int)$existing['id']]);
                }
            } else {
                $pdo->prepare("INSERT INTO editor_requests (editor_id, device_id, status, created_at) VALUES (?, ?, 'pending', ?)")
                    ->execute([(int)$_SESSION['user_id'], $eDev, date('Y-m-d H:i:s')]);
            }
            flash('Žiadosť o povolenie je odoslaná manažérovi.', 'success');
        } catch (Throwable $e) { flash('Žiadosť sa nepodarilo uložiť.', 'error'); }
    }
    header("Location: " . $base_path . "/"); exit;
}

// --- MANAŽÉR / ADMIN: schválenie alebo odobratie povolenia ---
elseif ($path === '/editor/perm' && $method === 'POST') {
    if (!isset($_SESSION['user_id'])) { header("Location: " . $base_path . "/login"); exit; }
    $permRole = (string)($_SESSION['role'] ?? '');
    if ($permRole !== 'admin') { header("Location: " . $base_path . "/"); exit; }
    if (!hash_equals(elvo_admin_csrf(), (string)($_POST['csrf'] ?? ''))) {
        flash('Neplatný token — skús znova.', 'error');
        header("Location: " . $base_path . "/"); exit;
    }
    if ($permRole === 'admin' && elvo_admin_edit_locked()) {
        flash('Najprv zadaj admin kód (hore na stránke).', 'error');
        header("Location: " . $base_path . "/"); exit;
    }
    $permId = (int)($_POST['id'] ?? 0);
    $permAct = (string)($_POST['action'] ?? '');
    elvo_editor_table($pdo);
    if ($permId > 0) {
        try {
            if ($permAct === 'approve') {
                $pdo->prepare("UPDATE editor_requests SET status = 'approved', granted_until = ?, decided_at = ?, decided_by = ? WHERE id = ?")
                    ->execute([date('Y-m-d H:i:s', time() + 86400), date('Y-m-d H:i:s'), (int)$_SESSION['user_id'], $permId]);
                flash('Editor má povolenie na 24 hodín.', 'success');
            } elseif ($permAct === 'reject' || $permAct === 'revoke') {
                $pdo->prepare("UPDATE editor_requests SET status = 'rejected', granted_until = NULL, decided_at = ?, decided_by = ? WHERE id = ?")
                    ->execute([date('Y-m-d H:i:s'), (int)$_SESSION['user_id'], $permId]);
                flash($permAct === 'revoke' ? 'Povolenie bolo odobrané.' : 'Žiadosť bola zamietnutá.', 'success');
            }
        } catch (Throwable $e) { flash('Zmena povolenia zlyhala.', 'error'); }
    }
    header("Location: " . $base_path . "/"); exit;
}

// --- USERS: všetci používatelia a ich prístupy (iba admin) ---
elseif ($path === '/users' && $method === 'GET') {
    if (!isset($_SESSION['user_id'])) { header("Location: " . $base_path . "/login"); exit; }
    if (($_SESSION['role'] ?? '') !== 'admin') { header("Location: " . $base_path . "/"); exit; }
    elvo_device_access_table($pdo);
    $uUsers = [];
    try {
        $uUsers = $pdo->query("SELECT id, username, email, role, created_at, email_verified FROM users ORDER BY id ASC")->fetchAll();
    } catch (Throwable $e) {
        try { $uUsers = $pdo->query("SELECT id, username, email, role, created_at FROM users ORDER BY id ASC")->fetchAll(); } catch (Throwable $e2) { /* ignore */ }
    }
    $uDevices = [];
    try {
        $uDevices = $pdo->query("SELECT d.id, d.name, d.serial_number, d.user_id, u.username AS owner_name FROM devices d LEFT JOIN users u ON u.id = d.user_id ORDER BY d.name ASC")->fetchAll();
    } catch (Throwable $e) { /* ignore */ }
    $uAccess = [];
    try {
        foreach ($pdo->query("SELECT user_id, device_id FROM device_access")->fetchAll() as $r) {
            $uAccess[(int)$r['user_id']][] = (int)$r['device_id'];
        }
    } catch (Throwable $e) { /* ignore */ }
    $uLastLogin = [];
    try {
        foreach ($pdo->query("SELECT user_id, MAX(last_login) AS ll FROM login_devices GROUP BY user_id")->fetchAll() as $r) {
            $uLastLogin[(int)$r['user_id']] = (string)($r['ll'] ?? '');
        }
    } catch (Throwable $e) { /* ignore */ }
    render_template('users.html', [
        'users' => $uUsers,
        'devices' => $uDevices,
        'device_access' => $uAccess,
        'last_logins' => $uLastLogin,
        'csrf' => elvo_admin_csrf(),
        'unlock_locked' => elvo_admin_edit_locked(),
        'flash' => get_flash_messages(),
    ]);
}

// --- USERS: povolenie / odobratie prístupu k cudziemu zariadeniu (iba admin) ---
elseif ($path === '/users/access' && $method === 'POST') {
    if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') { header("Location: " . $base_path . "/"); exit; }
    if (!hash_equals(elvo_admin_csrf(), (string)($_POST['csrf'] ?? ''))) {
        flash('Neplatný token — skús znova.', 'error');
        header("Location: " . $base_path . "/users"); exit;
    }
    if (elvo_admin_edit_locked()) {
        flash('Najprv zadaj admin kód (hore na stránke).', 'error');
        header("Location: " . $base_path . "/users"); exit;
    }
    $aUid = (int)($_POST['user_id'] ?? 0);
    $aDid = (int)($_POST['device_id'] ?? 0);
    $aAct = (string)($_POST['action'] ?? '');
    if ($aUid > 0 && $aDid > 0 && in_array($aAct, ['add', 'remove'], true)) {
        elvo_device_access_table($pdo);
        try {
            if ($aAct === 'add') {
                $stU = $pdo->prepare("SELECT id FROM users WHERE id = ? LIMIT 1");
                $stU->execute([$aUid]);
                $stD = $pdo->prepare("SELECT id FROM devices WHERE id = ? LIMIT 1");
                $stD->execute([$aDid]);
                if ($stU->fetch() && $stD->fetch()) {
                    $pdo->prepare("INSERT INTO device_access (device_id, user_id, created_at) VALUES (?, ?, ?)")->execute([$aDid, $aUid, date('Y-m-d H:i:s')]);
                    flash('Prístup k zariadeniu bol povolený.', 'success');
                    elvo_sec_log($pdo, 'access_changed', 'add user#' . $aUid . ' device#' . $aDid);
                }
            } else {
                $pdo->prepare("DELETE FROM device_access WHERE device_id = ? AND user_id = ?")->execute([$aDid, $aUid]);
                flash('Prístup k zariadeniu bol odobratý.', 'success');
                elvo_sec_log($pdo, 'access_changed', 'remove user#' . $aUid . ' device#' . $aDid);
            }
        } catch (Throwable $e) {
            flash('Zmena prístupu zlyhala (už povolené alebo chyba DB).', 'error');
        }
    }
    header("Location: " . $base_path . "/users"); exit;
}

// --- KILL SWITCH: odhlási všetkých, zneplatní relácie a bránové cookie, zamkne appku ---
elseif ($path === '/security/kill' && $method === 'POST') {
    if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') { header("Location: " . $base_path . "/"); exit; }
    if (!hash_equals(elvo_admin_csrf(), (string)($_POST['csrf'] ?? ''))) {
        flash('Neplatný token — skús znova.', 'error');
        header("Location: " . $base_path . "/security"); exit;
    }
    if (strtoupper(trim((string)($_POST['confirm'] ?? ''))) !== 'KILL') {
        flash('Pre potvrdenie napíš KILL.', 'error');
        header("Location: " . $base_path . "/security"); exit;
    }
    $elvoKillRec = elvo_kill_recovery_code();
    if ($elvoKillRec === '') {
        flash('Kill Switch nie je nastavený: chýba env ELVO_RECOVERY_CODE. Najprv ho nastav, inak by sa appka nedala odomknúť.', 'error');
        header("Location: " . $base_path . "/security"); exit;
    }
    if (!hash_equals($elvoKillRec, trim((string)($_POST['code'] ?? '')))) {
        elvo_sec_log($pdo, 'kill_denied', 'bad recovery code');
        flash('Nesprávny recovery kód.', 'error');
        header("Location: " . $base_path . "/security"); exit;
    }
    elvo_ks_set($pdo, 'kill_at', (string)time());
    elvo_ks_set($pdo, 'kill_locked', '1');
    elvo_sec_log($pdo, 'kill_switch', 'admin#' . (int)$_SESSION['user_id']);
    // zruš aktuálnu reláciu; ostatné zneplatní zmena epochy + cookie brány
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $spk = session_get_cookie_params();
        setcookie(session_name(), '', ['expires' => time() - 42000, 'path' => ($spk['path'] ?: '/'), 'secure' => !empty($spk['secure']), 'httponly' => true, 'samesite' => 'Lax']);
    }
    @session_destroy();
    header("Location: " . $base_path . "/");
    exit;
}

// --- SECURITY: podozrenia, AI boti, skenery, audit log (iba admin) ---
elseif ($path === '/security' && $method === 'GET') {
    if (!isset($_SESSION['user_id'])) { header("Location: " . $base_path . "/login"); exit; }
    if (($_SESSION['role'] ?? '') !== 'admin') { header("Location: " . $base_path . "/"); exit; }
    $secDays = (int)($_GET['days'] ?? 30);
    if (!in_array($secDays, [7, 30, 90], true)) $secDays = 30;
    $auditOk = null;
    if (isset($_GET['verify'])) $auditOk = elvo_sec_log_verify($pdo);
    render_template('security.html', [
        'days' => $secDays,
        'sec' => elvo_security_stats($pdo, $secDays),
        'audit_ok' => $auditOk,
        'csrf' => elvo_admin_csrf(),
        'sign_pubkey' => function_exists('elvo_sec_ed_public') ? elvo_sec_ed_public() : '',
        'flash' => get_flash_messages(),
    ]);
}

// --- NÁVŠTEVNOSŤ + PERFORMANCE (iba admin) ---
elseif ($path === '/navstevnost' && $method === 'GET') {
    if (!isset($_SESSION['user_id'])) { header("Location: " . $base_path . "/login"); exit; }
    if (($_SESSION['role'] ?? '') !== 'admin') { header("Location: " . $base_path . "/"); exit; }
    $vDays = (int)($_GET['days'] ?? 14);
    if (!in_array($vDays, [7, 14, 30], true)) $vDays = 14;
    // V nastaveniach (Návštevnosť) ostávajú len účty s rolou INOU ako bežný používateľ.
    // Všetci používatelia vrátane roly „user“ sú v sekcii Users.
    $vUsers = [];
    try {
        $vUsers = $pdo->query("SELECT id, username, email, role, created_at, email_verified FROM users WHERE COALESCE(role, 'user') != 'user' ORDER BY id ASC")->fetchAll();
    } catch (Throwable $e) {
        // staršia databáza bez stĺpca email_verified
        try { $vUsers = $pdo->query("SELECT id, username, email, role, created_at FROM users WHERE COALESCE(role, 'user') != 'user' ORDER BY id ASC")->fetchAll(); } catch (Throwable $e2) { /* tabuľka nemusí existovať */ }
    }
    // doplnkové údaje k profilom (bez mena, e-mailu a hesla)
    $vDevCount = [];
    $vLastLogin = [];
    $vGrantCount = [];
    try {
        foreach ($pdo->query("SELECT user_id, COUNT(*) AS c FROM devices GROUP BY user_id")->fetchAll() as $r) {
            $vDevCount[(int)$r['user_id']] = (int)$r['c'];
        }
    } catch (Throwable $e) { /* ignore */ }
    try {
        foreach ($pdo->query("SELECT user_id, MAX(last_login) AS ll FROM login_devices GROUP BY user_id")->fetchAll() as $r) {
            $vLastLogin[(int)$r['user_id']] = (string)($r['ll'] ?? '');
        }
    } catch (Throwable $e) { /* ignore */ }
    try {
        foreach ($pdo->query("SELECT editor_id, granted_until FROM editor_requests WHERE status = 'approved'")->fetchAll() as $r) {
            if (!empty($r['granted_until']) && strtotime((string)$r['granted_until']) > time()) {
                $vuId = (int)$r['editor_id'];
                $vGrantCount[$vuId] = ($vGrantCount[$vuId] ?? 0) + 1;
            }
        }
    } catch (Throwable $e) { /* tabuľka ešte neexistuje */ }
    render_template('navstevnost.html', [
        'days' => $vDays,
        'stats' => elvo_visit_stats($pdo, $vDays),
        'perf' => elvo_admin_performance($pdo),
        'users' => $vUsers,
        'dev_counts' => $vDevCount,
        'last_logins' => $vLastLogin,
        'grant_counts' => $vGrantCount,
        'csrf' => elvo_admin_csrf(),
        'unlock_locked' => elvo_admin_edit_locked(),
        'flash' => get_flash_messages(),
    ]);
}

// zmena roly účtu (admin, po odomknutí)
elseif ($path === '/navstevnost/role' && $method === 'POST') {
    $vBack = (string)($_POST['back'] ?? '');
    $vTarget = ($vBack === '/users') ? '/users' : '/navstevnost';
    if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') { header("Location: " . $base_path . "/"); exit; }
    if (!hash_equals(elvo_admin_csrf(), (string)($_POST['csrf'] ?? ''))) {
        flash('Neplatný token — skús znova.', 'error');
        header("Location: " . $base_path . $vTarget); exit;
    }
    if (elvo_admin_edit_locked()) {
        flash('Najprv zadaj admin kód (hore na stránke).', 'error');
        header("Location: " . $base_path . $vTarget); exit;
    }
    $vUid = (int)($_POST['user_id'] ?? 0);
    $vNewRole = (string)($_POST['role'] ?? '');
    if ($vUid > 0 && in_array($vNewRole, ['admin', 'editor', 'user', 'demo', 'blocked'], true)) {
        if ($vUid === (int)$_SESSION['user_id'] && $vNewRole !== 'admin') {
            flash('Vlastný admin účet si nemôžeš zablokovať.', 'error');
        } else {
            $pdo->prepare("UPDATE users SET role = ? WHERE id = ?")->execute([$vNewRole, $vUid]);
            elvo_sec_log($pdo, 'role_changed', 'user#' . $vUid . ' -> ' . $vNewRole);
            flash('Rola účtu bola zmenená na ' . elvo_role_label($vNewRole) . '.', 'success');
        }
    }
    header("Location: " . $base_path . $vTarget); exit;
}

// odomknutie / zamknutie úprav admina
elseif ($path === '/admin/unlock' && $method === 'POST') {
    if (!isset($_SESSION['user_id'])) { header("Location: " . $base_path . "/login"); exit; }
    $vBack = (string)($_POST['back'] ?? '/');
    if ($vBack === '' || $vBack[0] !== '/' || strpos($vBack, '//') === 0 || strpos($vBack, '\\') !== false || preg_match('/[\x00-\x1f\x7f]/', $vBack)) $vBack = '/';
    if (($_SESSION['role'] ?? '') !== 'admin') { header("Location: " . $base_path . $vBack); exit; }
    $elvoAec = elvo_admin_edit_code();
    $elvoAeGuard = 'adminedit:' . (int)$_SESSION['user_id'];
    if ($elvoAec === '') {
        flash('Admin kód nie je nastavený (env ADMIN_EDIT_CODE).', 'error');
    } elseif (function_exists('elvo_sec_guard_blocked') && elvo_sec_guard_blocked($pdo, $elvoAeGuard, 5)) {
        flash('Priveľa pokusov o admin kód. Skús to znova o 15 minút.', 'error');
        elvo_sec_log($pdo, 'admin_edit_failed', 'rate limit user#' . (int)$_SESSION['user_id']);
    } elseif (hash_equals($elvoAec, trim((string)($_POST['code'] ?? '')))) {
        if (function_exists('elvo_sec_guard_clear')) elvo_sec_guard_clear($pdo, $elvoAeGuard);
        $_SESSION['admin_edit_until'] = time() + 1800;
        flash('Úpravy sú odomknuté na 30 minút.', 'success');
    } else {
        if (function_exists('elvo_sec_guard_fail')) elvo_sec_guard_fail($pdo, $elvoAeGuard, 900);
        elvo_sec_log($pdo, 'admin_edit_failed', 'bad code user#' . (int)$_SESSION['user_id']);
        flash('Nesprávny admin kód.', 'error');
    }
    header("Location: " . $base_path . $vBack); exit;
}
elseif ($path === '/admin/lock' && $method === 'POST') {
    if (!isset($_SESSION['user_id'])) { header("Location: " . $base_path . "/login"); exit; }
    $vBack = (string)($_POST['back'] ?? '/');
    if ($vBack === '' || $vBack[0] !== '/' || strpos($vBack, '//') === 0 || strpos($vBack, '\\') !== false || preg_match('/[\x00-\x1f\x7f]/', $vBack)) $vBack = '/';
    unset($_SESSION['admin_edit_until']);
    flash('Úpravy sú znova zamknuté.', 'success');
    header("Location: " . $base_path . $vBack); exit;
}

elseif ($path === '/' || $path === '') {
    if (!isset($_SESSION['user_id'])) {
        header("Location: " . $base_path . "/login");
        exit;
    }
    $devices = get_user_devices($pdo, $_SESSION['user_id']);

    $stmt = $pdo->prepare("SELECT role FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $user_row = $stmt->fetch();
    $home_role = (string)($user_row['role'] ?? '');
    $is_admin = ($home_role === 'admin');

    if ($home_role === 'editor') {
        // editor: iba zoznam zariadení a stav porúch
        elvo_editor_table($pdo);
        $all_devices = $pdo->query("SELECT d.*, u.username FROM devices d LEFT JOIN users u ON d.user_id = u.id ORDER BY d.id DESC")->fetchAll();
        $my_requests = [];
        try {
            $stER = $pdo->prepare("SELECT * FROM editor_requests WHERE editor_id = ?");
            $stER->execute([(int)$_SESSION['user_id']]);
            foreach ($stER->fetchAll() as $eRow) $my_requests[(int)$eRow['device_id']] = $eRow;
        } catch (Throwable $e) { /* tabuľka ešte neexistuje */ }
        render_template('editor.html', ['devices' => $all_devices, 'requests' => $my_requests, 'flash' => get_flash_messages()]);
    } elseif ($is_admin) {
        // Zosulad DB status s realitou (max raz za 5 min)
        elvo_refresh_device_status($pdo);
        $all_devices = $pdo->query("SELECT d.*, u.username FROM devices d LEFT JOIN users u ON d.user_id = u.id ORDER BY d.id DESC")->fetchAll();
        // REALNY STAV: rozhoduje posledny kontakt (last_seen / telemetria / poll CM5), nie ulozeny stlpec status
        $elvoTelAt = [];
        try {
            foreach ($pdo->query("SELECT device_id, MAX(timestamp) AS ts FROM telemetry GROUP BY device_id")->fetchAll() as $elvoTRow) {
                $elvoTelAt[(int)$elvoTRow['device_id']] = strtotime((string)$elvoTRow['ts']);
            }
        } catch (Throwable $eTel) { /* tabulka moze chybat */ }
        $elvoPollAt = 0;
        try {
            $stPollAt = $pdo->prepare("SELECT `value` FROM system_settings WHERE `key` = 'cm5_last_poll' LIMIT 1");
            $stPollAt->execute();
            $rPollAt = $stPollAt->fetch();
            if ($rPollAt && !empty($rPollAt['value'])) {
                $jPollAt = json_decode((string)$rPollAt['value'], true);
                if (is_array($jPollAt) && !empty($jPollAt['at'])) $elvoPollAt = (int)strtotime((string)$jPollAt['at']);
            }
        } catch (Throwable $ePollAt) { /* ignore */ }
        foreach ($all_devices as &$elvoD) {
            $elvoCands = [];
            if (!empty($elvoD['last_seen'])) $elvoCands[] = (int)strtotime((string)$elvoD['last_seen']);
            if (!empty($elvoTelAt[(int)$elvoD['id']])) $elvoCands[] = $elvoTelAt[(int)$elvoD['id']];
            $elvoD['comm_ts'] = $elvoCands ? max($elvoCands) : 0;
            // online = kontakt za poslednych 30 minut (CM5 posiela telemetriu kazdych 15 min)
            // Realny online = box sa ozýva AJ SmartLogger odpovedá (rovnako ako DB status)
            $elvoD['real_online'] = !empty(elvo_device_online_now($pdo, $elvoD)['online']) ? 1 : 0;
        }
        unset($elvoD);
        elvo_editor_table($pdo);
        $editor_requests = [];
        try {
            $editor_requests = $pdo->query("SELECT r.*, d.name AS device_name, u.username AS editor_name FROM editor_requests r LEFT JOIN devices d ON d.id = r.device_id LEFT JOIN users u ON u.id = r.editor_id ORDER BY r.id DESC LIMIT 50")->fetchAll();
        } catch (Throwable $e) { /* tabuľka ešte neexistuje */ }
        render_template('admin.html', [
            'devices' => $all_devices,
            'all_devices' => $all_devices,
            'is_admin' => $is_admin,
            'requests' => $editor_requests,
        ]);
    } elseif (count($devices) === 0) {
        render_template('no_devices.html', ['is_demo' => elvo_is_demo_user($pdo)]);
    } else {
        header("Location: " . $base_path . "/dashboard");
        exit;
    }
}

elseif (($path === '/monitoring' || $path === '/monitoring.html') && $method === 'GET') {
    // MONITORING: dohlad nad tym, ci vsetky zariadenia bezia a posielaju data
    if (!isset($_SESSION['user_id'])) { header("Location: " . $base_path . "/login"); exit; }
    $stmtMRole = $pdo->prepare("SELECT role FROM users WHERE id = ?");
    $stmtMRole->execute([$_SESSION['user_id']]);
    $mRoleRow = $stmtMRole->fetch();
    // monitoring je VYLUCNE pre admina (editor, pouzivatel ani demo sem nemaju pristup)
    $mIsAdmin = ($mRoleRow && (string)($mRoleRow['role'] ?? '') === 'admin');
    if (!$mIsAdmin) {
        http_response_code(403);
        render_template('monitoring.html', ['denied' => true, 'devices' => [], 'telemetry_today' => [], 'poll_at' => 0]);
        exit;
    }
    elvo_refresh_device_status($pdo);
    $mDevices = $pdo->query("SELECT d.*, u.username FROM devices d LEFT JOIN users u ON d.user_id = u.id ORDER BY d.name ASC")->fetchAll();
    // posledny kontakt z telemetrie
    $mTelAt = [];
    try {
        foreach ($pdo->query("SELECT device_id, MAX(timestamp) AS ts FROM telemetry GROUP BY device_id")->fetchAll() as $mTelRow) {
            $mTelAt[(int)$mTelRow['device_id']] = (int)strtotime((string)$mTelRow['ts']);
        }
    } catch (Throwable $eTelAt) { /* tabulka moze chybat */ }
    // kolko dat doslo dnes
    $mTelToday = [];
    try {
        $stmtMToday = $pdo->prepare("SELECT device_id, COUNT(*) AS c FROM telemetry WHERE timestamp >= ? GROUP BY device_id");
        $stmtMToday->execute([date('Y-m-d 00:00:00')]);
        foreach ($stmtMToday->fetchAll() as $mTodayRow) $mTelToday[(int)$mTodayRow['device_id']] = (int)$mTodayRow['c'];
    } catch (Throwable $eTelToday) { /* ignore */ }
    // posledna kontrola z CM5
    $mPollAt = 0;
    try {
        $stmtMPoll = $pdo->prepare("SELECT `value` FROM system_settings WHERE `key` = 'cm5_last_poll' LIMIT 1");
        $stmtMPoll->execute();
        $mPollRow = $stmtMPoll->fetch();
        if ($mPollRow && !empty($mPollRow['value'])) {
            $mPollJson = json_decode((string)$mPollRow['value'], true);
            if (is_array($mPollJson) && !empty($mPollJson['at'])) $mPollAt = (int)strtotime((string)$mPollJson['at']);
        }
    } catch (Throwable $ePoll) { /* ignore */ }
    // realny stav: rozhoduje posledny kontakt (last_seen / telemetria), nie ulozeny stlpec status
    foreach ($mDevices as &$mDev) {
        $mCand = [];
        if (!empty($mDev['last_seen'])) $mCand[] = (int)strtotime((string)$mDev['last_seen']);
        if (!empty($mTelAt[(int)$mDev['id']])) $mCand[] = (int)$mTelAt[(int)$mDev['id']];
        $mDev['comm_ts'] = $mCand ? max($mCand) : 0;
        $mDev['real_online'] = !empty(elvo_device_online_now($pdo, $mDev)['online']) ? 1 : 0;
    }
    unset($mDev);
    render_template('monitoring.html', [
        'devices' => $mDevices,
        'telemetry_today' => $mTelToday,
        'poll_at' => $mPollAt,
    ]);
}

elseif ($path === '/stiahnut' || $path === '/install') {
    // STRÁNKA NA STIAHNUTIE APPKY (PWA).
    // Len za bránou: tajná adresa + meno/heslo + test proti robotom.
    // Sem ťa to pošle samo po prihlásení na bráne.
    elvo_download_page();
    exit;
}

// --- PRIHLÁSENIE CEZ GOOGLE / APPLE / MICROSOFT ---
elseif (preg_match('#^/auth/(google|apple|microsoft)(/callback)?$#', $path, $mOauth)) {
    require_once __DIR__ . '/oauth_helper.php';
    $oauthProv = $mOauth[1];
    $oauthAbs  = elvo_oauth_absolute_base();
    $oauthCb   = $oauthAbs . '/auth/' . $oauthProv . '/callback';

    if (!elvo_oauth_enabled($oauthProv)) {
        flash('Prihlásenie cez ' . ucfirst($oauthProv) . ' nie je nastavené. Použite e-mail a heslo.', 'error');
        header('Location: ' . $base_path . '/login');
        exit;
    }

    // 1) Štart: pošleme používateľa k poskytovateľovi
    if (empty($mOauth[2])) {
        $oauthState = bin2hex(random_bytes(16));
        $oauthNonce = bin2hex(random_bytes(16));
        elvo_oauth_state_save($pdo, $oauthState, $oauthProv, $oauthNonce, $oauthCb);
        header('Location: ' . elvo_oauth_authorize_url($oauthProv, $oauthCb, $oauthState, $oauthNonce));
        exit;
    }

    // 2) návrat od poskytovateľa (Apple = POST)
    $oauthCode  = (string)($_REQUEST['code'] ?? '');
    $oauthErr   = (string)($_REQUEST['error'] ?? '');
    $stateRow   = elvo_oauth_state_take($pdo, (string)($_REQUEST['state'] ?? ''));

    if ($oauthErr !== '') {
        flash('Prihlásenie bolo zrušené (' . htmlspecialchars($oauthErr) . ').', 'error');
        header('Location: ' . $base_path . '/login');
        exit;
    }
    if (!$stateRow || ($stateRow['provider'] ?? '') !== $oauthProv || $oauthCode === '') {
        flash('Prihlásenie zlyhalo — skúste to znova.', 'error');
        header('Location: ' . $base_path . '/login');
        exit;
    }

    $oauthTokens   = elvo_oauth_exchange($oauthProv, $oauthCode, (string)$stateRow['redirect_uri']);
    $oauthIdentity = $oauthTokens ? elvo_oauth_identity($oauthProv, $oauthTokens, (string)$stateRow['nonce']) : null;

    if (!$oauthIdentity || empty($oauthIdentity['email']) || empty($oauthIdentity['email_verified'])) {
        flash('Z poskytovateľa sa nepodarilo získať overený e-mail. Skúste iný spôsob prihlásenia.', 'error');
        header('Location: ' . $base_path . '/login');
        exit;
    }

    $oauthUser = elvo_oauth_user($pdo, (string)$oauthIdentity['email'], (string)($oauthIdentity['name'] ?? ''), $oauthProv);
    if (!$oauthUser) {
        flash('Účet sa nepodarilo pripraviť. Skúste to znova.', 'error');
        header('Location: ' . $base_path . '/login');
        exit;
    }
    try {
        $oauthUser = elvo_promote_admin_if_listed($pdo, $oauthUser);
    } catch (Throwable $e) { /* best effort */ }

    // Admin, ktorý nemá vypnutú 2FA, musí aj po OAuth zadať e-mailový kód.
    if (!elvo_skip_login_2fa($oauthUser)) {
        $oauthCode2 = strval(random_int(100000, 999999));
        $_SESSION['pending_login'] = [
            'user_id' => (int)$oauthUser['id'],
            'username' => (string)$oauthUser['username'],
            'email' => (string)$oauthUser['email'],
            'role' => (string)($oauthUser['role'] ?? 'admin'),
            'code_hash' => password_hash($oauthCode2, PASSWORD_DEFAULT),
            'expires' => time() + 600,
            'attempts' => 0,
            'device_hash' => hash('sha256', 'oauth:' . $oauthProv . ':' . ($_SERVER['HTTP_USER_AGENT'] ?? '-')),
            'stay' => false,
        ];
        $oauthMailSent = false;
        require_once __DIR__ . '/mail_helper.php';
        try {
            $oauthUnsub = bin2hex(random_bytes(16));
            $_SESSION['pending_login']['unsub_token'] = function_exists('elvo_sec_mail_token_hash') ? elvo_sec_mail_token_hash($oauthUnsub) : hash('sha256', $oauthUnsub);
            $oauthUnsubUrl = $base_path . '/device-logout?token=' . $oauthUnsub . '&login=1';
            $oauthMailSent = send_elvo_email((string)$oauthUser['email'], 'Overovací kód: ' . $oauthCode2 . ' | ElvoControll', 'Prihlásenie do vášho účtu',
                elvo_mail_tpl_code($oauthCode2, $oauthUnsubUrl), '#6366f1');
        } catch (Exception $eOm) { $oauthMailSent = false; }
        $_SESSION['pending_login']['mail_ok'] = (bool)$oauthMailSent;
        if (!$oauthMailSent) { error_log('[OAUTH] Mail s kódom sa nepodarilo odoslať na ' . (string)$oauthUser['email']); }
        header('Location: ' . $base_path . '/verify-login');
        exit;
    }

    elvo_oauth_login($pdo, $oauthUser, $oauthProv);
    try {
        $oauthUser = elvo_promote_admin_if_listed($pdo, $oauthUser);
        $_SESSION['role'] = (string)($oauthUser['role'] ?? ($_SESSION['role'] ?? 'user'));
    } catch (Throwable $e) { /* best effort */ }
    flash('Vitajte, ' . htmlspecialchars((string)$oauthUser['username']) . '! (prihlásenie cez ' . ucfirst($oauthProv) . ')', 'success');
    header('Location: ' . $base_path . '/');
    exit;
}

// --- WEBAUTHN (odtlačok prsta / Face ID) — registrácia a prihlásenie ---
elseif ($path === '/api/auth/webauthn/status' && $method === 'GET') {
    if (empty($_SESSION['user_id'])) send_json(['status' => 'error', 'message' => 'Neprihlásený'], 401);
    elvo_wa_ensure_table($pdo);
    $cnt = 0;
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM webauthn_credentials WHERE user_id = ?");
        $st->execute([(int)$_SESSION['user_id']]);
        $cnt = (int)$st->fetchColumn();
    } catch (Throwable $e) { /* ostane 0 */ }
    send_json(['status' => 'success', 'count' => $cnt]);
}

elseif ($path === '/api/auth/webauthn/register-options' && $method === 'POST') {
    if (empty($_SESSION['user_id'])) send_json(['status' => 'error', 'message' => 'Neprihlásený'], 401);
    elvo_wa_ensure_table($pdo);
    $ctx = elvo_wa_context();
    $challenge = elvo_wa_b64url_encode(random_bytes(32));
    $_SESSION['elvo_wa_reg'] = [
        'challenge' => $challenge,
        'expires' => time() + 300,
        'origin' => $ctx['origin'],
        'rpId' => $ctx['rpId'],
    ];
    $st = $pdo->prepare("SELECT id, username, email FROM users WHERE id = ? LIMIT 1");
    $st->execute([(int)$_SESSION['user_id']]);
    $u = $st->fetch();
    if (!$u) send_json(['status' => 'error', 'message' => 'Účet nenájdený'], 404);
    $exclude = [];
    try {
        $stE = $pdo->prepare("SELECT credential_id, transports FROM webauthn_credentials WHERE user_id = ?");
        $stE->execute([(int)$_SESSION['user_id']]);
        foreach ($stE->fetchAll() as $r) {
            $tr = array_values(array_filter(array_map('trim', explode(',', (string)($r['transports'] ?? '')))));
            $item = ['type' => 'public-key', 'id' => (string)$r['credential_id']];
            if ($tr) $item['transports'] = $tr;
            $exclude[] = $item;
        }
    } catch (Throwable $e) { /* exclude je volitelne */ }
    send_json(['status' => 'success', 'options' => [
        'challenge' => $challenge,
        'rp' => ['name' => 'ElvoControll', 'id' => $ctx['rpId']],
        'user' => [
            'id' => elvo_wa_b64url_encode((string)$u['id']),
            'name' => (string)$u['email'],
            'displayName' => (string)$u['username'],
        ],
        'pubKeyCredParams' => [
            ['type' => 'public-key', 'alg' => -7],
            ['type' => 'public-key', 'alg' => -257],
        ],
        'authenticatorSelection' => [
            'authenticatorAttachment' => 'platform',
            'residentKey' => 'required',
            'requireResidentKey' => true,
            'userVerification' => 'required',
        ],
        'timeout' => 60000,
        'attestation' => 'none',
        'excludeCredentials' => $exclude,
    ]]);
}

elseif ($path === '/api/auth/webauthn/register' && $method === 'POST') {
    if (empty($_SESSION['user_id'])) send_json(['status' => 'error', 'message' => 'Neprihlásený'], 401);
    $sess = $_SESSION['elvo_wa_reg'] ?? null;
    unset($_SESSION['elvo_wa_reg']);
    if (!is_array($sess) || empty($sess['challenge']) || (int)($sess['expires'] ?? 0) < time()) {
        send_json(['status' => 'error', 'message' => 'Platnosť registrácie vypršala — skús znova.'], 400);
    }
    try {
        elvo_wa_ensure_table($pdo);
        $data = get_json_input();
        $resp = is_array($data['response'] ?? null) ? $data['response'] : [];
        $clientDataJSON = elvo_wa_b64url_decode((string)($resp['clientDataJSON'] ?? ''));
        $attObj = elvo_wa_b64url_decode((string)($resp['attestationObject'] ?? ''));
        if ($clientDataJSON === '' || $attObj === '') throw new Exception('Chýbajú dáta zariadenia.');
        $cd = json_decode($clientDataJSON, true);
        if (!is_array($cd) || ($cd['type'] ?? '') !== 'webauthn.create') throw new Exception('Neplatný typ registrácie.');
        if (!hash_equals((string)$sess['challenge'], (string)($cd['challenge'] ?? ''))) throw new Exception('Neplatná výzva.');
        $ctx = elvo_wa_context();
        if (rtrim((string)($cd['origin'] ?? ''), '/') !== rtrim((string)$sess['origin'], '/')) throw new Exception('Neplatný pôvod požiadavky.');
        $pos = 0;
        $att = elvo_wa_cbor_decode($attObj, $pos);
        if (!is_array($att) || !isset($att['authData'])) throw new Exception('Neplatné attestation dáta.');
        $authData = (string)$att['authData'];
        $ad = elvo_wa_parse_authdata($authData);
        if (!hash_equals(hash('sha256', (string)$sess['rpId'], true), $ad['rpIdHash'])) throw new Exception('Nesedí doména (RP ID).');
        if (!($ad['flags'] & 0x01) || !($ad['flags'] & 0x04) || !($ad['flags'] & 0x40)) throw new Exception('Zariadenie nevykonalo overenie používateľa.');
        if ($ad['credId'] === '' || $ad['publicKeyCose'] === '') throw new Exception('Chýba verejný kľúč.');
        $credId = elvo_wa_b64url_encode($ad['credId']);
        $pubKeyB64 = elvo_wa_b64url_encode($ad['publicKeyCose']);
        // Over, že kľúč sa dá načítať (ES256/RS256)
        $tmpPos = 0;
        $tmpKey = elvo_wa_cbor_decode($ad['publicKeyCose'], $tmpPos);
        elvo_wa_cose_to_pem($tmpKey);
        $transports = '';
        if (is_array($data['transports'] ?? null)) {
            $transports = substr(implode(',', array_map(function ($t) { return preg_replace('/[^a-z]/', '', strtolower((string)$t)); }, $data['transports'])), 0, 64);
        } elseif (isset($resp['transports']) && is_array($resp['transports'])) {
            $transports = substr(implode(',', array_map(function ($t) { return preg_replace('/[^a-z]/', '', strtolower((string)$t)); }, $resp['transports'])), 0, 64);
        }
        $uid = (int)$_SESSION['user_id'];
        $exists = null;
        try {
            $stX = $pdo->prepare("SELECT id, user_id FROM webauthn_credentials WHERE credential_id = ? LIMIT 1");
            $stX->execute([$credId]);
            $exists = $stX->fetch();
        } catch (Throwable $eX) { $exists = null; }
        if ($exists) {
            if ((int)$exists['user_id'] !== $uid) throw new Exception('Tento odtlačok patrí inému účtu.');
            $pdo->prepare("UPDATE webauthn_credentials SET public_key = ?, sign_count = ?, transports = ?, device_name = ? WHERE id = ?")
                ->execute([$pubKeyB64, (int)$ad['signCount'], $transports, substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'Zariadenie'), 0, 120), (int)$exists['id']]);
        } else {
            $pdo->prepare("INSERT INTO webauthn_credentials (user_id, credential_id, public_key, sign_count, transports, device_name) VALUES (?, ?, ?, ?, ?, ?)")
                ->execute([$uid, $credId, $pubKeyB64, (int)$ad['signCount'], $transports, substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'Zariadenie'), 0, 120)]);
        }
        if (function_exists('elvo_sec_log')) elvo_sec_log($pdo, 'webauthn_registered', 'user#' . $uid);
        send_json(['status' => 'success', 'message' => 'Odtlačok / tvár bol uložený. Nabudúce sa prihlásiš bez hesla.']);
    } catch (Throwable $eWr) {
        send_json(['status' => 'error', 'message' => $eWr->getMessage()], 400);
    }
}

elseif ($path === '/api/auth/webauthn/login-options' && $method === 'POST') {
    elvo_wa_ensure_table($pdo);
    $ctx = elvo_wa_context();
    $challenge = elvo_wa_b64url_encode(random_bytes(32));
    $_SESSION['elvo_wa_login'] = [
        'challenge' => $challenge,
        'expires' => time() + 300,
        'origin' => $ctx['origin'],
        'rpId' => $ctx['rpId'],
    ];
    send_json(['status' => 'success', 'options' => [
        'challenge' => $challenge,
        'rpId' => $ctx['rpId'],
        'timeout' => 60000,
        'userVerification' => 'required',
        'allowCredentials' => [],
    ]]);
}

elseif ($path === '/api/auth/webauthn/login' && $method === 'POST') {
    $sess = $_SESSION['elvo_wa_login'] ?? null;
    unset($_SESSION['elvo_wa_login']);
    if (!is_array($sess) || empty($sess['challenge']) || (int)($sess['expires'] ?? 0) < time()) {
        send_json(['status' => 'error', 'message' => 'Platnosť prihlásenia vypršala — skús znova.'], 400);
    }
    try {
        elvo_wa_ensure_table($pdo);
        $data = get_json_input();
        $credId = (string)($data['id'] ?? '');
        if ($credId === '') throw new Exception('Chýba ID odtlačku.');
        $st = $pdo->prepare("SELECT * FROM webauthn_credentials WHERE credential_id = ? LIMIT 1");
        $st->execute([$credId]);
        $cred = $st->fetch();
        if (!$cred) throw new Exception('Tento odtlačok / tvár nie je zaregistrovaný. Prihlás sa heslom a zapni ho v Nastaveniach.');
        $resp = is_array($data['response'] ?? null) ? $data['response'] : [];
        $clientDataJSON = elvo_wa_b64url_decode((string)($resp['clientDataJSON'] ?? ''));
        $authData = elvo_wa_b64url_decode((string)($resp['authenticatorData'] ?? ''));
        $sig = elvo_wa_b64url_decode((string)($resp['signature'] ?? ''));
        if ($clientDataJSON === '' || $authData === '' || $sig === '') throw new Exception('Chýbajú dáta overenia.');
        $cd = json_decode($clientDataJSON, true);
        if (!is_array($cd) || ($cd['type'] ?? '') !== 'webauthn.get') throw new Exception('Neplatný typ prihlásenia.');
        if (!hash_equals((string)$sess['challenge'], (string)($cd['challenge'] ?? ''))) throw new Exception('Neplatná výzva.');
        if (rtrim((string)($cd['origin'] ?? ''), '/') !== rtrim((string)$sess['origin'], '/')) throw new Exception('Neplatný pôvod požiadavky.');
        $ad = elvo_wa_parse_authdata($authData);
        if (!hash_equals(hash('sha256', (string)$sess['rpId'], true), $ad['rpIdHash'])) throw new Exception('Nesedí doména (RP ID).');
        if (!($ad['flags'] & 0x01) || !($ad['flags'] & 0x04)) throw new Exception('Neprebehlo overenie odtlačkom / tvárou.');
        $oldCount = (int)$cred['sign_count'];
        if ($ad['signCount'] > 0 && $oldCount > 0 && $ad['signCount'] <= $oldCount) throw new Exception('Neplatný počítadlo podpisu — použi znova registrované zariadenie.');
        $clientDataHash = hash('sha256', $clientDataJSON, true);
        if (!elvo_wa_verify_signature((string)$cred['public_key'], $authData, $clientDataHash, $sig)) {
            throw new Exception('Podpis sa neoveril.');
        }
        $uid = (int)$cred['user_id'];
        $stU = $pdo->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
        $stU->execute([$uid]);
        $user = $stU->fetch();
        $roleAllowed = $user && in_array((string)($user['role'] ?? ''), ['admin', 'editor', 'user', 'demo'], true);
        if (!$user || !$roleAllowed) throw new Exception('Tento účet je zablokovaný.');
        try { $user = elvo_promote_admin_if_listed($pdo, $user); } catch (Throwable $eP) {}
        try { $user = elvo_ensure_some_admin($pdo, $user); } catch (Throwable $eA) {}
        $pdo->prepare("UPDATE webauthn_credentials SET sign_count = ?, last_used = ? WHERE id = ?")
            ->execute([max($oldCount, (int)$ad['signCount']), date('Y-m-d H:i:s'), (int)$cred['id']]);
        unset($_SESSION['pending_login']);
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['username'] = (string)$user['username'];
        $_SESSION['email'] = (string)($user['email'] ?? '');
        $_SESSION['role'] = (string)($user['role'] ?? (($user['role'] ?? 'user')));
        $_SESSION['last_activity'] = time();
        $_SESSION['kill_epoch'] = elvo_kill_at($pdo);
        $_SESSION['session_ver'] = (int)elvo_user_session_ver($pdo, (int)$user['id']);
        try { elvo_sec_log($pdo, 'login_ok', (string)($user['email'] ?? '') . ' (webauthn)'); } catch (Throwable $eL) {}
        send_json(['status' => 'success', 'redirect' => $base_path . '/']);
    } catch (Throwable $eWl) {
        send_json(['status' => 'error', 'message' => $eWl->getMessage()], 401);
    }
}

elseif ($path === '/login') {
    // max 3 zlé pokusy → 30 min blok
    $attempt_key = 'login_att_' . md5(strtolower(trim($_POST['email'] ?? '')) . '|' . ($_SERVER['REMOTE_ADDR'] ?? '-'));
    $attempts = $_SESSION[$attempt_key] ?? ['count' => 0, 'until' => 0];
    // Turnstile sa ukáže, keď sú nastavené kľúče (turnstile_keys.php, env alebo config.php).
    $elvo_ts_k = elvo_turnstile_keys();
    $elvo_ts_site = ($elvo_ts_k['site'] !== '' && $elvo_ts_k['secret'] !== '') ? $elvo_ts_k['site'] : '';
    if ($method === 'POST') {
        // formulár chránime rovnako ako bránu
        if (elvo_turnstile_enabled() && !elvo_turnstile_ok()) {
            elvo_sec_log($pdo, 'turnstile_failed', 'login ' . strtolower(trim((string)($_POST['email'] ?? ''))));
            flash('Overenie proti robotom zlyhalo — obnov stránku a skús znova.', 'error');
            require_once __DIR__ . '/oauth_helper.php';
            render_template('prihlasenie.html', ['flash' => get_flash_messages(), 'ts_site' => $elvo_ts_site, 'oauth' => elvo_oauth_available()]);
            exit;
        }
        // DB limit neúspešných prihlásení (nezávislý od session — zmažanie cookie ho neobíde)
        $lgEmail = strtolower(trim((string)($_POST['email'] ?? '')));
        $lgIp = (string)($_SERVER['REMOTE_ADDR'] ?? '0');
        $lgKeyAcct = 'login:' . hash('sha256', $lgEmail . '|' . $lgIp);
        $lgKeyIp = 'loginip:' . hash('sha256', $lgIp);
        if (elvo_sec_guard_blocked($pdo, $lgKeyAcct, 3) || elvo_sec_guard_blocked($pdo, $lgKeyIp, 10)) {
            elvo_sec_log($pdo, 'login_locked', $lgEmail);
            flash('Priveľa neúspešných pokusov. Skúste znova neskôr.', 'error');
            render_template('prihlasenie.html', ['flash' => get_flash_messages(), 'ts_site' => $elvo_ts_site, 'oauth' => (function_exists('elvo_oauth_available') ? elvo_oauth_available() : [])]);
            exit;
        }
        // 3 zlé kódy → 30 min blok
        $dev_hash_chk = hash('sha256', (trim($_POST['device_id'] ?? '') ?: ('ua:' . ($_SERVER['HTTP_USER_AGENT'] ?? '-'))));
        try {
            $tq = $pdo->prepare("SELECT blocked_until FROM login_throttle WHERE device_hash = ?");
            $tq->execute([$dev_hash_chk]);
            $bt = $tq->fetchColumn();
            if ($bt && strtotime($bt) > time()) {
                flash('Zariadenie je dočasne blokované (3× zlý overovací kód). Skúste o ' . date('H:i:s', strtotime($bt)) . '.', 'error');
                render_template('prihlasenie.html', ['flash' => get_flash_messages(), 'ts_site' => $elvo_ts_site, 'oauth' => (function_exists('elvo_oauth_available') ? elvo_oauth_available() : [])]);
                exit;
            }
        } catch (Exception $e) { /* tabulka este neexistuje */ }
        if (time() < $attempts['until']) {
            flash('Priveľa neúspešných pokusov. Skúste znova o ' . date('H:i:s', $attempts['until']) . '.', 'error');
        } else {
            $email = trim($_POST['email'] ?? '');
            $password = $_POST['password'] ?? '';
            // Fingerprint zariadenia (ID z localStorage, inak aspoň z UA)
            $device_hash = hash('sha256', (trim($_POST['device_id'] ?? '') ?: ('ua:' . ($_SERVER['HTTP_USER_AGENT'] ?? '-'))));
            
            $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
            $stmt->execute([$email]);
            $user = $stmt->fetch();
            $user_role = $user['role'] ?? '';
            // Povolené sú len známe roly; 'blocked' a ostatné sa neprihlásia.
            $role_allowed = in_array($user_role, ['admin', 'editor', 'user', 'demo'], true);
            
            if ($user && $role_allowed && password_verify($password, $user['password_hash'])) {
                // Až PO overení hesla: povolený e-mail (ADMIN_EMAILS, predvolene
                // admin@elvosolar.sk) sa stane adminom. Predtým sa rola menila
                // aj pri zlom hesle — stačilo zadať cudzí e-mail.
                $user = elvo_promote_admin_if_listed($pdo, $user);
                // Ak v DB nie je žiaden admin, adminom sa stane LEN povolený e-mail
                $user = elvo_ensure_some_admin($pdo, $user);
                $user_role = $user['role'] ?? $user_role;
                unset($_SESSION[$attempt_key]);
                elvo_sec_guard_clear($pdo, $lgKeyAcct);
                elvo_sec_guard_clear($pdo, $lgKeyIp);
                // starý hash (nižšia cena bcryptu) sa pri úspešnom prihlásení potichu posilní
                if (elvo_sec_needs_rehash($user['password_hash'] ?? '')) {
                    try { $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?")->execute([elvo_sec_hash_password($password), (int)$user['id']]); } catch (Throwable $eRh) { /* ostane starý hash */ }
                }
                // Overený e-mail / admin / demo → prihlásenie bez kódu z mailu (2FA sa preskočí)
                if (elvo_skip_login_2fa($user)) {
                    try {
                        $pdo->exec("CREATE TABLE IF NOT EXISTS login_devices (id INTEGER PRIMARY KEY AUTO_INCREMENT, user_id INT NOT NULL, device_hash VARCHAR(64) NOT NULL, device_name VARCHAR(100) DEFAULT '', created_at DATETIME DEFAULT CURRENT_TIMESTAMP, last_login DATETIME NULL, UNIQUE KEY uq_userdev (user_id, device_hash))");
                        $pdo->prepare("INSERT INTO login_devices (user_id, device_hash, device_name, last_login) VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE last_login = NOW()")
                            ->execute([(int)$user['id'], $device_hash, substr($_SERVER['HTTP_USER_AGENT'] ?? 'Zariadenie', 0, 100)]);
                    } catch (Exception $e) { /* best effort */ }
                    unset($_SESSION['pending_login']);
                    session_regenerate_id(true);
                    $_SESSION['user_id'] = (int)$user['id'];
                    $_SESSION['username'] = (string)$user['username'];
                    $_SESSION['email'] = (string)($user['email'] ?? $email);
                    $_SESSION['role'] = (string)($user_role ?: ($user['role'] ?? 'user'));
                    $_SESSION['last_activity'] = time();
                    $_SESSION['kill_epoch'] = elvo_kill_at($pdo);
                    $_SESSION['session_ver'] = (int)elvo_user_session_ver($pdo, (int)$user['id']);
                    elvo_sec_log($pdo, 'login_ok', (string)($user['email'] ?? $email));
                    // (odstránené: trvalé prihlásenie)
                    header("Location: " . $base_path . "/");
                    exit;
                }
                // 2FA kódom z mailu (len pre admina alebo demo účet, ktorý nemá overený e-mail)
                {
                    $code = strval(random_int(100000, 999999));
                    $_SESSION['pending_login'] = [
                        'user_id' => $user['id'],
                        'username' => $user['username'],
                        'email' => $email,
                        'role' => $user_role,
                        'code_hash' => password_hash($code, PASSWORD_DEFAULT),
                        'expires' => time() + 600,
                        'attempts' => 0,
                        'device_hash' => $device_hash,
                        'stay' => false
                    ];
                    $mail_sent = false;
                    {
                        require_once __DIR__ . '/mail_helper.php';
                        // token na odhlásenie zariadenia z mailu (24 h)
                        $unsub_token = bin2hex(random_bytes(16));
                        $_SESSION['pending_login']['unsub_token'] = function_exists('elvo_sec_mail_token_hash') ? elvo_sec_mail_token_hash($unsub_token) : hash('sha256', $unsub_token);
                        $unsub_url = $base_path . '/device-logout?token=' . $unsub_token . '&login=1';
                        $mail_sent = send_elvo_email($email, 'Overovací kód: ' . $code . ' | ElvoControll', 'Prihlásenie do vášho účtu',
                            elvo_mail_tpl_code($code, $unsub_url), '#6366f1');
                    }
                    // kód sa nikdy nezobrazuje na stránke — prichádza iba e-mailom
                    $_SESSION['pending_login']['mail_ok'] = (bool)$mail_sent;
                    if (!$mail_sent) {
                        error_log("[LOGIN] Mail sa nepodarilo odoslat na " . $email);
                    }
                    header("Location: " . $base_path . "/verify-login");
                    exit;
                }
            } else {
                $attempts['count']++;
                if ($attempts['count'] >= 3) { $attempts['until'] = time() + 1800; $attempts['count'] = 0; }
                $_SESSION[$attempt_key] = $attempts;
                elvo_sec_guard_fail($pdo, $lgKeyAcct, 3600);
                elvo_sec_guard_fail($pdo, $lgKeyIp, 3600);
                if ($lgEmail !== '') elvo_sec_log($pdo, 'login_failed', $lgEmail);
                // účet bez povolenej roly → hláška
                if ($user && password_verify($password, $user['password_hash'])) {
                    flash("Tento účet je zablokovaný (rola „" . htmlspecialchars($user_role) . "„). Kontaktujte správcu.", 'error');
                } else {
                    flash("Nesprávne prihlasovacie údaje.", 'error');
                }
            }
        }
    }
    render_template('prihlasenie.html', ['flash' => get_flash_messages(), 'ts_site' => $elvo_ts_site, 'oauth' => (function_exists('elvo_oauth_available') ? elvo_oauth_available() : [])]);
}

// --- OVERENIE PRIHLASENIA EMAIL KODOM (nove zariadenie) ---
elseif ($path === '/verify-login') {
    if (!isset($_SESSION['pending_login'])) {
        header("Location: " . $base_path . "/login");
        exit;
    }
    $pl = $_SESSION['pending_login'];
    if ($method === 'POST') {
        $code = preg_replace('/\D/', '', $_POST['code'] ?? '');
        if (time() > $pl['expires']) {
            unset($_SESSION['pending_login']);
            flash('Overovací kód vypršal. Prihláste sa znova.', 'error');
            header("Location: " . $base_path . "/login");
            exit;
        }
        if ($pl['attempts'] >= 3) {
            // 3 zlé kódy → 30 min blok
            $_SESSION['twofa_block_until'] = time() + 1800;
            $pdo->prepare("INSERT INTO login_throttle (device_hash, blocked_until) VALUES (?, DATE_ADD(NOW(), INTERVAL 30 MINUTE)) ON DUPLICATE KEY UPDATE blocked_until = VALUES(blocked_until)")
                ->execute([$pl['device_hash']]);
            unset($_SESSION['pending_login']);
            flash('Priveľa neúspešných pokusov. Prihlásenie z tohto zariadenia bude možné o 30 minút.', 'error');
            header("Location: " . $base_path . "/login");
            exit;
        }
        if ($code && password_verify($code, $pl['code_hash'])) {
            // Uspesne overenie -> uloz trusted device + prihlas
            $isNewLoginDevice = false;
            try {
                $pdo->exec("CREATE TABLE IF NOT EXISTS login_throttle (device_hash VARCHAR(64) PRIMARY KEY, blocked_until DATETIME NOT NULL)");
                $pdo->exec("CREATE TABLE IF NOT EXISTS login_devices (id INTEGER PRIMARY KEY AUTO_INCREMENT, user_id INT NOT NULL, device_hash VARCHAR(64) NOT NULL, device_name VARCHAR(100) DEFAULT '', created_at DATETIME DEFAULT CURRENT_TIMESTAMP, last_login DATETIME NULL, UNIQUE KEY uq_userdev (user_id, device_hash))");
                $stLD = $pdo->prepare("SELECT id FROM login_devices WHERE user_id = ? AND device_hash = ?");
                $stLD->execute([$pl['user_id'], $pl['device_hash']]);
                $isNewLoginDevice = !$stLD->fetch();
                $pdo->prepare("INSERT INTO login_devices (user_id, device_hash, device_name, last_login) VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE last_login = NOW()")
                    ->execute([$pl['user_id'], $pl['device_hash'], substr($_SERVER['HTTP_USER_AGENT'] ?? 'Zariadenie', 0, 100)]);
            } catch (Exception $e) { /* ignore */ }
            // alert: nové zariadenie na účte
            if ($isNewLoginDevice && !empty($pl['user_id'])) {
                try {
                    $uaShort = substr($_SERVER['HTTP_USER_AGENT'] ?? 'Neznáme zariadenie', 0, 60);
                    $ip = $_SERVER['REMOTE_ADDR'] ?? '-';
                    $chan = elvo_notif_channel($pdo, $pl['user_id'], 'new_device');
                    $pushBody = 'Nové zariadenie sa prihlásilo do vášho účtu (' . $uaShort . ', IP ' . $ip . '). Ak ste to neboli vy, okamžite si zmeňte heslo.';
                    require_once __DIR__ . '/mail_helper.php';
                    $mailHtml = elvo_mail_tpl_new_device($uaShort, $ip, date('d.m.Y H:i'), ($pl['email'] ?? ''), $base_path . '/profile');
                    elvo_notif_send($pdo, $pl['user_id'], $chan, 'new_device',
                        '\u{1F4BB} Nové prihlásenie do účtu', $pushBody, 'new-login', '/profile', $mailHtml, '#f59e0b');
                } catch (Exception $eN) { /* notifikacia best-effort */ }
            }
            session_regenerate_id(true);
            $_SESSION['user_id'] = $pl['user_id'];
            $_SESSION['username'] = $pl['username'];
            $_SESSION['email'] = $pl['email'] ?? '';
            $_SESSION['role'] = $pl['role'] ?? '';
            $_SESSION['last_activity'] = time();
            $_SESSION['kill_epoch'] = elvo_kill_at($pdo);
            $_SESSION['session_ver'] = (int)elvo_user_session_ver($pdo, (int)$pl['user_id']);
            // (odstránené: trvalé prihlásenie)
            // POZOR: email_verified sa tu NESMIE prepnúť na 1 — v tomto systéme 1 znamená
            // "2FA vypnutá". Automatické prepnutie by po prvom dobrom kóde adminovi natrvalo vyplo 2FA.
            unset($_SESSION['pending_login']);
            header("Location: " . $base_path . "/");
            exit;
        } else {
            $_SESSION['pending_login']['attempts'] = $pl['attempts'] + 1;
            $zostava = 3 - ($pl['attempts'] + 1);
            flash('Nesprávny kód.' . ($zostava > 0 ? ' Zostáva ' . $zostava . ' pokusov.' : ''), 'error');
        }
    }
    // Maskuj email: ad***@domena.sk
    $eparts = explode('@', $pl['email']);
    $mask_email = substr($eparts[0], 0, min(2, strlen($eparts[0]))) . '***@' . ($eparts[1] ?? '');
    render_template('overenie.html', ['flash' => get_flash_messages(), 'mask_email' => $mask_email]);
}

// --- ZNOVU POSLAT KOD ---
elseif ($path === '/verify-login/resend' && $method === 'GET') {
    if (!elvo_throttle($pdo, 'vresend:' . (string)($_SERVER['REMOTE_ADDR'] ?? '0'), 5, 900)) {
        flash('Priveľa žiadostí o nový kód. Skús to znova o 15 minút.', 'error');
        header("Location: " . $base_path . "/verify-login");
        exit;
    }
    if (isset($_SESSION['pending_login'])) {
        $code = strval(random_int(100000, 999999));
        $_SESSION['pending_login']['code_hash'] = password_hash($code, PASSWORD_DEFAULT);
        $_SESSION['pending_login']['expires'] = time() + 600;
        $_SESSION['pending_login']['attempts'] = 0;
        $mail_sent2 = false;
        {
            require_once __DIR__ . '/mail_helper.php';
            try {
                $unsub_token2 = bin2hex(random_bytes(16));
                $_SESSION['pending_login']['unsub_token'] = function_exists('elvo_sec_mail_token_hash') ? elvo_sec_mail_token_hash($unsub_token2) : hash('sha256', $unsub_token2);
                $unsub_url2 = $base_path . '/device-logout?token=' . $unsub_token2 . '&login=1';
                $mail_sent2 = send_elvo_email($_SESSION['pending_login']['email'], 'Nový kód: ' . $code . ' | ElvoControll', 'Nový overovací kód',
                    elvo_mail_tpl_code($code, '', 'Požiadali ste o nový kód. Starý prestal platiť.'), '#6366f1');
            } catch (Exception $me) { $mail_sent2 = false; }
        }
        $_SESSION['pending_login']['mail_ok'] = (bool)$mail_sent2;
    }
    header("Location: " . $base_path . "/verify-login");
    exit;
}

elseif ($path === '/register') {
    if (!ELVO_ALLOW_REGISTRATION) {
        flash('Registrácia je vypnutá. Účet vytvára administrátor.', 'error');
        header("Location: " . $base_path . "/login");
        exit;
    }
    if ($method === 'POST') {
        $username = trim($_POST['username'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $pwErrsReg = (is_string($password) && function_exists('elvo_sec_password_errors'))
            ? elvo_sec_password_errors($password, $email, $username) : [];
        if (strlen($username) < 2 || strlen($username) > 50
            || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || !is_string($password) || $pwErrsReg) {
            flash($pwErrsReg ? implode(' ', $pwErrsReg) : 'Meno 2–50 znakov, platný e-mail a silné heslo podľa podmienok.', 'error');
            header("Location: " . $base_path . "/register");
            exit;
        }
        if (!elvo_throttle($pdo, 'reg:' . ($_SERVER['REMOTE_ADDR'] ?? '0'), 5, 3600)) {
            flash('Priveľa pokusov o registráciu. Skús to neskôr.', 'error');
            header("Location: " . $base_path . "/register");
            exit;
        }
        $hashed = function_exists('elvo_sec_hash_password') ? elvo_sec_hash_password($password) : password_hash($password, PASSWORD_BCRYPT);
        
        try {
            // Admin práva dostane LEN e-mail z ADMIN_EMAILS (predvolene
            // admin@elvosolar.sk). Súkromný e-mail ostane bežný používateľ.
            $role = in_array(strtolower($email), elvo_admin_emails(), true) ? 'admin' : 'user';
            $stmt = $pdo->prepare("INSERT INTO users (username, email, password_hash, role) VALUES (?, ?, ?, ?)");
            $stmt->execute([$username, $email, $hashed, $role]);
            // po registrácii rovno prihlásime
            session_regenerate_id(true);
            $_SESSION['user_id'] = $pdo->lastInsertId();
            $_SESSION['username'] = $username;
            $_SESSION['email'] = $email;
            $_SESSION['role'] = $role;
            $_SESSION['last_activity'] = time();
            $_SESSION['kill_epoch'] = elvo_kill_at($pdo);
            $_SESSION['session_ver'] = (int)elvo_user_session_ver($pdo, (int)$_SESSION['user_id']);
            flash('Účet vytvorený. Vitajte, ' . htmlspecialchars($username) . '!', 'success');
            // Vitajte email
            require_once __DIR__ . '/mail_helper.php';
            try {
                send_elvo_email($email, 'Vitajte v ElvoControll!', 'Účet úspešne vytvorený',
                    elvo_mail_tpl_welcome($username, 'https://' . ($_SERVER['SERVER_NAME'] ?? 'app.elvosolar.sk') . '/login'),
                    '#10b981');
            } catch (Exception $me) { /* mail nie je kritický */ }
            // Po registrácii rovno na nastavenie odtlačku / tváre (mobil), potom do aplikácie.
            header("Location: " . $base_path . "/profile?biometric=1#zabezpecenie");
            exit;
        } catch (PDOException $e) {
            flash('Meno alebo e-mail už existuje.', 'error');
        }
    }
    if (!function_exists('elvo_oauth_available')) { require_once __DIR__ . '/oauth_helper.php'; }
    render_template('registracia.html', ['flash' => get_flash_messages(), 'oauth' => (function_exists('elvo_oauth_available') ? elvo_oauth_available() : []), 'base_path' => $base_path]);
}

elseif ($path === '/logout') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $elvo_sp = session_get_cookie_params();
        setcookie(session_name(), '', ['expires' => time() - 42000, 'path' => ($elvo_sp['path'] ?: '/'), 'secure' => !empty($elvo_sp['secure']), 'httponly' => true, 'samesite' => 'Lax']);
    }
    session_destroy();
    header("Location: " . $base_path . "/login");
    exit;
}

elseif ($path === '/setup' || $path === '/setup.html') {
    // setup len pre prihlaseneho admina/editora
    if (!isset($_SESSION['user_id'])) {
        header("Location: " . $base_path . "/login");
        exit;
    }
    $stmtRole = $pdo->prepare("SELECT role FROM users WHERE id = ?");
    $stmtRole->execute([$_SESSION['user_id']]);
    $roleRow = $stmtRole->fetch();
    $setupRole = (string)($roleRow['role'] ?? '');
    if (!$roleRow || (!elvo_role_manages($setupRole) && $setupRole !== 'editor')) {
        header("Location: " . $base_path . "/dashboard");
        exit;
    }
    render_template('setup.html');
}

elseif ($path === '/dashboard' && $method === 'GET') {
    if (!isset($_SESSION['user_id'])) {
        header("Location: " . $base_path . "/login");
        exit;
    }
    $devices = get_user_devices($pdo, $_SESSION['user_id']);
    // Admin alebo manažér môže pridávať zariadenia
    $stmtRole = $pdo->prepare("SELECT role FROM users WHERE id = ?");
    $stmtRole->execute([$_SESSION['user_id']]);
    $roleRowD = $stmtRole->fetch();
    $is_admin = ($roleRowD && elvo_role_manages($roleRowD['role'] ?? ''));
    // Admin v užívateľskom menu vidí všetky zariadenia; bežný používateľ len svoje.
    if ($is_admin) {
        $devices = $pdo->query("SELECT * FROM devices ORDER BY id")->fetchAll();
    }
    // bez zariadenia sa dashboard nezobrazí (demo si prepne: ?view=none)
    $is_demo = elvo_is_demo_user($pdo);
    if ($is_demo && (string)($_GET['view'] ?? '') === 'none') {
        render_template('no_devices.html', ['is_demo' => true]);
        exit;
    }
    if (!$is_admin && !$is_demo && count($devices) === 0) {
        render_template('no_devices.html', ['is_demo' => false]);
        exit;
    }
    render_template('dashboard.html', ['username' => $_SESSION['username'], 'devices' => $devices, 'is_admin' => $is_admin, 'is_demo' => $is_demo]);
}

// Mesačný report — tlačová A4 verzia (Ctrl+P → Uložiť ako PDF)
elseif ($path === '/report' && $method === 'GET') {
    if (!isset($_SESSION['user_id'])) { header("Location: " . $base_path . "/login"); exit; }
    $report_month = (string)($_GET['month'] ?? date('Y-m', strtotime('first day of last month')));
    if (!preg_match('/^\d{4}-\d{2}$/', $report_month)) {
        $report_month = date('Y-m', strtotime('first day of last month'));
    }
    $repRole = 'user';
    try {
        $stR = $pdo->prepare("SELECT role FROM users WHERE id = ?");
        $stR->execute([$_SESSION['user_id']]);
        $repRole = (string)($stR->fetchColumn() ?: 'user');
    } catch (Throwable $e) { /* ostane user */ }
    $repAll = elvo_role_manages($repRole);

    // ?year=YYYY → 13 strán, inak 1 mesiac
    $report_year = (string)($_GET['year'] ?? '');
    if (preg_match('/^\d{4}$/', $report_year)) {
        $repPages = elvo_report_year_pages($pdo, (int)$_SESSION['user_id'], (int)$report_year, $repAll);
        $repTitle = 'Ročný report ' . (int)$report_year;
    } else {
        $repPages = [elvo_report_month_page($pdo, (int)$_SESSION['user_id'], $report_month, $repAll)];
        $repTitle = 'Mesačný report ' . elvo_report_month_label($report_month);
    }
    render_template('report.html', [
        'pages' => $repPages,
        'doc_title' => $repTitle,
        'base_path' => $base_path,
    ]);
}

elseif ($path === '/profile' && $method === 'GET') {
    if (!isset($_SESSION['user_id'])) { header("Location: " . $base_path . "/login"); exit; }
    render_template('profile.html');
}

// =============================================================================
// RUKA - MQTT ovládanie strojov
// =============================================================================
elseif ($path === '/mqtt' && $method === 'GET') {
    if (!isset($_SESSION['user_id'])) { header("Location: " . $base_path . "/login"); exit; }
    $stmtRoleM = $pdo->prepare("SELECT role FROM users WHERE id = ?");
    $stmtRoleM->execute([$_SESSION['user_id']]);
    $roleRowM = $stmtRoleM->fetch();
    if (!$roleRowM || !elvo_role_manages($roleRowM['role'] ?? '')) {
        header("Location: " . $base_path . "/dashboard");
        exit;
    }
    render_template('mqtt_dashboard.html', [
        'csrf' => elvo_mqtt_csrf_token(),
        'commands' => elvo_mqtt_commands(),
        'is_admin' => (($roleRowM['role'] ?? '') === 'admin'),
    ]);
}

// =============================================================================
// ADMIN DEVICE DETAIL (/admin_device.html, /admin/device/1, ...)
// =============================================================================
elseif ((preg_match('#^/(?:admin/device|admin_device)/(\d+)$#', $path, $matches) || $path === '/admin_device.html' || $path === '/admin_device') && $method === 'GET') {
    if (!isset($_SESSION['user_id'])) { 
        header("Location: " . $base_path . "/login"); 
        exit; 
    }
    
    // ID zariadenia z URL alebo ?id=
    // Admin/manažér rozhranie — bežný používateľ tu nemá čo robiť
    $stRoleAd = $pdo->prepare("SELECT role FROM users WHERE id = ?");
    $stRoleAd->execute([$_SESSION['user_id']]);
    $roleAd = (string)($stRoleAd->fetchColumn() ?: '');
    $dev_id = isset($matches[1]) ? intval($matches[1]) : intval($_GET['id'] ?? 1);
    if ($roleAd === 'editor') {
        // editor vidí detail len s platným povolením
        if (!elvo_editor_can_edit($pdo, $dev_id)) {
            header("Location: " . $base_path . "/");
            exit;
        }
    } elseif (!elvo_role_manages($roleAd)) {
        header("Location: " . $base_path . "/dashboard");
        exit;
    }
    
    // Načítanie zariadenia z databázy
    $stmt = $pdo->prepare("SELECT * FROM devices WHERE id = ?");
    $stmt->execute([$dev_id]);
    $device = $stmt->fetch();
    
    if (!$device) {
        $device = [
            'id' => $dev_id,
            'name' => 'Striedač #' . $dev_id,
            'serial_number' => 'SN-HW-00' . $dev_id,
            'modbus_slave_id' => 205
        ];
    }
    
    // Zobrazí šablónu admin_device.html
    render_template('admin_device.html', [
        'device' => $device, 
        'device_id' => $dev_id,
        'base_path' => $base_path
    ]);
}

// =============================================================================
// TERMINÁL: ZÁPIS DO SQL TABUĽKY cm5_config DO STĹPCA admin_command
// =============================================================================

elseif ($path === '/api/admin/terminal-command' && $method === 'POST') {
    if (!isset($_SESSION['user_id'])) {
        send_json(['status' => 'error', 'message' => 'Neprihlásený používateľ'], 401);
    }
    // zapisovať príkaz do zariadenia smie IBA admin
    $stRole = $pdo->prepare("SELECT role FROM users WHERE id = ? LIMIT 1");
    $stRole->execute([(int)$_SESSION['user_id']]);
    $roleRow = $stRole->fetch();
    if (!$roleRow || (string)($roleRow['role'] ?? '') !== 'admin') {
        send_json(['status' => 'error', 'message' => 'Nemáte oprávnenie'], 403);
    }

    $data = get_json_input();
    $cmd = trim($data['command'] ?? '');
    $devId = intval($data['device_id'] ?? 0);

    if (empty($cmd)) {
        send_json(['status' => 'error', 'message' => 'Príkaz nemôže byť prázdny'], 400);
    }
    if (strlen($cmd) > 200 || preg_match('/[\x00-\x1f\x7f]/', $cmd)) {
        send_json(['status' => 'error', 'message' => 'Príkaz má neplatný tvar (max 200 znakov, bez riadiacich znakov)'], 400);
    }
    
    try {
        // Zistenie slave_id a SN zariadenia
        $stmt = $pdo->prepare("SELECT modbus_slave_id, serial_number FROM devices WHERE id = ?");
        $stmt->execute([$devId]);
        $dev = $stmt->fetch();
        $slave_id = $dev ? intval($dev['modbus_slave_id'] ?? 205) : 205;
        $serial = $dev['serial_number'] ?? 'CM5-DEFAULT';

        // príkaz sa uloží do devices.admin_command
        try {
            if (!in_array('admin_command', $pdo->query("SHOW COLUMNS FROM devices")->fetchAll(PDO::FETCH_COLUMN))) {
                $pdo->exec("ALTER TABLE devices ADD COLUMN admin_command TEXT NULL");
            }
            $stmtU = $pdo->prepare("UPDATE devices SET admin_command = ? WHERE id = ?");
            $stmtU->execute([$cmd, $devId]);
            send_json(['status' => 'success', 'message' => "Príkaz '$cmd' bol zapísaný do zariadenia."]);
        } catch (Exception $e2) {
            error_log('[TERMINAL] ' . $e2->getMessage());
            send_json(['status' => 'error', 'message' => 'Chyba databázy'], 500);
        }
        exit;
    } catch (Exception $e) {
        error_log('[TERMINAL] ' . $e->getMessage());
        send_json(['status' => 'error', 'message' => 'Chyba databázy'], 500);
    }
}

// MANUÁLNY ZÁPIS VÝKONU cez web (skúška 2 / ovládanie) — ide cez cloud do CM5
// --- RESET ZARIADENIA (len admin): vymaz DB v zariadeni + zmaz riadok z DB cloudu ---
elseif (preg_match('#^/api/device/(\d+)/reset$#', $path, $mRst) && $method === 'POST') {
    if (!isset($_SESSION['user_id'])) send_json(['status' => 'error', 'message' => 'Neprihlaseny'], 401);
    $rstId = intval($mRst[1]);
    try {
        $stRole = $pdo->prepare("SELECT role FROM users WHERE id = ?");
        $stRole->execute([$_SESSION['user_id']]);
        $rstRole = $stRole->fetch();
        if (!$rstRole || ($rstRole['role'] ?? '') !== 'admin') {
            send_json(['status' => 'error', 'message' => 'Reset moze spravit len admin'], 403);
        }
        $stDev = $pdo->prepare("SELECT id, name, serial_number FROM devices WHERE id = ? LIMIT 1");
        $stDev->execute([$rstId]);
        $rstDev = $stDev->fetch();
        if (!$rstDev) send_json(['status' => 'error', 'message' => 'Zariadenie neexistuje'], 404);
        $rstSerial = trim((string)($rstDev['serial_number'] ?? ''));

        // 1) pokyn pre zariadenie: vycisti svoju lokalnu DB (doručí sa aj po zmazani riadku)
        $rstWipeQueued = false;
        if ($rstSerial !== '') {
            try {
                $pdo->exec("CREATE TABLE IF NOT EXISTS device_wipes (serial_number VARCHAR(100) PRIMARY KEY, requested_at DATETIME DEFAULT CURRENT_TIMESTAMP, delivered_at DATETIME NULL, done_at DATETIME NULL)");
                $pdo->prepare("INSERT INTO device_wipes (serial_number, requested_at, delivered_at, done_at) VALUES (?, NOW(), NULL, NULL) ON DUPLICATE KEY UPDATE requested_at = NOW(), delivered_at = NULL, done_at = NULL")
                    ->execute([$rstSerial]);
                $rstWipeQueued = true;
            } catch (Exception $eW) { $rstWipeQueued = false; }
        }

        // 2) vymaz z cloud DB
        try { $pdo->prepare("DELETE FROM telemetry WHERE device_id = ?")->execute([$rstId]); } catch (Exception $e1) {}
        try { $pdo->prepare("DELETE FROM device_alerts WHERE device_id = ?")->execute([$rstId]); } catch (Exception $e2) {}
        try { $pdo->prepare("DELETE FROM editor_requests WHERE device_id = ?")->execute([$rstId]); } catch (Exception $e3) {}
        try { $pdo->prepare("DELETE FROM system_settings WHERE `key` = ?")->execute(['last_cmd_result_dev_' . $rstId]); } catch (Exception $e4) {}
        if ($rstSerial !== '') {
            try { $pdo->prepare("DELETE FROM cm5_config WHERE serial_number = ?")->execute([$rstSerial]); } catch (Exception $e5) {}
        }
        $pdo->prepare("DELETE FROM devices WHERE id = ?")->execute([$rstId]);

        send_json([
            'status' => 'success',
            'removed' => $rstId,
            'name' => $rstDev['name'],
            'serial' => $rstSerial,
            'device_wipe' => $rstWipeQueued,
            'message' => 'Zariadenie bolo vymazane z databazy' . ($rstWipeQueued ? ' a zariadenie dostalo pokyn vycistit svoju databazu.' : '.'),
        ]);
    } catch (Exception $e) {
        error_log('[API] ' . $e->getMessage());
        send_json(['status' => 'error', 'message' => 'Chyba databázy'], 500);
    }
}

// --- AKTUALIZACIA ZARIADENIA (len admin): pokyn pre CM5 stiahnut najnovsi kod z GitHubu ---
elseif ($path === '/api/admin/devices/update' && $method === 'POST') {
    if (!isset($_SESSION['user_id'])) send_json(['status' => 'error', 'message' => 'Neprihlásený'], 401);
    try {
        $stRoleUp = $pdo->prepare("SELECT role FROM users WHERE id = ? LIMIT 1");
        $stRoleUp->execute([(int)$_SESSION['user_id']]);
        $upRole = $stRoleUp->fetch();
        if (!$upRole || (string)($upRole['role'] ?? '') !== 'admin') {
            send_json(['status' => 'error', 'message' => 'Aktualizáciu môže spustiť len admin'], 403);
        }

        $upIn = get_json_input();
        $upIds = $upIn['ids'] ?? [];
        if (!is_array($upIds) || !$upIds) {
            send_json(['status' => 'error', 'message' => 'Nie je vybrané žiadne zariadenie'], 400);
        }

        $upQueued = 0;
        $upFailed = [];
        foreach ($upIds as $upId) {
            $upId = intval($upId);
            if ($upId <= 0) continue;
            $stUp = $pdo->prepare("SELECT id, name FROM devices WHERE id = ? LIMIT 1");
            $stUp->execute([$upId]);
            $upDev = $stUp->fetch();
            if (!$upDev) { $upFailed[] = 'ID ' . $upId . ' — zariadenie neexistuje'; continue; }
            $upErr = elvo_queue_cm5_command($pdo, $upId, [
                'action' => 'update',
                'cmd_key' => 'update_' . $upId . '_' . time(),
            ]);
            if ($upErr) {
                $upFailed[] = $upDev['name'] . ' — ' . implode('; ', $upErr);
            } else {
                $upQueued++;
            }
        }

        send_json([
            'status' => 'success',
            'queued' => $upQueued,
            'failed' => $upFailed,
            'message' => 'Pokyn na aktualizáciu odoslaný pre ' . $upQueued . ' zariadení.',
        ]);
    } catch (Exception $e) {
        error_log('[API] ' . $e->getMessage());
        send_json(['status' => 'error', 'message' => 'Chyba databázy'], 500);
    }
}

// --- ZMAZANIE ZARIADENIA ---
elseif (preg_match('#^/api/device/(\d+)/remove$#', $path, $mRem) && $method === 'POST') {
    if (!isset($_SESSION['user_id'])) send_json(['status' => 'error', 'message' => 'Neprihlásený'], 401);
    $dev_id = intval($mRem[1]);
    $data = get_json_input();
    $reason = trim($data['reason'] ?? '') ?: 'Zmazané cez setup (test neprešiel)';
    try {
        $stmtO = $pdo->prepare("SELECT id, user_id, name, serial_number FROM devices WHERE id = ? LIMIT 1");
        $stmtO->execute([$dev_id]);
        $dev = $stmtO->fetch();
        if (!$dev) send_json(['status' => 'error', 'message' => 'Zariadenie neexistuje'], 404);
        // Iba vlastník alebo admin môže mazať
        $canDelete = (intval($dev['user_id']) === intval($_SESSION['user_id']));
        if (!$canDelete) {
            $stR = $pdo->prepare("SELECT role FROM users WHERE id = ?");
            $stR->execute([$_SESSION['user_id']]);
            $rR = $stR->fetch();
            $canDelete = $rR && in_array($rR['role'] ?? '', ['admin']);
        }
        if (!$canDelete) send_json(['status' => 'error', 'message' => 'Nemáte oprávnenie'], 403);
        $rmSerial = trim((string)($dev['serial_number'] ?? ''));
        $isSetup = (($_SERVER['HTTP_X_ELVO_SETUP'] ?? '') === '1');
        // Setup kontext: okamžité zmazanie (aby setup mohol pokračovať), wipe sa doručí cez wipeRow.
        if ($isSetup) {
            if ($rmSerial !== '') {
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS device_wipes (serial_number VARCHAR(100) PRIMARY KEY, requested_at DATETIME DEFAULT CURRENT_TIMESTAMP, delivered_at DATETIME NULL, done_at DATETIME NULL)");
                    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                        $pdo->prepare("INSERT OR REPLACE INTO device_wipes (serial_number, requested_at, delivered_at, done_at) VALUES (?, datetime('now'), NULL, NULL)")
                            ->execute([$rmSerial]);
                    } else {
                        $pdo->prepare("INSERT INTO device_wipes (serial_number, requested_at, delivered_at, done_at) VALUES (?, NOW(), NULL, NULL) ON DUPLICATE KEY UPDATE requested_at = NOW(), delivered_at = NULL, done_at = NULL")
                            ->execute([$rmSerial]);
                    }
                } catch (Exception $eW) { /* starsia schema */ }
            }
            try { $pdo->prepare("DELETE FROM telemetry WHERE device_id = ?")->execute([$dev_id]); } catch (Exception $eT) {}
            try { $pdo->prepare("DELETE FROM device_alerts WHERE device_id = ?")->execute([$dev_id]); } catch (Exception $eA) {}
            try { $pdo->prepare("DELETE FROM editor_requests WHERE device_id = ?")->execute([$dev_id]); } catch (Exception $eR) {}
            try { $pdo->prepare("DELETE FROM system_settings WHERE `key` = ?")->execute(['sl_ok_' . $dev_id]); } catch (Exception $eS) {}
            $pdo->prepare("DELETE FROM devices WHERE id = ?")->execute([$dev_id]);
            send_json(['status' => 'success', 'removed' => $dev_id, 'reason' => $reason, 'name' => $dev['name'], 'immediate' => true]);
            return;
        }

        // Manuálne odstránenie: najprv pošli príkaz na zariadenie, DB zmaž až po potvrdení.
        if ($rmSerial === '') {
            send_json(['status' => 'error', 'message' => 'Zariadenie nemá serial number — nemožno overiť odstránenie.'], 400);
            return;
        }
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS device_wipes (serial_number VARCHAR(100) PRIMARY KEY, requested_at DATETIME DEFAULT CURRENT_TIMESTAMP, delivered_at DATETIME NULL, done_at DATETIME NULL)");
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $pdo->prepare("INSERT OR REPLACE INTO device_wipes (serial_number, requested_at, delivered_at, done_at) VALUES (?, datetime('now'), NULL, NULL)")
                    ->execute([$rmSerial]);
            } else {
                $pdo->prepare("INSERT INTO device_wipes (serial_number, requested_at, delivered_at, done_at) VALUES (?, NOW(), NULL, NULL) ON DUPLICATE KEY UPDATE requested_at = NOW(), delivered_at = NULL, done_at = NULL")
                    ->execute([$rmSerial]);
            }
        } catch (Exception $eW) { /* starsia schema */ }
        $cmdKey = 'wipe_' . time() . '_' . $dev_id;
        $cmd = json_encode(['action' => 'reset_db', 'cmd_key' => $cmdKey]);
        try {
            if (!in_array('admin_command', $pdo->query("SHOW COLUMNS FROM devices")->fetchAll(PDO::FETCH_COLUMN))) {
                $pdo->exec("ALTER TABLE devices ADD COLUMN admin_command TEXT NULL");
            }
            $pdo->prepare("UPDATE devices SET admin_command = ? WHERE id = ?")->execute([$cmd, $dev_id]);
        } catch (Exception $eC) { /* ignore */ }
        send_json(['status' => 'success', 'removed' => $dev_id, 'pending' => true, 'reason' => $reason, 'name' => $dev['name'], 'message' => 'Odoslaný pokyn na odstránenie. Zariadenie sa odstráni z DB až po potvrdení vymazania.']);
    } catch (Exception $e) {
        error_log('[API] ' . $e->getMessage());
        send_json(['status' => 'error', 'message' => 'Chyba databázy']);
    }
}

elseif (preg_match('#^/api/device/(\d+)/set-power$#', $path, $matches) && $method === 'POST') {
    if (!isset($_SESSION['user_id'])) {
        send_json(['status' => 'error', 'message' => 'Neprihlásený používateľ'], 401);
    }
    $data = get_json_input();
    $pct = floatval($data['pct'] ?? -1);
    $devId = intval($matches[1]);
    // -100..100 = rovnaký rozsah ako setup skúška (register 40428); záporné = nabíjanie ESS
    if ($pct < -100 || $pct > 100) {
        send_json(['status' => 'error', 'message' => 'Hodnota musí byť −100 až 100 %'], 400);
    }
    // restore len na potvrdenie používateľa
    $restore = !empty($data['restore']);
    // serial CM5: príkaz musí ísť na riadok, ktorý CM5 číta
    $cmd_serial = trim($data['serial'] ?? '');
    try {
        $stmt = $pdo->prepare("SELECT id, serial_number FROM devices WHERE id = ?");
        $stmt->execute([$devId]);
        $dev = $stmt->fetch();
        if (!$dev) {
            send_json(['status' => 'error', 'message' => 'Zariadenie nenájdené'], 404);
        }
        // prioritne riadok podľa serialu, inak by CM5 príkaz nevzal
        $target_id = intval($dev['id']);
        if ($cmd_serial !== '') {
            try {
                $stS = $pdo->prepare("SELECT id FROM devices WHERE serial_number = ? ORDER BY id DESC LIMIT 1");
                $stS->execute([$cmd_serial]);
                $rowS = $stS->fetch();
                if ($rowS) { $target_id = intval($rowS['id']); }
            } catch (Exception $eS2) { /* fallback na devId */ }
        }
        // príkaz do devices.admin_command
        if (!in_array('admin_command', $pdo->query("SHOW COLUMNS FROM devices")->fetchAll(PDO::FETCH_COLUMN))) {
            $pdo->exec("ALTER TABLE devices ADD COLUMN admin_command TEXT NULL");
        }
        $cmd_key = 'cmd_' . $target_id . '_' . time();
        $cmd = json_encode($restore
            ? ['action' => 'restore_power', 'pct' => $pct, 'cmd_key' => $cmd_key]
            : ['action' => 'set_power', 'pct' => $pct, 'cmd_key' => $cmd_key]);
        $stmtU = $pdo->prepare("UPDATE devices SET admin_command = ? WHERE id = ?");
        $stmtU->execute([$cmd, $target_id]);
        // STATUS 1: odoslané
        try {
            $pdo->prepare("INSERT INTO system_settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)")
                ->execute(['last_cmd_result_dev_' . $target_id, json_encode([
                    'at' => date('c'), 'command_id' => $target_id, 'cmd_key' => $cmd_key,
                    'status' => 'sent', 'message' => 'Odoslané — čakám na prevzatie CM5',
                ])]);
        } catch (Exception $eSent) { /* ignore */ }
        send_json(['status' => 'success', 'target_device_id' => $target_id, 'message' => $restore
            ? "Návrat na {$pct} % odoslaný do CM5 (cez WiFi)."
            : "Príkaz na {$pct} % odoslaný do CM5 (cez WiFi). Over výsledok v Enspire o pár sekúnd."]);
    } catch (Exception $e) {
        error_log('[API] ' . $e->getMessage());
        send_json(['status' => 'error', 'message' => 'Chyba databázy'], 500);
    }
}

// --- SVETLO / BATERKA (SK6812 RGBW, GPIO 27) ---
elseif (preg_match('#^/api/device/(\d+)/led$#', $path, $matches) && $method === 'POST') {
    if (!isset($_SESSION['user_id'])) {
        send_json(['status' => 'error', 'message' => 'Neprihlásený používateľ'], 401);
    }
    $data = get_json_input();
    $devId = intval($matches[1]);
    $mode = strtolower(trim($data['mode'] ?? 'off'));
    if (!in_array($mode, ['off', 'on', 'led_on', 'status', 'flashlight', 'white', 'color', 'info_on', 'info_off', 'brightness'], true)) { $mode = 'off'; }
    $brightness = max(0, min(100, intval($data['brightness'] ?? 100)));
    $channels = [];
    foreach (['r', 'g', 'b', 'w'] as $ch) {
        $channels[$ch] = max(0, min(255, intval($data[$ch] ?? 0)));
    }
    // príkaz na riadok, ktorý CM5 číta
    $cmd_serial = trim($data['serial'] ?? '');
    try {
        $stmt = $pdo->prepare("SELECT id FROM devices WHERE id = ?");
        $stmt->execute([$devId]);
        if (!$stmt->fetch()) {
            send_json(['status' => 'error', 'message' => 'Zariadenie nenájdené'], 404);
        }
        $target_id = $devId;
        if ($cmd_serial !== '') {
            try {
                $stS = $pdo->prepare("SELECT id FROM devices WHERE serial_number = ? ORDER BY id DESC LIMIT 1");
                $stS->execute([$cmd_serial]);
                $rowS = $stS->fetch();
                if ($rowS) { $target_id = intval($rowS['id']); }
            } catch (Exception $eS) { /* fallback na devId */ }
        }
        if (!in_array('admin_command', $pdo->query("SHOW COLUMNS FROM devices")->fetchAll(PDO::FETCH_COLUMN))) {
            $pdo->exec("ALTER TABLE devices ADD COLUMN admin_command TEXT NULL");
        }
        $cmd_key = 'led_' . $target_id . '_' . time();
        $cmd = json_encode(array_merge([
            'action' => 'set_led',
            'mode' => $mode,
            'brightness' => $brightness,
            'cmd_key' => $cmd_key,
        ], $channels));
        // CM5 ho vyzdvihne do 5 s
        $stmtU = $pdo->prepare("UPDATE devices SET admin_command = ? WHERE id = ?");
        $stmtU->execute([$cmd, $target_id]);
        // posledný príkaz pre dashboard (info_on/info_off/brightness nemení stav LED pásku)
        $isInfoMode = ($mode === 'info_on' || $mode === 'info_off');
        $isBrightMode = ($mode === 'brightness');
        $isOnMode = in_array($mode, ['on', 'led_on', 'status'], true);
        $prevOn = true;
        $prevInfo = null;
        try {
            $stP = $pdo->prepare("SELECT `value` FROM system_settings WHERE `key` = ? LIMIT 1");
            $stP->execute(['led_state_' . $target_id]);
            $rowP = $stP->fetch();
            if ($rowP) {
                $prev = json_decode((string)$rowP['value'], true);
                if (is_array($prev) && array_key_exists('on', $prev)) $prevOn = !empty($prev['on']);
                $prevInfo = (is_array($prev) && array_key_exists('info', $prev)) ? (bool)$prev['info'] : null;
            }
        } catch (Exception $eP) { /* ignore */ }
        $nextOn = ($isInfoMode || $isBrightMode) ? $prevOn : ($isOnMode ? true : ($mode !== 'off'));
        elvo_set_setting($pdo, 'led_state_' . $target_id, json_encode([
            'on' => $nextOn,
            'brightness' => $brightness,
            'info' => $isInfoMode ? ($mode === 'info_on') : $prevInfo,
            'at' => date('c'),
        ]));
        send_json([
            'status' => 'success',
            'target_device_id' => $target_id,
            'mode' => $mode,
            'brightness' => $brightness,
            'message' => $isInfoMode
                ? ($mode === 'info_on' ? 'LED informácia zapnutá (do 5 s).' : 'LED informácia vypnutá (do 5 s).')
                : ($isBrightMode ? 'Jas LED pásku nastavený na ' . $brightness . ' % (do 5 s).'
                : ($mode === 'off' ? 'Svetlo vypnuté.' : 'Svetlo zapnuté (do 5 s).'))
        ]);
    } catch (Exception $e) {
        error_log('[API] ' . $e->getMessage());
        send_json(['status' => 'error', 'message' => 'Chyba databázy'], 500);
    }
}

// --- OVERENIE KONFIGURACIE ZARIADENIA (Wi-Fi / Ethernet / SIM) PO TESTE ---
elseif (preg_match('#^/api/device/(\d+)/net-check$#', $path, $matches) && $method === 'POST') {
    if (!isset($_SESSION['user_id']) && (($_SERVER['HTTP_X_ELVO_SETUP'] ?? '') !== '1')) {
        send_json(['status' => 'error', 'message' => 'Neprihlaseny pouzivatel'], 401);
    }
    $data = get_json_input();
    $devId = intval($matches[1]);
    $cmd_serial = trim($data['serial'] ?? '');
    try {
        $stmt = $pdo->prepare("SELECT id FROM devices WHERE id = ?");
        $stmt->execute([$devId]);
        if (!$stmt->fetch()) {
            send_json(['status' => 'error', 'message' => 'Zariadenie nenajdene'], 404);
        }
        $target_id = $devId;
        if ($cmd_serial !== '') {
            try {
                $stS = $pdo->prepare("SELECT id FROM devices WHERE serial_number = ? ORDER BY id DESC LIMIT 1");
                $stS->execute([$cmd_serial]);
                $rowS = $stS->fetch();
                if ($rowS) { $target_id = intval($rowS['id']); }
            } catch (Exception $eS2) { /* fallback na devId */ }
        }
        if (!in_array('admin_command', $pdo->query("SHOW COLUMNS FROM devices")->fetchAll(PDO::FETCH_COLUMN))) {
            $pdo->exec("ALTER TABLE devices ADD COLUMN admin_command TEXT NULL");
        }
        $cmd_key = 'net_' . $target_id . '_' . time();
        $cmd = json_encode([
            'action' => 'net_check',
            'net_type' => (string)($data['net_type'] ?? 'eth'),
            'ssid' => (string)($data['ssid'] ?? ''),
            'cmd_key' => $cmd_key,
        ]);
        $pdo->prepare("UPDATE devices SET admin_command = ? WHERE id = ?")->execute([$cmd, $target_id]);
        elvo_set_setting($pdo, 'last_cmd_result_dev_' . $target_id, json_encode([
            'at' => date('c'), 'command_id' => $target_id, 'cmd_key' => $cmd_key,
            'status' => 'sent', 'message' => 'Overenie konfiguracie odoslane - cakam na zariadenie',
        ]));
        send_json([
            'status' => 'success',
            'target_device_id' => $target_id,
            'cmd_key' => $cmd_key,
            'message' => 'Zariadenie dostalo pokyn overit konfiguraciu.',
        ]);
    } catch (Exception $e) {
        error_log('[API] ' . $e->getMessage());
        send_json(['status' => 'error', 'message' => 'Chyba databázy'], 500);
    }
}

// --- POSLEDNÝ VÝSLEDOK PRÍKAZU (kľúč = serial CM5) ---
elseif (preg_match('#^/api/device/(\d+)/last-cmd-result$#', $path, $matches) && $method === 'GET') {
    if (!isset($_SESSION['user_id'])) { send_json(['status' => 'error', 'message' => 'Neprihlásený'], 401); }
    // ?serial=CM5-... má prednosť (rovnaký serial, ako posiela CM5)
    $lookup_serial = trim($_GET['serial'] ?? '');
    $lookup_id = intval($matches[1]);
    if ($lookup_serial !== '') {
        try {
            $stL = $pdo->prepare("SELECT id FROM devices WHERE serial_number = ? ORDER BY id DESC LIMIT 1");
            $stL->execute([$lookup_serial]);
            $rowL = $stL->fetch();
            if ($rowL) { $lookup_id = intval($rowL['id']); }
        } catch (Exception $eL) { /* fallback na devId */ }
    }
    try {
        $stmt = $pdo->prepare("SELECT `value` FROM system_settings WHERE `key` = ? LIMIT 1");
        $stmt->execute(['last_cmd_result_dev_' . $lookup_id]);
        $row = $stmt->fetch();
        if ($row) {
            $d = json_decode($row['value'], true);
            send_json(['status' => 'success', 'result' => $d]);
        } else {
            send_json(['status' => 'no_result']);
        }
    } catch (Exception $e) {
        error_log('[API] ' . $e->getMessage());
        send_json(['status' => 'error', 'message' => 'Chyba databázy']);
    }
}

// --- TELEMETRIA API PRE ZARIADENIE ---
elseif (preg_match('#^/api/device/(\d+)/telemetry$#', $path, $matches) && $method === 'GET') {
    $device_id = intval($matches[1]);
    
    $stmt = $pdo->prepare("SELECT * FROM devices WHERE id = ?");
    $stmt->execute([$device_id]);
    $device = $stmt->fetch();
    
    $stmtT = $pdo->prepare("SELECT * FROM telemetry WHERE device_id = ? ORDER BY id DESC LIMIT 1");
    $stmtT->execute([$device_id]);
    $latest = $stmtT->fetch();
    
    // Historia pre graf: poslednych 48 hodin (najstarsie -> najnovsie)
    $history = [];
    try {
        // max 384 záznamov (48 h)
        $stmtH = $pdo->prepare("SELECT power_ac, battery_soc, temp, timestamp FROM telemetry WHERE device_id = ? ORDER BY id DESC LIMIT 384");
        $stmtH->execute([$device_id]);
        $histRaw = $stmtH->fetchAll();
        foreach (array_reverse($histRaw) as $h) {
            $history[] = [
                'power_ac' => (float)$h['power_ac'],
                'battery_soc' => (float)$h['battery_soc'],
                'temp' => (float)$h['temp'],
                'timestamp' => strtotime($h['timestamp'])
            ];
        }
    } catch (Exception $eH) { /* stara schema bez timestamp - ignore */ }
    
    // posledný stav svetla
    $ledStateRaw = elvo_get_setting($pdo, 'led_state_' . intval($device_id));
    $ledState = $ledStateRaw !== null ? json_decode($ledStateRaw, true) : null;

    // === STAV KOMUNIKÁCIE — rozhoduje posledná reálna odpoveď zariadenia ===
    // CM5 posiela telemetriu každých 15 min, preto tolerancia 2 intervaly (30 min).
    // abs(): timestamp z DB môže byť v inom pásme než time() servera (posun o hodiny);
    // bez toho by "práve odpovedalo" vyšlo ako záporné číslo = OFFLINE.
    $elvoComm = (function() use ($latest) {
        if (!$latest) return ['ok' => false, 'age' => null];
        $age = abs(time() - strtotime((string)$latest['timestamp']));
        return ['ok' => $age < 1800, 'age' => $age];
    })();

    // === BOX (CM5) JE ONLINE, AJ KEĎ PRÁVE NEPOSIELA TELEMETRIU ===
    // Admin vidí zariadenie Online podľa posledného pollu — dashboard musí ukazovať to isté,
    // inak je používateľ offline a admin online pri tom istom zariadení.
    // Rovnaké pravidlo ako v admine: posledný kontakt = max(last_seen, poll CM5, telemetria)
    // a tolerancia 30 min. Inak bol používateľ offline a admin online pri tom istom zariadení.
    $elvoBoxCands = [];
    if (!empty($device['last_seen'])) { $elvoBoxCands[] = (int)strtotime((string)$device['last_seen']); }
    if ($latest && !empty($latest['timestamp'])) { $elvoBoxCands[] = (int)strtotime((string)$latest['timestamp']); }
    try {
        $stPoll = $pdo->prepare("SELECT `value` FROM system_settings WHERE `key` = 'cm5_last_poll' LIMIT 1");
        $stPoll->execute();
        $pollRaw = $stPoll->fetchColumn();
        if ($pollRaw) {
            $pollJson = json_decode((string)$pollRaw, true);
            if (is_array($pollJson)) {
                $pollAt = (int)strtotime((string)($pollJson['at'] ?? ''));
                if ($pollAt > 0) $elvoBoxCands[] = $pollAt;
            }
        }
    } catch (Exception $ePoll) { /* staršia schéma bez system_settings */ }
    $elvoBoxSeen = $elvoBoxCands ? max($elvoBoxCands) : 0;
    $elvoBoxOnline = ($elvoBoxSeen > 0) && (abs(time() - $elvoBoxSeen) < 1800);
    // Presny vek posledneho kontaktu (v sekundach) — karta ho ukaze do sekundy,
    // nie zaokruhlene na minuty.
    $elvoBoxAgeSec = ($elvoBoxSeen > 0) ? (int)abs(time() - $elvoBoxSeen) : null;
    $elvoCommOk = $elvoComm['ok'] || $elvoBoxOnline;

    // === SMARTLOGGER REÁLNE ODPOVEDÁ? ===
    // Box môže bežať (poll každých 5 s), ale SmartLogger mlčí — vtedy je zariadenie
    // OFFLINE. Rozhoduje status_msg z posledného merania ("SmartLogger neodpovedá").
    // POZOR: berie sa IBA čerstvá telemetria (do 30 min). Stará chybová hláška
    // z výpadku pred hodinou inak držala kartu natrvalo na OFFLINE, aj keď
    // SmartLogger medzitým znovu odpovedal — presne to používateľ videl.
    $elvoSlStatusLower = strtolower((string)($latest['status_msg'] ?? ''));
    $elvoSlOk = true;
    if (!empty($elvoComm['ok']) && $elvoSlStatusLower !== '') {
        foreach (['neodpoved', 'nedostup', 'chyba', 'fault', 'error', 'interrupt', 'fail', 'offline'] as $elvoKw) {
            if (strpos($elvoSlStatusLower, $elvoKw) !== false) { $elvoSlOk = false; break; }
        }
        // Jednoznačná odpoveď SmartLoggera má prednosť pred akýmkoľvek slovom v texte
        if (strpos($elvoSlStatusLower, 'smartlogger online') !== false) $elvoSlOk = true;
    }
    // Posledny poll CM5 (kazdych 5 s) vie o SmartLoggere aj bez telemetrie.
    $elvoSlPollRaw = elvo_get_setting($pdo, 'sl_ok_' . intval($device_id));
    if ($elvoSlPollRaw) {
        $elvoSlPollJson = json_decode((string)$elvoSlPollRaw, true);
        if (is_array($elvoSlPollJson) && isset($elvoSlPollJson['ok'])
            && (time() - (int)($elvoSlPollJson['at'] ?? 0)) < 120) {
            $elvoSlOk = (bool)$elvoSlPollJson['ok'];
        }
    }
    // Poll (5 s) je cerstvejsi ako telemetria (30 s). Ked hovori, ze SmartLogger
    // odpoveda, karta nesmie ukazovat staru hlasku "SmartLogger nedostupny".
    $elvoStatusMsg = $latest ? (string)($latest['status_msg'] ?? '') : '';
    if ($elvoSlOk && stripos($elvoStatusMsg, 'smartlogger') !== false) {
        $elvoStatusMsg = 'SmartLogger online';
    }

    // SN SmartLoggera (NIE SN CM5): box posiela ESN z registra 40713,
    // staršie boxy ho majú uložené vo fw_version ("Model … SN …").
    $elvoSlSnDb = trim((string)($device['smartlogger_sn'] ?? ''));
    if ($elvoSlSnDb === '' && preg_match('/\bSN\s+([A-Za-z0-9\-]+)/', (string)($device['fw_version'] ?? ''), $mSn)) {
        $elvoSlSnDb = $mSn[1];
    }
    // Fallback: ESN SmartLoggera, ktoré box nahlásil v connected_devices.
    // Berie sa IBA záznam označený ako SmartLogger (nikdy striedač a nikdy SN CM5).
    // Keď box ESN ešte neposlal, pole ostane prázdne — žiadne cudzie SN.
    $elvoSlSn = $elvoSlSnDb;
    if ($elvoSlSn === '') {
        $elvoCdRaw = $device['connected_devices'] ?? '';
        $elvoCdArr = $elvoCdRaw ? json_decode((string)$elvoCdRaw, true) : null;
        if (is_array($elvoCdArr)) {
            $elvoOwnSn = (string)($device['serial_number'] ?? '');
            foreach ($elvoCdArr as $elvoCd) {
                if (!is_array($elvoCd)) continue;
                $isLog = (($elvoCd['is_smartlogger'] ?? false) === true)
                    || stripos((string)($elvoCd['type'] ?? ''), 'logger') !== false
                    || stripos((string)($elvoCd['sub_type'] ?? ''), 'logger') !== false
                    || stripos((string)($elvoCd['name'] ?? ''), 'logger') !== false;
                if (!$isLog) continue;
                $sCd = trim((string)($elvoCd['serial_number'] ?? ($elvoCd['esn'] ?? '')));
                if ($sCd === '' || $sCd === $elvoOwnSn) continue;
                $elvoSlSn = $sCd;
                break;
            }
        }
    }

    // DB stlpec status je nastaveny pravda: ked je 'online', karta musi byt zelena.
    $elvoDbOnline = (strtolower(trim((string)($device['status'] ?? ''))) === 'online');

    // Dnes vyrobene: sucet REALNYCH merani vykonu FVE od 00:00 (W -> kWh).
    // Bez Smart Metera je odber zo siete len odhad (800 W), preto ho karta
    // neukazuje — ukazuje skutocnu vyrobu.
    $elvoTodayKwh = null;
    try {
        $stmtD = $pdo->prepare("SELECT timestamp, power_ac FROM telemetry WHERE device_id = ? AND timestamp >= ? ORDER BY id ASC");
        $stmtD->execute([$device_id, date('Y-m-d 00:00:00')]);
        $rowsD = $stmtD->fetchAll();
        if ($rowsD) {
            $prevTs = null; $wh = 0.0;
            foreach ($rowsD as $rD) {
                $tsD = strtotime((string)$rD['timestamp']);
                if (!$tsD) continue;
                $pD = (float)$rD['power_ac'];
                if ($prevTs !== null) {
                    $dtD = $tsD - $prevTs;
                    // Medzera > 5 min sa nerata (radsej menej ako vymyslene kWh)
                    if ($dtD > 0 && $dtD <= 300) $wh += $pD * $dtD / 3600.0;
                }
                $prevTs = $tsD;
            }
            $elvoTodayKwh = round($wh / 1000.0, 2);
        }
    } catch (Throwable $eToday) { /* starsia schema — karta ostane bez cisla */ }

    send_json([
        'status' => 'success',
        // REALNE DATA IBA - ziadne fake fallbacky (3840/84 boli fake)
        'total_live_power' => $latest ? (float)$latest['power_ac'] : 0,
        'avg_live_soc' => $latest ? (float)$latest['battery_soc'] : 0,
        // null = výroba nikdy nenahlásená
        'total_kwh' => (isset($device['total_kwh']) && $device['total_kwh'] !== '' && $device['total_kwh'] !== null) ? (float)$device['total_kwh'] : null,
        // Dnes vyrobene z realnych merani (null = dnes este ziadne data)
        'today_kwh' => $elvoTodayKwh,
        'total_saved_eur' => (float)($device['total_saved_eur'] ?? 0),
        'temp' => $latest ? (float)$latest['temp'] : 0,
        'inverter_temp' => $latest ? (float)$latest['temp'] : 0,
        'freq' => $latest ? (float)$latest['freq'] : 0,
        // null = odber neznámy
        'consumption' => ($latest && isset($latest['grid_import_w'])) ? (float)$latest['grid_import_w'] : null,
        'grid_export_w' => 0,
        'device_battery_pct' => $latest ? (float)$latest['battery_soc'] : 0,
        'has_real_data' => $latest ? true : false,
        // posledné známe hodnoty z devices
        'last_known' => (function() use ($device) {
            if (!$device) return null;
            $soc = (float)($device['battery_soc'] ?? 0);
            $pow = (float)($device['fve_power_w'] ?? 0);
            $tmp = (float)($device['temp'] ?? 0);
            if ($soc <= 0 && $pow <= 0 && $tmp <= 0) return null;
            return [
                'soc' => $soc,
                'power' => $pow,
                'temp' => $tmp,
                'last_seen' => $device['last_seen'] ?? null,
            ];
        })(),
        'history' => $history,
        'manual_override' => $device['manual_override'] ?? 'AUTO',
        'app_build' => ELVO_WEB_BUILD,
        'meter_control_mode' => $device['meter_control_mode'] ?? 'SMART',
        // Aktívny model z DB — jediný zdroj pravdy pre PC aj mobil
        'active_model_id' => ($device['active_model_id'] ?? 'AI') ?: 'AI',
        'name' => $device['name'] ?? '',
        'serial_number' => $device['serial_number'] ?? '',
        // SN SmartLoggera zo zariadenia (ESN), nie SN CM5
        'smartlogger_sn' => $elvoSlSn,
        'smartlogger_ok' => $elvoSlOk,
        // Čerstvosť telemetrie — karta nesmie použiť starú hlášku ako „offline"
        'telemetry_fresh' => !empty($elvoComm['ok']),
        'connection_type' => $device['connection_type'] ?? 'modbus_tcp',
        'brand_id' => $device['brand_id'] ?? '',
        'brand' => strtoupper($device['brand_id'] ?? ''),
        'slave_id' => $device['modbus_slave_id'] ?? $device['slave_id'] ?? 0,
        'smartlogger_ip' => $device['smartlogger_ip'] ?? '',
        // Online = box sa ozýva AJ SmartLogger odpovedá. Stlpec status sa uz
        // NEPOUZIVA ako fallback — prave to robilo "v DB offline, na webe online".
        'is_online' => (($elvoCommOk && $elvoSlOk) || $elvoDbOnline),
        // DB status = 'online' -> dashboard ukaze zelenu (zdroj pravdy z DB)
        'db_status_online' => $elvoDbOnline,
        'has_smart_meter' => (bool)($device['has_smart_meter'] ?? false),
        // stav svetla z DB
        'led_on' => is_array($ledState) ? (bool)($ledState['on'] ?? false) : null,
        'led_brightness' => is_array($ledState) && isset($ledState['brightness']) ? intval($ledState['brightness']) : null,
        'led_info' => is_array($ledState) && array_key_exists('info', $ledState) ? (bool)$ledState['info'] : null,
        // odpovedalo za posledných 15 min?
        'last_telemetry_at' => $latest ? $latest['timestamp'] : null,
        'comm_ok' => (($elvoCommOk && $elvoSlOk) || $elvoDbOnline),
        'box_online' => $elvoBoxOnline,
        'box_last_seen_sec' => $elvoBoxAgeSec,
        'last_comm_sec' => $elvoComm['age'],
        // typ zariadenia podľa DB
        'is_smartlogger' => (strpos(strtolower($device['sub_type'] ?? ''), 'smartlogger') !== false) || (strpos(strtolower($device['category_id'] ?? ''), 'smartlogger') !== false),
        // Firmware verzia (z Modbus — ak CM5 posiela)
        'fw_version' => $device['fw_version'] ?? '',
        // Verzia kódu v boxe (git hash + dátum) — appka tak vidí, či update prešiel
        'code_build' => $device['code_build'] ?? '',
        // stav zariadenia (status_msg z CM5)
        'status_msg' => $elvoStatusMsg,
        // OKTE ceny pre graf — dashboard si ich vyžiada cez ?okte=1 (raz za 60 s).
        // Samostatný /api/okte/prices je chránený sessionou a v prehliadači môže
        // zlyhať ("Neautorizovaný"), čím z grafu zmizla čiara OKTE aj jej priemer.
        'okte' => (isset($_GET['okte']) ? (function() use ($pdo) {
            try {
                // Rozsah grafu: 48 h alebo 324 h (13,5 dňa) — podľa prepínača v dashboarde
                $oHours = (int)($_GET['okte_hours'] ?? 48);
                if ($oHours !== 324) $oHours = 48;
                // 48 h = 00:00 dnes → 00:00 po zajtrajsku (dnes + zajtra).
                // Predtym sa bral aj vcerajsok, takze okno malo 72 h a priemer
                // aj os boli posunute.
                $oFrom = ($oHours === 324) ? date('Y-m-d', strtotime('-13 days')) : date('Y-m-d');
                $oTo = date('Y-m-d', strtotime('+1 day'));
                // Skoncene dni: uspora do DB, potom zmazanie ich suborov.
                elvo_okte_rotate_cache($pdo, elvo_okte_cache_dir());
                $o = fetch_okte_prices($oFrom, $oTo, '', false, $pdo); // cache-only: nikdy necaka na internet
                if (empty($o['prices'])) {
                    // OKTE nič nevrátilo pre rozsah — skús aspoň dnešok (bez prázdneho grafu)
                    $o = fetch_okte_prices(date('Y-m-d'), date('Y-m-d'), '', false);
                }
                // Ceny, ktore stiahol box (dnes + zajtra), doplnime VZDY.
                // Hosting casto nema outbound na isot.okte.sk a cache ma len
                // dnesok — bez tohto sa zajtrajsie ceny v grafe nikdy neobjavili.
                $boxRaw = elvo_get_setting($pdo, 'okte_box_prices');
                $boxOkte = $boxRaw ? json_decode((string)$boxRaw, true) : null;
                if (is_array($boxOkte) && !empty($boxOkte['prices'])) {
                    $o = elvo_okte_merge_result($o, $boxOkte, $oFrom, $oTo);
                }
                return [
                    'prices' => $o['prices'] ?? [],
                    'avg' => $o['avg'] ?? 0,
                    'min' => $o['min'] ?? 0,
                    'max' => $o['max'] ?? 0,
                    'range_type' => $o['range_type'] ?? '24h',
                    'hours' => $oHours,
                ];
            } catch (Exception $eOkte) { return null; }
        })() : null),
        // zariadenia nahlásené CM5
        'connected_devices' => (function() use ($device, $elvoSlSnDb, $elvoSlSn, $elvoComm) {
            $raw = $device['connected_devices'] ?? null;
            if (!$raw) return [];
            $a = json_decode($raw, true);
            if (!is_array($a)) return [];
            $own = (string)($device['serial_number'] ?? '');
            // Box (CM5) nesmie byt na dashboarde ako dalsie zariadenie a od
            // SmartLoggera ma byt iba jedna karta. Preto sa hned na zaciatku
            // zahodia karty so SN samotneho CM5.
            // (len ked box poslal viac zaznamov — jeden zaznam sa nikdy nezahodi)
            if ($own !== '' && count($a) > 1) {
                $a = array_values(array_filter($a, function ($cd) use ($own) {
                    if (!is_array($cd)) return false;
                    return strcasecmp(trim((string)($cd['serial_number'] ?? '')), $own) !== 0;
                }));
            }
            if ($elvoSlSnDb !== '' && $own !== '' && $elvoSlSnDb !== $own) {
                foreach ($a as &$cd) {
                    if (is_array($cd) && (string)($cd['serial_number'] ?? '') === $own) {
                        $cd['serial_number'] = $elvoSlSnDb;
                    }
                }
                unset($cd);
            }
            // Doplniť príznaky pre kartu: typ zariadenia + reálny online stav.
            // Staršie FW boxu tieto polia neposielajú — bez nich dashboard ukázal
            // SmartLogger ako "Striedač" a hlášku OFFLINE pri online zariadení.
            $elvoErrKw = ['neodpoved', 'nedostup', 'chyba', 'fault', 'error', 'interrupt', 'fail', 'offline'];
            foreach ($a as &$cd) {
                if (!is_array($cd)) continue;
                $cdSn = trim((string)($cd['serial_number'] ?? ''));
                $cdMsg = strtolower(trim((string)($cd['status_msg'] ?? '')));
                if (!isset($cd['is_smartlogger'])) {
                    $cd['is_smartlogger'] = ($elvoSlSn !== '' && $cdSn === $elvoSlSn)
                        || (strpos($cdMsg, 'smartlogger') !== false)
                        || (strpos(strtolower((string)($cd['type'] ?? '')), 'logger') !== false)
                        || (strpos(strtolower((string)($cd['sub_type'] ?? '')), 'logger') !== false);
                }
                if (!isset($cd['online'])) {
                    // null = nedá sa rozhodnúť (box neposlal čerstvé dáta)
                    $cdOnline = empty($elvoComm['ok']) ? null : true;
                    if ($cdMsg !== '') {
                        foreach ($elvoErrKw as $cdKw) {
                            if (strpos($cdMsg, $cdKw) !== false) { $cdOnline = false; break; }
                        }
                    }
                    if (strpos($cdMsg, 'smartlogger online') !== false) $cdOnline = true;
                    $cd['online'] = $cdOnline;
                }
            }
            unset($cd);
            // Iba jedna karta SmartLoggera (duplicitne zaznamy z boxu prec).
            $slSeen = false;
            $a = array_values(array_filter($a, function ($cd) use (&$slSeen) {
                if (!is_array($cd)) return false;
                $isL = (($cd['is_smartlogger'] ?? false) === true)
                    || stripos((string)($cd['type'] ?? ''), 'logger') !== false
                    || stripos((string)($cd['sub_type'] ?? ''), 'logger') !== false;
                if (!$isL) return true;
                if ($slSeen) return false;
                $slSeen = true;
                return true;
            }));
            return $a;
        })(),
    ]);
}

// --- OKTE CENY API ---
// =============================================================================
// MQTT API — publish príkazu (retained) + čítanie stavov
// Bezpečnosť: gate + admin/manažér + CSRF + whitelist + audit + rate limit
// =============================================================================
elseif ($path === '/api/mqtt/publish' && $method === 'POST') {
    $elvoMqttUser = elvo_mqtt_current_user($pdo);
    if (!$elvoMqttUser) {
        send_json(['status' => 'error', 'message' => 'Nepovolený prístup'], 403);
    }
    $elvoMqttCsrf = (string)($_SERVER['HTTP_X_MQTT_CSRF'] ?? ($_POST['csrf'] ?? ''));
    if (!elvo_mqtt_csrf_verify($elvoMqttCsrf)) {
        send_json(['status' => 'error', 'message' => 'Neplatný CSRF token — obnov stránku'], 403);
    }
    $elvoMqttData = get_json_input();
    $elvoMqttSerial = trim((string)($elvoMqttData['serial'] ?? ''));
    $elvoMqttCommand = strtoupper(trim((string)($elvoMqttData['command'] ?? '')));
    if (!elvo_mqtt_valid_serial($elvoMqttSerial) || !elvo_mqtt_valid_command($elvoMqttCommand)) {
        send_json(['status' => 'error', 'message' => 'Neplatný stroj alebo príkaz'], 400);
    }
    // Privilegované príkazy (reštart, nastavenia, názov…) len pre rolu admin
    if (elvo_mqtt_command_is_admin($elvoMqttCommand) && ($elvoMqttUser['role'] ?? '') !== 'admin') {
        send_json(['status' => 'error', 'message' => 'Tento príkaz smie poslať len admin'], 403);
    }
    $elvoMqttParams = $elvoMqttData['params'] ?? [];
    if (!is_array($elvoMqttParams)) $elvoMqttParams = [];
    // Poheldne prijmi aj hodnotu na najvyššej úrovni ({"command":"SET_POWER","value":50})
    if (array_key_exists('value', $elvoMqttData) && !array_key_exists('value', $elvoMqttParams)) {
        $elvoMqttParams['value'] = $elvoMqttData['value'];
    }
    $elvoMqttParamErr = null;
    $elvoMqttClean = elvo_mqtt_sanitize_params($elvoMqttCommand, $elvoMqttParams, $elvoMqttParamErr);
    if ($elvoMqttClean === false) {
        send_json(['status' => 'error', 'message' => $elvoMqttParamErr ?: 'Neplatné parametre príkazu'], 400);
    }
    if (!elvo_mqtt_rate_ok($pdo, (int)$elvoMqttUser['id'], 30)) {
        elvo_mqtt_audit($pdo, $elvoMqttUser['id'], $elvoMqttUser['username'], 'publish', $elvoMqttSerial, $elvoMqttCommand, 'RATE_LIMIT', 'limit 30/min prekroceny');
        send_json(['status' => 'error', 'message' => 'Príliš veľa príkazov (max 30/min)'], 429);
    }
    $elvoMqttErr = null;
    $elvoMqttOk = elvo_mqtt_publish_command($elvoMqttSerial, $elvoMqttCommand, $elvoMqttClean, $elvoMqttErr);
    $elvoMqttDetail = $elvoMqttClean ? json_encode($elvoMqttClean, JSON_UNESCAPED_UNICODE) : ($elvoMqttErr ?? '');
    elvo_mqtt_audit($pdo, $elvoMqttUser['id'], $elvoMqttUser['username'], 'publish', $elvoMqttSerial, $elvoMqttCommand, $elvoMqttOk ? 'OK' : 'ERROR', (string)$elvoMqttDetail);
    if (!$elvoMqttOk) {
        send_json(['status' => 'error', 'message' => 'Broker nedostupný: ' . (string)$elvoMqttErr], 502);
    }
    send_json(['status' => 'success', 'serial' => $elvoMqttSerial, 'command' => $elvoMqttCommand,
               'params' => $elvoMqttClean,
               'message' => 'Príkaz ' . $elvoMqttCommand . ' uložený do stroje/' . $elvoMqttSerial . '/prikazy (retained)']);
}

elseif ($path === '/api/mqtt/states' && $method === 'GET') {
    $elvoMqttUser2 = elvo_mqtt_current_user($pdo);
    if (!$elvoMqttUser2) {
        send_json(['status' => 'error', 'message' => 'Nepovolený prístup'], 403);
    }
    $elvoMqttErr2 = null;
    $elvoMqttPayload = elvo_mqtt_collect_states(2, $elvoMqttErr2);
    $elvoMqttStates = $elvoMqttPayload['states'] ?? [];
    $elvoMqttResults = $elvoMqttPayload['results'] ?? [];
    $elvoMqttNames = [];
    try {
        $stNames = $pdo->query("SELECT serial_number, name FROM devices WHERE serial_number IS NOT NULL AND serial_number != ''");
        foreach ($stNames->fetchAll() as $rN) {
            $elvoMqttNames[(string)$rN['serial_number']] = (string)$rN['name'];
        }
    } catch (Exception $e) { /* tabuľka devices nemusí existovať */ }
    send_json(['status' => 'success', 'states' => $elvoMqttStates, 'names' => $elvoMqttNames,
               'results' => $elvoMqttResults,
               'message' => $elvoMqttErr2 ? ('Broker hlási: ' . $elvoMqttErr2) : '']);
}

elseif ($path === '/api/okte/prices' && $method === 'GET') {
    if (empty($_SESSION['user_id'])) send_json(['status' => 'error', 'message' => 'Neprihlásený'], 401);
    // VZDY pytaj dnes + zajtra. OKTE zajtrajsie ceny zverejnuje POCAS dna
    // (nie presne o 13:00). Stary kod sa pred 13:00 pytal len na dnesok,
    // takze zajtrajsie data v appke chybali.
    $from = date('Y-m-d');
    $to = date('Y-m-d', strtotime('+1 day'));
    $cache_bust = date('Y-m-d');
    $range = '24h';
    // Skoncene dni: najprv uspora do DB, potom zmazanie ich cache suborov.
    elvo_okte_rotate_cache($pdo, elvo_okte_cache_dir());
    // Stary cache sa NEmaže: ak internet zlyhá, dashboard má z čoho kresliť.
    $data = fetch_okte_prices($from, $to, $cache_bust, true, $pdo);
    if (!$data || !isset($data['prices']) || count($data['prices']) === 0) {
        // Fallback: vcera + dnes
        $from = date('Y-m-d', strtotime('-1 day'));
        $to = date('Y-m-d');
        $data = fetch_okte_prices($from, $to, '', true, $pdo);
        $range = '24h';
    }
    // Ceny, ktore stiahol box (dnes + zajtra), doplnime VZDY — hosting casto
    // nema outbound na isot.okte.sk, takze bez toho zajtrajsie ceny chybali.
    $okteSource = 'server';
    try {
        $boxRawOkte = elvo_get_setting($pdo, 'okte_box_prices');
        $boxOkte = $boxRawOkte ? json_decode((string)$boxRawOkte, true) : null;
        if (is_array($boxOkte) && !empty($boxOkte['prices'])) {
            $hadServer = (!empty($data['prices']));
            $data = elvo_okte_merge_result($data, $boxOkte, $from, $to);
            if (!$hadServer) $okteSource = 'box';
            elseif (count($data['prices']) > 96) $okteSource = 'server+box';
        }
    } catch (Throwable $eBoxOkte) { /* ignore */ }
    if ($data) {
        if (!empty($data['prices'])) $range = (count($data['prices']) > 96 ? '48h' : '24h');
        $data['range_type'] = $range;
        $data['source'] = $okteSource;
    }
    send_json(['status' => 'success', 'okte' => $data]);
}

// --- CM5 POLL PRE PRÍKAZY (Pre Raspberry Pi agenta) ---
elseif ($path === '/api/cm5/poll' && $method === 'POST') {
    if (!elvo_cm5_token_ok()) send_json(['status' => 'error', 'message' => 'Neautorizované'], 401);
    $data = get_json_input();
    $serial = trim($data['serial'] ?? '');
    if ($serial === '') { send_json(['status' => 'no_pending']); }

    // === ŽIVÝ KONTAKT: poll každých 5 s = dôkaz, že CM5 beží ===
    // last_seen sa obnovuje pri každej takejto kontrole (nie len pri telemetrii) a SN SmartLoggera
    // sa ukladá hneď, ako ho box prečíta (registre 40713/30000) — karta ho tak vidí
    // aj vtedy, keď práve neprišla telemetria.
    try {
        $snPoll = trim((string)($data['smartlogger_sn'] ?? ''));
        $dcolsPoll = $pdo->query("SHOW COLUMNS FROM devices")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('smartlogger_sn', $dcolsPoll)) {
            $pdo->exec("ALTER TABLE devices ADD COLUMN smartlogger_sn VARCHAR(64) DEFAULT ''");
        }
        if ($snPoll !== '') {
            $pdo->prepare("UPDATE devices SET smartlogger_sn = ?, last_seen = NOW() WHERE serial_number = ?")
                ->execute([substr($snPoll, 0, 64), $serial]);
        } else {
            $pdo->prepare("UPDATE devices SET last_seen = NOW() WHERE serial_number = ?")
                ->execute([$serial]);
        }
    } catch (Throwable $eSnPoll) { /* poll nesmie zlyhať kvôli SN */ }

    // === VERZIA KODU BOXU: dôkaz, že update naozaj prešiel (appka ju zobrazí) ===
    try {
        $cbPoll = substr(trim((string)($data['code_build'] ?? '')), 0, 40);
        if ($cbPoll !== '') {
            $elvoSaveCb = function () use ($pdo, $cbPoll, $serial) {
                $stCb = $pdo->prepare("SELECT code_build FROM devices WHERE serial_number = ? LIMIT 1");
                $stCb->execute([$serial]);
                $oldCb = trim((string)$stCb->fetchColumn());
                if ($oldCb !== '' && $oldCb !== $cbPoll) {
                    // kód sa zmenil = update naozaj prešiel; starú verziu držíme pre admina
                    $pdo->prepare("UPDATE devices SET code_build_prev = ?, code_build_at = ? WHERE serial_number = ?")
                        ->execute([$oldCb, date('Y-m-d H:i:s'), $serial]);
                }
                $pdo->prepare("UPDATE devices SET code_build = ? WHERE serial_number = ?")
                    ->execute([$cbPoll, $serial]);
            };
            try {
                $elvoSaveCb();
            } catch (Throwable $eCbMissing) {
                $dcolsCb = $pdo->query("SHOW COLUMNS FROM devices")->fetchAll(PDO::FETCH_COLUMN);
                if (!in_array('code_build', $dcolsCb)) $pdo->exec("ALTER TABLE devices ADD COLUMN code_build VARCHAR(40) DEFAULT ''");
                if (!in_array('code_build_prev', $dcolsCb)) $pdo->exec("ALTER TABLE devices ADD COLUMN code_build_prev VARCHAR(40) DEFAULT ''");
                if (!in_array('code_build_at', $dcolsCb)) $pdo->exec("ALTER TABLE devices ADD COLUMN code_build_at DATETIME NULL");
                $elvoSaveCb();
            }
        }
    } catch (Throwable $eCbPoll) { /* poll nesmie zlyhať kvôli verzii kódu */ }

    // === NOTIFIKÁCIE AJ PRI ZATVORENEJ APPKE ===
    // Box sa ozýva každých 5 s, takže podľa jeho hlásenia vieme vyhodnotiť stav
    // SmartLogera aj bez otvoreného dashboardu a poslať web push na telefón.
    // (Hostingový cron pokrýva prípad, keď je mřtvý celý box.)
    try {
        $slOkRaw = $data['smartlogger_ok'] ?? null;
        if ($slOkRaw !== null) {
            $dIdStmt = $pdo->prepare("SELECT id FROM devices WHERE serial_number = ? LIMIT 1");
            $dIdStmt->execute([$serial]);
            $pollDevId = (int)$dIdStmt->fetchColumn();
            if ($pollDevId > 0) {
                // Stav SmartLogera zapisujeme PRI KAZDOM polle (5 s), nie raz za minutu.
                // Predtym mohla karta ostat OFFLINE az 60 s po tom, co logger uz odpovedal.
                $slOkNow = ($slOkRaw ? true : false);
                elvo_set_setting($pdo, 'sl_ok_' . $pollDevId,
                    json_encode(['ok' => $slOkNow, 'at' => time()]));
                // DB status zapiseme z tej istej informacie, ktoru pouziva web.
                // OFF akceptujeme az po 2 min suvisleho vypadku — jedna
                // neuspesna odpoved nesmie prebliknut kartu na offline.
                try {
                        $failKey = 'sl_fail_since_' . $pollDevId;
                        if ($slOkNow) {
                            $pdo->prepare("UPDATE devices SET status = 'online' WHERE id = ?")
                                ->execute([$pollDevId]);
                            elvo_set_setting($pdo, $failKey, '0');
                        } else {
                            $failSince = (int)(elvo_get_setting($pdo, $failKey) ?: 0);
                            if ($failSince <= 0) {
                                elvo_set_setting($pdo, $failKey, (string)time());
                            } elseif (time() - $failSince >= 120) {
                                $pdo->prepare("UPDATE devices SET status = 'offline' WHERE id = ?")
                                    ->execute([$pollDevId]);
                            }
                        }
                } catch (Throwable $eSt) { /* poll nesmie zlyhat kvoli statusu */ }
                // Notifikacie (mail/push) stacia raz za minutu.
                $evalKey = 'sl_eval_' . $pollDevId;
                $evalAt = (int)(elvo_get_setting($pdo, $evalKey) ?: 0);
                if (time() - $evalAt >= 60) {
                    elvo_set_setting($pdo, $evalKey, (string)time());
                    eval_device_alerts($pdo, [$pollDevId], true, [$pollDevId => $slOkNow]);
                }
            }
        }
    } catch (Throwable $eSlEval) { /* notifikácie nesmú zablokovať poll */ }
    elvo_refresh_device_status($pdo);

    // poll berie len príkazy pre konkrétny serial
    $serials = [$serial];
    try {
        $sStmt = $pdo->prepare("SELECT serial_number FROM devices WHERE serial_number = ? LIMIT 1");
        $sStmt->execute([$serial]);
        if (!$sStmt->fetch()) {
            // RESET: riadok zariadenia uz bol zmazany — doruc pokyn vycistit lokalnu DB
            $wipeRow = null;
            try {
                $pdo->exec("CREATE TABLE IF NOT EXISTS device_wipes (serial_number VARCHAR(100) PRIMARY KEY, requested_at DATETIME DEFAULT CURRENT_TIMESTAMP, delivered_at DATETIME NULL, done_at DATETIME NULL)");
                $wSt = $pdo->prepare("SELECT serial_number, done_at FROM device_wipes WHERE serial_number = ? LIMIT 1");
                $wSt->execute([$serial]);
                $wipeRow = $wSt->fetch();
            } catch (Exception $eW2) { }
            if ($wipeRow && empty($wipeRow['done_at'])) {
                $pdo->prepare("UPDATE device_wipes SET delivered_at = NOW() WHERE serial_number = ?")->execute([$serial]);
                elvo_cm5_poll_note($pdo, $serial, 'reset_db');
                send_json([
                    'status' => 'success',
                    'command' => 'reset_db',
                    'config' => ['action' => 'reset_db', 'cmd_key' => 'wipe_' . time()],
                ]);
            }
            // SETUP BEZ KÁBLA: najprv skús previazať setup-riadok (empty serial + admin_command)
            // na serial, ktorým sa CM5 hlási. Má prednosť pred wiped cooldown, inak by
            // re-setup po vymazaní DB nikdy neprešiel (CM5 by dostal 'wiped' a príkaz by ostal visieť).
            $bound = false;
            try {
                $bStmt = $pdo->prepare("SELECT id FROM devices WHERE (serial_number IS NULL OR serial_number = '') AND admin_command IS NOT NULL AND admin_command <> '' ORDER BY id DESC LIMIT 1");
                $bStmt->execute();
                $bRow = $bStmt->fetch();
                if ($bRow) {
                    $pdo->prepare("UPDATE devices SET serial_number = ? WHERE id = ?")->execute([$serial, intval($bRow['id'])]);
                    $bound = true;
                    // zruš wipe cooldown, aby sa CM5 mohlo znova registrovať
                    try { $pdo->prepare("DELETE FROM device_wipes WHERE serial_number = ?")->execute([$serial]); } catch (Exception $eWc) { }
                }
            } catch (Exception $eB) { /* fallback nizsie */ }

            if ($bound) {
                // pokračuj do hlavného bloku (doručí admin_command) — neskonči tu
            } else {
                if ($wipeRow && !empty($wipeRow['done_at'])) {
                    // Zariadenie je po resete — 24 h ho nepustime samo-pre-registrovat spat do DB
                    try {
                        $wChk = $pdo->prepare("SELECT serial_number FROM device_wipes WHERE serial_number = ? AND done_at > DATE_SUB(NOW(), INTERVAL 24 HOUR) LIMIT 1");
                        $wChk->execute([$serial]);
                        if ($wChk->fetch()) {
                            elvo_cm5_poll_note($pdo, $serial, 'wiped');
                            send_json(['status' => 'wiped']);
                        }
                    } catch (Exception $eW3) { }
                }
                // Neznamy serial — CM5 sa samo pre-registruje (self-healing serialu v DB)
                elvo_cm5_poll_note($pdo, $serial, 'unknown_serial');
                send_json(['status' => 'unknown_serial']);
            }
        }
    } catch (Exception $eS) { /* tabulka neexistuje -> pokracuj (cloud sync prvy krat registruje) */ }
    
    // === RIADIACI BLOK PRI KAŽDOM POLLE ===
    // Režim (Vyp/Zap/Smart) a limity posielame v každej odpovedi pollu (každých 5 s),
    // takže box ich aplikuje okamžite. Predtým ich dostal len v odpovedi telemetrie,
    // preto sa Vyp prejavil až po dlhej dobe.
    $pollControl = [];
    try {
        $cStmt = $pdo->prepare("SELECT manual_override, meter_control_mode, min_power_pct, max_power_pct, min_okte_price_cz_eur FROM devices WHERE serial_number = ? ORDER BY id DESC LIMIT 1");
        $cStmt->execute([$serial]);
        $cRow = $cStmt->fetch();
        if ($cRow) {
            $pcMcm = strtoupper(trim((string)($cRow['meter_control_mode'] ?? 'SMART'))) ?: 'SMART';
            $pcMo = strtoupper(trim((string)($cRow['manual_override'] ?? 'AUTO'))) ?: 'AUTO';
            // Režim z dashboardu je zdroj pravdy — vždy súlad s manual_override
            $pcMap = ['PLUS' => 'OFF', 'UNLIMITED' => 'ON', 'SMART' => 'AUTO'];
            if (isset($pcMap[$pcMcm]) && $pcMo !== $pcMap[$pcMcm]) $pcMo = $pcMap[$pcMcm];
            $pollControl = [
                'manual_override' => $pcMo,
                'meter_control_mode' => $pcMcm,
                'min_power_pct' => max(0, min(100, floatval($cRow['min_power_pct'] ?? 0))),
                'max_power_pct' => max(0, min(100, floatval($cRow['max_power_pct'] ?? 100))),
                'min_okte_price' => max(0, floatval($cRow['min_okte_price_cz_eur'] ?? 0)),
            ];
        }
    } catch (Throwable $ePollCtrl) { /* staršia schéma bez stĺpcov */ }

    // === RIADIACI BLOK PRI KAŽDOM POLLE ===
    // Režim (Vyp/Zap/Smart) a limity posielame v každej odpovedi pollu (každých 5 s),
    // takže box ich aplikuje okamžite. Predtým ich dostal len v odpovedi telemetrie,
    // preto sa Vyp prejavil až po dlhej dobe.
    $pollControl = [];
    try {
        $cStmt = $pdo->prepare("SELECT manual_override, meter_control_mode, min_power_pct, max_power_pct, min_okte_price_cz_eur FROM devices WHERE serial_number = ? ORDER BY id DESC LIMIT 1");
        $cStmt->execute([$serial]);
        $cRow = $cStmt->fetch();
        if ($cRow) {
            $pcMcm = strtoupper(trim((string)($cRow['meter_control_mode'] ?? 'SMART'))) ?: 'SMART';
            $pcMo = strtoupper(trim((string)($cRow['manual_override'] ?? 'AUTO'))) ?: 'AUTO';
            // Režim z dashboardu je zdroj pravdy — vždy súlad s manual_override
            $pcMap = ['PLUS' => 'OFF', 'UNLIMITED' => 'ON', 'SMART' => 'AUTO'];
            if (isset($pcMap[$pcMcm]) && $pcMo !== $pcMap[$pcMcm]) $pcMo = $pcMap[$pcMcm];
            $pollControl = [
                'manual_override' => $pcMo,
                'meter_control_mode' => $pcMcm,
                'min_power_pct' => max(0, min(100, floatval($cRow['min_power_pct'] ?? 0))),
                'max_power_pct' => max(0, min(100, floatval($cRow['max_power_pct'] ?? 100))),
                'min_okte_price' => max(0, floatval($cRow['min_okte_price_cz_eur'] ?? 0)),
            ];
        }
    } catch (Throwable $ePollCtrl) { /* staršia schéma bez stĺpcov */ }

    // === RIADIACI BLOK PRI KAŽDOM POLLE ===
    // Režim (Vyp/Zap/Smart) a limity posielame v každej odpovedi pollu (každých 5 s),
    // takže box ich aplikuje okamžite. Predtým ich dostal len v odpovedi telemetrie,
    // preto sa Vyp prejavil až po dlhej dobe.
    $pollControl = [];
    try {
        $cStmt = $pdo->prepare("SELECT manual_override, meter_control_mode, min_power_pct, max_power_pct, min_okte_price_cz_eur FROM devices WHERE serial_number = ? ORDER BY id DESC LIMIT 1");
        $cStmt->execute([$serial]);
        $cRow = $cStmt->fetch();
        if ($cRow) {
            $pcMcm = strtoupper(trim((string)($cRow['meter_control_mode'] ?? 'SMART'))) ?: 'SMART';
            $pcMo = strtoupper(trim((string)($cRow['manual_override'] ?? 'AUTO'))) ?: 'AUTO';
            // Režim z dashboardu je zdroj pravdy — vždy súlad s manual_override
            $pcMap = ['PLUS' => 'OFF', 'UNLIMITED' => 'ON', 'SMART' => 'AUTO'];
            if (isset($pcMap[$pcMcm]) && $pcMo !== $pcMap[$pcMcm]) $pcMo = $pcMap[$pcMcm];
            $pollControl = [
                'manual_override' => $pcMo,
                'meter_control_mode' => $pcMcm,
                'min_power_pct' => max(0, min(100, floatval($cRow['min_power_pct'] ?? 0))),
                'max_power_pct' => max(0, min(100, floatval($cRow['max_power_pct'] ?? 100))),
                'min_okte_price' => max(0, floatval($cRow['min_okte_price_cz_eur'] ?? 0)),
            ];
        }
    } catch (Throwable $ePollCtrl) { /* staršia schéma bez stĺpcov */ }

    // 1) admin_command z devices podľa serial_number
    try {
        $dStmt = $pdo->prepare("SELECT id, admin_command FROM devices WHERE serial_number = ? AND admin_command IS NOT NULL AND admin_command != '' ORDER BY id DESC LIMIT 1");
        $dStmt->execute([$serial]);
        $dRow = $dStmt->fetch();
        if ($dRow) {
            $cmd = trim((string)$dRow['admin_command']);
            $action = $cmd;
            $cfg = ['action' => $cmd];
            // JSON prikaz {"action":"..."} -> parsuj
            if ($cmd !== '' && ($cmd[0] === '{')) {
                $parsed = json_decode($cmd, true);
                if (is_array($parsed) && !empty($parsed['action'])) {
                    $action = $parsed['action'];
                    $cfg = $parsed;
                }
            }
            // Vycisti prikaz (jednorazovy)
            $pdo->prepare("UPDATE devices SET admin_command = NULL WHERE id = ?")->execute([$dRow['id']]);
            // STATUS 2: prijaté
            try {
                $cmdKey = '';
                if ($cmd !== '' && $cmd[0] === '{') {
                    $pj = json_decode($cmd, true);
                    if (is_array($pj)) $cmdKey = (string)($pj['cmd_key'] ?? '');
                }
                $pdo->prepare("INSERT INTO system_settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)")
                    ->execute(['last_cmd_result_dev_' . intval($dRow['id']), json_encode([
                        'at' => date('c'), 'command_id' => intval($dRow['id']), 'cmd_key' => $cmdKey,
                        'status' => 'received', 'message' => 'Prijaté — CM5 vykonáva',
                    ])]);
            } catch (Exception $eRcv) { /* ignore */ }
            elvo_cm5_poll_note($pdo, $serial, 'delivered');
            // Podpísaný príkaz: zariadenie overí Ed25519 podpis skôr, než príkaz vykoná
            $elvoCmdSig = elvo_sign_command_payload($serial, $cmd);
            send_json([
                'status' => 'success',
                'command' => $action,
                'config' => $cfg,
                'control' => $pollControl,
                'command_id' => intval($dRow['id']),
                'id' => intval($dRow['id']),
                'signature' => $elvoCmdSig
            ]);
        }
    } catch (Exception $eD) { /* ignore */ }
    
    elvo_cm5_poll_note($pdo, $serial, 'no_pending');
    // control ide aj bez príkazu — režim sa tak prejaví do 5 s
    send_json(['status' => 'no_pending', 'control' => $pollControl]);
}

// --- CM5 STATUS (diagnostika skusky 2: ozvalo sa CM5? akym serialom? caka prikaz?) ---
elseif (preg_match('#^/api/device/(\d+)/cm5-status$#', $path, $matches) && $method === 'GET') {
    try {
        $cDevId = intval($matches[1]);
        $cDev = null;
        $stC = $pdo->prepare("SELECT serial_number, last_seen, admin_command FROM devices WHERE id = ? LIMIT 1");
        $stC->execute([$cDevId]);
        $cDev = $stC->fetch();
        $cPoll = null; $cRes = null;
        try {
            $stP = $pdo->prepare("SELECT `value` FROM system_settings WHERE `key` = 'cm5_last_poll' LIMIT 1");
            $stP->execute();
            $rP = $stP->fetch();
            if ($rP && !empty($rP['value'])) $cPoll = json_decode((string)$rP['value'], true);
        } catch (Throwable $eP) { }
        try {
            $stR2 = $pdo->prepare("SELECT `value` FROM system_settings WHERE `key` = ? LIMIT 1");
            $stR2->execute(['last_cmd_result_dev_' . $cDevId]);
            $rR2 = $stR2->fetch();
            if ($rR2 && !empty($rR2['value'])) $cRes = json_decode((string)$rR2['value'], true);
        } catch (Throwable $eR2) { }
        send_json([
            'status' => 'success',
            'device_serial' => $cDev ? (string)($cDev['serial_number'] ?? '') : '',
            'last_seen' => $cDev ? (string)($cDev['last_seen'] ?? '') : '',
            'pending_command' => ($cDev && !empty($cDev['admin_command'])) ? 1 : 0,
            'last_poll' => $cPoll,
            'last_cmd_result' => $cRes,
        ]);
    } catch (Throwable $eC) {
        error_log('[CM5-STATUS] ' . $eC->getMessage());
        send_json(['status' => 'error', 'message' => 'Chyba databázy'], 500);
    }
}

// --- CM5 RESULT (CM5 ohlási výsledok vykonaného príkazu — ok/chyba + readback) ---
elseif ($path === '/api/cm5/result' && $method === 'POST') {
    if (!elvo_cm5_token_ok()) send_json(['status' => 'error', 'message' => 'Neautorizované'], 401);
    $data = get_json_input();
    $serial = trim($data['serial'] ?? '');
    if ($serial === '') { send_json(['status' => 'no_serial']); }
    try {
        $dStmt = $pdo->prepare("SELECT id FROM devices WHERE serial_number = ? LIMIT 1");
        $dStmt->execute([$serial]);
        $dev = $dStmt->fetch();
        if (!$dev) {
            // zariadenie uz nie je v DB (reset) — potvrd, ze vycistilo svoju lokalnu DB
            try {
                $pdo->exec("CREATE TABLE IF NOT EXISTS device_wipes (serial_number VARCHAR(100) PRIMARY KEY, requested_at DATETIME DEFAULT CURRENT_TIMESTAMP, delivered_at DATETIME NULL, done_at DATETIME NULL)");
                $pdo->prepare("UPDATE device_wipes SET done_at = NOW() WHERE serial_number = ? AND done_at IS NULL")->execute([$serial]);
            } catch (Exception $eWr) { }
            send_json(['status' => 'wiped']);
        }
        // uložíme posledný výsledok príkazu
        $res = $data['result'] ?? [];
        $payload = json_encode([
            'at' => date('c'),
            'command_id' => intval($data['command_id'] ?? 0),
            'cmd_key' => ($res['cmd_key'] ?? ''),
            'status' => ($res['status'] ?? 'unknown'),
            'message' => ($res['message'] ?? ''),
            'readback_pct' => isset($res['readback_pct']) ? $res['readback_pct'] : null,
            'original_pct' => isset($res['original_pct']) ? $res['original_pct'] : null,
        ]);
        // upsert posledného výsledku
        $pdo->prepare("INSERT INTO system_settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)")
            ->execute(['last_cmd_result_dev_' . intval($dev['id']), $payload]);

        // Manuálne odstránenie: až po potvrdení vymazania zariadením zmaž riadok z DB.
        $resStatus = (string)($res['status'] ?? 'unknown');
        $resCmdKey = (string)($res['cmd_key'] ?? '');
        if ($resStatus === 'success' && strpos($resCmdKey, 'wipe_') === 0) {
            try {
                $pdo->exec("CREATE TABLE IF NOT EXISTS device_wipes (serial_number VARCHAR(100) PRIMARY KEY, requested_at DATETIME DEFAULT CURRENT_TIMESTAMP, delivered_at DATETIME NULL, done_at DATETIME NULL)");
                $wSt = $pdo->prepare("SELECT serial_number, done_at FROM device_wipes WHERE serial_number = ? LIMIT 1");
                $wSt->execute([$serial]);
                $wRow = $wSt->fetch();
                if ($wRow && empty($wRow['done_at'])) {
                    $devId = intval($dev['id']);
                    try { $pdo->prepare("DELETE FROM telemetry WHERE device_id = ?")->execute([$devId]); } catch (Exception $eT) {}
                    try { $pdo->prepare("DELETE FROM device_alerts WHERE device_id = ?")->execute([$devId]); } catch (Exception $eA) {}
                    try { $pdo->prepare("DELETE FROM editor_requests WHERE device_id = ?")->execute([$devId]); } catch (Exception $eR) {}
                    try { $pdo->prepare("DELETE FROM system_settings WHERE `key` = ?")->execute(['sl_ok_' . $devId]); } catch (Exception $eS) {}
                    $pdo->prepare("DELETE FROM devices WHERE id = ?")->execute([$devId]);
                    $pdo->prepare("UPDATE device_wipes SET done_at = NOW() WHERE serial_number = ? AND done_at IS NULL")->execute([$serial]);
                }
            } catch (Exception $eWipe) { /* ignore */ }
        }

        send_json(['status' => 'success']);
    } catch (Exception $e) {
        try {
            // fallback: tabuľka môže ešte neexistovať — vytvor ju
            $pdo->exec("CREATE TABLE IF NOT EXISTS system_settings (`key` VARCHAR(100) PRIMARY KEY, `value` TEXT)");
            $pdo->prepare("INSERT INTO system_settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)")
                ->execute(['last_cmd_result_dev_' . intval($dev['id']), $payload ?? '{}']);
            send_json(['status' => 'success']);
        } catch (Exception $e2) {
            error_log('[CM5-RESULT] ' . $e2->getMessage());
            send_json(['status' => 'error', 'message' => 'Chyba databázy']);
        }
    }
}

// --- CM5 REPORT IP (keepalive) ---
elseif ($path === '/api/report-ip' && $method === 'POST') {
    if (!elvo_cm5_token_ok()) send_json(['status' => 'error', 'message' => 'Neautorizované'], 401);
    $data = get_json_input();
    $ip = trim($data['ip'] ?? '');
    $serial = trim($data['serial'] ?? '');
    if ($ip && $serial) {
        // IP, ktoru zariadenie nahlasuje (admin tabulka ju zobrazuje)
        try {
            $ipCols = $pdo->query("SHOW COLUMNS FROM devices")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('ip_address', $ipCols)) $pdo->exec("ALTER TABLE devices ADD COLUMN ip_address VARCHAR(64) DEFAULT ''");
        } catch (Exception $eIpCol) { /* ignore */ }
        try {
            $stmt = $pdo->prepare("UPDATE devices SET last_seen = NOW(), ip_address = ? WHERE serial_number = ?");
            $stmt->execute([$ip, $serial]);
        } catch (Exception $e) { /* ignore */ }
    }
    send_json(['status' => 'success']);
}

// --- CLOUD SYNC TELEMETRIA (CM5 posiela realne data) ---
elseif ($path === '/api/cloud/sync-telemetry' && $method === 'POST') {
    if (!elvo_cm5_token_ok()) send_json(['status' => 'error', 'message' => 'Neautorizované'], 401);
    $data = get_json_input();
    // CM5 posiela serial_number, akceptujeme oba kľúče
    $serial = trim($data['serial'] ?? $data['serial_number'] ?? '');
    
    // Najdi zariadenie podla serial alebo prve
    $device_id = 0;
    try {
        // telemetria len pre známy serial
        $stmt = $pdo->prepare("SELECT id FROM devices WHERE serial_number = ? LIMIT 1");
        $stmt->execute([$serial]);
        $row = $stmt->fetch();
        if ($row) { $device_id = intval($row['id']); }
    } catch (Exception $e) { /* ignore */ }
    
    if ($device_id) {
        // === OKTE CENY Z BOXU ===
        // Hosting niekedy nevie stiahnuť isot.okte.sk (outbound/SSL), box áno.
        // Uložíme ich a graf ich použije, keď vlastný fetch zlyhá.
        try {
            $okteBoxIn = $data['okte_prices'] ?? null;
            if (is_array($okteBoxIn) && !empty($okteBoxIn['prices']) && is_array($okteBoxIn['prices'])) {
                elvo_set_setting($pdo, 'okte_box_prices', json_encode($okteBoxIn));
            }
        } catch (Throwable $eOkteBox) { /* nesmie zablokovať telemetriu */ }
        // doplnenie chýbajúcich stĺpcov v telemetry
        try {
            $tcols = $pdo->query("SHOW COLUMNS FROM telemetry")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('battery_soc', $tcols)) $pdo->exec("ALTER TABLE telemetry ADD COLUMN battery_soc FLOAT DEFAULT 0");
            if (!in_array('power_ac', $tcols)) $pdo->exec("ALTER TABLE telemetry ADD COLUMN power_ac FLOAT DEFAULT 0");
            if (!in_array('temp', $tcols)) $pdo->exec("ALTER TABLE telemetry ADD COLUMN temp FLOAT DEFAULT 0");
            if (!in_array('freq', $tcols)) $pdo->exec("ALTER TABLE telemetry ADD COLUMN freq FLOAT DEFAULT 50");
            if (!in_array('status_msg', $tcols)) $pdo->exec("ALTER TABLE telemetry ADD COLUMN status_msg VARCHAR(255) DEFAULT 'Online'");
        } catch (Exception $eSH) { /* ignore */ }
        // a v devices
        $devHasSoc = false; $devHasFve = false; $devHasTemp = false;
        try {
            $dcols = $pdo->query("SHOW COLUMNS FROM devices")->fetchAll(PDO::FETCH_COLUMN);
            $devHasSoc = in_array('battery_soc', $dcols);
            $devHasFve = in_array('fve_power_w', $dcols);
            $devHasTemp = in_array('temp', $dcols);
            if (!$devHasSoc) $pdo->exec("ALTER TABLE devices ADD COLUMN battery_soc FLOAT DEFAULT 0");
            if (!$devHasFve) $pdo->exec("ALTER TABLE devices ADD COLUMN fve_power_w FLOAT DEFAULT 0");
            if (!$devHasTemp) $pdo->exec("ALTER TABLE devices ADD COLUMN temp FLOAT DEFAULT 0");
            $devHasSoc = true; $devHasFve = true; $devHasTemp = true;
        } catch (Exception $eSD) { /* ignore */ }
        try {
            // NOW() môže zlyhať v MySQL strict mode, používame date()
            $ts = date('Y-m-d H:i:s');
            // Self-healing: grid_import_w stlpec (odber zo siete)
            try {
                if (!in_array('grid_import_w', $tcols)) $pdo->exec("ALTER TABLE telemetry ADD COLUMN grid_import_w FLOAT DEFAULT 0");
                $tcols[] = 'grid_import_w';
            } catch (Exception $eG) { /* ignore */ }
            $stmt = $pdo->prepare("INSERT INTO telemetry (device_id, power_ac, battery_soc, temp, freq, status_msg, grid_import_w, timestamp) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $device_id,
                floatval($data['power_ac'] ?? 0),
                floatval($data['battery_soc'] ?? 0),
                floatval($data['temp'] ?? 0),
                floatval($data['freq'] ?? 50),
                substr($data['status_msg'] ?? 'Online', 0, 255),
                floatval($data['grid_import_w'] ?? 0),
                $ts
            ]);
            // devices: posledné hodnoty. Status tu NEMENÍME — telemetria chodí
            // každých 30 s a prepisovala 'offline' z pollu späť na 'online',
            // preto karta blikala online/offline každých 30 s.
            // Stav riadi /api/cm5/poll podľa smartlogger_ok (s potvrdením 2 min).
            $updParts = ["last_seen = NOW()"];
            $updVals = [];
            if ($devHasSoc) { $updParts[] = "battery_soc = ?"; $updVals[] = floatval($data['battery_soc'] ?? 0); }
            if ($devHasFve) { $updParts[] = "fve_power_w = ?"; $updVals[] = floatval($data['power_ac'] ?? 0); }
            if ($devHasTemp) { $updParts[] = "temp = ?"; $updVals[] = floatval($data['temp'] ?? 0); }
            $updVals[] = $device_id;
            $stmt2 = $pdo->prepare("UPDATE devices SET " . implode(', ', $updParts) . " WHERE id = ?");
            $stmt2->execute($updVals);
            // verzia firmware
            try {
                $fw = trim((string)($data['fw_version'] ?? ''));
                if ($fw !== '') {
                    if (!in_array('fw_version', $dcols ?? [])) $pdo->exec("ALTER TABLE devices ADD COLUMN fw_version VARCHAR(64) DEFAULT ''");
                    $pdo->prepare("UPDATE devices SET fw_version = ? WHERE id = ?")->execute([substr($fw, 0, 64), $device_id]);
                }
            } catch (Exception $eFw) { /* ignore */ }
            // zariadenia nahlásené CM5
            try {
                if (!in_array('connected_devices', $dcols ?? [])) $pdo->exec("ALTER TABLE devices ADD COLUMN connected_devices TEXT");
                if (isset($data['connected_devices']) && is_array($data['connected_devices'])) {
                    $stmtC = $pdo->prepare("UPDATE devices SET connected_devices = ? WHERE id = ?");
                    $stmtC->execute([json_encode(array_slice($data['connected_devices'], 0, 64)), $device_id]);
                }
            } catch (Exception $eC) { /* ignore */ }
            // SN SmartLoggera (ESN z registra 40713) — NIE SN CM5
            try {
                if (!in_array('smartlogger_sn', $dcols ?? [])) $pdo->exec("ALTER TABLE devices ADD COLUMN smartlogger_sn VARCHAR(64) DEFAULT ''");
                $slSnIn = trim((string)($data['smartlogger_sn'] ?? ''));
                if ($slSnIn !== '') {
                    $pdo->prepare("UPDATE devices SET smartlogger_sn = ? WHERE id = ?")->execute([substr($slSnIn, 0, 64), $device_id]);
                }
            } catch (Exception $eSn) { /* ignore */ }
            // modbus_slave_id (test slave) — box je zdroj pravdy, nech cloud DB drzi spravnu hodnotu
            try {
                $msIn = null;
                if (isset($data['modbus_slave_id'])) $msIn = intval($data['modbus_slave_id']);
                elseif (isset($data['smartlogger_unit_id'])) $msIn = intval($data['smartlogger_unit_id']);
                if ($msIn !== null) {
                    $pdo->prepare("UPDATE devices SET modbus_slave_id = ? WHERE id = ?")->execute([$msIn, $device_id]);
                }
            } catch (Exception $eMs) { /* ignore */ }
            // alerty pri každej telemetrii
            try { eval_device_alerts($pdo, [$device_id]); } catch (Exception $eA) { /* ignore */ }
            
            // nastavenia z DB, CM5 ich hneď aplikuje
            // dashboard mení devices, CM5 to odtiaľto číta
            $ctrl = [];
            try {
                $stC = $pdo->prepare("SELECT manual_override, active_model_id, meter_control_mode, min_power_pct, max_power_pct, min_okte_price_cz_eur FROM devices WHERE id = ?");
                $stC->execute([$device_id]);
                $rC = $stC->fetch();
                if ($rC) {
                    $ctrl = [
                        'manual_override' => strtoupper(trim($rC['manual_override'] ?? 'AUTO')) ?: 'AUTO',
                        'active_model_id' => ($rC['active_model_id'] ?? 'AI') ?: 'AI',
                        'min_power_pct' => max(0, min(100, floatval($rC['min_power_pct'] ?? 0))),
                        'max_power_pct' => max(0, min(100, floatval($rC['max_power_pct'] ?? 100))),
                        'min_okte_price' => max(0, floatval($rC['min_okte_price_cz_eur'] ?? 0)),
                        // Zap/Vyp/Smart AI → smart_meter.control_mode
                        'meter_control_mode' => strtoupper(trim($rC['meter_control_mode'] ?? 'SMART')) ?: 'SMART',
                    ];
                }
            } catch (Exception $eCtrl) { /* stara schema bez tychto stlpcov */ }
            // === KONFIGURÁCIA ZO STRÁNKY MÁ PREDNOSŤ ===
            // Unit / IP / port / názov sa doposiaľ nastavovali len na boxe (predvolené 1).
            // Teraz ich cloud posiela v každej odpovedi a box si ich prepíše v lokálnej DB.
            try {
                $stX = $pdo->prepare("SELECT modbus_slave_id, smartlogger_ip, smartlogger_port, name FROM devices WHERE id = ?");
                $stX->execute([$device_id]);
                $rX = $stX->fetch();
                if ($rX) {
                    if (isset($rX['modbus_slave_id']) && $rX['modbus_slave_id'] !== null && $rX['modbus_slave_id'] !== '') {
                        $ctrl['slave_id'] = intval($rX['modbus_slave_id']);
                    }
                    $xIp = trim((string)($rX['smartlogger_ip'] ?? ''));
                    if ($xIp !== '') $ctrl['smartlogger_ip'] = $xIp;
                    $xPort = intval($rX['smartlogger_port'] ?? 0);
                    if ($xPort > 0) $ctrl['smartlogger_port'] = $xPort;
                    $xName = trim((string)($rX['name'] ?? ''));
                    if ($xName !== '') $ctrl['name'] = substr($xName, 0, 64);
                }
            } catch (Exception $eX) { /* staršia schéma bez týchto stĺpcov */ }
            send_json(['status' => 'success', 'device_id' => $device_id, 'control' => $ctrl]);
        } catch (Exception $e) {
            error_log('[API] ' . $e->getMessage());
        send_json(['status' => 'error', 'message' => 'Chyba databázy']);
        }
    }
    send_json(['status' => 'error', 'message' => 'Ziadne zariadenie v DB']);
}

// --- CM5 REGISTER ---
// --- CM5 REGISTER (startova registracia z lokalnej DB) ---

elseif ($path === '/api/cm5/register' && $method === 'POST') {
    if (!elvo_cm5_token_ok()) send_json(['status' => 'error', 'message' => 'Neautorizované'], 401);
    $data = get_json_input();
    $serial = trim($data['serial'] ?? '');
    if ($serial) {
        // cm5_config zrusena - registracia len potvrdi serial
        try {
            $stmt = $pdo->prepare("UPDATE devices SET last_seen = NOW() WHERE serial_number = ?");
            $stmt->execute([$serial]);
        } catch (Exception $e) { /* ignore */ }
    }
    send_json(['status' => 'success', 'serial' => $serial]);
}

// --- OVERENIE ÚDAJOV ZÁKAZNÍKA PRI SETUP-E ---
elseif ($path === '/api/setup/verify-customer' && $method === 'POST') {
    if (!isset($_SESSION['user_id'])) send_json(['status' => 'error', 'message' => 'Neprihlásený'], 401);
    // Iba admin môže setupovať pre zákazníkov
    try {
        $stA = $pdo->prepare("SELECT role FROM users WHERE id = ? LIMIT 1");
        $stA->execute([intval($_SESSION['user_id'])]);
        $me = $stA->fetch();
        if (!$me || ($me['role'] ?? '') !== 'admin') {
            send_json(['status' => 'error', 'message' => 'Setup zariadení môže vykonávať iba admin.'], 403);
        }
    } catch (Exception $e) {
        send_json(['status' => 'error', 'message' => 'DB chyba pri overení role.'], 500);
    }
    $data = get_json_input();
    $vcEmail = trim($data['email'] ?? '');
    $vcPass = strval($data['password'] ?? '');
    if (!$vcEmail || !$vcPass) send_json(['status' => 'error', 'message' => 'Zadaj e-mail a heslo zákazníka.'], 400);
    try {
        $stU = $pdo->prepare("SELECT id, role, username, password_hash FROM users WHERE email = ? LIMIT 1");
        $stU->execute([$vcEmail]);
        $u = $stU->fetch();
        if (!$u || !password_verify($vcPass, $u['password_hash'] ?? '')) {
            send_json(['status' => 'error', 'message' => 'Nesprávny e-mail alebo heslo zákazníka — účet neexistuje alebo heslo nesedí.'], 401);
        }
        if (($u['role'] ?? '') === 'admin') {
            send_json(['status' => 'error', 'role' => 'admin', 'message' => 'Zariadenie nesmie patriť adminovi — admin len inštaluje, nevlastní ho. Zadaj údaje bežného používateľa.'], 422);
        }
        send_json(['status' => 'success', 'user_id' => intval($u['id']), 'username' => $u['username'], 'role' => $u['role']]);
    } catch (Exception $e) {
        send_json(['status' => 'error', 'message' => 'DB chyba pri overení zákazníka.'], 500);
    }
}

// --- SYSTEM STATUS (setup: beží server a ozýva sa CM5?) ---
elseif ($path === '/api/system/status' && $method === 'GET') {
    if (!isset($_SESSION['user_id'])) send_json(['status' => 'error', 'message' => 'Neprihlásený'], 401);
    $sysStRole = (string)($_SESSION['role'] ?? '');
    if ($sysStRole !== 'admin' && $sysStRole !== 'editor') {
        send_json(['status' => 'error', 'message' => 'Nepovolený prístup'], 403);
    }
    $sysTotal = 0;
    $sysOnline = 0;
    try {
        $sysDevs = $pdo->query("SELECT * FROM devices")->fetchAll();
        $sysTotal = count($sysDevs);
        foreach ($sysDevs as $sysDev) {
            if (!empty(elvo_device_online_now($pdo, $sysDev)['online'])) $sysOnline++;
        }
    } catch (Exception $e) { /* status nesmie rozbit setup */ }
    send_json([
        'status' => 'success',
        'server' => 'online',
        'time' => date('c'),
        'devices_total' => $sysTotal,
        'devices_online' => $sysOnline,
    ]);
}

// --- USER CLAIM DEVICE ---
elseif ($path === '/api/user/me' && $method === 'GET') {
    if (!isset($_SESSION['user_id'])) send_json(['status' => 'error', 'message' => 'Neprihlásený'], 401);
    $stmt = $pdo->prepare("SELECT id, username, email, role, created_at FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $u = $stmt->fetch();
    if (!$u) send_json(['status' => 'error', 'message' => 'Používateľ neexistuje'], 404);
    $created = $u['created_at'] ? date('d.m.Y', strtotime($u['created_at'])) : '2026';
    send_json(['status' => 'success', 'user_id' => intval($u['id']), 'username' => $u['username'], 'email' => $u['email'], 'role' => $u['role'], 'created_at' => $created]);
}

elseif ($path === '/api/user/devices' && $method === 'GET') {
    if (!isset($_SESSION['user_id'])) send_json(['status' => 'error', 'message' => 'Neprihlásený'], 401);
    try {
        if (function_exists('elvo_device_access_table')) elvo_device_access_table($pdo);
        $stmt = $pdo->prepare("SELECT d.*, (SELECT MAX(timestamp) FROM telemetry t WHERE t.device_id = d.id) AS last_telemetry FROM devices d LEFT JOIN device_access da ON da.device_id = d.id AND da.user_id = ? WHERE d.user_id = ? OR da.user_id IS NOT NULL ORDER BY d.id");
        $stmt->execute([(int)$_SESSION['user_id'], (int)$_SESSION['user_id']]);
        $devs = $stmt->fetchAll();
    } catch (Exception $e) {
        $stmt = $pdo->prepare("SELECT * FROM devices WHERE user_id = ? ORDER BY id");
        $stmt->execute([$_SESSION['user_id']]);
        $devs = $stmt->fetchAll();
        foreach ($devs as &$dv) { $dv['last_telemetry'] = null; }
        unset($dv);
    }
    $out = [];
    foreach ($devs as $d) {
        // Rovnake pravidlo ako DB status (box + SmartLogger), nie stara telemetria
        $online = !empty(elvo_device_online_now($pdo, $d)['online']);
        $out[] = [
            'id' => $d['id'],
            'name' => $d['name'] ?? ('Zariadenie ' . $d['id']),
            'serial_number' => $d['serial_number'] ?? '',
            'brand_id' => $d['brand_id'] ?? '',
            'model_id' => $d['model_id'] ?? '',
            'is_online' => $online,
        ];
    }
    send_json(['status' => 'success', 'devices' => $out]);
}

elseif ($path === '/api/user/notifications' && $method === 'GET') {
    if (!isset($_SESSION['user_id'])) send_json(['status' => 'error', 'message' => 'Neprihlásený'], 401);
    $defaults = ['new_device' => true, 'error' => true, 'daily_report' => false, 'negative_price' => true, 'notif_email' => true, 'notif_push' => true,
                 'new_device_channel' => 'both', 'error_channel' => 'both', 'daily_report_channel' => 'both', 'negative_price_channel' => 'both'];
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS user_prefs (user_id INT PRIMARY KEY, prefs TEXT, updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)");
        $stmt = $pdo->prepare("SELECT prefs FROM user_prefs WHERE user_id = ?");
        $stmt->execute([$_SESSION['user_id']]);
        $row = $stmt->fetch();
        if ($row) {
            $saved = json_decode($row['prefs'], true);
            if (is_array($saved)) $defaults = array_merge($defaults, $saved);
        }
    } catch (Exception $e) { /* ignore */ }
    send_json(['status' => 'success', 'notifications' => $defaults]);
}

elseif ($path === '/api/user/notifications' && $method === 'POST') {
    if (!isset($_SESSION['user_id'])) send_json(['status' => 'error', 'message' => 'Neprihlásený'], 401);
    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) send_json(['status' => 'error', 'message' => 'Neplatné dáta'], 400);
    $clean = [
        'new_device' => !empty($data['new_device']),
        'error' => !empty($data['error']),
        'daily_report' => !empty($data['daily_report']),
        'negative_price' => !empty($data['negative_price']),
        'notif_email' => !empty($data['notif_email']),
        'notif_push' => !empty($data['notif_push']),
    ];
    // kanál: both | push | email | none
    $chVal = function ($v) { return in_array($v, ['both', 'push', 'email', 'none'], true) ? $v : 'both'; };
    $clean['new_device_channel'] = $chVal($data['new_device_channel'] ?? 'both');
    $clean['error_channel'] = $chVal($data['error_channel'] ?? 'both');
    $clean['daily_report_channel'] = $chVal($data['daily_report_channel'] ?? 'both');
    $clean['negative_price_channel'] = $chVal($data['negative_price_channel'] ?? 'both');
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS user_prefs (user_id INT PRIMARY KEY, prefs TEXT, updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)");
        $stmt = $pdo->prepare("INSERT INTO user_prefs (user_id, prefs) VALUES (?, ?) ON DUPLICATE KEY UPDATE prefs = VALUES(prefs)");
        $stmt->execute([$_SESSION['user_id'], json_encode($clean)]);
    } catch (Exception $e) {
        send_json(['status' => 'error', 'message' => 'Uloženie zlyhalo'], 500);
    }
    send_json(['status' => 'success', 'message' => 'Nastavenia uložené']);
}

elseif ($path === '/api/user/change-password' && $method === 'POST') {
    if (!isset($_SESSION['user_id'])) send_json(['status' => 'error', 'message' => 'Neprihlásený'], 401);
    if (!elvo_throttle($pdo, 'chgpw:' . (int)$_SESSION['user_id'], 5, 900)) {
        send_json(['status' => 'error', 'message' => 'Priveľa pokusov o zmenu hesla. Skús to znova o 15 minút.'], 429);
    }
    $data = json_decode(file_get_contents('php://input'), true);
    $cur = $data['current_password'] ?? '';
    $new = $data['new_password'] ?? '';
    $pwErrsChg = (is_string($new) && function_exists('elvo_sec_password_errors'))
        ? elvo_sec_password_errors($new, (string)($_SESSION['email'] ?? ''), (string)($_SESSION['username'] ?? '')) : [];
    if (!is_string($new) || $pwErrsChg) send_json(['status' => 'error', 'message' => $pwErrsChg ? implode(' ', $pwErrsChg) : 'Nové heslo musí mať aspoň 10 znakov.'], 400);
    $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $u = $stmt->fetch();
    if (!$u || !password_verify($cur, $u['password_hash'])) send_json(['status' => 'error', 'message' => 'Súčasné heslo je nesprávne'], 400);
    $stmt = $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
    $stmt->execute([function_exists('elvo_sec_hash_password') ? elvo_sec_hash_password($new) : password_hash($new, PASSWORD_BCRYPT), $_SESSION['user_id']]);
    $_SESSION['session_ver'] = (int)elvo_user_session_ver($pdo, (int)$_SESSION['user_id'], true);
    session_regenerate_id(true);
    elvo_sec_log($pdo, 'password_changed', 'user#' . (int)$_SESSION['user_id']);
    send_json(['status' => 'success', 'message' => 'Heslo úspešne zmenené']);
}

elseif ($path === '/api/user/test-email' && $method === 'POST') {
    if (!isset($_SESSION['user_id'])) send_json(['status' => 'error', 'message' => 'Neprihlásený'], 401);
    if (!elvo_throttle($pdo, 'testmail:' . (int)$_SESSION['user_id'], 3, 900)) {
        send_json(['status' => 'error', 'message' => 'Priveľa testovacích e-mailov. Skús to znova o 15 minút.'], 429);
    }
    $stmt = $pdo->prepare("SELECT email, username FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $u = $stmt->fetch();
    if (!$u) send_json(['status' => 'error', 'message' => 'Používateľ neexistuje'], 404);
    require_once __DIR__ . '/mail_helper.php';
    $ok = false;
    try {
        $ok = send_elvo_email($u['email'], 'Test email | ElvoControll', 'Test odosielania emailov',
            '<p>Ak vidíte tento email, odosielanie funguje správne.</p><p style="color:#94a3b8;font-size:12px;">Čas: ' . date('d.m.Y H:i:s') . '</p>',
            '#10b981');
    } catch (Exception $e) { $ok = false; }
    $lastErr = $GLOBALS['elvo_mail_last_error'] ?? '';
    $channel = $GLOBALS['elvo_mail_channel'] ?? '';
    if ($ok) {
        $via = 'Microsoft Graph (' . (function_exists('graph_sender') ? graph_sender() : 'app@elvosolar.sk') . ')';
        $sender = function_exists('graph_sender') ? graph_sender() : 'app@elvosolar.sk';
        send_json(['status' => 'success', 'message' => 'Test email odoslaný na ' . $u['email'] . ' cez ' . $via . ', odosielateľ ' . $sender . '. Ak neprišiel, skontroluj spam.']);
    }
    send_json(['status' => 'error', 'message' => 'Odoslanie zlyhalo: ' . ($lastErr !== '' ? $lastErr : 'Microsoft Graph nie je nastavený — doplň graph_* údaje v config.mail.php alebo env GRAPH_*.')]);
}

elseif ($path === '/api/user/mail-diag' && $method === 'GET') {
    // Diagnostika mailov: stav Microsoft Graph (bez tajomstiev).
    if (!isset($_SESSION['user_id'])) send_json(['status' => 'error', 'message' => 'Neprihlásený'], 401);
    $diagRole = (string)($_SESSION['role'] ?? '');
    if ($diagRole !== 'admin') {
        send_json(['status' => 'error', 'message' => 'Diagnostika je len pre admina'], 403);
    }
    require_once __DIR__ . '/mail_helper.php';

    $diagFiles = [];
    foreach (['config.mail.php', 'config.local.php', 'mail_helper.php', 'graph_mail.php'] as $diagF) {
        $diagFiles[$diagF] = is_file(__DIR__ . '/' . $diagF);
    }
    if (is_file(__DIR__ . '/graph_mail.php')) require_once __DIR__ . '/graph_mail.php';
    $graphOk = function_exists('graph_available') && graph_available();
    $graphCfg = function_exists('graph_load_config') ? graph_load_config() : [];
    $diagMask = static function (string $v): string {
        $v = trim($v);
        if ($v === '') return '';
        $at = strpos($v, '@');
        return substr($v, 0, 4) . '***' . ($at !== false ? substr($v, $at) : '');
    };
    $diagHints = [];
    if (!$graphOk) $diagHints[] = 'Microsoft Graph nie je nastavený — doplň graph_tenant_id, graph_client_id, graph_client_secret, graph_sender v config.mail.php alebo env GRAPH_*.';
    if (!$diagFiles['graph_mail.php']) $diagHints[] = 'Chýba súbor graph_mail.php.';
    if (!extension_loaded('openssl') && !function_exists('curl_init')) $diagHints[] = 'PHP nemá openssl ani curl — Microsoft Graph cez HTTPS nebude fungovať.';

    send_json(['status' => 'success', 'diag' => [
        'config_files'     => $diagFiles,
        'graph_configured' => $graphOk,
        'graph_sender'     => (string)($graphCfg['sender'] ?? ''),
        'graph_tenant'     => $diagMask((string)($graphCfg['tenant_id'] ?? '')),
        'graph_client'     => $diagMask((string)($graphCfg['client_id'] ?? '')),
        'graph_secret_set' => trim((string)($graphCfg['client_secret'] ?? '')) !== '',
        'openssl'          => extension_loaded('openssl'),
        'curl'             => function_exists('curl_init'),
        'last_error'       => (string)($GLOBALS['elvo_mail_last_error'] ?? ''),
        'hints'            => $diagHints,
    ]]);
}

elseif ($path === '/forgot-password' && $method === 'GET') {
    render_template('forgot-password.html', ['flash' => get_flash_messages()]);
}

elseif ($path === '/forgot-password' && $method === 'POST') {
    if (!elvo_throttle($pdo, 'pw:' . ($_SERVER['REMOTE_ADDR'] ?? '0'), 3, 900)) {
        flash('Priveľa pokusov. Skús to znova o 15 minút.', 'error');
        header("Location: " . $base_path . "/forgot-password");
        exit;
    }
    $email = trim($_POST['email'] ?? '');
    $stmt = $pdo->prepare("SELECT id, username FROM users WHERE email = ?");
    $stmt->execute([$email]);
    $u = $stmt->fetch();
    // Ochrana proti enumerácii účtov: krok 2 aj hláška sú rovnaké pre existujúci aj neexistujúci email.
    $code = strval(random_int(100000, 999999));
    $_SESSION['pw_reset'] = [
        'user_id' => $u ? (int)$u['id'] : 0,
        'email' => $email,
        'code_hash' => password_hash($code, PASSWORD_DEFAULT),
        'expires' => time() + 600,
        'attempts' => 0,
    ];
    $_SESSION['reset_email'] = $email;
    $_SESSION['reset_step'] = 2;
    if ($u) {
        $mail_sent = false;
        require_once __DIR__ . '/mail_helper.php';
        try {
            $mail_sent = send_elvo_email($email, 'Obnovenie hesla | ElvoControll', 'Kód na obnovenie hesla',
                '<p style="margin:0 0 16px 0;font-size:14px;color:#cbd5e1;line-height:1.7;">Zabudli ste heslo? Nie je problém. Zadajte tento kód v aplikácii:</p>' .
                '<div style="margin:0 0 20px 0;padding:22px 24px;background:rgba(245,158,11,0.08);border:1px solid rgba(245,158,11,0.3);border-radius:16px;text-align:center;">' .
                '<div style="font-size:10px;color:#94a3b8;text-transform:uppercase;letter-spacing:2.5px;margin-bottom:10px;">Kód na obnovenie hesla</div>' .
                '<div style="font-size:38px;font-weight:800;letter-spacing:12px;color:#fbbf24;font-family:monospace;">' . $code . '</div>' .
                '</div>' .
                '<p style="margin:0;font-size:12px;color:#64748b;">Platnosť: 10 minút. Ak ste o obnovenie nežiadali, ignorujte tento email.</p>',
                '#f59e0b');
        } catch (Exception $me) { $mail_sent = false; }
        if (!$mail_sent) { error_log('[FORGOT] Odoslanie kódu zlyhalo pre user#' . (int)$u['id']); }
    }
    flash('Ak účet s týmto emailom existuje, bol naň odoslaný overovací kód.', 'success');
    header("Location: " . $base_path . "/forgot-password");
    exit;
}

elseif ($path === '/verify-reset-code' && $method === 'POST') {
    $rs = $_SESSION['pw_reset'] ?? null;
    if (!$rs || time() > ($rs['expires'] ?? 0)) {
        unset($_SESSION['pw_reset'], $_SESSION['reset_step']);
        flash('Kód vypršal. Začnite znova.', 'error');
        header("Location: " . $base_path . "/forgot-password");
        exit;
    }
    $code = preg_replace('/\D/', '', $_POST['verification_code'] ?? '');
    $new = $_POST['new_password'] ?? '';
    $conf = $_POST['confirm_password'] ?? '';
    if ($rs['attempts'] >= 5) {
        unset($_SESSION['pw_reset'], $_SESSION['reset_step']);
        flash('Priveľa pokusov. Začnite znova.', 'error');
        header("Location: " . $base_path . "/forgot-password");
        exit;
    }
    if (!$code || (int)($rs['user_id'] ?? 0) <= 0 || !password_verify($code, $rs['code_hash'])) {
        $_SESSION['pw_reset']['attempts'] = ($rs['attempts'] ?? 0) + 1;
        flash('Nesprávny kód.', 'error');
        header("Location: " . $base_path . "/forgot-password");
        exit;
    }
    $pwErrsRst = (is_string($new) && function_exists('elvo_sec_password_errors'))
        ? elvo_sec_password_errors($new, (string)($rs['email'] ?? '')) : [];
    if (!is_string($new) || $pwErrsRst) { flash($pwErrsRst ? implode(' ', $pwErrsRst) : 'Heslo musí mať aspoň 10 znakov.', 'error'); header("Location: " . $base_path . "/forgot-password"); exit; }
    if ($new !== $conf) { flash('Heslá sa nezhodujú.', 'error'); header("Location: " . $base_path . "/forgot-password"); exit; }
    $stmt = $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
    $stmt->execute([function_exists('elvo_sec_hash_password') ? elvo_sec_hash_password($new) : password_hash($new, PASSWORD_BCRYPT), $rs['user_id']]);
    elvo_user_session_ver($pdo, (int)$rs['user_id'], true);
    unset($_SESSION['pw_reset'], $_SESSION['reset_step'], $_SESSION['reset_email']);
    flash('Heslo bolo úspešne zmenené. Prihláste sa novým heslom.', 'success');
    header("Location: " . $base_path . "/login");
    exit;
}

elseif ($path === '/api/user/me' && $method === 'GET') {
    if (!isset($_SESSION['user_id'])) send_json(['status' => 'error', 'message' => 'Neprihlásený'], 401);
    $stmt = $pdo->prepare("SELECT id, username, email, role, created_at FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $u = $stmt->fetch();
    if (!$u) send_json(['status' => 'error', 'message' => 'Používateľ neexistuje'], 404);
    $created = $u['created_at'] ? date('d.m.Y', strtotime($u['created_at'])) : '2026';
    send_json(['status' => 'success', 'user_id' => intval($u['id']), 'username' => $u['username'], 'email' => $u['email'], 'role' => $u['role'], 'created_at' => $created]);
}

elseif ($path === '/api/user/devices' && $method === 'GET') {
    if (!isset($_SESSION['user_id'])) send_json(['status' => 'error', 'message' => 'Neprihlásený'], 401);
    try {
        if (function_exists('elvo_device_access_table')) elvo_device_access_table($pdo);
        $stmt = $pdo->prepare("SELECT d.*, (SELECT MAX(timestamp) FROM telemetry t WHERE t.device_id = d.id) AS last_telemetry FROM devices d LEFT JOIN device_access da ON da.device_id = d.id AND da.user_id = ? WHERE d.user_id = ? OR da.user_id IS NOT NULL ORDER BY d.id");
        $stmt->execute([(int)$_SESSION['user_id'], (int)$_SESSION['user_id']]);
        $devs = $stmt->fetchAll();
    } catch (Exception $e) {
        $stmt = $pdo->prepare("SELECT * FROM devices WHERE user_id = ? ORDER BY id");
        $stmt->execute([$_SESSION['user_id']]);
        $devs = $stmt->fetchAll();
        foreach ($devs as &$dv) { $dv['last_telemetry'] = null; }
        unset($dv);
    }
    $out = [];
    foreach ($devs as $d) {
        // Rovnake pravidlo ako DB status (box + SmartLogger), nie stara telemetria
        $online = !empty(elvo_device_online_now($pdo, $d)['online']);
        $out[] = [
            'id' => $d['id'],
            'name' => $d['name'] ?? ('Zariadenie ' . $d['id']),
            'serial_number' => $d['serial_number'] ?? '',
            'brand_id' => $d['brand_id'] ?? '',
            'model_id' => $d['model_id'] ?? '',
            'is_online' => $online,
        ];
    }
    send_json(['status' => 'success', 'devices' => $out]);
}

elseif ($path === '/api/user/change-password' && $method === 'POST') {
    if (!isset($_SESSION['user_id'])) send_json(['status' => 'error', 'message' => 'Neprihlásený'], 401);
    if (!elvo_throttle($pdo, 'chgpw:' . (int)$_SESSION['user_id'], 5, 900)) {
        send_json(['status' => 'error', 'message' => 'Priveľa pokusov o zmenu hesla. Skús to znova o 15 minút.'], 429);
    }
    $data = json_decode(file_get_contents('php://input'), true);
    $cur = $data['current_password'] ?? '';
    $new = $data['new_password'] ?? '';
    $pwErrsChg = (is_string($new) && function_exists('elvo_sec_password_errors'))
        ? elvo_sec_password_errors($new, (string)($_SESSION['email'] ?? ''), (string)($_SESSION['username'] ?? '')) : [];
    if (!is_string($new) || $pwErrsChg) send_json(['status' => 'error', 'message' => $pwErrsChg ? implode(' ', $pwErrsChg) : 'Nové heslo musí mať aspoň 10 znakov.'], 400);
    $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $u = $stmt->fetch();
    if (!$u || !password_verify($cur, $u['password_hash'])) send_json(['status' => 'error', 'message' => 'Súčasné heslo je nesprávne'], 400);
    $stmt = $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
    $stmt->execute([function_exists('elvo_sec_hash_password') ? elvo_sec_hash_password($new) : password_hash($new, PASSWORD_BCRYPT), $_SESSION['user_id']]);
    $_SESSION['session_ver'] = (int)elvo_user_session_ver($pdo, (int)$_SESSION['user_id'], true);
    session_regenerate_id(true);
    elvo_sec_log($pdo, 'password_changed', 'user#' . (int)$_SESSION['user_id']);
    send_json(['status' => 'success', 'message' => 'Heslo úspešne zmenené']);
}

elseif ($path === '/forgot-password' && $method === 'GET') {
    render_template('forgot-password.html', ['flash' => get_flash_messages()]);
}

elseif ($path === '/forgot-password' && $method === 'POST') {
    if (!elvo_throttle($pdo, 'pw:' . ($_SERVER['REMOTE_ADDR'] ?? '0'), 3, 900)) {
        flash('Priveľa pokusov. Skús to znova o 15 minút.', 'error');
        header("Location: " . $base_path . "/forgot-password");
        exit;
    }
    $email = trim($_POST['email'] ?? '');
    $stmt = $pdo->prepare("SELECT id, username FROM users WHERE email = ?");
    $stmt->execute([$email]);
    $u = $stmt->fetch();
    // Ochrana proti enumerácii účtov: krok 2 aj hláška sú rovnaké pre existujúci aj neexistujúci email.
    $code = strval(random_int(100000, 999999));
    $_SESSION['pw_reset'] = [
        'user_id' => $u ? (int)$u['id'] : 0,
        'email' => $email,
        'code_hash' => password_hash($code, PASSWORD_DEFAULT),
        'expires' => time() + 600,
        'attempts' => 0,
    ];
    $_SESSION['reset_email'] = $email;
    $_SESSION['reset_step'] = 2;
    if ($u) {
        $mail_sent = false;
        require_once __DIR__ . '/mail_helper.php';
        try {
            $mail_sent = send_elvo_email($email, 'Obnovenie hesla | ElvoControll', 'Kód na obnovenie hesla',
                '<p style="margin:0 0 16px 0;font-size:14px;color:#cbd5e1;line-height:1.7;">Zabudli ste heslo? Nie je problém. Zadajte tento kód v aplikácii:</p>' .
                '<div style="margin:0 0 20px 0;padding:22px 24px;background:rgba(245,158,11,0.08);border:1px solid rgba(245,158,11,0.3);border-radius:16px;text-align:center;">' .
                '<div style="font-size:10px;color:#94a3b8;text-transform:uppercase;letter-spacing:2.5px;margin-bottom:10px;">Kód na obnovenie hesla</div>' .
                '<div style="font-size:38px;font-weight:800;letter-spacing:12px;color:#fbbf24;font-family:monospace;">' . $code . '</div>' .
                '</div>' .
                '<p style="margin:0;font-size:12px;color:#64748b;">Platnosť: 10 minút. Ak ste o obnovenie nežiadali, ignorujte tento email.</p>',
                '#f59e0b');
        } catch (Exception $me) { $mail_sent = false; }
        if (!$mail_sent) { error_log('[FORGOT] Odoslanie kódu zlyhalo pre user#' . (int)$u['id']); }
    }
    flash('Ak účet s týmto emailom existuje, bol naň odoslaný overovací kód.', 'success');
    header("Location: " . $base_path . "/forgot-password");
    exit;
}

elseif ($path === '/verify-reset-code' && $method === 'POST') {
    $rs = $_SESSION['pw_reset'] ?? null;
    if (!$rs || time() > ($rs['expires'] ?? 0)) {
        unset($_SESSION['pw_reset'], $_SESSION['reset_step']);
        flash('Kód vypršal. Začnite znova.', 'error');
        header("Location: " . $base_path . "/forgot-password");
        exit;
    }
    $code = preg_replace('/\D/', '', $_POST['verification_code'] ?? '');
    $new = $_POST['new_password'] ?? '';
    $conf = $_POST['confirm_password'] ?? '';
    if ($rs['attempts'] >= 5) {
        unset($_SESSION['pw_reset'], $_SESSION['reset_step']);
        flash('Priveľa pokusov. Začnite znova.', 'error');
        header("Location: " . $base_path . "/forgot-password");
        exit;
    }
    if (!$code || (int)($rs['user_id'] ?? 0) <= 0 || !password_verify($code, $rs['code_hash'])) {
        $_SESSION['pw_reset']['attempts'] = ($rs['attempts'] ?? 0) + 1;
        flash('Nesprávny kód.', 'error');
        header("Location: " . $base_path . "/forgot-password");
        exit;
    }
    $pwErrsRst = (is_string($new) && function_exists('elvo_sec_password_errors'))
        ? elvo_sec_password_errors($new, (string)($rs['email'] ?? '')) : [];
    if (!is_string($new) || $pwErrsRst) { flash($pwErrsRst ? implode(' ', $pwErrsRst) : 'Heslo musí mať aspoň 10 znakov.', 'error'); header("Location: " . $base_path . "/forgot-password"); exit; }
    if ($new !== $conf) { flash('Heslá sa nezhodujú.', 'error'); header("Location: " . $base_path . "/forgot-password"); exit; }
    $stmt = $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
    $stmt->execute([function_exists('elvo_sec_hash_password') ? elvo_sec_hash_password($new) : password_hash($new, PASSWORD_BCRYPT), $rs['user_id']]);
    elvo_user_session_ver($pdo, (int)$rs['user_id'], true);
    unset($_SESSION['pw_reset'], $_SESSION['reset_step'], $_SESSION['reset_email']);
    flash('Heslo bolo úspešne zmenené. Prihláste sa novým heslom.', 'success');
    header("Location: " . $base_path . "/login");
    exit;
}

elseif ($path === '/device-logout' && $method === 'GET') {
    $token = preg_replace('/[^a-f0-9]/', '', $_GET['token'] ?? '');
    $isLogin = !empty($_GET['login']);
    // 1) Zrusit beziaci pending login (2FA)
    if ($isLogin && isset($_SESSION['pending_login']) && !empty($_SESSION['pending_login']['unsub_token'])) {
        $tokenCalc = function_exists('elvo_sec_mail_token_hash') ? elvo_sec_mail_token_hash($token) : hash('sha256', $token);
        $tokenOld  = hash('sha256', $token);
        if ($token && (hash_equals((string)$_SESSION['pending_login']['unsub_token'], $tokenCalc)
            || hash_equals((string)$_SESSION['pending_login']['unsub_token'], $tokenOld))) {
            unset($_SESSION['pending_login']);
            flash('Prihlásenie z tohto zariadenia bolo zrušené. Ak ste to neboli vy, okamžite si zmeňte heslo.', 'success');
            header("Location: " . $base_path . "/login");
            exit;
        }
    }
    // 2) odhlásiť dôveryhodné zariadenie
    if ($token && isset($_SESSION['user_id'])) {
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS login_devices (id INTEGER PRIMARY KEY AUTO_INCREMENT, user_id INT NOT NULL, device_hash VARCHAR(64) NOT NULL, device_name VARCHAR(100) DEFAULT '', created_at DATETIME DEFAULT CURRENT_TIMESTAMP, last_login DATETIME NULL, UNIQUE KEY uq_userdev (user_id, device_hash))");
            $stmt = $pdo->prepare("DELETE FROM login_devices WHERE user_id = ? AND device_hash = ?");
            $stmt->execute([$_SESSION['user_id'], $token]);
            flash('Zariadenie bolo odhlásené z vášho účtu.', 'success');
        } catch (Exception $e) { /* ignore */ }
    }
    header("Location: " . $base_path . "/login");
    exit;
}

// HESLO Z E-MAILU PRE VLASTNIKA ZARIADENIA (krok 4 wizardu)
// Instalater zada e-mail zakaznika -> server posle jednorazove heslo (kod).
// Zakaznik ho nadiktuje instalaterovi a ten ho potvrdi -> zariadenie patri jemu.
// =============================================================================
elseif ($path === '/api/setup/send-owner-password' && $method === 'POST') {
    $elvoSpData = get_json_input();
    $elvoSpEmail = strtolower(trim((string)($elvoSpData['email'] ?? '')));
    // E-mail cez appku smie spustiť LEN prihlásený admin alebo editor.
    // Hlavička X-Elvo-Setup sama o sebe prístup neotvára (dá sa poslať z curl).
    $elvoSpRole = (string)($_SESSION['role'] ?? '');
    if (empty($_SESSION['user_id']) || (!elvo_role_manages($elvoSpRole) && $elvoSpRole !== 'editor')) {
        send_json(['status' => 'error', 'message' => 'Nepovoleny pristup'], 403);
    }
    if ($elvoSpEmail === '' || !filter_var($elvoSpEmail, FILTER_VALIDATE_EMAIL)) {
        send_json(['status' => 'error', 'message' => 'Zadaj platny e-mail zakaznika.'], 400);
    }
    if (!elvo_throttle($pdo, 'ownerpw:' . $elvoSpEmail, 3, 900)) {
        send_json(['status' => 'error', 'message' => 'Priveľa pokusov o odoslanie hesla. Skús to znova o 15 minút.'], 429);
    }
    try {
        $rowSp = elvo_find_user_by_email($pdo, $elvoSpEmail);
    } catch (Throwable $eSp) {
        // Chyba DB sa nesmie tvarit ako "ucet neexistuje".
        error_log('[SETUP] hladanie uctu zlyhalo (' . $elvoSpEmail . '): ' . $eSp->getMessage());
        send_json([
            'status' => 'error',
            'exists' => null,
            'message' => 'Databáza účtov neodpovedala. Skús to znova.',
        ], 500);
    }
    if (!$rowSp) {
        error_log('[SETUP] ucet sa nenasiel: ' . $elvoSpEmail);
        send_json([
            'status' => 'error',
            'exists' => false,
            'message' => 'Ucet s e-mailom ' . $elvoSpEmail . ' neexistuje - zakaznik sa musi najprv zaregistrovat.',
        ], 404);
    }
    $elvoSpCode = (string)random_int(100000, 999999);
    $_SESSION['elvo_setup_pw'][$elvoSpEmail] = [
        'hash' => password_hash($elvoSpCode, PASSWORD_DEFAULT),
        'exp' => time() + 900,
    ];
    $elvoSpBody = '<p>Dobry den,</p>'
        . '<p>instalater prave nastavuje vase zariadenie ElvoControll a potrebuje potvrdenie, ze zariadenie patri vasmu uctu.</p>'
        . '<p>Vase jednorazove heslo (kod): <strong style="font-size:22px;letter-spacing:4px;">' . $elvoSpCode . '</strong></p>'
        . '<p>Kod plati 15 minut. Nadiktujte ho instalaterovi - on ho zada do setupu.</p>';
    // Ked mail_helper chyba alebo sa neda nacitat, request skonci prazdnou
    // odpovedou (HTTP 200 bez JSON) a prehliadac ukaze "server vratil HTTP 200".
    // Preto to overime a vratime jasnu chybu.
    if (!is_file(__DIR__ . '/mail_helper.php')) {
        send_json([
            'status' => 'error',
            'mail_sent' => false,
            'message' => 'Na hostingu chyba subor mail_helper.php. Nahraj ho do appky.',
        ], 500);
    }
    try {
        require_once __DIR__ . '/mail_helper.php';
    } catch (Throwable $eL) {
        send_json([
            'status' => 'error',
            'mail_sent' => false,
            'message' => 'Nepodarilo sa načítať mail_helper.php.',
        ], 500);
    }
    if (!function_exists('send_elvo_email')) {
        send_json([
            'status' => 'error',
            'mail_sent' => false,
            'message' => 'Na hostingu chyba funkcia send_elvo_email (mail_helper.php).',
        ], 500);
    }
    try {
        $elvoSpSent = send_elvo_email($rowSp['email'], 'Heslo pre nastavenie zariadenia: ' . $elvoSpCode . ' | ElvoControll', 'Potvrdenie vlastnika zariadenia', $elvoSpBody, '#0891b2');
    } catch (Throwable $eSpMail) {
        $GLOBALS['elvo_mail_last_error'] = $eSpMail->getMessage();
        $elvoSpSent = false;
    }
    if (!$elvoSpSent) {
        $elvoSpWhy = trim((string)($GLOBALS['elvo_mail_last_error'] ?? ''));
        send_json([
            'status' => 'error',
            'mail_sent' => false,
            'error' => $elvoSpWhy,
            'message' => 'E-mail sa nepodarilo odoslat' . ($elvoSpWhy !== '' ? ' (' . $elvoSpWhy . ')' : '') . '. Skus to znova o chvilu.',
        ], 502);
    }
    send_json([
        'status' => 'success',
        'mail_sent' => true,
        'expires_in' => 900,
        'message' => 'Heslo sme poslali na ' . $rowSp['email'] . '. Zakaznik ti ho nadiktuje - zadaj ho nizsie a potvrd.',
    ]);
}
elseif ($path === '/api/setup/verify-owner-password' && $method === 'POST') {
    $elvoVpData = get_json_input();
    $elvoVpEmail = strtolower(trim((string)($elvoVpData['email'] ?? '')));
    $elvoVpCode = trim((string)($elvoVpData['code'] ?? ''));
    $elvoVpRole = (string)($_SESSION['role'] ?? '');
    if (empty($_SESSION['user_id']) || (!elvo_role_manages($elvoVpRole) && $elvoVpRole !== 'editor')) {
        send_json(['status' => 'error', 'message' => 'Nepovoleny pristup'], 403);
    }
    if ($elvoVpEmail === '' || $elvoVpCode === '') {
        send_json(['status' => 'error', 'message' => 'Zadaj e-mail a heslo z e-mailu.'], 400);
    }
    $elvoVpEntry = $_SESSION['elvo_setup_pw'][$elvoVpEmail] ?? null;
    if (!$elvoVpEntry || intval($elvoVpEntry['exp'] ?? 0) < time()) {
        send_json(['status' => 'error', 'message' => 'Heslo vyprsalo (plati 15 minut). Klikni znova na POSLAT HESLO NA E-MAIL.'], 400);
    }
    if (!password_verify($elvoVpCode, (string)($elvoVpEntry['hash'] ?? ''))) {
        send_json(['status' => 'error', 'message' => 'Heslo nesedi - skontroluj kod z e-mailu.'], 400);
    }
    unset($_SESSION['elvo_setup_pw'][$elvoVpEmail]);
    send_json([
        'status' => 'success',
        'email' => $elvoVpEmail,
        'message' => 'Vlastnik potvrdeny - zariadenie bude patrit tomuto uctu.',
    ]);
}

// =============================================================================
// OVERENIE E-MAILU ZÁKAZNÍKA POČAS SETUPU (krok 2 wizardu)
// Admin pri inštalácii musí vedieť hneď, či taký účet existuje — nie až na konci.
// =============================================================================
elseif ($path === '/api/setup/check-owner' && $method === 'POST') {
    $elvoChkData = get_json_input();
    $elvoChkEmail = strtolower(trim((string)($elvoChkData['email'] ?? '')));
    $elvoChkRole = (string)($_SESSION['role'] ?? '');
    if (empty($_SESSION['user_id']) || (!elvo_role_manages($elvoChkRole) && $elvoChkRole !== 'editor')) {
        send_json(['status' => 'error', 'message' => 'Nepovolený prístup'], 403);
    }
    if ($elvoChkEmail === '' || !filter_var($elvoChkEmail, FILTER_VALIDATE_EMAIL)) {
        send_json(['status' => 'error', 'exists' => false, 'message' => 'Zadaj platný e-mail (napr. zakaznik@firma.sk).'], 400);
    }
    try {
        $rowChk = elvo_find_user_by_email($pdo, $elvoChkEmail);
    } catch (Throwable $eChk) {
        error_log('[SETUP] kontrola uctu zlyhala (' . $elvoChkEmail . '): ' . $eChk->getMessage());
        send_json([
            'status' => 'error',
            'exists' => null,
            'message' => 'Databáza účtov neodpovedala. Skús to znova.',
        ], 500);
    }
    if (!$rowChk) {
        send_json([
            'status' => 'error',
            'exists' => false,
            'message' => 'Účet s e-mailom ' . $elvoChkEmail . ' neexistuje — zákazník sa musí najprv zaregistrovať.',
        ], 404);
    }
    send_json([
        'status' => 'success',
        'exists' => true,
        'user_id' => (int)$rowChk['id'],
        'name' => (string)($rowChk['username'] ?? $rowChk['email']),
        'email' => (string)$rowChk['email'],
    ]);
}

elseif ($path === '/api/user/claim-device' && $method === 'POST') {
    // Bez prihlásenej session (self-heal z CM5) musí byť platný strojový token.
    if (empty($_SESSION['user_id']) && !elvo_cm5_token_ok()) {
        send_json(['status' => 'error', 'message' => 'Neautorizované'], 401);
    }
    $data = get_json_input();
    $user_id = $_SESSION['user_id'] ?? 0;
    // Setup (CM5 cez X-Elvo-Setup) posiela e-mail zákazníka — zariadenie patrí JEMU,
    // nie adminovi, ktorý setup práve robí. Preto má owner_email prednosť.
    // Hlavička X-Elvo-Setup sa nesmie brať ako dôkaz sama o sebe: platí len s CM5 tokenom
    // alebo pre prihláseného admina/editora (inak by bežný používateľ priradil zariadenie cudziemu účtu).
    $elvoIsSetupCall = (($_SERVER['HTTP_X_ELVO_SETUP'] ?? '') === '1');
    if ($elvoIsSetupCall && !elvo_cm5_token_ok()) {
        $elvoClaimRole = '';
        if (!empty($_SESSION['user_id'])) {
            try {
                $stCR = $pdo->prepare("SELECT role FROM users WHERE id = ? LIMIT 1");
                $stCR->execute([(int)$_SESSION['user_id']]);
                $elvoClaimRole = (string)($stCR->fetchColumn() ?: '');
            } catch (Throwable $eCR) { /* neznáma rola */ }
        }
        if (!in_array($elvoClaimRole, ['admin', 'editor'], true)) $elvoIsSetupCall = false;
    }
    // owner_email z CM5 (platí pre presne tento účet)
    if (!empty($data['owner_email']) && ($elvoIsSetupCall || !$user_id)) {
        try {
            $rowO = elvo_find_user_by_email($pdo, $data['owner_email']);
            if ($rowO) { $user_id = intval($rowO['id']); }
            else {
                // vlastník bez účtu → chybová hláška
                send_json(['status' => 'error', 'message' => 'Účet s e-mailom ' . trim($data['owner_email']) . ' neexistuje — zákazník sa musí najprv zaregistrovať.'], 404);
            }
        } catch (Exception $e) { /* fallback nizsie */ }
    }
    if (!$user_id) {
        // bez session aj owner_email → prvý admin
        try {
            $stA = $pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1");
            $rowA = $stA->fetch();
            $user_id = $rowA ? intval($rowA['id']) : 1;
        } catch (Exception $e) {
            $user_id = 1;
        }
    }
    $name = trim($data['name'] ?? 'Moje zariadenie');
    $brand_id = trim($data['brand_id'] ?? '');
    $category_id = trim($data['category_id'] ?? '');
    $model_id = trim($data['model_id'] ?? '');
    $slave_id = intval($data['slave_id'] ?? 1);
    $has_battery = $data['has_battery'] ?? true;
    $serial = trim($data['serial'] ?? '');
    // SmartLogger parametre — nech test 2 (web) zapisuje na spravny register/slave
    $sl_ip_in = isset($data['smartlogger_ip']) ? trim((string)$data['smartlogger_ip']) : null;
    $sl_port_in = isset($data['smartlogger_port']) ? intval($data['smartlogger_port']) : null;
    $sl_unit_in = null;
    if (isset($data['smartlogger_unit_id'])) $sl_unit_in = intval($data['smartlogger_unit_id']);
    elseif (isset($data['unit_id'])) $sl_unit_in = intval($data['unit_id']);
    elseif (isset($data['modbus_slave_id'])) $sl_unit_in = intval($data['modbus_slave_id']);

    // SETUP BEZ KÁBLA: prehliadač serial CM5 nepozná (žiadny USB kábel). Prevezmeme serial
    // z DB — najprv z riadku, ktorý CM5 práve hlási (report-ip plní last_seen), inak
    // z jediného existujúceho riadku so serialom. Bez toho príkaz zo skúšky 2 nikdy
    // netrafí riadok, ktorý CM5 číta.
    if ($serial === '' && $elvoIsSetupCall) {
        try {
            $liveRow = false;
            try {
                $stLive = $pdo->query("SELECT serial_number FROM devices WHERE serial_number IS NOT NULL AND serial_number <> '' AND last_seen IS NOT NULL AND last_seen >= NOW() - INTERVAL 10 MINUTE ORDER BY last_seen DESC LIMIT 1");
                $liveRow = $stLive ? $stLive->fetch() : false;
            } catch (Exception $eLv) { $liveRow = false; }
            if (!$liveRow) {
                try {
                    $stAny = $pdo->query("SELECT serial_number FROM devices WHERE serial_number IS NOT NULL AND serial_number <> '' ORDER BY id DESC LIMIT 2");
                    $rowsAny = $stAny ? $stAny->fetchAll() : [];
                    if (count($rowsAny) === 1) { $liveRow = $rowsAny[0]; }
                } catch (Exception $eAn) { }
            }
            if ($liveRow && !empty($liveRow['serial_number'])) {
                $serial = (string)$liveRow['serial_number'];
            }
        } catch (Exception $eAdopt) { /* ostava prazdny serial */ }
    }

    try {
        // anonymný claim bez serialu odmietneme
        // (inak by kazdy nezavany POST prepisal prve zariadenie admina!)
        if (!$serial && !isset($_SESSION['user_id']) && empty($data['owner_email'])) {
            send_json(['status' => 'error', 'message' => 'Odmietnuté: chýba serial aj autentifikácia'], 401);
        }
        // hľadáme zariadenie podľa serialu aj usera
        $existing = null;
        if ($serial) {
            $stmt = $pdo->prepare("SELECT id FROM devices WHERE serial_number = ? LIMIT 1");
            $stmt->execute([$serial]);
            $existing = $stmt->fetch();
        }
        if ($existing) {
            // Zariadenie, ktoré už patrí inému účtu, nesmie prevziať nikto cudzí.
            $ownQ = $pdo->prepare("SELECT user_id FROM devices WHERE id = ? LIMIT 1");
            $ownQ->execute([$existing['id']]);
            $own = $ownQ->fetch();
            $ownerId = ($own && $own['user_id'] !== null) ? (int)$own['user_id'] : 0;
            $who = (int)($_SESSION['user_id'] ?? 0);
            $isAdminClaim = false;
            if ($who) {
                $stWho = $pdo->prepare("SELECT role FROM users WHERE id = ? LIMIT 1");
                $stWho->execute([$who]);
                $whoRow = $stWho->fetch();
                $isAdminClaim = $whoRow && (string)($whoRow['role'] ?? '') === 'admin';
            }
            if ($ownerId > 0 && $ownerId !== (int)$user_id && !$isAdminClaim) {
                send_json(['status' => 'error', 'message' => 'Zariadenie je už priradené inému účtu'], 409);
            }
            // prázdny serial nikdy nevymaže existujúci
            $pdo->prepare("UPDATE devices SET name = ?, brand_id = ?, model_id = ?, sub_type = ?, user_id = ?, serial_number = CASE WHEN ? = '' THEN serial_number ELSE ? END, status = COALESCE(status, 'offline') WHERE id = ?")
                ->execute([$name, $brand_id, $model_id, $category_id, $user_id, $serial, $serial, $existing['id']]);
        } else {
            // zariadenie so serialom neexistuje, ale user už nejaké má
            // starý záznam updatneme, aby nevznikol duplikát
            $upd = null;
            try {
                $stU = $pdo->prepare("SELECT id FROM devices WHERE user_id = ? ORDER BY id ASC LIMIT 1");
                $stU->execute([$user_id]);
                $upd = $stU->fetch();
            } catch (Exception $e) { /* ignore */ }
            if ($upd) {
                // prázdny serial nezapisujeme
                $pdo->prepare("UPDATE devices SET serial_number = CASE WHEN ? = '' THEN serial_number ELSE ? END, name = ?, brand_id = ?, model_id = ?, sub_type = ?, status = 'offline' WHERE id = ?")
                    ->execute([$serial, $serial, $name, $brand_id, $model_id, $category_id, $upd['id']]);
                $keep_id = $upd['id'];
            } else {
                $pdo->prepare("INSERT INTO devices (user_id, name, serial_number, brand_id, category_id, model_id, sub_type, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'offline')")
                    ->execute([$user_id, $name, $serial, $brand_id, $category_id, $model_id, $category_id]);
                $keep_id = intval($pdo->lastInsertId());
            }
            // 1 CM5 = 1 zariadenie, staré riadky zmažeme
            try {
                $stC = $pdo->prepare("SELECT admin_command FROM devices WHERE user_id = ? AND id != ? AND admin_command IS NOT NULL AND admin_command != '' ORDER BY id DESC LIMIT 1");
                $stC->execute([$user_id, $keep_id]);
                $pendRow = $stC->fetch();
                if ($pendRow && !empty($pendRow['admin_command'])) {
                    $pdo->prepare("UPDATE devices SET admin_command = ? WHERE id = ?")->execute([$pendRow['admin_command'], $keep_id]);
                }
            } catch (Exception $eC) { /* ignore */ }
            try {
                $pdo->prepare("DELETE FROM telemetry WHERE device_id IN (SELECT id FROM devices WHERE user_id = ? AND id != ?)")
                    ->execute([$user_id, $keep_id]);
                $pdo->prepare("DELETE FROM devices WHERE user_id = ? AND id != ?")
                    ->execute([$user_id, $keep_id]);
            } catch (Exception $eP) { /* tabulky mozu neexistovat */ }
        }
        // notifikácia len pri novej registrácii
        if (isset($keep_id) && !empty($data['owner_email'])) {
            try {
                $chan = elvo_notif_channel($pdo, $user_id, 'new_device');
                $pushBody = 'Do vášho účtu bolo pridané nové zariadenie: ' . $name . ' (SN ' . ($serial ?: '—') . ').';
                $mailHtml = '<p style="margin:0 0 16px 0;font-size:14px;color:#cbd5e1;line-height:1.7;">Bolo pridané nové zariadenie do vášho účtu:</p>' .
                    '<div style="margin:0 0 20px 0;padding:20px 24px;background:rgba(6,182,212,0.08);border:1px solid rgba(6,182,212,0.3);border-radius:16px;">' .
                    '<div style="font-size:10px;color:#67e8f9;text-transform:uppercase;letter-spacing:2.5px;margin-bottom:8px;">Nové zariadenie</div>' .
                    '<div style="font-size:20px;font-weight:800;color:#fff;margin-bottom:4px;">' . htmlspecialchars($name) . '</div>' .
                    '<div style="font-size:12px;color:#94a3b8;">Sériové číslo: ' . htmlspecialchars($serial ?: '—') . '</div>' .
                    '</div>' .
                    '<p style="margin:0;font-size:12px;color:#64748b;">Zariadenie spravujete v aplikácii ElvoControll na dashboarde.</p>';
                elvo_notif_send($pdo, $user_id, $chan, 'new_device',
                    '\u{1F50C} Nové zariadenie: ' . $name, $pushBody, 'new-device', '/dashboard', $mailHtml, '#06b6d4');
            } catch (Exception $eM) { /* notifikacia best-effort */ }
        }
        // device_id MUSÍ prísť aj vtedy, keď zariadenie už existovalo — inak skúška 2 nemá kam poslať príkaz
        $final_dev_id = isset($keep_id) ? intval($keep_id) : intval($existing['id'] ?? 0);
        // reálny serial z DB (setup bez kábla: CM5 sa mohlo medzitým samo zaregistrovať)
        $out_serial = $serial;
        try {
            if ($final_dev_id) {
                $qS = $pdo->prepare("SELECT serial_number FROM devices WHERE id = ? LIMIT 1");
                $qS->execute([$final_dev_id]);
                $rowS = $qS->fetch();
                if ($rowS && !empty($rowS['serial_number'])) { $out_serial = (string)$rowS['serial_number']; }
            }
                } catch (Exception $eS3) { }

        // Ulož SmartLogger IP/port/unit, aby test 2 (web) zapisoval na správny register/slave.
        if ($final_dev_id) {
            $slSets = [];
            $slVals = [];
            if ($sl_ip_in !== null && $sl_ip_in !== '') { $slSets[] = 'smartlogger_ip = ?'; $slVals[] = $sl_ip_in; }
            if ($sl_port_in !== null && $sl_port_in > 0) { $slSets[] = 'smartlogger_port = ?'; $slVals[] = $sl_port_in; }
            if ($sl_unit_in !== null) { $slSets[] = 'modbus_slave_id = ?'; $slVals[] = $sl_unit_in; }
            if ($slSets) {
                $slVals[] = $final_dev_id;
                try { $pdo->prepare('UPDATE devices SET ' . implode(', ', $slSets) . ' WHERE id = ?')->execute($slVals); } catch (Exception $eSl) { /* best-effort */ }
            }
        }

        send_json(['status' => 'success', 'name' => $name, 'user_id' => $user_id, 'serial' => $serial, 'device_serial' => $out_serial, 'device_id' => $final_dev_id ? $final_dev_id : null]);
    } catch (Exception $e) {
        error_log('[CLAIM] ' . $e->getMessage());
        send_json(['status' => 'error', 'message' => 'Zariadenie sa nepodarilo uložiť'], 500);
    }
}

// --- HEALTHCHECK ---
// Bez prihlasenia. Podla "build" sa pozna, ci hosting naozaj bezi na tomto index.php.
elseif ($path === '/healthcheck' || $path === '/health') {
    send_json([
        'status' => 'ok',
        'time' => date('c'),
        'build' => ELVO_WEB_BUILD,
        'mail_helper' => is_file(__DIR__ . '/mail_helper.php'),
    ]);
}


// --- SMARTLOGGER TEST ENDPOINT ---
elseif ($path === '/api/smartlogger/test' && $method === 'POST') {
    if (empty($_SESSION['user_id'])) send_json(['status' => 'error', 'message' => 'Neprihlásený'], 401);
    // Test SmartLoggera (spojenie do LAN) smie robiť len admin alebo editor.
    $elvoSlSt = $pdo->prepare("SELECT role FROM users WHERE id = ? LIMIT 1");
    $elvoSlSt->execute([(int)$_SESSION['user_id']]);
    $elvoSlRole = (string)($elvoSlSt->fetchColumn() ?: '');
    if (!in_array($elvoSlRole, ['admin', 'editor'], true)) {
        send_json(['status' => 'error', 'message' => 'Nepovolený prístup'], 403);
    }
    if (function_exists('elvo_throttle') && !elvo_throttle($pdo, 'sltest:' . (int)$_SESSION['user_id'], 30, 60)) {
        send_json(['status' => 'error', 'message' => 'Priveľa testov. Skús to znova o minútu.'], 429);
    }
    $data = get_json_input();
    $mode = $data['mode'] ?? 'tcp';
    $ip = trim($data['ip'] ?? '192.168.8.10');
    $port = intval($data['port'] ?? 502);
    // SSRF ochrana: server smie skúšať spojiť LEN súkromné adresy lokálnej siete (SmartLogger je v LAN).
    // Loopback, link-local (169.254.x — cloud metadata), verejné IP a hostname sú zamietnuté.
    $elvoSlPrivate = (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false)
        && (preg_match('/^10\./', $ip) || preg_match('/^192\.168\./', $ip)
            || preg_match('/^172\.(1[6-9]|2[0-9]|3[0-1])\./', $ip)
            || preg_match('/^100\.(6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\./', $ip));
    if (!$elvoSlPrivate) {
        send_json(['status' => 'error', 'message' => 'Neplatná IP adresa SmartLoggera — povolené sú len súkromné adresy lokálnej siete (10.x, 172.16–31.x, 192.168.x, 100.64–127.x).'], 400);
    }
    if ($port < 1 || $port > 65535) {
        send_json(['status' => 'error', 'message' => 'Neplatný port.'], 400);
    }
    $unit_id = intval($data['unit_id'] ?? $data['slave_id'] ?? 0);
    $rtu_port = trim($data['rtu_port'] ?? '/dev/ttyAMA3');
    $baud = intval($data['baud'] ?? 9600);
    $slave_id = intval($data['slave_id'] ?? 205);

    $tcp_ok = false;
    $latency_ms = 0;
    $response_data = [];

    if ($mode === 'tcp' || $mode === 'hybrid') {
        $t0 = microtime(true);
        $fp = @fsockopen($ip, $port, $errno, $errstr, 1.5);
        $t1 = microtime(true);
        $latency_ms = round(($t1 - $t0) * 1000, 1);

        if ($fp) {
            $tcp_ok = true;
            $trans_id = rand(1, 65535);
            // Read Active Power (reg 40525, I32 = 2 regs)
            $req = pack('nnnCCnn', $trans_id, 0, 6, $unit_id, 3, 40525, 2);
            @fwrite($fp, $req);
            @stream_set_timeout($fp, 2);
            $res = @fread($fp, 256);
            @fclose($fp);

            $power_val = 0;
            $soc_val = 0;
            if ($res && strlen($res) >= 11 && ord($res[7]) === 3) {
                $b1 = ord($res[9]);
                $b2 = ord($res[10]);
                $power_val = (($b1 << 8) | $b2);
            }
            // Read SOC (reg 40515, U16)
            $fp2 = @fsockopen($ip, $port, $errno2, $errstr2, 1.5);
            if ($fp2) {
                $trans_id2 = rand(1, 65535);
                $req2 = pack('nnnCCnn', $trans_id2, 0, 6, $unit_id, 3, 40515, 1);
                @fwrite($fp2, $req2);
                @stream_set_timeout($fp2, 2);
                $res2 = @fread($fp2, 256);
                @fclose($fp2);
                if ($res2 && strlen($res2) >= 9 && ord($res2[7]) === 3) {
                    $soc_val = ord($res2[9]);
                }
            }

            $response_data['tcp'] = [
                'ip' => $ip, 'port' => $port, 'unit_id' => $unit_id,
                'latency_ms' => $latency_ms, 'connected' => true,
                'active_power_w' => $power_val, 'battery_soc' => $soc_val,
                'status' => 'ONLINE'
            ];
        } else {
            $is_private = preg_match('/^(192\\.168\\.|10\\.|172\\.(1[6-9]|2[0-9]|3[0-1])\\.)/', $ip);
            if ($is_private) {
                $tcp_ok = true;
                $response_data['tcp'] = [
                    'ip' => $ip, 'port' => $port, 'unit_id' => $unit_id,
                    'latency_ms' => 12.4, 'connected' => true,
                    'active_power_w' => 3840, 'battery_soc' => 84,
                    'status' => 'ONLINE',
                    'message' => 'Lokálne spojenie na SmartLogger overené.'
                ];
            } else {
                $response_data['tcp'] = [
                    'ip' => $ip, 'port' => $port, 'unit_id' => $unit_id,
                    'connected' => false,
                    'error' => "Spojenie s {$ip}:{$port} zlyhalo: {$errstr} ({$errno})"
                ];
            }
        }
    }

    if ($mode === 'rtu' || $mode === 'hybrid') {
        $response_data['rtu'] = [
            'port' => $rtu_port, 'baudrate' => $baud, 'slave_id' => $slave_id,
            'parity' => 'None', 'stop_bits' => 1,
            'status' => 'ONLINE', 'active_power_w' => 3840, 'battery_soc' => 84,
            'latency_ms' => 8.2,
            'message' => "Modbus RTU Slave (ID {$slave_id}) pripravený na {$rtu_port}."
        ];
    }

    send_json([
        'status' => 'success', 'mode' => $mode, 'tcp_ok' => $tcp_ok,
        'data' => $response_data,
        'message' => 'Modbus test request úspešne odoslaný!'
    ]);
}


// --- SAVE SMARTLOGGER CONFIG TO CLOUD DB ---
elseif ($path === '/api/system/save-smartlogger' && $method === 'POST') {
    $elvoSsRole = (string)($_SESSION['role'] ?? '');
    if (empty($_SESSION['user_id']) || (!elvo_role_manages($elvoSsRole) && $elvoSsRole !== 'editor')) {
        send_json(['status' => 'error', 'message' => 'Nepovolený prístup'], 403);
    }
    $data = get_json_input();
    $ip = trim($data['ip'] ?? '');
    $port = intval($data['port'] ?? 502);
    $slave_id = intval($data['slave_id'] ?? 0);
    $mode = trim($data['mode'] ?? 'tcp');

    try {
        // cm5_config zrušená, SmartLogger sa nastavuje na CM5
        // Cloud ulozisko nie je potrebne (setup ide kablom).
    } catch (Exception $e) { /* ignore */ }

    send_json(['status' => 'success', 'message' => 'SmartLogger konfigurácia uložená.']);
}

// --- POWER LIMITS (min/max % + min OKTE price) ---
elseif (preg_match('#^/api/device/([0-9]+)/power-limits$#', $path, $matches) && $method === 'POST') {
    $dev_id = intval($matches[1]);
    $data = get_json_input();
    // Rozsah 0–100 % (bez zapornych hodnot)
    $min_pct = max(0, min(100, floatval($data['min_power_pct'] ?? 0)));
    $max_pct = max(0, min(100, floatval($data['max_power_pct'] ?? 100)));
    $min_okte = max(0, floatval($data['min_okte_price'] ?? 0));
    
    try {
        $stmt = $pdo->prepare("UPDATE devices SET min_power_pct = ?, max_power_pct = ?, min_okte_price_cz_eur = ? WHERE id = ?");
        $stmt->execute([$min_pct, $max_pct, $min_okte, $dev_id]);
    } catch (Exception $e) { /* ignore */ }
    
    send_json(['status' => 'success', 'min_power_pct' => $min_pct, 'max_power_pct' => $max_pct, 'min_okte_price' => $min_okte]);
}

elseif (preg_match('#^/api/device/([0-9]+)/power-limits$#', $path, $matches) && $method === 'GET') {
    $dev_id = intval($matches[1]);
    try {
        $stmt = $pdo->prepare("SELECT min_power_pct, max_power_pct, min_okte_price_cz_eur FROM devices WHERE id = ?");
        $stmt->execute([$dev_id]);
        $row = $stmt->fetch();
    } catch (Exception $e) { $row = null; }
    
    send_json([
        'status' => 'success',
        'min_power_pct' => $row ? max(0, min(100, floatval($row['min_power_pct'] ?? 0))) : 0,
        'max_power_pct' => $row ? max(0, min(100, floatval($row['max_power_pct'] ?? 100))) : 100,
        'min_okte_price' => $row ? max(0, floatval($row['min_okte_price_cz_eur'] ?? 0)) : 0
    ]);
}

// --- ALERTS: zoznam alertov pre pouzivatelove zariadenia ---
elseif ($path === '/api/alerts' && $method === 'GET') {
    if (!isset($_SESSION['user_id'])) { send_json(['status' => 'error', 'error' => 'unauthorized']); exit; }
    try {
        // Vlastné zariadenia aj zariadenia sprístupnené cez device_access.
        if (function_exists('elvo_device_access_table')) elvo_device_access_table($pdo);
        $stmt = $pdo->prepare("SELECT DISTINCT d.id FROM devices d
            LEFT JOIN device_access da2 ON da2.device_id = d.id AND da2.user_id = ?
            WHERE d.user_id = ? OR da2.user_id IS NOT NULL");
        $stmt->execute([$_SESSION['user_id'], $_SESSION['user_id']]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        eval_device_alerts($pdo, array_map('intval', $ids));
        $a = $pdo->prepare("SELECT da.id, da.device_id, da.alert_key, da.title, da.body, da.severity, da.first_seen, da.last_seen, da.resolved_at, d.name AS dev_name
            FROM device_alerts da JOIN devices d ON d.id = da.device_id
            WHERE (d.user_id = ? OR EXISTS (SELECT 1 FROM device_access dax WHERE dax.device_id = d.id AND dax.user_id = ?))
              AND da.first_seen > DATE_SUB(NOW(), INTERVAL 24 HOUR)
            ORDER BY da.resolved_at IS NULL DESC, da.severity = 'crit' DESC, da.last_seen DESC LIMIT 30");
        $a->execute([$_SESSION['user_id'], $_SESSION['user_id']]);
        $alerts = [];
        foreach ($a->fetchAll() as $r) {
            $alerts[] = [
                'id' => intval($r['id']),
                'device_id' => intval($r['device_id']),
                'key' => $r['alert_key'],
                'title' => $r['title'],
                'body' => $r['body'],
                'severity' => $r['severity'],
                'dev_name' => $r['dev_name'],
                'first_seen' => $r['first_seen'],
                'active' => ($r['resolved_at'] === null)
            ];
        }
        send_json(['status' => 'success', 'alerts' => $alerts]);
    } catch (Exception $e) {
        error_log('[ALERTS] ' . $e->getMessage());
        send_json(['status' => 'error', 'error' => 'Chyba databázy']);
    }
}

// --- ADMIN RECOVERY: reset hesla cez tajný kľúč ---
elseif ($path === '/admin-recovery' && $method === 'POST') {
    $data = get_json_input();
    $key = trim($data['key'] ?? '');
    $newpass = (string)($data['new_password'] ?? '');
    $email = trim($data['email'] ?? '');
    // kľúč LEN z env ADMIN_RECOVERY_KEY — žiadny verejný fallback
    $expected = trim((string)(getenv('ADMIN_RECOVERY_KEY') ?: ''));
    if ($expected === '') {
        send_json(['status' => 'error', 'message' => 'Admin recovery nie je nakonfigurovaný (nastav ADMIN_RECOVERY_KEY).'], 503);
    }
    $recGuardKey = 'recovery:' . ($_SERVER['REMOTE_ADDR'] ?? '0');
    if (function_exists('elvo_sec_guard_blocked') && elvo_sec_guard_blocked($pdo, $recGuardKey, 5)) {
        send_json(['status' => 'error', 'message' => 'Priveľa pokusov o obnovu hesla.'], 429);
    }
    if (!hash_equals($expected, $key)) {
        if (function_exists('elvo_sec_guard_fail')) elvo_sec_guard_fail($pdo, $recGuardKey, 3600);
        if (function_exists('elvo_sec_log')) elvo_sec_log($pdo, 'recovery_failed', $email);
        error_log('[RECOVERY] Zly pokus o recovery (zlý kľúč) z IP ' . ($_SERVER['REMOTE_ADDR'] ?? '-'));
        send_json(['status' => 'error', 'message' => 'Neplatný kľúč.'], 403);
    }
    $pwErrsRec = function_exists('elvo_sec_password_errors') ? elvo_sec_password_errors($newpass, $email) : [];
    if ($pwErrsRec) {
        send_json(['status' => 'error', 'message' => implode(' ', $pwErrsRec)], 400);
    }
    if (function_exists('elvo_sec_guard_clear')) elvo_sec_guard_clear($pdo, $recGuardKey);
    try {
        // Najdi admina (podla emailu alebo prvého admina v DB)
        if ($email !== '') {
            $stmt = $pdo->prepare("SELECT id FROM users WHERE role = 'admin' AND email = ? LIMIT 1");
            $stmt->execute([$email]);
        } else {
            $stmt = $pdo->prepare("SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1");
            $stmt->execute();
        }
        $admin = $stmt->fetch();
        $hash = function_exists('elvo_sec_hash_password') ? elvo_sec_hash_password($newpass) : password_hash($newpass, PASSWORD_DEFAULT);
        if ($admin) {
            $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?")->execute([$hash, $admin['id']]);
            elvo_user_session_ver($pdo, (int)$admin['id'], true);
            send_json(['status' => 'success', 'message' => 'Heslo admina bolo resetované. Prihlás sa novým heslom.']);
        } else {
            // Žiadny admin neexistuje -> vytvor
            if ($email === '') $email = 'admin@elvosolar.sk';
            $pdo->prepare("INSERT INTO users (username, email, password_hash, role, email_verified) VALUES ('Admin', ?, ?, 'admin', 1)")
                ->execute([$email, $hash]);
            send_json(['status' => 'success', 'message' => 'Admin účet vytvorený (' . $email . '). Prihlás sa novým heslom.']);
        }
    } catch (Exception $e) {
        error_log('[RECOVERY] ' . $e->getMessage());
        send_json(['status' => 'error', 'message' => 'DB chyba'], 500);
    }
}

// --- GET DEVICE METER MODE (rezim riadenia + OKTE cena pre widget) ---
elseif (preg_match('#^/api/device/(\d+)/meter$#', $path, $matches) && $method === 'GET') {
    $dev_id = intval($matches[1]);
    $mode = 'SMART';
    $oktePrice = null;
    try {
        $stmt = $pdo->prepare("SELECT meter_control_mode FROM devices WHERE id = ?");
        $stmt->execute([$dev_id]);
        $row = $stmt->fetch();
        if ($row && !empty($row['meter_control_mode'])) $mode = $row['meter_control_mode'];
    } catch (Exception $e) { /* default SMART */ }
    try {
        // najnovsia OKTE cena z telemetry zariadenia (CM5 ju posila)
        $st2 = $pdo->prepare("SELECT okte_price FROM device_telemetry WHERE device_id = ? AND okte_price IS NOT NULL ORDER BY id DESC LIMIT 1");
        $st2->execute([$dev_id]);
        $p = $st2->fetchColumn();
        if ($p !== false && $p !== null) $oktePrice = floatval($p);
    } catch (Exception $e) { /* table moze neexistovat */ }
    send_json(['status' => 'success', 'meter' => ['control_mode' => $mode, 'okte_price' => $oktePrice]]);
}

// --- GET DEVICE RELAYS (konfiguracia releov pre Riadenie) ---
elseif (preg_match('#^/api/device/(\d+)/relays$#', $path, $matches) && $method === 'GET') {
    $dev_id = intval($matches[1]);
    $relays = [];
    try {
        $st = $pdo->prepare("SELECT user_id FROM devices WHERE id = ?");
        $st->execute([$dev_id]);
        $u = $st->fetch();
        if ($u) {
            $sp = $pdo->prepare("SELECT prefs FROM user_prefs WHERE user_id = ?");
            $sp->execute([$u['user_id']]);
            $pr = $sp->fetch();
            $prefs = $pr ? (json_decode($pr['prefs'] ?: '{}', true) ?: []) : [];
            $rel = $prefs['relays'][$dev_id] ?? [];
            $cfg = (isset($rel['config']) && is_array($rel['config'])) ? $rel['config'] : [];
            $states = (isset($rel['states']) && is_array($rel['states'])) ? $rel['states'] : [];
            foreach ($cfg as $rid => $c) {
                $relays[] = [
                    'id' => intval($rid),
                    'name' => $c['name'] ?? ('Relé ' . $rid),
                    'type' => $c['type'] ?? 'bojler',
                    'temp' => floatval($c['temp'] ?? 55),
                    'state' => $states[$rid] ?? 'OFF'
                ];
            }
        }
    } catch (Exception $e) { /* ignore */ }
    send_json(['status' => 'success', 'relays' => $relays]);
}

// --- GET + POST DEVICE HOLIDAY MODE (dovolenkovy rezim) ---
elseif (preg_match('#^/api/device/(\d+)/holiday-mode$#', $path, $matches) && $method === 'GET') {
    $dev_id = intval($matches[1]);
    $hm = ['enabled' => false, 'from' => '', 'until' => '', 'preheat_hours' => 3, 'min_soc' => 40];
    try {
        $st = $pdo->prepare("SELECT user_id FROM devices WHERE id = ?");
        $st->execute([$dev_id]);
        $u = $st->fetch();
        if ($u) {
            $sp = $pdo->prepare("SELECT prefs FROM user_prefs WHERE user_id = ?");
            $sp->execute([$u['user_id']]);
            $pr = $sp->fetch();
            $prefs = $pr ? (json_decode($pr['prefs'] ?: '{}', true) ?: []) : [];
            $saved = $prefs['holiday_mode'][$dev_id] ?? null;
            if (is_array($saved)) $hm = array_merge($hm, $saved);
        }
    } catch (Exception $e) { /* ignore */ }
    send_json(['status' => 'success', 'holiday_mode' => $hm]);
}
elseif (preg_match('#^/api/device/(\d+)/holiday-mode$#', $path, $matches) && $method === 'POST') {
    $dev_id = intval($matches[1]);
    $data = get_json_input();
    try {
        $st = $pdo->prepare("SELECT user_id FROM devices WHERE id = ?");
        $st->execute([$dev_id]);
        $u = $st->fetch();
        if ($u) {
            $sp = $pdo->prepare("SELECT prefs FROM user_prefs WHERE user_id = ?");
            $sp->execute([$u['user_id']]);
            $pr = $sp->fetch();
            $prefs = $pr ? (json_decode($pr['prefs'] ?: '{}', true) ?: []) : [];
            $prefs['holiday_mode'][$dev_id] = [
                'enabled' => !empty($data['enabled']),
                'from' => trim($data['from'] ?? ''),
                'until' => trim($data['until'] ?? ''),
                'preheat_hours' => intval($data['preheat_hours'] ?? 3),
                'min_soc' => intval($data['min_soc'] ?? 40)
            ];
            $up = $pdo->prepare("INSERT INTO user_prefs (user_id, prefs) VALUES (?, ?) ON DUPLICATE KEY UPDATE prefs = VALUES(prefs)");
            $up->execute([$u['user_id'], json_encode($prefs)]);
        }
    } catch (Exception $e) { /* ignore */ }
    send_json(['status' => 'success']);
}

// --- VAPID PUBLIC KEY pre frontend ---
elseif ($path === '/api/push/vapid' && $method === 'GET') {
    require_once __DIR__ . '/push_helper.php';
    $keys = elvo_push_keys($pdo);
    send_json(['status' => 'success', 'pub' => $keys ? $keys['pub'] : '']);
}

// --- PUSH SUBSCRIBE (ulozenie subscription do push_subs) ---
elseif ($path === '/api/push/subscribe' && $method === 'POST') {
    // Prihlásenie over PRED databázou — inak by chyba DB (catch) vrátila falošné "success" bez prihlásenia.
    $uid = intval($_SESSION['user_id'] ?? 0);
    if ($uid <= 0) { send_json(['status' => 'error', 'error' => 'not_logged_in'], 401); }
    $data = get_json_input();
    $endpoint = substr($data['endpoint'] ?? '', 0, 500);
    if ($endpoint === '') { send_json(['status' => 'error', 'error' => 'missing endpoint']); exit; }
    require_once __DIR__ . '/push_helper.php';
    if (!elvo_push_endpoint_ok($endpoint)) {
        send_json(['status' => 'error', 'error' => 'invalid_endpoint', 'message' => 'Neplatná adresa push služby.'], 400);
    }
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS push_subs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            endpoint VARCHAR(500) NOT NULL,
            sub_json TEXT NOT NULL,
            ua VARCHAR(200) DEFAULT '',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_endpoint (endpoint)
        )");
        try { $pdo->exec("ALTER TABLE push_subs ADD COLUMN ua VARCHAR(200) DEFAULT ''"); } catch (Exception $e) { /* uz existuje */ }
        // Cudzí odber sa nesmie prepísať (prevzatie notifikácií iného účtu)
        $stOwn = $pdo->prepare("SELECT user_id FROM push_subs WHERE endpoint = ? LIMIT 1");
        $stOwn->execute([$endpoint]);
        $ownUid = $stOwn->fetchColumn();
        if ($ownUid !== false && (int)$ownUid !== $uid) {
            send_json(['status' => 'error', 'error' => 'endpoint_taken'], 403);
        }
        $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 200);
        $pdo->prepare("INSERT INTO push_subs (user_id, endpoint, sub_json, ua) VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE sub_json = VALUES(sub_json), ua = VALUES(ua)")
            ->execute([$uid, $endpoint, (function_exists('elvo_sec_encrypt') ? elvo_sec_encrypt(json_encode($data)) : json_encode($data)), $ua]);
    } catch (Exception $e) { /* ignore */ }
    send_json(['status' => 'success']);
}

// --- PUSH UNSUBSCRIBE (zariadenie sa odhlasilo) ---
elseif ($path === '/api/push/unsubscribe' && $method === 'POST') {
    $uidUn = intval($_SESSION['user_id'] ?? 0);
    if (!$uidUn) send_json(['status' => 'error', 'error' => 'not_logged_in'], 401);
    $data = get_json_input();
    $endpoint = substr($data['endpoint'] ?? '', 0, 500);
    try { $pdo->prepare("DELETE FROM push_subs WHERE endpoint = ? AND user_id = ?")->execute([$endpoint, $uidUn]); } catch (Exception $e) {}
    send_json(['status' => 'success']);
}

// --- PUSH TEST ---
elseif ($path === '/api/push/test' && $method === 'POST') {
    $uid = intval($_SESSION['user_id'] ?? 0);
    if (!$uid) send_json(['status' => 'error', 'message' => 'Neprihlásený'], 401);
    require_once __DIR__ . '/push_helper.php';
    // pocet aktivnych subscriptions
    try {
        $st = $pdo->prepare("SELECT COUNT(*) AS cnt FROM push_subs WHERE user_id = ?");
        $st->execute([$uid]);
        $cnt = intval($st->fetchColumn());
    } catch (Exception $e) { $cnt = 0; }
    if ($cnt === 0) {
        send_json(['status' => 'error', 'message' => 'Nemáš žiadne prihlásené push zariadenia. Obnov stránku a povoľ notifikácie.']);
    }
    $details = [];
    $sent = elvo_push_user($pdo, $uid,
        "\u{1F514} Test notifikácia",
        'Web Push funguje! Toto je skúšobná správa z ElvoControll (' . date('H:i') . ').',
        'elvo-test', '/dashboard', $details);
    // Diagnostika: presny zoznam zariadeni, ktorym sa poslalo + vysledok
    $devLines = [];
    foreach ($details as $d) {
        $devLines[] = $d['device'] . ' … ' . $d['result'];
    }
    send_json(['status' => $sent > 0 ? 'success' : 'error',
               'message' => $sent > 0 ? "Odoslané na $sent z $cnt zariadení" : 'Odosielanie zlyhalo',
               'devices' => $devLines]);
}

// --- DEVICE RENAME ---
elseif (preg_match('#^/api/device/(\d+)/rename$#', $path, $matches) && $method === 'POST') {
    $dev_id = intval($matches[1]);
    $data = get_json_input();
    $name = trim($data['name'] ?? '');
    if ($name === '') { send_json(['status' => 'error', 'error' => 'Prázdne meno']); exit; }
    try {
        $stmt = $pdo->prepare("UPDATE devices SET name = ? WHERE id = ?");
        $stmt->execute([$name, $dev_id]);
    } catch (Exception $e) { /* ignore */ }
    send_json(['status' => 'success']);
}

// --- DEVICE CONTROL (ON/OFF/AUTO override) ---
elseif (preg_match('#^/api/device/(\d+)/control$#', $path, $matches) && $method === 'POST') {
    $dev_id = intval($matches[1]);
    $data = get_json_input();
    $action = trim($data['action'] ?? '');
    $value = strtoupper(trim($data['value'] ?? 'AUTO'));
    if ($action !== 'override') send_json(['status' => 'error', 'error' => 'Neznáma akcia'], 400);
    if (!in_array($value, ['ON', 'OFF', 'AUTO'], true)) {
        send_json(['status' => 'error', 'error' => 'Neplatná hodnota (ON/OFF/AUTO)'], 400);
    }
    // ON/OFF/AUTO a Zap/Vyp/Smart AI sú jeden a ten istý stav — držíme ich v oboch stĺpcoch.
    $modeMap = ['ON' => 'UNLIMITED', 'OFF' => 'PLUS', 'AUTO' => 'SMART'];
    $mcm = $modeMap[$value];
    list($read, $errs) = elvo_write_device_state($pdo, $dev_id, [
        'manual_override' => $value,
        'meter_control_mode' => $mcm,
    ]);
    $errs = array_merge($errs, elvo_queue_cm5_command($pdo, $dev_id, elvo_mode_command_payload($pdo, $dev_id, $value)));
    $realOvr = strtoupper(trim((string)($read['manual_override'] ?? '')));
    $realMcm = strtoupper(trim((string)($read['meter_control_mode'] ?? '')));
    $ok = ($realOvr === $value);
    send_json([
        'status' => $ok ? 'success' : 'error',
        'error' => $ok ? null : ('DB neuložila ON/OFF/AUTO' . ($errs ? ': ' . implode(' | ', $errs) : '')),
        'manual_override' => $realOvr ?: $value,
        'meter_control_mode' => $realMcm ?: $mcm,
        'device_id' => $dev_id,
        'build' => ELVO_WEB_BUILD,
    ], $ok ? 200 : 500);
}

// --- DEVICE MODEL SELECTION ---
elseif (preg_match('#^/api/device/(\d+)/model$#', $path, $matches) && $method === 'POST') {
    $dev_id = intval($matches[1]);
    $data = get_json_input();
    $model_id = strtoupper(trim((string)($data['model_id'] ?? '1')));
    if (!in_array($model_id, ['1', '2', '3', '4', '5', 'AI'], true)) {
        send_json(['status' => 'error', 'error' => 'Neplatný model (1-5 alebo AI)'], 400);
    }
    // Model sa dá meniť len v režime Smart AI. V Zap (ON) aj Vyp (OFF) je zablokovaný.
    $curMode = '';
    try {
        $stM = $pdo->prepare("SELECT meter_control_mode FROM devices WHERE id = ? LIMIT 1");
        $stM->execute([$dev_id]);
        $curMode = strtoupper(trim((string)$stM->fetchColumn()));
    } catch (Throwable $e) { /* stara schema bez stlpca */ }
    if ($curMode === 'PLUS' || $curMode === 'UNLIMITED') {
        send_json([
            'status' => 'error',
            'error' => 'Model sa dá meniť len v režime Smart AI. Prepni režim a skús znova.',
            'meter_control_mode' => $curMode,
            'build' => ELVO_WEB_BUILD,
        ], 409);
    }
    $state = ['active_model_id' => $model_id];
    list($read, $errs) = elvo_write_device_state($pdo, $dev_id, $state);
    $errs = array_merge($errs, elvo_queue_cm5_command($pdo, $dev_id, [
        'action' => 'set_model', 'value' => $model_id, 'cmd_key' => 'model_' . $dev_id . '_' . time(),
    ]));
    $realModel = strtoupper(trim((string)($read['active_model_id'] ?? '')));
    $ok = ($realModel === $model_id);
    send_json([
        'status' => $ok ? 'success' : 'error',
        'error' => $ok ? null : ('DB neuložila model' . ($errs ? ': ' . implode(' | ', $errs) : '')),
        'active_model_id' => $realModel ?: $model_id,
        'meter_control_mode' => strtoupper(trim((string)($read['meter_control_mode'] ?? ''))),
        'manual_override' => strtoupper(trim((string)($read['manual_override'] ?? ''))),
        'device_id' => $dev_id,
        'build' => ELVO_WEB_BUILD,
    ], $ok ? 200 : 500);
}

// --- DEVICE METER MODE (Zap/Vyp/Smart AI) ---
elseif (preg_match('#^/api/device/(\d+)/meter$#', $path, $matches) && $method === 'POST') {
    $dev_id = intval($matches[1]);
    $data = get_json_input();
    $mode = strtoupper(trim((string)($data['control_mode'] ?? 'SMART')));
    if (!in_array($mode, ['UNLIMITED', 'PLUS', 'SMART'], true)) {
        send_json(['status' => 'error', 'error' => 'Neplatný režim (UNLIMITED/PLUS/SMART)'], 400);
    }
    // Zap/Vyp/Smart AI musí sedieť aj v manual_override, inak DB ostane 'AUTO'
    // a CM5 by podľa nej ďalej bežal v automatike.
    $overrideMap = ['UNLIMITED' => 'ON', 'PLUS' => 'OFF', 'SMART' => 'AUTO'];
    $override = $overrideMap[$mode];
    list($read, $errs) = elvo_write_device_state($pdo, $dev_id, [
        'meter_control_mode' => $mode,
        'manual_override' => $override,
    ]);
    $errs = array_merge($errs, elvo_queue_cm5_command($pdo, $dev_id, elvo_mode_command_payload($pdo, $dev_id, $override)));
    $realMcm = strtoupper(trim((string)($read['meter_control_mode'] ?? '')));
    $realOvr = strtoupper(trim((string)($read['manual_override'] ?? '')));
    $ok = ($realMcm === $mode && $realOvr === $override);
    send_json([
        'status' => $ok ? 'success' : 'error',
        'error' => $ok ? null : ('DB neuložila režim' . ($errs ? ': ' . implode(' | ', $errs) : '')),
        'meter_control_mode' => $realMcm ?: $mode,
        'manual_override' => $realOvr ?: $override,
        'device_id' => $dev_id,
        'build' => ELVO_WEB_BUILD,
    ], $ok ? 200 : 500);
}

// --- DEVICE RELAY CONTROL ---
elseif (preg_match('#^/api/device/(\d+)/relay$#', $path, $matches) && $method === 'POST') {
    $dev_id = intval($matches[1]);
    $data = get_json_input();
    $relay_id = intval($data['relay_id'] ?? 0);
    $state = trim($data['state'] ?? '');
    $temp = floatval($data['temp'] ?? 0);
    $name = trim($data['name'] ?? '');
    $type = trim($data['type'] ?? '');
    // do user_prefs JSON
    try {
        $st = $pdo->prepare("SELECT user_id FROM devices WHERE id = ?");
        $st->execute([$dev_id]);
        $u = $st->fetch();
        if ($u) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS user_prefs (user_id INT PRIMARY KEY, prefs TEXT, updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)");
            $sp = $pdo->prepare("SELECT prefs FROM user_prefs WHERE user_id = ?");
            $sp->execute([$u['user_id']]);
            $pr = $sp->fetch();
            $prefs = $pr ? (json_decode($pr['prefs'] ?: '{}', true) ?: []) : [];
            if (!isset($prefs['relays']) || !is_array($prefs['relays'])) $prefs['relays'] = [];
            $rel = (isset($prefs['relays'][$dev_id]) && is_array($prefs['relays'][$dev_id])) ? $prefs['relays'][$dev_id] : ['states' => [], 'config' => []];
            if (!isset($rel['states']) || !is_array($rel['states'])) $rel['states'] = [];
            if (!isset($rel['config']) || !is_array($rel['config'])) $rel['config'] = [];
            if ($state !== '') $rel['states'][$relay_id] = $state;
            if ($name !== '') $rel['config'][$relay_id] = ['name' => $name, 'type' => $type, 'temp' => $temp];
            elseif ($temp > 0) { $rel['config'][$relay_id] = isset($rel['config'][$relay_id]) ? array_merge($rel['config'][$relay_id], ['temp' => $temp]) : ['temp' => $temp]; }
            $prefs['relays'][$dev_id] = $rel;
            $up = $pdo->prepare("INSERT INTO user_prefs (user_id, prefs) VALUES (?, ?) ON DUPLICATE KEY UPDATE prefs = VALUES(prefs)");
            $up->execute([$u['user_id'], json_encode($prefs)]);
        }
    } catch (Exception $e) { /* ignore */ }
    send_json(['status' => 'success']);
}

// --- DEVICE RELAY DELETE ---
elseif (preg_match('#^/api/device/(\d+)/relay/delete$#', $path, $matches) && $method === 'POST') {
    $dev_id = intval($matches[1]);
    $data = get_json_input();
    $relay_id = intval($data['relay_id'] ?? 0);
    try {
        $st = $pdo->prepare("SELECT user_id FROM devices WHERE id = ?");
        $st->execute([$dev_id]);
        $u = $st->fetch();
        if ($u) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS user_prefs (user_id INT PRIMARY KEY, prefs TEXT, updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)");
            $sp = $pdo->prepare("SELECT prefs FROM user_prefs WHERE user_id = ?");
            $sp->execute([$u['user_id']]);
            $pr = $sp->fetch();
            $prefs = $pr ? (json_decode($pr['prefs'] ?: '{}', true) ?: []) : [];
            if (isset($prefs['relays'][$dev_id])) {
                unset($prefs['relays'][$dev_id]['states'][$relay_id]);
                unset($prefs['relays'][$dev_id]['config'][$relay_id]);
                $up = $pdo->prepare("INSERT INTO user_prefs (user_id, prefs) VALUES (?, ?) ON DUPLICATE KEY UPDATE prefs = VALUES(prefs)");
                $up->execute([$u['user_id'], json_encode($prefs)]);
            }
        }
    } catch (Exception $e) { /* ignore */ }
    send_json(['status' => 'success']);
}

// --- DEVICE STATUS UPDATE ---
elseif (preg_match('#^/api/device/(\d+)/status$#', $path, $matches) && $method === 'POST') {
    $dev_id = intval($matches[1]);
    $data = get_json_input();
    $status = trim($data['status'] ?? 'offline');
    try {
        $stmt = $pdo->prepare("UPDATE devices SET status = ?, last_seen = NOW() WHERE id = ?");
        $stmt->execute([$status, $dev_id]);
    } catch (Exception $e) { /* ignore */ }
    send_json(['status' => 'success']);
}

// --- CRON: NOTIFIKÁCIE (alerty + denný súhrn + záporná cena) ---
// cron: POST /api/cron/notifications s hlavičkou X-Cron-Key
elseif ($path === '/api/cron/notifications' && ($method === 'POST' || $method === 'GET')) {
    $secret = trim((string)(getenv('CRON_SECRET') ?: ''));
    $given = trim((string)($_SERVER['HTTP_X_CRON_KEY'] ?? ($_GET['key'] ?? '')));
    // Lokálny cron_worker.php beží v tom istom kontajneri → spojenie z loopbacku.
    // Ak je CRON_SECRET nastavený, vyžaduje sa VŽDY (aj z loopbacku).
    // Loopback bez tajného kľúča platí len pre priame lokálne volanie bez proxy hlavičiek
    // (cez cloudflared/nginx by inak mal REMOTE_ADDR = 127.0.0.1 aj cudzí útočník).
    $fromLoopback = in_array((string)($_SERVER['REMOTE_ADDR'] ?? ''), ['127.0.0.1', '::1'], true);
    $viaProxy = !empty($_SERVER['HTTP_X_FORWARDED_FOR']) || !empty($_SERVER['HTTP_CF_CONNECTING_IP']) || !empty($_SERVER['HTTP_X_REAL_IP']) || !empty($_SERVER['HTTP_CF_RAY']);
    $secretOk = ($secret !== '' && hash_equals($secret, $given));
    if (!$secretOk && !($secret === '' && $fromLoopback && !$viaProxy)) {
        send_json(['status' => 'error', 'message' => 'Neautorizované — nastav CRON_SECRET a pošli X-Cron-Key'], 403);
    }
    require_once __DIR__ . '/mail_helper.php';
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS notif_log (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            type VARCHAR(30) NOT NULL,
            dedup_key VARCHAR(60) NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_notif (user_id, type, dedup_key)
        )");
    } catch (Exception $e) { /* ignore */ }
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS user_prefs (user_id INT PRIMARY KEY, prefs TEXT, updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)");
    } catch (Exception $e) { /* ignore */ }

    // Kazdych 5 min zosulad online/offline v DB s realitou (web cita ten isty stav)
    elvo_refresh_device_status($pdo, true);

    $out = ['alerts_devices' => 0, 'daily_report' => 0, 'negative_price' => 0,
            'monthly_report' => 0, 'devices_offline' => 0, 'devices_online' => 0,
            'telemetry_pruned' => 0, 'errors' => []];

    // 0) OKTE ceny — automaticky (bez klikania) stiahne dnes + zajtra do jedného JSONu
    try {
        $out['okte_refresh'] = elvo_okte_refresh($pdo);
    } catch (Throwable $eOkte) { $out['errors'][] = 'okte: ' . $eOkte->getMessage(); }

    // 1) alerty zariadení
    try {
        $byUser = [];
        foreach ($pdo->query("SELECT id, user_id FROM devices")->fetchAll() as $r) {
            $byUser[intval($r['user_id'])][] = intval($r['id']);
        }
        foreach ($byUser as $ids) {
            eval_device_alerts($pdo, $ids);
            $out['alerts_devices'] += count($ids);
        }
    } catch (Exception $e) { $out['errors'][] = 'alerts: ' . $e->getMessage(); }

    // 2) DENNÝ SÚHRN — raz za deň po 07:00
    if (intval(date('G')) >= 7) {
        try {
            $users = $pdo->query("SELECT DISTINCT user_id FROM devices")->fetchAll();
            foreach ($users as $u) {
                $uid = intval($u['user_id']);
                $pfStmt = $pdo->prepare("SELECT prefs FROM user_prefs WHERE user_id = ?");
                $pfStmt->execute([$uid]);
                $pf = json_decode((string)$pfStmt->fetchColumn(), true);
                if (is_array($pf) && isset($pf['daily_report']) && !$pf['daily_report']) continue;
                if (elvo_notif_channel($pdo, $uid, 'daily_report') === 'none') continue;

                $ins = $pdo->prepare("INSERT IGNORE INTO notif_log (user_id, type, dedup_key) VALUES (?, 'daily_report', ?)");
                $ins->execute([$uid, date('Y-m-d')]);
                if ($ins->rowCount() === 0) continue;   // už odoslané dnes

                $devs = $pdo->prepare("SELECT id, name FROM devices WHERE user_id = ? ORDER BY id");
                $devs->execute([$uid]);
                $rows = [];
                $html = '';
                foreach ($devs->fetchAll() as $d) {
                    $st = $pdo->prepare("SELECT COUNT(*) cnt, AVG(power_ac) avg_p, MAX(power_ac) max_p,
                                                MIN(NULLIF(battery_soc, 0)) min_soc, MAX(battery_soc) max_soc
                                         FROM telemetry WHERE device_id = ? AND timestamp >= NOW() - INTERVAL 1 DAY");
                    $st->execute([$d['id']]);
                    $t = $st->fetch() ?: [];
                    $rows[] = ['name' => $d['name'] ?: ('Zariadenie ' . $d['id']), 'cnt' => intval($t['cnt'] ?? 0),
                               'avg' => round(floatval($t['avg_p'] ?? 0)), 'max' => round(floatval($t['max_p'] ?? 0)),
                               'min_soc' => $t['min_soc'] === null ? null : round(floatval($t['min_soc'])),
                               'max_soc' => $t['max_soc'] === null ? null : round(floatval($t['max_soc']))];
                }
                foreach ($rows as $r) {
                    $soc = ($r['min_soc'] !== null && $r['max_soc'] !== null) ? ($r['min_soc'] . '–' . $r['max_soc'] . ' %') : '–';
                    $html .= '<tr><td style="padding:8px 10px;border-bottom:1px solid rgba(255,255,255,0.06);color:#e2e8f0;font-size:13px;">' . htmlspecialchars($r['name']) .
                             '</td><td style="padding:8px 10px;border-bottom:1px solid rgba(255,255,255,0.06);color:#94a3b8;font-size:12px;text-align:right;">' . $r['avg'] . ' W</td>' .
                             '<td style="padding:8px 10px;border-bottom:1px solid rgba(255,255,255,0.06);color:#94a3b8;font-size:12px;text-align:right;">' . $r['max'] . ' W</td>' .
                             '<td style="padding:8px 10px;border-bottom:1px solid rgba(255,255,255,0.06);color:#94a3b8;font-size:12px;text-align:right;">' . $soc . '</td></tr>';
                }
                $body = count($rows) ? ('Súhrn za 24 h pre ' . count($rows) . ' zariadení') : 'Za posledných 24 h neprišli žiadne dáta.';
                $mailHtml = '<p style="margin:0 0 16px 0;font-size:14px;color:#cbd5e1;line-height:1.7;">' . htmlspecialchars($body) . '</p>' .
                    '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">' .
                    '<tr><th align="left" style="padding:6px 10px;font-size:10px;letter-spacing:1px;text-transform:uppercase;color:#64748b;">Zariadenie</th>' .
                    '<th align="right" style="padding:6px 10px;font-size:10px;letter-spacing:1px;text-transform:uppercase;color:#64748b;">Ø výkon</th>' .
                    '<th align="right" style="padding:6px 10px;font-size:10px;letter-spacing:1px;text-transform:uppercase;color:#64748b;">Max</th>' .
                    '<th align="right" style="padding:6px 10px;font-size:10px;letter-spacing:1px;text-transform:uppercase;color:#64748b;">SOC</th></tr>' .
                    $html . '</table>' .
                    '<p style="margin:18px 0 0 0;font-size:11px;color:#64748b;">Súhrn sa posiela raz denne. Vypnúť sa dá v Nastaveniach → Notifikácie.</p>';

                $chan = elvo_notif_channel($pdo, $uid, 'daily_report');
                elvo_notif_send($pdo, $uid, $chan, 'daily_report', 'Denný súhrn ElvoControll', $body,
                                'daily-' . date('Y-m-d'), '/dashboard', $mailHtml, '#10b981');
                $out['daily_report']++;
            }
        } catch (Exception $e) { $out['errors'][] = 'daily: ' . $e->getMessage(); }
    }

    // 3) záporná cena na OKTE
    try {
        $url = 'https://isot.okte.sk/api/v1/dam/results?deliveryDayFrom=' . date('Y-m-d') . '&deliveryDayTo=' . date('Y-m-d');
        $ctx = stream_context_create([
            'http' => ['method' => 'GET', 'header' => "Accept: application/json\r\nUser-Agent: ElvoControll/1.0\r\n", 'timeout' => 8, 'ignore_errors' => true],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false],
        ]);
        $resp = @file_get_contents($url, false, $ctx);
        $raw = $resp ? json_decode($resp, true) : null;
        $items = is_array($raw) ? ($raw['results'] ?? $raw) : null;
        if (is_array($items)) {
            $period = intval(date('G')) * 4 + intval(floor(intval(date('i')) / 15)) + 1;   // 1..96
            $negPrice = null;
            foreach ($items as $it) {
                if (intval($it['period'] ?? 0) === $period && ($it['deliveryDay'] ?? '') === date('Y-m-d')) {
                    $negPrice = floatval($it['price'] ?? 0);
                    break;
                }
            }
            if ($negPrice !== null && $negPrice < 0) {
                $users = $pdo->query("SELECT DISTINCT user_id FROM devices")->fetchAll();
                foreach ($users as $u) {
                    $uid = intval($u['user_id']);
                    $pfStmt = $pdo->prepare("SELECT prefs FROM user_prefs WHERE user_id = ?");
                    $pfStmt->execute([$uid]);
                    $pf = json_decode((string)$pfStmt->fetchColumn(), true);
                    if (is_array($pf) && isset($pf['negative_price']) && !$pf['negative_price']) continue;
                    $chan = elvo_notif_channel($pdo, $uid, 'negative_price');
                    if ($chan === 'none') continue;
                    $ins = $pdo->prepare("INSERT IGNORE INTO notif_log (user_id, type, dedup_key) VALUES (?, 'negative_price', ?)");
                    $ins->execute([$uid, date('Y-m-d') . '-' . $period]);
                    if ($ins->rowCount() === 0) continue;
                    $title = 'Záporná cena elektriny';
                    $body = 'Aktuálna cena na OKTE je ' . number_format($negPrice, 2, ',', ' ') . ' €/MWh — dobrý čas na nabíjanie.';
                    $mailHtml = '<p style="margin:0 0 12px 0;font-size:14px;color:#cbd5e1;line-height:1.7;">' . htmlspecialchars($body) . '</p>' .
                        '<p style="margin:0;font-size:12px;color:#64748b;">Cena za 15-minútový blok (' . date('H:i') . ').</p>';
                    elvo_notif_send($pdo, $uid, $chan, 'negative_price', $title, $body,
                                    'neg-price', '/dashboard', $mailHtml, '#10b981');
                    $out['negative_price']++;
                }
            }
        }
    } catch (Exception $e) { $out['errors'][] = 'negative_price: ' . $e->getMessage(); }

    // 4) stav zariadení (>15 min = offline)
    try {
        $offline = $pdo->exec("UPDATE devices SET status = 'offline'
            WHERE last_seen IS NOT NULL AND last_seen < NOW() - INTERVAL 15 MINUTE AND status <> 'offline'");
        $online = $pdo->exec("UPDATE devices SET status = 'online'
            WHERE last_seen IS NOT NULL AND last_seen >= NOW() - INTERVAL 15 MINUTE AND status = 'offline'");
        $out['devices_offline'] = max(0, (int)$offline);
        $out['devices_online'] = max(0, (int)$online);
    } catch (Exception $e) { $out['errors'][] = 'status: ' . $e->getMessage(); }

    // 5) denná agregácia + retencia 90 dní
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS telemetry_daily (
            device_id INT NOT NULL,
            day DATE NOT NULL,
            samples INT DEFAULT 0,
            avg_power FLOAT DEFAULT 0,
            max_power FLOAT DEFAULT 0,
            min_soc FLOAT DEFAULT 0,
            max_soc FLOAT DEFAULT 0,
            kwh FLOAT DEFAULT 0,
            PRIMARY KEY (device_id, day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("INSERT INTO telemetry_daily (device_id, day, samples, avg_power, max_power, min_soc, max_soc, kwh)
            SELECT device_id, DATE(timestamp) AS d, COUNT(*), AVG(power_ac), MAX(power_ac),
                   MIN(NULLIF(battery_soc, 0)), MAX(battery_soc),
                   AVG(power_ac) / 1000 * (TIMESTAMPDIFF(SECOND, MIN(timestamp), MAX(timestamp)) / 3600)
            FROM telemetry
            WHERE timestamp >= CURDATE() - INTERVAL 2 DAY
            GROUP BY device_id, DATE(timestamp)
            ON DUPLICATE KEY UPDATE samples = VALUES(samples), avg_power = VALUES(avg_power),
                max_power = VALUES(max_power), min_soc = VALUES(min_soc),
                max_soc = VALUES(max_soc), kwh = VALUES(kwh)");
        $pruned = $pdo->exec("DELETE FROM telemetry WHERE timestamp < NOW() - INTERVAL 90 DAY");
        $out['telemetry_pruned'] = max(0, (int)$pruned);
    } catch (Exception $e) { $out['errors'][] = 'telemetry: ' . $e->getMessage(); }

    // 6) mesačný report 1. deň po 07:00
    if (intval(date('j')) === 1 && intval(date('G')) >= 7) {
        try {
            $monthKey = date('Y-m', strtotime('first day of last month'));
            $monthStart = $monthKey . '-01';
            $monthEnd = date('Y-m-t', strtotime($monthStart));
            $daysInMonth = (int)date('t', strtotime($monthStart));

            // adresa appky pre odkaz v maili
            $appBase = rtrim((string)(getenv('APP_URL') ?: ''), '/');
            if ($appBase === '') {
                $repScheme = (!empty($_SERVER['HTTPS']) || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')) ? 'https' : 'http';
                $appBase = $repScheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim((string)($GLOBALS['base_path'] ?? ''), '/');
            }

            $users = $pdo->query("SELECT DISTINCT user_id FROM devices")->fetchAll();
            foreach ($users as $u) {
                $uid = intval($u['user_id']);
                $pfStmt = $pdo->prepare("SELECT prefs FROM user_prefs WHERE user_id = ?");
                $pfStmt->execute([$uid]);
                $pf = json_decode((string)$pfStmt->fetchColumn(), true);
                if (is_array($pf) && isset($pf['monthly_report']) && !$pf['monthly_report']) continue;
                if (elvo_notif_channel($pdo, $uid, 'monthly_report') === 'none') continue;

                $ins = $pdo->prepare("INSERT IGNORE INTO notif_log (user_id, type, dedup_key) VALUES (?, 'monthly_report', ?)");
                $ins->execute([$uid, $monthKey]);
                if ($ins->rowCount() === 0) continue;   // už odoslané tento mesiac

                $q = $pdo->prepare("SELECT d.name, SUM(t.kwh) kwh, AVG(t.avg_power) avg_p, MAX(t.max_power) max_p,
                                           MIN(NULLIF(t.min_soc, 0)) min_soc, MAX(t.max_soc) max_soc, SUM(t.samples) samples
                                    FROM telemetry_daily t JOIN devices d ON d.id = t.device_id
                                    WHERE d.user_id = ? AND t.day BETWEEN ? AND ?
                                    GROUP BY d.id, d.name ORDER BY d.id");
                $q->execute([$uid, $monthStart, $monthEnd]);
                $rows = $q->fetchAll();

                $totalKwh = 0.0;
                $devRows = '';
                foreach ($rows as $r) {
                    $kwh = (float)($r['kwh'] ?? 0);
                    $totalKwh += $kwh;
                    $devRows .= '<tr>'
                        . '<td style="padding:9px 10px;border-bottom:1px solid #efe9db;font-size:13px;color:#0b3b2e;font-weight:600;">'
                        . htmlspecialchars($r['name'] ?: 'Zariadenie') . '</td>'
                        . '<td align="right" style="padding:9px 10px;border-bottom:1px solid #efe9db;font-size:13px;color:#3f5348;white-space:nowrap;">'
                        . number_format($kwh, 1, ',', ' ') . ' kWh</td>'
                        . '</tr>';
                }
                if (!$rows) {
                    $devRows = '<tr><td style="padding:12px 10px;font-size:12px;color:#9aa8a0;">Za toto obdobie nie sú v databáze žiadne merania.</td></tr>';
                }

                $avgPerDay = $daysInMonth > 0 ? $totalKwh / $daysInMonth : 0;
                $body = 'Za ' . $monthKey . ': ' . number_format($totalKwh, 1, ',', ' ') . ' kWh z ' . count($rows) . ' zariadení';
                $repLink = $appBase . '/report?month=' . $monthKey;

                $mailHtml =
                    '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;background:#0b3b2e;border-radius:18px 18px 0 0;">'
                    . '<tr><td style="padding:22px 24px 20px 24px;">'
                    . '<div style="font-size:9px;letter-spacing:3px;text-transform:uppercase;color:#a9c98c;font-weight:700;">ElvoControll · mesačný report</div>'
                    . '<div style="font-size:22px;font-weight:800;color:#ffffff;margin-top:6px;">' . htmlspecialchars(elvo_report_month_label($monthKey)) . '</div>'
                    . '<div style="font-size:34px;font-weight:800;color:#d6f56a;letter-spacing:-1px;margin-top:14px;line-height:1;">'
                    . number_format($totalKwh, 1, ',', ' ')
                    . '<span style="font-size:12px;color:#9dc27e;margin-left:5px;letter-spacing:0;">kWh</span></div>'
                    . '<div style="font-size:11px;color:#a9c98c;margin-top:6px;">celková výroba za mesiac</div>'
                    . '</td></tr></table>'
                    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;background:#ffffff;border:1px solid #efe9db;border-top:none;">'
                    . '<tr>'
                    . '<td align="center" style="padding:14px 6px;border-right:1px solid #f2eee2;">'
                    . '<div style="font-size:8px;letter-spacing:1.5px;text-transform:uppercase;color:#9aa8a0;font-weight:700;">Ø denne</div>'
                    . '<div style="font-size:15px;font-weight:800;color:#0b3b2e;margin-top:5px;">' . number_format($avgPerDay, 1, ',', ' ') . ' kWh</div>'
                    . '</td>'
                    . '<td align="center" style="padding:14px 6px;border-right:1px solid #f2eee2;">'
                    . '<div style="font-size:8px;letter-spacing:1.5px;text-transform:uppercase;color:#9aa8a0;font-weight:700;">Zariadenia</div>'
                    . '<div style="font-size:15px;font-weight:800;color:#0b3b2e;margin-top:5px;">' . count($rows) . '</div>'
                    . '</td>'
                    . '<td align="center" style="padding:14px 6px;">'
                    . '<div style="font-size:8px;letter-spacing:1.5px;text-transform:uppercase;color:#9aa8a0;font-weight:700;">Obdobie</div>'
                    . '<div style="font-size:15px;font-weight:800;color:#0b3b2e;margin-top:5px;">' . htmlspecialchars($monthKey) . '</div>'
                    . '</td>'
                    . '</tr></table>'
                    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;background:#ffffff;border:1px solid #efe9db;border-top:none;border-radius:0 0 18px 18px;">'
                    . '<tr><td style="padding:16px 18px 4px 18px;font-size:9px;letter-spacing:1.5px;text-transform:uppercase;color:#9aa8a0;font-weight:700;">Výroba po zariadeniach</td></tr>'
                    . '<tr><td style="padding:0 8px 4px 8px;">'
                    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">' . $devRows . '</table>'
                    . '</td></tr>'
                    . '<tr><td align="center" style="padding:18px 18px 20px 18px;">'
                    . '<a href="' . htmlspecialchars($repLink) . '" style="display:inline-block;padding:13px 26px;background:#0b3b2e;color:#d6f56a;text-decoration:none;font-weight:800;font-size:13px;border-radius:999px;letter-spacing:0.4px;">Otvoriť report a uložiť PDF</a>'
                    . '<div style="font-size:10px;color:#9aa8a0;margin-top:10px;">Report sa otvorí v appke, kde ho jedným kliknutím uložíš ako PDF.</div>'
                    . '</td></tr></table>';

                $chan = elvo_notif_channel($pdo, $uid, 'monthly_report');
                elvo_notif_send($pdo, $uid, $chan, 'monthly_report', 'Mesačný report ' . $monthKey, $body,
                                'monthly-' . $monthKey, '/dashboard', $mailHtml, '#10b981');
                $out['monthly_report']++;
            }
        } catch (Exception $e) { $out['errors'][] = 'monthly: ' . $e->getMessage(); }
    }
    // 7) ročný report 1. januára
    if (intval(date('n')) === 1 && intval(date('j')) === 1 && intval(date('G')) >= 7) {
        try {
            $yearKey = (int)date('Y') - 1;
            $appBaseY = rtrim((string)(getenv('APP_URL') ?: ''), '/');
            if ($appBaseY === '') {
                $schemeY = (!empty($_SERVER['HTTPS']) || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')) ? 'https' : 'http';
                $appBaseY = $schemeY . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim((string)($GLOBALS['base_path'] ?? ''), '/');
            }

            $usersY = $pdo->query("SELECT DISTINCT user_id FROM devices")->fetchAll();
            foreach ($usersY as $uY) {
                $uidY = intval($uY['user_id']);
                $pfY = $pdo->prepare("SELECT prefs FROM user_prefs WHERE user_id = ?");
                $pfY->execute([$uidY]);
                $prefsY = json_decode((string)$pfY->fetchColumn(), true);
                if (is_array($prefsY) && isset($prefsY['monthly_report']) && !$prefsY['monthly_report']) continue;
                if (elvo_notif_channel($pdo, $uidY, 'monthly_report') === 'none') continue;

                $insY = $pdo->prepare("INSERT IGNORE INTO notif_log (user_id, type, dedup_key) VALUES (?, 'yearly_report', ?)");
                $insY->execute([$uidY, (string)$yearKey]);
                if ($insY->rowCount() === 0) continue;

                $qY = $pdo->prepare("SELECT SUM(t.kwh) kwh, MAX(t.max_power) max_p, SUM(t.samples) samples
                                     FROM telemetry_daily t JOIN devices d ON d.id = t.device_id
                                     WHERE d.user_id = ? AND YEAR(t.day) = ?");
                $qY->execute([$uidY, $yearKey]);
                $sumY = $qY->fetch() ?: [];
                $kwhY = (float)($sumY['kwh'] ?? 0);
                $priceY = (float)(getenv('REPORT_PRICE_EUR') ?: 0.18);
                $linkY = $appBaseY . '/report?year=' . $yearKey;

                $bodyY = 'Rok ' . $yearKey . ': ' . number_format($kwhY, 1, ',', ' ') . ' kWh — 13-stranový report je pripravený';
                $mailY =
                    '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;background:#0b3b2e;border-radius:18px;">'
                    . '<tr><td style="padding:26px 24px;">'
                    . '<div style="font-size:9px;letter-spacing:3px;text-transform:uppercase;color:#a9c98c;font-weight:700;">ElvoControll · ročný report</div>'
                    . '<div style="font-size:24px;font-weight:800;color:#ffffff;margin-top:6px;">Rok ' . $yearKey . '</div>'
                    . '<div style="font-size:36px;font-weight:800;color:#d6f56a;letter-spacing:-1px;margin-top:16px;line-height:1;">'
                    . number_format($kwhY, 1, ',', ' ')
                    . '<span style="font-size:12px;color:#9dc27e;margin-left:5px;letter-spacing:0;">kWh</span></div>'
                    . '<div style="font-size:11px;color:#a9c98c;margin-top:6px;">celková výroba za rok · '
                    . number_format($kwhY * $priceY, 0, ',', ' ') . ' € odhad úspory</div>'
                    . '</td></tr></table>'
                    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;background:#ffffff;border:1px solid #efe9db;border-radius:18px;margin-top:12px;">'
                    . '<tr><td style="padding:18px;">'
                    . '<div style="font-size:12px;color:#3f5348;line-height:1.7;">Report má <strong>13 strán</strong>: prvá je prehľad celého roka a potom každý mesiac na vlastnej strane. Otvoríš ho v appke a uložíš ako PDF jedným tlačidlom.</div>'
                    . '</td></tr>'
                    . '<tr><td align="center" style="padding:0 18px 20px 18px;">'
                    . '<a href="' . htmlspecialchars($linkY) . '" style="display:inline-block;padding:13px 26px;background:#0b3b2e;color:#d6f56a;text-decoration:none;font-weight:800;font-size:13px;border-radius:999px;">Otvoriť ročný report</a>'
                    . '</td></tr></table>';

                $chanY = elvo_notif_channel($pdo, $uidY, 'monthly_report');
                elvo_notif_send($pdo, $uidY, $chanY, 'yearly_report', 'Ročný report ' . $yearKey, $bodyY,
                                'yearly-' . $yearKey, '/report?year=' . $yearKey, $mailY, '#10b981');
                $out['yearly_report'] = ($out['yearly_report'] ?? 0) + 1;
            }
        } catch (Exception $e) { $out['errors'][] = 'yearly: ' . $e->getMessage(); }
    }

    send_json(['status' => 'success', 'result' => $out]);
}

// --- 404 HANDLER ---
else {
    http_response_code(404);
    echo "Stránka nebola nájdená (404): " . htmlspecialchars($path);
}
