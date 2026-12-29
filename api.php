<?php
// =====================================================================
//  Aile Kalkanı - PHP + MySQL API (web paneli + telefon uygulaması)
//  Gereken: PHP 7.2+ ve MySQL/MariaDB. Ayarlar: config.php
// =====================================================================
define('AK', 1);
require __DIR__ . '/config.php';
define('GECMIS_GUN', 30);

if (!function_exists('mb_substr')) { function mb_substr($s, $a, $b = null) { return $b === null ? substr($s, $a) : substr($s, $a, $b); } }
error_reporting(0);
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function cevap($kod, $veri) { http_response_code($kod); echo json_encode($veri, JSON_UNESCAPED_UNICODE); exit; }
function hata($kod, $mesaj) { cevap($kod, array('error' => $mesaj)); }
function simdi_ms() { return (int) round(microtime(true) * 1000); }
function rid($n = 24) { return bin2hex(random_bytes($n)); }
function jd($s) { $x = json_decode((string) $s, true); return is_array($x) ? $x : array(); }
function je($x) { return json_encode($x, JSON_UNESCAPED_UNICODE); }

// ---------------- Veritabanı ----------------
try {
    $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, array(
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ));
} catch (Exception $e) {
    hata(500, 'Veritabanına bağlanılamadı. config.php içindeki veritabanı adı, kullanıcı adı ve şifreyi kontrol edin.');
}
function q($sql, $p = array()) { global $pdo; $st = $pdo->prepare($sql); $st->execute($p); return $st; }
function q1($sql, $p = array()) { $r = q($sql, $p)->fetch(); return $r ? $r : null; }

