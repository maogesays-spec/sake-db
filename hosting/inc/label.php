<?php
// 拍酒標辨識（AI）：設定、每日張數上限、比對銘柄。網站 /form/label.php 與 LINE 共用。
// - 預設關閉；後台「網站設定」打開才會運作
// - 照片只送去辨識，不存檔、不寫 log；只記「哪一天、誰（IP 或 LINE 帳號的雜湊）用了幾張」，超過 7 天就刪除
// - 這個檔案要能在舊版 PHP 讀取（主機若還沒升級，不能讓網站壞掉）；呼叫 AI 的程式在 label-ai.php，PHP 8.1 以上才載入
declare(strict_types=1);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/secure.php';

const LABEL_MODELS = [
  'claude-opus-5-6' => 'Claude Opus 5.6（最準，每張約 NT$0.6）',
  'claude-sonnet-5-6' => 'Claude Sonnet 5.6（每張約 NT$0.3）',
  'claude-haiku-5-5' => 'Claude Haiku 5.5（最便宜，每張約 NT$0.02，書法字可能認不出）',
];
const LABEL_DEFAULT = ['on' => false, 'daily' => 50, 'perUser' => 5, 'model' => 'claude-opus-5-6'];
const LABEL_SQL = 'CREATE TABLE IF NOT EXISTS label_usage (day DATE NOT NULL, who CHAR(64) NOT NULL, n INT NOT NULL DEFAULT 0, PRIMARY KEY (day, who)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
const LABEL_MAX_BYTES = 4 * 1024 * 1024;

