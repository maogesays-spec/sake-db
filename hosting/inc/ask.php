<?php
// LINE「問毛哥」AI 問答：設定、上限、自動降級、指定配對、問答紀錄。LINE webhook 與後台共用。
// - 預設關閉；後台「問毛哥 AI」打開才會運作（跟拍酒標辨識的開關分開）
// - 問答紀錄：使用者只存雜湊（看不出 LINE 帳號），問題原文保存 90 天後自動刪除，只有後台看得到
// - 這個檔案要能在舊版 PHP 讀取；呼叫 AI 的程式在 ask-ai.php，PHP 8.1 以上才載入
declare(strict_types=1);
require_once __DIR__ . '/label.php'; // 共用 Anthropic 金鑰（label_key）與 PHP 版本檢查

const ASK_MODELS = [
  'claude-haiku-5-5' => 'Claude Haiku 5.5（建議，每題約 NT$0.02～0.05）',
  'claude-sonnet-5-6' => 'Claude Sonnet 5.6（較會說話，每題約 NT$0.5～1.5）',
];
// 每百萬 token 的美元價格 [輸入, 輸出]，用來估算費用
const ASK_PRICE = ['claude-haiku-5-5' => [0.10, 0.50], 'claude-sonnet-5-6' => [2.00, 10.00]];
const ASK_TWD = 32.5; // 美元換新台幣（估算用）
const ASK_DEFAULT = ['on' => false, 'perUser' => 10, 'monthly' => 1000, 'budget' => 100, 'model' => 'claude-haiku-5-5', 'tripped' => '', 'trippedAt' => ''];
const ASK_KEEP_DAYS = 90;
const ASK_SQL = [
  'CREATE TABLE IF NOT EXISTS ask_log (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, who CHAR(64) NOT NULL,
    route VARCHAR(10) NOT NULL, question VARCHAR(500) NOT NULL, answer_len INT NOT NULL DEFAULT 0, tokens_in INT NOT NULL DEFAULT 0, tokens_out INT NOT NULL DEFAULT 0,
    cost DECIMAL(10,4) NOT NULL DEFAULT 0, model VARCHAR(40) NOT NULL DEFAULT \'\', pin_id INT NULL, KEY at_i (at), KEY who_i (who, at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
  'CREATE TABLE IF NOT EXISTS ask_pins (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, keywords VARCHAR(300) NOT NULL, brand_id INT NOT NULL, note VARCHAR(200) NOT NULL DEFAULT \'\',
    coop TINYINT(1) NOT NULL DEFAULT 0, enabled TINYINT(1) NOT NULL DEFAULT 1, expires DATE NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
];
// 紀錄的種類：ai＝AI 回答、keyword＝關鍵字直接回覆（沒呼叫 AI）、limit＝超過上限改用關鍵字、error＝AI 失敗改用關鍵字
const ASK_ROUTES = ['ai' => 'AI 回答', 'keyword' => '關鍵字直回', 'limit' => '超過上限（關鍵字）', 'error' => 'AI 失敗（關鍵字）'];

