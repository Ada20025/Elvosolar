<?php
// WebAuthn (passkey / odtlačok / tvár) — minimálna vlastná implementácia bez knižnice.
// Podporuje ES256 (P-256) a RS256 platformské autentifikátory, attestation "none".

if (!function_exists('elvo_wa_b64url')) {
    function elvo_wa_b64url_encode($bin) {
        return rtrim(strtr(base64_encode((string)$bin), '+/', '-_'), '=');
    }
    function elvo_wa_b64url_decode($s) {
        $s = strtr((string)$s, '-_', '+/');
        $pad = strlen($s) % 4;
        if ($pad) $s .= str_repeat('=', 4 - $pad);
        $out = base64_decode($s, true);
        return $out === false ? '' : $out;
    }
}

if (!function_exists('elvo_wa_context')) {
    /** Vráti rpId, origin a host podľa aktuálnej požiadavky. */
    function elvo_wa_context() {
        $hostHeader = strtolower((string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
        $rpId = preg_replace('/:\d+$/', '', $hostHeader);
        $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https')
            || ((string)($_SERVER['SERVER_PORT'] ?? '') === '443');
        $scheme = $https ? 'https' : 'http';
        return ['rpId' => $rpId, 'host' => $hostHeader, 'origin' => $scheme . '://' . $hostHeader];
    }
}

if (!function_exists('elvo_wa_cbor_decode')) {
    function elvo_wa_cbor_decode($data, &$pos = 0) {
        $len = strlen($data);
        if ($pos >= $len) throw new Exception('CBOR: koniec dát');
        $b = ord($data[$pos++]);
        $major = $b >> 5;
        $ai = $b & 0x1f;
        $readLen = function () use ($data, &$pos, $ai, $len) {
            if ($ai < 24) return $ai;
            if ($ai === 24) {
                if ($pos + 1 > $len) throw new Exception('CBOR: krátené dáta');
                $v = ord($data[$pos]); $pos += 1; return $v;
            }
            if ($ai === 25) {
                if ($pos + 2 > $len) throw new Exception('CBOR: krátené dáta');
                $v = unpack('n', substr($data, $pos, 2)); $pos += 2; return $v[1];
            }
            if ($ai === 26) {
                if ($pos + 4 > $len) throw new Exception('CBOR: krátené dáta');
                $v = unpack('N', substr($data, $pos, 4)); $pos += 4; return $v[1];
            }
            if ($ai === 27) {
                if ($pos + 8 > $len) throw new Exception('CBOR: krátené dáta');
                $v = unpack('N2', substr($data, $pos, 8)); $pos += 8;
                return ($v[1] << 32) | $v[2];
            }
            throw new Exception('CBOR: nepodporovaná dĺžka');
        };
        switch ($major) {
            case 0: return $readLen();
            case 1: return -1 - $readLen();
            case 2:
                $n = $readLen();
                if ($pos + $n > $len) throw new Exception('CBOR: krátený byte string');
                $v = substr($data, $pos, $n); $pos += $n; return $v;
            case 3:
                $n = $readLen();
                if ($pos + $n > $len) throw new Exception('CBOR: krátený text');
                $v = substr($data, $pos, $n); $pos += $n; return $v;
            case 4:
                $n = $readLen(); $out = [];
                for ($i = 0; $i < $n; $i++) $out[] = elvo_wa_cbor_decode($data, $pos);
                return $out;
            case 5:
                $n = $readLen(); $out = [];
                for ($i = 0; $i < $n; $i++) {
                    $k = elvo_wa_cbor_decode($data, $pos);
                    $v = elvo_wa_cbor_decode($data, $pos);
                    if (is_array($k) || is_object($k)) $k = json_encode($k);
                    $out[$k] = $v;
                }
                return $out;
            case 6:
                $readLen();
                return elvo_wa_cbor_decode($data, $pos);
            case 7:
                if ($ai === 20) return false;
                if ($ai === 21) return true;
                if ($ai === 22) return null;
                if ($ai === 23) return null;
                return null;
        }
        throw new Exception('CBOR: neznámy typ');
    }
}

if (!function_exists('elvo_wa_der_len')) {
    function elvo_wa_der_len($n) {
        if ($n < 0x80) return chr($n);
        $tmp = ltrim(pack('N', $n), "\0");
        return chr(0x80 | strlen($tmp)) . $tmp;
    }
    function elvo_wa_der_tlv($tag, $data) {
        return chr($tag) . elvo_wa_der_len(strlen($data)) . $data;
    }
    function elvo_wa_der_int($bytes) {
        $bytes = ltrim((string)$bytes, "\0");
        if ($bytes === '') $bytes = "\0";
        if (ord($bytes[0]) & 0x80) $bytes = "\0" . $bytes;
        return elvo_wa_der_tlv(0x02, $bytes);
    }
}

if (!function_exists('elvo_wa_cose_to_pem')) {
    /** Prevedie COSE_Key mapu na PEM verejného kľúča pre OpenSSL. */
    function elvo_wa_cose_to_pem($key) {
        if (!is_array($key)) throw new Exception('COSE: neplatný kľúč');
        $kty = $key[1] ?? null;
        $alg = $key[3] ?? null;
        if ((int)$kty === 2 && ((int)$alg === -7 || (int)$alg === 0)) {
            $x = (string)($key[-2] ?? '');
            $y = (string)($key[-3] ?? '');
            if (strlen($x) !== 32 || strlen($y) !== 32) throw new Exception('COSE: neplatné EC súradnice');
            $prefix = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200');
            $der = $prefix . "\x04" . $x . $y;
            return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        }
        if ((int)$kty === 3 && ((int)$alg === -257 || (int)$alg === 0)) {
            $n = (string)($key[-1] ?? '');
            $e = (string)($key[-2] ?? '');
            if ($n === '' || $e === '') throw new Exception('COSE: neplatný RSA kľúč');
            $rsaPub = elvo_wa_der_tlv(0x30, elvo_wa_der_int($n) . elvo_wa_der_int($e));
            $algId = elvo_wa_der_tlv(0x30, hex2bin('06092a864886f70d0101010500'));
            $bitStr = elvo_wa_der_tlv(0x03, "\0" . $rsaPub);
            $spki = elvo_wa_der_tlv(0x30, $algId . $bitStr);
            return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
        }
        throw new Exception('COSE: nepodporovaný typ kľúča');
    }
}

if (!function_exists('elvo_wa_ensure_table')) {
    function elvo_wa_ensure_table($pdo) {
        if (!($pdo instanceof PDO)) return false;
        try {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $pdo->exec("CREATE TABLE IF NOT EXISTS webauthn_credentials (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL,
                    credential_id VARCHAR(512) NOT NULL UNIQUE,
                    public_key TEXT NOT NULL,
                    sign_count INTEGER DEFAULT 0,
                    transports VARCHAR(64) DEFAULT '',
                    device_name VARCHAR(120) DEFAULT '',
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    last_used DATETIME NULL
                )");
            } else {
                $pdo->exec("CREATE TABLE IF NOT EXISTS webauthn_credentials (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    user_id INT NOT NULL,
                    credential_id VARCHAR(512) NOT NULL,
                    public_key TEXT NOT NULL,
                    sign_count BIGINT DEFAULT 0,
                    transports VARCHAR(64) DEFAULT '',
                    device_name VARCHAR(120) DEFAULT '',
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    last_used DATETIME NULL,
                    UNIQUE KEY uq_wa_cred (credential_id(191)),
                    INDEX idx_wa_user (user_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            }
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('elvo_wa_verify_signature')) {
    function elvo_wa_verify_signature($publicKeyCoseB64, $authData, $clientDataHash, $signature) {
        $cose = elvo_wa_b64url_decode($publicKeyCoseB64);
        $pos = 0;
        $key = elvo_wa_cbor_decode($cose, $pos);
        $pem = elvo_wa_cose_to_pem($key);
        $ok = openssl_verify($authData . $clientDataHash, $signature, $pem, OPENSSL_ALGO_SHA256);
        return $ok === 1;
    }
}

if (!function_exists('elvo_wa_parse_authdata')) {
    /** Rozparsuje authenticatorData; vráti rpIdHash, flags, signCount a attested data. */
    function elvo_wa_parse_authdata($authData) {
        if (strlen($authData) < 37) throw new Exception('authenticatorData je príliš krátke');
        $out = [
            'rpIdHash' => substr($authData, 0, 32),
            'flags' => ord($authData[32]),
            'signCount' => unpack('N', substr($authData, 33, 4))[1],
            'credId' => '',
            'publicKeyCose' => '',
            'aaguid' => '',
        ];
        if ($out['flags'] & 0x40) {
            if (strlen($authData) < 55) throw new Exception('chýba attestedCredentialData');
            $out['aaguid'] = substr($authData, 37, 16);
            $credLen = unpack('n', substr($authData, 53, 2))[1];
            if (strlen($authData) < 55 + $credLen) throw new Exception('chýba credentialId');
            $out['credId'] = substr($authData, 55, $credLen);
            $rest = substr($authData, 55 + $credLen);
            $pos = 0;
            elvo_wa_cbor_decode($rest, $pos);
            $out['publicKeyCose'] = substr($rest, 0, $pos);
        }
        return $out;
    }
}
