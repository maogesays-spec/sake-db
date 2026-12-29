<?php
// 共用：讀設定檔、連資料庫。設定檔放在網站資料夾的「上一層」，不在公開目錄、也不進程式包。
declare(strict_types=1);

function app_config(): array {
  static $c = null;
  if ($c === null) {
    $f = dirname(__DIR__, 2) . '/sakego-config.php';
    // 設定檔打錯符號時不能讓整個網站停擺：標記錯誤，API 與 LINE 改用最後一次正常的店家清單
    try { $c = is_file($f) ? (require $f) : []; } catch (Throwable $e) { $c = ['_error' => '第 ' . $e->getLine() . ' 行附近']; }
    if (!is_array($c)) $c = ['_error' => '內容不完整'];
  }
  return $c;
}
// 連線失敗會丟出 PDOException；呼叫端不可把錯誤訊息直接顯示給訪客
function app_db(?array $c = null): PDO {
  $c = $c ?? app_config();
  if (empty($c['db_name']) || empty($c['db_user'])) throw new RuntimeException('config_missing');
  $dsn = 'mysql:host=' . ($c['db_host'] ?? 'localhost') . (isset($c['db_port']) ? ';port=' . (int)$c['db_port'] : '') . ';dbname=' . $c['db_name'] . ';charset=utf8mb4';
  return new PDO($dsn, (string)$c['db_user'], (string)($c['db_pass'] ?? ''), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 3,
  ]);
}

// ---- 酒款：編號＝銘柄 6 位＋流水號 3 位（例 003338-001，會變成網址 /sake/003338-001/），另有選填的 JAN 條碼 ----
// 舊的資料表（編號是整數、沒有 JAN 欄位）第一次用到時自動更新；原有酒款依順序重新編號
function sakes_ready(PDO $db): void {
  static $done = false; if ($done) return;
  $c = $db->query("SHOW COLUMNS FROM sakes LIKE 'id'")->fetch();
  if ($c && stripos((string)$c['Type'], 'int') !== false) {
    $rows = $db->query('SELECT id, brand_id FROM sakes ORDER BY seq')->fetchAll();
    $db->exec('ALTER TABLE sakes MODIFY id VARCHAR(10) NOT NULL');
    $n = [];
    foreach ($rows as $r) { $b = (int)$r['brand_id']; $n[$b] = ($n[$b] ?? 0) + 1; $db->prepare('UPDATE sakes SET id = ? WHERE id = ?')->execute([sprintf('%06d-%03d', $b, $n[$b]), (string)$r['id']]); }
  }
  if (!$db->query("SHOW COLUMNS FROM sakes LIKE 'jan'")->fetch()) $db->exec("ALTER TABLE sakes ADD COLUMN jan VARCHAR(14) NOT NULL DEFAULT '' AFTER name");
  // 酒款層欄位：酒精度、容量、使用米、簡易描述、毛哥評論＋顯示開關
  $add = ['abv' => "VARCHAR(10) NOT NULL DEFAULT ''", 'ml' => 'INT NULL', 'rice' => "VARCHAR(100) NOT NULL DEFAULT ''", 'summary' => "VARCHAR(300) NOT NULL DEFAULT ''", 'comment' => "VARCHAR(300) NOT NULL DEFAULT ''", 'comment_on' => 'TINYINT(1) NOT NULL DEFAULT 0',
    'status' => "VARCHAR(10) NOT NULL DEFAULT 'live'", 'seen' => 'INT NOT NULL DEFAULT 0'];
  foreach ($add as $c => $t) if (!$db->query("SHOW COLUMNS FROM sakes LIKE '$c'")->fetch()) $db->exec("ALTER TABLE sakes ADD COLUMN `$c` $t"); // 欄位名稱與型別只取自上面的固定清單
  $done = true;
}
// 這個銘柄的下一個酒款編號
function next_sake_id(PDO $db, int $brand): string {
  $q = $db->prepare('SELECT MAX(CAST(SUBSTRING(id, 8) AS UNSIGNED)) FROM sakes WHERE id LIKE ?'); $q->execute([sprintf('%06d-', $brand) . '%']);
  $n = (int)$q->fetchColumn() + 1; if ($n > 999) throw new DomainException('這個銘柄的酒款已經有 999 支');
  return sprintf('%06d-%03d', $brand, $n);
}
// JAN 條碼（EAN-8、UPC-A 12 碼、EAN-13）：位數與檢查碼都要正確
function jan_ok(string $v): bool {
  if (!preg_match('/^(\d{8}|\d{12}|\d{13})$/', $v)) return false;
  $d = array_map('intval', str_split($v)); $c = array_pop($d); $t = 0;
  foreach (array_reverse($d) as $i => $x) $t += $x * ($i % 2 ? 1 : 3);
  return (10 - $t % 10) % 10 === $c;
}

// ---- 酒款名稱整理（後台拍照建檔、拍酒標辨識共用）----
const SAKE_GRADE_JA = ['純米大吟醸' => '純米大吟釀', '純米大吟釀' => '純米大吟釀', '大吟醸' => '大吟釀', '大吟釀' => '大吟釀', '純米吟醸' => '純米吟釀', '純米吟釀' => '純米吟釀', '吟醸' => '吟釀', '吟釀' => '吟釀',
  '特別純米' => '特別純米', '純米' => '純米', '特別本醸造' => '特別本釀造', '特別本釀造' => '特別本釀造', '本醸造' => '本釀造', '本釀造' => '本釀造', '普通酒' => '普通酒'];
// 日本新字體 → 繁體（只換酒標常見的幾個字，其餘照酒標原樣，方便對照）
function sake_tw(string $s): string { return strtr($s, ['醸' => '釀', '桜' => '櫻', '伝' => '傳', '蔵' => '藏', '剤' => '劑', '鉄' => '鐵', '竜' => '龍']); }
// 店家自己貼的條碼（開頭 2 或 02）不是酒本身的 JAN
function sake_jan_store(string $j): bool { return (strlen($j) === 13 && $j[0] === '2') || (strlen($j) === 13 && substr($j, 0, 2) === '02') || (strlen($j) === 8 && $j[0] === '2'); }
// 比對用：全形轉半形、去空白與符號、統一新舊字體、小寫
function sake_norm(string $s): string {
  $s = mb_strtolower(sake_tw(sake_kanji_num(mb_convert_kana($s, 'asKV', 'UTF-8'))), 'UTF-8');
  return (string)preg_replace('/[\s\p{P}\p{S}]+/u', '', $s);
}
// 酒款名裡的數字（45、23%，以及「二割三分」「三割九分」這種寫法），用來分辨 45 和 39
function sake_kanji_num(string $s): string {
  $k = ['〇' => 0, '零' => 0, '一' => 1, '二' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '七' => 7, '八' => 8, '九' => 9];
  return (string)preg_replace_callback('/([〇零一二三四五六七八九])割([〇零一二三四五六七八九])?分?/u', function ($m) use ($k) { return ' ' . ($k[$m[1]] * 10 + (isset($m[2]) && $m[2] !== '' ? $k[$m[2]] : 0)) . ' '; }, $s);
}
function sake_nums(string $s): array {
  $s = sake_kanji_num(mb_convert_kana($s, 'n', 'UTF-8'));
  preg_match_all('/\d+/', $s, $m); return array_values(array_unique(array_map('intval', $m[0])));
}

