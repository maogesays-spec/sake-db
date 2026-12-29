<?php
// 後台「拍照建檔」的接收端（只在登入後由 index.php 載入，CSRF 已在 index.php 檢查）
// POST do=read：正面（必填）＋背面（選填）酒標照片 → AI 讀出的欄位與對應的銘柄
// POST do=summary：用表單上的規格＋銘柄風味寫「簡易描述」
// 照片只送去辨識，不存檔、不寫 log；酒款照片要存，由表單照常上傳
declare(strict_types=1);
if (!function_exists('post')) { http_response_code(404); exit; } // 只能由登入後的 index.php 載入，不能直接開啟
require_once dirname(__DIR__) . '/inc/label.php';

const SAKE_READ_MODELS = ['claude-haiku-5-5' => 'Haiku（預設，一次約 NT$0.03）', 'claude-sonnet-5-6' => 'Sonnet（比較準，一次約 NT$0.4）'];
const SAKE_READ_DAILY = 200; // 每天上限（防止誤觸或被盜用時費用失控）
const SAKE_GRADE_JA = ['純米大吟醸' => '純米大吟釀', '純米大吟釀' => '純米大吟釀', '大吟醸' => '大吟釀', '大吟釀' => '大吟釀', '純米吟醸' => '純米吟釀', '純米吟釀' => '純米吟釀', '吟醸' => '吟釀', '吟釀' => '吟釀',
  '特別純米' => '特別純米', '純米' => '純米', '特別本醸造' => '特別本釀造', '特別本釀造' => '特別本釀造', '本醸造' => '本釀造', '本釀造' => '本釀造', '普通酒' => '普通酒'];