function label_settings(PDO $db): array {
  $db->exec('CREATE TABLE IF NOT EXISTS settings (k VARCHAR(50) NOT NULL PRIMARY KEY, v MEDIUMTEXT NOT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
  $q = $db->prepare("SELECT v FROM settings WHERE k = 'label_ai'"); $q->execute(); $j = json_decode((string)$q->fetchColumn(), true);
  $s = LABEL_DEFAULT; if (!is_array($j)) return $s;
  $s['on'] = ($j['on'] ?? false) === true;
  $s['daily'] = max(1, min(5000, (int)($j['daily'] ?? $s['daily'])));
  $s['perUser'] = max(1, min(100, (int)($j['perUser'] ?? $s['perUser'])));
  $s['model'] = isset(LABEL_MODELS[$j['model'] ?? '']) ? $j['model'] : $s['model'];
  return $s;
}
// Anthropic API 金鑰：主機設定檔 anthropic_key，或部署時由 GitHub Secrets 寫入的 inc/ai-secret.php（網路上讀不到）
function label_key(): string {
  $c = app_config(); $k = (string)($c['anthropic_key'] ?? '');
  if ($k === '' && is_file(__DIR__ . '/ai-secret.php')) { $s = require __DIR__ . '/ai-secret.php'; $k = is_array($s) ? (string)($s['key'] ?? '') : ''; }
  return preg_match('/^[A-Za-z0-9_-]{20,300}$/', $k) ? $k : '';
}
// 能不能用：['ok' => bool, 'why' => 後台顯示的原因]
function label_ready(PDO $db): array {
  if (PHP_VERSION_ID < 80100) return ['ok' => false, 'why' => '主機的 PHP 版本是 ' . PHP_VERSION . '，需要 8.1 以上（cPanel →「選擇 PHP 版本」可以升級）'];
  if (!is_file(__DIR__ . '/vendor/autoload.php')) return ['ok' => false, 'why' => '辨識程式還沒上傳完成，等這次部署結束再試'];
  if (label_key() === '') return ['ok' => false, 'why' => '還沒設定 Anthropic API 金鑰（GitHub → Settings → Secrets → ANTHROPIC_API_KEY）'];
  if (!label_settings($db)['on']) return ['ok' => false, 'why' => '開關目前是關閉的'];
  return ['ok' => true, 'why' => ''];
}
function label_who(string $kind, string $id): string { $keys = data_keys(); return hash_hmac('sha256', 'label:' . $kind . ':' . $id, $keys[min(array_keys($keys))]); }
function label_today(PDO $db): int {
  $db->exec(LABEL_SQL); $q = $db->prepare("SELECT n FROM label_usage WHERE day = CURDATE() AND who = ''"); $q->execute(); return (int)$q->fetchColumn();
}
// 先佔用一張再辨識（同時送很多張也不會超過上限）。回傳 '' 表示可以；否則是給使用者看的原因
function label_take(PDO $db, string $who, array $s): string {
  $db->exec(LABEL_SQL); $db->exec('DELETE FROM label_usage WHERE day < CURDATE() - INTERVAL 7 DAY');
  $add = $db->prepare('INSERT INTO label_usage (day, who, n) VALUES (CURDATE(), ?, 1) ON DUPLICATE KEY UPDATE n = n + 1');
  $get = $db->prepare('SELECT n FROM label_usage WHERE day = CURDATE() AND who = ?');
  $add->execute([$who]); $get->execute([$who]);
  if ((int)$get->fetchColumn() > $s['perUser']) return '今天的辨識次數用完了（每人每天 ' . $s['perUser'] . ' 張），明天再試，或直接打酒名查詢。';
  $add->execute(['']); $get->execute(['']);
  if ((int)$get->fetchColumn() > $s['daily']) return '今天的辨識名額已經用完了，明天再試，或直接打酒名查詢。';
  return '';
}
// 照片格式：JPEG、PNG、WebP，4 MB 以內，至少 200 像素
function label_image(string $bytes): ?array {
  if ($bytes === '' || strlen($bytes) > LABEL_MAX_BYTES) return null;
  $i = @getimagesizefromstring($bytes); if (!is_array($i)) return null;
  $mime = ['image/jpeg' => 'image/jpeg', 'image/png' => 'image/png', 'image/webp' => 'image/webp'][$i['mime'] ?? ''] ?? null;
  if ($mime === null || min((int)$i[0], (int)$i[1]) < 200) return null;
  return ['mime' => $mime, 'data' => base64_encode($bytes)];
}
// 把 AI 讀到的酒標文字對到杉玉錄的銘柄（最多 3 個）
function label_match(PDO $db, array $r): array {
  $brand = trim((string)($r['brand'] ?? '')); $brew = trim((string)($r['brewery'] ?? '')); $pref = trim((string)($r['prefecture'] ?? ''));
  if ($brand === '' && $brew === '') return [];
  $brewCore = trim((string)preg_replace('/(株式会社|（株）|\(株\)|合資会社|合名会社|有限会社|酒造場|酒造店|酒造|醸造元|醸造|本店|商店)/u', '', $brew));
  $sel = 'SELECT b.id, b.zh, b.name, w.zh wz, w.name wn, a.zh az, a.name an FROM brands b JOIN breweries w ON w.id = b.brewery_id JOIN areas a ON a.id = w.area_id WHERE b.seq IS NOT NULL AND ';
  $like = function (string $s): string { return '%' . addcslashes($s, '%_\\') . '%'; };
  $cand = [];
  if ($brand !== '') { $q = $db->prepare($sel . '(b.name = ? OR b.zh = ? OR b.name LIKE ? OR b.zh LIKE ?) LIMIT 40'); $q->execute([$brand, $brand, $like($brand), $like($brand)]); foreach ($q as $x) $cand[(int)$x['id']] = $x; }
  if ($brewCore !== '' && mb_strlen($brewCore, 'UTF-8') >= 2) { $q = $db->prepare($sel . '(w.name LIKE ? OR w.zh LIKE ?) LIMIT 40'); $q->execute([$like($brewCore), $like($brewCore)]); foreach ($q as $x) $cand[(int)$x['id']] = $x; }
  $out = [];
  foreach ($cand as $id => $x) {
    $p = 0;
    if ($brand !== '') { if ($x['name'] === $brand || $x['zh'] === $brand) $p += 60; elseif (mb_strpos($x['name'], $brand) !== false || mb_strpos($brand, $x['name']) !== false || mb_strpos($x['zh'], $brand) !== false) $p += 30; }
    $byBrand = $p > 0;
    if ($brewCore !== '' && (mb_strpos($x['wn'], $brewCore) !== false || mb_strpos($x['wz'], $brewCore) !== false)) $p += 25;
    if ($pref !== '') { $pc = (string)preg_replace('/[都道府県縣]$/u', '', $pref); if ($pc !== '' && (mb_strpos($x['an'], $pc) !== false || mb_strpos($x['az'], $pc) !== false)) $p += 10; }
    if ($p >= 30) $out[] = ['id' => $id, 'zh' => (string)$x['zh'], 'ja' => (string)$x['name'], 'brewery' => (string)$x['wz'], 'area' => (string)$x['az'], 'score' => $p, 'byBrand' => $byBrand];
  }
  usort($out, function ($a, $b) { return $b['score'] <=> $a['score'] ?: $a['id'] <=> $b['id']; });
  return array_slice($out, 0, 3);
}
// 完整流程：檢查 → 佔名額 → 辨識 → 比對。回傳 ['ok' => bool, 'error' => 給使用者看的訊息, 'read' => [...], 'matches' => [...]]
function label_run(PDO $db, string $who, string $bytes): array {
  $ready = label_ready($db); if (!$ready['ok']) return ['ok' => false, 'error' => '拍酒標辨識目前沒有開放。'];
  $img = label_image($bytes); if ($img === null) return ['ok' => false, 'error' => '照片格式不對，請用 JPG、PNG 或 WebP，4 MB 以內。'];
  $s = label_settings($db);
  $deny = label_take($db, $who, $s); if ($deny !== '') return ['ok' => false, 'error' => $deny];
  require_once __DIR__ . '/label-ai.php';
  $key = label_key(); $haiku = strpos($s['model'], 'claude-haiku') === 0;
  // Opus、Sonnet：先用 Haiku（每張約 NT$0.02）擋掉很確定不是日本的酒的照片，省下正式辨識的費用
  if (!$haiku) {
    $c = label_ai_check($img, $key);
    if ($c['ok'] && !$c['in_scope']) { label_refund($db, $who); return label_other($c['what']); }
  }
  $r = label_ai_read($img, $s['model'], $key);
  if (!$r['ok']) return ['ok' => false, 'error' => $r['error']];
  $x = $r['read'];
  if ($x['kind'] === 'other') { label_refund($db, $who); return label_other($x['product'] !== '' ? $x['product'] : $x['brand']); }
  // 燒酎、泡盛：資料庫（Sakenowa）沒有燒酎銘柄，用銘柄名比對容易配錯，只用酒造找「這間酒造的日本酒」
  $m = $x['kind'] === 'shochu' ? label_match($db, ['brand' => '', 'brewery' => $x['brewery'], 'prefecture' => $x['prefecture']]) : label_match($db, $x);
  return ['ok' => true, 'error' => '', 'read' => $x, 'matches' => $m];
}
// 不在收錄範圍（威士忌、葡萄酒、不是酒標…）：退回這個人今天的張數（全站每日張數照算，控制費用）
function label_refund(PDO $db, string $who): void {
  $db->prepare('UPDATE label_usage SET n = GREATEST(n - 1, 0) WHERE day = CURDATE() AND who = ?')->execute([$who]);
}
function label_other(string $what): array {
  return ['ok' => true, 'error' => '', 'refunded' => true, 'matches' => [],
    'read' => ['kind' => 'other', 'is_sake' => false, 'brand' => '', 'brewery' => '', 'prefecture' => '', 'product' => $what, 'grade' => '', 'confidence' => 'low']];
}
