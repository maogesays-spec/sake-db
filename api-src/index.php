<?php
// 杉玉錄 API（唯讀）：給 LINE 官方帳號、Meta Muse 等外部程式查詢銘柄、排名、配餐。
// - 全部 GET、回傳 JSON（UTF-8）；需在 Header 帶 X-API-Key
// - 資料在部署時由 scripts/build-api.mjs 產生（_data/data.php），這支程式不連資料庫、不寫入任何使用者資料
// - 不記錄查詢內容與 IP；只在 _cache/ 暫存查詢結果 1 小時、在 _cache/ 計算每分鐘請求次數（只存金鑰雜湊的前 16 碼）
// 相容 PHP 7.4 以上
declare(strict_types=1);

const CACHE_TTL = 3600;      // 查詢結果快取 1 小時
const RATE_LIMIT = 120;      // 每把金鑰每分鐘最多 120 次

header('Content-Type: application/json; charset=utf-8');
if (!function_exists('mb_convert_kana') || !function_exists('hash_equals')) { http_response_code(500); echo '{"error":{"code":"server_config","message":"主機缺少 mbstring"}}'; exit; }
header('X-Content-Type-Options: nosniff');

require __DIR__ . '/lib.php';

$cacheKey = ''; $noCache = true;
try {
// ---- 方法、路徑 ----
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS' || $method === 'HEAD') { header('Allow: GET'); http_response_code(204); exit; }
if ($method !== 'GET') { header('Allow: GET'); err(405, 'method_not_allowed', '只支援 GET'); }
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = is_string($path) ? $path : '/';
$path = preg_replace('#^.*?/api/?#', '', $path, 1);
$path = trim((string)$path, '/');
if (strlen($path) > 100) err(400, 'bad_request', '路徑過長');

// ---- 金鑰驗證（比對 SHA-256 雜湊，主機上沒有金鑰原文）----
$KEYS = require __DIR__ . '/_data/keys.php';
$key = (string)($_SERVER['HTTP_X_API_KEY'] ?? '');
$hash = strlen($key) >= 20 && strlen($key) <= 200 ? hash('sha256', $key) : '';
$ok = false;
foreach ($KEYS as $h => $_) { if ($hash !== '' && hash_equals((string)$h, $hash)) { $ok = true; } }
if (!$ok) err(401, 'invalid_api_key', '請在 Header 帶入有效的 X-API-Key');

// ---- 頻率限制（盡力而為：主機不能寫檔時直接略過）----
$cacheDir = __DIR__ . '/_cache';
// 快取與計數檔的檔名只由 SHA-256 雜湊（16 進位）組成，固定放在 _cache/，不可能指到其他路徑
function cachePath(string $name): string {
  if (!preg_match('/^(rl|c)-[0-9a-f]{16,64}(-\d{1,12})?(\.json)?$/', $name)) err(500, 'server_error', '快取檔名錯誤');
  return __DIR__ . '/_cache/' . basename($name);
}
$rl = cachePath('rl-' . substr($hash, 0, 16) . '-' . intdiv(time(), 60));
$n = (int)@file_get_contents($rl) + 1; // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename -- 檔名為雜湊值，見 cachePath()
@file_put_contents($rl, (string)$n, LOCK_EX); // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename -- 檔名為雜湊值，見 cachePath()
if ($n > RATE_LIMIT) { header('Retry-After: 60'); err(429, 'rate_limited', '請求太頻繁，請一分鐘後再試'); }
if (mt_rand(1, 200) === 1) { foreach ((array)glob($cacheDir . '/*') as $f) { if (is_file($f) && filemtime($f) < time() - 2 * CACHE_TTL) @unlink($f); } }

// ---- 快取：同樣的查詢 1 小時內直接回傳 ----
$inc = dirname(__DIR__) . '/inc/';
if (is_file($inc . 'db.php') && is_file($inc . 'source.php')) { require $inc . 'source.php'; $D = load_data(); } // 店家讀資料庫；沒有設定檔或資料庫故障時用內建資料
else $D = require __DIR__ . '/_data/data.php'; // 上傳到一半、檔案還沒到齊時照舊
$cacheKey = cachePath('c-' . hash('sha256', $D['v'] . '|' . $path . '|' . json_encode($_GET)) . '.json');
// 附近店家的查詢含使用者座標：不讀寫快取
$noCache = $path === 'shops/nearby';
// nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename -- 檔名為雜湊值，見 cachePath()
if (!$noCache && is_file($cacheKey) && filemtime($cacheKey) > time() - CACHE_TTL) {
  header('Cache-Control: private, max-age=' . CACHE_TTL);
  header('X-Cache: HIT');
  readfile($cacheKey); // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename -- 檔名為雜湊值，見 cachePath()
  exit;
}
$seg = $path === '' ? [] : explode('/', $path);
api_route($seg);
} catch (ApiResult $r) {
  // 輸出：成功的結果寫入快取 1 小時（附近店家含使用者座標，不快取）
  http_response_code($r->status);
  $json = json_encode($r->body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
  if ($r->status === 200 && $cacheKey !== '') {
    if (!$noCache) @file_put_contents($cacheKey, $json, LOCK_EX); // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename -- 檔名為雜湊值，見 cachePath()
    header('Cache-Control: ' . ($noCache ? 'no-store' : 'private, max-age=' . CACHE_TTL));
    header('X-Cache: ' . ($noCache ? 'BYPASS' : 'MISS'));
  } else header('Cache-Control: no-store');
  echo $json;
}
