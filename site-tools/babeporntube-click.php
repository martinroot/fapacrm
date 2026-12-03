<?php
// /click.php
declare(strict_types=1);

/**
 * click.php — insert click + redirect /index.php?cid={id}
 * Никаких echo/var_dump до header()
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');

require_once __DIR__ . '/config.php';

// ---------- helpers ----------
function log_click_error(string $error, string $context = ''): void {
    $logfile = __DIR__ . '/click_log.txt';
    $dt = date('Y-m-d H:i:s');
    $msg = "[$dt] $error\n$context\n\n";
    @file_put_contents($logfile, $msg, FILE_APPEND | LOCK_EX);
}

function clip(string $s, int $max): string {
    return $s === '' ? '' : mb_substr($s, 0, $max);
}

function get_first_param(array $keys): string {
    foreach ($keys as $k) {
        if (!isset($_GET[$k])) continue;
        $v = (string)$_GET[$k];
        if ($v === '') continue;
        // если это не подставленный макрос типа {site_id} — считаем пустым
        if (strpos($v, '{') !== false && strpos($v, '}') !== false) continue;
        return $v;
    }
    return '';
}

/** float parser */
function parse_float_nullable(string $raw): ?float {
    $raw = trim($raw);
    if ($raw === '') return null;
    $raw = str_replace(',', '.', $raw);
    if (!preg_match('~[-+]?\d*\.?\d+(?:[eE][-+]?\d+)?~', $raw, $m)) return null;
    return (float)$m[0];
}

/** valid cost: >0 and <0.1 */
function normalize_cost(?float $v): float {
    if ($v === null) return 0.0;
    return ($v > 0.0 && $v < 0.1) ? $v : 0.0;
}

// ---------- DB (через config.php) ----------
try {
    $conn = hp_db();
} catch (\Throwable $e) {
    log_click_error("DB CONNECT ERROR: " . $e->getMessage());
    header("Location: /index.php", true, 302);
    exit;
}

// ---------- detect columns ----------
$has_c1 = false;
$has_publisher = false;

if ($r = @$conn->query("SHOW COLUMNS FROM `clicks` LIKE 'c1'")) {
    $has_c1 = ($r->num_rows > 0);
    $r->free();
}
if ($r = @$conn->query("SHOW COLUMNS FROM `clicks` LIKE 'publisher'")) {
    $has_publisher = ($r->num_rows > 0);
    $r->free();
}

// ---------- input ----------
$ip = clip((string)($_SERVER['REMOTE_ADDR'] ?? ''), 45);

$uiq = (string)($_GET['uiq'] ?? '');
$uiq = preg_replace('~[^a-zA-Z0-9_\-]~', '', $uiq);
if ($uiq === '') $uiq = bin2hex(random_bytes(16));
$uiq = clip($uiq, 64);

