<?php
// 拍酒標辨識的接收端（網站「掃條碼查酒」頁使用）
// GET：是否開放（{"on":true|false}）；POST：照片本身（Content-Type: image/jpeg、image/png 或 image/webp）
// 只接受本站頁面送出；照片不存檔；錯誤只回簡短訊息
declare(strict_types=1);
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
require dirname(__DIR__) . '/inc/inbox.php'; // visitor_ip()
require dirname(__DIR__) . '/inc/label.php';

function out(int $code, array $x): void { http_response_code($code); echo json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
$SORRY = '拍酒標辨識暫時無法使用，請直接打酒名查詢。';
$m = $_SERVER['REQUEST_METHOD'] ?? 'GET';
try { $db = app_db(); } catch (Throwable $e) { out($m === 'POST' ? 503 : 200, $m === 'POST' ? ['error' => $SORRY] : ['on' => false]); }
if ($m === 'GET' || $m === 'HEAD') { try { require_once dirname(__DIR__) . '/inc/photo.php'; $on = label_ready($db)['ok']; out(200, ['on' => $on, 'share' => $on && photo_share_on($db)]); } catch (Throwable $e) { out(200, ['on' => false]); } }
if ($m !== 'POST') { header('Allow: GET, POST'); out(405, ['error' => '不支援這個方式。']); }
$host = strtolower((string)($_SERVER['HTTP_HOST'] ?? '')); $o = parse_url((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
if (!is_array($o) || $host === '' || strtolower(($o['host'] ?? '') . (isset($o['port']) ? ':' . $o['port'] : '')) !== $host) out(403, ['error' => $SORRY]);
$ct = strtolower(trim(explode(';', (string)($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
if ($ct === 'multipart/form-data') {
  // 正面＋背面兩張（背標印有製造者與規格）：照片只在這次請求裡，不存檔
  if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 2 * LABEL_MAX_BYTES + 100000) out(413, ['error' => '照片太大了，每張請小於 4 MB。']);
  $bytes = [];
  foreach (['front', 'back'] as $f) {
    $u = $_FILES[$f] ?? null; if (!is_array($u) || ($u['error'] ?? 4) === UPLOAD_ERR_NO_FILE) continue;
    if (($u['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$u['tmp_name']) || (int)$u['size'] > LABEL_MAX_BYTES) out(422, ['error' => '照片格式不對，請用 JPG、PNG 或 WebP，4 MB 以內。']);
    $bytes[] = (string)file_get_contents((string)$u['tmp_name'], false, null, 0, LABEL_MAX_BYTES + 1);
  }
  if (!$bytes) out(422, ['error' => '請上傳照片（JPG、PNG 或 WebP）。']);
} else {
  if (!in_array($ct, ['image/jpeg', 'image/png', 'image/webp'], true)) out(415, ['error' => '請上傳照片（JPG、PNG 或 WebP）。']);
  if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > LABEL_MAX_BYTES) out(413, ['error' => '照片太大了，請小於 4 MB。']);
  $bytes = (string)file_get_contents('php://input', false, null, 0, LABEL_MAX_BYTES + 1);
}
set_time_limit(60);
try { $r = label_run($db, label_who('ip', visitor_ip($_SERVER)), $bytes); }
catch (Throwable $e) { out(503, ['error' => $SORRY]); }
if (!$r['ok']) out(422, ['error' => $r['error']]);
// 照片提供開放時，附上這次辨識的憑證（綁定正面照、對到的酒款；只有唯一的「最可能」候選也算，後台審核時可修正）；使用者勾選同意才會用它把照片送回來，沒送就什麼都不存
$share = null;
if (($r['read']['kind'] ?? '') !== 'other') try {
  require_once dirname(__DIR__) . '/inc/photo.php';
  if (photo_share_on($db)) {
    $own = array_values(array_filter($r['matches'] ?? [], function ($a) { return $a['byBrand']; }));
    $x = $r['read']; $read = trim(implode(' ', array_filter([(string)($x['brand'] ?? ''), (string)($x['name'] ?? ''), (string)($x['grade'] ?? '')])));
    $share = photo_token(is_array($bytes) ? (string)$bytes[0] : $bytes, (string)($r['sake']['id'] ?? (!empty($r['cands'][0]['best']) ? $r['cands'][0]['id'] : '')), count($own) === 1 ? (int)$own[0]['id'] : 0, $read);
  }
} catch (Throwable $e) { $share = null; }
out(200, ['share' => $share, 'read' => $r['read'], 'matches' => $r['matches'], 'sake' => $r['sake'] ?? null, 'cands' => $r['cands'] ?? [], 'photos' => (int)($r['photos'] ?? 1), 'drafted' => !empty($r['drafted']), 'needName' => !empty($r['needName']), 'item_unknown' => !empty($r['item_unknown']), 'refunded' => !empty($r['refunded'])]);
