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
// 拍酒標紀錄（後台看 AI 讀到什麼、有沒有對到）：不記是誰、不記 IP、不存照片，保留 90 天
const LABEL_LOG_SQL = 'CREATE TABLE IF NOT EXISTS label_log (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, at DATETIME NOT NULL, src VARCHAR(8) NOT NULL, kind VARCHAR(12) NOT NULL, brand VARCHAR(100) NOT NULL DEFAULT \'\', name VARCHAR(100) NOT NULL DEFAULT \'\', confidence VARCHAR(8) NOT NULL DEFAULT \'\', brand_id INT NULL, sake_id VARCHAR(10) NOT NULL DEFAULT \'\', result VARCHAR(12) NOT NULL, KEY (at), KEY (brand_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
const LABEL_LOG_DAYS = 90;
// result：sake＝命中酒款、draft＝建了待覆核草稿（或加被拍次數）、brand＝只到銘柄且讀得到品名、brand_only＝只讀到銘柄名、brewery＝只對到同酒造、none＝沒對到、other＝不在收錄範圍
function label_log(PDO $db, string $src, array $x, array $r): void {
  try {
    $db->exec(LABEL_LOG_SQL);
    if (random_int(1, 50) === 1) $db->exec('DELETE FROM label_log WHERE at < NOW() - INTERVAL ' . LABEL_LOG_DAYS . ' DAY');
    $own = array_values(array_filter($r['matches'] ?? [], function ($a) { return $a['byBrand']; }));
    $res = $x['kind'] === 'other' ? 'other' : (!empty($r['sake']) ? 'sake' : (!empty($r['drafted']) ? 'draft' : ($own ? (!empty($r['needName']) ? 'brand_only' : 'brand') : (!empty($r['matches']) ? 'brewery' : 'none'))));
    $bid = !empty($r['sake']) ? (int)$r['sake']['brandId'] : ($own ? (int)$own[0]['id'] : null);
    $cut = function ($v): string { return mb_substr((string)$v, 0, 100, 'UTF-8'); };
    $db->prepare('INSERT INTO label_log (at, src, kind, brand, name, confidence, brand_id, sake_id, result) VALUES (NOW(), ?, ?, ?, ?, ?, ?, ?, ?)')
      ->execute([in_array($src, ['web', 'line'], true) ? $src : 'web', (string)$x['kind'], $cut($x['brand'] !== '' ? $x['brand'] : $x['product']), $cut($x['name'] ?? ''), (string)($x['confidence'] ?? ''), $bid, (string)($r['sake']['id'] ?? ''), $res]);
  } catch (Throwable $e) { } // 紀錄失敗不影響辨識
}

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
function label_run(PDO $db, string $who, string $bytes, string $src = 'web'): array {
  $ready = label_ready($db); if (!$ready['ok']) return ['ok' => false, 'error' => '拍酒標辨識目前沒有開放。'];
  $img = label_image($bytes); if ($img === null) return ['ok' => false, 'error' => '照片格式不對，請用 JPG、PNG 或 WebP，4 MB 以內。'];
  $s = label_settings($db);
  $deny = label_take($db, $who, $s); if ($deny !== '') return ['ok' => false, 'error' => $deny];
  require_once __DIR__ . '/label-ai.php';
  $key = label_key(); $haiku = strpos($s['model'], 'claude-haiku') === 0;
  // Opus、Sonnet：先用 Haiku（每張約 NT$0.02）擋掉很確定不是日本的酒的照片，省下正式辨識的費用
  if (!$haiku) {
    $c = label_ai_check($img, $key);
    if ($c['ok'] && !$c['in_scope']) { label_refund($db, $who); $o = label_other($c['what']); label_log($db, $src, $o['read'], $o); return $o; }
  }
  $r = label_ai_read($img, $s['model'], $key);
  if (!$r['ok']) return ['ok' => false, 'error' => $r['error']];
  $x = $r['read'];
  if ($x['kind'] === 'other') { label_refund($db, $who); $o = label_other($x['product'] !== '' ? $x['product'] : $x['brand']); label_log($db, $src, $x, $o); return $o; }
  // 燒酎、泡盛：資料庫（Sakenowa）沒有燒酎銘柄，用銘柄名比對容易配錯，只用酒造找「這間酒造的日本酒」
  $m = $x['kind'] === 'shochu' ? label_match($db, ['brand' => '', 'brewery' => $x['brewery'], 'prefecture' => $x['prefecture']]) : label_match($db, $x);
  // 酒標只有羅馬拼音（例 NANAKANBA）時，用 AI 推測的日文寫法（七冠馬）再比對一次
  $g = $x['brandGuess'] ?? '';
  if ($x['kind'] !== 'shochu' && $g !== '' && $g !== $x['brand'] && !array_filter($m, function ($a) { return $a['byBrand']; })) {
    $m2 = label_match($db, ['brand' => $g] + $x);
    if (array_filter($m2, function ($a) { return $a['byBrand']; })) { $m = $m2; $x['brand'] = $g; $x['guessed'] = true; }
  }
  // 酒款：讀到的品名對到杉玉錄的酒款才算命中；對不準就不猜（交給畫面列出這個銘柄的酒款）
  $own = array_values(array_filter($m, function ($a) { return $a['byBrand']; }));
  $sake = null; $drafted = false;
  if ($own && $x['kind'] !== 'shochu') {
    try {
      $sake = label_sake_find($db, array_column($own, 'id'), $x);
      // 杉玉錄還沒有這支酒款：銘柄很確定、品名讀得清楚時，自動建「待覆核」草稿（不會上網站，後台覆核後才上架）
      if ($sake === null && count($own) === 1 && $own[0]['score'] >= 60 && $x['confidence'] === 'high') $drafted = label_draft($db, (int)$own[0]['id'], $x);
    } catch (Throwable $e) { $sake = null; }
  }
  // 只讀到銘柄名、讀不到是哪一支（例：正面只有大大的「七冠馬」）：畫面提示再拍瓶頸或背標
  $needName = $own && $sake === null && !$drafted && trim($x['name']) === '' && trim((string)preg_replace('/^\s*' . preg_quote($x['brand'], '/') . '/u', '', $x['product'])) === '';
  $out = ['ok' => true, 'error' => '', 'read' => $x, 'matches' => $m, 'sake' => $sake, 'drafted' => $drafted, 'needName' => $needName];
  label_log($db, $src, $x, $out);
  return $out;
}
// 讀到的品名（銘柄以外的部分＋特定名稱）跟這些銘柄已上架的酒款比對；只有一支明顯最像、數字也對得上才回傳
function label_sake_find(PDO $db, array $brandIds, array $x): ?array {
  if ($x['confidence'] === 'low') return null;
  $read = trim($x['name'] !== '' ? $x['name'] : (string)preg_replace('/^\s*' . preg_quote($x['brand'], '/') . '/u', '', $x['product']));
  if ($read === '') return null;
  sakes_ready($db);
  $ids = implode(',', array_map('intval', $brandIds));
  $rows = $db->query("SELECT id, brand_id, name, polish, abv, ml FROM sakes WHERE status = 'live' AND brand_id IN ($ids)")->fetchAll(); // 編號已轉成整數
  $r = sake_norm($read . ($x['grade'] !== '' && mb_strpos($read, $x['grade']) === false ? $x['grade'] : '')); $rn = sake_nums($read);
  // 計分：完全一樣 100；酒標字比較多、包含資料庫整個名稱時，越具體（名稱越長）分數越高；
  // 資料庫名稱比較長、包含酒標讀到的字（例 酒標「山廃純米」、資料庫「山廢純米 無濾過生原酒」）只有唯一一支才算
  $best = []; $wide = 0; $rr = sake_norm($read);
  foreach ($rows as $row) {
    $n = sake_norm((string)$row['name']); if ($n === '') continue;
    $sn = sake_nums((string)$row['name']);
    // 酒標常印的精米步合、酒精度、容量、年份（例 50%、16 度、720ml、2026、R7BY）不算品名數字
    $spec = array_filter([(int)$row['polish'], (int)$row['abv'], (int)$row['ml'], 720, 1800, 300, 500], function ($v) { return $v > 0; });
    $yr = function ($v) { return $v >= 1990 && $v <= 2100; };
    $sn2 = array_values(array_filter($sn, function ($v) use ($yr) { return !$yr($v); }));
    $rn2 = array_values(array_filter($rn, function ($v) use ($yr, $spec, $sn2) { return !$yr($v) && (in_array($v, $sn2, true) || !in_array($v, $spec, true)); }));
    if (array_diff($sn2, $rn2) || array_diff($rn2, $sn2)) continue; // 45 和 39、二割三分和三割九分不能混
    $sn = $sn2;
    $L = function (string $s): int { return max(1, mb_strlen($s, 'UTF-8')); };
    if ($n === $r || $n === $rr) $p = 100;
    elseif (mb_strpos($r, $n) !== false || mb_strpos($rr, $n) !== false) $p = 80 + (int)floor(19 * $L($n) / $L(mb_strpos($rr, $n) !== false ? $rr : $r));
    elseif (mb_strpos($n, $rr) !== false || mb_strpos($n, $r) !== false) { $p = 80; $wide++; }
    else { similar_text($n, $r, $pct); $p = $sn && $pct >= 70 ? 80 : ($pct >= 75 ? 60 : 0); } // 數字一樣、其餘大致相同（例「磨き」有無）也算
    if ($p >= 80) $best[] = ['id' => (string)$row['id'], 'brandId' => (int)$row['brand_id'], 'name' => (string)$row['name'], 'p' => $p];
  }
  usort($best, function ($a, $b) { return $b['p'] <=> $a['p']; });
  if (!$best || (isset($best[1]) && $best[1]['p'] >= $best[0]['p'] - 1)) return null; // 同分或只差一點：分不出來就不猜
  return ['id' => $best[0]['id'], 'brandId' => $best[0]['brandId'], 'name' => $best[0]['name']];
}
// 自動建「待覆核」酒款草稿；同一支（同銘柄、整理後同名，含已上架與待覆核）只把被拍次數加一
const LABEL_DRAFT_MAX = 500; // 待覆核草稿上限，避免被大量灌入
function label_draft(PDO $db, int $brand, array $x): bool {
  if (!in_array($x['kind'], ['sake', 'craft_sake', 'liqueur'], true)) return false;
  $name = trim(sake_tw($x['name'])); if ($name === '' || mb_strlen($name) > 100) return false;
  sakes_ready($db);
  $q = $db->prepare('SELECT id, name, status FROM sakes WHERE brand_id = ?'); $q->execute([$brand]); $q = $q->fetchAll();
  $nn = sake_norm($name);
  foreach ($q as $row) if ($row['status'] === 'live' && $nn !== '' && mb_strpos(sake_norm((string)$row['name']), $nn) !== false && sake_norm((string)$row['name']) !== $nn) return false; // 讀到的字被已收錄的酒款包含：多半是分不出哪一支，不是新酒款
  foreach ($q as $row) if (sake_norm((string)$row['name']) === sake_norm($name)) {
    if ($row['status'] === 'pending') $db->prepare('UPDATE sakes SET seen = seen + 1 WHERE id = ?')->execute([$row['id']]);
    return $row['status'] === 'pending';
  }
  if ((int)$db->query("SELECT COUNT(*) FROM sakes WHERE status = 'pending'")->fetchColumn() >= LABEL_DRAFT_MAX) return false;
  $grade = SAKE_GRADE_JA[str_replace([' ', '　'], '', $x['grade'])] ?? '';
  $seq = (int)$db->query('SELECT COALESCE(MAX(seq), -1) + 1 FROM sakes')->fetchColumn();
  $db->prepare("INSERT INTO sakes (id, seq, brand_id, name, grade, notes, status, seen) VALUES (?, ?, ?, ?, ?, '', 'pending', 1)")->execute([next_sake_id($db, $brand), $seq, $brand, $name, $grade]);
  return true;
}
// 不在收錄範圍（威士忌、葡萄酒、不是酒標…）：退回這個人今天的張數（全站每日張數照算，控制費用）
function label_refund(PDO $db, string $who): void {
  $db->prepare('UPDATE label_usage SET n = GREATEST(n - 1, 0) WHERE day = CURDATE() AND who = ?')->execute([$who]);
}
function label_other(string $what): array {
  return ['ok' => true, 'error' => '', 'refunded' => true, 'matches' => [],
    'read' => ['kind' => 'other', 'is_sake' => false, 'brand' => '', 'brandGuess' => '', 'brewery' => '', 'prefecture' => '', 'product' => $what, 'grade' => '', 'confidence' => 'low']];
}