$ref = clip((string)($_SERVER['HTTP_REFERER'] ?? ''), 1024);
$ua  = clip((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 512);

if ($ua !== '' && preg_match('~\b(bot|crawler|spider|slurp|bingpreview|facebookexternalhit)\b~i', $ua)) {
    header("Location: /index.php", true, 302);
    exit;
}

// click_id (поддержка вариантов, включая c2)
$click_id = (string)($_GET['click_id'] ?? ($_GET['cid'] ?? ''));
if ($click_id === '') $click_id = (string)($_GET['c2'] ?? '');
$click_id = clip($click_id, 128);

$page = 'click';

$browser  = clip((string)($_GET['browser'] ?? ''), 255);
if ($browser === '') $browser = clip($ua, 255);

$device   = clip((string)($_GET['device'] ?? ''), 64);
$isp      = clip((string)($_GET['isp'] ?? ''), 128);
$platform = clip((string)($_GET['platform'] ?? ''), 64);
$language = clip((string)($_GET['language'] ?? ''), 32);

// campaign_id (строкой)
$campaign_id = clip((string)($_GET['cmpid'] ?? ($_GET['campaign_id'] ?? '')), 128);
$source_id = (int)($_GET['source_id'] ?? 0);

// c2..c5 raw
$c2 = clip((string)($_GET['c2'] ?? ''), 128);
$c3_raw = clip((string)($_GET['c3'] ?? ''), 128);
$c4_raw = clip((string)($_GET['c4'] ?? ''), 128);
$c5 = clip((string)($_GET['c5'] ?? ''), 128);

// publisher: берём из c1 ИЛИ из альтернатив
$publisher_raw = get_first_param(['c1','publisher','site_id','zoneid','zone_id','pub','placement','pid','subid','source']);
$publisher_raw = clip(trim($publisher_raw), 128);
$c1 = $publisher_raw;

// country
$country = strtoupper(preg_replace('~[^A-Z]~', '', $c3_raw));
$country = (strlen($country) === 2) ? $country : '';

// ---------- COST FIX ----------
$c4_num = parse_float_nullable($c4_raw);
$cost = normalize_cost($c4_num);
if ($cost <= 0.0) {
    $cost_num = parse_float_nullable((string)($_GET['cost'] ?? ''));
    $cost = normalize_cost($cost_num);
}

// external
$external_id = clip((string)($_GET['external_id'] ?? ''), 128);
if ($external_id === '') $external_id = null;

$external_postback = (int)($_GET['external_postback'] ?? 0);

// revenue/js defaults
$revenue = null;
$js = 0;

// ---------- build INSERT (динамически: c1/publisher) ----------
$cols = [
  'uiq','ip','country','page','referer','ua','click_id',
  'browser','device','isp','platform','language',
  'campaign_id','source_id','cost',
  'c2','c3','c4','c5',
  'external_id','external_postback',
  'revenue','js'
];
$vals = [
  $uiq,$ip,$country,$page,$ref,$ua,$click_id,
  $browser,$device,$isp,$platform,$language,
  $campaign_id,$source_id,$cost,
  $c2,$c3_raw,$c4_raw,$c5,
  $external_id,$external_postback,
  $revenue,$js
];
$types =
  "sssssss" .   // uiq..click_id
  "sssss"  .   // browser..language
  "sid"    .   // campaign_id, source_id, cost
  "ssss"   .   // c2..c5
  "sisi";      // external_id, external_postback, revenue, js

if ($has_c1) {
    $cols[] = 'c1';
    $vals[] = $c1;
    $types .= 's';
}
if ($has_publisher) {
    $cols[] = 'publisher';
    $vals[] = $c1;
    $types .= 's';
}

$placeholders = implode(',', array_fill(0, count($cols), '?'));
$sql = "INSERT INTO `clicks` (`".implode('`,`', $cols)."`) VALUES ($placeholders)";

$cid_inserted = 0;
$stmt = $conn->prepare($sql);
if (!$stmt) {
    log_click_error("PREPARE ERROR: ".$conn->error, $sql);
} else {
    $bind = [];
    $bind[] = $types;
    foreach ($vals as $k => $v) {
        $bind[] = &$vals[$k];
    }
    @call_user_func_array([$stmt, 'bind_param'], $bind);

    if (!$stmt->execute()) {
        log_click_error(
            "EXECUTE ERROR: ".$stmt->error,
            $sql."\nPUB_RAW={$publisher_raw}\nHAS_C1=".($has_c1?'1':'0')." HAS_PUBCOL=".($has_publisher?'1':'0')."\nC4_RAW={$c4_raw}\nCOST={$cost}\nQS=".clip((string)($_SERVER['QUERY_STRING'] ?? ''), 800)
        );
    } else {
        $cid_inserted = (int)$conn->insert_id;
    }
    $stmt->close();
}

// fallback: минимальная вставка, но уже с publisher (если есть колонки)
if ($cid_inserted <= 0) {
    $cols2 = ['uiq','ip','country','page','ua','click_id','cost','c4','js'];
    $vals2 = [$uiq,$ip,$country,$page,$ua,$click_id,$cost,$c4_raw,0];
    $types2 = "sssss" . "s" . "d" . "s" . "i";

    if ($has_c1) { $cols2[]='c1'; $vals2[]=$c1; $types2.='s'; }
    if ($has_publisher) { $cols2[]='publisher'; $vals2[]=$c1; $types2.='s'; }

    $ph2 = implode(',', array_fill(0, count($cols2), '?'));
    $sql2 = "INSERT INTO `clicks` (`".implode('`,`',$cols2)."`) VALUES ($ph2)";
    $stmt2 = $conn->prepare($sql2);
    if ($stmt2) {
        $bind2 = [];
        $bind2[] = $types2;
        foreach ($vals2 as $k => $v) $bind2[] = &$vals2[$k];
        @call_user_func_array([$stmt2,'bind_param'], $bind2);

        if ($stmt2->execute()) {
            $cid_inserted = (int)$conn->insert_id;
        } else {
            log_click_error("FALLBACK EXEC ERROR: ".$stmt2->error, $sql2."\nPUB_RAW={$publisher_raw}\nQS=".clip((string)($_SERVER['QUERY_STRING'] ?? ''), 800));
        }
        $stmt2->close();
    } else {
        log_click_error("FALLBACK PREPARE ERROR: ".$conn->error, $sql2);
    }
}

// ---------- redirect ----------
if ($cid_inserted > 0) {
    $cookieOpts = ['expires'=>time()+604800, 'path'=>'/', 'samesite'=>'Lax'];
    if ($click_id !== '') setcookie('vf_click', $click_id, $cookieOpts);
    if ($c1 !== '') setcookie('vf_site', $c1, $cookieOpts);
    $location = '/index.php?cid=' . $cid_inserted;
    if ($click_id !== '') $location .= '&click_id=' . rawurlencode($click_id);
    if ($c1 !== '') $location .= '&c1=' . rawurlencode($c1);
    header("Location: " . $location, true, 302);
} else {
    header("Location: /index.php", true, 302);
}
exit;