function sake_read_out(int $code, array $x): void {
  http_response_code($code); header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
  echo json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit;
}
function sake_read_ready(): string {
  if (PHP_VERSION_ID < 80100) return '主機的 PHP 版本需要 8.1 以上';
  if (!is_file(dirname(__DIR__) . '/inc/vendor/autoload.php')) return 'AI 程式還沒上傳完成，等部署結束再試';
  if (label_key() === '') return '還沒設定 Anthropic API 金鑰';
  return '';
}
// 每天上限：沿用 label_usage，以固定名稱記錄（不是網站訪客的張數）
function sake_read_take(PDO $db): bool {
  $db->exec(LABEL_SQL);
  $db->prepare("INSERT INTO label_usage (day, who, n) VALUES (CURDATE(), 'admin:sake-read', 1) ON DUPLICATE KEY UPDATE n = n + 1")->execute();
  return (int)$db->query("SELECT n FROM label_usage WHERE day = CURDATE() AND who = 'admin:sake-read'")->fetchColumn() <= SAKE_READ_DAILY;
}
function sake_read_file(string $f): ?array {
  $u = $_FILES[$f] ?? null;
  if (!is_array($u) || ($u['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$u['tmp_name'])) return null;
  return label_image((string)file_get_contents((string)$u['tmp_name'], false, null, 0, LABEL_MAX_BYTES + 1));
}
// 日本新字體 → 繁體（只換酒標常見的幾個字，其餘照酒標原樣，方便對照）
function sake_tw(string $s): string { return strtr($s, ['醸' => '釀', '桜' => '櫻', '伝' => '傳', '蔵' => '藏', '剤' => '劑', '鉄' => '鐵', '竜' => '龍']); }
// 店家自己貼的條碼（開頭 2 或 02）不是酒本身的 JAN
function sake_jan_store(string $j): bool { return (strlen($j) === 13 && $j[0] === '2') || (strlen($j) === 13 && substr($j, 0, 2) === '02') || (strlen($j) === 8 && $j[0] === '2'); }

function sake_read_api(PDO $db, string $me): void {
  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') sake_read_out(405, ['error' => '不支援這個方式。']);
  $why = sake_read_ready(); if ($why !== '') sake_read_out(503, ['error' => '拍照建檔暫時不能用：' . $why . '。']);
  $model = post('model', 40); if (!isset(SAKE_READ_MODELS[$model])) $model = 'claude-haiku-5-5';
  $do = post('do', 20);
  if (!sake_read_take($db)) sake_read_out(429, ['error' => '今天已經用了 ' . SAKE_READ_DAILY . ' 次，明天再試。']);
  set_time_limit(90);
  require_once dirname(__DIR__) . '/inc/sake-read-ai.php';
  if ($do === 'summary') sake_read_summary($db, $model);
  if ($do !== 'read') sake_read_out(400, ['error' => '沒有這個動作。']);
  $imgs = []; foreach (['front', 'back'] as $f) { $i = sake_read_file($f); if ($i !== null) $imgs[] = $i; elseif (!empty($_FILES[$f]['name'])) sake_read_out(422, ['error' => '照片格式不對，請用 JPG、PNG 或 WebP，4 MB 以內。']); }
  if (!$imgs) sake_read_out(422, ['error' => '請至少拍一張正面酒標。']);
  $r = sake_read_ai($imgs, $model, label_key());
  if (!$r['ok']) sake_read_out(422, ['error' => $r['error']]);
  $j = $r['json']; $s = function ($k, int $n = 100) use ($j): string { return is_string($j[$k] ?? null) ? mb_substr(trim($j[$k]), 0, $n, 'UTF-8') : ''; };
  $kind = in_array($j['kind'] ?? '', LABEL_KINDS, true) ? $j['kind'] : 'other';
  $brand = $s('brand'); $name = $s('name', 200);
  if ($brand !== '' && mb_strpos($name, $brand) === 0) $name = trim(mb_substr($name, mb_strlen($brand)));
  $grade = str_replace([' ', '　'], '', $s('grade', 30)); $grade = SAKE_GRADE_JA[$grade] ?? '';
  $num = function (string $v): string { return (string)preg_replace('/[^\d.\-]/', '', str_replace(['～', '~', '–', '−'], '-', mb_convert_kana($v, 'n', 'UTF-8'))); };
  $polish = $num($s('polish', 10)); $polish = preg_match('/^\d{1,3}$/', $polish) && (int)$polish >= 1 && (int)$polish <= 100 ? (int)$polish : null;
  $abv = $num($s('abv', 15)); $abv = preg_match('/^\d{1,2}(\.\d)?(-\d{1,2}(\.\d)?)?$/', $abv) ? $abv : '';
  $ml = $num($s('ml', 10)); $ml = preg_match('/^\d{2,5}$/', $ml) && (int)$ml >= 50 && (int)$ml <= 20000 ? (int)$ml : null;
  $jan = (string)preg_replace('/\D/', '', $s('jan', 20)); $janNote = '';
  if ($jan !== '' && sake_jan_store($jan)) { $janNote = '讀到的條碼 ' . $jan . ' 是店家自己貼的條碼（開頭 2），不是酒本身的 JAN，沒有填入。'; $jan = ''; }
  elseif ($jan !== '' && !jan_ok($jan)) { $janNote = '讀到的條碼 ' . $jan . ' 檢查碼對不上，可能讀錯一位，沒有填入，請對照酒瓶自己填。'; $jan = ''; }
  $read = ['kind' => $kind, 'brand' => $brand, 'brewery' => $s('brewery'), 'prefecture' => $s('prefecture'), 'name' => sake_tw($name), 'grade' => $grade, 'gradeRaw' => $s('grade', 30),
    'polish' => $polish, 'abv' => $abv, 'ml' => $ml, 'rice' => $s('rice'), 'smv' => $s('smv', 10), 'acidity' => $s('acidity', 10), 'jan' => $jan, 'janNote' => $janNote,
    'confidence' => in_array($j['confidence'] ?? '', ['high', 'medium', 'low'], true) ? $j['confidence'] : 'low'];
  $m = $kind === 'other' ? [] : ($kind === 'shochu' ? label_match($db, ['brand' => '', 'brewery' => $read['brewery'], 'prefecture' => $read['prefecture']]) : label_match($db, $read));
  sake_read_out(200, ['read' => $read, 'matches' => $m, 'model' => $model]);
}
// 簡易描述：表單上的規格＋這個銘柄在杉玉錄的風味圖與風味標籤
function sake_read_summary(PDO $db, string $model): void {
  $id = post('brand_id', 9); $b = false;
  if (preg_match('/^\d{1,9}$/', $id)) { $q = $db->prepare('SELECT b.zh, b.name, w.zh wz, a.zh az FROM brands b JOIN breweries w ON w.id = b.brewery_id JOIN areas a ON a.id = w.area_id WHERE b.id = ? AND b.seq IS NOT NULL'); $q->execute([(int)$id]); $b = $q->fetch(); }
  if (!$b) sake_read_out(422, ['error' => '請先選好所屬銘柄。']);
  $c = $db->prepare('SELECT f1, f2, f3, f4, f5, f6 FROM flavor_charts WHERE brand_id = ?'); $c->execute([(int)$id]); $ch = $c->fetch();
  $t = $db->prepare('SELECT t.zh FROM brand_flavor_tags x JOIN flavor_tags t ON t.id = x.tag_id WHERE x.brand_id = ? ORDER BY x.pos LIMIT 8'); $t->execute([(int)$id]); $tags = $t->fetchAll(PDO::FETCH_COLUMN);
  $spec = array_filter(['酒款名' => post('name', 200), '特定名稱' => post('grade', 30), '精米步合' => post('polish', 5) !== '' ? post('polish', 5) . '%' : '', '酒精度' => post('abv', 10) !== '' ? post('abv', 10) . '%' : '',
    '使用米' => post('rice', 100), '日本酒度' => post('smv', 10), '酸度' => post('acidity', 10)], 'strlen');
  $flavor = $ch ? ['華麗' => round((float)$ch['f1'], 2), '芳醇' => round((float)$ch['f2'], 2), '厚重' => round((float)$ch['f3'], 2), '沉穩' => round((float)$ch['f4'], 2), '辛口' => round((float)$ch['f5'], 2), '輕快' => round((float)$ch['f6'], 2)] : null;
  if (!$flavor && !$tags && count($spec) < 4) sake_read_out(200, ['summary' => '', 'note' => '這個銘柄沒有風味資料、規格也太少，簡易描述先留白。']);
  $facts = ['銘柄' => $b['zh'] . '（' . $b['name'] . '）', '酒造' => $b['wz'], '產地' => $b['az'], '酒款規格' => $spec, '銘柄整體風味圖（0～1，Sakenowa）' => $flavor, '銘柄風味標籤（Sakenowa）' => $tags];
  $sum = sake_summary_ai($facts, $model, label_key());
  sake_read_out(200, ['summary' => $sum, 'note' => $sum === '' ? '資料不足以寫出描述，先留白。' : '']);
}