// Tabloları otomatik oluştur (ilk çalışmada)
function tablolari_kur() {
    global $pdo;
    $pdo->exec("CREATE TABLE IF NOT EXISTS ak_users (
        id VARCHAR(32) NOT NULL PRIMARY KEY, email VARCHAR(190) NOT NULL UNIQUE, hash VARCHAR(255) NOT NULL, created BIGINT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ak_sessions (
        token VARCHAR(64) NOT NULL PRIMARY KEY, user_id VARCHAR(32) NOT NULL, created BIGINT NOT NULL, used BIGINT NOT NULL, INDEX (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ak_devices (
        id VARCHAR(32) NOT NULL PRIMARY KEY, owner VARCHAR(32) NOT NULL, name VARCHAR(80) NOT NULL, model VARCHAR(120) NOT NULL DEFAULT '',
        pair_code VARCHAR(8) NULL, pair_expires BIGINT NOT NULL DEFAULT 0, token VARCHAR(64) NULL UNIQUE, pin VARCHAR(8) NOT NULL DEFAULT '',
        policy MEDIUMTEXT NOT NULL, apps MEDIUMTEXT NOT NULL, commands TEXT NOT NULL, permissions TEXT NOT NULL,
        battery INT NULL, charging TINYINT NOT NULL DEFAULT 0, current_app VARCHAR(200) NOT NULL DEFAULT '', guard_active TINYINT NOT NULL DEFAULT 0,
        app_version VARCHAR(20) NOT NULL DEFAULT '', diag MEDIUMTEXT NULL, last_seen BIGINT NOT NULL DEFAULT 0, last_date VARCHAR(10) NOT NULL DEFAULT '', created BIGINT NOT NULL,
        INDEX (owner), INDEX (pair_code)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ak_usage (
        device_id VARCHAR(32) NOT NULL, day VARCHAR(10) NOT NULL, total INT NOT NULL DEFAULT 0, apps MEDIUMTEXT NOT NULL,
        PRIMARY KEY (device_id, day)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ak_locations (
        id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, device_id VARCHAR(32) NOT NULL, lat DOUBLE NOT NULL, lon DOUBLE NOT NULL,
        acc INT NOT NULL DEFAULT 0, at BIGINT NOT NULL, provider VARCHAR(20) NOT NULL DEFAULT '', INDEX (device_id, at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ak_meta (k VARCHAR(40) NOT NULL PRIMARY KEY, v VARCHAR(255) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Eski kurulumlar için yeni sütunlar
    try { $pdo->exec("ALTER TABLE ak_devices ADD COLUMN diag MEDIUMTEXT NULL"); } catch (Exception $e) { /* zaten var */ }
    $pdo->exec("REPLACE INTO ak_meta (k, v) VALUES ('schema', '3')");
}
try {
    $kurulu = q1("SELECT v FROM ak_meta WHERE k = 'schema'");
} catch (Exception $e) { $kurulu = null; }
if (!$kurulu || (int) $kurulu['v'] < 3) {
    try { tablolari_kur(); } catch (Exception $e) { hata(500, 'Veritabanı tabloları oluşturulamadı: kullanıcının CREATE yetkisi olduğundan emin olun.'); }
}

// ---------------- Yardımcılar ----------------
function varsayilan_kurallar() {
    return array('locked' => false, 'dailyLimitMin' => 0, 'bonusMin' => 0, 'bonusDate' => '',
        'bedtime' => array('enabled' => false, 'start' => '21:30', 'end' => '07:00'), 'apps' => array(), 'version' => 1);
}
function yeni_pin() { return str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT); }
function yeni_kod() {
    do { $kod = (string) random_int(100000, 999999); } while (q1('SELECT id FROM ak_devices WHERE pair_code = ?', array($kod)));
    return $kod;
}
function kurallar_cikti($p, $pin = '') {
    $p['apps'] = (object) (isset($p['apps']) ? $p['apps'] : array());
    if ($pin !== '') $p['pinHash'] = hash('sha256', 'ak:' . $pin);
    return $p;
}
function cihaz_oku($row) {
    if (!$row) return null;
    $row['policy'] = array_merge(varsayilan_kurallar(), jd($row['policy']));
    $row['apps'] = jd($row['apps']);
    $row['commands'] = jd($row['commands']);
    $row['permissions'] = jd($row['permissions']);
    if ($row['pin'] === '') { $row['pin'] = yeni_pin(); q('UPDATE ak_devices SET pin = ? WHERE id = ?', array($row['pin'], $row['id'])); }
    return $row;
}
function cihaz_gorunum($d) {
    $bugun = $d['last_date'] ? q1('SELECT total FROM ak_usage WHERE device_id = ? AND day = ?', array($d['id'], $d['last_date'])) : null;
    return array(
        'id' => $d['id'], 'name' => $d['name'], 'model' => $d['model'], 'paired' => !empty($d['token']),
        'pairCode' => !empty($d['token']) ? null : $d['pair_code'], 'pairExpires' => (int) $d['pair_expires'],
        'lastSeen' => (int) $d['last_seen'], 'battery' => $d['battery'] === null ? null : (int) $d['battery'],
        'charging' => (bool) $d['charging'], 'currentApp' => $d['current_app'], 'guardActive' => (bool) $d['guard_active'],
        'permissions' => (object) $d['permissions'], 'lastDate' => $d['last_date'], 'todayTotalSec' => $bugun ? (int) $bugun['total'] : 0,
        'appVersion' => $d['app_version'], 'policy' => kurallar_cikti($d['policy']), 'pin' => $d['pin'],
        'location' => son_konum($d['id']),
    );
}
function son_konum($id) {
    $r = q1('SELECT lat, lon, acc, at, provider FROM ak_locations WHERE device_id = ? ORDER BY at DESC LIMIT 1', array($id));
    return $r ? array('lat' => (float) $r['lat'], 'lon' => (float) $r['lon'], 'acc' => (int) $r['acc'], 'at' => (int) $r['at'], 'provider' => $r['provider']) : null;
}
function kural_kaydet($d) {
    $d['policy']['version'] = (isset($d['policy']['version']) ? $d['policy']['version'] : 0) + 1;
    q('UPDATE ak_devices SET policy = ? WHERE id = ?', array(je($d['policy']), $d['id']));
    return $d;
}

// ---------------- İstek ----------------
$yontem = $_SERVER['REQUEST_METHOD'];
$yol = isset($_GET['r']) ? (string) $_GET['r'] : '';
$govde = array();
if ($yontem === 'POST') {
    $ham = file_get_contents('php://input');
    if (strlen($ham) > 2000000) hata(413, 'İstek çok büyük');
    $govde = $ham ? json_decode($ham, true) : array();
    if (!is_array($govde)) hata(400, 'Geçersiz istek');
}
function g($k, $v = '') { global $govde; return isset($govde[$k]) ? $govde[$k] : $v; }
function kullanici_sayisi() { $r = q1('SELECT COUNT(*) AS n FROM ak_users'); return (int) $r['n']; }

try {

if ($yol === '/api/status') cevap(200, array('ok' => true, 'registerOpen' => KAYIT_ACIK || kullanici_sayisi() === 0));

// ---- Veli hesabı ----
if ($yontem === 'POST' && $yol === '/api/register') {
    if (!KAYIT_ACIK && kullanici_sayisi() > 0) hata(403, 'Bu sitede yeni kayıt kapalı. Mevcut hesapla giriş yapın.');
    $email = strtolower(trim((string) g('email')));
    $pw = (string) g('password');
    if (!preg_match('/^\S+@\S+\.\S+$/', $email)) hata(400, 'Geçerli bir e-posta girin');
    if (strlen($pw) < 6) hata(400, 'Şifre en az 6 karakter olmalı');
    if (q1('SELECT id FROM ak_users WHERE email = ?', array($email))) hata(400, 'Bu e-posta zaten kayıtlı');
    $id = rid(8);
    q('INSERT INTO ak_users (id, email, hash, created) VALUES (?, ?, ?, ?)', array($id, $email, password_hash($pw, PASSWORD_DEFAULT), simdi_ms()));
    $tok = rid(); q('INSERT INTO ak_sessions (token, user_id, created, used) VALUES (?, ?, ?, ?)', array($tok, $id, simdi_ms(), simdi_ms()));
    cevap(200, array('token' => $tok, 'email' => $email));
}
if ($yontem === 'POST' && $yol === '/api/login') {
    $u = q1('SELECT * FROM ak_users WHERE email = ?', array(strtolower(trim((string) g('email')))));
    if (!$u || !password_verify((string) g('password'), $u['hash'])) { usleep(500000); hata(401, 'E-posta veya şifre hatalı'); }
    $tok = rid(); q('INSERT INTO ak_sessions (token, user_id, created, used) VALUES (?, ?, ?, ?)', array($tok, $u['id'], simdi_ms(), simdi_ms()));
    cevap(200, array('token' => $tok, 'email' => $u['email']));
}

// ---- Çocuk telefonu ----
if ($yontem === 'POST' && $yol === '/api/device/pair') {
    $kod = trim((string) g('code'));
    $d = $kod === '' ? null : cihaz_oku(q1('SELECT * FROM ak_devices WHERE token IS NULL AND pair_code = ? AND pair_expires > ?', array($kod, simdi_ms())));
    if (!$d) hata(400, 'Kod geçersiz veya süresi dolmuş');
    $tok = rid();
    q('UPDATE ak_devices SET token = ?, pair_code = NULL, model = ?, last_seen = ? WHERE id = ?', array($tok, mb_substr((string) g('model'), 0, 100), simdi_ms(), $d['id']));
    cevap(200, array('token' => $tok, 'deviceId' => $d['id'], 'name' => $d['name'], 'policy' => kurallar_cikti($d['policy'], $d['pin'])));
}
if ($yontem === 'POST' && $yol === '/api/device/sync') {
    $tok = (string) g('token');
    $d = $tok === '' ? null : cihaz_oku(q1('SELECT * FROM ak_devices WHERE token = ?', array($tok)));
    if (!$d) hata(401, 'Cihaz kaydı bulunamadı (panelden silinmiş olabilir)');
    $alan = array('last_seen' => simdi_ms(), 'charging' => g('charging', false) ? 1 : 0,
        'current_app' => mb_substr((string) g('currentApp'), 0, 200), 'guard_active' => g('guardActive', false) ? 1 : 0);
    if (is_numeric(g('battery', null))) $alan['battery'] = (int) g('battery');
    if (is_array(g('permissions', null))) $alan['permissions'] = je(g('permissions'));
    if (g('appVersion')) $alan['app_version'] = mb_substr((string) g('appVersion'), 0, 20);
    if (is_string(g('diag', null)) && strlen(g('diag')) < 60000) $alan['diag'] = g('diag');
    $apps = g('apps', null);
    if (is_array($apps)) {
        $liste = array();
        foreach (array_slice($apps, 0, 1000) as $a)
            if (is_array($a) && !empty($a['pkg'])) $liste[(string) $a['pkg']] = mb_substr((string) (isset($a['label']) ? $a['label'] : $a['pkg']), 0, 80);
        $alan['apps'] = je($liste);
    }
    $tarih = (string) g('date');
    $kul = g('usage', null);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $tarih) && is_array($kul)) {
        $per = array(); $top = 0;
        foreach ($kul as $k => $v) { $s = max(0, (int) round((float) $v)); if ($s > 0) { $per[(string) $k] = $s; $top += $s; } }
        q('REPLACE INTO ak_usage (device_id, day, total, apps) VALUES (?, ?, ?, ?)', array($d['id'], $tarih, $top, je((object) $per)));
        $alan['last_date'] = $tarih;
        if (mt_rand(1, 50) === 1) q('DELETE FROM ak_usage WHERE device_id = ? AND day < ?', array($d['id'], date('Y-m-d', time() - GECMIS_GUN * 86400)));
    }
    $konum = g('location', null);
    if (is_array($konum) && isset($konum['lat'], $konum['lon'], $konum['time']) && is_numeric($konum['lat']) && is_numeric($konum['lon'])) {
        $lat = (float) $konum['lat']; $lon = (float) $konum['lon']; $at = (int) $konum['time'];
        if (abs($lat) <= 90 && abs($lon) <= 180 && $at > 0 && $at < simdi_ms() + 3600000) {
            $son = son_konum($d['id']);
            if (!$son || $at > $son['at']) {
                q('INSERT INTO ak_locations (device_id, lat, lon, acc, at, provider) VALUES (?, ?, ?, ?, ?, ?)',
                    array($d['id'], $lat, $lon, max(0, (int) (isset($konum['acc']) ? $konum['acc'] : 0)), $at, mb_substr((string) (isset($konum['provider']) ? $konum['provider'] : ''), 0, 20)));
                if (mt_rand(1, 100) === 1) q('DELETE FROM ak_locations WHERE device_id = ? AND at < ?', array($d['id'], simdi_ms() - 7 * 86400000));
            }
        }
    }
    $komutlar = $d['commands'];
    $alan['commands'] = '[]';
    $set = array(); $par = array();
    foreach ($alan as $k => $v) { $set[] = "$k = ?"; $par[] = $v; }
    $par[] = $d['id'];
    q('UPDATE ak_devices SET ' . implode(', ', $set) . ' WHERE id = ?', $par);
    cevap(200, array('policy' => kurallar_cikti($d['policy'], $d['pin']), 'commands' => array_values($komutlar), 'name' => $d['name']));
}

// ---- Buradan sonrası veli girişi ister ----
$ytok = isset($_SERVER['HTTP_X_TOKEN']) ? (string) $_SERVER['HTTP_X_TOKEN'] : '';
$s = $ytok === '' ? null : q1('SELECT * FROM ak_sessions WHERE token = ?', array($ytok));
$uid = null;
if ($s) {
    if (simdi_ms() - $s['used'] > 365 * 86400000) q('DELETE FROM ak_sessions WHERE token = ?', array($ytok));
    elseif (q1('SELECT id FROM ak_users WHERE id = ?', array($s['user_id']))) {
        $uid = $s['user_id'];
        if (simdi_ms() - $s['used'] > 86400000) q('UPDATE ak_sessions SET used = ? WHERE token = ?', array(simdi_ms(), $ytok));
    }
}
if ($uid === null) hata(401, 'Oturum açın');

if ($yontem === 'POST' && $yol === '/api/logout') { q('DELETE FROM ak_sessions WHERE token = ?', array($ytok)); cevap(200, array('ok' => true)); }
if ($yontem === 'POST' && $yol === '/api/password') {
    $u = q1('SELECT * FROM ak_users WHERE id = ?', array($uid));
    if (!password_verify((string) g('old'), $u['hash'])) hata(400, 'Mevcut şifre hatalı');
    if (strlen((string) g('new')) < 6) hata(400, 'Yeni şifre en az 6 karakter olmalı');
    q('UPDATE ak_users SET hash = ? WHERE id = ?', array(password_hash((string) g('new'), PASSWORD_DEFAULT), $uid));
    q('DELETE FROM ak_sessions WHERE user_id = ? AND token <> ?', array($uid, $ytok));
    cevap(200, array('ok' => true));
}
if ($yontem === 'GET' && $yol === '/api/devices') {
    $liste = array();
    foreach (q('SELECT * FROM ak_devices WHERE owner = ? ORDER BY created', array($uid))->fetchAll() as $r) $liste[] = cihaz_gorunum(cihaz_oku($r));
    $u = q1('SELECT email FROM ak_users WHERE id = ?', array($uid));
    cevap(200, array('devices' => $liste, 'now' => simdi_ms(), 'email' => $u['email']));
}
if ($yontem === 'POST' && $yol === '/api/devices') {
    $ad = mb_substr(trim((string) g('name')), 0, 40);
    if ($ad === '') $ad = 'Çocuğun telefonu';
    $id = rid(6);
    q('INSERT INTO ak_devices (id, owner, name, pair_code, pair_expires, pin, policy, apps, commands, permissions, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        array($id, $uid, $ad, yeni_kod(), simdi_ms() + 30 * 60000, yeni_pin(), je(varsayilan_kurallar()), '{}', '[]', '{}', simdi_ms()));
    cevap(200, array('device' => cihaz_gorunum(cihaz_oku(q1('SELECT * FROM ak_devices WHERE id = ?', array($id))))));
}

if (preg_match('#^/api/devices/([a-f0-9]+)(/[a-z-]+)?$#', $yol, $m)) {
    $id = $m[1]; $alt = isset($m[2]) ? $m[2] : '';
    $d = cihaz_oku(q1('SELECT * FROM ak_devices WHERE id = ? AND owner = ?', array($id, $uid)));
    if (!$d) hata(404, 'Cihaz bulunamadı');

    if ($yontem === 'GET' && $alt === '') {
        $v = cihaz_gorunum($d);
        $v['apps'] = (object) $d['apps'];
        $u = array();
        foreach (q('SELECT day, total, apps FROM ak_usage WHERE device_id = ? ORDER BY day DESC LIMIT ' . GECMIS_GUN, array($id))->fetchAll() as $r)
            $u[$r['day']] = array('total' => (int) $r['total'], 'apps' => (object) jd($r['apps']));
        $v['usage'] = (object) $u;
        $iz = array();
        foreach (q('SELECT lat, lon, acc, at FROM ak_locations WHERE device_id = ? AND at > ? ORDER BY at ASC LIMIT 500', array($id, simdi_ms() - 86400000))->fetchAll() as $r)
            $iz[] = array((float) $r['lat'], (float) $r['lon'], (int) $r['acc'], (int) $r['at']);
        $v['track'] = $iz;
        $v['diag'] = isset($d['diag']) && $d['diag'] ? json_decode($d['diag'], true) : null;
        cevap(200, array('device' => $v, 'now' => simdi_ms()));
    }
    if ($yontem === 'DELETE' && $alt === '') {
        q('DELETE FROM ak_usage WHERE device_id = ?', array($id));
        q('DELETE FROM ak_locations WHERE device_id = ?', array($id));
        q('DELETE FROM ak_devices WHERE id = ?', array($id));
        cevap(200, array('ok' => true));
    }
    if ($yontem === 'POST' && $alt === '/rename') {
        $ad = mb_substr(trim((string) g('name')), 0, 40);
        if ($ad !== '') q('UPDATE ak_devices SET name = ? WHERE id = ?', array($ad, $id));
        cevap(200, array('ok' => true));
    }
    if ($yontem === 'POST' && $alt === '/newcode') {
        q('UPDATE ak_devices SET token = NULL, pair_code = ?, pair_expires = ? WHERE id = ?', array(yeni_kod(), simdi_ms() + 30 * 60000, $id));
        cevap(200, array('device' => cihaz_gorunum(cihaz_oku(q1('SELECT * FROM ak_devices WHERE id = ?', array($id))))));
    }
    if ($yontem === 'POST' && $alt === '/pin') {
        $pin = trim((string) g('pin'));
        if (!preg_match('/^\d{4,8}$/', $pin)) hata(400, 'PIN 4-8 rakam olmalı');
        q('UPDATE ak_devices SET pin = ? WHERE id = ?', array($pin, $id));
        kural_kaydet($d);
        cevap(200, array('ok' => true));
    }
    if ($yontem === 'POST' && $alt === '/policy') {
        $p = $d['policy'];
        if (array_key_exists('locked', $govde)) $p['locked'] = (bool) $govde['locked'];
        if (array_key_exists('dailyLimitMin', $govde)) $p['dailyLimitMin'] = max(0, min(1440, (int) $govde['dailyLimitMin']));
        if (isset($govde['bedtime']) && is_array($govde['bedtime'])) {
            $b = $govde['bedtime'];
            $ok = function ($x) { return is_string($x) && preg_match('/^\d{2}:\d{2}$/', $x); };
            $p['bedtime'] = array('enabled' => !empty($b['enabled']),
                'start' => (isset($b['start']) && $ok($b['start'])) ? $b['start'] : $p['bedtime']['start'],
                'end' => (isset($b['end']) && $ok($b['end'])) ? $b['end'] : $p['bedtime']['end']);
        }
        if (array_key_exists('addBonusMin', $govde)) {
            $bugun = (string) g('today');
            if ($p['bonusDate'] !== $bugun) { $p['bonusMin'] = 0; $p['bonusDate'] = $bugun; }
            $p['bonusMin'] = max(0, min(1440, $p['bonusMin'] + (int) $govde['addBonusMin']));
        }
        if (isset($govde['app']) && is_array($govde['app']) && !empty($govde['app']['pkg'])) {
            $a = $govde['app']; $pkg = (string) $a['pkg'];
            if (!is_array($p['apps'])) $p['apps'] = array();
            $c = isset($p['apps'][$pkg]) ? $p['apps'][$pkg] : array('blocked' => false, 'limitMin' => 0);
            if (array_key_exists('blocked', $a)) $c['blocked'] = (bool) $a['blocked'];
            if (array_key_exists('limitMin', $a)) $c['limitMin'] = max(0, min(1440, (int) $a['limitMin']));
            if (!$c['blocked'] && !$c['limitMin']) unset($p['apps'][$pkg]); else $p['apps'][$pkg] = $c;
        }
        $d['policy'] = $p;
        $d = kural_kaydet($d);
        cevap(200, array('policy' => kurallar_cikti($d['policy'], $d['pin'])));
    }
    if ($yontem === 'POST' && $alt === '/command') {
        $tip = (string) g('type');
        if (!in_array($tip, array('lockScreen', 'locate'), true)) hata(400, 'Bilinmeyen komut');
        $k = $d['commands']; $k[] = array('type' => $tip, 'at' => simdi_ms());
        q('UPDATE ak_devices SET commands = ? WHERE id = ?', array(je(array_slice($k, -10)), $id));
        cevap(200, array('ok' => true));
    }
}
hata(404, 'Bulunamadı');

} catch (Exception $e) {
    hata(500, 'Sunucu hatası (veritabanı). Lütfen tekrar deneyin.');
}