function ask_tables(PDO $db): void { static $done = false; if ($done) return; foreach (ASK_SQL as $q) $db->exec($q); $done = true; }
function ask_settings(PDO $db): array {
  label_settings($db); // 確保 settings 資料表存在
  $q = $db->prepare("SELECT v FROM settings WHERE k = 'ask_ai'"); $q->execute(); $j = json_decode((string)$q->fetchColumn(), true);
  $s = ASK_DEFAULT; if (!is_array($j)) return $s;
  $s['on'] = ($j['on'] ?? false) === true;
  $s['perUser'] = max(1, min(200, (int)($j['perUser'] ?? $s['perUser'])));
  $s['monthly'] = max(1, min(100000, (int)($j['monthly'] ?? $s['monthly'])));
  $s['budget'] = max(1, min(100000, (int)($j['budget'] ?? $s['budget'])));
  $s['model'] = isset(ASK_MODELS[$j['model'] ?? '']) ? $j['model'] : $s['model'];
  $s['tripped'] = in_array($j['tripped'] ?? '', ['count', 'cost'], true) ? $j['tripped'] : '';
  $s['trippedAt'] = is_string($j['trippedAt'] ?? null) ? mb_substr($j['trippedAt'], 0, 20) : '';
  return $s;
}
// 自動降級：寫進設定（後台顯示提示；管理員重新儲存設定才恢復）
function ask_trip(PDO $db, string $why): void {
  $s = ask_settings($db); if ($s['tripped'] !== '') return;
  $s['tripped'] = $why; $s['trippedAt'] = date('Y-m-d H:i');
  $j = json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  $db->prepare("INSERT INTO settings (k, v) VALUES ('ask_ai', ?) ON DUPLICATE KEY UPDATE v = ?")->execute([$j, $j]);
}
function ask_trip_text(string $why): string {
  return $why === 'cost' ? '本月 AI 問答估算費用已達上限，已自動切回關鍵字回覆' : ($why === 'count' ? '本月 AI 問答次數已達上限，已自動切回關鍵字回覆' : '');
}
// 開關打開＝要記錄、要套用指定配對；AI 能不能呼叫另外看 ask_ready
function ask_on(PDO $db): bool { return ask_settings($db)['on']; }
function ask_ready(PDO $db): array {
  if (PHP_VERSION_ID < 80100) return ['ok' => false, 'why' => '主機的 PHP 版本是 ' . PHP_VERSION . '，需要 8.1 以上（cPanel →「選擇 PHP 版本」可以升級）'];
  if (!is_file(__DIR__ . '/vendor/autoload.php')) return ['ok' => false, 'why' => 'AI 程式還沒上傳完成，等這次部署結束再試'];
  if (label_key() === '') return ['ok' => false, 'why' => '還沒設定 Anthropic API 金鑰（GitHub → Settings → Secrets → ANTHROPIC_API_KEY）'];
  $s = ask_settings($db);
  if (!$s['on']) return ['ok' => false, 'why' => '開關目前是關閉的'];
  if ($s['tripped'] !== '') return ['ok' => false, 'why' => ask_trip_text($s['tripped']) . '（' . $s['trippedAt'] . '）。調高上限或重新儲存設定後恢復'];
  return ['ok' => true, 'why' => ''];
}
function ask_who(string $userId): string { $keys = data_keys(); return hash_hmac('sha256', 'ask:line:' . $userId, $keys[min(array_keys($keys))]); }
function ask_month(PDO $db): array {
  ask_tables($db);
  $q = $db->query("SELECT COUNT(*) n, COALESCE(SUM(route = 'ai'), 0) ai, COALESCE(SUM(route = 'keyword'), 0) kw, COALESCE(SUM(route IN ('limit', 'error')), 0) fb, COALESCE(SUM(cost), 0) cost
    FROM ask_log WHERE at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')");
  $r = $q->fetch(PDO::FETCH_ASSOC) ?: [];
  return ['n' => (int)($r['n'] ?? 0), 'ai' => (int)($r['ai'] ?? 0), 'kw' => (int)($r['kw'] ?? 0), 'fb' => (int)($r['fb'] ?? 0), 'cost' => (float)($r['cost'] ?? 0)];
}
// 這題可以用 AI 嗎？回傳 ''＝可以、'user'＝這個人今天用完、'count'／'cost'＝本月上限（同時自動降級）、'off'＝不能用
function ask_allow(PDO $db, string $who): string {
  if (!ask_ready($db)['ok']) return 'off';
  $s = ask_settings($db); $m = ask_month($db);
  if ($m['ai'] >= $s['monthly']) { ask_trip($db, 'count'); return 'count'; }
  if ($m['cost'] >= $s['budget']) { ask_trip($db, 'cost'); return 'cost'; }
  $q = $db->prepare("SELECT COUNT(*) FROM ask_log WHERE who = ? AND route = 'ai' AND at >= CURDATE()"); $q->execute([$who]);
  return (int)$q->fetchColumn() >= $s['perUser'] ? 'user' : '';
}
// AI 回答後：本月費用或次數一到就降級（下一題開始改用關鍵字）
function ask_after(PDO $db): void {
  $s = ask_settings($db); $m = ask_month($db);
  if ($m['cost'] >= $s['budget']) ask_trip($db, 'cost'); elseif ($m['ai'] >= $s['monthly']) ask_trip($db, 'count');
}
function ask_cost(string $model, int $in, int $out): float {
  $p = ASK_PRICE[$model] ?? ASK_PRICE['claude-haiku-5-5'];
  return round(($in * $p[0] + $out * $p[1]) / 1000000 * ASK_TWD, 4);
}
function ask_log(PDO $db, string $who, string $route, string $question, int $len, array $ai = [], ?int $pin = null): void {
  ask_tables($db);
  if (random_int(1, 50) === 1) $db->exec('DELETE FROM ask_log WHERE at < NOW() - INTERVAL ' . ASK_KEEP_DAYS . ' DAY');
  $db->prepare('INSERT INTO ask_log (who, route, question, answer_len, tokens_in, tokens_out, cost, model, pin_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([$who, isset(ASK_ROUTES[$route]) ? $route : 'keyword', mb_substr($question, 0, 500, 'UTF-8'), $len, (int)($ai['in'] ?? 0), (int)($ai['out'] ?? 0), (float)($ai['cost'] ?? 0), (string)($ai['model'] ?? ''), $pin]);
}
// 指定配對的觸發關鍵字：逗號、頓號或空白分隔
function ask_keys(string $s): array {
  $o = []; foreach (preg_split('/[,，、\s]+/u', $s) ?: [] as $k) { $k = trim($k); if ($k !== '' && mb_strlen($k, 'UTF-8') <= 30) $o[] = $k; }
  return array_values(array_unique($o));
}
// 問題命中哪一條指定配對（啟用中、沒過期；多條命中時取關鍵字最長的，一樣長取最新的）
function ask_pin(PDO $db, string $text): ?array {
  ask_tables($db);
  $best = null; $len = 0;
  foreach ($db->query('SELECT * FROM ask_pins WHERE enabled = 1 AND (expires IS NULL OR expires >= CURDATE()) ORDER BY id DESC') as $r) {
    foreach (ask_keys((string)$r['keywords']) as $k) {
      $l = mb_strlen($k, 'UTF-8');
      if ($l > $len && mb_stripos($text, $k, 0, 'UTF-8') !== false) { $best = $r; $len = $l; }
    }
  }
  return $best ? ['id' => (int)$best['id'], 'brand_id' => (int)$best['brand_id'], 'note' => (string)$best['note'], 'coop' => (bool)$best['coop']] : null;
}
