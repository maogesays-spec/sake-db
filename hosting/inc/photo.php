<?php
// 酒友提供的酒標照片（投稿待審）
// 原則：沒勾選同意的照片不存；勾選送出的只存重新壓縮的版本（去掉拍攝資訊），先放資料庫待審（網站讀不到），
// 後台通過才寫到 uploads/ 成為酒款照片；既有主圖不會被自動換掉；後台可隨時刪除
declare(strict_types=1);
require_once __DIR__ . '/label.php';
const PHOTO_SQL = "CREATE TABLE IF NOT EXISTS photo_subs (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, status VARCHAR(10) NOT NULL DEFAULT 'pending',
  sake_id VARCHAR(10) NOT NULL DEFAULT '', brand_id INT NULL, src VARCHAR(10) NOT NULL DEFAULT '', ai_read VARCHAR(200) NOT NULL DEFAULT '', img MEDIUMBLOB NULL, w INT NOT NULL DEFAULT 0, h INT NOT NULL DEFAULT 0,
  file VARCHAR(300) NOT NULL DEFAULT '', replaced VARCHAR(500) NOT NULL DEFAULT '', reviewed_by VARCHAR(100) NULL, reviewed_at DATETIME NULL, KEY (status), KEY (sake_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
const PHOTO_TTL = 1800;          // 辨識後 30 分鐘內可以提供
const PHOTO_MAX_PENDING = 300;   // 全站待審上限（超過暫停收件）
const PHOTO_MAX_UNMATCHED = 50;  // 「未對應酒款」待審上限
const PHOTO_PER_DAY = 10;        // 每人每天最多提供幾張
const PHOTO_EDGE = 1600;         // 存檔的最長邊
function photo_ready(PDO $db): void { $db->exec(PHOTO_SQL); }
// 照片提供是否開放：拍酒標辨識要開著，照片提供開關也要開著（可以單獨關掉，辨識照常）
function photo_share_on(PDO $db): bool { $s = label_settings($db); return $s['on'] && $s['share'] && label_ready($db)['ok']; }
// 辨識結果的憑證：綁定這次辨識的正面照（雜湊）、對到的酒款與銘柄，30 分鐘內有效；提供照片時一起送回來
function photo_key(): string { $k = data_keys(); if (!$k) throw new RuntimeException('no key'); return hash_hmac('sha256', 'photo-share', $k[min(array_keys($k))], true); }
function photo_token(string $front, string $sake, int $brand, string $read, ?int $now = null): string {
  $p = rtrim(strtr(base64_encode(json_encode(['h' => hash('sha256', $front), 's' => $sake, 'b' => $brand, 'r' => mb_substr($read, 0, 200, 'UTF-8'), 'e' => ($now ?? time()) + PHOTO_TTL], JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
  return $p . '.' . hash_hmac('sha256', $p, photo_key());
}
function photo_token_check(string $t, string $bytes, ?int $now = null): ?array {
  if (strlen($t) > 2000 || !preg_match('/^([A-Za-z0-9_-]+)\.([0-9a-f]{64})$/D', $t, $m)) return null;
  if (!hash_equals(hash_hmac('sha256', $m[1], photo_key()), $m[2])) return null;
  $j = json_decode((string)base64_decode(strtr($m[1], '-_', '+/')), true);
  if (!is_array($j) || (int)($j['e'] ?? 0) < ($now ?? time()) || !hash_equals((string)($j['h'] ?? ''), hash('sha256', $bytes))) return null;
  return ['sake' => preg_match('/^\d{6}-\d{3}$/D', (string)($j['s'] ?? '')) ? (string)$j['s'] : '', 'brand' => max(0, (int)($j['b'] ?? 0)), 'read' => (string)($j['r'] ?? '')];
}
// 重新壓成 JPG（最長邊 1600）：去掉拍攝地點等資訊，原始檔不留
function photo_jpeg(string $bytes): ?array {
  if (!function_exists('imagecreatefromstring')) return null;
  $i = @getimagesizefromstring($bytes); if (!$i || !in_array($i[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || min($i[0], $i[1]) < 200 || $i[0] * $i[1] > 25000000) return null;
  $src = @imagecreatefromstring($bytes); if (!$src) return null;
  $r = min(1, PHOTO_EDGE / max($i[0], $i[1])); $w = max(1, (int)round($i[0] * $r)); $h = max(1, (int)round($i[1] * $r));
  $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, (int)imagecolorallocate($im, 255, 255, 255)); imagecopyresampled($im, $src, 0, 0, 0, 0, $w, $h, $i[0], $i[1]); unset($src);
  ob_start(); imagejpeg($im, null, 82); $out = (string)ob_get_clean();
  return $out === '' ? null : ['data' => $out, 'w' => $w, 'h' => $h];
}
// 收一張投稿：回傳 '' 表示成功，否則是給使用者看的原因
function photo_submit(PDO $db, string $who, string $token, string $bytes, string $src): string {
  photo_ready($db);
  if (!photo_share_on($db)) return '照片提供目前沒有開放。';
  $t = photo_token_check($token, $bytes); if ($t === null) return '這張照片的辨識結果已經過期，請重新辨識一次再提供。';
  $s = label_settings($db);
  $db->exec(LABEL_SQL);
  $add = $db->prepare('INSERT INTO label_usage (day, who, n) VALUES (CURDATE(), ?, 1) ON DUPLICATE KEY UPDATE n = n + 1'); $get = $db->prepare('SELECT n FROM label_usage WHERE day = CURDATE() AND who = ?');
  $add->execute([$who]); $get->execute([$who]); if ((int)$get->fetchColumn() > PHOTO_PER_DAY) return '今天已經提供很多張了，謝謝你！明天再來。';
  if ((int)$db->query("SELECT COUNT(*) FROM photo_subs WHERE status = 'pending'")->fetchColumn() >= PHOTO_MAX_PENDING) return '待審核的照片太多了，暫停收件，過幾天再來。';
  if ($t['sake'] !== '') {
    $q = $db->prepare("SELECT COUNT(*) FROM photo_subs WHERE status = 'pending' AND sake_id = ?"); $q->execute([$t['sake']]);
    if ((int)$q->fetchColumn() >= $s['shareCap']) return '這支酒款已經有好幾張照片在等審核，暫停收這支的新照片，謝謝你！';
  } elseif ((int)$db->query("SELECT COUNT(*) FROM photo_subs WHERE status = 'pending' AND sake_id = ''")->fetchColumn() >= PHOTO_MAX_UNMATCHED) return '待審核的照片太多了，暫停收件，過幾天再來。';
  $j = photo_jpeg($bytes); if ($j === null) return '照片讀不出來，請重新辨識一次。';
  $db->prepare('INSERT INTO photo_subs (sake_id, brand_id, src, ai_read, img, w, h) VALUES (?,?,?,?,?,?,?)')
    ->execute([$t['sake'], $t['brand'] ?: null, in_array($src, ['shot', 'upload'], true) ? $src : '', $t['read'], $j['data'], $j['w'], $j['h']]);
  return '';
}
